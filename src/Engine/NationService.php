<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Nations (`diplomacy.nations`): who leads an alliance. With the section off, or `election` set to `founder`, nothing
 * here runs and the leader is the founder, passing to the member who joined first when the leader goes (AllianceService).
 * With `election` set to `vote`:
 *
 * - **Elections.** The members choose the leader. An election is open for `vote_hours`; each member may stand and each
 *   votes once for a member who stands (a member may vote for itself, and may change its vote while the election is
 *   open). The leader's own alliance keeps its powers until the result: `term_hours` after a leader took the lead a
 *   `term` election opens, with the leader standing; a leader who leaves, falls or is put out leaves a `vacancy` election
 *   (the member who joined first leads in the meantime); with `no_confidence` set, enough members filing a motion open a
 *   `confidence` election. At most one is open for an alliance.
 * - **Result.** Votes of members who left and for candidates who left do not count. `win` is `plurality` (most votes)
 *   or `majority` (more than half of the members; if no one has it the election fails). With no votes, or a failed
 *   one, the leader stays. A tie goes by `tie`: the leader if it is among the tied (`incumbent`), the richest by networth
 *   (`networth`) or the member who joined first (`oldest`), then lowest id. Whatever the result, a new term starts.
 * - **The clock.** run() opens the elections that are due and closes those whose time is up; the scheduler's `elections`
 *   task calls it every minute. Each alliance is handled in its own transaction.
 *
 * The leader's powers (invitations, removals, relations) belong to `alliances.leader_id`, which a result updates.
 */
final class NationService
{
    public const KINDS = ['term', 'vacancy', 'confidence'];

    private ?Lang $lang = null;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private NewsService $news,
        private Clock $clock,
        private AllianceService $alliances,
    ) {}

    /** Are nations on (`diplomacy.nations.enabled`, with alliances)? */
    public function enabled(): bool
    {
        return $this->alliances->enabled() && $this->ruleset->nations()['enabled'];
    }

    /** Do the members elect their leader? */
    public function voting(): bool
    {
        return $this->enabled() && $this->ruleset->nations()['election'] === 'vote';
    }

    /** The word for the leader: the ruleset's `leader_title`, else the language's `term.leader`. */
    public function title(): string
    {
        $title = $this->ruleset->nations()['leader_title'];
        if ($title !== null && $title !== '') {
            return $title;
        }
        $this->lang ??= new Lang($this->ruleset->key());
        return $this->lang->term('leader');
    }

    // ------------------------------------------------------------------ reads

    /**
     * What a member sees of the election and of the leader's term. `election` is the open one: its kind, when it opened and closes,
     * who stands with the votes each has, how many have voted, and who the viewer voted for (null: no one yet) and
     * whether it stands. `motions` is the count of motions of no confidence against what it takes (null where they are off).
     * @return array{enabled:bool, voting:bool, title:string, leader_id:int, leader_since:int, term_ends:?int,
     *     election:?array{election_id:int, kind:string, opened_at:int, closes_at:int,
     *         candidates:list<array{empire_id:int, name:string, votes:int}>, voted:int, members:int, my_vote:?int, standing:bool},
     *     motions:?array{filed:int, needed:int, mine:bool}}|null null where nations are off or the alliance is gone
     */
    public function status(int $allianceId, ?int $viewerId = null): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT leader_id, leader_since FROM alliances WHERE alliance_id = :a', ['a' => $allianceId]);
        if ($row === null) {
            return null;
        }
        $cfg = $this->ruleset->nations();
        $since = (int)$row['leader_since'];
        $election = $this->openElection($allianceId);
        $out = ['enabled' => true, 'voting' => $this->voting(), 'title' => $this->title(), 'leader_id' => (int)$row['leader_id'],
            'leader_since' => $since, 'term_ends' => $this->voting() && $cfg['term_hours'] !== null ? $since + $cfg['term_hours'] * 3600 : null,
            'election' => null, 'motions' => null];
        if ($election !== null) {
            $out['election'] = $this->electionView($election, $viewerId);
        }
        if ($this->voting() && $cfg['no_confidence'] !== null) {
            $out['motions'] = ['filed' => $this->motionCount($allianceId), 'needed' => $this->motionsNeeded($allianceId),
                'mine' => $viewerId !== null && $this->db->fetchValue('SELECT 1 FROM alliance_motions WHERE alliance_id = :a AND empire_id = :e',
                    ['a' => $allianceId, 'e' => $viewerId]) !== null];
        }
        return $out;
    }

    /**
     * The elections an alliance has held, newest first.
     * @return list<array{election_id:int, kind:string, opened_at:int, closed_at:int, result:string, winner_id:?int, winner:?string}>
     */
    public function history(int $allianceId, int $limit = 10): array
    {
        return array_map(static fn(array $r): array => ['election_id' => (int)$r['election_id'], 'kind' => (string)$r['kind'],
            'opened_at' => (int)$r['opened_at'], 'closed_at' => (int)$r['closed_at'], 'result' => (string)$r['result'],
            'winner_id' => $r['winner_id'] === null ? null : (int)$r['winner_id'], 'winner' => $r['name'] === null ? null : (string)$r['name']],
            $this->db->fetchAll(
                "SELECT x.*, e.name FROM alliance_elections x LEFT JOIN empires e ON e.empire_id = x.winner_id
                 WHERE x.alliance_id = :a AND x.status = 'closed' ORDER BY x.election_id DESC LIMIT " . max(1, min(50, $limit)),
                ['a' => $allianceId]
            ));
    }

    // ------------------------------------------------------------------ standing and voting

    /**
     * The empire, a member, stands in the alliance's open election.
     * @throws GameError nations_off, no_alliance, no_election, already_standing
     */
    public function stand(int $empireId): void
    {
        $this->needVoting();
        $this->db->transaction(function (Database $db) use ($empireId): void {
            [$alliance, $election] = $this->openFor($empireId);
            if ($db->fetchValue('SELECT 1 FROM alliance_candidates WHERE election_id = :x AND empire_id = :e',
                ['x' => $election, 'e' => $empireId]) !== null) {
                throw new GameError('already_standing');
            }
            $db->execute('INSERT INTO alliance_candidates (election_id, empire_id, stood_at) VALUES (:x, :e, :now)',
                ['x' => $election, 'e' => $empireId, 'now' => $this->clock->now()]);
            $e = $this->store->load($empireId);
            if ($e !== null) {
                $this->news->post($e->roundId, $e->id, 'election_stood', ['empire' => $e->name, 'alliance' => $alliance['name'],
                    'title' => $this->title()], false, $e->name);
            }
        });
    }

    /**
     * The empire, a member, votes for a member who stands, in place of an earlier vote of its own.
     * @throws GameError nations_off, no_alliance, no_election, not_standing
     */
    public function vote(int $voterId, int $candidateId): void
    {
        $this->needVoting();
        $this->db->transaction(function (Database $db) use ($voterId, $candidateId): void {
            [, $election] = $this->openFor($voterId);
            $standing = $db->fetchValue('SELECT 1 FROM alliance_candidates c JOIN alliance_members m ON m.empire_id = c.empire_id
                JOIN alliance_members v ON v.alliance_id = m.alliance_id AND v.empire_id = :v
                WHERE c.election_id = :x AND c.empire_id = :c', ['x' => $election, 'c' => $candidateId, 'v' => $voterId]);
            if ($standing === null) {
                throw new GameError('not_standing');
            }
            $db->execute('INSERT INTO alliance_votes (election_id, voter_id, candidate_id, voted_at) VALUES (:x, :v, :c, :now)
                ON DUPLICATE KEY UPDATE candidate_id = :c2, voted_at = :now2',
                ['x' => $election, 'v' => $voterId, 'c' => $candidateId, 'now' => $this->clock->now(),
                    'c2' => $candidateId, 'now2' => $this->clock->now()]);
        });
    }

    /**
     * A member files a motion of no confidence in the leader. When as many have filed as `no_confidence` of the members, a
     * `confidence` election opens at once and the motions are cleared.
     * @return array{filed:int, needed:int, called:bool}
     * @throws GameError nations_off, no_confidence_off, no_alliance, leader_motion, election_open, motion_filed
     */
    public function motion(int $empireId): array
    {
        $this->needVoting();
        if ($this->ruleset->nations()['no_confidence'] === null) {
            throw new GameError('no_confidence_off');
        }
        return $this->db->transaction(function (Database $db) use ($empireId): array {
            $alliance = $this->alliances->of($empireId) ?? throw new GameError('no_alliance');
            $db->fetchOne('SELECT alliance_id FROM alliances WHERE alliance_id = :a FOR UPDATE', ['a' => $alliance['alliance_id']]);
            if ($alliance['leader_id'] === $empireId) {
                throw new GameError('leader_motion');
            }
            if ($this->openElection($alliance['alliance_id']) !== null) {
                throw new GameError('election_open', ['title' => $this->title()]);
            }
            if ($db->fetchValue('SELECT 1 FROM alliance_motions WHERE alliance_id = :a AND empire_id = :e',
                ['a' => $alliance['alliance_id'], 'e' => $empireId]) !== null) {
                throw new GameError('motion_filed');
            }
            $db->execute('INSERT INTO alliance_motions (alliance_id, empire_id, filed_at) VALUES (:a, :e, :now)',
                ['a' => $alliance['alliance_id'], 'e' => $empireId, 'now' => $this->clock->now()]);
            $filed = $this->motionCount($alliance['alliance_id']);
            $needed = $this->motionsNeeded($alliance['alliance_id']);
            $called = $filed >= $needed;
            if ($called) {
                $this->open($alliance, 'confidence');
            }
            return ['filed' => $filed, 'needed' => $needed, 'called' => $called];
        });
    }

    // ------------------------------------------------------------------ the clock

    /**
     * Open the elections whose term has run out and close the ones whose time is up.
     * @return int elections opened and closed
     */
    public function run(): int
    {
        if (!$this->enabled() || !$this->voting()) {
            return 0;
        }
        $now = $this->clock->now();
        $done = 0;
        foreach ($this->db->fetchAll("SELECT x.election_id, x.alliance_id FROM alliance_elections x
            JOIN alliances a ON a.alliance_id = x.alliance_id JOIN rounds r ON r.round_id = a.round_id
            WHERE x.status = 'open' AND x.closes_at <= :now AND r.status = 'active' ORDER BY x.closes_at, x.election_id", ['now' => $now]) as $due) {
            $this->db->transaction(function (Database $db) use ($due, &$done): void {
                $db->fetchOne('SELECT alliance_id FROM alliances WHERE alliance_id = :a FOR UPDATE', ['a' => (int)$due['alliance_id']]);
                if ($this->close((int)$due['election_id'])) {
                    $done++;
                }
            });
        }
        $term = $this->ruleset->nations()['term_hours'];
        if ($term !== null) {
            $ripe = $this->db->fetchAll("SELECT a.alliance_id FROM alliances a JOIN rounds r ON r.round_id = a.round_id
                WHERE r.status = 'active' AND a.leader_since + :term <= :now
                  AND NOT EXISTS (SELECT 1 FROM alliance_elections x WHERE x.alliance_id = a.alliance_id AND x.status = 'open')
                  AND (SELECT COUNT(*) FROM alliance_members m WHERE m.alliance_id = a.alliance_id) >= 2
                ORDER BY a.alliance_id", ['term' => $term * 3600, 'now' => $now]);
            foreach ($ripe as $r) {
                $this->db->transaction(function (Database $db) use ($r, &$done): void {
                    $row = $db->fetchOne('SELECT * FROM alliances WHERE alliance_id = :a FOR UPDATE', ['a' => (int)$r['alliance_id']]);
                    if ($row !== null && $this->openElection((int)$row['alliance_id']) === null) {
                        $this->open(AllianceService::alliance($row), 'term');
                        $done++;
                    }
                });
            }
        }
        return $done;
    }

    /**
     * Inside AllianceService's transaction: the leader is gone and members are left, so a `vacancy` election opens (when the
     * members vote and there are at least two of them), and an election that was open is let run.
     */
    public function leaderGone(int $allianceId): void
    {
        $this->db->execute('DELETE FROM alliance_motions WHERE alliance_id = :a', ['a' => $allianceId]);
        if (!$this->voting()) {
            return;
        }
        $row = $this->db->fetchOne('SELECT * FROM alliances WHERE alliance_id = :a', ['a' => $allianceId]);
        if ($row === null || $this->openElection($allianceId) !== null
            || count($this->alliances->members($allianceId)) < 2) {
            return;
        }
        $this->open(AllianceService::alliance($row), 'vacancy');
    }

    /** Inside AllianceService's transaction: a member is leaving, so its candidacy, votes and motion go. */
    public function forget(int $empireId): void
    {
        $this->db->execute('DELETE FROM alliance_votes WHERE voter_id = :e OR candidate_id = :e2', ['e' => $empireId, 'e2' => $empireId]);
        $this->db->execute('DELETE FROM alliance_candidates WHERE empire_id = :e', ['e' => $empireId]);
        $this->db->execute('DELETE FROM alliance_motions WHERE empire_id = :e', ['e' => $empireId]);
    }

    // ------------------------------------------------------------------ inside

    /**
     * Open an election of a kind (the alliance row locked): the leader stands in a `term` election; the members are told.
     * @param array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int} $alliance
     */
    private function open(array $alliance, string $kind): int
    {
        $now = $this->clock->now();
        $closes = $now + $this->ruleset->nations()['vote_hours'] * 3600;
        $this->db->execute("INSERT INTO alliance_elections (alliance_id, kind, status, opened_at, closes_at) VALUES (:a, :k, 'open', :now, :closes)",
            ['a' => $alliance['alliance_id'], 'k' => $kind, 'now' => $now, 'closes' => $closes]);
        $id = $this->db->lastInsertId();
        if ($kind === 'term') {
            $this->db->execute('INSERT INTO alliance_candidates (election_id, empire_id, stood_at) VALUES (:x, :e, :now)',
                ['x' => $id, 'e' => $alliance['leader_id'], 'now' => $now]);
        }
        $this->db->execute('DELETE FROM alliance_motions WHERE alliance_id = :a', ['a' => $alliance['alliance_id']]);
        foreach ($this->alliances->members($alliance['alliance_id']) as $m) {
            $this->news->post($alliance['round_id'], $m['empire_id'], 'election_called', ['alliance' => $alliance['name'],
                'title' => $this->title(), 'kind' => $kind, 'until' => $closes], false, $m['name']);
        }
        return $id;
    }

    /**
     * Count an election and apply the result, the alliance row locked. A new term starts whatever the result.
     * @return bool whether it was open and is closed now
     */
    private function close(int $electionId): bool
    {
        $x = $this->db->fetchOne("SELECT * FROM alliance_elections WHERE election_id = :x AND status = 'open' FOR UPDATE", ['x' => $electionId]);
        $row = $x === null ? null : $this->db->fetchOne('SELECT * FROM alliances WHERE alliance_id = :a', ['a' => (int)$x['alliance_id']]);
        if ($x === null || $row === null) {
            return false;
        }
        $alliance = AllianceService::alliance($row);
        $members = $this->alliances->members($alliance['alliance_id']);
        $cfg = $this->ruleset->nations();
        $incumbent = $alliance['leader_id'];
        $tally = $this->tally($electionId, $alliance['alliance_id']);
        $result = 'kept';
        $winner = $incumbent;
        $cast = array_sum($tally);
        if ($cast > 0) {
            $top = max($tally);
            if ($cfg['win'] === 'majority' && $top * 2 <= count($members)) {
                $result = 'failed';
            } else {
                $winner = $this->pickWinner(array_keys(array_filter($tally, static fn(int $n): bool => $n === $top)), $incumbent, $members, $cfg['tie']);
                $result = $winner === $incumbent ? 'kept' : 'won';
            }
        }
        $now = $this->clock->now();
        $this->db->execute("UPDATE alliance_elections SET status = 'closed', closed_at = :now, winner_id = :w, result = :r WHERE election_id = :x",
            ['now' => $now, 'w' => $winner, 'r' => $result, 'x' => $electionId]);
        $this->db->execute('UPDATE alliances SET leader_id = :l, leader_since = :now WHERE alliance_id = :a',
            ['l' => $winner, 'now' => $now, 'a' => $alliance['alliance_id']]);
        $this->db->execute('DELETE FROM alliance_motions WHERE alliance_id = :a', ['a' => $alliance['alliance_id']]);
        $names = array_column($members, 'name', 'empire_id');
        $params = ['alliance' => $alliance['name'], 'title' => $this->title(), 'empire' => $names[$winner] ?? '',
            'votes' => $tally[$winner] ?? 0, 'cast' => $cast];
        if ($result === 'won') {
            $this->news->post($alliance['round_id'], $winner, 'election_won', $params, true, $names[$winner] ?? null);
        }
        foreach ($members as $m) {
            $this->news->post($alliance['round_id'], $m['empire_id'], 'election_' . $result, $params, false, $m['name']);
        }
        return true;
    }

    /**
     * Votes by candidate, counting only those of members for candidates who still are members.
     * @return array<int,int> candidate id => votes, for every candidate left (highest first, then lowest id)
     */
    private function tally(int $electionId, int $allianceId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT c.empire_id, COUNT(v.voter_id) AS votes FROM alliance_candidates c
             JOIN alliance_members cm ON cm.empire_id = c.empire_id AND cm.alliance_id = :a
             LEFT JOIN alliance_votes v ON v.election_id = c.election_id AND v.candidate_id = c.empire_id
                AND v.voter_id IN (SELECT empire_id FROM alliance_members WHERE alliance_id = :a2)
             WHERE c.election_id = :x GROUP BY c.empire_id ORDER BY votes DESC, c.empire_id',
            ['a' => $allianceId, 'a2' => $allianceId, 'x' => $electionId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['empire_id']] = (int)$r['votes'];
        }
        return $out;
    }

    /**
     * Break a tie between candidates with the same votes.
     * @param list<int> $tied
     * @param list<array{empire_id:int, name:string, score:int, joined_at:int}> $members in joining order
     */
    private function pickWinner(array $tied, int $incumbent, array $members, string $rule): int
    {
        if (count($tied) === 1) {
            return $tied[0];
        }
        if ($rule === 'incumbent' && in_array($incumbent, $tied, true)) {
            return $incumbent;
        }
        $joined = array_column($members, 'joined_at', 'empire_id');
        if ($rule === 'oldest') {
            usort($tied, static fn(int $a, int $b): int => [$joined[$a] ?? PHP_INT_MAX, $a] <=> [$joined[$b] ?? PHP_INT_MAX, $b]);
            return $tied[0];
        }
        $worth = [];
        foreach ($this->db->fetchAll('SELECT empire_id, networth FROM empires WHERE empire_id IN (' . implode(',', array_map('intval', $tied)) . ')') as $r) {
            $worth[(int)$r['empire_id']] = (int)$r['networth'];
        }
        usort($tied, static fn(int $a, int $b): int => [$worth[$b] ?? 0, $joined[$a] ?? PHP_INT_MAX, $a] <=> [$worth[$a] ?? 0, $joined[$b] ?? PHP_INT_MAX, $b]);
        return $tied[0];
    }

    /** @return array{election_id:int, kind:string, opened_at:int, closes_at:int}|null the alliance's open election */
    private function openElection(int $allianceId): ?array
    {
        $row = $this->db->fetchOne("SELECT election_id, kind, opened_at, closes_at FROM alliance_elections
            WHERE alliance_id = :a AND status = 'open' ORDER BY election_id DESC LIMIT 1", ['a' => $allianceId]);
        return $row === null ? null : ['election_id' => (int)$row['election_id'], 'kind' => (string)$row['kind'],
            'opened_at' => (int)$row['opened_at'], 'closes_at' => (int)$row['closes_at']];
    }

    /**
     * @param array{election_id:int, kind:string, opened_at:int, closes_at:int} $x
     * @return array{election_id:int, kind:string, opened_at:int, closes_at:int,
     *     candidates:list<array{empire_id:int, name:string, votes:int}>, voted:int, members:int, my_vote:?int, standing:bool}
     */
    private function electionView(array $x, ?int $viewerId): array
    {
        $alliance = (int)$this->db->fetchValue('SELECT alliance_id FROM alliance_elections WHERE election_id = :x', ['x' => $x['election_id']]);
        $tally = $this->tally($x['election_id'], $alliance);
        $names = array_column($this->alliances->members($alliance), 'name', 'empire_id');
        $candidates = [];
        foreach ($tally as $id => $votes) {
            $candidates[] = ['empire_id' => $id, 'name' => $names[$id] ?? '', 'votes' => $votes];
        }
        $mine = $viewerId === null ? null : $this->db->fetchValue('SELECT candidate_id FROM alliance_votes WHERE election_id = :x AND voter_id = :v',
            ['x' => $x['election_id'], 'v' => $viewerId]);
        return $x + ['candidates' => $candidates, 'voted' => array_sum($tally), 'members' => count($names),
            'my_vote' => $mine === null ? null : (int)$mine, 'standing' => $viewerId !== null && isset($tally[$viewerId])];
    }

    private function motionCount(int $allianceId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM alliance_motions o JOIN alliance_members m
            ON m.empire_id = o.empire_id AND m.alliance_id = o.alliance_id WHERE o.alliance_id = :a', ['a' => $allianceId]);
    }

    private function motionsNeeded(int $allianceId): int
    {
        $share = $this->ruleset->nations()['no_confidence'] ?? 1.0;
        return max(1, (int)ceil($share * count($this->alliances->members($allianceId)) - 1e-9));
    }

    /** @throws GameError nations_off */
    private function needVoting(): void
    {
        if (!$this->voting()) {
            throw new GameError('nations_off');
        }
    }

    /**
     * The empire's alliance and its open election, the alliance row locked.
     * @return array{array{alliance_id:int, round_id:int, name:string, tag:string, leader_id:int}, int}
     * @throws GameError no_alliance, no_election
     */
    private function openFor(int $empireId): array
    {
        $alliance = $this->alliances->of($empireId) ?? throw new GameError('no_alliance');
        $this->db->fetchOne('SELECT alliance_id FROM alliances WHERE alliance_id = :a FOR UPDATE', ['a' => $alliance['alliance_id']]);
        $x = $this->openElection($alliance['alliance_id']);
        if ($x === null) {
            throw new GameError('no_election', ['title' => $this->title()]);
        }
        return [$alliance, $x['election_id']];
    }
}
