<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Alliance groups: a named alliance with a short tag and a leader, within one round. An empire belongs to at most one.
 * The leader invites; an invited empire joins while there is room (diplomacy.alliance_size). Members leave, or the
 * leader removes them; a leader who leaves hands the lead to the member who joined first, and the last member to
 * leave closes the alliance. Members may not attack each other or use hostile ops on each other (DiplomacyService).
 * An alliance's score is the sum of its members' scores.
 *
 * With `diplomacy.nations` on (NationService, AllianceRelations) the members may elect the leader instead, and the leader
 * sets the alliance's relations with other alliances; a leader who goes leaves a vacancy election when the members vote.
 *
 * With `diplomacy.alliances` off (enabled()) every action here is refused with `alliances_off`, and the reads show no
 * alliance: an empire is in none, nobody is allied, no invitations, no rankings. What an earlier setting left in the
 * tables is not touched, only hidden.
 */
final class AllianceService
{
    public const NAME_PATTERN = "/^[A-Za-z0-9][A-Za-z0-9 .'-]{1,30}[A-Za-z0-9.]$/";
    public const TAG_PATTERN = '/^[A-Za-z0-9]{2,5}$/';

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private NewsService $news,
        private Clock $clock,
    ) {}

    private ?NationService $nations = null;
    private ?AllianceRelations $relations = null;

    /** Nations (the election of the leader, relations between alliances) take part in what happens when a member goes. */
    public function useNations(NationService $nations, AllianceRelations $relations): void
    {
        $this->nations = $nations;
        $this->relations = $relations;
    }

    /** Are alliances part of this game (`diplomacy.alliances`)? */
    public function enabled(): bool
    {
        return $this->ruleset->diplomacy()['alliances'];
    }

    /** @throws GameError alliances_off */
    private function need(): void
    {
        if (!$this->enabled()) {
            throw new GameError('alliances_off');
        }
    }

    /**
     * Found an alliance led by the empire.
     * @throws GameError alliances_off, bad_alliance_name, no_empire, in_alliance, alliance_taken
     */
    public function create(int $empireId, string $name, string $tag): int
    {
        $this->need();
        $name = trim($name);
        $tag = trim($tag);
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_contains($name, '  ') || preg_match(self::TAG_PATTERN, $tag) !== 1) {
            throw new GameError('bad_alliance_name');
        }
        return $this->db->transaction(function (Database $db) use ($empireId, $name, $tag): int {
            $e = $this->store->load($empireId, true) ?? throw new GameError('no_empire');
            $this->notInOne($e->id, 'you_in_alliance');
            $taken = $db->fetchValue(
                'SELECT 1 FROM alliances WHERE round_id = :r AND (name = :n OR tag = :t)',
                ['r' => $e->roundId, 'n' => $name, 't' => $tag]
            );
            if ($taken !== null) {
                throw new GameError('alliance_taken');
            }
            $now = $this->clock->now();
            $db->execute(
                'INSERT INTO alliances (round_id, name, tag, leader_id, leader_since, created_at) VALUES (:r, :n, :t, :l, :since, :now)',
                ['r' => $e->roundId, 'n' => $name, 't' => $tag, 'l' => $e->id, 'since' => $now, 'now' => $now]
            );
            $id = $db->lastInsertId();
            $db->execute('INSERT INTO alliance_members (empire_id, alliance_id, joined_at) VALUES (:e, :a, :now)',
                ['e' => $e->id, 'a' => $id, 'now' => $now]);
            $this->news->post($e->roundId, $e->id, 'alliance_founded', ['empire' => $e->name, 'alliance' => $name], true, $e->name);
            return $id;
        });
    }

    /** @throws GameError alliances_off, not_leader, no_target, in_alliance */
    public function invite(int $leaderId, int $empireId): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($leaderId, $empireId): void {
            $alliance = $this->led($leaderId);
            $target = $this->store->load($empireId);
            if ($target === null || $target->roundId !== $alliance['round_id']) {
                throw new GameError('no_target');
            }
            if (!$target->inPlay()) {
                throw new GameError('target_out', ['name' => $target->name]);
            }
            $this->notInOne($empireId, 'in_alliance', $target->name);
            $db->execute(
                'INSERT INTO alliance_invites (alliance_id, empire_id, invited_at) VALUES (:a, :e, :now)
                 ON DUPLICATE KEY UPDATE invited_at = :now2',
                ['a' => $alliance['alliance_id'], 'e' => $empireId, 'now' => $this->clock->now(), 'now2' => $this->clock->now()]
            );
            $leader = $this->store->load($leaderId);
            $this->news->post($target->roundId, $target->id, 'alliance_invited',
                ['alliance' => $alliance['name'], 'empire' => $leader->name ?? ''], false, $target->name);
        });
    }

    /** Turn down an invitation; the alliance's leader is told. @throws GameError alliances_off, no_invite */
    public function decline(int $empireId, int $allianceId): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($empireId, $allianceId): void {
            if ($db->execute('DELETE FROM alliance_invites WHERE alliance_id = :a AND empire_id = :e',
                ['a' => $allianceId, 'e' => $empireId]) === 0) {
                throw new GameError('no_invite');
            }
            $alliance = $db->fetchOne('SELECT * FROM alliances WHERE alliance_id = :a', ['a' => $allianceId]);
            $e = $this->store->load($empireId);
            $leader = $alliance === null ? null : $this->store->load((int)$alliance['leader_id']);
            if ($e !== null && $leader !== null) {
                $this->news->post($leader->roundId, $leader->id, 'invite_declined',
                    ['empire' => $e->name, 'alliance' => (string)$alliance['name']], false, $leader->name);
            }
        });
    }

    /**
     * The empires the alliance has invited that have not answered yet.
     * @return list<array{empire_id:int, name:string, invited_at:int}>
     */
    public function invited(int $allianceId): array
    {
        if (!$this->enabled()) {
            return [];
        }
        return array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'invited_at' => (int)$r['invited_at']],
            $this->db->fetchAll('SELECT e.empire_id, e.name, i.invited_at FROM alliance_invites i
                JOIN empires e ON e.empire_id = i.empire_id WHERE i.alliance_id = :a ORDER BY i.invited_at DESC',
                ['a' => $allianceId]));
    }

    /** @throws GameError alliances_off, no_empire, in_alliance, no_invite, alliance_full */
    public function join(int $empireId, int $allianceId): void
    {
        $this->need();
        $this->db->transaction(function (Database $db) use ($empireId, $allianceId): void {
            $alliance = $db->fetchOne('SELECT * FROM alliances WHERE alliance_id = :a FOR UPDATE', ['a' => $allianceId]);
            $e = $this->store->load($empireId, true) ?? throw new GameError('no_empire');
            $this->notInOne($empireId, 'you_in_alliance');
            if ($alliance === null || $db->fetchValue('SELECT 1 FROM alliance_invites WHERE alliance_id = :a AND empire_id = :e',
                ['a' => $allianceId, 'e' => $empireId]) === null) {
                throw new GameError('no_invite');
            }
            $max = $this->ruleset->diplomacy()['alliance_size'];
            if ($max !== null && count($this->members($allianceId)) >= $max) {
                throw new GameError('alliance_full', ['max' => $max]);
            }
            $db->execute('DELETE FROM alliance_invites WHERE empire_id = :e', ['e' => $empireId]);
            $db->execute('INSERT INTO alliance_members (empire_id, alliance_id, joined_at) VALUES (:e, :a, :now)',
                ['e' => $empireId, 'a' => $allianceId, 'now' => $this->clock->now()]);
            $this->news->post($e->roundId, $e->id, 'alliance_joined', ['empire' => $e->name, 'alliance' => (string)$alliance['name']],
                true, $e->name);
        });
    }

    /** Leave the alliance; a leader hands over to the earliest member left, and the last one closes it. @throws GameError alliances_off, no_alliance */
    public function leave(int $empireId): void
    {
        $this->need();
        $this->db->transaction(fn() => $this->drop($empireId, 'alliance_left'));
    }

    /** @throws GameError alliances_off, not_leader, not_in_alliance, self_target */
    public function remove(int $leaderId, int $memberId): void
    {
        $this->need();
        if ($leaderId === $memberId) {
            throw new GameError('self_target');
        }
        $this->db->transaction(function () use ($leaderId, $memberId): void {
            $alliance = $this->led($leaderId);
            if (($this->of($memberId)['alliance_id'] ?? null) !== $alliance['alliance_id']) {
                throw new GameError('not_in_alliance');
            }
            $this->drop($memberId, 'alliance_removed');
        });
    }

    /**
     * The alliances that have invited the empire, newest first.
     * @return list<array{alliance_id:int, name:string, tag:string, invited_at:int}>
     */
    public function invitations(int $empireId): array
    {
        if (!$this->enabled()) {
            return [];
        }
        return array_map(static fn(array $r): array => ['alliance_id' => (int)$r['alliance_id'], 'name' => (string)$r['name'],
            'tag' => (string)$r['tag'], 'invited_at' => (int)$r['invited_at']],
            $this->db->fetchAll('SELECT a.alliance_id, a.name, a.tag, i.invited_at FROM alliance_invites i
                JOIN alliances a ON a.alliance_id = i.alliance_id WHERE i.empire_id = :e ORDER BY i.invited_at DESC',
                ['e' => $empireId]));
    }

    /** @return array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string}|null the empire's alliance */
    public function of(int $empireId): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $row =$this->db->fetchOne(
            'SELECT a.* FROM alliances a JOIN alliance_members m ON m.alliance_id = a.alliance_id WHERE m.empire_id = :e',
            ['e' => $empireId]
        );
        return $row === null ? null : self::alliance($row);
    }

    public function together(int $a, int $b): bool
    {
        return $this->enabled() && $this->db->fetchValue(
            'SELECT 1 FROM alliance_members x JOIN alliance_members y ON y.alliance_id = x.alliance_id
             WHERE x.empire_id = :a AND y.empire_id = :b', ['a' => $a, 'b' => $b]
        ) !== null;
    }

    /** @return list<array{empire_id:int, name:string, score:int, joined_at:int}> in joining order */
    public function members(int $allianceId): array
    {
        return array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'score' => (int)$r['score'], 'joined_at' => (int)$r['joined_at']],
            $this->db->fetchAll(
                'SELECT m.empire_id, e.name, e.score, m.joined_at FROM alliance_members m
                 JOIN empires e ON e.empire_id = m.empire_id WHERE m.alliance_id = :a ORDER BY m.joined_at, m.empire_id',
                ['a' => $allianceId]
            ));
    }

    /**
     * The round's alliances by total score.
     * @return list<array{alliance_id:int, name:string, tag:string, members:int, score:int}>
     */
    public function rankings(int $roundId, int $limit = 50): array
    {
        if (!$this->enabled()) {
            return [];
        }
        return array_map(static fn(array $r): array => ['alliance_id' => (int)$r['alliance_id'], 'name' => (string)$r['name'],
            'tag' => (string)$r['tag'], 'members' => (int)$r['members'], 'score' => (int)$r['score']],
            $this->db->fetchAll(
                'SELECT a.alliance_id, a.name, a.tag, COUNT(m.empire_id) AS members, COALESCE(SUM(e.score), 0) AS score
                 FROM alliances a JOIN alliance_members m ON m.alliance_id = a.alliance_id
                 JOIN empires e ON e.empire_id = m.empire_id
                 WHERE a.round_id = :r GROUP BY a.alliance_id, a.name, a.tag ORDER BY score DESC, a.alliance_id
                 LIMIT ' . max(1, min(200, $limit)),
                ['r' => $roundId]
            ));
    }

    /** Inside a transaction: take the empire out of its alliance, passing on the lead or closing it. */
    private function drop(int $empireId, string $event, bool $quiet = false): void
    {
        $alliance = $this->of($empireId) ?? throw new GameError('no_alliance');
        $this->db->fetchOne('SELECT alliance_id FROM alliances WHERE alliance_id = :a FOR UPDATE', ['a' => $alliance['alliance_id']]);
        $this->nations?->forget($empireId);
        $this->db->execute('DELETE FROM alliance_members WHERE empire_id = :e', ['e' => $empireId]);
        $left = $this->members($alliance['alliance_id']);
        if ($left === []) {
            $this->relations?->closing($alliance['alliance_id']);
            $this->db->execute('DELETE FROM alliances WHERE alliance_id = :a', ['a' => $alliance['alliance_id']]);
        } elseif ($alliance['leader_id'] === $empireId) {
            $this->db->execute('UPDATE alliances SET leader_id = :l, leader_since = :now WHERE alliance_id = :a',
                ['l' => $left[0]['empire_id'], 'now' => $this->clock->now(), 'a' => $alliance['alliance_id']]);
            $this->nations?->leaderGone($alliance['alliance_id']);
        }
        $e = $this->store->load($empireId);
        if ($e !== null) {
            if (!$quiet) {
                $this->news->post($e->roundId, $e->id, $event, ['empire' => $e->name, 'alliance' => $alliance['name']], true, $e->name);
            }
            foreach ($left as $m) {
                $this->news->post($e->roundId, $m['empire_id'], 'member_left', ['empire' => $e->name, 'alliance' => $alliance['name']],
                    false, $m['name']);
            }
        }
    }

    /**
     * An empire that fell leaves its alliance (Defeat): the lead passes on and the last one closes it, the others are
     * told. No public news: the fall has its own.
     */
    public function dropOut(int $empireId): void
    {
        $this->db->transaction(fn() => $this->drop($empireId, 'alliance_left', true));
    }

    /**
     * The alliance the empire leads, locked.
     * @return array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string}
     * @throws GameError not_leader
     */
    public function led(int $empireId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM alliances WHERE leader_id = :e FOR UPDATE', ['e' => $empireId]);
        return $row === null ? throw new GameError('not_leader') : self::alliance($row);
    }

    /** @throws GameError in_alliance, you_in_alliance */
    private function notInOne(int $empireId, string $error, string $name = ''): void
    {
        if ($this->db->fetchValue('SELECT 1 FROM alliance_members WHERE empire_id = :e', ['e' => $empireId]) !== null) {
            throw new GameError($error, ['name' => $name]);
        }
    }

    /** @return array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int, leader_since:int, home_server:?string} */
    public static function alliance(array $row): array
    {
        return ['alliance_id' => (int)$row['alliance_id'], 'round_id' => (int)$row['round_id'], 'name' => (string)$row['name'],
            'tag' => (string)$row['tag'], 'leader_id' => (int)$row['leader_id'],
            'leader_since' => (int)($row['leader_since'] ?? $row['created_at'] ?? 0),
            'home_server' => isset($row['home_server']) ? (string)$row['home_server'] : null];
    }
}
