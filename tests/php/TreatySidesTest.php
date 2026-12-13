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
}
