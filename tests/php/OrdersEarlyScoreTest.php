<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SideState;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * A side's score before its round's first turn has settled: the ruleset's `score()` is worked out when the side joins, so the rankings do
 * not show 0 until the first settlement, and a round that ends before any turn has settled records those scores in its results and the
 * Hall of Fame. The test ruleset scores 10 for each unit a side has in play; north starts with four units and south with two.
 */
final class OrdersEarlyScoreTest extends OrdersGameCase
{
    private ?FailingScoreRuleset $rules = null;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->rules = new FailingScoreRuleset($config);
    }

    private function failing(bool $on): void
    {
        $this->assertTrue($this->rules !== null);
        $this->rules->fails = $on;
    }

    /** @return list<array<string,mixed>> */
    private function results(): array
    {
        return $this->db()->fetchAll('SELECT name, score, `rank` FROM round_results WHERE round_id = :r ORDER BY `rank`, name', ['r' => $this->round]);
    }

    public function testASideHasItsScoreAsSoonAsItJoins(): void
    {
        $north = $this->join('north');
        $south = $this->join('south');
        $this->assertSame(40, (int)$this->side($north['side'])['score']);
        $this->assertSame(20, (int)$this->side($south['side'])['score']);
        $this->assertSame([40, 20], array_column($this->game->rankings($this->round, 10), 'score'), 'the Rankings page reads the same');
        $this->assertSame(['resolved' => 0], ['resolved' => (int)$this->db()->fetchValue("SELECT COUNT(*) FROM ord_turns WHERE status = 'resolved'")],
            'and no turn has settled');
    }

    public function testAJoiningSideDoesNotChangeTheScoreOfTheOthers(): void
    {
        $north = $this->join('north');
        $this->db()->execute('UPDATE ord_sides SET score = 7 WHERE side_id = :s', ['s' => $north['side']]);
        $this->join('south');
        $this->assertSame(7, (int)$this->side($north['side'])['score'], 'only the side that joined is scored');
    }

    public function testAScoreHookThatFailsDoesNotStopASideJoining(): void
    {
        $this->failing(true);
        $north = $this->join('north');
        $this->assertSame(0, (int)$this->side($north['side'])['score'], 'it keeps 0 until a turn settles');
        $this->assertSame(4, count($north['units']), 'and it has its units');
        $this->assertSame(1, $this->game->sides->countInPlay($this->round));
        $this->failing(false);
        $this->settle();
        $this->assertSame(40, (int)$this->side($north['side'])['score'], 'the settlement scores it');
    }

    public function testARoundThatEndsBeforeTheFirstSettlementRecordsTheRealScores(): void
    {
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->db()->execute('UPDATE ord_sides SET score = 0'); // as a round started before sides were scored on joining stands
        $this->clock->set(self::at(11, 0));
        $this->assertSame(1, $this->game->rounds->endDue());
        $this->assertSame([['Ash', 40, 1], ['Bram', 20, 2]], array_map(static fn(array $r): array => [$r['name'], (int)$r['score'], (int)$r['rank']], $this->results()));
        $honours = $this->db()->fetchAll('SELECT name, value FROM hall_of_fame WHERE round_id = :r AND category = :c ORDER BY `rank`', ['r' => $this->round, 'c' => 'side']);
        $this->assertSame([['Ash', 40], ['Bram', 20]], array_map(static fn(array $r): array => [$r['name'], (int)$r['value']], $honours));
    }

    public function testAnAdminEndingTheRoundEarlyRecordsThemToo(): void
    {
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->db()->execute('UPDATE ord_sides SET score = 0');
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame([40, 20], array_map(static fn(array $r): int => (int)$r['score'], $this->results()));
    }

    public function testARoundEndedAfterASettlementKeepsTheScoresThatSettlementStored(): void
    {
        $north = $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->settle();
        $this->db()->execute('UPDATE ord_sides SET score = 5 WHERE side_id = :s', ['s' => $north['side']]);
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame([20, 5], array_map(static fn(array $r): int => (int)$r['score'], $this->results()), 'the settlement is the one that scores once turns have run');
    }

    public function testAScoreHookThatFailsDoesNotStopTheRoundEnding(): void
    {
        $this->join('north', 'Ash');
        $this->join('south', 'Bram');
        $this->failing(true);
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame('ended', $this->db()->fetchValue('SELECT status FROM rounds WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame([40, 20], array_map(static fn(array $r): int => (int)$r['score'], $this->results()), 'the scores kept from joining stand');
    }
}

/** The test ruleset, whose score hook can be made to fail. */
final class FailingScoreRuleset extends ConfigOrdersRuleset
{
    public bool $fails = false;

    public function score(SideState $side): int
    {
        if ($this->fails) {
            throw new \RuntimeException('no score today');
        }
        return parent::score($side);
    }
}
