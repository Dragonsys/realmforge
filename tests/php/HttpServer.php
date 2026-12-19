<?php

declare(strict_types=1);

namespace RealmForge\Tests;

/**
 * Runs the game in PHP's built-in web server for end-to-end tests, with its own environment (a temporary
 * config/local.php, the test database). Keeps cookies between requests, like a browser.
 */
final class HttpServer
{
    /** @var resource|null */
    private $process = null;
    private int $port;
    /** @var array<string,string> */
    private array $cookies = [];

    /** @param array<string,string> $env */
    public function __construct(private array $env = []) {}

    public function start(): void
    {
        $root = dirname(__DIR__, 2);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            throw new \RuntimeException('No free port');
        }
        $this->port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $root . '/public', $root . '/public/router.php'];
        $env = $this->env + array_filter(getenv(), 'is_string');
        $this->process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env);
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Could not start php -S');
        }
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('php -S did not start');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    /**
     * @param array<string,string>|string $form posted as application/x-www-form-urlencoded; a string is posted as JSON (or as its own
     *     Content-Type, when $headers gives one, as a multipart upload does)
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function request(string $method, string $path, array|string $form = [], array $headers = []): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        if ($this->cookies !== []) {
            $lines[] = 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        $body = '';
        if ($method === 'POST') {
            $body = is_string($form) ? $form : http_build_query($form);
            if (!array_key_exists('Content-Type', $headers)) {
                $lines[] = 'Content-Type: ' . (is_string($form) ? 'application/json' : 'application/x-www-form-urlencoded');
            }
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body,
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 20,
        ]]);
        $response = @file_get_contents('http://127.0.0.1:' . $this->port . $path, false, $context);
        $status = 0;
        $out = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                $status = (int)$m[1];
                $out = [];
                continue;
            }
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            $k = strtolower(trim($k));
            $out[$k] = trim($v);
            if ($k === 'set-cookie' && preg_match('/^([^=]+)=([^;]*)/', trim($v), $c)) {
                $this->cookies[$c[1]] = $c[2];
            }
        }
        return ['status' => $status, 'headers' => $out, 'body' => (string)$response];
    }

    /** The CSRF token in a page's form. */
    public static function csrf(string $html): string
    {
        return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';
    }
}
