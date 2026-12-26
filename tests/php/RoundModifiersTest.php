<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;
use RealmForge\Engine\EmpireState;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRoundModifiers;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RoundModifiers;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Round modifiers (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 3, `Rulesets\RoundModifiers`): applying `set`, `scale`,
 * `off` and `modifiers` to a config, refusing what does not apply, the engine's built-ins for each turn model, and the
 * schema's checks of a ruleset's own. Pure: no database. The `test` ruleset is the base; its `human` empire has
 * nothing of its own that changes these numbers.
 */
final class RoundModifiersTest extends TestCase
{
    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with changes: a key set to null is removed.
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($c[$key]);
            } else {
                $c[$key] = $value;
            }
        }
        return $c;
    }

    /** @return array<string,mixed> the test ruleset as a ContinuousWithActions game */
    private static function flow(): array
    {
        return self::config(['turn_model' => 'ContinuousWithActions', 'pace' => ['tick_minutes' => 10, 'turn_minutes' => 60,
            'action_turns_per_day' => 24, 'max_action_turns' => 10, 'start_action_turns' => 5, 'protection_hours' => 12]]);
    }

    /** @return array<string,mixed> the test ruleset as a WorldCalendar game */
    private static function days(): array
    {
        return self::config(['turn_model' => 'WorldCalendar',
            'pace' => ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 2]]);
    }

    /** @return list<string> */
    private static function problems(callable $fn): array
    {
        try {
            $fn();
        } catch (InvalidRoundModifiers $e) {
            return $e->problems;
        }
        return [];
    }

    private function assertProblem(string $needle, array $problems): void
    {
        $this->assertContains($needle, implode("\n", $problems));
    }

    // ------------------------------------------------------------------ the four parts

    public function testSetScaleOffAndModifiersApply(): void
    {
        $c = self::config(['round_modifiers' => ['boom' => ['name' => 'Boom years', 'description' => 'Rich and quick.',
            'set' => ['resources.gold.start' => 5000, 'pace.protection_turns' => 0],
            'scale' => ['pace.max_turns' => 1.5, 'population.growth' => 2],
            'off' => ['daily_prize'],
            'modifiers' => ['production.food' => 1.25, '+turns' => 2]]]]);
        $out = RoundModifiers::apply($c, ['boom']);
        $this->assertSame([5000, 0, 150, 0.2], [$out['resources']['gold']['start'], $out['pace']['protection_turns'],
            $out['pace']['max_turns'], $out['population']['growth']]);
        $this->assertSame(['boom'], $out['round_active']);
        $this->assertFalse(isset($out['daily_prize']), 'off removes a section');
        $this->assertSame(1000, $c['resources']['gold']['start'], 'the base config is left alone');
        $this->assertTrue(isset($c['daily_prize']));
        $this->assertSame($c, RoundModifiers::apply($c, []), 'nothing chosen: the config as it is');
        $this->assertFalse(isset(RoundModifiers::apply($c, [])['round_active']));

        $rules = new ConfigRuleset($out);
        $human = new EmpireState(race: 'human');
        $this->assertSame(1.25, $rules->modifier($human, 'production.food'));
        $this->assertSame(1.0, $rules->modifier($human, 'production.ore'));
        $this->assertSame(2.0, $rules->bonus($human, '+turns'));
        $this->assertSame(0.0, $rules->bonus($human, '+ops'));
        $elf = new EmpireState(race: 'elf');
        $this->assertSame(1.2 * 1.25, $rules->modifier($elf, 'production.food'), 'round-wide, on top of the race');
        $sources = array_values(array_filter($rules->modifierSources($human), static fn(array $s): bool => $s['kind'] === 'round'));
        $this->assertSame([['kind' => 'round', 'key' => 'round:boom', 'count' => 1, 'modifiers' => ['production.food' => 1.25, '+turns' => 2.0],
            'name' => 'Boom years']], $sources);
        $this->assertSame(['boom'], $rules->activeRoundModifiers());
        $plain = new ConfigRuleset($c);
        $this->assertSame(1.0, $plain->modifier($human, 'production.food'), 'without the round, no modifier');
        $this->assertSame([], $plain->activeRoundModifiers());
    }

    public function testWholeNumbersStayWholeAndOthersAreRounded(): void
    {
        $c = self::config(['round_modifiers' => ['x' => ['name' => 'X', 'description' => 'X',
            'scale' => ['pace.max_turns' => 1.234, 'population.growth' => 3]]]]);
        $out = RoundModifiers::apply($c, ['x']);
        $this->assertSame(123, $out['pace']['max_turns']);
        $this->assertSame(0.3, $out['population']['growth'], '0.1 x 3 is not 0.30000000000000004');
    }

    public function testAKeyThatHoldsDotsIsFoundInAPath(): void
    {
        $c = self::config(['round_modifiers' => ['x' => ['name' => 'X', 'description' => 'X',
            'scale' => ['races.elf.modifiers.production.food' => 1.5, 'buildings.temple.modifiers.growth' => 2]]]]);
        $out = RoundModifiers::apply($c, ['x']);
        $this->assertSame([1.8, 3.0], [$out['races']['elf']['modifiers']['production.food'], $out['buildings']['temple']['modifiers']['growth']]);
    }

    public function testOffRemovesNestedKeysAndListEntries(): void
    {
        $c = self::config(['round_modifiers' => ['x' => ['name' => 'X', 'description' => 'X',
            'off' => ['combat.max_hits', 'autoplay.0']]]]);
        $out = RoundModifiers::apply($c, ['x']);
        $this->assertFalse(isset($out['combat']['max_hits']));
        $this->assertTrue(isset($out['combat']['max_attacks']), 'its neighbours stay');
        $this->assertSame([['action' => 'tax']], $out['autoplay'], 'a list is kept a list');
    }

    // ------------------------------------------------------------------ what is refused

    public function testPathsThatDoNotExistAreRefused(): void
    {
        $c = self::config(['round_modifiers' => ['bad' => ['name' => 'B', 'description' => 'B', 'set' => ['units.knight.cost.gold' => 5]]]]);
        $this->assertProblem('round_modifiers.bad.set.units.knight.cost.gold names nothing', self::problems(fn() => RoundModifiers::apply($c, ['bad'])));
        $c['round_modifiers'] = ['bad' => ['name' => 'B', 'description' => 'B', 'scale' => ['resources.gold.role' => 2]]];
        $this->assertProblem('is not a number in the config', self::problems(fn() => RoundModifiers::apply($c, ['bad'])));
        $c['round_modifiers'] = ['bad' => ['name' => 'B', 'description' => 'B', 'set' => ['pace.turns_per_day' => [1, 2]]]];
        $this->assertProblem('must be a value, not a list', self::problems(fn() => RoundModifiers::apply($c, ['bad'])));
        $c['round_modifiers'] = ['bad' => ['name' => 'B', 'description' => 'B', 'off' => ['bank.interest']]];
        $this->assertProblem('round_modifiers.bad.off.bank.interest names nothing', self::problems(fn() => RoundModifiers::apply($c, ['bad'])),
            'a ruleset\'s own modifier names a path that exists');
        foreach (['key', 'round_modifiers.bad', 'turn_model', 'round_active', 'Pace.max_turns', 'pace..max_turns'] as $path) {
            $c['round_modifiers'] = ['bad' => ['name' => 'B', 'description' => 'B', 'set' => [$path => 'x']]];
            $this->assertProblem('is not a path a modifier may change', self::problems(fn() => RoundModifiers::apply($c, ['bad'])), $path);
        }
    }

    public function testAnItemKeyMayNotBeAddedOrRemoved(): void
    {
        $base = ['name' => 'B', 'description' => 'B'];
        $cases = [
            'a new resource' => [['set' => ['resources' => self::config()['resources'] + ['gems' => ['start' => 0]]]], 'resources.gems is a new item key'],
            'a resource gone' => [['set' => ['resources' => ['gold' => ['start' => 1000, 'role' => 'money'],
                'food' => ['start' => 500, 'role' => 'food']]]], 'resources.ore is gone'],
            'units off' => [['off' => ['units']], 'units.soldier is gone'],
            'one unit off' => [['off' => ['units.spy']], 'units.spy is gone'],
            'a building off' => [['off' => ['buildings.house']], 'buildings.house is gone'],
            'a land type off' => [['off' => ['land.types.hills']], 'land.types.hills is gone'],
            'races off' => [['off' => ['races']], 'races.human is gone'],
        ];
        foreach ($cases as $why => [$part, $needle]) {
            $c = self::config(['round_modifiers' => ['bad' => $base + $part]]);
            $this->assertProblem($needle, self::problems(fn() => RoundModifiers::apply($c, ['bad'])), $why);
        }
    }

    public function testTheResultMustBeAGoodRuleset(): void
    {
        $c = self::config(['round_modifiers' => [
            'too_fast' => ['name' => 'Too fast', 'description' => 'More turns than a day has minutes.', 'scale' => ['pace.turns_per_day' => 100, 'pace.max_turns' => 100]],
            'a' => ['name' => 'A', 'description' => 'A', 'scale' => ['pace.turns_per_day' => 30, 'pace.max_turns' => 30]],
            'b' => ['name' => 'B', 'description' => 'B', 'scale' => ['pace.turns_per_day' => 30, 'pace.max_turns' => 30]],
        ]]);
        $problems = self::problems(fn() => RoundModifiers::apply($c, ['too_fast']));
        $this->assertProblem('pace.turns_per_day must be a whole number from 1 to 1440', $problems);
        $this->assertTrue((new RulesetSchema())->validate($c) !== [], 'the ruleset is refused when one of its own modifiers does not work alone');
        $this->assertProblem('round_modifiers.too_fast does not work on its own', (new RulesetSchema())->validate($c));
        $c['round_modifiers']['too_fast'] = ['name' => 'T', 'description' => 'T', 'scale' => ['pace.turns_per_day' => 2, 'pace.max_turns' => 2]];
        $this->assertSame([], (new RulesetSchema())->validate($c), 'each of a, b and too_fast works alone');
        $this->assertSame(['a'], RoundModifiers::choose($c, ['a']));
        $this->assertProblem('pace.turns_per_day must be a whole number from 1 to 1440', self::problems(fn() => RoundModifiers::choose($c, ['a', 'b'])));
        $this->assertSame(['a', 'b'], array_keys(array_intersect_key(RoundModifiers::catalogue($c), ['a' => 1, 'b' => 1])));
    }

    public function testAnUnknownKeyAndFastWithSlowAreRefused(): void
    {
        $c = self::config();
        $this->assertProblem("'nonsense' is not a round modifier of this ruleset", self::problems(fn() => RoundModifiers::choose($c, ['nonsense'])));
        $this->assertProblem('fast and slow cancel each other out', self::problems(fn() => RoundModifiers::choose($c, ['fast', 'slow'])));
        $this->assertProblem('is not a round modifier', self::problems(fn() => RoundModifiers::choose($c, [7])));
        $once = RoundModifiers::choose($c, ['no_trade', 'peaceful', 'peaceful', 'fast']);
        $this->assertSame(['fast', 'peaceful', 'no_trade'], $once, 'each once, in the order of the list');
        $applied = RoundModifiers::apply($c, ['fast']);
        $this->assertProblem('already has round modifiers applied', self::problems(fn() => RoundModifiers::apply($applied, ['peaceful'])));
    }

    // ------------------------------------------------------------------ the built-ins

    public function testFastAndSlowPerTurnModel(): void
    {
        $paces = ['DailyTurns' => [self::config(), ['turns_per_day' => 24, 'max_turns' => 100, 'start_turns' => 50, 'protection_turns' => 20],
            ['turns_per_day' => 48, 'max_turns' => 200], ['turns_per_day' => 12, 'max_turns' => 50]],
            'ContinuousWithActions' => [self::flow(), ['tick_minutes' => 10, 'turn_minutes' => 60, 'action_turns_per_day' => 24,
                'max_action_turns' => 10, 'start_action_turns' => 5, 'protection_hours' => 12],
                ['tick_minutes' => 5, 'turn_minutes' => 30, 'action_turns_per_day' => 48, 'max_action_turns' => 20],
                ['tick_minutes' => 20, 'turn_minutes' => 120, 'action_turns_per_day' => 12, 'max_action_turns' => 5]],
            'WorldCalendar' => [self::days(), ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 2],
                ['day_minutes' => 60], ['day_minutes' => 240]]];
        foreach ($paces as $model => [$c, $base, $fast, $slow]) {
            $this->assertSame($base, $c['pace'], $model);
            $this->assertSame($fast + $base, RoundModifiers::apply($c, ['fast'])['pace'], "$model fast");
            $this->assertSame($slow + $base, RoundModifiers::apply($c, ['slow'])['pace'], "$model slow");
            $rules = (new ConfigRuleset($c))->withRoundModifiers(['fast']);
            $this->assertSame($fast + $base, $rules->pace(), "$model: the ruleset plays the faster pace");
        }
    }

    public function testFastKeepsADailyClockWhole(): void
    {
        $c = require __DIR__ . '/../rulesets/clock.php';
        $fast = RoundModifiers::apply($c, ['fast']);
        $this->assertSame([1080, 1080, 540], [$fast['pace']['turns_per_day'], $fast['pace']['max_turns'], $fast['pace']['start_turns']]);
        $this->assertSame($c['pace']['clock'], $fast['pace']['clock'], 'the clock itself is as it was (nothing is stored: max equals the day)');
        $slow = RoundModifiers::apply($c, ['slow']);
        $this->assertSame([270, 270], [$slow['pace']['turns_per_day'], $slow['pace']['max_turns']]);
    }

    public function testBuiltInsAppearOnlyWhereTheyMakeSense(): void
    {
        $bare = require __DIR__ . '/../rulesets/bare.php';
        $this->assertSame(['fast', 'slow', 'no_alliances', 'no_messages'], array_keys(RoundModifiers::catalogue($bare)), 'no attacks, ops, raiders, trade, market or treaties');
        $this->assertSame(['fast', 'slow', 'peaceful', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_keys(RoundModifiers::catalogue(self::config())));
        $ops = self::config(['attack_types' => null, 'raiders' => null, 'trade' => null, 'market' => null]);
        $this->assertTrue(isset(RoundModifiers::catalogue($ops)['peaceful']), 'ops alone are enough');
        $this->assertFalse(isset(RoundModifiers::catalogue($ops)['no_trade']));
        $market = self::config(['attack_types' => null, 'ops' => null, 'trade' => null]);
        $this->assertSame(['fast', 'slow', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_keys(RoundModifiers::catalogue($market)), 'a market alone is enough for no_trade');
        $this->assertSame(['no_alliances', 'no_messages'], array_keys(RoundModifiers::builtIns(['turn_model' => 'nope'])), 'no pace: no fast or slow');
        $this->assertTrue(RoundModifiers::catalogue(self::config())['fast']['builtin']);
        $this->assertNull(RoundModifiers::catalogue(self::config())['fast']['name'], 'the engine words a built-in in lang');
    }

    public function testPeacefulTakesAttacksOpsAndRaidersOut(): void
    {
        $c = self::config();
        $this->assertTrue($c['attack_types'] !== [] && $c['ops'] !== []);
        $rules = (new ConfigRuleset($c))->withRoundModifiers(['peaceful']);
        $this->assertSame([[], [], null, null, null], [$rules->attackTypes(), $rules->ops(), $rules->raiders(), $rules->opLimits(), $rules->opGroups()]);
        $this->assertTrue($rules->orders() !== [] && $rules->worldMarket() !== [] && $rules->trade() !== null, 'nothing else goes');
        $this->assertTrue($rules->treaties() !== [] && $rules->units() === $c['units'], 'treaties and units stay');
    }

    public function testPeacefulOnTheDemoDropsTheModifiersThatNamedAttacksAndSpellBooks(): void
    {
        $demo = Rulesets::load('hearthvale');
        $this->assertTrue(isset($demo['buildings']['watchtower']['modifiers']['against.raid']) && !empty($demo['op_groups']) && !empty($demo['raiders']));
        $out = RoundModifiers::apply($demo, ['peaceful']);
        $this->assertFalse(isset($out['buildings']['watchtower']['modifiers']['against.raid']), 'against.<type> goes with the attack types');
        $this->assertSame(1.05, $out['buildings']['watchtower']['modifiers']['defence.archer'], 'the rest stays');
        foreach (['attack_types', 'ops', 'op_groups', 'op_limits', 'raiders'] as $section) {
            $this->assertFalse(isset($out[$section]), $section);
        }
        $this->assertTrue(isset($out['units']['spy']), 'agents and mages stay as units');
        $this->assertFalse(isset($out['races']['elf']['modifiers']['covert.hearth']), 'no stray spell-book modifier');
        new ConfigRuleset($out);
    }

    public function testNoTradeTakesTradeAndTheWorldMarketOut(): void
    {
        $rules = (new ConfigRuleset(self::config()))->withRoundModifiers(['no_trade']);
        $this->assertSame([[], null], [$rules->worldMarket(), $rules->trade()]);
        $this->assertTrue($rules->attackTypes() !== [] && $rules->landMarket() !== null);
        $demo = RoundModifiers::apply(Rulesets::load('hearthvale'), ['no_trade']);
        $this->assertFalse(isset($demo['market']) || isset($demo['trade']));
    }

    public function testTheSwitchModifiersEachSetTheirKey(): void
    {
        $c = self::config();
        $this->assertFalse(isset($c['diplomacy']['alliances']) || isset($c['diplomacy']['aid']) || isset($c['messages']), 'the switches are not in the config: on by default');
        $on = new ConfigRuleset($c);
        $this->assertSame([true, true, true], [$on->diplomacy()['alliances'], $on->diplomacy()['aid'], $on->messages()['players']]);
        $keys = ['no_alliances' => ['diplomacy', 'alliances'], 'no_aid' => ['diplomacy', 'aid'], 'no_messages' => ['messages', 'players']];
        $state = static fn(array $o): array => [$o['diplomacy']['alliances'] ?? true, $o['diplomacy']['aid'] ?? true, $o['messages']['players'] ?? true];
        $expected = ['no_alliances' => [false, true, true], 'no_aid' => [true, false, true], 'no_messages' => [true, true, false]];
        foreach ($keys as $modifier => [$section, $key]) {
            $out = RoundModifiers::apply($c, [$modifier]);
            $this->assertFalse($out[$section][$key], "$modifier sets $section.$key (the key is made)");
            $this->assertSame($expected[$modifier], $state($out), 'only its own key goes off');
            $this->assertSame([], (new RulesetSchema())->validate($out), "$modifier leaves a good ruleset");
        }
        // all three together, on the ruleset object
        $off = $on->withRoundModifiers(['no_messages', 'no_alliances', 'no_aid']);
        $this->assertSame(['no_alliances', 'no_aid', 'no_messages'], $off->activeRoundModifiers(), 'in the order of the list of choices');
        $this->assertSame([false, false, false], [$off->diplomacy()['alliances'], $off->diplomacy()['aid'], $off->messages()['players']]);
        $this->assertSame(3, $off->diplomacy()['alliance_size'], 'the other diplomacy settings stay');
        // a ruleset with the sections already there keeps their other keys
        $out = RoundModifiers::apply(self::config(['messages' => ['players' => true]]), ['no_messages']);
        $this->assertFalse($out['messages']['players']);
        // the demo, which shows every feature, offers all three
        $demo = RoundModifiers::catalogue(Rulesets::load('hearthvale'));
        foreach (array_keys($keys) as $modifier) {
            $this->assertTrue(isset($demo[$modifier]) && $demo[$modifier]['builtin'], "the demo offers $modifier");
        }
        $quiet = new ConfigRuleset(RoundModifiers::apply(Rulesets::load('hearthvale'), ['no_alliances', 'no_aid', 'no_messages']));
        $this->assertSame([false, false, false], [$quiet->diplomacy()['alliances'], $quiet->diplomacy()['aid'], $quiet->messages()['players']]);
        $this->assertSame(3, $quiet->diplomacy()['alliance_size'], 'the demo\'s other settings stay');
    }

    public function testASwitchThatIsAlreadyOffIsNotOffered(): void
    {
        $c = self::config(['messages' => ['players' => false]]);
        $c['diplomacy']['alliances'] = false;
        $c['diplomacy']['aid'] = false;
        $this->assertSame(['fast', 'slow', 'peaceful', 'no_trade'], array_keys(RoundModifiers::catalogue($c)));
        $this->assertProblem("'no_aid' is not a round modifier", self::problems(fn() => RoundModifiers::choose($c, ['no_aid'])));
        // no treaty that allows aid: nothing for no_aid to switch off
        $noAid = self::config();
        foreach ($noAid['treaties'] as $k => $t) {
            unset($noAid['treaties'][$k]['aid']);
        }
        $this->assertFalse(isset(RoundModifiers::catalogue($noAid)['no_aid']));
        $this->assertTrue(isset(RoundModifiers::catalogue($noAid)['no_alliances']) && isset(RoundModifiers::catalogue($noAid)['no_messages']));
        // a ruleset that wants every empire to write to each other hides the engine's modifier, or words its own
        $hidden = self::config(['round_modifiers' => ['no_messages' => false, 'no_alliances' => false]]);
        $this->assertSame([], (new RulesetSchema())->validate($hidden));
        $this->assertSame(['fast', 'slow', 'peaceful', 'no_trade', 'no_aid'], array_keys(RoundModifiers::catalogue($hidden)));
        // a ruleset's own modifier must still name a value the config has: only the engine's may make a switch
        $own = self::config(['round_modifiers' => ['solo' => ['name' => 'Solo', 'description' => 'No allies.', 'set' => ['diplomacy.alliances' => false]]]]);
        $this->assertProblem('round_modifiers.solo.set.diplomacy.alliances names nothing in the config', (new RulesetSchema())->validate($own));
    }

    public function testARulesetHidesOrOverridesABuiltIn(): void
    {
        $hidden = self::config(['round_modifiers' => ['fast' => false]]);
        $this->assertSame(['slow', 'peaceful', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_keys(RoundModifiers::catalogue($hidden)));
        $this->assertSame([], (new RulesetSchema())->validate($hidden));
        $this->assertProblem("'fast' is not a round modifier", self::problems(fn() => RoundModifiers::choose($hidden, ['fast'])));
        $own = self::config(['round_modifiers' => ['peaceful' => ['name' => 'Truce', 'description' => 'No raids, spells stay.', 'off' => ['attack_types']]]]);
        $this->assertSame(['peaceful', 'fast', 'slow', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_keys(RoundModifiers::catalogue($own)), 'its own first, then the built-ins');
        $this->assertSame(['Truce', false], [RoundModifiers::catalogue($own)['peaceful']['name'], RoundModifiers::catalogue($own)['peaceful']['builtin']]);
        $out = RoundModifiers::apply($own, ['peaceful']);
        $this->assertTrue(isset($out['ops']) && !isset($out['attack_types']), 'its definition wins');
    }

    // ------------------------------------------------------------------ the schema's checks of the section

    public function testTheSchemaChecksTheSection(): void
    {
        $bad = fn(mixed $section): array => (new RulesetSchema())->validate(self::config(['round_modifiers' => $section]));
        $this->assertProblem('round_modifiers must be a list of key => modifier', $bad([['name' => 'x']]));
        $this->assertProblem('round_modifiers.Big is not a short lowercase key', $bad(['Big' => ['name' => 'x', 'description' => 'x', 'off' => ['ops']]]));
        $this->assertProblem('round_modifiers.harvest can be false (hidden) only for a built-in', $bad(['harvest' => false]));
        $this->assertProblem('round_modifiers.harvest must be a list of settings', $bad(['harvest' => 'yes']));
        $this->assertProblem('round_modifiers.harvest.name must be text of 1 to 64 characters', $bad(['harvest' => ['description' => 'x', 'off' => ['ops']]]));
        $this->assertProblem('round_modifiers.harvest.description must be text', $bad(['harvest' => ['name' => 'x', 'description' => str_repeat('x', 301), 'off' => ['ops']]]));
        $this->assertProblem('round_modifiers.harvest must change something', $bad(['harvest' => ['name' => 'x', 'description' => 'x']]));
        $this->assertProblem('round_modifiers.harvest.mods is not one of', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'mods' => []]]));
        $this->assertProblem('round_modifiers.harvest.scale.pace.max_turns must be a factor above 0', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'scale' => ['pace.max_turns' => 0]]]));
        $this->assertProblem('round_modifiers.harvest.set must map config paths to values', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'set' => ['a']]]));
        $this->assertProblem('round_modifiers.harvest.set.key is not a config path a modifier may change', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'set' => ['key' => 'z']]]));
        $this->assertProblem('round_modifiers.harvest.off must be a list of config paths', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'off' => 'ops']]));
        $this->assertProblem('round_modifiers.harvest.modifiers.production.gems is not a known modifier', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'modifiers' => ['production.gems' => 2]]]));
        $this->assertProblem('round_modifiers.harvest.modifiers.income must be a multiplier above 0', $bad(['harvest' => ['name' => 'x', 'description' => 'x', 'modifiers' => ['income' => 0]]]));
        $this->assertSame([], $bad(['harvest' => ['name' => 'Harvest', 'description' => 'More food.', 'modifiers' => ['production.food' => 1.5, '+turns' => 1]], 'slow' => false]));
        $this->assertSame([], $bad(null), 'a ruleset without the section is as before');
        $this->assertThrows(InvalidRulesetException::class, fn() => new ConfigRuleset(self::config(['round_modifiers' => ['harvest' => 'yes']])));
    }

    public function testARoundsConfigIsNotTriedAloneAgain(): void
    {
        $c = self::config(['round_modifiers' => ['dbl' => ['name' => 'Double', 'description' => 'Twice the turns.', 'scale' => ['pace.turns_per_day' => 2, 'pace.max_turns' => 2]]]]);
        $out = RoundModifiers::apply($c, ['dbl']);
        $this->assertSame([], (new RulesetSchema())->validate($out), 'x2 again would still fit, but the applied config is checked as it is');
        $this->assertSame(48, $out['pace']['turns_per_day']);
        $this->assertSame(['dbl'], (new ConfigRuleset($out))->activeRoundModifiers());
    }

    public function testARulesetWithModifiersBuildsTheSameClassAndAModifiedOneStillKnowsTheChoices(): void
    {
        $plain = new ConfigRuleset(self::config());
        $fast = $plain->withRoundModifiers(['fast']);
        $this->assertTrue($fast instanceof ConfigRuleset && $fast !== $plain);
        $this->assertSame([24, 48], [$plain->pace()['turns_per_day'], $fast->pace()['turns_per_day']]);
        $this->assertSame(['fast'], $fast->activeRoundModifiers());
        $this->assertSame(['fast', 'peaceful'], $plain->chooseRoundModifiers(['peaceful', 'fast']));
        $this->assertSame(['fast', 'slow', 'peaceful', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_keys($plain->roundModifiers()));
        // a ruleset a round runs on can still say what a round could be started with, from the package's config
        $this->assertSame(['fast', 'slow', 'peaceful', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'], array_keys($fast->roundModifiers()));
        $this->assertSame(['slow', 'peaceful'], $fast->chooseRoundModifiers(['peaceful', 'slow']));
        $this->assertThrows(InvalidRoundModifiers::class, fn() => $fast->chooseRoundModifiers(['fast', 'slow']));
        $other = $fast->withRoundModifiers(['peaceful']);
        $this->assertSame([['peaceful'], 24], [$other->activeRoundModifiers(), $other->pace()['turns_per_day']], 'a new choice replaces the old');
        $this->assertSame([], $fast->withRoundModifiers([])->activeRoundModifiers());    }

    public function testTheRulesetClassMayRefuseAChoice(): void
    {
        // a ruleset class that checks more than the schema: it needs attacks, which peaceful removes
        $strict = new class (self::config()) extends ConfigRuleset {
            public function __construct(array $config)
            {
                if (empty($config['attack_types'])) {
                    throw new \InvalidArgumentException('this game needs its attack types');
                }
                parent::__construct($config);
            }
        };
        $this->assertSame(['fast'], $strict->chooseRoundModifiers(['fast']), 'a choice the class accepts');
        $problems = self::problems(fn() => $strict->chooseRoundModifiers(['peaceful']));
        $this->assertSame(['this game needs its attack types'], $problems, 'the class refuses peaceful, so it is never chosen');
        $this->assertThrows(InvalidRoundModifiers::class, fn() => $strict->withRoundModifiers(['fast', 'peaceful']));
        $this->assertThrows(InvalidRoundModifiers::class, fn() => ConfigRuleset::build($strict::class,
            RoundModifiers::apply(self::config(), ['peaceful']), ['peaceful']), 'building the class with the modified config');
        $this->assertSame(['peaceful'], (new ConfigRuleset(self::config()))->chooseRoundModifiers(['peaceful']), 'plain config allows it');
    }
}
