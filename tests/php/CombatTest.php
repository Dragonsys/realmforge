<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Random;
use RealmForge\Engine\Battle;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Combat, covert ops and magic on the `test` ruleset (tests/rulesets/test.php), against a real database, with dice
 * that give known numbers (FixedRandom: 1.0 unless told otherwise).
 *
 * A new human empire has 10 soldiers (attack 2, defence 1), 50 plains and 10 hills, 1000 gold and 500 food, and is
 * protected for its first 20 turns; the tests lift that by marking 20 turns used. Battles have 3 rounds at a 5% loss
 * rate; a raid takes 10% of the land, halved for each repeat that day.
 *
 * Soldier against soldier with even dice, 10 against 10: attack 20 a round against defence 10, 9, 8 (the defender
 * loses 0.05 x 20/10 = 10%, then 11%, then 12.5%, one soldier each round, while the attacker loses 2.5% or less of
 * 10, which rounds to none). Attack 60 beats defence 27.
 */
final class CombatTest extends DbTestCase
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

    private function play(ConfigRuleset $ruleset): void
    {
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, $this->dice);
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

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return list<string> the empire's own news events, oldest first */
    private function events(Empire $e): array
    {
        return array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
    }

    /** @param array<string,mixed> $changes */
    private static function ruleset(array $changes = []): ConfigRuleset
    {
        return new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', $changes));
    }

    private function battle(?Random $dice = null): Battle
    {
        return new Battle(self::ruleset(), $dice ?? new FixedRandom());
    }

    private static function army(array $units, string $unrest = 'calm'): EmpireState
    {
        return new EmpireState(units: $units, race: 'human', unrest: $unrest, land: ['plains' => 50]);
    }

    // ------------------------------------------------------------------ the battle maths

    public function testABattleWorkedOutByHand(): void
    {
        $r = $this->battle()->fight(self::army([]), ['soldier' => 10], self::army(['soldier' => 10]), 'raid');
        $this->assertTrue($r['won']);
        $this->assertSame(3, $r['rounds']);
        $this->assertSame(60.0, $r['attack']);
        $this->assertSame(27.0, $r['defence']);
        $this->assertSame([], $r['attacker_losses']);
        $this->assertSame(['soldier' => 3], $r['defender_losses']);
    }

    public function testTheDiceMoveEachSidesPower(): void
    {
        // round 1 rolls 1.2 for the attack and 0.8 for the defence, then even: 24 + 20 + 20 against 8 + 8 + 7
        $r = $this->battle(new FixedRandom([1.2, 0.8]))->fight(self::army([]), ['soldier' => 10], self::army(['soldier' => 10]), 'raid');
        $this->assertSame(64.0, $r['attack']);
        $this->assertSame(23.0, $r['defence']);
        $this->assertSame(['soldier' => 4], $r['defender_losses']);
    }

    public function testMoraleWeakensAnUnrulySide(): void
    {
        // in revolt (0.7): defence 7, then 6.3 and 5.6 as a soldier falls each round
        $r = $this->battle()->fight(self::army([]), ['soldier' => 10], self::army(['soldier' => 10], 'revolt'), 'raid');
        $this->assertSame(18.9, $r['defence']);
    }

    public function testTheMatrixWeighsUnitsAgainstWhatTheyFace(): void
    {
        $b = $this->battle();
        $this->assertSame(12.0, $b->power(['archer' => 10], ['soldier' => 10], 'attack'), 'archers fight soldiers at 1.2');
        $this->assertSame(20.0, $b->power(['soldier' => 10], ['archer' => 10], 'attack'), 'soldiers name no multiplier');
        $this->assertSame(11.0, $b->power(['archer' => 10], ['soldier' => 5, 'archer' => 5], 'attack'), 'averaged over a mixed side');
        $this->assertSame(10.0, $b->power(['archer' => 10], [], 'attack'), 'nothing to face: 1');
    }

    public function testOnlyAllowedMilitaryUnitsFight(): void
    {
        $b = $this->battle();
        $this->assertSame(['soldier' => 5], $b->fighters(['soldier' => 5, 'spy' => 3, 'mage' => 1], 'all'));
        $this->assertSame(['archer' => 2], $b->fighters(['soldier' => 5, 'archer' => 2], ['archer']));
        $r = $b->fight(self::army([]), ['soldier' => 5], self::army(['spy' => 50]), 'raid');
        $this->assertTrue($r['won'], 'spies do not defend');
        $this->assertSame(0, $r['rounds']);
    }

    public function testNoUnitTypeDominatesTheTestMatrix(): void
    {
        $dice = new SeededRandom(20261210);
        $b = new Battle(self::ruleset(), $dice);
        $cost = ['soldier' => 50, 'archer' => 60];
        $wins = ['soldier' => 0, 'archer' => 0];
        $fights = ['soldier' => 0, 'archer' => 0];
        for ($i = 0; $i < 1000; $i++) {
            [$att, $def] = $i % 2 === 0 ? ['soldier', 'archer'] : ['archer', 'soldier'];
            $sent = [$att => intdiv((int)$dice->between(600, 1200), $cost[$att])];
            $home = [$def => intdiv((int)$dice->between(600, 1200), $cost[$def])];
            $won = $b->fight(self::army([]), $sent, self::army($home), 'raid')['won'];
            $wins[$won ? $att : $def]++;
            $fights[$att]++;
            $fights[$def]++;
        }
        foreach ($wins as $unit => $n) {
            $share = $n / $fights[$unit];
            $this->assertTrue($share > 0.35 && $share < 0.65, sprintf('%s won %.0f%% of its battles', $unit, $share * 100));
        }
    }

    // ------------------------------------------------------------------ attacks

    public function testTheDefenderIsSentANotice(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $m = $this->game->messages;
        $notices = function () use ($m, $d): array {
            $t = $m->threads($d->userId)[0] ?? null;
            return $t === null || !$t['notices'] ? [] : array_column($m->thread($d->userId, $t['thread_id'])['messages'], 'body');
        };
        $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertSame(1, $m->unread($d->userId), 'a new notice');
        $this->assertSame(['Aliceria attacked you with a Raid and broke through. You lost 3 Soldier; they took 1 Hills, 5 Plains.'],
            $notices());

        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]);
        $this->assertTrue($report !== null && !$report['won']);
        $this->assertSame('Aliceria attacked you with a Raid, and your defences held. You lost nothing.', $notices()[1]);
    }

    public function testAnAttackIsFoughtAtOnceAndTakesLand(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertTrue($report !== null && $report['won']);
        $this->assertSame(['hills' => 1, 'plains' => 5], $report['gains']);

        $a = $this->reload($a);
        $d = $this->reload($d);
        $this->assertSame(48, $a->turns, 'two turns');
        $this->assertSame(22, $a->turnsUsed, 'each running a tick');
        $this->assertSame(10, $a->state->units['soldier'], 'no losses, all home');
        $this->assertSame(['hills' => 11, 'plains' => 55], $a->state->land);
        $this->assertSame(7, $d->state->units['soldier']);
        $this->assertSame(['hills' => 9, 'plains' => 45], $d->state->land);
        $this->assertTrue(in_array('attacked', $this->events($d), true));
        $this->assertSame('battle', $this->game->news->feed($this->round)[0]['event'], 'public news');
    }

    // ------------------------------------------------------------------ the ruleset's battle hooks

    public function testARulesetCanScaleAnAttacksPower(): void
    {
        // A guerrilla-style ruleset: the attack grows with the defender's army, here x(1 + soldiers / 10) = x2.
        $ruleset = new class (require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public function attackPower(string $type, float $power, EmpireState $attacker, EmpireState $defender): float
            {
                return $power * (1 + ($defender->units['soldier'] ?? 0) / 10);
            }
        };
        $r = (new Battle($ruleset, new FixedRandom()))->fight(self::army([]), ['soldier' => 10], self::army(['soldier' => 10]), 'raid');
        // 40 a round against defence 10, 8, 6 (the defender loses 20%, 25%, then a third: two soldiers each round)
        $this->assertSame(120.0, $r['attack'], 'twice the 60 of an ordinary raid');
        $this->assertSame(24.0, $r['defence']);
        $this->assertSame(['soldier' => 6], $r['defender_losses']);
    }

    public function testARulesetCanDestroyRatherThanTakeAndSetEffects(): void
    {
        // A nuclear-style ruleset: a won strike destroys a fifth of every land type and half the people, the attacker
        // gains nothing and pays with sanctions on its income; the target's growth suffers for longer.
        $ruleset = new class (require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
            {
                if (!$battle['won']) {
                    return parent::battleOutcome($type, $battle, $share, $attacker, $defender);
                }
                $land = $defender->land;
                $destroyed = [];
                foreach ($land as $k => $acres) {
                    $destroyed[$k] = intdiv($acres, 5);
                    $land[$k] -= $destroyed[$k];
                }
                $people = intdiv($defender->population, 2);
                return ['attacker' => $attacker, 'gains' => [],
                    'defender' => $defender->with(['land' => $land, 'population' => $defender->population - $people]),
                    'destroyed' => $destroyed + ['population' => $people],
                    'effects' => [
                        ['side' => 'attacker', 'modifier' => 'income', 'value' => 0.5, 'minutes' => 60],
                        ['side' => 'defender', 'modifier' => 'growth', 'value' => 0.8, 'minutes' => 120],
                    ]];
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $people = $d->state->population;
        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertTrue($report !== null && $report['won']);
        $this->assertSame([], $report['gains']);
        $this->assertSame(['hills' => 2, 'plains' => 10, 'population' => intdiv($people, 2)], $report['destroyed']);
        $this->assertSame([
            ['side' => 'attacker', 'modifier' => 'income', 'value' => 0.5, 'until' => self::T0 + 3600],
            ['side' => 'defender', 'modifier' => 'growth', 'value' => 0.8, 'until' => self::T0 + 7200],
        ], $report['effects']);

        $a = $this->reload($a);
        $d = $this->reload($d);
        $this->assertSame(['hills' => 10, 'plains' => 50], $a->state->land, 'the attacker gained nothing');
        $this->assertSame(['hills' => 8, 'plains' => 40], $d->state->land);
        $this->assertSame($people - intdiv($people, 2), $d->state->population);
        $this->assertSame(0.5, $a->state->effects['income'] ?? null, 'the sanctions are live');
        $this->assertSame(0.8, $d->state->effects['growth'] ?? null);
        $this->assertSame(2, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM empire_effects WHERE source = 'attack:raid'"));
        $this->assertTrue(in_array('attack_destroyed', $this->events($d), true), 'the target hears what was destroyed');

        $this->clock->advance(3601);
        $this->assertSame([], $this->reload($a)->state->effects, 'the sanctions end after their hour');
    }

    public function testTheDefaultOutcomeTakesOnAWinAndDestroysBuildings(): void
    {
        $ruleset = self::ruleset(['attack_types' => [
            'raid' => ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'land', 'share' => 0.1],
            'burn' => ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'buildings', 'share' => 0.5],
        ]]);
        $att = new EmpireState(land: ['plains' => 10]);
        $def = new EmpireState(land: ['plains' => 50], buildings: ['farm' => 4]);
        $won = ['won' => true, 'rounds' => 1, 'attack' => 1.0, 'defence' => 0.0, 'attacker_losses' => [],
            'defender_losses' => [], 'defenders' => []];

        $lost = $ruleset->battleOutcome('raid', ['won' => false] + $won, 0.1, $att, $def);
        $this->assertSame([$att, $def, [], [], []], [$lost['attacker'], $lost['defender'], $lost['gains'], $lost['destroyed'], $lost['effects']]);

        $raid = $ruleset->battleOutcome('raid', $won, 0.1, $att, $def);
        $this->assertSame(['plains' => 5], $raid['gains']);
        $this->assertSame(['plains' => 15], $raid['attacker']->land);
        $this->assertSame(['plains' => 45], $raid['defender']->land);

        $burn = $ruleset->battleOutcome('burn', $won, 0.5, $att, $def);
        $this->assertSame([], $burn['gains']);
        $this->assertSame(['farm' => 2], $burn['destroyed'], 'buildings are destroyed, not taken');
        $this->assertSame(['farm' => 2], $burn['defender']->buildings);
        $this->assertSame([], $burn['attacker']->buildings);
    }

    public function testAnAttackIsRefusedWhenItMayNotGo(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $fresh = $this->newEmpire('carol', true);
        $this->refusal('self_target', fn() => $this->game->combat->attack($a->id, $a->id, 'raid', ['soldier' => 1]));
        $this->refusal('unknown', fn() => $this->game->combat->attack($a->id, $d->id, 'siege', ['soldier' => 1]));
        $this->refusal('wrong_unit', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['spy' => 1]));
        $this->refusal('wrong_unit', fn() => $this->game->combat->attack($a->id, $d->id, 'volley', ['soldier' => 1]));
        $this->refusal('no_units', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', []));
        $this->refusal('too_few', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 11]));
        $this->refusal('protected_target', fn() => $this->game->combat->attack($a->id, $fresh->id, 'raid', ['soldier' => 1]));
        $this->refusal('you_protected', fn() => $this->game->combat->attack($fresh->id, $a->id, 'raid', ['soldier' => 1]));
        $this->db()->execute('UPDATE empires SET score = 100 WHERE empire_id = :id', ['id' => $d->id]);
        $this->refusal('out_of_range', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]));
        $this->assertSame(50, $this->reload($a)->turns, 'refusals cost nothing');
    }

    public function testRepeatAttacksTakeLessAndTheDailyCapsHold(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $second = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertTrue($second !== null && $second['won']);
        $this->assertSame(1, $second['repeats']);
        $this->assertSame(['plains' => 2], $second['gains'], 'half of 10% of 45 plains; 9 hills give none');
        $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]);
        $this->refusal('target_limit', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]));

        foreach ([1, 2] as $ignored) {
            $this->db()->execute(
                "INSERT INTO attacks (round_id, attacker_id, defender_id, attack_type, units, sent_at, arrives_at, resolved_at)
                 VALUES (:r, :a, :d, 'raid', '{}', :t, :t2, :t3)",
                ['r' => $this->round, 'a' => $a->id, 'd' => $d->id, 't' => self::T0, 't2' => self::T0, 't3' => self::T0]
            );
        }
        $this->refusal('attack_limit', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]));
        $this->clock->advance(86400);
        $this->assertTrue($this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]) !== null, 'a new day');
    }

    public function testAnAttackWithTravelTimeLeavesItsUnitsAwayUntilItStrikes(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['key'] = 'flow';
        $c['turn_model'] = 'ContinuousWithActions';
        $c['pace'] = ['tick_minutes' => 10, 'turn_minutes' => 60, 'action_turns_per_day' => 24, 'max_action_turns' => 10,
            'start_action_turns' => 5, 'protection_hours' => 0];
        $c['attack_types']['raid']['travel_minutes'] = 30;
        $this->play(new ConfigRuleset($c));
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->assertNull($this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]), 'on its way');
        $this->assertSame(0, $this->reload($a)->state->units['soldier'] ?? 0);
        $this->assertSame(3, $this->reload($a)->turns, 'two action turns');
        $out = $this->game->combat->outgoing($a->id);
        $this->assertSame(self::T0 + 1800, $out[0]['arrives_at']);
        $this->assertSame(0, $this->game->combat->resolve());
        $this->clock->advance(1800);
        $this->assertSame(1, $this->game->combat->resolve());
        $this->assertSame(0, $this->game->combat->resolve(), 'fought once');
        $this->assertSame(10, $this->reload($a)->state->units['soldier']);
        $this->assertSame(55, $this->reload($a)->state->land['plains']);
        $this->assertSame([], $this->game->combat->outgoing($a->id));
    }

    public function testACalendarAttackIsPlannedAndStrikesAtTheEndOfItsDay(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['key'] = 'days';
        $c['turn_model'] = 'WorldCalendar';
        $c['pace'] = ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0];
        $this->play(new ConfigRuleset($c));
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->refusal('plan_orders', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]));
        $this->refusal('no_target', fn() => $this->game->calendar->plan($a->id, 0, 0, 'raid', ['soldier' => 10]));
        $this->game->calendar->plan($a->id, 0, 0, 'raid', ['soldier' => 10], $d->id);
        $this->game->calendar->plan($d->id, 0, 0, 'scout', [], $a->id);
        $this->clock->advance(7200);
        $this->game->calendar->advance();
        $this->assertSame(1, $this->game->combat->resolve());
        $this->assertSame(55, $this->reload($a)->state->land['plains']);
        $this->assertTrue(in_array('plan_failed', $this->events($d), true), 'bob has no spies to scout with');
    }

    // ------------------------------------------------------------------ covert ops and magic

    public function testAScoutReportsTheTarget(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->refusal('no_agent', fn() => $this->game->ops->cast($a->id, 'scout', $d->id));
        $this->game->military->train($a->id, 'spy', 5);
        $r = $this->game->ops->cast($a->id, 'scout', $d->id);
        $this->assertTrue($r['success']);
        $this->assertSame(10, $r['report']['units']['soldier']);
        $this->assertSame(['hills' => 10, 'plains' => 50], $r['report']['land']);
        $this->assertSame(49, $this->reload($a)->turns, 'an op takes a turn');
        $this->assertFalse(in_array('op_hit', $this->events($d), true), 'a quiet scout is not noticed');
        $this->refusal('no_target', fn() => $this->game->ops->cast($a->id, 'scout'));
    }

    public function testStealingMovesAShareAndIsCappedEachDay(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->game->military->train($a->id, 'spy', 5);
        $this->assertSame(['gold' => 100], $this->game->ops->cast($a->id, 'pilfer', $d->id)['stolen']);
        $this->assertSame(['gold' => 90], $this->game->ops->cast($a->id, 'pilfer', $d->id)['stolen']);
        $this->assertSame(810, $this->reload($d)->state->resources['gold']);
        $this->refusal('op_limit', fn() => $this->game->ops->cast($a->id, 'pilfer', $d->id));
        $this->assertTrue(in_array('op_hit', $this->events($d), true));
    }

    public function testAFailedOpLosesAgentsAndCanNameTheCaster(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->game->military->train($a->id, 'spy', 5);
        $this->game->military->train($d->id, 'spy', 20);
        $this->dice->queue(1.0, 0.0); // the op roll, then the exposure roll
        $r = $this->game->ops->cast($a->id, 'pilfer', $d->id);
        $this->assertFalse($r['success'], '5 spies against 20 on the same land: 0.25, short of 2');
        $this->assertSame(1, $r['lost'], 'a fifth of 5');
        $this->assertTrue($r['exposed']);
        $this->assertSame(4, $this->reload($a)->state->units['spy']);
        $this->assertSame(1000 - 600, $this->reload($d)->state->resources['gold'], 'nothing stolen');
        $this->assertTrue(in_array('op_caught', $this->events($d), true));
        $this->assertSame(0.25, $this->game->ops->ratio($this->reload($a)->state->with(['units' => ['spy' => 5]]),
            $this->reload($d)->state, 'pilfer'));
    }

    public function testABlightDestroysAShareOfFood(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $d = $this->newEmpire('bob');
        $this->game->military->train($a->id, 'mage', 2);
        $this->assertSame(['food' => 100], $this->game->ops->cast($a->id, 'blight', $d->id)['destroyed']);
        $this->assertSame(400, $this->reload($d)->state->resources['food']);
    }

    public function testABlessingIsATimedModifierThatCostsMoreEachTime(): void
    {
        $this->play(self::ruleset());
        $a = $this->newEmpire('alice');
        $this->game->military->train($a->id, 'mage', 1);
        $this->game->ops->cast($a->id, 'bless');
        $a = $this->reload($a);
        $this->assertSame(['growth' => 1.5], $a->state->effects);
        $this->assertSame(1.5, $this->game->ruleset->modifier($a->state, 'growth'));

        $this->db()->execute("UPDATE empire_resources SET amount = 150 WHERE empire_id = :id AND item_key = 'gold'", ['id' => $a->id]);
        $this->refusal('not_enough', fn() => $this->game->ops->cast($a->id, 'bless'));
        $this->db()->execute("UPDATE empire_resources SET amount = 1000 WHERE empire_id = :id AND item_key = 'gold'", ['id' => $a->id]);
        $this->game->ops->cast($a->id, 'bless');
        $this->assertSame(2.25, $this->reload($a)->state->effects['growth'], 'two blessings multiply');

        $this->clock->advance(720 * 60);
        $this->assertSame([], $this->reload($a)->state->effects, 'worn off');
        $this->game->ops->resolve();
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empire_effects'));
    }

    public function testTheCombatTasksAreScheduled(): void
    {
        $this->play(EmpireFamily::ruleset('test'));
        $tasks = \RealmForge\Core\GameSchedule::build($this->db(), static::$config, $this->game)->taskNames();
        $this->assertTrue(in_array('attacks', $tasks, true) && in_array('ops', $tasks, true));
    }
}

/** Dice for tests: the queued numbers first, then always the same one, kept within the range asked for. */
final class FixedRandom implements Random
{
    /** @var list<float> */
    private array $queue;

    /** @param list<float> $queue */
    public function __construct(array $queue = [], private float $value = 1.0)
    {
        $this->queue = $queue;
    }

    public function queue(float ...$numbers): void
    {
        array_push($this->queue, ...$numbers);
    }

    public function between(float $min, float $max): float
    {
        $n = $this->queue === [] ? $this->value : array_shift($this->queue);
        return max($min, min($max, $n));
    }
}

/** Repeatable dice for simulations: a seeded linear congruential generator. */
final class SeededRandom implements Random
{
    public function __construct(private int $state) {}

    public function between(float $min, float $max): float
    {
        $this->state = ($this->state * 1103515245 + 12345) % 2147483648;
        return $min + ($max - $min) * $this->state / 2147483647;
    }
}
