#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Applies the pending database migrations from a terminal; Admin -> Database does the same in a browser.
 *   php scripts/migrate.php            apply what is pending
 *   php scripts/migrate.php --status   list every migration and its state
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

$config = Config::load();
if (!($config['database']['configured'] ?? false)) {
    fwrite(STDERR, "No database settings yet: run the web installer (/setup/) or set the DB_* environment variables.\n");
    exit(1);
}
$db = new Database($config);
$migrator = new Migrator($db, Settings::serverRuleset($db, $config));

if (in_array('--status', $_SERVER['argv'] ?? [], true)) {
    foreach ($migrator->status() as $migration) {
        $state = match (true) {
            !$migration['applied'] => 'pending',
            $migration['changed'] => 'CHANGED',
            default => 'applied',
        };
        printf("%-8s %-40s %s\n", $state, $migration['name'], $migration['description']);
    }
    exit(0);
}

$outcome = $migrator->migrate();
foreach ($outcome['applied'] as $name) {
    echo "applied $name\n";
}
if (!$outcome['success']) {
    fwrite(STDERR, 'Failed: ' . ($outcome['error'] ?? 'unknown error') . "\n");
    exit(1);
}
echo $outcome['applied'] === [] ? "Nothing to apply: the database is up to date.\n" : "Done.\n";
