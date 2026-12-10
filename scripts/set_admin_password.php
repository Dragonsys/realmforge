#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Sets the admin password (saved as a bcrypt hash in config/local.php). Asks for it twice without echoing it.
 *   php scripts/set_admin_password.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use Realmforge\Core\Config;
use Realmforge\Core\LocalConfig;

$config = Config::load();

$ask = static function (string $prompt): string {
    echo $prompt;
    $quiet = DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($quiet) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($quiet) {
        shell_exec('stty echo');
        echo "\n";
    }
    return rtrim((string)$line, "\r\n");
};

$min = (int)$config['security']['password_min_length'];
$max = (int)$config['security']['password_max_length'];
$password = $ask('New admin password: ');
if (strlen($password) < $min || strlen($password) > $max) {
    fwrite(STDERR, "The password must be $min to $max characters.\n");
    exit(1);
}
if (!hash_equals($password, $ask('Again: '))) {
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
