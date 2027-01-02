<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Database;

/**
 * The family's own table of sectors (database/migrations/traders/0001_sectors.sql): the zone of each sector of a round's universe. The
 * sectors' numbers, positions and warp links are the core map's (GameMap), so this holds only what the map does not. It stores and
 * reads; UniverseService decides.
 */
final class UniverseStore
{
    /** Rows a bulk insert sends at once. */
    private const CHUNK = 500;

    public function __construct(private Database $db) {}

    /** Store the round's sectors, in place of those it had. Runs inside the transaction of whoever made the universe. */
    public function replace(int $roundId, Universe $universe): void
    {
        $this->db->execute('DELETE FROM tr_sectors WHERE round_id = :r', ['r' => $roundId]);
        foreach (array_chunk($universe->sectors, self::CHUNK) as $chunk) {
            $rows = [];
            foreach ($chunk as $s) {
                array_push($rows, $roundId, $s['no'], $s['zone']);
            }
            $this->db->execute('INSERT INTO tr_sectors (round_id, sector_no, zone) VALUES '
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')), $rows);
        }
    }

    /** How many sectors the round's universe has. */
    public function count(int $roundId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $roundId]);
    }

    /**
     * How many sectors each zone has in the round.
     * @return array<string,int> zone key => sectors, every zone listed
     */
    public function zoneCounts(int $roundId): array
    {
        $out = array_fill_keys(Zone::keys(), 0);
        foreach ($this->db->fetchAll('SELECT zone, COUNT(*) AS n FROM tr_sectors WHERE round_id = :r GROUP BY zone', ['r' => $roundId]) as $row) {
            $out[(string)$row['zone']] = (int)$row['n'];
        }
        return $out;
    }

    /** The zone of a sector, or null for a number the round's universe does not have. */
    public function zoneOf(int $roundId, int $sector): ?Zone
    {
        $zone = $this->db->fetchValue('SELECT zone FROM tr_sectors WHERE round_id = :r AND sector_no = :n', ['r' => $roundId, 'n' => $sector]);
        return $zone === null ? null : Zone::tryFrom((string)$zone);
    }

    /**
     * The zones of some sectors.
     * @param list<int> $sectors
     * @return array<int,Zone> sector number => its zone, for the sectors the universe has
     */
    public function zonesOf(int $roundId, array $sectors): array
    {
        $out = [];
        foreach (array_chunk($sectors, self::CHUNK) as $chunk) {
            $rows = $this->db->fetchAll('SELECT sector_no, zone FROM tr_sectors WHERE round_id = ? AND sector_no IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')', [$roundId, ...$chunk]);
            foreach ($rows as $row) {
                $out[(int)$row['sector_no']] = Zone::tryFrom((string)$row['zone']) ?? Zone::Open;
            }
        }
        return $out;
    }

    /**
     * The sectors of a zone, in order of number.
     * @return list<int>
     */
    public function inZone(int $roundId, Zone $zone): array
    {
        return array_map('intval', array_column($this->db->fetchAll(
            'SELECT sector_no FROM tr_sectors WHERE round_id = :r AND zone = :z ORDER BY sector_no', ['r' => $roundId, 'z' => $zone->value]), 'sector_no'));
    }

    /** Clear the round's sectors (the family's round purge). */
    public function purge(int $roundId): void
    {
        $this->db->execute('DELETE FROM tr_sectors WHERE round_id = :r', ['r' => $roundId]);
    }
}
