<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Management that costs turns or days (engine 0.3.0 part 6 batch 3): `management` turns for building, training,
 * trading and treaties, planned management steps in WorldCalendar, and actions, attacks and ops that take `days`.
 * Runs on copies of the `test` ruleset (tests/rulesets/test.php).
 */
final class ManagementCostsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 7200;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $this->clock = new Clock(self::T0);
    }

    /** @return array<string,mixed> the test ruleset with management costs */
    private static function turns(): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['management'] = ['build' => 2, 'train' => 1, 'trade' => 1, 'treaty' => 1];
        return $c;
    }

    /** @return array<string,mixed> the same as a WorldCalendar game: 2 slots a day, planned up to 3 days ahead */
    private static function days(): array
    {
        $c = self::turns();
        $c['key'] = 'days';
        $c['turn_model'] = 'WorldCalendar';
        $c['pace'] = ['day_minutes' => 120, 'actions_per_day' => 2, 'queue_days' => 3, 'protection_days' => 0];
        $c['actions']['explore']['days'] = 2;
        return $c;
    }

    /** @param array<string,mixed> $config */
    private function play(array $config): void
    {
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock);
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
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

    public function testManagementCostsTurns(): void
    {
        $this->play(self::turns());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $turns = $a->turns;
        $this->game->empires->build($a->id, 'house', 1);
        $this->assertSame($turns - 2, $this->reload($a)->turns, 'a build order costs management.build turns');
        $this->assertSame(1, $this->reload($a)->state->buildings['house'] ?? 0);
        $this->game->military->train($a->id, 'soldier', 1);
        $this->assertSame($turns - 3, $this->reload($a)->turns, 'training costs management.train');
        $this->game->trade->offer($a->id, $b->id, ['gold' => 10], ['food' => 5]);
        $this->assertSame($turns - 4, $this->reload($a)->turns, 'offering a deal costs management.trade');
        $treaty = $this->game->diplomacy->propose($a->id, $b->id, 'peace');
        $this->assertSame($turns - 5, $this->reload($a)->turns, 'proposing a treaty costs management.treaty');
        $bTurns = $this->reload($b)->turns;
        $this->game->diplomacy->accept($b->id, $treaty);
        $this->assertSame($bTurns - 1, $this->reload($b)->turns, 'so does accepting one');

        $this->db()->execute('UPDATE empires SET turns = 1 WHERE empire_id = :e', ['e' => $a->id]);
        $gold = $this->reload($a)->state->resource('gold');
        $this->refusal('no_turns', fn() => $this->game->empires->build($a->id, 'house', 1));
        $this->assertSame($gold, $this->reload($a)->state->resource('gold'), 'nothing is paid for a refused build');
    }

    public function testACalendarGameDoesManagementThroughPlans(): void
    {
        $this->play(self::days());
        $a = $this->newEmpire('alice');
        $this->refusal('plan_it', fn() => $this->game->empires->build($a->id, 'house', 1));
        $this->refusal('plan_it', fn() => $this->game->military->train($a->id, 'soldier', 1));

        // a build that costs 2 turns fills slot 2 of day 1 and slot 1 of day 2, and is built in the last of them
        $this->assertSame(0, $this->game->calendar->plan($a->id, 0, 1, 'build:house', [], null, ['count' => 2]));
        $plans = $this->game->calendar->plans($a->id);
        $this->assertSame([[0, 1, 'build:house', [1, 0]], [1, 0, 'build:house', null]],
            array_map(static fn(array $p): array => [$p['day'], $p['slot'], $p['action'], $p['part_of'] === null ? null
                : [$p['part_of'][0], $p['part_of'][1]]], $plans));
        $this->assertSame(2, $plans[1]['count']);
        $this->refusal('bad_count', fn() => $this->game->calendar->plan($a->id, 2, 0, 'build:house'));
        $this->refusal('unknown', fn() => $this->game->calendar->plan($a->id, 2, 0, 'build:castle', [], null, ['count' => 1]));

        $this->clock->advance(self::DAY);
        $this->game->calendar->advance();
        $this->assertSame(0, $this->reload($a)->state->buildings['house'] ?? 0, 'not built yet');
        $this->clock->advance(self::DAY);
        $this->game->calendar->advance();
        $this->assertSame(2, $this->reload($a)->state->buildings['house'] ?? 0, 'built at the end of its last slot');
        $this->assertSame([], $this->game->calendar->plans($a->id));
    }

    public function testCancellingAnyOfAPlansSlotsRemovesItAll(): void
    {
        $this->play(self::days());
        $a = $this->newEmpire('alice');
        $this->game->calendar->plan($a->id, 0, 0, 'train:soldier', [], null, ['count' => 1]);
        $this->game->calendar->plan($a->id, 0, 1, 'build:house', [], null, ['count' => 1]);
        $this->assertSame(3, count($this->game->calendar->plans($a->id)));
        $this->game->calendar->cancel($a->id, 0, 1);
        $this->assertSame(['train:soldier'], array_column($this->game->calendar->plans($a->id), 'action'),
            'the build is gone from both its slots');

        // a new plan over a slot of an older one replaces all of the older one
        $this->game->calendar->plan($a->id, 0, 1, 'build:house', [], null, ['count' => 1]);
        $this->game->calendar->plan($a->id, 1, 0, 'farm');
        $this->assertSame([[0, 0, 'train:soldier'], [1, 0, 'farm']], array_map(static fn(array $p): array =>
            [$p['day'], $p['slot'], $p['action']], $this->game->calendar->plans($a->id)));
    }

    public function testAnActionWithDaysFillsSlotsInARow(): void
    {
        $this->play(self::days());
        $a = $this->newEmpire('alice');
        $this->game->calendar->plan($a->id, 0, 0, 'explore');
        $plans = $this->game->calendar->plans($a->id);
        $this->assertSame(2, count($plans), 'explore takes 2 slots');
        $this->assertSame([0, 1], $plans[0]['part_of']);
        $this->refusal('too_far', fn() => $this->game->calendar->plan($a->id, 2, 1, 'explore'));
        $land = array_sum($this->reload($a)->state->land);
        $this->clock->advance(self::DAY);
        $this->game->calendar->advance();
        $this->assertTrue(array_sum($this->reload($a)->state->land) > $land, 'explored at the end of day 1');
    }

    public function testPlannedDealsAndTreatiesAreOfferedAtTheEndOfTheirDay(): void
    {
        $this->play(self::days());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->refusal('plan_it', fn() => $this->game->trade->offer($a->id, $b->id, ['gold' => 10], ['food' => 5]));
        $this->refusal('plan_it', fn() => $this->game->diplomacy->propose($a->id, $b->id, 'peace'));
        $this->refusal('bad_deal', fn() => $this->game->calendar->plan($a->id, 0, 0, 'deal', [], $b->id, ['gives' => ['gold' => 10]]));
        $this->refusal('no_target', fn() => $this->game->calendar->plan($a->id, 0, 0, 'treaty:peace'));
        $this->game->calendar->plan($a->id, 0, 0, 'deal', [], $b->id, ['gives' => ['gold' => 10], 'wants' => ['food' => 5]]);
        $this->game->calendar->plan($a->id, 0, 1, 'treaty:peace', [], $b->id);
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM trade_deals'));
        $this->clock->advance(self::DAY);
        $this->game->calendar->advance();
        $deal = $this->db()->fetchOne('SELECT deal_id, from_id, to_id FROM trade_deals');
        $this->assertTrue($deal !== null && (int)$deal['from_id'] === $a->id && (int)$deal['to_id'] === $b->id, 'the deal is offered');
        $treaty = (int)$this->db()->fetchValue("SELECT treaty_id FROM treaties WHERE status = 'pending' AND empire_a = :a",
            ['a' => $a->id]);
        $this->assertTrue($treaty > 0, 'the treaty is proposed');
        // accepting costs nothing in a calendar game: it can't be planned
        $this->game->diplomacy->accept($b->id, $treaty);
        $this->game->trade->accept($b->id, (int)$deal['deal_id']);
        $this->assertSame('accepted', (string)$this->db()->fetchValue('SELECT status FROM trade_deals WHERE deal_id = :d',
            ['d' => (int)$deal['deal_id']]));
        $this->assertSame('active', (string)$this->db()->fetchValue('SELECT status FROM treaties WHERE treaty_id = :t',
            ['t' => $treaty]));
    }

    public function testTheSchemaChecksManagementAndDays(): void
    {
        $c = self::days();
        $c['management']['aid'] = 1;
        $c['management']['build'] = 11;
        $c['ops'][array_key_first($c['ops'])]['days'] = 0;
        $errors = implode("\n", (new RulesetSchema())->validate($c));
        $this->assertContains('management.aid', $errors);
        $this->assertContains('management.build', $errors);
        $this->assertContains('days', $errors);
    }
}
