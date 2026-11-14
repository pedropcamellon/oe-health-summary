<?php

/**
 * Detail pages: section.php?s=labs (every result with its history), vitals (every reading),
 * visits (visits and clinical notes) or history (past problems and medicines, immunizations,
 * procedures). index.php?print=1 includes this file to print the detail too.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\HealthSummary\Format;
use OpenEMR\HealthSummary\Page;
use OpenEMR\HealthSummary\PatientSession;
use OpenEMR\HealthSummary\Sparkline;
use OpenEMR\HealthSummary\View;

$embedded ??= false;
if (!$embedded) {
    start_page();
    $session = PatientSession::require();
    $summary = $session->summary();
}
$section = is_string($_GET['s'] ?? null) ? $_GET['s'] : 'labs';
$titles = ['labs' => 'Lab results', 'vitals' => 'Vital signs', 'visits' => 'Visits and notes', 'history' => 'History'];
if (!isset($titles[$section])) {
    $section = 'labs';
}
if (!$embedded) {
    $patient = $summary->patient();
    View::header($titles[$section]);
    echo Page::bar($patient, $summary, $session, 'section.php?s=' . $section);
} else {
    echo '<h2 class="print-section">' . h($titles[$section]) . '</h2>';
}

switch ($section) {
    case 'labs':
        $labs = $summary->labs();
        $body = '';
        foreach ($labs as $lab) {
            $numbers = array_values(array_filter(array_column($lab['history'], 'number'), 'is_float'));
            $band = $lab['latest']['band'];
            $rows = array_map(static fn(array $h): array => [
                Format::date($h['date']),
                ['html' => '<strong>' . h($h['value']) . '</strong>' . Page::flag($h['flag'])],
                $h['range'],
                $h['note'],
            ], array_reverse($lab['history']));
            $body .= '<article class="test" id="' . h(rawurlencode($lab['key'])) . '"><div class="test-head"><h3>' . h($lab['name']) . '</h3>'
                . Sparkline::svg($numbers, $lab['name'] . ' trend', is_array($band) ? $band : null) . '</div>'
                . Page::table(['Date', 'Result', 'Normal range', 'Note'], $rows) . '</article>';
        }
        echo Page::card('Results by test', $summary, 'labs', $body, 'No lab results are on file.');
        if ($labs !== []) {
            echo '<p class="muted small">Results are flagged high or low against the normal range your lab reported. Ask your care team what a result means for you.</p>';
        }
        $reports = $summary->reports();
        echo Page::card('Reports', $summary, 'reports', Page::table(['Date', 'Report', 'Conclusion'], array_map(static fn(array $r): array => [
            $r['date'], trim($r['name'] . ($r['status'] !== '' ? ' (' . $r['status'] . ')' : '')), $r['conclusion'],
        ], $reports)), 'No reports are on file.');
        break;

    case 'vitals':
        $body = '';
        foreach ($summary->vitals() as $vital) {
            $numbers = array_values(array_filter(array_column($vital['history'], 'number'), 'is_float'));
            $rows = array_map(static fn(array $h): array => [Format::date($h['date']), $h['value']], array_reverse($vital['history']));
            $body .= '<article class="test"><div class="test-head"><h3>' . h($vital['label']) . '</h3>' . Sparkline::svg($numbers, $vital['label'] . ' trend') . '</div>'
                . Page::table(['Taken', 'Reading'], $rows) . '</article>';
        }
        echo Page::card('Readings', $summary, 'vitals', $body, 'No vital signs are on file.');
        break;

    case 'visits':
        $documents = $summary->documents();
        $byEncounter = [];
        foreach ($documents as $document) {
            if ($document['encounter'] !== '') {
                $byEncounter[$document['encounter']][] = $document;
            }
        }
        $link = static fn(array $d): string => '<a href="document.php?' . h(http_build_query(['id' => $d['id']])) . '">' . h($d['title']) . '</a>'
            . ($d['author'] !== '' ? ' <span class="muted small">by ' . h($d['author']) . '</span>' : '');
        $rows = array_map(static fn(array $e): array => [
            $e['date'],
            trim($e['type'] . ($e['reason'] !== '' ? ': ' . $e['reason'] : '')),
            trim($e['with'] . ($e['where'] !== '' ? ($e['with'] !== '' ? ', ' : '') . $e['where'] : '')),
            ['html' => implode('<br>', array_map($link, $byEncounter[$e['id']] ?? []))],
        ], $summary->encounters());
        echo Page::card('Visits', $summary, 'encounters', Page::table(['Date', 'Visit', 'With', 'Notes'], $rows), 'No visits are on file.');
        echo Page::card('Notes and documents', $summary, 'documents', Page::table(['Date', 'Document', 'Kind'], array_map(
            static fn(array $d): array => [$d['date'], ['html' => $link($d)], $d['kind']],
            $documents
        )), 'No notes or documents are shared with you.');
        break;

    case 'history':
        $conditions = $summary->conditions();
        echo Page::card('Past health problems', $summary, 'conditions', Page::table(['Problem', 'Since', 'Resolved'], array_map(
            static fn(array $c): array => [$c['name'], $c['since'], $c['ended']],
            $conditions['past']
        )), 'No past health problems are on file.');
        $medications = $summary->medications();
        echo Page::card('Past medicines', $summary, 'medications', Page::table(['Medicine', 'How it was taken', 'Prescribed', 'Status'], array_map(
            static fn(array $m): array => [$m['name'], $m['dosage'], $m['since'], ucfirst($m['status'])],
            $medications['past']
        )), 'No past medicines are on file.');
        echo Page::card('All immunizations', $summary, 'immunizations', Page::table(['Vaccine', 'Date', 'Lot'], array_map(
            static fn(array $i): array => [$i['name'] . ($i['status'] !== '' ? ' (' . $i['status'] . ')' : ''), $i['date'], $i['lot']],
            $summary->immunizations()
        )), 'No immunizations are on file.');
        echo Page::card('Procedures', $summary, 'procedures', Page::table(['Procedure', 'Date'], array_map(
            static fn(array $p): array => [$p['name'], $p['date']],
            $summary->procedures()
        )), 'No procedures are on file.');
        break;
}

if (!$embedded) {
    View::footer();
}
