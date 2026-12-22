<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Csrf;
use RealmForge\Core\Database;
use RealmForge\Core\Lang;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Router;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Core\Web;
use RealmForge\Engine\EmpirePaths;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Services\Migrator;

/**
 * A ruleset's own web paths for the game's pages (#206, docs/RULESETS.md#paths), on the `test` ruleset with its `paths` section set
 * from RF_TEST_PATHS: a server that shows /empire as /cart and /messages as /inbox serves the pages there, every link and redirect
 * on them uses the new paths, a form still names where it came from, and the old paths answer 301 (a page) or 308 (a post) with the
 * query string kept. The longest-prefix rule and the route table are checked on the game's own routes. Needs the test database server.
 */
final class RulesetPathsPageTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';
    /** @var array<string,mixed> */
    private static array $config = [];

    public function skipReason(): ?string
    {
        return self::$skip;
    }

    public static function setUpBeforeClass(): void
    {
        self::$skip = null;
        $name = DbTestCase::createDatabase();
        if (is_array($name)) {
            self::$skip = $name['skip'];
            return;
        }
        self::$dbName = $name;
        $settings = DbTestCase::serverSettings() + ['database' => $name];
        $config = Config::load();
        $config['database'] = $settings + ['configured' => true];
        self::$config = $config;
        $result = (new Migrator(new Database($config), 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_paths_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
    }

    /** @param array<string,string> $paths */
    private function server(array $paths = ['empire' => 'cart', 'messages' => 'inbox']): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig, 'RF_TEST_PATHS' => (string)json_encode($paths)]);
        $s->start();
        return $s;
    }

    /** Post a form from $page with its CSRF token; returns the response of the POST. */
    private function post(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        return $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
    }

    /** Post a form and follow its redirect; returns the page it leads to, with the redirect's own address. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $posted = $this->post($http, $page, $action, $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        $to = $posted['headers']['location'] ?? '/';
        return ['location' => $to] + $http->request('GET', $to);
    }

    /** Every href and form action on a page that points at a game page by its engine path. @return list<string> */
    private static function enginePaths(string $html): array
    {
        preg_match_all('~(?:href|action|formaction|value)="(/(?:empire|messages)(?:[/?][^"]*)?)"~', $html, $m);
        return $m[1];
    }

    /** A player signs up (the redirect goes to the ruleset's empire page) and founds an empire there. */
    private function player(HttpServer $http, string $name, string $realm): array
    {
        $signup = $this->submit($http, '/signup', '/signup', ['username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->assertSame('/cart', $signup['location'], 'sign-up goes to the ruleset\'s empire page');
        $this->assertContains('action="/cart/new"', $signup['body']);
        $founded = $this->submit($http, '/cart', '/cart/new', ['name' => $realm, 'race' => 'human']);
        $this->assertSame('/cart', $founded['location']);
        return $founded;
    }

    public function testThePagesAreServedAtTheRulesetsPaths(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $bob = $this->server();
        try {
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
            $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Paths Round', 'days' => '14']);

            $founded = $this->player($ann, 'ann', 'Annwood');
            $this->player($bob, 'bob', 'Bobshire');
            $this->assertSame([], self::enginePaths($founded['body']), 'no link or form on the empire page names an engine path');
            foreach (['/cart/war', '/cart/diplomacy', '/cart/market', '/inbox'] as $tab) {
                $this->assertContains('href="' . $tab . '"', $founded['body'], "the tab $tab");
            }
            $this->assertContains('href="/cart" aria-current="page"', $founded['body'], 'the open tab is marked');
            $this->assertContains('action="/cart/turns"', $founded['body']);
            $this->assertContains('action="/cart/build"', $founded['body']);
            // the top bar, the front page and the other core pages link the empire at its new path, and keep their own paths
            foreach (['/', '/rankings', '/news', '/round'] as $core) {
                $html = $ann->request('GET', $core)['body'];
                $this->assertContains('href="/cart"', $html, "$core links the empire page");
                $this->assertSame([], self::enginePaths($html), $core);
            }
            $this->assertContains('href="/rankings"', $ann->request('GET', '/cart')['body'], 'core pages keep their paths');

            // every page of the game renders at its path, with its links and forms on the new paths
            foreach (['/cart/war', '/cart/diplomacy', '/cart/market', '/inbox'] as $url) {
                $page = $ann->request('GET', $url);
                $this->assertSame(200, $page['status'], $url);
                $this->assertSame([], self::enginePaths($page['body']), "$url names no engine path");
            }
            $war = $ann->request('GET', '/cart/war')['body'];
            $this->assertContains('action="/cart/act/target_filters"', $war);
            $this->assertContains('name="back" value="/cart/war"', $war);
            $this->assertContains('formaction="/cart/act/op_chance"', $war);
            $this->assertContains('action="/cart/act/propose_treaty"', $ann->request('GET', '/cart/diplomacy')['body']);

            // a form names where it came from by the new path, or by the engine path an older template wrote: both go back there
            $page = $this->submit($ann, '/cart', '/cart/act/turns_reminder', ['back' => '/cart/war', 'on' => '1']);
            $this->assertSame('/cart/war', $page['location']);
            $this->assertContains('Saved your turns reminder.', $page['body']);
            $page = $this->submit($ann, '/cart', '/cart/act/turns_reminder', ['back' => '/empire/diplomacy', 'on' => '1']);
            $this->assertSame('/cart/diplomacy', $page['location'], 'an engine path in back is taken; the redirect uses the new one');
            $page = $this->submit($ann, '/cart', '/cart/act/turns_reminder', ['back' => '/elsewhere', 'on' => '1']);
            $this->assertSame('/cart', $page['location'], 'a place that is not a game page goes to the empire page');
            $page = $this->submit($ann, '/cart', '/cart/turns', ['action' => '', 'times' => '1']);
            $this->assertSame('/cart', $page['location'], 'an action redirects to the new path');
            $this->assertContains('You spent 1 turn', $page['body']);
            // a post sent to the old path with a one-time token is only moved on: the token is still unused at the new path
            $form = ['csrf_token' => HttpServer::csrf($page['body']), '_once' => str_repeat('c', 32), 'action' => '', 'times' => '1'];
            $this->assertSame(308, $ann->request('POST', '/empire/turns', $form)['status']);
            $ran = $ann->request('POST', '/cart/turns', $form);
            $this->assertSame(303, $ran['status']);
            $after = $ann->request('GET', $ran['headers']['location'] ?? '/');
            $this->assertContains('You spent 1 turn', $after['body']);
            $this->assertNotContains('Already done', $after['body'], 'the redirect did not use up the form');

            // messages: the form, the thread list, a thread and its reply all use the new paths
            $mail = $ann->request('GET', '/inbox')['body'];
            $this->assertContains('name="back" value="/inbox"', $mail);
            preg_match('/<option value="(\d+)">Bobshire<\/option>/', $mail, $m);
            $sent = $this->submit($ann, '/inbox', '/cart/act/send_message',
                ['back' => '/inbox', 'to' => $m[1] ?? '', 'subject' => 'Hello', 'body' => 'Well met.']);
            $this->assertSame('/inbox', $sent['location']);
            $this->assertContains('Your message to Bobshire is sent', $sent['body']);
            $theirs = $bob->request('GET', '/inbox')['body'];
            $this->assertTrue(preg_match('~href="/inbox/(\d+)">Hello<~', $theirs, $t) === 1, 'the thread is linked at the new path');
            $thread = '/inbox/' . $t[1];
            $this->assertSame([], self::enginePaths($theirs));
            $read = $bob->request('GET', $thread);
            $this->assertSame(200, $read['status']);
            $this->assertContains('href="/inbox">Back to messages', $read['body']);
            $this->assertContains('name="back" value="' . $thread . '"', $read['body']);
            $this->assertSame([], self::enginePaths($read['body']));
            $again = $this->submit($bob, $thread, '/cart/act/reply_message', ['back' => $thread, 'thread' => $t[1], 'body' => 'Agreed.']);
            $this->assertSame($thread, $again['location'], 'back to the thread');
            $this->assertContains('Your reply is sent', $again['body']);
            $this->assertSame(404, $ann->request('GET', '/inbox/99999')['status']);

            // the admin's navigation page lists the links by key, and hiding the empire link hides it at its new path
            $nav = $admin->request('GET', '/admin/navigation');
            $this->assertSame(200, $nav['status']);
            $this->assertContains('<code>empire</code>', $nav['body']);
            $keys = ['rankings', 'news', 'round', 'hall_of_fame', 'tokens', 'preferences'];
            $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => array_fill_keys($keys, '1'),
                'position' => array_combine($keys, array_map('strval', range(1, count($keys))))]);
            $this->assertNotContains('href="/cart"', $ann->request('GET', '/rankings')['body'], 'the hidden empire link is gone from the bar');
        } finally {
            $admin->stop();
            $ann->stop();
            $bob->stop();
        }
    }

    public function testTheOldPathsRedirect(): void
    {
        $http = $this->server();
        try {
            // a page: 301, and the query string and the rest of the path are kept
            foreach ([
                '/empire' => '/cart',
                '/empire/' => '/cart/',
                '/empire/war' => '/cart/war',
                '/empire/war?x=1&y=2' => '/cart/war?x=1&y=2',
                '/messages' => '/inbox',
                '/messages/3?a=b' => '/inbox/3?a=b',
            ] as $old => $new) {
                $r = $http->request('GET', $old);
                $this->assertSame(301, $r['status'], "GET $old");
                $this->assertSame($new, $r['headers']['location'] ?? '', "GET $old goes to $new");
                $this->assertSame(301, $http->request('HEAD', $old)['status'] ?? 0, "HEAD $old");
            }
            // a post keeps its method: 308
            foreach (['/empire/turns' => '/cart/turns', '/empire/act/attack?back=1' => '/cart/act/attack?back=1',
                '/empire/offers/12/accept' => '/cart/offers/12/accept'] as $old => $new) {
                $r = $http->request('POST', $old, ['x' => 'y']);
                $this->assertSame(308, $r['status'], "POST $old");
                $this->assertSame($new, $r['headers']['location'] ?? '', "POST $old goes to $new");
            }
            // the new paths are real pages, and a path under neither name is a 404
            $this->assertSame(303, $http->request('GET', '/cart')['status'], 'signed out, the empire page asks to sign in');
            $this->assertSame(404, $http->request('GET', '/cart/nope')['status']);
            $this->assertSame(405, $http->request('POST', '/cart/war')['status'], 'the war page is a GET');
        } finally {
            $http->stop();
        }
    }

    public function testPathsLeftAloneKeepTheDefaults(): void
    {
        $http = $this->server(['messages' => 'inbox']);
        try {
            $this->assertSame(303, $http->request('GET', '/empire')['status'], '/empire is still the empire page (sign-in)');
            $this->assertSame(303, $http->request('GET', '/inbox')['status']);
            $this->assertSame(301, $http->request('GET', '/messages')['status']);
            $this->assertSame('/inbox', $http->request('GET', '/messages')['headers']['location'] ?? '');
            $this->assertSame(301, $http->request('GET', '/messages/5')['status']);
        } finally {
            $http->stop();
        }
    }

    public function testNoPathsServesTheDefaultPaths(): void
    {
        $http = $this->server([]);
        try {
            $this->assertSame(303, $http->request('GET', '/empire')['status']);
            $this->assertSame(404, $http->request('GET', '/cart')['status']);
            $this->assertSame(200, $http->request('GET', '/')['status']);
        } finally {
            $http->stop();
        }
    }

    // ------------------------------------------------------------------ the game's own routes

    /** @param array<string,string> $paths */
    private function routes(array $paths): array
    {
        $db = new Database(self::$config);
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['paths'] = $paths;
        // one ruleset action puts the Actions page's routes on the table
        $c['ruleset_actions'] = ['alms' => ['params' => ['amount'], 'max_amount' => 5, 'turns' => 0, 'cost' => ['gold' => 10], 'gives' => ['food' => 3]]];
        $game = new Game($db, new ConfigRuleset($c), self::$config, new Clock(1_800_000_000));
        $session = new Session();
        $csrf = new Csrf($session);
        $lang = new Lang('test');
        $view = new View(['config' => self::$config, 'csrf' => $csrf, 'ruleset' => $c, 'gameName' => 'Test', 'admin' => false,
            'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [], 'moduleLinks' => [], 'adminLinks' => [],
            'paths' => $game->paths()]);
        $router = new Router();
        $game->routes($router, new Web($view, $csrf, $session, $lang, new PlayerAuth($session, $game->players), self::$config));
        return [$game, $router];
    }

    private static function fill(string $path): string
    {
        return (string)preg_replace('/\{[a-z]+\}/', 'x', $path);
    }

    public function testEveryRouteMovesToItsMappedPathAndKeepsItsDefaultAsARedirect(): void
    {
        [$game, $router] = $this->routes(['empire' => 'cart', 'empire/actions' => 'cart/street', 'messages' => 'inbox/mail']);
        $this->assertSame('/cart/street/foo', $game->paths()->url('/empire/actions/foo'), 'the longest key wins');
        $this->assertSame('/cart/bank', $game->paths()->url('/empire/bank'));
        $this->assertSame('/cart', $game->homePath());
        $map = $game->paths()->map();
        ksort($map);
        $this->assertSame(['empire' => 'cart', 'empire/actions' => 'cart/street', 'messages' => 'inbox/mail'], $map);
        foreach (EmpirePaths::ROUTES as [$method, $path]) {
            $mapped = $game->paths()->url($path);
            $this->assertTrue($mapped !== $path, "$path is renamed");
            $m = $router->match($method, self::fill($mapped));
            $this->assertSame(200, $m['status'], "$method $mapped is routed");
            $old = $router->match($method, self::fill($path));
            $this->assertSame(200, $old['status'], "$method $path still answers (with a redirect)");
            $this->assertTrue($old['handler'] !== $m['handler'], "$path is not the page itself");
        }
        $this->assertSame('/empire', $game->paths()->engine('/cart'));
        // placeholder values arrive as the page's parameters
        $m = $router->match('GET', '/cart/street/shadows');
        $this->assertSame(['shadows'], $m['params']);
        $m = $router->match('POST', '/cart/offers/12/accept');
        $this->assertSame(['12'], $m['params']);
        $m = $router->match('GET', '/inbox/mail/7');
        $this->assertSame(['7'], $m['params']);
    }

    public function testWithNoMapTheRoutesAreTheEnginePaths(): void
    {
        [$game, $router] = $this->routes([]);
        $this->assertFalse($game->paths()->mapped());
        $this->assertSame('/empire', $game->homePath());
        foreach (EmpirePaths::ROUTES as [$method, $path]) {
            $this->assertSame(200, $router->match($method, self::fill($path))['status'], "$method $path");
        }
        $this->assertSame(404, $router->match('GET', '/cart')['status']);
    }

    public function testTwoPagesMayTradePlaces(): void
    {
        [$game, $router] = $this->routes(['empire/war' => 'empire/plans', 'empire/plans' => 'empire/war']);
        $war = $router->match('GET', '/empire/plans');
        $plans = $router->match('GET', '/empire/war');
        $this->assertSame(200, $war['status']);
        $this->assertSame(200, $plans['status']);
        $this->assertSame([$game->paths()->url('/empire/war'), $game->paths()->url('/empire/plans')], ['/empire/plans', '/empire/war']);
    }
}

