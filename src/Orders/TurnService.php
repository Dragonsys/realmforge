<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Core\RoundService;

/**
 * The turns of the Orders family (docs/ORDERS_PLAN.md#turns-and-the-deadline): opening a round's first turn, and settling a turn that
 * has reached its deadline and opening the next. Each turn is a stored row, settled exactly once.
 *
 * settle() takes the turn's row with `SELECT ... FOR UPDATE` and checks it again under the lock, so two runners at the same moment
 * (two cron hits, a page-load run and cron) settle a turn once: the second finds it settled and does nothing. A settlement is one
 * transaction, so a failure anywhere leaves the turn open, untouched, for the next run.
 *
 * Settling a turn is Settlement's work (the resolver, the results, the units on the map, the ruleset's `settle` and `roundEnd` hooks); this class
 * adds what belongs to the turn itself: counting, for each side, the turns in a row without an order (SideStore::countIdle()), closing
 * the round when the ruleset says it is over, marking the turn settled and opening the next. Orders are kept per turn, so a turn's orders
 * never carry into the next one.
 */
final class TurnService
{
    /** What settleTurn() did: nothing, settled a turn, or settled one and closed the round. */
    private const NOTHING = 0;
    private const SETTLED = 1;
    private const CLOSED = 2;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private TurnClock $turnClock,
        private NewsService $news,
        private Hooks $hooks,
        private string $ruleset,
        private SideStore $sides,
        private Settlement $settlement,
        private RoundService $rounds,
        /** @var array{dormant_after:?int, out_after:?int} OrdersRulesetInterface::idle() */
        private array $idle = ['dormant_after' => null, 'out_after' => null],
    ) {}

    public function clock(): TurnClock
    {
        return $this->turnClock;
    }

    /**
     * A round's first turn, opened in the transaction that starts the round: it opens at $now and its deadline is the first fixed hour
     * at least `first_window_hours` away.
     */
    public function openFirst(int $roundId, int $now): void
    {
        $this->db->execute("INSERT INTO ord_turns (round_id, turn_no, status, opens_at, deadline) VALUES (:r, 1, 'open', :now, :deadline)",
            ['r' => $roundId, 'now' => $now, 'deadline' => $this->turnClock->firstDeadline($now)]);
    }

    /**
     * The round's latest turn (open, or the last one settled when the round is closing), or null when it has none.
     * @return ?array{turn_no:int, status:string, opens_at:int, deadline:int, resolved_at:?int}
     */
    public function latest(int $roundId): ?array
    {
        $r = $this->db->fetchOne('SELECT turn_no, status, opens_at, deadline, resolved_at FROM ord_turns WHERE round_id = :r ORDER BY turn_no DESC LIMIT 1',
            ['r' => $roundId]);
        return $r === null ? null : ['turn_no' => (int)$r['turn_no'], 'status' => (string)$r['status'], 'opens_at' => (int)$r['opens_at'],
            'deadline' => (int)$r['deadline'], 'resolved_at' => $r['resolved_at'] === null ? null : (int)$r['resolved_at']];
    }

    /**
     * The round's open turn as the API and the pages show it: its number, when it opened, its deadline, the seconds left, and whether
     * orders are still taken (the lock may close them before the deadline). Null when no turn is open.
     * @return ?array{turn_no:int, status:string, opens_at:int, deadline:int, seconds_left:int, orders_open:bool}
     */
    public function open(int $roundId): ?array
    {
        $turn = $this->latest($roundId);
        if ($turn === null || $turn['status'] !== 'open') {
            return null;
        }
        $now = $this->clock->now();
        return ['turn_no' => $turn['turn_no'], 'status' => $turn['status'], 'opens_at' => $turn['opens_at'], 'deadline' => $turn['deadline'],
            'seconds_left' => $this->turnClock->secondsLeft($turn['deadline'], $now),
            'orders_open' => $this->turnClock->ordersOpen($turn['deadline'], $now)];
    }

    /**
     * The open turns of this ruleset's running rounds that have reached their deadline, oldest first.
     * @return list<array{round_id:int, turn_no:int}>
     */
    public function due(): array
    {
        return array_map(static fn(array $r): array => ['round_id' => (int)$r['round_id'], 'turn_no' => (int)$r['turn_no']], $this->db->fetchAll(
            "SELECT t.round_id, t.turn_no FROM ord_turns t JOIN rounds r ON r.round_id = t.round_id
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND t.status = 'open' AND t.deadline <= :now
             ORDER BY t.deadline, t.round_id, t.turn_no", ['ruleset' => $this->ruleset, 'now' => $this->clock->now()]));
    }

    /**
     * The scheduler's task: settle every due turn, each in its own transaction, so one round's trouble does not hold up another's. A
     * failure is logged and the rest go on; the first one is thrown at the end for the scheduler's log, and the turn that failed is
     * simply due again at the next run. A round that its ruleset ended with a turn is ended for good once that turn is committed
     * (RoundService::endDue(), which clears the round's play data and so cannot run inside the settlement).
     * @return int turns settled
     */
    public function run(): int
    {
        $settled = 0;
        $closed = false;
        $failed = null;
        foreach ($this->due() as $turn) {
            try {
                $done = $this->settleTurn($turn['round_id'], $turn['turn_no']);
                $settled += $done === self::NOTHING ? 0 : 1;
                $closed = $closed || $done === self::CLOSED;
            } catch (\Throwable $e) {
                error_log("RealmForge: settling turn {$turn['turn_no']} of round {$turn['round_id']} failed: " . $e->getMessage());
                $failed ??= $e;
            }
        }
        if ($closed) {
            $this->rounds->endDue();
        }
        if ($failed !== null) {
            throw $failed;
        }
        return $settled;
    }

    /**
     * Settle one turn in one transaction: lock its row, check it is still open and due, settle it, record it, open the next turn (unless
     * the round is closing) and tell the modules. False when there was nothing to do: the turn is settled already (another runner was
     * first), not due yet, or its round is no longer running. A round the ruleset closed is left to the task to end (see run()).
     */
    public function settle(int $roundId, int $turnNo): bool
    {
        return $this->settleTurn($roundId, $turnNo) !== self::NOTHING;
    }

    /**
     * An admin moves the open turn's deadline, earlier to settle sooner or later to give the players more time, in one transaction that
     * takes the turn's row first, as an order write and a settlement do, so nothing changes under it. The new deadline must be in the
     * future (to settle a turn now, set it a minute or two ahead and the task settles it) and before the round's end, or the turn
     * would never be settled. The caller's $audit hears of the change inside the same transaction, for the admin log.
     * @param ?callable(int,int,int):void $audit given the turn number, its old deadline and its new one
     * @return array{turn_no:int, from:int, to:int}
     * @throws GameError no_open_turn, deadline_past, deadline_after_round
     */
    public function moveDeadline(int $roundId, int $deadline, ?callable $audit = null): array
    {
        return $this->db->transaction(function () use ($roundId, $deadline, $audit): array {
            $turn = $this->db->fetchOne("SELECT turn_no, deadline FROM ord_turns WHERE round_id = :r AND status = 'open' ORDER BY turn_no DESC LIMIT 1 FOR UPDATE",
                ['r' => $roundId]);
            if ($turn === null) {
                throw new GameError('no_open_turn');
            }
            if ($deadline <= $this->clock->now()) {
                throw new GameError('deadline_past');
            }
            if ($deadline >= (int)$this->db->fetchValue('SELECT ends_at FROM rounds WHERE round_id = :r', ['r' => $roundId])) {
                throw new GameError('deadline_after_round');
            }
            $from = (int)$turn['deadline'];
            if ($from !== $deadline) {
                $this->db->execute('UPDATE ord_turns SET deadline = :d WHERE round_id = :r AND turn_no = :n',
                    ['d' => $deadline, 'r' => $roundId, 'n' => (int)$turn['turn_no']]);
                if ($audit !== null) {
                    $audit((int)$turn['turn_no'], $from, $deadline);
                }
            }
            return ['turn_no' => (int)$turn['turn_no'], 'from' => $from, 'to' => $deadline];
        });
    }

    /** @return int NOTHING, SETTLED, or CLOSED when the ruleset's `roundEnd` hook closed the round */
    private function settleTurn(int $roundId, int $turnNo): int
    {
        return $this->db->transaction(function () use ($roundId, $turnNo): int {
            $turn = $this->db->fetchOne('SELECT status, opens_at, deadline FROM ord_turns WHERE round_id = :r AND turn_no = :n FOR UPDATE',
                ['r' => $roundId, 'n' => $turnNo]);
            $now = $this->clock->now();
            if ($turn === null || $turn['status'] !== 'open' || !$this->turnClock->due((int)$turn['deadline'], $now)) {
                return self::NOTHING;
            }
            $status = $this->db->fetchValue('SELECT status FROM rounds WHERE round_id = :r', ['r' => $roundId]);
            if ($status !== 'active') {
                return self::NOTHING;
            }
            $moved = $this->settlement->move($roundId, $turnNo);
            // the orders of this turn stay where they were written; the next turn starts with none, so nothing carries over
            $this->sides->countIdle($roundId, $turnNo, (int)$turn['opens_at'], $this->idle['dormant_after'], $this->idle['out_after']);
            $done = $this->settlement->conclude($roundId, $turnNo, $moved);
            $closed = $done->ended !== null && $this->rounds->close($roundId, $done->ended->winnerSideId, $done->ended->reason);
            $this->db->execute("UPDATE ord_turns SET status = 'resolved', resolved_at = :now WHERE round_id = :r AND turn_no = :n",
                ['now' => $now, 'r' => $roundId, 'n' => $turnNo]);
            $next = $this->openNext($roundId, $turnNo, (int)$turn['deadline'], $now);
            $this->settlement->report($roundId, $turnNo, $moved, $done, $now, $next);
            $this->news->post($roundId, null, 'orders_turn_settled', ['turn' => $turnNo, 'next' => $turnNo + 1], true);
            $this->hooks->fire('orders.resolved', ['round_id' => $roundId, 'turn_no' => $turnNo]);
            if ($this->turnClock->isDaily() && $this->hooks->has('round.daily')) {
                $this->hooks->fire('round.daily', ['round_id' => $roundId, 'day' => $turnNo, 'empires' => $this->sides->inPlayIds($roundId)]);
            }
            return $closed ? self::CLOSED : self::SETTLED;
        });
    }

    /**
     * Open the turn after a settled one, unless the round's time is up or the ruleset closed it: the scheduler's round task ends it.
     * @return ?int the new turn's deadline, or null when no turn was opened
     */
    private function openNext(int $roundId, int $turnNo, int $deadline, int $now): ?int
    {
        $endsAt = (int)$this->db->fetchValue('SELECT ends_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
        if ($endsAt <= $now) {
            return null;
        }
        $next = $this->turnClock->nextDeadline($deadline, $now);
        $this->db->execute("INSERT INTO ord_turns (round_id, turn_no, status, opens_at, deadline) VALUES (:r, :next, 'open', :now, :deadline)",
            ['r' => $roundId, 'next' => $turnNo + 1, 'now' => $now, 'deadline' => $next]);
        return $next;
    }
}
