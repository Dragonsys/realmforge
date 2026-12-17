<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\MapSpec;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RoundModifiers;
use RealmForge\Rulesets\RulesetSchema;

/**
 * The map's rules (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 4, #70) that need no database: what the `rules` of a `map` section may
 * hold and how it is normalized (MapSpec), what the ruleset schema refuses, and how a round modifier changes the rules. A
 * ruleset with no `rules` key has rules that do nothing.
 */
final class MapRulesTest extends TestCase
{
    /** @param array<string,mixed> $rules @return array<string,mixed> */
    private static function section(array $rules = []): array
    {
        return ['kind' => 'hex', 'width' => 5, 'height' => 4, 'rules' => $rules];
    }

    /** @return list<string> the problems of a section, as "path message" */
    private static function problems(array $rules, ?array $types = ['raid', 'volley'], ?array $ops = ['scout']): array
    {
        return array_map(static fn(array $p): string => $p[0] . ' ' . $p[1], MapSpec::problems(self::section($rules), $types, $ops));
    }

    // ------------------------------------------------------------------ the section

    public function testRulesAreOptionalAndTheDefaultsDoNothing(): void
    {
        $none = MapSpec::normalize(['kind' => 'hex', 'width' => 5, 'height' => 4]);
        $empty = MapSpec::normalize(self::section());
        $this->assertSame($none['rules'], $empty['rules'], 'no rules key and an empty one are the same');
        $this->assertSame([
            'attack' => ['max_distance' => null, 'adjacent_only' => false, 'range' => []],
            'op' => ['max_distance' => null, 'adjacent_only' => null, 'range' => []],
            'travel' => ['minutes_per_step' => 0],
            'fog' => ['mode' => 'none', 'radius' => null],
        ], $none['rules']);
        $this->assertSame([], self::problems([]));
    }

    public function testAGoodRulesSectionIsAcceptedAndNormalized(): void
    {
        $rules = ['attack' => ['max_distance' => 4, 'adjacent_only' => false, 'range' => ['raid' => 2, 'volley' => 'adjacent']],
            'op' => ['max_distance' => 9, 'range' => ['scout' => 'any']],
            'travel' => ['minutes_per_step' => 5],
            'fog' => ['mode' => 'explored', 'radius' => 2]];
        $this->assertSame([], self::problems($rules));
        $n = MapSpec::normalize(self::section($rules))['rules'];
        $this->assertSame([4, false, ['raid' => ['max' => 2, 'adjacent' => false], 'volley' => ['max' => null, 'adjacent' => true]]],
            [$n['attack']['max_distance'], $n['attack']['adjacent_only'], $n['attack']['range']]);
        $this->assertSame([9, null, ['scout' => ['max' => null, 'adjacent' => false]]], [$n['op']['max_distance'], $n['op']['adjacent_only'], $n['op']['range']]);
        $this->assertSame([5, 'explored', 2], [$n['travel']['minutes_per_step'], $n['fog']['mode'], $n['fog']['radius']]);
        $this->assertSame([], self::problems(['attack' => ['range' => ['bogus' => 1]]], null, null), 'with no keys to check against, a range is not checked');
        $this->assertSame([], self::problems(['fog' => ['mode' => 'none']]));
        $this->assertSame([], self::problems(['attack' => ['max_distance' => 0]]), 'zero reaches only the same place');
    }

    public function testBadRulesAreRefused(): void
    {
        $cases = [
            [['reach' => []], 'map.rules.reach is not a map rule (attack, op, travel, fog)'],
            [['attack' => 3], 'map.rules.attack must be a list of settings'],
            [['attack' => ['distance' => 3]], 'map.rules.attack.distance is not a setting here (max_distance, adjacent_only, range)'],
            [['attack' => ['max_distance' => -1]], 'map.rules.attack.max_distance must be a whole number from 0 to 10000'],
            [['attack' => ['max_distance' => 2.5]], 'map.rules.attack.max_distance must be a whole number'],
            [['op' => ['max_distance' => 'far']], 'map.rules.op.max_distance must be a whole number'],
            [['attack' => ['adjacent_only' => 1]], 'map.rules.attack.adjacent_only must be true or false'],
            [['attack' => ['range' => ['raid', 'volley']]], 'map.rules.attack.range must be a list of attack type => range'],
            [['attack' => ['range' => ['bogus' => 2]]], "map.rules.attack.range.bogus is not one of this ruleset's attack types"],
            [['op' => ['range' => ['raid' => 2]]], "map.rules.op.range.raid is not one of this ruleset's ops"],
            [['attack' => ['range' => ['raid' => 'near']]], 'map.rules.attack.range.raid must be a distance'],
            [['attack' => ['range' => ['raid' => -3]]], 'map.rules.attack.range.raid must be a distance'],
            [['travel' => ['minutes_per_step' => 'slow']], 'map.rules.travel.minutes_per_step must be a whole number of minutes from 0 to 1440'],
            [['travel' => ['minutes_per_step' => 2000]], 'map.rules.travel.minutes_per_step must be a whole number of minutes'],
            [['travel' => ['cost' => 1]], 'map.rules.travel.cost is not a setting here (minutes_per_step)'],
            [['fog' => ['mode' => 'dense']], 'map.rules.fog.mode must be one of none, radius, explored'],
            [['fog' => ['mode' => 'radius']], 'map.rules.fog.radius is needed with the mode radius'],
            [['fog' => ['mode' => 'explored']], 'map.rules.fog.radius is needed with the mode explored'],
            [['fog' => ['mode' => 'radius', 'radius' => -1]], 'map.rules.fog.radius must be a whole number from 0 to 10000'],
            [['fog' => ['mode' => 'none', 'radius' => 2]], 'map.rules.fog.radius is for the modes radius and explored'],
            [['fog' => ['range' => 2]], 'map.rules.fog.range is not a setting here (mode, radius)'],
        ];
        foreach ($cases as [$rules, $expected]) {
            $this->assertContains($expected, implode("\n", self::problems($rules)), json_encode($rules) . ' is refused');
        }
        $list = array_map(static fn(array $p): string => $p[0] . ' ' . $p[1], MapSpec::problems(['kind' => 'grid', 'width' => 2, 'height' => 2, 'rules' => ['attack']]));
        $this->assertContains('map.rules must be a list of settings (attack, op, travel, fog)', implode("\n", $list));
        $this->assertNull(MapSpec::normalize(self::section(['fog' => ['mode' => 'radius']])), 'a section the schema refuses is no map');
    }

    public function testTheSchemaChecksRangesAgainstTheRulesetsOwnTypesAndOps(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['map'] = self::section(['attack' => ['max_distance' => 3, 'range' => ['raid' => 2]], 'op' => ['range' => ['scout' => 1]],
            'fog' => ['mode' => 'radius', 'radius' => 2]]);
        $this->assertSame([], (new RulesetSchema())->validate($c));
        $this->assertSame(2, (new ConfigRuleset($c))->map()['rules']['attack']['range']['raid']['max']);
        $c['map'] = self::section(['attack' => ['range' => ['siege' => 2]], 'op' => ['range' => ['summon' => 1]]]);
        $text = implode("\n", (new RulesetSchema())->validate($c));
        $this->assertContains("map.rules.attack.range.siege is not one of this ruleset's attack types", $text);
        $this->assertContains("map.rules.op.range.summon is not one of this ruleset's ops", $text);
        $c['map'] = self::section(['fog' => ['mode' => 'radius']]);
        $this->assertContains('map.rules.fog.radius is needed with the mode radius', implode("\n", (new RulesetSchema())->validate($c)));
        $this->assertThrows(InvalidRulesetException::class, fn() => new ConfigRuleset($c));
    }

    // ------------------------------------------------------------------ round modifiers

    /** @return array<string,mixed> the test ruleset with a map and rules, and the round modifiers named */
    private static function withModifiers(array $modifiers): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['map'] = self::section(['attack' => ['max_distance' => 4, 'range' => ['raid' => 2]], 'op' => ['range' => ['scout' => 6]],
            'travel' => ['minutes_per_step' => 4], 'fog' => ['mode' => 'radius', 'radius' => 3]]);
        $c['round_modifiers'] = $modifiers;
        return $c;
    }

    public function testARoundModifierMayChangeTheMapRules(): void
    {
        $c = self::withModifiers([
            'short_arms' => ['name' => 'Short arms', 'description' => 'Attacks reach one step, and sight one.', 'set' => ['map.rules.attack.max_distance' => 1, 'map.rules.fog.radius' => 1]],
            'slow_roads' => ['name' => 'Slow roads', 'description' => 'Travel takes longer and sight is longer.', 'scale' => ['map.rules.travel.minutes_per_step' => 2.5, 'map.rules.fog.radius' => 2]],
            'clear_sky' => ['name' => 'Clear sky', 'description' => 'No fog.', 'off' => ['map.rules.fog']],
        ]);
        $this->assertSame([], (new RulesetSchema())->validate($c));
        $rules = static fn(array $applied): array => (new ConfigRuleset($applied))->map()['rules'];
        $short = $rules(RoundModifiers::apply($c, ['short_arms']));
        $this->assertSame([1, 'radius', 1], [$short['attack']['max_distance'], $short['fog']['mode'], $short['fog']['radius']]);
        $this->assertSame(2, $short['attack']['range']['raid']['max'], 'what it does not touch stays');
        $slow = $rules(RoundModifiers::apply($c, ['slow_roads']));
        $this->assertSame([10, 6], [$slow['travel']['minutes_per_step'], $slow['fog']['radius']], 'a number is scaled and stays whole');
        $clear = $rules(RoundModifiers::apply($c, ['clear_sky']));
        $this->assertSame(['none', null], [$clear['fog']['mode'], $clear['fog']['radius']], 'taking the fog away leaves none');
        $both = $rules(RoundModifiers::apply($c, ['short_arms', 'slow_roads']));
        $this->assertSame([1, 2, 10], [$both['attack']['max_distance'], $both['fog']['radius'], $both['travel']['minutes_per_step']]);
    }

    public function testARoundModifierThatBreaksTheRulesIsRefused(): void
    {
        $c = self::withModifiers(['dense' => ['name' => 'Dense', 'description' => 'A thick fog.', 'set' => ['map.rules.fog.mode' => 'thick']]]);
        $e = $this->assertThrows(\RealmForge\Rulesets\InvalidRoundModifiers::class, fn() => RoundModifiers::apply($c, ['dense']));
        $this->assertContains('map.rules.fog.mode must be one of none, radius, explored', implode("\n", $e->problems));
    }

    public function testPeacefulTakesTheRangesOfRemovedAttacksAndOpsAway(): void
    {
        $c = self::withModifiers([]);
        $applied = RoundModifiers::apply($c, ['peaceful']);
        $rules = (new ConfigRuleset($applied))->map()['rules'];
        $this->assertSame([], $rules['attack']['range'], 'the range of an attack type that is gone goes with it');
        $this->assertSame([], $rules['op']['range']);
        $this->assertSame(4, $rules['attack']['max_distance'], 'the general limits stay');
        $this->assertSame(3, $rules['fog']['radius']);
    }
}
