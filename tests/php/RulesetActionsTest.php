<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\ModuleRoutes;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Random;
use RealmForge\Core\Router;
use RealmForge\Core\Scheduler;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Core\Web;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\Costs;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\TickContext;
use RealmForge\Engine\TickReport;
use RealmForge\Engine\World;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetPages;
use RealmForge\Rulesets\RulesetSchema;
use RealmForge\Rulesets\RulesetTasks;

/**
 * Engine 0.2.0 part 2 (docs/ENGINE_PLAN.md): a ruleset's own actions (checked, paid, performed with both empires
 * locked, or queued), pages and timed tasks for a ruleset class, the round-wide numbers, daily() that sees every
 * empire, and the nightly run with its report.
 *
 * The ruleset is the made-up `test` ruleset (tests/rulesets/test.php) with a meter (morale, from 50), a nightly run
 * at 03:00 that is one plain tick, and these actions:
 *
 * - alms: 1-5 of them, no turns, 10 gold each, +3 food and +1 morale each (ConfigRuleset::perform());
 * - pray: 1-3 turns, an item (sun or moon), allowed under protection;
 * - pilfer: a target, 1 turn, takes 10% of the target's gold; the target is told by mail, but not by whom;
 * - letter: a target, queued for 5 minutes;
 * - envoy: a target, queued until the nightly run, +5 morale.
 */
final class RulesetActionsTest extends DbTestCase
{
    protected const RULESET = 'test';
    /** 2027-01-15 00:00 UTC: the next nightly run is at 03:00 */
    private const T0 = 1_800_000_000 - (1_800_000_000 % 86400);

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
        $_SESSION = [];
        $_POST = [];
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['meters'] = ['morale' => ['start' => 50]];
        $c['nightly'] = ['hour' => 3, 'tick' => true];
        $c['ruleset_actions'] = [
            'alms' => ['params' => ['amount'], 'max_amount' => 5, 'turns' => 0, 'cost' => ['gold' => 10],
                'gives' => ['food' => 3], 'meters' => ['morale' => 1]],
            'pray' => ['params' => ['item'], 'items' => ['sun', 'moon'], 'turns' => [1, 3], 'in_protection' => true,
                'effects' => [['modifier' => 'income', 'value' => 1.1, 'minutes' => 60]], 'news' => true],
            'pilfer' => ['params' => ['target'], 'page' => 'shadows'],
            'letter' => ['params' => ['target'], 'turns' => 0, 'queue' => 5],
            'envoy' => ['params' => ['target'], 'turns' => 0, 'cost' => ['gold' => 30], 'meters' => ['morale' => 5],
                'queue' => 'nightly'],
        ];
        return $c;
    }

    private function play(?ConfigRuleset $ruleset = null): void
    {
        $this->game = new Game($this->db(), $ruleset ?? new Thief(self::config()), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    /** An empire past its protection unless $protected. */
    private function newEmpire(string $player, bool $protected = false): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        if (!$protected) {
            $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        }
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return list<string> the empire's news events, newest first */
    private function news(Empire $e): array
    {
        return array_column($this->db()->fetchAll(
            'SELECT event FROM news WHERE subject_id = :e ORDER BY news_id DESC', ['e' => $e->id]), 'event');
    }

    // ------------------------------------------------------------------ actions

    public function testAnActionIsCheckedPaidAndPerformed(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $result = $this->game->actions->perform($ann->id, 'alms', null, ['amount' => '3']);
        $after = $this->reload($ann);
        $this->assertSame(['food' => 9], $result);
        $this->assertSame($ann->state->resources['gold'] - 30, $after->state->resources['gold']);
        $this->assertSame($ann->state->resources['food'] + 9, $after->state->resources['food']);
        $this->assertSame(53.0, $after->state->meter('morale'));
        $this->assertSame($ann->turns, $after->turns, 'alms take no turns');
        $this->assertSame('acted', $this->news($ann)[0]);

        $this->refusal('bad_count', fn() => $this->game->actions->perform($ann->id, 'alms', null, ['amount' => 6]));
        $this->refusal('bad_count', fn() => $this->game->actions->perform($ann->id, 'alms', null, ['amount' => '0']));
        $this->refusal('bad_count', fn() => $this->game->actions->perform($ann->id, 'alms', null, []));
        $this->refusal('unknown', fn() => $this->game->actions->perform($ann->id, 'feast', null, []));
        $this->refusal('bad_item', fn() => $this->game->actions->perform($ann->id, 'pray', null, ['item' => 'stars']));
        $this->db()->execute("UPDATE empire_resources SET amount = 15 WHERE empire_id = :e AND item_key = 'gold'", ['e' => $ann->id]);
        $this->refusal('not_enough', fn() => $this->game->actions->perform($ann->id, 'alms', null, ['amount' => 2]));
        $this->assertSame(15, $this->reload($ann)->state->resources['gold'], 'a refused action keeps nothing');
    }

    public function testTurnsMayBeARangeAndProtectionIsChecked(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann', true);
        $bob = $this->newEmpire('bob');
        $this->dice->queue(2.5);
        $this->game->actions->perform($ann->id, 'pray', null, ['item' => 'moon']);
        $after = $this->reload($ann);
        $this->assertSame($ann->turns - 3, $after->turns, '1 + floor(2.5) turns');
        $this->assertSame(1.1, $after->state->effects['income'] ?? null, 'a timed effect');
        $public = $this->db()->fetchValue("SELECT public FROM news WHERE event = 'acted_public'");
        $this->assertSame(1, (int)$public, 'the round hears of it');

        $this->refusal('you_protected', fn() => $this->game->actions->perform($ann->id, 'pilfer', $bob->id, []));
        $this->refusal('protected_target', fn() => $this->game->actions->perform($bob->id, 'pilfer', $ann->id, []));
        $this->refusal('no_target', fn() => $this->game->actions->perform($bob->id, 'pilfer', null, []));
        $this->refusal('self_target', fn() => $this->game->actions->perform($bob->id, 'pilfer', $bob->id, []));
    }

    public function testATargetedActionChangesBothSidesAndTellsTheTarget(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $result = $this->game->actions->perform($ann->id, 'pilfer', $bob->id, []);
        $this->assertSame(['stolen' => 100], $result);
        $this->assertSame($ann->state->resources['gold'] + 100, $this->reload($ann)->state->resources['gold']);
        $this->assertSame($bob->state->resources['gold'] - 100, $this->reload($bob)->state->resources['gold']);
        $this->assertSame($ann->turns - 1, $this->reload($ann)->turns);

        $notice = $this->db()->fetchOne("SELECT params FROM news WHERE subject_id = :b AND event = 'pilfered'", ['b' => $bob->id]);
        $this->assertTrue($notice !== null, 'the target is told');
        $this->assertSame(['amount' => 100], json_decode((string)$notice['params'], true), 'but not by whom');
        $this->assertSame(1, $this->game->messages->unread($bob->userId), 'and gets a letter');
        $this->assertSame(0.9, $this->reload($bob)->state->effects['income'] ?? null, 'an effect on the target');
    }

    public function testAQueuedActionWaitsForItsTime(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $cara = $this->newEmpire('cara');
        $this->assertSame(['queued' => true, 'due_at' => self::T0 + 300],
            $this->game->actions->perform($ann->id, 'letter', $bob->id, []));
        $this->game->actions->perform($ann->id, 'letter', $cara->id, []);
        $this->assertSame('action_queued', $this->news($ann)[0]);
        $this->assertCount(2, $this->game->actions->queued($ann->id));

        $this->clock->advance(200);
        $this->assertSame(0, $this->game->actions->resolve());
        $this->clock->advance(101);
        $this->db()->execute('UPDATE empires SET turns_used = 0 WHERE empire_id = :e', ['e' => $cara->id]);
        $this->assertSame(2, $this->game->actions->resolve());
        $this->assertSame([], $this->game->actions->queued($ann->id));
        $this->assertSame('a letter', $this->reload($bob)->state->extra['letter'] ?? null, 'performed when due');
        $this->assertSame(null, $this->reload($cara)->state->extra['letter'] ?? null);
        $this->assertSame('action_failed', $this->news($ann)[0], 'a target under protection by then fails it');
        $this->assertSame(0, $this->game->actions->resolve(), 'each once');
    }

    // ------------------------------------------------------------------ the round, the day and the night

    public function testTheWorldSumsTheRound(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $this->newEmpire('bob');
        $w = $this->game->world->of($this->round);
        $this->assertSame(2, $w->empires);
        $this->assertSame($ann->state->land['plains'] * 2, $w->land['plains']);
        $this->assertSame($ann->state->resources['gold'] * 2, $w->resources['gold']);
        $this->assertSame($ann->state->totalLand() * 2, $w->totalLand());
        $this->assertSame((float)$ann->state->totalLand(), $w->averageLand());
        $this->assertSame(2 * $ann->state->population, $w->population);
        $this->assertSame(2, $this->game->turns->context(null, 1.0, $ann, self::T0)->world->empires, 'ticks see it');
        $this->assertSame(0.0, (new World())->averageScore());
    }

    public function testTheDailyRunSeesEveryEmpire(): void
    {
        $r = new class (self::config()) extends Thief {
            public function daily(World $world, array $empires, Random $random): array
            {
                $ids = array_keys($empires);
                return [
                    ['event' => 'census', 'empire' => null, 'params' => ['count' => $world->empires]],
                    ['event' => 'tithe', 'empire' => $ids[0], 'params' => [], 'resources' => ['gold' => -1_000_000, 'food' => 5],
                        'meters' => ['morale' => 100], 'effects' => [['modifier' => 'income', 'value' => 2.0, 'minutes' => 60]],
                        'change' => static fn(EmpireState $s): EmpireState => $s->with(['extra' => ['blessed' => 1]]),
                        'mail' => true],
                    ['event' => 'tithe', 'empire' => $ids[1], 'params' => [], 'public' => true],
                ];
            }
        };
        $this->play($r);
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->assertSame(3, $this->game->daily());
        $after = $this->reload($ann);
        $this->assertSame(0, $after->state->resources['gold'] ?? 0, 'never below none');
        $this->assertSame($ann->state->resources['food'] + 5, $after->state->resources['food']);
        $this->assertSame(100.0, $after->state->meter('morale'), 'kept within the meter');
        $this->assertSame(2.0, $after->state->effects['income'] ?? null);
        $this->assertSame(['blessed' => 1], $after->state->extra);
        $this->assertSame(1, $this->game->messages->unread($ann->userId));
        $census = $this->db()->fetchOne("SELECT subject_id, public, params FROM news WHERE event = 'census'");
        $this->assertSame([null, 1, ['count' => 2]], [$census['subject_id'], (int)$census['public'], json_decode((string)$census['params'], true)]);
        $this->assertSame([0, 1], array_map('intval', array_column($this->db()->fetchAll(
            "SELECT public FROM news WHERE event = 'tithe' ORDER BY subject_id"), 'public')));
        $this->assertSame($bob->state->resources, $this->reload($bob)->state->resources);
    }

    public function testTheNightlyRunResolvesTheNightsActionsAndLeavesAReport(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $this->assertSame(self::T0 - 86400 + 3 * 3600, $this->game->nightly->lastRun(self::T0));
        $this->assertSame(0, $this->game->nightly->run(), 'founded after the last run');
        $this->assertSame(['queued' => true, 'due_at' => null], $this->game->actions->perform($ann->id, 'envoy', $bob->id, []));
        $this->assertSame($ann->state->resources['gold'] - 30, $this->reload($ann)->state->resources['gold'], 'paid at once');
        $this->assertSame(50.0, $this->reload($ann)->state->meter('morale'), 'but it waits');
        $this->assertSame(0, $this->game->actions->resolve(), 'not for the timed task');

        $this->clock->set(self::T0 + 3 * 3600);
        $this->assertSame(2, $this->game->nightly->run());
        $this->assertSame(0, $this->game->nightly->run(), 'once a night');
        $after = $this->reload($ann);
        $this->assertSame(55.0, $after->state->meter('morale'));
        $this->assertSame('acted_on', $this->news($bob)[0]);
        $this->assertSame(self::T0 + 3 * 3600, $after->nightlyAt);
        $this->assertTrue($after->state->resources['food'] !== $ann->state->resources['food'], 'the night was a tick');

        $report = $this->game->nightly->unseen($ann->id);
        $this->assertCount(1, $report);
        $this->assertTrue(in_array('produced', array_column($report[0]['events'], 'event'), true));
        $this->assertSame([], $this->game->nightly->unseen($ann->id), 'shown once');
    }

    // ------------------------------------------------------------------ settings, pages, tasks and the API

    public function testTheSchemaChecksRulesetActionsAndTheNight(): void
    {
        $problem = function (string $path, callable $change): void {
            $c = self::config();
            $change($c);
            $all = implode("\n", (new RulesetSchema())->validate($c)) . ' ';
            $this->assertContains($path . ' ', $all, $path);
        };
        $this->assertSame([], (new RulesetSchema())->validate(self::config()));
        $problem('ruleset_actions.alms.params', function (array &$c): void { $c['ruleset_actions']['alms']['params'] = ['many']; });
        $problem('ruleset_actions.pray.items', function (array &$c): void { $c['ruleset_actions']['pray']['items'] = []; });
        $problem('ruleset_actions.alms.items', function (array &$c): void { $c['ruleset_actions']['alms']['items'] = ['a']; });
        $problem('ruleset_actions.pray.turns', function (array &$c): void { $c['ruleset_actions']['pray']['turns'] = [3, 1]; });
        $problem('ruleset_actions.alms.turns', function (array &$c): void { $c['ruleset_actions']['alms']['turns'] = -1; });
        $problem('ruleset_actions.alms.cost.gems', function (array &$c): void { $c['ruleset_actions']['alms']['cost'] = ['gems' => 1]; });
        $problem('ruleset_actions.alms.gives.gems', function (array &$c): void { $c['ruleset_actions']['alms']['gives'] = ['gems' => 1]; });
        $problem('ruleset_actions.alms.meters.luck', function (array &$c): void { $c['ruleset_actions']['alms']['meters'] = ['luck' => 1]; });
        $problem('ruleset_actions.alms.max_amount', function (array &$c): void { $c['ruleset_actions']['alms']['max_amount'] = 0; });
        $problem('ruleset_actions.letter.queue', function (array &$c): void { $c['ruleset_actions']['letter']['queue'] = 0; });
        $problem('ruleset_actions.envoy.queue', function (array &$c): void { unset($c['nightly']); });
        $problem('ruleset_actions.pilfer.page', function (array &$c): void { $c['ruleset_actions']['pilfer']['page'] = 'Dark Alley'; });
        $problem('nightly.hour', function (array &$c): void { $c['nightly']['hour'] = 24; });
        $problem('nightly.tick', function (array &$c): void { $c['nightly']['tick'] = 'yes'; });
    }

    public function testARulesetClassMayAddPagesAndTimedTasks(): void
    {
        $r = new class (self::config()) extends Thief implements RulesetPages {
            public function routes(ModuleRoutes $routes, Web $web): void
            {
                $routes->get('status', static fn(): string => 'status');
            }

            public function tasks(RulesetTasks $tasks): void
            {
                $tasks->add('tidy', static fn(): string => 'tidied', 60);
            }
        };
        $this->play($r);
        $scheduler = new Scheduler($this->db());
        $this->game->schedule($scheduler);
        foreach (['test_tidy', 'actions', 'nightly', 'daily'] as $task) {
            $this->assertTrue(in_array($task, $scheduler->taskNames(), true), $task);
        }
        $router = new Router();
        $r->routes(new ModuleRoutes($router, 'test', '/r/'), $this->web());
        $this->assertSame(200, $router->match('GET', '/r/test/status')['status']);
        $this->assertSame(404, $router->match('GET', '/m/test/status')['status']);
    }

    public function testTheApiAndTheActionsPage(): void
    {
        $this->play();
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $api = new EmpireApi($this->game);
        $this->assertSame(['result' => ['stolen' => 100], 'turns' => 1],
            ($api->actions()['act']['run'])($ann->userId, ['action' => 'pilfer', 'target' => (string)$bob->id]));
        ($api->actions()['act']['run'])($ann->userId, ['action' => 'letter', 'target' => $bob->id]);
        $this->assertCount(1, $api->state($ann->userId)['queued_actions']);

        $web = $this->web();
        (new PlayerAuth($web->session, $this->game->players))->signIn($ann->userId);
        $pages = new EmpirePagesController($web->view, $this->game, $web->players, $web->csrf, $web->session, $web->lang);
        $page = $pages->actions();
        $this->assertContains('action="/empire/act/act"', $page);
        $this->assertContains('value="alms"', $page);
        $this->assertContains('<option value="moon">', $page);
        $this->assertNotContains('value="pilfer"', $page, 'pilfer is on its own page');
        $this->assertContains('Waiting', $page, 'the queued letter');
        $this->assertContains('value="pilfer"', $pages->actions('shadows'));
        $this->assertContains('href="/empire/actions"', (new GameController($web->view, $this->game, $web->players, $web->csrf,
            $web->session, $web->lang, $pages))->show(), 'the Actions tab');
    }

    private function web(): Web
    {
        $session = new Session();
        $csrf = new Csrf($session);
        $lang = new Lang('test');
        $view = new View(['config' => static::$config, 'csrf' => $csrf, 'ruleset' => self::config(), 'gameName' => 'Test',
            'admin' => false, 'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
            'moduleLinks' => [], 'adminLinks' => []]);
        return new Web($view, $csrf, $session, $lang, new PlayerAuth($session, $this->game->players), static::$config);
    }
}

/** The test ruleset with two actions of its own: pilfer takes 10% of the target's gold; a letter is kept. */
class Thief extends ConfigRuleset
{
    public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
    {
        if ($key === 'pilfer' && $target !== null) {
            $n = intdiv($target->resources['gold'] ?? 0, 10);
            $out = new ActionResult(Costs::receive($self, ['gold' => $n]),
                $target->with(['resources' => ['gold' => ($target->resources['gold'] ?? 0) - $n] + $target->resources]));
            $out->notify('target', 'pilfered', ['amount' => $n], named: false, mail: true);
            $out->effect('target', 'income', 0.9, 60);
            $out->result = ['stolen' => $n];
            return $out;
        }
        if ($key === 'letter' && $target !== null) {
            return new ActionResult($self, $target->with(['extra' => ['letter' => 'a letter'] + $target->extra]));
        }
        return parent::perform($key, $self, $target, $params, $context);
    }

    public function nightly(EmpireState $state, TickContext $context): TickReport
    {
        return $context->nightly ? parent::nightly($state, $context) : new TickReport($state);
    }
}
