<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\GameListing;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;
use RealmForge\Version;

/**
 * The game list over HTTP (docs/GAME_LIST.md, #72), on a server running the `hearthvale` ruleset: the listing file answers 404
 * (plain, with no cookie) while the listing is off or has no description, and 200 with its headers and every field while it is
 * on; the player count, the round and the times; the admin's Game list page (form, token, refusals, Join and Leave links);
 * and the footer's "Find other games" link, there only while the game is listed. Needs the test database server.
 */
final class GameListPageTest extends TestCase
{
    private const FIELDS = ['format', 'url', 'name', 'description', 'language', 'engine', 'game', 'signup_open', 'players', 'active_players', 'round',
        'icon', 'updated_at'];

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
        $result = (new Migrator(self::$db, 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_gamelist_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'hearthvale'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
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
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    private function settings(): GameListSettings
    {
        return new GameListSettings(self::$db, new Clock());
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** Post a form from $page with its CSRF token; returns the response to the post. */
    private function post(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        return $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
    }

    /** Post a form and follow its redirect. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $posted = $this->post($http, $page, $action, $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** The listing as the list reads it, decoded; fails the test when it is not 200 JSON. @return array<string,mixed> */
    private function listing(HttpServer $http, array $headers = ['X-Forwarded-Proto' => 'https']): array
    {
        $r = $http->request('GET', GameListing::PATH, [], $headers);
        $this->assertSame(200, $r['status'], 'the listing answers');
        $data = json_decode($r['body'], true);
        $this->assertTrue(is_array($data), 'the listing is a JSON object');
        return $data;
    }

    /** The footer's text as one line. */
    private function footer(string $html): string
    {
        $this->assertSame(1, preg_match('#<footer class="site-footer">(.*?)</footer>#s', $html, $m), 'the footer');
        return trim((string)preg_replace('/\s+/', ' ', $m[1]));
    }

    public function testTheListingIsA404WithNoCookieWhileTheGameIsNotListed(): void
    {
        $http = $this->server();
        try {
            foreach ([null, ['enabled' => true, 'description' => '', 'show_players' => true, 'address' => GameListSettings::DEFAULT_ADDRESS],
                ['enabled' => false, 'description' => 'Off', 'show_players' => true, 'address' => GameListSettings::DEFAULT_ADDRESS]] as $stored) {
                self::$db->execute('DELETE FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]);
                if ($stored !== null) {
                    self::$db->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, 1)',
                        ['n' => GameListSettings::NAME, 'v' => json_encode($stored)]);
                }
                $r = $http->request('GET', GameListing::PATH);
                $this->assertSame(404, $r['status'], 'not listed: ' . json_encode($stored));
                $this->assertContains('text/plain', $r['headers']['content-type'] ?? '');
                $this->assertSame("Not found\n", $r['body'], 'it does not say why');
                $this->assertFalse(isset($r['headers']['set-cookie']), 'no cookie');
                $this->assertFalse(isset($r['headers']['location']), 'no redirect');
                $this->assertFalse(isset($r['headers']['access-control-allow-origin']));
                $this->assertNotContains('Find other games', $footer = $http->request('GET', '/')['body']);
                $this->assertNotContains('games.dragonsys.org', $footer);
            }
            $this->assertSame(404, $http->request('POST', GameListing::PATH, ['x' => '1'])['status'], 'only a read answers');
        } finally {
            $http->stop();
        }
    }

    public function testTheAdminPageIsTheAdminsAndSavesWithTheFormToken(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]);
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->assertSame(303, $visitor->request('GET', '/admin/game-list')['status'], 'signed out, the page is the admin\'s');
            $this->assertContains('/admin/login', $visitor->request('GET', '/admin/game-list')['headers']['location'] ?? '');
            $csrf = HttpServer::csrf($visitor->request('GET', '/signup')['body']);
            $this->assertSame('/admin/login', $visitor->request('POST', '/admin/game-list',
                ['csrf_token' => $csrf, 'enabled' => '1', 'description' => 'x'])['headers']['location'] ?? '');
            $this->assertFalse($this->settings()->listed(), 'a visitor saved nothing');

            $this->adminSignIn($admin);
            $form = $admin->request('GET', '/admin/game-list');
            $this->assertSame(200, $form['status']);
            $body = $form['body'];
            $this->assertContains('<h1>Game list</h1>', $body);
            $this->assertContains('<a href="/admin/game-list" aria-current="page">Game list</a>', $body, 'it is in the admin menu');
            $this->assertContains('The description and the player counts you choose to show are public.', $body);
            $this->assertContains('name="csrf_token"', $body);
            $this->assertContains('name="enabled" type="checkbox" value="1">', $body, 'off by default');
            $this->assertContains('name="show_players" type="checkbox" value="1" checked>', $body, 'the count is shown by default');
            $this->assertContains('name="show_active_players" type="checkbox" value="1" checked>', $body, 'so is the active count, with its own switch');
            $this->assertContains('placeholder="https://games.dragonsys.org"', $body);
            $this->assertContains('value="https://games.dragonsys.org"', $body);
            $this->assertNotContains('Join the game list', $body, 'nothing to join while it is off');
            $this->assertNotContains('<pre', $body, 'no listing while it is off');
            $this->assertContains('/leave?url=http%3A%2F%2F127.0.0.1%3A', $body, 'leaving is always possible');
            $this->assertNotContains('style=', $body);

            // a form with no token saves nothing
            $bad = $admin->request('POST', '/admin/game-list', ['enabled' => '1', 'description' => 'Sneaky']);
            $this->assertSame(303, $bad['status']);
            $this->assertContains('The form expired', $admin->request('GET', $bad['headers']['location'] ?? '/admin/game-list')['body']);
            $this->assertFalse($this->settings()->listed());

            // bad values: nothing is saved, the page says what is wrong and keeps what was typed
            $r = $this->post($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => '', 'address' => 'http://nope.example']);
            $this->assertSame(422, $r['status']);
            $this->assertContains('Nothing was saved.', $r['body']);
            $this->assertContains('is needed while the game is listed', $r['body']);
            $this->assertContains('must be an https:// address with no path', $r['body']);
            $this->assertContains('value="http://nope.example"', $r['body']);
            $r = $this->post($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => str_repeat('a', 501)]);
            $this->assertSame(422, $r['status']);
            $this->assertContains('must be at most 500 characters', $r['body']);
            $this->assertFalse($this->settings()->listed());
            $this->assertSame(null, $this->settings()->updatedAt(), 'nothing was stored');

            // good values
            $page = $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1',
                'description' => 'A <b>calm</b> round & "friends"', 'show_players' => '1', 'show_active_players' => '1', 'address' => '']);
            $this->assertContains('The game list settings are saved.', $page['body']);
            $this->assertContains('name="enabled" type="checkbox" value="1" checked>', $page['body']);
            $this->assertContains('A &lt;b&gt;calm&lt;/b&gt; round &amp; &quot;friends&quot;</textarea>', $page['body'], 'the form escapes');
            $this->assertTrue($this->settings()->listed());

            // the Join and Leave links carry the game's address, URL-encoded; the page shows the listing as it is published
            $this->assertSame(1, preg_match('#href="(https://games\.dragonsys\.org/join\?url=[^"]+)">Join the game list</a>#', $page['body'], $join));
            $this->assertSame(1, preg_match('#href="(https://games\.dragonsys\.org/leave\?url=[^"]+)">Leave the game list</a>#', $page['body'], $leave));
            $this->assertSame(1, preg_match('#^https://games\.dragonsys\.org/join\?url=(http%3A%2F%2F127\.0\.0\.1%3A\d+)$#', $join[1], $enc));
            $this->assertSame('https://games.dragonsys.org/leave?url=' . $enc[1], $leave[1]);
            $game = rawurldecode($enc[1]);
            $this->assertContains('<code>' . $game . '</code>', $page['body'], 'the page names the address it gives');
            $this->assertContains('The list reads <code>https</code> addresses only.', $page['body'], 'a plain-HTTP test address is flagged');
            $this->assertContains('<h2>The listing as it is published</h2>', $page['body']);
            $this->assertContains('&quot;description&quot;: &quot;A &lt;b&gt;calm&lt;/b&gt; round &amp; \\&quot;friends\\&quot;&quot;', $page['body'],
                'pretty-printed and escaped');
            $this->assertContains('&quot;url&quot;: &quot;' . $game . '&quot;', $page['body']);
            $this->assertNotContains('style=', $page['body']);
            $this->assertContains('/.well-known/game-listing.json', $page['body']);
            $csp = $admin->request('GET', '/admin/game-list')['headers']['content-security-policy'] ?? '';
            $this->assertSame("default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'self'", $csp,
                'the page needs no new Content-Security-Policy source');

            // another list's address: used by the links and the footer, with no closing slash
            $page = $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'Test list',
                'show_players' => '1', 'show_active_players' => '1', 'address' => 'https://test-list.example.org:8443/']);
            $this->assertContains('href="https://test-list.example.org:8443/join?url=http%3A%2F%2F127.0.0.1%3A', $page['body']);
            $this->assertContains('href="https://test-list.example.org:8443/leave?url=', $page['body']);
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }

    public function testTheListingHasEveryFieldWhileTheGameIsListed(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]);
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'A calm round. See https://example.org/a & "b" é',
                'show_players' => '1', 'show_active_players' => '1', 'address' => '']);

            // no round yet: no `round`, nobody in the game, sign-up closed
            $r = $visitor->request('GET', GameListing::PATH, [], ['X-Forwarded-Proto' => 'https']);
            $this->assertSame(200, $r['status']);
            $none = json_decode($r['body'], true);
            $this->assertFalse(array_key_exists('round', $none), 'no round');
            $this->assertSame(0, $none['players']);
            $this->assertSame(0, $none['active_players'], 'nobody is active with no round');
            $this->assertFalse($none['signup_open']);

            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Listed Round', 'days' => '14']);
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);
            $this->submit($ann, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'human']);

            $r = $visitor->request('GET', GameListing::PATH, [], ['X-Forwarded-Proto' => 'https']);
            $this->assertSame(200, $r['status']);
            $this->assertSame('application/json; charset=utf-8', $r['headers']['content-type'] ?? '');
            $this->assertSame('*', $r['headers']['access-control-allow-origin'] ?? '');
            $this->assertSame('public, max-age=300', $r['headers']['cache-control'] ?? '');
            $this->assertFalse(isset($r['headers']['set-cookie']), 'no session, no cookie');
            $this->assertFalse(isset($r['headers']['location']), 'no redirect');
            $this->assertNotContains('\\/', $r['body'], 'slashes are not escaped');
            $this->assertNotContains('\\u', $r['body'], 'text is UTF-8, not escaped');
            $this->assertContains('é', $r['body']);
            $this->assertTrue(strlen($r['body']) < 16384, 'under 16 KB');
            $data = json_decode($r['body'], true);

            $this->assertSame(self::FIELDS, array_keys($data), 'the fields, in the spec\'s order');
            $this->assertSame(1, $data['format']);
            $this->assertSame(1, preg_match('#^https://127\.0\.0\.1:\d+$#', $data['url']), 'a proxy that says https gives an https address, no closing slash');
            $this->assertSame('Hearthvale', $data['name']);
            $this->assertSame('A calm round. See https://example.org/a & "b" é', $data['description']);
            $this->assertSame('en', $data['language']);
            $this->assertSame(['key' => 'realmforge', 'name' => 'RealmForge', 'version' => (string)preg_replace('/-.*$/', '', Version::VERSION)],
                $data['engine']);
            $this->assertSame(1, preg_match('/^\d+\.\d+\.\d+$/', $data['engine']['version']), 'MAJOR.MINOR.PATCH');
            $this->assertSame('hearthvale', $data['game']['key']);
            $this->assertSame('Hearthvale', $data['game']['name']);
            $this->assertSame('empire', $data['game']['family']);
            $this->assertTrue($data['signup_open']);
            $this->assertSame(1, $data['players']);
            $this->assertSame(1, $data['active_players'], 'a new empire counts from the day it was founded');
            $this->assertSame(['name', 'starts_at', 'ends_at'], array_keys($data['round']));
            $this->assertSame('Listed Round', $data['round']['name']);
            $this->assertSame(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['round']['starts_at']), 'UTC with a Z');
            $this->assertSame(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['round']['ends_at']));
            $this->assertTrue(strtotime($data['round']['ends_at']) > strtotime($data['round']['starts_at']), 'it ends after it starts');
            $this->assertSame(0, strpos($data['icon'], $data['url'] . '/ruleset/assets/favicon.png?v='), 'the ruleset\'s favicon, in full');
            $this->assertSame(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['updated_at']));
            $this->assertTrue(abs(strtotime($data['updated_at']) - time()) < 120, 'the settings were just saved');

            // active players: the empire's last turn within 7 days counts, an older one does not, and never more than the players
            foreach ([[time() - 6 * 86400, 1], [time() - 8 * 86400, 0], [null, 0]] as [$lastTurn, $active]) {
                self::$db->execute('UPDATE empires SET last_turn_at = :t, created_at = :c', ['t' => $lastTurn, 'c' => time() - 9 * 86400]);
                $counts = $this->listing($visitor);
                $this->assertSame(1, $counts['players'], 'a stale empire is still a player');
                $this->assertSame($active, $counts['active_players'], 'last turn ' . ($lastTurn === null ? 'never (founded 9 days ago)' : (int)((time() - $lastTurn) / 86400) . ' days ago'));
                $this->assertTrue($counts['active_players'] <= $counts['players']);
            }
            self::$db->execute('UPDATE empires SET created_at = :c, last_turn_at = NULL', ['c' => time() - 3 * 86400]);
            $this->assertSame(1, $this->listing($visitor)['active_players'], 'an empire that never spent a turn counts from its founding');

            // with a plain-HTTP request the address says http (the list refuses it, the engine does not guess)
            $this->assertSame(1, preg_match('#^http://127\.0\.0\.1:\d+$#', $this->listing($visitor, [])['url']));

            // each count has its own switch: a hidden count stays a field, with null, and the other is sent on its own
            $combos = [[true, true, 1, 1], [true, false, 1, null], [false, true, null, 1], [false, false, null, null]];
            foreach ($combos as [$players, $active, $expectPlayers, $expectActive]) {
                $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'A calm round.', 'address' => '']
                    + ($players ? ['show_players' => '1'] : []) + ($active ? ['show_active_players' => '1'] : []));
                $data = $this->listing($visitor);
                $label = ($players ? 'players' : '-') . ' / ' . ($active ? 'active' : '-');
                $this->assertSame(self::FIELDS, array_keys($data), "the fields stay: $label");
                $this->assertSame($expectPlayers, $data['players'], "the player count: $label");
                $this->assertSame($expectActive, $data['active_players'], "the active player count: $label");
                $this->assertSame('A calm round.', $data['description'], 'a change shows at once');
            }
            // the page keeps each switch as it was saved
            $form = $admin->request('GET', '/admin/game-list')['body'];
            $this->assertContains('name="show_players" type="checkbox" value="1">', $form);
            $this->assertContains('name="show_active_players" type="checkbox" value="1">', $form);

            // a setting saved before each count had a switch has one `show_players` for both: it carries over as it was
            foreach ([['true', 1, 1], ['false', null, null]] as [$old, $expectPlayers, $expectActive]) {
                self::$db->execute('DELETE FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]);
                self::$db->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t)', ['n' => GameListSettings::NAME,
                    'v' => '{"enabled":true,"description":"Old","show_players":' . $old . ',"address":"https://games.dragonsys.org"}', 't' => time()]);
                $data = $this->listing($visitor);
                $this->assertSame($expectPlayers, $data['players'], "an old show_players of $old: the player count");
                $this->assertSame($expectActive, $data['active_players'], "an old show_players of $old: the active player count");
            }

            // when both are sent, the active players are never more than the players
            self::$db->execute('UPDATE empires SET last_turn_at = :t', ['t' => time()]);
            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'A calm round.', 'address' => '',
                'show_players' => '1', 'show_active_players' => '1']);
            $both = $this->listing($visitor);
            $this->assertTrue($both['active_players'] <= $both['players'], 'active is at most the players');
            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'A calm round.', 'address' => '']);

            // 500 characters of 3-byte text still fit in 16 KB
            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => str_repeat('€', 500), 'address' => '']);
            $big = $visitor->request('GET', GameListing::PATH);
            $this->assertSame(200, $big['status']);
            $this->assertTrue(strlen($big['body']) < 16384, 'the longest description fits');

            // turn it off: the file is gone again
            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['description' => 'A calm round.']);
            $this->assertSame(404, $visitor->request('GET', GameListing::PATH)['status']);
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
        }
    }

    public function testTheFooterLinksToTheListOnlyWhileTheGameIsListed(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]);
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->assertSame('RealmForge ' . Version::VERSION . ' | © ' . gmdate('Y') . ' | Source code (CC BY-NC-SA 4.0) | Privacy',
                trim(strip_tags($this->footer($visitor->request('GET', '/')['body']))), 'the footer as it was');

            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'Hello']);
            foreach (['/', '/privacy', '/rankings', '/nothing-here'] as $path) {
                $line = $this->footer($visitor->request('GET', $path)['body']);
                $this->assertContains('</span> <a href="https://games.dragonsys.org/realmforge" rel="noopener noreferrer">Find other games</a>', $line,
                    "the link is on $path");
                $this->assertSame(1, preg_match('#<a href="/privacy">Privacy</a> <span class="bar" aria-hidden="true">\|</span> <a href="https://games\.dragonsys\.org/realmforge"#', $line),
                    'it comes right after Privacy');
            }
            $this->assertContains('>Find other games</a>', $admin->request('GET', '/admin')['body'], 'the admin pages have the footer too');

            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['enabled' => '1', 'description' => 'Hello',
                'address' => 'https://lists.example.org']);
            $this->assertContains('<a href="https://lists.example.org/realmforge"', $this->footer($visitor->request('GET', '/')['body']));

            $this->submit($admin, '/admin/game-list', '/admin/game-list', ['description' => 'Hello']);
            $this->assertNotContains('Find other games', $this->footer($visitor->request('GET', '/')['body']));
            $this->assertNotContains('Find other games', $admin->request('GET', '/admin')['body']);
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }
}
