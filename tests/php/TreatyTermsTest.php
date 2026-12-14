<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Engine\Treaties;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * 0.3.0 part 5 batch 3 on the `test` ruleset (tests/rulesets/test.php): `charter`, a treaty whose proposer sets the
 * defend share (0 to 0.5), the acceptor's tribute (0 to 0.3) and the length (0 to 72 hours); trade deals only between
 * empires with a treaty in force, carried by soldiers (10 goods each); at most one declared war; and `plunder`, a
 * ruleset action that needs a war with its target.
 */
final class TreatyTermsTest extends DbTestCase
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
        $c['treaties']['charter'] = ['peace' => true, 'defend' => 0.1, 'binding_hours' => 24,
            'custom' => ['defend' => [0, 0.5], 'tribute' => [0, 0.3], 'binding_hours' => [0, 72]]];
        $c['trade']['requires_treaty'] = true;
        $c['trade']['transport'] = ['soldier' => 10];
        $c['diplomacy']['max_wars'] = 1;
        $c['ruleset_actions'] = ['plunder' => ['params' => ['target'], 'requires' => 'war', 'gives' => ['gold' => 10]],
            'rally' => ['requires' => 'war', 'gives' => ['gold' => 10]]];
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
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function soldiers(Empire $e, int $n): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($n): void {
            $x->state = $x->state->with(['units' => ['soldier' => $n] + $x->state->units]);
        });
    }

    private function key(callable $f): string
    {
        $e = $this->assertThrows(GameError::class, $f);
        return $e instanceof GameError ? $e->key : '';
    }

    public function testTheProposerSetsTheTermsWithinTheBounds(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;
        $this->assertSame('bad_terms', $this->key(fn() => $d->propose($a->id, $b->id, 'charter', ['defend' => 0.6])));
        $this->assertSame('bad_terms', $this->key(fn() => $d->propose($a->id, $b->id, 'charter', ['covert' => 0.1])), 'not a bound term');
        $this->assertSame('bad_terms', $this->key(fn() => $d->propose($a->id, $b->id, 'peace', ['defend' => 0.1])), 'peace has no bounds');

        $id = $d->propose($a->id, $b->id, 'charter', ['defend' => '0.4', 'tribute' => 0.2]);
        $d->accept($b->id, $id);
        $t = $d->treaties($a->id)[0];
        $this->assertSame(['defend' => 0.4, 'tribute' => 0.2, 'binding_hours' => 24], $t['terms'], 'an unset term keeps the type\'s own');
        $this->assertSame(self::T0 + 24 * 3600, $t['binding_until']);
        $this->assertSame([$b->id => 0.4], $d->helpers($a->id, 'defend'), 'both sides lend the share the proposer set');
        $this->assertSame([$a->id => 0.4], $d->helpers($b->id, 'defend'));

        $p = $this->game->empires->partners($b->id)[0];
        $def = Treaties::apply($this->game->ruleset->treaties()['charter'], $p['terms']);
        $this->assertSame(['gold' => 0.2, 'food' => 0.2, 'ore' => 0.2], Treaties::tribute($def, 'acceptor', ['gold', 'food', 'ore']));
        $this->assertSame([], Treaties::tribute($def, 'proposer', ['gold']));

        $this->assertSame('treaty_binding', $this->key(fn() => $d->end($a->id, $id)), 'binding for 24 hours');
        $this->clock->set(self::T0 + 24 * 3600);
        $d->end($a->id, $id);
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM treaties WHERE status = 'active'"));
    }

    public function testDealsNeedATreatyAndRoomToCarryThem(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $t = $this->game->trade;
        $this->assertSame('deal_needs_treaty', $this->key(fn() => $t->offer($a->id, $b->id, ['gold' => 50], ['food' => 50])));
        $this->game->diplomacy->accept($b->id, $this->game->diplomacy->propose($a->id, $b->id, 'peace'));

        // ann's 10 soldiers carry 100
        $this->assertSame('no_transport', $this->key(fn() => $t->offer($a->id, $b->id, ['gold' => 101], ['food' => 50])));
        $deal = $t->offer($a->id, $b->id, ['gold' => 100], ['food' => 50]);
        $this->soldiers($b, 4);
        $this->assertSame('no_transport', $this->key(fn() => $t->accept($b->id, $deal)), 'bob\'s 4 soldiers carry only 40');
        $this->soldiers($b, 5);
        $t->accept($b->id, $deal);
        $this->assertSame('accepted', (string)$this->db()->fetchValue('SELECT status FROM trade_deals'));
    }

    public function testOneSwornEnemyAndActionsThatNeedAWar(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('cal');
        $acts = $this->game->actions;
        $this->assertSame('no_enemy', $this->key(fn() => $acts->perform($a->id, 'rally', null, [])));
        $this->assertSame('needs_war', $this->key(fn() => $acts->perform($a->id, 'plunder', $b->id, [])));

        $this->game->diplomacy->declareWar($a->id, $b->id);
        $this->assertSame('war_limit', $this->key(fn() => $this->game->diplomacy->declareWar($a->id, $c->id)));
        $acts->perform($a->id, 'plunder', $b->id, []);
        $acts->perform($a->id, 'rally', null, []);
        $acts->perform($b->id, 'plunder', $a->id, []);
        $this->assertSame('needs_war', $this->key(fn() => $acts->perform($a->id, 'plunder', $c->id, [])));

        $this->game->diplomacy->endWar($a->id, $b->id);
        $this->game->diplomacy->declareWar($a->id, $c->id);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM wars WHERE ended_at IS NULL'));
    }

    public function testTheSchemaChecksTheNewSettings(): void
    {
        $c = self::config();
        $this->assertSame([], (new RulesetSchema())->validate($c));
        $c['treaties']['charter']['custom'] = ['defend' => [0.5, 0.1], 'shares' => [0, 1], 'binding_hours' => [0, 999]];
        $c['trade']['requires_treaty'] = ['nosuch'];
        $c['trade']['transport'] = ['wagon' => 5];
        $c['diplomacy']['max_wars'] = 0;
        $c['ruleset_actions']['rally']['requires'] = 'peace';
        $errors = implode("\n", (new RulesetSchema())->validate($c));
        foreach (['treaties.charter.custom.defend', 'treaties.charter.custom.shares', 'treaties.charter.custom.binding_hours',
            'trade.requires_treaty', 'trade.transport.wagon', 'diplomacy.max_wars', 'ruleset_actions.rally.requires'] as $path) {
            $this->assertContains($path, $errors);
        }
    }
}
