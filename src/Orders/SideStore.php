<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;

/**
 * What the Orders family reads about its sides (docs/ORDERS_PLAN.md#data-model, table `ord_sides`): who plays, how many are in play,
 * the rankings and the final standings. Phase 2 adds the service that joins a round and changes a side; this class only reads and
 * clears.
 */
final class SideStore
{
    public function __construct(private Database $db) {}

    /** The player's side in a round, or null. @return ?array{side_id:int, name:string, seat:?string, status:string, score:int} */
    public function forPlayer(int $roundId, int $userId): ?array
    {
        $r = $this->db->fetchOne('SELECT side_id, name, seat, status, score FROM ord_sides WHERE round_id = :r AND user_id = :u',
            ['r' => $roundId, 'u' => $userId]);
        return $r === null ? null : self::side($r);
    }

    /** The ids of a side's units still in play, lowest first. @return list<int> */
    public function unitIds(int $sideId): array
    {
        return array_map(static fn(array $r): int => (int)$r['unit_id'], $this->db->fetchAll(
            "SELECT unit_id FROM ord_units WHERE side_id = :s AND status = 'active' ORDER BY unit_id", ['s' => $sideId]));
    }

    /** How many sides are in play (not out); with $since, only those that joined then or have written an order since. */
    public function countInPlay(int $roundId, ?int $since = null): int
    {
        if ($since === null) {
            return (int)$this->db->fetchValue("SELECT COUNT(*) FROM ord_sides WHERE round_id = :r AND status <> 'out'", ['r' => $roundId]);
        }
        return (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM ord_sides s WHERE s.round_id = :r AND s.status <> 'out' AND (s.joined_at >= :a
                OR EXISTS (SELECT 1 FROM ord_orders o WHERE o.side_id = s.side_id AND o.updated_at >= :b))",
            ['r' => $roundId, 'a' => $since, 'b' => $since]);
    }

    /**
     * The round's sides, best first, as the rankings table reads them: `rank`, `name`, `score`, the `units` each has (also a column of
     * the table), and the side's `side_id` and `status`. A side that is out of play is left out, as the fallen of the empire family are.
     * $sort `units` orders by the number of units; anything else by score.
     * @return list<array<string,mixed>>
     */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        $order = $sort === 'units' ? 'units DESC, s.score DESC' : 's.score DESC, units DESC';
        $rows = $this->db->fetchAll(
            "SELECT s.side_id, s.name, s.status, s.score, (SELECT COUNT(*) FROM ord_units u WHERE u.side_id = s.side_id AND u.status = 'active') AS units
             FROM ord_sides s WHERE s.round_id = :r AND s.status <> 'out' ORDER BY $order, s.side_id LIMIT " . max(1, min(1000, $limit)),
            ['r' => $roundId]);
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = ['rank' => $i + 1, 'side_id' => (int)$r['side_id'], 'name' => (string)$r['name'], 'race' => null, 'land' => 0,
                'population' => 0, 'status' => (string)$r['status'], 'score' => (int)$r['score'],
                'columns' => ['units' => (int)$r['units']]];
        }
        return $out;
    }

    /**
     * Every side of a round with its player's name, best first (the round's archive, RoundHooks::finalStandings()).
     * @return list<array{side_id:int, name:string, username:string, score:int, status:string, units:int}>
     */
    public function standings(Database $db, int $roundId): array
    {
        $rows = $db->fetchAll(
            "SELECT s.side_id, s.name, s.status, s.score, u.username,
                    (SELECT COUNT(*) FROM ord_units o WHERE o.side_id = s.side_id AND o.status = 'active') AS units
             FROM ord_sides s JOIN users u ON u.user_id = s.user_id WHERE s.round_id = :r
             ORDER BY (s.status = 'out'), s.score DESC, s.side_id", ['r' => $roundId]);
        return array_map(static fn(array $r): array => ['side_id' => (int)$r['side_id'], 'name' => (string)$r['name'],
            'username' => (string)$r['username'], 'score' => (int)$r['score'], 'status' => (string)$r['status'], 'units' => (int)$r['units']], $rows);
    }

    /** The ids of the round's sides that are not out of play, lowest first. @return list<int> */
    public function inPlayIds(int $roundId): array
    {
        return array_map(static fn(array $r): int => (int)$r['side_id'], $this->db->fetchAll(
            "SELECT side_id FROM ord_sides WHERE round_id = :r AND status <> 'out' ORDER BY side_id", ['r' => $roundId]));
    }

    /** How many sides of the round are not out of play (RoundHooks::inPlay()). */
    public function inPlay(Database $db, int $roundId): int
    {
        return (int)$db->fetchValue("SELECT COUNT(*) FROM ord_sides WHERE round_id = :r AND status <> 'out'", ['r' => $roundId]);
    }

    /** Clear the round's play data once its results are stored: the children before their parents, so no key is in the way. */
    public function purge(Database $db, int $roundId): void
    {
        foreach (['ord_control', 'ord_reports', 'ord_events', 'ord_results', 'ord_orders', 'ord_units', 'ord_turns', 'ord_sides'] as $table) {
            $db->execute("DELETE FROM $table WHERE round_id = :r", ['r' => $roundId]);
        }
    }

    /** @param array<string,mixed> $r @return array{side_id:int, name:string, seat:?string, status:string, score:int} */
    private static function side(array $r): array
    {
        return ['side_id' => (int)$r['side_id'], 'name' => (string)$r['name'], 'seat' => $r['seat'] === null ? null : (string)$r['seat'],
            'status' => (string)$r['status'], 'score' => (int)$r['score']];
    }
}
