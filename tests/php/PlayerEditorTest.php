<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminLog;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\PlayerAdmin;
use RealmForge\Core\Players;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The admin's player editor (docs/CORE_SPEC.md#admin-panel), against a real database on copies of the `test` ruleset:
 * the account half (rename, a new password, ban and unban, a timed lock, sign out everywhere) and the empire half (name,
 * amounts, turns, protection, a return into play), saved from one form: one transaction, and one admin log row for each change.
 *
 * A new human empire has 60 acres (50 plains, 10 hills), 1000 gold, 500 food and 10 soldiers, 20 turns of protection
 * (turns_used counts them) and 50 turns; the ruleset keeps at most 100.
 */
final class PlayerEditorTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;
    private const DAY = 86400;
    private const ADDRESS = '203.0.113.9';

    private Clock $clock;
    private Game $game;
    private PlayerAdmin $admin;
    private AdminLog $log;
    private ApiTokens $tokens;
    private int $round = 0;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM admin_log');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with a defeat section and a meter.
     * @param array<string,mixed> $changes other changes to the config
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['defeat'] = [
            'when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => 2, 'keeps' => ['gold' => 0.25], 'protection' => true],
        ];
        $c['meters'] = ['mood' => ['start' => 50, 'min' => 0, 'max' => 100]];
        return array_replace($c, $changes);
    }

    /** @param array<string,mixed>|null $config a ruleset's config; the default one when null */
    private function play(?array $config = null, bool $round = true): void
    {
        $this->game = new Game($this->db(), new ConfigRuleset($config ?? self::config()), static::$config, $this->clock, new FixedRandom());
        $this->log = new AdminLog($this->db(), $this->clock);
        $this->tokens = new ApiTokens($this->db(), $this->clock);
        $this->admin = new PlayerAdmin($this->db(), $this->game->players(), $this->tokens, $this->log, $this->game->playerEditor());
        if ($round) {
            $this->round = $this->game->rounds->start('Round 1', 30);
        }
    }

    private function player(string $name): int
    {
        return $this->game->players()->register($name, "$name@example.test", 'password-123');
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->player($player);
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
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

    /** @return array{action:string, changes:array<string,mixed>, reason:string, address:string, user_id:int, created_at:int} the newest log row */
    private function lastLog(): array
    {
        $r = $this->db()->fetchOne('SELECT * FROM admin_log ORDER BY log_id DESC LIMIT 1') ?? throw new \LogicException('no log row');
        return ['action' => (string)$r['action'], 'changes' => (array)json_decode((string)$r['changes'], true), 'reason' => (string)$r['reason'],
            'address' => (string)$r['admin_address'], 'user_id' => (int)$r['user_id'], 'created_at' => (int)$r['created_at']];
    }

    /**
     * Save the editor form for a player.
     * @param array<string,mixed> $input
     * @return array{notices:list<string>, password:?string}
     */
    private function save(int $userId, array $input, string $reason = 'because'): array
    {
        return $this->admin->save($userId, $input, $reason, self::ADDRESS);
    }

    /** Save only the player's game part of the form, as the empire's player; returns what the admin is told. @param array<string,mixed> $game */
    private function edit(Empire $e, array $game, string $reason = 'because'): string
    {
        return implode(' ', $this->save($e->userId, ['game' => $game], $reason)['notices']);
    }

    /** A time as a datetime-local field posts it. */
    private static function at(int $time): string
    {
        return gmdate('Y-m-d\TH:i', $time);
    }

    /**
     * What a browser posts when nothing is touched: every field with its current value, an unticked box left out.
     * @return array<string,mixed>
     */
    private function untouched(int $userId): array
    {
        $player = $this->game->players()->get($userId) ?? throw new \LogicException('no player');
        $input = ['username' => $player['username'], 'banned' => $player['banned'] ? '1' : '0',
            'locked_until' => $player['locked_until'] === null ? '' : self::at($player['locked_until'])];
        $pairs = [];
        foreach ($this->game->playerEditor()?->describe($userId)['fields'] ?? [] as $f) {
            if ($f['type'] === 'note' || ($f['type'] === 'checkbox' && $f['value'] !== '1')) {
                continue;
            }
            $pairs[] = $f['name'] . '=' . ($f['type'] === 'checkbox' ? '1' : urlencode($f['value']));
        }
        parse_str(implode('&', $pairs), $game);
        return $input + ['game' => $game];
    }

    /** @return list<string> the names of the game fields that are not amounts (the amounts come after them) */
    private function fieldNames(Empire $e): array
    {
        $names = array_column($this->game->playerEditor()->describe($e->userId)['fields'], 'name');
        return array_values(array_filter($names, static fn(string $n): bool => $n !== '' && !str_starts_with($n, 'amount[')));
    }

    private function fieldValue(Empire $e, string $name): string
    {
        foreach ($this->game->playerEditor()->describe($e->userId)['fields'] as $f) {
            if ($f['name'] === $name) {
                return $f['value'];
            }
        }
        throw new \LogicException("no field $name");
    }

    /** @return list<string> the log's actions, oldest first */
    private function actions(): array
    {
        return array_map('strval', array_column($this->db()->fetchAll('SELECT action FROM admin_log ORDER BY log_id'), 'action'));
    }

    // ------------------------------------------------------------------ account

    public function testRenamingAPlayerFollowsTheSignUpRuleAndIsLogged(): void
    {
        $this->play(null, false);
        $ann = $this->player('ann');
        $this->player('bob');
        $done = $this->save($ann, ['username' => '  Anna Maria  '], 'asked by the player');
        $this->assertSame(['notices' => ['The player is now called Anna Maria.'], 'password' => null], $done);
        $this->assertSame('Anna Maria', $this->game->players()->get($ann)['username']);
        $this->assertSame(1, $this->logCount());
        $row = $this->lastLog();
        $this->assertSame(['player.rename', ['username' => ['from' => 'ann', 'to' => 'Anna Maria']], 'asked by the player', self::ADDRESS, $ann,
            self::T0], [$row['action'], $row['changes'], $row['reason'], $row['address'], $row['user_id'], $row['created_at']]);
        $this->assertNull($this->db()->fetchValue('SELECT admin_user_id FROM admin_log'), 'no admin account yet');

        // a name sign-up refuses, a name that is taken (whatever its case), the same name again, and a field left empty
        $this->refusal('bad_username', fn() => $this->save($ann, ['username' => 'x']));
        $this->refusal('bad_username', fn() => $this->save($ann, ['username' => 'Two  spaces']));
        $this->refusal('bad_username', fn() => $this->save($ann, ['username' => '']));
        $this->refusal('username_taken', fn() => $this->save($ann, ['username' => 'BOB']));
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['username' => 'Anna Maria']));
        $this->refusal('no_player', fn() => $this->save(999999, ['username' => 'Nobody']));
        $this->assertSame(1, $this->logCount(), 'a refused rename writes nothing');
        $this->assertSame('Anna Maria', $this->game->players()->get($ann)['username']);

        // only the case of one's own name may change
        $this->save($ann, ['username' => 'anna maria'], 'tidy up');
        $this->assertSame('anna maria', $this->game->players()->get($ann)['username']);
        $this->assertSame(2, $this->logCount());
        $this->assertSame('ann@example.test', $this->game->players()->get($ann)['email'], 'the email is not touched');
        $this->save($ann, ['username' => 'Annie', 'email' => 'evil@example.test']);
        $this->assertSame('ann@example.test', $this->game->players()->get($ann)['email'], 'an email posted along is ignored');
    }

    public function testEverySaveNeedsAReasonOfOneTo255Characters(): void
    {
        $this->play(null, false);
        $ann = $this->player('ann');
        foreach (['', '   ', str_repeat('x', 256)] as $reason) {
            $this->refusal('bad_reason', fn() => $this->save($ann, ['username' => 'Annie'], $reason));
            $this->refusal('bad_reason', fn() => $this->save($ann, ['banned' => '1'], $reason));
            $this->refusal('bad_reason', fn() => $this->save($ann, ['sign_out' => '1'], $reason));
            $this->refusal('bad_reason', fn() => $this->admin->ban($ann, $reason, self::ADDRESS));
            $this->refusal('bad_reason', fn() => $this->admin->unban($ann, $reason, self::ADDRESS));
        }
        $this->assertSame(0, $this->logCount());
        $this->assertSame('ann', $this->game->players()->get($ann)['username']);
        $this->save($ann, ['username' => 'Annie'], str_repeat('é', 255));
        $this->assertSame(255, mb_strlen($this->lastLog()['reason']), '255 characters fit, counted as characters');
    }

    public function testAPasswordResetShowsThePasswordOnceAndKeepsItNowhere(): void
    {
        $this->play(null, false);
        $ann = $this->player('ann');
        $token = $this->tokens->create($ann, 'script')['token'];
        $version = $this->game->players()->sessionVersion($ann);
        $this->assertSame($ann, $this->game->players()->find($ann, $version)['user_id'] ?? null);

        $done = $this->save($ann, ['reset_password' => '1'], 'lost it');
        $password = (string)$done['password'];
        $this->assertSame(['The password is reset. The new password is shown once below.'], $done['notices']);
        $this->assertSame(1, preg_match('/^[a-z2-9]{5}(-[a-z2-9]{5}){2}$/', $password), 'readable, 15 characters in groups');
        $this->assertTrue(strlen($password) >= 8 && strlen($password) <= 72);
        $this->assertNull($this->game->players()->authenticate('ann', 'password-123'), 'the old password fails');
        $this->assertSame($ann, $this->game->players()->authenticate('ann', $password), 'the new one works');
        $this->assertNull($this->tokens->authenticate($token), 'API tokens are gone');
        $this->assertSame(0, $this->admin->tokenCount($ann));
        $this->assertNull($this->game->players()->find($ann, $version), 'an open session ends');
        $this->assertSame($ann, $this->game->players()->find($ann, $this->game->players()->sessionVersion($ann))['user_id'] ?? null);

        $hash = (string)$this->db()->fetchValue('SELECT password_hash FROM users WHERE user_id = :id', ['id' => $ann]);
        $this->assertTrue(str_starts_with($hash, '$2y$') && $hash !== $password, 'only a bcrypt hash is stored');
        $row = $this->lastLog();
        $this->assertSame('player.password_reset', $row['action']);
        $this->assertSame(['password' => 'reset', 'sessions' => 'ended', 'api_tokens_revoked' => 1], $row['changes']);
        $dump = (string)json_encode($this->db()->fetchAll('SELECT * FROM admin_log'));
        $this->assertFalse(str_contains($dump, $password) || str_contains($dump, '$2y$') || str_contains($dump, $hash),
            'neither the password nor a hash is in the log');
        $this->refusal('no_player', fn() => $this->save(999999, ['reset_password' => '1']));
        $this->assertTrue($password !== $this->save($ann, ['reset_password' => '1'], 'again')['password'], 'every reset is a new password');
        $this->assertNull($this->save($ann, ['reset_password' => '0', 'username' => 'Annie'])['password'], 'no reset without the box');
    }

    public function testBanAndUnbanFollowTheBox(): void
    {
        $this->play(null, false);
        $ann = $this->player('ann');
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['banned' => '0']));
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['username' => 'ann']), 'the same name is no change');
        $this->assertSame(['The player is banned.'], $this->save($ann, ['banned' => '1'], 'botting')['notices']);
        $this->assertNull($this->game->players()->authenticate('ann', 'password-123'));
        $this->assertSame(['player.ban', ['banned' => ['from' => false, 'to' => true], 'ban_reason' => ['from' => null, 'to' => 'botting']]],
            [$this->lastLog()['action'], $this->lastLog()['changes']]);
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['banned' => '1']), 'a ticked box on a banned player is no change');
        $this->save($ann, ['username' => 'Annie'], 'a form without the box leaves the ban alone');
        $this->assertTrue($this->game->players()->get($ann)['banned']);
        $this->assertSame(['The ban is lifted.'], $this->save($ann, ['banned' => '0'], 'appeal accepted')['notices']);
        $row = $this->lastLog();
        $this->assertSame(['player.unban', 'appeal accepted', ['banned' => ['from' => true, 'to' => false],
            'ban_reason' => ['from' => 'botting', 'to' => null]]], [$row['action'], $row['reason'], $row['changes']]);
        $this->assertSame($ann, $this->game->players()->authenticate('Annie', 'password-123'));
        $this->refusal('no_player', fn() => $this->save(999999, ['banned' => '1']));
        $this->assertSame(3, $this->logCount());

        // the Players list's quick forms
        $this->refusal('not_banned', fn() => $this->admin->unban($ann, 'oops', self::ADDRESS));
        $this->admin->ban($ann, 'from the list', self::ADDRESS);
        $this->assertNull($this->game->players()->authenticate('Annie', 'password-123'));
        $this->assertSame(['player.ban', 'from the list'], [$this->lastLog()['action'], $this->lastLog()['reason']]);
        $this->admin->unban($ann, 'back', self::ADDRESS);
        $this->assertSame(['player.unban', 'back'], [$this->lastLog()['action'], $this->lastLog()['reason']]);
        $this->refusal('no_player', fn() => $this->admin->ban(999999, 'x', self::ADDRESS));
        $this->assertSame(5, $this->logCount());
    }

    public function testATimedLockShutsAPlayerOutAndLiftsItselfWhenTheTimeHasPassed(): void
    {
        $this->play(null, false);
        $players = $this->game->players();
        $ann = $this->player('ann');
        $token = $this->tokens->create($ann, 'script')['token'];
        $until = self::T0 + 3 * self::HOUR;
        $version = $players->sessionVersion($ann);

        $this->refusal('bad_lock_until', fn() => $this->save($ann, ['locked_until' => self::at(self::T0)], 'now is not later'));
        $this->refusal('bad_lock_until', fn() => $this->save($ann, ['locked_until' => self::at(self::T0 - 60)], 'the past'));
        $this->refusal('bad_lock_until', fn() => $this->save($ann, ['locked_until' => self::at(self::T0 + Players::MAX_LOCK + 60)], 'too long'));
        $this->refusal('bad_lock_until', fn() => $this->save($ann, ['locked_until' => 'tomorrow'], 'not a time'));
        $this->refusal('not_locked', fn() => $this->save($ann, ['unlock' => '1'], 'nothing to lift'));
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['locked_until' => '']), 'an empty time on an open account is no change');
        $this->assertSame(0, $this->logCount());

        $this->assertSame(['The account is locked until ' . gmdate('Y-m-d H:i', $until) . ' UTC.'],
            $this->save($ann, ['locked_until' => self::at($until)], 'cooling off')['notices']);
        $this->assertSame(['player.lock', ['locked_until' => ['from' => null, 'to' => $until]], 'cooling off'],
            [$this->lastLog()['action'], $this->lastLog()['changes'], $this->lastLog()['reason']]);
        $e = $this->assertThrows(GameError::class, fn() => $players->authenticate('ann', 'password-123'));
        $this->assertTrue($e instanceof GameError && $e->key === 'account_locked' && $e->params === ['until' => $until],
            'the right password is told until when');
        $this->assertNull($players->authenticate('ann', 'wrong-password'), 'a wrong password learns nothing');
        $this->assertNull($players->find($ann, $version), 'an open session stops working at once');
        $this->assertNull($this->tokens->authenticate($token), 'so does an API token');
        $this->assertSame($until, $players->get($ann)['locked_until']);
        $this->assertSame($until, $players->list('ann')[0]['locked_until']);
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['locked_until' => self::at($until)]), 'the time shown is no change');

        // it lifts by itself: the check is against the clock, so no task has to run
        $this->clock->set($until - 1);
        $this->assertNull($players->find($ann, $version));
        $this->clock->set($until);
        $this->assertSame($ann, $players->find($ann, $version)['user_id'] ?? null);
        $this->assertSame($ann, $this->tokens->authenticate($token)['user_id'] ?? null);
        $this->assertSame($ann, $players->authenticate('ann', 'password-123'));
        $this->assertNull($players->get($ann)['locked_until'], 'an old lock is not shown');
        $this->refusal('not_locked', fn() => $this->save($ann, ['unlock' => '1'], 'too late'));

        // a new time replaces the one in force, the box lifts it early, and the two together are refused
        $this->clock->set(self::T0);   // the lock that ran out is still stored, and in force again
        $this->assertSame($until, $players->get($ann)['locked_until']);
        $this->save($ann, ['locked_until' => self::at($until + self::DAY)], 'longer');
        $this->assertSame(['locked_until' => ['from' => $until, 'to' => $until + self::DAY]], $this->lastLog()['changes']);
        $this->refusal('admin_lock_both', fn() => $this->save($ann, ['locked_until' => self::at($until), 'unlock' => '1']));
        $this->assertSame($until + self::DAY, $players->get($ann)['locked_until']);
        $this->assertSame(['The lock is lifted.'], $this->save($ann, ['locked_until' => self::at($until + self::DAY), 'unlock' => '1'], 'forgiven')['notices']);
        $row = $this->lastLog();
        $this->assertSame(['player.unlock', 'forgiven', ['locked_until' => ['from' => $until + self::DAY, 'to' => null]]],
            [$row['action'], $row['reason'], $row['changes']]);
        $this->assertSame($ann, $players->authenticate('ann', 'password-123'));
        $this->assertSame($ann, $players->find($ann)['user_id'] ?? null);
        $this->assertSame(3, $this->logCount());

        // a lock set a few seconds into a minute is "as it is" when the form posts that minute back
        $this->db()->execute('UPDATE users SET locked_until = :t WHERE user_id = :id', ['t' => self::T0 + 600 + 45, 'id' => $ann]);
        $this->refusal('nothing_changed', fn() => $this->save($ann, ['locked_until' => self::at(self::T0 + 600)]));
    }

    public function testSigningOutEverywhereEndsSessionsAndRevokesTokens(): void
    {
        $this->play(null, false);
        $players = $this->game->players();
        $ann = $this->player('ann');
        $bob = $this->player('bob');
        $a = $this->tokens->create($ann, 'one')['token'];
        $b = $this->tokens->create($ann, 'two')['token'];
        $other = $this->tokens->create($bob, 'bobs')['token'];
        $mine = $players->sessionVersion($ann);
        $bobs = $players->sessionVersion($bob);

        $this->assertSame(['The player is signed out everywhere and their API tokens are revoked.'],
            $this->save($ann, ['sign_out' => '1'], 'shared a computer')['notices']);
        $this->assertNull($players->find($ann, $mine));
        $this->assertNull($this->tokens->authenticate($a));
        $this->assertNull($this->tokens->authenticate($b));
        $this->assertSame($bob, $this->tokens->authenticate($other)['user_id'] ?? null, 'another player is left alone');
        $this->assertSame($bob, $players->find($bob, $bobs)['user_id'] ?? null);
        $this->assertSame($ann, $players->authenticate('ann', 'password-123'), 'they can sign in again');
        $this->assertSame($ann, $players->find($ann, $players->sessionVersion($ann))['user_id'] ?? null);
        $row = $this->lastLog();
        $this->assertSame(['player.sign_out', ['sessions' => 'ended', 'api_tokens_revoked' => 2]], [$row['action'], $row['changes']]);
        $this->refusal('no_player', fn() => $this->save(999999, ['sign_out' => '1']));

        // with a password reset it is one session bump and one log row: the reset already ends sessions and revokes tokens
        $before = $players->sessionVersion($ann);
        $this->save($ann, ['reset_password' => '1', 'sign_out' => '1'], 'both');
        $this->assertSame($before + 1, $players->sessionVersion($ann));
        $this->assertSame(['player.sign_out', 'player.password_reset'], $this->actions());
    }

    public function testTheHistoryListsAPlayersChangesNewestFirst(): void
    {
        $this->play(null, false);
        $ann = $this->player('ann');
        $bob = $this->player('bob');
        $this->admin->ban($ann, 'one', self::ADDRESS);
        $this->clock->advance(60);
        $this->admin->unban($ann, 'two', self::ADDRESS);
        $this->admin->ban($bob, 'bobs', self::ADDRESS);
        $this->assertSame(['two', 'one'], array_column($this->log->forPlayer($ann), 'reason'));
        $this->assertSame(['player.unban', 'player.ban'], array_column($this->log->forPlayer($ann), 'action'));
        $this->assertSame(2, $this->log->countForPlayer($ann));
        $this->assertSame(['one'], array_column($this->log->forPlayer($ann, 1, 1), 'reason'));
        $this->db()->execute('DELETE FROM users WHERE user_id = :id', ['id' => $ann]);
        $this->assertSame(2, $this->log->countForPlayer($ann), 'the history outlives the account');
    }

    // ------------------------------------------------------------------ one save, several changes

    public function testOneSaveChangesSeveralThingsAndLogsOneRowPerActionWithTheSameReason(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $token = $this->tokens->create($a->userId, 'script')['token'];
        $done = $this->save($a->userId, [
            'username' => 'Alice Two', 'banned' => '1', 'locked_until' => self::at(self::T0 + self::DAY), 'sign_out' => '1',
            'game' => ['name' => 'Dawn Keep', 'amount' => ['resources' => ['gold' => '5000', 'food' => '500']], 'turns' => '70',
                'protection_end' => '1'],
        ], 'cleaning up after the exploit');
        $this->assertSame(8, count($done['notices']));
        $this->assertNull($done['password']);
        $this->assertSame(['player.rename', 'player.ban', 'player.lock', 'player.sign_out', 'empire.rename', 'empire.amounts', 'empire.turns',
            'empire.protection_end'], $this->actions());
        $this->assertSame(['cleaning up after the exploit'], array_unique(array_column($this->db()->fetchAll('SELECT reason FROM admin_log'), 'reason')));
        $this->assertSame(8, $this->log->countForPlayer($a->userId));
        $p = $this->game->players()->get($a->userId);
        $this->assertSame(['Alice Two', true, self::T0 + self::DAY, 'cleaning up after the exploit'],
            [$p['username'], $p['banned'], $p['locked_until'], $p['ban_reason']]);
        $e = $this->reload($a);
        $this->assertSame(['Dawn Keep', 5000, 70, 0], [$e->name, $e->state->resource('gold'), $e->turns, $this->game->protection->remaining($e)]);
        $this->assertNull($this->tokens->authenticate($token));
        $amounts = (array)json_decode((string)$this->db()->fetchValue("SELECT changes FROM admin_log WHERE action = 'empire.amounts'"), true);
        $this->assertSame(['resources.gold'], array_keys($amounts), 'food was as it is, so it is not in the log');
    }

    public function testASaveWithNothingChangedIsAnErrorAndLogsNothing(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->refusal('nothing_changed', fn() => $this->save($a->userId, $this->untouched($a->userId)));
        $this->refusal('nothing_changed', fn() => $this->save($a->userId, []));
        $this->refusal('nothing_changed', fn() => $this->save($a->userId, ['game' => []]));
        $this->assertSame(0, $this->logCount());

        // a meter's shown value is rounded the way it is read back, so a form left alone stays alone
        $this->save($a->userId, ['game' => ['amount' => ['meters' => ['mood' => '72.5']]]]);
        $this->assertSame('72.5', $this->fieldValue($a, 'amount[meters][mood]'));
        $this->refusal('nothing_changed', fn() => $this->save($a->userId, $this->untouched($a->userId)));
        $this->assertSame(1, $this->logCount());

        // locked and banned players too
        $this->save($a->userId, ['locked_until' => self::at(self::T0 + self::DAY), 'banned' => '1']);
        $this->refusal('nothing_changed', fn() => $this->save($a->userId, $this->untouched($a->userId)));
        $this->assertSame(3, $this->logCount());
    }

    public function testAFailingPartRollsBackTheWholeSave(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $token = $this->tokens->create($a->userId, 'script')['token'];
        $before = $this->reload($a);
        $version = $this->game->players()->sessionVersion($a->userId);

        // a valid rename, ban, lock, new password, empire name and turns next to something that is refused
        $everything = ['username' => 'Alice Two', 'banned' => '1', 'locked_until' => self::at(self::T0 + self::DAY), 'reset_password' => '1'];
        $bad = [
            ['amount' => ['resources' => ['gold' => '1000001']]],
            ['amount' => ['resources' => ['mana' => '1']]],
            ['turns' => '101'],
            ['name' => 'BOBRIA'],                                // taken by another empire
            ['name' => 'x'],
            ['protection_end' => '1', 'protection_restore' => '1'],
            ['return' => '1'],                                    // it is in play
            ['protection_restore' => '1'],                        // all of it is left
        ];
        foreach ($bad as $game) {
            $input = $everything + ['game' => array_replace(['name' => 'Dawn Keep', 'turns' => '60'], $game)];
            $e = $this->assertThrows(GameError::class, fn() => $this->save($a->userId, $input));
            $this->assertTrue($e instanceof GameError, 'refused: ' . json_encode($game));
        }
        // a part of the account refused after the other parts
        $this->refusal('bad_lock_until', fn() => $this->save($a->userId, ['username' => 'Alice Two', 'locked_until' => 'soon', 'game' => ['turns' => '60']]));
        $this->refusal('username_taken', fn() => $this->save($a->userId, ['username' => 'bob', 'banned' => '1', 'game' => ['turns' => '60']]));

        $this->assertSame(0, $this->logCount(), 'no log row');
        $p = $this->game->players()->get($a->userId);
        $this->assertSame(['alice', false, null, null], [$p['username'], $p['banned'], $p['locked_until'], $p['ban_reason']]);
        $this->assertSame($a->userId, $this->game->players()->authenticate('alice', 'password-123'), 'the password was not reset');
        $this->assertSame($version, $this->game->players()->sessionVersion($a->userId), 'no session ended');
        $this->assertSame($a->userId, $this->tokens->authenticate($token)['user_id'] ?? null, 'no token revoked');
        $this->assertTrue($before == $this->reload($a), 'the empire is as it was: not renamed, no turns, no gold');
    }

    public function testAReturnThatFallsAgainRollsBackTheOtherChangesToo(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $this->assertSame('dead', $this->reload($a)->status);
        $news = (int)$this->db()->fetchValue('SELECT COUNT(*) FROM news');
        $this->refusal('admin_falls_again', fn() => $this->save($a->userId, ['username' => 'Alice Two', 'banned' => '1',
            'game' => ['name' => 'Dawn Keep', 'turns' => '60', 'return' => '1']]));
        $this->assertSame([0, 'alice', 'dead', $news], [$this->logCount(), $this->game->players()->get($a->userId)['username'],
            $this->reload($a)->status, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM news')]);
        $this->assertSame('Aliceria', $this->reload($a)->name);
    }

    // ------------------------------------------------------------------ the empire

    public function testAPlayerWithoutAnEmpireHasNothingToEdit(): void
    {
        $this->play(null, false);
        $ann = $this->player('ann');
        $editor = $this->game->playerEditor();
        $this->assertNull($editor->describe($ann), 'no round runs');
        $this->round = $this->game->rounds->start('Round 1', 30);
        $this->assertNull($editor->describe($ann), 'no empire in the round');
        $this->refusal('admin_no_empire', fn() => $this->save($ann, ['game' => ['name' => 'Nowhere']]));
        $this->assertSame(0, $this->logCount());
        $this->save($ann, ['username' => 'Annie'], 'the account half still works');
        $this->assertSame(1, $this->logCount());
    }

    public function testRenamingAnEmpireFollowsTheFoundingRuleAndIsUniqueInTheRound(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->assertSame('The empire is now called Dawn Keep.', $this->edit($a, ['name' => ' Dawn Keep ']));
        $this->assertSame('Dawn Keep', $this->reload($a)->name);
        $row = $this->lastLog();
        $this->assertSame(['empire.rename', ['name' => ['from' => 'Aliceria', 'to' => 'Dawn Keep']], 'because'], [$row['action'], $row['changes'], $row['reason']]);

        $this->refusal('bad_empire_name', fn() => $this->edit($a, ['name' => 'x']));
        $this->refusal('bad_empire_name', fn() => $this->edit($a, ['name' => 'Two  spaces']));
        $this->refusal('bad_empire_name', fn() => $this->edit($a, ['name' => '']));
        $this->refusal('name_taken', fn() => $this->edit($a, ['name' => 'BOBRIA']));
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['name' => 'Dawn Keep']));
        $this->assertSame(1, $this->logCount(), 'a refused rename writes nothing');
        $this->assertSame('Dawn Keep', $this->reload($a)->name);
        $this->edit($a, ['name' => 'dawn keep']);   // the case of its own name
        $this->assertSame('dawn keep', $this->reload($a)->name);
    }

    public function testSettingAmountsSetsExactValuesAndLogsWhatChanged(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $notice = $this->edit($a, ['amount' => [
            'resources' => ['gold' => '5000', 'food' => '500', 'ore' => ''],   // food is as it was, ore is blank
            'land' => ['plains' => '70'],
            'buildings' => ['farm' => '3'],
            'units' => ['soldier' => '99'],
            'meters' => ['mood' => '72.5'],
            'state' => ['population' => '120', 'tax_rate' => '35'],
        ]], 'compensation for the lost turns');
        $s = $this->reload($a)->state;
        $this->assertSame([5000, 500, 70, 3, 99, 72.5, 120, 35], [$s->resource('gold'), $s->resource('food'), $s->land['plains'],
            $s->buildings['farm'], $s->units['soldier'], $s->meters['mood'], $s->population, $s->taxRate]);
        $this->assertSame(10, $s->land['hills'], 'what was not asked for is left alone');
        $this->assertSame('Saved 7 amounts.', $notice);
        $row = $this->lastLog();
        $this->assertSame('empire.amounts', $row['action']);
        $this->assertSame('compensation for the lost turns', $row['reason']);
        $this->assertSame(['resources.gold', 'land.plains', 'buildings.farm', 'units.soldier', 'meters.mood', 'state.population', 'state.tax_rate'],
            array_keys($row['changes']));
        $this->assertSame(['from' => 1000, 'to' => 5000], $row['changes']['resources.gold']);
        $this->assertSame(['from' => 50, 'to' => 72.5], $row['changes']['meters.mood']);
        $this->assertSame(1, $this->logCount());
        $this->assertTrue($this->reload($a)->score > 0, 'the score is worked out again');

        // zero is a value too, and a ruleset's whole list of items is on the form, filled in with what the empire has
        $this->edit($a, ['amount' => ['resources' => ['ore' => '0', 'gold' => '0']]]);
        $this->assertSame(0, $this->reload($a)->state->resource('gold'));
        $fields = array_values(array_filter($this->game->playerEditor()->describe($a->userId)['fields'],
            static fn(array $f): bool => str_starts_with($f['name'], 'amount[')));
        $this->assertSame(['amount[resources][gold]', 'amount[resources][food]', 'amount[resources][ore]', 'amount[land][plains]',
            'amount[land][hills]', 'amount[buildings][house]', 'amount[buildings][farm]', 'amount[buildings][temple]',
            'amount[buildings][barracks]', 'amount[buildings][grove]', 'amount[units][soldier]', 'amount[units][archer]',
            'amount[units][spy]', 'amount[units][mage]', 'amount[workers][miner]', 'amount[meters][mood]', 'amount[state][population]',
            'amount[state][tax_rate]'], array_column($fields, 'name'));
        $values = array_column($fields, 'value', 'name');
        $this->assertSame(['0', '500', '70', '3', '99', '72.5', '35'], [$values['amount[resources][gold]'], $values['amount[resources][food]'],
            $values['amount[land][plains]'], $values['amount[buildings][farm]'], $values['amount[units][soldier]'], $values['amount[meters][mood]'],
            $values['amount[state][tax_rate]']]);
        $this->assertSame('decimal', array_column($fields, 'type', 'name')['amount[meters][mood]']);
    }

    public function testAmountsOutsideTheirRangeOrNotInTheRulesetAreRefusedAndChangeNothing(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $before = $this->reload($a);
        $bad = [
            ['resources' => ['gold' => '-1']], ['resources' => ['gold' => '1000001']], ['resources' => ['gold' => 'lots']],
            ['resources' => ['gold' => '1.5']], ['land' => ['plains' => '99999999999']], ['state' => ['tax_rate' => '51']],
            ['state' => ['tax_rate' => '-1']], ['meters' => ['mood' => '100.5']], ['meters' => ['mood' => '-0.1']],
            ['meters' => ['mood' => 'high']],
        ];
        foreach ($bad as $amount) {
            $this->refusal('bad_amount', fn() => $this->edit($a, ['amount' => array_merge(['units' => ['soldier' => '1']], $amount)]));
        }
        foreach ([['mana' => ['gold' => '1']], ['resources' => ['mana' => '1']], ['resources' => 'gold'], ['resources.gold' => ['x' => '1']]] as $amount) {
            $this->refusal('unknown_field', fn() => $this->edit($a, ['amount' => array_merge(['units' => ['soldier' => '1']], $amount)]));
        }
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '1000']]]));
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['amount' => []]));
        $this->refusal('nothing_changed', fn() => $this->edit($a, []));
        $this->assertTrue($before == $this->reload($a), 'nothing was changed, even by the valid field next to a bad one');
        $this->assertSame(0, $this->logCount());
        // the edges are fine
        $this->edit($a, ['amount' => ['resources' => ['gold' => '1000000'], 'meters' => ['mood' => '100'], 'state' => ['tax_rate' => '50']]]);
        $this->assertSame(1_000_000, $this->reload($a)->state->resource('gold'));
    }

    public function testTheGamesLimitsTrimWhatAnEditLeavesOverTheirReachAndTheResultSaysSo(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $notice = $this->edit($a, ['amount' => ['state' => ['population' => '10'], 'workers' => ['miner' => '50']]]);
        $s = $this->reload($a)->state;
        $this->assertSame(10, $s->population);
        $this->assertSame(10, $s->workers['miner'], 'workers never outnumber the people');
        $this->assertContains('limits changed Miner is 10, not 50', $notice);
        $this->assertSame(['from' => 0, 'to' => 10, 'requested' => 50], $this->lastLog()['changes']['workers.miner'],
            'the log keeps the value that stuck, and what was asked for');
    }

    public function testAnEditThatBringsTheEmpireDownSaysSo(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $notice = $this->edit($a, ['amount' => ['land' => ['plains' => '0', 'hills' => '0']]]);
        $this->assertContains('fell because of this change', $notice);
        $this->assertSame('dead', $this->reload($a)->status);
    }

    public function testTurnsAreSetUpToTheRulesetsMaximum(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->assertSame('50', $this->fieldValue($a, 'turns'));
        $this->edit($a, ['turns' => '100']);
        $this->assertSame(100, $this->reload($a)->turns);
        $this->assertSame(['empire.turns', ['turns' => ['from' => 50, 'to' => 100]]], [$this->lastLog()['action'], $this->lastLog()['changes']]);
        $this->edit($a, ['turns' => '0']);
        $this->assertSame(0, $this->reload($a)->turns);
        foreach (['101', '-1', 'many', '1.5'] as $bad) {
            $this->refusal('bad_amount', fn() => $this->edit($a, ['turns' => $bad]));
        }
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['turns' => '0']), 'the value it has is no change');
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['turns' => '']), 'blank is left as it is');
        $this->assertSame(2, $this->logCount());
    }

    public function testDailyTurnProtectionCanBeEndedAndGivenBackWithBoxes(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $protection = $this->game->protection;
        $this->assertSame(20, $protection->remaining($a));
        $this->assertSame(['name', 'turns', 'protection_end'], $this->fieldNames($a), 'full protection can be ended, not given');
        $this->refusal('admin_protection_full', fn() => $this->edit($a, ['protection_restore' => '1']));
        $this->refusal('admin_protection_both', fn() => $this->edit($a, ['protection_end' => '1', 'protection_restore' => '1']));
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['protection_end' => '0', 'protection_restore' => '']), 'an unticked box asks for nothing');

        $this->clock->advance(30);
        $this->assertSame('Protection has ended.', $this->edit($a, ['protection_end' => '1']));
        $e = $this->reload($a);
        $this->assertSame([0, self::T0 + 30], [$protection->remaining($e), $e->protectionEndedAt]);
        $this->assertSame(['empire.protection_end', ['protection_turns' => ['from' => 20, 'to' => 0],
            'protection_ended_at' => ['from' => null, 'to' => self::T0 + 30]]], [$this->lastLog()['action'], $this->lastLog()['changes']]);
        $this->refusal('admin_not_protected', fn() => $this->edit($a, ['protection_end' => '1']));
        $this->assertSame(['name', 'turns', 'protection_restore'], $this->fieldNames($a));

        $this->db()->execute('UPDATE empires SET turns_used = 7 WHERE empire_id = :id', ['id' => $a->id]);
        $this->edit($a, ['protection_restore' => '1']);
        $e = $this->reload($a);
        $this->assertSame([20, null, 0], [$protection->remaining($e), $e->protectionEndedAt, $e->turnsUsed]);
        $row = $this->lastLog();
        $this->assertSame('empire.protection_restore', $row['action']);
        $this->assertSame(['from' => 0, 'to' => 20], $row['changes']['protection_turns']);
        $this->assertSame(['from' => 7, 'to' => 0], $row['changes']['turns_used']);

        // protection partly spent but not ended can be topped up too, and then both boxes are offered
        $this->db()->execute('UPDATE empires SET turns_used = 15 WHERE empire_id = :id', ['id' => $a->id]);
        $this->assertSame(['name', 'turns', 'protection_end', 'protection_restore'], $this->fieldNames($a));
        $this->edit($a, ['protection_restore' => '1']);
        $this->assertSame(20, $protection->remaining($this->reload($a)));
        $this->assertSame(3, $this->logCount());
    }

    public function testATimedProtectionIsStartedAgainFromNow(): void
    {
        $flow = self::config();
        $flow['key'] = 'flow';
        $flow['turn_model'] = 'ContinuousWithActions';
        $flow['pace'] = ['tick_minutes' => 10, 'turn_minutes' => 60, 'action_turns_per_day' => 24, 'max_action_turns' => 10,
            'start_action_turns' => 5, 'protection_hours' => 2];
        $this->play($flow);
        $a = $this->newEmpire('alice');
        $protection = $this->game->protection;
        $this->assertSame(2 * self::HOUR, $protection->remaining($a));
        $this->clock->advance(self::HOUR + 600);
        $this->assertSame(self::HOUR - 600, $protection->remaining($this->reload($a)));

        $this->edit($a, ['protection_restore' => '1']);
        $e = $this->reload($a);
        $this->assertSame(2 * self::HOUR, $protection->remaining($e));
        $this->assertSame(self::T0 + self::HOUR + 600, $e->createdAt, 'saved: the clock starts from now');
        $this->assertSame(['from' => self::T0, 'to' => self::T0 + self::HOUR + 600], $this->lastLog()['changes']['created_at']);
        $this->assertSame(['from' => self::HOUR - 600, 'to' => 2 * self::HOUR], $this->lastLog()['changes']['protection_seconds']);

        $this->edit($a, ['protection_end' => '1']);
        $this->assertSame(0, $protection->remaining($this->reload($a)));
        $this->edit($a, ['protection_restore' => '1']);
        $this->assertSame(2 * self::HOUR, $protection->remaining($this->reload($a)));
        $this->assertSame(3, $this->logCount());
        $this->assertSame(10, $this->game->turns->maxTurns());
        $this->edit($a, ['turns' => '10']);
        $this->refusal('bad_amount', fn() => $this->edit($a, ['turns' => '11']));
    }

    public function testAGameWithoutProtectionCannotGiveItBack(): void
    {
        $none = self::config();
        $none['pace']['protection_turns'] = 0;
        $this->play($none);
        $a = $this->newEmpire('alice');
        $this->assertSame(['name', 'turns'], $this->fieldNames($a));
        $this->refusal('admin_no_protection', fn() => $this->edit($a, ['protection_restore' => '1']));
        $this->refusal('admin_not_protected', fn() => $this->edit($a, ['protection_end' => '1']));
        $this->assertSame(0, $this->logCount());
    }

    public function testAnEmpireOutOfPlayCanBeEditedAndBroughtBack(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $a->id]);
        $this->assertFalse(in_array('return', $this->fieldNames($a), true), 'an empire in play has nothing to bring back');
        $this->refusal('not_out', fn() => $this->edit($a, ['return' => '1']));
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $this->assertSame('dead', $this->reload($a)->status);
        $this->assertTrue(in_array('return', $this->fieldNames($a), true), 'a fallen empire offers its return');
        $this->assertContains('Out of play (dead): No land', $this->game->playerEditor()->describe($a->userId)['facts']['Status']);
        $logged = $this->logCount();
        $news = (int)$this->db()->fetchValue('SELECT COUNT(*) FROM news');

        // still without land it would fall at once: nothing is kept, not the return, not its news, not the log row
        $this->refusal('admin_falls_again', fn() => $this->edit($a, ['return' => '1']));
        $e = $this->reload($a);
        $this->assertSame(['dead', 'no_land'], [$e->status, $e->outReason]);
        $this->assertSame([$logged, $news], [$this->logCount(), (int)$this->db()->fetchValue('SELECT COUNT(*) FROM news')]);

        // amounts may be set while it is out, and then it comes back
        $this->edit($a, ['amount' => ['land' => ['plains' => '40']]]);
        $this->assertSame('dead', $this->reload($a)->status, 'editing amounts does not bring it back by itself');
        $this->edit($a, ['return' => '1'], 'a mistake');
        $e = $this->reload($a);
        $this->assertSame([Empire::ACTIVE, null, null, 40], [$e->status, $e->outAt, $e->outReason, $e->state->land['plains']]);
        $row = $this->lastLog();
        $this->assertSame(['empire.return', ['status' => ['from' => 'dead', 'to' => 'active'], 'out_reason' => ['from' => 'no_land', 'to' => null]],
            'a mistake'], [$row['action'], $row['changes'], $row['reason']]);
        $this->assertSame($news + 1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM news'), 'the return is in the news');
        $this->assertFalse(in_array('return', $this->fieldNames($a), true));
    }

    public function testTheAmountsAndTheReturnInOneSaveCountTogether(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $this->assertSame('dead', $this->reload($a)->status);
        $done = $this->save($a->userId, ['game' => ['amount' => ['land' => ['plains' => '40']], 'return' => '1']], 'a mistake');
        $this->assertSame(2, count($done['notices']));
        $this->assertSame([Empire::ACTIVE, 40], [$this->reload($a)->status, $this->reload($a)->state->land['plains']]);
        $this->assertSame(['empire.amounts', 'empire.return'], $this->actions(), 'the amounts first, so the empire stands when it is checked');
    }

    public function testAFailingEditChangesNothingAndLeavesNoLogRow(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $before = $this->reload($a);
        // the log rows are the last step of the same transaction: when one cannot be written, the change is not kept either
        $this->db()->execute('ALTER TABLE admin_log RENAME TO admin_log_away');
        try {
            $this->assertThrows(\PDOException::class, fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '1']]]));
            $this->assertThrows(\PDOException::class, fn() => $this->edit($a, ['name' => 'Other Name']));
            $this->assertThrows(\PDOException::class, fn() => $this->save($a->userId, ['username' => 'Another']));
            $this->assertThrows(\PDOException::class, fn() => $this->save($a->userId, ['banned' => '1', 'reset_password' => '1']));
            $this->assertThrows(\PDOException::class, fn() => $this->admin->ban($a->userId, 'x', self::ADDRESS));
        } finally {
            $this->db()->execute('ALTER TABLE admin_log_away RENAME TO admin_log');
        }
        $after = $this->reload($a);
        $this->assertTrue($before == $after, 'the empire is as it was');
        $this->assertSame('alice', $this->game->players()->get($a->userId)['username']);
        $this->assertFalse($this->game->players()->get($a->userId)['banned']);
        $this->assertSame($a->userId, $this->game->players()->authenticate('alice', 'password-123'));
        $this->assertSame(0, $this->logCount());
    }

    public function testEverySingleChangeWritesExactlyOneLogRowForThePlayer(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $steps = [
            fn() => $this->save($a->userId, ['username' => 'Alice Two']),
            fn() => $this->save($a->userId, ['reset_password' => '1']),
            fn() => $this->save($a->userId, ['banned' => '1']),
            fn() => $this->save($a->userId, ['banned' => '0']),
            fn() => $this->save($a->userId, ['locked_until' => self::at(self::T0 + 600)]),
            fn() => $this->save($a->userId, ['unlock' => '1']),
            fn() => $this->save($a->userId, ['sign_out' => '1']),
            fn() => $this->edit($a, ['name' => 'New Name']),
            fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '5']]]),
            fn() => $this->edit($a, ['turns' => '5']),
            fn() => $this->edit($a, ['protection_end' => '1']),
            fn() => $this->edit($a, ['protection_restore' => '1']),
        ];
        $actions = [];
        foreach ($steps as $n => $step) {
            $step();
            $this->assertSame($n + 1, $this->logCount(), 'one row per change');
            $actions[] = $this->lastLog()['action'];
        }
        $this->assertSame(['player.rename', 'player.password_reset', 'player.ban', 'player.unban', 'player.lock', 'player.unlock',
            'player.sign_out', 'empire.rename', 'empire.amounts', 'empire.turns', 'empire.protection_end', 'empire.protection_restore'], $actions);
        $this->assertSame(12, $this->log->countForPlayer($a->userId));
        $this->assertSame(0, $this->log->countForPlayer($b->userId));
    }
}
