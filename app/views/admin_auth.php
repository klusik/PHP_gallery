<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_auth.php
 * Module Type: View
 *
 * Purpose:
 *   Renders administrator authentication, account, and reset presentation from
 *   controller-prepared view models.
 *
 * Responsibilities:
 *   - Render administrator login and password-reset pages
 *   - Render account profile, recovery mail, Google login, and OpenAI settings
 *   - Render the stable-restore confirmation page
 *   - Avoid request globals, persistence, and domain-service policy lookups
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
 *   - Translation, escaping, and shared layout renderers are presentation helpers.
 *   - The controller owns request parsing, authentication policy, feature policy,
 *     schema inspection, persistence, redirects, and URL preparation.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Services\t;

/**
 * Render the account's alternate control for the canonical Features preference.
 *
 * @param array{enabled:bool,endpoint:string,csrf_html:string,factory_label:string}
 *     $model Saved state
 *     and authenticated POST destination prepared by the account controller.
 * @return void Emits a compact switch, native contextual help and POST fallback.
 */
function view_render_admin_release_email_settings(array $model): void
{
    $label = t('admin.features.release_email_notifications.label');
    $factory = $model['factory_label'];
    echo '<section id="account-release-email" class="account-release-email">';
    echo '<form method="post" action="' . e($model['endpoint'])
        . '" data-account-release-email data-saving="' . e(t('admin.features.saving'))
        . '" data-saved="' . e(t('admin.features.saved'))
        . '" data-failed="' . e(t('admin.features.save_unknown')) . '">'
        . $model['csrf_html']
        . '<input type="hidden" name="account_action" value="release_email_preference">';
    echo '<div class="account-release-email-row"><label class="account-settings-toggle" title="' . e($factory)
        . '"><input type="checkbox" class="ui-switch" name="release_email_enabled"'
        . ' value="1" aria-description="' . e($factory) . '"'
        . ($model['enabled'] ? ' checked' : '') . '><span>' . e($label)
        . '</span></label>';
    echo '<details class="account-release-help ui-help" data-gallery-media-widget>'
        . '<summary class="ui-help__trigger" aria-label="' . e($label)
        . '" aria-controls="account-release-email-help">?</summary>'
        . '<div id="account-release-email-help" class="ui-help__panel" data-gallery-media-panel>'
        . '<p>' . e(t('admin.features.release_email_notifications.description')) . '</p>'
        . '</div></details></div>';
    echo '<span class="ui-feedback" data-ui-state="info" role="status"'
        . ' aria-live="polite" data-release-email-status></span>'
        . '<a class="ui-button ui-button--quiet" hidden data-release-email-reload href="'
        . e($model['endpoint'])
        . '#account-release-email">' . e(t('admin.features.reload_state')) . '</a>'
        . '<button type="submit" class="ui-button" data-release-email-save>'
        . e(t('admin.features.save')) . '</button></form></section>';
}

/**
 * Render administrator login.
 *
 * @param array<string,mixed> $viewModel Controller-prepared login presentation state.
 * @return void Emits the login page.
 */
function view_render_admin_login(array $viewModel): void
{
    render_header(t('admin.auth.login_title'));
    foreach ((array) ($viewModel['notices'] ?? []) as $notice) {
        if ((string) $notice !== '') {
            echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">'
                . e((string) $notice) . '</div>';
        }
    }
    $error = (string) ($viewModel['error'] ?? '');
    if ($error !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert">'
            . e($error) . '</div>';
    }

    echo
        '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
            . e(t('admin.auth.login_title'))
            . '</h1><form method="post" class="form-grid">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="return" value="'
            . e((string) ($viewModel['return_target'] ?? ''))
            . '">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="admin-login-identifier">'
            . e(t('admin.auth.username_or_email'))
            . '</label><input class="ui-field__control" id="admin-login-identifier"'
            . ' name="identifier" required autocomplete="username"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="admin-login-password">'
            . e(t('admin.auth.password'))
            . '</label><input class="ui-field__control" id="admin-login-password"'
            . ' name="password" type="password" required autocomplete="current-password"></div>';
    if (!empty($viewModel['remember_ready'])) {
        echo
            '<label class="account-settings-toggle">'
                . '<input type="checkbox" class="ui-switch" name="remember_login" value="1"'
                . (
                    !empty($viewModel['remember_default_checked'])
                        ? ' checked'
                        : ''
                )
                . ' aria-labelledby="admin-login-remember-label"'
                . ' aria-describedby="admin-login-remember-description">'
                . ' <span><strong id="admin-login-remember-label">'
                . e(t('admin.auth.keep_signed_in', 'Keep me signed in'))
                . '</strong><small id="admin-login-remember-description">'
                . e(t(
                    'admin.auth.keep_signed_in_help',
                    'Uses a hashed browser token so the admin session can survive normal shared-host PHP session cleanup.',
                ))
                . '</small></span></label>';
    } elseif (!empty($viewModel['show_remember_schema_unknown'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'admin.auth.remember_schema_unknown',
                    'Persistent login is temporarily disabled because its database schema could not be verified. Ordinary session login remains available.',
                ))
                . '</p>';
    }
    echo
        '<button type="submit" class="ui-button">'
            . e(t('admin.auth.login_button'))
            . '</button></form>';
    if (!empty($viewModel['google_ready'])) {
        echo
            '<div class="admin-google-login-choice"><span>'
                . e(t('admin.auth.or', 'or'))
                . '</span><a class="ui-button ui-button--secondary" href="'
                . e((string) ($viewModel['google_login_url'] ?? ''))
                . '">'
                . e(t(
                    'admin.google.continue_with_google',
                    'Continue with Google',
                ))
                . '</a></div>';
    } elseif (!empty($viewModel['show_google_schema_unknown'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'admin.google.schema_unknown',
                    'Google login is temporarily disabled because its identity-link schema could not be verified.',
                ))
                . '</p>';
    }
    echo
        '<p><a class="ui-button ui-button--quiet" href="'
            . e((string) ($viewModel['forgot_password_url'] ?? ''))
            . '">'
            . e(t('admin.auth.forgot_password_link'))
            . '</a></p></section>';
    render_footer();
}

/**
 * Render the administrator password-reset request form.
 *
 * @param array<string,mixed> $viewModel Controller-prepared reset-request state.
 * @return void Renders the password-reset request form.
 */
function view_render_admin_forgot_password(array $viewModel): void
{
    render_header(t('admin.auth.forgot_password_title'));
    $notice = (string) ($viewModel['notice'] ?? '');
    if ($notice !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">'
            . e($notice) . '</div>';
    }
    echo
        '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
            . e(t('admin.auth.forgot_password_title'))
            . '</h1>';
    echo '<p class="muted">' . e(t('admin.auth.forgot_password_help')) . '</p>';
    echo
        '<form method="post" class="form-grid">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="admin-recovery-identifier">'
            . e(t('admin.auth.username_or_recovery_email'))
            . '</label><input class="ui-field__control" id="admin-recovery-identifier"'
            . ' name="identifier" required autocomplete="username"></div>';
    echo
        '<button type="submit" class="ui-button">'
            . e(t('admin.auth.request_reset_link'))
            . '</button></form>';
    echo
        '<p><a class="ui-button ui-button--quiet" href="'
            . e((string) ($viewModel['login_url'] ?? ''))
            . '">'
            . e(t('admin.auth.back_to_login'))
            . '</a></p></section>';
    render_footer();
}

/**
 * Render one administrator password-reset page state.
 *
 * @param array<string,mixed> $viewModel Controller-prepared reset state.
 * @return void Emits the selected reset page state.
 */
function view_render_admin_reset_password(array $viewModel): void
{
    render_header(t('admin.auth.reset_password_title'));
    $state = (string) ($viewModel['state'] ?? 'form');

    if ($state === 'schema_unavailable') {
        echo
            '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
                . e(t('admin.auth.reset_password_title'))
                . '</h1><div class="ui-feedback" data-ui-state="warning">'
                . e(t(
                    'admin.auth.schema_temporarily_unavailable',
                    'Authentication storage is temporarily unavailable. Try again after the database/schema inspection issue is resolved.',
                ))
                . '</div></section>';
        render_footer();
        return;
    }

    if ($state === 'invalid') {
        echo
            '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
                . e(t('admin.auth.reset_password_title'))
                . '</h1><div class="ui-feedback" data-ui-state="warning">'
                . e(t('admin.auth.reset_link_invalid'))
                . '</div>';
        echo
            '<p><a class="ui-button ui-button--secondary" href="'
                . e((string) ($viewModel['forgot_password_url'] ?? ''))
                . '">'
                . e(t('admin.auth.request_new_reset_link'))
                . '</a></p></section>';
        render_footer();
        return;
    }

    $error = (string) ($viewModel['error'] ?? '');
    if ($error !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert">'
            . e($error) . '</div>';
    }
    echo
        '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
            . e(t('admin.auth.reset_password_title'))
            . '</h1>';
    echo
        '<p class="muted">'
            . e(t('admin.auth.set_new_password_for', [
                'username' => (string) ($viewModel['username'] ?? ''),
            ]))
            . '</p>';
    echo
        '<form method="post" class="form-grid">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="selector" value="'
            . e((string) ($viewModel['selector'] ?? ''))
            . '">';
    echo
        '<input type="hidden" name="token" value="'
            . e((string) ($viewModel['token'] ?? ''))
            . '">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="admin-reset-password">'
            . e(t('admin.auth.new_password'))
            . '</label><input class="ui-field__control" id="admin-reset-password"'
            . ' name="new_password" type="password" required minlength="8" autocomplete="new-password"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="admin-reset-password-confirmation">'
            . e(t('admin.auth.confirm_new_password'))
            . '</label><input class="ui-field__control" id="admin-reset-password-confirmation"'
            . ' name="confirm_password" type="password" required minlength="8" autocomplete="new-password"></div>';
    echo
        '<button type="submit" class="ui-button">'
            . e(t('admin.auth.save_new_password'))
            . '</button></form></section>';
    render_footer();
}

/**
 * Render administrator account settings.
 *
 * @param array{user:array{id:int|string,username:string,role:string,email?:string|null,
 *     support_access?:bool},notices:list<string>,error:string,csrf_html:string,
 *     site_name:string,central_settings_url:string,support_access_url:string,
 *     app_link_devices_url:string,account_email:string,account_url:string,
 *     release_email_enabled:bool,release_email_factory_label:string,
 *     email_schema_available:bool,email_schema_unknown:bool,
 *     reset_settings:array{enabled:bool,transport:string,from_email:string,
 *     from_name:string,token_lifetime_minutes:int,smtp_host:string,smtp_port:int,
 *     smtp_encryption:string,smtp_username:string,smtp_password:string},reset_ready:bool,
 *     google_ready:bool,google_status:string,google_redirect_uri:string,
 *     google_linked_account:array<string,scalar|null>|null,google_link_url:string,
 *     openai_feature_enabled:bool,openai_schema_ready:bool,openai_ready:bool,
 *     openai_image_input_column_ready:bool,openai_enabled:bool,
 *     openai_allow_image_input:bool,openai_key_hint:string,openai_model:string,
 *     openai_models:array<string,array{label:string,badge:string,description:string}>}
 *     $viewModel Controller-prepared account presentation state.
 * @return void Emits account settings and their available actions.
 */
function view_render_admin_account(array $viewModel): void
{
    $user = (array) ($viewModel['user'] ?? []);
    $resetSettings = (array) ($viewModel['reset_settings'] ?? []);
    $googleLinkedAccount = is_array($viewModel['google_linked_account'] ?? null)
        ? $viewModel['google_linked_account']
        : null;
    $openaiModels = (array) ($viewModel['openai_models'] ?? []);
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    $resetReady = !empty($viewModel['reset_ready']);
    $googleReady = !empty($viewModel['google_ready']);
    $openaiReady = !empty($viewModel['openai_ready']);
    $openaiSchemaReady = !empty($viewModel['openai_schema_ready']);

    render_header(t('admin.account.title'));
    foreach ((array) ($viewModel['notices'] ?? []) as $notice) {
        if ((string) $notice !== '') {
            echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">'
                . e((string) $notice) . '</div>';
        }
    }
    $error = (string) ($viewModel['error'] ?? '');
    if ($error !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert">'
            . e($error) . '</div>';
    }

    echo '<section class="panel account-settings-page ui-surface ui-surface--flat">';
    echo '<header class="account-settings-hero">';
    echo
        '<div><p class="account-settings-kicker">'
            . e(t('admin.account.kicker'))
            . '</p><h1>'
            . e(t('admin.account.title'))
            . '</h1><p class="muted">'
            . e(t('admin.account.description'))
            . '</p></div>';
    echo
        '<div class="nav"><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['central_settings_url'] ?? ''))
            . '">'
            . e(t(
                'admin.settings.open_centralized',
                'Open centralized settings',
            ))
            . '</a><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['support_access_url'] ?? ''))
            . '">'
            . e(t(
                'admin.support.title',
                'Temporary admin access',
            ))
            . '</a>';
    $appLinkDevicesUrl = (string) ($viewModel['app_link_devices_url'] ?? '');
    if ($appLinkDevicesUrl !== '') {
        echo '<a class="ui-button ui-button--secondary" href="' . e($appLinkDevicesUrl) . '">'
            . e(t('app_linking.devices.title', 'Connected applications')) . '</a>';
    }
    echo '</div>';
    echo
        '<div class="account-settings-status ui-feedback" data-ui-state="'
            . ($resetReady ? 'info' : 'warning')
            . '">';
    echo
        '<span class="account-settings-status-label">'
            . e(t('admin.account.password_reset'))
            . '</span>';
    echo
        '<strong>'
            . e(
                $resetReady
                    ? t('admin.account.status_ready')
                    : t('admin.account.status_needs_setup'),
            )
            . '</strong>';
    echo
        '<small>'
            . e(
                $resetReady
                    ? t('admin.account.status_ready_help')
                    : t('admin.account.status_needs_setup_help'),
            )
            . '</small>';
    echo '</div></header>';
    echo '<div class="account-settings-grid">';

    echo '<article class="ui-surface ui-surface--translucent account-settings-card account-profile-settings">';
    echo
        '<div class="account-settings-card-header"><div><h2>'
            . e(t('admin.account.profile_title'))
            . '</h2><p class="muted">'
            . e(t('admin.account.profile_description'))
            . '</p></div></div>';
    echo
        '<form method="post" class="form-grid account-settings-form">'
            . $csrfHtml;
    echo '<input type="hidden" name="account_action" value="profile">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-username">'
            . e(t('admin.account.username'))
            . '</label><input class="ui-field__control" id="account-username"'
            . ' name="username" required autocomplete="username" value="'
            . e((string) ($user['username'] ?? ''))
            . '"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-email">'
            . e(t('admin.account.recovery_email'))
            . '</label><input class="ui-field__control" id="account-email"'
            . ' name="email" type="email" autocomplete="email" value="'
            . e((string) ($viewModel['account_email'] ?? ''))
            . '" placeholder="admin@example.com" aria-describedby="account-email-description"'
            . (!empty($viewModel['email_schema_available']) ? '' : ' disabled')
            . '><p class="ui-field__description" id="account-email-description">';
    if (!empty($viewModel['email_schema_available'])) {
        echo e(t('admin.account.recovery_email_help'));
    } elseif (!empty($viewModel['email_schema_unknown'])) {
        echo e(t(
            'admin.auth.schema_temporarily_unavailable',
            'Authentication storage is temporarily unavailable. Try again after the database/schema inspection issue is resolved.',
        ));
    } else {
        echo e(t(
            'admin.auth.password_reset_migration_required',
            'Password reset storage is not installed yet. Apply the pending database migration before using password reset.',
        ));
    }
    echo '</p></div>';
    echo
        '<div class="account-settings-callout ui-feedback" data-ui-state="info"><strong>'
            . e(t('admin.account.before_save'))
            . '</strong> '
            . e(t('admin.account.before_save_help'))
            . '</div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-current-password">'
            . e(t('admin.account.current_password'))
            . '</label><input class="ui-field__control" id="account-current-password"'
            . ' name="current_password" type="password" required autocomplete="current-password"></div>';
    echo '<div class="account-settings-two-column">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-new-password">'
            . e(t('admin.account.new_password'))
            . '</label><input class="ui-field__control" id="account-new-password"'
            . ' name="new_password" type="password" autocomplete="new-password" placeholder="'
            . e(t('admin.account.new_password_placeholder'))
            . '"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-password-confirmation">'
            . e(t('admin.account.confirm_new_password'))
            . '</label><input class="ui-field__control" id="account-password-confirmation"'
            . ' name="confirm_password" type="password" autocomplete="new-password" placeholder="'
            . e(t('admin.account.confirm_new_password_placeholder'))
            . '"></div>';
    echo '</div>';
    echo
        '<p class="ui-field__description">'
            . e(t('admin.account.password_optional_help'))
            . '</p>';
    echo
        '<div class="account-settings-actions"><button type="submit" class="ui-button">'
            . e(t('admin.account.save_account'))
            . '</button></div></form>';
    view_render_admin_release_email_settings([
        'enabled' => !empty($viewModel['release_email_enabled']),
        'endpoint' => (string) ($viewModel['account_url'] ?? ''),
        'csrf_html' => $csrfHtml,
        'factory_label' => (string) ($viewModel['release_email_factory_label'] ?? ''),
    ]);
    echo '</article>';

    echo '<article class="ui-surface ui-surface--translucent account-settings-card">';
    echo
        '<div class="account-settings-card-header"><div><h2>'
            . e(t('admin.account.reset_email_title'))
            . '</h2><p class="muted">'
            . e(t('admin.account.reset_email_description'))
            . '</p></div></div>';
    echo '<div class="account-settings-readiness ui-feedback" data-ui-state="'
        . ($resetReady ? 'info' : 'warning') . '">';
    echo
        '<strong>'
            . e(t('admin.account.recovery_status'))
            . '</strong> '
            . e(
                $resetReady
                    ? t('admin.account.recovery_status_ready')
                    : t('admin.account.recovery_status_incomplete'),
            )
            . '</div>';
    echo
        '<form method="post" class="form-grid account-settings-form account-settings-reset-form">'
            . $csrfHtml;
    echo
        '<input type="hidden" name="account_action" value="password_reset_settings">';
    echo
        '<label class="account-settings-toggle">'
            . '<input type="checkbox" class="ui-switch" name="password_reset_enabled" value="1"'
            . (!empty($resetSettings['enabled']) ? ' checked' : '')
            . ' aria-labelledby="account-reset-enabled-label"'
            . ' aria-describedby="account-reset-enabled-description">'
            . ' <span><strong id="account-reset-enabled-label">'
            . e(t('admin.account.enable_reset_emails'))
            . '</strong><small id="account-reset-enabled-description">'
            . e(t('admin.account.enable_reset_emails_help'))
            . '</small></span></label>';
    echo '<div class="account-settings-two-column">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-reset-transport">'
            . e(t('admin.account.mail_transport'))
            . '</label><select class="ui-field__control" id="account-reset-transport"'
            . ' name="password_reset_transport"><option value="php_mail"'
            . (
                ($resetSettings['transport'] ?? '') === 'php_mail'
                    ? ' selected'
                    : ''
            )
            . '>'
            . e(t('admin.account.transport_php_mail'))
            . '</option><option value="smtp"'
            . (
                ($resetSettings['transport'] ?? '') === 'smtp'
                    ? ' selected'
                    : ''
            )
            . '>'
            . e(t('admin.account.transport_smtp'))
            . '</option></select></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-reset-lifetime">'
            . e(t('admin.account.reset_link_lifetime'))
            . '</label><input class="ui-field__control" id="account-reset-lifetime"'
            . ' name="password_reset_token_lifetime_minutes" type="number" min="15" max="1440" step="1" value="'
            . e((string) ($resetSettings['token_lifetime_minutes'] ?? ''))
            . '"></div>';
    echo '</div>';
    echo '<div class="account-settings-two-column">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-reset-sender-email">'
            . e(t('admin.account.sender_email'))
            . '</label><input class="ui-field__control" id="account-reset-sender-email"'
            . ' name="password_reset_from_email" type="email" autocomplete="email" value="'
            . e((string) ($resetSettings['from_email'] ?? ''))
            . '" placeholder="no-reply@example.com"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-reset-sender-name">'
            . e(t('admin.account.sender_name'))
            . '</label><input class="ui-field__control" id="account-reset-sender-name"'
            . ' name="password_reset_from_name" value="'
            . e((string) ($resetSettings['from_name'] ?? ''))
            . '" placeholder="'
            . e((string) ($viewModel['site_name'] ?? ''))
            . '"></div>';
    echo '</div>';
    echo
        '<details class="account-settings-details ui-disclosure" open><summary class="ui-disclosure__summary">'
            . e(t('admin.account.smtp_settings'))
            . '</summary><div class="ui-disclosure__body">';
    echo
        '<p class="ui-field__description">'
            . e(t('admin.account.smtp_help'))
            . '</p>';
    echo '<div class="account-settings-two-column">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-smtp-host">'
            . e(t('admin.account.smtp_host'))
            . '</label><input class="ui-field__control" id="account-smtp-host"'
            . ' name="password_reset_smtp_host" value="'
            . e((string) ($resetSettings['smtp_host'] ?? ''))
            . '" placeholder="smtp.example.com"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-smtp-port">'
            . e(t('admin.account.smtp_port'))
            . '</label><input class="ui-field__control" id="account-smtp-port"'
            . ' name="password_reset_smtp_port" type="number" min="1" max="65535" step="1" value="'
            . e((string) ($resetSettings['smtp_port'] ?? ''))
            . '"></div>';
    echo '</div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-smtp-encryption">'
            . e(t('admin.account.smtp_encryption'))
            . '</label><select class="ui-field__control" id="account-smtp-encryption"'
            . ' name="password_reset_smtp_encryption"><option value="tls"'
            . (
                ($resetSettings['smtp_encryption'] ?? '') === 'tls'
                    ? ' selected'
                    : ''
            )
            . '>STARTTLS</option><option value="ssl"'
            . (
                ($resetSettings['smtp_encryption'] ?? '') === 'ssl'
                    ? ' selected'
                    : ''
            )
            . '>'
            . e(t('admin.account.smtp_implicit_tls'))
            . '</option><option value="none"'
            . (
                ($resetSettings['smtp_encryption'] ?? '') === 'none'
                    ? ' selected'
                    : ''
            )
            . '>'
            . e(t('admin.common.none'))
            . '</option></select></div>';
    echo '<div class="account-settings-two-column">';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-smtp-username">'
            . e(t('admin.account.smtp_username'))
            . '</label><input class="ui-field__control" id="account-smtp-username"'
            . ' name="password_reset_smtp_username" autocomplete="username" value="'
            . e((string) ($resetSettings['smtp_username'] ?? ''))
            . '"></div>';
    echo
        '<div class="ui-field">'
            . '<label class="ui-field__label" for="account-smtp-password">'
            . e(t('admin.account.smtp_password'))
            . '</label><input class="ui-field__control" id="account-smtp-password"'
            . ' name="password_reset_smtp_password" type="password" autocomplete="new-password" placeholder="'
            . e(
                !empty($resetSettings['smtp_password'])
                    ? t('admin.account.smtp_password_placeholder_keep')
                    : '',
            )
            . '"></div>';
    echo '</div>';
    echo '<input type="hidden" name="keep_existing_smtp_password" value="1">';
    echo
        '<p class="ui-field__description">'
            . e(t('admin.account.smtp_password_help'))
            . '</p>';
    echo '</div></details>';
    echo
        '<div class="account-settings-actions"><button type="submit" class="ui-button">'
            . e(t('admin.account.save_reset_settings'))
            . '</button></div></form>';
    echo '<form method="post" class="account-settings-test-form">' . $csrfHtml;
    echo
        '<input type="hidden" name="account_action" value="password_reset_test_email">';
    echo
        '<div><strong>'
            . e(t('admin.account.delivery_test'))
            . '</strong><p class="muted">'
            . e(t('admin.account.delivery_test_help'))
            . '</p></div>';
    echo
        '<button type="submit" class="ui-button ui-button--secondary">'
            . e(t('admin.account.send_test_email'))
            . '</button></form></article>';

    echo '<article class="ui-surface ui-surface--translucent account-settings-card account-google-settings-card">';
    echo
        '<div class="account-settings-card-header"><div><h2>'
            . e(t('admin.google.profile_title', 'Google login'))
            . '</h2><p class="muted">'
            . e(t(
                'admin.google.profile_description',
                'Optional Google sign-in for this admin account. Password login remains available.',
            ))
            . '</p></div></div>';
    echo
        '<div class="account-settings-readiness ui-feedback" data-ui-state="'
            . ($googleReady ? 'info' : 'warning')
            . '">';
    echo '<strong>' . e(t('admin.google.status', 'Status')) . '</strong> ';
    $googleStatus = (string) ($viewModel['google_status'] ?? 'ready_to_link');
    if ($googleStatus === 'schema_unknown') {
        echo e(t(
            'admin.google.schema_unknown',
            'Google login storage could not be inspected. Linking and Google sign-in are temporarily disabled until the database/schema inspection issue is resolved.',
        ));
    } elseif ($googleStatus === 'migration_required') {
        echo e(t(
            'admin.google.status_migration_required',
            'Database migration required before Google login can be configured.',
        ));
    } elseif ($googleStatus === 'config_required') {
        echo e(t(
            'admin.google.status_config_required',
            'Add Google OAuth client ID and secret to config.php before linking accounts.',
        ));
    } elseif ($googleStatus === 'linked') {
        echo e(t('admin.google.status_linked', 'Linked and ready for login.'));
    } else {
        echo e(t(
            'admin.google.status_ready_to_link',
            'Configured. Link this profile to a Google account before using Google login.',
        ));
    }
    echo '</div>';
    echo
        '<p class="ui-field__description"><strong>'
            . e(t('admin.google.callback_url', 'Authorized redirect URI'))
            . ':</strong> <code>'
            . e((string) ($viewModel['google_redirect_uri'] ?? ''))
            . '</code></p>';
    if ($googleLinkedAccount) {
        echo
            '<div class="account-settings-callout ui-feedback" data-ui-state="info"><strong>'
                . e(t('admin.google.linked_account', 'Linked Google account'))
                . '</strong> '
                . e(
                    trim((string) ($googleLinkedAccount['email'] ?? '')) !== ''
                        ? (string) $googleLinkedAccount['email']
                        : t(
                            'admin.google.linked_account_no_email',
                            'Google account is linked without a stored email.',
                        ),
                )
                . '</div>';
        if (!empty($googleLinkedAccount['name'])) {
            echo
                '<p class="ui-field__description">'
                    . e(t('admin.google.linked_name', 'Google display name'))
                    . ': '
                    . e((string) $googleLinkedAccount['name'])
                    . '</p>';
        }
        echo
            '<form method="post" class="form-grid account-settings-form account-settings-google-form">'
                . $csrfHtml;
        echo
            '<input type="hidden" name="account_action" value="google_disconnect">';
        echo
            '<div class="ui-field">'
                . '<label class="ui-field__label" for="account-google-password">'
                . e(t('admin.account.current_password'))
                . '</label><input class="ui-field__control" id="account-google-password"'
                . ' name="current_password" type="password" required autocomplete="current-password"></div>';
        echo
            '<div class="account-settings-actions"><button type="submit" class="ui-button ui-button--secondary">'
                . e(t('admin.google.disconnect', 'Disconnect Google account'))
                . '</button></div></form>';
    } elseif ($googleReady) {
        echo
            '<p class="ui-field__description">'
                . e(t(
                    'admin.google.link_help',
                    'Linking must be started while you are logged in with your normal admin password. After that, Google login will accept only this linked Google account.',
                ))
                . '</p>';
        echo
            '<div class="account-settings-actions"><a class="ui-button" href="'
                . e((string) ($viewModel['google_link_url'] ?? ''))
                . '">'
                . e(t('admin.google.link_button', 'Link Google account'))
                . '</a></div>';
    }
    echo '</article>';

    if (!empty($viewModel['openai_feature_enabled'])) {
        echo
            '<article class="ui-surface ui-surface--translucent account-settings-card account-openai-settings-card">';
        echo
            '<div class="account-settings-card-header"><div><h2>'
                . e(t('admin.openai.profile_title', 'OpenAI text assistance'))
                . '</h2><p class="muted">'
                . e(t(
                    'admin.openai.profile_description',
                    'Optional profile-level API access for gallery description drafts and text cleanup.',
                ))
                . '</p></div></div>';
        echo
            '<div class="account-settings-readiness ui-feedback" data-ui-state="'
                . ($openaiReady ? 'info' : 'warning')
                . '">';
        echo '<strong>' . e(t('admin.openai.status', 'Status')) . '</strong> ';
        if (!$openaiSchemaReady) {
            echo e(t(
                'admin.openai.status_migration_required',
                'Database migration required before this optional feature can be configured.',
            ));
        } elseif ($openaiReady) {
            echo e(t(
                'admin.openai.status_ready',
                'Enabled and ready for this account.',
            ));
        } else {
            echo e(t(
                'admin.openai.status_disabled',
                'Disabled. Gallery editors will not show AI controls.',
            ));
        }
        echo '</div>';
        if ($openaiSchemaReady) {
            $openaiModel = (string) ($viewModel['openai_model'] ?? '');
            $openaiKeyHint = (string) ($viewModel['openai_key_hint'] ?? '');
            echo
                '<form method="post" class="form-grid account-settings-form account-settings-openai-form">'
                    . $csrfHtml;
            echo
                '<input type="hidden" name="account_action" value="openai_text_settings">';
            echo
                '<label class="account-settings-toggle">'
                    . '<input type="checkbox" class="ui-switch" name="openai_text_enabled" value="1"'
                    . (!empty($viewModel['openai_enabled']) ? ' checked' : '')
                    . ' aria-labelledby="account-openai-enabled-label"'
                    . ' aria-describedby="account-openai-enabled-description">'
                    . ' <span><strong id="account-openai-enabled-label">'
                    . e(t(
                        'admin.openai.enable',
                        'Enable OpenAI text assistance',
                    ))
                    . '</strong><small id="account-openai-enabled-description">'
                    . e(t(
                        'admin.openai.enable_help',
                        'When enabled and a key is saved, selected editors can request reviewable AI text suggestions.',
                    ))
                    . '</small></span></label>';
            if ($openaiKeyHint !== '') {
                echo
                    '<p class="account-settings-key-status ui-feedback" data-ui-state="info"><strong>'
                        . e(t('admin.openai.saved_key', 'Saved key'))
                        . ':</strong> '
                        . e($openaiKeyHint)
                        . '</p>';
            }
            echo '<div class="account-settings-two-column">';
            echo
                '<div class="ui-field">'
                    . '<label class="ui-field__label" for="account-openai-key">'
                    . e(t('admin.openai.api_key', 'OpenAI API key'))
                    . '</label><input class="ui-field__control" id="account-openai-key"'
                    . ' name="openai_text_api_key" type="password" autocomplete="new-password" placeholder="'
                    . e(
                        $openaiKeyHint !== ''
                            ? t(
                                'admin.openai.api_key_placeholder_keep',
                                'Leave blank to keep the saved key',
                            )
                            : t(
                                'admin.openai.api_key_placeholder_new',
                                'sk-...',
                            ),
                    )
                    . '"></div>';
            echo
                '<div class="ui-field">'
                    . '<label class="ui-field__label" for="account-openai-model">'
                    . e(t('admin.openai.model', 'Model'))
                    . '</label><select class="ui-field__control" id="account-openai-model"'
                    . ' name="openai_text_model">';
            foreach ($openaiModels as $modelId => $modelInfo) {
                echo
                    '<option value="'
                        . e((string) $modelId)
                        . '"'
                        . (
                            $openaiModel === (string) $modelId
                                ? ' selected'
                                : ''
                        )
                        . '>'
                        . e((string) ($modelInfo['label'] ?? $modelId))
                        . '</option>';
            }
            echo '</select></div>';
            echo '</div>';
            echo
                '<p class="ui-field__description">'
                    . e(t(
                        'admin.openai.api_key_help',
                        'The key is encrypted before database storage. It is never shown again and is never written to admin logs.',
                    ))
                    . '</p>';
            echo
                '<ul class="account-openai-model-list ui-list" aria-label="'
                    . e(t(
                        'admin.openai.model_choices',
                        'Available OpenAI models',
                    ))
                    . '">';
            foreach ($openaiModels as $modelId => $modelInfo) {
                $isSelected = $openaiModel === (string) $modelId;
                echo
                    '<li class="account-openai-model-card ui-surface'
                        . ($isSelected ? ' ui-surface--subtle' : ' ui-surface--flat') . '"'
                        . ($isSelected ? ' aria-current="true"' : '')
                        . '>';
                echo
                    '<div><strong>'
                        . e((string) ($modelInfo['label'] ?? $modelId))
                        . '</strong><code>'
                        . e((string) $modelId)
                        . '</code></div>';
                echo
                    '<span class="ui-chip-badge" data-ui-state="neutral">'
                        . e((string) ($modelInfo['badge'] ?? ''))
                        . '</span>';
                echo
                    '<p>'
                        . e((string) ($modelInfo['description'] ?? ''))
                        . '</p>';
                echo '</li>';
            }
            echo '</ul>';
            echo
                '<p class="ui-field__description">'
                    . e(t(
                        'admin.openai.model_help',
                        'Default: GPT-5.4 mini. You can change this later without changing gallery data.',
                    ))
                    . '</p>';
            echo
                '<label class="account-settings-toggle">'
                    . '<input type="checkbox" class="ui-switch" name="openai_text_allow_image_input"'
                    . ' value="1" aria-labelledby="account-openai-thumbnail-label"'
                    . ' aria-describedby="account-openai-thumbnail-description"'
                    . (
                        !empty($viewModel['openai_allow_image_input'])
                            ? ' checked'
                            : ''
                    )
                    . (
                        !empty($viewModel['openai_image_input_column_ready'])
                            ? ''
                            : ' disabled'
                    )
                    . '> <span><strong id="account-openai-thumbnail-label">'
                    . e(t(
                        'admin.openai.enable_image_input',
                        'Allow AI tools to send small image thumbnails to OpenAI',
                    ))
                    . '</strong><small id="account-openai-thumbnail-description">'
                    . e(
                        !empty($viewModel['openai_image_input_column_ready'])
                            ? t(
                                'admin.openai.enable_image_input_help',
                                'Default off. When enabled, photo and gallery AI actions may send small generated thumbnails, not originals, to describe visible content.',
                            )
                            : t(
                                'admin.openai.enable_image_input_help_migration',
                                'Apply the latest database migration to save this optional thumbnail-consent setting.',
                            ),
                    )
                    . '</small></span></label>';
            if ($openaiKeyHint !== '') {
                echo
                    '<label class="account-settings-toggle"><input type="checkbox" name="openai_text_clear_key" value="1"> <span><strong>'
                        . e(t('admin.openai.clear_key', 'Clear saved API key'))
                        . '</strong><small>'
                        . e(t(
                            'admin.openai.clear_key_help',
                            'This disables OpenAI text assistance unless a new key is saved.',
                        ))
                        . '</small></span></label>';
            }
            echo
                '<div class="account-settings-callout ui-feedback" data-ui-state="info"><strong>'
                    . e(t('admin.account.before_save'))
                    . '</strong> '
                    . e(t('admin.account.before_save_help'))
                    . '</div>';
            echo
                '<div class="ui-field">'
                    . '<label class="ui-field__label" for="account-openai-password">'
                    . e(t('admin.openai.current_password', 'Current password'))
                    . '</label><input class="ui-field__control" id="account-openai-password"'
                    . ' name="current_password" type="password" required autocomplete="current-password"></div>';
            echo
                '<div class="account-settings-actions"><button type="submit" class="ui-button">'
                    . e(t('admin.openai.save_settings', 'Save OpenAI settings'))
                    . '</button></div></form>';
        }
        echo '</article>';
    }

    echo '</div></section>';
    render_footer();
}

/**
 * Render the stable-release restore confirmation page.
 *
 * @param array<string,mixed> $viewModel Controller-prepared reset presentation state.
 * @return void Renders the stable-release restore confirmation.
 */
function view_render_admin_stable_reset(array $viewModel): void
{
    render_header(t('admin.reset.title'));
    echo
        '<header class="admin-update-hero"><h1>'
            . e(t('admin.reset.title'))
            . '</h1><nav class="nav">';
    echo
        '<a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['dashboard_url'] ?? ''))
            . '">'
            . e(t('admin.common.back_to_dashboard'))
            . '</a>';
    echo
        '<a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['updates_url'] ?? ''))
            . '">'
            . e(t('admin.reset.open_updates'))
            . '</a>';
    echo '</nav></header>';
    $notice = (string) ($viewModel['notice'] ?? '');
    if ($notice !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">'
            . e($notice) . '</div>';
    }
    $error = (string) ($viewModel['error'] ?? '');
    if ($error !== '') {
        echo
            '<div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert">'
                . e(t('admin.reset.failed_value', ['error' => $error]))
                . '</div>';
    }
    echo
        '<section class="ui-surface ui-surface--subtle"><h2>'
            . e(t('admin.reset.restore_stable_title'))
            . '</h2>';
    echo '<p>' . e(t('admin.reset.restore_stable_description')) . '</p>';
    echo '<p class="muted">' . e(t('admin.reset.restore_stable_help')) . '</p>';
    echo
        '<form method="post" class="form-grid">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<button type="submit" class="ui-button ui-button--danger">'
            . e(t('admin.reset.button'))
            . '</button>';
    echo '</form></section>';
    render_footer();
}
