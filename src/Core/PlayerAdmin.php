<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What an admin does to a player from the player editor (docs/CORE_SPEC.md#admin-panel). The editor page is one form: save()
 * takes everything it posted (rename, ban or lift the ban, lock or lift the lock, a new password, sign out everywhere, and the
 * player's game through the family's PlayerEditor), changes what differs from the current values, and writes one admin log row
 * for each change, all with the one reason. The whole save is one database transaction: when any part is refused nothing is
 * kept, no change and no log row. The list page's quick forms use ban() and unban() alone. A reason is 1 to 255 characters.
 * The player's email is personal information and is never changed here.
 *
 * Who did it: the log keeps the client address and the acting admin, `$adminUserId` (the player admin's account; null for the
 * server password, which acts as a full administrator). What the admin may do depends on `$adminRole` (AdminRoles): a
 * moderator the name, a ban, a lock and signing out; a gamemaster also a password reset and the game; only the server password
 * gives or takes away an admin role, and nobody changes their own. A change above the admin's role refuses the whole save
 * (role_not_allowed), and so does a player whose own role is above the admin's (role_outranked).
 */
final class PlayerAdmin
{
    public function __construct(
        private Database $db,
        private Players $players,
        private ApiTokens $tokens,
        private AdminLog $log,
        private ?PlayerEditor $editor = null,
    ) {}

    /** The family's editor of the player's game, or null for a family with none. */
    public function editor(): ?PlayerEditor
    {
        return $this->editor;
    }

    /** How many API tokens the player has. */
    public function tokenCount(int $userId): int
    {
        return count($this->tokens->list($userId));
    }

    /**
     * The reason as it is stored: trimmed, 1 to 255 characters.
     * @throws GameError bad_reason
     */
    public static function cleanReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new GameError('bad_reason');
        }
        return $reason;
    }

    /** A time the admin typed (`2026-12-24T18:30` from a datetime-local field, or `2026-12-24 18:30`) in UTC, or null. */
    public static function parseTime(string $text): ?int
    {
        $text = trim($text);
        foreach (['!Y-m-d\TH:i', '!Y-m-d H:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i:s'] as $format) {
            $time = \DateTimeImmutable::createFromFormat($format, $text, new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($time !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $time->getTimestamp();
            }
        }
        return null;
    }

    /**
     * Save the editor form. $input holds the posted fields, and only what differs from the player's current values is done:
     * - `username` (text): a new name;
     * - `banned` (`1` or `0`): ban, or lift the ban;
     * - `locked_until` (a UTC time, as parseTime() reads it) and `unlock` (ticked): lock the account until then, or lift the lock;
     * - `reset_password` (ticked): a new random password, and `sign_out` (ticked): end every session and revoke the API tokens;
     * - `game` (an array): the family's fields for PlayerEditor::apply();
     * - `admin_role` (`none` or a role of AdminRoles): the player's admin role, which only the server password may change.
     * The changes are made in that order, each with its own log row. A reset ends sessions and revokes tokens itself, so
     * with it a ticked `sign_out` adds nothing and has no row of its own.
     * @param array<string,mixed> $input
     * @param ?int $adminUserId the acting admin's account; null for the server password
     * @param string $adminRole the acting admin's role (the server password is an administrator)
     * @return array{notices:list<string>, password:?string} what was done, as the admin reads it, and the new password (shown
     *     once, kept nowhere) when it was reset
     * @throws GameError bad_reason, no_player, role_outranked, role_not_allowed, role_server_only, role_self, bad_role,
     *     nothing_changed (nothing differs), and whatever a part refuses with; nothing is kept then
     */
    public function save(int $userId, array $input, string $reason, string $address, ?int $adminUserId = null,
        string $adminRole = AdminRoles::ADMIN): array
    {
        $reason = self::cleanReason($reason);
        return $this->db->transaction(function () use ($userId, $input, $reason, $address, $adminUserId, $adminRole): array {
            $before = $this->players->get($userId) ?? throw new GameError('no_player');
            self::mayChange($before, $adminRole);
            self::mayUse($input, $adminRole);
            $notices = [
                ...$this->saveName($userId, $before, $input, $reason, $address, $adminUserId),
                ...$this->saveBan($userId, $before, $input, $reason, $address, $adminUserId),
                ...$this->saveLock($userId, $before, $input, $reason, $address, $adminUserId),
            ];
            [$access, $password] = $this->saveAccess($userId, $input, $reason, $address, $adminUserId);
            $notices = [...$notices, ...$access, ...$this->saveRole($userId, $before, $input, $reason, $address, $adminUserId),
                ...$this->saveGame($userId, $input, $reason, $address, $adminUserId)];
            if ($notices === []) {
                throw new GameError('nothing_changed');
            }
            return ['notices' => $notices, 'password' => $password];
        });
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $input
     * @return list<string>
     */
    private function saveName(int $userId, array $before, array $input, string $reason, string $address, ?int $adminUserId): array
    {
        if (!isset($input['username']) || trim((string)$input['username']) === $before['username']) {
            return [];
        }
        $change = $this->players->rename($userId, (string)$input['username']);
        $this->log->record($userId, 'player.rename', ['username' => $change], $reason, $address, $adminUserId);
        return ["The player is now called {$change['to']}."];
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $input
     * @return list<string>
     */
    private function saveBan(int $userId, array $before, array $input, string $reason, string $address, ?int $adminUserId): array
    {
        if (!isset($input['banned']) || self::ticked($input, 'banned') === $before['banned']) {
            return [];
        }
        if (self::ticked($input, 'banned')) {
            $this->players->ban($userId, $reason);
            $this->log->record($userId, 'player.ban', ['banned' => ['from' => false, 'to' => true],
                'ban_reason' => ['from' => $before['ban_reason'], 'to' => $reason]], $reason, $address, $adminUserId);
            return ['The player is banned.'];
        }
        $this->players->unban($userId);
        $this->log->record($userId, 'player.unban', ['banned' => ['from' => true, 'to' => false],
            'ban_reason' => ['from' => $before['ban_reason'], 'to' => null]], $reason, $address, $adminUserId);
        return ['The ban is lifted.'];
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $input
     * @return list<string>
     */
    private function saveLock(int $userId, array $before, array $input, string $reason, string $address, ?int $adminUserId): array
    {
        $current = $before['locked_until'];
        $text = trim((string)($input['locked_until'] ?? ''));
        $until = $text === '' ? null : (self::parseTime($text) ?? throw new GameError('bad_lock_until'));
        if ($until !== null && $current !== null && intdiv($until, 60) === intdiv($current, 60)) {
            $until = null;   // the form shows the time to the minute: the lock as it is
        }
        if (self::ticked($input, 'unlock')) {
            if ($until !== null) {
                throw new GameError('admin_lock_both');
            }
            if (!$this->players->unlock($userId)) {
                throw new GameError('not_locked');
            }
            $this->log->record($userId, 'player.unlock', ['locked_until' => ['from' => $current, 'to' => null]], $reason, $address, $adminUserId);
            return ['The lock is lifted.'];
        }
        if ($until === null) {
            return [];
        }
        $this->players->lock($userId, $until, $reason);
        $this->log->record($userId, 'player.lock', ['locked_until' => ['from' => $current, 'to' => $until]], $reason, $address, $adminUserId);
        return ['The account is locked until ' . gmdate('Y-m-d H:i', $until) . ' UTC.'];
    }

    /**
     * A new password, or a sign out everywhere.
     * @param array<string,mixed> $input
     * @return array{0:list<string>, 1:?string} the notices and the new password
     */
    private function saveAccess(int $userId, array $input, string $reason, string $address, ?int $adminUserId): array
    {
        if (self::ticked($input, 'reset_password')) {
            $password = $this->players->resetPassword($userId);
            $revoked = $this->tokens->revokeAll($userId);
            $this->log->record($userId, 'player.password_reset', ['password' => 'reset', 'sessions' => 'ended',
                'api_tokens_revoked' => $revoked], $reason, $address, $adminUserId);
            return [['The password is reset. The new password is shown once below.'], $password];
        }
        if (self::ticked($input, 'sign_out')) {
            $this->players->endSessions($userId);
            $revoked = $this->tokens->revokeAll($userId);
            $this->log->record($userId, 'player.sign_out', ['sessions' => 'ended', 'api_tokens_revoked' => $revoked], $reason, $address, $adminUserId);
            return [['The player is signed out everywhere and their API tokens are revoked.'], null];
        }
        return [[], null];
    }

    /**
     * The player's admin role: only the server password ($adminUserId null) may set it, and a player admin never their own.
     * @param array<string,mixed> $before
     * @param array<string,mixed> $input
     * @return list<string>
     */
    private function saveRole(int $userId, array $before, array $input, string $reason, string $address, ?int $adminUserId): array
    {
        if (!isset($input['admin_role'])) {
            return [];
        }
        $text = trim((string)$input['admin_role']);
        $role = in_array($text, ['', 'none'], true) ? null : $text;
        if ($role !== null && !AdminRoles::valid($role)) {
            throw new GameError('bad_role');
        }
        if ($role === $before['admin_role']) {
            return [];
        }
        if ($adminUserId !== null) {
            throw new GameError($adminUserId === $userId ? 'role_self' : 'role_server_only');
        }
        $change = $this->players->setAdminRole($userId, $role);
        $this->log->record($userId, 'player.role', ['admin_role' => $change], $reason, $address, $adminUserId);
        return [$role === null ? 'The admin role is taken away.' : 'The admin role is now ' . AdminRoles::label($role) . '.'];
    }

    /**
     * A player whose admin role is above the acting admin's cannot be changed by them.
     * @param array<string,mixed> $player
     * @throws GameError role_outranked
     */
    private static function mayChange(array $player, string $adminRole): void
    {
        if (AdminRoles::rank($player['admin_role'] ?? null) > AdminRoles::rank($adminRole)) {
            throw new GameError('role_outranked');
        }
    }

    /**
     * Refuse a post that carries a part of the form above the admin's role (the editor does not offer it, so it is a crafted post).
     * @param array<string,mixed> $input
     * @throws GameError role_not_allowed
     */
    private static function mayUse(array $input, string $adminRole): void
    {
        if (self::ticked($input, 'reset_password') && !AdminRoles::allowsField($adminRole, 'reset_password')) {
            throw new GameError('role_not_allowed');
        }
        if (($input['game'] ?? []) !== [] && !AdminRoles::allowsField($adminRole, 'game')) {
            throw new GameError('role_not_allowed');
        }
    }

    /**
     * @param array<string,mixed> $input
     * @return list<string>
     */
    private function saveGame(int $userId, array $input, string $reason, string $address, ?int $adminUserId): array
    {
        $game = $input['game'] ?? [];
        if (!is_array($game) || $game === []) {
            return [];
        }
        $editor = $this->editor ?? throw new GameError('no_editor');
        $notices = [];
        foreach ($editor->apply($userId, $game) as $done) {
            $this->log->record($userId, $done['action'], $done['changes'], $reason, $address, $adminUserId);
            $notices[] = $done['notice'];
        }
        return $notices;
    }

    /** @param array<string,mixed> $input */
    private static function ticked(array $input, string $name): bool
    {
        return !in_array($input[$name] ?? '', ['', '0', false, null], true);
    }

    /**
     * Ban a player from the Players list (the editor's save() does it too).
     * @throws GameError bad_reason, no_player, role_outranked
     */
    public function ban(int $userId, string $reason, string $address, ?int $adminUserId = null, string $adminRole = AdminRoles::ADMIN): void
    {
        $reason = self::cleanReason($reason);
        $this->db->transaction(function () use ($userId, $reason, $address, $adminUserId, $adminRole): void {
            $before = $this->players->get($userId) ?? throw new GameError('no_player');
            self::mayChange($before, $adminRole);
            $this->players->ban($userId, $reason);
            $this->log->record($userId, 'player.ban', ['banned' => ['from' => $before['banned'], 'to' => true],
                'ban_reason' => ['from' => $before['ban_reason'], 'to' => $reason]], $reason, $address, $adminUserId);
        });
    }

    /**
     * Lift a ban from the Players list (the editor's save() does it too).
     * @throws GameError bad_reason, no_player, role_outranked, not_banned
     */
    public function unban(int $userId, string $reason, string $address, ?int $adminUserId = null, string $adminRole = AdminRoles::ADMIN): void
    {
        $reason = self::cleanReason($reason);
        $this->db->transaction(function () use ($userId, $reason, $address, $adminUserId, $adminRole): void {
            $before = $this->players->get($userId) ?? throw new GameError('no_player');
            self::mayChange($before, $adminRole);
            if (!$before['banned']) {
                throw new GameError('not_banned');
            }
            $this->players->unban($userId);
            $this->log->record($userId, 'player.unban', ['banned' => ['from' => true, 'to' => false],
                'ban_reason' => ['from' => $before['ban_reason'], 'to' => null]], $reason, $address, $adminUserId);
        });
    }
}
