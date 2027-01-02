<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\MapDrawing;
use RealmForge\Core\MapGenerator;
use RealmForge\Core\MapSpec;
use RealmForge\Core\MapTopology;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php';

/**
 * The map's parts that need no database (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 3, #70): the `map` section and what the
 * schema refuses, its defaults, who is next to whom on a grid, a hex map and a graph, the generator (the same dice make the
 * same map; terrain weights; smoothing; fixed layouts), the drawing's numbers, and a ruleset with no `map` that has none.
 */
final class MapTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function hex(array $more = []): array
    {
        return array_replace(['kind' => 'hex', 'width' => 4, 'height' => 3, 'terrain' => [
            'meadow' => ['weight' => 3, 'color' => '#7aa65a'], 'hills' => ['weight' => 1, 'color' => '#a8925a'],
            'lake' => ['weight' => 1, 'color' => '#4a78b0', 'start' => false]]], $more);
    }

    /** @return list<string> the problems of a section, as "path message" */
    private static function problems(mixed $section): array
    {
        return array_map(static fn(array $p): string => $p[0] . ' ' . $p[1], MapSpec::problems($section));
    }

    private function assertProblem(string $needle, mixed $section): void
    {
        $this->assertContains($needle, implode("\n", self::problems($section)), 'the schema names ' . $needle);
    }

    // ------------------------------------------------------------------ the section

    public function testAGoodSectionIsAccepted(): void
    {
        $this->assertSame([], self::problems(null), 'no section is no map');
        foreach ([
            ['kind' => 'grid', 'width' => 5, 'height' => 4],
            ['kind' => 'grid', 'width' => 5, 'height' => 4, 'neighbours' => 8, 'smoothing' => 2, 'name' => '{terrain} {n} at {x},{y}'],
            self::hex(),
            self::hex(['start' => ['mode' => 'fixed', 'per_place' => 2, 'places' => ['0_0', '1_0']]]),
            ['kind' => 'graph', 'count' => 12, 'density' => 0.5],
            ['kind' => 'graph', 'places' => ['a' => ['terrain' => 'open', 'x' => 0, 'y' => 0], 'b' => []], 'links' => [['a', 'b', 3]]],
        ] as $i => $section) {
            $this->assertSame([], self::problems($section), "section $i is good: " . implode('; ', self::problems($section)));
        }
        $fixed = ['kind' => 'grid', 'layout' => ['meadow meadow hills', ['hills', 'lake', 'meadow']], 'terrain' => self::hex()['terrain']];
        $this->assertSame([], self::problems($fixed), 'a layout of text rows and list rows');
    }

    public function testTheSchemaRefusesABadSection(): void
    {
        $this->assertProblem('map must be a list of settings', 'grid');
        $this->assertProblem('map.kind must be one of grid, hex, graph', ['kind' => 'sphere']);
        $this->assertProblem('map.kind must be one of', []);
        $this->assertProblem('map.colour is not a map setting', ['kind' => 'grid', 'width' => 2, 'height' => 2, 'colour' => 'red']);
        // size and limits
        $this->assertProblem('map.width must be a whole number from 1 to 100', ['kind' => 'grid', 'height' => 4]);
        $this->assertProblem('map.height must be a whole number from 1 to 100', ['kind' => 'hex', 'width' => 4, 'height' => 101]);
        $this->assertProblem('make 2601 cells, over the 2500', ['kind' => 'grid', 'width' => 51, 'height' => 51]);
        $this->assertSame([], self::problems(['kind' => 'grid', 'width' => 50, 'height' => 50]), '2,500 cells are allowed');
        $this->assertProblem('map.count must be a whole number from 2 to 500', ['kind' => 'graph', 'count' => 501]);
        $this->assertSame([], self::problems(['kind' => 'graph', 'count' => 500]), '500 places are allowed');
        $this->assertProblem('map.neighbours must be 4 or 8', ['kind' => 'grid', 'width' => 3, 'height' => 3, 'neighbours' => 6]);
        $this->assertProblem('map.neighbours is 6 for a hex map', ['kind' => 'hex', 'width' => 3, 'height' => 3, 'neighbours' => 4]);
        // each kind's own keys
        $this->assertProblem('map.places is for a graph map', ['kind' => 'grid', 'width' => 3, 'height' => 3, 'places' => []]);
        $this->assertProblem('map.width is for a grid or hex map', ['kind' => 'graph', 'count' => 3, 'width' => 3]);
        $this->assertProblem('map.places or count is needed, and only one', ['kind' => 'graph']);
        $this->assertProblem('map.places or count is needed, and only one', ['kind' => 'graph', 'count' => 3, 'places' => ['a' => []]]);
        $this->assertProblem('map.density is for a generated graph', ['kind' => 'graph', 'places' => ['a' => [], 'b' => []], 'density' => 0.2]);
        $this->assertProblem('map.density must be a number from 0 to 1', ['kind' => 'graph', 'count' => 4, 'density' => 2]);
        // terrain
        $this->assertProblem('map.terrain.Bad is not a short lowercase key', self::hex(['terrain' => ['Bad' => []]]));
        $this->assertProblem('map.terrain.meadow.weight must be a whole number from 0 to 100', self::hex(['terrain' => ['meadow' => ['weight' => -1]]]));
        $this->assertProblem('map.terrain.meadow.color must be a colour', self::hex(['terrain' => ['meadow' => ['color' => 'green']]]));
        $this->assertProblem('map.terrain.meadow.shine is not a terrain setting', self::hex(['terrain' => ['meadow' => ['shine' => 1]]]));
        $this->assertProblem('map.terrain needs a weight above 0', self::hex(['terrain' => ['meadow' => ['weight' => 0]]]));
        $this->assertProblem('map.terrain needs at least one terrain an empire may start on', self::hex(['terrain' => ['lake' => ['start' => false]]]));
        $this->assertProblem('map.terrain must be a list of terrain => settings', self::hex(['terrain' => ['meadow']]));
        $this->assertProblem('map.smoothing must be a whole number from 0 to 5', self::hex(['smoothing' => 6]));
        $this->assertProblem('map.name must be a short text that may use {terrain}', self::hex(['name' => 'The {colour} {n}']));
        // fixed layouts
        $this->assertProblem('the terrain section does not have', ['kind' => 'grid', 'layout' => ['meadow moon']] + self::hex());
        $this->assertProblem('as long as the first', ['kind' => 'grid', 'layout' => ['meadow meadow', 'meadow']] + self::hex());
        $this->assertProblem('map.width is 5 but the layout is 3', ['kind' => 'grid', 'width' => 5, 'layout' => ['meadow meadow hills']] + self::hex());
        $this->assertProblem('map.layout must be a list of rows', ['kind' => 'grid', 'layout' => 'meadow'] + self::hex());
        $this->assertProblem('map.places.a.terrain is not one of the terrain this map defines',
            ['kind' => 'graph', 'places' => ['a' => ['terrain' => 'moon'], 'b' => []], 'terrain' => self::hex()['terrain']]);
        $this->assertProblem('map.places.a needs both x and y', ['kind' => 'graph', 'places' => ['a' => ['x' => 1], 'b' => []]]);
        $this->assertProblem('map.links.0 must be [place, place]', ['kind' => 'graph', 'places' => ['a' => [], 'b' => []], 'links' => [['a', 'zed']]]);
        $this->assertProblem('map.links.0 joins a place to itself', ['kind' => 'graph', 'places' => ['a' => [], 'b' => []], 'links' => [['a', 'a']]]);
        $this->assertProblem('map.links.1 is a second link', ['kind' => 'graph', 'places' => ['a' => [], 'b' => []], 'links' => [['a', 'b'], ['b', 'a']]]);
        $this->assertProblem('map.links.0 has a weight', ['kind' => 'graph', 'places' => ['a' => [], 'b' => []], 'links' => [['a', 'b', 0]]]);
        // placement
        $this->assertProblem('map.start.mode must be one of spread, random, fixed, class', self::hex(['start' => ['mode' => 'nearest']]));
        $this->assertProblem('map.start.places is needed with the mode fixed', self::hex(['start' => ['mode' => 'fixed']]));
        $this->assertProblem('map.start.per_place must be a whole number', self::hex(['start' => ['per_place' => 0]]));
        $this->assertProblem("map.start.places names '9_9', which is not a place of this map", self::hex(['start' => ['mode' => 'fixed', 'places' => ['9_9']]]));
        $this->assertProblem('map.start.depth is not a placement setting', self::hex(['start' => ['depth' => 1]]));
    }

    public function testTheSchemaOfARulesetTakesTheMapAndChecksTerrainPictures(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $this->assertSame([], (new RulesetSchema())->validate($c), 'no map section is fine');
        $c['map'] = self::hex();
        $this->assertSame([], (new RulesetSchema())->validate($c));
        $c['images'] = ['terrain' => ['meadow' => 'm.png', 'hills' => 'h.png']];
        $this->assertSame([], (new RulesetSchema())->validate($c), 'terrain pictures of the map\'s terrain');
        $c['images'] = ['terrain' => ['moon' => 'm.png']];
        $this->assertContains('images.terrain.moon is not one of the terrain this ruleset defines', implode("\n", (new RulesetSchema())->validate($c)));
        unset($c['map']);
        $this->assertSame([], (new RulesetSchema())->validate($c), 'without a map any short key still goes, as before');
        $c['map'] = ['kind' => 'torus'];
        $this->assertContains('map.kind must be one of grid, hex, graph', implode("\n", (new RulesetSchema())->validate($c)));
        $this->assertThrows(InvalidRulesetException::class, fn() => new ConfigRuleset($c));
        unset($c['images']);
        $c['layout'] = ['pages' => ['map' => ['columns' => 2, 'place' => ['side' => ['map.places'], 'main' => ['*']]]]];
        $c['map'] = self::hex();
        $this->assertSame([], (new RulesetSchema())->validate($c), 'the Map page has sections a layout may place');
        $c['navigation'] = ['hide' => ['map']];
        $this->assertSame([], (new RulesetSchema())->validate($c), 'and the Map link may be hidden or ordered');
        $c['navigation'] = ['links' => [['key' => 'map', 'label' => 'nav.map', 'path' => '/map']]];
        $this->assertContains('is already the key of another link', implode("\n", (new RulesetSchema())->validate($c)));
    }

    public function testTheSectionHasItsDefaults(): void
    {
        $this->assertNull(MapSpec::normalize(null));
        $this->assertNull(MapSpec::normalize(['kind' => 'torus']), 'a section the schema refuses is no map');
        $grid = MapSpec::normalize(['kind' => 'grid', 'width' => 5, 'height' => 4]);
        $this->assertSame(['grid', 5, 4, 4, 0, 1], [$grid['kind'], $grid['width'], $grid['height'], $grid['neighbours'], $grid['smoothing'], $grid['start']['per_place']]);
        $this->assertSame(['open' => ['weight' => 1, 'color' => '#9aa987', 'start' => true]], $grid['terrain'], 'one terrain unless the ruleset names some');
        $this->assertSame(['spread', '{terrain} {n}', null, null, []], [$grid['start']['mode'], $grid['name'], $grid['layout'], $grid['places'], $grid['links']]);
        $this->assertSame(6, MapSpec::normalize(self::hex())['neighbours']);
        $this->assertSame(8, MapSpec::normalize(['kind' => 'grid', 'width' => 2, 'height' => 2, 'neighbours' => 8])['neighbours']);
        $layout = MapSpec::normalize(['kind' => 'grid', 'layout' => ['meadow hills', 'hills meadow'], 'terrain' => self::hex()['terrain']]);
        $this->assertSame([[ 'meadow', 'hills'], ['hills', 'meadow']], $layout['layout']);
        $this->assertSame([2, 2], [$layout['width'], $layout['height']], 'a layout gives the size');
        $graph = MapSpec::normalize(['kind' => 'graph', 'places' => ['a' => ['x' => 5, 'y' => 6], 'b' => []], 'links' => [['a', 'b']]]);
        $this->assertSame(['open', 5, 6], [$graph['places']['a']['terrain'], $graph['places']['a']['x'], $graph['places']['a']['y']]);
        $this->assertSame([null, null, 2, [['a', 'b', 1]]], [$graph['places']['b']['x'], $graph['places']['b']['y'], $graph['count'], $graph['links']]);
        $this->assertSame('#7aa65a', MapSpec::normalize(self::hex(['terrain' => ['meadow' => ['color' => '#7AA65A']]]))['terrain']['meadow']['color'], 'colours are lower case');
    }

    // ------------------------------------------------------------------ who is next to whom

    public function testGridNeighboursAreFourOrEight(): void
    {
        $around = static fn(int $n, int $x, int $y): array => array_map(static fn(array $c): string => MapTopology::key('grid', $c[0], $c[1]),
            MapTopology::around('grid', $n, $x, $y));
        $this->assertSame(['3_2', '1_2', '2_3', '2_1'], $around(4, 2, 2));
        $this->assertSame(8, count($around(8, 2, 2)));
        $this->assertTrue(in_array('3_3', $around(8, 2, 2), true) && !in_array('3_3', $around(4, 2, 2), true), 'a diagonal is a neighbour only with 8');
        $places = [];
        foreach ([0, 1, 2] as $y) {
            foreach ([0, 1, 2] as $x) {
                $places[] = ['key' => "{$x}_$y", 'x' => $x, 'y' => $y];
            }
        }
        $four = MapTopology::adjacency('grid', 4, $places, []);
        $this->assertSame(['1_0' => 1, '0_1' => 1], $four['0_0'], 'a corner has two');
        $this->assertSame(4, count($four['1_1']));
        $this->assertSame(8, count(MapTopology::adjacency('grid', 8, $places, [])['1_1']));
        $this->assertSame(3, count(MapTopology::adjacency('grid', 8, $places, [])['0_0']));
    }

    public function testHexNeighboursAreSixAndAxial(): void
    {
        $this->assertSame('2_1', MapTopology::key('hex', 2 - 0, 1), 'q 2, r 1 is column 2 of row 1');
        $this->assertSame('3_2', MapTopology::key('hex', 2, 2), 'q counts from the row\'s own left edge, shifted by half a row');
        $this->assertSame([2, 2], MapTopology::coords('hex', '3_2'));
        $this->assertSame([3, 2], MapTopology::coords('grid', '3_2'));
        $this->assertNull(MapTopology::coords('grid', 'a_b'));
        $this->assertSame(6, count(MapTopology::around('hex', 6, 1, 1)));
        // a 5 by 5 hex map: the middle cell touches six, a corner two or three
        $spec = MapSpec::normalize(['kind' => 'hex', 'width' => 5, 'height' => 5]);
        $cells = MapGenerator::make($spec, new FixedRandom())['places'];
        $near = MapTopology::adjacency('hex', 6, $cells, []);
        $this->assertSame(25, count($near));
        $this->assertSame(6, count($near['2_2']));
        $this->assertSame(2, count($near['0_0']), 'the top left corner');
        $this->assertSame(3, count($near['4_0']) , 'the top right corner');
        foreach ($near as $key => $others) {
            foreach (array_keys($others) as $other) {
                $this->assertTrue(isset($near[$other][$key]), "$key and $other are neighbours both ways");
            }
        }
        // in a pointy-top layout an even row sits half a cell left of the row above it: 2_2 touches 1_1 and 2_1 above, 1_3 and 2_3 below
        $this->assertSame(['1_1', '1_2', '1_3', '2_1', '2_3', '3_2'], (static function (array $k): array { sort($k); return $k; })(array_keys($near['2_2'])));
    }

    public function testGraphNeighboursAreTheLinksWithTheirWeights(): void
    {
        $places = [['key' => 'a', 'x' => 0, 'y' => 0], ['key' => 'b', 'x' => 1, 'y' => 0], ['key' => 'c', 'x' => 2, 'y' => 0], ['key' => 'd', 'x' => 3, 'y' => 0]];
        $links = [['a' => 'a', 'b' => 'b', 'weight' => 2], ['a' => 'b', 'b' => 'c', 'weight' => 5], ['a' => 'a', 'b' => 'c', 'weight' => 9]];
        $near = MapTopology::adjacency('graph', 0, $places, $links);
        $this->assertSame(['b' => 2, 'c' => 9], $near['a']);
        $this->assertSame(['a' => 2, 'c' => 5], $near['b'], 'a link joins both ways');
        $this->assertSame([], $near['d'], 'a place with no link has no neighbour');
        $this->assertSame(['a' => 0, 'b' => 2, 'c' => 7], MapTopology::distances($near, ['a']), 'the cheaper way round beats the direct link; d is out of reach');
        $this->assertSame(['a' => 0, 'b' => 0, 'c' => 5], MapTopology::distances($near, ['a', 'b']), 'from several places at once');
    }

    // ------------------------------------------------------------------ the generator

    public function testTheSameDiceMakeTheSameMap(): void
    {
        foreach ([self::hex(['width' => 8, 'height' => 6, 'smoothing' => 1]), ['kind' => 'grid', 'width' => 7, 'height' => 5, 'terrain' => self::hex()['terrain']],
            ['kind' => 'graph', 'count' => 14, 'terrain' => self::hex()['terrain'], 'density' => 0.5]] as $section) {
            $spec = MapSpec::normalize($section);
            $a = MapGenerator::make($spec, new SeededRandom(7));
            $this->assertSame($a, MapGenerator::make($spec, new SeededRandom(7)), $spec['kind'] . ': the same dice, the same map');
            $this->assertTrue($a !== MapGenerator::make($spec, new SeededRandom(8)), $spec['kind'] . ': other dice, another map');
            $this->assertSame([], MapGenerator::problems($spec, $a), 'what it makes is a map the game can hold');
        }
    }

    public function testTerrainFollowsTheWeights(): void
    {
        $spec = MapSpec::normalize(self::hex(['width' => 40, 'height' => 20, 'terrain' => ['rock' => ['weight' => 9], 'sand' => ['weight' => 1], 'ice' => ['weight' => 0]]]));
        $count = array_count_values(array_column(MapGenerator::make($spec, new SeededRandom(3))['places'], 'terrain'));
        $this->assertSame(['rock', 'sand'], array_keys($count), 'a terrain with weight 0 is never drawn');
        $this->assertTrue($count['rock'] > 6 * $count['sand'], 'rock is about nine times as common as sand: ' . json_encode($count));
        // the dice: the lowest roll draws the first terrain, the highest the last one with a weight
        $lowest = MapGenerator::make($spec, new FixedRandom([], 0.0))['places'];
        $this->assertSame(['rock'], array_values(array_unique(array_column($lowest, 'terrain'))));
        $highest = MapGenerator::make($spec, new FixedRandom([], 1000.0))['places'];
        $this->assertSame(['sand'], array_values(array_unique(array_column($highest, 'terrain'))));
    }

    public function testSmoothingGathersTerrainIntoPatches(): void
    {
        $base = ['kind' => 'grid', 'width' => 30, 'height' => 30, 'neighbours' => 8, 'terrain' => ['a' => ['weight' => 1], 'b' => ['weight' => 1]]];
        $edges = static function (array $spec): int {
            $places = MapGenerator::make(MapSpec::normalize($spec), new SeededRandom(11))['places'];
            $by = array_column($places, 'terrain', 'key');
            $n = 0;
            foreach ($places as $p) {
                foreach (['1_0', '0_1'] as $step) {
                    [$dx, $dy] = array_map('intval', explode('_', $step));
                    $other = ($p['x'] + $dx) . '_' . ($p['y'] + $dy);
                    $n += isset($by[$other]) && $by[$other] !== $p['terrain'] ? 1 : 0;
                }
            }
            return $n;
        };
        $rough = $edges($base);
        $once = $edges($base + ['smoothing' => 1]);
        $thrice = $edges(['smoothing' => 3] + $base);
        $this->assertTrue($once < $rough * 0.8, "one pass leaves fewer borders: $rough then $once");
        $this->assertTrue($thrice < $once, "and three fewer still: $thrice");
    }

    public function testAFixedLayoutIsUsedAsWritten(): void
    {
        $spec = MapSpec::normalize(['kind' => 'grid', 'layout' => ['meadow hills lake', 'lake meadow hills'], 'terrain' => self::hex()['terrain']]);
        $dice = new FixedRandom();
        $made = MapGenerator::make($spec, $dice);
        $this->assertSame([['0_0', 0, 0, 'meadow'], ['1_0', 1, 0, 'hills'], ['2_0', 2, 0, 'lake'], ['0_1', 0, 1, 'lake'], ['1_1', 1, 1, 'meadow'], ['2_1', 2, 1, 'hills']],
            array_map(static fn(array $p): array => [$p['key'], $p['x'], $p['y'], $p['terrain']], $made['places']));
        $this->assertSame([], $made['links']);
        // a fixed graph: places with their terrain, links with weights; a place with no position goes on a circle
        $graph = MapSpec::normalize(['kind' => 'graph', 'terrain' => self::hex()['terrain'], 'places' => [
            'harbour' => ['terrain' => 'lake', 'x' => 10, 'y' => 20], 'market' => ['terrain' => 'meadow'], 'fort' => ['terrain' => 'hills']],
            'links' => [['harbour', 'market', 2], ['market', 'fort']]]);
        $made = MapGenerator::make($graph, $dice);
        $this->assertSame(['harbour', 'market', 'fort'], array_column($made['places'], 'key'));
        $this->assertSame([10, 20], [$made['places'][0]['x'], $made['places'][0]['y']]);
        $this->assertTrue($made['places'][1]['x'] !== $made['places'][2]['x'] || $made['places'][1]['y'] !== $made['places'][2]['y'], 'the others are spaced apart');
        $this->assertSame([['harbour', 'market', 2], ['market', 'fort', 1]], $made['links']);
        $this->assertSame([], MapGenerator::problems($graph, $made));
    }

    public function testAGeneratedGraphIsLinkedAndWithinTheLimits(): void
    {
        $spec = MapSpec::normalize(['kind' => 'graph', 'count' => 20, 'density' => 0.0, 'terrain' => self::hex()['terrain']]);
        $made = MapGenerator::make($spec, new SeededRandom(5));
        $this->assertSame(20, count($made['places']));
        $this->assertSame('p1', $made['places'][0]['key']);
        $places = array_map(static fn(array $p): array => ['key' => $p['key'], 'x' => $p['x'], 'y' => $p['y']], $made['places']);
        $links = array_map(static fn(array $l): array => ['a' => $l[0], 'b' => $l[1], 'weight' => $l[2]], $made['links']);
        $near = MapTopology::adjacency('graph', 0, $places, $links);
        $this->assertSame(20, count(MapTopology::distances($near, ['p1'])), 'every place can be reached from the first');
        $more = MapGenerator::make(MapSpec::normalize(['kind' => 'graph', 'count' => 20, 'density' => 1.0, 'terrain' => self::hex()['terrain']]), new SeededRandom(5));
        $this->assertTrue(count($more['links']) > count($made['links']), 'density adds diagonal links');
        foreach ($made['links'] as [$a, $b, $w]) {
            $this->assertTrue($w >= 1 && $a !== $b);
        }
    }

    public function testAGraphStopsAtFiveHundredPlacesUnlessTheFamilyAsksForMore(): void
    {
        $graph = ['kind' => 'graph', 'terrain' => self::hex()['terrain']];
        $this->assertProblem('2 to 500', $graph + ['count' => 501]);
        $this->assertSame([], self::problems($graph + ['count' => 500]));
        $this->assertSame([], array_map(static fn(array $p): string => $p[0], MapSpec::problems($graph + ['count' => 2000], null, null, MapSpec::MAX_PLACES_LARGE)));
        $this->assertTrue(MapSpec::problems($graph + ['count' => 5001], null, null, MapSpec::MAX_PLACES_LARGE) !== [], 'and the larger cap is still a cap');
        $this->assertTrue(MapSpec::problems($graph + ['count' => 6000], null, null, 1_000_000) !== [], 'a family cannot ask for more than the larger cap');
        $this->assertSame(500, MapSpec::normalize($graph + ['count' => 20])['max_places'], 'the normalized section carries its cap');
        $big = MapSpec::normalize($graph + ['count' => 2000], MapSpec::MAX_PLACES_LARGE);
        $this->assertSame(2000, $big['count']);
        $this->assertSame(MapSpec::MAX_PLACES_LARGE, $big['max_places']);
        $made = MapGenerator::make($big, new SeededRandom(3));
        $this->assertSame(2000, count($made['places']), 'the generator builds what the larger cap allows');
    }

    public function testAManyPlacedGraphIsDrawnWiderWithThinLinksInOnePath(): void
    {
        $places = [];
        $links = [];
        for ($i = 1; $i <= 400; $i++) {
            $places[] = ['key' => "s$i", 'seq' => $i, 'x' => ($i * 37) % 1000, 'y' => ($i * 91) % 1000, 'terrain' => 'meadow', 'terrain_name' => 'Meadow',
                'name' => "Sector $i", 'visible' => true, 'occupants' => []];
            if ($i > 1) {
                $links[] = ['a' => 's' . ($i - 1), 'b' => "s$i", 'weight' => 1];
            }
        }
        $view = ['round_id' => 1, 'kind' => 'graph', 'width' => 0, 'height' => 0, 'neighbours' => 0,
            'terrain' => ['meadow' => ['name' => 'Meadow', 'color' => '#7aa65a']], 'places' => $places, 'links' => $links, 'you' => null,
            'fog' => ['mode' => 'none', 'radius' => null], 'counts' => ['places' => 400, 'occupants' => 0]];
        $d = MapDrawing::draw($view);
        $this->assertTrue($d['dense']);
        $this->assertSame([], $d['lines'], 'no line for each link');
        $this->assertSame(399, substr_count((string)$d['path'], 'M'), 'one move for each link, in a single path');
        $this->assertTrue($d['width'] > 576, 'drawn wider than a small map');
        $this->assertSame(400, count($d['cells']));
        $this->assertTrue($d['cells'][0]['box'] < 14 * 1.4, 'with smaller circles');
        $small = MapDrawing::draw(self::view('graph'));
        $this->assertFalse($small['dense']);
        $this->assertNull($small['path']);
    }
    public function testAnOwnLayoutIsChecked(): void
    {
        $spec = MapSpec::normalize(self::hex());
        $good = ['places' => [['key' => '0_0', 'x' => 0, 'y' => 0, 'terrain' => 'meadow'], ['key' => '1_0', 'x' => 1, 'y' => 0, 'terrain' => 'hills']], 'links' => []];
        $this->assertSame([], MapGenerator::problems($spec, $good));
        $this->assertTrue(MapGenerator::problems($spec, ['places' => [], 'links' => []]) !== [], 'a map needs a place');
        $bad = $good;
        $bad['places'][1]['terrain'] = 'moon';
        $this->assertTrue(MapGenerator::problems($spec, $bad) !== [], 'a terrain the section lacks');
        $bad = $good;
        $bad['places'][1]['key'] = 'x';
        $this->assertContains('column and row', implode(';', MapGenerator::problems($spec, $bad)), 'a hex cell\'s key is its position');
        $bad = $good;
        $bad['places'][1]['key'] = '0_0';
        $this->assertTrue(MapGenerator::problems($spec, $bad) !== [], 'two places with one key');
        $graph = MapSpec::normalize(['kind' => 'graph', 'count' => 3]);
        $this->assertTrue(MapGenerator::problems($graph, ['places' => [['key' => 'a', 'x' => 0, 'y' => 0, 'terrain' => 'open']], 'links' => [['a', 'zed', 1]]]) !== [], 'a link to nowhere');
        $many = ['places' => array_map(static fn(int $i): array => ['key' => "p$i", 'x' => $i, 'y' => 0, 'terrain' => 'open'], range(1, 501)), 'links' => []];
        $this->assertContains('from 1 to 500', implode(';', MapGenerator::problems($graph, $many)), 'over 500 places');
    }

    // ------------------------------------------------------------------ the drawing

    /** @return array<string,mixed> a view with two terrains and an empire on the first place */
    private static function view(string $kind): array
    {
        $spec = MapSpec::normalize($kind === 'graph' ? ['kind' => 'graph', 'count' => 5, 'terrain' => self::hex()['terrain']]
            : self::hex(['kind' => $kind, 'neighbours' => $kind === 'grid' ? 4 : 6, 'width' => 4, 'height' => 3]));
        $made = MapGenerator::make($spec, new SeededRandom(1));
        $places = [];
        foreach ($made['places'] as $i => $p) {
            $places[] = $p + ['seq' => $i + 1, 'name' => 'Place ' . ($i + 1), 'terrain_name' => ucfirst($p['terrain']),
                'occupants' => $i === 0 ? [['kind' => 'empire', 'ref' => 1, 'name' => 'Ashford', 'mine' => true, 'owner' => null]] : []];
        }
        return ['kind' => $kind, 'width' => $spec['width'], 'height' => $spec['height'], 'neighbours' => $spec['neighbours'],
            'terrain' => ['meadow' => ['name' => 'Meadow', 'color' => '#7aa65a'], 'hills' => ['name' => 'Hills', 'color' => '#a8925a'],
                'lake' => ['name' => 'Lake', 'color' => '#4a78b0']], 'places' => $places,
            'links' => array_map(static fn(array $l): array => ['a' => $l[0], 'b' => $l[1], 'weight' => $l[2]], $made['links']),
            'you' => $places[0]['key'], 'counts' => ['places' => count($places), 'occupants' => 1]];
    }

    public function testEveryPlaceIsDrawnWithItsOwnPosition(): void
    {
        foreach (['grid' => 'rect', 'hex' => 'polygon', 'graph' => 'circle'] as $kind => $shape) {
            $view = self::view($kind);
            $d = MapDrawing::draw($view, $view['places'][1]['key']);
            $this->assertSame(count($view['places']), count($d['cells']), "$kind: a cell for each place");
            $this->assertTrue($d['width'] > 0 && $d['height'] > 0);
            $seen = [];
            foreach ($d['cells'] as $c) {
                $this->assertSame($shape, $c['shape']);
                $seen[round($c['cx'], 1) . ',' . round($c['cy'], 1)] = true;
                $this->assertTrue($c['cx'] > 0 && $c['cx'] < $d['width'] && $c['cy'] > 0 && $c['cy'] < $d['height'], "$kind: inside the picture");
                $this->assertContains('(', $c['title']);
            }
            $this->assertSame(count($view['places']), count($seen), "$kind: no two places on one spot");
            $this->assertTrue($d['cells'][0]['here'] && !$d['cells'][1]['here'], 'your place is marked');
            $this->assertTrue($d['cells'][1]['selected'] && !$d['cells'][0]['selected'], 'the opened place is marked');
            $this->assertSame([['empire', true]], array_map(static fn(array $m): array => [$m['kind'], $m['mine']], $d['cells'][0]['marks']));
            $this->assertContains('Ashford', $d['cells'][0]['title'], 'the title names who is there');
            $this->assertSame($kind === 'graph' ? count($view['links']) : 0, count($d['lines']));
        }
        $hex = MapDrawing::draw(self::view('hex'));
        $this->assertSame(6, count(explode(' ', $hex['cells'][0]['attrs']['points'])), 'a hexagon has six corners');
        $this->assertSame('Place 1', MapDrawing::draw(self::view('graph'))['cells'][0]['label'], 'a small graph names its places');
    }

    public function testAMapHasNoMarkersBeyondTheFirstFourOnAPlace(): void
    {
        $view = self::view('grid');
        $view['places'][0]['occupants'] = array_map(static fn(int $i): array => ['kind' => 'item', 'ref' => $i, 'name' => '', 'mine' => false, 'owner' => null], range(1, 7));
        $cell = MapDrawing::draw($view)['cells'][0];
        $this->assertCount(4, $cell['marks']);
        $this->assertContains('item', $cell['title'], 'a thing with no name is called by its kind');
    }

    public function testARulesetWithNoMapHasNone(): void
    {
        $r = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        $this->assertNull($r->map());
        $this->assertNull($r->mapLayout(['kind' => 'grid'], new FixedRandom()));
        $this->assertNull($r->mapPlace('empire', 1, [], []));
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['map'] = self::hex();
        $with = new ConfigRuleset($c);
        $this->assertSame('hex', $with->map()['kind']);
        $this->assertSame(['meadow', 'hills', 'lake'], array_keys($with->map()['terrain']));
    }
}
