#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Applies pending database migrations from the command line (Admin -> Database does the same in the browser).
 *   php scripts/migrate.php           apply what is pending
 *   php scripts/migrate.php --status  list every migration and whether it is applied
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Services\Migrator;

$config = Config::load();
if (!($config['database']['configured'] ?? false)) {
    fwrite(STDERR, "No database settings yet: run the web installer (/setup/) or set the DB_* environment variables.\n");
    exit(1);
}
$migrator = new Migrator(new Database($config), (string)$config['game']['ruleset']);

if (in_array('--status', $argv, true)) {
    foreach ($migrator->status() as $m) {
        printf("%-8s %-40s %s\n", $m['applied'] ? ($m['changed'] ? 'CHANGED' : 'applied') : 'pending', $m['name'], $m['description']);
    }
    exit(0);
}

$result = $migrator->migrate();
foreach ($result['applied'] as $name) {
    echo "applied $name\n";
}
if (!$result['success']) {
    fwrite(STDERR, 'Failed: ' . ($result['error'] ?? 'unknown error') . "\n");
    exit(1);
}
echo $result['applied'] === [] ? "Nothing to apply: the database is up to date.\n" : "Done.\n";
