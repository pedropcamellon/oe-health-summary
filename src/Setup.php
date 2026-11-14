<?php

/**
 * First-run setup and the administrator's sign-in.
 *
 * A fresh install can only be claimed with the setup key written to var/setup-key.txt, which only
 * someone with access to the server can read. Claiming it sets the administrator password and
 * deletes the key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

use InvalidArgumentException;

final class Setup
{
    public const MIN_PASSWORD = 12;

    public static function keyFile(): string
    {
        return Config::dir() . '/setup-key.txt';
    }

    /** The setup key, created on first use. */
    public static function key(): string
    {
        $file = self::keyFile();
        if (!is_file($file)) {
            if (!is_dir(Config::dir())) {
                @mkdir(Config::dir(), 0700, true);
            }
            if (@file_put_contents($file, implode('-', str_split(strtoupper(bin2hex(random_bytes(6))), 4)) . "\n", LOCK_EX) === false) {
                throw new InvalidArgumentException('Cannot write ' . $file . '. Make ' . Config::dir() . ' writable by the web server.');
            }
            @chmod($file, 0600);
        }
        return trim((string)file_get_contents($file));
    }

    /** Claims the install: checks the key and the password, saves the password hash. */
    public static function claim(string $key, string $password, string $confirm): void
    {
        if (!hash_equals(self::key(), strtoupper(trim($key)))) {
            throw new InvalidArgumentException('That setup key is not right. Open var/setup-key.txt on the server and copy it exactly.');
        }
        self::checkPassword($password, $confirm);
        Config::save([
            'admin_hash' => password_hash($password, PASSWORD_DEFAULT),
            'app_url' => Config::detectedAppUrl(),
            'verify_tls' => true,
            'created' => gmdate('c'),
        ]);
        @unlink(self::keyFile());
    }

    public static function checkPassword(string $password, string $confirm): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new InvalidArgumentException('Use a password of at least ' . self::MIN_PASSWORD . ' characters.');
        }
        if (!hash_equals($password, $confirm)) {
            throw new InvalidArgumentException('The two passwords are not the same.');
        }
    }

    /** Signs the administrator in, slowing down repeated failures. */
    public static function signIn(string $password): bool
    {
        $failures = (int)($_SESSION['admin_failures'] ?? 0);
        if ($failures >= 3) {
            sleep(min(5, $failures - 2));
        }
        $hash = Config::all()['admin_hash'] ?? '';
        if (is_string($hash) && password_verify($password, $hash)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = time();
            unset($_SESSION['admin_failures']);
            return true;
        }
        $_SESSION['admin_failures'] = $failures + 1;
        return false;
    }

    /** Signed in as administrator within the last two hours. */
    public static function isAdmin(): bool
    {
        return is_int($_SESSION['admin'] ?? null) && time() - $_SESSION['admin'] < 7200;
    }

    /**
     * The FHIR base URLs worth trying for what the administrator typed: as typed when it already
     * looks like one, else with OpenEMR's default site path added.
     *
     * @return list<string>
     */
    public static function candidates(string $input): array
    {
        $input = Config::normalizeIssuer($input);
        if ($input !== '' && !preg_match('~^https?://~i', $input)) {
            $input = 'https://' . $input;
        }
        if (filter_var($input, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Enter your OpenEMR address, for example https://ehr.example.org or https://ehr.example.org/openemr.');
        }
        if (preg_match('~/fhir$~i', $input)) {
            return [$input];
        }
        return [$input . '/apis/default/fhir', $input];
    }
}
