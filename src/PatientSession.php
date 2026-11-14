<?php

/**
 * The signed-in patient: their token, and the summary read with it, cached in the session for a
 * few minutes so moving between pages doesn't re-read everything.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class PatientSession
{
    public const CACHE_SECONDS = 300;

    private function __construct(public readonly array $record)
    {
    }

    /** The signed-in patient, or null when no one is signed in or the token has expired. */
    public static function current(): ?self
    {
        $record = $_SESSION['patient'] ?? null;
        if (!is_array($record) || time() >= (int)($record['expires_at'] ?? 0)) {
            unset($_SESSION['patient'], $_SESSION['summary']);
            return null;
        }
        return new self($record);
    }

    /** Ends the page when no one is signed in. */
    public static function require(): self
    {
        $session = self::current();
        if ($session === null) {
            header('Location: index.php?expired=1');
            exit;
        }
        return $session;
    }

    public function fhir(): Fhir
    {
        return new Fhir(new Http(Config::verifyTls()), (string)$this->record['issuer'], (string)$this->record['token']);
    }

    public function minutesLeft(): int
    {
        return max(0, intdiv((int)$this->record['expires_at'] - time(), 60));
    }

    /** The summary, from the session when it is fresh, else read again. */
    public function summary(bool $refresh = false): Summary
    {
        $cached = $_SESSION['summary'] ?? null;
        if (!$refresh && is_array($cached) && time() - (int)$cached['loadedAt'] < self::CACHE_SECONDS) {
            return Summary::import($cached);
        }
        $summary = Summary::load($this->fhir(), (string)$this->record['patient']);
        if ($summary->signedOut()) {
            unset($_SESSION['patient'], $_SESSION['summary']);
            header('Location: index.php?expired=1');
            exit;
        }
        $_SESSION['summary'] = $summary->export();
        return $summary;
    }
}
