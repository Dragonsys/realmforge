<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * A server running the Traders family's demo, `emberwake` (docs/TRADERS_PLAN.md, phase 2 part 1): the home page, rankings, news and Round
 * page answer with no ships, the galaxy map shows the whole universe with every sector's zone as a class (no inline style) and the
 * API serves it, the galaxy page is for signed-in players, and the admin's Universe page makes the universe again, writes the admin
 * log and refuses once a ship stands in it. Needs the test database server.
 */
final class TradersPagesTest extends TestCase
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
        $result = (new Migrator(self::$db, 'emberwake'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_traderspage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'emberwake'],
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

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    private function db(): Database
    {
        return self::$db ?? throw new \LogicException('No test database');
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. */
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

    public function testTheWholeGameRunsWithoutShips(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);

            // before a round: every page answers, and says so
            foreach (['/', '/rankings', '/news', '/round', '/hall-of-fame', '/map'] as $path) {
                $this->assertSame(200, $visitor->request('GET', $path)['status'], "$path answers with no round");
            }
            $this->assertContains('No round is running', $visitor->request('GET', '/map')['body']);
            $none = $admin->request('GET', '/admin/universe');
            $this->assertSame(200, $none['status']);
            $this->assertContains('No round is running, so there is no universe.', $none['body']);

            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Round One', 'days' => '14']);

            // the pages of a round with no ships
            $home = $visitor->request('GET', '/');
            $this->assertSame(200, $home['status']);
            $this->assertContains('Emberwake', $home['body']);
            $this->assertSame(200, $visitor->request('GET', '/rankings')['status']);
            $round = $visitor->request('GET', '/round');
            $this->assertSame(200, $round['status']);
            $this->assertContains('The universe', $round['body']);
            $this->assertContains('Sectors', $round['body']);
            $this->assertContains('120', $round['body']);
            $this->assertContains('<a href="/map"', $home['body'], 'the bar links to the map');

            // the map: every sector, with its zone as a class and no inline style
            $page = $visitor->request('GET', '/map');
            $html = $page['body'];
            $this->assertSame(200, $page['status']);
            $this->assertNotContains('style=', $html, 'no inline style');
            $this->assertSame(0, preg_match('/<script(?![^>]*\bsrc=)/', $html), 'no inline script');
            $this->assertSame(120, preg_match_all('/<a href="\/map\?place=\d+" class="map-cell map-terrain-[a-z_]+/', $html), 'a link for each of 120 sectors');
            $this->assertContains('map-terrain-concord', $html);
            $this->assertContains('map-terrain-free_port', $html);
            $this->assertContains('map-terrain-conflict', $html);
            $this->assertContains('Concord Space', $html, 'the zone names come from the ruleset');
            $this->assertSame(1, preg_match('/(\d+) places, with\s+(\d+) on the map/', $html, $count));
            $this->assertSame('120', $count[1]);
            $links = (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_links WHERE place_a < place_b', []);
            $this->assertSame($links, preg_match_all('/<line class="map-link"/', $html), 'a line for each warp link');
            $one = $visitor->request('GET', '/map?place=1');
            $this->assertSame(200, $one['status']);
            $this->assertContains('Ember 1', $one['body'], 'sectors are named by the ruleset\'s template');

            // the galaxy page is for signed-in players
            $this->assertTrue(in_array($visitor->request('GET', '/galaxy')['status'], [302, 303], true), 'a visitor is sent to sign in');
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);
            $galaxy = $ann->request('GET', '/galaxy');
            $this->assertSame(200, $galaxy['status']);
            $this->assertContains('120 sectors', $galaxy['body']);
            $this->assertContains('Free-port zone', $galaxy['body']);
            $this->assertContains('Open the galaxy map', $galaxy['body']);
            $empire = $ann->request('GET', '/empire');
            $this->assertSame(301, $empire['status'], 'the core\'s /empire link is sent on');
            $this->assertSame('/galaxy', $empire['headers']['location'] ?? '', 'to the galaxy page');

            // the API serves the same universe
            $made = $this->submit($ann, '/account/tokens', '/account/tokens', ['name' => 'mapper']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $t));
            $api = $ann->request('GET', '/api/v1/map', [], ['Authorization' => 'Bearer ' . $t[0]]);
            $this->assertSame(200, $api['status']);
            $json = json_decode($api['body'], true);
            $this->assertSame('graph', $json['map']['kind']);
            $this->assertSame(120, count($json['map']['places']));
            $this->assertTrue(count($json['map']['links']) === $links || count($json['map']['links']) === $links * 2, 'the API lists the links');
            $this->assertSame(['open', 'concord', 'free_port', 'conflict'], array_keys($json['map']['terrain']));

            // the admin's Universe page
            $page = $admin->request('GET', '/admin/universe');
            $this->assertSame(200, $page['status']);
            $this->assertContains('<h1>Universe</h1>', $page['body']);
            $this->assertContains('120', $page['body']);
            $this->assertContains('Make the universe again', $page['body']);
            $this->assertContains('<a href="/admin/universe"', $admin->request('GET', '/admin')['body'], 'the admin menu links to it');
            $before = $this->db()->fetchValue("SELECT GROUP_CONCAT(place_a, '-', place_b ORDER BY place_a, place_b SEPARATOR ',') FROM map_links");
            $again = $this->submit($admin, '/admin/universe', '/admin/universe/regenerate', []);
            $this->assertContains('The universe was made again: 120 sectors', $again['body']);
            $after = $this->db()->fetchValue("SELECT GROUP_CONCAT(place_a, '-', place_b ORDER BY place_a, place_b SEPARATOR ',') FROM map_links");
            $this->assertTrue($before !== $after, 'the links are new');
            $log = $this->db()->fetchAll("SELECT action, user_id, changes FROM admin_log WHERE action = 'universe.regenerate'");
            $this->assertSame(1, count($log), 'making it again is in the admin log');
            $this->assertSame(0, (int)$log[0]['user_id']);
            $this->assertContains('"sectors":{"from":120,"to":120}', $log[0]['changes']);
            $noToken = $admin->request('POST', '/admin/universe/regenerate', []);
            $this->assertTrue($noToken['status'] >= 300, 'a post without the form token does nothing');
            $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'universe.regenerate'"), 'and writes nothing');
            $this->assertTrue(in_array($visitor->request('POST', '/admin/universe/regenerate', [])['status'], [302, 303, 401, 403], true), 'a visitor cannot');

            // the core's own map page writes the log too
            $this->submit($admin, '/admin/map', '/admin/map/regenerate', []);
            $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'map.regenerate'"));

            // a round that lost its universe: the page offers to make it, and making it is logged
            $round = (int)$this->db()->fetchValue('SELECT round_id FROM rounds ORDER BY round_id DESC LIMIT 1');
            $this->db()->execute('DELETE FROM maps WHERE round_id = :r', ['r' => $round]);
            $this->db()->execute('DELETE FROM tr_sectors WHERE round_id = :r', ['r' => $round]);
            $this->assertContains('Make the universe', $admin->request('GET', '/admin/universe')['body']);
            $this->assertContains('The universe was made: 120 sectors', $this->submit($admin, '/admin/universe', '/admin/universe/create', [])['body']);
            $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'universe.create'"));
            $this->assertContains('has a universe already', $this->submit($admin, '/admin/universe', '/admin/universe/create', [])['body']);

            // a ship in the universe locks it
            $this->db()->execute("INSERT INTO map_occupants (round_id, kind, ref_id, place_key, placed_at) VALUES (:r, 'empire', 1, '1', 0)", ['r' => $round]);
            $locked = $admin->request('GET', '/admin/universe');
            $this->assertNotContains('Make the universe again', $locked['body']);
            $this->assertContains('can no longer be made again', $locked['body']);
            $refused = $this->submit($admin, '/admin/universe', '/admin/universe/regenerate', []);
            $this->assertContains('cannot be made again', $refused['body']);
            $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM admin_log WHERE action = 'universe.regenerate'"), 'a refusal is not logged as a change');
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
        }
    }
}
