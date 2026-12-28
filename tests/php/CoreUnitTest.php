<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\AdminController;
use RealmForge\Controllers\CronController;
use RealmForge\Controllers\SetupController;
use RealmForge\Core\AdminAuth;
use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Csrf;
use RealmForge\Core\Database;
use RealmForge\Core\Lang;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\PrivacyPolicy;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Scheduler;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Services\Migrator;
use RealmForge\Version;

/** Unit tests for the skeleton's pieces that need no database. */
final class CoreUnitTest extends TestCase
{
    public function setUp(): void
    {
        $_SESSION = [];
    }

    // ------------------------------------------------------------------ CSRF

    public function testCsrfTokenIsStableAndChecked(): void
    {
        $csrf = new Csrf(new Session());
        $token = $csrf->token();
        $this->assertSame(64, strlen($token));
        $this->assertSame($token, $csrf->token());
        $this->assertTrue($csrf->valid($token));
        $this->assertFalse($csrf->valid(''));
        $this->assertFalse($csrf->valid(null));
        $this->assertFalse($csrf->valid(['array']));
        $this->assertFalse($csrf->valid(str_repeat('0', 64)));
        $this->assertContains('value="' . $token . '"', $csrf->field());
        // each form also gets its own one-time token (OnceForms)
        preg_match_all('/name="_once" value="([0-9a-f]{32})"/', $csrf->field() . $csrf->field(), $m);
        $this->assertSame(2, count(array_unique($m[1])), 'a fresh one-time token for every form');
        $this->assertSame($m[1][0], \RealmForge\Core\OnceForms::given(['_once' => $m[1][0]]));
        $this->assertSame([null, null], [\RealmForge\Core\OnceForms::given(['_once' => 'x']), \RealmForge\Core\OnceForms::given([])]);
    }

    // ------------------------------------------------------------------ session cookie

    public function testSessionCookieIsSecureUnlessHttpIsAllowed(): void
    {
        $this->assertTrue(Session::cookieParams(false, false)['secure'], 'Secure even on HTTP by default');
        $this->assertTrue(Session::cookieParams(false, true)['secure']);
        $this->assertTrue(Session::cookieParams(true, true)['secure'], 'HTTPS stays Secure with the opt-out on');
        $this->assertFalse(Session::cookieParams(true, false)['secure'], 'only the opt-out on plain HTTP drops it');
        $p = Session::cookieParams(false, false);
        $this->assertTrue($p['httponly']);
        $this->assertSame('Lax', $p['samesite']);
    }

    public function testDetectsHttpsDirectAndBehindProxy(): void
    {
        $saved = $_SERVER;
        try {
            $_SERVER = [];
            $this->assertFalse(Session::isHttps());
            $_SERVER = ['HTTPS' => 'off'];
            $this->assertFalse(Session::isHttps());
            $_SERVER = ['HTTPS' => 'on'];
            $this->assertTrue(Session::isHttps());
            $_SERVER = ['HTTP_X_FORWARDED_PROTO' => 'HTTPS'];
            $this->assertTrue(Session::isHttps());
        } finally {
            $_SERVER = $saved;
        }
    }

    // ------------------------------------------------------------------ config

    public function testLocalConfigSavesMergesAndLoads(): void
    {
        $this->assertSame([], LocalConfig::load(), 'no file yet');
        $this->assertTrue(LocalConfig::save(['database' => ['host' => 'db', 'password' => "it's"]])['ok']);
        $this->assertTrue(LocalConfig::save(['database' => ['port' => 3307], 'game' => ['ruleset' => 'glassfalcon']])['ok']);
        $saved = LocalConfig::load();
        $this->assertSame(['host' => 'db', 'password' => "it's", 'port' => 3307], $saved['database']);
        $this->assertSame('glassfalcon', $saved['game']['ruleset']);
    }

    public function testConfigLayersLocalFileAndEnvironment(): void
    {
        LocalConfig::save(['database' => ['host' => 'from-file'], 'game' => ['ruleset' => 'sovereign']]);
        $config = Config::load();
        $this->assertSame('from-file', $config['database']['host']);
        $this->assertTrue($config['database']['configured']);
        $this->assertSame('sovereign', $config['game']['ruleset']);

        putenv('DB_HOST=from-env');
        putenv('DB_PORT=3310');
        try {
            $config = Config::load();
            $this->assertSame('from-env', $config['database']['host']);
            $this->assertSame(3310, $config['database']['port']);
        } finally {
            putenv('DB_HOST');
            putenv('DB_PORT');
        }
    }

    public function testFreshConfigIsNotConfigured(): void
    {
        $config = Config::load();
        $this->assertFalse($config['database']['configured']);
        $this->assertSame('', $config['security']['admin_password']);
        $this->assertSame('', $config['scheduler']['cron_key']);
    }

    public function tearDown(): void
    {
        @unlink(LocalConfig::path());
    }

    // ------------------------------------------------------------------ rulesets

    public function testTheDemoRulesetShips(): void
    {
        $all = array_filter(Rulesets::all(), static fn(array $c): bool => $c['family'] === 'empire');
        $this->assertSame(['hearthvale'], array_keys($all), 'the game rulesets are add-ons (rf-modules)');
        $this->assertSame([], Rulesets::problems());
        foreach ($all as $key => $r) {
            $this->assertSame($key, $r['key']);
            $this->assertTrue($r['name'] !== '' && $r['name'] !== $key, "$key has a name");
            $this->assertTrue(in_array($r['turn_model'], ['DailyTurns', 'ContinuousWithActions', 'WorldCalendar'], true), "$key turn model");
        }
        $this->assertTrue(Rulesets::exists('hearthvale'));
        $this->assertFalse(Rulesets::exists('../config'));
        $this->assertFalse(Rulesets::exists('nope'));
    }

    // ------------------------------------------------------------------ migrations

    public function testSplitsMigrationStatements(): void
    {
        $sql = "-- a summary line\n-- more\nCREATE TABLE a (\n  -- inside\n  x INT\n);\n\nINSERT INTO a VALUES (1);  \r\nSELECT 'a;b' AS c;";
        $this->assertSame(["CREATE TABLE a (\n  x INT\n)", 'INSERT INTO a VALUES (1)', "SELECT 'a;b' AS c"], Migrator::statements($sql));
    }

    public function testEngineMigrationsAreOrderedAndDescribed(): void
    {
        $m = new Migrator(new Database(['database' => []]), 'hearthvale');
        $files = $m->files();
        $this->assertTrue(array_key_first($files) === 'core/0001_core', 'core migrations come first');
        $this->assertContains('scheduler', Migrator::describe($files['core/0001_core']));
        $this->assertThrows(\InvalidArgumentException::class, fn() => new Migrator(new Database(['database' => []]), '../x'));
    }

    public function testMigratorRefusesNamesThatCouldLeaveTheMigrationFolders(): void
    {
        $db = new Database(['database' => []]);
        foreach (['../..', 'hearthvale/../x', '', '..', 'Hearthvale', 'hearthvale/', "hearthvale\0", 'a b'] as $bad) {
            $this->assertThrows(\InvalidArgumentException::class, fn() => new Migrator($db, $bad), "ruleset '$bad' is refused");
            $this->assertThrows(\InvalidArgumentException::class, fn() => new Migrator($db, 'hearthvale', null, $bad), "family '$bad' is refused");
        }
        // a well-formed key that names no folder finds only the engine's own files, and never reads outside the folders
        $files = (new Migrator($db, 'nosuchgame', null, 'nosuchfamily'))->files();
        $this->assertTrue($files !== [], 'core files are found');
        foreach (array_keys($files) as $name) {
            $this->assertTrue(str_starts_with((string)$name, 'core/') || str_starts_with((string)$name, 'shared/'), "$name comes from core or shared");
        }
        $demo = (new Migrator($db, 'hearthvale'))->files();
        $this->assertTrue(isset($demo['core/0001_core']), 'a valid key works as before');
    }

    public function testChecksumIgnoresLineEndings(): void
    {
        $a = tempnam(sys_get_temp_dir(), 'rf');
        $b = tempnam(sys_get_temp_dir(), 'rf');
        file_put_contents($a, "x\ny\n");
        file_put_contents($b, "x\r\ny\r\n");
        $this->assertSame(Migrator::checksum($a), Migrator::checksum($b));
        unlink($a);
        unlink($b);
    }

    // ------------------------------------------------------------------ supported servers

    public function testOnlyMaintainedDatabaseServersAreSupported(): void
    {
        $this->assertNull(Database::unsupportedServer('10.11.6-MariaDB-log'));
        $this->assertNull(Database::unsupportedServer('11.8.6-MariaDB-5ubuntu0.1'));
        $this->assertNull(Database::unsupportedServer('12.3.4-MariaDB'));
        $this->assertNull(Database::unsupportedServer('8.4.3'));
        $this->assertNull(Database::unsupportedServer('9.7.4'));
        $this->assertContains('MariaDB 10.6.21 is no longer supported', (string)Database::unsupportedServer('10.6.21-MariaDB'));
        $this->assertContains('MySQL 8.0.40 is no longer supported', (string)Database::unsupportedServer('8.0.40'));
        $this->assertContains('Unrecognised', (string)Database::unsupportedServer('mystery'));
    }

    public function testRequiresMaintainedPhp(): void
    {
        $this->assertContains('PHP_VERSION_ID < 80400', (string)file_get_contents(dirname(__DIR__, 2) . '/src/autoload.php'));
        $this->assertTrue(PHP_VERSION_ID >= 80400);
    }

    // ------------------------------------------------------------------ installer

    public function testInstallerChecksDatabaseFields(): void
    {
        $ok = ['db_host' => 'localhost', 'db_port' => '3306', 'db_name' => 'realm', 'db_user' => 'u', 'db_pass' => 'p'];
        $this->assertSame(['host' => 'localhost', 'port' => 3306, 'database' => 'realm', 'username' => 'u', 'password' => 'p'],
            SetupController::postedDbSettings($ok));
        $this->assertTrue(is_string(SetupController::postedDbSettings(['db_host' => ''] + $ok)));
        $this->assertTrue(is_string(SetupController::postedDbSettings(['db_port' => '99999'] + $ok)));
        $this->assertTrue(is_string(SetupController::postedDbSettings(['db_port' => '33a'] + $ok)));
        $this->assertTrue(is_string(SetupController::postedDbSettings(['db_name' => 'a`b'] + $ok)));
        $kept = SetupController::postedDbSettings(['db_pass' => ''] + $ok, ['database' => ['password' => 'saved']]);
        $this->assertSame('saved', $kept['password'], 'a blank password keeps the saved one');
    }

    public function testInstallerOnlyDeletesASetupFolder(): void
    {
        $base = sys_get_temp_dir() . '/rf_rm_' . bin2hex(random_bytes(4));
        mkdir($base . '/other', 0777, true);
        file_put_contents($base . '/other/index.php', 'x');
        $this->assertFalse(SetupController::removeDirectory($base . '/other'), 'not named setup');
        mkdir($base . '/setup/sub', 0777, true);
        file_put_contents($base . '/setup/index.php', 'x');
        file_put_contents($base . '/setup/sub/f.txt', 'x');
        $this->assertTrue(SetupController::removeDirectory($base . '/setup'));
        $this->assertFalse(is_dir($base . '/setup'));
        unlink($base . '/other/index.php');
        rmdir($base . '/other');
        rmdir($base);
    }

    // ------------------------------------------------------------------ admin

    public function testAdminPasswordAndSessionTimeout(): void
    {
        $session = new Session();
        $config = ['security' => ['admin_password' => password_hash('correct horse', PASSWORD_DEFAULT), 'admin_session_lifetime' => 60]];
        $auth = new AdminAuth($session, $config);
        $this->assertSame('wrong', $auth->attempt('nope', '1.2.3.4'));
        $this->assertFalse($auth->isAuthenticated());
        $this->assertSame('ok', $auth->attempt('correct horse', '1.2.3.4'));
        $this->assertTrue($auth->isAuthenticated());
        $session->set('admin_login_time', time() - 61);
        $this->assertFalse($auth->isAuthenticated(), 'expired');
    }

    public function testNoAdminPasswordMeansNoSignIn(): void
    {
        $auth = new AdminAuth(new Session(), ['security' => ['admin_password' => '']]);
        $this->assertFalse($auth->isConfigured());
        $this->assertSame('wrong', $auth->attempt('', 'x'));
    }

    public function testClientAddressTrustsProxyHeaderOnlyWhenConfigured(): void
    {
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'];
        $this->assertSame('10.0.0.1', AdminController::clientAddress(['security' => []], $server));
        $cf = ['security' => ['client_ip_header' => 'HTTP_CF_CONNECTING_IP']];
        $this->assertSame('203.0.113.9', AdminController::clientAddress($cf, $server));
        $this->assertSame('10.0.0.1', AdminController::clientAddress($cf, ['HTTP_CF_CONNECTING_IP' => 'junk'] + $server));
    }

    // ------------------------------------------------------------------ cron

    public function testWebcronIsOffWithoutKeyAndRefusesWrongKey(): void
    {
        $scheduler = new Scheduler(new Database(['database' => []]));
        $off = new CronController($scheduler, ['scheduler' => ['cron_key' => 'short']]);
        $this->assertSame(404, $off->handle(['key' => 'short'], [])['status']);
        $on = new CronController($scheduler, ['scheduler' => ['cron_key' => str_repeat('k', 32)]]);
        $this->assertSame(403, $on->handle([], [])['status']);
        $this->assertSame(403, $on->handle(['key' => str_repeat('x', 32)], [])['status']);
        $this->assertSame(403, $on->handle([], ['HTTP_X_CRON_KEY' => 'k'])['status']);
    }

    // ------------------------------------------------------------------ views

    public function testViewsEscapeAndRefuseBadNames(): void
    {
        $view = new View(['gameName' => 'Test <Realm>', 'admin' => false, 'csrf' => new Csrf(new Session())]);
        $html = $view->render('error', ['title' => '<script>', 'message' => 'a & b']);
        $this->assertContains('&lt;script&gt;', $html);
        $this->assertContains('a &amp; b', $html);
        $this->assertContains('Test &lt;Realm&gt;', $html);
        $this->assertNotContains('<script>', $html);
        $this->assertThrows(\InvalidArgumentException::class, fn() => $view->render('../../config/config'));
    }

    public function testTheFooterIsOneShortLineWithTheClocksYear(): void
    {
        $lang = new Lang('hearthvale');
        $shared = ['gameName' => 'Footer Realm', 'admin' => false, 'csrf' => new Csrf(new Session()), 'lang' => $lang,
            'footerClock' => new Clock(gmmktime(12, 0, 0, 7, 1, 2031))];
        $html = (new View($shared + ['privacyPage' => true]))->render('error', ['title' => 'x', 'message' => 'y']);
        $this->assertSame(1, preg_match('#<footer class="site-footer">(.*?)</footer>#s', $html, $m));
        $text = trim((string)preg_replace('/\s+/', ' ', strip_tags($m[1])));
        $this->assertSame('RealmForge ' . Version::VERSION . ' | © 2031 | Source code (CC BY-NC-SA 4.0) | Privacy', $text);
        $this->assertContains('<a href="https://github.com/Dragonsys/realmforge">Source code</a>', $m[1]);
        $this->assertContains('<a href="https://creativecommons.org/licenses/by-nc-sa/4.0/">CC BY-NC-SA 4.0</a>', $m[1]);
        $this->assertContains('<a href="/privacy">Privacy</a>', $m[1]);
        $this->assertNotContains('free and non-commercial', $html, 'the long footer is gone');
        $this->assertNotContains('style=', $html);

        // the year moves with the clock, and a page with no privacy page (the installer, an update) has no link
        $shared['footerClock'] = new Clock(gmmktime(0, 0, 1, 1, 1, 2032));
        $page = (new View($shared))->render('error', ['title' => 'x', 'message' => 'y']);
        $this->assertContains('© 2032', $page);
        $this->assertNotContains('/privacy', $page);
    }

    public function testPrivacyTextsArePlainParagraphs(): void
    {
        $this->assertSame(['One', "Two\nlines", 'Three'], PrivacyPolicy::paragraphs("  One\r\n\r\nTwo\r\nlines\n \n\n\nThree\n\n"));
        $this->assertSame([], PrivacyPolicy::paragraphs(" \n\n "));
        $this->assertSame(['en'], Lang::available('hearthvale'), 'the languages the game offers: the engine and ruleset files');
        $this->assertSame('en', (new Lang('hearthvale'))->locale());
    }

    public function testRulesetViewsOverrideEngineViews(): void
    {
        $dir = sys_get_temp_dir() . '/rf_views_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/home.php', 'ruleset home');
        $view = new View([], $dir);
        $this->assertSame('ruleset home', $view->render('home', [], null));
        unlink($dir . '/home.php');
        rmdir($dir);
    }

    public function testAssetUrlsCarryTheFileVersion(): void
    {
        $time = filemtime(dirname(__DIR__, 2) . '/public/assets/css/site.css');
        $this->assertSame('/assets/css/site.css?v=' . $time, asset('/assets/css/site.css'), 'versioned by its change time');
        $this->assertSame('/assets/none.css', asset('/assets/none.css'), 'a missing file keeps its plain path');
    }
}
