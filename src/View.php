<?php

/**
 * Page chrome: header, footer, error pages, and small shared pieces. No inline script or style, so
 * the strict Content-Security-Policy holds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class View
{
    public static function header(string $title, string $bodyClass = ''): void
    {
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . h($title) . ' · ' . h(Config::APP_NAME) . '</title>'
            . '<link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/print.css" media="print">'
            . '<script src="assets/app.js" defer></script>'
            . '</head><body' . ($bodyClass !== '' ? ' class="' . h($bodyClass) . '"' : '') . '><main class="page">';
    }

    public static function footer(): void
    {
        echo '<footer class="muted small">' . h(Config::APP_NAME) . ' shows what your care team has on file. '
            . 'If something looks wrong or is missing, tell your care team. In an emergency, call your local emergency number.</footer>'
            . '</main></body></html>';
    }

    public static function error(int $status, string $title, string $message, string $action = ''): never
    {
        http_response_code($status);
        self::header($title);
        echo '<h1>' . h($title) . '</h1><p class="notice warn">' . h($message) . '</p>' . $action;
        self::footer();
        exit;
    }

    /** A notice block. */
    public static function notice(?array $notice): string
    {
        return $notice === null ? '' : '<p class="notice ' . h($notice[0]) . '" role="status">' . h($notice[1]) . '</p>';
    }

    /** A hidden CSRF field for a form. */
    public static function csrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    }
}
