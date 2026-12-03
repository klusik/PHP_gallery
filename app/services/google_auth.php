<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/google_auth.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides Google OpenID Connect helpers for optional admin login.
 *
 * Responsibilities:
 *   - Build Google authorization URLs for login and account linking
 *   - Exchange authorization codes for ID tokens
 *   - Verify Google ID tokens without adding Composer dependencies
 *   - Store only stable Google account identity metadata, never access tokens
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-05-31
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use function Gallery\Core\absolute_public_url;
use function Gallery\Core\cms_config;
use function Gallery\Core\now_sql;
use function Gallery\Core\url_for;
use function Gallery\Models\google_auth_model_disconnect_account;
use function Gallery\Models\google_auth_model_link_account;
use function Gallery\Models\google_auth_model_linked_account;
use function Gallery\Models\google_auth_model_touch_login;
use function Gallery\Models\google_auth_model_user_by_subject;

require_once dirname(__DIR__) . '/policy_constants.php';
use const Gallery\Core\CMS_GOOGLE_AUTH_ENDPOINT;
use const Gallery\Core\CMS_GOOGLE_TOKEN_ENDPOINT;
use const Gallery\Core\CMS_GOOGLE_JWKS_ENDPOINT;
use const Gallery\Core\GOOGLE_AUTH_STATE_TTL_SECONDS;
use const Gallery\Core\GOOGLE_AUTH_STATE_RANDOM_BYTES;

/**
 * Return Google login configuration merged with safe defaults.
 *
 * @return array{enabled:bool,client_id:string,client_secret:string,redirect_uri:string,prompt:string} Normalized Google login configuration with safe defaults.
 */
function google_auth_config(): array
{
    // $config stores the installed configuration array.
    $config = cms_config();
    // $google stores optional Google sign-in settings from config.php.
    $google = is_array($config['google_login'] ?? null)
        ? $config['google_login']
        : [];
    // $redirectUri stores the configured callback URL or the automatic front-controller URL.
    $redirectUri = trim((string) ($google['redirect_uri'] ?? ''));
    if ($redirectUri === '') {
        $redirectUri = absolute_public_url(url_for('admin_google_callback'));
    }

    return [
        'enabled' => array_key_exists('enabled', $google)
            ? (bool) $google['enabled']
            : false,
        'client_id' => trim((string) ($google['client_id'] ?? '')),
        'client_secret' => (string) ($google['client_secret'] ?? ''),
        'redirect_uri' => $redirectUri,
        'prompt' => trim((string) ($google['prompt'] ?? 'select_account')),
    ];
}

/**
 * Return true when Google login has configuration and database support.
 *
 * @return bool True when the condition matches.
 */
function google_auth_ready(): bool
{
    // $config stores normalized Google auth settings.
    $config = google_auth_config();
    return (
        google_auth_configuration_ready($config)
            && schema_inspection_is_available(google_auth_schema_status())
    );
}

/**
 * Return true when Google login has complete non-secret configuration.
 *
 * @param ?array $config Optional preloaded Google configuration.
 * @return bool True when Google OAuth is configured.
 */
function google_auth_configuration_ready(?array $config = null): bool
{
    $config ??= google_auth_config();
    return (
        (bool) ($config['enabled'] ?? false)
            && trim((string) ($config['client_id'] ?? '')) !== ''
            && (string) ($config['client_secret'] ?? '') !== ''
    );
}

/**
 * Return structured schema status for external Google identity links.
 *
 * @return array{state:string,feature:string,requirements:list<array{state:string,object_type:string,table:string,object:string,error_code:string,diagnostic:string}>} Three-state linked-identity table capability.
 */
function google_auth_schema_status(): array
{
    return schema_inspection_feature('auth_external_identity', [
        schema_inspection_table('user_google_accounts'),
    ]);
}

/**
 * Return true when the Google account link table is verified available.
 *
 * This compatibility wrapper is retained for audited UI callers. Security
 * decisions that distinguish missing from unknown use google_auth_schema_status().
 *
 * @return bool True when the condition matches.
 */
function google_auth_schema_ready(): bool
{
    return schema_inspection_is_available(google_auth_schema_status());
}

/**
 * Apply external-identity schema policy before a security-sensitive operation.
 *
 * @param string $operation Fixed operation identifier for bounded diagnostics.
 * @param bool $missingAllowed Whether confirmed pre-migration absence may degrade safely.
 * @return bool True when identity-link storage is available.
 */
function google_auth_schema_operation_available(
    string $operation,
    bool $missingAllowed = false,
): bool {
    $status = google_auth_schema_status();
    if (schema_inspection_is_unknown($status)) {
        auth_log_schema_unavailable('auth_external_identity', $operation);
        throw new AuthenticationSchemaUnavailableException(
            'auth_external_identity',
        );
    }
    if (schema_inspection_is_missing($status)) {
        if ($missingAllowed) {
            return false;
        }
        throw new RuntimeException(
            'Google login migration has not been applied.',
        );
    }
    return true;
}

/**
 * Prepare a Google authorization URL and add state to the caller-owned OAuth map.
 *
 * @param string $mode Link mode or login fallback; the controller must authorize linking first.
 * @param string $returnTarget Local return target already normalized by the HTTP controller.
 * @param array<string,array<string,mixed>> $states Only this caller's OAuth states, pruned and extended by reference.
 * @param ?int $userId Current Admin identity supplied by the controller, or null for an anonymous login.
 * @return string Provider authorization URL; no credential, session ID or client secret is included.
 */
function google_auth_authorization_url(
    string $mode,
    string $returnTarget,
    array &$states,
    ?int $userId,
): string {
    // $config stores normalized Google auth settings.
    $config = google_auth_config();
    // $state stores the CSRF value returned by Google.
    $state = bin2hex(random_bytes(GOOGLE_AUTH_STATE_RANDOM_BYTES));
    // $states contains only pending OAuth entries supplied by the HTTP owner.

    foreach ($states as $key => $entry) {
        if (
            !is_array($entry)
            || (time() - (int) ($entry['created_at'] ?? 0))
                > GOOGLE_AUTH_STATE_TTL_SECONDS
        ) {
            unset($states[$key]);
        }
    }

    $states[$state] = [
        'mode' => $mode === 'link' ? 'link' : 'login',
        'return' => $returnTarget,
        'user_id' => $userId,
        'created_at' => time(),
    ];

    // $query stores the Google authorization request parameters.
    $query = [
        'client_id' => $config['client_id'],
        'redirect_uri' => $config['redirect_uri'],
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'access_type' => 'online',
    ];
    if ($config['prompt'] !== '') {
        $query['prompt'] = $config['prompt'];
    }

    return CMS_GOOGLE_AUTH_ENDPOINT . '?' . http_build_query($query);
}

/**
 * Consume and validate one stored Google OAuth state value.
 *
 * @param string $state Provider-returned opaque challenge; exact map lookup prevents substitution.
 * @param array<string,array<string,mixed>> $states Caller-owned OAuth entries; the selected entry is consumed before expiry validation.
 * @return array{mode:string,return:string,user_id:?int,created_at:int}|null Original intent, or null when absent/expired. Timestamp is Unix seconds.
 */
function google_auth_consume_state(string $state, array &$states): ?array
{
    // State storage belongs to the caller; only this selected challenge is consumed.
    if ($state === '' || empty($states[$state]) || !is_array($states[$state])) {
        return null;
    }

    // $entry stores the pending state metadata.
    $entry = $states[$state];
    unset($states[$state]);

    if (
        (time() - (int) ($entry['created_at'] ?? 0))
        > GOOGLE_AUTH_STATE_TTL_SECONDS
    ) {
        return null;
    }

    return $entry;
}

/**
 * Send an HTTPS form POST and decode the returned JSON document.
 *
 * @param string $url URL used by this workflow.
 * @param array<string,string> $fields Form fields sent to Google's token endpoint.
 * @return array{access_token?:string,expires_in?:int,token_type?:string,scope?:string,id_token?:string,error?:string,error_description?:string} Decoded token response; throws RuntimeException for transport, HTTP, or JSON failures.
 */
function google_auth_http_post_json(string $url, array $fields): array
{
    // $body stores the form-encoded request body.
    $body = http_build_query($fields);
    // $headers stores the HTTP request headers.
    $headers = ['Content-Type: application/x-www-form-urlencoded'];

    if (function_exists('curl_init')) {
        // $ch stores the cURL handle for hosts where cURL is enabled.
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        // $raw stores the HTTP response body.
        $raw = curl_exec($ch);
        // $error stores the cURL error when the request fails before an HTTP response.
        $error = curl_error($ch);
        // $status stores the HTTP status code.
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            throw new RuntimeException(
                'Google token request failed: '
                    . ($error !== '' ? $error : 'HTTP ' . $status),
            );
        }
    } else {
        // $context stores the stream wrapper request options.
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => 20,
            ],
        ]);
        // $raw stores the HTTP response body.
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new RuntimeException('Google token request failed.');
        }
    }

    // $json stores the decoded JSON response.
    $json = json_decode((string) $raw, true);
    if (!is_array($json)) {
        throw new RuntimeException('Google returned an invalid JSON response.');
    }
    return $json;
}

/**
 * Send an HTTPS GET and decode the returned JSON document.
 *
 * @param string $url URL used by this workflow.
 * @return array{keys?:list<array{kid?:string,kty:string,n:string,e:string,alg?:string,use?:string}>} Decoded Google signing-key set; throws RuntimeException for transport, HTTP, or JSON failures.
 */
function google_auth_http_get_json(string $url): array
{
    if (function_exists('curl_init')) {
        // $ch stores the cURL handle for hosts where cURL is enabled.
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        // $raw stores the HTTP response body.
        $raw = curl_exec($ch);
        // $error stores the cURL error when the request fails before an HTTP response.
        $error = curl_error($ch);
        // $status stores the HTTP status code.
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            throw new RuntimeException(
                'Google metadata request failed: '
                    . ($error !== '' ? $error : 'HTTP ' . $status),
            );
        }
    } else {
        // $context stores the stream wrapper request options.
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 20,
        ]]);
        // $raw stores the HTTP response body.
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new RuntimeException('Google metadata request failed.');
        }
    }

    // $json stores the decoded JSON response.
    $json = json_decode((string) $raw, true);
    if (!is_array($json)) {
        throw new RuntimeException('Google returned invalid metadata JSON.');
    }
    return $json;
}

/**
 * Decode one base64url string.
 *
 * @param string $value Value to process.
 * @return string Text result for the caller.
 */
function google_auth_base64url_decode(string $value): string
{
    // $padded stores the value padded to a base64 length.
    $padded = strtr($value, '-_', '+/');
    $padded .= str_repeat('=', (4 - (strlen($padded) % 4)) % 4);
    // $decoded stores the decoded binary data.
    $decoded = base64_decode($padded, true);
    if ($decoded === false) {
        throw new RuntimeException('Invalid base64url value.');
    }
    return $decoded;
}

/**
 * Encode an ASN.1 DER length field.
 *
 * @param int $length Length value.
 * @return string Text result for the caller.
 */
function google_auth_asn1_length(int $length): string
{
    if ($length < 128) {
        return chr($length);
    }

    // $bytes stores the big-endian length bytes.
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xff) . $bytes;
        $length >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

/**
 * Encode one ASN.1 DER tag with content.
 *
 * @param int $tag Tag value.
 * @param string $content Content value.
 * @return string Text result for the caller.
 */
function google_auth_asn1_tag(int $tag, string $content): string
{
    return chr($tag) . google_auth_asn1_length(strlen($content)) . $content;
}

/**
 * Encode a positive ASN.1 integer.
 *
 * @param string $integer Integer value.
 * @return string Text result for the caller.
 */
function google_auth_asn1_integer(string $integer): string
{
    $integer = ltrim($integer, "\x00");
    if ($integer === '') {
        $integer = "\x00";
    }
    if ((ord($integer[0]) & 0x80) !== 0) {
        $integer = "\x00" . $integer;
    }
    return google_auth_asn1_tag(0x02, $integer);
}

/**
 * Encode an ASN.1 object identifier.
 *
 * @param string $oid Oid value.
 * @return string Text result for the caller.
 */
function google_auth_asn1_oid(string $oid): string
{
    // $parts stores dotted OID integers.
    $parts = array_map('intval', explode('.', $oid));
    if (count($parts) < 2) {
        throw new RuntimeException('Invalid object identifier.');
    }

    // $encoded stores the binary DER OID body.
    $encoded = chr(($parts[0] * 40) + $parts[1]);
    for ($i = 2; $i < count($parts); $i++) {
        // $value stores one OID segment.
        $value = $parts[$i];
        // $segment stores base-128 bytes for the segment.
        $segment = chr($value & 0x7f);
        $value >>= 7;
        while ($value > 0) {
            $segment = chr(0x80 | ($value & 0x7f)) . $segment;
            $value >>= 7;
        }
        $encoded .= $segment;
    }

    return google_auth_asn1_tag(0x06, $encoded);
}

/**
 * Convert an RSA JWK public key to PEM.
 *
 * @param array{kty:string,n:string,e:string} $jwk RSA public key fields from a Google JWK.
 * @return string PEM-encoded RSA public key; throws RuntimeException for unsupported keys.
 */
function google_auth_jwk_to_pem(array $jwk): string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
        throw new RuntimeException('Unsupported Google JWK key.');
    }

    // $modulus stores the RSA modulus bytes.
    $modulus = google_auth_base64url_decode((string) $jwk['n']);
    // $exponent stores the RSA public exponent bytes.
    $exponent = google_auth_base64url_decode((string) $jwk['e']);
    // $rsaPublicKey stores the DER RSAPublicKey sequence.
    $rsaPublicKey = google_auth_asn1_tag(
        0x30,
        google_auth_asn1_integer($modulus)
            . google_auth_asn1_integer($exponent),
    );
    // $algorithm stores the DER AlgorithmIdentifier for rsaEncryption.
    $algorithm = google_auth_asn1_tag(
        0x30,
        google_auth_asn1_oid('1.2.840.113549.1.1.1')
            . google_auth_asn1_tag(0x05, ''),
    );
    // $subjectPublicKey stores the DER BIT STRING wrapping the RSA key.
    $subjectPublicKey = google_auth_asn1_tag(0x03, "\x00" . $rsaPublicKey);
    // $spki stores the DER SubjectPublicKeyInfo sequence.
    $spki = google_auth_asn1_tag(0x30, $algorithm . $subjectPublicKey);

    return (
        "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n"
    );
}

/**
 * Return cached Google public keys, refreshing them when the local cache expires.
 *
 * @return array{keys:list<array{kid?:string,kty:string,n:string,e:string,alg?:string,use?:string}>} Cached or freshly fetched Google signing keys.
 */
function google_auth_jwks(): array
{
    // $cachePath stores the local key cache path.
    $cachePath = dirname(__DIR__, 2) . '/cache/google_oidc_jwks.json';
    if (is_file($cachePath) && (time() - (int) filemtime($cachePath)) < 43200) {
        // $cached stores decoded cached keys.
        $cached = json_decode((string) file_get_contents($cachePath), true);
        if (is_array($cached) && is_array($cached['keys'] ?? null)) {
            return $cached;
        }
    }

    // $jwks stores the fetched Google public key set.
    $jwks = google_auth_http_get_json(CMS_GOOGLE_JWKS_ENDPOINT);
    if (!is_array($jwks['keys'] ?? null)) {
        throw new RuntimeException(
            'Google key set did not contain public keys.',
        );
    }
    if (!is_dir(dirname($cachePath))) {
        mkdir(dirname($cachePath), 0775, true);
    }
    file_put_contents(
        $cachePath,
        json_encode($jwks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        LOCK_EX,
    );
    return $jwks;
}

/**
 * Verify a Google ID token and return its claims.
 *
 * @param string $idToken Id token value.
 * @return array{iss:string,aud:string,exp:int|string,sub:string,email_verified:bool|string,email?:string,name?:string,picture?:string,...<string,mixed>} Verified claims from a signed Google ID token.
 */
function google_auth_verify_id_token(string $idToken): array
{
    // $parts stores the JWT header, claims, and signature segments.
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        throw new RuntimeException('Google ID token has an invalid shape.');
    }

    // $header stores decoded JWT header data.
    $header = json_decode(google_auth_base64url_decode($parts[0]), true);
    // $claims stores decoded JWT claims.
    $claims = json_decode(google_auth_base64url_decode($parts[1]), true);
    if (!is_array($header) || !is_array($claims)) {
        throw new RuntimeException(
            'Google ID token JSON could not be decoded.',
        );
    }
    if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
        throw new RuntimeException(
            'Google ID token uses an unexpected signing header.',
        );
    }

    // $jwks stores current Google signing keys.
    $jwks = google_auth_jwks();
    // $matchingKey stores the public key matching the JWT kid.
    $matchingKey = null;
    foreach ((array) $jwks['keys'] as $key) {
        if (
            is_array($key)
            && (string) ($key['kid'] ?? '') === (string) $header['kid']
        ) {
            $matchingKey = $key;
            break;
        }
    }
    if ($matchingKey === null) {
        throw new RuntimeException('No matching Google signing key was found.');
    }

    if (!function_exists('openssl_verify')) {
        throw new RuntimeException(
            'The PHP OpenSSL extension is required for Google ID token verification.',
        );
    }

    // $pem stores the PEM public key used to verify the signature.
    $pem = google_auth_jwk_to_pem($matchingKey);
    // $signature stores the decoded JWT signature.
    $signature = google_auth_base64url_decode($parts[2]);
    // $signedPayload stores the signed header and claims bytes.
    $signedPayload = $parts[0] . '.' . $parts[1];
    // $verified stores the OpenSSL signature verification result.
    $verified = openssl_verify(
        $signedPayload,
        $signature,
        $pem,
        OPENSSL_ALGO_SHA256,
    );
    if ($verified !== 1) {
        throw new RuntimeException(
            'Google ID token signature verification failed.',
        );
    }

    // $config stores normalized Google auth settings.
    $config = google_auth_config();
    if ((string) ($claims['aud'] ?? '') !== $config['client_id']) {
        throw new RuntimeException(
            'Google ID token audience does not match this site.',
        );
    }
    if (!in_array(
        (string) ($claims['iss'] ?? ''),
        ['accounts.google.com', 'https://accounts.google.com'],
        true,
    )) {
        throw new RuntimeException('Google ID token issuer is invalid.');
    }
    if ((int) ($claims['exp'] ?? 0) < time()) {
        throw new RuntimeException('Google ID token has expired.');
    }
    if ((string) ($claims['sub'] ?? '') === '') {
        throw new RuntimeException(
            'Google ID token does not contain a stable account id.',
        );
    }
    if (
        ($claims['email_verified'] ?? false) !== true
        && (string) ($claims['email_verified'] ?? '') !== 'true'
    ) {
        throw new RuntimeException('Google account email is not verified.');
    }

    return $claims;
}

/**
 * Exchange a Google authorization code for verified OpenID Connect claims.
 *
 * @param string $code Code value.
 * @return array{sub:string,aud?:string,iss?:string,exp?:int|string,email?:string,email_verified?:bool|string,name?:string,picture?:string,...} Verified OpenID Connect claims; validation requires stable subject, matching audience/issuer, an unexpired token and verified email.
 */
function google_auth_claims_from_code(string $code): array
{
    // $config stores normalized Google auth settings.
    $config = google_auth_config();
    // $response stores the OAuth token response.
    $response = google_auth_http_post_json(CMS_GOOGLE_TOKEN_ENDPOINT, [
        'code' => $code,
        'client_id' => $config['client_id'],
        'client_secret' => $config['client_secret'],
        'redirect_uri' => $config['redirect_uri'],
        'grant_type' => 'authorization_code',
    ]);

    if (empty($response['id_token'])) {
        throw new RuntimeException('Google did not return an ID token.');
    }

    return google_auth_verify_id_token((string) $response['id_token']);
}

/**
 * Return the Google account linked to one user, if present.
 *
 * @param int $userId User id identifier.
 * @return array{user_id:int|string,google_sub:string,email:?string,email_verified:int|string,name:?string,picture_url:?string,...}|null Linked Google account row, or null when absent.
 */
function google_auth_linked_account(int $userId): ?array
{
    if (!google_auth_schema_operation_available('linked_account_read', true)) {
        return null;
    }

    // The Model owns the linked-account lookup query.
    return google_auth_model_linked_account($userId);
}

/**
 * Return the admin user linked to a Google subject id, if present.
 *
 * @param string $subject Subject value.
 * @return ?array Structured result data for the caller.
 */
function google_auth_user_by_subject(string $subject): ?array
{
    if ($subject === '') {
        return null;
    }
    if (!google_auth_schema_operation_available('subject_login_lookup', true)) {
        return null;
    }

    // The Model owns the linked-admin lookup query.
    return google_auth_model_user_by_subject($subject);
}

/**
 * Link or refresh one Google identity for an existing admin account.
 *
 * @param int $userId User id identifier.
 * @param array{sub:string,email_verified?:bool|string,email?:string,name?:string,picture?:string,...<string,mixed>} $claims Verified Google ID token claims for the account to link.
 * @return void Links or refreshes the Google identity; throws RuntimeException when claims are invalid or already linked elsewhere.
 */
function google_auth_link_account(int $userId, array $claims): void
{
    google_auth_schema_operation_available('link_account');

    // $subject stores Google's stable account identifier.
    $subject = (string) ($claims['sub'] ?? '');
    if ($subject === '') {
        throw new RuntimeException('Google account id is missing.');
    }

    // $existingUser stores any account already linked to the same Google subject.
    $existingUser = google_auth_user_by_subject($subject);
    if ($existingUser && (int) $existingUser['id'] !== $userId) {
        throw new RuntimeException(
            'This Google account is already linked to another admin profile.',
        );
    }

    // $email stores the verified Google account email.
    $email = auth_account_normalize_email((string) ($claims['email'] ?? ''));
    // $name stores the Google display name.
    $name = trim((string) ($claims['name'] ?? ''));
    // $pictureUrl stores the optional Google profile picture URL.
    $pictureUrl = trim((string) ($claims['picture'] ?? ''));
    // $emailVerified stores whether Google reported the email as verified.
    $emailVerified =
        ($claims['email_verified'] ?? false) === true
        || (string) ($claims['email_verified'] ?? '') === 'true'
            ? 1
            : 0;

    google_auth_model_link_account(
        $userId,
        [
            'subject' => $subject,
            'email' => $email !== '' ? $email : null,
            'email_verified' => $emailVerified,
            'name' => $name !== '' ? $name : null,
            'picture_url' => $pictureUrl !== '' ? $pictureUrl : null,
        ],
        now_sql(),
    );
}

/**
 * Disconnect Google login from one user profile.
 *
 * @param int $userId User id identifier.
 * @return void Removes the linked identity when its schema operation is available.
 */
function google_auth_disconnect_account(int $userId): void
{
    if (!google_auth_schema_operation_available('disconnect_account', true)) {
        return;
    }

    google_auth_model_disconnect_account($userId);
}

/**
 * Record a successful Google login timestamp.
 *
 * @param int $googleAccountId Google account id identifier.
 * @return void Touches the non-authorizing last-login timestamp when schema support is available; failures do not change completed login authorization.
 */
function google_auth_touch_login(int $googleAccountId): void
{
    try {
        if (!google_auth_schema_operation_available('touch_login', true)) {
            return;
        }
    } catch (AuthenticationSchemaUnavailableException) {
        // Login authorization has already completed. Do not invalidate a valid
        // admin session only because the non-authorizing audit timestamp failed.
        return;
    }

    google_auth_model_touch_login($googleAccountId, now_sql());
}
