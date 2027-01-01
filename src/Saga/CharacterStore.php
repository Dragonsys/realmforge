<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Database;
use RealmForge\Core\SharedRanks;

/**
 * What the Saga family reads and writes about characters (docs/SAGA_PLAN.md#shared-data-model, tables `saga_characters`, `saga_stats`,
 * `saga_budgets` and `saga_days`): it turns the rows into the plain CharacterState the ruleset's hooks work on and back. It is the one
 * place that writes those tables (it only reads the gear a character wears, from `saga_inventory`, which InventoryStore writes), always
 * inside the caller's transaction; a service that changes a character takes its row with
 * find(..., lock: true) first, so two actions on one character (a move and a new day) never overlap.
 */
final class CharacterStore
{
    private const COLUMNS = 'character_id, round_id, user_id, name, level, xp, hp, gold, bank, place, alive, points, score, day_idx, created_at,
        acted_at, choices, buffs, legacy, flags';

    public function __construct(private Database $db) {}

    /** A character by id, or null; with $lock its row is held for the rest of the transaction. */
    public function find(int $characterId, bool $lock = false): ?StoredCharacter
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM saga_characters WHERE character_id = :c' . ($lock ? ' FOR UPDATE' : ''), ['c' => $characterId]);
        return $row === null ? null : $this->hydrate([$row], $this->values('saga_stats', 'stat', 'value', 'character_id = :c', ['c' => $characterId]),
            $this->values('saga_budgets', 'budget', 'remaining', 'character_id = :c', ['c' => $characterId]),
            $this->worn('character_id = :c', ['c' => $characterId]))[0];
    }

    /**
     * Take the rows of several characters in the order of their ids, for an action that changes more than one (a duel). Taking them the
     * same way round every time is what keeps two such actions from each holding what the other waits for.
     * @param list<int> $characterIds
     */
    public function lock(array $characterIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $characterIds)));
        sort($ids);
        $this->db->fetchAll('SELECT character_id FROM saga_characters WHERE character_id IN (' . implode(',', $ids) . ') ORDER BY character_id FOR UPDATE');
    }

    /** The player's character in a round, or null. */
    public function forPlayer(int $roundId, int $userId, bool $lock = false): ?StoredCharacter
    {
        $id = $this->db->fetchValue('SELECT character_id FROM saga_characters WHERE round_id = :r AND user_id = :u', ['r' => $roundId, 'u' => $userId]);
        return $id === null ? null : $this->find((int)$id, $lock);
    }

    /**
     * Every character of a round, by id, as the ruleset's `roundEnd()` hook reads them.
     * @return array<int,StoredCharacter>
     */
    public function inRound(int $roundId): array
    {
        $rows = $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM saga_characters WHERE round_id = :r ORDER BY character_id', ['r' => $roundId]);
        $stats = $this->values('saga_stats', 'stat', 'value', 'character_id IN (SELECT character_id FROM saga_characters WHERE round_id = :r)', ['r' => $roundId]);
        $budgets = $this->values('saga_budgets', 'budget', 'remaining', 'character_id IN (SELECT character_id FROM saga_characters WHERE round_id = :r)', ['r' => $roundId]);
        $worn = $this->worn('character_id IN (SELECT character_id FROM saga_characters WHERE round_id = :r)', ['r' => $roundId]);
        $out = [];
        foreach ($this->hydrate($rows, $stats, $budgets, $worn) as $c) {
            $out[$c->id] = $c;
        }
        return $out;
    }

    /**
     * The living characters of a round that stand in a place, other than one, strongest first: who a character there could look to challenge.
     * @return list<array{character_id:int, name:string, level:int}>
     */
    public function standingAt(int $roundId, string $place, int $exceptId): array
    {
        return array_map(static fn(array $r): array => ['character_id' => (int)$r['character_id'], 'name' => (string)$r['name'], 'level' => (int)$r['level']],
            $this->db->fetchAll('SELECT character_id, name, level FROM saga_characters WHERE round_id = :r AND place = :p AND alive = 1 AND character_id <> :e
                ORDER BY level DESC, name LIMIT 50', ['r' => $roundId, 'p' => $place, 'e' => $exceptId]));
    }

    /** Whether a character of the round has this name already (compared as the database does, without regard to case). */
    public function nameTaken(int $roundId, string $name): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM saga_characters WHERE round_id = :r AND name = :n', ['r' => $roundId, 'n' => $name]) !== null;
    }

    /** How many characters a round has. */
    public function count(int $roundId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM saga_characters WHERE round_id = :r', ['r' => $roundId]);
    }

    /** How many have been played (created, or acted for) at or after $since. */
    public function countActive(int $roundId, int $since): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM saga_characters WHERE round_id = :r AND acted_at >= :s', ['r' => $roundId, 's' => $since]);
    }

    /** Add a character to a round. Returns its id. */
    public function insert(int $roundId, int $userId, string $name, CharacterState $s, int $score, int $dayIdx, int $now): int
    {
        $this->db->execute(
            'INSERT INTO saga_characters (round_id, user_id, name, level, xp, hp, gold, bank, place, alive, points, score, day_idx, created_at, acted_at,
                choices, buffs, legacy, flags)
             VALUES (:r, :u, :name, :level, :xp, :hp, :gold, :bank, :place, :alive, :points, :score, :day, :created, :acted, :choices, :buffs, :legacy, :flags)',
            ['r' => $roundId, 'u' => $userId, 'name' => $name, 'level' => $s->level, 'xp' => $s->xp, 'hp' => $s->hp, 'gold' => $s->gold, 'bank' => $s->bank,
                'place' => $s->place, 'alive' => $s->alive ? 1 : 0, 'points' => $s->points, 'score' => $score, 'day' => $dayIdx, 'created' => $now,
                'acted' => $now] + self::encoded($s));
        $id = $this->db->lastInsertId();
        $this->writeValues($id, $s);
        return $id;
    }

    /**
     * Store a changed character. $dayIdx moves the game day it has begun, $actedAt says the player did something with it (a new day is
     * not the player's doing, so neither is left to the caller's guess).
     */
    public function save(int $characterId, CharacterState $s, int $score, ?int $dayIdx = null, ?int $actedAt = null): void
    {
        $this->db->execute(
            'UPDATE saga_characters SET level = :level, xp = :xp, hp = :hp, gold = :gold, bank = :bank, place = :place, alive = :alive, points = :points,
                score = :score, day_idx = COALESCE(:day, day_idx), acted_at = COALESCE(:acted, acted_at), choices = :choices, buffs = :buffs,
                legacy = :legacy, flags = :flags WHERE character_id = :c',
            ['level' => $s->level, 'xp' => $s->xp, 'hp' => $s->hp, 'gold' => $s->gold, 'bank' => $s->bank, 'place' => $s->place, 'alive' => $s->alive ? 1 : 0,
                'points' => $s->points, 'score' => $score, 'day' => $dayIdx, 'acted' => $actedAt, 'c' => $characterId] + self::encoded($s));
        $this->writeValues($characterId, $s);
    }

    /**
     * The characters that owe at least one game day, oldest first: those of running rounds that have started, whose day is before the
     * one with index $dayIdx.
     * @return list<array{character_id:int, round_id:int, day_idx:int}>
     */
    public function owed(string $ruleset, int $dayIdx, int $now, int $limit): array
    {
        return array_map(static fn(array $r): array => ['character_id' => (int)$r['character_id'], 'round_id' => (int)$r['round_id'], 'day_idx' => (int)$r['day_idx']],
            $this->db->fetchAll("SELECT c.character_id, c.round_id, c.day_idx FROM saga_characters c JOIN rounds r ON r.round_id = c.round_id
                WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2 AND c.day_idx < :idx
                ORDER BY c.day_idx, c.character_id LIMIT " . max(1, $limit), ['ruleset' => $ruleset, 'now' => $now, 'now2' => $now, 'idx' => $dayIdx]));
    }

    /**
     * Whether a round is open for play at $now: active, started and not past its end. Null when there is no such round. $lock takes the
     * round's row for the rest of the transaction, which is what serialises the making of characters.
     */
    public function roundOpen(int $roundId, int $now, bool $lock = false): ?bool
    {
        $round = $this->db->fetchOne('SELECT status, starts_at, ends_at FROM rounds WHERE round_id = :r' . ($lock ? ' FOR UPDATE' : ''), ['r' => $roundId]);
        return $round === null ? null : $round['status'] === 'active' && (int)$round['starts_at'] <= $now && (int)$round['ends_at'] > $now;
    }

    /** Keep the notes of a character's last new day, replacing those of the one before. @param list<array{key:string, params:array<string,mixed>}> $notes */
    public function saveDay(int $characterId, int $dayNo, int $now, array $notes): void
    {
        $json = (string)json_encode($notes, JSON_THROW_ON_ERROR);
        $this->db->execute('INSERT INTO saga_days (character_id, day_no, began_at, notes) VALUES (:c, :d, :t, :n)
            ON DUPLICATE KEY UPDATE day_no = :d2, began_at = :t2, notes = :n2',
            ['c' => $characterId, 'd' => $dayNo, 't' => $now, 'n' => $json, 'd2' => $dayNo, 't2' => $now, 'n2' => $json]);
    }

    /** @return ?array{day_no:int, began_at:int, notes:list<array{key:string, params:array<string,mixed>}>} the last new day, or null before the first */
    public function lastDay(int $characterId): ?array
    {
        $r = $this->db->fetchOne('SELECT day_no, began_at, notes FROM saga_days WHERE character_id = :c', ['c' => $characterId]);
        $notes = $r === null ? [] : json_decode((string)$r['notes'], true);
        return $r === null ? null : ['day_no' => (int)$r['day_no'], 'began_at' => (int)$r['began_at'], 'notes' => is_array($notes) ? array_values($notes) : []];
    }

    /**
     * The round's characters, best first, as the rankings table reads them: `rank`, `name`, `score`, the `level` each has (a column of
     * the table), and the character's id and `status` (`alive` or `dead`). $sort `level` orders by level and then experience; anything
     * else by score. Characters level on what they are ordered by share a place (two on 400 are both 1 and the next is 3).
     * @return list<array<string,mixed>>
     */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        $byLevel = $sort === 'level';
        $rows = $this->db->fetchAll('SELECT character_id, name, level, xp, score, alive FROM saga_characters WHERE round_id = :r ORDER BY '
            . ($byLevel ? 'level DESC, xp DESC, score DESC' : 'score DESC') . ', character_id LIMIT ' . max(1, min(1000, $limit)), ['r' => $roundId]);
        $ranks = SharedRanks::of($rows, $byLevel ? ['level', 'xp'] : ['score']);
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = ['rank' => $ranks[$i], 'character_id' => (int)$r['character_id'], 'name' => (string)$r['name'], 'race' => null, 'land' => 0,
                'population' => 0, 'status' => (int)$r['alive'] === 1 ? 'alive' : 'dead', 'score' => (int)$r['score'], 'columns' => ['level' => (int)$r['level']]];
        }
        return $out;
    }

    /** The character's place in the rankings by score (1 is the best), or null for a character that is not in the round. */
    public function rank(int $roundId, int $characterId): ?int
    {
        foreach ($this->rankings($roundId, 1000) as $row) {
            if ($row['character_id'] === $characterId) {
                return $row['rank'];
            }
        }
        return null;
    }

    /**
     * Every character of a round with its player's name, best first (the round's archive, RoundHooks::finalStandings()): `rank` is shared
     * by characters level on score.
     * @return list<array{character_id:int, name:string, username:string, score:int, level:int, rank:int}>
     */
    public function standings(Database $db, int $roundId): array
    {
        $rows = $db->fetchAll('SELECT c.character_id, c.name, c.score, c.level, u.username FROM saga_characters c JOIN users u ON u.user_id = c.user_id
            WHERE c.round_id = :r ORDER BY c.score DESC, c.character_id', ['r' => $roundId]);
        $ranks = SharedRanks::of($rows, ['score']);
        return array_map(static fn(array $r, int $rank): array => ['character_id' => (int)$r['character_id'], 'name' => (string)$r['name'],
            'username' => (string)$r['username'], 'score' => (int)$r['score'], 'level' => (int)$r['level'], 'rank' => $rank], $rows, $ranks);
    }

    /** Clear the round's play data once its results are stored; the children go with the characters. */
    public function purge(Database $db, int $roundId): void
    {
        $db->execute('DELETE FROM saga_characters WHERE round_id = :r', ['r' => $roundId]);
    }

    // ------------------------------------------------------------------ rows and values

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<int,array<string,int>> $stats character id => stat => value
     * @param array<int,array<string,int>> $budgets character id => budget => what is left
     * @param array<int,array<string,string>> $worn character id => slot => the item worn there
     * @return list<StoredCharacter>
     */
    private function hydrate(array $rows, array $stats, array $budgets, array $worn): array
    {
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['character_id'];
            $state = new CharacterState((int)$r['level'], (int)$r['xp'], $stats[$id] ?? [], (int)$r['hp'], (int)$r['gold'], (int)$r['bank'],
                $r['place'] === null ? null : (string)$r['place'], $budgets[$id] ?? [], self::decoded($r['choices']), self::decoded($r['buffs']),
                array_map('intval', self::decoded($r['legacy'])), (int)$r['alive'] === 1, self::decoded($r['flags']), (int)$r['points'], $worn[$id] ?? []);
            $out[] = new StoredCharacter($id, (int)$r['round_id'], (int)$r['user_id'], (string)$r['name'], $state, (int)$r['day_idx'], (int)$r['score'],
                (int)$r['created_at'], (int)$r['acted_at']);
        }
        return $out;
    }

    /**
     * One of the value tables (stats, budgets) as character id => key => value.
     * @param array<string,mixed> $params
     * @return array<int,array<string,int>>
     */
    private function values(string $table, string $keyColumn, string $valueColumn, string $where, array $params): array
    {
        $out = [];
        foreach ($this->db->fetchAll("SELECT character_id, $keyColumn AS k, $valueColumn AS v FROM $table WHERE $where ORDER BY $keyColumn", $params) as $r) {
            $out[(int)$r['character_id']][(string)$r['k']] = (int)$r['v'];
        }
        return $out;
    }

    /**
     * What characters wear: character id => slot => item key, from the inventory rows that have a slot.
     * @param array<string,mixed> $params
     * @return array<int,array<string,string>>
     */
    private function worn(string $where, array $params): array
    {
        $out = [];
        foreach ($this->db->fetchAll("SELECT character_id, slot, item FROM saga_inventory WHERE slot <> '' AND $where ORDER BY slot", $params) as $r) {
            $out[(int)$r['character_id']][(string)$r['slot']] = (string)$r['item'];
        }
        return $out;
    }

    private function writeValues(int $characterId, CharacterState $s): void
    {
        foreach ($s->stats as $stat => $value) {
            $this->db->execute('INSERT INTO saga_stats (character_id, stat, value) VALUES (:c, :k, :v) ON DUPLICATE KEY UPDATE value = :v2',
                ['c' => $characterId, 'k' => (string)$stat, 'v' => $value, 'v2' => $value]);
        }
        foreach ($s->budgets as $budget => $left) {
            $this->db->execute('INSERT INTO saga_budgets (character_id, budget, remaining) VALUES (:c, :k, :v) ON DUPLICATE KEY UPDATE remaining = :v2',
                ['c' => $characterId, 'k' => (string)$budget, 'v' => $left, 'v2' => $left]);
        }
    }

    /** @return array{choices:string, buffs:string, legacy:string, flags:string} the state's JSON columns */
    private static function encoded(CharacterState $s): array
    {
        return ['choices' => (string)json_encode($s->choices, JSON_THROW_ON_ERROR), 'buffs' => (string)json_encode($s->buffs, JSON_THROW_ON_ERROR),
            'legacy' => (string)json_encode($s->legacy, JSON_THROW_ON_ERROR), 'flags' => (string)json_encode($s->flags, JSON_THROW_ON_ERROR)];
    }

    /** @return array<string,mixed> what a JSON column holds, none when the text is not a JSON object */
    private static function decoded(mixed $json): array
    {
        $values = json_decode((string)$json, true);
        return is_array($values) ? $values : [];
    }
}
