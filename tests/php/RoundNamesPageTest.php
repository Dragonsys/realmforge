<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * Round names through the admin panel and the pages, over HTTP on a server running the `test` ruleset (issue #230): the
 * admin renames the running round and a past one (and it is logged), names the next round, keeps a list of names in the
 * settings, and the Round page, the Hall of Fame, the admin dashboard and the API show the names, with the number where
 * it helps. Needs the test database server (see DbTestCase).
 */
final class RoundNamesPageTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';
    private static ?Database $db = null;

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
        $result = (new Migrator(self::$db, 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_names_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->disconnect();
        self::$db = null;
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** @return array{status:int, json:mixed} */
    private function api(HttpServer $http, string $path, string $token): array
    {
        $r = $http->request('GET', '/api/v1' . $path, [], ['Authorization' => "Bearer $token"]);
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true)];
    }

    /** @return array<string,string> every field of the settings form, with $rounds laid over the defaults */
    private function settingsFields(HttpServer $http, array $rounds): array
    {
        return ['csrf_token' => HttpServer::csrf($http->request('GET', '/admin/settings')['body']), 'messages__per_hour' => '20',
            'scheduler__run_on_page_load' => '', 'backups__enabled' => '1', 'backups__interval_hours' => '24', 'backups__keep' => '3',
            'api__enabled' => '1', 'api__per_minute' => '600', 'turns__warn_percent' => '90', 'reports__stale_minutes' => '360',
            'targets__idle_hours' => '72', 'rounds__hall_of_fame' => '10', 'rounds__name' => 'Round {n}', 'rounds__pause_hours' => '24',
            'rounds__days' => '42'] + $rounds;
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** The value of the dashboard's input with this id, or null when there is none. */
    private function inputValue(string $page, string $id): ?string
    {
        return preg_match('/<input id="' . preg_quote($id, '/') . '"[^>]*value="([^"]*)"/', $page, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : null;
    }

    public function testTheAdminNamesRoundsAndThePagesShowTheNames(): void
    {
        $http = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $http->start();
        $admin = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $admin->start();
        $visitor = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $visitor->start();
        try {
            $this->submit($http, '/signup', '/signup', ['username' => 'rita', 'email' => 'rita@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $made = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'reader']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $m));
            $token = $m[0];

            $this->adminSignIn($admin);
            // before any round: the start form offers the pattern's first name, and there is a field for the next round's name
            $page = $admin->request('GET', '/admin')['body'];
            $this->assertSame('Round 1', $this->inputValue($page, 'round-name'));
            $this->assertContains('id="round-next-name"', $page);

            // the settings hold a list and an order; a bad line or order is refused with nothing saved
            $settings = $admin->request('GET', '/admin/settings')['body'];
            $this->assertContains('<textarea id="set-rounds-names" name="rounds__names"', $settings);
            $this->assertContains('<select id="set-rounds-name-order" name="rounds__name_order">', $settings);
            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, ['rounds__names' => "Fine\n" . str_repeat('x', 65)]));
            $this->assertSame(422, $bad['status']);
            $this->assertContains('Nothing was saved', $bad['body']);
            $this->assertContains('a round name is 1 to 64 characters', $bad['body']);
            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, ['rounds__name_order' => 'sideways']));
            $this->assertSame(422, $bad['status']);
            $this->assertContains('must be in_order or random', $bad['body']);
            $saved = $this->submit($admin, '/admin/settings', '/admin/settings',
                $this->settingsFields($admin, ['rounds__names' => "The Long Winter\nThe Barley Moon <b>", 'rounds__name_order' => 'in_order']));
            $this->assertContains('Settings saved.', $saved['body']);
            $this->assertContains('The Barley Moon &lt;b&gt;</textarea>', $saved['body'], 'the list is escaped in its box');

            // the start form now offers the first name of the list; starting with it names the round
            $page = $admin->request('GET', '/admin')['body'];
            $this->assertSame('The Long Winter', $this->inputValue($page, 'round-name'));
            $started = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'The Long Winter', 'days' => '14']);
            $this->assertContains('<strong>The Long Winter</strong> started', $started['body']);
            $this->assertSame(1, preg_match('#/admin/rounds/(\d+)/end#', $started['body'], $m));
            $first = (int)$m[1];

            // the Round page and the API: the name, with the number where it helps
            $this->assertContains('<dt>Name</dt><dd>The Long Winter</dd>', $http->request('GET', '/round')['body']);
            $round = $this->api($http, '/round', $token)['json']['round'];
            $this->assertSame(['The Long Winter', 1, $first], [$round['name'], $round['number'], $round['round_id']]);
            $this->assertContains('The Long Winter', $http->request('GET', '/')['body']);
            $this->assertContains('The Long Winter', $http->request('GET', '/rankings')['body']);

            // renaming the running round
            $page = $this->submit($admin, '/admin', "/admin/rounds/$first/rename", ['name' => '  The   Hollow  Frost ']);
            $this->assertContains('The round is now called The Hollow Frost.', $page['body']);
            $this->assertContains('<strong>The Hollow Frost</strong> started', $page['body']);
            $this->assertContains('The Hollow Frost', $http->request('GET', '/')['body']);
            $this->assertSame('The Hollow Frost', $this->api($http, '/round', $token)['json']['round']['name']);
            $logged = self::$db->fetchOne("SELECT changes, user_id FROM admin_log WHERE action = 'round.rename'");
            $this->assertTrue($logged !== null, 'the rename is in the admin log');
            $this->assertSame(['round_id' => $first, 'name' => ['from' => 'The Long Winter', 'to' => 'The Hollow Frost']],
                json_decode((string)$logged['changes'], true));
            // a name that is no good is refused and the round keeps its name
            $page = $this->submit($admin, '/admin', "/admin/rounds/$first/rename", ['name' => str_repeat('x', 65)]);
            $this->assertContains('A round name is 1 to 64 characters.', $page['body']);
            $this->assertSame('The Hollow Frost', $this->api($http, '/round', $token)['json']['round']['name']);
            $this->assertSame(1, (int)self::$db->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'round.rename'"));
            // markup in a name is escaped everywhere
            $this->submit($admin, '/admin', "/admin/rounds/$first/rename", ['name' => '<i>Frost</i> & "Fire"']);
            foreach (['/', '/round', '/rankings', '/admin'] as $path) {
                $body = ($path === '/admin' ? $admin : $http)->request('GET', $path)['body'];
                $this->assertNotContains('<i>Frost</i>', $body, "$path escapes the name");
            }
            $this->assertContains('&lt;i&gt;Frost&lt;/i&gt; &amp; &quot;Fire&quot;', $http->request('GET', '/')['body']);
            $this->submit($admin, '/admin', "/admin/rounds/$first/rename", ['name' => 'The Hollow Frost']);

            // nobody who is not the admin can rename
            $nope = $visitor->request('POST', "/admin/rounds/$first/rename", ['csrf_token' => 'x', 'name' => 'Stolen']);
            $this->assertSame(303, $nope['status']);
            $this->assertContains('/admin/login', $nope['headers']['location'] ?? '');
            $this->assertSame('The Hollow Frost', $this->api($http, '/round', $token)['json']['round']['name']);

            // the round ends: the Hall of Fame lists it by name and number
            $this->submit($admin, '/admin', "/admin/rounds/$first/end", ['confirm' => '1']);
            $hall = $http->request('GET', '/hall-of-fame')['body'];
            $this->assertContains('The Hollow Frost', $hall);
            $past = $http->request('GET', "/hall-of-fame/$first")['body'];
            $this->assertContains('<h1>The Hollow Frost</h1>', $past);
            $this->assertContains('<title>The Hollow Frost', $past);
            $listed = $this->api($http, '/rounds', $token)['json']['rounds'];
            $this->assertSame([['The Hollow Frost', 1]], array_map(static fn(array $r): array => [$r['name'], $r['number']], $listed));
            $results = $this->api($http, "/rounds/$first/results", $token)['json'];
            $this->assertSame(['round_id' => $first, 'name' => 'The Hollow Frost', 'number' => 1], $results['round']);
            $fame = $this->api($http, "/rounds/$first/hall-of-fame", $token)['json'];
            $this->assertSame('The Hollow Frost', $fame['round']['name']);
            $none = $this->api($http, '/rounds/999999/results', $token)['json'];
            $this->assertSame(null, $none['round'], 'no such round');

            // renaming a past round
            $page = $this->submit($admin, '/admin', "/admin/rounds/$first/rename", ['name' => 'The Frost of Old']);
            $this->assertContains('The round is now called The Frost of Old.', $page['body']);
            $this->assertContains('The Frost of Old', $http->request('GET', '/hall-of-fame')['body']);
            $this->assertContains('<h1>The Frost of Old</h1>', $http->request('GET', "/hall-of-fame/$first")['body']);
            $this->assertSame('The Frost of Old', $this->api($http, '/rounds', $token)['json']['rounds'][0]['name']);
            $this->assertContains('The Frost of Old', $admin->request('GET', '/admin')['body'], 'the dashboard lists it');
            $this->assertSame(4, (int)self::$db->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'round.rename'"));
            // the news the end posted keeps the name it had then (docs/CORE_SPEC.md#round-names)
            $this->assertSame('The Hollow Frost', json_decode((string)self::$db->fetchValue(
                "SELECT params FROM news WHERE event = 'round_ended' AND round_id = $first"), true)['round']);

            // the next round: its name set ahead is offered, used and cleared; the list goes on after it
            $page = $this->submit($admin, '/admin', '/admin/rounds/next-name', ['name' => 'Set Ahead']);
            $this->assertContains('The next round will be called Set Ahead.', $page['body']);
            $this->assertSame('Set Ahead', $this->inputValue($page['body'], 'round-name'));
            $this->assertSame('Set Ahead', $this->inputValue($page['body'], 'round-next-name'));
            $this->assertSame(1, (int)self::$db->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'round.next_name'"));
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Set Ahead', 'days' => '14']);
            $this->assertContains('<strong>Set Ahead</strong> started', $page['body']);
            $this->assertSame('', $this->inputValue($page['body'], 'round-next-name') ?? '', 'the name is used up');
            $this->assertContains('Set Ahead', $http->request('GET', '/news')['body']);
            $this->assertContains('Set Ahead', $this->api($http, '/round', $token)['json']['sections'][0]['rows'][0]['value'] ?? '');

            // clearing the name set ahead
            $this->submit($admin, '/admin', '/admin/rounds/next-name', ['name' => 'Again']);
            $page = $this->submit($admin, '/admin', '/admin/rounds/next-name', ['name' => '']);
            $this->assertContains('The next round will be named from the lists', $page['body']);
            $this->assertSame(null, self::$db->fetchValue("SELECT value FROM settings WHERE name = 'rounds.next_name'") ?: null);
        } finally {
            $http->stop();
            $admin->stop();
            $visitor->stop();
        }
    }
}
