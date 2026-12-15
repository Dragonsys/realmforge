<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * Code with new migrations is deployed but the migrations are not applied yet (docs/INSTALL.md, upgrading): the game
 * pages and the API answer "being updated" (503) instead of failing, the scheduler stays off, and the admin panel works
 * so the admin can apply them. Needs the test database server (see DbTestCase).
 */
final class PendingMigrationsTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_pending_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            // page-load scheduling is on: it must not run game tasks against the old schema
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => true],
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

    /** Undo the empire migrations that add columns, as if the code were newer than the database. */
    private static function makeMigrationsPending(): void
    {
        $db = self::$db;
        $db->connection()->exec('ALTER TABLE empires DROP KEY idx_empires_status');
        $db->connection()->exec('ALTER TABLE empires DROP COLUMN status, DROP COLUMN out_at, DROP COLUMN out_reason, '
            . 'DROP COLUMN restarts, DROP COLUMN clock_day');
        $db->execute("DELETE FROM schema_migrations WHERE name IN ('empire/0020_daily_clock', 'empire/0021_defeat')");
    }

    public function testPagesWaitAndTheAdminCanApplyTheMigrations(): void
    {
        $http = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $http->start();
        try {
            // A running game with a player and an empire.
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $page = $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);
            $http->request('POST', '/admin/logout', ['csrf_token' => HttpServer::csrf($page['body'])]);
            $this->submit($http, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $page = $this->submit($http, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'human']);
            $this->assertContains('The realm of Annwood is founded', $page['body']);
            $token = $this->apiToken($http);
            $this->assertSame(200, $http->request('GET', '/api/v1/me', [], ['Authorization' => "Bearer $token"])['status']);

            $this->assertFalse($this->migrator()->hasPending());
            self::makeMigrationsPending();
            $this->assertTrue($this->migrator()->hasPending());

            // Game pages and the API say the game is being updated.
            foreach (['/', '/empire', '/rankings', '/news', '/login', '/signup'] as $path) {
                $r = $http->request('GET', $path);
                $this->assertSame(503, $r['status'], "$path while migrations wait");
                $this->assertSame('300', $r['headers']['retry-after'] ?? '', "$path says when to retry");
                $this->assertContains('being updated', $r['body'], "$path explains");
            }
            $api = $http->request('GET', '/api/v1/me', [], ['Authorization' => "Bearer $token"]);
            $this->assertSame(503, $api['status']);
            $this->assertSame('300', $api['headers']['retry-after'] ?? '');
            $this->assertSame('updating', json_decode($api['body'], true)['error'] ?? null);
            $cron = $http->request('GET', '/webcron.php?key=' . str_repeat('k', 32));
            $this->assertSame(503, $cron['status'], 'the scheduler does not run');
            $this->assertContains('migrations are waiting', $cron['body']);

            // The admin gets in, sees what waits, and applies it.
            $this->assertSame(200, $http->request('GET', '/admin/login')['status']);
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $login = $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->assertSame(303, $login['status']);
            $dash = $http->request('GET', '/admin');
            $this->assertSame(200, $dash['status']);
            $this->assertContains('empire/0021_defeat', $dash['body']);
            $this->assertContains('waiting', $dash['body'], 'the dashboard says migrations are waiting');
            $this->assertSame(503, $http->request('GET', '/admin/settings')['status'], 'the other admin pages wait too');
            $page = $this->submit($http, '/admin', '/admin/migrate', []);
            $this->assertContains('Applied 2 migration(s)', $page['body']);
            $this->assertSame([], $this->migrator()->pending());
            $this->assertFalse($this->migrator()->hasPending());

            // Everything is back.
            $home = $http->request('GET', '/');
            $this->assertSame(200, $home['status']);
            $this->assertContains('Annwood', $home['body']);
            $this->assertSame(200, $http->request('GET', '/api/v1/me', [], ['Authorization' => "Bearer $token"])['status']);
            $this->assertSame(200, $http->request('GET', '/webcron.php?key=' . str_repeat('k', 32))['status']);
        } finally {
            $http->stop();
        }
    }

    private function migrator(): Migrator
    {
        return new Migrator(self::$db ?? throw new \LogicException('No database'), 'test');
    }

    /** Post a form from the page at $page, with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** Make an API token for the signed-in player through the account page; returns it. */
    private function apiToken(HttpServer $http): string
    {
        $page = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'test']);
        return preg_match('/rf_[0-9a-f]{40}/', $page['body'], $m) === 1 ? $m[0] : '';
    }
}
