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
