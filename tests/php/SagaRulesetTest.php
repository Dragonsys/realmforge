<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\Random;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Saga\CharacterState;
use RealmForge\Saga\Combatant;
use RealmForge\Saga\CombatAction;
use RealmForge\Saga\CombatState;
use RealmForge\Saga\DayContext;
use RealmForge\Saga\SagaFamily;
use RealmForge\Saga\Rulesets\ConfigSagaRuleset;
use RealmForge\Saga\Rulesets\SagaRulesetSchema;

/**
 * A Saga ruleset's config and the default hooks (docs/SAGA_PLAN.md#sagarulesetinterface): the test ruleset is good, the schema names what
 * is wrong with a bad file, the defaults fill in, the hooks calculate from the config with known dice, and the family is found through
 * config/families.php like the others.
 */
final class SagaRulesetTest extends TestCase
{
    /** @return array<string,mixed> the test ruleset with some settings replaced */
    private static function config(array $changes = []): array
    {
        return array_replace(require __DIR__ . '/../rulesets/saga.php', $changes);
    }

    private static function ruleset(array $changes = []): ConfigSagaRuleset
    {
        return new ConfigSagaRuleset(self::config($changes));
    }

    /** @return list<string> */
    private static function problems(array $config): array
    {
        return (new SagaRulesetSchema())->validate($config);
    }

    private function assertProblem(string $needle, array $config): void
    {
        $this->assertContains($needle, implode("\n", self::problems($config)), "the schema names $needle");
    }

    /** The test ruleset with one section of it changed a little: $section's settings with $changes put over them. */
    private static function with(string $section, array $changes): array
    {
        return self::config([$section => array_replace_recursive(self::config()[$section], $changes)]);
    }

    /** The test ruleset's character: a scout from the hills (32 hit points, 11 fights and 25 moves a day). */
    private static function scout(): CharacterState
    {
        return self::ruleset()->newCharacter(['class' => 'scout', 'folk' => 'hills']);
    }

    // ------------------------------------------------------------------ the family

    public function testTheFamilyIsRegisteredAndReachedThroughTheTestRuleset(): void
    {
        $this->assertTrue(GameFamilies::get('saga') instanceof SagaFamily);
        $this->assertSame('saga', GameFamilies::get('saga')->key());
        $this->assertSame('saga', Rulesets::family('sagatest'));
        $this->assertTrue(GameFamilies::forRuleset(Rulesets::load('sagatest')) instanceof SagaFamily);
        $this->assertFalse(isset(Rulesets::all()['sagatest']), 'the test ruleset is no package, so the installer and the Ruleset page never list it');
        $this->assertFalse(Rulesets::exists('sagatest'));
        $this->assertSame('sagatest', Rulesets::TEST_RULESETS['saga']);
    }

    public function testAnIdentityOnlyConfigIsNotPlayableYet(): void
    {
        $this->assertNull(SagaFamily::playable(['key' => 'later', 'name' => 'Later', 'tagline' => 'Not yet.', 'family' => 'saga']));
        $this->assertTrue(SagaFamily::playable(self::config()) instanceof ConfigSagaRuleset);
    }

    public function testABadGameConfigIsThrownAndNotHiddenAsNotReady(): void
    {
        $e = $this->assertThrows(InvalidRulesetException::class, fn() => SagaFamily::playable(self::config(['day' => ['hour' => 25]])));
        $this->assertContains('day.hour', $e->getMessage());
    }

    public function testThePlayableRulesetsGetAGameAndAnIdentityGetsNone(): void
    {
        $db = new Database(['database' => []]);
        $family = new SagaFamily();
        $game = $family->start($db, Rulesets::load('sagatest'), []);
        $this->assertTrue($game instanceof \RealmForge\Saga\Game, 'a ruleset with a whole config runs as a game');
        $this->assertSame('/character', $game->homePath());
        $this->assertNull($family->start($db, ['key' => 'later', 'name' => 'Later', 'tagline' => 'Not yet.', 'family' => 'saga'], []));
        $this->assertThrows(InvalidRulesetException::class, fn() => $family->start($db, self::config(['stats' => []]), []));
        $this->assertNull($family->viewDir('sagatest'), 'the test ruleset is no package and has no templates');
    }

    // ------------------------------------------------------------------ a good file

    public function testBrackenmoorIsTheFamilysDemoAndIsGood(): void
    {
        $this->assertSame('brackenmoor', Rulesets::FAMILY_DEMOS['saga']);
        $this->assertTrue(Rulesets::isDemo('brackenmoor'));
        $this->assertSame(['brackenmoor'], array_keys(Rulesets::switchable()['saga']), 'the demo is what the Game family card offers, not the test game');
        $config = Rulesets::load('brackenmoor');
        $this->assertSame('saga', $config['family']);
        $this->assertSame('Brackenmoor', $config['name']);
        $this->assertSame([], self::problems($config), 'the demo passes the schema like any Saga ruleset');
        $this->assertSame([], (new SagaRulesetSchema())->identity($config));
        $this->assertTrue(GameFamilies::forRuleset($config) instanceof SagaFamily);
        $ruleset = SagaFamily::playable($config);
        $this->assertTrue($ruleset instanceof ConfigSagaRuleset, 'it holds a whole game, so the family can build a ruleset from it');
        $this->assertSame('brackenmoor', $ruleset->key());
        $this->assertSame(['class' => ['moorguard', 'trapper'], 'kin' => ['fenfolk', 'uplander', 'townborn']], $ruleset->newCharacterChoices());

        // a character of every class and origin can be made, and what it starts with comes from the config
        foreach (['moorguard', 'trapper'] as $class) {
            foreach (['fenfolk', 'uplander', 'townborn'] as $kin) {
                $character = $ruleset->newCharacter(['class' => $class, 'kin' => $kin]);
                $this->assertTrue($character->hp > 0 && $character->level === 1, "a $class from $kin begins at level 1 with hit points");
            }
        }
        $this->assertNull(Rulesets::path('sagatest'), 'the test ruleset is no package');
        $this->assertSame('rulesets/brackenmoor', 'rulesets/' . basename((string)Rulesets::path('brackenmoor')));
    }

    public function testEveryNameBrackenmoorUsesIsWorded(): void
    {
        $config = Rulesets::load('brackenmoor');
        $lang = new \RealmForge\Core\Lang('brackenmoor');
        $keys = [];
        foreach (['stats' => 'stat', 'budgets' => 'budget', 'classes' => 'class', 'item_types' => 'itemtype', 'items' => 'item',
            'monsters' => 'monster', 'places' => 'place', 'buffs' => 'buff'] as $section => $prefix) {
            foreach (array_keys($config[$section]) as $key) {
                $keys[] = "$prefix.$key";
            }
        }
        foreach ($config['origins'] as $group => $options) {
            $keys[] = "origin.$group";
            foreach (array_keys($options) as $key) {
                $keys[] = "origin.$group.$key";
            }
        }
        foreach (array_keys($config['classes']) as $key) {
            $keys[] = "class.$key.about";
        }
        foreach (array_keys($config['places']) as $key) {
            $keys[] = "place.$key.about";
        }
        foreach ($config['item_types'] as $type) {
            if (isset($type['slot'])) {
                $keys[] = 'slot.' . $type['slot'];
            }
        }
        $this->assertTrue(count($keys) > 30);
        foreach ($keys as $key) {
            $this->assertTrue($lang->has($key), "lang/en.php words $key");
        }
        $this->assertFalse(isset($config['images']), 'its art comes when the family is complete');
    }

    public function testTheTestRulesetIsGood(): void
    {
        $this->assertSame([], self::problems(self::config()));
        $this->assertSame([], (new SagaRulesetSchema())->identity(self::config()));
    }

    public function testTheAccessorsReadTheConfig(): void
    {
        $r = self::ruleset();
        $this->assertSame('sagatest', $r->key());
        $this->assertSame('Saga Test', $r->name());
        $this->assertSame('saga', $r->family());
        $this->assertSame(['hour' => 4, 'length_hours' => 24, 'heal_percent' => 50, 'revive' => true], $r->day());
        $this->assertSame(['fights' => ['per_day' => 10, 'carry' => false, 'max' => 10], 'moves' => ['per_day' => 20, 'carry' => true, 'max' => 40]], $r->budgets());
        $this->assertSame(['strength', 'agility', 'vitality'], array_keys($r->stats()));
        $this->assertSame(['min' => 1, 'max' => 50, 'start' => 4], $r->stats()['agility']);
        $this->assertSame(['base' => 20, 'per_level' => 6, 'per_stat' => ['vitality' => 3]], $r->health());
        $this->assertSame(['fighter' => ['stats' => ['strength' => 2, 'vitality' => 1], 'budgets' => []],
            'scout' => ['stats' => ['agility' => 3], 'budgets' => ['moves' => 5]]], $r->classes());
        $this->assertSame(['folk' => ['hills' => ['stats' => ['vitality' => 1], 'budgets' => ['fights' => 1]], 'marsh' => ['stats' => ['agility' => 1], 'budgets' => []]]], $r->origins());
        $this->assertSame(['class' => ['fighter', 'scout'], 'folk' => ['hills', 'marsh']], $r->newCharacterChoices());
        $this->assertSame(['xp' => [0, 100, 250, 450, 700, 1000], 'max' => 6, 'points' => 2], $r->levels());
        $this->assertSame(['slot' => 'hand', 'stack' => 1, 'limit' => null], $r->itemTypes()['weapon']);
        $this->assertSame(['slot' => null, 'stack' => 20, 'limit' => 40], $r->itemTypes()['potion']);
        $this->assertSame(['type' => 'armor', 'price' => 40, 'min_level' => 2, 'bonus' => ['vitality' => 1], 'heal' => 0, 'buff' => null], $r->items()['jerkin']);
        $this->assertSame(['type' => 'potion', 'price' => 10, 'min_level' => 1, 'bonus' => [], 'heal' => 15, 'buff' => null], $r->items()['tonic']);
        $this->assertSame(['type' => 'potion', 'price' => 25, 'min_level' => 2, 'bonus' => [], 'heal' => 0, 'buff' => 'ward'], $r->items()['elixir']);
        $this->assertSame(['level' => 1, 'hp' => 8, 'stats' => ['strength' => 3, 'agility' => 2, 'vitality' => 1], 'xp' => 10, 'gold' => [1, 4]], $r->monsters()['rat']);
        $this->assertSame(['rounds' => 5, 'mods' => ['defense' => 1.5, 'enemy_damage' => 0.8], 'survives_day' => false], $r->buffs()['ward']);
        $this->assertSame(['rounds' => -1, 'mods' => ['regen' => 2], 'survives_day' => true], $r->buffs()['vigil']);
        $this->assertSame(['actions' => ['shop', 'rest', 'bank'], 'links' => ['thicket', 'shrine'], 'monsters' => [], 'sells' => ['club', 'jerkin', 'tonic', 'elixir'], 'for' => 'living', 'cost' => []], $r->places()['camp']);
        $this->assertSame(['moves' => 1], $r->places()['thicket']['cost']);
        $this->assertSame(['moves' => 2], $r->places()['barrow']['cost']);
        $this->assertSame('dead', $r->places()['shrine']['for']);
        $this->assertSame('both', $r->places()['barrow']['for']);
        $this->assertSame(['place' => 'camp', 'gold' => 50], $r->characters());
        $this->assertSame(['hit' => ['base' => 75, 'stat' => 'agility', 'per_point' => 2, 'min' => 10, 'max' => 95],
            'damage' => ['stat' => 'strength', 'low' => 80, 'high' => 120, 'guard_stat' => 'vitality', 'guard' => 40, 'least' => 1],
            'cost' => ['fights' => 1], 'flee' => 50], $r->combat());
        $this->assertSame(['cost' => ['fights' => 1], 'level_range' => 2, 'min_level' => 1, 'protect_seconds' => 60, 'max_rounds' => 20,
            'gold_percent' => 10, 'xp_percent' => 10], $r->pvp());
        $this->assertSame(['shop' => ['sell_percent' => 40],
            'bank' => ['interest_min' => 1, 'interest_max' => 3, 'cap' => 5000, 'debt' => true, 'needs_spent' => ['budget' => 'fights', 'left' => 6]],
            'loans' => ['max' => 100, 'interest_percent' => 5], 'lottery' => ['ticket' => 5, 'prize_percent' => 80]], $r->economy());
        $this->assertSame(['gold_lost_percent' => 100, 'xp_lost_percent' => 10], $r->death());
        $this->assertSame(['points' => 1], $r->cycle());
        $this->assertSame(['kind' => 'team', 'max_size' => 4], $r->groups());
        $this->assertSame(['level' => 100, 'gold_per_point' => 30], $r->scoring());
        $this->assertNull($r->map());
        $this->assertSame([], $r->rankingsHide());
        $this->assertSame(['players' => true], $r->messages());
    }

    public function testTheDefaultsAreFilledIn(): void
    {
        $r = new ConfigSagaRuleset([
            'key' => 'sagabare', 'name' => 'Bare', 'tagline' => 'Only what is needed.', 'family' => 'saga',
            'day' => ['hour' => 6], 'budgets' => ['fights' => ['per_day' => 5]], 'stats' => ['strength' => ['start' => 3]],
            'health' => ['base' => 10], 'levels' => ['xp' => [0, 50]], 'places' => ['camp' => []], 'characters' => ['place' => 'camp'],
            'combat' => ['hit' => ['base' => 70], 'damage' => ['stat' => 'strength']],
        ]);
        $this->assertSame(['hour' => 6, 'length_hours' => 24, 'heal_percent' => 100, 'revive' => true], $r->day());
        $this->assertSame(['fights' => ['per_day' => 5, 'carry' => false, 'max' => 5]], $r->budgets());
        $this->assertSame(['strength' => ['min' => 1, 'max' => 99, 'start' => 3]], $r->stats());
        $this->assertSame(['base' => 10, 'per_level' => 0, 'per_stat' => []], $r->health());
        $this->assertSame([], $r->classes());
        $this->assertSame([], $r->origins());
        $this->assertSame([], $r->newCharacterChoices(), 'no classes and no origins: nothing to choose');
        $this->assertSame(['xp' => [0, 50], 'max' => 2, 'points' => 0], $r->levels());
        $this->assertSame([], $r->itemTypes() + $r->items() + $r->monsters() + $r->buffs());
        $this->assertSame(['camp' => ['actions' => [], 'links' => [], 'monsters' => [], 'sells' => [], 'for' => 'living', 'cost' => []]], $r->places());
        $this->assertSame(['place' => 'camp', 'gold' => 0], $r->characters());
        $this->assertSame(['hit' => ['base' => 70, 'stat' => null, 'per_point' => 0, 'min' => 5, 'max' => 95],
            'damage' => ['stat' => 'strength', 'low' => 100, 'high' => 100, 'guard_stat' => null, 'guard' => 0, 'least' => 1],
            'cost' => [], 'flee' => 0], $r->combat());
        $this->assertNull($r->pvp());
        $this->assertSame(['shop' => ['sell_percent' => 50], 'bank' => null, 'loans' => null, 'lottery' => null], $r->economy());
        $this->assertSame(['gold_lost_percent' => 0, 'xp_lost_percent' => 0], $r->death());
        $this->assertNull($r->cycle());
        $this->assertNull($r->groups());
        $this->assertSame(['level' => 100, 'gold_per_point' => null], $r->scoring());
    }

    public function testAGoodMapIsKept(): void
    {
        $map = ['kind' => 'grid', 'terrain' => ['plain' => ['color' => '#9aa987']], 'layout' => ['plain plain']];
        $this->assertSame([], self::problems(self::config(['map' => $map])));
        $this->assertSame('grid', self::ruleset(['map' => $map])->map()['kind']);
    }

    // ------------------------------------------------------------------ a bad file

    public function testTheIdentityIsChecked(): void
    {
        $this->assertProblem('key must be a short lowercase word', self::config(['key' => 'Bad Key']));
        $this->assertProblem('name must be text', self::config(['name' => '']));
        $this->assertProblem('tagline must be text', self::config(['tagline' => null]));
        $this->assertProblem('family must be saga', self::config(['family' => 'orders']));
        $this->assertProblem('colour is not a setting of a Saga ruleset', self::config(['colour' => 'red']));
    }

    public function testTheDayIsChecked(): void
    {
        $this->assertProblem('day is missing', array_diff_key(self::config(), ['day' => 1]));
        $this->assertProblem('day.hour is missing', self::config(['day' => []]));
        $this->assertProblem('day.hour must be a whole number from 0 to 23', self::config(['day' => ['hour' => 24]]));
        $this->assertProblem('day.length_hours must be one of 1, 2, 3, 4, 6, 8, 12, 24', self::config(['day' => ['hour' => 4, 'length_hours' => 5]]));
        $this->assertProblem('day.heal_percent must be a whole number from 0 to 100', self::config(['day' => ['hour' => 4, 'heal_percent' => 101]]));
        $this->assertProblem('day.revive must be true or false', self::config(['day' => ['hour' => 4, 'revive' => 'yes']]));
        $this->assertProblem('day.minutes is not a setting here', self::config(['day' => ['hour' => 4, 'minutes' => 5]]));
        $this->assertSame([], self::problems(self::config(['day' => ['hour' => 0, 'length_hours' => 6, 'heal_percent' => 0, 'revive' => false]])));
    }

    public function testTheBudgetsAreChecked(): void
    {
        $this->assertProblem('budgets is missing', array_diff_key(self::config(), ['budgets' => 1]));
        $this->assertProblem('budgets must be a list of budget key', self::config(['budgets' => []]));
        $this->assertProblem('budgets.Fights is not a short lowercase key', self::config(['budgets' => ['Fights' => ['per_day' => 1]]]));
        $this->assertProblem('budgets.fights.per_day is missing', self::config(['budgets' => ['fights' => []]]));
        $this->assertProblem('budgets.fights.per_day must be a whole number from 0 to 10000', self::config(['budgets' => ['fights' => ['per_day' => -1]]]));
        $this->assertProblem('budgets.fights.carry must be true or false', self::config(['budgets' => ['fights' => ['per_day' => 1, 'carry' => 1]]]));
        $this->assertProblem('budgets.fights.max is only for a budget that carries over', self::config(['budgets' => ['fights' => ['per_day' => 1, 'max' => 5]]]));
        $this->assertProblem('budgets.fights.max must be a whole number from per_day to 100000', self::config(['budgets' => ['fights' => ['per_day' => 8, 'carry' => true, 'max' => 5]]]));
    }

    public function testTheStatsAndHealthAreChecked(): void
    {
        $this->assertProblem('stats is missing', array_diff_key(self::config(), ['stats' => 1]));
        $this->assertProblem('stats.Might is not a short lowercase key', self::config(['stats' => ['Might' => ['start' => 1]]]));
        $this->assertProblem('stats.strength.start is missing', self::config(['stats' => ['strength' => ['min' => 1]]]));
        $this->assertProblem("stats.strength.start must be from the stat's min, 1, to its max, 50", self::with('stats', ['strength' => ['start' => 51]]));
        $this->assertProblem('stats.strength has a min of 9 above its max of 5', self::config(['stats' => ['strength' => ['min' => 9, 'max' => 5, 'start' => 5]]]));
        $this->assertProblem('health is missing', array_diff_key(self::config(), ['health' => 1]));
        $this->assertProblem('health.base is missing', self::config(['health' => []]));
        $this->assertProblem('health.base must be a whole number from 1 to 99999', self::config(['health' => ['base' => 0]]));
        $this->assertProblem('health.per_stat.luck is not a stat of the ruleset', self::config(['health' => ['base' => 5, 'per_stat' => ['luck' => 1]]]));
        $this->assertProblem('health.per_stat.vitality must be a whole number from 0 to 999', self::config(['health' => ['base' => 5, 'per_stat' => ['vitality' => -1]]]));
    }

    public function testClassesAndOriginsAreChecked(): void
    {
        $this->assertProblem('classes must be a list of option key', self::config(['classes' => []]));
        $this->assertProblem('classes.Fighter is not a short lowercase key', self::config(['classes' => ['Fighter' => []]]));
        $this->assertProblem('classes.fighter.stats.luck is not a stat of the ruleset', self::config(['classes' => ['fighter' => ['stats' => ['luck' => 1]]]]));
        $this->assertProblem('classes.fighter.budgets.runs is not a budget of the ruleset', self::config(['classes' => ['fighter' => ['budgets' => ['runs' => 1]]]]));
        $this->assertProblem('classes.fighter.colour is not a setting here', self::config(['classes' => ['fighter' => ['colour' => 'red']]]));
        $this->assertProblem('classes.fighter must be a list of settings', self::config(['classes' => ['fighter' => null]]));
        $this->assertProblem('origins.class cannot be called class', self::config(['origins' => ['class' => ['a' => []]]]));
        $this->assertProblem('origins.Folk is not a short lowercase key', self::config(['origins' => ['Folk' => ['a' => []]]]));
        $this->assertProblem('origins.folk.hills.stats.luck is not a stat of the ruleset', self::with('origins', ['folk' => ['hills' => ['stats' => ['luck' => 1]]]]));
        $this->assertProblem('origins must be a list of choice group', self::config(['origins' => []]));
        $this->assertSame([], self::problems(self::config(['classes' => null, 'origins' => null])), 'a game may have neither');
    }

    public function testTheLevelsAreChecked(): void
    {
        $this->assertProblem('levels is missing', array_diff_key(self::config(), ['levels' => 1]));
        $this->assertProblem('levels.xp must be a list of the experience each level needs', self::config(['levels' => ['xp' => [0]]]));
        $this->assertProblem('levels.xp must be a list of the experience each level needs', self::config(['levels' => ['xp' => 'many']]));
        $this->assertProblem('levels.xp.0 must be 0', self::config(['levels' => ['xp' => [5, 10]]]));
        $this->assertProblem('levels.xp.2 must be more than the level before it needs', self::config(['levels' => ['xp' => [0, 100, 100]]]));
        $this->assertProblem('levels.xp.1 must be a whole number of experience points', self::config(['levels' => ['xp' => [0, '100']]]));
        $this->assertProblem('levels.points must be a whole number from 0 to 99', self::config(['levels' => ['xp' => [0, 10], 'points' => 100]]));
    }

    public function testItemsAreChecked(): void
    {
        $this->assertProblem('item_types.weapon.slot must be a short lowercase key', self::config(['item_types' => ['weapon' => ['slot' => 'Hand']]]));
        $this->assertProblem('item_types.potion.stack must be a whole number from 1 to 999', self::with('item_types', ['potion' => ['stack' => 0]]));
        $this->assertProblem('item_types.potion.limit must be a whole number from 1 to 999', self::with('item_types', ['potion' => ['limit' => 0]]));
        $this->assertProblem('items.club.type must be one of the item types (weapon, armor, potion)', self::with('items', ['club' => ['type' => 'wand']]));
        $this->assertProblem('items.club.type is missing, or the ruleset has no item_types', array_diff_key(self::config(), ['item_types' => 1]));
        $this->assertProblem('items.club.price is missing', self::config(['items' => ['club' => ['type' => 'weapon']]]));
        $this->assertProblem('items.club.min_level must be a whole number from 1 to 6', self::with('items', ['club' => ['min_level' => 7]]));
        $this->assertProblem('items.club.bonus.luck is not a stat of the ruleset', self::with('items', ['club' => ['bonus' => ['luck' => 1]]]));
        $this->assertProblem('items.club.heal must be a whole number from 0 to 99999', self::with('items', ['club' => ['heal' => -1]]));
        $this->assertProblem('items must be a list of item key', self::config(['items' => []]));
    }

    public function testMonstersAndBuffsAreChecked(): void
    {
        $this->assertProblem('monsters.rat.level must be a whole number from 1 to 6', self::with('monsters', ['rat' => ['level' => 7]]));
        $this->assertProblem('monsters.rat.hp is missing', self::config(['monsters' => ['rat' => ['level' => 1]]]));
        $this->assertProblem('monsters.rat.stats.luck is not a stat of the ruleset', self::with('monsters', ['rat' => ['stats' => ['luck' => 1]]]));
        $this->assertProblem('monsters.rat.gold must be a low and a high amount', self::with('monsters', ['rat' => ['gold' => [5, 1]]]));
        $this->assertProblem('monsters.rat.gold must be a low and a high amount', self::with('monsters', ['rat' => ['gold' => 5]]));
        $this->assertProblem('buffs.ward.rounds must be a whole number from 1 to 100000', self::with('buffs', ['ward' => ['rounds' => 0]]));
        $this->assertProblem('buffs.ward.mods.luck is not something a buff changes', self::with('buffs', ['ward' => ['mods' => ['luck' => 1]]]));
        $this->assertProblem('buffs.ward.mods.defense must be a multiplier from 0 to 10', self::with('buffs', ['ward' => ['mods' => ['defense' => 11]]]));
        $this->assertProblem('buffs.ward.mods.defense must be a number', self::with('buffs', ['ward' => ['mods' => ['defense' => 'a lot']]]));
        $this->assertProblem('buffs.vigil.mods.regen must be a whole number of hit points', self::with('buffs', ['vigil' => ['mods' => ['regen' => 1.5]]]));
        $this->assertProblem('buffs.vigil.survives_day must be true or false', self::with('buffs', ['vigil' => ['survives_day' => 'yes']]));
        $this->assertSame([], self::problems(self::with('buffs', ['vigil' => ['mods' => ['regen' => -3]]])), 'a buff may take hit points away');
    }

    public function testThePlacesAreChecked(): void
    {
        $camp = static fn(array $changes): array => self::with('places', ['camp' => $changes]);
        $this->assertProblem('places must be a list of place key', self::config(['places' => []]));
        $this->assertProblem('places.Camp is not a short lowercase key', self::config(['places' => ['Camp' => []]]));
        $this->assertProblem("places.camp.actions names 'dance', which is not an action", $camp(['actions' => ['dance']]));
        $this->assertProblem("places.camp.actions names 'shop' twice", $camp(['actions' => ['shop', 'shop']]));
        $this->assertProblem('places.camp.for must be one of living, dead, both', $camp(['for' => 'ghost']));
        $this->assertProblem('places.camp.cost', $camp(['cost' => ['gold' => 1]]));
        $this->assertProblem('places.camp.cost', $camp(['cost' => ['moves' => 0]]));
        $this->assertProblem("places.camp.links names 'moon', which is not a place of the ruleset", $camp(['links' => ['moon']]));
        $this->assertProblem('places.camp.links names the place itself', $camp(['links' => ['camp', 'thicket']]));
        $this->assertProblem("places.camp.sells names 'axe', which is not an item of the ruleset", $camp(['sells' => ['axe']]));
        $this->assertProblem('places.camp.monsters is for a place with the fight action', $camp(['monsters' => ['rat']]));
        $this->assertProblem('places.camp.sells is needed with the shop action', self::config(['places' => ['camp' => ['actions' => ['shop'], 'links' => ['thicket']],
            'thicket' => ['actions' => ['fight'], 'links' => ['camp'], 'monsters' => ['rat']]]]));
        $this->assertProblem('places.camp.sells is for a place with the shop action', self::config(['places' => ['camp' => ['actions' => ['rest'], 'sells' => ['club']]]]));
        $this->assertProblem('places.thicket.monsters is needed with the fight action', self::config(['places' => ['camp' => ['links' => ['thicket']], 'thicket' => ['actions' => ['fight'], 'links' => ['camp']]]]));
        $this->assertProblem('places.camp.actions names the bank action, and the ruleset has no economy.bank', array_diff_key(self::config(), ['economy' => 1]));
        $this->assertProblem("places.barrow cannot be reached from the starting place 'camp'", self::config(['places' => ['camp' => ['actions' => ['rest'], 'links' => ['thicket']], 'thicket' => ['links' => ['camp']], 'barrow' => ['links' => ['thicket']]]]));
    }

    public function testCharactersAndCombatAreChecked(): void
    {
        $this->assertProblem('characters is missing', array_diff_key(self::config(), ['characters' => 1]));
        $this->assertProblem('characters.place must be a place of the ruleset (camp, thicket, barrow, shrine)', self::config(['characters' => ['place' => 'moon']]));
        $this->assertProblem('characters.gold must be a whole number', self::config(['characters' => ['place' => 'camp', 'gold' => -5]]));
        $this->assertProblem('combat is missing', array_diff_key(self::config(), ['combat' => 1]));
        $this->assertProblem('combat.hit is missing', self::config(['combat' => ['damage' => ['stat' => 'strength']]]));
        $this->assertProblem('combat.hit.base is missing', self::config(['combat' => ['hit' => [], 'damage' => ['stat' => 'strength']]]));
        $this->assertProblem('combat.hit.base must be a whole number from 0 to 100', self::with('combat', ['hit' => ['base' => 101]]));
        $this->assertProblem('combat.hit.stat must be a stat of the ruleset', self::with('combat', ['hit' => ['stat' => 'luck']]));
        $this->assertProblem('combat.hit has a min chance above its max chance', self::with('combat', ['hit' => ['min' => 90, 'max' => 20]]));
        $this->assertProblem('combat.hit.per_point needs a stat to follow', self::config(['combat' => ['hit' => ['base' => 50, 'per_point' => 2], 'damage' => ['stat' => 'strength']]]));
        $this->assertProblem('combat.damage.stat is missing', self::config(['combat' => ['hit' => ['base' => 50], 'damage' => []]]));
        $this->assertProblem('combat.damage.stat must be a stat of the ruleset', self::with('combat', ['damage' => ['stat' => 'luck']]));
        $this->assertProblem('combat.damage has a low roll above its high roll', self::with('combat', ['damage' => ['low' => 130]]));
        $this->assertProblem('combat.damage.guard needs a stat to guard with', self::config(['combat' => ['hit' => ['base' => 50], 'damage' => ['stat' => 'strength', 'guard' => 10]]]));
        $this->assertProblem('combat.damage.least must be a whole number from 0 to 9999', self::with('combat', ['damage' => ['least' => -1]]));
    }

    public function testTheEconomyAndTheRestAreChecked(): void
    {
        $this->assertProblem('economy.market is not a setting here', self::config(['economy' => ['market' => []]]));
        $this->assertProblem('economy.shop.sell_percent must be a whole number from 0 to 100', self::with('economy', ['shop' => ['sell_percent' => 101]]));
        $this->assertProblem('economy.bank has a lowest interest above its highest', self::with('economy', ['bank' => ['interest_min' => 5, 'interest_max' => 2]]));
        $this->assertProblem('economy.bank.cap must be a whole number from 1', self::with('economy', ['bank' => ['cap' => 0]]));
        $this->assertProblem('economy.bank.debt must be true or false', self::with('economy', ['bank' => ['debt' => 1]]));
        $this->assertProblem('economy.bank.needs_spent.budget must be a budget of the ruleset (fights, moves)', self::with('economy', ['bank' => ['needs_spent' => ['budget' => 'runs']]]));
        $this->assertProblem('economy.loans.max must be a whole number from 1', self::with('economy', ['loans' => ['max' => 0]]));
        $this->assertProblem('economy.lottery.ticket must be a whole number from 1', self::with('economy', ['lottery' => ['ticket' => 0]]));
        $this->assertProblem('death.xp_lost_percent must be a whole number from 0 to 100', self::config(['death' => ['xp_lost_percent' => 101]]));
        $this->assertProblem('cycle.points must be a whole number from 0 to 1000', self::config(['cycle' => ['points' => 1001]]));
        $this->assertProblem('groups.kind must be one of team, gang, clan', self::config(['groups' => ['kind' => 'army']]));
        $this->assertProblem('groups.max_size must be a whole number from 2 to 100', self::config(['groups' => ['kind' => 'clan', 'max_size' => 1]]));
        $this->assertProblem('score.level must be a whole number from 0 to 100000', self::config(['score' => ['level' => -1]]));
        $this->assertProblem('score.gold_per_point must be a whole number from 1', self::config(['score' => ['gold_per_point' => 0]]));
        $this->assertProblem('map.kind must be one of', self::config(['map' => ['kind' => 'sphere']]));
        $this->assertProblem('navigation must be a list of settings', self::config(['navigation' => 'top']));
        $this->assertProblem('messages.players must be true or false', self::config(['messages' => ['players' => 'yes']]));
        $this->assertProblem('paths must be a list of engine path => path', self::config(['paths' => ['home']]));
        $this->assertProblem('paths.home must be the ruleset\'s own path', self::config(['paths' => ['home' => 5]]));
        $this->assertSame([], self::problems(self::config(['economy' => null, 'death' => null, 'cycle' => null, 'groups' => null, 'score' => null,
            'places' => ['camp' => ['links' => ['thicket']], 'thicket' => ['links' => ['camp']]]])), 'the optional sections may all be left out');
    }

    public function testEveryProblemIsNamedAtOnce(): void
    {
        $problems = self::problems(self::config(['day' => ['hour' => 99], 'stats' => [], 'levels' => ['xp' => [1, 2]]]));
        $joined = implode("\n", $problems);
        $this->assertContains('day.hour', $joined);
        $this->assertContains('stats must be a list of stat key', $joined);
        $this->assertContains('levels.xp.0 must be 0', $joined);
        $this->assertTrue(count($problems) >= 3, 'one line for each mistake, not only the first');
    }

    // ------------------------------------------------------------------ the default hooks

    public function testANewCharacterBeginsFromTheConfig(): void
    {
        $s = self::scout();
        $this->assertSame(1, $s->level);
        $this->assertSame(0, $s->xp);
        $this->assertSame(['strength' => 5, 'agility' => 7, 'vitality' => 4], $s->stats, 'start values, plus +3 agility (scout) and +1 vitality (hills)');
        $this->assertSame(32, $s->hp, '20 + 3 for each of 4 vitality');
        $this->assertSame(50, $s->gold);
        $this->assertSame(0, $s->bank);
        $this->assertSame('camp', $s->place);
        $this->assertSame(['fights' => 11, 'moves' => 25], $s->budgets, '10 +1 (hills) fights and 20 +5 (scout) moves');
        $this->assertSame(['class' => 'scout', 'folk' => 'hills'], $s->choices);
        $this->assertTrue($s->alive);
        $this->assertSame([[], [], []], [$s->buffs, $s->legacy, $s->flags]);

        $f = self::ruleset()->newCharacter(['class' => 'fighter', 'folk' => 'marsh']);
        $this->assertSame(['strength' => 7, 'agility' => 5, 'vitality' => 4], $f->stats);
        $this->assertSame(['fights' => 10, 'moves' => 20], $f->budgets);
    }

    public function testAChoiceThatIsMissingOrUnknownIsRefused(): void
    {
        $this->assertThrows(\InvalidArgumentException::class, fn() => self::ruleset()->newCharacter(['class' => 'scout']));
        $e = $this->assertThrows(\InvalidArgumentException::class, fn() => self::ruleset()->newCharacter(['class' => 'wizard', 'folk' => 'hills']));
        $this->assertContains("'class' must be one of fighter, scout", $e->getMessage());
        $this->assertThrows(\InvalidArgumentException::class, fn() => self::ruleset()->newCharacter(['class' => 'scout', 'folk' => 'sky']));
    }

    public function testAStatStaysInItsRange(): void
    {
        $r = self::ruleset(['classes' => ['fighter' => ['stats' => ['strength' => 60, 'agility' => -20]]], 'origins' => null]);
        $s = $r->newCharacter(['class' => 'fighter']);
        $this->assertSame(50, $s->stats['strength'], 'never over the top of its range');
        $this->assertSame(1, $s->stats['agility'], 'and never under the bottom');
    }

    public function testHitPointsFollowLevelAndVitality(): void
    {
        $r = self::ruleset();
        $s = self::scout();
        $this->assertSame(32, $r->maxHp($s));
        $this->assertSame(32 + 12, $r->maxHp($s->with(['level' => 3])), '6 more for each level after the first');
        $this->assertSame(32 + 9, $r->maxHp($s->with(['stats' => ['strength' => 5, 'agility' => 7, 'vitality' => 7]])), '3 for each point of vitality');
        $this->assertSame(1, self::ruleset(['health' => ['base' => 1]])->maxHp($s->with(['stats' => []])), 'never under 1');
    }

    /** A blow of the test ruleset: attacker strength 10, agility 6; target agility 4, vitality 5, 30 hit points. The chance is 75 + 2 x 2 = 79. */
    private static function blow(float ...$dice): \RealmForge\Saga\CombatResult
    {
        $party = [new Combatant(['strength' => 10, 'agility' => 6], 40)];
        $foes = [new Combatant(['agility' => 4, 'vitality' => 5], 30)];
        return self::ruleset()->attack(new CombatState($party, $foes), new CombatAction(), new SagaDice($dice));
    }

    public function testABlowHitsByTheChanceAndDoesTheDamageTheConfigSays(): void
    {
        $hit = self::blow(79.0, 100.0);
        $this->assertTrue($hit->hit, 'a roll equal to the chance of 79 hits');
        $this->assertSame(8, $hit->damage, '10 strength x 100% = 10, less 40% of 5 vitality = 2');
        $this->assertSame(22, $hit->targetHp);
        $this->assertFalse($hit->defeated);

        $miss = self::blow(80.0);
        $this->assertFalse($miss->hit, 'one over the chance misses, and rolls no damage');
        $this->assertSame(0, $miss->damage);
        $this->assertSame(30, $miss->targetHp);

        $this->assertSame(6, self::blow(1.0, 80.0)->damage, 'the lowest roll is 80 percent: 8 - 2');
        $this->assertSame(10, self::blow(1.0, 120.0)->damage, 'the highest is 120 percent: 12 - 2');
    }

    public function testTheChanceIsKeptBetweenItsLimits(): void
    {
        $r = self::ruleset();
        $foes = static fn(int $agility): array => [new Combatant(['agility' => $agility, 'vitality' => 0], 30)];
        $try = static fn(int $own, int $theirs, float $roll): bool => $r->attack(new CombatState([new Combatant(['strength' => 10, 'agility' => $own], 40)],
            $foes($theirs)), new CombatAction(), new SagaDice([$roll, 100.0]))->hit;
        $this->assertTrue($try(30, 4, 95.0), 'the chance 75 + 52 is held at 95');
        $this->assertFalse($try(30, 4, 96.0));
        $this->assertTrue($try(1, 40, 10.0), 'the chance 75 - 78 is held at 10');
        $this->assertFalse($try(1, 40, 11.0));
    }

    /** The damage of one blow of a strength 10 attacker against a target with 5 vitality (a guard of 2), every roll in the middle of its range. */
    private function buffed(array $own, array $theirs): int
    {
        $r = self::ruleset(['buffs' => self::config()['buffs'] + [
            'rage' => ['rounds' => 3, 'mods' => ['attack' => 1.5, 'enemy_defense' => 0.5, 'damage' => 2.0]],
            'iron' => ['rounds' => 3, 'mods' => ['defense' => 2.0, 'enemy_attack' => 0.5, 'enemy_damage' => 0.0]],
            'dull' => ['rounds' => 3, 'mods' => ['enemy_attack' => 0.5]],
            'plain' => ['rounds' => 3],
        ]]);
        $hero = new Combatant(['strength' => 10, 'agility' => 6], 40, array_fill_keys($own, ['rounds' => 3]));
        $foe = new Combatant(['agility' => 4, 'vitality' => 5], 30, array_fill_keys($theirs, ['rounds' => 3]));
        $result = $r->attack(new CombatState([$hero], [$foe]), new CombatAction(), new SagaDice([1.0, 100.0]));
        $this->assertTrue($result->hit, 'a buff does not change who is hit');
        return $result->damage;
    }

    public function testBuffsChangeTheBlowTheWayTheirModsSay(): void
    {
        $this->assertSame(8, $this->buffed([], []), '10 less a guard of 2');
        $this->assertSame(8, $this->buffed(['plain'], ['plain']), 'a buff without mods changes nothing');
        $this->assertSame(28, $this->buffed(['rage'], []), 'attack 1.5 and damage 2, with the guard of 2 halved by enemy_defense: (15 - 1) * 2');
        $this->assertSame(0, $this->buffed([], ['iron']), 'a foe whose damage is scaled to nothing takes none, and that is not the least damage of 1');
        $this->assertSame(3, $this->buffed([], ['dull']), 'enemy_attack halves the 10 before the guard: 5 - 2');
    }

    public function testRegenFleeingRewardsAndPrizesAreCalculatedFromTheConfig(): void
    {
        $r = self::ruleset();
        $this->assertSame(0, $r->regen(new Combatant(['strength' => 1], 5)));
        $this->assertSame(2, $r->regen(new Combatant(['strength' => 1], 5, ['vigil' => ['rounds' => -1]])));
        $this->assertSame(1, self::ruleset(['buffs' => ['vigil' => ['mods' => ['regen' => 3]], 'sting' => ['mods' => ['regen' => -2]]] + self::config()['buffs']])
            ->regen(new Combatant(['strength' => 1], 5, ['vigil' => ['rounds' => -1], 'sting' => ['rounds' => 2]])), 'buffs add up, and one may take hit points away');

        $state = new CombatState([new Combatant(['strength' => 1], 5)], [new Combatant(['strength' => 1], 5)]);
        $this->assertTrue($r->flee($state, new SagaDice([50.0])), 'the chance is 50 and a roll of 50 gets away');
        $this->assertFalse($r->flee($state, new SagaDice([51.0])));
        $this->assertFalse(self::ruleset(['combat' => ['flee' => 0] + self::config()['combat']])->flee($state, new SagaDice([1.0])), 'a chance of nothing is never enough');

        $hero = self::scout();
        $this->assertSame(['xp' => 10, 'gold' => 1], $r->reward($hero, 'rat', new SagaDice([1.0])));
        $this->assertSame(['xp' => 10, 'gold' => 4], $r->reward($hero, 'rat', new SagaDice([4.99])), 'every whole number from 1 to 4 is as likely as the next');
        $this->assertSame(['xp' => 10, 'gold' => 4], $r->reward($hero, 'rat', new SagaDice([5.0])), 'and the top of the range is held at 4');
        $this->assertThrows(\InvalidArgumentException::class, fn() => $r->reward($hero, 'dragon', new SagaDice([])));

        $loser = $hero->with(['gold' => 123, 'xp' => 255]);
        $this->assertSame(['gold' => 12, 'xp' => 25], $r->duelPrize($hero, $loser), 'a tenth of each, rounded down');
        $this->assertSame(['gold' => 0, 'xp' => 0], $r->duelPrize($hero, $loser->with(['gold' => -4, 'xp' => 0])));
        $this->assertSame(['gold' => 0, 'xp' => 0], self::ruleset(['pvp' => null, 'places' => ['camp' => ['actions' => ['rest'], 'links' => []]]])->duelPrize($hero, $loser), 'a ruleset without duels pays nothing');
    }

    public function testWornGearCountsInTheStatsAHeroFightsWithAndInItsHitPoints(): void
    {
        $r = self::ruleset();
        $bare = self::scout();
        $geared = $bare->with(['equipment' => ['hand' => 'club', 'body' => 'jerkin']]);
        $this->assertSame($bare->stats['strength'] + 2, $r->combatant($geared)->stats['strength']);
        $this->assertSame($bare->stats['vitality'] + 1, $r->combatant($geared)->stats['vitality']);
        $this->assertSame($r->maxHp($bare) + 3, $r->maxHp($geared), 'a point of vitality is worth 3 hit points');
        $this->assertSame($bare->hp, $r->combatant($geared)->hp, 'the hit points it has are not changed');
        $this->assertSame(['ward' => ['rounds' => 2]], $r->combatant($bare->with(['buffs' => ['ward' => ['rounds' => 2]]]))->buffs, 'buffs come along');
        $this->assertSame(0, $r->combatant($bare->with(['hp' => -5]))->hp, 'and a fighter is never below nothing');
    }

    public function testThePhaseThreeSettingsAreChecked(): void
    {
        $this->assertProblem('items.club.buff must be a buff of the ruleset (ward, vigil)', self::with('items', ['club' => ['buff' => 'nope']]));
        $this->assertProblem('combat.cost.runs is not a budget of the ruleset (fights, moves)', self::with('combat', ['cost' => ['runs' => 1]]));
        $this->assertProblem('combat.cost.fights must be a whole number from 1 to 1000', self::with('combat', ['cost' => ['fights' => 0]]));
        $this->assertProblem('combat.flee must be a whole number from 0 to 100', self::with('combat', ['flee' => 101]));
        $this->assertProblem('pvp.loot is not a setting here', self::with('pvp', ['loot' => 1]));
        $this->assertProblem('pvp.cost.runs is not a budget of the ruleset (fights, moves)', self::with('pvp', ['cost' => ['runs' => 1]]));
        $this->assertProblem('pvp.level_range must be a whole number from 0 to 100', self::with('pvp', ['level_range' => -1]));
        $this->assertProblem('pvp.min_level must be a whole number from 1 to 6', self::with('pvp', ['min_level' => 9]));
        $this->assertProblem('pvp.protect_seconds must be a whole number from 0 to 604800', self::with('pvp', ['protect_seconds' => -1]));
        $this->assertProblem('pvp.max_rounds must be a whole number from 1 to 500', self::with('pvp', ['max_rounds' => 0]));
        $this->assertProblem('pvp.gold_percent must be a whole number from 0 to 100', self::with('pvp', ['gold_percent' => 101]));
        $this->assertProblem('pvp.xp_percent must be a whole number from 0 to 100', self::with('pvp', ['xp_percent' => 'x']));
        $this->assertProblem('pvp must be a list of settings', self::config(['pvp' => 5]));
        $this->assertProblem('places.thicket.actions names the pvp action, and the ruleset has no pvp section', self::config(['pvp' => null]));
        $this->assertSame([], self::problems(self::config(['pvp' => null, 'places' => ['camp' => ['actions' => ['rest'], 'links' => []]]])), 'a ruleset may have no duels at all');
    }

    public function testADefeatedTargetAndTheLeastDamage(): void
    {
        $party = [new Combatant(['strength' => 10, 'agility' => 6], 40)];
        $r = self::ruleset();
        $kill = $r->attack(new CombatState($party, [new Combatant(['agility' => 4, 'vitality' => 5], 5)]), new CombatAction(), new SagaDice([1.0, 100.0]));
        $this->assertSame(0, $kill->targetHp, 'hit points never go below 0');
        $this->assertTrue($kill->defeated);

        $weak = $r->attack(new CombatState([new Combatant(['strength' => 1, 'agility' => 6], 40)], [new Combatant(['agility' => 4, 'vitality' => 5], 30)]),
            new CombatAction(), new SagaDice([1.0, 100.0]));
        $this->assertSame(1, $weak->damage, '1 - 2 is under the least damage of 1');
    }

    public function testAFoeStrikesBackAndAGroupHasEveryoneInIt(): void
    {
        $r = self::ruleset();
        $party = [new Combatant(['strength' => 9, 'agility' => 5, 'vitality' => 5], 40), new Combatant(['strength' => 4, 'agility' => 9, 'vitality' => 2], 12)];
        $foes = [new Combatant(['strength' => 5, 'agility' => 5], 10), new Combatant(['strength' => 11, 'agility' => 5], 20)];
        $state = new CombatState($party, $foes);

        // the second foe (strength 11) hits the companion (vitality 2, 12 hit points): 11 - 0.8 = 10; the chance is 75 + 2 x (5 - 9) = 67
        $back = $r->attack($state, new CombatAction(CombatAction::ATTACK, CombatAction::FOES, 1, 1), new SagaDice([67.0, 100.0]));
        $this->assertTrue($back->hit);
        $this->assertSame(10, $back->damage);
        $this->assertSame(2, $back->targetHp);

        // the companion (strength 4, agility 9) strikes the first foe (agility 5, vitality 0): chance 83, damage 4 at the lowest roll of 80% = 3.2, cut to 3
        $help = $r->attack($state, new CombatAction(CombatAction::ATTACK, CombatAction::PARTY, 1, 0), new SagaDice([83.0, 80.0]));
        $this->assertSame(3, $help->damage);
        $this->assertSame(7, $help->targetHp);
    }

    public function testAnActionOrAnActorThatIsNotInTheFightIsRefused(): void
    {
        $r = self::ruleset();
        $state = new CombatState([new Combatant(['strength' => 1], 5)], [new Combatant([], 5)]);
        $dice = new SagaDice([1.0, 1.0]);
        $this->assertThrows(\InvalidArgumentException::class, fn() => $r->attack($state, new CombatAction('flee'), $dice));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $r->attack($state, new CombatAction(CombatAction::ATTACK, CombatAction::PARTY, 3, 0), $dice));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $r->attack($state, new CombatAction(CombatAction::ATTACK, CombatAction::PARTY, 0, 2), $dice));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $r->attack($state, new CombatAction(CombatAction::ATTACK, 'crowd', 0, 0), $dice));
    }

    public function testANewDayRefillsBudgetsHealsAndPaysInterest(): void
    {
        $r = self::ruleset();
        // 10 of 32 hit points, 6 fights and 38 moves left, 1,000 in the bank; the dice roll 2 percent
        $s = self::scout()->with(['hp' => 10, 'budgets' => ['fights' => 6, 'moves' => 38], 'bank' => 1000]);
        $report = $r->daily($s, new DayContext(2, new SagaDice([2.0])));
        $d = $report->state;
        $this->assertSame(26, $d->hp, 'half of 32 hit points come back: 10 + 16');
        $this->assertSame(['fights' => 11, 'moves' => 40], $d->budgets, 'fights start again at 11, and moves carry over: 38 + 25 is held at the top of 40');
        $this->assertSame(1020, $d->bank, '2 percent of 1,000: six fights left is not over the limit of six');
        $this->assertSame([['key' => 'healed', 'params' => ['hp' => 16]], ['key' => 'interest', 'params' => ['rate' => 2, 'amount' => 20]]], $report->notes);
        $this->assertSame(10, $s->hp, 'the character that was passed in is left alone');
    }

    public function testHealingNeverGoesOverTheMostAndAFullCharacterGetsNoNote(): void
    {
        $r = self::ruleset();
        $near = $r->daily(self::scout()->with(['hp' => 30]), new DayContext(2, new SagaDice([1.0])));
        $this->assertSame(32, $near->state->hp);
        $this->assertSame('healed', $near->notes[0]['key']);
        $this->assertSame(2, $near->notes[0]['params']['hp']);
        $full = $r->daily(self::scout(), new DayContext(2, new SagaDice([1.0])));
        $this->assertSame([], $full->notes);
    }

    public function testMovesDoNotCarryAboveWhatTheCharacterAlreadyHad(): void
    {
        $r = self::ruleset();
        $report = $r->daily(self::scout()->with(['budgets' => ['fights' => 0, 'moves' => 45]]), new DayContext(2, new SagaDice([1.0])));
        $this->assertSame(45, $report->state->budgets['moves'], 'a character over the cap (an admin gave it moves) keeps them, and gains none');
        $short = $r->daily(self::scout()->with(['budgets' => ['fights' => 0, 'moves' => 3]]), new DayContext(2, new SagaDice([1.0])));
        $this->assertSame(28, $short->state->budgets['moves'], '3 + 25');
    }

    public function testInterestIsHeldBackByTheCapTheUnspentFightsAndDebt(): void
    {
        $r = self::ruleset();
        $day = static fn(array $with, float $roll = 2.0) => $r->daily(self::scout()->with($with), new DayContext(2, new SagaDice([$roll])))->state->bank;
        $this->assertSame(1000, $day(['bank' => 1000, 'budgets' => ['fights' => 7, 'moves' => 0]]), 'seven fights left is over the limit of six');
        $this->assertSame(5000, $day(['bank' => 5000, 'budgets' => ['fights' => 0, 'moves' => 0]]), 'the cap is 5,000, which is not paid on');
        $this->assertSame(4999 + 99, $day(['bank' => 4999, 'budgets' => ['fights' => 0, 'moves' => 0]]), '2 percent of 4,999 is 99.98, cut to 99');
        $this->assertSame(-102, $day(['bank' => -100, 'budgets' => ['fights' => 9, 'moves' => 0]]), 'debt grows however many fights were left');
        $this->assertSame(1010, $day(['bank' => 1000, 'budgets' => ['fights' => 0, 'moves' => 0]], 1.0), 'the roll is 1 percent');
        $this->assertSame(1030, $day(['bank' => 1000, 'budgets' => ['fights' => 0, 'moves' => 0]], 3.0), 'and 3 percent at most');
        $noDebt = self::ruleset(['economy' => ['bank' => ['interest_min' => 2, 'interest_max' => 2, 'debt' => false]]]);
        $this->assertSame(-100, $noDebt->daily(self::scout()->with(['bank' => -100]), new DayContext(2, new SagaDice([2.0])))->state->bank, 'a bank that does not charge debt');
        $none = self::ruleset(['economy' => null, 'places' => ['camp' => ['links' => ['thicket']], 'thicket' => ['links' => ['camp']]]]);
        $this->assertSame(1000, $none->daily(self::scout()->with(['bank' => 1000]), new DayContext(2, new SagaDice([])))->state->bank, 'no bank, no interest, and no dice rolled');
    }

    public function testTheDeadRiseWithTheNewDayWhenTheRulesetSaysSo(): void
    {
        $dead = self::scout()->with(['hp' => 0, 'alive' => false]);
        $up = self::ruleset()->daily($dead, new DayContext(2, new SagaDice([1.0])));
        $this->assertTrue($up->state->alive);
        $this->assertSame(32, $up->state->hp, 'back with every hit point');
        $this->assertSame('revived', $up->notes[0]['key']);

        $stays = self::ruleset(['day' => ['hour' => 4, 'revive' => false]])->daily($dead, new DayContext(2, new SagaDice([1.0])));
        $this->assertFalse($stays->state->alive);
        $this->assertSame(0, $stays->state->hp);
        $this->assertSame(11, $stays->state->budgets['fights'], 'the budgets still come back');
    }

    public function testBuffsThatDoNotLastThroughTheNightAreDropped(): void
    {
        $s = self::scout()->with(['buffs' => ['ward' => ['rounds' => 3], 'vigil' => ['rounds' => -1], 'curse' => ['rounds' => 2]]]);
        $kept = self::ruleset()->daily($s, new DayContext(2, new SagaDice([1.0])))->state->buffs;
        $this->assertSame(['vigil'], array_keys($kept), 'only the buff that survives the day stays (an unknown buff is not one)');
    }

    public function testDyingCostsGoldAndExperienceButNeverALevel(): void
    {
        $r = self::ruleset();
        $s = self::scout()->with(['level' => 3, 'xp' => 450, 'gold' => 201]);
        $d = $r->defeat($s);
        $this->assertFalse($d->alive);
        $this->assertSame(0, $d->hp);
        $this->assertSame(0, $d->gold, 'all of the gold in hand');
        $this->assertSame(405, $d->xp, 'a tenth of 450');
        $this->assertSame(250, $r->defeat($s->with(['xp' => 260]))->xp, '10 percent of 260 would drop it under the 250 that level 3 needs');
        $half = self::ruleset(['death' => ['gold_lost_percent' => 50]]);
        $this->assertSame(101, $half->defeat($s)->gold, 'half of 201 is cut to 100 and 101 is left');
        $this->assertSame(450, $half->defeat($s)->xp);
        $this->assertSame(201, self::ruleset(['death' => null])->defeat($s)->gold, 'a game with no death settings takes nothing');
    }

    public function testAFinishedCycleBeginsAgainAndGrowsTheLegacy(): void
    {
        $r = self::ruleset();
        $old = self::scout()->with(['level' => 6, 'xp' => 1000, 'gold' => 999, 'bank' => 500, 'hp' => 3, 'place' => 'barrow',
            'buffs' => ['vigil' => ['rounds' => -1]], 'flags' => ['met' => true], 'legacy' => ['cycles' => 1, 'points' => 4, 'bonus_hp' => 5]]);
        $new = $r->restart($old);
        $this->assertSame(1, $new->level);
        $this->assertSame(0, $new->xp);
        $this->assertSame(50, $new->gold);
        $this->assertSame(0, $new->bank);
        $this->assertSame('camp', $new->place);
        $this->assertSame(32, $new->hp);
        $this->assertSame(['class' => 'scout', 'folk' => 'hills'], $new->choices, 'the same choices');
        $this->assertSame([], $new->buffs);
        $this->assertSame([], $new->flags);
        $this->assertSame(['cycles' => 2, 'points' => 5, 'bonus_hp' => 5], $new->legacy, 'one more cycle, one more point, and what a ruleset class kept');
        $this->assertSame(['cycles' => 1, 'points' => 1], $r->restart(self::scout())->legacy);
        $this->assertThrows(\LogicException::class, fn() => self::ruleset(['cycle' => null])->restart($old));
    }

    public function testTheScoreCountsLevelsAndGold(): void
    {
        $r = self::ruleset();
        $this->assertSame(100 + 1, $r->score(self::scout()->with(['gold' => 31])), 'level 1 is 100, and 31 gold is one point');
        $this->assertSame(305, $r->score(self::scout()->with(['level' => 3, 'gold' => 100, 'bank' => 50])), '3 x 100 + 150 / 30');
        $this->assertSame(300, self::ruleset(['score' => ['level' => 100]])->score(self::scout()->with(['level' => 3, 'gold' => 9999])), 'gold does not count when no rate is set');
    }

    public function testTheRoundGoesOnUntilTheAdminOrTheClockEndsIt(): void
    {
        $this->assertNull(self::ruleset()->roundEnd([1 => self::scout(), 2 => self::scout()]));
    }
}

/** Dice for the Saga tests: the queued numbers in order, each kept within the range asked for; then the lowest of the range. */
final class SagaDice implements Random
{
    /** @param list<float> $queue */
    public function __construct(private array $queue) {}

    public function between(float $min, float $max): float
    {
        $n = $this->queue === [] ? $min : array_shift($this->queue);
        return max($min, min($max, $n));
    }
}
