<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\ApiIdempotency;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\Clock;
use RealmForge\Core\Lang;
use RealmForge\Engine\Afford;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;
use RealmForge\Engine\Targets;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Engine 0.3.0 part 8 (docs/ENGINE_PLAN.md): the warning before stored turns are full, how old reports are, the War
 * page's target filters (batch 1), the API's idempotency keys (batch 2), and what an empire can afford and the bonuses
 * in force (batch 3), on the `test` ruleset (tests/rulesets/test.php: DailyTurns, 24 turns a day up to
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
        // the task ran 24.5 minutes ago by the game's own clock, so the next run is 35.5 minutes away: the times below still read
        // "35 min" when the test takes a few seconds (it once read the database's clock and failed when a second ticked over)
        $this->db()->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES ('turns', :t, 60)",
            ['t' => time() - 1470]);
        $fullIn = $w->status(95)['full_in'] ?? 0;
        $this->assertTrue(abs($fullIn - (2130 + 4 * 3600)) <= 10, "the next run is about 35 minutes away ($fullIn)");

        $this->set($ann, turns: 95);
        $this->assertSame(['Your stored turns are nearly full: 95 of 100. Full in 4 h 35 min.'], $this->game->notes($ann->userId));
        $this->set($ann, turns: 100);
        $this->assertSame(['Your turns are full (100), so new turns are being lost. Spend some to keep them.'],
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

        ($actions['turns_reminder']['run'])($ann->userId, ['on' => 0]);
        $this->assertFalse($this->game->turnsWarning->reminderOn($ann->userId), 'a JSON number works like the string');
        ($actions['turns_reminder']['run'])($ann->userId, ['on' => 1]);
        $this->assertTrue($this->game->turnsWarning->reminderOn($ann->userId));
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

    /** A timed effect on an empire, ending $minutes from now. */
    private function effect(Empire $e, string $modifier, float $value, string $source, bool $hostile, int $minutes): void
    {
        $this->db()->execute('INSERT INTO empire_effects (empire_id, modifier, value, source, hostile, expires_at)
            VALUES (:e, :m, :v, :s, :h, :until)', ['e' => $e->id, 'm' => $modifier, 'v' => $value, 's' => $source,
            'h' => (int)$hostile, 'until' => self::T0 + $minutes * 60]);
    }

    public function testTheMostThatCanBePaidForRoundsAsTheChargeDoes(): void
    {
        $this->assertSame(11, Afford::most(['gold' => 100], 0.9, ['gold' => 1000]), '11 at 90 is 990');
        $this->assertSame(3, Afford::most(['gold' => 1, 'ore' => 1], 1.0, ['gold' => 10, 'ore' => 3]), 'the scarcer resource decides');
        // 0.3 each, rounded up for the lot: 10 cost 3, 11 cost 4
        $this->assertSame(10, Afford::most(['gold' => 1], 0.3, ['gold' => 3]));
        $this->assertSame(7, Afford::most(['gold' => 0], 1.0, [], 7), 'free things stop at the cap');
        $this->assertSame(['ore' => 45], Afford::short(['gold' => 450, 'ore' => 45], ['gold' => 1000]));
        $lang = new Lang('test');
        $this->assertSame(['+50%', '-10%', '+2', '0%'], [$lang->change('growth', 1.5), $lang->change('growth', 0.9),
            $lang->change('+attacks', 2.0), $lang->change('growth', 1.0)]);
        $this->assertSame('Price (' . $lang->name('ore', 'resource') . ')', $lang->modifier('price.ore'));
    }

    public function testWhatAnEmpireCanAfford(): void
    {
        $ann = $this->newEmpire('ann'); // 1,000 gold, no ore, 60 acres
        $this->effect($ann, 'build_cost', 0.9, 'action:thrift', false, 60);
        $ann = $this->game->store->load($ann->id) ?? throw new \LogicException('gone');
        $all = $this->game->afford->of($ann);
        $b = $all['buildings'];
        $this->assertSame([['gold' => 90], 11, []], [$b['house']['each'], $b['house']['max'], $b['house']['short']],
            'the price with the 10% off');
        $this->assertSame([5, 2], [$b['farm']['max'], $b['barracks']['max']]);
        $this->assertSame([0, ['ore' => 45]], [$b['temple']['max'], $b['temple']['short']], 'needs a house too; short of ore');
        $this->assertSame([0, []], [$b['grove']['max'], $b['grove']['short']], 'an elf building: not for humans at all');
        $u = $all['units'];
        $this->assertSame([20, 33, 10, 0], [$u['soldier']['max'], $u['spy']['max'], $u['mage']['max'], $u['archer']['max']]);
        $this->assertSame(['each' => ['gold' => 110], 'max' => 9, 'short' => []], $all['land'], '50 + 60 acres a piece');
        $food = $all['goods']['food'];
        $g = (require __DIR__ . '/../rulesets/test.php')['market']['food'];
        $g += ['scarcity' => 0.0, 'holdings' => 0.0];
        $cost = fn(int $n): int => $this->game->market->buyCost($g, 1000, 500, $n);
        $this->assertTrue($food['max'] > 0 && $cost($food['max']) <= 1000 && $cost($food['max'] + 1) > 1000, 'the most 1,000 gold buys');

        // spent down: what is missing shows
        $poor = $this->game->empires->change($ann->id, static function (Empire $e): void {
            $e->state = $e->state->with(['resources' => ['gold' => 40] + $e->state->resources]);
        });
        $all = $this->game->afford->of($poor);
        $this->assertSame([0, ['gold' => 50]], [$all['buildings']['house']['max'], $all['buildings']['house']['short']]);
        $this->assertSame(['gold' => 70], $all['land']['short']);
    }

    public function testTheBonusesInForceAndWhereTheyComeFrom(): void
    {
        $user = $this->game->players->register('bob', 'bob@example.test', 'password-123');
        $bob = $this->game->empires->create($this->round, $user, 'Bobshire', ['race' => 'dwarf']); // growth 0.5, ore x2
        $ann = $this->newEmpire('ann');
        $this->game->empires->change($bob->id, static function (Empire $e): void {
            $e->state = $e->state->with(['buildings' => ['house' => 1, 'temple' => 1]]); // growth 1.5
        });
        $this->effect($bob, 'growth', 1.5, 'bless', false, 120);
        $this->effect($bob, 'growth', 0.8, 'attack:raid', true, 60);
        $this->db()->execute("INSERT INTO treaties (round_id, treaty_type, empire_a, empire_b, status, proposed_at, started_at)
            VALUES (:r, 'peace', :a, :b, 'active', :t, :t2)", ['r' => $this->round, 'a' => $ann->id, 'b' => $bob->id,
            't' => self::T0, 't2' => self::T0]);
        $bob = $this->game->store->load($bob->id) ?? throw new \LogicException('gone');

        $in = $this->game->bonuses->of($bob);
        $this->assertSame(['growth', 'income', 'production.ore'], array_keys($in['totals']));
        $this->assertTrue(abs($in['totals']['growth'] - 0.9) < 1e-9, '0.5 x 1.5 x 1.5 x 0.8');
        $this->assertSame($this->game->ruleset->modifier($bob->state, 'growth'), $in['totals']['growth'], 'what the turn applies');
        $this->assertSame([1.05, 2.0], [$in['totals']['income'], $in['totals']['production.ore']]);
        $by = array_map(static fn(array $s): string => $s['kind'] . ':' . $s['key'] . ':' . $s['modifier']
            . ($s['hostile'] ? ':hostile' : '') . ($s['expires_at'] === null ? '' : ':' . ($s['expires_at'] - self::T0))
            . ($s['partner_name'] === null ? '' : ':' . $s['partner_name']), $in['sources']);
        $this->assertSame(['race:dwarf:production.ore', 'race:dwarf:growth', 'building:temple:growth', 'effect:bless:growth:7200',
            'effect:attack:raid:growth:hostile:3600', 'treaty:peace:income:Annria'], $by);

        // the panel: totals, sources with the time left, and what others put on the empire apart
        $lang = new Lang('test');
        $bonuses = $in;
        $now = self::T0;
        $ui = new \RealmForge\Core\Sections();
        ob_start();
        include __DIR__ . '/../../src/Views/partials/bonuses.php';
        $html = (string)ob_get_clean() . $ui->place('empire');
        $this->assertContains('-10%', $html);
        $this->assertContains('+50% (' . $lang->t('bonus.left', ['time' => '2 h']) . ')', $html);
        $this->assertContains('Put on you by others', $html);
        $this->assertContains('-20% (1 h left)', $html);
        $this->assertContains('with Annria +5%', $html);
        $ann = $this->game->store->load($ann->id) ?? throw new \LogicException('gone');
        $this->assertSame(['income' => 1.05], $this->game->bonuses->of($ann)['totals'], 'the partner has it too');
    }

    public function testARulesetsOwnRulesAreListedToo(): void
    {
        // a ruleset class adding a modifier of its own in modifier() lists it as a rule
        $rules = new class(require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public function modifier(\RealmForge\Engine\EmpireState $state, string $name, ?string $action = null): float
            {
                return parent::modifier($state, $name, $action) * ($name === 'attack' ? 1.2 : 1.0);
            }

            public function modifierSources(\RealmForge\Engine\EmpireState $state): array
            {
                return [...parent::modifierSources($state),
                    ['kind' => 'rule', 'key' => 'region:ridge', 'count' => 1, 'modifiers' => ['attack' => 1.2]]];
            }
        };
        $game = new Game($this->db(), $rules, static::$config, $this->clock);
        $user = $game->players->register('cyril', 'cyril@example.test', 'password-123');
        $cy = $game->empires->create($this->round, $user, 'Cyland', ['race' => 'human']);
        $in = $game->bonuses->of($cy);
        $this->assertSame(['attack' => 1.2], $in['totals'], 'a modifier only the rule makes shows');
        $this->assertSame([['kind' => 'rule', 'key' => 'region:ridge', 'modifier' => 'attack']],
            array_map(static fn(array $s): array => ['kind' => $s['kind'], 'key' => $s['key'], 'modifier' => $s['modifier']], $in['sources']));
        $lang = new Lang('test');
        $bonuses = $in;
        $now = self::T0;
        $ui = new \RealmForge\Core\Sections();
        ob_start();
        include __DIR__ . '/../../src/Views/partials/bonuses.php';
        $this->assertContains('Region (Ridge) +20%', (string)ob_get_clean() . $ui->place('empire'));
    }
}
