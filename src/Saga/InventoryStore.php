<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Database;

/**
 * What the Saga family reads and writes about the things characters own (docs/SAGA_PLAN.md#shared-data-model, table `saga_inventory`).
 * A row is an item a character carries (`slot` empty) or one it wears (`slot` is where), always inside the caller's transaction and
 * after it has taken the character's row, so two actions on one pack never overlap. Who may hold what is the services' business; this
 * class only counts.
 */
final class InventoryStore
{
    public function __construct(private Database $db) {}

    /**
     * Everything the character owns: what it carries (`slot` empty) and what it wears.
     * @return list<array{item:string, slot:string, quantity:int}>
     */
    public function rows(int $characterId): array
    {
        return array_map(static fn(array $r): array => ['item' => (string)$r['item'], 'slot' => (string)$r['slot'], 'quantity' => (int)$r['quantity']],
            $this->db->fetchAll('SELECT item, slot, quantity FROM saga_inventory WHERE character_id = :c ORDER BY slot, item', ['c' => $characterId]));
    }

    /**
     * What the character carries and wears of each item.
     * @return array{carried:array<string,int>, worn:array<string,string>} the carried items with how many, and slot => the item worn there
     */
    public function pack(int $characterId): array
    {
        $carried = [];
        $worn = [];
        foreach ($this->rows($characterId) as $r) {
            if ($r['slot'] === '') {
                $carried[$r['item']] = $r['quantity'];
            } else {
                $worn[$r['slot']] = $r['item'];
            }
        }
        return ['carried' => $carried, 'worn' => $worn];
    }

    /** Put some of an item into the pack. */
    public function add(int $characterId, string $item, int $quantity): void
    {
        $this->db->execute("INSERT INTO saga_inventory (character_id, item, slot, quantity) VALUES (:c, :i, '', :q)
            ON DUPLICATE KEY UPDATE quantity = quantity + :q2", ['c' => $characterId, 'i' => $item, 'q' => $quantity, 'q2' => $quantity]);
    }

    /** Take some of an item out of the pack; the row goes when none is left. The caller has checked there is that much. */
    public function take(int $characterId, string $item, int $quantity): void
    {
        $this->db->execute("UPDATE saga_inventory SET quantity = quantity - :q WHERE character_id = :c AND item = :i AND slot = ''",
            ['q' => $quantity, 'c' => $characterId, 'i' => $item]);
        $this->db->execute("DELETE FROM saga_inventory WHERE character_id = :c AND item = :i AND slot = '' AND quantity <= 0", ['c' => $characterId, 'i' => $item]);
    }

    /** Wear an item in a slot (the slot is empty: see unwear()). */
    public function wear(int $characterId, string $item, string $slot): void
    {
        $this->db->execute('INSERT INTO saga_inventory (character_id, item, slot, quantity) VALUES (:c, :i, :s, 1)', ['c' => $characterId, 'i' => $item, 's' => $slot]);
    }

    /** Stop wearing what is in a slot, and answer what it was (null when nothing was). The item is not put in the pack: see add(). */
    public function unwear(int $characterId, string $slot): ?string
    {
        $item = $this->db->fetchValue('SELECT item FROM saga_inventory WHERE character_id = :c AND slot = :s', ['c' => $characterId, 's' => $slot]);
        if ($item === null) {
            return null;
        }
        $this->db->execute('DELETE FROM saga_inventory WHERE character_id = :c AND slot = :s', ['c' => $characterId, 's' => $slot]);
        return (string)$item;
    }
}
