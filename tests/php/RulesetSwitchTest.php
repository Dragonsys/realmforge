<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

/**
 * Switching rulesets from the admin panel over HTTP in PHP's built-in server: a server running the `test` ruleset
 * plays a round, ends it, and switches to the demo ruleset. Accounts, messages and the past round's results stay;
 * the play data, the news and the old ruleset's own tables go. Needs the test database server (see DbTestCase).
 */
final class RulesetSwitchTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_switch_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
            'backups' => ['dir' => sys_get_temp_dir() . '/rf_switch_backups_' . bin2hex(random_bytes(4))],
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

    private function count(string $table): int
    {
        return (int)self::$db->fetchValue("SELECT COUNT(*) FROM $table");
    }

    public function testTheAdminSwitchesToTheDemoRuleset(): void
    {
        $http = $this->server();
        try {
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);

            // A player founds an empire, which posts news.
            $this->submit($http, '/signup', '/signup', ['username' => 'alice', 'email' => 'alice@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $this->submit($http, '/empire', '/empire/new', ['name' => 'Aliceria', 'race' => 'human']);
            $this->assertSame(1, $this->count('empires'));

            $page = $http->request('GET', '/admin/ruleset');
            $this->assertSame(200, $page['status']);
            $this->assertContains('Test Realm', $page['body']);
            $this->assertContains('A round is running', $page['body'], 'no switch while a round runs');
            $refused = $this->submit($http, '/admin/ruleset', '/admin/ruleset', ['ruleset' => 'hearthvale', 'confirm' => '1']);
            $this->assertContains('is still running: end it first', $refused['body']);

            $round = (int)self::$db->fetchValue("SELECT round_id FROM rounds WHERE status = 'active'");
            $this->submit($http, '/admin', "/admin/rounds/$round/end", []);
            // Play data a purge missed (an older engine, a crash) goes too: put an empire back into the ended round.
            $user = (int)self::$db->fetchValue("SELECT user_id FROM users WHERE username = 'alice'");
            self::$db->execute("INSERT INTO empires (round_id, user_id, name, race, unrest, tax_rate, extra, created_at)
                SELECT $round, $user, 'Leftover', 'human', 'calm', 20, '{}', 0 FROM DUAL");
            self::$db->execute('CREATE TABLE test_probe (id INT PRIMARY KEY)');
            self::$db->execute("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('test/0001_probe', 'x', NOW())");

            $page = $http->request('GET', '/admin/ruleset');
            $this->assertContains('Hearthvale', $page['body']);
            $this->assertContains('Make a backup first', $page['body']);
            $unconfirmed = $this->submit($http, '/admin/ruleset', '/admin/ruleset', ['ruleset' => 'hearthvale']);
            $this->assertContains('Tick the box', $unconfirmed['body']);
            $this->assertSame(1, $this->count('empires'), 'nothing happened yet');

            // a key that is not an installed package is refused before any folder is touched
            foreach (['../..', 'hearthvale/../x', '', 'nosuchgame', 'Hearthvale'] as $bad) {
                $refused = $this->submit($http, '/admin/ruleset', '/admin/ruleset', ['ruleset' => $bad, 'confirm' => '1']);
                $this->assertContains('there is no ruleset package with that key', $refused['body'], "key '$bad' is refused");
                $this->assertSame(1, $this->count('empires'), "key '$bad' changed nothing");
                $sw = new \RealmForge\Core\RulesetSwitch(self::$db, new \RealmForge\Core\Clock(), []);
                $this->assertThrows(\RealmForge\Core\GameError::class, fn() => $sw->run('test', $bad, null), "the switch itself refuses '$bad'");
                $this->assertTrue($sw->installedKey($bad) === null, "'$bad' is not an installed key");
            }
            $this->assertNull((new Settings(self::$db, new \RealmForge\Core\Clock()))->ruleset(), 'nothing stored: still the old ruleset');

            // the admin's top bar choices name the old ruleset's links: the switch drops them
            $nav = new \RealmForge\Core\NavigationSettings(self::$db, new \RealmForge\Core\Clock());
            $nav->save(['news', 'oldlink'], ['oldlink', 'round'], ['module:old'], ['module:old']);
            $this->assertSame(['hide' => ['news', 'oldlink'], 'order' => ['oldlink', 'round'], 'footer_hide' => ['module:old'],
                'footer_order' => ['module:old']], $nav->get());

            $done = $this->submit($http, '/admin/ruleset', '/admin/ruleset', ['ruleset' => 'hearthvale', 'confirm' => '1']);
            $this->assertNull($nav->get(), 'the navigation choices went with the old ruleset');
            $this->assertContains('The server now runs Hearthvale', $done['body']);
            $this->assertSame('hearthvale', (new Settings(self::$db, new \RealmForge\Core\Clock()))->ruleset());
            $this->assertSame(0, $this->count('empires'));
            $this->assertSame(0, $this->count('news'));
            $this->assertNull(self::$db->fetchValue("SHOW TABLES LIKE 'test_probe'"), 'the old ruleset\'s tables are dropped');
            $this->assertNull(self::$db->fetchValue("SELECT name FROM schema_migrations WHERE name LIKE 'test/%'"));
            $this->assertSame(1, $this->count('users'), 'accounts stay');
            $this->assertSame(1, $this->count('round_results'), 'the past round keeps its results');

            // The game runs the new ruleset; the old round is labelled with its own.
            $fame = $http->request('GET', '/hall-of-fame');
            $this->assertContains('Spring Round', $fame['body']);
            $this->assertContains('<td>Test Realm</td>', $fame['body'], 'each round names the ruleset it was played with');
            $this->assertContains('Spring Round</a> (Test Realm), ended', $http->request('GET', '/admin')['body']);
            $this->assertContains('Played with Test Realm', $http->request('GET', "/hall-of-fame/$round")['body']);
            $this->assertContains('Hearthvale', $http->request('GET', '/')['body']);
            $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Vale Round', 'days' => '14']);
            $page = $this->submit($http, '/empire', '/empire/new', ['name' => 'Alicevale', 'race' => 'human']);
            $this->assertContains('Silver', $page['body'], 'the demo ruleset speaks in its own words');
            $this->assertContains('There is no other ruleset to switch to', $http->request('GET', '/admin/ruleset')['body']);
        } finally {
            $http->stop();
        }
    }
}
