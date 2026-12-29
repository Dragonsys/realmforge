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
 * An Orders game over HTTP, on a server running the `orderstest` ruleset (docs/ORDERS_PLAN.md): the core's pages (home, rankings,
 * news, round, map, Hall of Fame) answer for a game of another family, the player's page shows the open turn and the side, and the
 * core's own links to /empire land on it. Needs the test database server.
 */
final class OrdersPagesTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
    private static string $localConfig = '';
    private static int $round = 0;
    private static ?Game $game = null;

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
        self::$localConfig = sys_get_temp_dir() . '/rf_orderspage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'orderstest'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
        self::$game = new Game(self::$db, OrdersFamily::ruleset(Rulesets::load('orderstest')), $config, new Clock(), new FixedRandom());
        self::$round = self::$game->rounds->start('Round 1', 10);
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

    private function signUp(HttpServer $http, string $name): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/signup')['body']);
        $posted = $http->request('POST', '/signup', ['csrf_token' => $csrf, 'username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->assertSame(303, $posted['status'], 'signing up redirects');
    }

    public function testTheCorePagesAnswerForAnOrdersGame(): void
    {
        $http = $this->server();
        try {
            foreach (['/', '/rankings', '/news', '/round', '/map', '/hall-of-fame'] as $path) {
                $r = $http->request('GET', $path);
                $this->assertSame(200, $r['status'], "GET $path: " . substr(strip_tags($r['body']), 0, 200));
            }
            $round = $http->request('GET', '/round')['body'];
            $this->assertContains('Turns are settled at', $round);
            $this->assertContains('20:00 UTC', $round);
            $this->assertContains('1 day', $round);
        } finally {
            $http->stop();
        }
    }

    public function testAVisitorIsSentToSignIn(): void
    {
        $http = $this->server();
        try {
            $r = $http->request('GET', '/orders');
            $this->assertSame([303, '/login'], [$r['status'], $r['headers']['location'] ?? '']);
        } finally {
            $http->stop();
        }
    }

    public function testThePlayersPageShowsTheOpenTurnAndTheSide(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $page = $http->request('GET', '/orders');
            $this->assertSame(200, $page['status']);
            $this->assertContains('Turn 1 is open.', $page['body']);
            $this->assertContains('UTC, and every order is carried out at the same moment', $page['body']);
            $this->assertContains('do not have a side in this round', $page['body']);

            $user = (int)self::$db?->fetchValue("SELECT user_id FROM users WHERE username = 'ann'");
            self::$db?->execute("INSERT INTO ord_sides (round_id, user_id, seat, name, joined_at, state) VALUES (:r, :u, 'north', 'Northern', 0, '{}')", ['r' => self::$round, 'u' => $user]);
            $side = (int)self::$db?->lastInsertId();
            self::$db?->execute("INSERT INTO ord_units (round_id, side_id, type, created_turn, state) VALUES (:r, :s, 'footman', 1, '{}')", ['r' => self::$round, 's' => $side]);
            self::$game?->map->put(self::$round, 'unit', (int)self::$db?->lastInsertId(), '0_0', ['kind' => 'side', 'ref' => $side]);
            $page = $http->request('GET', '/orders');
            $this->assertContains('You lead Northern', $page['body']);
            $this->assertContains('Units on the map: 1', $page['body']);

            $mine = $http->request('GET', '/empire');
            $this->assertSame([301, '/orders'], [$mine['status'], $mine['headers']['location'] ?? ''], 'the core\'s own links to /empire land on the Orders page');
            $home = $http->request('GET', '/')['body'];
            $this->assertContains('href="/orders"', $home);
            $this->assertNotContains('My empire', $home, 'the bar\'s own link to the empire page is replaced by the Orders one');
        } finally {
            $http->stop();
        }
    }

    public function testTheCorePagesCallAPlayersSideBySideNotEmpire(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'bea');
            $user = (int)self::$db?->fetchValue("SELECT user_id FROM users WHERE username = 'bea'");
            self::$db?->execute("INSERT INTO ord_sides (round_id, user_id, seat, name, joined_at, state) VALUES (:r, :u, 'south', 'Southern', 0, '{}')", ['r' => self::$round, 'u' => $user]);
            $home = $http->request('GET', '/')['body'];
            $this->assertContains('Go to your side', $home, 'the front page button names the ruleset\'s side term');
            $this->assertNotContains('Go to your empire', $home);
            $this->assertContains('Top sides', $home);
            $this->assertNotContains('Top empires', $home);
            $rankings = $http->request('GET', '/rankings')['body'];
            $this->assertContains('<th>Side</th>', $rankings, 'the first column of the Rankings table');
            $this->assertNotContains('<th>Empire</th>', $rankings);
        } finally {
            $http->stop();
        }
    }

    public function testTheAdminsRoundBoxSpeaksOfSidesAndWhatAnOrdersRoundClears(): void
    {
        $http = $this->server();
        try {
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $dash = $http->request('GET', '/admin')['body'];
            $this->assertContains('Every side of the round goes, with its units, orders and reports, and so does the map', $dash);
            $this->assertNotContains('clears every empire', $dash);
            $map = $http->request('GET', '/admin/map')['body'];
            $this->assertNotContains('empire has been founded', $map, 'the Map page names no empire');
            $this->assertContains('side has been founded in this round', $map);
            $this->assertNotContains('Players with an empire', $http->request('GET', '/admin/navigation')['body']);
        } finally {
            $http->stop();
        }
    }

    /** Runs last: it ends the round the other tests share. */
    public function testAnEndedOrdersRoundIsListedInTheSidesWords(): void
    {
        self::$game?->rounds->end(self::$round);
        $http = $this->server();
        try {
            $fame = $http->request('GET', '/hall-of-fame');
            $this->assertSame(200, $fame['status']);
            $this->assertContains('<h3>Top sides</h3>', $fame['body']);
            $this->assertContains('<th class="num">Score</th>', $fame['body']);
            $this->assertNotContains('Top empires', $fame['body']);
            $past = $http->request('GET', '/hall-of-fame/' . self::$round);
            $this->assertSame(200, $past['status']);
            $this->assertContains('<th>Side</th>', $past['body'], 'the final standings name the side');
            $this->assertNotContains('<th>Empire</th>', $past['body']);
            $this->assertNotContains('<th class="num">Land</th>', $past['body'], 'an Orders round has no land');
        } finally {
            $http->stop();
        }
    }
}
