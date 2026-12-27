<?php

declare(strict_types=1);

namespace RealmForge\Tests;

require_once __DIR__ . '/OrdersReportCase.php';

/**
 * What a report shows of the rest of the board under fog (docs/ORDERS_PLAN.md#the-turn-report): an event is shown to a side that saw any
 * place it touched at the start or at the end of the turn, by the map's own rules; a unit seen arriving from a place the side could not
 * see comes without its origin; what stopped a side's own unit and could not be seen is "something you could not see"; and the orders
 * behind the events follow `reports.reveal` (`all`, `seen` or `none`).
 *
 * The board is the 4 by 3 grid of OrdersGameCase with the fog radius at 1, so a unit sees its own place and the ones next to it.
 * `north` is the side whose report is read, a spectator, and `east` and `south` do the things it may or may not see.
 */
final class OrdersReportFogTest extends OrdersReportCase
{
    /**
     * East footman on `3_0` supports a hold of the tower on `2_0`; the south footman on `3_1` attacks it, which cuts the support, and
     * bounces. The north footman on `3_2` sees `3_1` and `2_2` and nothing of the places beyond them.
     * @return array<string,array{user:int, side:int, units:list<int>}>
     */
    private function cutOffSight(string $fog = 'explored', ?int $radius = 1, string $reveal = 'seen'): array
    {
        $sides = $this->seats(['north' => ['3_2' => 'footman'], 'south' => ['3_1' => 'footman'], 'east' => ['3_0' => 'footman', '2_0' => 'tower']], $fog, $radius, $reveal);
        $this->order($sides['south'], 0, 'move', to: '3_0');
        $this->order($sides['east'], 0, 'support', at: '2_0');
        $this->settle();
        return $sides;
    }

    // ------------------------------------------------------------------ what is shown

    public function testAnEventIsShownWhenAnyPlaceItTouchedWasInSight(): void
    {
        $sides = $this->cutOffSight();
        $s = $sides['south']['side'];
        $this->assertSame(["bounce 3_1>? $s:footman,?", "cut ?>3_1 ?,$s:footman"], self::seen($this->report($sides['north'])),
            'it sees the south footman try, and the support cut, but not what stood at the other end');
    }

    public function testASideAlwaysHasItsOwnUnitsAndWhatStoppedThem(): void
    {
        $sides = $this->cutOffSight();
        $e = $sides['east']['side'];
        [$footman, $tower] = $this->report($sides['east'])['orders'];
        $this->assertSame(['cut', 'cut'], [$footman['outcome'], $footman['support']]);
        $this->assertSame($sides['south']['side'], $footman['cut']['by']['side_id']);
        $this->assertSame('3_1', $footman['cut']['from'], 'the cut came from a place it could see');
        $this->assertSame(['held', 'tower'], [$tower['outcome'], $tower['type']]);
        $south = $this->report($sides['south'])['orders'][0];
        $this->assertSame(['bounced', 'unit', $e], [$south['outcome'], $south['bounce']['against'], $south['bounce']['by']['side_id']], 'stopped by a unit it could see');
    }

    public function testAnUnseenBlockerIsSomethingYouCouldNotSee(): void
    {
        $sides = $this->cutOffSight('explored', 0);
        $south = $this->report($sides['south'])['orders'][0];
        $this->assertSame(['bounced', 'unseen'], [$south['outcome'], $south['bounce']['against']], 'with no sight beyond its own place, what stopped the south footman is unseen');
        $this->assertFalse(array_key_exists('by', $south['bounce']), 'and nobody is named');
        $cut = $this->report($sides['east'])['orders'][0];
        $this->assertSame(['cut', null, null], [$cut['outcome'], $cut['cut']['by'], $cut['cut']['from']], 'and so is who cut the east support, and where from');
        $this->assertSame([], $this->report($sides['north'])['seen'], 'and the spectator sees none of it');
    }

    public function testWithoutFogASideSeesEverythingThatHappened(): void
    {
        $sides = $this->cutOffSight('none', null);
        $s = $sides['south']['side'];
        $e = $sides['east']['side'];
        $this->assertSame(["bounce 3_1>3_0 $s:footman,$e:footman", "cut 3_0>3_1 $e:footman,$s:footman"], self::seen($this->report($sides['north'])));
    }

    public function testASeenUnitComesInFromAPlaceItCouldNotSeeWithoutItsOrigin(): void
    {
        // east steps from 1_0 to 2_0; north on 3_0 sees 2_0 (next to it) and not 1_0 (two away)
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['1_0' => 'footman']]);
        $this->order($sides['east'], 0, 'move', to: '2_0');
        $this->settle();
        $this->assertSame(['move ?>2_0 ' . $sides['east']['side'] . ':footman'], self::seen($this->report($sides['north'])));
    }

    public function testASeenUnitLeavesForAPlaceItCouldNotSee(): void
    {
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['2_0' => 'footman']]);
        $this->order($sides['east'], 0, 'move', to: '1_0');
        $this->settle();
        $this->assertSame(['move 2_0>? ' . $sides['east']['side'] . ':footman'], self::seen($this->report($sides['north'])));
    }

    public function testAPlaceSeenAtTheStartCountsEvenIfItIsOutOfSightAtTheEnd(): void
    {
        // north moves away from 3_0 as east leaves 2_0: it saw 2_0 only before the moves
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['2_0' => 'footman']]);
        $this->order($sides['north'], 0, 'move', to: '3_1');
        $this->order($sides['east'], 0, 'move', to: '1_0');
        $this->settle();
        $this->assertSame(['move 2_0>? ' . $sides['east']['side'] . ':footman'], self::seen($this->report($sides['north'])));
    }

    public function testAPlaceSeenAtTheEndCountsEvenIfItWasOutOfSightAtTheStart(): void
    {
        // north steps onto 2_0 and so sees 1_0 only afterwards, while east leaves it
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['1_0' => 'footman']]);
        $this->order($sides['north'], 0, 'move', to: '2_0');
        $this->order($sides['east'], 0, 'move', to: '0_0');
        $this->settle();
        $this->assertSame(['move 1_0>? ' . $sides['east']['side'] . ':footman'], self::seen($this->report($sides['north'])));
    }

    public function testAnEventOutOfSightIsNotShown(): void
    {
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['0_2' => 'footman']]);
        $this->order($sides['east'], 0, 'move', to: '0_1');
        $this->settle();
        $this->assertSame([], $this->report($sides['north'])['seen']);
        $this->assertSame(['3_0'], array_column($this->report($sides['north'])['board'], 'place'), 'and its board has only its own unit');
    }

    public function testWhatWasExploredBeforeIsNotInSightNow(): void
    {
        // turn 1: north looks at 2_0 from 3_0, then steps away; turn 2: east moves off 2_0 while north is at 3_1, which cannot see it
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['2_0' => 'footman']]);
        $this->order($sides['north'], 0, 'move', to: '3_1');
        $this->settle();
        $this->order($sides['east'], 0, 'move', to: '1_0');
        $this->settle();
        $this->assertSame([], $this->report($sides['north'], 2)['seen'], 'the map remembers 2_0, but a report shows only what was in sight that turn');
    }

    public function testTheBoardShowsTheUnitsInSightNow(): void
    {
        $sides = $this->seats(['north' => ['3_0' => 'footman'], 'east' => ['2_0' => 'footman', '0_2' => 'footman']]);
        $this->settle();
        $board = $this->report($sides['north'])['board'];
        $this->assertSame([['3_0', true], ['2_0', false]], array_map(static fn(array $u): array => [$u['place'], $u['own']], $board), 'the east footman on 2_0, not the one far away');
        $this->assertFalse(array_key_exists('unit', $board[1]), 'and no id for a unit that is not its own');
        $this->assertSame('East', $board[1]['side']);
    }

    // ------------------------------------------------------------------ how much of the orders is shown

    public function testWithRevealSeenAnOrderIsShownOnlyWhenItsPlaceWasSeen(): void
    {
        $sides = $this->cutOffSight();
        [$bounce, $cut] = $this->report($sides['north'])['seen'];
        $this->assertSame(['type' => 'move', 'to' => '3_0'], $bounce['order'], 'the mover started on a place it saw');
        $this->assertNull($cut['order'], 'but the support was given on a place it did not see, for a hold on one it did not see either');
    }

    public function testWithRevealAllTheOrderBehindEveryEventItSeesIsShown(): void
    {
        $sides = $this->cutOffSight('explored', 1, 'all');
        [$bounce, $cut] = $this->report($sides['north'])['seen'];
        $this->assertSame(['type' => 'move', 'to' => '3_0'], $bounce['order']);
        $this->assertSame(['type' => 'support', 'at' => '2_0'], $cut['order']);
    }

    public function testWithRevealNoneNoOrderIsShownButTheEventsAre(): void
    {
        $sides = $this->cutOffSight('explored', 1, 'none');
        $report = $this->report($sides['north']);
        $this->assertSame(2, count($report['seen']));
        $this->assertSame([null, null], array_column($report['seen'], 'order'));
        // a side's own orders are still its own
        $this->assertSame(['type' => 'move', 'to' => '3_0'], $this->report($sides['south'])['orders'][0]['given']);
    }

    public function testASidesOwnUnitsAreInTheEventsItSeesWhateverTheRevealSetting(): void
    {
        $sides = $this->cutOffSight('explored', 1, 'none');
        $s = $sides['south']['side'];
        $e = $sides['east']['side'];
        $east = $this->report($sides['east'])['seen'];
        $this->assertSame(["bounce 3_1>3_0 $s:footman,own:footman", "cut 3_0>3_1 own:footman,$s:footman"], self::seen(['seen' => $east]));
        $this->assertSame([null, ['type' => 'support', 'at' => '2_0']], array_column($east, 'order'), 'the south move is not shown, its own support is');
        $south = $this->report($sides['south'])['seen'];
        $this->assertSame(["bounce 3_1>3_0 own:footman,$e:footman", "cut 3_0>3_1 $e:footman,own:footman"], self::seen(['seen' => $south]));
        $this->assertSame([['type' => 'move', 'to' => '3_0'], null], array_column($south, 'order'), 'its own move is shown to it, the east support is not');
    }
}
