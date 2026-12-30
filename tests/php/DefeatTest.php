<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Engine\Adapters\EmpirePurse;

/**
 * Defeat, death and starting over (docs/ENGINE_PLAN.md 0.4.0 part 2), against a real database, on copies of the `test`
 * ruleset with a `defeat` section: an empire with no land left falls (dead, reason no_land), and may start again.
 *
 * A new human empire has 60 acres (50 plains, 10 hills), 1000 gold, 500 food and 10 soldiers; the tests lift its
 * protection by marking 20 turns used. T0 is 08:00 UTC.
 */
final class DefeatTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;
    private const DAY = 86400;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with a defeat section.
     * @param array<string,mixed> $defeat the section (by default: no land falls, a restart is allowed)
     * @param array<string,mixed> $changes other changes to the config
     * @return array<string,mixed>
     */
    private static function config(?array $defeat = null, array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['defeat'] = $defeat ?? [
            'when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => 2, 'keeps' => ['gold' => 0.25], 'protection' => true],
        ];
        return array_replace($c, $changes);
    }

    private function play(ConfigRuleset|array $ruleset): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $ruleset = is_array($ruleset) ? new ConfigRuleset($ruleset) : $ruleset;
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player, bool $protected = false): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        if (!$protected) {
            $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        }
        return $this->reload($e);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    /** @return list<array<string,mixed>> the empire's own news, oldest first */
    private function news(Empire $e): array
    {
        return array_reverse($this->game->news->forSubject($this->round, $e->id, 200));
    }

    /** @return list<string> the empire's own news events, oldest first */
    private function events(Empire $e): array
    {
        return array_column($this->news($e), 'event');
    }

    /** Take every acre from the empire, which brings it down by the default condition. */
    private function strip(Empire $e): Empire
    {
        return $this->game->empires->change($e->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
    }

    private function count(string $sql, array $params = []): int
    {
        return (int)$this->db()->fetchValue($sql, $params);
    }

    // ------------------------------------------------------------------ falling

    public function testAnEmpireWithNoLandFallsInTheSameTransaction(): void
    {
        $this->play(self::config());
        $seen = [];
        $this->game->hooks->add('empire.defeated', static function (array $p) use (&$seen): void {
            $seen[] = $p;
        });
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->clock->advance(60);
        $a = $this->strip($a);
        $this->assertSame('dead', $a->status);
        $this->assertFalse($a->inPlay());
        $this->assertSame('no_land', $a->outReason);
        $this->assertSame(self::T0 + 60, $a->outAt);
        $stored = $this->reload($a);
        $this->assertSame('dead', $stored->status, 'saved with the change');
        $this->assertSame(0, $stored->state->totalLand(), 'the state stays for the standings');
        $this->assertSame('active', $this->reload($b)->status);
        $this->assertCount(1, $seen);
        $this->assertSame(['empire_id' => $a->id, 'round_id' => $this->round, 'state' => 'dead', 'reason' => 'no_land', 'by' => null],
            $seen[0], 'the module hook');
        $public = array_column($this->game->news->feed($this->round), 'event');
        $this->assertTrue(in_array('empire_fell', $public, true), 'public news');
        $mine = array_values(array_filter($this->news($a), static fn(array $n): bool => $n['event'] === 'you_fell'));
        $this->assertCount(1, $mine, 'the private notice');
        $this->assertSame('dead', $mine[0]['params']['status']);
        $this->assertSame('no_land', $mine[0]['params']['reason']);
        $this->assertSame('none', $mine[0]['params']['fell_by']);
        $this->assertSame('later', $mine[0]['params']['restart'], 'the restart waits for its cooldown');
        $this->assertSame(self::T0 + 60 + 2 * self::HOUR, $mine[0]['params']['until']);
        $lang = new \RealmForge\Core\Lang('test');
        $this->assertContains('Your empire has fallen.', $lang->t('news.you_fell', $mine[0]['params']));
        $this->assertContains('Cause: No land.', $lang->t('news.you_fell', $mine[0]['params']));
        $this->assertContains('You may start again from ', $lang->t('news.you_fell', $mine[0]['params']));
        // the notice also reaches the player's mailbox
        $this->assertTrue($this->game->messages->unread($a->userId) > 0);
    }

    public function testNothingFallsWithoutADefeatSection(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $this->play($c);
        $a = $this->strip($this->newEmpire('alice'));
        $this->assertSame('active', $a->status, 'today\'s behaviour: nobody falls');
        $this->assertSame(['when' => [], 'rankings' => true,
            'restart' => ['allowed' => false, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true],
            'abdicate' => null, 'idle_days' => null, 'idle_action' => 'dead'], $this->game->ruleset->defeat());
    }

    public function testEachKindOfConditionBringsAnEmpireDown(): void
    {
        $cases = [
            'population' => fn(Empire $e) => $e->state->with(['population' => 0]),
            'score' => fn(Empire $e) => $e->state->with(['land' => [], 'population' => 0, 'units' => [], 'buildings' => []]),
            'resource.food' => fn(Empire $e) => $e->state->with(['resources' => ['gold' => 5, 'food' => 0]]),
            'unit.soldier' => fn(Empire $e) => $e->state->with(['units' => []]),
            'building.house' => fn(Empire $e) => $e->state->with(['buildings' => ['house' => 0]]),
        ];
        foreach ($cases as $measure => $change) {
            $this->play(self::config(['when' => [['measure' => $measure, 'at_most' => 0, 'state' => 'out', 'reason' => 'lost']]]));
            $a = $this->newEmpire('alice');
            $this->assertSame('active', $this->reload($a)->status, "$measure: it starts in play");
            $fell = $this->game->empires->change($a->id, static function (Empire $x) use ($change): void {
                $x->state = $change($x);
            });
            $this->assertSame('out', $fell->status, "$measure falls");
            $this->assertSame('lost', $fell->outReason);
        }
        $this->play(self::config(['when' => [['measure' => 'land', 'at_most' => 60, 'state' => 'out', 'reason' => 'small']]]));
        $a = $this->newEmpire('alice');
        $a = $this->game->empires->change($a->id, static function (Empire $x): void {});
        $this->assertSame('out', $a->status, 'land counts the settled acres: 60 is at most 60');
        $this->play(self::config(['when' => [['measure' => 'land', 'at_most' => 59, 'state' => 'out', 'reason' => 'small']]]));
        $a = $this->game->empires->change($this->newEmpire('alice')->id, static function (Empire $x): void {});
        $this->assertSame('active', $a->status);
    }

    public function testASecondConditionAndTheFirstThatFitsWins(): void
    {
        $this->play(self::config(['when' => [
            ['measure' => 'population', 'at_most' => 0, 'state' => 'out', 'reason' => 'starved'],
            ['measure' => 'land', 'at_most' => 0, 'reason' => 'no_land'],
        ]]));
        $a = $this->strip($this->newEmpire('alice'));
        $this->assertSame('dead', $a->status, 'a condition without a state is dead');
        $this->assertSame('no_land', $a->outReason);
    }

    public function testAFallClearsWhatTheEmpireHeld(): void
    {
        $c = self::config();
        $c['attack_types']['raid']['travel_minutes'] = 60;
        $this->play($c);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $d = $this->newEmpire('dora');
        $e = $this->newEmpire('erin');
        $g = $this->game;
        // bob leads an alliance with dora, has a peace treaty with erin and is at war with alice
        $g->alliances->create($b->id, 'Wall', 'WALL');
        $g->alliances->invite($b->id, $d->id);
        $g->alliances->join($d->id, (int)($g->alliances->of($b->id)['alliance_id'] ?? 0));
        $treaty = $g->diplomacy->propose($b->id, $e->id, 'peace');
        $g->diplomacy->accept($e->id, $treaty);
        $g->diplomacy->declareWar($b->id, $a->id);
        // a listing and a deal offered by bob, a deal offered to him
        $g->market->list($b->id, 'food', 100, 4);
        $deal = $g->trade->offer($b->id, $d->id, ['food' => 50], ['gold' => 10]);
        $toBob = $g->trade->offer($d->id, $b->id, ['food' => 20], ['gold' => 5]);
        $this->assertTrue($this->reload($b)->state->resources['food'] < 500, 'the goods are held in escrow');
        // queued work: a queued action, an order and an attack on its way, both ways
        $this->db()->execute("INSERT INTO empire_queued_actions (empire_id, target_id, action_key, params, queued_at, due_at)
            VALUES (:e, NULL, 'x', '{}', :now, NULL)", ['e' => $b->id, 'now' => self::T0]);
        $g->orders->send($b->id, 'expedition', ['soldier' => 4]);
        $g->combat->attack($b->id, $a->id, 'raid', ['soldier' => 3]);
        $g->combat->attack($a->id, $b->id, 'raid', ['soldier' => 5]);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM attacks WHERE resolved_at IS NULL'));
        $this->assertSame(3, $this->reload($b)->state->units['soldier'], 'three soldiers away, four ordered out');

        $foodBefore = $this->reload($b)->state->resources['food'];
        $b = $this->strip($b);
        $this->assertSame('dead', $b->status);
        $this->assertNull($g->alliances->of($b->id), 'it left its alliance');
        $this->assertSame(1, count($g->alliances->members((int)($g->alliances->of($d->id)['alliance_id'] ?? 0))), 'the others stay');
        $this->assertSame($d->id, (int)$g->alliances->of($d->id)['leader_id'], 'and lead it');
        $this->assertSame('ended', $this->db()->fetchValue('SELECT status FROM treaties WHERE treaty_id = :t', ['t' => $treaty]), 'its treaty ended');
        $this->assertTrue($this->count('SELECT COUNT(*) FROM wars WHERE ended_at IS NULL') === 0, 'its wars ended');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM market_orders WHERE closed_at IS NULL'), 'its listing is withdrawn');
        $this->assertSame('withdrawn', $this->db()->fetchValue('SELECT status FROM trade_deals WHERE deal_id = :d', ['d' => $deal]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM empire_queued_actions WHERE empire_id = :e', ['e' => $b->id]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM empire_orders WHERE empire_id = :e', ['e' => $b->id]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM attacks WHERE attacker_id = :e', ['e' => $b->id]), 'its attack came home');
        $home = $this->reload($b)->state;
        $this->assertSame(10, $home->units['soldier'] ?? 0, 'the soldiers are home again, in the state it fell with');
        $this->assertSame($foodBefore + 100 + 50, $home->resources['food'], 'the goods came back from the listing and the deal');
        // what is on its way to it comes home the next time attacks run, and the deal offered to it is closed
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM attacks WHERE defender_id = :e AND resolved_at IS NULL', ['e' => $b->id]));
        $this->clock->advance(2 * self::HOUR);
        $this->game->combat->resolve();
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM attacks WHERE resolved_at IS NULL'), 'the attack on it was called off');
        $this->assertSame(10, $this->reload($a)->state->units['soldier'], 'the sender has its soldiers back');
        $this->assertTrue(in_array('attack_recalled', $this->events($a), true));
        $this->game->trade->expire();
        $this->assertSame('expired', $this->db()->fetchValue('SELECT status FROM trade_deals WHERE deal_id = :d', ['d' => $toBob]));
        $this->assertSame(500, $this->reload($d)->state->resources['food'], 'dora has the goods it offered back');
        $this->assertTrue(in_array('treaty_lapsed', $this->events($e), true), 'a partner of an ended treaty is told');
    }

    public function testAnAttackThatBringsADefenderDownFallsItInTheSameTransaction(): void
    {
        // bob has 60 acres and a raid takes a tenth: 54 is at most 55
        $this->play(self::config(['when' => [['measure' => 'land', 'at_most' => 55, 'state' => 'dead', 'reason' => 'overrun']]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 10]);
        $b = $this->reload($b);
        $this->assertSame('dead', $b->status, 'the same transaction as the attack');
        $this->assertSame('overrun', $b->outReason);
        $this->assertSame('active', $this->reload($a)->status);
        $notice = array_values(array_filter($this->news($b), static fn(array $n): bool => $n['event'] === 'you_fell'))[0];
        $this->assertSame('empire', $notice['params']['fell_by'], 'who brought it down');
        $this->assertSame('Aliceria', $notice['params']['by']);
        $this->assertContains('Aliceria brought it down.', (new \RealmForge\Core\Lang('test'))->t('news.you_fell', $notice['params']));
    }

    public function testABattleOutcomeMayBringEitherSideDown(): void
    {
        $ruleset = new class (self::config(['restart' => ['allowed' => false]])) extends ConfigRuleset {
            public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
            {
                $out = parent::battleOutcome($type, $battle, $share, $attacker, $defender);
                $out['defeat'] = [['side' => 'defender', 'state' => 'out', 'reason' => 'slain']];
                return $out;
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 10]);
        $b = $this->reload($b);
        $this->assertSame('out', $b->status);
        $this->assertSame('slain', $b->outReason);
        $notice = array_values(array_filter($this->news($b), static fn(array $n): bool => $n['event'] === 'you_fell'))[0];
        $this->assertSame('never', $notice['params']['restart']);
        $this->assertSame('active', $this->reload($a)->status);
    }

    public function testAnOpMayBringTheTargetDown(): void
    {
        $ruleset = new class (self::config()) extends ConfigRuleset {
            public function opOutcome(string $op, bool $success, float $ratio, EmpireState $caster, EmpireState $target): array
            {
                $out = parent::opOutcome($op, $success, $ratio, $caster, $target);
                if ($success && $op === 'scout') {
                    $out['defeat'] = ['side' => 'target', 'state' => 'dead', 'reason' => 'exposed'];
                }
                return $out;
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->db()->execute("INSERT INTO empire_units (empire_id, item_key, amount) VALUES (:e, 'spy', 5)
            ON DUPLICATE KEY UPDATE amount = 5", ['e' => $a->id]);
        $this->game->ops->cast($a->id, 'scout', $b->id);
        $b = $this->reload($b);
        $this->assertSame('dead', $b->status);
        $this->assertSame('exposed', $b->outReason);
    }

    public function testAnActionMayBringDownAndBringBack(): void
    {
        $ruleset = new class (self::config(null, ['ruleset_actions' => [
            'exile' => ['params' => ['target'], 'turns' => 1, 'in_protection' => true],
            'banish' => ['params' => ['target'], 'turns' => 1, 'in_protection' => true],
            'redeem' => ['params' => ['target'], 'turns' => 1, 'in_protection' => true, 'on_out' => true],
        ]])) extends ConfigRuleset {
            public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
            {
                $out = new ActionResult($self, $target);
                match ($key) {
                    'exile' => $out->defeat('target', 'out', 'exiled'),
                    'banish' => $out->defeat('target', 'dead', 'banished'),
                    default => $out->restore(),
                };
                return $out;
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->game->actions->perform($a->id, 'exile', $b->id, []);
        $b = $this->reload($b);
        $this->assertSame('out', $b->status);
        $this->assertSame('exiled', $b->outReason);
        $notice = array_values(array_filter($this->news($b), static fn(array $n): bool => $n['event'] === 'you_fell'))[0];
        $this->assertSame('Aliceria', $notice['params']['by'], 'the action names who did it');
        $this->refusal('target_out', fn() => $this->game->actions->perform($a->id, 'exile', $b->id, []));
        $gold = $b->state->resources['gold'];
        $this->refusal('not_out', fn() => $this->game->actions->perform($a->id, 'redeem', $c->id, []));
        $this->game->actions->perform($a->id, 'redeem', $b->id, []);
        $b = $this->reload($b);
        $this->assertSame('active', $b->status, 'brought back');
        $this->assertNull($b->outReason);
        $this->assertSame($gold, $b->state->resources['gold'], 'with the state it kept');
        $this->assertTrue(in_array('empire_returned', array_column($this->game->news->feed($this->round), 'event'), true));
        // a dead empire cannot be brought back
        $this->game->actions->perform($a->id, 'banish', $c->id, []);
        $this->refusal('not_restorable', fn() => $this->game->actions->perform($a->id, 'redeem', $c->id, []));
        $this->assertSame('dead', $this->reload($c)->status);
    }

    public function testAQueuedActionAimedAtAFallenEmpireIsDroppedAndItsActorTold(): void
    {
        $this->play(self::config(null, ['ruleset_actions' => [
            'envoy' => ['params' => ['target'], 'turns' => 1, 'in_protection' => true, 'queue' => 5],
        ]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->actions->perform($a->id, 'envoy', $b->id, []);
        $this->assertCount(1, $this->game->actions->queued($a->id));
        $this->strip($b);
        $this->clock->advance(10 * 60);
        $this->assertSame(0, $this->game->actions->resolve(), 'nothing performed');
        $this->assertCount(0, $this->game->actions->queued($a->id), 'the queue does not retry it for ever');
        $failed = array_values(array_filter($this->news($a), static fn(array $n): bool => $n['event'] === 'action_failed'));
        $this->assertCount(1, $failed);
        $this->assertSame('target_out', $failed[0]['params']['reason']);
    }

    // ------------------------------------------------------------------ out of play

    public function testAnEmpireOutOfPlayIsRefusedAsATargetAndCannotAct(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $b = $this->strip($b);
        $g = $this->game;
        $this->refusal('target_out', fn() => $g->combat->attack($a->id, $b->id, 'raid', ['soldier' => 1]));
        $this->refusal('target_out', fn() => $g->ops->cast($a->id, 'scout', $b->id));
        $this->refusal('target_out', fn() => $g->diplomacy->sendAid($a->id, $b->id, ['gold' => 10], []));
        $this->refusal('target_out', fn() => $g->trade->offer($a->id, $b->id, ['food' => 10], ['gold' => 5]));
        $this->refusal('target_out', fn() => $g->diplomacy->propose($a->id, $b->id, 'peace'));
        $this->refusal('target_out', fn() => $g->diplomacy->declareWar($a->id, $b->id));
        $g->alliances->create($a->id, 'Wall', 'WALL');
        $this->refusal('target_out', fn() => $g->alliances->invite($a->id, $b->id));
        $this->refusal('empire_out', fn() => $g->empires->setTaxRate($b->id, 10));
        $this->refusal('empire_out', fn() => $g->combat->attack($b->id, $a->id, 'raid', ['soldier' => 1]));
        $this->refusal('empire_out', fn() => $g->turns->spend($b->id, 'farm', 1));
        $this->refusal('empire_out', fn() => $g->market->list($b->id, 'food', 10, 3));
        $api = (new EmpireApi($g))->actions();
        $this->refusal('empire_out', fn() => $api['tax']['run']($b->userId, ['rate' => 10]));
        $this->assertSame('dead', $this->reload($b)->status);
    }

    public function testEveryRunLeavesAnEmpireOutOfPlayAlone(): void
    {
        $this->play(self::config(null, ['nightly' => ['hour' => 3]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $roster = $this->game->roster;
        $this->assertSame(1, $roster->day($this->round), 'the round\'s first day');
        $this->db()->execute('UPDATE empires SET turns = 10, nightly_at = NULL');
        $this->assertSame(2, $this->game->world->of($this->round)->empires);
        $this->strip($b);
        $this->db()->execute('UPDATE empires SET turns = 10, turn_bonus = 5');
        $this->game->world->forget();
        $this->assertSame(1, $this->game->world->of($this->round)->empires, 'World counts the empires in play');
        $this->assertSame(60, $this->game->world->of($this->round)->totalLand());
        $this->game->turns->accrue(1);
        $this->assertSame(11, $this->reload($a)->turns);
        $this->assertSame(10, $this->reload($b)->turns, 'no turns for the fallen');
        $this->game->turns->dailyBonus();
        $this->assertSame(16, $this->reload($a)->turns);
        $this->assertSame(10, $this->reload($b)->turns);
        $this->clock->advance(self::DAY);
        $this->assertSame(1, $this->game->nightly->run(), 'the nightly run takes the one in play');
        $this->assertNull($this->reload($b)->nightlyAt);
        $this->assertTrue($this->reload($a)->nightlyAt !== null);
        $this->game->daily();
        $this->assertSame(['active', 'dead'], [$this->reload($a)->status, $this->reload($b)->status]);
        $this->assertSame([$a->id], array_map(static fn(Empire $e): int => $e->id, $this->game->store->inRound($this->round)));
        $this->assertSame([$a->id, $b->id], array_map(static fn(Empire $e): int => $e->id, $this->game->store->inRound($this->round, true)));
        $this->assertSame([$a->id], array_column($this->game->store->directory($this->round), 'empire_id'), 'the directory');
        $this->assertSame(2, count($this->game->store->directory($this->round, false)));
        $this->assertSame([$a->id], array_column($this->game->rankings($this->round, 10), 'empire_id'));
        $this->assertSame([$a->id], array_map(static fn(Owner $o): int => $o->id, $roster->inPlay($this->round)));
        $this->assertSame('dead', $roster->state(new Owner(EmpirePurse::KIND, $b->id, $this->round, $b->name)));
        $this->assertSame('active', $roster->state(new Owner(EmpirePurse::KIND, $a->id, $this->round, $a->name)));
        $this->clock->advance(self::DAY * 2);
        $this->assertSame(4, $roster->day($this->round), 'three days on');
        $this->assertSame(1, $this->game->inPlay($this->db(), $this->round));
    }

    // ------------------------------------------------------------------ rankings and standings

    public function testRankingsListTheLiveFirstAndTheFallenBelow(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->clock->advance(10);
        $this->strip($b);
        $this->clock->advance(10);
        $this->strip($c);
        $this->assertSame([$a->id], array_column($this->game->rankings($this->round, 10), 'empire_id'));
        $fallen = $this->game->fallen($this->round);
        $this->assertSame([$c->id, $b->id], array_column($fallen, 'empire_id'), 'the latest to fall first');
        $this->assertSame('no_land', $fallen[0]['reason']);
        $this->assertSame('dead', $fallen[0]['status']);
        $hidden = self::config(['when' => [['measure' => 'land', 'at_most' => 0]], 'rankings' => false]);
        $this->play($hidden);
        $this->strip($this->newEmpire('alice'));
        $this->assertSame([], $this->game->fallen($this->round), 'defeat.rankings false hides them');
    }

    public function testFinalStandingsPutTheLiveByScoreThenTheFallenLatestFirst(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $d = $this->newEmpire('dora');
        // dora scores higher than alice, but carol and bob have fallen (bob first)
        $this->game->empires->change($d->id, static function (Empire $x): void {
            $x->state = $x->state->with(['units' => ['soldier' => 100]]);
        });
        $this->clock->advance(10);
        $this->strip($b);
        $this->clock->advance(10);
        $this->strip($c);
        $order = array_column($this->game->finalStandings($this->db(), $this->round), 'subject_id');
        $this->assertSame([$d->id, $a->id, $c->id, $b->id], $order);
        $last = $this->game->finalStandings($this->db(), $this->round)[3];
        $this->assertSame('dead', $last['details']['status']);
        $this->assertSame('no_land', $last['details']['reason']);
    }

    // ------------------------------------------------------------------ starting again

    public function testAFallenEmpireStartsAgainWithinItsLimits(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $g = $this->game;
        $this->refusal('not_out', fn() => $g->defeat->restart($a->id, ['race' => 'human']));
        $this->db()->execute("UPDATE empire_resources SET amount = 800 WHERE empire_id = :e AND item_key = 'gold'", ['e' => $a->id]);
        $g->alliances->create($b->id, 'Wall', 'WALL');
        $g->alliances->invite($b->id, $a->id);
        $g->alliances->join($a->id, (int)($g->alliances->of($b->id)['alliance_id'] ?? 0));
        $a = $this->strip($this->reload($a));
        $api = (new EmpireApi($g))->state($a->userId)['empire'];
        $this->assertSame('dead', $api['status'], 'the API shows the status');
        $this->assertSame('no_land', $api['out_reason']);
        $this->assertSame(0, $api['restarts']);
        $this->assertSame(true, $api['restart']['allowed']);
        // inside the two-hour cooldown
        $this->refusal('restart_wait', fn() => $g->defeat->restart($a->id, ['race' => 'human']));
        $this->clock->advance(2 * self::HOUR);
        $this->refusal('bad_choice', fn() => $g->defeat->restart($a->id, ['race' => 'gnome']));
        $this->db()->execute('UPDATE empires SET turns = 3, turns_used = 40 WHERE empire_id = :e', ['e' => $a->id]);
        $again = $g->defeat->restart($a->id, ['race' => 'dwarf']);
        $this->assertSame('active', $again->status);
        $this->assertSame(1, $again->restarts);
        $this->assertNull($again->outAt);
        $this->assertSame('dwarf', $again->state->race, 'a new empire, with its own choices');
        $this->assertSame(1000 + 200, $again->state->resources['gold'], 'a fresh start and a quarter of the gold it had (800)');
        $this->assertSame(60, $again->state->totalLand());
        $this->assertSame(50, $again->turns, 'its turns start again');
        $this->assertSame(0, $again->turnsUsed, 'and so does its protection');
        $this->assertTrue($g->protection->active($again));
        $this->assertSame(self::T0 + 2 * self::HOUR, $again->createdAt);
        $this->assertSame($a->id, $again->id, 'the same row, the same name');
        $this->assertNull($g->alliances->of($a->id), 'its alliance is not restored');
        $this->assertTrue(in_array('empire_returned', array_column($g->news->feed($this->round), 'event'), true));
        $this->assertTrue(in_array($a->id, array_column($g->rankings($this->round, 10), 'empire_id'), true), 'back in the rankings');
        // a second fall: the limit is one
        $this->clock->advance(60);
        $again = $this->strip($again);
        $this->assertSame('dead', $again->status);
        $this->clock->advance(5 * self::HOUR);
        $this->refusal('restart_limit', fn() => $g->defeat->restart($a->id, ['race' => 'human']));
        $info = $g->defeat->restartInfo($this->reload($a));
        $this->assertSame(0, $info['left']);
    }

    public function testRestartCanBeLeftOffAndKeepsNoProtectionWhenToldTo(): void
    {
        $this->play(self::config(['when' => [['measure' => 'land', 'at_most' => 0]]]));
        $a = $this->strip($this->newEmpire('alice'));
        $this->refusal('restart_off', fn() => $this->game->defeat->restart($a->id, ['race' => 'human']));
        $notice = array_values(array_filter($this->news($a), static fn(array $n): bool => $n['event'] === 'you_fell'))[0];
        $this->assertSame('never', $notice['params']['restart']);

        $this->play(self::config(['when' => [['measure' => 'land', 'at_most' => 0]],
            'restart' => ['allowed' => true, 'max' => 2, 'protection' => false]]));
        $a = $this->strip($this->newEmpire('alice'));
        $again = $this->game->defeat->restart($a->id, ['race' => 'human']);
        $this->assertFalse($this->game->protection->active($again), 'defeat.restart.protection false: no protection');
        $this->assertSame(1000, $again->state->resources['gold'], 'nothing kept');
        $notice = array_values(array_filter($this->news($a), static fn(array $n): bool => $n['event'] === 'you_fell'))[0];
        $this->assertSame('now', $notice['params']['restart']);
    }

    public function testARulesetClassBuildsTheRestartState(): void
    {
        $ruleset = new class (self::config()) extends ConfigRuleset {
            public function restartState(EmpireState $old, array $choices, int $restarts): EmpireState
            {
                return $this->newEmpire($choices)->with(['population' => 10 * $restarts]);
            }
        };
        $this->play($ruleset);
        $a = $this->strip($this->newEmpire('alice'));
        $this->clock->advance(3 * self::HOUR);
        $this->assertSame(10, $this->game->defeat->restart($a->id, ['race' => 'human'])->state->population);
    }

    public function testTheDefaultRulesetLeavesRestartsToTheSettings(): void
    {
        $plain = new ConfigRuleset(self::config());
        $this->assertTrue($plain->mayRestart($plain->newEmpire(['race' => 'human'])));
        $this->play(self::config());
        $a = $this->strip($this->newEmpire('alice'));
        $this->assertSame('restart_wait', $this->game->defeat->restartInfo($a)['reason'], 'only the cooldown holds it back');
        $this->clock->advance(3 * self::HOUR);
        $this->assertSame(['allowed' => true, 'reason' => null], array_intersect_key($this->game->defeat->restartInfo($a), ['allowed' => 1, 'reason' => 1]));
        $this->assertSame('active', $this->game->defeat->restart($a->id, ['race' => 'human'])->status);
    }

    public function testARulesetMayCloseTheDoorOnARestart(): void
    {
        $ruleset = new class (self::config()) extends ConfigRuleset {
            public bool $open = true;
            public ?EmpireState $asked = null;

            public function mayRestart(EmpireState $old): bool
            {
                $this->asked = $old;
                return $this->open;
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $g = $this->game;

        // an empire still in play is not out, whatever the ruleset says
        $ruleset->open = false;
        $this->assertSame('not_out', $g->defeat->restartInfo($b)['reason']);
        $this->refusal('not_out', fn() => $g->defeat->restart($b->id, ['race' => 'human']));

        // once it has fallen, the ruleset's no is the refusal, ahead of the cooldown
        $a = $this->strip($a);
        $info = $g->defeat->restartInfo($a);
        $this->assertFalse($info['allowed']);
        $this->assertSame('restart_off', $info['reason']);
        $this->assertSame($a->state->race, $ruleset->asked?->race, 'it is asked with the empire\'s own state');
        $this->clock->advance(3 * self::HOUR);
        $this->refusal('restart_off', fn() => $g->defeat->restart($a->id, ['race' => 'human']));
        $this->assertSame('dead', $this->reload($a)->status, 'nothing changed');
        $api = (new EmpireApi($g))->state($a->userId)['empire'];
        $this->assertFalse($api['restart']['allowed'], 'the page and the API offer no restart');

        // and when it answers yes again, the settings decide
        $ruleset->open = true;
        $this->assertSame('active', $g->defeat->restart($a->id, ['race' => 'human'])->status);
    }

    // ------------------------------------------------------------------ giving up

    public function testAPlayerMayAbdicateWhenTheRulesetAllows(): void
    {
        $this->play(self::config(['abdicate' => 'out', 'restart' => ['allowed' => true, 'max' => 1]]));
        $a = $this->newEmpire('alice');
        $this->refusal('confirm_needed', fn() => $this->game->defeat->abdicate($a->id, false));
        $this->assertSame('active', $this->reload($a)->status);
        $a = $this->game->defeat->abdicate($a->id, true);
        $this->assertSame('out', $a->status);
        $this->assertSame('abdicated', $a->outReason);
        $this->refusal('empire_out', fn() => $this->game->defeat->abdicate($a->id, true));
        $this->assertSame('now', array_values(array_filter($this->news($a), static fn(array $n): bool => $n['event'] === 'you_fell'))[0]['params']['restart']);
        $this->play(self::config(['abdicate' => 'dead']));
        $this->assertSame('dead', $this->game->defeat->abdicate($this->newEmpire('alice')->id, true)->status);
        $this->play(self::config([]));
        $this->refusal('abdicate_off', fn() => $this->game->defeat->abdicate($this->newEmpire('alice')->id, true));
        $api = (new EmpireApi($this->game))->actions();
        $this->assertTrue(isset($api['restart'], $api['abdicate']), 'the API has both actions');
    }

    // ------------------------------------------------------------------ idle empires

    public function testTheDailyRunTakesIdleEmpiresOutOfPlay(): void
    {
        $this->play(self::config(['idle_days' => 3, 'idle_action' => 'dead', 'restart' => ['allowed' => true]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->clock->advance(4 * self::DAY);
        $this->db()->execute('UPDATE empires SET last_turn_at = :t WHERE empire_id = :e', ['t' => self::T0 + 3 * self::DAY + 12 * self::HOUR, 'e' => $b->id]);
        $this->db()->execute('UPDATE users SET last_login = :t WHERE user_id = :u', ['t' => self::T0 + 4 * self::DAY - 60, 'u' => $c->userId]);
        $this->game->daily();
        $this->assertSame('dead', $this->reload($a)->status, 'no turn and no sign-in for four days');
        $this->assertSame('idle', $this->reload($a)->outReason);
        $this->assertSame('active', $this->reload($b)->status, 'it played yesterday');
        $this->assertSame('active', $this->reload($c)->status, 'it signed in a minute ago');
    }

    public function testTheDailyRunMayRemoveIdleEmpiresAndTheirRowsGo(): void
    {
        $this->play(self::config(['idle_days' => 3, 'idle_action' => 'delete']));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->alliances->create($a->id, 'Wall', 'WALL');
        $this->db()->execute("UPDATE empire_resources SET amount = 7 WHERE empire_id = :e AND item_key = 'ore'", ['e' => $a->id]);
        $this->clock->advance(4 * self::DAY);
        $this->db()->execute('UPDATE empires SET last_turn_at = :t WHERE empire_id = :e', ['t' => self::T0 + 4 * self::DAY - 60, 'e' => $b->id]);
        $this->game->daily();
        $this->assertNull($this->game->store->load($a->id), 'the row is gone');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM empire_resources WHERE empire_id = :e', ['e' => $a->id]), 'with its rows');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM alliances WHERE round_id = :r', ['r' => $this->round]), 'and its alliance');
        $this->assertSame('active', $this->reload($b)->status);
        $removed = array_values(array_filter($this->game->news->feed($this->round), static fn(array $n): bool => $n['event'] === 'empire_removed'));
        $this->assertCount(1, $removed, 'public news');
        $this->assertSame(3, $removed[0]['params']['days']);
    }

    // ------------------------------------------------------------------ the schema

    public function testTheSchemaAcceptsADefeatSectionAndEveryDefaultKeepsToday(): void
    {
        $schema = new \RealmForge\Rulesets\RulesetSchema();
        $this->assertSame([], $schema->validate(self::config()));
        $this->assertSame([], $schema->validate(self::config([])));
        $this->assertSame([], $schema->validate(self::config(['when' => [
            ['measure' => 'resource.gold', 'at_most' => 0], ['measure' => 'unit.soldier', 'at_most' => 0, 'state' => 'out', 'reason' => 'routed'],
            ['measure' => 'building.house', 'at_most' => 0], ['measure' => 'score', 'at_most' => 0], ['measure' => 'population', 'at_most' => 1],
        ], 'rankings' => false, 'abdicate' => 'out', 'idle_days' => 30, 'idle_action' => 'delete',
            'restart' => ['allowed' => true, 'max' => 3, 'cooldown_hours' => 12, 'keeps' => ['gold' => 0.5, 'food' => 1], 'protection' => false]])));
    }
}
