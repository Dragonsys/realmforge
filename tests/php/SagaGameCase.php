<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Rulesets;
use RealmForge\Saga\Game;
use RealmForge\Saga\Rulesets\ConfigSagaRuleset;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;
use RealmForge\Saga\StoredCharacter;

require_once __DIR__ . '/CombatTest.php';

/**
 * The common ground of the Saga tests that run against a database: the `sagatest` ruleset with the clock fixed at 08:00 on a day
 * whose game day began at 04:00, and a round of ten days begun then. Its next game day begins at 04:00 the day after.
 *
 * A fighter from the hills starts with strength 7, agility 4 and vitality 5 (35 hit points), 11 fights and 20 moves, 50 gold, in the
 * camp. A scout from the marshes has strength 5, agility 8 and vitality 3 (29 hit points), 10 fights and 25 moves.
 */
abstract class SagaGameCase extends DbTestCase
{
    protected const RULESET = 'sagatest';

    /** A midnight UTC. */
    protected const DAY = 1_798_156_800;

    protected Clock $clock;
    protected Game $game;
    /** The dice every roll of the game goes through: queue numbers to decide a roll, else every roll is the lowest the ruleset asks for. */
    protected FixedRandom $dice;
    protected int $round = 0;
    private int $users = 0;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->users = 0;
        $this->clock = new Clock(self::DAY + 8 * 3600);
        $this->start();
    }

    /**
     * Start a new round of a game made from the test ruleset, with some of its sections replaced.
     * @param array<string,mixed> $changes
     */
    protected function start(array $changes = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->dice = new FixedRandom();
        $this->game = new Game($this->db(), $this->ruleset(array_replace(Rulesets::load(static::RULESET), $changes)), static::$config, $this->clock, $this->dice);
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    /**
     * The ruleset a game is made from: the test ruleset's config as it is. A test that wants hooks of its own overrides this.
     * @param array<string,mixed> $config
     */
    protected function ruleset(array $config): SagaRulesetInterface
    {
        return new ConfigSagaRuleset($config);
    }

    protected static function at(int $day, int $hour, int $minute = 0): int
    {
        return self::DAY + $day * 86400 + $hour * 3600 + $minute * 60;
    }

    protected function user(string $name): int
    {
        $this->db()->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, 0)',
            ['n' => $name . ++$this->users, 'e' => "$name{$this->users}@example.test", 'p' => 'x']);
        return $this->db()->lastInsertId();
    }

    /** A new player with a character made through the service, as a player makes it. */
    protected function hero(string $name = 'Hero', string $class = 'fighter', string $folk = 'hills'): StoredCharacter
    {
        $made = $this->game->characters->create($this->round, $this->user('p'), $name, ['class' => $class, 'folk' => $folk]);
        return $this->game->store->find($made['character_id']) ?? throw new \LogicException('the character was just made');
    }

    /** An action that is turned away with the refusal of that key (its parameters are in the error that comes back). */
    protected function assertRefused(callable $do, string $key): GameError
    {
        $e = $this->assertThrows(GameError::class, $do);
        $this->assertSame($key, $e->key);
        return $e;
    }

    /** Close the round the way its end does: nothing in it can be played any more. */
    protected function endRound(): void
    {
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :r", ['r' => $this->round]);
    }

    /** The character moved to a place without walking there, as a fight or a shop needs it. */
    protected function put(StoredCharacter $c, string $place): StoredCharacter
    {
        return $this->set($c, ['place' => $place]);
    }

    /** What the character carries (item => how many) and wears (slot => item), as the inventory reports it. @return array{carried:array<string,int>, worn:array<string,string>} */
    protected function packOf(int $characterId): array
    {
        $things = $this->game->inventory->things($characterId);
        $carried = array_column($things['carried'], 'quantity', 'item');
        ksort($carried);
        return ['carried' => $carried, 'worn' => array_map(static fn(array $i): string => $i['item'], $things['worn'])];
    }

    /** The id of the user that plays the character. */
    protected function ownerOf(StoredCharacter $c): int
    {
        return (int)$this->db()->fetchValue('SELECT user_id FROM saga_characters WHERE character_id = :c', ['c' => $c->id]);
    }

    /** The character as it is stored now. */
    protected function reload(StoredCharacter $c): StoredCharacter
    {
        return $this->game->store->find($c->id) ?? throw new \LogicException('the character is gone');
    }

    /**
     * Change a character's numbers the way a later phase's fights and shops will, without them: the changes go through with()
     * and the score is kept in step.
     * @param array<string,mixed> $changes
     */
    protected function set(StoredCharacter $c, array $changes): StoredCharacter
    {
        $state = $this->reload($c)->state->with($changes);
        $this->game->store->save($c->id, $state, $this->game->ruleset->score($state));
        return $this->reload($c);
    }
}
