<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Database;
use RealmForge\Core\MapStore;

/**
 * What the ships' services read of the round's universe: which sectors a sector is linked to, where each stands in the disc, and what to call
 * it. The sectors and links are the core map's (maps, map_places and map_links), so this reads those tables; it never writes them except to
 * keep the core map's record of where the ships stand and what they have seen, which the galaxy map's fog reads (`travel.fog`: `explored`).
 * With no fog the map shows every sector to everyone, so ships are left off it and nobody's position is given away.
 */
final class SectorMap
{
    private readonly MapStore $store;

    /** @param string $nameTemplate the `universe.name` setting, with {n} for the sector's number */
    public function __construct(private Database $db, private UniverseStore $universe, private string $nameTemplate, private bool $fog)
    {
        $this->store = new MapStore($db);
    }

    /** Whether the round's universe has a sector with this number. */
    public function exists(int $roundId, int $sector): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM tr_sectors WHERE round_id = :r AND sector_no = :n', ['r' => $roundId, 'n' => $sector]) !== null;
    }

    /** What the sector is called: the universe's name template with its number in it. */
    public function name(int $sector): string
    {
        return strtr($this->nameTemplate, ['{n}' => (string)$sector]);
    }

    /**
     * Sectors with their names and zones, as an answer lists them.
     * @param list<int> $sectors
     * @return list<array{sector:int, name:string, zone:string}>
     */
    public function describe(int $roundId, array $sectors): array
    {
        $zones = $this->universe->zonesOf($roundId, $sectors);
        return array_map(fn(int $s): array => ['sector' => $s, 'name' => $this->name($s), 'zone' => ($zones[$s] ?? Zone::Open)->value], $sectors);
    }

    /**
     * The sectors a sector is linked to, in order of number.
     * @return list<int>
     */
    public function near(int $roundId, int $sector): array
    {
        $near = array_map('intval', array_column($this->db->fetchAll(
            'SELECT place_b FROM map_links WHERE round_id = :r AND place_a = :a', ['r' => $roundId, 'a' => (string)$sector]), 'place_b'));
        sort($near);
        return $near;
    }

    /**
     * Every sector and the sectors it is linked to, for the plotter and the scans.
     * @return array<int,list<int>> sector => its links in order of number
     */
    public function adjacency(int $roundId): array
    {
        $near = [];
        foreach ($this->db->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r', ['r' => $roundId]) as $row) {
            $near[(int)$row['place_a']][] = (int)$row['place_b'];
        }
        foreach ($near as &$list) {
            sort($list);
        }
        return $near;
    }

    /**
     * Where a sector stands in the disc, in light-years from sector 1.
     * @return ?array{x:int, y:int}
     */
    public function position(int $roundId, int $sector): ?array
    {
        $row = $this->db->fetchOne('SELECT x, y FROM map_places WHERE round_id = :r AND place_key = :k', ['r' => $roundId, 'k' => (string)$sector]);
        return $row === null ? null : ['x' => (int)$row['x'], 'y' => (int)$row['y']];
    }

    /** A ship now stands in a sector: the core map is told, when the galaxy map has a fog that needs it. */
    public function stand(int $roundId, int $shipId, int $sector, int $now): void
    {
        if ($this->fog) {
            $this->store->put($roundId, 'empire', $shipId, (string)$sector, null, null, $now);
        }
    }

    /**
     * A ship has seen these sectors: the core map remembers them for the fog, and shows them to the ship from then on.
     * @param list<int> $sectors
     */
    public function see(int $roundId, int $shipId, array $sectors, int $now): void
    {
        if ($this->fog && $sectors !== []) {
            $this->store->markSeen($roundId, 'empire', $shipId, array_map('strval', $sectors), $now);
        }
    }
}
