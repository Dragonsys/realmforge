<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\GameSchedule;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TurnService;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The engine core against a real database, on the made-up `test` ruleset (tests/rulesets/test.php): players,
 * rounds, founding an empire, building, units, the land market, turns, turn accrual, protection and the news.
 *
 * A new human empire there has 1000 gold, 500 food, 100 people, 50 plains and 10 hills (60 acres), 10 soldiers,
 * a 20% tax rate and 50 turns; its score is 60 x 10 + 100 + 10 x 2 = 720.
 */
final class EngineTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->game = new Game($db, EmpireFamily::ruleset('test'), static::$config, new Clock(self::T0));
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player = 'alice', string $race = 'human'): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => $race]);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        /** @var GameError $e */
        return $e;
    }

    // ------------------------------------------------------------------ players and rounds

    public function testPlayersSignUpAndSignIn(): void
    {
        $p = $this->game->players;
        $id = $p->register('alice', 'alice@example.test', 'password-123');
        $this->assertSame($id, $p->authenticate('alice', 'password-123'));
        $this->assertSame($id, $p->authenticate('alice@example.test', 'password-123'), 'by email too');
        $this->assertNull($p->authenticate('alice', 'wrong-password'));
        $this->assertNull($p->authenticate('nobody', 'password-123'));
        $this->assertSame('alice', $p->find($id)['username'] ?? null);
        $this->assertTrue(password_get_info((string)$this->db()->fetchValue('SELECT password_hash FROM users'))['algoName'] === 'bcrypt');

        $this->refusal('username_taken', fn() => $p->register('ALICE', 'other@example.test', 'password-123'));
        $this->refusal('email_taken', fn() => $p->register('bob', 'alice@example.test', 'password-123'));
        $this->refusal('bad_username', fn() => $p->register('a', 'a@example.test', 'password-123'));
        $this->refusal('bad_username', fn() => $p->register('<script>', 's@example.test', 'password-123'));
        $this->refusal('bad_email', fn() => $p->register('carol', 'not-an-email', 'password-123'));
        $this->refusal('bad_password', fn() => $p->register('carol', 'carol@example.test', 'short'));

        $this->db()->execute('UPDATE users SET banned = 1 WHERE user_id = :id', ['id' => $id]);
        $this->assertNull($p->authenticate('alice', 'password-123'), 'a banned player cannot sign in');
        $this->assertNull($p->find($id));
    }

    public function testOneActiveRoundWithAStockedLandMarket(): void
    {
        $r = $this->game->rounds->current();
        $this->assertSame($this->round, $r['round_id'] ?? null);
        $this->assertSame(self::T0 + 30 * 86400, $r['ends_at']);
        $this->assertTrue($this->game->rounds->isOpen($r));
        $this->assertSame(100, $this->game->land->stock($this->round));
        $this->refusal('round_active', fn() => $this->game->rounds->start('Round 2', 30));
        $this->refusal('bad_round_length', fn() => $this->game->rounds->start('Round 2', 0));

        $this->game->clock->advance(30 * 86400);
        $this->assertFalse($this->game->rounds->isOpen($r), 'over once ends_at passes');
    }

    // ------------------------------------------------------------------ empires

    public function testFoundingAnEmpire(): void
    {
        $e = $this->newEmpire();
        $s = $this->reload($e)->state;
        $this->assertSame(['food' => 500, 'gold' => 1000], $s->resources, 'ore 0 is not stored');
        $this->assertSame(['hills' => 10, 'plains' => 50], $s->land);
        $this->assertSame(['soldier' => 10], $s->units);
        $this->assertSame(100, $s->population);
        $this->assertSame('human', $s->race);
        $this->assertSame('calm', $s->unrest);
        $this->assertSame(20, $s->taxRate);
        $this->assertSame(50, $e->turns);
        $this->assertSame(720, $e->score);
        $this->assertSame(20, $this->game->protection->remaining($e));

        $feed = $this->game->news->feed($this->round);
        $this->assertSame('founded', $feed[0]['event']);
        $this->assertSame('Aliceria', $feed[0]['params']['empire']);

        $bob = $this->game->players->register('bob', 'bob@example.test', 'password-123');
        $this->refusal('name_taken', fn() => $this->game->empires->create($this->round, $bob, 'Aliceria', ['race' => 'elf']));
        $this->refusal('bad_choice', fn() => $this->game->empires->create($this->round, $bob, 'Bobland', []));
        $this->refusal('bad_choice', fn() => $this->game->empires->create($this->round, $bob, 'Bobland', ['race' => 'troll']));
        $this->refusal('bad_empire_name', fn() => $this->game->empires->create($this->round, $bob, '<b>', ['race' => 'elf']));
        $this->refusal('has_empire', fn() => $this->game->empires->create($this->round, $e->userId, 'Again', ['race' => 'elf']));
    }

    public function testBuildingFollowsTheRules(): void
    {
        $e = $this->newEmpire();
        $this->refusal('cannot_build', fn() => $this->game->empires->build($e->id, 'temple', 1));   // needs a house
        $this->refusal('cannot_build', fn() => $this->game->empires->build($e->id, 'grove', 1));    // elves only
        $this->refusal('unknown', fn() => $this->game->empires->build($e->id, 'castle', 1));
        $this->refusal('bad_count', fn() => $this->game->empires->build($e->id, 'house', 0));

        $after = $this->game->empires->build($e->id, 'house', 2);
        $this->assertSame(800, $after->state->resource('gold'));
        $this->assertSame(730, $after->score, 'houses score 5 each');
        $this->assertSame(['house' => 2], $this->reload($e)->state->buildings);

        $this->game->empires->build($e->id, 'barracks', 1);
        $err = $this->refusal('cannot_build', fn() => $this->game->empires->build($e->id, 'temple', 1));
        $this->assertSame('excluded', $err->params['reason']);
        $err = $this->refusal('not_enough', fn() => $this->game->empires->build($e->id, 'house', 10));
        $this->assertSame(['resource' => 'gold', 'need' => 1000, 'have' => 300], $err->params);
        $this->assertSame(300, $this->reload($e)->state->resource('gold'), 'a refused build costs nothing');
    }

    public function testElvesBuildOneGroveAtMost(): void
    {
        $e = $this->newEmpire('erin', 'elf');
        $this->refusal('cannot_build', fn() => $this->game->empires->build($e->id, 'grove', 2));
        $this->game->empires->build($e->id, 'grove', 1);
        $err = $this->refusal('cannot_build', fn() => $this->game->empires->build($e->id, 'grove', 1));
        $this->assertSame('max', $err->params['reason']);
    }

    public function testTrainingAndReleasingUnits(): void
    {
        $e = $this->newEmpire();
        $after = $this->game->military->train($e->id, 'soldier', 5);
        $this->assertSame(15, $after->state->units['soldier']);
        $this->assertSame(750, $after->state->resource('gold'));
        $this->refusal('wrong_race', fn() => $this->game->military->train($e->id, 'archer', 1));
        $this->refusal('not_enough', fn() => $this->game->military->train($e->id, 'soldier', 100));

        $after = $this->game->military->release($e->id, 'soldier', 4);
        $this->assertSame(11, $after->state->units['soldier']);
        $this->assertSame(850, $after->state->resource('gold'), 'half of 4 x 50 back');
        $this->refusal('too_few', fn() => $this->game->military->release($e->id, 'soldier', 12));
        $this->game->military->train($e->id, 'spy', 1);
        $after = $this->game->military->release($e->id, 'spy', 1);
        $this->assertSame(820, $after->state->resource('gold'), 'a spy has no sell value');
        $this->assertSame(['soldier' => 11], $after->state->units, 'none left is not stored');
    }

    public function testTaxRate(): void
    {
        $e = $this->newEmpire();
        $this->assertSame(35, $this->game->empires->setTaxRate($e->id, 35)->state->taxRate);
        $this->refusal('bad_tax_rate', fn() => $this->game->empires->setTaxRate($e->id, 51));
    }

    public function testAFailedChangeLeavesNoTrace(): void
    {
        $e = $this->newEmpire();
        $this->assertThrows(\RuntimeException::class, fn() => $this->game->empires->change($e->id, function (Empire $x): void {
            $x->state = $x->state->with(['population' => 1]);
            $x->turns = 0;
            throw new \RuntimeException('crash halfway');
        }));
        $again = $this->reload($e);
        $this->assertSame(100, $again->state->population);
        $this->assertSame(50, $again->turns);
    }

    // ------------------------------------------------------------------ the land market

    public function testBuyingLand(): void
    {
        $e = $this->newEmpire();
        $this->assertSame(110, $this->game->land->price($e), '50 + 60 acres owned');
        $this->refusal('not_enough', fn() => $this->game->land->buy($e->id, 'plains', 10));
        $this->refusal('unknown', fn() => $this->game->land->buy($e->id, 'swamp', 1));

        $after = $this->game->land->buy($e->id, 'plains', 5);
        $this->assertSame(55, $after->state->land['plains']);
        $this->assertSame(450, $after->state->resource('gold'));
        $this->assertSame(95, $this->game->land->stock($this->round));
        $this->assertSame(115, $this->game->land->price($after), 'dearer as the empire grows');
        $this->assertSame(5, $this->game->land->allowance($after));
        $err = $this->refusal('market_limit', fn() => $this->game->land->buy($e->id, 'hills', 6));
        $this->assertSame(5, $err->params['acres']);

        $this->game->turns->spend($e->id, null, 1);
        $this->assertSame(10, $this->game->land->allowance($this->reload($e)), 'a new turn, a new allowance');
    }

    public function testNewcomersCanAlwaysBuyStarterLand(): void
    {
        $e = $this->newEmpire();
        $this->db()->execute('UPDATE land_market SET stock = 2');
        $after = $this->game->land->buy($e->id, 'plains', 5);
        $this->assertSame(0, $this->game->land->stock($this->round), '2 from the stock');
        $this->assertSame(3, $after->starterBought, '3 starter acres from outside it');
        $this->assertSame(17, $this->game->land->starterLeft($after));

        $this->db()->execute('UPDATE empires SET turns_used = 20, market_turn = -1');
        $done = $this->reload($e);
        $this->assertSame(0, $this->game->land->starterLeft($done), 'only while protected');
        $err = $this->refusal('market_empty', fn() => $this->game->land->buy($e->id, 'plains', 1));
        $this->assertSame(0, $err->params['acres']);
    }

    public function testTheMarketRefillsEachHour(): void
    {
        $this->assertSame(1, $this->game->land->refill(1, self::T0));
        $this->assertSame(102, $this->game->land->stock($this->round), '48 a day is 2 an hour');
        $this->game->land->refill(1000, self::T0);
        $this->assertSame(200, $this->game->land->stock($this->round), 'never above max_stock');
    }

    // ------------------------------------------------------------------ turns

    public function testSpendingTurnsRunsOneTickEach(): void
    {
        $e = $this->newEmpire();
        $expected = $e->state;
        $rules = $this->game->ruleset;
        for ($i = 0; $i < 3; $i++) {
            $expected = $rules->tick($expected, new TickContext('farm', 1.0, true, self::T0))->state;
        }
        $events = $this->game->turns->spend($e->id, 'farm', 3);

        $after = $this->reload($e);
        $this->assertSame(47, $after->turns);
        $this->assertSame(3, $after->turnsUsed);
        $this->assertSame(self::T0, $after->lastTurnAt);
        $this->assertSame($expected->population, $after->state->population);
        $this->assertSame(array_filter($expected->resources), $after->state->resources);
        $this->assertSame($rules->score($expected), $after->score);
        $this->assertSame(17, $this->game->protection->remaining($after));

        $taxes = array_values(array_filter($events, static fn(array $x): bool => $x['event'] === 'taxes'));
        $this->assertCount(1, $taxes, 'events of the three ticks are added up');
        $this->assertSame('turns', $this->game->news->forSubject($this->round, $e->id)[0]['event']);
    }

    public function testTurnRefusals(): void
    {
        $e = $this->newEmpire();
        $this->refusal('unknown', fn() => $this->game->turns->spend($e->id, 'dance', 1));
        $this->refusal('bad_count', fn() => $this->game->turns->spend($e->id, 'farm', 0));
        $this->refusal('bad_count', fn() => $this->game->turns->spend($e->id, 'farm', TurnService::MAX_AT_ONCE + 1));
        $err = $this->refusal('no_turns', fn() => $this->game->turns->spend($e->id, 'farm', 51));
        $this->assertSame(['need' => 51, 'have' => 50], $err->params);
        $this->assertSame(0, $this->reload($e)->turnsUsed, 'nothing was spent');
    }

    public function testExploringAddsLand(): void
    {
        $e = $this->newEmpire();
        $events = $this->game->turns->spend($e->id, 'explore', 2);
        $this->assertSame(60, $this->reload($e)->state->land['plains'], '5 acres a turn');
        $explored = array_values(array_filter($events, static fn(array $x): bool => $x['event'] === 'explored'));
        $this->assertSame(10, $explored[0]['params']['acres']);
    }

    public function testTurnsAccrueUpToTheCap(): void
    {
        $e = $this->newEmpire();
        $this->assertSame(60, $this->game->turns->accrualMinutes(), '24 turns a day');
        $this->assertSame(1, $this->game->turns->accrue(1));
        $this->assertSame(51, $this->reload($e)->turns);
        $this->game->turns->accrue(500);
        $this->assertSame(100, $this->reload($e)->turns, 'banked up to max_turns');
        $this->assertSame(1, $this->game->turns->accrue(1), 'a full bank plays the turn it would lose, then takes it (#141)');
        $this->assertSame(100, $this->reload($e)->turns);

        $this->db()->execute('UPDATE empires SET turns = 0');
        $this->game->clock->advance(31 * 86400);
        $this->assertSame(0, $this->game->turns->accrue(1), 'no turns once the round is over');
    }

    public function testTheSchedulerRunsTheGameTasks(): void
    {
        $e = $this->newEmpire();
        $scheduler = GameSchedule::build($this->db(), static::$config, $this->game);
        $this->assertSame(['housekeeping', 'backup', 'rounds', 'turns', 'orders', 'attacks', 'ops', 'land_market', 'daily', 'computer_players', 'market'], $scheduler->taskNames());
        $result = $scheduler->forceRun('turns');
        $this->assertSame('success', $result['status'], json_encode($result));
        $this->assertSame(51, $this->reload($e)->turns);
        $this->assertSame('success', $scheduler->forceRun('land_market')['status']);
        $this->assertSame(102, $this->game->land->stock($this->round));
    }

    public function testRankings(): void
    {
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->empires->build($b->id, 'house', 1);
        $rows = $this->game->store->rankings($this->round);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($rows, 'name'));
        $this->assertSame([1, 2], array_column($rows, 'rank'));
        $this->assertSame(60, $rows[0]['land']);
        $this->assertSame($a->id, $rows[1]['empire_id']);
    }

    public function testEventsAreAddedUp(): void
    {
        $sum = TurnService::sum([
            ['event' => 'produced', 'params' => ['target' => 'food', 'amount' => 10]],
            ['event' => 'produced', 'params' => ['target' => 'ore', 'amount' => 3]],
            ['event' => 'produced', 'params' => ['target' => 'food', 'amount' => 12]],
            ['event' => 'population', 'params' => ['change' => 5, 'capacity' => 110]],
            ['event' => 'population', 'params' => ['change' => 4, 'capacity' => 110]],
            ['event' => 'unrest_worse', 'params' => ['level' => 'uneasy']],
            ['event' => 'unrest_worse', 'params' => ['level' => 'angry']],
        ]);
        $this->assertSame([
            ['event' => 'produced', 'params' => ['target' => 'food', 'amount' => 22]],
            ['event' => 'produced', 'params' => ['target' => 'ore', 'amount' => 3]],
            ['event' => 'population', 'params' => ['change' => 9, 'capacity' => 110]],
            ['event' => 'unrest_worse', 'params' => ['level' => 'angry']],
        ], $sum);
    }

    // ------------------------------------------------------------------ a ruleset without land, units or buildings

    public function testARulesetWithNoLandUnitsOrBuildingsPlays(): void
    {
        $bare = new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/bare.php'), static::$config,
            new Clock(self::T0));
        $this->assertFalse($bare->land->enabled(), 'no land market');
        $this->db()->execute('DELETE FROM rounds');
        $round = $bare->rounds->start('Bare round', 7);
        $this->assertNull($this->db()->fetchValue('SELECT stock FROM land_market WHERE round_id = :r', ['r' => $round]));
        $user = $bare->players->register('bob', 'bob@example.test', 'password-123');
        $e = $bare->empires->create($round, $user, 'Bareland', []);
        $bare->turns->spend($e->id, 'pray', 3);
        $after = $bare->store->load($e->id) ?? throw new \LogicException('gone');
        $this->assertSame(7, $after->turns);
        $this->assertTrue($after->state->population > 100);
        $this->assertSame('Bareland', $bare->rankings($round, 10)[0]['name']);
        $this->assertSame('Bareland', $bare->news->feed($round)[0]['subject'], 'the news keeps the name');
        $this->refusal('unknown', fn() => $bare->turns->spend($e->id, 'explore', 1));
        $this->assertSame(['backup', 'rounds', 'daily', 'computer_players'], $this->scheduledTasks($bare), 'only what every game has and the computer players task; no land market to refill');
    }

    /** @return list<string> the family's own timed tasks */
    private function scheduledTasks(Game $game): array
    {
        $scheduler = GameSchedule::build($this->db(), static::$config, $game);
        return array_values(array_diff(array_keys($scheduler->status()), ['housekeeping', 'turns']));
    }
}
