<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;

/**
 * What the Orders family reads about its sides (docs/ORDERS_PLAN.md#data-model, table `ord_sides`): who plays, how many are in play,
 * the rankings and the final standings. It is also the one place that writes `ord_sides`: SideService joins a round through it, OrderBook wakes a
 * dormant side through it, and settlement updates the idle counts through it.
 */
final class SideStore
{
    /** @param string $tiebreak how equal scores are ranked (`rankings.tiebreak`): `units` (the default) puts the side with more units in play first, `none` leaves them to the order in which the sides joined */
    public function __construct(private Database $db, private string $tiebreak = 'units') {}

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

    /**
     * Every side of a round, whatever its status, as the ruleset's hooks read it: its seat, status, the units it has in play and its own values.
     * @param ?int $sideId only this side (an empty list when the round has no such side)
     * @return list<SideState>
     */
    public function states(int $roundId, ?int $sideId = null): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT s.side_id, s.name, s.seat, s.status, s.state, (SELECT COUNT(*) FROM ord_units u WHERE u.side_id = s.side_id AND u.status = 'active') AS units
             FROM ord_sides s WHERE s.round_id = :r" . ($sideId === null ? '' : ' AND s.side_id = :s') . ' ORDER BY s.side_id',
            ['r' => $roundId] + ($sideId === null ? [] : ['s' => $sideId])) as $r) {
            $out[] = new SideState((int)$r['side_id'], (string)$r['name'], (string)$r['status'], (int)$r['units'],
                self::decode((string)$r['state']), $r['seat'] === null ? null : (string)$r['seat']);
        }
        return $out;
    }

    /**
     * A side's seat and its own values, for the order check: null when the round has no such side.
     * @return ?array{seat:?string, state:array<string,mixed>}
     */
    public function stateOf(int $roundId, int $sideId): ?array
    {
        $r = $this->db->fetchOne('SELECT seat, state FROM ord_sides WHERE side_id = :s AND round_id = :r', ['s' => $sideId, 'r' => $roundId]);
        return $r === null ? null : ['seat' => $r['seat'] === null ? null : (string)$r['seat'], 'state' => self::decode((string)$r['state'])];
    }

    /** Store a side's own values, as the JSON the caller has already checked. */
    public function setState(int $roundId, int $sideId, string $json): void
    {
        $this->db->execute('UPDATE ord_sides SET state = :state WHERE side_id = :s AND round_id = :r', ['state' => $json, 's' => $sideId, 'r' => $roundId]);
    }

    /** The seats of a round that sides have taken. @return list<string> */
    public function seatsTaken(int $roundId): array
    {
        return array_map('strval', array_column($this->db->fetchAll('SELECT seat FROM ord_sides WHERE round_id = :r AND seat IS NOT NULL ORDER BY seat',
            ['r' => $roundId]), 'seat'));
    }

    /** How many sides a round has had, whatever their state (the limit of `sides.max` counts them all). */
    public function countAll(int $roundId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM ord_sides WHERE round_id = :r', ['r' => $roundId]);
    }

    /** Whether a side of the round has this name already (names are compared as the database does, without regard to case). */
    public function nameTaken(int $roundId, string $name): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM ord_sides WHERE round_id = :r AND name = :n', ['r' => $roundId, 'n' => $name]) !== null;
    }

    /** Add a side to a round, inside the caller's transaction. Returns its id. */
    public function insert(int $roundId, int $userId, ?string $seat, string $name, int $now): int
    {
        $this->db->execute("INSERT INTO ord_sides (round_id, user_id, seat, name, joined_at, state) VALUES (:r, :u, :seat, :n, :now, '{}')",
            ['r' => $roundId, 'u' => $userId, 'seat' => $seat, 'n' => $name, 'now' => $now]);
        return $this->db->lastInsertId();
    }

    /** The side's place in the rankings (1 is the best), or null for a side that is out of play. */
    public function rank(int $roundId, int $sideId): ?int
    {
        foreach ($this->rankings($roundId, 1000) as $row) {
            if ($row['side_id'] === $sideId) {
                return $row['rank'];
            }
        }
        return null;
    }

    /**
     * Count the turns in a row with no order, at the settlement of turn $turnNo (docs/ORDERS_PLAN.md#turns-and-the-deadline), inside the
     * settlement's transaction. A side that wrote an order has its count back at 0; one that wrote none has it one higher, and it is
     * marked dormant when the count reaches `dormant_after`, and out of play `out_after` turns after that. A side that joined after
     * the turn had opened was not there for the whole turn and is not counted. An order a side gave as a whole (`ord_side_orders`) counts as an order written. Orders written for the turn are not touched here.
     * @param ?int $dormantAfter null for never
     * @param ?int $outAfter null for never
     */
    public function countIdle(int $roundId, int $turnNo, int $opensAt, ?int $dormantAfter, ?int $outAfter): void
    {
        $rows = $this->db->fetchAll(
            "SELECT s.side_id, s.status, s.idle_turns,
                    (SELECT COUNT(*) FROM ord_orders o WHERE o.round_id = s.round_id AND o.turn_no = :n AND o.side_id = s.side_id)
                    + (SELECT COUNT(*) FROM ord_side_orders so WHERE so.round_id = s.round_id AND so.turn_no = :n2 AND so.side_id = s.side_id) AS written
             FROM ord_sides s WHERE s.round_id = :r AND s.status <> 'out' AND s.joined_at <= :opens ORDER BY s.side_id",
            ['n' => $turnNo, 'n2' => $turnNo, 'r' => $roundId, 'opens' => $opensAt]);
        foreach ($rows as $r) {
            $idle = (int)$r['written'] > 0 ? 0 : (int)$r['idle_turns'] + 1;
            $status = (string)$r['status'];
            if ($idle === 0) {
                $status = 'active';
            } elseif ($dormantAfter !== null && $idle >= $dormantAfter) {
                $status = $outAfter !== null && $idle >= $dormantAfter + $outAfter ? 'out' : 'dormant';
            }
            if ($idle !== (int)$r['idle_turns'] || $status !== (string)$r['status']) {
                $this->db->execute('UPDATE ord_sides SET idle_turns = :i, status = :s WHERE side_id = :id',
                    ['i' => min($idle, 65535), 's' => $status, 'id' => (int)$r['side_id']]);
            }
        }
    }

    /**
     * A side has written an order: it is not idle any more, and a dormant side is active again. Inside the caller's transaction.
     * (A side that is out of play stays out; the order book refuses its orders before this is reached.)
     */
    public function wake(int $sideId): void
    {
        $this->db->execute("UPDATE ord_sides SET status = 'active', idle_turns = 0 WHERE side_id = :s AND status <> 'out' AND (status <> 'active' OR idle_turns > 0)",
            ['s' => $sideId]);
    }

    /**
     * A side steps out of play, at its player's own wish (a computer player that retires) or because the ruleset says it is beaten: its
     * status becomes `out`, as when it had been silent for long enough. Its units stay where they stand and its seat stays taken for the rest of the round. Inside the caller's transaction.
     * @return bool false when the side was out already or does not exist
     */
    public function retire(int $roundId, int $sideId): bool
    {
        return $this->db->execute("UPDATE ord_sides SET status = 'out' WHERE side_id = :s AND round_id = :r AND status <> 'out'",
            ['s' => $sideId, 'r' => $roundId]) > 0;
    }

    /** How many sides are in play (not out); with $since, only those that joined then or have written an order since. */
    public function countInPlay(int $roundId, ?int $since = null): int
    {
        if ($since === null) {
            return (int)$this->db->fetchValue("SELECT COUNT(*) FROM ord_sides WHERE round_id = :r AND status <> 'out'", ['r' => $roundId]);
        }
        return (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM ord_sides s WHERE s.round_id = :r AND s.status <> 'out' AND (s.joined_at >= :a
                OR EXISTS (SELECT 1 FROM ord_orders o WHERE o.side_id = s.side_id AND o.updated_at >= :b)
                OR EXISTS (SELECT 1 FROM ord_side_orders so WHERE so.side_id = s.side_id AND so.updated_at >= :c))",
            ['r' => $roundId, 'a' => $since, 'b' => $since, 'c' => $since]);
    }

    /**
     * The round's sides, best first, as the rankings table reads them: `rank`, `name`, `score`, the `units` each has (also a column of
     * the table), and the side's `side_id` and `status`. A side that is out of play is left out, as the fallen of the empire family are.
     * $sort `units` orders by the number of units; anything else by score, and sides with the same score by the number of units when the
     * ruleset's `rankings.tiebreak` is `units`. Sides still level after that share a rank (two sides on 40 points with the same units are
     * both rank 1 and the next is rank 3), and are listed among themselves by when they joined (the lower side id), which is only a stable
     * order for the page and never a place.
     * @return list<array<string,mixed>>
     */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        $order = $sort === 'units' ? 'units DESC, s.score DESC' : ($this->tiebreak === 'units' ? 's.score DESC, units DESC' : 's.score DESC');
        $rows = $this->db->fetchAll(
            "SELECT s.side_id, s.name, s.status, s.score, (SELECT COUNT(*) FROM ord_units u WHERE u.side_id = s.side_id AND u.status = 'active') AS units
             FROM ord_sides s WHERE s.round_id = :r AND s.status <> 'out' ORDER BY $order, s.side_id LIMIT " . max(1, min(1000, $limit)),
            ['r' => $roundId]);
        $ranks = self::sharedRanks($rows, $sort === 'units' ? ['units', 'score'] : ($this->tiebreak === 'units' ? ['score', 'units'] : ['score']));
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = ['rank' => $ranks[$i], 'side_id' => (int)$r['side_id'], 'name' => (string)$r['name'], 'race' => null, 'land' => 0,
                'population' => 0, 'status' => (string)$r['status'], 'score' => (int)$r['score'],
                'columns' => ['units' => (int)$r['units']]];
        }
        return $out;
    }

    /**
     * Every side of a round with its player's name, best first (the round's archive, RoundHooks::finalStandings()). `rank` is shared by
     * sides that are level on score (and on units when the tiebreak is `units`); sides that are out of play rank below all the others.
     * @return list<array{side_id:int, name:string, username:string, score:int, status:string, units:int, rank:int}>
     */
    public function standings(Database $db, int $roundId): array
    {
        $rows = $db->fetchAll(
            "SELECT s.side_id, s.name, s.status, s.score, u.username,
                    (SELECT COUNT(*) FROM ord_units o WHERE o.side_id = s.side_id AND o.status = 'active') AS units
             FROM ord_sides s JOIN users u ON u.user_id = s.user_id WHERE s.round_id = :r
             ORDER BY (s.status = 'out'), s.score DESC" . ($this->tiebreak === 'units' ? ', units DESC' : '') . ", s.side_id", ['r' => $roundId]);
        $rows = array_map(static fn(array $r): array => $r + ['gone' => $r['status'] === 'out' ? 1 : 0], $rows);
        $ranks = self::sharedRanks($rows, ['gone', 'score', ...($this->tiebreak === 'units' ? ['units'] : [])]);
        return array_map(static fn(array $r, int $rank): array => ['side_id' => (int)$r['side_id'], 'name' => (string)$r['name'],
            'username' => (string)$r['username'], 'score' => (int)$r['score'], 'status' => (string)$r['status'], 'units' => (int)$r['units'],
            'rank' => $rank], $rows, $ranks);
    }

    /**
     * The places of rows already in order: a row takes the place of the one before it when it matches that row in every one of $columns,
     * and otherwise its own position, so a tie leaves a gap (1, 1, 3).
     * @param list<array<string,mixed>> $rows
     * @param list<string> $columns
     * @return list<int>
     */
    private static function sharedRanks(array $rows, array $columns): array
    {
        $ranks = [];
        foreach ($rows as $i => $row) {
            $level = $i > 0;
            foreach ($columns as $column) {
                $level = $level && (int)$row[$column] === (int)$rows[$i - 1][$column];
            }
            $ranks[] = $level ? $ranks[$i - 1] : $i + 1;
        }
        return $ranks;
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
        foreach (['ord_control', 'ord_reports', 'ord_events', 'ord_results', 'ord_side_orders', 'ord_orders', 'ord_units', 'ord_turns', 'ord_sides'] as $table) {
            $db->execute("DELETE FROM $table WHERE round_id = :r", ['r' => $roundId]);
        }
    }

    /** @return array<string,mixed> the values a side or unit keeps for the ruleset (JSON in the database), none when the text is not a JSON object */
    private static function decode(string $json): array
    {
        $values = json_decode($json, true);
        return is_array($values) ? $values : [];
    }

    /** @param array<string,mixed> $r @return array{side_id:int, name:string, seat:?string, status:string, score:int} */
    private static function side(array $r): array
    {
        return ['side_id' => (int)$r['side_id'], 'name' => (string)$r['name'], 'seat' => $r['seat'] === null ? null : (string)$r['seat'],
            'status' => (string)$r['status'], 'score' => (int)$r['score']];
    }
}
