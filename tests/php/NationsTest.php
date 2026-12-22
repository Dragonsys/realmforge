<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Scheduler;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Nations (#228): the members of an alliance elect their leader (stand, vote once, the term, a vacancy, a vote of no
 * confidence, a plurality or a majority, how a tie is broken), and alliances have relations with each other (war, or a
 * treaty of the ruleset's types) that apply to every member. On the `test` ruleset (tests/rulesets/test.php), alliances of
 * up to 3, against a real database.
 *
 * The default nations setting: on, votes, a term of 48 hours, an election open 12 hours, plurality, the incumbent wins a tie,
 * motions of no confidence need half of the members, relations on.
 */
final class NationsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;

    private Clock $clock;
    private Game $game;
    private int $round;
    private int $made = 0;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->made = 0;
    }

    /** Start over inside one test: no round, no players, the clock back at the start. */
    private function fresh(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->clock->set(self::T0);
        $this->made = 0;
    }

    /**
     * @param ?array<string,mixed> $nations changes to the nations setting; null for a game that has none
     * @param array<string,mixed> $diplomacy changes to the diplomacy settings
     * @param array<string,mixed> $changes changes to the ruleset
     */
    private function play(?array $nations = [], array $diplomacy = [], array $changes = []): void
    {
        $base = require __DIR__ . '/../rulesets/test.php';
        $d = $diplomacy + $base['diplomacy'];
        if ($nations !== null) {
            $d['nations'] = $nations + ['enabled' => true, 'election' => 'vote', 'term_hours' => 48, 'vote_hours' => 12,
                'win' => 'plurality', 'tie' => 'incumbent', 'no_confidence' => 0.5, 'relations' => true];
        }
        $ruleset = new ConfigRuleset(['diplomacy' => $d] + $changes + $base);
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    /** @return list<Empire> */
    private function empires(int $n): array
    {
        $out = [];
        foreach (array_slice(['alice', 'bob', 'carol', 'dave', 'erin', 'frank', 'gina'], $this->made, $n) as $name) {
            $out[] = $this->newEmpire($name);
        }
        $this->made += $n;
        return $out;
    }

    /**
     * An alliance of the first as its leader and the rest as members, in that joining order.
     * @param list<Empire> $members
     */
    private function alliance(array $members, string $name, string $tag): int
    {
        $al = $this->game->alliances;
        $id = $al->create($members[0]->id, $name, $tag);
        foreach (array_slice($members, 1) as $m) {
            $al->invite($members[0]->id, $m->id);
            $al->join($m->id, $id);
        }
        return $id;
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    private function leaderOf(int $allianceId): int
    {
        return (int)$this->db()->fetchValue('SELECT leader_id FROM alliances WHERE alliance_id = :a', ['a' => $allianceId]);
    }

    /** @return list<string> the empire's own news events, oldest first */
    private function events(Empire $e): array
    {
        return array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
    }

    /** @return list<string> the round's public news events, oldest first */
    private function publicEvents(): array
    {
        return array_reverse(array_column($this->game->news->feed($this->round, 200), 'event'));
    }

    private function hours(int $n): void
    {
        $this->clock->advance($n * self::HOUR);
    }

    /** Open the term election of an alliance by letting its term run out. */
    private function callElection(int $allianceId): void
    {
        $this->hours(48);
        $this->assertSame(1, $this->game->nations->run(), 'the term is up: an election opens');
        $this->assertTrue($this->game->nations->status($allianceId)['election'] !== null);
    }

    /** @return array{result:string, winner:?int} the alliance's latest closed election */
    private function lastResult(int $allianceId): array
    {
        $h = $this->game->nations->history($allianceId, 1)[0] ?? throw new \LogicException('no election closed');
        return ['result' => $h['result'], 'winner' => $h['winner_id']];
    }

    /** Close the open election, once its time is up. */
    private function closeElection(): void
    {
        $this->hours(12);
        $this->assertSame(1, $this->game->nations->run(), 'the voting is over');
    }

    // ------------------------------------------------------------------ off by default

    public function testNothingChangesWithoutNations(): void
    {
        $this->play(null);
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->assertFalse($this->game->nations->enabled());
        $this->assertFalse($this->game->nations->voting());
        $this->assertFalse($this->game->relations->enabled());
        $this->assertNull($this->game->nations->status($id));
        $this->assertSame([], $this->game->relations->of($id));
        $this->assertSame(0, $this->game->nations->run());
        foreach ([fn() => $this->game->nations->stand($b->id), fn() => $this->game->nations->vote($b->id, $a->id),
            fn() => $this->game->nations->motion($b->id)] as $call) {
            $this->refusal('nations_off', $call);
        }
        $this->refusal('relations_off', fn() => $this->game->relations->declareWar($a->id, $id));
        $this->assertFalse($this->game->diplomacy->atWar($a->id, $b->id));
        $this->assertSame(['stand_for_leader', 'vote_leader', 'no_confidence', 'declare_alliance_war', 'end_alliance_war',
            'propose_alliance_treaty', 'accept_alliance_treaty', 'decline_alliance_treaty', 'withdraw_alliance_treaty', 'end_alliance_treaty'],
            array_values(array_intersect($this->game->actionsOff(), [...EmpireApi::NATION_ACTIONS, ...EmpireApi::RELATION_ACTIONS])));
        $state = $this->game->apiState($a->userId);
        $this->assertFalse(isset($state['nation']) || isset($state['alliance_relations']), 'the state shows nothing of it');

        $this->hours(24 * 30);
        $this->game->alliances->leave($a->id);
        $this->assertSame($b->id, $this->leaderOf($id), 'the member who joined first leads, as before');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliance_elections'));
    }

    public function testTheFounderRuleKeepsTheLeaderWithoutElections(): void
    {
        $this->play(['election' => 'founder']);
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->assertTrue($this->game->nations->enabled());
        $this->assertFalse($this->game->nations->voting());
        $this->hours(24 * 30);
        $this->assertSame(0, $this->game->nations->run(), 'no term, no election');
        $status = $this->game->nations->status($id, $a->id);
        $this->assertTrue($status !== null && $status['election'] === null && $status['term_ends'] === null && $status['voting'] === false);
        $this->refusal('nations_off', fn() => $this->game->nations->stand($b->id));
        $this->game->alliances->leave($a->id);
        $this->assertSame($b->id, $this->leaderOf($id));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliance_elections'), 'no vacancy election either');
        $this->assertTrue($this->game->relations->enabled(), 'relations still work');
    }

    // ------------------------------------------------------------------ elections

    public function testWhenTheTermEndsTheMembersChooseAndTheLeaderPowersMove(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->empires(4);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $n = $this->game->nations;
        $this->assertSame(0, $n->run(), 'the term has not run out');
        $this->assertSame(self::T0 + 48 * self::HOUR, $n->status($id)['term_ends']);
        $this->assertSame('leader', $n->title());

        $this->callElection($id);
        $x = $n->status($id, $b->id)['election'];
        $this->assertSame('term', $x['kind']);
        $this->assertSame([['empire_id' => $a->id, 'name' => 'Aliceria', 'votes' => 0]], $x['candidates'], 'the leader stands');
        $this->assertSame(self::T0 + 60 * self::HOUR, $x['closes_at']);
        foreach ([$a, $b, $c] as $m) {
            $this->assertTrue(in_array('election_called', $this->events($m), true), 'every member is told');
        }
        $this->refusal('not_standing', fn() => $n->vote($c->id, $b->id));
        $n->stand($b->id);
        $this->refusal('already_standing', fn() => $n->stand($b->id));
        $n->vote($b->id, $b->id);
        $n->vote($c->id, $a->id);
        $n->vote($c->id, $b->id);   // a vote may be changed while the election is open
        $n->vote($a->id, $a->id);
        $x = $n->status($id, $c->id)['election'];
        $this->assertSame(3, $x['voted']);
        $this->assertSame($b->id, $x['my_vote']);
        $this->assertSame([[$b->id, 2], [$a->id, 1]], array_map(static fn(array $k): array => [$k['empire_id'], $k['votes']], $x['candidates']));

        $this->hours(11);
        $this->assertSame(0, $n->run(), 'still open');
        $this->assertSame($a->id, $this->leaderOf($id), 'the leader keeps the powers until the result');
        $this->hours(1);
        $this->assertSame(1, $n->run());
        $this->assertSame($b->id, $this->leaderOf($id));
        $this->assertSame(['result' => 'won', 'winner' => $b->id], $this->lastResult($id));
        $this->assertTrue(in_array('election_won', $this->publicEvents(), true));
        $this->assertSame(self::T0 + 60 * self::HOUR, $n->status($id)['leader_since']);
        $this->refusal('no_election', fn() => $n->vote($c->id, $b->id));

        $this->refusal('not_leader', fn() => $this->game->alliances->invite($a->id, $d->id));
        $this->game->alliances->invite($b->id, $d->id);
        $this->assertSame(1, count($this->game->alliances->invited($id)), 'the new leader invites');
        $this->refusal('not_leader', fn() => $this->game->alliances->remove($a->id, $c->id));
        $this->game->alliances->remove($b->id, $c->id);

        $this->assertSame(0, $n->run(), 'a new term has started');
        $this->hours(48);
        $this->assertSame(1, $n->run(), 'and runs out in its turn');
    }

    public function testTheLeaderKeepsTheLeadWithNoVotesAndAFreshTermStarts(): void
    {
        $this->play();
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->callElection($id);
        $this->closeElection();
        $this->assertSame($a->id, $this->leaderOf($id));
        $this->assertSame(['result' => 'kept', 'winner' => $a->id], $this->lastResult($id));
        $this->assertTrue(in_array('election_kept', $this->events($b), true));
        $this->assertSame(self::T0 + 60 * self::HOUR, $this->game->nations->status($id)['leader_since']);
    }

    public function testATieGoesByTheRulesetsRule(): void
    {
        // the leader (a) and b have a vote each: the incumbent keeps the lead
        $this->play(['tie' => 'incumbent']);
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->callElection($id);
        $this->game->nations->stand($b->id);
        $this->game->nations->vote($a->id, $a->id);
        $this->game->nations->vote($b->id, $b->id);
        $this->closeElection();
        $this->assertSame(['result' => 'kept', 'winner' => $a->id], $this->lastResult($id));

        // b and c tie and the leader has none: the richer by networth wins under `networth` (and under `incumbent`, which is
        // not among the tied), the one who joined first under `oldest`
        foreach (['networth' => 2, 'oldest' => 1, 'incumbent' => 2] as $rule => $at) {
            $this->fresh();
            $this->play(['tie' => $rule]);
            [$a, $b, $c] = $this->empires(3);
            $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
            $this->db()->execute('UPDATE empires SET networth = 100 WHERE empire_id = :e', ['e' => $b->id]);
            $this->db()->execute('UPDATE empires SET networth = 900 WHERE empire_id = :e', ['e' => $c->id]);
            $this->callElection($id);
            $this->game->nations->stand($b->id);
            $this->game->nations->stand($c->id);
            $this->game->nations->vote($b->id, $b->id);
            $this->game->nations->vote($c->id, $c->id);
            $this->closeElection();
            $this->assertSame([$a->id, $b->id, $c->id][$at], $this->lastResult($id)['winner'], "tie rule $rule");
        }
    }

    public function testAMajorityRuleNeedsMoreThanHalfOfTheMembers(): void
    {
        $this->play(['win' => 'majority']);
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->callElection($id);
        $this->game->nations->stand($b->id);
        $this->game->nations->vote($b->id, $b->id);   // 1 of 3
        $this->closeElection();
        $this->assertSame(['result' => 'failed', 'winner' => $a->id], $this->lastResult($id), 'one vote of three is no majority');
        $this->assertSame($a->id, $this->leaderOf($id));
        $this->assertTrue(in_array('election_failed', $this->events($c), true));

        $this->callElection($id);
        $this->game->nations->stand($b->id);
        $this->game->nations->vote($b->id, $b->id);
        $this->game->nations->vote($c->id, $b->id);   // 2 of 3
        $this->closeElection();
        $this->assertSame(['result' => 'won', 'winner' => $b->id], $this->lastResult($id));
    }

    public function testOnlyMembersVoteAndTheirVotesGoWhenTheyLeave(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->empires(4);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->refusal('no_election', fn() => $this->game->nations->stand($b->id));
        $this->callElection($id);
        $this->refusal('no_alliance', fn() => $this->game->nations->vote($d->id, $a->id));
        $this->refusal('no_alliance', fn() => $this->game->nations->stand($d->id));
        $this->game->nations->stand($b->id);
        $this->game->nations->vote($c->id, $b->id);
        $this->game->nations->vote($b->id, $a->id);
        $this->game->alliances->leave($c->id);   // its vote goes with it
        $x = $this->game->nations->status($id)['election'];
        $this->assertSame(1, $x['voted']);
        $this->closeElection();
        $this->assertSame(['result' => 'kept', 'winner' => $a->id], $this->lastResult($id), 'b has no vote left');

        // a candidate who leaves is out of the count
        $this->callElection($id);
        $this->game->nations->stand($b->id);
        $this->game->nations->vote($a->id, $b->id);
        $this->game->alliances->leave($b->id);
        $this->closeElection();
        $this->assertSame($a->id, $this->leaderOf($id));
    }

    public function testALeaderWhoLeavesLeavesAVacancyTheMembersFill(): void
    {
        $this->play();
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->game->alliances->leave($a->id);
        $this->assertSame($b->id, $this->leaderOf($id), 'the member who joined first leads in the meantime');
        $x = $this->game->nations->status($id, $c->id)['election'];
        $this->assertTrue($x !== null && $x['kind'] === 'vacancy' && $x['candidates'] === []);
        $this->game->nations->stand($c->id);
        $this->game->nations->vote($c->id, $c->id);
        $this->game->nations->vote($b->id, $c->id);
        $this->closeElection();
        $this->assertSame($c->id, $this->leaderOf($id));
        $this->assertSame(['result' => 'won', 'winner' => $c->id], $this->lastResult($id));

        // with one member left there is no one to vote
        [$d, $e] = $this->empires(2);
        $two = $this->alliance([$d, $e], 'Oak Pact', 'OAK');
        $this->game->alliances->leave($d->id);
        $this->assertSame($e->id, $this->leaderOf($two));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliance_elections WHERE alliance_id = :a', ['a' => $two]));
        // a member who goes is no vacancy
        [$f, $g] = $this->empires(2);
        $three = $this->alliance([$f, $g], 'Elm Pact', 'ELM');
        $this->game->alliances->leave($g->id);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliance_elections WHERE alliance_id = :a', ['a' => $three]));
    }

    public function testAMotionOfNoConfidenceCallsAnElectionOnceEnoughFile(): void
    {
        $this->play();
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $n = $this->game->nations;
        $this->refusal('leader_motion', fn() => $n->motion($a->id));
        $this->assertSame(['filed' => 1, 'needed' => 2, 'called' => false], $n->motion($b->id), 'half of 3 members, rounded up');
        $this->refusal('motion_filed', fn() => $n->motion($b->id));
        $this->assertSame(['filed' => 1, 'needed' => 2, 'mine' => true], $n->status($id, $b->id)['motions']);
        $this->assertSame(['filed' => 2, 'needed' => 2, 'called' => true], $n->motion($c->id));
        $x = $n->status($id)['election'];
        $this->assertTrue($x !== null && $x['kind'] === 'confidence' && $x['candidates'] === [], 'the leader is not a candidate unless it stands');
        $this->assertSame(0, $n->status($id)['motions']['filed'], 'the motions are spent');
        $this->refusal('election_open', fn() => $n->motion($b->id));
        $n->stand($b->id);
        $n->vote($b->id, $b->id);
        $n->vote($c->id, $b->id);
        $this->closeElection();
        $this->assertSame($b->id, $this->leaderOf($id));

        // the leader may stand to keep the lead
        $this->assertSame(['filed' => 1, 'needed' => 2, 'called' => false], $n->motion($a->id));
        $this->assertSame(['filed' => 2, 'needed' => 2, 'called' => true], $n->motion($c->id));
        $n->stand($b->id);
        $n->vote($b->id, $b->id);
        $this->closeElection();
        $this->assertSame(['result' => 'kept', 'winner' => $b->id], $this->lastResult($id));
    }

    public function testMotionsAreOffUnlessTheRulesetAllowsThem(): void
    {
        $this->play(['no_confidence' => null]);
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $this->refusal('no_confidence_off', fn() => $this->game->nations->motion($b->id));
        $this->assertNull($this->game->nations->status($id)['motions']);
    }

    // ------------------------------------------------------------------ the clock and the API

    public function testTheSchedulerRunsElectionsOnlyWhereMembersVote(): void
    {
        $this->play();
        $tasks = new Scheduler($this->db());
        $this->game->schedule($tasks);
        $this->assertTrue(in_array('elections', $tasks->taskNames(), true));
        foreach ([null, ['election' => 'founder'], ['enabled' => false]] as $nations) {
            $this->fresh();
            $this->play($nations);
            $tasks = new Scheduler($this->db());
            $this->game->schedule($tasks);
            $this->assertFalse(in_array('elections', $tasks->taskNames(), true));
        }
    }

    public function testTheApiVotesAndShowsTheElection(): void
    {
        $this->play(['leader_title' => 'president']);
        [$a, $b, $c] = $this->empires(3);
        $id = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $actions = $this->game->apiActions();
        foreach ([...EmpireApi::NATION_ACTIONS, ...EmpireApi::RELATION_ACTIONS] as $name) {
            $this->assertTrue(isset($actions[$name]), $name);
        }
        $this->assertSame([], array_intersect($this->game->actionsOff(), [...EmpireApi::NATION_ACTIONS, ...EmpireApi::RELATION_ACTIONS]));
        $this->callElection($id);
        $actions['stand_for_leader']['run']($b->userId, []);
        $actions['vote_leader']['run']($c->userId, ['empire' => $b->id]);
        $state = $this->game->apiState($c->userId);
        $this->assertSame('president', $state['nation']['title']);
        $this->assertSame($b->id, $state['nation']['election']['my_vote']);
        $this->assertSame($id, $state['alliance']['alliance_id']);
        $this->assertSame(null, $state['alliance']['home_server']);
        $this->assertSame([], $state['alliance_relations']);
        $this->assertSame($id, $state['alliances'][0]['alliance_id']);
        $this->refusal('election_open', fn() => $actions['no_confidence']['run']($b->userId, []));
    }

    public function testAComputerPlayerSeesTheElectionAndVotesInIt(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$d], 'Oak Pact', 'OAK');
        $this->callElection($iron);
        $this->game->nations->stand($b->id);
        $view = $this->game->computerView($c->userId);
        $this->assertSame(2, count($view['nation']['election']['candidates']));
        $this->assertSame(3, count($view['members']));
        $this->assertSame($iron, $view['alliance']['alliance_id']);
        $this->assertSame([$iron, $oak], array_column($view['alliances'], 'alliance_id'));
        $dice = new class implements \RealmForge\Core\Random {
            public function between(float $min, float $max): float { return $min; }
        };
        $context = new \RealmForge\Core\ComputerContext($c->userId, 'builder', 'hard', $view, $this->game->computerActions(), $this->clock->now(), 30, 0, [],
            $dice, static fn(): array => []);
        $moves = $this->game->computerStrategy('builder', 'hard')->decide($context);
        $votes = array_values(array_filter($moves, static fn(\RealmForge\Core\ComputerMove $m): bool => $m->action === 'vote_leader'));
        $this->assertSame(1, count($votes), 'it votes');
        $this->game->computerPlay($c->userId, $votes[0]->action, $votes[0]->params);
        $this->assertTrue($this->game->nations->status($iron, $c->id)['election']['my_vote'] !== null);
        // the leader of a one-member alliance asks its neighbours for peace, and the game takes it
        $leaderView = $this->game->computerView($d->userId);
        $this->assertSame([], $leaderView['alliance_relations']);
        $this->game->computerPlay($d->userId, 'propose_alliance_treaty', ['alliance' => $iron, 'type' => 'peace']);
        $this->assertSame(1, count($this->game->relations->of($oak)));
    }

    // ------------------------------------------------------------------ relations: war

    public function testAnAllianceWarMakesEveryMemberAnEnemy(): void
    {
        $this->play(['election' => 'founder'], ['require_war' => true]);
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $r = $this->game->relations;
        $diplomacy = $this->game->diplomacy;
        $this->refusal('no_war', fn() => $diplomacy->checkHostile($this->reload($b), $this->reload($d), true));
        $this->assertFalse($diplomacy->atWar($b->id, $d->id));

        $this->refusal('not_leader', fn() => $r->declareWar($b->id, $oak));
        $this->refusal('same_alliance', fn() => $r->declareWar($a->id, $iron));
        $this->refusal('no_such_alliance', fn() => $r->declareWar($a->id, 99999));
        $r->declareWar($a->id, $oak);
        $this->assertTrue(in_array('alliance_war_declared', $this->publicEvents(), true));
        $this->assertTrue(in_array('alliance_war_on_you', $this->events($c), true), 'the other leader is told');
        $this->assertFalse(in_array('alliance_war_on_you', $this->events($d), true));
        foreach ([[$a, $c], [$b, $d], [$d, $a], [$c, $b]] as [$x, $y]) {
            $this->assertTrue($diplomacy->atWar($x->id, $y->id), "$x->name and $y->name");
            $this->assertTrue($diplomacy->checkHostile($this->reload($x), $this->reload($y), true), 'an attack is allowed, and a war lifts the range');
        }
        $this->assertFalse($diplomacy->atWar($a->id, $b->id), 'allies are not at war');
        $this->refusal('allied', fn() => $diplomacy->checkHostile($this->reload($a), $this->reload($b), true));
        $this->refusal('at_war', fn() => $r->declareWar($a->id, $oak));
        $this->refusal('at_war', fn() => $r->declareWar($c->id, $iron), 'the other side may not declare a second war either');
        $this->refusal('at_war', fn() => $diplomacy->declareWar($b->id, $d->id), 'nor may a member declare one of its own on the enemy');
        $this->assertSame('war', $r->of($iron)[0]['kind']);
        $this->assertTrue($r->of($iron)[0]['proposed_by_me'] && !$r->of($oak)[0]['proposed_by_me']);

        $this->refusal('alliance_not_at_war', fn() => $r->endWar($c->id, $iron), 'only the declarer calls it off');
        $this->refusal('not_leader', fn() => $r->endWar($b->id, $oak));
        $r->endWar($a->id, $oak);
        $this->assertFalse($diplomacy->atWar($b->id, $d->id));
        $this->refusal('no_war', fn() => $diplomacy->checkHostile($this->reload($b), $this->reload($d), true));
        $this->assertSame([], $r->of($iron));
    }

    public function testJoiningAndLeavingChangeWhoIsCoveredAtOnce(): void
    {
        $this->play(['election' => 'founder']);
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c], 'Oak Pact', 'OAK');
        $this->game->relations->declareWar($a->id, $oak);
        $this->assertFalse($this->game->diplomacy->atWar($b->id, $d->id), 'dave is in no alliance');
        $this->game->alliances->invite($c->id, $d->id);
        $this->game->alliances->join($d->id, $oak);
        $this->assertTrue($this->game->diplomacy->atWar($b->id, $d->id), 'joining puts him at war');
        $this->game->alliances->leave($d->id);
        $this->assertFalse($this->game->diplomacy->atWar($b->id, $d->id), 'and leaving takes him out of it');
        $this->game->alliances->leave($b->id);
        $this->assertFalse($this->game->diplomacy->atWar($b->id, $c->id));
        $this->assertTrue($this->game->diplomacy->atWar($a->id, $c->id));
        $this->assertSame($iron, $this->game->alliances->of($a->id)['alliance_id']);
    }

    public function testTheWarLimitCountsAllianceWars(): void
    {
        $this->play(['election' => 'founder'], ['max_wars' => 1]);
        [$a, $b, $c, $d, $e, $f] = $this->empires(6);
        $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $elm = $this->alliance([$e, $f], 'Elm Pact', 'ELM');
        $this->game->relations->declareWar($a->id, $oak);
        $this->refusal('war_limit', fn() => $this->game->relations->declareWar($a->id, $elm));
        $this->game->relations->declareWar($c->id, $elm);
    }

    // ------------------------------------------------------------------ relations: treaties

    public function testAnAllianceTreatyProtectsEveryMember(): void
    {
        $this->play(['election' => 'founder'], ['require_war' => true]);
        [$a, $b, $c, $d, $e] = $this->empires(5);
        $iron = $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $r = $this->game->relations;
        $diplomacy = $this->game->diplomacy;
        $r->declareWar($a->id, $oak);

        $this->refusal('unknown', fn() => $r->propose($c->id, $iron, 'marriage'));
        $id = $r->propose($c->id, $iron, 'peace');
        $this->assertTrue(in_array('alliance_treaty_offered', $this->events($a), true));
        $this->refusal('treaty_exists', fn() => $r->propose($a->id, $oak, 'pact'));
        $this->refusal('at_war', fn() => $r->declareWar($c->id, $iron), 'the war is on');
        $this->refusal('no_treaty', fn() => $r->accept($c->id, $id), 'the proposer cannot sign its own offer');
        $this->refusal('not_leader', fn() => $r->accept($b->id, $id));
        $this->assertSame('pending', $r->of($oak)[0]['status']);
        $r->accept($a->id, $id);

        $this->assertSame('peace', $diplomacy->treatyBetween($b->id, $d->id));
        $this->assertSame('peace', $diplomacy->treatyBetween($c->id, $a->id));
        $this->assertFalse($diplomacy->atWar($a->id, $c->id), 'signing ended the war');
        $this->assertTrue(in_array('alliance_treaty_signed', $this->publicEvents(), true));
        $this->refusal('treaty_peace', fn() => $diplomacy->checkHostile($this->reload($b), $this->reload($d), true));
        $this->refusal('treaty_peace', fn() => $diplomacy->checkHostile($this->reload($c), $this->reload($a), false));
        $this->refusal('treaty_in_force', fn() => $diplomacy->declareWar($b->id, $d->id));
        $this->refusal('treaty_in_force', fn() => $r->declareWar($a->id, $oak));
        $diplomacy->checkAid($this->reload($b), $this->reload($d));
        $this->assertSame([$c->id, $d->id], $r->partners($a->id));
        $friends = array_column($this->game->targets->list($this->reload($a), ['hide' => [], 'sort' => 'rank']), 'friend', 'empire_id');
        $this->assertTrue(($friends[$c->id] ?? false) && ($friends[$d->id] ?? false), 'partners are friends in the target list');

        // dave leaves, and erin joins: cover follows the alliance at once
        $this->game->alliances->leave($d->id);
        $this->assertNull($diplomacy->treatyBetween($b->id, $d->id));
        $this->game->alliances->invite($c->id, $e->id);
        $this->game->alliances->join($e->id, $oak);
        $this->assertSame('peace', $diplomacy->treatyBetween($b->id, $e->id));
        $this->assertTrue($diplomacy->checkHostile($this->reload($b), $this->reload($d), false) === false, 'dave is outside it now');

        // it is binding for a day
        $this->refusal('treaty_binding', fn() => $r->end($a->id, $id));
        $this->hours(24);
        $this->refusal('not_leader', fn() => $r->end($b->id, $id));
        $r->end($c->id, $id);
        $this->assertNull($diplomacy->treatyBetween($b->id, $e->id));
        $this->assertTrue(in_array('alliance_treaty_broken', $this->publicEvents(), true));
        $this->assertTrue(in_array('alliance_treaty_ended', $this->events($a), true));
    }

    public function testAnOfferIsAnsweredWithdrawnOrDeclined(): void
    {
        $this->play(['election' => 'founder']);
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $r = $this->game->relations;
        $id = $r->propose($a->id, $oak, 'peace');
        $this->refusal('no_treaty', fn() => $r->decline($a->id, $id));
        $this->refusal('no_treaty', fn() => $r->withdraw($c->id, $id));
        $r->decline($c->id, $id);
        $this->assertTrue(in_array('alliance_treaty_declined', $this->events($a), true));
        $this->assertNull($this->game->diplomacy->treatyBetween($a->id, $c->id));
        $this->refusal('no_treaty', fn() => $r->accept($c->id, $id), 'a declined offer is closed');
        $id = $r->propose($a->id, $oak, 'peace');
        $r->withdraw($a->id, $id);
        $this->assertSame([], $r->of($iron));
    }

    public function testATreatyThatRequiresAnotherReplacesIt(): void
    {
        $base = require __DIR__ . '/../rulesets/test.php';
        $this->play(['election' => 'founder'], [], ['treaties' => $base['treaties'] + ['league' => ['requires' => 'peace', 'peace' => true, 'binding_hours' => 0]]]);
        [$a, $b, $c, $d] = $this->empires(4);
        $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $r = $this->game->relations;
        $this->refusal('treaty_requires', fn() => $r->propose($a->id, $oak, 'league'));
        $r->accept($c->id, $r->propose($a->id, $oak, 'peace'));
        $league = $r->propose($a->id, $oak, 'league');
        $r->accept($c->id, $league);
        $this->assertSame('league', $this->game->diplomacy->treatyBetween($b->id, $d->id));
        $this->assertSame(1, count($r->of($oak)), 'the peace it replaced is gone');
    }

    public function testRelationsEndWhenAnAllianceCloses(): void
    {
        $this->play(['election' => 'founder']);
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $r = $this->game->relations;
        $r->declareWar($a->id, $oak);
        $this->game->alliances->leave($d->id);
        $this->assertTrue($this->game->diplomacy->atWar($a->id, $c->id), 'one member is enough to keep the alliance and its war');
        $this->game->alliances->leave($c->id);   // the last one closes it
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliance_relations'));
        $this->assertSame([], $r->of($iron));
        $this->assertFalse($this->game->diplomacy->atWar($a->id, $c->id));
        $this->assertFalse($this->game->diplomacy->atWar($b->id, $d->id));
        $this->assertTrue(in_array('alliance_relation_closed', $this->events($a), true), 'the other leader is told');

        // an offer to an alliance that closes goes too
        [$e, $f] = $this->empires(2);
        $elm = $this->alliance([$e, $f], 'Elm Pact', 'ELM');
        $r->propose($a->id, $elm, 'peace');
        $this->game->alliances->leave($e->id);
        $this->game->alliances->leave($f->id);
        $this->assertSame([], $r->of($iron));
    }

    // ------------------------------------------------------------------ leaders and relations together

    public function testRelationsBelongToTheAllianceAndFollowTheElectedLeader(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b, $c], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$d], 'Oak Pact', 'OAK');
        $this->game->relations->declareWar($a->id, $oak);
        $this->callElection($iron);
        $this->game->nations->stand($b->id);
        $this->game->nations->vote($b->id, $b->id);
        $this->game->nations->vote($c->id, $b->id);
        $this->closeElection();
        $this->assertSame($b->id, $this->leaderOf($iron));
        $this->refusal('not_leader', fn() => $this->game->relations->endWar($a->id, $oak));
        $this->assertTrue($this->game->diplomacy->atWar($c->id, $d->id), 'the war goes on under the new leader');
        $this->game->relations->endWar($b->id, $oak);
        $this->assertFalse($this->game->diplomacy->atWar($c->id, $d->id));
    }

    public function testRelationsOffKeepsAlliancesApartButElectionsGoOn(): void
    {
        $this->play(['relations' => false]);
        [$a, $b, $c, $d] = $this->empires(4);
        $iron = $this->alliance([$a, $b], 'Iron Pact', 'IRON');
        $oak = $this->alliance([$c, $d], 'Oak Pact', 'OAK');
        $this->assertFalse($this->game->relations->enabled());
        $this->assertTrue($this->game->nations->voting());
        $this->refusal('relations_off', fn() => $this->game->relations->declareWar($a->id, $oak));
        $this->refusal('relations_off', fn() => $this->game->relations->propose($a->id, $oak, 'peace'));
        $this->assertSame([], $this->game->relations->of($iron));
        $this->assertFalse($this->game->diplomacy->atWar($a->id, $c->id));
        $this->assertSame([], array_values(array_intersect($this->game->actionsOff(), EmpireApi::NATION_ACTIONS)));
        $this->assertSame(EmpireApi::RELATION_ACTIONS, array_values(array_intersect($this->game->actionsOff(), EmpireApi::RELATION_ACTIONS)));
        $this->hours(48);   // the elections still run
        $this->assertSame(2, $this->game->nations->run());
    }

    public function testTheNewColumnsExistAndAreEmpty(): void
    {
        $this->play(null);
        [$a] = $this->empires(1);
        $id = $this->game->alliances->create($a->id, 'Iron Pact', 'IRON');
        $row = $this->db()->fetchOne('SELECT home_server, leader_since FROM alliances WHERE alliance_id = :a', ['a' => $id]);
        $this->assertNull($row['home_server']);
        $this->assertSame(self::T0, (int)$row['leader_since']);
        $this->db()->execute("UPDATE alliances SET home_server = 'north.example.test' WHERE alliance_id = :a", ['a' => $id]);
        $this->assertSame('north.example.test', $this->game->alliances->of($a->id)['home_server']);
    }
}
