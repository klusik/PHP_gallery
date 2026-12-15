<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/security.php
 * Module Type: Core Module
 *
 * Purpose:
 *   Provides core bootstrap, configuration, helper, security, database, or routing functionality.
 *
 * Responsibilities:
 *   - Support shared project infrastructure
 *   - Keep behavior compatible with existing controllers and services
 *   - Avoid unnecessary coupling to presentation code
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
 *   2026-08-18
 */

declare(strict_types=1);

namespace Gallery\Core;

require_once __DIR__ . '/bootstrap/viewer_identity_context.php';

use Throwable;
use function Gallery\Services\app_setting;
use function Gallery\Services\auth_restore_persistent_login;
use function Gallery\Services\auth_log_schema_unavailable;
use function Gallery\Services\schema_inspection_is_unknown;
use function Gallery\Services\schema_inspection_is_available;
use function Gallery\Services\auth_user_email_schema_status;
use function Gallery\Services\t;

/**
 * Get or create the per-session CSRF token used by admin POST forms.
 *
 * @return string Text result for the caller.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

/**
 * Render the hidden CSRF field for admin forms.
 *
 * @return string Text result for the caller.
 */
function csrf_field(): string
{
    return (
        '<input type="hidden" name="csrf_token" value="'
            . e(csrf_token())
            . '">'
    );
}

/**
 * Abort the request when a POST form does not contain the expected token.
 *
 * @return void No value; performs the documented operation.
 */
function verify_csrf(): void
{
    // Variable $token stores this steps working value.
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (
        $token === ''
        || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token)
    ) {
        http_response_code(400);
        if (security_request_wants_json()) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, private, max-age=0');
            echo json_encode([
                'ok' => false,
                'error' => t('security.invalid_csrf', 'Invalid CSRF token.'),
                'error_code' => 'security.invalid_csrf',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit();
        }
        exit('Invalid CSRF token.');
    }
}

/**
 * Return whether the current security boundary should answer with JSON.
 *
 * Security checks run before most controller-specific response handling. Enhanced
 * Admin mutations must therefore not redirect a fetch request to an HTML login page
 * or emit a plain-text CSRF failure when the caller explicitly requested JSON.
 *
 * @return bool True when the request expects JSON mutation semantics.
 */
function security_request_wants_json(): bool
{
    if (function_exists(__NAMESPACE__ . '\\admin_wants_json')) {
        return admin_wants_json();
    }

    return (
        !empty($_POST['ajax'])
            || !empty($_GET['ajax'])
            || !empty($_POST['panel'])
            || !empty($_GET['panel'])
            || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))
            === 'xmlhttprequest'
            || str_contains(
                strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')),
                'application/json',
            )
    );
}

/**
 * Return the raw administrator remember-cookie value for the current request.
 *
 * @return string Raw cookie value, or an empty string when absent.
 */
function admin_auth_remember_cookie_value(): string
{
    if (!function_exists('Gallery\\Services\\auth_remember_cookie_name')) {
        return '';
    }
    $name = \Gallery\Services\auth_remember_cookie_name();
    $value = $_COOKIE[$name] ?? null;
    return is_string($value) ? $value : '';
}

/**
 * Apply one administrator remember-cookie instruction returned by the auth service.
 *
 * Cookie emission and request-local cookie mirroring belong to the HTTP/session adapter,
 * not the credential service. Invalid instructions fail closed without emitting a header.
 *
 * @param array{name?:string,value?:string,expires_at?:int,path?:string,httponly?:bool,samesite?:string} $instruction Cookie attributes and value supplied by the auth service.
 * @return bool True when the cookie header was emitted.
 */
function admin_auth_apply_remember_cookie_instruction(array $instruction): bool
{
    if (headers_sent()) {
        return false;
    }

    $name = (string) ($instruction['name'] ?? '');
    $expiresAt = (int) ($instruction['expires_at'] ?? 0);
    if (
        $name === ''
        || preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1
        || $expiresAt <= 0
    ) {
        return false;
    }

    $value = (string) ($instruction['value'] ?? '');
    $ok = setcookie($name, $value, [
        'expires' => $expiresAt,
        'path' => (string) ($instruction['path'] ?? '/'),
        'secure' => request_is_https(),
        'httponly' => (bool) ($instruction['httponly'] ?? true),
        'samesite' => (string) ($instruction['samesite'] ?? 'Lax'),
    ]);

    if ($ok) {
        if ($expiresAt <= time() || $value === '') {
            unset($_COOKIE[$name]);
        } else {
            $_COOKIE[$name] = $value;
        }
    }
    return $ok;
}

/**
 * Clear the administrator remember cookie for the current browser.
 *
 * @return void No value; performs the documented operation.
 */
function admin_auth_clear_remember_cookie(): void
{
    if (!function_exists(
        'Gallery\\Services\\auth_remember_cookie_instruction',
    )) {
        return;
    }
    admin_auth_apply_remember_cookie_instruction(
        \Gallery\Services\auth_remember_cookie_instruction('', time() - 3600),
    );
}

/**
 * Issue persistent administrator authority for the current HTTP request.
 *
 * @param int $userId Authenticated administrator identifier.
 *
 * @return void No value; performs the documented operation.
 */
function admin_auth_issue_persistent_login_for_request(int $userId): void
{
    if (!function_exists('Gallery\\Services\\auth_issue_persistent_login')) {
        return;
    }
    $instruction = \Gallery\Services\auth_issue_persistent_login(
        $userId,
        (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
    );
    if (is_array($instruction)) {
        admin_auth_apply_remember_cookie_instruction($instruction);
    }
}

/**
 * Restore administrator identity from the current request remember cookie.
 *
 * @return ?array Restored administrator identity, or null when unavailable/invalid.
 */
function admin_auth_restore_persistent_login_from_request(): ?array
{
    if (
        session_status() !== PHP_SESSION_ACTIVE
        || !function_exists('Gallery\\Services\\auth_restore_persistent_login')
    ) {
        return null;
    }

    $result = \Gallery\Services\auth_restore_persistent_login(
        admin_auth_remember_cookie_value(),
    );
    if (!empty($result['clear_cookie'])) {
        admin_auth_clear_remember_cookie();
    }
    $user = is_array($result['user'] ?? null) ? $result['user'] : null;
    if ($user === null) {
        return null;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) ($user['id'] ?? 0);
    return $user;
}

/**
 * Revoke the current browser's administrator remember credential and clear the cookie.
 *
 * @return void No value; performs the documented operation.
 */
function admin_auth_revoke_current_persistent_login_for_request(): void
{
    try {
        if (function_exists(
            'Gallery\\Services\\auth_revoke_current_persistent_login',
        )) {
            \Gallery\Services\auth_revoke_current_persistent_login(
                admin_auth_remember_cookie_value(),
            );
        }
    } finally {
        admin_auth_clear_remember_cookie();
    }
}

/**
 * Revoke all persistent administrator credentials for one user and clear this browser's cookie.
 *
 * @param int $userId Administrator identifier.
 *
 * @return void No value; performs the documented operation.
 */
function admin_auth_revoke_user_persistent_logins_for_request(int $userId): void
{
    try {
        if (function_exists(
            'Gallery\\Services\\auth_revoke_user_persistent_logins',
        )) {
            \Gallery\Services\auth_revoke_user_persistent_logins($userId);
        }
    } finally {
        admin_auth_clear_remember_cookie();
    }
}

/**
 * Resolve the current request's privacy-safe administrator throttle subject.
 *
 * @return string Privacy-safe throttle subject.
 */
function admin_auth_throttle_visitor_subject_for_request(): string
{
    if (!function_exists('Gallery\\Services\\auth_throttle_visitor_subject')) {
        return '';
    }
    return \Gallery\Services\auth_throttle_visitor_subject(
        (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
    );
}

/**
 * Return the logged-in admin user, or null for anonymous visitors.
 *
 * @return ?array Structured result data for the caller.
 */
function current_user(): ?array
{
    static $cache = false;
    static $cachedUser = null;
    // Never trust a cached Admin identity for delegated sessions.
    // A grant is live only when its database row remains live.
    $supportGrant = null;
    if (is_array($_SESSION ?? null) && array_key_exists('admin_support', $_SESSION)) {
        $supportSession = $_SESSION['admin_support'];
        try {
            require_once __DIR__ . '/models/auth_persistence.php';
            require_once __DIR__ . '/services/auth_persistence.php';
            $supportGrant = is_array($supportSession)
                ? \Gallery\Services\admin_support_validate_session(
                    (int) ($supportSession['grant_id'] ?? 0),
                    (int) ($supportSession['owner_id'] ?? 0),
                    (string) ($supportSession['nonce'] ?? ''),
                )
                : null;
        } catch (\Throwable) {
            // Missing migration, schema uncertainty and DB failures fail closed.
            $supportGrant = null;
        }
        if (
            $supportGrant === null
            || (int) ($_SESSION['user_id'] ?? 0)
                !== (int) $supportGrant['owner_user_id']
        ) {
            unset(
                $_SESSION['admin_support'],
                $_SESSION['user_id'],
                $_SESSION['csrf_token'],
            );
            admin_auth_clear_remember_cookie();
            $cache = true;
            return $cachedUser = null;
        }
    }
    if ($cache !== false) {
        return $cachedUser;
    }
    if (empty($_SESSION['user_id'])) {
        // $restoredUser stores a durable login restored from a hashed database token when PHP session storage expired.
        $restoredUser = admin_auth_restore_persistent_login_from_request();
        if (!$restoredUser) {
            // $cache stores an intermediate value used by the surrounding gallery workflow.
            $cache = true;
            return $cachedUser = null;
        }
    }

    // HTTP/session extraction stays here; optional-email policy and row persistence
    // belong to the existing account service/model owners.
    // Preserve standalone callers of this historical Core entry point.
    require_once __DIR__ . '/models/auth.php';
    require_once __DIR__ . '/services/auth_accounts.php';
    $user = \Gallery\Services\auth_account_session_user(
        (int) $_SESSION['user_id'],
    );

    if ($supportGrant !== null && is_array($user)) {
        $user['support_access'] = true;
        $user['support_grant_id'] = (int) $supportGrant['id'];
        $user['support_expires_at'] = (string) $supportGrant['expires_at'];
    }

    // $cache stores an intermediate value used by the surrounding gallery workflow.
    $cache = true;
    return $cachedUser = $user ?: null;
}

/**
 * Redirect anonymous/non-admin users to the login page.
 *
 * @return void No value; performs the documented operation.
 */
function require_admin(): void
{
    // Variable $user stores this steps working value.
    $user = current_user();
    if (!$user || $user['role'] !== 'admin') {
        // Enhanced mutation requests must not follow an authentication redirect and
        // accidentally parse the HTML login page as their JSON mutation response.
        if (security_request_wants_json()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, private, max-age=0');
            echo json_encode([
                'ok' => false,
                'error' => t(
                    'auth.admin_required',
                    'Admin access is required.',
                ),
                'error_code' => 'auth.admin_required',
                'login_url' => url_for('admin_login', [
                    'return' => current_login_return_target(),
                ]),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit();
        }
        // Preserve the protected URL so successful login resumes the intended admin action.
        redirect_to(url_for('admin_login', [
            'return' => current_login_return_target(),
        ]));
    }
}

/**
 * Emit an authorization refusal without exposing any support-access credential.
 *
 * @param string $code Stable error identifier suitable for JSON consumers.
 * @return void Sends HTTP 403 and terminates the request.
 */
function admin_support_forbid(string $code): void
{
    http_response_code(403);
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $message = t(
        'admin.support.access_denied',
        'Temporary administrator access is unavailable or not permitted.',
    );
    if (security_request_wants_json()) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => false,
            'error' => $message,
            'error_code' => $code,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
    }
    exit();
}

/**
 * Recheck delegated status at the authorization boundary of a request.
 *
 * @return ?array Valid delegated Admin identity, or null for ordinary visitors.
 *     Refuses the request when a present grant has lapsed or failed.
 */
function admin_support_assert_session(): ?array
{
    if (!is_array($_SESSION ?? null) || !array_key_exists('admin_support', $_SESSION)) {
        return null;
    }
    $user = current_user();
    if (
        !is_array($user)
        || empty($user['support_access'])
        || (string) ($user['role'] ?? '') !== 'admin'
    ) {
        admin_support_forbid('auth.support_expired');
    }
    return $user;
}

/**
 * Build a stable anonymous identity for voting without storing raw IP addresses.
 *
 * @return string Text result for the caller.
 */
function visitor_hash(): string
{
    // Variable $secret stores this steps working value.
    $secret = (string) cms_config()['visitor_vote_secret'];
    // Variable $ip stores this steps working value.
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    // Variable $agent stores this steps working value.
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return hash('sha256', $ip . '|' . $agent . '|' . $secret);
}

/**
 * Send conservative browser security headers for normal HTML and asset routes.
 *
 * @return void No value; performs the documented operation.
 */
function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');

    // $page stores an intermediate value used by the surrounding gallery workflow.
    $page = (string) ($_GET['page'] ?? 'home');
    // Viewer and viewer pre-auth session state must never be eligible for anonymous/public response caching.
    // This is intentionally a PHP-session presence check only; cache classification must not query viewer tables.
    $hasViewerSensitiveState =
        isset($_SESSION['viewer_auth'])
        || isset($_SESSION['viewer_registration_activation'])
        || isset($_SESSION['viewer_password_reset'])
        || isset($_SESSION['viewer_csrf_token'])
        || isset($_COOKIE['php_gallery_viewer_remember']);
    // $isAnonymousGet stores an intermediate value used by the surrounding gallery workflow.
    $isAnonymousGet =
        request_method() === 'GET'
        && current_user() === null
        && !$hasViewerSensitiveState;
    // $isPublicHtmlCacheCandidate stores public pages whose rendered HTML depends on DB-backed theme and gallery settings.
    $isPublicHtmlCacheCandidate = in_array(
        $page,
        ['home', 'gallery', 'share', 'tag', 'picture_game'],
        true,
    );
    // $isStaticPublicCacheCandidate stores public routes that do not render gallery-card HTML.
    $isStaticPublicCacheCandidate = in_array(
        $page,
        ['robots', 'sitemap', 'theme_css'],
        true,
    );

    if ($isAnonymousGet && $isPublicHtmlCacheCandidate) {
        // Public gallery pages include theme-controlled HTML classes, for example the horizontal/vertical
        // gallery description layout. Require revalidation so a Theme save is visible on a normal refresh.
        // A public route can still carry session-specific access and capability state.
        header('Cache-Control: private, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('X-Theme-Content-Revision: '
            . (string) app_setting('theme_public_content_revision', '0'));
        return;
    }

    if ($isAnonymousGet && $isStaticPublicCacheCandidate) {
        header(
            'Cache-Control: public, max-age=120, stale-while-revalidate=600',
        );
        return;
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

/**
 * Reject public POST abuse by limiting fast repeated anonymous votes per image.
 *
 * @param int $imageId Image identifier.
 *
 * @return void No value; performs the documented operation.
 */
function verify_vote_rate_limit(int $imageId): void
{
    // $now stores an intermediate value used by the surrounding gallery workflow.
    $now = time();
    // $key stores an intermediate value used by the surrounding gallery workflow.
    $key = 'vote_rate_' . $imageId;
    // $lastVote stores an intermediate value used by the surrounding gallery workflow.
    $lastVote = (int) ($_SESSION[$key] ?? 0);
    if ($lastVote > 0 && ($now - $lastVote) < 2) {
        http_response_code(429);
        header('Content-Type: application/json');
        exit(json_encode([
            'error' => function_exists('Gallery\\Services\\t')
                ? t(
                    'vote.error.too_many_votes',
                    'Too many votes. Try again in a moment.',
                )
                : 'Too many votes. Try again in a moment.',
        ]));
    }
    $_SESSION[$key] = $now;
}

/**
 * Return true when installer/setup functionality has been locked after install.
 *
 * @return bool True when the condition matches.
 */
function cms_setup_is_locked(): bool
{
    require_once __DIR__ . '/services/auth_accounts.php';
    return \Gallery\Services\auth_setup_is_locked();
}

/**
 * Return true when setup has already created at least one administrator.
 *
 * @return bool True when the condition matches.
 */
function cms_admin_user_exists(): bool
{
    require_once __DIR__ . '/models/auth.php';
    require_once __DIR__ . '/services/auth_accounts.php';
    return \Gallery\Services\auth_account_admin_exists();
}

/**
 * Create the one-way installation lock file after the first successful setup.
 * @return void Delegates fixed-path storage to the setup domain service; a storage refusal propagates to the request boundary.
 */
function cms_write_setup_lock(): void
{
    require_once __DIR__ . '/services/auth_accounts.php';
    \Gallery\Services\auth_setup_write_lock();
}
