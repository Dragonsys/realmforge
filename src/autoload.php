<?php

declare(strict_types=1);

/**
 * Class autoloader for the RealmForge\ namespace (PSR-4: RealmForge\Foo\Bar => src/Foo/Bar.php).
 * Replaces Composer; include this file once from every entry point.
 *
 * RealmForge is free software under the GNU General Public License, version 2 (see LICENSE).
 */

// Only PHP releases that still get security fixes are supported (https://www.php.net/supported-versions.php).
if (PHP_VERSION_ID < 80400) {
    throw new \RuntimeException('RealmForge requires PHP 8.4 or newer; this is PHP ' . PHP_VERSION . '.');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'RealmForge\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once __DIR__ . '/helpers.php';
