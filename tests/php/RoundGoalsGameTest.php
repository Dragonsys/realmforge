<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Round goals in play (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 4), against a real database, on copies of the `test` ruleset
 * with a net worth (one a gold piece), a ranking column (`hoard`: the gold) and a goal of its own: a first-to goal ends the
 * round on the save that reaches it, with that empire as the winner, the reason `goal`, the news, the Hall of Fame and the
 * results; a `best` goal ranks the end (and the rankings) by its measure instead of score. A new human empire has 60 acres,
 * 1000 gold, 500 food and 10 soldiers; an acre is worth 10 score. T0 is 2027-01-15 08:00 UTC.
 */
final class RoundGoalsGameTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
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
     * The test ruleset with a net worth (a gold piece each), a ranking column and a goal of its own.
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['networth'] = ['resources' => ['gold' => 1]];
        $c['ranking_columns'] = ['hoard' => 'resources.gold'];
        $c['round_goals'] = [
            'hoard' => ['name' => 'The hoard', 'description' => 'First to a pile of gold.', 'measure' => 'resource.gold', 'kind' => 'first_to', 'target' => 3000],
            'pile' => ['name' => 'The pile', 'description' => 'First to a pile by the ranking column.', 'measure' => 'hoard', 'kind' => 'first_to'],
            'richest' => ['name' => 'The richest', 'description' => 'Most gold at the end.', 'measure' => 'hoard', 'kind' => 'best'],
        ];
        return array_replace($c, $changes);
    }

    /**
     * Start a round with a goal, and play with it.
     * @param array<string,mixed> $changes
     * @param ?array{key:string, target?:mixed} $goal
     */
    private function play(?array $goal, array $changes = [], int $days = 30): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset(self::config($changes)), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', $days, [], $goal);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function grow(Empire $e, int $acres): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($acres): void {
            $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + $acres] + $x->state->land]);
        });
    }

    private function enrich(Empire $e, int $gold): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($gold): void {
            $x->state = $x->state->with(['resources' => ['gold' => ($x->state->resources['gold'] ?? 0) + $gold] + $x->state->resources]);
        });
    }

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e;
    }

    private function settings(): string
    {
        return (string)$this->db()->fetchValue('SELECT settings FROM rounds WHERE round_id = :id', ['id' => $this->round]);
    }

    // ------------------------------------------------------------------ choosing and storing

    public function testTheGoalIsStoredWithTheRoundAndWordedForTheAdmin(): void
    {
        $this->play(null);
        $this->assertSame(['hoard', 'pile', 'richest', 'first_land', 'first_networth', 'best_networth'], array_column($this->game->roundGoals(), 'key'),
            'the ruleset\'s own, then the engine\'s that fit it');
        $this->assertSame(['The hoard', 'First to a pile of gold.', 'first_to', 3000], array_values(array_intersect_key($this->game->roundGoals()[0],
            array_flip(['name', 'description', 'kind', 'target']))));
        $builtIn = $this->game->roundGoals()[3];
        $this->assertSame(['First to the land', 'The first empire to hold the number of acres you set wins the round at once.', null],
            [$builtIn['name'], $builtIn['description'], $builtIn['target']]);
        $this->assertSame('{}', $this->settings(), 'no goal: nothing stored');
        $this->assertNull($this->game->rounds->goal($this->round));
        $this->assertNull($this->game->roundGoalOf($this->round));

        $this->play(['key' => 'hoard', 'target' => '4500']);
        $this->assertSame('{"goal":{"key":"hoard","measure":"resource.gold","kind":"first_to","target":4500}}', $this->settings());
        $this->assertSame(['key' => 'hoard', 'measure' => 'resource.gold', 'kind' => 'first_to', 'target' => 4500], $this->game->rounds->goal($this->round));
        $this->assertSame(['hoard', 'The hoard', 4500], [$this->game->roundGoalOf($this->round)['key'], $this->game->roundGoalOf($this->round)['name'],
            $this->game->roundGoalOf($this->round)['target']]);
        $this->play(['key' => 'hoard']);
        $this->assertSame(3000, $this->game->rounds->goal($this->round)['target'], 'the goal\'s own default');
        $this->play(['key' => 'richest', 'target' => 99]);
        $this->assertSame(['kind' => 'best', 'target' => null], array_intersect_key($this->game->rounds->goal($this->round), ['kind' => 1, 'target' => 1]));
    }

    public function testABadGoalIsRefusedBeforeTheRoundBegins(): void
    {
        $this->play(null);
        $this->db()->execute('DELETE FROM rounds');
        $e = $this->refusal('bad_round_goal', fn() => $this->game->rounds->start('Round 1', 30, [], ['key' => 'nope']));
        $this->assertContains("'nope' is not a round goal of this ruleset", (string)$e->params['detail']);
        $this->refusal('bad_round_goal', fn() => $this->game->rounds->start('Round 1', 30, [], ['key' => 'first_land']));
        $this->refusal('bad_round_goal', fn() => $this->game->rounds->start('Round 1', 30, [], ['key' => 'first_land', 'target' => 'lots']));
        $this->assertNull($this->db()->fetchValue('SELECT round_id FROM rounds'), 'no round was made');
        $this->assertTrue($this->game->rounds->start('Round 1', 30, [], ['key' => 'first_land', 'target' => 100]) > 0, 'and a good one starts');
    }

    // ------------------------------------------------------------------ a first-to goal

    public function testTheFirstToReachATargetWinsTheRoundOnTheSaveThatReachesIt(): void
    {
        $this->play(['key' => 'first_land', 'target' => 100]);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->grow($b, 20);
        $this->grow($b, 19);                      // 60 + 39 = 99 acres: one short
        $this->assertTrue($this->game->rounds->current() !== null, 'one short: the round goes on');
        $this->assertFalse($this->game->rounds->closed($this->round));
        $this->grow($a, 10);
        $this->clock->advance(3600);
        $this->grow($b, 1);                       // 100 acres
        $this->assertNull($this->game->rounds->current(), 'ended at once, after the commit');
        $past = $this->game->rounds->past();
        $this->assertSame(['goal', self::T0 + 3600], [$past[0]['end_reason'], $past[0]['ended_at']]);

        // the winner first in the results, with the goal in its details
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($results, 'name'));
        $this->assertSame(['first_land', 'first_to', 'land', 100, 100], array_values($results[0]['details']['goal']), 'reached');
        $this->assertSame(['first_land', 'first_to', 'land', 100, 70], array_values($results[1]['details']['goal']), 'and the others\' value');
        // the Hall of Fame
        $fame = $this->game->rounds->hallOfFame($this->round);
        $this->assertSame(['Bobria', 'bob', 'goal', 'first_land'],
            [$fame['winner'][0]['name'], $fame['winner'][0]['player'], $fame['winner'][0]['details']['reason'], $fame['winner'][0]['details']['goal']['key']]);
        $this->assertSame(100, $fame['winner'][0]['details']['goal']['value']);
        // the news and the notice
        $news = array_values(array_filter($this->game->news->feed($this->round), static fn(array $n): bool => $n['event'] === 'round_ended'));
        $this->assertCount(1, $news);
        $this->assertSame(['goal', 'Bobria', 'declared'], [$news[0]['params']['reason'], $news[0]['params']['winner'], $news[0]['params']['placed']]);
        $this->assertSame('Round 1 has ended: an empire reached the goal. Bobria wins.', (new Lang('test'))->t('news.round_ended', $news[0]['params']));
        $notice = (string)$this->db()->fetchValue("SELECT m.body FROM messages m JOIN users u ON u.user_id = m.recipient_id WHERE u.username = 'alice' ORDER BY m.message_id DESC LIMIT 1");
        $this->assertSame('Round 1 has ended: an empire reached the goal. Bobria wins.', $notice);
        $this->assertSame(0, $this->game->rounds->endDue(), 'nothing is left for the scheduler');
    }

    public function testEveryMeasureOfAnEmpireCanBeAGoal(): void
    {
        // resource.<key> from the state
        $this->play(['key' => 'hoard', 'target' => 1500]);
        $a = $this->newEmpire('alice');
        $this->enrich($a, 499);
        $this->assertTrue($this->game->rounds->current() !== null, '1499 gold');
        $this->enrich($a, 1);
        $this->assertNull($this->game->rounds->current());
        $this->assertSame('goal', $this->game->rounds->past()[0]['end_reason']);

        // a ranking column, as saved
        $this->play(['key' => 'pile', 'target' => 1200]);
        $a = $this->newEmpire('alice');
        $this->enrich($a, 199);
        $this->assertTrue($this->game->rounds->current() !== null);
        $this->enrich($a, 1);
        $this->assertSame('goal', $this->game->rounds->past()[0]['end_reason']);

        // net worth, as saved: a gold piece each here
        $this->play(['key' => 'first_networth', 'target' => 1300]);
        $a = $this->newEmpire('alice');
        $this->enrich($a, 299);
        $this->assertTrue($this->game->rounds->current() !== null);
        $this->enrich($a, 1);
        $this->assertSame('goal', $this->game->rounds->past()[0]['end_reason']);

        // score, population, military and unit counts are measures too
        foreach (['score' => [self::config(['round_goals' => ['g' => ['name' => 'S', 'description' => 'S.', 'measure' => 'score', 'kind' => 'first_to']]]), 700],
            'unit.soldier' => [self::config(['round_goals' => ['g' => ['name' => 'S', 'description' => 'S.', 'measure' => 'unit.soldier', 'kind' => 'first_to']]]), 11],
            'military' => [self::config(['round_goals' => ['g' => ['name' => 'S', 'description' => 'S.', 'measure' => 'military', 'kind' => 'first_to']]]), 11]] as $measure => [$config, $target]) {
            $this->db()->execute('DELETE FROM rounds');
            $this->db()->execute('DELETE FROM users');
            $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, $this->dice);
            $this->round = $this->game->rounds->start('Round 1', 30, [], ['key' => 'g', 'target' => $target]);
            $a = $this->newEmpire('alice');
            $this->assertTrue($this->game->rounds->current() !== null, "$measure: not yet");
            if ($measure === 'score') {
                $this->grow($a, 10);                                  // 70 acres: 700 + people
            } else {
                $this->game->empires->change($a->id, static function (Empire $x): void {
                    $x->state = $x->state->with(['units' => ['soldier' => 11] + $x->state->units]);
                });
            }
            $this->assertNull($this->game->rounds->current(), "$measure reached");
            $this->assertSame('goal', $this->game->rounds->past()[0]['end_reason'], $measure);
        }
    }

    public function testWhenTwoEmpiresReachTheTargetTogetherTheFurtherPastItWins(): void
    {
        $this->play(['key' => 'first_land', 'target' => 80]);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->empires->changeAll([$a->id, $b->id], static function (array $e) use ($a, $b): void {
            foreach ([$a->id => 25, $b->id => 30] as $id => $acres) {
                $e[$id]->state = $e[$id]->state->with(['land' => ['plains' => 50 + $acres] + $e[$id]->state->land]);
            }
        });
        $this->assertNull($this->game->rounds->current());
        $this->assertSame(['Bobria', 'Aliceria'], array_column($this->game->rounds->results($this->round), 'name'), 'Bobria has 90 acres, Aliceria 85');
    }

    public function testAGoalReachedAfterTheTimeIsUpLeavesTheEndAsItWas(): void
    {
        $this->play(['key' => 'first_land', 'target' => 100], [], 1);
        $a = $this->newEmpire('alice');
        $this->clock->advance(self::DAY + 5);
        $this->grow($a, 100);                      // too late: the round's time was up
        $this->assertSame(1, $this->game->rounds->endDue());
        $past = $this->game->rounds->past()[0];
        $this->assertSame('time', $past['end_reason']);
        $this->assertFalse(isset($this->game->rounds->hallOfFame($this->round)['winner']), 'no winner declared');
    }

    public function testAnEmpireThatFellDoesNotWinAndTheGoalNeedsAnEmpireInPlay(): void
    {
        $this->play(['key' => 'hoard', 'target' => 2000], ['defeat' => ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']]]]);
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        // alice has the gold, but loses her last acre in the same change: she falls and does not win
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => [], 'resources' => ['gold' => 5000] + $x->state->resources]);
        });
        $this->assertTrue($this->game->rounds->current() !== null, 'a fallen empire wins nothing');
        $this->assertFalse($this->game->rounds->closed($this->round));
        $bob = $this->game->store->forPlayer($this->round, (int)$this->db()->fetchValue("SELECT user_id FROM users WHERE username = 'bob'"));
        $this->enrich($bob ?? throw new \LogicException('gone'), 1000);
        $this->assertNull($this->game->rounds->current(), 'the empire still in play wins');
        $this->assertSame('Bobria', $this->game->rounds->results($this->round)[0]['name']);
    }

    // ------------------------------------------------------------------ a best goal

    public function testABestGoalRanksTheEndAndTheRankingsByItsMeasure(): void
    {
        $this->play(['key' => 'richest']);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->grow($a, 100);                       // the higher score
        $this->enrich($b, 4000);                    // the most gold
        $this->assertSame(['Aliceria', 'Bobria'], array_column($this->game->rankings($this->round, 10, 'score'), 'name'), 'by score');
        $this->assertSame(['Bobria', 'Aliceria'], array_column($this->game->rankings($this->round, 10, ''), 'name'), 'by default: the goal\'s measure');
        $this->assertTrue($this->game->rounds->current() !== null, 'a best goal does not end the round early');
        $this->clock->set(self::T0 + 30 * self::DAY);
        $this->assertSame(1, $this->game->rounds->endDue());
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($results, 'name'));
        $this->assertSame([5000, 1000], [$results[0]['details']['goal']['value'], $results[1]['details']['goal']['value']]);
        $this->assertSame('time', $this->game->rounds->past()[0]['end_reason']);
        $fame = $this->game->rounds->hallOfFame($this->round);
        $this->assertFalse(isset($fame['winner']), 'nobody is declared the winner: the standings say it');
        $this->assertSame([['Bobria', 5000, 'hoard'], ['Aliceria', 1000, 'hoard']],
            array_map(static fn(array $f): array => [$f['name'], $f['value'], $f['details']['ranked_by']], $fame['empire']));
        $news = array_values(array_filter($this->game->news->feed($this->round), static fn(array $n): bool => $n['event'] === 'round_ended'));
        $this->assertSame('Bobria', $news[0]['params']['winner'], 'the news names the first place');
    }

    public function testWithoutAGoalTheEndIsRankedByScoreAsBefore(): void
    {
        $this->play(null);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->grow($a, 100);
        $this->enrich($b, 4000);
        $this->assertSame(['Aliceria', 'Bobria'], array_column($this->game->rankings($this->round, 10, ''), 'name'));
        $this->clock->set(self::T0 + 30 * self::DAY);
        $this->game->rounds->endDue();
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Aliceria', 'Bobria'], array_column($results, 'name'));
        $this->assertFalse(isset($results[0]['details']['goal']));
        $this->assertFalse(isset($this->game->rounds->hallOfFame($this->round)['empire'][0]['details']['ranked_by']));
    }

    public function testABestNetWorthGoalOfTheEngineRanksByNetWorth(): void
    {
        $this->play(['key' => 'best_networth']);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->grow($a, 100);
        $this->enrich($b, 1000);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($this->game->rankings($this->round, 10, ''), 'name'));
        $this->game->rounds->end($this->round);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($this->game->rounds->results($this->round), 'name'));
        $this->assertSame('networth', $this->game->rounds->hallOfFame($this->round)['empire'][0]['details']['ranked_by']);
    }

    public function testTheGoalIsFixedForTheRoundWhateverTheRulesetSaysLater(): void
    {
        $this->play(['key' => 'hoard', 'target' => 1500]);
        $a = $this->newEmpire('alice');
        // the same round on a ruleset that no longer has the goal: the round's stored goal still holds
        $later = new Game($this->db(), new ConfigRuleset(self::config(['round_goals' => ['other' => ['name' => 'O', 'description' => 'O.',
            'measure' => 'land', 'kind' => 'first_to']]])), static::$config, $this->clock, $this->dice);
        $later->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['resources' => ['gold' => 2000] + $x->state->resources]);
        });
        $this->assertNull($later->rounds->current());
        $this->assertSame('goal', $later->rounds->past()[0]['end_reason']);
        $this->assertSame('Hoard', $later->roundGoalOf($this->round)['name'], 'a goal the ruleset lost keeps its key as its name');
    }
}
