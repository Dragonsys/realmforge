<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * Players as admins over HTTP in PHP's built-in server, on a server running the `test` ruleset (see PlayerAdminsTest for the
 * services): the sign-in of a player with a role, which pages each role may open and which the menu and the player editor
 * (one form, `POST /admin/players/{id}`) show and accept, who may give a role, the account asked on every request, a player above
 * the admin's role out of reach, and the admin log naming the admin. Needs the test database server (DbTestCase).
 */
final class PlayerAdminsFlowTest extends TestCase
{
    private const SERVER_PASSWORD = 'admin-pass-123';
    private const REFUSED = 'Your admin role does not allow that.';
    private const NOT_ALLOWED = 'Your admin role does not allow that change: nothing was saved.';
    private const OUTRANKED = 'admin role is above yours';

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
        self::$localConfig = sys_get_temp_dir() . '/rf_admins_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash(self::SERVER_PASSWORD, PASSWORD_BCRYPT), 'admin_login_attempts' => 3],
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

    public function setUp(): void
    {
        $this->db()->execute('DELETE FROM rate_limits');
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
        $posted = $this->post($http, $page, $action, $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** Post a form and return the answer itself, without following it. @param array<string,mixed> $fields */
    private function post(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        return $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
    }

    /** Sign in with the server password. */
    private function serverSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => self::SERVER_PASSWORD]);
    }

    /** The player signed in to the game types their own password at the admin sign-in. */
    private function playerSignIn(HttpServer $http, string $password = 'password-123'): array
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        return $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'mode' => 'player', 'own_password' => $password]);
    }

    /**
     * A player signs up on a new browser (and founds an empire when $empire is given); the role is set in the database.
     * @return array{0:HttpServer, 1:int} the browser and the account id
     */
    private function member(string $name, ?string $role, ?string $empire = null): array
    {
        $this->db()->execute('DELETE FROM rate_limits'); // a few sign-ups an hour per address
        $http = $this->server();
        $this->submit($http, '/signup', '/signup', ['username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        if ($empire !== null) {
            $this->submit($http, '/empire', '/empire/new', ['name' => $empire, 'race' => 'human']);
        }
        $id = (int)$this->db()->fetchValue('SELECT user_id FROM users WHERE username = :n', ['n' => $name]);
        if ($role !== null) {
            $this->db()->execute('UPDATE users SET admin_role = :r WHERE user_id = :id', ['r' => $role, 'id' => $id]);
        }
        return [$http, $id];
    }

    /**
     * A member with a role, signed in to the admin panel.
     * @return array{0:HttpServer, 1:int}
     */
    private function admin(string $name, string $role): array
    {
        [$http, $id] = $this->member($name, $role);
        $this->assertSame(303, $this->playerSignIn($http)['status'], "$name signs in as $role");
        return [$http, $id];
    }

    private function ensureRound(HttpServer $boss): void
    {
        if ($this->db()->fetchValue("SELECT 1 FROM rounds WHERE status = 'active'") === null) {
            $this->submit($boss, '/admin', '/admin/rounds', ['name' => 'Spring Round', 'days' => '14']);
        }
    }

    /** A round runs, so that members can found empires. */
    private function startRound(): void
    {
        $boss = $this->server();
        try {
            $this->serverSignIn($boss);
            $this->ensureRound($boss);
        } finally {
            $boss->stop();
        }
    }

    /**
     * True when the request was refused for the role: sent back to the dashboard, which shows the note.
     * @param array<string,mixed> $fields
     */
    private function refused(HttpServer $http, string $method, string $path, array $fields = []): bool
    {
        $r = $method === 'GET' ? $http->request('GET', $path) : $this->post($http, '/admin/players', $path, $fields);
        if ([$r['status'], $r['headers']['location'] ?? ''] !== [303, '/admin']) {
            return false;
        }
        return str_contains($http->request('GET', '/admin')['body'], self::REFUSED);
    }

    private function logRows(): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM admin_log');
    }

    /** @return list<int> the admin account ids of a player's log rows, oldest first (0 for the server password) */
    private function actors(int $userId): array
    {
        return array_map(static fn(array $r): int => (int)$r['admin_user_id'],
            $this->db()->fetchAll('SELECT admin_user_id FROM admin_log WHERE user_id = :u ORDER BY log_id', ['u' => $userId]));
    }

    // ------------------------------------------------------------------ signing in

    public function testAPlayerWithARoleSignsInWithTheirOwnPassword(): void
    {
        $stop = [];
        try {
            // no game session: the server password only, and a note for the others
            $nobody = $stop[] = $this->server();
            $page = $nobody->request('GET', '/admin/login');
            $this->assertContains('name="password"', $page['body'], 'the server password is always offered');
            $this->assertContains('Admins who play sign in to the game first', $page['body']);
            $this->assertNotContains('name="own_password"', $page['body']);
            $refused = $this->playerSignIn($nobody);
            $this->assertSame(403, $refused['status']);
            $this->assertContains('Sign in to the game first', $refused['body']);

            // a player with no role
            [$plain] = $this->member('plainjane', null);
            $stop[] = $plain;
            $page = $plain->request('GET', '/admin/login');
            $this->assertNotContains('name="own_password"', $page['body'], 'no form for a player with no role');
            $refused = $this->playerSignIn($plain);
            $this->assertSame(403, $refused['status']);
            $this->assertContains('This player is not an admin.', $refused['body']);
            $this->assertSame('/admin/login', $plain->request('GET', '/admin')['headers']['location'] ?? '');
            $this->assertNotContains('href="/admin/login"', $plain->request('GET', '/')['body'], 'no Admin link in the game header');

            // a moderator: the form, a wrong password, then the right one
            [$mod] = $this->member('modmaude', 'moderator');
            $stop[] = $mod;
            $this->assertContains('href="/admin/login"', $mod->request('GET', '/')['body'], 'the game header links a player with a role to the admin sign-in');
            $page = $mod->request('GET', '/admin/login');
            $this->assertContains('Sign in as modmaude', $page['body']);
            $this->assertContains('name="own_password"', $page['body']);
            $this->assertContains('name="password"', $page['body'], 'and the server password below it');
            $wrong = $this->playerSignIn($mod, 'password-124');
            $this->assertSame(401, $wrong['status']);
            $this->assertContains('That is not your password.', $wrong['body']);
            $this->assertSame(303, $mod->request('GET', '/admin')['status'], 'still signed out');
            $ok = $this->playerSignIn($mod);
            $this->assertSame([303, '/admin'], [$ok['status'], $ok['headers']['location'] ?? '']);
            $dash = $mod->request('GET', '/admin');
            $this->assertSame(200, $dash['status']);
            $this->assertContains('(modmaude (Moderator))', $dash['body'], 'the header says who is signed in');
            $this->assertSame('/admin', $mod->request('GET', '/admin/login')['headers']['location'] ?? '', 'already signed in');

            // the server password shows as such
            $boss = $stop[] = $this->server();
            $this->serverSignIn($boss);
            $this->assertContains('(server password)', $boss->request('GET', '/admin')['body']);

            // signing out of the panel keeps the game session; the form is offered again
            $this->submit($mod, '/admin', '/admin/logout', []);
            $this->assertSame('/admin/login', $mod->request('GET', '/admin')['headers']['location'] ?? '');
            $this->assertContains('Sign in as modmaude', $mod->request('GET', '/admin/login')['body']);
        } finally {
            foreach ($stop as $s) {
                $s->stop();
            }
        }
    }

    public function testWrongPasswordsAreRateLimitedPerClientAddress(): void
    {
        [$mod] = $this->member('limitlars', 'moderator');
        $boss = $this->server();
        try {
            for ($i = 0; $i < 3; $i++) {
                $this->assertSame(401, $this->playerSignIn($mod, "wrong-$i")['status']);
            }
            $throttled = $this->playerSignIn($mod);
            $this->assertSame(429, $throttled['status'], 'the right password is not tried once the count is used up');
            $this->assertContains('Too many failed attempts', $throttled['body']);
            $this->assertSame(303, $mod->request('GET', '/admin')['status']);
            // the server password shares the count
            $csrf = HttpServer::csrf($boss->request('GET', '/admin/login')['body']);
            $this->assertSame(429, $boss->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => self::SERVER_PASSWORD])['status']);
        } finally {
            $boss->stop();
            $mod->stop();
        }
    }

    // ------------------------------------------------------------------ what each role may open

    public function testAModeratorHasTheirPagesAndNoOthers(): void
    {
        $this->startRound();
        $boss = $this->server();
        [$mod, $modId] = $this->admin('modmarvin', 'moderator');
        [$player, $victim] = $this->member('victimvic', null, 'Victoria');
        try {
            $this->serverSignIn($boss);
            $this->ensureRound($boss);
            $dash = $mod->request('GET', '/admin')['body'];
            foreach (['href="/admin/players"', 'href="/admin/announcements"'] as $text) {
                $this->assertContains($text, $dash);
            }
            foreach (['/admin/settings', '/admin/backups', '/admin/modules', '/admin/ruleset', '/admin/privacy', '/admin/navigation',
                '/admin/game-list', '/admin/map'] as $page) {
                $this->assertNotContains("href=\"$page\"", $dash, "the menu hides $page");
            }
            foreach (['/admin/rounds', '/admin/migrate', '/admin/tasks/'] as $action) {
                $this->assertNotContains("action=\"$action", $dash, "no form for $action");
            }
            $this->assertNotContains('Run now', $dash);
            $this->assertNotContains('End the round now', $dash);

            // pages above the role are sent back to the dashboard with a note
            foreach (['/admin/settings', '/admin/backups', '/admin/modules', '/admin/ruleset', '/admin/navigation', '/admin/privacy',
                '/admin/game-list', '/admin/backups/x.sql.gz'] as $page) {
                $this->assertTrue($this->refused($mod, 'GET', $page), "GET $page is refused");
            }
            $round = (int)$this->db()->fetchValue("SELECT round_id FROM rounds WHERE status = 'active'");
            $base = "/admin/players/$victim";
            $before = $this->logRows();
            foreach ([['/admin/settings', ['rounds__days' => '30']], ['/admin/backups', []], ['/admin/migrate', []],
                ['/admin/rounds', ['name' => 'Sneaky', 'days' => '5']], ["/admin/rounds/$round/end", ['confirm' => '1']],
                ['/admin/tasks/backup/run', []], ['/admin/modules/chronicle/install', []], ['/admin/privacy/en', []]] as [$action, $fields]) {
                $this->assertTrue($this->refused($mod, 'POST', $action, $fields), "POST $action is refused");
            }
            $this->assertSame($before, $this->logRows(), 'nothing was changed or logged');
            $this->assertSame('active', $this->db()->fetchValue('SELECT status FROM rounds WHERE round_id = :r', ['r' => $round]));
            $this->assertNull($this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $victim]));
            $this->assertSame('Victoria', $this->db()->fetchValue('SELECT name FROM empires WHERE user_id = :id', ['id' => $victim]));

            // the player editor: the one form, with the parts a moderator may use and not the others
            $page = $mod->request('GET', $base);
            $this->assertSame(200, $page['status']);
            foreach (['<form method="post" action="' . $base . '" ', 'name="username"', 'name="banned"', 'name="locked_until"',
                'name="sign_out"', 'name="reason"', 'Save changes', 'Victoria', "Editing the player's game is for a gamemaster"] as $text) {
                $this->assertContains($text, $page['body']);
            }
            foreach (['name="reset_password"', 'Reset the password', 'name="admin_role"', 'name="game[', 'End protection now'] as $text) {
                $this->assertNotContains($text, $page['body'], "a moderator's editor has no $text");
            }

            // a crafted post for what the form does not offer is refused as a whole, with nothing saved
            foreach ([['reset_password' => '1'], ['game' => ['name' => 'Hijacked']], ['game' => ['turns' => '99']],
                ['username' => 'Renamed Anyway', 'reset_password' => '1'], ['banned' => '1', 'game' => ['name' => 'Hijacked']]] as $fields) {
                $page = $this->submit($mod, $base, $base, $fields + ['reason' => 'crafted']);
                $this->assertContains(self::NOT_ALLOWED, $page['body'], json_encode($fields) ?: '');
            }
            foreach ([['admin_role' => 'admin'], ['admin_role' => 'moderator', 'username' => 'RenamedAnyway']] as $fields) {
                $page = $this->submit($mod, $base, $base, $fields + ['reason' => 'crafted']);
                $this->assertContains('Only the server password can give or take away an admin role.', $page['body'], json_encode($fields) ?: '');
            }
            $this->assertSame($before, $this->logRows(), 'nothing was logged');
            $this->assertSame(['victimvic', 0], [$this->db()->fetchValue('SELECT username FROM users WHERE user_id = :id', ['id' => $victim]),
                (int)$this->db()->fetchValue('SELECT banned FROM users WHERE user_id = :id', ['id' => $victim])]);
            $this->assertNull($this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $victim]));
            $this->assertSame('Victoria', $this->db()->fetchValue('SELECT name FROM empires WHERE user_id = :id', ['id' => $victim]));
            $this->assertSame(0, (int)$this->db()->fetchValue('SELECT session_version FROM users WHERE user_id = :id', ['id' => $victim]), 'no password reset');

            // and what it may use works, in one save, and the log names the moderator
            $this->assertSame(200, $mod->request('GET', '/admin/players')['status']);
            $this->assertSame(200, $mod->request('GET', '/admin/announcements')['status']);
            $page = $this->submit($mod, '/admin/announcements', '/admin/announcements', ['message' => 'Quiet hours tonight.', 'hours' => '2']);
            $this->assertContains('The announcement is up.', $page['body']);
            $page = $this->submit($mod, $base, $base, ['username' => 'Victor Vic', 'banned' => '1', 'reason' => 'botting']);
            $this->assertContains('The player is now called Victor Vic.', $page['body']);
            $this->assertContains('The player is banned.', $page['body']);
            $this->assertContains('modmarvin', $page['body'], 'the history names the admin');
            $this->assertSame([$modId, $modId], $this->actors($victim));
            $page = $this->submit($mod, $base, $base, ['banned' => '0', 'reason' => 'appeal']);
            $this->assertContains('The ban is lifted.', $page['body']);
            $page = $this->submit($mod, $base, $base, ['sign_out' => '1', 'reason' => 'shared computer']);
            $this->assertContains('signed out everywhere', $page['body']);
            $this->assertSame([$modId, $modId, $modId, $modId], $this->actors($victim));

            // the Players list's quick forms log the moderator too
            $page = $this->submit($mod, '/admin/players', "$base/ban", ['reason' => 'spam']);
            $this->assertContains('The player is banned.', $page['body']);
            $page = $this->submit($mod, '/admin/players', "$base/unban", ['reason' => 'sorry']);
            $this->assertContains('The ban is lifted.', $page['body']);
            $this->assertSame([$modId, $modId, $modId, $modId, $modId, $modId], $this->actors($victim));
        } finally {
            $boss->stop();
            $mod->stop();
            $player->stop();
        }
    }

    public function testAGamemasterAddsTheGameButNotTheServer(): void
    {
        $this->startRound();
        $boss = $this->server();
        [$gm, $gmId] = $this->admin('gamegreta', 'gamemaster');
        [$player, $target] = $this->member('targettom', null, 'Tomland');
        try {
            $this->serverSignIn($boss);
            $this->ensureRound($boss);
            $dash = $gm->request('GET', '/admin')['body'];
            $this->assertContains('Run now', $dash);
            $this->assertContains('End the round now', $dash);
            $this->assertNotContains('href="/admin/settings"', $dash);
            $this->assertNotContains('href="/admin/modules"', $dash);
            foreach (['/admin/settings', '/admin/backups', '/admin/modules', '/admin/ruleset', '/admin/privacy'] as $page) {
                $this->assertTrue($this->refused($gm, 'GET', $page), "GET $page is still refused");
            }
            $this->assertTrue($this->refused($gm, 'POST', '/admin/migrate'));
            $this->assertTrue($this->refused($gm, 'POST', '/admin/backups'));

            $base = "/admin/players/$target";
            $page = $gm->request('GET', $base);
            foreach (['name="username"', 'name="reset_password"', 'name="game[name]"', 'name="game[amount][resources][gold]"', 'name="game[turns]"'] as $text) {
                $this->assertContains($text, $page['body']);
            }
            foreach (['name="admin_role"', "Editing the player's game is for a gamemaster"] as $text) {
                $this->assertNotContains($text, $page['body'], "a gamemaster's editor has no $text");
            }
            // a role is the server password's to give, with nothing else saved
            $page = $this->submit($gm, $base, $base, ['admin_role' => 'moderator', 'game' => ['name' => 'Tomland III'], 'reason' => 'sneaky']);
            $this->assertContains('Only the server password can give or take away an admin role.', $page['body']);
            $this->assertSame('Tomland', $this->db()->fetchValue('SELECT name FROM empires WHERE user_id = :id', ['id' => $target]));
            $this->assertNull($this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $target]));
            // the empire and a password reset, in one save
            $page = $this->submit($gm, $base, $base, ['game' => ['name' => 'Tomland II'], 'reset_password' => '1', 'reason' => 'asked, and forgot it']);
            $this->assertContains('The empire is now called Tomland II.', $page['body']);
            $this->assertContains('The password is reset', $page['body']);
            $this->assertContains('This is the only time the password is shown', $page['body']);
            $this->assertSame([$gmId, $gmId], $this->actors($target));
            // the task forms are theirs
            $page = $this->submit($gm, '/admin', '/admin/tasks/backup/run', []);
            $this->assertNotContains(self::REFUSED, $page['body']);
        } finally {
            $boss->stop();
            $gm->stop();
            $player->stop();
        }
    }

    public function testAnAdminRolePlayerHasEveryPageButCannotGiveRoles(): void
    {
        [$adm, $admId] = $this->admin('adminada', 'admin');
        [$player, $other] = $this->member('otherowen', null);
        try {
            $dash = $adm->request('GET', '/admin')['body'];
            foreach (['/admin/settings', '/admin/backups', '/admin/modules', '/admin/ruleset', '/admin/privacy'] as $page) {
                $this->assertContains("href=\"$page\"", $dash, "the menu shows $page");
                $this->assertSame(200, $adm->request('GET', $page)['status'], "$page opens");
            }
            $this->assertContains('(adminada (Administrator))', $dash);
            $base = "/admin/players/$other";
            $body = $adm->request('GET', $base)['body'];
            $this->assertNotContains('name="admin_role"', $body, 'no role select');
            $this->assertContains('name="reset_password"', $body);
            $page = $this->submit($adm, $base, $base, ['admin_role' => 'admin', 'reason' => 'sneaky']);
            $this->assertContains('Only the server password can give or take away an admin role.', $page['body']);
            $page = $this->submit($adm, "/admin/players/$admId", "/admin/players/$admId", ['admin_role' => 'none', 'reason' => 'drop myself']);
            $this->assertContains('Nobody can change their own admin role.', $page['body']);
            $this->assertNull($this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $other]));
            $this->assertSame('admin', $this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $admId]));
        } finally {
            $adm->stop();
            $player->stop();
        }
    }

    // ------------------------------------------------------------------ giving roles

    public function testOnlyTheServerPasswordGivesRolesFromThePlayerEditor(): void
    {
        $boss = $this->server();
        [$player, $id] = $this->member('rolerita', null);
        try {
            $this->serverSignIn($boss);
            $base = "/admin/players/$id";
            $page = $boss->request('GET', $base);
            $this->assertContains('name="admin_role"', $page['body'], 'the role select is in the one form');
            $this->assertContains('<option value="none" selected>', $page['body']);
            foreach (['moderator', 'gamemaster', 'admin'] as $role) {
                $this->assertContains("<option value=\"$role\"", $page['body']);
            }
            $this->assertContains('name="reset_password"', $page['body']);
            $this->assertContains('name="username"', $page['body']);
            $page = $this->submit($boss, $base, $base, ['admin_role' => 'moderator', 'reason' => '  ']);
            $this->assertContains('Give a reason', $page['body']);
            $page = $this->submit($boss, $base, $base, ['admin_role' => 'owner', 'reason' => 'bad']);
            $this->assertContains('That is not an admin role.', $page['body']);
            $page = $this->submit($boss, $base, $base, ['admin_role' => 'none', 'reason' => 'nothing to change']);
            $this->assertContains('Nothing to change.', $page['body'], 'the role as it is counts as no change');
            $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM admin_log WHERE user_id = :u', ['u' => $id]));

            $page = $this->submit($boss, $base, $base, ['admin_role' => 'gamemaster', 'reason' => 'runs the weekend rounds']);
            $this->assertContains('The admin role is now Gamemaster.', $page['body']);
            $this->assertContains('<option value="gamemaster" selected>', $page['body']);
            foreach (['Changed the admin role', 'admin role: none to gamemaster', 'runs the weekend rounds', 'server password'] as $text) {
                $this->assertContains($text, $page['body']);
            }
            $this->assertContains('Gamemaster', $boss->request('GET', '/admin/players?q=roler')['body'], 'the list shows the role');
            $row = $this->db()->fetchOne('SELECT admin_user_id, action FROM admin_log WHERE user_id = :u', ['u' => $id]) ?? [];
            $this->assertSame([null, 'player.role'], [$row['admin_user_id'], $row['action']]);
            // the role is one part of the form: with another change, one reason, one transaction, a row each
            $page = $this->submit($boss, $base, $base, ['admin_role' => 'none', 'username' => 'Rita Role', 'reason' => 'stepped down']);
            $this->assertContains('The admin role is taken away.', $page['body']);
            $this->assertContains('The player is now called Rita Role.', $page['body']);
            $this->assertContains('admin role: gamemaster to none', $page['body']);
            $this->assertNull($this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $id]));
            $this->assertSame(['player.role', 'player.rename', 'player.role'], array_column(
                $this->db()->fetchAll('SELECT action FROM admin_log WHERE user_id = :u ORDER BY log_id', ['u' => $id]), 'action'));
            // a refused part keeps nothing, the role included
            $page = $this->submit($boss, $base, $base, ['admin_role' => 'moderator', 'username' => 'x', 'reason' => 'too short a name']);
            $this->assertNull($this->db()->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $id]));
            $this->assertSame(3, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM admin_log WHERE user_id = :u', ['u' => $id]));
        } finally {
            $boss->stop();
            $player->stop();
        }
    }

    // ------------------------------------------------------------------ the account is asked on every request

    public function testTheAdminSessionEndsWhenTheAccountChanges(): void
    {
        $boss = $this->server();
        try {
            $this->serverSignIn($boss);
            foreach (['role taken away', 'banned', 'locked', 'signed out everywhere', 'password reset', 'signed out of the game'] as $n => $case) {
                [$gm, $id] = $this->admin("endedeve$n", 'gamemaster');
                try {
                    $base = "/admin/players/$id";
                    $this->assertSame(200, $gm->request('GET', '/admin')['status'], "$case: in");
                    match ($case) {
                        'role taken away' => $this->submit($boss, $base, $base, ['admin_role' => 'none', 'reason' => 'test']),
                        'banned' => $this->submit($boss, $base, $base, ['banned' => '1', 'reason' => 'test']),
                        'locked' => $this->submit($boss, $base, $base, ['locked_until' => gmdate('Y-m-d\TH:i', time() + 86400), 'reason' => 'test']),
                        'signed out everywhere' => $this->submit($boss, $base, $base, ['sign_out' => '1', 'reason' => 'test']),
                        'password reset' => $this->submit($boss, $base, $base, ['reset_password' => '1', 'reason' => 'test']),
                        default => $this->submit($gm, '/admin', '/logout', []),
                    };
                    $r = $gm->request('GET', '/admin');
                    $this->assertSame([303, '/admin/login'], [$r['status'], $r['headers']['location'] ?? ''], "$case: out at the next request");
                    $r = $gm->request('GET', '/admin/players');
                    $this->assertSame([303, '/admin/login'], [$r['status'], $r['headers']['location'] ?? ''], "$case: and from every page");
                } finally {
                    $gm->stop();
                }
            }

            // signing in to the game again does not bring an admin session back
            [$mod] = $this->admin('returnrex', 'moderator');
            try {
                $this->submit($mod, '/admin', '/logout', []);
                $csrf = HttpServer::csrf($mod->request('GET', '/login')['body']);
                $mod->request('POST', '/login', ['csrf_token' => $csrf, 'login' => 'returnrex', 'password' => 'password-123']);
                $this->assertSame(303, $mod->request('GET', '/admin')['status'], 'a new game session is not an admin session');
                $this->assertSame(303, $this->playerSignIn($mod)['status'], 'they type their password again');
                $this->assertSame(200, $mod->request('GET', '/admin')['status']);
            } finally {
                $mod->stop();
            }
        } finally {
            $boss->stop();
        }
    }

    public function testADowngradeAppliesAtOnce(): void
    {
        $boss = $this->server();
        [$gm, $id] = $this->admin('downdana', 'gamemaster');
        try {
            $this->serverSignIn($boss);
            $this->ensureRound($boss);
            $this->assertContains('Run now', $gm->request('GET', '/admin')['body']);
            $this->submit($boss, "/admin/players/$id", "/admin/players/$id", ['admin_role' => 'moderator', 'reason' => 'demoted']);
            $dash = $gm->request('GET', '/admin');
            $this->assertSame(200, $dash['status'], 'still signed in, as a moderator');
            $this->assertNotContains('Run now', $dash['body']);
            $this->assertContains('(downdana (Moderator))', $dash['body']);
            $this->assertTrue($this->refused($gm, 'POST', '/admin/tasks/backup/run'));
            $this->assertTrue($this->refused($gm, 'POST', '/admin/rounds', ['name' => 'Sneaky', 'days' => '5']));
        } finally {
            $boss->stop();
            $gm->stop();
        }
    }

    // ------------------------------------------------------------------ a higher role is out of reach

    public function testAdminsCannotChangeAPlayerWhoOutranksThem(): void
    {
        $boss = $this->server();
        [$gm] = $this->admin('lowlena', 'gamemaster');
        [$mod] = $this->admin('lowmilo', 'moderator');
        [$p1, $adminId] = $this->member('highhank', 'admin');
        [$p2, $gmId] = $this->member('midmona', 'gamemaster');
        try {
            $this->serverSignIn($boss);
            $before = $this->logRows();
            $base = "/admin/players/$adminId";
            $page = $gm->request('GET', $base);
            $this->assertSame(200, $page['status'], 'they may look');
            foreach (['above yours', 'highhank', '<h2>History</h2>'] as $text) {
                $this->assertContains($text, $page['body']);
            }
            foreach (['<form method="post" action="' . $base . '"', 'name="username"', 'name="reason"', 'Save changes', 'name="reset_password"',
                'name="game['] as $text) {
                $this->assertNotContains($text, $page['body'], "no $text for a player who outranks the admin");
            }
            foreach ([['reset_password' => '1'], ['username' => 'Hijacked'], ['banned' => '1'], ['sign_out' => '1'], ['game' => ['name' => 'Mine now']]] as $fields) {
                $page = $this->submit($gm, $base, $base, $fields + ['reason' => 'take over']);
                $this->assertContains(self::OUTRANKED, $page['body'], json_encode($fields) ?: '');
            }
            $page = $this->submit($mod, "/admin/players/$gmId", "/admin/players/$gmId", ['banned' => '1', 'reason' => 'abuse']);
            $this->assertContains(self::OUTRANKED, $page['body']);
            $page = $this->submit($mod, '/admin/players', "/admin/players/$gmId/ban", ['reason' => 'abuse']);
            $this->assertContains(self::OUTRANKED, $page['body'], 'the list\'s quick ban too');
            $this->assertSame($before, $this->logRows());
            $this->assertSame(0, (int)$this->db()->fetchValue('SELECT banned FROM users WHERE user_id = :id', ['id' => $gmId]));
            $this->assertSame('highhank', $this->db()->fetchValue('SELECT username FROM users WHERE user_id = :id', ['id' => $adminId]));

            // the same rank, or lower, is fine, and the server password outranks everyone
            $page = $this->submit($gm, "/admin/players/$gmId", "/admin/players/$gmId", ['username' => 'Midmona Two', 'reason' => 'asked']);
            $this->assertContains('The player is now called Midmona Two.', $page['body']);
            $page = $this->submit($boss, $base, $base, ['username' => 'Highhank Two', 'reason' => 'asked']);
            $this->assertContains('The player is now called Highhank Two.', $page['body']);
        } finally {
            $boss->stop();
            $gm->stop();
            $mod->stop();
            $p1->stop();
            $p2->stop();
        }
    }
}
