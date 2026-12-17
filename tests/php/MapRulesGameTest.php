<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\MapReader;
use RealmForge\Core\ModuleContext;
use RealmForge\Core\Modules;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Engine\Targets;
use RealmForge\Rulesets\ConfigRuleset;

require_once __DIR__ . '/CombatTest.php';

/** A ruleset class that answers the map's three rule hooks as a test tells it to (the escape hatch of docs/RULESETS.md#map-rules). */
final class RulesHookRuleset extends ConfigRuleset
{
    public static ?\Closure $reach = null;
    public static ?\Closure $travel = null;
    public static ?\Closure $sight = null;
    /** @var list<array<string,mixed>> what mayReach() was asked */
    public static array $asked = [];

    public static function reset(): void
    {
        self::$reach = self::$travel = self::$sight = null;
        self::$asked = [];
    }

    public function mayReach(string $action, ?string $type, array $from, array $to, ?int $distance): ?bool
    {
        self::$asked[] = ['action' => $action, 'type' => $type, 'from' => $from['place'], 'to' => $to['place'], 'distance' => $distance];
        return self::$reach === null ? null : (self::$reach)($action, $type, $from, $to, $distance);
    }

    public function travelMinutes(string $action, ?string $type, array $from, array $to, ?int $distance, int $minutes): ?int
    {
        return self::$travel === null ? null : (self::$travel)($action, $type, $from, $to, $distance, $minutes);
    }

    public function sight(array $viewer, array $distances): ?array
    {
        return self::$sight === null ? null : (self::$sight)($viewer, $distances);
    }
}

/**
 * The map's rules in a running game (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 4, #70), against a real database, on copies of the
 * `test` ruleset with a map that is a line of seven places (so a distance is the difference of the columns): reach for attacks and
 * ops (the general limit, adjacency, a range for one type, the ruleset class's own say, and no rule for a thing with no place),
 * travel time added to an attack's or an op's own, distance on the target list with its filter and sort, and each fog mode on the
 * view, the target list and a module's reader, with what an `explored` fog keeps and when it is cleared.
 */
final class MapRulesGameTest extends DbTestCase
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
        RulesHookRuleset::reset();
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with a line of seven places, the given rules, and empires placed at 0_0, 2_0 and 5_0 in the order they are founded.
     * @param array<string,mixed> $rules @param array<string,mixed> $map @return array<string,mixed>
     */
    private static function config(array $rules = [], array $map = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['map'] = array_replace(['kind' => 'grid', 'width' => 7, 'height' => 1, 'terrain' => ['plain' => ['color' => '#88aa66']],
            'start' => ['mode' => 'fixed', 'places' => ['0_0', '2_0', '5_0']], 'rules' => $rules], $map);
        $c['defeat'] = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 3, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]];
        return $c;
    }

    private function play(array|ConfigRuleset $ruleset): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $ruleset = is_array($ruleset) ? new ConfigRuleset($ruleset) : $ruleset;
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    /** Ann at 0_0, bob at 2_0 and cat at 5_0, none of them in protection. @return array{0:Empire,1:Empire,2:Empire} */
    private function trio(): array
    {
        return [$this->newEmpire('ann'), $this->newEmpire('bob'), $this->newEmpire('cat')];
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function userOf(Empire $e): int
    {
        return (int)$this->db()->fetchValue('SELECT user_id FROM empires WHERE empire_id = :e', ['e' => $e->id]);
    }

    private function viewer(Empire $e): array
    {
        return ['kind' => 'empire', 'ref' => $e->id];
    }

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e;
    }

    private function map(): \RealmForge\Core\GameMap
    {
        return $this->game->map ?? throw new \LogicException('no map');
    }

    private function raid(Empire $from, Empire $to, int $soldiers = 10): ?array
    {
        return $this->game->combat->attack($from->id, $to->id, 'raid', ['soldier' => $soldiers]);
    }

    private function count(string $table): int
    {
        return (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table");
    }

    /** @return list<string> the keys of the places a viewer sees */
    private function seen(?Empire $e): array
    {
        return array_column($this->map()->view($this->round, $e === null ? null : $this->viewer($e))['places'], 'key');
    }

    // ------------------------------------------------------------------ reach

    public function testAnAttackWithinReachIsAllowedAndOneBeyondIsRefusedWithNothingSpent(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 3]]));
        [$ann, $bob, $cat] = $this->trio();
        $turns = $this->reload($ann)->turns;
        $e = $this->refusal('out_of_reach', fn() => $this->raid($ann, $cat));
        $this->assertSame(['distance' => '5 steps', 'reach' => 'up to 3 steps'], $e->params);
        $this->assertSame($turns, $this->reload($ann)->turns, 'no turn is spent');
        $this->assertSame(10, $this->reload($ann)->state->units['soldier'], 'and no unit leaves');
        $this->assertSame(0, $this->count('attacks'));
        $report = $this->raid($ann, $bob);
        $this->assertTrue($report !== null, 'two steps is within three');
        $this->assertSame(1, $this->count('attacks'));
        $this->assertSame(3, $this->distance($bob, $cat), 'from bob, cat is three steps away');
        $this->assertTrue($this->raid($bob, $cat, 5) !== null, 'and exactly the limit is allowed');
        $words = (new Lang('test'))->t('error.out_of_reach', $e->params);
        $this->assertContains('out of reach: it is 5 steps away, and your reach here is up to 3 steps', $words);
    }

    private function distance(Empire $from, Empire $to): ?int
    {
        return $this->map()->reachFrom($this->round, 'attack', null, 'empire', $from->id, 'empire')[$to->id]['distance'];
    }

    public function testAdjacentOnlyAllowsOnlyTheNextPlace(): void
    {
        $this->play(self::config(['attack' => ['adjacent_only' => true]], ['start' => ['mode' => 'fixed', 'places' => ['0_0', '1_0', '3_0']]]));
        [$ann, $bob, $cat] = $this->trio();
        $this->assertTrue($this->raid($ann, $bob) !== null, 'next door');
        $e = $this->refusal('out_of_reach', fn() => $this->raid($ann, $cat));
        $this->assertSame('the places next to you', $e->params['reach']);
        $this->refusal('out_of_reach', fn() => $this->raid($bob, $cat));
    }

    public function testARangeForOneTypeReplacesTheGeneralLimit(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 1, 'range' => ['raid' => 5]]]));
        [$ann, , $cat] = $this->trio();
        $this->assertTrue($this->raid($ann, $cat) !== null, 'a raid reaches five steps though the general limit is one');
        $this->play(self::config(['attack' => ['max_distance' => 9, 'range' => ['raid' => 'adjacent']]]));
        [$ann, $bob] = $this->trio();
        $e = $this->refusal('out_of_reach', fn() => $this->raid($ann, $bob));
        $this->assertSame('the places next to you', $e->params['reach'], 'and a type may be narrower than the rest');
        $this->play(self::config(['attack' => ['max_distance' => 1, 'range' => ['raid' => 'any']]]));
        [$ann, , $cat] = $this->trio();
        $this->assertTrue($this->raid($ann, $cat) !== null, '"any" lifts the limit for the type');
        $this->play(self::config(['attack' => ['max_distance' => 9, 'range' => ['raid' => 0]]]));
        [$ann, $bob] = $this->trio();
        $e = $this->refusal('out_of_reach', fn() => $this->raid($ann, $bob));
        $this->assertSame('your own place only', $e->params['reach']);
    }

    public function testTheListsAskWhetherAnyTypeWouldReach(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 1, 'range' => ['raid' => 5]]]));
        [$ann, , $cat] = $this->trio();
        $this->game->combat->check($ann, $cat);   // no type: the most generous one
        $this->game->combat->check($ann, $cat, 'raid');
        $this->refusal('out_of_reach', fn() => $this->game->combat->check($ann, $cat, 'volley'));
        $this->assertSame([true], array_values(array_unique(array_column($this->game->targets->list($ann, ['hide' => [], 'sort' => 'rank']), 'reach'))), 'and so does the target list');
    }

    public function testOpsFollowTheAttackLimitsUnlessTheyHaveTheirOwn(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 3], 'op' => ['range' => ['pilfer' => 'any']]]));
        [$ann, $bob, $cat] = $this->trio();
        $this->game->military->train($ann->id, 'spy', 5);
        $this->assertTrue($this->game->ops->cast($ann->id, 'scout', $bob->id)['success'], 'two steps, within the attack limit of three');
        $turns = $this->reload($ann)->turns;
        $this->refusal('out_of_reach', fn() => $this->game->ops->cast($ann->id, 'scout', $cat->id));
        $this->assertSame($turns, $this->reload($ann)->turns, 'nothing spent');
        $this->refusal('out_of_reach', fn() => $this->game->ops->chance($ann->id, 'scout', $cat->id));
        $this->assertSame(['pilfer', 'Catria'], array_slice(array_values($this->game->ops->chance($ann->id, 'pilfer', $cat->id)), 0, 2), 'a range for the op itself lifts the limit');
        $this->game->ops->cast($ann->id, 'pilfer', $cat->id);

        $this->play(self::config(['attack' => ['max_distance' => 1], 'op' => ['max_distance' => 6]]));
        [$ann, , $cat] = $this->trio();
        $this->game->military->train($ann->id, 'spy', 5);
        $this->assertTrue($this->game->ops->cast($ann->id, 'scout', $cat->id)['success'], 'ops have a limit of their own');
        $this->refusal('out_of_reach', fn() => $this->raid($ann, $cat));
    }

    public function testAThingWithNoPlaceIsNotLimited(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 1], 'travel' => ['minutes_per_step' => 10]]));
        [$ann, , $cat] = $this->trio();
        $this->refusal('out_of_reach', fn() => $this->raid($ann, $cat));
        $this->map()->vacate($this->round, 'empire', $cat->id);
        $this->assertTrue($this->raid($ann, $cat) !== null, 'a target that stands nowhere may be attacked, and with no time to travel');
        $this->map()->vacate($this->round, 'empire', $ann->id);
        $this->assertTrue($this->raid($ann, $this->reload($cat), 1) !== null, 'nor may an attacker that stands nowhere be');
        $this->assertSame([null, null], array_column($this->game->targets->list($ann, ['hide' => [], 'sort' => 'rank']), 'distance'));
    }

    public function testARulesetWithAMapButNoRulesIsUnchanged(): void
    {
        $this->play(self::config());
        [$ann, , $cat] = $this->trio();
        $this->assertTrue($this->raid($ann, $cat) !== null, 'any distance');
        $view = $this->map()->view($this->round);
        $this->assertSame(['mode' => 'none', 'radius' => null], $view['fog']);
        $this->assertSame(7, count($view['places']));
        $this->assertSame([true], array_values(array_unique(array_column($view['places'], 'visible'))));
        $this->assertSame(7, count($this->map()->view($this->round, $this->viewer($ann))['places']), 'and a viewer sees everything');
        $this->assertSame(7, count($this->map()->view($this->round, null)['places']), 'as does anyone');
        $targets = $this->game->targets->list($ann, ['hide' => ['reach'], 'sort' => 'distance']);
        $this->assertSame([2, 5], array_column($targets, 'distance'), 'the distance is there, nothing is out of reach');
        $this->assertSame([true, true], array_column($targets, 'reach'));
        $this->assertSame(0, $this->count('map_seen'), 'and nothing is kept');
    }

    public function testTheRulesetClassMayDecideReach(): void
    {
        $this->play(new RulesHookRuleset(self::config(['attack' => ['max_distance' => 3]])));
        [$ann, $bob, $cat] = $this->trio();
        $this->assertTrue($this->raid($ann, $bob) !== null, 'the class has no opinion: the data rules');
        $this->assertSame(['action' => 'attack', 'type' => 'raid', 'from' => '0_0', 'to' => '2_0', 'distance' => 2], RulesHookRuleset::$asked[0]);
        $this->refusal('out_of_reach', fn() => $this->raid($ann, $cat));
        RulesHookRuleset::$reach = static fn(string $action, ?string $type, array $from, array $to, ?int $distance): ?bool => $to['place'] === '5_0' ? true : null;
        $this->assertTrue($this->raid($ann, $cat) !== null, 'the class lets one past the data');
        RulesHookRuleset::$reach = static fn(string $action, ?string $type, array $from, array $to, ?int $distance): ?bool => $action === 'attack' && $type === 'raid' ? false : null;
        $e = $this->refusal('out_of_reach', fn() => $this->raid($ann, $bob));
        $this->assertSame('what this game allows', $e->params['reach'], 'and refuses one within it');
        $this->refusal('out_of_reach', fn() => $this->raid($bob, $cat, 5));
    }

    // ------------------------------------------------------------------ travel

    public function testTravelTimeIsAddedToAnAttacksOwnAndTheUnitsAreAwayUntilItArrives(): void
    {
        $c = self::config(['travel' => ['minutes_per_step' => 10]]);
        $this->play($c);
        [$ann, $bob] = $this->trio();
        $this->assertNull($this->raid($ann, $bob), 'two steps of ten minutes: the attack is on its way, not fought at once');
        $this->assertSame(0, $this->reload($ann)->state->units['soldier'] ?? 0);
        $this->assertSame(self::T0 + 1200, $this->game->combat->outgoing($ann->id)[0]['arrives_at']);
        $this->assertSame(0, $this->game->combat->resolve());
        $this->clock->advance(1200);
        $this->assertSame(1, $this->game->combat->resolve(), 'it is fought when it arrives');
        $this->assertSame(10, $this->reload($ann)->state->units['soldier'], 'and the survivors come home');
        $this->assertSame(55, $this->reload($ann)->state->land['plains']);
    }

    public function testTravelTimeAddsToAnAttackTypesOwnTravelTime(): void
    {
        $c = self::config(['travel' => ['minutes_per_step' => 10]]);
        $c['attack_types']['raid']['travel_minutes'] = 30;
        $this->play($c);
        [$ann, , $cat] = $this->trio();
        $this->assertNull($this->raid($ann, $cat));
        $this->assertSame(self::T0 + (30 + 50) * 60, $this->game->combat->outgoing($ann->id)[0]['arrives_at'], '30 of its own and 5 steps of 10');
    }

    public function testNoTravelTimeMeansAnInstantAttackAsBefore(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 9]]));
        [$ann, , $cat] = $this->trio();
        $this->assertTrue($this->raid($ann, $cat) !== null, 'fought at once');
        $this->assertSame([], $this->game->combat->outgoing($ann->id));
    }

    public function testAnOpOnAnEnemyIsDelayedByTheDistance(): void
    {
        $this->play(self::config(['travel' => ['minutes_per_step' => 5]]));
        [$ann, , $cat] = $this->trio();
        $this->game->military->train($ann->id, 'spy', 5);
        $queued = $this->game->ops->cast($ann->id, 'scout', $cat->id);
        $this->assertSame(['op' => 'scout', 'queued' => true, 'due_at' => self::T0 + 25 * 60], $queued, 'five steps of five minutes');
        $this->assertSame(0, $this->game->ops->resolve());
        $this->clock->advance(25 * 60);
        $this->assertSame(1, $this->game->ops->resolve());
    }

    public function testTheRulesetClassMayDecideTheTravelTime(): void
    {
        $this->play(new RulesHookRuleset(self::config(['travel' => ['minutes_per_step' => 10]])));
        [$ann, $bob] = $this->trio();
        RulesHookRuleset::$travel = static fn(string $action, ?string $type, array $from, array $to, ?int $distance, int $minutes): ?int => $minutes + 7;
        $this->assertNull($this->raid($ann, $bob));
        $this->assertSame(self::T0 + 27 * 60, $this->game->combat->outgoing($ann->id)[0]['arrives_at'], 'the data said 20, the class 27');
        RulesHookRuleset::$travel = static fn(): ?int => 0;
        $this->clock->advance(27 * 60);
        $this->game->combat->resolve();
        $this->assertTrue($this->raid($ann, $bob) !== null, 'a class may make a trip instant');
    }

    // ------------------------------------------------------------------ the target list

    public function testTheTargetListHasDistanceAndReachAndMayBeFilteredAndSorted(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 3]], ['start' => ['mode' => 'fixed', 'places' => ['3_0', '0_0', '5_0']]]));
        [$ann, $bob, $cat] = $this->trio();   // ann at 3_0, bob at 0_0, cat at 5_0
        $all = $this->game->targets->list($ann, ['hide' => [], 'sort' => 'rank']);
        $by = array_column($all, null, 'empire_id');
        $this->assertSame([3, 2], [$by[$bob->id]['distance'], $by[$cat->id]['distance']]);
        $this->assertSame([true, true], [$by[$bob->id]['reach'], $by[$cat->id]['reach']]);
        $far = array_column($this->game->targets->list($cat, ['hide' => [], 'sort' => 'rank']), null, 'empire_id');
        $this->assertSame([5, 2], [$far[$bob->id]['distance'], $far[$ann->id]['distance']]);
        $this->assertSame([false, true], [$far[$bob->id]['reach'], $far[$ann->id]['reach']]);
        $this->assertSame([$ann->id], array_column($this->game->targets->list($cat, ['hide' => ['reach'], 'sort' => 'rank']), 'empire_id'), 'in reach only');
        $this->assertSame([$ann->id, $bob->id], array_column($this->game->targets->list($cat, ['hide' => [], 'sort' => 'distance']), 'empire_id'), 'the nearest first');
        $this->assertSame([$cat->id, $bob->id], array_column($this->game->targets->list($ann, ['hide' => [], 'sort' => 'distance']), 'empire_id'));
        $this->assertSame(['rank', 'score', 'land', 'distance'], Targets::SORTS);
        $this->assertSame('distance', Targets::filters('reach', 'distance')['sort']);
        $this->assertSame(['reach'], Targets::filters('reach,bogus', 'rank')['hide']);
    }

    public function testTheApiTargetsCarryDistanceAndReach(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 3]]));
        [$ann, , $cat] = $this->trio();
        $targets = $this->game->apiLists()['targets']($this->userOf($ann), ['sort' => 'distance', 'hide' => 'reach'])['targets'];
        $this->assertSame(1, count($targets), 'cat is out of reach');
        $this->assertSame(['distance' => 2, 'reach' => true], ['distance' => $targets[0]['distance'], 'reach' => $targets[0]['reach']]);
        $all = $this->game->apiLists()['targets']($this->userOf($ann), ['sort' => 'distance'])['targets'];
        $this->assertSame([2, 5], array_column($all, 'distance'));
        $this->assertSame([true, false], array_column($all, 'reach'));
        $this->assertSame($cat->id, $all[1]['empire_id']);
    }

    public function testASortByDistanceWithNoMapFallsBackToRank(): void
    {
        $this->play(require __DIR__ . '/../rulesets/test.php');
        $ann = $this->newEmpire('ann');
        $this->newEmpire('bob');
        $rows = $this->game->targets->list($ann, ['hide' => ['reach'], 'sort' => 'distance']);
        $this->assertSame([null], array_values(array_unique(array_column($rows, 'distance'))));
        $this->assertSame([true], array_values(array_unique(array_column($rows, 'reach'))));
        $this->assertSame(1, count($rows));
    }

    // ------------------------------------------------------------------ fog of war

    public function testRadiusFogShowsOnlyWhatIsNear(): void
    {
        $this->play(self::config(['fog' => ['mode' => 'radius', 'radius' => 2]]));
        [$ann, $bob, $cat] = $this->trio();
        $this->assertSame(['0_0', '1_0', '2_0'], $this->seen($ann));
        $view = $this->map()->view($this->round, $this->viewer($ann));
        $this->assertSame(['mode' => 'radius', 'radius' => 2], $view['fog']);
        $this->assertSame(['places' => 3, 'occupants' => 2], $view['counts'], 'ann and bob; cat is out of sight');
        $this->assertSame([true, true, true], array_column($view['places'], 'visible'));
        $this->assertSame('0_0', $view['you']);
        $this->assertSame(['Annria', 'Bobria'], array_merge(...array_map(static fn(array $p): array => array_column($p['occupants'], 'name'), $view['places'])));
        $this->assertSame(['0_0', '1_0', '2_0', '3_0', '4_0'], $this->seen($bob), 'each sees what is around it');
        $this->assertSame(['3_0', '4_0', '5_0', '6_0'], $this->seen($cat), 'at the edge, fewer places');
        $this->assertSame([], $this->seen(null), 'a viewer with no place sees nothing');
        $this->assertSame(7, count($this->map()->view($this->round, null, true)['places']), 'but the admin\'s view shows everything');
        $this->assertSame(7, count($this->map()->read($this->round, null, null, true)['map']['places']));
        $this->assertSame(0, $this->count('map_seen'), 'radius fog keeps nothing');
    }

    public function testAHiddenPlaceIsNotFoundAndNobodyLearnsWhereItIs(): void
    {
        $this->play(self::config(['fog' => ['mode' => 'radius', 'radius' => 1]]));
        [$ann] = $this->trio();
        $this->assertSame('1_0', $this->map()->read($this->round, $this->viewer($ann), '1_0')['place']['place']['key']);
        $this->assertSame(['1_0'], array_column($this->map()->read($this->round, $this->viewer($ann), '0_0')['place']['neighbours'], 'key'), 'the neighbours are those in sight');
        $e = $this->refusal('no_such_place', fn() => $this->map()->read($this->round, $this->viewer($ann), '4_0'));
        $this->assertSame(['place' => '4_0'], $e->params);
        $this->assertSame('4_0', $this->map()->read($this->round, null, '4_0', true)['place']['place']['key'], 'the admin may open it');
    }

    public function testFogHidesPlacesAndLinksOfAGraph(): void
    {
        $c = self::config(['fog' => ['mode' => 'radius', 'radius' => 3]], ['kind' => 'graph',
            'places' => ['a' => ['x' => 0, 'y' => 0], 'b' => ['x' => 1, 'y' => 0], 'c' => ['x' => 2, 'y' => 0], 'd' => ['x' => 3, 'y' => 0]],
            'links' => [['a', 'b', 2], ['b', 'c', 2], ['c', 'd', 1]], 'start' => ['mode' => 'fixed', 'places' => ['a', 'd']]]);
        unset($c['map']['width'], $c['map']['height']);
        $this->play($c);
        [$ann, $bob] = [$this->newEmpire('ann'), $this->newEmpire('bob')];
        $view = $this->map()->view($this->round, $this->viewer($ann));
        $this->assertSame(['a', 'b'], array_column($view['places'], 'key'), 'within 3 by the links\' weights: b is 2 away, c is 4');
        $this->assertSame([['a' => 'a', 'b' => 'b', 'weight' => 2]], $view['links'], 'and only the link between what is seen');
        $theirs = $this->map()->view($this->round, $this->viewer($bob));
        $this->assertSame(['b', 'c', 'd'], array_column($theirs['places'], 'key'), 'from d: c is 1 away, b is 3, a is 5');
        $this->assertSame([['a' => 'b', 'b' => 'c', 'weight' => 2], ['a' => 'c', 'b' => 'd', 'weight' => 1]], $theirs['links']);
        $this->assertSame(['c'], array_column($this->map()->read($this->round, $this->viewer($bob), 'd')['place']['neighbours'], 'key'));
    }

    public function testExploredFogKeepsWhatWasSeenAsTerrainOnly(): void
    {
        $this->play(self::config(['fog' => ['mode' => 'explored', 'radius' => 1]]));
        [$ann, $bob] = $this->trio();
        $first = $this->map()->view($this->round, $this->viewer($ann));
        $this->assertSame(['0_0', '1_0'], array_column($first['places'], 'key'));
        $this->assertSame(['mode' => 'explored', 'radius' => 1], $first['fog']);
        $this->assertSame(['0_0', '1_0'], $this->seenKeys($ann), 'the places ann has seen are kept');
        $this->assertSame(2, $this->count('map_seen'), 'and nobody else has seen anything yet');
        $this->map()->put($this->round, 'empire', $ann->id, '3_0');   // a ruleset class moves ann
        $now = $this->map()->view($this->round, $this->viewer($ann));
        $this->assertSame(['0_0', '1_0', '2_0', '3_0', '4_0'], array_column($now['places'], 'key'), 'what was seen stays on the map');
        $this->assertSame([false, false, true, true, true], array_column($now['places'], 'visible'));
        $remembered = $now['places'][0];
        $this->assertSame(['plain', 'Plain'], [$remembered['terrain'], $remembered['terrain_name']], 'with its terrain');
        $this->assertSame([], $remembered['occupants'], 'but not what stands there now');
        $this->assertSame($bob->id, $now['places'][2]['occupants'][0]['ref'], 'while what is in sight shows everything');
        $this->assertSame(['places' => 5, 'occupants' => 2], $now['counts'], 'ann and bob; the place ann left holds nobody now, as it is not shown');
        $this->assertSame(['0_0', '1_0', '2_0', '3_0', '4_0'], $this->seen($ann), 'and it stays');
        $this->assertSame(['1_0', '2_0', '3_0'], $this->seen($bob), 'bob has seen only his own surroundings');
        $this->assertSame([], $this->seen(null), 'a visitor has seen nothing');
        $this->assertSame(['1_0', '2_0', '3_0'], $this->seenKeys($bob), 'rows are per viewer');
        $this->assertSame(['0_0', '1_0', '2_0', '3_0', '4_0'], $this->seenKeys($ann));
    }

    /** @return list<string> the places the table says a viewer has seen */
    private function seenKeys(Empire $e): array
    {
        return array_column($this->db()->fetchAll("SELECT place_key FROM map_seen WHERE viewer_kind = 'empire' AND viewer_ref = :r ORDER BY place_key", ['r' => $e->id]), 'place_key');
    }

    public function testExploredPlacesAreForgottenWhenTheEmpireFallsOrIsPlacedAnewAndWhenTheRoundEnds(): void
    {
        $this->play(self::config(['fog' => ['mode' => 'explored', 'radius' => 1]]));
        [$ann, $bob] = $this->trio();
        $this->seen($ann);
        $this->seen($bob);
        $this->assertSame(['0_0', '1_0'], $this->seenKeys($ann));
        $this->game->defeat->fall($this->reload($ann), 'dead', 'no_land');
        $this->assertSame([], $this->seenKeys($ann), 'an empire that falls leaves the map and forgets');
        $this->assertSame(['1_0', '2_0', '3_0'], $this->seenKeys($bob));
        $this->game->defeat->restart($ann->id, ['race' => 'human']);
        $this->assertSame([], $this->seenKeys($ann), 'placed anew, it starts with nothing explored');
        $this->seen($ann);
        $this->assertTrue($this->count('map_seen') > 0);
        $this->game->rounds->end($this->round);
        $this->assertSame(0, $this->count('map_seen'), 'the round clears what was seen with the rest of its map');
    }

    public function testFogAppliesToTheTargetListAndTheRefusalDoesNotTellHowFar(): void
    {
        $this->play(self::config(['attack' => ['max_distance' => 3], 'fog' => ['mode' => 'radius', 'radius' => 2]]));
        [$ann, $bob, $cat] = $this->trio();
        $rows = array_column($this->game->targets->list($ann, ['hide' => [], 'sort' => 'rank']), null, 'empire_id');
        $this->assertSame([2, true], [$rows[$bob->id]['distance'], $rows[$bob->id]['reach']]);
        $this->assertSame([null, null], [$rows[$cat->id]['distance'], $rows[$cat->id]['reach']], 'cat is out of sight: no distance, and not known to be in reach');
        $this->assertSame([$bob->id], array_column($this->game->targets->list($ann, ['hide' => ['reach'], 'sort' => 'distance']), 'empire_id'));
        $this->assertSame([$bob->id, $cat->id], array_column($this->game->targets->list($ann, ['hide' => [], 'sort' => 'distance']), 'empire_id'), 'those with no distance last');
        $api = $this->game->apiLists()['targets']($this->userOf($ann), ['sort' => 'distance'])['targets'];
        $this->assertSame([null, null], [$api[1]['distance'], $api[1]['reach']]);
        $e = $this->refusal('out_of_reach', fn() => $this->raid($ann, $cat));
        $this->assertSame('somewhere out of sight', $e->params['distance'], 'a refusal does not tell how far what is out of sight is');
        $this->play(self::config(['attack' => ['max_distance' => 1], 'fog' => ['mode' => 'radius', 'radius' => 2]]));
        [$ann, $bob] = $this->trio();
        $this->assertSame('2 steps', $this->refusal('out_of_reach', fn() => $this->raid($ann, $bob))->params['distance'], 'but what is in sight is told');
    }

    public function testTheModuleReaderSeesWhatThePlayerSeesAndNothingWithoutOne(): void
    {
        $this->play(self::config(['fog' => ['mode' => 'radius', 'radius' => 1]]));
        [$ann, , $cat] = $this->trio();
        $modules = new Modules($this->db(), $this->clock, ['modules' => ['dir' => sys_get_temp_dir() . '/rf-map-no-modules', 'verify' => false]], 'empire', 'test');
        $reader = (new ModuleContext('seer', ['api' => 2], $this->db(), $this->clock, $this->game, $modules))->map();
        $this->assertTrue($reader instanceof MapReader);
        $this->assertSame([], $reader->places(), 'with fog, a reader of nobody sees nothing');
        $this->assertNull($reader->whereIs('empire', $ann->id));
        $this->assertSame([], $reader->occupants());
        $mine = $reader->as($this->userOf($ann));
        $this->assertSame(['0_0', '1_0'], array_column($mine->places(), 'key'));
        $this->assertSame('0_0', $mine->whereIs('empire', $ann->id)['key']);
        $this->assertNull($mine->whereIs('empire', $cat->id), 'cat is out of sight');
        $this->assertSame([['kind' => 'empire', 'ref' => $ann->id, 'place' => '0_0', 'name' => 'Annria']], $mine->occupants());
        $this->assertNull($mine->place('5_0'));
        $this->assertSame('0_0', $mine->place('0_0')['place']['key']);
        $this->assertSame([], $reader->as(999999)->places(), 'a player with no empire sees nothing');
        $this->play(self::config());
        [$ann] = $this->trio();
        $open = (new ModuleContext('seer', ['api' => 2], $this->db(), $this->clock, $this->game, $modules))->map();
        $this->assertSame(7, count($open->places()), 'with no fog it sees all, as before');
    }

    public function testTheRulesetClassMayDecideSight(): void
    {
        $this->play(new RulesHookRuleset(self::config(['fog' => ['mode' => 'radius', 'radius' => 1]])));
        [$ann] = $this->trio();
        $this->assertSame(['0_0', '1_0'], $this->seen($ann), 'the class has no opinion: the data rules');
        RulesHookRuleset::$sight = static function (array $viewer, array $distances): ?array {
            return $viewer['place'] === '0_0' && $viewer['kind'] === 'empire' && $distances['6_0'] === 6 ? ['5_0', '6_0'] : null;
        };
        $this->assertSame(['0_0', '5_0', '6_0'], $this->seen($ann), 'its places, and the viewer\'s own');
        $this->assertSame('radius', $this->map()->view($this->round, $this->viewer($ann))['fog']['mode']);
        RulesHookRuleset::$sight = null;

        $this->play(new RulesHookRuleset(self::config()));
        [$ann] = $this->trio();
        $this->assertSame(7, count($this->seen($ann)), 'no fog in the data and none from the class');
        RulesHookRuleset::$sight = static fn(array $viewer, array $distances): ?array => ['2_0'];
        $this->assertSame(['0_0', '2_0'], $this->seen($ann), 'a class may give a game fog the data does not have');
        $view = $this->map()->view($this->round, $this->viewer($ann));
        $this->assertSame('custom', $view['fog']['mode']);
    }
}
