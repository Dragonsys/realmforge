<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Sections;
use RealmForge\Services\Migrator;

/**
 * Layout and a ruleset's own style over HTTP (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 3, #75 and #100), on a server
 * running the `hearthvale` ruleset: its wide page and two-column empire page, the stylesheet its package serves (the route, what
 * it refuses, the cache-busting version), and that admin pages keep the engine's own width and style. Every page's
 * sections are in the engine's order, and the Content-Security-Policy still forbids inline styles. Needs the test
 * database server.
 */
final class LayoutPageTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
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
        $result = (new Migrator(new Database($config), 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_layoutpage_' . bin2hex(random_bytes(4)) . '.php';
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

    /** The data-section keys of a page, in order. @return list<string> */
    private static function keysIn(string $html): array
    {
        preg_match_all('/data-section="([a-z_.]+)"/', $html, $m);
        return $m[1];
    }

    /** The keys of each column of a page that has columns. @return array<string,list<string>> */
    private static function columns(string $html): array
    {
        $out = [];
        foreach (preg_split('/<div class="column /', $html) ?: [] as $i => $part) {
            if ($i > 0) {
                preg_match('/^(\w+)"/', $part, $name);
                $out[$name[1]] = self::keysIn($part);
            }
        }
        return $out;
    }

    /** A page's sections are the page's, each once, in the engine's order. */
    private function assertEnginesOrder(string $page, string $html, string $url): void
    {
        $keys = self::keysIn($html);
        $this->assertTrue($keys !== [], "$url has sections");
        $this->assertSame(array_values(array_unique($keys)), $keys, "$url: a section twice");
        $positions = [];
        foreach ($keys as $key) {
            $at = array_search($key, Sections::KEYS[$page], true);
            $this->assertTrue($at !== false, "$url: $key is not a section of $page");
            $positions[] = $at;
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, "$url: the sections are in the engine's order (" . implode(', ', $keys) . ')');
    }

    public function testTheRulesetsStylesheetIsServedFromItsPackage(): void
    {
        $visitor = $this->server();
        try {
            $home = $visitor->request('GET', '/');
            $this->assertSame(200, $home['status']);
            $this->assertContains("style-src 'self'", $home['headers']['content-security-policy'] ?? '', 'the policy still allows only our own styles');
            $this->assertNotContains('unsafe-inline', $home['headers']['content-security-policy'] ?? '');
            $this->assertNotContains('style=', $home['body']);
            $this->assertNotContains('<style', $home['body']);

            // loaded after the engine's (and the theme's generated sheet), with a version made from the file's content
            $this->assertSame(1, preg_match('#<link rel="stylesheet" href="(/assets/css/site\.css\?v=\d+)">\s*<link rel="stylesheet" '
                . 'href="/theme\.css\?t=hearth&amp;v=[0-9a-f]{12}">\s*<link rel="stylesheet" '
                . 'href="(/ruleset/assets/style\.css\?v=([0-9a-f]{12}))">#', $home['body'], $m), 'the ruleset\'s sheet follows the engine\'s');
            $file = (string)file_get_contents(__DIR__ . '/../../rulesets/hearthvale/assets/style.css');
            $this->assertSame(substr(hash('sha256', $file), 0, 12), $m[3], 'the version is a hash of the file');

            $css = $visitor->request('GET', $m[2]);
            $this->assertSame(200, $css['status']);
            $this->assertContains('text/css', $css['headers']['content-type'] ?? '');
            $this->assertSame($file, $css['body']);
            $this->assertContains('public', $css['headers']['cache-control'] ?? '');
            $this->assertSame(200, $visitor->request('GET', '/ruleset/assets/style.css')['status'], 'with no version too');

            // nothing else of the package, and nothing outside its assets folder
            foreach (['config.php', 'ruleset.json', 'README.md', 'nothing.css', 'style.css/x', 'sub/style.css', 'lang/en.php',
                '..%2Fconfig.php', '%2e%2e%2fconfig.php', '..%2F..%2Fconfig%2Flocal.php', '.css', 'style.php', 'style.css%00.php', ''] as $name) {
                $r = $visitor->request('GET', '/ruleset/assets/' . $name);
                $this->assertSame(404, $r['status'], "/ruleset/assets/$name is refused");
                $this->assertNotContains('<?php', $r['body'], 'no code');
                $this->assertNotContains('letter-spacing', $r['body']);
            }
            $this->assertSame(404, $visitor->request('GET', '/ruleset/assets')['status']);
        } finally {
            $visitor->stop();
        }
    }

    public function testAdminPagesKeepTheEnginesOwnWidthAndStyle(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $page = $visitor->request('GET', '/')['body'];
            $this->assertContains('<main class="page w-wide">', $page, 'the demo sets a wide page');
            $this->assertContains('/ruleset/assets/style.css', $page);

            $login = $admin->request('GET', '/admin/login')['body'];
            $this->adminSignIn($admin);
            foreach (['/admin/login' => $login, '/admin' => $admin->request('GET', '/admin')['body'],
                '/admin/players' => $admin->request('GET', '/admin/players')['body'],
                '/admin/navigation' => $admin->request('GET', '/admin/navigation')['body'],
                '/admin/settings' => $admin->request('GET', '/admin/settings')['body']] as $url => $html) {
                $this->assertContains('<main class="page w-full">', $html, "$url is as wide as the engine's");
                $this->assertNotContains('/ruleset/assets/style.css', $html, "$url loads no ruleset sheet");
                $this->assertNotContains('w-wide', $html);
                $this->assertNotContains('data-section', $html, "$url has no sections");
                $this->assertNotContains('style=', $html);
            }
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }

    public function testTheEmpirePageGoesIntoColumnsAndEveryOtherPageKeepsTheEnginesOrder(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Layout Round', 'days' => '14']);
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);
            $this->submit($ann, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'human']);

            // the demo's layout: a main column (2/3) and a side column (1/3)
            $empire = $ann->request('GET', '/empire')['body'];
            $this->assertContains('<main class="page w-wide">', $empire);
            $this->assertContains('<div class="columns cols-2 p-2-1">', $empire);
            $columns = self::columns($empire);
            $this->assertSame(['main', 'side'], array_keys($columns));
            $present = array_merge($columns['main'], $columns['side']);
            $this->assertSame(array_values(array_unique($present)), $present, 'a section is in one column only');
            $this->assertSame(self::keysIn($empire), $present, 'the sections are in column order');
            $this->assertSame(0, count(array_diff($present, Sections::KEYS['empire'])), 'only known keys');
            $this->assertTrue(count(array_diff(['empire.overview', 'empire.land', 'empire.buildings', 'empire.stores', 'empire.forces'], $present)) === 0,
                'the page has its sections');
            // the side column holds what the layout names there, in its order
            $this->assertSame(['empire.stores', 'empire.pools', 'empire.bonuses', 'empire.news'],
                array_values(array_intersect(['empire.stores', 'empire.pools', 'empire.bonuses', 'empire.news'], $columns['side'])));
            $this->assertSame(['empire.stores'], array_slice($columns['side'], 0, 1));
            foreach ($columns['side'] as $key) {
                $this->assertTrue(in_array($key, ['empire.stores', 'empire.pools', 'empire.bonuses', 'empire.news'], true), "$key is in the side column");
            }
            // the main column: the named ones first, in its order, then every other section in the engine's order
            $named = ['empire.since', 'empire.report', 'empire.overview', 'empire.land', 'empire.buildings'];
            $main = $columns['main'];
            $head = array_slice($main, 0, count(array_intersect($named, $main)));
            $this->assertSame(array_values(array_intersect($named, $main)), $head, 'the named sections come first, in the layout\'s order');
            $rest = array_slice($main, count($head));
            $order = array_map(static fn(string $k): int => (int)array_search($k, Sections::KEYS['empire'], true), $rest);
            $sorted = $order;
            sort($sorted);
            $this->assertSame($sorted, $order, 'the sections the layout does not name keep the engine\'s order');
            $this->assertTrue(in_array('empire.forces', $rest, true) && in_array('empire.workers', $rest, true), 'unnamed sections are not lost');
            $this->assertNotContains('style=', $empire);

            // the pages the layout does not name: the sections in a grid, in the engine's order
            foreach (['war' => '/empire/war', 'diplomacy' => '/empire/diplomacy', 'market' => '/empire/market',
                'bank' => '/empire/bank', 'offers' => '/empire/offers', 'messages' => '/messages', 'tokens' => '/account/tokens'] as $page => $url) {
                $html = $ann->request('GET', $url)['body'];
                $this->assertContains('<div class="sections">', $html, "$url is a grid of sections");
                $this->assertNotContains('class="columns', $html);
                $this->assertEnginesOrder($page, $html, $url);
                $this->assertNotContains('style=', $html);
            }
            foreach (['home' => '/', 'rankings' => '/rankings', 'news' => '/news', 'round' => '/round', 'hall_of_fame' => '/hall-of-fame'] as $page => $url) {
                $html = $visitor->request('GET', $url)['body'];
                $this->assertContains('<main class="page w-wide">', $html);
                $this->assertNotContains('style=', $html);
                if (self::keysIn($html) !== []) {
                    $this->assertEnginesOrder($page, $html, $url);
                }
            }
            $round = $ann->request('GET', '/round')['body'];
            $this->assertEnginesOrder('round', $round, '/round');
            $this->assertContains('id="round-pace"', $round, 'a section keeps its anchor');
            $this->assertContains('data-section="round.pace"', $round);
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
        }
    }
}
