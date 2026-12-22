<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\GameSchedule;
use RealmForge\Core\Random;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\GroupAttackService;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Group attacks (#229): allies pool their armies in one attack. On the `test` ruleset (tests/rulesets/test.php) with `combat.group` on,
 * against a real database, with dice that give known numbers (FixedRandom: 1.0).
 *
 * A new human empire has 10 soldiers (attack 2, defence 1), 50 plains and 10 hills, and is protected for its first 20 turns; the
 * tests lift that by marking 20 turns used. Ten soldiers raiding ten soldiers fight 60 against 27: the defender loses 3 soldiers
 * and the raid takes 10% of its land (5 plains, 1 hill), the attacker losing none. A raid costs 2 turns. Alliances hold up to 3.
 *
 * The default group settings of these tests: on, a window of 60 minutes, two or more to launch, up to 3 members, alliance mates only,
 * each member getting 100% of its proportion (so a pooled attack can be compared to a single one).
 */
final class GroupAttackTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const MINUTE = 60;

    private Clock $clock;
    private FixedRandom $dice;
    private NamingDice $naming;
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
        $this->dice = new FixedRandom();
        $this->made = 0;
    }

    /** Start over inside one test: no round, no players, the clock back at the start. */
    private function fresh(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->clock->set(self::T0);
        $this->dice = new FixedRandom();
        $this->made = 0;
    }

    /**
     * @param ?array<string,mixed> $group changes to the group settings; null for a game that has none
     * @param array<string,mixed> $diplomacy changes to the diplomacy settings
     * @param array<string,mixed> $combat changes to the combat settings
     * @param array<string,mixed> $changes changes to the ruleset
     */
    private function play(?array $group = [], array $diplomacy = [], array $combat = [], array $changes = [], ?ConfigRuleset $ruleset = null): void
    {
        $this->game = new Game($this->db(), $ruleset ?? new ConfigRuleset(self::config($group, $diplomacy, $combat, $changes)), static::$config, $this->clock, $this->naming = new NamingDice($this->dice));
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    /** @return array<string,mixed> */
    private static function config(?array $group = [], array $diplomacy = [], array $combat = [], array $changes = []): array
    {
        $base = require __DIR__ . '/../rulesets/test.php';
        $combat += $base['combat'];
        if ($group !== null) {
            $combat['group'] = $group + ['enabled' => true, 'window_minutes' => 60, 'min_members' => 2, 'max_members' => 3, 'share' => 1.0];
        }
        return ['combat' => $combat, 'diplomacy' => $diplomacy + $base['diplomacy']] + $changes + $base;
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->reload($e);
    }

    private function reload(Empire|int $e): Empire
    {
        return $this->game->store->load(is_int($e) ? $e : $e->id) ?? throw new \LogicException('gone');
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

    /** An alliance of the first as its leader and the rest as members. @param list<Empire> $members */
    private function alliance(array $members, string $name = 'Iron Pact', string $tag = 'IRON'): int
    {
        $al = $this->game->alliances;
        $id = $al->create($members[0]->id, $name, $tag);
        foreach (array_slice($members, 1) as $m) {
            $al->invite($members[0]->id, $m->id);
            $al->join($m->id, $id);
        }
        return $id;
    }

    /** @param array<string,mixed> $with fields of the state to set */
    private function set(Empire $e, array $with): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($with): void {
            $x->state = $x->state->with($with);
        });
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return list<string> the empire's own news events about group attacks and being attacked, oldest first */
    private function events(Empire $e): array
    {
        return array_values(array_filter(array_reverse(array_column($this->game->news->forSubject($this->round, $e->id, 200), 'event')),
            static fn(string $ev): bool => str_starts_with($ev, 'group_') || in_array($ev, ['attacked', 'attack_held', 'attack_destroyed'], true)));
    }

    private function soldiers(Empire|int $e): int
    {
        return $this->reload($e)->state->units['soldier'] ?? 0;
    }

    private function plains(Empire|int $e): int
    {
        return $this->reload($e)->state->land['plains'] ?? 0;
    }

    private function minutes(int $n): void
    {
        $this->clock->advance($n * self::MINUTE);
    }

    private function status(int $groupId): string
    {
        return (string)$this->db()->fetchValue('SELECT status FROM group_attacks WHERE group_id = :g', ['g' => $groupId]);
    }

    /** @return list<int> the empires in the group */
    private function members(int $groupId): array
    {
        return array_map('intval', array_column($this->db()->fetchAll('SELECT empire_id FROM group_attack_members WHERE group_id = :g ORDER BY empire_id',
            ['g' => $groupId]), 'empire_id'));
    }

    /** Run an API action as the player. @param array<string,mixed> $params */
    private function api(string $action, int $userId, array $params = []): mixed
    {
        return ($this->game->apiActions()[$action]['run'])($userId, $params);
    }

    /** Alice, Bob and Carol in an alliance, Dave outside it. @return array{0:Empire,1:Empire,2:Empire,3:Empire} */
    private function band(): array
    {
        [$a, $b, $c, $d] = $this->empires(4);
        $this->alliance([$a, $b, $c]);
        return [$a, $b, $c, $d];
    }

    // ------------------------------------------------------------------ off by default

    public function testItIsOffUnlessTheRulesetTurnsItOn(): void
    {
        $this->play(null);
        $this->assertFalse($this->game->groups->enabled());
        $this->assertSame(['enabled' => false, 'types' => null, 'window_minutes' => 60, 'min_members' => 2, 'max_members' => null, 'partners' => false,
            'nations' => false, 'nation_target' => 'strongest', 'share' => 0.8, 'turns' => null, 'launch_early' => true, 'cancel' => true],
            $this->game->ruleset->groupAttacks());
        [$a, $b, $c, $d] = $this->band();
        $this->refusal('group_off', fn() => $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id));
        $this->refusal('group_off', fn() => $this->game->groups->join($b->id, 1, ['soldier' => 5]));
        $this->assertSame(EmpireApi::GROUP_ACTIONS, array_values(array_intersect(EmpireApi::GROUP_ACTIONS, $this->game->actionsOff())));
        $this->assertSame(null, $this->game->apiState($a->userId)['group_attacks']);
        $tasks = GameSchedule::build($this->db(), static::$config, $this->game)->taskNames();
        $this->assertFalse(in_array('group_attacks', $tasks, true));
        // an attack of one's own goes as it always did
        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertTrue($report !== null && $report['won']);
        $this->assertSame(55, $this->plains($a));
        $this->assertSame(0, $this->game->groups->run());
    }

    public function testItNeedsAlliancesAndAnAttackThatGoesAtOnce(): void
    {
        // the schema refuses both, so a loaded ruleset never has them
        $this->assertThrows(\RealmForge\Rulesets\InvalidRulesetException::class,
            fn() => new ConfigRuleset(self::config(['enabled' => true], ['alliances' => false])), 'no alliances, nobody to pool with');
        $this->assertThrows(\RealmForge\Rulesets\InvalidRulesetException::class,
            fn() => new ConfigRuleset(self::config(['types' => ['raid']], [], [], ['attack_types' => ['raid' => ['attackers' => 'all', 'defenders' => 'all',
                'takes' => 'land', 'share' => 0.1, 'travel_minutes' => 30]]])), 'a type that travels is not fought at once');
        $this->play([]);
        $this->assertTrue($this->game->groups->enabled());
        $this->assertSame(['raid', 'volley'], $this->game->groups->types());
        $this->assertTrue(in_array('group_attacks', GameSchedule::build($this->db(), static::$config, $this->game)->taskNames(), true));
        $this->assertSame([], array_values(array_intersect(EmpireApi::GROUP_ACTIONS, $this->game->actionsOff())));
    }

    public function testThePeacefulAndNoAlliancesModifiersTurnGroupAttacksOffWithTheirParts(): void
    {
        $config = self::config(['types' => ['raid']]);
        foreach (['peaceful', 'no_alliances'] as $key) {
            $applied = \RealmForge\Rulesets\RoundModifiers::apply($config, [$key]);
            $this->assertFalse(isset($applied['combat']['group']), "$key takes the section away, so the schema still passes");
            $this->assertSame([], (new \RealmForge\Rulesets\RulesetSchema())->validate($applied));
            $this->assertFalse((new ConfigRuleset($applied))->groupAttacks()['enabled']);
        }
        $slow = \RealmForge\Rulesets\RoundModifiers::apply($config, ['slow']);
        $this->assertTrue((new ConfigRuleset($slow))->groupAttacks()['enabled'], 'other modifiers leave group attacks on');
    }

    // ------------------------------------------------------------------ opening, joining, leaving, cancelling

    public function testOpeningHoldsTheUnitsAndChargesTheTurns(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $turns = $a->turns;
        $charged = null;
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id, null, $charged);
        $this->assertSame(2, $charged, 'a raid costs 2 turns');
        $this->assertSame($turns - 2, $this->reload($a)->turns);
        $this->assertSame(4, $this->soldiers($a), 'the committed units left home');
        $this->assertSame([$a->id], $this->members($id));
        $this->assertSame('open', $this->status($id));
        $this->assertSame(self::T0 + 3600, (int)$this->db()->fetchValue('SELECT launch_at FROM group_attacks WHERE group_id = :g', ['g' => $id]));
        $this->assertSame(['group_opened'], $this->events($b), 'its allies are told');
        $this->assertSame(['group_opened'], $this->events($c));
        $this->assertSame([], $this->events($d));
        // one group at a time, and the same checks as any attack
        $this->refusal('group_in', fn() => $this->game->groups->open($a->id, 'raid', ['soldier' => 2], $d->id));
        $this->refusal('too_few', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 11], $d->id));
        $this->refusal('self_target', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 2], $b->id));
        $this->refusal('allied', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 2], $c->id));
        $this->refusal('no_units', fn() => $this->game->groups->open($b->id, 'raid', [], $d->id));
        $this->refusal('group_type', fn() => $this->game->groups->open($b->id, 'jab', ['soldier' => 2], $d->id));
        $this->refusal('bad_param', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 2], null, null));
        $this->refusal('bad_param', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 2], $d->id, 7));
        $this->refusal('group_no_nations', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 2], null, 99));
        $this->assertSame(10, $this->soldiers($b), 'a refusal costs nothing');
    }

    public function testOnlyAlliesJoinAndAnEmpireIsInOneGroupAtATime(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        [$e] = $this->empires(1);
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->refusal('group_not_yours', fn() => $this->game->groups->join($e->id, $id, ['soldier' => 5]));
        $this->refusal('no_alliance', fn() => $this->game->groups->open($e->id, 'raid', ['soldier' => 5], $d->id));
        $this->refusal('no_group', fn() => $this->game->groups->join($b->id, $id + 50, ['soldier' => 5]));
        $this->game->groups->open($b->id, 'raid', ['soldier' => 1], $d->id);
        $this->refusal('group_in', fn() => $this->game->groups->join($b->id, $id, ['soldier' => 1]), 'one group at a time');
    }

    public function testJoiningChargesTurnsHoldsUnitsAndCannotCommitThemTwice(): void
    {
        $this->play(['turns' => 1]);
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $turns = $b->turns;
        $charged = null;
        $this->game->groups->join($b->id, $id, ['soldier' => 7], $charged);
        $this->assertSame(1, $charged, 'combat.group.turns sets what joining costs');
        $this->assertSame($turns - 1, $this->reload($b)->turns);
        $this->assertSame(3, $this->soldiers($b));
        $this->assertSame([$a->id, $b->id], $this->members($id));
        $this->assertSame(['group_joined'], array_values(array_diff($this->events($a), ['group_opened'])), 'the opener is told');
        // the units are away: they cannot be sent again, nor committed to another group, nor joined twice
        $this->refusal('too_few', fn() => $this->game->combat->attack($b->id, $d->id, 'raid', ['soldier' => 4]));
        $this->refusal('group_in', fn() => $this->game->groups->join($b->id, $id, ['soldier' => 1]));
        $this->refusal('group_in', fn() => $this->game->groups->open($b->id, 'raid', ['soldier' => 1], $d->id));
        $this->refusal('too_few', fn() => $this->game->groups->join($c->id, $id, ['soldier' => 11]));
        $this->assertSame(10, $this->soldiers($c), 'a refused join costs nothing and holds nothing');
        $this->assertSame($turns - 1, $this->reload($b)->turns);
        // the attack type's own cost without the setting
        $this->fresh();
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $turns = $b->turns;
        $this->game->groups->join($b->id, $id, ['soldier' => 1]);
        $this->assertSame($turns - 2, $this->reload($b)->turns);
    }

    public function testTheGroupTakesAtMostMaxMembersAndNoOneAfterTheWindow(): void
    {
        $this->play(['max_members' => 2]);
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $this->refusal('group_full', fn() => $this->game->groups->join($c->id, $id, ['soldier' => 5]));
        $this->fresh();
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->minutes(61);
        $this->refusal('group_closed', fn() => $this->game->groups->join($b->id, $id, ['soldier' => 5]));
    }

    public function testLeavingBringsTheUnitsHomeButTheOpenerCancelsInstead(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 4], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 6]);
        $turns = $this->reload($b)->turns;
        $this->refusal('group_not_in', fn() => $this->game->groups->leave($c->id, $id));
        $this->refusal('group_opener', fn() => $this->game->groups->leave($a->id, $id));
        $this->game->groups->leave($b->id, $id);
        $this->assertSame(10, $this->soldiers($b), 'the units are home');
        $this->assertSame($turns, $this->reload($b)->turns, 'the turns are not given back');
        $this->assertSame([$a->id], $this->members($id));
        $this->assertTrue(in_array('group_left', $this->events($a), true));
        $this->game->groups->join($b->id, $id, ['soldier' => 2]);   // free to join again
        $this->refusal('group_not_opener', fn() => $this->game->groups->cancel($b->id, $id));
        $this->game->groups->cancel($a->id, $id);
        $this->assertSame('cancelled', $this->status($id));
        $this->assertSame([], $this->members($id));
        $this->assertSame([10, 10], [$this->soldiers($a), $this->soldiers($b)], 'everyone has their units back');
        $this->assertTrue(in_array('group_cancelled', $this->events($b), true));
        $this->refusal('no_group', fn() => $this->game->groups->join($c->id, $id, ['soldier' => 1]));
        $this->assertSame(0, $this->game->groups->run(), 'nothing left to settle');
    }

    public function testTheTaskClearsAGroupWhoseRoundIsGone(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 4], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 6]);
        // what a missed foreign-key cascade leaves behind: the group and its members, pointing at a round that is gone
        $this->db()->execute('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->db()->execute('UPDATE group_attacks SET round_id = round_id + 100000 WHERE group_id = :g', ['g' => $id]);
        } finally {
            $this->db()->execute('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->assertSame(0, $this->game->groups->run(), 'nothing to settle: it is simply gone');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM group_attacks WHERE group_id = :g', ['g' => $id])['n']);
        $this->assertSame([], $this->members($id));
    }

    public function testTheOpenerMayNotCancelWhereTheRulesetSaysSo(): void
    {
        $this->play(['cancel' => false]);
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 4], $d->id);
        $this->refusal('group_no_cancel', fn() => $this->game->groups->cancel($a->id, $id));
        $this->assertSame('open', $this->status($id));
    }

    // ------------------------------------------------------------------ launching

    public function testTheTaskLaunchesAtTheEndOfTheWindowAndNotBefore(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->minutes(59);
        $this->assertSame(0, $this->game->groups->run(), 'the window is still open');
        $this->assertSame('open', $this->status($id));
        $this->minutes(1);
        $this->assertSame(1, $this->game->groups->run());
        $this->assertSame('resolved', $this->status($id));
        $this->assertSame([], $this->members($id));
        $this->assertSame(0, $this->game->groups->run(), 'resolved once');
        // pooled: 10 soldiers against 10: the defender lost 3, the attackers none, and the raid took 5 plains between them
        $this->assertSame(7, $this->soldiers($d));
        $this->assertSame(45, $this->plains($d));
        $this->assertSame([10, 10], [$this->soldiers($a), $this->soldiers($b)], 'nobody lost a soldier and the units are home');
        $this->assertSame(5, $this->plains($a) + $this->plains($b) - 100);
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks WHERE group_id = :g AND resolved_at IS NOT NULL', ['g' => $id]),
            'a row for each member');
        // news: each member and the defender
        $this->assertTrue(in_array('group_result', $this->events($a), true) && in_array('group_result', $this->events($b), true));
        $this->assertFalse(in_array('group_result', $this->events($c), true), 'Carol did not join');
        $this->assertTrue(in_array('attacked', $this->events($d), true));
        $feed = array_column($this->game->news->feed($this->round, 50), 'event');
        $this->assertSame(1, count(array_keys($feed, 'battle', true)), 'one battle in the public news');
        // each member's own report
        $reports = $this->game->reports($this->reload($b));
        $this->assertSame(['soldier' => 4], $reports[0]['report']['sent']);
        $this->assertSame($id, $reports[0]['report']['group']['group_id']);
        $this->assertSame(['Aliceria', 'Bobria'], $reports[0]['report']['group']['members']);
        $this->assertSame(['soldier' => 10], $reports[0]['report']['group']['pooled']);
    }

    public function testTooFewAtTheEndCallsItOffAndEveryoneKeepsTheirUnits(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id);
        $this->minutes(61);
        $this->assertSame(1, $this->game->groups->run());
        $this->assertSame('cancelled', $this->status($id));
        $this->assertSame(10, $this->soldiers($a));
        $this->assertSame(10, $this->soldiers($d));
        $this->assertTrue(in_array('group_failed', $this->events($a), true));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks'));
    }

    public function testTheOpenerLaunchesEarlyOnceEnoughHaveJoined(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id);
        $this->refusal('group_too_few', fn() => $this->game->groups->launch($a->id, $id));
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->refusal('group_not_opener', fn() => $this->game->groups->launch($b->id, $id));
        $report = $this->game->groups->launch($a->id, $id);
        $this->assertTrue($report !== null && $report['won']);
        $this->assertSame(['soldier' => 6], $report['sent'], 'the opener gets its own report');
        $this->assertSame('resolved', $this->status($id));
        $this->assertSame(7, $this->soldiers($d));
        $this->fresh();
        $this->play(['launch_early' => false]);
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->refusal('group_no_early', fn() => $this->game->groups->launch($a->id, $id));
    }

    public function testThePooledFightIsTheFightOfASingleAttackOfThePooledUnits(): void
    {
        $this->play(['share' => 1.0]);
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->game->groups->launch($a->id, $id);
        $group = $this->reload($d)->state;
        $takenByGroup = ($this->plains($a) - 50) + ($this->plains($b) - 50);
        $hills = ($this->reload($a)->state->land['hills'] ?? 0) + ($this->reload($b)->state->land['hills'] ?? 0) - 20;

        $this->fresh();
        $this->play(['share' => 1.0]);
        [$a, $b, $c, $d] = $this->band();
        $report = $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $single = $this->reload($d)->state;
        $this->assertSame($single->units, $group->units, 'the defender lost the same soldiers');
        $this->assertSame($single->land, $group->land, 'and the same land');
        $this->assertSame(5, $takenByGroup, 'what the group took in plains is what the lone attacker took: ' . json_encode($report['gains']));
        $this->assertSame($this->plains($a) - 50, $takenByGroup);
        $this->assertTrue($hills >= 0 && $hills <= 1, 'the hill is shared out whole, or lost to rounding');
    }

    public function testTheSpoilsAreSplitByStrengthTimesTheShareFactor(): void
    {
        $this->play(['share' => 0.5]);
        [$a, $b, $c, $d] = $this->band();
        $this->set($d, ['land' => ['plains' => 200, 'hills' => 10]]);   // a raid takes 20 plains and a hill
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 8], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 2]);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame(180, $this->plains($d), 'the defender loses all 20');
        $this->assertSame(8, $this->plains($a) - 50, 'Alice has 80% of the strength and half of its share: 20 x 0.8 x 0.5');
        $this->assertSame(2, $this->plains($b) - 50, 'Bob has 20%: 20 x 0.2 x 0.5');
        $report = $this->game->reports($this->reload($a))[0]['report'];
        $this->assertSame(8, $report['gains']['plains']);
        $this->assertSame(0.5, $report['group']['share']);
    }

    public function testLossesAreSharedOutPerUnitTypeByWhatEachCommitted(): void
    {
        $this->play(['share' => 1.0]);
        [$a, $b, $c, $d] = $this->band();
        $this->set($d, ['units' => ['soldier' => 60]]);   // a strong defender: the attackers lose soldiers
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 7], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 3]);
        $this->minutes(60);
        $this->game->groups->run();
        $row = (array)json_decode((string)$this->db()->fetchValue('SELECT result FROM attacks WHERE attacker_id = :a', ['a' => $a->id]), true);
        $total = $row['group']['pooled_losses']['soldier'] ?? 0;
        $lostA = 10 - $this->soldiers($a);
        $lostB = 10 - $this->soldiers($b);
        $this->assertTrue($total > 0, 'the strong defender killed some');
        $this->assertSame($total, $lostA + $lostB, 'the shares add up to what the pool lost');
        $this->assertTrue($lostA >= $lostB && $lostA <= 7 && $lostB <= 3, "the bigger commitment lost more: $lostA and $lostB");
        $this->assertSame($lostA, (int)(json_decode((string)$this->db()->fetchValue('SELECT result FROM attacks WHERE attacker_id = :a', ['a' => $a->id]), true)['attacker_losses']['soldier'] ?? 0));
    }

    public function testSpreadSharesALossByWhatEachHasAndNeverMoreThanThat(): void
    {
        $this->assertSame([1 => ['soldier' => 1], 2 => ['soldier' => 1], 3 => ['soldier' => 1]],
            GroupAttackService::spread(['soldier' => 3], [1 => ['soldier' => 5], 2 => ['soldier' => 5], 3 => ['soldier' => 5]]));
        $this->assertSame([1 => ['soldier' => 1], 2 => []], GroupAttackService::spread(['soldier' => 1], [1 => ['soldier' => 3], 2 => ['soldier' => 1]]));
        $this->assertSame([1 => ['soldier' => 3], 2 => ['soldier' => 1]], GroupAttackService::spread(['soldier' => 4], [1 => ['soldier' => 3], 2 => ['soldier' => 1]]));
        $this->assertSame([1 => ['soldier' => 3], 2 => ['soldier' => 1]], GroupAttackService::spread(['soldier' => 9], [1 => ['soldier' => 3], 2 => ['soldier' => 1]]));
        $this->assertSame([1 => ['archer' => 2], 2 => ['soldier' => 1]],
            GroupAttackService::spread(['archer' => 2, 'soldier' => 1], [1 => ['archer' => 2], 2 => ['soldier' => 4]]));
        $total = 0;
        foreach (GroupAttackService::spread(['soldier' => 7], [1 => ['soldier' => 4], 2 => ['soldier' => 4], 3 => ['soldier' => 3], 4 => ['soldier' => 9]]) as $lost) {
            $total += $lost['soldier'] ?? 0;
        }
        $this->assertSame(7, $total);
    }

    // ------------------------------------------------------------------ the checks, again at launch

    public function testAMemberWhoMayNoLongerFightDropsOutWithItsUnitsAndThePoolFightsOn(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->game->groups->join($c->id, $id, ['soldier' => 3]);
        // Bob makes peace with the target after joining
        $treaty = $this->game->diplomacy->propose($b->id, $d->id, 'peace');
        $this->game->diplomacy->accept($d->id, $treaty);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('resolved', $this->status($id));
        $this->assertSame(10, $this->soldiers($b), 'Bob has his units back');
        $this->assertTrue(in_array('group_dropped', $this->events($b), true));
        $this->assertFalse(in_array('group_result', $this->events($b), true));
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks WHERE attacker_id = :b', ['b' => $b->id]) + 1, 'no row for Bob');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks WHERE group_id = :g', ['g' => $id]), 'Alice and Carol fought');
        $this->assertSame(4, $this->plains($a) + $this->plains($c) - 100, 'they split the 5 plains of the raid by 5 and 3 of 8, each share rounded down: 3 and 1');
    }

    public function testAMemberUnderProtectionDropsOutAndTooFewLeftCallsItOff(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->db()->execute('UPDATE empires SET turns_used = 0 WHERE empire_id = :e', ['e' => $b->id]);   // Bob is protected again
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('cancelled', $this->status($id), 'one fighter is too few');
        $this->assertSame(10, $this->soldiers($a));
        $this->assertSame(10, $this->soldiers($b));
        $this->assertTrue(in_array('group_failed', $this->events($a), true));
        $this->assertSame(10, $this->soldiers($d), 'the target was left alone');
    }

    public function testAMemberWhoLeftTheAllianceDropsOutAtLaunch(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 3]);
        $this->game->groups->join($c->id, $id, ['soldier' => 2]);
        $this->game->alliances->leave($c->id);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('resolved', $this->status($id));
        $this->assertSame(10, $this->soldiers($c));
        $this->assertTrue(in_array('group_dropped', $this->events($c), true));
        $this->assertSame([$a->id, $b->id], array_map('intval', array_column($this->db()->fetchAll('SELECT attacker_id FROM attacks WHERE group_id = :g ORDER BY attacker_id',
            ['g' => $id]), 'attacker_id')));
    }

    public function testTheDailyCapsCountAGroupAttackOnceWhoeverAndHowManyTookPart(): void
    {
        $this->play([], [], ['max_hits' => 1, 'max_attacks' => 1]);
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $this->game->groups->launch($a->id, $id);
        $this->assertSame('resolved', $this->status($id), 'three hits would be refused with max_hits 1: the group is one');
        $this->refusal('attack_limit', fn() => $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 1]), 'Alice has sent her one attack');
        [$e] = $this->empires(1);
        $this->refusal('target_limit', fn() => $this->game->combat->attack($e->id, $d->id, 'raid', ['soldier' => 1]), 'and Dave has taken his one hit');
        // a member at its cap when the group launches drops out
        $this->fresh();
        $this->play([], [], ['max_attacks' => 1]);
        [$a, $b, $c, $d] = $this->band();
        [$e] = $this->empires(1);
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $this->game->groups->join($c->id, $id, ['soldier' => 5]);
        $this->game->combat->attack($b->id, $e->id, 'raid', ['soldier' => 1]);   // Bob's attack for the day
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertTrue(in_array('group_dropped', $this->events($b), true), 'Bob was at his cap');
        $this->assertTrue(in_array('group_result', $this->events($c), true));
    }

    // ------------------------------------------------------------------ nations as targets, partners

    public function testAWholeAllianceCanBeTheTargetWhereTheRulesetAllowsIt(): void
    {
        $nations = ['nations' => ['enabled' => true, 'election' => 'founder', 'relations' => true]];
        $this->play(['nations' => true], $nations);
        [$a, $b, $c, $d] = $this->band();
        [$e, $f] = $this->empires(2);
        $enemy = $this->alliance([$d, $e], 'Red Hand', 'RED');
        $this->set($e, ['units' => ['soldier' => 30]]);   // Erin is the stronger member
        $this->game->empires->change($e->id, static fn(Empire $x) => null);
        $this->refusal('no_target', fn() => $this->game->groups->open($a->id, 'raid', ['soldier' => 5], null, $this->db()->fetchValue('SELECT alliance_id FROM alliances WHERE leader_id = :a', ['a' => $a->id])));
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], null, $enemy);
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $view = $this->game->groups->view($this->reload($c));
        $this->assertSame(['kind' => 'alliance', 'id' => $enemy, 'name' => 'Red Hand'], $view['open'][0]['target']);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('resolved', $this->status($id));
        $this->assertTrue(in_array('attacked', $this->events($e), true) || in_array('attack_held', $this->events($e), true), 'the strongest member took the blow');
        $this->assertSame([], array_intersect(['attacked', 'attack_held'], $this->events($d)), 'and the other did not');
        $this->assertTrue($this->plains($a) + $this->plains($b) >= 100);
    }

    public function testEachMemberOfTheTargetAllianceIsFoughtInTurnWhileThePoolKeepsWinning(): void
    {
        $nations = ['nations' => ['enabled' => true, 'election' => 'founder', 'relations' => true]];
        $this->play(['nations' => true, 'nation_target' => 'each'], $nations);
        [$a, $b, $c, $d] = $this->band();
        [$e] = $this->empires(1);
        $enemy = $this->alliance([$d, $e], 'Red Hand', 'RED');
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 10], null, $enemy);
        $this->game->groups->join($b->id, $id, ['soldier' => 10]);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(DISTINCT defender_id) FROM attacks WHERE group_id = :g', ['g' => $id]), 'both were fought');
        $this->assertTrue(in_array('attacked', $this->events($d), true) && in_array('attacked', $this->events($e), true));
        $this->assertSame(4, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks WHERE group_id = :g', ['g' => $id]), 'a row for each member and battle');
        $this->assertSame([10, 10], [$this->soldiers($a), $this->soldiers($b)], 'the survivors are home');
    }

    public function testTreatyPartnersJoinOnlyWhereTheRulesetLetsThem(): void
    {
        $this->play(['partners' => true]);
        [$a, $b, $c, $d] = $this->band();
        [$e] = $this->empires(1);
        $treaty = $this->game->diplomacy->propose($a->id, $e->id, 'peace');
        $this->game->diplomacy->accept($e->id, $treaty);
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($e->id, $id, ['soldier' => 5]);
        $this->assertSame([$a->id, $e->id], $this->members($id));
        $this->fresh();
        $this->play(['partners' => false]);
        [$a, $b, $c, $d] = $this->band();
        [$e] = $this->empires(1);
        $treaty = $this->game->diplomacy->propose($a->id, $e->id, 'peace');
        $this->game->diplomacy->accept($e->id, $treaty);
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->refusal('group_not_yours', fn() => $this->game->groups->join($e->id, $id, ['soldier' => 5]));
    }

    // ------------------------------------------------------------------ falls

    public function testAMemberWhoFallsLeavesTheGroupWithItsUnitsAndTheGroupGoesOn(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $this->game->groups->join($c->id, $id, ['soldier' => 5]);
        $this->game->empires->change($c->id, static function (Empire $x): void {
            $x->fall = ['state' => Empire::DEAD, 'reason' => 'defeated', 'by' => null];
        });
        $this->assertSame([$a->id, $b->id], $this->members($id));
        $this->assertSame('open', $this->status($id));
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('resolved', $this->status($id));
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks WHERE group_id = :g', ['g' => $id]));
    }

    public function testTheOpenerFallingLeavesTheNextMemberToLeadAndTheTargetFallingCallsItOff(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->game->groups->join($c->id, $id, ['soldier' => 3]);
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->fall = ['state' => Empire::DEAD, 'reason' => 'defeated', 'by' => null];
        });
        $this->assertSame([$b->id, $c->id], $this->members($id));
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('resolved', $this->status($id), 'Bob leads now, and Carol is still his ally');
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks WHERE group_id = :g', ['g' => $id]));
        // the target falls before the launch
        $this->fresh();
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 4]);
        $this->game->empires->change($d->id, static function (Empire $x): void {
            $x->fall = ['state' => Empire::DEAD, 'reason' => 'defeated', 'by' => null];
        });
        $this->assertSame(1, $this->game->groups->run(), 'called off before its time');
        $this->assertSame('cancelled', $this->status($id));
        $this->assertSame([10, 10], [$this->soldiers($a), $this->soldiers($b)]);
        $this->assertTrue(in_array('group_failed', $this->events($a), true));
    }

    // ------------------------------------------------------------------ the API

    public function testTheApiOpensJoinsLeavesLaunchesAndCancels(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $opened = $this->api('open_group_attack', $a->userId, ['target' => $d->id, 'type' => 'raid', 'units' => ['soldier' => 6]]);
        $this->assertSame(2, $opened['turns']);
        $id = $opened['group_id'];
        $view = $this->game->apiState($b->userId)['group_attacks'];
        $this->assertSame(['raid', 'volley'], $view['types']);
        $this->assertSame(1, count($view['open']));
        $x = $view['open'][0];
        $this->assertSame([$id, $a->id, 'Aliceria', 'raid', false, false, true], [$x['group_id'], $x['opener_id'], $x['opener'], $x['type'], $x['joined'], $x['mine'], $x['can_join']]);
        $this->assertSame(['soldier' => 6], $x['pooled']);
        $this->assertSame(12.0, $x['strength']);
        $this->assertSame(3600, $x['seconds_left']);
        $this->assertSame(null, $this->game->apiState($a->userId)['group_attacks']['open'][0]['blocked']);
        $this->assertSame(null, $this->game->apiState($d->userId)['group_attacks']['mine']);
        $this->assertSame([], $this->game->apiState($d->userId)['group_attacks']['open'], 'Dave is no ally and sees none');
        $this->assertSame($id, $this->game->apiState($a->userId)['group_attacks']['mine']);
        $joined = $this->api('join_group_attack', $b->userId, ['group' => $id, 'units' => ['soldier' => '4']]);
        $this->assertSame(2, $joined['turns']);
        $this->assertSame(['ok' => true], $this->api('leave_group_attack', $b->userId, ['group' => $id]));
        $this->api('join_group_attack', $b->userId, ['group' => $id, 'units' => ['soldier' => 4]]);
        $this->assertSame(false, $this->game->apiState($a->userId)['group_attacks']['open'][0]['joined'] === false);
        $this->assertTrue($this->game->apiState($a->userId)['group_attacks']['open'][0]['can_launch']);
        $launched = $this->api('launch_group_attack', $a->userId, ['group' => $id]);
        $this->assertTrue($launched['battle']['won']);
        $this->assertSame(0, $launched['turns']);
        $this->refusal('bad_param', fn() => $this->api('join_group_attack', $c->userId, ['group' => 'x', 'units' => ['soldier' => 1]]));
        $id = $this->api('open_group_attack', $c->userId, ['target' => $d->id, 'type' => 'raid', 'units' => ['soldier' => 2]])['group_id'];
        $this->assertSame(['ok' => true], $this->api('cancel_group_attack', $c->userId, ['group' => $id]));
    }

    public function testAnOpenGroupShowsWhyAMateCannotJoinIt(): void
    {
        $this->play();
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 6], $d->id);
        $this->game->groups->open($b->id, 'raid', ['soldier' => 1], $d->id);   // Bob has a group of his own
        $this->assertSame('group_in', $this->game->groups->view($this->reload($b))['open'][0]['blocked']['key']);
        $this->assertSame(null, $this->game->groups->view($this->reload($c))['open'][0]['blocked']);
        $this->minutes(61);
        $this->assertSame('group_closed', $this->game->groups->view($this->reload($c))['open'][0]['blocked']['key']);
    }

    // ------------------------------------------------------------------ the end of a round

    /** A ruleset whose win in a battle ends the round (the first conqueror takes it). */
    private static function conquering(): ConfigRuleset
    {
        return new class (self::config([])) extends ConfigRuleset {
            public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
            {
                $out = parent::battleOutcome($type, $battle, $share, $attacker, $defender);
                if ($battle['won']) {
                    $out['end_round'] = ['winner' => 'attacker', 'reason' => 'conquest'];
                }
                return $out;
            }
        };
    }

    public function testAGroupAttackThatTheTaskFightsEndsTheRoundAsAPersonsAttackWould(): void
    {
        $this->play([], [], [], [], self::conquering());
        [$a, $b, $c, $d] = $this->band();
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $this->minutes(60);
        $this->assertTrue($this->game->rounds->current() !== null);
        $this->game->groups->run();
        $this->assertTrue($this->game->rounds->current() === null, 'the group won, and the round ended');
        $this->assertSame('conquest', $this->game->rounds->past()[0]['end_reason']);
        $this->fresh();
        $this->play([], [], [], [], self::conquering());   // a lone attack ends it the same way
        [$a, $b, $c, $d] = $this->band();
        $this->game->combat->attack($a->id, $d->id, 'raid', ['soldier' => 10]);
        $this->assertTrue($this->game->rounds->current() === null);
    }

    public function testAComputerPlayersLaunchThatWouldEndTheRoundIsRefusedAndTakenBack(): void
    {
        $this->play([], [], [], [], self::conquering());
        $bot = $this->game->computers->add('raider', 'normal', true);
        $opener = $this->game->store->forPlayer($this->round, $bot) ?? throw new \LogicException('no empire');
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :e', ['e' => $opener->id]);
        [$b, $c, $d] = $this->empires(3);
        $this->alliance([$opener, $b, $c]);
        $this->game->computerPlay($bot, 'open_group_attack', ['target' => $d->id, 'type' => 'raid', 'units' => ['soldier' => 5]]);
        $id = $this->game->groups->groupOf($opener->id) ?? throw new \LogicException('no group');
        $this->game->groups->join($b->id, $id, ['soldier' => 5]);
        $e = $this->assertThrows(GameError::class, fn() => $this->game->computerPlay($bot, 'launch_group_attack', ['group' => $id]));
        $this->assertSame('computer_ends_round', $e instanceof GameError ? $e->key : '');
        $this->assertSame('open', $this->status($id), 'the launch was taken back whole');
        $this->assertSame([$opener->id, $b->id], $this->members($id));
        $this->assertSame(5, $this->soldiers($opener), 'its units are still committed');
        $this->assertSame(10, $this->soldiers($d));
        $this->assertTrue($this->game->rounds->current() !== null, 'the round goes on');
    }

    /** A computer player's empire, out of protection. */
    private function bot(): Empire
    {
        $this->naming->naming = true;   // its name is picked with the dice: other dice would give every computer player one name
        $id = $this->game->computers->add('raider', 'normal', true);
        $this->naming->naming = false;
        $e = $this->game->store->forPlayer($this->round, $id) ?? throw new \LogicException('no empire');
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :e', ['e' => $e->id]);
        return $this->reload($e);
    }

    public function testAGroupOfComputerPlayersOnlyThatWouldEndTheRoundIsTakenBackAndCalledOff(): void
    {
        $this->play([], [], [], [], self::conquering());
        $one = $this->bot();
        $two = $this->bot();
        [$d] = $this->empires(1);
        $this->alliance([$one, $two]);
        $id = $this->game->groups->open($one->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($two->id, $id, ['soldier' => 5]);
        $this->minutes(60);
        $this->assertSame(1, $this->game->groups->run());
        $this->assertTrue($this->game->rounds->current() !== null, 'the round is still open');
        $this->assertSame(null, $this->game->rounds->endReason($this->round));
        $this->assertSame('cancelled', $this->status($id));
        $this->assertSame([], $this->members($id));
        $this->assertSame([10, 10], [$this->soldiers($one), $this->soldiers($two)], 'the units are home');
        $this->assertSame(10, $this->soldiers($d), 'the battle was taken back');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks'));
        $this->assertSame(['group_joined', 'group_failed'], $this->events($one), 'the opener was told of the join');
        $this->assertSame(['group_opened', 'group_failed'], $this->events($two));
        $this->assertSame([], $this->events($d), 'the target was never told of an attack that did not happen');
        $row = (array)json_decode((string)$this->db()->fetchValue('SELECT result FROM group_attacks WHERE group_id = :g', ['g' => $id]), true);
        $this->assertSame('round_end', $row['why'] ?? null);
        $this->assertSame(0, $this->game->groups->run(), 'nothing is left open');
        $this->assertSame(0, $this->game->rounds->endDue());
    }

    public function testAGroupOfComputerPlayersOnlyIsLeftAloneWhenItDoesNotEndTheRound(): void
    {
        $this->play();
        $one = $this->bot();
        $two = $this->bot();
        [$d] = $this->empires(1);
        $this->alliance([$one, $two]);
        $id = $this->game->groups->open($one->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($two->id, $id, ['soldier' => 5]);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('resolved', $this->status($id));
        $this->assertSame(7, $this->soldiers($d));
    }

    public function testAGroupWithAPersonInItWhenItLaunchesMayEndTheRound(): void
    {
        $this->play([], [], [], [], self::conquering());
        $bot = $this->bot();
        [$a, $d] = $this->empires(2);
        $this->alliance([$a, $bot]);
        $id = $this->game->groups->open($bot->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($a->id, $id, ['soldier' => 5]);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertTrue($this->game->rounds->current() === null, 'a person is in it: the group is the person\'s play');
        $this->assertSame('conquest', $this->game->rounds->past()[0]['end_reason']);
    }

    public function testAPersonWhoDropsOutLeavesAGroupOfComputersToTheGuard(): void
    {
        $this->play([], [], [], [], self::conquering());
        $bot = $this->bot();
        $two = $this->bot();
        [$a, $d] = $this->empires(2);
        $this->alliance([$bot, $two, $a]);
        $id = $this->game->groups->open($bot->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->groups->join($two->id, $id, ['soldier' => 5]);
        $this->game->groups->join($a->id, $id, ['soldier' => 5]);
        $this->game->alliances->leave($a->id);   // the person drops out at launch: only computers fight
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('cancelled', $this->status($id));
        $this->assertTrue($this->game->rounds->current() !== null);
        $this->assertSame(10, $this->soldiers($a));
        $this->assertSame(10, $this->soldiers($d));
    }

    public function testAnEachNationTargetIsOneGuardedUnitToo(): void
    {
        $nations = ['nations' => ['enabled' => true, 'election' => 'founder', 'relations' => true]];
        $ruleset = new class (self::config(['nations' => true, 'nation_target' => 'each'], $nations)) extends ConfigRuleset {
            private int $wins = 0;

            public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
            {
                $out = parent::battleOutcome($type, $battle, $share, $attacker, $defender);
                if ($battle['won'] && ++$this->wins === 2) {
                    $out['end_round'] = ['winner' => 'attacker', 'reason' => 'conquest'];   // only in the second battle
                }
                return $out;
            }
        };
        $this->play([], [], [], [], $ruleset);
        $one = $this->bot();
        $two = $this->bot();
        [$d, $e] = $this->empires(2);
        $this->alliance([$one, $two]);
        $enemy = $this->alliance([$d, $e], 'Red Hand', 'RED');
        $id = $this->game->groups->open($one->id, 'raid', ['soldier' => 10], null, $enemy);
        $this->game->groups->join($two->id, $id, ['soldier' => 10]);
        $this->minutes(60);
        $this->game->groups->run();
        $this->assertSame('cancelled', $this->status($id), 'the end came in the last of its battles, and all of them were taken back');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM attacks'));
        $this->assertSame([10, 10, 10, 10], [$this->soldiers($one), $this->soldiers($two), $this->soldiers($d), $this->soldiers($e)]);
        $this->assertSame(50, $this->plains($d));
        $this->assertSame(50, $this->plains($e));
        $this->assertTrue($this->game->rounds->current() !== null);
    }

    public function testAComputerPlayerJoinsAGroupThroughTheSameGuardedPath(): void
    {
        $this->play();
        $bot = $this->game->computers->add('raider', 'normal', true);
        $joiner = $this->game->store->forPlayer($this->round, $bot) ?? throw new \LogicException('no empire');
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :e', ['e' => $joiner->id]);
        [$a, $c, $d] = $this->empires(3);
        $this->alliance([$a, $joiner, $c]);
        $id = $this->game->groups->open($a->id, 'raid', ['soldier' => 5], $d->id);
        $this->game->computerPlay($bot, 'join_group_attack', ['group' => $id, 'units' => ['soldier' => 6]]);
        $this->assertSame([$joiner->id, $a->id], $this->members($id), 'the computer player was made first');
        $this->assertSame(4, $this->soldiers($joiner));
        $this->assertTrue(in_array('join_group_attack', EmpireStrategy::MOVES, true) && isset($this->game->computerActions()['join_group_attack']));
    }
}

/** The test's dice, except while a computer player is being named: then a repeatable sequence of its own, so no two get the same name. */
final class NamingDice implements Random
{
    public bool $naming = false;
    private int $state = 7;

    public function __construct(private FixedRandom $fixed) {}

    public function between(float $min, float $max): float
    {
        if (!$this->naming) {
            return $this->fixed->between($min, $max);
        }
        $this->state = ($this->state * 1103515245 + 12345) % 2147483648;
        return $min + ($max - $min) * $this->state / 2147483647;
    }
}
