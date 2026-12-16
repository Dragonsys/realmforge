<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\SystemRandom;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\World;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\TurnModel;

/**
 * The generic config-driven ruleset, run on the test ruleset (tests/rulesets/test.php). Each tick test works the
 * numbers out by hand in its comments.
 */
final class ConfigRulesetTest extends TestCase
{
    private ConfigRuleset $r;

    public function setUp(): void
    {
        $this->r = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
    }

    private function human(): EmpireState
    {
        return $this->r->newEmpire(['race' => 'human']);
    }

    public function testIdentityAndLists(): void
    {
        $this->assertSame('test', $this->r->key());
        $this->assertSame(TurnModel::DailyTurns, $this->r->turnModel());
        $this->assertSame(24, $this->r->pace()['turns_per_day']);
        $this->assertSame(['calm', 'uneasy', 'angry', 'revolt'], $this->r->unrestLevels());
        $this->assertSame('gold', $this->r->resourceWithRole('money'));
        $this->assertSame('food', $this->r->resourceWithRole('food'));
        $this->assertNull($this->r->resourceWithRole('mana'));
        $this->assertSame(['race' => ['human', 'elf', 'dwarf']], $this->r->newEmpireChoices());
    }

    public function testAnInvalidConfigIsRefusedWithEveryProblem(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['units']['soldier']['cost']['gems'] = 5;
        $c['population']['growth'] = 2;
        $e = $this->assertThrows(InvalidRulesetException::class, fn() => new ConfigRuleset($c));
        $this->assertContains('units.soldier.cost.gems', $e->getMessage());
        $this->assertContains('population.growth', $e->getMessage());
        $this->assertCount(2, $e->problems);
    }

    public function testNewEmpire(): void
    {
        $s = $this->human();
        $this->assertSame(['gold' => 1000, 'food' => 500, 'ore' => 0], $s->resources);
        $this->assertSame(100, $s->population);
        $this->assertSame(['plains' => 50, 'hills' => 10], $s->land);
        $this->assertSame([], $s->buildings);
        $this->assertSame(['soldier' => 10], $s->units);
        $this->assertSame('human', $s->race);
        $this->assertSame('calm', $s->unrest);
        $this->assertSame(20, $s->taxRate);
        $this->assertSame(60, $s->totalLand());
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->r->newEmpire([]));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->r->newEmpire(['race' => 'orc']));
    }

    public function testEmpireStateWith(): void
    {
        $s = $this->human();
        $t = $s->with(['population' => 5]);
        $this->assertSame(100, $s->population, 'the original is unchanged');
        $this->assertSame(5, $t->population);
        $this->assertSame($s->land, $t->land);
        $this->assertThrows(\InvalidArgumentException::class, fn() => $s->with(['gems' => 1]));
    }

    public function testAPlainTick(): void
    {
        $report = $this->r->tick($this->human(), new TickContext());
        $s = $report->state;
        // produce: plains 50 x 2 = 100 food, hills 10 x 1 = 10 ore
        $this->assertSame(['target' => 'food', 'amount' => 100], $report->params('produced'));
        // tax: 100 people x 1 x 20% = 20 gold; upkeep: 10 hills + 10 soldiers = 20 gold
        $this->assertSame(['amount' => 20, 'resource' => 'gold'], $report->params('taxes'));
        $this->assertSame(1000, $s->resource('gold'));
        // food: 500 + 100 - (100 people + 10 soldiers x 0.5) = 495, then 10% decay (49.5 rounds to 50) = 445
        $this->assertSame(['amount' => 105], $report->params('fed'));
        $this->assertSame(['resource' => 'food', 'amount' => 50], $report->params('decay'));
        $this->assertSame(445, $s->resource('food'));
        $this->assertSame(10, $s->resource('ore'));
        // growth: capacity 50 x 2 + 10 x 1 = 110; 100 x 10% = 10, capped at the room left (10)
        $this->assertSame(['change' => 10, 'capacity' => 110], $report->params('population'));
        $this->assertSame(110, $s->population);
        $this->assertSame('calm', $s->unrest);
        $this->assertFalse($report->has('famine'));
    }

    public function testGrowthStopsAtCapacityAndOvercrowdingShrinks(): void
    {
        $s = $this->human()->with(['population' => 110]);
        $this->assertFalse($this->r->tick($s, new TickContext())->has('population'));
        // 150 people for 110 places: half the 40 extra leave
        $report = $this->r->tick($this->human()->with(['population' => 150, 'resources' => ['gold' => 1000, 'food' => 5000, 'ore' => 0]]), new TickContext());
        $this->assertSame(['change' => -20, 'capacity' => 110], $report->params('population'));
        $this->assertSame(130, $report->state->population);
    }

    public function testFocusActions(): void
    {
        // farm: food production x 1.5 = 150
        $report = $this->r->tick($this->human(), new TickContext(action: 'farm'));
        $this->assertSame(['target' => 'food', 'amount' => 150], $report->params('produced'));
        // tax: income x 2 = 40
        $report = $this->r->tick($this->human(), new TickContext(action: 'tax'));
        $this->assertSame(['amount' => 40, 'resource' => 'gold'], $report->params('taxes'));
        // explore: 5 acres of plains, which then also produce and house
        $report = $this->r->tick($this->human(), new TickContext(action: 'explore'));
        $this->assertSame(['acres' => 5, 'land_type' => 'plains'], $report->params('explored'));
        $this->assertSame(55, $report->state->land['plains']);
        $this->assertSame(['target' => 'food', 'amount' => 110], $report->params('produced'));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->r->tick($this->human(), new TickContext(action: 'dance')));
    }

    public function testRaceModifiersMultiplyWithActions(): void
    {
        $elf = $this->r->newEmpire(['race' => 'elf']);
        // elf food production x 1.2, farming x 1.5: 100 x 1.8 = 180
        $report = $this->r->tick($elf, new TickContext(action: 'farm'));
        $this->assertSame(['target' => 'food', 'amount' => 180], $report->params('produced'));
        // elves eat half: (100 + 5) x 0.5 = 52.5, rounded up to 53
        $this->assertSame(['amount' => 53], $report->params('fed'));
        $this->assertSame(1.8, round($this->r->modifier($elf, 'production.food', 'farm'), 9));
        $this->assertSame(1.0, $this->r->modifier($elf, 'attack'));
        // dwarves dig twice the ore and grow at half speed: 100 x 10% x 0.5 = 5
        $report = $this->r->tick($this->r->newEmpire(['race' => 'dwarf']), new TickContext());
        $this->assertSame(20, $report->state->resource('ore'));
        $this->assertSame(105, $report->state->population);
    }

    public function testBuildingsProduceHouseAndModify(): void
    {
        $s = $this->human()->with(['buildings' => ['house' => 2, 'farm' => 1, 'temple' => 1, 'barracks' => 1]]);
        $this->assertSame(130, $this->r->capacity($s));
        $report = $this->r->tick($s, new TickContext());
        // food 100 from plains + 10 from the farm; one soldier from the barracks
        $this->assertSame(110, $report->params('produced')['amount']);
        $this->assertSame(11, $report->state->units['soldier']);
        // the temple's growth x 1.5: 100 x 10% x 1.5 = 15
        $this->assertSame(115, $report->state->population);
        // upkeep (after the barracks trained one): 10 hills + 11 soldiers + 2 for the farm = 23; tax 20
        $this->assertSame(997, $report->state->resource('gold'));
    }

    public function testWorkersProduceAndEarnWages(): void
    {
        $s = $this->human()->with(['workers' => ['miner' => 5]]);
        $report = $this->r->tick($s, new TickContext());
        $this->assertSame(20, $report->state->resource('ore'), '10 from hills + 5 miners x 2');
        $this->assertSame(995, $report->state->resource('gold'), '1000 + 20 tax - 20 upkeep - 5 wages');
    }

    public function testFamine(): void
    {
        // no plains, so no food is grown: 100 people need 100 food and there are 50
        $s = $this->human()->with(['land' => ['hills' => 10], 'units' => [],
            'resources' => ['gold' => 1000, 'food' => 50, 'ore' => 0]]);
        $report = $this->r->tick($s, new TickContext());
        // half the food was missing, so half the 20% starvation loss: 10 people
        $this->assertSame(['short' => 50, 'lost' => 10], $report->params('famine'));
        $this->assertSame(0, $report->state->resource('food'));
        // then 90 people for 10 places: 40 leave
        $this->assertSame(50, $report->state->population);
        $this->assertSame('uneasy', $report->state->unrest);
        $this->assertSame(['level' => 'uneasy'], $report->params('unrest_worse'));
    }

    public function testUnpaidUpkeepAndUnrest(): void
    {
        $broke = ['gold' => 0, 'food' => 0, 'ore' => 0];
        $s = $this->human()->with(['resources' => $broke, 'taxRate' => 0, 'land' => ['hills' => 10]]);
        $report = $this->r->tick($s, new TickContext());
        // 20 gold due (hills and soldiers), none to pay with; hungry too: two levels worse
        $this->assertSame(['resource' => 'gold', 'short' => 20], $report->params('unpaid'));
        $this->assertSame('angry', $report->state->unrest);
        // already at the worst level it stays there
        $report = $this->r->tick($s->with(['unrest' => 'revolt']), new TickContext());
        $this->assertSame('revolt', $report->state->unrest);
        $this->assertFalse($report->has('unrest_worse'));
        // a good turn calms one level
        $report = $this->r->tick($this->human()->with(['unrest' => 'angry']), new TickContext());
        $this->assertSame('uneasy', $report->state->unrest);
        $this->assertSame(['level' => 'uneasy'], $report->params('unrest_better'));
    }

    public function testScaleShrinksEveryPerTurnAmount(): void
    {
        $report = $this->r->tick($this->human(), new TickContext(scale: 0.5));
        $s = $report->state;
        // produce 50 food, 5 ore; tax 10, upkeep 10; eat 52.5 -> 53; decay 5% of 497 = 24.85 -> 25; grow 5
        $this->assertSame(1000, $s->resource('gold'));
        $this->assertSame(5, $s->resource('ore'));
        $this->assertSame(472, $s->resource('food'));
        $this->assertSame(105, $s->population);
    }

    public function testBuildingRules(): void
    {
        $s = $this->human();
        $this->assertNull($this->r->cannotBuild($s, 'house'));
        $this->assertSame('requires', $this->r->cannotBuild($s, 'temple'));
        $this->assertNull($this->r->cannotBuild($s->with(['buildings' => ['house' => 1]]), 'temple'));
        $this->assertSame('excluded', $this->r->cannotBuild($s->with(['buildings' => ['house' => 1, 'barracks' => 1]]), 'temple'));
        $this->assertSame('race', $this->r->cannotBuild($s, 'grove'));
        $elf = $this->r->newEmpire(['race' => 'elf']);
        $this->assertNull($this->r->cannotBuild($elf, 'grove'));
        $this->assertSame('max', $this->r->cannotBuild($elf->with(['buildings' => ['grove' => 1]]), 'grove'));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->r->cannotBuild($s, 'castle'));
        $this->assertTrue($this->r->mayTrain($s, 'soldier'));
        $this->assertFalse($this->r->mayTrain($s, 'archer'));
        $this->assertTrue($this->r->mayTrain($elf, 'archer'));
    }

    public function testScore(): void
    {
        // 60 acres x 10 + 100 people + 10 soldiers x 2
        $this->assertSame(720, $this->r->score($this->human()));
        $this->assertSame(730, $this->r->score($this->human()->with(['buildings' => ['house' => 2]])));
        $daily = fn(array $scores): array => $this->r->daily(new World(), array_map(
            fn(int $score): array => ['state' => $this->human(), 'score' => $score, 'name' => 'x'], $scores), new SystemRandom());
        $this->assertSame([], $daily([]));
        $this->assertSame([2, 3], array_column($daily([1 => 50, 2 => 720, 3 => 720]), 'empire'), 'top two, ties to the older');
        $this->assertSame(['gold' => 100], $daily([1 => 720])[0]['resources']);
    }

    public function testARulesetWithNoLandUnitsOrBuildingsTicks(): void
    {
        $r = new ConfigRuleset(require __DIR__ . '/../rulesets/bare.php');
        $this->assertSame([], $r->landTypes());
        $this->assertSame([], $r->units());
        $this->assertSame([], $r->buildings());
        $this->assertSame([], $r->newEmpireChoices(), 'no races to choose from');
        $this->assertSame('empire', $r->family());
        $s = $r->newEmpire([]);
        $this->assertSame([], $s->land);
        $this->assertSame(0, $s->totalLand());
        $this->assertSame(200, $r->capacity($s));
        $report = $r->tick($s, new TickContext());
        $this->assertTrue($report->state->resources['gold'] > 1000, 'taxes come in');
        $this->assertTrue($report->state->resources['food'] < 500, 'people eat');
        $this->assertTrue($report->state->population > 100, 'people move into the free housing');
        $this->assertSame($report->state->population, $r->score($report->state));
    }
}
