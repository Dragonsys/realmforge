<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\NavigationSettings;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

/**
 * Names and navigation over HTTP (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 2, #59 and #71), on a server running the `hearthvale`
 * ruleset: the demo's renamed things and pages, its own order and external link, a module's link, and the admin's
 * Navigation page (its form and token, what it saves, that it wins over the ruleset's choices and can be undone).
 * Needs the test database server.
 */
final class NavigationPageTest extends TestCase
{
    private const GUIDE = 'https://github.com/Dragonsys/realmforge/blob/main/docs/RULESETS.md';

    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
    private static string $localConfig = '';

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
        self::$db = new Database($config);
        $result = (new Migrator(self::$db, 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_navpage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'hearthvale'],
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

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** The links of the top bar on a page, as one line. */
    private function bar(string $html): string
    {
        $this->assertSame(1, preg_match('#<header class="site-header">.*?<nav>(.*?)</nav>#s', $html, $m), 'the top bar');
        return trim((string)preg_replace('/\s+/', ' ', $m[1]));
    }

    /** The bar's links only: their text, in order. @return list<string> */
    private function labels(string $html): array
    {
        preg_match_all('#<a [^>]*>([^<]*)</a>#', $this->bar($html), $m);
        return array_map(html_entity_decode(...), $m[1]);
    }

    public function testTheDemoRenamesItsThingsAndPagesAndOrdersItsBar(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        try {
            // before anything else: the demo's bar for a visitor, with its link on another site and no target
            $home = $visitor->request('GET', '/')['body'];
            $this->assertSame('<a href="/round">Round</a> <a href="/rankings">Standings</a> <a href="/news">News</a> '
                . '<a href="/map">Map</a> <a href="/hall-of-fame">Hall of Fame</a> <a href="' . self::GUIDE . '" rel="noopener noreferrer">Ruleset guide</a> '
                . '<a href="/login">Sign in</a> <a href="/signup">Sign up</a>', $this->bar($home));
            $this->assertContains('<a href="/privacy">Privacy</a>', $home, 'the footer\'s link stays');
            $this->assertContains('<h1>Standings</h1>', $visitor->request('GET', '/rankings')['body']);
            $this->assertContains('<title>Standings - Hearthvale</title>', $visitor->request('GET', '/rankings')['body']);
            $this->assertNotContains('target=', $home);
            $this->assertNotContains('style=', $home);

            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Nav Round', 'days' => '14']);
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);

            // founding a realm: the engine's words with the demo's own
            $found = $ann->request('GET', '/empire')['body'];
            $this->assertContains('<h1>Found your realm</h1>', $found);
            $this->assertContains('Realm name</label>', $found);
            $this->assertContains('Found my realm</button>', $found);
            $this->assertContains('<title>Found your realm - Hearthvale</title>', $found);
            $page = $this->submit($ann, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'human']);
            $this->assertNotContains('Found your realm', $page['body']);
            $again = $this->submit($ann, '/empire', '/empire/new', ['name' => 'Annwood II', 'race' => 'human']);
            $this->assertContains('You already have a realm in this round.', $again['body'], 'a refusal speaks of realms too');

            // a signed-in player: My realm, and the tabs with the demo's page names
            $this->assertSame(['Round', 'Standings', 'News', 'Map', 'Hall of Fame', 'Ruleset guide', 'My realm', 'API tokens', 'Preferences'],
                $this->labels($again['body']));
            $tabs = (string)preg_replace('/\s+/', ' ', $again['body']);
            foreach (['<a href="/empire" aria-current="page">Realm</a>' => '/empire', '<a href="/empire/war">Marches</a>' => '/empire',
                '<a href="/empire/diplomacy">Embassy</a>' => '/empire', '<a href="/empire/market">Market square</a>' => '/empire',
                '<a href="/messages">Messages</a>' => '/empire'] as $link => $at) {
                $this->assertContains($link, $tabs);
            }
            $this->assertContains('aria-label="Your realm"', $again['body']);
            $war = $ann->request('GET', '/empire/war')['body'];
            $this->assertContains('<h1>Marches</h1>', $war);
            $this->assertContains('<title>Marches - Hearthvale</title>', $war);
            $diplomacy = $ann->request('GET', '/empire/diplomacy')['body'];
            $this->assertContains('<h1>Embassy</h1>', $diplomacy);
            $this->assertContains('<h2>Fellowship</h2>', $diplomacy);
            $this->assertContains('Found a fellowship', $diplomacy);
            $this->assertContains('<h1>Market square</h1>', $ann->request('GET', '/empire/market')['body']);
            $this->assertContains('<h1>Messages</h1>', $ann->request('GET', '/messages')['body'], 'what the demo does not rename stays');
            $this->assertContains('<h2>Top realms</h2>', $ann->request('GET', '/')['body']);
            $this->assertContains('Give up your realm', $ann->request('GET', '/empire')['body']);
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
        }
    }

    public function testAModulesLinkHasItsKeyAndTheAdminChoosesWhatShows(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin/modules', '/admin/modules/chronicle/install', []);
            $this->submit($admin, '/admin/modules', '/admin/modules/chronicle/enable', []);
            $this->assertSame(['Round', 'Standings', 'News', 'Map', 'Hall of Fame', 'War chronicle', 'Ruleset guide', 'Sign in', 'Sign up'],
                $this->labels($visitor->request('GET', '/')['body']), 'a module\'s link comes before the ruleset\'s');

            // the form: every key in the bar's order, the demo's choices in force, the module and the footer's link
            $this->assertSame(303, $visitor->request('GET', '/admin/navigation')['status'], 'signed out, the page is the admin\'s');
            $this->assertContains('/admin/login', $visitor->request('GET', '/admin/navigation')['headers']['location'] ?? '');
            $form = $admin->request('GET', '/admin/navigation');
            $this->assertSame(200, $form['status']);
            $body = $form['body'];
            $this->assertContains('<h1>Navigation</h1>', $body);
            $this->assertContains('<a href="/admin/navigation" aria-current="page">Navigation</a>', $body, 'it is in the admin menu');
            $this->assertContains('the ruleset\'s choices are in force.', $body);
            $this->assertSame(['round', 'rankings', 'news', 'map', 'hall_of_fame', 'module:chronicle', 'guide', 'empire', 'tokens', 'preferences', 'privacy'],
                $this->keys($body));
            $this->assertContains('name="show[module:chronicle]" value="1" checked', $body);
            $this->assertContains('name="position[round]" value="1"', $body);
            $this->assertContains('name="position[module:chronicle]" value="6"', $body);
            $this->assertNotContains('style=', $body);

            // a form with no token saves nothing
            $bad = $admin->request('POST', '/admin/navigation', ['show' => ['rankings' => '1']]);
            $this->assertSame(303, $bad['status']);
            $this->assertContains('The form expired', $admin->request('GET', $bad['headers']['location'] ?? '/admin/navigation')['body']);
            $this->assertSame(null, (new NavigationSettings(self::$db, new Clock()))->get(), 'nothing is stored');

            // hide News, the module and the guide, and put the Hall of Fame first: the admin's choices win
            $show = ['round' => '1', 'rankings' => '1', 'map' => '1', 'hall_of_fame' => '1', 'empire' => '1', 'tokens' => '1', 'preferences' => '1', 'privacy' => '1'];
            $position = ['hall_of_fame' => '0', 'round' => '2', 'rankings' => '3', 'news' => '4', 'map' => '5', 'module:chronicle' => '6', 'guide' => '7',
                'empire' => '8', 'tokens' => '9', 'preferences' => '10'];
            $saved = $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => $show, 'position' => $position]);
            $this->assertContains('The top bar is saved.', $saved['body']);
            $this->assertContains('your choices are in force now.', $saved['body']);
            $this->assertSame(['Hall of Fame', 'Round', 'Standings', 'Map', 'Sign in', 'Sign up'], $this->labels($visitor->request('GET', '/')['body']));
            $stored = (new NavigationSettings(self::$db, new Clock()))->get();
            $this->assertSame(['news', 'module:chronicle', 'guide'], $stored['hide'] ?? null);
            $this->assertSame(['hall_of_fame', 'round', 'rankings', 'news', 'map', 'module:chronicle', 'guide', 'empire', 'tokens', 'preferences'],
                $stored['order'] ?? null);
            $this->assertContains('name="show[news]" value="1"', $saved['body'], 'News is on the form still');
            $this->assertNotContains('name="show[news]" value="1" checked', $saved['body']);
            $this->assertContains('<a href="/privacy">Privacy</a>', $visitor->request('GET', '/')['body']);

            // the Settings page's reset leaves it alone
            (new Settings(self::$db, new Clock()))->reset();
            $this->assertSame(['news', 'module:chronicle', 'guide'], (new NavigationSettings(self::$db, new Clock()))->get()['hide'] ?? null);

            // the footer's link can be hidden; no key the form does not know is stored
            $show = ['round' => '1', 'rankings' => '1', 'news' => '1', 'map' => '1', 'hall_of_fame' => '1', 'module:chronicle' => '1', 'guide' => '1',
                'empire' => '1', 'tokens' => '1', 'preferences' => '1', 'module:nothing' => '1'];
            $saved = $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => $show, 'position' => ['module:nothing' => '1']]);
            $this->assertNotContains('<a href="/privacy">Privacy</a>', $visitor->request('GET', '/')['body']);
            $stored = (new NavigationSettings(self::$db, new Clock()))->get();
            $this->assertSame(['privacy'], $stored['hide'] ?? null);
            $this->assertSame(['hall_of_fame', 'round', 'rankings', 'news', 'map', 'module:chronicle', 'guide', 'empire', 'tokens', 'preferences'],
                $stored['order'] ?? null, 'only the form\'s keys are kept, and links given no position stay in the order they had');

            // back to the ruleset's choices
            $reset = $this->submit($admin, '/admin/navigation', '/admin/navigation', ['reset' => '1']);
            $this->assertContains('The top bar follows the ruleset&#039;s choices again.', $reset['body']);
            $this->assertContains('the ruleset\'s choices are in force.', $reset['body']);
            $this->assertSame(['Round', 'Standings', 'News', 'Map', 'Hall of Fame', 'War chronicle', 'Ruleset guide', 'Sign in', 'Sign up'],
                $this->labels($visitor->request('GET', '/')['body']));
            $this->assertContains('<a href="/privacy">Privacy</a>', $visitor->request('GET', '/')['body']);
            $this->assertSame(null, (new NavigationSettings(self::$db, new Clock()))->get());

            // the module off: its key leaves the form
            $this->submit($admin, '/admin/modules', '/admin/modules/chronicle/disable', []);
            $this->assertNotContains('module:chronicle', $admin->request('GET', '/admin/navigation')['body']);
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }

    /** The keys in the admin form's rows, in order. @return list<string> */
    private function keys(string $page): array
    {
        preg_match_all('#<td><code>([^<]+)</code></td>#', $page, $m);
        return $m[1];
    }
}
