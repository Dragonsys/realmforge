<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin's choices for the top navigation (docs/RULESETS.md#navigation): which links are hidden and the order they come
 * in. They are one server setting, `navigation` in the `settings` table (JSON `{"hide":[...],"order":[...]}`), and win
 * over the ruleset's own `navigation` section. Settings::reset() leaves them alone and the ruleset switch deletes them
 * (the keys belong to the old ruleset); the Navigation page has its own button to go back to the ruleset's choices.
 */
final class NavigationSettings
{
    public const NAME = 'navigation';

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * The stored choices, or null when the admin has made none (or the table is not there yet).
     * @return ?array{hide:list<string>, order:list<string>}
     */
    public function get(): ?array
    {
        try {
            $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::NAME]);
        } catch (\PDOException) {
            return null;
        }
        $data = $value === null ? null : json_decode((string)$value, true);
        if (!is_array($data)) {
            return null;
        }
        return ['hide' => self::keys($data['hide'] ?? []), 'order' => self::keys($data['order'] ?? [])];
    }

    /**
     * Store the choices.
     * @param list<string> $hide keys to leave out @param list<string> $order keys in the order they come
     */
    public function save(array $hide, array $order): void
    {
        $json = json_encode(['hide' => self::keys($hide), 'order' => self::keys($order)]);
        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => self::NAME, 'v' => $json, 't' => $this->clock->now(), 'v2' => $json, 't2' => $this->clock->now()]
        );
    }

    /** Forget the choices, so the ruleset's apply again. */
    public function clear(): void
    {
        $this->db->execute('DELETE FROM settings WHERE name = :n', ['n' => self::NAME]);
    }

    /** @return list<string> the strings of a list, without repeats */
    private static function keys(mixed $list): array
    {
        return is_array($list) ? array_values(array_unique(array_filter($list, 'is_string'))) : [];
    }
}
