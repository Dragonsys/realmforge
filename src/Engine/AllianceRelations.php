<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Relations between alliances (`diplomacy.nations.relations`), set by their leaders. They reuse the empire rules: a relation
 * is a **war** or a **treaty** of one of the ruleset's treaty types (RulesetInterface::treaties()).
 *
 * - **War.** An alliance's leader declares war on another alliance at once; the other side may not answer, only the declarer
 *   calls it off. It counts against `diplomacy.max_wars`, as an empire's wars do. Signing a treaty between the two ends it.
 *   Declaring is refused while a treaty (or an offer) is in force between the two.
 * - **Treaty.** The leader proposes a type, the other alliance's leader accepts or declines, the proposer may withdraw it,
 *   and either leader may end an active one once its `binding_hours` have passed. A type that `requires` another is offered
 *   only while that one is in force between the two, and replaces it. Custom terms, `limit` and `group` are not used here:
 *   a treaty between alliances holds the type's own terms.
 * - **Effect.** Every member of one alliance is at war with every member of the other (atWar(), which DiplomacyService
 *   consults, so attacks, ops and the target lists see it), and a treaty gives every member of the two alliances that type's
 *   protection against each other's (treatyBetween(): the type's `peace` rules out attacks and hostile ops, `aid` lets them
 *   send aid). A treaty between two empires themselves goes first. Help in a defence (`defend`, `covert`), tribute and modifiers
 *   stay with treaties between empires. The alliance a member is in counts when it acts, so joining and leaving change an
 *   empire's cover at once. Relations end when an alliance closes.
 *
 * Off (`enabled()`), nothing here is asked: no wars, no treaties, the same answers as before.
 */
final class AllianceRelations
{
    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private AllianceService $alliances,
        private EmpireStore $store,
        private NewsService $news,
        private Clock $clock,
    ) {}

    /** Are relations between alliances part of this game? */
    public function enabled(): bool
    {
        $n = $this->ruleset->nations();
        return $this->alliances->enabled() && $n['enabled'] && $n['relations'];
    }

    /** @throws GameError relations_off */
    private function need(): void
    {
        if (!$this->enabled()) {
            throw new GameError('relations_off');
        }
    }

    // ------------------------------------------------------------------ war

    /**
     * The leader declares war on another alliance.
     * @return int the relation's id
     * @throws GameError relations_off, not_leader, same_alliance, no_such_alliance, treaty_in_force, treaty_exists, at_war, war_limit
     */
    public function declareWar(int $leaderId, int $targetId): int
    {
        $this->need();
        return $this->db->transaction(function (Database $db) use ($leaderId, $targetId): int {
            [$mine, $other] = $this->pair($leaderId, $targetId);
            $current = $this->between($mine['alliance_id'], $other['alliance_id']);
            if ($current !== null && $current['kind'] === 'treaty') {
                throw new GameError($current['status'] === 'active' ? 'treaty_in_force' : 'treaty_exists', ['name' => $other['name']]);
            }
            if ($current !== null) {
                throw new GameError('at_war', ['name' => $other['name']]);
            }
            $max = $this->ruleset->diplomacy()['max_wars'];
            if ($max !== null && (int)$db->fetchValue("SELECT COUNT(*) FROM alliance_relations WHERE alliance_a = :a AND kind = 'war' AND status = 'active'",
                ['a' => $mine['alliance_id']]) >= $max) {
                throw new GameError('war_limit', ['max' => $max]);
            }
            $now = $this->clock->now();
            $db->execute("INSERT INTO alliance_relations (round_id, alliance_a, alliance_b, kind, status, proposed_at, started_at)
                VALUES (:r, :a, :b, 'war', 'active', :now, :now2)",
                ['r' => $mine['round_id'], 'a' => $mine['alliance_id'], 'b' => $other['alliance_id'], 'now' => $now, 'now2' => $now]);
            $id = $db->lastInsertId();
            $this->post($leaderId, 'alliance_war_declared', ['alliance' => $mine['name'], 'other' => $other['name']], true);
            $this->tell($other, 'alliance_war_on_you', ['alliance' => $mine['name']]);
            return $id;
        });
    }

    /**
     * The declaring leader calls the war off.
     * @throws GameError relations_off, not_leader, no_such_alliance, alliance_not_at_war
     */
    public function endWar(int $leaderId, int $targetId): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($leaderId, $targetId): void {
            $mine = $this->alliances->led($leaderId);
            $other = $this->alliance($targetId) ?? throw new GameError('no_such_alliance');
            $ended = $db->execute("UPDATE alliance_relations SET status = 'ended', ended_at = :now, ended_by = :me
                WHERE alliance_a = :a AND alliance_b = :b AND kind = 'war' AND status = 'active'",
                ['now' => $this->clock->now(), 'me' => $mine['alliance_id'], 'a' => $mine['alliance_id'], 'b' => $other['alliance_id']]);
            if ($ended === 0) {
                throw new GameError('alliance_not_at_war');
            }
            $this->post($leaderId, 'alliance_war_ended', ['alliance' => $mine['name'], 'other' => $other['name']], true);
        });
    }

    // ------------------------------------------------------------------ treaties

    /**
     * The leader offers another alliance a treaty of a type.
     * @return int the relation's id
     * @throws GameError relations_off, not_leader, same_alliance, no_such_alliance, unknown, treaty_exists, treaty_requires
     */
    public function propose(int $leaderId, int $targetId, string $type): int
    {
        $this->need();
        $def = $this->ruleset->treaties()[$type] ?? throw new GameError('unknown', ['item' => $type]);
        return $this->db->transaction(function (Database $db) use ($leaderId, $targetId, $type, $def): int {
            [$mine, $other] = $this->pair($leaderId, $targetId);
            $current = $this->between($mine['alliance_id'], $other['alliance_id'], 'treaty');
            $replaces = $this->replaced($mine['alliance_id'], $other['alliance_id'], $def);
            if ($current !== null && ($current['status'] === 'pending' || $replaces === null)) {
                throw new GameError('treaty_exists', ['name' => $other['name']]);
            }
            if ($replaces === null && isset($def['requires'])) {
                throw new GameError('treaty_requires', ['name' => $other['name'], 'type' => $type, 'needs' => (string)$def['requires']]);
            }
            $db->execute("INSERT INTO alliance_relations (round_id, alliance_a, alliance_b, kind, treaty_type, status, proposed_at)
                VALUES (:r, :a, :b, 'treaty', :t, 'pending', :now)",
                ['r' => $mine['round_id'], 'a' => $mine['alliance_id'], 'b' => $other['alliance_id'], 't' => $type, 'now' => $this->clock->now()]);
            $id = $db->lastInsertId();
            $this->tell($other, 'alliance_treaty_offered', ['alliance' => $mine['name'], 'type' => $type]);
            return $id;
        });
    }

    /**
     * The other alliance's leader signs. Ends any war between the two.
     * @throws GameError relations_off, not_leader, no_treaty, treaty_requires
     */
    public function accept(int $leaderId, int $relationId): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($leaderId, $relationId): void {
            $mine = $this->alliances->led($leaderId);
            $r = $this->lock($relationId);
            if ($r['kind'] !== 'treaty' || $r['status'] !== 'pending' || $r['alliance_b'] !== $mine['alliance_id']) {
                throw new GameError('no_treaty');
            }
            $proposer = $this->alliance($r['alliance_a']) ?? throw new GameError('no_treaty');
            $def = $this->ruleset->treaties()[$r['treaty_type']] ?? throw new GameError('no_treaty');
            $replaces = $this->replaced($r['alliance_a'], $r['alliance_b'], $def);
            if (isset($def['requires']) && $replaces === null) {
                throw new GameError('treaty_requires', ['name' => $proposer['name'], 'type' => $r['treaty_type'], 'needs' => (string)$def['requires']]);
            }
            $now = $this->clock->now();
            if ($replaces !== null) {
                $db->execute("UPDATE alliance_relations SET status = 'ended', ended_at = :now, ended_by = :e WHERE relation_id = :id",
                    ['now' => $now, 'e' => $mine['alliance_id'], 'id' => $replaces]);
            }
            $db->execute("UPDATE alliance_relations SET status = 'active', started_at = :now WHERE relation_id = :id", ['now' => $now, 'id' => $relationId]);
            $db->execute("UPDATE alliance_relations SET status = 'ended', ended_at = :now, ended_by = :e
                WHERE kind = 'war' AND status = 'active' AND ((alliance_a = :a AND alliance_b = :b) OR (alliance_a = :b2 AND alliance_b = :a2))",
                ['now' => $now, 'e' => $mine['alliance_id'], 'a' => $r['alliance_a'], 'b' => $r['alliance_b'],
                    'b2' => $r['alliance_b'], 'a2' => $r['alliance_a']]);
            $this->post($leaderId, 'alliance_treaty_signed', ['first' => $proposer['name'], 'second' => $mine['name'], 'type' => $r['treaty_type']], true);
            $this->tell($proposer, 'alliance_treaty_accepted', ['alliance' => $mine['name'], 'type' => $r['treaty_type']]);
        });
    }

    /** The other alliance's leader turns an offer down. @throws GameError relations_off, not_leader, no_treaty */
    public function decline(int $leaderId, int $relationId): void
    {
        $this->closePending($leaderId, $relationId, 'alliance_b', 'declined');
    }

    /** The proposing leader takes an offer back. @throws GameError relations_off, not_leader, no_treaty */
    public function withdraw(int $leaderId, int $relationId): void
    {
        $this->closePending($leaderId, $relationId, 'alliance_a', 'withdrawn');
    }

    /**
     * Either leader ends an active treaty once it is no longer binding.
     * @throws GameError relations_off, not_leader, no_treaty, treaty_binding
     */
    public function end(int $leaderId, int $relationId): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($leaderId, $relationId): void {
            $mine = $this->alliances->led($leaderId);
            $r = $this->lock($relationId);
            if ($r['kind'] !== 'treaty' || $r['status'] !== 'active' || !in_array($mine['alliance_id'], [$r['alliance_a'], $r['alliance_b']], true)) {
                throw new GameError('no_treaty');
            }
            $now = $this->clock->now();
            $until = (int)$r['started_at'] + (int)($this->ruleset->treaties()[$r['treaty_type']]['binding_hours'] ?? 0) * 3600;
            if ($now < $until) {
                throw new GameError('treaty_binding', ['until' => $until]);
            }
            $db->execute("UPDATE alliance_relations SET status = 'ended', ended_at = :now, ended_by = :e WHERE relation_id = :id",
                ['now' => $now, 'e' => $mine['alliance_id'], 'id' => $relationId]);
            $other = $this->alliance($mine['alliance_id'] === $r['alliance_a'] ? $r['alliance_b'] : $r['alliance_a']);
            if ($other !== null) {
                $this->post($leaderId, 'alliance_treaty_broken', ['alliance' => $mine['name'], 'other' => $other['name'], 'type' => $r['treaty_type']], true);
                $this->tell($other, 'alliance_treaty_ended', ['alliance' => $mine['name'], 'type' => $r['treaty_type']]);
            }
        });
    }

    // ------------------------------------------------------------------ reads and the effect on members

    /**
     * An alliance's wars and treaties that are pending or active, newest first.
     * @return list<array{relation_id:int, kind:string, type:?string, other_id:int, other:string, other_tag:string,
     *     proposed_by_me:bool, status:string, proposed_at:int, started_at:?int, binding_until:?int}>
     */
    public function of(int $allianceId): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT r.*, o.name AS other, o.tag AS other_tag FROM alliance_relations r
             JOIN alliances o ON o.alliance_id = IF(r.alliance_a = :me, r.alliance_b, r.alliance_a)
             WHERE (r.alliance_a = :me2 OR r.alliance_b = :me3) AND r.status IN ('pending', 'active') ORDER BY r.relation_id DESC",
            ['me' => $allianceId, 'me2' => $allianceId, 'me3' => $allianceId]
        );
        return array_map(function (array $r) use ($allianceId): array {
            $started = $r['started_at'] === null ? null : (int)$r['started_at'];
            $hours = (int)($this->ruleset->treaties()[(string)$r['treaty_type']]['binding_hours'] ?? 0);
            return ['relation_id' => (int)$r['relation_id'], 'kind' => (string)$r['kind'],
                'type' => $r['treaty_type'] === null ? null : (string)$r['treaty_type'],
                'other_id' => (int)$r['alliance_a'] === $allianceId ? (int)$r['alliance_b'] : (int)$r['alliance_a'],
                'other' => (string)$r['other'], 'other_tag' => (string)$r['other_tag'],
                'proposed_by_me' => (int)$r['alliance_a'] === $allianceId, 'status' => (string)$r['status'],
                'proposed_at' => (int)$r['proposed_at'], 'started_at' => $started,
                'binding_until' => $r['kind'] === 'treaty' && $started !== null ? $started + $hours * 3600 : null];
        }, $rows);
    }

    /** Are the alliances of the two empires at war, either one having declared it? */
    public function atWar(int $a, int $b): bool
    {
        return $this->enabled() && $this->fetchRelation($a, $b, 'war') !== null;
    }

    /** The type of the active treaty between the alliances of the two empires, or null. */
    public function treatyBetween(int $a, int $b): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $type = $this->fetchRelation($a, $b, 'treaty');
        return $type === null ? null : (string)$type;
    }

    /**
     * The empires that count as the empire's partners through its alliance's peaceful treaties: the members of the alliances
     * it has a treaty of a type with `peace` with.
     * @return list<int>
     */
    public function partners(int $empireId): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT r.treaty_type, m2.empire_id FROM alliance_members m1
             JOIN alliance_relations r ON r.kind = 'treaty' AND r.status = 'active' AND (r.alliance_a = m1.alliance_id OR r.alliance_b = m1.alliance_id)
             JOIN alliance_members m2 ON m2.alliance_id = IF(r.alliance_a = m1.alliance_id, r.alliance_b, r.alliance_a)
             WHERE m1.empire_id = :e ORDER BY m2.empire_id", ['e' => $empireId]) as $r) {
            if ($this->ruleset->treaties()[(string)$r['treaty_type']]['peace'] ?? true) {
                $out[] = (int)$r['empire_id'];
            }
        }
        return $out;
    }

    /** Inside AllianceService's transaction, before an alliance closes: the alliances it dealt with are told. */
    public function closing(int $allianceId): void
    {
        $self = $this->alliance($allianceId);
        $rows = $this->db->fetchAll("SELECT IF(alliance_a = :me, alliance_b, alliance_a) AS other FROM alliance_relations
            WHERE (alliance_a = :me2 OR alliance_b = :me3) AND status IN ('pending', 'active')", ['me' => $allianceId, 'me2' => $allianceId, 'me3' => $allianceId]);
        foreach ($rows as $r) {
            $other = $this->alliance((int)$r['other']);
            if ($self !== null && $other !== null) {
                $this->tell($other, 'alliance_relation_closed', ['alliance' => $self['name']]);
            }
        }
        $this->db->execute('DELETE FROM alliance_relations WHERE alliance_a = :a OR alliance_b = :b', ['a' => $allianceId, 'b' => $allianceId]);
    }

    // ------------------------------------------------------------------ inside

    /**
     * Both alliances: the leader's own (locked), and the other in the same round.
     * @return array{array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string},
     *     array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string}}
     * @throws GameError not_leader, same_alliance, no_such_alliance
     */
    private function pair(int $leaderId, int $targetId): array
    {
        $mine = $this->alliances->led($leaderId);
        if ($mine['alliance_id'] === $targetId) {
            throw new GameError('same_alliance');
        }
        $other = $this->alliance($targetId);
        if ($other === null || $other['round_id'] !== $mine['round_id']) {
            throw new GameError('no_such_alliance');
        }
        return [$mine, $other];
    }

    /** @return array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string}|null */
    private function alliance(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM alliances WHERE alliance_id = :a', ['a' => $id]);
        return $row === null ? null : AllianceService::alliance($row);
    }

    /**
     * The pending or active relation between two alliances, either way; with $kind only that kind. An active one comes first.
     * @return array{relation_id:int, kind:string, status:string}|null
     */
    private function between(int $a, int $b, ?string $kind = null): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT relation_id, kind, status FROM alliance_relations WHERE status IN ('pending', 'active')
               AND ((alliance_a = :a AND alliance_b = :b) OR (alliance_a = :b2 AND alliance_b = :a2))" . ($kind === null ? '' : ' AND kind = :k')
            . " ORDER BY status = 'active' DESC LIMIT 1",
            ['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b] + ($kind === null ? [] : ['k' => $kind])
        );
        return $row === null ? null : ['relation_id' => (int)$row['relation_id'], 'kind' => (string)$row['kind'], 'status' => (string)$row['status']];
    }

    /** The active treaty an upgrade type would replace, between two alliances. @param array<string,mixed> $def */
    private function replaced(int $a, int $b, array $def): ?int
    {
        if (!isset($def['requires'])) {
            return null;
        }
        $id = $this->db->fetchValue(
            "SELECT relation_id FROM alliance_relations WHERE kind = 'treaty' AND status = 'active' AND treaty_type = :t
               AND ((alliance_a = :a AND alliance_b = :b) OR (alliance_a = :b2 AND alliance_b = :a2))",
            ['t' => (string)$def['requires'], 'a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]
        );
        return $id === null ? null : (int)$id;
    }

    /** The relation of a kind in force between the alliances the two empires are in: a war's id, or a treaty's type. */
    private function fetchRelation(int $a, int $b, string $kind): int|string|null
    {
        $value = $this->db->fetchValue(
            "SELECT IF(r.kind = 'treaty', r.treaty_type, r.relation_id) FROM alliance_members x
             JOIN alliance_members y ON y.empire_id = :b AND y.alliance_id <> x.alliance_id
             JOIN alliance_relations r ON r.kind = :k AND r.status = 'active'
               AND ((r.alliance_a = x.alliance_id AND r.alliance_b = y.alliance_id) OR (r.alliance_a = y.alliance_id AND r.alliance_b = x.alliance_id))
             WHERE x.empire_id = :a LIMIT 1",
            ['a' => $a, 'b' => $b, 'k' => $kind]
        );
        return $value === null ? null : ($kind === 'war' ? (int)$value : (string)$value);
    }

    /**
     * @return array{relation_id:int, alliance_a:int, alliance_b:int, kind:string, treaty_type:string, status:string, started_at:?int}
     * @throws GameError no_treaty
     */
    private function lock(int $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM alliance_relations WHERE relation_id = :id FOR UPDATE', ['id' => $id]) ?? throw new GameError('no_treaty');
        return ['relation_id' => (int)$row['relation_id'], 'alliance_a' => (int)$row['alliance_a'], 'alliance_b' => (int)$row['alliance_b'],
            'kind' => (string)$row['kind'], 'treaty_type' => (string)($row['treaty_type'] ?? ''), 'status' => (string)$row['status'],
            'started_at' => $row['started_at'] === null ? null : (int)$row['started_at']];
    }

    /** @throws GameError relations_off, not_leader, no_treaty */
    private function closePending(int $leaderId, int $relationId, string $side, string $status): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($leaderId, $relationId, $side, $status): void {
            $mine = $this->alliances->led($leaderId);
            $r = $this->lock($relationId);
            if ($r['kind'] !== 'treaty' || $r['status'] !== 'pending' || $r[$side] !== $mine['alliance_id']) {
                throw new GameError('no_treaty');
            }
            $db->execute('UPDATE alliance_relations SET status = :s, ended_at = :now, ended_by = :e WHERE relation_id = :id',
                ['s' => $status, 'now' => $this->clock->now(), 'e' => $mine['alliance_id'], 'id' => $relationId]);
            if ($status === 'declined' && ($proposer = $this->alliance($r['alliance_a'])) !== null) {
                $this->tell($proposer, 'alliance_treaty_declined', ['alliance' => $mine['name'], 'type' => $r['treaty_type']]);
            }
        });
    }

    /**
     * Public news with the leader as its subject.
     * @param array<string,string> $params
     */
    private function post(int $leaderId, string $event, array $params, bool $public): void
    {
        $e = $this->store->load($leaderId);
        if ($e !== null) {
            $this->news->post($e->roundId, $e->id, $event, $params, $public, $e->name);
        }
    }

    /**
     * A notice for an alliance's leader.
     * @param array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string} $alliance
     * @param array<string,string> $params
     */
    private function tell(array $alliance, string $event, array $params): void
    {
        $leader = $this->store->load($alliance['leader_id']);
        if ($leader !== null) {
            $this->news->post($leader->roundId, $leader->id, $event, $params, false, $leader->name);
        }
    }
}
