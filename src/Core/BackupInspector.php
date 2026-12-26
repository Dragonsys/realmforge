<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * Reads a whole backup file through DumpReader without touching the database, and says what is in it and whether this server
 * may restore it (docs/CORE_SPEC.md#backups). The same check runs for a backup on the Backups page and for an uploaded file,
 * before a restore starts and again as it loads.
 *
 * What it works out, from the header lines the engine writes and, for older backups without them, from the dumped
 * `settings`, `rounds` and `schema_migrations` tables: the engine version, the ruleset and the migrations the backup was made at.
 * A backup is refused when its format is wrong (DumpError), its ruleset is not the running one or cannot be told, or it is
 * newer than this code (a migration this code does not know, or a newer engine version).
 */
final class BackupInspector
{
    /** @var array<string,true>|null */
    private ?array $known = null;
    /** @var list<string>|null */
    private ?array $modules = null;

    /**
     * @param string $ruleset the running ruleset: its own tables and migrations are known
     * @param \Closure():list<string> $migrationNames the migrations this code has for the ruleset (as they are named in schema_migrations)
     * @param int $maxBytes the most uncompressed bytes a file may expand to (0: no limit)
     */
    public function __construct(
        private string $ruleset,
        private \Closure $migrationNames,
        private ?string $root = null,
        private ?string $modulesDir = null,
        private int $maxBytes = 0,
    ) {
        $this->root ??= dirname(__DIR__, 2);
        $this->modulesDir ??= $this->root . '/modules';
    }

    /** True for a table of the engine, of the running ruleset or of a module in the modules folder. */
    public function isKnown(string $table): bool
    {
        $this->known ??= $this->engineTables();
        if (isset($this->known[$table]) || str_starts_with($table, $this->ruleset . '_')) {
            return true;
        }
        $this->modules ??= array_map('basename', glob($this->modulesDir . '/*', GLOB_ONLYDIR) ?: []);
        foreach ($this->modules as $module) {
            if (str_starts_with($table, "mod_{$module}_")) {
                return true;
            }
        }
        return false;
    }

    /**
     * Read the file to its end and total it up.
     * @return array{size:int, bytes:int, tables:list<string>, rows:array<string,int>, total_rows:int, created:?string,
     *     engine:?string, ruleset:?string, ruleset_from:?string, migrations:list<string>, pending:list<string>}
     * @throws DumpError the file is not a complete backup of this format
     */
    public function inspect(string $path): array
    {
        $gz = DumpReader::open($path);
        $reader = new DumpReader($this->isKnown(...), $this->maxBytes);
        $rows = [];
        $order = [];
        $refs = [];
        $migrations = [];
        $setting = null;
        $round = [0, null];
        try {
            foreach ($reader->events($gz) as $event) {
                if ($event['type'] === 'create') {
                    $order[] = (string)$event['table'];
                    $rows[(string)$event['table']] = 0;
                    array_push($refs, ...$event['refs']);
                } elseif ($event['type'] === 'insert') {
                    $table = (string)$event['table'];
                    $rows[$table] += count($event['rows']);
                    $this->collect($event, $migrations, $setting, $round);
                }
            }
        } finally {
            gzclose($gz);
        }
        foreach ($refs as $ref) {
            if (!isset($rows[$ref])) {
                throw new DumpError("A foreign key points to the table $ref, which is not in the backup.");
            }
        }
        if (!isset($rows['schema_migrations'])) {
            throw new DumpError('The backup has no schema_migrations table, so what version it was made at cannot be told.');
        }
        $header = $reader->header();
        [$ruleset, $from] = $this->ruleset($header['ruleset'], $setting, $round[1], $migrations);
        return [
            'size' => (int)filesize($path),
            'bytes' => $reader->offset(),
            'tables' => $order,
            'rows' => $rows,
            'total_rows' => array_sum($rows),
            'created' => $header['time'],
            'engine' => $header['engine'],
            'ruleset' => $ruleset,
            'ruleset_from' => $from,
            'migrations' => $migrations,
            'pending' => array_values(array_diff(($this->migrationNames)(), $migrations)),
        ];
    }

    /**
     * Why this server may not restore the backup (none: it may).
     * @param array{engine:?string, ruleset:?string, migrations:list<string>} $info from inspect()
     * @return list<string>
     */
    public function problems(array $info): array
    {
        $problems = [];
        if ($info['ruleset'] === null) {
            $problems[] = 'The ruleset this backup belongs to cannot be told (it has no ruleset line, and nothing in its data names one), so it is refused.';
        } elseif ($info['ruleset'] !== $this->ruleset) {
            $problems[] = 'This backup is of the ruleset "' . $info['ruleset'] . '", but the server runs "' . $this->ruleset
                . '". Switch the server to that ruleset first (the Ruleset page), then restore.';
        }
        $unknown = array_values(array_diff($info['migrations'], ($this->migrationNames)(), $this->moduleMigrations()));
        if ($unknown !== []) {
            $problems[] = 'This backup was made by a newer RealmForge, or with a module that is not installed here. This server does not know '
                . count($unknown) . ' of its migrations, such as ' . $unknown[0] . '. Update the engine first.';
        }
        if ($info['engine'] !== null && version_compare(self::base($info['engine']), self::base(Version::VERSION), '>')) {
            $problems[] = 'This backup was made by RealmForge ' . $info['engine'] . ', which is newer than this server (' . Version::VERSION . ').';
        }
        return $problems;
    }

    /**
     * What a migration of an installed module is named in schema_migrations. @return list<string>
     */
    private function moduleMigrations(): array
    {
        $out = [];
        foreach (glob($this->modulesDir . '/*/migrations/*.sql') ?: [] as $file) {
            $out[] = 'module/' . basename(dirname($file, 2)) . '/' . basename($file, '.sql');
        }
        return $out;
    }

    /**
     * Note what a dumped table says about the backup: the migrations applied, the stored ruleset, the newest round's ruleset.
     * @param array<string,mixed> $event an insert
     * @param list<string> $migrations
     * @param array{0:int, 1:?string} $round
     */
    private function collect(array $event, array &$migrations, ?string &$setting, array &$round): void
    {
        $columns = array_flip($event['columns']);
        foreach ($event['rows'] as $row) {
            if ($event['table'] === 'schema_migrations' && isset($columns['name'])) {
                $migrations[] = (string)$row[$columns['name']];
            } elseif ($event['table'] === 'settings' && isset($columns['name'], $columns['value'])
                && $row[$columns['name']] === Settings::RULESET) {
                $value = json_decode((string)$row[$columns['value']], true);
                $setting = is_string($value) && preg_match(Rulesets::KEY_PATTERN, $value) === 1 ? $value : null;
            } elseif ($event['table'] === 'rounds' && isset($columns['round_id'], $columns['ruleset'])
                && (int)$row[$columns['round_id']] >= $round[0]) {
                $ruleset = $row[$columns['ruleset']];
                $round = [(int)$row[$columns['round_id']], $ruleset === null ? null : (string)$ruleset];
            }
        }
    }

    /**
     * The backup's ruleset and how it was told: the header line, else the stored ruleset setting, else the newest round's,
     * else the one folder of ruleset migrations in schema_migrations.
     * @param list<string> $migrations
     * @return array{0:?string, 1:?string}
     */
    private function ruleset(?string $header, ?string $setting, ?string $round, array $migrations): array
    {
        foreach (['header' => $header, 'settings' => $setting, 'rounds' => $round] as $from => $key) {
            if ($key !== null && preg_match(Rulesets::KEY_PATTERN, $key) === 1) {
                return [Rulesets::canonical($key), $from];
            }
        }
        $own = [];
        foreach ($migrations as $name) {
            $folder = explode('/', $name)[0];
            if (!in_array($folder, ['core', 'shared', 'module'], true) && !is_dir($this->root . '/database/migrations/' . $folder)
                && preg_match(Rulesets::KEY_PATTERN, $folder) === 1) {
                $own[$folder] = true;
            }
        }
        return count($own) === 1 ? [(string)array_key_first($own), 'migrations'] : [null, null];
    }

    /** @return array<string,true> */
    private function engineTables(): array
    {
        $folders = ['core', 'shared'];
        try {
            $folders[] = Rulesets::family($this->ruleset);
        } catch (\Throwable) {
            $folders = array_map('basename', glob($this->root . '/database/migrations/*', GLOB_ONLYDIR) ?: []);
        }
        $files = glob($this->root . '/rulesets/' . $this->ruleset . '/migrations/*.sql') ?: [];
        foreach ($folders as $folder) {
            array_push($files, ...(glob($this->root . '/database/migrations/' . $folder . '/*.sql') ?: []));
        }
        $tables = ['schema_migrations' => true];
        foreach ($files as $file) {
            if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', (string)file_get_contents($file), $found) > 0) {
                foreach ($found[1] as $name) {
                    $tables[$name] = true;
                }
            }
        }
        return $tables;
    }

    private static function base(string $version): string
    {
        return (string)preg_replace('/[-+].*$/', '', $version);
    }
}
