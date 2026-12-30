<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * Colours and themes over HTTP (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 4, #58 and #74), on a server running the `hearthvale`
 * ruleset (three themes: Hearth, the default, Moonlit and Parchment): the generated stylesheet and its caching, the
 * choice on the Preferences page, kept with the account and used on another device, the admin's limits and default on the
 * Settings page, what a visitor who is not signed in sees, a stale choice, and that admin pages and the Content-Security-
 * Policy are untouched. Needs the test database server.
 */
final class ThemesPageTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_themespage_' . bin2hex(random_bytes(4)) . '.php';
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

    private function signUp(HttpServer $http, string $name): void
    {
        $this->submit($http, '/signup', '/signup', ['username' => $name, 'email' => "$name@example.test", 'password' => 'password-123',
            'password_confirm' => 'password-123']);
    }

    /** The settings form with the theme settings given (and the other fields as a good form has them). */
    private function saveSettings(HttpServer $admin, string $offered, string $default): array
    {
        return $admin->request('POST', '/admin/settings', ['csrf_token' => HttpServer::csrf($admin->request('GET', '/admin/settings')['body']),
            'rounds__auto_start' => '1', 'rounds__pause_hours' => '6', 'rounds__days' => '20', 'rounds__name' => 'Season {n}',
            'rounds__hall_of_fame' => '10', 'messages__per_hour' => '20', 'scheduler__run_on_page_load' => '', 'backups__enabled' => '1',
            'backups__interval_hours' => '24', 'backups__keep' => '3', 'api__enabled' => '1', 'api__per_minute' => '60',
            'turns__warn_percent' => '90', 'reports__stale_minutes' => '360', 'targets__idle_hours' => '72',
            'themes__offered' => $offered, 'themes__default' => $default]);
    }

    /** The theme a page's generated stylesheet is for, and its address. @return array{0:string, 1:string}|null */
    private static function themeLink(string $html): ?array
    {
        if (preg_match('#<link rel="stylesheet" href="(/theme\.css\?t=([a-z_]+)&amp;v=[0-9a-f]{12})">#', $html, $m) !== 1) {
            return null;
        }
        return [$m[2], html_entity_decode($m[1])];
    }

    /** Every rendered page is free of inline styles. */
    private function assertNoInlineStyle(string $html, string $what): void
    {
        $this->assertNotContains('style=', $html, "$what has no style attribute");
        $this->assertNotContains('<style', $html, "$what has no style element");
    }

    public function testTheGeneratedStylesheetIsServedPerThemeAndCached(): void
    {
        $visitor = $this->server();
        try {
            $home = $visitor->request('GET', '/');
            $this->assertSame(200, $home['status']);
            $csp = $home['headers']['content-security-policy'] ?? '';
            $this->assertContains("style-src 'self'", $csp, 'the policy still allows only our own styles');
            $this->assertNotContains('unsafe-inline', $csp);
            $this->assertNoInlineStyle($home['body'], '/');

            // the order: the engine's sheet, the generated one, the ruleset's own
            $this->assertSame(1, preg_match('#href="/assets/css/site\.css\?v=\d+">\s*<link rel="stylesheet" href="(/theme\.css\?t=hearth&amp;v=[0-9a-f]{12})">'
                . '\s*<link rel="stylesheet" href="/ruleset/assets/style\.css\?v=#', $home['body'], $m), 'the theme follows the engine\'s sheet');
            $this->assertNotContains('parchment.css', $home['body'], 'only the theme chosen: Hearth has no sheet of its own');

            $css = $visitor->request('GET', html_entity_decode($m[1]));
            $this->assertSame(200, $css['status']);
            $this->assertContains('text/css', $css['headers']['content-type'] ?? '');
            $this->assertContains('public', $css['headers']['cache-control'] ?? '', 'one address per theme: the same for everyone, so it may be cached');
            $this->assertContains('max-age=86400', $css['headers']['cache-control'] ?? '');
            $this->assertContains('--bg: #1b1612;', $css['body'], 'a theme\'s colours reach the stylesheet');
            $this->assertContains('--accent: #e0a23a;', $css['body']);
            $this->assertContains('--font: ', $css['body']);
            foreach (['hearth', 'moonlit', 'parchment'] as $key) {
                $this->assertContains(".swatch-$key {", $css['body'], 'a swatch class for each theme');
            }
            $this->assertNotContains('style=', $css['body']);
            $this->assertNotContains('--bg: #f2e8d5', $css['body'], 'only its own theme\'s colours');
            $this->assertSame(substr(hash('sha256', $css['body']), 0, 12), substr($m[1], -12), 'the version is a hash of the text');

            $moon = $visitor->request('GET', '/theme.css?t=moonlit');
            $this->assertSame(200, $moon['status']);
            $this->assertContains('--bg: #0d1424;', $moon['body']);
            $this->assertContains('background-image: url("/ruleset/assets/moonlit.webp?v=', $moon['body'], 'a background image comes through the asset route');
            $parch = $visitor->request('GET', '/theme.css?t=parchment');
            $this->assertContains('color-scheme: light;', $parch['body']);
            $this->assertContains('--font: Georgia', $parch['body']);

            // no theme named: the server's default, not kept by a cache since the admin may change it
            $none = $visitor->request('GET', '/theme.css');
            $this->assertSame(200, $none['status']);
            $this->assertContains('--bg: #1b1612;', $none['body']);
            $this->assertContains('no-cache', $none['headers']['cache-control'] ?? '');
            foreach (['nothing', 'HEARTH', 'default', '..', 'hearth%00', 'hearth;x'] as $bad) {
                $this->assertSame(404, $visitor->request('GET', '/theme.css?t=' . $bad)['status'], "t=$bad is no theme");
            }

            // the image the Moonlit theme names is served by the asset route with its own type
            $image = $visitor->request('GET', '/ruleset/assets/moonlit.webp');
            $this->assertSame(200, $image['status']);
            $this->assertSame('image/webp', $image['headers']['content-type'] ?? '');
            $this->assertSame((string)file_get_contents(__DIR__ . '/../../rulesets/hearthvale/assets/moonlit.webp'), $image['body']);
            $this->assertSame('nosniff', $image['headers']['x-content-type-options'] ?? '');
            foreach (['moonlit.svg', 'moonlit.webp.php', 'moonlit.txt', 'sub/moonlit.webp', '..%2Fassets%2Fmoonlit.webp%00.php'] as $bad) {
                $this->assertSame(404, $visitor->request('GET', '/ruleset/assets/' . $bad)['status'], "$bad is refused");
            }
            $sheet = $visitor->request('GET', '/ruleset/assets/parchment.css');
            $this->assertSame(200, $sheet['status']);
            $this->assertContains('text/css', $sheet['headers']['content-type'] ?? '');
        } finally {
            $visitor->stop();
        }
    }

    public function testAPlayerChoosesAThemeAndItFollowsTheAccount(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        $phone = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Theme Round', 'days' => '14']);
            $this->signUp($ann, 'ann');

            // signed in and with no choice: the default, and the choice on the Preferences page
            $this->assertSame('hearth', self::themeLink($ann->request('GET', '/')['body'])[0] ?? '');
            $prefs = $ann->request('GET', '/account/preferences');
            $this->assertSame(200, $prefs['status']);
            $this->assertContains('action="/account/theme"', $prefs['body']);
            $this->assertSame(3, preg_match_all('#<input id="theme-([a-z_]+)" type="radio" name="theme" value="\1"#', $prefs['body'], $radios));
            $this->assertSame(['hearth', 'moonlit', 'parchment'], $radios[1]);
            $this->assertContains('value="hearth" checked', $prefs['body'], 'the default is ticked');
            $this->assertNotContains('value="moonlit" checked', $prefs['body']);
            foreach (['hearth' => 'Hearth', 'moonlit' => 'Moonlit', 'parchment' => 'Parchment'] as $key => $name) {
                $this->assertContains('<span class="swatch swatch-' . $key . '" aria-hidden="true"></span>', $prefs['body'], "$key's swatch is a class");
                $this->assertContains($name, $prefs['body']);
            }
            $this->assertNoInlineStyle($prefs['body'], '/account/preferences');
            $swatches = (string)$ann->request('GET', self::themeLink($prefs['body'])[1])['body'];
            $this->assertContains('.swatch-parchment {', $swatches, 'the page\'s stylesheet holds every swatch');

            // choose Parchment: saved, and the pages use it, its own sheet last
            $after = $this->submit($ann, '/account/preferences', '/account/theme', ['theme' => 'parchment']);
            $this->assertContains('Saved your theme', $after['body']);
            $this->assertContains('value="parchment" checked', $after['body']);
            $home = $ann->request('GET', '/')['body'];
            $this->assertSame('parchment', self::themeLink($home)[0] ?? '');
            $this->assertSame(1, preg_match('#theme\.css\?t=parchment[^>]*>\s*<link rel="stylesheet" href="/ruleset/assets/style\.css\?v=[0-9a-f]{12}">\s*'
                . '<link rel="stylesheet" href="/ruleset/assets/parchment\.css\?v=[0-9a-f]{12}">#', $home), 'the theme\'s own sheet comes after the ruleset\'s');
            $this->assertNoInlineStyle($home, '/ (Parchment)');
            foreach (['/empire', '/rankings', '/round', '/messages', '/account/tokens'] as $url) {
                $page = $ann->request('GET', $url)['body'];
                $this->assertSame('parchment', self::themeLink($page)[0] ?? '', "$url uses it");
                $this->assertNoInlineStyle($page, $url);
            }

            // kept with the account: another device signing in gets it; a visitor not signed in still gets the default
            $csrf = HttpServer::csrf($phone->request('GET', '/login')['body']);
            $phone->request('POST', '/login', ['csrf_token' => $csrf, 'login' => 'ann', 'password' => 'password-123']);
            $this->assertSame('parchment', self::themeLink($phone->request('GET', '/')['body'])[0] ?? '', 'on another device');
            $this->assertSame('hearth', self::themeLink($visitor->request('GET', '/')['body'])[0] ?? '', 'a visitor sees the default');
            $this->assertSame('hearth', self::themeLink($visitor->request('GET', '/rankings')['body'])[0] ?? '');

            // a theme that is not offered is refused, and a visitor cannot save one
            $kept = $this->submit($ann, '/account/preferences', '/account/theme', ['theme' => 'midnight']);
            $this->assertContains('Pick one of the themes shown', $kept['body']);
            $this->assertContains('value="parchment" checked', $kept['body'], 'the choice is unchanged');
            $this->assertSame('parchment', self::themeLink($ann->request('GET', '/')['body'])[0] ?? '');
            $csrf = HttpServer::csrf($visitor->request('GET', '/login')['body']);
            $post = $visitor->request('POST', '/account/theme', ['csrf_token' => $csrf, 'theme' => 'moonlit']);
            $this->assertSame(303, $post['status']);
            $this->assertSame('/login', $post['headers']['location'] ?? '');
            $noCsrf = $ann->request('POST', '/account/theme', ['theme' => 'moonlit']);
            $this->assertSame(303, $noCsrf['status']);
            $this->assertSame('parchment', self::themeLink($ann->request('GET', '/')['body'])[0] ?? '', 'a form with no token saves nothing');
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
            $phone->stop();
        }
    }

    public function testTheAdminLimitsTheThemesAndChangesTheDefault(): void
    {
        $admin = $this->server();
        $bea = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->signUp($bea, 'bea');
            $this->submit($bea, '/account/preferences', '/account/theme', ['theme' => 'parchment']);
            $this->assertSame('parchment', self::themeLink($bea->request('GET', '/')['body'])[0] ?? '');

            $form = $admin->request('GET', '/admin/settings')['body'];
            $this->assertContains("The ruleset's themes: hearth, moonlit, parchment.", $form);
            $this->assertContains('name="themes__offered"', $form);
            $this->assertContains('name="themes__default"', $form);

            // refused: a key that is no theme, a default that is no theme, a default that is not among those offered
            $bad = $this->saveSettings($admin, 'hearth, midnight', '');
            $this->assertSame(422, $bad['status']);
            $this->assertContains('midnight is not a theme of this ruleset', $bad['body']);
            $bad = $this->saveSettings($admin, '', 'midnight');
            $this->assertSame(422, $bad['status']);
            $this->assertContains('midnight is not a theme of this ruleset', $bad['body']);
            $bad = $this->saveSettings($admin, 'hearth, moonlit', 'parchment');
            $this->assertSame(422, $bad['status']);
            $this->assertContains('parchment is not among the offered themes', $bad['body']);
            $this->assertSame('hearth', self::themeLink($visitor->request('GET', '/')['body'])[0] ?? '', 'nothing was saved');

            // a new default: signed-out visitors and players with no choice see it; a player's own choice stays
            $this->assertSame(303, $this->saveSettings($admin, '', 'moonlit')['status']);
            $this->assertSame('moonlit', self::themeLink($visitor->request('GET', '/')['body'])[0] ?? '', 'a visitor not signed in sees the new default');
            $this->assertSame('parchment', self::themeLink($bea->request('GET', '/')['body'])[0] ?? '', 'her choice stays');
            $this->assertContains('value="moonlit"', $admin->request('GET', '/admin/settings')['body'], 'the form shows what is saved');
            $this->assertContains('(set here)', $admin->request('GET', '/admin/settings')['body']);
            $this->assertContains('value="moonlit">', $bea->request('GET', '/account/preferences')['body'], 'not ticked for her');
            $this->assertContains('--bg: #0d1424;', $visitor->request('GET', '/theme.css')['body'], 'and so does the unnamed stylesheet');

            // fewer offered: her choice is no longer offered, so she falls back to the default; two are still a choice
            $this->assertSame(303, $this->saveSettings($admin, 'hearth, moonlit', 'moonlit')['status']);
            $page = $bea->request('GET', '/account/preferences')['body'];
            $this->assertSame(2, preg_match_all('#type="radio" name="theme" value="#', $page), 'only the offered themes are shown');
            $this->assertNotContains('value="parchment"', $page);
            $this->assertContains('value="moonlit" checked', $page, 'the stale choice shows the default');
            $this->assertSame('moonlit', self::themeLink($bea->request('GET', '/')['body'])[0] ?? '', 'a stale choice falls back to the default');
            $refused = $this->submit($bea, '/account/preferences', '/account/theme', ['theme' => 'parchment']);
            $this->assertContains('Pick one of the themes shown', $refused['body'], 'a theme that is not offered cannot be chosen');

            // one theme offered: nothing to choose, so the choice is hidden, and everyone sees it
            $this->assertSame(303, $this->saveSettings($admin, 'hearth', '')['status']);
            $page = $bea->request('GET', '/account/preferences');
            $this->assertSame(200, $page['status']);
            $this->assertNotContains('action="/account/theme"', $page['body'], 'with one theme the choice is hidden');
            $this->assertNotContains('type="radio" name="theme"', $page['body']);
            $this->assertSame('hearth', self::themeLink($bea->request('GET', '/')['body'])[0] ?? '');
            $this->assertSame('hearth', self::themeLink($visitor->request('GET', '/')['body'])[0] ?? '');
            $one = $this->submit($bea, '/account/preferences', '/account/theme', ['theme' => 'hearth']);
            $this->assertContains('Pick one of the themes shown', $one['body'], 'and nothing is saved');

            // back to everything: her old choice is still hers
            $this->assertSame(303, $this->saveSettings($admin, '', '')['status']);
            $this->assertSame('parchment', self::themeLink($bea->request('GET', '/')['body'])[0] ?? '', 'her saved choice was kept');
            $this->assertSame('hearth', self::themeLink($visitor->request('GET', '/')['body'])[0] ?? '', 'the ruleset\'s default again');
        } finally {
            $admin->stop();
            $bea->stop();
            $visitor->stop();
        }
    }

    public function testAdminPagesIgnoreAllOfIt(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->assertSame('hearth', self::themeLink($visitor->request('GET', '/')['body'])[0] ?? '', 'player pages have it');
            $login = $visitor->request('GET', '/admin/login')['body'];
            $pages = ['/admin/login' => $login];
            foreach (['/admin', '/admin/players', '/admin/navigation', '/admin/settings', '/admin/announcements', '/admin/privacy',
                '/admin/backups', '/admin/modules', '/admin/ruleset'] as $url) {
                $r = $admin->request('GET', $url);
                $this->assertSame(200, $r['status'], $url);
                $pages[$url] = $r['body'];
            }
            foreach ($pages as $url => $html) {
                $this->assertNotContains('/theme.css', $html, "$url links no theme");
                // the tab's icon is the one thing of the ruleset's an admin page links (#185)
                $this->assertSame(2, substr_count($html, '/ruleset/assets/favicon.png?v='), "$url links the favicon");
                $this->assertNotContains('/ruleset/assets/', (string)preg_replace('#<link rel="(?:icon|apple-touch-icon)"[^>]*>#', '', $html),
                    "$url links nothing else of the ruleset's");
                $this->assertNotContains('swatch', $html);
                $this->assertContains('<main class="page w-full">', $html);
                $this->assertNoInlineStyle($html, $url);
            }
            // the admin's own sign-in and the player's choice do not change that: even an admin who is also a player
            $this->assertContains('/assets/css/site.css', $pages['/admin']);
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }
}
