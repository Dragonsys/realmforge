<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Random;
use RealmForge\Engine\Battle;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.2.0 part 3 (docs/ENGINE_PLAN.md): battle detail and attack types, on the `test` ruleset
 * (tests/rulesets/test.php) with even dice (FixedRandom: 1.0) unless told otherwise.
 *
 * The plain battle (CombatTest): 10 soldiers (attack 2, defence 1) raid 10 soldiers; attack 20 a round against
 * defence 10, 9, 8 (one soldier lost a round), so attack 60 beats defence 27. Added here:
 *
 * - forts: per building, +5% defence against raids each and +10% to soldiers' defence each;
 * - jets (attack 3, defence 3, taking no losses but from bombers), one carrier needed for every 10 jets;
 * - bombers (attack 2, defence 1) that hit jets; cruisers (attack 2, defence 1) that strike first for 2 rounds;
 * - attack types: a missile (no battle, 100 gold and a warhead used up, 2 a day, outside the daily caps, allowed under
 *   protection, takes 10% of buildings), a strike that brings no treaty help, and a siege fought to 15% losses.
 */
final class BattlesTest extends DbTestCase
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
        $c['buildings']['fort'] = ['cost' => ['gold' => 100], 'per_building' => true,
            'modifiers' => ['against.raid' => 1.05, 'defence.soldier' => 1.1]];
        $c['units'] += [
            'jet' => ['cost' => ['gold' => 100], 'attack' => 3, 'defence' => 3, 'loss_weight' => 0,
                'escort' => ['unit' => 'carrier', 'per' => 10]],
            'carrier' => ['cost' => ['gold' => 500], 'attack' => 0, 'defence' => 1],
            'bomber' => ['cost' => ['gold' => 200], 'attack' => 2, 'defence' => 1, 'hits' => ['jet']],
            'cruiser' => ['cost' => ['gold' => 200], 'attack' => 2, 'defence' => 1, 'first_strike' => 2],
            'warhead' => ['cost' => ['gold' => 500], 'attack' => 0, 'defence' => 0],
        ];
        $c['attack_types'] += [
            'missile' => ['battle' => false, 'takes' => 'buildings', 'share' => 0.1, 'turns' => 1, 'cost' => ['gold' => 100],
                'consumes' => ['warhead' => 1], 'daily' => 2, 'counts' => false, 'in_protection' => true],
            'strike' => ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'none', 'share' => 0.1, 'allies' => false],
            'siege' => ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'land', 'share' => 0.1, 'retreat' => 0.15],
        ];
        $c['combat']['leave_protection'] = true;
        return $c;
    }

    /** @param array<string,mixed> $changes */
    private static function ruleset(array $changes = []): ConfigRuleset
    {
        return new ConfigRuleset(array_replace_recursive(self::config(), $changes));
    }

    private static function army(array $units, array $more = []): EmpireState
    {
        return new EmpireState(...$more + ['units' => $units, 'race' => 'human', 'unrest' => 'calm', 'land' => ['plains' => 50]]);
    }

    private function play(?ConfigRuleset $r = null): void
    {
        $this->game = new Game($this->db(), $r ?? self::ruleset(), static::$config, $this->clock, $this->dice);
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

    private function give(Empire $e, string $table, array $items): void
    {
        foreach ($items as $k => $n) {
            $this->db()->execute("INSERT INTO $table (empire_id, item_key, amount) VALUES (:e, :k, :n)
                ON DUPLICATE KEY UPDATE amount = :n2", ['e' => $e->id, 'k' => $k, 'n' => $n, 'n2' => $n]);
        }
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    // ------------------------------------------------------------------ the battle

    public function testUnitModifiersAndBuildingsThatCountEachOneOwned(): void
    {
        $r = self::ruleset();
        $forts = self::army(['soldier' => 10], ['buildings' => ['fort' => 3]]);
        $this->assertSame(1.15, round($r->modifier($forts, 'against.raid'), 4), '1 + 0.05 x 3');
        $this->assertSame(1.3, round($r->modifier($forts, 'defence.soldier'), 4));

        $battle = new Battle($r, new FixedRandom());
        $plain = $battle->fight(self::army([]), ['soldier' => 10], self::army(['soldier' => 10]), 'raid');
        $this->assertSame(27.0, $plain['defence']);
        $walled = $battle->fight(self::army([]), ['soldier' => 10], $forts, 'raid');
        $this->assertTrue($walled['defence'] > 27.0 * 1.15 * 1.3 - 6, 'forts count against a raid: ' . $walled['defence']);
        $strike = $battle->fight(self::army([]), ['soldier' => 10], $forts, 'strike');
        $this->assertTrue($strike['defence'] < $walled['defence'], 'but against.raid not against a strike');

        $double = $battle->fight(self::army([], ['effects' => ['attack.soldier' => 2.0]]), ['soldier' => 10],
            self::army(['soldier' => 10]), 'raid');
        $this->assertSame(120.0, $double['attack'], 'attack.soldier doubles each round\'s 20');
    }

    public function testMoraleAndTheDefenceHookComeFromTheRuleset(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            /** @var list<array<string,array<string,int>>> */
            public array $seen = [];

            public function battleMorale(EmpireState $state): float
            {
                return 0.5;
            }

            public function defencePower(string $type, float $power, EmpireState $attacker, EmpireState $defender, array $units): float
            {
                $this->seen[] = $units;
                return $power;
            }
        };
        $b = (new Battle($r, new FixedRandom()))->fight(self::army([]), ['soldier' => 10], self::army(['soldier' => 10]), 'raid');
        $this->assertSame(30.0, $b['attack'], '20 x 0.5, three rounds');
        $this->assertSame(13.5, $b['defence'], '5 + 4.5 + 4');
        $this->assertSame(['attackers' => ['soldier' => 10], 'defenders' => ['soldier' => 10]], $r->seen[0]);
        $this->assertCount(3, $r->seen);
    }

    public function testSomeUnitsAreHurtOnlyByNamedFoesAndNeedAnEscort(): void
    {
        $battle = new Battle(self::ruleset(), new FixedRandom());
        $this->assertSame(['jet' => 10, 'carrier' => 1], $battle->escorted(['jet' => 30, 'carrier' => 1]));
        $this->assertSame([], $battle->escorted(['jet' => 30]), 'no carrier, no jets');

        $jets = self::army(['jet' => 10, 'carrier' => 1]);
        $b = $battle->fight(self::army([]), ['soldier' => 100], $jets, 'raid');
        $this->assertSame(0, $b['defender_losses']['jet'] ?? 0, 'soldiers cannot hurt jets');
        $b = $battle->fight(self::army([]), ['bomber' => 100], $jets, 'raid');
        $this->assertTrue(($b['defender_losses']['jet'] ?? 0) > 0, 'bombers can');
        $this->assertSame(['jet' => 10, 'carrier' => 1], $b['defenders']);
    }

    public function testFirstStrikeRetreatAndFronts(): void
    {
        $battle = new Battle(self::ruleset(), new FixedRandom());
        $b = $battle->fight(self::army([]), ['cruiser' => 10], self::army(['soldier' => 10]), 'raid');
        $this->assertSame(5, $b['rounds'], 'two free rounds, then three');
        $this->assertSame([], $b['attacker_losses'], 'nobody strikes back at first');
        $this->assertTrue(array_sum($b['defender_losses']) > 3);

        // at a 1% loss rate the defender loses 2 a round: past 3 rounds, and stopped once 15 of 100 are lost
        $slow = new Battle(self::ruleset(['combat' => ['loss_rate' => 0.01]]), new FixedRandom());
        $b = $slow->fight(self::army([]), ['soldier' => 100], self::army(['soldier' => 100]), 'siege');
        $this->assertTrue($b['rounds'] > 3 && $b['rounds'] < Battle::MAX_SLICES, 'fought until a side lost 15%: ' . $b['rounds']);
        $lost = array_sum($b['defender_losses']);
        $this->assertTrue($lost >= 15 && $lost < 18, "lost $lost");
        $this->assertSame(3, $slow->fight(self::army([]), ['soldier' => 100], self::army(['soldier' => 100]), 'raid')['rounds'],
            'without retreat, the set rounds');

        $fronts = ['combat' => ['fronts' => [
            ['attackers' => ['soldier'], 'defenders' => ['soldier']],
            ['attackers' => ['archer'], 'defenders' => ['archer']],
            ['attackers' => ['bomber'], 'defenders' => ['bomber']],
        ]]];
        $state = self::army(['soldier' => 10, 'archer' => 10, 'bomber' => 1]);
        $b = (new Battle(self::ruleset($fronts), new FixedRandom()))->fight(self::army([]), ['soldier' => 10, 'bomber' => 10], $state, 'raid');
        $this->assertSame([true, false, true], $b['fronts']);
        $this->assertTrue($b['won'], 'two fronts of three');
        $all = self::ruleset(array_replace_recursive($fronts, ['combat' => ['win' => 'all']]));
        $this->assertFalse((new Battle($all, new FixedRandom()))->fight(self::army([]), ['soldier' => 10, 'bomber' => 10], $state, 'raid')['won']);
    }

    // ------------------------------------------------------------------ in the game

    public function testAnAttackWithoutABattle(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
            {
                $out = parent::battleOutcome($type, $battle, $share, $attacker, $defender);
                if (($battle['roll'] ?? 1.0) < 0.5) {
                    $out['attacker'] = $out['attacker']->with(['population' => 0]);
                }
                return $out;
            }
        };
        $this->play($r);
        $a = $this->newEmpire('ann', true);
        $d = $this->newEmpire('bob');
        $this->give($d, 'empire_buildings', ['house' => 20]);
        $this->refusal('too_few', fn() => $this->game->combat->attack($a->id, $d->id, 'missile', []));
        $this->give($a, 'empire_units', ['warhead' => 3]);
        $report = $this->game->combat->attack($a->id, $d->id, 'missile', ['soldier' => 5]);
        $this->assertTrue($report !== null && $report['battle'] === false, 'no battle, no units sent');
        $this->assertSame(['house' => 2], $report['destroyed']);
        $after = $this->reload($a);
        $this->assertSame(2, $after->state->units['warhead']);
        $this->assertSame(10, $after->state->units['soldier'], 'the soldiers stayed home');
        $this->assertSame($a->state->resources['gold'] - 100, $after->state->resources['gold']);

        $this->dice->queue(0.2);
        $this->game->combat->attack($a->id, $d->id, 'missile', []);
        $this->assertSame(0, $this->reload($a)->state->population, 'a backfire, on a low roll');
        $this->refusal('type_limit', fn() => $this->game->combat->attack($a->id, $d->id, 'missile', []));
        $this->refusal('you_protected', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 5]));
    }

    public function testCapsTreatyHelpAndExtraDefenders(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            /** @var array<string,int> */
            public array $back = [];

            public function extraDefenders(string $type, EmpireState $defender): array
            {
                return $type === 'raid' ? ['soldier' => 10] : [];
            }

            public function settleExtraDefenders(string $type, EmpireState $defender, array $extra, array $survivors): EmpireState
            {
                $this->back = $survivors;
                return $defender->with(['population' => $defender->population + array_sum($survivors)]);
            }
        };
        $this->play($r);
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $c = $this->newEmpire('cara');
        $this->game->diplomacy->accept($c->id, $this->game->diplomacy->propose($d->id, $c->id, 'pact'));

        $this->assertSame([], $this->game->combat->attack($a->id, $d->id, 'strike', ['soldier' => 5])['helpers'], 'no treaty help');
        $own = $this->reload($d)->state->units['soldier'];
        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertSame($own + 15, array_sum($report['defenders']), 'hers, the draft\'s 10 and the pact\'s 5');
        $this->assertTrue(array_sum($r->back) > 0 && array_sum($r->back) <= 10);
        $after = $this->reload($d);
        $this->assertSame($d->state->population + array_sum($r->back), $after->state->population);
        $this->assertTrue($own - $after->state->units['soldier'] < array_sum($report['defender_losses']),
            'the draft and the pact take their share of the losses');

        $this->db()->execute('DELETE FROM attacks');
        $this->give($a, 'empire_units', ['warhead' => 9]);
        $this->db()->execute("INSERT INTO attacks (round_id, attacker_id, defender_id, attack_type, units, sent_at, arrives_at, resolved_at)
            VALUES (:r, :a, :d, 'missile', '[]', :t, :t2, :t3)", ['r' => $this->round, 'a' => $a->id, 'd' => $d->id,
            't' => self::T0, 't2' => self::T0, 't3' => self::T0]);
        for ($i = 0; $i < 5; $i++) {
            $this->db()->execute("INSERT INTO attacks (round_id, attacker_id, defender_id, attack_type, units, sent_at, arrives_at, resolved_at)
                VALUES (:r, :a, :d, 'raid', '[]', :t, :t2, :t3)", ['r' => $this->round, 'a' => $a->id, 'd' => $c->id,
                't' => self::T0, 't2' => self::T0, 't3' => self::T0]);
        }
        $this->refusal('attack_limit', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]));
        $this->assertTrue($this->game->combat->attack($a->id, $d->id, 'missile', []) !== null, 'missiles are outside the caps');
    }

    public function testAnEmpireMayLeaveItsProtection(): void
    {
        $this->play();
        $a = $this->newEmpire('ann', true);
        $d = $this->newEmpire('bob');
        $this->refusal('you_protected', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 5]));
        $api = new EmpireApi($this->game);
        ($api->actions()['leave_protection']['run'])($a->userId, []);
        $this->assertSame(0, $this->game->protection->remaining($this->reload($a)));
        $this->assertTrue($this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 5]) !== null);
        $this->refusal('not_protected', fn() => $this->game->combat->leaveProtection($a->id));

        $this->setUp();
        $c = self::config();
        unset($c['combat']['leave_protection']);
        $this->play(new ConfigRuleset($c));
        $e = $this->newEmpire('cara', true);
        $this->refusal('not_allowed', fn() => $this->game->combat->leaveProtection($e->id));
    }

    public function testARulesetMayFightItsOwnBattleWithinTheShape(): void
    {
        $r = new class (self::config()) extends ConfigRuleset {
            public bool $cheat = false;

            public function fight(string $type, EmpireState $attacker, array $sent, EmpireState $defender, Random $random): array
            {
                return ['won' => true, 'rounds' => 1, 'attack' => 1.0, 'defence' => 0.0, 'attacker_losses' => [],
                    'defender_losses' => ['soldier' => $this->cheat ? 99 : 4], 'defenders' => $defender->units];
            }
        };
        $this->play($r);
        $a = $this->newEmpire('ann');
        $d = $this->newEmpire('bob');
        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 5]);
        $this->assertSame(['soldier' => 4], $report['defender_losses']);
        $this->assertSame(6, $this->reload($d)->state->units['soldier']);
        $r->cheat = true;
        $this->assertThrows(\LogicException::class, fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 5]));
        $this->assertSame(6, $this->reload($d)->state->units['soldier'], 'nothing kept');
    }

    public function testTheSchemaChecksTheBattleSettings(): void
    {
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem('units.jet.loss_weight', function (array &$c): void { $c['units']['jet']['loss_weight'] = -1; });
        $problem('units.bomber.hits', function (array &$c): void { $c['units']['bomber']['hits'] = ['zeppelin']; });
        $problem('units.jet.escort', function (array &$c): void { $c['units']['jet']['escort'] = ['unit' => 'jet', 'per' => 1]; });
        $problem('units.jet.escort', function (array &$c): void { $c['units']['jet']['escort']['per'] = 0; });
        $problem('units.cruiser.first_strike', function (array &$c): void { $c['units']['cruiser']['first_strike'] = 11; });
        $problem('buildings.fort.per_building', function (array &$c): void { $c['buildings']['fort']['per_building'] = 1; });
        $problem('buildings.fort.modifiers.against.joust', function (array &$c): void { $c['buildings']['fort']['modifiers']['against.joust'] = 2; });
        $problem('buildings.fort.modifiers.defence.zeppelin', function (array &$c): void { $c['buildings']['fort']['modifiers']['defence.zeppelin'] = 2; });
        $problem('attack_types.missile.battle', function (array &$c): void { $c['attack_types']['missile']['battle'] = 'no'; });
        $problem('attack_types.strike.attackers', function (array &$c): void { unset($c['attack_types']['strike']['attackers']); });
        $problem('attack_types.missile.consumes.gems', function (array &$c): void { $c['attack_types']['missile']['consumes'] = ['gems' => 1]; });
        $problem('attack_types.missile.daily', function (array &$c): void { $c['attack_types']['missile']['daily'] = 0; });
        $problem('attack_types.strike.allies', function (array &$c): void { $c['attack_types']['strike']['allies'] = 0; });
        $problem('attack_types.siege.retreat', function (array &$c): void { $c['attack_types']['siege']['retreat'] = 2; });
        $problem('combat.retreat', function (array &$c): void { $c['combat']['retreat'] = 0; });
        $problem('combat.win', function (array &$c): void { $c['combat']['win'] = 'some'; });
        $problem('combat.fronts', function (array &$c): void { $c['combat']['fronts'] = []; });
        $problem('combat.fronts.0.defenders', function (array &$c): void { $c['combat']['fronts'] = [['attackers' => 'all']]; });
        $problem('combat.leave_protection', function (array &$c): void { $c['combat']['leave_protection'] = 'yes'; });
    }
}
