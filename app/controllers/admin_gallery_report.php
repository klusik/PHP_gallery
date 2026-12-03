<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_gallery_report.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles Admin complete gallery overview report requests.
 *
 * Responsibilities:
 *   - Render the report generator maintenance page
 *   - Validate Admin access and CSRF tokens for report generation
 *   - Process browser-driven report batches and return the finished HTML only in the Ajax response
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
 *   2026-06-15
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use const Gallery\Core\ADMIN_GALLERY_REPORT_DEFAULT_BATCH_SIZE;
use const Gallery\Core\ADMIN_GALLERY_REPORT_MAX_BATCH_SIZE;
use const Gallery\Core\ADMIN_GALLERY_REPORT_JOB_KEY;
use const Gallery\Core\ADMIN_GALLERY_REPORT_TELEMETRY_DEFAULT_DAYS;
use const Gallery\Core\ADMIN_GALLERY_REPORT_TELEMETRY_MAX_DAYS;
use function Gallery\Core\flash_message;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\admin_gallery_report_process_job;
use function Gallery\Services\admin_gallery_report_start_job;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Views\view_render_admin_gallery_report_page;
use function Gallery\Views\view_render_admin_gallery_report_export_html;

/**
 * Render the complete gallery overview report generator page.
 *
 * @return void Renders the report page.
 */
function cms_admin_gallery_report(): void
{
    require_admin();
    view_render_admin_gallery_report_page(
        (string) flash_message('admin_notice'),
        feature_capability_effective_enabled('telemetry'),
    );
}

/**
 * Process browser-driven complete gallery overview report generation requests.
 * @return void Emits progress JSON or final report HTML; checkpoint storage is retained through exceptions and cleared after completion.
 */
function cms_admin_gallery_report_generate(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }

    $bufferLevel = ob_get_level();
    $checkpoint = is_array($_SESSION[ADMIN_GALLERY_REPORT_JOB_KEY] ?? null)
        ? $_SESSION[ADMIN_GALLERY_REPORT_JOB_KEY]
        : null;
    ob_start();
    try {
        verify_csrf();
        $action = (string) ($_POST['action'] ?? 'step');
        if ($action === 'start') {
            $telemetryDays = max(1, min(
                ADMIN_GALLERY_REPORT_TELEMETRY_MAX_DAYS,
                (int) (
                    $_POST['telemetry_days']
                    ?? ADMIN_GALLERY_REPORT_TELEMETRY_DEFAULT_DAYS
                ),
            ));
            $state = admin_gallery_report_start_job(
                $checkpoint,
                $telemetryDays,
            );
        } else {
            $batchSize = max(1, min(
                ADMIN_GALLERY_REPORT_MAX_BATCH_SIZE,
                (int) (
                    $_POST['batch_size']
                    ?? ADMIN_GALLERY_REPORT_DEFAULT_BATCH_SIZE
                ),
            ));
            $state = admin_gallery_report_process_job($checkpoint, $batchSize);
        }

        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        if (
            isset($state['_report_view_model'])
            && is_array($state['_report_view_model'])
        ) {
            $html = view_render_admin_gallery_report_export_html(
                $state['_report_view_model'],
            );
            $filename = (string) (
                $state['filename'] ?? 'php-gallery-complete-overview.html'
            );
            header('Content-Type: text/html; charset=utf-8');
            header('X-Gallery-Report-Complete: 1');
            header('X-Gallery-Report-Filename: ' . rawurlencode($filename));
            header('X-Gallery-Report-Bytes: ' . strlen($html));
            echo $html;
            return;
        }
        admin_gallery_report_json_response($state);
    } catch (Throwable $exception) {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        admin_log_event(
            'error',
            'admin_report.generate_failed',
            'Admin complete gallery overview report generation failed.',
            [
                'exception' => $exception->getMessage(),
            ],
            [
                'category' => 'admin',
                'severity' => 'error',
                'route_name' => 'admin_gallery_report_generate',
            ],
        );
        admin_gallery_report_json_response([
            'ok' => false,
            'status' => 'error',
            'error' => $exception->getMessage(),
        ]);
    } finally {
        if ($checkpoint === null) {
            unset($_SESSION[ADMIN_GALLERY_REPORT_JOB_KEY]);
        } else {
            $_SESSION[ADMIN_GALLERY_REPORT_JOB_KEY] = $checkpoint;
        }
    }
}

/**
 * Emit a JSON response for the complete gallery overview report endpoint.
 *
 * @param array<string, mixed> $payload JSON-serializable report fields.
 * @return void Emits the JSON response body and content type.
 */
function admin_gallery_report_json_response(array $payload): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
