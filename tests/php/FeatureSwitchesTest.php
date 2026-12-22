<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The switches for alliances (`diplomacy.alliances`), aid (`diplomacy.aid`) and messages between players
 * (`messages.players`), docs/ENGINE_PLAN.md 0.4.0 part 6, on the `test` ruleset with each one turned off by a config
 * change (the ruleset file itself keeps all three on, since many tests use them). Each switch: the services refuse with
 * their own error, so do the API's actions, `GET /api/v1/me` leaves the part out, what is not between players stays, and
 * the same game with the switch on keeps doing what it did. A second game on the same database stands for a ruleset
 * that was changed after a round began.
 */
final class FeatureSwitchesTest extends DbTestCase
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

    /**
     * The test ruleset's config with the three switches set.
     * @return array<string,mixed>
     */
    private static function switches(bool $alliances = true, bool $aid = true, bool $messages = true): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        return ['diplomacy' => ['alliances' => $alliances, 'aid' => $aid] + $c['diplomacy'], 'messages' => ['players' => $messages]];
    }

    /** @param array<string,mixed> $changes a game on this database */
    private function build(array $changes): Game
    {
        return new Game($this->db(), new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', $changes)),
            static::$config, $this->clock, $this->dice);
    }

    /** @param array<string,mixed> $changes */
    private function play(array $changes = []): void
    {
        $this->game = $this->build($changes);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** Run an API action as the player. @param array<string,mixed> $params */
    private function api(Game $game, string $action, int $userId, array $params = []): mixed
    {
        return ($game->apiActions()[$action]['run'])($userId, $params);
    }

    // ------------------------------------------------------------------ the defaults

    public function testAllThreeAreOnUnlessTheRulesetSaysOtherwise(): void
    {
        $rules = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        $this->assertSame([true, true, true], [$rules->diplomacy()['alliances'], $rules->diplomacy()['aid'], $rules->messages()['players']]);
        $this->play();
        $this->assertSame([true, true, true], [$this->game->alliances->enabled(), $this->game->diplomacy->aidOn(),
            $this->game->messages->playersAllowed()]);
        $this->assertSame([], array_values(array_diff($this->game->actionsOff(), EmpireApi::NATION_ACTIONS, EmpireApi::RELATION_ACTIONS, EmpireApi::GROUP_ACTIONS)), 'the nations actions are off while the ruleset has no nations');
        $off = new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', self::switches(false, false, false)));
        $this->assertSame([false, false, false], [$off->diplomacy()['alliances'], $off->diplomacy()['aid'], $off->messages()['players']]);
        $this->assertSame(3, $off->diplomacy()['alliance_size'], 'the other diplomacy settings stay');
    }

    // ------------------------------------------------------------------ alliances

    public function testWithAlliancesOffEveryAllianceActionIsRefused(): void
    {
        $this->play(self::switches(alliances: false));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $al = $this->game->alliances;

        $this->assertFalse($al->enabled());
        $this->refusal('alliances_off', fn() => $al->create($a->id, 'Iron Pact', 'IRON'));
        $this->refusal('alliances_off', fn() => $al->invite($a->id, $b->id));
        $this->refusal('alliances_off', fn() => $al->join($b->id, 1));
        $this->refusal('alliances_off', fn() => $al->decline($b->id, 1));
        $this->refusal('alliances_off', fn() => $al->leave($a->id));
        $this->refusal('alliances_off', fn() => $al->remove($a->id, $b->id));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM alliances'), 'nothing was made');
        $this->assertSame([null, [], [], [], false], [$al->of($a->id), $al->invitations($a->id), $al->invited(1), $al->rankings($this->round),
            $al->together($a->id, $b->id)]);

        // the API: the same refusals, and `me` has no alliance
        $user = $a->userId;
        $this->assertSame(EmpireApi::ALLIANCE_ACTIONS, array_values(array_intersect(EmpireApi::ALLIANCE_ACTIONS, $this->game->actionsOff())));
        foreach ([['create_alliance', ['name' => 'Iron Pact', 'tag' => 'IRON']], ['invite', ['empire' => $b->id]],
            ['join_alliance', ['alliance' => 1]], ['decline_invite', ['alliance' => 1]], ['leave_alliance', []],
            ['remove_member', ['empire' => $b->id]]] as [$action, $params]) {
            $this->assertTrue(isset($this->game->apiActions()[$action]), "$action is still an API action");
            $this->refusal('alliances_off', fn() => $this->api($this->game, $action, $user, $params));
        }
        $me = $this->game->apiState($user);
        $this->assertFalse(array_key_exists('alliance', $me), 'me leaves the alliance out');
        $this->assertTrue(array_key_exists('treaties', $me) && array_key_exists('deals', $me), 'the rest of it stays');
    }

    public function testWithAlliancesOnMeShowsTheAllianceAndTheActionsWork(): void
    {
        $this->play(self::switches());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->assertNull($this->game->apiState($a->userId)['alliance'], 'null without one, but there');
        $id = $this->api($this->game, 'create_alliance', $a->userId, ['name' => 'Iron Pact', 'tag' => 'IRON'])['alliance_id'];
        $this->assertSame('IRON', $this->game->apiState($a->userId)['alliance']['tag']);
        $this->api($this->game, 'invite', $a->userId, ['empire' => $b->id]);
        $this->api($this->game, 'join_alliance', $b->userId, ['alliance' => $id]);
        $this->assertTrue($this->game->alliances->together($a->id, $b->id));
        $this->assertSame([], array_values(array_diff($this->game->actionsOff(), EmpireApi::NATION_ACTIONS, EmpireApi::RELATION_ACTIONS, EmpireApi::GROUP_ACTIONS)));
    }

    public function testAnAllianceFromBeforeTheSwitchIsHiddenNotUsed(): void
    {
        $this->play(self::switches());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $on = $this->game;
        $id = $on->alliances->create($a->id, 'Iron Pact', 'IRON');
        $on->alliances->invite($a->id, $b->id);
        $on->alliances->join($b->id, $id);
        $this->refusal('allied', fn() => $on->diplomacy->declareWar($a->id, $b->id));
        $this->refusal('allied', fn() => $on->diplomacy->checkHostile($on->store->load($a->id), $on->store->load($b->id), false));
        $this->assertTrue(in_array('alliance', array_column($on->hallOfFame($this->db(), $this->round), 'category'), true), 'the Hall of Fame has the alliance');
        $this->assertSame('IRON', $on->finalStandings($this->db(), $this->round)[0]['details']['alliance']);

        // the same round on a ruleset that has alliances off: they count for nothing
        $off = $this->build(self::switches(alliances: false));
        $this->assertSame([null, false, []], [$off->alliances->of($a->id), $off->alliances->together($a->id, $b->id), $off->alliances->rankings($this->round)]);
        $this->assertFalse($off->diplomacy->checkHostile($off->store->load($a->id), $off->store->load($b->id), false), 'no longer allies: not at war, but free to turn on each other');
        $war = $off->diplomacy->declareWar($a->id, $b->id);
        $this->assertTrue($war > 0, 'war between former allies');
        $fame = $off->hallOfFame($this->db(), $this->round);
        $this->assertFalse(in_array('alliance', array_column($fame, 'category'), true), 'no alliance category');
        $this->assertTrue(in_array('empire', array_column($fame, 'category'), true), 'the empires are still ranked');
        foreach ($off->finalStandings($this->db(), $this->round) as $row) {
            $this->assertFalse(array_key_exists('alliance', $row['details']), 'no alliance tag in the standings');
            $this->assertTrue(isset($row['details']['land'], $row['details']['race']), 'the rest of the details stay');
        }
        $this->assertFalse(array_key_exists('alliance', $off->apiState($a->userId)));
        // the alliance is still in the tables, hidden: with the switch back on, it is back
        $this->assertSame('IRON', $this->build(self::switches())->alliances->of($a->id)['tag']);
    }

    public function testAFallenEmpireOfAnAllianceFreeGameLeavesCleanly(): void
    {
        $this->play(self::switches(alliances: false));
        $a = $this->newEmpire('alice');
        $this->game->defeat->fall($this->game->store->load($a->id), Empire::DEAD, 'test');
        $this->assertSame(Empire::DEAD, $this->game->store->load($a->id)?->status);
    }

    // ------------------------------------------------------------------ aid

    public function testWithAidOffSendingAidIsRefusedEvenToAPartner(): void
    {
        $this->play(self::switches(aid: false));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;
        $this->assertFalse($d->aidOn());
        $d->accept($b->id, $d->propose($a->id, $b->id, 'peace'));
        $this->assertSame('peace', $d->treatyBetween($a->id, $b->id), 'treaties still work: the peace treaty has an aid term, ignored');
        $gold = $this->game->store->load($a->id)->state->resources['gold'];
        $turns = $this->game->store->load($a->id)->turns;

        $this->refusal('aid_off', fn() => $d->sendAid($a->id, $b->id, ['gold' => 100], []));
        $this->refusal('aid_off', fn() => $d->sendAid($a->id, $b->id, [], []), 'before anything else is checked');
        $this->assertSame([$gold, $turns], [$this->game->store->load($a->id)->state->resources['gold'], $this->game->store->load($a->id)->turns]);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM aid_log'));
        $this->assertSame(EmpireApi::AID_ACTIONS, array_values(array_intersect(EmpireApi::AID_ACTIONS, $this->game->actionsOff())));
        $this->assertTrue(isset($this->game->apiActions()['send_aid']));
        $this->refusal('aid_off', fn() => $this->api($this->game, 'send_aid', $a->userId, ['target' => $b->id, 'resources' => ['gold' => 100]]));
        $this->assertTrue(array_key_exists('alliance', $this->game->apiState($a->userId)), 'the other switches are not touched');
    }

    public function testWithAidOnAPartnerReceivesIt(): void
    {
        $this->play(self::switches());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->game->diplomacy;
        $d->accept($b->id, $d->propose($a->id, $b->id, 'peace'));
        $this->api($this->game, 'send_aid', $a->userId, ['target' => $b->id, 'resources' => ['gold' => 100]]);
        $this->assertSame(1100, $this->game->store->load($b->id)->state->resources['gold']);
    }

    // ------------------------------------------------------------------ messages

    public function testWithMessagesOffPlayersCannotWriteButTheGameStillMails(): void
    {
        $this->play(self::switches());
        $ann = $this->newEmpire('ann');
        $ben = $this->newEmpire('ben');
        // a conversation from before the switch
        $thread = $this->game->messages->send($ann->userId, $ben->userId, 'Terms', 'Peace for gold?');

        $off = $this->build(self::switches(messages: false));
        $m = $off->messages;
        $this->assertFalse($m->playersAllowed());
        $this->refusal('messages_off', fn() => $m->send($ben->userId, $ann->userId, 'Hi', 'Hello'));
        $this->refusal('messages_off', fn() => $m->reply($ben->userId, $thread, 'Yes'));
        $this->refusal('messages_off', fn() => $m->send($ben->userId, 999999, '', ''), 'refused before the message is looked at');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM messages'), 'nothing was added');

        // what is not between players stays: the inbox, the unread count, reading, deleting, and the game's own mail
        $this->assertSame(1, $m->unread($ben->userId));
        $off->diplomacy->propose($ann->id, $ben->id, 'peace');    // posts "treaty_offered" to Ben: a notice
        $m->notify($ben->userId, 'The harvest is in.');
        $this->assertSame(3, $m->unread($ben->userId), 'the two notices are counted');
        $this->assertSame(2, count($m->threads($ben->userId)));
        $this->assertSame(['Terms'], array_values(array_filter(array_column($m->inbox($ben->userId), 'subject'), static fn(string $s): bool => $s !== '')));
        $this->assertSame('Peace for gold?', $m->thread($ben->userId, $thread)['messages'][0]['body']);
        $this->assertSame(2, $m->unread($ben->userId), 'reading marks it read as before: the two notices are left');
        $m->deleteThread($ben->userId, $thread);
        $this->assertSame(1, count($m->threads($ben->userId)));

        // the API
        $this->assertSame(EmpireApi::WRITE_ACTIONS, array_values(array_intersect(EmpireApi::WRITE_ACTIONS, $off->actionsOff())));
        $this->refusal('messages_off', fn() => $this->api($off, 'send_message', $ben->userId, ['to' => $ann->userId, 'subject' => 'Hi', 'body' => 'Hello']));
        $this->refusal('messages_off', fn() => $this->api($off, 'reply_message', $ben->userId, ['thread' => $thread, 'body' => 'Yes']));
        $this->assertTrue(isset($this->api($off, 'inbox', $ben->userId)['inbox']));
        $this->assertSame(2, $off->apiState($ben->userId)['unread_messages']);
        $this->assertSame(1, count($this->api($off, 'threads', $ben->userId)['threads']));
        $this->assertTrue(array_key_exists('alliance', $off->apiState($ben->userId)), 'the other switches are not touched');

        // the same game with the switch on writes as before
        $on = $this->build(self::switches());
        $this->assertTrue($on->messages->send($ben->userId, $ann->userId, 'Hi', 'Hello') > 0);
    }

    public function testThePlayersOwnSwitchAcrossFamiliesIsSetOnTheCoreMessages(): void
    {
        // Core\Messages is family-neutral: it only knows allowPlayers(); a game built without the call allows players
        $m = new \RealmForge\Core\Messages($this->db(), $this->clock);
        $this->assertTrue($m->playersAllowed());
        $m->allowPlayers(false);
        $this->assertFalse($m->playersAllowed());
        $this->refusal('messages_off', fn() => $m->send(1, 2, 'Hi', 'Hello'));
        $this->refusal('messages_off', fn() => $m->reply(1, 1, 'Hello'));
        $m->allowPlayers(true);
        $this->assertTrue($m->playersAllowed());
    }
}
