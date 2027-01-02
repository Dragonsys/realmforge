<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Database;

/**
 * The explored-sector record (database/migrations/traders/0002_ships.sql, table `tr_explored`; docs/TRADERS_PARITY.md row U-28): one row
 * for each sector a ship has visited or seen from afar, with when it first and last saw it. It stores and reads; the services decide what
 * counts as seeing. It runs inside the caller's transaction.
 */
final class ExploredStore
{
    public function __construct(private Database $db) {}

    /**
     * Record that a ship has seen these sectors at $now, and whether it stood in them ($visited). A sector it has seen before keeps its first
     * time and takes the new last one, and stays visited once it has been. Returns the sectors it had not seen before.
     * @param list<int> $sectors
     * @return list<int>
     */
    public function mark(int $shipId, array $sectors, bool $visited, int $now): array
    {
        $sectors = array_values(array_unique($sectors));
        if ($sectors === []) {
            return [];
        }
        $holes = implode(',', array_fill(0, count($sectors), '?'));
        $known = array_map('intval', array_column($this->db->fetchAll(
            "SELECT sector_no FROM tr_explored WHERE ship_id = ? AND sector_no IN ($holes)", [$shipId, ...$sectors]), 'sector_no'));
        $new = array_values(array_diff($sectors, $known));
        if ($known !== []) {
            $this->db->execute('UPDATE tr_explored SET last_seen = ?, visited = GREATEST(visited, ?) WHERE ship_id = ? AND sector_no IN ('
                . implode(',', array_fill(0, count($known), '?')) . ')', [$now, (int)$visited, $shipId, ...$known]);
        }
        if ($new !== []) {
            $rows = [];
            foreach ($new as $sector) {
                array_push($rows, $shipId, $sector, $now, $now, (int)$visited);
            }
            $this->db->execute('INSERT INTO tr_explored (ship_id, sector_no, first_seen, last_seen, visited) VALUES '
                . implode(', ', array_fill(0, count($new), '(?, ?, ?, ?, ?)')), $rows);
        }
        return $new;
    }

    /** How many sectors the ship has explored. */
    public function count(int $shipId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM tr_explored WHERE ship_id = :s', ['s' => $shipId]);
    }

    /**
     * What the ship has explored, in order of sector number.
     * @return list<array{sector:int, first_seen:int, last_seen:int, visited:bool}>
     */
    public function all(int $shipId): array
    {
        return array_map(static fn(array $r): array => ['sector' => (int)$r['sector_no'], 'first_seen' => (int)$r['first_seen'],
            'last_seen' => (int)$r['last_seen'], 'visited' => (int)$r['visited'] === 1],
            $this->db->fetchAll('SELECT sector_no, first_seen, last_seen, visited FROM tr_explored WHERE ship_id = :s ORDER BY sector_no', ['s' => $shipId]));
    }
}
