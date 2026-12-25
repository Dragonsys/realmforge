<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\MapSpec;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Game;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;

require_once __DIR__ . '/CombatTest.php';

/**
 * The two additions to the core's map for the Orders family (docs/CORE_SPEC.md#the-map): the `unit` occupant, one to a place, and a
 * viewer made of several things (a side and all its units), whose sight is the union of what each sees, whose units are all `mine`,
 * and whose explored places belong to the side and outlive any one unit. The empire family's single-thing viewer is checked by the
 * map tests of the empire games (MapRulesGameTest); the last tests here pin down that the single-thing shape reads as it did.
 */
final class OrdersMapTest extends DbTestCase
{
    protected const RULESET = 'orderstest';
    private const T0 = 1_800_000_000;

    private Game $game;
    private int $round;
    private int $users = 0;

    public function setUp(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->users = 0;
        $this->start(Rulesets::load('orderstest'));
    }

    /** @param array<string,mixed> $config */
    private function start(array $config): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->game = new Game($this->db(), new ConfigOrdersRuleset($config), static::$config, new Clock(self::T0), new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    /**
     * A player with a side whose units stand at the given places. @param array<string,string> $units place => unit type
     * @return array{user:int, side:int, units:list<int>}
     */
    private function side(string $name, array $units): array
    {
        $db = $this->db();
        $db->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => $name . ++$this->users, 'e' => "$name{$this->users}@example.test", 'p' => 'x']);
        $user = (int)$db->lastInsertId();
        $db->execute("INSERT INTO ord_sides (round_id, user_id, name, joined_at, state) VALUES (:r, :u, :n, 0, '{}')", ['r' => $this->round, 'u' => $user, 'n' => ucfirst($name)]);
        $side = (int)$db->lastInsertId();
        $ids = [];
        foreach ($units as $place => $type) {
            $db->execute("INSERT INTO ord_units (round_id, side_id, type, created_turn, state) VALUES (:r, :s, :t, 1, '{}')", ['r' => $this->round, 's' => $side, 't' => $type]);
            $id = (int)$db->lastInsertId();
            $this->game->map->put($this->round, 'unit', $id, (string)$place, ['kind' => 'side', 'ref' => $side]);
            $ids[] = $id;
        }
        return ['user' => $user, 'side' => $side, 'units' => $ids];
    }

    /** @return list<string> the keys of the places the viewer sees now, sorted */
    private function seen(array $viewer, bool $visibleOnly = false): array
    {
        $places = $this->game->map->view($this->round, $viewer)['places'];
        $keys = array_column($visibleOnly ? array_filter($places, static fn(array $p): bool => $p['visible']) : $places, 'key');
        sort($keys);
        return $keys;
    }

    /** @param list<array<string,mixed>> $places @return list<string> their keys, sorted */
    private static function keys(array $places): array
    {
        $keys = array_column($places, 'key');
        sort($keys);
        return $keys;
    }

    // ------------------------------------------------------------------ the unit occupant

    public function testAUnitIsAKindOfOccupant(): void
    {
        $this->assertTrue(in_array('unit', MapSpec::OCCUPANTS, true));
        $a = $this->side('ann', ['0_0' => 'footman']);
        $view = $this->game->map->view($this->round, null, true);
        $on = array_values(array_filter($view['places'], static fn(array $p): bool => $p['occupants'] !== []));
        $this->assertCount(1, $on);
        $this->assertSame('0_0', $on[0]['key']);
        $this->assertSame(['kind' => 'unit', 'ref' => $a['units'][0], 'name' => 'Footman', 'mine' => false, 'owner' => ['kind' => 'side', 'ref' => $a['side']]], $on[0]['occupants'][0]);
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->game->map->put($this->round, 'ship', 1, '0_0'), 'other kinds are still refused');
    }

    public function testAPlaceHoldsOneUnitWhenUnitsArePlacedByTheMap(): void
    {
        $a = $this->side('ann', []);
        $placed = [];
        for ($i = 1; $i <= 11; $i++) {
            $this->db()->execute("INSERT INTO ord_units (round_id, side_id, type, created_turn, state) VALUES (:r, :s, 'footman', 1, '{}')", ['r' => $this->round, 's' => $a['side']]);
            $placed[] = $this->game->map->place($this->round, 'unit', (int)$this->db()->lastInsertId(), ['kind' => 'side', 'ref' => $a['side']]);
        }
        $this->assertCount(11, array_unique($placed), 'eleven units on eleven different places');
        $this->assertFalse(in_array('1_1', $placed, true), 'and none on the lake, which no one may start on');
        $this->db()->execute("INSERT INTO ord_units (round_id, side_id, type, created_turn, state) VALUES (:r, :s, 'footman', 1, '{}')", ['r' => $this->round, 's' => $a['side']]);
        $id = (int)$this->db()->lastInsertId();
        $e = $this->assertThrows(GameError::class, fn() => $this->game->map->place($this->round, 'unit', $id, null));
        $this->assertSame('map_full', $e instanceof GameError ? $e->key : '');
    }

    // ------------------------------------------------------------------ a viewer made of several things

    public function testASideSeesWhatAnyOfItsUnitsSees(): void
    {
        $a = $this->side('ann', ['0_0' => 'footman', '3_2' => 'footman']);
        $viewer = $this->game->mapSubject($a['user']);
        $this->assertSame('side', $viewer['kind']);
        $this->assertSame($a['side'], $viewer['ref']);
        $this->assertSame([['kind' => 'unit', 'ref' => $a['units'][0]], ['kind' => 'unit', 'ref' => $a['units'][1]]], $viewer['things']);
        // radius 1 on a grid with four neighbours: a unit and the places next to it
        $this->assertSame(['0_0', '0_1', '1_0', '2_2', '3_1', '3_2'], $this->seen($viewer, true));
        $this->assertSame('explored', $this->game->map->view($this->round, $viewer)['fog']['mode']);
    }

    public function testEveryUnitOfTheSideIsMineAndNoOneElsesIs(): void
    {
        $a = $this->side('ann', ['0_0' => 'footman', '3_2' => 'footman']);
        $b = $this->side('bob', ['1_0' => 'footman']);
        $view = $this->game->map->view($this->round, $this->game->mapSubject($a['user']));
        $units = [];
        foreach ($view['places'] as $p) {
            foreach ($p['occupants'] as $o) {
                $units[$p['key']] = $o['mine'];
            }
        }
        $this->assertSame(['0_0' => true, '1_0' => false, '3_2' => true], $units, 'the neighbour in sight is shown and is not mine');
        $this->assertNull($view['you'], 'a side stands in many places, so it has no one place');
        $this->assertSame(['0_0', '0_1', '1_0', '2_2', '3_1', '3_2'], $this->seen($this->game->mapSubject($a['user']), true));
        $this->assertSame(['0_0', '1_0', '1_1', '2_0'], array_slice($this->seen($this->game->mapSubject($b['user']), true), 0, 4), 'bob sees around his own unit');
    }

    public function testASideWithoutUnitsOnTheMapSeesNothing(): void
    {
        $a = $this->side('ann', []);
        $viewer = $this->game->mapSubject($a['user']);
        $this->assertSame([], $viewer['things']);
        $this->assertSame([], $this->seen($viewer));
        $this->assertSame(0, $this->game->map->view($this->round, $viewer)['counts']['places']);
    }

    public function testTheExploredPlacesBelongToTheSideAndOutliveAUnit(): void
    {
        $a = $this->side('ann', ['0_0' => 'footman', '3_2' => 'footman']);
        $viewer = $this->game->mapSubject($a['user']);
        $this->assertSame(6, count($this->seen($viewer, true)), 'the first look keeps what was in sight');
        // the unit at 3_2 is destroyed: its place and the ones around it fall out of sight, but are remembered
        $this->game->map->vacate($this->round, 'unit', $a['units'][1]);
        $viewer = $this->game->mapSubject($a['user'] );
        $viewer['things'] = [['kind' => 'unit', 'ref' => $a['units'][0]]];
        $view = $this->game->map->view($this->round, $viewer);
        $this->assertSame(['0_0', '0_1', '1_0', '2_2', '3_1', '3_2'], self::keys($view['places']), 'the known places are the same');
        $visible = self::keys(array_filter($view['places'], static fn(array $p): bool => $p['visible']));
        $this->assertSame(['0_0', '0_1', '1_0'], $visible, 'only the survivor\'s are in sight');
        $this->assertSame(3, $view['counts']['places'] - count($visible));
        $this->assertSame(6, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM map_seen WHERE round_id = :r AND viewer_kind = 'side' AND viewer_ref = :s", ['r' => $this->round, 's' => $a['side']]), 'kept under the side, not under a unit');
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM map_seen WHERE round_id = :r AND viewer_kind = 'unit'", ['r' => $this->round]));
    }

    public function testASideThatLostEveryUnitStillRemembersAndSeesNothingNew(): void
    {
        $a = $this->side('ann', ['0_0' => 'footman']);
        $this->seen($this->game->mapSubject($a['user']));
        $this->game->map->vacate($this->round, 'unit', $a['units'][0]);
        $view = $this->game->map->view($this->round, ['kind' => 'side', 'ref' => $a['side'], 'things' => [['kind' => 'unit', 'ref' => $a['units'][0]]]]);
        $this->assertSame(['0_0', '0_1', '1_0'], self::keys($view['places']));
        $this->assertSame([false, false, false], array_column($view['places'], 'visible'));
        $this->assertSame(0, $view['counts']['occupants']);
    }

    public function testTheAdminAndAnonymousReadersAreAsBefore(): void
    {
        $this->side('ann', ['0_0' => 'footman']);
        $this->assertSame(12, count($this->game->map->view($this->round, null, true)['places']), 'the admin sees every place');
        $this->assertSame(0, count($this->game->map->view($this->round, null)['places']), 'a visitor with no place sees none, as before');
    }

    public function testInAGameWithNoFogTheViewerSeesEverything(): void
    {
        $config = Rulesets::load('orderstest');
        unset($config['map']['rules']);
        $this->start($config);
        $a = $this->side('ann', ['0_0' => 'footman']);
        $view = $this->game->map->view($this->round, $this->game->mapSubject($a['user']));
        $this->assertSame(12, count($view['places']));
        $this->assertSame('none', $view['fog']['mode']);
        $mine = [];
        foreach ($view['places'] as $p) {
            foreach ($p['occupants'] as $o) {
                $mine[] = $o['mine'];
            }
        }
        $this->assertSame([true], $mine);
    }

    // ------------------------------------------------------------------ the ruleset's own sight

    /** The same map read through a sight hook, which is asked once for each thing the viewer is made of. */
    private function hooked(\Closure $sight): \RealmForge\Core\GameMap
    {
        return new \RealmForge\Core\GameMap($this->db(), new Clock(self::T0), new FixedRandom(), $this->game->map->spec(),
            new \RealmForge\Core\Lang('orderstest'), new \RealmForge\Core\MapHooks(sight: $sight));
    }

    public function testTheSightHookIsAskedForEachThingAndTheAnswersAreJoined(): void
    {
        $a = $this->side('ann', ['0_0' => 'footman', '3_2' => 'tower']);
        $asked = [];
        $map = $this->hooked(static function (array $thing, array $distances) use (&$asked): ?array {
            $asked[] = $thing['kind'] . ':' . $thing['ref'] . '@' . $thing['place'];
            // the unit at 0_0 sees two steps, the one at 3_2 has nothing to say
            return $thing['place'] === '0_0' ? array_keys(array_filter($distances, static fn(int $d): bool => $d <= 2)) : [];
        });
        $viewer = ['kind' => 'side', 'ref' => $a['side'], 'things' => [['kind' => 'unit', 'ref' => $a['units'][0]], ['kind' => 'unit', 'ref' => $a['units'][1]]]];
        $keys = array_column($map->view($this->round, $viewer)['places'], 'key');
        sort($keys);
        $this->assertSame(['unit:' . $a['units'][0] . '@0_0', 'unit:' . $a['units'][1] . '@3_2'], $asked, 'once for each unit, with its place');
        $this->assertSame(['0_0', '0_1', '0_2', '1_0', '1_1', '2_0', '3_2'], $keys, 'two steps from 0_0, and the second unit\'s own place though the hook gave it nothing');
    }

    public function testInAGameWithNoFogAHookWithNoOpinionLeavesTheViewerSeeingAll(): void
    {
        $config = Rulesets::load('orderstest');
        unset($config['map']['rules']);
        $this->start($config);
        $a = $this->side('ann', ['0_0' => 'footman', '3_2' => 'tower']);
        $viewer = ['kind' => 'side', 'ref' => $a['side'], 'things' => [['kind' => 'unit', 'ref' => $a['units'][0]], ['kind' => 'unit', 'ref' => $a['units'][1]]]];
        $none = $this->hooked(static fn(array $thing, array $distances): ?array => null);
        $this->assertSame(12, count($none->view($this->round, $viewer)['places']));
        $some = $this->hooked(static fn(array $thing, array $distances): ?array => $thing['place'] === '0_0' ? ['1_0'] : null);
        $this->assertSame(12, count($some->view($this->round, $viewer)['places']), 'one unit with no opinion in a game with no fog: all of it');
        $own = $this->hooked(static fn(array $thing, array $distances): ?array => ['1_0']);
        $view = $own->view($this->round, $viewer);
        $this->assertSame('custom', $view['fog']['mode']);
        $this->assertSame(['0_0', '1_0', '3_2'], self::keys($view['places']));
    }

    // ------------------------------------------------------------------ a single viewer is unchanged

    public function testASingleThingViewerReadsAsItAlwaysDid(): void
    {
        $a = $this->side('ann', ['0_0' => 'footman', '3_2' => 'footman']);
        $one = ['kind' => 'unit', 'ref' => $a['units'][1]];
        $view = $this->game->map->view($this->round, $one);
        $this->assertSame('3_2', $view['you'], 'the one place it stands on');
        $this->assertSame(['2_2', '3_1', '3_2'], self::keys($view['places']));
        $mine = [];
        foreach ($view['places'] as $p) {
            foreach ($p['occupants'] as $o) {
                $mine[$p['key']] = $o['mine'];
            }
        }
        $this->assertSame(['3_2' => true], $mine);
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM map_seen WHERE viewer_kind = 'unit' AND viewer_ref = :u AND place_key = '3_2'", ['u' => $a['units'][1]]),
            'explored places are kept under the thing itself');
    }
}
