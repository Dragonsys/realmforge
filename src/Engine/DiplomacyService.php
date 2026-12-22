<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Treaties, war and ally aid between empires of one round.
 *
 * - **Treaties** come in the ruleset's types (RulesetInterface::treaties()). One empire proposes, the other accepts
 *   or declines, and the proposer may withdraw a pending one. Two empires hold at most one treaty, pending or active,
 *   at a time. An active treaty can't be ended until binding_hours have passed since it started. Signing ends any war
 *   between the two; signing and breaking post public news.
 * - **War**: an empire declares war on one with which it has no treaty, up to diplomacy.max_wars at once. With diplomacy.require_war, attacks need a
 *   war between the two (either side's declaration); a war also lifts the score range. The declarer ends it.
 * - **Peace**: a treaty with peace (the default) or a shared alliance rules out attacks and hostile ops.
 * - **Help**: a partner whose treaty has defend lends that share of its army to a defence; covert lends that share
 *   of its agents (or mages) against hostile ops. Treaty modifiers act on both while active (EmpireStore).
 * - **Sides**: the proposer and the acceptor may have their own terms (`proposer`, `acceptor`; Treaties::term()): a
 *   partner lends by its own side's defend and covert, and a side with `tribute` pays that share of its income each
 *   tick to the other (TurnService).
 * - **Precedence**: a type that `requires` another is offered only while that one is in force between the two, and
 *   replaces it when signed (an upgrade). A partner whose treaty with the aggressor has `blocks_defend` lends no help
 *   against it.
 * - **Custom terms**: a type with `custom` bounds lets the proposer set defend, covert, tribute (paid by the acceptor)
 *   and binding_hours within them (Treaties::terms()); they are stored with the treaty and read wherever its type is.
 * - **Limits**: a type's `limit` counts its own treaties; a type in a `group` also counts against the group's limit
 *   (treatyGroups()), with every type in the group.
 * - **Aid**: resources or units sent to a partner whose treaty has aid, for diplomacy.aid_turns, at most
 *   diplomacy.aid_daily times a day, each item at most diplomacy.aid_share of what the sender holds. With
 *   diplomacy.aid off, sending aid is refused with `aid_off`.
 * - **Between alliances** (diplomacy.nations, AllianceRelations): treatyBetween() and atWar() also answer for the alliances the two
 *   empires are in, so every member is at war with, or covered by a treaty with, the members of the other alliance. A treaty between
 *   the two empires themselves goes first.
 */
final class DiplomacyService
{
    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private TurnService $turns,
        private AllianceService $alliances,
        private NewsService $news,
        private Clock $clock,
        private ?Protection $protection = null,
        private ?Management $management = null,
        private ?AllianceRelations $relations = null,
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->treaties() !== [];
    }

    /** Is sending aid part of this game (`diplomacy.aid`; a treaty must still allow it between the two)? */
    public function aidOn(): bool
    {
        return $this->ruleset->diplomacy()['aid'];
    }

    /**
     * Offer a treaty of a type to another empire, with terms within the type's `custom` bounds when it has them, paying
     * the turns `management.treaty` costs (in WorldCalendar, a proposal that costs turns is planned instead).
     * @param array<string,mixed> $terms
     * @return int the treaty's id
     * @throws GameError unknown, self_target, no_target, treaty_exists, treaty_limit, bad_terms, treaty_requires, no_turns,
     *     plan_it
     */
    public function propose(int $empireId, int $targetId, string $type, array $terms = []): int
    {
        if (($this->management?->cost('treaty') ?? 0) < 1) {
            return $this->proposeNow($empireId, $targetId, $type, $terms);
        }
        $id = 0;
        $this->empires->change($empireId, function (Empire $e) use ($targetId, $type, $terms, &$id): void {
            $this->management?->charge($e, 'treaty');
            $id = $this->proposeNow($e->id, $targetId, $type, $terms);
        });
        return $id;
    }

    /**
     * propose() without the turns `management.treaty` costs (a planned proposal in WorldCalendar).
     * @param array<string,mixed> $terms
     * @throws GameError unknown, self_target, no_target, treaty_exists, treaty_limit, bad_terms, treaty_requires
     */
    public function proposeNow(int $empireId, int $targetId, string $type, array $terms = []): int
    {
        $def = $this->def($type);
        $terms = Treaties::terms($def, $terms);
        return $this->db->transaction(function (Database $db) use ($empireId, $targetId, $type, $def, $terms): int {
            [$a, $b] = $this->pair($empireId, $targetId);
            $replaces = $this->replaced($a->id, $b->id, $def);
            if (($replaces === null && $this->current($a->id, $b->id) !== null) || $this->pending($a->id, $b->id)) {
                throw new GameError('treaty_exists', ['name' => $b->name]);
            }
            if ($replaces === null && isset($def['requires'])) {
                throw new GameError('treaty_requires', ['name' => $b->name, 'type' => $type, 'needs' => (string)$def['requires']]);
            }
            $this->checkLimit($a, $type, $def, $replaces ?? 0);
            $db->execute(
                "INSERT INTO treaties (round_id, treaty_type, empire_a, empire_b, status, terms, proposed_at)
                 VALUES (:r, :t, :a, :b, 'pending', :terms, :now)",
                ['r' => $a->roundId, 't' => $type, 'a' => $a->id, 'b' => $b->id, 'now' => $this->clock->now(),
                    'terms' => $terms === null ? null : (string)json_encode($terms, JSON_THROW_ON_ERROR)]
            );
            $id = $db->lastInsertId();
            $this->news->post($b->roundId, $b->id, 'treaty_offered', ['empire' => $a->name, 'type' => $type], false, $b->name);
            return $id;
        });
    }

    /**
     * The offered empire signs, paying the turns `management.treaty` costs. Ends any war between the two.
     * @throws GameError no_treaty, treaty_limit, no_turns
     */
    public function accept(int $empireId, int $treatyId): void
    {
        if (($this->management?->cost('treaty') ?? 0) < 1) {
            $this->acceptNow($empireId, $treatyId);
            return;
        }
        $proposer = (int)$this->db->fetchValue('SELECT empire_a FROM treaties WHERE treaty_id = :id', ['id' => $treatyId]);
        if ($proposer === 0 || $proposer === $empireId) {
            throw new GameError('no_treaty');
        }
        $this->empires->changeBoth($proposer, $empireId, function (Empire $a, Empire $b) use ($treatyId): void {
            $this->management?->charge($b, 'treaty', false);
            $this->acceptNow($b->id, $treatyId);
        }, ['actor' => $empireId]);
    }

    /** accept() without the turns. @throws GameError no_treaty, treaty_limit */
    private function acceptNow(int $empireId, int $treatyId): void
    {
        $this->db->transaction(function (Database $db) use ($empireId, $treatyId): void {
            $t = $this->lockTreaty($treatyId);
            if ($t['status'] !== 'pending' || $t['empire_b'] !== $empireId) {
                throw new GameError('no_treaty');
            }
            $def = $this->def($t['treaty_type']);
            // lock the lower id first, as EmpireService::changeAll() does
            $locked = [];
            foreach ([min($t['empire_a'], $t['empire_b']), max($t['empire_a'], $t['empire_b'])] as $id) {
                $locked[$id] = $this->store->load($id, true) ?? throw new GameError('no_treaty');
            }
            [$a, $b] = [$locked[$t['empire_a']], $locked[$t['empire_b']]];
            $replaces = $this->replaced($a->id, $b->id, $def);
            if (isset($def['requires']) && $replaces === null) {
                throw new GameError('treaty_requires', ['name' => $a->name, 'type' => $t['treaty_type'], 'needs' => (string)$def['requires']]);
            }
            $this->checkLimit($a, $t['treaty_type'], $def, $replaces ?? $treatyId);
            $this->checkLimit($b, $t['treaty_type'], $def, $replaces ?? $treatyId);
            $now = $this->clock->now();
            if ($replaces !== null) {
                $db->execute("UPDATE treaties SET status = 'ended', ended_at = :now, ended_by = :e WHERE treaty_id = :id",
                    ['now' => $now, 'e' => $empireId, 'id' => $replaces]);
            }
            $db->execute("UPDATE treaties SET status = 'active', started_at = :now WHERE treaty_id = :id",
                ['now' => $now, 'id' => $treatyId]);
            $db->execute(
                'UPDATE wars SET ended_at = :now WHERE ended_at IS NULL
                   AND ((declarer_id = :a AND target_id = :b) OR (declarer_id = :b2 AND target_id = :a2))',
                ['now' => $now, 'a' => $a->id, 'b' => $b->id, 'a2' => $a->id, 'b2' => $b->id]
            );
            $this->news->post($a->roundId, $a->id, 'treaty_signed',
                ['first' => $a->name, 'second' => $b->name, 'type' => $t['treaty_type']], true, $a->name);
            $this->news->post($a->roundId, $a->id, 'treaty_accepted', ['empire' => $b->name, 'type' => $t['treaty_type']],
                false, $a->name);
        });
    }

    /** The offered empire turns a pending treaty down. @throws GameError no_treaty */
    public function decline(int $empireId, int $treatyId): void
    {
        $this->closePending($empireId, $treatyId, 'empire_b', 'declined');
    }

    /** The proposer takes back a pending treaty. @throws GameError no_treaty */
    public function withdraw(int $empireId, int $treatyId): void
    {
        $this->closePending($empireId, $treatyId, 'empire_a', 'withdrawn');
    }

    /** Either side ends an active treaty once it is no longer binding. @throws GameError no_treaty, treaty_binding */
    public function end(int $empireId, int $treatyId): void
    {
        $this->db->transaction(function (Database $db) use ($empireId, $treatyId): void {
            $t = $this->lockTreaty($treatyId);
            if ($t['status'] !== 'active' || !in_array($empireId, [$t['empire_a'], $t['empire_b']], true)) {
                throw new GameError('no_treaty');
            }
            $now = $this->clock->now();
            $until = (int)$t['started_at'] + (int)(Treaties::apply($this->ruleset->treaties()[$t['treaty_type']] ?? [], $t['terms'])['binding_hours'] ?? 0) * 3600;
            if ($now < $until) {
                throw new GameError('treaty_binding', ['until' => $until]);
            }
            $db->execute("UPDATE treaties SET status = 'ended', ended_at = :now, ended_by = :e WHERE treaty_id = :id",
                ['now' => $now, 'e' => $empireId, 'id' => $treatyId]);
            $me = $this->store->load($empireId);
            $other = $this->store->load($empireId === $t['empire_a'] ? $t['empire_b'] : $t['empire_a']);
            if ($me !== null && $other !== null) {
                $this->news->post($me->roundId, $me->id, 'treaty_broken',
                    ['empire' => $me->name, 'other' => $other->name, 'type' => $t['treaty_type']], true, $me->name);
                $this->news->post($other->roundId, $other->id, 'treaty_ended', ['empire' => $me->name, 'type' => $t['treaty_type']],
                    false, $other->name);
            }
        });
    }

    /**
     * The empire's pending and active treaties, newest first, with its role (proposer or acceptor) and the tribute it
     * has paid and received under each.
     * @return list<array{treaty_id:int, type:string, other_id:int, other:string, proposed_by_me:bool, status:string,
     *     proposed_at:int, started_at:?int, binding_until:?int, role:string, paid:array<string,int>, received:array<string,int>,
     *     terms:array<string,int|float>|null}>
     */
    public function treaties(int $empireId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT t.*, e.name AS other FROM treaties t
             JOIN empires e ON e.empire_id = IF(t.empire_a = :me, t.empire_b, t.empire_a)
             WHERE (t.empire_a = :me2 OR t.empire_b = :me3) AND t.status IN ('pending', 'active')
             ORDER BY t.treaty_id DESC",
            ['me' => $empireId, 'me2' => $empireId, 'me3' => $empireId]
        );
        $tribute = [];
        if (Treaties::hasTribute($this->ruleset->treaties()) && $rows !== []) {
            foreach ($this->db->fetchAll('SELECT treaty_id, payer_id, resource, amount FROM treaty_tribute WHERE treaty_id IN ('
                . implode(',', array_map(static fn(array $r): int => (int)$r['treaty_id'], $rows)) . ') ORDER BY resource') as $x) {
                $tribute[(int)$x['treaty_id']][(int)$x['payer_id'] === $empireId ? 'paid' : 'received'][(string)$x['resource']] = (int)$x['amount'];
            }
        }
        return array_map(function (array $r) use ($empireId, $tribute): array {
            $started = $r['started_at'] === null ? null : (int)$r['started_at'];
            $terms = Treaties::decode($r['terms']);
            $hours = (int)(Treaties::apply($this->ruleset->treaties()[$r['treaty_type']] ?? [], $terms)['binding_hours'] ?? 0);
            return ['treaty_id' => (int)$r['treaty_id'], 'type' => (string)$r['treaty_type'],
                'other_id' => (int)$r['empire_a'] === $empireId ? (int)$r['empire_b'] : (int)$r['empire_a'],
                'other' => (string)$r['other'], 'proposed_by_me' => (int)$r['empire_a'] === $empireId,
                'status' => (string)$r['status'], 'proposed_at' => (int)$r['proposed_at'], 'started_at' => $started,
                'binding_until' => $started === null ? null : $started + $hours * 3600,
                'role' => (int)$r['empire_a'] === $empireId ? 'proposer' : 'acceptor',
                'paid' => $tribute[(int)$r['treaty_id']]['paid'] ?? [], 'received' => $tribute[(int)$r['treaty_id']]['received'] ?? [],
                'terms' => $terms];
        }, $rows);
    }

    /** @throws GameError no_aid unless an active treaty between the two allows aid */
    public function checkAid(Empire $s, Empire $r): void
    {
        $type = $this->treatyBetween($s->id, $r->id);
        if ($type === null || !($this->ruleset->treaties()[$type]['aid'] ?? false)) {
            throw new GameError('no_aid', ['name' => $r->name]);
        }
    }

    /** The active treaty type between two empires, or null. */
    public function treatyBetween(int $a, int $b): ?string
    {
        $type = $this->db->fetchValue(
            "SELECT treaty_type FROM treaties WHERE status = 'active'
               AND ((empire_a = :a AND empire_b = :b) OR (empire_a = :b2 AND empire_b = :a2))",
            ['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]
        );
        return $type === null ? $this->relations?->treatyBetween($a, $b) : (string)$type;
    }

    /**
     * Declare war on an empire it is not at war with already (a war the other side declared counts).
     * @return int the war's id
     * @throws GameError self_target, no_target, treaty_in_force, allied, at_war, war_limit
     */
    public function declareWar(int $empireId, int $targetId): int
    {
        return $this->db->transaction(function (Database $db) use ($empireId, $targetId): int {
            [$a, $b] = $this->pair($empireId, $targetId);
            if ($this->current($a->id, $b->id) === 'active' || $this->relations?->treatyBetween($a->id, $b->id) !== null) {
                throw new GameError('treaty_in_force', ['name' => $b->name]);
            }
            if ($this->alliances->together($a->id, $b->id)) {
                throw new GameError('allied', ['name' => $b->name]);
            }
            if ($this->atWar($a->id, $b->id)) {   // a war either side declared
                throw new GameError('at_war', ['name' => $b->name]);
            }
            $max = $this->ruleset->diplomacy()['max_wars'];
            if ($max !== null && (int)$db->fetchValue('SELECT COUNT(*) FROM wars WHERE declarer_id = :a AND ended_at IS NULL',
                ['a' => $a->id]) >= $max) {
                throw new GameError('war_limit', ['max' => $max]);
            }
            $db->execute('INSERT INTO wars (round_id, declarer_id, target_id, declared_at) VALUES (:r, :a, :b, :now)',
                ['r' => $a->roundId, 'a' => $a->id, 'b' => $b->id, 'now' => $this->clock->now()]);
            $id = $db->lastInsertId();
            $this->news->post($a->roundId, $a->id, 'war_declared', ['empire' => $a->name, 'target' => $b->name], true, $a->name);
            $this->news->post($b->roundId, $b->id, 'war_on_you', ['empire' => $a->name], false, $b->name);
            return $id;
        });
    }

    /** The declarer calls off its war on an empire. @throws GameError not_at_war */
    public function endWar(int $empireId, int $targetId): void
    {
        $this->db->transaction(function (Database $db) use ($empireId, $targetId): void {
            $ended = $db->execute('UPDATE wars SET ended_at = :now WHERE declarer_id = :a AND target_id = :b AND ended_at IS NULL',
                ['now' => $this->clock->now(), 'a' => $empireId, 'b' => $targetId]);
            if ($ended === 0) {
                throw new GameError('not_at_war');
            }
            $a = $this->store->load($empireId);
            $b = $this->store->load($targetId);
            if ($a !== null && $b !== null) {
                $this->news->post($a->roundId, $a->id, 'war_ended', ['empire' => $a->name, 'target' => $b->name], true, $a->name);
            }
        });
    }

    /**
     * The wars the empire is in, either side, newest first.
     * @return list<array{war_id:int, other_id:int, other:string, declared_by_me:bool, declared_at:int}>
     */
    public function wars(int $empireId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT w.*, e.name AS other FROM wars w
             JOIN empires e ON e.empire_id = IF(w.declarer_id = :me, w.target_id, w.declarer_id)
             WHERE (w.declarer_id = :me2 OR w.target_id = :me3) AND w.ended_at IS NULL ORDER BY w.war_id DESC',
            ['me' => $empireId, 'me2' => $empireId, 'me3' => $empireId]
        );
        return array_map(static fn(array $r): array => ['war_id' => (int)$r['war_id'],
            'other_id' => (int)$r['declarer_id'] === $empireId ? (int)$r['target_id'] : (int)$r['declarer_id'],
            'other' => (string)$r['other'], 'declared_by_me' => (int)$r['declarer_id'] === $empireId,
            'declared_at' => (int)$r['declared_at']], $rows);
    }

    /** Is either empire at war with the other? */
    public function atWar(int $a, int $b): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM wars WHERE ended_at IS NULL
               AND ((declarer_id = :a AND target_id = :b) OR (declarer_id = :b2 AND target_id = :a2))',
            ['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]
        ) !== null || ($this->relations?->atWar($a, $b) ?? false);
    }

    /**
     * May $a turn hostile on $d? Treaties with peace and shared alliances rule it out; with $attack and
     * diplomacy.require_war, an attack also needs a war between the two.
     * @return bool whether the two are at war (which lifts the score range)
     * @throws GameError treaty_peace, allied, no_war
     */
    public function checkHostile(Empire $a, Empire $d, bool $attack): bool
    {
        $type = $this->treatyBetween($a->id, $d->id);
        if ($type !== null && ($this->ruleset->treaties()[$type]['peace'] ?? true)) {
            throw new GameError('treaty_peace', ['name' => $d->name, 'type' => $type]);
        }
        if ($this->alliances->together($a->id, $d->id)) {
            throw new GameError('allied', ['name' => $d->name]);
        }
        $war = $this->atWar($a->id, $d->id);
        if ($attack && !$war && $this->ruleset->diplomacy()['require_war']) {
            throw new GameError('no_war', ['name' => $d->name]);
        }
        return $war;
    }

    /**
     * Partners whose active treaties lend help of a kind (defend or covert) to the empire, lowest id first. Each lends
     * by its own side's terms: one share, or (defend) military unit => share. With $against, the aggressor, a partner
     * whose own treaty with it has `blocks_defend` lends nothing, and the aggressor never helps against itself.
     * @return array<int,float|array<string,float>> empire id => share
     */
    public function helpers(int $empireId, string $kind, ?int $against = null): array
    {
        $treaties = $this->ruleset->treaties();
        $any = false;
        foreach ($treaties as $def) {
            foreach (Treaties::ROLES as $role) {
                $any = $any || self::lends(Treaties::term($def, $role, $kind)) || isset($def['custom'][$kind]);
            }
        }
        if (!$any) {
            return [];
        }
        $out = [];
        $rows = $this->db->fetchAll(
            "SELECT treaty_type, empire_a, terms, IF(empire_a = :me, empire_b, empire_a) AS ally FROM treaties
             WHERE status = 'active' AND (empire_a = :me2 OR empire_b = :me3)",
            ['me' => $empireId, 'me2' => $empireId, 'me3' => $empireId]
        );
        foreach ($rows as $r) {
            $role = (int)$r['empire_a'] === (int)$r['ally'] ? 'proposer' : 'acceptor';
            $share = Treaties::term(Treaties::apply($treaties[$r['treaty_type']] ?? [], Treaties::decode($r['terms'])), $role, $kind);
            if (self::lends($share)) {
                $out[(int)$r['ally']] = is_array($share) ? array_map('floatval', $share) : (float)$share;
            }
        }
        if ($against !== null) {
            unset($out[$against]);
            foreach (array_keys($out) as $ally) {
                $type = $this->treatyBetween($ally, $against);
                if ($type !== null && ($treaties[$type]['blocks_defend'] ?? false) === true) {
                    unset($out[$ally]);
                }
            }
        }
        ksort($out);
        return $out;
    }

    /** Does a defend or covert term lend anything? */
    private static function lends(mixed $share): bool
    {
        return is_array($share) ? array_filter($share, static fn(mixed $s): bool => (float)$s > 0) !== [] : (float)($share ?? 0) > 0;
    }

    /**
     * Send resources and units to a partner whose treaty allows aid.
     * @param array<string,mixed> $resources
     * @param array<string,mixed> $units
     * @throws GameError aid_off, plan_orders, self_target, no_target, no_aid, aid_limit, aid_share, bad_count, unknown,
     *     no_turns
     */
    public function sendAid(int $senderId, int $recipientId, array $resources, array $units): void
    {
        if (!$this->aidOn()) {
            throw new GameError('aid_off');
        }
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $resources = $this->goods($resources, $this->ruleset->resources());
        $units = $this->goods($units, $this->ruleset->units());
        if ($resources === [] && $units === []) {
            throw new GameError('bad_count');
        }
        $settings = $this->ruleset->diplomacy();
        $this->empires->changeBoth($senderId, $recipientId,
            function (Empire $s, Empire $r) use ($resources, $units, $settings): void {
                if ($s->roundId !== $r->roundId) {
                    throw new GameError('no_target');
                }
                $this->protection?->check('aid', $s, $r);
                $this->checkAid($s, $r);
                $now = $this->clock->now();
                $sent = (int)$this->db->fetchValue('SELECT COUNT(*) FROM aid_log WHERE sender_id = :s AND sent_at > :since',
                    ['s' => $s->id, 'since' => $now - 86400]);
                if ($sent >= $settings['aid_daily']) {
                    throw new GameError('aid_limit', ['max' => $settings['aid_daily']]);
                }
                $this->turns->pay($s, $settings['aid_turns']);
                $mine = $s->state->resources;
                foreach ($resources as $key => $count) {
                    $this->checkShare($key, $count, $mine[$key] ?? 0, $settings['aid_share']);
                    $mine[$key] -= $count;
                }
                $myUnits = $s->state->units;
                foreach ($units as $key => $count) {
                    $this->checkShare($key, $count, $myUnits[$key] ?? 0, $settings['aid_share']);
                    $myUnits[$key] -= $count;
                }
                $s->state = $s->state->with(['resources' => $mine, 'units' => $myUnits]);
                $r->state = Costs::arrive($this->ruleset, $resources + $units, $s->state, $r->state, 'aid');
                $this->db->execute('INSERT INTO aid_log (sender_id, recipient_id, goods, sent_at) VALUES (:s, :r, :g, :now)',
                    ['s' => $s->id, 'r' => $r->id, 'now' => $now,
                        'g' => (string)json_encode(['resources' => $resources, 'units' => $units], JSON_THROW_ON_ERROR)]);
                $this->news->post($r->roundId, $r->id, 'aid_received',
                    ['empire' => $s->name, 'goods' => $resources + $units], false, $r->name);
            });
    }

    /** @throws GameError aid_share */
    private function checkShare(string $key, int $count, int $have, float $share): void
    {
        $max = (int)floor($have * $share);
        if ($count > $max) {
            throw new GameError('aid_share', ['item' => $key, 'max' => $max]);
        }
    }

    /**
     * @param array<string,mixed> $items
     * @param array<string,mixed> $known
     * @return array<string,int> without the empty ones
     * @throws GameError unknown, bad_count
     */
    private function goods(array $items, array $known): array
    {
        $out = [];
        foreach ($items as $key => $count) {
            $count = is_int($count) ? $count : (is_string($count) && ctype_digit($count) ? (int)$count : -1);
            if ($count === 0) {
                continue;
            }
            if (!isset($known[$key])) {
                throw new GameError('unknown', ['item' => (string)$key]);
            }
            if ($count < 0 || $count > OrderService::MAX_UNITS) {
                throw new GameError('bad_count');
            }
            $out[(string)$key] = $count;
        }
        return $out;
    }

    /**
     * @return array<string,mixed>
     * @throws GameError unknown
     */
    private function def(string $type): array
    {
        return $this->ruleset->treaties()[$type] ?? throw new GameError('unknown', ['item' => $type]);
    }

    /**
     * Both empires, the first locked, for a proposal or declaration.
     * @return array{Empire, Empire}
     * @throws GameError self_target, no_target, empire_out, target_out
     */
    private function pair(int $empireId, int $targetId): array
    {
        if ($empireId === $targetId) {
            throw new GameError('self_target');
        }
        $a = $this->store->load($empireId, true) ?? throw new GameError('no_empire');
        $b = $this->store->load($targetId);
        if ($b === null || $b->roundId !== $a->roundId) {
            throw new GameError('no_target');
        }
        if (!$a->inPlay()) {
            throw new GameError('empire_out', ['name' => $a->name]);
        }
        if (!$b->inPlay()) {
            throw new GameError('target_out', ['name' => $b->name]);
        }
        return [$a, $b];
    }

    /**
     * The active treaty a type with `requires` would replace: the one of the required type in force between the two.
     * @param array<string,mixed> $def
     */
    private function replaced(int $a, int $b, array $def): ?int
    {
        if (!isset($def['requires'])) {
            return null;
        }
        $id = $this->db->fetchValue(
            "SELECT treaty_id FROM treaties WHERE status = 'active' AND treaty_type = :t
               AND ((empire_a = :a AND empire_b = :b) OR (empire_a = :b2 AND empire_b = :a2))",
            ['t' => (string)$def['requires'], 'a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]
        );
        return $id === null ? null : (int)$id;
    }

    /** Is a treaty offered between the two, either way, and not yet answered? */
    private function pending(int $a, int $b): bool
    {
        return $this->db->fetchValue(
            "SELECT 1 FROM treaties WHERE status = 'pending'
               AND ((empire_a = :a AND empire_b = :b) OR (empire_a = :b2 AND empire_b = :a2))",
            ['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]
        ) !== null;
    }

    /** The status of the pending or active treaty between two empires, or null. */
    private function current(int $a, int $b): ?string
    {
        $status = $this->db->fetchValue(
            "SELECT status FROM treaties WHERE status IN ('pending', 'active')
               AND ((empire_a = :a AND empire_b = :b) OR (empire_a = :b2 AND empire_b = :a2))
             ORDER BY status = 'active' DESC LIMIT 1",
            ['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]
        );
        return $status === null ? null : (string)$status;
    }

    /**
     * @param array<string,mixed> $def
     * @throws GameError treaty_limit
     */
    private function checkLimit(Empire $e, string $type, array $def, int $except = 0): void
    {
        $group = $def['group'] ?? null;
        $groupLimit = $group === null ? null : ($this->ruleset->treatyGroups()[$group] ?? null);
        if ($groupLimit !== null) {
            $params = ['e' => $e->id, 'e2' => $e->id, 'x' => $except];
            $in = [];
            foreach (array_keys(array_filter($this->ruleset->treaties(), static fn(array $t): bool => ($t['group'] ?? null) === $group)) as $i => $t) {
                $in[] = ":t$i";
                $params["t$i"] = (string)$t;
            }
            $held = (int)$this->db->fetchValue(
                'SELECT COUNT(*) FROM treaties WHERE treaty_type IN (' . implode(',', $in) . ")
                   AND status = 'active' AND (empire_a = :e OR empire_b = :e2) AND treaty_id <> :x",
                $params
            );
            if ($held >= $groupLimit) {
                throw new GameError('treaty_group_limit', ['name' => $e->name, 'group' => (string)$group, 'max' => $groupLimit]);
            }
        }
        if (($def['limit'] ?? null) === null) {
            return;
        }
        $held = (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM treaties WHERE treaty_type = :t AND status = 'active' AND (empire_a = :e OR empire_b = :e2)
               AND treaty_id <> :x",
            ['t' => $type, 'e' => $e->id, 'e2' => $e->id, 'x' => $except]
        );
        if ($held >= (int)$def['limit']) {
            throw new GameError('treaty_limit', ['name' => $e->name, 'type' => $type, 'max' => (int)$def['limit']]);
        }
    }

    /**
     * @return array{treaty_id:int, treaty_type:string, empire_a:int, empire_b:int, status:string, started_at:?int,
     *     terms:array<string,int|float>|null}
     * @throws GameError no_treaty
     */
    private function lockTreaty(int $treatyId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM treaties WHERE treaty_id = :id FOR UPDATE', ['id' => $treatyId])
            ?? throw new GameError('no_treaty');
        return ['treaty_id' => (int)$row['treaty_id'], 'treaty_type' => (string)$row['treaty_type'],
            'empire_a' => (int)$row['empire_a'], 'empire_b' => (int)$row['empire_b'], 'status' => (string)$row['status'],
            'started_at' => $row['started_at'] === null ? null : (int)$row['started_at'], 'terms' => Treaties::decode($row['terms'])];
    }

    /** @throws GameError no_treaty */
    private function closePending(int $empireId, int $treatyId, string $side, string $status): void
    {
        $this->db->transaction(function (Database $db) use ($empireId, $treatyId, $side, $status): void {
            $t = $this->lockTreaty($treatyId);
            if ($t['status'] !== 'pending' || $t[$side] !== $empireId) {
                throw new GameError('no_treaty');
            }
            $db->execute('UPDATE treaties SET status = :s, ended_at = :now, ended_by = :e WHERE treaty_id = :id',
                ['s' => $status, 'now' => $this->clock->now(), 'e' => $empireId, 'id' => $treatyId]);
            if ($status === 'declined') {
                $by = $this->store->load($empireId);
                $proposer = $this->store->load($t['empire_a']);
                if ($by !== null && $proposer !== null) {
                    $this->news->post($proposer->roundId, $proposer->id, 'treaty_declined',
                        ['empire' => $by->name, 'type' => $t['treaty_type']], false, $proposer->name);
                }
            }
        });
    }
}
