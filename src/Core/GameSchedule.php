<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Engine\Game;
use RealmForge\Rulesets\TurnModel;

/**
 * The list of timed tasks. bin/scheduler.php, /webcron.php and page loads all build the scheduler through this.
 *
 * - housekeeping: hourly clean-up.
 * - turns (DailyTurns): one turn for every empire each day / turns_per_day, up to max_turns.
 * - land_market (rulesets with a land market): the hourly refill.
 *
 * The game tasks are only registered while the server's ruleset is a whole game (Rulesets::playable()).
 */
final class GameSchedule
{
    public static function build(Database $db, array $config, ?Game $game = null): Scheduler
    {
        $scheduler = new Scheduler($db);
        $scheduler->register('housekeeping', static function () use ($db): string {
            // Rate-limit windows are never longer than a day.
            $limits = $db->execute('DELETE FROM rate_limits WHERE window_start < UNIX_TIMESTAMP() - 86400');
            return "removed $limits old rate-limit counters";
        }, 60);

        if ($game === null) {
            $ruleset = Rulesets::playable((string)($config['game']['ruleset'] ?? ''));
            $game = $ruleset === null ? null : new Game($db, $ruleset, $config);
        }
        if ($game === null) {
            return $scheduler;
        }
        if ($game->ruleset->turnModel() === TurnModel::DailyTurns) {
            $scheduler->register('turns', static function (int $cycles) use ($game): string {
                return 'gave ' . $cycles . ' turn(s) to ' . $game->turns->accrue($cycles) . ' empire(s)';
            }, $game->turns->accrualMinutes());
        }
        if ($game->land->enabled()) {
            $scheduler->register('land_market', static function (int $cycles) use ($game): string {
                return 'refilled the land market in ' . $game->land->refill($cycles, $game->clock->now()) . ' round(s)';
            }, 60);
        }
        return $scheduler;
    }

    /** True when this page load should run the due tasks itself. */
    public static function runOnPageLoad(array $config): bool
    {
        return (bool)($config['scheduler']['run_on_page_load'] ?? true);
    }
}
