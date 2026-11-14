<?php

/**
 * SMART launch URI.
 *
 *  - From OpenEMR's patient portal: launch.php?iss=<fhir base>&launch=<opaque> (asks for `launch`).
 *  - From this app's sign-in page:  launch.php?iss=<fhir base>                  (asks for `launch/patient`).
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

$issuer = is_string($_GET['iss'] ?? null) ? Config::normalizeIssuer($_GET['iss']) : '';
$launch = is_string($_GET['launch'] ?? null) && $_GET['launch'] !== '' ? $_GET['launch'] : null;
if ($issuer === '') {
    header('Location: index.php');
    exit;
}
$match = Config::serverFor($issuer);
if ($match === null) {
    // Refusing unknown issuers keeps a forged ?iss= from ever receiving a code or token. The
    // address is noted so the administrator can add it if it is really their OpenEMR.
    Config::noteUnknownIssuer($issuer);
    View::error(400, 'This practice isn\'t connected yet', "This app isn't set up for {$issuer}. Please tell your practice; their administrator can add it on the app's setup page.");
}

try {
    $configuration = (new Smart(new Http(Config::verifyTls())))->discover($issuer);
} catch (Throwable $exception) {
    View::error(502, 'Your practice could not be reached', $exception->getMessage());
}

$state = Smart::base64Url(random_bytes(32));
$verifier = Smart::newVerifier();
$_SESSION['pending'][$state] = [
    'issuer' => $issuer,
    'verifier' => $verifier,
    'configuration' => $configuration,
    'portal' => $launch !== null,
    'created' => time(),
];
$_SESSION['pending'] = array_slice($_SESSION['pending'], -5, null, true);

$server = $match['server'];
header('Location: ' . Smart::authorizeUrl(
    $configuration,
    (string)$server['client_id'],
    $issuer,
    Smart::requestScopes((string)($server['scope'] ?? Smart::REGISTER_SCOPES), $launch !== null),
    $state,
    $verifier,
    $launch
));
exit;
