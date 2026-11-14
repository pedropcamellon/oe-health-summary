<?php

/**
 * OAuth redirect URI: checks the state, exchanges the code (PKCE and the client secret) and keeps
 * the token in the session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\HealthSummary\Config;
use OpenEMR\HealthSummary\Http;
use OpenEMR\HealthSummary\Smart;
use OpenEMR\HealthSummary\View;

start_page();

$again = '<p><a href="index.php">Sign in again</a></p>';
$state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
$pending = $_SESSION['pending'][$state] ?? null;
unset($_SESSION['pending'][$state]);
if (!is_array($pending) || time() - (int)$pending['created'] > 900) {
    View::error(400, 'Your sign-in expired', 'Please open the app again.', $again);
}
if (isset($_GET['error'])) {
    View::error(400, 'Sign-in was not completed', is_string($_GET['error_description'] ?? null) ? $_GET['error_description'] : (string)$_GET['error'], $again);
}
$code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
$match = Config::serverFor((string)$pending['issuer']);
if ($code === '' || $match === null) {
    View::error(400, 'Sign-in failed', 'Your practice did not return a sign-in code.', $again);
}

try {
    $token = (new Smart(new Http(Config::verifyTls())))->exchangeCode((array)$pending['configuration'], $match['server'], $code, (string)$pending['verifier']);
} catch (Throwable $exception) {
    View::error(502, 'Sign-in failed', $exception->getMessage(), $again);
}
if (!is_string($token['patient'] ?? null) || $token['patient'] === '') {
    View::error(400, 'No patient record', 'Your practice did not say whose record this is. Sign in with your patient portal account.', $again);
}

session_regenerate_id(true);
$_SESSION['patient'] = [
    'issuer' => $pending['issuer'],
    'token' => $token['access_token'],
    'scope' => (string)($token['scope'] ?? ''),
    'patient' => $token['patient'],
    'portal' => (bool)$pending['portal'],
    'expires_at' => time() + (is_numeric($token['expires_in'] ?? null) ? (int)$token['expires_in'] : 3600) - 30,
];
unset($_SESSION['summary']);
header('Location: index.php');
exit;
