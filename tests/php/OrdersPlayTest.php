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
 * Playing an Orders game over HTTP, on a server running the `orderstest` ruleset (docs/ORDERS_PLAN.md): joining and writing orders
 * from the plain forms of /orders and through the JSON API, every refusal reaching the player in words, and sealing: what a side
 * wrote for the open turn is shown to that side's player and to no one else, on any page, in any API answer or in the admin panel.
 *
 * The server reads the real clock, so the round starts now and its first turn is open for twelve hours (orders close five minutes
 * before). Needs the test database server.
 */
final class OrdersPlayTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
    private static string $localConfig = '';
    private static int $round = 0;
    private static ?Game $game = null;
    private static int $names = 0;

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
        self::$localConfig = sys_get_temp_dir() . '/rf_ordersplay_' . bin2hex(random_bytes(4)) . '.php';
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
        self::$db?->execute('DELETE FROM rounds');
        self::$db?->execute('DELETE FROM users');
        self::$db?->execute('DELETE FROM api_tokens');
        self::$db?->execute('DELETE FROM rate_limits');
        self::$round = self::$game?->rounds->start('Round 1', 10) ?? 0;
    }

    private function db(): Database
    {
        return self::$db ?? throw new \LogicException('No test database');
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig, 'REALMFORGE_RULESET' => 'orderstest']);
        $s->start();
        return $s;
    }

    // ------------------------------------------------------------------ helpers: pages

    private function signUp(HttpServer $http, string $name): int
    {
        $csrf = HttpServer::csrf($http->request('GET', '/signup')['body']);
        $posted = $http->request('POST', '/signup', ['csrf_token' => $csrf, 'username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->assertSame(303, $posted['status'], 'signing up redirects');
        return (int)$this->db()->fetchValue('SELECT user_id FROM users WHERE username = :n', ['n' => $name]);
    }

    /** Post a form the way the page's own form does and return the page it leads to. @param array<string,mixed> $fields */
    private function post(HttpServer $http, string $path, array $fields): string
    {
        $csrf = HttpServer::csrf($http->request('GET', '/orders')['body']);
        $posted = $http->request('POST', $path, $fields + ['csrf_token' => $csrf]);
        $this->assertSame([303, '/orders'], [$posted['status'], $posted['headers']['location'] ?? ''], "POST $path");
        return $http->request('GET', '/orders')['body'];
    }

    private function joinSeat(HttpServer $http, string $seat, string $name): string
    {
        return $this->post($http, '/orders/join', ['seat' => $seat, 'name' => $name]);
    }

    /** @return list<int> the unit ids of the side with this name, lowest first */
    private function units(string $side): array
    {
        return array_map('intval', array_column($this->db()->fetchAll('SELECT u.unit_id FROM ord_units u JOIN ord_sides s ON s.side_id = u.side_id
            WHERE s.name = :n ORDER BY u.unit_id', ['n' => $side]), 'unit_id'));
    }

    /** @return array<string,mixed> */
    private function stored(int $unit): array
    {
        return $this->db()->fetchOne('SELECT * FROM ord_orders WHERE unit_id = :u', ['u' => $unit]) ?? [];
    }

    // ------------------------------------------------------------------ helpers: the API

    /** @return array{token:string, user:int} */
    private function player(HttpServer $http, string $name): array
    {
        $user = self::$game?->players->register($name, "$name@example.test", 'password-123') ?? 0;
        return ['user' => $user, 'token' => (new ApiTokens($this->db(), new Clock()))->create($user, 'bot')['token']];
    }

    /**
     * @param ?array<string,mixed> $params
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,string>, json:array<string,mixed>, body:string}
     */
    private function api(HttpServer $http, string $method, string $path, string $token, ?array $params = null, array $headers = []): array
    {
        $r = $http->request($method, '/api/v1' . $path, $params === null ? [] : (string)json_encode($params), ['Authorization' => "Bearer $token"] + $headers);
        return ['status' => $r['status'], 'headers' => $r['headers'], 'json' => (array)json_decode($r['body'], true), 'body' => $r['body']];
    }

    // ------------------------------------------------------------------ the order page

    public function testAPlayerJoinsAndWritesOrdersFromPlainForms(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $page = $http->request('GET', '/orders')['body'];
            $this->assertContains('do not have a side in this round', $page);
            $this->assertContains('name="seat" value="north"', $page);
            $this->assertContains('name="seat" value="south"', $page);
            $this->assertNotContains('name="type"', $page, 'no order forms before there is a side');

            $page = $this->joinSeat($http, 'north', 'Ann Banner');
            $this->assertContains('You have joined the round as Ann Banner.', $page);
            $this->assertContains('You lead Ann Banner. Units on the map: 2.', $page);
            $this->assertContains('0 of 2 units have an order', $page);
            [$footman, $tower] = $this->units('Ann Banner');
            $this->assertContains('name="unit" value="' . $footman . '"', $page);

            // the footman may hold, move or support; the plain form lists the places it may reach and nothing else
            $this->assertContains('<option value="move"', $page);
            $this->assertContains('<option value="support_hold"', $page);
            $this->assertContains('<option value="support_move"', $page);
            $this->assertContains('<option value="1_0"', $page);
            $this->assertContains('<option value="0_1"', $page);
            $forms = substr($page, (int)strpos($page, 'name="unit" value="'));
            $near = substr($forms, (int)strpos($forms, 'name="place"'));
            $this->assertNotContains('<option value="2_1"', substr($near, 0, (int)strpos($near, '</select>')), 'a place two steps away is not on offer in the unit\'s place list (the lists of the side\'s own orders and of an order that may name any place have them all)');
            $this->assertContains('<option value="2_0"', $page, 'a hill the footman may enter, as the place the supported unit starts from');
            // each unit has its own form, and the retreat choices come with a ruleset whose units fall back
            $this->assertContains('name="retreat[]"', $page);
            $this->assertNotContains('<script', substr($page, (int)strpos($page, 'name="type"')), 'the forms need no script');
            // each type lists the fields it reads, for the page's script to show and hide; every field is in the page for a browser with no script
            $this->assertContains('<option value="hold" data-fields="fallback" selected>', $page);
            $this->assertContains('<option value="move" data-fields="place fallback" >', $page);
            $this->assertContains('<option value="support_hold" data-fields="place fallback" >', $page);
            $this->assertContains('<option value="support_move" data-fields="place from fallback" >', $page);
            foreach (['place', 'from', 'fallback'] as $name) {
                $this->assertContains('<div class="order-field" data-field="' . $name . '">', $page);
            }
            $this->assertNotContains('required', $forms, 'a field the script hides is never required');

            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'move', 'place' => '1_0']);
            $this->assertContains('Order saved.', $page);
            $this->assertContains('Move to', $page);
            $this->assertContains('1 of 2 units has an order', $page);
            $row = $this->stored($footman);
            $this->assertSame(['move', '1_0', null, '1'], [$row['type'], $row['place'], $row['from_place'], (string)$row['revision']]);

            $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'move', 'place' => '1_0']);
            $this->assertSame('1', (string)$this->stored($footman)['revision'], 'saving the same order again changes nothing');

            $page = $this->post($http, '/orders/order', ['unit' => $tower, 'type' => 'hold']);
            $this->assertContains('2 of 2 units have an order', $page);

            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'support_move', 'place' => '1_0', 'from' => '2_0', 'retreat' => ['0_1']]);
            $this->assertContains('Support the move from', $page);
            $this->assertContains('fall back to', $page);
            $row = $this->stored($footman);
            $this->assertSame(['support', '1_0', '2_0', '["0_1"]', '2'], [$row['type'], $row['place'], $row['from_place'], $row['retreat'], (string)$row['revision']]);

            $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'support_hold', 'place' => '0_1']);
            $row = $this->stored($footman);
            $this->assertSame(['support', '0_1', null], [$row['type'], $row['place'], $row['from_place']]);

            // a refusal is told in words and saves nothing
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'move', 'place' => '2_1']);
            $this->assertContains('Plain 7 is not next to the unit.', $page);   // the place by its name, as the map shows it
            $this->assertSame('support', $this->stored($footman)['type']);
            $page = $this->post($http, '/orders/order', ['unit' => $tower, 'type' => 'move', 'place' => '3_0']);
            $this->assertContains('This kind of unit does not move.', $page);
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'move']);
            $this->assertContains('That is not an order this game understands.', $page);
            $page = $this->post($http, '/orders/order', ['unit' => 999999, 'type' => 'hold']);
            $this->assertContains('That is not one of your units.', $page);

            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'do' => 'clear']);
            $this->assertContains('Order taken back.', $page);
            $this->assertSame([], $this->stored($footman));
            $this->assertContains('None yet, so it holds.', $page);

            $page = $this->post($http, '/orders/rename', ['unit' => $footman, 'name' => 'Old Guard']);
            $this->assertContains('The unit has been renamed.', $page);
            $this->assertContains('<h2>Old Guard</h2>', $page);
            $this->assertContains('That is not one of your units.', $this->post($http, '/orders/rename', ['unit' => 999999, 'name' => 'Nobody']));
        } finally {
            $http->stop();
        }
    }

    public function testAPlayerGivesAnOrderOfTheSideFromAPlainForm(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $before = $http->request('GET', '/orders')['body'];
            $this->assertNotContains('/orders/side-order', $before, 'no form for a player with no side');
            $page = $this->joinSeat($http, 'north', 'Ann Banner');
            $this->assertContains('Orders of your side', $page);
            $this->assertContains('Your side has given none this turn.', $page);
            $this->assertContains('action="/orders/side-order"', $page);
            $this->assertContains('<input type="hidden" name="type" value="muster">', $page);
            $this->assertContains('0 of 2 given this turn.', $page);
            $this->assertContains('<option value="1_0"', $page, 'the places of the map to name');
            $this->assertNotContains('name="slot"', $page, 'with no order given there is nothing to replace');

            $page = $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '1_0']);
            $this->assertContains('Order saved.', $page);
            $this->assertContains('Muster at Plain 2.', $page);
            $this->assertContains('1 of 2 given this turn.', $page);
            $this->assertContains('0 of 2 units have an order', $page, 'the count of units is of units only');
            $side = $this->sideId('Ann Banner');
            $this->assertSame(['muster', '1_0', '1'], array_map('strval', array_values(array_intersect_key(
                (array)$this->db()->fetchOne('SELECT type, place, revision FROM ord_side_orders WHERE side_id = :s AND slot = 1', ['s' => $side]), ['type' => 1, 'place' => 1, 'revision' => 1]))));

            // naming a slot replaces what it holds; the same again changes nothing
            $page = $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '0_1', 'slot' => '1']);
            $this->assertContains('Muster at Plain 5.', $page);
            $this->assertNotContains('Muster at Plain 2.', $page);
            $this->assertSame('2', (string)$this->db()->fetchValue('SELECT revision FROM ord_side_orders WHERE side_id = :s AND slot = 1', ['s' => $side]));
            $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '0_1', 'slot' => '1']);
            $this->assertSame('2', (string)$this->db()->fetchValue('SELECT revision FROM ord_side_orders WHERE side_id = :s AND slot = 1', ['s' => $side]));

            $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '1_0']);
            $page = $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '2_2']);
            $this->assertContains('at most 2 orders of this kind in one turn', $page);
            $this->assertSame('2', (string)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_side_orders WHERE side_id = :s', ['s' => $side]));
            $this->assertContains('This order needs a place.', $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '', 'slot' => '2']));
            $this->assertContains('is not a place this order can name.', $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '9_9', 'slot' => '2']));
            $this->assertContains('That is not an order this game understands.', $this->post($http, '/orders/side-order', ['type' => 'hold', 'place' => '1_0', 'slot' => '2']));
            $this->assertContains('name="slot"', $page, 'with orders given, one may be named to replace');

            $page = $this->post($http, '/orders/side-order', ['do' => 'clear', 'slot' => '1']);
            $this->assertContains('Order taken back.', $page);
            $this->assertSame('1', (string)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_side_orders WHERE side_id = :s', ['s' => $side]));
            $this->post($http, '/orders/side-order', ['do' => 'clear', 'slot' => '1']);   // an empty slot is no mistake

            // the forms are gone when orders close
            $this->db()->execute('UPDATE ord_turns SET deadline = :d WHERE round_id = :r', ['d' => time() + 120, 'r' => self::$round]);
            $page = $this->post($http, '/orders/side-order', ['type' => 'muster', 'place' => '2_2']);
            $this->assertContains('Orders for this turn are closed.', $page);
            $this->assertNotContains('action="/orders/side-order"', $page);
            $this->assertContains('Muster at', $page, 'but what the side gave is still shown');
            $this->assertSame('1', (string)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_side_orders WHERE side_id = :s', ['s' => $side]));
        } finally {
            $http->stop();
        }
    }

    public function testAPlayerGivesAUnitAnOrderOfTheRulesetsOwnFromAPlainForm(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $page = $this->joinSeat($http, 'north', 'Ann Banner');
            [$footman, $tower] = $this->units('Ann Banner');

            // the select of each unit lists the ruleset's own orders, worded as lang `order.<type>` or else from the key
            $this->assertContains('<option value="rally" data-fields="place fallback" >Rally</option>', $page);
            $this->assertContains('<option value="recall" data-fields="place_any fallback" >Recall</option>', $page);
            $this->assertContains('<option value="disband" data-fields="fallback" >Disband</option>', $page);
            $this->assertNotContains('<option value="muster"', $page, 'an order of the side as a whole is not one of a unit\'s');
            $this->assertContains('Place (anywhere on the map)', $page);
            $this->assertContains('name="place_any"', $page);
            $this->assertNotContains('<script', substr($page, (int)strpos($page, 'name="type"')), 'the forms need no script');
            // the tower has no neighbour it may reach, so nothing that needs one is on offer for it
            $towerForm = substr($page, (int)strpos($page, 'name="unit" value="' . $tower . '"'));
            $towerForm = substr($towerForm, 0, (int)strpos($towerForm, '</form>'));
            $this->assertNotContains('value="rally"', $towerForm);
            $this->assertContains('value="recall"', $towerForm);
            $this->assertContains('value="disband"', $towerForm);
            // only the field an order reads is on its option: a place next to the unit, any place on the map, or none at all
            $this->assertContains('<option value="recall" data-fields="place_any" >Recall</option>', $towerForm, 'the tower has nowhere to fall back to');
            $this->assertContains('<option value="disband" data-fields="" >Disband</option>', $towerForm);
            $this->assertContains('<div class="order-field" data-field="place_any">', $page);

            // a place next to the unit, chosen from its own list
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'rally', 'place' => '1_0', 'place_any' => '3_2']);
            $this->assertContains('Order saved.', $page);
            $this->assertContains('Rally at Plain 2.', $page);
            $row = $this->stored($footman);
            $this->assertSame(['rally', '1_0', null], [$row['type'], $row['place'], $row['from_place']], 'the list for an order that may name any place is not read for this one');
            $this->assertContains('<option value="rally" data-fields="place fallback" selected>Rally</option>', $page);
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'rally', 'place' => '2_1']);
            $this->assertContains('Plain 7 is not next to the unit.', $page);
            $this->assertSame('1_0', $this->stored($footman)['place'], 'a refusal changes nothing');
            $this->assertContains('This order needs a place.', $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'rally', 'place' => '']));

            // any place of the map, from the full list
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'recall', 'place' => '1_0', 'place_any' => '3_2']);
            $this->assertContains('Order saved.', $page);
            $this->assertContains('Recall at ', $page);
            $row = $this->stored($footman);
            $this->assertSame(['recall', '3_2', '2'], [$row['type'], $row['place'], (string)$row['revision']], 'the list of places next to the unit is not read for this one');
            $this->assertContains('<option value="3_2" selected>', $page);
            $this->assertContains('This order needs a place.', $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'recall', 'place_any' => '']));
            $this->assertContains('is not a place this order can name.', $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'recall', 'place_any' => '9_9']));
            $this->assertSame('3_2', $this->stored($footman)['place']);
            $this->post($http, '/orders/order', ['unit' => $tower, 'type' => 'recall', 'place_any' => '0_2']);
            $this->assertSame(['recall', '0_2'], [$this->stored($tower)['type'], $this->stored($tower)['place']], 'a unit with no neighbour to reach may still name a far place');

            // an order that takes no place is saved without the one chosen for another order
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'disband', 'place' => '1_0', 'place_any' => '3_2']);
            $this->assertContains('Order saved.', $page);
            $row = $this->stored($footman);
            $this->assertSame(['disband', null], [$row['type'], $row['place']]);
            $this->assertContains('<option value="disband" data-fields="fallback" selected>Disband</option>', $page);

            // taking it back works as for any order
            $this->post($http, '/orders/order', ['unit' => $footman, 'do' => 'clear']);
            $this->assertSame([], $this->stored($footman));
        } finally {
            $http->stop();
        }
    }

    public function testASideOrderGoesThroughTheApiAndIsSealed(): void
    {
        $http = $this->server();
        try {
            $ann = $this->player($http, 'ann');
            $bob = $this->player($http, 'bob');
            $this->assertSame(200, $this->api($http, 'POST', '/actions/join', $ann['token'], ['name' => 'Ann Banner', 'seat' => 'north'])['status']);
            $this->assertSame(200, $this->api($http, 'POST', '/actions/join', $bob['token'], ['name' => 'Bob Banner', 'seat' => 'south'])['status']);

            $set = $this->api($http, 'POST', '/actions/set_side_order', $ann['token'], ['type' => 'muster', 'place' => '1_0']);
            $this->assertSame(200, $set['status']);
            $this->assertSame(['slot' => 1, 'type' => 'muster', 'place' => '1_0', 'revision' => 1], array_diff_key($set['json']['order'], ['updated_at' => 1]));
            $own = $this->api($http, 'GET', '/orders', $ann['token'])['json'];
            $this->assertSame([1], array_column($own['side_orders'], 'slot'));
            $this->assertSame([], $own['orders'], 'no unit has an order');
            $this->assertSame([1], array_column($this->api($http, 'GET', '/me', $ann['token'])['json']['side']['side_orders'], 'slot'));

            $refused = $this->api($http, 'POST', '/actions/set_side_order', $ann['token'], ['type' => 'muster']);
            $this->assertSame([422, 'place_needed'], [$refused['status'], $refused['json']['error']]);
            $refused = $this->api($http, 'POST', '/actions/set_side_order', $ann['token'], ['type' => 'muster', 'place' => '9_9']);
            $this->assertSame([422, 'bad_place', '9_9 is not a place this order can name.'], [$refused['status'], $refused['json']['error'], $refused['json']['message']]);
            $this->api($http, 'POST', '/actions/set_side_order', $ann['token'], ['type' => 'muster', 'place' => '0_1']);
            $refused = $this->api($http, 'POST', '/actions/set_side_order', $ann['token'], ['type' => 'muster', 'place' => '2_2']);
            $this->assertSame([422, 'too_many_orders'], [$refused['status'], $refused['json']['error']]);
            $this->assertContains('at most 2 orders', $refused['json']['message']);
            $this->assertSame('bad_param', $this->api($http, 'POST', '/actions/set_side_order', $ann['token'], ['type' => 'muster', 'place' => '2_2', 'slot' => 0])['json']['error']);
            $this->assertSame('2', (string)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_side_orders WHERE round_id = :r', ['r' => self::$round]));

            // Bob, an admin and a visitor learn nothing of them from any page or answer
            $admin = $this->server();
            $visitor = $this->server();
            try {
                $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
                $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
                foreach (['/me', '/turn', '/orders', '/map', '/rankings', '/news', '/round', '/rounds'] as $path) {
                    $r = $this->api($http, 'GET', $path, $bob['token']);
                    $this->assertSame(200, $r['status'], "Bob: GET $path");
                    $this->assertNotContains('"slot"', $r['body'], "Bob: GET $path shows an order of Ann's");
                }
                $mine = $this->api($http, 'GET', '/orders', $bob['token'])['json'];
                $this->assertSame([], $mine['side_orders']);
                foreach ([['an admin', $admin, ['/admin', '/admin/turn', '/admin/players', '/admin/map']], ['a visitor', $visitor, ['/', '/rankings', '/news', '/round', '/map']]] as [$who, $client, $paths]) {
                    foreach ($paths as $path) {
                        $r = $client->request('GET', $path);
                        $this->assertTrue($r['status'] === 200, "$who: GET $path answered {$r['status']}");
                        $this->assertNotContains('Muster at', $r['body'], "$who: GET $path shows an order of Ann's");
                    }
                }
                $turn = $admin->request('GET', '/admin/turn')['body'];
                $this->assertContains('Bob Banner', $turn, 'the admin sees who has not written, by name');
                $this->assertNotContains('Muster', $turn);
                $this->assertNotContains('1_0', $turn);
            } finally {
                $admin->stop();
                $visitor->stop();
            }
            // Bob cannot reach Ann's slots with an action: a slot is his own
            $this->assertSame(['cleared' => 0], $this->api($http, 'POST', '/actions/clear_side_order', $bob['token'], ['slot' => 1])['json']);
            $this->assertSame('2', (string)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_side_orders WHERE round_id = :r', ['r' => self::$round]));
            $this->assertSame(['cleared' => 1], $this->api($http, 'POST', '/actions/clear_side_order', $ann['token'], ['slot' => 1])['json']);
            $this->assertSame(['cleared' => 1], $this->api($http, 'POST', '/actions/clear_orders', $ann['token'], [])['json'], 'clear_orders takes back the side\'s own too');
            $this->assertSame([], $this->api($http, 'GET', '/orders', $ann['token'])['json']['side_orders']);
        } finally {
            $http->stop();
        }
    }

    public function testAFormWithoutItsTokenAndARefusedJoinAreAnswered(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $this->joinSeat($http, 'north', 'Ann Banner');
            $posted = $http->request('POST', '/orders/order', ['unit' => $this->units('Ann Banner')[0], 'type' => 'hold']);
            $this->assertSame(303, $posted['status']);
            $this->assertContains('The form expired.', $http->request('GET', '/orders')['body']);
            $this->assertSame([], $this->stored($this->units('Ann Banner')[0]));

            $this->assertContains('You have joined this round already.', $this->joinSeat($http, 'south', 'Another'));

            $other = $this->server();
            try {
                $this->signUp($other, 'bob');
                $this->assertContains('has been taken by another player.', $this->joinSeat($other, 'north', 'Bob Banner'));
                $this->assertContains('(taken)', $other->request('GET', '/orders')['body']);
                $this->assertContains('Another side has that name.', $this->joinSeat($other, 'south', 'ann banner'));
                $this->assertContains('is 3 to 32 letters', $this->joinSeat($other, 'south', 'x'));
                $this->assertContains('You have joined the round as Bob Banner.', $this->joinSeat($other, 'south', 'Bob Banner'));
            } finally {
                $other->stop();
            }
        } finally {
            $http->stop();
        }
    }

    public function testOrdersCloseAtTheLockAndThePageSaysSo(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $this->joinSeat($http, 'north', 'Ann Banner');
            $footman = $this->units('Ann Banner')[0];
            $this->db()->execute("UPDATE ord_turns SET deadline = :d WHERE round_id = :r", ['d' => time() + 120, 'r' => self::$round]);   // inside the lock
            $page = $this->post($http, '/orders/order', ['unit' => $footman, 'type' => 'hold']);
            $this->assertContains('Orders for this turn are closed.', $page);
            $this->assertSame([], $this->stored($footman));
            $this->assertNotContains('name="type"', $page, 'there is no form to fill in any more');
            $this->assertContains('They are carried out when the turn is settled.', $page);
        } finally {
            $http->stop();
        }
    }

    // ------------------------------------------------------------------ sealing

    /** The words an order is shown in on a page, and the keys only an order carries in an answer of the API. */
    private const TELLTALE = ['Move to', 'Support the', 'Hold.', 'If pushed out, fall back to', '"revision"', '"retreat"', 'revision', 'from_place'];

    public function testNoPageShowsAnotherSidesOrdersBeforeTheTurnIsSettled(): void
    {
        $ann = $this->server();
        $bob = $this->server();
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->signUp($ann, 'ann');
            $this->signUp($bob, 'bob');
            $this->joinSeat($ann, 'north', 'Ann Banner');
            $this->joinSeat($bob, 'south', 'Bob Banner');
            [$footman, $tower] = $this->units('Ann Banner');
            $this->post($ann, '/orders/order', ['unit' => $footman, 'type' => 'support_move', 'place' => '1_0', 'from' => '2_0', 'retreat' => ['0_1']]);
            $this->post($ann, '/orders/order', ['unit' => $tower, 'type' => 'hold']);
            $own = $ann->request('GET', '/orders')['body'];
            $this->assertContains('Support the move from', $own, 'the side itself sees its order');

            $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
            $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $seen = 0;
            foreach ([['Bob', $bob], ['an admin', $admin], ['a visitor', $visitor]] as [$who, $client]) {
                $paths = ['/', '/rankings', '/news', '/round', '/map', '/hall-of-fame', '/privacy'];
                $paths = array_merge($paths, $client === $bob ? ['/orders', '/account/tokens', '/account/preferences'] : []);
                $paths = array_merge($paths, $client === $admin ? ['/admin', '/admin/players', '/admin/map', '/admin/ruleset', '/admin/modules',
                    '/admin/settings', '/admin/announcements', '/admin/navigation', '/admin/game-list', '/admin/backups'] : []);
                foreach ($paths as $path) {
                    $r = $client->request('GET', $path);
                    $seen++;
                    $this->assertTrue($r['status'] === 200, "$who: GET $path answered {$r['status']}");
                    foreach (self::TELLTALE as $word) {
                        if ($word === 'Hold.' && $path === '/orders') {
                            continue;   // Bob's own page lists no orders, so it must not say "Hold." either; checked below
                        }
                        $this->assertNotContains($word, $r['body'], "$who: GET $path shows an order of Ann's");
                    }
                }
            }
            $this->assertTrue($seen > 20);
            $page = $bob->request('GET', '/orders')['body'];
            $this->assertNotContains('Hold.', $page);
            $this->assertContains('None yet, so it holds.', $page);
            $this->assertContains('0 of 2 units have an order', $page, 'Bob is told how many of his own units have an order and nothing of Ann\'s');

            // the side's own player sees it again whenever they look
            $this->assertContains('Support the move from', $ann->request('GET', '/orders')['body']);
            // a page that is asked for another side by its id gives nothing away
            $this->assertNotContains('Support the move from', $bob->request('GET', '/orders?side=' . $this->sideId('Ann Banner') . '&unit=' . $footman)['body']);
        } finally {
            foreach ([$ann, $bob, $admin, $visitor] as $s) {
                $s->stop();
            }
        }
    }

    private function sideId(string $name): int
    {
        return (int)$this->db()->fetchValue('SELECT side_id FROM ord_sides WHERE name = :n', ['n' => $name]);
    }

    public function testNoApiAnswerShowsAnotherSidesOrdersBeforeTheTurnIsSettled(): void
    {
        $http = $this->server();
        try {
            $ann = $this->player($http, 'ann');
            $bob = $this->player($http, 'bob');
            $a = $this->api($http, 'POST', '/actions/join', $ann['token'], ['name' => 'Ann Banner', 'seat' => 'north']);
            $this->assertSame(200, $a['status']);
            $b = $this->api($http, 'POST', '/actions/join', $bob['token'], ['name' => 'Bob Banner', 'seat' => 'south']);
            $this->assertSame(200, $b['status']);
            [$footman, $tower] = $a['json']['units'];
            [$theirs] = $b['json']['units'];

            $set = $this->api($http, 'POST', '/actions/set_orders', $ann['token'], ['orders' => [
                ['unit' => $footman, 'type' => 'support', 'from' => '2_0', 'to' => '1_0', 'retreat' => ['0_1']],
                ['unit' => $tower, 'type' => 'hold'],
            ]]);
            $this->assertSame(200, $set['status']);

            foreach (['/me', '/turn', '/orders', '/orders?side=' . $a['json']['side_id'] . '&unit=' . $footman, '/map', '/map?place=3_2', '/rankings',
                '/news', '/round', '/rounds'] as $path) {
                $r = $this->api($http, 'GET', $path, $bob['token']);
                $this->assertSame(200, $r['status'], "Bob: GET $path");
                foreach (['"revision"', '"retreat"', '"from_place"'] as $key) {
                    $this->assertNotContains($key, $r['body'], "Bob: GET $path shows an order of Ann's");
                }
            }
            $mine = $this->api($http, 'GET', '/orders', $bob['token'])['json'];
            $this->assertSame([], $mine['orders'], 'Bob has written none, and Ann\'s are not his');
            $me = $this->api($http, 'GET', '/me', $bob['token'])['json'];
            $this->assertSame([], $me['side']['orders']);
            $this->assertSame([0, 2], [$me['turn']['ordered'], $me['turn']['units']], 'the counts are of his own units');
            $turn = $this->api($http, 'GET', '/turn', $bob['token'])['json'];
            $this->assertSame([0, 2], [$turn['turn']['ordered'], $turn['turn']['units']]);

            // and a side's own orders come back to it
            $own = $this->api($http, 'GET', '/orders', $ann['token'])['json'];
            $this->assertSame([$footman, $tower], array_column($own['orders'], 'unit'));
            $this->assertSame(['from' => '2_0', 'to' => '1_0', 'retreat' => ['0_1']], array_intersect_key($own['orders'][0], ['from' => 1, 'to' => 1, 'retreat' => 1, 'at' => 1]));

            // Bob cannot reach Ann's units with an action either, and nothing of hers changes
            $before = $this->db()->fetchAll('SELECT unit_id, type, place, revision FROM ord_orders ORDER BY unit_id');
            foreach ([['set_order', ['unit' => $footman, 'type' => 'hold']], ['clear_order', ['unit' => $footman]], ['rename_unit', ['unit' => $footman, 'name' => 'Mine']]] as [$action, $params]) {
                $r = $this->api($http, 'POST', "/actions/$action", $bob['token'], $params);
                $this->assertSame([422, 'not_your_unit'], [$r['status'], $r['json']['error'] ?? ''], $action);
            }
            $this->assertSame($before, $this->db()->fetchAll('SELECT unit_id, type, place, revision FROM ord_orders ORDER BY unit_id'));
            $this->assertSame([null, null], [$this->db()->fetchValue('SELECT name FROM ord_units WHERE unit_id = :u', ['u' => $footman]), null]);
            unset($theirs);
        } finally {
            $http->stop();
        }
    }

    public function testNeitherAModuleNorTheAdminToolsGetAtOrders(): void
    {
        $this->setUp();
        $game = self::$game ?? throw new \LogicException('no game');
        $db = $this->db();
        $db->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => 'ann', 'e' => 'ann@example.test', 'p' => 'x']);
        $joined = $game->joiner->join(self::$round, $db->lastInsertId(), 'north', 'Ann Banner');
        $game->book->set(self::$round, $joined['side_id'], [new \RealmForge\Orders\OrderDraft($joined['units'][0], 'move', to: '1_0')]);
        $db->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => 'bob', 'e' => 'bob@example.test', 'p' => 'x']);
        $bob = $game->joiner->join(self::$round, $db->lastInsertId(), 'south', 'Bob Banner');

        // a module has no host to play a side with, and the hook it can listen to carries no order
        $e = $this->assertThrows(\RealmForge\Core\GameError::class, fn() => $game->moduleHost('chronicle')->play(1, 'orders', static fn() => []));
        $this->assertSame('module_off', $e instanceof \RealmForge\Core\GameError ? $e->key : '');
        $heard = [];
        $game->hooks->add('orders.set', static function (array $event) use (&$heard): void {
            $heard[] = $event;
        });
        $game->book->set(self::$round, $bob['side_id'], [new \RealmForge\Orders\OrderDraft($bob['units'][0], 'move', to: '3_1', retreat: ['2_2'])]);
        $this->assertSame([['round_id' => self::$round, 'turn_no' => 1, 'side_id' => $bob['side_id'], 'units' => [$bob['units'][0]], 'slots' => [], 'cleared' => false]], $heard);

        // the family's reads are for one side, named by the caller; Ann's orders never come out for Bob
        $theirs = $game->book->ofSide(self::$round, 1, $bob['side_id']);
        $this->assertSame([$bob['units'][0]], array_column($theirs, 'unit'));
        $this->assertSame(['sides' => 2, 'written' => 2, 'waiting' => []], $game->turnProgress(self::$round, 1));
        $game->book->clearAll(self::$round, $bob['side_id']);
        $progress = $game->turnProgress(self::$round, 1);
        $this->assertSame(['sides' => 2, 'written' => 1, 'waiting' => ['Bob Banner']], $progress, 'the admin sees who has written, and who has not, and no order');
        $this->assertSame(['sides', 'written', 'waiting'], array_keys($progress));
    }

    // ------------------------------------------------------------------ the API

    public function testTheApiReadsAndWritesOrders(): void
    {
        $http = $this->server();
        try {
            $ann = $this->player($http, 'ann');
            $t = $ann['token'];
            $me = $this->api($http, 'GET', '/me', $t)['json'];
            $this->assertNull($me['side']);
            $this->assertSame(1, $me['turn']['turn_no']);
            $this->assertSame([null, null], [$me['turn']['ordered'], $me['turn']['units']]);
            $this->assertSame('no_side', $this->api($http, 'GET', '/orders', $t)['json']['error']);
            $this->assertSame('no_side', $this->api($http, 'POST', '/actions/clear_orders', $t, [])['json']['error']);
            $this->assertSame(['join', 'set_order', 'set_orders', 'clear_order', 'clear_orders', 'set_side_order', 'clear_side_order', 'rename_unit'], array_keys($this->api($http, 'GET', '/actions', $t)['json']['actions']));

            $refused = $this->api($http, 'POST', '/actions/join', $t, ['name' => 'Ann Banner', 'seat' => 'west']);
            $this->assertSame([422, 'no_such_seat'], [$refused['status'], $refused['json']['error']]);
            $this->assertSame('There is no seat called West.', $refused['json']['message']);
            $joined = $this->api($http, 'POST', '/actions/join', $t, ['name' => 'Ann Banner', 'seat' => 'north']);
            $this->assertSame(200, $joined['status']);
            $this->assertSame(['Ann Banner', 'north'], [$joined['json']['name'], $joined['json']['seat']]);
            $this->assertSame('already_joined', $this->api($http, 'POST', '/actions/join', $t, ['name' => 'Ann Again', 'seat' => 'south'])['json']['error']);
            [$footman, $tower] = $joined['json']['units'];

            $me = $this->api($http, 'GET', '/me', $t)['json'];
            $side = $me['side'];
            $this->assertSame(['Ann Banner', 'north', 'active', 1], [$side['name'], $side['seat'], $side['status'], $side['rank']]);
            $this->assertSame([], $side['orders']);
            $this->assertSame(['unit_id' => $footman, 'type' => 'footman', 'name' => null, 'place' => '0_0', 'power' => 1, 'can_move' => true,
                'moves' => ['0_1', '1_0'], 'reach' => ['0_1', '1_0']], $side['units'][0]);
            $this->assertSame(['tower', false, [], []], [$side['units'][1]['type'], $side['units'][1]['can_move'], $side['units'][1]['moves'], $side['units'][1]['reach']]);
            $this->assertSame([1, 'open', 0, 2, true], [$me['turn']['turn_no'], $me['turn']['status'], $me['turn']['ordered'], $me['turn']['units'], $me['turn']['orders_open']]);
            $this->assertTrue($me['turn']['seconds_left'] > 11 * 3600);

            $one = $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => $footman, 'type' => 'move', 'to' => '1_0']);
            $this->assertSame(200, $one['status']);
            $this->assertSame(['unit' => $footman, 'type' => 'move', 'to' => '1_0', 'revision' => 1], array_diff_key($one['json']['order'], ['updated_at' => 1]));
            $this->assertSame(1, $this->api($http, 'GET', '/turn', $t)['json']['turn']['ordered']);
            $this->assertSame($footman, $this->api($http, 'GET', '/orders', $t)['json']['orders'][0]['unit']);
            $this->assertSame(1, $this->api($http, 'GET', '/orders', $t)['json']['turn_no']);

            // a refusal has the core's shape and its words, and the status 422
            $bad = $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => $footman, 'type' => 'move', 'to' => '3_2']);
            $this->assertSame([422, 'not_adjacent', 'Plain 12 is not next to the unit.'], [$bad['status'], $bad['json']['error'], $bad['json']['message']]);
            $this->assertSame('bad_param', $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => 'x', 'type' => 'hold'])['json']['error']);
            $this->assertSame('bad_param', $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => $footman, 'type' => 'hold', 'retreat' => 'no'])['json']['error']);
            $this->assertSame('bad_param', $this->api($http, 'POST', '/actions/set_orders', $t, ['orders' => []])['json']['error']);
            $this->assertSame('1_0', $this->api($http, 'GET', '/orders', $t)['json']['orders'][0]['to'], 'refusals changed nothing');

            // set_orders: all or none
            $both = $this->api($http, 'POST', '/actions/set_orders', $t, ['orders' => [
                ['unit' => $footman, 'type' => 'support', 'at' => '0_1'], ['unit' => $tower, 'type' => 'move', 'to' => '3_0']]]);
            $this->assertSame([422, 'cannot_move'], [$both['status'], $both['json']['error']]);
            $now = $this->api($http, 'GET', '/orders', $t)['json']['orders'];
            $this->assertSame([[$footman, 'move']], array_map(static fn(array $o): array => [$o['unit'], $o['type']], $now));
            $ok = $this->api($http, 'POST', '/actions/set_orders', $t, ['orders' => [
                ['unit' => $footman, 'type' => 'support', 'at' => '0_1', 'retreat' => ['1_0', '0_1']], ['unit' => $tower, 'type' => 'hold']]]);
            $this->assertSame(200, $ok['status']);
            $this->assertSame([[$footman, 'support', '0_1'], [$tower, 'hold', null]], array_map(static fn(array $o): array => [$o['unit'], $o['type'], $o['at'] ?? null], $ok['json']['orders']));

            // an Idempotency-Key replays the first answer and writes once
            $key = ['Idempotency-Key' => 'orders-1'];
            $first = $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => $footman, 'type' => 'move', 'to' => '0_1'], $key);
            $again = $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => $footman, 'type' => 'move', 'to' => '0_1'], $key);
            $this->assertSame([200, 200, 'true'], [$first['status'], $again['status'], $again['headers']['idempotent-replayed'] ?? '']);
            $this->assertSame($first['json'], $again['json']);
            $this->assertSame('3', (string)$this->stored($footman)['revision'], 'two writes before, and the replay was not a third');

            $this->assertSame(['cleared' => 1], $this->api($http, 'POST', '/actions/clear_order', $t, ['unit' => $footman])['json']);
            $this->assertSame(['cleared' => 1], $this->api($http, 'POST', '/actions/clear_orders', $t, [])['json']);
            $this->assertSame([], $this->api($http, 'GET', '/orders', $t)['json']['orders']);

            $named = $this->api($http, 'POST', '/actions/rename_unit', $t, ['unit' => $footman, 'name' => 'Old Guard']);
            $this->assertSame(['unit' => $footman, 'name' => 'Old Guard'], $named['json']);
            $this->assertSame('Old Guard', $this->api($http, 'GET', '/me', $t)['json']['side']['units'][0]['name']);
            $this->assertSame('bad_unit_name', $this->api($http, 'POST', '/actions/rename_unit', $t, ['unit' => $footman, 'name' => '<b>'])['json']['error']);
            $this->assertSame(['unit' => $footman, 'name' => null], $this->api($http, 'POST', '/actions/rename_unit', $t, ['unit' => $footman, 'name' => ''])['json']);

            // after the lock, nothing is taken
            $this->db()->execute('UPDATE ord_turns SET deadline = :d WHERE round_id = :r', ['d' => time() + 60, 'r' => self::$round]);
            $closed = $this->api($http, 'POST', '/actions/set_order', $t, ['unit' => $footman, 'type' => 'hold']);
            $this->assertSame([422, 'turn_closed'], [$closed['status'], $closed['json']['error']]);
            $this->assertSame([], $this->api($http, 'GET', '/orders', $t)['json']['orders']);
            $this->assertSame(false, $this->api($http, 'GET', '/turn', $t)['json']['turn']['orders_open']);
        } finally {
            $http->stop();
        }
    }

    public function testRenamingIsOffInAGameThatDoesNotAllowIt(): void
    {
        $this->setUp();
        $config = Rulesets::load('orderstest');
        $config['sides']['rename_units'] = false;
        $game = new Game($this->db(), new \RealmForge\Orders\Rulesets\ConfigOrdersRuleset($config), Config::load(), new Clock(), new FixedRandom());
        $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)', ['n' => 'ann', 'e' => 'ann@example.test', 'p' => 'x']);
        $user = $this->db()->lastInsertId();
        $joined = $game->joiner->join(self::$round, $user, 'north', 'Ann Banner');
        $e = $this->assertThrows(\RealmForge\Core\GameError::class, fn() => ($game->apiActions()['rename_unit']['run'])($user, ['unit' => $joined['units'][0], 'name' => 'Old Guard']));
        $this->assertSame('not_allowed', $e instanceof \RealmForge\Core\GameError ? $e->key : '');
    }
}
