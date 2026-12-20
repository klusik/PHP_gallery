<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/views/admin_log_incidents.php
 * Module Type: View
 * Purpose:
 *   Show operational incident state alongside historical Admin logs.
 * Responsibilities:
 *   - Display confirmed lifecycle state and sampled counts
 *   - Keep diagnostic details in a compact disclosure
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;

/**
 * Display the latest bounded snapshots supplied by the Admin log controller.
 * @param list<array<string,mixed>> $incidents Safe checkpoint rows with event key, lifecycle state, severity, times, reason counts and fingerprint.
 * @param array{heading:string,active:string,recovered:string,observed:string,count:string,first:string,last:string,reason:string,reference:string,severity:string} $labels Prepared labels for the section and its details.
 * @return void Renders an empty result or one compact section with state disclosures.
 */
function view_render_admin_log_incidents(array $incidents, array $labels): void
{
    if ($incidents === []) {
        return;
    }

    echo '<section class="ui-surface" aria-labelledby="admin-log-incidents-heading"><h2 id="admin-log-incidents-heading">'
        . e($labels['heading']) . '</h2>';
    foreach ($incidents as $incident) {
        $state = (string) $incident['state'];
        $status = $labels[$state];
        echo '<details class="admin-log-archive-help ui-disclosure ui-disclosure--flat"><summary class="ui-disclosure__summary">'
            . e($status) . ' · ' . e((string) $incident['event_key'])
            . '</summary><dl class="ui-disclosure__body"><dt>' . e($labels['count']) . '</dt><dd>'
            . e(number_format((int) $incident['occurrences'])) . '</dd><dt>'
            . e($labels['first']) . '</dt><dd>'
            . e(gmdate('Y-m-d H:i:s', (int) $incident['first_seen'])) . ' UTC</dd><dt>'
            . e($labels['last']) . '</dt><dd>'
            . e(gmdate('Y-m-d H:i:s', (int) $incident['last_seen'])) . ' UTC</dd><dt>'
            . e($labels['severity']) . '</dt><dd>'
            . e((string) ($incident['last_severity'] ?? $incident['severity'])) . '</dd><dt>'
            . e($labels['reason']) . '</dt><dd><ul>';
        foreach ($incident['reasons'] as $reason => $count) {
            echo '<li>' . e(str_replace('_', ' ', $reason)) . ' · '
                . e(number_format((int) $count)) . '</li>';
        }
        echo '</ul></dd><dt>' . e($labels['reference']) . '</dt><dd><code>'
            . e((string) $incident['correlation'])
            . '</code></dd></dl></details>';
    }
    echo '</section>';
}
