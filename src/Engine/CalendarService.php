<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * The WorldCalendar model (docs/REALMFORGE_PLAN.md#turn-models). One in-game day passes every day_minutes for the whole
 * round; day 0 starts with the round. Each empire gets actions_per_day actions a day, which players plan ahead (up
 * to queue_days days). When a day is over, a timed task applies it to every empire, each in its own transaction:
 * one tick per action slot, with the planned action or, when nothing was planned, the ruleset's auto-play choice.
 * A planned order, attack or op is sent (or cast) at the end of its day instead of a tick. world_day records the last day applied, so a day is never applied twice
 * and missed days are caught up.
 *
 * Management steps are planned too (part 6 batch 3): `build:<building>` and `train:<unit>` with a count, `deal` with a
 * target, gives and wants, and `treaty:<type>` with a target and terms. They run at the end of their day like orders.
 * A plan may fill several slots in a row: an action, attack type or op with `days`, or a management step that costs
 * turns (`management`: that many slots). It runs in its last slot; the slots before it are busy, with a plain tick
 * and no auto-play. Slots run on from one day into the next.
 */
final class CalendarService
{
    /** Most empires one run advances; the rest wait for the next run. */
    public const BATCH = 200;

    /** Most days one empire catches up in one run. */
    public const MAX_DAYS = 30;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private OrderService $orders,
        private CombatService $combat,
        private OpService $ops,
        private TurnService $turns,
        private NewsService $news,
        private Clock $clock,
        private ?MilitaryService $military = null,
        private ?TradeService $trade = null,
        private ?DiplomacyService $diplomacy = null,
        private ?Management $management = null,
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->turnModel() === TurnModel::WorldCalendar;
    }

    /** Seconds in an in-game day. */
    public function dayLength(): int
    {
        return (int)$this->ruleset->pace()['day_minutes'] * 60;
    }

    /** The in-game day at $time in a round that starts at $roundStart (negative before the start). */
    public function dayAt(int $roundStart, int $time): int
    {
        return self::dayNumber($roundStart, $time, $this->dayLength());
    }

    /** The day number of $time, counting $length-second days from $start: rounded down, so -1 just before it. */
    public static function dayNumber(int $start, int $time, int $length): int
    {
        $since = $time - $start;
        return intdiv($since - ($since < 0 ? $length - 1 : 0), $length);
    }

    /** The world_day a new empire starts with: the day before the current one, so today is its first. */
    public static function startingDay(int $roundStart, int $now, int $length): int
    {
        return max(-1, self::dayNumber($roundStart, $now, $length) - 1);
    }

    /**
     * Plan an action, an order or attack (with its units), or an op for a day slot; an attack or a hostile op names
     * its target. A day that has already been applied moves to the next open day. Returns the day the plan went to.
     * Whether the attack or op may go ahead (caps, protection, agents, cost) is checked when it is sent.
     *
     * A plan that fills several slots starts at the slot given; any plan in its way is removed.
     *
     * @param array<string,mixed> $units an order's or attack's units; empty otherwise
     * @param array<string,mixed> $extra a management step's settings: count (build, train), gives and wants (deal),
     *     terms (treaty)
     * @throws GameError not_calendar, bad_slot, unknown, bad_count, wrong_unit, no_target, too_far, no_trade, bad_deal
     */
    public function plan(int $empireId, int $day, int $slot, string $action, array $units = [], ?int $target = null,
        array $extra = []): int
    {
        if (!$this->enabled()) {
            throw new GameError('not_calendar');
        }
        $pace = $this->ruleset->pace();
        $slots = (int)$pace['actions_per_day'];
        if ($slot < 0 || $slot >= $slots) {
            throw new GameError('bad_slot');
        }
        [$span, $params] = $this->checkPlan($action, $units, $target, $extra);
        if (($params['target'] ?? null) === $empireId) {
            throw new GameError('self_target');
        }
        $planned = $day;
        $this->empires->change($empireId, function (Empire $e) use (&$planned, $slot, $slots, $span, $action, $params, $pace): void {
            $open = (int)$e->worldDay + 1;
            $planned = max($planned, $open);
            $ahead = max(1, (int)$pace['queue_days']);
            $first = $planned * $slots + $slot;
            $last = $first + $span - 1;
            if (intdiv($last, $slots) > $open + $ahead - 1) {
                throw new GameError('too_far', ['days' => $ahead]);
            }
            for ($i = $first; $i <= $last; $i++) {
                $this->clear($e->id, intdiv($i, $slots), $i % $slots);
            }
            [$mainDay, $mainSlot] = [intdiv($last, $slots), $last % $slots];
            $this->db->execute(
                'INSERT INTO empire_plans (empire_id, day, slot, action_key, params) VALUES (:e, :d, :s, :a, :p)',
                ['e' => $e->id, 'd' => $mainDay, 's' => $mainSlot, 'a' => $action,
                    'p' => (string)json_encode($params, JSON_THROW_ON_ERROR)]
            );
            for ($i = $first; $i < $last; $i++) {
                $this->db->execute(
                    "INSERT INTO empire_plans (empire_id, day, slot, action_key, params, main_day, main_slot)
                     VALUES (:e, :d, :s, :a, '{}', :md, :ms)",
                    ['e' => $e->id, 'd' => intdiv($i, $slots), 's' => $i % $slots, 'a' => $action, 'md' => $mainDay, 'ms' => $mainSlot]
                );
            }
        });
        return $planned;
    }

    /**
     * What a plan holds, and how many slots it fills.
     * @param array<string,mixed> $units @param array<string,mixed> $extra
     * @return array{0:int, 1:array<string,mixed>}
     * @throws GameError unknown, bad_count, wrong_unit, no_target, no_trade, bad_deal
     */
    private function checkPlan(string $action, array $units, ?int $target, array $extra): array
    {
        [$kind, $item] = str_contains($action, ':') ? explode(':', $action, 2) : [$action, ''];
        $days = static fn(array $def): int => max(1, (int)($def['days'] ?? 1));
        $needsTarget = static fn(?int $t): int => $t ?? throw new GameError('no_target');
        $count = static function (array $x): int {
            $n = (int)($x['count'] ?? 0);
            EmpireService::checkCount($n);
            return $n;
        };
        return match (true) {
            isset($this->ruleset->orders()[$action]) => [1, ['units' => $this->orders->checkUnits($action, $units), 'target' => null]],
            isset($this->ruleset->attackTypes()[$action]) => [$days($this->ruleset->attackTypes()[$action]),
                ['units' => $this->combat->checkUnits($action, $units), 'target' => $needsTarget($target)]],
            isset($this->ruleset->ops()[$action]) => [$days($this->ruleset->ops()[$action]), ['units' => [],
                'target' => $this->ruleset->ops()[$action]['target'] === 'self' ? null : $needsTarget($target)]],
            isset($this->ruleset->actions()[$action]) => [$days($this->ruleset->actions()[$action]), ['units' => [], 'target' => null]],
            $kind === 'build' && isset($this->ruleset->buildings()[$item]) => [$this->span('build'), ['count' => $count($extra)]],
            $kind === 'train' && isset($this->ruleset->units()[$item]) => [$this->span('train'), ['count' => $count($extra)]],
            $action === 'deal' => [$this->span('trade'), $this->checkDeal($needsTarget($target), $extra)],
            $kind === 'treaty' && isset($this->ruleset->treaties()[$item]) => [$this->span('treaty'),
                ['target' => $needsTarget($target), 'terms' => is_array($extra['terms'] ?? null) ? $extra['terms'] : []]],
            default => throw new GameError('unknown', ['item' => $action]),
        };
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     * @throws GameError no_trade, bad_deal, not_tradable
     */
    private function checkDeal(int $target, array $extra): array
    {
        if ($this->ruleset->trade() === null) {
            throw new GameError('no_trade');
        }
        $gives = is_array($extra['gives'] ?? null) ? array_map('intval', $extra['gives']) : [];
        $wants = is_array($extra['wants'] ?? null) ? array_map('intval', $extra['wants']) : [];
        if (array_filter($gives) === [] || array_filter($wants) === []) {
            throw new GameError('bad_deal');
        }
        foreach (array_keys(array_filter($gives) + array_filter($wants)) as $key) {
            if (isset($this->ruleset->resources()[$key]) && !MarketService::tradable($this->ruleset, (string)$key)) {
                throw new GameError('not_tradable', ['item' => (string)$key]);
            }
        }
        return ['target' => $target, 'gives' => array_filter($gives), 'wants' => array_filter($wants)];
    }

    private function span(string $kind): int
    {
        return $this->management?->slots($kind) ?? 1;
    }

    /** Remove a plan, and every slot of it when it fills several; its slots are auto-played again. */
    public function cancel(int $empireId, int $day, int $slot): void
    {
        $this->clear($empireId, $day, $slot);
    }

    /** Remove the plan that holds or fills a slot, with all its slots. */
    private function clear(int $empireId, int $day, int $slot): void
    {
        $row = $this->db->fetchOne('SELECT main_day, main_slot FROM empire_plans WHERE empire_id = :e AND day = :d AND slot = :s',
            ['e' => $empireId, 'd' => $day, 's' => $slot]);
        if ($row === null) {
            return;
        }
        [$md, $ms] = $row['main_day'] === null ? [$day, $slot] : [(int)$row['main_day'], (int)$row['main_slot']];
        $this->db->execute(
            'DELETE FROM empire_plans WHERE empire_id = :e AND ((day = :d AND slot = :s) OR (main_day = :d2 AND main_slot = :s2))',
            ['e' => $empireId, 'd' => $md, 's' => $ms, 'd2' => $md, 's2' => $ms]
        );
    }

    /**
     * The empire's plans, soonest first.
     * The empire's plans, soonest first. A slot that a longer plan fills has `part_of` [day, slot] of that plan.
     * @return list<array{day:int, slot:int, action:string, units:array<string,int>, target:?int, count:int,
     *     gives:array<string,int>, wants:array<string,int>, terms:array<string,mixed>, part_of:?array{0:int, 1:int}}>
     */
    public function plans(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT day, slot, action_key, params, main_day, main_slot FROM empire_plans WHERE empire_id = :e ORDER BY day, slot',
            ['e' => $empireId]
        ) as $row) {
            $params = json_decode((string)$row['params'], true);
            $params = is_array($params) ? $params : [];
            $map = static fn(string $k): array => is_array($params[$k] ?? null) ? array_map('intval', $params[$k]) : [];
            $out[] = ['day' => (int)$row['day'], 'slot' => (int)$row['slot'], 'action' => (string)$row['action_key'],
                'units' => $map('units'), 'target' => isset($params['target']) ? (int)$params['target'] : null,
                'count' => (int)($params['count'] ?? 0), 'gives' => $map('gives'), 'wants' => $map('wants'),
                'terms' => is_array($params['terms'] ?? null) ? $params['terms'] : [],
                'part_of' => $row['main_day'] === null ? null : [(int)$row['main_day'], (int)$row['main_slot']]];
        }
        return $out;
    }

    /**
     * Apply every finished day to every empire that is behind, up to $limit empires and MAX_DAYS days each. Days end
     * no later than the round. One empire failing doesn't stop the others; the run then reports the failures.
     * @return int empires advanced
     */
    public function advance(int $limit = self::BATCH): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $now = $this->clock->now();
        $length = $this->dayLength();
        $behind = $this->db->fetchAll(
            "SELECT e.empire_id, r.starts_at, r.ends_at FROM empires e JOIN rounds r ON r.round_id = e.round_id
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND e.status = 'active' AND e.world_day IS NOT NULL
               AND r.starts_at + (e.world_day + 2) * :len <= LEAST(:now, r.ends_at)
             ORDER BY e.world_day, e.empire_id LIMIT " . max(1, min(1000, $limit)),
            ['ruleset' => $this->ruleset->key(), 'len' => $length, 'now' => $now]
        );
        $advanced = 0;
        $failed = [];
        foreach ($behind as $row) {
            $start = (int)$row['starts_at'];
            $finished = $this->dayAt($start, min($now, (int)$row['ends_at'])) - 1;
            try {
                $this->empires->change((int)$row['empire_id'], fn(Empire $e) => $this->applyDays($e, $start, $finished));
                $advanced++;
            } catch (\Throwable $ex) {
                $failed[] = "empire {$row['empire_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('advanced ' . $advanced . ', failed ' . implode('; ', $failed));
        }
        return $advanced;
    }

    /**
     * Send a planned order or attack, or cast a planned op, at the end of its day.
     * @param array{action:string, units:array<string,int>, target:?int, count:int, gives:array<string,int>,
     *     wants:array<string,int>, terms:array<string,mixed>} $plan
     * @throws GameError when it can't go
     */
    private function send(Empire $e, array $plan, int $at): void
    {
        $key = $plan['action'];
        [$kind, $item] = str_contains($key, ':') ? explode(':', $key, 2) : [$key, ''];
        if ($kind === 'build') {
            $this->empires->buildIn($e, $item, $plan['count']);
        } elseif ($kind === 'train' && $this->military !== null) {
            $this->military->trainIn($e, $item, $plan['count']);
        } elseif ($key === 'deal' && $this->trade !== null) {
            $this->trade->offerFrom($e, (int)$plan['target'], $plan['gives'], $plan['wants']);
        } elseif ($kind === 'treaty' && $this->diplomacy !== null) {
            $this->diplomacy->proposeNow($e->id, (int)$plan['target'], $item, $plan['terms']);
        } elseif (isset($this->ruleset->orders()[$key])) {
            $this->orders->dispatch($e, $key, $plan['units'], $at);
        } elseif (isset($this->ruleset->attackTypes()[$key])) {
            $this->combat->sendPlanned($e, $key, $plan['units'], (int)$plan['target'], $at);
        } elseif (isset($this->ruleset->ops()[$key])) {
            $this->ops->castPlanned($e, $key, $plan['target'], $at);
        } else {
            throw new GameError('unknown', ['item' => $key]);
        }
    }

    /**
     * One slot's tick, with its action (paid for) or none.
     * @param list<mixed> $events the day's events so far, added to
     */
    private function tickSlot(Empire $e, ?string $action, float $scale, int $end, array &$events): void
    {
        $this->turns->payAction($e, $action);
        $report = $this->ruleset->tick($e->state, $this->turns->context($action, $scale, $e, $end));
        $this->turns->apply($e, $report, 'day', $action);
        $this->turns->actionEffects($e, $action, $end);
        array_push($events, ...$report->events());
    }

    /** Inside the empire's change: apply its days up to $finished (at most MAX_DAYS of them). */
    private function applyDays(Empire $e, int $roundStart, int $finished): void
    {
        $first = (int)$e->worldDay + 1;
        $last = min($finished, $first + self::MAX_DAYS - 1);
        if ($last < $first) {
            return;
        }
        $plans = [];
        foreach ($this->plans($e->id) as $p) {
            $plans[$p['day']][$p['slot']] = $p;
        }
        $slots = (int)$this->ruleset->pace()['actions_per_day'];
        $scale = 1 / $slots;
        $events = [];
        $auto = 0;
        for ($day = $first; $day <= $last; $day++) {
            $end = $roundStart + ($day + 1) * $this->dayLength();
            for ($slot = 0; $slot < $slots; $slot++) {
                $plan = $plans[$day][$slot] ?? null;
                if ($plan !== null && $plan['part_of'] !== null) {
                    // a slot that a longer plan fills: a plain tick, and nothing plays itself
                    $this->tickSlot($e, null, $scale, $end, $events);
                    continue;
                }
                if ($plan !== null && !isset($this->ruleset->actions()[$plan['action']])) {
                    try {
                        $this->send($e, $plan, $end);
                        continue;
                    } catch (GameError $refused) {
                        // It can't go (too few units, a cap, a protected target...): the slot is auto-played instead.
                        $this->news->post($e->roundId, $e->id, 'plan_failed',
                            ['plan' => $plan['action'], 'day' => $day + 1, 'reason' => $refused->key], false, $e->name);
                        $plan = null;
                    }
                }
                $action = $plan['action'] ?? $this->ruleset->autoAction($e->state);
                if ($plan !== null && !$this->turns->canPayAction($e, $action)) {
                    // The planned action costs more than the empire holds: the slot is auto-played instead.
                    $this->news->post($e->roundId, $e->id, 'plan_failed',
                        ['plan' => (string)$action, 'day' => $day + 1, 'reason' => 'not_enough'], false, $e->name);
                    $plan = null;
                    $action = $this->ruleset->autoAction($e->state);
                }
                if (!$this->turns->canPayAction($e, $action)) {
                    $action = null; // an auto-played action the empire can't pay for: a plain tick
                }
                $auto += $plan === null ? 1 : 0;
                $this->tickSlot($e, $action, $scale, $end, $events);
            }
        }
        $this->db->execute('DELETE FROM empire_plans WHERE empire_id = :e AND day <= :d', ['e' => $e->id, 'd' => $last]);
        $e->worldDay = $last;
        $e->turnsUsed += ($last - $first + 1) * $slots;
        $e->lastTurnAt = $this->clock->now();
        $this->news->post($e->roundId, $e->id, 'days', ['first' => $first + 1, 'last' => $last + 1, 'auto' => $auto],
            false, $e->name);
        $this->turns->postNewsworthy($e, $events);
    }
}
