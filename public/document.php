<?php

/**
 * One clinical note or document. Text is shown as text (HTML and XML are reduced to their words,
 * never rendered), common images inline, and anything else (PDF, CDA) is offered as a download.
 * The content is fetched only from the patient's own OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\HealthSummary\Format;
use OpenEMR\HealthSummary\Page;
use OpenEMR\HealthSummary\PatientSession;
use OpenEMR\HealthSummary\View;

start_page();
$session = PatientSession::require();
$summary = $session->summary();
$id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
// Only a document read for this patient, never an id from the URL alone.
$document = $id !== '' ? $summary->document($id) : null;
if ($document === null) {
    View::error(404, 'Document not found', 'That document is not in your record.', '<p><a href="section.php?s=visits">Back to visits and notes</a></p>');
}

$attachment = is_array($document['content'][0]['attachment'] ?? null) ? $document['content'][0]['attachment'] : [];
$title = (is_string($attachment['title'] ?? null) ? $attachment['title'] : '') ?: Format::concept($document['type'] ?? null) ?: 'Document';
$content = $session->fhir()->attachment($attachment);
$type = $content['type'] ?? '';

if ($content !== null && isset($_GET['download'])) {
    $extension = match (true) {
        str_contains($type, 'pdf') => 'pdf',
        str_contains($type, 'xml') => 'xml',
        str_contains($type, 'html') => 'html',
        str_starts_with($type, 'image/') => explode('/', $type)[1],
        default => 'txt',
    };
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $title) . '.' . preg_replace('/[^a-z0-9]/', '', $extension) . '"');
    echo $content['data'];
    exit;
}

$patient = $summary->patient();
View::header($title);
echo Page::bar($patient, $summary, $session, '');
echo '<p class="no-print"><a href="section.php?s=visits">← Visits and notes</a></p>';
echo '<article class="card document"><h2>' . h($title) . '</h2><p class="muted small">'
    . h(implode(' · ', array_filter([Format::date($document['date'] ?? null), Format::concept($document['type'] ?? null), Format::reference($document['author'][0] ?? null)])))
    . '</p>';
if ($content === null) {
    echo '<p class="muted">This document could not be opened. It may be stored somewhere this app doesn\'t read from.</p>';
} elseif (str_starts_with($type, 'text/plain')) {
    echo '<pre class="note-text">' . h($content['data']) . '</pre>';
} elseif (str_contains($type, 'html') || str_contains($type, 'xml')) {
    $text = trim((string)preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags((string)preg_replace('~<(br|/p|/div|/tr|/li|/h\d)[^>]*>~i', "\n", $content['data'])))));
    echo '<pre class="note-text">' . h($text) . '</pre>';
    echo '<p><a class="button" href="document.php?' . h(http_build_query(['id' => $id, 'download' => 1])) . '">Download the original</a></p>';
} elseif (in_array($type, ['image/png', 'image/jpeg', 'image/gif'], true)) {
    echo '<img class="note-image" alt="' . h($title) . '" src="data:' . h($type) . ';base64,' . base64_encode($content['data']) . '">';
} else {
    echo '<p>This document is a ' . h($type !== '' ? $type : 'file') . '.</p>'
        . '<p><a class="button primary" href="document.php?' . h(http_build_query(['id' => $id, 'download' => 1])) . '">Download it</a></p>';
}
echo '</article>';
View::footer();
