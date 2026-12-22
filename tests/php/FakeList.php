<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Core\ListReply;
use RealmForge\Core\ListTransport;

/**
 * A stand-in for the game list: a php -S server on a free local port that records the requests it gets and answers what a
 * test tells it to (answer()). Its address is plain http on 127.0.0.1, which the game list setting allows for a list on this
 * computer.
 */
final class FakeList
{
    /** @var resource|null */
    private $process = null;
    private int $port = 0;
    private string $state = '';
    private string $log = '';

    public function start(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            throw new \RuntimeException('No free port');
        }
        $name = (string)stream_socket_get_name($sock, false);
        $this->port = (int)substr($name, (int)strrpos($name, ':') + 1);
        fclose($sock);
        $base = sys_get_temp_dir() . '/rf_fakelist_' . bin2hex(random_bytes(4));
        $this->state = $base . '.state';
        $this->log = $base . '.log';
        file_put_contents($this->log, '');
        $this->answer(200, '{}');
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/fake_list_router.php'];
        $env = ['FAKE_LIST_STATE' => $this->state, 'FAKE_LIST_LOG' => $this->log] + array_filter(getenv(), 'is_string');
        $this->process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__, $env);
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Could not start the fake list');
        }
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('The fake list did not start');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
        @unlink($this->state);
        @unlink($this->log);
    }

    /** The list's address, as the game list setting takes it. */
    public function address(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    /** An address on this computer where nothing listens. */
    public static function deadAddress(): string
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            throw new \RuntimeException('No free port');
        }
        $name = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        return 'http://127.0.0.1:' . substr($name, (int)strrpos($name, ':') + 1);
    }

    /** From now on every request is answered with this. @param array<string,mixed> $extra `sleep` (seconds), `location`, `type` */
    public function answer(int $status, string $body, array $extra = []): void
    {
        file_put_contents($this->state, json_encode(['status' => $status, 'body' => $body] + $extra));
    }

    /** @return list<array{method:string, path:string, headers:array<string,string>, body:string}> the requests so far */
    public function requests(): array
    {
        $out = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $out[] = json_decode($line, true);
        }
        return $out;
    }

    public function forget(): void
    {
        file_put_contents($this->log, '');
    }
}

/** A ListTransport that sends nothing: it records each call and answers from a queue (or one fixed reply). */
final class FakeListTransport implements ListTransport
{
    /** @var list<array{url:string, body:string, headers:list<string>, timeout:int}> */
    public array $calls = [];
    /** @var list<ListReply|\Throwable> */
    public array $replies = [];
    public ListReply $default;

    public function __construct()
    {
        $this->default = new ListReply(200, '{"ok":true,"status":"updated","name":"Hearthvale"}');
    }

    public function answer(int $status, string $body): void
    {
        $this->replies[] = new ListReply($status, $body);
    }

    public function post(string $url, string $body, array $headers, int $timeout): ListReply
    {
        $this->calls[] = ['url' => $url, 'body' => $body, 'headers' => $headers, 'timeout' => $timeout];
        $reply = array_shift($this->replies) ?? $this->default;
        if ($reply instanceof \Throwable) {
            throw $reply;
        }
        return $reply;
    }
}


/**
 * A ListTransport that sends nothing and notes, for each call, whether the database had a transaction open at that moment
 * (an update to the list must never go out inside the change's transaction).
 */
final class ProbeListTransport implements ListTransport
{
    /** @var list<bool> for each call: whether a transaction was open */
    public array $inTransaction = [];
    public int $calls = 0;

    public function __construct(private Database $db) {}

    public function post(string $url, string $body, array $headers, int $timeout): ListReply
    {
        $this->calls++;
        $this->inTransaction[] = $this->db->inTransaction();
        return new ListReply(200, '{"ok":true,"status":"updated","name":"Hearthvale"}');
    }
}
