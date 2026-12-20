<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** ListTransport over PHP's http stream wrapper, for a server without the curl extension. */
final class StreamListTransport implements ListTransport
{
    public function post(string $url, string $body, array $headers, int $timeout): ListReply
    {
        $scheme = (string)parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, stream_get_wrappers(), true)) {
            return new ListReply(0, '', 'this server cannot open ' . $scheme . ':// addresses (is the openssl extension on?)');
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", array_merge($headers, ['Content-Length: ' . strlen($body)])),
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $started = microtime(true);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            if (microtime(true) - $started >= $timeout - 0.2) {
                return new ListReply(0, '', 'it did not answer within ' . $timeout . ' seconds');
            }
            $last = error_get_last();
            return new ListReply(0, '', 'the connection failed' . ($last !== null ? ': ' . preg_replace('/^[^:]*: /', '', $last['message']) : ''));
        }
        stream_set_timeout($stream, $timeout);
        $answer = (string)stream_get_contents($stream, self::MAX_BODY);
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        if ($meta['timed_out']) {
            return new ListReply(0, '', 'it did not answer within ' . $timeout . ' seconds');
        }
        $status = 0;
        foreach ((array)($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return $status === 0 ? new ListReply(0, '', 'it did not answer in HTTP') : new ListReply($status, $answer);
    }
}
