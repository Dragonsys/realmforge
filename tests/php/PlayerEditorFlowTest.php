<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * The admin's player editor over HTTP in PHP's built-in server, on a server running the `test` ruleset (see PlayerEditorTest
 * for the services): the sign-in and form-token checks, the one form with its one reason, every change of the account half and the
 * empire half saved through it, what a player sees when an admin acts on them, the Players list's quick ban forms, and the page for a
 * player with and without an empire. Needs the test database server (DbTestCase).
 */
final class PlayerEditorFlowTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';
    private static ?Database $db = null;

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
        $result = (new Migrator(self::$db, 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_editor_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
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

    private function db(): Database
    {
        return self::$db ?? throw new \LogicException('No test database');
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    /** Post a form from the page at $page, with its CSRF token; returns the page the redirect leads to. @param array<string,mixed> $fields */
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

    /** Start a round unless one is running. */
    private function ensureRound(HttpServer $admin): void
    {
        if ($this->db()->fetchValue("SELECT 1 FROM rounds WHERE status = 'active'") === null) {
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);
        }
    }

    /** A player signs up (and founds an empire when $empire is given); returns the player's account id. */
    private function signUp(HttpServer $http, string $name, ?string $empire): int
    {
        $this->submit($http, '/signup', '/signup', ['username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        if ($empire !== null) {
            $this->submit($http, '/empire', '/empire/new', ['name' => $empire, 'race' => 'human']);
        }
        return (int)$this->db()->fetchValue('SELECT user_id FROM users WHERE username = :n', ['n' => $name]);
    }

    private function signIn(HttpServer $http, string $login, string $password): array
    {
        $csrf = HttpServer::csrf($http->request('GET', '/login')['body']);
        return $http->request('POST', '/login', ['csrf_token' => $csrf, 'login' => $login, 'password' => $password]);
    }

    /** A sign-in attempt from a browser with no session. */
    private function freshSignIn(string $login, string $password): array
    {
        $http = $this->server();
        try {
            return $this->signIn($http, $login, $password);
        } finally {
            $http->stop();
        }
    }

    /** @return int the empire's gold, read from the database */
    private function gold(string $empire): int
    {
        return (int)$this->db()->fetchValue('SELECT r.amount FROM empire_resources r JOIN empires e ON e.empire_id = r.empire_id
            WHERE e.name = :n AND r.item_key = :k', ['n' => $empire, 'k' => 'gold']);
    }

    private function logRows(int $userId): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM admin_log WHERE user_id = :u', ['u' => $userId]);
    }

    public function testTheEditorIsForAdminsWithAFormToken(): void
    {
        $http = $this->server();
        try {
            $this->assertSame('/admin/login', $http->request('GET', '/admin/players/1')['headers']['location'] ?? '', 'sign-in first');
            foreach (['', '/ban', '/unban'] as $form) {
                $r = $http->request('POST', "/admin/players/1$form", ['reason' => 'x']);
                $this->assertSame([303, '/admin/login'], [$r['status'], $r['headers']['location'] ?? ''], "POST /admin/players/1$form needs the admin");
            }
            $this->adminSignIn($http);
            $this->assertSame(303, $http->request('GET', '/admin/players/999999')['status'], 'an unknown player goes back to the list');
            $this->assertContains('There is no such player.', $http->request('GET', '/admin/players')['body']);
            $this->assertSame(404, $http->request('GET', '/admin/players/abc/def')['status']);
            // the per-change forms of the first design are gone
            foreach (['rename', 'password', 'lock', 'unlock', 'sign-out', 'game/rename', 'game/amounts'] as $gone) {
                $this->assertSame(404, $http->request('POST', "/admin/players/1/$gone", ['reason' => 'x'])['status'], "$gone is not a route");
            }
        } finally {
            $http->stop();
        }
    }

    public function testEditingAnAccountOverHttp(): void
    {
        $admin = $this->server();
        $player = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->ensureRound($admin);
            $id = $this->signUp($player, 'mallory', 'Malland');
            $nobody = $this->signUp($this->server(), 'nobody', null);
            $base = "/admin/players/$id";
            $this->assertSame(200, $player->request('GET', '/empire')['status'], 'the player is signed in');

            // the list links to the editor; the page is one form with one reason at its end, and the email as text only
            $this->assertContains("href=\"$base\"", $admin->request('GET', '/admin/players?q=mal')['body']);
            $page = $admin->request('GET', $base);
            $this->assertSame(200, $page['status']);
            foreach (['Player: mallory', 'mallory@example.test', 'personal information', 'In good standing', 'No admin has changed this player yet',
                'Save changes', "action=\"$base\"", 'value="mallory"'] as $text) {
                $this->assertContains($text, $page['body']);
            }
            $body = $page['body'];
            $this->assertNotContains('name="email"', $body, 'no field changes the email');
            $this->assertSame(404, $admin->request('POST', "$base/email", ['email' => 'x@example.test'])['status'], 'and no route does');
            $this->assertSame(1, substr_count($body, 'name="reason"'), 'one reason field');
            $this->assertSame(1, substr_count($body, 'Save changes'), 'one submit button');
            $this->assertSame(1, preg_match_all('#<form method="post" action="' . preg_quote($base, '#') . '"#', $body), 'one editor form');
            $this->assertNotContains('/rename"', $body);
            $reasonAt = (int)strpos($body, 'name="reason"');
            foreach (['name="username"', 'name="banned"', 'name="locked_until"', 'name="reset_password"', 'name="sign_out"',
                'name="game[name]"', 'name="game[amount][resources][gold]"', 'name="game[turns]"', 'name="game[protection_end]"'] as $field) {
                $this->assertTrue(strpos($body, $field) !== false && strpos($body, $field) < $reasonAt, "$field comes before the reason");
            }
            $this->assertTrue(strpos($body, 'name="reason"') < strpos($body, 'Save changes') && strpos($body, 'Save changes') < strpos($body, '</form>', $reasonAt)
                && strpos($body, '</form>', $reasonAt) < strpos($body, '<h2>History</h2>'), 'the reason, the button, the end of the form, then the history');
            $this->assertSame(1, preg_match('#name="banned" type="checkbox" value="1"\s*>#', $body), 'banned is a checkbox, not ticked');
            $this->assertNotContains('name="unlock"', $body, 'nothing to lift while not locked');

            // a reason is needed; a form without its token runs nothing; nothing changed is an error
            $page = $this->submit($admin, $base, $base, ['username' => 'Mallory Two', 'reason' => '  ']);
            $this->assertContains('Give a reason of 1 to 255 characters.', $page['body']);
            $stale = $admin->request('POST', $base, ['username' => 'Mallory Two', 'reason' => 'no token']);
            $this->assertContains('The form expired', $admin->request('GET', $stale['headers']['location'] ?? '/')['body']);
            $page = $this->submit($admin, $base, $base, ['username' => 'mallory', 'banned' => '0', 'locked_until' => '', 'reason' => 'nothing']);
            $this->assertContains('Nothing to change.', $page['body']);
            $this->assertSame(0, $this->logRows($id));

            // rename: refused when bad or taken, ok otherwise; an email posted along is ignored
            $page = $this->submit($admin, $base, $base, ['username' => 'x', 'reason' => 'short']);
            $this->assertContains('A player name is 3 to 24', $page['body']);
            $page = $this->submit($admin, $base, $base, ['username' => 'Nobody', 'reason' => 'taken']);
            $this->assertContains('That player name is taken.', $page['body']);
            $page = $this->submit($admin, $base, $base, ['username' => 'Mallory Two', 'email' => 'evil@example.test', 'reason' => 'asked by the player']);
            $this->assertContains('The player is now called Mallory Two.', $page['body']);
            $this->assertContains('Player: Mallory Two', $page['body']);
            $this->assertContains('Renamed the player', $page['body']);
            $this->assertContains('username: mallory to Mallory Two', $page['body']);
            $this->assertContains('asked by the player', $page['body']);
            $this->assertSame('mallory@example.test', $this->db()->fetchValue('SELECT email FROM users WHERE user_id = :id', ['id' => $id]));
            $this->assertSame(1, $this->logRows($id));

            // a reset shows the password once; the old one stops working, the open session ends
            $page = $this->submit($admin, $base, $base, ['reset_password' => '1', 'reason' => 'forgot it']);
            $this->assertContains('The new password is shown once', $page['body']);
            $this->assertSame(1, preg_match('#<code>([a-z2-9]{5}-[a-z2-9]{5}-[a-z2-9]{5})</code>#', $page['body'], $found), 'the password is on the page');
            $password = $found[1];
            $again = $admin->request('GET', $base);
            $this->assertNotContains($password, $again['body'], 'shown once');
            $this->assertNotContains('New password', $again['body']);
            $this->assertSame(303, $player->request('GET', '/empire')['status'], 'the open session ended');
            $this->assertSame(401, $this->signIn($player, 'Mallory Two', 'password-123')['status'], 'the old password fails');
            $this->assertSame(303, $this->signIn($player, 'Mallory Two', $password)['status'], 'the new one works');
            $this->assertSame(200, $player->request('GET', '/empire')['status']);
            $dump = (string)json_encode($this->db()->fetchAll('SELECT * FROM admin_log'));
            $this->assertFalse(str_contains($dump, $password), 'the log never holds the password');

            // a save that is refused does not reset the password, and shows no password
            $page = $this->submit($admin, $base, $base, ['reset_password' => '1', 'username' => 'x', 'reason' => 'refused']);
            $this->assertContains('A player name is 3 to 24', $page['body']);
            $this->assertNotContains('New password', $page['body']);
            $this->assertSame(303, $this->freshSignIn('Mallory Two', $password)['status'], 'the password did not change');
            $this->assertSame(2, $this->logRows($id));

            // sign out everywhere
            $this->submit($admin, $base, $base, ['sign_out' => '1', 'reason' => 'shared computer']);
            $this->assertSame(303, $player->request('GET', '/empire')['status']);
            $this->assertSame(303, $this->signIn($player, 'Mallory Two', $password)['status'], 'they may sign in again');

            // a timed lock: refused for a past or bad time, then in force and shown in the form
            $future = gmdate('Y-m-d\TH:i', time() + 2 * 86400);
            $page = $this->submit($admin, $base, $base, ['locked_until' => gmdate('Y-m-d\TH:i', time() - 3600), 'reason' => 'past']);
            $this->assertContains('in the future, no more than 365 days ahead', $page['body']);
            $page = $this->submit($admin, $base, $base, ['locked_until' => 'tomorrow', 'reason' => 'bad']);
            $this->assertContains('in the future, no more than 365 days ahead', $page['body']);
            $page = $this->submit($admin, $base, $base, ['locked_until' => $future, 'reason' => 'cooling off']);
            $this->assertContains('The account is locked until ' . str_replace('T', ' ', $future), $page['body']);
            $this->assertContains('Locked until ' . str_replace('T', ' ', $future), $page['body']);
            $this->assertContains('name="locked_until" type="datetime-local"', $page['body']);
            $this->assertContains('value="' . $future . '"', $page['body']);
            $this->assertContains('name="unlock"', $page['body']);
            $this->assertSame(303, $player->request('GET', '/empire')['status'], 'the open session stops at once');
            $refused = $this->freshSignIn('Mallory Two', $password);
            $this->assertSame(403, $refused['status']);
            $this->assertContains('This account is locked until ' . gmdate('j M H:i', strtotime($future . ' UTC')) . ' UTC', $refused['body']);
            $this->assertSame(401, $this->freshSignIn('Mallory Two', 'wrong-password')['status']);
            $page = $this->submit($admin, $base, $base, ['locked_until' => $future, 'unlock' => '1', 'reason' => 'forgiven']);
            $this->assertContains('The lock is lifted.', $page['body']);
            $this->assertNotContains('name="unlock"', $page['body']);
            $this->assertSame(200, $player->request('GET', '/empire')['status'], 'the session works again once the lock is lifted');
            $this->assertSame(303, $this->freshSignIn('Mallory Two', $password)['status'], 'lifted early');
            // and a lock whose time has passed lifts by itself
            $this->submit($admin, $base, $base, ['locked_until' => $future, 'reason' => 'again']);
            $this->assertSame(403, $this->freshSignIn('Mallory Two', $password)['status']);
            $this->db()->execute('UPDATE users SET locked_until = :t WHERE user_id = :id', ['t' => time() - 5, 'id' => $id]);
            $this->assertSame(303, $this->freshSignIn('Mallory Two', $password)['status'], 'no task needed');
            $this->assertNotContains('<strong>Locked until', $admin->request('GET', $base)['body']);

            // ban with the box (the reason is kept with the ban) and lift it by unticking; a save without the box leaves it alone
            $page = $this->submit($admin, $base, $base, ['banned' => '1', 'reason' => 'botting']);
            $this->assertContains('The player is banned.', $page['body']);
            $this->assertContains('Player: Mallory Two', $page['body']);
            $this->assertSame(1, preg_match('#name="banned" type="checkbox" value="1" checked#', $page['body']), 'the box is ticked now');
            $this->assertContains('botting', $page['body']);
            $this->assertSame(303, $player->request('GET', '/empire')['status']);
            $page = $this->submit($admin, $base, $base, ['banned' => '0', 'reason' => '']);
            $this->assertContains('Give a reason', $page['body']);
            $page = $this->submit($admin, $base, $base, ['banned' => '0', 'reason' => 'appeal']);
            $this->assertContains('The ban is lifted.', $page['body']);
            $this->assertSame(1, preg_match('#name="banned" type="checkbox" value="1"\s*>#', $page['body']), 'and unticked again');

            // the Players list keeps its quick forms: a reason, and back to the list
            $page = $this->submit($admin, '/admin/players', "$base/ban", ['reason' => 'from the list']);
            $this->assertContains('<h1>Players</h1>', $page['body']);
            $this->assertContains('The player is banned.', $page['body']);
            $this->assertContains('from the list', $page['body']);
            $page = $this->submit($admin, '/admin/players', "$base/unban", ['reason' => '']);
            $this->assertContains('Give a reason', $page['body']);
            $page = $this->submit($admin, '/admin/players', "$base/unban", ['reason' => 'back']);
            $this->assertContains('<h1>Players</h1>', $page['body']);
            $this->assertContains('The ban is lifted.', $page['body']);
            $history = $admin->request('GET', $base)['body'];
            foreach (['Banned', 'Lifted the ban', 'Locked the account', 'Lifted the lock', 'Reset the password', 'Signed out everywhere',
                'from the list', 'appeal', '127.0.0.1'] as $text) {
                $this->assertContains($text, $history);
            }

            // a player with no empire has the account half only
            $page = $admin->request('GET', "/admin/players/$nobody");
            $this->assertSame(200, $page['status']);
            $this->assertContains('This player has no empire in the running round.', $page['body']);
            $this->assertNotContains('name="game[', $page['body']);
        } finally {
            $admin->stop();
            $player->stop();
        }
    }

    public function testEditingAnEmpireOverHttp(): void
    {
        $admin = $this->server();
        $player = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->ensureRound($admin);
            $id = $this->signUp($player, 'trader', 'Tradeland');
            $base = "/admin/players/$id";

            $page = $admin->request('GET', $base);
            foreach (['<legend>Empire</legend>', 'Tradeland', 'In play', '20 turns left', 'name="game[amount][resources][gold]"',
                'name="game[amount][state][tax_rate]"', 'name="game[turns]"', 'name="game[name]" value="Tradeland"',
                'name="game[amount][resources][gold]" value="1000"', 'name="game[turns]" value="50"', 'End protection now'] as $text) {
                $this->assertContains($text, $page['body']);
            }
            $this->assertContains('name="game[protection_end]" type="checkbox" value="1">', $page['body'], 'ending protection is a checkbox');
            $this->assertNotContains('Bring back into play', $page['body'], 'only an empire that is out of play offers it');
            $this->assertNotContains('Give protection back', $page['body'], 'protection is whole');

            // one save changes the name, amounts, turns and protection, and says what it did
            $page = $this->submit($admin, $base, $base, ['username' => 'trader', 'game' => ['name' => 'Tradeland II', 'turns' => '100',
                'amount' => ['resources' => ['gold' => '7777', 'food' => '500'], 'state' => ['tax_rate' => '30']], 'protection_end' => '1'],
                'reason' => 'compensation']);
            foreach (['The empire is now called Tradeland II.', 'Saved 2 amounts.', 'Turns are now 100.', 'Protection has ended.'] as $text) {
                $this->assertContains($text, $page['body']);
            }
            $this->assertSame(7777, $this->gold('Tradeland II'));
            $this->assertContains('name: Tradeland to Tradeland II', $page['body']);
            $this->assertContains('resources gold: 1000 to 7777', $page['body']);
            $this->assertContains('Ended early', $page['body']);
            $this->assertNotContains('End protection now', $page['body']);
            $this->assertContains('Give protection back', $page['body']);
            $this->assertContains('name="game[amount][resources][gold]" value="7777"', $page['body'], 'the form shows the new values');
            $this->assertSame(4, $this->logRows($id), 'one row for each change');
            $this->assertSame(['compensation'], array_column($this->db()->fetchAll('SELECT DISTINCT reason FROM admin_log WHERE user_id = :u', ['u' => $id]), 'reason'),
                'the same reason on every row of the save');

            // a save with one refused part keeps nothing of the rest
            foreach ([['resources' => ['mana' => '5']], ['resources' => ['gold' => '-5']], ['state' => ['tax_rate' => '99']], ['gold' => ['x' => '1']]] as $bad) {
                $page = $this->submit($admin, $base, $base, ['username' => 'Trader Two', 'game' => ['name' => 'Elsewhere', 'turns' => '60',
                    'amount' => $bad + ['units' => ['soldier' => '1']]], 'reset_password' => '1', 'reason' => 'bad']);
                $this->assertTrue(str_contains($page['body'], 'is not something this game has') || str_contains($page['body'], 'must be a number from'),
                    'refused: ' . json_encode($bad));
                $this->assertNotContains('New password', $page['body']);
            }
            $this->assertSame(10, (int)$this->db()->fetchValue("SELECT r.amount FROM empire_units r JOIN empires e ON e.empire_id = r.empire_id
                WHERE e.name = 'Tradeland II' AND r.item_key = 'soldier'"), 'a refused save changes nothing');
            $this->assertSame(7777, $this->gold('Tradeland II'));
            $this->assertSame('trader', $this->db()->fetchValue('SELECT username FROM users WHERE user_id = :id', ['id' => $id]));
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM empires WHERE name = 'Elsewhere'"));
            $this->assertSame(4, $this->logRows($id));
            $page = $this->submit($admin, $base, $base, ['game' => ['name' => 'x'], 'reason' => 'bad']);
            $this->assertContains('An empire name is 3 to 32', $page['body']);
            $page = $this->submit($admin, $base, $base, ['game' => ['turns' => '101'], 'reason' => 'too many']);
            $this->assertContains('Turns must be a number from 0 to 100.', $page['body']);
            $page = $this->submit($admin, $base, $base, ['game' => ['protection_restore' => '1', 'protection_end' => '1'], 'reason' => 'both']);
            $this->assertContains('End the protection or give it back, not both.', $page['body']);

            // protection given back with its box
            $page = $this->submit($admin, $base, $base, ['game' => ['protection_restore' => '1'], 'reason' => 'a mistake']);
            $this->assertContains('Protection is back: 20 turns left.', $page['body']);
            $this->assertContains('20 turns left', $page['body']);
            $this->assertNotContains('Give protection back', $page['body']);

            // bring back: only for an empire out of play
            $this->db()->execute("UPDATE empires SET status = 'out', out_at = :t, out_reason = 'admin' WHERE name = 'Tradeland II'", ['t' => time()]);
            $page = $admin->request('GET', $base);
            $this->assertContains('Out of play (out): the administrator ended it', $page['body']);
            $this->assertContains('Bring back into play', $page['body']);
            $page = $this->submit($admin, $base, $base, ['game' => ['return' => '1'], 'reason' => 'it was a mistake']);
            $this->assertContains('The empire is back in play.', $page['body']);
            $this->assertNotContains('Bring back into play', $page['body']);
            $this->assertSame('active', $this->db()->fetchValue("SELECT status FROM empires WHERE name = 'Tradeland II'"));

            // every change is in the history, newest first
            $this->assertSame(6, $this->logRows($id), 'rename, amounts, turns, end, restore and return; the refused saves left nothing');
            $history = $page['body'];
            $this->assertTrue(strpos($history, 'Brought back into play') < strpos($history, 'Renamed the empire'), 'newest first');
            foreach (['Set amounts', 'Set turns', 'Ended protection', 'Gave protection back', 'compensation', 'it was a mistake'] as $text) {
                $this->assertContains($text, $history);
            }
        } finally {
            $admin->stop();
            $player->stop();
        }
    }
}
