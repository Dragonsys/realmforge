<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Engine 0.2.0 part 1 (docs/ENGINE_PLAN.md): the dice on TickContext, the landOutput() hook, meters, paid focus
 * actions, bonuses that add, the wage, decay and price modifiers, daily limits per empire, optional population and
 * unrest, units that can't be bought or have a cap, and releasing land.
 *
 * The ruleset is the made-up `test` ruleset (tests/rulesets/test.php) with these settings added:
 *
 * - meters: morale (starts at 50, drifts 2 a tick toward 60, -10 in a hungry tick) and support (starts at 70), which
 *   sets the unrest level: 60 and up calm, 40 uneasy, 20 angry, below that revolt;
 * - a `rally` focus action: 1 turn and 100 gold a use, +5 morale, and for an hour x1.5 income and +1 op a day;
 * - bonuses: humans +1 attack a day, houses +2, dwarves +2 turns a day; dwarves pay twice the price for food;
 * - elves pay half wages; a granary stops food from spoiling;
 * - golems: never trained, at most 3, made 2 a tick by a workshop; plains may be released;
 * - a cap of 1 op a day across all ops, scouting exempt.
 */
final class RulesetHooksTest extends DbTestCase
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
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['meters'] = [
            'morale' => ['start' => 50, 'toward' => 60, 'drift' => 2, 'hungry' => -10],
            'support' => ['start' => 70],
        ];
        $c['unrest']['meter'] = 'support';
        $c['unrest']['thresholds'] = [60, 40, 20];
        $c['actions']['rally'] = ['turns' => 1, 'cost' => ['gold' => 100], 'meters' => ['morale' => 5],
            'effects' => [['modifier' => 'income', 'value' => 1.5, 'minutes' => 60], ['modifier' => '+ops', 'value' => 1, 'minutes' => 60]]];
        $c['races']['human']['modifiers'] = ['+attacks' => 1];
        $c['races']['dwarf']['modifiers'] += ['+turns' => 2, 'price.food' => 2];
        $c['races']['elf']['modifiers'] += ['wage' => 0.5];
        $c['buildings']['house']['modifiers'] = ['+attacks' => 2];
        $c['buildings']['granary'] = ['cost' => ['gold' => 100], 'modifiers' => ['decay.food' => 0]];
        $c['buildings']['workshop'] = ['cost' => ['gold' => 100], 'produces' => ['golem' => 2]];
        $c['units']['golem'] = ['cost' => ['gold' => 10], 'attack' => 1, 'defence' => 1, 'buyable' => false, 'max' => 3];
        $c['land']['types']['plains']['release'] = true;
        $c['op_limits'] = ['per_day' => 1, 'exempt' => ['scout']];
        return $c;
    }

    /** A config without people and unrest, the shape of cornerkings. @return array<string,mixed> */
    private static function noPeople(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        unset($c['population'], $c['unrest'], $c['combat']['morale']);
        return $c;
    }

    private function play(array $config): void
    {
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player, string $race = 'human'): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => $race]);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    // ------------------------------------------------------------------ the tick

    public function testTheDiceAndTheOutputHookReachTheTick(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            public function landOutput(EmpireState $state, string $landType, array $produces, TickContext $context): array
            {
                return $landType === 'plains' ? ['food' => $produces['food'] * $context->random->between(0, 2)] : $produces;
            }
        };
        $s = $r->newEmpire(['race' => 'human']);
        $this->assertSame(100, (new ConfigRuleset(self::config()))->tick($s, new TickContext())->params('produced')['amount'],
            '50 plains x 2 food');
        $this->assertSame(200, $r->tick($s, new TickContext(random: new FixedRandom([], 2.0)))->params('produced')['amount']);
        $this->assertSame(50, $r->tick($s, new TickContext(random: new FixedRandom([], 0.5)))->params('produced')['amount']);
    }

    public function testMetersDriftMoveAndSetTheUnrestLevel(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = $r->newEmpire(['race' => 'human']);
        $this->assertSame(['morale' => 50.0, 'support' => 70.0], $s->meters);
        $plain = $r->tick($s, new TickContext());
        $this->assertSame(52.0, $plain->state->meter('morale'), 'drifts 2 toward 60');
        $this->assertSame(70.0, $plain->state->meter('support'), 'no drift');
        $this->assertSame(['meter' => 'morale', 'change' => 2.0, 'value' => 52.0], $plain->params('meter'));
        $this->assertSame(57.0, $r->tick($s, new TickContext('rally'))->state->meter('morale'), '+5 for the rally, +2 drift');
        $this->assertSame(42.0, $r->tick($s->with(['resources' => ['food' => 0] + $s->resources]), new TickContext())
            ->state->meter('morale'), '-10 hungry, +2 drift');
        $this->assertSame(100.0, $r->tick($s->with(['meters' => ['morale' => 99.0, 'support' => 70.0]]), new TickContext('rally'))
            ->state->meter('morale'), 'kept at its max');
        $this->assertSame(59.5, $r->tick($s->with(['meters' => ['morale' => 59.0, 'support' => 70.0]]), new TickContext(scale: 0.25))
            ->state->meter('morale'), 'a quarter tick drifts a quarter as far');
        $this->assertSame(60.0, $r->tick($s->with(['meters' => ['morale' => 59.5, 'support' => 70.0]]), new TickContext())
            ->state->meter('morale'), 'drift stops at its target');

        $angry = $r->tick($s->with(['meters' => ['morale' => 50.0, 'support' => 30.0]]), new TickContext());
        $this->assertSame('angry', $angry->state->unrest, 'support 30: angry');
        $this->assertTrue($angry->has('unrest_worse'));
        $this->assertSame('revolt', $r->tick($s->with(['meters' => ['support' => 5.0]]), new TickContext())->state->unrest);
        $this->assertSame('calm', $r->tick($s->with(['unrest' => 'revolt']), new TickContext())->state->unrest,
            'back to calm at once: the meter decides');
    }

    public function testBonusesAddUpWhileModifiersMultiply(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = $r->newEmpire(['race' => 'human']);
        $this->assertSame(1.0, $r->bonus($s, '+attacks'));
        $this->assertSame(3.0, $r->bonus($s->with(['buildings' => ['house' => 4]]), '+attacks'), 'the race and a house type');
        $this->assertSame(1.5, $r->bonus($s->with(['effects' => ['+attacks' => 0.5]]), '+attacks'));
        $this->assertSame(0.0, $r->bonus($s, '+books'), 'no source: 0');
        $this->assertSame(1.0, $r->modifier($s, 'income'), 'bonuses leave the multipliers alone');
    }

    public function testWagesAndDecayFollowTheirModifiers(): void
    {
        $r = new ConfigRuleset(self::config());
        $miners = ['workers' => ['miner' => 10]];
        $upkeep = static fn(EmpireState $s): int => $r->tick($s, new TickContext())->params('upkeep')['amount'];
        // 10 hills + 10 soldiers + 10 miners at 1 gold each; elves pay their miners half
        $this->assertSame(30, $upkeep($r->newEmpire(['race' => 'human'])->with($miners)));
        $this->assertSame(25, $upkeep($r->newEmpire(['race' => 'elf'])->with($miners)));

        $s = $r->newEmpire(['race' => 'human']);
        $this->assertTrue($r->tick($s, new TickContext())->has('decay'), 'a tenth of the food spoils');
        $this->assertFalse($r->tick($s->with(['buildings' => ['granary' => 1]]), new TickContext())->has('decay'), 'not with a granary');
    }

    public function testAUnitsCapHoldsAgainstProduction(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = $r->newEmpire(['race' => 'human'])->with(['buildings' => ['workshop' => 1], 'units' => ['golem' => 2]]);
        $once = $r->tick($s, new TickContext())->state;
        $this->assertSame(3, $once->units['golem'], 'two made, one kept');
        $this->assertSame(3, $r->tick($once, new TickContext())->state->units['golem']);
    }

    public function testPeopleAndUnrestMayBeLeftOut(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::noPeople()));
        $r = new ConfigRuleset(self::noPeople());
        $this->assertSame([], $r->population());
        $this->assertSame([], $r->unrestLevels());
        $this->assertSame([], $r->combat()['morale']);
        $s = $r->newEmpire(['race' => 'human']);
        $this->assertSame(0, $s->population);
        $this->assertSame('', $s->unrest);
        $report = $r->tick($s, new TickContext());
        foreach (['taxes', 'fed', 'famine', 'population', 'unrest_better', 'unrest_worse'] as $event) {
            $this->assertFalse($report->has($event), $event);
        }
        $this->assertTrue($report->has('produced'), 'land still produces');
        $this->assertSame('', $report->state->unrest);
    }

    public function testTheSchemaChecksTheNewSettings(): void
    {
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem('meters.morale', function (array &$c): void { $c['meters']['morale']['min'] = 100; });
        $problem('meters.morale.start', function (array &$c): void { $c['meters']['morale']['start'] = 120; });
        $problem('meters.morale.drift', function (array &$c): void { $c['meters']['morale']['drift'] = -1; });
        $problem('unrest.meter', function (array &$c): void { $c['unrest']['meter'] = 'luck'; });
        $problem('unrest.thresholds', function (array &$c): void { $c['unrest']['thresholds'] = [60, 40]; });
        $problem('unrest.thresholds', function (array &$c): void { $c['unrest']['thresholds'] = [20, 40, 60]; });
        $problem('actions.rally.cost.gems', function (array &$c): void { $c['actions']['rally']['cost'] = ['gems' => 1]; });
        $problem('actions.rally.meters.luck', function (array &$c): void { $c['actions']['rally']['meters'] = ['luck' => 1]; });
        $problem('actions.rally.effects.0.charm', function (array &$c): void { $c['actions']['rally']['effects'][0]['modifier'] = 'charm'; });
        $problem('actions.rally.effects.1.minutes', function (array &$c): void { unset($c['actions']['rally']['effects'][1]['minutes']); });
        $problem('races.human.modifiers.+attacks', function (array &$c): void { $c['races']['human']['modifiers']['+attacks'] = 'one'; });
        $problem('races.human.modifiers.income', function (array &$c): void { $c['races']['human']['modifiers']['income'] = 0; });
        $problem('races.human.modifiers.price.gems', function (array &$c): void { $c['races']['human']['modifiers']['price.gems'] = 2; });
        $problem('units.golem.buyable', function (array &$c): void { $c['units']['golem']['buyable'] = 'no'; });
        $problem('units.golem.max', function (array &$c): void { $c['units']['golem']['max'] = 0; });
        $problem('military.buy', function (array &$c): void { $c['military'] = ['buy' => 0]; });
        $problem('op_limits.per_day', function (array &$c): void { $c['op_limits']['per_day'] = 0; });
        $problem('op_limits.exempt', function (array &$c): void { $c['op_limits']['exempt'] = ['teleport']; });
        $problem('land.types.plains.release', function (array &$c): void { $c['land']['types']['plains']['release'] = 1; });
    }

    // ------------------------------------------------------------------ in play

    public function testMetersAreKeptAndShown(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $this->assertSame(['morale' => 50.0, 'support' => 70.0], $a->state->meters);
        $this->game->turns->spend($a->id, null, 3);
        $this->assertSame(56.0, $this->reload($a)->state->meter('morale'));
        $this->db()->execute("UPDATE empire_meters SET amount = 57.25 WHERE item_key = 'morale'");
        $this->assertSame(57.25, $this->reload($a)->state->meter('morale'), 'fractions are kept');
        $state = (new EmpireApi($this->game))->state($a->userId);
        $this->assertSame(['morale' => 57.25, 'support' => 70.0], $state['empire']['meters']);
    }

    public function testAFocusActionCanCostResourcesAndSetTimedEffects(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $events = $this->game->turns->spend($a->id, 'rally', 2);
        $a = $this->reload($a);
        $this->assertSame(48, $a->turns);
        $this->assertSame(['income' => 2.25, '+ops' => 2.0], $a->state->effects, 'two uses: x1.5 x1.5, +1 +1');
        $this->assertSame(4, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM empire_effects WHERE source = 'action:rally'"));
        $this->assertSame(self::T0 + 3600, (int)$this->db()->fetchValue('SELECT MAX(expires_at) FROM empire_effects'));
        // gold: 1000 - 2 x 100; taxes 100 people x 20%, then 110 people x 20% x 1.5 (the first use's effect is on by
        // the second tick); upkeep 20 twice
        $this->assertSame(1000 - 200 + 20 + 33 - 40, $a->state->resource('gold'));
        $this->assertSame(60.0, $a->state->meter('morale'), '50 + 5 + 2 = 57, then 57 + 5 = 62, which drifts back down to 60');
        $this->assertTrue(in_array('meter', array_column($events, 'event'), true));

        $this->db()->execute("UPDATE empire_resources SET amount = 150 WHERE item_key = 'gold'");
        $this->refusal('not_enough', fn() => $this->game->turns->spend($a->id, 'rally', 2));
        $after = $this->reload($a);
        $this->assertSame(150, $after->state->resource('gold'), 'nothing of a refused spend is kept');
        $this->assertSame(48, $after->turns);
    }

    public function testEachEmpireHasItsOwnDailyCaps(): void
    {
        $this->play(self::config());
        $human = $this->newEmpire('alice');
        $dwarf = $this->newEmpire('bob', 'dwarf');
        $this->assertSame(6, $this->game->combat->maxAttacks($human), '5 and the race\'s +1');
        $this->assertSame(5, $this->game->combat->maxAttacks($dwarf));
        $this->assertSame(1, $this->game->ops->maxOps($dwarf));

        $this->db()->execute("INSERT INTO empire_units (empire_id, item_key, amount) VALUES (:e, 'mage', 5)", ['e' => $dwarf->id]);
        $this->game->ops->cast($dwarf->id, 'bless');
        $this->refusal('ops_limit', fn() => $this->game->ops->cast($dwarf->id, 'bless'));

        $this->game->turns->spend($human->id, 'rally', 1);
        $this->assertSame(2, $this->game->ops->maxOps($this->reload($human)), 'the rally\'s +1 op for an hour');

        // +turns: saved with the empire, handed out by the daily run, kept to the cap
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT turn_bonus FROM empires WHERE empire_id = :e', ['e' => $dwarf->id]));
        $before = $this->reload($human)->turns;
        $dwarfBefore = $this->reload($dwarf)->turns;
        $this->game->daily();
        $this->assertSame($dwarfBefore + 2, $this->reload($dwarf)->turns);
        $this->assertSame($before, $this->reload($human)->turns);
        $this->db()->execute('UPDATE empires SET turns = 99 WHERE empire_id = :e', ['e' => $dwarf->id]);
        $this->game->daily();
        $this->assertSame(100, $this->reload($dwarf)->turns);
    }

    public function testSomeUnitsCannotBeTrained(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $this->refusal('not_buyable', fn() => $this->game->military->train($a->id, 'golem', 1));
        $this->assertFalse($this->game->military->buyable('golem'));
        $this->assertTrue($this->game->military->buyable('soldier'));

        $c = self::config();
        $c['units']['soldier']['max'] = 12;
        $c['military'] = ['buy' => false];
        $this->setUp();
        $this->play($c);
        $b = $this->newEmpire('bob');
        $this->refusal('not_buyable', fn() => $this->game->military->train($b->id, 'soldier', 1));

        unset($c['military']);
        $this->setUp();
        $this->play($c);
        $d = $this->newEmpire('dora');
        $this->game->military->train($d->id, 'soldier', 2);
        $this->refusal('unit_max', fn() => $this->game->military->train($d->id, 'soldier', 1));
        $this->assertSame(12, $this->reload($d)->state->units['soldier']);
    }

    public function testLandCanBeReleased(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $this->game->land->release($a->id, 'plains', 10);
        $this->assertSame(40, $this->reload($a)->state->land['plains']);
        $this->refusal('not_releasable', fn() => $this->game->land->release($a->id, 'hills', 1));
        $this->refusal('too_little_land', fn() => $this->game->land->release($a->id, 'plains', 41));
        $this->refusal('unknown', fn() => $this->game->land->release($a->id, 'swamp', 1));
        $this->assertTrue($this->game->land->releasable());
        $this->assertTrue(isset((new EmpireApi($this->game))->actions()['release_land']));
    }

    public function testWorldMarketPricesFollowTheBuyersModifier(): void
    {
        $this->play(self::config());
        $human = $this->game->market->prices($this->newEmpire('alice'))['food']['buy'];
        $dwarf = $this->game->market->prices($this->newEmpire('bob', 'dwarf'))['food']['buy'];
        $this->assertTrue($dwarf >= 2 * $human - 1 && $dwarf <= 2 * $human, "dwarves pay double: $human, $dwarf");
    }

    public function testAGameWithoutPeopleHasNoTaxRate(): void
    {
        $this->play(self::noPeople());
        $a = $this->newEmpire('alice');
        $this->refusal('no_tax', fn() => $this->game->empires->setTaxRate($a->id, 10));
        $this->game->turns->spend($a->id, 'farm', 2);
        $this->assertSame(0, $this->reload($a)->state->population);
    }
}
