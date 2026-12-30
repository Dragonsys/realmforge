<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Engine\Targets;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Public fields a ruleset adds to the rows of the target list (#291, `RulesetInterface::targetFields()`), against a real
 * database, on the `test` ruleset: by default a row has only the engine's keys; a ruleset's fields are merged into the
 * row of the rival whose state it was asked about, in the list the computer players read and the War page's alike; the
 * engine's own keys are never replaced, and a value that is not a string, number, bool or null is dropped.
 */
final class TargetFieldsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
    }

    /** A round on $ruleset with ann and bob (bob has 10 more acres); the ids of their empires. @return array{0:int,1:int} */
    private function play(ConfigRuleset $ruleset): array
    {
        $this->game = new Game($this->db(), $ruleset, static::$config, new Clock(self::T0), new SeededRandom(3));
        $this->round = $this->game->rounds->start('Round 1', 30);
        $ids = [];
        foreach (['ann', 'bob'] as $name) {
            $user = $this->game->players->register($name, "$name@example.test", 'password-123');
            $e = $this->game->empires->create($this->round, $user, ucfirst($name) . 'ria', ['race' => 'human']);
            if ($name === 'bob') {
                $this->game->empires->change($e->id, static function ($x): void {
                    $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + 10] + $x->state->land]);
                });
            }
            $ids[] = $e->id;
        }
        return $ids;
    }

    /** A ruleset whose rivals show their acres as `acres`, plus fields that must be refused or ignored. */
    private function adding(): ConfigRuleset
    {
        return new class (require __DIR__ . '/../rulesets/test.php') extends ConfigRuleset {
            public function targetFields(EmpireState $s): array
            {
                return ['acres' => array_sum($s->land), 'flag' => true, 'note' => 'tidy', 'none' => null,
                    'name' => 'Hijacked', 'score' => -1, 'population' => 99, 'empire_id' => 0, 'uid' => 0,
                    'nested' => [1, 2], 'thing' => new \stdClass(), 7 => 'numbered'];
            }
        };
    }

    public function testRowsHaveOnlyTheEnginesKeysByDefault(): void
    {
        $plain = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        $this->assertSame([], $plain->targetFields($plain->newEmpire(['race' => 'human'])));
        [$ann] = $this->play($plain);
        $rows = $this->game->targets->list($this->game->store->load($ann), Targets::filters([], 'rank'));
        $this->assertSame(1, count($rows));
        $this->assertSame([], array_diff(array_keys($rows[0]), Targets::RESERVED), 'nothing beyond the engine\'s keys');
    }

    public function testARulesetsFieldsJoinTheRowOfTheRivalTheyAreAskedAbout(): void
    {
        [$ann, $bob] = $this->play($this->adding());
        $rows = $this->game->targets->list($this->game->store->load($ann), Targets::filters([], 'rank'));
        $this->assertSame(1, count($rows), 'ann sees bob only');
        $row = $rows[0];
        $this->assertSame($bob, $row['empire_id']);
        $this->assertSame(70, $row['acres'], 'asked with the rival\'s state, not the viewer\'s');
        $this->assertSame(true, $row['flag']);
        $this->assertSame('tidy', $row['note']);
        $this->assertTrue(array_key_exists('none', $row) && $row['none'] === null, 'null is a value');

        $back = $this->game->targets->list($this->game->store->load($bob), Targets::filters([], 'rank'));
        $this->assertSame(60, $back[0]['acres'], 'and ann\'s row says 60');
    }

    public function testTheEnginesKeysAreNeverReplacedAndOddValuesAreDropped(): void
    {
        [$ann, $bob] = $this->play($this->adding());
        $row = $this->game->targets->list($this->game->store->load($ann), Targets::filters([], 'rank'))[0];
        $this->assertSame($bob, $row['empire_id']);
        $this->assertSame('Bobria', $row['name']);
        $this->assertTrue($row['score'] !== -1, 'the score is the engine\'s');
        $this->assertTrue($row['population'] !== 99, 'so is the population');
        $this->assertTrue(!array_key_exists('uid', $row) || $row['uid'] !== 0, 'and the player id, where the row has one');
        $this->assertFalse(array_key_exists('nested', $row), 'an array is dropped');
        $this->assertFalse(array_key_exists('thing', $row), 'an object is dropped');
        $this->assertFalse(array_key_exists(7, $row), 'a number is not a key');
    }

    public function testTheComputerPlayersReadTheFieldsToo(): void
    {
        $this->play($this->adding());
        $a = $this->game->computers->add('raider', 'normal', true);
        $targets = $this->game->computerTargets($a);
        $this->assertSame(2, count($targets), 'ann and bob');
        foreach ($targets as $t) {
            $this->assertSame(true, $t['flag']);
            $this->assertTrue(is_int($t['acres']));
        }
        $acres = array_column($targets, 'acres');
        sort($acres);
        $this->assertSame([60, 70], $acres, "each row carries its own rival's acres");
    }
}
