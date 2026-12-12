#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Sets the admin password, saved as a hash in config/local.php. It is asked for twice and not shown while typed.
 *   php scripts/set_admin_password.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Config;
use RealmForge\Core\LocalConfig;

/** Read one line from the terminal; on a Unix terminal, without echoing it. */
function read_hidden(string $prompt): string
{
    echo $prompt;
    $hide = DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($hide) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($hide) {
        shell_exec('stty echo');
        echo "\n";
    }
    return rtrim((string)$line, "\r\n");
}

$config = Config::load();
$min = (int)$config['security']['password_min_length'];
$max = (int)$config['security']['password_max_length'];

$password = read_hidden('New admin password: ');
if (strlen($password) < $min || strlen($password) > $max) {
    fwrite(STDERR, "The password must be $min to $max characters.\n");
    exit(1);
}
if (!hash_equals($password, read_hidden('Again: '))) {
    fwrite(STDERR, "The two passwords do not match.\n");
    exit(1);
}

$saved = LocalConfig::save(['security' => ['admin_password' => password_hash($password, PASSWORD_DEFAULT)]]);
if (!$saved['ok']) {
    fwrite(STDERR, ($saved['error'] ?? 'Could not save.') . "\n");
    exit(1);
}
echo 'Saved in ' . LocalConfig::path() . ".\n";
if (getenv('ADMIN_PASSWORD_HASH') !== false) {
    echo "Note: the ADMIN_PASSWORD_HASH environment variable is set, and it wins over this file.\n";
}
