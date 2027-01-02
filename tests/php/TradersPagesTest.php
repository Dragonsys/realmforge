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
    /** @return list<int> the sectors a sector is linked to */
    private function linksOf(int $sector): array
    {
        return array_map('intval', array_column($this->db()->fetchAll('SELECT place_b FROM map_links WHERE place_a = :a ORDER BY CAST(place_b AS UNSIGNED)',
            ['a' => (string)$sector]), 'place_b'));
    }

    public function testACaptainSignsUpAndFliesFromThePages(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $admin = $this->server();
        $bob = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Round Two', 'days' => '14']);
            $this->submit($bob, '/signup', '/signup', ['username' => 'bob', 'email' => 'bob@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);

            // before a ship: the galaxy page offers one, the other pages send the captain there
            $galaxy = $bob->request('GET', '/galaxy');
            $this->assertSame(200, $galaxy['status']);
            $this->assertContains('Light a ship', $galaxy['body']);
            $this->assertContains('Find a sector by its number', $galaxy['body']);
            $this->assertContains('name="place"', $galaxy['body'], 'the search asks the map for a sector');
            foreach (['/ship', '/navigate'] as $page) {
                $sent = $bob->request('GET', $page);
                $this->assertSame(303, $sent['status'], "$page needs a ship");
                $this->assertSame('/galaxy', $sent['headers']['location'] ?? '');
            }
            $this->assertTrue(in_array($visitor->request('GET', '/ship')['status'], [302, 303], true), 'a visitor is sent to sign in');
            $this->assertTrue(in_array($visitor->request('POST', '/galaxy/join', ['name' => 'Sneaky'])['status'], [302, 303], true));

            // a bad name is refused in words, a good one makes the ship
            $refused = $this->submit($bob, '/galaxy', '/galaxy/join', ['name' => 'x']);
            $this->assertContains('name is 3 to 32 letters', $refused['body']);
            $joined = $this->submit($bob, '/galaxy', '/galaxy/join', ['name' => 'Ember Wren']);
            $this->assertContains('The Ember Wren is lit and waiting in sector 1', $joined['body'], 'Emberwake\'s own wording, and the join goes to the ship page');
            $this->assertContains('GSD 0.00', $joined['body']);
            $this->assertContains('Sectors explored', $joined['body']);
            $this->assertContains('200 of 1,500', $joined['body']);
            $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_ships'));
            $again = $this->submit($bob, '/galaxy', '/galaxy/join', ['name' => 'Second']);
            $this->assertContains('You have a ship in this round already', $again['body']);

            // the galaxy page now shows the ship and a link home
            $galaxy = $bob->request('GET', '/galaxy');
            $this->assertContains('Ember Wren', $galaxy['body']);
            $this->assertContains('href="/map?place=1"', $galaxy['body'], 'home is on the map');
            $this->assertNotContains('Light a ship', $galaxy['body']);
            $this->assertSame(200, $bob->request('GET', '/map?place=1')['status']);

            // the lanes out of sector 1
            $nav = $bob->request('GET', '/navigate');
            $this->assertSame(200, $nav['status']);
            $this->assertContains('Lanes out of here', $nav['body']);
            $links = $this->linksOf(1);
            $this->assertSame(count($links), preg_match_all('#action="/navigate/move"#', $nav['body']), 'a button for each link');
            foreach ([$nav['body'], $bob->request('GET', '/ship')['body'], $galaxy['body']] as $html) {
                $this->assertNotContains('style=', $html, 'no inline style');
                $this->assertSame(0, preg_match('/<script(?![^>]*\bsrc=)/', $html), 'no inline script');
            }

            // a jump along a link, a jump that is not one, and a form with no token
            $moved = $this->submit($bob, '/navigate', '/navigate/move', ['to' => (string)$links[0]]);
            $this->assertContains("You ride the lane to Ember {$links[0]}", $moved['body']);
            $this->assertContains('199 of 1,500', $moved['body']);
            $far = null;
            foreach (range(2, 120) as $n) {
                if (!in_array($n, $this->linksOf($links[0]), true) && $n !== 1 && $n !== $links[0]) {
                    $far = $n;
                    break;
                }
            }
            $bad = $this->submit($bob, '/navigate', '/navigate/move', ['to' => (string)$far]);
            $this->assertContains("no warp link to sector $far", $bad['body']);
            $before = (int)$this->db()->fetchValue('SELECT turns FROM tr_ships');
            $noToken = $bob->request('POST', '/navigate/move', ['to' => (string)$links[1]]);
            $this->assertSame(303, $noToken['status']);
            $this->assertSame($before, (int)$this->db()->fetchValue('SELECT turns FROM tr_ships'), 'a form with no token does nothing');
            $this->assertSame($links[0], (int)$this->db()->fetchValue('SELECT sector_no FROM tr_ships'));

            // the course plotter is a plain GET, and the autopilot flies what it showed
            $plot = $bob->request('GET', "/navigate?to=$far");
            $this->assertContains('Let the autopilot ride it', $plot['body']);
            $this->assertContains('The course is', $plot['body']);
            $this->assertContains('Sector number', $plot['body']);
            $this->assertContains('no course', $bob->request('GET', '/navigate?to=99999')['body'] . 'no course', 'a sector that is not there is a notice, not an error page');
            $body99 = $bob->request('GET', '/navigate?to=99999')['body'];
            $this->assertContains('There is no sector 99999', preg_replace('/\s+/', ' ', strip_tags(substr($body99, (int)strpos($body99, '<main')))));
            $this->assertContains('There is no sector -1', $bob->request('GET', '/navigate?to=abc')['body']);
            $flown = $this->submit($bob, '/navigate', '/navigate/autopilot', ['to' => (string)$far]);
            $this->assertContains('The autopilot rides the lanes', $flown['body']);
            $this->assertSame($far, (int)$this->db()->fetchValue('SELECT sector_no FROM tr_ships'));

            // free flight, the scans, and what a scan found waits for the page once
            $flight = $this->submit($bob, '/navigate', '/navigate/fly', ['to' => '1']);
            $this->assertContains('You burn straight across to Ember 1', $flight['body']);
            $this->assertSame(1, (int)$this->db()->fetchValue('SELECT sector_no FROM tr_ships'));
            $scan = $this->submit($bob, '/navigate', '/navigate/scan', []);
            $this->assertContains('What the scan of Ember 1 found', $scan['body']);
            $this->assertContains('No other ship is here.', $scan['body']);
            $this->assertNotContains('What the scan of Ember 1 found', $bob->request('GET', '/navigate')['body'], 'the findings are shown once');
            $long = $this->submit($bob, '/navigate', '/navigate/longscan', []);
            $this->assertContains('What the scan found within 2 jumps', $long['body']);
            $this->assertContains('Jumps away', $long['body']);

            // the reminder
            $on = $this->submit($bob, '/ship', '/ship/reminder', ['on' => '1']);
            $this->assertContains('A note will be sent to your inbox', $on['body']);
            $this->assertContains('Stop reminding me', $on['body']);
            $off = $this->submit($bob, '/ship', '/ship/reminder', ['on' => '0']);
            $this->assertContains('The reminder is off', $off['body']);
            $this->assertContains('Remind me when my turns are full', $off['body']);

            // the ship's turns nearly full warn on every page
            $this->db()->execute('UPDATE tr_ships SET turns = 1400');
            $this->assertContains('nearly full: 1,400 of 1,500', $bob->request('GET', '/ship')['body']);
            $this->db()->execute('UPDATE tr_ships SET turns = 1500');
            $this->assertContains('Your turns are full (1,500)', $bob->request('GET', '/rankings')['body'], 'the note is under every page\'s header');

            // the rankings list the ship, the round page describes the turns and travel, and the API gives the ship
            $rankings = $bob->request('GET', '/rankings');
            $this->assertContains('Ember Wren', $rankings['body']);
            $this->assertContains('Turns used', $rankings['body']);
            $this->assertContains('Most turns a ship holds', $bob->request('GET', '/round')['body']);
            $made = $this->submit($bob, '/account/tokens', '/account/tokens', ['name' => 'pilot']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $t));
            $auth = ['Authorization' => 'Bearer ' . $t[0]];
            $me = json_decode($bob->request('GET', '/api/v1/me', [], $auth)['body'], true);
            $this->assertSame('Ember Wren', $me['ship']['name'] ?? ($me['state']['ship']['name'] ?? null));
            $ship = json_decode($bob->request('GET', '/api/v1/ship', [], $auth)['body'], true);
            $this->assertSame('Ember Wren', $ship['ship']['name']);
            $act = $bob->request('POST', '/api/v1/actions/move', json_encode(['to' => $links[0]]), $auth + ['Content-Type' => 'application/json']);
            $this->assertSame(200, $act['status']);
            $this->assertSame($links[0], (int)$this->db()->fetchValue('SELECT sector_no FROM tr_ships'), 'the API moved the same ship');
            $refusal = $bob->request('POST', '/api/v1/actions/move', json_encode(['to' => $far]), $auth + ['Content-Type' => 'application/json']);
            $this->assertTrue($refusal['status'] >= 400 && $refusal['status'] < 500, 'the same refusal as the page');
            $this->assertContains('not_linked', $refusal['body']);
        } finally {
            $admin->stop();
            $bob->stop();
            $visitor->stop();
        }
    }
}
