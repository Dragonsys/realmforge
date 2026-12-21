<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * A computer player with no empire in the running round founds one when it wakes (#232; docs/CORE_SPEC.md#computer-players): a new
 * round, a switch of ruleset, and a player added before the round began, through the same action a person founds by. One whose
 * empire fell keeps it and follows the round's restart rules; the engine's players found only up to the target count; a round
 * closed to new empires refuses it as it refuses a person. On the `test` ruleset. T0 is 08:00 UTC.
 */
final class ComputerFoundingTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const DAY = 86400;
    private const CALM = '{"drift_hours":0,"length_percent":0,"session_drift":0,"day_off_percent":0,"extra_percent":0}';

    private Clock $clock;
    private Game $game;

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['DELETE FROM rounds', 'DELETE FROM users', 'DELETE FROM scheduler_tasks', "DELETE FROM settings WHERE name LIKE 'computer%'"] as $sql) {
            $db->execute($sql);
        }
        $db->execute("INSERT INTO settings (name, value, updated_at) VALUES ('computer', :v, 0) ON DUPLICATE KEY UPDATE value = :v2",
            ['v' => self::CALM, 'v2' => self::CALM]);
        $this->clock = new Clock(self::T0);
        $this->play(self::config());
    }

    /**
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['computer'] = ['names' => ['players' => [], 'empires' => ['Quillhaven', 'Marrowdeep']]];
        return array_replace($c, $changes);
    }

    /** A fresh game with a running round. @param array<string,mixed> $config */
    private function play(array $config): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, new SeededRandom(7));
        $this->game->rounds->start('Round 1', 30);
    }

    /** End the running round and start the next, with the same game or, with a config, a different ruleset. @param ?array<string,mixed> $config */
    private function nextRound(?array $config = null, int $days = 30): void
    {
        $this->game->rounds->end((int)$this->game->rounds->current()['round_id']);
        if ($config !== null) {
            $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, $this->clock, new SeededRandom(11));
        }
        $this->game->rounds->start('Round 2', $days);
    }

    /** @param array<string,mixed> $values */
    private function settings(array $values): void
    {
        $s = $this->game->computers->settings();
        $now = $s->get();
        $form = ['target' => (string)$now['target'], 'batch' => (string)$now['batch'], 'max_actions' => (string)$now['max_actions'],
            'model' => '', 'attackable' => $now['attackable'] ? '1' : '0', 'churn' => $now['churn'] ? '1' : '0',
            'disclosure' => $now['disclosure'] ? '1' : '0', 'llm' => '0'];
        foreach ($now['mix'] as $k => $w) {
            $form['mix_' . $k] = (string)$w;
        }
        foreach ($now['difficulties'] as $k => $w) {
            $form['difficulties_' . $k] = (string)$w;
        }
        $form = array_replace($form, array_map('strval', $values));
        foreach (['attackable', 'churn', 'disclosure', 'llm'] as $flag) {
            if ($form[$flag] === '0') {
                unset($form[$flag]);
            }
        }
        $this->assertSame([], $s->save($form));
    }

    private function empireOf(int $userId): ?\RealmForge\Engine\Empire
    {
        return $this->game->store->forPlayer((int)$this->game->rounds->current()['round_id'], $userId);
    }

    private function empiresOf(int $userId): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empires WHERE round_id = :r AND user_id = :u',
            ['r' => (int)$this->game->rounds->current()['round_id'], 'u' => $userId]);
    }

    /** Awake all day and due now, so the timed task plays it. */
    private function due(int $userId): void
    {
        $this->db()->execute('UPDATE computer_players SET timezone = :tz, play_start = 0, play_hours = 24, next_wake_at = :t WHERE user_id = :id',
            ['tz' => 'UTC', 't' => self::T0 - 10, 'id' => $userId]);
    }

    private function live(): int
    {
        $n = 0;
        foreach ($this->game->computers->rows() as $row) {
            $n += $this->game->computerInPlay($row['user_id']) ? 1 : 0;
        }
        return $n;
    }

    // ------------------------------------------------------------------ a new round, a switched ruleset, a player added early

    public function testAPlayerWithNoEmpireInANewRoundFoundsOneWhenWokenAndThenPlays(): void
    {
        $c = $this->game->computers;
        $id = $c->add('builder', 'normal', true);
        $this->nextRound();
        $this->assertTrue($this->empireOf($id) === null, 'nothing in the new round yet');
        $r = $c->wake($id, true);
        $this->assertSame(null, $r['skipped']);
        $this->assertSame(null, $r['error']);
        $e = $this->empireOf($id);
        $this->assertTrue($e !== null && $e->inPlay(), 'it founded an empire');
        $this->assertTrue($e->name !== '', 'with a name');
        $this->assertTrue(in_array('founded an empire', $r['notes'], true), 'it says so');
        $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :id', ['id' => $e->id]);
        $again = $c->wake($id, true);
        $this->assertTrue($again['played'] > 0, 'and then it plays as usual');
        $this->assertSame(1, $this->empiresOf($id));
        $this->assertSame(2, (int)$c->row($id)['wakes']);
    }

    public function testTheTimedTaskFoundsForAPlayerThatHasNoEmpire(): void
    {
        $c = $this->game->computers;
        $id = $c->add('trader', 'easy', true);
        $this->nextRound();
        $this->due($id);
        $this->assertContains('woke 1', $c->run());
        $this->assertTrue($this->empireOf($id) !== null, 'the scheduled wake founded it');
        $this->assertSame(1, (int)$c->row($id)['wakes']);
    }

    public function testAPlayerCarriedOverToAnotherRulesetFoundsAnEmpireThere(): void
    {
        $c = $this->game->computers;
        $id = $c->add('raider', 'normal', true);
        $other = self::config(['key' => 'other', 'name' => 'Other Realm']);
        $this->nextRound($other);
        $this->assertSame('Other Realm', $this->game->computerGameName());
        $r = $this->game->computers->wake($id, true);
        $this->assertSame(null, $r['skipped']);
        $this->assertTrue($this->empireOf($id) !== null, 'it founded in the new game');
    }

    public function testAPlayerAddedBeforeTheRoundBeganFoundsOnItsFirstWake(): void
    {
        $this->game->rounds->end((int)$this->game->rounds->current()['round_id']);
        $this->assertTrue($this->game->rounds->current() === null);
        $id = $this->game->players->registerComputer('Thea77');
        $now = self::T0;
        $this->db()->execute(
            "INSERT INTO computer_players (user_id, personality, difficulty, timezone, play_start, play_hours, sessions, manual, next_wake_at, created_at)
             VALUES (:u, 'builder', 'normal', 'UTC', 0, 24, 1, 1, :n, :n2)", ['u' => $id, 'n' => $now, 'n2' => $now]);
        $r = $this->game->computers->wake($id, true);
        $this->assertSame('no_empire', $r['skipped'], 'no round at all: nothing to found in');
        $this->game->rounds->start('Round 2', 30);
        $this->assertSame(null, $this->game->computers->wake($id, true)['skipped']);
        $this->assertTrue($this->empireOf($id) !== null);
    }

    // ------------------------------------------------------------------ a fallen empire follows the restart rules

    /** @param array<string,mixed> $restart */
    private function fallingGame(array $restart): void
    {
        $this->play(self::config(['defeat' => ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => $restart]]));
    }

    private function fall(int $userId): void
    {
        $e = $this->empireOf($userId);
        $this->assertTrue($e !== null);
        $this->game->empires->change($e->id, static function ($x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $this->assertFalse($this->empireOf($userId)->inPlay(), 'the empire fell');
    }

    public function testAnEmpireThatFellIsNotFoundedAgainWhereAPersonCouldNotRestart(): void
    {
        $this->fallingGame(['allowed' => false, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]);
        $c = $this->game->computers;
        $id = $c->add('builder', 'normal', true);
        $before = $this->empireOf($id)->id;
        $this->fall($id);
        $r = $c->wake($id, true);
        $this->assertSame(null, $r['error']);
        $this->assertSame(1, $this->empiresOf($id), 'no second empire');
        $this->assertSame($before, $this->empireOf($id)->id);
        $this->assertFalse($this->empireOf($id)->inPlay(), 'and it did not come back: restarts are off');
        $this->assertSame(0, $r['played']);
    }

    public function testAnEmpireThatFellStartsAgainByTheRestartRuleNotByFounding(): void
    {
        $this->fallingGame(['allowed' => true, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]);
        $c = $this->game->computers;
        $id = $c->add('builder', 'normal', true);
        $before = $this->empireOf($id)->id;
        $this->fall($id);
        $r = $c->wake($id, true);
        $this->assertSame(null, $r['error']);
        $this->assertFalse(in_array('founded an empire', $r['notes'], true), 'it did not found');
        $this->assertSame(1, $this->empiresOf($id));
        $e = $this->empireOf($id);
        $this->assertSame($before, $e->id, 'the same empire started again');
        $this->assertSame(1, $e->restarts);
        $this->assertTrue($e->inPlay());
    }

    // ------------------------------------------------------------------ the target count and churn

    /** @return array{0:int,1:int} the two engine-made players, founded in round 1 and without a place in round 2 */
    private function twoEnginePlayers(bool $churn): array
    {
        $c = $this->game->computers;
        $this->settings(['target' => 2, 'churn' => $churn ? 1 : 0]);
        $this->assertSame(2, $c->topUp()['founded']);
        $ids = array_map('intval', array_column($this->db()->fetchAll('SELECT user_id FROM computer_players WHERE manual = 0 ORDER BY user_id'), 'user_id'));
        $this->assertCount(2, $ids);
        $this->nextRound();
        $this->assertSame(0, $this->live());
        return [$ids[0], $ids[1]];
    }

    public function testFoundingCountsTowardTheTargetAndNeverPassesIt(): void
    {
        [$a, $b] = $this->twoEnginePlayers(false);
        $c = $this->game->computers;
        $this->settings(['target' => 1]);
        $this->assertSame(null, $c->wake($a, true)['skipped'], 'the first founds: the round has fewer than the target');
        $this->assertSame(1, $this->live());
        $this->assertSame('no_empire', $c->wake($b, true)['skipped'], 'the second would pass the target');
        $this->assertTrue($this->empireOf($b) === null);
        $this->assertSame(1, $this->live());
        $this->assertSame(['founded' => 0, 'left' => 0], $c->topUp(), 'the top-up finds the target met');
    }

    public function testAWakeAndTheTopUpTogetherFillTheTargetOnce(): void
    {
        foreach ([false, true] as $churn) {
            $this->setUp();
            [$a, $b] = $this->twoEnginePlayers($churn);
            $c = $this->game->computers;
            $this->assertSame(null, $c->wake($a, true)['skipped']);
            $this->assertSame(1, $this->live());
            $c->topUp();
            $this->assertSame(2, $this->live(), 'the top-up founded the other one, not a third' . ($churn ? ' (churn)' : ''));
            $this->assertCount(2, $c->rows());
        }
    }

    public function testAPlayerTheAdminAddedByHandIsNotCountedAgainstTheTarget(): void
    {
        [$a, $b] = $this->twoEnginePlayers(false);
        $c = $this->game->computers;
        $hand = $c->add('turtle', 'easy', true);   // founded in round 2 itself
        $this->assertSame(1, $this->live());
        $this->assertSame(null, $c->wake($a, true)['skipped'], 'the target counts the engine\'s players only');
        $this->assertSame(null, $c->wake($b, true)['skipped']);
        $this->assertSame(3, $this->live());
        $this->assertTrue($this->empireOf($hand) !== null);
    }

    // ------------------------------------------------------------------ closed to new empires

    public function testFoundingIsRefusedWhereAPersonCouldNotJoinEither(): void
    {
        $this->play(self::config(['round' => ['join' => ['close_days_left' => 3]]]));
        $c = $this->game->computers;
        $id = $c->add('builder', 'normal', true);
        $this->nextRound(null, 30);
        $this->clock->set(self::T0 + 27 * self::DAY + 3600);
        $round = (int)$this->game->rounds->current()['round_id'];
        $this->assertTrue($this->game->roundEnd->joinClosed($round) !== null, 'the last days: joining is closed');
        $person = $this->game->players->register('annie', 'annie@example.test', 'password-123');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->empires->create($round, $person, 'Annieria', ['race' => 'human']));
        $this->assertSame('join_closed', $e instanceof GameError ? $e->key : '');
        $r = $c->wake($id, true);
        $this->assertSame('no_empire', $r['skipped']);
        $this->assertSame(null, $r['error']);
        $this->assertSame(0, $this->empiresOf($id), 'no empire was founded');
        $this->assertSame(0, $r['played']);
    }
}
