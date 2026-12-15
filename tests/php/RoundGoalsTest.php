<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRoundModifiers;
use RealmForge\Rulesets\InvalidRoundSeason;
use RealmForge\Rulesets\RoundGoals;
use RealmForge\Rulesets\RoundSeasons;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Round goals and seasons as config (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 4: `Rulesets\RoundGoals`, `RoundSeasons`):
 * the engine's built-in goals, a ruleset's own, what the schema refuses when the ruleset loads, and checking the choice a
 * round starts with. Pure: no database. The `test` ruleset is the base, with a net worth and a ranking column added where
 * a test needs them.
 */
final class RoundGoalsTest extends TestCase
{
    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with a net worth and a ranking column, and the changes given.
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['networth'] = ['land' => 20, 'population' => 1];
        $c['ranking_columns'] = ['hoard' => 'resources.gold'];
        return array_replace($c, $changes);
    }

    /** @return list<string> what the schema finds wrong */
    private static function problems(array $c): array
    {
        return (new RulesetSchema())->validate($c);
    }

    private function assertProblem(string $needle, array $problems): void
    {
        $this->assertContains($needle, implode("\n", $problems));
    }

    // ------------------------------------------------------------------ what there is to choose

    public function testTheEngineOffersLandGoalsEverywhereAndNetWorthGoalsWhereThereIsANetWorth(): void
    {
        $c = self::config();
        unset($c['networth']);
        $this->assertSame([], self::problems($c), 'the base config is a good ruleset');
        $this->assertSame(['first_land'], array_keys(RoundGoals::catalogue($c)));
        $with = RoundGoals::catalogue(self::config());
        $this->assertSame(['first_land', 'first_networth', 'best_networth'], array_keys($with));
        $this->assertSame([['land', 'first_to'], ['networth', 'first_to'], ['networth', 'best']],
            array_map(static fn(array $g): array => [$g['measure'], $g['kind']], array_values($with)));
        $this->assertTrue($with['first_land']['builtin'] && $with['first_land']['name'] === null, 'the engine words its own');
    }

    public function testARulesetsOwnGoalsComeFirstCanReplaceABuiltInAndCanHideOne(): void
    {
        $c = self::config(['round_goals' => [
            'hoard' => ['name' => 'The hoard', 'description' => 'The first to a pile of gold.', 'measure' => 'resource.gold', 'kind' => 'first_to', 'target' => 3000],
            'first_land' => ['name' => 'Land rush', 'description' => 'First to the acres.', 'measure' => 'land', 'kind' => 'first_to'],
            'best_networth' => false,
        ]]);
        $this->assertSame([], self::problems($c));
        $goals = RoundGoals::catalogue($c);
        $this->assertSame(['hoard', 'first_land', 'first_networth'], array_keys($goals), 'its own first; best_networth is hidden');
        $this->assertSame(['The hoard', 3000, false], [$goals['hoard']['name'], $goals['hoard']['target'], $goals['hoard']['builtin']]);
        $this->assertSame(['Land rush', false], [$goals['first_land']['name'], $goals['first_land']['builtin']], 'its own definition wins');
        $rules = new ConfigRuleset($c);
        $this->assertSame(array_keys($goals), array_keys($rules->roundGoals()));
    }

    // ------------------------------------------------------------------ what the schema refuses

    public function testTheSchemaChecksAGoalWhenTheRulesetLoads(): void
    {
        $good = ['name' => 'A goal', 'description' => 'Words.', 'measure' => 'land', 'kind' => 'first_to'];
        $bad = static fn(array $change, array $base = []): array => self::problems(self::config(['round_goals' => ['g' => $change + ($base ?: $good)]]));
        $this->assertSame([], $bad([]));
        $this->assertProblem('round_goals.g.measure', $bad(['measure' => 'gold']));
        $this->assertProblem('round_goals.g.measure', $bad(['measure' => 'resource.mana']));
        $this->assertProblem('round_goals.g.measure', $bad(['measure' => 'unit.dragon']));
        $this->assertProblem('round_goals.g.measure', $bad(['measure' => 'land.extra']));
        $this->assertProblem('round_goals.g.kind', $bad(['kind' => 'last_to']));
        $this->assertProblem('round_goals.g.name', $bad(['name' => '']));
        $this->assertProblem('round_goals.g.description', $bad(['description' => str_repeat('x', 301)]));
        $this->assertProblem('round_goals.g.target', $bad(['target' => 0]));
        $this->assertProblem('round_goals.g.target', $bad(['target' => '5000']));
        $this->assertProblem('round_goals.g.extra', $bad(['extra' => 1]));
        $this->assertProblem('round_goals.g.target', $bad(['kind' => 'best', 'measure' => 'land', 'target' => 10]), 'a best goal has no target');
        // a measure of an item, of an empire, of a ranking column
        foreach (['score', 'networth', 'land', 'population', 'military', 'resource.gold', 'unit.soldier', 'building.farm', 'hoard'] as $measure) {
            $this->assertSame([], $bad(['measure' => $measure]), "$measure is a measure");
        }
        // a best goal takes only what the rankings sort by
        foreach (['score', 'networth', 'land', 'population', 'hoard'] as $measure) {
            $this->assertSame([], $bad(['kind' => 'best', 'measure' => $measure]), "best $measure");
        }
        foreach (['military', 'resource.gold', 'unit.soldier', 'building.farm'] as $measure) {
            $this->assertProblem('round_goals.g.measure', $bad(['kind' => 'best', 'measure' => $measure]));
        }
        // net worth needs a net worth section
        $c = self::config(['round_goals' => ['g' => $good]]);
        unset($c['networth']);
        $this->assertSame([], self::problems($c));
        $c['round_goals']['g']['measure'] = 'networth';
        $this->assertProblem('round_goals.g.measure', self::problems($c));
        // keys
        $this->assertProblem('round_goals.Bad', self::problems(self::config(['round_goals' => ['Bad' => $good]])));
        $this->assertProblem('round_goals.mine', self::problems(self::config(['round_goals' => ['mine' => false]])), 'only a built-in may be hidden');
        $this->assertProblem('round_goals', self::problems(self::config(['round_goals' => [$good]])));
        $this->assertProblem('round_goals.g', self::problems(self::config(['round_goals' => ['g' => 'land']])));
    }

    public function testASeasonOrGoalIsNotLockedToAModifier(): void
    {
        // a modifier may not touch the goals and seasons: they are fixed by the package
        $c = self::config(['round_modifiers' => ['bad' => ['name' => 'Bad', 'description' => 'No.', 'off' => ['round_goals']]]]);
        $this->assertProblem('round_modifiers.bad', self::problems($c));
    }

    public function testTheSchemaChecksASeasonWhenTheRulesetLoads(): void
    {
        $good = ['name' => 'A season', 'days' => 14, 'modifiers' => ['fast'], 'goal' => ['key' => 'first_land', 'target' => 100]];
        $bad = static fn(array $change): array => self::problems(self::config(['seasons' => ['s' => $change + $good]]));
        $this->assertSame([], $bad([]));
        $c = self::config(['seasons' => ['s' => ['name' => 'Plain', 'days' => 7]]]);
        $this->assertSame([], self::problems($c));
        $this->assertProblem('seasons.s.name', $bad(['name' => '']));
        $this->assertProblem('seasons.s.days', $bad(['days' => 0]));
        $this->assertProblem('seasons.s.days', $bad(['days' => 366]));
        $this->assertProblem('seasons.s.modifiers', $bad(['modifiers' => ['bogus']]));
        $this->assertProblem('seasons.s.modifiers', $bad(['modifiers' => 'fast']));
        $this->assertProblem('seasons.s.modifiers', $bad(['modifiers' => ['fast', 'slow']]), 'modifiers that cancel each other out');
        $this->assertProblem('seasons.s.goal.key', $bad(['goal' => ['key' => 'nope', 'target' => 5]]));
        $this->assertProblem('seasons.s.goal.target', $bad(['goal' => ['key' => 'first_land']]), 'a first-to goal needs a target');
        $this->assertProblem('seasons.s.goal.target', $bad(['goal' => ['key' => 'first_land', 'target' => 0]]));
        $this->assertProblem('seasons.s.goal.target', $bad(['goal' => ['key' => 'best_networth', 'target' => 5]]), 'a best goal has no target');
        $this->assertSame([], $bad(['goal' => ['key' => 'best_networth']]));
        $this->assertProblem('seasons.s.goal', $bad(['goal' => 'first_land']));
        $this->assertProblem('seasons.s.goal.extra', $bad(['goal' => ['key' => 'best_networth', 'extra' => 1]]));
        $this->assertProblem('seasons.s.extra', $bad(['extra' => true]));
        $this->assertProblem('seasons.s.description', $bad(['description' => '']));
        // a tournament has a sign-up window, and only a tournament does
        $this->assertSame([], $bad(['tournament' => true, 'signup_hours' => 2]));
        $this->assertProblem('seasons.s.signup_hours', $bad(['tournament' => true]));
        $this->assertProblem('seasons.s.signup_hours', $bad(['tournament' => true, 'signup_hours' => 0]));
        $this->assertProblem('seasons.s.signup_hours', $bad(['tournament' => true, 'signup_hours' => 721]));
        $this->assertProblem('seasons.s.signup_hours', $bad(['signup_hours' => 2]));
        $this->assertProblem('seasons.s.tournament', $bad(['tournament' => 'yes']));
        // a season's goal may be one the ruleset defines itself, and one of its modifiers
        $own = self::config(['round_goals' => ['hoard' => ['name' => 'Hoard', 'description' => 'Gold.', 'measure' => 'resource.gold', 'kind' => 'first_to']],
            'round_modifiers' => ['rich' => ['name' => 'Rich', 'description' => 'More.', 'scale' => ['resources.gold.start' => 2]]],
            'seasons' => ['s' => ['name' => 'Rich hoard', 'days' => 10, 'modifiers' => ['rich'], 'goal' => ['key' => 'hoard', 'target' => 4000]]]]);
        $this->assertSame([], self::problems($own));
        $this->assertProblem('seasons.s.goal.target', self::problems(self::config(['round_goals' => ['hoard' => ['name' => 'Hoard', 'description' => 'Gold.',
            'measure' => 'resource.gold', 'kind' => 'first_to']], 'seasons' => ['s' => ['name' => 'X', 'days' => 5, 'goal' => ['key' => 'hoard']]]])),
            'a goal with no default target needs one from the season');
        $this->assertSame([], self::problems(self::config(['round_goals' => ['hoard' => ['name' => 'Hoard', 'description' => 'Gold.',
            'measure' => 'resource.gold', 'kind' => 'first_to', 'target' => 900]], 'seasons' => ['s' => ['name' => 'X', 'days' => 5, 'goal' => ['key' => 'hoard']]]])),
            'or from the goal\'s own default');
        $this->assertProblem('seasons', self::problems(self::config(['seasons' => [['name' => 'X', 'days' => 5]]])));
    }

    public function testASeasonOfARulesetWithASetEndDayNeedsNoLength(): void
    {
        $c = self::config(['round' => ['ends_on_day' => 28, 'min_days' => 10], 'seasons' => ['s' => ['name' => 'Monthly']]]);
        $this->assertSame([], self::problems($c));
        $this->assertSame([null], [(new ConfigRuleset($c))->seasons()['s']['days']]);
        $c['round'] = [];
        $this->assertProblem('seasons.s.days', self::problems($c), 'without a set end day the length is needed');
    }

    // ------------------------------------------------------------------ choosing

    public function testAGoalIsChosenByKeyWithATarget(): void
    {
        $rules = new ConfigRuleset(self::config(['round_goals' => ['hoard' => ['name' => 'Hoard', 'description' => 'Gold.',
            'measure' => 'resource.gold', 'kind' => 'first_to', 'target' => 3000]]]));
        $this->assertSame(['key' => 'first_land', 'measure' => 'land', 'kind' => 'first_to', 'target' => 500], $rules->chooseRoundGoal('first_land', 500));
        $this->assertSame(500, $rules->chooseRoundGoal('first_land', '500')['target'], 'the admin form sends text');
        $this->assertSame(500, $rules->chooseRoundGoal('first_land', ' 500 ')['target']);
        $this->assertSame(3000, $rules->chooseRoundGoal('hoard', null)['target'], 'the goal\'s default');
        $this->assertSame(3000, $rules->chooseRoundGoal('hoard', '')['target']);
        $this->assertSame(['key' => 'best_networth', 'measure' => 'networth', 'kind' => 'best', 'target' => null],
            $rules->chooseRoundGoal('best_networth', 99), 'a best goal has no target');
        foreach ([null, 0, -5, 'many', '1.5', 1_000_000_000_001, 2.5, []] as $target) {
            $this->assertThrows(\InvalidArgumentException::class, fn() => $rules->chooseRoundGoal('first_land', $target), 'target ' . json_encode($target));
        }
        $this->assertThrows(\InvalidArgumentException::class, fn() => $rules->chooseRoundGoal('nope', 5));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $rules->chooseRoundGoal(['first_land'], 5));
    }

    public function testASeasonIsCheckedAsAWholeAndFillsTheRoundsChoices(): void
    {
        $c = self::config(['round_modifiers' => ['rich' => ['name' => 'Rich', 'description' => 'More.', 'scale' => ['resources.gold.start' => 2]]],
            'seasons' => [
                'cup' => ['name' => 'The cup', 'description' => 'A fast cup.', 'days' => 10, 'modifiers' => ['fast', 'rich'],
                    'goal' => ['key' => 'first_land', 'target' => 200], 'tournament' => true, 'signup_hours' => 6],
                'plain' => ['name' => 'Plain', 'days' => 30],
            ]]);
        $this->assertSame([], self::problems($c));
        $rules = new ConfigRuleset($c);
        $this->assertSame(['cup', 'plain'], array_keys($rules->seasons()));
        $this->assertSame(['key' => 'cup', 'name' => 'The cup', 'description' => 'A fast cup.', 'days' => 10, 'modifiers' => ['rich', 'fast'],
            'goal' => ['key' => 'first_land', 'measure' => 'land', 'kind' => 'first_to', 'target' => 200], 'tournament' => true, 'signup_hours' => 6],
            $rules->chooseSeason('cup'), 'modifiers in the order they apply in, the goal worded as chosen');
        $this->assertSame(['key' => 'plain', 'name' => 'Plain', 'description' => null, 'days' => 30, 'modifiers' => [], 'goal' => null,
            'tournament' => false, 'signup_hours' => 0], $rules->chooseSeason('plain'));
        $this->assertThrows(InvalidRoundSeason::class, fn() => $rules->chooseSeason('nope'));
        $this->assertThrows(InvalidRoundSeason::class, fn() => RoundSeasons::find($c, 5));
    }

    public function testTheRulesetClassMayRefuseASeasonsModifiers(): void
    {
        // a ruleset class that needs attacks, and a season whose modifier takes them away (#153 for seasons)
        $strict = new class (self::config(['seasons' => ['calm' => ['name' => 'Calm', 'days' => 7, 'modifiers' => ['peaceful']],
            'busy' => ['name' => 'Busy', 'days' => 7, 'modifiers' => ['fast']]]])) extends ConfigRuleset {
            public function __construct(array $config)
            {
                if (empty($config['attack_types'])) {
                    throw new \InvalidArgumentException('this game needs its attack types');
                }
                parent::__construct($config);
            }
        };
        $this->assertSame(['fast'], $strict->chooseSeason('busy')['modifiers']);
        $e = $this->assertThrows(InvalidRoundModifiers::class, fn() => $strict->chooseSeason('calm'));
        $this->assertTrue($e instanceof InvalidRoundModifiers && $e->problems === ['this game needs its attack types']);
    }
}
