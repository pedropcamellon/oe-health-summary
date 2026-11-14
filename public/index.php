<?php

/**
 * Home: the sign-in page when no one is signed in, else the patient's health summary.
 * index.php?print=1 shows every section in full for printing or saving as PDF.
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
use OpenEMR\HealthSummary\Page;
use OpenEMR\HealthSummary\PatientSession;
use OpenEMR\HealthSummary\Sparkline;
use OpenEMR\HealthSummary\View;

start_page();

$session = PatientSession::current();
if ($session === null) {
    View::header('Sign in');
    echo '<div class="hero"><h1>' . h(Config::APP_NAME) . '</h1>'
        . '<p class="lead">Your allergies, problems, medicines, test results, vital signs, visits and more, from your care team\'s record, in one place.</p></div>';
    if (isset($_GET['expired'])) {
        echo View::notice(['warn', 'Your sign-in has ended. Please sign in again.']);
    } elseif (isset($_GET['signedout'])) {
        echo View::notice(['ok', 'You are signed out.']);
    }
    $servers = Config::servers();
    if (!Config::isSetUp() || $servers === []) {
        echo '<section class="card"><p>This app isn\'t connected to a practice yet.</p>'
            . '<p><a class="button primary" href="setup.php">Set it up</a> <span class="muted small">(administrators)</span></p></section>';
    } else {
        echo '<section class="card"><h2>Sign in with your patient portal account</h2><div class="servers">';
        foreach (array_keys($servers) as $issuer) {
            echo '<a class="button primary" href="launch.php?' . h(http_build_query(['iss' => $issuer])) . '">Sign in to '
                . h((string)(parse_url($issuer, PHP_URL_HOST) ?: $issuer)) . '</a>';
        }
        echo '</div><p class="muted small">You can also open this app from <b>Health Apps</b> in your patient portal.</p></section>';
    }
    echo '<p class="small"><a href="setup.php">Administration</a></p>';
    View::footer();
    exit;
}

$summary = $session->summary(isset($_GET['refresh']));
$print = isset($_GET['print']);
$limit = static fn(array $rows, int $n): array => $print ? $rows : array_slice($rows, 0, $n);
$patient = $summary->patient();

View::header($patient['name'], $print ? 'printing' : '');
echo Page::bar($patient, $summary, $session, 'index.php');
if ($print) {
    echo '<p class="no-print"><button type="button" class="button primary" data-print>Print or save as PDF</button> <a href="index.php">Back</a></p>';
}

// Allergies first: what anyone treating the patient must see.
$allergies = $summary->allergies();
$rows = array_map(static fn(array $a): array => [
    ['html' => '<strong>' . h($a['name']) . '</strong>' . ($a['criticality'] !== '' ? ' <span class="flag flag-high">High risk</span>' : '') . ($a['unconfirmed'] !== '' ? ' <span class="muted small">(unconfirmed)</span>' : '')],
    $a['reaction'], ucfirst($a['severity']), $a['since'],
], $allergies);
echo Page::card('Allergies', $summary, 'allergies', Page::table(['Allergy', 'Reaction', 'Severity', 'Since'], $rows), 'No allergies are on file.', '', 'attention');

echo '<div class="grid">';

$appointments = $summary->appointments();
echo Page::card('Upcoming appointments', $summary, 'appointments',
    Page::table(['When', 'What', 'With'], array_map(static fn(array $a): array => [$a['when'], $a['what'], $a['with']], $limit($appointments, 4))),
    'No upcoming appointments are on file.');

$conditions = $summary->conditions();
echo Page::card('Health problems', $summary, 'conditions',
    Page::table(['Problem', 'Since'], array_map(static fn(array $c): array => [$c['name'], $c['since']], $limit($conditions['active'], 12))),
    'No current health problems are on file.', $conditions['past'] !== [] ? Page::more('section.php?s=history', 'Past problems') : '');

echo '</div>';

$medications = $summary->medications();
echo Page::card('Medicines', $summary, 'medications',
    Page::table(['Medicine', 'How to take it', 'Prescribed', 'Refills'], array_map(static fn(array $m): array => [
        ['html' => h($m['name']) . ($m['kind'] === 'On your list' ? ' <span class="muted small">on your list</span>' : '')],
        $m['dosage'],
        trim($m['since'] . ($m['prescriber'] !== '' ? ' by ' . $m['prescriber'] : '')),
        $m['refills'],
    ], $medications['active'])),
    'No current medicines are on file.', $medications['past'] !== [] ? Page::more('section.php?s=history', 'Past medicines') : '');

$vitals = $summary->vitals();
$vitalRows = array_map(static fn(array $v): array => [
    $v['label'], ['html' => '<strong>' . h($v['latest']) . '</strong>'], $v['date'],
    ['html' => Sparkline::svg(array_values(array_filter(array_column($v['history'], 'number'), 'is_float')), $v['label'] . ' trend')],
], $vitals);
echo Page::card('Vital signs', $summary, 'vitals', Page::table(['', 'Latest', 'Taken', 'Trend'], $vitalRows), 'No vital signs are on file.', Page::more('section.php?s=vitals', 'History'));

$labs = $summary->labs();
$labRows = array_map(static fn(array $l): array => [
    ['html' => '<a href="section.php?s=labs#' . h(rawurlencode($l['key'])) . '">' . h($l['name']) . '</a>'],
    ['html' => '<strong>' . h($l['latest']['value']) . '</strong>' . Page::flag($l['latest']['flag'])],
    $l['latest']['range'], $l['date'],
], $limit($labs, 10));
echo Page::card('Recent test results', $summary, 'labs', Page::table(['Test', 'Result', 'Normal range', 'Date'], $labRows),
    'No lab results are on file.', Page::more('section.php?s=labs', 'All results'));

echo '<div class="grid">';

$immunizations = $summary->immunizations();
echo Page::card('Immunizations', $summary, 'immunizations',
    Page::table(['Vaccine', 'Date'], array_map(static fn(array $i): array => [$i['name'] . ($i['status'] !== '' ? ' (' . $i['status'] . ')' : ''), $i['date']], $limit($immunizations, 8))),
    'No immunizations are on file.', count($immunizations) > 8 && !$print ? Page::more('section.php?s=history', 'All immunizations') : '');

$encounters = $summary->encounters();
echo Page::card('Recent visits', $summary, 'encounters',
    Page::table(['Date', 'Visit', 'With'], array_map(static fn(array $e): array => [$e['date'], trim($e['type'] . ($e['reason'] !== '' ? ': ' . $e['reason'] : '')), $e['with']], $limit($encounters, 5))),
    'No visits are on file.', Page::more('section.php?s=visits', 'Visits and notes'));

echo '</div><div class="grid">';

$team = $summary->careTeam();
$pcp = $patient['pcp'] !== '' ? [['name' => $patient['pcp'], 'role' => 'Primary care']] : [];
echo Page::card('Care team', $summary, 'careteams',
    Page::table(['Name', 'Role'], array_map(static fn(array $m): array => [$m['name'], $m['role']], array_merge($pcp, $team))),
    'No care team is on file.');

$goals = $summary->goals();
$plans = $summary->carePlans();
$planBody = Page::table(['Goal', 'Status', 'Target date'], array_map(static fn(array $g): array => [$g['goal'], $g['status'], $g['due']], $goals))
    . implode('', array_map(static fn(array $p): string => '<div class="plan"><strong>' . h($p['title']) . '</strong>'
        . ($p['period'] !== '' ? ' <span class="muted small">since ' . h($p['period']) . '</span>' : '') . ($p['detail'] !== '' ? '<p>' . h($p['detail']) . '</p>' : '') . '</div>', $plans));
echo Page::card('Goals and care plans', $summary, $summary->problem('goals') === '' ? 'careplans' : 'goals', $planBody, 'No goals or care plans are on file.');

echo '</div><div class="grid">';

$coverage = $summary->coverage();
echo Page::card('Insurance', $summary, 'coverage',
    Page::table(['Insurer', 'Plan', 'Member ID', 'Since'], array_map(static fn(array $c): array => [$c['payer'], trim($c['plan'] . ($c['kind'] !== '' ? ' (' . $c['kind'] . ')' : '')), $c['member'], $c['since']], $coverage)),
    'No insurance is on file.');

$devices = $summary->devices();
$social = $summary->social();
$otherBody = Page::table(['Item', 'Detail'], array_merge(
    array_map(static fn(array $s): array => [$s['name'], trim($s['value'] . ($s['date'] !== '' ? ' (' . $s['date'] . ')' : ''))], $social),
    array_map(static fn(array $d): array => ['Implanted device: ' . $d['name'], $d['udi']], $devices)
));
echo Page::card('Other', $summary, 'social', $otherBody, 'Nothing else is on file.');

echo '</div>';

$contact = array_filter(['Address' => $patient['address'], 'Phone' => $patient['phone'], 'Email' => $patient['email'], 'Preferred language' => $patient['language']]);
echo Page::card('Your details', $summary, 'patient',
    Page::table(['', ''], array_map(static fn(string $k, string $v): array => [$k, $v], array_keys($contact), $contact), 'details'),
    'No contact details are on file.');

if ($print) {
    foreach (['history' => 'History', 'labs' => 'All lab results'] as $section => $label) {
        // Printing shows the detail pages' content too.
        $_GET['s'] = $section;
        $embedded = true;
        require __DIR__ . '/section.php';
    }
}
View::footer();
