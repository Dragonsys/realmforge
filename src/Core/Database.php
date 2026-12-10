<?php

declare(strict_types=1);

namespace RealmForge\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * The MySQL / MariaDB connection (PDO, utf8mb4, real prepared statements, exceptions on error).
 * Every query goes through query() with bound parameters; nothing is ever concatenated into SQL.
 */
class Database
{
    private ?PDO $pdo = null;

    /** @param array{database: array<string,mixed>} $config */
    public function __construct(private array $config) {}

    public function connection(): PDO
    {
        if ($this->pdo === null) {
            if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
                throw new \RuntimeException('The PHP pdo_mysql extension is not enabled for this PHP runtime.');
            }
            $c = $this->config['database'];
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)$c['port'], $c['database']);
            try {
                $this->pdo = new PDO($dsn, (string)$c['username'], (string)$c['password'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ]);
            } catch (PDOException $e) {
                throw new \RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
            }
            // Strict mode, so bad data is an error instead of a silent truncation; times in UTC.
            $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone = '+00:00'");
        }
        return $this->pdo;
    }

    /** Close the connection; the next query connects again. */
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    /** @param array<string|int,mixed> $params named (:name, without the colon in the key) or positional */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->connection()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : ':' . ltrim($key, ':');
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, is_float($value) ? (string)$value : $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @return array<string,mixed>|null the first row, or null */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /** The first column of the first row, or null. */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** @return int the number of rows changed */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Oldest supported server versions: the oldest long-term releases still maintained upstream
     * (https://endoflife.date/mariadb, https://endoflife.date/mysql). Raise them when a line reaches end of life.
     */
    public const MIN_MARIADB = '10.11';
    public const MIN_MYSQL = '8.4';

    /**
     * Why this server is not supported, or null when it is.
     * @param string $version what SELECT VERSION() returns, e.g. "10.11.6-MariaDB-log" or "8.4.3"
     */
    public static function unsupportedServer(string $version): ?string
    {
        if (!preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $version, $m)) {
            return "Unrecognised database server version \"$version\".";
        }
        $isMariaDb = stripos($version, 'mariadb') !== false;
        $min = $isMariaDb ? self::MIN_MARIADB : self::MIN_MYSQL;
        if (version_compare($m[1], $min, '<')) {
            return sprintf('%s %s is no longer supported upstream; RealmForge needs %s %s or newer.',
                $isMariaDb ? 'MariaDB' : 'MySQL', $m[1], $isMariaDb ? 'MariaDB' : 'MySQL', $min);
        }
        return null;
    }

    public function serverVersion(): string
    {
        return (string)$this->fetchValue('SELECT VERSION()');
    }

    public function lastInsertId(): int
    {
        return (int)$this->connection()->lastInsertId();
    }

    public function inTransaction(): bool
    {
        return $this->pdo !== null && $this->pdo->inTransaction();
    }

    /**
     * Run $work in one transaction: commit when it returns, roll back and rethrow when it throws, so a turn or an
     * action is never half-applied. Called inside another transaction it joins that one (the outer call commits or
     * rolls back everything).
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
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
