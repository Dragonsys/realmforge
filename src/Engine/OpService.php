<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\NewsService;
use RealmForge\Core\Random;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Covert ops and spells: one system (the ruleset's `ops`), recorded in `spy_ops`.
 *
 * An op costs its `turns` and its `cost` in resources (and population), times repeat_cost for each time the caster
 * used it in the rolling day (24 hours, or one in-game day in WorldCalendar); at most `daily` of it may be cast in
 * that day, and `daily_per_target` on any one empire. The caster needs at least one of the op's `agent`, a unit or a
 * job. An op in a `group` (a spell book) needs that group learned, one with a `tier` needs the empire's op tier, and
 * the ruleset's mayCast() must agree.
 *
 * An op on the caster's own empire always works. On an enemy, the ruleset's opChance() gives the chance from
 *
 *   ratio = (caster's agents per acre x its covert or magic modifier x its <family>.<group> modifier)
 *         / (target's agents per acre x its covert or magic modifier x its <family>_defence modifier)
 *
 * where agents are the op's agent for the caster and, for the target, every unit with the matching role (agent for
 * covert, mage for magic) plus its workers in the agent's job. A target with none can't stop it. By default the op
 * works when ratio x a roll on `combat.luck` reaches the op's difficulty. A failure loses `loss` of the caster's
 * agents (default 0.1) and may name the caster to the target. chance() shows the chance beforehand in BANDS steps.
 *
 * Effects: reveal (a report of the target, or its `treaties`), steal (`share` of a resource, the population or the
 * workers moves to the caster), destroy (`share` of the target's units, buildings, resources, workers or
 * population), modifier (`modifiers` multiply in on the target for `minutes`), grant (the caster gains `gives`),
 * dispel (the target's timed effects from enemies end), meter (the target's `meters` move) and unrest (the target's
 * unrest moves `steps` levels). Then the ruleset's opOutcome() may change both sides.
 *
 * An op with `delay_minutes` on an enemy is paid for now and works when the timed task reaches it. An op with
 * `in_protection` may be cast while the caster is under protection.
 *
 * On a map (the ruleset's `map.rules`, docs/RULESETS.md#map-rules) an op on an enemy must be within reach of the caster's place
 * (checkReach(): `out_of_reach`, nothing spent), and the map's travel time per step is added to the op's `delay_minutes`, so
 * a far target is reached later (and an op that had no delay may now have one). An empire with no place is not limited.
 *
 * Hostile ops follow the attack rules on who may be targeted (CombatService::check is not used, but the same
 * protection and round checks are). In WorldCalendar an op is a day's planned action; one on an enemy is resolved by
 * the timed task at the end of that day, with both empires locked.
 */
final class OpService
{
    private ?GameMap $map = null;

    /** Whether people may cast ops on computer players; set by Game. */
    public ?ComputerTargets $computers = null;

    /** Most ops one run resolves; the rest wait for the next run. */
    public const BATCH = 200;

    /** The steps chance() shows a chance in: 0 (hopeless) to BANDS - 1 (all but sure). */
    public const BANDS = 8;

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

    /** The ruleset's map, when it has one: reach and travel time follow its rules. */
    public function useMap(?GameMap $map): void
    {
        $this->map = $map;
    }

    /**
     * May $c reach $t with an op by the map's rules (any op when $op is null)? Separate from checkTarget(), which the War page also
     * asks with a different op in mind.
     * @throws GameError out_of_reach
     */
    public function checkReach(Empire $c, Empire $t, ?string $op = null): void
    {
        $this->map?->checkReach($c->roundId, 'op', $op, 'empire', $c->id, 'empire', $t->id);
    }

    /** The minutes an op on $t is delayed: its own `delay_minutes` and the map's travel time. */
    private function delay(Empire $c, Empire $t, string $op): int
    {
        return (int)($this->def($op)['delay_minutes'] ?? 0)
            + ($this->map?->travelMinutes($c->roundId, 'op', $op, 'empire', $c->id, 'empire', $t->id) ?? 0);
    }

    public function enabled(): bool
    {
        return $this->ruleset->ops() !== [];
    }

    /**
     * Cast an op now. Returns what happened: success, exposed, lost (agents), and the effect's result (report,
     * treaties, stolen, destroyed, until, granted, dispelled, meters, unrest), or queued and due_at for a delayed op.
     * @param ?int $charged set to the turns the op cost (a range is rolled once, when it is paid)
     * @return array<string,mixed>
     * @throws GameError plan_orders, unknown, raiders_op, no_target, self_target, you_protected, protected_target, out_of_reach,
     *     no_agent, not_learned, tier_locked, cannot_cast, op_limit, op_target_limit, ops_limit, not_enough, no_turns
     */
    public function cast(int $casterId, string $op, ?int $targetId = null, ?int &$charged = null): array
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $def = $this->def($op);
        if ($def['target'] === 'raiders') {
            throw new GameError('raiders_op', ['op' => $op]);
        }
        $result = [];
        if ($def['target'] === 'self') {
            $this->empires->change($casterId, function (Empire $c) use ($op, &$result, &$charged): void {
                $this->prepare($c, $op, null);
                $charged = $this->turns->charge($c, self::cost($this->def($op)));
                $result = $this->run($c, null, $op, $this->record($c, null, $op, $this->clock->now()));
            });
            return $result;
        }
        if ($targetId === null) {
            throw new GameError('no_target');
        }
        $this->empires->changeBoth($casterId, $targetId, function (Empire $c, Empire $t) use ($op, &$result, &$charged): void {
            $this->checkTarget($c, $t, $op);
            $this->checkReach($c, $t, $op);
            $this->prepare($c, $op, $t->id);
            $charged = $this->turns->charge($c, self::cost($this->def($op)));
            $delay = $this->delay($c, $t, $op);
            if ($delay > 0) {
                $at = $this->clock->now() + $delay * 60;
                $this->record($c, $t->id, $op, $at);
                $result = ['op' => $op, 'queued' => true, 'due_at' => $at];
                return;
            }
            $result = $this->run($c, $t, $op, $this->record($c, $t->id, $op, $this->clock->now()));
        });
        return $result;
    }

    /**
     * Inside the caster's change: scout a raider camp with an op that targets raiders (RaiderService). Camps have no
     * agents, so it always works; the op's agent, caps, cost and turns apply as for any op, and so does protection
     * (unless the op has `in_protection`).
     * @param string $camp the camp's name, for the news
     * @param callable(): array<string,mixed> $report what the scouts see
     * @param ?int $charged set to the turns the op cost (a range is rolled once, when it is paid)
     * @param-out int $charged
     * @return array{op:string, success:bool, exposed:bool, lost:int, camp:array<string,mixed>}
     * @throws GameError plan_orders, unknown, not_raiders, you_protected, and as prepare() and TurnService::pay() do
     */
    public function scoutCamp(Empire $c, string $op, string $camp, callable $report, ?int &$charged = null): array
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $def = $this->def($op);
        if (($def['target'] ?? null) !== 'raiders') {
            throw new GameError('not_raiders', ['op' => $op]);
        }
        if ($this->protection->shields($c, 'ops') && !($def['in_protection'] ?? false)) {
            throw new GameError('you_protected');
        }
        $this->prepare($c, $op, null);
        $charged = $this->turns->charge($c, self::cost($def));
        $id = $this->record($c, null, $op, $this->clock->now());
        $result = ['op' => $op, 'success' => true, 'exposed' => false, 'lost' => 0, 'camp' => $report()];
        $this->db->execute(
            'UPDATE spy_ops SET resolved_at = :now, success = 1, exposed = 0, result = :result WHERE op_id = :id',
            ['now' => $this->clock->now(), 'result' => (string)json_encode($result, JSON_THROW_ON_ERROR), 'id' => $id]
        );
        $this->news->post($c->roundId, $c->id, 'op_result', ['op' => $op, 'target' => $camp, 'success' => 1, 'lost' => 0], false, $c->name);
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
            $this->prepare($c, $op, null);
            $this->run($c, null, $op, $this->record($c, null, $op, $at));
            return;
        }
        $t = $targetId === null ? null : $this->store->load($targetId);
        if ($t === null) {
            throw new GameError('no_target');
        }
        $this->checkTarget($c, $t, $op);
        $this->checkReach($c, $t, $op);
        $this->prepare($c, $op, $t->id);
        $this->record($c, $t->id, $op, $at + $this->delay($c, $t, $op) * 60);
    }

    /** @return array<string,mixed> the op's settings */
    public function def(string $op): array
    {
        return $this->ruleset->ops()[$op] ?? throw new GameError('unknown', ['item' => $op]);
    }

    /**
     * What an op costs in turns: its `turns` (1 without), a whole number or [low, high], rolled when it is paid.
     * @param array<string,mixed> $def the op's settings
     * @return int|array{0:int, 1:int}
     */
    public static function cost(array $def): int|array
    {
        $turns = $def['turns'] ?? 1;
        return is_array($turns) ? [(int)$turns[0], (int)$turns[1]] : (int)$turns;
    }

    /**
     * Why the empire may not cast the op at all (its group not learned, its tier not reached, the ruleset's
     * mayCast()), or null when it may.
     */
    public function whyNot(EmpireState $s, string $op): ?GameError
    {
        $def = $this->def($op);
        if (isset($def['group']) && !in_array($def['group'], $s->opGroups, true)) {
            return new GameError('not_learned', ['op' => $op, 'group' => $def['group']]);
        }
        if ((int)($def['tier'] ?? 0) > $s->opTier) {
            return new GameError('tier_locked', ['op' => $op, 'tier' => (int)$def['tier']]);
        }
        return $this->ruleset->mayCast($s, $op) ? null : new GameError('cannot_cast', ['op' => $op]);
    }

    /**
     * The chance an op on the target would work now, in BANDS steps (band 0 to BANDS - 1), from the caster's view:
     * the same ratio and opChance() as casting, with no dice and nothing paid.
     * @return array{op:string, target:string, band:int}
     * @throws GameError unknown, no_target, self_target, you_protected, protected_target, treaty_peace, allied, out_of_reach
     */
    public function chance(int $casterId, string $op, int $targetId): array
    {
        $def = $this->def($op);
        $c = $this->store->load($casterId) ?? throw new GameError('no_empire');
        $t = $this->store->load($targetId) ?? throw new GameError('no_target');
        if ($def['target'] === 'raiders') {
            throw new GameError('raiders_op', ['op' => $op]);
        }
        if ($def['target'] === 'self') {
            return ['op' => $op, 'target' => $c->name, 'band' => self::BANDS - 1];
        }
        $this->checkTarget($c, $t, $op);
        $this->checkReach($c, $t, $op);
        $ratio = $this->ratio($c->state, $t->state, $op, $this->lentAgents($t, $op, $c->id));
        $chance = $this->ruleset->opChance($op, $ratio, $c->state, $t->state)['chance'];
        return ['op' => $op, 'target' => $t->name, 'band' => max(0, min(self::BANDS - 1, (int)floor($chance * self::BANDS)))];
    }

    /**
     * Learn an op group (a spell book) for good.
     * @throws GameError unknown, already_learned, not_for_race, books_full
     */
    public function learn(int $empireId, string $group): Empire
    {
        $def = $this->ruleset->opGroups()['groups'][$group] ?? throw new GameError('unknown', ['item' => $group]);
        return $this->empires->change($empireId, function (Empire $e) use ($group, $def): void {
            $s = $e->state;
            if (in_array($group, $s->opGroups, true)) {
                throw new GameError('already_learned', ['group' => $group]);
            }
            if ($def['races'] !== [] && !in_array($s->race, $def['races'], true)) {
                throw new GameError('not_for_race', ['group' => $group]);
            }
            $max = $this->maxGroups($e);
            if (count($s->opGroups) >= $max) {
                throw new GameError('books_full', ['max' => $max]);
            }
            $e->state = $s->with(['opGroups' => [...$s->opGroups, $group]]);
        });
    }

    /** How many op groups the empire may learn: op_groups.max plus its +books bonus (0 without op groups). */
    public function maxGroups(Empire $e): int
    {
        $groups = $this->ruleset->opGroups();
        return $groups === null ? 0 : max(0, $groups['max'] + (int)round($this->ruleset->bonus($e->state, '+books')));
    }

    /** An op that may be cast under protection, if there is one (for listing targets to a protected empire). */
    public function inProtection(): ?string
    {
        foreach ($this->ruleset->ops() as $k => $def) {
            if (($def['in_protection'] ?? false) && $def['target'] === 'enemy') {
                return (string)$k;
            }
        }
        return null;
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
        // ops aimed at an empire that has fallen since they were cast come to nothing
        $this->db->execute("DELETE FROM spy_ops WHERE resolved_at IS NULL AND target_id IN
            (SELECT empire_id FROM empires WHERE status <> 'active')");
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
            } catch (GameError $err) {
                if (!in_array($err->key, ['target_out', 'empire_out'], true)) {
                    $failed[] = "op {$row['op_id']}: {$err->getMessage()}";
                } // else an empire fell since the list was read: the next run drops the op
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
        $group = isset($def['group']) ? $this->ruleset->modifier($caster, "$family.{$def['group']}") : 1.0;
        $mine = $this->agents($caster, (string)$def['agent']) / max(1, $caster->totalLand())
            * $this->ruleset->modifier($caster, $family) * $group;
        $theirs = ($this->defenders($target, $op) + $lentAgents) / max(1, $target->totalLand())
            * $this->ruleset->modifier($target, $family) * $this->ruleset->modifier($target, "{$family}_defence");
        return $theirs > 0 ? $mine / $theirs : INF;
    }

    /** The caster's agents for an op: its units of the agent unit, or its workers in the agent job. */
    private function agents(EmpireState $s, string $agent): int
    {
        return isset($this->ruleset->units()[$agent]) ? ($s->units[$agent] ?? 0) : ($s->workers[$agent] ?? 0);
    }

    /**
     * Who stands against an op: every unit with the op's role (agent for covert, mage for magic), and the workers in
     * the op's agent job; each count times $share, rounded down (for a partner's share).
     */
    private function defenders(EmpireState $s, string $op, float $share = 1.0): int
    {
        $def = $this->def($op);
        $role = $def['family'] === 'magic' ? 'mage' : 'agent';
        $total = 0;
        foreach ($s->units as $unit => $count) {
            if (($this->ruleset->units()[$unit]['role'] ?? 'military') === $role) {
                $total += (int)floor($count * $share);
            }
        }
        if (!isset($this->ruleset->units()[$def['agent']])) {
            $total += (int)floor(($s->workers[$def['agent']] ?? 0) * $share);
        }
        return $total;
    }

    /**
     * Agents (or mages, for magic) that the target's partners lend against hostile ops through treaties with covert:
     * each one's share of them, rounded down; none from a partner whose treaty with the caster has `blocks_defend`.
     * Read without locks; the partners don't change.
     */
    private function lentAgents(Empire $t, string $op, int $casterId): int
    {
        $total = 0;
        foreach ($this->diplomacy?->helpers($t->id, 'covert', $casterId) ?? [] as $id => $share) {
            $ally = is_array($share) ? null : $this->store->load($id);
            if ($ally !== null) {
                $total += $this->defenders($ally->state, $op, $share);
            }
        }
        return $total;
    }

    /**
     * May $c use an op on $t? The same check for every op aimed at another empire; with $op, one that may be cast
     * under protection is allowed while $c is protected.
     * @throws GameError self_target, no_target, empire_out, target_out, you_protected, protected_target, treaty_peace,
     *     allied
     */
    public function checkTarget(Empire $c, Empire $t, ?string $op = null): void
    {
        if ($c->id === $t->id) {
            throw new GameError('self_target');
        }
        if ($c->roundId !== $t->roundId) {
            throw new GameError('no_target');
        }
        if (!$c->inPlay()) {
            throw new GameError('empire_out', ['name' => $c->name]);
        }
        if (!$t->inPlay()) {
            throw new GameError('target_out', ['name' => $t->name]);
        }
        $this->computers?->check($c, $t);
        if ($this->protection->shields($c, 'ops') && !($op !== null && ($this->def($op)['in_protection'] ?? false))) {
            throw new GameError('you_protected');
        }
        if ($this->protection->shields($t, 'ops')) {
            throw new GameError('protected_target', ['name' => $t->name]);
        }
        $this->diplomacy?->checkHostile($c, $t, false);
    }

    /**
     * The caster's side: agents on hand, group, tier and mayCast(), the op's daily caps (overall and on this target)
     * and the cap on all ops (op_limits), and the cost (paid here).
     * @throws GameError no_agent, not_learned, tier_locked, cannot_cast, op_limit, op_target_limit, ops_limit, not_enough
     */
    private function prepare(Empire $c, string $op, ?int $targetId): void
    {
        $def = $this->def($op);
        $agent = (string)$def['agent'];
        if ($this->agents($c->state, $agent) < 1) {
            throw new GameError('no_agent', ['unit' => $agent, 'op' => $op]);
        }
        $why = $this->whyNot($c->state, $op);
        if ($why !== null) {
            throw $why;
        }
        $used = (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM spy_ops WHERE caster_id = :c AND op_key = :op AND cast_at > :since',
            ['c' => $c->id, 'op' => $op, 'since' => $this->clock->now() - $this->window()]
        );
        if (isset($def['daily']) && $used >= $def['daily']) {
            throw new GameError('op_limit', ['op' => $op, 'max' => $def['daily']]);
        }
        if ($targetId !== null && isset($def['daily_per_target'])) {
            $onTarget = (int)$this->db->fetchValue(
                'SELECT COUNT(*) FROM spy_ops WHERE caster_id = :c AND op_key = :op AND target_id = :t AND cast_at > :since',
                ['c' => $c->id, 'op' => $op, 't' => $targetId, 'since' => $this->clock->now() - $this->window()]
            );
            if ($onTarget >= $def['daily_per_target']) {
                throw new GameError('op_target_limit', ['op' => $op, 'max' => $def['daily_per_target']]);
            }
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
        $resources['population'] = $c->state->population;
        foreach ($def['cost'] ?? [] as $resource => $amount) {
            $need = (int)ceil($amount * $factor);
            $have = $resources[$resource] ?? 0;
            if ($have < $need) {
                throw new GameError('not_enough', ['resource' => $resource, 'need' => $need, 'have' => $have]);
            }
            $resources[$resource] = $have - $need;
        }
        $population = $resources['population'];
        unset($resources['population']);
        $c->state = $c->state->with(['resources' => $resources, 'population' => $population]);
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
     * Roll for success and apply the op, then the ruleset's opOutcome(). $t null is an op on the caster.
     * @return array<string,mixed>
     */
    private function run(Empire $c, ?Empire $t, string $op, int $opId): array
    {
        $def = $this->def($op);
        $target = $t ?? $c;
        $success = true;
        $ratio = INF;
        $exposure = 0.0;
        if ($t !== null) {
            $ratio = $this->ratio($c->state, $t->state, $op, $this->lentAgents($t, $op, $c->id));
            $odds = $this->ruleset->opChance($op, $ratio, $c->state, $t->state);
            $success = $this->roll((float)$odds['chance']);
            $exposure = (float)$odds['exposure'];
        }
        $result = ['op' => $op, 'success' => $success, 'exposed' => false, 'lost' => 0];
        if ($success) {
            $result += $this->apply($c, $target, $op);
        } else {
            $agent = (string)$def['agent'];
            $field = isset($this->ruleset->units()[$agent]) ? 'units' : 'workers';
            $items = $c->state->{$field};
            $lost = min($items[$agent] ?? 0, (int)round(($items[$agent] ?? 0) * (float)($def['loss'] ?? 0.1)));
            $items[$agent] = ($items[$agent] ?? 0) - $lost;
            $c->state = $c->state->with([$field => $items]);
            $result['lost'] = $lost;
            $result['exposed'] = $exposure >= 1 || $this->random->between(0, 1) < $exposure;
        }
        $result += $this->outcome($c, $t, $op, $success, $ratio);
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

    /**
     * Success against a chance, with one roll on combat.luck: it works when the roll lands in the top $chance of
     * the range (so the default chance works exactly as ratio x roll >= difficulty).
     */
    private function roll(float $chance): bool
    {
        [$low, $high] = $this->ruleset->combat()['luck'];
        $roll = $this->random->between((float)$low, (float)$high);
        $u = $high > $low ? ($roll - $low) / ($high - $low) : $this->random->between(0, 1);
        return $chance >= 1 || ($chance > 0 && $u >= 1 - $chance - 1e-9);
    }

    /**
     * The ruleset's opOutcome(): new states, timed effects and notices.
     * @return array<string,mixed> what it adds to the caster's result
     */
    private function outcome(Empire $c, ?Empire $t, string $op, bool $success, float $ratio): array
    {
        $target = $t ?? $c;
        // checked as plain data: a ruleset class may return anything
        $out = self::loose($this->ruleset->opOutcome($op, $success, $ratio, $c->state, $target->state));
        foreach (['caster', 'target'] as $side) {
            if (!(($out[$side] ?? null) instanceof EmpireState)) {
                throw new \LogicException("opOutcome() must return the $side's state");
            }
        }
        $c->state = $out['caster'];
        if ($t !== null) {
            $t->state = $out['target'];
            if ($success) {
                $t->hitBy = $c->id;
            }
        }
        Defeat::mark($out['defeat'] ?? null, ['caster' => $c, 'target' => $target]);
        RoundEnd::mark($out['end_round'] ?? null, ['caster' => $c, 'target' => $target], $c);
        $now = $this->clock->now();
        foreach ((array)($out['effects'] ?? []) as $fx) {
            $fx = self::loose((array)$fx);
            $who = match ($fx['side'] ?? null) {
                'caster' => $c,
                'target' => $target,
                default => throw new \LogicException("An op effect's side must be caster or target"),
            };
            if ((int)$fx['minutes'] < 1) {
                throw new \LogicException('An op effect must last at least one minute');
            }
            $this->db->execute(
                'INSERT INTO empire_effects (empire_id, modifier, value, source, hostile, expires_at) VALUES (:e, :m, :v, :s, :h, :until)',
                ['e' => $who->id, 'm' => (string)$fx['modifier'], 'v' => (float)$fx['value'], 's' => $op,
                    'h' => $who !== $c ? 1 : 0, 'until' => $now + (int)$fx['minutes'] * 60]
            );
            $live = $who->state->effects;
            EmpireStore::combine($live, (string)$fx['modifier'], (float)$fx['value']);
            $who->state = $who->state->with(['effects' => $live]);
        }
        foreach ((array)($out['notices'] ?? []) as $n) {
            $n = self::loose((array)$n);
            $who = match ($n['side'] ?? null) {
                'caster' => $c,
                'target' => $target,
                default => throw new \LogicException("An op notice's side must be caster or target"),
            };
            $this->news->post($who->roundId, $who->id, (string)$n['event'], (array)($n['params'] ?? []), false, $who->name);
        }
        return self::loose((array)($out['result'] ?? []));
    }

    /**
     * @param array<mixed> $a
     * @return array<string,mixed>
     */
    private static function loose(array $a): array
    {
        return $a;
    }

    /** @return array<string,mixed> what the effect did */
    private function apply(Empire $c, Empire $t, string $op): array
    {
        $def = $this->def($op);
        $share = (float)($def['share'] ?? 0);
        switch ($def['effect']) {
            case 'reveal':
                if (($def['reveals'] ?? 'empire') === 'treaties') {
                    $active = array_filter($this->diplomacy?->treaties($t->id) ?? [], static fn(array $x): bool => $x['status'] === 'active');
                    return ['treaties' => array_values(array_map(static fn(array $x): array =>
                        ['type' => $x['type'], 'with' => $x['other']], $active)), 'of' => $t->name];
                }
                if (($def['reveals'] ?? 'empire') === 'networth') {
                    return ['worth' => ['name' => $t->name, 'score' => $t->score, 'networth' => $t->networth]];
                }
                $s = $t->state;
                return ['report' => ['name' => $t->name, 'score' => $t->score, 'networth' => $t->networth, 'population' => $s->population,
                    'resources' => $s->resources, 'land' => $s->land, 'buildings' => $s->buildings, 'units' => $s->units]];
            case 'steal':
                $what = (string)$def['resource'];
                if ($what === 'population') {
                    $n = (int)floor($t->state->population * $share);
                    $t->state = $t->state->with(['population' => $t->state->population - $n]);
                    $c->state = $c->state->with(['population' => $c->state->population + $n]);
                    return ['stolen' => ['population' => $n], 'what' => 'population'];
                }
                if ($what === 'workers') {
                    [$workers, $taken] = $this->take($t->state->workers, $def['keys'] ?? null, $share);
                    $t->state = $t->state->with(['workers' => $workers]);
                    $c->state = $c->state->with(['population' => $c->state->population + array_sum($taken)]);
                    return ['stolen' => $taken, 'what' => 'workers'];
                }
                $safe = ($this->ruleset->resources()[$what]['safe'] ?? false) === true;
                $n = $safe ? 0 : (int)floor($t->state->resource($what) * $share);
                $t->state = $t->state->with(['resources' => [$what => $t->state->resource($what) - $n] + $t->state->resources]);
                $c->state = $c->state->with(['resources' => [$what => $c->state->resource($what) + $n] + $c->state->resources]);
                return ['stolen' => [$what => $n], 'what' => 'resources'];
            case 'destroy':
                $field = (string)$def['destroys'];
                if ($field === 'population') {
                    $n = (int)floor($t->state->population * $share);
                    $t->state = $t->state->with(['population' => $t->state->population - $n]);
                    return ['destroyed' => ['population' => $n], 'what' => 'population'];
                }
                [$items, $destroyed] = $this->take($t->state->{$field}, $def['keys'] ?? null, $share);
                $t->state = $t->state->with([$field => $items]);
                return ['destroyed' => $destroyed, 'what' => $field];
            case 'grant':
                $s = $c->state;
                $resources = $s->resources;
                $units = $s->units;
                foreach ($def['gives'] as $k => $n) {
                    if (isset($this->ruleset->units()[$k])) {
                        $units[$k] = ($units[$k] ?? 0) + (int)$n;
                    } else {
                        $resources[$k] = ($resources[$k] ?? 0) + (int)$n;
                    }
                }
                $c->state = $s->with(['resources' => $resources, 'units' => $units]);
                return ['granted' => $def['gives']];
            case 'dispel':
                $n = $this->db->execute('DELETE FROM empire_effects WHERE empire_id = :e AND hostile = 1', ['e' => $t->id]);
                $t->state = $t->state->with(['effects' => $this->store->effects($t->id)]);
                return ['dispelled' => $n];
            case 'meter':
                $meters = $t->state->meters;
                $bounds = $this->ruleset->meters();
                foreach ($def['meters'] as $k => $change) {
                    $meters[$k] = max($bounds[$k]['min'], min($bounds[$k]['max'], ($meters[$k] ?? $bounds[$k]['start']) + (float)$change));
                }
                $t->state = $t->state->with(['meters' => $meters]);
                return ['meters' => $def['meters']];
            case 'unrest':
                $levels = $this->ruleset->unrestLevels();
                $at = array_search($t->state->unrest, $levels, true);
                $level = $levels[max(0, min(count($levels) - 1, ($at === false ? 0 : $at) + (int)$def['steps']))];
                $t->state = $t->state->with(['unrest' => $level]);
                return ['unrest' => $level];
            default: // modifier
                $until = $this->clock->now() + (int)$def['minutes'] * 60;
                $effects = $t->state->effects;
                foreach ($def['modifiers'] as $name => $value) {
                    $this->db->execute(
                        'INSERT INTO empire_effects (empire_id, modifier, value, source, hostile, expires_at)
                         VALUES (:e, :m, :v, :s, :h, :until)',
                        ['e' => $t->id, 'm' => $name, 'v' => $value, 's' => $op, 'h' => $t !== $c ? 1 : 0, 'until' => $until]
                    );
                    EmpireStore::combine($effects, (string)$name, (float)$value);
                }
                $t->state = $t->state->with(['effects' => $effects]);
                return ['until' => $until];
        }
    }

    /**
     * Take $share of each listed key (or all of them) from a map, rounded down.
     * @param array<string,int> $items
     * @param list<string>|null $keys
     * @return array{0:array<string,int>, 1:array<string,int>} what is left, and what was taken
     */
    private function take(array $items, ?array $keys, float $share): array
    {
        $taken = [];
        foreach ($keys ?? array_keys($items) as $key) {
            $n = (int)floor(($items[$key] ?? 0) * $share);
            if ($n > 0) {
                $items[$key] -= $n;
                $taken[$key] = $n;
            }
        }
        return [$items, $taken];
    }
}
