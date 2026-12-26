<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * Round goals, seasons and tournaments through the admin panel and the pages (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 4), over HTTP
 * on a server running the `hearthvale` ruleset (its goal `hoard`, its season `skirmish`, a one-hour tournament on a fast round) and the
 * engine's built-in goals: the start form, the dashboard, sign-up and the pages around it, the Round page and the API, and the
 * settings page for rounds that start on their own. Needs the test database server.
 */
final class RoundSeasonsPageTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_seasonpage_' . bin2hex(random_bytes(4)) . '.php';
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

    /** The settings form's input named $name, as one line. */
    private function input(string $page, string $name): string
    {
        $this->assertSame(1, preg_match('/<input [^>]*name="' . preg_quote($name, '/') . '"[^>]*>/', $page, $m), "input $name");
        return preg_replace('/\s+/', ' ', $m[0]);
    }

    public function testTheAdminStartsATournamentFromASeason(): void
    {
        $http = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $http->start();
        $admin = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $admin->start();
        try {
            $this->adminSignIn($admin);
            // the start form lists the seasons and the goals, with their words and no inline styles
            $form = $admin->request('GET', '/admin')['body'];
            $this->assertContains('<select id="round-season" name="season">', $form);
            $this->assertContains('The Hearthvale skirmish, 3 days, tournament (sign-up 1 h)', $form);
            $this->assertContains('<select id="round-goal" name="goal">', $form);
            $this->assertContains('<option value="hoard">The silver hoard', $form);
            $this->assertContains('<option value="first_land">First to the land', $form);
            $this->assertContains('name="goal_target"', $form);
            $this->assertNotContains('style=', $form);

            // a goal or a season the ruleset does not have is refused, and no round begins
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Odd', 'days' => '14', 'season' => 'nope']);
            $this->assertContains('The round was not started', $page['body']);
            $this->assertContains('<button type="submit">Start the round now</button>', $page['body'], 'still no round');
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Odd', 'days' => '14', 'goal' => 'first_land']);
            $this->assertContains('The round was not started', $page['body'], 'a first-to goal needs its target');
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Odd', 'days' => '14', 'goal' => 'nope', 'goal_target' => '5']);
            $this->assertContains('The round was not started', $page['body']);

            // the tournament
            $page = $this->submit($admin, '/admin', '/admin/rounds', ['name' => '', 'days' => '40', 'season' => 'skirmish']);
            $this->assertContains('is open for sign-up and starts', $page['body']);
            $this->assertContains('The Hearthvale skirmish', $page['body']);
            $this->assertContains('The silver hoard', $page['body'], 'the goal the season chose');
            $this->assertNotContains('name="season"', $page['body'], 'no choice while a round runs');
            $this->assertNotContains('style=', $page['body']);

            // the home page and the Round page say when it starts
            $home = $http->request('GET', '/')['body'];
            $this->assertContains('opens for sign-up now and starts', $home);
            $round = $http->request('GET', '/round')['body'];
            $this->assertContains('<h2>Season</h2>', $round);
            $this->assertTrue(strpos($round, '<h2>Season</h2>') < strpos($round, '<h2>Pace</h2>') || strpos($round, '<h2>Pace</h2>') === false, 'the season section is first');
            $this->assertContains('<dt>Season</dt><dd>The Hearthvale skirmish: ', $round);
            $this->assertContains('<dt>Tournament</dt><dd>Nobody joins after the start', $round);
            $this->assertContains('<dt>Sign-up</dt><dd>Open until', $round);
            $this->assertContains('<h2>How it ends</h2>', $round);
            $this->assertContains('<dt>Goal</dt><dd>The silver hoard: ', $round);
            $this->assertContains('reaches 5,000 ', $round);
            $this->assertNotContains('style=', $round);

            // the API follows
            $this->submit($http, '/signup', '/signup', ['username' => 'rita', 'email' => 'rita@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $made = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'reader']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $m));
            $api = $this->api($http, '/round', $m[0]);
            $this->assertSame(200, $api['status']);
            $sections = array_column($api['json']['sections'], null, 'key');
            $this->assertSame('season', array_key_first($sections), 'the season section comes first');
            $this->assertSame(['season', 'signup', 'tournament'], array_slice(array_column($sections['season']['rows'], 'key'), 0, 3));
            $this->assertTrue(isset($sections['end']), 'the end section');
            $this->assertTrue(in_array('goal', array_column($sections['end']['rows'], 'key'), true), 'the goal row');

            // sign-up: a player founds an empire in the window and sees the wait
            $new = $http->request('GET', '/empire')['body'];
            $this->assertContains('is a tournament and starts', $new);
            $found = $this->submit($http, '/empire', '/empire/new', ['name' => 'Ritaland', 'race' => 'human']);
            $this->assertContains('Ritaland', $found['body']);
            $this->assertContains('Until then nothing runs', $found['body']);
            $this->assertNotContains('style=', $found['body']);
            // the empire is in the rankings, and the dashboard counts it
            $this->assertContains('Ritaland', $http->request('GET', '/rankings')['body']);
        } finally {
            $http->stop();
            $admin->stop();
        }
    }

    public function testTheSettingsCheckASeasonAndAGoalForRoundsThatStartOnTheirOwn(): void
    {
        $admin = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $admin->start();
        try {
            $this->adminSignIn($admin);
            $page = $admin->request('GET', '/admin/settings')['body'];
            $this->assertContains('rounds__season', $page);
            $this->assertContains('rounds__goal', $page);
            $this->assertContains('value=""', $this->input($page, 'rounds__season'), 'empty to start with');
            $this->assertNotContains('required', $this->input($page, 'rounds__season'));

            $base = ['rounds__auto_start' => '1', 'rounds__pause_hours' => '0', 'rounds__days' => '10'];
            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, $base + ['rounds__season' => 'nope']));
            $this->assertSame(422, $bad['status']);
            $this->assertContains('Nothing was saved', $bad['body']);
            $this->assertContains('cannot be used here', $bad['body']);
            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, $base + ['rounds__goal' => 'nope']));
            $this->assertSame(422, $bad['status']);
            $bad = $admin->request('POST', '/admin/settings', $this->settingsFields($admin, $base + ['rounds__goal' => 'first_land']));
            $this->assertSame(422, $bad['status'], 'a first-to goal needs a target, here as first_land:150');

            $saved = $this->submit($admin, '/admin/settings', '/admin/settings', $this->settingsFields($admin, $base + ['rounds__goal' => 'first_land:150']));
            $this->assertContains('Settings saved', $saved['body']);
            $this->assertContains('value="first_land:150"', $this->input($saved['body'], 'rounds__goal'));

            // a round by hand, ended at once; the next starts on its own with the saved goal
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'First', 'days' => '14']);
            $dash = $admin->request('GET', '/admin');
            $this->assertSame(1, preg_match('#/admin/rounds/(\d+)/end#', $dash['body'], $id));
            $this->submit($admin, '/admin', "/admin/rounds/{$id[1]}/end", ['confirm' => '1']);
            $ran = $this->submit($admin, '/admin', '/admin/tasks/rounds/run', []);
            $this->assertContains('started round', $ran['body']);
            $round = $admin->request('GET', '/round')['body'];
            $this->assertContains('<dt>Goal</dt><dd>First to the land: ', $round);
            $this->assertContains('150', $round);

            // a season in the settings replaces the goal and the length
            $this->submit($admin, '/admin', '/admin/rounds/' . $this->roundId($admin) . '/end', ['confirm' => '1']);
            $this->submit($admin, '/admin/settings', '/admin/settings', $this->settingsFields($admin, $base + ['rounds__season' => 'skirmish', 'rounds__goal' => '']));
            $ran = $this->submit($admin, '/admin', '/admin/tasks/rounds/run', []);
            $this->assertContains('started round', $ran['body']);
            $this->assertContains('<dt>Season</dt><dd>The Hearthvale skirmish: ', $admin->request('GET', '/round')['body']);

            // empty choices clear them
            $this->submit($admin, '/admin/settings', '/admin/settings', $this->settingsFields($admin, $base + ['rounds__season' => '', 'rounds__goal' => '']));
            $page = $admin->request('GET', '/admin/settings')['body'];
            $this->assertContains('value=""', $this->input($page, 'rounds__season'));
            $this->assertContains('value=""', $this->input($page, 'rounds__goal'));
        } finally {
            $admin->stop();
        }
    }

    private function roundId(HttpServer $admin): int
    {
        $this->assertSame(1, preg_match('#/admin/rounds/(\d+)/end#', $admin->request('GET', '/admin')['body'], $id));
        return (int)$id[1];
    }
}
