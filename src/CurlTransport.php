<?php

declare(strict_types=1);

namespace Cleq;

/** {@see Transport} on ext-curl. */
final class CurlTransport implements Transport
{
    public function send(string $url, array $headers, string $body, float $timeoutSeconds): Response
    {
        $retryAfter = null;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new TransportException('curl_init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => max(1, (int) round($timeoutSeconds * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round($timeoutSeconds * 1000)),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                }
                return strlen($line);
            },
        ]);
        $out = curl_exec($ch);
        if ($out === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new TransportException($err !== '' ? $err : 'request failed');
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return new Response($status, (string) $out, $retryAfter);
    }
}
