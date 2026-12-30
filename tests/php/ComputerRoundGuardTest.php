<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\ComputerSettings;
use RealmForge\Core\GameError;
use RealmForge\Core\Random;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\Game;
use RealmForge\Engine\World;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * A computer player never ends a round (#225, docs/CORE_SPEC.md#computer-players): a move that would close the round (here the
 * engine's first-to-the-land goal) is refused with `computer_ends_round`, rolled back whole and counted as refused; the round goes
 * on, and a person's own move still ends it. Checked at the one point every computer move passes (Game::computerPlay, used by the
 * built-in strategy and the model alike), with a simulated day of every kind of player under a goal so low it is reached by
 * play, on the `test` ruleset. A new empire has 60 acres, 1000 gold, 500 food.
 */
final class ComputerRoundGuardTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->db()->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    /** A round with the first-to-the-land goal at the given number of acres. */
    private function play(int $acres, int $seed = 3): void
    {
        $this->game = new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock, new SeededRandom($seed));
        $this->round = $this->game->rounds->start('Round 1', 30, [], ['key' => 'first_land', 'target' => $acres]);
    }

    private function land(int $empireId): int
    {
        return (int)array_sum($this->game->store->load($empireId)?->state->land ?? []);
    }

    public function testAMoveThatWouldEndTheRoundIsRefusedAndTakenBack(): void
    {
        $this->play(65);
        $id = $this->game->computers->add('builder', 'normal', true);
        $empire = $this->game->store->forPlayer($this->round, $id);
        $this->assertTrue($empire !== null);
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $empire->id]);
        $this->game->empires->change($empire->id, static function ($x): void {
            $x->state = $x->state->with(['resources' => ['gold' => 5000] + $x->state->resources]);
        });
        $gold = (int)$this->game->store->load($empire->id)->state->resources['gold'];

        $e = $this->assertThrows(GameError::class, fn() => $this->game->computerPlay($id, 'buy_land', ['land_type' => 'plains', 'acres' => 10]));
        $this->assertSame('computer_ends_round', $e instanceof GameError ? $e->key : '');
        $this->assertTrue($this->game->rounds->current() !== null, 'the round is still running');
        $this->assertFalse($this->game->rounds->closed($this->round));
        $this->assertSame(null, $this->game->rounds->endReason($this->round));
        $after = $this->game->store->load($empire->id);
        $this->assertSame(60, $this->land($empire->id), 'the acres were not bought');
        $this->assertSame($gold, (int)$after->state->resources['gold'], 'and not paid for');
        $this->assertSame(0, $this->game->rounds->endDue(), 'nothing is left to end it later');

        $this->game->computerPlay($id, 'buy_land', ['land_type' => 'plains', 'acres' => 4]);
        $this->assertSame(64, $this->land($empire->id), 'a move that stops short of the goal is played');
        $this->assertTrue($this->game->rounds->current() !== null);
    }

    public function testAPersonStillEndsTheRoundTheSameWay(): void
    {
        $this->play(65);
        $user = $this->game->players->register('alice', 'alice@example.test', 'password-123');
        $e = $this->game->empires->create($this->round, $user, 'Aliceria', ['race' => 'human']);
        $this->game->empires->change($e->id, static function ($x): void {
            $x->state = $x->state->with(['land' => ['plains' => 70] + $x->state->land]);
        });
        $this->assertTrue($this->game->rounds->current() === null, 'a person reaching the goal ends the round');
        $this->assertSame('goal', $this->game->rounds->past()[0]['end_reason']);
    }

    public function testARoundThatTheDailyRunEndsIsNotHeldBackByTheGuard(): void
    {
        $ruleset = new class (require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public function daily(World $world, array $empires, Random $random): array
            {
                return [['event' => 'daily_prize', 'empire' => array_key_first($empires), 'params' => ['rank' => 1],
                    'end_round' => ['winner' => array_key_first($empires), 'reason' => 'crowned']]];
            }
        };
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, new SeededRandom(3));
        $this->round = $this->game->rounds->start('Round 1', 30);
        $id = $this->game->computers->add('builder', 'normal', true);
        $this->assertTrue($this->game->store->forPlayer($this->round, $id) !== null);
        $this->game->daily();   // the ruleset's own end, not a computer's move: nothing guards it
        $this->assertTrue($this->game->rounds->current() === null, 'the daily run ended the round with a computer player in it');
        $this->assertSame('crowned', $this->game->rounds->past()[0]['end_reason']);
    }

    public function testASessionCountsTheRefusedMoveAndTheRoundGoesOn(): void
    {
        $this->play(61);   // one acre more than the start: any purchase of land would end it
        $id = $this->game->computers->add('builder', 'hard', true);
        $this->db()->execute('UPDATE empires SET turns_used = 20');
        $this->db()->execute('UPDATE computer_players SET timezone = :tz, play_start = 0, play_hours = 23, next_wake_at = :t WHERE user_id = :id',
            ['tz' => 'UTC', 't' => self::T0 - 10, 'id' => $id]);
        $empire = $this->game->store->forPlayer($this->round, $id);
        for ($h = 1; $h <= 6; $h++) {
            $this->clock->set(self::T0 + $h * self::HOUR);
            $this->game->turns->accrue(1);
            $r = $this->game->computers->wake($id, true);
            $this->assertSame(null, $r['error']);

            $this->assertTrue($this->game->rounds->current() !== null, "hour $h: the round is still running");
            $this->assertTrue($this->land($empire->id) <= 61, "hour $h: land stayed under the goal");
        }
    }

    public function testItSeesItsOwnPrivateStateTheWarsAndTheTargetsColumns(): void
    {
        $this->play(500);
        $a = $this->game->computers->add('raider', 'normal', true);
        $b = $this->game->computers->add('builder', 'normal', true);
        $eA = $this->game->store->forPlayer($this->round, $a);
        $eB = $this->game->store->forPlayer($this->round, $b);
        $this->game->empires->change($eA->id, static function ($x): void {
            $x->state = $x->state->with(['extra' => ['streak' => 4]]);
        });
        $this->assertSame(['streak' => 4], $this->game->computerExtra($a), 'its own');
        $this->assertSame([], $this->game->computerExtra($b), 'and not another\'s');
        $view = $this->game->computerView($a);
        $this->assertTrue(array_key_exists('wars', $view) && array_key_exists('invitations', $view), 'wars and invitations are in its view');
        $this->assertSame([], $view['invitations']);
        $targets = $this->game->computerTargets($a);
        $this->assertTrue($targets !== [], 'a rival is listed');
        foreach (['empire_id', 'uid', 'name', 'score', 'land', 'war', 'race', 'columns', 'population'] as $key) {
            $this->assertTrue(array_key_exists($key, $targets[0]), "a target row has $key");
        }
        $this->assertSame($eB->id, $targets[0]['empire_id']);
        $this->assertSame($b, $targets[0]['uid'], 'a row names the player who owns the empire');
        $this->assertSame($eB->userId, $targets[0]['uid']);
        $this->assertTrue(!in_array($a, array_column($targets, 'uid'), true), 'and the player\'s own empire is not listed');
        $war = $this->game->targets->list($eA, \RealmForge\Engine\Targets::filters([], 'rank'));
        $this->assertSame(array_column($targets, 'uid'), array_column($war, 'uid'), 'the War page list carries it too');
        $this->assertFalse($targets[0]['war']);
    }
    public function testEveryKindPlaysADayUnderAGoalItCouldReachWithoutEndingTheRound(): void
    {
        $this->play(75, 11);
        $ids = [];
        foreach (EmpireStrategy::personalities() as $personality) {
            foreach (ComputerSettings::DIFFICULTIES as $difficulty) {
                $ids[] = $this->game->computers->add($personality, $difficulty);
            }
        }
        $this->db()->execute('UPDATE empires SET turns_used = 20');
        $played = 0;
        $kinds = [];
        $guarded = 0;
        for ($h = 1; $h <= 12; $h++) {
            $this->clock->set(self::T0 + $h * self::HOUR);
            $this->game->turns->accrue(1);
            foreach ($ids as $id) {
                $r = $this->game->computers->wake($id, true);
                $this->assertSame(null, $r['error'], "player $id, hour $h");
                $played += $r['played'];
                foreach ($r['notes'] as $n) {
                    $kinds[explode(':', $n)[0]] = true;
                    $guarded += str_contains($n, 'computer_ends_round') ? 1 : 0;
                }
            }
            $this->assertTrue($this->game->rounds->current() !== null, "hour $h: no computer ended the round");
        }
        $this->assertTrue($played > 12 * count($ids), "they played $played moves");
        $this->assertTrue(count($kinds) >= 6, 'a wide set of moves: ' . implode(', ', array_keys($kinds)));
        $this->assertSame(null, $this->game->rounds->endReason($this->round));
        fwrite(STDERR, "\ntest ruleset: played $played, guarded $guarded, kinds " . implode(',', array_keys($kinds)) . "\n");
    }
}
