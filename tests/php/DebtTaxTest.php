<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TickReport;
use RealmForge\Engine\World;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Engine 0.3.0 part 3, batch 2 (docs/ENGINE_PLAN.md): upkeep debt and the shared tax, on the `test` ruleset
 * (tests/rulesets/test.php).
 *
 * Added here: half of each turn's upkeep must be paid and the rest becomes debt at 10% a day; a `commons` pool of
 * gold takes a shared tax of a fifth of income (between 10% and 30%, drifting up to 5 points a day) and hands half of
 * itself back each day.
 */
final class DebtTaxTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private FixedRandom $random;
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
        $c['upkeep'] = ['due_share' => 0.5, 'interest' => 0.1];
        $c['pools'] = ['commons' => ['resource' => 'gold', 'start' => 0]];
        $c['shared_tax'] = ['pool' => 'commons', 'rate' => 0.2, 'min' => 0.1, 'max' => 0.3, 'drift' => 0.05, 'payout' => 0.5];
        return $c;
    }

    /** @return array<string,mixed> the test ruleset without debt or the shared tax */
    private static function plain(): array
    {
        $c = self::config();
        unset($c['upkeep'], $c['shared_tax']);
        return $c;
    }

    private function play(?array $config = null): void
    {
        $this->random = new FixedRandom([], 0.0);
        $this->game = new Game($this->db(), new ConfigRuleset($config ?? self::config()), static::$config, $this->clock, $this->random);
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

    private function refusal(string $key, callable $run): void
    {
        try {
            $run();
            $this->fail("expected $key");
        } catch (GameError $e) {
            $this->assertSame($key, $e->key);
        }
    }

    /** The amount of the first $event about gold in the report, or 0. */
    private static function gold(TickReport $r, string $event, string $field = 'amount'): int
    {
        foreach ($r->events() as $ev) {
            if ($ev['event'] === $event && ($ev['params']['resource'] ?? 'gold') === 'gold') {
                return (int)$ev['params'][$field];
            }
        }
        return 0;
    }

    private static function soldiers(int $gold, array $debt = [], bool $auto = false): EmpireState
    {
        return new EmpireState(resources: ['gold' => $gold, 'food' => 5000], land: ['hills' => 10], units: ['soldier' => 30],
            race: 'human', debt: $debt, autoPayDebt: $auto);
    }

    // ------------------------------------------------------------------ the formulas

    public function testOnlyTheDueShareMustBePaid(): void
    {
        $r = new ConfigRuleset(self::plain());
        $due = self::gold($r->tick(self::soldiers(1000), new TickContext()), 'upkeep');
        $this->assertTrue($due >= 40, 'hills and soldiers cost gold');

        $debt = new ConfigRuleset(self::plain() + ['upkeep' => ['due_share' => 0.5]]);
        $report = $debt->tick(self::soldiers(1000), new TickContext());
        $half = (int)ceil($due / 2);
        $this->assertSame($half, self::gold($report, 'upkeep'));
        $this->assertSame($due - $half, self::gold($report, 'debt'));
        $this->assertSame(['gold' => $due - $half], $report->state->debt);
        $this->assertFalse($report->has('unpaid'), 'paying the due share is paying');

        $short = $debt->tick(self::soldiers(5), new TickContext());
        $this->assertSame(5, self::gold($short, 'upkeep'));
        $this->assertSame($half - 5, self::gold($short, 'unpaid', 'short'), 'short of the due share');
        $this->assertSame(['gold' => $due - 5], $short->state->debt, 'the shortfall becomes debt too');

        $auto = $debt->tick(self::soldiers(1000, ['gold' => 30], true), new TickContext());
        $this->assertSame($due, self::gold($auto, 'upkeep'), 'auto-pay pays all of it');
        $this->assertSame(30, self::gold($auto, 'debt_paid'));
        $this->assertSame([], $auto->state->debt);

        $without = $r->tick(self::soldiers(5, ['gold' => 30], true), new TickContext());
        $this->assertFalse($without->has('debt'), 'without upkeep rules unpaid upkeep is lost');
        $this->assertSame(['gold' => 30], $without->state->debt);
    }

    public function testTheSharedTaxTakesItsRate(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState(resources: ['gold' => 1000, 'food' => 5000], population: 1000, taxRate: 50, race: 'human');
        $plain = (new ConfigRuleset(self::plain()))->tick($s, new TickContext());
        $income = self::gold($plain, 'taxes');
        $this->assertTrue($income >= 100);
        $report = $r->tick($s, new TickContext());
        $cut = (int)floor($income * 0.2);
        $this->assertSame($cut, self::gold($report, 'shared_tax'));
        $this->assertSame(['commons' => $cut], $report->pools());
        $this->assertSame($plain->state->resource('gold') - $cut + self::gold($plain, 'upkeep') - self::gold($report, 'upkeep'),
            $report->state->resource('gold'));
        $drifted = $r->tick($s, new TickContext(world: new World(sharedTaxRate: 0.3)));
        $this->assertSame((int)floor($income * 0.3), self::gold($drifted, 'shared_tax'), 'the round\'s rate once it drifted');

        $ofUpkeep = self::config();
        $ofUpkeep['shared_tax']['of'] = 'upkeep';
        unset($ofUpkeep['upkeep']);
        $up = (new ConfigRuleset($ofUpkeep))->tick(self::soldiers(1000), new TickContext());
        $this->assertSame((int)floor(self::gold($up, 'upkeep') * 0.2), self::gold($up, 'shared_tax'), 'a share of the upkeep, on top');
    }

    public function testTheSchemaChecksDebtAndTheSharedTax(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem = function (string $path, callable $break): void {
            $c = self::config();
            $break($c);
            $errors = implode("\n", (new RulesetSchema())->validate($c));
            $this->assertContains($path, $errors, "expected a problem at $path");
        };
        $problem('upkeep.due_share', function (array &$c): void { $c['upkeep']['due_share'] = 0; });
        $problem('upkeep.interest', function (array &$c): void { $c['upkeep']['interest'] = 2; });
        $problem('upkeep.grace', function (array &$c): void { $c['upkeep']['grace'] = 1; });
        $problem('shared_tax.pool', function (array &$c): void { $c['shared_tax']['pool'] = 'nope'; });
        $problem('shared_tax.pool must hold the money', function (array &$c): void { $c['pools']['commons']['resource'] = 'food'; });
        $problem('shared_tax.of', function (array &$c): void { $c['shared_tax']['of'] = 'land'; });
        $problem('shared_tax.rate is missing', function (array &$c): void { unset($c['shared_tax']['rate']); });
        $problem('shared_tax.rate must lie', function (array &$c): void { $c['shared_tax']['min'] = 0.25; });
        $problem('shared_tax.payout', function (array &$c): void { $c['shared_tax']['payout'] = 1.5; });
        $problem('shared_tax.weight', function (array &$c): void { $c['shared_tax']['weight'] = 'score'; });
        $problem('shared_tax.cap', function (array &$c): void { $c['shared_tax']['cap'] = 1; });
    }

    // ------------------------------------------------------------------ in play

    public function testPayingDebtAndAutoPay(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->game->empires->change($e->id, function (Empire $x): void {
            $x->state = $x->state->with(['debt' => ['gold' => 300]]);
        });
        $this->assertSame(['gold' => 300], $this->load($e)->debt, 'debt is saved with the empire');
        $gold = $this->load($e)->resource('gold');
        $this->game->empires->payDebt($e->id, 'gold', 100);
        $this->assertSame(['gold' => 200], $this->load($e)->debt);
        $this->assertSame($gold - 100, $this->load($e)->resource('gold'));
        $this->game->empires->payDebt($e->id, 'gold', 999);
        $this->assertSame([], $this->load($e)->debt, 'never more than is owed');
        $this->refusal('no_debt', fn() => $this->game->empires->payDebt($e->id, 'gold', 1));
        $this->refusal('unknown', fn() => $this->game->empires->payDebt($e->id, 'gems', 1));
        $this->game->empires->setAutoPay($e->id, true);
        $this->assertTrue($this->load($e)->autoPayDebt);

        $this->db()->execute('DELETE FROM rounds');
        $this->play(self::plain());
        $bob = $this->newEmpire('bob');
        $this->refusal('no_debt_rules', fn() => $this->game->empires->setAutoPay($bob->id, true));
    }

    public function testTheDailyRunAddsInterestAndSharesTheTax(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->game->empires->change($ann->id, function (Empire $x): void {
            $x->state = $x->state->with(['debt' => ['gold' => 100]]);
        });
        $pools = $this->game->pools ?? throw new \LogicException('no pools');
        $pools->add($this->round, 'commons', 401);
        $gold = [$ann->id => $this->load($ann)->resource('gold'), $bob->id => $this->load($bob)->resource('gold')];
        $this->random->queue(0.05);
        $this->game->daily();
        $this->assertSame(['gold' => 110], $this->load($ann)->debt, '10% interest');
        $this->assertSame($gold[$ann->id] + 200, $this->load($ann)->resource('gold'), 'half of 401 split two ways, and the daily prize');
        $this->assertSame($gold[$bob->id] + 200, $this->load($bob)->resource('gold'));
        $this->assertSame(201, $pools->amount($this->round, 'commons'));
        $this->assertSame(0.25, $this->game->world->of($this->round)->sharedTaxRate, 'drifted up 5 points');
        $this->random->queue(0.05, 0.05);
        $this->game->daily();
        $this->game->world->forget();
        $this->assertSame(0.3, $this->game->world->of($this->round)->sharedTaxRate);
        $this->game->world->forget();
        $this->game->daily();
        $this->game->world->forget();
        $this->assertSame(0.3, $this->game->world->of($this->round)->sharedTaxRate, 'never above max');
        $this->assertSame(3, (int)$this->db()->fetchValue(
            "SELECT COUNT(*) FROM news WHERE subject_id = :e AND event = 'shared_tax_payout'", ['e' => $bob->id]),
            'a private note each day');
        $this->game->roundPurge($this->db(), $this->round);
        $this->assertNull($this->db()->fetchValue('SELECT rate FROM round_shared_tax WHERE round_id = :r', ['r' => $this->round]));
    }

    public function testTurnsRunUpDebtAndTheApiPaysIt(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->game->turns->spend($e->id, null, 2);
        $debt = $this->load($e)->debt['gold'] ?? 0;
        $this->assertTrue($debt > 0, 'half of the upkeep was put off');
        $this->assertTrue($this->game->pools?->amount($this->round, 'commons') > 0, 'the shared tax filled the pool');
        $api = new EmpireApi($this->game);
        $state = $api->state($e->userId);
        $this->assertSame(['gold' => $debt], $state['empire']['debt']);
        $this->assertFalse($state['empire']['auto_pay_debt']);
        $this->assertSame(0.2, $state['shared_tax_rate']);
        $actions = $api->actions();
        ($actions['pay_debt']['run'])($e->userId, ['resource' => 'gold', 'amount' => $debt]);
        ($actions['auto_pay']['run'])($e->userId, ['on' => 1]);
        $state = $api->state($e->userId)['empire'];
        $this->assertSame([], $state['debt']);
        $this->assertTrue($state['auto_pay_debt']);
        $this->game->turns->spend($e->id, null, 1);
        $this->assertSame([], $this->load($e)->debt, 'auto-pay leaves no debt while it can pay');
    }
}
