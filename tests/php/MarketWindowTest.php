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
 * 0.3.0 part 6 batch 2 on the `test` ruleset (tests/rulesets/test.php): the land market's allowance of 10 acres
 * resets each hour (`window_minutes: 60`) instead of each turn; listings can't be taken down (`trade.withdraw: false`);
 * and the round may train 5 soldiers a day (`military.market`).
 */
final class MarketWindowTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000 - 1_800_000_000 % 86400 + 3600;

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
        $c['land']['market']['window_minutes'] = 60;
        $c['trade']['withdraw'] = false;
        $c['military']['market'] = ['soldier' => 5];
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
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20, turns = 20 WHERE empire_id = :id', ['id' => $e->id]);
        $this->game->empires->change($e->id, static function (Empire $x): void {
            $x->state = $x->state->with(['resources' => ['gold' => 100_000] + $x->state->resources]);
        });
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function key(callable $f): string
    {
        $e = $this->assertThrows(GameError::class, $f);
        return $e instanceof GameError ? $e->key : '';
    }

    public function testTheLandAllowanceResetsOnItsWindow(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $land = $this->game->land;
        $this->assertSame(self::T0 + 3600, $land->resetsAt());
        $land->buy($a->id, 'plains', 10);
        $this->assertSame('market_limit_window', $this->key(fn() => $land->buy($a->id, 'plains', 1)));
        $this->game->turns->spend($a->id, 'farm', 1);
        $this->assertSame(0, $land->allowance($this->game->store->load($a->id) ?? $a), 'a turn does not reset a window');

        $this->clock->set(self::T0 + 3600);
        $this->assertSame(10, $land->allowance($this->game->store->load($a->id) ?? $a));
        $land->buy($a->id, 'plains', 10);
    }

    public function testAListingStaysUpUntilItSellsOrRunsOut(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $m = $this->game->market;
        $food = $this->game->store->load($a->id)?->state->resource('food') ?? 0;
        $order = $m->list($a->id, 'food', 50, 3);
        $this->assertSame('listing_fixed', $this->key(fn() => $m->cancel($a->id, $order)));
        $this->clock->set(self::T0 + 25 * 3600);
        $m->expire();
        $this->assertTrue(($this->game->store->load($a->id)?->state->resource('food') ?? 0) >= $food, 'an expired listing still comes back');
    }

    public function testTheRoundSharesADailySupplyOfUnits(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('bob');
        $mil = $this->game->military;
        $this->assertSame(5, $mil->supplyLeft($this->round, 'soldier'));
        $this->assertSame(null, $mil->supplyLeft($this->round, 'spy'), 'spies have no daily supply');
        $mil->train($a->id, 'soldier', 3);
        $this->assertSame('unit_supply', $this->key(fn() => $mil->train($b->id, 'soldier', 3)));
        $mil->train($b->id, 'soldier', 2);
        $this->assertSame(0, $mil->supplyLeft($this->round, 'soldier'));
        $this->assertSame(12, $this->game->store->load($b->id)?->state->units['soldier']);
        $mil->train($b->id, 'spy', 20);

        $this->clock->set(self::T0 + 86400);
        $this->assertSame(5, $mil->supplyLeft($this->round, 'soldier'), 'a new day, a new supply');
        $mil->train($a->id, 'soldier', 5);
    }

    public function testTheSchemaChecksTheNewSettings(): void
    {
        $c = self::config();
        $this->assertSame([], (new RulesetSchema())->validate($c));
        $c['land']['market']['window_minutes'] = 0;
        $c['trade']['withdraw'] = 'no';
        $c['military']['market'] = ['wagon' => 5, 'soldier' => -1];
        $errors = implode("\n", (new RulesetSchema())->validate($c));
        foreach (['land.market.window_minutes', 'trade.withdraw', 'military.market.wagon', 'military.market.soldier'] as $path) {
            $this->assertContains($path, $errors);
        }
    }
}
