<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Scheduler;

/**
 * /webcron.php (also /cron): runs the due tasks over HTTP, for hosts where cron can't easily run PHP itself (on
 * Synology, the Task Scheduler calls it with curl). See docs/CORE_SPEC.md#runners.
 *
 * It answers 404 until a cron key of at least 16 characters is set (scheduler.cron_key in config/local.php, or
 * CRON_KEY). The key comes as ?key=... or, to keep it out of access logs, in an X-Cron-Key header; a wrong one gets
 * 403. ?list shows the tasks instead of running them. The answer is plain text: 200 when all went well, 500 when a
 * task failed.
 */
class CronController
{
    private const MIN_KEY_LENGTH = 16;

    public function __construct(private Scheduler $scheduler, private array $config) {}

    /**
     * The refusal for a request that has no valid cron key (404 while no key is set, 403 for a wrong one); null when the key is right.
     * @param array<string,mixed> $config @return array{status:int, body:string}|null
     */
    public static function refusal(array $config, array $query, array $server): ?array
    {
        $key = (string)($config['scheduler']['cron_key'] ?? '');
        if (strlen($key) < self::MIN_KEY_LENGTH) {
            return ['status' => 404, 'body' => "Not found.\n"];
        }
        $given = (string)($server['HTTP_X_CRON_KEY'] ?? $query['key'] ?? '');
        if ($given === '' || !hash_equals($key, $given)) {
            return ['status' => 403, 'body' => "Wrong or missing cron key.\n"];
        }
        return null;
    }

    /** @return array{status:int, body:string} */
    public function handle(array $query, array $server): array
    {
        $refused = self::refusal($this->config, $query, $server);
        if ($refused !== null) {
            return $refused;
        }
        return isset($query['list']) ? ['status' => 200, 'body' => $this->listing()] : $this->runDue();
    }

    private function listing(): string
    {
        $age = $this->scheduler->cronAge();
        $lines = [$age === null
            ? 'Cron runner: never run before'
            : sprintf('Cron runner: last ran %s minutes ago', round($age / 60, 1))];
        $lines[] = '';
        $lines[] = sprintf('%-20s %-10s %s', 'Task', 'Interval', 'Next due');
        foreach ($this->scheduler->status() as $name => $task) {
            $next = $task['next_run_in'] === 0 ? 'now' : sprintf('in %s min', round($task['next_run_in'] / 60, 1));
            $lines[] = sprintf('%-20s %-10s %s', $name, $task['interval_minutes'] . ' min', $next);
        }
        return implode("\n", $lines) . "\n";
    }

    /** @return array{status:int, body:string} */
    private function runDue(): array
    {
        $outcomes = $this->scheduler->run();
        $this->scheduler->markCronRun();
        $lines = [];
        $failed = false;
        foreach ($outcomes as $name => $outcome) {
            if ($outcome['status'] === 'error') {
                $failed = true;
                $lines[] = "$name failed: {$outcome['error']}";
            } elseif ($outcome['status'] === 'success') {
                $lines[] = sprintf('%s: %s (%sms)', $name, self::text($outcome['result']), $outcome['duration_ms']);
            }
        }
        return [
            'status' => $failed ? 500 : 200,
            'body' => $lines === [] ? "Nothing was due.\n" : implode("\n", $lines) . "\n",
        ];
    }

    private static function text(mixed $result): string
    {
        return is_scalar($result) || $result === null ? (string)$result : (string)json_encode($result);
    }
}
