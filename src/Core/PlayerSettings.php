<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A player's own settings for the game's pages, kept across rounds: a reminder they switched on, the filters they
 * chose for a list. Each is stored as JSON under a name (player_settings); a family names its own.
 */
final class PlayerSettings
{
    public const NAME_PATTERN = '/^[a-z][a-z0-9_.]{0,47}$/';

    public function __construct(private Database $db) {}

    /** The stored value, or $default when there is none. */
    public function get(int $userId, string $name, mixed $default = null): mixed
    {
        $value = $this->db->fetchValue('SELECT value FROM player_settings WHERE user_id = :u AND name = :n',
            ['u' => $userId, 'n' => $name]);
        return $value === null ? $default : json_decode((string)$value, true);
    }

    /** Store a value (anything json_encode takes). */
    public function set(int $userId, string $name, mixed $value): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException("bad player setting name: $name");
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $this->db->execute(
            'INSERT INTO player_settings (user_id, name, value) VALUES (:u, :n, :v) ON DUPLICATE KEY UPDATE value = :v2',
            ['u' => $userId, 'n' => $name, 'v' => $json, 'v2' => $json]
        );
    }
}
