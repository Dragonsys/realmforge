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
 * names what is wrong with a bad file, the defaults fill in, and the family is found through config/families.php like the others.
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
        $this->assertFalse($game->signupOpen(), 'nobody can join before ships exist');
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

    public function testTheIdentityAndTheCoreSectionsAreChecked(): void
    {
        $this->assertProblem('family', self::config(['family' => 'saga']));
        $this->assertProblem('harbours', self::config(['harbours' => []]));
        $this->assertProblem('paths', self::config(['paths' => ['a', 'b']]));
    }
}
