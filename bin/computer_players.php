#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * The language-model worker for computer players (docs/CORE_SPEC.md#the-language-model-driver; docs/INSTALL.md#computer-players):
 *   * * * * * php /path/to/realmforge/bin/computer_players.php
 * It plays the computer players that the admin switched to a language model and that are due (or that the admin woke), answers their
 * messages in character, and writes a heartbeat the scheduler reads: while the heartbeat is fresh the scheduler leaves those players
 * to the worker, and when it is older than 15 minutes the scheduler plays them with the built-in strategy. It is the only place the
 * model is ever called: never from a page, the web cron or the scheduler. It does nothing at all while the model is switched off.
 * Exits with 1 when it failed. Only from the command line.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\Settings;

$config = Config::load();
if (!($config['database']['configured'] ?? false)) {
    fwrite(STDERR, "RealmForge is not installed yet: open /setup/ in a browser first.\n");
    exit(1);
}
$db = new Database($config);
$config = (new Settings($db, new Clock()))->apply($config);
try {
    $game = GameFamilies::start($db, $config);
    $computers = $game?->computers();
    if ($computers === null) {
        echo "This game has no computer players.\n";
        exit(0);
    }
    echo $computers->runWorker(\RealmForge\Core\ComputerPlayers::sleeper()) . "\n";
} catch (Throwable $e) {
    // the message only: a trace could carry a header or a body
    fwrite(STDERR, 'The computer players\' worker failed: ' . get_class($e) . ': ' . \RealmForge\Core\LlmText::redact($e->getMessage()) . "\n");
    exit(1);
}
exit(0);
