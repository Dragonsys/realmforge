<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;
use RealmForge\Version;

/**
 * The game registering itself with the game list over HTTP (docs/GAME_LIST.md, #199): the game runs in a php -S server with
 * `app.url` set, the list is a local stand-in (FakeList) that records what it is sent and answers what the test says. Covers the
 * posts on turning the listing on, saving it while on and turning it off, what the admin page shows for each answer, the
 * "Register again" button and its form token, a save that goes through when the list is down, and a game with no `app.url`.
 * Needs the test database server.
 */
final class GameListRegisterPageTest extends TestCase
{
    private const GAME = 'https://rf.example.test';

    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
    private static string $localConfig = '';
    private static string $noUrlConfig = '';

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
        $values = [
            'database' => $settings,
            'game' => ['ruleset' => 'hearthvale'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ];
        self::$localConfig = sys_get_temp_dir() . '/rf_register_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render($values + ['app' => ['url' => self::GAME]]));
        self::$noUrlConfig = sys_get_temp_dir() . '/rf_register_nourl_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$noUrlConfig, LocalConfig::render($values));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
        @unlink(self::$noUrlConfig);
    }

    private function server(?string $config = null): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => $config ?? self::$localConfig]);
        $s->start();
        return $s;
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** Post the Game list form with its token and follow the redirect; returns the page. @param array<string,string> $fields */
    private function save(HttpServer $http, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/game-list')['body']);
        $posted = $http->request('POST', '/admin/game-list', ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], 'the save redirects');
        return $http->request('GET', $posted['headers']['location'] ?? '/admin/game-list');
    }

    /** Press "Register again" with the form's token and follow the redirect. */
    private function registerAgain(HttpServer $http): array
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/game-list')['body']);
        $posted = $http->request('POST', '/admin/game-list/register', ['csrf_token' => $csrf]);
        $this->assertSame(303, $posted['status'], 'the button redirects');
        return $http->request('GET', $posted['headers']['location'] ?? '/admin/game-list');
    }

    /** The page's registration notice as text. */
    private function notice(string $html): string
    {
        $this->assertSame(1, preg_match('#<section class="card">\s*<h2>Registering with the list</h2>(.*?)</section>#s', $html, $m), 'the registering card');
        return trim((string)preg_replace('/\s+/', ' ', strip_tags($m[1])));
    }

    /** @param array<string,string> $extra */
    private function on(FakeList $list, array $extra = []): array
    {
        return ['enabled' => '1', 'description' => 'A calm round.', 'show_players' => '1', 'show_active_players' => '1', 'address' => $list->address()] + $extra;
    }

    public function testTheGameRegistersWhenTheListingIsTurnedOnAndSavedAndUnregistersWhenItIsTurnedOff(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListSettings::NAME, 'b' => GameListRegistrar::NAME]);
        $list = new FakeList();
        $list->start();
        $admin = $this->server();
        try {
            $this->adminSignIn($admin);
            $first = $admin->request('GET', '/admin/game-list');
            $this->assertContains('Turn the listing on and save it.', $first['body']);
            $this->assertNotContains('Register again', $first['body'], 'nothing to register while it is off');

            // saving with the listing off sends nothing
            $page = $this->save($admin, ['description' => 'Off', 'address' => $list->address()]);
            $this->assertSame([], $list->requests(), 'off to off: nothing is sent');
            $this->assertContains('The game is not listed.', $page['body']);

            // turned on: one register, with the game's address and nothing else
            $list->answer(201, '{"ok":true,"status":"added","name":"Hearthvale"}');
            $page = $this->save($admin, $this->on($list));
            $sent = $list->requests();
            $this->assertCount(1, $sent, 'one request');
            $this->assertSame(['POST', '/register', 'url=' . rawurlencode(self::GAME)], [$sent[0]['method'], $sent[0]['path'], $sent[0]['body']]);
            $this->assertSame('RealmForge/' . Version::VERSION . ' (+' . self::GAME . ')', $sent[0]['headers']['user-agent'] ?? '');
            $this->assertFalse(isset($sent[0]['headers']['cookie']), 'no cookie');
            $this->assertFalse(isset($sent[0]['headers']['authorization']), 'no key');
            $this->assertContains('The game list settings are saved. Listed on 127.0.0.1:', $page['body'], 'the flash');
            $this->assertContains('(added ', $this->notice($page['body']));
            $this->assertContains('<a href="' . $list->address() . '/realmforge/hearthvale">See the game on the list</a>', $page['body']);
            $this->assertContains('<button type="submit">Register again</button>', $page['body']);
            $this->assertContains('action="/admin/game-list/register"', $page['body']);
            $this->assertContains('Join the game list', $page['body'], 'the manual way stays');

            // saved again while on: registers again, the list says updated
            $list->forget();
            $list->answer(200, '{"ok":true,"status":"updated","name":"Hearthvale"}');
            $page = $this->save($admin, $this->on($list, ['description' => 'A changed description.']));
            $this->assertSame(['/register'], array_column($list->requests(), 'path'), 'saved while on: register');
            $this->assertContains('(updated ', $this->notice($page['body']));

            // turned off: one unregister, after the listing answers 404
            $list->forget();
            $list->answer(200, '{"ok":true,"status":"removed"}');
            $page = $this->save($admin, ['description' => 'A changed description.', 'address' => $list->address()]);
            $sent = $list->requests();
            $this->assertSame(['/unregister'], array_column($sent, 'path'));
            $this->assertSame('url=' . rawurlencode(self::GAME), $sent[0]['body']);
            $this->assertContains('Removed from 127.0.0.1:', $this->notice($page['body']));
            $this->assertNotContains('Register again', $page['body']);
            $this->assertNotContains('See the game on the list', $page['body']);
            $this->assertSame(404, $admin->request('GET', '/.well-known/game-listing.json')['status'], 'the listing is gone');

            // off again, nothing changed: nothing is sent
            $list->forget();
            $this->save($admin, ['description' => 'A changed description.', 'address' => $list->address()]);
            $this->assertSame([], $list->requests());

            // the other statuses of an unregister
            $this->save($admin, $this->on($list));
            foreach (['still-listed' => 'still lists the game', 'not-listed' => 'The game was not on'] as $status => $text) {
                $list->answer(200, json_encode(['ok' => true, 'status' => $status], JSON_THROW_ON_ERROR));
                $page = $this->save($admin, ['description' => 'A changed description.', 'address' => $list->address()]);
                $this->assertContains($text, $this->notice($page['body']));
                $this->save($admin, $this->on($list));
            }
        } finally {
            $admin->stop();
            $list->stop();
        }
    }

    public function testWhatTheListSaysIsShownEscapedAndNeverBlocksTheSave(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListSettings::NAME, 'b' => GameListRegistrar::NAME]);
        $list = new FakeList();
        $list->start();
        $admin = $this->server();
        try {
            $this->adminSignIn($admin);
            $settings = new GameListSettings(self::$db, new Clock());

            // refused, with a reason that tries to be HTML
            $evil = 'The listing is not valid: <script>alert(1)</script> "name" & <b>bold</b>.';
            $list->answer(422, json_encode(['ok' => false, 'error' => $evil], JSON_THROW_ON_ERROR));
            $page = $this->save($admin, $this->on($list));
            $this->assertTrue($settings->listed(), 'the save went through');
            $this->assertContains('The list refused it: The listing is not valid: &lt;script&gt;alert(1)&lt;/script&gt; &quot;name&quot; &amp; &lt;b&gt;bold&lt;/b&gt;.', $page['body']);
            $this->assertNotContains('<script>alert(1)', $page['body']);
            $this->assertNotContains('<b>bold</b>', $page['body']);
            $this->assertContains('class="notice error"', $page['body']);
            $this->assertNotContains('See the game on the list', $page['body']);
            $this->assertContains('Register again', $page['body'], 'it can be tried again');

            // the other refusals of the list, by their reasons
            foreach ([[404, 'The game\'s listing answers 404.'], [429, 'Too many requests.'], [400, 'That is not an address.'], [502, 'The game could not be read.'],
                [503, 'The list is full.']] as [$status, $why]) {
                $list->answer($status, json_encode(['ok' => false, 'error' => $why], JSON_THROW_ON_ERROR));
                $page = $this->registerAgain($admin);
                $this->assertContains('The list refused it: ' . htmlspecialchars($why, ENT_QUOTES) . ' (', $this->noticeHtml($page['body']), "HTTP $status");
            }

            // an answer that is not what the list says
            $list->answer(200, '<html>Hello</html>');
            $this->assertContains('Could not reach the list: it answered HTTP 200 with something this game cannot read', $this->notice($this->registerAgain($admin)['body']));

            // a list that is not there
            $dead = FakeList::deadAddress();
            $page = $this->save($admin, ['enabled' => '1', 'description' => 'A calm round.', 'address' => $dead]);
            $this->assertContains('Could not reach the list: ', $this->notice($page['body']));
            $this->assertTrue($settings->listed(), 'saved though the list is down');
            $this->assertSame($dead, $settings->get()['address']);
            $this->assertContains('class="notice error"', $page['body']);

            // and when it is back, the button registers
            $this->save($admin, $this->on($list));
            $list->forget();
            $list->answer(201, '{"ok":true,"status":"added","name":"Hearthvale"}');
            $this->assertContains('(added ', $this->notice($this->registerAgain($admin)['body']));
            $this->assertSame(['/register'], array_column($list->requests(), 'path'));
        } finally {
            $admin->stop();
            $list->stop();
        }
    }

    private function noticeHtml(string $html): string
    {
        $this->assertSame(1, preg_match('#<h2>Registering with the list</h2>(.*?)</section>#s', $html, $m));
        return (string)preg_replace('/\s+/', ' ', $m[1]);
    }

    public function testRegisterAgainIsTheAdminsWithTheFormToken(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListSettings::NAME, 'b' => GameListRegistrar::NAME]);
        $list = new FakeList();
        $list->start();
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->save($admin, $this->on($list));
            $list->forget();

            // a visitor is sent to sign in, and nothing is sent
            $csrf = HttpServer::csrf($visitor->request('GET', '/signup')['body']);
            $r = $visitor->request('POST', '/admin/game-list/register', ['csrf_token' => $csrf]);
            $this->assertSame('/admin/login', $r['headers']['location'] ?? '');
            $this->assertSame(405, $visitor->request('GET', '/admin/game-list/register')['status'], 'a GET is no way to register');

            // the admin without a token (or with a wrong one): nothing is sent
            $r = $admin->request('POST', '/admin/game-list/register', []);
            $this->assertSame(303, $r['status']);
            $this->assertContains('The form expired', $admin->request('GET', $r['headers']['location'] ?? '/admin/game-list')['body']);
            $r = $admin->request('POST', '/admin/game-list/register', ['csrf_token' => str_repeat('a', 64)]);
            $this->assertContains('The form expired', $admin->request('GET', $r['headers']['location'] ?? '/admin/game-list')['body']);
            $this->assertSame([], $list->requests(), 'no token, no request');

            // with the token it registers
            $list->answer(200, '{"ok":true,"status":"updated","name":"Hearthvale"}');
            $page = $this->registerAgain($admin);
            $this->assertSame(['/register'], array_column($list->requests(), 'path'));
            $this->assertContains('(updated ', $this->notice($page['body']));
            $this->assertContains('Listed on 127.0.0.1:', $page['body'], 'and tells the admin');

            // not listed: nothing to register
            $this->save($admin, ['description' => 'x', 'address' => $list->address()]);
            $list->forget();
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/game-list')['body']);
            $r = $admin->request('POST', '/admin/game-list/register', ['csrf_token' => $csrf]);
            $this->assertContains('there is nothing to register', $admin->request('GET', $r['headers']['location'] ?? '/admin/game-list')['body']);
            $this->assertSame([], $list->requests());
        } finally {
            $admin->stop();
            $visitor->stop();
            $list->stop();
        }
    }

    public function testAGameWithNoAppUrlSendsNothingAndSaysWhy(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListSettings::NAME, 'b' => GameListRegistrar::NAME]);
        $list = new FakeList();
        $list->start();
        $admin = $this->server(self::$noUrlConfig);
        try {
            $this->adminSignIn($admin);
            $page = $this->save($admin, $this->on($list));
            $this->assertSame([], $list->requests(), 'the request\'s host is not guessed');
            $this->assertContains('until app.url is set', $this->notice($page['body']));
            $this->assertContains('The game list settings are saved.', $page['body']);
            $page = $this->registerAgain($admin);
            $this->assertSame([], $list->requests());
            $this->assertContains('until app.url is set', $this->notice($page['body']));
        } finally {
            $admin->stop();
            $list->stop();
        }
    }

    public function testAPlainHttpListIsRefusedUnlessItIsOnThisComputer(): void
    {
        self::$db->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListSettings::NAME, 'b' => GameListRegistrar::NAME]);
        $list = new FakeList();
        $list->start();
        $admin = $this->server();
        try {
            $this->adminSignIn($admin);
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/game-list')['body']);
            $r = $admin->request('POST', '/admin/game-list', ['csrf_token' => $csrf, 'enabled' => '1', 'description' => 'x', 'address' => 'http://games.dragonsys.org']);
            $this->assertSame(422, $r['status']);
            $this->assertContains('must be an https:// address', $r['body']);
            $this->assertSame([], $list->requests());
            $this->assertFalse((new GameListSettings(self::$db, new Clock()))->listed(), 'nothing was saved');
            $this->assertContains('http:// only for a list on this computer', $r['body'], 'the form says when http is fine');

            $list->answer(201, '{"ok":true,"status":"added","name":"Hearthvale"}');
            $this->save($admin, $this->on($list));
            $this->assertSame(['/register'], array_column($list->requests(), 'path'), 'a list on this computer may be plain http');
        } finally {
            $admin->stop();
            $list->stop();
        }
    }
}
