<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\BackupService;
use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Players;
use RealmForge\Core\RestoreJob;
use RealmForge\Services\Migrator;

/**
 * Restoring a backup over HTTP in PHP's built-in server, on a server running the `test` ruleset (see RestoreServiceTest for the
 * service): the Backups page's Restore and upload forms, the confirm page and its tick and reason, the site in maintenance
 * (503 "being updated") while the job runs a step per request, who may watch it, the cron URL advancing it, a failure that is
 * cancelled, everyone signed out at the end, the admin log naming the admin, and the roles below administrator refused. Needs the
 * test database server (DbTestCase).
 */
final class RestoreFlowTest extends TestCase
{
    private const SERVER_PASSWORD = 'admin-pass-123';
    private const CRON_KEY = 'cron-key-0123456789-abcdef';

    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';
    private static string $dir = '';
    private static ?Database $db = null;
    /** @var list<HttpServer> */
    private array $servers = [];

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
        self::$dir = sys_get_temp_dir() . '/rf_restore_http_' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        self::$localConfig = sys_get_temp_dir() . '/rf_restore_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash(self::SERVER_PASSWORD, PASSWORD_BCRYPT), 'admin_login_attempts' => 50],
            'scheduler' => ['cron_key' => self::CRON_KEY, 'run_on_page_load' => false],
            'backups' => ['dir' => self::$dir, 'rows_per_run' => 100000, 'restore_step_seconds' => 0, 'keep' => 20, 'restore_max_mb' => 5],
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
        foreach (glob(self::$dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir(self::$dir);
    }

    public function setUp(): void
    {
        $this->db()->execute('DELETE FROM rate_limits');
        foreach (glob(self::$dir . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    public function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        $this->servers = [];
    }

    private function db(): Database
    {
        return self::$db ?? throw new \LogicException('No test database');
    }

    private function browser(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $this->servers[] = $s;
    }

    private function serverAdmin(): HttpServer
    {
        $http = $this->browser();
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => self::SERVER_PASSWORD]);
        $this->assertContains('(server password)', $http->request('GET', '/admin')['body']);
        return $http;
    }

    /** @param array<string,mixed> $fields */
    private function post(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        return $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
    }

    private function backups(): BackupService
    {
        return new BackupService($this->db(), new Clock(), ['dir' => self::$dir, 'rows_per_run' => 100000, 'keep' => 20], 'test');
    }

    /** A finished backup of the database as it is now. */
    private function backup(): string
    {
        $backups = $this->backups();
        $backups->start();
        for ($i = 0; $i < 1000 && $backups->running() !== null; $i++) {
            $backups->step();
        }
        sleep(1);   // the next backup is named by the second
        return $backups->list()[0]['name'];
    }

    private function players(string ...$names): void
    {
        $players = new Players($this->db(), new Clock());
        foreach ($names as $name) {
            $players->register($name, "$name@example.test", 'password-123');
        }
    }

    private function users(): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users');
    }

    /** The multipart body of an upload of $bytes in the field "backup". @return array{0:string, 1:array<string,string>} */
    private function multipart(string $csrf, string $bytes): array
    {
        $boundary = '----rf' . bin2hex(random_bytes(6));
        $body = "--$boundary\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n$csrf\r\n"
            . "--$boundary\r\nContent-Disposition: form-data; name=\"backup\"; filename=\"../../my backup.sql.gz\"\r\n"
            . "Content-Type: application/gzip\r\n\r\n$bytes\r\n--$boundary--\r\n";
        return [$body, ['Content-Type' => "multipart/form-data; boundary=$boundary"]];
    }

    // ------------------------------------------------------------------ the whole restore

    public function testARestoreRunsWhileTheSiteIsInMaintenanceAndEndsEverySession(): void
    {
        $this->players('ann', 'bob', 'cleo');
        $name = $this->backup();
        $admin = $this->serverAdmin();

        // a player is signed in; the admin opens the Backups page and the confirm page
        $player = $this->browser();
        $csrf = HttpServer::csrf($player->request('GET', '/signup')['body']);
        $player->request('POST', '/signup', ['csrf_token' => $csrf, 'username' => 'dora', 'email' => 'dora@example.test',
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->assertSame(200, $player->request('GET', '/account/preferences')['status'], 'dora is signed in');
        $backups = $admin->request('GET', '/admin/backups')['body'];
        $this->assertContains('href="/admin/restore/file/' . $name . '"', $backups);
        $this->assertContains('action="/admin/restore/upload"', $backups);
        $confirm = $admin->request('GET', "/admin/restore/file/$name");
        $this->assertSame(200, $confirm['status']);
        foreach (['I understand the live data is replaced', 'Everyone is signed out', 'fresh backup of the live data is taken first',
            'The live data is not touched until the very end', 'name="reason"', '<th scope="row">Ruleset</th><td>test'] as $text) {
            $this->assertContains($text, $confirm['body']);
        }

        // without the tick, or the reason, nothing starts
        $page = "/admin/restore/file/$name";
        $untick = $this->post($admin, $page, '/admin/restore/start', ['source' => 'listed', 'id' => $name, 'reason' => 'A reason']);
        $this->assertSame([303, $page], [$untick['status'], $untick['headers']['location'] ?? '']);
        $this->assertContains('Tick the box', $admin->request('GET', $page)['body']);
        $noReason = $this->post($admin, $page, '/admin/restore/start', ['source' => 'listed', 'id' => $name, 'understood' => '1', 'reason' => ' ']);
        $this->assertSame(303, $noReason['status']);
        $this->assertContains('reason of 1 to 255 characters', $admin->request('GET', $page)['body']);
        $this->assertFalse(RestoreJob::active(self::$dir));
        $this->assertSame(200, $player->request('GET', '/')['status'], 'the site is open');

        // what the restore will undo
        $this->db()->execute("DELETE FROM users WHERE username = 'ann'");
        $this->players('later');
        $this->assertSame(4, $this->users());

        $started = $this->post($admin, $page, '/admin/restore/start', ['source' => 'listed', 'id' => $name, 'understood' => '1', 'reason' => 'Undo the mess']);
        $this->assertSame([303, '/admin/restore'], [$started['status'], $started['headers']['location'] ?? '']);
        $this->assertTrue(RestoreJob::active(self::$dir));

        // maintenance: visitors, the API, the list, the cron URL without its key and a player who is not the admin
        $visitor = $this->browser();
        foreach (['/', '/rankings', '/login', '/signup', '/privacy', '/admin/players', '/admin/settings'] as $path) {
            $page503 = $visitor->request('GET', $path);
            $this->assertSame(503, $page503['status'], "$path while it runs");
            $this->assertSame('300', $page503['headers']['retry-after'] ?? '');
        }
        $this->assertContains('being updated', $visitor->request('GET', '/')['body']);
        $this->assertSame(503, $player->request('GET', '/account/preferences')['status'], 'the signed-in player too');
        $api = $visitor->request('GET', '/api/v1/me');
        $this->assertSame([503, true], [$api['status'], str_contains($api['body'], '"updating"')]);
        $this->assertSame(503, $visitor->request('GET', '/.well-known/game-listing.json')['status']);
        $this->assertSame(403, $visitor->request('GET', '/webcron.php?key=wrong')['status']);
        $this->assertSame(303, $visitor->request('GET', '/admin/restore')['status'], 'the progress page asks for the admin');
        $this->assertSame('/admin/login', $visitor->request('GET', '/admin/restore')['headers']['location'] ?? '');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM users WHERE username = \'later\''), 'nothing is restored yet');

        // the admin's page does the work a step at a time, the cron URL does some too
        $first = $admin->request('GET', '/admin/restore');
        $this->assertSame(200, $first['status']);
        $this->assertContains('Restoring a backup', $first['body']);
        $this->assertContains('Step 1 of 7', $first['body']);
        $this->assertSame('1', $first['headers']['refresh'] ?? '', 'the page reloads itself');
        $cron = $visitor->request('GET', '/webcron.php?key=' . self::CRON_KEY);
        $this->assertSame([200, true], [$cron['status'], str_contains($cron['body'], 'Restore: running')]);

        $seen = [];
        $page = ['body' => '', 'status' => 0];
        for ($i = 0; $i < 1500; $i++) {
            $page = $admin->request('GET', '/admin/restore');
            if (preg_match('/Step (\d) of 7/', $page['body'], $m) === 1) {
                $seen[$m[1]] = true;
            }
            if (str_contains($page['body'], 'The backup is restored')) {
                break;
            }
            $this->assertSame(200, $page['status'], 'the progress page: ' . substr(strip_tags($page['body']), 0, 300));
        }
        $this->assertContains('The backup is restored', $page['body']);
        $this->assertTrue(count($seen) >= 5, 'it showed the steps: ' . implode(',', array_keys($seen)));
        $this->assertContains('restore it to undo this', $page['body']);
        $this->assertFalse(RestoreJob::active(self::$dir), 'the site is open again');

        // the data is the backup's, everybody is signed out, the log says who and why
        $this->assertSame(['ann', 'bob', 'cleo'], array_column($this->db()->fetchAll("SELECT username FROM users WHERE username <> 'dora' ORDER BY username"), 'username'));
        $this->assertSame(200, $visitor->request('GET', '/')['status']);
        $this->assertSame(303, $admin->request('GET', '/admin')['status'], 'the admin is signed out');
        $this->assertSame('/admin/login', $admin->request('GET', '/admin')['headers']['location'] ?? '');
        $this->assertSame('/login', $player->request('GET', '/account/preferences')['headers']['location'] ?? '', 'the player is signed out');
        $row = $this->db()->fetchOne("SELECT * FROM admin_log WHERE action = 'backup.restore'");
        $this->assertTrue($row !== null);
        $this->assertSame([0, null, 'Undo the mess'], [(int)$row['user_id'], $row['admin_user_id'], $row['reason']]);
        $this->assertSame($name, json_decode((string)$row['changes'], true)['backup']);
        $this->assertTrue(count($this->backups()->list()) >= 2, 'the backup taken first is listed');
        $this->assertSame(null, $this->backups()->running(), 'the restored data holds no backup that is "running"');
    }

    public function testAFailedStepCanBeSeenTriedAgainAndCancelledByTheAdminWhoStartedIt(): void
    {
        $this->players('eve');
        $name = $this->backup();
        $users = $this->users();
        $admin = $this->serverAdmin();
        $page = "/admin/restore/file/$name";
        $started = $this->post($admin, $page, '/admin/restore/start', ['source' => 'listed', 'id' => $name, 'understood' => '1', 'reason' => 'Will fail']);
        $this->assertSame([303, '/admin/restore'], [$started['status'], $started['headers']['location'] ?? ''], substr(strip_tags($admin->request('GET', $page)['body']), 0, 600));
        $path = self::$dir . '/' . $name;
        $whole = (string)file_get_contents($path);
        file_put_contents($path, substr($whole, 0, intdiv(strlen($whole), 2)));   // cut short after it was checked
        $body = '';
        for ($i = 0; $i < 400 && !str_contains($body, 'The restore stopped'); $i++) {
            $r = $admin->request('GET', '/admin/restore');
            $body = $r['body'];
            $last = $r['status'] . ' ' . ($r['headers']['location'] ?? '') . ' ' . json_encode((new RestoreJob(self::$dir))->read());
        }
        $this->assertContains('The restore stopped', $body, "after $i visits: $last");
        $this->assertContains('The live data has not been changed', $body);
        $this->assertContains('realmforge-', $body, 'the backup taken first is named');
        $this->assertContains('Try again', $body);
        $this->assertContains('Cancel the restore', $body);

        $retry = $this->post($admin, '/admin/restore', '/admin/restore/retry', []);
        $this->assertSame([303, '/admin/restore'], [$retry['status'], $retry['headers']['location'] ?? '']);
        $body = '';
        for ($i = 0; $i < 400 && !str_contains($body, 'The restore stopped'); $i++) {
            $body = $admin->request('GET', '/admin/restore')['body'];
        }
        $this->assertContains('The restore stopped', $body, 'it fails again for the same reason');

        $cancel = $this->post($admin, '/admin/restore', '/admin/restore/cancel', []);
        $this->assertSame([303, '/admin/backups'], [$cancel['status'], $cancel['headers']['location'] ?? '']);
        $this->assertContains('The restore was cancelled', $admin->request('GET', '/admin/backups')['body']);
        $this->assertFalse(RestoreJob::active(self::$dir));
        $this->assertSame($users, $this->users());
        $this->assertSame(200, $this->browser()->request('GET', '/')['status']);
    }

    // ------------------------------------------------------------------ uploads

    public function testAnUploadedBackupIsCheckedBeforeItIsOfferedAndAHostileOneIsDeleted(): void
    {
        $this->players('finn');
        $name = $this->backup();
        $bytes = (string)file_get_contents(self::$dir . '/' . $name);
        $admin = $this->serverAdmin();
        $csrf = HttpServer::csrf($admin->request('GET', '/admin/backups')['body']);

        [$body, $headers] = $this->multipart($csrf, $bytes);
        $up = $admin->request('POST', '/admin/restore/upload', $body, $headers);
        $this->assertSame(303, $up['status']);
        $this->assertTrue(preg_match('#^/admin/restore/upload/([0-9a-f]{32})$#', $up['headers']['location'] ?? '', $m) === 1, (string)($up['headers']['location'] ?? ''));
        $this->assertSame(["restore-upload-{$m[1]}.sql.gz"], array_map('basename', glob(self::$dir . '/restore-upload-*') ?: []));
        $confirm = $admin->request('GET', $up['headers']['location']);
        $this->assertSame(200, $confirm['status']);
        $this->assertContains('The uploaded file', $confirm['body']);
        $this->assertContains('I understand the live data is replaced', $confirm['body']);
        $this->assertContains('/admin/restore/upload/' . $m[1] . '/discard', $confirm['body']);

        $discard = $this->post($admin, $up['headers']['location'], "/admin/restore/upload/{$m[1]}/discard", []);
        $this->assertSame([303, '/admin/backups'], [$discard['status'], $discard['headers']['location'] ?? '']);
        $this->assertSame([], glob(self::$dir . '/restore-upload-*') ?: []);

        // a hostile file, a file that is not gzip, another ruleset: refused and deleted, with the reason
        $sql = (string)file_get_contents('compress.zlib://' . self::$dir . '/' . $name);
        $hostile = (string)gzencode(str_replace("\nDROP TABLE IF EXISTS `admin_log`;", "\nGRANT ALL ON *.* TO 'evil'@'%';\nDROP TABLE IF EXISTS `admin_log`;", $sql));
        foreach ([[$hostile, 'not part of a RealmForge backup'], ['just text', 'not a gzip file'],
            [(string)gzencode(str_replace('-- ruleset: test', '-- ruleset: baronies', $sql)), 'Switch the server to that ruleset first']] as [$file, $why]) {
            [$body, $headers] = $this->multipart($csrf, $file);
            $refused = $admin->request('POST', '/admin/restore/upload', $body, $headers);
            $this->assertSame([303, '/admin/backups'], [$refused['status'], $refused['headers']['location'] ?? '']);
            $page = $admin->request('GET', '/admin/backups')['body'];
            $this->assertContains('refused and deleted', $page);
            $this->assertContains($why, html_entity_decode($page));
            $this->assertSame([], glob(self::$dir . '/restore-upload-*') ?: [], 'nothing is kept');
        }
        $this->assertFalse(RestoreJob::active(self::$dir));
    }

    // ------------------------------------------------------------------ roles

    public function testOnlyAnAdministratorMayRestore(): void
    {
        $this->players('gina', 'hugo');
        $name = $this->backup();
        foreach (['gina' => 'moderator', 'hugo' => 'gamemaster'] as $who => $role) {
            $this->db()->execute('UPDATE users SET admin_role = :r WHERE username = :n', ['r' => $role, 'n' => $who]);
            $http = $this->browser();
            $csrf = HttpServer::csrf($http->request('GET', '/login')['body']);
            $http->request('POST', '/login', ['csrf_token' => $csrf, 'login' => $who, 'password' => 'password-123']);
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $this->assertSame(303, $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'mode' => 'player', 'own_password' => 'password-123'])['status']);
            foreach (["/admin/restore/file/$name", '/admin/restore', '/admin/restore/upload/' . str_repeat('a', 32)] as $path) {
                $r = $http->request('GET', $path);
                $this->assertSame([303, '/admin'], [$r['status'], $r['headers']['location'] ?? ''], "$role opens $path");
            }
            $this->assertContains('Your admin role does not allow that.', $http->request('GET', '/admin')['body']);
            $post = $this->post($http, '/admin', '/admin/restore/start', ['source' => 'listed', 'id' => $name, 'understood' => '1', 'reason' => 'x']);
            $this->assertSame([303, '/admin'], [$post['status'], $post['headers']['location'] ?? '']);
            $this->assertFalse(RestoreJob::active(self::$dir), "$role could not start it");
        }
    }
}
