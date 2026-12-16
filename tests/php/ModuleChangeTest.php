<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\EmpireChange;
use RealmForge\Core\EmpireChangeSet;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\ModuleContext;
use RealmForge\Core\ModuleError;
use RealmForge\Core\Modules;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireChanges;
use RealmForge\Engine\Game;
use RealmForge\Engine\ModuleChange;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom

/**
 * Module API 2, batch 2 (docs/ENGINE_PLAN.md, 0.4.0 part 5): the hook points `empire.turn_ended` and `round.daily`, the
 * `EmpireChange` a module changes an empire with, and `host()->forEmpire()`. The module on API 2 is the fixture
 * tests/modules/watcher, which listens to both points and hands each event to a callback a test sets.
 *
 * The games are the made-up `test` ruleset (a new empire has 1000 gold, 500 food and 50 turns) with a meter (`morale`,
 * from 50, 0 to 100) and the `modules.watcher` entry each test gives.
 */
final class ModuleChangeTest extends DbTestCase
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

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rf_change_' . bin2hex(random_bytes(4));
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
        self::copy(self::FIXTURES . '/watcher', self::$dir . '/watcher');
        require_once self::$dir . '/watcher/Watcher.php';   // the same file the module loader requires
        \RealmForge\Modules\Watcher\Watcher::$onTurn = null;
        \RealmForge\Modules\Watcher\Watcher::$onDay = null;
        ModuleChange::forgetLogged();
    }

    // ------------------------------------------------------------------ the games

    private function modules(): Modules
    {
        return new Modules($this->db(), $this->clock, ['modules' => ['dir' => self::$dir, 'verify' => false]], 'empire', 'test');
    }

    /**
     * The test ruleset with a morale meter, the `modules` section given and other sections laid over it.
     * @param array<string,mixed> $modules @param array<string,mixed> $more @return array<string,mixed>
     */
    private static function config(array $modules, array $more = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['meters'] = ['morale' => ['start' => 50, 'min' => 0, 'max' => 100]];
        $c['modules'] = $modules;
        return $more + $c;
    }

    /** @return array<string,mixed> the `modules` section: watcher may change what $allow lists */
    private static function allow(string ...$allow): array
    {
        return ['watcher' => ['allow' => array_values($allow)]];
    }

    /** @return array<string,mixed> the test ruleset as the `flow` (ContinuousWithActions) game */
    private static function flow(array $modules): array
    {
        return self::config($modules, ['key' => 'flow', 'turn_model' => 'ContinuousWithActions',
            'pace' => ['tick_minutes' => 10, 'turn_minutes' => 60, 'action_turns_per_day' => 24, 'max_action_turns' => 10,
                'start_action_turns' => 5, 'protection_hours' => 0]]);
    }

    /** @return array<string,mixed> the test ruleset as the `days` (WorldCalendar) game */
    private static function days(array $modules): array
    {
        return self::config($modules, ['key' => 'days', 'turn_model' => 'WorldCalendar',
            'pace' => ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0]]);
    }

    /** Start a round on the config and load the fixture module into the game. @param array<string,mixed> $config */
    private function play(array $config): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
        $m = $this->modules();
        $m->install('watcher');
        $m->enable('watcher');
        $m->boot($this->game);
    }

    private function newEmpire(string $player = 'alice'): Empire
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

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e instanceof GameError ? $e : throw new \LogicException('not a refusal');
    }

    /** Listen to empire.turn_ended with $fn(event, context). @param callable(array<string,mixed>, ModuleContext):void $fn */
    private function onTurn(callable $fn): void
    {
        \RealmForge\Modules\Watcher\Watcher::$onTurn = $fn;
    }

    /** @param callable(array<string,mixed>, ModuleContext):void $fn */
    private function onDay(callable $fn): void
    {
        \RealmForge\Modules\Watcher\Watcher::$onDay = $fn;
    }

    /** What the server log got while $fn ran. */
    private function logged(callable $fn): string
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'rflog');
        $old = ini_set('error_log', $file);
        try {
            $fn();
        } finally {
            ini_set('error_log', (string)$old);
        }
        $text = (string)file_get_contents($file);
        unlink($file);
        return $text;
    }

    /** @return list<array<string,mixed>> the empire's rows in empire_effects from a module */
    private function effectRows(Empire $e): array
    {
        return $this->db()->fetchAll("SELECT modifier, value, source, expires_at FROM empire_effects WHERE empire_id = :e AND source LIKE 'mod:%'
            ORDER BY effect_id", ['e' => $e->id]);
    }

    /** @return list<array<string,mixed>> the empire's news from a module */
    private function moduleNews(Empire $e): array
    {
        return array_values(array_filter($this->game->news->forSubject($this->round, $e->id, 200),
            static fn(array $n): bool => str_starts_with($n['event'], 'module.')));
    }

    // ------------------------------------------------------------------ what came in API 2

    public function testTheTwoPointsAreApi2AndTheGamesHaveThem(): void
    {
        $this->assertSame(2, Hooks::since('empire.turn_ended'));
        $this->assertSame(2, Hooks::since('round.daily'));
        $this->assertSame('listen', (Hooks::CORE + Game::HOOKS)['round.daily']);
        $this->assertSame('listen', (Hooks::CORE + Game::HOOKS)['empire.turn_ended']);
        $this->assertSame(['turn', 'economy', 'day', 'nightly'], \RealmForge\Engine\TurnService::TICKS);
        $this->play(self::config(self::allow('gold')));
        $points = $this->game->hooks()->points();
        $this->assertTrue(isset($points['empire.turn_ended']) && isset($points['round.daily']));
        $this->assertTrue($this->game->hooks()->has('empire.turn_ended'), 'the fixture listens');
        $this->assertTrue($this->game->hooks()->has('round.daily'));
    }

    public function testAnApi1ModuleNamingEitherPointIsNotLoadedAndCannotChangeAnEmpire(): void
    {
        $m = $this->modules();
        $m->install('watcher');
        $m->enable('watcher');
        $file = self::$dir . '/watcher/module.json';
        $manifest = json_decode((string)file_get_contents($file), true);
        $manifest['api'] = 1;
        file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT));
        $problems = $m->manifest('watcher')[1];
        $this->assertSame([
            'hooks[0]: empire.turn_ended came in module API 2, so the module must say "api": 2 to use it',
            'hooks[1]: round.daily came in module API 2, so the module must say "api": 2 to use it',
        ], $problems);
        $this->game = new Game($this->db(), new ConfigRuleset(self::config(self::allow('gold'))), static::$config, $this->clock, $this->dice);
        $log = $this->logged(fn() => $this->assertSame([], $m->boot($this->game), 'not loaded'));
        $this->assertContains('module watcher is not loaded', $log);
        $this->assertFalse($this->game->hooks()->has('empire.turn_ended'));

        // its context has neither the host (so no forEmpire) nor a change
        $context = new ModuleContext('watcher', $manifest, $this->db(), $this->clock, $this->game, $m);
        $this->assertSame(1, $context->api());
        $e = $this->assertThrows(ModuleError::class, fn() => $context->host()->forEmpire(1, static fn() => null));
        $this->assertContains('module API 1', $e->getMessage());
        $e = $this->assertThrows(ModuleError::class, fn() => $context->change(['change' => new \stdClass()]));
        $this->assertContains('module API 1', $e->getMessage());
        $e = $this->assertThrows(ModuleError::class, fn() => $context->random());
        $this->assertContains('module API 1, which has no random()', $e->getMessage());
        $e = $this->assertThrows(ModuleError::class, fn() => $context->limits());
        $this->assertContains('module API 1, which has no limits()', $e->getMessage());

        // on API 2 the event must carry a change
        $manifest['api'] = 2;
        $context = new ModuleContext('watcher', $manifest, $this->db(), $this->clock, $this->game, $m);
        $e = $this->assertThrows(ModuleError::class, fn() => $context->change(['kind' => 'turn']));
        $this->assertContains('carries no change', $e->getMessage());
        $this->assertSame($this->dice, $context->random(), 'on API 2 both work');
        $this->assertSame(['gold'], $context->limits()?->allow, 'the game\'s modules.watcher entry');
    }

    // ------------------------------------------------------------------ empire.turn_ended

    public function testItFiresForEveryTurnWithTheKindTheEmpireTheActionAndTheEvents(): void
    {
        $this->play(self::config(self::allow('gold')));
        $e = $this->newEmpire();
        $seen = [];
        $spent = [];
        $this->onTurn(function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->game->hooks()->add('empire.turns_spent', function (array $event) use (&$spent): void {
            $spent[] = $event;
        });

        $this->game->turns->spend($e->id, 'farm', 2);
        $this->assertCount(2, $seen, 'one for each use of the action');
        $this->assertCount(1, $spent, 'empire.turns_spent is unchanged: once for the spend');
        foreach ($seen as $event) {
            $this->assertSame(['kind', 'empire_id', 'round_id', 'action', 'events', 'change'], array_keys($event));
            $this->assertSame(['turn', $e->id, $this->round, 'farm'], [$event['kind'], $event['empire_id'], $event['round_id'], $event['action']]);
            $this->assertTrue($event['change'] instanceof EmpireChangeSet);
            $names = array_column($event['events'], 'event');
            $this->assertTrue(in_array('taxes', $names, true) && in_array('fed', $names, true), 'the tick\'s own events: ' . implode(',', $names));
            $this->assertSame(['event', 'params'], array_keys($event['events'][0]));
        }
        $this->assertSame(2, $spent[0]['turns'], 'two turns spent');

        $seen = [];
        $this->game->turns->spend($e->id, null, 1);
        $this->assertCount(1, $seen);
        $this->assertSame(['turn', null], [$seen[0]['kind'], $seen[0]['action']], 'a plain turn has no action');

        // the plain ticks an action pays its turns with (an attack, an op, a module move) are turns too
        $seen = [];
        $this->game->empires->change($e->id, fn(Empire $emp) => $this->game->turns->pay($emp, 3));
        $this->assertSame(['turn', 'turn', 'turn'], array_column($seen, 'kind'));
        $this->assertSame([null, null, null], array_column($seen, 'action'));
        $out = $this->game->moduleHost('watcher')->play($e->userId, 'move', static fn() => null, ['turns' => 2]);
        $this->assertSame(2, $out['turns']);
        $this->assertCount(5, $seen, 'a module move that costs two turns ticks twice');
    }

    public function testItFiresForAnEconomyTick(): void
    {
        $this->play(self::flow(self::allow('gold')));
        $e = $this->newEmpire();
        $seen = [];
        $this->onTurn(function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->clock->advance(3 * 600);
        $this->assertSame(1, $this->game->turns->economy());
        $this->assertSame(['economy', 'economy', 'economy'], array_column($seen, 'kind'), 'one for each tick the empire catches up');
        $this->assertSame([$e->id, $this->round, null], [$seen[0]['empire_id'], $seen[0]['round_id'], $seen[0]['action']]);
        $this->assertTrue(in_array('taxes', array_column($seen[0]['events'], 'event'), true));
    }

    public function testItFiresForEachCalendarSlot(): void
    {
        $this->play(self::days(self::allow('gold')));
        $e = $this->newEmpire();
        $seen = [];
        $this->onTurn(function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->clock->advance(7200);
        $this->assertSame(1, $this->game->calendar->advance());
        $this->assertCount(1, $seen);
        $this->assertSame(['day', $e->id, 'tax'], [$seen[0]['kind'], $seen[0]['empire_id'], $seen[0]['action']], 'the auto-played action');
        $this->game->calendar->plan($e->id, 1, 0, 'farm');
        $this->clock->advance(7200);
        $this->game->calendar->advance();
        $this->assertSame(['day', 'day'], array_column($seen, 'kind'));
        $this->assertSame('farm', $seen[1]['action'], 'the planned one');
    }

    public function testItFiresForTheNightlyRun(): void
    {
        $this->play(self::config(self::allow('gold'), ['nightly' => ['hour' => 3, 'tick' => true]]));
        $e = $this->newEmpire();
        $this->db()->execute('UPDATE empires SET nightly_at = NULL');
        $seen = [];
        $this->onTurn(function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->assertSame(1, $this->game->nightly->run());
        $this->assertSame(['nightly'], array_column($seen, 'kind'));
        $this->assertSame([$e->id, $this->round, null], [$seen[0]['empire_id'], $seen[0]['round_id'], $seen[0]['action']]);
        $this->assertTrue(in_array('taxes', array_column($seen[0]['events'], 'event'), true));
    }

    public function testTheChangeIsAppliedAfterEveryListenerHasRun(): void
    {
        $this->play(self::config(self::allow('gold'), ['modules' => self::allow('gold') + ['later' => ['allow' => ['food']]]]));
        $e = $this->newEmpire();
        $r = [];
        $this->onTurn(function (array $event, ModuleContext $ctx) use (&$r): void {
            $c = $ctx->change($event);
            $r['first'] = $c->balance('gold');
            $c->add('gold', 50);
            $r['asked'] = $c->add('gold', 1);
        });
        // a listener of another owner that runs later still sees the balance as the tick left it
        $this->game->hooks()->add('empire.turn_ended', function (array $event) use (&$r): void {
            $later = $event['change']->by('later');
            $r['second'] = $later->balance('gold');
            $r['food'] = $later->balance('food');
            $r['pending'] = $event['change']->pending();
            $later->add('food', 2);
        }, 20, 'later');
        $this->game->turns->spend($e->id, null, 1);
        $this->assertSame($r['first'], $r['second'], 'nothing is applied while listeners run');
        $this->assertSame(2, $r['pending']);
        $this->assertTrue($r['asked']);
        $after = $this->reload($e)->state;
        $this->assertSame($r['first'] + 51, $after->resource('gold'));
        $this->assertSame($r['food'] + 2, $after->resource('food'));
    }

    public function testAFailedTurnRollsTheChangeBackWithTheRest(): void
    {
        $this->play(self::config(self::allow('gold', 'effect.income', 'notice')));
        $e = $this->newEmpire();
        $seen = [];
        $this->onTurn(function (array $event, ModuleContext $ctx) use (&$seen): void {
            $c = $ctx->change($event);
            $seen[] = $c->balance('gold');
            $c->add('gold', 500);
            $c->setEffect('income', 1.1, 60);
            $c->notice('bonus');
        });
        $before = $this->gold($e);
        $this->assertThrows(\RuntimeException::class, fn() => $this->game->empires->change($e->id, function (Empire $emp): void {
            $this->game->turns->pay($emp, 2);
            throw new \RuntimeException('the turn failed afterwards');
        }));
        $this->assertSame(2, count($seen), 'it ran');
        $this->assertSame($before, $this->gold($e), 'the gold is not changed');
        $this->assertSame([], $this->effectRows($e), 'nor the effect');
        $this->assertSame([], $this->moduleNews($e), 'nor the notice');

        $seen = [];
        $this->game->empires->change($e->id, fn(Empire $emp) => $this->game->turns->pay($emp, 2));
        $this->assertSame(end($seen) + 500, $this->gold($e), 'a turn that goes through keeps it');
        $this->assertCount(1, $this->effectRows($e));
        $this->assertCount(2, $this->moduleNews($e));
    }

    // ------------------------------------------------------------------ allow and clamping

    public function testEachKindOfChangeRespectsAllow(): void
    {
        $this->play(self::config(self::allow('gold', 'morale', 'effect.income', 'notice')));
        $e = $this->newEmpire();
        $r = [];
        $this->onTurn(function (array $event, ModuleContext $ctx) use (&$r): void {
            $c = $ctx->change($event);
            $r['gold'] = $c->balance('gold');
            $r['food'] = $c->balance('food');
            $r['morale'] = $c->meterValue('morale');
            $r['id'] = $c->empireId();
            $r['answers'] = [
                $c->add('gold', 50),                 // allowed
                $c->add('food', 5),                  // not listed
                $c->take('gold', 5),                 // allowed
                $c->take('food', 5),                 // not listed
                $c->moveMeter('morale', 30),         // allowed
                $c->setEffect('income', 1.1, 60),    // allowed
                $c->setEffect('growth', 2.0, 60),    // not listed
                $c->notice('hello', ['n' => 3]),     // allowed
            ];
        });
        $log = $this->logged(fn() => $this->game->turns->spend($e->id, null, 1));
        $this->assertSame($e->id, $r['id']);
        $this->assertSame([true, false, true, false, true, true, false, true], $r['answers']);
        $after = $this->reload($e);
        $this->assertSame($r['gold'] + 45, $after->state->resource('gold'));
        $this->assertSame($r['food'], $after->state->resource('food'), 'food is not in allow');
        $this->assertSame(min(100.0, round($r['morale'] + 30, 4)), $after->state->meter('morale'));
        $rows = $this->effectRows($e);
        $this->assertCount(1, $rows, 'only the income effect');
        $this->assertSame(['income', 1.1, 'mod:watcher', self::T0 + 3600], [$rows[0]['modifier'], (float)$rows[0]['value'],
            $rows[0]['source'], (int)$rows[0]['expires_at']]);
        $this->assertSame(1.1, $after->state->effects['income'] ?? null, 'folded into the state the next tick reads');
        $news = $this->moduleNews($e);
        $this->assertCount(1, $news);
        $this->assertSame(['module.watcher.hello', ['n' => 3]], [$news[0]['event'], $news[0]['params']]);
        $this->assertSame(0, (int)$this->db()->fetchValue("SELECT public FROM news WHERE event = 'module.watcher.hello'"), 'not on the public feed');
        // what was left out is logged once, not on every tick
        $this->assertContains("asked to change 'food', which modules.watcher.allow does not list; ignored", $log);
        $this->assertContains("asked to change 'effect.growth'", $log);
        $again = $this->logged(fn() => $this->game->turns->spend($e->id, null, 1));
        $this->assertSame('', $again, 'the same request is not logged again');
    }

    public function testAnEffectReplacesTheModulesEarlierOneOnTheSameModifier(): void
    {
        $this->play(self::config(self::allow('effect.income', 'effect.+turns', 'effect.production.food')));
        $e = $this->newEmpire();
        $n = 0;
        $this->onTurn(function (array $event, ModuleContext $ctx) use (&$n): void {
            $c = $ctx->change($event);
            $n++;
            $c->setEffect('income', 1.0 + $n / 10, 60);
            $c->setEffect('production.food', 1.5, 30);
            $c->setEffect('+turns', 2.0, 5);
        });
        $this->game->turns->spend($e->id, null, 1);
        $this->clock->advance(600);
        $this->game->turns->spend($e->id, null, 1);
        $rows = $this->effectRows($e);
        $this->assertCount(3, $rows, 'one for each modifier, not one for each tick');
        $byModifier = array_column($rows, null, 'modifier');
        $this->assertSame(1.2, (float)$byModifier['income']['value']);
        $this->assertSame(self::T0 + 600 + 3600, (int)$byModifier['income']['expires_at']);
        $state = $this->reload($e)->state;
        $this->assertSame([1.2, 1.5, 2.0], [$state->effects['income'], $state->effects['production.food'], $state->effects['+turns']]);
    }

    public function testResourcesAndMetersAreClampedAndEntriesAreChecked(): void
    {
        $this->play(self::config(self::allow('gold', 'morale', 'notice')));
        $a = $this->newEmpire();
        $host = $this->game->moduleHost('watcher');
        $host->forEmpire($a->id, function (EmpireChange $c): void {
            $c->take('gold', 5000);   // more than it has: it goes to 0, not below
            $c->add('gold', 7);
        });
        $this->assertSame(7, $this->gold($a), 'asked in order: 1000 taken down to 0, then 7 added');
        $host->forEmpire($a->id, function (EmpireChange $c): void {
            $c->take('gold', 100);
        });
        $this->assertSame(0, $this->gold($a));
        $host->forEmpire($a->id, function (EmpireChange $c): void {
            $c->moveMeter('morale', 1000);
        });
        $this->assertSame(100.0, $this->reload($a)->state->meter('morale'), 'a meter stops at its highest value');
        $host->forEmpire($a->id, function (EmpireChange $c): void {
            $c->moveMeter('morale', -5000);
        });
        $this->assertSame(0.0, $this->reload($a)->state->meter('morale'), 'and at its lowest');
        $host->forEmpire($a->id, function (EmpireChange $c): void {
            $c->moveMeter('morale', 0.123456);
        });
        $this->assertSame(0.1235, $this->reload($a)->state->meter('morale'), 'kept to four places');

        // a bad request is a programming error: it throws to the module, and the empire's change is rolled back
        foreach ([
            fn(EmpireChange $c) => $c->add('mithril', 1),
            fn(EmpireChange $c) => $c->add('gold', 0),
            fn(EmpireChange $c) => $c->take('gold', -3),
            fn(EmpireChange $c) => $c->balance('mithril'),
            fn(EmpireChange $c) => $c->meterValue('luck'),
            fn(EmpireChange $c) => $c->moveMeter('luck', 1),
            fn(EmpireChange $c) => $c->moveMeter('morale', NAN),
            fn(EmpireChange $c) => $c->setEffect('income', 0.0, 10),
            fn(EmpireChange $c) => $c->setEffect('income', 1.1, 0),
            fn(EmpireChange $c) => $c->setEffect('income', 1.1, 43201),
            fn(EmpireChange $c) => $c->setEffect('', 1.1, 10),
            fn(EmpireChange $c) => $c->notice('Bad Name'),
            fn(EmpireChange $c) => $c->notice('a' . str_repeat('b', 24)),
            fn(EmpireChange $c) => $c->notice('ok', ['bad' => NAN]),
        ] as $i => $bad) {
            $this->assertThrows(\InvalidArgumentException::class, function () use ($host, $a, $bad): void {
                $host->forEmpire($a->id, function (EmpireChange $c) use ($bad): void {
                    $c->add('gold', 999);
                    $bad($c);
                });
            }, "bad request #$i");
        }
        $this->assertSame(0, $this->gold($a), 'none of them kept the 999 gold');
    }

    public function testAModuleWithNoEntryChangesNothing(): void
    {
        $this->play(self::config([]));
        $e = $this->newEmpire();
        $r = [];
        $this->onTurn(function (array $event, ModuleContext $ctx) use (&$r): void {
            $c = $ctx->change($event);
            $r['gold'] = $c->balance('gold');
            $r['answers'] = [$c->add('gold', 50), $c->moveMeter('morale', 5), $c->setEffect('income', 1.1, 60), $c->notice('hello')];
        });
        $log = $this->logged(fn() => $this->game->turns->spend($e->id, null, 1));
        $this->assertSame([false, false, false, false], $r['answers']);
        $this->assertSame($r['gold'], $this->gold($e));
        $this->assertSame(50.0, $this->reload($e)->state->meter('morale'));
        $this->assertSame([], $this->effectRows($e));
        $this->assertSame([], $this->moduleNews($e));
        $this->assertContains("the ruleset has no modules.watcher entry; ignored", $log);

        // an entry that lists nothing is the same
        $this->play(self::config(['watcher' => []]));
        $b = $this->newEmpire('bob');
        $this->logged(fn() => $this->game->turns->spend($b->id, null, 1));
        $this->assertSame(false, $r['answers'][0]);
        $this->assertSame($r['gold'], $this->gold($b));
        // and an entry for another module is not this one's
        $this->play(self::config(['casino' => ['allow' => ['gold']]]));
        $c = $this->newEmpire('carol');
        $this->logged(fn() => $this->game->turns->spend($c->id, null, 1));
        $this->assertSame(false, $r['answers'][0]);
        $this->assertSame($r['gold'], $this->gold($c));
    }

    // ------------------------------------------------------------------ a listener that fails

    public function testAListenerThatThrowsLosesItsChangesAndTheTurnGoesOn(): void
    {
        $this->play(self::config(self::allow('gold', 'notice'), ['modules' => self::allow('gold', 'notice') + ['later' => ['allow' => ['food']]]]));
        $e = $this->newEmpire();
        $r = [];
        $this->onTurn(function (array $event, ModuleContext $ctx): void {
            $c = $ctx->change($event);
            $c->add('gold', 50);
            $c->notice('boom');
            throw new \RuntimeException('the module broke');
        });
        $this->game->hooks()->add('empire.turn_ended', function (array $event) use (&$r): void {
            $later = $event['change']->by('later');
            $r['gold'] = $later->balance('gold');
            $r['food'] = $later->balance('food');
            $later->add('food', 7);
        }, 20, 'later');
        $log = $this->logged(fn() => $this->game->turns->spend($e->id, null, 1));
        $this->assertContains("module 'watcher' failed in hook empire.turn_ended: the module broke", $log);
        $after = $this->reload($e);
        $this->assertSame($r['gold'], $after->state->resource('gold'), 'what it had asked for before it threw is dropped');
        $this->assertSame([], $this->moduleNews($e));
        $this->assertSame($r['food'] + 7, $after->state->resource('food'), 'another listener\'s change goes through');
        $this->assertSame(49, $after->turns, 'the turn was spent');
    }

    public function testAModuleThatAsksForSomethingBadHasItsChangesDroppedToo(): void
    {
        $this->play(self::config(self::allow('gold')));
        $e = $this->newEmpire();
        $seen = null;
        $this->onTurn(function (array $event, ModuleContext $ctx) use (&$seen): void {
            $c = $ctx->change($event);
            $seen = $c->balance('gold');
            $c->add('gold', 50);
            $c->add('mithril', 1);   // no such resource
        });
        $log = $this->logged(fn() => $this->game->turns->spend($e->id, null, 1));
        $this->assertContains("There is no resource 'mithril'", $log);
        $this->assertSame($seen, $this->gold($e));
    }

    // ------------------------------------------------------------------ the cost when nobody listens

    public function testWithNoListenerNothingIsBuiltOrApplied(): void
    {
        $this->play(self::config(self::allow('gold')));
        $e = $this->newEmpire();
        $before = EmpireChanges::built();
        $this->game->turns->spend($e->id, 'farm', 3);
        $this->assertSame($before + 3, EmpireChanges::built(), 'with a listener each tick builds one change');

        // the same game without the module's listener: no change is built for any tick
        $db = $this->db();
        $game = new Game($db, new ConfigRuleset(self::config(self::allow('gold'))), static::$config, $this->clock, $this->dice);
        $this->assertFalse($game->hooks()->has('empire.turn_ended'));
        $mine = $game->empires->create($this->round, $game->players->register('bob', 'bob@example.test', 'password-123'), 'Bobria', ['race' => 'human']);
        $built = EmpireChanges::built();
        $game->turns->spend($mine->id, 'farm', 3);
        $game->empires->change($mine->id, fn(Empire $emp) => $game->turns->pay($emp, 2));
        $this->assertSame($built, EmpireChanges::built(), 'five ticks and no change built');
        $this->assertSame([], $this->effectRows($mine));
    }

    // ------------------------------------------------------------------ round.daily

    public function testRoundDailyFiresAfterTheDailyRunWithTheDayAndTheEmpiresInPlay(): void
    {
        $this->play(self::config(self::allow('gold')));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->db()->execute("UPDATE empires SET status = 'dead' WHERE empire_id = :e", ['e' => $c->id]);
        $goldBefore = $this->gold($a);
        $seen = [];
        $this->onDay(function (array $event) use (&$seen, $a): void {
            // the daily prize (100 gold to the top two) has been given by now
            $seen[] = $event + ['gold' => $this->gold($a)];
        });
        $this->game->daily();
        $this->assertCount(1, $seen);
        $this->assertSame(['round_id', 'day', 'empires', 'gold'], array_keys($seen[0]));
        $this->assertSame([$this->round, 1, [$a->id, $b->id]], [$seen[0]['round_id'], $seen[0]['day'], $seen[0]['empires']]);
        $this->assertSame($goldBefore + 100, $seen[0]['gold'], 'it fires after the daily run');

        $this->clock->set(self::T0 + 2 * 86400);
        $this->game->daily();
        $this->assertSame(3, $seen[1]['day'], 'the round\'s third day');
    }

    public function testRoundDailyIsNotFiredWhenTheRunDoesNotHappen(): void
    {
        $this->play(self::config(self::allow('gold')));
        $this->newEmpire();
        $fired = 0;
        $this->onDay(function () use (&$fired): void {
            $fired++;
        });
        $this->clock->set(self::T0 + 31 * 86400);   // the round is over
        $this->game->daily();
        $this->assertSame(0, $fired);
    }

    public function testRoundDailyChangesEmpiresOneByOneAndOneFailingOneDoesNotUndoTheOthers(): void
    {
        $config = self::config(self::allow('gold', 'notice'));
        unset($config['daily_prize']);
        $this->play($config);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $goldBefore = [$a->id => $this->gold($a), $b->id => $this->gold($b), $c->id => $this->gold($c)];
        $r = ['inTransaction' => [], 'committed' => [], 'caught' => null];
        $goldOf = fn(int $id): int => (int)$this->db()->fetchValue("SELECT amount FROM empire_resources WHERE empire_id = :e AND item_key = 'gold'", ['e' => $id]);
        $this->onDay(function (array $event, ModuleContext $ctx) use (&$r, $a, $b, $c, $goldOf): void {
            foreach ($event['empires'] as $id) {
                try {
                    $ctx->host()->forEmpire($id, function (EmpireChange $change) use (&$r, $id, $a, $b, $c, $goldOf): void {
                        $r['inTransaction'][] = $this->db()->inTransaction();
                        $r['committed'][$id] = [$goldOf($a->id), $goldOf($b->id), $goldOf($c->id)];
                        $change->add('gold', 10);
                        $change->notice('drawn');
                        if ($id === $b->id) {
                            throw new \RuntimeException('bob\'s draw failed');
                        }
                    });
                } catch (\RuntimeException $e) {
                    $r['caught'] = $e->getMessage();
                }
            }
        });
        $this->game->daily();
        $this->assertSame([true, true, true], $r['inTransaction'], 'each in its own transaction');
        $this->assertSame("bob's draw failed", $r['caught'], 'the module sees what its callable threw');
        [$ga, $gb, $gc] = [$goldBefore[$a->id], $goldBefore[$b->id], $goldBefore[$c->id]];
        $this->assertSame([$ga + 10, $gb, $gc + 10], [$this->gold($a), $this->gold($b), $this->gold($c)],
            'bob\'s change is rolled back; alice\'s before it and carol\'s after it stay');
        $this->assertCount(1, $this->moduleNews($a));
        $this->assertCount(0, $this->moduleNews($b), 'nor his notice');
        $this->assertCount(1, $this->moduleNews($c));
        // each change was committed before the next one started
        $this->assertSame([$ga, $gb, $gc], $r['committed'][$a->id]);
        $this->assertSame([$ga + 10, $gb, $gc], $r['committed'][$b->id]);
        $this->assertSame([$ga + 10, $gb, $gc], $r['committed'][$c->id]);
    }

    public function testAListenerDrawsFromTheGamesDiceAndReadsItsLimits(): void
    {
        $config = self::config(['watcher' => ['resource' => 'gold', 'max_stake' => 300, 'max_stake_share' => 0.05, 'daily' => 4,
            'turns' => [1, 3], 'allow' => ['gold', 'pool.jackpot']]]);
        $config['pools'] = ['jackpot' => ['resource' => 'gold', 'start' => 0]];
        unset($config['daily_prize']);
        $this->play($config);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $r = ['same' => [], 'limits' => []];
        $this->onDay(function (array $event, ModuleContext $ctx) use (&$r, $a, $b, $c): void {
            $r['same'][] = $ctx->random() === $this->dice && $ctx->random() === $this->game->random()
                && $ctx->random() === $this->game->turns->random;
            $limits = $ctx->limits();
            $r['limits'][] = $limits;
            $n = count($event['empires']);
            $pick = min($n - 1, (int)floor($ctx->random()->between(0.0, 1.0) * $n));
            $r['pick'][] = $event['empires'][$pick];
            if ($limits !== null && $limits->allows('gold')) {
                $ctx->host()->forEmpire($event['empires'][$pick], static fn(EmpireChange $ch) => $ch->add('gold', 1000));
            }
        });
        $goldBefore = [$this->gold($a), $this->gold($b), $this->gold($c)];

        // fixed dice give the listener fixed numbers: 0.0 is the first empire, 0.5 the middle one, 1.0 the last
        foreach ([0.0, 0.5, 1.0] as $i => $draw) {
            $this->clock->set(self::T0 + $i * 86400);
            $this->dice->queue($draw);
            $this->game->daily();
        }
        $this->assertSame([true, true, true], $r['same']);
        $this->assertSame([$a->id, $b->id, $c->id], $r['pick']);
        $limits = $r['limits'][0];
        $this->assertTrue($limits instanceof \RealmForge\Core\ModuleLimits);
        $this->assertSame(['watcher', 'gold', 300, 0.05, 4, [1, 3], ['gold', 'pool.jackpot']],
            [$limits->module, $limits->resource, $limits->maxStake, $limits->maxShare, $limits->daily, $limits->turns, $limits->allow]);
        $this->assertTrue($limits->allows('gold') && !$limits->allows('food'));
        $this->assertTrue($limits->allowsPool('jackpot') && !$limits->allowsPool('bank'));
        $this->assertSame(50, $limits->cap(1000), 'the lower of 300 and 5% of the balance');
        $this->assertSame([$goldBefore[0] + 1000, $goldBefore[1] + 1000, $goldBefore[2] + 1000],
            [$this->gold($a), $this->gold($b), $this->gold($c)], 'each draw paid the empire the dice chose');
    }

    public function testLimitsAreNullWithNoEntryAndAnEntryForAnotherModuleIsNotTheirs(): void
    {
        $this->play(self::config(['casino' => ['resource' => 'gold']]));
        $this->newEmpire();
        $seen = [];
        $this->onDay(function (array $event, ModuleContext $ctx) use (&$seen): void {
            $seen[] = $ctx->limits();
        });
        $this->game->daily();
        $this->assertSame([null], $seen);

        // an entry that lists nothing is still an entry, with every field empty
        $this->play(self::config(['watcher' => []]));
        $this->newEmpire();
        $this->game->daily();
        $this->assertCount(2, $seen);
        $empty = $seen[1];
        $this->assertTrue($empty instanceof \RealmForge\Core\ModuleLimits);
        $this->assertSame(['watcher', null, null, null, null, null, []],
            [$empty->module, $empty->resource, $empty->maxStake, $empty->maxShare, $empty->daily, $empty->turns, $empty->allow]);
        $this->assertSame(null, $empty->cap(1000));
    }

    public function testForEmpireRefusals(): void
    {
        $this->play(self::config(self::allow('gold')));
        $a = $this->newEmpire();
        $host = $this->game->moduleHost('watcher');
        $nothing = static function (EmpireChange $c): void {
        };
        $this->refusal('no_empire', fn() => $host->forEmpire(999_999, $nothing));
        $this->db()->execute("UPDATE empires SET status = 'dead' WHERE empire_id = :e", ['e' => $a->id]);
        $this->refusal('empire_out', fn() => $host->forEmpire($a->id, $nothing));
        $this->db()->execute("UPDATE empires SET status = 'active' WHERE empire_id = :e", ['e' => $a->id]);

        // not from inside another change: it would overwrite what that one is about to save
        $e = $this->assertThrows(ModuleError::class, fn() => $this->db()->transaction(fn() => $host->forEmpire($a->id, $nothing)));
        $this->assertContains('cannot run inside another one', $e->getMessage());
        $this->assertThrows(ModuleError::class, fn() => $this->game->empires->change($a->id, fn(Empire $emp) => $host->forEmpire($a->id, $nothing)));
        // play() starts its own change too, so it is refused there for the same reason
        $p = $this->assertThrows(ModuleError::class, fn() => $this->db()->transaction(fn() => $host->play($a->userId, 'move', fn() => [])));
        $this->assertContains('cannot run inside another one', $p->getMessage());

        $this->clock->set(self::T0 + 31 * 86400);
        $this->refusal('round_closed', fn() => $host->forEmpire($a->id, $nothing));
        $this->game->rounds->end($this->round);
        $this->refusal('no_round', fn() => $host->forEmpire($a->id, $nothing));

        // a ruleset with no entry for the module refuses outright, as play() does
        $this->clock->set(self::T0);
        $this->play(self::config(['casino' => ['allow' => ['gold']]]));
        $b = $this->newEmpire('bob');
        $e = $this->refusal('module_off', fn() => $this->game->moduleHost('watcher')->forEmpire($b->id, $nothing));
        $this->assertSame(['module' => 'watcher'], $e->params);
    }

    // ------------------------------------------------------------------ the schema

    public function testTheSchemaChecksEffectAndNoticeInAllow(): void
    {
        $problems = static function (array $allow, array $change = []): string {
            $c = self::config(['casino' => ['allow' => $allow]]);
            $c['pools'] = ['jackpot' => ['resource' => 'gold', 'start' => 0]];
            return implode("\n", (new RulesetSchema())->validate($change + $c));
        };
        $this->assertSame('', $problems(['gold', 'morale', 'pool.jackpot', 'notice', 'effect.income', 'effect.production.food',
            'effect.defence.soldier', 'effect.+turns']));
        $this->assertContains('modules.casino.allow.0 names a modifier the ruleset does not have: effect.luck', $problems(['effect.luck']));
        $this->assertContains('modules.casino.allow.0 names a modifier the ruleset does not have: effect.production.mithril',
            $problems(['effect.production.mithril']));
        $this->assertContains('modules.casino.allow.1 names notice twice', $problems(['notice', 'notice']));
        $this->assertContains('modules.casino.allow.0 notice is also a resource or a meter', $problems(['notice'],
            ['meters' => ['notice' => ['start' => 5, 'min' => 0, 'max' => 10]]]));
    }

    // ------------------------------------------------------------------ helpers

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
