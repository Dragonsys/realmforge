<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\MapStore;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * The units of the Orders family (docs/ORDERS_PLAN.md#units-and-orders): making them when a side joins, and listing them with the
 * places each may reach. A unit's place is not kept here but on the core's map, as a `unit` occupant owned by its side; this
 * class reads it from there and puts new units there through GameMap.
 */
final class UnitService
{
    /** What a unit's name may look like: up to 32 letters, digits, spaces, dots, dashes or apostrophes, starting with a letter or digit. */
    private const NAME_PATTERN = "/^[\\p{L}\\p{N}][\\p{L}\\p{N} .'\\-]{0,30}[\\p{L}\\p{N}.]?$/u";

    private MapStore $store;

    public function __construct(private Database $db, private GameMap $map, private OrdersRulesetInterface $ruleset, private RoundMap $facts)
    {
        $this->store = new MapStore($db);
    }

    /**
     * Make a unit for a side, inside the caller's transaction, and stand it on the map: on $place, or where the map's own placement
     * says when $place is null, and may be given a name. Returns the unit's id.
     * @throws \LogicException when the ruleset asks for a unit type it does not have, or one that may not stand where it is put
     * @throws GameError map_full when the place is taken, or the map has no free place
     */
    public function create(int $roundId, int $sideId, string $type, ?string $place, int $turnNo, ?string $name = null): int
    {
        $types = $this->ruleset->unitTypes();
        if (!isset($types[$type])) {
            throw new \LogicException("The ruleset's start gives a side a unit of type '$type', which it does not have");
        }
        $this->db->execute("INSERT INTO ord_units (round_id, side_id, type, name, created_turn, state) VALUES (:r, :s, :t, :name, :turn, '{}')",
            ['r' => $roundId, 's' => $sideId, 't' => $type, 'name' => $name, 'turn' => $turnNo]);
        $unit = $this->db->lastInsertId();
        $owner = ['kind' => 'side', 'ref' => $sideId];
        if ($place === null) {
            $place = $this->map->place($roundId, 'unit', $unit, $owner);
        } else {
            foreach ($this->store->occupants($roundId, 'unit') as $o) {
                if ($o['place'] === $place) {
                    throw new GameError('map_full');
                }
            }
            $this->map->put($roundId, 'unit', $unit, $place, $owner);
        }
        $ground = $this->facts->of($roundId)['terrain'][$place] ?? '';
        if (!in_array($ground, $types[$type]['terrain'], true)) {
            throw new \LogicException("A unit of type '$type' may not stand on $ground ($place)");
        }
        return $unit;
    }

    /** Whether a name is one a unit may have: 1 to 32 characters, no double spaces (see NAME_PATTERN). */
    public static function validName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1 && !str_contains($name, '  ');
    }

    /**
     * A side's units still in play, lowest id first: `unit_id`, `type`, `name` (null for none), `place` (its key on the map), `power`,
     * `can_move`, `moves` (the places it may move to: its neighbours on terrain its type may enter, none for a type that does not
     * move) and `reach` (the places an order of the unit may name: those neighbours, whether or not the type moves).
     * @return list<array{unit_id:int, type:string, name:?string, place:string, power:int, can_move:bool, moves:list<string>, reach:list<string>}>
     */
    public function forSide(int $roundId, int $sideId): array
    {
        $types = $this->ruleset->unitTypes();
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT u.unit_id, u.type, u.name, o.place_key FROM ord_units u
             LEFT JOIN map_occupants o ON o.round_id = u.round_id AND o.kind = 'unit' AND o.ref_id = u.unit_id
             WHERE u.side_id = :s AND u.status = 'active' ORDER BY u.unit_id", ['s' => $sideId]) as $r) {
            $type = $types[(string)$r['type']] ?? null;
            if ($type === null || $r['place_key'] === null) {
                continue;   // a unit the ruleset no longer has, or one that is off the map: it cannot be ordered
            }
            $reach = $this->facts->reachable($roundId, (string)$r['place_key'], $type['terrain']);
            $out[] = ['unit_id' => (int)$r['unit_id'], 'type' => (string)$r['type'], 'name' => $r['name'] === null ? null : (string)$r['name'],
                'place' => (string)$r['place_key'], 'power' => $type['power'], 'can_move' => $type['moves'],
                'moves' => $type['moves'] ? $reach : [], 'reach' => $reach];
        }
        return $out;
    }

    /**
     * Every unit a side has had, in play or not, by id: what an order is checked against.
     * @return array<int,array{type:string, status:string, place:?string}>
     */
    public function owned(int $roundId, int $sideId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT u.unit_id, u.type, u.status, o.place_key FROM ord_units u
             LEFT JOIN map_occupants o ON o.round_id = u.round_id AND o.kind = 'unit' AND o.ref_id = u.unit_id
             WHERE u.round_id = :r AND u.side_id = :s ORDER BY u.unit_id", ['r' => $roundId, 's' => $sideId]) as $r) {
            $out[(int)$r['unit_id']] = ['type' => (string)$r['type'], 'status' => (string)$r['status'],
                'place' => $r['place_key'] === null ? null : (string)$r['place_key']];
        }
        return $out;
    }

    /**
     * One unit of a round, whoever owns it, or null when the round has no such unit: its `side_id`, `type`, `status` and `place`.
     * @return ?array{unit_id:int, side_id:int, type:string, name:?string, status:string, place:?string}
     */
    public function find(int $roundId, int $unitId): ?array
    {
        $r = $this->db->fetchOne(
            "SELECT u.unit_id, u.side_id, u.type, u.name, u.status, o.place_key FROM ord_units u
             LEFT JOIN map_occupants o ON o.round_id = u.round_id AND o.kind = 'unit' AND o.ref_id = u.unit_id
             WHERE u.round_id = :r AND u.unit_id = :u", ['r' => $roundId, 'u' => $unitId]);
        return $r === null ? null : ['unit_id' => (int)$r['unit_id'], 'side_id' => (int)$r['side_id'], 'type' => (string)$r['type'],
            'name' => $r['name'] === null ? null : (string)$r['name'], 'status' => (string)$r['status'],
            'place' => $r['place_key'] === null ? null : (string)$r['place_key']];
    }

    /**
     * Give a unit of the side a name, or take its name away with an empty one.
     * @throws GameError bad_unit_name, not_your_unit, unit_gone
     */
    public function rename(int $roundId, int $sideId, int $unitId, string $name): ?string
    {
        $name = trim($name);
        if ($name !== '' && !self::validName($name)) {
            throw new GameError('bad_unit_name');
        }
        return $this->db->transaction(function () use ($roundId, $sideId, $unitId, $name): ?string {
            $unit = $this->find($roundId, $unitId);
            if ($unit === null || $unit['side_id'] !== $sideId) {
                throw new GameError('not_your_unit');
            }
            if ($unit['status'] !== 'active') {
                throw new GameError('unit_gone');
            }
            $this->db->execute('UPDATE ord_units SET name = :n WHERE unit_id = :u', ['n' => $name === '' ? null : $name, 'u' => $unitId]);
            return $name === '' ? null : $name;
        });
    }
}
