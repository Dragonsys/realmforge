<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Wallet;
use RealmForge\Shared\Features;
use RealmForge\Shared\Pools\PoolsFeature;
use RealmForge\Shared\Pools\PoolsService;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom
require_once __DIR__ . '/TitlesTest.php'; // MemoryRanked, MemoryBoons

/** A family that is not the empire one: owners and their amounts kept in memory, for the frame's tests. */
final class MemoryPurse implements Purse
{
    /** @var array<string,array<string,int>> owner key => amounts */
    public array $held = [];

    public function change(Owner $owner, callable $change): mixed
    {
        $wallet = new Wallet($this->held[$owner->key()] ?? []);
        $out = $change($wallet);
        $this->held[$owner->key()] = $wallet->amounts();
        return $out;
    }

    public function owners(int $roundId, string $resource): array
    {
        $out = [];
        foreach ($this->held as $key => $amounts) {
            if (($amounts[$resource] ?? 0) > 0) {
                [$kind, $id] = explode(':', $key);
                $out[] = new Owner($kind, (int)$id, $roundId);
            }
        }
        return $out;
    }

    public function resources(): array
    {
        return ['coin', 'gems'];
    }
}

/**
 * Engine 0.3.0 part 3, batch 1 (docs/ENGINE_PLAN.md): the shared-feature frame (src/Shared, config/features.php) and
 * the first shared feature, round pools, on the `test` ruleset (tests/rulesets/test.php).
 *
 * Added here: a `temple_fund` pool of gold starting at 150, collecting a tenth of upkeep and half of action costs,
 * which pays the daily prize; and an `alms` action costing 10 gold each.
 */
final class PoolsTest extends DbTestCase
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
        $c['pools'] = ['temple_fund' => ['resource' => 'gold', 'start' => 150,
            'collects' => ['upkeep' => 0.1, 'actions' => 0.5]]];
        $c['daily_prize'] = ['top' => 2, 'resources' => ['gold' => 100, 'food' => 5], 'pool' => 'temple_fund'];
        $c['ruleset_actions'] = ['alms' => ['params' => ['amount'], 'max_amount' => 5, 'turns' => 0, 'cost' => ['gold' => 10],
            'gives' => ['food' => 3]]];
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

    private function fund(): int
    {
        return ($this->game->pools ?? throw new \LogicException('no pools'))->amount($this->round, 'temple_fund');
    }

    // ------------------------------------------------------------------ the frame

    public function testFeaturesAreAllowedPerFamily(): void
    {
        $this->assertSame(['pools', 'bank', 'daily_titles', 'offers', 'events'], array_keys(Features::all()));
        $this->assertSame(['pools', 'bank', 'daily_titles', 'offers', 'events'], array_keys(Features::allowed('empire')));
        $this->assertSame([], Features::allowed('saga'), 'saga is not listed for pools yet');
        $this->assertSame([], Features::start('empire', static fn(string $k): mixed => null, []),
            'a ruleset without the section leaves the feature off, and needs no adapters for it');
        $on = Features::start('empire', static fn(string $k): mixed => [], [Purse::class => new MemoryPurse(),
            \RealmForge\Shared\Contracts\Ranked::class => new MemoryRanked(), \RealmForge\Shared\Contracts\Boons::class => new MemoryBoons(),
            \RealmForge\Shared\Contracts\Strike::class => new class implements \RealmForge\Shared\Contracts\Strike {
                public function strike(int $roundId, string $event, array $owners, \RealmForge\Core\Random $random): int
                {
                    return 0;
                }
            },
            \RealmForge\Shared\Contracts\Roster::class => new class implements \RealmForge\Shared\Contracts\Roster {
                public function inPlay(int $roundId): array
                {
                    return [];
                }

                public function state(\RealmForge\Shared\Contracts\Owner $owner): ?string
                {
                    return null;
                }

                public function day(int $roundId): int
                {
                    return 1;
                }
            }]);
        $this->assertSame(['pools', 'bank', 'daily_titles', 'offers', 'events'], array_keys($on));
        $this->assertThrows(\LogicException::class, fn() => Features::start('empire', static fn(string $k): mixed => [], []),
            'a family without the adapters a feature needs is refused at start-up');
        $this->assertSame(['pools is a shared feature the saga family may not use'],
            Features::check('saga', ['pools' => ['x' => ['resource' => 'coin']]], ['coin']));
    }

    public function testEveryListedFamilyShipsAndHasItsAdapters(): void
    {
        $families = \RealmForge\Core\GameFamilies::all();
        foreach (Features::all() as $key => $def) {
            foreach ($def['families'] as $family) {
                $this->assertTrue(isset($families[$family]), "$key lists $family, which this checkout ships");
            }
        }
        $this->play();
        $this->assertSame(['pools'], array_keys($this->game->features), 'the empire family starts the pools');
    }

    public function testSharedCodeNamesNoFamily(): void
    {
        $dir = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Shared',
            \FilesystemIterator::SKIP_DOTS));
        $seen = 0;
        foreach ($dir as $file) {
            $code = (string)file_get_contents((string)$file);
            foreach (['Engine', 'Rulesets', 'Controllers', 'Saga', 'Traders'] as $namespace) {
                $this->assertSame(0, preg_match('/RealmForge\\\\+' . $namespace . '\b/', $code),
                    basename((string)$file) . " references RealmForge\\$namespace");
            }
            $seen++;
        }
        $this->assertTrue($seen >= 6, 'src/Shared has its files');
    }

    public function testAnotherFamilyCanUseThePools(): void
    {
        $db = $this->db();
        $this->play(); // a round to hang the pool on; the pool itself knows no empire
        $round = $this->round;
        $purse = new MemoryPurse();
        $pools = new PoolsService($db, ['jackpot' => ['resource' => 'coin', 'start' => 40]], $purse);
        $hero = new Owner('hero', 7, $round, 'Ash');
        $this->assertSame('hero:7', $hero->key());
        $this->assertSame(['jackpot' => 40], $pools->amounts($round), 'made with its start amount when first read');
        $this->assertSame(25, $pools->payOut($hero, 'jackpot', 25));
        $this->assertSame(15, $pools->payOut($hero, 'jackpot', 25), 'never more than the pool holds');
        $this->assertSame(['coin' => 40], $purse->held['hero:7']);
        $pools->add($round, 'jackpot', 9);
        $this->assertSame(9, $pools->amount($round, 'jackpot'));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $pools->add($round, 'nope', 1));
        $this->assertThrows(\InvalidArgumentException::class, fn() => new Owner('Bad Kind', 1, $round));
        $wallet = new Wallet(['coin' => 3]);
        try {
            $wallet->take('coin', 4);
            $this->fail('expected not_enough');
        } catch (GameError $e) {
            $this->assertSame('not_enough', $e->key);
        }
    }

    // ------------------------------------------------------------------ pools in the empire family

    public function testTheSchemaChecksThePools(): void
    {
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem = function (string $path, callable $break): void {
            $c = self::config();
            $break($c);
            $errors = implode("\n", (new RulesetSchema())->validate($c));
            $this->assertContains($path, $errors, "expected a problem at $path");
        };
        $problem('pools must be a list', function (array &$c): void { $c['pools'] = []; });
        $problem('pools.temple_fund.resource', function (array &$c): void { $c['pools']['temple_fund']['resource'] = 'gems'; });
        $problem('pools.temple_fund.start', function (array &$c): void { $c['pools']['temple_fund']['start'] = -1; });
        $problem('pools.temple_fund.collects.taxes', function (array &$c): void { $c['pools']['temple_fund']['collects'] = ['taxes' => 0.1]; });
        $problem('pools.temple_fund.collects.upkeep', function (array &$c): void { $c['pools']['temple_fund']['collects']['upkeep'] = 2; });
        $problem('pools.temple_fund.size', function (array &$c): void { $c['pools']['temple_fund']['size'] = 1; });
        $problem('pools.Fund', function (array &$c): void { $c['pools'] = ['Fund' => ['resource' => 'gold']]; });
        $problem('daily_prize.pool', function (array &$c): void { $c['daily_prize']['pool'] = 'nope'; });
    }

    public function testUpkeepPaysItsShareIntoThePool(): void
    {
        $r = new ConfigRuleset(self::config());
        $s = new EmpireState(resources: ['gold' => 1000, 'food' => 5000], population: 100, land: ['hills' => 10],
            units: ['soldier' => 30], race: 'human');
        $report = $r->tick($s, new TickContext());
        $paid = 0;
        foreach ($report->events() as $ev) {
            if ($ev['event'] === 'upkeep' && $ev['params']['resource'] === 'gold') {
                $paid = (int)$ev['params']['amount'];
            }
        }
        $this->assertTrue($paid >= 40, 'hills and soldiers cost gold');
        $this->assertSame(['temple_fund' => intdiv($paid, 10)], $report->pools());
        unset($s);
        $plain = self::config();
        unset($plain['pools'], $plain['daily_prize']['pool']);
        $this->assertSame([], (new ConfigRuleset($plain))->tick(new EmpireState(resources: ['gold' => 1000],
            land: ['hills' => 10], race: 'human'), new TickContext())->pools(), 'no pools, nothing paid in');
    }

    public function testTurnsAndActionsFillThePool(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $this->assertSame(150, $this->fund(), 'the start amount');
        $gold = $this->load($e)->resource('gold');
        $events = $this->game->turns->spend($e->id, null, 1);
        $upkeep = 0;
        foreach ($events as $ev) {
            if ($ev['event'] === 'upkeep' && $ev['params']['resource'] === 'gold') {
                $upkeep += (int)$ev['params']['amount'];
            }
        }
        $this->assertSame(150 + intdiv($upkeep, 10), $this->fund(), 'a tenth of the gold upkeep');
        $before = $this->fund();
        $this->game->actions->perform($e->id, 'alms', null, ['amount' => 3]);
        $this->assertSame($before + 15, $this->fund(), 'half of the 30 gold the alms cost');
        $this->assertTrue($this->load($e)->resource('gold') < $gold);
    }

    public function testTheDailyPrizeComesOutOfThePool(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->db()->execute('UPDATE empires SET score = 900 WHERE empire_id = :e', ['e' => $ann->id]);
        $gold = [$ann->id => $this->load($ann)->resource('gold'), $bob->id => $this->load($bob)->resource('gold')];
        $food = $this->load($bob)->resource('food');
        $this->game->daily();
        $this->assertSame($gold[$ann->id] + 100, $this->load($ann)->resource('gold'), 'first place: 100 of the 150');
        $this->assertSame($gold[$bob->id] + 50, $this->load($bob)->resource('gold'), 'second place: what is left');
        $this->assertSame($food + 5, $this->load($bob)->resource('food'), 'other prize resources are not from the pool');
        $this->assertSame(0, $this->fund());
    }

    public function testThePoolsShowAndGoWithTheRound(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $api = new EmpireApi($this->game);
        $this->assertSame(['temple_fund' => 150], $api->state($e->userId)['pools']);
        $this->assertSame(['temple_fund' => 150], $this->game->world->of($this->round)->pools);
        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM round_pools WHERE round_id = :r',
            ['r' => $this->round]));
        $plain = self::config();
        unset($plain['pools'], $plain['daily_prize']['pool']);
        $game = new Game($this->db(), new ConfigRuleset($plain), static::$config, $this->clock, new FixedRandom());
        $this->assertNull($game->pools);
        $this->assertSame([], $game->features);
    }

    public function testThePurseChangesAnEmpireInItsTransaction(): void
    {
        $this->play();
        $e = $this->newEmpire('ann');
        $purse = new EmpirePurse($this->game->empires, $this->game->ruleset, $this->db());
        $gold = $this->load($e)->resource('gold');
        $this->assertSame('empire:' . $e->id, EmpirePurse::owner($e)->key());
        $this->assertSame(['empire:' . $e->id], array_map(static fn(Owner $o): string => $o->key(), $purse->owners($this->round, 'gold')));
        $this->assertSame([], $purse->owners($this->round, 'ore'), 'only owners holding some');
        $this->assertSame(80, ($this->game->pools ?? throw new \LogicException())->payOut(EmpirePurse::owner($e), 'temple_fund', 80));
        $this->assertSame($gold + 80, $this->load($e)->resource('gold'));
        try {
            $purse->change(EmpirePurse::owner($e), function (Wallet $w): void {
                $w->add('gold', 5);
                $w->take('gold', 1_000_000_000);
            });
            $this->fail('expected not_enough');
        } catch (GameError $err) {
            $this->assertSame('not_enough', $err->key);
        }
        $this->assertSame($gold + 80, $this->load($e)->resource('gold'), 'a refused change keeps nothing');
        $this->assertThrows(\InvalidArgumentException::class,
            fn() => $purse->change(new Owner('hero', 1, $this->round), static fn(Wallet $w): int => 0));
    }
}
