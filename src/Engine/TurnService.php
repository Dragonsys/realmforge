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
 * The DailyTurns model: turns accrue on a schedule, banked up to a cap; spending one runs one tick of the ruleset
 * with the chosen focus action. (ContinuousWithActions and WorldCalendar arrive in phase 5.)
 */
final class TurnService
{
    /** Most turns one request may spend. */
    public const MAX_AT_ONCE = 100;

    /** Events worth keeping in the empire's own news, beyond the summary of each request. */
    private const NEWSWORTHY = ['famine', 'unpaid', 'unrest_worse', 'unrest_better'];

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private NewsService $news,
        private Protection $protection,
        private Clock $clock,
    ) {}

    /** Minutes between two turns handed out: a day divided by turns_per_day. */
    public function accrualMinutes(): int
    {
        return max(1, intdiv(1440, max(1, $this->ruleset->pace()['turns_per_day'])));
    }

    /**
     * Hand out $cycles turns to every empire in the active rounds of this ruleset, up to max_turns, in one UPDATE.
     * @return int empires that gained turns
     */
    public function accrue(int $cycles): int
    {
        if ($this->ruleset->turnModel() !== TurnModel::DailyTurns || $cycles < 1) {
            return 0;
        }
        $now = $this->clock->now();
        return $this->db->execute(
            "UPDATE empires e JOIN rounds r ON r.round_id = e.round_id
             SET e.turns = LEAST(:max, e.turns + :cycles)
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2
               AND e.turns < :max2",
            ['max' => $this->ruleset->pace()['max_turns'], 'cycles' => $cycles, 'ruleset' => $this->ruleset->key(),
                'now' => $now, 'now2' => $now, 'max2' => $this->ruleset->pace()['max_turns']]
        );
    }

    /** Turns one use of the action costs (1 for a plain turn with no focus). */
    public function cost(?string $action): int
    {
        return $action === null ? 1 : (int)($this->ruleset->actions()[$action]['turns'] ?? 1);
    }

    /**
     * Spend turns: run the action $times, one tick each, all in one transaction.
     *
     * @return list<array{event:string, params:array<string,int|float|string>}> the ticks' events, added up
     * @throws GameError not_daily, unknown, bad_count, no_turns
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
                $report = $this->ruleset->tick($e->state, new TickContext($action, 1.0, $this->protection->active($e), $now));
                $e->state = $report->state;
                $e->turns -= $cost;
                $e->turnsUsed += $cost;
                foreach ($report->events() as $event) {
                    $events[] = $event;
                }
            }
            $e->lastTurnAt = $now;
            $summary = self::sum($events);
            $this->news->post($e->roundId, $e->id, 'turns', ['turns' => $cost * $times, 'action' => $action ?? ''],
                false, $e->name);
            foreach ($summary as $event) {
                if (in_array($event['event'], self::NEWSWORTHY, true)) {
                    $this->news->post($e->roundId, $e->id, $event['event'], $event['params'], false, $e->name);
                }
            }
            $events = $summary;
        });
        return $events;
    }

    /**
     * Add up events that differ only in their numbers: three 'produced food' events become one with the amounts
     * summed. Unrest moves keep only the last level reached.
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
                $params[$k] = is_string($v) || $k === 'capacity' || !isset($totals[$id]) || is_string($before) ? $v : $before + $v;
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
