<?php

/**
 * The health summary: reads everything the patient's token allows in one parallel batch, and turns
 * each resource type into rows a page can show. Each section keeps its own status, so a section
 * the patient didn't allow, or that failed, says so while the rest still show.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

final class Summary
{
    private const LOINC = 'http://loinc.org';

    /** Vital signs by LOINC code: label, and order on the page. */
    public const VITALS = [
        '85354-9' => 'Blood pressure',
        '8867-4' => 'Heart rate',
        '9279-1' => 'Breathing rate',
        '8310-5' => 'Temperature',
        '59408-5' => 'Oxygen level',
        '2708-6' => 'Oxygen level',
        '29463-7' => 'Weight',
        '8302-2' => 'Height',
        '39156-5' => 'BMI',
        '8287-5' => 'Head size',
    ];

    /** @var array<string, array{resources: list<array<string, mixed>>, status: int, truncated: bool}> */
    private array $raw;

    /** @param array<string, array{resources: list<array<string, mixed>>, status: int, truncated: bool}> $raw */
    public function __construct(array $raw, private readonly string $patientId, public readonly int $loadedAt)
    {
        $this->raw = $raw;
    }

    /** The searches that make up the summary. */
    public static function searches(string $patientId): array
    {
        $p = rawurlencode($patientId);
        return [
            'patient' => "Patient?_id={$p}",
            'allergies' => "AllergyIntolerance?patient={$p}&_count=100",
            'conditions' => "Condition?patient={$p}&_count=100",
            'medications' => "MedicationRequest?patient={$p}&_count=100",
            'immunizations' => "Immunization?patient={$p}&_count=100",
            'vitals' => "Observation?patient={$p}&category=vital-signs&_count=200",
            'labs' => "Observation?patient={$p}&category=laboratory&_count=200",
            'social' => "Observation?patient={$p}&category=social-history&_count=50",
            'reports' => "DiagnosticReport?patient={$p}&_count=100",
            'procedures' => "Procedure?patient={$p}&_count=100",
            'encounters' => "Encounter?patient={$p}&_count=100",
            'careteams' => "CareTeam?patient={$p}&_count=50",
            'goals' => "Goal?patient={$p}&_count=50",
            'careplans' => "CarePlan?patient={$p}&_count=50",
            'coverage' => "Coverage?patient={$p}&_count=20",
            'devices' => "Device?patient={$p}&_count=50",
            'documents' => "DocumentReference?patient={$p}&_count=100",
            'appointments' => "Appointment?patient={$p}&_count=50",
        ];
    }

    public static function load(Fhir $fhir, string $patientId): self
    {
        return new self($fhir->searchAll(self::searches($patientId)), $patientId, time());
    }

    /** @return array<string, mixed> for the session */
    public function export(): array
    {
        return ['raw' => $this->raw, 'patient' => $this->patientId, 'loadedAt' => $this->loadedAt];
    }

    public static function import(array $data): self
    {
        return new self((array)$data['raw'], (string)$data['patient'], (int)$data['loadedAt']);
    }

    /** Whether any read was answered 401: the sign-in has ended. */
    public function signedOut(): bool
    {
        foreach ($this->raw as $result) {
            if ($result['status'] === 401) {
                return true;
            }
        }
        return false;
    }

    /** '' when the section loaded, else why not, in words. */
    public function problem(string $key): string
    {
        $status = $this->raw[$key]['status'] ?? 0;
        return match (true) {
            $status === 200 => '',
            $status === 403 => 'You didn\'t allow the app to see this, or your practice doesn\'t share it.',
            $status === 401 => 'Your sign-in has ended.',
            $status === 0 => 'Your practice could not be reached.',
            default => "Your practice couldn't send this right now (error {$status}).",
        };
    }

    public function truncated(string $key): bool
    {
        return $this->raw[$key]['truncated'] ?? false;
    }

    /** @return list<array<string, mixed>> */
    private function resources(string $key): array
    {
        return $this->raw[$key]['resources'] ?? [];
    }

    /** Every resource read, as a FHIR collection Bundle for the patient to download. */
    public function bundle(): array
    {
        $entries = [];
        $seen = [];
        foreach ($this->raw as $result) {
            foreach ($result['resources'] as $resource) {
                $key = ($resource['resourceType'] ?? '') . '/' . ($resource['id'] ?? count($seen));
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $entries[] = ['resource' => $resource];
                }
            }
        }
        return ['resourceType' => 'Bundle', 'type' => 'collection', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $this->loadedAt), 'entry' => $entries];
    }

    // ---- Sections ------------------------------------------------------------------------------

    /** @return array<string, string> name, born, age, sex, mrn, phone, email, address, language, pcp */
    public function patient(): array
    {
        $patient = $this->resources('patient')[0] ?? [];
        $name = is_array($patient['name'][0] ?? null) ? $patient['name'][0] : [];
        $given = is_array($name['given'] ?? null) ? implode(' ', array_filter($name['given'], 'is_string')) : '';
        $telecom = static function (string $system) use ($patient): string {
            foreach (is_array($patient['telecom'] ?? null) ? $patient['telecom'] : [] as $t) {
                if (($t['system'] ?? null) === $system && is_string($t['value'] ?? null) && $t['value'] !== '') {
                    return $t['value'];
                }
            }
            return '';
        };
        $address = is_array($patient['address'][0] ?? null) ? $patient['address'][0] : [];
        $mrn = '';
        foreach (is_array($patient['identifier'] ?? null) ? $patient['identifier'] : [] as $identifier) {
            if (Format::code($identifier['type'] ?? null) === 'MR' && is_string($identifier['value'] ?? null)) {
                $mrn = $identifier['value'];
            }
        }
        return [
            'name' => trim($given . ' ' . (is_string($name['family'] ?? null) ? $name['family'] : '')) ?: 'Your health summary',
            'born' => Format::date($patient['birthDate'] ?? null),
            'age' => Format::age($patient['birthDate'] ?? null),
            'sex' => is_string($patient['gender'] ?? null) ? ucfirst($patient['gender']) : '',
            'mrn' => $mrn,
            'phone' => $telecom('phone'),
            'email' => $telecom('email'),
            'address' => trim(implode(', ', array_filter([
                is_array($address['line'] ?? null) ? implode(' ', $address['line']) : '',
                (string)($address['city'] ?? ''),
                trim(($address['state'] ?? '') . ' ' . ($address['postalCode'] ?? '')),
            ]))),
            'language' => Format::concept($patient['communication'][0]['language'] ?? null),
            'pcp' => Format::reference($patient['generalPractitioner'][0] ?? null),
        ];
    }

    /** @return list<array<string, string>> name, reaction, severity, criticality, since */
    public function allergies(): array
    {
        $rows = [];
        foreach ($this->resources('allergies') as $a) {
            $clinical = Format::code($a['clinicalStatus'] ?? null) ?: 'active';
            $verification = Format::code($a['verificationStatus'] ?? null);
            if (in_array($clinical, ['inactive', 'resolved'], true) || in_array($verification, ['refuted', 'entered-in-error'], true)) {
                continue;
            }
            $reaction = is_array($a['reaction'][0] ?? null) ? $a['reaction'][0] : [];
            $rows[] = [
                'name' => Format::concept($a['code'] ?? null) ?: 'Unnamed allergy',
                'reaction' => implode(', ', array_filter(array_map([Format::class, 'concept'], is_array($reaction['manifestation'] ?? null) ? $reaction['manifestation'] : []))),
                'severity' => is_string($reaction['severity'] ?? null) ? $reaction['severity'] : '',
                'criticality' => ($a['criticality'] ?? '') === 'high' ? 'high risk' : '',
                'since' => Format::date($a['onsetDateTime'] ?? $a['recordedDate'] ?? null),
                'unconfirmed' => $verification === 'unconfirmed' ? 'yes' : '',
            ];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($y['criticality'], $x['criticality']) ?: strcasecmp($x['name'], $y['name']));
        return $rows;
    }

    /** @return array{active: list<array<string, string>>, past: list<array<string, string>>} */
    public function conditions(): array
    {
        $active = [];
        $past = [];
        foreach ($this->resources('conditions') as $c) {
            if (Format::code($c['verificationStatus'] ?? null) === 'entered-in-error') {
                continue;
            }
            $clinical = Format::code($c['clinicalStatus'] ?? null) ?: 'active';
            $row = [
                'name' => Format::concept($c['code'] ?? null) ?: 'Unnamed condition',
                'since' => Format::date($c['onsetDateTime'] ?? $c['recordedDate'] ?? null),
                'ended' => Format::date($c['abatementDateTime'] ?? null),
                'category' => Format::concept($c['category'][0] ?? null),
                'sort' => Format::sortKey($c['onsetDateTime'] ?? $c['recordedDate'] ?? ''),
            ];
            if (in_array($clinical, ['active', 'recurrence', 'relapse'], true)) {
                $active[] = $row;
            } else {
                $past[] = $row;
            }
        }
        $bySince = static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']);
        usort($active, $bySince);
        usort($past, $bySince);
        return ['active' => $active, 'past' => $past];
    }

    /** @return array{active: list<array<string, string>>, past: list<array<string, string>>} */
    public function medications(): array
    {
        $active = [];
        $past = [];
        foreach ($this->resources('medications') as $m) {
            $status = is_string($m['status'] ?? null) ? $m['status'] : 'unknown';
            if (in_array($status, ['entered-in-error', 'draft'], true)) {
                continue;
            }
            $dispense = is_array($m['dispenseRequest'] ?? null) ? $m['dispenseRequest'] : [];
            $row = [
                'name' => Format::concept($m['medicationCodeableConcept'] ?? null) ?: Format::reference($m['medicationReference'] ?? null) ?: 'Unnamed medicine',
                'dosage' => is_string($m['dosageInstruction'][0]['text'] ?? null) ? $m['dosageInstruction'][0]['text'] : '',
                'since' => Format::date($m['authoredOn'] ?? null),
                'prescriber' => Format::reference($m['requester'] ?? null),
                'refills' => isset($dispense['numberOfRepeatsAllowed']) && is_numeric($dispense['numberOfRepeatsAllowed']) ? (string)(int)$dispense['numberOfRepeatsAllowed'] : '',
                'kind' => ($m['intent'] ?? '') === 'order' ? 'Prescription' : 'On your list',
                'status' => $status,
                'sort' => Format::sortKey($m['authoredOn'] ?? ''),
            ];
            if (in_array($status, ['active', 'on-hold', 'unknown'], true)) {
                $active[] = $row;
            } else {
                $past[] = $row;
            }
        }
        usort($active, static fn(array $x, array $y): int => strcasecmp($x['name'], $y['name']));
        usort($past, static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']));
        return ['active' => $active, 'past' => $past];
    }

    /** @return list<array<string, string>> name, date, status, lot */
    public function immunizations(): array
    {
        $rows = [];
        foreach ($this->resources('immunizations') as $i) {
            if (($i['status'] ?? '') === 'entered-in-error') {
                continue;
            }
            $rows[] = [
                'name' => Format::concept($i['vaccineCode'] ?? null) ?: 'Vaccine',
                'date' => Format::date($i['occurrenceDateTime'] ?? $i['occurrenceString'] ?? null),
                'status' => ($i['status'] ?? '') === 'not-done' ? 'not given' : '',
                'lot' => is_string($i['lotNumber'] ?? null) ? $i['lotNumber'] : '',
                'sort' => Format::sortKey($i['occurrenceDateTime'] ?? ''),
            ];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']));
        return $rows;
    }

    /**
     * Vital signs, one row per kind: the latest reading and its date, and the history oldest
     * first (blood pressure keeps systolic and diastolic together).
     *
     * @return list<array{label: string, latest: string, date: string, history: list<array{date: string, value: string, number: ?float}>, sort: string}>
     */
    public function vitals(): array
    {
        $groups = [];
        foreach ($this->resources('vitals') as $o) {
            if (in_array($o['status'] ?? 'final', ['entered-in-error', 'cancelled'], true)) {
                continue;
            }
            $code = Format::code($o['code'] ?? null, self::LOINC) ?: Format::code($o['code'] ?? null);
            if ($code === '85353-1') {
                continue; // the panel itself; its members come separately
            }
            $label = self::VITALS[$code] ?? (Format::concept($o['code'] ?? null) ?: 'Reading');
            $when = Format::sortKey($o['effectiveDateTime'] ?? $o['effectivePeriod']['start'] ?? $o['issued'] ?? '');
            if ($code === '85354-9') {
                [$value, $number] = self::bloodPressure($o);
            } else {
                $value = Format::value($o);
                $number = Format::numeric($o);
            }
            if ($value === '') {
                continue;
            }
            $groups[$label][] = ['date' => $when, 'value' => $value, 'number' => $number];
        }
        $order = array_flip(array_values(array_unique(self::VITALS)));
        $rows = [];
        foreach ($groups as $label => $history) {
            usort($history, static fn(array $x, array $y): int => strcmp($x['date'], $y['date']));
            $latest = end($history);
            $rows[] = ['label' => $label, 'latest' => $latest['value'], 'date' => Format::date($latest['date']), 'history' => $history,
                'sort' => sprintf('%03d', $order[$label] ?? 999) . $label];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($x['sort'], $y['sort']));
        return $rows;
    }

    /** @return array{string, ?float} "128/82 mmHg" and the systolic, for the trend */
    private static function bloodPressure(array $o): array
    {
        $parts = [];
        foreach (is_array($o['component'] ?? null) ? $o['component'] : [] as $component) {
            $parts[Format::code($component['code'] ?? null, self::LOINC)] = $component;
        }
        $systolic = isset($parts['8480-6']) ? Format::numeric($parts['8480-6']) : null;
        $diastolic = isset($parts['8462-4']) ? Format::numeric($parts['8462-4']) : null;
        if ($systolic === null && $diastolic === null) {
            return [Format::value($o), Format::numeric($o)];
        }
        return [Format::number($systolic ?? '') . '/' . Format::number($diastolic ?? '') . ' mmHg', $systolic];
    }

    /**
     * Lab results, one row per test: the latest result, its flag and range, and the history
     * oldest first. Flagged tests come first.
     *
     * @return list<array<string, mixed>>
     */
    public function labs(): array
    {
        $groups = [];
        foreach ($this->resources('labs') as $o) {
            if (in_array($o['status'] ?? 'final', ['entered-in-error', 'cancelled'], true)) {
                continue;
            }
            $name = Format::concept($o['code'] ?? null) ?: 'Test';
            $key = (Format::code($o['code'] ?? null, self::LOINC) ?: strtolower($name));
            $value = Format::value($o);
            if ($value === '' && is_array($o['component'] ?? null)) {
                $value = implode('; ', array_filter(array_map(
                    static fn(array $c): string => trim(Format::concept($c['code'] ?? null) . ' ' . Format::value($c)),
                    $o['component']
                )));
            }
            $low = $o['referenceRange'][0]['low']['value'] ?? null;
            $high = $o['referenceRange'][0]['high']['value'] ?? null;
            $groups[$key]['name'] = $name;
            $groups[$key]['history'][] = [
                'date' => Format::sortKey($o['effectiveDateTime'] ?? $o['issued'] ?? ''),
                'value' => $value !== '' ? $value : 'No value',
                'number' => Format::numeric($o),
                'flag' => Format::flag($o),
                'range' => Format::range($o),
                'band' => is_numeric($low) && is_numeric($high) ? [(float)$low, (float)$high] : null,
                'note' => is_string($o['note'][0]['text'] ?? null) ? $o['note'][0]['text'] : '',
            ];
        }
        $rows = [];
        foreach ($groups as $key => $group) {
            $history = $group['history'];
            usort($history, static fn(array $x, array $y): int => strcmp($x['date'], $y['date']));
            $latest = end($history);
            $rows[] = ['key' => (string)$key, 'name' => $group['name'], 'latest' => $latest, 'date' => Format::date($latest['date']), 'history' => $history];
        }
        usort($rows, static fn(array $x, array $y): int => (($y['latest']['flag'] !== '') <=> ($x['latest']['flag'] !== '')) ?: strcmp($y['latest']['date'], $x['latest']['date']));
        return $rows;
    }

    /** @return list<array<string, string>> name, date, status, conclusion, results */
    public function reports(): array
    {
        $rows = [];
        foreach ($this->resources('reports') as $r) {
            if (in_array($r['status'] ?? 'final', ['entered-in-error', 'cancelled'], true)) {
                continue;
            }
            $rows[] = [
                'name' => Format::concept($r['code'] ?? null) ?: 'Report',
                'date' => Format::date($r['effectiveDateTime'] ?? $r['issued'] ?? null),
                'status' => in_array($r['status'] ?? 'final', ['final', 'amended', 'corrected', 'appended'], true) ? '' : (string)($r['status'] ?? ''),
                'conclusion' => is_string($r['conclusion'] ?? null) ? $r['conclusion'] : '',
                'category' => Format::concept($r['category'][0] ?? null),
                'results' => is_array($r['result'] ?? null) ? (string)count($r['result']) : '0',
                'sort' => Format::sortKey($r['effectiveDateTime'] ?? $r['issued'] ?? ''),
            ];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']));
        return $rows;
    }

    /** @return list<array<string, string>> name, date */
    public function procedures(): array
    {
        $rows = [];
        foreach ($this->resources('procedures') as $p) {
            if (in_array($p['status'] ?? 'completed', ['entered-in-error', 'not-done'], true)) {
                continue;
            }
            $when = $p['performedDateTime'] ?? $p['performedPeriod']['start'] ?? null;
            $rows[] = ['name' => Format::concept($p['code'] ?? null) ?: 'Procedure', 'date' => Format::date($when), 'sort' => Format::sortKey($when ?? '')];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']));
        return $rows;
    }

    /** @return list<array<string, string>> visits, newest first: date, type, reason, with, where, id */
    public function encounters(): array
    {
        $rows = [];
        foreach ($this->resources('encounters') as $e) {
            if (in_array($e['status'] ?? 'finished', ['entered-in-error', 'cancelled'], true)) {
                continue;
            }
            $with = [];
            foreach (is_array($e['participant'] ?? null) ? $e['participant'] : [] as $participant) {
                $name = Format::reference($participant['individual'] ?? null);
                if ($name !== '') {
                    $with[] = $name;
                }
            }
            $start = $e['period']['start'] ?? null;
            $rows[] = [
                'id' => (string)($e['id'] ?? ''),
                'date' => Format::date($start),
                'type' => Format::concept($e['type'][0] ?? null) ?: Format::concept($e['class'] ?? null) ?: 'Visit',
                'reason' => Format::concept($e['reasonCode'][0] ?? null),
                'with' => implode(', ', array_unique($with)),
                'where' => Format::reference($e['location'][0]['location'] ?? null) ?: Format::reference($e['serviceProvider'] ?? null),
                'sort' => Format::sortKey($start ?? ''),
            ];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']));
        return $rows;
    }

    /** @return list<array{name: string, role: string}> */
    public function careTeam(): array
    {
        $members = [];
        foreach ($this->resources('careteams') as $team) {
            if (in_array($team['status'] ?? 'active', ['inactive', 'entered-in-error'], true)) {
                continue;
            }
            foreach (is_array($team['participant'] ?? null) ? $team['participant'] : [] as $participant) {
                $name = Format::reference($participant['member'] ?? null);
                if ($name !== '') {
                    $members[$name] = ['name' => $name, 'role' => Format::concept($participant['role'][0] ?? null)];
                }
            }
        }
        return array_values($members);
    }

    /** @return list<array<string, string>> goal, status, due */
    public function goals(): array
    {
        $rows = [];
        foreach ($this->resources('goals') as $g) {
            if (in_array($g['lifecycleStatus'] ?? 'active', ['cancelled', 'entered-in-error', 'rejected'], true)) {
                continue;
            }
            $rows[] = [
                'goal' => Format::concept($g['description'] ?? null) ?: 'Goal',
                'status' => ucfirst(str_replace('-', ' ', (string)($g['achievementStatus']['coding'][0]['code'] ?? $g['lifecycleStatus'] ?? ''))),
                'due' => Format::date($g['target'][0]['dueDate'] ?? null),
            ];
        }
        return $rows;
    }

    /** @return list<array<string, string>> title, detail, period */
    public function carePlans(): array
    {
        $rows = [];
        foreach ($this->resources('careplans') as $c) {
            if (in_array($c['status'] ?? 'active', ['revoked', 'entered-in-error', 'draft'], true)) {
                continue;
            }
            $detail = is_string($c['description'] ?? null) ? $c['description'] : (is_string($c['text']['div'] ?? null) ? trim(html_entity_decode(strip_tags($c['text']['div']))) : '');
            $rows[] = [
                'title' => (is_string($c['title'] ?? null) ? $c['title'] : '') ?: Format::concept($c['category'][0] ?? null) ?: 'Care plan',
                'detail' => mb_substr($detail, 0, 600),
                'period' => Format::date($c['period']['start'] ?? null),
            ];
        }
        return $rows;
    }

    /** @return list<array<string, string>> plan, member, since, until */
    public function coverage(): array
    {
        $rows = [];
        foreach ($this->resources('coverage') as $c) {
            if (($c['status'] ?? 'active') !== 'active') {
                continue;
            }
            $plan = '';
            foreach (is_array($c['class'] ?? null) ? $c['class'] : [] as $class) {
                if (is_string($class['name'] ?? null)) {
                    $plan = $class['name'];
                }
            }
            $rows[] = [
                'payer' => Format::reference($c['payor'][0] ?? null) ?: 'Insurance',
                'plan' => $plan,
                'member' => is_string($c['subscriberId'] ?? null) ? $c['subscriberId'] : '',
                'kind' => Format::concept($c['type'] ?? null),
                'since' => Format::date($c['period']['start'] ?? null),
            ];
        }
        return $rows;
    }

    /** @return list<array<string, string>> name, udi */
    public function devices(): array
    {
        $rows = [];
        foreach ($this->resources('devices') as $d) {
            if (in_array($d['status'] ?? 'active', ['inactive', 'entered-in-error'], true)) {
                continue;
            }
            $name = Format::concept($d['type'] ?? null) ?: (is_string($d['deviceName'][0]['name'] ?? null) ? $d['deviceName'][0]['name'] : 'Device');
            $rows[] = ['name' => $name, 'udi' => is_string($d['udiCarrier'][0]['deviceIdentifier'] ?? null) ? $d['udiCarrier'][0]['deviceIdentifier'] : ''];
        }
        return $rows;
    }

    /** @return list<array<string, string>> upcoming visits, soonest first */
    public function appointments(?int $now = null): array
    {
        $now ??= time();
        $rows = [];
        foreach ($this->resources('appointments') as $a) {
            $start = is_string($a['start'] ?? null) ? $a['start'] : '';
            if ($start === '' || strtotime($start) < $now - 3600 || in_array($a['status'] ?? 'booked', ['cancelled', 'noshow', 'entered-in-error', 'fulfilled'], true)) {
                continue;
            }
            $with = [];
            foreach (is_array($a['participant'] ?? null) ? $a['participant'] : [] as $participant) {
                $name = Format::reference($participant['actor'] ?? null);
                if ($name !== '' && !str_starts_with((string)($participant['actor']['reference'] ?? ''), 'Patient/')) {
                    $with[] = $name;
                }
            }
            $rows[] = [
                'when' => date('D, M j, Y g:i A', (int)strtotime($start)),
                'what' => (is_string($a['description'] ?? null) ? $a['description'] : '') ?: Format::concept($a['serviceType'][0] ?? null) ?: Format::concept($a['appointmentType'] ?? null) ?: 'Appointment',
                'with' => implode(', ', $with),
                'sort' => $start,
            ];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($x['sort'], $y['sort']));
        return $rows;
    }

    /** @return list<array<string, string>> smoking status and other social history */
    public function social(): array
    {
        $rows = [];
        foreach ($this->resources('social') as $o) {
            $value = Format::value($o);
            if ($value !== '' && !in_array($o['status'] ?? 'final', ['entered-in-error', 'cancelled'], true)) {
                $rows[Format::concept($o['code'] ?? null) ?: 'Social history'] = [
                    'name' => Format::concept($o['code'] ?? null) ?: 'Social history',
                    'value' => $value,
                    'date' => Format::date($o['effectiveDateTime'] ?? $o['issued'] ?? null),
                ];
            }
        }
        return array_values($rows);
    }

    /**
     * Clinical notes and documents, newest first.
     *
     * @return list<array<string, string>> id, title, date, author, type (content type), encounter
     */
    public function documents(): array
    {
        $rows = [];
        foreach ($this->resources('documents') as $d) {
            if (in_array($d['status'] ?? 'current', ['entered-in-error'], true) || !is_string($d['id'] ?? null)) {
                continue;
            }
            $attachment = is_array($d['content'][0]['attachment'] ?? null) ? $d['content'][0]['attachment'] : [];
            $when = $d['date'] ?? $d['context']['period']['start'] ?? null;
            $rows[] = [
                'id' => $d['id'],
                'title' => (is_string($attachment['title'] ?? null) ? $attachment['title'] : '') ?: Format::concept($d['type'] ?? null) ?: 'Document',
                'kind' => Format::concept($d['type'] ?? null),
                'date' => Format::date($when),
                'author' => Format::reference($d['author'][0] ?? null),
                'type' => is_string($attachment['contentType'] ?? null) ? $attachment['contentType'] : '',
                'encounter' => preg_match('~Encounter/([^/]+)$~', (string)($d['context']['encounter'][0]['reference'] ?? ''), $m) === 1 ? $m[1] : '',
                'sort' => Format::sortKey($when ?? ''),
            ];
        }
        usort($rows, static fn(array $x, array $y): int => strcmp($y['sort'], $x['sort']));
        return $rows;
    }

    /** The DocumentReference with this id, if it was read for this patient. */
    public function document(string $id): ?array
    {
        foreach ($this->resources('documents') as $d) {
            if (($d['id'] ?? null) === $id) {
                return $d;
            }
        }
        return null;
    }
}
