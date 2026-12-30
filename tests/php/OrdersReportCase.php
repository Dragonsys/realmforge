<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Random;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Board;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\TurnOutcome;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * The common ground of the report tests (docs/ORDERS_PLAN.md#the-turn-report): a game of three or two seats on the board of
 * OrdersGameCase, with the fog and `reports.reveal` chosen by the test, and the ruleset's `settle()` hook leaving a note for each side
 * that has a unit on the board (and failing on demand, to see a settlement rolled back).
 *
 * The board is the 4 by 3 grid, columns 0 to 3 and rows 0 to 2 (`1_1` the lake, `2_0` and `1_2` hills), four neighbours a place, so with
 * a fog radius of 1 a unit sees its own place and the ones next to it.
 */
abstract class OrdersReportCase extends OrdersGameCase
{
    protected ?ReportNoter $noter = null;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->noter = new ReportNoter($config);
    }

    /**
     * Start a round of a game with these seats, each with the units it starts with (place => type), join a side to each, and return
     * them by seat.
     * @param array<string,array<string,string>> $seats seat => units
     * @param array<string,mixed> $changes more changes to the test ruleset
     * @return array<string,array{user:int, side:int, units:list<int>}>
     */
    protected function seats(array $seats, string $fog = 'explored', ?int $radius = 1, string $reveal = 'seen', array $changes = []): array
    {
        $map = Rulesets::load('orderstest')['map'];
        $map['rules']['fog'] = $fog === 'none' ? ['mode' => 'none'] : ['mode' => $fog, 'radius' => $radius];
        $this->start(['sides' => ['mode' => 'seats', 'seats' => array_map(static fn(array $units): array => ['start' => $units], $seats)],
            'map' => $map, 'reports' => ['reveal' => $reveal, 'keep' => 'round']] + $changes);
        $out = [];
        foreach (array_keys($seats) as $seat) {
            $out[$seat] = $this->join($seat);
        }
        return $out;
    }

    /** Write orders for a side's units: unit index => the order. @param array{user:int, side:int, units:list<int>} $who @param array<int,OrderDraft|array<string,mixed>> $orders */
    protected function order(array $who, int $index, string $type, ?string $to = null, ?string $at = null, ?string $from = null, array $retreat = []): void
    {
        $this->game->book->set($this->round, $who['side'], [new OrderDraft($who['units'][$index], $type, $to, $at, $from, $retreat)]);
    }

    /**
     * A side's report of a turn as stored.
     * @param array{user:int, side:int, units:list<int>} $who
     * @return array<string,mixed>
     */
    protected function report(array $who, int $turn = 1): array
    {
        return $this->game->reports->one($this->round, $who['side'], $turn) ?? [];
    }

    /**
     * What a report's events say, as "kind a>b" (a place that is hidden is "?") with each party's side and type as "side:type" ("?" for one not seen).
     * @param array<string,mixed> $report
     * @return list<string>
     */
    protected static function seen(array $report): array
    {
        return array_map(static fn(array $e): string => sprintf('%s %s>%s %s', $e['kind'], $e['place_a'] ?? '?', $e['place_b'] ?? '?',
            implode(',', array_map(static fn(?array $p): string => $p === null ? '?' : ($p['own'] ? 'own' : $p['side_id']) . ':' . $p['type'], $e['who']))), $report['seen']);
    }

    protected function rows(string $table, string $where = ''): int
    {
        return (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table WHERE round_id = :r" . ($where === '' ? '' : " AND $where"), ['r' => $this->round]);
    }
}

/** The ruleset of the report tests: a note for every side on the board when a turn is settled, and a failure when the reports are asked for, if it is told to. */
final class ReportNoter extends ConfigOrdersRuleset
{
    public bool $failAtReports = false;

    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult
    {
        $notes = [];
        foreach ($board->units as $unit) {
            $notes[$unit['side']] = [['key' => 'income', 'params' => ['gold' => 5]]];
        }
        return new SettleResult([], $notes);
    }

    public function reports(): array
    {
        if ($this->failAtReports) {
            throw new \RuntimeException('the reports broke');
        }
        return parent::reports();
    }
}
