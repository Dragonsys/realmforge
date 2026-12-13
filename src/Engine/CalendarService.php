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
     * @param array<string,mixed> $units an order's or attack's units; empty otherwise
     * @throws GameError not_calendar, bad_slot, unknown, bad_count, wrong_unit, no_target, too_far
     */
    public function plan(int $empireId, int $day, int $slot, string $action, array $units = [], ?int $target = null): int
    {
        if (!$this->enabled()) {
            throw new GameError('not_calendar');
        }
        $pace = $this->ruleset->pace();
        if ($slot < 0 || $slot >= $pace['actions_per_day']) {
            throw new GameError('bad_slot');
        }
        if (isset($this->ruleset->orders()[$action])) {
            $units = $this->orders->checkUnits($action, $units);
            $target = null;
        } elseif (isset($this->ruleset->attackTypes()[$action])) {
            $units = $this->combat->checkUnits($action, $units);
            if ($target === null) {
                throw new GameError('no_target');
            }
        } elseif (isset($this->ruleset->ops()[$action])) {
            $units = [];
            if ($this->ruleset->ops()[$action]['target'] === 'self') {
                $target = null;
            } elseif ($target === null) {
                throw new GameError('no_target');
            }
        } elseif (isset($this->ruleset->actions()[$action])) {
            $units = [];
            $target = null;
        } else {
            throw new GameError('unknown', ['item' => $action]);
        }
        if ($target === $empireId) {
            throw new GameError('self_target');
        }
        $planned = $day;
        $this->empires->change($empireId, function (Empire $e) use (&$planned, $slot, $action, $units, $target, $pace): void {
            $open = (int)$e->worldDay + 1;
            $planned = max($planned, $open);
            $ahead = max(1, (int)$pace['queue_days']);
            if ($planned > $open + $ahead - 1) {
                throw new GameError('too_far', ['days' => $ahead]);
            }
            $params = (string)json_encode(['units' => $units === [] ? new \stdClass() : $units, 'target' => $target],
                JSON_THROW_ON_ERROR);
            $this->db->execute(
                'INSERT INTO empire_plans (empire_id, day, slot, action_key, params) VALUES (:e, :d, :s, :a, :p)
                 ON DUPLICATE KEY UPDATE action_key = :a2, params = :p2',
                ['e' => $e->id, 'd' => $planned, 's' => $slot, 'a' => $action, 'p' => $params, 'a2' => $action, 'p2' => $params]
            );
        });
        return $planned;
    }

    /** Remove a plan; the slot is auto-played again. */
    public function cancel(int $empireId, int $day, int $slot): void
    {
        $this->db->execute(
            'DELETE FROM empire_plans WHERE empire_id = :e AND day = :d AND slot = :s',
            ['e' => $empireId, 'd' => $day, 's' => $slot]
        );
    }

    /**
     * The empire's plans, soonest first.
     * @return list<array{day:int, slot:int, action:string, units:array<string,int>, target:?int}>
     */
    public function plans(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT day, slot, action_key, params FROM empire_plans WHERE empire_id = :e ORDER BY day, slot',
            ['e' => $empireId]
        ) as $row) {
            $params = json_decode((string)$row['params'], true);
            $units = is_array($params['units'] ?? null) ? $params['units'] : [];
            $out[] = ['day' => (int)$row['day'], 'slot' => (int)$row['slot'], 'action' => (string)$row['action_key'],
                'units' => array_map('intval', $units),
                'target' => isset($params['target']) ? (int)$params['target'] : null];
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
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND e.world_day IS NOT NULL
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
     * @param array{action:string, units:array<string,int>, target:?int} $plan
     * @throws GameError when it can't go
     */
    private function send(Empire $e, array $plan, int $at): void
    {
        $key = $plan['action'];
        if (isset($this->ruleset->orders()[$key])) {
            $this->orders->dispatch($e, $key, $plan['units'], $at);
        } elseif (isset($this->ruleset->attackTypes()[$key])) {
            $this->combat->sendPlanned($e, $key, $plan['units'], (int)$plan['target'], $at);
        } elseif (isset($this->ruleset->ops()[$key])) {
            $this->ops->castPlanned($e, $key, $plan['target'], $at);
        } else {
            throw new GameError('unknown', ['item' => $key]);
        }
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
                $this->turns->payAction($e, $action);
                $report = $this->ruleset->tick($e->state, $this->turns->context($action, $scale, $e, $end));
                $this->turns->apply($e, $report);
                $this->turns->actionEffects($e, $action, $end);
                array_push($events, ...$report->events());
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
