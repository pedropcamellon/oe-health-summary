<?php

/**
 * A stand-in for OpenEMR's SMART and FHIR endpoints for tests/e2e.php: discovery, registration
 * and its RFC 7592 read (403 until "enabled"), authorize (checks launch, aud, PKCE), token, and a
 * patient record across every resource type the summary reads, with a paged search and documents.
 *
 *   php -S 127.0.0.1:18391 tests/mock-ehr.php     (state in MOCK_STATE_FILE)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$stateFile = (string)getenv('MOCK_STATE_FILE');
$state = is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
$state += ['clients' => [], 'codes' => [], 'tokens' => [], 'log' => [], 'enabled' => false];
$save = static function () use (&$state, $stateFile): void {
    file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_SLASHES));
};
$json = static function (int $status, array $body) use ($save): never {
    $save();
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};
$b64u = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
$base = 'http://' . $_SERVER['HTTP_HOST'];
$fhir = $base . '/fhir';
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$state['log'][] = $method . ' ' . $_SERVER['REQUEST_URI'];

$scopes = ['openid', 'fhirUser', 'launch', 'launch/patient', 'patient/Patient.rs', 'patient/AllergyIntolerance.rs', 'patient/Condition.rs',
    'patient/MedicationRequest.rs', 'patient/Immunization.rs', 'patient/Observation.rs', 'patient/DiagnosticReport.rs', 'patient/Procedure.rs',
    'patient/Encounter.rs', 'patient/CareTeam.rs', 'patient/Goal.rs', 'patient/CarePlan.rs', 'patient/Coverage.rs', 'patient/DocumentReference.rs',
    'patient/Binary.read', 'patient/Appointment.read'];

switch (true) {
    case $path === '/fhir/.well-known/smart-configuration':
        $json(200, ['authorization_endpoint' => $base . '/oauth/authorize', 'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/registration', 'scopes_supported' => $scopes, 'code_challenge_methods_supported' => ['S256']]);

    case $path === '/test/enable':
        $state['enabled'] = true;
        $json(200, ['ok' => true]);

    case $path === '/oauth/registration' && $method === 'POST':
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $id = 'client-' . count($state['clients']);
        $state['clients'][$id] = ['secret' => 'secret-' . $id, 'redirect_uris' => $body['redirect_uris'] ?? [], 'body' => $body, 'regtoken' => 'rt-' . $id . '-0'];
        $json(201, ['client_id' => $id, 'client_secret' => 'secret-' . $id, 'registration_access_token' => 'rt-' . $id . '-0',
            'registration_client_uri' => $base . '/oauth/client/' . $id]);

    case preg_match('~^/oauth/client/([\w-]+)$~', $path, $m) === 1:
        $client = $state['clients'][$m[1]] ?? null;
        if ($client === null || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . $client['regtoken'] || !$state['enabled']) {
            $json(403, ['error' => 'invalid_client']);
        }
        // Like OpenEMR: each read rotates the registration token.
        $next = preg_replace_callback('/-(\d+)$/', static fn($n) => '-' . ((int)$n[1] + 1), $client['regtoken']);
        $state['clients'][$m[1]]['regtoken'] = $next;
        $json(200, ['client_id' => $m[1], 'registration_access_token' => $next]);

    case $path === '/oauth/authorize':
        $client = $state['clients'][$_GET['client_id'] ?? ''] ?? null;
        if ($client === null || !in_array($_GET['redirect_uri'] ?? '', $client['redirect_uris'], true)) {
            $json(400, ['error' => 'invalid_client']);
        }
        if (($_GET['aud'] ?? '') !== $fhir || ($_GET['code_challenge_method'] ?? '') !== 'S256') {
            $json(400, ['error' => 'invalid_request', 'error_description' => 'bad aud or PKCE']);
        }
        $code = bin2hex(random_bytes(8));
        $state['codes'][$code] = ['client_id' => $_GET['client_id'], 'challenge' => $_GET['code_challenge'], 'scope' => $_GET['scope'] ?? '',
            'redirect_uri' => $_GET['redirect_uri']];
        $save();
        header('Location: ' . $_GET['redirect_uri'] . '?' . http_build_query(['code' => $code, 'state' => $_GET['state'] ?? '']));
        exit;

    case $path === '/oauth/token' && $method === 'POST':
        $grant = $state['codes'][$_POST['code'] ?? ''] ?? null;
        unset($state['codes'][$_POST['code'] ?? '']);
        $client = $grant !== null ? ($state['clients'][$grant['client_id']] ?? null) : null;
        if ($grant === null || $client === null || ($_POST['client_secret'] ?? '') !== $client['secret']
            || $b64u(hash('sha256', (string)($_POST['code_verifier'] ?? ''), true)) !== $grant['challenge']) {
            $json(400, ['error' => 'invalid_grant']);
        }
        $access = bin2hex(random_bytes(12));
        // Coverage is not granted, to show a refused section.
        $granted = trim(str_replace('patient/Coverage.rs', '', $grant['scope']));
        $state['tokens'][$access] = $granted;
        $json(200, ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => $granted, 'patient' => 'p1']);
}

$token = substr((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), 7);
if (!isset($state['tokens'][$token]) || getenv('MOCK_EXPIRED') === '1') {
    $json(401, ['resourceType' => 'OperationOutcome', 'issue' => [['code' => 'login']]]);
}
$save();
$type = (string)(explode('/', ltrim(substr($path, 5), '/'))[0] ?? '');
if ($type !== '' && $type !== 'Binary' && !str_contains(' ' . $state['tokens'][$token] . ' ', " patient/{$type}.")) {
    $json(403, ['resourceType' => 'OperationOutcome', 'issue' => [['code' => 'forbidden']]]);
}
$bundle = static function (array $resources, ?string $next = null): array {
    return ['resourceType' => 'Bundle', 'type' => 'searchset', 'total' => count($resources),
        'link' => $next !== null ? [['relation' => 'next', 'url' => $next]] : [],
        'entry' => array_map(static fn(array $r): array => ['resource' => $r], $resources)];
};
$loinc = static fn(string $code, string $display = ''): array => ['coding' => [['system' => 'http://loinc.org', 'code' => $code, 'display' => $display]]];
$day = static fn(int $daysAgo): string => gmdate('Y-m-d\T10:00:00\Z', time() - $daysAgo * 86400);
$category = $_GET['category'] ?? '';

switch (true) {
    case $path === '/fhir/Patient':
        $json(200, $bundle([['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['given' => ['Ada'], 'family' => 'Lovelace']], 'birthDate' => '1980-12-10',
            'gender' => 'female', 'identifier' => [['type' => ['coding' => [['code' => 'MR']]], 'value' => 'MRN-1001']],
            'telecom' => [['system' => 'phone', 'value' => '555-0100'], ['system' => 'email', 'value' => 'ada@example.invalid']],
            'address' => [['line' => ['12 Analytical Way'], 'city' => 'London', 'state' => 'CA', 'postalCode' => '90001']],
            'communication' => [['language' => ['text' => 'English']]], 'generalPractitioner' => [['display' => 'Dr. Grace Hopper']]]]));
    case $path === '/fhir/AllergyIntolerance':
        $json(200, $bundle([
            ['resourceType' => 'AllergyIntolerance', 'id' => 'a1', 'code' => ['text' => 'Penicillin'], 'criticality' => 'high',
                'reaction' => [['manifestation' => [['text' => 'Hives']], 'severity' => 'moderate']]],
            ['resourceType' => 'AllergyIntolerance', 'id' => 'a2', 'code' => ['text' => 'Latex'], 'clinicalStatus' => ['coding' => [['code' => 'resolved']]]],
        ]));
    case $path === '/fhir/Condition':
        $json(200, $bundle([
            ['resourceType' => 'Condition', 'id' => 'c1', 'code' => ['text' => 'Essential hypertension'], 'onsetDateTime' => '2019-04-01'],
            ['resourceType' => 'Condition', 'id' => 'c2', 'code' => ['text' => 'Ankle sprain'], 'clinicalStatus' => ['coding' => [['code' => 'resolved']]], 'onsetDateTime' => '2023-06-01'],
        ]));
    case $path === '/fhir/MedicationRequest':
        $json(200, $bundle([
            ['resourceType' => 'MedicationRequest', 'id' => 'm1', 'status' => 'active', 'intent' => 'order', 'authoredOn' => '2026-08-02',
                'medicationCodeableConcept' => ['text' => 'Lisinopril 10 mg tablet'], 'dosageInstruction' => [['text' => 'One tablet daily']],
                'dispenseRequest' => ['numberOfRepeatsAllowed' => 2], 'requester' => ['display' => 'Dr. Grace Hopper']],
            ['resourceType' => 'MedicationRequest', 'id' => 'm2', 'status' => 'active', 'intent' => 'plan', 'medicationCodeableConcept' => ['text' => 'Vitamin D 1000 IU']],
            ['resourceType' => 'MedicationRequest', 'id' => 'm3', 'status' => 'completed', 'intent' => 'order', 'authoredOn' => '2025-01-05',
                'medicationCodeableConcept' => ['text' => 'Amoxicillin 500 mg']],
        ]));
    case $path === '/fhir/Immunization':
        $json(200, $bundle([['resourceType' => 'Immunization', 'id' => 'i1', 'status' => 'completed', 'vaccineCode' => ['text' => 'Influenza, seasonal'],
            'occurrenceDateTime' => '2025-10-01', 'lotNumber' => 'FLU123']]));
    case $path === '/fhir/Observation' && $category === 'vital-signs':
        $readings = [];
        foreach ([90 => [138, 88, 168], 30 => [130, 84, 165], 2 => [124, 80, 162]] as $ago => [$sys, $dia, $weight]) {
            $readings[] = ['resourceType' => 'Observation', 'id' => "bp{$ago}", 'status' => 'final', 'code' => $loinc('85354-9', 'Blood pressure'), 'effectiveDateTime' => $day($ago),
                'component' => [['code' => $loinc('8480-6'), 'valueQuantity' => ['value' => $sys, 'unit' => 'mmHg']], ['code' => $loinc('8462-4'), 'valueQuantity' => ['value' => $dia, 'unit' => 'mmHg']]]];
            $readings[] = ['resourceType' => 'Observation', 'id' => "wt{$ago}", 'status' => 'final', 'code' => $loinc('29463-7', 'Body weight'), 'effectiveDateTime' => $day($ago),
                'valueQuantity' => ['value' => $weight, 'unit' => 'lb']];
        }
        $json(200, $bundle($readings));
    case $path === '/fhir/Observation' && $category === 'laboratory':
        // Two pages, so the app has to follow the next link.
        if (($_GET['page'] ?? '1') === '1') {
            $json(200, $bundle([
                ['resourceType' => 'Observation', 'id' => 'g1', 'status' => 'final', 'code' => $loinc('2345-7', 'Glucose'), 'effectiveDateTime' => $day(60),
                    'valueQuantity' => ['value' => 92, 'unit' => 'mg/dL'], 'referenceRange' => [['low' => ['value' => 70, 'unit' => 'mg/dL'], 'high' => ['value' => 99, 'unit' => 'mg/dL']]]],
                ['resourceType' => 'Observation', 'id' => 'g2', 'status' => 'final', 'code' => $loinc('2345-7', 'Glucose'), 'effectiveDateTime' => $day(5),
                    'valueQuantity' => ['value' => 128, 'unit' => 'mg/dL'], 'interpretation' => [['coding' => [['code' => 'H']]]],
                    'referenceRange' => [['low' => ['value' => 70, 'unit' => 'mg/dL'], 'high' => ['value' => 99, 'unit' => 'mg/dL']]]],
            ], $fhir . '/Observation?patient=p1&category=laboratory&page=2'));
        }
        $json(200, $bundle([['resourceType' => 'Observation', 'id' => 'h1', 'status' => 'final', 'code' => $loinc('718-7', 'Hemoglobin'), 'effectiveDateTime' => $day(5),
            'valueQuantity' => ['value' => 13.9, 'unit' => 'g/dL'], 'referenceRange' => [['low' => ['value' => 12], 'high' => ['value' => 16]]]]]));
    case $path === '/fhir/Observation' && $category === 'social-history':
        $json(200, $bundle([['resourceType' => 'Observation', 'id' => 's1', 'status' => 'final', 'code' => $loinc('72166-2', 'Tobacco smoking status'),
            'effectiveDateTime' => $day(30), 'valueCodeableConcept' => ['text' => 'Never smoker']]]));
    case $path === '/fhir/DiagnosticReport':
        $json(200, $bundle([['resourceType' => 'DiagnosticReport', 'id' => 'r1', 'status' => 'final', 'code' => ['text' => 'Basic metabolic panel'],
            'effectiveDateTime' => $day(5), 'conclusion' => 'Glucose mildly high.', 'result' => [['reference' => 'Observation/g2']]]]));
    case $path === '/fhir/Procedure':
        $json(200, $bundle([['resourceType' => 'Procedure', 'id' => 'pr1', 'status' => 'completed', 'code' => ['text' => 'Colonoscopy'], 'performedDateTime' => '2024-05-02']]));
    case $path === '/fhir/Encounter':
        $json(200, $bundle([
            ['resourceType' => 'Encounter', 'id' => 'e1', 'status' => 'finished', 'type' => [['text' => 'Office visit']], 'reasonCode' => [['text' => 'Blood pressure check']],
                'period' => ['start' => $day(30)], 'participant' => [['individual' => ['display' => 'Dr. Grace Hopper']]], 'location' => [['location' => ['display' => 'Main Clinic']]]],
            ['resourceType' => 'Encounter', 'id' => 'e2', 'status' => 'finished', 'type' => [['text' => 'Annual exam']], 'period' => ['start' => $day(300)]],
        ]));
    case $path === '/fhir/CareTeam':
        $json(200, $bundle([['resourceType' => 'CareTeam', 'id' => 'ct1', 'status' => 'active', 'participant' => [
            ['member' => ['display' => 'Nurse Florence'], 'role' => [['text' => 'Nurse']]]]]]));
    case $path === '/fhir/Goal':
        $json(200, $bundle([['resourceType' => 'Goal', 'id' => 'go1', 'lifecycleStatus' => 'active', 'description' => ['text' => 'Blood pressure under 130/80'],
            'target' => [['dueDate' => '2027-01-01']]]]));
    case $path === '/fhir/CarePlan':
        $json(200, $bundle([['resourceType' => 'CarePlan', 'id' => 'cp1', 'status' => 'active', 'title' => 'Hypertension plan',
            'description' => 'Walk 30 minutes a day; low-salt diet.', 'period' => ['start' => '2026-01-01']]]));
    case $path === '/fhir/Device':
        $json(200, $bundle([]));
    case $path === '/fhir/DocumentReference':
        $json(200, $bundle([
            ['resourceType' => 'DocumentReference', 'id' => 'd1', 'status' => 'current', 'type' => ['text' => 'Progress note'], 'date' => $day(30),
                'author' => [['display' => 'Dr. Grace Hopper']], 'context' => ['encounter' => [['reference' => 'Encounter/e1']]],
                'content' => [['attachment' => ['contentType' => 'text/plain', 'title' => 'Visit note', 'url' => $fhir . '/Binary/b1']]]],
            ['resourceType' => 'DocumentReference', 'id' => 'd2', 'status' => 'current', 'type' => ['text' => 'Outside letter'], 'date' => $day(40),
                'content' => [['attachment' => ['contentType' => 'text/plain', 'title' => 'Elsewhere', 'url' => 'http://127.0.0.1:1/Binary/evil']]]],
            ['resourceType' => 'DocumentReference', 'id' => 'd3', 'status' => 'current', 'type' => ['text' => 'Summary'], 'date' => $day(50),
                'content' => [['attachment' => ['contentType' => 'text/html', 'title' => 'Discharge summary', 'url' => $fhir . '/Binary/b3']]]],
        ]));
    case $path === '/fhir/Binary/b1':
        $json(200, ['resourceType' => 'Binary', 'contentType' => 'text/plain', 'data' => base64_encode("BP improving.\nContinue lisinopril.")]);
    case $path === '/fhir/Binary/b3':
        $json(200, ['resourceType' => 'Binary', 'contentType' => 'text/html', 'data' => base64_encode('<h1>Discharge</h1><p>Rest <script>alert(1)</script>at home.</p>')]);
    case $path === '/fhir/Appointment':
        $json(200, $bundle([
            ['resourceType' => 'Appointment', 'id' => 'ap1', 'status' => 'booked', 'start' => gmdate('Y-m-d\T15:00:00\Z', time() + 86400 * 4), 'description' => 'Follow-up',
                'participant' => [['actor' => ['reference' => 'Practitioner/d1', 'display' => 'Dr. Grace Hopper']], ['actor' => ['reference' => 'Patient/p1', 'display' => 'Ada Lovelace']]]],
            ['resourceType' => 'Appointment', 'id' => 'ap0', 'status' => 'fulfilled', 'start' => $day(30)],
        ]));
}
$json(404, ['resourceType' => 'OperationOutcome', 'issue' => [['code' => 'not-found', 'diagnostics' => $path]]]);
