<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * Round modifiers through the admin panel and the pages (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 3), over HTTP on a server
 * running the `test` ruleset, which gets the engine's built-ins: the start form lists them, a broken choice is refused
 * before a round begins, the dashboard, the Round page and GET /api/v1/round show the choice and the numbers it changes,
 * and the settings page checks and stores the choice for rounds that start on their own. Needs the test database server.
 */
final class RoundModifiersPageTest extends TestCase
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
        $result = (new Migrator(new Database($config), 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_modpage_' . bin2hex(random_bytes(4)) . '.php';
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
        $r = $http->request('GET', '/api/v1' . $path, [], $token === '' ? [] : ['Authorization' => "Bearer $token"]);
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true)];
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** @return array<string,string> every field of the settings form, with the round settings given */
    private function settingsFields(HttpServer $http, array $rounds): array
    {
        return ['csrf_token' => HttpServer::csrf($http->request('GET', '/admin/settings')['body']), 'messages__per_hour' => '20',
            'scheduler__run_on_page_load' => '', 'backups__enabled' => '1', 'backups__interval_hours' => '24', 'backups__keep' => '3',
            'api__enabled' => '1', 'api__per_minute' => '60', 'turns__warn_percent' => '90', 'reports__stale_minutes' => '360',
            'targets__idle_hours' => '72', 'rounds__hall_of_fame' => '10', 'rounds__name' => 'Auto {n}'] + $rounds;
    }

    /** The settings form's input for rounds.modifiers, as one line. */
    private function modifiersInput(string $page): string
    {
        $this->assertSame(1, preg_match('/<input [^>]*name="rounds__modifiers"[^>]*>/', $page, $m));
        return preg_replace('/\s+/', ' ', $m[0]);
    }

    public function testTheAdminStartsARoundWithModifiers(): void
    {
        $http = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $http->start();
        $admin = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $admin->start();
        try {
            $this->adminSignIn($admin);
            // the start form lists what the ruleset and the engine offer, each with its words
            $form = $admin->request('GET', '/admin')['body'];
            $this->assertContains('Round modifiers (optional, fixed until the round ends)', $form);
            foreach (['fast' => 'Fast round', 'slow' => 'Slow round', 'peaceful' => 'Peaceful round', 'no_trade' => 'No trade'] as $key => $name) {
                $this->assertContains('<input id="round-mod-' . $key . '" type="checkbox" name="modifiers[]" value="' . $key . '">', $form);
                $this->assertContains($name, $form);
            }
            $this->assertContains('Turns come twice as often, and twice as many can be kept.', $form);
            $this->assertNotContains('style=', $form);

            // fast and slow together are refused, and no round begins
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Both', 'days' => '14', 'modifiers' => ['fast', 'slow']]);
            $this->assertContains('The round was not started: those round modifiers do not work here', $page['body']);
            $this->assertContains('fast and slow cancel each other out', $page['body']);
            $this->assertContains('<button type="submit">Start the round now</button>', $page['body'], 'still no round');
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Odd', 'days' => '14', 'modifiers' => ['bogus']]);
            $this->assertContains('is not a round modifier of this ruleset', $page['body']);

            // fast and peaceful
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Quiet Round', 'days' => '14', 'modifiers' => ['peaceful', 'fast']]);
            $this->assertContains('The round has started', $page['body']);
            $this->assertContains('Round modifiers, fixed until it ends:', $page['body']);
            $this->assertContains('<li><strong>Fast round</strong>: Turns come twice as often', $page['body']);
            $this->assertContains('<li><strong>Peaceful round</strong>: There are no attacks, ops or spells, and no raiders.</li>', $page['body']);
            $this->assertNotContains('type="checkbox" name="modifiers[]"', $page['body'], 'no choice while a round runs');

            $round = $http->request('GET', '/round')['body'];
            $this->assertContains('<h2>Round modifiers</h2>', $round);
            $this->assertTrue(strpos($round, '<h2>Pace</h2>') < strpos($round, '<h2>Round modifiers</h2>')
                && strpos($round, '<h2>Round modifiers</h2>') < strpos($round, '<h2>Limits</h2>'), 'after the pace, before the limits');
            $this->assertContains('<dt>Fast round</dt><dd>Turns come twice as often, and twice as many can be kept.</dd>', $round);
            $this->assertContains('<dt>Turns a day</dt><dd>48 a day</dd>', $round);
            $this->assertContains('<dt>Most turns stored</dt><dd>200</dd>', $round);
            $this->assertContains('<dt>Attacks</dt><dd>Off</dd>', $round);
            $this->assertContains('<dt>Ops and spells</dt><dd>Off</dd>', $round);
            $this->assertContains('<dt>Trade between players</dt><dd>On</dd>', $round);
            $this->assertNotContains('<dt>Attack types</dt>', $round);
            $this->assertNotContains('style=', $round);

            // the API follows
            $this->submit($http, '/signup', '/signup', ['username' => 'rita', 'email' => 'rita@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $made = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'reader']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $m));
            $api = $this->api($http, '/round', $m[0]);
            $this->assertSame(200, $api['status']);
            $sections = array_column($api['json']['sections'], null, 'key');
            $this->assertSame(['round', 'pace', 'modifiers', 'limits', 'features'], array_keys($sections));
            $this->assertSame(['fast', 'peaceful'], array_column($sections['modifiers']['rows'], 'key'));
            $this->assertSame(['Fast round', 'Peaceful round'], array_column($sections['modifiers']['rows'], 'label'));
            $this->assertSame('Round modifiers', $sections['modifiers']['title']);

        } finally {
            $http->stop();
            $admin->stop();
        }
    }

    public function testTheSettingsCheckTheChoiceForRoundsThatStartOnTheirOwn(): void
    {
        $admin = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $admin->start();
        try {
            $this->adminSignIn($admin);
            $page = $admin->request('GET', '/admin/settings')['body'];
            $this->assertContains('Round modifiers of rounds started on their own (keys split by commas; empty for none)', $page);
            $this->assertContains('value=""', $this->modifiersInput($page), 'empty to start with');
            $this->assertNotContains('required', $this->modifiersInput($page), 'optional: empty is none');

            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, ['rounds__auto_start' => '1',
                'rounds__pause_hours' => '0', 'rounds__days' => '10', 'rounds__modifiers' => 'fast, slow']));
            $this->assertSame(422, $bad['status']);
            $this->assertContains('Nothing was saved', $bad['body']);
            $this->assertContains('cannot be used here', $bad['body']);
            $this->assertContains('fast and slow cancel each other out', $bad['body']);
            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, ['rounds__auto_start' => '1',
                'rounds__pause_hours' => '0', 'rounds__days' => '10', 'rounds__modifiers' => 'bogus']));
            $this->assertSame(422, $bad['status']);

            $try = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, ['rounds__auto_start' => '1',
                'rounds__pause_hours' => '0', 'rounds__days' => '10', 'rounds__modifiers' => 'slow, no_trade']));
            if ($try['status'] !== 303) { preg_match_all('/class="notice error"[^>]*>([^<]*)/', $try['body'], $mm); fwrite(STDERR, json_encode($mm[1]) . "\n"); }
            $saved = $this->submit($admin, '/admin/settings', '/admin/settings', $this->settingsFields($admin, ['rounds__auto_start' => '1',
                'rounds__pause_hours' => '0', 'rounds__days' => '10', 'rounds__modifiers' => 'slow, no_trade']));
            $this->assertContains('Settings saved', $saved['body']);
            $this->assertContains('value="slow, no_trade"', $this->modifiersInput($saved['body']));

            // a round by hand, ended at once, and the next starts on its own with the saved choice
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'First', 'days' => '14']);
            $dash = $admin->request('GET', '/admin');
            $this->assertSame(1, preg_match('#/admin/rounds/(\d+)/end#', $dash['body'], $id));
            $this->submit($admin, '/admin', "/admin/rounds/{$id[1]}/end", ['confirm' => '1']);
            $ran = $this->submit($admin, '/admin', '/admin/tasks/rounds/run', []);
            $this->assertContains('started round', $ran['body']);
            $this->assertContains('<li><strong>Slow round</strong>: Turns come half as often, and half as many can be kept.</li>', $ran['body']);
            $this->assertContains('<li><strong>No trade</strong>: There is no trade between players, and no market.</li>', $ran['body']);
            $this->assertNotContains('<li><strong>Fast round</strong>', $ran['body']);
            $round = $admin->request('GET', '/round')['body'];
            $this->assertContains('<dt>Turns a day</dt><dd>12 a day</dd>', $round);
            $this->assertContains('<dt>Trade between players</dt><dd>Off</dd>', $round);
            $this->assertContains('<dt>World market</dt><dd>Off</dd>', $round);

            // an empty choice clears it
            $this->submit($admin, '/admin/settings', '/admin/settings', $this->settingsFields($admin, ['rounds__auto_start' => '1',
                'rounds__pause_hours' => '0', 'rounds__days' => '10', 'rounds__modifiers' => '']));
            $this->assertContains('value=""', $this->modifiersInput($admin->request('GET', '/admin/settings')['body']));
        } finally {
            $admin->stop();
        }
    }
}