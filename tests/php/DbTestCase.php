<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Services\Migrator;

/**
 * Base class for tests that need MySQL or MariaDB. Each test class gets its own throw-away database (rf_test_<random>)
 * built by the migrator, exactly as the installer builds a new server. Skipped when RF_TEST_DB_USER is not set or the
 * server cannot be reached.
 */
abstract class DbTestCase extends TestCase
{
    /** The ruleset whose migrations the test database gets. */
    protected const RULESET = 'hearthvale';

    protected static ?string $skip = null;
    protected static ?string $dbName = null;
    protected static ?Database $db = null;
    /** @var array<string,mixed> */
    protected static array $config = [];

    public function skipReason(): ?string
    {
        return static::$skip;
    }

    /** @return array{host:string, port:int, username:string, password:string}|null */
    public static function serverSettings(): ?array
    {
        $user = getenv('RF_TEST_DB_USER');
        if ($user === false || $user === '') {
            return null;
        }
        return [
            'host' => getenv('RF_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('RF_TEST_DB_PORT') ?: 3306),
            'username' => $user,
            'password' => (string)getenv('RF_TEST_DB_PASS'),
        ];
    }

    /** A new, empty database on the test server; returns its name, or a skip reason as ['skip' => ...]. */
    public static function createDatabase(): string|array
    {
        $server = self::serverSettings();
        if ($server === null) {
            return ['skip' => 'database tests need RF_TEST_DB_USER (and RF_TEST_DB_HOST, _PORT, _PASS)'];
        }
        $name = 'rf_test_' . bin2hex(random_bytes(6));
        try {
            $admin = new Database(['database' => $server + ['database' => '']]);
            $admin->connection()->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (\Throwable $e) {
            return ['skip' => 'cannot create a test database: ' . $e->getMessage()];
        }
        return $name;
    }

    public static function dropDatabase(string $name): void
    {
        $server = self::serverSettings();
        if ($server === null || !preg_match('/^rf_test_[0-9a-f]+$/', $name)) {
            return;
        }
        (new Database(['database' => $server + ['database' => '']]))->connection()->exec("DROP DATABASE IF EXISTS `$name`");
    }

    public static function setUpBeforeClass(): void
    {
        static::$skip = null;
        static::$dbName = null;
        $name = self::createDatabase();
        if (is_array($name)) {
            static::$skip = $name['skip'];
            return;
        }
        static::$dbName = $name;
        $config = Config::load();
        $config['database'] = self::serverSettings() + ['database' => $name, 'configured' => true];
        $config['game']['ruleset'] = static::RULESET;
        static::$config = $config;
        static::$db = new Database($config);
        $result = (new Migrator(static::$db, static::RULESET))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
    }

    public static function tearDownAfterClass(): void
    {
        static::$db?->disconnect();
        static::$db = null;
        if (static::$dbName !== null) {
            self::dropDatabase(static::$dbName);
            static::$dbName = null;
        }
    }

    protected function db(): Database
    {
        return static::$db ?? throw new \LogicException('No test database');
    }
}
