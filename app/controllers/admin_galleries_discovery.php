<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_galleries_discovery.php
 * Module Type: Refactored Module
 *
 * Purpose:
 *   Handles admin discovery, import, and create-gallery workflows.
 *
 * Responsibilities:
 *   - Keep behavior compatible with the previous combined implementation
 *   - Expose focused functions for one admin or thumbnail responsibility
 *   - Avoid coupling unrelated workflows into one large source file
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
 *   2026-09-02
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use const Gallery\Core\ADMIN_GALLERY_DISCOVERY_DEFAULT_BATCH_SIZE;
use const Gallery\Core\ADMIN_GALLERY_DISCOVERY_MAX_BATCH_SIZE;
use function Gallery\Core\csrf_field;
use function Gallery\Core\csrf_token;
use function Gallery\Core\flash_message;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\admin_mutation_descriptor;
use function Gallery\Core\admin_mutation_gallery_is_rendered_in_context;
use function Gallery\Core\admin_mutation_gallery_membership_postcondition;
use function Gallery\Core\admin_mutation_error_envelope;
use function Gallery\Core\admin_mutation_panel_metadata;
use function Gallery\Core\admin_mutation_postcondition;
use function Gallery\Core\admin_mutation_public_gallery_context;
use function Gallery\Core\admin_mutation_success_envelope;
use function Gallery\Core\redirect_to;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\admin_gallery_discovery_delete_requested_paths;
use function Gallery\Services\admin_gallery_discovery_job_status;
use function Gallery\Services\admin_gallery_discovery_move_requested_photos;
use function Gallery\Services\admin_gallery_discovery_process_job;
use function Gallery\Services\admin_gallery_discovery_start_job;
use function Gallery\Services\create_empty_gallery;
use function Gallery\Services\find_gallery;
use function Gallery\Services\gallery_visibility_storage_value;
use function Gallery\Services\import_galleries;
use function Gallery\Services\import_galleries_without_thumbnails;
use function Gallery\Services\t;
use function Gallery\Views\view_render_admin_gallery_date_range_fields;
use function Gallery\Views\view_render_admin_new_gallery_fields;
use function Gallery\Views\view_render_admin_new_gallery_side_panel;
use function Gallery\Views\view_render_gallery_description_formatting_hint;
use function Gallery\Services\admin_log_event;
use Gallery\Services\AdminOperationRefusal;
use Gallery\Services\LinkedGalleryReservationUnavailable;
use function Gallery\Core\current_user;
use function Gallery\Services\admin_operation_begin;
use function Gallery\Services\admin_operation_complete;
use function Gallery\Services\admin_operation_fail;
use function Gallery\Services\admin_operation_fingerprint;
use function Gallery\Services\admin_operation_form_key;
use function Gallery\Services\admin_operation_require_key;

require_once dirname(__DIR__) . '/services/admin_operation_keys.php';
require_once dirname(__DIR__) . '/services/gallery_creation_preferences.php';

/**
 * Bound processing for one asynchronous directory discovery request.
 * Type: int. Units: seconds. Scope: one Admin gallery discovery request.
 * Consumers: cms_admin_discover_ajax() time-limit configuration.
 * Rationale: preserve the existing two-minute allowance for bounded batches.
 */
const ADMIN_GALLERY_DISCOVERY_TIME_LIMIT_SECONDS = 120;

/**
 * Render the Admin gallery discovery page or process its Ajax batches.
 *
 * The visible page no longer performs filesystem recursion during initial
 * rendering. Browser-side JavaScript starts or resumes a small-batch discovery
 * job and renders the import table when the scan is complete.
 *
 * @return void Renders the page or delegates its Ajax request.
 */
function cms_admin_discover(): void
{
    require_admin();

    if (request_method() === 'POST' && admin_wants_json()) {
        cms_admin_discover_ajax();
        return;
    }

    if (request_method() === 'POST') {
        verify_csrf();
        redirect_to(url_for('admin_discover'));
    }

    $jobToken = preg_replace(
        '/[^A-Fa-f0-9]/',
        '',
        (string) ($_GET['job_token'] ?? ''),
    ) ?: '';

    \Gallery\Views\view_render_admin_gallery_discovery_page([
        'title' => t('admin.galleries.discover_title'),
        'back_url' => url_for('admin'),
        'back_label' => t('admin.common.back_to_dashboard'),
        'shell' => admin_gallery_discovery_shell_view_model($jobToken),
    ]);
}

/**
 * Process one Admin gallery discovery Ajax action.
 * @return void Emits authenticated bounded discovery progress while retaining the caller's job map in the session.
 */
function cms_admin_discover_ajax(): void
{
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }

    $bufferLevel = ob_get_level();
    ob_start();
    try {
        verify_csrf();
        @set_time_limit(ADMIN_GALLERY_DISCOVERY_TIME_LIMIT_SECONDS);

        $action = (string) ($_POST['action'] ?? 'step');
        $token = preg_replace(
            '/[^A-Fa-f0-9]/',
            '',
            (string) ($_POST['job_token'] ?? ''),
        ) ?: '';
        $batchSize = max(1, min(
            ADMIN_GALLERY_DISCOVERY_MAX_BATCH_SIZE,
            (int) (
                $_POST['batch_size']
                ?? ADMIN_GALLERY_DISCOVERY_DEFAULT_BATCH_SIZE
            ),
        ));

        if (
            !isset($_SESSION['admin_gallery_discovery_jobs'])
            || !is_array($_SESSION['admin_gallery_discovery_jobs'])
        ) {
            $_SESSION['admin_gallery_discovery_jobs'] = [];
        }
        $jobs = &$_SESSION['admin_gallery_discovery_jobs'];
        if ($action === 'start') {
            $state = admin_gallery_discovery_start_job($jobs);
        } elseif ($action === 'status') {
            $state = admin_gallery_discovery_job_status($token, $jobs);
        } else {
            $state = admin_gallery_discovery_process_job(
                $token,
                $jobs,
                $batchSize,
            );
        }

        $payload = admin_gallery_discovery_controller_payload($state);
        $discardedOutput = (string) ob_get_clean();
        if (trim($discardedOutput) !== '') {
            admin_log_event(
                'warning',
                'gallery.discovery_response_output_discarded',
                'Gallery discovery produced output before its JSON response.',
                [
                    'discarded_output_preview' => mb_substr(
                        trim(preg_replace('/\s+/', ' ', $discardedOutput)),
                        0,
                        500,
                    ),
                ],
                ['category' => 'other', 'severity' => 'warning'],
            );
        }
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        admin_gallery_discovery_json_response($payload);
    } catch (Throwable $exception) {
        $discardedOutput = (string) ob_get_clean();
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        admin_log_event(
            'error',
            'gallery.discovery_failed',
            'Gallery discovery Ajax request failed.',
            [
                'error' => $exception->getMessage(),
                'discarded_output_preview' => $discardedOutput !== ''
                    ? mb_substr(
                        trim(preg_replace('/\s+/', ' ', $discardedOutput)),
                        0,
                        500,
                    )
                    : null,
            ],
            ['category' => 'other', 'severity' => 'error'],
        );
        admin_gallery_discovery_json_response([
            'ok' => false,
            'status' => 'error',
            'done' => true,
            'error' => $exception->getMessage(),
            'message' => $exception->getMessage(),
        ]);
    }
}

/**
 * Build the JSON payload consumed by the Admin discovery browser module.
 *
 * @param array<string, mixed> $state Discovery service state.
 * @return array<string, mixed> JSON-safe controller payload.
 */
function admin_gallery_discovery_controller_payload(array $state): array
{
    $status = (string) ($state['status'] ?? 'running');
    $processed = (int) ($state['processed_directories'] ?? 0);
    $total = (int) ($state['discovered_directories'] ?? 0);
    $candidateCount = (int) ($state['candidate_count'] ?? 0);
    $metadataOnlyCount = (int) ($state['metadata_only_count'] ?? 0);
    $message = (string) ($state['message'] ?? '');

    if ($message === '') {
        if ($status === 'complete') {
            if ($candidateCount > 0) {
                $message = t(
                    'admin.galleries.discovery_done_with_candidates',
                    'Discovery complete. Found {count} folder(s) that need a decision.',
                    ['count' => (string) $candidateCount],
                );
            } elseif ($metadataOnlyCount > 0) {
                $message = t(
                    'admin.galleries.discovery_done_metadata_only',
                    'Discovery complete. No importable photo folders found. Ignored {count} metadata-only folder(s).',
                    ['count' => (string) $metadataOnlyCount],
                );
            } else {
                $message = t('admin.galleries.discover_none_found');
            }
        } elseif ($status === 'missing') {
            $message = t(
                'admin.galleries.discovery_missing_job',
                'Discovery progress expired. Start the scan again.',
            );
        } elseif ($status === 'error') {
            $message = t(
                'admin.galleries.discovery_failed',
                'Gallery discovery failed.',
            );
        } else {
            $message = t(
                'admin.galleries.discovery_running',
                'Scanning gallery folders...',
            );
        }
    }

    $payload = [
        'ok' => !empty($state['ok']),
        'status' => $status,
        'done' => !empty($state['done']),
        'job_token' => (string) ($state['job_token'] ?? ''),
        'processed_directories' => $processed,
        'discovered_directories' => $total,
        'queued_directories' => (int) ($state['queued_directories'] ?? 0),
        'candidate_count' => $candidateCount,
        'metadata_only_count' => $metadataOnlyCount,
        'percent' => (float) ($state['percent'] ?? 0.0),
        'message' => $message,
        'result_url' => url_for('admin_discover', [
            'job_token' => (string) ($state['job_token'] ?? ''),
        ]),
        'errors' => is_array($state['errors'] ?? null) ? $state['errors'] : [],
    ];

    if (is_array($state['candidates'] ?? null)) {
        $payload['candidates'] = $state['candidates'];
    }

    return $payload;
}

/**
 * Emit a JSON response for Admin discovery endpoints.
 *
 * @param array<string, mixed> $payload Controller-prepared response payload.
 * @return void Emit a JSON response with its content type header.
 */
function admin_gallery_discovery_json_response(array $payload): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Render the dynamic discovery shell used by the browser-side progress module.
 *
 * @param string $jobToken Existing completed or running job token from the query string.
 * @return void Emits the discovery shell HTML.
 */
function render_admin_gallery_discovery_shell(string $jobToken = ''): void
{
    \Gallery\Views\view_render_admin_gallery_discovery_shell(admin_gallery_discovery_shell_view_model(
        $jobToken,
    ));
}

/**
 * Build presentation state for the browser-driven Admin gallery discovery shell.
 *
 * @param string $jobToken Existing job token exposed to the browser.
 * @return array{endpoint:string,import_url:string,csrf_token:string,job_token:string,intro:string,starting_message:string,move_placeholder:string,gallery_options_html:string} Browser discovery shell state.
 */
function admin_gallery_discovery_shell_view_model(string $jobToken = ''): array
{
    return [
        'endpoint' => url_for('admin_discover'),
        'import_url' => url_for('admin_import'),
        'csrf_token' => csrf_token(),
        'job_token' => $jobToken,
        'intro' => t(
            'admin.galleries.discovery_intro',
            'Discovery now runs in browser-driven batches, so large gallery folders no longer freeze the Admin page.',
        ),
        'starting_message' => t(
            'admin.galleries.discovery_starting',
            'Preparing gallery discovery...',
        ),
        'move_placeholder' => t(
            'admin.galleries.discover_move_target_placeholder',
            'Choose existing destination gallery',
        ),
        'gallery_options_html' => gallery_options_for_select(0),
    ];
}

/**
 * Process the submitted discovery follow-up action.
 *
 * @return void Emits JSON or redirects after reporting the action result.
 */
function cms_admin_import(): void
{
    require_admin();
    verify_csrf();

    // $action stores the requested discovery follow-up operation from the dynamic table.
    $action = (string) ($_POST['discovery_action'] ?? 'import_in_place');
    // $wantsJson stores whether the browser-side thumbnail job expects a JSON result.
    $wantsJson =
        !empty($_POST['ajax'])
        || str_contains(
            (string) ($_SERVER['HTTP_ACCEPT'] ?? ''),
            'application/json',
        );

    if ($wantsJson) {
        // $result stores the selected discovery action result returned to JavaScript.
        $result = admin_gallery_discovery_import_action_result(
            $action,
            $_POST,
            false,
        );
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            $result,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        return;
    }

    // $result stores the selected discovery action result displayed after redirect.
    $result = admin_gallery_discovery_import_action_result(
        $action,
        $_POST,
        !empty($_POST['create_thumbnails']),
    );
    admin_gallery_discovery_flash_action_result($result);
    redirect_to(url_for('admin'));
}

/**
 * Execute the selected discovery follow-up action.
 *
 * @param string $action Posted discovery action name.
 * @param array<string, mixed> $post Posted form data.
 * @param bool $createThumbnails Create thumbnails during the synchronous non-Ajax import path.
 * @return array<string, mixed> Action result for flash messages or JSON.
 */
function admin_gallery_discovery_import_action_result(
    string $action,
    array $post,
    bool $createThumbnails,
): array {
    // $folders stores selected discovered folder paths from the browser table.
    $folders = is_array($post['folders'] ?? null) ? $post['folders'] : [];

    try {
        if ($action === 'delete_from_disk') {
            return admin_gallery_discovery_delete_requested_paths($folders);
        }

        if ($action === 'move_photos') {
            return admin_gallery_discovery_move_requested_photos(
                $folders,
                (int) ($post['target_gallery_id'] ?? 0),
            );
        }

        // $result stores the legacy in-place import result.
        $result = $createThumbnails
            ? import_galleries($folders, true)
            : import_galleries_without_thumbnails($folders);
        $result['ok'] = true;
        $result['action'] = 'import_in_place';
        if (!isset($result['gallery_ids'])) {
            $result['gallery_ids'] = [];
        }
        return $result;
    } catch (LinkedGalleryReservationUnavailable) {
        return [
            'ok' => false,
            'action' => in_array($action, ['delete_from_disk', 'move_photos'], true)
                ? $action : 'import_in_place',
            'error' => t(
                'admin.operation.operation_needs_reconciliation',
                'An earlier attempt may have changed gallery data. Keep its key and reconcile that attempt before starting replacement work.',
            ),
        ];
    }
}

/**
 * Store a human-readable flash message for a discovery follow-up action.
 *
 * @param array<string, mixed> $result Action result returned by the service layer.
 * @return void Adds the action result to the Admin flash message queue.
 */
function admin_gallery_discovery_flash_action_result(array $result): void
{
    if (empty($result['ok']) && !empty($result['error'])) {
        flash_message('admin_notice', (string) $result['error']);
        return;
    }

    $action = (string) ($result['action'] ?? 'import_in_place');
    if ($action === 'delete_from_disk') {
        flash_message('admin_notice', t(
            'admin.galleries.discover_delete_result',
            'Deleted {folders} folder(s) and {files} file(s) from disk. Skipped {skipped} item(s).',
            [
                'folders' => (string) (int) ($result['deleted_folders'] ?? 0),
                'files' => (string) (int) ($result['deleted_files'] ?? 0),
                'skipped' => (string) (int) ($result['skipped'] ?? 0),
            ],
        ));
        return;
    }

    if ($action === 'move_photos') {
        flash_message('admin_notice', t(
            'admin.galleries.discover_move_result',
            'Moved {moved} photo file(s), scanned {images} image(s) into the destination gallery, and removed {folders} empty source folder(s).',
            [
                'moved' => (string) (int) ($result['moved'] ?? 0),
                'images' => (string) (int) ($result['scanned'] ?? 0),
                'folders' => (string) (int) (
                    $result['source_folders_cleaned'] ?? 0
                ),
            ],
        ));
        return;
    }

    flash_message('admin_notice', t(
        'admin.galleries.import_result',
        'Imported {galleries} gallery folder(s), scanned {images} image(s), and created {thumbnails} thumbnail(s).',
        [
            'galleries' => (string) (int) ($result['imported'] ?? 0),
            'images' => (string) (int) ($result['scanned'] ?? 0),
            'thumbnails' => (string) (int) ($result['thumbnails'] ?? 0),
        ],
    ));
}

/**
 * Map closed operation-domain refusals at the HTTP boundary shared by create/upload.
 *
 * @param AdminOperationRefusal $refusal Bounded domain reason, without transport state.
 * @return int Central immutable HTTP status for the owning controller.
 */
function admin_operation_refusal_status(AdminOperationRefusal $refusal): int
{
    return match ($refusal->reason) {
        'operation_payload_invalid'
            => \Gallery\Core\HTTP_STATUS_UNPROCESSABLE_ENTITY,
        'operation_storage_unavailable',
        'operation_outcome_unknown',
            => \Gallery\Core\HTTP_STATUS_SERVICE_UNAVAILABLE,
        default => \Gallery\Core\HTTP_STATUS_CONFLICT,
    };
}

/**
 * Handle authenticated create requests, durably recording success before response output.
 *
 * @return void Render a keyed form, send a JSON result, or redirect the direct-page fallback.
 */
function cms_admin_new_gallery(): void
{
    require_admin();
    // $prefillParentId stores the gallery that should be pre-selected when this form is opened from a public gallery page.
    $prefillParentId = selected_gallery_id_from_query('parent_id');
    // $prefillParentGallery stores the validated parent gallery record used for contextual helper text.
    $prefillParentGallery = $prefillParentId > 0
        ? find_gallery($prefillParentId)
        : null;
    // $isPanelRequest stores whether the create form should render as a reusable side-panel fragment.
    $isPanelRequest = admin_gallery_create_panel_request();
    // $error stores an intermediate value used by the surrounding gallery workflow.
    $error = '';
    if (request_method() === 'POST') {
        verify_csrf();
        $operationClaim = null;
        header('Cache-Control: private, no-store');
        try {
            $operationKey = admin_operation_require_key(
                $_POST['operation_key'] ?? null,
            );
            $input = admin_new_gallery_input_from_post();
            $draftRef = (string) ($input['simbrief_draft_ref'] ?? '');
            $draft = null;
            if ($draftRef !== '') {
                if (!\Gallery\Services\feature_capability_effective_enabled(
                    'simbrief',
                )) {
                    throw new \RuntimeException(
                        'SimBrief integration is disabled. Remove the draft or enable the feature.',
                    );
                }
                $draft = \Gallery\Services\simbrief_description_draft_read(
                    (int) (current_user()['id'] ?? 0),
                    $draftRef,
                );
            }
            if (
                (
                    !empty($input['remember_simbrief_pilot_id'])
                    || !empty($input['remember_simbrief_pilot_name'])
                    || !empty($input['remember_content_language'])
                )
                && !\Gallery\Services\gallery_creation_preferences_available()
            ) {
                throw new \RuntimeException(
                    'Gallery creation defaults are unavailable. Run pending migrations.',
                );
            }
            \Gallery\Services\gallery_creation_preferences_validate($input);
            $operationClaim = admin_operation_begin(
                (int) (current_user()['id'] ?? 0),
                $operationKey,
                'gallery.create',
                admin_operation_fingerprint('gallery.create', $input),
            );
            if (!empty($operationClaim['replay'])) {
                $response = $operationClaim['response'];
            } else {
                // $gallery stores an intermediate value used by the surrounding gallery workflow.
                $gallery = admin_create_gallery_from_input($input);
                $warnings = [];
                if (is_array($draft)) {
                    try {
                        $attached = \Gallery\Services\simbrief_description_draft_attach(
                            $gallery,
                            $draft,
                        );
                        if (empty($attached['ofp']['saved'])) {
                            $warnings[] = t(
                                'admin.simbrief.create_ofp_warning',
                                'The gallery was created, but its SimBrief OFP could not be saved.',
                            );
                        }
                        if (empty($attached['route']['saved'])) {
                            $warnings[] = t(
                                'admin.simbrief.create_route_warning',
                                'The gallery was created, but its flight route map could not be saved.',
                            );
                        }
                    } catch (Throwable $exception) {
                        $warnings[] = t(
                            'admin.simbrief.create_attach_warning',
                            'The gallery was created, but the SimBrief flight data could not be attached.',
                        );
                    }
                }
                if (
                    !empty($input['remember_simbrief_pilot_id'])
                    || !empty($input['remember_simbrief_pilot_name'])
                    || !empty($input['remember_content_language'])
                ) {
                    try {
                        \Gallery\Services\gallery_creation_preferences_remember(
                            (int) (current_user()['id'] ?? 0),
                            $input,
                        );
                    } catch (Throwable $exception) {
                        $warnings[] = t(
                            'admin.gallery_editor.defaults_warning',
                            'The gallery was created, but your new defaults could not be saved.',
                        );
                    }
                }
                $gallery['_creation_warnings'] = $warnings;
                $response = admin_operation_complete(
                    $operationClaim,
                    admin_new_gallery_success_response($gallery),
                );
            }
            if (admin_wants_json()) {
                header('Content-Type: application/json');
                echo json_encode($response);
                return;
            }
            flash_message('admin_notice', t('admin.galleries.folder_created'));
            redirect_to((string) $response['fallback']['redirect_url']);
        } catch (Throwable $exception) {
            admin_operation_fail($operationClaim);
            if (
                $operationClaim
                && empty($operationClaim['replay'])
                && !$exception instanceof AdminOperationRefusal
                && !
                    $exception
                    instanceof \Gallery\Services\GalleryCatalogConflict

            ) {
                $exception = new AdminOperationRefusal(
                    'operation_outcome_unknown',
                    'The operation may have changed gallery data. Retain its key and reconcile the original attempt before retrying replacement work.',
                );
            }
            // $error stores an intermediate value used by the surrounding gallery workflow.
            $error = $exception->getMessage();
            $catalogConflict =
                $exception instanceof \Gallery\Services\GalleryCatalogConflict;
            $operationRefusal = $exception instanceof AdminOperationRefusal;
            if ($operationRefusal) {
                http_response_code(admin_operation_refusal_status($exception));
            }
            if ($catalogConflict) {
                http_response_code(\Gallery\Core\HTTP_STATUS_CONFLICT);
            }
            admin_log_event(
                'error',
                'gallery.folder_create_failed',
                t('admin.galleries.log_empty_folder_failed'),
                ['error' => $error],
            );
            if (admin_wants_json()) {
                http_response_code(
                    $operationRefusal
                        ? admin_operation_refusal_status($exception)
                        : (
                            $catalogConflict
                                ? \Gallery\Core\HTTP_STATUS_CONFLICT
                                : 422
                        ),
                );
                header('Content-Type: application/json');
                echo json_encode(admin_mutation_error_envelope(
                    $error,
                    $operationRefusal
                        ? $exception->reason
                        : (
                            $catalogConflict
                                ? 'gallery_catalog_conflict'
                                : 'gallery_create_failed'
                        ),
                    admin_mutation_descriptor(
                        'gallery.create',
                        'gallery',
                        'create',
                        $catalogConflict ? [$exception->galleryId] : [],
                    ),
                ));
                return;
            }
        }
    }

    if ($error !== '' && request_method() === 'POST') {
        $prefillParentId = (int) ($_POST['parent_id'] ?? $prefillParentId);
        $prefillParentGallery = $prefillParentId > 0
            ? find_gallery($prefillParentId)
            : null;
    }
    if ($isPanelRequest) {
        header('Content-Type: text/html; charset=UTF-8');
        render_admin_new_gallery_side_panel(
            $prefillParentId,
            $prefillParentGallery,
            $error,
        );
        return;
    }

    \Gallery\Views\view_render_admin_new_gallery_page([
        'title' => t('admin.gallery_editor.create_gallery', 'Create gallery'),
        'dashboard_url' => url_for('admin'),
        'dashboard_label' => t('admin.common.back_to_dashboard'),
        'galleries_url' => url_for('home'),
        'galleries_label' => t(
            'admin.dashboard.open_galleries',
            'Open galleries',
        ),
        'error_notice' => $error !== ''
            ? t('admin.galleries.create_failed', ['error' => $error])
            : '',
        'action_url' => url_for('admin_new_gallery'),
        'csrf_html' => csrf_field(),
        'fields_html' => admin_gallery_discovery_capture_html(static function () use (
            $prefillParentId,
        ): void {
            render_admin_new_gallery_fields($prefillParentId, false);
        }),
        'submit_label' => t(
            'admin.gallery_editor.create_gallery',
            'Create gallery',
        ),
    ]);
}

/**
 * Return whether the create-gallery page is being requested as side-panel content.
 *
 * @return bool True when the condition matches.
 */
function admin_gallery_create_panel_request(): bool
{
    return admin_side_panel_request();
}

/**
 * Return whether the current admin route is being requested for side-panel use.
 *
 * @return bool True when the condition matches.
 */
function admin_side_panel_request(): bool
{
    return !empty($_GET['panel']) || !empty($_POST['panel']);
}

/**
 * Normalize create-gallery input for every admin workflow.
 *
 * @param array<string,mixed> $input Input value.
 * @return array<string,mixed> Normalized gallery creation fields and optional defaults.
 */
function admin_new_gallery_input_from_array(array $input): array
{
    if (array_key_exists('simbrief_identifier', $input)) {
        $input =
            \Gallery\Services\simbrief_description_expand_identifier_input(
                $input,
            );
    }
    // $normalized stores the create-gallery input contract used by all admin workflows.
    $normalized = [
        'title' => $input['title'] ?? '',
        'folder_name' => $input['folder_name'] ?? '',
        'description' => $input['description'] ?? '',
        'gallery_date' => $input['gallery_date'] ?? '',
        'gallery_date_end' => $input['gallery_date_end'] ?? '',
        'visibility' => gallery_visibility_storage_value(
            (string) ($input['visibility'] ?? 'unpublished'),
        ),
        'parent_id' => $input['parent_id'] ?? 0,
        'voting_enabled' => $input['voting_enabled'] ?? 0,
        'show_filenames' => $input['show_filenames'] ?? 0,
        'count_badge_visibility' =>
            $input['count_badge_visibility'] ?? 'inherit',
        'tags' => $input['tags'] ?? '',
        'content_language' => $input['content_language'] ?? '',
        'translations' => is_array($input['translations'] ?? null)
            ? $input['translations']
            : [],
        'simbrief_draft_ref' => $input['simbrief_draft_ref'] ?? '',
        'simbrief_pilot_id' => $input['simbrief_pilot_id'] ?? '',
        'simbrief_pilot_name' => $input['simbrief_pilot_name'] ?? '',
        'remember_simbrief_pilot_id' =>
            $input['remember_simbrief_pilot_id'] ?? 0,
        'remember_simbrief_pilot_name' =>
            $input['remember_simbrief_pilot_name'] ?? 0,
        'remember_content_language' => $input['remember_content_language'] ?? 0,
    ];
    if (array_key_exists('sort_order', $input)) {
        $normalized['sort_order'] = $input['sort_order'];
    }
    return $normalized;
}

/**
 * Read create-gallery POST values through the same input contract used by the direct admin page.
 *
 * @return array<string, mixed> Normalized create-gallery POST values.
 */
function admin_new_gallery_input_from_post(): array
{
    return admin_new_gallery_input_from_array($_POST);
}

/**
 * Create a gallery through the shared admin create implementation.
 *
 * @param array{title?:string,parent_id?:int|string,folder_name?:string,
 *     description?:string,visibility?:string,...} $input Submitted create-gallery
 *     form values prepared by the request owner.
 * @return array{id:int|string,folder_path:string} Persisted gallery data created from input.
 */
function admin_create_gallery_from_input(array $input): array
{
    // $gallery stores the persisted gallery returned by the service layer.
    $gallery = create_empty_gallery(admin_new_gallery_input_from_array($input) + [
        'number_title_collision' => true,
    ]);
    admin_log_event(
        'info',
        'gallery.folder_created',
        t('admin.galleries.log_empty_folder_created'),
        [
            'gallery_id' => (int) $gallery['id'],
            'folder_path' => (string) $gallery['folder_path'],
        ],
    );
    return $gallery;
}

/**
 * Build the JSON payload consumed by the progressive side-panel workflow.
 *
 * @param array<string,mixed> $gallery Persisted gallery and creation warnings.
 * @return array<string,mixed> Canonical gallery creation mutation response.
 */
function admin_new_gallery_success_response(array $gallery): array
{
    // $parentGalleryId stores the persisted parent selected by the admin create form.
    $parentGalleryId = (int) ($gallery['parent_id'] ?? 0);
    // $parentGallery stores the parent row used by the side-panel refresh contract.
    $parentGallery = $parentGalleryId > 0
        ? find_gallery($parentGalleryId, true)
        : null;
    // $parentGalleryUrl stores the public parent URL when the gallery was created below another gallery.
    $parentGalleryUrl = is_array($parentGallery)
        ? gallery_public_url($parentGallery)
        : '';

    // $galleryId stores the stable entity id returned to the completion coordinator.
    $galleryId = (int) $gallery['id'];
    // $galleryUrl stores the public location of the new gallery itself.
    $galleryUrl = gallery_public_url($gallery);
    // $editUrl stores the side-panel editor source and the classic fallback destination.
    $editUrl = url_for('admin_edit_gallery', [
        'id' => $galleryId,
        'created' => 1,
    ]);
    // $refreshUrl stores the authoritative parent/root render source.
    $refreshUrl = $parentGalleryUrl !== ''
        ? $parentGalleryUrl
        : url_for('home');
    // $envelope stores the canonical mutation completion contract used by new migrations.
    $envelope = admin_mutation_success_envelope(
        t('admin.galleries.folder_created')
            . (
                !empty($gallery['_creation_warnings'])
                    ? ' ' . implode(' ', (array) $gallery['_creation_warnings'])
                    : ''
            ),
        admin_mutation_descriptor(
            'gallery.create',
            'gallery',
            'create',
            [$galleryId],
        ),
        admin_mutation_panel_metadata('gallery-edit', $editUrl, true),
        [
            admin_mutation_public_gallery_context(
                $parentGalleryId,
                $refreshUrl,
                admin_mutation_gallery_membership_postcondition(
                    $galleryId,
                    $parentGalleryId,
                    admin_mutation_gallery_is_rendered_in_context(
                        $gallery,
                        $parentGalleryId,
                    ),
                ),
            ),
        ],
        ['redirect_url' => $editUrl],
    );

    // Temporary top-level fields keep the pre-Stage-1 upload/create adapters compatible.
    return array_merge($envelope, [
        'gallery_id' => $galleryId,
        'gallery_title' => (string) ($gallery['title'] ?? ''),
        'gallery_url' => $galleryUrl,
        'edit_url' => $editUrl,
        'parent_gallery_id' => $parentGalleryId,
        'parent_gallery_url' => $parentGalleryUrl,
        'refresh_url' => $refreshUrl,
        'refresh_gallery_id' => $parentGalleryId,
        'created_gallery' => true,
    ]);
}

/**
 * Capture HTML emitted by an existing renderer for a prepared view model.
 *
 * @param callable():void $renderer Zero-argument presentation callback that emits markup.
 * @return string Captured renderer output, or an empty string when it emits nothing.
 */
function admin_gallery_discovery_capture_html(callable $renderer): string
{
    ob_start();
    $renderer();
    return (string) ob_get_clean();
}

/**
 * Render compact Markdown formatting guidance for gallery description fields.
 *
 * @return void Emit the shared description-formatting hint markup.
 */
function render_gallery_description_formatting_hint(): void
{
    view_render_gallery_description_formatting_hint();
}

/**
 * Render create-gallery fields shared by full admin pages and panel fragments.
 *
 * @param int $prefillParentId Selected parent gallery ID, or zero for root creation.
 * @param bool $panelMode Whether the fields belong to the in-place side panel.
 * @param string $workflow Create/upload presentation workflow selected by the controller.
 * @return void Emit prepared fields with a bounded parent picker and replay key.
 */
function render_admin_new_gallery_fields(
    int $prefillParentId,
    bool $panelMode,
    string $workflow = 'create',
): void {
    $formModel = admin_gallery_form_view_model('gallery');
    if ($workflow === 'create' && request_method() === 'POST') {
        $formModel['submitted'] = admin_new_gallery_input_from_post();
        $formModel['localization']['translations'] =
            $formModel['submitted']['translations'];
        $formModel['date']['start_value'] = (string) (
            $_POST['gallery_date'] ?? ''
        );
        $formModel['date']['end_value'] = (string) (
            $_POST['gallery_date_end'] ?? ''
        );
        $prefillParentId = (int) ($_POST['parent_id'] ?? $prefillParentId);
    }
    $formModel['parent_picker_html'] =
        render_gallery_parent_picker($prefillParentId);
    $formModel['operation_key'] = admin_operation_form_key(
        $_POST['operation_key'] ?? null,
    );
    $visibility = (string) (
        ($formModel['submitted'] ?? [])['visibility'] ?? 'unpublished'
    );
    $formModel['visibility_summary'] = function_exists(
        'Gallery\\Services\\gallery_visibility_label',
    )
        ? \Gallery\Services\gallery_visibility_label($visibility)
        : $visibility;
    $parent = $prefillParentId > 0 ? find_gallery($prefillParentId) : null;
    $formModel['parent_summary'] = is_array($parent)
        ? (string) ($parent['title'] ?? '')
        : t('admin.gallery_editor.no_parent', 'No parent');
    $formModel['tag_suggestions_attribute'] = function_exists(__NAMESPACE__
        . '\\admin_weighted_tag_suggestions_attribute')
        ? admin_weighted_tag_suggestions_attribute($prefillParentId)
        : '';
    $formModel['tag_datalist_html'] = function_exists(__NAMESPACE__
        . '\\render_tag_datalist')
        ? admin_gallery_discovery_capture_html(__NAMESPACE__
            . '\\render_tag_datalist')
        : '';
    view_render_admin_new_gallery_fields(
        $prefillParentId,
        $panelMode,
        $workflow,
        $formModel,
    );
}

/**
 * Render the focused side-panel create workflow without the normal admin shell.
 *
 * @param int $prefillParentId Prefill parent id identifier.
 * @param array<string,mixed>|null $prefillParentGallery Prepared selected-parent row, or null for the root context.
 * @param string $error Safe validation/refusal message for the current form.
 * @return void Emit the focused creation panel with its retained or fresh operation key.
 */
function render_admin_new_gallery_side_panel(
    int $prefillParentId,
    ?array $prefillParentGallery,
    string $error,
): void {
    $formModel = admin_gallery_form_view_model('gallery');
    if ($error !== '' && request_method() === 'POST') {
        $formModel['submitted'] = admin_new_gallery_input_from_post();
        $formModel['localization']['translations'] =
            $formModel['submitted']['translations'];
        $formModel['date']['start_value'] = (string) (
            $_POST['gallery_date'] ?? ''
        );
        $formModel['date']['end_value'] = (string) (
            $_POST['gallery_date_end'] ?? ''
        );
        $prefillParentId = (int) ($_POST['parent_id'] ?? $prefillParentId);
    }
    $formModel['parent_picker_html'] =
        render_gallery_parent_picker($prefillParentId);
    $formModel['operation_key'] = admin_operation_form_key(
        $_POST['operation_key'] ?? null,
    );
    $visibility = (string) (
        ($formModel['submitted'] ?? [])['visibility'] ?? 'unpublished'
    );
    $formModel['visibility_summary'] = function_exists(
        'Gallery\\Services\\gallery_visibility_label',
    )
        ? \Gallery\Services\gallery_visibility_label($visibility)
        : $visibility;
    $formModel['parent_summary'] = is_array($prefillParentGallery)
        ? (string) ($prefillParentGallery['title'] ?? '')
        : t('admin.gallery_editor.no_parent', 'No parent');
    $formModel['tag_suggestions_attribute'] = function_exists(__NAMESPACE__
        . '\\admin_weighted_tag_suggestions_attribute')
        ? admin_weighted_tag_suggestions_attribute($prefillParentId)
        : '';
    $formModel['tag_datalist_html'] = function_exists(__NAMESPACE__
        . '\\render_tag_datalist')
        ? admin_gallery_discovery_capture_html(__NAMESPACE__
            . '\\render_tag_datalist')
        : '';
    view_render_admin_new_gallery_side_panel(
        $prefillParentId,
        $prefillParentGallery,
        $error,
        $formModel,
    );
}
