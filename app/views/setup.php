<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/setup.php
 * Module Type: View
 *
 * Purpose:
 *   Renders setup wizard pages from controller-prepared presentation data.
 *
 * Responsibilities:
 *   - Render locked setup states
 *   - Render the initial administrator account form
 *   - Avoid request, persistence, and domain-service lookups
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
 *   - The controller owns setup authorization, migration execution, and account persistence.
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
 * Render one locked setup state.
 *
 * @param array<string, mixed> $viewModel Controller-prepared title and message.
 * @return void Renders the locked setup state.
 */
function view_render_setup_locked(array $viewModel): void
{
    $title = (string) ($viewModel['title'] ?? '');
    $message = (string) ($viewModel['message'] ?? '');

    render_header($title);
    echo
        '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
            . e($title)
            . '</h1><p>'
            . e($message)
            . '</p></section>';
    render_footer();
}

/**
 * Render the first-install administrator setup form.
 *
 * @param array<string, mixed> $viewModel Controller-prepared error, migration list, and CSRF field.
 * @return void Writes the first-install setup form.
 */
function view_render_setup_form(array $viewModel): void
{
    $error = (string) ($viewModel['error'] ?? '');
    $migrations = (array) ($viewModel['migrations'] ?? []);
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    $title = t('setup.title');

    render_header($title);
    echo
        '<section class="panel admin-auth-surface ui-surface ui-surface--subtle"><h1>'
            . e($title)
            . '</h1>';
    if ($error !== '') {
        echo '<p class="ui-feedback" data-ui-state="error" role="alert">'
            . e($error) . '</p>';
    }
    echo
        '<p>'
            . e(t(
                'setup.applied_migrations',
                'Applied migrations: {migrations}',
                [
                    'migrations' => $migrations !== []
                        ? implode(', ', $migrations)
                        : t('admin.common.none'),
                ],
            ))
            . '</p>';
    echo '<form method="post" class="form-grid">' . $csrfHtml;
    echo
        '<div class="ui-field"><label class="ui-field__label" for="setup-username">'
            . e(t('setup.admin_username'))
            . '</label><input id="setup-username" class="ui-field__control"'
            . ' name="username" required autocomplete="username"></div>';
    echo
        '<div class="ui-field"><label class="ui-field__label" for="setup-email">'
            . e(t('setup.admin_recovery_email'))
            . '</label><input id="setup-email" class="ui-field__control"'
            . ' name="email" type="email" autocomplete="email"'
            . ' aria-describedby="setup-email-description">'
            . '<p class="ui-field__description" id="setup-email-description">'
            . e(t('setup.recovery_email_help')) . '</p></div>';
    echo
        '<div class="ui-field"><label class="ui-field__label" for="setup-password">'
            . e(t('setup.admin_password'))
            . '</label><input id="setup-password" class="ui-field__control"'
            . ' name="password" type="password" required autocomplete="new-password"></div>';
    echo
        '<button type="submit" class="ui-button">'
            . e(t('setup.create_or_update_admin'))
            . '</button></form></section>';
    render_footer();
}
