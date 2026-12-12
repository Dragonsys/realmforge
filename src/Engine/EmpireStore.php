<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Loads and saves empires: the `empires` row plus one row per owned item in empire_resources, empire_land,
 * empire_buildings, empire_units and empire_workers, and one per meter in empire_meters. Call load() with $lock inside a transaction before changing an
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
     * Every empire in the round, oldest first, without locks: for the daily run, which sees them all.
     * @return list<Empire>
     */
    public function inRound(int $roundId): array
    {
        return array_map(fn(array $row): Empire => $this->hydrate($row),
            $this->db->fetchAll('SELECT * FROM empires WHERE round_id = :r ORDER BY empire_id', ['r' => $roundId]));
    }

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

    /**
     * The round's empires by score, best first.
     * @return list<array{rank:int, empire_id:int, name:string, score:int, population:int, land:int, race:?string}>
     */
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
            'INSERT INTO empires (round_id, user_id, name, race, population, unrest, tax_rate, turns, turn_bonus, score, extra,
                                  created_at, ticked_at, world_day, nightly_at)
             VALUES (:round, :user, :name, :race, :population, :unrest, :tax, :turns, :bonus, :score, :extra, :now, :ticked, :day,
                     :nightly)',
            ['round' => $roundId, 'user' => $userId, 'name' => $name, 'race' => $state->race,
                'population' => $state->population, 'unrest' => $state->unrest, 'tax' => $state->taxRate,
                'turns' => $turns, 'bonus' => $this->turnBonus($state), 'score' => $score,
                'extra' => self::json($state->extra), 'now' => $now, 'ticked' => $tickedAt, 'day' => $worldDay, 'nightly' => $now]
        );
        $empire = new Empire($this->db->lastInsertId(), $roundId, $userId, $name, $state, $turns, 0, $score,
            createdAt: $now, tickedAt: $tickedAt, worldDay: $worldDay, nightlyAt: $now);
        $this->saveItems($empire->id, $state);
        return $empire;
    }

    public function save(Empire $e): void
    {
        $s = $e->state;
        $this->db->execute(
            'UPDATE empires SET race = :race, population = :population, unrest = :unrest, tax_rate = :tax, turns = :turns,
                    turns_used = :used, turn_bonus = :bonus, score = :score, market_turn = :market_turn, market_bought = :market_bought,
                    starter_bought = :starter, extra = :extra, last_turn_at = :last, ticked_at = :ticked, world_day = :day,
                    nightly_at = :nightly, protection_ended_at = :unprotected, op_tier = :tier,
                    unsettled_land = :unsettled
             WHERE empire_id = :id',
            ['race' => $s->race, 'population' => $s->population, 'unrest' => $s->unrest, 'tax' => $s->taxRate,
                'turns' => $e->turns, 'used' => $e->turnsUsed, 'bonus' => $this->turnBonus($s), 'score' => $e->score, 'market_turn' => $e->marketTurn,
                'market_bought' => $e->marketBought, 'starter' => $e->starterBought, 'extra' => self::json($s->extra),
                'last' => $e->lastTurnAt, 'ticked' => $e->tickedAt, 'day' => $e->worldDay,
                'nightly' => $e->nightlyAt, 'unprotected' => $e->protectionEndedAt, 'tier' => $s->opTier, 'unsettled' => $s->unsettled, 'id' => $e->id]
        );
        $this->saveItems($e->id, $s);
    }

    /** The empire's +turns bonus as a whole number of turns a day (0 without a ruleset). */
    private function turnBonus(EmpireState $s): int
    {
        return $this->ruleset === null ? 0 : (int)round($this->ruleset->bonus($s, '+turns'));
    }

    /** Replace the empire's item rows with the state's non-zero amounts, and its meters. */
    private function saveItems(int $empireId, EmpireState $s): void
    {
        $this->db->execute('DELETE FROM empire_settings WHERE empire_id = :id', ['id' => $empireId]);
        foreach ($s->settings as $key => $value) {
            $this->db->execute('INSERT INTO empire_settings (empire_id, setting_key, value) VALUES (:id, :k, :v)',
                ['id' => $empireId, 'k' => (string)$key, 'v' => (string)json_encode($value, JSON_THROW_ON_ERROR)]);
        }
        $had = $this->db->fetchAll('SELECT group_key FROM empire_op_groups WHERE empire_id = :id', ['id' => $empireId]);
        $had = array_map(static fn(array $r): string => (string)$r['group_key'], $had);
        foreach (array_diff($had, $s->opGroups) as $gone) {
            $this->db->execute('DELETE FROM empire_op_groups WHERE empire_id = :id AND group_key = :g', ['id' => $empireId, 'g' => $gone]);
        }
        foreach (array_diff($s->opGroups, $had) as $new) {
            $this->db->execute('INSERT INTO empire_op_groups (empire_id, group_key, learned_at) VALUES (:id, :g, :now)',
                ['id' => $empireId, 'g' => $new, 'now' => ($this->clock ?? new Clock())->now()]);
        }
        $this->db->execute('DELETE FROM empire_meters WHERE empire_id = :id', ['id' => $empireId]);
        foreach ($s->meters as $key => $value) {
            $this->db->execute('INSERT INTO empire_meters (empire_id, item_key, amount) VALUES (:id, :item, :amount)',
                ['id' => $empireId, 'item' => (string)$key, 'amount' => (float)$value]);
        }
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
     * multiplied together per modifier; bonuses (`+` names) added together.
     * @return array<string,float>
     */
    public function effects(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT modifier, value FROM empire_effects WHERE empire_id = :id AND expires_at > :now ORDER BY effect_id',
            ['id' => $empireId, 'now' => ($this->clock ?? new Clock())->now()]
        ) as $r) {
            self::combine($out, (string)$r['modifier'], (float)$r['value']);
        }
        $treaties = array_filter($this->ruleset?->treaties() ?? [], static fn(array $t): bool => ($t['modifiers'] ?? []) !== []);
        if ($treaties !== []) {
            foreach ($this->db->fetchAll(
                "SELECT treaty_type FROM treaties WHERE status = 'active' AND (empire_a = :id OR empire_b = :id2)",
                ['id' => $empireId, 'id2' => $empireId]
            ) as $r) {
                foreach ($treaties[$r['treaty_type']]['modifiers'] ?? [] as $name => $value) {
                    self::combine($out, (string)$name, (float)$value);
                }
            }
        }
        return $out;
    }

    /** @return array<string,mixed> the empire's settings as saved */
    private function settings(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT setting_key, value FROM empire_settings WHERE empire_id = :id ORDER BY setting_key',
            ['id' => $empireId]) as $r) {
            $out[(string)$r['setting_key']] = json_decode((string)$r['value'], true);
        }
        return $out;
    }

    /** Fold one effect into the totals: a bonus adds, a modifier multiplies. @param array<string,float> $out */
    public static function combine(array &$out, string $name, float $value): void
    {
        $out[$name] = str_starts_with($name, '+') ? ($out[$name] ?? 0.0) + $value : ($out[$name] ?? 1.0) * $value;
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
        $meters = [];
        foreach ($this->db->fetchAll('SELECT item_key, amount FROM empire_meters WHERE empire_id = :id ORDER BY item_key', ['id' => $id]) as $r) {
            $meters[(string)$r['item_key']] = (float)$r['amount'];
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
            meters: $meters,
            opGroups: array_map(static fn(array $r): string => (string)$r['group_key'], $this->db->fetchAll(
                'SELECT group_key FROM empire_op_groups WHERE empire_id = :id ORDER BY learned_at, group_key', ['id' => $id])),
            opTier: (int)($row['op_tier'] ?? 0),
            settings: $this->settings($id),
            unsettled: (int)($row['unsettled_land'] ?? 0),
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
            nightlyAt: $row['nightly_at'] === null ? null : (int)$row['nightly_at'],
            protectionEndedAt: $row['protection_ended_at'] === null ? null : (int)$row['protection_ended_at'],
        );
    }

    /** @param array<string,mixed> $value */
    private static function json(array $value): string
    {
        return (string)json_encode($value === [] ? new \stdClass() : $value, JSON_THROW_ON_ERROR);
    }
}
