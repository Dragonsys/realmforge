<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ApiIdempotency;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\Clock;
use RealmForge\Core\Lang;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Engine\Targets;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Engine 0.3.0 part 8 (docs/ENGINE_PLAN.md): the warning before stored turns are full, how old reports are, the War
 * page's target filters (batch 1) and the API's idempotency keys (batch 2), on the `test` ruleset (tests/rulesets/test.php: DailyTurns, 24 turns a day up to
 * 100, 50 to start, 20 turns of protection; a target needs a quarter of the attacker's score).
 */
final class PlayerPagesTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->game = new Game($db, new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    /** Set an empire's stored turns, turns spent (protection) and score. */
    private function set(Empire $e, ?int $turns = null, ?int $used = null, ?int $score = null): Empire
    {
        $this->db()->execute('UPDATE empires SET turns = COALESCE(:t, turns), turns_used = COALESCE(:u, turns_used),
            score = COALESCE(:s, score) WHERE empire_id = :e', ['t' => $turns, 'u' => $used, 's' => $score, 'e' => $e->id]);
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    public function testTimesAreWrittenRoughly(): void
    {
        $lang = new Lang('test');
        $this->assertSame(['under a minute', '14 min', '3 h 20 min', '3 h', '12 h', '2 d'], array_map($lang->span(...),
            [30, 840, 3 * 3600 + 1200, 3 * 3600 + 30, 12 * 3600 + 1200, 2 * 86400 + 5000]));
        $this->assertSame(['just now', '14 min ago', '2 d ago'], array_map($lang->ago(...), [59, 840, 2 * 86400]));
    }

    public function testPlayersAreWarnedBeforeTheirTurnsAreFull(): void
    {
        $ann = $this->newEmpire('ann');
        $w = $this->game->turnsWarning;
        $this->assertSame(90, $w->warnAt(), '90% of 100');
        // a turn an hour: 50 more turns, the first at the next hourly run (an hour away before the task's first run)
        $this->assertSame(['max' => 100, 'warn_at' => 90, 'near' => false, 'full' => false, 'full_in' => 50 * 3600],
            $w->status(50));
        $this->assertSame([], $this->game->notes($ann->userId), 'no note below the mark');
        $this->db()->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes)
            VALUES ('turns', UNIX_TIMESTAMP() - 1500, 60)");
        $this->assertSame(2100 + 4 * 3600, $w->status(95)['full_in'] ?? null, 'the next run is 35 minutes away');

        $this->set($ann, turns: 95);
        $this->assertSame(['Your stored turns are nearly full: 95 of 100. Full in 4 h 35 min.'], $this->game->notes($ann->userId));
        $this->set($ann, turns: 100);
        $this->assertSame(['Your turns are full (100): new turns are being lost. Spend some to keep them.'],
            $this->game->notes($ann->userId));
        $api = (new EmpireApi($this->game))->state($ann->userId)['empire'];
        $this->assertSame([true, 0, false], [$api['turns_cap']['full'], $api['turns_cap']['full_in'], $api['turns_reminder']]);
    }

    public function testTheInboxReminderIsSentOnceEachTimeTurnsPassTheMark(): void
    {
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $actions = (new EmpireApi($this->game))->actions();
        ($actions['turns_reminder']['run'])($ann->userId, ['on' => '1']);
        $this->assertTrue($this->game->turnsWarning->reminderOn($ann->userId));
        $this->set($ann, turns: 92);
        $this->set($bob, turns: 92);
        $this->assertSame(1, $this->game->turnsWarning->remind(), 'bob did not switch it on');
        $this->assertSame(1, $this->game->messages->unread($ann->userId));
        $this->assertSame(0, $this->game->messages->unread($bob->userId));
        $this->assertSame(0, $this->game->turnsWarning->remind(), 'once while above the mark');

        $this->set($ann, turns: 40);
        $this->assertSame(0, $this->game->turnsWarning->remind());
        $this->set($ann, turns: 91);
        $this->assertSame(1, $this->game->turnsWarning->remind(), 'again after dropping below');

        ($actions['turns_reminder']['run'])($ann->userId, ['on' => '0']);
        $this->set($ann, turns: 10);
        $this->game->turnsWarning->remind();
        $this->set($ann, turns: 99);
        $this->assertSame(0, $this->game->turnsWarning->remind(), 'switched off');
    }

    public function testReportsSayHowOldTheyAre(): void
    {
        $ann = $this->newEmpire('ann');
        $bob = $this->newEmpire('bob');
        $now = self::T0;
        $this->db()->execute(
            "INSERT INTO attacks (round_id, attacker_id, defender_id, attack_type, units, sent_at, arrives_at, resolved_at, won, result)
             VALUES (:r, :a, :d, 'raid', '{}', :s, :s2, :at, 1, :res)",
            ['r' => $this->round, 'a' => $ann->id, 'd' => $bob->id, 's' => $now - 7 * 3600, 's2' => $now - 7 * 3600,
                'at' => $now - 7 * 3600, 'res' => json_encode(['type' => 'raid', 'won' => true])]);
        $this->db()->execute(
            "INSERT INTO spy_ops (round_id, caster_id, target_id, op_key, cast_at, due_at, resolved_at, success, exposed, result)
             VALUES (:r, :a, :d, 'scout', :c, :c2, :at, 1, 0, :res)",
            ['r' => $this->round, 'a' => $ann->id, 'd' => $bob->id, 'c' => $now - 840, 'c2' => $now - 840, 'at' => $now - 840,
                'res' => json_encode(['op' => 'scout', 'success' => true])]);
        // an op still under way, and bob's own op, are not ann's reports
        $this->db()->execute(
            "INSERT INTO spy_ops (round_id, caster_id, target_id, op_key, cast_at, due_at) VALUES (:r, :a, :d, 'scout', :c, :c2)",
            ['r' => $this->round, 'a' => $ann->id, 'd' => $bob->id, 'c' => $now, 'c2' => $now + 600]);
        $this->db()->execute(
            "INSERT INTO spy_ops (round_id, caster_id, target_id, op_key, cast_at, due_at, resolved_at, result)
             VALUES (:r, :a, :d, 'scout', :c, :c2, :c3, '{}')",
            ['r' => $this->round, 'a' => $bob->id, 'd' => $ann->id, 'c' => $now, 'c2' => $now, 'c3' => $now]);

        $reports = $this->game->reports($ann);
        $this->assertSame([['op', 840, false, 'Bobria', 'scout'], ['battle', 7 * 3600, true, 'Bobria', 'raid']],
            array_map(static fn(array $r): array => [$r['kind'], $r['age'], $r['stale'], $r['target'],
                $r['report']['op'] ?? $r['report']['type']], $reports), 'newest first; past 6 hours a report is stale');
        $this->assertSame($now - 840, (new EmpireApi($this->game))->state($ann->userId)['reports'][0]['at']);
    }

    public function testTheTargetListFiltersAndSorts(): void
    {
        [$ann, $bob, $cat, $dan] = array_map($this->newEmpire(...), ['ann', 'bob', 'cat', 'dan']);
        $this->game->empires->change($bob->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => ['plains' => 900] + $x->state->land]);
        });
        $this->game->empires->change($cat->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => ['plains' => 100] + $x->state->land]);
        });
        $north = $this->game->alliances->create($ann->id, 'North Pact', 'NP');
        $this->game->alliances->invite($ann->id, $bob->id);
        $this->game->alliances->join($bob->id, $north);
        $ann = $this->set($ann, used: 20, score: 400);
        $this->set($bob, used: 20, score: 300);  // an ally
        $this->set($cat, used: 20, score: 50);   // out of range (under 100)
        $this->set($dan, used: 0, score: 200);   // in protection, and idle
        $this->db()->execute('UPDATE empires SET last_turn_at = :t WHERE empire_id IN (:a, :b, :c)',
            ['t' => self::T0, 'a' => $ann->id, 'b' => $bob->id, 'c' => $cat->id]);
        $this->db()->execute('UPDATE empires SET last_turn_at = :t, created_at = :t2 WHERE empire_id = :d',
            ['t' => self::T0 - 80 * 3600, 't2' => self::T0 - 90 * 3600, 'd' => $dan->id]);

        $t = $this->game->targets;
        $all = $t->list($ann, Targets::filters([], 'rank'));
        $this->assertSame([['Bobria', false, false, true], ['Danria', true, false, false], ['Catria', false, true, false]],
            array_map(static fn(array $r): array => [$r['name'], $r['protected'], $r['range'], $r['friend']], $all));
        $this->assertSame(['Bobria', 'Catria', 'Danria'],
            array_column($t->list($ann, Targets::filters([], 'land')), 'name'), 'by land: bob, then cat');
        $names = fn(string $hide): array => array_column($t->list($ann, Targets::filters($hide, 'rank')), 'name');
        $this->assertSame(['Danria', 'Catria'], $names('friends'));
        $this->assertSame(['Bobria', 'Catria'], $names('protected'));
        $this->assertSame(['Bobria', 'Danria'], $names('range'));
        $this->assertSame(['Bobria', 'Catria'], $names('idle'), '80 hours without a turn');
        $this->assertSame([], $names('friends,range,idle,unknown'));

        // kept per player, and the API takes the same filters
        $this->assertSame(['hide' => [], 'sort' => 'rank'], $t->saved($ann->userId));
        $api = new EmpireApi($this->game);
        ($api->actions()['target_filters']['run'])($ann->userId, ['hide' => ['idle' => 'idle', 'x' => 'protected'], 'sort' => 'land']);
        $this->assertSame(['hide' => ['protected', 'idle'], 'sort' => 'land'], $t->saved($ann->userId));
        $list = $this->game->apiLists()['targets'];
        $this->assertSame(['Bobria', 'Catria'], array_column($list($ann->userId, [])['targets'], 'name'), 'the kept filters');
        $this->assertSame(['Danria', 'Catria'], array_column($list($ann->userId, ['hide' => 'friends', 'sort' => 'score'])['targets'], 'name'));
        $this->assertSame(['hide' => ['friends'], 'sort' => 'score'], $list($ann->userId, ['hide' => 'friends', 'sort' => 'score'])['filters']);
    }

    public function testAnIdempotencyKeyIsClaimedOnceAndKeptForADay(): void
    {
        $user = $this->game->players->register('kay', 'kay@example.test', 'password-123');
        $token = (int)(new ApiTokens($this->db(), $this->clock))->create($user, 'bot')['token_id'];
        $keys = new ApiIdempotency($this->db(), $this->clock);
        $this->assertSame(null, $keys->claim($token, 'k1', 'build'), 'the first claim runs');
        $this->assertSame(['action' => 'build', 'status' => null, 'body' => null], $keys->claim($token, 'k1', 'build'),
            'a repeat while it runs');
        $keys->finish($token, 'k1', 200, ['empire_id' => 7, 'rate' => 1.0]);
        $this->assertSame(['action' => 'build', 'status' => 200, 'body' => ['empire_id' => 7, 'rate' => 1.0]],
            $keys->claim($token, 'k1', 'build'));
        $this->assertSame(null, $keys->claim($token, 'k2', 'train'));
        $keys->release($token, 'k2');
        $this->assertSame(null, $keys->claim($token, 'k2', 'train'), 'released after a server failure: may run again');
        $later = new ApiIdempotency($this->db(), new Clock(self::T0 + ApiIdempotency::KEEP + 1));
        $this->assertSame(null, $later->claim($token, 'k1', 'build'), 'gone after a day');
    }
}
