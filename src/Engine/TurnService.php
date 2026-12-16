<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Core\SystemRandom;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;
use RealmForge\Shared\Pools\PoolsService;

/**
 * Turns and ticks for two of the turn models (docs/REALMFORGE_PLAN.md#turn-models):
 *
 * - DailyTurns: turns accrue on a schedule, banked up to a cap; spending one runs one tick of the ruleset with the
 *   chosen focus action.
 * - ContinuousWithActions: action turns accrue the same way (they pay for orders); a timed task runs the economy tick
 *   for every empire that is due, each empire in its own transaction, and records how far it got (ticked_at), so a
 *   tick is never applied twice and missed ticks are caught up.
 *
 * WorldCalendar is CalendarService.
 */
final class TurnService
{
    /** Most turns one request may spend. */
    public const MAX_AT_ONCE = 100;

    /** Most empires one economy run ticks; the rest wait for the next run. */
    public const ECONOMY_BATCH = 200;

    /** Most economy ticks one empire catches up in one run. */
    public const MAX_CATCH_UP = 144;

    /** The kinds of tick `empire.turn_ended` reports. */
    public const TICKS = ['turn', 'economy', 'day', 'nightly'];

    /** Events worth keeping in the empire's own news, beyond the summary of each request. */
    public const NEWSWORTHY = ['famine', 'unpaid', 'unrest_worse', 'unrest_better'];

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private NewsService $news,
        private Protection $protection,
        private Clock $clock,
        private ?Hooks $hooks = null,
        public readonly Random $random = new SystemRandom(),
        private ?WorldService $world = null,
    ) {
        $this->dayClock = DayClock::of($ruleset);
    }

    /** The round pools, when the ruleset has them (set by Game). */
    public ?PoolsService $pools = null;

    /** The ruleset's daily clock (`pace.clock`), or null: turns then accrue through the day, as in DailyTurns. */
    public readonly ?DayClock $dayClock;

    /**
     * Keep a tick's or the nightly run's new state, settle its pool payments, and pay treaty tribute from its income;
     * then tell the modules that listen to `empire.turn_ended` (see turnEnded()). Every tick of every turn model goes
     * through here: a spent turn and the plain ticks an attack, op or module move pays for (`turn`), an economy tick
     * (`economy`), a calendar slot (`day`) and the nightly run (`nightly`).
     *
     * @param string $kind one of TICKS
     * @param ?string $action the focus action the tick ran with, or null for a plain tick
     */
    public function apply(Empire $e, TickReport $report, string $kind = 'turn', ?string $action = null): void
    {
        $before = $e->state->resources;
        $e->state = $report->state;
        $this->settlePools($e, $report->pools());
        $this->payTribute($e, $before);
        $this->turnEnded($e, $report, $kind, $action);
    }

    /**
     * Fire `empire.turn_ended` with the tick's `kind`, the empire and round ids, the action and the tick's events, and
     * a `change` (EmpireChanges) each listener adds to through its module's context. The change is applied after the
     * last listener, on the empire's state, inside the empire's transaction: a failed turn rolls it back with the rest.
     * A listener that throws is logged and skipped, as at every point, and what it had asked for is dropped; the turn
     * goes on. Nothing is built unless a module listens, so a game without one pays one array lookup for each tick.
     */
    private function turnEnded(Empire $e, TickReport $report, string $kind, ?string $action): void
    {
        if ($this->hooks === null || !$this->hooks->has('empire.turn_ended')) {
            return;
        }
        $change = new EmpireChanges($e, $this->ruleset, $this->db, $this->news, $this->empires, $this->clock->now());
        $this->hooks->fire('empire.turn_ended', ['kind' => $kind, 'empire_id' => $e->id, 'round_id' => $e->roundId,
            'action' => $action, 'events' => $report->events(), 'change' => $change], $change->discard(...));
        $change->apply();
    }

    /**
     * Inside the empire's change, after a tick: for each active treaty whose terms for the empire's side carry a
     * `tribute`, that share of what each resource gained in the tick goes to the partner. It waits in tribute_due until
     * the partner's next change (EmpireService), and adds to the treaty's running total in treaty_tribute.
     * @param array<string,int> $before the resources before the tick
     */
    private function payTribute(Empire $e, array $before): void
    {
        $treaties = $this->ruleset->treaties();
        if (!Treaties::hasTribute($treaties)) {
            return;
        }
        $gained = $e->state->resources;
        $resources = $gained;
        foreach ($this->empires->partners($e->id) as $p) {
            foreach (Treaties::tribute(Treaties::apply($treaties[$p['type']] ?? [], $p['terms']), $p['role'], array_keys($this->ruleset->resources())) as $res => $share) {
                $n = min($resources[$res] ?? 0, (int)floor(max(0, ($gained[$res] ?? 0) - ($before[$res] ?? 0)) * $share));
                if ($n <= 0) {
                    continue;
                }
                $resources[$res] -= $n;
                $this->db->execute('INSERT INTO tribute_due (empire_id, resource, amount) VALUES (:e, :r, :n)',
                    ['e' => $p['empire_id'], 'r' => $res, 'n' => $n]);
                $this->db->execute(
                    'INSERT INTO treaty_tribute (treaty_id, payer_id, resource, amount) VALUES (:t, :p, :r, :n)
                     ON DUPLICATE KEY UPDATE amount = amount + :n2',
                    ['t' => $p['treaty_id'], 'p' => $e->id, 'r' => $res, 'n' => $n, 'n2' => $n]
                );
            }
        }
        $e->state = $e->state->with(['resources' => $resources]);
    }

    /**
     * Inside the empire's change: pay into each pool (above 0) or out of it to the empire (below 0, up to what the
     * pool holds), into the empire's resource of the pool's kind. The empire is locked already, then the pool.
     * @param array<string,int> $moves
     */
    public function settlePools(Empire $e, array $moves): void
    {
        if ($moves === []) {
            return;
        }
        $pools = $this->pools ?? throw new \LogicException('This ruleset has no round pools');
        foreach ($moves as $pool => $n) {
            if ($n > 0) {
                $pools->add($e->roundId, $pool, $n);
            } elseif ($n < 0) {
                $paid = $pools->take($e->roundId, $pool, -$n);
                $e->state = Costs::receive($e->state, [$pools->resource($pool) => $paid]);
            }
        }
    }

    /** The context for one tick of this empire, with the engine's dice and its round's numbers. */
    public function context(?string $action, float $scale, Empire $e, int $now): TickContext
    {
        return new TickContext($action, $scale, $this->protection->active($e), $now, $this->random,
            $this->world?->of($e->roundId) ?? new World(), false,
            $this->ruleset->treaties() === [] ? [] : $this->empires->partners($e->id));
    }

    /**
     * Minutes between two turns handed out: a day divided by turns_per_day (or action_turns_per_day). With a daily
     * clock, a day: its turns come together.
     */
    public function accrualMinutes(): int
    {
        return $this->dayClock !== null ? 1440 : max(1, intdiv(1440, max(1, $this->perDay())));
    }

    /** How many turns come with each hand-out: one, or with a daily clock a day's turns. */
    public function turnsPerHandOut(): int
    {
        return $this->dayClock->perDay ?? 1;
    }

    /** True when this turn model hands out turns on a schedule. */
    public function accrues(): bool
    {
        return $this->ruleset->turnModel() !== TurnModel::WorldCalendar;
    }

    /** True when turns that are not spent stay in store (up to the cap): not with a daily clock whose `bank` is false. */
    public function banks(): bool
    {
        return $this->accrues() && ($this->dayClock->bank ?? true);
    }

    /** False when spending a turn runs no economy tick (`pace.clock.tick`): the economy runs in the nightly run. */
    public function ticks(): bool
    {
        return $this->dayClock->tick ?? true;
    }

    /** What the clock's turns are counted in, `turns` or `minutes`. */
    public function unit(): string
    {
        return $this->dayClock->unit ?? 'turns';
    }

    /** Seconds until a daily clock's next refill, or null without a clock. */
    public function refillIn(): ?int
    {
        $now = $this->clock->now();
        return $this->dayClock === null ? null : max(0, $this->dayClock->nextRefill($now) - $now);
    }

    /**
     * The empire's clock for display and the API: `unit`, `left` (its turns), `per_day`, `resets_at` and `shows_at`
     * (DayClock::status()). Null without a daily clock.
     * @return ?array{unit:string, left:int, per_day:int, resets_at:int, shows_at:?int}
     */
    public function clockStatus(int $turns): ?array
    {
        return $this->dayClock?->status($turns, $this->clock->now());
    }

    /** Most turns an empire may bank. */
    public function maxTurns(): int
    {
        $pace = $this->ruleset->pace();
        return (int)($this->ruleset->turnModel() === TurnModel::DailyTurns ? $pace['max_turns'] : ($pace['max_action_turns'] ?? 0));
    }

    private function perDay(): int
    {
        $pace = $this->ruleset->pace();
        return (int)($this->ruleset->turnModel() === TurnModel::DailyTurns ? $pace['turns_per_day'] : ($pace['action_turns_per_day'] ?? 1));
    }

    /**
     * Hand out $cycles turns (or action turns) to every empire in the active rounds of this ruleset, up to the cap,
     * in one UPDATE.
     * @return int empires that gained turns
     */
    public function accrue(int $cycles): int
    {
        if (!$this->accrues() || $cycles < 1 || $this->dayClock !== null) {
            return 0;
        }
        $now = $this->clock->now();
        $failed = [];
        if ($this->ruleset->turnModel() === TurnModel::DailyTurns && $this->ruleset->hasAutoplay()) {
            // the turns that would run over the cap are played for the empire first (#141)
            $max = $this->maxTurns();
            $failed = $this->playUnused($this->db->fetchAll(
                "SELECT e.empire_id FROM empires e JOIN rounds r ON r.round_id = e.round_id
                 WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2
                   AND e.status = 'active' AND e.turns + :cycles > :max ORDER BY e.empire_id",
                ['ruleset' => $this->ruleset->key(), 'now' => $now, 'now2' => $now, 'cycles' => $cycles, 'max' => $max]
            ), static fn(Empire $e): int => $e->turns + $cycles - $max);
        }
        $gained = $this->db->execute(
            "UPDATE empires e JOIN rounds r ON r.round_id = e.round_id
             SET e.turns = LEAST(:max, e.turns + :cycles)
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2
               AND e.status = 'active' AND e.turns < :max2",
            ['max' => $this->maxTurns(), 'cycles' => $cycles, 'ruleset' => $this->ruleset->key(),
                'now' => $now, 'now2' => $now, 'max2' => $this->maxTurns()]
        );
        if ($failed !== []) {
            throw new \RuntimeException('gave turns to ' . $gained . ' empire(s), failed ' . implode('; ', $failed));
        }
        return $gained;
    }

    /**
     * The daily clock's refill (the timed task `clock`, every minute): each empire of the active rounds whose
     * `clock_day` is before today's gets its turns, in one UPDATE. Without `bank` its turns become exactly
     * turns_per_day; with it a day's turns are added for each day missed (up to the days it takes to fill the bank),
     * up to max_turns. `clock_day` moves to today, so a second run in the same day, or after cron was down, gives
     * nothing twice. Turns an empire would lose are played for it first (see playUnused()).
     * @return int empires refilled
     */
    public function refill(): int
    {
        $clock = $this->dayClock;
        if ($clock === null) {
            return 0;
        }
        $now = $this->clock->now();
        $today = $clock->day($now);
        // the day numbers and counts below are whole numbers made here, so they go into the SQL as they are
        $rounds = "SELECT r.round_id FROM rounds r WHERE r.status = 'active' AND r.ruleset = :ruleset
                   AND r.starts_at <= :now AND r.ends_at > :now2";
        $where = ['ruleset' => $this->ruleset->key(), 'now' => $now, 'now2' => $now];
        $max = $this->maxTurns();
        $gain = $clock->perDay . ' * LEAST(' . $today . ' - e.clock_day, ' . $clock->catchUpDays() . ')';
        $failed = [];
        if ($clock->tick && $this->ruleset->hasAutoplay()) {
            $due = $this->db->fetchAll(
                "SELECT e.empire_id FROM empires e WHERE e.round_id IN ($rounds) AND e.status = 'active' AND e.clock_day < $today
                   AND " . ($clock->bank ? "e.turns + $gain > $max" : 'e.turns > 0') . ' ORDER BY e.empire_id',
                $where
            );
            $failed = $this->playUnused($due, function (Empire $e) use ($clock, $today, $max): int {
                $day = (int)$this->db->fetchValue('SELECT clock_day FROM empires WHERE empire_id = :e', ['e' => $e->id]);
                if ($day >= $today) {
                    return 0; // another run refilled it since
                }
                return $clock->bank ? $e->turns + $clock->perDay * min($today - $day, $clock->catchUpDays()) - $max : $e->turns;
            });
        }
        // clock_day is set last: an UPDATE reads a column it has not changed yet when it sets the ones before it
        $refilled = $this->db->execute(
            'UPDATE empires e SET e.turns = ' . ($clock->bank ? "LEAST($max, e.turns + $gain)" : (string)$clock->perDay)
            . ", e.clock_day = $today WHERE e.round_id IN ($rounds) AND e.status = 'active' AND e.clock_day < $today",
            $where
        );
        if ($failed !== []) {
            throw new \RuntimeException('refilled ' . $refilled . ' empire(s), failed ' . implode('; ', $failed));
        }
        return $refilled;
    }

    /**
     * Turns an empire would lose, played for it instead (#141): at the clock's refill without `bank`, or over
     * max_turns when turns accrue. Each is one tick with the action the ruleset's autoAction() names, as the calendar
     * plays a slot nothing was planned for. A ruleset with no automatic action loses them as before. Each empire is
     * changed in its own transaction (the timed task runs outside one), and the amount is worked out again with the
     * empire locked. One empire failing does not stop the others.
     * @param list<array<string,mixed>> $rows empires that may lose turns (empire_id)
     * @param callable(Empire):int $lost how many turns the locked empire would lose
     * @return list<string> what went wrong, one line for each empire that failed
     */
    private function playUnused(array $rows, callable $lost): array
    {
        $failed = [];
        foreach ($rows as $row) {
            try {
                $this->empires->change((int)$row['empire_id'], function (Empire $e) use ($lost): void {
                    $this->playAuto($e, min($e->turns, $lost($e)));
                });
            } catch (\Throwable $ex) {
                $failed[] = "empire {$row['empire_id']}: {$ex->getMessage()}";
            }
        }
        return $failed;
    }

    /**
     * Inside the empire's change: play up to $turns of its turns with the ruleset's automatic action, one tick for
     * each use, paid for like a spent turn (the action's cost in resources and in turns; a plain tick when the empire
     * cannot pay for the action or too few turns are left for it). The turns count as used, but not as a visit: the
     * empire's `last_turn_at` stays, so it still looks idle. Nothing is played when autoAction() names none.
     * @return int turns played
     */
    private function playAuto(Empire $e, int $turns): int
    {
        $now = $this->clock->now();
        $played = 0;
        $events = [];
        $action = null;
        while ($turns > 0) {
            $action = $this->ruleset->autoAction($e->state);
            if ($action === null || !isset($this->ruleset->actions()[$action])) {
                break; // no automatic action: the turns are lost
            }
            if (!$this->canPayAction($e, $action) || $this->cost($action) > $turns) {
                $action = null;
            }
            $cost = $this->cost($action);
            $this->payAction($e, $action);
            $report = $this->ruleset->tick($e->state, $this->context($action, 1.0, $e, $now));
            $this->apply($e, $report, 'turn', $action);
            $this->actionEffects($e, $action, $now);
            $e->turns -= $cost;
            $e->turnsUsed += $cost;
            $turns -= $cost;
            $played += $cost;
            array_push($events, ...$report->events());
        }
        if ($played > 0) {
            $this->news->post($e->roundId, $e->id, 'turns_auto', ['turns' => $played], false, $e->name);
            $this->postNewsworthy($e, $events);
        }
        return $played;
    }

    /** Turns one use of the action costs (1 for a plain turn with no focus). */
    public function cost(?string $action): int
    {
        return $action === null ? 1 : (int)($this->ruleset->actions()[$action]['turns'] ?? 1);
    }

    /**
     * What a cost in turns comes to this time: a whole number as it is, or a range `[low, high]` rolled once with the
     * engine's dice (both ends can come up).
     * @param int|array{0:int, 1:int} $turns
     */
    public function roll(int|array $turns): int
    {
        if (!is_array($turns)) {
            return $turns;
        }
        [$low, $high] = $turns;
        return $low >= $high ? $low : min($high, $low + (int)floor($this->random->between(0, $high - $low + 1)));
    }

    /**
     * Inside an empire's change: roll a cost that may be a range and pay it (see pay()).
     * @param int|array{0:int, 1:int} $cost
     * @return int the turns charged
     * @throws GameError no_turns
     */
    public function charge(Empire $e, int|array $cost): int
    {
        $turns = $this->roll($cost);
        $this->pay($e, $turns);
        return $turns;
    }

    /**
     * Inside the empire's change, before the tick of one use of a focus action: pay its resource `cost`.
     * @throws GameError not_enough
     */
    public function payAction(Empire $e, ?string $action): void
    {
        $cost = $action === null ? [] : ($this->ruleset->actions()[$action]['cost'] ?? []);
        if ($cost !== []) {
            $e->state = Costs::pay($e->state, Costs::times($cost, 1));
        }
    }

    /** True when the empire can pay one use of the action's resource cost. */
    public function canPayAction(Empire $e, ?string $action): bool
    {
        try {
            Costs::pay($e->state, Costs::times($action === null ? [] : ($this->ruleset->actions()[$action]['cost'] ?? []), 1));
            return true;
        } catch (GameError) {
            return false;
        }
    }

    /**
     * Inside the empire's change, after the tick of one use of a focus action: its timed `effects`, stored like an
     * op's (source "action:<key>") from $now, and folded into the state at once so the next tick sees them.
     */
    public function actionEffects(Empire $e, ?string $action, int $now): void
    {
        $effects = $e->state->effects;
        foreach ($action === null ? [] : ($this->ruleset->actions()[$action]['effects'] ?? []) as $fx) {
            $this->db->execute(
                'INSERT INTO empire_effects (empire_id, modifier, value, source, expires_at) VALUES (:e, :m, :v, :s, :until)',
                ['e' => $e->id, 'm' => (string)$fx['modifier'], 'v' => (float)$fx['value'], 's' => "action:$action",
                    'until' => $now + (int)$fx['minutes'] * 60]
            );
            EmpireStore::combine($effects, (string)$fx['modifier'], (float)$fx['value']);
        }
        $e->state = $e->state->with(['effects' => $effects]);
    }

    /**
     * Once a day: every empire with a +turns bonus in an active round of this ruleset gains that many turns (or loses
     * them, below 0), kept from 0 to the cap. The bonus is the one saved at the empire's last change.
     * @return int empires changed
     */
    public function dailyBonus(): int
    {
        if (!$this->accrues()) {
            return 0;
        }
        $now = $this->clock->now();
        return $this->db->execute(
            "UPDATE empires e JOIN rounds r ON r.round_id = e.round_id
             SET e.turns = LEAST(:max, GREATEST(0, e.turns + e.turn_bonus))
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2
               AND e.status = 'active' AND e.turn_bonus <> 0",
            ['max' => $this->maxTurns(), 'ruleset' => $this->ruleset->key(), 'now' => $now, 'now2' => $now]
        );
    }

    /**
     * Spend turns: run the action $times, one tick each, all in one transaction. Each use pays the action's
     * resource cost first and sets its timed effects after.
     *
     * @return list<array{event:string, params:array<string,int|float|string>}> the ticks' events, added up
     * @throws GameError not_daily, not_ticking, unknown, bad_count, no_turns, not_enough
     */
    public function spend(int $empireId, ?string $action, int $times): array
    {
        if ($this->ruleset->turnModel() !== TurnModel::DailyTurns) {
            throw new GameError('not_daily');
        }
        if (!$this->ticks()) {
            throw new GameError('not_ticking');
        }
        if ($action !== null && !isset($this->ruleset->actions()[$action])) {
            throw new GameError('unknown', ['item' => $action]);
        }
        if ($times < 1 || $times > self::MAX_AT_ONCE) {
            throw new GameError('bad_count');
        }
        $cost = $this->cost($action);
        $events = [];
        $this->empires->change($empireId, function (Empire $e) use ($action, $times, $cost, &$events): void {
            if ($e->turns < $cost * $times) {
                throw new GameError('no_turns', ['need' => $cost * $times, 'have' => $e->turns]);
            }
            $now = $this->clock->now();
            for ($i = 0; $i < $times; $i++) {
                $this->payAction($e, $action);
                $report = $this->ruleset->tick($e->state, $this->context($action, 1.0, $e, $now));
                $this->apply($e, $report, 'turn', $action);
                $this->actionEffects($e, $action, $now);
                $e->turns -= $cost;
                $e->turnsUsed += $cost;
                foreach ($report->events() as $event) {
                    $events[] = $event;
                }
            }
            $e->lastTurnAt = $now;
            $this->news->post($e->roundId, $e->id, 'turns', ['turns' => $cost * $times, 'action' => $action ?? ''],
                false, $e->name);
            $this->postNewsworthy($e, $events);
            $events = self::sum($events);
            $this->hooks?->fire('empire.turns_spent', ['empire_id' => $e->id, 'action' => $action, 'turns' => $cost * $times,
                'events' => $events]);
        });
        return $events;
    }

    /**
     * Inside an empire's change: pay $cost turns for an attack, op or order. In DailyTurns each turn runs a plain
     * economy tick, as every spent turn does (none with a daily clock whose `tick` is false); in ContinuousWithActions
     * they are action turns; a WorldCalendar empire pays with the day slot instead, so nothing here.
     * @throws GameError no_turns
     */
    public function pay(Empire $e, int $cost): void
    {
        $model = $this->ruleset->turnModel();
        if ($model === TurnModel::WorldCalendar || $cost < 1) {
            return;
        }
        if ($e->turns < $cost) {
            throw new GameError('no_turns', ['need' => $cost, 'have' => $e->turns]);
        }
        $now = $this->clock->now();
        if ($model === TurnModel::DailyTurns && $this->ticks()) {
            $events = [];
            for ($i = 0; $i < $cost; $i++) {
                $report = $this->ruleset->tick($e->state, $this->context(null, 1.0, $e, $now));
                $this->apply($e, $report, 'turn');
                array_push($events, ...$report->events());
            }
            $this->postNewsworthy($e, $events);
        }
        $e->turns -= $cost;
        $e->turnsUsed += $cost;
        $e->lastTurnAt = $now;
    }

    /**
     * ContinuousWithActions: run the economy tick for every empire that is due, oldest first, up to $limit empires.
     * Each empire is ticked in its own transaction, as often as whole ticks have passed since ticked_at (up to
     * MAX_CATCH_UP), never past its round's end. The ruleset's per-turn numbers are scaled by tick_minutes /
     * turn_minutes. One empire failing doesn't stop the others; the run then reports the failures.
     *
     * @return int empires ticked
     */
    public function economy(int $limit = self::ECONOMY_BATCH): int
    {
        if ($this->ruleset->turnModel() !== TurnModel::ContinuousWithActions) {
            return 0;
        }
        $pace = $this->ruleset->pace();
        $seconds = $pace['tick_minutes'] * 60;
        $scale = $pace['tick_minutes'] / $pace['turn_minutes'];
        $now = $this->clock->now();
        $due = $this->db->fetchAll(
            "SELECT e.empire_id, r.ends_at FROM empires e JOIN rounds r ON r.round_id = e.round_id
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :started AND e.status = 'active' AND e.ticked_at IS NOT NULL
               AND e.ticked_at <= LEAST(:now, r.ends_at) - :tick
             ORDER BY e.ticked_at, e.empire_id LIMIT " . max(1, min(1000, $limit)),
            ['ruleset' => $this->ruleset->key(), 'now' => $now, 'tick' => $seconds, 'started' => $now]
        );
        $ticked = 0;
        $failed = [];
        foreach ($due as $row) {
            $until = min($now, (int)$row['ends_at']);
            try {
                $this->empires->change((int)$row['empire_id'], function (Empire $e) use ($until, $seconds, $scale): void {
                    $ticks = min(self::MAX_CATCH_UP, intdiv($until - (int)$e->tickedAt, $seconds));
                    $events = [];
                    for ($i = 0; $i < $ticks; $i++) {
                        $e->tickedAt = (int)$e->tickedAt + $seconds;
                        $report = $this->ruleset->tick($e->state, $this->context(null, $scale, $e, (int)$e->tickedAt));
                        $this->apply($e, $report, 'economy');
                        array_push($events, ...$report->events());
                    }
                    $this->postNewsworthy($e, $events);
                });
                $ticked++;
            } catch (\Throwable $ex) {
                $failed[] = "empire {$row['empire_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('ticked ' . $ticked . ', failed ' . implode('; ', $failed));
        }
        return $ticked;
    }

    /**
     * Post the empire's newsworthy events (famine, unpaid upkeep, unrest), added up.
     * @param list<array{event:string, params:array<string,int|float|string>}> $events
     */
    public function postNewsworthy(Empire $e, array $events): void
    {
        foreach (self::sum($events) as $event) {
            if (in_array($event['event'], self::NEWSWORTHY, true)) {
                $this->news->post($e->roundId, $e->id, $event['event'], $event['params'], false, $e->name);
            }
        }
    }

    /**
     * Add up events that differ only in their numbers: three 'produced food' events become one with the amounts
     * summed. Unrest moves keep only the last level reached, and meter moves their last value.
     *
     * @param list<array{event:string, params:array<string,int|float|string>}> $events
     * @return list<array{event:string, params:array<string,int|float|string>}>
     */
    public static function sum(array $events): array
    {
        /** @var array<string,string> $names event id => event key */
        $names = [];
        /** @var array<string,array<string,int|float|string>> $totals event id => added-up parameters */
        $totals = [];
        foreach ($events as $e) {
            $id = $e['event'];
            foreach ($e['params'] as $k => $v) {
                if (is_string($v) && !str_starts_with($e['event'], 'unrest_')) {
                    $id .= "|$k=$v";
                }
            }
            $names[$id] = $e['event'];
            $params = $totals[$id] ?? [];
            foreach ($e['params'] as $k => $v) {
                $before = $params[$k] ?? 0;
                $params[$k] = is_string($v) || $k === 'capacity' || $k === 'value' || !isset($totals[$id]) || is_string($before) ? $v : $before + $v;
            }
            $totals[$id] = $params;
        }
        $out = [];
        foreach ($totals as $id => $params) {
            $out[] = ['event' => $names[$id], 'params' => $params];
        }
        return $out;
    }
}
