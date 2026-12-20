<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * ListTransport over the curl extension (used when it is loaded). It uses only options that libcurl 7.61 has, plus the protocol
 * limit in whichever form this libcurl knows.
 */
final class CurlListTransport implements ListTransport
{
    public function post(string $url, string $body, array $headers, int $timeout): ListReply
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return new ListReply(0, '', 'curl could not start');
        }
        $answer = '';
        // Only the URL's own protocol. libcurl 7.85 added the string option; older ones (some hosts) have only the number.
        $https = str_starts_with($url, 'https://');
        $protocols = defined('CURLOPT_PROTOCOLS_STR') ? [constant('CURLOPT_PROTOCOLS_STR') => $https ? 'https' : 'http']
            : [CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP];
        curl_setopt_array($handle, $protocols + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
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
        return new ListReply($status, substr($answer, 0, self::MAX_BODY));
    }
}
