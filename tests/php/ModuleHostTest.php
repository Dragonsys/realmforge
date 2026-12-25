<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\ModuleContext;
use RealmForge\Core\ModuleError;
use RealmForge\Core\Modules;
use RealmForge\Core\Play;
use RealmForge\Core\View;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Module API 2, batch 1 (docs/ENGINE_PLAN.md, 0.4.0 part 5): the host, `Play`, the ruleset's `modules` limits, the state
 * a module keeps between moves, and the API version rules. The module on API 2 is the fixture tests/modules/bettor,
 * which plays whatever move a test hands it; chronicle stays on API 1 (ModulesTest runs it inside a game).
 */
final class ModuleHostTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const FIXTURES = __DIR__ . '/../modules';

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;
    /** One folder for the whole class: a module's class is declared once per process, from the first path it loads from. */
    private static string $dir = '';
    /** @var object the fixture module, loaded into the current game (Bettor::run() plays a move) */
    private object $bettor;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rf_host_' . bin2hex(random_bytes(4));
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$dir);
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['rounds', 'users', 'modules', 'module_state'] as $table) {
            $db->execute("DELETE FROM $table");
        }
        $db->execute("DELETE FROM schema_migrations WHERE name LIKE 'module/%'");
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
        self::copy(self::FIXTURES . '/bettor', self::$dir . '/bettor');
        self::copy(__DIR__ . '/../../modules/chronicle', self::$dir . '/chronicle');
    }

    private function modules(): Modules
    {
        return new Modules($this->db(), $this->clock, ['modules' => ['dir' => self::$dir, 'verify' => false]], 'empire', 'test');
    }

    /**
     * The test ruleset with the `modules` section given, and other sections laid over it.
     * @param array<string,mixed> $modules @param array<string,mixed> $more @return array<string,mixed>
     */
    private static function config(array $modules = [], array $more = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['modules'] = $modules;
        return $more + $c;
    }

    /** Start a round on the config and load the fixture module into the game. @param array<string,mixed> $config */
    private function play(array $config): void
    {
        $this->db()->execute('DELETE FROM rounds');   // a test may start several games in turn
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
        $m = $this->modules();
        $m->install('bettor');
        $m->enable('bettor');
        $this->bettor = $m->boot($this->game)['bettor'] ?? throw new \LogicException('the fixture module did not load');
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function gold(Empire $e): int
    {
        return $this->reload($e)->state->resource('gold');
    }

    /** One bet that settles $net. @param array<string,mixed> $options @return array<string,mixed> */
    private function bet(Empire $e, int $stake, int $net, array $options = []): array
    {
        return $this->bettor->run($e->userId, 'bet', function (Play $p) use ($net): array {
            $p->settle($net);
            return ['paid' => $net];
        }, ['stake' => $stake] + $options);
    }

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e instanceof GameError ? $e : throw new \LogicException('not a refusal');
    }

    private function stateRows(): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM module_state');
    }

    /** The Modules page's HTML for the modules in the folder. */
    private function page(Modules $m): string
    {
        $csrf = new class {
            public function field(): string
            {
                return '';
            }
        };
        return (new View(['config' => ['modules' => ['verify' => false]], 'csrf' => $csrf]))
            ->render('admin/modules', ['title' => 'Modules', 'modules' => $m->available(), 'orphans' => []], null);
    }

    // ------------------------------------------------------------------ the API version rules

    public function testTheApiVersionsAndWhatCameInVersionTwo(): void
    {
        $this->assertSame(2, Modules::API);
        $this->assertSame(2, Hooks::since('empire.defeated'));
        $this->assertSame(2, Hooks::since('offer.posted'));
        $this->assertSame(2, Hooks::since('offer.accepted'));
        $this->assertSame(1, Hooks::since('empire.attack_resolved'));
        $this->assertSame(1, Hooks::since('nav.links'));
        $this->assertSame(2, Hooks::since('footer.links'));
        $points = Hooks::CORE + Game::HOOKS + \RealmForge\Orders\Game::HOOKS;
        foreach (array_keys(Hooks::SINCE) as $point) {
            $this->assertTrue(isset($points[$point]), "$point is a real hook point");
        }
        $this->writeManifest('chronicle', fn(array $m): array => ['api' => 3] + $m);
        $this->assertSame(['api must be a module API version from 1 to 2'], $this->modules()->manifest('chronicle')[1]);
    }

    public function testAnApi1ModuleIsRefusedTheHostAndKeepsWorking(): void
    {
        $this->writeManifest('bettor', fn(array $m): array => ['api' => 1] + $m);
        $this->play(self::config(['bettor' => ['resource' => 'gold']]));
        $e = $this->assertThrows(ModuleError::class, fn() => $this->bettor->host());
        $this->assertContains('module API 1', $e->getMessage());

        // a context built for an API 1 manifest refuses the host too, and the pictures (which came in API 2)
        [$manifest] = $this->modules()->manifest('chronicle');
        $this->assertSame(2, $manifest['api'] ?? null, 'chronicle is on API 2 since its banner');
        $context = new ModuleContext('chronicle', ['api' => 1] + $manifest, $this->db(), $this->clock, $this->game, $this->modules());
        $this->assertSame(1, $context->api());
        $this->assertThrows(ModuleError::class, fn() => $context->host());
        $this->assertThrows(ModuleError::class, fn() => $context->random());
        $this->assertThrows(ModuleError::class, fn() => $context->limits());
        $this->assertThrows(ModuleError::class, fn() => $context->image('banner', 'banner'));
        $this->assertThrows(ModuleError::class, fn() => $context->images());
    }

    public function testAnApi1ModuleNamingAnApi2PointIsNotLoadedAndTheReasonIsShown(): void
    {
        $m = $this->modules();
        $m->install('bettor');
        $m->enable('bettor');
        $this->writeManifest('bettor', fn(array $man): array => ['api' => 1,
            'hooks' => [['hook' => 'empire.defeated', 'method' => 'onDefeated']]] + $man);
        $reason = ['hooks[0]: empire.defeated came in module API 2, so the module must say "api": 2 to use it'];
        $this->assertSame($reason, $m->manifest('bettor')[1]);
        $log = ini_set('error_log', '/dev/null');
        $this->assertSame([], $m->boot($this->newGame()), 'not loaded');
        ini_set('error_log', (string)$log);

        // what the admin's Modules page lists
        $listed = array_values(array_filter($m->available(), static fn(array $a): bool => $a['name'] === 'bettor'))[0];
        $this->assertSame($reason, $listed['problems']);
        $this->assertContains('It cannot be used: hooks[0]: empire.defeated came in module API 2', $this->page($m));

        // the same hook on API 2 loads, and the page shows each module's API version
        $this->writeManifest('bettor', fn(array $man): array => ['api' => 2] + $man);
        $game = $this->newGame();
        $this->assertSame(['bettor'], array_keys($m->boot($game)));
        $this->assertTrue($game->hooks()->has('empire.defeated'));
        $this->writeManifest('chronicle', fn(array $man): array => ['api' => 1, 'images' => []] + $man);   // API 1 has no pictures
        $page = $this->page($m);
        $this->assertContains('module API 2; this engine offers up to 2', $page);
        $this->assertContains('module API 1; this engine offers up to 2', $page, 'chronicle, set back to API 1 with no pictures');
    }

    // ------------------------------------------------------------------ stakes and caps

    public function testABetInsideItsCapSettlesAndOneOverItIsRefused(): void
    {
        // the cap is the lower of 100 and a twentieth of the balance (1000): 50
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'max_stake' => 100, 'max_stake_share' => 0.05]]));
        $a = $this->newEmpire('alice');
        $out = $this->bet($a, 50, 50);
        $this->assertSame(['kind' => 'bet', 'stake' => 50, 'resource' => 'gold', 'net' => 50, 'balance' => 1050, 'turns' => 0,
            'result' => ['paid' => 50]], $out);
        $this->assertSame(1050, $this->gold($a));

        // a twentieth of 1050 is 52
        $e = $this->refusal('stake_too_high', fn() => $this->bet($a, 53, -53));
        $this->assertSame(['max' => 52, 'resource' => 'gold'], $e->params);
        $this->assertSame(1050, $this->gold($a), 'a refused bet changes nothing');
        $this->bet($a, 52, -52);
        $this->assertSame(998, $this->gold($a));

        // the other cap is the lower one: 30 of 1000 on a half share
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'max_stake' => 30, 'max_stake_share' => 0.5]]));
        $b = $this->newEmpire('bob');
        $this->refusal('stake_too_high', fn() => $this->bet($b, 31, 31));
        $this->bet($b, 30, -30);
        $this->assertSame(970, $this->gold($b));

        // no cap but the balance; and a stake is a whole number of at least 1
        $this->play(self::config(['bettor' => ['resource' => 'gold']]));
        $c = $this->newEmpire('carol');
        $e = $this->refusal('not_enough', fn() => $this->bet($c, 1001, 0));
        $this->assertSame(['resource' => 'gold', 'need' => 1001, 'have' => 1000], $e->params);
        $this->refusal('bad_stake', fn() => $this->bet($c, 0, 0));
        $this->refusal('bad_stake', fn() => $this->bet($c, -5, 0));
        $this->bet($c, 1000, 0);
    }

    public function testSettleIsRefusedBelowNothingAndPostsNewsWhenAskedTo(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold']]));
        $a = $this->newEmpire('alice');
        $e = $this->refusal('not_enough', fn() => $this->bet($a, 10, -1001));
        $this->assertSame(['resource' => 'gold', 'need' => 1001, 'have' => 1000], $e->params);
        $this->assertSame(1000, $this->gold($a));

        // two settles in one move add up: the second may not take what the first left short
        $this->refusal('not_enough', fn() => $this->bettor->run($a->userId, 'bet', function (Play $p): void {
            $p->settle(-600);
            $p->settle(-600);
        }));
        $this->assertSame(1000, $this->gold($a));

        $this->bet($a, 5, 1);
        $this->assertSame([], array_values(array_filter($this->game->news->forSubject($this->round, $a->id),
            static fn(array $n): bool => str_starts_with($n['event'], 'module.'))), 'no notice, no news');
        $this->bettor->run($a->userId, 'slots', function (Play $p): void {
            $p->settle(40, ['event' => 'jackpot', 'params' => ['symbols' => 3], 'public' => true]);
            $p->settle(-5);
        }, ['stake' => 5]);
        $public = $this->game->news->feed($this->round);
        $this->assertSame('module.bettor.jackpot', $public[0]['event']);
        $this->assertSame(['symbols' => 3, 'net' => 40, 'stake' => 5, 'kind' => 'slots', 'resource' => 'gold'], $public[0]['params']);
        $this->assertSame('Aliceria', $public[0]['subject']);
        $this->assertSame(1036, $this->gold($a));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'bet',
            fn(Play $p) => $p->settle(1, ['event' => 'Bad Event'])));
        $this->assertSame(1036, $this->gold($a));
    }

    // ------------------------------------------------------------------ one transaction

    public function testAFailedMoveRollsBackTheStakeTheTurnCostAndTheStateTogether(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'turns' => 3, 'daily' => 5]]));
        $a = $this->newEmpire('alice');
        $before = $this->reload($a);

        $boom = function (Play $p): never {
            $p->settle(-100);
            $p->keep(['plays' => 1]);
            throw new \RuntimeException('the move broke');
        };
        $this->assertThrows(\RuntimeException::class, fn() => $this->bettor->run($a->userId, 'bet', $boom, ['stake' => 100]));
        $after = $this->reload($a);
        $this->assertSame($before->state->resources, $after->state->resources, 'the stake and the turns\' ticks are undone');
        $this->assertSame([$before->turns, $before->turnsUsed], [$after->turns, $after->turnsUsed], 'and the turns are not spent');
        $this->assertSame(0, $this->stateRows(), 'no state, and no count of the move');

        // a refusal inside the move rolls back what it did before it
        $this->refusal('not_enough', fn() => $this->bettor->run($a->userId, 'bet', function (Play $p): void {
            $p->keep(['plays' => 1]);
            $p->settle(-5000);
        }));
        $this->assertSame(0, $this->stateRows());
        $this->assertSame($before->turns, $this->reload($a)->turns);

        // the same move, kept, spends the turns and keeps the state
        $this->bettor->run($a->userId, 'bet', function (Play $p): void {
            $p->settle(-100);
            $p->keep(['plays' => 1]);
        }, ['stake' => 100]);
        $now = $this->reload($a);
        $this->assertSame($before->turns - 3, $now->turns);
        $this->assertSame($before->turnsUsed + 3, $now->turnsUsed);
        $this->assertTrue($this->stateRows() > 0);
    }

    // ------------------------------------------------------------------ state

    public function testStateSurvivesBetweenMovesAndGoesWithTheRound(): void
    {
        $this->play(self::config(['bettor' => []]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $seen = [];
        $move = function (Play $p) use (&$seen): void {
            $seen[] = $p->state();
            $p->keep(['plays' => ($p->state()['plays'] ?? 0) + 1, 'last' => ['reels' => [1, 2, 3]]]);
        };
        $this->bettor->run($a->userId, 'spin', $move);
        $this->bettor->run($a->userId, 'spin', $move);
        $this->bettor->run($b->userId, 'spin', $move);
        $this->assertSame([[], ['last' => ['reels' => [1, 2, 3]], 'plays' => 1], []], $seen, 'kept for each player');

        $this->bettor->run($a->userId, 'spin', function (Play $p): void {
            $p->keep(['last' => null, 'note' => 'hi']);
        });
        $this->bettor->run($a->userId, 'spin', function (Play $p) use (&$seen): void {
            $seen = $p->state();
        });
        $this->assertSame(['note' => 'hi', 'plays' => 2], $seen, 'null forgets a name and the rest stay; the engine\'s count is hidden');
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'spin',
            fn(Play $p) => $p->keep(['_daily' => 5])), 'names are the module\'s own');
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'spin',
            fn(Play $p) => $p->keep(['Bad Name' => 5])));
        $this->assertThrows(ModuleError::class, fn() => $this->bettor->run($a->userId, 'spin',
            fn(Play $p) => $p->keep(['big' => str_repeat('x', 70000)])));

        $this->assertTrue($this->stateRows() > 0);
        $this->game->rounds->end($this->round);
        $this->assertSame(0, $this->stateRows(), 'the round\'s state goes with its purge');
    }

    public function testRemovingAModuleDropsOrKeepsItsState(): void
    {
        $this->play(self::config(['bettor' => []]));
        $a = $this->newEmpire('alice');
        $keep = function (Play $p): void {
            $p->keep(['plays' => ($p->state()['plays'] ?? 0) + 1]);
        };
        $this->bettor->run($a->userId, 'spin', $keep);
        $rows = $this->stateRows();
        $this->assertTrue($rows > 0);

        $m = $this->modules();
        $m->uninstall('bettor', true);
        $this->assertSame($rows, $this->stateRows(), 'kept with the module\'s data');
        $m->install('bettor');
        $m->enable('bettor');
        $this->bettor = $m->boot($this->game)['bettor'];
        $this->bettor->run($a->userId, 'spin', $keep);
        $out = [];
        $this->bettor->run($a->userId, 'spin', function (Play $p) use (&$out): void {
            $out = $p->state();
        });
        $this->assertSame(['plays' => 2], $out, 'found again once it is installed again');

        $m->uninstall('bettor', false);
        $this->assertSame(0, $this->stateRows(), 'dropped when the admin drops the data');
    }

    // ------------------------------------------------------------------ the daily limit

    public function testTheDailyLimit(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'daily' => 2]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->bet($a, 1, 0);
        $this->assertThrows(\RuntimeException::class, fn() => $this->bettor->run($a->userId, 'bet',
            fn(Play $p) => throw new \RuntimeException('broke')));
        $this->bet($a, 1, 0);   // the failed move was not counted
        $e = $this->refusal('daily_limit', fn() => $this->bet($a, 1, 0));
        $this->assertSame(['max' => 2], $e->params);
        $this->bet($b, 1, 0);   // the count is per empire

        $this->clock->set((intdiv(self::T0, 86400) + 1) * 86400 + 5);   // the next UTC day
        $this->bet($a, 1, 0);
        $this->bet($a, 1, 0);
        $this->refusal('daily_limit', fn() => $this->bet($a, 1, 0));
    }

    // ------------------------------------------------------------------ pools

    public function testAPoolPaymentInsideAllowRefusedOutsideItAndBelowEmpty(): void
    {
        $more = ['pools' => ['jackpot' => ['resource' => 'gold', 'start' => 150], 'tithe' => ['resource' => 'gold', 'start' => 0]]];
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'allow' => ['pool.jackpot']]], $more));
        $a = $this->newEmpire('alice');
        $pool = fn(string $key, int $n): int => $this->bettor->run($a->userId, 'draw',
            fn(Play $p): array => ['held' => $p->pool($key, $n)])['result']['held'];
        $held = fn(string $key): int => $this->game->pools?->amount($this->round, $key) ?? -1;

        $this->assertSame(190, $pool('jackpot', 40), 'paid in from the player');
        $this->assertSame(960, $this->gold($a));
        $this->assertSame(90, $pool('jackpot', -100), 'paid out to the player');
        $this->assertSame(1060, $this->gold($a));

        $e = $this->refusal('pool_short', fn() => $pool('jackpot', -91));
        $this->assertSame(['pool' => 'jackpot', 'need' => 91, 'have' => 90], $e->params);
        $this->assertSame(90, $held('jackpot'), 'nothing was taken');
        $this->assertSame(1060, $this->gold($a));
        $this->refusal('not_enough', fn() => $pool('jackpot', 5000));
        $this->assertSame(90, $held('jackpot'));

        $e = $this->refusal('module_not_allowed', fn() => $pool('tithe', 10));
        $this->assertSame(['detail' => 'pool.tithe'], $e->params);
        $this->assertSame(0, $held('tithe'));
        $this->refusal('module_not_allowed', fn() => $pool('nothing', 1));
        $this->assertSame(1060, $this->gold($a));

        // an entry that allows nothing may not touch a pool
        $this->play(self::config(['bettor' => ['resource' => 'gold']], $more));
        $b = $this->newEmpire('bob');
        $this->refusal('module_not_allowed', fn() => $this->bettor->run($b->userId, 'draw', fn(Play $p) => $p->pool('jackpot', 1)));
        // and a game with no pools has none to use
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'allow' => ['gold']]]));
        $c = $this->newEmpire('carol');
        $this->assertThrows(ModuleError::class, fn() => $this->bettor->run($c->userId, 'draw', fn(Play $p) => $p->pool('jackpot', 1)));
    }

    // ------------------------------------------------------------------ no entry, no rights

    public function testAModuleOnARulesetWithNoModulesEntryGetsNothing(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $before = $this->reload($a);
        $e = $this->refusal('module_off', fn() => $this->bet($a, 10, 10));
        $this->assertSame(['module' => 'bettor'], $e->params);
        $this->refusal('module_off', fn() => $this->bettor->run($a->userId, 'spin', fn(Play $p) => $p->keep(['x' => 1])));
        $this->assertSame($before->state->resources, $this->reload($a)->state->resources);
        $this->assertSame(0, $this->stateRows());

        // an entry for another module is not one for this
        $this->play(self::config(['casino' => ['resource' => 'gold']]));
        $b = $this->newEmpire('bob');
        $this->refusal('module_off', fn() => $this->bet($b, 10, 10));

        // an empty entry gives the host and nothing more: no resource to stake or settle
        $this->play(self::config(['bettor' => []]));
        $d = $this->newEmpire('dora');
        $this->bettor->run($d->userId, 'spin', fn(Play $p) => $p->keep(['x' => 1]));
        $this->assertThrows(ModuleError::class, fn() => $this->bettor->run($d->userId, 'spin', fn(Play $p) => $p->settle(1)));
        $this->assertThrows(\LogicException::class, fn() => $this->bettor->run($d->userId, 'spin', fn(Play $p) => null, ['stake' => 5]));
    }

    // ------------------------------------------------------------------ a module that needs an entry

    /** The listed row of a module. @return array<string,mixed> */
    private function listed(Modules $m, string $name = 'bettor'): array
    {
        return array_values(array_filter($m->available(), static fn(array $a): bool => $a['name'] === $name))[0];
    }

    /** A game on the test ruleset with the `modules` section given. @param array<string,mixed> $modules */
    private function gameWith(array $modules): Game
    {
        return new Game($this->db(), new ConfigRuleset(self::config($modules)), static::$config, $this->clock, $this->dice);
    }

    public function testAModuleThatNeedsAnEntryIsNotLoadedWithoutOneAndComesBackByItself(): void
    {
        $this->writeManifest('bettor', fn(array $m): array => ['needs_ruleset_entry' => true,
            'hooks' => [['hook' => 'empire.defeated', 'method' => 'onDefeated']]] + $m);
        $m = $this->modules();
        $m->install('bettor');
        $m->enable('bettor');

        // a ruleset with no entry (or only one for another module): nothing of it loads, and nothing is logged
        foreach ([[], ['casino' => ['resource' => 'gold']]] as $section) {
            $game = $this->gameWith($section);
            $log = $this->logged(fn() => $this->assertSame([], $m->boot($game), 'no entry, not loaded'));
            $this->assertSame('', $log, 'an expected case is not an error');
            $this->assertFalse($game->hooks()->has('empire.defeated'), 'no hook of it runs');
            $this->assertSame('this ruleset gives it no entry under modules', $m->offReason('bettor'));
            $row = $this->listed($m);
            $this->assertTrue($row['enabled'], 'still switched on');
            $this->assertFalse($row['active'], 'but not running');
            $this->assertSame('this ruleset gives it no entry under modules', $row['off_reason']);
            $this->assertSame(['Off for this ruleset: this ruleset gives it no entry under modules'], $row['fit'], 'a misfit, in words (#197)');
            $this->assertSame(['bettor' => ['version' => '1.0.0', 'enabled' => true]], $m->installed());
        }

        // the admin's page says so, in plain words, and still offers to switch it off
        $page = $this->page($m);
        $this->assertContains('Off for this ruleset</span>', $page);
        $this->assertContains('this ruleset gives it no entry under modules', $page);
        $this->assertContains('/admin/modules/bettor/disable', $page);
        $this->assertNotContains('It cannot be used', $page);

        // an empty entry is an entry: it loads
        $game = $this->gameWith(['bettor' => []]);
        $this->assertSame(['bettor'], array_keys($m->boot($game)));
        $this->assertTrue($game->hooks()->has('empire.defeated'));
        $row = $this->listed($m);
        $this->assertTrue($row['enabled'] && $row['active']);
        $this->assertNull($row['off_reason']);
        $this->assertNull($m->offReason('bettor'));
        $this->assertNotContains('Off for this ruleset', $this->page($m));

        // and a ruleset switch back to one without the entry takes it out again, with the switch untouched
        $this->assertSame([], $m->boot($this->gameWith([])));
        $this->assertTrue($m->installed()['bettor']['enabled']);
        $this->assertSame(['bettor'], array_keys($m->boot($this->gameWith(['bettor' => ['resource' => 'gold']]))));
    }

    public function testSwitchingAModuleOnAndOffWorksWhileItIsOffForTheRuleset(): void
    {
        $this->writeManifest('bettor', fn(array $m): array => ['needs_ruleset_entry' => true] + $m);
        $m = $this->modules();
        $m->install('bettor');
        $m->boot($this->gameWith([]));
        $m->enable('bettor');
        $this->assertTrue($m->installed()['bettor']['enabled']);
        $this->assertSame([], $m->boot($this->gameWith([])));
        $m->disable('bettor');
        $this->assertFalse($this->listed($m)['enabled']);
        $this->assertFalse($this->listed($m)['active']);
        $this->assertSame('this ruleset gives it no entry under modules', $this->listed($m)['off_reason'], 'switched off, still told');
    }

    public function testAModuleWithoutTheKeyLoadsWithoutAnEntryAsBefore(): void
    {
        $m = $this->modules();
        $m->install('bettor');
        $m->enable('bettor');
        $this->assertSame(['bettor'], array_keys($m->boot($this->gameWith([]))), 'bettor needs no entry to load');
        $this->assertTrue($this->listed($m)['active']);
        $this->assertNull($this->listed($m)['off_reason']);
        $this->writeManifest('bettor', fn(array $man): array => ['needs_ruleset_entry' => false] + $man);
        $this->assertSame(['bettor'], array_keys($m->boot($this->gameWith([]))), 'false is the default');
    }

    public function testNeedsRulesetEntryIsCheckedInTheManifest(): void
    {
        $m = $this->modules();
        $this->writeManifest('bettor', fn(array $man): array => ['api' => 1, 'needs_ruleset_entry' => true] + $man);
        $this->assertSame(['needs_ruleset_entry needs "api": 2, because the ruleset\'s modules section came in module API 2'],
            $m->manifest('bettor')[1]);
        $this->assertNull($m->manifest('bettor')[0]);
        $e = $this->assertThrows(ModuleError::class, fn() => $m->install('bettor'));
        $this->assertContains('needs_ruleset_entry needs "api": 2', $e->getMessage());

        $this->writeManifest('bettor', fn(array $man): array => ['api' => 1, 'needs_ruleset_entry' => false] + $man);
        $this->assertSame([], $m->manifest('bettor')[1], 'false on API 1 asks for nothing');
        $this->writeManifest('bettor', fn(array $man): array => ['api' => 2, 'needs_ruleset_entry' => 'yes'] + $man);
        $this->assertSame(['needs_ruleset_entry must be true or false'], $m->manifest('bettor')[1]);
        $this->writeManifest('bettor', fn(array $man): array => ['needs_ruleset_entry' => true] + $man);
        $this->assertSame([], $m->manifest('bettor')[1]);
        $this->assertTrue($m->manifest('bettor')[0]['needs_ruleset_entry']);
    }

    public function testAModuleForAnotherFamilyOrRulesetIsSkippedQuietlyAndTheReasonIsShown(): void
    {
        $m = $this->modules();
        $m->install('bettor');
        $m->enable('bettor');
        $game = $this->gameWith(['bettor' => []]);
        $this->assertSame(['bettor'], array_keys($m->boot($game)));
        $this->assertNull($m->offReason('bettor'));

        foreach ([['families', ['saga'], 'it does not support this family (empire)',
                "it does not support this server's family (empire)", 'Needs the saga family'],
            ['rulesets', ['other'], 'it does not support this ruleset (test)',
                "it does not support this server's ruleset (test)", 'Off for this ruleset: works with other']]
            as [$key, $list, $reason, $problem, $shown]) {
            $this->writeManifest('bettor', fn(array $man): array => [$key => $list] + $man);
            $log = $this->logged(fn() => $this->assertSame([], $m->boot($this->gameWith(['bettor' => []]))));
            $this->assertSame('', $log, "$key: no error log for an expected case");
            $this->assertSame($reason, $m->offReason('bettor'));
            $row = $this->listed($m);
            $this->assertTrue($row['enabled'], 'the switch is not touched');
            $this->assertFalse($row['active']);
            $this->assertSame($reason, $row['off_reason']);
            $this->assertTrue($m->installed()['bettor']['enabled']);
            $page = $this->page($m);
            $this->assertContains('Off for this ruleset</span>', $page);
            $this->assertContains($shown . '.', $page, 'the page says why in words (#197)');
            $this->assertSame([$shown], $row['fit']);
            $this->assertNotContains('It cannot be used', $page);
            $this->assertContains('/admin/modules/bettor/disable', $page);
            $this->assertSame([$problem], $m->manifest('bettor')[1], 'the manifest check still says so');
            $this->writeManifest('bettor', fn(array $man): array => [$key => ['*']] + $man);
        }
        $this->assertSame(['bettor'], array_keys($m->boot($this->gameWith(['bettor' => []]))), 'listed again, it runs again');

        // a module that is really broken is still logged, and shows as one that cannot be used
        $this->writeManifest('bettor', fn(array $man): array => ['class' => 'Missing', 'families' => ['saga']] + $man);
        $this->assertNull($m->offReason('bettor'));
        $log = $this->logged(fn() => $this->assertSame([], $m->boot($this->gameWith(['bettor' => []]))));
        $this->assertContains('module bettor is not loaded', $log);
        $this->assertContains('It cannot be used:', $this->page($m));
    }

    /** Run something and answer what it wrote to the error log. */
    private function logged(callable $fn): string
    {
        $file = tempnam(sys_get_temp_dir(), 'rf_log');
        $was = ini_set('error_log', $file);
        try {
            $fn();
        } finally {
            ini_set('error_log', (string)$was);
        }
        $text = (string)file_get_contents($file);
        unlink($file);
        return $text;
    }

    public function testTheRoundAndTheEmpireAreChecked(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold']]));
        $a = $this->newEmpire('alice');
        $user = $this->game->players->register('bob', 'bob@example.test', 'password-123');
        $this->refusal('no_empire', fn() => $this->bettor->run($user, 'spin', fn(Play $p) => null));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'Bad Kind', fn(Play $p) => null));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'spin', fn(Play $p) => null, ['bet' => 1]));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'spin', fn(Play $p) => null, ['turns' => -1]));
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'spin', fn(Play $p) => null, ['turns' => [5, 2]]));
        $this->db()->execute("UPDATE empires SET status = 'dead' WHERE empire_id = :e", ['e' => $a->id]);
        $this->refusal('empire_out', fn() => $this->bet($a, 1, 0));
        $this->db()->execute("UPDATE empires SET status = 'active' WHERE empire_id = :e", ['e' => $a->id]);
        $this->clock->set(self::T0 + 31 * 86400);
        $this->refusal('round_closed', fn() => $this->bet($a, 1, 0));
        $this->game->rounds->end($this->round);
        $this->refusal('no_round', fn() => $this->bet($a, 1, 0));
    }

    // ------------------------------------------------------------------ turns

    public function testTheTurnCostAsANumberAndAsARange(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold', 'turns' => 3]]));
        $a = $this->newEmpire('alice');
        $turns = fn(): int => $this->reload($a)->turns;
        $start = $turns();
        $used = $this->reload($a)->turnsUsed;
        $out = $this->bet($a, 1, 0);
        $this->assertSame(3, $out['turns'], 'the ruleset\'s default');
        $this->assertSame($start - 3, $turns());
        $this->assertSame($used + 3, $this->reload($a)->turnsUsed);

        $out = $this->bet($a, 1, 0, ['turns' => 1]);
        $this->assertSame(1, $out['turns'], 'the move\'s own cost wins');
        $this->assertSame($start - 4, $turns());

        // a range [2, 5] is rolled once with the game's dice: the lowest, then the highest
        $this->dice->queue(0.0);
        $this->assertSame(2, $this->bet($a, 1, 0, ['turns' => [2, 5]])['turns']);
        $this->dice->queue(4.0);
        $this->assertSame(5, $this->bet($a, 1, 0, ['turns' => [2, 5]])['turns']);
        $this->assertSame($start - 4 - 7, $turns());
        $this->assertSame(0, $this->bet($a, 1, 0, ['turns' => 0])['turns'], 'a move may be free');

        // not enough turns: refused, and nothing else is kept
        $this->db()->execute('UPDATE empires SET turns = 2 WHERE empire_id = :e', ['e' => $a->id]);
        $gold = $this->gold($a);
        $e = $this->refusal('no_turns', fn() => $this->bet($a, 1, 5));
        $this->assertSame(['need' => 3, 'have' => 2], $e->params);
        $this->assertSame($gold, $this->gold($a));
        $this->assertSame(2, $turns());
    }

    public function testAGameThatDoesNotCountTurnsIgnoresTheCost(): void
    {
        $c = self::config(['bettor' => ['resource' => 'gold', 'turns' => 3]]);
        $c['turn_model'] = 'WorldCalendar';
        $c['pace'] = ['day_minutes' => 30, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0];
        $this->play($c);
        $a = $this->newEmpire('alice');
        $before = $this->reload($a);
        $out = $this->bet($a, 1, 7, ['turns' => [2, 5]]);
        $this->assertSame(0, $out['turns']);
        $after = $this->reload($a);
        $this->assertSame([$before->turns, $before->turnsUsed], [$after->turns, $after->turnsUsed]);
        $this->assertSame($before->state->resource('gold') + 7, $after->state->resource('gold'));
    }

    // ------------------------------------------------------------------ the dice and balances

    public function testAMoveGetsTheGamesDiceAndReadsBalances(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold']]));
        $a = $this->newEmpire('alice');
        $this->dice->queue(7.0);
        $out = $this->bettor->run($a->userId, 'roll', function (Play $p): array {
            $first = $p->balance();
            $p->settle(25);
            return ['roll' => $p->random()->between(0, 10), 'first' => $first, 'now' => $p->balance(), 'food' => $p->balance('food'),
                'resource' => $p->resource(), 'kind' => $p->kind(), 'stake' => $p->stake()];
        });
        $this->assertSame(['roll' => 7.0, 'first' => 1000, 'now' => 1025, 'food' => 500, 'resource' => 'gold', 'kind' => 'roll',
            'stake' => 0], $out['result']);
        $this->assertThrows(\InvalidArgumentException::class, fn() => $this->bettor->run($a->userId, 'roll', fn(Play $p) => $p->balance('mithril')));
    }

    public function testAMovesDiceAreTheOnesAListenersContextGives(): void
    {
        $this->play(self::config(['bettor' => ['resource' => 'gold']]));
        $a = $this->newEmpire('alice');
        $same = null;
        $this->bettor->run($a->userId, 'roll', function (Play $p) use (&$same): void {
            $same = $p->random() === $this->dice && $p->random() === $this->game->random();
        });
        $this->assertTrue($same, 'Play::random() is the game\'s Random, the one ModuleContext::random() gives');
    }

    // ------------------------------------------------------------------ the schema

    public function testTheSchemaChecksTheModulesSection(): void
    {
        $problems = static function (array $modules, array $change = []): string {
            $c = self::config($modules);
            $c['meters'] = ['morale' => ['start' => 50, 'min' => 0, 'max' => 100]];
            $c['pools'] = ['jackpot' => ['resource' => 'gold', 'start' => 0]];
            return implode("\n", (new RulesetSchema())->validate($change + $c));
        };
        $this->assertSame('', $problems([]), 'no section, or an empty one, is fine');
        $this->assertSame('', $problems(['casino' => ['resource' => 'gold', 'max_stake' => 500, 'max_stake_share' => 0.025, 'daily' => 20,
            'turns' => [1, 2], 'allow' => ['gold', 'morale', 'pool.jackpot']], 'lottery' => []]));
        $this->assertContains('modules must map module names', $problems([['resource' => 'gold']]));
        $this->assertContains('modules.Bad is not a module name', $problems(['Bad' => []]));
        $this->assertContains('modules.casino must be a list of settings', $problems(['casino' => 5]));
        $this->assertContains('modules.casino.stake is not one of resource, max_stake', $problems(['casino' => ['stake' => 5]]));
        $this->assertContains('modules.casino.resource must be one of the resources', $problems(['casino' => ['resource' => 'mithril']]));
        $this->assertContains('modules.casino.resource is needed with max_stake', $problems(['casino' => ['max_stake' => 5]]));
        $this->assertContains('modules.casino.resource is needed with max_stake', $problems(['casino' => ['max_stake_share' => 0.5]]));
        $this->assertContains('modules.casino.max_stake must be a whole number from 1', $problems(['casino' => ['resource' => 'gold', 'max_stake' => 0]]));
        $this->assertContains('modules.casino.max_stake_share must be above 0', $problems(['casino' => ['resource' => 'gold', 'max_stake_share' => 0]]));
        $this->assertContains('modules.casino.max_stake_share must be a number from 0', $problems(['casino' => ['resource' => 'gold', 'max_stake_share' => 1.5]]));
        $this->assertContains('modules.casino.daily must be a whole number from 1', $problems(['casino' => ['daily' => 0]]));
        $this->assertContains('modules.casino.turns must be a number of turns, or [lowest, highest]', $problems(['casino' => ['turns' => [5, 2]]]));
        $this->assertContains('modules.casino.turns must be a whole number from 0', $problems(['casino' => ['turns' => -1]]));
        $this->assertContains('modules.casino.allow must be a list', $problems(['casino' => ['allow' => 'gold']]));
        $this->assertContains('modules.casino.allow.0 names mithril, which is no resource', $problems(['casino' => ['allow' => ['mithril']]]));
        $this->assertContains('modules.casino.allow.1 names gold twice', $problems(['casino' => ['allow' => ['gold', 'gold']]]));
        $this->assertContains('modules.casino.allow.0 names a pool the ruleset does not have: pool.tithe', $problems(['casino' => ['allow' => ['pool.tithe']]]));
        $this->assertContains('modules.casino.allow.0 gold is both a resource and a meter', $problems(['casino' => ['allow' => ['gold']]],
            ['meters' => ['gold' => ['start' => 5, 'min' => 0, 'max' => 10]]]));
    }

    // ------------------------------------------------------------------ helpers

    /** A game with no round of its own, to boot modules into. */
    private function newGame(): Game
    {
        return new Game($this->db(), new ConfigRuleset(self::config()), static::$config, $this->clock, $this->dice);
    }

    /** @param callable(array<string,mixed>):array<string,mixed> $change */
    private function writeManifest(string $name, callable $change): void
    {
        $file = self::$dir . "/$name/module.json";
        $m = json_decode((string)file_get_contents($file), true);
        file_put_contents($file, json_encode($change($m), JSON_PRETTY_PRINT));
    }

    private static function copy(string $from, string $to): void
    {
        @mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$from/$f") ? self::copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    }

    private static function remove(string $dir): void
    {
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$dir/$f") ? self::remove("$dir/$f") : unlink("$dir/$f");
            }
        }
        @rmdir($dir);
    }
}
