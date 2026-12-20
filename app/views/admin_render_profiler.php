<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_render_profiler.php
 * Module Type: View Module
 *
 * Purpose:
 *   Renders the Admin dashboard request-profiler panel.
 *
 * Responsibilities:
 *   - Render profiler counters from prepared data
 *   - Render profiler timing rows from prepared data
 *   - Keep diagnostic markup outside the Service layer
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
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Render the admin-only dashboard profile diagnostic panel.
 *
 * @param array<string, mixed>|null $model Prepared profile model.
 * @param bool $expanded Whether diagnostics should be expanded initially.
 * @return void Outputs diagnostics, or nothing when profiling is disabled.
 */
function view_render_admin_render_profile_panel(
    ?array $model,
    bool $expanded = true,
): void {
    if ($model === null) {
        return;
    }
    $counters = is_array($model['counters'] ?? null) ? $model['counters'] : [];
    $timers = is_array($model['timers'] ?? null) ? $model['timers'] : [];

    echo
        '<details class="admin-render-profile ui-disclosure" data-admin-render-profile'
            . ($expanded ? ' open' : '')
            . '>';
    echo
        '<summary class="ui-disclosure__summary">'
            . e(t('dev.admin_render_profile.title', 'Admin render profile'));
    if ((string) ($model['route'] ?? '') !== '') {
        echo ' · ' . e((string) $model['route']);
    }
    echo '</summary><div class="ui-disclosure__body">';
    echo '<div class="admin-render-profile-grid">';
    echo
        '<section><h2 id="admin-render-profile-counters">'
            . e(t('dev.admin_render_profile.counters', 'Counters'))
            . '</h2><table class="ui-table" aria-labelledby="admin-render-profile-counters"><tbody>';
    foreach ($counters as $name => $value) {
        echo
            '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row">'
                . e(str_replace('_', ' ', (string) $name))
                . '</th><td class="ui-table__cell ui-table__numeric">'
                . number_format((float) $value, 0, '.', ' ')
                . '</td></tr>';
    }
    echo '</tbody></table></section>';
    echo
        '<section><h2 id="admin-render-profile-timers">'
            . e(t('dev.admin_render_profile.timers', 'Timers'))
            . '</h2><table class="ui-table" aria-labelledby="admin-render-profile-timers"><thead><tr><th class="ui-table__heading" scope="col">'
            . e(t('dev.admin_render_profile.name', 'Name'))
            . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
            . e(t('dev.admin_render_profile.count', 'Count'))
            . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
            . e(t('dev.admin_render_profile.total_ms', 'Total ms'))
            . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
            . e(t('dev.admin_render_profile.max_ms', 'Max ms'))
            . '</th></tr></thead><tbody>';
    foreach ($timers as $name => $timer) {
        echo
            '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row">'
                . e(str_replace('_', ' ', (string) $name))
                . '</th><td class="ui-table__cell ui-table__numeric">'
                . (int) $timer['count']
                . '</td><td class="ui-table__cell ui-table__numeric">'
                . number_format((float) $timer['total_ms'], 2, '.', ' ')
                . '</td><td class="ui-table__cell ui-table__numeric">'
                . number_format((float) $timer['max_ms'], 2, '.', ' ')
                . '</td></tr>';
    }
    echo '</tbody></table></section>';
    echo '</div>';
    echo
        '<p class="admin-render-profile-note">'
            . e(t(
                'dev.admin_render_profile.admin_only_note',
                'Admin-only diagnostics for /index.php?page=admin. Use this output to identify first-load cost before optimizing.',
            ))
            . '</p>';
    echo '</div></details>';
}
