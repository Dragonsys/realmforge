#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Runs the due timed tasks once, for cron on servers with a shell:
 *   * * * * * php /path/to/realmforge/bin/scheduler.php
 * Options: --list shows the tasks; --run=<task> runs one task now. Exit code 1 when a task failed.
 * Hosts without a shell call /webcron.php instead (docs/INSTALL.md#timed-tasks).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\GameSchedule;

$config = Config::load();
if (!($config['database']['configured'] ?? false)) {
    fwrite(STDERR, "RealmForge is not installed yet: open /setup/ in a browser first.\n");
    exit(1);
}
$scheduler = GameSchedule::build(new Database($config), $config);
$options = getopt('', ['list', 'run:']);

if (isset($options['list'])) {
    foreach ($scheduler->status() as $name => $s) {
        printf("%-20s every %4d min  %s\n", $name, $s['interval_minutes'],
            $s['next_run_in'] === 0 ? 'due now' : 'next in ' . round($s['next_run_in'] / 60, 1) . ' min');
    }
    exit(0);
}

$results = isset($options['run']) ? [(string)$options['run'] => $scheduler->forceRun((string)$options['run'])] : $scheduler->run();
$scheduler->markCronRun();
$failed = false;
foreach ($results as $name => $r) {
    if ($r['status'] === 'success') {
        printf("%s: %s (%sms)\n", $name, is_scalar($r['result']) ? (string)$r['result'] : json_encode($r['result']), $r['duration_ms']);
    } elseif ($r['status'] === 'error') {
        $failed = true;
        fwrite(STDERR, "$name failed: {$r['error']}\n");
    }
}
exit($failed ? 1 : 0);
