<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * A solo game over HTTP in PHP's built-in server, on a server running the `test` ruleset: the admin starts a round;
 * a player signs up, founds an empire, spends turns, builds, trains, buys land, sets the tax rate, and reads the
 * rankings and the news; then signs out and back in. Needs the test database server (see DbTestCase).
 */
final class GameFlowTest extends TestCase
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
        $result = (new Migrator(new Database($config), 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_game_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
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

    /** Post a form from the page at $page, with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    public function testASoloGame(): void
    {
        $http = $this->server();
        try {
            $home = $http->request('GET', '/');
            $this->assertSame(200, $home['status']);
            $this->assertContains('Test Realm', $home['body']);
            $this->assertContains('No round is running', $home['body']);
            $this->assertSame(303, $http->request('GET', '/empire')['status'], 'the empire page needs a sign-in');

            // The admin starts a round.
            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $panel = $this->submit($http, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);
            $this->assertContains('The round has started', $panel['body']);
            $this->assertContains('Spring Round', $panel['body']);
            $this->assertContains('land_market', $panel['body'], 'the game tasks are scheduled');
            $http->request('POST', '/admin/logout', ['csrf_token' => HttpServer::csrf($panel['body'])]);

            // A player signs up.
            $form = $http->request('GET', '/signup');
            $bad = $http->request('POST', '/signup', ['csrf_token' => HttpServer::csrf($form['body']), 'username' => 'ann',
                'email' => 'nope', 'password' => 'password-123', 'password_confirm' => 'password-123']);
            $this->assertSame(422, $bad['status']);
            $this->assertContains('not an email address', $bad['body']);
            $page = $this->submit($http, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $this->assertContains('Found your empire', $page['body']);
            $this->assertContains('Elf', $page['body'], 'the race choice is offered');

            // ... founds an empire ...
            $page = $this->submit($http, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'human']);
            $this->assertContains('The realm of Annwood is founded', $page['body']);
            $this->assertContains('50 of 100', $page['body'], 'turns banked');
            $this->assertContains('1,000', $page['body'], 'gold');
            $this->assertContains('20 more turns', $page['body'], 'protection');

            // ... spends turns ...
            $page = $this->submit($http, '/empire', '/empire/turns', ['action' => 'farm', 'times' => '2']);
            $this->assertContains('You spent 2 turns', $page['body']);
            $this->assertContains('Turn report', $page['body']);
            $this->assertContains('<li>Focus: Farm (2 turns).</li>', $page['body'], 'the report names the focus');
            $this->assertContains('Taxes brought in', $page['body']);
            $this->assertContains('48 of 100', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/turns', ['action' => 'farm', 'times' => '99']);
            $this->assertContains('That takes 99 turns and you have 48', $page['body']);

            // ... builds, trains and releases ...
            $page = $this->submit($http, '/empire', '/empire/build', ['building' => 'temple', 'count' => '1']);
            $this->assertContains('You cannot build Temple: it needs another building first', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/build', ['building' => 'house', 'count' => '1']);
            $this->assertContains('Built 1 House', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/train', ['unit' => 'soldier', 'count' => '2']);
            $this->assertContains('Trained 2 Soldier', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/release', ['unit' => 'soldier', 'count' => '1']);
            $this->assertContains('Released 1 Soldier', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/train', ['unit' => 'archer', 'count' => '1']);
            $this->assertContains('Your race cannot train Archer', $page['body']);

            // ... buys land and sets the tax rate.
            $this->assertContains('100 acres for sale', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/land', ['land_type' => 'hills', 'acres' => '2']);
            $this->assertContains('Bought 2 acres of Hills', $page['body']);
            $this->assertContains('98 acres for sale', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/tax', ['rate' => '35']);
            $this->assertContains('The tax rate is now 35%', $page['body']);
            $page = $this->submit($http, '/empire', '/empire/tax', ['rate' => '90']);
            $this->assertContains('from 0% to 50%', $page['body']);

            // A forged form changes nothing.
            $forged = $http->request('POST', '/empire/build', ['csrf_token' => str_repeat('0', 64), 'building' => 'house', 'count' => '1']);
            $this->assertSame(303, $forged['status']);
            $this->assertContains('The form expired', $http->request('GET', '/empire')['body']);

            $rankings = $http->request('GET', '/rankings');
            $this->assertContains('Annwood', $rankings['body']);
            $this->assertContains('Spring Round', $rankings['body']);
            $news = $http->request('GET', '/news');
            $this->assertContains('The realm of Annwood was founded', $news['body']);
            $this->assertContains('Annwood', $http->request('GET', '/')['body'], 'top empires on the front page');

            // Sign out, and back in.
            $out = $http->request('POST', '/logout', ['csrf_token' => HttpServer::csrf($http->request('GET', '/empire')['body'])]);
            $this->assertSame(303, $out['status']);
            $this->assertSame(303, $http->request('GET', '/empire')['status']);
            $csrf = HttpServer::csrf($http->request('GET', '/login')['body']);
            $this->assertSame(401, $http->request('POST', '/login', ['csrf_token' => $csrf, 'login' => 'ann', 'password' => 'wrong-pass'])['status']);
            $back = $http->request('POST', '/login', ['csrf_token' => $csrf, 'login' => 'ann@example.test', 'password' => 'password-123']);
            $this->assertSame(303, $back['status']);
            $page = $http->request('GET', '/empire');
            $this->assertSame(200, $page['status']);
            $this->assertContains('Annwood', $page['body']);
            $this->assertContains('You built 1 House', $page['body'], 'the empire news');

            // Cron hands out a turn.
            $cron = $http->request('GET', '/webcron.php?key=' . str_repeat('k', 32));
            $this->assertSame(200, $cron['status']);
        } finally {
            $http->stop();
        }
    }
}
