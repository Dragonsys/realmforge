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
    ) {}

    /** The round pools, when the ruleset has them (set by Game). */
    public ?PoolsService $pools = null;

    /** Keep a tick's or the nightly run's new state, settle its pool payments, and pay treaty tribute from its income. */
    public function apply(Empire $e, TickReport $report): void
    {
        $before = $e->state->resources;
        $e->state = $report->state;
        $this->settlePools($e, $report->pools());
        $this->payTribute($e, $before);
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

    /** Minutes between two turns handed out: a day divided by turns_per_day (or action_turns_per_day). */
    public function accrualMinutes(): int
    {
        return max(1, intdiv(1440, max(1, $this->perDay())));
    }

    /** True when this turn model hands out turns on a schedule. */
    public function accrues(): bool
    {
        return $this->ruleset->turnModel() !== TurnModel::WorldCalendar;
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
        if (!$this->accrues() || $cycles < 1) {
            return 0;
        }
        $now = $this->clock->now();
        return $this->db->execute(
            "UPDATE empires e JOIN rounds r ON r.round_id = e.round_id
             SET e.turns = LEAST(:max, e.turns + :cycles)
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2
               AND e.turns < :max2",
            ['max' => $this->maxTurns(), 'cycles' => $cycles, 'ruleset' => $this->ruleset->key(),
                'now' => $now, 'now2' => $now, 'max2' => $this->maxTurns()]
        );
    }

    /** Turns one use of the action costs (1 for a plain turn with no focus). */
    public function cost(?string $action): int
    {
        return $action === null ? 1 : (int)($this->ruleset->actions()[$action]['turns'] ?? 1);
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
               AND e.turn_bonus <> 0",
            ['max' => $this->maxTurns(), 'ruleset' => $this->ruleset->key(), 'now' => $now, 'now2' => $now]
        );
    }

    /**
     * Spend turns: run the action $times, one tick each, all in one transaction. Each use pays the action's
     * resource cost first and sets its timed effects after.
     *
     * @return list<array{event:string, params:array<string,int|float|string>}> the ticks' events, added up
     * @throws GameError not_daily, unknown, bad_count, no_turns, not_enough
     */
    public function spend(int $empireId, ?string $action, int $times): array
    {
        if ($this->ruleset->turnModel() !== TurnModel::DailyTurns) {
            throw new GameError('not_daily');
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
                $this->apply($e, $report);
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
     * economy tick, as every spent turn does; in ContinuousWithActions they are action turns; a WorldCalendar empire
     * pays with the day slot instead, so nothing here.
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
        if ($model === TurnModel::DailyTurns) {
            $events = [];
            for ($i = 0; $i < $cost; $i++) {
                $report = $this->ruleset->tick($e->state, $this->context(null, 1.0, $e, $now));
                $this->apply($e, $report);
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
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND e.ticked_at IS NOT NULL
               AND e.ticked_at <= LEAST(:now, r.ends_at) - :tick
             ORDER BY e.ticked_at, e.empire_id LIMIT " . max(1, min(1000, $limit)),
            ['ruleset' => $this->ruleset->key(), 'now' => $now, 'tick' => $seconds]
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
                        $this->apply($e, $report);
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
