<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Core\GameSchedule;
use RealmForge\Core\RateLimiter;
use RealmForge\Core\Scheduler;
use RealmForge\Services\Migrator;

/** The database layer, migrations, the scheduler and the rate limiter, against a real MySQL/MariaDB server. */
final class DatabaseTest extends DbTestCase
{
    public function setUp(): void
    {
        $this->db()->execute('DROP TABLE IF EXISTS t_probe');
        $this->db()->execute('CREATE TABLE t_probe (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(20) NOT NULL) ENGINE=InnoDB');
        $this->db()->execute('DELETE FROM scheduler_tasks');
        $this->db()->execute('DELETE FROM scheduler_log');
        $this->db()->execute('DELETE FROM rate_limits');
    }

    private function probeCount(): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM t_probe');
    }

    // ------------------------------------------------------------------ database

    public function testBindsTypesAndUsesUtf8mb4(): void
    {
        $db = $this->db();
        $db->execute('INSERT INTO t_probe (v) VALUES (:v)', ['v' => 'dragon 🐉']);
        $this->assertSame(1, $db->lastInsertId());
        $this->assertSame('dragon 🐉', $db->fetchValue('SELECT v FROM t_probe WHERE id = :id', ['id' => 1]));
        $this->assertSame(1, $db->fetchValue('SELECT id FROM t_probe WHERE v = ?', ['dragon 🐉']), 'ints come back as ints');
        $this->assertNull($db->fetchOne('SELECT * FROM t_probe WHERE id = :id', ['id' => 999]));
    }

    public function testStrictModeRejectsBadData(): void
    {
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute('INSERT INTO t_probe (v) VALUES (:v)', ['v' => str_repeat('x', 30)]));
    }

    public function testTransactionCommits(): void
    {
        $result = $this->db()->transaction(function (Database $db): string {
            $db->execute("INSERT INTO t_probe (v) VALUES ('a')");
            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame(1, $this->probeCount());
    }

    public function testTransactionRollsBackHalfAppliedWork(): void
    {
        $this->assertThrows(\RuntimeException::class, fn() => $this->db()->transaction(function (Database $db): void {
            $db->execute("INSERT INTO t_probe (v) VALUES ('a')");
            $db->execute("INSERT INTO t_probe (v) VALUES ('b')");
            throw new \RuntimeException('crash halfway');
        }));
        $this->assertSame(0, $this->probeCount(), 'nothing of the failed transaction is left');
        $this->assertFalse($this->db()->inTransaction());
    }

    public function testNestedTransactionJoinsTheOuterOne(): void
    {
        $this->assertThrows(\RuntimeException::class, fn() => $this->db()->transaction(function (Database $db): void {
            $db->transaction(fn(Database $d) => $d->execute("INSERT INTO t_probe (v) VALUES ('inner')"));
            throw new \RuntimeException('outer fails');
        }));
        $this->assertSame(0, $this->probeCount(), 'the inner work rolled back with the outer');
    }

    // ------------------------------------------------------------------ migrations

    public function testMigrationsAppliedAndRecorded(): void
    {
        $m = new Migrator($this->db(), 'hearthvale');
        $this->assertTrue($m->schemaInstalled());
        $this->assertSame([], $m->pending());
        $status = $m->status();
        $this->assertSame('core/0001_core', $status[0]['name']);
        $this->assertTrue($status[0]['applied']);
        $this->assertFalse($status[0]['changed']);
        $again = $m->migrate();
        $this->assertTrue($again['success']);
        $this->assertSame([], $again['applied'], 're-running applies nothing');
    }

    public function testMigratorAppliesTheRulesetPackagesMigrationsAndDetectsChanges(): void
    {
        $root = sys_get_temp_dir() . '/rf_mig_' . bin2hex(random_bytes(4));
        mkdir($root . '/database/migrations/core', 0777, true);
        mkdir($root . '/rulesets/falcon/migrations', 0777, true);
        copy(dirname(__DIR__, 2) . '/database/migrations/core/0001_core.sql', $root . '/database/migrations/core/0001_core.sql');
        file_put_contents($root . '/rulesets/falcon/migrations/0001_probe.sql', "-- A falcon table\nCREATE TABLE IF NOT EXISTS falcon_probe (id INT PRIMARY KEY);\n");
        file_put_contents($root . '/rulesets/falcon/migrations/0002_broken.sql', "-- Broken on purpose\nCREATE TABLE falcon_broken (;\n");
        try {
            $m = new Migrator($this->db(), 'falcon', $root, 'empire');
            $this->assertSame(['falcon/0001_probe', 'falcon/0002_broken'], $m->pending());
            $result = $m->migrate();
            $this->assertFalse($result['success']);
            $this->assertSame(['falcon/0001_probe'], $result['applied'], 'stops at the first failure');
            $this->assertContains('falcon/0002_broken', $result['error']);
            $this->assertSame(['falcon/0002_broken'], $m->pending());

            file_put_contents($root . '/rulesets/falcon/migrations/0001_probe.sql', "-- edited\nSELECT 1;\n");
            $changed = array_values(array_filter($m->status(), fn($s) => $s['changed']));
            $this->assertSame('falcon/0001_probe', $changed[0]['name']);
        } finally {
            $this->db()->execute('DROP TABLE IF EXISTS falcon_probe');
            $this->db()->execute("DELETE FROM schema_migrations WHERE name LIKE 'falcon/%'");
            array_map('unlink', glob($root . '/database/migrations/*/*.sql') ?: []);
            array_map('unlink', glob($root . '/rulesets/falcon/migrations/*.sql') ?: []);
            @rmdir($root . '/rulesets/falcon/migrations');
            @rmdir($root . '/rulesets/falcon');
            @rmdir($root . '/rulesets');
            @rmdir($root . '/database/migrations/core');
            @rmdir($root . '/database/migrations');
            @rmdir($root . '/database');
            @rmdir($root);
        }
    }

    // ------------------------------------------------------------------ scheduler

    public function testNewTaskStartsItsClockInsteadOfRunning(): void
    {
        $runs = 0;
        $s = new Scheduler($this->db());
        $s->register('probe', function () use (&$runs) { $runs++; return 'ran'; }, 5);
        $this->assertSame('skipped', $s->run()['probe']['status']);
        $this->assertSame(0, $runs);
    }

    public function testDueTaskRunsWithCatchUpCyclesAndKeepsTheRemainder(): void
    {
        $got = null;
        $s = new Scheduler($this->db());
        $s->register('probe', function (int $cycles) use (&$got) { $got = $cycles; return "x$cycles"; }, 5);
        // Last ran 17 minutes ago: three 5-minute intervals are owed, two minutes carry over.
        $this->db()->execute('INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES (:n, UNIX_TIMESTAMP() - 1020, 5)', ['n' => 'probe']);
        $r = $s->run()['probe'];
        $this->assertSame('success', $r['status']);
        $this->assertSame(3, $got);
        $age = (int)$this->db()->fetchValue("SELECT UNIX_TIMESTAMP() - last_run FROM scheduler_tasks WHERE task_name = 'probe'");
        $this->assertTrue($age >= 120 && $age <= 122, "remainder kept, age $age");
        $this->assertSame('skipped', $s->run()['probe']['status'], 'not due again yet');
        $this->assertSame('x3', $s->recentLog(1)[0]['result']);
    }

    public function testFailingTaskRollsBackItsWorkAndClock(): void
    {
        $s = new Scheduler($this->db());
        $s->register('boom', function () {
            $this->db()->execute("INSERT INTO t_probe (v) VALUES ('half')");
            throw new \RuntimeException('task crashed');
        }, 5);
        $this->db()->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES ('boom', UNIX_TIMESTAMP() - 600, 5)");
        $r = $s->run()['boom'];
        $this->assertSame('error', $r['status']);
        $this->assertSame('task crashed', $r['error']);
        $this->assertSame(0, $this->probeCount(), 'the half-done work was rolled back');
        $age = (int)$this->db()->fetchValue("SELECT UNIX_TIMESTAMP() - last_run FROM scheduler_tasks WHERE task_name = 'boom'");
        $this->assertTrue($age >= 600, 'the clock did not move, so it runs again next time');
        $this->assertSame('error', $s->recentLog(1)[0]['status']);
    }

    public function testDisabledTaskWaitsButForceRunRuns(): void
    {
        $s = new Scheduler($this->db());
        $s->register('probe', fn() => 'forced', 5);
        $this->db()->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes, enabled) VALUES ('probe', 0, 5, 0)");
        $this->assertSame('skipped', $s->run()['probe']['status']);
        $this->assertSame('forced', $s->forceRun('probe')['result']);
        $this->assertSame('error', $s->forceRun('nope')['status']);
    }

    public function testARunWithNothingDueIsOneQuery(): void
    {
        $counting = new class (static::$config) extends Database {
            public int $queries = 0;
            public int $transactions = 0;

            public function query(string $sql, array $params = []): \PDOStatement
            {
                $this->queries++;
                return parent::query($sql, $params);
            }

            public function transaction(callable $work): mixed
            {
                $this->transactions++;
                return parent::transaction($work);
            }
        };
        $s = new Scheduler($counting);
        foreach (['quiet_a', 'quiet_b', 'quiet_c'] as $name) {
            $s->register($name, fn() => 'ran', 5);
        }
        $this->db()->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES
            ('quiet_a', UNIX_TIMESTAMP() - 60, 5), ('quiet_b', UNIX_TIMESTAMP(), 5), ('quiet_c', 0, 5)");
        $this->db()->execute("UPDATE scheduler_tasks SET enabled = 0 WHERE task_name = 'quiet_c'");
        $out = $s->run();
        $this->assertSame(1, $counting->queries, 'one query reads every clock');
        $this->assertSame(0, $counting->transactions, 'no task was due, so no transaction');
        $this->assertSame('skipped', $out['quiet_a']['status']);
        $this->assertTrue($out['quiet_a']['next_run_in'] > 200 && $out['quiet_a']['next_run_in'] <= 240);
        $this->assertSame('disabled', $out['quiet_c']['reason']);
        $counting->disconnect();
    }

    public function testCronRunnerClockAndEngineTasks(): void
    {
        $s = GameSchedule::build($this->db(), static::$config);
        $this->assertSame(['housekeeping', 'backup'], array_slice($s->taskNames(), 0, 2), 'the engine tasks come first');
        $this->assertTrue(in_array('rounds', $s->taskNames(), true), 'then the game tasks');
        $this->assertNull($s->cronAge());
        $s->markCronRun();
        $this->assertTrue($s->cronAge() <= 1);
        $this->assertSame('success', $s->forceRun('housekeeping')['status']);
    }

    // ------------------------------------------------------------------ rate limiter

    public function testRateLimiterCountsPerKeyAndClears(): void
    {
        $rl = new RateLimiter($this->db());
        $this->assertTrue($rl->allowed('k', 2, 900));
        $this->assertSame(1, $rl->hit('k', 900));
        $this->assertSame(2, $rl->hit('k', 900));
        $this->assertFalse($rl->allowed('k', 2, 900));
        $this->assertTrue($rl->allowed('other', 2, 900));
        $rl->clear('k');
        $this->assertTrue($rl->allowed('k', 2, 900));
        // An old window restarts the count.
        $rl->hit('k', 900);
        $this->db()->execute('UPDATE rate_limits SET window_start = window_start - 900');
        $this->assertSame(1, $rl->hit('k', 900));
    }
}
