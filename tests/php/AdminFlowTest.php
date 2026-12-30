<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

/**
 * The admin panel and the JSON API over HTTP in PHP's built-in server, on a server running the `test` ruleset:
 * settings, announcements, bans, backups and ending a round; a player's API token, reads and actions, refusals and
 * the rate limit. Needs the test database server (see DbTestCase).
 */
final class AdminFlowTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';
    private static string $backupDir = '';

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
        $result = (new Migrator(new Database($config), 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$backupDir = sys_get_temp_dir() . '/rf_flow_backups_' . bin2hex(random_bytes(4));
        self::$localConfig = sys_get_temp_dir() . '/rf_admin_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
            'backups' => ['dir' => self::$backupDir],
            'api' => ['per_minute' => 8],
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
        foreach (glob(self::$backupDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir(self::$backupDir);
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    /** Post a form from the page at $page, with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** @return array{status:int, headers:array<string,string>, json:mixed} */
    /** @param array<string,string> $headers */
    private function api(HttpServer $http, string $method, string $path, string $token, ?array $params = null, array $headers = []): array
    {
        $r = $http->request($method, '/api/v1' . $path, $params === null ? [] : (string)json_encode($params),
            ($token === '' ? [] : ['Authorization' => "Bearer $token"]) + $headers);
        return ['status' => $r['status'], 'headers' => $r['headers'], 'json' => json_decode($r['body'], true)];
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    public function testTheAdminPanel(): void
    {
        $http = $this->server();
        try {
            $this->assertSame(303, $http->request('GET', '/admin/players')['status'], 'admin pages need a sign-in');
            $this->adminSignIn($http);
            $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);

            // Settings: a bad value saves nothing; a good form does, and the dashboard follows it.
            $form = HttpServer::csrf($http->request('GET', '/admin/settings')['body']);
            $fields = ['csrf_token' => $form, 'rounds__auto_start' => '1', 'rounds__pause_hours' => '6', 'rounds__days' => '20',
                'rounds__name' => 'Season {n}', 'rounds__hall_of_fame' => '10', 'messages__per_hour' => '20',
                'scheduler__run_on_page_load' => '', 'backups__enabled' => '1', 'backups__interval_hours' => '24',
                'backups__keep' => '3', 'api__enabled' => '1', 'api__per_minute' => '8',
                'turns__warn_percent' => '90', 'reports__stale_minutes' => '360', 'targets__idle_hours' => '72'];
            $bad = $http->request('POST', '/admin/settings', ['rounds__days' => '999'] + $fields);
            $this->assertSame(422, $bad['status']);
            $this->assertContains('must be a whole number from 1 to 365', $bad['body']);
            $page = $this->submit($http, '/admin/settings', '/admin/settings', $fields);
            $this->assertContains('Settings saved', $page['body']);
            $this->assertContains('value="Season {n}"', $page['body']);

            // The page has a field for every editable setting, so sending its own form back as it stands saves.
            $html = $http->request('GET', '/admin/settings')['body'];
            foreach (array_keys(Settings::EDITABLE) as $name) {
                $this->assertContains('name="' . str_replace('.', '__', $name) . '"', $html, "the form has $name");
            }
            $own = [];
            preg_match_all('/<input\b[^>]*>/', $html, $inputs);
            foreach ($inputs[0] as $input) {
                if (preg_match('/name="([a-z_]+__[a-z_]+)"/', $input, $n) !== 1) {
                    continue;
                }
                if (str_contains($input, 'type="checkbox"')) {
                    $own[$n[1]] = str_contains($input, ' checked') ? '1' : '';
                } else {
                    $own[$n[1]] = preg_match('/value="([^"]*)"/', $input, $v) === 1 ? html_entity_decode($v[1]) : '';
                }
            }
            $page = $this->submit($http, '/admin/settings', '/admin/settings', $own);
            $this->assertContains('Settings saved', $page['body']);

            // Announcements show on every page.
            $page = $this->submit($http, '/admin/announcements', '/admin/announcements', ['message' => 'Double turns this weekend!', 'hours' => '48']);
            $this->assertContains('The announcement is up', $page['body']);
            $this->assertContains('Double turns this weekend!', $http->request('GET', '/news')['body']);

            // Backups: start one, let the task write it, then it is listed and downloads.
            $page = $this->submit($http, '/admin/backups', '/admin/backups', []);
            $this->assertContains('A backup has started', $page['body']);
            $this->assertContains('A backup is being written', $page['body']);
            $ran = $this->submit($http, '/admin', '/admin/tasks/backup/run', []);
            $this->assertContains('Ran backup: finished realmforge-', $ran['body']);
            $page = $http->request('GET', '/admin/backups');
            $this->assertSame(1, preg_match('/realmforge-\d{8}-\d{6}\.sql\.gz/', $page['body'], $m), 'the finished backup is listed');
            $file = $http->request('GET', '/admin/backups/' . $m[0]);
            $this->assertSame(200, $file['status']);
            $this->assertSame('application/gzip', $file['headers']['content-type'] ?? '');
            $copy = tempnam(sys_get_temp_dir(), 'rf_gz');
            file_put_contents($copy, $file['body']);
            $sql = implode('', gzfile($copy) ?: []);
            unlink($copy);
            $this->assertContains('CREATE TABLE `users`', $sql, 'every gzip member is read');
            $this->assertContains('SET FOREIGN_KEY_CHECKS = 1;', $sql);
            $this->assertSame(404, $http->request('GET', '/admin/backups/..%2Fconfig%2Flocal.php')['status']);

            // A player signs up, and the admin bans them.
            $http->request('POST', '/admin/logout', ['csrf_token' => HttpServer::csrf($page['body'])]);
            $this->submit($http, '/signup', '/signup', ['username' => 'mallory', 'email' => 'mal@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $this->submit($http, '/empire', '/empire/new', ['name' => 'Malland', 'race' => 'human']);
            $this->adminSignIn($http);
            $players = $http->request('GET', '/admin/players?q=mal');
            $this->assertContains('mal@example.test', $players['body']);
            $this->assertSame(1, preg_match('#/admin/players/(\d+)/ban#', $players['body'], $id));
            $page = $this->submit($http, '/admin/players', "/admin/players/{$id[1]}/ban", ['reason' => 'Botting']);
            $this->assertContains('Banned', $page['body']);
            $this->assertContains('Botting', $page['body']);
            $this->assertSame(303, $http->request('GET', '/empire')['status'], 'the banned player is signed out');

            // Ending the round early keeps its results for the Hall of Fame.
            $dash = $http->request('GET', '/admin');
            $this->assertSame(1, preg_match('#/admin/rounds/(\d+)/end#', $dash['body'], $round));
            $page = $this->submit($http, '/admin', "/admin/rounds/{$round[1]}/end", ['confirm' => '1']);
            $this->assertContains('The round has ended', $page['body']);
            $this->assertContains('on its own 6 hour(s) after', $page['body'], 'auto start comes from the stored settings');
            $fame = $http->request('GET', '/hall-of-fame');
            $this->assertContains('Spring Round', $fame['body']);
            $this->assertContains('Malland', $fame['body']);
            $this->assertContains('Top empires', $fame['body']);
            $this->assertContains('Malland', $http->request('GET', "/hall-of-fame/{$round[1]}")['body']);
            $this->assertSame(404, $http->request('GET', '/hall-of-fame/999999')['status']);
        } finally {
            $http->stop();
        }
    }

    public function testAnIdempotencyKeyRunsAnApiActionOnce(): void
    {
        $http = $this->server();
        try {
            $this->adminSignIn($http);
            if (preg_match('#/admin/rounds/(\d+)/end#', $http->request('GET', '/admin')['body']) !== 1) {
                $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Key Round', 'days' => '14']);
            }
            $this->submit($http, '/signup', '/signup', ['username' => 'kay', 'email' => 'kay@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $page = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'retrying bot']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $page['body'], $m));
            $token = $m[0];
            $this->assertSame(200, $this->api($http, 'POST', '/actions/found', $token, ['name' => 'Kaywood', 'choices' => ['race' => 'human']])['status']);
            $before = $this->api($http, 'GET', '/me', $token)['json']['empire']['buildings']['house'] ?? 0;

            $key = ['Idempotency-Key' => 'build-house-1'];
            $first = $this->api($http, 'POST', '/actions/build', $token, ['building' => 'house', 'count' => 1], $key);
            $again = $this->api($http, 'POST', '/actions/build', $token, ['building' => 'house', 'count' => 1], $key);
            $this->assertSame([200, 200], [$first['status'], $again['status']]);
            $this->assertSame($first['json'], $again['json'], 'the first answer, sent again');
            $this->assertSame(['', 'true'], [$first['headers']['idempotent-replayed'] ?? '', $again['headers']['idempotent-replayed'] ?? '']);
            $this->assertSame($before + 1, $this->api($http, 'GET', '/me', $token)['json']['empire']['buildings']['house'] ?? null,
                'built once');
            $other = $this->api($http, 'POST', '/actions/train', $token, ['unit' => 'soldier', 'count' => 1], $key);
            $this->assertSame([422, 'key_reused'], [$other['status'], $other['json']['error'] ?? null]);
            $bad = $this->api($http, 'POST', '/actions/build', $token, ['building' => 'house', 'count' => 1],
                ['Idempotency-Key' => 'no spaces allowed']);
            $this->assertSame([422, 'bad_param'], [$bad['status'], $bad['json']['error'] ?? null]);
        } finally {
            $http->stop();
        }
    }

    public function testTheJsonApi(): void
    {
        $http = $this->server();
        try {
            $this->adminSignIn($http);
            $dash = $http->request('GET', '/admin');
            if (preg_match('#/admin/rounds/(\d+)/end#', $dash['body']) !== 1) {
                $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Summer Round', 'days' => '14']);
            }
            $index = $this->api($http, 'GET', '', '');
            $this->assertSame([200, 'v1'], [$index['status'], $index['json']['api'] ?? null]);
            $this->assertSame(401, $this->api($http, 'GET', '/me', '')['status']);
            $this->assertSame(401, $this->api($http, 'GET', '/me', 'rf_' . str_repeat('a', 40))['status']);

            // A player makes a token on their account page; it is shown once.
            $this->submit($http, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $page = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'my bot']);
            $this->assertContains('Copy it now', $page['body']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $page['body'], $m));
            $token = $m[0];
            $this->assertNotContains($token, $http->request('GET', '/account/tokens')['body'], 'shown only once');

            $me = $this->api($http, 'GET', '/me', $token);
            $this->assertSame([200, 'ann', true], [$me['status'], $me['json']['player']['username'] ?? null,
                array_key_exists('empire', $me['json']) && $me['json']['empire'] === null]);
            $this->assertSame('8', $me['headers']['x-ratelimit-limit'] ?? '');

            // Actions: found an empire, build, and a refusal.
            $found = $this->api($http, 'POST', '/actions/found', $token, ['name' => 'Annwood', 'choices' => ['race' => 'human']]);
            $this->assertSame(200, $found['status']);
            $built = $this->api($http, 'POST', '/actions/build', $token, ['building' => 'house', 'count' => 1]);
            $this->assertSame([200, $found['json']['empire_id']], [$built['status'], $built['json']['empire_id'] ?? null]);
            $refused = $this->api($http, 'POST', '/actions/build', $token, ['building' => 'moat', 'count' => 1]);
            $this->assertSame([422, 'unknown'], [$refused['status'], $refused['json']['error'] ?? null]);
            $bad = $this->api($http, 'POST', '/actions/build', $token, ['building' => 'house']);
            $this->assertSame(['bad_param', 'The count parameter is missing or has the wrong type.'],
                [$bad['json']['error'] ?? null, $bad['json']['message'] ?? null]);
            $this->assertSame(422, $this->api($http, 'POST', '/actions/nope', $token, [])['status']);

            $me = $this->api($http, 'GET', '/me', $token);
            $this->assertSame(['Annwood', 1], [$me['json']['empire']['name'] ?? null, $me['json']['empire']['buildings']['house'] ?? null]);
            $house = $me['json']['afford']['buildings']['house'] ?? [];
            $this->assertTrue(isset($house['each'], $house['max'], $house['short']) && is_array($me['json']['modifiers']['totals'] ?? null),
                'what the empire can afford and its bonuses in force');
            $listed = $this->api($http, 'GET', '/actions', $token)['json']['actions'] ?? [];
            foreach (['found', 'build', 'attack', 'market_buy', 'offer_deal', 'send_message'] as $action) {
                $this->assertTrue(array_key_exists($action, $listed), "$action is listed");
            }
            $this->assertSame(['building', 'count'], $listed['build'] ?? null);

            // The rate limit: 8 calls a minute per token (some calls above may share this minute).
            $status = 200;
            for ($i = 0; $i < 10 && $status !== 429; $i++) {
                $r = $this->api($http, 'GET', '/round', $token);
                $status = $r['status'];
            }
            $this->assertSame(429, $status);
            $this->assertTrue((int)($r['headers']['retry-after'] ?? 0) > 0);
        } finally {
            $http->stop();
        }
    }
    public function testModules(): void
    {
        $http = $this->server();
        try {
            $this->adminSignIn($http);
            $page = $http->request('GET', '/admin/modules');
            $this->assertContains('War chronicle', $page['body']);
            $this->assertNotContains('tested version', $page['body'], 'the engine keeps no list of tested modules');
            $this->assertContains('module API 2; this engine offers up to 2', $page['body'], 'chronicle is on API 2 since its banner');
            $this->assertContains('<table class="modules-table">', $page['body'], 'the modules are one table (#179)');
            $this->assertContains('1 more is in the modules folder, not installed.', $page['body']);
            $this->assertContains('/admin/modules/chronicle/install', $page['body']);
            foreach (['?sort=status&dir=desc', '?sort=installed&dir=asc', '?sort=nonsense&dir=sideways', '?sort[]=x&dir[]=y', '?show=all', '?show[]=all'] as $query) {
                $this->assertSame(200, $http->request('GET', "/admin/modules$query")['status'], "sorting by $query is never an error");
            }
            $this->assertContains('aria-sort="descending"', $http->request('GET', '/admin/modules?sort=status&dir=desc')['body']);
            $this->assertSame(404, $http->request('GET', '/m/chronicle')['status'], 'not there before it is installed');

            $page = $this->submit($http, '/admin/modules', '/admin/modules/chronicle/install', []);
            $this->assertContains('Installed chronicle 1.3.1. Switch it on when you are ready.', $page['body']);
            $this->assertSame(404, $http->request('GET', '/m/chronicle')['status'], 'installed, but off');
            $page = $this->submit($http, '/admin/modules', '/admin/modules/chronicle/enable', []);
            $this->assertContains('chronicle is on.', $page['body']);
            $this->assertContains('href="/m/chronicle">War chronicle</a>', $page['body'], 'its menu link');

            // Its settings: a bad value saves nothing; a good one renames the page.
            $form = HttpServer::csrf($http->request('GET', '/admin/modules/chronicle')['body']);
            $bad = $http->request('POST', '/admin/modules/chronicle', ['csrf_token' => $form, 'title' => 'Wars', 'shown' => '1', 'in_menu' => '1']);
            $this->assertSame(422, $bad['status']);
            $this->assertContains('must be a whole number from 5 to 200', $bad['body']);
            $page = $this->submit($http, '/admin/modules/chronicle', '/admin/modules/chronicle', ['title' => 'Wars', 'shown' => '10', 'in_menu' => '1']);
            $this->assertContains('Saved chronicle&#039;s settings.', $page['body']);
            $chronicle = $http->request('GET', '/m/chronicle');
            $this->assertSame(200, $chronicle['status']);
            $this->assertContains('<h1>Wars</h1>', $chronicle['body']);

            // Its banner: shown on the page above the heading with a versioned address, served with the image headers.
            $this->assertSame(1, preg_match('#<img class="img-banner" src="(/module/assets/chronicle/banner\.webp\?v=[0-9a-f]{12})" '
                . 'width="2172" height="434" alt="War chronicle" loading="lazy">\s*<h1>Wars</h1>#', $chronicle['body'], $banner),
                'the page shows its banner before the heading');
            $image = $http->request('GET', $banner[1]);
            $this->assertSame(200, $image['status']);
            $this->assertSame('image/webp', $image['headers']['content-type'] ?? '');
            $this->assertSame('public, max-age=31536000, immutable', $image['headers']['cache-control'] ?? '');
            $this->assertSame('nosniff', $image['headers']['x-content-type-options'] ?? '');
            $this->assertNotContains('<img', str_replace(\RealmForge\Core\Images::engineLogo(), '', $http->request('GET', '/admin/modules')['body']), 'admin pages show no pictures');

            // A player's preference for it.
            $this->submit($http, '/signup', '/signup', ['username' => 'mia', 'email' => 'mia@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $page = $this->submit($http, '/account/preferences', '/account/preferences/chronicle', ['mine_only' => '1']);
            $this->assertContains('Saved your preferences.', $page['body']);
            $this->assertContains('checked', $page['body']);
            $dash = $http->request('GET', '/admin');
            if (preg_match('#/admin/rounds/(\d+)/end#', $dash['body']) !== 1) {
                $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Autumn Round', 'days' => '14']);
            }
            $this->assertContains('Your empire has fought no battles this round.', $http->request('GET', '/m/chronicle')['body']);

            // Switched off, its page and link go; removed with its tables, it can be installed afresh.
            $page = $this->submit($http, '/admin/modules', '/admin/modules/chronicle/disable', []);
            $this->assertNotContains('href="/m/chronicle"', $page['body']);
            $this->assertSame(404, $http->request('GET', '/m/chronicle')['status']);
            $this->assertSame(404, $http->request('GET', $banner[1])['status'], 'a module that is off serves no pictures');
            $page = $this->submit($http, '/admin/modules', '/admin/modules/chronicle/uninstall', ['data' => 'drop']);
            $this->assertContains('Tick the box to confirm that chronicle&#039;s tables should be dropped.', $page['body']);
            $page = $this->submit($http, '/admin/modules', '/admin/modules/chronicle/uninstall', ['data' => 'drop', 'confirm' => '1']);
            $this->assertContains('Removed chronicle and dropped its tables.', $page['body']);
            $this->assertContains('Not installed.', $page['body']);
        } finally {
            $http->stop();
        }
    }
}
