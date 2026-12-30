<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Engine\ActionContext;
use RealmForge\Engine\ActionResult;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\RoundEnd;
use RealmForge\Engine\World;
use RealmForge\Core\Random;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Rounds that end from play (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 1), against a real database, on copies of the
 * `test` ruleset: an action that ends the round, "N or fewer remain", closing joining, late joiners, a set end day and
 * the news fixes. A new human empire has 60 acres, 1000 gold, 500 food and 10 soldiers. T0 is 2027-01-15 08:00 UTC.
 */
final class RoundEndTest extends DbTestCase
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
     * The test ruleset with a `round` section, and no land as a fall (restarts allowed, keeping nothing).
     * @param array<string,mixed> $round
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $round = [], array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['defeat'] = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]];
        $c['round'] = $round;
        return array_replace($c, $changes);
    }

    /** @param ConfigRuleset|array<string,mixed> $ruleset */
    private function play(ConfigRuleset|array $ruleset, int $days = 30, array $settings = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $ruleset = is_array($ruleset) ? new ConfigRuleset($ruleset) : $ruleset;
        $this->game = new Game($this->db(), $ruleset, ['rounds' => $settings + (static::$config['rounds'] ?? [])] + static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', $days);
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

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e;
    }

    private function strip(Empire $e): Empire
    {
        return $this->game->empires->change($e->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
    }

    /** Give the empire acres of plains, so it ranks higher (10 score an acre). */
    private function grow(Empire $e, int $acres): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($acres): void {
            $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + $acres] + $x->state->land]);
        });
    }

    /** @return list<string> every notice the player has been sent, oldest first */
    private function notices(string $username): array
    {
        return array_column($this->db()->fetchAll(
            'SELECT m.body FROM messages m JOIN users u ON u.user_id = m.recipient_id
             WHERE u.username = :u AND m.sender_id IS NULL ORDER BY m.message_id', ['u' => $username]), 'body');
    }

    /** A ruleset with one action, `claim`, that ends the round for the one who does it. */
    private function claimRuleset(array $round = [], string $winner = 'self'): ConfigRuleset
    {
        return new class (self::config($round, ['ruleset_actions' => ['claim' => ['params' => [], 'turns' => 1, 'in_protection' => true]]]), $winner)
            extends ConfigRuleset {
            public function __construct(array $config, private string $winner)
            {
                parent::__construct($config);
            }

            public function perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $context): ActionResult
            {
                $out = new ActionResult($self, $target);
                return $out->endRound($this->winner === 'none' ? null : (is_numeric($this->winner) ? (int)$this->winner : $this->winner), 'claimed')->endRound('target', 'ignored');
            }
        };
    }

    // ------------------------------------------------------------------ ending from play

    public function testAnActionsEndClosesAndEndsTheRoundAtOnce(): void
    {
        $this->play($this->claimRuleset());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->grow($a, 100);
        $this->clock->advance(3600);
        $this->game->actions->perform($b->id, 'claim', null, []);
        $this->assertNull($this->game->rounds->current(), 'ended after the commit, not left for the scheduler');
        $past = $this->game->rounds->past();
        $this->assertSame(['claimed', self::T0 + 3600], [$past[0]['end_reason'], $past[0]['ended_at']]);
        $results = $this->game->rounds->results($this->round);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($results, 'name'), 'the declared winner first, however low its score');
        $this->assertTrue($results[0]['score'] < $results[1]['score']);
        $fame = $this->game->rounds->hallOfFame($this->round);
        $this->assertTrue(isset($fame['winner']) && isset($fame['empire']));
        $this->assertSame(['Bobria', 'bob', 1, 'claimed'],
            [$fame['winner'][0]['name'], $fame['winner'][0]['player'], $fame['winner'][0]['rank'], $fame['winner'][0]['details']['reason']]);
        $news = array_values(array_filter($this->game->news->feed($this->round), static fn(array $n): bool => $n['event'] === 'round_ended'));
        $this->assertCount(1, $news);
        $this->assertSame(['Round 1', 'claimed', 'Bobria', 'declared'],
            [$news[0]['params']['round'], $news[0]['params']['reason'], $news[0]['params']['winner'], $news[0]['params']['placed']]);
        $this->assertSame('Round 1 has ended: Claimed. Bobria wins.', (new Lang('test'))->t('news.round_ended', $news[0]['params']));
        $this->assertSame(0, $this->game->rounds->endDue(), 'the backstop finds nothing left');
    }

    public function testTheRoundIsClosedInsideTheActionsTransaction(): void
    {
        $this->play($this->claimRuleset());
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $seen = null;
        $this->db()->transaction(function () use ($a, &$seen): void {
            $this->game->actions->perform($a->id, 'claim', null, []);
            $round = $this->game->rounds->current();
            $seen = [$round !== null && $this->game->rounds->isOpen($round), $this->game->rounds->closed($this->round)];
        });
        $this->assertSame([false, true], $seen, 'closed at once: isOpen() is false inside the transaction');
        $this->assertTrue($this->game->rounds->current() !== null, 'ending clears play data, so it waits for the commit');
        $this->assertSame(1, $this->game->rounds->endDue());
        $this->assertSame('claimed', $this->game->rounds->past()[0]['end_reason']);
    }

    public function testASecondEndIsIgnoredAndTheFirstWins(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->clock->advance(600);
        $r = $this->game->rounds;
        $this->assertTrue($r->close($this->round, $a->id, 'first'));
        $this->clock->advance(600);
        $this->assertFalse($r->close($this->round, $b->id, 'second'));
        $this->assertTrue($r->closed($this->round));
        $this->assertSame(1, $r->endDue());
        $this->assertSame('first', $r->past()[0]['end_reason']);
        $this->assertSame('Aliceria', $r->results($this->round)[0]['name']);
        $this->assertSame(self::T0 + 600, $r->past()[0]['ended_at'] - 600, 'it ended when the first end was found');
    }

    public function testEveryPlayerIsToldHoweverTheRoundEnds(): void
    {
        $this->play(self::config());
        $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->newEmpire('carol');
        $this->strip($b);
        $this->game->players->register('dave', 'dave@example.test', 'password-123'); // no empire: not told
        $this->clock->set(self::T0 + 30 * self::DAY);
        $this->assertSame(1, $this->game->rounds->endDue());
        foreach (['alice', 'bob', 'carol'] as $player) {
            $last = array_slice($this->notices($player), -1)[0];
            $this->assertSame('Round 1 has ended: its time was up. Aliceria takes first place.', $last, $player);
        }
        $this->assertSame([], $this->notices('dave'));
        $news = array_column($this->game->news->feed($this->round), 'event');
        $this->assertTrue(in_array('round_ended', $news, true));
        $this->assertSame('time', $this->game->rounds->past()[0]['end_reason']);
        // the admin's own end
        $this->play(self::config());
        $this->newEmpire('erin');
        $this->game->rounds->end($this->round);
        $this->assertSame(['Round 1 has ended: the administrator ended it. Erinria takes first place.'], $this->notices('erin'));
        $this->assertFalse(isset($this->game->rounds->hallOfFame($this->round)['winner']), 'no winner entry without a declared winner');
    }

    public function testAWinnerThatIsNotInTheRoundIsARulesetBug(): void
    {
        $this->play($this->claimRuleset(winner: '999999'));
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $e = $this->assertThrows(\LogicException::class, fn() => $this->game->actions->perform($a->id, 'claim', null, []));
        $this->assertContains('must be an empire of it', $e->getMessage());
        $this->assertFalse($this->game->rounds->closed($this->round), 'nothing was kept');
    }

    public function testAnEndWithNoWinnerHasNone(): void
    {
        $this->play($this->claimRuleset(winner: 'none'));
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->game->actions->perform($a->id, 'claim', null, []);
        $this->assertNull($this->game->rounds->current());
        $this->assertFalse(isset($this->game->rounds->hallOfFame($this->round)['winner']));
        $this->assertSame('first', array_values(array_filter($this->game->news->feed($this->round),
            static fn(array $n): bool => $n['event'] === 'round_ended'))[0]['params']['placed']);
    }

    public function testAnOutcomeAndADailyItemMayEndTheRound(): void
    {
        $ruleset = new class (self::config()) extends ConfigRuleset {
            public bool $endDaily = false;

            public function battleOutcome(string $type, array $battle, float $share, EmpireState $attacker, EmpireState $defender): array
            {
                $out = parent::battleOutcome($type, $battle, $share, $attacker, $defender);
                $out['end_round'] = ['winner' => 'attacker', 'reason' => 'conquest'];
                return $out;
            }

            public function daily(World $world, array $empires, Random $random): array
            {
                return $this->endDaily ? [['event' => 'daily_prize', 'empire' => array_key_first($empires), 'params' => ['rank' => 1],
                    'end_round' => ['winner' => array_key_first($empires), 'reason' => 'crowned']]] : [];
            }
        };
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->game->combat->attack($a->id, $b->id, 'raid', ['soldier' => 10]);
        $this->assertNull($this->game->rounds->current());
        $this->assertSame(['conquest', 'Aliceria'], [$this->game->rounds->past()[0]['end_reason'], $this->game->rounds->results($this->round)[0]['name']]);

        $this->play($ruleset);
        $ruleset->endDaily = true;
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->game->daily();
        $this->assertNull($this->game->rounds->current(), 'a daily item ended it, and the run stopped');
        $this->assertSame(['crowned', 'Aliceria'], [$this->game->rounds->past()[0]['end_reason'], $this->game->rounds->results($this->round)[0]['name']]);
        $this->assertFalse($a->id === 0);
    }

    public function testEndRoundIsCheckedWhenTheRulesetMakesIt(): void
    {
        $r = new ActionResult(new EmpireState());
        $this->assertSame(['winner' => 'self', 'reason' => 'x'], $r->endRound('self', 'x')->endRound(null, 'y')->endRound ?? null, 'the first one stays');
        $this->assertThrows(\InvalidArgumentException::class, fn() => (new ActionResult(new EmpireState()))->endRound('them', 'x'));
        $this->assertThrows(\InvalidArgumentException::class, fn() => (new ActionResult(new EmpireState()))->endRound(1, 'Not A Key'));
        $this->assertThrows(\LogicException::class, fn() => RoundEnd::parse(['winner' => 'bogus', 'reason' => 'x'], ['self' => $this->fake()]));
        $this->assertSame(['winner' => 7, 'reason' => 'x'], RoundEnd::parse(['winner' => 'self', 'reason' => 'x'], ['self' => $this->fake(7)]));
        $this->assertNull(RoundEnd::parse(null, []));
    }

    private function fake(int $id = 1): Empire
    {
        return new Empire($id, 1, 1, 'Fake', new EmpireState());
    }

    // ------------------------------------------------------------------ N or fewer remain

    public function testTheRoundEndsWhenFewRemainAndTheBestScoreWins(): void
    {
        $this->play(self::config(['end' => ['remaining' => 1]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->grow($c, 100);
        $this->strip($a);
        $this->assertTrue($this->game->rounds->current() !== null, 'two remain: the round goes on');
        $this->clock->advance(60);
        $this->strip($c); // the best score falls: the one left wins
        $this->assertNull($this->game->rounds->current(), 'ended in the change that brought the last rival down');
        $results = $this->game->rounds->results($this->round);
        $this->assertSame('Bobria', $results[0]['name'], 'the empire still in play comes first');
        $this->assertSame('remaining', $this->game->rounds->past()[0]['end_reason']);
        $this->assertSame('Bobria', $this->game->rounds->hallOfFame($this->round)['winner'][0]['name']);
        $this->assertTrue(in_array('Round 1 has ended: too few empires were left in play. Bobria wins.', $this->notices('alice'), true));
        $this->assertSame($b->id, $results[0]['subject_id']);
    }

    public function testTheDefaultWinnerIsTheBestScoreAmongThoseInPlay(): void
    {
        $ruleset = new ConfigRuleset(self::config(['end' => ['remaining' => 2]]));
        $live = [1 => ['state' => new EmpireState(), 'score' => 10, 'networth' => 0, 'name' => 'A'],
            2 => ['state' => new EmpireState(), 'score' => 30, 'networth' => 0, 'name' => 'B'],
            3 => ['state' => new EmpireState(), 'score' => 30, 'networth' => 0, 'name' => 'C']];
        $this->assertSame(['winner' => 2, 'reason' => 'remaining'], $ruleset->fewRemain($live, new World(), $this->dice), 'ties go to the older');
        $this->assertSame(['winner' => null, 'reason' => 'remaining'], $ruleset->fewRemain([], new World(), $this->dice));
    }

    public function testARoundThatBeganWithOneEmpireDoesNotEndAtOnce(): void
    {
        $this->play(self::config(['end' => ['remaining' => 1]]));
        $a = $this->newEmpire('alice');
        $this->strip($a);
        $this->assertTrue($this->game->rounds->current() !== null, 'one empire founded: min_started is 2');
        $this->game->daily();
        $this->assertTrue($this->game->rounds->current() !== null);
        // with min_started 1 it ends, with nobody to win
        $this->play(self::config(['end' => ['remaining' => 1, 'min_started' => 1]]));
        $a = $this->newEmpire('alice');
        $this->strip($a);
        $this->assertNull($this->game->rounds->current());
    }

    public function testNothingEndsWhileNobodyHasLeftPlay(): void
    {
        $this->play(self::config(['end' => ['remaining' => 2]]));
        $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->game->daily();
        $this->assertTrue($this->game->rounds->current() !== null, 'two in play and nobody out: nothing remains of a loss');
    }

    public function testARulesetMayGoOnAndEndLaterFromTheDailyRun(): void
    {
        $ruleset = new class (self::config(['end' => ['remaining' => 2]])) extends ConfigRuleset {
            public int $asked = 0;
            public bool $finish = false;

            public function fewRemain(array $live, World $world, Random $random): ?array
            {
                $this->asked++;
                return $this->finish ? ['winner' => array_key_last($live), 'reason' => 'final_battle'] : null;
            }
        };
        $this->play($ruleset);
        $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $c = $this->newEmpire('carol');
        $this->strip($c);
        $this->assertSame(1, $ruleset->asked, 'asked after the fall');
        $this->assertTrue($this->game->rounds->current() !== null, 'null: the round goes on');
        $this->game->daily();
        $this->assertSame(2, $ruleset->asked, 'and again in the daily run');
        $this->assertTrue($this->game->rounds->current() !== null);
        $ruleset->finish = true;
        $this->game->daily();
        $this->assertNull($this->game->rounds->current());
        $this->assertSame(['final_battle', 'Bobria'], [$this->game->rounds->past()[0]['end_reason'], $this->game->rounds->results($this->round)[0]['name']]);
        $this->assertSame($b->id, $this->game->rounds->results($this->round)[0]['subject_id']);
    }

    // ------------------------------------------------------------------ asking in the last days

    /**
     * A test ruleset that counts how often fewRemain() is asked, and answers null until told to finish.
     * @param array<string,mixed> $end the `round.end` section
     */
    private static function counting(array $end): ConfigRuleset
    {
        return new class (self::config(['end' => $end])) extends ConfigRuleset {
            public int $asked = 0;
            public int $seen = 0;
            public bool $finish = false;

            public function fewRemain(array $live, World $world, Random $random): ?array
            {
                $this->asked++;
                $this->seen = count($live);
                return $this->finish ? ['winner' => array_key_first($live), 'reason' => 'finale'] : null;
            }
        };
    }

    public function testWithoutDaysLeftTheLastDaysAskNothingWhileManyRemain(): void
    {
        $ruleset = self::counting(['remaining' => 1]);
        $this->play($ruleset);
        foreach (['alice', 'bob', 'carol'] as $name) {
            $this->newEmpire($name);
        }
        $this->clock->set(self::T0 + 29 * self::DAY);
        $this->game->daily();
        $this->assertSame(0, $ruleset->asked, 'the option is off: three in play, so nobody is asked');
        $this->assertSame(['remaining' => 1, 'min_started' => 2, 'days_left' => null], $ruleset->roundRules()['end']);
    }

    public function testDaysLeftAsksOnlyOnceTheRoundIsCloseToItsEnd(): void
    {
        $ruleset = self::counting(['days_left' => 3]);
        $this->play($ruleset);
        foreach (['alice', 'bob', 'carol', 'dave'] as $name) {
            $this->newEmpire($name);
        }
        $this->clock->set(self::T0 + 10 * self::DAY);
        $this->game->daily();
        $this->assertSame(0, $ruleset->asked, '20 days left: too early');
        $this->clock->set(self::T0 + 26 * self::DAY);
        $this->game->daily();
        $this->assertSame(0, $ruleset->asked, '4 days left: still too early');
        $this->clock->set(self::T0 + 27 * self::DAY);
        $this->game->daily();
        $this->assertSame(1, $ruleset->asked, 'exactly 3 days left: asked, with all four in play');
        $this->assertSame(4, $ruleset->seen);
        $this->assertTrue($this->game->rounds->current() !== null, 'null: the round goes on');
    }

    public function testARulesetThatGoesOnIsAskedAgainEachDayWithoutSideEffects(): void
    {
        $ruleset = self::counting(['days_left' => 4]);
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->newEmpire('carol');
        $score = $this->count('SELECT score FROM empires WHERE empire_id = :e', ['e' => $a->id]);
        foreach ([26, 27, 28] as $day) {
            $this->clock->set(self::T0 + $day * self::DAY);
            $this->game->daily();
        }
        $this->assertSame(3, $ruleset->asked, 'once for each daily run');
        $this->assertTrue($this->game->rounds->current() !== null);
        $this->assertSame($score, $this->count('SELECT score FROM empires WHERE empire_id = :e', ['e' => $a->id]));
        $this->assertSame(['active', null], [$this->db()->fetchValue('SELECT status FROM rounds WHERE round_id = :r', ['r' => $this->round]),
            $this->db()->fetchValue('SELECT end_reason FROM rounds WHERE round_id = :r', ['r' => $this->round])]);
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM news WHERE event = 'round_ended'"), 'asking posted no round-ending news');
        $ruleset->finish = true;
        $this->clock->set(self::T0 + 29 * self::DAY);
        $this->game->daily();
        $this->assertNull($this->game->rounds->current());
        $this->assertSame('finale', $this->game->rounds->past()[0]['end_reason']);
    }

    public function testDaysLeftIgnoresMinStartedAndHowManyHaveFallen(): void
    {
        $ruleset = self::counting(['days_left' => 2, 'remaining' => 1, 'min_started' => 5]);
        $this->play($ruleset);
        $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->clock->set(self::T0 + 20 * self::DAY);
        $this->game->daily();
        $this->assertSame(0, $ruleset->asked, 'early: min_started 5 keeps the ordinary check quiet');
        $this->clock->set(self::T0 + 29 * self::DAY);
        $this->game->daily();
        $this->assertSame(1, $ruleset->asked, 'late: asked although only two began and nobody fell');
    }

    public function testAFallInTheLastDaysAsksWithManyStillInPlay(): void
    {
        $ruleset = self::counting(['days_left' => 3, 'remaining' => 1]);
        $this->play($ruleset);
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->newEmpire('carol');
        $this->newEmpire('dave');
        $this->strip($a);
        $this->assertSame(0, $ruleset->asked, 'early in the round three are in play: not asked');
        $this->clock->set(self::T0 + 28 * self::DAY);
        $this->strip($b);
        $this->assertSame(1, $ruleset->asked, 'in the last days a fall asks although two remain');
        $this->assertSame(2, $ruleset->seen);
    }

    public function testDaysLeftNeedsARoundThatIsStillOpenAndHasAnEnd(): void
    {
        $ruleset = self::counting(['days_left' => 5]);
        $this->play($ruleset);
        $this->newEmpire('alice');
        $this->newEmpire('bob');
        $inLastDays = new \ReflectionMethod($this->game->roundEnd, 'inLastDays');
        $this->assertFalse($inLastDays->invoke($this->game->roundEnd, 999_999, 5), 'a round with no end date is never in its last days');
        $this->assertFalse($inLastDays->invoke($this->game->roundEnd, $this->round, null), 'off');
        $this->clock->set(self::T0 + 40 * self::DAY);
        $this->game->roundEnd->checkRemaining($this->round);
        $this->assertSame(0, $ruleset->asked, 'a round past its date is closed, and nobody is asked');
    }

    // ------------------------------------------------------------------ closing joining

    public function testJoiningClosesBelowANumberOnceTheRoundHadThatMany(): void
    {
        $this->play(self::config(['join' => ['close_below' => 3]]));
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->assertNull($this->game->roundEnd->joinClosed($this->round), 'two founded: the round has not filled');
        $this->newEmpire('carol');
        $this->assertNull($this->game->roundEnd->joinClosed($this->round), 'three in play');
        $this->strip($a);
        $this->assertTrue($this->game->roundEnd->joinClosed($this->round) !== null, 'filled to three, and two are in play now');
        $erin = $this->game->players->register('erin', 'erin@example.test', 'password-123');
        $e = $this->refusal('join_closed', fn() => $this->game->empires->create($this->round, $erin, 'Erinria', ['race' => 'human']));
        $this->assertSame(['why' => 'few', 'n' => 3], $e->params);
        $this->assertSame('New empires can no longer join this round: fewer than 3 empires are still in play.',
            (new Lang('test'))->t('error.join_closed', $e->params));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM empires WHERE user_id = :u', ['u' => $erin]));
    }

    private function count(string $sql, array $params = []): int
    {
        return (int)$this->db()->fetchValue($sql, $params);
    }

    public function testAnEarlyRoundWithFewEmpiresIsNeverClosedForTooFew(): void
    {
        $this->play(self::config(['join' => ['close_below' => 5]]));
        $this->assertNull($this->game->roundEnd->joinClosed($this->round), 'an empty round must be joinable');
        $this->newEmpire('alice');
        $this->assertNull($this->game->roundEnd->joinClosed($this->round));
    }

    public function testJoiningClosesInTheLastDays(): void
    {
        $this->play(self::config(['join' => ['close_days_left' => 3]]), 30);
        $this->newEmpire('alice');
        $this->clock->set(self::T0 + 26 * self::DAY + 3600);
        $this->assertNull($this->game->roundEnd->joinClosed($this->round), 'three days and 23 hours left');
        $this->clock->set(self::T0 + 27 * self::DAY);
        $bob = $this->game->players->register('bob', 'bob@example.test', 'password-123');
        $e = $this->refusal('join_closed', fn() => $this->game->empires->create($this->round, $bob, 'Bobria', ['race' => 'human']));
        $this->assertSame(['why' => 'days_left', 'n' => 3], $e->params);
        $this->assertSame('New empires can no longer join this round: it has 3 days or fewer left.',
            (new Lang('test'))->t('error.join_closed', $e->params));
    }

    public function testTheNewEmpirePageSaysWhyJoiningIsClosed(): void
    {
        $page = function (array $round): string {
            $this->play(self::config($round));
            $session = new Session();
            $auth = new PlayerAuth($session, $this->game->players);
            $lang = new Lang('test');
            $view = new View(['config' => static::$config, 'csrf' => new Csrf($session), 'ruleset' => [], 'gameName' => 'Test',
                'admin' => false, 'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
                'moduleLinks' => [], 'adminLinks' => []]);
            $auth->signIn($this->game->players->register('cat', 'cat@example.test', 'password-123'));
            return (new GameController($view, $this->game, $auth, new Csrf($session), $session, $lang))->show();
        };
        $closed = $page(['join' => ['close_days_left' => 365]]);
        $this->assertContains('New empires can no longer join this round: it has 365 days or fewer left.', $closed);
        $this->assertNotContains('action="/empire/new"', $closed);
        $this->assertContains('action="/empire/new"', $page([]), 'open as before without the setting');
    }

    public function testWithoutRoundSettingsJoiningIsAlwaysOpen(): void
    {
        $this->play(self::config());
        $this->clock->set(self::T0 + 29 * self::DAY);
        $this->assertNull($this->game->roundEnd->joinClosed($this->round));
        $this->assertSame(['end' => ['remaining' => null, 'min_started' => 2, 'days_left' => null],
            'join' => ['close_below' => null, 'close_days_left' => null, 'late' => ['after_day' => 0, 'scale' => [], 'floor' => 0.0]],
            'ends_on_day' => null, 'min_days' => 14, 'names' => []], $this->game->ruleset->roundRules());
        $e = $this->newEmpire('alice');
        $this->assertSame(1000, $e->state->resources['gold'], 'no late scaling');
    }

    // ------------------------------------------------------------------ late joiners

    public function testALateJoinerStartsWithLessDownToTheFloor(): void
    {
        $late = ['after_day' => 3, 'scale' => ['gold' => 0.9, 'soldier' => 0.5], 'floor' => 0.5];
        $this->play(self::config(['join' => ['late' => $late]]));
        $gold = fn(Empire $e): int => $e->state->resources['gold'];
        $day1 = $this->newEmpire('alice');
        $this->assertSame([1000, 10], [$gold($day1), $day1->state->units['soldier']], 'day 1');
        $this->clock->set(self::T0 + 2 * self::DAY);
        $this->assertSame(1000, $gold($this->newEmpire('bob')), 'day 3 is not late');
        $this->clock->set(self::T0 + 3 * self::DAY);
        $day4 = $this->newEmpire('carol');
        $this->assertSame([900, 5], [$gold($day4), $day4->state->units['soldier']], 'day 4: one day late, and a unit scaled too');
        $this->clock->set(self::T0 + 4 * self::DAY);
        $this->assertSame(810, $gold($this->newEmpire('dave')), 'day 5: two days late, 0.9 twice');
        $this->clock->set(self::T0 + 20 * self::DAY);
        $last = $this->newEmpire('erin');
        $this->assertSame([500, 5], [$gold($last), $last->state->units['soldier']], 'the floor holds: never below half');
        $this->assertSame($last->score, $this->game->ruleset->score($last->state), 'the score follows the start state');
    }

    public function testARestartIsNotALateJoin(): void
    {
        $this->play(self::config(['join' => ['late' => ['after_day' => 1, 'scale' => ['gold' => 0.5], 'floor' => 0.1]]]));
        $a = $this->newEmpire('alice'); // day 1: not late
        $this->assertSame(1000, $a->state->resources['gold']);
        $this->clock->set(self::T0 + 9 * self::DAY);
        $a = $this->strip($a);
        $again = $this->game->defeat->restart($a->id, ['race' => 'human']);
        $this->assertSame(1000, $again->state->resources['gold'], 'a fresh start is the ruleset\'s newEmpire(), not a late one');
        $late = $this->newEmpire('bob');
        $this->assertSame(100, $late->state->resources['gold'], 'a new empire on day 10 is late (the floor, 0.1)');
    }

    public function testTheLateHookSeesTheRoundsDay(): void
    {
        $ruleset = new class (self::config()) extends ConfigRuleset {
            /** @var list<int> */
            public array $days = [];

            public function lateStart(EmpireState $state, int $day): EmpireState
            {
                $this->days[] = $day;
                return $state->with(['resources' => ['gold' => $day * 100] + $state->resources]);
            }
        };
        $this->play($ruleset);
        $this->clock->set(self::T0 + 4 * self::DAY);
        $e = $this->newEmpire('alice');
        $this->assertSame([5], $ruleset->days);
        $this->assertSame(500, $e->state->resources['gold']);
    }

    // ------------------------------------------------------------------ a set end day

    public function testTheSetDayMathsAcrossMonthEnds(): void
    {
        $at = static fn(string $when): int => (int)strtotime($when . ' UTC');
        $end = static fn(string $from, int $day, int $min): string => gmdate('Y-m-d H:i', RoundEnd::endOfSetDay(strtotime($from . ' UTC'), $day, $min));
        $this->assertSame('2027-02-11 00:00', $end('2027-01-15 08:00', 10, 14), 'Jan 10 is behind, Feb 10 ends at the start of the 11th');
        $this->assertSame('2027-01-21 00:00', $end('2027-01-01 00:00', 20, 14), 'the end of Jan 20 is 19 days on');
        $this->assertSame('2027-03-21 00:00', $end('2027-01-10 12:00', 20, 42), 'min_days pushes it past the end of Feb 20');
        $this->assertSame('2027-03-01 00:00', $end('2027-01-31 12:00', 28, 1), 'the end of Feb 28, not a leap year');
        $this->assertSame('2028-02-29 00:00', $end('2028-01-31 12:00', 28, 1), 'the end of Feb 28 in a leap year is Feb 29');
        $this->assertSame('2027-02-06 00:00', $end('2026-12-28 09:00', 5, 14), 'across the new year: Jan 6 is under 14 days away');
        $this->assertSame('2027-01-06 00:00', $end('2026-12-20 09:00', 5, 14), 'across the new year');
        $this->assertSame('2027-01-02 00:00', $end('2026-12-31 23:59', 1, 1), 'the day itself, a day or more away');
        $this->assertSame('2027-01-15 00:00', $end('2027-01-01 00:00', 14, 14), 'exactly min_days away counts');
        $this->assertSame('2027-02-15 00:00', $end('2027-01-01 00:00:01', 14, 14), 'a second short does not');
        $this->assertSame(RoundEnd::endOfSetDay($at('2027-01-15 08:00'), 10, 14) - $at('2027-01-15 08:00') >= 14 * self::DAY, true);
    }

    public function testARoundTakesItsLengthFromTheSetDay(): void
    {
        $this->play(self::config(['ends_on_day' => 10, 'min_days' => 20]), 5);
        $this->assertSame(strtotime('2027-02-11 00:00 UTC'), $this->game->rounds->current()['ends_at'] ?? 0, 'days 5 is not used');
        $this->assertSame(strtotime('2027-02-11 00:00 UTC'), $this->game->rounds->plannedEnd());
        $this->clock->set(self::T0 + 40 * self::DAY);
        $this->assertSame(1, $this->game->rounds->endDue());
        // an auto-started round takes it too
        $this->clock->set(self::T0);
        $this->play(self::config(['ends_on_day' => 10, 'min_days' => 20]), 5, ['auto_start' => true, 'pause_hours' => 0, 'days' => 3]);
        $this->clock->set(self::T0 + 60 * self::DAY);
        $this->game->rounds->endDue();
        $next = $this->game->rounds->startDue();
        $this->assertTrue($next !== null);
        $this->assertSame(strtotime('2027-04-11 00:00 UTC'), $this->game->rounds->current()['ends_at'] ?? 0);
        // without the setting the length is still given in days
        $this->clock->set(self::T0);
        $this->play(self::config());
        $this->assertNull($this->game->rounds->plannedEnd());
        $this->assertSame(self::T0 + 30 * self::DAY, $this->game->rounds->current()['ends_at'] ?? 0);
        $this->db()->execute('DELETE FROM rounds');
        $this->assertSame('bad_round_length', $this->assertThrows(GameError::class, fn() => $this->game->rounds->start('R', null))->key);
    }

    // ------------------------------------------------------------------ the news fixes

    public function testTheTaxesEntryNamesTheResourceItIsPaidIn(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('alice');
        $events = $this->game->turns->spend($a->id, null, 1);
        $taxes = array_values(array_filter($events, static fn(array $x): bool => $x['event'] === 'taxes'));
        $this->assertSame('gold', $taxes[0]['params']['resource']);
        $this->assertContains('Taxes brought in', (new Lang('test'))->t('event.taxes', $taxes[0]['params']));
        $this->assertSame("Taxes brought in {$taxes[0]['params']['amount']} Gold.", (new Lang('test'))->t('event.taxes', $taxes[0]['params']));
    }

    public function testTheDailyPrizeNewsNamesTheEmpireAsWellAsTheRank(): void
    {
        $this->play(self::config([], ['daily_prize' => ['top' => 2, 'resources' => ['gold' => 100]]]));
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->grow($a, 100);
        $this->game->daily();
        $own = static fn(array $items): array => array_values(array_filter($items, static fn(array $n): bool => $n['event'] === 'daily_prize'))[0]['params'];
        $this->assertSame(['rank' => 1, 'empire' => 'Aliceria'], $own($this->game->news->forSubject($this->round, $a->id)));
        $this->assertSame(['rank' => 2, 'empire' => 'Bobria'], $own($this->game->news->forSubject($this->round, $b->id)));
    }

    // ------------------------------------------------------------------ the schema

    public function testTheSchemaChecksTheRoundSection(): void
    {
        $schema = new RulesetSchema();
        $ok = ['end' => ['remaining' => 2, 'min_started' => 4, 'days_left' => 7],
            'join' => ['close_below' => 5, 'close_days_left' => 3,
                'late' => ['after_day' => 7, 'scale' => ['gold' => 0.97, 'soldier' => 1.5, 'house' => 0.5], 'floor' => 0.25]],
            'ends_on_day' => 28, 'min_days' => 20];
        $this->assertSame([], $schema->validate(self::config($ok)));
        $this->assertSame([], $schema->validate(self::config([])));
        $bad = [
            'round' => 'yes',
            'round.bogus' => ['bogus' => 1],
            'round.ends_on_day' => ['ends_on_day' => 29],
            'round.min_days' => ['ends_on_day' => 5, 'min_days' => 0],
            'round.min_days ' => ['min_days' => 14],
            'round.end' => ['end' => 3],
            'round.end.remaining' => ['end' => ['remaining' => 0]],
            'round.end.min_started' => ['end' => ['min_started' => 'two']],
            'round.end.days_left' => ['end' => ['days_left' => 'soon']],
            'round.end.days_left ' => ['end' => ['days_left' => 0]],
            'round.end.days_left  ' => ['end' => ['days_left' => 366]],
            'round.end.bogus' => ['end' => ['bogus' => 1]],
            'round.join.close_below' => ['join' => ['close_below' => -1]],
            'round.join.close_days_left' => ['join' => ['close_days_left' => 'soon']],
            'round.join.late.after_day' => ['join' => ['late' => ['after_day' => -1]]],
            'round.join.late.floor' => ['join' => ['late' => ['after_day' => 1, 'floor' => 2]]],
            'round.join.late.scale.mana' => ['join' => ['late' => ['after_day' => 1, 'scale' => ['mana' => 0.5]]]],
            'round.join.late.scale.gold' => ['join' => ['late' => ['after_day' => 1, 'scale' => ['gold' => 0]]]],
            'round.join.late.scale' => ['join' => ['late' => ['scale' => ['gold' => 0.5]]]],
            'round.join.late.bogus' => ['join' => ['late' => ['bogus' => 1]]],
        ];
        foreach ($bad as $path => $section) {
            $path = trim($path);
            $c = self::config();
            $c['round'] = $section;
            $found = $schema->validate($c);
            $this->assertTrue(array_filter($found, static fn(string $m): bool => str_starts_with($m, $path . ' ')) !== [], "$path: " . implode('; ', $found));
        }
    }
}
