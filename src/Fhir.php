<?php

/**
 * FHIR reads with the launch's access token: several searches at once, following each search's
 * next pages, and a Binary fetch limited to the same server.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class Fhir
{
    /** The most pages followed per search, so one huge history can't stall the page. */
    public const MAX_PAGES = 5;

    public function __construct(private readonly Http $http, private readonly string $base, private readonly string $token)
    {
    }

    public function base(): string
    {
        return rtrim($this->base, '/');
    }

    /** @return array<string, string> */
    private function headers(string $accept = 'application/fhir+json'): array
    {
        return ['Authorization' => 'Bearer ' . $this->token, 'Accept' => $accept];
    }

    /**
     * Runs the searches in parallel and follows their next links.
     *
     * Each result is the resources found, or an error: `status` 401 (the sign-in ended), 403 (not
     * allowed: the scope wasn't granted), or anything else the server answered.
     *
     * @param array<string, string> $searches key => relative search path
     * @return array<string, array{resources: list<array<string, mixed>>, status: int, truncated: bool}>
     */
    public function searchAll(array $searches): array
    {
        $requests = [];
        foreach ($searches as $key => $path) {
            $requests[$key] = ['method' => 'GET', 'url' => $this->base() . '/' . ltrim($path, '/'), 'headers' => $this->headers()];
        }
        $results = [];
        foreach ($this->http->many($requests) as $key => $response) {
            $results[$key] = ['resources' => [], 'status' => $response['status'], 'truncated' => false];
            $page = $response;
            for ($pages = 1; ; $pages++) {
                $bundle = json_decode($page['body'], true);
                if ($page['status'] !== 200 || !is_array($bundle)) {
                    if ($pages === 1) {
                        $results[$key]['status'] = $page['status'] ?: 502;
                    }
                    break;
                }
                foreach (is_array($bundle['entry'] ?? null) ? $bundle['entry'] : [] as $entry) {
                    if (is_array($entry['resource'] ?? null) && ($entry['search']['mode'] ?? 'match') !== 'outcome') {
                        $results[$key]['resources'][] = $entry['resource'];
                    }
                }
                $next = $this->nextLink($bundle);
                if ($next === null) {
                    break;
                }
                if ($pages >= self::MAX_PAGES) {
                    $results[$key]['truncated'] = true;
                    break;
                }
                $page = $this->http->many(['next' => ['method' => 'GET', 'url' => $next, 'headers' => $this->headers()]])['next'];
            }
        }
        return $results;
    }

    /** The bundle's next page, only when it is on this server. */
    private function nextLink(array $bundle): ?string
    {
        foreach (is_array($bundle['link'] ?? null) ? $bundle['link'] : [] as $link) {
            $url = is_array($link) && ($link['relation'] ?? null) === 'next' && is_string($link['url'] ?? null) ? $link['url'] : null;
            if ($url !== null && $this->isOnServer($url)) {
                return $url;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function read(string $path): ?array
    {
        $r = $this->http->many(['read' => ['method' => 'GET', 'url' => $this->base() . '/' . ltrim($path, '/'), 'headers' => $this->headers()]])['read'];
        $json = json_decode($r['body'], true);
        return $r['status'] === 200 && is_array($json) ? $json : null;
    }

    /** Whether a URL is under this FHIR server, so the token is never sent anywhere else. */
    public function isOnServer(string $url): bool
    {
        $base = $this->base() . '/';
        return strncasecmp($url, $base, strlen($base)) === 0;
    }

    /**
     * A document's content from its attachment: the Binary on this server, or inline data. Null
     * when the attachment points anywhere else.
     *
     * @param array<string, mixed> $attachment
     * @return array{type: string, data: string}|null
     */
    public function attachment(array $attachment): ?array
    {
        $type = is_string($attachment['contentType'] ?? null) ? strtolower($attachment['contentType']) : 'application/octet-stream';
        if (is_string($attachment['data'] ?? null)) {
            $data = base64_decode($attachment['data'], true);
            return $data === false ? null : ['type' => $type, 'data' => $data];
        }
        $url = is_string($attachment['url'] ?? null) ? $attachment['url'] : '';
        if (!str_contains($url, '://')) {
            $url = $url !== '' ? $this->base() . '/' . ltrim($url, '/') : '';
        }
        if ($url === '' || !$this->isOnServer($url) || preg_match('~/Binary/[^/?#]+$~', $url) !== 1) {
            return null;
        }
        $r = $this->http->many(['bin' => ['method' => 'GET', 'url' => $url, 'headers' => $this->headers('application/fhir+json')]])['bin'];
        if ($r['status'] !== 200) {
            return null;
        }
        $json = json_decode($r['body'], true);
        if (is_array($json) && ($json['resourceType'] ?? null) === 'Binary') {
            $data = is_string($json['data'] ?? null) ? base64_decode($json['data'], true) : '';
            return $data === false ? null : ['type' => is_string($json['contentType'] ?? null) ? strtolower($json['contentType']) : $type, 'data' => $data];
        }
        return ['type' => strtolower(explode(';', $r['type'])[0] ?: $type), 'data' => $r['body']];
    }
}
