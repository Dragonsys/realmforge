<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Attacks (the ruleset's `attack_types` and `combat` settings). An attack is checked and paid for when it is sent,
 * and recorded in `attacks`, whose rows also count towards the daily caps. One without `travel_minutes` is fought
 * at once, with both empires locked; one with travel_minutes takes its units away from home until it arrives, and a
 * timed task fights it then. In WorldCalendar an attack is a day's planned action that leaves at the end of the day.
 *
 * Who may attack whom: empires in the same round, not themselves, neither under protection, and a target whose score
 * is at least min_score_ratio of the attacker's. Within a rolling day (24 hours, or one in-game day in
 * WorldCalendar) an empire sends at most max_attacks and receives at most max_hits. Each earlier attack by the same
 * attacker on the same target that day cuts what a win takes by repeat_gain.
 *
 * The battle is the ruleset's fight() (Engine\Battle by default), checked for its shape. An attack type may set:
 * `battle: false` (no units sent and no battle: battleOutcome() gets an empty battle, won, with a `roll` from 0 to 1),
 * `cost` (resources) and `consumes` (units or resources used up), `daily` (a cap on this type), `allies: false` (no
 * treaty partner helps the defender), `counts: false` (outside max_attacks and max_hits) and `in_protection: true`
 * (the attacker may be under protection). A ruleset's extraDefenders() join the defence for the battle only.
 *
 * After the battle the ruleset's battleOutcome() says what the attack does. ConfigRuleset's: on a win the attack type's
 * `takes` applies, `share` of it (after repeats): land (acres of each type move to the attacker), people (move to the
 * attacker), resources (each moves to the attacker) or buildings (destroyed). A ruleset can override it to destroy
 * rather than take, or to set timed effects on either side (stored in empire_effects, source "attack:<type>").
 *
 * On a map (the ruleset's `map.rules`, docs/RULESETS.md#map-rules) an attack must also be within reach of the attacker's
 * place (`out_of_reach`, nothing spent), and the map's travel time per step is added to the attack type's own
 * `travel_minutes`, so a far target takes longer to arrive (and an attack that had no travel time may now have some).
 * An empire with no place on the map, and a ruleset with no map, are not limited. Raids on raider camps are not.
 */
final class CombatService
{
    private ?GameMap $map = null;

    /** Whether people may attack computer players; set by Game. */
    public ?ComputerTargets $computers = null;

    /** Most attacks one run resolves; the rest wait for the next run. */
    public const BATCH = 200;

    /** What counts as one attack in the daily caps: the attack itself, or the group attack it was part of (all its rows are one). */
    private const ONE_EACH = "COALESCE(CONCAT('g', group_id), CONCAT('a', attack_id))";

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private TurnService $turns,
        private Protection $protection,
        private NewsService $news,
        private Clock $clock,
        private Random $random,
        private ?DiplomacyService $diplomacy = null,
        private ?Hooks $hooks = null,
    ) {}

    /** The ruleset's map, when it has one: reach and travel time follow its rules. */
    public function useMap(?GameMap $map): void
    {
        $this->map = $map;
    }

    public function enabled(): bool
    {
        return $this->ruleset->attackTypes() !== [];
    }

    /** The rolling day the caps count over, in seconds. */
    public function window(): int
    {
        return $this->ruleset->turnModel() === TurnModel::WorldCalendar
            ? (int)$this->ruleset->pace()['day_minutes'] * 60 : 86400;
    }

    /**
     * Send an attack now. Returns the battle report when it is fought at once, or null when it is on its way.
     * @param array<string,mixed> $units unit key => count
     * @param ?int $charged set to the turns the attack cost (a range is rolled once, when it is paid)
     * @return array<string,mixed>|null
     * @throws GameError plan_orders, unknown, bad_count, wrong_unit, too_few, no_turns, self_target, no_target,
     *     you_protected, protected_target, out_of_range, out_of_reach, attack_limit, target_limit
     */
    public function attack(int $attackerId, int $targetId, string $type, array $units, ?int &$charged = null): ?array
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $units = $this->checkUnits($type, $units);
        $cost = $this->cost($type);
        $round = $this->store->load($attackerId)?->roundId;
        if ($this->travelMinutes($type, $round, $attackerId, $targetId) > 0) {
            $this->empires->change($attackerId, function (Empire $a) use ($targetId, $type, $units, $cost, &$charged): void {
                $this->check($a, $this->target($targetId), $type);
                $this->payExtras($a, $type);
                $charged = $this->turns->charge($a, $cost);
                $this->dispatch($a, $type, $units, $targetId, $this->clock->now());
            });
            return null;
        }
        if ($attackerId === $targetId) {
            throw new GameError('self_target');
        }
        $report = null;
        $this->withDefenders($attackerId, $targetId, $type,
            function (Empire $a, Empire $d, array $helpers) use ($type, $units, $cost, &$report, &$charged): void {
                $this->check($a, $d, $type);
                $this->payExtras($a, $type);
                $charged = $this->turns->charge($a, $cost);
                $id = $this->dispatch($a, $type, $units, $d->id, $this->clock->now());
                $report = $this->fight($a, $d, $id, $helpers);
            });
        return $report;
    }

    /**
     * Check an attack type and the units for it.
     * @param array<string,mixed> $units
     * @return array<string,int> the units, without the empty ones
     * @throws GameError unknown, raid_only, not_a_raid, bad_count, wrong_unit, no_units
     */
    public function checkUnits(string $type, array $units, string $target = 'empires'): array
    {
        $def = $this->def($type);
        if ($def['target'] !== $target) {
            throw new GameError($target === 'raiders' ? 'not_a_raid' : 'raid_only', ['type' => $type]);
        }
        if (!$def['battle']) {
            return [];
        }
        $out = [];
        foreach ($units as $unit => $count) {
            $count = is_int($count) ? $count : (is_string($count) && ctype_digit($count) ? (int)$count : -1);
            if ($count === 0) {
                continue;
            }
            if ($count < 0 || $count > OrderService::MAX_UNITS) {
                throw new GameError('bad_count');
            }
            $unit = (string)$unit;
            $role = $this->ruleset->units()[$unit]['role'] ?? (isset($this->ruleset->units()[$unit]) ? 'military' : null);
            if ($role !== 'military' || ($def['attackers'] !== 'all' && !in_array($unit, $def['attackers'], true))) {
                throw new GameError('wrong_unit', ['unit' => $unit, 'action' => $type, 'units' => $this->attackers($def)]);
            }
            $out[$unit] = $count;
        }
        if ($out === []) {
            throw new GameError('no_units', ['action' => $type, 'units' => $this->attackers($def)]);
        }
        return $out;
    }

    /** @param array<string,mixed> $def an attack type @return list<string> the units it may send */
    private function attackers(array $def): array
    {
        if ($def['attackers'] !== 'all') {
            return array_values($def['attackers']);
        }
        return array_keys(array_filter($this->ruleset->units(), static fn(array $u): bool => ($u['role'] ?? 'military') === 'military'));
    }

    /**
     * An attack type's settings with the optional ones filled in.
     * @return array<string,mixed>
     * @throws GameError unknown
     */
    public function def(string $type): array
    {
        $def = $this->ruleset->attackTypes()[$type] ?? throw new GameError('unknown', ['item' => $type]);
        return $def + ['battle' => true, 'cost' => [], 'consumes' => [], 'daily' => null, 'allies' => true,
            'counts' => true, 'in_protection' => false, 'target' => 'empires'];
    }

    /**
     * May $a attack $d now (with $type, when it is known)? Reads the caps from `attacks`.
     * @throws GameError self_target, no_target, empire_out, target_out, you_protected, protected_target, treaty_peace,
     *     allied, no_war, out_of_range, out_of_reach, attack_limit, target_limit, type_limit
     */
    public function check(Empire $a, Empire $d, ?string $type = null): void
    {
        $def = $type === null ? null : $this->def($type);
        if ($a->id === $d->id) {
            throw new GameError('self_target');
        }
        if ($a->roundId !== $d->roundId) {
            throw new GameError('no_target');
        }
        if (!$a->inPlay()) {
            throw new GameError('empire_out', ['name' => $a->name]);
        }
        if (!$d->inPlay()) {
            throw new GameError('target_out', ['name' => $d->name]);
        }
        $this->computers?->check($a, $d);
        if (!($def['in_protection'] ?? false) && $this->protection->shields($a, 'attack')) {
            throw new GameError('you_protected');
        }
        if ($this->protection->shields($d, 'attack')) {
            throw new GameError('protected_target', ['name' => $d->name]);
        }
        $war = $this->diplomacy?->checkHostile($a, $d, true) ?? false;
        $combat = $this->ruleset->combat();
        $min = (int)ceil($a->score * $combat['min_score_ratio']);
        if (!$war && $d->score < $min) {
            throw new GameError('out_of_range', ['name' => $d->name, 'score' => $d->score, 'min' => $min,
                'share' => (int)round($combat['min_score_ratio'] * 100)]);
        }
        $this->map?->checkReach($a->roundId, 'attack', $type, 'empire', $a->id, 'empire', $d->id);
        $this->checkCaps($a, $d, $type);
    }

    /**
     * The daily caps: on the attack type (`daily`), on attacks sent (max_attacks) and, with a target empire, on hits
     * it receives (max_hits). Raids on raider camps count as attacks sent; an attack type with `counts: false` doesn't.
     * @throws GameError type_limit, attack_limit, target_limit
     */
    public function checkCaps(Empire $a, ?Empire $d, ?string $type): void
    {
        $def = $type === null ? null : $this->def($type);
        $since = $this->clock->now() - $this->window();
        if ($def !== null && $def['daily'] !== null) {
            $used = (int)$this->db->fetchValue(
                'SELECT COUNT(DISTINCT ' . self::ONE_EACH . ') FROM attacks WHERE attacker_id = :id AND attack_type = :t AND sent_at > :since',
                ['id' => $a->id, 't' => $type, 'since' => $since]
            ) + (int)$this->db->fetchValue(
                "SELECT COUNT(*) FROM raider_battles WHERE empire_id = :id AND kind = 'raid' AND attack_type = :t AND fought_at > :since",
                ['id' => $a->id, 't' => $type, 'since' => $since]
            );
            if ($used >= (int)$def['daily']) {
                throw new GameError('type_limit', ['type' => (string)$type, 'max' => (int)$def['daily']]);
            }
        }
        if (!($def['counts'] ?? true)) {
            return;
        }
        $max = $this->maxAttacks($a);
        if ($max !== null && $this->count('attacker_id', $a->id, $since) >= $max) {
            throw new GameError('attack_limit', ['max' => $max]);
        }
        $hits = $this->ruleset->combat()['max_hits'];
        if ($d !== null && $hits !== null && $this->count('defender_id', $d->id, $since) >= $hits) {
            throw new GameError('target_limit', ['name' => $d->name, 'max' => $hits]);
        }
    }

    /**
     * Inside the attacker's change: pay the attack type's cost in resources and what it consumes (units or
     * resources).
     * @throws GameError not_enough, too_few
     */
    public function payExtras(Empire $a, string $type): void
    {
        $def = $this->def($type);
        $resources = $a->state->resources;
        $units = $a->state->units;
        foreach ([$def['cost'], $def['consumes']] as $list) {
            foreach ($list as $key => $n) {
                $n = (int)ceil($n - 1e-9);
                if (isset($this->ruleset->units()[$key])) {
                    if (($units[$key] ?? 0) < $n) {
                        throw new GameError('too_few', ['unit' => $key, 'have' => $units[$key] ?? 0]);
                    }
                    $units[$key] -= $n;
                    continue;
                }
                if (($resources[$key] ?? 0) < $n) {
                    throw new GameError('not_enough', ['resource' => $key, 'need' => $n, 'have' => $resources[$key] ?? 0]);
                }
                $resources[$key] -= $n;
            }
        }
        $a->state = $a->state->with(['resources' => $resources, 'units' => $units]);
    }

    /**
     * Give up the empire's new-empire protection now, when combat.leave_protection allows it.
     * @throws GameError not_allowed, not_protected
     */
    public function leaveProtection(int $empireId): Empire
    {
        if (!$this->ruleset->combat()['leave_protection']) {
            throw new GameError('not_allowed');
        }
        return $this->empires->change($empireId, function (Empire $e): void {
            if (!$this->protection->active($e)) {
                throw new GameError('not_protected');
            }
            $e->protectionEndedAt = $this->clock->now();
            $this->news->post($e->roundId, $e->id, 'left_protection', ['empire' => $e->name], true, $e->name);
        });
    }

    /**
     * Inside the attacker's change: take the units from home and record the attack, leaving at $at.
     * @param array<string,int> $units checked by checkUnits()
     * @return int the attack's id
     * @throws GameError too_few
     */
    public function dispatch(Empire $a, string $type, array $units, int $targetId, int $at): int
    {
        $home = $a->state->units;
        foreach ($units as $unit => $count) {
            $have = $home[$unit] ?? 0;
            if ($have < $count) {
                throw new GameError('too_few', ['unit' => $unit, 'have' => $have]);
            }
            $home[$unit] = $have - $count;
        }
        $a->state = $a->state->with(['units' => $home]);
        $minutes = $this->travelMinutes($type, $a->roundId, $a->id, $targetId);
        $this->db->execute(
            'INSERT INTO attacks (round_id, attacker_id, defender_id, attack_type, units, sent_at, arrives_at)
             VALUES (:round, :attacker, :defender, :type, :units, :sent, :arrives)',
            ['round' => $a->roundId, 'attacker' => $a->id, 'defender' => $targetId, 'type' => $type,
                'units' => (string)json_encode($units, JSON_THROW_ON_ERROR), 'sent' => $at, 'arrives' => $at + $minutes * 60]
        );
        $id = $this->db->lastInsertId();
        if ($minutes > 0) {
            $this->news->post($a->roundId, $a->id, 'attack_sent',
                ['type' => $type, 'units' => array_sum($units), 'minutes' => $minutes], false, $a->name);
        }
        return $id;
    }

    /**
     * WorldCalendar, inside the attacker's day: check and send a planned attack, leaving at $at.
     * @param array<string,int> $units
     * @throws GameError as attack() does
     */
    public function sendPlanned(Empire $a, string $type, array $units, int $targetId, int $at): void
    {
        $this->check($a, $this->target($targetId), $type);
        $this->payExtras($a, $type);
        $this->dispatch($a, $type, $this->checkUnits($type, $units), $targetId, $at);
    }

    /**
     * The empire's attacks on their way, soonest first.
     * @return list<array{attack_id:int, type:string, target:int, units:array<string,int>, arrives_at:int}>
     */
    public function outgoing(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT attack_id, attack_type, defender_id, units, arrives_at FROM attacks
             WHERE attacker_id = :id AND resolved_at IS NULL ORDER BY arrives_at, attack_id',
            ['id' => $empireId]
        ) as $row) {
            $out[] = ['attack_id' => (int)$row['attack_id'], 'type' => (string)$row['attack_type'],
                'target' => (int)$row['defender_id'], 'units' => self::unitsOf((string)$row['units']),
                'arrives_at' => (int)$row['arrives_at']];
        }
        return $out;
    }

    /**
     * Inside the fall of an attacker (Defeat): the attacks it sent that are still on their way come home to it, their
     * rows dropped.
     * @return int attacks recalled
     */
    public function bringHome(Empire $a): int
    {
        $rows = $this->db->fetchAll('SELECT attack_id, units FROM attacks WHERE attacker_id = :a AND resolved_at IS NULL ORDER BY attack_id FOR UPDATE',
            ['a' => $a->id]);
        $home = $a->state->units;
        foreach ($rows as $row) {
            foreach (self::unitsOf((string)$row['units']) as $unit => $n) {
                $home[$unit] = ($home[$unit] ?? 0) + $n;
            }
            $this->db->execute('DELETE FROM attacks WHERE attack_id = :id', ['id' => $row['attack_id']]);
        }
        $a->state = $a->state->with(['units' => $home]);
        return count($rows);
    }

    /**
     * Attacks still on their way to an empire that has fallen come home: each in its sender's own transaction (the
     * units back at home, the attack dropped, the sender told), so a fall never has to lock the empires attacking it.
     * Runs ahead of resolve(); $defenderId limits it to attacks on one empire.
     * @return int attacks recalled
     */
    public function recall(?int $defenderId = null): int
    {
        $rows = $this->db->fetchAll(
            "SELECT a.attack_id, a.attacker_id FROM attacks a JOIN empires d ON d.empire_id = a.defender_id
             WHERE a.resolved_at IS NULL AND d.status <> 'active'" . ($defenderId === null ? '' : ' AND a.defender_id = ' . $defenderId)
            . ' ORDER BY a.attack_id LIMIT ' . self::BATCH
        );
        $done = 0;
        foreach ($rows as $row) {
            try {
                $this->empires->change((int)$row['attacker_id'], function (Empire $a) use ($row, &$done): void {
                    $attack = $this->db->fetchOne('SELECT * FROM attacks WHERE attack_id = :id AND resolved_at IS NULL FOR UPDATE',
                        ['id' => $row['attack_id']]);
                    if ($attack === null) {
                        return;
                    }
                    $home = $a->state->units;
                    foreach (self::unitsOf((string)$attack['units']) as $unit => $n) {
                        $home[$unit] = ($home[$unit] ?? 0) + $n;
                    }
                    $a->state = $a->state->with(['units' => $home]);
                    $this->db->execute('DELETE FROM attacks WHERE attack_id = :id', ['id' => $row['attack_id']]);
                    $target = $this->db->fetchValue('SELECT name FROM empires WHERE empire_id = :id', ['id' => $attack['defender_id']]);
                    $this->news->post($a->roundId, $a->id, 'attack_recalled',
                        ['target' => (string)$target, 'type' => (string)$attack['attack_type']], false, $a->name);
                    $done++;
                });
            } catch (GameError) {
                // the attacker fell meanwhile: its attacks came home with it
            }
        }
        return $done;
    }

    /**
     * Fight the attacks that have arrived, oldest first, up to $limit, each in its own transaction with both empires
     * locked. One failing doesn't stop the others; the run then reports the failures. Attacks on an empire that has
     * fallen are recalled first.
     * @return int attacks fought
     */
    public function resolve(int $limit = self::BATCH): int
    {
        $this->recall();
        $due = $this->db->fetchAll(
            'SELECT attack_id, attacker_id, defender_id, attack_type FROM attacks WHERE resolved_at IS NULL AND arrives_at <= :now
             ORDER BY arrives_at, attack_id LIMIT ' . max(1, min(1000, $limit)),
            ['now' => $this->clock->now()]
        );
        $done = 0;
        $failed = [];
        foreach ($due as $row) {
            try {
                $this->withDefenders((int)$row['attacker_id'], (int)$row['defender_id'], (string)$row['attack_type'],
                    fn(Empire $a, Empire $d, array $helpers) => $this->fight($a, $d, (int)$row['attack_id'], $helpers));
                $done++;
            } catch (GameError $err) {
                if (!in_array($err->key, ['target_out', 'empire_out'], true)) {
                    $failed[] = "attack {$row['attack_id']}: {$err->getMessage()}";
                } // else an empire fell since the list was read: the next run recalls it
            } catch (\Throwable $ex) {
                $failed[] = "attack {$row['attack_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('fought ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    /**
     * Change the attacker, the defender and the partners whose treaties lend the defender part of their army, all in
     * one transaction (EmpireService::changeAll locks them lowest id first). An attack type with `allies: false` or
     * no battle brings no helpers, nor does a partner whose treaty with the attacker blocks it (`blocks_defend`).
     * @param callable(Empire, Empire, array<int,array{Empire,float|array<string,float>}>): mixed $change gets the
     *     helpers as id => [empire, share: one, or unit => share]
     */
    private function withDefenders(int $attackerId, int $defenderId, string $type, callable $change): void
    {
        $shares = $this->helperShares($defenderId, $type, $attackerId);
        $this->empires->changeAll([$attackerId, $defenderId, ...array_keys($shares)],
            function (array $e) use ($attackerId, $defenderId, $shares, $change): void {
                $helpers = [];
                foreach ($shares as $id => $share) {
                    if ($e[$id]->roundId === $e[$defenderId]->roundId) {
                        $helpers[$id] = [$e[$id], $share];
                    }
                }
                $change($e[$attackerId], $e[$defenderId], $helpers);
            });
    }

    /**
     * The partners whose treaties lend the defender part of their army against the attacker, by id with their share (one, or
     * unit => share): none for an attack type with `allies: false` or no battle.
     * @return array<int,float|array<string,float>>
     */
    public function helperShares(int $defenderId, string $type, int $attackerId): array
    {
        $def = $this->ruleset->attackTypes()[$type] ?? [];
        return ($def['allies'] ?? true) && ($def['battle'] ?? true) ? $this->diplomacy?->helpers($defenderId, 'defend', $attackerId) ?? [] : [];
    }

    /**
     * Military units a helper lends: its share of each (one share, or unit => share), rounded down; never a unit with
     * `lends: false`.
     * @param float|array<string,float> $share
     * @return array<string,int>
     */
    private function lent(Empire $helper, float|array $share): array
    {
        $out = [];
        foreach ($helper->state->units as $unit => $count) {
            $def = $this->ruleset->units()[$unit] ?? [];
            $n = (int)floor($count * (is_array($share) ? ($share[$unit] ?? 0.0) : $share));
            if (($def['role'] ?? 'military') === 'military' && ($def['lends'] ?? true) !== false && $n > 0) {
                $out[$unit] = $n;
            }
        }
        return $out;
    }

    /**
     * Inside a change of the empires: the defence's side of a battle. The defender's units, what the ruleset adds to them
     * (extraDefenders) and the units its helpers lend fight the sent units (the ruleset's fight(), checked), or nothing is fought
     * for an attack type without a battle. The defender and the helpers lose what they lost, the helpers are told, and the
     * ruleset settles its extra defenders. The attacker's side (its units, what it takes) is left to the caller.
     * @param array<string,int> $sent the units fighting for the attacker (all of a group's pooled)
     * @param array<int,array{Empire,float|array<string,float>}> $helpers
     * @param string $attackerName who is named to the helpers (a group's members are named together)
     * @return array{0:array<string,mixed>, 1:array<string,int>} the battle (with `battle` and `roll` for one without a battle) and
     *     the units each helper lost by its name
     */
    public function defend(Empire $a, Empire $d, string $type, array $sent, array $helpers, ?string $attackerName = null): array
    {
        $lent = [];
        $defending = $d->state->units;
        $withBattle = $this->def($type)['battle'];
        $extra = $withBattle ? array_filter($this->ruleset->extraDefenders($type, $d->state), static fn(int $n): bool => $n > 0) : [];
        foreach ($extra as $unit => $count) {
            $defending[$unit] = ($defending[$unit] ?? 0) + $count;
        }
        foreach ($helpers as $id => [$helper, $share]) {
            $lent[$id] = $this->lent($helper, $share);
            foreach ($lent[$id] as $unit => $count) {
                $defending[$unit] = ($defending[$unit] ?? 0) + $count;
            }
        }
        if ($withBattle) {
            $battle = self::checked($this->ruleset->fight($type, $a->state, $sent, $d->state->with(['units' => $defending]),
                $this->random), $sent, $defending);
        } else {
            $battle = ['won' => true, 'rounds' => 0, 'attack' => 0.0, 'defence' => 0.0, 'attacker_losses' => [],
                'defender_losses' => [], 'defenders' => [], 'battle' => false, 'roll' => $this->random->between(0.0, 1.0)];
        }
        $ownLosses = $battle['defender_losses'];
        $survivors = [];
        foreach ($extra as $unit => $count) {
            $dead = min($count, (int)floor(($battle['defender_losses'][$unit] ?? 0) * $count / max(1, $defending[$unit])));
            $ownLosses[$unit] = ($ownLosses[$unit] ?? 0) - $dead;
            $survivors[$unit] = $count - $dead;
        }
        $helped = [];
        foreach ($lent as $id => $units) {
            $helper = $helpers[$id][0];
            $hUnits = $helper->state->units;
            $lost = 0;
            foreach ($units as $unit => $count) {
                $dead = min($count, (int)floor(($battle['defender_losses'][$unit] ?? 0) * $count / max(1, $defending[$unit])));
                $hUnits[$unit] -= $dead;
                $ownLosses[$unit] = ($ownLosses[$unit] ?? 0) - $dead;
                $lost += $dead;
            }
            $helper->state = $helper->state->with(['units' => $hUnits]);
            $helped[$helper->name] = $lost;
            $this->news->post($helper->roundId, $helper->id, 'ally_defended',
                ['ally' => $d->name, 'attacker' => $attackerName ?? $a->name, 'lost' => $lost], false, $helper->name);
        }
        $defUnits = $d->state->units;
        foreach ($ownLosses as $unit => $dead) {
            $defUnits[$unit] = max(0, ($defUnits[$unit] ?? 0) - $dead);
        }
        $d->state = $d->state->with(['units' => $defUnits]);
        if ($extra !== []) {
            $d->state = $this->ruleset->settleExtraDefenders($type, $d->state, $extra, $survivors);
        }
        return [$battle, $helped];
    }

    /**
     * Inside a change of the empires: fight a recorded attack, bring the survivors home and apply the result.
     * Helpers' lent units fight beside the defender's and share its losses in proportion.
     * @param array<int,array{Empire,float|array<string,float>}> $helpers
     * @return array<string,mixed>|null the battle report (null when another run fought it already)
     */
    private function fight(Empire $a, Empire $d, int $attackId, array $helpers = []): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT attack_type, units, sent_at, resolved_at FROM attacks WHERE attack_id = :id FOR UPDATE', ['id' => $attackId]
        );
        if ($row === null || $row['resolved_at'] !== null) {
            return null;
        }
        $type = (string)$row['attack_type'];
        $sent = self::unitsOf((string)$row['units']);
        $now = $this->clock->now();
        [$battle, $helped] = $this->defend($a, $d, $type, $sent, $helpers);
        $home = $a->state->units;
        foreach ($sent as $unit => $count) {
            $home[$unit] = ($home[$unit] ?? 0) + $count - ($battle['attacker_losses'][$unit] ?? 0);
        }
        $a->state = $a->state->with(['units' => $home]);

        $repeats = (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM attacks WHERE attacker_id = :a AND defender_id = :d AND resolved_at IS NOT NULL
               AND sent_at > :since AND attack_id <> :id',
            ['a' => $a->id, 'd' => $d->id, 'since' => $now - $this->window(), 'id' => $attackId]
        );
        $share = (float)$this->ruleset->attackTypes()[$type]['share'] * $this->ruleset->combat()['repeat_gain'] ** $repeats;
        [$gains, $destroyed, $effects] = $this->outcome($a, $d, $type, $battle, $share, $now);
        $report = $battle + ['type' => $type, 'sent' => $sent, 'gains' => $gains, 'destroyed' => $destroyed,
            'effects' => $effects, 'repeats' => $repeats, 'helpers' => $helped];
        $this->db->execute(
            'UPDATE attacks SET resolved_at = :now, won = :won, result = :result WHERE attack_id = :id',
            ['now' => $now, 'won' => $battle['won'] ? 1 : 0, 'result' => (string)json_encode($report, JSON_THROW_ON_ERROR),
                'id' => $attackId]
        );
        $taken = array_sum($gains);
        $this->news->post($a->roundId, $a->id, 'battle', ['attacker' => $a->name, 'target' => $d->name, 'type' => $type,
            'won' => (int)$battle['won']],
            true, $a->name);
        $this->news->post($a->roundId, $a->id, 'attack_result', ['target' => $d->name, 'type' => $type,
            'won' => (int)$battle['won'], 'lost' => array_sum($battle['attacker_losses']), 'killed' => array_sum($battle['defender_losses']),
            'taken' => $taken], false, $a->name);
        // the defender's news, also sent as a notice: broken through (attacked) or held (attack_held)
        $this->news->post($d->roundId, $d->id, $battle['won'] ? 'attacked' : 'attack_held', ['attacker' => $a->name,
            'type' => $type, 'held' => (int)!$battle['won'], 'lost' => array_sum($battle['defender_losses']), 'taken' => $taken,
            'units' => array_filter($battle['defender_losses']), 'gains' => $gains], false, $d->name);
        if ($destroyed !== []) {
            $this->news->post($d->roundId, $d->id, 'attack_destroyed', ['attacker' => $a->name, 'type' => $type,
                'destroyed' => $destroyed], false, $d->name);
        }
        $this->hooks?->fire('empire.attack_resolved', ['attack_id' => $attackId, 'attacker_id' => $a->id, 'defender_id' => $d->id,
            'type' => $type, 'won' => (bool)$battle['won'], 'report' => $report]);
        return $report;
    }

    /**
     * Ask the ruleset what the attack does (by default a win takes the attack type's share), save both states and
     * store any timed effects it sets.
     * @param array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>, defenders:array<string,int>} $battle
     * @return array{0:array<string,int>, 1:array<string,int>, 2:list<array{side:string, modifier:string, value:float, until:int}>}
     *     gains, destroyed and the effects with their end times
     */
    private function outcome(Empire $a, Empire $d, string $type, array $battle, float $share, int $now): array
    {
        $out = $this->ruleset->battleOutcome($type, $battle, $share, $a->state, $d->state);
        $a->state = $out['attacker'];
        $d->state = $out['defender'];
        // who brought whom down, should the numbers say so
        if ($battle['won']) {
            $d->hitBy = $a->id;
        } else {
            $a->hitBy = $d->id;
        }
        Defeat::mark($out['defeat'] ?? null, ['attacker' => $a, 'defender' => $d]);
        RoundEnd::mark($out['end_round'] ?? null, ['attacker' => $a, 'defender' => $d], $a);
        $effects = $this->applyEffects($out['effects'], [$a], $d, $type, $now);
        return [$out['gains'], $out['destroyed'], $effects];
    }

    /**
     * Store the timed effects a battle's outcome sets (empire_effects, source "attack:<type>") and fold them into the states held:
     * one on the attacker's side lands on every attacker (a group's members each), one on the defender's on the defender.
     * @param list<array{side:string, modifier:string, value:float, minutes:int}> $list
     * @param list<Empire> $attackers
     * @return list<array{side:string, modifier:string, value:float, until:int}> the effects with their end times
     */
    public function applyEffects(array $list, array $attackers, Empire $d, string $type, int $now): array
    {
        $effects = [];
        foreach ($list as $e) {
            $targets = match ($e['side']) {
                'attacker' => $attackers,
                'defender' => [$d],
                default => throw new \LogicException("A battle effect's side must be attacker or defender, not '{$e['side']}'"),
            };
            if ($e['minutes'] < 1) {
                throw new \LogicException('A battle effect must last at least one minute');
            }
            $until = $now + $e['minutes'] * 60;
            foreach ($targets as $target) {
                $this->db->execute(
                    'INSERT INTO empire_effects (empire_id, modifier, value, source, hostile, expires_at) VALUES (:e, :m, :v, :s, :h, :until)',
                    ['e' => $target->id, 'm' => $e['modifier'], 'v' => $e['value'], 's' => "attack:$type", 'h' => $target === $d ? 1 : 0,
                        'until' => $until]
                );
                $live = $target->state->effects;
                $live[$e['modifier']] = ($live[$e['modifier']] ?? 1.0) * $e['value'];
                $target->state = $target->state->with(['effects' => $live]);
            }
            $effects[] = ['side' => $e['side'], 'modifier' => $e['modifier'], 'value' => $e['value'], 'until' => $until];
        }
        return $effects;
    }

    /**
     * A battle from the ruleset's fight(), checked: every key there, wins a bool, and no side losing more of a unit
     * than it fought with.
     * @param array<string,mixed> $b @param array<string,int> $sent @param array<string,int> $defending
     * @return array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>,
     *     defender_losses:array<string,int>, defenders:array<string,int>}
     */
    public static function checked(array $b, array $sent, array $defending): array
    {
        foreach (['won', 'rounds', 'attack', 'defence', 'attacker_losses', 'defender_losses', 'defenders'] as $k) {
            if (!array_key_exists($k, $b)) {
                throw new \LogicException("A battle from the ruleset's fight() has no '$k'");
            }
        }
        if (!is_bool($b['won']) || !is_array($b['attacker_losses']) || !is_array($b['defender_losses'])) {
            throw new \LogicException("A battle from the ruleset's fight() must say won (true or false) and list the losses");
        }
        foreach ([[$b['attacker_losses'], $sent], [$b['defender_losses'], $defending]] as [$losses, $had]) {
            foreach ($losses as $unit => $n) {
                if (!is_int($n) || $n < 0 || $n > ($had[$unit] ?? 0)) {
                    throw new \LogicException("A battle from the ruleset's fight() loses $n of '$unit', more than fought");
                }
            }
        }
        /** @var array{won:bool, rounds:int, attack:float, defence:float, attacker_losses:array<string,int>, defender_losses:array<string,int>, defenders:array<string,int>} $b */
        return $b;
    }

    /**
     * What an attack of the type costs in turns: a whole number, or [low, high] (rolled when it is paid).
     * @return int|array{0:int, 1:int}
     */
    public function cost(string $type): int|array
    {
        $turns = $this->ruleset->attackTypes()[$type]['turns'] ?? $this->ruleset->combat()['turns'];
        return is_array($turns) ? [(int)$turns[0], (int)$turns[1]] : (int)$turns;
    }

    /** The minutes an attack takes to arrive: its type's own, and the map's for the distance between the two empires. */
    private function travelMinutes(string $type, ?int $roundId, int $attackerId, int $targetId): int
    {
        return (int)($this->ruleset->attackTypes()[$type]['travel_minutes'] ?? 0)
            + ($roundId === null ? 0 : $this->map?->travelMinutes($roundId, 'attack', $type, 'empire', $attackerId, 'empire', $targetId) ?? 0);
    }

    /** @throws GameError no_target */
    private function target(int $id): Empire
    {
        return $this->store->load($id) ?? throw new GameError('no_target');
    }

    /** How many attacks of the attacker on the defender are resolved within the rolling day: each one cuts what the next takes by repeat_gain. */
    public function repeats(int $attackerId, int $defenderId): int
    {
        return (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM attacks WHERE attacker_id = :a AND defender_id = :d AND resolved_at IS NOT NULL AND sent_at > :since',
            ['a' => $attackerId, 'd' => $defenderId, 'since' => $this->clock->now() - $this->window()]
        );
    }

    /** The empire's own daily cap on attacks sent: combat.max_attacks plus its +attacks bonus (null: no cap). */
    public function maxAttacks(Empire $a): ?int
    {
        $max = $this->ruleset->combat()['max_attacks'];
        return $max === null ? null : max(0, $max + (int)round($this->ruleset->bonus($a->state, '+attacks')));
    }

    /**
     * Attacks in the window that count toward the daily caps (attack types with `counts: false` do not); for the
     * attacker, its raids on raider camps too.
     */
    private function count(string $side, int $empireId, int $since): int
    {
        $sql = $side === 'defender_id'
            ? 'SELECT attack_type, COUNT(DISTINCT ' . self::ONE_EACH . ') AS n FROM attacks WHERE defender_id = :id AND sent_at > :since GROUP BY attack_type'
            : 'SELECT attack_type, COUNT(DISTINCT ' . self::ONE_EACH . ') AS n FROM attacks WHERE attacker_id = :id AND sent_at > :since GROUP BY attack_type';
        $types = $this->ruleset->attackTypes();
        $n = 0;
        $rows = $this->db->fetchAll($sql, ['id' => $empireId, 'since' => $since]);
        if ($side === 'attacker_id') {
            $rows = [...$rows, ...$this->db->fetchAll("SELECT attack_type, COUNT(*) AS n FROM raider_battles
                WHERE empire_id = :id AND kind = 'raid' AND fought_at > :since GROUP BY attack_type", ['id' => $empireId, 'since' => $since])];
        }
        foreach ($rows as $row) {
            $n += ($types[(string)$row['attack_type']]['counts'] ?? true) ? (int)$row['n'] : 0;
        }
        return $n;
    }

    /** @return array<string,int> */
    private static function unitsOf(string $json): array
    {
        $units = json_decode($json, true);
        return is_array($units) ? array_map('intval', $units) : [];
    }
}
