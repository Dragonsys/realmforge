<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Loads and saves empires: the `empires` row plus one row per owned item in empire_resources, empire_land,
 * empire_buildings, empire_units and empire_workers. Call load() with $lock inside a transaction before changing an
 * empire, so two requests at once cannot both spend the same turns or gold.
 */
final class EmpireStore
{
    /** EmpireState field => table holding it. */
    public const TABLES = [
        'resources' => 'empire_resources',
        'land' => 'empire_land',
        'buildings' => 'empire_buildings',
        'units' => 'empire_units',
        'workers' => 'empire_workers',
    ];

    public function __construct(
        private Database $db,
        private ?Clock $clock = null,
        private ?RulesetInterface $ruleset = null,
    ) {}

    /** @param bool $lock take the row lock (SELECT ... FOR UPDATE); only inside a transaction */
    public function load(int $empireId, bool $lock = false): ?Empire
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM empires WHERE empire_id = :id' . ($lock ? ' FOR UPDATE' : ''),
            ['id' => $empireId]
        );
        return $row === null ? null : $this->hydrate($row);
    }

    public function forPlayer(int $roundId, int $userId, bool $lock = false): ?Empire
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM empires WHERE round_id = :round AND user_id = :user' . ($lock ? ' FOR UPDATE' : ''),
            ['round' => $roundId, 'user' => $userId]
        );
        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * The round's empires by score, best first.
     * @return list<array{rank:int, empire_id:int, name:string, score:int, population:int, land:int, race:?string}>
     */
    /**
     * Every empire in the round by name, with its player: for choosing a target or a message's recipient.
     * @return list<array{empire_id:int, name:string, user_id:int}>
     */
    public function directory(int $roundId): array
    {
        return array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'user_id' => (int)$r['user_id']],
            $this->db->fetchAll('SELECT empire_id, name, user_id FROM empires WHERE round_id = :r ORDER BY name', ['r' => $roundId]));
    }

    public function rankings(int $roundId, int $limit = 100): array
    {
        $rows = $this->db->fetchAll(
            'SELECT e.empire_id, e.name, e.score, e.population, e.race,
                    (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
             FROM empires e WHERE e.round_id = :round ORDER BY e.score DESC, e.empire_id LIMIT ' . max(1, min(1000, $limit)),
            ['round' => $roundId]
        );
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = ['rank' => $i + 1, 'empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
                'score' => (int)$r['score'], 'population' => (int)$r['population'], 'land' => (int)$r['land'],
                'race' => $r['race'] === null ? null : (string)$r['race']];
        }
        return $out;
    }

    /** Insert a new empire and return it with its id. */
    public function insert(int $roundId, int $userId, string $name, EmpireState $state, int $turns, int $score, int $now,
        ?int $tickedAt = null, ?int $worldDay = null): Empire
    {
        $this->db->execute(
            'INSERT INTO empires (round_id, user_id, name, race, population, unrest, tax_rate, turns, score, extra, created_at,
                                  ticked_at, world_day)
             VALUES (:round, :user, :name, :race, :population, :unrest, :tax, :turns, :score, :extra, :now, :ticked, :day)',
            ['round' => $roundId, 'user' => $userId, 'name' => $name, 'race' => $state->race,
                'population' => $state->population, 'unrest' => $state->unrest, 'tax' => $state->taxRate,
                'turns' => $turns, 'score' => $score, 'extra' => self::json($state->extra), 'now' => $now,
                'ticked' => $tickedAt, 'day' => $worldDay]
        );
        $empire = new Empire($this->db->lastInsertId(), $roundId, $userId, $name, $state, $turns, 0, $score,
            createdAt: $now, tickedAt: $tickedAt, worldDay: $worldDay);
        $this->saveItems($empire->id, $state);
        return $empire;
    }

    public function save(Empire $e): void
    {
        $s = $e->state;
        $this->db->execute(
            'UPDATE empires SET race = :race, population = :population, unrest = :unrest, tax_rate = :tax, turns = :turns,
                    turns_used = :used, score = :score, market_turn = :market_turn, market_bought = :market_bought,
                    starter_bought = :starter, extra = :extra, last_turn_at = :last, ticked_at = :ticked, world_day = :day
             WHERE empire_id = :id',
            ['race' => $s->race, 'population' => $s->population, 'unrest' => $s->unrest, 'tax' => $s->taxRate,
                'turns' => $e->turns, 'used' => $e->turnsUsed, 'score' => $e->score, 'market_turn' => $e->marketTurn,
                'market_bought' => $e->marketBought, 'starter' => $e->starterBought, 'extra' => self::json($s->extra),
                'last' => $e->lastTurnAt, 'ticked' => $e->tickedAt, 'day' => $e->worldDay, 'id' => $e->id]
        );
        $this->saveItems($e->id, $s);
    }

    /** Replace the empire's item rows with the state's non-zero amounts. */
    private function saveItems(int $empireId, EmpireState $s): void
    {
        foreach (self::TABLES as $field => $table) {
            $this->db->execute("DELETE FROM $table WHERE empire_id = :id", ['id' => $empireId]);
            foreach ($s->$field as $key => $amount) {
                if ($amount !== 0) {
                    $this->db->execute(
                        "INSERT INTO $table (empire_id, item_key, amount) VALUES (:id, :item, :amount)",
                        ['id' => $empireId, 'item' => (string)$key, 'amount' => (int)$amount]
                    );
                }
            }
        }
    }

    /**
     * The empire's timed effects that have not expired and the modifiers of its active treaties (with a ruleset),
     * multiplied together per modifier.
     * @return array<string,float>
     */
    private function effects(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT modifier, value FROM empire_effects WHERE empire_id = :id AND expires_at > :now ORDER BY effect_id',
            ['id' => $empireId, 'now' => ($this->clock ?? new Clock())->now()]
        ) as $r) {
            $out[(string)$r['modifier']] = ($out[(string)$r['modifier']] ?? 1.0) * (float)$r['value'];
        }
        $treaties = array_filter($this->ruleset?->treaties() ?? [], static fn(array $t): bool => ($t['modifiers'] ?? []) !== []);
        if ($treaties !== []) {
            foreach ($this->db->fetchAll(
                "SELECT treaty_type FROM treaties WHERE status = 'active' AND (empire_a = :id OR empire_b = :id2)",
                ['id' => $empireId, 'id2' => $empireId]
            ) as $r) {
                foreach ($treaties[$r['treaty_type']]['modifiers'] ?? [] as $name => $value) {
                    $out[(string)$name] = ($out[(string)$name] ?? 1.0) * (float)$value;
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): Empire
    {
        $id = (int)$row['empire_id'];
        $items = [];
        foreach (self::TABLES as $field => $table) {
            $items[$field] = [];
            foreach ($this->db->fetchAll("SELECT item_key, amount FROM $table WHERE empire_id = :id ORDER BY item_key", ['id' => $id]) as $r) {
                $items[$field][(string)$r['item_key']] = (int)$r['amount'];
            }
        }
        $extra = json_decode((string)$row['extra'], true);
        $state = new EmpireState(
            resources: $items['resources'],
            population: (int)$row['population'],
            land: $items['land'],
            buildings: $items['buildings'],
            units: $items['units'],
            workers: $items['workers'],
            race: $row['race'] === null ? null : (string)$row['race'],
            unrest: (string)$row['unrest'],
            taxRate: (int)$row['tax_rate'],
            extra: is_array($extra) ? $extra : [],
            effects: $this->effects($id),
        );
        return new Empire(
            $id, (int)$row['round_id'], (int)$row['user_id'], (string)$row['name'], $state,
            turns: (int)$row['turns'],
            turnsUsed: (int)$row['turns_used'],
            score: (int)$row['score'],
            marketTurn: (int)$row['market_turn'],
            marketBought: (int)$row['market_bought'],
            starterBought: (int)$row['starter_bought'],
            createdAt: (int)$row['created_at'],
            lastTurnAt: $row['last_turn_at'] === null ? null : (int)$row['last_turn_at'],
            tickedAt: $row['ticked_at'] === null ? null : (int)$row['ticked_at'],
            worldDay: $row['world_day'] === null ? null : (int)$row['world_day'],
        );
    }

    /** @param array<string,mixed> $value */
    private static function json(array $value): string
    {
        return (string)json_encode($value === [] ? new \stdClass() : $value, JSON_THROW_ON_ERROR);
    }
}
