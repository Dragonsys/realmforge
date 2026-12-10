<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Scheduler;

/**
 * /webcron.php (also /cron): runs the due tasks over HTTP, for hosts where cron cannot easily run PHP itself
 * (Synology: the Task Scheduler calls it with curl). It does what bin/scheduler.php does.
 *
 * Off (404) until a key of at least 16 characters is set (scheduler.cron_key in config/local.php, or CRON_KEY). Send
 * the key as ?key=... or, to keep it out of access logs, in an X-Cron-Key header. ?list shows the tasks instead.
 * Plain-text answer: 200 when everything ran, 500 when a task failed, 403 for a wrong key.
 */
class CronController
{
    public function __construct(private Scheduler $scheduler, private array $config) {}

    /** @return array{status:int, body:string} */
    public function handle(array $query, array $server): array
    {
        $key = (string)($this->config['scheduler']['cron_key'] ?? '');
        if (strlen($key) < 16) {
            return ['status' => 404, 'body' => "Not found.\n"];
        }
        $given = (string)($server['HTTP_X_CRON_KEY'] ?? $query['key'] ?? '');
        if ($given === '' || !hash_equals($key, $given)) {
            return ['status' => 403, 'body' => "Wrong or missing cron key.\n"];
        }

        if (isset($query['list'])) {
            $age = $this->scheduler->cronAge();
            $out = ($age === null ? "Cron runner: never run before\n" : 'Cron runner: last ran ' . round($age / 60, 1) . " minutes ago\n")
                . sprintf("\n%-20s %-10s %s\n", 'Task', 'Interval', 'Next due');
            foreach ($this->scheduler->status() as $name => $s) {
                $out .= sprintf("%-20s %-10s %s\n", $name, $s['interval_minutes'] . ' min',
                    $s['next_run_in'] === 0 ? 'now' : 'in ' . round($s['next_run_in'] / 60, 1) . ' min');
            }
            return ['status' => 200, 'body' => $out];
        }

        $results = $this->scheduler->run();
        $this->scheduler->markCronRun();
        $out = '';
        $failed = false;
        foreach ($results as $name => $r) {
            if ($r['status'] === 'success') {
                $out .= sprintf("%s: %s (%sms)\n", $name, is_scalar($r['result']) ? (string)$r['result'] : json_encode($r['result']), $r['duration_ms']);
            } elseif ($r['status'] === 'error') {
                $failed = true;
                $out .= "$name failed: {$r['error']}\n";
            }
        }
        return ['status' => $failed ? 500 : 200, 'body' => $out === '' ? "Nothing was due.\n" : $out];
    }
}
