<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * 0.3.0 part 6 batch 1 on the `test` ruleset (tests/rulesets/test.php): soldiers may be traded (`trade: true`),
 * archers may not; `protection.blocks` with trade, aid and market; and an onTransfer hook (TransitRuleset) that loses
 * a tenth of the gold in a deal on the way, and turns aid's food into half as much.
 */
final class TradeProtectionTest extends DbTestCase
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
    private static function config(bool $blocks = false): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['units']['soldier']['trade'] = true;
        if ($blocks) {
            $c['protection'] = ['blocks' => ['attack', 'ops', 'trade', 'aid', 'market']];
        }
        return $c;
    }

    private function play(ConfigRuleset $ruleset): void
    {
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player, bool $protected = false): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        if (!$protected) {
            $this->db()->execute('UPDATE empires SET turns_used = 20, turns = 20 WHERE empire_id = :id', ['id' => $e->id]);
        }
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function key(callable $f): string
    {
        $e = $this->assertThrows(GameError::class, $f);
        return $e instanceof GameError ? $e->key : '';
    }

    public function testTradableUnitsGoInDealsAndListings(): void
    {
        $this->play(new ConfigRuleset(self::config()));
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $t = $this->game->trade;
        $this->assertSame('unknown', $this->key(fn() => $t->offer($a->id, $b->id, ['archer' => 1], ['gold' => 10])));
        $deal = $t->offer($a->id, $b->id, ['soldier' => 3], ['gold' => 100]);
        $this->assertSame(7, $this->reload($a)->state->units['soldier'], 'the soldiers leave at once');
        $t->accept($b->id, $deal);
        $this->assertSame(13, $this->reload($b)->state->units['soldier']);
        $this->assertSame(1000 - 100, $this->reload($b)->state->resource('gold'));

        $m = $this->game->market;
        $order = $m->list($a->id, 'soldier', 2, 40);
        $this->assertSame(5, $this->reload($a)->state->units['soldier']);
        $m->buyListing($b->id, $order, 1);
        $this->assertSame(14, $this->reload($b)->state->units['soldier']);
        $m->cancel($a->id, $order);
        $this->assertSame(6, $this->reload($a)->state->units['soldier'], 'what was not sold comes back');
        $this->assertSame('not_for_sale', $this->key(fn() => $m->list($a->id, 'archer', 1, 40)));
    }

    public function testProtectionBlocksWhatTheRulesetSays(): void
    {
        // by default protection keeps empires from attacks and ops only
        $this->play(new ConfigRuleset(self::config()));
        $a = $this->newEmpire('ann', true);
        $b = $this->newEmpire('bob');
        $this->game->trade->offer($a->id, $b->id, ['gold' => 10], ['food' => 10]);
        $this->game->market->buy($a->id, 'ore', 1);

        $this->setUp();
        $this->play(new ConfigRuleset(self::config(true)));
        $a = $this->newEmpire('ann', true);
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('cal');
        $this->assertSame('protected_trade', $this->key(fn() => $this->game->trade->offer($a->id, $b->id, ['gold' => 10], ['food' => 10])));
        $this->assertSame('partner_protected_trade', $this->key(fn() => $this->game->trade->offer($b->id, $a->id, ['gold' => 10], ['food' => 10])));
        $this->assertSame('protected_market', $this->key(fn() => $this->game->market->buy($a->id, 'ore', 1)));
        $this->assertSame('protected_market', $this->key(fn() => $this->game->market->list($a->id, 'food', 10, 5)));
        $this->game->market->buy($b->id, 'ore', 1);

        $d = $this->game->diplomacy;
        $d->accept($a->id, $d->propose($b->id, $a->id, 'peace'));
        $this->assertSame('partner_protected_aid', $this->key(fn() => $d->sendAid($b->id, $a->id, ['food' => 10], [])));
        $this->assertSame('protected_aid', $this->key(fn() => $d->sendAid($a->id, $b->id, ['food' => 10], [])));
        $d->accept($c->id, $d->propose($b->id, $c->id, 'peace'));
        $d->sendAid($b->id, $c->id, ['food' => 10], []);
    }

    public function testTheTransferHookChangesWhatArrives(): void
    {
        $this->play(new TransitRuleset(self::config()));
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $deal = $this->game->trade->offer($a->id, $b->id, ['gold' => 100], ['food' => 50]);
        $bobGold = $this->reload($b)->state->resource('gold');
        $annFood = $this->reload($a)->state->resource('food');
        $this->game->trade->accept($b->id, $deal);
        $this->assertSame($bobGold + 90, $this->reload($b)->state->resource('gold'), 'a tenth of the gold is lost on the way');
        $this->assertSame($annFood + 50, $this->reload($a)->state->resource('food'));

        $d = $this->game->diplomacy;
        $d->accept($b->id, $d->propose($a->id, $b->id, 'peace'));
        $food = $this->reload($b)->state->resource('food');
        $d->sendAid($a->id, $b->id, ['food' => 40], ['soldier' => 2]);
        $this->assertSame($food + 20, $this->reload($b)->state->resource('food'), 'aid\'s food arrives halved');
        $this->assertSame(12, $this->reload($b)->state->units['soldier']);
    }

    public function testTheSchemaChecksTheNewSettings(): void
    {
        $c = self::config(true);
        $this->assertSame([], (new RulesetSchema())->validate($c));
        $c['protection'] = ['blocks' => ['attack', 'trading']];
        $c['units']['archer']['trade'] = 'yes';
        $errors = implode("\n", (new RulesetSchema())->validate($c));
        $this->assertContains('protection.blocks', $errors);
        $this->assertContains('units.archer.trade', $errors);
    }
}

/** Loses a tenth of a deal's gold on the way, and halves the food in aid. */
final class TransitRuleset extends ConfigRuleset
{
    public function onTransfer(array $goods, EmpireState $from, EmpireState $to, string $kind): array
    {
        if ($kind === 'deal' && isset($goods['gold'])) {
            $goods['gold'] = (int)floor($goods['gold'] * 0.9);
        }
        if ($kind === 'aid' && isset($goods['food'])) {
            $goods['food'] = intdiv($goods['food'], 2);
        }
        return ['goods' => $goods, 'to' => $to];
    }
}
