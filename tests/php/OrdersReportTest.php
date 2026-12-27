<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;

require_once __DIR__ . '/OrdersReportCase.php';

/**
 * The record of a settled turn and each side's report of it (docs/ORDERS_PLAN.md#the-turn-report), against a database and a fixed clock:
 * the events written to `ord_events`, a report for every side with the side's own units always in it, the notes of the ruleset's settle
 * hook, the score and rank, the next deadline, the news that points to the report, a settlement that fails and leaves neither events nor
 * reports behind, and the admin's moving of the open turn's deadline.
 *
 * The fight is the one of OrdersSettleTest: the north footman on `3_0` moves into `3_1` with the support of the one on `2_1`, and the south
 * footman who stands there is pushed out and, with no place to fall back to, destroyed.
 */
final class OrdersReportTest extends OrdersReportCase
{
    private const FIGHT = ['north' => ['3_0' => 'footman', '2_1' => 'footman'], 'south' => ['3_1' => 'footman', '1_2' => 'tower']];

    /** @return array{0:array{user:int, side:int, units:list<int>}, 1:array{user:int, side:int, units:list<int>}} */
    private function fight(): array
    {
        $sides = $this->seats(self::FIGHT);
        $this->order($sides['north'], 0, 'move', to: '3_1');
        $this->order($sides['north'], 1, 'support', to: '3_1', from: '3_0');
        return [$sides['north'], $sides['south']];
    }

    // ------------------------------------------------------------------ the events

    public function testTheEventsOfATurnAreWrittenInOrder(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        $rows = $this->db()->fetchAll('SELECT kind, place_a, place_b, actors, detail FROM ord_events WHERE round_id = :r AND turn_no = 1 ORDER BY event_id', ['r' => $this->round]);
        $this->assertSame(['move 3_0>3_1', 'dislodge 3_1>3_0', 'destroy 3_1>'], array_map(static fn(array $r): string => "{$r['kind']} {$r['place_a']}>{$r['place_b']}", $rows));
        $this->assertSame([[$north['side']], [$north['side'], $south['side']], [$north['side'], $south['side']]], array_map(static fn(array $r): array => json_decode((string)$r['actors'], true), $rows),
            'the sides involved, lowest id first');
        $this->assertSame([$south['units'][0], $north['units'][0]], json_decode((string)$rows[1]['detail'], true)['units'], 'the unit pushed out first, then the one that pushed');
    }

    public function testATurnWithNothingToTellHasNoEvents(): void
    {
        $this->seats(self::FIGHT);
        $this->settle();
        $this->assertSame(0, $this->rows('ord_events'));
    }

    // ------------------------------------------------------------------ one report for every side

    public function testEverySideGetsAReportAndItsOwnUnitsAreAlwaysInIt(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        $this->assertSame(2, $this->rows('ord_reports', 'turn_no = 1'));
        $report = $this->report($north);
        $this->assertSame([1, $this->clock->now()], [$report['turn'], $report['resolved_at']]);
        $this->assertSame($north['units'], array_column($report['orders'], 'unit'), 'both of the side\'s units, whatever they did');
        [$move, $support] = $report['orders'];
        $this->assertSame(['footman', '3_0', '3_1', ['type' => 'move', 'to' => '3_1'], 'moved'], [$move['type'], $move['from'], $move['to'], $move['given'], $move['outcome']]);
        $this->assertSame(['support', 'supported', 'effective', null], [$support['applied']['type'], $support['outcome'], $support['support'], $support['reason']]);
        $this->assertSame(['type' => 'support', 'from' => '3_0', 'to' => '3_1'], $support['given']);

        $lost = $this->report($south);
        $this->assertSame($south['units'], array_column($lost['orders'], 'unit'));
        [$footman, $tower] = $lost['orders'];
        $this->assertSame([null, 'destroyed', null, 'held'], [$footman['given'], $footman['outcome'], $footman['to'], $tower['outcome']], 'no order given, so it held, and was pushed out');
        $this->assertSame($north['side'], $footman['dislodged']['by']['side_id']);
        $this->assertSame(['footman', '3_0', 'held'], [$footman['dislodged']['by']['type'], $footman['dislodged']['from'], $footman['dislodged']['before']]);
    }

    public function testOrdersThatWereChangedAtSettlementShowWhy(): void
    {
        [$north] = $this->fight();
        $this->db()->execute("UPDATE ord_orders SET place = '0_0' WHERE unit_id = :u", ['u' => $north['units'][0]]);
        $this->settle();
        [$move] = $this->report($north)['orders'];
        $this->assertSame([['type' => 'move', 'to' => '0_0'], ['type' => 'hold'], 'not_adjacent', 'held'], [$move['given'], $move['applied'], $move['reason'], $move['outcome']]);
    }

    public function testASideWithNoUnitsStillGetsAReport(): void
    {
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'south' => ['0_2' => 'footman']]);
        $this->db()->execute("UPDATE ord_units SET status = 'destroyed' WHERE unit_id = :u", ['u' => $sides['south']['units'][0]]);
        $this->db()->execute("DELETE FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u", ['r' => $this->round, 'u' => $sides['south']['units'][0]]);
        $this->settle();
        $this->assertSame(2, $this->rows('ord_reports'));
        $report = $this->report($sides['south']);
        $this->assertSame([[], [], 0], [$report['orders'], $report['board'], $report['summary']['moved']]);
    }

    public function testTheSummaryCountsWhatTheSideKnows(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        $this->assertSame(['moved' => 1, 'bounced' => 0, 'dislodged' => 1, 'destroyed' => 1], $this->report($north)['summary']);
        $this->assertSame(['moved' => 1, 'bounced' => 0, 'dislodged' => 1, 'destroyed' => 1], $this->report($south)['summary'], 'the south footman was next to it');
    }

    public function testEventsThatInvolveOnlyTheSidesOwnUnitsAreLeftToItsOrders(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        $n = $north['side'];
        $s = $south['side'];
        $this->assertSame(["dislodge 3_1>3_0 $s:footman,own:footman", "destroy 3_1>? $s:footman,own:footman"], self::seen($this->report($north)),
            'the north side\'s own move is told by its orders, so only the events that touch the other side are listed');
        $this->assertSame(["move 3_0>3_1 $n:footman", "dislodge 3_1>3_0 own:footman,$n:footman", "destroy 3_1>? own:footman,$n:footman"], self::seen($this->report($south)),
            'the south side sees the move into its place as well as the push and its loss');
    }

    public function testTheBoardNotesStandingAndNextDeadline(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        $report = $this->report($north);
        $this->assertSame(['3_1', '2_1'], array_column($report['board'], 'place'), 'where its units stand now; the tower on 1_2 is out of its sight');
        $this->assertSame([true, true], array_column($report['board'], 'own'));
        $this->assertSame([['key' => 'income', 'params' => ['gold' => 5]]], $report['notes'], 'what the settle hook noted for this side');
        $this->assertSame([20, 1], [$report['score'], $report['rank']]);
        $this->assertSame([10, 2], [$this->report($south)['score'], $this->report($south)['rank']]);
        $this->assertSame($this->turn(2)['deadline'], $report['next_deadline']);
        $this->assertSame([['place' => '1_2', 'side_id' => $south['side'], 'side' => 'South', 'type' => 'tower', 'own' => true, 'unit' => $south['units'][1], 'name' => null]],
            $this->report($south)['board'], 'the south side has only its tower left, and sees nothing of the north units from it');
    }

    public function testTheLastTurnOfARoundHasNoNextDeadline(): void
    {
        $sides = $this->seats(self::FIGHT);
        $this->db()->execute('UPDATE rounds SET ends_at = :e WHERE round_id = :r', ['e' => $this->clock->now() + 3600, 'r' => $this->round]);
        $this->settle();
        $this->assertNull($this->report($sides['north'])['next_deadline']);
        $this->assertNull($this->game->turns->open($this->round));
    }

    public function testAPlayerCanNameTheUnitsInTheReport(): void
    {
        [$north] = $this->fight();
        $this->game->units->rename($this->round, $north['side'], $north['units'][0], 'Brightblade');
        $this->settle();
        $this->assertSame('Brightblade', $this->report($north)['orders'][0]['name']);
        $this->assertNull($this->report($north)['orders'][1]['name']);
    }

    // ------------------------------------------------------------------ reading

    public function testAReportIsReadFromTheSidesOwnRowsOnly(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        $this->assertSame([1], array_column($this->game->reports->list($this->round, $north['side']), 'turn_no'));
        $this->assertSame([], $this->game->reports->list($this->round, $north['side'] + 1000), 'a side that does not exist has none');
        $this->assertNull($this->game->reports->one($this->round, $north['side'], 2), 'nor a turn that is not settled');
        $this->assertNull($this->game->reports->one($this->round + 1, $north['side'], 1), 'nor another round\'s');
        $this->assertSame($north['units'], array_column($this->game->reports->one($this->round, $north['side'], 1)['orders'] ?? [], 'unit'));
        // through the player's account: the side is the caller's, never a parameter
        $this->assertSame([1], array_column($this->game->reportList($north['user']), 'turn_no'));
        $this->assertSame($south['units'], array_column($this->game->report($south['user'], 1)['orders'], 'unit'), 'each player reads his own side\'s report');
        $this->assertSame('no_such_turn', $this->refusal(fn() => $this->game->report($north['user'], 2)));
        $this->assertSame('no_side', $this->refusal(fn() => $this->game->report($this->user('nobody'), 1)));
    }

    public function testTheListIsNewestFirstWithASummaryForEachTurn(): void
    {
        [$north] = $this->fight();
        $this->settle();
        $this->settle();
        $list = $this->game->reportList($north['user']);
        $this->assertSame([2, 1], array_column($list, 'turn_no'));
        $this->assertSame([0, 1], array_column(array_column($list, 'summary'), 'moved'), 'the second turn was quiet');
        $this->assertSame($this->turn(1)['resolved_at'], $list[1]['resolved_at']);
    }

    // ------------------------------------------------------------------ the news

    public function testTheNewsPointsToEachSidesReportAndTheFeedHasOneItemForTheTurn(): void
    {
        [$north, $south] = $this->fight();
        $this->settle();
        foreach ([$north, $south] as $who) {
            $own = array_values(array_filter($this->game->news->forSubject($this->round, $who['side']), static fn(array $n): bool => $n['event'] === 'orders_report'));
            $this->assertSame([['turn' => 1]], array_column($own, 'params'), 'one item for the report of turn 1');
        }
        $public = array_values(array_filter($this->game->news->feed($this->round), static fn(array $n): bool => $n['event'] !== 'orders_joined'));
        $this->assertSame(['orders_turn_settled'], array_column($public, 'event'), 'one public item, and the sides\' own items are not in it');
    }

    // ------------------------------------------------------------------ one transaction

    public function testAFailureWhileTheReportsAreBuiltLeavesNoEventsNoReportsAndTheTurnOpen(): void
    {
        [$north, $south] = $this->fight();
        $this->noter->failAtReports = true;
        $this->clock->set($this->game->turns->open($this->round)['deadline']);
        $log = (string)ini_set('error_log', '/dev/null');
        try {
            $e = $this->assertThrows(\RuntimeException::class, fn() => $this->game->turns->run());
            $this->assertSame('the reports broke', $e->getMessage());
        } finally {
            ini_set('error_log', $log);
        }
        $this->assertSame([0, 0, 0], [$this->rows('ord_events'), $this->rows('ord_reports'), $this->rows('ord_results')]);
        $this->assertSame('open', $this->turn(1)['status']);
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE round_id = :r AND event = 'orders_report'", ['r' => $this->round]), 'and no news of them');
        $this->assertSame('3_0', $this->db()->fetchValue("SELECT place_key FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u", ['r' => $this->round, 'u' => $north['units'][0]]));
        // the next run settles it, with everything
        $this->noter->failAtReports = false;
        $this->assertSame(1, $this->game->turns->run());
        $this->assertSame([3, 2], [$this->rows('ord_events'), $this->rows('ord_reports')]);
    }

    public function testTheRoundsEndClearsTheReportsAndEventsWithTheRest(): void
    {
        $this->fight();
        $this->settle();
        $this->assertSame([3, 2], [$this->rows('ord_events'), $this->rows('ord_reports')]);
        $this->game->rounds->end($this->round);
        $this->assertSame([0, 0], [$this->rows('ord_events'), $this->rows('ord_reports')], 'the purge of the round');
    }

    public function testTheReportPagesCanBeRenamedByTheRuleset(): void
    {
        $this->assertSame(['/reports', '/reports/3'], [$this->game->paths()->url('/reports'), $this->game->paths()->url('/reports/3')]);
        $this->start(['paths' => ['reports' => 'dossiers']]);
        $this->assertSame(['/dossiers', '/dossiers/3', '/orders'], [$this->game->paths()->url('/reports'), $this->game->paths()->url('/reports/3'),
            $this->game->paths()->url('/orders')]);
    }

    // ------------------------------------------------------------------ the admin moves the deadline
    public function testAnAdminMovesTheOpenTurnsDeadline(): void
    {
        $this->fight();
        $open = $this->game->turns->open($this->round);
        $heard = [];
        $later = $open['deadline'] + 7200;
        $moved = $this->game->turns->moveDeadline($this->round, $later, static function (int $turn, int $from, int $to) use (&$heard): void {
            $heard[] = [$turn, $from, $to];
        });
        $this->assertSame(['turn_no' => 1, 'from' => $open['deadline'], 'to' => $later], $moved);
        $this->assertSame([[1, $open['deadline'], $later]], $heard);
        $this->assertSame($later, (int)$this->turn(1)['deadline']);
        $this->clock->set($open['deadline']);
        $this->assertSame(0, $this->game->turns->run(), 'not due at the old deadline any more');
        $this->clock->set($later);
        $this->assertSame(1, $this->game->turns->run());
    }

    public function testAnEarlierDeadlineSettlesTheTurnSooner(): void
    {
        $this->fight();
        $soon = $this->clock->now() + 120;
        $this->game->turns->moveDeadline($this->round, $soon);
        $this->clock->set($soon);
        $this->assertSame(1, $this->game->turns->run());
    }

    public function testADeadlineThatIsPastOrBeyondTheRoundIsRefusedAndNothingChanges(): void
    {
        $this->fight();
        $before = (int)$this->turn(1)['deadline'];
        $heard = 0;
        $audit = static function () use (&$heard): void {
            $heard++;
        };
        $this->assertSame('deadline_past', $this->refusal(fn() => $this->game->turns->moveDeadline($this->round, $this->clock->now(), $audit)));
        $this->assertSame('deadline_past', $this->refusal(fn() => $this->game->turns->moveDeadline($this->round, $this->clock->now() - 3600, $audit)));
        $ends = (int)$this->db()->fetchValue('SELECT ends_at FROM rounds WHERE round_id = :r', ['r' => $this->round]);
        $this->assertSame('deadline_after_round', $this->refusal(fn() => $this->game->turns->moveDeadline($this->round, $ends, $audit)));
        $this->assertSame([$before, 0], [(int)$this->turn(1)['deadline'], $heard]);
        // the same deadline again is no change, and is not logged
        $this->assertSame(['turn_no' => 1, 'from' => $before, 'to' => $before], $this->game->turns->moveDeadline($this->round, $before, $audit));
        $this->assertSame(0, $heard);
    }

    public function testThereIsNoDeadlineToMoveWhenNoTurnIsOpen(): void
    {
        $this->fight();
        $this->db()->execute("UPDATE ord_turns SET status = 'resolved' WHERE round_id = :r", ['r' => $this->round]);
        $this->assertSame('no_open_turn', $this->refusal(fn() => $this->game->turns->moveDeadline($this->round, $this->clock->now() + 600)));
    }

    public function testTheAdminsProgressNumbersNameWhoHasNotWrittenAndShowNoOrder(): void
    {
        [$north, $south] = $this->fight();
        $progress = $this->game->turnProgress($this->round, 1);
        $this->assertSame(['sides' => 2, 'written' => 1, 'waiting' => ['South']], $progress);
        $this->assertSame(['sides', 'written', 'waiting'], array_keys($progress));
        $this->assertFalse(str_contains((string)json_encode($progress), '3_1'), 'no place of any order');
    }
}
