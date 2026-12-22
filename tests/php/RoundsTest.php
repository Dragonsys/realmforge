<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameSchedule;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The round lifecycle on the `test` ruleset (tests/rulesets/test.php), against a real database: ending a round
 * (final standings, Hall of Fame, clearing its play data), starting the next on its own, and the daily reset.
 *
 * The ruleset's honours are largest (land), richest (gold) and mightiest (military units); its daily prize is 100
 * gold for each of the top two empires. A new empire has 60 acres, 1000 gold and 10 soldiers.
 */
final class RoundsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 86400;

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
    }

    /**
     * @param array<string,mixed> $changes ruleset changes
     * @param array<string,mixed> $rounds the server's rounds settings
     */
    private function play(array $changes = [], array $rounds = []): void
    {
        $ruleset = new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', $changes));
        $config = ['rounds' => $rounds + (static::$config['rounds'] ?? [])] + static::$config;
        $this->game = new Game($this->db(), $ruleset, $config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    /** @param array<string,mixed> $changes state fields to replace */
    private function setState(Empire $e, array $changes): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($changes): void {
            $x->state = $x->state->with($changes);
        });
    }

    /** @return list<string> the round's public news events, oldest first, without empires being founded */
    private function publicEvents(int $roundId): array
    {
        $events = array_reverse(array_column($this->game->news->feed($roundId, 200), 'event'));
        return array_values(array_filter($events, static fn(string $e): bool => $e !== 'founded'));
    }

    public function testARoundEndsWhenItsTimeIsUpAndKeepsItsResults(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->setState($b, ['land' => ['plains' => 150, 'hills' => 10]]);
        $this->setState($c, ['resources' => ['gold' => 5000, 'food' => 500], 'units' => ['soldier' => 40]]);
        $this->game->alliances->create($a->id, 'Iron Pact', 'IRON');
        $this->game->market->buy($a->id, 'food', 10);
        $scores = $this->db()->fetchAll('SELECT name, score FROM empires ORDER BY score DESC, empire_id');

        $this->assertSame(0, $this->game->rounds->endDue(), 'not yet');
        $this->clock->set(self::T0 + 30 * self::DAY);
        $this->assertSame(1, $this->game->rounds->endDue());

        $this->assertNull($this->game->rounds->current());
        $this->assertFalse($this->game->rounds->end($this->round), 'already ended');
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(array_column($scores, 'name'), array_column($results, 'name'));
        $this->assertSame(array_map('intval', array_column($scores, 'score')), array_column($results, 'score'));
        $this->assertSame([1, 2, 3], array_column($results, 'rank'));
        $alice = $results[array_search('Aliceria', array_column($results, 'name'), true)];
        $this->assertSame(['alice', 60, 'IRON'], [$alice['player'], $alice['details']['land'], $alice['details']['alliance']]);

        $hof = $this->game->rounds->hallOfFame($this->round);
        $this->assertSame(['alliance', 'empire', 'honour.largest', 'honour.mightiest', 'honour.richest'], array_keys($hof));
        $this->assertSame(array_column($scores, 'name'), array_column($hof['empire'], 'name'));
        $this->assertSame([['Iron Pact', 'IRON']], [[$hof['alliance'][0]['name'], $hof['alliance'][0]['details']['tag']]]);
        $this->assertSame(['Bobria', 160], [$hof['honour.largest'][0]['name'], $hof['honour.largest'][0]['value']]);
        $this->assertSame(['Carolria', 5000], [$hof['honour.richest'][0]['name'], $hof['honour.richest'][0]['value']]);
        $this->assertSame(['Carolria', 40], [$hof['honour.mightiest'][0]['name'], $hof['honour.mightiest'][0]['value']]);

        foreach (['empires', 'alliances', 'world_market', 'land_market'] as $table) {
            $this->assertSame(0, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table"), "$table cleared");
        }
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empire_resources'), 'items go with their empire');
        $this->assertSame(['alliance_founded', 'round_ended'], $this->publicEvents($this->round));
        $this->assertSame([['round_id' => $this->round, 'name' => 'Round 1', 'number' => 1, 'ruleset' => 'test', 'starts_at' => self::T0, 'ended_at' => self::T0 + 30 * self::DAY, 'end_reason' => 'time']],
            $this->game->rounds->past());
    }

    public function testTheAdminCanEndARoundEarly(): void
    {
        $this->play();
        $this->newEmpire('alice');
        $this->clock->set(self::T0 + 3 * self::DAY);
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame(self::T0 + 3 * self::DAY, $this->game->rounds->past()[0]['ended_at']);
        $this->assertSame('Aliceria', $this->game->rounds->results($this->round)[0]['name']);
        $this->game->rounds->start('Round 2', 30);
        $this->assertSame('Round 2', $this->game->rounds->current()['name'] ?? null, 'a new round can start at once');
    }

    public function testAnHonourNobodyHoldsIsLeftOut(): void
    {
        $this->play(['honours' => ['hoarder' => 'resource.ore']]);
        $this->newEmpire('alice');
        $this->game->rounds->end($this->round);
        $this->assertSame(['empire'], array_keys($this->game->rounds->hallOfFame($this->round)));
    }

    public function testTheNextRoundStartsOnItsOwnAfterThePause(): void
    {
        $this->play([], ['auto_start' => true, 'pause_hours' => 24, 'days' => 10, 'name' => 'Season {n}']);
        $this->assertNull($this->game->rounds->startDue(), 'a round is running');
        $this->game->rounds->end($this->round);
        $this->clock->set(self::T0 + 23 * 3600);
        $this->assertNull($this->game->rounds->startDue(), 'still in the pause');
        $this->clock->set(self::T0 + 24 * 3600);
        $id = $this->game->rounds->startDue();
        $this->assertSame(['round_id' => $id, 'name' => 'Season 2', 'number' => 2, 'ruleset' => 'test', 'starts_at' => self::T0 + 24 * 3600,
            'ends_at' => self::T0 + 24 * 3600 + 10 * self::DAY], $this->game->rounds->current());
        $this->assertNull($this->game->rounds->startDue());
    }

    public function testWithoutAutoStartTheNextRoundWaitsForTheAdmin(): void
    {
        $this->play([], ['auto_start' => false]);
        $this->game->rounds->end($this->round);
        $this->clock->set(self::T0 + 30 * self::DAY);
        $this->assertNull($this->game->rounds->startDue());
    }

    public function testTheRoundsTaskEndsRoundsAndStartsTheNext(): void
    {
        $this->play([], ['auto_start' => true, 'pause_hours' => 0]);
        $scheduler = GameSchedule::build($this->db(), static::$config, $this->game);
        $this->clock->set(self::T0 + 30 * self::DAY);
        $this->assertSame('success', $scheduler->forceRun('rounds')['status']);
        $this->assertSame('Round 2', $this->game->rounds->current()['name'] ?? null);
    }

    public function testTheDailyPrizeGoesToTheLeaders(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->setState($c, ['land' => ['plains' => 150, 'hills' => 10]]);
        $this->setState($a, ['land' => ['plains' => 100, 'hills' => 10]]);

        $this->assertSame(2, $this->game->daily());
        $gold = fn(Empire $e): int => $this->game->store->load($e->id)?->state->resources['gold'] ?? 0;
        $this->assertSame([1100, 1000, 1100], [$gold($a), $gold($b), $gold($c)]);
        $news = $this->game->news->forSubject($this->round, $c->id, 10)[0];
        $this->assertSame(['daily_prize', ['rank' => 1, 'empire' => 'Carolria']], [$news['event'], $news['params']]);
    }

    public function testNoPrizeWithoutADailyPrize(): void
    {
        $this->play(['daily_prize' => null]);
        $this->newEmpire('alice');
        $this->assertSame(0, $this->game->daily());
    }
}
