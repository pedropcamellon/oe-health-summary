<?php

/**
 * Settings and registered servers, kept in var/config.json and written by the setup page.
 *
 * The server list is also the issuer allowlist: the app launches only against an OpenEMR it is
 * registered with (or an address an administrator added for it), so a forged ?iss= never
 * receives a code or a token.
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

final class Config
{
    public const APP_NAME = 'My Health Summary';

    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    public static function dir(): string
    {
        $override = getenv('HEALTHSUMMARY_VAR');
        return is_string($override) && $override !== '' ? rtrim($override, '/\\') : dirname(__DIR__) . '/var';
    }

    private static function file(): string
    {
        return self::dir() . '/config.json';
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$data === null) {
            $decoded = is_file(self::file()) ? json_decode((string)file_get_contents(self::file()), true) : null;
            self::$data = (is_array($decoded) ? $decoded : []) + ['servers' => [], 'verify_tls' => true];
        }
        return self::$data;
    }

    /** @param array<string, mixed> $changes */
    public static function save(array $changes): void
    {
        $data = array_merge(self::all(), $changes);
        if (!is_dir(self::dir()) && !mkdir(self::dir(), 0700, true) && !is_dir(self::dir())) {
            throw new RuntimeException('Cannot create ' . self::dir() . '. Make it writable by the web server.');
        }
        $tmp = self::file() . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", LOCK_EX) === false || !rename($tmp, self::file())) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write ' . self::file() . '. Make ' . self::dir() . ' writable by the web server.');
        }
        @chmod(self::file(), 0600);
        self::$data = $data;
    }

    public static function isSetUp(): bool
    {
        return is_string(self::all()['admin_hash'] ?? null);
    }

    public static function verifyTls(): bool
    {
        return (bool)(self::all()['verify_tls'] ?? true);
    }

    public static function requestIsHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        $forwarded = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return ($https !== '' && $https !== 'off') || $forwarded === 'https';
    }

    /**
     * The public URL of public/, as saved by setup, else worked out from this request (scheme,
     * host and the directory the page runs from).
     */
    public static function appUrl(): string
    {
        $saved = self::all()['app_url'] ?? null;
        if (is_string($saved) && $saved !== '') {
            return rtrim($saved, '/');
        }
        return self::detectedAppUrl();
    }

    public static function detectedAppUrl(): string
    {
        $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost');
        $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
        return (self::requestIsHttps() ? 'https' : 'http') . '://' . explode(',', $host)[0] . rtrim($dir, '/');
    }

    public static function launchUri(): string
    {
        return self::appUrl() . '/launch.php';
    }

    public static function redirectUri(): string
    {
        return self::appUrl() . '/callback.php';
    }

    public static function normalizeIssuer(string $issuer): string
    {
        return rtrim(trim($issuer), '/');
    }

    /** @return array<string, array<string, mixed>> issuer => server */
    public static function servers(): array
    {
        $servers = self::all()['servers'] ?? [];
        return is_array($servers) ? $servers : [];
    }

    /**
     * The server registered for this issuer, or for which it is an added address. Returns the
     * registered issuer with it, which is where the app sends its requests.
     *
     * @return array{issuer: string, server: array<string, mixed>}|null
     */
    public static function serverFor(string $issuer): ?array
    {
        $issuer = self::normalizeIssuer($issuer);
        foreach (self::servers() as $registered => $server) {
            $aliases = is_array($server['aliases'] ?? null) ? $server['aliases'] : [];
            if ($registered === $issuer || in_array($issuer, $aliases, true)) {
                return ['issuer' => $issuer, 'server' => $server + ['registered_issuer' => $registered]];
            }
        }
        return null;
    }

    /** @param array<string, mixed> $server */
    public static function saveServer(string $issuer, array $server): void
    {
        $servers = self::servers();
        $servers[self::normalizeIssuer($issuer)] = $server;
        self::save(['servers' => $servers]);
    }

    public static function removeServer(string $issuer): void
    {
        $servers = self::servers();
        unset($servers[self::normalizeIssuer($issuer)]);
        self::save(['servers' => $servers]);
    }

    /**
     * Notes an issuer that tried to launch the app but isn't registered, so the setup page can
     * offer to add it. Only the last few are kept.
     */
    public static function noteUnknownIssuer(string $issuer): void
    {
        if (filter_var($issuer, FILTER_VALIDATE_URL) === false || !preg_match('~^https?://~i', $issuer)) {
            return;
        }
        $file = self::dir() . '/unknown-issuers.json';
        $seen = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
        $seen[self::normalizeIssuer($issuer)] = gmdate('c');
        arsort($seen);
        @file_put_contents($file, json_encode(array_slice($seen, 0, 5, true), JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @return array<string, string> issuer => when */
    public static function unknownIssuers(): array
    {
        $file = self::dir() . '/unknown-issuers.json';
        $seen = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        return is_array($seen) ? $seen : [];
    }

    public static function forgetUnknownIssuer(string $issuer): void
    {
        $seen = self::unknownIssuers();
        unset($seen[self::normalizeIssuer($issuer)]);
        @file_put_contents(self::dir() . '/unknown-issuers.json', json_encode($seen, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** For tests: forget what was read. */
    public static function reset(): void
    {
        self::$data = null;
    }
}
