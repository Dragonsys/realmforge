<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The list of timed tasks. bin/scheduler.php, /webcron.php and page loads all build the scheduler through this.
 *
 * - housekeeping: hourly clean-up, for every server.
 * - backup: every minute while backups.enabled; writes the running backup a batch at a time, or starts one when due.
 * - rounds: every minute, ends rounds whose time is up and starts the next one when rounds.auto_start says so.
 * - the game family's own tasks (FamilyGame::schedule()), while the server's ruleset is a whole game.
 */
final class GameSchedule
{
    public static function build(Database $db, array $config, ?FamilyGame $game = null): Scheduler
    {
        $scheduler = new Scheduler($db);
        $scheduler->register('housekeeping', static function () use ($db): string {
            // Rate-limit windows are never longer than a day.
            $limits = $db->execute('DELETE FROM rate_limits WHERE window_start < UNIX_TIMESTAMP() - 86400');
            return "removed $limits old rate-limit counters";
        }, 60);
        $backups = new BackupService($db, new Clock(), (array)($config['backups'] ?? []), Settings::serverRuleset($db, $config));
        if ($backups->enabled()) {
            $scheduler->register('backup', static fn(): string => $backups->run(), 1);
        }

        $game ??= GameFamilies::start($db, $config);
        if ($game !== null) {
            $rounds = $game->rounds();
            // one update for the game list when the task ends a round and starts the next (Database::hold())
            $scheduler->register('rounds', static fn(): string => $db->hold(static function () use ($rounds): string {
                $ended = $rounds->endDue();
                $started = $rounds->startDue();
                return "ended $ended round(s)" . ($started !== null ? ", started round $started" : '');
            }), 1);
        }
        $game?->schedule($scheduler);
        return $scheduler;
    }

    /** True when this page load should run the due tasks itself. */
    public static function runOnPageLoad(array $config): bool
    {
        return (bool)($config['scheduler']['run_on_page_load'] ?? true);
    }
}
