<?php

declare(strict_types=1);

namespace RealmForge\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * The game's MySQL or MariaDB database (docs/CORE_SPEC.md#database). It connects on the first query. Every query
 * binds its values as parameters: nothing is ever pasted into SQL text.
 */
class Database
{
    /**
     * The oldest server lines still maintained upstream (https://endoflife.date/mariadb, https://endoflife.date/mysql).
     * Raise them when a line reaches end of life.
     */
    public const MIN_MARIADB = '10.11';
    public const MIN_MYSQL = '8.4';

    private ?PDO $pdo = null;

    /** @var array<string,callable> work waiting for the open transaction to commit, by key */
    private array $afterCommit = [];

    /** @var array<string,callable> work whose transaction has committed while a hold (see hold()) was open, by key */
    private array $held = [];

    private int $holds = 0;

    /** @param array{database: array<string,mixed>} $config host, port, database, username, password */
    public function __construct(private array $config) {}

    public function connection(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    public function disconnect(): void
    {
        $this->pdo = null;
    }

    /** @param array<string|int,mixed> $params by name (with or without the colon) or by position */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->connection()->prepare($sql);
        foreach ($params as $key => $value) {
            [$value, $type] = self::typed($value);
            $statement->bindValue(is_int($key) ? $key + 1 : ':' . ltrim($key, ':'), $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    /** @return array<string,mixed>|null */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /** The first column of the first row, or null when there is no row. */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** @return int how many rows the statement changed */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int)$this->connection()->lastInsertId();
    }

    public function serverVersion(): string
    {
        return (string)$this->fetchValue('SELECT VERSION()');
    }

    /**
     * Why a server is not supported, or null when it is.
     * @param string $version as SELECT VERSION() gives it, such as "10.11.6-MariaDB-log" or "8.4.3"
     */
    public static function unsupportedServer(string $version): ?string
    {
        if (preg_match('/^\d+\.\d+(\.\d+)?/', $version, $found) !== 1) {
            return "Unrecognised database server version \"$version\".";
        }
        [$product, $minimum] = stripos($version, 'mariadb') === false
            ? ['MySQL', self::MIN_MYSQL]
            : ['MariaDB', self::MIN_MARIADB];
        if (version_compare($found[0], $minimum, '>=')) {
            return null;
        }
        return "$product {$found[0]} is no longer supported upstream, so RealmForge needs $product $minimum or newer.";
    }

    public function inTransaction(): bool
    {
        return $this->pdo?->inTransaction() ?? false;
    }

    /**
     * Run $work as one transaction: it is committed when $work returns and rolled back when it throws, so a turn or an
     * action is never half-applied. Inside an open transaction, $work simply joins it and the outer call decides.
     * What was queued with afterCommit() runs once the outermost transaction has committed, and is dropped on a rollback.
     *
     * @template T
     * @param callable(Database): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        if ($this->inTransaction()) {
            return $work($this);
        }
        $pdo = $this->connection();
        $pdo->beginTransaction();
        try {
            $result = $work($this);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->afterCommit = [];
            throw $e;
        }
        $this->settle();
        return $result;
    }

    /**
     * Run $run once what is going on has been committed: straight away when no transaction is open, otherwise right after the
     * outermost one commits (never when it rolls back). It is for a notice that must go out after a change and never inside it,
     * such as a message to another server. Whatever $run throws is dropped: the change it follows is made. Two calls with the
     * same $key before the work runs make it run once, with the later $run.
     */
    public function afterCommit(callable $run, string $key): void
    {
        if ($this->inTransaction()) {
            $this->afterCommit[$key] = $run;
        } elseif ($this->holds > 0) {
            $this->held[$key] = $run;
        } else {
            self::call($run);
        }
    }

    /**
     * Run $work with the afterCommit() work of every transaction in it held back until it is done, so one notice goes out for
     * several changes (the scheduler ends a round and starts the next one in two transactions). Returns what $work returns.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function hold(callable $work): mixed
    {
        $this->holds++;
        try {
            return $work();
        } finally {
            $this->holds--;
            $this->settle();
        }
    }

    /** Run the work that waits for a commit that happened, unless a hold is still open. */
    private function settle(): void
    {
        if ($this->inTransaction()) {
            return;
        }
        $this->held = $this->afterCommit + $this->held;
        $this->afterCommit = [];
        if ($this->holds > 0) {
            return;
        }
        $run = $this->held;
        $this->held = [];
        foreach ($run as $fn) {
            self::call($fn);
        }
    }

    private static function call(callable $run): void
    {
        try {
            $run();
        } catch (\Throwable) {
            // the change this follows is made; a notice that fails is only a notice
        }
    }

    private function connect(): PDO
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            throw new \RuntimeException('The PHP pdo_mysql extension is not enabled for this PHP runtime.');
        }
        $settings = $this->config['database'];
        $dsn = 'mysql:host=' . $settings['host'] . ';port=' . (int)$settings['port']
            . ';dbname=' . $settings['database'] . ';charset=utf8mb4';
        try {
            $pdo = new PDO($dsn, (string)$settings['username'], (string)$settings['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
        } catch (PDOException $e) {
            throw new \RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
        // Strict mode, so bad data is an error rather than a silent change; times in UTC.
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone = '+00:00'");
        return $pdo;
    }

    /** @return array{0: mixed, 1: int} the value to bind and its PDO type */
    private static function typed(mixed $value): array
    {
        return match (true) {
            $value === null => [null, PDO::PARAM_NULL],
            is_bool($value) => [$value, PDO::PARAM_BOOL],
            is_int($value) => [$value, PDO::PARAM_INT],
            is_float($value) => [(string)$value, PDO::PARAM_STR],
            default => [$value, PDO::PARAM_STR],
        };
    }
}
