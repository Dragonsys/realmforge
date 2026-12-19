<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\PlayerAdmin;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Players;
use RealmForge\Core\RateLimiter;
use RealmForge\Core\Session;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Players as admins (docs/CORE_SPEC.md#admin-sign-in), against a real database: the sign-in of a player with a role (a
 * game session, a role and their own password again, rate-limited), the check of the account on every request, who may give
 * a role, the acting admin in the admin log, and what the admin's role lets them save from the player editor's one form
 * (PlayerAdmin::save()). The pages and menus over HTTP are in PlayerAdminsFlowTest.
 */
final class PlayerAdminsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const ADDRESS = '203.0.113.9';
    private const CLIENT = '198.51.100.7';

    private Clock $clock;
    private Players $players;
    private Session $session;
    private PlayerAuth $playerAuth;
    private AdminAuth $auth;
    private PlayerAdmin $admin;
    private AdminLog $log;

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['users', 'admin_log', 'rate_limits'] as $table) {
            $db->execute("DELETE FROM $table");
        }
        $_SESSION = [];
        $this->clock = new Clock(self::T0);
        $this->players = new Players($db, $this->clock);
        $this->log = new AdminLog($db, $this->clock);
        $this->admin = new PlayerAdmin($db, $this->players, new ApiTokens($db, $this->clock), $this->log);
        $this->browser();
    }

    // ------------------------------------------------------------------ helpers

    /**
     * A browser: its session, and the game's and the admin panel's view of it.
     * @param array<string,mixed> $security
     */
    private function browser(array $security = ['admin_login_attempts' => 3, 'admin_session_lifetime' => 3600]): void
    {
        $_SESSION = [];
        $this->session = new Session();
        $limiter = new RateLimiter($this->db());
        $this->playerAuth = new PlayerAuth($this->session, $this->players, $limiter);
        $this->auth = new AdminAuth($this->session, ['security' => $security + ['admin_password' => password_hash('server-pass', PASSWORD_BCRYPT)]],
            $limiter, $this->playerAuth, $this->players);
    }

    private function player(string $name, ?string $role = null): int
    {
        $id = $this->players->register($name, "$name@example.test", 'password-123');
        if ($role !== null) {
            $this->players->setAdminRole($id, $role);
        }
        return $id;
    }

    /** A new request from the same browser: PlayerAuth and AdminAuth start again from the session. */
    private function nextRequest(): void
    {
        $limiter = new RateLimiter($this->db());
        $this->playerAuth = new PlayerAuth($this->session, $this->players, $limiter);
        $this->auth = new AdminAuth($this->session, ['security' => ['admin_login_attempts' => 3, 'admin_session_lifetime' => 3600,
            'admin_password' => password_hash('server-pass', PASSWORD_BCRYPT)]], $limiter, $this->playerAuth, $this->players);
    }

    /** Sign in to the game and then to the admin panel as the player. */
    private function adminSignIn(int $id): void
    {
        $this->playerAuth->signIn($id);
        $this->assertSame('ok', $this->auth->attemptAsPlayer('password-123', self::CLIENT));
        $this->nextRequest();
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    private function logCount(): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM admin_log');
    }

    // ------------------------------------------------------------------ signing in

    public function testAPlayerAdminNeedsAGameSessionARoleAndTheirOwnPassword(): void
    {
        $ann = $this->player('ann', 'moderator');
        $bob = $this->player('bob');

        $this->assertSame('no_player', $this->auth->attemptAsPlayer('password-123', self::CLIENT), 'not signed in to the game');
        $this->assertNull($this->auth->candidate());
        $this->assertFalse($this->auth->isAuthenticated());

        $this->playerAuth->signIn($bob);
        $this->assertNull($this->auth->candidate(), 'a player with no role is not offered the form');
        $this->assertSame('no_role', $this->auth->attemptAsPlayer('password-123', self::CLIENT));
        $this->assertFalse($this->auth->isAuthenticated());
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM rate_limits'), 'no password was tried, so nothing is counted');

        $this->playerAuth->signOut();
        $this->playerAuth->signIn($ann);
        $this->assertSame(['user_id' => $ann, 'name' => 'ann', 'role' => 'moderator'], $this->auth->candidate());
        $this->assertSame('wrong', $this->auth->attemptAsPlayer('password-124', self::CLIENT));
        $this->assertSame('wrong', $this->auth->attemptAsPlayer('', self::CLIENT), 'an empty password never matches');
        $this->assertFalse($this->auth->isAuthenticated());
        $this->assertSame('ok', $this->auth->attemptAsPlayer('password-123', self::CLIENT));
        $this->nextRequest();
        $this->assertTrue($this->auth->isAuthenticated());
        $this->assertSame(['user_id' => $ann, 'name' => 'ann', 'role' => 'moderator'], $this->auth->identity());
        $this->assertSame('ann (Moderator)', $this->auth->describe());
        $this->assertSame($ann, $this->auth->userId());
        $this->assertFalse($this->auth->isServerPassword());
        $this->assertTrue($this->auth->canOpen('/admin/players'));
        $this->assertFalse($this->auth->canOpen('/admin/settings'));
        $this->assertSame($this->players->sessionVersion($ann), $this->session->get(AdminAuth::VERSION), 'the player\'s session version is kept');
    }

    public function testWrongPasswordsAreRateLimitedWithTheServerPasswordsCount(): void
    {
        $ann = $this->player('ann', 'admin');
        $this->playerAuth->signIn($ann);
        $this->assertSame('wrong', $this->auth->attemptAsPlayer('nope-1', self::CLIENT));
        $this->assertSame('wrong', $this->auth->attempt('nope-2', self::CLIENT), 'the server password adds to the same count');
        $this->assertSame('wrong', $this->auth->attemptAsPlayer('nope-3', self::CLIENT));
        $this->assertSame('throttled', $this->auth->attemptAsPlayer('password-123', self::CLIENT), 'the right password is not even tried now');
        $this->assertSame('throttled', $this->auth->attempt('server-pass', self::CLIENT));
        $this->assertFalse($this->auth->isAuthenticated());
        $this->assertSame('ok', $this->auth->attemptAsPlayer('password-123', '192.0.2.55'), 'another client address has its own count');
        $this->nextRequest();
        $this->assertTrue($this->auth->isAuthenticated());

        // a right password clears the count
        $this->db()->execute('DELETE FROM rate_limits');
        $this->browser();
        $this->playerAuth->signIn($ann);
        $this->auth->attemptAsPlayer('nope', self::CLIENT);
        $this->auth->attemptAsPlayer('nope', self::CLIENT);
        $this->assertSame('ok', $this->auth->attemptAsPlayer('password-123', self::CLIENT));
        $this->assertTrue($this->auth->mayTry(self::CLIENT));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM rate_limits'));
    }

    public function testTheServerPasswordStaysAFullAdministratorWithNoAccount(): void
    {
        $this->assertSame('ok', $this->auth->attempt('server-pass', self::CLIENT));
        $this->assertTrue($this->auth->isAuthenticated());
        $this->assertSame(['user_id' => null, 'name' => null, 'role' => 'admin'], $this->auth->identity());
        $this->assertSame('server password', $this->auth->describe());
        $this->assertNull($this->auth->userId());
        $this->assertTrue($this->auth->isServerPassword());
        $this->assertTrue($this->auth->canOpen('/admin/settings'));
        $this->assertTrue($this->auth->canOpen('/admin/anything/new'));
        $this->assertSame('admin', $this->auth->role());
        // it needs no game session, and no player's change touches it
        $ann = $this->player('ann', 'moderator');
        $this->players->endSessions($ann);
        $this->players->ban($ann, 'x');
        $this->nextRequest();
        $this->assertTrue($this->auth->isAuthenticated());
        $this->auth->logout();
        $this->assertFalse($this->auth->isAuthenticated());
        $this->assertNull($this->auth->describe());
        $this->assertNull($this->auth->role());
        $this->assertFalse($this->auth->canOpen('/admin'));
    }

    public function testThePlayerAdminSessionTimesOutLikeTheServerPasswordsDoes(): void
    {
        $this->adminSignIn($this->player('ann', 'moderator'));
        $this->assertTrue($this->auth->isAuthenticated());
        $this->session->set('admin_login_time', time() - 3601);
        $this->assertFalse($this->auth->isAuthenticated(), 'older than the session lifetime');
        $this->assertNull($this->session->get(AdminAuth::USER), 'and forgotten');
        $this->nextRequest();
        $this->assertTrue($this->playerAuth->player() !== null, 'the game session is untouched');
    }

    // ------------------------------------------------------------------ the account is asked on every request

    public function testRemovingOrChangingTheRoleTakesEffectOnTheNextRequest(): void
    {
        $ann = $this->player('ann', 'gamemaster');
        $this->adminSignIn($ann);
        $this->assertTrue($this->auth->canOpen('/admin/rounds'));

        $this->players->setAdminRole($ann, 'moderator');
        $this->nextRequest();
        $this->assertTrue($this->auth->isAuthenticated(), 'still in, with the new role');
        $this->assertSame('moderator', $this->auth->role());
        $this->assertFalse($this->auth->canOpen('/admin/rounds'), 'a downgrade is at once');
        $this->assertTrue($this->auth->canOpen('/admin/players'));

        $this->players->setAdminRole($ann, 'admin');
        $this->nextRequest();
        $this->assertTrue($this->auth->canOpen('/admin/settings'), 'and so is an upgrade');

        $this->players->setAdminRole($ann, null);
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated(), 'no role, no admin session');
        $this->assertNull($this->session->get(AdminAuth::USER));
        $this->players->setAdminRole($ann, 'admin');
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated(), 'a role given again does not revive it: sign in again');
        $this->assertSame(['user_id' => $ann, 'name' => 'ann', 'role' => 'admin'], $this->auth->candidate());
    }

    public function testABanALockOrASessionVersionChangeEndsTheAdminSession(): void
    {
        foreach (['ban', 'lock', 'sign out everywhere', 'password reset'] as $case) {
            $this->setUp();
            $ann = $this->player('ann', 'moderator');
            $this->adminSignIn($ann);
            $this->assertTrue($this->auth->isAuthenticated(), "$case: signed in");
            match ($case) {
                'ban' => $this->players->ban($ann, 'rules'),
                'lock' => $this->players->lock($ann, self::T0 + 3600, 'cooling off'),
                'sign out everywhere' => $this->players->endSessions($ann),
                default => $this->players->resetPassword($ann),
            };
            $this->nextRequest();
            $this->assertFalse($this->auth->isAuthenticated(), "$case: the admin session ends on the next request");
            $this->assertNull($this->auth->role(), $case);
            $this->assertFalse($this->auth->canOpen('/admin'), $case);
            $this->assertNull($this->session->get(AdminAuth::USER), "$case: forgotten");
        }
        // a lock that has run out lets an admin session made before it work again only through a new sign-in
        $this->setUp();
        $ann = $this->player('ann', 'moderator');
        $this->adminSignIn($ann);
        $this->players->lock($ann, self::T0 + 60, 'short');
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated());
        $this->clock->advance(120);
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated());
    }

    public function testSigningOutOfTheGameEndsTheAdminSession(): void
    {
        $ann = $this->player('ann', 'moderator');
        $this->adminSignIn($ann);
        $this->assertTrue($this->auth->isAuthenticated());
        $this->playerAuth->signOut();
        $this->assertNull($this->session->get(AdminAuth::USER), 'the sign-out forgets it');
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated());
        $this->playerAuth->signIn($ann);
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated(), 'signing in to the game again does not bring it back');
    }

    public function testAnotherPlayerSigningInToTheGameEndsTheAdminSession(): void
    {
        $ann = $this->player('ann', 'admin');
        $bob = $this->player('bob', 'admin');
        $this->adminSignIn($ann);
        $this->playerAuth->signIn($bob);
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated(), 'the admin session belongs to ann, who is no longer signed in');
        $this->assertSame('bob', $this->auth->candidate()['name'] ?? null);
    }

    public function testSigningOutOfTheAdminPanelKeepsTheGameSession(): void
    {
        $ann = $this->player('ann', 'moderator');
        $this->adminSignIn($ann);
        $this->auth->logout();
        $this->nextRequest();
        $this->assertFalse($this->auth->isAuthenticated());
        $this->assertSame($ann, $this->playerAuth->id());
    }

    public function testABannedPlayerKeepsTheirRoleButCannotGetIn(): void
    {
        $ann = $this->player('ann', 'admin');
        $this->players->ban($ann, 'rules');
        $this->assertSame('admin', $this->players->adminRole($ann), 'the role stays');
        $this->assertSame('admin', $this->players->get($ann)['admin_role']);
        $this->assertNull($this->players->authenticate('ann', 'password-123'), 'no game sign-in');
        $this->assertNull($this->players->adminAccount($ann, $this->players->sessionVersion($ann)));
        $this->assertSame('no_player', $this->auth->attemptAsPlayer('password-123', self::CLIENT));
        $this->players->unban($ann);
        $this->assertSame('ann', $this->players->adminAccount($ann, $this->players->sessionVersion($ann))['username'] ?? null);
    }

    // ------------------------------------------------------------------ who may give a role

    public function testOnlyTheServerPasswordSetsRolesAndEachChangeIsLogged(): void
    {
        $ann = $this->player('ann', 'admin');
        $bob = $this->player('bob');
        $cy = $this->player('cyrus', 'moderator');

        $this->admin->save($bob, ['admin_role' => 'moderator'], 'trusted helper', self::ADDRESS);
        $this->assertSame('moderator', $this->players->adminRole($bob));
        $row = $this->db()->fetchOne('SELECT * FROM admin_log ORDER BY log_id DESC LIMIT 1') ?? [];
        $this->assertSame(['player.role', $bob, 'trusted helper', self::ADDRESS], [$row['action'], (int)$row['user_id'], $row['reason'], $row['admin_address']]);
        $this->assertSame(['admin_role' => ['from' => null, 'to' => 'moderator']], json_decode((string)$row['changes'], true));
        $this->assertNull($row['admin_user_id'], 'the server password has no account');

        $this->admin->save($bob, ['admin_role' => 'gamemaster'], 'promoted', self::ADDRESS);
        $done = $this->admin->save($bob, ['admin_role' => 'none'], 'stepped down', self::ADDRESS);
        $this->assertSame(['The admin role is taken away.'], $done['notices']);
        $this->assertNull($this->players->adminRole($bob));
        $this->assertSame(['admin_role' => ['from' => 'gamemaster', 'to' => null]],
            json_decode((string)$this->db()->fetchValue('SELECT changes FROM admin_log ORDER BY log_id DESC LIMIT 1'), true));
        $this->assertSame(3, $this->logCount());

        // a player admin, whatever their role, may not: not for another player, and not for themselves
        $this->refusal('role_server_only', fn() => $this->admin->save($bob, ['admin_role' => 'admin'], 'sneaky', self::ADDRESS, $ann, 'admin'));
        $this->refusal('role_server_only', fn() => $this->admin->save($bob, ['admin_role' => 'moderator'], 'sneaky', self::ADDRESS, $cy, 'moderator'));
        $this->refusal('role_self', fn() => $this->admin->save($cy, ['admin_role' => 'admin'], 'promote myself', self::ADDRESS, $cy, 'moderator'));
        $this->refusal('role_self', fn() => $this->admin->save($ann, ['admin_role' => 'none'], 'drop myself', self::ADDRESS, $ann, 'admin'));
        $this->assertSame('moderator', $this->players->adminRole($cy));
        $this->assertSame('admin', $this->players->adminRole($ann));
        $this->assertNull($this->players->adminRole($bob));
        $this->assertSame(3, $this->logCount(), 'a refused change writes nothing');

        // the role as it is is no change, so an admin's own save with the form's select as it was goes through
        $done = $this->admin->save($ann, ['admin_role' => 'admin', 'username' => 'Annabel'], 'asked', self::ADDRESS, $ann, 'admin');
        $this->assertSame(['The player is now called Annabel.'], $done['notices']);
        $this->assertSame('admin', $this->players->adminRole($ann));
    }

    public function testARoleChangeNeedsAReasonAGoodRoleAndSomethingToChange(): void
    {
        $ann = $this->player('ann');
        foreach (['', '   ', str_repeat('x', 256)] as $reason) {
            $this->refusal('bad_reason', fn() => $this->admin->save($ann, ['admin_role' => 'moderator'], $reason, self::ADDRESS));
        }
        $this->refusal('bad_role', fn() => $this->admin->save($ann, ['admin_role' => 'owner'], 'why', self::ADDRESS));
        $this->refusal('bad_role', fn() => $this->admin->save($ann, ['admin_role' => 'ADMIN'], 'why', self::ADDRESS));
        $this->refusal('nothing_changed', fn() => $this->admin->save($ann, ['admin_role' => 'none'], 'why', self::ADDRESS));
        $this->refusal('nothing_changed', fn() => $this->admin->save($ann, ['admin_role' => ''], 'why', self::ADDRESS));
        $this->refusal('no_player', fn() => $this->admin->save(999999, ['admin_role' => 'moderator'], 'why', self::ADDRESS));
        $this->assertNull($this->players->adminRole($ann));
        $this->assertSame(0, $this->logCount());
        $this->admin->save($ann, ['admin_role' => 'moderator'], 'ok', self::ADDRESS);
        $this->refusal('nothing_changed', fn() => $this->admin->save($ann, ['admin_role' => 'moderator'], 'again', self::ADDRESS));
        $this->assertSame(1, $this->logCount());
    }

    public function testARoleIsSavedWithTheRestOfTheFormOrNotAtAll(): void
    {
        $ann = $this->player('ann');
        $done = $this->admin->save($ann, ['username' => 'Annabel', 'banned' => '1', 'admin_role' => 'gamemaster'], 'one save', self::ADDRESS);
        $this->assertSame(['The player is now called Annabel.', 'The player is banned.', 'The admin role is now Gamemaster.'], $done['notices']);
        $this->assertSame(['player.rename', 'player.ban', 'player.role'], array_column(
            $this->db()->fetchAll('SELECT action FROM admin_log ORDER BY log_id'), 'action'));
        $this->assertSame(['one save'], array_values(array_unique(array_column($this->db()->fetchAll('SELECT reason FROM admin_log'), 'reason'))));

        // a part that is refused keeps the role change from being saved too
        $this->assertThrows(GameError::class, fn() => $this->admin->save($ann, ['admin_role' => 'none', 'locked_until' => 'not a time'], 'x', self::ADDRESS));
        $this->assertSame('gamemaster', $this->players->adminRole($ann));
        $this->assertSame(3, $this->logCount());
    }

    // ------------------------------------------------------------------ what a role may save from the editor

    /**
     * A PlayerAdmin with the empire family's editor, a running round, and a player with an empire.
     * @return array{0:PlayerAdmin, 1:int} the admin service and the player's account id
     */
    private function withEmpire(string $player, string $empire): array
    {
        $this->db()->execute('DELETE FROM rounds');
        $game = new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock, new FixedRandom());
        $round = $game->rounds->start('Round 1', 30);
        $id = $this->player($player);
        $game->empires->create($round, $id, $empire, ['race' => 'human']);
        return [new PlayerAdmin($this->db(), $this->players, new ApiTokens($this->db(), $this->clock), $this->log, $game->playerEditor()), $id];
    }

    private function empireName(int $userId): string
    {
        return (string)$this->db()->fetchValue('SELECT name FROM empires WHERE user_id = :u', ['u' => $userId]);
    }

    public function testAModeratorSavesTheAccountPartButNotAPasswordResetOrTheGame(): void
    {
        [$admin, $bob] = $this->withEmpire('bob', 'Bobland');
        $ann = $this->player('ann', 'moderator');
        $gold = static fn(array $input): array => ['game' => ['amount' => ['resources' => ['gold' => '9999']]]] + $input;

        foreach ([['reset_password' => '1'], ['game' => ['name' => 'Hijacked']], $gold([]), ['username' => 'Bobby', 'reset_password' => '1'],
            ['banned' => '1', 'game' => ['turns' => '70']], ['sign_out' => '1', 'reset_password' => '1']] as $input) {
            $this->refusal('role_not_allowed', fn() => $admin->save($bob, $input, 'crafted', self::ADDRESS, $ann, 'moderator'));
        }
        $this->assertSame(0, $this->logCount(), 'nothing was logged');
        $player = $this->players->get($bob) ?? [];
        $this->assertSame(['bob', false], [$player['username'], $player['banned']], 'the account is as it was');
        $this->assertSame('Bobland', $this->empireName($bob));
        $this->assertTrue($this->players->verifyPassword($bob, 'password-123'), 'the password was not reset');
        $this->assertSame(0, $this->players->sessionVersion($bob));

        // an unticked box and an empty game are not a change, so a form without those parts goes through
        $done = $admin->save($bob, ['username' => 'Bobby', 'banned' => '1', 'reset_password' => '0', 'sign_out' => '1', 'game' => []],
            'spamming', self::ADDRESS, $ann, 'moderator');
        $this->assertSame(['The player is now called Bobby.', 'The player is banned.',
            'The player is signed out everywhere and their API tokens are revoked.'], $done['notices']);
        $this->assertNull($done['password']);
        $this->assertSame([$ann, $ann, $ann], array_map(static fn(array $r): ?int => $r['admin_user_id'], $this->log->forPlayer($bob)));
        $this->assertSame('Bobland', $this->empireName($bob));
    }

    public function testAGamemasterSavesTheGameAndAPasswordResetButNotARole(): void
    {
        [$admin, $bob] = $this->withEmpire('bob', 'Bobland');
        $gm = $this->player('greta', 'gamemaster');

        $this->refusal('role_server_only', fn() => $admin->save($bob, ['game' => ['name' => 'Bobland II'], 'admin_role' => 'moderator'],
            'sneaky', self::ADDRESS, $gm, 'gamemaster'));
        $this->assertSame('Bobland', $this->empireName($bob));
        $this->assertNull($this->players->adminRole($bob));

        $done = $admin->save($bob, ['game' => ['name' => 'Bobland II'], 'reset_password' => '1'], 'asked, forgot it', self::ADDRESS, $gm, 'gamemaster');
        $this->assertSame('Bobland II', $this->empireName($bob));
        $this->assertTrue($done['password'] !== null, 'the new password is returned');
        $this->assertTrue($this->players->verifyPassword($bob, $done['password']));
        $this->assertSame(['empire.rename', 'player.password_reset'], array_column($this->log->forPlayer($bob), 'action'));
        $this->assertSame([$gm, $gm], array_column($this->log->forPlayer($bob), 'admin_user_id'));

        // the server password, and an admin, may do all of it, an admin but for the role
        $admin->save($bob, ['game' => ['name' => 'Bobland III'], 'admin_role' => 'moderator'], 'both', self::ADDRESS);
        $this->assertSame(['Bobland III', 'moderator'], [$this->empireName($bob), $this->players->adminRole($bob)]);
    }

    public function testAPlayerAboveTheAdminsRoleCannotBeChanged(): void
    {
        [$admin, $bob] = $this->withEmpire('bob', 'Bobland');
        $hank = $this->player('hank', 'admin');
        $gm = $this->player('greta', 'gamemaster');
        $mod = $this->player('milo', 'moderator');
        $this->db()->execute("UPDATE users SET admin_role = 'gamemaster' WHERE user_id = :id", ['id' => $bob]);

        foreach ([[$hank, $gm, 'gamemaster'], [$bob, $mod, 'moderator'], [$gm, $mod, 'moderator'], [$hank, $mod, 'moderator']] as [$target, $by, $role]) {
            $this->refusal('role_outranked', fn() => $admin->save($target, ['username' => 'x' . $target], 'take over', self::ADDRESS, $by, $role));
            $this->refusal('role_outranked', fn() => $admin->ban($target, 'take over', self::ADDRESS, $by, $role));
            $this->refusal('role_outranked', fn() => $admin->unban($target, 'take over', self::ADDRESS, $by, $role));
        }
        $this->assertSame(0, $this->logCount());
        $this->assertSame(['hank', 'greta', 'bob'], array_map(fn(int $id): string => $this->players->get($id)['username'] ?? '', [$hank, $gm, $bob]));

        // the same role is within reach, and so is anyone below; the server password reaches everyone
        $admin->save($bob, ['username' => 'Bobby'], 'asked', self::ADDRESS, $gm, 'gamemaster');
        $admin->save($mod, ['username' => 'Milo Two'], 'asked', self::ADDRESS, $gm, 'gamemaster');
        $admin->ban($gm, 'abuse', self::ADDRESS, $hank, 'admin');
        $admin->unban($gm, 'appeal', self::ADDRESS, $hank, 'admin');
        $admin->save($hank, ['username' => 'Hank Two'], 'asked', self::ADDRESS);
        $admin->ban($hank, 'test', self::ADDRESS);
        $this->assertSame(['Bobby', 'Milo Two', 'Hank Two'], array_map(fn(int $id): string => $this->players->get($id)['username'] ?? '', [$bob, $mod, $hank]));
        $this->assertSame([$gm, $gm, $hank, $hank, null, null], array_map(static fn(array $r): ?int => $r['admin_user_id'] === null ? null : (int)$r['admin_user_id'],
            $this->db()->fetchAll('SELECT admin_user_id FROM admin_log ORDER BY log_id')));
    }
    public function testAnUnknownStoredRoleCountsAsNoRole(): void
    {
        $ann = $this->player('ann');
        $this->db()->execute("UPDATE users SET admin_role = 'owner' WHERE user_id = :id", ['id' => $ann]);
        $this->assertNull($this->players->adminRole($ann));
        $this->assertNull($this->players->get($ann)['admin_role']);
        $this->assertNull($this->players->adminAccount($ann, 0));
        $this->assertNull($this->players->list()[0]['admin_role']);
    }

    // ------------------------------------------------------------------ the log names the admin

    public function testTheLogRecordsTheActingAdmin(): void
    {
        $ann = $this->player('ann', 'moderator');
        $bob = $this->player('bob');
        $this->admin->ban($bob, 'botting', self::ADDRESS, $ann, 'moderator');
        $this->admin->unban($bob, 'appeal', self::ADDRESS);
        $this->admin->save($bob, ['username' => 'Bobby'], 'asked', self::ADDRESS, $ann, 'moderator');
        $rows = $this->log->forPlayer($bob);
        $this->assertSame(['player.rename', $ann, 'ann'], [$rows[0]['action'], $rows[0]['admin_user_id'], $rows[0]['admin_name']]);
        $this->assertSame(['player.unban', null, null], [$rows[1]['action'], $rows[1]['admin_user_id'], $rows[1]['admin_name']], 'the server password');
        $this->assertSame(['player.ban', $ann, 'ann'], [$rows[2]['action'], $rows[2]['admin_user_id'], $rows[2]['admin_name']]);
        $this->assertSame($ann, (int)$this->db()->fetchValue("SELECT admin_user_id FROM admin_log WHERE action = 'player.ban'"));

        $this->players->rename($ann, 'Annabel');
        $this->assertSame('Annabel', $this->log->forPlayer($bob)[0]['admin_name'], 'the name is the account\'s name now');
        $this->db()->execute('DELETE FROM users WHERE user_id = :id', ['id' => $ann]);
        $gone = $this->log->forPlayer($bob)[0];
        $this->assertSame([$ann, null], [$gone['admin_user_id'], $gone['admin_name']], 'the row outlives the account');
    }

    public function testPasswordsAreCheckedByTheSignInCheck(): void
    {
        $ann = $this->player('ann');
        $this->assertTrue($this->players->verifyPassword($ann, 'password-123'));
        $this->assertFalse($this->players->verifyPassword($ann, 'password-124'));
        $this->assertFalse($this->players->verifyPassword($ann, ''));
        $this->assertFalse($this->players->verifyPassword(999999, 'password-123'));
        $this->assertNull($this->db()->fetchValue('SELECT last_login FROM users WHERE user_id = :id', ['id' => $ann]), 'it records no sign-in');
    }
}
