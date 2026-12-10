<?php

declare(strict_types=1);

namespace Realmforge\Core;

/**
 * The list of timed tasks. The engine's own tasks are here; rulesets add theirs (turn accrual, ticks, the daily
 * reset) when they are built. bin/scheduler.php, /webcron.php and page loads all build the scheduler through this.
 */
final class GameSchedule
{
    public static function build(Database $db, array $config): Scheduler
    {
        $scheduler = new Scheduler($db);
        $scheduler->register('housekeeping', static function () use ($db): string {
            // Rate-limit windows are never longer than a day.
            $limits = $db->execute('DELETE FROM rate_limits WHERE window_start < UNIX_TIMESTAMP() - 86400');
            return "removed $limits old rate-limit counters";
        }, 60);
        return $scheduler;
    }

    /** True when this page load should run the due tasks itself. */
    public static function runOnPageLoad(array $config): bool
    {
        return (bool)($config['scheduler']['run_on_page_load'] ?? true);
    }
}
