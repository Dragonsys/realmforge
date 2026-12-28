<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Rulesets\TurnModel;

/** The ruleset config schema: the test ruleset passes, and each kind of mistake is named by its config path. */
final class RulesetSchemaTest extends TestCase
{
    private static function testConfig(): array
    {
        return require __DIR__ . '/../rulesets/test.php';
    }

    /** The problems with the test ruleset after $change has edited it. */
    private function problems(callable $change): array
    {
        $c = self::testConfig();
        $change($c);
        return (new RulesetSchema())->validate($c);
    }

    private function assertProblem(string $path, callable $change): void
    {
        $problems = $this->problems($change);
        $this->assertTrue($problems !== [], "expected a problem at $path");
        $this->assertContains($path . ' ', implode("\n", $problems) . ' ');
    }

    public function testTheTestRulesetIsValid(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::testConfig()));
    }

    public function testTheShippedRulesetsAreWholeGames(): void
    {
        $all = array_filter(Rulesets::all(), static fn(array $c): bool => $c['family'] === 'empire');
        $this->assertSame(['hearthvale'], array_keys($all), 'the Empire demo (Reedmere is an Orders game, checked by ReedmereRulesetTest)');
        foreach ($all as $key => $config) {
            $this->assertSame([], (new RulesetSchema())->validate($config), $key);
            $this->assertSame($key, EmpireFamily::ruleset($key)->key());
        }
    }

    public function testIdentityProblems(): void
    {
        $this->assertProblem('key', function (array &$c): void { $c['key'] = 'Bad Key'; });
        $this->assertProblem('name', function (array &$c): void { $c['name'] = ' '; });
        $this->assertProblem('turn_model', function (array &$c): void { $c['turn_model'] = 'Hourly'; });
    }

    public function testEachTurnModelNeedsItsOwnPace(): void
    {
        foreach (TurnModel::cases() as $model) {
            $this->assertTrue($model->paceKeys() !== [], $model->value);
        }
        $this->assertProblem('pace.tick_minutes', function (array &$c): void { $c['turn_model'] = 'ContinuousWithActions'; });
        $this->assertProblem('pace.day_minutes', function (array &$c): void { $c['turn_model'] = 'WorldCalendar'; });
        $this->assertProblem('pace.turns_per_day', function (array &$c): void { $c['pace']['turns_per_day'] = 0; });
        $this->assertProblem('pace.max_turns', function (array &$c): void { $c['pace']['max_turns'] = 10; });
        $this->assertProblem('pace', function (array &$c): void { unset($c['pace']); });
    }

    public function testRequiredSections(): void
    {
        $this->assertProblem('resources', function (array &$c): void { unset($c['resources']); });
        $this->assertProblem('land', function (array &$c): void { $c['land'] = 'none'; });
        $this->assertProblem('population.start', function (array &$c): void { unset($c['population']['start']); });
        $this->assertProblem('unrest.levels', function (array &$c): void { $c['unrest']['levels'] = []; });
        $this->assertProblem('score', function (array &$c): void { unset($c['score']); });
    }

    public function testOptionalSectionsMayBeLeftOut(): void
    {
        $this->assertSame([], $this->problems(function (array &$c): void {
            unset($c['buildings'], $c['jobs'], $c['races'], $c['actions'], $c['attack_types'], $c['ops'], $c['treaties'],
                $c['orders'], $c['autoplay'], $c['combat'], $c['market'], $c['trade'], $c['diplomacy'], $c['honours'], $c['daily_prize']);
            $c['units']['archer']['races'] = [];
            $c['score']['buildings'] = [];
        }));
    }

    public function testARulesetWithNoLandUnitsOrBuildingsIsValid(): void
    {
        $bare = require __DIR__ . '/../rulesets/bare.php';
        $this->assertSame([], (new RulesetSchema())->validate($bare), 'the shape of cornerkings and seventh');
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['units'] = [];
            $c['buildings'] = ['house' => $c['buildings']['house']];
            $c['land']['types'] = [];
            unset($c['land']['market'], $c['actions']['explore'], $c['attack_types'], $c['ops'], $c['races']['elf'],
                $c['orders']);
            $c['score'] = ['population' => 1, 'buildings' => ['house' => 5]];
        }), 'empty sections are allowed too');
        $this->assertProblem('family', function (array &$c): void { $c['family'] = 'saga'; });
    }

    public function testARulesetsOwnSectionsAreLeftToItsClass(): void
    {
        $config = self::testConfig();
        $config['region_bonuses'] = ['hills' => ['max_share' => 'anything']];
        $config['baronies_tech'] = 42;
        $this->assertSame([], (new RulesetSchema())->validate($config),
            'unknown top-level sections are not the engine\'s to check');
    }

    public function testCombatAndOpProblems(): void
    {
        $this->assertProblem('units.archer.vs.dragon', function (array &$c): void { $c['units']['archer']['vs'] = ['dragon' => 2]; });
        $this->assertProblem('units.archer.vs.soldier', function (array &$c): void { $c['units']['archer']['vs']['soldier'] = 0; });
        $this->assertProblem('combat.luck', function (array &$c): void { $c['combat']['luck'] = [1.2, 0.8]; });
        $this->assertProblem('combat.morale', function (array &$c): void { $c['combat']['morale'] = [1.0]; });
        $this->assertProblem('combat.rounds', function (array &$c): void { $c['combat']['rounds'] = 0; });
        $this->assertProblem('combat.loss_rate', function (array &$c): void { $c['combat']['loss_rate'] = 0.9; });
        $this->assertProblem('attack_types.raid.travel_minutes', function (array &$c): void { $c['attack_types']['raid']['travel_minutes'] = -1; });
        $this->assertProblem('ops.scout.effect', function (array &$c): void { $c['ops']['scout']['effect'] = 'charm'; });
        $this->assertProblem('ops.pilfer.resource', function (array &$c): void { $c['ops']['pilfer']['resource'] = 'mana'; });
        $this->assertProblem('ops.blight.destroys', function (array &$c): void { $c['ops']['blight']['destroys'] = 'souls'; });
        $this->assertProblem('ops.blight.keys', function (array &$c): void { $c['ops']['blight']['keys'] = ['soldier']; });
        $this->assertProblem('ops.bless.modifiers', function (array &$c): void { unset($c['ops']['bless']['modifiers']); });
        $this->assertProblem('ops.bless.minutes', function (array &$c): void { unset($c['ops']['bless']['minutes']); });
        $this->assertProblem('ops.farm', function (array &$c): void { $c['ops']['farm'] = $c['ops']['scout']; });
        $this->assertProblem('orders.tax', function (array &$c): void { $c['orders']['tax'] = $c['orders']['expedition']; });
    }

    public function testResourceProblems(): void
    {
        $this->assertProblem('resources', function (array &$c): void { unset($c['resources']['gold']['role']); });
        $this->assertProblem('resources.ore.role', function (array &$c): void { $c['resources']['ore']['role'] = 'money'; });
        $this->assertProblem('resources.ore.role', function (array &$c): void { $c['resources']['ore']['role'] = 'gems'; });
        $this->assertProblem('resources.food.decay', function (array &$c): void { $c['resources']['food']['decay'] = 2; });
        $this->assertProblem('resources.gold.start', function (array &$c): void { $c['resources']['gold']['start'] = -1; });
        $this->assertProblem('resources.gold.start', function (array &$c): void { $c['resources']['gold']['start'] = '1000'; });
    }

    public function testPopulationProblems(): void
    {
        $this->assertProblem('population.growth', function (array &$c): void { $c['population']['growth'] = 1.5; });
        $this->assertProblem('population.tax_rate', function (array &$c): void { $c['population']['tax_rate']['default'] = 60; });
        $this->assertProblem('population.tax_rate.max', function (array &$c): void { $c['population']['tax_rate']['max'] = 101; });
        $this->assertProblem('population.start', function (array &$c): void { $c['population']['start'] = 0; });
    }

    public function testCrossReferencesMustExist(): void
    {
        $this->assertProblem('units.soldier.cost.gems', function (array &$c): void { $c['units']['soldier']['cost']['gems'] = 5; });
        $this->assertProblem('buildings.temple.requires', function (array &$c): void { $c['buildings']['temple']['requires'] = ['castle']; });
        $this->assertProblem('buildings.temple.requires', function (array &$c): void { $c['buildings']['temple']['requires'] = ['temple']; });
        $this->assertProblem('buildings.grove.races', function (array &$c): void { $c['buildings']['grove']['races'] = ['orc']; });
        $this->assertProblem('land.types.plains.produces.mana', function (array &$c): void { $c['land']['types']['plains']['produces']['mana'] = 1; });
        $this->assertProblem('races.elf.units', function (array &$c): void { $c['races']['elf']['units'] = ['dragon']; });
        $this->assertProblem('actions.explore.land_type', function (array &$c): void { $c['actions']['explore']['land_type'] = 'sea'; });
        $this->assertProblem('attack_types.volley.attackers', function (array &$c): void { $c['attack_types']['volley']['attackers'] = ['dragon']; });
        $this->assertProblem('ops.scout.agent', function (array &$c): void { $c['ops']['scout']['agent'] = 'soldier2'; });
        $this->assertProblem('score.units.knight', function (array &$c): void { $c['score']['units']['knight'] = 1; });
    }

    public function testModifiers(): void
    {
        $this->assertProblem('races.elf.modifiers.luck', function (array &$c): void { $c['races']['elf']['modifiers']['luck'] = 1.1; });
        $this->assertProblem('races.elf.modifiers.production.mana', function (array &$c): void {
            $c['races']['elf']['modifiers']['production.mana'] = 1.1;
        });
        $this->assertProblem('races.elf.modifiers.growth', function (array &$c): void { $c['races']['elf']['modifiers']['growth'] = 0; });
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['races']['elf']['modifiers']['production.soldier'] = 1.1;   // units can be produced too
            $c['races']['elf']['modifiers']['upkeep.gold'] = 0.9;
        }));
    }

    public function testOtherSections(): void
    {
        $this->assertProblem('units.spy.role', function (array &$c): void { $c['units']['spy']['role'] = 'thief'; });
        $this->assertProblem('attack_types.raid.takes', function (array &$c): void { $c['attack_types']['raid']['takes'] = 'gold'; });
        $this->assertProblem('attack_types.raid.share', function (array &$c): void { $c['attack_types']['raid']['share'] = 1.5; });
        $this->assertProblem('ops.bless.family', function (array &$c): void { $c['ops']['bless']['family'] = 'prayer'; });
        $this->assertProblem('ops.bless.target', function (array &$c): void { $c['ops']['bless']['target'] = 'ally'; });
        $this->assertProblem('treaties.peace.binding_hours', function (array &$c): void { $c['treaties']['peace']['binding_hours'] = -1; });
        $this->assertProblem('treaties.peace.peace', function (array &$c): void { $c['treaties']['peace']['peace'] = 1; });
        $this->assertProblem('treaties.pact.defend', function (array &$c): void { $c['treaties']['pact']['defend'] = 2; });
        $this->assertProblem('treaties.peace.modifiers.luck', function (array &$c): void { $c['treaties']['peace']['modifiers'] = ['luck' => 2]; });
        $this->assertProblem('diplomacy.require_war', function (array &$c): void { $c['diplomacy']['require_war'] = 'yes'; });
        $this->assertProblem('market.gold', function (array &$c): void { $c['market']['gold'] = $c['market']['ore']; });
        $this->assertProblem('market.mithril', function (array &$c): void { $c['market']['mithril'] = $c['market']['ore']; });
        $this->assertProblem('market.food.stock', function (array &$c): void { $c['market']['food']['stock'] = 5000; });
        $this->assertProblem('market.food.sell_share', function (array &$c): void { $c['market']['food']['sell_share'] = 2; });
        $this->assertProblem('honours.loudest', function (array &$c): void { $c['honours']['loudest'] = 'noise'; });
        $this->assertProblem('honours.richest', function (array &$c): void { $c['honours']['richest'] = 'resource.mithril'; });
        $this->assertProblem('daily_prize.top', function (array &$c): void { $c['daily_prize']['top'] = 0; });
        $this->assertProblem('daily_prize.resources.mithril', function (array &$c): void { $c['daily_prize']['resources'] = ['mithril' => 5]; });
        $this->assertProblem('trade.fee', function (array &$c): void { $c['trade']['fee'] = 0.9; });
        $this->assertProblem('trade.max_deals', function (array &$c): void { $c['trade']['max_deals'] = 0; });
        $this->assertProblem('diplomacy.alliance_size', function (array &$c): void { $c['diplomacy']['alliance_size'] = 1; });
        $this->assertProblem('unrest.levels', function (array &$c): void { $c['unrest']['levels'] = ['calm', 'calm']; });
        $this->assertProblem('buildings.grove.max', function (array &$c): void { $c['buildings']['grove']['max'] = 0; });
        $this->assertProblem('units.Spy', function (array &$c): void { $c['units']['Spy'] = []; });
        $this->assertProblem('actions.farm.turns', function (array &$c): void { $c['actions']['farm']['turns'] = 0; });
    }

    public function testNationsSettingsAreChecked(): void
    {
        $full = ['enabled' => true, 'leader_title' => 'president', 'election' => 'vote', 'term_hours' => 168, 'vote_hours' => 24,
            'win' => 'majority', 'tie' => 'networth', 'no_confidence' => 0.5, 'relations' => true];
        $this->assertSame([], $this->problems(function (array &$c) use ($full): void { $c['diplomacy']['nations'] = $full; }), 'all of them');
        $this->assertSame([], $this->problems(function (array &$c): void { $c['diplomacy']['nations'] = []; }), 'none: the defaults');
        $this->assertSame([], $this->problems(function (array &$c) use ($full): void {
            $c['diplomacy']['nations'] = ['term_hours' => null, 'no_confidence' => null, 'leader_title' => null, 'election' => 'founder'] + $full;
        }), 'no term, no motions, no title');
        foreach (['enabled' => 'yes', 'relations' => 1, 'election' => 'dictator', 'win' => 'half', 'tie' => 'coin', 'term_hours' => 0,
            'vote_hours' => 0, 'no_confidence' => 0, 'leader_title' => ''] as $key => $bad) {
            $this->assertProblem("diplomacy.nations.$key", function (array &$c) use ($full, $key, $bad): void {
                $c['diplomacy']['nations'] = [$key => $bad] + $full;
            });
        }
        $this->assertProblem('diplomacy.nations.no_confidence', function (array &$c) use ($full): void {
            $c['diplomacy']['nations'] = ['no_confidence' => 1.5] + $full;
        });
        $this->assertProblem('diplomacy.nations.mayor', function (array &$c) use ($full): void { $c['diplomacy']['nations'] = ['mayor' => true] + $full; });
        $this->assertProblem('diplomacy.nations', function (array &$c): void { $c['diplomacy']['nations'] = ['enabled']; });
        $this->assertProblem('diplomacy.nations', function (array &$c): void { $c['diplomacy']['nations'] = true; });
    }

    public function testGroupAttackSettingsAreChecked(): void
    {
        $full = ['enabled' => true, 'types' => ['raid'], 'window_minutes' => 30, 'min_members' => 2, 'max_members' => 4, 'partners' => true,
            'nations' => false, 'nation_target' => 'each', 'share' => 0.8, 'turns' => 1, 'launch_early' => false, 'cancel' => false];
        $this->assertSame([], $this->problems(function (array &$c) use ($full): void { $c['combat']['group'] = $full; }), 'all of them');
        $this->assertSame([], $this->problems(function (array &$c): void { $c['combat']['group'] = []; }), 'none: the defaults');
        $this->assertSame([], $this->problems(function (array &$c) use ($full): void {
            $c['combat']['group'] = ['max_members' => null, 'turns' => null] + $full;
        }), 'no limit on members, the attack type\'s own turns');
        $this->assertSame([], $this->problems(function (array &$c) use ($full): void {
            $c['diplomacy']['nations'] = ['enabled' => true];
            $c['combat']['group'] = ['nations' => true] + $full;
        }), 'a nation as a target, where there are nations');
        foreach (['enabled' => 'yes', 'partners' => 1, 'launch_early' => 'no', 'cancel' => null, 'window_minutes' => 0, 'min_members' => 1,
            'max_members' => 1, 'turns' => -1, 'share' => 0, 'nation_target' => 'weakest', 'types' => [], 'nations' => 1] as $key => $bad) {
            $this->assertProblem("combat.group.$key", function (array &$c) use ($full, $key, $bad): void {
                $c['combat']['group'] = [$key => $bad] + $full;
            });
        }
        $this->assertProblem('combat.group.share', function (array &$c) use ($full): void { $c['combat']['group'] = ['share' => 1.5] + $full; });
        $this->assertProblem('combat.group.types.0', function (array &$c) use ($full): void { $c['combat']['group'] = ['types' => ['nope']] + $full; });
        $this->assertProblem('combat.group.types.0', function (array &$c) use ($full): void {
            $c['attack_types']['raid']['travel_minutes'] = 30;
            $c['combat']['group'] = $full;
        });
        $this->assertProblem('combat.group.types.0', function (array &$c) use ($full): void {
            $c['attack_types']['raid']['battle'] = false;
            $c['combat']['group'] = $full;
        });
        $this->assertProblem('combat.group.mayor', function (array &$c) use ($full): void { $c['combat']['group'] = ['mayor' => true] + $full; });
        $this->assertProblem('combat.group', function (array &$c): void { $c['combat']['group'] = ['enabled']; });
        $this->assertProblem('combat.group.enabled', function (array &$c) use ($full): void {
            $c['diplomacy']['alliances'] = false;
            $c['combat']['group'] = $full;
        });
        $this->assertProblem('combat.group.nations', function (array &$c) use ($full): void { $c['combat']['group'] = ['nations' => true] + $full; });
    }

    public function testGroupAttacksDefaultToOff(): void
    {
        $r = new \RealmForge\Rulesets\ConfigRuleset(self::testConfig());
        $this->assertSame(['enabled' => false, 'types' => null, 'window_minutes' => 60, 'min_members' => 2, 'max_members' => null, 'partners' => false,
            'nations' => false, 'nation_target' => 'strongest', 'share' => 0.8, 'turns' => null, 'launch_early' => true, 'cancel' => true], $r->groupAttacks());
        $c = self::testConfig();
        $c['combat']['group'] = ['enabled' => true, 'share' => 0.5, 'max_members' => 3];
        $g = (new \RealmForge\Rulesets\ConfigRuleset($c))->groupAttacks();
        $this->assertTrue($g['enabled'] && $g['share'] === 0.5 && $g['max_members'] === 3 && $g['window_minutes'] === 60);
    }

    public function testNationsDefaultToOff(): void
    {
        $r = new \RealmForge\Rulesets\ConfigRuleset(self::testConfig());
        $this->assertSame(['enabled' => false, 'leader_title' => null, 'election' => 'vote', 'term_hours' => 168, 'vote_hours' => 24,
            'win' => 'plurality', 'tie' => 'incumbent', 'no_confidence' => null, 'relations' => true], $r->nations());
        $c = self::testConfig();
        $c['diplomacy']['nations'] = ['enabled' => true, 'term_hours' => null, 'no_confidence' => 0.6, 'leader_title' => ' queen '];
        $n = (new \RealmForge\Rulesets\ConfigRuleset($c))->nations();
        $this->assertTrue($n['enabled'] && $n['term_hours'] === null && $n['no_confidence'] === 0.6 && $n['leader_title'] === 'queen');
    }

    public function testTheSwitchesForAlliancesAidAndMessages(): void
    {
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['diplomacy']['alliances'] = false;
            $c['diplomacy']['aid'] = false;
            $c['messages'] = ['players' => false];
        }), 'true or false is good, with the rest of diplomacy kept');
        $this->assertSame([], $this->problems(function (array &$c): void { $c['messages'] = []; }), 'an empty section is the default');
        $this->assertProblem('diplomacy.alliances', function (array &$c): void { $c['diplomacy']['alliances'] = 'no'; });
        $this->assertProblem('diplomacy.alliances', function (array &$c): void { $c['diplomacy']['alliances'] = 0; });
        $this->assertProblem('diplomacy.aid', function (array &$c): void { $c['diplomacy']['aid'] = 'off'; });
        $this->assertProblem('messages', function (array &$c): void { $c['messages'] = false; });
        $this->assertProblem('messages', function (array &$c): void { $c['messages'] = 'off'; });
        $this->assertProblem('messages.players', function (array &$c): void { $c['messages'] = ['players' => 'no']; });
        $this->assertProblem('messages.players', function (array &$c): void { $c['messages'] = ['players' => null]; });
    }

    public function testLandMarket(): void
    {
        $this->assertSame([], $this->problems(function (array &$c): void { unset($c['land']['market']); }), 'the market is optional');
        $this->assertProblem('land.market', function (array &$c): void { $c['land']['market'] = 'yes'; });
        $this->assertProblem('land.market.price', function (array &$c): void { unset($c['land']['market']['price']); });
        $this->assertProblem('land.market.price', function (array &$c): void { $c['land']['market']['price'] = 0; });
        $this->assertProblem('land.market.max_per_turn', function (array &$c): void { $c['land']['market']['max_per_turn'] = 0; });
        $this->assertProblem('land.market.starter_acres', function (array &$c): void { $c['land']['market']['starter_acres'] = 2.5; });
        $this->assertProblem('land.market.stock', function (array &$c): void { $c['land']['market']['stock'] = 500; });
    }

    public function testTheTestRulesetLoadsButIsNeverListed(): void
    {
        $this->assertFalse(Rulesets::exists('test'), 'the installer never offers it');
        $this->assertSame('Test Realm', Rulesets::load('test')['name']);
        $this->assertSame('test', EmpireFamily::ruleset('test')->key());
        $this->assertThrows(\RuntimeException::class, fn() => Rulesets::load('nope'));
    }

    public function testEveryProblemIsReported(): void
    {
        $problems = $this->problems(function (array &$c): void {
            $c['name'] = '';
            $c['units']['soldier']['attack'] = -1;
            $c['resources']['food']['decay'] = 3;
        });
        $this->assertCount(3, $problems, implode("\n", $problems));
    }

    // ------------------------------------------------------------------ the daily clock and turn ranges

    public function testTheClockSectionIsChecked(): void
    {
        $this->assertProblem('pace.clock', function (array &$c): void { $c['pace']['clock'] = 'daily'; });
        $this->assertProblem('pace.clock.bogus', function (array &$c): void { $c['pace']['clock'] = ['bogus' => 1]; });
        $this->assertProblem('pace.clock.refill_hour', function (array &$c): void { $c['pace']['clock'] = ['refill_hour' => 24]; });
        $this->assertProblem('pace.clock.bank', function (array &$c): void { $c['pace']['clock'] = ['bank' => 'no']; });
        $this->assertProblem('pace.clock.tick', function (array &$c): void { $c['pace']['clock'] = ['tick' => 0]; });
        $this->assertProblem('pace.clock.unit', function (array &$c): void { $c['pace']['clock'] = ['unit' => 'hours']; });
        $this->assertProblem('pace.clock.shows_from', function (array &$c): void {
            $c['pace']['clock'] = ['unit' => 'minutes', 'shows_from' => 1440];
        });
        $this->assertProblem('pace.clock.shows_from', function (array &$c): void { $c['pace']['clock'] = ['shows_from' => 600]; });
        $this->assertSame([], $this->problems(function (array &$c): void { $c['pace']['clock'] = []; }), 'every setting is optional');
    }

    public function testTheDefeatSectionIsChecked(): void
    {
        $ok = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'out', 'reason' => 'no_land']], 'rankings' => false,
            'abdicate' => 'dead', 'idle_days' => 30, 'idle_action' => 'delete',
            'restart' => ['allowed' => true, 'max' => 2, 'cooldown_hours' => 6, 'keeps' => ['gold' => 0.25], 'protection' => false]];
        $this->assertSame([], $this->problems(function (array &$c) use ($ok): void { $c['defeat'] = $ok; }));
        $this->assertSame([], $this->problems(function (array &$c): void { $c['defeat'] = []; }), 'every setting is optional');
        $bad = [
            'defeat' => 'yes',
            'defeat.bogus' => ['bogus' => 1],
            'defeat.when' => ['when' => 'land'],
            'defeat.when.0' => ['when' => ['land']],
            'defeat.when.0.measure' => ['when' => [['measure' => 'acres', 'at_most' => 0]]],
            'defeat.when.0.measure ' => ['when' => [['measure' => 'resource.mana', 'at_most' => 0]]],
            'defeat.when.0.at_most' => ['when' => [['measure' => 'land']]],
            'defeat.when.0.state' => ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'gone']]],
            'defeat.when.0.reason' => ['when' => [['measure' => 'land', 'at_most' => 0, 'reason' => 'No Land']]],
            'defeat.rankings' => ['rankings' => 'no'],
            'defeat.abdicate' => ['abdicate' => 'yes'],
            'defeat.idle_days' => ['idle_days' => 0],
            'defeat.idle_action' => ['idle_action' => 'dead'],
            'defeat.restart' => ['restart' => 'yes'],
            'defeat.restart.allowed' => ['restart' => ['allowed' => 'yes']],
            'defeat.restart.max' => ['restart' => ['max' => 0]],
            'defeat.restart.cooldown_hours' => ['restart' => ['cooldown_hours' => -1]],
            'defeat.restart.keeps.mana' => ['restart' => ['keeps' => ['mana' => 0.5]]],
            'defeat.restart.keeps.gold' => ['restart' => ['keeps' => ['gold' => 1.5]]],
            'defeat.restart.protection' => ['restart' => ['protection' => 'no']],
        ];
        foreach ($bad as $path => $section) {
            $path = trim($path);
            $this->assertProblem($path, function (array &$c) use ($section): void { $c['defeat'] = $section; });
        }
        $this->assertProblem('ruleset_actions.redeem.on_out', function (array &$c): void {
            $c['ruleset_actions'] = ['redeem' => ['params' => [], 'on_out' => true]];
        });
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['ruleset_actions'] = ['redeem' => ['params' => ['target'], 'on_out' => true, 'in_protection' => true]];
        }));
    }

    public function testAClockBelongsToDailyTurnsOnly(): void
    {
        $this->assertProblem('pace.clock', function (array &$c): void {
            $c['turn_model'] = 'WorldCalendar';
            $c['pace'] = ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0, 'clock' => []];
        });
    }

    public function testAClockThatKeepsNothingNeedsAFullDayAsItsCap(): void
    {
        $this->assertProblem('pace.max_turns', function (array &$c): void { $c['pace']['clock'] = ['bank' => false]; });
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['pace']['clock'] = ['bank' => false];
            $c['pace']['max_turns'] = 24;
        }));
    }

    public function testAClockWithoutATickNeedsTheNightlyRunAndNoFocusActions(): void
    {
        $clockless = static function (array &$c): void {
            $c['pace']['clock'] = ['tick' => false];
            $c['nightly'] = ['hour' => 3];
        };
        $this->assertProblem('actions', $clockless);
        $this->assertSame([], $this->problems(function (array &$c) use ($clockless): void {
            $clockless($c);
            unset($c['actions'], $c['autoplay']);
        }));
        $this->assertProblem('pace.clock.tick', function (array &$c): void {
            $c['pace']['clock'] = ['tick' => false];
            unset($c['actions'], $c['autoplay'], $c['nightly']);
        });
    }

    public function testTurnCostsMayBeRanges(): void
    {
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['attack_types']['raid']['turns'] = [1, 3];
            $c['ops']['pilfer']['turns'] = [0, 2];
            $c['ops']['scout']['turns'] = 1;
        }));
        foreach ([[3, 1], [1], [1, 2, 3], ['a', 'b'], [-1, 2], 'two'] as $bad) {
            $this->assertProblem('attack_types.raid.turns', function (array &$c) use ($bad): void {
                $c['attack_types']['raid']['turns'] = $bad;
            });
            $this->assertProblem('ops.pilfer.turns', function (array &$c) use ($bad): void { $c['ops']['pilfer']['turns'] = $bad; });
        }
    }

    public function testACostNobodyCouldEverPayIsRefused(): void
    {
        $this->assertProblem('attack_types.raid.turns', function (array &$c): void { $c['attack_types']['raid']['turns'] = 101; });
        $this->assertProblem('attack_types.raid.turns', function (array &$c): void { $c['attack_types']['raid']['turns'] = [101, 120]; });
        $this->assertProblem('ops.pilfer.turns', function (array &$c): void { $c['ops']['pilfer']['turns'] = [150, 200]; });
        $this->assertProblem('combat.turns', function (array &$c): void { $c['combat']['turns'] = 101; });
        $this->assertProblem('actions.farm.turns', function (array &$c): void { $c['actions']['farm']['turns'] = 101; });
        $this->assertSame([], $this->problems(function (array &$c): void {
            $c['attack_types']['raid']['turns'] = [50, 100];
        }), 'a range that can be paid at its lowest');
        $this->assertProblem('ops.scout.turns', function (array &$c): void {
            $c['pace']['clock'] = ['bank' => false];
            $c['pace']['max_turns'] = 24;
            $c['ops']['scout']['turns'] = 25;
        });
    }
}
