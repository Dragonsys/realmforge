<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;
use RealmForge\Core\Random;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Board;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\ReportWords;
use RealmForge\Orders\RoundOutcome;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\SideState;
use RealmForge\Orders\TurnOutcome;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * Sides a ruleset calls beaten (docs/ORDERS_PLAN.md#beaten-sides): the optional `beaten()` hook is asked about every side that is not out once
 * a turn's changes are made, and a side it names goes out at once, before the scores and before `sides.min_to_win` is counted, with a news item
 * and a note in its own report.
 *
 * The board is the one of OrdersGameCase with its two seats: north has four units, south two (a footman on `3_1` and a tower on `1_2`).
 */
final class OrdersBeatenSidesTest extends OrdersGameCase
{
    private ?BeatenRuleset $rules = null;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->rules = new BeatenRuleset($config);
    }

    private function rules(): BeatenRuleset
    {
        return $this->rules ?? throw new \LogicException('The round has not been started');
    }

    /** Let the hook beat the sides whose units are all gone. */
    private function beatTheEmpty(): void
    {
        $this->rules()->beats(static fn(SideState $side, Board $board): bool => $side->units === 0);
    }

    /** Take every unit of a side off the board, as a battle would have. */
    private function strip(int $side): void
    {
        $ids = $this->game->sides->unitIds($side);
        $this->db()->execute("UPDATE ord_units SET status = 'destroyed', ended_turn = 1 WHERE side_id = :s", ['s' => $side]);
        foreach ($ids as $id) {
            $this->game->map->vacate($this->round, 'unit', $id);
        }
    }

    private function status(int $side): string
    {
        return (string)$this->side($side)['status'];
    }

    /** @return array<string,mixed> */
    private function round(): array
    {
        return $this->game->rounds->details($this->round) ?? [];
    }

    /** @return list<array<string,mixed>> */
    private function beatenNews(): array
    {
        return $this->db()->fetchAll("SELECT subject_id, subject_name, public, params FROM news WHERE round_id = :r AND event = 'orders_beaten' ORDER BY news_id",
            ['r' => $this->round]);
    }

    /** @return list<string> what a side's report for a turn says in its notes */
    private function notes(int $side, int $turn = 1): array
    {
        $report = $this->game->reports->one($this->round, $side, $turn) ?? [];
        return (new ReportWords(new Lang('orderstest'), $this->game->map->placeNames($this->round)))->tell($report)['notes'];
    }

    // ------------------------------------------------------------------ the default

    public function testTheDefaultNeverBeatsAnyoneNotEvenASideWithNoUnits(): void
    {
        $this->assertFalse((new ConfigOrdersRuleset(Rulesets::load('orderstest')))->beaten(new SideState(1, 'North', 'active', 0), new Board()));
        $north = $this->join('north');
        $south = $this->join('south');
        $this->strip($south['side']);
        $this->settle();
        $empty = array_values(array_filter($this->rules()->asked, static fn(array $a): bool => $a[0]->units === 0));
        $this->assertSame([$south['side']], array_map(static fn(array $a): int => $a[0]->sideId, $empty), 'the empty side was asked about, and the answer was no');
        $this->assertSame(['active', 'active'], [$this->status($north['side']), $this->status($south['side'])]);
        $this->assertSame([], $this->beatenNews());
        $this->assertSame([], $this->notes($south['side']));
    }

    // ------------------------------------------------------------------ a beaten side goes out

    public function testASideTheHookCallsBeatenGoesOutAtOnceWithNewsAndANoteInItsOwnReport(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->strip($south['side']);
        $this->beatTheEmpty();
        $this->settle();

        $this->assertSame(['active', 'out'], [$this->status($north['side']), $this->status($south['side'])]);
        $news = $this->beatenNews();
        $this->assertSame(1, count($news));
        $this->assertSame([$south['side'], 'South', 1, ['name' => 'South']],
            [(int)$news[0]['subject_id'], $news[0]['subject_name'], (int)$news[0]['public'], json_decode((string)$news[0]['params'], true)]);
        $this->assertSame('South has been beaten and is out of the round.', (new Lang('orderstest'))->t('news.orders_beaten', ['name' => 'South']));
        $this->assertSame(1, count($this->notes($south['side'])));
        $this->assertSame('Your side has been beaten and is out of the round. It can give no more orders.', $this->notes($south['side'])[0]);
        $this->assertSame([], $this->notes($north['side']), 'the others are not told in their reports');
    }

    public function testABeatenSideShowsAsOutInTheRankingsAndTheStandings(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->strip($south['side']);
        $this->beatTheEmpty();
        $this->settle();
        $this->assertSame([$north['side']], array_column($this->game->sides->rankings($this->round, 10), 'side_id'));
        $standings = $this->game->sides->standings($this->db(), $this->round);
        $this->assertSame([[$north['side'], 'active', 1], [$south['side'], 'out', 2]],
            array_map(static fn(array $r): array => [$r['side_id'], $r['status'], $r['rank']], $standings));
    }

    public function testABeatenSideKeepsItsUnitsWhereTheyStandAndCanGiveNoMoreOrders(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->rules()->beats(static fn(SideState $side, Board $board): bool => $side->seat === 'south');
        $this->settle();
        $this->assertSame('out', $this->status($south['side']));
        $this->assertSame($south['units'], $this->game->sides->unitIds($south['side']), 'its units are still in play');
        $this->assertSame('3_1', $this->db()->fetchValue("SELECT place_key FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u",
            ['r' => $this->round, 'u' => $south['units'][0]]));
        $this->assertSame('side_out', $this->refusal(fn() => $this->game->book->set($this->round, $south['side'], [new OrderDraft($south['units'][0], 'hold')])));
        $this->assertSame('active', $this->status($north['side']));
    }

    public function testTheHookIsGivenTheSideAndTheBoardAsTheTurnsChangesLeftThem(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        // the settle hook takes south's last units off the board; only a hook asked afterwards can see that
        $this->rules()->settles(static fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            remove: array_keys(array_filter($b->units, static fn(array $u): bool => $u['side'] === $south['side']))));
        $this->beatTheEmpty();
        $this->settle();
        $this->assertSame('out', $this->status($south['side']));
        $asked = array_values(array_filter($this->rules()->asked, static fn(array $a): bool => $a[0]->sideId === $south['side']));
        $this->assertSame([0, []], [$asked[0][0]->units, array_values(array_filter($asked[0][1]->units, static fn(array $u): bool => $u['side'] === $south['side']))]);
        $this->assertSame(['active'], array_unique(array_map(static fn(array $a): string => $a[0]->status, array_filter($this->rules()->asked, static fn(array $a): bool => $a[0]->sideId === $north['side']))));
    }

    public function testAnotherSettleHooksNoteForTheSameSideIsKeptBesideTheBeatenOne(): void
    {
        $this->join('north');
        $south = $this->join('south');
        $this->strip($south['side']);
        $this->rules()->settles(static fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            notes: [$south['side'] => [['key' => 'ruined', 'params' => []]]]));
        $this->beatTheEmpty();
        $this->settle();
        $notes = $this->notes($south['side']);
        $this->assertSame(2, count($notes));
        $this->assertSame('Your side has been beaten and is out of the round. It can give no more orders.', $notes[1], 'the beaten note follows the ruleset\'s own');
    }

    // ------------------------------------------------------------------ the fewest sides

    public function testABeatenSideNoLongerCountsTowardsTheMinimumInTheSameTurn(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->rules()->end = new RoundOutcome($north['side'], 'conquest');
        $this->strip($south['side']);
        $this->beatTheEmpty();
        $this->settle();
        $this->assertSame(0, $this->rules()->ends, 'one side is left in play, which is below the minimum, so roundEnd() is not even asked');
        $this->assertSame(['active', null], [$this->round()['status'], $this->round()['winner_id']]);
        $this->assertSame(2, $this->game->turns->open($this->round)['turn_no'], 'the turns go on');
    }

    public function testWithoutTheHookTheSameSideStillCountsAndTheRoundIsWon(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->rules()->end = new RoundOutcome($north['side'], 'conquest');
        $this->strip($south['side']);
        $this->settle();
        $this->assertSame(1, $this->rules()->ends);
        $this->assertSame(['ended', $north['side']], [$this->round()['status'], $this->round()['winner_id']]);
    }

    public function testTheWinStillComesWhenEnoughSidesAreLeftAfterOneIsBeaten(): void
    {
        $this->start(['sides' => ['mode' => 'seats', 'min_to_win' => 2, 'seats' => [
            'north' => ['start' => ['0_0' => 'footman']], 'south' => ['start' => ['3_1' => 'footman']], 'east' => ['start' => ['3_2' => 'footman']]]]]);
        $north = $this->join('north');
        $south = $this->join('south');
        $east = $this->join('east');
        $this->rules()->end = new RoundOutcome($north['side'], 'conquest');
        $this->rules()->beats(static fn(SideState $side, Board $board): bool => $side->seat === 'south');
        $this->settle();
        $this->assertSame(['active', 'out', 'active'], $this->rules()->lastStatuses, 'the beaten side was out by the time roundEnd() was asked');
        $this->assertSame(1, $this->rules()->ends, 'two sides are still in play, so the ruleset is asked');
        $this->assertSame(['ended', $north['side']], [$this->round()['status'], $this->round()['winner_id']]);
    }

    // ------------------------------------------------------------------ what is asked and what is survived

    public function testASideThatIsOutIsNeverAskedAndABeatenSideIsNotAskedAgain(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->assertTrue($this->game->sides->retire($this->round, $north['side']));
        $this->rules()->beats(static fn(SideState $side, Board $board): bool => false);
        $this->settle();
        $this->assertSame([$south['side']], array_map(static fn(array $a): int => $a[0]->sideId, $this->rules()->asked), 'the side that was out is left alone');

        $this->rules()->clear();
        $this->rules()->beats(static fn(SideState $side, Board $board): bool => true);
        $this->settle();
        $this->assertSame('out', $this->status($south['side']));
        $this->assertSame(1, count($this->beatenNews()));

        $this->rules()->clear();
        $this->settle();
        $this->assertSame([], $this->rules()->asked, 'once everyone is out there is nobody to ask');
        $this->assertSame(1, count($this->beatenNews()), 'and no second item is posted');
    }

    public function testAHookThatThrowsIsLoggedAndCountsAsNotBeatenWhileTheTurnStillSettles(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->rules()->beats(static function (SideState $side, Board $board): bool {
            if ($side->seat === 'north') {
                throw new \RuntimeException('the rules broke');
            }
            return true;
        });
        $log = (string)ini_set('error_log', '/dev/null');
        try {
            $this->settle();
        } finally {
            ini_set('error_log', $log);
        }
        $this->assertSame(['active', 'out'], [$this->status($north['side']), $this->status($south['side'])], 'the side it threw for stays in play; the other is still judged');
        $this->assertSame('resolved', $this->turn(1)['status']);
        $this->assertSame(2, $this->game->turns->open($this->round)['turn_no']);
    }
}

/** A ruleset of the test game whose `beaten()` and `settle()` answer as a test says, and that keeps what its hooks were asked. */
final class BeatenRuleset extends ConfigOrdersRuleset
{
    /** @var list<array{0:SideState, 1:Board}> every side `beaten()` was asked about, with the board it was given */
    public array $asked = [];

    /** @var int how many times `roundEnd()` was asked */
    public int $ends = 0;

    /** @var list<string> the status of every side as the last `roundEnd()` was given them */
    public array $lastStatuses = [];

    public ?RoundOutcome $end = null;

    /** @var ?\Closure(SideState, Board): bool */
    private ?\Closure $beats = null;

    /** @var ?\Closure(TurnOutcome, Board, list<SideState>): SettleResult */
    private ?\Closure $settles = null;

    /** @param \Closure(SideState, Board): bool $beats */
    public function beats(\Closure $beats): void
    {
        $this->beats = $beats;
    }

    /** @param \Closure(TurnOutcome, Board, list<SideState>): SettleResult $settles */
    public function settles(\Closure $settles): void
    {
        $this->settles = $settles;
    }

    public function clear(): void
    {
        $this->asked = [];
        $this->ends = 0;
    }

    public function beaten(SideState $side, Board $board): bool
    {
        $this->asked[] = [$side, $board];
        return $this->beats === null ? parent::beaten($side, $board) : ($this->beats)($side, $board);
    }

    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult
    {
        return $this->settles === null ? parent::settle($outcome, $board, $random, $sides) : ($this->settles)($outcome, $board, $sides);
    }

    public function roundEnd(array $sides, Board $board): ?RoundOutcome
    {
        $this->ends++;
        $this->lastStatuses = array_map(static fn(SideState $s): string => $s->status, $sides);
        return $this->end;
    }
}
