<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Loads and saves empires: the `empires` row plus one row per owned item in empire_resources, empire_land,
 * empire_buildings, empire_units and empire_workers (with each job's skill), and one per meter in empire_meters; the
 * buildings under way are a JSON list in empires.construction. Call load() with $lock inside a transaction before
 * changing an empire, so two requests at once cannot both spend the same turns or gold.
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
        'debt' => 'empire_debt',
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
     * How many empires are in play in the round (the game list's player count). With $since, only those whose last turn was at
     * or after that time; an empire that has not spent a turn yet counts from the time it was founded, as Targets does.
     */
    public function countInPlay(int $roundId, ?int $since = null): int
    {
        return (int)$this->db->fetchValue("SELECT COUNT(*) FROM empires WHERE round_id = :r AND status = 'active'"
            . ($since === null ? '' : ' AND COALESCE(last_turn_at, created_at) >= :since'),
            ['r' => $roundId] + ($since === null ? [] : ['since' => $since]));
    }

    /**
     * The empires in play in the round, oldest first, without locks: for the daily run, which sees them all. An empire
     * that is out of play is left out, as every run leaves it out ($all lists it too).
     * @return list<Empire>
     */
    public function inRound(int $roundId, bool $all = false): array
    {
        return array_map(fn(array $row): Empire => $this->hydrate($row),
            $this->db->fetchAll('SELECT * FROM empires WHERE round_id = :r' . ($all ? '' : " AND status = 'active'")
                . ' ORDER BY empire_id', ['r' => $roundId]));
    }

    /**
     * The empires in the round by name, with its player: for choosing a target or a message's recipient. Empires out of
     * play are left out ($inPlay false lists them too, to name an author).
     * @return list<array{empire_id:int, name:string, user_id:int}>
     */
    public function directory(int $roundId, bool $inPlay = true): array
    {
        return array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'user_id' => (int)$r['user_id']],
            $this->db->fetchAll('SELECT empire_id, name, user_id FROM empires WHERE round_id = :r'
                . ($inPlay ? " AND status = 'active'" : '') . ' ORDER BY name', ['r' => $roundId]));
    }

    /**
     * The empires that left play, latest to fall first, with when and why: for the rankings page.
     * @return list<array{empire_id:int, name:string, status:string, reason:?string, at:?int, score:int, land:int,
     *     population:int, race:?string}>
     */
    public function fallen(int $roundId, int $limit = 200): array
    {
        return array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'status' => (string)$r['status'], 'reason' => $r['out_reason'] === null ? null : (string)$r['out_reason'],
            'at' => $r['out_at'] === null ? null : (int)$r['out_at'], 'score' => (int)$r['score'], 'land' => (int)$r['land'],
            'population' => (int)$r['population'], 'race' => $r['race'] === null ? null : (string)$r['race']],
            $this->db->fetchAll(
                "SELECT e.empire_id, e.name, e.status, e.out_reason, e.out_at, e.score, e.population, e.race,
                        (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
                 FROM empires e WHERE e.round_id = :r AND e.status <> 'active' ORDER BY e.out_at DESC, e.empire_id DESC LIMIT "
                . max(1, min(1000, $limit)),
                ['r' => $roundId]
            ));
    }

    /** What the rankings can be sorted by besides the ruleset's ranking columns. */
    public const SORTS = ['score', 'networth', 'land', 'population'];

    /**
     * The round's empires in play, best first: by score, or by net worth, land, population or one of the ruleset's ranking
     * columns ($sort; an unknown one sorts by score). Ties go to the higher score, then the older empire.
     * @return list<array{rank:int, empire_id:int, name:string, score:int, networth:int, population:int, land:int,
     *     race:?string, columns:array<string,int|float>}>
     */
    public function rankings(int $roundId, int $limit = 100, string $sort = 'score'): array
    {
        $limit = max(1, min(1000, $limit));
        $order = $sort === 'networth' ? 'e.networth DESC, e.score DESC, e.empire_id' : 'e.score DESC, e.empire_id';
        $byColumn = !in_array($sort, ['score', 'networth'], true);
        $rows = $this->db->fetchAll(
            "SELECT e.empire_id, e.name, e.score, e.networth, e.population, e.race, e.ranking_columns,
                    (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
             FROM empires e WHERE e.round_id = :round AND e.status = 'active' ORDER BY " . $order . ($byColumn ? '' : ' LIMIT ' . $limit),
            ['round' => $roundId]
        );
        $out = array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'score' => (int)$r['score'], 'networth' => (int)$r['networth'], 'population' => (int)$r['population'],
            'land' => (int)$r['land'], 'race' => $r['race'] === null ? null : (string)$r['race'],
            'columns' => self::columns($r['ranking_columns'])], $rows);
        if ($byColumn) {
            // Rows come by score, so a stable sort leaves ties by score, then the older empire.
            $value = static fn(array $r): int|float => in_array($sort, ['land', 'population'], true) ? $r[$sort] : ($r['columns'][$sort] ?? 0);
            if ($sort === 'land' || $sort === 'population' || array_filter($out, static fn(array $r): bool => isset($r['columns'][$sort])) !== []) {
                usort($out, static fn(array $a, array $b): int => $value($b) <=> $value($a));
            }
            $out = array_slice($out, 0, $limit);
        }
        foreach ($out as $i => $r) {
            $out[$i] = ['rank' => $i + 1] + $r;
        }
        return $out;
    }

    /**
     * Insert a new empire and return it with its id.
     * @param array<string,int|float> $columns the ranking columns
     */
    public function insert(int $roundId, int $userId, string $name, EmpireState $state, int $turns, int $score, int $now,
        ?int $tickedAt = null, ?int $worldDay = null, int $networth = 0, array $columns = []): Empire
    {
        $this->db->execute(
            'INSERT INTO empires (round_id, user_id, name, race, population, unrest, tax_rate, turns, turn_bonus, score, networth,
                                  ranking_columns, construction, debt_auto_pay, extra, created_at, ticked_at, world_day, nightly_at,
                                  clock_day)
             VALUES (:round, :user, :name, :race, :population, :unrest, :tax, :turns, :bonus, :score, :networth, :columns, :queue, :auto, :extra,
                     :now, :ticked, :day, :nightly, :clock_day)',
            ['round' => $roundId, 'user' => $userId, 'name' => $name, 'race' => $state->race,
                'population' => $state->population, 'unrest' => $state->unrest, 'tax' => $state->taxRate,
                'turns' => $turns, 'bonus' => $this->turnBonus($state), 'score' => $score,
                'networth' => $networth, 'columns' => self::numbers($columns), 'queue' => self::queue($state->queue),
                'auto' => $state->autoPayDebt ? 1 : 0,
                'extra' => self::json($state->extra), 'now' => $now, 'ticked' => $tickedAt, 'day' => $worldDay, 'nightly' => $now,
                // with a daily clock the new empire has today's turns already (start_turns), so it starts on today's day
                'clock_day' => ($this->ruleset === null ? null : DayClock::of($this->ruleset))?->day($now) ?? DayClock::utcDay($now)]
        );
        $empire = new Empire($this->db->lastInsertId(), $roundId, $userId, $name, $state, $turns, 0, $score,
            createdAt: $now, tickedAt: $tickedAt, worldDay: $worldDay, nightlyAt: $now, networth: $networth, columns: $columns);
        $this->saveItems($empire->id, $state);
        return $empire;
    }

    public function save(Empire $e): void
    {
        $s = $e->state;
        $this->db->execute(
            'UPDATE empires SET race = :race, population = :population, unrest = :unrest, tax_rate = :tax, turns = :turns,
                    turns_used = :used, turn_bonus = :bonus, score = :score, networth = :networth,
                    ranking_columns = :columns, construction = :queue, debt_auto_pay = :auto, market_turn = :market_turn, market_bought = :market_bought,
                    starter_bought = :starter, extra = :extra, last_turn_at = :last, ticked_at = :ticked, world_day = :day,
                    nightly_at = :nightly, protection_ended_at = :unprotected, op_tier = :tier,
                    unsettled_land = :unsettled, status = :status, out_at = :out_at, out_reason = :out_reason, restarts = :restarts
             WHERE empire_id = :id',
            ['race' => $s->race, 'population' => $s->population, 'unrest' => $s->unrest, 'tax' => $s->taxRate,
                'turns' => $e->turns, 'used' => $e->turnsUsed, 'bonus' => $this->turnBonus($s), 'score' => $e->score,
                'networth' => $e->networth, 'columns' => self::numbers($e->columns), 'queue' => self::queue($s->queue), 'auto' => $s->autoPayDebt ? 1 : 0, 'market_turn' => $e->marketTurn,
                'market_bought' => $e->marketBought, 'starter' => $e->starterBought, 'extra' => self::json($s->extra),
                'last' => $e->lastTurnAt, 'ticked' => $e->tickedAt, 'day' => $e->worldDay,
                'nightly' => $e->nightlyAt, 'unprotected' => $e->protectionEndedAt, 'tier' => $s->opTier, 'unsettled' => $s->unsettled,
                'status' => $e->status, 'out_at' => $e->outAt, 'out_reason' => $e->outReason, 'restarts' => $e->restarts, 'id' => $e->id]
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
                if ($amount === 0) {
                    continue;
                }
                if ($field === 'workers') {
                    $skill = $s->skills[$key] ?? null;
                    $this->db->execute('INSERT INTO empire_workers (empire_id, item_key, amount, skill) VALUES (:id, :item, :amount, :skill)',
                        ['id' => $empireId, 'item' => (string)$key, 'amount' => (int)$amount, 'skill' => $skill === null ? null : (float)$skill]);
                    continue;
                }
                $this->db->execute(
                    "INSERT INTO $table (empire_id, item_key, amount) VALUES (:id, :item, :amount)",
                    ['id' => $empireId, 'item' => (string)$key, 'amount' => (int)$amount]
                );
            }
        }
    }

    /**
     * The empire's timed effects that have not expired and the modifiers of its active treaties (with a ruleset: the
     * shared ones, its role's, and the ruleset's treatyModifiers()), multiplied together per modifier; bonuses (`+`
     * names) added together.
     * @return array<string,float>
     */
    public function effects(int $empireId): array
    {
        $out = [];
        foreach ($this->effectSources($empireId) as $fx) {
            self::combine($out, $fx['modifier'], $fx['value']);
        }
        return $out;
    }

    /**
     * What effects() folds together, one modifier at a time: each timed effect not yet over (`key` the source that set
     * it, whether another empire put it on (`hostile`) and when it ends) and each modifier of each active treaty
     * (`key` the treaty type, with the partner's id and name).
     * @return list<array{kind:'effect'|'treaty', key:string, modifier:string, value:float, hostile:bool, expires_at:?int,
     *     partner:?int, partner_name:?string}>
     */
    public function effectSources(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT modifier, value, source, hostile, expires_at FROM empire_effects WHERE empire_id = :id AND expires_at > :now
             ORDER BY effect_id',
            ['id' => $empireId, 'now' => ($this->clock ?? new Clock())->now()]
        ) as $r) {
            $out[] = ['kind' => 'effect', 'key' => (string)$r['source'], 'modifier' => (string)$r['modifier'],
                'value' => (float)$r['value'], 'hostile' => (bool)$r['hostile'], 'expires_at' => (int)$r['expires_at'],
                'partner' => null, 'partner_name' => null];
        }
        $rules = $this->ruleset;
        $treaties = $rules === null ? [] : $rules->treaties();
        if ($rules !== null && $treaties !== []) {
            $partners = $this->partners($empireId);
            $me = $partners === [] ? ['land' => 0, 'score' => 0, 'networth' => 0] : $this->summary($empireId);
            foreach ($partners as $p) {
                $def = $treaties[$p['type']] ?? [];
                $mods = array_merge(
                    self::pairs($def['modifiers'] ?? []),
                    self::pairs($def[$p['role']]['modifiers'] ?? []),
                    self::pairs($rules->treatyModifiers($p['type'], $p['role'], $me,
                        ['land' => $p['land'], 'score' => $p['score'], 'networth' => $p['networth']], $p['hours']))
                );
                foreach ($mods as [$name, $value]) {
                    $out[] = ['kind' => 'treaty', 'key' => $p['type'], 'modifier' => $name, 'value' => $value, 'hostile' => false,
                        'expires_at' => null, 'partner' => $p['empire_id'], 'partner_name' => $p['name']];
                }
            }
        }
        return $out;
    }

    /**
     * The empire's partners in active treaties, lowest treaty id first: the treaty, its type, the empire's role in it
     * (proposer or acceptor), the partner's id, name, land, score and net worth as last saved, whole hours held, and the
     * treaty's custom terms (null for none).
     * @return list<array{treaty_id:int, type:string, role:string, empire_id:int, name:string, land:int, score:int, networth:int, hours:int,
     *     terms:array<string,int|float>|null}>
     */
    public function partners(int $empireId): array
    {
        $now = ($this->clock ?? new Clock())->now();
        return array_map(static fn(array $r): array => ['treaty_id' => (int)$r['treaty_id'], 'type' => (string)$r['treaty_type'],
            'role' => (int)$r['empire_a'] === $empireId ? 'proposer' : 'acceptor', 'empire_id' => (int)$r['partner'],
            'name' => (string)$r['name'], 'land' => (int)$r['land'], 'score' => (int)$r['score'], 'networth' => (int)$r['networth'],
            'hours' => intdiv(max(0, $now - (int)$r['started_at']), 3600), 'terms' => Treaties::decode($r['terms'])],
            $this->db->fetchAll(
                "SELECT t.treaty_id, t.treaty_type, t.empire_a, t.started_at, t.terms, e.empire_id AS partner, e.name, e.score, e.networth,
                        (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
                 FROM treaties t JOIN empires e ON e.empire_id = IF(t.empire_a = :id, t.empire_b, t.empire_a)
                 WHERE t.status = 'active' AND (t.empire_a = :id2 OR t.empire_b = :id3) ORDER BY t.treaty_id",
                ['id' => $empireId, 'id2' => $empireId, 'id3' => $empireId]
            ));
    }

    /** @return array{land:int, score:int, networth:int} the empire as last saved */
    private function summary(int $empireId): array
    {
        $r = $this->db->fetchOne(
            'SELECT e.score, e.networth, (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
             FROM empires e WHERE e.empire_id = :id', ['id' => $empireId]) ?? [];
        return ['land' => (int)($r['land'] ?? 0), 'score' => (int)($r['score'] ?? 0), 'networth' => (int)($r['networth'] ?? 0)];
    }

    /**
     * @param array<mixed> $modifiers
     * @return list<array{string, float}>
     */
    private static function pairs(array $modifiers): array
    {
        $out = [];
        foreach ($modifiers as $name => $value) {
            $out[] = [(string)$name, (float)$value];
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
        $skills = [];
        foreach ($this->db->fetchAll('SELECT item_key, skill FROM empire_workers WHERE empire_id = :id AND skill IS NOT NULL ORDER BY item_key',
            ['id' => $id]) as $r) {
            $skills[(string)$r['item_key']] = (float)$r['skill'];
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
            skills: $skills,
            queue: self::loadQueue($row['construction'] ?? null),
            debt: $items['debt'],
            autoPayDebt: (bool)($row['debt_auto_pay'] ?? false),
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
            networth: (int)($row['networth'] ?? 0),
            columns: self::columns($row['ranking_columns'] ?? null),
            status: (string)($row['status'] ?? Empire::ACTIVE),
            outAt: $row['out_at'] === null ? null : (int)$row['out_at'],
            outReason: $row['out_reason'] === null ? null : (string)$row['out_reason'],
            restarts: (int)($row['restarts'] ?? 0),
        );
    }

    /** @return array<string,int|float> the saved ranking columns */
    private static function columns(mixed $json): array
    {
        $out = [];
        foreach ((array)json_decode((string)($json ?? ''), true) as $k => $v) {
            if (is_int($v) || is_float($v)) {
                $out[(string)$k] = $v;
            }
        }
        return $out;
    }

    /** @param array<string,int|float> $columns as JSON that keeps a float a float, so it loads as it was saved */
    private static function numbers(array $columns): string
    {
        return (string)json_encode($columns === [] ? new \stdClass() : $columns, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Raise every worker's skill in a job across the round by $rise, up to $max (the daily run); workers with no
     * skill saved yet start from $start.
     */
    public function raiseSkill(int $roundId, string $job, float $rise, float $max, float $start): void
    {
        $this->db->execute(
            'UPDATE empire_workers w JOIN empires e ON e.empire_id = w.empire_id
             SET w.skill = LEAST(:max, COALESCE(w.skill, :start) + :rise)
             WHERE e.round_id = :r AND e.status = \'active\' AND w.item_key = :job',
            ['max' => $max, 'start' => $start, 'rise' => $rise, 'r' => $roundId, 'job' => $job]
        );
    }

    /** Add a day's interest to every empire's debt in the round, rounded to whole amounts (the daily run). */
    public function addInterest(int $roundId, float $rate): void
    {
        $this->db->execute(
            'UPDATE empire_debt d JOIN empires e ON e.empire_id = d.empire_id
             SET d.amount = ROUND(d.amount * (1 + :rate))
             WHERE e.round_id = :r AND e.status = \'active\'',
            ['rate' => $rate, 'r' => $roundId]
        );
    }

    /** @param list<array<string,mixed>> $queue */
    private static function queue(array $queue): ?string
    {
        return $queue === [] ? null : (string)json_encode($queue, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return list<array{id:int, building:string, count:int, left:float, cost:array<string,int>}> */
    private static function loadQueue(mixed $json): array
    {
        $out = [];
        foreach ((array)json_decode((string)($json ?? ''), true) as $q) {
            if (is_array($q) && isset($q['id'], $q['building'], $q['count'], $q['left'])) {
                $out[] = ['id' => (int)$q['id'], 'building' => (string)$q['building'], 'count' => (int)$q['count'],
                    'left' => (float)$q['left'], 'cost' => array_map('intval', (array)($q['cost'] ?? []))];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $value */
    private static function json(array $value): string
    {
        return (string)json_encode($value === [] ? new \stdClass() : $value, JSON_THROW_ON_ERROR);
    }
}
