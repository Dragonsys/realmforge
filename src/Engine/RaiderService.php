<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Core\Lang;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Raider camps (the ruleset's `raiders` section): bands that belong to no player, stored per round in raider_camps
 * and made when the round starts (or, for a round already running, the first time they are needed).
 *
 * - **Raids.** An attack type with `target: raiders` raids a camp. It is fought at once by the ruleset's fight(),
 *   with the camp as the defender (its units, its loot as resources and its land), and checked like any battle. The
 *   attack type's cost, consumes, turns, `daily`, `counts` and `in_protection` apply as for an attack on an empire,
 *   and a raid counts towards max_attacks (CombatService::checkCaps); there is no max_hits for a camp. A win takes the
 *   attack type's `share` of each of the camp's loot and land, cut by combat.repeat_gain for each earlier raid by the
 *   same empire on the same camp that day.
 * - **Scouting.** An op with `target: raiders` sees a camp's forces, loot and land (OpService::scoutCamp).
 * - **Last known strength.** Each empire keeps what it last saw of each camp, from a scout or a raid (raider_intel).
 * - **Refill.** A camp with a `refill` gains its units, loot and land every `every` hours, up to its `cap`.
 * - **Strikes.** Each daily run, a camp with a `strike` strikes with its `chance`: at its last raider with the
 *   `grudge` chance (when that empire is out of protection), otherwise at a random empire out of protection. The
 *   battle is the ruleset's fight() for the strike's `attack` type, with the camp as the attacker and all its units
 *   sent. A win takes `share` of each of the empire's resources (never a `safe` one) and/or land, as `takes` says;
 *   the camp keeps `keep` of the take as loot and land, and its units grow by `grow`. Each strike is its own
 *   transaction, recorded in raider_battles (kind strike) and reported with news (and a notice to the player).
 *
 * Locks: an empire first, then its camp, so a raid and a refill never wait on each other in a loop.
 */
final class RaiderService
{
    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private CombatService $combat,
        private OpService $ops,
        private TurnService $turns,
        private Protection $protection,
        private NewsService $news,
        private Clock $clock,
        private Random $random,
        private Lang $lang,
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->raiders() !== null;
    }

    /** @return array<string,array<string,mixed>> camp key => its settings */
    public function defs(): array
    {
        return $this->ruleset->raiders()['camps'] ?? [];
    }

    /** Make the round's camps that don't exist yet, with their starting forces, loot and land. */
    public function roundStarted(int $roundId, int $now): void
    {
        foreach ($this->defs() as $key => $def) {
            $this->db->execute(
                'INSERT IGNORE INTO raider_camps (round_id, camp_key, units, loot, land, refilled_at)
                 VALUES (:r, :k, :u, :l, :d, :now)',
                ['r' => $roundId, 'k' => $key, 'u' => self::json($def['units']), 'l' => self::json($def['loot']),
                    'd' => self::json($def['land']), 'now' => $now]
            );
        }
    }

    /**
     * The round's camps, in the ruleset's order.
     * @return list<array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>}>
     */
    public function camps(int $roundId): array
    {
        $rows = $this->rows($roundId);
        if (count($rows) < count($this->defs())) {
            $this->db->transaction(fn() => $this->roundStarted($roundId, $this->clock->now()));
            $rows = $this->rows($roundId);
        }
        $out = [];
        foreach (array_keys($this->defs()) as $key) {
            if (isset($rows[$key])) {
                $out[] = $rows[$key];
            }
        }
        return $out;
    }

    /**
     * What the empire last saw of each camp: camp key => forces, loot, land, when and how (scout or raid).
     * @return array<string,array{units:array<string,int>, loot:array<string,int>, land:array<string,int>, seen_at:int, source:string}>
     */
    public function known(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT c.camp_key, i.units, i.loot, i.land, i.seen_at, i.source FROM raider_intel i
             JOIN raider_camps c ON c.camp_id = i.camp_id WHERE i.empire_id = :e',
            ['e' => $empireId]
        ) as $row) {
            $out[(string)$row['camp_key']] = ['units' => self::map((string)$row['units']), 'loot' => self::map((string)$row['loot']),
                'land' => self::map((string)$row['land']), 'seen_at' => (int)$row['seen_at'], 'source' => (string)$row['source']];
        }
        return $out;
    }

    /** @return list<string> the attack types that raid camps */
    public function raidTypes(): array
    {
        return array_keys(array_filter($this->ruleset->attackTypes(), static fn(array $d): bool => ($d['target'] ?? 'empires') === 'raiders'));
    }

    /** @return list<string> the ops that scout camps */
    public function scoutOps(): array
    {
        return array_keys(array_filter($this->ruleset->ops(), static fn(array $d): bool => ($d['target'] ?? null) === 'raiders'));
    }

    /**
     * Raid a camp now with an attack type that targets raiders. Returns the battle report: the battle, the camp, what
     * was sent, the loot and land taken, and the repeats that cut it.
     * @param array<string,mixed> $units unit key => count
     * @param ?int $charged set to the turns the raid cost (a range is rolled once, when it is paid)
     * @return array<string,mixed>
     * @throws GameError plan_orders, no_raiders, unknown, not_a_raid, bad_count, wrong_unit, no_units, you_protected,
     *     type_limit, attack_limit, not_enough, too_few, no_turns
     */
    public function raid(int $empireId, string $camp, string $type, array $units, ?int &$charged = null): array
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        if (!$this->enabled()) {
            throw new GameError('no_raiders');
        }
        $sent = $this->combat->checkUnits($type, $units, 'raiders');
        $def = $this->combat->def($type);
        $report = [];
        $this->empires->change($empireId, function (Empire $a) use ($camp, $type, $sent, $def, &$report, &$charged): void {
            if (!$def['in_protection'] && $this->protection->shields($a, 'attack')) {
                throw new GameError('you_protected');
            }
            $row = $this->lockCamp($a->roundId, $camp);
            $this->combat->checkCaps($a, null, $type);
            $this->combat->payExtras($a, $type);
            $charged = $this->turns->charge($a, $this->combat->cost($type));
            $home = $a->state->units;
            foreach ($sent as $unit => $count) {
                if (($home[$unit] ?? 0) < $count) {
                    throw new GameError('too_few', ['unit' => $unit, 'have' => $home[$unit] ?? 0]);
                }
                $home[$unit] -= $count;
            }
            $a->state = $a->state->with(['units' => $home]);
            $report = $this->fight($a, $row, $type, $sent, $def);
        });
        return $report;
    }

    /**
     * Scout a camp with an op that targets raiders: it shows the camp's forces, loot and land, and keeps them as the
     * empire's last known strength.
     * @param ?int $charged set to the turns the op cost
     * @return array<string,mixed> the op's result, with the camp's report under `camp`
     * @throws GameError plan_orders, no_raiders, unknown, not_raiders, you_protected, and as OpService::scoutCamp() does
     */
    public function scout(int $empireId, string $op, string $camp, ?int &$charged = null): array
    {
        if (!$this->enabled()) {
            throw new GameError('no_raiders');
        }
        $result = [];
        $this->empires->change($empireId, function (Empire $c) use ($op, $camp, &$result, &$charged): void {
            $row = $this->lockCamp($c->roundId, $camp);
            $result = $this->ops->scoutCamp($c, $op, $this->lang->name($camp, 'camp'), function () use ($c, $row): array {
                $this->remember($c->id, $row, 'scout');
                return ['camp' => $row['key'], 'units' => $row['units'], 'loot' => $row['loot'], 'land' => $row['land']];
            }, $charged);
        });
        return $result;
    }

    /**
     * The refill: each of the round's camps with a `refill` gains it once for every `every` hours since it last did, up
     * to its cap.
     * @return int camps refilled
     */
    public function refill(int $roundId): int
    {
        $now = $this->clock->now();
        $done = 0;
        foreach ($this->db->fetchAll('SELECT camp_id, camp_key FROM raider_camps WHERE round_id = :r', ['r' => $roundId]) as $c) {
            $def = $this->defs()[(string)$c['camp_key']] ?? null;
            if ($def === null || $def['refill'] === null) {
                continue;
            }
            $done += (int)$this->db->transaction(function () use ($c, $def, $now): bool {
                $row = $this->db->fetchOne('SELECT units, loot, land, refilled_at FROM raider_camps WHERE camp_id = :id FOR UPDATE',
                    ['id' => $c['camp_id']]);
                $period = $def['refill']['every'] * 3600;
                $times = $row === null ? 0 : intdiv($now - (int)$row['refilled_at'], $period);
                if ($row === null || $times < 1) {
                    return false;
                }
                $grown = [];
                foreach (['units', 'loot', 'land'] as $k) {
                    $have = self::map((string)$row[$k]);
                    foreach ($def['refill'][$k] as $item => $n) {
                        $cap = $def['cap'][$k][$item] ?? 0;
                        $have[$item] = max($have[$item] ?? 0, min($cap, ($have[$item] ?? 0) + $n * $times));
                    }
                    $grown[$k] = self::json($have);
                }
                $this->db->execute(
                    'UPDATE raider_camps SET units = :u, loot = :l, land = :d, refilled_at = :at WHERE camp_id = :id',
                    ['u' => $grown['units'], 'l' => $grown['loot'], 'd' => $grown['land'],
                        'at' => (int)$row['refilled_at'] + $times * $period, 'id' => $c['camp_id']]
                );
                return true;
            });
        }
        return $done;
    }

    /**
     * The daily strikes: each of the round's camps with a `strike` may strike one empire.
     * @return int strikes fought
     */
    public function strike(int $roundId): int
    {
        $done = 0;
        foreach ($this->camps($roundId) as $camp) {
            $def = $this->defs()[$camp['key']]['strike'] ?? null;
            if ($def === null || $this->random->between(0.0, 1.0) >= $def['chance']) {
                continue;
            }
            $target = $this->target($roundId, $camp['camp_id'], $def['grudge']);
            if ($target === null) {
                continue;
            }
            $this->empires->change($target, function (Empire $d) use ($camp, $def): void {
                $this->strikeAt($d, $this->lockCamp($d->roundId, $camp['key']), $def);
            });
            $done++;
        }
        return $done;
    }

    /** The empire a camp strikes: its last raider on a grudge, or any empire out of protection; null when none can be. */
    private function target(int $roundId, int $campId, float $grudge): ?int
    {
        $open = [];
        foreach ($this->store->inRound($roundId) as $e) {
            if (!$this->protection->shields($e, 'attack')) {
                $open[] = $e->id;
            }
        }
        if ($open === []) {
            return null;
        }
        $last = $this->db->fetchValue('SELECT last_raider_id FROM raider_camps WHERE camp_id = :id', ['id' => $campId]);
        if ($last !== null && $grudge > 0 && in_array((int)$last, $open, true) && $this->random->between(0.0, 1.0) < $grudge) {
            return (int)$last;
        }
        return $open[min(count($open) - 1, (int)floor($this->random->between(0.0, 1.0) * count($open)))];
    }

    /**
     * Inside the empire's change, with the camp locked: the camp strikes with all its units.
     * @param array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>} $camp
     * @param array{attack:string, chance:float, share:float, takes:list<string>, grudge:float, keep:float, grow:float} $def
     */
    private function strikeAt(Empire $d, array $camp, array $def): void
    {
        $sent = array_filter($camp['units'], static fn(int $n): bool => $n > 0);
        $battle = CombatService::checked($this->ruleset->fight($def['attack'], new EmpireState(resources: $camp['loot'],
            land: $camp['land'], units: $sent), $sent, $d->state, $this->random), $sent, $d->state->units);
        foreach ($battle['attacker_losses'] as $unit => $dead) {
            $camp['units'][$unit] = max(0, ($camp['units'][$unit] ?? 0) - $dead);
        }
        $units = $d->state->units;
        foreach ($battle['defender_losses'] as $unit => $dead) {
            $units[$unit] = max(0, ($units[$unit] ?? 0) - $dead);
        }
        $resources = $d->state->resources;
        $land = $d->state->land;
        $taken = [];
        $acres = [];
        if ($battle['won']) {
            if (in_array('resources', $def['takes'], true)) {
                foreach ($resources as $res => $amount) {
                    $n = ($this->ruleset->resources()[$res]['safe'] ?? false) === true ? 0 : (int)floor(max(0, $amount) * $def['share']);
                    if ($n > 0) {
                        $resources[$res] = $amount - $n;
                        $taken[$res] = $n;
                        $camp['loot'][$res] = ($camp['loot'][$res] ?? 0) + (int)floor($n * $def['keep']);
                    }
                }
            }
            if (in_array('land', $def['takes'], true)) {
                foreach ($land as $t => $amount) {
                    $n = (int)floor($amount * $def['share']);
                    if ($n > 0) {
                        $land[$t] = $amount - $n;
                        $acres[$t] = $n;
                        $camp['land'][$t] = ($camp['land'][$t] ?? 0) + (int)floor($n * $def['keep']);
                    }
                }
            }
            foreach ($camp['units'] as $unit => $n) {
                $camp['units'][$unit] = $n + (int)floor($n * $def['grow']);
            }
        }
        $d->state = $d->state->with(['units' => $units, 'resources' => $resources, 'land' => $land]);
        $report = $battle + ['type' => $def['attack'], 'camp' => $camp['key'], 'sent' => $sent, 'gains' => $taken, 'land' => $acres];
        $this->db->execute(
            'UPDATE raider_camps SET units = :u, loot = :l, land = :d WHERE camp_id = :id',
            ['u' => self::json($camp['units']), 'l' => self::json($camp['loot']), 'd' => self::json($camp['land']), 'id' => $camp['camp_id']]
        );
        $this->db->execute(
            "INSERT INTO raider_battles (round_id, camp_id, empire_id, kind, attack_type, fought_at, won, result)
             VALUES (:r, :c, :e, 'strike', :t, :now, :won, :result)",
            ['r' => $d->roundId, 'c' => $camp['camp_id'], 'e' => $d->id, 't' => $def['attack'], 'now' => $this->clock->now(),
                'won' => $battle['won'] ? 1 : 0, 'result' => (string)json_encode($report, JSON_THROW_ON_ERROR)]
        );
        $this->news->post($d->roundId, $d->id, 'camp_strike', ['camp' => $camp['key'], 'target' => $d->name,
            'won' => (int)$battle['won']], true, $d->name);
        $this->news->post($d->roundId, $d->id, $battle['won'] ? 'camp_struck' : 'camp_held', ['camp' => $camp['key'],
            'units' => array_filter($battle['defender_losses']), 'gains' => $taken + $acres], false, $d->name);
    }

    /**
     * Inside the raider's change, with the camp locked: fight, bring the survivors home, take the loot on a win, and
     * record the raid, the raider's last look at the camp and the news.
     * @param array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>} $camp
     * @param array<string,int> $sent @param array<string,mixed> $def the attack type
     * @return array<string,mixed>
     */
    private function fight(Empire $a, array $camp, string $type, array $sent, array $def): array
    {
        $now = $this->clock->now();
        $defending = array_filter($camp['units'], static fn(int $n): bool => $n > 0);
        $battle = CombatService::checked($this->ruleset->fight($type, $a->state, $sent,
            new EmpireState(resources: $camp['loot'], land: $camp['land'], units: $defending), $this->random), $sent, $defending);
        $home = $a->state->units;
        foreach ($sent as $unit => $count) {
            $home[$unit] = ($home[$unit] ?? 0) + $count - ($battle['attacker_losses'][$unit] ?? 0);
        }
        foreach ($battle['defender_losses'] as $unit => $dead) {
            $camp['units'][$unit] = max(0, ($camp['units'][$unit] ?? 0) - $dead);
        }
        $repeats = (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM raider_battles WHERE empire_id = :e AND camp_id = :c AND kind = 'raid' AND fought_at > :since",
            ['e' => $a->id, 'c' => $camp['camp_id'], 'since' => $now - $this->combat->window()]
        );
        $share = (float)$def['share'] * $this->ruleset->combat()['repeat_gain'] ** $repeats;
        $gains = [];
        $acres = [];
        $resources = $a->state->resources;
        $land = $a->state->land;
        if ($battle['won']) {
            foreach ($camp['loot'] as $res => $amount) {
                $n = (int)floor($amount * $share);
                if ($n > 0) {
                    $camp['loot'][$res] = $amount - $n;
                    $resources[$res] = ($resources[$res] ?? 0) + $n;
                    $gains[$res] = $n;
                }
            }
            foreach ($camp['land'] as $t => $amount) {
                $n = (int)floor($amount * $share);
                if ($n > 0) {
                    $camp['land'][$t] = $amount - $n;
                    $land[$t] = ($land[$t] ?? 0) + $n;
                    $acres[$t] = $n;
                }
            }
        }
        $a->state = $a->state->with(['units' => $home, 'resources' => $resources, 'land' => $land]);
        $report = $battle + ['type' => $type, 'camp' => $camp['key'], 'sent' => $sent, 'gains' => $gains, 'land' => $acres,
            'repeats' => $repeats];
        $this->db->execute(
            'UPDATE raider_camps SET units = :u, loot = :l, land = :d, last_raider_id = :a WHERE camp_id = :id',
            ['u' => self::json($camp['units']), 'l' => self::json($camp['loot']), 'd' => self::json($camp['land']),
                'a' => $a->id, 'id' => $camp['camp_id']]
        );
        $this->db->execute(
            "INSERT INTO raider_battles (round_id, camp_id, empire_id, kind, attack_type, fought_at, won, result)
             VALUES (:r, :c, :e, 'raid', :t, :now, :won, :result)",
            ['r' => $a->roundId, 'c' => $camp['camp_id'], 'e' => $a->id, 't' => $type, 'now' => $now,
                'won' => $battle['won'] ? 1 : 0, 'result' => (string)json_encode($report, JSON_THROW_ON_ERROR)]
        );
        $this->remember($a->id, $camp, 'raid');
        $this->news->post($a->roundId, $a->id, 'raid', ['raider' => $a->name, 'camp' => $camp['key'], 'won' => (int)$battle['won']],
            true, $a->name);
        $this->news->post($a->roundId, $a->id, 'raid_result', ['camp' => $camp['key'], 'type' => $type, 'won' => (int)$battle['won'],
            'lost' => array_sum($battle['attacker_losses']), 'killed' => array_sum($battle['defender_losses']),
            'taken' => array_sum($gains) + array_sum($acres)], false, $a->name);
        return $report;
    }

    /**
     * Keep what the empire sees of the camp now as its last known strength.
     * @param array{camp_id:int, units:array<string,int>, loot:array<string,int>, land:array<string,int>} $camp
     */
    private function remember(int $empireId, array $camp, string $source): void
    {
        $this->db->execute(
            'INSERT INTO raider_intel (empire_id, camp_id, units, loot, land, seen_at, source)
             VALUES (:e, :c, :u, :l, :d, :now, :s)
             ON DUPLICATE KEY UPDATE units = :u2, loot = :l2, land = :d2, seen_at = :now2, source = :s2',
            ['e' => $empireId, 'c' => $camp['camp_id'], 'u' => self::json($camp['units']), 'l' => self::json($camp['loot']),
                'd' => self::json($camp['land']), 'now' => $this->clock->now(), 's' => $source,
                'u2' => self::json($camp['units']), 'l2' => self::json($camp['loot']), 'd2' => self::json($camp['land']),
                'now2' => $this->clock->now(), 's2' => $source]
        );
    }

    /**
     * The round's camp, locked for the rest of the transaction (made first if the round has none yet).
     * @return array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>}
     * @throws GameError unknown
     */
    private function lockCamp(int $roundId, string $key): array
    {
        if (!isset($this->defs()[$key])) {
            throw new GameError('unknown', ['item' => $key]);
        }
        $row = $this->db->fetchOne(
            'SELECT camp_id, camp_key, units, loot, land FROM raider_camps WHERE round_id = :r AND camp_key = :k FOR UPDATE',
            ['r' => $roundId, 'k' => $key]
        );
        if ($row === null) {
            $this->roundStarted($roundId, $this->clock->now());
            $row = $this->db->fetchOne(
                'SELECT camp_id, camp_key, units, loot, land FROM raider_camps WHERE round_id = :r AND camp_key = :k FOR UPDATE',
                ['r' => $roundId, 'k' => $key]
            ) ?? throw new GameError('unknown', ['item' => $key]);
        }
        return self::camp($row);
    }

    /** @return array<string,array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>}> */
    private function rows(int $roundId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT camp_id, camp_key, units, loot, land FROM raider_camps WHERE round_id = :r',
            ['r' => $roundId]) as $row) {
            $out[(string)$row['camp_key']] = self::camp($row);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{camp_id:int, key:string, units:array<string,int>, loot:array<string,int>, land:array<string,int>}
     */
    private static function camp(array $row): array
    {
        return ['camp_id' => (int)$row['camp_id'], 'key' => (string)$row['camp_key'], 'units' => self::map((string)$row['units']),
            'loot' => self::map((string)$row['loot']), 'land' => self::map((string)$row['land'])];
    }

    /** @param array<string,int> $map */
    private static function json(array $map): string
    {
        return (string)json_encode((object)$map, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,int> */
    private static function map(string $json): array
    {
        $m = json_decode($json, true);
        return is_array($m) ? array_map('intval', $m) : [];
    }
}
