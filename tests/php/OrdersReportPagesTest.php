<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ApiTokens;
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
 * The turn reports and the admin's Turn page over HTTP, on a server running the `orderstest` ruleset (docs/ORDERS_PLAN.md#the-turn-report):
 * /reports and /reports/{turn} for a player (plain pages, a missing turn, a visitor sent to sign in), `GET /api/v1/reports` and
 * `/reports/{turn}` (a missing turn is `no_such_turn`), never a report of another side, and /admin/turn: the open turn, the
 * deadline moved or refused, and the progress of the sides without a word of what they ordered.
 *
 * The server reads the real clock; a test settles the first turn by moving its deadline into the past and running the turns itself.
 * Needs the test database server.
 */
final class OrdersReportPagesTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_ordersreports_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'orderstest'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
        self::$game = new Game(self::$db, OrdersFamily::ruleset(Rulesets::load('orderstest')), $config, new Clock(), new FixedRandom());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->disconnect();
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
    }

    public function setUp(): void
    {
        foreach (['ord_control', 'ord_reports', 'ord_events', 'ord_results', 'ord_side_orders', 'ord_orders', 'ord_units', 'ord_turns', 'ord_sides'] as $table) {
            self::$db?->execute("DELETE FROM $table");
        }
        self::$db?->execute('DELETE FROM rounds');
        self::$db?->execute('DELETE FROM users');
        self::$db?->execute('DELETE FROM api_tokens');
        self::$db?->execute('DELETE FROM rate_limits');
        self::$db?->execute('DELETE FROM admin_log');
        self::$round = self::$game?->rounds->start('Round 1', 10) ?? 0;
    }

    private function db(): Database
    {
        return self::$db ?? throw new \LogicException('No test database');
    }

    private function game(): Game
    {
        return self::$game ?? throw new \LogicException('No game');
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig, 'REALMFORGE_RULESET' => 'orderstest']);
        $s->start();
        return $s;
    }

    /**
     * A player with a side and an API token.
     * @return array{token:string, user:int, side:int, units:list<int>}
     */
    private function player(string $name, string $seat): array
    {
        $user = $this->game()->players->register($name, "$name@example.test", 'password-123');
        $joined = $this->game()->joiner->join(self::$round, $user, $seat, ucfirst($name) . ' Banner');
        return ['user' => $user, 'token' => (new ApiTokens($this->db(), new Clock()))->create($user, 'bot')['token'],
            'side' => $joined['side_id'], 'units' => $joined['units']];
    }

    /** A signed-in browser. */
    private function browser(string $name): HttpServer
    {
        $http = $this->server();
        $csrf = HttpServer::csrf($http->request('GET', '/login')['body']);
        $posted = $http->request('POST', '/login', ['csrf_token' => $csrf, 'login' => $name, 'password' => 'password-123']);
        $this->assertSame(303, $posted['status'], "$name signs in");
        return $http;
    }

    private function admin(): HttpServer
    {
        $http = $this->server();
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
        return $http;
    }

    /** Ann (north) writes a move for her footman, Bob (south) a hold; then turn 1 is settled. @return array{0:array<string,mixed>, 1:array<string,mixed>} */
    private function settledGame(): array
    {
        $ann = $this->player('ann', 'north');
        $bob = $this->player('bob', 'south');
        $this->game()->book->set(self::$round, $ann['side'], [new \RealmForge\Orders\OrderDraft($ann['units'][0], 'move', to: '1_0')]);
        $this->settleNow();
        return [$ann, $bob];
    }

    private function settleNow(): void
    {
        $this->db()->execute('UPDATE ord_turns SET deadline = :d WHERE round_id = :r AND status = :s', ['d' => time() - 10, 'r' => self::$round, 's' => 'open']);
        $this->assertSame(1, $this->game()->turns->run());
    }

    /** @param ?array<string,mixed> $params @return array{status:int, json:array<string,mixed>, body:string} */
    private function api(HttpServer $http, string $path, string $token): array
    {
        $r = $http->request('GET', '/api/v1' . $path, [], ['Authorization' => "Bearer $token"]);
        return ['status' => $r['status'], 'json' => (array)json_decode($r['body'], true), 'body' => $r['body']];
    }

    // ------------------------------------------------------------------ the pages

    public function testAPlayerReadsHisReportsOnPlainPages(): void
    {
        [$ann] = $this->settledGame();
        $http = $this->browser('ann');
        try {
            $list = $http->request('GET', '/reports');
            $this->assertSame(200, $list['status']);
            $this->assertContains('Turn 1', $list['body']);
            $this->assertContains('href="/reports/1"', $list['body']);
            $this->assertContains('The report for turn 1 is ready.', $list['body'], 'her own news points to it');
            $this->assertNotContains('<script', substr($list['body'], (int)strpos($list['body'], '<main')), 'no script is needed');

            $page = $http->request('GET', '/reports/1');
            $this->assertSame(200, $page['status']);
            $this->assertContains('Report of turn 1', $page['body']);
            $this->assertContains('Your units', $page['body']);
            $this->assertContains('It moved from Plain 1 to Plain 2.', $page['body']);
            $this->assertContains('You gave no order, so it held.', $page['body'], 'the units she wrote nothing for');
            $this->assertContains('Your side has', $page['body']);
            $this->assertContains('The next turn is settled on', $page['body']);
            $this->assertContains('href="/reports"', $page['body']);
            $this->assertNotContains('<script', substr($page['body'], (int)strpos($page['body'], '<main')));

            // the orders page leads to the reports
            $this->assertContains('href="/reports"', $http->request('GET', '/orders')['body']);

            $missing = $http->request('GET', '/reports/2');
            $this->assertSame(404, $missing['status']);
            $this->assertContains('has no report for that turn', $missing['body']);
            $this->assertSame(404, $http->request('GET', '/reports/abc')['status']);
            $this->assertSame(404, $http->request('GET', '/reports/0')['status']);
        } finally {
            $http->stop();
        }
        $this->assertSame([1], array_column($this->game()->reportList($ann['user']), 'turn_no'));
    }

    public function testEachPlayerSeesOnlyHisOwnSidesReport(): void
    {
        [$ann, $bob] = $this->settledGame();
        $http = $this->browser('bob');
        try {
            $page = $http->request('GET', '/reports/1')['body'];
            $this->assertContains('Report of turn 1', $page);
            $this->assertNotContains('It moved from Plain 1 to Plain 2.', $page, 'that is Ann\'s unit, and Bob\'s side saw nothing of it');
            $this->assertNotContains('Ann Banner', $http->request('GET', '/reports')['body']);
            // an address that names a side gives nothing away
            $this->assertNotContains('It moved from Plain 1', $http->request('GET', '/reports/1?side=' . $ann['side'])['body']);
        } finally {
            $http->stop();
        }
        unset($bob);
    }

    public function testAVisitorIsSentToSignInAndAPlayerWithoutASideIsToldSo(): void
    {
        $this->settledGame();
        $visitor = $this->server();
        try {
            foreach (['/reports', '/reports/1'] as $path) {
                $r = $visitor->request('GET', $path);
                $this->assertSame([303, '/login'], [$r['status'], $r['headers']['location'] ?? ''], $path);
            }
        } finally {
            $visitor->stop();
        }
        $this->game()->players->register('cat', 'cat@example.test', 'password-123');
        $cat = $this->browser('cat');
        try {
            $this->assertContains('You do not have a side in this round', $cat->request('GET', '/reports')['body']);
            $this->assertContains('You do not have a side in this round', $cat->request('GET', '/reports/1')['body']);
        } finally {
            $cat->stop();
        }
    }

    // ------------------------------------------------------------------ the API

    public function testTheApiListsAndReadsOneReport(): void
    {
        [$ann, $bob] = $this->settledGame();
        $http = $this->server();
        try {
            $list = $this->api($http, '/reports', $ann['token']);
            $this->assertSame(200, $list['status']);
            $this->assertSame([1], array_column($list['json']['reports'], 'turn_no'));
            $this->assertSame(1, $list['json']['reports'][0]['summary']['moved']);

            $one = $this->api($http, '/reports/1', $ann['token']);
            $this->assertSame(200, $one['status']);
            $this->assertSame([1, $ann['units']], [$one['json']['turn'], array_column($one['json']['orders'], 'unit')]);
            $this->assertSame('moved', $one['json']['orders'][0]['outcome']);
            foreach (['next_deadline', 'score', 'rank', 'notes', 'seen', 'summary', 'board', 'resolved_at'] as $key) {
                $this->assertTrue(array_key_exists($key, $one['json']), "the report has $key");
            }

            $bobs = $this->api($http, '/reports/1', $bob['token']);
            $this->assertSame($bob['units'], array_column($bobs['json']['orders'], 'unit'), 'each token reads its own side');
            foreach ([$list, $one] as $answer) {
                // matched as a unit id, so a timestamp that happens to hold the same digits is no false alarm
                $this->assertSame(0, preg_match('/"unit(_id)?":' . $bob['units'][0] . '\b/', $answer['body']), 'nothing of Bob\'s units in Ann\'s answers');
            }
            $this->assertNotContains('"side_id":' . $bob['side'] . ',"side":"Bob Banner","type":"footman","own":true', $one['body']);

            foreach (['/reports/2', '/reports/0', '/reports/abc'] as $path) {
                $r = $this->api($http, $path, $ann['token']);
                $this->assertSame([422, 'no_such_turn'], [$r['status'], $r['json']['error'] ?? ''], $path);
            }
            $this->assertSame(401, $this->api($http, '/reports', 'not-a-token')['status']);
        } finally {
            $http->stop();
        }
    }

    public function testTheApiGivesAPlayerWithoutASideNothing(): void
    {
        $this->settledGame();
        $cat = $this->game()->players->register('cat', 'cat@example.test', 'password-123');
        $token = (new ApiTokens($this->db(), new Clock()))->create($cat, 'bot')['token'];
        $http = $this->server();
        try {
            foreach (['/reports', '/reports/1'] as $path) {
                $r = $this->api($http, $path, $token);
                $this->assertSame([422, 'no_side'], [$r['status'], $r['json']['error'] ?? ''], $path);
            }
        } finally {
            $http->stop();
        }
    }

    // ------------------------------------------------------------------ the admin's Turn page

    public function testTheTurnPageShowsTheOpenTurnAndWhoHasNotWrittenButNoOrder(): void
    {
        $ann = $this->player('ann', 'north');
        $this->player('bob', 'south');
        $this->game()->book->set(self::$round, $ann['side'], [new \RealmForge\Orders\OrderDraft($ann['units'][0], 'move', to: '1_0')]);
        $http = $this->admin();
        try {
            $r = $http->request('GET', '/admin/turn');
            $this->assertSame(200, $r['status']);
            $this->assertContains('Turn 1 of Round 1', $r['body']);
            $this->assertContains('1 of 2 sides have written orders for this turn.', $r['body']);
            $this->assertContains('Not yet: Bob Banner.', $r['body']);
            $this->assertNotContains('Ann Banner', $r['body'], 'the side that has written is not named');
            foreach (['Move to', 'Support the', '1_0', '"revision"', 'from_place'] as $word) {
                $this->assertNotContains($word, $r['body'], "an order of Ann's: $word");
            }
            $this->assertContains('href="/admin/turn"', $http->request('GET', '/admin')['body'], 'the admin menu links to it');
            $this->assertContains('name="csrf_token"', $r['body']);
        } finally {
            $http->stop();
        }
    }

    public function testOnlyAnAdminReachesTheTurnPage(): void
    {
        $this->player('ann', 'north');
        $visitor = $this->server();
        $player = $this->browser('ann');
        try {
            foreach ([$visitor, $player] as $client) {
                $r = $client->request('GET', '/admin/turn');
                $this->assertTrue($r['status'] !== 200, 'not shown, status ' . $r['status']);
                $this->assertNotContains('Orders so far', $r['body']);
                $post = $client->request('POST', '/admin/turn/deadline', ['deadline' => gmdate('Y-m-d H:i', time() + 7200)]);
                $this->assertTrue($post['status'] !== 200);
            }
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'turn.deadline'"));
        } finally {
            $visitor->stop();
            $player->stop();
        }
    }

    public function testTheAdminMovesTheDeadlineAndItIsLogged(): void
    {
        $this->player('ann', 'north');
        $before = (int)$this->db()->fetchValue('SELECT deadline FROM ord_turns WHERE round_id = :r', ['r' => self::$round]);
        $to = gmdate('Y-m-d H:i', $before + 7200);
        $http = $this->admin();
        try {
            $csrf = HttpServer::csrf($http->request('GET', '/admin/turn')['body']);
            $posted = $http->request('POST', '/admin/turn/deadline', ['csrf_token' => $csrf, 'deadline' => $to]);
            $this->assertSame([303, '/admin/turn'], [$posted['status'], $posted['headers']['location'] ?? '']);
            $page = $http->request('GET', '/admin/turn')['body'];
            $this->assertContains("is now settled at $to UTC.", $page);
            $this->assertSame(strtotime($to . ' UTC'), (int)$this->db()->fetchValue('SELECT deadline FROM ord_turns WHERE round_id = :r', ['r' => self::$round]));
            $row = $this->db()->fetchOne("SELECT user_id, changes FROM admin_log WHERE action = 'turn.deadline'") ?? [];
            $this->assertSame('0', (string)($row['user_id'] ?? ''));
            $changes = json_decode((string)($row['changes'] ?? ''), true);
            $this->assertSame([1, ['from' => $before, 'to' => strtotime($to . ' UTC')]], [$changes['turn_no'] ?? 0, $changes['deadline'] ?? []]);
        } finally {
            $http->stop();
        }
    }

    public function testADeadlineThatIsPastBadOrWithoutATokenChangesNothing(): void
    {
        $this->player('ann', 'north');
        $before = (int)$this->db()->fetchValue('SELECT deadline FROM ord_turns WHERE round_id = :r', ['r' => self::$round]);
        $http = $this->admin();
        try {
            $csrf = HttpServer::csrf($http->request('GET', '/admin/turn')['body']);
            foreach ([[gmdate('Y-m-d H:i', time() - 3600), 'The deadline must be in the future.'], ['tomorrow noon', 'Write the deadline as year-month-day hour:minute in UTC'],
                ['2027-02-30 10:00', 'Write the deadline as'], [gmdate('Y-m-d H:i', time() + 86400 * 30), 'must come before the round ends']] as [$text, $says]) {
                $http->request('POST', '/admin/turn/deadline', ['csrf_token' => $csrf, 'deadline' => $text]);
                $this->assertContains($says, $http->request('GET', '/admin/turn')['body'], $text);
            }
            $http->request('POST', '/admin/turn/deadline', ['deadline' => gmdate('Y-m-d H:i', time() + 7200)]);   // no token
            $this->assertSame($before, (int)$this->db()->fetchValue('SELECT deadline FROM ord_turns WHERE round_id = :r', ['r' => self::$round]));
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'turn.deadline'"));
        } finally {
            $http->stop();
        }
    }
}
