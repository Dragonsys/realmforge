<?php

declare(strict_types=1);

namespace RealmForge\Tests;

/**
 * End to end over HTTP in PHP's built-in server: a fresh checkout sends visitors to the installer; the installer sets
 * up an empty database, saves config/local.php and signs the admin in; then the front page, admin panel, sign-in
 * throttle and webcron work. Needs the test database server (see DbTestCase).
 */
final class InstallFlowTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_install_' . bin2hex(random_bytes(4)) . '.php';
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
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig, 'REALMFORGE_SETUP_KEEP' => '1']);
        $s->start();
        return $s;
    }

    public function testInstallSignInAndCron(): void
    {
        $db = DbTestCase::serverSettings();
        $http = $this->server();
        try {
            // Not installed: everything goes to the installer.
            $home = $http->request('GET', '/');
            $this->assertSame(302, $home['status']);
            $this->assertSame('/setup/', $home['headers']['location'] ?? '');
            $this->assertSame(302, $http->request('GET', '/webcron.php?key=whatever')['status'], 'no cron before install');

            $form = $http->request('GET', '/setup/');
            $this->assertSame(200, $form['status']);
            $this->assertContains('Install RealmForge', $form['body']);
            $this->assertContains('Hearthvale', $form['body']);
            $this->assertContains('<strong>Hearthvale</strong> <span class="tag">Demo</span>', $form['body'], 'a demo is marked as one');
            $this->assertContains('not meant for a production server', $form['body']);
            $cookie = strtolower($form['headers']['set-cookie'] ?? '');
            $this->assertContains('; secure', $cookie, 'the session cookie is Secure');
            $this->assertContains('; httponly', $cookie);
            $this->assertContains('samesite=lax', $cookie);
            $csrf = HttpServer::csrf($form['body']);

            $fields = ['csrf_token' => $csrf, 'db_host' => $db['host'], 'db_port' => (string)$db['port'], 'db_name' => self::$dbName,
                'db_user' => $db['username'], 'db_pass' => $db['password'], 'ruleset' => 'hearthvale',
                'password' => 'admin-pass-123', 'password_confirm' => 'admin-pass-123'];

            $bad = $http->request('POST', '/setup/', ['csrf_token' => 'nope'] + $fields);
            $this->assertSame(400, $bad['status'], 'a forged form is refused');
            $mismatch = $http->request('POST', '/setup/', ['password_confirm' => 'other-pass-123'] + $fields);
            $this->assertSame(422, $mismatch['status']);
            $this->assertContains('do not match', $mismatch['body']);

            $done = $http->request('POST', '/setup/', $fields);
            $this->assertSame(200, $done['status']);
            $this->assertContains('Installed', $done['body']);
            $this->assertContains('Hearthvale', $done['body']);

            $saved = require self::$localConfig;
            $this->assertSame('hearthvale', $saved['game']['ruleset']);
            $this->assertSame(self::$dbName, $saved['database']['database']);
            $this->assertTrue(password_verify('admin-pass-123', $saved['security']['admin_password']));
            $this->assertSame(32, strlen($saved['scheduler']['cron_key']));
        } finally {
            $http->stop();
        }

        // A new server process reads the saved config, like the next request on a real host.
        $http = $this->server();
        try {
            $again = $http->request('POST', '/setup/', ['csrf_token' => 'x']);
            $this->assertSame(409, $again['status'], 'the installer refuses an installed game');

            $home = $http->request('GET', '/');
            $this->assertSame(200, $home['status']);
            $this->assertContains('Hearthvale', $home['body']);
            $this->assertContains("default-src 'self'", $home['headers']['content-security-policy'] ?? '');
            $this->assertSame(404, $http->request('GET', '/no-such-page')['status']);
            $this->assertSame(405, $http->request('POST', '/')['status']);

            $this->assertSame(303, $http->request('GET', '/admin')['status'], 'admin needs a sign-in');
            $login = $http->request('GET', '/admin/login');
            $csrf = HttpServer::csrf($login['body']);
            $wrong = $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'wrong-password']);
            $this->assertSame(401, $wrong['status']);
            $ok = $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->assertSame(303, $ok['status']);
            $panel = $http->request('GET', '/admin');
            $this->assertSame(200, $panel['status']);
            $this->assertContains('core/0001_core', $panel['body']);
            $this->assertContains('housekeeping', $panel['body']);

            $csrf = HttpServer::csrf($panel['body']);
            $run = $http->request('POST', '/admin/tasks/housekeeping/run', ['csrf_token' => $csrf]);
            $this->assertSame(303, $run['status']);
            $this->assertContains('Ran housekeeping', $http->request('GET', '/admin')['body']);

            $key = (require self::$localConfig)['scheduler']['cron_key'];
            $this->assertSame(403, $http->request('GET', '/webcron.php?key=wrong-key-wrong-key')['status']);
            $cron = $http->request('GET', '/webcron.php', [], ['X-Cron-Key' => $key]);
            $this->assertSame(200, $cron['status']);
            $list = $http->request('GET', '/webcron.php?list=1&key=' . $key);
            $this->assertContains('Cron runner: last ran', $list['body']);
        } finally {
            $http->stop();
        }
    }

    public function testAdminSignInIsThrottled(): void
    {
        $http = $this->server();
        try {
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            for ($i = 0; $i < 5; $i++) {
                $this->assertSame(401, $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => "guess-$i"])['status']);
            }
            $blocked = $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->assertSame(429, $blocked['status'], 'even the right password waits once the limit is hit');
            $this->assertContains('Too many failed attempts', $blocked['body']);
        } finally {
            $http->stop();
        }
    }
}
