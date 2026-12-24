<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/upload_automation.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles API-key based upload automation requests and admin key management.
 *
 * Responsibilities:
 *   - Accept authenticated upload automation POST requests
 *   - Reuse the existing gallery upload pipeline
 *   - Render a small gallery-scoped API-key management panel
 *   - Allow admins to rotate or revoke watcher API keys safely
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

namespace Gallery\Controllers;

use Gallery\Services\MutationSchemaUnavailableException;
use Gallery\Services\PhotoUploadOperationConflict;
use Gallery\Services\PresentationSchemaUnavailableException;
use JsonException;
use RuntimeException;
use Throwable;
use const Gallery\Services\AI_IMAGE_ANALYSIS_DEFAULT_LEASE_SECONDS;
use function Gallery\Core\absolute_public_url;
use function Gallery\Core\admin_mutation_descriptor;
use function Gallery\Core\admin_mutation_error_envelope;
use function Gallery\Core\admin_mutation_panel_metadata;
use function Gallery\Core\admin_mutation_success_envelope;
use function Gallery\Core\admin_wants_json;
use function Gallery\Core\csrf_field;
use function Gallery\Core\current_user;
use function Gallery\Core\flash_message;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\redirect_to;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\sanitize_login_return_target;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\admin_render_profile_start;
use function Gallery\Services\ai_image_analysis_claim_next_job;
use function Gallery\Services\ai_image_analysis_claim_next_job_with_attempt;
use function Gallery\Services\ai_image_analysis_claim_attempt_id_is_valid;
use function Gallery\Services\ai_image_analysis_claim_attempt_status;
use function Gallery\Services\ai_image_analysis_claim_recovery_capability;
use function Gallery\Services\ai_image_analysis_claimed_asset;
use function Gallery\Services\ai_image_analysis_complete_failure;
use function Gallery\Services\ai_image_analysis_complete_success;
use function Gallery\Services\ai_image_analysis_limit_text;
use function Gallery\Services\ai_image_analysis_normalize_label;
use function Gallery\Services\ai_image_analysis_normalize_lease_seconds;
use function Gallery\Services\ai_image_analysis_normalize_worker_id;
use function Gallery\Services\ai_image_analysis_record_heartbeat;
use function Gallery\Services\presentation_ai_image_analysis_schema_status;
use function Gallery\Services\presentation_schema_log_degraded;
use function Gallery\Services\schema_inspection_error_code;
use function Gallery\Services\create_gallery_upload_automation_token;
use function Gallery\Services\find_gallery;
use function Gallery\Services\find_upload_automation_token;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\gallery_upload_automation_tokens;
use function Gallery\Services\gallery_upload_entries;
use function Gallery\Services\mark_upload_automation_token_used;
use function Gallery\Services\photo_upload_operation_schema_status;
use function Gallery\Services\revoke_gallery_upload_automation_token;
use function Gallery\Services\t;
use function Gallery\Services\upload_automation_bool;
use function Gallery\Services\upload_automation_client_thumbnail_entries;
use function Gallery\Services\upload_automation_gallery_inventory_response;
use function Gallery\Services\upload_automation_generate_derivatives;
use function Gallery\Services\upload_automation_image_client_ids;
use function Gallery\Services\upload_automation_inventory_candidates;
use function Gallery\Services\upload_automation_photo_operation_intent;
use function Gallery\Services\upload_automation_photo_operation_status;
use function Gallery\Services\upload_automation_photo_request_hash;
use function Gallery\Services\upload_automation_request_token;
use function Gallery\Services\upload_automation_reserve_photo_operation;
use function Gallery\Services\upload_automation_schema_ready;
use function Gallery\Services\upload_automation_schema_status;
use function Gallery\Services\schema_inspection_is_missing;
use function Gallery\Services\schema_inspection_is_unknown;
use function Gallery\Services\upload_automation_sim_camera_metadata;
use function Gallery\Services\upload_automation_store_images;
use function Gallery\Services\upload_automation_store_photo_operation;
use function Gallery\Services\upload_automation_tokens_for_manager;
use function Gallery\Services\upload_automation_uploaded_files;
use function Gallery\Services\upload_automation_with_gallery_lock;
use function Gallery\Services\upload_flight_report_attach;
use function Gallery\Services\upload_flight_report_status;
use function Gallery\Services\admin_log_event;

/**
 * Upload automation controller model.
 *
 * The public upload route is authenticated by a gallery-scoped API key. Browser
 * admin sessions are used only for generating and revoking those keys.
 */

/**
 * Send a JSON response for the upload automation endpoint.
 *
 * @param array<string,mixed> $payload JSON response fields.
 * @param int $status HTTP response status.
 * @return void Emit the JSON response.
 */
function upload_automation_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload);
}

/**
 * Decode the current upload automation JSON request body when present.
 *
 * Multipart uploads and form-encoded revoke requests keep using $_POST and
 * $_FILES. The inventory handshake uses application/json because it sends file
 * descriptors, not image bytes. Invalid JSON returns an empty payload so the
 * normal action validation can return a controlled JSON error instead of a PHP
 * warning.
 *
 * @return array<string,mixed> Decoded JSON object, or an empty array for non-JSON requests.
 */
function upload_automation_json_request_payload(): array
{
    // $contentType stores the request media type reported by the web server.
    $contentType = strtolower(
        (string) (
            $_SERVER['CONTENT_TYPE']
            ?? $_SERVER['HTTP_CONTENT_TYPE']
            ?? ''
        ),
    );
    if (!str_contains($contentType, 'application/json')) {
        return [];
    }

    // $rawBody stores the JSON request body for inventory handshakes.
    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody) || trim($rawBody) === '') {
        return [];
    }

    try {
        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return [];
    }

    return is_array($payload) ? $payload : [];
}

/**
 * Resolve the upload automation action from form data or JSON payload.
 *
 * @param array<string,mixed> $jsonPayload Decoded JSON object for inventory calls.
 * @return string Normalized action name.
 */
function upload_automation_request_action(array $jsonPayload): string
{
    // $postAction stores the legacy multipart or form-encoded action value.
    $postAction = trim((string) ($_POST['action'] ?? ''));
    if ($postAction !== '') {
        return $postAction;
    }

    // $jsonAction stores the action value used by JSON inventory probes.
    $jsonAction = trim((string) ($jsonPayload['action'] ?? ''));
    return $jsonAction !== '' ? $jsonAction : 'upload';
}

/**
 * Dispatch API-key authenticated AI image-analysis queue actions.
 *
 * @param string $action Normalized action name from form data or JSON.
 * @param int $galleryId Gallery scope authorized by the current API key.
 * @param array<string,mixed> $gallery Gallery row for the authorized scope.
 * @param array<string,mixed> $tokenRow Upload automation token row.
 * @param array<string,mixed> $jsonPayload Decoded JSON request body.
 * @param string $rawApiKey Authenticated key held in memory for attempt derivation.
 * @return void Emit the action response or dispatch to its handler.
 */
function upload_automation_handle_ai_action(
    string $action,
    int $galleryId,
    array $gallery,
    array $tokenRow,
    array $jsonPayload,
    string $rawApiKey,
): void {
    if (!feature_capability_effective_enabled('ai_image_metadata')) {
        upload_automation_json([
            'ok' => false,
            'error' => t(
                'admin.gallery_editor.ai_reprocess_disabled',
                'AI metadata is disabled in Admin > Features.',
            ),
        ], 403);
        return;
    }

    $schemaStatus = presentation_ai_image_analysis_schema_status();
    if (!schema_inspection_is_available($schemaStatus)) {
        if (schema_inspection_is_unknown($schemaStatus)) {
            presentation_schema_log_degraded(
                $schemaStatus,
                'ai_worker_request',
            );
            upload_automation_json([
                'ok' => false,
                'error' => 'AI image analysis storage could not be verified. Check Admin System Health and try again.',
            ], 503);
        } else {
            upload_automation_json([
                'ok' => false,
                'error' => 'AI image analysis queue is not installed. Run pending database migrations first.',
            ], 409);
        }
        return;
    }

    try {
        if ($action === 'ai_next_job') {
            upload_automation_handle_ai_next_job(
                $galleryId,
                $tokenRow,
                $jsonPayload,
                $rawApiKey,
            );
            return;
        }
        if ($action === 'ai_claim_status') {
            upload_automation_handle_ai_claim_status(
                $galleryId,
                $tokenRow,
                $jsonPayload,
                $rawApiKey,
            );
            return;
        }
        if ($action === 'ai_heartbeat') {
            upload_automation_handle_ai_heartbeat(
                $galleryId,
                $tokenRow,
                $jsonPayload,
            );
            return;
        }
        if ($action === 'ai_complete') {
            upload_automation_handle_ai_complete(
                $galleryId,
                $tokenRow,
                $jsonPayload,
            );
            return;
        }
        if ($action === 'ai_asset') {
            upload_automation_stream_ai_asset($galleryId);
            return;
        }

        upload_automation_json([
            'ok' => false,
            'error' => 'Unknown AI analysis action.',
        ], 400);
    } catch (PresentationSchemaUnavailableException $exception) {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI image analysis storage could not be verified. Check Admin System Health and try again.',
        ], 503);
    } catch (Throwable $exception) {
        admin_log_event(
            'error',
            'upload_automation.ai_action_failed',
            'AI image-analysis automation request failed.',
            [
                'token_id' => (int) ($tokenRow['id'] ?? 0),
                'gallery_id' => $galleryId,
                'action' => $action,
                'error_code' => schema_inspection_error_code($exception),
            ],
        );
        upload_automation_json([
            'ok' => false,
            'error' => 'AI image analysis request could not be completed. Check the server log for the request context.',
        ], 422);
    }
}

/**
 * Claim and return one AI image-analysis job for a worker.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<string,mixed> $tokenRow Upload automation token row.
 * @param array<string,mixed> $jsonPayload Decoded JSON request body.
 * @param string $rawApiKey Authenticated key held in memory for attempt derivation.
 * @return void Emit the claimed job or an empty-queue response.
 */
function upload_automation_handle_ai_next_job(
    int $galleryId,
    array $tokenRow,
    array $jsonPayload,
    string $rawApiKey,
): void {
    $workerId = ai_image_analysis_normalize_worker_id(
        (string) ($jsonPayload['worker_id'] ?? ''),
    );
    $modelName = ai_image_analysis_normalize_label(
        (string) ($jsonPayload['model_name'] ?? ''),
        'local-image-metadata',
    );
    $modelVersion = ai_image_analysis_normalize_label(
        (string) ($jsonPayload['model_version'] ?? ''),
        '1',
    );
    $leaseSeconds = ai_image_analysis_normalize_lease_seconds(
        (int) (
            $jsonPayload['lease_seconds']
            ?? AI_IMAGE_ANALYSIS_DEFAULT_LEASE_SECONDS
        ),
    );

    if (array_key_exists('claim_attempt_id', $jsonPayload)) {
        $attemptId = $jsonPayload['claim_attempt_id'];
        if (
            !is_string($attemptId)
            || !ai_image_analysis_claim_attempt_id_is_valid($attemptId)
        ) {
            upload_automation_json([
                'ok' => false,
                'error' => 'AI claim attempt identifier is invalid.',
            ], 400);
            return;
        }
        $attempt = ai_image_analysis_claim_next_job_with_attempt(
            $galleryId,
            (int) ($tokenRow['id'] ?? 0),
            $rawApiKey,
            $workerId,
            $modelName,
            $modelVersion,
            $leaseSeconds,
            $attemptId,
        );
        if (($attempt['state'] ?? '') === 'unavailable') {
            upload_automation_json([
                'ok' => false,
                'error' => 'AI claim recovery is not available on this server.',
            ], 409);
            return;
        }
        if (($attempt['state'] ?? '') === 'scope_mismatch') {
            upload_automation_json([
                'ok' => false,
                'error' => 'AI claim attempt scope does not match this request.',
            ], 409);
            return;
        }

        mark_upload_automation_token_used((int) $tokenRow['id']);
        $response = [
            'ok' => true,
            'claim_recovery_version' => 1,
            'server_time' => (int) ($attempt['server_time'] ?? time()),
            'claim_attempt_id' => $attemptId,
            'claim_state' => (string) ($attempt['state'] ?? 'unknown'),
            'job' => $attempt['job'] ?? null,
        ];
        if (($attempt['state'] ?? '') === 'empty') {
            $response['poll_after_seconds'] = 60;
            $response['message'] = 'No AI image-analysis job is currently available.';
        }
        upload_automation_json($response);
        return;
    }

    $job = ai_image_analysis_claim_next_job(
        $galleryId,
        $workerId,
        $modelName,
        $modelVersion,
        $leaseSeconds,
    );
    mark_upload_automation_token_used((int) $tokenRow['id']);

    if ($job === null) {
        upload_automation_json([
            'ok' => true,
            'job' => null,
            'poll_after_seconds' => 60,
            'message' => 'No AI image-analysis job is currently available.',
        ]);
        return;
    }

    admin_log_event(
        'info',
        'upload_automation.ai_job_claimed',
        'AI image-analysis job claimed by companion app worker.',
        [
            'token_id' => (int) ($tokenRow['id'] ?? 0),
            'gallery_id' => $galleryId,
            'job_id' => (int) ($job['job_id'] ?? 0),
            'image_id' => (int) ($job['image']['id'] ?? 0),
            'worker_id' => $workerId,
            'model_name' => $modelName,
            'model_version' => $modelVersion,
        ],
    );

    upload_automation_json([
        'ok' => true,
        'job' => $job,
        'asset_action' => 'ai_asset',
    ]);
}

/**
 * Negotiate or read one exact restart-recovery claim attempt.
 *
 * @param int $galleryId Gallery authorized by the upload key.
 * @param array<string,mixed> $tokenRow Upload automation token row.
 * @param array<string,mixed> $jsonPayload Decoded JSON request body.
 * @param string $rawApiKey Current raw key held only for scoped token derivation.
 * @return void Emit the capability or exact attempt state.
 */
function upload_automation_handle_ai_claim_status(
    int $galleryId,
    array $tokenRow,
    array $jsonPayload,
    string $rawApiKey,
): void {
    $capability = ai_image_analysis_claim_recovery_capability(
        (int) ($tokenRow['id'] ?? 0),
    );
    if (!array_key_exists('claim_attempt_id', $jsonPayload)) {
        upload_automation_json([
            'ok' => true,
            'supported' => (bool) $capability['supported'],
            'claim_recovery_version' => (int) $capability[
                'claim_recovery_version'
            ],
            'server_time' => (int) $capability['server_time'],
        ]);
        return;
    }

    $attemptId = $jsonPayload['claim_attempt_id'];
    $workerId = $jsonPayload['worker_id'] ?? null;
    $modelName = $jsonPayload['model_name'] ?? null;
    $modelVersion = $jsonPayload['model_version'] ?? null;
    if (
        !is_string($attemptId)
        || !ai_image_analysis_claim_attempt_id_is_valid($attemptId)
        || !is_string($workerId)
        || !is_string($modelName)
        || !is_string($modelVersion)
    ) {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI claim status scope is invalid.',
        ], 400);
        return;
    }
    if (!(bool) $capability['supported']) {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI claim recovery is not available on this server.',
        ], 409);
        return;
    }

    $attempt = ai_image_analysis_claim_attempt_status(
        $galleryId,
        (int) ($tokenRow['id'] ?? 0),
        $rawApiKey,
        $workerId,
        $modelName,
        $modelVersion,
        $attemptId,
    );
    if (($attempt['state'] ?? '') === 'scope_mismatch') {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI claim attempt scope does not match this request.',
        ], 409);
        return;
    }
    if (($attempt['state'] ?? '') === 'unavailable') {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI claim recovery is not available on this server.',
        ], 409);
        return;
    }

    upload_automation_json([
        'ok' => true,
        'supported' => true,
        'claim_recovery_version' => 1,
        'server_time' => (int) ($attempt['server_time'] ?? time()),
        'claim_attempt_id' => $attemptId,
        'state' => (string) ($attempt['state'] ?? 'unknown'),
        'job' => $attempt['job'] ?? null,
    ]);
}

/**
 * Extend one active AI job lease for a worker.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<string,mixed> $tokenRow Upload automation token row.
 * @param array<string,mixed> $jsonPayload Decoded JSON request body.
 * @return void Emit whether the active job lease was extended.
 */
function upload_automation_handle_ai_heartbeat(
    int $galleryId,
    array $tokenRow,
    array $jsonPayload,
): void {
    $jobId = (int) ($jsonPayload['job_id'] ?? 0);
    $claimToken = (string) ($jsonPayload['claim_token'] ?? '');
    $leaseSeconds = ai_image_analysis_normalize_lease_seconds(
        (int) (
            $jsonPayload['lease_seconds']
            ?? AI_IMAGE_ANALYSIS_DEFAULT_LEASE_SECONDS
        ),
    );
    $progressPercent = max(0, min(
        99,
        (int) ($jsonPayload['progress_percent'] ?? 0),
    ));
    $message = (string) ($jsonPayload['message'] ?? 'Worker heartbeat.');

    if (!ai_image_analysis_record_heartbeat(
        $galleryId,
        $jobId,
        $claimToken,
        $leaseSeconds,
        $progressPercent,
        $message,
    )) {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI job claim is invalid or expired.',
        ], 409);
        return;
    }

    mark_upload_automation_token_used((int) $tokenRow['id']);
    upload_automation_json([
        'ok' => true,
        'job_id' => $jobId,
        'message' => 'Heartbeat accepted.',
    ]);
}

/**
 * Complete or fail one active AI image-analysis job.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<string,mixed> $tokenRow Upload automation token row.
 * @param array<string,mixed> $jsonPayload Decoded JSON request body.
 * @return void Emit the job completion or failure result.
 */
function upload_automation_handle_ai_complete(
    int $galleryId,
    array $tokenRow,
    array $jsonPayload,
): void {
    $jobId = (int) ($jsonPayload['job_id'] ?? 0);
    $claimToken = (string) ($jsonPayload['claim_token'] ?? '');
    $status = (string) ($jsonPayload['status'] ?? 'succeeded');

    if ($status === 'succeeded') {
        $metadata = $jsonPayload['metadata'] ?? [];
        if (!is_array($metadata)) {
            throw new RuntimeException(
                'AI metadata payload must be a JSON object.',
            );
        }
        $searchableText = (string) ($jsonPayload['searchable_text'] ?? '');
        if (!ai_image_analysis_complete_success(
            $galleryId,
            $jobId,
            $claimToken,
            $metadata,
            $searchableText,
        )) {
            upload_automation_json([
                'ok' => false,
                'error' => 'AI job claim is invalid or expired.',
            ], 409);
            return;
        }

        mark_upload_automation_token_used((int) $tokenRow['id']);
        admin_log_event(
            'info',
            'upload_automation.ai_job_completed',
            'AI image-analysis job completed by companion app worker.',
            [
                'token_id' => (int) ($tokenRow['id'] ?? 0),
                'gallery_id' => $galleryId,
                'job_id' => $jobId,
            ],
        );
        upload_automation_json([
            'ok' => true,
            'job_id' => $jobId,
            'status' => 'succeeded',
            'message' => 'AI metadata stored.',
        ]);
        return;
    }

    $errorMessage = (string) (
        $jsonPayload['error'] ?? 'Worker failed without a detailed error.'
    );
    if (!ai_image_analysis_complete_failure(
        $galleryId,
        $jobId,
        $claimToken,
        $errorMessage,
    )) {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI job claim is invalid or expired.',
        ], 409);
        return;
    }

    mark_upload_automation_token_used((int) $tokenRow['id']);
    admin_log_event(
        'warning',
        'upload_automation.ai_job_failed',
        'AI image-analysis job failed and may be retried later.',
        [
            'token_id' => (int) ($tokenRow['id'] ?? 0),
            'gallery_id' => $galleryId,
            'job_id' => $jobId,
            'error' => ai_image_analysis_limit_text($errorMessage, 500),
        ],
    );
    upload_automation_json([
        'ok' => true,
        'job_id' => $jobId,
        'status' => 'failed',
        'message' => 'AI job failure recorded.',
    ]);
}

/**
 * Stream the image asset for one active claimed AI job.
 *
 * @param int $galleryId Gallery identifier.
 * @return void Stream the authorized asset or emit a JSON error.
 */
function upload_automation_stream_ai_asset(int $galleryId): void
{
    $jobId = (int) ($_POST['job_id'] ?? 0);
    $claimToken = (string) ($_POST['claim_token'] ?? '');
    $asset = ai_image_analysis_claimed_asset($galleryId, $jobId, $claimToken);
    if ($asset === null) {
        upload_automation_json([
            'ok' => false,
            'error' => 'AI job asset is not available or the claim expired.',
        ], 409);
        return;
    }

    $path = (string) $asset['path'];
    $mime = (string) $asset['mime'];
    $filename = basename((string) $asset['filename']);
    header(
        'Content-Type: ' . ($mime !== '' ? $mime : 'application/octet-stream'),
    );
    header('X-Content-Type-Options: nosniff');
    header(
        'Content-Disposition: attachment; filename="'
            . addcslashes($filename !== '' ? $filename : 'image.bin', "\"\\")
            . '"',
    );
    header('Cache-Control: no-store, private');
    header('Content-Length: ' . (int) filesize($path));
    readfile($path);
}

/**
 * Read one scalar flight-report field without accepting array-shaped input.
 *
 * @param array<string,mixed> $input Decoded JSON or multipart request fields.
 * @param string $name Exact field name to read.
 * @return string Trimmed scalar value, or an empty string for invalid input.
 */
function upload_automation_flight_report_field(
    array $input,
    string $name,
): string {
    $value = $input[$name] ?? null;
    return is_string($value) ? trim($value) : '';
}

/**
 * Dispatch one report status or upload action for the token's gallery only.
 *
 * @param string $action Authenticated flight-report action name.
 * @param int $galleryId Gallery scope authorized by the current API key.
 * @param array{id:int,folder_path:string} $gallery Gallery row for the authorized scope.
 * @param array{id:int,gallery_id:int} $tokenRow Upload token metadata for this gallery.
 * @param array{report_id?:string,language?:string,sha256?:string} $jsonPayload JSON report status fields.
 * @return void Sends one JSON response and ends this action.
 */
function upload_automation_handle_flight_report_action(
    string $action,
    int $galleryId,
    array $gallery,
    array $tokenRow,
    array $jsonPayload,
): void {
    // The authenticated route defers this attachment closure until a report action needs it.
    \Gallery\Core\cms_runtime_kernel()->load('gallery-pdf-documents');

    if ($action === 'flight_report_status') {
        if ($jsonPayload === []) {
            upload_automation_json(
                [
                    'ok' => false,
                    'error' => 'Report status requires a JSON request.',
                ],
                400,
            );
            return;
        }
        upload_automation_handle_flight_report_status(
            $gallery,
            $tokenRow,
            $jsonPayload,
        );
        return;
    }

    upload_automation_handle_flight_report_upload(
        $galleryId,
        $gallery,
        $tokenRow,
    );
}

/**
 * Return a report receipt or absence for one stable report identity.
 *
 * @param array{id:int,folder_path:string} $gallery Gallery row authorized by the API key.
 * @param array{id:int,gallery_id:int} $tokenRow Upload token metadata for this gallery.
 * @param array{report_id?:string,language?:string,sha256?:string} $jsonPayload JSON report status fields.
 * @return void Sends one JSON status response.
 */
function upload_automation_handle_flight_report_status(
    array $gallery,
    array $tokenRow,
    array $jsonPayload,
): void {
    try {
        $status = upload_flight_report_status(
            $gallery,
            upload_automation_flight_report_field($jsonPayload, 'report_id'),
            upload_automation_flight_report_field($jsonPayload, 'language'),
            strtolower(upload_automation_flight_report_field(
                $jsonPayload,
                'sha256',
            )),
        );
        try {
            mark_upload_automation_token_used((int) ($tokenRow['id'] ?? 0));
        } catch (Throwable) {
            // A passive status receipt must survive last-used bookkeeping failure.
        }
        if ($status['conflict']) {
            upload_automation_json([
                'ok' => false,
                'action' => 'flight_report_status',
                'conflict' => true,
                'error' => 'A different PDF is already stored for this report identity.',
            ], 409);
            return;
        }
        upload_automation_json([
            'ok' => true,
            'action' => 'flight_report_status',
            'found' => $status['found'],
            'conflict' => false,
            'report' => $status['report'],
        ]);
    } catch (Throwable) {
        upload_automation_json([
            'ok' => false,
            'action' => 'flight_report_status',
            'error' => 'Report status could not be verified.',
        ], 422);
    }
}

/**
 * Validate and attach one multipart PDF through existing protected storage.
 *
 * @param int $galleryId Gallery scope authorized by the current API key.
 * @param array{id:int,folder_path:string} $gallery Gallery row for the authorized scope.
 * @param array{id:int,gallery_id:int} $tokenRow Upload token metadata for this gallery.
 * @return void Sends one JSON attachment receipt or safe failure response.
 */
function upload_automation_handle_flight_report_upload(
    int $galleryId,
    array $gallery,
    array $tokenRow,
): void {
    $reportId = upload_automation_flight_report_field($_POST, 'report_id');
    $sessionId = upload_automation_flight_report_field($_POST, 'session_id');
    $language = upload_automation_flight_report_field($_POST, 'language');
    $sha256 = strtolower(upload_automation_flight_report_field(
        $_POST,
        'sha256',
    ));
    $upload = $_FILES['report'] ?? null;
    $uploadError = is_array($upload) ? $upload['error'] ?? null : null;
    $uploadPath = is_array($upload) ? $upload['tmp_name'] ?? null : null;
    if (
        !is_array($upload)
        || !is_int($uploadError)
        || $uploadError !== UPLOAD_ERR_OK
        || !is_string($uploadPath)
        || $uploadPath === ''
        || !is_uploaded_file($uploadPath)
    ) {
        upload_automation_json([
            'ok' => false,
            'action' => 'flight_report',
            'error' => 'The flight report PDF upload is missing or incomplete.',
        ], 422);
        return;
    }

    try {
        $result = upload_automation_with_gallery_lock(
            $galleryId,
            static function () use (
                $gallery,
                $uploadPath,
                $reportId,
                $sessionId,
                $language,
                $sha256,
            ): array {
                return upload_flight_report_attach(
                    $gallery,
                    $uploadPath,
                    $reportId,
                    $sessionId,
                    $language,
                    $sha256,
                );
            },
        );
        if ($result['conflict']) {
            upload_automation_json([
                'ok' => false,
                'action' => 'flight_report',
                'conflict' => true,
                'error' => 'A different PDF is already stored for this report identity.',
            ], 409);
            return;
        }
        try {
            mark_upload_automation_token_used((int) ($tokenRow['id'] ?? 0));
        } catch (Throwable) {
            // The stored report receipt remains authoritative if bookkeeping fails.
        }
        upload_automation_json([
            'ok' => true,
            'action' => 'flight_report',
            'found' => true,
            'conflict' => false,
            'report' => $result['report'],
        ]);
    } catch (Throwable) {
        upload_automation_json([
            'ok' => false,
            'action' => 'flight_report',
            'error' => 'The flight report could not be validated or stored.',
        ], 422);
    }
}

/**
 * Handle POST uploads from the Windows folder watcher app.
 *
 * @return void Sends the authenticated action response or exits on invalid input.
 */
function cms_upload_automation_upload(): void
{
    if (request_method() !== 'POST') {
        upload_automation_json([
            'ok' => false,
            'error' => 'Method not allowed.',
        ], 405);
        return;
    }

    $automationSchemaStatus = upload_automation_schema_status();
    if (!upload_automation_schema_ready()) {
        $error = schema_inspection_is_missing($automationSchemaStatus)
            ? 'Upload automation is not installed. Run pending database migrations first.'
            : 'Upload automation is temporarily unavailable because its database schema could not be verified.';
        upload_automation_json(['ok' => false, 'error' => $error], 503);
        return;
    }

    // $token stores the raw API key supplied by the watcher app.
    $token = upload_automation_request_token(
        (string) ($_SERVER['HTTP_X_GALLERY_API_KEY'] ?? ''),
        (string) (
            $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? ''
        ),
        $_POST['api_key'] ?? '',
    );
    // $tokenRow stores the database row that authorizes exactly one target gallery.
    $tokenRow = find_upload_automation_token($token);
    if (!$tokenRow) {
        admin_log_event(
            'warning',
            'upload_automation.unauthorized',
            'Upload automation request used a missing or invalid API key.',
            [
                'remote_addr_present' =>
                    isset($_SERVER['REMOTE_ADDR'])
                        && (string) $_SERVER['REMOTE_ADDR'] !== '',
                'user_agent_present' =>
                    isset($_SERVER['HTTP_USER_AGENT'])
                        && (string) $_SERVER['HTTP_USER_AGENT'] !== '',
            ],
        );
        upload_automation_json([
            'ok' => false,
            'error' => 'Invalid or revoked API key.',
        ], 401);
        return;
    }

    // $galleryId stores the gallery scope embedded in the API key.
    $galleryId = (int) ($tokenRow['gallery_id'] ?? 0);
    // $gallery stores the target gallery. The Python app does not choose this independently.
    $gallery = find_gallery($galleryId, true) ?: find_gallery($galleryId);
    if (!$gallery) {
        upload_automation_json([
            'ok' => false,
            'error' => 'The gallery assigned to this API key no longer exists.',
        ], 404);
        return;
    }

    // $jsonPayload stores optional metadata-only API commands such as inventory checks.
    $jsonPayload = upload_automation_json_request_payload();
    // $action stores the requested automation command. Revoke is allowed when the request is authenticated by the current API key.
    $action = upload_automation_request_action($jsonPayload);

    if (in_array($action, ['photo_operation_reserve', 'photo_operation_status'], true)) {
        upload_automation_handle_photo_operation_state($action, $gallery, $tokenRow, $token, $jsonPayload);
        return;
    }

    if ($action === 'inventory') {
        // $candidates stores local files the active side wants to compare with this gallery.
        $candidates = upload_automation_inventory_candidates($jsonPayload);
        // $deepCheck enables the bounded filesystem fallback only for ambiguous upload recovery.
        $deepCheck = ($jsonPayload['deep_check'] ?? false) === true;
        mark_upload_automation_token_used((int) $tokenRow['id']);
        $inventoryResponse = upload_automation_gallery_inventory_response(
            $galleryId,
            $gallery,
            $candidates,
            $deepCheck,
        );
        $inventoryResponse['capabilities'] = array_merge(
            is_array($inventoryResponse['capabilities'] ?? null)
                ? $inventoryResponse['capabilities']
                : [],
            ['flight_reports_v1' => true],
        );
        if (PHP_OS_FAMILY !== 'Windows' && photo_upload_operation_schema_status()['state'] === 'available') {
            $inventoryResponse['capabilities']['photo_operation_v1'] = true;
        }
        upload_automation_json($inventoryResponse);
        return;
    }

    if ($action === 'flight_report_status' || $action === 'flight_report') {
        upload_automation_handle_flight_report_action(
            $action,
            $galleryId,
            $gallery,
            $tokenRow,
            $jsonPayload,
        );
        return;
    }

    if ($action === 'revoke') {
        $tokenId = (int) ($tokenRow['id'] ?? 0);
        if (
            $tokenId <= 0
            || !revoke_gallery_upload_automation_token($galleryId, $tokenId)
        ) {
            admin_log_event(
                'error',
                'upload_automation.revoke_failed',
                'Upload automation API-key revocation failed.',
                [
                    'token_id' => $tokenId,
                    'gallery_id' => $galleryId,
                ],
            );
            upload_automation_json([
                'ok' => false,
                'error' => 'API key could not be revoked.',
            ], 422);
            return;
        }

        admin_log_event(
            'info',
            'upload_automation.token_revoked',
            'Upload automation API key revoked through the companion app.',
            [
                'token_id' => $tokenId,
                'gallery_id' => $galleryId,
            ],
        );
        upload_automation_json([
            'ok' => true,
            'action' => 'revoke',
            'gallery_id' => $galleryId,
            'token_id' => $tokenId,
            'message' => 'API key revoked.',
        ]);
        return;
    }

    if (str_starts_with($action, 'ai_')) {
        upload_automation_handle_ai_action(
            $action,
            $galleryId,
            $gallery,
            $tokenRow,
            $jsonPayload,
            $token,
        );
        return;
    }

    // $submittedGalleryId stores an optional client-side assertion, not the source of authority.
    $submittedGalleryId = (int) ($_POST['gallery_id'] ?? 0);
    if ($submittedGalleryId > 0 && $submittedGalleryId !== $galleryId) {
        admin_log_event(
            'warning',
            'upload_automation.gallery_mismatch',
            'Upload automation request tried to use an API key for a different gallery.',
            [
                'token_id' => (int) $tokenRow['id'],
                'token_gallery_id' => $galleryId,
                'submitted_gallery_id' => $submittedGalleryId,
            ],
        );
        upload_automation_json([
            'ok' => false,
            'error' => 'API key is not allowed to upload to the submitted gallery.',
        ], 403);
        return;
    }

    try {
        // $files stores the multipart files in the same shape used by the browser upload form.
        if ($action === 'photo_operation_upload') {
            $files = upload_automation_uploaded_files(
                null, isset($_FILES['operation_image']) && is_array($_FILES['operation_image'])
                    ? $_FILES['operation_image'] : null,
            );
        } else {
            $files = upload_automation_uploaded_files(
                isset($_FILES['images']) && is_array($_FILES['images'])
                    ? $_FILES['images'] : null,
                isset($_FILES['image']) && is_array($_FILES['image'])
                    ? $_FILES['image'] : null,
            );
        }
        // $imageClientIds stores optional request-local IDs aligned with images[].
        $imageClientIds = upload_automation_image_client_ids(
            $_POST['image_client_ids'] ?? [],
        );
        // $clientThumbnailEntries stores optional thumbnails generated by the companion app.
        $clientThumbnailEntries = upload_automation_client_thumbnail_entries(
            isset($_FILES['client_thumbnails'])
            && is_array($_FILES['client_thumbnails'])
                ? $_FILES['client_thumbnails']
                : null,
            $_POST['thumbnail_client_ids'] ?? [],
            $_POST['thumbnail_sizes'] ?? [],
            $_POST['thumbnail_formats'] ?? [],
        );
        // $simCameraMetadata stores optional Flight Simulator camera coordinates submitted by the companion app.
        $simCameraMetadata = upload_automation_sim_camera_metadata($_POST);
        // $entries stores validated upload entries returned by the existing upload validator.
        $entries = gallery_upload_entries($files);
        if ($action === 'photo_operation_upload') {
            $operationId = $_POST['operation_id'] ?? null;
            if (!is_string($operationId) || preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1
                || count($entries) !== 1 || $clientThumbnailEntries !== [] || $simCameraMetadata !== null) {
                upload_automation_json(['ok' => false, 'error' => 'invalid_request'], 400);
                return;
            }
            $target = ['id' => $galleryId, 'folder_path' => (string) $gallery['folder_path']];
            $tokenId = (int) $tokenRow['id'];
            $create = upload_automation_bool($_POST['create_thumbnails'] ?? '1', true);
            try {
                $status = upload_automation_store_photo_operation(
                    $target, hash('sha256', 'upload-key:' . $tokenId), $operationId,
                    upload_automation_photo_request_hash($entries[0]['name'], $create, null),
                    $entries[0], $create,
                    static fn(): bool => upload_automation_photo_operation_authorized($token, $tokenId, $target),
                );
                upload_automation_json(['ok' => true] + $status);
            } catch (PhotoUploadOperationConflict) {
                upload_automation_json(['ok' => false, 'error' => 'operation_conflict'], 409);
            } catch (Throwable) {
                upload_automation_json(['ok' => false, 'error' => 'temporarily_unavailable'], 503);
            }
            return;
        }
        // The shared service retains gallery locking and all post-store work.
        $uploadResult = upload_automation_store_images(
            $galleryId,
            $gallery,
            $entries,
            $clientThumbnailEntries,
            $imageClientIds,
            $simCameraMetadata,
        );
        $stored = $uploadResult['stored'];
        $clientThumbnailResult = $uploadResult['client_thumbnails'];
        $simCameraResult = $uploadResult['sim_camera_metadata'];
        $postUploadErrors = $uploadResult['post_upload_errors'];
        // The legacy request flag is interpreted after the original store.
        $createThumbnails = upload_automation_bool(
            $_POST['create_thumbnails'] ?? '1',
            true,
        );
        $derivatives = upload_automation_generate_derivatives(
            $stored,
            $gallery,
            $createThumbnails,
        );
        $thumbnails = $derivatives['created'];
        $thumbnailFailed = $derivatives['failed'];
        $thumbnailErrors = $derivatives['errors'];
        $postUploadErrors = array_merge(
            $postUploadErrors,
            $derivatives['post_upload_errors'],
        );

        try {
            mark_upload_automation_token_used((int) $tokenRow['id']);
        } catch (Throwable $exception) {
            $postUploadErrors[] =
                'API-key last-used timestamp failed: '
                . $exception->getMessage();
        }

        admin_log_event(
            'info',
            'upload_automation.images_uploaded',
            'Upload automation stored images through the existing gallery upload pipeline.',
            [
                'token_id' => (int) $tokenRow['id'],
                'gallery_id' => $galleryId,
                'folder_path' => (string) ($gallery['folder_path'] ?? ''),
                'uploaded' => (int) ($stored['uploaded'] ?? 0),
                'scanned' => (int) ($stored['scanned'] ?? 0),
                'thumbnails' => $thumbnails,
                'thumbnail_failed' => $thumbnailFailed,
                'client_thumbnails_installed' => (int) (
                    $clientThumbnailResult['installed'] ?? 0
                ),
                'client_thumbnails_skipped' => (int) (
                    $clientThumbnailResult['skipped'] ?? 0
                ),
                'client_thumbnails_failed' => (int) (
                    $clientThumbnailResult['failed'] ?? 0
                ),
                'sim_camera_metadata_attached' => (int) (
                    $simCameraResult['attached'] ?? 0
                ),
                'sim_camera_metadata_skipped' => (int) (
                    $simCameraResult['skipped'] ?? 0
                ),
                'post_upload_errors' => array_values(array_unique(array_filter(
                    $postUploadErrors,
                ))),
                'filenames' => array_values(
                    (array) ($stored['filenames'] ?? []),
                ),
                'renamed' => (int) ($stored['renamed'] ?? 0),
                'rename_failures' => array_values(
                    (array) ($stored['rename_failures'] ?? []),
                ),
            ],
        );

        upload_automation_json([
            'ok' => true,
            'gallery_id' => $galleryId,
            'gallery_title' => (string) ($gallery['title'] ?? ''),
            'gallery_url' => gallery_public_url($gallery),
            'edit_url' => admin_edit_gallery_tab_url(
                $galleryId,
                'admin-edit-images',
            ),
            'uploaded' => (int) ($stored['uploaded'] ?? 0),
            'scanned' => (int) ($stored['scanned'] ?? 0),
            'image_ids' => array_map(
                'intval',
                (array) ($stored['image_ids'] ?? []),
            ),
            'filenames' => array_values((array) ($stored['filenames'] ?? [])),
            'renamed' => (int) ($stored['renamed'] ?? 0),
            'rename_warnings' => array_values(
                (array) ($stored['rename_warnings'] ?? []),
            ),
            'rename_failures' => array_values(
                (array) ($stored['rename_failures'] ?? []),
            ),
            'thumbnails' => $thumbnails,
            'thumbnail_failed' => $thumbnailFailed,
            'thumbnail_errors' => array_values(array_unique(array_filter(
                $thumbnailErrors,
            ))),
            'post_upload_errors' => array_values(array_unique(array_filter(
                $postUploadErrors,
            ))),
            'sim_camera_metadata' => [
                'attached' => (int) ($simCameraResult['attached'] ?? 0),
                'skipped' => (int) ($simCameraResult['skipped'] ?? 0),
                'error' => (string) ($simCameraResult['error'] ?? ''),
            ],
            'client_thumbnails' => [
                'installed' => (int) ($clientThumbnailResult['installed'] ?? 0),
                'skipped' => (int) ($clientThumbnailResult['skipped'] ?? 0),
                'failed' => (int) ($clientThumbnailResult['failed'] ?? 0),
                'errors' => array_values(
                    (array) ($clientThumbnailResult['errors'] ?? []),
                ),
            ],
        ]);
    } catch (Throwable $exception) {
        admin_log_event(
            'error',
            'upload_automation.upload_failed',
            'Upload automation request failed.',
            [
                'token_id' => (int) $tokenRow['id'],
                'gallery_id' => $galleryId,
                'error' => $exception->getMessage(),
            ],
        );
        upload_automation_json([
            'ok' => false,
            'error' => $exception->getMessage(),
        ], 422);
    }
}

/**
 * Verify an API-key photo operation still has the same gallery authority.
 *
 * @param string $token Current raw request credential.
 * @param int $tokenId Originally authorized token identifier.
 * @param array{id:int,folder_path:string} $target Originally authorized gallery.
 * @return bool Whether both the credential and physical target binding still match.
 */
function upload_automation_photo_operation_authorized(string $token, int $tokenId, array $target): bool
{
    $current = find_upload_automation_token($token);
    if ($current === null || (int) $current['id'] !== $tokenId
        || (int) $current['gallery_id'] !== $target['id']) {
        return false;
    }
    $gallery = find_gallery($target['id'], true);
    return is_array($gallery) && ($gallery['folder_path'] ?? null) === $target['folder_path'];
}

/**
 * Reserve or read a photo operation through the existing API-key upload entrypoint.
 *
 * @param string $action Exact photo operation state action.
 * @param array{id:int|string,folder_path:string} $gallery Target authorized by the API key.
 * @param array{id:int|string,gallery_id:int|string} $tokenRow Current API-key database row.
 * @param string $token Raw request credential used for currentness checks.
 * @param array<string,mixed> $payload Untrusted JSON request for the scoped operation.
 * @return void Sends the scoped operation state or a bounded refusal.
 */
function upload_automation_handle_photo_operation_state(
    string $action,
    array $gallery,
    array $tokenRow,
    string $token,
    array $payload,
): void {
    $galleryId = (int) $tokenRow['gallery_id'];
    $target = ['id' => $galleryId, 'folder_path' => $gallery['folder_path']];
    $operationId = $payload['operation_id'] ?? null;
    $reserve = $action === 'photo_operation_reserve';
    $allowed = ['action', 'gallery_id', 'operation_id'];
    if ($reserve) {
        $allowed = [...$allowed, 'filename', 'size', 'sha256', 'create_thumbnails'];
    }
    if (($payload['action'] ?? null) !== $action || ($payload['gallery_id'] ?? null) !== $galleryId
        || !is_string($operationId) || preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1
        || array_diff(array_keys($payload), $allowed) !== []) {
        upload_automation_json(['ok' => false, 'error' => 'invalid_request'], 400);
        return;
    }
    $tokenId = (int) $tokenRow['id'];
    $principal = hash('sha256', 'upload-key:' . $tokenId);
    try {
        if ($reserve) {
            $intent = upload_automation_photo_operation_intent($payload);
            if ($intent === null) {
                upload_automation_json(['ok' => false, 'error' => 'invalid_request'], 400);
                return;
            }
            if (!upload_automation_reserve_photo_operation($target, $principal, $intent)) {
                upload_automation_json(['ok' => false, 'error' => 'operation_conflict'], 409);
                return;
            }
        }
        if (!upload_automation_photo_operation_authorized($token, $tokenId, $target)) {
            upload_automation_json(['ok' => false, 'error' => 'target_unavailable'], 404);
            return;
        }
        upload_automation_json(['ok' => true] + upload_automation_photo_operation_status($target, $principal, $operationId));
    } catch (Throwable) {
        upload_automation_json(['ok' => false, 'error' => 'temporarily_unavailable'], 503);
    }
}

/**
 * Generate or revoke a gallery-scoped upload automation API key from the admin UI.
 *
 * @return void Emit the mutation response or redirect to the token manager.
 */
function cms_admin_upload_automation_token(): void
{
    // $wantsJson records side-panel and AJAX requests before any legacy redirect helper can emit HTML.
    $wantsJson = upload_automation_token_request_wants_json();

    if ($wantsJson) {
        // $user stores the current user for JSON requests. Anonymous or expired sessions must return JSON, not a login page.
        $user = current_user();
        if (!$user || (string) ($user['role'] ?? '') !== 'admin') {
            upload_automation_token_json_response(admin_mutation_error_envelope(
                t('auth.admin_required', 'Admin access is required.'),
                'auth.admin_required',
                upload_automation_token_mutation_descriptor(
                    (string) ($_POST['action'] ?? 'create'),
                ),
            ), 403);
            return;
        }

        if (!upload_automation_token_csrf_valid()) {
            upload_automation_token_json_response(admin_mutation_error_envelope(
                t('security.invalid_csrf', 'Invalid CSRF token.'),
                'security.invalid_csrf',
                upload_automation_token_mutation_descriptor(
                    (string) ($_POST['action'] ?? 'create'),
                ),
            ), 400);
            return;
        }
    } else {
        require_admin();
        verify_csrf();
    }

    // $galleryId stores the gallery whose automation keys are being changed.
    $galleryId = (int) ($_POST['gallery_id'] ?? 0);
    // $gallery stores the gallery being edited.
    $gallery = find_gallery($galleryId, true) ?: find_gallery($galleryId);
    if (!$gallery) {
        if ($wantsJson) {
            upload_automation_token_json_response(admin_mutation_error_envelope(
                t('admin.gallery_not_found', 'Gallery not found.'),
                'gallery.not_found',
                upload_automation_token_mutation_descriptor(
                    (string) ($_POST['action'] ?? 'create'),
                ),
            ), 404);
            return;
        }
        cms_not_found();
        return;
    }

    // $action stores the requested token management action.
    $action = (string) ($_POST['action'] ?? 'create');
    // $tokenId stores the created or revoked database row for JSON callers.
    $tokenId = 0;
    // $notice stores the message returned to the caller after a mutation.
    $notice = '';
    // $actionOk records whether the mutation completed or failed before the response is emitted.
    $actionOk = true;
    // $failureStatus stores the HTTP code for JSON callers without exposing raw database errors.
    $failureStatus = 422;

    try {
        if ($action === 'revoke') {
            // $tokenId stores the database row to revoke.
            $tokenId = (int) ($_POST['token_id'] ?? 0);
            if (!revoke_gallery_upload_automation_token($galleryId, $tokenId)) {
                throw new RuntimeException(t(
                    'upload_automation.error.revoke_failed',
                    'The selected API key could not be revoked.',
                ));
            }
            admin_log_event(
                'info',
                'upload_automation.token_revoked',
                'Admin revoked a gallery upload automation API key.',
                [
                    'gallery_id' => $galleryId,
                    'token_id' => $tokenId,
                ],
            );
            $notice = t(
                'upload_automation.notice.revoked',
                'Upload automation API key revoked.',
            );
            flash_message('admin_notice', $notice);
        } else {
            // $user stores the current admin user that created the key.
            $user = current_user();
            // $created stores the new API key. The raw token is put into the session for one display only.
            $created = create_gallery_upload_automation_token(
                $galleryId,
                $user ? (int) $user['id'] : null,
                (string) ($_POST['label'] ?? ''),
            );
            $tokenId = (int) $created['id'];
            $_SESSION['upload_automation_new_token_' . $galleryId] =
                $created['token'];
            admin_log_event(
                'info',
                'upload_automation.token_created',
                'Admin created a gallery upload automation API key.',
                [
                    'gallery_id' => $galleryId,
                    'token_id' => $tokenId,
                    'label' => (string) $created['label'],
                ],
            );
            $notice = t(
                'upload_automation.notice.created',
                'Upload automation API key created. Copy it now. It will not be shown again.',
            );
            flash_message('admin_notice', $notice);
        }
    } catch (Throwable $exception) {
        $actionOk = false;
        $notice = $exception->getMessage();
        if ($exception instanceof MutationSchemaUnavailableException) {
            $failureStatus = $exception->state === 'unknown' ? 503 : 409;
        }
        admin_log_event(
            'error',
            'upload_automation.token_action_failed',
            'Upload automation API-key management failed.',
            [
                'gallery_id' => $galleryId,
                'action' => $action === 'revoke' ? 'revoke' : 'create',
                'schema_state' => $exception
                instanceof MutationSchemaUnavailableException
                    ? $exception->state
                    : 'not_schema_policy',
            ],
        );
        flash_message('admin_notice', $notice);
    }

    // $returnUrl stores the page or panel route that should be refreshed after the mutation.
    $returnUrl = upload_automation_token_return_url($galleryId);
    if ($wantsJson) {
        // $normalizedAction stores the stable lifecycle verb emitted by both canonical and compatibility fields.
        $normalizedAction = $action === 'revoke' ? 'revoke' : 'create';
        // $mutation stores typed identity for the API-key row changed by this request.
        $mutation = upload_automation_token_mutation_descriptor(
            $normalizedAction,
            $tokenId,
        );
        if ($actionOk) {
            // $payload stores the canonical side-panel completion envelope. API-key changes have no public gallery context.
            $payload = admin_mutation_success_envelope(
                $notice,
                $mutation,
                admin_mutation_panel_metadata('gallery-edit', $returnUrl, true),
                [],
                ['redirect_url' => $returnUrl],
            );
        } else {
            // $payload stores a canonical expected-error envelope while preserving the direct-page fallback target.
            $payload = admin_mutation_error_envelope(
                $notice,
                'upload_automation.token_' . $normalizedAction . '_failed',
                $mutation,
                ['redirect_url' => $returnUrl],
            );
        }

        // Temporary compatibility fields remain while older deployed JavaScript may still read the legacy token response.
        $payload += [
            'refresh_url' => $returnUrl,
            'gallery_id' => $galleryId,
            'action' => $normalizedAction,
            'token_id' => $tokenId,
        ];
        upload_automation_token_json_response(
            $payload,
            $actionOk ? 200 : $failureStatus,
        );
        return;
    }

    redirect_to($returnUrl);
}

/**
 * Return whether the API-key mutation request expects a JSON response.
 *
 * This mirrors the shared admin JSON detector, but it is local to this
 * controller so the token endpoint can decide before legacy helpers have a
 * chance to redirect to an HTML login or error page.
 *
 * @return bool True when the request came from the side panel or another AJAX caller.
 */
function upload_automation_token_request_wants_json(): bool
{
    return admin_wants_json();
}

/**
 * Build the canonical mutation descriptor for one gallery-scoped API-key lifecycle action.
 *
 * The gallery owns the key but the stable mutated entity is the token row itself. A failed
 * create can legitimately have no entity id yet, while a revoke keeps the submitted row id.
 *
 * @param string $action Requested create or revoke action.
 * @param int $tokenId Created or revoked token row id when known.
 * @return array{type:string,entity:string,action:string,entity_ids:array<int,int>} Typed descriptor for the token mutation.
 */
function upload_automation_token_mutation_descriptor(
    string $action,
    int $tokenId = 0,
): array {
    $normalizedAction = $action === 'revoke' ? 'revoke' : 'create';
    return admin_mutation_descriptor(
        'upload_automation.token.' . $normalizedAction,
        'upload_automation_token',
        $normalizedAction,
        $tokenId > 0 ? [$tokenId] : [],
    );
}

/**
 * Return whether the submitted API-key form contains the current CSRF token.
 *
 * @return bool True when the submitted token matches the active session token.
 */
function upload_automation_token_csrf_valid(): bool
{
    // $token stores the submitted CSRF value from the API-key create or revoke form.
    $token = (string) ($_POST['csrf_token'] ?? '');
    return $token !== ''
        && hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token);
}

/**
 * Emit a JSON response for side-panel API-key mutations and stop no further processing.
 *
 * @param array<string,mixed> $payload JSON-safe response payload.
 * @param int $status HTTP status code to send with the response.
 * @return void Emit the JSON response.
 */
function upload_automation_token_json_response(
    array $payload,
    int $status = 200,
): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Resolve the post-action URL for upload automation API-key forms.
 *
 * @param int $galleryId Gallery id submitted by the token-management form.
 * @return string Safe same-site admin URL that preserves the API manager context.
 */
function upload_automation_token_return_url(int $galleryId): string
{
    // $fallbackUrl keeps legacy gallery-editor forms working when no explicit return URL was submitted.
    $fallbackUrl = admin_edit_gallery_tab_url($galleryId, 'admin-edit-api');
    // $returnUrl stores the current admin page submitted by newer API-manager forms.
    $returnUrl = trim((string) ($_POST['return_url'] ?? ''));
    if ($returnUrl !== '') {
        // $safeReturnUrl is same-site only and rejects login/setup targets through the existing redirect sanitizer.
        $safeReturnUrl = sanitize_login_return_target($returnUrl, $fallbackUrl);
        if (upload_automation_return_url_allowed($safeReturnUrl, $galleryId)) {
            return $safeReturnUrl;
        }
    }

    // $returnContext stores an explicit stable context for forms that should not map to gallery edit tabs.
    $returnContext = (string) ($_POST['return_context'] ?? '');
    if ($returnContext === 'api_manager') {
        return url_for('admin_api_manager');
    }

    // $returnTab stores the older gallery-editor tab target used by existing forms.
    $returnTab = admin_edit_gallery_tab_id(
        (string) ($_POST['return_tab'] ?? ''),
    ) ?: 'admin-edit-api';
    return admin_edit_gallery_tab_url($galleryId, $returnTab);
}

/**
 * Return whether a token-management return URL is valid for API-manager workflows.
 *
 * @param string $url Same-site URL after base redirect sanitization.
 * @param int $galleryId Gallery id submitted by the token-management form.
 * @return bool True when the URL points back to the dedicated API manager or this gallery's API editor tab.
 */
function upload_automation_return_url_allowed(string $url, int $galleryId): bool
{
    // $parts stores the URL components used to validate the route without trusting the raw submitted string.
    $parts = parse_url($url);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host'])) {
        return false;
    }

    // $queryParams stores index.php route parameters when the app is using query-string routing.
    $queryParams = [];
    parse_str((string) ($parts['query'] ?? ''), $queryParams);
    // $page stores the front-controller page name.
    $page = (string) ($queryParams['page'] ?? '');
    if ($page === 'admin_api_manager') {
        return true;
    }

    if ($page !== 'admin_edit_gallery') {
        return false;
    }

    // $postedGalleryId stores the gallery id embedded in the return URL. It must match the form target.
    $postedGalleryId = (int) ($queryParams['id'] ?? 0);
    if ($postedGalleryId !== $galleryId) {
        return false;
    }

    // $tab stores the tab requested by the return URL. Empty is accepted for older URLs, otherwise require a valid tab.
    $tab = (string) ($queryParams['tab'] ?? '');
    return $tab === '' || admin_edit_gallery_tab_id($tab) !== '';
}

/**
 * Render gallery-scoped API keys and copyable upload/import URLs.
 *
 * @param array{id:int|string,title?:string,name?:string} $gallery Gallery row containing its id and display data.
 * @param string $returnTab Admin editor tab to restore after token management.
 * @return void Render the gallery-scoped token controls when the gallery id is valid.
 */
function render_admin_gallery_upload_automation_panel(
    array $gallery,
    string $returnTab = 'admin-edit-api',
): void {
    $galleryId = (int) ($gallery['id'] ?? 0);
    if ($galleryId <= 0) {
        return;
    }

    $schemaReady = upload_automation_schema_ready();
    $schemaMessage = '';
    if (!$schemaReady) {
        $schemaStatus = upload_automation_schema_status();
        $schemaMessage = schema_inspection_is_unknown($schemaStatus)
            ? t(
                'upload_automation.schema_unknown',
                'Upload automation is temporarily unavailable because its database schema could not be verified. No API-key changes are allowed until the database inspection succeeds.',
            )
            : t(
                'upload_automation.migration_required',
                'Upload automation needs a pending database migration before API keys can be generated.',
            );
    }

    $newToken = '';
    $tokens = [];
    $endpoint = '';
    $migrationUrl = '';
    if ($schemaReady) {
        $newToken = (string) (
            $_SESSION['upload_automation_new_token_' . $galleryId] ?? ''
        );
        unset($_SESSION['upload_automation_new_token_' . $galleryId]);
        $tokens = gallery_upload_automation_tokens($galleryId);
        $endpoint = absolute_public_url(url_for('upload_automation_upload'));
        if (feature_capability_effective_enabled('gallery_migration')) {
            $migrationUrl = absolute_public_url(
                url_for('gallery_migration_manifest'),
            );
        }
    }
    $returnUrl = admin_edit_gallery_tab_url($galleryId, $returnTab);
    \Gallery\Views\view_render_admin_gallery_upload_automation_panel([
        'gallery_id' => $galleryId,
        'schema_ready' => $schemaReady,
        'schema_message' => $schemaMessage,
        'endpoint' => $endpoint,
        'migration_url' => $migrationUrl,
        'new_token' => $newToken,
        'token_action_url' => url_for('admin_upload_automation_token'),
        'csrf_html' => csrf_field(),
        'return_tab' => $returnTab,
        'return_url' => $returnUrl,
        'tokens' => $tokens,
    ]);
}

/**
 * Render the admin-wide upload automation manager.
 *
 * @return void Render the manager page and its prepared token data.
 */
function cms_admin_api_manager(): void
{
    require_admin();
    admin_render_profile_start('admin_api_manager');

    $schemaReady = upload_automation_schema_ready();
    $schemaMessage = '';
    if (!$schemaReady) {
        $schemaStatus = upload_automation_schema_status();
        $schemaMessage = schema_inspection_is_unknown($schemaStatus)
            ? t(
                'upload_automation.schema_unknown',
                'Upload automation is temporarily unavailable because its database schema could not be verified. No API-key changes are allowed until the database inspection succeeds.',
            )
            : t(
                'upload_automation.migration_required',
                'Upload automation needs a pending database migration before API keys can be generated.',
            );
    }

    $tokens = [];
    if ($schemaReady) {
        foreach (upload_automation_tokens_for_manager() as $token) {
            $galleryId = (int) ($token['gallery_id'] ?? 0);
            $galleryTitle = (string) ($token['gallery_title'] ?? '');
            $token['gallery_url'] = admin_edit_gallery_tab_url(
                $galleryId,
                'admin-edit-api',
            );
            $token['gallery_label'] = $galleryTitle !== ''
                ? $galleryTitle
                : '#' . $galleryId;
            $tokens[] = $token;
        }
    }

    \Gallery\Views\view_render_admin_api_manager([
        'title' => t('admin.upload_automation.manager_title', 'API manager'),
        'dashboard_url' => url_for('admin'),
        'notice' => (string) flash_message('admin_notice'),
        'schema_ready' => $schemaReady,
        'schema_message' => $schemaMessage,
        'tokens' => $tokens,
        'token_action_url' => url_for('admin_upload_automation_token'),
        'csrf_html' => csrf_field(),
        'return_url' => url_for('admin_api_manager'),
    ]);
}
