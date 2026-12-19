#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Runs the due timed tasks once, for cron on servers with a shell (docs/CORE_SPEC.md#runners):
 *   * * * * * php /path/to/realmforge/bin/scheduler.php
 *   --list         show the tasks and when each is next due
 *   --run=<task>   run one task now
 * While a backup is being restored (RestoreService) the site is in maintenance and a run does one step of the restore instead of
 * the tasks. Exits with 1 when a task failed. Hosts without a shell call /webcron.php instead (docs/INSTALL.md#timed-tasks).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\BackupService;
use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\GameSchedule;
use RealmForge\Core\RestoreJob;
use RealmForge\Core\RestoreService;
use RealmForge\Core\Settings;

$config = Config::load();
if (!($config['database']['configured'] ?? false)) {
    fwrite(STDERR, "RealmForge is not installed yet: open /setup/ in a browser first.\n");
    exit(1);
}
$db = new Database($config);
$config = (new Settings($db, new Clock()))->apply($config);
if (RestoreJob::active(BackupService::directory((array)($config['backups'] ?? [])))) {
    $step = RestoreService::forServer($db, new Clock(), $config, Settings::serverRuleset($db, $config))->step();
    echo 'restore: ' . $step['state'] . "\n";
    exit($step['state'] === 'failed' ? 1 : 0);
}
$scheduler = GameSchedule::build($db, $config);
$options = getopt('', ['list', 'run:']);

if (array_key_exists('list', $options)) {
    foreach ($scheduler->status() as $name => $task) {
        $next = $task['next_run_in'] === 0 ? 'due now' : sprintf('next in %s min', round($task['next_run_in'] / 60, 1));
        printf("%-20s every %4d min  %s\n", $name, $task['interval_minutes'], $next);
    }
    exit(0);
}

if (isset($options['run'])) {
    $one = (string)$options['run'];
    $outcomes = [$one => $scheduler->forceRun($one)];
} else {
    $outcomes = $scheduler->run();
}
$scheduler->markCronRun();

$exit = 0;
foreach ($outcomes as $name => $outcome) {
    if ($outcome['status'] === 'error') {
        fwrite(STDERR, "$name failed: {$outcome['error']}\n");
        $exit = 1;
    } elseif ($outcome['status'] === 'success') {
        $result = $outcome['result'];
        printf("%s: %s (%sms)\n", $name, is_scalar($result) || $result === null ? (string)$result : json_encode($result),
            $outcome['duration_ms']);
    }
}
exit($exit);
