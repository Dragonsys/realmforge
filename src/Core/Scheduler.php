<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Runs timed tasks. Each task has an interval and a row in scheduler_tasks holding when it last ran. A run takes that
 * row's lock (SELECT ... FOR UPDATE SKIP LOCKED), so two runners at once (cron and a page load) never run the same task
 * twice; a busy task is skipped. Each task runs inside one transaction with its clock update: it either happens and
 * moves the clock, or neither.
 *
 * A task that missed several intervals (cron was down) is called once with the number of intervals it owes, up to
 * 720, so it can catch up in one go. Clock times come from the database server, so web servers' clocks don't matter.
 */
class Scheduler
{
    private const MAX_CYCLES = 720;
    private const LOG_KEEP = 1000;

    /** @var array<string, array{handler: callable, interval: int}> */
    private array $tasks = [];

    public function __construct(private Database $db) {}

    /** @param callable(int $cycles): mixed $handler gets the number of intervals due; returns a short result */
    public function register(string $name, callable $handler, int $intervalMinutes): void
    {
        if ($intervalMinutes < 1) {
            throw new \InvalidArgumentException('Task interval must be at least one minute');
        }
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $name)) {
            throw new \InvalidArgumentException("Bad task name: $name");
        }
        $this->tasks[$name] = ['handler' => $handler, 'interval' => $intervalMinutes * 60];
    }

    /** @return list<string> */
    public function taskNames(): array
    {
        return array_keys($this->tasks);
    }

    /** Run every task that is due. @return array<string, array<string,mixed>> name => outcome */
    public function run(): array
    {
        $results = [];
        foreach (array_keys($this->tasks) as $name) {
            $results[$name] = $this->runTask($name, false);
        }
        return $results;
    }

    /** Run one task now, due or not (Admin). @return array<string,mixed> */
    public function forceRun(string $name): array
    {
        if (!isset($this->tasks[$name])) {
            return ['status' => 'error', 'error' => 'No such task'];
        }
        return $this->runTask($name, true);
    }

    /** @return array<string,mixed> status success, skipped or error */
    private function runTask(string $name, bool $force): array
    {
        $task = $this->tasks[$name];
        try {
            return $this->db->transaction(function (Database $db) use ($name, $task, $force): array {
                // A new task starts its clock now rather than owing years of catch-up.
                $db->execute(
                    'INSERT IGNORE INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES (:name, UNIX_TIMESTAMP(), :minutes)',
                    ['name' => $name, 'minutes' => intdiv($task['interval'], 60)]
                );
                $row = $db->fetchOne(
                    'SELECT enabled, last_run, UNIX_TIMESTAMP() AS now_epoch FROM scheduler_tasks WHERE task_name = :name FOR UPDATE SKIP LOCKED',
                    ['name' => $name]
                );
                if ($row === null) {
                    return ['status' => 'skipped', 'reason' => 'already running'];
                }
                $now = (int)$row['now_epoch'];
                $elapsed = max(0, $now - (int)$row['last_run']);
                if (!$force && ((int)$row['enabled'] !== 1 || $elapsed < $task['interval'])) {
                    return ['status' => 'skipped', 'next_run_in' => max(0, $task['interval'] - $elapsed)];
                }
                $cycles = $force ? 1 : max(1, min(intdiv($elapsed, $task['interval']), self::MAX_CYCLES));
                $start = microtime(true);
                $result = ($task['handler'])($cycles);
                $duration = round((microtime(true) - $start) * 1000, 2);
                // Keep the unused part of an interval, so frequent runs lose no time.
                $remainder = $force ? 0 : $elapsed % $task['interval'];
                $db->execute(
                    'UPDATE scheduler_tasks SET last_run = :last, interval_minutes = :minutes WHERE task_name = :name',
                    ['last' => $now - $remainder, 'minutes' => intdiv($task['interval'], 60), 'name' => $name]
                );
                $this->log($name, 'success', $result, $duration);
                return ['status' => 'success', 'result' => $result, 'cycles' => $cycles, 'duration_ms' => $duration];
            });
        } catch (\Throwable $e) {
            // The transaction rolled back: the task's work and its clock are both untouched, so it runs again next time.
            try {
                $this->log($name, 'error', $e->getMessage(), 0.0);
            } catch (\Throwable) {
                // The database itself is failing; the error is still returned below.
            }
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    /**
     * Every registered task with its clock.
     * @return array<string, array{interval_minutes:int, last_run:?int, next_run_in:int, enabled:bool}>
     */
    public function status(): array
    {
        $rows = array_column($this->db->fetchAll('SELECT task_name, last_run, enabled FROM scheduler_tasks'), null, 'task_name');
        $now = (int)$this->db->fetchValue('SELECT UNIX_TIMESTAMP()');
        $out = [];
        foreach ($this->tasks as $name => $task) {
            $last = isset($rows[$name]) ? (int)$rows[$name]['last_run'] : null;
            $out[$name] = [
                'interval_minutes' => intdiv($task['interval'], 60),
                'last_run' => $last,
                'next_run_in' => $last === null ? 0 : max(0, $task['interval'] - ($now - $last)),
                'enabled' => !isset($rows[$name]) || (int)$rows[$name]['enabled'] === 1,
            ];
        }
        return $out;
    }

    /** Record that an outside runner (cron) called the scheduler. */
    public function markCronRun(): void
    {
        $this->db->execute(
            'INSERT INTO scheduler_runner (id, last_cron_run) VALUES (1, UNIX_TIMESTAMP())
             ON DUPLICATE KEY UPDATE last_cron_run = UNIX_TIMESTAMP()'
        );
    }

    /** Seconds since cron last called the scheduler, or null if it never has. */
    public function cronAge(): ?int
    {
        $row = $this->db->fetchOne('SELECT UNIX_TIMESTAMP() - last_cron_run AS age FROM scheduler_runner WHERE id = 1');
        return $row === null ? null : (int)$row['age'];
    }

    /** @return list<array<string,mixed>> the latest log entries, newest first */
    public function recentLog(int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT task_name, status, result, duration_ms, run_time FROM scheduler_log ORDER BY log_id DESC LIMIT :n',
            ['n' => max(1, min($limit, 200))]
        );
    }

    private function log(string $name, string $status, mixed $result, float $duration): void
    {
        $text = is_scalar($result) || $result === null ? (string)$result : (string)json_encode($result);
        $this->db->execute(
            'INSERT INTO scheduler_log (task_name, status, result, duration_ms, run_time) VALUES (:name, :status, :result, :ms, UTC_TIMESTAMP())',
            ['name' => $name, 'status' => $status, 'result' => mb_substr($text, 0, 1000), 'ms' => $duration]
        );
        // Keep the newest entries only.
        $cutoff = $this->db->fetchValue('SELECT log_id FROM scheduler_log ORDER BY log_id DESC LIMIT 1 OFFSET ' . self::LOG_KEEP);
        if ($cutoff !== null) {
            $this->db->execute('DELETE FROM scheduler_log WHERE log_id <= :id', ['id' => (int)$cutoff]);
        }
    }
}
