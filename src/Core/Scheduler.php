<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Timed tasks (docs/CORE_SPEC.md#scheduler). Each registered task has an interval and a clock row in scheduler_tasks.
 * Times come from the database server, so the web servers' clocks don't matter.
 *
 * A task is tried in a transaction that locks its clock row without waiting: a second runner at the same moment skips
 * it, so no task runs twice. The task's work and the move of its clock commit together, or neither does. A task that
 * missed intervals (cron was down) is called once with how many it owes, up to MAX_CYCLES.
 *
 * A task registered with $ownTransactions works in batches with its own transactions (the economy tick, the world
 * day): its clock is claimed and moved in a short transaction first, then the handler runs outside it. Such a task
 * must keep its own progress (per empire, say), so a failure halfway is simply picked up on the next run.
 */
class Scheduler
{
    private const MAX_CYCLES = 720;
    private const LOG_KEEP = 1000;
    private const NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /** @var array<string, array{handler: callable, seconds: int, own: bool}> */
    private array $tasks = [];

    public function __construct(private Database $db) {}

    /**
     * @param callable(int $cycles): mixed $handler gets how many intervals are due and returns a short result
     * @param bool $ownTransactions run the handler outside the clock's transaction (see the class comment)
     */
    public function register(string $name, callable $handler, int $intervalMinutes, bool $ownTransactions = false): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException("Bad task name: $name");
        }
        if ($intervalMinutes < 1) {
            throw new \InvalidArgumentException('Task interval must be at least one minute');
        }
        $this->tasks[$name] = ['handler' => $handler, 'seconds' => $intervalMinutes * 60, 'own' => $ownTransactions];
    }

    /** @return list<string> */
    public function taskNames(): array
    {
        return array_keys($this->tasks);
    }

    /**
     * Try every task; the ones that are due run. One query reads every clock first, so a run with nothing due (most
     * page loads) costs a single round trip; a task that looks due is checked again under its lock.
     * @return array<string, array<string,mixed>> outcome per task
     */
    public function run(): array
    {
        $clocks = [];
        $rows = $this->db->fetchAll('SELECT task_name, last_run, enabled, UNIX_TIMESTAMP() AS server_now FROM scheduler_tasks');
        foreach ($rows as $row) {
            $clocks[(string)$row['task_name']] = $row;
        }
        $outcomes = [];
        foreach ($this->taskNames() as $name) {
            $clock = $clocks[$name] ?? null;
            if ($clock !== null && (int)$clock['enabled'] !== 1) {
                $outcomes[$name] = ['status' => 'skipped', 'reason' => 'disabled'];
                continue;
            }
            $wait = $clock === null ? 0 : $this->tasks[$name]['seconds'] - ((int)$clock['server_now'] - (int)$clock['last_run']);
            if ($wait > 0) {
                $outcomes[$name] = ['status' => 'skipped', 'next_run_in' => $wait];
                continue;
            }
            $outcomes[$name] = $this->attempt($name, false);
        }
        return $outcomes;
    }

    /** Run one task now, whether it is due or not. @return array<string,mixed> */
    public function forceRun(string $name): array
    {
        return isset($this->tasks[$name]) ? $this->attempt($name, true) : ['status' => 'error', 'error' => 'No such task'];
    }

    /** @return array<string, array{interval_minutes:int, last_run:?int, next_run_in:int, enabled:bool}> */
    public function status(): array
    {
        $clocks = [];
        foreach ($this->db->fetchAll('SELECT task_name, last_run, enabled FROM scheduler_tasks') as $row) {
            $clocks[(string)$row['task_name']] = $row;
        }
        $now = (int)$this->db->fetchValue('SELECT UNIX_TIMESTAMP()');
        $status = [];
        foreach ($this->tasks as $name => $task) {
            $clock = $clocks[$name] ?? null;
            $last = $clock === null ? null : (int)$clock['last_run'];
            $status[$name] = [
                'interval_minutes' => intdiv($task['seconds'], 60),
                'last_run' => $last,
                'next_run_in' => $last === null ? 0 : max(0, $last + $task['seconds'] - $now),
                'enabled' => $clock === null || (int)$clock['enabled'] === 1,
            ];
        }
        return $status;
    }

    /** Note that an outside runner (cron) called just now. */
    public function markCronRun(): void
    {
        $this->db->execute(
            'INSERT INTO scheduler_runner (id, last_cron_run) VALUES (1, UNIX_TIMESTAMP())
             ON DUPLICATE KEY UPDATE last_cron_run = UNIX_TIMESTAMP()'
        );
    }

    /** Seconds since cron last called, or null if it never has. */
    public function cronAge(): ?int
    {
        $age = $this->db->fetchValue('SELECT UNIX_TIMESTAMP() - last_cron_run FROM scheduler_runner WHERE id = 1');
        return $age === null ? null : (int)$age;
    }

    /** @return list<array<string,mixed>> the newest log entries first */
    public function recentLog(int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT task_name, status, result, duration_ms, run_time FROM scheduler_log ORDER BY log_id DESC LIMIT :n',
            ['n' => min(200, max(1, $limit))]
        );
    }

    /** @return array<string,mixed> status success, skipped or error */
    private function attempt(string $name, bool $force): array
    {
        $task = $this->tasks[$name];
        try {
            $outcome = $this->db->transaction(fn(Database $db): array => $this->runLocked($db, $name, $task, $force));
        } catch (\Throwable $e) {
            // Rolled back: neither the work nor the clock changed, so the task is tried again next time.
            $this->record($name, 'error', $e->getMessage(), 0.0);
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
        if ($outcome['status'] === 'claimed') {
            // The clock has moved; the task keeps its own progress, so a failure here is retried on the next run.
            $started = hrtime(true);
            try {
                $result = ($task['handler'])($outcome['cycles']);
            } catch (\Throwable $e) {
                $this->record($name, 'error', $e->getMessage(), 0.0);
                return ['status' => 'error', 'error' => $e->getMessage()];
            }
            $outcome = ['status' => 'success', 'result' => $result, 'cycles' => $outcome['cycles'],
                'duration_ms' => round((hrtime(true) - $started) / 1e6, 2)];
        }
        if ($outcome['status'] === 'success') {
            $this->record($name, 'success', $outcome['result'], $outcome['duration_ms']);
        }
        return $outcome;
    }

    /**
     * Inside the task's transaction: lock its clock, decide, run and move the clock.
     * @param array{handler: callable, seconds: int, own: bool} $task
     * @return array<string,mixed>
     */
    private function runLocked(Database $db, string $name, array $task, bool $force): array
    {
        $seconds = $task['seconds'];
        // A task seen for the first time starts its clock now rather than owing a backlog.
        $db->execute(
            'INSERT IGNORE INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES (:name, UNIX_TIMESTAMP(), :minutes)',
            ['name' => $name, 'minutes' => intdiv($seconds, 60)]
        );
        $clock = $db->fetchOne(
            'SELECT last_run, enabled, UNIX_TIMESTAMP() AS server_now FROM scheduler_tasks
             WHERE task_name = :name FOR UPDATE SKIP LOCKED',
            ['name' => $name]
        );
        if ($clock === null) {
            return ['status' => 'skipped', 'reason' => 'already running'];
        }
        $now = (int)$clock['server_now'];
        $since = max(0, $now - (int)$clock['last_run']);
        $due = (int)$clock['enabled'] === 1 && $since >= $seconds;
        if (!$force && !$due) {
            return ['status' => 'skipped', 'next_run_in' => max(0, $seconds - $since)];
        }

        $cycles = $force ? 1 : min(self::MAX_CYCLES, intdiv($since, $seconds));
        $result = null;
        $ms = 0.0;
        if (!$task['own']) {
            $started = hrtime(true);
            $result = ($task['handler'])($cycles);
            $ms = round((hrtime(true) - $started) / 1e6, 2);
        }

        // Keep the unused part of the interval (none when forced), so frequent runs lose no time.
        $db->execute(
            'UPDATE scheduler_tasks SET last_run = :last, interval_minutes = :minutes WHERE task_name = :name',
            ['last' => $force ? $now : $now - $since % $seconds, 'minutes' => intdiv($seconds, 60), 'name' => $name]
        );
        return $task['own']
            ? ['status' => 'claimed', 'cycles' => $cycles]
            : ['status' => 'success', 'result' => $result, 'cycles' => $cycles, 'duration_ms' => $ms];
    }

    /** Add a log entry and drop the oldest beyond LOG_KEEP. A failing log write is ignored. */
    private function record(string $name, string $status, mixed $result, float $ms): void
    {
        $text = $result === null || is_scalar($result) ? (string)$result : (string)json_encode($result);
        try {
            $this->db->execute(
                'INSERT INTO scheduler_log (task_name, status, result, duration_ms, run_time)
                 VALUES (:name, :status, :result, :ms, UTC_TIMESTAMP())',
                ['name' => $name, 'status' => $status, 'result' => mb_substr($text, 0, 1000), 'ms' => $ms]
            );
            $oldest = $this->db->fetchValue(
                'SELECT log_id FROM scheduler_log ORDER BY log_id DESC LIMIT 1 OFFSET ' . self::LOG_KEEP
            );
            if ($oldest !== null) {
                $this->db->execute('DELETE FROM scheduler_log WHERE log_id <= :id', ['id' => (int)$oldest]);
            }
        } catch (\Throwable) {
            // The database itself is failing; the task's own outcome still goes back to the caller.
        }
    }
}
