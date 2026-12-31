<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Database;

/**
 * What the Saga family reads and writes about fights (docs/SAGA_PLAN.md#shared-data-model, table `saga_fights`): a fight is one row from the
 * first blow to the last, and a character is in at most one at a time (the table's unique key on `open`). A fight is given as an array:
 * `fight_id`, `round_id`, `kind` (`monster` or `duel`), `character_id` and `character_name` (who fought), `foe_character_id` (the other character of a duel, null
 * when it is gone), `foe` (the monster's key, or the other character's name as it was), `foe_level`, `place`, `status` (`active`, `won`,
 * `lost`, `fled` or `drawn`, always as the fighter saw it), `rounds`, `hp_start`, `foe_hp`, `foe_max_hp`, `log` (every blow: see
 * FightRound), `outcome` (what the end paid or cost) and the two times. It writes inside the caller's transaction, after the fighter's row
 * is taken.
 */
final class FightStore
{
    public const ACTIVE = 'active';

    private const COLUMNS = 'fight_id, round_id, kind, character_id, (SELECT name FROM saga_characters c WHERE c.character_id = saga_fights.character_id) AS character_name,
        foe_character_id, foe, foe_level, place, status, rounds, hp_start, foe_hp, foe_max_hp, log, outcome, started_at, ended_at';

    public function __construct(private Database $db) {}

    /** The fight the character is in, or null. */
    public function open(int $characterId): ?array
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM saga_fights WHERE character_id = :c AND open = 1', ['c' => $characterId]);
        return $row === null ? null : self::shape($row);
    }

    /** A fight by its id, or null. */
    public function find(int $fightId): ?array
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM saga_fights WHERE fight_id = :f', ['f' => $fightId]);
        return $row === null ? null : self::shape($row);
    }

    /**
     * Begin a fight. The fighter must not be in one already: the table's key refuses it.
     * @param array<string,mixed> $f `round_id`, `kind`, `character_id`, `foe_character_id`, `foe`, `foe_level`, `place`, `status`, `rounds`,
     *     `hp_start`, `foe_hp`, `foe_max_hp`, `log`, `outcome`, `started_at` and `ended_at`
     * @return int the fight's id
     */
    public function insert(array $f): int
    {
        $this->db->execute(
            'INSERT INTO saga_fights (round_id, kind, character_id, foe_character_id, foe, foe_level, place, status, open, rounds, hp_start, foe_hp,
                foe_max_hp, log, outcome, started_at, ended_at)
             VALUES (:r, :kind, :c, :foec, :foe, :level, :place, :status, :open, :rounds, :hps, :foehp, :foemax, :log, :outcome, :started, :ended)',
            ['r' => $f['round_id'], 'kind' => $f['kind'], 'c' => $f['character_id'], 'foec' => $f['foe_character_id'], 'foe' => $f['foe'],
                'level' => $f['foe_level'], 'place' => $f['place'], 'status' => $f['status'], 'open' => $f['status'] === self::ACTIVE ? 1 : null,
                'rounds' => $f['rounds'], 'hps' => $f['hp_start'], 'foehp' => $f['foe_hp'], 'foemax' => $f['foe_max_hp'],
                'log' => (string)json_encode($f['log'], JSON_THROW_ON_ERROR), 'outcome' => (string)json_encode($f['outcome'], JSON_THROW_ON_ERROR),
                'started' => $f['started_at'], 'ended' => $f['ended_at']]);
        return $this->db->lastInsertId();
    }

    /**
     * Store a fight after a round or its end. A fight that is no longer `active` is closed for good.
     * @param array<string,mixed> $f the fight, as open() and find() give it
     */
    public function save(array $f): void
    {
        $this->db->execute(
            'UPDATE saga_fights SET status = :status, open = :open, rounds = :rounds, foe_hp = :foehp, log = :log, outcome = :outcome, ended_at = :ended
             WHERE fight_id = :f',
            ['status' => $f['status'], 'open' => $f['status'] === self::ACTIVE ? 1 : null, 'rounds' => $f['rounds'], 'foehp' => $f['foe_hp'],
                'log' => (string)json_encode($f['log'], JSON_THROW_ON_ERROR), 'outcome' => (string)json_encode($f['outcome'], JSON_THROW_ON_ERROR),
                'ended' => $f['ended_at'], 'f' => $f['fight_id']]);
    }

    /**
     * A character's latest fights, newest first, as the fighter or as the one a duel was fought against.
     * @return list<array<string,mixed>>
     */
    public function recent(int $characterId, int $limit): array
    {
        return array_map(self::shape(...), $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM saga_fights WHERE character_id = :c OR foe_character_id = :c2
            ORDER BY fight_id DESC LIMIT ' . max(1, min(200, $limit)), ['c' => $characterId, 'c2' => $characterId]));
    }

    /** When the character was last the one a duel was fought against, or null if it never was. */
    public function lastAttacked(int $characterId): ?int
    {
        $at = $this->db->fetchValue("SELECT MAX(started_at) FROM saga_fights WHERE foe_character_id = :c AND kind = 'duel'", ['c' => $characterId]);
        return $at === null ? null : (int)$at;
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function shape(array $r): array
    {
        $log = json_decode((string)$r['log'], true);
        $outcome = json_decode((string)$r['outcome'], true);
        return ['fight_id' => (int)$r['fight_id'], 'round_id' => (int)$r['round_id'], 'kind' => (string)$r['kind'], 'character_id' => (int)$r['character_id'],
            'character_name' => (string)$r['character_name'], 'foe_character_id' => $r['foe_character_id'] === null ? null : (int)$r['foe_character_id'], 'foe' => (string)$r['foe'],
            'foe_level' => (int)$r['foe_level'], 'place' => $r['place'] === null ? null : (string)$r['place'], 'status' => (string)$r['status'],
            'rounds' => (int)$r['rounds'], 'hp_start' => (int)$r['hp_start'], 'foe_hp' => (int)$r['foe_hp'], 'foe_max_hp' => (int)$r['foe_max_hp'],
            'log' => is_array($log) ? array_values($log) : [], 'outcome' => is_array($outcome) ? $outcome : [], 'started_at' => (int)$r['started_at'],
            'ended_at' => $r['ended_at'] === null ? null : (int)$r['ended_at']];
    }
}
