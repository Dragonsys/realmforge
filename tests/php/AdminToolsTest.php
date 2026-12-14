<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Announcements;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\BackupService;
use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameSchedule;
use RealmForge\Core\Players;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

/**
 * The admin panel's services against a real database: stored settings, announcements, bans, personal API tokens and
 * background backups (written in batches, then restored into an empty database).
 */
final class AdminToolsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;
    private string $dir = '';

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['users', 'settings', 'announcements', 'backup_jobs'] as $table) {
            $db->execute("DELETE FROM $table");
        }
        $this->clock = new Clock(self::T0);
        $this->dir = sys_get_temp_dir() . '/rf_backups_' . bin2hex(random_bytes(4));
    }

    public function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private function player(string $name): int
    {
        return (new Players($this->db(), $this->clock))->register($name, "$name@example.test", 'password-123');
    }

    public function testSettingsAreStoredCheckedAndLaidOverTheConfig(): void
    {
        $s = new Settings($this->db(), $this->clock);
        $config = ['rounds' => ['auto_start' => false, 'days' => 42, 'name' => 'Round {n}'], 'database' => ['host' => 'x']];
        $form = ['rounds__auto_start' => '1', 'rounds__pause_hours' => '12', 'rounds__days' => '30', 'rounds__name' => 'Season {n}',
            'rounds__hall_of_fame' => '5', 'messages__per_hour' => '20', 'backups__interval_hours' => '6', 'backups__keep' => '3',
            'api__per_minute' => '120', 'turns__warn_percent' => '90', 'reports__stale_minutes' => '360', 'targets__idle_hours' => '72'];

        $this->assertSame(['rounds.days' => 'must be a whole number from 1 to 365'], $s->save(['rounds__days' => '0'] + $form));
        $this->assertSame([], $s->stored(), 'nothing is stored when one value is bad');
        $this->assertSame(['rounds.name' => 'must be 1 to 64 characters'], $s->save(['rounds__name' => ' '] + $form));

        $this->assertSame([], $s->save($form + ['database__host' => 'evil']));
        $applied = $s->apply($config);
        $this->assertSame([true, 30, 'Season {n}', 'x'], [$applied['rounds']['auto_start'], $applied['rounds']['days'],
            $applied['rounds']['name'], $applied['database']['host']]);
        $this->assertFalse($applied['backups']['enabled'], 'a box left unticked is off');
        $this->assertSame(120, Settings::current($applied)['api.per_minute']);

        $s->reset();
        $this->assertSame($config, $s->apply($config));
    }

    public function testAnnouncementsShowUntilTheyExpire(): void
    {
        $a = new Announcements($this->db(), $this->clock);
        $forever = $a->post('Welcome to the new season!');
        $a->post('Maintenance tonight', 2);
        $this->assertSame(['Maintenance tonight', 'Welcome to the new season!'], array_column($a->active(), 'message'));
        $this->clock->advance(2 * 3600);
        $this->assertSame(['Welcome to the new season!'], array_column($a->active(), 'message'));
        $this->assertSame(2, count($a->all()));
        $a->delete($forever);
        $this->assertSame([], $a->active());
        $this->refusal('bad_announcement', fn() => $a->post('  '));
        $this->refusal('bad_hours', fn() => $a->post('Hi', 0));
    }

    public function testBannedPlayersAreShutOut(): void
    {
        $players = new Players($this->db(), $this->clock);
        $ann = $this->player('ann');
        $this->player('bob');
        $this->assertSame(['bob', 'ann'], array_column($players->list(), 'username'));
        $this->assertSame(['ann'], array_column($players->list('an'), 'username'));
        $this->assertSame(1, $players->count('ann@'));
        $this->assertSame(0, $players->count('%'), 'wildcards are taken literally');

        $this->refusal('bad_ban_reason', fn() => $players->ban($ann, ''));
        $this->refusal('no_player', fn() => $players->ban(999999, 'spam'));
        $players->ban($ann, 'Multiple accounts');
        $row = $players->list('ann')[0];
        $this->assertSame([true, 'Multiple accounts', self::T0], [$row['banned'], $row['ban_reason'], $row['banned_at']]);
        $this->assertNull($players->authenticate('ann', 'password-123'));
        $this->assertNull($players->find($ann), 'an open session stops working');

        $players->unban($ann);
        $this->assertSame($ann, $players->authenticate('ann', 'password-123'));
        $this->assertNull($players->list('ann')[0]['ban_reason']);
    }

    public function testApiTokensAreKeptAsHashesAndStopForBannedPlayers(): void
    {
        $tokens = new ApiTokens($this->db(), $this->clock);
        $ann = $this->player('ann');
        $bob = $this->player('bob');
        $made = $tokens->create($ann, 'my script');
        $this->assertSame(1, preg_match('/^rf_[0-9a-f]{40}$/', $made['token']));
        $this->assertNull($this->db()->fetchValue('SELECT 1 FROM api_tokens WHERE token_hash = :t', ['t' => $made['token']]),
            'the token itself is not stored');

        $this->clock->advance(60);
        $this->assertSame(['user_id' => $ann, 'username' => 'ann', 'token_id' => $made['token_id']], $tokens->authenticate($made['token']));
        $this->assertSame(self::T0 + 60, $tokens->list($ann)[0]['last_used_at']);
        $this->assertNull($tokens->authenticate('rf_' . str_repeat('0', 40)));
        $this->assertNull($tokens->authenticate('nonsense'));

        $this->assertFalse($tokens->revoke($bob, $made['token_id']), 'not his token');
        (new Players($this->db(), $this->clock))->ban($ann, 'cheating');
        $this->assertNull($tokens->authenticate($made['token']));
        $this->assertTrue($tokens->revoke($ann, $made['token_id']));
        $this->assertSame([], $tokens->list($ann));

        for ($i = 0; $i < ApiTokens::MAX_PER_PLAYER; $i++) {
            $tokens->create($bob, "t$i");
        }
        $this->refusal('too_many_tokens', fn() => $tokens->create($bob, 'one more'));
        $this->refusal('bad_token_name', fn() => $tokens->create($bob, ''));
    }

    public function testABackupIsWrittenInBatchesAndRestoresTheDatabase(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->player("player$i");
        }
        (new Announcements($this->db(), $this->clock))->post("It's a \"quoted\"\nline; with a semicolon;");
        $backups = new BackupService($this->db(), $this->clock, ['dir' => $this->dir, 'rows_per_run' => 7, 'keep' => 2]);

        $this->assertContains('backed up', $backups->run(), 'the first run starts one');
        $this->assertSame([], $backups->list(), 'nothing is listed while it is being written');
        $this->assertTrue($backups->running() !== null);
        $this->assertSame($backups->running()['job_id'], $backups->start(), 'one backup at a time');
        $runs = 1;
        while ($backups->running() !== null && $runs < 100) {
            $last = $backups->step();
            $runs++;
        }
        $this->assertTrue($runs > 5, 'it took several runs');
        $this->assertContains('finished realmforge-20270115-080000.sql.gz', $last ?? '');
        $files = $backups->list();
        $this->assertSame(['realmforge-20270115-080000.sql.gz'], array_column($files, 'name'));
        $this->assertSame(self::T0, $files[0]['created_at']);
        $this->assertSame('no backup due', $backups->run());

        // Restore it into an empty database.
        $sql = '';
        $gz = gzopen((string)$backups->path($files[0]['name']), 'rb');
        while (!gzeof($gz)) {
            $sql .= gzread($gz, 65536);
        }
        gzclose($gz);
        $name = DbTestCase::createDatabase();
        $this->assertTrue(is_string($name));
        $copy = new Database(['database' => DbTestCase::serverSettings() + ['database' => $name]]);
        try {
            foreach (Migrator::statements($sql) as $statement) {
                $copy->execute($statement);
            }
            foreach (['users', 'schema_migrations', 'announcements'] as $table) {
                $this->assertSame((int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table"),
                    (int)$copy->fetchValue("SELECT COUNT(*) FROM $table"), "$table restored");
            }
            $this->assertSame("It's a \"quoted\"\nline; with a semicolon;", $copy->fetchValue('SELECT message FROM announcements'));
        } finally {
            DbTestCase::dropDatabase($name);
        }
    }

    public function testOldBackupsArePrunedAndOnlyBackupNamesAreServed(): void
    {
        $backups = new BackupService($this->db(), $this->clock, ['dir' => $this->dir, 'rows_per_run' => 100000, 'keep' => 2,
            'interval_hours' => 1]);
        foreach ([0, 3600, 7200] as $later) {
            $this->clock->set(self::T0 + $later);
            $backups->run();
            $this->assertNull($backups->running());
        }
        $this->assertSame(['realmforge-20270115-100000.sql.gz', 'realmforge-20270115-090000.sql.gz'], array_column($backups->list(), 'name'));
        $this->assertNull($backups->path('../config/local.php'));
        $this->assertNull($backups->path('realmforge-20270115-080000.sql.gz'), 'pruned');
        $this->assertTrue($backups->delete('realmforge-20270115-090000.sql.gz'));
        $this->assertSame(1, count($backups->list()));
    }

    public function testTheBackupTaskIsScheduledWhileBackupsAreOn(): void
    {
        $on = GameSchedule::build($this->db(), ['backups' => ['enabled' => true]] + static::$config)->taskNames();
        $off = GameSchedule::build($this->db(), ['backups' => ['enabled' => false]] + static::$config)->taskNames();
        $this->assertTrue(in_array('backup', $on, true));
        $this->assertFalse(in_array('backup', $off, true));
    }

    private function refusal(string $key, callable $work): void
    {
        try {
            $work();
        } catch (GameError $e) {
            $this->assertSame($key, $e->key);
            return;
        }
        throw new AssertionFailed("Expected the refusal $key");
    }
}
