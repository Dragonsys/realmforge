<?php

declare(strict_types=1);

namespace RealmForge\Engine\Adapters;

use RealmForge\Core\Database;
use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;

/**
 * The empire family's Boons: rows in empire_effects with the feature's source, which an empire's state reads as its
 * timed effects while they last.
 */
final class EmpireBoons implements Boons
{
    public function __construct(private Database $db) {}

    public function grant(Owner $owner, string $source, array $modifiers, int $until): void
    {
        $this->revoke($owner, $source);
        foreach ($modifiers as $modifier => $value) {
            $this->db->execute(
                'INSERT INTO empire_effects (empire_id, modifier, value, source, expires_at) VALUES (:e, :m, :v, :s, :until)',
                ['e' => self::id($owner), 'm' => (string)$modifier, 'v' => (float)$value, 's' => $source, 'until' => $until]
            );
        }
    }

    public function revoke(Owner $owner, string $source): void
    {
        $this->db->execute('DELETE FROM empire_effects WHERE empire_id = :e AND source = :s',
            ['e' => self::id($owner), 's' => $source]);
    }

    private static function id(Owner $owner): int
    {
        if ($owner->kind !== EmpirePurse::KIND) {
            throw new \InvalidArgumentException("Empire boons go to empires, not {$owner->kind}");
        }
        return $owner->id;
    }
}
