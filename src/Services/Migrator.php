<?php

declare(strict_types=1);

namespace RealmForge\Services;

use RealmForge\Core\Database;
use RealmForge\Core\Rulesets;

/**
 * Database migrations (docs/CORE_SPEC.md#migrations): the SQL files in database/migrations/core/, then shared/ (the
 * shared features' tables, made for every family), then the ruleset's family folder (empire/, orders/, saga/ or traders/), then the ruleset's own folder, each in file-name order. Applied
 * files are recorded in schema_migrations with a checksum, so Admin can show a file that changed after it was
 * applied. The installer and Admin -> Database use it, so a server needs no terminal.
 *
 * MySQL commits table changes as it goes, so a migration can't be rolled back as a whole: write every statement so
 * the file can run again after a failure (CREATE TABLE IF NOT EXISTS and so on).
 */
class Migrator
{
    /** A server-wide lock, so two admins applying at once can't apply a file twice. */
    private const LOCK = 'realmforge_migrations';
    private const LOCK_WAIT = 30;

    private string $root;

    /** @param ?string $family the ruleset's family; read from its config when left out */
    public function __construct(
        private Database $db,
        private string $ruleset,
        ?string $root = null,
        private ?string $family = null
    ) {
        $ruleset = $this->ruleset = Rulesets::canonical($ruleset);
        foreach (['ruleset' => $ruleset, 'family' => $family] as $what => $name) {
            if ($name !== null && preg_match(Rulesets::KEY_PATTERN, $name) !== 1) {
                throw new \InvalidArgumentException("Bad $what name: $name");
            }
        }
        $this->root = $root ?? dirname(__DIR__, 2);
    }

    /** @return array<string,string> name (folder/file without .sql) => path, in the order they apply */
    public function files(): array
    {
        $this->family ??= Rulesets::family($this->ruleset);
        $dir = $this->root . '/database/migrations';
        $files = [];
        // The family and ruleset folders are taken from the directory listings, never built from the given names, so
        // a name that matches no folder finds nothing. A ruleset's own tables come with its package (docs/RULESETS.md).
        $folders = ['core' => "$dir/core", 'shared' => "$dir/shared"];
        $familyFolder = self::childFolder($dir, $this->family);
        if ($familyFolder !== null) {
            $folders[$this->family] ??= $familyFolder;
        }
        $rulesetFolder = self::childFolder($this->root . '/rulesets', $this->ruleset);
        $ownFolder = $rulesetFolder === null ? null : self::childFolder($rulesetFolder, 'migrations');
        if ($ownFolder !== null) {
            $folders[$this->ruleset] ??= $ownFolder;
        }
        foreach ($folders as $folder => $path) {
            $found = glob("$path/*.sql") ?: [];
            usort($found, static fn(string $a, string $b): int => strcmp(basename($a), basename($b)));
            foreach ($found as $path) {
                $files[$folder . '/' . basename($path, '.sql')] = $path;
            }
        }
        return $files;
    }

    /** The path of the folder called $name inside $parent, as the directory listing spells it; null when there is none. */
    private static function childFolder(string $parent, string $name): ?string
    {
        if (!is_dir($parent)) {
            return null;
        }
        foreach (scandir($parent) ?: [] as $entry) {
            if ($entry === $name && $entry !== '.' && $entry !== '..' && is_dir("$parent/$entry")) {
                return "$parent/$entry";
            }
        }
        return null;
    }

    /** A change detector for a file: sha1 with Windows line endings made Unix ones, so every checkout agrees. */
    public static function checksum(string $path): string
    {
        $text = str_replace("\r\n", "\n", (string)file_get_contents($path));
        return sha1($text); // NOSONAR: not a security use
    }

    public function serverVersion(): string
    {
        return $this->db->serverVersion();
    }

    /** True when the database holds any table at all; the installer won't touch it then. */
    public function schemaInstalled(): bool
    {
        return $this->tableCount(null) > 0;
    }

    /** @return list<array{name:string, applied:bool, applied_at:?string, changed:bool, description:string}> */
    public function status(): array
    {
        $done = $this->appliedRecords();
        $list = [];
        foreach ($this->files() as $name => $path) {
            $record = $done[$name] ?? null;
            $list[] = [
                'name' => $name,
                'applied' => $record !== null,
                'applied_at' => $record === null ? null : (string)$record['applied_at'],
                'changed' => $record !== null && $record['checksum'] !== self::checksum($path),
                'description' => self::describe($path),
            ];
        }
        return $list;
    }

    /** @return list<string> the names not yet applied, in the order they apply */
    public function pending(): array
    {
        $done = $this->appliedRecords();
        return array_values(array_filter(array_keys($this->files()), static fn(string $n): bool => !isset($done[$n])));
    }

    /**
     * True when a migration is waiting. The check every page load makes: one query for the applied names, then a
     * comparison with the files, with no checksums read.
     */
    public function hasPending(): bool
    {
        try {
            $done = array_flip(array_map('strval', array_column($this->db->fetchAll('SELECT name FROM schema_migrations'), 'name')));
        } catch (\PDOException) {
            return true;   // no schema_migrations table yet: every file is waiting
        }
        foreach (array_keys($this->files()) as $name) {
            if (!isset($done[$name])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Apply what is pending, in order, stopping at the first failure.
     * @return array{success:bool, applied:list<string>, error?:string}
     */
    public function migrate(): array
    {
        $locked = (int)$this->db->fetchValue('SELECT GET_LOCK(:lock, :wait)', ['lock' => self::LOCK, 'wait' => self::LOCK_WAIT]);
        if ($locked !== 1) {
            return ['success' => false, 'applied' => [], 'error' => 'Another migration run is in progress. Try again shortly.'];
        }
        try {
            return $this->applyPending();
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(:lock)', ['lock' => self::LOCK]);
        }
    }

    /**
     * The statements in a migration file: each ends with a semicolon at the end of a line. Lines that are only a "--"
     * comment are left out. Enough for our own files, which have no stored procedures or DELIMITER lines.
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $kept = array_filter(
            explode("\n", str_replace("\r\n", "\n", $sql)),
            static fn(string $line): bool => !str_starts_with(ltrim($line), '--')
        );
        $pieces = preg_split('/;[ \t]*(?:\n|$)/', implode("\n", $kept)) ?: [];
        return array_values(array_filter(array_map('trim', $pieces), static fn(string $s): bool => $s !== ''));
    }

    /** The first comment line at the top of a migration file (up to 160 characters), for the admin page. */
    public static function describe(string $path): string
    {
        foreach (explode("\n", str_replace("\r\n", "\n", (string)file_get_contents($path))) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!str_starts_with($line, '--')) {
                return '';
            }
            $text = trim(ltrim($line, '-'));
            if ($text !== '') {
                return mb_strlen($text) > 160 ? mb_substr($text, 0, 157) . '...' : $text;
            }
        }
        return '';
    }

    /** @return array{success:bool, applied:list<string>, error?:string} */
    private function applyPending(): array
    {
        $this->db->connection()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                name VARCHAR(190) NOT NULL PRIMARY KEY,
                checksum CHAR(40) NOT NULL,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $files = $this->files();
        $applied = [];
        foreach ($this->pending() as $name) {
            try {
                foreach (self::statements((string)file_get_contents($files[$name])) as $statement) {
                    $this->db->connection()->exec($statement);
                }
            } catch (\Throwable $e) {
                return ['success' => false, 'applied' => $applied, 'error' => "$name: " . $e->getMessage()];
            }
            $this->db->execute(
                'INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (:name, :sum, UTC_TIMESTAMP())',
                ['name' => $name, 'sum' => self::checksum($files[$name])]
            );
            $applied[] = $name;
        }
        return ['success' => true, 'applied' => $applied];
    }

    /** @return array<string, array<string,mixed>> name => its schema_migrations row */
    private function appliedRecords(): array
    {
        if ($this->tableCount('schema_migrations') === 0) {
            return [];
        }
        $records = [];
        foreach ($this->db->fetchAll('SELECT name, checksum, applied_at FROM schema_migrations') as $row) {
            $records[(string)$row['name']] = $row;
        }
        return $records;
    }

    /** How many tables the database holds, or whether it holds $table (0 or 1). */
    private function tableCount(?string $table): int
    {
        $sql = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()';
        if ($table === null) {
            return (int)$this->db->fetchValue($sql);
        }
        return (int)$this->db->fetchValue($sql . ' AND table_name = :t', ['t' => $table]);
    }
}
