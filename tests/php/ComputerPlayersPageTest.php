<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * The computer players over HTTP (#73, batch 1), on a server running the `hearthvale` ruleset: the admin's Computer players page (list, add,
 * wake now, remove, settings), the disclosure line on the front page and the Round page, the marks on the admin's player pages, and
 * the sign-in that refuses a computer account. Needs the test database server.
 */
final class ComputerPlayersPageTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_computerpage_' . bin2hex(random_bytes(4)) . '.php';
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

    /** @return array<string,string> */
    private static function settingsForm(int $target, bool $disclosure, bool $attackable): array
    {
        return ['target' => (string)$target, 'batch' => '5', 'max_actions' => '40', 'model' => '', 'mix_builder' => '3', 'mix_raider' => '2',
            'mix_trader' => '2', 'mix_turtle' => '2', 'difficulties_easy' => '2', 'difficulties_normal' => '3', 'difficulties_hard' => '1']
            + ($disclosure ? ['disclosure' => '1'] : []) + ($attackable ? ['attackable' => '1'] : []);
    }

    public function testTheAdminsPageTheDisclosureAndTheRefusedSignIn(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Bot Round', 'days' => '14']);

            // empty: the page, its menu entry and its settings
            $page = $admin->request('GET', '/admin/computer-players');
            $this->assertSame(200, $page['status']);
            $this->assertContains('<h1>Computer players</h1>', $page['body']);
            $this->assertContains('There are no computer players yet.', $page['body']);
            $this->assertContains('<a href="/admin/computer-players"', $page['body'], 'in the admin menu');
            $this->assertContains('action="/admin/computer-players/settings"', $page['body']);
            foreach (['drift_hours' => '2', 'length_percent' => '40', 'session_drift' => '2', 'day_off_percent' => '14', 'extra_percent' => '20'] as $field => $default) {
                $this->assertContains('name="' . $field . '" type="number"', $page['body'], "the form has $field");
                $this->assertSame(1, preg_match('/name="' . $field . '" type="number" min="\d+" max="\d+" value="' . $default . '"/', $page['body']), "$field shows its default");
            }
            $this->assertNotContains('played by the computer', $visitor->request('GET', '/')['body'], 'nothing to disclose yet');

            // add one by hand
            $added = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/add', ['personality' => 'builder', 'difficulty' => 'hard']);
            $this->assertContains('A computer player was added.', $added['body']);
            $this->assertContains('<td>builder</td>', $added['body']);
            $this->assertContains('<td>hard</td>', $added['body']);
            $this->assertContains('none yet; it rolls one at its next wake', $added['body'], 'a new player has no plan before its first wake');
            $this->assertSame(1, preg_match('#/admin/computer-players/(\d+)/wake#', $added['body'], $id));
            $this->assertSame(1, preg_match('#<a href="/admin/players/' . $id[1] . '">([^<]+)</a>#', $added['body'], $name));

            // the line on the front page and the Round page, which never names anyone
            $home = $visitor->request('GET', '/')['body'];
            $this->assertContains('Some of the realms in this game are played by the computer.', $home);
            $this->assertNotContains($name[1], $home);
            $this->assertContains('played by the computer', $visitor->request('GET', '/round')['body']);
            $saved = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/settings', self::settingsForm(2, false, false));
            $this->assertContains('The settings were saved.', $saved['body']);
            $tuned = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/settings', ['drift_hours' => '3', 'day_off_percent' => '10'] + self::settingsForm(2, false, false));
            $this->assertContains('The settings were saved.', $tuned['body']);
            $this->assertSame(1, preg_match('/name="drift_hours" type="number" min="0" max="6" value="3"/', $tuned['body']), 'the rhythm settings are saved and shown');
            $this->assertSame(1, preg_match('/name="day_off_percent" type="number" min="0" max="50" value="10"/', $tuned['body']));
            $badRhythm = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/settings', ['day_off_percent' => '90'] + self::settingsForm(2, false, false));
            $this->assertContains('Nothing was saved', $badRhythm['body'], 'a day off rate over 50 per cent is refused');
            $this->assertNotContains('played by the computer', $visitor->request('GET', '/')['body'], 'the admin switched the line off');
            $bad = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/settings', ['target' => '-5'] + self::settingsForm(2, true, true));
            $this->assertContains('Nothing was saved', $bad['body']);

            // marked on the admin's player pages, and nobody can sign in as it
            $this->assertContains('(computer player)', $admin->request('GET', '/admin/players')['body']);
            $this->assertContains('This is a computer player', $admin->request('GET', '/admin/players/' . $id[1])['body']);
            $csrf = HttpServer::csrf($visitor->request('GET', '/login')['body']);
            $login = $visitor->request('POST', '/login', ['csrf_token' => $csrf, 'login' => $name[1], 'password' => '']);
            $this->assertTrue($login['status'] !== 303 || !str_contains((string)($login['headers']['location'] ?? ''), '/empire'), 'the sign-in is refused');
            $this->assertNotContains('Sign out', $visitor->request('GET', '/')['body'], 'and nothing is signed in');

            // wake it, then remove it
            $woke = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/' . $id[1] . '/wake', []);
            $this->assertSame(1, preg_match('/It (played \d+ moves?[;.]|found nothing to play|did not play|stopped)/', $woke['body']), 'a wake reports what happened');
            $this->assertSame(1, preg_match('/\d{4}-\d{2}-\d{2} \([A-Za-z_]+\/[A-Za-z_]+\): (plays from \d\d:\d\d to \d\d:\d\d|a day off)/', $woke['body']), 'and the page tells the day\'s plan in plain words');
            $gone = $this->submit($admin, '/admin/computer-players', '/admin/computer-players/' . $id[1] . '/remove', []);
            $this->assertContains('The computer player was removed', $gone['body']);
            $this->assertContains('There are no computer players yet.', $gone['body']);

            // the log keeps what the admin did
            $log = $admin->request('GET', '/admin/players/' . $id[1])['body'];
            $this->assertContains('computer.add', $log);
            $this->assertContains('computer.remove', $log);
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }

    /** An unexpected failure while adding is shown on the page as an error, with no account left behind, not as the generic 500. */
    public function testAnUnexpectedFailureWhileAddingShowsAnErrorAndLeavesNothing(): void
    {
        $admin = $this->server();
        $db = new Database(['database' => DbTestCase::serverSettings() + ['database' => (string)self::$dbName]] + Config::load());
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Failing Round', 'days' => '14']);
            $before = (int)$db->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1');
            $db->execute('CREATE TRIGGER trg_page_refuse BEFORE INSERT ON computer_players FOR EACH ROW
                SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'refused by the test\'');
            try {
                $csrf = HttpServer::csrf($admin->request('GET', '/admin/computer-players')['body']);
                $posted = $admin->request('POST', '/admin/computer-players/add', ['csrf_token' => $csrf, 'personality' => 'random', 'difficulty' => 'random']);
                $this->assertSame(303, $posted['status'], 'a redirect back to the page, not a 500');
                $page = $admin->request('GET', $posted['headers']['location'] ?? '/');
            } finally {
                $db->execute('DROP TRIGGER trg_page_refuse');
            }
            $this->assertSame(200, $page['status']);
            $this->assertContains('A computer player could not be added', $page['body']);
            $this->assertContains('refused by the test', $page['body'], 'the admin is told what went wrong');
            $this->assertSame($before, (int)$db->fetchValue('SELECT COUNT(*) FROM users WHERE computer = 1'), 'no account was left behind');
        } finally {
            $admin->stop();
            $db->disconnect();
        }
    }
}
