<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Messages;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Treaties, war, ally aid, alliance groups and player messages on the `test` ruleset (tests/rulesets/test.php),
 * against a real database, with even dice (FixedRandom from CombatTest).
 *
 * Treaty types: peace (up to 3, binding 24 hours, +5% income for both, allows aid) and pact (one, half of each
 * other's army helps defend and half of their agents count against hostile ops). Aid costs a turn, twice a day, at
 * most half of each item held. Alliances hold up to 3 empires.
 */
final class DiplomacyTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
    }

    /** @param array<string,mixed> $changes */
    private function play(array $changes = []): void
    {
        $ruleset = new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', $changes));
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, $this->dice);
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

    /** @param array<string,int> $units */
    private function giveUnits(Empire $e, array $units): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($units): void {
            $x->state = $x->state->with(['units' => array_replace($x->state->units, $units)]);
        });
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return list<string> the empire's own news events, oldest first, without its founding */
    private function events(Empire $e): array
    {
        $events = array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event'));
        return array_values(array_filter($events, static fn(string $x): bool => $x !== 'founded'));
    }

    /** @return list<string> the round's public news events, oldest first, without empires being founded */
    private function publicEvents(): array
    {
        $events = array_reverse(array_column($this->game->news->feed($this->round, 200), 'event'));
        return array_values(array_filter($events, static fn(string $e): bool => $e !== 'founded'));
    }

    // ------------------------------------------------------------------ treaties

    public function testATreatyIsProposedSignedAndEndedOnceNoLongerBinding(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $d = $this->game->diplomacy;

        $id = $d->propose($a->id, $b->id, 'peace');
        $this->assertSame(['treaty_offered'], $this->events($b));
        $this->assertSame('pending', $d->treaties($b->id)[0]['status']);
        $this->assertFalse($d->treaties($b->id)[0]['proposed_by_me']);
        $this->refusal('treaty_exists', fn() => $d->propose($a->id, $b->id, 'pact'));
        $this->refusal('treaty_exists', fn() => $d->propose($b->id, $a->id, 'peace'));
        $this->refusal('self_target', fn() => $d->propose($a->id, $a->id, 'peace'));
        $this->refusal('unknown', fn() => $d->propose($a->id, $c->id, 'marriage'));
        $this->refusal('no_treaty', fn() => $d->accept($a->id, $id));
        $this->refusal('no_treaty', fn() => $d->accept($c->id, $id));

        $d->accept($b->id, $id);
        $this->assertSame('peace', $d->treatyBetween($b->id, $a->id));
        $this->assertSame(['treaty_signed'], $this->publicEvents());
        $this->assertSame(self::T0 + 24 * 3600, $d->treaties($a->id)[0]['binding_until']);

        $this->refusal('treaty_peace', fn() => $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]));
        $this->refusal('treaty_peace', fn() => $this->game->ops->cast($b->id, 'pilfer', $a->id));
        $this->refusal('treaty_in_force', fn() => $d->declareWar($a->id, $b->id));
        $this->refusal('treaty_binding', fn() => $d->end($b->id, $id));
        $this->refusal('no_treaty', fn() => $d->end($c->id, $id));

        $this->clock->set(self::T0 + 24 * 3600);
        $d->end($b->id, $id);
        $this->assertNull($d->treatyBetween($a->id, $b->id));
        $this->assertSame(['treaty_signed', 'treaty_broken'], $this->publicEvents());
        $this->assertSame([], $d->treaties($a->id));
        $this->assertTrue($this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]) !== null, 'no treaty, no peace');
    }

    public function testOffersCanBeDeclinedOrWithdrawn(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;

        $first = $d->propose($a->id, $b->id, 'peace');
        $this->refusal('no_treaty', fn() => $d->decline($a->id, $first));
        $this->refusal('no_treaty', fn() => $d->withdraw($b->id, $first));
        $d->withdraw($a->id, $first);
        $this->refusal('no_treaty', fn() => $d->accept($b->id, $first));

        $second = $d->propose($b->id, $a->id, 'pact');
        $d->decline($a->id, $second);
        $this->assertSame([], $d->treaties($a->id));
        $this->assertSame(['withdrawn', 'declined'], array_column(
            $this->db()->fetchAll('SELECT status FROM treaties ORDER BY treaty_id'), 'status'));
    }

    public function testEachTreatyTypeHasALimit(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $d = $this->game->diplomacy;

        $d->accept($b->id, $d->propose($a->id, $b->id, 'pact'));
        $this->refusal('treaty_limit', fn() => $d->propose($a->id, $c->id, 'pact'));
        $offer = $d->propose($c->id, $a->id, 'pact');
        $this->refusal('treaty_limit', fn() => $d->accept($a->id, $offer));
        $dave = $this->newEmpire('dave');
        $d->accept($dave->id, $d->propose($a->id, $dave->id, 'peace'));
        $this->assertSame('peace', $d->treatyBetween($a->id, $dave->id), 'the limit is per type');
    }

    public function testTreatyModifiersActOnBothWhileActive(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;

        $id = $d->propose($a->id, $b->id, 'peace');
        $this->assertSame([], $this->reload($a)->state->effects, 'nothing while pending');
        $d->accept($b->id, $id);
        $this->assertSame(['income' => 1.05], $this->reload($a)->state->effects);
        $this->assertSame(['income' => 1.05], $this->reload($b)->state->effects);
        $this->assertSame(1.05, $this->game->ruleset->modifier($this->reload($a)->state, 'income'));

        $this->clock->set(self::T0 + 24 * 3600);
        $d->end($a->id, $id);
        $this->assertSame([], $this->reload($b)->state->effects);
    }

    // ------------------------------------------------------------------ war

    public function testWarIsDeclaredEndedAndLiftsTheScoreRange(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;
        $this->db()->execute('UPDATE empires SET score = 1 WHERE empire_id = :id', ['id' => $b->id]);
        $this->refusal('out_of_range', fn() => $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]));

        $d->declareWar($a->id, $b->id);
        $this->assertTrue($d->atWar($b->id, $a->id), 'either side counts');
        $this->assertSame(['war_declared'], $this->publicEvents());
        $this->refusal('at_war', fn() => $d->declareWar($a->id, $b->id));
        $this->refusal('at_war', fn() => $d->declareWar($b->id, $a->id));   // a war the other side declared counts too
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM wars WHERE ended_at IS NULL'), 'one war, not two');
        $this->assertTrue($this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]) !== null);

        $this->refusal('not_at_war', fn() => $d->endWar($b->id, $a->id));
        $d->endWar($a->id, $b->id);
        $this->assertFalse($d->atWar($a->id, $b->id));
        $this->assertSame(['war_declared', 'battle', 'war_ended'], $this->publicEvents());
    }

    public function testSigningATreatyEndsAWar(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;
        $d->declareWar($a->id, $b->id);
        $this->db()->execute('INSERT INTO wars (round_id, declarer_id, target_id, declared_at) VALUES (:r, :a, :b, :now)',
            ['r' => $this->round, 'a' => $b->id, 'b' => $a->id, 'now' => self::T0]);   // a pair of wars from before the refusal: both end
        $d->accept($a->id, $d->propose($b->id, $a->id, 'peace'));
        $this->assertFalse($d->atWar($a->id, $b->id));
    }

    public function testARulesetCanRequireWarBeforeAnAttack(): void
    {
        $config = require __DIR__ . '/../rulesets/test.php';
        $this->play(['diplomacy' => ['require_war' => true] + $config['diplomacy']]);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->refusal('no_war', fn() => $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]));
        $this->giveUnits($b, ['spy' => 1]);
        $this->giveUnits($a, ['spy' => 100]);
        $this->assertSame('pilfer', $this->game->ops->cast($a->id, 'pilfer', $b->id)['op'], 'ops need no war');
        $this->game->diplomacy->declareWar($b->id, $a->id);
        $this->assertTrue($this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]) !== null, 'their declaration counts');
    }

    // ------------------------------------------------------------------ help from partners

    /**
     * Bob raids Alice with 10 soldiers. Her pact with Carol lends 5 of Carol's 10 soldiers: defence 15, 14, 13 against
     * attack 20 a round, one defender lost each round (0.05 x 20/15 x 15 = 1.0, then 1.0, then 1.0), the attacker none.
     * Of the 3 lost, Carol's share is floor(3 x 5/15) = 1; Alice loses 2. Alone she would have defended with 27.
     */
    public function testAPactSendsPartOfTheAllysArmyToDefend(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->game->diplomacy->accept($c->id, $this->game->diplomacy->propose($a->id, $c->id, 'pact'));

        $report = $this->game->combat->attack($b->id, $a->id, 'raid', ['soldier' => 10]);
        $this->assertTrue($report !== null);
        $this->assertSame(42.0, $report['defence']);
        $this->assertSame(['soldier' => 3], $report['defender_losses']);
        $this->assertSame(['Carolria' => 1], $report['helpers']);
        $this->assertSame(8, $this->reload($a)->state->units['soldier']);
        $this->assertSame(9, $this->reload($c)->state->units['soldier']);
        $this->assertSame(10, $this->reload($b)->state->units['soldier']);
        $this->assertTrue(in_array('ally_defended', $this->events($c), true));
    }

    /**
     * Bob (30 spies) pilfers Alice (10 spies), both on 60 acres: ratio 3, and 3 x 0.9 >= 2 succeeds. Once Carol's pact
     * lends half of her 10 spies, the ratio is 30/15 = 2, and 2 x 0.9 fails.
     */
    public function testAPactLendsAgentsAgainstHostileOps(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->giveUnits($a, ['spy' => 10]);
        $this->giveUnits($b, ['spy' => 30]);
        $this->giveUnits($c, ['spy' => 10]);

        $this->dice->queue(0.9);
        $this->assertTrue($this->game->ops->cast($b->id, 'pilfer', $a->id)['success']);
        $this->game->diplomacy->accept($c->id, $this->game->diplomacy->propose($a->id, $c->id, 'pact'));
        $this->dice->queue(0.9, 0.9);
        $this->assertFalse($this->game->ops->cast($b->id, 'pilfer', $a->id)['success']);
    }

    // ------------------------------------------------------------------ aid

    public function testAidGoesToAPartnerWhoseTreatyAllowsIt(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $d = $this->game->diplomacy;
        $this->refusal('no_aid', fn() => $d->sendAid($a->id, $b->id, ['gold' => 100], []));
        $d->accept($b->id, $d->propose($a->id, $b->id, 'peace'));
        $d->accept($c->id, $d->propose($a->id, $c->id, 'pact'));
        $this->refusal('no_aid', fn() => $d->sendAid($a->id, $c->id, ['gold' => 100], []));

        $turns = $this->reload($a)->turns;
        $this->refusal('aid_share', fn() => $d->sendAid($a->id, $b->id, ['gold' => 501], []));
        $this->refusal('bad_count', fn() => $d->sendAid($a->id, $b->id, ['gold' => 0], []));
        $this->refusal('unknown', fn() => $d->sendAid($a->id, $b->id, ['mithril' => 1], []));
        $d->sendAid($a->id, $b->id, ['gold' => 500], ['soldier' => 5]);
        // the turn paid for it ran a tick first, which left Alice 1001 gold
        $this->assertSame(501, $this->reload($a)->state->resources['gold']);
        $this->assertSame(1500, $this->reload($b)->state->resources['gold']);
        $this->assertSame(5, $this->reload($a)->state->units['soldier']);
        $this->assertSame(15, $this->reload($b)->state->units['soldier']);
        $this->assertSame($turns - 1, $this->reload($a)->turns);
        $this->assertTrue(in_array('aid_received', $this->events($b), true));

        $d->sendAid($a->id, $b->id, ['gold' => 10], []);
        $this->refusal('aid_limit', fn() => $d->sendAid($a->id, $b->id, ['gold' => 10], []));
        $this->clock->set(self::T0 + 86400);
        $d->sendAid($a->id, $b->id, ['gold' => 10], []);
    }

    // ------------------------------------------------------------------ alliances

    public function testAllianceMembersJoinByInvitationAndCannotTurnOnEachOther(): void
    {
        $this->play();
        [$a, $b, $c, $e] = [$this->newEmpire('alice'), $this->newEmpire('bob'), $this->newEmpire('carol'), $this->newEmpire('dave')];
        $al = $this->game->alliances;

        $this->refusal('bad_alliance_name', fn() => $al->create($a->id, 'X', 'IRON'));
        $this->refusal('bad_alliance_name', fn() => $al->create($a->id, 'Iron Pact', 'I'));
        $id = $al->create($a->id, 'Iron Pact', 'IRON');
        $this->refusal('you_in_alliance', fn() => $al->create($a->id, 'Second', 'TWO'));
        $this->refusal('alliance_taken', fn() => $al->create($b->id, 'Other', 'IRON'));
        $this->refusal('no_invite', fn() => $al->join($b->id, $id));
        $this->refusal('not_leader', fn() => $al->invite($b->id, $c->id));

        $al->invite($a->id, $b->id);
        $this->assertTrue(in_array('alliance_invited', $this->events($b), true));
        $this->clock->set(self::T0 + 1);
        $al->join($b->id, $id);
        $al->invite($a->id, $c->id);
        $al->invite($a->id, $e->id);
        $this->clock->set(self::T0 + 2);
        $al->join($c->id, $id);
        $this->refusal('alliance_full', fn() => $al->join($e->id, $id));
        $this->refusal('in_alliance', fn() => $al->invite($a->id, $b->id));

        $this->assertTrue($al->together($b->id, $c->id));
        $this->assertSame(['Aliceria', 'Bobria', 'Carolria'], array_column($al->members($id), 'name'));
        $this->refusal('allied', fn() => $this->game->combat->attack($b->id, $c->id, 'raid', ['soldier' => 5]));
        $this->refusal('allied', fn() => $this->game->ops->cast($b->id, 'pilfer', $c->id));
        $this->refusal('allied', fn() => $this->game->diplomacy->declareWar($b->id, $c->id));

        $ranks = $al->rankings($this->round);
        $this->assertSame(1, count($ranks));
        $this->assertSame(3, $ranks[0]['members']);
        $scores = (int)$this->db()->fetchValue('SELECT SUM(score) FROM empires WHERE empire_id IN (:a, :b, :c)',
            ['a' => $a->id, 'b' => $b->id, 'c' => $c->id]);
        $this->assertSame($scores, $ranks[0]['score']);
        $this->assertSame(['alliance_founded', 'alliance_joined', 'alliance_joined'], $this->publicEvents());
    }

    public function testLeavingPassesTheLeadAndTheLastMemberClosesTheAlliance(): void
    {
        $this->play();
        [$a, $b, $c] = [$this->newEmpire('alice'), $this->newEmpire('bob'), $this->newEmpire('carol')];
        $al = $this->game->alliances;
        $id = $al->create($a->id, 'Iron Pact', 'IRON');
        foreach ([$b, $c] as $i => $e) {
            $al->invite($a->id, $e->id);
            $this->clock->set(self::T0 + $i + 1);
            $al->join($e->id, $id);
        }

        $this->refusal('self_target', fn() => $al->remove($a->id, $a->id));
        $al->leave($a->id);
        $this->assertSame($b->id, $al->of($c->id)['leader_id'] ?? null, 'the earliest member leads');
        $this->assertNull($al->of($a->id));
        $this->refusal('not_leader', fn() => $al->remove($c->id, $b->id));
        $this->refusal('not_in_alliance', fn() => $al->remove($b->id, $a->id));
        $al->remove($b->id, $c->id);
        $this->refusal('no_alliance', fn() => $al->leave($c->id));
        $al->leave($b->id);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliances'));
        $this->assertSame([], $al->rankings($this->round));
        $this->assertSame(['alliance_founded', 'alliance_joined', 'alliance_joined', 'alliance_left', 'alliance_removed',
            'alliance_left'], $this->publicEvents());
    }

    // ------------------------------------------------------------------ messages

    public function testMessagesGoBetweenPlayersAndEachSideDeletesItsOwnCopy(): void
    {
        $this->play();
        $p = $this->game->players;
        $ann = $p->register('ann', 'ann@example.test', 'password-123');
        $ben = $p->register('ben', 'ben@example.test', 'password-123');
        $cy = $p->register('cyd', 'cyd@example.test', 'password-123');
        $m = $this->game->messages;

        $this->refusal('message_self', fn() => $m->send($ann, $ann, 'Hi', 'Hello'));
        $this->refusal('no_recipient', fn() => $m->send($ann, 999999, 'Hi', 'Hello'));
        $this->refusal('bad_message', fn() => $m->send($ann, $ben, '  ', 'Hello'));
        $this->refusal('bad_message', fn() => $m->send($ann, $ben, 'Hi', str_repeat('x', Messages::MAX_BODY + 1)));

        $id = $m->send($ann, $ben, ' Terms ', 'Peace for gold?');
        $this->assertSame(1, $m->unread($ben));
        $this->assertSame([['message_id' => $id, 'thread_id' => $id, 'other' => 'ann', 'subject' => 'Terms', 'sent_at' => self::T0, 'read' => false]],
            $m->inbox($ben));
        $this->assertSame('ben', $m->sent($ann)[0]['other']);
        $this->assertSame([], $m->inbox($ann));

        $this->refusal('no_message', fn() => $m->read($cy, $id));
        $this->clock->set(self::T0 + 5);
        $this->assertSame(self::T0, $m->read($ann, $id)['sent_at']);
        $this->assertSame(1, $m->unread($ben), 'the sender opening it is no read mark');
        $msg = $m->read($ben, $id);
        $this->assertSame('Peace for gold?', $msg['body']);
        $this->assertSame(self::T0 + 5, $msg['read_at']);
        $this->assertSame(0, $m->unread($ben));
        $this->assertTrue($m->sent($ann)[0]['read']);

        $m->delete($ben, $id);
        $this->assertSame([], $m->inbox($ben));
        $this->refusal('no_message', fn() => $m->delete($ben, $id));
        $this->assertSame(1, count($m->sent($ann)));
        $m->delete($ann, $id);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM messages'));
    }

    public function testMessagesFormThreadsSortedByTheLastReply(): void
    {
        $this->play();
        $p = $this->game->players;
        $ann = $p->register('ann', 'ann@example.test', 'password-123');
        $ben = $p->register('ben', 'ben@example.test', 'password-123');
        $cy = $p->register('cyd', 'cyd@example.test', 'password-123');
        $m = $this->game->messages;

        $first = $m->send($ann, $ben, 'Terms', 'Peace for gold?');
        $this->clock->set(self::T0 + 10);
        $second = $m->send($cy, $ben, 'Hello', 'Hi there.');
        $this->assertSame([$second, $first], array_column($m->threads($ben), 'thread_id'), 'the newest thread first');

        $this->clock->set(self::T0 + 20);
        $m->reply($ben, $first, 'How much gold?');
        $this->clock->set(self::T0 + 30);
        $m->reply($ann, $first, 'A thousand.');
        $threads = $m->threads($ben);
        $this->assertSame([$first, $second], array_column($threads, 'thread_id'), 'a reply brings its thread to the top');
        $this->assertSame(['thread_id' => $first, 'other_id' => $ann, 'other' => 'ann', 'subject' => 'Terms',
            'last_at' => self::T0 + 30, 'count' => 3, 'unread' => 2, 'notices' => false], $threads[0]);
        $this->assertSame(3, $m->unread($ben));

        $t = $m->thread($ben, $first);
        $this->assertSame(['Peace for gold?', 'How much gold?', 'A thousand.'], array_column($t['messages'], 'body'));
        $this->assertSame([false, true, false], array_column($t['messages'], 'mine'));
        $this->assertSame(1, $m->unread($ben), 'opening a thread reads it');
        $this->refusal('no_message', fn() => $m->thread($cy, $first));
        $this->refusal('no_message', fn() => $m->reply($cy, $first, 'Me too'));

        $m->deleteThread($ben, $first);
        $this->assertSame([$second], array_column($m->threads($ben), 'thread_id'));
        $this->assertSame([$first], array_column($m->threads($ann), 'thread_id'), 'the other side keeps its copy');
        $m->reply($ann, $first, 'Still there?');
        $this->assertSame('Still there?', $m->thread($ben, $first)['messages'][0]['body'], 'a new reply brings it back');
    }

    public function testTheGameSendsNotices(): void
    {
        $this->play();
        $a = $this->newEmpire('ann');
        $b = $this->newEmpire('ben');
        $c = $this->newEmpire('cyd');
        $m = $this->game->messages;
        $notices = function (Empire $e) use ($m): array {
            $t = array_values(array_filter($m->threads($e->userId), static fn(array $t): bool => $t['notices']));
            return $t === [] ? [] : array_column($m->thread($e->userId, $t[0]['thread_id'])['messages'], 'body');
        };

        $this->game->diplomacy->declareWar($a->id, $b->id);
        $this->assertSame(['Annria has declared war on you.'], $notices($b));
        $this->refusal('no_reply', fn() => $m->reply($b->userId, $m->threads($b->userId)[0]['thread_id'], 'Why?'));

        $treaty = $this->game->diplomacy->propose($b->id, $c->id, 'peace');
        $this->game->diplomacy->decline($c->id, $treaty);
        $this->assertSame('Cydria turned down your Peace.', $notices($b)[1]);
        $treaty = $this->game->diplomacy->propose($b->id, $c->id, 'peace');
        $this->game->diplomacy->accept($c->id, $treaty);
        $this->assertSame('Cydria accepted your Peace; it is now in force.', $notices($b)[2]);
        $this->assertSame(2, count($notices($c)), 'both offers reached Cydria');

        $this->game->diplomacy->sendAid($b->id, $c->id, ['gold' => 100], []);
        $this->assertSame('Benria sent you aid: 100 Gold.', $notices($c)[2]);

        $alliance = $this->game->alliances->create($a->id, 'North', 'NO');
        $this->game->alliances->invite($a->id, $b->id);
        $this->assertSame('Annria invites you to join the alliance North. Answer on the Diplomacy page.', $notices($b)[3]);
        $this->game->alliances->decline($b->id, $alliance);
        $this->assertSame(['Benria turned down your invitation to join North.'], $notices($a));
        $this->refusal('no_invite', fn() => $this->game->alliances->decline($b->id, $alliance));
        $this->game->alliances->invite($a->id, $c->id);
        $this->game->alliances->join($c->id, $alliance);
        $this->game->alliances->leave($a->id);
        $this->assertSame('Annria is no longer in your alliance North.', $notices($c)[4]);
    }

    public function testMessagesHaveAnHourlyLimit(): void
    {
        $this->play();
        $ann = $this->game->players->register('ann', 'ann@example.test', 'password-123');
        $ben = $this->game->players->register('ben', 'ben@example.test', 'password-123');
        $m = new Messages($this->db(), $this->clock, 2);
        $m->send($ann, $ben, 'One', 'x');
        $m->send($ann, $ben, 'Two', 'x');
        $this->refusal('message_limit', fn() => $m->send($ann, $ben, 'Three', 'x'));
        $this->clock->set(self::T0 + 3601);
        $m->send($ann, $ben, 'Three', 'x');
    }
}
