<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\Random;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\RoundService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * What ends a round from inside the game, and who may still join (the ruleset's `round` section,
 * docs/RULESETS.md#rounds-that-end-from-play).
 *
 * - **An end a service asks for:** an action's `ActionResult::endRound()`, an `end_round` in a daily() item or in a
 *   battle or op outcome. mark() records it on the empire whose change it is; settle() closes the round when that
 *   change has been saved, in the same transaction (RoundService::close(): the round's end moves to now, so it is
 *   closed at once and the first end wins).
 * - **N or fewer remain:** a fall tells noteFall(); settle() then, and the daily run, call checkRemaining(), which asks
 *   the ruleset's fewRemain() once the empires in play (RoundHooks::inPlay()) are down to `round.end.remaining`, and,
 *   with `round.end.days_left`, in the last days of the round whatever the number in play.
 * - **After the commit:** ending clears the round's play data, so it cannot run inside an action's transaction.
 *   flush() runs RoundService::endDue() once no transaction is open; the scheduler's `rounds` task is the backstop.
 * - **A goal:** a round played for a first-to goal (`rounds.settings.goal`, docs/RULESETS.md#round-goals) is closed by
 *   settle() the moment a saved empire has reached the target: one comparison per saved empire, the reason `goal` and
 *   that empire as the winner. A `best` goal only ranks the end (Game::finalStandings()).
 * - **Joining:** joinClosed() says whether a new empire may still be founded, and why not. A tournament round
 *   (`rounds.settings.season.tournament`) takes new empires only until it starts, and nobody in it starts again
 *   (restartAllowed()).
 */
final class RoundEnd
{
    /** @var array<int,true> rounds closed in a transaction whose ending has not run yet */
    private array $pending = [];

    /** @var array<int,true> rounds where an empire fell in the change that is running */
    private array $fell = [];

    /** @var array<int,Goal|false> each round's goal as first read (a round's goal never changes), false for none */
    private array $goals = [];

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private RoundService $rounds,
        private RoundHooks $hooks,
        private EmpireStore $store,
        private WorldService $world,
        private Random $random,
        private Clock $clock,
    ) {}

    /**
     * What a service returned as `end_round`: `['winner' => id|side|null, 'reason' => key]`. The winner is an empire id
     * or null, or a side's name (one of $sides), which becomes that empire's id.
     * @param array<string,Empire> $sides side name => the empire on it
     * @return ?array{winner:?int, reason:string} null when there is none
     * @throws \LogicException for something that is not a winner and a reason key
     */
    public static function parse(mixed $end, array $sides): ?array
    {
        if ($end === null || $end === []) {
            return null;
        }
        $winner = is_array($end) ? ($end['winner'] ?? null) : null;
        if (!is_array($end) || !is_string($end['reason'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $end['reason']) !== 1
            || !(is_int($winner) || $winner === null || (is_string($winner) && isset($sides[$winner])))) {
            throw new \LogicException('end_round needs a winner (an empire id, ' . ($sides === [] ? 'or null' : 'one of the sides ('
                . implode(', ', array_keys($sides)) . ') or null') . ') and a reason key');
        }
        return ['winner' => is_string($winner) ? $sides[$winner]->id : $winner, 'reason' => $end['reason']];
    }

    /**
     * Note an end the empire's change asked for (see parse()); it takes effect when the change ends (settle()). The
     * first one asked for stays.
     * @param array<string,Empire> $sides
     */
    public static function mark(mixed $end, array $sides, Empire $by): void
    {
        $by->endRound ??= self::parse($end, $sides);
    }

    /** An empire fell in the change that is running: the round's "N or fewer remain" check follows it (settle()). */
    public function noteFall(int $roundId): void
    {
        $this->fell[$roundId] = true;
    }

    /**
     * Forget what a change asked for that was rolled back: the rounds it closed (their ending must not run) and the fall it noted. The
     * computer players' guard calls it after refusing a move that would have ended the round (Game::computerPlay()).
     */
    public function discard(int $roundId): void
    {
        unset($this->pending[$roundId], $this->fell[$roundId]);
    }

    /**
     * Inside the transaction of a change, once its empires are saved: close the round for an end they asked for, then,
     * if one of them fell, see whether too few remain.
     * @param list<Empire> $empires
     */
    public function settle(array $empires): void
    {
        foreach ($empires as $e) {
            $end = $e->endRound;
            $e->endRound = null;
            if ($end !== null) {
                $this->close($e->roundId, $end['winner'], $end['reason']);
            }
        }
        $this->checkGoal($empires);
        foreach (array_unique(array_map(static fn(Empire $e): int => $e->roundId, $empires)) as $roundId) {
            if (isset($this->fell[$roundId])) {
                unset($this->fell[$roundId]);
                $this->checkRemaining($roundId);
            }
        }
    }

    /**
     * The round's goal, or null when it is played for none.
     */
    public function goal(int $roundId): ?Goal
    {
        if (!isset($this->goals[$roundId])) {
            $goal = $this->rounds->goal($roundId);
            $this->goals[$roundId] = $goal === null ? false : Goal::of($goal);
        }
        return $this->goals[$roundId] ?: null;
    }

    /**
     * Inside the transaction of a change, once its empires are saved: close each round whose first-to goal one of its
     * empires in play has reached, with that empire as the winner (the one furthest past the target when two reach it
     * together, the first of them on a tie). A round that is closed already, or whose time is up, stays as it is.
     * @param list<Empire> $empires
     */
    private function checkGoal(array $empires): void
    {
        $reached = [];
        foreach ($empires as $e) {
            $goal = $e->inPlay() ? $this->goal($e->roundId) : null;
            if ($goal === null || !$goal->firstTo() || !$goal->reached($this->ruleset, $e)) {
                continue;
            }
            $value = $goal->value($this->ruleset, $e);
            if (!isset($reached[$e->roundId]) || $value > $reached[$e->roundId][0]) {
                $reached[$e->roundId] = [$value, $e->id];
            }
        }
        foreach ($reached as $roundId => [, $winner]) {
            if (!$this->rounds->closed($roundId)) {
                $this->close($roundId, $winner, 'goal');
            }
        }
    }

    /**
     * An end asked for outside an empire's change (a daily item for the whole round), inside the caller's transaction.
     * @throws \LogicException see parse()
     */
    public function request(int $roundId, mixed $end): void
    {
        $parsed = self::parse($end, []);
        if ($parsed !== null) {
            $this->close($roundId, $parsed['winner'], $parsed['reason']);
        }
    }

    /**
     * Close the round when `round.end.remaining` or fewer empires are in play: the ruleset's fewRemain() answers with
     * the winner and the reason, or null to go on. A round that began with fewer than `round.end.min_started` empires,
     * or in which nobody has left play yet, does not end this way. With `round.end.days_left`, the ruleset is asked in
     * the last days of a round that has an end date whatever the number in play (and whatever `min_started` says), and
     * the daily run asks again each day while it goes on. Inside a transaction, or in its own.
     */
    public function checkRemaining(int $roundId): void
    {
        $rules = $this->ruleset->roundRules()['end'];
        if ($rules['remaining'] === null && $rules['days_left'] === null) {
            return;
        }
        $this->db->transaction(function () use ($roundId, $rules): void {
            if ($this->rounds->closed($roundId)) {
                return;
            }
            if (!$this->inLastDays($roundId, $rules['days_left'])) {
                if ($rules['remaining'] === null) {
                    return;
                }
                $founded = (int)$this->db->fetchValue('SELECT COUNT(*) FROM empires WHERE round_id = :r', ['r' => $roundId]);
                $inPlay = $this->hooks->inPlay($this->db, $roundId);
                if ($founded < $rules['min_started'] || $founded <= $inPlay || $inPlay > $rules['remaining']) {
                    return;
                }
            }
            $live = [];
            foreach ($this->store->inRound($roundId) as $e) {
                $live[$e->id] = ['state' => $e->state, 'score' => $e->score, 'networth' => $e->networth, 'name' => $e->name];
            }
            $this->world->forget();
            $answer = $this->ruleset->fewRemain($live, $this->world->of($roundId), $this->random);
            if ($answer === null) {
                return;
            }
            $parsed = self::parse($answer, []);
            if ($parsed !== null) {
                $this->close($roundId, $parsed['winner'], $parsed['reason']);
            }
        });
        $this->flush();
    }

    /** Whether `round.end.days_left` is set and the round, which has an end date, is that many days or fewer from it. */
    private function inLastDays(int $roundId, ?int $daysLeft): bool
    {
        if ($daysLeft === null) {
            return false;
        }
        $ends = $this->db->fetchValue('SELECT ends_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
        return $ends !== null && (int)$ends - $this->clock->now() <= $daysLeft * 86400;
    }

    /**
     * After the commit: end the rounds that were closed. Nothing happens inside a transaction (the outermost caller
     * flushes, or the scheduler's `rounds` task does). A failure is left to that task: the round is closed already.
     */
    public function flush(): void
    {
        if ($this->pending === [] || $this->db->inTransaction()) {
            return;
        }
        $this->pending = [];
        try {
            $this->rounds->endDue();
        } catch (\Throwable) {
            // the close is committed; the `rounds` task ends the round and its log shows what went wrong
        }
    }

    /**
     * Whether a new empire may be founded in the round: null when it may, otherwise why: `started` (a tournament has
     * begun: its sign-up is over), `few` (`round.join.close_below`:
     * the round filled to that many empires and fewer are in play now; `n` is the number) or `days_left`
     * (`round.join.close_days_left`: that many days or fewer are left; `n` is the number).
     * @return ?array{why:string, n:int}
     */
    public function joinClosed(int $roundId): ?array
    {
        if ($this->rounds->tournament($roundId)) {
            $starts = $this->db->fetchValue('SELECT starts_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
            if ($starts !== null && (int)$starts <= $this->clock->now()) {
                return ['why' => 'started', 'n' => 0];
            }
        }
        $join = $this->ruleset->roundRules()['join'];
        if ($join['close_below'] !== null) {
            $founded = (int)$this->db->fetchValue('SELECT COUNT(*) FROM empires WHERE round_id = :r', ['r' => $roundId]);
            if ($founded >= $join['close_below'] && $this->hooks->inPlay($this->db, $roundId) < $join['close_below']) {
                return ['why' => 'few', 'n' => $join['close_below']];
            }
        }
        if ($join['close_days_left'] !== null) {
            $ends = $this->db->fetchValue('SELECT ends_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
            if ($ends !== null && (int)$ends - $this->clock->now() <= $join['close_days_left'] * 86400) {
                return ['why' => 'days_left', 'n' => $join['close_days_left']];
            }
        }
        return null;
    }

    /** Whether the round is a tournament (a season with `tournament: true`). */
    public function tournament(int $roundId): bool
    {
        return $this->rounds->tournament($roundId);
    }

    /** Whether an empire that fell may start again: not in a tournament, where everyone gets one start. */
    public function restartAllowed(int $roundId): bool
    {
        return !$this->rounds->tournament($roundId);
    }

    /**
     * Close the round: the declared winner must be an empire of it. @return bool false when the round was closed already
     * @throws \LogicException for a winner that is not an empire of the round
     */
    private function close(int $roundId, ?int $winner, string $reason): bool
    {
        if ($winner !== null
            && $this->db->fetchValue('SELECT 1 FROM empires WHERE empire_id = :e AND round_id = :r', ['e' => $winner, 'r' => $roundId]) === null) {
            throw new \LogicException("The winner of a round must be an empire of it (empire $winner is not in round $roundId)");
        }
        if (!$this->rounds->close($roundId, $winner, $reason)) {
            return false;
        }
        $this->pending[$roundId] = true;
        return true;
    }

    /**
     * The date a round starting at $from ends on a set day (round.ends_on_day): the end of the first such day at least
     * $minDays days later. Days 1 to 28 exist in every month, so the maths needs no month lengths; the end of day d is
     * midnight starting day d+1, which gmmktime() carries over a month's end.
     * @param int $day 1 to 28 @param int $minDays at least 1
     */
    public static function endOfSetDay(int $from, int $day, int $minDays): int
    {
        $year = (int)gmdate('Y', $from);
        $month = (int)gmdate('n', $from);
        $least = $from + $minDays * 86400;
        while (true) {
            $end = gmmktime(0, 0, 0, $month++, $day + 1, $year);
            if ($end >= $least) {
                return $end;
            }
        }
    }
}
