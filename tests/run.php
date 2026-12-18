#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Test runner: php tests/run.php [FilterSubstring]
 *
 * Pure unit tests need nothing. Database tests need a MySQL or MariaDB server and an account that may create and drop
 * databases named rf_test_*: set RF_TEST_DB_HOST, RF_TEST_DB_PORT, RF_TEST_DB_USER and RF_TEST_DB_PASS. Each test
 * class gets its own throw-away database. Without them the database tests are skipped, not failed (CI treats a skip as
 * a failure).
 */

require_once __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/php/TestCase.php';
require_once __DIR__ . '/php/DbTestCase.php';
require_once __DIR__ . '/php/HttpServer.php';
require_once __DIR__ . '/php/FakeList.php';

// Any notice, warning or deprecation fails the test that caused it (an @-silenced call is left alone), so code that a
// newer PHP deprecates is caught here and not on a live page.
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    // The runner prints as it goes, so a page's header() call always finds output started: that one is the runner's own.
    if ((error_reporting() & $level) === 0 || str_starts_with($message, 'Cannot modify header information')) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

// Keep tests away from this checkout's own config/local.php and public/setup/ folder.
foreach ([
    'REALMFORGE_LOCAL_CONFIG' => sys_get_temp_dir() . '/realmforge_test_no_local_config.php',
    'REALMFORGE_SETUP_KEEP' => '1',
] as $name => $value) {
    if (getenv($name) === false) {
        putenv("$name=$value");
    }
}
@unlink(sys_get_temp_dir() . '/realmforge_test_no_local_config.php');
foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'ADMIN_PASSWORD_HASH', 'CRON_KEY', 'REALMFORGE_RULESET'] as $name) {
    putenv($name);   // the server's own variables must not leak into the tests
}

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/php/*Test.php') ?: [];
sort($files);

$pass = $fail = $skip = $assertions = 0;
$failures = [];

foreach ($files as $file) {
    require_once $file;
    $short = basename($file, '.php');
    if ($filter !== '' && stripos($short, $filter) === false) {
        continue;
    }
    $class = 'RealmForge\\Tests\\' . $short;
    $methods = array_values(array_filter(get_class_methods($class), static fn(string $m): bool => str_starts_with($m, 'test')));
    echo "\n$short\n";
    try {
        $class::setUpBeforeClass();
    } catch (Throwable $e) {
        echo "  ERROR in setUpBeforeClass: {$e->getMessage()}\n";
        $fail++;
        $failures[] = [$short, 'setUpBeforeClass', $e];
        continue;
    }
    $probe = new $class();
    if (($reason = $probe->skipReason()) !== null) {
        echo "  SKIPPED: $reason\n";
        $skip += count($methods);
        $class::tearDownAfterClass();
        continue;
    }
    foreach ($methods as $method) {
        $t = new $class();
        $start = microtime(true);
        try {
            $t->setUp();
            try {
                $t->$method();
            } finally {
                $t->tearDown();
            }
            $pass++;
            printf("  \033[32mok\033[0m %s (%dms)\n", $method, (microtime(true) - $start) * 1000);
        } catch (Throwable $e) {
            $fail++;
            $failures[] = [$short, $method, $e];
            printf("  \033[31mFAIL\033[0m %s\n      %s\n", $method, strtok($e->getMessage(), "\n"));
        }
        $assertions += $t->assertions;
    }
    $class::tearDownAfterClass();
}

echo "\n";
foreach ($failures as [$c, $m, $e]) {
    echo "FAIL $c::$m\n  " . get_class($e) . ': ' . $e->getMessage() . "\n";
    $trace = array_filter(explode("\n", $e->getTraceAsString()), static fn(string $l): bool => !str_contains($l, 'tests/run.php') && !str_contains($l, 'TestCase.php'));
    echo '  ' . implode("\n  ", array_slice($trace, 0, 6)) . "\n\n";
}
printf("%d passed, %d failed, %d skipped, %d assertions\n", $pass, $fail, $skip, $assertions);
exit($fail > 0 ? 1 : 0);
