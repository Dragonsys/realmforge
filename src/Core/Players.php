<?php

declare(strict_types=1);

namespace RealmForge\Core;


/** Player accounts: sign-up, password checks, and bans. Passwords are stored as bcrypt hashes only. */
final class Players
{
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 _.-]{1,22}[A-Za-z0-9]$/';

    public function __construct(
        private Database $db,
        private Clock $clock,
        private int $minPassword = 8,
        private int $maxPassword = 72,
    ) {}

    /**
     * Create an account and return its id.
     * @throws GameError bad_username, bad_email, bad_password, username_taken, email_taken
     */
    public function register(string $username, string $email, string $password): int
    {
        $username = trim($username);
        $email = trim($email);
        if (preg_match(self::NAME_PATTERN, $username) !== 1 || str_contains($username, '  ')) {
            throw new GameError('bad_username');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            throw new GameError('bad_email');
        }
        if (strlen($password) < $this->minPassword || strlen($password) > $this->maxPassword) {
            throw new GameError('bad_password', ['min' => $this->minPassword, 'max' => $this->maxPassword]);
        }
        return $this->db->transaction(function (Database $db) use ($username, $email, $password): int {
            if ($db->fetchValue('SELECT 1 FROM users WHERE username = :u', ['u' => $username]) !== null) {
                throw new GameError('username_taken');
            }
            if ($db->fetchValue('SELECT 1 FROM users WHERE email = :e', ['e' => $email]) !== null) {
                throw new GameError('email_taken');
            }
            $db->execute(
                'INSERT INTO users (username, email, password_hash, created_at) VALUES (:u, :e, :h, :now)',
                ['u' => $username, 'e' => $email, 'h' => password_hash($password, PASSWORD_BCRYPT), 'now' => $this->clock->now()]
            );
            return $db->lastInsertId();
        });
    }

    /** The account id when the name (or email) and password match a player who is not banned, otherwise null. */
    public function authenticate(string $login, string $password): ?int
    {
        $row = $this->db->fetchOne(
            'SELECT user_id, password_hash, banned FROM users WHERE username = :login OR email = :email',
            ['login' => trim($login), 'email' => trim($login)]
        );
        // Check a hash even for an unknown name, so the answer takes as long either way.
        static $dummy = null;
        $dummy ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);
        $hash = $row === null ? $dummy : (string)$row['password_hash'];
        $ok = password_verify($password, $hash);
        if ($row === null || !$ok || (int)$row['banned'] === 1) {
            return null;
        }
        $this->db->execute('UPDATE users SET last_login = :now WHERE user_id = :id', ['now' => $this->clock->now(), 'id' => $row['user_id']]);
        return (int)$row['user_id'];
    }

    /**
     * Accounts for the admin panel, newest first; $search matches the start of the name or the email.
     * @return list<array{user_id:int, username:string, email:string, created_at:int, last_login:?int, banned:bool,
     *     ban_reason:?string, banned_at:?int}>
     */
    public function list(string $search = '', int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = self::searchClause($search);
        $rows = $this->db->fetchAll(
            "SELECT user_id, username, email, created_at, last_login, banned, ban_reason, banned_at FROM users $where
             ORDER BY user_id DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
        return array_map(static fn(array $r): array => ['user_id' => (int)$r['user_id'], 'username' => (string)$r['username'],
            'email' => (string)$r['email'], 'created_at' => (int)$r['created_at'],
            'last_login' => $r['last_login'] === null ? null : (int)$r['last_login'], 'banned' => (int)$r['banned'] === 1,
            'ban_reason' => $r['ban_reason'] === null ? null : (string)$r['ban_reason'],
            'banned_at' => $r['banned_at'] === null ? null : (int)$r['banned_at']], $rows);
    }

    public function count(string $search = ''): int
    {
        [$where, $params] = self::searchClause($search);
        return (int)$this->db->fetchValue("SELECT COUNT(*) FROM users $where", $params);
    }

    /**
     * Ban a player: they can no longer sign in, their open sessions and API tokens stop working.
     * @throws GameError bad_ban_reason (1 to 255 characters), no_player
     */
    public function ban(int $userId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new GameError('bad_ban_reason');
        }
        $changed = $this->db->execute(
            'UPDATE users SET banned = 1, ban_reason = :r, banned_at = :now WHERE user_id = :id',
            ['r' => $reason, 'now' => $this->clock->now(), 'id' => $userId]
        );
        if ($changed === 0 && $this->db->fetchValue('SELECT 1 FROM users WHERE user_id = :id', ['id' => $userId]) === null) {
            throw new GameError('no_player');
        }
    }

    public function unban(int $userId): void
    {
        $this->db->execute('UPDATE users SET banned = 0, ban_reason = NULL, banned_at = NULL WHERE user_id = :id', ['id' => $userId]);
    }

    /** @return array{0:string, 1:array<string,string>} */
    private static function searchClause(string $search): array
    {
        $search = trim($search);
        if ($search === '') {
            return ['', []];
        }
        $like = addcslashes($search, '%_\\') . '%';
        return ['WHERE username LIKE :s OR email LIKE :s2', ['s' => $like, 's2' => $like]];
    }

    /** @return array{user_id:int, username:string}|null */
    public function find(int $userId): ?array
    {
        $row = $this->db->fetchOne('SELECT user_id, username FROM users WHERE user_id = :id AND banned = 0', ['id' => $userId]);
        return $row === null ? null : ['user_id' => (int)$row['user_id'], 'username' => (string)$row['username']];
    }
}
