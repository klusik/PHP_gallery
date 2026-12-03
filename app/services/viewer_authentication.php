<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/viewer_authentication.php
 * Module Type: Service Module
 *
 * Purpose:
 *   Provides viewer password authentication, forced first-login password replacement, and password-reset orchestration.
 *
 * Responsibilities:
 *   - Throttle viewer password authentication before native password verification
 *   - Keep authentication results enumeration-resistant while retaining internal diagnostic reasons
 *   - Establish only the independent viewer session principal after successful password authentication
 *   - Hold administrator-created accounts in limited pre-authentication state until their temporary password is replaced
 *   - Keep password-reset token inspection scanner-safe and non-consuming
 *   - Bind final password reset to short-lived server-side pre-authentication state
 *   - Rotate security_version and revoke viewer authentication authority atomically after reset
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
 *   - No function in this file is registered as an HTTP route in Phase 0.6.
 *   - No viewer email transport is implemented here.
 *
 * Last Updated:
 *   2026-08-18
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use function Gallery\Core\now_sql;
use function Gallery\Core\viewer_identity_session_get;
use function Gallery\Core\viewer_identity_session_regenerate;
use function Gallery\Core\viewer_identity_session_set;
use function Gallery\Core\viewer_identity_session_unset;
use function Gallery\Models\viewer_account_model_lock;
use function Gallery\Models\viewer_account_model_transaction;
use function Gallery\Models\viewer_authentication_model_account_by_normalized_email
;
use function Gallery\Models\viewer_authentication_model_complete_first_login;
use function Gallery\Models\viewer_authentication_model_complete_password_reset;
use function Gallery\Models\viewer_authentication_model_consume_password_reset;
use function Gallery\Models\viewer_authentication_model_first_login_account;
use function Gallery\Models\viewer_authentication_model_password_reset_inspect;
use function Gallery\Models\viewer_authentication_model_password_reset_lock;
use function Gallery\Models\viewer_authentication_model_record_login;
use function Gallery\Models\viewer_authentication_model_revoke_after_first_login_password_change
;
use function Gallery\Models\viewer_authentication_model_revoke_after_password_reset
;

/**
 * Isolate pre-authentication state for viewer password-reset authorization.
 * Type: string. Units: PHP session namespace key. Scope: one browser session.
 * Consumers: reset challenge state access and cleanup helpers.
 * Rationale: Keep reset authority separate from the authenticated viewer
 *     identity namespace.
 */
const VIEWER_PASSWORD_RESET_NAMESPACE = 'viewer_password_reset';

/**
 * Isolate temporary authority for forced first-login password replacement.
 * Type: string. Units: PHP session namespace key. Scope: one browser session.
 * Consumers: first-login replacement state access and cleanup helpers.
 * Rationale: Temporary-password proof must not grant normal viewer identity
 *     or other viewer capabilities.
 */
const VIEWER_FIRST_LOGIN_PASSWORD_NAMESPACE = 'viewer_first_login_password';

/**
 * Expire forced first-login password replacement authority after fifteen minutes.
 * Type: int. Units: seconds. Scope: one browser session's replacement state.
 * Consumers: first-login state creation and expiry validation.
 * Rationale: A short window supports immediate replacement while bounding the
 *     temporary authority if the user leaves the flow incomplete.
 */
const VIEWER_FIRST_LOGIN_PASSWORD_LIFETIME_SECONDS = 900;

/**
 * Return the generic future-public failure result for viewer password authentication.
 *
 * @return string Enumeration-resistant external result code.
 */
function viewer_authentication_public_failure_code(): string
{
    return 'authentication_failed';
}

/**
 * Return the fixed dummy password hash used for unknown viewer identifiers.
 *
 * The hash is intentionally precomputed so an attacker cannot force password_hash() work for
 * every unknown account request. Native password_verify() still performs a real slow-hash check.
 *
 * @return string Encoded native password hash.
 */
function viewer_authentication_dummy_password_hash(): string
{
    if (
        defined('PASSWORD_ARGON2ID')
        && in_array('argon2id', password_algos(), true)
    ) {
        return '$argon2id$v=19$m=65536,t=4,p=1$UUouUEg3Y2dDa09CeVFhRA$CuogUm2oI6AP5xRNgVDGb4flQhYz3vLGqUO/tsxv+MM';
    }
    return '$2y$10$LfGo3R.NEOiqJKb9ne7VvOga/pjHejPp1BJzJr/Bt0X52ohA.OET.';
}

/**
 * Consume all low-cost viewer login abuse budgets before password verification.
 *
 * @param string $normalizedEmail Normalized viewer identifier.
 * @param string $clientIp Trusted exact client IP.
 * @return array{allowed:bool,reason:string,retry_after_seconds:int,bucket:string} Admission result.
 */
function viewer_login_rate_limits_consume(
    string $normalizedEmail,
    string $clientIp,
): array {
    if ($clientIp === '') {
        return [
            'allowed' => false,
            'reason' => 'client_ip_unavailable',
            'retry_after_seconds' => 0,
            'bucket' => '',
        ];
    }

    $plan = [
        ['bucket' => 'viewer_login_ip', 'kind' => 'ip', 'subject' => $clientIp],
        [
            'bucket' => 'viewer_login_subnet',
            'kind' => 'subnet',
            'subject' => $clientIp,
        ],
        [
            'bucket' => 'viewer_login_identifier',
            'kind' => 'identifier',
            'subject' => $normalizedEmail,
        ],
        [
            'bucket' => 'viewer_login_global',
            'kind' => 'global',
            'subject' => 'global',
        ],
    ];
    try {
        foreach ($plan as $dimension) {
            $decision = viewer_rate_limit_consume(
                $dimension['bucket'],
                $dimension['kind'],
                $dimension['subject'],
            );
            if (!$decision['allowed']) {
                return [
                    'allowed' => false,
                    'reason' => 'rate_limited',
                    'retry_after_seconds' =>
                        (int) $decision['retry_after_seconds'],
                    'bucket' => $dimension['bucket'],
                ];
            }
        }
    } catch (Throwable) {
        return [
            'allowed' => false,
            'reason' => 'limiter_unavailable',
            'retry_after_seconds' => 0,
            'bucket' => '',
        ];
    }
    return [
        'allowed' => true,
        'reason' => 'ok',
        'retry_after_seconds' => 0,
        'bucket' => '',
    ];
}

/**
 * Record a non-authorizing viewer security event without changing a denial/result if logging fails.
 *
 * Successful authority-changing transitions record events inside their database transaction and
 * allow an insert failure to roll the transition back. Failure-only diagnostics are best-effort.
 *
 * @param string $eventKey Stable viewer event key.
 * @param ?int $viewerAccountId Known viewer account id or null.
 * @param string $outcome Short outcome.
 * @param array<string,int|string|bool|null> $context
 *     Allowlisted scalar metadata keyed by supported viewer event context names.
 * @return void Attempts to record the event while swallowing logging failures.
 */
function viewer_security_event_record_best_effort(
    string $eventKey,
    ?int $viewerAccountId = null,
    string $outcome = '',
    array $context = [],
): void {
    try {
        viewer_security_event_record(
            $eventKey,
            $viewerAccountId,
            $outcome,
            $context,
        );
    } catch (Throwable) {
        // A diagnostic failure must never grant authority or change a generic denial result.
    }
}

/**
 * Return the isolated PHP-session key used for forced first-login password replacement.
 *
 * This namespace is deliberately not viewer_auth. Possession proves only that the temporary
 * password was verified recently and never grants favourites, collections, or gallery access.
 *
 * @return string First-login pre-authentication namespace.
 */
function viewer_first_login_password_namespace_key(): string
{
    return VIEWER_FIRST_LOGIN_PASSWORD_NAMESPACE;
}

/**
 * Clear only forced first-login password replacement authority.
 *
 * @return void Removes the isolated first-login replacement namespace without
 *     clearing authenticated viewer identity or unrelated session state.
 */
function viewer_first_login_password_state_clear(): void
{
    viewer_identity_session_unset(viewer_first_login_password_namespace_key());
}

/**
 * Derive an integrity context for forced first-login password replacement state.
 *
 * Binding the state to the current password hash and security version invalidates it if any
 * concurrent credential/security transition changes the account before replacement completes.
 *
 * @param int $viewerAccountId Viewer account id.
 * @param int $securityVersion Current account security version.
 * @param string $passwordHash Current administrator-issued temporary password hash.
 * @return string HMAC integrity context.
 */
function viewer_first_login_password_context(
    int $viewerAccountId,
    int $securityVersion,
    string $passwordHash,
): string {
    if (
        $viewerAccountId <= 0
        || $securityVersion <= 0
        || $passwordHash === ''
    ) {
        return '';
    }
    return viewer_security_fingerprint(
        'viewer-first-login-password-state',
        $viewerAccountId . "\0" . $securityVersion . "\0" . $passwordHash,
    );
}

/**
 * Establish limited first-login authority after the temporary password has been verified.
 *
 * Normal viewer session state is explicitly cleared first. Administrator session keys are not
 * touched. The resulting state is short-lived and is revalidated against the account row on every
 * request before the forced password-change form is allowed to operate.
 *
 * @param array{
 *     id:int|string,
 *     security_version:int|string,
 *     password_hash:string,
 *     status:string,
 *     email_verified_at:?string,
 *     must_change_password:int|string
 * } $account
 *     Locked viewer account fields used to establish limited first-login
 *     authority.
 * @return void Clears normal viewer authority and establishes short-lived
 *     password-change state. Throws when prerequisites or session rotation fail.
 */
function viewer_first_login_password_establish(array $account): void
{
    if (
        !viewer_accounts_enabled()
        || !viewer_auth_storage_available()
        || !viewer_security_transport_allowed()
    ) {
        throw new RuntimeException(
            'Viewer first-login password replacement is unavailable.',
        );
    }
    if (
        !viewer_account_can_authenticate($account)
        || !viewer_account_requires_password_change($account)
    ) {
        throw new RuntimeException(
            'Viewer first-login password replacement is unavailable.',
        );
    }
    $accountId = (int) ($account['id'] ?? 0);
    $securityVersion = (int) ($account['security_version'] ?? 0);
    $passwordHash = (string) ($account['password_hash'] ?? '');
    $context = viewer_first_login_password_context(
        $accountId,
        $securityVersion,
        $passwordHash,
    );
    if ($context === '') {
        throw new RuntimeException(
            'Viewer first-login password replacement state is invalid.',
        );
    }
    viewer_session_clear();
    viewer_password_reset_state_clear();
    if (!viewer_identity_session_regenerate()) {
        throw new RuntimeException(
            'Viewer first-login session rotation failed.',
        );
    }
    viewer_identity_session_set(viewer_first_login_password_namespace_key(), [
        'account_id' => $accountId,
        'security_version' => $securityVersion,
        'expires_at' => time() + VIEWER_FIRST_LOGIN_PASSWORD_LIFETIME_SECONDS,
        'context' => $context,
    ]);
}

/**
 * Return currently valid forced first-login password replacement authority.
 *
 * @return ?array{account_id:int,security_version:int,expires_at:int,context:string,email:string} Valid state or null.
 */
function viewer_first_login_password_state(): ?array
{
    $state = viewer_identity_session_get(
        viewer_first_login_password_namespace_key(),
    );
    if (
        !is_array($state)
        || !viewer_accounts_enabled()
        || !viewer_auth_storage_available()
        || !viewer_security_transport_allowed()
    ) {
        viewer_first_login_password_state_clear();
        return null;
    }
    $accountId = (int) ($state['account_id'] ?? 0);
    $securityVersion = (int) ($state['security_version'] ?? 0);
    $expiresAt = (int) ($state['expires_at'] ?? 0);
    $context = (string) ($state['context'] ?? '');
    if (
        $accountId <= 0
        || $securityVersion <= 0
        || $expiresAt < time()
        || preg_match('/^[a-f0-9]{64}$/D', $context) !== 1
    ) {
        viewer_first_login_password_state_clear();
        return null;
    }
    try {
        $account = viewer_authentication_model_first_login_account($accountId);
        $expected = $account
            ? viewer_first_login_password_context(
                (int) $account['id'],
                (int) $account['security_version'],
                (string) $account['password_hash'],
            )
            : '';
        if (
            !$account
            || !viewer_account_can_authenticate($account)
            || !viewer_account_requires_password_change($account)
            || (int) $account['security_version'] !== $securityVersion
            || $expected === ''
            || !hash_equals($expected, $context)
        ) {
            viewer_first_login_password_state_clear();
            return null;
        }
        return [
            'account_id' => $accountId,
            'security_version' => $securityVersion,
            'expires_at' => $expiresAt,
            'context' => $context,
            'email' => (string) $account['email'],
        ];
    } catch (Throwable) {
        viewer_first_login_password_state_clear();
        return null;
    }
}

/**
 * Replace an administrator-issued temporary password and establish the normal viewer principal.
 *
 * The new password must differ from the temporary credential. The account security version is
 * incremented and every older viewer session/remember/reset/email-change authority is revoked
 * before a fresh normal viewer session is inserted. The must-change flag is cleared atomically.
 *
 * @param string $newPassword Replacement viewer password.
 * @return array{changed:bool,reason:string} Internal transition result.
 */
function viewer_first_login_password_complete(string $newPassword): array
{
    if (!viewer_accounts_enabled())
        return ['changed' => false, 'reason' => 'viewer_disabled'];
    if (!viewer_auth_storage_available())
        return ['changed' => false, 'reason' => 'storage_unavailable'];
    if (!viewer_security_transport_allowed())
        return ['changed' => false, 'reason' => 'secure_transport_required'];
    $state = viewer_first_login_password_state();
    if ($state === null)
        return ['changed' => false, 'reason' => 'first_login_state_invalid'];
    if (!viewer_password_input_is_acceptable($newPassword))
        return ['changed' => false, 'reason' => 'password_policy'];
    try {
        return viewer_account_model_transaction(static function () use (
            $newPassword,
            $state,
        ): array {
            $account = viewer_account_model_lock($state['account_id']);
            $expected = $account
                ? viewer_first_login_password_context(
                    (int) $account['id'],
                    (int) $account['security_version'],
                    (string) $account['password_hash'],
                )
                : '';
            if (
                !$account
                || !viewer_account_can_authenticate($account)
                || !viewer_account_requires_password_change($account)
                || (int) $account['security_version']
                    !== $state['security_version']
                || $expected === ''
                || !hash_equals($expected, $state['context'])
            ) {
                viewer_first_login_password_state_clear();
                return [
                    'changed' => false,
                    'reason' => 'first_login_state_invalid',
                ];
            }
            if (viewer_password_verify(
                $newPassword,
                (string) $account['password_hash'],
            ))
                return ['changed' => false, 'reason' => 'password_reuse'];
            $now = now_sql();
            $newSecurityVersion = (int) $account['security_version'] + 1;
            $newPasswordHash = viewer_password_hash($newPassword);
            if (!viewer_authentication_model_complete_first_login(
                (int) $account['id'],
                (int) $account['security_version'],
                $newPasswordHash,
                $newSecurityVersion,
                $now,
            )) {
                throw new RuntimeException(
                    'Viewer first-login password replacement lost the account state race.',
                );
            }
            viewer_authentication_model_revoke_after_first_login_password_change(
                (int) $account['id'],
                $now,
            );
            viewer_security_event_record(
                'viewer.first_login_password_changed',
                (int) $account['id'],
                'success',
                ['security_version' => $newSecurityVersion],
            );
            $account['password_hash'] = $newPasswordHash;
            $account['must_change_password'] = 0;
            $account['password_changed_at'] = $now;
            $account['security_version'] = $newSecurityVersion;
            $account['updated_at'] = $now;
            viewer_first_login_password_state_clear();
            viewer_session_establish($account);
            if (function_exists(__NAMESPACE__
                . '\\viewer_reauthentication_establish')) {
                $viewer = current_viewer();
                if ($viewer !== null)
                    viewer_reauthentication_establish($viewer);
            }
            return ['changed' => true, 'reason' => 'password_changed'];
        });
    } catch (Throwable $exception) {
        viewer_first_login_password_state_clear();
        viewer_session_clear();
        throw $exception;
    }
}

/**
 * Authenticate one viewer password without exposing any HTTP behavior.
 *
 * Rate-limit admission occurs before account lookup/password verification. Unknown accounts,
 * wrong passwords, inactive states, and otherwise ineligible accounts share the same future
 * public failure code. Successful authentication establishes only viewer_auth.
 *
 * @param string $email Submitted viewer email identifier.
 * @param string $password Submitted plaintext password.
 * @param ?string $clientIp Explicit test/internal client IP, otherwise trusted resolver result.
 * @return array{authenticated:bool,reason:string,public_result:string,account_id:?int,retry_after_seconds:int,password_change_required:bool}
 *     Authentication decision with a generic public result, internal reason,
 *     optional account id, retry delay and forced-password-change state.
 */
function viewer_authenticate_password(
    string $email,
    string $password,
    ?string $clientIp = null,
): array {
    $publicFailure = viewer_authentication_public_failure_code();
    $failure = static fn(string $reason, int $retry = 0): array => [
        'authenticated' => false,
        'reason' => $reason,
        'public_result' => $publicFailure,
        'account_id' => null,
        'retry_after_seconds' => $retry,
        'password_change_required' => false,
    ];
    if (!viewer_accounts_enabled())
        return $failure('viewer_disabled');
    if (!viewer_auth_storage_available())
        return $failure('storage_unavailable');
    if (!viewer_security_transport_allowed())
        return $failure('secure_transport_required');
    $normalized = viewer_email_normalize($email);
    if ($normalized === null || !viewer_password_input_is_safe($password))
        return $failure('invalid_input');
    $resolvedIp = $clientIp === null
        ? request_client_ip()
        : request_client_ip_normalize($clientIp);
    // Intentionally before account lookup and password_verify(): keep slow hashing behind cheap budgets.
    $rateDecision = viewer_login_rate_limits_consume($normalized, $resolvedIp);
    if (!$rateDecision['allowed'])
        return $failure(
            $rateDecision['reason'],
            (int) $rateDecision['retry_after_seconds'],
        );
    $account =
        viewer_authentication_model_account_by_normalized_email($normalized);
    $passwordHash = $account
        ? (string) ($account['password_hash'] ?? '')
        : viewer_authentication_dummy_password_hash();
    if ($passwordHash === '')
        $passwordHash = viewer_authentication_dummy_password_hash();
    $passwordValid = viewer_password_verify($password, $passwordHash);
    $eligible =
        $account
        && $passwordValid
        && viewer_password_input_is_acceptable($password)
        && viewer_account_can_authenticate($account);
    if (!$eligible) {
        viewer_security_event_record_best_effort(
            'viewer.login_failure',
            $account ? (int) $account['id'] : null,
            'denied',
            ['reason' => 'authentication_failed'],
        );
        return $failure('authentication_failed');
    }
    try {
        return viewer_account_model_transaction(static function () use (
            $account,
            $password,
            $failure,
        ): array {
            $lockedAccount = viewer_account_model_lock((int) $account['id']);
            if (
                !$lockedAccount
                || !viewer_account_can_authenticate($lockedAccount)
                || (int) $lockedAccount['security_version']
                    !== (int) $account['security_version']
                || !hash_equals(
                    (string) $lockedAccount['password_hash'],
                    (string) $account['password_hash'],
                )
            )
                return $failure('authentication_state_changed');
            $now = now_sql();
            $newPasswordHash = null;
            if (viewer_password_needs_rehash(
                (string) $lockedAccount['password_hash'],
            ))
                $newPasswordHash = viewer_password_hash($password);
            viewer_authentication_model_record_login(
                (int) $lockedAccount['id'],
                $now,
                $newPasswordHash,
            );
            if ($newPasswordHash !== null)
                $lockedAccount['password_hash'] = $newPasswordHash;
            if (viewer_account_requires_password_change($lockedAccount)) {
                viewer_first_login_password_establish($lockedAccount);
                viewer_security_event_record(
                    'viewer.login_password_change_required',
                    (int) $lockedAccount['id'],
                    'success',
                    [
                        'security_version' =>
                            (int) $lockedAccount['security_version'],
                    ],
                );
                return [
                    'authenticated' => true,
                    'reason' => 'password_change_required',
                    'public_result' => 'authenticated',
                    'account_id' => (int) $lockedAccount['id'],
                    'retry_after_seconds' => 0,
                    'password_change_required' => true,
                ];
            }
            viewer_first_login_password_state_clear();
            viewer_session_establish($lockedAccount);
            if (function_exists(__NAMESPACE__
                . '\\viewer_reauthentication_establish')) {
                $viewer = current_viewer();
                if ($viewer !== null)
                    viewer_reauthentication_establish($viewer);
            }
            viewer_security_event_record(
                'viewer.login_success',
                (int) $lockedAccount['id'],
                'success',
                [
                    'security_version' =>
                        (int) $lockedAccount['security_version'],
                ],
            );
            return [
                'authenticated' => true,
                'reason' => 'authenticated',
                'public_result' => 'authenticated',
                'account_id' => (int) $lockedAccount['id'],
                'retry_after_seconds' => 0,
                'password_change_required' => false,
            ];
        });
    } catch (Throwable $exception) {
        viewer_first_login_password_state_clear();
        viewer_session_clear();
        throw $exception;
    }
}

/**
 * Return the viewer password-reset pre-authentication PHP-session namespace key.
 *
 * @return string Viewer reset pre-auth namespace.
 */
function viewer_password_reset_namespace_key(): string
{
    return VIEWER_PASSWORD_RESET_NAMESPACE;
}

/**
 * Clear only viewer password-reset pre-authentication state.
 *
 * @return void Removes the isolated password-reset namespace without clearing
 *     unrelated session state.
 */
function viewer_password_reset_state_clear(): void
{
    viewer_identity_session_unset(viewer_password_reset_namespace_key());
}

/**
 * Return the lifetime of server-side viewer password-reset authorization state.
 *
 * @return int Lifetime in seconds.
 */
function viewer_password_reset_authorization_lifetime_seconds(): int
{
    return (
        (int) viewer_accounts_config()['password_reset_authorization_lifetime_minutes']
            * 60
    );
}

/**
 * Derive an integrity context for one reset authorization without storing its plaintext token.
 *
 * @param int $tokenId Password-reset token row id.
 * @param int $viewerAccountId Viewer account id.
 * @param int $securityVersion Security version captured by the token.
 * @param string $expiresAt Token expiry timestamp.
 * @return string HMAC integrity context.
 */
function viewer_password_reset_context(
    int $tokenId,
    int $viewerAccountId,
    int $securityVersion,
    string $expiresAt,
): string {
    if (
        $tokenId <= 0
        || $viewerAccountId <= 0
        || $securityVersion <= 0
        || $expiresAt === ''
    ) {
        return '';
    }
    return viewer_security_fingerprint(
        'viewer-password-reset-state',
        $tokenId
            . "\0"
            . $viewerAccountId
            . "\0"
            . $securityVersion
            . "\0"
            . $expiresAt,
    );
}

/**
 * Consume low-cost password-reset request budgets before account lookup or mail authorization.
 *
 * @param string $normalizedEmail Normalized viewer identifier.
 * @param string $clientIp Trusted exact client IP.
 * @return array{allowed:bool,reason:string,retry_after_seconds:int} Admission result.
 */
function viewer_password_reset_rate_limits_consume(
    string $normalizedEmail,
    string $clientIp,
): array {
    if ($clientIp === '') {
        return [
            'allowed' => false,
            'reason' => 'client_ip_unavailable',
            'retry_after_seconds' => 0,
        ];
    }
    $plan = [
        [
            'bucket' => 'viewer_password_reset_ip',
            'kind' => 'ip',
            'subject' => $clientIp,
        ],
        [
            'bucket' => 'viewer_password_reset_subnet',
            'kind' => 'subnet',
            'subject' => $clientIp,
        ],
        [
            'bucket' => 'viewer_password_reset_identifier',
            'kind' => 'identifier',
            'subject' => $normalizedEmail,
        ],
        [
            'bucket' => 'viewer_password_reset_global',
            'kind' => 'global',
            'subject' => 'global',
        ],
    ];
    try {
        foreach ($plan as $dimension) {
            $decision = viewer_rate_limit_consume(
                $dimension['bucket'],
                $dimension['kind'],
                $dimension['subject'],
            );
            if (!$decision['allowed']) {
                return [
                    'allowed' => false,
                    'reason' => 'rate_limited',
                    'retry_after_seconds' =>
                        (int) $decision['retry_after_seconds'],
                ];
            }
        }
    } catch (Throwable) {
        return [
            'allowed' => false,
            'reason' => 'limiter_unavailable',
            'retry_after_seconds' => 0,
        ];
    }
    return ['allowed' => true, 'reason' => 'ok', 'retry_after_seconds' => 0];
}

/**
 * Admit one future viewer password-reset request without sending email.
 *
 * @param string $email Submitted viewer email identifier.
 * @param ?string $clientIp Explicit test/internal client IP, otherwise trusted resolver result.
 * @return array{accepted:bool,mail_eligible:bool,reason:string,public_result:string,reset_token:?string,expires_at:?string}
 *     Reset admission decision with a generic public result and, only when
 *     eligible, the one-time token and expiry for the mail workflow.
 */
function viewer_password_reset_request(
    string $email,
    ?string $clientIp = null,
): array {
    $publicResult = viewer_mail_public_result_code();
    $result = static fn(
        bool $accepted,
        bool $mailEligible,
        string $reason,
        ?string $token = null,
        ?string $expiresAt = null,
    ): array => [
        'accepted' => $accepted,
        'mail_eligible' => $mailEligible,
        'reason' => $reason,
        'public_result' => $publicResult,
        'reset_token' => $token,
        'expires_at' => $expiresAt,
    ];
    if (!viewer_accounts_enabled())
        return $result(false, false, 'viewer_disabled');
    if (!viewer_auth_storage_available())
        return $result(false, false, 'storage_unavailable');
    if (!viewer_security_transport_allowed())
        return $result(false, false, 'secure_transport_required');
    $normalized = viewer_email_normalize($email);
    if ($normalized === null)
        return $result(false, false, 'invalid_input');
    $resolvedIp = $clientIp === null
        ? request_client_ip()
        : request_client_ip_normalize($clientIp);
    // Intentionally before account lookup and before the separate mail-abuse budget reservation.
    $rateDecision = viewer_password_reset_rate_limits_consume(
        $normalized,
        $resolvedIp,
    );
    if (!$rateDecision['allowed'])
        return $result(false, false, $rateDecision['reason']);
    $account =
        viewer_authentication_model_account_by_normalized_email($normalized);
    $mailDecision = viewer_mail_authorize_send(
        VIEWER_MAIL_ACTION_PASSWORD_RESET,
        $normalized,
        $resolvedIp,
    );
    if (!$mailDecision['allowed'])
        return $result(false, false, $mailDecision['reason']);
    if (!$account || !viewer_account_can_authenticate($account))
        return $result(true, false, 'request_received');
    return viewer_account_model_transaction(static function () use (
        $account,
        $result,
    ): array {
        $lockedAccount = viewer_account_model_lock((int) $account['id']);
        if (!$lockedAccount || !viewer_account_can_authenticate($lockedAccount))
            return $result(true, false, 'request_received');
        $tokenLifetimeSeconds =
            (int) viewer_accounts_config()['password_reset_token_lifetime_minutes']
            * 60;
        $token = viewer_password_reset_token_issue(
            (int) $lockedAccount['id'],
            (int) $lockedAccount['security_version'],
            $tokenLifetimeSeconds,
        );
        $expiresAt = date('Y-m-d H:i:s', time() + $tokenLifetimeSeconds);
        viewer_security_event_record(
            'viewer.password_reset_requested',
            (int) $lockedAccount['id'],
            'accepted',
        );
        return $result(true, true, 'reset_token_issued', $token, $expiresAt);
    });
}

/**
 * Inspect one password-reset token without consuming it or creating pre-authentication state.
 *
 * This function is safe for a future GET-style link inspection. A mail scanner calling it can
 * neither reset the password nor consume the single-use final transition.
 *
 * @param string $token Plaintext password-reset token.
 * @return ?array{token_id:int,account_id:int,security_version:int,expires_at:string} Usable token metadata.
 */
function viewer_password_reset_inspect(string $token): ?array
{
    if (
        !viewer_accounts_enabled()
        || !viewer_auth_storage_available()
        || !viewer_security_transport_allowed()
    )
        return null;
    if ($token === '' || strlen($token) > 512)
        return null;
    $row = viewer_authentication_model_password_reset_inspect(security_authority_token_hash(
        $token,
    ));
    $account = $row
        ? [
            'status' => $row['status'] ?? '',
            'password_hash' => $row['password_hash'] ?? '',
            'email_verified_at' => $row['email_verified_at'] ?? null,
        ] : [];
    if (
        !$row
        || !viewer_one_time_token_row_is_usable($row)
        || !viewer_account_can_authenticate($account)
        || (int) $row['token_security_version']
            !== (int) $row['account_security_version']
    )
        return null;
    return [
        'token_id' => (int) $row['token_id'],
        'account_id' => (int) $row['viewer_account_id'],
        'security_version' => (int) $row['token_security_version'],
        'expires_at' => (string) $row['expires_at'],
    ];
}

/**
 * Explicitly convert a valid reset token into short-lived server-side reset authority.
 *
 * The token remains unconsumed here. Only viewer_password_reset_complete() consumes it.
 *
 * @param string $token Plaintext reset token from a future explicit confirmation request.
 * @return bool True when reset pre-authentication state was established.
 */
function viewer_password_reset_authorize(string $token): bool
{
    $inspected = viewer_password_reset_inspect($token);
    if ($inspected === null) {
        viewer_password_reset_state_clear();
        return false;
    }
    $context = viewer_password_reset_context(
        $inspected['token_id'],
        $inspected['account_id'],
        $inspected['security_version'],
        $inspected['expires_at'],
    );
    $tokenExpiry = strtotime($inspected['expires_at']);
    if ($context === '' || $tokenExpiry === false || $tokenExpiry < time()) {
        viewer_password_reset_state_clear();
        return false;
    }
    if (!viewer_identity_session_regenerate())
        throw new RuntimeException(
            'Viewer password-reset session rotation failed.',
        );
    viewer_identity_session_set(viewer_password_reset_namespace_key(), [
        'token_id' => $inspected['token_id'],
        'account_id' => $inspected['account_id'],
        'security_version' => $inspected['security_version'],
        'token_expires_at' => $inspected['expires_at'],
        'expires_at' => min(
            $tokenExpiry,
            time() + viewer_password_reset_authorization_lifetime_seconds(),
        ),
        'context' => $context,
    ]);
    return true;
}

/**
 * Parse current viewer password-reset pre-authentication state.
 *
 * @return ?array{token_id:int,account_id:int,security_version:int,token_expires_at:string,expires_at:int,context:string}
 *     Valid reset pre-authentication authority, or null when session state is
 *     absent, expired or invalid.
 */
function viewer_password_reset_state(): ?array
{
    $state = viewer_identity_session_get(viewer_password_reset_namespace_key());
    if (!is_array($state))
        return null;
    $tokenId = (int) ($state['token_id'] ?? 0);
    $accountId = (int) ($state['account_id'] ?? 0);
    $securityVersion = (int) ($state['security_version'] ?? 0);
    $tokenExpiresAt = (string) ($state['token_expires_at'] ?? '');
    $expiresAt = (int) ($state['expires_at'] ?? 0);
    $context = (string) ($state['context'] ?? '');
    if (
        $tokenId <= 0
        || $accountId <= 0
        || $securityVersion <= 0
        || $tokenExpiresAt === ''
        || $expiresAt < time()
        || preg_match('/^[a-f0-9]{64}$/D', $context) !== 1
    ) {
        viewer_password_reset_state_clear();
        return null;
    }
    return [
        'token_id' => $tokenId,
        'account_id' => $accountId,
        'security_version' => $securityVersion,
        'token_expires_at' => $tokenExpiresAt,
        'expires_at' => $expiresAt,
        'context' => $context,
    ];
}

/**
 * Complete one password reset atomically from server-side pre-authentication authority.
 *
 * @param string $newPassword New viewer password.
 * @return array{reset:bool,reason:string} Internal reset result.
 */
function viewer_password_reset_complete(string $newPassword): array
{
    if (!viewer_accounts_enabled())
        return ['reset' => false, 'reason' => 'viewer_disabled'];
    if (!viewer_auth_storage_available())
        return ['reset' => false, 'reason' => 'storage_unavailable'];
    if (!viewer_security_transport_allowed())
        return ['reset' => false, 'reason' => 'secure_transport_required'];
    $state = viewer_password_reset_state();
    if ($state === null)
        return ['reset' => false, 'reason' => 'reset_state_invalid'];
    if (!viewer_password_input_is_acceptable($newPassword))
        return ['reset' => false, 'reason' => 'password_policy'];
    $result = viewer_account_model_transaction(static function () use (
        $newPassword,
        $state,
    ): array {
        $account = viewer_account_model_lock($state['account_id']);
        if (
            !$account
            || !viewer_account_can_authenticate($account)
            || (int) $account['security_version'] !== $state['security_version']
        ) {
            viewer_password_reset_state_clear();
            return ['reset' => false, 'reason' => 'reset_state_invalid'];
        }
        $token = viewer_authentication_model_password_reset_lock(
            $state['token_id'],
        );
        $context = $token
            ? viewer_password_reset_context(
                (int) $token['id'],
                (int) $token['viewer_account_id'],
                (int) $token['security_version'],
                (string) $token['expires_at'],
            )
            : '';
        if (
            !$token
            || !viewer_one_time_token_row_is_usable($token)
            || (int) $token['viewer_account_id'] !== $state['account_id']
            || (int) $token['security_version'] !== $state['security_version']
            || $context === ''
            || !hash_equals($context, $state['context'])
        ) {
            viewer_password_reset_state_clear();
            return ['reset' => false, 'reason' => 'reset_state_invalid'];
        }
        $passwordHash = viewer_password_hash($newPassword);
        $now = now_sql();
        $newSecurityVersion = $state['security_version'] + 1;
        if (!viewer_authentication_model_complete_password_reset(
            $state['account_id'],
            $state['security_version'],
            $passwordHash,
            $newSecurityVersion,
            $now,
        ))
            throw new RuntimeException(
                'Viewer password reset lost the account security-version race.',
            );
        if (!viewer_authentication_model_consume_password_reset(
            $state['token_id'],
            $now,
        ))
            throw new RuntimeException(
                'Viewer password reset token consumption lost a concurrent race.',
            );
        viewer_authentication_model_revoke_after_password_reset(
            $state['account_id'],
            $state['token_id'],
            $now,
        );
        viewer_security_event_record(
            'viewer.password_reset_completed',
            $state['account_id'],
            'success',
            ['security_version' => $newSecurityVersion],
        );
        return ['reset' => true, 'reason' => 'reset_completed'];
    });
    if (!empty($result['reset'])) {
        viewer_password_reset_state_clear();
        viewer_session_clear();
    }
    return $result;
}
