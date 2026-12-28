<?php

declare(strict_types=1);

namespace RealmForge\Orders\Computer;

use RealmForge\Core\Clock;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Orders\Game;

/**
 * The scheduler task `computer_orders`: makes sure each computer player has written its orders before a turn locks.
 *
 * A computer player's usual rhythm (Core\ComputerSchedule) is made of hours and sessions in a day, with days off, and knows nothing of a
 * turn's deadline. A game of sealed orders resolved at a fixed hour needs more: a side that is silent at the deadline loses its turn, and
 * after a few such turns it is marked dormant and put out. So in the last stretch before the orders lock (`turns.lock_seconds` before the
 * deadline) this task wakes every computer that has orders left to write and has not played in that stretch, once, whatever its hours say.
 * The stretch is a twelfth of the turn's length, between five minutes and two hours; a computer whose own rhythm already played it in the
 * stretch, or that has written an order for every unit, is left alone, so the usual rhythm still does most of the playing and this is only
 * the backstop.
 *
 * A computer that wrote at least one order is not idle for the turn (SideStore::countIdle()). A player the language-model worker plays is
 * queued for the worker (the way the admin's Wake now does) and the built-in strategy plays it only when the worker is not there.
 */
final class LastCall
{
    /** The shortest and the longest stretch before the lock, in seconds. */
    public const MIN_WINDOW = 300;
    public const MAX_WINDOW = 7200;

    public function __construct(private Game $game, private ComputerPlayers $computers, private Clock $clock) {}

    /** The seconds before the lock in which the computers are called, for the ruleset's turn length. */
    public function window(): int
    {
        return max(self::MIN_WINDOW, min(self::MAX_WINDOW, intdiv($this->game->ruleset->turns()['length_hours'] * 3600, 12)));
    }

    /** @return string what was done, for the scheduler's log */
    public function run(): string
    {
        $round = $this->game->rounds->current();
        if ($round === null) {
            return 'no round';
        }
        $roundId = (int)$round['round_id'];
        $turn = $this->game->turns->open($roundId);
        if ($turn === null || !$turn['orders_open']) {
            return 'no open turn';
        }
        $closes = $turn['deadline'] - $this->game->ruleset->turns()['lock_seconds'];
        $from = $closes - $this->window();
        $now = $this->clock->now();
        if ($now < $from) {
            return 'not yet';
        }
        $limit = max(4, $this->computers->settings()->get()['batch'] * 4);
        $rows = $this->game->db->fetchAll(
            "SELECT c.user_id, c.last_wake_at,
                    (SELECT COUNT(*) FROM ord_units u WHERE u.side_id = s.side_id AND u.status = 'active') AS units,
                    (SELECT COUNT(*) FROM ord_orders o WHERE o.round_id = s.round_id AND o.turn_no = :n AND o.side_id = s.side_id) AS orders
             FROM computer_players c JOIN ord_sides s ON s.user_id = c.user_id AND s.round_id = :r
             WHERE c.retired_at IS NULL AND s.status <> 'out' ORDER BY c.last_wake_at IS NOT NULL, c.last_wake_at, c.user_id",
            ['n' => $turn['turn_no'], 'r' => $roundId]);
        $called = 0;
        foreach ($rows as $row) {
            if ($called >= $limit) {
                break;
            }
            if ((int)$row['orders'] >= (int)$row['units'] || ($row['last_wake_at'] !== null && (int)$row['last_wake_at'] >= $from)) {
                continue;
            }
            $id = (int)$row['user_id'];
            try {
                if (!$this->computers->queueWake($id)) {
                    $this->computers->wake($id, true);
                }
                $called++;
            } catch (\Throwable $e) {
                error_log('RealmForge: calling computer player ' . $id . ' for its orders failed: ' . $e->getMessage());
            }
        }
        return 'called ' . $called . ' computer player(s) for turn ' . $turn['turn_no'];
    }
}
