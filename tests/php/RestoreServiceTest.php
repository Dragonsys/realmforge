<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminRoles;
use RealmForge\Core\BackupService;
use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\Players;
use RealmForge\Core\RestoreError;
use RealmForge\Core\RestoreJob;
use RealmForge\Core\RestoreService;
use RealmForge\Core\SessionEpoch;
use RealmForge\Services\Migrator;
use RealmForge\Version;

/**
 * Restoring a backup (RestoreService) against real databases: the full round trip with the backup taken first, the job running in
 * many small steps and surviving a cut-short one, a failure before the swap that changes nothing, an older backup that gets the
 * newer migrations, the checks that refuse a backup (another ruleset, newer than the code, not the format, too big), uploads,
 * the confirmation, the admin log row and the session mark. Each test restores into a database of its own.
 */
final class RestoreServiceTest extends DbTestCase
{
    private const T0 = 1_800_000_000;

    /** @var list<string> */
    private array $databases = [];
    private string $dir = '';
    private Clock $clock;

    public function setUp(): void
    {
        $this->clock = new Clock(self::T0);
        $this->dir = sys_get_temp_dir() . '/rf_restore_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    public function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
        foreach ($this->databases as $name) {
            DbTestCase::dropDatabase($name);
        }
        $this->databases = [];
    }

    /** A database of its own, migrated like a new install (or with another migrations folder, for an older version). */
    private function fresh(?string $root = null): Database
    {
        $name = DbTestCase::createDatabase();
        $this->assertTrue(is_string($name));
        $this->databases[] = (string)$name;
        $db = new Database(['database' => DbTestCase::serverSettings() + ['database' => $name]]);
        $result = (new Migrator($db, 'hearthvale', $root, 'empire'))->migrate();
        $this->assertTrue($result['success'], (string)($result['error'] ?? ''));
        return $db;
    }

    /** @param array<string,mixed> $settings */
    private function backups(Database $db, array $settings = []): BackupService
    {
        return new BackupService($db, $this->clock, ['dir' => $this->dir, 'rows_per_run' => 100000, 'keep' => 20] + $settings, 'hearthvale');
    }

    /** @param array<string,mixed> $settings */
    private function service(Database $db, array $settings = []): RestoreService
    {
        $settings = ['dir' => $this->dir, 'rows_per_run' => 100000, 'keep' => 20] + $settings;
        return new RestoreService($db, $this->clock, new BackupService($db, $this->clock, $settings, 'hearthvale'), $settings, 'hearthvale');
    }

    /** Make a finished backup now, and move the clock on so the next has another name. */
    private function backup(Database $db, BackupService $backups): string
    {
        $backups->start();
        for ($i = 0; $i < 1000 && $backups->running() !== null; $i++) {
            $backups->step();
        }
        $this->clock->advance(60);
        return $backups->list()[0]['name'];
    }

    private function players(Database $db, int $n, string $prefix = 'player'): void
    {
        $players = new Players($db, $this->clock);
        for ($i = 0; $i < $n; $i++) {
            $players->register("$prefix$i", "$prefix$i@example.test", 'password-123');
        }
    }

    /** @return array{user_id:?int, name:?string, address:string} */
    private static function admin(?int $id = null, ?string $name = null): array
    {
        return ['user_id' => $id, 'name' => $name, 'address' => '203.0.113.7'];
    }

    /**
     * Step the job to its end.
     * @return array{state:string, steps:int, result:?array<string,mixed>}
     */
    private function finish(RestoreService $restore, int $limit = 3000): array
    {
        for ($steps = 1; $steps <= $limit; $steps++) {
            $step = $restore->step();
            if ($step['state'] !== 'running') {
                return ['state' => $step['state'], 'steps' => $steps, 'result' => $step['result']];
            }
        }
        throw new AssertionFailed("The restore did not finish in $limit steps");
    }

    private function count(Database $db, string $table): int
    {
        return (int)$db->fetchValue("SELECT COUNT(*) FROM `$table`");
    }

    private function foreignKeys(Database $db): int
    {
        return (int)$db->fetchValue('SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()');
    }

    /** @return list<string> */
    private function spareTables(Database $db): array
    {
        return array_map(static fn(array $r): string => (string)$r['t'], $db->fetchAll(
            "SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()
             AND (table_name LIKE 'rfr\\_%' OR table_name LIKE 'rfo\\_%')"));
    }

    /** A backup file edited as text, saved under the name of a listed backup. @param callable(string):string $edit */
    private function edited(string $name, callable $edit, string $as = 'realmforge-20200101-000000.sql.gz'): string
    {
        file_put_contents("$this->dir/$as", gzencode($edit($this->plain($name))));
        return $as;
    }

    /** The text of a backup in the folder (all the gzip members of it). */
    private function plain(string $name): string
    {
        return (string)file_get_contents('compress.zlib://' . $this->dir . '/' . $name);
    }

    // ------------------------------------------------------------------ the round trip

    public function testABackupIsRestoredAfterAFreshBackupOfTheLiveDataAndTheOldTablesAreGone(): void
    {
        $db = $this->fresh();
        $this->players($db, 5);
        $db->execute("INSERT INTO announcements (message, created_at) VALUES ('before', 1)");
        $backups = $this->backups($db, ['keep' => 1]);
        $name = $this->backup($db, $backups);
        $users = $this->count($db, 'users');
        $links = $this->foreignKeys($db);
        $this->assertTrue($links > 0);

        // what happens afterwards
        $db->execute("DELETE FROM users WHERE username IN ('player0', 'player1')");
        $db->execute("INSERT INTO announcements (message, created_at) VALUES ('after', 2)");
        $this->players($db, 1, 'newcomer');
        $db->execute("UPDATE users SET email = 'changed@example.test' WHERE username = 'player4'");

        $restore = $this->service($db, ['keep' => 1]);
        $restore->start('listed', $name, self::admin(), 'Rolling back the mistake', true, 'token');
        $this->assertTrue(RestoreJob::active($this->dir), 'the site is in maintenance from here');
        $done = $this->finish($restore);

        $this->assertSame('done', $done['state']);
        $this->assertFalse(RestoreJob::active($this->dir), 'and out of it again');
        $this->assertSame($users, $this->count($db, 'users'));
        $this->assertSame(['before'], array_column($db->fetchAll('SELECT message FROM announcements'), 'message'));
        $this->assertSame('player4@example.test', $db->fetchValue("SELECT email FROM users WHERE username = 'player4'"));
        $this->assertSame(0, (int)$db->fetchValue("SELECT COUNT(*) FROM users WHERE username = 'newcomer0'"));
        $this->assertSame([], $this->spareTables($db), 'no spare or old table is left');
        $this->assertSame($links, $this->foreignKeys($db), 'the foreign keys are back');
        $this->assertTrue($this->count($db, 'schema_migrations') > 20);

        // the backup taken first holds what was live, and the one restored was not pruned away (keep is 1)
        $names = array_column($this->backups($db)->list(), 'name');
        $this->assertSame(2, count($names), 'the source and the backup taken first');
        $this->assertTrue(in_array($name, $names, true), 'the source backup is kept');
        $before = $done['result']['pre_backup'];
        $this->assertTrue(in_array($before, $names, true));
        $info = $this->service($db)->inspect('listed', $before)['info'];
        $this->assertSame(['rows' => $users - 2 + 1], ['rows' => $info['rows']['users']], 'it has the data as it was live');
        $this->assertTrue($done['result']['tables'] > 40 && $done['result']['rows'] > 5);
    }

    public function testTheAdminLogAndTheSchedulerLogAreWrittenAfterTheRestoreAndAllSessionsEnd(): void
    {
        $db = $this->fresh();
        $this->players($db, 3, 'boss');
        $boss = (int)$db->fetchValue("SELECT user_id FROM users WHERE username = 'boss1'");
        $name = $this->backup($db, $this->backups($db));
        $db->execute('DELETE FROM admin_log');
        $db->execute("INSERT INTO admin_log (created_at, admin_address, user_id, action, changes, reason) VALUES (1, 'x', 1, 'player.rename', '{}', 'live row')");
        $this->assertSame('', SessionEpoch::current($this->dir));

        $restore = $this->service($db);
        $restore->start('listed', $name, self::admin($boss, 'boss1'), '  Back to Tuesday  ', true, 'token');
        $this->finish($restore);

        $rows = $db->fetchAll('SELECT * FROM admin_log ORDER BY log_id');
        $this->assertSame(1, count($rows), 'the live row is gone with the live data, the restore wrote its own after');
        $row = $rows[0];
        $this->assertSame(['backup.restore', 0, $boss, 'Back to Tuesday', '203.0.113.7', self::T0 + 60], [$row['action'], (int)$row['user_id'],
            (int)$row['admin_user_id'], $row['reason'], $row['admin_address'], (int)$row['created_at']], 'user_id 0 is the server, admin_user_id the admin');
        $changes = json_decode((string)$row['changes'], true);
        $this->assertSame($name, $changes['backup']);
        $this->assertSame('listed', $changes['source']);
        $this->assertSame(['from' => Version::VERSION, 'to' => Version::VERSION], $changes['engine']);
        $this->assertTrue(str_starts_with((string)$changes['pre_restore_backup'], 'realmforge-'));
        $this->assertSame('boss1', $changes['admin_name']);
        $this->assertSame('restore', $db->fetchValue("SELECT task_name FROM scheduler_log ORDER BY log_id DESC LIMIT 1"));
        $this->assertTrue(SessionEpoch::current($this->dir) !== '', 'every session started before now is ended');
    }

    public function testTheLogDoesNotNameAnAdminWhoIsNotInTheRestoredAccounts(): void
    {
        $db = $this->fresh();
        $this->players($db, 2);
        $name = $this->backup($db, $this->backups($db));
        $this->players($db, 1, 'later');
        $later = (int)$db->fetchValue("SELECT user_id FROM users WHERE username = 'later0'");

        $restore = $this->service($db);
        $restore->start('listed', $name, self::admin($later, 'later0'), 'It was me', true, 'token');
        $this->finish($restore);
        $row = $db->fetchOne('SELECT * FROM admin_log');
        $this->assertNull($row['admin_user_id'], 'the account is not in the backup, and its id could be someone else by now');
        $this->assertSame('later0', json_decode((string)$row['changes'], true)['admin_name']);

        $db2 = $this->fresh();
        $this->players($db2, 1);
        $second = $this->service($db2);
        $second->start('listed', $this->backup($db2, $this->backups($db2)), self::admin(null, null), 'Server password', true, 'token');
        $this->finish($second);
        $this->assertNull($db2->fetchOne('SELECT * FROM admin_log')['admin_user_id'], 'the server password has no account');
    }

    public function testItRunsInSmallStepsAndAStepCutShortIsRedoneNotRepeated(): void
    {
        $db = $this->fresh();
        $this->players($db, 12);
        $db->execute("INSERT INTO announcements (message, created_at) VALUES ('one', 1), ('two', 2), ('three', 3)");
        $name = $this->backup($db, $this->backups($db, ['rows_per_run' => 20]));
        $expected = ['users' => $this->count($db, 'users'), 'announcements' => 3];
        $db->execute('DELETE FROM announcements');
        $db->execute("DELETE FROM users WHERE username = 'player3'");

        $restore = $this->service($db, ['restore_step_seconds' => 0, 'rows_per_run' => 20]);
        $restore->start('listed', $name, self::admin(), 'Small steps', true, 'token');
        $job = $restore->job();
        $cut = false;
        $phases = [];
        for ($steps = 0; $steps < 4000; $steps++) {
            $state = $job->read();
            if ($state === null) {
                break;
            }
            $phases[$state['phase']] = true;
            if (!$cut && $state['phase'] === 'load' && $state['table'] === 'users' && ($state['loaded']['users'] ?? 0) > 0) {
                // a step that stopped without saving how far it got: rows of this table are in its spare table already
                $cut = true;
                $state['dirty'] = true;
                $job->write($state);
            }
            $step = $restore->step();
            $this->assertTrue($step['state'] !== 'failed', (string)($step['job']['error'] ?? ''));
            if ($step['state'] === 'done') {
                break;
            }
        }
        $this->assertTrue($cut, 'the cut-short step was simulated');
        $this->assertTrue($steps > 30, "it took many steps ($steps)");
        $this->assertSame(['backup', 'load', 'swap', 'cleanup', 'constraints', 'migrate', 'finish'], array_keys($phases));
        $this->assertSame($expected['users'], $this->count($db, 'users'));
        $this->assertSame($expected['announcements'], $this->count($db, 'announcements'));
        $this->assertSame([], $this->spareTables($db));
    }

    public function testAFailureBeforeTheSwapChangesNothingAndCanBeTriedAgainOrCancelled(): void
    {
        $db = $this->fresh();
        $this->players($db, 4);
        $name = $this->backup($db, $this->backups($db));
        $this->players($db, 1, 'live');
        $users = $this->count($db, 'users');

        $restore = $this->service($db);
        $restore->start('listed', $name, self::admin(), 'Will fail', true, 'token');
        // the file is cut short after it was checked
        $path = "$this->dir/$name";
        file_put_contents($path, substr((string)file_get_contents($path), 0, 9000));
        $result = $this->finish($restore);

        $this->assertSame('failed', $result['state']);
        $job = $restore->job()->read();
        $this->assertSame('load', $job['phase']);
        $this->assertTrue($job['error'] !== null && $job['pre_backup'] !== null, 'the error and the backup taken first are named');
        $this->assertTrue(RestoreJob::active($this->dir), 'the site stays in maintenance');
        $this->assertSame($users, $this->count($db, 'users'), 'the live data was not touched');
        $this->assertSame('failed', $restore->step()['state'], 'a stopped job waits for the admin');
        $restore->retry();
        $this->assertSame('failed', $this->finish($restore)['state'], 'it fails again for the same reason');

        $restore->cancel();
        $this->assertFalse(RestoreJob::active($this->dir), 'cancelling opens the site');
        $this->assertSame([], $this->spareTables($db), 'and drops the spare tables');
        $this->assertSame($users, $this->count($db, 'users'));
        $this->assertSame('idle', $restore->step()['state']);
    }

    public function testTheSwapIsRefusedWhenASpareTableDoesNotHoldWhatTheBackupHas(): void
    {
        $db = $this->fresh();
        $this->players($db, 3);
        $name = $this->backup($db, $this->backups($db));
        $restore = $this->service($db, ['restore_step_seconds' => 0]);
        $restore->start('listed', $name, self::admin(), 'Check the counts', true, 'token');
        for ($i = 0; $i < 4000 && ($restore->job()->read()['phase'] ?? '') !== 'swap'; $i++) {
            $restore->step();
        }
        $db->execute("DELETE FROM rfr_users LIMIT 1");
        $step = $restore->step();
        $this->assertSame('failed', $step['state']);
        $this->assertContains('does not hold the rows the backup has', (string)$restore->job()->read()['error']);
        $this->assertSame(3, $this->count($db, 'users'), 'the live data is the old data');
        $restore->cancel();
    }

    public function testAnOlderBackupGetsTheNewerMigrationsAfterTheData(): void
    {
        $older = sys_get_temp_dir() . '/rf_old_root_' . bin2hex(random_bytes(4));
        mkdir("$older/database", 0777, true);
        $real = dirname(__DIR__, 2) . '/database/migrations';
        foreach (['core', 'shared', 'empire'] as $folder) {
            mkdir("$older/database/migrations/$folder", 0777, true);
            foreach (glob("$real/$folder/*.sql") ?: [] as $file) {
                if ($folder !== 'core' || !str_contains($file, '0016_')) {
                    copy($file, "$older/database/migrations/$folder/" . basename($file));
                }
            }
        }
        try {
            $db = $this->fresh($older);
            $this->assertSame(0, (int)$db->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'core/0016_player_admins'"));
            $this->players($db, 3);
            $name = $this->backup($db, $this->backups($db));
            $db->execute("DELETE FROM users WHERE username = 'player0'");
            // the code is newer than the data: bring the database up to it and edit the data; the old backup must be put right
            $this->assertTrue((new Migrator($db, 'hearthvale', null, 'empire'))->migrate()['success']);
            $this->assertTrue((int)$db->fetchValue("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                AND table_name = 'users' AND column_name = 'admin_role'") === 1);

            $restore = $this->service($db);
            $checked = $restore->inspect('listed', $name);
            $this->assertSame([], $checked['problems']);
            $this->assertSame(['core/0016_player_admins'], $checked['info']['pending']);
            $restore->start('listed', $name, self::admin(), 'Old data', true, 'token');
            $done = $this->finish($restore);

            $this->assertSame('done', $done['state']);
            $this->assertSame(['core/0016_player_admins'], $done['result']['applied']);
            $this->assertSame(3, $this->count($db, 'users'));
            $this->assertSame(1, (int)$db->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'core/0016_player_admins'"));
            $this->assertSame(1, (int)$db->fetchValue("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                AND table_name = 'users' AND column_name = 'admin_role'"), 'the migration ran on the restored data');
            $this->assertSame(1, $this->count($db, 'admin_log'), 'and the log row was written after it');
        } finally {
            foreach (glob("$older/database/migrations/*/*.sql") ?: [] as $file) {
                unlink($file);
            }
            foreach (glob("$older/database/migrations/*") ?: [] as $folder) {
                rmdir($folder);
            }
            rmdir("$older/database/migrations");
            rmdir("$older/database");
            rmdir($older);
        }
    }

    // ------------------------------------------------------------------ what is refused

    private function refusal(callable $work): string
    {
        try {
            $work();
        } catch (RestoreError $e) {
            return $e->getMessage();
        }
        throw new AssertionFailed('Expected the restore to be refused');
    }

    public function testABackupOfAnotherRulesetOrANewerEngineIsRefusedBeforeAnythingChanges(): void
    {
        $db = $this->fresh();
        $this->players($db, 2);
        $name = $this->backup($db, $this->backups($db));
        $restore = $this->service($db);

        $other = $this->edited($name, static fn(string $sql): string => str_replace('-- ruleset: hearthvale', '-- ruleset: baronies', $sql));
        $why = $this->refusal(fn() => $restore->start('listed', $other, self::admin(), 'x', true, 'token'));
        $this->assertContains('of the ruleset "baronies", but the server runs "hearthvale"', $why);
        $this->assertContains('Switch the server to that ruleset first', $why);

        $newer = $this->edited($name, static fn(string $sql): string => str_replace('-- engine: ' . Version::VERSION, '-- engine: 9.0.0', $sql),
            'realmforge-20200101-000001.sql.gz');
        $this->assertContains('newer than this server', $this->refusal(fn() => $restore->start('listed', $newer, self::admin(), 'x', true, 'token')));

        $db->execute("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('core/0099_future', 'abc', UTC_TIMESTAMP())");
        $future = $this->backup($db, $this->backups($db));
        $db->execute("DELETE FROM schema_migrations WHERE name = 'core/0099_future'");
        $this->assertContains('newer RealmForge', $this->refusal(fn() => $restore->start('listed', $future, self::admin(), 'x', true, 'token')));

        $this->assertFalse(RestoreJob::active($this->dir), 'no job was made');
        $this->assertSame(2, $this->count($db, 'users'));
        $this->assertSame([], $this->spareTables($db));
    }

    public function testAnOldBackupWhoseRulesetCannotBeToldIsRefusedAndOneThatCanIsNot(): void
    {
        $db = $this->fresh();
        $name = $this->backup($db, $this->backups($db));
        $restore = $this->service($db);
        $strip = static fn(string $sql): string => (string)preg_replace('/^-- (engine|ruleset|migrations): .*\n/m', '', $sql);

        $old = $this->edited($name, $strip);
        $this->assertContains('cannot be told', $this->refusal(fn() => $restore->start('listed', $old, self::admin(), 'x', true, 'token')));

        $db->execute("INSERT INTO settings (name, value, updated_at) VALUES ('game.ruleset', '\"hearthvale\"', 1)");
        $withSetting = $this->edited($this->backup($db, $this->backups($db)), $strip, 'realmforge-20200101-000002.sql.gz');
        $checked = $restore->inspect('listed', $withSetting);
        $this->assertSame([], $checked['problems']);
        $this->assertSame(['hearthvale', 'settings'], [$checked['info']['ruleset'], $checked['info']['ruleset_from']]);
        $this->assertNull($checked['info']['engine'], 'an older backup does not say its version');
    }

    public function testTheConfirmationNeedsTheTickAndAReason(): void
    {
        $db = $this->fresh();
        $name = $this->backup($db, $this->backups($db));
        $restore = $this->service($db);

        $this->assertContains('Tick the box', $this->refusal(fn() => $restore->start('listed', $name, self::admin(), 'A reason', false, 'token')));
        foreach (['', '   ', str_repeat('x', 256)] as $reason) {
            $this->assertContains('reason of 1 to 255 characters', $this->refusal(fn() => $restore->start('listed', $name, self::admin(), $reason, true, 'token')));
        }
        $this->assertContains('There is no such backup', $this->refusal(fn() => $restore->start('listed', '../../etc/passwd', self::admin(), 'x', true, 'token')));
        $this->assertContains('There is no such backup', $this->refusal(fn() => $restore->start('upload', str_repeat('a', 32), self::admin(), 'x', true, 'token')));
        $this->assertFalse(RestoreJob::active($this->dir));

        $restore->start('listed', $name, self::admin(), str_repeat('é', 255), true, 'token');   // 255 characters, 510 bytes
        $this->assertContains('already running', $this->refusal(fn() => $restore->start('listed', $name, self::admin(), 'again', true, 'token')));
        $restore->cancel();
    }

    public function testItDoesNotStartWhileABackupIsBeingWritten(): void
    {
        $db = $this->fresh();
        $name = $this->backup($db, $this->backups($db));
        $this->backups($db)->start();
        $this->assertContains('A backup is being written', $this->refusal(fn() => $this->service($db)->start('listed', $name, self::admin(), 'x', true, 'token')));
        $this->assertFalse(RestoreJob::active($this->dir));
    }

    public function testOnlyOneRequestRunsAStepAtATime(): void
    {
        $db = $this->fresh();
        $restore = $this->service($db);
        $this->assertSame('idle', $restore->step()['state']);
        $restore->start('listed', $this->backup($db, $this->backups($db)), self::admin(), 'x', true, 'token');
        $lock = $restore->job()->lock();
        $this->assertTrue($lock !== null);
        $this->assertSame('busy', $this->service($db)->step()['state'], 'another request holds the lock');
        $restore->job()->unlock($lock);
        $this->assertSame('done', $this->finish($restore)['state']);
    }

    public function testEveryRestorePageNeedsTheAdministratorRole(): void
    {
        foreach (['/admin/restore', '/admin/restore/file/realmforge-20270115-080000.sql.gz', '/admin/restore/upload/' . str_repeat('a', 32),
            '/admin/restore/upload', '/admin/restore/upload/' . str_repeat('a', 32) . '/discard', '/admin/restore/start', '/admin/restore/retry',
            '/admin/restore/cancel', '/admin/restore/leave'] as $path) {
            $this->assertSame(AdminRoles::ADMIN, AdminRoles::required($path), $path);
            $this->assertFalse(AdminRoles::allows(AdminRoles::GAMEMASTER, $path), "$path is closed to a gamemaster");
            $this->assertFalse(AdminRoles::allows(AdminRoles::MODERATOR, $path), "$path is closed to a moderator");
            $this->assertTrue(AdminRoles::allows(AdminRoles::ADMIN, $path));
        }
    }

    // ------------------------------------------------------------------ uploads

    /** @return array<string,mixed> the entry of $_FILES for a file made from $bytes */
    private function upload(string $bytes, int $error = UPLOAD_ERR_OK, ?int $size = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rfup');
        file_put_contents((string)$tmp, $bytes);
        return ['name' => '../../evil name.sql.gz', 'tmp_name' => $tmp, 'error' => $error, 'size' => $size ?? strlen($bytes)];
    }

    private function accept(RestoreService $restore, string $bytes, int $error = UPLOAD_ERR_OK, ?int $size = null): string
    {
        $file = $this->upload($bytes, $error, $size);
        try {
            return $restore->acceptUpload($file, static fn(string $from, string $to): bool => rename($from, $to));
        } finally {
            @unlink((string)$file['tmp_name']);
        }
    }

    /** @return list<string> */
    private function uploads(): array
    {
        return array_map('basename', glob($this->dir . '/restore-upload-*') ?: []);
    }

    public function testAnUploadIsCheckedWholeStoredUnderOurNameAndRestoresLikeAListedBackup(): void
    {
        $db = $this->fresh();
        $this->players($db, 4);
        $name = $this->backup($db, $this->backups($db));
        $bytes = (string)file_get_contents("$this->dir/$name");
        unlink("$this->dir/$name");
        $this->players($db, 1, 'extra');
        $restore = $this->service($db);

        $id = $this->accept($restore, $bytes);
        $this->assertTrue(preg_match('/^[0-9a-f]{32}$/', $id) === 1);
        $this->assertSame(["restore-upload-$id.sql.gz"], $this->uploads(), 'stored under a name of ours, not the name it came with');
        $this->assertSame([], $this->backups($db)->list(), 'it is not on the Backups page');
        $this->assertNull($this->backups($db)->path("restore-upload-$id.sql.gz"));
        $checked = $restore->inspect('upload', $id);
        $this->assertSame([[], 'hearthvale'], [$checked['problems'], $checked['info']['ruleset']]);

        $restore->start('upload', $id, self::admin(null, null), 'From my laptop', true, 'token');
        $this->assertSame('done', $this->finish($restore)['state']);
        $this->assertSame(4, $this->count($db, 'users'));
        $this->assertSame([], $this->uploads(), 'the uploaded file is deleted when it is done');
        $changes = json_decode((string)$db->fetchValue('SELECT changes FROM admin_log'), true);
        $this->assertSame('upload', $changes['source']);
        $this->assertSame(hash('sha256', $bytes), $changes['sha256']);
        $this->assertTrue(!str_contains((string)json_encode($changes), 'evil'), 'the name it came with is never kept');
    }

    public function testAnUploadThatIsTooBigNotGzipOrNotOursIsRefusedAndDeleted(): void
    {
        $db = $this->fresh();
        $name = $this->backup($db, $this->backups($db));
        $good = (string)file_get_contents("$this->dir/$name");
        $sql = $this->plain($name);
        $restore = $this->service($db, ['restore_max_mb' => 1]);

        $this->assertContains('larger than the limit of 1 MB', $this->refusal(fn() => $this->accept($restore, $good, UPLOAD_ERR_OK, 2 * 1048576)));
        $this->assertContains('bigger than this server accepts', $this->refusal(fn() => $this->accept($restore, '', UPLOAD_ERR_INI_SIZE)));
        $this->assertContains('Choose a .sql.gz', $this->refusal(fn() => $this->accept($restore, '', UPLOAD_ERR_NO_FILE)));
        $this->assertContains('did not finish', $this->refusal(fn() => $this->accept($restore, '', UPLOAD_ERR_PARTIAL)));
        $this->assertContains('not a gzip file', $this->refusal(fn() => $this->accept($restore, $sql)));
        $this->assertContains('not a gzip file', $this->refusal(fn() => $this->accept($restore, 'plain text')));
        $bomb = (string)gzencode(str_repeat('x', 100) . "\n");
        $this->assertContains('not a RealmForge backup', $this->refusal(fn() => $this->accept($restore, $bomb)));

        foreach ([
            'GRANT ALL ON *.* TO evil;' => 'not part of a RealmForge backup',
            "CREATE USER 'evil'@'%';" => 'not part of a RealmForge backup',
            'LOAD DATA INFILE \'/etc/passwd\' INTO TABLE users;' => 'not part of a RealmForge backup',
            'USE mysql;' => 'not part of a RealmForge backup',
        ] as $statement => $about) {
            $hostile = str_replace("\nDROP TABLE IF EXISTS `admin_log`;", "\n$statement\nDROP TABLE IF EXISTS `admin_log`;", $sql);
            $this->assertContains($about, $this->refusal(fn() => $this->accept($restore, (string)gzencode($hostile))));
        }
        $this->assertContains('does not belong to RealmForge', $this->refusal(fn() => $this->accept($restore, (string)gzencode(
            str_replace('`admin_log`', '`mysql_user`', $sql)))));
        $this->assertContains('is of the ruleset "sovereign"', $this->refusal(fn() => $this->accept($restore, (string)gzencode(
            str_replace('-- ruleset: hearthvale', '-- ruleset: sovereign', $sql)))));
        $this->assertContains('ends before the backup is complete', $this->refusal(fn() => $this->accept($restore, (string)gzencode(
            str_replace("\nSET FOREIGN_KEY_CHECKS = 1;\n", "\n", $sql)))));
        $this->assertSame([], $this->uploads(), 'every refused file was deleted again');
        $this->assertSame([], glob(sys_get_temp_dir() . '/rfup*') ?: [], 'and no temporary file is left');
    }

    public function testAnUploadNobodyConfirmedIsSweptAfterADayAndOneCanBeDiscarded(): void
    {
        $this->clock->set(time());
        $db = $this->fresh();
        $name = $this->backup($db, $this->backups($db));
        $bytes = (string)file_get_contents("$this->dir/$name");
        $restore = $this->service($db);
        $old = $this->accept($restore, $bytes);
        $new = $this->accept($restore, $bytes);
        touch("$this->dir/restore-upload-$old.sql.gz", time() - 2 * 86400);
        $restore->sweepUploads();
        $this->assertSame(["restore-upload-$new.sql.gz"], $this->uploads());
        $restore->discardUpload($new);
        $this->assertSame([], $this->uploads());
        $restore->discardUpload('../../etc/passwd');
        $this->assertTrue(true);
    }

    // ------------------------------------------------------------------ sessions

    public function testASessionStartedBeforeTheMarkIsEmptiedAndOneAfterItIsKept(): void
    {
        $session = ['player_id' => 7, 'player_version' => 0];
        $this->assertFalse(SessionEpoch::apply($session, ''), 'no mark yet: nothing ends');
        $this->assertSame(7, $session['player_id']);

        SessionEpoch::bump($this->dir);
        $mark = SessionEpoch::current($this->dir);
        $this->assertTrue(preg_match('/^[0-9a-f]{32}$/', $mark) === 1);
        $this->assertTrue(SessionEpoch::apply($session, $mark), 'a session older than the mark ends');
        $this->assertSame(['_epoch' => $mark], $session);
        $session['player_id'] = 9;
        $this->assertFalse(SessionEpoch::apply($session, $mark), 'one started under the mark stays');
        $this->assertSame(9, $session['player_id']);

        SessionEpoch::bump($this->dir);
        $this->assertTrue(SessionEpoch::apply($session, SessionEpoch::current($this->dir)), 'the next restore ends it again');
        $this->assertSame('', SessionEpoch::current(null));
        $this->assertSame('', SessionEpoch::current($this->dir . '/nowhere'));
    }
}
