<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Uneven treaties, 0.3.0 part 5 batch 1, on the `test` ruleset (tests/rulesets/test.php) with one more treaty type:
 * `fealty`, where the proposer lends 30% of its army and 20% of its agents and gains +10% income, and the acceptor
 * pays half its ore income as tribute. Pact and fealty share the `bond` group, which allows one at a time.
 *
 * Batch 2 adds `league`, which requires peace and replaces it: half of each other's soldiers defend, and each side gets a
 * quarter of what the other gains from a `research` action (`study`, which gives 100 gold); and `truce`, whose partner
 * never helps defend against the other side (`blocks_defend`). `dig` gives 100 gold too, but is of no kind.
 */
final class TreatySidesTest extends DbTestCase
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
        $this->clock = new Clock(self::T0);
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['treaties']['pact']['group'] = 'bond';
        $c['treaties']['fealty'] = ['peace' => true, 'group' => 'bond',
            'proposer' => ['defend' => 0.3, 'covert' => 0.2, 'modifiers' => ['income' => 1.1]],
            'acceptor' => ['tribute' => ['ore' => 0.5]]];
        $c['treaty_groups'] = ['bond' => 1];
        $c['treaties']['league'] = ['requires' => 'peace', 'defend' => ['soldier' => 0.5], 'shares' => ['research' => 0.25]];
        $c['treaties']['truce'] = ['blocks_defend' => true];
        $c['ruleset_actions'] = ['study' => ['kind' => 'research', 'gives' => ['gold' => 100]], 'dig' => ['gives' => ['gold' => 100]]];
        return $c;
    }

    private function play(?ConfigRuleset $ruleset = null): void
    {
        $this->game = new Game($this->db(), $ruleset ?? new ConfigRuleset(self::config()), static::$config, $this->clock,
            new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20, turns = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    /** $a offers $b a treaty and $b signs it. */
    private function sign(Empire $a, Empire $b, string $type): int
    {
        $id = $this->game->diplomacy->propose($a->id, $b->id, $type);
        $this->game->diplomacy->accept($b->id, $id);
        return $id;
    }

    public function testEachSideHasItsOwnTerms(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->sign($a, $b, 'fealty');

        $this->assertSame([$a->id => 0.3], $this->game->diplomacy->helpers($b->id, 'defend'), 'the proposer shields the acceptor');
        $this->assertSame([$a->id => 0.2], $this->game->diplomacy->helpers($b->id, 'covert'));
        $this->assertSame([], $this->game->diplomacy->helpers($a->id, 'defend'), 'the acceptor lends nothing');
        $this->assertSame(['income' => 1.1], $this->reload($a)->state->effects);
        $this->assertSame([], $this->reload($b)->state->effects);
        $list = $this->game->diplomacy->treaties($b->id);
        $this->assertSame('acceptor', $list[0]['role']);
        $this->assertSame('proposer', $this->game->diplomacy->treaties($a->id)[0]['role']);
    }

    public function testTheAcceptorPaysTributeFromItsIncome(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $treaty = $this->sign($a, $b, 'fealty');

        $before = $this->reload($b)->state->resource('ore');
        $this->game->turns->spend($b->id, null, 1);
        $after = $this->reload($b)->state->resource('ore');
        $paid = (int)$this->db()->fetchValue("SELECT amount FROM treaty_tribute WHERE treaty_id = :t AND payer_id = :p AND resource = 'ore'",
            ['t' => $treaty, 'p' => $b->id]);
        $this->assertTrue($paid > 0, "some tribute was paid: $before -> $after");
        $this->assertSame((int)floor(($after - $before + $paid) * 0.5), $paid, 'half the ore gained');
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM treaty_tribute WHERE resource <> 'ore'"),
            'only ore, as the terms say');

        // ann collects at her next change
        $ore = $this->reload($a)->state->resource('ore');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tribute_due WHERE empire_id = :e', ['e' => $a->id]));
        $this->game->empires->change($a->id, static function (Empire $x): void {});
        $this->assertSame($ore + $paid, $this->reload($a)->state->resource('ore'));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tribute_due'));
        $this->assertSame(['ore' => $paid], $this->game->diplomacy->treaties($a->id)[0]['received']);
        $this->assertSame(['ore' => $paid], $this->game->diplomacy->treaties($b->id)[0]['paid']);

        // the proposer pays nothing
        $this->game->turns->spend($a->id, null, 1);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM treaty_tribute WHERE payer_id = :p', ['p' => $a->id]));
    }

    public function testAGroupLimitCoversEveryTypeInIt(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('cal');
        $this->sign($a, $b, 'pact');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->diplomacy->propose($a->id, $c->id, 'fealty'));
        $this->assertTrue($e instanceof GameError && $e->key === 'treaty_group_limit');
        $this->assertTrue($this->sign($a, $c, 'peace') > 0, 'a type outside the group is not counted');

        // the acceptor is checked too when it signs
        $id = $this->game->diplomacy->propose($c->id, $b->id, 'fealty');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->diplomacy->accept($b->id, $id));
        $this->assertTrue($e instanceof GameError && $e->key === 'treaty_group_limit');
    }

    public function testTheHookAddsModifiersByPartnerAndTime(): void
    {
        $ruleset = new class (self::config()) extends ConfigRuleset {
            /** @var list<array{string, string, int, int}> */
            public array $calls = [];

            public function treatyModifiers(string $type, string $role, array $me, array $partner, int $hoursHeld): array
            {
                $this->calls[] = [$type, $role, $partner['land'], $hoursHeld];
                return $role === 'acceptor' ? ['+income' => $hoursHeld / 100] : [];
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->sign($a, $b, 'fealty');
        $this->clock->set(self::T0 + 5 * 3600 + 59);

        $this->assertSame(['+income' => 0.05], $this->reload($b)->state->effects, 'five whole hours held');
        $this->assertSame(['income' => 1.1], $this->reload($a)->state->effects);
        $land = (int)$this->db()->fetchValue('SELECT SUM(amount) FROM empire_land WHERE empire_id = :e', ['e' => $a->id]);
        $this->assertTrue(in_array(['fealty', 'acceptor', $land, 5], $ruleset->calls, true), 'it sees the partner\'s land');

        $partners = $this->game->turns->context(null, 1.0, $this->reload($b), $this->clock->now())->partners;
        $this->assertSame(1, count($partners));
        $this->assertSame(['fealty', 'acceptor', $a->id, $land, 5], [$partners[0]['type'], $partners[0]['role'],
            $partners[0]['empire_id'], $partners[0]['land'], $partners[0]['hours']]);
    }

    public function testTheSchemaChecksTheSides(): void
    {
        $problems = static function (callable $change): string {
            $c = self::config();
            $change($c);
            return implode("\n", (new RulesetSchema())->validate($c));
        };
        $this->assertSame('', $problems(static function (array &$c): void {}));
        $this->assertContains('treaties.fealty.acceptor.tribute.gold', $problems(static function (array &$c): void {
            $c['treaties']['fealty']['acceptor']['tribute'] = ['gold' => 2];
        }));
        $this->assertContains('treaties.fealty.acceptor.tribute.mana is not a resource', $problems(static function (array &$c): void {
            $c['treaties']['fealty']['acceptor']['tribute'] = ['mana' => 0.1];
        }));
        $this->assertContains('treaties.fealty.proposer.lends is not a known setting', $problems(static function (array &$c): void {
            $c['treaties']['fealty']['proposer']['lends'] = true;
        }));
        $this->assertContains('treaties.peace.tribute belongs under proposer or acceptor', $problems(static function (array &$c): void {
            $c['treaties']['peace']['tribute'] = 0.1;
        }));
        $this->assertContains('treaties.pact.group must be a group in treaty_groups', $problems(static function (array &$c): void {
            $c['treaties']['pact']['group'] = 'kin';
        }));
        $this->assertContains('treaty_groups.bond must be a whole number from 0', $problems(static function (array &$c): void {
            $c['treaty_groups']['bond'] = -1;
        }));
    }

    public function testAnUpgradeReplacesTheTreatyItRequires(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->diplomacy->propose($a->id, $b->id, 'league'));
        $this->assertTrue($e instanceof GameError && $e->key === 'treaty_requires', 'peace first');

        $peace = $this->sign($a, $b, 'peace');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->diplomacy->propose($a->id, $b->id, 'pact'));
        $this->assertTrue($e instanceof GameError && $e->key === 'treaty_exists', 'a type that requires nothing is not an upgrade');
        $league = $this->game->diplomacy->propose($b->id, $a->id, 'league');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->diplomacy->propose($a->id, $b->id, 'league'));
        $this->assertTrue($e instanceof GameError && $e->key === 'treaty_exists', 'one offer at a time');
        $this->game->diplomacy->accept($a->id, $league);
        $this->assertSame('ended', (string)$this->db()->fetchValue('SELECT status FROM treaties WHERE treaty_id = :t', ['t' => $peace]));
        $this->assertSame(['league'], array_column($this->game->diplomacy->treaties($a->id), 'type'));
        $this->assertSame('league', $this->game->diplomacy->treatyBetween($a->id, $b->id));
    }

    public function testAPartnerGetsAShareOfTheOthersWork(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $this->sign($a, $b, 'peace');
        $this->sign($a, $b, 'league');

        $gold = $this->reload($a)->state->resource('gold');
        $bobGold = $this->reload($b)->state->resource('gold');
        $this->game->actions->perform($a->id, 'study', null, []);
        $this->assertTrue($this->reload($a)->state->resource('gold') >= $gold + 100 - 5, 'ann keeps what she gained');
        $due = (int)$this->db()->fetchValue("SELECT SUM(amount) FROM tribute_due WHERE empire_id = :e AND resource = 'gold'", ['e' => $b->id]);
        $this->assertSame(25, $due, 'a quarter of the 100 gold ann gained');
        $this->assertTrue(in_array('treaty_share', array_column($this->game->news->forSubject($this->round, $b->id, 20), 'event'), true));
        $this->game->empires->change($b->id, static function (Empire $x): void {});
        $this->assertSame($bobGold + $due, $this->reload($b)->state->resource('gold'));

        // an action of no kind shares nothing
        $this->game->actions->perform($a->id, 'dig', null, []);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tribute_due'));
    }

    /**
     * As in DiplomacyTest: bob raids ann with 10 soldiers, and cal's league with ann lends half of cal's 10 soldiers
     * (defence 42 against 27 alone). A unit with `lends: false` stays home, and a truce between cal and bob keeps cal out.
     */
    public function testLendingByUnitAndTreatiesThatBlockHelp(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('cal');
        $this->sign($c, $a, 'peace');
        $this->sign($c, $a, 'league');
        $this->assertSame([$c->id => ['soldier' => 0.5]], $this->game->diplomacy->helpers($a->id, 'defend'));
        $this->assertSame([], $this->game->diplomacy->helpers($a->id, 'defend', $c->id), 'never against itself');
        $report = $this->game->combat->attack($b->id, $a->id, 'raid', ['soldier' => 10]);
        $this->assertSame(42.0, $report['defence'] ?? null);
        $this->assertSame(['Calria' => 1], $report['helpers'] ?? null);

        $config = self::config();
        $config['units']['soldier']['lends'] = false;
        $this->setUp();
        $this->play(new ConfigRuleset($config));
        [$a, $b, $c] = [$this->newEmpire('ann'), $this->newEmpire('bob'), $this->newEmpire('cal')];
        $this->sign($c, $a, 'peace');
        $this->sign($c, $a, 'league');
        $report = $this->game->combat->attack($b->id, $a->id, 'raid', ['soldier' => 10]);
        $this->assertSame(27.0, $report['defence'] ?? null, 'soldiers that do not lend stay home');

        $this->setUp();
        $this->play();
        [$a, $b, $c] = [$this->newEmpire('ann'), $this->newEmpire('bob'), $this->newEmpire('cal')];
        $this->sign($c, $a, 'peace');
        $this->sign($c, $a, 'league');
        $this->sign($c, $b, 'truce');
        $this->assertSame([], $this->game->diplomacy->helpers($a->id, 'defend', $b->id), 'the truce blocks the help against bob');
        $report = $this->game->combat->attack($b->id, $a->id, 'raid', ['soldier' => 10]);
        $this->assertSame(27.0, $report['defence'] ?? null);
    }

    public function testTheSchemaChecksSharesPrecedenceAndUnits(): void
    {
        $problems = static function (callable $change): string {
            $c = self::config();
            $change($c);
            return implode("\n", (new RulesetSchema())->validate($c));
        };
        $this->assertContains('treaties.league.requires must be another treaty type', $problems(static function (array &$c): void {
            $c['treaties']['league']['requires'] = 'league';
        }));
        $this->assertContains('treaties.league.shares.magic is not the kind of any ruleset action', $problems(static function (array &$c): void {
            $c['treaties']['league']['shares'] = ['magic' => 0.1];
        }));
        $this->assertContains('treaties.league.defend.spy is not a military unit', $problems(static function (array &$c): void {
            $c['treaties']['league']['defend'] = ['spy' => 0.5];
        }));
        $this->assertContains('treaties.truce.blocks_defend', $problems(static function (array &$c): void {
            $c['treaties']['truce']['blocks_defend'] = 'yes';
        }));
        $this->assertContains('units.soldier.lends', $problems(static function (array &$c): void {
            $c['units']['soldier']['lends'] = 1;
        }));
        $this->assertContains('ruleset_actions.study.kind must be a key', $problems(static function (array &$c): void {
            $c['ruleset_actions']['study']['kind'] = 'Big Science';
        }));
        $this->assertSame('', $problems(static function (array &$c): void {
            $c['treaties']['fealty']['acceptor']['shares'] = ['research' => 0.1];
            $c['treaties']['fealty']['proposer']['defend'] = ['soldier' => 0.2, 'archer' => 0.4];
        }));
    }
}
