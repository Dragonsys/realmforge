<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Players' personal API tokens. A token is "rf_" and 40 hex digits; only its SHA-256 hash is stored, so it is shown
 * once, when it is made. The tokens of a banned or locked player stop working.
 */
final class ApiTokens
{
    public const MAX_PER_PLAYER = 5;

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * Make a token for the player.
     * @return array{token_id:int, token:string}
     * @throws GameError bad_token_name (1 to 64 characters), too_many_tokens
     */
    public function create(int $userId, string $name): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new GameError('bad_token_name');
        }
        return $this->db->transaction(function (Database $db) use ($userId, $name): array {
            $db->fetchValue('SELECT user_id FROM users WHERE user_id = :u FOR UPDATE', ['u' => $userId]);
            $count = (int)$db->fetchValue('SELECT COUNT(*) FROM api_tokens WHERE user_id = :u', ['u' => $userId]);
            if ($count >= self::MAX_PER_PLAYER) {
                throw new GameError('too_many_tokens', ['max' => self::MAX_PER_PLAYER]);
            }
            $token = 'rf_' . bin2hex(random_bytes(20));
            $db->execute(
                'INSERT INTO api_tokens (user_id, name, token_hash, created_at) VALUES (:u, :n, :h, :now)',
                ['u' => $userId, 'n' => $name, 'h' => hash('sha256', $token), 'now' => $this->clock->now()]
            );
            return ['token_id' => $db->lastInsertId(), 'token' => $token];
        });
    }

    /** @return list<array{token_id:int, name:string, created_at:int, last_used_at:?int}> */
    public function list(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT token_id, name, created_at, last_used_at FROM api_tokens WHERE user_id = :u ORDER BY token_id',
            ['u' => $userId]
        );
        return array_map(static fn(array $r): array => ['token_id' => (int)$r['token_id'], 'name' => (string)$r['name'],
            'created_at' => (int)$r['created_at'],
            'last_used_at' => $r['last_used_at'] === null ? null : (int)$r['last_used_at']], $rows);
    }

    /** Delete one of the player's tokens; another player's token is left alone. */
    public function revoke(int $userId, int $tokenId): bool
    {
        return $this->db->execute('DELETE FROM api_tokens WHERE token_id = :t AND user_id = :u',
            ['t' => $tokenId, 'u' => $userId]) > 0;
    }

    /** Delete every one of the player's tokens (an admin's password reset or "sign out everywhere"): how many there were. */
    public function revokeAll(int $userId): int
    {
        return $this->db->execute('DELETE FROM api_tokens WHERE user_id = :u', ['u' => $userId]);
    }

    /**
     * The token's owner, when the token is known and its player is neither banned nor locked; records the use.
     * @return array{user_id:int, username:string, token_id:int}|null
     */
    public function authenticate(string $token): ?array
    {
        if (preg_match('/^rf_[0-9a-f]{40}$/', $token) !== 1) {
            return null;
        }
        $row = $this->db->fetchOne(
            'SELECT t.token_id, u.user_id, u.username FROM api_tokens t JOIN users u ON u.user_id = t.user_id
             WHERE t.token_hash = :h AND u.banned = 0 AND u.computer = 0 AND (u.locked_until IS NULL OR u.locked_until <= :now)',
            ['h' => hash('sha256', $token), 'now' => $this->clock->now()]
        );
        if ($row === null) {
            return null;
        }
        $this->db->execute('UPDATE api_tokens SET last_used_at = :now WHERE token_id = :t',
            ['now' => $this->clock->now(), 't' => $row['token_id']]);
        return ['user_id' => (int)$row['user_id'], 'username' => (string)$row['username'], 'token_id' => (int)$row['token_id']];
    }
}
