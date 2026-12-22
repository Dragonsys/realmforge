<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\NewsService;
use RealmForge\Core\RoundService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Group attacks (the ruleset's `combat.group`, docs/RULESETS.md#group-attacks): allies pool their armies in one attack.
 *
 * An alliance member **opens** a group attack on a target empire (or, with `nations`, on a whole alliance), choosing an attack type
 * and the units it commits. The committed units leave home at once, as a dispatched attack's do, and are held in the group, so
 * they cannot be used twice. Allies (members of the opener's alliance, and with `partners` empires it has a treaty with) **join**
 * within the window (`window_minutes`), each committing units, and one empire is in at most one open group. Joining pays the
 * attack type's cost (turns, resources, what it consumes): `combat.group.turns` sets the turns instead. Nothing paid is given
 * back when a member leaves or the group is cancelled, only the units.
 *
 * The group is **launched** by the scheduler's `group_attacks` task when its window ends, or early by the opener once
 * `min_members` have joined (`launch_early`). It then fights once: every member is checked again as a single attacker would be
 * (CombatService::check(): war, treaty, protection, range and the daily caps), and one that fails drops out with its units back
 * and a note saying why. The rest fight the ruleset's battle as one, with the pooled units led by the opener's modifiers (or the next
 * member's, when the opener has dropped out), against the target. Against a whole alliance the pool fights its `strongest` member
 * able to be attacked, or with `each` every member in turn while it keeps winning. If fewer than `min_members` can fight, the
 * group is called off and every member's units come home.
 *
 * The result is split by committed strength (the sum of each unit's attack): units lost are shared out per unit type by how many
 * each member committed, and what the win takes (the ruleset's battleOutcome(), for the opener's state) is shared by strength
 * times `share`, so each member gets less than a lone win's proportion while the defender loses all of it. A fall, an end of the
 * round and timed effects the outcome sets are handled as for any attack. One `attacks` row is recorded for each fighting member
 * (they carry the group's id and count once, whoever and however many, towards the daily caps), and every member and the defender
 * is told.
 *
 * A member that falls leaves its group with its units (Defeat); one that is no longer allowed drops out at launch; a target that
 * has fallen or gone calls the group off at the next run. With `combat.group` off, nothing here is available.
 *
 * Between servers (later): the group, its target and its members carry a nullable `server` column, unused for now.
 */
final class GroupAttackService
{
    /** What a refusal at launch is worded as: the news's `why.<key>`. */
    private const WHY = ['you_protected' => 'protected', 'protected_target' => 'protected', 'treaty_peace' => 'treaty', 'allied' => 'treaty',
        'no_war' => 'war', 'out_of_range' => 'range', 'out_of_reach' => 'reach', 'attack_limit' => 'limit', 'target_limit' => 'limit',
        'type_limit' => 'limit', 'empire_out' => 'out', 'target_out' => 'target_gone', 'group_not_yours' => 'left'];

    /** Groups one run settles; the rest wait for the next. */
    private const BATCH = 50;

    private ?RoundEnd $roundEnd = null;
    private ?RoundService $rounds = null;
    private ?WorldService $world = null;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private TurnService $turns,
        private CombatService $combat,
        private AllianceService $alliances,
        private DiplomacyService $diplomacy,
        private NewsService $news,
        private Clock $clock,
        private ?Hooks $hooks = null,
    ) {}

    /** The round's end is set by Game once it exists: a group that closes the round lets it end once the transaction is done. */
    public function useRoundEnd(RoundEnd $roundEnd): void
    {
        $this->roundEnd = $roundEnd;
    }

    /**
     * The rounds and the world are set by Game once they exist: a group of computer players only is held to the rule that a computer
     * player never ends a round (run()).
     */
    public function useRounds(RoundService $rounds, WorldService $world): void
    {
        $this->rounds = $rounds;
        $this->world = $world;
    }

    /** Are group attacks part of this game: switched on, with attacks, alliances and a turn model that fights at once? */
    public function enabled(): bool
    {
        return $this->ruleset->groupAttacks()['enabled'] && $this->combat->enabled() && $this->alliances->enabled()
            && $this->ruleset->turnModel() !== TurnModel::WorldCalendar && $this->types() !== [];
    }

    /**
     * The attack types that may be grouped: `combat.group.types`, or every one that sends units, is fought at once and targets empires.
     * @return list<string>
     */
    public function types(): array
    {
        $out = [];
        foreach ($this->ruleset->attackTypes() as $key => $def) {
            $listed = $this->ruleset->groupAttacks()['types'];
            if (($def['target'] ?? 'empires') === 'empires' && ($def['battle'] ?? true) !== false && (int)($def['travel_minutes'] ?? 0) === 0
                && ($listed === null || in_array((string)$key, $listed, true))) {
                $out[] = (string)$key;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ what a member does

    /**
     * Open a group attack on an empire (`$targetEmpire`) or on a whole alliance (`$targetAlliance`, with `nations`), committing units.
     * The opener pays as a joiner does and is its first member.
     * @param array<string,mixed> $units unit key => count
     * @param ?int $charged set to the turns it cost
     * @return int the group's id
     * @throws GameError group_off, group_type, group_no_nations, group_in, no_alliance, bad_param, no_target and what an attack's checks give
     */
    public function open(int $openerId, string $type, array $units, ?int $targetEmpire, ?int $targetAlliance = null, ?int &$charged = null): int
    {
        $this->need();
        if (!in_array($type, $this->types(), true)) {
            throw new GameError('group_type', ['type' => $type]);
        }
        if (($targetEmpire === null) === ($targetAlliance === null)) {
            throw new GameError('bad_param', ['param' => 'target']);
        }
        $units = $this->combat->checkUnits($type, $units);
        $id = 0;
        $this->empires->change($openerId, function (Empire $a) use ($type, $units, $targetEmpire, $targetAlliance, &$charged, &$id): void {
            $mine = $this->alliances->of($a->id) ?? throw new GameError('no_alliance');
            $this->notInGroup($a->id);
            if ($targetAlliance !== null) {
                $this->checkNation($mine['alliance_id'], $targetAlliance, $a->roundId);
            }
            $now = $this->clock->now();
            $g = ['group_id' => 0, 'round_id' => $a->roundId, 'opener_id' => $a->id, 'attack_type' => $type,
                'target_empire_id' => $targetEmpire, 'target_alliance_id' => $targetAlliance, 'opened_at' => $now,
                'launch_at' => $now + $this->ruleset->groupAttacks()['window_minutes'] * 60];
            $this->checkTarget($a, $g);
            $this->db->execute(
                'INSERT INTO group_attacks (round_id, opener_id, attack_type, target_empire_id, target_alliance_id, status, opened_at, launch_at)
                 VALUES (:round, :opener, :type, :te, :ta, \'open\', :opened, :launch)',
                ['round' => $a->roundId, 'opener' => $a->id, 'type' => $type, 'te' => $targetEmpire, 'ta' => $targetAlliance,
                    'opened' => $now, 'launch' => $g['launch_at']]
            );
            $id = $g['group_id'] = $this->db->lastInsertId();
            $this->enter($a, $g, $units, $charged);
            $target = $this->targetName($g);
            foreach ($this->alliances->members($mine['alliance_id']) as $m) {
                if ($m['empire_id'] !== $a->id) {
                    $this->news->post($a->roundId, $m['empire_id'], 'group_opened', ['empire' => $a->name, 'target' => $target,
                        'type' => $type, 'until' => $g['launch_at']], false, $m['name']);
                }
            }
        });
        return $id;
    }

    /**
     * Join an open group attack, committing units. The same checks as for an attack of one's own, against the group's target.
     * @param array<string,mixed> $units
     * @param ?int $charged set to the turns it cost
     * @throws GameError group_off, no_group, group_closed, group_in, group_full, group_not_yours and what an attack's checks give
     */
    public function join(int $empireId, int $groupId, array $units, ?int &$charged = null): void
    {
        $this->need();
        $this->db->transaction(function () use ($empireId, $groupId, $units, &$charged): void {
            $g = $this->lock($groupId);
            $units = $this->combat->checkUnits($g['attack_type'], $units);
            $this->empires->change($empireId, function (Empire $a) use ($g, $units, &$charged): void {
                if ($a->roundId !== $g['round_id']) {
                    throw new GameError('no_group');
                }
                if ($g['launch_at'] <= $this->clock->now()) {
                    throw new GameError('group_closed');
                }
                $members = $this->members($g['group_id']);
                $this->notInGroup($a->id);
                $this->allowed($a, $this->leaderOf($g, $members));
                $max = $this->ruleset->groupAttacks()['max_members'];
                if ($max !== null && count($members) >= $max) {
                    throw new GameError('group_full', ['max' => $max]);
                }
                $this->checkTarget($a, $g);
                $this->enter($a, $g, $units, $charged);
                $this->news->post($a->roundId, $g['opener_id'], 'group_joined', ['empire' => $a->name, 'target' => $this->targetName($g),
                    'units' => array_sum($units)], false, null);
            });
        });
    }

    /**
     * Leave a group attack before it is launched: the committed units come home. The opener cancels it instead.
     * @throws GameError group_off, no_group, group_not_in, group_opener
     */
    public function leave(int $empireId, int $groupId): void
    {
        $this->need();
        $this->db->transaction(function () use ($empireId, $groupId): void {
            $g = $this->lock($groupId);
            if ($g['opener_id'] === $empireId) {
                throw new GameError('group_opener');
            }
            $this->empires->change($empireId, function (Empire $a) use ($g): void {
                $units = $this->members($g['group_id'], true)[$a->id] ?? throw new GameError('group_not_in');
                $this->giveBack($a, $units);
                $this->db->execute('DELETE FROM group_attack_members WHERE group_id = :g AND empire_id = :e', ['g' => $g['group_id'], 'e' => $a->id]);
                $this->news->post($a->roundId, $g['opener_id'], 'group_left', ['empire' => $a->name, 'target' => $this->targetName($g)], false, null);
            });
        });
    }

    /**
     * The opener calls the group attack off (when `combat.group.cancel` allows): every member's units come home.
     * @throws GameError group_off, no_group, group_not_opener, group_no_cancel
     */
    public function cancel(int $openerId, int $groupId): void
    {
        $this->need();
        if (!$this->ruleset->groupAttacks()['cancel']) {
            throw new GameError('group_no_cancel');
        }
        $this->db->transaction(function () use ($openerId, $groupId): void {
            $g = $this->lock($groupId);
            if ($g['opener_id'] !== $openerId) {
                throw new GameError('group_not_opener');
            }
            $this->release($g, 'group_cancelled', 'cancelled');
        });
    }

    /**
     * The opener launches the group attack before its window ends (when `combat.group.launch_early` allows, with `min_members` in).
     * Returns the opener's own battle report, or null when too few could fight and the group was called off.
     * @return array<string,mixed>|null
     * @throws GameError group_off, no_group, group_not_opener, group_no_early, group_too_few
     */
    public function launch(int $openerId, int $groupId): ?array
    {
        $this->need();
        if (!$this->ruleset->groupAttacks()['launch_early']) {
            throw new GameError('group_no_early');
        }
        $report = null;
        $this->db->transaction(function () use ($openerId, $groupId, &$report): void {
            $g = $this->lock($groupId);
            if ($g['opener_id'] !== $openerId) {
                throw new GameError('group_not_opener');
            }
            $min = $this->ruleset->groupAttacks()['min_members'];
            if (count($this->members($g['group_id'])) < $min) {
                throw new GameError('group_too_few', ['min' => $min]);
            }
            $report = $this->settle($g)[$openerId] ?? null;
        });
        $this->roundEnd?->flush();
        return $report;
    }

    // ------------------------------------------------------------------ the scheduler

    /**
     * The `group_attacks` task: call off the open groups whose target has fallen or gone, and settle the ones whose window has ended,
     * each in its own transaction (a group with fewer than `min_members` is called off, the rest are fought). One failing doesn't stop
     * the others; the run then reports the failures.
     * @return int groups settled or called off
     */
    public function run(): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        // a group whose round is gone has nobody left to tell or give units back to. Deleting the round removes it through its
        // foreign key, but the task does not count on that: MySQL 9.6+ runs foreign-key cascades in the server layer, and a row
        // reached through two cascade paths has been seen to survive there
        $this->db->execute('DELETE FROM group_attacks WHERE NOT EXISTS (SELECT 1 FROM rounds r WHERE r.round_id = group_attacks.round_id)');
        $this->db->execute('DELETE FROM group_attack_members WHERE NOT EXISTS (SELECT 1 FROM group_attacks g WHERE g.group_id = group_attack_members.group_id)');
        $gone = $this->db->fetchAll(
            "SELECT group_id FROM group_attacks g WHERE status = 'open' AND (
                (target_empire_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM empires t WHERE t.empire_id = g.target_empire_id AND t.status = 'active'))
                OR (target_alliance_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM alliance_members m WHERE m.alliance_id = g.target_alliance_id)))
             ORDER BY group_id LIMIT " . self::BATCH
        );
        $due = $this->db->fetchAll(
            "SELECT group_id FROM group_attacks WHERE status = 'open' AND launch_at <= :now ORDER BY launch_at, group_id LIMIT " . self::BATCH,
            ['now' => $this->clock->now()]
        );
        $done = 0;
        $failed = [];
        foreach ([[$gone, false], [$due, true]] as [$rows, $launching]) {
            foreach ($rows as $row) {
                $id = (int)$row['group_id'];
                try {
                    try {
                        $done += $this->db->transaction(function () use ($id, $launching): int {
                            try {
                                $g = $this->lock($id);
                            } catch (GameError) {
                                return 0;   // settled by another run, or the opener, meanwhile
                            }
                            if (!$launching) {
                                $this->release($g, 'group_failed', 'target_gone');
                            } elseif (count($this->members($id)) < $this->ruleset->groupAttacks()['min_members']) {
                                $this->release($g, 'group_failed', 'too_few');
                            } else {
                                $this->settleKeepingTheRound($g);
                            }
                            return 1;
                        });
                    } catch (GameError $ex) {
                        if ($ex->key !== 'computer_ends_round') {
                            throw $ex;
                        }
                        // nobody who played in it is a person, and a computer player never ends a round: the launch was rolled back whole,
                        // and the group is called off with everyone's units home
                        $this->roundEnd?->discard((int)($ex->params['round'] ?? 0));
                        $this->world?->forget();
                        $done += $this->db->transaction(function () use ($id): int {
                            $this->release($this->lock($id), 'group_failed', 'round_end');
                            return 1;
                        });
                    }
                    $this->roundEnd?->flush();
                } catch (\Throwable $ex) {
                    $failed[] = "group attack $id: {$ex->getMessage()}";
                }
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('settled ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    // ------------------------------------------------------------------ what an empire sees

    /**
     * The group attacks the empire may see: the open ones opened by its alliance mates (and treaty partners, with `partners`), and its
     * own. Null when group attacks are off.
     * @return null|array{types:list<string>, settings:array<string,mixed>, mine:?int, mates:int, open:list<array<string,mixed>>}
     */
    public function view(Empire $e): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $now = $this->clock->now();
        $settings = $this->ruleset->groupAttacks();
        $mine = $this->groupOf($e->id);
        $alliance = $this->alliances->of($e->id);
        $open = [];
        foreach ($this->db->fetchAll("SELECT * FROM group_attacks WHERE round_id = :r AND status = 'open' ORDER BY launch_at, group_id", ['r' => $e->roundId]) as $row) {
            $g = self::group($row);
            $members = $this->members($g['group_id']);
            $leader = $this->leaderOf($g, $members);
            $visible = isset($members[$e->id]) || $this->alliances->together($e->id, $leader)
                || ($settings['partners'] && $this->diplomacy->treatyBetween($e->id, $leader) !== null);
            if (!$visible) {
                continue;
            }
            $names = $this->names(array_keys($members));
            $pooled = [];
            $list = [];
            foreach ($members as $id => $units) {
                foreach ($units as $k => $n) {
                    $pooled[$k] = ($pooled[$k] ?? 0) + $n;
                }
                $list[] = ['empire_id' => $id, 'name' => $names[$id] ?? '?', 'units' => $units, 'strength' => $this->strength($units)];
            }
            $blocked = null;
            if (!isset($members[$e->id])) {
                try {
                    if ($mine !== null) {
                        throw new GameError('group_in');
                    }
                    if ($g['launch_at'] <= $now) {
                        throw new GameError('group_closed');
                    }
                    $this->allowed($e, $leader);
                    if ($settings['max_members'] !== null && count($members) >= $settings['max_members']) {
                        throw new GameError('group_full', ['max' => $settings['max_members']]);
                    }
                    $this->checkTarget($e, $g);
                } catch (GameError $err) {
                    $blocked = ['key' => $err->key, 'params' => $err->params];
                }
            }
            $open[] = ['group_id' => $g['group_id'], 'opener_id' => $g['opener_id'], 'opener' => $names[$g['opener_id']] ?? $this->nameOf($g['opener_id']),
                'type' => $g['attack_type'], 'target' => $this->target($g), 'opened_at' => $g['opened_at'], 'launch_at' => $g['launch_at'],
                'seconds_left' => max(0, $g['launch_at'] - $now), 'members' => $list, 'pooled' => $pooled,
                'strength' => array_sum(array_column($list, 'strength')), 'joined' => isset($members[$e->id]), 'mine' => $g['opener_id'] === $e->id,
                'can_join' => !isset($members[$e->id]) && $blocked === null,
                'blocked' => $blocked,
                'can_launch' => $g['opener_id'] === $e->id && $settings['launch_early'] && count($members) >= $settings['min_members'],
                'can_cancel' => $g['opener_id'] === $e->id && $settings['cancel'],
                'cost' => $settings['turns'] ?? $this->combat->cost($g['attack_type'])];
        }
        $mates = $alliance === null ? 0 : count($this->alliances->members($alliance['alliance_id'])) - 1;
        return ['types' => $this->types(), 'settings' => $settings, 'mine' => $mine, 'mates' => max(0, $mates), 'open' => $open];
    }

    /** The open group the empire is in, or null. */
    public function groupOf(int $empireId): ?int
    {
        $id = $this->db->fetchValue(
            "SELECT m.group_id FROM group_attack_members m JOIN group_attacks g ON g.group_id = m.group_id
             WHERE m.empire_id = :e AND g.status = 'open'", ['e' => $empireId]
        );
        return $id === null ? null : (int)$id;
    }

    /**
     * Inside the fall of an empire (Defeat): it leaves the open group it is in, its units back at home. The group goes on without it.
     * It takes no lock on the group, so a fall never waits for a launch that is waiting for it.
     */
    public function dropOut(Empire $e): void
    {
        $rows = $this->db->fetchAll(
            "SELECT m.group_id, m.units FROM group_attack_members m JOIN group_attacks g ON g.group_id = m.group_id
             WHERE m.empire_id = :e AND g.status = 'open'", ['e' => $e->id]
        );
        foreach ($rows as $row) {
            $this->giveBack($e, self::unitsOf((string)$row['units']));
            $this->db->execute('DELETE FROM group_attack_members WHERE group_id = :g AND empire_id = :e', ['g' => $row['group_id'], 'e' => $e->id]);
        }
    }

    // ------------------------------------------------------------------ the checks

    /** @throws GameError group_off */
    private function need(): void
    {
        if (!$this->enabled()) {
            throw new GameError('group_off');
        }
    }

    /** @throws GameError group_in */
    private function notInGroup(int $empireId): void
    {
        if ($this->groupOf($empireId) !== null) {
            throw new GameError('group_in');
        }
    }

    /**
     * May the alliance mate (or, with `partners`, the partner) of the group's leader join?
     * @throws GameError group_not_yours
     */
    private function allowed(Empire $a, int $leaderId): void
    {
        if ($a->id === $leaderId || $this->alliances->together($a->id, $leaderId)
            || ($this->ruleset->groupAttacks()['partners'] && $this->diplomacy->treatyBetween($a->id, $leaderId) !== null)) {
            return;
        }
        throw new GameError('group_not_yours');
    }

    /**
     * A whole alliance as the target: `nations` must be on, it must be another alliance of the round.
     * @throws GameError group_no_nations, no_target
     */
    private function checkNation(int $ownAlliance, int $targetAlliance, int $roundId): void
    {
        if (!$this->ruleset->groupAttacks()['nations'] || !$this->ruleset->nations()['enabled']) {
            throw new GameError('group_no_nations');
        }
        $row = $this->db->fetchOne('SELECT alliance_id, round_id FROM alliances WHERE alliance_id = :a', ['a' => $targetAlliance]);
        if ($row === null || (int)$row['round_id'] !== $roundId || $targetAlliance === $ownAlliance) {
            throw new GameError('no_target');
        }
    }

    /**
     * May the empire attack the group's target, as a single attacker with the group's attack type? Against an alliance, any one of its
     * members will do.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int} $g
     * @throws GameError what CombatService::check() refuses with, or no_target
     */
    private function checkTarget(Empire $a, array $g): void
    {
        $last = null;
        foreach ($this->defenderIds($g) as $id) {
            $d = $this->store->load($id);
            if ($d === null) {
                continue;
            }
            try {
                $this->combat->check($a, $d, $g['attack_type']);
                return;
            } catch (GameError $e) {
                $last = $e;
            }
        }
        throw $last ?? new GameError('no_target');
    }

    // ------------------------------------------------------------------ joining and leaving

    /**
     * Inside the empire's change: pay for taking part (the attack type's cost in resources and what it consumes, and the turns), take
     * the units from home and record them in the group.
     * @param array{group_id:int, attack_type:string} $g @param array<string,int> $units
     * @param-out int $charged the turns it cost
     * @throws GameError too_few, not_enough, no_turns
     */
    private function enter(Empire $a, array $g, array $units, ?int &$charged): void
    {
        $this->combat->payExtras($a, $g['attack_type']);
        $charged = $this->turns->charge($a, $this->ruleset->groupAttacks()['turns'] ?? $this->combat->cost($g['attack_type']));
        $home = $a->state->units;
        foreach ($units as $unit => $count) {
            $have = $home[$unit] ?? 0;
            if ($have < $count) {
                throw new GameError('too_few', ['unit' => $unit, 'have' => $have]);
            }
            $home[$unit] = $have - $count;
        }
        $a->state = $a->state->with(['units' => $home]);
        $this->db->execute('INSERT INTO group_attack_members (group_id, empire_id, units, joined_at) VALUES (:g, :e, :units, :now)',
            ['g' => $g['group_id'], 'e' => $a->id, 'units' => (string)json_encode($units, JSON_THROW_ON_ERROR), 'now' => $this->clock->now()]);
    }

    /** Inside the empire's change (or its fall): the committed units come home. @param array<string,int> $units */
    private function giveBack(Empire $e, array $units): void
    {
        $home = $e->state->units;
        foreach ($units as $unit => $n) {
            $home[$unit] = ($home[$unit] ?? 0) + $n;
        }
        $e->state = $e->state->with(['units' => $home]);
    }

    /**
     * Inside the group's lock: call the group off. Every member's units come home (each member in the same transaction, locked by id), the
     * members are told with `$event` (group_cancelled or group_failed) and `$why`, and the group is closed as `cancelled`.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int} $g
     */
    private function release(array $g, string $event, string $why): void
    {
        $ids = array_keys($this->members($g['group_id']));
        if ($ids !== []) {
            $this->empires->changeAll($ids, function (array $e) use ($g, $event, $why): void {
                $this->letGo($g, $e, array_keys($e), $event, $why);
            }, ['out' => $ids]);
        }
        $this->close($g, 'cancelled', ['why' => $why]);
    }

    /**
     * Inside the empires' change: take the members out of the group with their units, and tell them.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int} $g
     * @param array<int,Empire> $e @param list<int> $ids
     */
    private function letGo(array $g, array $e, array $ids, string $event, string $why): void
    {
        $rows = $this->members($g['group_id'], true);
        $target = $this->targetName($g);
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                continue;
            }
            $this->giveBack($e[$id], $rows[$id]);
            $this->db->execute('DELETE FROM group_attack_members WHERE group_id = :g AND empire_id = :e', ['g' => $g['group_id'], 'e' => $id]);
            $this->news->post($e[$id]->roundId, $id, $event, ['target' => $target, 'type' => $g['attack_type'], 'why' => $why], false, $e[$id]->name);
        }
    }

    /** @param array{group_id:int} $g @param array<string,mixed> $result */
    private function close(array $g, string $status, array $result): void
    {
        $this->db->execute('UPDATE group_attacks SET status = :s, closed_at = :now, result = :r WHERE group_id = :g',
            ['s' => $status, 'now' => $this->clock->now(), 'r' => (string)json_encode($result, JSON_THROW_ON_ERROR), 'g' => $g['group_id']]);
    }

    // ------------------------------------------------------------------ the launch

    /**
     * The launch the task makes, held to the rule that a computer player never ends a round (Game::keepingTheRound()): when everyone who
     * fought is a computer player and the battle closed the round (a goal, a conquest, the last empire standing), it is taken back whole,
     * with `computer_ends_round`, for run() to call the group off. A group with a person in it is that person's play and may end the
     * round as an attack that arrives does. The whole of a launch, every battle of an `each` nation target included, is the one unit.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int} $g
     * @throws GameError computer_ends_round
     */
    private function settleKeepingTheRound(array $g): void
    {
        $roundId = $g['round_id'];
        if ($this->rounds === null || $this->roundEnded($roundId)) {
            $this->settle($g);   // the round is over already, or there is no way to tell
            return;
        }
        $this->settle($g);
        if (!$this->roundEnded($roundId)) {
            return;
        }
        $fought = (int)$this->db->fetchValue('SELECT COUNT(*) FROM attacks WHERE group_id = :g', ['g' => $g['group_id']]);
        $people = (int)$this->db->fetchValue(
            'SELECT COUNT(DISTINCT a.attacker_id) FROM attacks a JOIN empires e ON e.empire_id = a.attacker_id JOIN users u ON u.user_id = e.user_id
             WHERE a.group_id = :g AND u.computer = 0',
            ['g' => $g['group_id']]
        );
        if ($fought > 0 && $people === 0) {
            throw new GameError('computer_ends_round', ['round' => $roundId]);
        }
    }

    /**
     * Has the round been closed (a goal, a conquest, the last empire standing, the admin)? A launch in between can change the answer.
     * @phpstan-impure
     */
    private function roundEnded(int $roundId): bool
    {
        return $this->rounds?->endReason($roundId) !== null;
    }

    /**
     * Inside the group's lock: launch the group. Locks the members, the defenders and the partners that help them (lowest id first), runs
     * the checks again, fights, splits the result and closes the group.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int} $g
     * @return array<int,array<string,mixed>> each fighting member's report of the first battle, by empire id (none when the group was called off)
     */
    private function settle(array $g): array
    {
        $type = $g['attack_type'];
        $members = $this->members($g['group_id']);
        $defenderIds = $this->defenderIds($g);
        if ($defenderIds === [] || ($g['target_empire_id'] !== null && $this->store->load($g['target_empire_id']) === null)) {
            $this->release($g, 'group_failed', 'target_gone');
            return [];
        }
        $shares = [];
        $helperIds = [];
        foreach ($defenderIds as $d) {
            $shares[$d] = $this->combat->helperShares($d, $type, $g['opener_id']);
            $helperIds = [...$helperIds, ...array_keys($shares[$d])];
        }
        $all = array_values(array_unique([...array_keys($members), ...$defenderIds, ...$helperIds]));
        $reports = [];
        $this->empires->changeAll($all, function (array $e) use ($g, $defenderIds, $shares, &$reports): void {
            $reports = $this->fightGroup($g, $e, $defenderIds, $shares);
        }, ['out' => $all]);
        return $reports;
    }

    /**
     * Inside the change of all the empires involved: the launch itself.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int} $g
     * @param array<int,Empire> $e every empire involved, locked @param list<int> $defenderIds the target's empires, strongest first
     * @param array<int,array<int,float|array<string,float>>> $shares defender id => the partners lending it units, with their share
     * @return array<int,array<string,mixed>>
     */
    private function fightGroup(array $g, array $e, array $defenderIds, array $shares): array
    {
        $type = $g['attack_type'];
        $settings = $this->ruleset->groupAttacks();
        $now = $this->clock->now();
        $rows = $this->members($g['group_id'], true);
        $why = [];
        $pool = [];
        foreach ($rows as $id => $units) {
            if (!$e[$id]->inPlay()) {
                $why[$id] = 'out';
                continue;
            }
            $pool[$id] = $units;
        }
        // who leads: the opener, or the next member when it has gone; the others must still be its allies
        $leader = $this->leaderOf($g, $pool);
        foreach (array_keys($pool) as $id) {
            try {
                $this->allowed($e[$id], $leader);
            } catch (GameError $err) {
                $why[$id] = self::WHY[$err->key] ?? 'other';
                unset($pool[$id]);
            }
        }
        $defenders = [];
        foreach ($defenderIds as $id) {
            if ($e[$id]->inPlay() && $e[$id]->roundId === $g['round_id']) {
                $defenders[] = $e[$id];
            }
        }
        $reports = [];
        $summary = [];
        $fought = [];
        $each = $g['target_alliance_id'] !== null && $settings['nation_target'] === 'each';
        if ($defenders === []) {
            $this->letGo($g, $e, array_keys($rows), 'group_failed', 'target_gone');
            $this->close($g, 'cancelled', ['why' => 'target_gone']);
            return [];
        }
        foreach ($defenders as $d) {
            $fit = [];
            foreach ($pool as $id => $units) {
                if (array_sum($units) <= 0) {
                    continue;
                }
                try {
                    $this->combat->check($e[$id], $d, $type);
                    $fit[] = $id;
                } catch (GameError $err) {
                    $why[$id] ??= self::WHY[$err->key] ?? 'other';
                }
            }
            if (count($fit) < ($fought === [] ? $settings['min_members'] : 1)) {
                continue;   // not enough can fight this one: the next of an alliance
            }
            $battle = $this->battle($g, $e, $d, $fit, $pool, $shares[$d->id] ?? [], $now);
            foreach ($fit as $id) {
                $fought[$id] = true;
                $reports[count($summary)][$id] = $battle['reports'][$id];
            }
            $summary[] = ['defender' => $d->name, 'won' => $battle['won'], 'members' => $fit];
            if (!$each || !$battle['won'] || array_sum(array_map('array_sum', $pool)) <= 0) {
                break;
            }
        }
        if ($summary === []) {
            // too few could fight any of them: called off, every member's units home
            $this->letGo($g, $e, array_keys($rows), 'group_failed', 'too_few');
            $this->close($g, 'cancelled', ['why' => 'too_few']);
            return [];
        }
        // every member's survivors, and the ones that never fought, come home
        $target = $this->targetName($g);
        foreach ($rows as $id => $committed) {
            $this->giveBack($e[$id], $pool[$id] ?? $committed);
            $this->db->execute('DELETE FROM group_attack_members WHERE group_id = :g AND empire_id = :e', ['g' => $g['group_id'], 'e' => $id]);
            if (!isset($fought[$id])) {
                $this->news->post($e[$id]->roundId, $id, 'group_dropped', ['target' => $target, 'type' => $type, 'why' => $why[$id] ?? 'other'],
                    false, $e[$id]->name);
            }
        }
        $this->close($g, 'resolved', ['battles' => $summary]);
        return $reports[0] ?? [];
    }

    /**
     * Inside the change of all the empires: one battle of the pool of `$fit` against one defender. Losses are shared by unit type by what
     * each member has in the pool, what the win takes by strength times `share`. Records an `attacks` row for each fighter, and news.
     * @param array{group_id:int, round_id:int, opener_id:int, attack_type:string} $g
     * @param array<int,Empire> $e @param list<int> $fit @param array<int,array<string,int>> $pool the units each member still has in the group,
     *     lessened by what this battle loses @param array<int,float|array<string,float>> $shares
     * @return array{won:bool, reports:array<int,array<string,mixed>>}
     */
    private function battle(array $g, array $e, Empire $d, array $fit, array &$pool, array $shares, int $now): array
    {
        $type = $g['attack_type'];
        $factor = $this->ruleset->groupAttacks()['share'];
        $leader = $e[$fit[0]];
        $sent = [];
        $mine = [];
        foreach ($fit as $id) {
            $mine[$id] = array_filter($pool[$id], static fn(int $n): bool => $n > 0);
            foreach ($mine[$id] as $unit => $n) {
                $sent[$unit] = ($sent[$unit] ?? 0) + $n;
            }
        }
        $helpers = [];
        foreach ($shares as $hid => $share) {
            if (isset($e[$hid]) && !isset($pool[$hid]) && $e[$hid]->inPlay() && $e[$hid]->roundId === $d->roundId) {
                $helpers[$hid] = [$e[$hid], $share];
            }
        }
        $names = self::joined($fit, $e);
        [$battle, $helped] = $this->combat->defend($leader, $d, $type, $sent, $helpers, $names);
        $lost = self::spread($battle['attacker_losses'], $mine);
        foreach ($fit as $id) {
            foreach ($lost[$id] as $unit => $n) {
                $pool[$id][$unit] -= $n;
            }
        }
        // what the win takes, for the leader's state, then shared by strength
        $strength = [];
        foreach ($fit as $id) {
            $strength[$id] = $this->strength($mine[$id]);
        }
        $total = array_sum($strength);
        $repeats = max(array_map(fn(int $id): int => $this->combat->repeats($id, $d->id), $fit));
        $take = (float)$this->ruleset->attackTypes()[$type]['share'] * $this->ruleset->combat()['repeat_gain'] ** $repeats;
        $before = $leader->state;
        $out = $this->ruleset->battleOutcome($type, $battle, $take, $before, $d->state);
        $d->state = $out['defender'];
        $delta = self::delta($before, $out['attacker']);
        $gains = [];
        foreach ($fit as $id) {
            $f = $total > 0 ? $strength[$id] / $total : 1 / count($fit);
            $e[$id]->state = self::apply($e[$id]->state, $delta, $f, $factor);
            $gains[$id] = [];
            foreach ($out['gains'] as $key => $n) {
                $part = (int)floor($n * $f * $factor);
                if ($part > 0) {
                    $gains[$id][$key] = $part;
                }
            }
        }
        if ($battle['won']) {
            $d->hitBy = $leader->id;
        } else {
            foreach ($fit as $id) {
                $e[$id]->hitBy = $d->id;
            }
        }
        Defeat::mark($out['defeat'] ?? null, ['attacker' => $leader, 'defender' => $d]);
        RoundEnd::mark($out['end_round'] ?? null, ['attacker' => $leader, 'defender' => $d], $leader);
        $effects = $this->combat->applyEffects($out['effects'], array_map(static fn(int $id): Empire => $e[$id], $fit), $d, $type, $now);

        $reports = [];
        $group = ['group_id' => $g['group_id'], 'members' => array_map(static fn(int $id): string => $e[$id]->name, $fit), 'share' => $factor,
            'pooled' => $sent, 'pooled_losses' => $battle['attacker_losses']];
        foreach ($fit as $id) {
            $reports[$id] = array_replace($battle, ['type' => $type, 'sent' => $mine[$id], 'attacker_losses' => $lost[$id], 'gains' => $gains[$id],
                'destroyed' => $out['destroyed'], 'effects' => $effects, 'repeats' => $repeats, 'helpers' => $helped, 'group' => $group]);
            $this->db->execute(
                'INSERT INTO attacks (round_id, attacker_id, defender_id, attack_type, group_id, units, sent_at, arrives_at, resolved_at, won, result)
                 VALUES (:round, :a, :d, :type, :group, :units, :now, :now2, :now3, :won, :result)',
                ['round' => $g['round_id'], 'a' => $id, 'd' => $d->id, 'type' => $type, 'group' => $g['group_id'],
                    'units' => (string)json_encode($mine[$id], JSON_THROW_ON_ERROR), 'now' => $now, 'now2' => $now, 'now3' => $now,
                    'won' => $battle['won'] ? 1 : 0, 'result' => (string)json_encode($reports[$id], JSON_THROW_ON_ERROR)]
            );
            $attackId = $this->db->lastInsertId();
            $this->news->post($e[$id]->roundId, $id, 'group_result', ['target' => $d->name, 'type' => $type, 'won' => (int)$battle['won'],
                'lost' => array_sum($lost[$id]), 'killed' => array_sum($battle['defender_losses']), 'taken' => array_sum($gains[$id])],
                false, $e[$id]->name);
            $this->hooks?->fire('empire.attack_resolved', ['attack_id' => $attackId, 'attacker_id' => $id, 'defender_id' => $d->id,
                'type' => $type, 'won' => (bool)$battle['won'], 'report' => $reports[$id], 'group_id' => $g['group_id']]);
        }
        $taken = array_sum($out['gains']);
        $this->news->post($leader->roundId, $leader->id, 'battle', ['attacker' => $names, 'target' => $d->name, 'type' => $type,
            'won' => (int)$battle['won']], true, $names);
        $this->news->post($d->roundId, $d->id, $battle['won'] ? 'attacked' : 'attack_held', ['attacker' => $names, 'type' => $type,
            'held' => (int)!$battle['won'], 'lost' => array_sum($battle['defender_losses']), 'taken' => $taken,
            'units' => array_filter($battle['defender_losses']), 'gains' => $out['gains']], false, $d->name);
        if ($out['destroyed'] !== []) {
            $this->news->post($d->roundId, $d->id, 'attack_destroyed', ['attacker' => $names, 'type' => $type, 'destroyed' => $out['destroyed']],
                false, $d->name);
        }
        return ['won' => (bool)$battle['won'], 'reports' => $reports];
    }

    // ------------------------------------------------------------------ the numbers

    /**
     * The committed strength of some units: the sum of each unit's attack times its count (their number, when none of them attacks).
     * @param array<string,int> $units
     */
    public function strength(array $units): float
    {
        $defs = $this->ruleset->units();
        $sum = 0.0;
        $count = 0;
        foreach ($units as $unit => $n) {
            $sum += $n * (float)($defs[$unit]['attack'] ?? 0);
            $count += $n;
        }
        return $sum > 0 ? $sum : (float)$count;
    }

    /**
     * Share each unit type's losses among the members by how many of it each has in the pool (the largest remainders get the leftovers, so
     * the shares add up to the losses, and nobody loses more than it has).
     * @param array<string,int> $losses unit => lost @param array<int,array<string,int>> $pool member => unit => count
     * @return array<int,array<string,int>> member => unit => lost
     */
    public static function spread(array $losses, array $pool): array
    {
        $out = array_fill_keys(array_keys($pool), []);
        foreach ($losses as $unit => $n) {
            $have = [];
            foreach ($pool as $id => $units) {
                $have[$id] = $units[$unit] ?? 0;
            }
            $sum = array_sum($have);
            if ($n <= 0 || $sum <= 0) {
                continue;
            }
            $n = min($n, $sum);
            $base = [];
            $rest = [];
            foreach ($have as $id => $h) {
                $exact = $n * $h / $sum;
                $base[$id] = (int)floor($exact);
                $rest[$id] = $exact - $base[$id];
            }
            arsort($rest);
            $left = $n - array_sum($base);
            foreach (array_keys($rest) as $id) {
                if ($left > 0 && $base[$id] < $have[$id]) {
                    $base[$id]++;
                    $left--;
                }
            }
            foreach ($base as $id => $b) {
                if ($b > 0) {
                    $out[$id][$unit] = $b;
                }
            }
        }
        return $out;
    }

    /**
     * What a battle's outcome changed for the attacker: resources, land, buildings and units by key, and the people and unsettled acres.
     * @return list<array{0:string, 1:?string, 2:int}> the field, its key (null for a number) and the change
     */
    private static function delta(EmpireState $before, EmpireState $after): array
    {
        $out = [];
        foreach (['resources', 'land', 'buildings', 'units'] as $field) {
            $was = $before->{$field};
            $now = $after->{$field};
            foreach (array_unique([...array_keys($was), ...array_keys($now)]) as $key) {
                $change = ($now[$key] ?? 0) - ($was[$key] ?? 0);
                if ($change !== 0) {
                    $out[] = [$field, (string)$key, $change];
                }
            }
        }
        foreach (['population', 'unsettled'] as $field) {
            if ($after->{$field} !== $before->{$field}) {
                $out[] = [$field, null, $after->{$field} - $before->{$field}];
            }
        }
        return $out;
    }

    /**
     * A member's part of a change: a gain is its fraction times `$factor`, rounded down; a cost is its fraction, rounded up.
     * @param list<array{0:string, 1:?string, 2:int}> $delta
     */
    private static function apply(EmpireState $s, array $delta, float $fraction, float $factor): EmpireState
    {
        $changes = [];
        foreach ($delta as [$field, $key, $n]) {
            $part = $n >= 0 ? (int)floor($n * $fraction * $factor) : -(int)ceil(-$n * $fraction);
            if ($part === 0) {
                continue;
            }
            if ($key === null) {
                $changes[$field] = max(0, (int)($changes[$field] ?? $s->{$field}) + $part);
            } else {
                $map = $changes[$field] ?? $s->{$field};
                $map[$key] = max(0, ($map[$key] ?? 0) + $part);
                $changes[$field] = $map;
            }
        }
        return $changes === [] ? $s : $s->with($changes);
    }

    // ------------------------------------------------------------------ rows

    /**
     * @param array<string,mixed> $row
     * @return array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int}
     */
    private static function group(array $row): array
    {
        return ['group_id' => (int)$row['group_id'], 'round_id' => (int)$row['round_id'], 'opener_id' => (int)$row['opener_id'],
            'attack_type' => (string)$row['attack_type'],
            'target_empire_id' => $row['target_empire_id'] === null ? null : (int)$row['target_empire_id'],
            'target_alliance_id' => $row['target_alliance_id'] === null ? null : (int)$row['target_alliance_id'],
            'opened_at' => (int)$row['opened_at'], 'launch_at' => (int)$row['launch_at']];
    }

    /**
     * The open group, locked.
     * @return array{group_id:int, round_id:int, opener_id:int, attack_type:string, target_empire_id:?int, target_alliance_id:?int, opened_at:int, launch_at:int}
     * @throws GameError no_group
     */
    private function lock(int $groupId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM group_attacks WHERE group_id = :g FOR UPDATE', ['g' => $groupId]);
        if ($row === null || $row['status'] !== 'open') {
            throw new GameError('no_group');
        }
        return self::group($row);
    }

    /**
     * The members' committed units, the opener first and the rest as they joined.
     * @return array<int,array<string,int>> empire id => unit => count
     */
    private function members(int $groupId, bool $lock = false): array
    {
        $rows = $this->db->fetchAll(
            'SELECT m.empire_id, m.units, g.opener_id FROM group_attack_members m JOIN group_attacks g ON g.group_id = m.group_id
             WHERE m.group_id = :g ORDER BY (m.empire_id = g.opener_id) DESC, m.joined_at, m.empire_id' . ($lock ? ' FOR UPDATE' : ''),
            ['g' => $groupId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['empire_id']] = self::unitsOf((string)$r['units']);
        }
        return $out;
    }

    /** The empire that leads the group now: its opener, or the first member left when it has gone. @param array<int,mixed> $members */
    private function leaderOf(array $g, array $members): int
    {
        return isset($members[$g['opener_id']]) ? $g['opener_id'] : (int)(array_key_first($members) ?? $g['opener_id']);
    }

    /**
     * The empires the group fights: the target empire, or the members of the target alliance, strongest first.
     * @param array{target_empire_id:?int, target_alliance_id:?int} $g
     * @return list<int>
     */
    private function defenderIds(array $g): array
    {
        if ($g['target_empire_id'] !== null) {
            return [$g['target_empire_id']];
        }
        $members = $this->alliances->members((int)$g['target_alliance_id']);
        usort($members, static fn(array $a, array $b): int => [$b['score'], $a['empire_id']] <=> [$a['score'], $b['empire_id']]);
        return array_map(static fn(array $m): int => $m['empire_id'], $members);
    }

    /** @param array{target_empire_id:?int, target_alliance_id:?int} $g @return array{kind:string, id:int, name:string} */
    private function target(array $g): array
    {
        if ($g['target_empire_id'] !== null) {
            return ['kind' => 'empire', 'id' => $g['target_empire_id'], 'name' => $this->nameOf($g['target_empire_id'])];
        }
        $name = $this->db->fetchValue('SELECT name FROM alliances WHERE alliance_id = :a', ['a' => $g['target_alliance_id']]);
        return ['kind' => 'alliance', 'id' => (int)$g['target_alliance_id'], 'name' => $name === null ? '?' : (string)$name];
    }

    /** @param array{target_empire_id:?int, target_alliance_id:?int} $g */
    private function targetName(array $g): string
    {
        return $this->target($g)['name'];
    }

    private function nameOf(int $empireId): string
    {
        $name = $this->db->fetchValue('SELECT name FROM empires WHERE empire_id = :e', ['e' => $empireId]);
        return $name === null ? '?' : (string)$name;
    }

    /** @param list<int> $ids @return array<int,string> empire id => name */
    private function names(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->nameOf($id);
        }
        return $out;
    }

    /** The members' names for a sentence: "Alice, Bob and Carol". @param list<int> $ids @param array<int,Empire> $e */
    private static function joined(array $ids, array $e): string
    {
        $names = array_map(static fn(int $id): string => $e[$id]->name, $ids);
        $last = array_pop($names);
        return $names === [] ? (string)$last : implode(', ', $names) . ' and ' . $last;
    }

    /** @return array<string,int> */
    private static function unitsOf(string $json): array
    {
        $units = json_decode($json, true);
        return is_array($units) ? array_map('intval', $units) : [];
    }
}
