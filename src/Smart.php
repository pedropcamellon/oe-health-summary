<?php

/**
 * SMART App Launch 2.x: discovery, registration, PKCE, the authorize URL and the token exchange.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\HealthSummary;

use RuntimeException;

final class Smart
{
    /**
     * Read-only patient scopes for everything the summary shows. OpenEMR publishes most patient
     * reads as SMART v2 `.rs`; Appointment and Binary only as v1 `.read`. Registration keeps what
     * the server publishes, and a section whose scope is missing says so instead of failing.
     */
    public const READ_SCOPES = 'patient/Patient.rs patient/AllergyIntolerance.rs patient/Condition.rs patient/MedicationRequest.rs '
        . 'patient/Immunization.rs patient/Observation.rs patient/DiagnosticReport.rs patient/Procedure.rs patient/Encounter.rs '
        . 'patient/CareTeam.rs patient/Goal.rs patient/CarePlan.rs patient/Coverage.rs patient/Device.rs patient/DocumentReference.rs '
        . 'patient/Binary.read patient/Appointment.read';

    /** Registered: both launches. A portal launch asks for `launch`, a sign-in on the app's page for `launch/patient`. */
    public const REGISTER_SCOPES = 'openid fhirUser launch launch/patient ' . self::READ_SCOPES;

    public function __construct(private readonly Http $http)
    {
    }

    /** @return array<string, mixed> .well-known/smart-configuration */
    public function discover(string $issuer): array
    {
        $r = $this->http->request('GET', Config::normalizeIssuer($issuer) . '/.well-known/smart-configuration', ['Accept' => 'application/json']);
        $config = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($config) || !is_string($config['authorization_endpoint'] ?? null) || !is_string($config['token_endpoint'] ?? null)) {
            throw new RuntimeException("No SMART configuration at {$issuer} (HTTP {$r['status']}). Is this the FHIR base URL, and is the FHIR API on?");
        }
        return $config;
    }

    public static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function newVerifier(): string
    {
        return self::base64Url(random_bytes(48));
    }

    public static function challengeFor(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /**
     * The scopes to ask for at authorize: a portal launch (`launch`) or a sign-in on the app's
     * page (`launch/patient`), limited to what the client was registered with.
     */
    public static function requestScopes(string $registered, bool $portal): string
    {
        $wanted = array_merge(['openid', 'fhirUser', $portal ? 'launch' : 'launch/patient'], explode(' ', self::READ_SCOPES));
        $have = explode(' ', $registered);
        return implode(' ', array_values(array_filter($wanted, static fn(string $s): bool => in_array($s, $have, true))));
    }

    /** @param array<string, mixed> $configuration */
    public static function authorizeUrl(array $configuration, string $clientId, string $issuer, string $scope, string $state, string $verifier, ?string $launch): string
    {
        $endpoint = (string)$configuration['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => Config::redirectUri(),
            'scope' => $scope,
            'state' => $state,
            'aud' => $issuer,
            'launch' => $launch,
            'code_challenge' => self::challengeFor($verifier),
            'code_challenge_method' => 'S256',
        ], static fn($value) => $value !== null), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, mixed> $configuration
     * @param array<string, mixed> $server
     * @return array<string, mixed> the token response
     */
    public function exchangeCode(array $configuration, array $server, string $code, string $verifier): array
    {
        $r = $this->http->request('POST', (string)$configuration['token_endpoint'], [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query(array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => Config::redirectUri(),
            'client_id' => (string)$server['client_id'],
            'client_secret' => is_string($server['client_secret'] ?? null) ? $server['client_secret'] : null,
            'code_verifier' => $verifier,
        ], static fn($value) => $value !== null)));
        $token = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($token) || !is_string($token['access_token'] ?? null)) {
            $reason = is_array($token) ? (string)($token['error_description'] ?? $token['message'] ?? $token['error'] ?? '') : '';
            throw new RuntimeException("The sign-in could not be completed (HTTP {$r['status']})" . ($reason !== '' ? ": {$reason}" : '.'));
        }
        return $token;
    }

    /**
     * Registers this app with the server (RFC 7591), asking only for the scopes it publishes.
     *
     * @return array<string, mixed> the saved server record
     */
    public function register(string $issuer): array
    {
        $configuration = $this->discover($issuer);
        $offered = is_array($configuration['scopes_supported'] ?? null) ? $configuration['scopes_supported'] : null;
        $wanted = explode(' ', self::REGISTER_SCOPES);
        $scopes = $offered === null ? $wanted : array_values(array_filter($wanted, static fn(string $s): bool => in_array($s, $offered, true)));
        foreach (['patient/Patient.rs'] as $required) {
            if (!in_array($required, $scopes, true)) {
                throw new RuntimeException("The server doesn't publish {$required}. Turn on the FHIR API and the patient portal in OpenEMR (Admin > Config > Connectors).");
            }
        }
        if (!in_array('launch', $scopes, true) && !in_array('launch/patient', $scopes, true)) {
            throw new RuntimeException("The server publishes neither launch nor launch/patient, so patients couldn't open the app.");
        }
        $endpoint = is_string($configuration['registration_endpoint'] ?? null) && $configuration['registration_endpoint'] !== ''
            ? $configuration['registration_endpoint']
            // OpenEMR publishes registration in its OAuth2 discovery; it sits beside authorize.
            : (string)preg_replace('~/authorize/?$~', '/registration', (string)$configuration['authorization_endpoint']);
        $payload = [
            'application_type' => 'private',
            'client_name' => Config::APP_NAME,
            'contacts' => ['admin@example.org'],
            'redirect_uris' => [Config::redirectUri()],
            // OpenEMR stores initiate_login_uri as the SMART launch URI its portal opens.
            'initiate_login_uri' => Config::launchUri(),
            'launch_uris' => [Config::launchUri()],
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
            'scope' => implode(' ', $scopes),
        ];
        $r = $this->http->request('POST', $endpoint, ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $client = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300 || !is_array($client) || !is_string($client['client_id'] ?? null)) {
            $reason = is_array($client) ? (string)($client['error_description'] ?? $client['error'] ?? '') : substr(strip_tags($r['body']), 0, 300);
            throw new RuntimeException("Registration was refused (HTTP {$r['status']})" . ($reason !== '' ? ": {$reason}" : '.'));
        }
        return array_filter([
            'client_id' => $client['client_id'],
            'client_secret' => $client['client_secret'] ?? null,
            'scope' => implode(' ', $scopes),
            'not_published' => array_values(array_diff($wanted, $scopes)),
            'registration_client_uri' => $client['registration_client_uri'] ?? null,
            'registration_access_token' => $client['registration_access_token'] ?? null,
            'redirect_uri' => Config::redirectUri(),
            'registered' => gmdate('c'),
            'aliases' => [],
        ], static fn($value) => $value !== null);
    }

    /**
     * Asks the server whether the client is still registered and enabled (RFC 7592 read). OpenEMR
     * answers a disabled client like an unknown one, and rotates the registration token on each
     * read, so the new token is returned for saving.
     *
     * @param array<string, mixed> $server
     * @return array{state: string, detail: string, token: ?string}
     */
    public function check(array $server): array
    {
        if (!is_string($server['registration_client_uri'] ?? null) || !is_string($server['registration_access_token'] ?? null)) {
            return ['state' => 'unknown', 'detail' => 'This registration cannot be read back.', 'token' => null];
        }
        try {
            $r = $this->http->request('GET', $server['registration_client_uri'], [
                'Authorization' => 'Bearer ' . $server['registration_access_token'],
                'Accept' => 'application/json',
            ]);
        } catch (\Throwable $exception) {
            return ['state' => 'unreachable', 'detail' => $exception->getMessage(), 'token' => null];
        }
        $read = json_decode($r['body'], true);
        if ($r['status'] === 200 && is_array($read) && ($read['client_id'] ?? null) === $server['client_id']) {
            return ['state' => 'ok', 'detail' => 'Registered and enabled.', 'token' => is_string($read['registration_access_token'] ?? null) ? $read['registration_access_token'] : null];
        }
        return ['state' => 'disabled', 'detail' => "OpenEMR doesn't offer this client (HTTP {$r['status']}): it is not enabled yet, or was removed.", 'token' => null];
    }
}
