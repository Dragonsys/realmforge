<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * LlmTransport over the curl extension. Certificate and host checks are on, redirects are not followed (a redirect would carry the
 * key to another host), and only the URL's own protocol is allowed.
 */
final class CurlLlmTransport implements LlmTransport
{
    public function post(string $url, string $body, array $headers, int $timeout): ListReply
    {
        if (!function_exists('curl_init')) {
            return new ListReply(0, '', 'the curl extension is not loaded');
        }
        $handle = curl_init($url);
        if ($handle === false) {
            return new ListReply(0, '', 'curl could not start');
        }
        $answer = '';
        $https = str_starts_with($url, 'https://');
        $protocols = defined('CURLOPT_PROTOCOLS_STR') ? [constant('CURLOPT_PROTOCOLS_STR') => $https ? 'https' : 'http']
            : [CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP];
        curl_setopt_array($handle, $protocols + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$answer): int {
                $answer .= $chunk;
                return strlen($answer) > self::MAX_BODY ? 0 : strlen($chunk);   // 0 stops the transfer
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return new ListReply(0, '', 'it did not answer within ' . $timeout . ' seconds');
        }
        if ($ok === false && $status === 0) {
            return new ListReply(0, '', $error !== '' ? $error : 'the connection failed');
        }
        if (strlen($answer) > self::MAX_BODY) {
            return new ListReply(0, '', 'the answer was too long');
        }
        return new ListReply($status, $answer);
    }
}
