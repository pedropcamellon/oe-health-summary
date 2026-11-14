<?php

/**
 * The patient's record as read for the summary, as one FHIR collection Bundle to keep or share.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\HealthSummary\PatientSession;

start_page();
$summary = PatientSession::require()->summary();
header('Content-Type: application/fhir+json');
header('Content-Disposition: attachment; filename="health-summary-' . date('Y-m-d') . '.json"');
echo json_encode($summary->bundle(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
