<?php

/**
 * Bootstrap: autoload, error handling, the session and the helpers every page uses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('My Health Summary needs PHP 8.1 or newer.');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'OpenEMR\\HealthSummary\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

/** Escapes text for HTML. */
function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Starts the session with safe cookie settings and sends the security headers. The access token
 * lives only in the session, server side; the browser never sees it.
 */
function start_page(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('healthsummary');
        session_start([
            'cookie_httponly' => true,
            'cookie_secure' => \OpenEMR\HealthSummary\Config::requestIsHttps(),
            'cookie_samesite' => 'Lax',
            'use_strict_mode' => true,
        ]);
    }
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}

/** The session's CSRF token, created on first use. */
function csrf_token(): string
{
    if (!is_string($_SESSION['csrf'] ?? null)) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

/** Whether the POST carries the session's CSRF token. */
function csrf_ok(): bool
{
    return is_string($_POST['csrf'] ?? null) && hash_equals(csrf_token(), $_POST['csrf']);
}
