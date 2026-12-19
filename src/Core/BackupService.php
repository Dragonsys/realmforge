<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * Background backups of the whole database (docs/CORE_SPEC.md#backups). The `backup` task runs every minute: it
 * goes on with the running backup, a batch of rows at a time, or starts a new one when the last finished one is
 * older than backups.interval_hours. A backup is written as <name>.sql.gz.part and renamed to <name>.sql.gz once
 * it is complete, so the admin panel only ever lists finished files. The oldest beyond backups.keep are deleted.
 *
 * Each run adds a gzip member to the file; gunzip and zcat read them as one stream. A file starts with a header that
 * says which engine version, ruleset and migrations it was made at (DumpReader reads it back). The admin panel restores a
 * backup itself (RestoreService); `gunzip < file.sql.gz | mysql <database>` (or mariadb) restores one by hand.
 */
final class BackupService
{
    public const NAME_PATTERN = '/^realmforge-\d{8}-\d{6}\.sql\.gz$/';
    /** Rows in one INSERT of a backup; the reader (DumpReader) accepts no more. */
    public const ROWS_PER_INSERT = 100;

    private string $dir;
    private int $rowsPerRun;
    /** @var list<string> backups that pruning must not delete (the one a restore is reading) */
    private array $protected = [];

    /**
     * @param array<string,mixed> $settings the backups section of the config
     * @param ?string $ruleset the running ruleset, for the header of a new backup; looked up in the settings when left out
     */
    public function __construct(private Database $db, private Clock $clock, private array $settings = [], private ?string $ruleset = null)
    {
        $this->dir = self::directory($settings);
        $this->rowsPerRun = max(1, (int)($settings['rows_per_run'] ?? 5000));
    }

    /** The folder backups are kept in, from the backups section of the config (storage/backups/ when it names none). @param array<string,mixed> $settings */
    public static function directory(array $settings): string
    {
        $dir = (string)($settings['dir'] ?? '');
        return rtrim($dir === '' ? dirname(__DIR__, 2) . '/storage/backups' : $dir, '/\\');
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** Keep these finished backups when the oldest are deleted (a restore is reading one). */
    public function protect(string ...$names): void
    {
        $this->protected = array_values($names);
    }

    public function enabled(): bool
    {
        return (bool)($this->settings['enabled'] ?? true);
    }

    /** The scheduler task: go on with the running backup, or start one when it is time. */
    public function run(): string
    {
        $job = $this->running();
        if ($job === null) {
            $last = $this->list()[0]['created_at'] ?? null;
            $every = max(1, (int)($this->settings['interval_hours'] ?? 24)) * 3600;
            if ($last !== null && $this->clock->now() - $last < $every) {
                return 'no backup due';
            }
            $this->start();
        }
        return $this->step();
    }

    /**
     * Start a backup now (unless one is running). @return int the job id
     */
    public function start(): int
    {
        return $this->db->transaction(function (Database $db): int {
            $running = $db->fetchValue("SELECT job_id FROM backup_jobs WHERE status = 'running' FOR UPDATE");
            if ($running !== null) {
                return (int)$running;
            }
            $this->ensureDir();
            $file = 'realmforge-' . gmdate('Ymd-His', $this->clock->now()) . '.sql.gz';
            $tables = array_map(static fn(array $r): string => (string)array_values($r)[0],
                $db->fetchAll("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
            sort($tables);
            $this->write($file, $this->header() . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n");
            $db->execute(
                "INSERT INTO backup_jobs (file, status, started_at, tables) VALUES (:f, 'running', :now, :t)",
                ['f' => $file, 'now' => $this->clock->now(), 't' => json_encode($tables)]
            );
            return $db->lastInsertId();
        });
    }

    /** Write the next batch of the running backup. @return string what was done */
    public function step(): string
    {
        $job = $this->running();
        if ($job === null) {
            return 'no backup running';
        }
        try {
            return $this->advance($job);
        } catch (\Throwable $e) {
            $this->db->execute("UPDATE backup_jobs SET status = 'failed', finished_at = :now, error = :e WHERE job_id = :id",
                ['now' => $this->clock->now(), 'e' => $e->getMessage(), 'id' => $job['job_id']]);
            @unlink($this->partPath($job['file']));
            throw $e;
        }
    }

    /**
     * Finished backups, newest first.
     * @return list<array{name:string, size:int, created_at:int}>
     */
    public function list(): array
    {
        $out = [];
        foreach (is_dir($this->dir) ? (scandir($this->dir) ?: []) : [] as $name) {
            if (preg_match(self::NAME_PATTERN, $name) === 1) {
                $created = \DateTimeImmutable::createFromFormat('Ymd-His', substr($name, 11, 15), new \DateTimeZone('UTC'));
                $out[] = ['name' => $name, 'size' => (int)filesize($this->dir . '/' . $name),
                    'created_at' => $created === false ? 0 : $created->getTimestamp()];
            }
        }
        usort($out, static fn(array $a, array $b): int => $b['name'] <=> $a['name']);
        return $out;
    }

    /** The running backup and how far it got, if any. @return array<string,mixed>|null */
    public function running(): ?array
    {
        $row = $this->db->fetchOne("SELECT * FROM backup_jobs WHERE status = 'running' ORDER BY job_id LIMIT 1");
        if ($row === null) {
            return null;
        }
        $tables = json_decode((string)$row['tables'], true);
        return ['job_id' => (int)$row['job_id'], 'file' => (string)$row['file'], 'started_at' => (int)$row['started_at'],
            'tables' => is_array($tables) ? $tables : [], 'table_index' => (int)$row['table_index'],
            'row_offset' => (int)$row['row_offset'], 'rows_done' => (int)$row['rows_done']];
    }

    /** The last failed backup's error, when it failed after the last finished one. */
    public function lastError(): ?string
    {
        $row = $this->db->fetchOne("SELECT status, error FROM backup_jobs WHERE status <> 'running' ORDER BY job_id DESC LIMIT 1");
        return $row !== null && $row['status'] === 'failed' ? (string)$row['error'] : null;
    }

    /** The full path of a finished backup, or null for any other name. */
    public function path(string $name): ?string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }
        $path = $this->dir . '/' . $name;
        return is_file($path) ? $path : null;
    }

    /** Delete a finished backup. */
    public function delete(string $name): bool
    {
        $path = $this->path($name);
        return $path !== null && unlink($path);
    }

    // ------------------------------------------------------------------ the dump

    /**
     * The top of a backup: when it was made, and the engine version, ruleset and migrations it was made at, so a restore can
     * tell a backup that is newer than the code, or of another ruleset, before it changes anything.
     */
    private function header(): string
    {
        $text = '-- RealmForge backup, ' . gmdate('Y-m-d H:i:s', $this->clock->now()) . " UTC\n-- engine: " . Version::VERSION . "\n";
        $ruleset = $this->ruleset ?? (new Settings($this->db, $this->clock))->ruleset();
        if ($ruleset !== null && preg_match(Rulesets::KEY_PATTERN, $ruleset) === 1) {
            $text .= "-- ruleset: $ruleset\n";
        }
        try {
            $names = array_map('strval', array_column($this->db->fetchAll('SELECT name FROM schema_migrations ORDER BY name'), 'name'));
        } catch (\PDOException) {
            $names = [];   // a database with no migrations table yet
        }
        $names = array_values(array_filter($names, static fn(string $n): bool => preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-/]+$#', $n) === 1));
        return $text . ($names === [] ? '' : '-- migrations: ' . implode(' ', $names) . "\n");
    }

    /** @param array<string,mixed> $job */
    private function advance(array $job): string
    {
        $budget = $this->rowsPerRun;
        $index = $job['table_index'];
        $offset = $job['row_offset'];
        $done = $job['rows_done'];
        $tables = $job['tables'];
        while ($budget > 0 && $index < count($tables)) {
            $table = (string)$tables[$index];
            if ($offset === 0) {
                $create = $this->db->fetchOne('SHOW CREATE TABLE ' . self::ident($table));
                $this->write($job['file'], "\nDROP TABLE IF EXISTS " . self::ident($table) . ";\n"
                    . array_values($create ?? [])[1] . ";\n");
            }
            $rows = $this->db->fetchAll('SELECT * FROM ' . self::ident($table) . $this->order($table)
                . ' LIMIT ' . $budget . ' OFFSET ' . $offset);
            if ($rows !== []) {
                $this->write($job['file'], $this->inserts($table, $rows));
            }
            $got = count($rows);
            $done += $got;
            if ($got < $budget) {
                // fewer rows than asked for: this table is done
                $index++;
                $offset = 0;
            } else {
                $offset += $got;
            }
            $budget -= $got;
        }
        if ($index >= count($tables)) {
            $this->write($job['file'], "\nSET FOREIGN_KEY_CHECKS = 1;\n");
            if (!rename($this->partPath($job['file']), $this->dir . '/' . $job['file'])) {
                throw new \RuntimeException('Could not finish ' . $job['file']);
            }
            $this->db->execute("UPDATE backup_jobs SET status = 'done', finished_at = :now, table_index = :i,
                row_offset = 0, rows_done = :d WHERE job_id = :id",
                ['now' => $this->clock->now(), 'i' => $index, 'd' => $done, 'id' => $job['job_id']]);
            $pruned = $this->prune();
            return "finished {$job['file']} ($done rows" . ($pruned > 0 ? ", deleted $pruned old backup(s)" : '') . ')';
        }
        $this->db->execute('UPDATE backup_jobs SET table_index = :i, row_offset = :o, rows_done = :d WHERE job_id = :id',
            ['i' => $index, 'o' => $offset, 'd' => $done, 'id' => $job['job_id']]);
        return "backed up $done rows so far, table " . ($index + 1) . ' of ' . count($tables);
    }

    /** @param list<array<string,mixed>> $rows */
    private function inserts(string $table, array $rows): string
    {
        $pdo = $this->db->connection();
        $columns = '(' . implode(', ', array_map([self::class, 'ident'], array_keys($rows[0]))) . ')';
        $sql = '';
        foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $values[] = '(' . implode(', ', array_map(static fn(mixed $v): string => match (true) {
                    $v === null => 'NULL',
                    is_int($v), is_float($v) => (string)$v,
                    is_bool($v) => $v ? '1' : '0',
                    default => (string)$pdo->quote((string)$v),
                }, $row)) . ')';
            }
            $sql .= 'INSERT INTO ' . self::ident($table) . " $columns VALUES\n" . implode(",\n", $values) . ";\n";
        }
        return $sql;
    }

    /** A stable row order for paging: the primary key, when the table has one. */
    private function order(string $table): string
    {
        $keys = $this->db->fetchAll('SHOW KEYS FROM ' . self::ident($table) . " WHERE Key_name = 'PRIMARY'");
        usort($keys, static fn(array $a, array $b): int => (int)$a['Seq_in_index'] <=> (int)$b['Seq_in_index']);
        return $keys === [] ? '' : ' ORDER BY ' . implode(', ', array_map(static fn(array $k): string => self::ident((string)$k['Column_name']), $keys));
    }

    /** Delete the oldest finished backups beyond backups.keep. @return int deleted */
    private function prune(): int
    {
        $deleted = 0;
        foreach (array_slice($this->list(), max(1, (int)($this->settings['keep'] ?? 7))) as $old) {
            if (!in_array($old['name'], $this->protected, true)) {
                $deleted += unlink($this->dir . '/' . $old['name']) ? 1 : 0;
            }
        }
        return $deleted;
    }

    private function write(string $file, string $sql): void
    {
        $gz = gzopen($this->partPath($file), 'ab6');
        if ($gz === false || gzwrite($gz, $sql) === false || !gzclose($gz)) {
            throw new \RuntimeException("Could not write to $file.part in $this->dir");
        }
    }

    private function partPath(string $file): string
    {
        return $this->dir . '/' . $file . '.part';
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Could not make the backup folder $this->dir");
        }
    }

    private static function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
