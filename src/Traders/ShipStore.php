<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Database;
use RealmForge\Core\SharedRanks;

/**
 * What the Traders family reads and writes about ships (database/migrations/traders/0002_ships.sql, table `tr_ships`): it turns the rows into
 * the plain Ship the services work on and back. A service that changes a ship takes its row with find(..., lock: true) first, so two actions
 * on one ship never overlap; everything runs inside the caller's transaction.
 */
final class ShipStore
{
    private const COLUMNS = 'ship_id, round_id, user_id, name, sector_no, turns, turns_at, turn_multiplier, turn_frac, turns_used, score, turns_warned,
        created_at, acted_at';

    public function __construct(private Database $db) {}

    /** A ship by id, or null; with $lock its row is held for the rest of the transaction. */
    public function find(int $shipId, bool $lock = false): ?Ship
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM tr_ships WHERE ship_id = :s' . ($lock ? ' FOR UPDATE' : ''), ['s' => $shipId]);
        return $row === null ? null : self::ship($row);
    }

    /** The player's ship in a round, or null. */
    public function forPlayer(int $roundId, int $userId, bool $lock = false): ?Ship
    {
        $id = $this->db->fetchValue('SELECT ship_id FROM tr_ships WHERE round_id = :r AND user_id = :u', ['r' => $roundId, 'u' => $userId]);
        return $id === null ? null : $this->find((int)$id, $lock);
    }

    /**
     * Whether a round is open for play at $now: active, started and not past its end. Null when there is no such round. $lock takes the
     * round's row for the rest of the transaction, which is what serialises the signing up of ships.
     */
    public function roundOpen(int $roundId, int $now, bool $lock = false): ?bool
    {
        $round = $this->db->fetchOne('SELECT status, starts_at, ends_at FROM rounds WHERE round_id = :r' . ($lock ? ' FOR UPDATE' : ''), ['r' => $roundId]);
        return $round === null ? null : $round['status'] === 'active' && (int)$round['starts_at'] <= $now && (int)$round['ends_at'] > $now;
    }

    /** Whether a ship of the round has this name already (compared as the database does, without regard to case). */
    public function nameTaken(int $roundId, string $name): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM tr_ships WHERE round_id = :r AND name = :n', ['r' => $roundId, 'n' => $name]) !== null;
    }

    /** Whether the round has any ship: what ends the admin's right to make its universe again. */
    public function any(int $roundId): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM tr_ships WHERE round_id = :r LIMIT 1', ['r' => $roundId]) !== null;
    }

    /** How many ships a round has. */
    public function count(int $roundId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM tr_ships WHERE round_id = :r', ['r' => $roundId]);
    }

    /** How many have been played (signed up, or acted for) at or after $since. */
    public function countActive(int $roundId, int $since): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM tr_ships WHERE round_id = :r AND acted_at >= :s', ['r' => $roundId, 's' => $since]);
    }

    /**
     * The ships standing in a sector other than one, oldest first: who a ship there can see.
     * @return list<array{ship_id:int, name:string}>
     */
    public function standingAt(int $roundId, int $sector, int $exceptId): array
    {
        return array_map(static fn(array $r): array => ['ship_id' => (int)$r['ship_id'], 'name' => (string)$r['name']],
            $this->db->fetchAll('SELECT ship_id, name FROM tr_ships WHERE round_id = :r AND sector_no = :n AND ship_id <> :e ORDER BY ship_id LIMIT 100',
                ['r' => $roundId, 'n' => $sector, 'e' => $exceptId]));
    }

    /**
     * The names of some ships, for the galaxy map.
     * @param list<int> $shipIds
     * @return array<int,string> ship id => name
     */
    public function names(array $shipIds): array
    {
        if ($shipIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll('SELECT ship_id, name FROM tr_ships WHERE ship_id IN (' . implode(',', array_map('intval', $shipIds)) . ')');
        return array_column($rows, 'name', 'ship_id');
    }

    /** Add a ship to a round. Returns its id. */
    public function insert(int $roundId, int $userId, string $name, int $sector, int $turns, int $multiplier, int $score, int $now): int
    {
        $this->db->execute(
            'INSERT INTO tr_ships (round_id, user_id, name, sector_no, turns, turns_at, turn_multiplier, score, created_at, acted_at)
             VALUES (:r, :u, :name, :sector, :turns, :at, :multiplier, :score, :created, :acted)',
            ['r' => $roundId, 'u' => $userId, 'name' => $name, 'sector' => $sector, 'turns' => $turns, 'at' => $now,
                'multiplier' => number_format($multiplier / 100, 2, '.', ''), 'score' => $score, 'created' => $now, 'acted' => $now]);
        return $this->db->lastInsertId();
    }

    /** Note that the captain has been told the ship is full; false when another run of the task got there first. */
    public function markWarned(int $shipId): bool
    {
        return $this->db->execute('UPDATE tr_ships SET turns_warned = 1 WHERE ship_id = :s AND turns_warned = 0', ['s' => $shipId]) > 0;
    }

    /** Store a changed ship (its turns, where it stands, what it has spent and scored). */
    public function save(Ship $s): void
    {
        $this->db->execute(
            'UPDATE tr_ships SET sector_no = :sector, turns = :turns, turns_at = :at, turn_frac = :frac, turns_used = :used, score = :score,
                turns_warned = :warned, acted_at = :acted WHERE ship_id = :s',
            ['sector' => $s->sector, 'turns' => $s->turns, 'at' => $s->turnsAt, 'frac' => $s->frac, 'used' => $s->turnsUsed, 'score' => $s->score,
                'warned' => $s->warned ? 1 : 0, 'acted' => $s->actedAt, 's' => $s->id]);
    }

    /**
     * The round's ships, best first, as the rankings table reads them: `rank`, `name`, `score` (the sectors a ship has explored), the
     * `turns_used` each has spent (a column of the table, and what `$sort` `turns_used` orders by, most first), and the ship's id and
     * `status`. Ships level on what they are ordered by share a place (two on 40 are both 1 and the next is 3).
     * @return list<array<string,mixed>>
     */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        $byTurns = $sort === 'turns_used';
        $rows = $this->db->fetchAll('SELECT ship_id, name, score, turns_used FROM tr_ships WHERE round_id = :r ORDER BY '
            . ($byTurns ? 'turns_used DESC, score DESC' : 'score DESC, turns_used ASC') . ', ship_id LIMIT ' . max(1, min(1000, $limit)), ['r' => $roundId]);
        $ranks = SharedRanks::of($rows, $byTurns ? ['turns_used'] : ['score', 'turns_used']);
        return array_map(static fn(array $r, int $rank): array => ['rank' => $rank, 'ship_id' => (int)$r['ship_id'], 'name' => (string)$r['name'],
            'race' => null, 'land' => 0, 'population' => 0, 'status' => 'active', 'score' => (int)$r['score'],
            'columns' => ['turns_used' => (int)$r['turns_used']]], $rows, $ranks);
    }

    /** The ship's place in the rankings by score (1 is the best), or null for a ship that is not in the round. */
    public function rank(int $roundId, int $shipId): ?int
    {
        $ship = $this->find($shipId);
        if ($ship === null || $ship->roundId !== $roundId) {
            return null;
        }
        // the place is one more than the ships that are ahead of it, so ships level on score and turns used share it
        return 1 + (int)$this->db->fetchValue('SELECT COUNT(*) FROM tr_ships WHERE round_id = :r AND (score > :s OR (score = :s2 AND turns_used < :u))',
            ['r' => $roundId, 's' => $ship->score, 's2' => $ship->score, 'u' => $ship->turnsUsed]);
    }

    /**
     * Every ship of a round with its captain's name, best first (the round's archive, RoundHooks::finalStandings()): `rank` is shared by ships
     * level on score and turns used.
     * @return list<array{ship_id:int, name:string, username:string, score:int, turns_used:int, rank:int}>
     */
    public function standings(int $roundId): array
    {
        $rows = $this->db->fetchAll('SELECT s.ship_id, s.name, s.score, s.turns_used, u.username FROM tr_ships s JOIN users u ON u.user_id = s.user_id
            WHERE s.round_id = :r ORDER BY s.score DESC, s.turns_used ASC, s.ship_id', ['r' => $roundId]);
        $ranks = SharedRanks::of($rows, ['score', 'turns_used']);
        return array_map(static fn(array $r, int $rank): array => ['ship_id' => (int)$r['ship_id'], 'name' => (string)$r['name'],
            'username' => (string)$r['username'], 'score' => (int)$r['score'], 'turns_used' => (int)$r['turns_used'], 'rank' => $rank], $rows, $ranks);
    }

    /**
     * The ships of a running round whose captains asked to be reminded when their turns are full, and have not been told since the ships were
     * last below the cap.
     * @return list<Ship>
     */
    public function toRemind(string $ruleset, string $setting): array
    {
        return array_map(self::ship(...), $this->db->fetchAll(
            "SELECT s.* FROM tr_ships s
             JOIN rounds r ON r.round_id = s.round_id AND r.status = 'active' AND r.ruleset = :ruleset
             JOIN player_settings p ON p.user_id = s.user_id AND p.name = :setting AND p.value = 'true'
             WHERE s.turns_warned = 0 ORDER BY s.ship_id", ['ruleset' => $ruleset, 'setting' => $setting]));
    }

    /** Clear the round's play data once its results are stored; the explored record goes with the ships. */
    public function purge(int $roundId): void
    {
        $this->db->execute('DELETE FROM tr_ships WHERE round_id = :r', ['r' => $roundId]);
    }

    /** @param array<string,mixed> $r a row of tr_ships */
    private static function ship(array $r): Ship
    {
        return new Ship((int)$r['ship_id'], (int)$r['round_id'], (int)$r['user_id'], (string)$r['name'], (int)$r['sector_no'], (int)$r['turns'],
            (int)$r['turns_at'], Turns::hundredths((string)$r['turn_multiplier']), (int)$r['turn_frac'], (int)$r['turns_used'], (int)$r['score'],
            (int)$r['turns_warned'] === 1, (int)$r['created_at'], (int)$r['acted_at']);
    }
}
