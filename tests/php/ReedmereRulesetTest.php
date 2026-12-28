<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Images;
use RealmForge\Core\Lang;
use RealmForge\Core\MapSpec;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\OrdersFamily;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetSchema;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * Reedmere, the Orders family's demo (rulesets/reedmere): the package loads without problems, belongs to the family and is what a
 * switch to the family starts with, its config describes the small delta it says it does, every name it needs is worded, and a real
 * round of it can be started and played: sides join their seats, sealed orders are written, and turns are settled with a standoff,
 * a foreign support and a report for each house.
 *
 * The board is the ruleset's 8 by 6 grid, columns 0 to 7 and rows 0 to 5. The channel is columns 3 and 4 (rows 0, 1, 4 and 5); the
 * four staithes of the Ford are `3_2`, `4_2`, `3_3` and `4_3`. A house starts with a tower on its hill, a warband on the staithe beside
 * it and a barge on the water next to that: alder (`1_1`, `2_1`, `3_1`), heron (`6_1`, `5_1`, `4_1`), otter (`1_4`, `2_4`, `3_4`) and
 * sedge (`6_4`, `5_4`, `4_4`).
 */
final class ReedmereRulesetTest extends OrdersGameCase
{
    protected const RULESET = 'reedmere';

    /** The real ruleset, with the clock and the rules as the package has them (OrdersGameCase would load the test ruleset). */
    protected function start(array $changes = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $config = array_replace(Rulesets::load('reedmere'), $changes);
        $this->game = new Game($this->db(), $this->ruleset($config), static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    private function placeOf(int $unit): ?string
    {
        $place = $this->db()->fetchValue("SELECT place_key FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u",
            ['r' => $this->round, 'u' => $unit]);
        return $place === null ? null : (string)$place;
    }

    /** @return array<string,mixed> */
    private function result(int $unit, int $turn): array
    {
        return $this->db()->fetchOne('SELECT outcome, end_place FROM ord_results WHERE round_id = :r AND turn_no = :n AND unit_id = :u',
            ['r' => $this->round, 'n' => $turn, 'u' => $unit]) ?? [];
    }

    // ------------------------------------------------------------------ the package

    public function testThePackageLoadsWithNoProblemsAndBelongsToOrders(): void
    {
        $this->assertSame([], Rulesets::problems(), 'no package of this engine has a problem');
        $this->assertTrue(Rulesets::exists('reedmere'));
        $this->assertSame('orders', Rulesets::family('reedmere'));
        $this->assertSame('Reedmere', Rulesets::name('reedmere'));
        $this->assertSame('1.2.0', Rulesets::load('reedmere')['version']);
        $this->assertTrue(is_dir((string)Rulesets::path('reedmere')));
        $this->assertTrue(OrdersFamily::playable(Rulesets::load('reedmere')) instanceof ConfigOrdersRuleset, 'a whole game from its config alone');
        $this->assertSame([], (new OrdersRulesetSchema())->validate(Rulesets::load('reedmere')));
    }

    public function testItIsWhatTheOrdersFamilyStartsWith(): void
    {
        $this->assertSame('reedmere', Rulesets::FAMILY_DEMOS['orders']);
        $start = Rulesets::starting('orders');
        $this->assertSame('reedmere', $start['key']);
        $this->assertFalse(isset($start['test']), 'a package, not the made-up test ruleset');
        $this->assertSame(['reedmere'], array_keys(Rulesets::switchable()['orders']), 'and the family offers nothing else');
    }

    public function testTheConfigIsTheSmallDeltaItDescribes(): void
    {
        $rules = OrdersFamily::ruleset(Rulesets::load('reedmere'));
        $map = $rules->map();
        $this->assertSame(['grid', 8, 6], [$map['kind'], $map['width'], $map['height']]);
        $this->assertSame(['reeds', 'fen', 'hills', 'staithe', 'channel'], array_keys($map['terrain']));
        foreach ($map['terrain'] as $key => $terrain) {
            $this->assertTrue(preg_match('/^#[0-9a-f]{6}$/i', $terrain['color']) === 1, "$key has a colour, since there are no pictures");
        }
        $this->assertSame(['mode' => 'explored', 'radius' => 2], $map['rules']['fog'], 'a side sees only part of the delta');

        $seats = $rules->sides()['seats'];
        $this->assertSame(['alder', 'heron', 'otter', 'sedge'], array_keys($seats));
        $starts = [];
        foreach ($seats as $seat => $def) {
            $this->assertSame(3, count($def['start']), "$seat starts with three units");
            $this->assertSame(['tower', 'warband', 'barge'], array_values($def['start']), "$seat's tower, warband and barge");
            $starts = array_merge($starts, array_keys($def['start']));
        }
        $this->assertSame(12, count(array_unique($starts)), 'no two units start on one place');
        $this->assertTrue($rules->sides()['rename_units'], 'players may name their units');

        $types = $rules->unitTypes();
        $this->assertSame(['warband', 'barge', 'tower'], array_keys($types));
        $this->assertFalse($types['tower']['moves']);
        $this->assertSame(['channel', 'staithe'], $types['barge']['terrain'], 'a barge keeps to the water and the staithes');
        $this->assertFalse(in_array('channel', $types['warband']['terrain'], true), 'a warband cannot wade the channel');
        $this->assertSame(['hills'], $types['tower']['terrain']);

        $orders = $rules->orderTypes();
        $this->assertSame(['hold', 'move', 'support'], $orders['types']);
        $this->assertTrue($orders['support']['foreign'], 'a support may help a rival\'s unit');
        $this->assertSame('retreat', $rules->resolution()['dislodged']);
        $this->assertSame(['dormant_after' => 3, 'out_after' => 4], $rules->idle());
        $this->assertSame(20, $rules->turns()['hour'], 'one settlement a day, at a fixed hour');
        $this->assertSame(24, $rules->turns()['length_hours']);
        $this->assertSame(10, $rules->scoring()['unit']);
    }

    public function testTheChannelIsOneWaterwayAndTheFordIsTheOnlyWayAcrossOnFoot(): void
    {
        $map = MapSpec::normalize(Rulesets::load('reedmere')['map']);
        $grid = $map['layout'];
        $water = ['channel', 'staithe'];
        $reach = static function (array $grid, string $from, array $enter): array {
            [$c0, $r0] = array_map('intval', explode('_', $from));
            $seen = [$from => true];
            $queue = [[$c0, $r0]];
            while ($queue !== []) {
                [$c, $r] = array_shift($queue);
                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dc, $dr]) {
                    $x = $c + $dc;
                    $y = $r + $dr;
                    if (isset($grid[$y][$x]) && in_array($grid[$y][$x], $enter, true) && !isset($seen[$x . '_' . $y])) {
                        $seen[$x . '_' . $y] = true;
                        $queue[] = [$x, $y];
                    }
                }
            }
            return array_keys($seen);
        };
        $land = ['reeds', 'fen', 'hills', 'staithe'];
        // a barge from any house's start can reach the water of all the others
        $afloat = $reach($grid, '3_1', $water);
        foreach (['4_1', '3_4', '4_4', '3_0', '4_5'] as $place) {
            $this->assertTrue(in_array($place, $afloat, true), "a barge from 3_1 can reach $place");
        }
        // a warband of alder reaches all four houses' ground, over the Ford
        $afoot = $reach($grid, '2_1', $land);
        foreach (['2_4', '5_1', '5_4', '6_4'] as $place) {
            $this->assertTrue(in_array($place, $afoot, true), "a warband from 2_1 can walk to $place");
        }
        // without the Ford's staithes the banks are cut apart
        $noFord = $grid;
        foreach (['3_2', '4_2', '3_3', '4_3'] as $key) {
            [$c, $r] = array_map('intval', explode('_', $key));
            $noFord[$r][$c] = 'channel';
        }
        $this->assertFalse(in_array('5_1', $reach($noFord, '2_1', $land), true), 'the channel cannot be crossed on foot anywhere else');
    }

    public function testEveryPlaceTerrainUnitAndSeatHasItsOwnWording(): void
    {
        $config = Rulesets::load('reedmere');
        $lang = new Lang('reedmere');
        $names = [];
        for ($c = 0; $c < 8; $c++) {
            for ($r = 0; $r < 6; $r++) {
                $this->assertTrue($lang->has("place.{$c}_{$r}"), "place {$c}_{$r} is named");
                $names[] = $lang->t("place.{$c}_{$r}");
            }
        }
        $this->assertSame(48, count(array_unique($names)), 'no two places share a name');
        foreach (array_keys($config['map']['terrain']) as $terrain) {
            $this->assertTrue($lang->has("terrain.$terrain"), "the terrain $terrain is named");
        }
        foreach (array_keys($config['units']) as $unit) {
            $this->assertTrue($lang->has("unit.$unit"), "the unit $unit is named");
        }
        foreach (array_keys($config['sides']['seats']) as $seat) {
            $this->assertTrue($lang->has("seat.$seat"), "the seat $seat is named");
            $this->assertTrue(mb_strlen($lang->name($seat, 'seat')) >= 3 && mb_strlen($lang->name($seat, 'seat')) <= 32, "$seat's name fits a side's name");
        }
        $this->assertSame('houses', $lang->term('sides'), 'the sides are houses');
        $this->assertSame('House Alderwick', $lang->name('alder', 'seat'));
    }

    // ------------------------------------------------------------------ a round

    public function testARoundStartsWithFourSeatsAndTheirUnitsOnTheMap(): void
    {
        $this->assertSame(1, $this->turn()['turn_no']);
        $this->assertSame('open', $this->turn()['status']);
        $houses = [];
        foreach (['alder', 'heron', 'otter', 'sedge'] as $seat) {
            $houses[$seat] = $this->join($seat);
            $this->assertSame(3, count($houses[$seat]['units']), "$seat has three units");
        }
        $this->assertSame('House Alderwick', (string)$this->side($houses['alder']['side'])['name'], 'a seat takes the name of its house');
        $this->assertSame(['1_1', '2_1', '3_1'], array_map(fn(int $u): ?string => $this->placeOf($u), $houses['alder']['units']));
        $this->assertSame(['6_4', '5_4', '4_4'], array_map(fn(int $u): ?string => $this->placeOf($u), $houses['sedge']['units']));
        $this->assertSame('seat_taken', $this->refusal(fn() => $this->game->joiner->join($this->round, $this->user('late'), 'alder', null)), 'a taken seat is refused');
    }

    public function testATurnIsSettledWithAStandoffAForeignSupportAndAReportForEachHouse(): void
    {
        $alder = $this->join('alder');
        $heron = $this->join('heron');
        $otter = $this->join('otter');
        $sedge = $this->join('sedge');
        $alderBarge = $alder['units'][2];
        $otterBarge = $otter['units'][2];
        $sedgeBarge = $sedge['units'][2];

        // turn 1: two barges come up to the Ford from opposite sides
        $this->game->book->set($this->round, $alder['side'], [new OrderDraft($alderBarge, 'move', to: '3_2')]);
        $this->game->book->set($this->round, $sedge['side'], [new OrderDraft($sedgeBarge, 'move', to: '4_3')]);
        $this->settle();
        $this->assertSame(['3_2', '4_3'], [$this->placeOf($alderBarge), $this->placeOf($sedgeBarge)]);
        $this->assertSame('moved', $this->result($alderBarge, 1)['outcome']);
        $this->assertSame(2, $this->turn(2)['turn_no'], 'the next turn is open');

        // turn 2: both go for the empty staithe at 3_3 with the same strength, so nobody gets in
        $this->game->book->set($this->round, $alder['side'], [new OrderDraft($alderBarge, 'move', to: '3_3')]);
        $this->game->book->set($this->round, $sedge['side'], [new OrderDraft($sedgeBarge, 'move', to: '3_3')]);
        $this->settle();
        $this->assertSame(['3_2', '4_3'], [$this->placeOf($alderBarge), $this->placeOf($sedgeBarge)], 'a standoff leaves both where they were');
        $this->assertSame('bounced', $this->result($alderBarge, 2)['outcome']);
        $this->assertSame('bounced', $this->result($sedgeBarge, 2)['outcome']);

        // turn 3: otter's barge, a rival of both, supports alder's move, which is now the stronger
        $this->game->book->set($this->round, $alder['side'], [new OrderDraft($alderBarge, 'move', to: '3_3')]);
        $this->game->book->set($this->round, $sedge['side'], [new OrderDraft($sedgeBarge, 'move', to: '3_3')]);
        $this->game->book->set($this->round, $otter['side'], [new OrderDraft($otterBarge, 'support', to: '3_3', from: '3_2')]);
        $this->settle();
        $this->assertSame(['3_3', '4_3', '3_4'], [$this->placeOf($alderBarge), $this->placeOf($sedgeBarge), $this->placeOf($otterBarge)],
            'with a foreign support alder takes the staithe and sedge is turned back');
        $this->assertSame('supported', $this->result($otterBarge, 3)['outcome']);
        $this->assertSame('bounced', $this->result($sedgeBarge, 3)['outcome']);

        // nobody was lost, every house has a dispatch for every turn, and the houses rank on units
        foreach ([$alder, $heron, $otter, $sedge] as $house) {
            $this->assertSame(30, (int)$this->side($house['side'])['score'], 'three units at ten points each');
            foreach ([1, 2, 3] as $turn) {
                $this->assertTrue($this->game->reports->one($this->round, $house['side'], $turn) !== null, "a report of turn $turn");
            }
        }
        $this->assertSame(4, count($this->game->rankings($this->round, 10)));
    }

    public function testTheMapPageNamesEveryPlaceAndColoursTheTerrain(): void
    {
        $read = $this->game->map->read($this->round, null, null, true)['map'];
        $this->assertSame(48, count($read['places']));
        $byKey = array_column($read['places'], null, 'key');
        $this->assertSame(['Alder Staithe', 'Staithe'], [$byKey['2_1']['name'], $byKey['2_1']['terrain_name']]);
        $this->assertSame(['Northwest Ford', 'staithe'], [$byKey['3_2']['name'], $byKey['3_2']['terrain']]);
        $this->assertSame(['Channel', '#5b86a7'], [$read['terrain']['channel']['name'], $read['terrain']['channel']['color']]);
    }

    public function testEveryPictureItNamesIsThereAndInsideTheLimits(): void
    {
        $config = Rulesets::load('reedmere');
        $images = (new ConfigOrdersRuleset($config))->images();
        $this->assertSame([], Images::warnings('reedmere', $images), 'every file is there, readable and small');
        $this->assertSame(['logo.webp', 'banner.webp', 'favicon.png'], [$images['logo'], $images['banner'], $images['favicon']]);
        $this->assertSame(array_keys($config['map']['terrain']), array_keys($images['terrain']), 'each terrain has a tile');
        $this->assertSame(array_keys($config['units']), array_keys($images['units']), 'each unit has a portrait');
        $real = dirname(__DIR__, 2) . '/rulesets/reedmere/assets';
        foreach ([$images['logo'], $images['banner'], $images['favicon'], ...array_values($images['terrain']), ...array_values($images['units'])] as $file) {
            $this->assertTrue(is_file("$real/$file"), "assets/$file is in the package");
            $this->assertTrue(filesize("$real/$file") < Images::MAX_BYTES, "$file is inside the size limit");
        }
    }

    public function testTheLandAndTheWaterKeepEachUnitInItsPlace(): void
    {
        $alder = $this->join('alder');
        [$tower, $warband, $barge] = $alder['units'];
        $this->assertSame('blocked_terrain', $this->refusal(fn() => $this->game->book->set($this->round, $alder['side'], [new OrderDraft($warband, 'move', to: '3_1')])),
            'a warband cannot wade into the channel');
        $this->assertSame('cannot_move', $this->refusal(fn() => $this->game->book->set($this->round, $alder['side'], [new OrderDraft($tower, 'move', to: '1_0')])),
            'a watchtower never leaves its hill');
        // and what a unit may do is accepted: the barge poles up the channel, and may land on the staithe beside it
        $this->game->book->set($this->round, $alder['side'], [new OrderDraft($barge, 'move', to: '3_0')]);
        $this->game->book->set($this->round, $alder['side'], [new OrderDraft($barge, 'move', to: '2_1')]);
        $this->assertSame(1, $this->game->book->ordered($this->round, 1, $alder['side']), 'the latest order of a unit is the one that stands');
    }
}
