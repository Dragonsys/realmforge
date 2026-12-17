<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The map's tables (database/migrations/core/0013_maps.sql): a round's map row, its places, the links of a graph and what
 * stands on the places. It stores and reads; GameMap decides. The core knows no empires: an occupant is a kind and the
 * family's own id for it.
 */
final class MapStore
{
    /** Rows a bulk insert sends at once. */
    private const CHUNK = 250;

    public function __construct(private Database $db) {}

    /** Whether the round has a map. */
    public function exists(int $roundId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM maps WHERE round_id = :r', ['r' => $roundId]) !== null;
    }

    /** Lock the round's map row for the rest of the transaction; false when the round has none. */
    public function lock(int $roundId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM maps WHERE round_id = :r FOR UPDATE', ['r' => $roundId]) !== null;
    }

    /** @return ?array{kind:string, width:int, height:int, neighbours:int, created_at:int} */
    public function info(int $roundId): ?array
    {
        $r = $this->db->fetchOne('SELECT kind, width, height, neighbours, created_at FROM maps WHERE round_id = :r', ['r' => $roundId]);
        return $r === null ? null : ['kind' => (string)$r['kind'], 'width' => (int)$r['width'], 'height' => (int)$r['height'],
            'neighbours' => (int)$r['neighbours'], 'created_at' => (int)$r['created_at']];
    }

    /**
     * Store a new map: the row, its places in order and the links (each pair once, kept both ways).
     * @param array<string,mixed> $spec the normalized section
     * @param array{places:list<array{key:string, x:int, y:int, terrain:string}>, links:list<array{0:string,1:string,2:int}>} $layout
     */
    public function create(int $roundId, array $spec, array $layout, int $now): void
    {
        $this->db->execute('INSERT INTO maps (round_id, kind, width, height, neighbours, created_at) VALUES (:r, :k, :w, :h, :n, :now)',
            ['r' => $roundId, 'k' => $spec['kind'], 'w' => $spec['width'], 'h' => $spec['height'], 'n' => $spec['neighbours'], 'now' => $now]);
        $rows = [];
        foreach ($layout['places'] as $i => $p) {
            $rows[] = [$roundId, $p['key'], $i + 1, $p['x'], $p['y'], $p['terrain']];
        }
        $this->insert('map_places', ['round_id', 'place_key', 'seq', 'x', 'y', 'terrain'], $rows);
        $rows = [];
        foreach ($layout['links'] as [$a, $b, $weight]) {
            array_push($rows, [$roundId, $a, $b, $weight], [$roundId, $b, $a, $weight]);
        }
        $this->insert('map_links', ['round_id', 'place_a', 'place_b', 'weight'], $rows);
    }

    /** @param list<string> $columns @param list<list<int|string>> $rows @param bool $ignore leave the rows that exist already as they are */
    private function insert(string $table, array $columns, array $rows, bool $ignore = false): void
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->db->execute('INSERT ' . ($ignore ? 'IGNORE ' : '') . "INTO $table (" . implode(', ', $columns) . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($columns), '?')) . ')')),
                array_merge(...$chunk));
        }
    }

    /** The round's map and all that is on it goes (the tables cascade from the map row). */
    public function clear(int $roundId): void
    {
        $this->db->execute('DELETE FROM maps WHERE round_id = :r', ['r' => $roundId]);
    }

    /** Clear a round's map when it ends. */
    public static function purgeRound(Database $db, int $roundId): void
    {
        (new self($db))->clear($roundId);
    }

    /** @return list<array{key:string, seq:int, x:int, y:int, terrain:string}> the places in the order they were made */
    public function places(int $roundId): array
    {
        return array_map(static fn(array $r): array => ['key' => (string)$r['place_key'], 'seq' => (int)$r['seq'], 'x' => (int)$r['x'],
            'y' => (int)$r['y'], 'terrain' => (string)$r['terrain']],
            $this->db->fetchAll('SELECT place_key, seq, x, y, terrain FROM map_places WHERE round_id = :r ORDER BY seq', ['r' => $roundId]));
    }

    /** @return list<array{a:string, b:string, weight:int}> each link once */
    public function links(int $roundId): array
    {
        return array_map(static fn(array $r): array => ['a' => (string)$r['place_a'], 'b' => (string)$r['place_b'], 'weight' => (int)$r['weight']],
            $this->db->fetchAll('SELECT place_a, place_b, weight FROM map_links WHERE round_id = :r AND place_a < place_b ORDER BY place_a, place_b',
                ['r' => $roundId]));
    }

    /** @return list<array{kind:string, ref:int, place:string, owner_kind:?string, owner_ref:?int}> in the order they were placed */
    public function occupants(int $roundId, ?string $kind = null): array
    {
        return array_map(static fn(array $r): array => ['kind' => (string)$r['kind'], 'ref' => (int)$r['ref_id'], 'place' => (string)$r['place_key'],
            'owner_kind' => $r['owner_kind'] === null ? null : (string)$r['owner_kind'],
            'owner_ref' => $r['owner_ref'] === null ? null : (int)$r['owner_ref']],
            $this->db->fetchAll('SELECT kind, ref_id, place_key, owner_kind, owner_ref FROM map_occupants WHERE round_id = :r'
                . ($kind === null ? '' : ' AND kind = :k') . ' ORDER BY placed_at, kind, ref_id',
                ['r' => $roundId] + ($kind === null ? [] : ['k' => $kind])));
    }

    /** The place a thing stands on, or null when it is not on the map. @return ?array{key:string, seq:int, x:int, y:int, terrain:string} */
    public function standing(int $roundId, string $kind, int $ref): ?array
    {
        $r = $this->db->fetchOne(
            'SELECT p.place_key, p.seq, p.x, p.y, p.terrain FROM map_occupants o
             JOIN map_places p ON p.round_id = o.round_id AND p.place_key = o.place_key
             WHERE o.round_id = :r AND o.kind = :k AND o.ref_id = :ref',
            ['r' => $roundId, 'k' => $kind, 'ref' => $ref]);
        return $r === null ? null : ['key' => (string)$r['place_key'], 'seq' => (int)$r['seq'], 'x' => (int)$r['x'], 'y' => (int)$r['y'],
            'terrain' => (string)$r['terrain']];
    }

    public function countOccupants(int $roundId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM map_occupants WHERE round_id = :r', ['r' => $roundId]);
    }

    /** Put a thing on a place (replacing where it stood before, if it was on the map already). */
    public function put(int $roundId, string $kind, int $ref, string $place, ?string $ownerKind, ?int $ownerRef, int $now): void
    {
        // (No VALUES() here, as in RateLimiter: MySQL deprecates it and MariaDB has no row aliases.)
        $this->db->execute(
            'INSERT INTO map_occupants (round_id, kind, ref_id, place_key, owner_kind, owner_ref, placed_at)
             VALUES (:r, :k, :ref, :p, :owner_kind, :owner_ref, :now)
             ON DUPLICATE KEY UPDATE place_key = :p2, owner_kind = :owner_kind2, owner_ref = :owner_ref2, placed_at = :now2',
            ['r' => $roundId, 'k' => $kind, 'ref' => $ref, 'p' => $place, 'owner_kind' => $ownerKind, 'owner_ref' => $ownerRef,
                'now' => $now, 'p2' => $place, 'owner_kind2' => $ownerKind, 'owner_ref2' => $ownerRef, 'now2' => $now]);
    }

    /** The places a viewer has seen (the table map_seen, for `fog.mode: explored`). @return list<string> */
    public function seen(int $roundId, string $kind, int $ref): array
    {
        return array_map('strval', array_column($this->db->fetchAll(
            'SELECT place_key FROM map_seen WHERE round_id = :r AND viewer_kind = :k AND viewer_ref = :ref ORDER BY place_key',
            ['r' => $roundId, 'k' => $kind, 'ref' => $ref]), 'place_key'));
    }

    /** Remember that a viewer has seen these places (those it has seen already stay as they are). @param list<string> $places */
    public function markSeen(int $roundId, string $kind, int $ref, array $places, int $now): void
    {
        $this->insert('map_seen', ['round_id', 'viewer_kind', 'viewer_ref', 'place_key', 'seen_at'],
            array_map(static fn(string $p): array => [$roundId, $kind, $ref, $p, $now], $places), true);
    }

    /** A viewer that is placed anew or leaves the map forgets what it had seen. */
    public function forgetSeen(int $roundId, string $kind, int $ref): void
    {
        $this->db->execute('DELETE FROM map_seen WHERE round_id = :r AND viewer_kind = :k AND viewer_ref = :ref',
            ['r' => $roundId, 'k' => $kind, 'ref' => $ref]);
    }

    /** Take a thing off the map; false when it was not on it. */
    public function remove(int $roundId, string $kind, int $ref): bool
    {
        return $this->db->execute('DELETE FROM map_occupants WHERE round_id = :r AND kind = :k AND ref_id = :ref',
            ['r' => $roundId, 'k' => $kind, 'ref' => $ref]) > 0;
    }
}
