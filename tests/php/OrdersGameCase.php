<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Game;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

require_once __DIR__ . '/CombatTest.php';

/**
 * The common ground of the Orders tests that run against a database: the `orderstest` ruleset with the clock fixed, a round of ten
 * days started at 08:00 (its first turn is due at 20:00, and orders close at 19:55), players with sides on a board where every kind
 * of order has something to do.
 *
 * The board is the ruleset's 4 by 3 grid (columns 0 to 3 left to right, rows 0 to 2 top to bottom; `1_1` is the lake, `2_0` and `1_2`
 * are hills, the rest plain). `north` starts with a footman on `0_0`, another on `3_0`, a tower on `2_0` and a ship on `1_1`; `south`
 * with a footman on `3_1` and a tower on `1_2`. A footman may enter plain and hills, a ship only the lake, and a tower stands on hills
 * and does not move.
 */
abstract class OrdersGameCase extends DbTestCase
{
    protected const RULESET = 'orderstest';

    /** A midnight UTC. */
    protected const DAY = 1_798_156_800;

    protected Clock $clock;
    protected Game $game;
    protected int $round = 0;
    private int $users = 0;

    public function setUp(): void
    {
        $db = $this->db();
        // the orders tables are cleared by hand, children first, rather than left to the cascades from `rounds`, which MySQL 9.7
        // does not always follow all the way down
        foreach (['ord_control', 'ord_reports', 'ord_events', 'ord_results', 'ord_side_orders', 'ord_orders', 'ord_units', 'ord_turns', 'ord_sides'] as $table) {
            $db->execute("DELETE FROM $table");
        }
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
        $config = array_replace(Rulesets::load('orderstest'), [
            'sides' => ['mode' => 'seats', 'seats' => [
                'north' => ['start' => ['0_0' => 'footman', '3_0' => 'footman', '2_0' => 'tower', '1_1' => 'ship']],
                'south' => ['start' => ['3_1' => 'footman', '1_2' => 'tower']],
            ]],
        ], $changes);
        $this->game = new Game($this->db(), $this->ruleset($config), static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    /**
     * The ruleset a game is made from: the test ruleset's config as it is. A test that wants hooks of its own makes its own class.
     * @param array<string,mixed> $config
     */
    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return new ConfigOrdersRuleset($config);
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

    /**
     * A player who joins a seat. @return array{user:int, side:int, units:list<int>} the units in the order the seat lists them
     */
    protected function join(string $seat, ?string $name = null): array
    {
        $user = $this->user($seat);
        $joined = $this->game->joiner->join($this->round, $user, $seat, $name);
        return ['user' => $user, 'side' => $joined['side_id'], 'units' => $joined['units']];
    }

    /** @return array<string,mixed> */
    protected function turn(int $no = 1): array
    {
        return $this->db()->fetchOne('SELECT * FROM ord_turns WHERE round_id = :r AND turn_no = :n', ['r' => $this->round, 'n' => $no]) ?? [];
    }

    /** @return array<string,mixed> */
    protected function side(int $id): array
    {
        return $this->db()->fetchOne('SELECT * FROM ord_sides WHERE side_id = :s', ['s' => $id]) ?? [];
    }

    /** The refusal key of an action that must be refused, and that left the callable's own work undone. */
    protected function refusal(callable $fn): string
    {
        $e = $this->assertThrows(GameError::class, $fn);
        return $e instanceof GameError ? $e->key : '';
    }

    /** Settle the open turn now (the clock is set to its deadline first). */
    protected function settle(): void
    {
        $open = $this->game->turns->open($this->round);
        $this->clock->set($open['deadline']);
        $this->assertSame(1, $this->game->turns->run());
    }
}
