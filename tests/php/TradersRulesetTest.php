<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\MapSpec;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Traders\Game;
use RealmForge\Traders\Rulesets\ConfigTradersRuleset;
use RealmForge\Traders\Rulesets\TradersRulesetSchema;
use RealmForge\Traders\TradersFamily;
use RealmForge\Traders\Zone;

/**
 * A Traders ruleset's config (docs/TRADERS_PLAN.md, docs/RULESETS.md): the test ruleset and the Emberwake demo are good, the schema
 * names what is wrong with a bad file (the universe, the zones, and the turns, ship and travel sections of phase 2 part 2), the defaults
 * fill in, and the family is found through config/families.php like the others.
 */
final class TradersRulesetTest extends TestCase
{
    /** @return array<string,mixed> the test ruleset with some settings replaced */
    private static function config(array $changes = []): array
    {
        return array_replace(require __DIR__ . '/../rulesets/traders.php', $changes);
    }

    /** The test ruleset with one section of it changed a little. */
    private static function with(string $section, array $changes): array
    {
        return self::config([$section => array_replace_recursive(self::config()[$section] ?? [], $changes)]);
    }

    /** @return list<string> */
    private static function problems(array $config): array
    {
        return (new TradersRulesetSchema())->validate($config);
    }

    private function assertProblem(string $needle, array $config): void
    {
        $this->assertContains($needle, implode("\n", self::problems($config)), "the schema names $needle");
    }

    // ------------------------------------------------------------------ the family

    public function testTheFamilyIsRegisteredAndReachedThroughTheTestRuleset(): void
    {
        $this->assertTrue(GameFamilies::get('traders') instanceof TradersFamily);
        $this->assertSame('traders', Rulesets::family('traderstest'));
        $this->assertTrue(GameFamilies::forRuleset(Rulesets::load('traderstest')) instanceof TradersFamily);
        $this->assertFalse(Rulesets::exists('traderstest'), 'the test ruleset is no package, so the installer and the Ruleset page never list it');
        $this->assertSame('traderstest', Rulesets::TEST_RULESETS['traders']);
    }

    public function testAnIdentityOnlyConfigIsNotPlayableYet(): void
    {
        $this->assertNull(TradersFamily::playable(['key' => 'later', 'name' => 'Later', 'tagline' => 'Not yet.', 'family' => 'traders']));
        $this->assertTrue(TradersFamily::playable(self::config()) instanceof ConfigTradersRuleset);
    }

    public function testABadGameConfigIsThrownAndNotHiddenAsNotReady(): void
    {
        $e = $this->assertThrows(InvalidRulesetException::class, fn() => TradersFamily::playable(self::with('universe', ['layout' => 'ring'])));
        $this->assertContains('universe.layout', $e->getMessage());
    }

    public function testThePlayableRulesetsGetAGameAndAnIdentityGetsNone(): void
    {
        $db = new Database(['database' => []]);
        $family = new TradersFamily();
        $game = $family->start($db, Rulesets::load('traderstest'), []);
        $this->assertTrue($game instanceof Game, 'a ruleset with a whole config runs as a game');
        $this->assertSame('/galaxy', $game->homePath());
        $this->assertNull($family->start($db, ['key' => 'later', 'name' => 'Later', 'tagline' => 'Not yet.', 'family' => 'traders'], []));
        $this->assertNull($family->viewDir('traderstest'), 'the test ruleset is no package and has no templates');
    }

    // ------------------------------------------------------------------ a good file

    public function testEmberwakeIsTheFamilysDemoAndIsGood(): void
    {
        $this->assertSame('emberwake', Rulesets::FAMILY_DEMOS['traders']);
        $this->assertTrue(Rulesets::isDemo('emberwake'));
        $this->assertSame(['emberwake'], array_keys(Rulesets::switchable()['traders']), 'the demo is what the Game family card offers, not the test game');
        $config = Rulesets::load('emberwake');
        $this->assertSame('traders', $config['family']);
        $this->assertSame([], self::problems($config), 'the demo passes the schema like any Traders ruleset');
        $rules = TradersFamily::ruleset($config);
        $this->assertSame(120, $rules->universe()['sectors']);
        $this->assertSame('Ember {n}', $rules->universe()['name']);
    }

    public function testTheTestRulesetIsGood(): void
    {
        $this->assertSame([], self::problems(self::config()));
        $rules = new ConfigTradersRuleset(self::config());
        $this->assertSame(['sectors' => 60, 'radius' => 500, 'layout' => 'web', 'extra_links' => ['min' => 2, 'max' => 4], 'max_links' => 8,
            'name' => 'Sector {n}'], $rules->universe());
        $this->assertSame(['percent' => 10, 'min' => 3], $rules->zones()['free_port']);
    }

    public function testTheDefaultsFillInWhenASectionIsLeftOut(): void
    {
        $minimal = ['key' => 'tiny', 'name' => 'Tiny', 'tagline' => 'Small.', 'family' => 'traders', 'universe' => []];
        $this->assertSame([], self::problems($minimal));
        $rules = new ConfigTradersRuleset($minimal);
        $this->assertSame(['sectors' => 1000, 'radius' => 1000, 'layout' => 'web', 'extra_links' => ['min' => 2, 'max' => 5], 'max_links' => 10,
            'name' => 'Sector {n}'], $rules->universe());
        $this->assertSame(8, $rules->zones()['free_port']['percent']);
        $this->assertSame(3, $rules->zones()['conflict']['min']);
        $this->assertSame(Zone::Concord->color(), $rules->zones()['colors']['concord']);
        $this->assertSame(['per_tick' => 2, 'tick_minutes' => 2, 'cap' => 2500, 'active_days' => 30, 'warn_percent' => 90], $rules->turns());
        $this->assertSame(['start_turns' => 150, 'turn_multiplier' => 1], $rules->ship());
        $this->assertSame(['max_jumps' => 20, 'free_flight' => ['enabled' => false, 'speed' => 12, 'cost_multiplier' => 1],
            'long_range_scan' => ['enabled' => false, 'cost' => 1, 'reach' => 2, 'limit' => 150], 'fog' => 'none'], $rules->travel());
    }

    public function testThePartTwoSectionsOfTheTestRulesetAreRead(): void
    {
        $rules = new ConfigTradersRuleset(self::config());
        $this->assertSame(200, $rules->turns()['cap']);
        $this->assertSame(100, $rules->ship()['start_turns']);
        $this->assertTrue($rules->travel()['free_flight']['enabled']);
        $this->assertSame(10, $rules->travel()['free_flight']['speed']);
        $this->assertTrue($rules->travel()['long_range_scan']['enabled']);
    }

    public function testAFogOfExploredPutsTheRuleOnTheMap(): void
    {
        $this->assertSame(['mode' => 'none', 'radius' => null], (new ConfigTradersRuleset(self::config()))->map()['rules']['fog']);
        $fog = (new ConfigTradersRuleset(self::with('travel', ['fog' => 'explored'])))->map()['rules']['fog'];
        $this->assertSame(['mode' => 'explored', 'radius' => 0], $fog);
    }

    public function testTheMapIsAGraphOfTheUniversesSize(): void
    {
        $map = (new ConfigTradersRuleset(self::config()))->map();
        $this->assertSame('graph', $map['kind']);
        $this->assertSame(60, $map['count']);
        $this->assertSame(MapSpec::MAX_PLACES_LARGE, $map['max_places']);
        $this->assertSame(['open', 'concord', 'free_port', 'conflict'], array_keys($map['terrain']));
    }

    // ------------------------------------------------------------------ a bad file

    public function testTheUniverseSectionIsChecked(): void
    {
        $this->assertProblem('universe.sectors', self::with('universe', ['sectors' => 5]));
        $this->assertProblem('universe.sectors', self::with('universe', ['sectors' => 5001]));
        $this->assertSame([], self::problems(self::with('universe', ['sectors' => 5000, 'max_links' => 10])), 'the most the large cap allows');
        $this->assertProblem('universe.radius', self::with('universe', ['radius' => 5]));
        $this->assertProblem('universe.layout', self::with('universe', ['layout' => 'ring']));
        $this->assertProblem('universe.extra_links.min', self::with('universe', ['extra_links' => ['min' => 5, 'max' => 3]]));
        $this->assertProblem('universe.extra_links.max', self::with('universe', ['extra_links' => ['min' => 1, 'max' => 9]]));
        $this->assertProblem('universe.max_links', self::with('universe', ['max_links' => 5]));
        $this->assertProblem('universe.max_links', self::with('universe', ['max_links' => 2]));
        $this->assertProblem('universe.name', self::with('universe', ['name' => 'No number']));
        $this->assertProblem('universe', self::with('universe', ['spokes' => 3]));
        $this->assertProblem('universe', self::config(['universe' => 'big']));
    }

    public function testTheLinksMustFitTheSectors(): void
    {
        $this->assertProblem('universe.extra_links.max', self::with('universe', ['sectors' => 10, 'extra_links' => ['min' => 1, 'max' => 8], 'max_links' => 12]));
    }

    public function testTheZonesSectionIsChecked(): void
    {
        $this->assertProblem('zones.free_port.percent', self::with('zones', ['free_port' => ['percent' => 50]]));
        $this->assertProblem('zones.conflict.min', self::with('zones', ['conflict' => ['min' => 500]]));
        $this->assertProblem('zones.free_port', self::with('zones', ['free_port' => ['size' => 3]]));
        $this->assertProblem('zones', self::with('zones', ['free_port' => ['percent' => 30, 'min' => 3], 'conflict' => ['percent' => 30, 'min' => 25]]));
        $this->assertProblem('zones.colors.open', self::with('zones', ['colors' => ['open' => 'red']]));
        $this->assertProblem('zones.colors', self::with('zones', ['colors' => ['lava' => '#ff0000']]));
        $this->assertProblem('zones', self::config(['zones' => 'many']));
    }

    public function testTheTurnsSectionIsChecked(): void
    {
        $this->assertProblem('turns.per_tick', self::with('turns', ['per_tick' => 0]));
        $this->assertProblem('turns.tick_minutes', self::with('turns', ['tick_minutes' => 1441]));
        $this->assertProblem('turns.cap', self::with('turns', ['cap' => 0]));
        $this->assertProblem('turns.active_days', self::with('turns', ['active_days' => 400]));
        $this->assertProblem('turns.warn_percent', self::with('turns', ['warn_percent' => 101]));
        $this->assertProblem('turns.speed', self::with('turns', ['speed' => 3]));
        $this->assertProblem('turns', self::config(['turns' => 'fast']));
        $this->assertSame([], self::problems(self::with('turns', ['cap' => 100000, 'per_tick' => 1000, 'tick_minutes' => 1])));
    }

    public function testTheShipSectionIsChecked(): void
    {
        $this->assertProblem('ship.start_turns', self::with('ship', ['start_turns' => 201]));
        $this->assertProblem('ship.start_turns', self::with('ship', ['start_turns' => -1]));
        $this->assertProblem('ship.turn_multiplier', self::with('ship', ['turn_multiplier' => 0]));
        $this->assertProblem('ship.turn_multiplier', self::with('ship', ['turn_multiplier' => 0.005]));
        $this->assertProblem('ship.turn_multiplier', self::with('ship', ['turn_multiplier' => 11]));
        $this->assertProblem('ship.turn_multiplier', self::with('ship', ['turn_multiplier' => '1']));
        $this->assertSame([], self::problems(self::with('ship', ['turn_multiplier' => 0.5, 'start_turns' => 200])));
        $this->assertProblem('ship.hull', self::with('ship', ['hull' => 3]));
    }

    public function testTheTravelSectionIsChecked(): void
    {
        $this->assertProblem('travel.max_jumps', self::with('travel', ['max_jumps' => 0]));
        $this->assertProblem('travel.max_jumps', self::with('travel', ['max_jumps' => 101]));
        $this->assertProblem('travel.fog', self::with('travel', ['fog' => 'radius']));
        $this->assertProblem('travel.free_flight.enabled', self::with('travel', ['free_flight' => ['enabled' => 'yes']]));
        $this->assertProblem('travel.free_flight.speed', self::with('travel', ['free_flight' => ['speed' => 0]]));
        $this->assertProblem('travel.free_flight.cost_multiplier', self::with('travel', ['free_flight' => ['cost_multiplier' => 1.234]]));
        $this->assertProblem('travel.free_flight', self::with('travel', ['free_flight' => ['fuel' => 1]]));
        $this->assertProblem('travel.long_range_scan.cost', self::with('travel', ['long_range_scan' => ['cost' => 11]]));
        $this->assertProblem('travel.long_range_scan.reach', self::with('travel', ['long_range_scan' => ['reach' => 0]]));
        $this->assertProblem('travel.long_range_scan.limit', self::with('travel', ['long_range_scan' => ['limit' => 0]]));
        $this->assertProblem('travel', self::config(['travel' => 'far']));
        $this->assertSame([], self::problems(self::with('travel', ['fog' => 'explored', 'free_flight' => ['speed' => 12.5]])));
    }

    public function testTheIdentityAndTheCoreSectionsAreChecked(): void
    {
        $this->assertProblem('family', self::config(['family' => 'saga']));
        $this->assertProblem('harbours', self::config(['harbours' => []]));
        $this->assertProblem('paths', self::config(['paths' => ['a', 'b']]));
    }
}
