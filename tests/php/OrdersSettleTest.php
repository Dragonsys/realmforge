<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Random;
use RealmForge\Orders\Board;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\RoundOutcome;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\SideState;
use RealmForge\Orders\TurnOutcome;
use RealmForge\Orders\TurnRandom;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * Settling a turn with real orders (docs/ORDERS_PLAN.md#resolution and #data-model), against a database and a fixed clock: the units move
 * and are destroyed on the map and in `ord_units` in one transaction, every unit gets a row of `ord_results`, a failure anywhere
 * leaves the turn exactly as it was, the ruleset's `settle` and `roundEnd` hooks are called with what happened, a dislodged unit
 * falls back where its list says, and the sides' scores and idle counts are kept.
 *
 * The board is the one of OrdersGameCase (4 by 3; `1_1` is the lake, `2_0` and `1_2` hills). Here the sides meet on its right: the
 * north footmen stand on `3_0` and `2_1` and the south footman on `3_1`, with the south tower on `1_2`.
 */
final class OrdersSettleTest extends OrdersGameCase
{
    private const FIGHT = ['mode' => 'seats', 'seats' => [
        'north' => ['start' => ['3_0' => 'footman', '2_1' => 'footman']],
        'south' => ['start' => ['3_1' => 'footman', '1_2' => 'tower']],
    ]];

    private ?SettleRecorder $rules = null;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->rules = new SettleRecorder($config);
    }

    /**
     * Join both sides of the fight and give the north footman on `3_0` the move into `3_1`, with the one on `2_1` supporting it: the
     * south footman, who was given nothing to do, is dislodged.
     * @return array{0:array{user:int, side:int, units:list<int>}, 1:array{user:int, side:int, units:list<int>}}
     */
    private function fight(array $changes = []): array
    {
        $this->start(['sides' => self::FIGHT] + $changes);
        $north = $this->join('north');
        $south = $this->join('south');
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'move', to: '3_1'),
            new OrderDraft($north['units'][1], 'support', to: '3_1', from: '3_0')]);
        return [$north, $south];
    }

    private function placeOf(int $unit): ?string
    {
        $place = $this->db()->fetchValue("SELECT place_key FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u",
            ['r' => $this->round, 'u' => $unit]);
        return $place === null ? null : (string)$place;
    }

    /** @return array<string,mixed> */
    private function result(int $unit, int $turn = 1): array
    {
        $row = $this->db()->fetchOne('SELECT start_place, end_place, applied, outcome, detail FROM ord_results WHERE round_id = :r AND turn_no = :n AND unit_id = :u',
            ['r' => $this->round, 'n' => $turn, 'u' => $unit]) ?? [];
        return $row === [] ? [] : ['start' => $row['start_place'], 'end' => $row['end_place'], 'outcome' => $row['outcome'],
            'applied' => json_decode((string)$row['applied'], true), 'detail' => $row['detail'] === null ? [] : json_decode((string)$row['detail'], true)];
    }

    // ------------------------------------------------------------------ units move and are destroyed, in one settlement

    public function testRealOrdersMoveAndDestroyUnitsInOneSettlement(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        [$attacker, $supporter] = $north['units'];
        [$footman, $tower] = $south['units'];
        $this->settle();

        $this->assertSame(['3_1', '2_1', null, '1_2'], [$this->placeOf($attacker), $this->placeOf($supporter), $this->placeOf($footman), $this->placeOf($tower)],
            'the attacker took the place, and the dislodged footman is off the map');
        $this->assertSame(['active', 'active', 'destroyed', 'active'], array_column($this->db()->fetchAll('SELECT status FROM ord_units WHERE round_id = :r ORDER BY unit_id',
            ['r' => $this->round]), 'status'));
        $this->assertSame('1', (string)$this->db()->fetchValue('SELECT ended_turn FROM ord_units WHERE unit_id = :u', ['u' => $footman]));
        $this->assertSame(2, $this->game->turns->open($this->round)['turn_no']);
        $this->assertSame(4, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_results WHERE round_id = :r AND turn_no = 1', ['r' => $this->round]), 'one row for every unit');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r AND turn_no = 1', ['r' => $this->round]), 'and the orders stay under their turn');
        // the sides' scores: ten for each unit that is left
        $this->assertSame([20, 10], [(int)$this->side($north['side'])['score'], (int)$this->side($south['side'])['score']]);
        // the north footman was seen going in: the map's own record is that it moved
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND place_key = '3_1'", ['r' => $this->round]));
    }

    public function testEveryUnitGetsARowOfResults(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->settle();
        $move = $this->result($north['units'][0]);
        $this->assertSame(['3_0', '3_1', 'moved', ['type' => 'move', 'to' => '3_1']], [$move['start'], $move['end'], $move['outcome'], $move['applied']]);
        $this->assertSame([2, 2], [$move['detail']['full'], $move['detail']['push']]);
        $support = $this->result($north['units'][1]);
        $this->assertSame(['2_1', '2_1', 'supported', ['type' => 'support', 'to' => '3_1', 'from' => '3_0']], [$support['start'], $support['end'], $support['outcome'], $support['applied']]);
        $this->assertSame('effective', $support['detail']['support']);
        $hit = $this->result($south['units'][0]);
        $this->assertSame(['3_1', null, 'destroyed', ['type' => 'hold']], [$hit['start'], $hit['end'], $hit['outcome'], $hit['applied']]);
        $this->assertSame([$north['units'][0], 'held'], [$hit['detail']['dislodged_by'], $hit['detail']['before']]);
        $this->assertSame('held', $this->result($south['units'][1])['outcome'], 'a unit with no order holds');
    }

    public function testAnOrderThatCannotBeCarriedOutIsAHoldWithItsReasonKept(): void
    {
        $this->start(['sides' => self::FIGHT]);
        $north = $this->join('north');
        $this->join('south');
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'move', to: '3_1')]);
        // the order was fine when it was written; the stored row is changed behind the engine's back, as a map that changed would, so that
        // the check made at settlement finds a place that is not next to the unit
        $this->db()->execute("UPDATE ord_orders SET place = '0_0' WHERE unit_id = :u", ['u' => $north['units'][0]]);
        $this->settle();
        $r = $this->result($north['units'][0]);
        $this->assertSame(['3_0', 'held', 'not_adjacent'], [$r['end'], $r['outcome'], $r['detail']['reason']]);
    }

    public function testTheNextTurnIsSettledFromWhereTheUnitsNowStand(): void
    {
        [$north] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->settle();
        $unit = $north['units'][0];
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($unit, 'move', to: '3_2')]);
        $this->settle();
        $this->assertSame('3_2', $this->placeOf($unit));
        $this->assertSame(['3_1', '3_2', 'moved'], [$this->result($unit, 2)['start'], $this->result($unit, 2)['end'], $this->result($unit, 2)['outcome']]);
        $this->assertSame(3, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_results WHERE round_id = :r AND turn_no = 2', ['r' => $this->round]), 'the destroyed unit is not on the board');
    }

    // ------------------------------------------------------------------ one transaction

    public function testAFailureAnywhereLeavesTheTurnExactlyAsItWas(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->rules?->failWith(new \RuntimeException('the ruleset broke'));
        $open = $this->game->turns->open($this->round);
        $this->clock->set($open['deadline']);
        $log = (string)ini_set('error_log', '/dev/null');
        try {
            $e = $this->assertThrows(\RuntimeException::class, fn() => $this->game->turns->run());
            $this->assertSame('the ruleset broke', $e->getMessage());
        } finally {
            ini_set('error_log', $log);
        }
        $this->assertSame(1, count($this->rules?->settled ?? []), 'the hook was reached, after the units had been moved');
        $this->assertSame(['3_0', '3_1'], [$this->placeOf($north['units'][0]), $this->placeOf($south['units'][0])], 'nothing moved');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_results WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM ord_units WHERE round_id = :r AND status = 'destroyed'", ['r' => $this->round]));
        // the score north was given on joining stays; the turn's own scoring was rolled back with it
        $this->assertSame([20, 'open', 1], [(int)$this->side($north['side'])['score'], $this->turn(1)['status'], $this->game->turns->open($this->round)['turn_no']]);
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'orders_turn_settled'"), 'no news of the turn');
        $this->rules?->failWith(null);
        $this->assertSame(1, $this->game->turns->run(), 'the next run settles it');
        $this->assertSame('3_1', $this->placeOf($north['units'][0]));
    }

    // ------------------------------------------------------------------ the ruleset's hooks

    public function testTheRulesetsSettleHookIsToldWhatHappenedAndWhereEveryoneStandsNow(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->settle();
        $this->assertSame(1, count($this->rules?->settled ?? []));
        [$outcome, $board, $dice] = $this->rules->settled[0];
        $this->assertSame([$this->round, 1], [$outcome->roundId, $outcome->turnNo]);
        $this->assertSame([$north['units'][0] => ['3_0', '3_1']], $outcome->moved);
        $this->assertSame([[$south['units'][0]], [$south['units'][0]]], [$outcome->dislodged, $outcome->destroyed]);
        $this->assertSame([], $outcome->standoffs);
        $this->assertSame([$north['units'][0], $north['units'][1], $south['units'][1]], array_keys($board->units), 'the destroyed unit is not on the board');
        $this->assertSame('3_1', $board->units[$north['units'][0]]['place']);
        $this->assertSame('footman', $board->units[$north['units'][0]]['type']);
        $this->assertSame($north['side'], $board->units[$north['units'][1]]['side']);
        $this->assertSame('hills', $board->terrain['1_2']);
        $this->assertSame((new TurnRandom($this->round, 1))->between(0, 1000), $dice, 'its dice are seeded from the round and the turn number');
    }

    public function testTheRulesetsNewsIsPostedAndItsRoundEndHookSeesTheSidesAfterwards(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->rules->news = [['event' => 'orders_turn_settled', 'params' => ['turn' => 1, 'next' => 2], 'public' => false, 'side' => $north['side']]];
        $this->settle();
        $own = $this->game->news->forSubject($this->round, $north['side']);
        $this->assertSame(['orders_report', 'orders_turn_settled'], array_values(array_filter(array_column($own, 'event'), static fn(string $e): bool => $e !== 'orders_joined')),
            'a side\'s own item, and the one that points to its report');
        $this->assertSame(['orders_turn_settled'], array_values(array_filter(array_column($this->game->news->feed($this->round), 'event'), static fn(string $e): bool => $e !== 'orders_joined')),
            'and the public feed has only the settlement\'s own item, not the one that was not public');
        $this->assertSame(1, count($this->rules->ends));
        [$sides, $board] = $this->rules->ends[0];
        $this->assertSame([[$north['side'], 'active', 2, 20], [$south['side'], 'active', 1, 10]],
            array_map(fn(SideState $s): array => [$s->sideId, $s->status, $s->units, (int)$this->side($s->sideId)["score"]], $sides), 'every side, with its units left and its score');
        $this->assertSame(3, count($board->units));
    }

    public function testARulesetThatEndsTheRoundEndsItAfterTheTurnIsCommitted(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->rules->end = new RoundOutcome($north['side'], 'conquest');
        $this->settle();
        $round = $this->game->rounds->details($this->round);
        $this->assertSame(['ended', 'conquest', $north['side']], [$round['status'], $round['end_reason'], $round['winner_id']]);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_units WHERE round_id = :r', ['r' => $this->round]), 'the play data is cleared with the round');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_turns WHERE round_id = :r', ['r' => $this->round]), 'and no next turn was opened');
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'orders_turn_settled'"), 'the news of the settlement stays');
    }

    // ------------------------------------------------------------------ retreats, end to end

    public function testADislodgedUnitFallsBackAlongItsListAndStaysInPlay(): void
    {
        [$north, $south] = $this->fight();
        // 2_1 is taken by the supporter, so the first choice is no use and the second works
        $this->game->book->set($this->round, $south['side'], [new OrderDraft($south['units'][0], 'hold', retreat: ['2_1', '3_2'])]);
        $this->settle();
        $this->assertSame(['3_2', '3_1'], [$this->placeOf($south['units'][0]), $this->placeOf($north['units'][0])]);
        $r = $this->result($south['units'][0]);
        $this->assertSame(['3_1', '3_2', 'retreated'], [$r['start'], $r['end'], $r['outcome']]);
        $this->assertSame('active', $this->db()->fetchValue('SELECT status FROM ord_units WHERE unit_id = :u', ['u' => $south['units'][0]]));
        $this->assertSame([20, 20], [(int)$this->side($north['side'])['score'], (int)$this->side($south['side'])['score']], 'nobody lost a unit');
        [$outcome] = $this->rules->settled[0];
        $this->assertSame([$north['units'][0] => ['3_0', '3_1'], $south['units'][0] => ['3_1', '3_2']], $outcome->moved);
        $this->assertSame([[$south['units'][0]], []], [$outcome->dislodged, $outcome->destroyed]);
    }

    public function testADislodgedUnitWithNowhereToGoIsDestroyedWhenRulesLetItRetreat(): void
    {
        [, $south] = $this->fight();
        $this->settle();
        $this->assertNull($this->placeOf($south['units'][0]));
        $this->assertSame('destroyed', $this->result($south['units'][0])['outcome']);
    }

    // ------------------------------------------------------------------ the rules the ruleset gives the resolver

    public function testTheRulesetsForeignSupportSettingReachesTheResolver(): void
    {
        foreach ([true, false] as $foreign) {
            $this->start(['sides' => self::FIGHT, 'orders' => ['support' => ['enabled' => true, 'foreign' => $foreign]]]);
            $north = $this->join('north');
            $south = $this->join('south');
            $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'support', at: '3_1')]);
            $this->settle();
            $this->assertSame($foreign ? 'supported' : 'void', $this->result($north['units'][0])['outcome']);
        }
    }

    // ------------------------------------------------------------------ the sides' idle counts still work

    public function testASideThatWroteNothingIsCountedIdleAndOneThatWroteIsNot(): void
    {
        [$north, $south] = $this->fight(['resolution' => ['dislodged' => 'destroy']]);
        $this->settle();
        $this->assertSame([0, 1], [(int)$this->side($north['side'])['idle_turns'], (int)$this->side($south['side'])['idle_turns']]);
    }
}

/**
 * An Orders ruleset made from a config, that keeps a record of what it was asked and can be told to answer or to fail: the turn's
 * outcome, the board and the first number of its dice for every `settle()`, and the sides and the board for every `roundEnd()`.
 */
final class SettleRecorder extends ConfigOrdersRuleset
{
    /** @var list<array{0:TurnOutcome, 1:Board, 2:float}> */
    public array $settled = [];

    /** @var list<array{0:list<SideState>, 1:Board}> */
    public array $ends = [];

    /** @var list<array{event:string, params:array<string,mixed>, public:bool, side:?int}> the news the next `settle()` returns */
    public array $news = [];

    public ?RoundOutcome $end = null;

    private ?\Throwable $failure = null;

    public function failWith(?\Throwable $failure): void
    {
        $this->failure = $failure;
    }

    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult
    {
        $this->settled[] = [$outcome, $board, $random->between(0, 1000)];
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return new SettleResult($this->news);
    }

    public function roundEnd(array $sides, Board $board): ?RoundOutcome
    {
        $this->ends[] = [$sides, $board];
        return $this->end;
    }
}
