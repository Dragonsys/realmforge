<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Services\Migrator;
use RealmForge\Version;

/**
 * Restores a backup from the admin panel (docs/CORE_SPEC.md#backups). The source is a backup on the Backups page or an uploaded
 * .sql.gz; both go through BackupInspector and DumpReader, which accept only RealmForge's own format. Nothing from the file is
 * ever run as a statement: the table definitions are checked word by word and the rows are read as values and bound as
 * parameters.
 *
 * It runs as a job (RestoreJob), a few seconds of work for each request that visits the progress page or calls the cron URL, so
 * no request times out on a big database. The site is in maintenance from the moment the job starts (App answers 503 "being
 * updated" for everything but the restore's own pages). MySQL cannot roll back a table change, so the live data is not touched
 * until the very end:
 *
 *  1. backup   a fresh backup of the live data is taken with BackupService; if it fails, nothing is restored;
 *  2. load     the backup is loaded into spare tables (rfr_<table>), without their foreign keys; the live tables are not touched;
 *  3. swap     the row counts are checked, then ONE `RENAME TABLE` puts the spare tables in the live tables' places and moves the old
 *              ones aside (rfo_<table>): it is atomic, so the data is the old or the new, never a mixture;
 *  4. cleanup  the old tables are dropped;
 *  5. constraints  the foreign keys are added to the new tables;
 *  6. migrate  a backup older than the code gets the pending migrations (the ordinary migration path);
 *  7. finish   the admin log row (backup.restore) and a line in the scheduler log are written, all sessions are ended, an uploaded
 *              file is deleted and the site opens.
 *
 * A step that fails before the swap leaves the live data as it was; the job stops with the error and the admin can try again
 * or cancel (which drops the spare tables). A step that fails after it stops the job in maintenance with the error; the admin
 * can try again, or leave maintenance (the pending migrations then wait on the dashboard), and the backup taken in step 1 is named.
 */
final class RestoreService
{
    public const UPLOAD_PATTERN = '/^[0-9a-f]{32}$/';
    private const UPLOAD_PREFIX = 'restore-upload-';
    private const UPLOAD_KEEP = 86400;
    private const PHASES = ['backup', 'load', 'swap', 'cleanup', 'constraints', 'migrate', 'finish'];

    private string $dir;
    private BackupInspector $inspector;

    /**
     * @param array<string,mixed> $settings the backups section of the config
     * @param ?string $root the engine folder (tests use another)
     */
    public function __construct(
        private Database $db,
        private Clock $clock,
        private BackupService $backups,
        private array $settings,
        private string $ruleset,
        private ?string $root = null,
        ?string $modulesDir = null,
    ) {
        $this->dir = $backups->dir();
        $this->inspector = new BackupInspector($ruleset, fn(): array => $this->migrationNames(), $root, $modulesDir,
            max(1, (int)($settings['restore_max_uncompressed_mb'] ?? 4096)) * 1048576);
    }

    /** The service for this server: the backups section of $config and the running ruleset. @param array<string,mixed> $config */
    public static function forServer(Database $db, Clock $clock, array $config, string $ruleset): self
    {
        $settings = (array)($config['backups'] ?? []);
        return new self($db, $clock, new BackupService($db, $clock, $settings, $ruleset), $settings, $ruleset);
    }

    public function job(): RestoreJob
    {
        return new RestoreJob($this->dir);
    }

    public function inspector(): BackupInspector
    {
        return $this->inspector;
    }

    // ------------------------------------------------------------------ the source

    /** The most compressed bytes an uploaded backup may have. */
    public function maxUploadBytes(): int
    {
        return max(1, (int)($this->settings['restore_max_mb'] ?? 256)) * 1048576;
    }

    /** The path of the file a restore would read: a listed backup by its name, an upload by its id; null when there is none. */
    public function path(string $source, string $id): ?string
    {
        if ($source === 'listed') {
            return $this->backups->path($id);
        }
        if ($source === 'upload' && preg_match(self::UPLOAD_PATTERN, $id) === 1) {
            $path = $this->uploadPath($id);
            return is_file($path) ? $path : null;
        }
        return null;
    }

    /**
     * Read the file and check it against this server.
     * @return array{info:array<string,mixed>, problems:list<string>}
     * @throws RestoreError there is no such file, or it is not a backup in the format
     */
    public function inspect(string $source, string $id): array
    {
        $path = $this->path($source, $id) ?? throw new RestoreError('There is no such backup.');
        @set_time_limit(300);
        $info = $this->inspector->inspect($path);
        return ['info' => $info, 'problems' => $this->inspector->problems($info)];
    }

    /**
     * Keep an uploaded backup under a name of ours (the file's own name is never used), after reading all of it. A file that is
     * too big, not gzip, not in the format, of another ruleset or newer than this code is deleted again.
     * @param array<string,mixed> $file the entry of $_FILES
     * @param ?callable(string,string):bool $move moves the temporary file (move_uploaded_file; tests give another)
     * @return string the upload's id
     * @throws RestoreError why it was refused
     */
    public function acceptUpload(array $file, ?callable $move = null): string
    {
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new RestoreError(match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is bigger than this server accepts for an upload (PHP upload_max_filesize '
                    . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size') . ').',
                UPLOAD_ERR_NO_FILE => 'Choose a .sql.gz backup file to upload.',
                default => 'The upload did not finish. Please try again.',
            });
        }
        if ((int)($file['size'] ?? 0) > $this->maxUploadBytes()) {
            throw new RestoreError('The file is larger than the limit of ' . intdiv($this->maxUploadBytes(), 1048576) . ' MB (backups.restore_max_mb).');
        }
        $this->sweepUploads();
        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new RestoreError('The backup folder cannot be made.');
        }
        $id = bin2hex(random_bytes(16));
        $dest = $this->uploadPath($id);
        $move ??= static fn(string $from, string $to): bool => is_uploaded_file($from) && move_uploaded_file($from, $to);
        if (!$move((string)($file['tmp_name'] ?? ''), $dest)) {
            throw new RestoreError('The uploaded file could not be stored.');
        }
        try {
            $checked = $this->inspect('upload', $id);
        } catch (RestoreError $e) {
            @unlink($dest);
            throw new RestoreError('The file was refused and deleted: ' . $e->getMessage());
        }
        if ($checked['problems'] !== []) {
            @unlink($dest);
            throw new RestoreError('The file was refused and deleted: ' . implode(' ', $checked['problems']));
        }
        return $id;
    }

    /** Delete an uploaded file the admin does not want to restore. */
    public function discardUpload(string $id): void
    {
        if (preg_match(self::UPLOAD_PATTERN, $id) === 1 && (($this->job()->read() ?? [])['file'] ?? null) !== $id) {
            @unlink($this->uploadPath($id));
        }
    }

    /** Delete uploads nobody confirmed within a day. */
    public function sweepUploads(): void
    {
        $current = $this->job()->read();
        foreach (glob($this->dir . '/' . self::UPLOAD_PREFIX . '*.sql.gz') ?: [] as $file) {
            $mine = $current !== null && $current['source'] === 'upload' && $file === $this->uploadPath((string)$current['file']);
            if (!$mine && $this->clock->now() - (int)filemtime($file) > self::UPLOAD_KEEP) {
                @unlink($file);
            }
        }
    }

    // ------------------------------------------------------------------ starting

    /**
     * Check the file again, take the confirmation, and put the site in maintenance with the job that does the restore.
     * @param array{user_id:?int, name:?string, address:string} $admin who confirmed
     * @param string $token a random string kept in the admin's session; whoever holds it may watch and advance the job
     * @throws RestoreError why it cannot start; nothing has changed then
     */
    public function start(string $source, string $id, array $admin, string $reason, bool $understood, string $token): void
    {
        $reason = trim($reason);
        if (!$understood) {
            throw new RestoreError('Tick the box to confirm that the live data is replaced.');
        }
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new RestoreError('Give a reason of 1 to 255 characters.');
        }
        if ($this->job()->exists()) {
            throw new RestoreError('A restore is already running.');
        }
        if ($this->backups->running() !== null) {
            throw new RestoreError('A backup is being written right now. Wait until it is finished, then restore.');
        }
        $checked = $this->inspect($source, $id);
        if ($checked['problems'] !== []) {
            throw new RestoreError(implode(' ', $checked['problems']));
        }
        $info = $checked['info'];
        $path = (string)$this->path($source, $id);
        $state = [
            'version' => 1, 'started_at' => $this->clock->now(), 'source' => $source, 'file' => $id, 'ruleset' => $this->ruleset,
            'reason' => $reason, 'admin' => $admin, 'token' => hash('sha256', $token), 'phase' => 'backup', 'status' => 'running',
            'error' => null, 'pre_backup' => null, 'engine_from' => $info['engine'], 'engine_to' => Version::VERSION,
            'created' => $info['created'], 'size' => $info['size'], 'bytes' => $info['bytes'], 'sha256' => $source === 'upload'
                ? (string)hash_file('sha256', $path) : null,
            'expected' => $info['rows'], 'tables' => $info['tables'], 'offset' => 0, 'table_start' => 0, 'table' => null,
            'columns' => [], 'dirty' => false, 'cleared' => false, 'loaded' => [], 'deferred' => [], 'constraints_done' => [],
            'applied' => [], 'skip_migrate' => false, 'logged' => false, 'updated_at' => $this->clock->now(),
        ];
        if (!$this->job()->create($state)) {
            throw new RestoreError('A restore is already running.');
        }
    }

    // ------------------------------------------------------------------ running

    /**
     * Do a few seconds of the job.
     * @return array{state:string, job:?array<string,mixed>, result:?array<string,mixed>} state: idle (no job), busy (another request
     *     is running a step), failed (stopped on an error), running or done
     */
    public function step(): array
    {
        $lock = $this->job()->lock();
        if ($lock === null) {
            return ['state' => 'busy', 'job' => $this->job()->read(), 'result' => null];
        }
        $s = $this->job()->read();
        try {
            if ($s === null) {
                return ['state' => 'idle', 'job' => null, 'result' => null];
            }
            if ($s['status'] === 'failed') {
                return ['state' => 'failed', 'job' => $s, 'result' => null];
            }
            @set_time_limit(300);
            $deadline = microtime(true) + max(0, (int)($this->settings['restore_step_seconds'] ?? 15));
            if ($s['source'] === 'listed') {
                $this->backups->protect((string)$s['file']);
            }
            try {
                do {
                    $this->advance($s, $deadline);
                    if ($s['phase'] === 'done') {
                        return ['state' => 'done', 'job' => $s, 'result' => $this->finished($s)];
                    }
                    $s['updated_at'] = $this->clock->now();
                    $this->job()->write($s);
                } while (microtime(true) < $deadline);
            } catch (\Throwable $e) {
                $s['status'] = 'failed';
                $s['error'] = $e->getMessage();
                $s['updated_at'] = $this->clock->now();
                error_log('RealmForge restore failed in step ' . (string)$s['phase'] . ': ' . $e->getMessage());
                $this->job()->write($s);
                return ['state' => 'failed', 'job' => $s, 'result' => null];
            }
            return ['state' => 'running', 'job' => $s, 'result' => null];
        } finally {
            $this->job()->unlock($lock);
        }
    }

    /** Let a stopped job try its step again. */
    public function retry(): void
    {
        $lock = $this->job()->lock() ?? throw new RestoreError('A step is running right now. Wait a moment.');
        try {
            $s = $this->job()->read();
            if ($s !== null && $s['status'] === 'failed') {
                $s['status'] = 'running';
                $s['error'] = null;
                $this->job()->write($s);
            }
        } finally {
            $this->job()->unlock($lock);
        }
    }

    /**
     * Give the restore up before the swap: the spare tables are dropped, an uploaded file is deleted and the site opens. The live
     * data was never touched.
     * @throws RestoreError when it is too late
     */
    public function cancel(): void
    {
        $lock = $this->job()->lock() ?? throw new RestoreError('A step is running right now. Wait a moment.');
        try {
            $s = $this->job()->read();
            if ($s === null) {
                return;
            }
            if (!in_array($s['phase'], ['backup', 'load', 'swap'], true) || ($s['phase'] === 'swap' && !$this->shadowsPresent($s))) {
                throw new RestoreError('The live data has been replaced already, so the restore cannot be cancelled. Try the step again, or leave maintenance.');
            }
            $this->dropTables(array_filter($this->liveTables(), static fn(string $t): bool => str_starts_with($t, DumpReader::SHADOW)));
            $this->forgetUpload($s);
            $this->job()->remove();
            error_log('RealmForge restore cancelled before the swap; the live data was not changed.');
        } finally {
            $this->job()->unlock($lock);
        }
    }

    /**
     * After the swap, when the pending migrations keep failing: leave maintenance without them. They wait on the admin dashboard.
     * @throws RestoreError when the data is not in place yet
     */
    public function leave(): void
    {
        $lock = $this->job()->lock() ?? throw new RestoreError('A step is running right now. Wait a moment.');
        try {
            $s = $this->job()->read();
            if ($s !== null) {
                if (!in_array($s['phase'], ['migrate', 'finish'], true)) {
                    throw new RestoreError('The data is not all in place yet, so maintenance cannot be left.');
                }
                $s['skip_migrate'] = true;
                $s['phase'] = 'finish';
                $s['status'] = 'running';
                $s['error'] = null;
                $this->job()->write($s);
            }
        } finally {
            $this->job()->unlock($lock);
        }
    }

    /**
     * How far the job has got, for the progress page.
     * @param array<string,mixed> $s
     * @return array{label:string, percent:int, step:int, steps:int}
     */
    public static function progress(array $s): array
    {
        $labels = [
            'backup' => 'Taking a fresh backup of the live data first',
            'load' => 'Loading the backup into spare tables (the live data is not touched yet)',
            'swap' => 'Switching the data over',
            'cleanup' => 'Removing the old data',
            'constraints' => 'Restoring the links between tables',
            'migrate' => 'Updating the data to this version of the engine',
            'finish' => 'Finishing',
        ];
        $phase = (string)$s['phase'];
        $index = max(0, (int)array_search($phase, self::PHASES, true));
        $within = $phase === 'load' && (int)$s['bytes'] > 0 ? min(1.0, (int)$s['offset'] / (int)$s['bytes']) : 0.0;
        $weights = [0, 15, 80, 85, 90, 95, 98];
        $next = $weights[$index + 1] ?? 100;
        return ['label' => $labels[$phase] ?? $phase, 'percent' => (int)round($weights[$index] + ($next - $weights[$index]) * $within),
            'step' => $index + 1, 'steps' => count(self::PHASES)];
    }

    // ------------------------------------------------------------------ the steps

    /** @param array<string,mixed> $s */
    private function advance(array &$s, float $deadline): void
    {
        match ($s['phase']) {
            'backup' => $this->phaseBackup($s, $deadline),
            'load' => $this->phaseLoad($s, $deadline),
            'swap' => $this->phaseSwap($s),
            'cleanup' => $this->phaseCleanup($s),
            'constraints' => $this->phaseConstraints($s, $deadline),
            'migrate' => $this->phaseMigrate($s),
            'finish' => $this->phaseFinish($s),
            default => throw new RestoreError('The restore job is in an unknown step: ' . (string)$s['phase']),
        };
    }

    /** @param array<string,mixed> $s */
    private function phaseBackup(array &$s, float $deadline): void
    {
        $b = $this->backups;
        if ($s['pre_backup'] !== null && $b->running() === null && $b->path((string)$s['pre_backup']) === null) {
            $s['pre_backup'] = null;   // that backup failed: take another
        }
        if ($s['pre_backup'] === null) {
            if ($b->running() !== null) {
                throw new RestoreError('A backup is being written by something else. Wait until it is finished, then try again.');
            }
            $s['pre_backup'] = $this->startBackup();
            $this->job()->write($s);
        }
        while (true) {
            if ($b->running() === null) {
                if ($b->path((string)$s['pre_backup']) === null) {
                    throw new RestoreError('The backup taken before the restore did not finish' . ($b->lastError() === null ? '' : ': ' . $b->lastError())
                        . '. Nothing was restored.');
                }
                $s['phase'] = 'load';
                return;
            }
            $b->step();
            if (microtime(true) >= $deadline) {
                return;
            }
        }
    }

    /** Start the backup of the live data. @return string its file name */
    private function startBackup(): string
    {
        $this->backups->start();
        $running = $this->backups->running();
        return $running === null ? throw new RestoreError('The backup of the live data did not start.') : (string)$running['file'];
    }

    /** @param array<string,mixed> $s */
    private function phaseLoad(array &$s, float $deadline): void
    {
        $path = $this->path((string)$s['source'], (string)$s['file']) ?? throw new RestoreError('The backup file is gone.');
        if ($s['dirty']) {
            // the last step stopped without saving how far it got: load the table it was in again from its start
            $s['offset'] = $s['table_start'];
            $s['table'] = null;
            $s['columns'] = [];
        }
        if (!$s['cleared']) {
            $this->dropTables(array_filter($this->liveTables(), static fn(string $t): bool => str_starts_with($t, DumpReader::SHADOW)
                || str_starts_with($t, DumpReader::OLD)));
            $s['cleared'] = true;
        }
        $s['dirty'] = true;
        $this->job()->write($s);
        $pdo = $this->db->connection();
        $gz = DumpReader::open($path);
        $reader = new DumpReader($this->inspector->isKnown(...));
        if ($s['offset'] > 0) {
            if (gzseek($gz, (int)$s['offset']) !== 0) {
                throw new RestoreError('The backup file cannot be read to where the restore stopped.');
            }
            $reader->resume((int)$s['offset'], $s['table'], $s['columns']);
        }
        $before = $reader->offset();
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
            foreach ($reader->events($gz) as $e) {
                switch ($e['type']) {
                    case 'drop':
                        $s['table_start'] = $before;
                        $pdo->exec('DROP TABLE IF EXISTS `' . DumpReader::shadow((string)$e['table']) . '`');
                        break;
                    case 'create':
                        $pdo->exec((string)$e['ddl']);
                        $s['table'] = $e['table'];
                        $s['columns'] = $e['columns'];
                        $s['loaded'][$e['table']] = 0;
                        if ($e['deferred'] !== []) {
                            $s['deferred'][$e['table']] = $e['deferred'];
                        }
                        break;
                    case 'insert':
                        $this->insert((string)$e['table'], $e['columns'], $e['rows']);
                        $s['loaded'][$e['table']] += count($e['rows']);
                        break;
                    case 'end':
                        $s['phase'] = 'swap';
                        break;
                }
                $before = $reader->offset();
                $s['offset'] = $before;
                if (!$pdo->inTransaction() && $e['type'] === 'create') {
                    $pdo->beginTransaction();   // creating a table commits what came before it
                }
                // a step may stop only where the reader can go on from: after a table's definition or its rows
                if ($e['type'] === 'end' || (($e['type'] === 'create' || $e['type'] === 'insert') && microtime(true) >= $deadline)) {
                    break;
                }
            }
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            gzclose($gz);
        }
        $s['dirty'] = false;
    }

    /** @param list<string> $columns @param list<list<?string>> $rows */
    private function insert(string $table, array $columns, array $rows): void
    {
        $list = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $columns));
        $one = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, max(1, intdiv(60000, count($columns)))) as $chunk) {
            $this->db->query('INSERT INTO `' . DumpReader::shadow($table) . "` ($list) VALUES " . implode(',', array_fill(0, count($chunk), $one)),
                array_merge(...$chunk));
        }
    }

    /** @param array<string,mixed> $s */
    private function phaseSwap(array &$s): void
    {
        if (!$this->shadowsPresent($s)) {
            $s['phase'] = 'cleanup';   // the swap was done, and the step stopped before it was written down
            return;
        }
        $live = $this->liveTables();
        foreach ($s['expected'] as $table => $rows) {
            $shadow = DumpReader::shadow((string)$table);
            if (!in_array($shadow, $live, true)) {
                throw new RestoreError("The spare table for $table is missing, so the backup was not loaded completely.");
            }
            if ((int)$this->db->fetchValue('SELECT COUNT(*) FROM `' . $shadow . '`') !== (int)$rows) {
                throw new RestoreError("The spare table for $table does not hold the rows the backup has ($rows).");
            }
        }
        $moves = [];
        foreach ($live as $table) {
            if (!str_starts_with($table, DumpReader::SHADOW) && !str_starts_with($table, DumpReader::OLD) && $this->inspector->isKnown($table)) {
                $moves[] = '`' . $table . '` TO `' . DumpReader::OLD . $table . '`';
            }
        }
        foreach (array_keys($s['expected']) as $table) {
            $moves[] = '`' . DumpReader::shadow((string)$table) . '` TO `' . $table . '`';
        }
        $this->withoutForeignKeys(fn() => $this->db->connection()->exec('RENAME TABLE ' . implode(', ', $moves)));
        $s['phase'] = 'cleanup';
        $this->job()->write($s);
    }

    /** @param array<string,mixed> $s */
    private function phaseCleanup(array &$s): void
    {
        $this->dropTables(array_filter($this->liveTables(), static fn(string $t): bool => str_starts_with($t, DumpReader::OLD)));
        $s['phase'] = 'constraints';
    }

    /** @param array<string,mixed> $s */
    private function phaseConstraints(array &$s, float $deadline): void
    {
        foreach ($s['deferred'] as $table => $defs) {
            if (in_array($table, $s['constraints_done'], true)) {
                continue;
            }
            $have = array_map('strval', array_column($this->db->fetchAll(
                'SELECT constraint_name AS c FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = :t',
                ['t' => $table]), 'c'));
            $add = [];
            foreach ($defs as $def) {
                if (preg_match('/^CONSTRAINT `([^`]+)`/', (string)$def, $m) === 1 && !in_array($m[1], $have, true)) {
                    $add[] = 'ADD ' . $def;
                }
            }
            if ($add !== []) {
                $this->withoutForeignKeys(fn() => $this->db->connection()->exec('ALTER TABLE `' . $table . '` ' . implode(', ', $add)));
            }
            $s['constraints_done'][] = $table;
            if (microtime(true) >= $deadline) {
                return;
            }
        }
        // a backup is dumped while its own job is still 'running': restored, that row would be a backup nobody is writing
        $this->db->execute("DELETE FROM backup_jobs WHERE status = 'running'");
        $s['phase'] = 'migrate';
    }

    /** @param array<string,mixed> $s */
    private function phaseMigrate(array &$s): void
    {
        $result = (new Migrator($this->db, $this->ruleset, $this->root, Rulesets::family($this->ruleset)))->migrate();
        $s['applied'] = array_merge($s['applied'], $result['applied']);
        if (!$result['success']) {
            throw new RestoreError('The data is restored, but the migrations it needs failed: ' . (string)($result['error'] ?? 'unknown error')
                . ' You can try again, or leave maintenance and apply them from the admin dashboard.');
        }
        $s['phase'] = 'finish';
    }

    /** @param array<string,mixed> $s */
    private function phaseFinish(array &$s): void
    {
        $admin = (array)$s['admin'];
        if (!$s['logged']) {
            $this->log($s, $admin);
            $s['logged'] = true;
            $this->job()->write($s);
        }
        SessionEpoch::bump($this->dir);
        $this->forgetUpload($s);
        $this->job()->remove();
        $s['phase'] = 'done';
    }

    /**
     * The admin log row and the scheduler log line, written after the data is in place (so the restored data does not erase them).
     * The log row names the admin's id only when the restored accounts hold that same person; the admin's name is in it either way.
     * @param array<string,mixed> $s @param array<string,mixed> $admin
     */
    private function log(array $s, array $admin): void
    {
        $id = $admin['user_id'] === null ? null : (int)$admin['user_id'];
        try {
            $same = $id !== null && $this->db->fetchValue('SELECT username FROM users WHERE user_id = :id', ['id' => $id]) === $admin['name'];
        } catch (\PDOException) {
            $same = false;
        }
        $changes = [
            'backup' => $s['source'] === 'listed' ? $s['file'] : 'uploaded file, made ' . ($s['created'] ?? 'at an unknown time') . ' UTC',
            'source' => $s['source'] === 'listed' ? 'listed' : 'upload',
            'pre_restore_backup' => $s['pre_backup'],
            'engine' => ['from' => $s['engine_from'], 'to' => $s['engine_to']],
            'migrations_applied' => count((array)$s['applied']),
            'admin_name' => $admin['name'],
        ];
        if ($s['sha256'] !== null) {
            $changes['sha256'] = $s['sha256'];
        }
        if ($s['skip_migrate']) {
            $changes['migrations_skipped'] = true;
        }
        try {
            (new AdminLog($this->db, $this->clock))->record(0, 'backup.restore', $changes, (string)$s['reason'], (string)$admin['address'],
                $same ? $id : null);
            $this->db->execute("INSERT INTO scheduler_log (task_name, status, result, duration_ms, run_time)
                VALUES ('restore', 'success', :r, :ms, UTC_TIMESTAMP())", [
                'r' => mb_substr('Restored ' . ($s['source'] === 'listed' ? $s['file'] : 'an uploaded backup') . ' (' . count((array)$s['tables'])
                    . ' tables); the backup taken first is ' . $s['pre_backup'], 0, 1000),
                'ms' => max(0, ($this->clock->now() - (int)$s['started_at']) * 1000)]);
        } catch (\PDOException $e) {
            error_log('RealmForge restore: the log rows could not be written: ' . $e->getMessage());
        }
        error_log('RealmForge restore finished: ' . json_encode($changes));
    }

    /**
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function finished(array $s): array
    {
        return ['pre_backup' => $s['pre_backup'], 'tables' => count((array)$s['tables']), 'rows' => array_sum((array)$s['expected']),
            'applied' => (array)$s['applied'], 'skipped_migrations' => (bool)$s['skip_migrate']];
    }

    /** @param array<string,mixed> $s */
    private function forgetUpload(array $s): void
    {
        if ($s['source'] === 'upload' && preg_match(self::UPLOAD_PATTERN, (string)$s['file']) === 1) {
            @unlink($this->uploadPath((string)$s['file']));
        }
    }

    /** True while at least one spare table of the backup is there: the swap has not happened. @param array<string,mixed> $s */
    private function shadowsPresent(array $s): bool
    {
        $live = $this->liveTables();
        foreach (array_keys($s['expected']) as $table) {
            if (in_array(DumpReader::shadow((string)$table), $live, true)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private function liveTables(): array
    {
        return array_map('strval', array_column($this->db->fetchAll(
            "SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"), 't'));
    }

    /** @param iterable<string> $tables */
    private function dropTables(iterable $tables): void
    {
        $this->withoutForeignKeys(function () use ($tables): void {
            foreach ($tables as $table) {
                $this->db->connection()->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        });
    }

    /** Run $work with foreign key checks off on this connection (the backup has none to check yet, and the tables are replaced as a whole). */
    private function withoutForeignKeys(callable $work): void
    {
        $this->db->execute('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $work();
        } finally {
            $this->db->execute('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function uploadPath(string $id): string
    {
        return $this->dir . '/' . self::UPLOAD_PREFIX . $id . '.sql.gz';
    }

    /** @return list<string> the migrations this code has for the ruleset, named as schema_migrations names them */
    private function migrationNames(): array
    {
        return array_keys((new Migrator($this->db, $this->ruleset, $this->root, Rulesets::family($this->ruleset)))->files());
    }
}
