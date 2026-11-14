<?php

/**
 * Pieces the summary pages share: the patient bar, section cards and small tables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class Page
{
    /** The bar across the top: who, the date read, and the page links. */
    public static function bar(array $patient, Summary $summary, PatientSession $session, string $current): string
    {
        $links = ['index.php' => 'Summary', 'section.php?s=labs' => 'Lab results', 'section.php?s=vitals' => 'Vital signs',
            'section.php?s=visits' => 'Visits and notes', 'section.php?s=history' => 'History'];
        $nav = '';
        foreach ($links as $href => $label) {
            $nav .= '<a href="' . h($href) . '"' . ($href === $current ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
        }
        $facts = array_filter([
            $patient['born'] !== '' ? 'Born ' . $patient['born'] . ($patient['age'] !== '' ? ' (' . $patient['age'] . ')' : '') : '',
            $patient['sex'],
            $patient['mrn'] !== '' ? 'Record ' . $patient['mrn'] : '',
        ]);
        return '<header class="patient-bar">'
            . '<div><h1 class="patient-name">' . h($patient['name']) . '</h1><div class="muted small">' . h(implode(' · ', $facts)) . '</div></div>'
            . '<div class="bar-actions no-print">'
            . '<a class="button" href="index.php?refresh=1" title="Read your record again">Refresh</a>'
            . '<a class="button" href="index.php?print=1">Print</a>'
            . '<a class="button" href="download.php" title="Your record as a FHIR file">Download</a>'
            . '<form method="post" action="signout.php" class="inline">' . View::csrf() . '<button type="submit" class="button">Sign out</button></form>'
            . '</div></header>'
            . '<nav class="tabs no-print">' . $nav . '</nav>'
            . '<p class="muted small print-only">Printed ' . h(date('M j, Y g:i A')) . ' from ' . h((string)parse_url((string)$session->record['issuer'], PHP_URL_HOST)) . '</p>'
            . '<p class="muted small no-print">Read ' . h(date('g:i A', $summary->loadedAt)) . ' · signed in for ' . $session->minutesLeft() . ' more minutes'
            . ($session->record['portal'] ? ' · opened from your patient portal' : '') . '</p>';
    }

    /** A section card: title, an optional "see all" link, and the body or why it's missing. */
    public static function card(string $title, Summary $summary, string $key, string $body, string $empty, string $more = '', string $class = ''): string
    {
        $problem = $summary->problem($key);
        $content = match (true) {
            $problem !== '' => '<p class="muted">' . h($problem) . '</p>',
            $body === '' => '<p class="muted">' . h($empty) . '</p>',
            default => $body . ($summary->truncated($key) ? '<p class="muted small">Showing the most recent; there is more in your record.</p>' : ''),
        };
        return '<section class="card ' . h($class) . '"><div class="card-head"><h2>' . h($title) . '</h2>' . $more . '</div>' . $content . '</section>';
    }

    /**
     * A plain table. Cells are text; a cell given as ['html' => ...] is trusted markup built by the app.
     *
     * @param list<string> $headings
     * @param list<list<string|array{html: string}>> $rows
     */
    public static function table(array $headings, array $rows, string $class = ''): string
    {
        if ($rows === []) {
            return '';
        }
        $html = '<div class="table-wrap"><table class="' . h($class) . '"><thead><tr>';
        foreach ($headings as $heading) {
            $html .= '<th scope="col">' . h($heading) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . (is_array($cell) ? $cell['html'] : h($cell)) . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    /** A flag badge for a lab result. */
    public static function flag(string $flag): string
    {
        return $flag === '' ? '' : ' <span class="flag flag-' . h($flag) . '">' . h(ucfirst($flag)) . '</span>';
    }

    public static function more(string $href, string $label = 'See all'): string
    {
        return '<a class="more no-print" href="' . h($href) . '">' . h($label) . '</a>';
    }
}
