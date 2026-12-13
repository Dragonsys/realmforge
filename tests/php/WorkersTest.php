<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\Limits;
use RealmForge\Engine\TickContext;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.3.0 part 2 (docs/ENGINE_PLAN.md): workers and the building queue, on the `test` ruleset
 * (tests/rulesets/test.php).
 *
 * Added here: 4 starting miners, skilled 3 of 5 (a new hire starts at 1, and skill rises 0.5 a day); temples take 3
 * turns to build and barracks 2, with 2 buildings under way at most; a house stands on 1 acre of any land and a farm on 2 acres of
 * plains; a pulled-down farm pays back half its cost, anything else a quarter.
 */
final class WorkersTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['jobs']['miner'] += ['start' => 4, 'skill' => ['start' => 1, 'first_start' => 3, 'max' => 5, 'rise' => 0.5]];
        $c['buildings']['temple']['build_turns'] = 3;
        $c['buildings']['barracks']['build_turns'] = 2;
        $c['buildings']['house']['acres'] = 1;
        $c['buildings']['farm'] += ['acres' => 2, 'land' => 'plains', 'refund' => 0.5];
        $c['construction'] = ['slots' => 2, 'refund' => 0.25];
        return $c;
    }

    private function play(): void
    {
        $this->game = new Game($this->db(), new ConfigRuleset(self::config()), static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    private function load(Empire $e): EmpireState
    {
        return ($this->game->store->load($e->id) ?? throw new \LogicException('gone'))->state;
    }

    private function refusal(string $key, callable $run): void
    {
        try {
            $run();
            $this->fail("expected $key");
        } catch (GameError $e) {
            $this->assertSame($key, $e->key);
        }
    }

    // ------------------------------------------------------------------ the formulas

    public function testNewEmpiresGetTheirStartingWorkers(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = $r->newEmpire(['race' => 'human']);
        $this->assertSame(['miner' => 4], $s->workers);
        $this->assertSame(['miner' => 3.0], $s->skills, 'starting workers have first_start');
        $this->assertSame(1.0, $r->onHire($s, 'miner', 10));
        $this->assertSame(0.0, (new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'))->onHire($s, 'miner', 1));
    }

    public function testSkillScalesAJobsOutput(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState(resources: ['gold' => 1000, 'food' => 5000], population: 100, workers: ['miner' => 5],
            skills: ['miner' => 3.0], race: 'human');
        $this->assertSame(6, $r->tick($s, new TickContext())->state->resource('ore'), '5 miners x 2 ore x 3/5');
        $this->assertSame(10, $r->tick($s->with(['skills' => ['miner' => 5.0]]), new TickContext())->state->resource('ore'));
        $this->assertSame(2, $r->tick($s->with(['skills' => []]), new TickContext())->state->resource('ore'),
            'no skill saved: the job start, 1 of 5');
    }

    public function testTheQueueMovesOnWithTheTicks(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState(resources: ['gold' => 1000, 'food' => 5000], population: 100,
            queue: [['id' => 1, 'building' => 'temple', 'count' => 2, 'left' => 2.0, 'cost' => ['gold' => 1000]]]);
        $once = $r->tick($s, new TickContext());
        $this->assertSame(1.0, $once->state->queue[0]['left']);
        $this->assertSame([], $once->state->buildings);
        $twice = $r->tick($once->state, new TickContext(scale: 0.5));
        $this->assertSame(0.5, $twice->state->queue[0]['left'], 'a part tick moves it on by its share of a turn');
        $done = $r->tick($twice->state, new TickContext(scale: 0.5));
        $this->assertSame([], $done->state->queue);
        $this->assertSame(['temple' => 2], $done->state->buildings);
        $this->assertSame(['building' => 'temple', 'count' => 2], $done->params('constructed'));
    }

    public function testLimitsFitWorkersAndBuildings(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState(population: 30, land: ['plains' => 10, 'hills' => 4], buildings: ['house' => 6, 'farm' => 5],
            workers: ['miner' => 40], skills: ['miner' => 2.0]);
        $this->assertSame(['total' => 16, 'types' => ['plains' => 10]], Limits::used($r, $s));
        $fit = Limits::fit($r, $s);
        $this->assertSame(['miner' => 30], $fit->workers, 'no more workers than people');
        $this->assertSame(['house' => 4, 'farm' => 5], $fit->buildings, 'farms fit the plains, then houses lose 2 acres');
        $this->assertSame(['total' => 0, 'types' => ['plains' => 0, 'hills' => 0]], Limits::free($r, $fit));

        $people = self::config();
        unset($people['population']);
        $this->assertSame(['miner' => 40], Limits::fit(new ConfigRuleset($people), $s)->workers,
            'a ruleset without people keeps its workers');
    }

    public function testRaidsTakeOnlyFreeAcres(): void
    {
        $r = new ConfigRuleset(self::config());
        $attacker = new EmpireState(land: ['plains' => 10]);
        $defender = new EmpireState(land: ['plains' => 100, 'hills' => 20], buildings: ['farm' => 48, 'house' => 10]);
        // free: 120 - 106 = 14 in all; plains 100 - 96 = 4
        $out = $r->battleOutcome('raid', ['won' => true], 0.5, $attacker, $defender);
        $this->assertSame(['plains' => 4, 'hills' => 10], $out['gains']);
        $this->assertSame(['plains' => 96, 'hills' => 10], $out['defender']->land);
    }

    public function testTheSchemaChecksWorkersAndTheQueue(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $problem('jobs.miner.start', function (array &$c): void { $c['jobs']['miner']['start'] = -1; });
        $problem('jobs.miner.skill', function (array &$c): void { $c['jobs']['miner']['skill'] = 3; });
        $problem('jobs.miner.skill.max', function (array &$c): void { $c['jobs']['miner']['skill']['max'] = 0; });
        $problem('jobs.miner.skill.start', function (array &$c): void { $c['jobs']['miner']['skill']['start'] = 6; });
        $problem('jobs.miner.skill.first_start', function (array &$c): void { $c['jobs']['miner']['skill']['first_start'] = 9; });
        $problem('jobs.miner.skill.speed', function (array &$c): void { $c['jobs']['miner']['skill']['speed'] = 1; });
        $problem('buildings.temple.build_turns', function (array &$c): void { $c['buildings']['temple']['build_turns'] = 1.5; });
        $problem('buildings.house.acres', function (array &$c): void { $c['buildings']['house']['acres'] = -1; });
        $problem('buildings.farm.land', function (array &$c): void { $c['buildings']['farm']['land'] = 'swamp'; });
        $problem('buildings.farm.refund', function (array &$c): void { $c['buildings']['farm']['refund'] = 2; });
        $problem('construction.slots', function (array &$c): void { $c['construction']['slots'] = 0; });
        $problem('construction.speed', function (array &$c): void { $c['construction']['speed'] = 2; });
        $problem('construction', function (array &$c): void { $c['construction'] = 4; });
    }

    // ------------------------------------------------------------------ the services

    public function testHiringAndFiring(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->refusal('no_idle', fn() => $this->game->empires->hire($e->id, 'miner', 97));
        $this->refusal('unknown', fn() => $this->game->empires->hire($e->id, 'cook', 1));
        $this->game->empires->hire($e->id, 'miner', 4);
        $s = $this->load($e);
        $this->assertSame(['miner' => 8], $s->workers);
        $this->assertSame(['miner' => 2.0], $s->skills, '4 at 3 and 4 at 1');
        $this->refusal('too_few_workers', fn() => $this->game->empires->fire($e->id, 'miner', 9));
        $this->game->empires->fire($e->id, 'miner', 6);
        $s = $this->load($e);
        $this->assertSame(['miner' => 2], $s->workers);
        $this->assertSame(['miner' => 2.0], $s->skills, 'the rest keep their skill');
        $this->game->empires->fire($e->id, 'miner', 2);
        $this->assertSame([], $this->load($e)->skills);
    }

    public function testWorkersFollowThePeople(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->game->empires->hire($e->id, 'miner', 96);
        $this->game->empires->change($e->id, function (Empire $x): void {
            $x->state = $x->state->with(['population' => 50]);
        });
        $this->assertSame(['miner' => 50], $this->load($e)->workers);
    }

    public function testQueuedBuildingsWaitTheirTurns(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->db()->execute("UPDATE empire_resources SET amount = 5000 WHERE empire_id = :id AND item_key IN ('gold', 'ore')",
            ['id' => $e->id]);
        $this->db()->execute("INSERT INTO empire_resources (empire_id, item_key, amount) VALUES (:id, 'ore', 5000)
            ON DUPLICATE KEY UPDATE amount = 5000", ['id' => $e->id]);
        $this->game->empires->build($e->id, 'house', 1);
        $this->game->empires->build($e->id, 'temple', 1);
        $s = $this->load($e);
        $this->assertSame(['house' => 1], $s->buildings);
        $this->assertSame(['temple' => 1], $s->queued());
        $this->assertSame(4400, $s->resource('gold'), 'paid when it starts');
        $this->refusal('cannot_build', fn() => $this->game->empires->build($e->id, 'barracks', 1)); // a temple under way excludes it
        $this->game->empires->build($e->id, 'temple', 1);
        $this->refusal('slots_full', fn() => $this->game->empires->build($e->id, 'temple', 1));

        $second = $this->load($e)->queue[1]['id'];
        $this->game->empires->cancelBuild($e->id, $second);
        $this->assertSame(4400, $this->load($e)->resource('gold'), 'all of it paid back');
        $this->refusal('not_queued', fn() => $this->game->empires->cancelBuild($e->id, $second));

        $this->game->turns->spend($e->id, null, 2);
        $this->assertSame(['temple' => 1], $this->load($e)->queued());
        $this->game->turns->spend($e->id, null, 1);
        $s = $this->load($e);
        $this->assertSame([], $s->queue);
        $this->assertSame(1, $s->buildings['temple'] ?? 0);
    }

    public function testBuildingsNeedFreeLand(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->db()->execute("UPDATE empire_resources SET amount = 100000 WHERE empire_id = :id AND item_key = 'gold'", ['id' => $e->id]);
        $this->refusal('no_room', fn() => $this->game->empires->build($e->id, 'farm', 26)); // 50 plains
        $this->game->empires->build($e->id, 'farm', 25);
        $this->refusal('no_room', fn() => $this->game->empires->build($e->id, 'house', 11)); // 10 hills left
        $this->game->empires->build($e->id, 'house', 10);
        // losing land loses the buildings on it
        $this->game->empires->change($e->id, function (Empire $x): void {
            $x->state = $x->state->with(['land' => ['plains' => 44, 'hills' => 10]]);
        });
        $this->assertSame(['farm' => 22, 'house' => 10], $this->load($e)->buildings);
    }

    public function testDemolishingPaysBackItsShare(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->game->empires->build($e->id, 'farm', 2);
        $this->game->empires->build($e->id, 'house', 2);
        $this->refusal('too_few_buildings', fn() => $this->game->empires->demolish($e->id, 'farm', 3));
        $this->game->empires->demolish($e->id, 'farm', 1);
        $this->assertSame(1000 - 400 - 200 + 100, $this->load($e)->resource('gold'), 'a farm pays back half');
        $this->game->empires->demolish($e->id, 'house', 2);
        $s = $this->load($e);
        $this->assertSame(500 + 50, $s->resource('gold'), 'a house pays back construction.refund, a quarter');
        $this->assertSame(['farm' => 1], $s->buildings);
    }

    public function testTheDailyRunRaisesSkill(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->game->daily();
        $this->assertSame(['miner' => 3.5], $this->load($e)->skills);
        for ($i = 0; $i < 5; $i++) {
            $this->game->daily();
        }
        $this->assertSame(['miner' => 5.0], $this->load($e)->skills, 'no higher than max');
    }

    public function testTheApiHiresAndShowsTheQueue(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $api = new EmpireApi($this->game);
        $actions = $api->actions();
        ($actions['hire']['run'])($e->userId, ['job' => 'miner', 'count' => 6]);
        ($actions['build']['run'])($e->userId, ['building' => 'barracks', 'count' => 1]);
        $state = $api->state($e->userId)['empire'];
        $this->assertSame(['miner' => 10], $state['workers']);
        $this->assertSame(['miner' => 1.8], $state['skills']);
        $this->assertSame(90, $state['idle']);
        $this->assertSame('barracks', $state['construction'][0]['building']);
        $this->assertSame(60, $state['free_land']['total']);
        ($actions['cancel_build']['run'])($e->userId, ['queue' => $state['construction'][0]['id']]);
        ($actions['fire']['run'])($e->userId, ['job' => 'miner', 'count' => 10]);
        $this->assertSame([], $api->state($e->userId)['empire']['construction']);
    }
}
