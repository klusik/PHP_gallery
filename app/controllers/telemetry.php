<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/telemetry.php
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

use function Gallery\Core\request_method;
use function Gallery\Services\t;
use function Gallery\Services\telemetry_record_browser_events;
use function Gallery\Services\telemetry_request_excluded;

/**
 * Bound the anonymous ingestion endpoint's body before decoding.
 * Type: integer. Units: bytes. Scope: one browser telemetry POST.
 * Consumers: declared-length and actual-body admission.
 * Rationale: Retain the existing 32 KiB admission limit even without Content-Length.
 */
const TELEMETRY_INGEST_MAX_BYTES = 32768;

/**
 * Public anonymous telemetry ingestion controller.
 *
 * This route accepts only compact JSON batches from the first-party gallery UI.
 * It is intentionally not CSRF-protected because it receives public analytics,
 * but it is size-limited, allowlisted, normalized, and disabled by default.
 */

/**
 * Handle anonymous telemetry ingestion requests.
 *
 * @return void Emits an HTTP status and JSON response for the submitted event batch.
 */
function cms_telemetry_ingest(): void
{
    if (request_method() !== 'POST') {
        http_response_code(404);
        return;
    }
    if (telemetry_request_excluded()) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'accepted' => 0, 'stored' => 0]);
        return;
    }
    // $contentLength stores the declared payload length used for a cheap size guard.
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > TELEMETRY_INGEST_MAX_BYTES) {
        http_response_code(413);
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => false,
            'error' => t(
                'telemetry.collect.error_payload_too_large',
                'Payload too large.',
            ),
        ]);
        return;
    }
    // $rawBody stores the raw JSON body only long enough to decode the event batch.
    $rawBody = (string) file_get_contents(
        'php://input',
        false,
        null,
        0,
        TELEMETRY_INGEST_MAX_BYTES + 1,
    );
    if ($rawBody === '' || strlen($rawBody) > TELEMETRY_INGEST_MAX_BYTES) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => false,
            'error' => t(
                'telemetry.collect.error_invalid_payload',
                'Invalid payload.',
            ),
        ]);
        return;
    }
    // $payload stores the decoded telemetry batch.
    $payload = json_decode($rawBody, true);
    if (
        !is_array($payload)
        || !isset($payload['events'])
        || !is_array($payload['events'])
    ) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => false,
            'error' => t(
                'telemetry.collect.error_invalid_payload',
                'Invalid payload.',
            ),
        ]);
        return;
    }
    $receipt = telemetry_record_browser_events($payload['events']);
    $confirmed = $receipt['stored'] !== null;
    if (!$confirmed) {
        http_response_code(503);
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => $confirmed] + $receipt);
}
