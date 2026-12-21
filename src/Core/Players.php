<?php

declare(strict_types=1);

namespace RealmForge\Core;


/**
 * Player accounts: sign-up, password checks, bans and timed locks. Passwords are stored as bcrypt hashes only. A banned
 * player, and one whose lock has not run out, cannot sign in, and their open sessions stop working at once: every request
 * looks the account up (find()) rather than trusting the session.
 */
final class Players
{
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 _.-]{1,22}[A-Za-z0-9]$/';

    /** The longest a lock may last, in seconds (365 days). */
    public const MAX_LOCK = 365 * 86400;

    /** The characters a generated password is made of: none that is easy to misread (0 and o, 1 and l and i). */
    private const PASSWORD_CHARS = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** What a computer player's password hash starts with: not a hash password_verify() can ever match. */
    private const UNUSABLE = '!computer!';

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
        $username = self::cleanName($username);
        $email = trim($email);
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

    /**
     * Create a computer player's account and return its id (docs/CORE_SPEC.md#computer-players): the name given, an address that
     * cannot receive mail (under the reserved `.invalid` domain, one for each account) and a password hash that no password matches,
     * so nobody can sign in to it, reset its password or get a token for it.
     * @throws GameError bad_username, username_taken
     */
    public function registerComputer(string $username): int
    {
        $username = self::cleanName($username);
        return $this->db->transaction(function (Database $db) use ($username): int {
            if ($db->fetchValue('SELECT 1 FROM users WHERE username = :u', ['u' => $username]) !== null) {
                throw new GameError('username_taken');
            }
            $db->execute(
                'INSERT INTO users (username, email, password_hash, created_at, computer) VALUES (:u, :e, :h, :now, 1)',
                ['u' => $username, 'e' => 'cp' . bin2hex(random_bytes(8)) . '@computer.invalid', 'h' => self::UNUSABLE . bin2hex(random_bytes(24)),
                    'now' => $this->clock->now()]
            );
            return $db->lastInsertId();
        });
    }

    /**
     * A player name as sign-up and a rename take it: trimmed, 3 to 24 letters, digits, spaces, dots, dashes or
     * underscores, starting and ending with a letter or digit, and no two spaces in a row.
     * @throws GameError bad_username
     */
    public static function cleanName(string $username): string
    {
        $username = trim($username);
        if (preg_match(self::NAME_PATTERN, $username) !== 1 || str_contains($username, '  ')) {
            throw new GameError('bad_username');
        }
        return $username;
    }

    /**
     * The account id when the name (or email) and password match a player who is not banned, otherwise null.
     * @throws GameError account_locked (with `until`) when the password is right but the account is locked; a wrong
     *     password never says so, so a stranger learns nothing about an account
     */
    public function authenticate(string $login, string $password): ?int
    {
        $row = $this->db->fetchOne(
            'SELECT user_id, password_hash, banned, locked_until, computer FROM users WHERE username = :login OR email = :email',
            ['login' => trim($login), 'email' => trim($login)]
        );
        // Check a hash even for an unknown name, so the answer takes as long either way.
        static $dummy = null;
        $dummy ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);
        $hash = $row === null ? $dummy : (string)$row['password_hash'];
        $ok = password_verify($password, $hash);
        if ($row === null || !$ok || (int)$row['banned'] === 1 || (int)$row['computer'] === 1) {
            return null;
        }
        if ($row['locked_until'] !== null && (int)$row['locked_until'] > $this->clock->now()) {
            throw new GameError('account_locked', ['until' => (int)$row['locked_until']]);
        }
        $this->db->execute('UPDATE users SET last_login = :now WHERE user_id = :id', ['now' => $this->clock->now(), 'id' => $row['user_id']]);
        return (int)$row['user_id'];
    }


    /**
     * Accounts for the admin panel, newest first; $search matches the start of the name or the email. `locked_until` is
     * set only while a lock is in force.
     * @return list<array{user_id:int, username:string, email:string, created_at:int, last_login:?int, banned:bool,
     *     ban_reason:?string, banned_at:?int, locked_until:?int, admin_role:?string, computer:bool}>
     */
    public function list(string $search = '', int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = self::searchClause($search);
        $rows = $this->db->fetchAll(
            "SELECT user_id, username, email, created_at, last_login, banned, ban_reason, banned_at, locked_until, admin_role, computer FROM users $where
             ORDER BY user_id DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
        return array_map(fn(array $r): array => ['user_id' => (int)$r['user_id'], 'username' => (string)$r['username'],
            'email' => (string)$r['email'], 'created_at' => (int)$r['created_at'],
            'last_login' => $r['last_login'] === null ? null : (int)$r['last_login'], 'banned' => (int)$r['banned'] === 1,
            'ban_reason' => $r['ban_reason'] === null ? null : (string)$r['ban_reason'],
            'banned_at' => $r['banned_at'] === null ? null : (int)$r['banned_at'],
            'locked_until' => $this->activeLock($r['locked_until']), 'admin_role' => self::role($r['admin_role']),
            'computer' => (int)$r['computer'] === 1], $rows);
    }

    public function count(string $search = ''): int
    {
        [$where, $params] = self::searchClause($search);
        return (int)$this->db->fetchValue("SELECT COUNT(*) FROM users $where", $params);
    }

    /**
     * One account for the admin's player editor, or null when there is none. `locked_until`, `lock_reason` and `locked_at`
     * are set only while a lock is in force.
     * @return array{user_id:int, username:string, email:string, created_at:int, last_login:?int, banned:bool,
     *     ban_reason:?string, banned_at:?int, locked_until:?int, lock_reason:?string, locked_at:?int, admin_role:?string, computer:bool}|null
     */
    public function get(int $userId): ?array
    {
        $r = $this->db->fetchOne('SELECT user_id, username, email, created_at, last_login, banned, ban_reason, banned_at,
            locked_until, lock_reason, locked_at, admin_role, computer FROM users WHERE user_id = :id', ['id' => $userId]);
        if ($r === null) {
            return null;
        }
        $until = $this->activeLock($r['locked_until']);
        return ['user_id' => (int)$r['user_id'], 'username' => (string)$r['username'], 'email' => (string)$r['email'],
            'created_at' => (int)$r['created_at'], 'last_login' => $r['last_login'] === null ? null : (int)$r['last_login'],
            'banned' => (int)$r['banned'] === 1, 'ban_reason' => $r['ban_reason'] === null ? null : (string)$r['ban_reason'],
            'banned_at' => $r['banned_at'] === null ? null : (int)$r['banned_at'], 'locked_until' => $until,
            'lock_reason' => $until === null || $r['lock_reason'] === null ? null : (string)$r['lock_reason'],
            'locked_at' => $until === null || $r['locked_at'] === null ? null : (int)$r['locked_at'],
            'admin_role' => self::role($r['admin_role']), 'computer' => (int)$r['computer'] === 1];
    }

    /** Whether the account is a computer player's (it cannot sign in). */
    public function isComputer(int $userId): bool
    {
        return (int)$this->db->fetchValue('SELECT computer FROM users WHERE user_id = :id', ['id' => $userId]) === 1;
    }

    /** A stored `admin_role` as one of the three roles, or null (no role, or a value that is not a role). */
    private static function role(mixed $stored): ?string
    {
        return is_string($stored) && AdminRoles::valid($stored) ? $stored : null;
    }

    /** A stored `locked_until` as the time the lock ends, or null when there is none or it has run out. */
    private function activeLock(mixed $until): ?int
    {
        return $until !== null && (int)$until > $this->clock->now() ? (int)$until : null;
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

    /**
     * Rename a player. The new name follows the sign-up rule (cleanName()) and must be free: names are compared as
     * sign-up compares them (case does not matter), so a player may change only the case of their own name.
     * @return array{from:string, to:string}
     * @throws GameError bad_username, username_taken, nothing_changed (the same name), no_player
     */
    public function rename(int $userId, string $username): array
    {
        $username = self::cleanName($username);
        return $this->db->transaction(function (Database $db) use ($userId, $username): array {
            $current = $db->fetchValue('SELECT username FROM users WHERE user_id = :id FOR UPDATE', ['id' => $userId]);
            if ($current === null) {
                throw new GameError('no_player');
            }
            if ($current === $username) {
                throw new GameError('nothing_changed');
            }
            if ($db->fetchValue('SELECT 1 FROM users WHERE username = :u AND user_id <> :id', ['u' => $username, 'id' => $userId]) !== null) {
                throw new GameError('username_taken');
            }
            $db->execute('UPDATE users SET username = :u WHERE user_id = :id', ['u' => $username, 'id' => $userId]);
            return ['from' => (string)$current, 'to' => $username];
        });
    }

    /**
     * A new random password: letters and digits that are hard to misread, in groups of five ("hq7ke-m3x9a-w2pdn"),
     * from the system's random source, and long enough for the rule on passwords.
     */
    public function generatePassword(): string
    {
        $length = min(max(15, $this->minPassword), $this->maxPassword - 4, 60);
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= ($i > 0 && $i % 5 === 0 ? '-' : '') . self::PASSWORD_CHARS[random_int(0, strlen(self::PASSWORD_CHARS) - 1)];
        }
        return $out;
    }

    /**
     * Give the player a new random password and end every session they have open (their session version goes up). Only the
     * hash is stored; the plain password is returned to the caller once. The caller revokes the API tokens.
     * @throws GameError no_player, computer_account (a computer player has no password to reset)
     */
    public function resetPassword(int $userId): string
    {
        if ($this->isComputer($userId)) {
            throw new GameError('computer_account');
        }
        $password = $this->generatePassword();
        $changed = $this->db->execute(
            'UPDATE users SET password_hash = :h, session_version = session_version + 1 WHERE user_id = :id',
            ['h' => password_hash($password, PASSWORD_BCRYPT), 'id' => $userId]
        );
        if ($changed === 0) {
            throw new GameError('no_player');
        }
        return $password;
    }

    /**
     * End every open session of the player: a session made under an older session version no longer finds the account.
     * @throws GameError no_player
     */
    public function endSessions(int $userId): void
    {
        if ($this->db->execute('UPDATE users SET session_version = session_version + 1 WHERE user_id = :id', ['id' => $userId]) === 0) {
            throw new GameError('no_player');
        }
    }

    /** The number every session of the player must carry to stay valid (0 for an account never signed out everywhere). */
    public function sessionVersion(int $userId): int
    {
        return (int)$this->db->fetchValue('SELECT session_version FROM users WHERE user_id = :id', ['id' => $userId]);
    }

    /**
     * Lock the player's account until $until (a Unix time): shut out like a ban, with the same effect on sessions and API
     * tokens, and open again by itself once the time has passed. A new lock replaces one in force.
     * @throws GameError bad_lock_until (not in the future, or more than MAX_LOCK ahead), bad_reason, no_player
     */
    public function lock(int $userId, int $until, string $reason): void
    {
        $now = $this->clock->now();
        if ($until <= $now || $until > $now + self::MAX_LOCK) {
            throw new GameError('bad_lock_until');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new GameError('bad_reason');
        }
        $this->db->execute('UPDATE users SET locked_until = :until, lock_reason = :r, locked_at = :now WHERE user_id = :id',
            ['until' => $until, 'r' => $reason, 'now' => $now, 'id' => $userId]);
    }

    /** Lift a lock early: true when one was in force. */
    public function unlock(int $userId): bool
    {
        return $this->db->execute('UPDATE users SET locked_until = NULL, lock_reason = NULL, locked_at = NULL
            WHERE user_id = :id AND locked_until > :now', ['id' => $userId, 'now' => $this->clock->now()]) > 0;
    }

    /**
     * True when $password is the account's password (the check sign-in makes), whatever the account's standing; false for a
     * wrong password or no such account. It records no sign-in.
     */
    public function verifyPassword(int $userId, string $password): bool
    {
        $hash = $this->db->fetchValue('SELECT password_hash FROM users WHERE user_id = :id', ['id' => $userId]);
        return is_string($hash) && $password !== '' && password_verify($password, $hash);
    }

    /** The player's admin role (AdminRoles), or null for none. */
    public function adminRole(int $userId): ?string
    {
        return self::role($this->db->fetchValue('SELECT admin_role FROM users WHERE user_id = :id', ['id' => $userId]));
    }

    /**
     * The player as the admin panel sees them on a request: only while they hold a role, are not banned or locked, and the
     * session was made under the account's current session version. Every admin request asks again, so a role taken away or
     * changed, a ban, a lock, a password reset or "sign out everywhere" takes effect on the next request.
     * @return array{user_id:int, username:string, role:string}|null
     */
    public function adminAccount(int $userId, int $version): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT user_id, username, admin_role FROM users WHERE user_id = :id AND admin_role IS NOT NULL AND banned = 0
             AND (locked_until IS NULL OR locked_until <= :now) AND session_version = :v',
            ['id' => $userId, 'now' => $this->clock->now(), 'v' => $version]
        );
        $role = $row === null ? null : self::role($row['admin_role']);
        return $row === null || $role === null ? null
            : ['user_id' => (int)$row['user_id'], 'username' => (string)$row['username'], 'role' => $role];
    }

    /**
     * Give the player an admin role, or take it away (null).
     * @return array{from:?string, to:?string}
     * @throws GameError bad_role, no_player, nothing_changed
     */
    public function setAdminRole(int $userId, ?string $role): array
    {
        if ($role !== null && !AdminRoles::valid($role)) {
            throw new GameError('bad_role');
        }
        return $this->db->transaction(function (Database $db) use ($userId, $role): array {
            $row = $db->fetchOne('SELECT admin_role FROM users WHERE user_id = :id FOR UPDATE', ['id' => $userId]);
            if ($row === null) {
                throw new GameError('no_player');
            }
            $from = self::role($row['admin_role']);
            if ($from === $role) {
                throw new GameError('nothing_changed');
            }
            $db->execute('UPDATE users SET admin_role = :role WHERE user_id = :id', ['role' => $role, 'id' => $userId]);
            return ['from' => $from, 'to' => $role];
        });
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

    /**
     * The player signed in on a session made under $version, when they may play: not banned and not locked. A $version that
     * is no longer the account's (it signed out everywhere, or its password was reset) finds nobody; null skips that check.
     * @return array{user_id:int, username:string}|null
     */
    public function find(int $userId, ?int $version = null): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT user_id, username FROM users WHERE user_id = :id AND banned = 0 AND computer = 0 AND (locked_until IS NULL OR locked_until <= :now)'
            . ($version === null ? '' : ' AND session_version = :v'),
            ['id' => $userId, 'now' => $this->clock->now()] + ($version === null ? [] : ['v' => $version])
        );
        return $row === null ? null : ['user_id' => (int)$row['user_id'], 'username' => (string)$row['username']];
    }
}
