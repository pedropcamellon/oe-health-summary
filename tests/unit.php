<?php

/**
 * Unit checks: formatting, lab flags, the trend line, the summary's sections, and setup helpers.
 *   php tests/unit.php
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
use OpenEMR\HealthSummary\Setup;
use OpenEMR\HealthSummary\Smart;
use OpenEMR\HealthSummary\Sparkline;
use OpenEMR\HealthSummary\Summary;

$count = 0;
$failures = 0;
function check(string $name, bool $ok): void
{
    global $count, $failures;
    $count++;
    if (!$ok) {
        $failures++;
        echo "FAIL  {$name}\n";
    }
}

// Format
check('date: full', Format::date('2026-03-04T10:00:00Z') === 'Mar 4, 2026');
check('date: month', Format::date('2026-03') === 'Mar 2026');
check('date: year', Format::date('2026') === '2026');
check('date: empty', Format::date(null) === '');
check('age', Format::age('2000-06-15', new DateTimeImmutable('2026-06-14')) === '25 years' && Format::age('2025-06-15', new DateTimeImmutable('2026-06-15')) === '1 year');
check('concept: text first', Format::concept(['text' => 'Diabetes', 'coding' => [['display' => 'DM2']]]) === 'Diabetes');
check('concept: display then code', Format::concept(['coding' => [['code' => 'X'], ['display' => 'Shown']]]) === 'Shown' && Format::concept(['coding' => [['code' => 'X']]]) === 'X');
check('number trims zeros', Format::number('98.60') === '98.6' && Format::number(120.0) === '120');
check('quantity', Format::quantity(['value' => 5.50, 'unit' => 'mmol/L']) === '5.5 mmol/L');
check('value: kinds', Format::value(['valueString' => 'Positive']) === 'Positive' && Format::value(['valueBoolean' => false]) === 'No'
    && Format::value(['valueCodeableConcept' => ['text' => 'Never smoker']]) === 'Never smoker');
check('range: low-high', Format::range(['referenceRange' => [['low' => ['value' => 70, 'unit' => 'mg/dL'], 'high' => ['value' => 99, 'unit' => 'mg/dL']]]]) === '70–99 mg/dL');
check('range: text wins', Format::range(['referenceRange' => [['text' => 'Negative']]]) === 'Negative');
check('flag: interpretation code', Format::flag(['interpretation' => [['coding' => [['code' => 'H']]]]]) === 'high'
    && Format::flag(['interpretation' => [['coding' => [['code' => 'LL']]]]]) === 'low'
    && Format::flag(['interpretation' => [['coding' => [['code' => 'N']]]], 'valueQuantity' => ['value' => 500], 'referenceRange' => [['high' => ['value' => 99]]]]) === '');
check('flag: from range when no code', Format::flag(['valueQuantity' => ['value' => 120], 'referenceRange' => [['low' => ['value' => 70], 'high' => ['value' => 99]]]]) === 'high'
    && Format::flag(['valueQuantity' => ['value' => 60], 'referenceRange' => [['low' => ['value' => 70]]]]) === 'low'
    && Format::flag(['valueQuantity' => ['value' => 80], 'referenceRange' => [['low' => ['value' => 70], 'high' => ['value' => 99]]]]) === '');

// Sparkline
check('sparkline: needs two points', Sparkline::svg([1.0], 'x') === '');
$svg = Sparkline::svg([1.0, 3.0, 2.0], 'Weight trend', [1.5, 2.5]);
check('sparkline: svg with points, band and label', str_starts_with($svg, '<svg') && substr_count($svg, ',') >= 3 && str_contains($svg, 'spark-band') && str_contains($svg, 'aria-label="Weight trend"'));
check('sparkline: flat series does not divide by zero', str_contains(Sparkline::svg([5.0, 5.0], 'x'), '<polyline'));

// Setup helpers
check('candidates: base gets the default site path', Setup::candidates('https://ehr.example.org/openemr/') === ['https://ehr.example.org/openemr/apis/default/fhir', 'https://ehr.example.org/openemr']);
check('candidates: a FHIR base is used as typed', Setup::candidates('https://ehr.example.org/apis/default/fhir') === ['https://ehr.example.org/apis/default/fhir']);
check('candidates: scheme added', Setup::candidates('ehr.example.org')[0] === 'https://ehr.example.org/apis/default/fhir');
$threw = false;
try {
    Setup::candidates('not a url at all');
} catch (InvalidArgumentException) {
    $threw = true;
}
check('candidates: rubbish refused', $threw);
$threw = false;
try {
    Setup::checkPassword('short', 'short');
} catch (InvalidArgumentException) {
    $threw = true;
}
check('password: too short refused', $threw);

// Scopes
$registered = 'openid fhirUser launch launch/patient patient/Patient.rs patient/Observation.rs patient/Binary.read';
check('portal launch asks for launch, not launch/patient', Smart::requestScopes($registered, true) === 'openid fhirUser launch patient/Patient.rs patient/Observation.rs patient/Binary.read');
check('app sign-in asks for launch/patient', str_contains(Smart::requestScopes($registered, false), 'launch/patient') && !str_contains(' ' . Smart::requestScopes($registered, false) . ' ', ' launch '));
check('only registered scopes are asked for', !str_contains(Smart::requestScopes($registered, true), 'Condition'));

// Summary sections
$ok = static fn(array $resources): array => ['resources' => $resources, 'status' => 200, 'truncated' => false];
$summary = new Summary([
    'patient' => $ok([['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['given' => ['Ada', 'M'], 'family' => 'Lovelace']], 'birthDate' => '1815-12-10', 'gender' => 'female',
        'identifier' => [['type' => ['coding' => [['code' => 'MR']]], 'value' => 'MRN-1']], 'generalPractitioner' => [['display' => 'Dr. Grace Hopper']]]]),
    'allergies' => $ok([
        ['code' => ['text' => 'Peanut'], 'criticality' => 'high', 'reaction' => [['manifestation' => [['text' => 'Anaphylaxis']], 'severity' => 'severe']]],
        ['code' => ['text' => 'Old'], 'clinicalStatus' => ['coding' => [['code' => 'resolved']]]],
        ['code' => ['text' => 'Aspirin']],
    ]),
    'vitals' => $ok([
        ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '85354-9']]], 'effectiveDateTime' => '2026-01-01',
            'component' => [['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '8480-6']]], 'valueQuantity' => ['value' => 130]],
                ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '8462-4']]], 'valueQuantity' => ['value' => 85]]]],
        ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '85354-9']]], 'effectiveDateTime' => '2026-02-01',
            'component' => [['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '8480-6']]], 'valueQuantity' => ['value' => 122]],
                ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '8462-4']]], 'valueQuantity' => ['value' => 80]]]],
        ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '29463-7']]], 'effectiveDateTime' => '2026-02-01', 'valueQuantity' => ['value' => 150.0, 'unit' => 'lb']],
        ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '8867-4']]], 'status' => 'entered-in-error', 'valueQuantity' => ['value' => 999]],
    ]),
    'labs' => $ok([
        ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '2345-7', 'display' => 'Glucose']]], 'effectiveDateTime' => '2026-01-10',
            'valueQuantity' => ['value' => 90, 'unit' => 'mg/dL'], 'referenceRange' => [['low' => ['value' => 70], 'high' => ['value' => 99]]]],
        ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => '2345-7', 'display' => 'Glucose']]], 'effectiveDateTime' => '2026-02-10',
            'valueQuantity' => ['value' => 130, 'unit' => 'mg/dL'], 'referenceRange' => [['low' => ['value' => 70], 'high' => ['value' => 99]]]],
        ['code' => ['text' => 'Hemoglobin'], 'effectiveDateTime' => '2026-02-11', 'valueQuantity' => ['value' => 14, 'unit' => 'g/dL']],
    ]),
    'conditions' => $ok([['code' => ['text' => 'Hypertension'], 'onsetDateTime' => '2020-01-01'], ['code' => ['text' => 'Flu'], 'clinicalStatus' => ['coding' => [['code' => 'resolved']]]]]),
    'medications' => ['resources' => [], 'status' => 403, 'truncated' => false],
], 'p1', time());
$patient = $summary->patient();
check('patient: name, MRN, age, primary care', $patient['name'] === 'Ada M Lovelace' && $patient['mrn'] === 'MRN-1' && $patient['age'] !== '' && $patient['pcp'] === 'Dr. Grace Hopper');
$allergies = $summary->allergies();
check('allergies: resolved left out, high risk first', count($allergies) === 2 && $allergies[0]['name'] === 'Peanut' && $allergies[0]['criticality'] === 'high risk' && $allergies[0]['reaction'] === 'Anaphylaxis');
$vitals = $summary->vitals();
check('vitals: blood pressure joined, latest last, systolic trend', $vitals[0]['label'] === 'Blood pressure' && $vitals[0]['latest'] === '122/80 mmHg'
    && array_column($vitals[0]['history'], 'number') === [130.0, 122.0]);
check('vitals: entered in error left out, weight shown', count($vitals) === 2 && $vitals[1]['label'] === 'Weight' && $vitals[1]['latest'] === '150 lb');
$labs = $summary->labs();
check('labs: grouped by test, flagged first, latest flagged high', $labs[0]['name'] === 'Glucose' && count($labs[0]['history']) === 2
    && $labs[0]['latest']['value'] === '130 mg/dL' && $labs[0]['latest']['flag'] === 'high' && $labs[0]['latest']['band'] === [70.0, 99.0]);
$conditions = $summary->conditions();
check('conditions: active and past split', count($conditions['active']) === 1 && $conditions['past'][0]['name'] === 'Flu');
check('a refused section explains, the rest still load', str_contains($summary->problem('medications'), "didn't allow") && $summary->problem('labs') === '');
check('a section not read at all reports unreachable', $summary->problem('devices') !== '');
$bundle = $summary->bundle();
check('bundle: a collection of every resource read', $bundle['type'] === 'collection' && count($bundle['entry']) === 13);

echo ($failures === 0 ? 'OK' : 'FAILED') . " ({$count} checks, {$failures} failures)\n";
exit($failures === 0 ? 0 : 1);
