<?php

declare(strict_types=1);

/**
 * Class autoloader for the RealmForge\ namespace (PSR-4: RealmForge\Foo\Bar => src/Foo/Bar.php).
 * Replaces Composer; include this file once from every entry point.
 *
 * RealmForge is licensed under CC BY-NC-SA 4.0 or any later version (see LICENSE).
 */

// Only PHP releases that still get security fixes are supported (https://www.php.net/supported-versions.php), with the
// extensions RealmForge uses: ctype and filter (checking input), mbstring (text lengths), pdo_mysql (the database),
// session (sign-ins) and zlib (backups). A web request gets
// a plain page saying what is missing, instead of failing halfway through a page.
(static function (): void {
    $problems = PHP_VERSION_ID < 80400 ? ['RealmForge requires PHP 8.4 or newer; this is PHP ' . PHP_VERSION . '.'] : [];
    $missing = array_values(array_filter(['ctype', 'filter', 'mbstring', 'pdo_mysql', 'session', 'zlib'], static fn(string $e): bool => !extension_loaded($e)));
    if ($missing !== []) {
        $problems[] = 'RealmForge needs these PHP extensions, which are not enabled: ' . implode(', ', $missing) . '.';
    }
    if ($problems === []) {
        return;
    }
    if (PHP_SAPI === 'cli') {
        throw new \RuntimeException(implode(' ', $problems));
    }
    error_log('RealmForge: ' . implode(' ', $problems));
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo implode("\n", $problems), "\nEnable them in the server's PHP settings; see docs/INSTALL.md.\n";
    exit(1);
})();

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
