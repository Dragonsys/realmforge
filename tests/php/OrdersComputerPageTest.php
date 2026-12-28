<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrdersFamily;
use RealmForge\Services\Migrator;

require_once __DIR__ . '/CombatTest.php';

/**
 * Computer players of an Orders game over HTTP (#333), on a server running the `orderstest` ruleset (two seats, north and south): the
 * admin's Computer players page lists them with the side each plays, adds one into a free seat and says so when a round has none, wakes
 * one, removes one in wording that fits sides, and the disclosure line on the front page and the Round page speaks of sides. Needs the
 * test database server.
 */
final class OrdersComputerPageTest extends TestCase
{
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
        $result = (new Migrator(self::$db, 'orderstest'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_orderscomputer_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'orderstest'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
        (new Game(self::$db, OrdersFamily::ruleset(Rulesets::load('orderstest')), $config, new Clock(), new FixedRandom()))->rounds->start('Round 1', 10);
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
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig, 'REALMFORGE_RULESET' => 'orderstest']);
        $s->start();
        return $s;
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. @param array<string,string> $fields @return array<string,mixed> */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    public function testTheAdminsPageListsAddsWakesAndRemovesComputerPlayersOfAnOrdersGame(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
            $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);

            $page = $admin->request('GET', '/admin/computer-players');
            $this->assertSame(200, $page['status']);
            $this->assertContains('<h1>Computer players</h1>', $page['body']);
            $this->assertContains('There are no computer players yet.', $page['body']);
            $this->assertContains('<a href="/admin/computer-players"', $page['body'], 'in the admin menu');
            $this->assertNotContains('played by the computer', $visitor->request('GET', '/')['body'], 'nothing to disclose yet');

            $added = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/add', ['personality' => 'raider', 'difficulty' => 'hard']);
            $this->assertContains('A computer player was added.', $added['body']);
            $this->assertContains('<td>raider</td>', $added['body']);
            $this->assertContains('(active)', $added['body'], 'the list shows the side it plays and its status');
            $this->assertSame(1, preg_match('#/admin/computer-players/(\d+)/wake#', $added['body'], $id));

            $this->assertContains('Some of the sides in this game are played by the computer.', $visitor->request('GET', '/')['body'], 'the line speaks of sides');
            $this->assertContains('played by the computer', $visitor->request('GET', '/round')['body']);

            $second = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/add', ['personality' => 'turtle', 'difficulty' => 'easy']);
            $this->assertContains('A computer player was added.', $second['body']);
            $full = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/add', ['personality' => 'builder', 'difficulty' => 'normal']);
            $this->assertNotContains('A computer player was added.', $full['body']);
            $this->assertContains('can no longer join this round', $full['body'], 'a round with no free seat turns it away as it does a person');

            $woke = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/' . $id[1] . '/wake', []);
            $this->assertSame(1, preg_match('/It (played \d+ moves?[;.]|found nothing to play|did not play|stopped)/', $woke['body']), 'a wake reports what happened');

            $gone = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/' . $id[1] . '/remove', []);
            $this->assertContains('The computer player was removed, and its side stepped out of play.', $gone['body']);
            $this->assertContains('out of play, the way a long silence does', $gone['body'], 'the page says what removing one does');
            $this->assertNotContains('abdicate', $gone['body'], 'and nothing of empires');
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }
}
