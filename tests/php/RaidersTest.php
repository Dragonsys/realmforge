<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Scheduler;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.3.0 part 4, batch 1 (docs/ENGINE_PLAN.md): raider camps, raiding and scouting them, on the `test` ruleset
 * (tests/rulesets/test.php), with dice that always roll 1.
 *
 * Added here: a ridge camp of 4 soldiers holding 500 gold, 50 ore and 20 acres of plains, gaining 2 soldiers and 100
 * gold every 12 hours up to 8 soldiers and 700 gold; a `sack` raid taking half the loot and land (allowed under
 * protection); and a `spy_camp` op that scouts a camp for 10 gold. Batch 2: on half its days the camp strikes with the
 * `raid` battle, at its last raider when it has one, taking a tenth of the target's resources and land, keeping half
 * of that and growing its band by a quarter after a win.
 */
final class RaidersTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private FixedRandom $dice;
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
        $c['raiders'] = ['camps' => ['ridge' => [
            'units' => ['soldier' => 4], 'loot' => ['gold' => 500, 'ore' => 50], 'land' => ['plains' => 20],
            'refill' => ['every' => 12, 'units' => ['soldier' => 2], 'loot' => ['gold' => 100]],
            'cap' => ['units' => ['soldier' => 8], 'loot' => ['gold' => 700, 'ore' => 50]],
            'strike' => ['attack' => 'raid', 'chance' => 0.5, 'share' => 0.1, 'takes' => ['resources', 'land'], 'grudge' => 1,
                'keep' => 0.5, 'grow' => 0.25],
        ]]];
        $c['attack_types']['sack'] = ['target' => 'raiders', 'attackers' => 'all', 'defenders' => 'all', 'takes' => 'loot',
            'share' => 0.5, 'in_protection' => true];
        $c['ops']['spy_camp'] = ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'raiders',
            'effect' => 'reveal', 'cost' => ['gold' => 10]];
        return $c;
    }

    private function play(): void
    {
        $this->dice = new FixedRandom();
        $this->game = new Game($this->db(), new ConfigRuleset(self::config()), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player, bool $protected = false): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        if (!$protected) {
            $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        }
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    /** @return array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>} */
    private function camp(): array
    {
        return $this->game->raiders->camps($this->round)[0];
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    public function testTheSchemaChecksCampsRaidsAndScouts(): void
    {
        $schema = new RulesetSchema();
        $this->assertSame([], $schema->validate(self::config()));
        $problems = static function (callable $change) use ($schema): string {
            $c = self::config();
            $change($c);
            return implode('|', $schema->validate($c));
        };
        $this->assertContains('raiders.camps.ridge.units.spy is not a known key', $problems(function (array &$c): void {
            $c['raiders']['camps']['ridge']['units']['spy'] = 1;
        }));
        $this->assertContains('raiders.camps.ridge.refill.every', $problems(function (array &$c): void {
            unset($c['raiders']['camps']['ridge']['refill']['every']);
        }));
        $this->assertContains('raiders.camps.ridge.loot.silver is not a known key', $problems(function (array &$c): void {
            $c['raiders']['camps']['ridge']['loot']['silver'] = 5;
        }));
        $this->assertContains('raiders must list its camps', $problems(function (array &$c): void {
            $c['raiders'] = ['camps' => []];
        }));
        $this->assertContains('attack_types.sack.takes must be loot', $problems(function (array &$c): void {
            $c['attack_types']['sack']['takes'] = 'land';
        }));
        $this->assertContains('attack_types.sack.travel_minutes is not allowed', $problems(function (array &$c): void {
            $c['attack_types']['sack']['travel_minutes'] = 30;
        }));
        $this->assertContains('attack_types.sack.target can be raiders only in a game with a raiders section',
            $problems(function (array &$c): void {
                unset($c['raiders'], $c['ops']['spy_camp']);
            }));
        $this->assertContains('attack_types.raid.target must be empires or raiders', $problems(function (array &$c): void {
            $c['attack_types']['raid']['target'] = 'everyone';
        }));
        $this->assertContains('ops.spy_camp.effect must be reveal', $problems(function (array &$c): void {
            $c['ops']['spy_camp']['effect'] = 'steal';
        }));
        $this->assertContains('raiders.camps.ridge.strike.attack must name an attack type on empires', $problems(function (array &$c): void {
            $c['raiders']['camps']['ridge']['strike']['attack'] = 'sack';
        }));
        $this->assertContains('raiders.camps.ridge.strike.takes must list resources, land or both', $problems(function (array &$c): void {
            $c['raiders']['camps']['ridge']['strike']['takes'] = ['people'];
        }));
        $this->assertContains('raiders.camps.ridge.strike.chance', $problems(function (array &$c): void {
            $c['raiders']['camps']['ridge']['strike']['chance'] = 2;
        }));
        $this->assertContains('ops.spy_camp.delay_minutes is not allowed', $problems(function (array &$c): void {
            $c['ops']['spy_camp']['delay_minutes'] = 10;
        }));
    }

    public function testCampsAreMadeWithTheRound(): void
    {
        $this->play();
        $camp = $this->camp();
        $this->assertSame('ridge', $camp['key']);
        $this->assertSame(['soldier' => 4], $camp['units']);
        $this->assertSame(['gold' => 500, 'ore' => 50], $camp['loot']);
        $this->assertSame(['plains' => 20], $camp['land']);

        // a round already running gets its camps the first time they're needed
        $this->db()->execute('DELETE FROM raider_camps');
        $this->assertSame('ridge', $this->camp()['key']);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM raider_camps'));
    }

    public function testARaidTakesLootAndLand(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $gold = $a->state->resource('gold');
        $plains = $a->state->land['plains'];
        $report = $this->game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 10]);
        $this->assertTrue($report['won']);
        $this->assertSame(['gold' => 250, 'ore' => 25], $report['gains']);
        $this->assertSame(['plains' => 10], $report['land']);
        $a = $this->reload($a);
        $this->assertTrue($a->state->resource('gold') >= $gold + 250, 'the loot, besides the income of the turns spent');
        $this->assertSame($plains + 10, $a->state->land['plains']);
        $this->assertSame(10 - array_sum($report['attacker_losses']), $a->state->units['soldier'], 'the survivors come home');
        $this->assertSame(48, $a->turns, 'two turns a raid');
        $camp = $this->camp();
        $this->assertSame(['gold' => 250, 'ore' => 25], $camp['loot']);
        $this->assertSame(['plains' => 10], $camp['land']);
        $this->assertSame(4 - array_sum($report['defender_losses']), $camp['units']['soldier']);
        $this->assertSame($a->id, (int)$this->db()->fetchValue('SELECT last_raider_id FROM raider_camps'));

        // the raider now knows the camp as the raid left it
        $known = $this->game->raiders->known($a->id)['ridge'];
        $this->assertSame('raid', $known['source']);
        $this->assertSame($camp['loot'], $known['loot']);
        $this->assertSame(['raid_result'], array_values(array_intersect(
            array_column($this->game->news->forSubject($this->round, $a->id, 20), 'event'), ['raid_result'])));
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'raid' AND public = 1"));

        // a second raid the same day takes half as much again (repeat_gain 0.5): a quarter of what is left
        $again = $this->game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 5]);
        $this->assertSame(1, $again['repeats']);
        $this->assertSame(['gold' => 62, 'ore' => 6], $again['gains']);
    }

    public function testRaidsFollowTheAttackRules(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $raiders = $this->game->raiders;
        $this->refusal('unknown', fn() => $raiders->raid($a->id, 'nowhere', 'sack', ['soldier' => 1]));
        $this->refusal('not_a_raid', fn() => $raiders->raid($a->id, 'ridge', 'raid', ['soldier' => 1]));
        $this->refusal('raid_only', fn() => $this->game->combat->attack($a->id, $b->id, 'sack', ['soldier' => 1]));
        $this->refusal('too_few', fn() => $raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 11]));
        $this->refusal('no_units', fn() => $raiders->raid($a->id, 'ridge', 'sack', []));

        // sack is allowed under protection; a raid type without in_protection is not
        $fresh = $this->newEmpire('cal', true);
        $this->assertTrue($raiders->raid($fresh->id, 'ridge', 'sack', ['soldier' => 1])['type'] === 'sack');
        $c = self::config();
        $c['attack_types']['sack']['in_protection'] = false;
        $c['attack_types']['sack']['daily'] = 2;
        $game = new Game($this->db(), new ConfigRuleset($c), static::$config, $this->clock, new FixedRandom());
        $this->refusal('you_protected', fn() => $game->raiders->raid($fresh->id, 'ridge', 'sack', ['soldier' => 1]));

        // the attack type's daily cap counts raids, and raids count towards max_attacks (5)
        $game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 1]);
        $game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 1]);
        $this->refusal('type_limit', fn() => $game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 1]));
        for ($i = 0; $i < 3; $i++) {
            $this->game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 1]);
        }
        $this->refusal('attack_limit', fn() => $this->game->raiders->raid($a->id, 'ridge', 'sack', ['soldier' => 1]));
        $this->refusal('attack_limit', fn() => $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 1]));
    }

    public function testScoutingShowsACamp(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $raiders = $this->game->raiders;
        $this->refusal('no_agent', fn() => $raiders->scout($a->id, 'spy_camp', 'ridge'));
        $this->game->military->train($a->id, 'spy', 2);
        $gold = $this->reload($a)->state->resource('gold');
        $r = $raiders->scout($a->id, 'spy_camp', 'ridge');
        $this->assertTrue($r['success']);
        $this->assertSame(['camp' => 'ridge', 'units' => ['soldier' => 4], 'loot' => ['gold' => 500, 'ore' => 50],
            'land' => ['plains' => 20]], $r['camp']);
        $this->assertSame($gold - 10, $this->reload($a)->state->resource('gold'));
        $this->assertSame('scout', $raiders->known($a->id)['ridge']['source']);
        $this->assertSame([], $raiders->known($this->newEmpire('bob')->id), 'what one empire sees is its own');

        $this->refusal('not_raiders', fn() => $raiders->scout($a->id, 'scout', 'ridge'));
        $this->refusal('raiders_op', fn() => $this->game->ops->cast($a->id, 'spy_camp', $a->id));
        $this->refusal('unknown', fn() => $raiders->scout($a->id, 'spy_camp', 'nowhere'));
    }

    public function testCampsRefillUpToTheirCap(): void
    {
        $this->play();
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertTrue(in_array('raiders', $scheduler->taskNames(), true));
        $this->assertSame(0, $this->game->raiders->refill($this->round), 'nothing is due yet');
        $this->clock->advance(12 * 3600);
        $this->assertSame(1, $this->game->raiders->refill($this->round));
        $this->assertSame(['soldier' => 6], $this->camp()['units']);
        $this->assertSame(['gold' => 600, 'ore' => 50], $this->camp()['loot']);
        $this->clock->advance(36 * 3600);
        $this->assertSame(1, $this->game->raiders->refill($this->round));
        $this->assertSame(['soldier' => 8], $this->camp()['units'], 'never above the cap');
        $this->assertSame(['gold' => 700, 'ore' => 50], $this->camp()['loot']);
        $this->assertSame(0, $this->game->raiders->refill($this->round), 'three periods were counted at once');

        $plain = self::config();
        unset($plain['raiders']['camps']['ridge']['refill']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, new FixedRandom());
        $scheduler = new Scheduler($this->db());
        $game->schedule($scheduler);
        $this->assertTrue(!in_array('raiders', $scheduler->taskNames(), true), 'no refill, no task');
    }

    public function testTheApiRaidsAndScoutsAndThePurgeClearsCamps(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->game->military->train($e->id, 'spy', 1);
        $api = new EmpireApi($this->game);
        $actions = $api->actions();
        $battle = ($actions['raid']['run'])($e->userId, ['camp' => 'ridge', 'type' => 'sack', 'units' => ['soldier' => 10]])['battle'];
        $this->assertTrue($battle['won']);
        $this->assertSame('ridge', ($actions['scout']['run'])($e->userId, ['op' => 'spy_camp', 'camp' => 'ridge'])['result']['camp']['camp']);
        $raiders = $api->state($e->userId)['raiders'];
        $this->assertSame(['ridge'], $raiders['camps']);
        $this->assertSame('scout', $raiders['known']['ridge']['source']);

        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM raider_camps'));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM raider_battles'));

        $plain = self::config();
        unset($plain['raiders'], $plain['attack_types']['sack'], $plain['ops']['spy_camp']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, new FixedRandom());
        $this->assertTrue(!$game->raiders->enabled());
        $this->refusal('no_raiders', fn() => $game->raiders->raid($e->id, 'ridge', 'sack', []));
    }

    public function testCampsStrikeEmpires(): void
    {
        $this->play();
        $this->newEmpire('cal', true);
        $this->assertSame(0, $this->game->raiders->strike($this->round), 'a roll of 1 misses the chance; and nobody is open');
        $this->dice->queue(0.0);
        $this->assertSame(0, $this->game->raiders->strike($this->round), 'empires under protection are never struck');

        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->db()->execute("UPDATE raider_camps SET units = '{\"soldier\":40}'");
        // the chance roll, then the pick among ann and bob (0: the first)
        $this->dice->queue(0.0, 0.0);
        $this->assertSame(1, $this->game->raiders->strike($this->round));
        $after = $this->reload($a);
        $this->assertSame($a->state->resource('gold') - (int)floor($a->state->resource('gold') * 0.1), $after->state->resource('gold'), 'a tenth of the gold');
        $this->assertSame($a->state->land['plains'] - (int)floor($a->state->land['plains'] * 0.1), $after->state->land['plains']);
        $this->assertTrue($after->state->units['soldier'] < 10, 'the defenders lost some');
        $camp = $this->camp();
        $this->assertSame(500 + (int)floor((int)floor($a->state->resource('gold') * 0.1) * 0.5), $camp['loot']['gold'], 'half the take');
        $this->assertTrue($camp['units']['soldier'] > 40, 'the band grows after a win');
        $events = array_column($this->game->news->forSubject($this->round, $a->id, 20), 'event');
        $this->assertTrue(in_array('camp_struck', $events, true) && in_array('camp_strike', $events, true));
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM raider_battles WHERE kind = 'strike' AND won = 1"));
        $this->assertSame(0, $this->reload($b)->state->resource('gold') - $b->state->resource('gold'), 'bob was spared');

        // a grudge: bob raids the camp, and the next strike goes after bob
        $this->game->raiders->raid($b->id, 'ridge', 'sack', ['soldier' => 1]);
        $this->dice->queue(0.0, 0.0);
        $this->assertSame(1, $this->game->raiders->strike($this->round));
        $this->assertSame($b->id, (int)$this->db()->fetchValue("SELECT empire_id FROM raider_battles WHERE kind = 'strike' ORDER BY battle_id DESC LIMIT 1"));

        // the daily run strikes too
        $this->dice->queue(0.0, 0.9, 0.9);
        $this->game->daily();
        $this->assertSame(3, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM raider_battles WHERE kind = 'strike'"));
    }
}
