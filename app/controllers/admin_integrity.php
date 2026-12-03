<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_integrity.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles request-level application logic for the related gallery feature.
 *
 * Responsibilities:
 *   - Validate and route incoming request data
 *   - Call service-layer functions where possible
 *   - Return redirects, rendered views, or HTTP responses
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
 *   2026-05-04
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use function Gallery\Core\csrf_field;
use function Gallery\Core\e;
use function Gallery\Core\integrity_status;
use function Gallery\Core\integrity_status_label;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\require_admin;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\t;
use function Gallery\Services\admin_log_event;

/**
 * Render the Admin integrity summary for the integrity status record.
 *
 *
 * @param array{status?:string,modified?:array,missing?:array,unknown?:array,checked_at_iso?:string,manifest_error?:string} $integrityStatus Integrity status fields prepared by the integrity service.
 * @return void Renders the prepared summary through the integrity view.
 */
function render_admin_integrity_summary(array $integrityStatus): void
{
    $status = (string) ($integrityStatus['status'] ?? 'error');
    \Gallery\Views\view_render_admin_integrity_summary([
        'status' => $status,
        'status_label' => integrity_status_label($status),
        'modified_count' => count((array) ($integrityStatus['modified'] ?? [])),
        'missing_count' => count((array) ($integrityStatus['missing'] ?? [])),
        'unknown_count' => count((array) ($integrityStatus['unknown'] ?? [])),
        'checked_at' => (string) ($integrityStatus['checked_at_iso'] ?? ''),
        'manifest_error' => (string) ($integrityStatus['manifest_error'] ?? ''),
        'details_url' => url_for('admin_integrity'),
    ]);
}

/**
 * Render a titled list of integrity paths through the view owner.
 *
 * @param string $title Heading shown above the paths.
 * @param list<string> $paths Relative integrity paths to display.
 * @return void Emit the path list or its empty state through the view.
 */
function render_admin_integrity_path_list(string $title, array $paths): void
{
    \Gallery\Views\view_render_admin_integrity_path_list($title, $paths);
}

/**
 * Handle the Admin integrity page and its authenticated integrity-check action.
 *
 * @return void Redirects after a POST check or renders the integrity page.
 */
function cms_admin_integrity(): void
{
    require_admin();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        // $status stores an intermediate value used by the surrounding gallery workflow.
        $status = integrity_status(true);
        admin_log_event(
            'info',
            'integrity.checked',
            'Admin ran the system integrity check.',
            [
                'status' => (string) ($status['status'] ?? 'unknown'),
                'modified' => count((array) ($status['modified'] ?? [])),
                'missing' => count((array) ($status['missing'] ?? [])),
                'unknown' => count((array) ($status['unknown'] ?? [])),
            ],
        );
        redirect_to(url_for('admin_integrity', ['checked' => 1]));
    }

    // $status stores an intermediate value used by the surrounding gallery workflow.
    $status = integrity_status(false);
    \Gallery\Views\view_render_admin_integrity_page([
        'status' => $status,
        'status_label' => integrity_status_label(
            (string) ($status['status'] ?? 'error'),
        ),
        'checked' => isset($_GET['checked']),
        'dashboard_url' => url_for('admin'),
        'check_url' => url_for('admin_integrity'),
        'csrf_html' => csrf_field(),
    ]);
}
