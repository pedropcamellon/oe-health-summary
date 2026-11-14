<?php

/**
 * HTTP with curl: one request, or several at once (the summary reads a dozen resource types and
 * waits for the slowest instead of their sum).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

use RuntimeException;

final class Http
{
    public function __construct(private readonly bool $verifyTls = true, private readonly int $timeout = 30)
    {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, type: string, error: string}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $result = $this->many(['one' => ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body]])['one'];
        if ($result['status'] === 0) {
            throw new RuntimeException("Could not reach {$url}: {$result['error']}");
        }
        return $result;
    }

    /**
     * Runs the requests in parallel. A request that fails to connect comes back with status 0
     * and the error, never an exception, so one slow or broken endpoint can't sink the rest.
     *
     * @param array<string, array{method: string, url: string, headers?: array<string, string>, body?: ?string}> $requests
     * @return array<string, array{status: int, body: string, type: string, error: string}>
     */
    public function many(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as $key => $request) {
            $ch = curl_init($request['url']);
            $lines = [];
            foreach ($request['headers'] ?? [] as $name => $value) {
                $lines[] = "{$name}: {$value}";
            }
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $request['method'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
                CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ] + (($request['body'] ?? null) !== null ? [CURLOPT_POSTFIELDS => $request['body']] : []));
            curl_multi_add_handle($multi, $ch);
            $handles[$key] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $key => $ch) {
            $results[$key] = [
                'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => (string)curl_multi_getcontent($ch),
                'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
                'error' => curl_error($ch),
            ];
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $results;
    }
}
