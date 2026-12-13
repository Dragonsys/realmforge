<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Scheduler;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Shared\Bank\BankFeature;
use RealmForge\Shared\Bank\BankService;
use RealmForge\Shared\Contracts\Owner;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom
require_once __DIR__ . '/PoolsTest.php';  // MemoryPurse

/**
 * Engine 0.3.0 part 3, batch 3 (docs/ENGINE_PLAN.md): the bank, a shared feature, on the `test` ruleset
 * (tests/rulesets/test.php).
 *
 * Added here: a `deposits` resource, safe from theft; a savings account moving gold into deposits and back with a
 * 10% fee; 10% interest on deposits every 24 hours, at most 50 at a time; and a two-day bond paying 20%, less 5 points
 * for each 100 gold in the treasury pool (never below 5%).
 */
final class BankTest extends DbTestCase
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
        $c['resources']['deposits'] = ['start' => 0, 'safe' => true];
        $c['pools'] = ['treasury' => ['resource' => 'gold']];
        $c['bank'] = [
            'accounts' => ['savings' => ['from' => 'gold', 'to' => 'deposits', 'fee' => 0.1]],
            'interest' => ['deposits' => ['rate' => 0.1, 'every' => 24, 'cap' => 50]],
            'holdings' => ['bond' => ['resource' => 'gold', 'term' => 2, 'rate' => 0.2,
                'floats' => ['pool' => 'treasury', 'per' => 100, 'step' => -0.05, 'min' => 0.05]]],
        ];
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

    private function bank(): BankService
    {
        return $this->game->bankOrFail();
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

    // ------------------------------------------------------------------ the rules

    public function testTheSchemaChecksTheBank(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem = function (string $path, callable $break): void {
            $c = self::config();
            $break($c);
            $errors = implode("\n", (new RulesetSchema())->validate($c));
            $this->assertContains($path, $errors, "expected a problem at $path");
        };
        $problem('bank must be a list', function (array &$c): void { $c['bank'] = []; });
        $problem('bank.loans', function (array &$c): void { $c['bank']['loans'] = []; });
        $problem('bank.accounts.savings.to', function (array &$c): void { $c['bank']['accounts']['savings']['to'] = 'gems'; });
        $problem('bank.accounts.savings.to must differ', function (array &$c): void { $c['bank']['accounts']['savings']['to'] = 'gold'; });
        $problem('bank.accounts.savings.fee', function (array &$c): void { $c['bank']['accounts']['savings']['fee'] = 1; });
        $problem('bank.interest.gems', function (array &$c): void { $c['bank']['interest']['gems'] = ['rate' => 0.1, 'every' => 1]; });
        $problem('bank.interest.deposits.every', function (array &$c): void { $c['bank']['interest']['deposits']['every'] = 0; });
        $problem('bank.holdings.bond.term', function (array &$c): void { unset($c['bank']['holdings']['bond']['term']); });
        $problem('bank.holdings.bond.floats.pool', function (array &$c): void { unset($c['pools']); });
        $problem('resources.deposits.safe', function (array &$c): void { $c['resources']['deposits']['safe'] = 'yes'; });
        $problem('ops.pilfer.resource is safe', function (array &$c): void {
            $c['ops']['pilfer']['resource'] = 'deposits';
        });
        $this->assertSame(['bank is a shared feature the saga family may not use'],
            \RealmForge\Shared\Features::check('saga', ['bank' => ['accounts' => []]], ['coin']));
    }

    public function testAnotherFamilyCanBank(): void
    {
        $this->play(); // a round for the holdings; the bank itself knows no empire
        $purse = new MemoryPurse();
        $bank = new BankService($this->db(), ['accounts' => ['vault' => ['from' => 'coin', 'to' => 'gems', 'rate' => 0.5]],
            'holdings' => ['note' => ['resource' => 'coin', 'term' => 1, 'rate' => 0.5]]], $purse, $this->clock);
        $hero = new Owner('hero', 3, $this->round);
        $purse->held['hero:3'] = ['coin' => 100];
        $this->assertSame(20, $bank->deposit($hero, 'vault', 40), '40 coin at 0.5 a gem');
        $this->assertSame(['coin' => 60, 'gems' => 20], $purse->held['hero:3']);
        $this->assertSame(20, $bank->withdraw($hero, 'vault', 10), 'and back at 2 coin a gem');
        $id = $bank->invest($hero, 'note', 50);
        $this->clock->advance(86400);
        $this->assertSame(['paid' => 75, 'interest' => 25, 'resource' => 'coin', 'early' => false], $bank->cashIn($hero, $id));
        $this->assertSame(['coin' => 105, 'gems' => 10], $purse->held['hero:3']);
    }

    // ------------------------------------------------------------------ the empire family

    public function testDepositsAndWithdrawals(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $owner = EmpirePurse::owner($e);
        $gold = $this->load($e)->resource('gold');
        $this->assertSame(90, $this->bank()->deposit($owner, 'savings', 100), 'less the 10% fee');
        $this->assertSame($gold - 100, $this->load($e)->resource('gold'));
        $this->assertSame(90, $this->load($e)->resource('deposits'));
        $this->assertSame(81, $this->bank()->withdraw($owner, 'savings', 90));
        $this->assertSame($gold - 19, $this->load($e)->resource('gold'));
        $this->refusal('not_enough', fn() => $this->bank()->withdraw($owner, 'savings', 1));
        $this->refusal('unknown', fn() => $this->bank()->deposit($owner, 'vault', 1));
        $this->refusal('bad_count', fn() => $this->bank()->deposit($owner, 'savings', 0));
    }

    public function testHoldingsPayTheirRateAtTheEndOfTheirTerm(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $owner = EmpirePurse::owner($e);
        $gold = $this->load($e)->resource('gold');
        $this->assertSame(0.2, $this->bank()->holdingRate($this->round, 'bond'));
        $early = $this->bank()->invest($owner, 'bond', 100);
        ($this->game->pools ?? throw new \LogicException())->add($this->round, 'treasury', 250);
        $this->assertSame(0.1, $this->bank()->holdingRate($this->round, 'bond'), 'two hundreds in the treasury: 10 points less');
        $this->game->pools->add($this->round, 'treasury', 1000);
        $this->assertSame(0.05, $this->bank()->holdingRate($this->round, 'bond'), 'never below min');
        $this->assertSame(['paid' => 100, 'interest' => 0, 'resource' => 'gold', 'early' => true],
            $this->bank()->cashIn($owner, $early), 'cashed in early: no interest');
        $id = $this->bank()->invest($owner, 'bond', 100);
        $this->assertSame(0.05, $this->bank()->holdings($owner)[0]['rate'], 'the rate on the day it was bought');
        $this->refusal('not_held', fn() => $this->bank()->cashIn(EmpirePurse::owner($this->newEmpire('bob')), $id));
        $this->clock->advance(2 * 86400);
        $this->assertSame(105, $this->bank()->cashIn($owner, $id)['paid']);
        $this->assertSame($gold + 5, $this->load($e)->resource('gold'));
        $this->assertSame([], $this->bank()->holdings($owner));
    }

    public function testTheBanksOwnTaskPaysInterest(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->bank()->deposit(EmpirePurse::owner($ann), 'savings', 1000);
        $this->bank()->deposit(EmpirePurse::owner($bob), 'savings', 100);
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        $this->assertTrue(in_array('bank_interest', $scheduler->taskNames(), true));
        $this->assertSame(0, $this->bank()->payInterest($this->round), 'the first run starts the clock');
        $this->clock->advance(23 * 3600);
        $this->assertSame(0, $this->bank()->payInterest($this->round));
        $this->clock->advance(3600);
        $this->assertSame(2, $this->bank()->payInterest($this->round));
        $this->assertSame(900 + 50, $this->load($ann)->resource('deposits'), 'capped at 50');
        $this->assertSame(90 + 9, $this->load($bob)->resource('deposits'));
        $this->assertSame(0, $this->bank()->payInterest($this->round), 'not again until 24 hours more');
    }

    public function testSafeResourcesCannotBeTaken(): void
    {
        $c = self::config();
        $c['attack_types']['plunder'] = ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'resources', 'share' => 0.5];
        $r = new ConfigRuleset($c);
        $out = $r->battleOutcome('plunder', ['won' => true], 0.5, new EmpireState(),
            new EmpireState(resources: ['gold' => 100, 'deposits' => 100]));
        $this->assertSame(['gold' => 50], $out['gains']);
        $this->assertSame(100, $out['defender']->resource('deposits'));
    }

    public function testTheApiBanksAndThePagesShowIt(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $api = new EmpireApi($this->game);
        $actions = $api->actions();
        $this->assertSame(['received' => 45], ($actions['deposit']['run'])($e->userId, ['account' => 'savings', 'amount' => 50]));
        $this->assertSame(['received' => 40], ($actions['withdraw']['run'])($e->userId, ['account' => 'savings', 'amount' => 45]));
        $id = ($actions['invest']['run'])($e->userId, ['holding' => 'bond', 'amount' => 10])['holding_id'];
        $bank = $api->state($e->userId)['bank'];
        $this->assertSame(['bond' => 0.2], $bank['rates']);
        $this->assertSame($id, $bank['holdings'][0]['id']);
        $this->assertSame(10, ($actions['cash_in']['run'])($e->userId, ['holding' => $id])['paid']);
        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM bank_holdings'));

        $plain = self::config();
        unset($plain['bank']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, new FixedRandom());
        $this->assertNull($game->bank);
        $this->refusal('no_bank', fn() => $game->bankOrFail());
        $this->assertSame(BankFeature::KEY, 'bank');
    }
}
