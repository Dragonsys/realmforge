<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Covert ops and spells: one system (the ruleset's `ops`), recorded in `spy_ops`.
 *
 * An op costs its `turns` and its `cost` in resources, times repeat_cost for each time the caster used it in the
 * rolling day (24 hours, or one in-game day in WorldCalendar), and at most `daily` of it may be cast in that day.
 * The caster needs at least one of the op's `agent` unit.
 *
 * An op on the caster's own empire always works. An op on an enemy works when
 *
 *   (caster's agents per acre x its covert or magic modifier) / (target's agents per acre x its modifier) x roll
 *
 * reaches the op's difficulty, where agents are the units of the op's agent unit for the caster and every unit with
 * the matching role (agent for covert, mage for magic) for the target, and the roll comes from `combat.luck`. A
 * target with none of them can't stop it. A failure loses `loss` of the caster's agents (default 0.1), and with
 * chance `exposure` (default 0.5) names the caster to the target.
 *
 * Effects: reveal (a report of the target), steal (`share` of `resource` moves to the caster), destroy (`share` of
 * the target's units, buildings or resources, all of them or the listed `keys`), and modifier (`modifiers` multiply
 * in on the target for `minutes`, through empire_effects).
 *
 * Hostile ops follow the attack rules on who may be targeted (CombatService::check is not used, but the same
 * protection and round checks are). In WorldCalendar an op is a day's planned action; one on an enemy is resolved by
 * the timed task at the end of that day, with both empires locked.
 */
final class OpService
{
    /** Most ops one run resolves; the rest wait for the next run. */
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
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->ops() !== [];
    }

    /**
     * Cast an op now. Returns what happened: success, exposed, lost (agents), and the effect's result (report,
     * stolen, destroyed, until).
     * @return array<string,mixed>
     * @throws GameError plan_orders, unknown, no_target, self_target, you_protected, protected_target, too_few,
     *     op_limit, not_enough, no_turns
     */
    public function cast(int $casterId, string $op, ?int $targetId = null): array
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $def = $this->def($op);
        $result = [];
        if ($def['target'] === 'self') {
            $this->empires->change($casterId, function (Empire $c) use ($op, &$result): void {
                $this->prepare($c, $op);
                $this->turns->pay($c, (int)($this->def($op)['turns'] ?? 1));
                $result = $this->run($c, null, $op, $this->record($c, null, $op, $this->clock->now()));
            });
            return $result;
        }
        if ($targetId === null) {
            throw new GameError('no_target');
        }
        $this->empires->changeBoth($casterId, $targetId, function (Empire $c, Empire $t) use ($op, &$result): void {
            $this->checkTarget($c, $t);
            $this->prepare($c, $op);
            $this->turns->pay($c, (int)($this->def($op)['turns'] ?? 1));
            $result = $this->run($c, $t, $op, $this->record($c, $t->id, $op, $this->clock->now()));
        });
        return $result;
    }

    /**
     * WorldCalendar, inside the caster's day: an op on the caster takes effect now; one on an enemy is paid for now
     * and waits for the timed task at $at.
     * @throws GameError as cast() does
     */
    public function castPlanned(Empire $c, string $op, ?int $targetId, int $at): void
    {
        $def = $this->def($op);
        if ($def['target'] === 'self') {
            $this->prepare($c, $op);
            $this->run($c, null, $op, $this->record($c, null, $op, $at));
            return;
        }
        $t = $targetId === null ? null : $this->store->load($targetId);
        if ($t === null) {
            throw new GameError('no_target');
        }
        $this->checkTarget($c, $t);
        $this->prepare($c, $op);
        $this->record($c, $t->id, $op, $at);
    }

    /** @return array<string,mixed> the op's settings */
    public function def(string $op): array
    {
        return $this->ruleset->ops()[$op] ?? throw new GameError('unknown', ['item' => $op]);
    }

    /**
     * Resolve planned ops that are due and drop expired effects, each op in its own transaction with both empires
     * locked. One failing doesn't stop the others; the run then reports the failures.
     * @return int ops resolved
     */
    public function resolve(int $limit = self::BATCH): int
    {
        $now = $this->clock->now();
        $this->db->execute('DELETE FROM empire_effects WHERE expires_at <= :now', ['now' => $now]);
        $due = $this->db->fetchAll(
            'SELECT op_id, caster_id, target_id, op_key FROM spy_ops
             WHERE resolved_at IS NULL AND target_id IS NOT NULL AND due_at <= :now
             ORDER BY due_at, op_id LIMIT ' . max(1, min(1000, $limit)),
            ['now' => $now]
        );
        $done = 0;
        $failed = [];
        foreach ($due as $row) {
            try {
                $this->empires->changeBoth((int)$row['caster_id'], (int)$row['target_id'],
                    function (Empire $c, Empire $t) use ($row): void {
                        $state = $this->db->fetchValue('SELECT resolved_at FROM spy_ops WHERE op_id = :id FOR UPDATE',
                            ['id' => $row['op_id']]);
                        if ($state === null) {
                            $this->run($c, $t, (string)$row['op_key'], (int)$row['op_id']);
                        }
                    });
                $done++;
            } catch (\Throwable $ex) {
                $failed[] = "op {$row['op_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('resolved ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    /**
     * The chance-free part of success: the caster's strength over the target's (INF when the target has no agents).
     */
    public function ratio(EmpireState $caster, EmpireState $target, string $op, int $lentAgents = 0): float
    {
        $def = $this->def($op);
        $family = (string)$def['family'];
        $role = $family === 'magic' ? 'mage' : 'agent';
        $mine = ($caster->units[$def['agent']] ?? 0) / max(1, $caster->totalLand()) * $this->ruleset->modifier($caster, $family);
        $theirs = 0;
        foreach ($target->units as $unit => $count) {
            if (($this->ruleset->units()[$unit]['role'] ?? 'military') === $role) {
                $theirs += $count;
            }
        }
        $theirs = ($theirs + $lentAgents) / max(1, $target->totalLand()) * $this->ruleset->modifier($target, $family);
        return $theirs > 0 ? $mine / $theirs : INF;
    }

    /**
     * Agents (or mages, for magic) that the target's partners lend against hostile ops through treaties with covert:
     * each one's share of them, rounded down. Read without locks; the partners don't change.
     */
    private function lentAgents(Empire $t, string $op, int $casterId): int
    {
        $role = $this->def($op)['family'] === 'magic' ? 'mage' : 'agent';
        $total = 0;
        foreach ($this->diplomacy?->helpers($t->id, 'covert') ?? [] as $id => $share) {
            $ally = $id === $casterId ? null : $this->store->load($id);
            foreach ($ally?->state->units ?? [] as $unit => $count) {
                if (($this->ruleset->units()[$unit]['role'] ?? 'military') === $role) {
                    $total += (int)floor($count * $share);
                }
            }
        }
        return $total;
    }

    /**
     * May $c use an op on $t? The same check for every op aimed at another empire.
     * @throws GameError self_target, no_target, you_protected, protected_target, treaty_peace, allied
     */
    public function checkTarget(Empire $c, Empire $t): void
    {
        if ($c->id === $t->id) {
            throw new GameError('self_target');
        }
        if ($c->roundId !== $t->roundId) {
            throw new GameError('no_target');
        }
        if ($this->protection->active($c)) {
            throw new GameError('you_protected');
        }
        if ($this->protection->active($t)) {
            throw new GameError('protected_target', ['name' => $t->name]);
        }
        $this->diplomacy?->checkHostile($c, $t, false);
    }

    /**
     * The caster's side: agents on hand, the op's daily cap and the cap on all ops (op_limits), and the cost (paid
     * here).
     * @throws GameError too_few, op_limit, ops_limit, not_enough
     */
    private function prepare(Empire $c, string $op): void
    {
        $def = $this->def($op);
        $agent = (string)$def['agent'];
        if (($c->state->units[$agent] ?? 0) < 1) {
            throw new GameError('no_agent', ['unit' => $agent, 'op' => $op]);
        }
        $used = (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM spy_ops WHERE caster_id = :c AND op_key = :op AND cast_at > :since',
            ['c' => $c->id, 'op' => $op, 'since' => $this->clock->now() - $this->window()]
        );
        if (isset($def['daily']) && $used >= $def['daily']) {
            throw new GameError('op_limit', ['op' => $op, 'max' => $def['daily']]);
        }
        $max = $this->maxOps($c);
        $exempt = $this->ruleset->opLimits()['exempt'] ?? [];
        if ($max !== null && !in_array($op, $exempt, true)) {
            $all = 0;
            foreach ($this->db->fetchAll(
                'SELECT op_key, COUNT(*) AS n FROM spy_ops WHERE caster_id = :c AND cast_at > :since GROUP BY op_key',
                ['c' => $c->id, 'since' => $this->clock->now() - $this->window()]
            ) as $row) {
                $all += in_array((string)$row['op_key'], $exempt, true) ? 0 : (int)$row['n'];
            }
            if ($all >= $max) {
                throw new GameError('ops_limit', ['max' => $max]);
            }
        }
        $factor = (float)($def['repeat_cost'] ?? 1) ** $used;
        $resources = $c->state->resources;
        foreach ($def['cost'] ?? [] as $resource => $amount) {
            $need = (int)ceil($amount * $factor);
            $have = $resources[$resource] ?? 0;
            if ($have < $need) {
                throw new GameError('not_enough', ['resource' => $resource, 'need' => $need, 'have' => $have]);
            }
            $resources[$resource] = $have - $need;
        }
        $c->state = $c->state->with(['resources' => $resources]);
    }

    /** The empire's own daily cap on ops across all of them: op_limits.per_day plus its +ops bonus (null: none). */
    public function maxOps(Empire $c): ?int
    {
        $limits = $this->ruleset->opLimits();
        return $limits === null ? null : max(0, $limits['per_day'] + (int)round($this->ruleset->bonus($c->state, '+ops')));
    }

    private function window(): int
    {
        return $this->ruleset->turnModel() === TurnModel::WorldCalendar
            ? (int)$this->ruleset->pace()['day_minutes'] * 60 : 86400;
    }

    private function record(Empire $c, ?int $targetId, string $op, int $at): int
    {
        $this->db->execute(
            'INSERT INTO spy_ops (round_id, caster_id, target_id, op_key, cast_at, due_at)
             VALUES (:round, :caster, :target, :op, :cast, :due)',
            ['round' => $c->roundId, 'caster' => $c->id, 'target' => $targetId, 'op' => $op,
                'cast' => $this->clock->now(), 'due' => $at]
        );
        return $this->db->lastInsertId();
    }

    /**
     * Roll for success and apply the op. $t null is an op on the caster.
     * @return array<string,mixed>
     */
    private function run(Empire $c, ?Empire $t, string $op, int $opId): array
    {
        $def = $this->def($op);
        $target = $t ?? $c;
        $success = true;
        if ($t !== null) {
            $luck = $this->ruleset->combat()['luck'];
            $success = $this->ratio($c->state, $t->state, $op, $this->lentAgents($t, $op, $c->id))
                * $this->random->between($luck[0], $luck[1]) >= $def['difficulty'];
        }
        $result = ['op' => $op, 'success' => $success, 'exposed' => false, 'lost' => 0];
        if ($success) {
            $result += $this->apply($c, $target, $op);
        } else {
            $agent = (string)$def['agent'];
            $units = $c->state->units;
            $lost = min($units[$agent] ?? 0, (int)round(($units[$agent] ?? 0) * (float)($def['loss'] ?? 0.1)));
            $units[$agent] = ($units[$agent] ?? 0) - $lost;
            $c->state = $c->state->with(['units' => $units]);
            $result['lost'] = $lost;
            $result['exposed'] = $this->random->between(0, 1) < (float)($def['exposure'] ?? 0.5);
        }
        $this->db->execute(
            'UPDATE spy_ops SET resolved_at = :now, success = :ok, exposed = :exposed, result = :result WHERE op_id = :id',
            ['now' => $this->clock->now(), 'ok' => $success ? 1 : 0, 'exposed' => $result['exposed'] ? 1 : 0,
                'result' => (string)json_encode($result, JSON_THROW_ON_ERROR), 'id' => $opId]
        );
        $this->news->post($c->roundId, $c->id, 'op_result',
            ['op' => $op, 'target' => $target->name, 'success' => (int)$success, 'lost' => $result['lost']], false, $c->name);
        if ($t !== null && $success && $def['effect'] !== 'reveal') {
            $this->news->post($t->roundId, $t->id, 'op_hit', ['op' => $op], false, $t->name);
        }
        if ($t !== null && $result['exposed']) {
            $this->news->post($t->roundId, $t->id, 'op_caught', ['op' => $op, 'caster' => $c->name], false, $t->name);
        }
        return $result;
    }

    /** @return array<string,mixed> what the effect did */
    private function apply(Empire $c, Empire $t, string $op): array
    {
        $def = $this->def($op);
        $share = (float)($def['share'] ?? 0);
        switch ($def['effect']) {
            case 'reveal':
                $s = $t->state;
                return ['report' => ['name' => $t->name, 'score' => $t->score, 'population' => $s->population,
                    'resources' => $s->resources, 'land' => $s->land, 'buildings' => $s->buildings, 'units' => $s->units]];
            case 'steal':
                $resource = (string)$def['resource'];
                $n = (int)floor($t->state->resource($resource) * $share);
                $t->state = $t->state->with(['resources' => [$resource => $t->state->resource($resource) - $n] + $t->state->resources]);
                $c->state = $c->state->with(['resources' => [$resource => $c->state->resource($resource) + $n] + $c->state->resources]);
                return ['stolen' => [$resource => $n]];
            case 'destroy':
                $field = (string)$def['destroys'];
                $items = $t->state->{$field};
                $destroyed = [];
                foreach ($def['keys'] ?? array_keys($items) as $key) {
                    $n = (int)floor(($items[$key] ?? 0) * $share);
                    if ($n > 0) {
                        $items[$key] -= $n;
                        $destroyed[$key] = $n;
                    }
                }
                $t->state = $t->state->with([$field => $items]);
                return ['destroyed' => $destroyed];
            default: // modifier
                $until = $this->clock->now() + (int)$def['minutes'] * 60;
                $effects = $t->state->effects;
                foreach ($def['modifiers'] as $name => $value) {
                    $this->db->execute(
                        'INSERT INTO empire_effects (empire_id, modifier, value, source, expires_at)
                         VALUES (:e, :m, :v, :s, :until)',
                        ['e' => $t->id, 'm' => $name, 'v' => $value, 's' => $op, 'until' => $until]
                    );
                    $effects[$name] = ($effects[$name] ?? 1.0) * $value;
                }
                $t->state = $t->state->with(['effects' => $effects]);
                return ['until' => $until];
        }
    }
}
