<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\MapReader;
use RealmForge\Core\ModuleContext;
use RealmForge\Core\ModuleError;
use RealmForge\Core\Modules;
use RealmForge\Core\Random;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

require_once __DIR__ . '/CombatTest.php';

/** A ruleset class with its own map and its own placement (the escape hatch of docs/RULESETS.md#map). */
final class OwnMapRuleset extends ConfigRuleset
{
    /** @var list<array<string,mixed>> what mapPlace() was asked */
    public static array $asked = [];

    public function mapLayout(array $spec, Random $random): ?array
    {
        $places = [];
        foreach ([0, 1, 2] as $x) {
            $places[] = ['key' => "{$x}_0", 'x' => $x, 'y' => 0, 'terrain' => 'plain'];
        }
        return ['places' => $places, 'links' => []];
    }

    public function mapPlace(string $kind, int $ref, array $free, array $occupants): ?string
    {
        self::$asked[] = ['kind' => $kind, 'free' => array_column($free, 'key'), 'on' => count($occupants)];
        return $kind === 'empire' ? ($ref % 2 === 0 ? '2_0' : '0_0') : null;
    }
}

/**
 * The map in a running game (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 3, #70), against a real database, on copies of the `test`
 * ruleset with a `map` section: it is made when the round starts, empires are placed as they are founded (spread, random, fixed
 * and by a ruleset class), a full map refuses with map_full, a restart places anew, a fallen empire leaves, the admin can make
 * the map again only before the first empire, the round's end clears it, the view and the module reader read it, and a ruleset
 * with no map is untouched.
 */
final class MapGameTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
        OwnMapRuleset::$asked = [];
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string,mixed> $map @return array<string,mixed> */
    private static function config(array $map = [], array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $shape = ($map['kind'] ?? 'grid') === 'graph' ? ['kind' => 'graph'] : ['kind' => 'grid', 'width' => 5, 'height' => 1];
        $c['map'] = array_replace($shape + ['terrain' => ['plain' => ['color' => '#88aa66']]], $map);
        $c['defeat'] = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 3, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]];
        return array_replace($c, $changes);
    }

    private function play(array|ConfigRuleset $ruleset): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $ruleset = is_array($ruleset) ? new ConfigRuleset($ruleset) : $ruleset;
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    private function userOf(Empire $e): int
    {
        return (int)$this->db()->fetchValue('SELECT user_id FROM empires WHERE empire_id = :e', ['e' => $e->id]);
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    private function map(): \RealmForge\Core\GameMap
    {
        return $this->game->map ?? throw new \LogicException('no map');
    }

    /** @return array<string,string> empire id => place key */
    private function standing(): array
    {
        return array_column($this->db()->fetchAll("SELECT ref_id, place_key FROM map_occupants WHERE round_id = :r AND kind = 'empire' ORDER BY ref_id", ['r' => $this->round]), 'place_key', 'ref_id');
    }

    private function count(string $table): int
    {
        return (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table");
    }

    // ------------------------------------------------------------------ making the map

    public function testTheMapIsMadeWhenTheRoundStarts(): void
    {
        $this->play(self::config(['width' => 4, 'height' => 3]));
        $this->assertTrue($this->map()->exists($this->round));
        $this->assertSame(12, $this->count('map_places'));
        $this->assertSame(0, $this->count('map_links'), 'a grid has no stored links');
        $this->assertSame(['grid', 4, 3, 4], array_values((array)$this->db()->fetchOne('SELECT kind, width, height, neighbours FROM maps WHERE round_id = :r', ['r' => $this->round])));
        $view = $this->map()->view($this->round);
        $this->assertSame(12, $view['counts']['places']);
        $this->assertSame('Plain 1', $view['places'][0]['name'], 'the name template with the terrain and the place\'s number');
        $this->assertSame('0_0', $view['places'][0]['key']);
        $this->assertSame(['plain' => ['name' => 'Plain', 'color' => '#88aa66']], $view['terrain']);
    }

    public function testARulesetWithNoMapHasNoMapAndNothingChanges(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $this->play($c);
        $this->assertNull($this->game->map);
        $this->assertNull($this->game->map());
        $e = $this->newEmpire('ann');
        $this->assertSame(0, $this->count('maps'));
        $this->assertSame(0, $this->count('map_occupants'));
        $this->assertNull($this->game->mapSubject(1));
        $this->assertNull($this->game->apiState($this->userOf($e))['empire']['place'], 'me has a place that is null');
    }

    public function testARoundWithNoMapGetsOneTheFirstTimeItIsNeeded(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('ann');
        $this->db()->execute('DELETE FROM maps');
        $this->assertFalse($this->map()->exists($this->round));
        $read = $this->map()->read($this->round, ['kind' => 'empire', 'ref' => $a->id]);
        $this->assertSame(5, $read['map']['counts']['places']);
        $this->assertSame(1, $read['map']['counts']['occupants'], 'the empire already playing is placed on it');
        $this->assertTrue($read['map']['you'] !== null);
    }

    public function testTheMapKeepsToItsLimits(): void
    {
        $this->play(self::config(['kind' => 'grid', 'width' => 50, 'height' => 50]));
        $this->assertSame(2500, $this->count('map_places'));
        $this->play(self::config(['kind' => 'graph', 'count' => 500]));
        $this->assertSame(500, $this->count('map_places'));
    }

    // ------------------------------------------------------------------ placing empires

    public function testEmpiresAreSpreadApart(): void
    {
        $this->play(self::config(['width' => 7]));
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('cat');
        $at = $this->standing();
        $this->assertCount(3, array_unique($at), 'one empire to a place');
        $col = static fn(string $key): int => (int)explode('_', $key)[0];
        $this->assertTrue(abs($col($at[$a->id]) - $col($at[$b->id])) >= 3, 'the second is far from the first: ' . json_encode($at));
        $this->assertTrue(abs($col($at[$c->id]) - $col($at[$a->id])) >= 2 && abs($col($at[$c->id]) - $col($at[$b->id])) >= 2, 'the third is far from both');
        $this->assertSame($at[$a->id], $this->map()->whereIs($this->round, 'empire', $a->id)['key']);
    }

    public function testEmpiresStayOffTerrainThatForbidsStarting(): void
    {
        $map = ['width' => 3, 'terrain' => ['lake' => ['weight' => 1, 'start' => false], 'plain' => ['weight' => 1]], 'layout' => ['lake plain lake']];
        $this->play(self::config($map));
        $a = $this->newEmpire('ann');
        $this->assertSame([$a->id => '1_0'], $this->standing());
        $this->refusal('map_full', fn() => $this->newEmpire('bob'));
    }

    public function testAFullMapRefusesAndTheFoundingIsRolledBack(): void
    {
        $this->play(self::config(['width' => 2]));
        $this->newEmpire('ann');
        $this->newEmpire('bob');
        $this->refusal('map_full', fn() => $this->newEmpire('cat'));
        $this->assertSame(2, $this->count('empires'), 'the refused empire was not founded');
        $this->assertSame(2, $this->count('map_occupants'));
        $this->assertTrue(isset((require __DIR__ . '/../../lang/engine/en.php')['error.map_full']), 'the refusal has its words');
    }

    public function testSeveralEmpiresMayShareAPlace(): void
    {
        $this->play(self::config(['width' => 2, 'start' => ['mode' => 'spread', 'per_place' => 2]]));
        foreach (['ann', 'bob', 'cat', 'dan'] as $name) {
            $this->newEmpire($name);
        }
        $this->assertSame([2, 2], array_values(array_count_values($this->standing())));
        $this->refusal('map_full', fn() => $this->newEmpire('eve'));
    }

    public function testFixedPlacesAreTakenInOrder(): void
    {
        $this->play(self::config(['width' => 5, 'start' => ['mode' => 'fixed', 'places' => ['4_0', '0_0']]]));
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->assertSame([$a->id => '4_0', $b->id => '0_0'], $this->standing());
        $this->refusal('map_full', fn() => $this->newEmpire('cat'));
    }

    public function testRandomPlacementFollowsTheDice(): void
    {
        $this->play(self::config(['width' => 5, 'start' => ['mode' => 'random']]));
        $this->dice->queue(0.0, 4.9);
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->assertSame([$a->id => '0_0', $b->id => '4_0'], $this->standing(), 'the last of the four places still free');
    }

    public function testARulesetClassPlacesAndMakesTheMap(): void
    {
        $this->play(new OwnMapRuleset(self::config(['kind' => 'grid', 'width' => 9, 'height' => 9, 'start' => ['mode' => 'class']])));
        $this->assertSame(3, $this->count('map_places'), 'the class\'s own layout, not the generated 9 by 9');
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $at = $this->standing();
        $this->assertSame([$a->id => $a->id % 2 === 0 ? '2_0' : '0_0', $b->id => $b->id % 2 === 0 ? '2_0' : '0_0'], $at, 'each went where the class said');
        $this->assertSame('empire', OwnMapRuleset::$asked[0]['kind']);
        $this->assertSame(['0_0', '1_0', '2_0'], OwnMapRuleset::$asked[0]['free']);
    }

    // ------------------------------------------------------------------ what happens to an empire

    public function testStartingOverPlacesTheEmpireAnew(): void
    {
        $this->play(self::config(['width' => 5, 'start' => ['mode' => 'fixed', 'places' => ['1_0', '3_0']]]));
        $a = $this->newEmpire('ann');
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $a->id]);
        $this->assertSame('1_0', $this->standing()[$a->id]);
        $e = $this->game->store->load($a->id);
        $this->game->defeat->fall($e, 'dead', 'no_land');
        $this->assertSame([], $this->standing(), 'a fallen empire leaves the map');
        $b = $this->newEmpire('bob');
        $this->assertSame('1_0', $this->standing()[$b->id], 'and its place is free for a newcomer');
        $this->game->defeat->restart($a->id, ['race' => 'human']);
        $this->assertSame('3_0', $this->standing()[$a->id], 'a restart is placed anew, where there is room');
    }

    public function testMeReportsThePlace(): void
    {
        $this->play(self::config(['width' => 5, 'start' => ['mode' => 'fixed', 'places' => ['2_0']]]));
        $a = $this->newEmpire('ann');
        $place = $this->game->apiState($this->userOf($a))['empire']['place'];
        $this->assertSame(['key' => '2_0', 'name' => 'Plain 3', 'terrain' => 'plain', 'terrain_name' => 'Plain', 'x' => 2, 'y' => 0], $place);
    }

    // ------------------------------------------------------------------ the view and the admin

    public function testTheViewNamesWhoStandsWhereAndMarksTheViewer(): void
    {
        $this->play(self::config(['width' => 5, 'start' => ['mode' => 'fixed', 'places' => ['0_0', '4_0']]]));
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $mine = $this->map()->view($this->round, $this->game->mapSubject($this->userOf($b)));
        $this->assertSame('4_0', $mine['you']);
        $this->assertSame([['kind' => 'empire', 'ref' => $b->id, 'name' => 'Bobria', 'mine' => true, 'owner' => null]], $mine['places'][4]['occupants']);
        $this->assertFalse($this->map()->view($this->round)['places'][4]['occupants'][0]['mine'], 'anyone else sees nobody as theirs');
        $this->assertNull($this->map()->view($this->round)['you']);
        $read = $this->map()->read($this->round, null, '4_0');
        $this->assertSame(['3_0'], array_column($read['place']['neighbours'], 'key'));
        $this->refusal('no_such_place', fn() => $this->map()->read($this->round, null, '9_9'));
        $names = array_column($this->map()->read($this->round, null, '2_0')['place']['neighbours'], 'name');
        sort($names);
        $this->assertSame(['Plain 2', 'Plain 4'], $names);
        $this->assertSame($a->id, $read['map']['places'][0]['occupants'][0]['ref']);
    }

    public function testTheAdminMayMakeTheMapAgainOnlyBeforeTheFirstEmpire(): void
    {
        $this->play(self::config(['width' => 6, 'height' => 6, 'terrain' => ['a' => ['weight' => 1], 'b' => ['weight' => 1]]]));
        $this->assertFalse($this->map()->locked($this->round));
        $this->dice->queue(...array_fill(0, 36, 0.0));
        $this->map()->regenerate($this->round);
        $this->assertSame(['a'], array_values(array_unique(array_column($this->map()->view($this->round)['places'], 'terrain'))), 'made again with the dice');
        $this->assertSame(36, $this->count('map_places'), 'a new map replaces the old, not a second one');
        $this->assertSame(1, $this->count('maps'));
        $this->newEmpire('ann');
        $this->assertTrue($this->map()->locked($this->round));
        $this->refusal('map_locked', fn() => $this->map()->regenerate($this->round));
        $this->assertSame(1, $this->count('map_occupants'), 'and the map is as it was');
    }

    // ------------------------------------------------------------------ the end of the round, and modules

    public function testEndingTheRoundClearsTheMap(): void
    {
        $this->play(self::config());
        $this->newEmpire('ann');
        $this->assertSame(5, $this->count('map_places'));
        $this->game->rounds->end($this->round);
        foreach (['maps', 'map_places', 'map_links', 'map_occupants'] as $table) {
            $this->assertSame(0, $this->count($table), "$table is cleared with the round");
        }
    }

    public function testAGraphMapKeepsItsLinks(): void
    {
        $this->play(self::config(['kind' => 'graph', 'places' => ['a' => [], 'b' => [], 'c' => []], 'links' => [['a', 'b', 2], ['b', 'c']],
            'start' => ['mode' => 'spread']]));
        $this->assertSame(4, $this->count('map_links'), 'both ways are stored');
        $view = $this->map()->view($this->round);
        $this->assertSame([['a' => 'a', 'b' => 'b', 'weight' => 2], ['a' => 'b', 'b' => 'c', 'weight' => 1]], $view['links'], 'and read once');
        $this->assertSame('A', $view['places'][0]['name']);
        $this->dice->queue(0.0);
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->assertSame([$a->id => 'a', $b->id => 'c'], $this->standing(), 'the first by the dice, the second at the far end by the links');
        $near = $this->map()->read($this->round, null, 'b')['place']['neighbours'];
        $this->assertSame(['a' => 2, 'c' => 1], array_column($near, 'weight', 'key'));
    }

    public function testAModuleOnApi2ReadsTheMapAndCannotWriteToIt(): void
    {
        $this->play(self::config(['width' => 3, 'start' => ['mode' => 'fixed', 'places' => ['1_0']]]));
        $a = $this->newEmpire('ann');
        $modules = new Modules($this->db(), $this->clock, ['modules' => ['dir' => sys_get_temp_dir() . '/rf-map-no-modules', 'verify' => false]], 'empire', 'test');
        $context = new ModuleContext('seer', ['api' => 2], $this->db(), $this->clock, $this->game, $modules);
        $reader = $context->map();
        $this->assertTrue($reader instanceof MapReader);
        $this->assertSame('grid', $reader->kind());
        $this->assertSame(3, count($reader->places()));
        $this->assertSame('1_0', $reader->whereIs('empire', $a->id)['key']);
        $this->assertSame([['kind' => 'empire', 'ref' => $a->id, 'place' => '1_0', 'name' => 'Annria']], $reader->occupants('1_0'));
        $this->assertSame([], $reader->occupants('0_0'));
        $this->assertNull($reader->place('9_9'));
        foreach (['put', 'vacate', 'regenerate', 'ensure', 'roundStarted'] as $write) {
            $this->assertFalse(method_exists($reader, $write), "the reader has no $write()");
        }
        $old = new ModuleContext('seer', ['api' => 1], $this->db(), $this->clock, $this->game, $modules);
        $e = $this->assertThrows(ModuleError::class, fn() => $old->map());
        $this->assertContains('module API 1, which has no map()', $e->getMessage());
    }

    public function testAModuleGetsNullWhenTheRulesetHasNoMap(): void
    {
        $this->play(require __DIR__ . '/../rulesets/test.php');
        $modules = new Modules($this->db(), $this->clock, ['modules' => ['dir' => sys_get_temp_dir() . '/rf-map-no-modules', 'verify' => false]], 'empire', 'test');
        $this->assertNull((new ModuleContext('seer', ['api' => 2], $this->db(), $this->clock, $this->game, $modules))->map());
    }
}
