<?php

declare(strict_types=1);

namespace RealmForge\Services;

use RealmForge\Core\Database;
use RealmForge\Core\Rulesets;

/**
 * Applies the SQL files in database/migrations/: first core/, then the ruleset's family folder (empire/, later saga/
 * and traders/), then the ruleset's own folder (barren/, falcon/, ...), each in file-name order (0001_..., 0002_...). Applied files are recorded in schema_migrations with a checksum,
 * so a file that changes after it was applied shows up in Admin. The installer and Admin -> Database use it, so a
 * server needs no terminal.
 *
 * MySQL commits DDL implicitly, so a migration cannot be rolled back as a whole: write each statement so the file can
 * be run again after a failure (CREATE TABLE IF NOT EXISTS, and so on).
 */
class Migrator
{
    /** Named lock, so two admins clicking at once cannot apply the same file twice. */
    private const LOCK = 'realmforge_migrations';

    private string $dir;

    /**
     * @param ?string $family the ruleset's family; looked up from its config when left out
     */
    public function __construct(private Database $db, private string $ruleset, ?string $root = null, private ?string $family = null)
    {
        if (preg_match(Rulesets::KEY_PATTERN, $ruleset) !== 1) {
            throw new \InvalidArgumentException("Bad ruleset name: $ruleset");
        }
        if ($family !== null && preg_match(Rulesets::KEY_PATTERN, $family) !== 1) {
            throw new \InvalidArgumentException("Bad family name: $family");
        }
        $this->dir = ($root ?? dirname(__DIR__, 2)) . '/database/migrations';
    }

    /** @return array<string,string> migration name (folder/file, no .sql) => path, in apply order */
    public function files(): array
    {
        $out = [];
        $this->family ??= Rulesets::family($this->ruleset);
        foreach (array_unique(['core', $this->family, $this->ruleset]) as $folder) {
            $paths = glob($this->dir . '/' . $folder . '/*.sql') ?: [];
            sort($paths, SORT_STRING);
            foreach ($paths as $path) {
                $out[$folder . '/' . basename($path, '.sql')] = $path;
            }
        }
        return $out;
    }

    /** sha1 of a file with line endings normalised, so Windows and Linux checkouts agree. A change detector only. */
    public static function checksum(string $path): string
    {
        return sha1(str_replace("\r\n", "\n", (string)file_get_contents($path)));   // NOSONAR: not a security use
    }

    /** The database server's version string (Admin shows it). */
    public function serverVersion(): string
    {
        return $this->db->serverVersion();
    }

    /** True when the database has any table at all: the installer refuses to run then. */
    public function schemaInstalled(): bool
    {
        return (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
        ) > 0;
    }

    /** @return array<string,array{name:string, checksum:string, applied_at:string}> */
    private function applied(): array
    {
        $present = (int)$this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'"
        ) > 0;
        if (!$present) {
            return [];
        }
        return array_column($this->db->fetchAll('SELECT name, checksum, applied_at FROM schema_migrations'), null, 'name');
    }

    /**
     * Every migration file with its state.
     * @return list<array{name:string, applied:bool, applied_at:?string, changed:bool, description:string}>
     */
    public function status(): array
    {
        $applied = $this->applied();
        $out = [];
        foreach ($this->files() as $name => $path) {
            $row = $applied[$name] ?? null;
            $out[] = [
                'name' => $name,
                'applied' => $row !== null,
                'applied_at' => $row['applied_at'] ?? null,
                'changed' => $row !== null && $row['checksum'] !== self::checksum($path),
                'description' => self::describe($path),
            ];
        }
        return $out;
    }

    /** @return list<string> names not yet applied, in apply order */
    public function pending(): array
    {
        return array_values(array_map(
            static fn(array $m): string => $m['name'],
            array_filter($this->status(), static fn(array $m): bool => !$m['applied'])
        ));
    }

    /**
     * Apply every pending migration, in order, stopping at the first failure.
     * @return array{success:bool, applied:list<string>, error?:string}
     */
    public function migrate(): array
    {
        $applied = [];
        if ((int)$this->db->fetchValue('SELECT GET_LOCK(:name, 30)', ['name' => self::LOCK]) !== 1) {
            return ['success' => false, 'applied' => [], 'error' => 'Another migration run is in progress. Try again shortly.'];
        }
        try {
            $this->ensureTrackingTable();
            $files = $this->files();
            foreach ($this->pending() as $name) {
                try {
                    foreach (self::statements((string)file_get_contents($files[$name])) as $sql) {
                        $this->db->connection()->exec($sql);
                    }
                } catch (\Throwable $e) {
                    return ['success' => false, 'applied' => $applied, 'error' => "$name: " . $e->getMessage()];
                }
                $this->db->execute(
                    'INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (:name, :checksum, UTC_TIMESTAMP())',
                    ['name' => $name, 'checksum' => self::checksum($files[$name])]
                );
                $applied[] = $name;
            }
            return ['success' => true, 'applied' => $applied];
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(:name)', ['name' => self::LOCK]);
        }
    }

    private function ensureTrackingTable(): void
    {
        $this->db->connection()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                name VARCHAR(190) NOT NULL PRIMARY KEY,
                checksum CHAR(40) NOT NULL,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * Split a migration file into statements: each ends with a semicolon at the end of a line. Whole-line "--" comments
     * are dropped. Our own files only (no stored procedures or DELIMITER), so this simple rule is enough.
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $sql)) as $line) {
            if (!str_starts_with(ltrim($line), '--')) {
                $lines[] = $line;
            }
        }
        $out = [];
        foreach (preg_split('/;[ \t]*(\n|$)/', implode("\n", $lines)) ?: [] as $statement) {
            if (trim($statement) !== '') {
                $out[] = trim($statement);
            }
        }
        return $out;
    }

    /** First comment line of a migration file, as a one-line summary for the admin page. */
    public static function describe(string $path): string
    {
        foreach (explode("\n", str_replace("\r\n", "\n", (string)file_get_contents($path))) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '--')) {
                $text = trim(ltrim($line, '-'));
                if ($text !== '') {
                    return mb_strlen($text) > 160 ? mb_substr($text, 0, 157) . '...' : $text;
                }
            } elseif ($line !== '') {
                break;
            }
        }
        return '';
    }
}
