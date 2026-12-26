<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * The language-model part of the admin's Computer players page over HTTP (#73, batch 2), on a server running the `hearthvale` ruleset: the
 * key that is written once and never shown, the settings and their checks, the per-player switch, the log view, Wake now queuing a
 * player for the worker, and what a gamemaster may not do. Needs the test database server.
 */
final class ComputerLlmPageTest extends TestCase
{
    private const KEY = 'sk-test-0123456789wxyz';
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
        self::$localConfig = sys_get_temp_dir() . '/rf_llmpage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'hearthvale'],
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

    private function db(): Database
    {
        return self::$db ?? throw new \LogicException('No test database');
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. @param array<string,string> $fields */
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

    /** @param array<string,string> $over @return array<string,string> */
    private static function form(array $over = []): array
    {
        return array_replace(['enabled' => '1', 'base_url' => 'https://llm.example.test/api/v1', 'model' => 'provider/model-name', 'chat' => '1',
            'steps' => '8', 'wake_cost' => '0.25', 'player_day' => '1', 'global_day' => '10', 'price_in' => '3', 'price_out' => '15'], $over);
    }

    public function testTheKeyIsWrittenOnceAndNeverShownAgain(): void
    {
        $admin = $this->server();
        $this->adminSignIn($admin);
        $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Key Round', 'days' => '14']);
        $page = $admin->request('GET', '/admin/computer-players')['body'];
        $this->assertContains('Language model (optional)', $page);
        $this->assertContains('<strong>not set</strong>', $page);
        $this->assertContains('never seen', $page, 'no worker has run');
        $this->assertContains('not encrypted', $page, 'the page says how the key is kept');
        $this->assertContains('included in database backups', $page);
        $this->assertContains('spending limit', $page);
        $this->assertContains('type="password"', $page);
        $this->assertContains('<code>php bin/computer_players.php</code>', $page);

        // typed once
        $after = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['api_key' => self::KEY]));
        $this->assertContains('The language-model settings were saved.', $after['body']);
        $this->assertContains('set, ending ••••wxyz', $after['body']);
        $this->assertNotContains(self::KEY, $after['body'], 'the key is not on the page');
        $this->assertNotContains('sk-test-', $after['body']);
        $this->assertNotContains('0123456789', $after['body']);
        $this->assertContains('Clear the key', $after['body']);
        $this->assertSame(self::KEY, json_decode((string)$this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm_key'"), true), 'stored in the database');

        // saving the form again with the box empty keeps the key
        $kept = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['api_key' => '', 'steps' => '6']));
        $this->assertContains('ending ••••wxyz', $kept['body']);
        $this->assertSame('6', (string)json_decode((string)$this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm'"), true)['steps']);

        // a key that cannot be one saves nothing at all, and the answer does not repeat it
        $bad = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['api_key' => 'has spaces in it ok', 'steps' => '2']));
        $this->assertContains('Nothing was saved', $bad['body']);
        $this->assertNotContains('has spaces in it', $bad['body']);
        $this->assertSame('6', (string)json_decode((string)$this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm'"), true)['steps']);
        $worse = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['steps' => '99']));
        $this->assertContains('Nothing was saved', $worse['body']);

        // the admin log says only that it changed
        $logs = implode("\n", array_column($this->db()->fetchAll("SELECT changes FROM admin_log WHERE action = 'computer.llm'"), 'changes'));
        $this->assertContains('api_key', $logs);
        $this->assertNotContains('0123456789', $logs);
        $this->assertNotContains('wxyz', $logs);

        // cleared
        $cleared = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['clear_key' => '1']));
        $this->assertContains('<strong>not set</strong>', $cleared['body']);
        $this->assertSame(null, $this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm_key'"));
    }

    public function testAPlayersModelSwitchTheLogViewAndWakeNow(): void
    {
        $admin = $this->server();
        $this->adminSignIn($admin);
        $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Wake Round', 'days' => '14']);
        $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['api_key' => self::KEY, 'model' => '']));
        $added = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/add', ['personality' => 'builder', 'difficulty' => 'hard']);
        $this->assertTrue(preg_match_all('#/admin/computer-players/(\d+)/wake#', $added['body'], $all) >= 1);
        $id = (string)max(array_map('intval', $all[1]));
        $this->assertContains('/admin/computer-players/' . $id . '/calls', $added['body'], 'a link to its calls');
        $this->assertContains('Plays with the built-in strategy.', $added['body'], 'a new player plays built-in');
        $this->assertContains('Play with the language model', $added['body'], 'the switch says what it does');

        // switched to the model with no model anywhere: it plays built-in, and the page warns
        $set = $this->submit($admin, '/admin/computer-players', "/admin/computer-players/$id/llm", ['llm' => '1', 'model' => '']);
        $this->assertContains('language-model choice was saved', $set['body']);
        $this->assertContains('plays with the built-in strategy for now:', $set['body']);
        $this->assertContains('no model is set', $set['body']);
        $this->assertContains('There is no default model', $set['body']);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT llm FROM computer_players WHERE user_id = :id', ['id' => $id]));
        // a bad model name is refused
        $bad = $this->submit($admin, '/admin/computer-players', "/admin/computer-players/$id/llm", ['llm' => '1', 'model' => 'bad name!']);
        $this->assertContains('A model name may hold', $bad['body']);
        // its own model
        $own = $this->submit($admin, '/admin/computer-players', "/admin/computer-players/$id/llm", ['llm' => '1', 'model' => 'other/model-name']);
        $this->assertContains('value="other/model-name"', $own['body']);
        $this->assertNotContains('There is no default model', $own['body']);

        // the log view
        $this->db()->execute("INSERT INTO computer_llm_calls (user_id, created_at, kind, model, status, prompt_tokens, completion_tokens, cost_micro, moves, dropped, excerpt)
            VALUES (:u, :t, 'play', 'other/model-name', 'ok', 900, 80, 12300, 2, 1, 'build, train | <script>alert(1)</script>')", ['u' => $id, 't' => time()]);
        $calls = $admin->request('GET', "/admin/computer-players/$id/calls");
        $this->assertSame(200, $calls['status']);
        $this->assertContains('Calls to the model', $calls['body']);
        $this->assertContains('900 / 80', $calls['body']);
        $this->assertContains('$0.0123', $calls['body']);
        $this->assertContains('&lt;script&gt;', $calls['body'], 'an excerpt is escaped');
        $this->assertNotContains('<script>alert', $calls['body']);

        // Wake now: while the worker is alive the player is queued for it, and no page calls the model
        $this->db()->execute("INSERT INTO settings (name, value, updated_at) VALUES ('computer_llm_beat', :v, :t) ON DUPLICATE KEY UPDATE value = :v2", ['v' => (string)time(), 't' => time(), 'v2' => (string)time()]);
        $queued = $this->submit($admin, '/admin/computer-players', "/admin/computer-players/$id/wake", []);
        $this->assertContains('It is queued', $queued['body']);
        $this->assertTrue($this->db()->fetchValue('SELECT llm_wake_at FROM computer_players WHERE user_id = :id', ['id' => $id]) !== null);
        $this->assertContains('queued', $queued['body']);
        // with no worker, the built-in strategy plays at once
        $this->db()->execute("DELETE FROM settings WHERE name = 'computer_llm_beat'");
        $this->db()->execute('UPDATE computer_players SET llm_wake_at = NULL');
        $played = $this->submit($admin, '/admin/computer-players', "/admin/computer-players/$id/wake", []);
        $this->assertNotContains('It is queued', $played['body']);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM computer_llm_calls'), 'no call was made: only the row this test put there');
    }

    public function testAGamemasterMayNotTouchTheKeyOrTheBudgets(): void
    {
        $admin = $this->server();
        $this->adminSignIn($admin);
        $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Role Round', 'days' => '14']);
        $this->submit($admin, '/admin/computer-players', '/admin/computer-players/llm', self::form(['api_key' => self::KEY, 'steps' => '7']));
        $added = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/add', ['personality' => 'raider', 'difficulty' => 'easy']);
        $this->assertTrue(preg_match_all('#/admin/computer-players/(\d+)/wake#', $added['body'], $all) >= 1);
        $id = (string)max(array_map('intval', $all[1]));

        $this->db()->execute('DELETE FROM rate_limits');
        $gm = $this->server();
        $this->submit($gm, '/signup', '/signup', ['username' => 'gmaster', 'email' => 'gmaster@example.test', 'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->db()->execute("UPDATE users SET admin_role = 'gamemaster' WHERE username = 'gmaster'");
        $csrf = HttpServer::csrf($gm->request('GET', '/admin/login')['body']);
        $gm->request('POST', '/admin/login', ['csrf_token' => $csrf, 'mode' => 'player', 'own_password' => 'password-123']);

        $page = $gm->request('GET', '/admin/computer-players')['body'];
        $this->assertContains('<h1>Computer players</h1>', $page, 'a gamemaster sees the list');
        $this->assertContains('need the administrator role', $page);
        $this->assertNotContains('name="api_key"', $page, 'no key field');
        $this->assertNotContains('name="player_day"', $page, 'no budget fields');
        $this->assertNotContains('wxyz', $page, 'not even the last characters of the key are for a gamemaster to read in a form');
        $this->assertSame(200, $gm->request('GET', "/admin/computer-players/$id/calls")['status'], 'the log view is a gamemaster\'s');

        $csrf = HttpServer::csrf($gm->request('GET', '/admin/computer-players')['body']);
        foreach (['/admin/computer-players/llm' => self::form(['api_key' => 'sk-intruder-1234567890', 'steps' => '1']),
            "/admin/computer-players/$id/llm" => ['llm' => '1', 'model' => 'x/y']] as $action => $fields) {
            $posted = $gm->request('POST', $action, ['csrf_token' => $csrf] + $fields);
            $this->assertSame(303, $posted['status']);
            $this->assertSame('/admin', $posted['headers']['location'] ?? '', "$action is refused");
        }
        $this->assertSame(self::KEY, json_decode((string)$this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm_key'"), true), 'the key is as it was');
        $this->assertSame(7, json_decode((string)$this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm'"), true)['steps']);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT llm FROM computer_players WHERE user_id = :id', ['id' => $id]));
    }

    public function testTheWorkerScriptRunsFromTheCommandLineAndLeavesAHeartbeat(): void
    {
        $admin = $this->server();
        $this->adminSignIn($admin);
        $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Worker Round', 'days' => '14']);
        $this->db()->execute("DELETE FROM settings WHERE name = 'computer_llm_beat'");
        $env = ['REALMFORGE_LOCAL_CONFIG' => self::$localConfig] + array_filter(getenv(), 'is_string');
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/computer_players.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertTrue(is_resource($process));
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $this->assertSame(0, $code, "exit code (stderr: $err)");
        $this->assertContains('played 0 player(s) with the model', $out);
        $beat = json_decode((string)$this->db()->fetchValue("SELECT value FROM settings WHERE name = 'computer_llm_beat'"), true);
        $this->assertTrue(is_int($beat) && abs($beat - time()) < 120, 'the heartbeat is written');
        $this->assertNotContains(self::KEY, $out . $err);
    }
}
