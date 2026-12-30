<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\RulesetAssets;
use RealmForge\Services\Migrator;

/**
 * The map over HTTP (docs/ENGINE_PLAN.md 0.5.0 part 2, batches 3 and 4, #70), on a server running the `hearthvale` ruleset, whose map is a
 * generated hex map of nine by seven places with terrain pictures and fog within four steps (a visitor sees none of it, a player
 * what is near their empire, the admin all): the Map page (an inline SVG with every position an
 * attribute, a link and a title for every place, the plain list under it, `?place=` with no script), the nav link, the API's
 * GET /api/v1/map and `me.empire.place`, and the admin's page with its regenerate button, which works before the first empire
 * and is refused after. The Content-Security-Policy is unchanged and no page has an inline style. Needs the test database server.
 */
final class MapPageTest extends TestCase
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
        $settings = DbTestCase::serverSettings() + ['database' => $name];
        $config = Config::load();
        $config['database'] = $settings + ['configured' => true];
        $result = (new Migrator(new Database($config), 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_mappage_' . bin2hex(random_bytes(4)) . '.php';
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

    /** @return array{status:int, json:mixed} */
    private function api(HttpServer $http, string $path, string $token): array
    {
        $r = $http->request('GET', '/api/v1' . $path, [], ['Authorization' => "Bearer $token"]);
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true)];
    }

    /** What every map page must be: a well-formed SVG with the places as links, no inline style, no script. */
    private function assertMapPage(string $html, string $where, bool $pictures = true, ?int $expected = null): int
    {
        $this->assertSame(1, preg_match('/(\d+) places, with\s+(\d+) on the map/', $html, $count), "$where: says how many places");
        $places = (int)$count[1];
        if ($expected !== null) {
            $this->assertSame($expected, $places, "$where: the places it shows");
        }
        $this->assertNotContains('style=', $html, "$where has no style attribute");
        $this->assertSame(0, preg_match('/<script(?![^>]*\bsrc=)/', $html), "$where has no inline script");
        $this->assertSame(1, preg_match_all('/<svg class="map-svg"[^>]* viewBox="0 0 \d+ \d+"[^>]*\s+role="group"\s+aria-label="[^"]+">/', $html), "$where: one map");
        // the drawing and the plain list each scroll inside their own box, so a phone never scrolls the whole page sideways
        $this->assertSame(1, preg_match('/<div class="map-scroll(?: map-scroll-wide)?">\s*<svg class="map-svg"/', $html), "$where: the map scrolls in its own box");
        $this->assertSame(1, preg_match('/<div class="map-places">\s*<table>\s*<thead><tr><th>/', $html), "$where: the list of places scrolls in its own box");
        $this->assertSame($places, preg_match_all('/<a href="\/map\?place=[a-z0-9_]+" class="map-cell/', $html), "$where: a link for each place");
        $this->assertSame($places, preg_match_all('/<polygon class="map-shape" fill="#[0-9a-f]{6}" points="[0-9.,\- ]+"\/>/', $html), "$where: a hexagon for each place");
        $this->assertSame($places, preg_match_all('/<title>[^<]+\([^<]+\)[^<]*<\/title>/', $html), "$where: a title for each place");
        $this->assertSame($places, preg_match_all('#<td><a href="/map\?place=[a-z0-9_]+">[^<]+</a></td>#', $html), "$where: a row of the plain list for each place");
        $this->assertSame($pictures ? $places : 0, preg_match_all('/<image href="\/ruleset\/assets\/terrain-[a-z]+\.webp\?v=[0-9a-f]{12}" x="[0-9.]+" y="[0-9.]+" width="[0-9.]+" height="[0-9.]+"/', $html), $pictures ? "$where: a terrain picture on each place" : "$where: admin pages show no pictures");
        return $places;
    }

    public function testTheMapPageTheApiAndTheAdminsPage(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);

            // no round yet: the page says so, and the link is there
            $page = $visitor->request('GET', '/map');
            $this->assertSame(200, $page['status']);
            $this->assertContains('No round is running right now, so there is no map to show.', $page['body']);
            $this->assertContains('<a href="/map"', $visitor->request('GET', '/')['body'], 'the Map link is in the bar of a ruleset with a map');
            $none = $admin->request('GET', '/admin/map');
            $this->assertSame(200, $none['status']);
            $this->assertContains('No round is running', $none['body']);
            $this->assertContains('<a href="/admin/map"', $none['body'], 'and in the admin menu');

            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Map Round', 'days' => '14']);

            // the page, for a visitor: the demo has fog, and a visitor stands nowhere, so there is nothing to see but the key
            $html = $visitor->request('GET', '/map')['body'];
            $this->assertMapPage($html, 'the Map page of a visitor', true, 0);
            $this->assertContains('You see only part of the map: what is within 4 steps of you.', $html);
            $this->assertContains('<h1>Map</h1>', $html);
            $this->assertSame(404, $visitor->request('GET', '/map?place=0_0')['status'], 'a place the visitor cannot see is not found');

            // the admin may make the map again while no empire is on it, and sees every place
            $adminPage = $admin->request('GET', '/admin/map');
            $this->assertMapPage($adminPage['body'], 'the admin\'s Map page', false, 63);
            $this->assertContains('whatever a player\'s fog of war hides from them', $adminPage['body']);
            $this->assertContains('Regenerate the map', $adminPage['body']);
            $this->assertContains('name="csrf_token"', $adminPage['body']);
            $made = $this->submit($admin, '/admin/map', '/admin/map/regenerate', []);
            $this->assertContains('The map was made again.', $made['body']);
            $this->assertMapPage($made['body'], 'the admin\'s page after regenerating', false, 63);
            $noToken = $admin->request('POST', '/admin/map/regenerate', []);
            $this->assertTrue($noToken['status'] >= 300, 'a post without the form token does nothing: ' . $noToken['status']);
            $this->assertNotContains('The map was made again.', $admin->request('GET', '/admin/map')['body'], 'and no notice follows it');
            $this->assertTrue(in_array($visitor->request('POST', '/admin/map/regenerate', [])['status'], [302, 303, 401, 403], true), 'a visitor cannot');

            // a player founds an empire: placed on the map, marked, and told where
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);
            $founded = $this->submit($ann, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'human']);
            $this->assertContains('is founded', $founded['body']);
            $mine = $ann->request('GET', '/map')['body'];
            $seen = $this->assertMapPage($mine, 'the Map page of a player');
            $this->assertTrue($seen >= 10 && $seen <= 61, "a player sees what is within four steps, $seen places");
            $this->assertContains('You see only part of the map: what is within 4 steps of you.', $mine);
            $this->assertContains('Your realm is on ', $mine);
            $this->assertContains('(yours)', $mine);
            $this->assertSame(1, preg_match_all('/<circle class="map-mark map-empire map-mine"/', $mine), 'the empire is marked in the picture');
            $this->assertContains('Annwood', $mine);
            $sees = $visitor->request('GET', '/map')['body'];
            $this->assertNotContains('Annwood', $sees, 'a visitor does not see whose it is');
            $this->assertNotContains('map-mine', $sees, 'nor anything as theirs');
            preg_match('#<a href="/map\?place=([a-z0-9_]+)"#', $mine, $first);
            $open = $ann->request('GET', '/map?place=' . $first[1]);
            $this->assertSame(200, $open['status']);
            $this->assertContains('Place details: ', $open['body']);
            $this->assertContains('Next to', $open['body']);
            $this->assertContains('<a href="/map">Close the details</a>', $open['body']);
            $this->assertSame(1, preg_match('/class="map-cell[^"]* map-selected/', $open['body']), 'and the place is marked in the picture');
            $this->assertMapPage($open['body'], 'a place\'s details', true, $seen);
            $missing = $ann->request('GET', '/map?place=nowhere');
            $this->assertSame(404, $missing['status']);
            $this->assertContains('There is no place called nowhere on the map.', $missing['body']);

            // the API
            $made = $this->submit($ann, '/account/tokens', '/account/tokens', ['name' => 'mapper']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $t));
            $me = $this->api($ann, '/me', $t[0]);
            $this->assertSame(200, $me['status']);
            $place = $me['json']['empire']['place'];
            $this->assertSame(['key', 'name', 'terrain', 'terrain_name', 'x', 'y'], array_keys($place));
            $map = $this->api($ann, '/map', $t[0]);
            $this->assertSame(200, $map['status']);
            $view = $map['json']['map'];
            $this->assertSame(['hex', 9, 7, 6], [$view['kind'], $view['width'], $view['height'], $view['neighbours']]);
            $this->assertSame($seen, count($view['places']), 'the API shows what the page shows');
            $this->assertSame($place['key'], $view['you'], 'me.empire.place and the map agree');
            $this->assertSame(['mode' => 'radius', 'radius' => 4], $view['fog']);
            $this->assertSame($seen, $view['counts']['places']);
            $this->assertSame(['meadow', 'forest', 'hills', 'marsh', 'lake'], array_keys($view['terrain']));
            $this->assertSame(null, $map['json']['place']);
            $one = $this->api($ann, '/map?place=' . $place['key'], $t[0])['json']['place'];
            $this->assertSame($place['key'], $one['place']['key']);
            $this->assertTrue(count($one['neighbours']) >= 2 && count($one['neighbours']) <= 6);
            $refused = $this->api($ann, '/map?place=nowhere', $t[0]);
            $this->assertSame(422, $refused['status'], 'a place that is not on the map is refused like any other refusal');
            $this->assertContains('no_such_place', (string)json_encode($refused['json']));
            $this->assertSame(401, $this->api($visitor, '/map', 'rf_' . str_repeat('0', 40))['status'], 'the API needs a token');
            $shown = array_column($view['places'], 'key');
            $hidden = array_values(array_diff(array_merge(...array_map(static fn(int $r): array => array_map(static fn(int $c): string => $c . '_' . $r, range(0, 8)), range(0, 6))), $shown));
            $this->assertTrue($hidden !== [], 'some place is out of sight');
            $this->assertSame(422, $this->api($ann, '/map?place=' . $hidden[0], $t[0])['status'], 'a place the fog hides is not found, as if it were not there');

            // the admin's page: an empire stands somewhere now, so the button is gone and a request is refused
            $locked = $admin->request('GET', '/admin/map')['body'];
            $this->assertNotContains('Regenerate the map', $locked);
            $this->assertContains('An empire has been founded in this round, so the map can no longer be regenerated.', $locked);
            $this->assertContains('Annwood', $locked);
            $refused = $this->submit($admin, '/admin/map', '/admin/map/regenerate', []);
            $this->assertContains('The map cannot be made again: this round has a realm already.', $refused['body']);
            $this->assertSame(1, preg_match_all('/<title>[^<]*Annwood[^<]*<\/title>/', $refused['body']), 'and the map is as it was');
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
        }
    }
}
