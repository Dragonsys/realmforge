<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

/**
 * The game family switch on the admin dashboard, over HTTP in PHP's built-in server: it lists every family, marks the one that
 * runs, offers the installed games and (only for a family with none) its made-up test game, and posts to the Ruleset page's own
 * switch. Needs the test database server (see DbTestCase).
 */
final class AdminFamilySwitchTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_family_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
            'backups' => ['dir' => sys_get_temp_dir() . '/rf_family_backups_' . bin2hex(random_bytes(4))],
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

    /** Post a form from the page at $page, with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    private function stored(): ?string
    {
        return (new Settings(self::$db, new Clock()))->ruleset();
    }

    /** The dashboard's family section, as text. */
    private function section(string $body): string
    {
        $start = strpos($body, 'id="game-family"');
        $this->assertTrue($start !== false, 'the dashboard has a Game family section');
        $end = strpos($body, '</section>', (int)$start);
        return substr($body, (int)$start, (int)$end - (int)$start);
    }

    /** The one form of a page that has the field $name, as text. */
    private function ruleForm(string $body): string
    {
        $start = strpos($body, 'action="/admin/ruleset"');
        return $start === false ? '' : substr($body, $start, (int)strpos($body, '</form>', $start) - $start);
    }

    public function testTheDashboardOffersFamiliesAndTheRulesetPageOnlyTheGamesOfTheRunningFamily(): void
    {
        $http = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $http->start();
        try {
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);

            // the card lists every family, marks the running one, and offers the other families, not games
            $section = $this->section($http->request('GET', '/admin')['body']);
            $this->assertContains('<strong>Empire</strong> (running)', $section);
            $this->assertContains('<strong>Orders</strong>', $section);
            $this->assertContains('<strong>Saga</strong>', $section);
            $this->assertContains('<option value="saga">Saga (starts with Brackenmoor, a demo)</option>', $section, 'Saga ships a demo, so its made-up test game is not what it starts with');
            $this->assertNotContains('Saga Test', $section);
            $this->assertContains('<option value="traders">Traders (starts with Emberwake, a demo)</option>', $section, 'Traders ships a demo too');
            $this->assertNotContains('Traders Test', $section);
            $this->assertNotContains('<strong>Orders</strong> (running)', $section);
            $this->assertContains('<select id="family-switch" name="family"', $section);
            $this->assertContains('<option value="orders">Orders (starts with Reedmere, a demo)</option>', $section);
            $this->assertNotContains('<option value="empire"', $section, 'the running family is not offered');
            $this->assertNotContains('<optgroup', $section);
            $this->assertNotContains('value="hearthvale"', $section, 'no game is picked on this card');
            $this->assertNotContains('value="reedmere"', $section);
            $this->assertContains('name="from" value="dashboard"', $section);
            $this->assertContains("Switching starts Reedmere, the family's demo, which is not meant for a production server.", $section);

            // the Ruleset page lists the Empire games and none of another family
            $page = $this->ruleForm($http->request('GET', '/admin/ruleset')['body']);
            $this->assertContains('value="hearthvale"', $page);
            $this->assertContains('<strong>Hearthvale</strong> <span class="tag">Demo</span>', $page, 'a demo is marked in the switch list');
            $this->assertNotContains('reedmere', $page, 'a game of another family is not offered here');

            // a game of another family is refused on the Ruleset page, with a pointer to the card
            $refused = $this->submit($http, '/admin/ruleset', '/admin/ruleset', ['ruleset' => 'reedmere', 'confirm' => '1']);
            $this->assertContains('belongs to the Orders family', $refused['body']);
            $this->assertContains('Game family card', $refused['body']);
            $this->assertNull($this->stored(), 'nothing was switched');
            $this->assertNull(self::$db->fetchValue("SHOW TABLES LIKE 'ord_sides'"));

            // no family switch while a round runs
            $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);
            $running = $this->section($http->request('GET', '/admin')['body']);
            $this->assertContains('A round is running', $running);
            $this->assertNotContains('<select', $running, 'no switch is offered while a round runs');
            $refused = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'orders', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('is still running: end it first', $refused['body'], 'the refusal comes back on the dashboard');
            $this->assertNull($this->stored());
            $round = (int)self::$db->fetchValue("SELECT round_id FROM rounds WHERE status = 'active'");
            $this->submit($http, '/admin', "/admin/rounds/$round/end", []);

            // a family that is unknown, is the running one, or is posted as a game is refused
            foreach (['gladiators' => 'no game family with that key', 'empire' => 'already runs a game of the Empire family', '../..' => 'no game family with that key'] as $bad => $why) {
                $answer = $this->submit($http, '/admin', '/admin/ruleset', ['family' => $bad, 'confirm' => '1', 'from' => 'dashboard']);
                $this->assertContains($why, $answer['body'], "family '$bad' is refused");
                $this->assertContains('id="game-family"', $answer['body'], 'on the dashboard it came from');
            }
            foreach (['test', 'bare', 'orderstest', 'nosuchgame', '../..', 'Reedmere', ''] as $bad) {
                $answer = $this->submit($http, '/admin', '/admin/ruleset', ['ruleset' => $bad, 'confirm' => '1', 'from' => 'dashboard']);
                $this->assertContains('there is no ruleset package with that key', $answer['body'], "ruleset '$bad' is refused");
            }
            $this->assertNull($this->stored(), 'still the old ruleset');
            $unconfirmed = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'orders', 'from' => 'dashboard']);
            $this->assertContains('Tick the box', $unconfirmed['body']);
            $this->assertNull($this->stored());

            // into the Orders family: its starting game runs, and its tables are made
            $done = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'orders', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('The server now runs Reedmere', $done['body']);
            $this->assertSame('reedmere', $this->stored());
            $this->assertTrue(self::$db->fetchValue("SHOW TABLES LIKE 'ord_sides'") === 'ord_sides', 'the Orders tables exist');
            $section = $this->section($done['body']);
            $this->assertContains('<strong>Orders</strong> (running)', $section);
            $this->assertNotContains('<strong>Empire</strong> (running)', $section);
            $this->assertContains('<option value="empire">Empire (starts with Hearthvale, a demo)</option>', $section);
            $this->assertNotContains('<option value="orders"', $section);

            // while Orders runs its game list is just itself, and an Empire game is refused
            $page = $http->request('GET', '/admin/ruleset')['body'];
            $this->assertContains('There is no other ruleset to switch to', $page);
            $this->assertNotContains('value="hearthvale"', $page);
            $refused = $this->submit($http, '/admin/ruleset', '/admin/ruleset', ['ruleset' => 'hearthvale', 'confirm' => '1']);
            $this->assertContains('belongs to the Empire family', $refused['body']);
            $this->assertSame('reedmere', $this->stored());
            $refused = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'orders', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('already runs a game of the Orders family', $refused['body']);

            // and back to Empire, which starts with Hearthvale
            $back = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'empire', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('The server now runs Hearthvale', $back['body']);
            $this->assertSame('hearthvale', $this->stored());
            $this->assertContains('<strong>Empire</strong> (running)', $this->section($back['body']));

            // into the Saga family: it has a game now, so the server runs its demo with nothing worth a warning
            $saga = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'saga', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('The server now runs Brackenmoor', $saga['body']);
            $this->assertSame('brackenmoor', $this->stored());
            $this->assertContains('<strong>Saga</strong> (running)', $this->section($saga['body']));
            $this->assertNotContains('not a whole game yet', $saga['body']);
            $this->assertNotContains('This realm is being forged', $http->request('GET', '/')['body']);
            $this->assertTrue(self::$db->fetchValue("SHOW TABLES LIKE 'saga_characters'") === 'saga_characters', 'the Saga tables exist');

            // into the Traders family: its demo runs, with its own tables, and the home page and the admin's Universe page answer
            $traders = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'traders', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('The server now runs Emberwake', $traders['body']);
            $this->assertSame('emberwake', $this->stored());
            $this->assertContains('<strong>Traders</strong> (running)', $this->section($traders['body']));
            $this->assertNotContains('not a whole game yet', $traders['body']);
            $this->assertSame(200, $http->request('GET', '/')['status']);
            $this->assertNotContains('This realm is being forged', $http->request('GET', '/')['body']);
            $this->assertSame(200, $http->request('GET', '/admin/universe')['status']);
            $this->assertTrue(self::$db->fetchValue("SHOW TABLES LIKE 'tr_sectors'") === 'tr_sectors', 'the Traders tables exist');

            // and back again
            $home = $this->submit($http, '/admin', '/admin/ruleset', ['family' => 'empire', 'confirm' => '1', 'from' => 'dashboard']);
            $this->assertContains('The server now runs Hearthvale', $home['body']);
        } finally {
            $http->stop();
        }
    }
}
