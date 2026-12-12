<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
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
 * After the battle the ruleset's battleOutcome() says what the attack does. ConfigRuleset's: on a win the attack type's
 * `takes` applies, `share` of it (after repeats): land (acres of each type move to the attacker), people (move to the
 * attacker), resources (each moves to the attacker) or buildings (destroyed). A ruleset can override it to destroy
 * rather than take, or to set timed effects on either side (stored in empire_effects, source "attack:<type>").
 */
final class CombatService
{
    /** Most attacks one run resolves; the rest wait for the next run. */
    public const BATCH = 200;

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
     * @return array<string,mixed>|null
     * @throws GameError plan_orders, unknown, bad_count, wrong_unit, too_few, no_turns, self_target, no_target,
     *     you_protected, protected_target, out_of_range, attack_limit, target_limit
     */
    public function attack(int $attackerId, int $targetId, string $type, array $units): ?array
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $units = $this->checkUnits($type, $units);
        $cost = $this->cost($type);
        if ($this->travelMinutes($type) > 0) {
            $this->empires->change($attackerId, function (Empire $a) use ($targetId, $type, $units, $cost): void {
                $this->check($a, $this->target($targetId));
                $this->turns->pay($a, $cost);
                $this->dispatch($a, $type, $units, $targetId, $this->clock->now());
            });
            return null;
        }
        if ($attackerId === $targetId) {
            throw new GameError('self_target');
        }
        $report = null;
        $this->withDefenders($attackerId, $targetId,
            function (Empire $a, Empire $d, array $helpers) use ($type, $units, $cost, &$report): void {
                $this->check($a, $d);
                $this->turns->pay($a, $cost);
                $id = $this->dispatch($a, $type, $units, $d->id, $this->clock->now());
                $report = $this->fight($a, $d, $id, $helpers);
            });
        return $report;
    }

    /**
     * Check an attack type and the units for it.
     * @param array<string,mixed> $units
     * @return array<string,int> the units, without the empty ones
     * @throws GameError unknown, bad_count, wrong_unit, no_units
     */
    public function checkUnits(string $type, array $units): array
    {
        $def = $this->ruleset->attackTypes()[$type] ?? throw new GameError('unknown', ['item' => $type]);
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
     * May $a attack $d now? Reads the caps from `attacks`.
     * @throws GameError self_target, no_target, you_protected, protected_target, treaty_peace, allied, no_war,
     *     out_of_range, attack_limit, target_limit
     */
    public function check(Empire $a, Empire $d): void
    {
        if ($a->id === $d->id) {
            throw new GameError('self_target');
        }
        if ($a->roundId !== $d->roundId) {
            throw new GameError('no_target');
        }
        if ($this->protection->active($a)) {
            throw new GameError('you_protected');
        }
        if ($this->protection->active($d)) {
            throw new GameError('protected_target', ['name' => $d->name]);
        }
        $war = $this->diplomacy?->checkHostile($a, $d, true) ?? false;
        $combat = $this->ruleset->combat();
        $min = (int)ceil($a->score * $combat['min_score_ratio']);
        if (!$war && $d->score < $min) {
            throw new GameError('out_of_range', ['name' => $d->name, 'score' => $d->score, 'min' => $min,
                'share' => (int)round($combat['min_score_ratio'] * 100)]);
        }
        $since = $this->clock->now() - $this->window();
        $max = $this->maxAttacks($a);
        if ($max !== null && $this->count('attacker_id', $a->id, $since) >= $max) {
            throw new GameError('attack_limit', ['max' => $max]);
        }
        if ($combat['max_hits'] !== null && $this->count('defender_id', $d->id, $since) >= $combat['max_hits']) {
            throw new GameError('target_limit', ['name' => $d->name, 'max' => $combat['max_hits']]);
        }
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
        $minutes = $this->travelMinutes($type);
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
        $this->check($a, $this->target($targetId));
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
     * Fight the attacks that have arrived, oldest first, up to $limit, each in its own transaction with both empires
     * locked. One failing doesn't stop the others; the run then reports the failures.
     * @return int attacks fought
     */
    public function resolve(int $limit = self::BATCH): int
    {
        $due = $this->db->fetchAll(
            'SELECT attack_id, attacker_id, defender_id FROM attacks WHERE resolved_at IS NULL AND arrives_at <= :now
             ORDER BY arrives_at, attack_id LIMIT ' . max(1, min(1000, $limit)),
            ['now' => $this->clock->now()]
        );
        $done = 0;
        $failed = [];
        foreach ($due as $row) {
            try {
                $this->withDefenders((int)$row['attacker_id'], (int)$row['defender_id'],
                    fn(Empire $a, Empire $d, array $helpers) => $this->fight($a, $d, (int)$row['attack_id'], $helpers));
                $done++;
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
     * one transaction (EmpireService::changeAll locks them lowest id first).
     * @param callable(Empire, Empire, array<int,array{Empire,float}>): mixed $change gets the helpers as id => [empire, share]
     */
    private function withDefenders(int $attackerId, int $defenderId, callable $change): void
    {
        $shares = $this->diplomacy?->helpers($defenderId, 'defend') ?? [];
        unset($shares[$attackerId]);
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
     * Military units a helper lends: its share of each, rounded down.
     * @return array<string,int>
     */
    private function lent(Empire $helper, float $share): array
    {
        $out = [];
        foreach ($helper->state->units as $unit => $count) {
            if (($this->ruleset->units()[$unit]['role'] ?? 'military') === 'military' && (int)floor($count * $share) > 0) {
                $out[$unit] = (int)floor($count * $share);
            }
        }
        return $out;
    }

    /**
     * Inside a change of the empires: fight a recorded attack, bring the survivors home and apply the result.
     * Helpers' lent units fight beside the defender's and share its losses in proportion.
     * @param array<int,array{Empire,float}> $helpers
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
        $lent = [];
        $defending = $d->state->units;
        foreach ($helpers as $id => [$helper, $share]) {
            $lent[$id] = $this->lent($helper, $share);
            foreach ($lent[$id] as $unit => $count) {
                $defending[$unit] = ($defending[$unit] ?? 0) + $count;
            }
        }
        $battle = (new Battle($this->ruleset, $this->random))->fight($a->state, $sent, $d->state->with(['units' => $defending]), $type);
        $ownLosses = $battle['defender_losses'];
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
                ['ally' => $d->name, 'attacker' => $a->name, 'lost' => $lost], false, $helper->name);
        }

        $home = $a->state->units;
        foreach ($sent as $unit => $count) {
            $home[$unit] = ($home[$unit] ?? 0) + $count - ($battle['attacker_losses'][$unit] ?? 0);
        }
        $a->state = $a->state->with(['units' => $home]);
        $defUnits = $d->state->units;
        foreach ($ownLosses as $unit => $dead) {
            $defUnits[$unit] = max(0, ($defUnits[$unit] ?? 0) - $dead);
        }
        $d->state = $d->state->with(['units' => $defUnits]);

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
        $effects = [];
        foreach ($out['effects'] as $e) {
            $target = match ($e['side']) {
                'attacker' => $a,
                'defender' => $d,
                default => throw new \LogicException("A battle effect's side must be attacker or defender, not '{$e['side']}'"),
            };
            if ($e['minutes'] < 1) {
                throw new \LogicException('A battle effect must last at least one minute');
            }
            $until = $now + $e['minutes'] * 60;
            $this->db->execute(
                'INSERT INTO empire_effects (empire_id, modifier, value, source, expires_at) VALUES (:e, :m, :v, :s, :until)',
                ['e' => $target->id, 'm' => $e['modifier'], 'v' => $e['value'], 's' => "attack:$type", 'until' => $until]
            );
            $live = $target->state->effects;
            $live[$e['modifier']] = ($live[$e['modifier']] ?? 1.0) * $e['value'];
            $target->state = $target->state->with(['effects' => $live]);
            $effects[] = ['side' => $e['side'], 'modifier' => $e['modifier'], 'value' => $e['value'], 'until' => $until];
        }
        return [$out['gains'], $out['destroyed'], $effects];
    }

    private function cost(string $type): int
    {
        return (int)($this->ruleset->attackTypes()[$type]['turns'] ?? $this->ruleset->combat()['turns']);
    }

    private function travelMinutes(string $type): int
    {
        return (int)($this->ruleset->attackTypes()[$type]['travel_minutes'] ?? 0);
    }

    /** @throws GameError no_target */
    private function target(int $id): Empire
    {
        return $this->store->load($id) ?? throw new GameError('no_target');
    }

    /** The empire's own daily cap on attacks sent: combat.max_attacks plus its +attacks bonus (null: no cap). */
    public function maxAttacks(Empire $a): ?int
    {
        $max = $this->ruleset->combat()['max_attacks'];
        return $max === null ? null : max(0, $max + (int)round($this->ruleset->bonus($a->state, '+attacks')));
    }

    private function count(string $side, int $empireId, int $since): int
    {
        $sql = $side === 'defender_id'
            ? 'SELECT COUNT(*) FROM attacks WHERE defender_id = :id AND sent_at > :since'
            : 'SELECT COUNT(*) FROM attacks WHERE attacker_id = :id AND sent_at > :since';
        return (int)$this->db->fetchValue($sql, ['id' => $empireId, 'since' => $since]);
    }

    /** @return array<string,int> */
    private static function unitsOf(string $json): array
    {
        $units = json_decode($json, true);
        return is_array($units) ? array_map('intval', $units) : [];
    }
}
