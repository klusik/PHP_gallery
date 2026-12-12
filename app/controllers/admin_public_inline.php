<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_public_inline.php
 * Module Type: Refactored Module
 *
 * Purpose:
 *   Handles inline public-page admin updates.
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
 *   2026-10-21
 */

declare(strict_types=1);

namespace Gallery\Controllers;

require_once dirname(__DIR__) . '/services/gallery_editor_quick_access.php';

use Throwable;
use function Gallery\Core\admin_mutation_descriptor;
use function Gallery\Core\admin_mutation_gallery_is_rendered_in_context;
use function Gallery\Core\admin_mutation_gallery_membership_postcondition;
use function Gallery\Core\admin_mutation_error_envelope;
use function Gallery\Core\admin_mutation_postcondition;
use function Gallery\Core\admin_mutation_public_gallery_context;
use function Gallery\Core\admin_mutation_success_envelope;
use function Gallery\Core\csrf_field;
use function Gallery\Core\current_user;
use function Gallery\Core\e;
use function Gallery\Core\flash_message;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\image_description_revision;
use function Gallery\Services\admin_log_event_result;
use function Gallery\Services\ai_image_analysis_latest_metadata_for_image;
use function Gallery\Services\ai_image_analysis_metadata_pretty_json;
use function Gallery\Services\ai_image_analysis_schema_ready;
use function Gallery\Services\delete_gallery_images;
use function Gallery\Services\delete_gallery_subtrees;
use function Gallery\Services\gallery_trash_enabled;
use function Gallery\Services\gallery_trash_available;
use function Gallery\Services\gallery_trash_schema_status;
use function Gallery\Services\gallery_trash_result_complete;
use function Gallery\Services\move_gallery_subtrees_to_trash;
use function Gallery\Services\exif_gps_schema_ready;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\find_gallery;
use function Gallery\Services\find_image;
use function Gallery\Services\gallery_visibility_storage_value;
use function Gallery\Services\gallery_visibility_values;
use function Gallery\Services\gallery_editor_quick_access_state;
use function Gallery\Services\image_has_gps;
use function Gallery\Services\image_editor_update_fields;
use function Gallery\Services\image_editor_update_description;
use function Gallery\Services\image_editor_update_fields_guarded;
use Gallery\Services\ImageEditorDescriptionConflict;
use function Gallery\Services\mutate_image_tag;
use function Gallery\Services\nsfw_guard_schema_ready;
use function Gallery\Services\public_path_schema_ready;
use function Gallery\Services\regenerate_public_paths;
use function Gallery\Services\sync_entity_tags;
use function Gallery\Services\smart_gallery_assert_mutation_ready;
use function Gallery\Services\smart_gallery_schema_ready;
use function Gallery\Services\t;
use function Gallery\Services\tag_names_for_entity;
use function Gallery\Services\thumbnail_bound_pair_from_post;
use function Gallery\Services\thumbnail_bounds_schema_ready;
use function Gallery\Services\thumbnail_url;
use function Gallery\Services\content_localization_enabled;
use function Gallery\Services\content_localization_schema_ready;
use function Gallery\Services\content_save_localizations;
use function Gallery\Views\view_render_admin_openai_text_assist_tool;
use function Gallery\Views\view_render_content_localization_fields;

/**
 * Start a private output buffer for one JSON mutation response.
 *
 * Shared-hosting PHP configurations can print non-fatal warnings as HTML even when
 * the mutation itself is handled correctly. That output would corrupt the JSON body
 * and make the browser report an opaque "HTML instead of JSON" failure. The caller
 * receives the previous buffer level so only buffers opened by this request path are
 * discarded before the canonical JSON payload is emitted.
 *
 * @param bool $wantsJson Whether the current request expects JSON.
 * @return int Previous output-buffer level, or -1 when buffering was not started.
 */
function admin_public_inline_json_buffer_start(bool $wantsJson): int
{
    if (!$wantsJson || headers_sent()) {
        return -1;
    }
    $previousLevel = ob_get_level();
    ob_start();
    return $previousLevel;
}

/**
 * Emit one clean JSON response and record any accidental buffered PHP output.
 *
 * @param array<string,mixed> $payload Canonical JSON payload.
 * @param int $status HTTP response status.
 * @param int $bufferLevel Previous output-buffer level returned by admin_public_inline_json_buffer_start().
 * @return void Emit the JSON response and discard request-owned buffered output.
 */
function admin_public_inline_json_response(
    array $payload,
    int $status = 200,
    int $bufferLevel = -1,
): void {
    $bufferedChunks = [];
    if ($bufferLevel >= 0) {
        while (ob_get_level() > $bufferLevel) {
            $chunk = ob_get_clean();
            if (is_string($chunk) && $chunk !== '') {
                array_unshift($bufferedChunks, $chunk);
            }
        }
    }

    $unexpectedOutput = trim(implode('', $bufferedChunks));
    if ($unexpectedOutput !== '') {
        $plainOutput = trim((string) preg_replace(
            '/\s+/',
            ' ',
            strip_tags($unexpectedOutput),
        ));
        $snippet = substr(
            $plainOutput !== '' ? $plainOutput : $unexpectedOutput,
            0,
            1200,
        );
        error_log(
            '[PHP Gallery] Discarded unexpected output before Admin public mutation JSON response: '
                . $snippet,
        );

        // The diagnostic write is intentionally isolated too. A broken optional Admin-log
        // schema must not reintroduce displayed PHP output after the mutation buffer was cleaned.
        $diagnosticBufferLevel = ob_get_level();
        ob_start();
        try {
            admin_log_event(
                'warning',
                'gallery.public_json_output_discarded',
                'Unexpected PHP output was discarded before an Admin public mutation JSON response.',
                [
                    'output' => $snippet,
                ],
                ['category' => 'gallery', 'severity' => 'warning'],
            );
        } finally {
            while (ob_get_level() > $diagnosticBufferLevel) {
                ob_end_clean();
            }
        }
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, private, max-age=0');
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
    echo
        $json === false
            ? '{"ok":false,"error":"The server could not encode the mutation response.","error_code":"json_encode_failed"}'
            : $json;
}

/**
 * Apply authenticated partial gallery edits and return canonical visibility or deletion completion.
 *
 * @return void
 */
function cms_admin_public_update_gallery(): void
{
    $wantsJson = \Gallery\Core\admin_wants_json();
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();
    // Variable $gallery stores this steps working value.
    $gallery = find_gallery((int) ($_POST['gallery_id'] ?? 0));
    if (!$gallery) {
        if ($wantsJson) {
            admin_public_inline_json_response(admin_mutation_error_envelope(
                t(
                    'admin.side_panel.gallery_delete_failed',
                    'Gallery delete failed.',
                ),
                'gallery_not_found',
                admin_mutation_descriptor(
                    'gallery.update',
                    'gallery',
                    'update',
                ),
            ), 404);
            return;
        }
        cms_not_found();
        return;
    }
    // Variable $action stores this steps working value.
    $action = (string) ($_POST['action'] ?? 'save');
    $isVisibilityAction = in_array($action, gallery_visibility_values(), true);
    if ($action === 'delete') {
        // $trashEnabled freezes the delete policy for this request so a concurrent settings change
        // cannot make the mutation result, logging, and user-facing message disagree.
        $trashEnabled = gallery_trash_enabled();
        // $jsonBufferLevel isolates accidental PHP warning output from the JSON body.
        $jsonBufferLevel = admin_public_inline_json_buffer_start($wantsJson);
        // Variable $redirect stores this steps working value.
        $redirect = url_for('home');
        // $parentGalleryId stores the public listing that should lose this card after deletion.
        $parentGalleryId = (int) ($gallery['parent_id'] ?? 0);
        if (!empty($gallery['parent_id'])) {
            // Variable $parent stores this steps working value.
            $parent = find_gallery((int) $gallery['parent_id'], true);
            if ($parent) {
                // $redirect stores an intermediate value used by the surrounding gallery workflow.
                $redirect = gallery_public_url($parent);
            }
        }
        // An enabled trash bin without verified storage must stop before deletion instead
        // of silently destroying the gallery through the legacy path.
        if ($trashEnabled && !gallery_trash_available()) {
            // $trashSchemaStatus distinguishes a known missing migration from a temporary inspection failure.
            $trashSchemaStatus = gallery_trash_schema_status();
            // $trashUnavailableMessage keeps UNKNOWN fail-closed without incorrectly telling the admin to migrate.
            $trashUnavailableMessage = (string) (
                $trashSchemaStatus['state'] ?? 'unknown'
            ) === 'missing'
                ? t(
                    'admin.galleries.trash_requires_migration',
                    'The trash bin needs a database migration. Run pending migrations, then try again.',
                )
                : t(
                    'admin.galleries.trash_temporarily_unavailable',
                    'The trash bin is temporarily unavailable because its database schema could not be verified. Nothing was deleted.',
                );
            if ($wantsJson) {
                admin_public_inline_json_response(
                    admin_mutation_error_envelope(
                        $trashUnavailableMessage,
                        'gallery_trash_unavailable',
                        admin_mutation_descriptor(
                            'gallery.delete',
                            'gallery',
                            'delete',
                            [(int) $gallery['id']],
                        ),
                        ['redirect_url' => $redirect],
                    ),
                    422,
                    $jsonBufferLevel,
                );
                return;
            }
            flash_message('admin_notice', $trashUnavailableMessage);
            redirect_to($redirect);
        }
        try {
            // $deleted stores the trash or permanent deletion result for this gallery.
            $deleted = $trashEnabled
                ? move_gallery_subtrees_to_trash([(int) $gallery['id']], [
                    'user_id' => (int) (current_user()['id'] ?? 0),
                    'deleted_from' => 'public_inline',
                ])
                : delete_gallery_subtrees([(int) $gallery['id']]);
            // A trash receipt is complete only when this one selected root has
            // a durable entry, all rows were removed, its files were present,
            // and no per-root failure remains. Keep partial outcomes reviewable.
            $trashComplete = $trashEnabled
                && gallery_trash_result_complete($deleted, 1);
            admin_log_event(
                $trashComplete ? 'info' : 'warning',
                $trashEnabled
                    ? 'gallery.public_trashed'
                    : 'gallery.public_deleted',
                $trashEnabled
                    ? 'Admin moved a gallery to the trash from the public page.'
                    : 'Admin deleted a gallery from the public page.',
                [
                    'gallery_id' => (int) $gallery['id'],
                    'folder_path' => (string) $gallery['folder_path'],
                    'deleted_roots' => (int) ($deleted['root_count'] ?? 0),
                    'deleted_rows' => (int) ($deleted['row_count'] ?? 0),
                    'missing_folders' => (int) (
                        $deleted['missing_folders'] ?? 0
                    ),
                ],
                $trashComplete
                    ? [
                        'severity' => 'info',
                        'category' => 'gallery',
                        'initial_status' => 'done',
                    ]
                    : [],
            );
            if ($wantsJson) {
                admin_public_inline_json_response(
                    admin_mutation_success_envelope(
                        $trashEnabled
                            ? t(
                                'admin.galleries.trashed_result',
                                'Moved {count} gallery folder(s) to the trash.',
                                [
                                    'count' => (int) (
                                        $deleted['root_count'] ?? 1
                                    ),
                                ],
                            )
                            : t(
                                'admin.galleries.deleted_result',
                                'Deleted {count} gallery folder(s).',
                                [
                                    'count' => (int) (
                                        $deleted['root_count'] ?? 1
                                    ),
                                ],
                            ),
                        admin_mutation_descriptor(
                            'gallery.delete',
                            'gallery',
                            'delete',
                            [(int) $gallery['id']],
                        ),
                        null,
                        [
                            admin_mutation_public_gallery_context(
                                $parentGalleryId,
                                $redirect,
                                admin_mutation_gallery_membership_postcondition(
                                    (int) $gallery['id'],
                                    $parentGalleryId,
                                    false,
                                ),
                            ),
                        ],
                        ['redirect_url' => $redirect],
                    ),
                    200,
                    $jsonBufferLevel,
                );
                return;
            }
        } catch (Throwable $exception) {
            admin_log_event(
                'error',
                'gallery.public_delete_failed',
                'Public-page gallery delete failed.',
                [
                    'gallery_id' => (int) $gallery['id'],
                    'folder_path' => (string) $gallery['folder_path'],
                    'error' => $exception->getMessage(),
                ],
            );
            $deleteFailureMessage = t(
                'admin.galleries.delete_failed',
                'Gallery delete failed: {error}',
                ['error' => $exception->getMessage()],
            );
            if ($wantsJson) {
                admin_public_inline_json_response(
                    admin_mutation_error_envelope(
                        $deleteFailureMessage,
                        'gallery_delete_failed',
                        admin_mutation_descriptor(
                            'gallery.delete',
                            'gallery',
                            'delete',
                            [(int) $gallery['id']],
                        ),
                        ['redirect_url' => $redirect],
                    ),
                    422,
                    $jsonBufferLevel,
                );
                return;
            }
            flash_message('admin_notice', $deleteFailureMessage);
        }
        redirect_to($redirect);
    }

    // $input stores the partial edit data accepted by public contextual admin actions.
    $input = $_POST;
    // Variable $title stores this steps working value.
    $title = trim((string) ($input['title'] ?? ''));
    if ($title === '') {
        // $title stores an intermediate value used by the surrounding gallery workflow.
        $title = (string) $gallery['title'];
    }
    $input['title'] = $title;
    if (!array_key_exists('description', $input)) {
        $input['description'] = (string) ($gallery['description'] ?? '');
    }
    // Variable $visibility stores this steps working value.
    $visibility = gallery_visibility_storage_value(
        (string) ($gallery['visibility'] ?? 'unpublished'),
    );
    if ($action === 'publish') {
        // $visibility stores an intermediate value used by the surrounding gallery workflow.
        $visibility = 'public';
    }
    if ($action === 'unpublish') {
        // $visibility stores an intermediate value used by the surrounding gallery workflow.
        $visibility = 'unpublished';
    }
    if ($isVisibilityAction) {
        try {
            $visibility = gallery_visibility_storage_value($action);
        } catch (Throwable $exception) {
            if ($wantsJson) {
                admin_public_inline_json_response(admin_mutation_error_envelope(
                    $exception->getMessage(),
                    'gallery_visibility_failed',
                    admin_mutation_descriptor(
                        'gallery.visibility',
                        'gallery',
                        'update',
                        [(int) $gallery['id']],
                    ),
                ), 422);
                return;
            }
            flash_message('admin_notice', $exception->getMessage());
            redirect_to(
                (string) (
                    $_SERVER['HTTP_REFERER'] ?? gallery_public_url($gallery)
                ),
            );
        }
    }
    $input['visibility'] = $visibility;
    try {
        admin_save_gallery_from_input(
            $gallery,
            $input,
            $_FILES,
            'admin-edit-identity',
            false,
        );
        if ($wantsJson && $isVisibilityAction) {
            $updatedGallery = find_gallery(
                (int) $gallery['id'],
                true,
            ) ?: find_gallery((int) $gallery['id']) ?: $gallery;
            $parentGalleryId = max(
                0,
                (int) ($updatedGallery['parent_id'] ?? 0),
            );
            $contextUrl = url_for('home');
            if ($parentGalleryId > 0) {
                $parentGallery = find_gallery(
                    $parentGalleryId,
                    true,
                ) ?: find_gallery($parentGalleryId);
                if ($parentGallery)
                    $contextUrl = gallery_public_url($parentGallery);
            }
            $isRendered = admin_mutation_gallery_is_rendered_in_context(
                $updatedGallery,
                $parentGalleryId,
            );
            $postcondition = $isRendered
                ? admin_mutation_postcondition('gallery_visibility', [
                    'gallery_id' => (int) $gallery['id'],
                    'visibility' => $action,
                ])
                : admin_mutation_gallery_membership_postcondition(
                    (int) $gallery['id'],
                    $parentGalleryId,
                    false,
                );
            $result = admin_mutation_success_envelope(
                t('gallery.visibility.updated', 'Visibility updated.'),
                admin_mutation_descriptor(
                    'gallery.visibility',
                    'gallery',
                    'update',
                    [(int) $gallery['id']],
                ),
                null,
                [admin_mutation_public_gallery_context(
                    $parentGalleryId,
                    $contextUrl,
                    $postcondition,
                )],
                ['redirect_url' => $contextUrl],
            );
            $result['gallery_state'] =
                gallery_editor_quick_access_state($updatedGallery);
            admin_public_inline_json_response($result);
            return;
        }
    } catch (Throwable $exception) {
        if ($wantsJson && $isVisibilityAction) {
            admin_public_inline_json_response(admin_mutation_error_envelope(
                $exception->getMessage(),
                'gallery_visibility_failed',
                admin_mutation_descriptor(
                    'gallery.visibility',
                    'gallery',
                    'update',
                    [(int) $gallery['id']],
                ),
            ), 422);
            return;
        }
        flash_message('admin_notice', $exception->getMessage());
    }
    redirect_to(
        (string) ($_SERVER['HTTP_REFERER'] ?? gallery_public_url($gallery)),
    );
}

/**
 * Apply one narrow, authenticated image-tag change from the public viewer.
 * Unexpected persistence failures use the Admin log receipt API and a bounded
 * PHP error-log fallback if that diagnostic write also fails.
 *
 * @param array{id:int|string,gallery_id:int|string} $image Physical image row resolved by the server.
 * @return void Emit the canonical JSON mutation response without rendering an editor.
 */
function admin_public_update_image_quick_tag(array $image): void
{
    $imageId = (int) ($image['id'] ?? 0);
    $galleryId = (int) ($image['gallery_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $operation = $action === 'quick_tag_add' ? 'add' : 'remove';
    $mutation = admin_mutation_descriptor(
        'image.tag',
        'image',
        $operation,
        [$imageId],
    );
    if (
        !\Gallery\Core\admin_wants_json()
        || !feature_capability_effective_enabled('inline_administration')
        || \Gallery\Core\admin_anonymous_preview_active()
    ) {
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t('admin.quick_tags.forbidden', 'Photo tagging is unavailable.'),
            'image_tag_forbidden',
            $mutation,
        ), 403);
        return;
    }

    $expectedGalleryId = filter_var(
        $_POST['source_gallery_id'] ?? null,
        FILTER_VALIDATE_INT,
    );
    if (
        $imageId < 1
        || $galleryId < 1
        || $expectedGalleryId === false
        || (int) $expectedGalleryId !== $galleryId
    ) {
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t(
                'admin.quick_tags.stale_image',
                'This photo changed galleries. Refresh and try again.',
            ),
            'image_tag_stale_source',
            $mutation,
        ), 409);
        return;
    }
    $gallery = find_gallery($galleryId, true) ?: find_gallery($galleryId);
    if (!$gallery) {
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t('admin.quick_tags.stale_image', 'This photo is unavailable.'),
            'image_tag_source_unavailable',
            $mutation,
        ), 404);
        return;
    }
    $tagIdValue = filter_var(
        $_POST['tag_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]],
    );
    $tagId = $tagIdValue === false ? null : (int) $tagIdValue;
    $tagName = trim((string) ($_POST['tag_name'] ?? ''));
    $validTagSelection = $operation === 'remove'
        ? $tagId !== null && $tagName === ''
        : (($tagId !== null) !== ($tagName !== ''));
    if (
        !in_array($action, ['quick_tag_add', 'quick_tag_remove'], true)
        || !$validTagSelection
    ) {
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t('admin.quick_tags.invalid', 'Select a valid photo tag.'),
            'image_tag_invalid_input',
            $mutation,
        ), 422);
        return;
    }

    try {
        $result = mutate_image_tag(
            $imageId,
            $galleryId,
            $operation,
            $tagId,
            $tagName !== '' ? $tagName : null,
        );
        $tags = (array) $result['tags'];
        $tagIds = array_map(
            static fn(array $tag): int => (int) $tag['id'],
            $tags,
        );
        $tagNames = array_map(
            static fn(array $tag): string => (string) $tag['name'],
            $tags,
        );
        $contextUrl = gallery_public_url($gallery);
        $message = $operation === 'remove'
            ? t('admin.quick_tags.removed', 'Photo tag removed.')
            : (!empty($result['already_present'])
                ? t(
                    'admin.quick_tags.already_present',
                    'Photo already has this tag.',
                )
                : t('admin.quick_tags.added', 'Photo tag added.'));
        $payload = admin_mutation_success_envelope(
            $message,
            $mutation,
            null,
            [admin_mutation_public_gallery_context(
                $galleryId,
                $contextUrl,
                admin_mutation_postcondition('image_tags', [
                    'image_id' => $imageId,
                    'tag_ids' => $tagIds,
                    'tag_names' => $tagNames,
                ]),
            )],
            ['redirect_url' => $contextUrl],
        );
        $payload['changed_tag'] = $result['changed_tag'];
        $payload['already_present'] = (bool) $result['already_present'];
        $payload['direct_tags'] = $tags;
        admin_public_inline_json_response($payload);
    } catch (\DomainException) {
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t(
                'admin.quick_tags.stale_image',
                'This photo changed galleries. Refresh and try again.',
            ),
            'image_tag_stale_source',
            $mutation,
        ), 409);
    } catch (\InvalidArgumentException) {
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t('admin.quick_tags.invalid', 'Select a valid photo tag.'),
            'image_tag_invalid_input',
            $mutation,
        ), 422);
    } catch (Throwable $exception) {
        $failureContext = [
            'gallery_id' => $galleryId,
            'source_gallery_id' => (int) $expectedGalleryId,
            'image_id' => $imageId,
            'operation' => $operation,
            'failure_type' => $exception::class,
        ];
        if ($exception instanceof \PDOException) {
            $sqlState = (string) $exception->getCode();
            // SQLSTATE is a fixed-width, five-character protocol code.
            if (preg_match('/^[A-Z0-9]{5}$/D', $sqlState) === 1) {
                $failureContext['sqlstate'] = $sqlState;
            }
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if ($driverCode > 0) {
                $failureContext['driver_code'] = $driverCode;
            }
        }
        $logReceipt = admin_log_event_result(
            'error',
            'image.public_quick_tag_failed',
            'The targeted public photo-tag mutation failed.',
            $failureContext,
            [
                'category' => 'other',
                'severity' => 'error',
                'subject_type' => 'image',
                'subject_id' => $imageId,
                'route_name' => 'admin_public_update_image',
            ],
        );
        if (empty($logReceipt['ok'])) {
            // Owner: this Admin mutation boundary reports failures of its own
            // canonical diagnostic write. Reason: the Admin log shares the
            // same database dependency that may have failed during tagging.
            // Protected: keep tag text, CSRF/session data, SQL and raw
            // exception messages out of the host log. Support: hosting PHP
            // error logs are the permanent fallback when Admin-log storage is
            // unavailable; no retirement is planned for that condition.
            $receiptCode = (string) (
                $logReceipt['failure_code'] ?? 'admin_log_write_failed'
            );
            if (!in_array($receiptCode, [
                'log_schema_unavailable',
                'no_supported_log_fields',
                'log_insert_refused',
                'log_insert_exception',
                'log_service_exception',
            ], true)) {
                $receiptCode = 'admin_log_write_failed';
            }
            error_log(
                '[PHP Gallery] Quick photo-tag failure could not be recorded '
                    . 'in Admin logs (' . $receiptCode . ').',
            );
        }
        admin_public_inline_json_response(admin_mutation_error_envelope(
            t('admin.quick_tags.unavailable', 'Photo tag could not be saved.'),
            'image_tag_persistence_failed',
            $mutation,
        ), 503);
    }
}

/**
 * Apply an authenticated public-editor image update and report its outcome.
 *
 * @return void Emit a JSON response or redirect after handling the update.
 */
function cms_admin_public_update_image(): void
{
    $wantsJson = (bool) call_user_func(
        'Gallery' . chr(92) . 'Core' . chr(92) . 'admin_wants_json',
    );
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();
    // Variable $image stores this steps working value.
    $image = find_image((int) ($_POST['image_id'] ?? 0));
    if (!$image) {
        cms_not_found();
        return;
    }
    // Variable $visibility stores this steps working value.
    $visibility = (string) $image['visibility'];
    // Variable $action stores this steps working value.
    $action = (string) ($_POST['action'] ?? 'save');
    if (in_array($action, ['quick_tag_add', 'quick_tag_remove'], true)) {
        admin_public_update_image_quick_tag($image);
        return;
    }
    if ($action === 'delete') {
        // $galleryId stores the image owner so inline deletion uses the same
        // filesystem-safe mutation service as bulk and duplicate-detector deletes.
        $galleryId = (int) ($image['gallery_id'] ?? 0);
        // $gallery and $fallbackUrl preserve the owning public context before the image row disappears.
        $gallery = $galleryId > 0
            ? (find_gallery($galleryId, true) ?: find_gallery($galleryId))
            : null;
        $fallbackUrl = (string) (
            $_SERVER['HTTP_REFERER']
            ?? ($gallery ? gallery_public_url($gallery) : url_for('home'))
        );
        try {
            // $deleted stores the complete database/filesystem cleanup result.
            $deleted = delete_gallery_images($galleryId, [(int) $image['id']]);
            if ((int) ($deleted['deleted'] ?? 0) <= 0) {
                throw new \RuntimeException('Image was not deleted.');
            }
            admin_log_event(
                'warning',
                'image.public_inline_deleted',
                'Admin deleted an image from the public inline editor.',
                [
                    'gallery_id' => $galleryId,
                    'image_id' => (int) $image['id'],
                    'files_deleted' => (int) ($deleted['files_deleted'] ?? 0),
                    'derivatives_deleted' => (int) (
                        $deleted['derivatives_deleted'] ?? 0
                    ),
                    'missing_files' => (int) ($deleted['missing_files'] ?? 0),
                    'cleanup_failed' => (int) ($deleted['cleanup_failed'] ?? 0),
                ],
                ['category' => 'other', 'severity' => 'warning'],
            );
            if (\Gallery\Core\admin_wants_json()) {
                $contexts = $gallery
                    ? [
                        admin_mutation_public_gallery_context(
                            $galleryId,
                            gallery_public_url($gallery),
                            admin_mutation_postcondition('image_absent', [
                                'image_id' => (int) $image['id'],
                            ]),
                        ),
                    ] : [];
                header('Content-Type: application/json');
                echo json_encode(admin_mutation_success_envelope(
                    t('admin.gallery_editor.image_deleted', 'Image deleted.'),
                    admin_mutation_descriptor(
                        'image.delete',
                        'image',
                        'delete',
                        [(int) $image['id']],
                    ),
                    null,
                    $contexts,
                    ['redirect_url' => $fallbackUrl],
                ));
                return;
            }
        } catch (Throwable $exception) {
            admin_log_event(
                'error',
                'image.public_inline_delete_failed',
                'Public inline image deletion failed.',
                [
                    'gallery_id' => $galleryId,
                    'image_id' => (int) $image['id'],
                    'error' => $exception->getMessage(),
                ],
                ['category' => 'other', 'severity' => 'error'],
            );
            $failureMessage =
                'Image delete failed: ' . $exception->getMessage();
            if (\Gallery\Core\admin_wants_json()) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(admin_mutation_error_envelope(
                    $failureMessage,
                    'image_delete_failed',
                    admin_mutation_descriptor(
                        'image.delete',
                        'image',
                        'delete',
                        [(int) $image['id']],
                    ),
                    ['redirect_url' => $fallbackUrl],
                ));
                return;
            }
            flash_message('admin_notice', $failureMessage);
        }
        redirect_to($fallbackUrl);
    }
    if ($action === 'publish') {
        // $visibility stores an intermediate value used by the surrounding gallery workflow.
        $visibility = 'public';
    }
    if ($action === 'hide') {
        // $visibility stores an intermediate value used by the surrounding gallery workflow.
        $visibility = 'private';
    }
    $isVisibilityAction = in_array(
        $action,
        ['public', 'unpublished', 'private'],
        true,
    );
    if ($isVisibilityAction) {
        $visibility = $action === 'unpublished' ? 'draft' : $action;
    }
    // Variable $fields stores this steps working value.
    if (!empty($_POST['nsfw_field_present']) && !nsfw_guard_schema_ready()) {
        flash_message('admin_notice', admin_nsfw_guard_mutation_error());
        redirect_to((string) ($_SERVER['HTTP_REFERER'] ?? url_for('home')));
    }
    $fields = [
        'title' => trim((string) ($_POST['title'] ?? $image['title'] ?? '')),
        'description' => (string) (
            $_POST['description']
            ?? $image['description']
            ?? ''
        ),
        'visibility' => $visibility,
    ];
    if (nsfw_guard_schema_ready()) {
        $fields['nsfw_enabled'] = !empty($_POST['nsfw_enabled']) ? 1 : 0;
    }
    image_editor_update_fields((int) $image['id'], $fields);
    if (public_path_schema_ready()) {
        regenerate_public_paths();
    }
    if ($wantsJson && $isVisibilityAction) {
        $galleryId = (int) ($image['gallery_id'] ?? 0);
        $gallery = $galleryId > 0
            ? (find_gallery($galleryId, true) ?: find_gallery($galleryId))
            : null;
        $contextUrl = $gallery ? gallery_public_url($gallery) : url_for('home');
        admin_public_inline_json_response(admin_mutation_success_envelope(
            t('gallery.visibility.updated', 'Visibility updated.'),
            admin_mutation_descriptor(
                'image.visibility',
                'image',
                'update',
                [(int) $image['id']],
            ),
            null,
            [admin_mutation_public_gallery_context(
                $galleryId,
                $contextUrl,
                admin_mutation_postcondition('image_visibility', [
                    'image_ids' => [(int) $image['id']],
                    'visibility' => $visibility,
                ]),
            )],
            ['redirect_url' => $contextUrl],
        ));
        return;
    }
    redirect_to((string) ($_SERVER['HTTP_REFERER'] ?? url_for('home')));
}

/**
 * Render read-only internal AI metadata for a photo editor screen.
 *
 * The generated text is deliberately not placed into the public description
 * textarea. It is machine-generated search/indexing context and should stay
 * inspectable by admins without becoming authoritative human copy.
 *
 * @param array<string,mixed> $image Image row currently being edited.
 * @return void Render the prepared AI metadata panel.
 */
function render_admin_image_ai_metadata_panel(array $image): void
{
    \Gallery\Views\view_render_admin_image_ai_metadata_panel(admin_image_ai_metadata_view_model(
        $image,
    ));
}

/**
 * Prepare read-only AI metadata presentation state for one image.
 *
 * @param array<string,mixed> $image Image row currently being edited.
 * @return ?array<string,mixed> View model, or null when the feature is disabled.
 */
function admin_image_ai_metadata_view_model(array $image): ?array
{
    if (
        function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        )
        && !feature_capability_effective_enabled('ai_image_metadata')
    ) {
        return null;
    }
    if (!function_exists(
        'Gallery\\Services\\ai_image_analysis_latest_metadata_for_image',
    )) {
        return null;
    }
    if (
        !function_exists('Gallery\\Services\\ai_image_analysis_schema_ready')
        || !ai_image_analysis_schema_ready()
    ) {
        return ['enabled' => true, 'schema_ready' => false];
    }

    $metadataRow = ai_image_analysis_latest_metadata_for_image(
        (int) ($image['id'] ?? 0),
    );
    if (!$metadataRow) {
        return [
            'enabled' => true,
            'schema_ready' => true,
            'has_metadata' => false,
        ];
    }
    $modelLabel = trim(
        (string) ($metadataRow['model_name'] ?? '')
            . ' '
            . (string) ($metadataRow['model_version'] ?? ''),
    );
    $sourceSummary = [];
    if (!empty($metadataRow['source_checksum_sha256'])) {
        $sourceSummary[] =
            'sha256 ' . (string) $metadataRow['source_checksum_sha256'];
    }
    if (!empty($metadataRow['source_file_size'])) {
        $sourceSummary[] =
            number_format((float) $metadataRow['source_file_size'], 0, '.', ' ')
            . ' bytes';
    }
    if (!empty($metadataRow['source_modified_at'])) {
        $sourceSummary[] =
            'modified ' . (string) $metadataRow['source_modified_at'];
    }
    return [
        'enabled' => true,
        'schema_ready' => true,
        'has_metadata' => true,
        'model_label' => $modelLabel !== ''
            ? $modelLabel
            : t('admin.gallery_editor.unknown', 'Unknown'),
        'generated_at' => (string) ($metadataRow['generated_at'] ?? '') !== ''
            ? (string) $metadataRow['generated_at']
            : t('admin.gallery_editor.unknown', 'Unknown'),
        'source_summary' => $sourceSummary
            ? implode(' | ', $sourceSummary)
            : t('admin.gallery_editor.unknown', 'Unknown'),
        'searchable_text' => (string) ($metadataRow['searchable_text'] ?? ''),
        'raw_json' => ai_image_analysis_metadata_pretty_json($metadataRow),
    ];
}

/**
 * Prepare the dual-pin thumbnail-bound slider state without generating markup.
 *
 * @param ?int $storedMinSize Stored minimum size.
 * @param ?int $storedMaxSize Stored maximum size.
 * @return array<string,mixed> View model.
 */
function admin_image_thumbnail_bounds_view_model(
    ?int $storedMinSize,
    ?int $storedMaxSize,
): array {
    $values = \Gallery\Services\thumbnail_bound_slider_values();
    $maxIndex = count($values) - 1;
    $minIndex = array_search(
        \Gallery\Services\thumbnail_bound_form_value($storedMinSize),
        $values,
        true,
    );
    $maxValue = \Gallery\Services\thumbnail_bound_form_value($storedMaxSize);
    $maxIndexValue = $maxValue === 0
        ? $maxIndex
        : array_search($maxValue, $values, true);
    $minIndex = $minIndex === false ? 0 : (int) $minIndex;
    $maxIndexValue = $maxIndexValue === false
        ? $maxIndex
        : (int) $maxIndexValue;
    if ($minIndex > $maxIndexValue) {
        $minIndex = $maxIndexValue;
    }
    return [
        'values' => $values,
        'min_index' => $minIndex,
        'max_index' => $maxIndexValue,
    ];
}

/**
 * Determine whether a standard editor post changed only the source description.
 *
 * @param array<string,mixed> $image Canonical image row rendered by this editor.
 * @return bool True only when every other submitted editor surface is semantically unchanged.
 */
function admin_image_post_is_description_only(array $image): bool
{
    $imageId = (int) ($image['id'] ?? 0);
    if (
        (string) ($_POST['title'] ?? '') !== (string) ($image['title'] ?? '')
        || (string) ($_POST['visibility'] ?? '') !== (string) ($image['visibility'] ?? '')
        || (int) ($_POST['sort_order'] ?? PHP_INT_MIN)
            !== (int) ($image['sort_order'] ?? 0)
        || (string) ($_POST['tags'] ?? '') !== tag_names_for_entity('image', $imageId)
    ) {
        return false;
    }
    if (
        content_localization_enabled()
        && (
            array_key_exists('content_language', $_POST)
            || array_key_exists('translations', $_POST)
        )
    ) {
        if (
            \Gallery\Services\content_language_normalize(
                $_POST['content_language'] ?? null,
            ) !== \Gallery\Services\content_language_normalize(
                $image['content_language'] ?? null,
            )
        ) {
            return false;
        }
        $existing = [];
        $translationRows = \Gallery\Services\content_translation_rows(
            'image',
            [$imageId],
        )[$imageId] ?? [];
        foreach ($translationRows as $language => $row) {
            $existing[(string) $language] = [
                'title' => $row['title'] ?? null,
                'description' => $row['description'] ?? null,
            ];
        }
        $submitted = is_array($_POST['translations'] ?? null)
            ? $_POST['translations']
            : [];
        foreach (\Gallery\Services\content_supported_languages() as $language) {
            $row = is_array($submitted[$language] ?? null)
                ? $submitted[$language]
                : [];
            $title = trim((string) ($row['title'] ?? ''));
            $description = (string) ($row['description'] ?? '');
            $normalized = $title === '' && trim($description) === ''
                ? null
                : [
                    'title' => $title !== '' ? $title : null,
                    'description' => trim($description) !== ''
                        ? $description
                        : null,
                ];
            $stored = $existing[$language] ?? null;
            if ($normalized !== $stored) {
                return false;
            }
        }
    }
    if (array_key_exists('description_overlay_overrides', $_POST)) {
        try {
            $submittedOverlay = \Gallery\Services\description_overlay_overrides_normalize(
                $_POST['description_overlay_overrides'],
                true,
            );
            $storedOverlay = \Gallery\Services\description_overlay_overrides_normalize(
                $image['description_overlay_json'] ?? null,
            );
        } catch (\InvalidArgumentException) {
            return false;
        }
        $submittedOverlayFields = array_filter(
            $submittedOverlay['fields'],
            static fn(mixed $value): bool => $value !== null,
        );
        $storedOverlayFields = array_filter(
            $storedOverlay['fields'],
            static fn(mixed $value): bool => $value !== null,
        );
        if ($submittedOverlayFields !== $storedOverlayFields) {
            return false;
        }
    } elseif (array_key_exists('description_overlay_json', $_POST)) {
        return false;
    }
    if (
        !empty($_POST['nsfw_field_present'])
        && (int) !empty($_POST['nsfw_enabled'])
            !== (int) ($image['nsfw_enabled'] ?? 0)
    ) {
        return false;
    }
    if (
        feature_capability_effective_enabled('smart_galleries')
        && array_key_exists('editorial_rating', $_POST)
    ) {
        $postedRating = max(0, min(5, (int) $_POST['editorial_rating']));
        $storedRating = (int) ($image['editorial_rating'] ?? 0);
        if ($postedRating !== $storedRating) {
            return false;
        }
    }
    if (thumbnail_bounds_schema_ready()) {
        $submittedBounds = thumbnail_bound_pair_from_post('image_thumbnail', $_POST);
        $renderedBounds = admin_image_thumbnail_bounds_view_model(
            isset($image['thumbnail_min_size'])
                ? (int) $image['thumbnail_min_size']
                : null,
            isset($image['thumbnail_max_size'])
                ? (int) $image['thumbnail_max_size']
                : null,
        );
        $renderedBounds = thumbnail_bound_pair_from_post(
            'image_thumbnail',
            [
                'image_thumbnail_min_size' => $renderedBounds['values'][
                    $renderedBounds['min_index']
                ],
                'image_thumbnail_max_size' => $renderedBounds['values'][
                    $renderedBounds['max_index']
                ],
            ],
        );
        $storedBounds = [
            isset($image['thumbnail_min_size'])
                ? (int) $image['thumbnail_min_size']
                : null,
            isset($image['thumbnail_max_size'])
                ? (int) $image['thumbnail_max_size']
                : null,
        ];
        if (
            $submittedBounds !== $storedBounds
            && $submittedBounds !== $renderedBounds
        ) {
            return false;
        }
    }
    return is_string($_POST['description'] ?? null);
}

/**
 * Prepare a canonical public Smart Gallery reconciliation context by stable ID.
 *
 * @param int $smartGalleryId Candidate active Smart Gallery identifier.
 * @param list<string> $changedFields Image fields changed by the current save and checked against the Smart Gallery rules.
 * @return array<string,mixed>|null Canonical public refresh context, or null when unavailable.
 */
function admin_image_public_smart_gallery_context(
    int $smartGalleryId,
    array $changedFields = ['description'],
): ?array
{
    if ($smartGalleryId < 1) {
        return null;
    }
    $smartGallery = \Gallery\Services\smart_gallery_find_public_by_id(
        $smartGalleryId,
    );
    if (!is_array($smartGallery) || trim((string) ($smartGallery['slug'] ?? '')) === '') {
        return null;
    }
    $rules = [];
    try {
        $rules = \Gallery\Services\smart_gallery_rules_from_json(
            (string) ($smartGallery['rules_json'] ?? ''),
        );
    } catch (\InvalidArgumentException) {
        return null;
    }
    $ruleFields = [];
    foreach ([
        'description' => 'description',
        'title' => 'title',
        'tags' => 'photo_tag',
        'visibility' => null,
        'editorial_rating' => 'rating',
    ] as $changedField => $ruleField) {
        if (
            in_array($changedField, $changedFields, true)
            && ($ruleField === null
                || \Gallery\Services\smart_gallery_rule_tree_uses_field(
                    $rules['root'],
                    $ruleField,
                ))
        ) {
            $ruleFields[] = $changedField;
        }
    }
    if ($ruleFields === []) {
        return null;
    }
    return [
        'type' => 'smart_gallery',
        'smart_gallery_id' => $smartGalleryId,
        'render_url' => url_for('smart_gallery', [
            'slug' => (string) $smartGallery['slug'],
        ]),
        'render_mode' => 'preserve_view',
        'postcondition' => admin_mutation_postcondition(
            'smart_gallery_presence',
            ['smart_gallery_id' => $smartGalleryId, 'present' => true],
        ),
    ];
}

/**
 * Emit one canonical full-editor conflict response while retaining native behavior.
 *
 * @param int $imageId Image identity submitted by the authorized editor.
 * @param ?array<string,mixed> $current Current row when the photo still exists.
 * @param bool $wantsJson Whether the request expects mutation JSON.
 * @return void Returns a JSON conflict or the existing standalone redirect.
 */
function admin_image_description_conflict_response(
    int $imageId,
    ?array $current,
    bool $wantsJson,
): void {
    $message = t(
        'admin.gallery_editor.image_description_conflict',
        'This photo description changed while you were editing. Keep your '
            . 'draft and review the current description before saving again.',
    );
    if ($wantsJson) {
        $payload = admin_mutation_error_envelope(
            $message,
            'description_conflict',
            admin_mutation_descriptor(
                'image.update',
                'image',
                'update',
                [$imageId],
            ),
        );
        if (is_array($current)) {
            $payload['image'] = [
                'id' => (int) ($current['id'] ?? $imageId),
                'gallery_id' => (int) ($current['gallery_id'] ?? 0),
                'source_description' => (string) ($current['description'] ?? ''),
                'description_revision' => image_description_revision($current),
                'updated_at' => (string) ($current['updated_at'] ?? ''),
            ];
        }
        admin_public_inline_json_response($payload, 409);
        return;
    }
    flash_message('admin_notice', $message);
    redirect_to(url_for('admin_edit_image', ['id' => $imageId]));
}

/**
 * Render or update the authenticated Admin image editor.
 *
 * @return void Render the editor or respond to the submitted update.
 */
function cms_admin_edit_image(): void
{
    require_admin();
    $wantsJson = \Gallery\Core\admin_wants_json()
        || (string) ($_POST['ajax'] ?? '') === '1';
    // Variable $image stores this steps working value.
    $image = find_image((int) (
        $_GET['id']
        ?? $_POST['image_id']
        ?? $_POST['id']
        ?? 0
    ));
    if (!$image) {
        cms_not_found();
        return;
    }
    $beforeImage = $image;
    if (request_method() === 'POST') {
        verify_csrf();
        $action = (string) ($_POST['action'] ?? 'save');
        if ($action === 'description_only') {
            if (!$wantsJson) {
                http_response_code(406);
                return;
            }
            $postedGalleryId = (int) ($_POST['source_gallery_id'] ?? 0);
            $description = $_POST['description'] ?? null;
            $revision = (string) ($_POST['description_revision'] ?? '');
            if (
                $postedGalleryId < 1
                || !is_string($description)
                || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1
            ) {
                admin_public_inline_json_response(
                    admin_mutation_error_envelope(
                        t(
                            'admin.gallery_editor.image_save_invalid',
                            'The photo description could not be saved.',
                        ),
                        'image_description_invalid',
                        admin_mutation_descriptor(
                            'image.update',
                            'image',
                            'update',
                            [(int) $image['id']],
                        ),
                    ),
                    422,
                );
                return;
            }
            if ($postedGalleryId !== (int) ($image['gallery_id'] ?? 0)) {
                cms_not_found();
                return;
            }
            try {
                $saved = image_editor_update_description(
                    (int) $image['id'],
                    $postedGalleryId,
                    $revision,
                    $description,
                );
                $smartContext = admin_image_public_smart_gallery_context(
                    (int) ($_POST['smart_gallery_id'] ?? 0),
                );
                $response = admin_edit_image_description_success_response(
                    $saved,
                    $smartContext !== null,
                );
                if ($smartContext !== null) {
                    $response['contexts'][] = $smartContext;
                }
                admin_public_inline_json_response($response);
            } catch (ImageEditorDescriptionConflict $conflict) {
                admin_image_description_conflict_response(
                    (int) $image['id'],
                    $conflict->image,
                    true,
                );
            } catch (\LengthException | \InvalidArgumentException $exception) {
                admin_public_inline_json_response(
                    admin_mutation_error_envelope(
                        t(
                            'admin.gallery_editor.image_save_invalid',
                            'The photo description could not be saved.',
                        ),
                        $exception instanceof \LengthException
                            ? 'image_description_too_long'
                            : 'image_description_invalid',
                        admin_mutation_descriptor(
                            'image.update',
                            'image',
                            'update',
                            [(int) $image['id']],
                        ),
                    ),
                    422,
                );
            }
            return;
        }
        $shouldUpdateLocalization =
            content_localization_enabled()
            && (
                array_key_exists('content_language', $_POST)
                || array_key_exists('translations', $_POST)
            );
        if (
            $shouldUpdateLocalization
            && !content_localization_schema_ready('image')
        ) {
            if (admin_wants_json()) {
                admin_panel_error_response(
                    t(
                        'admin.content_localization.save_unavailable',
                        'Multilingual content was not saved because its database migration is unavailable.',
                    ),
                    503,
                );
                return;
            }
            flash_message('admin_notice', t(
                'admin.content_localization.save_unavailable',
                'Multilingual content was not saved because its database migration is unavailable.',
            ));
            redirect_to(url_for('admin_edit_image', ['id' => $image['id']]));
        }
        $smartGalleriesEnabled = feature_capability_effective_enabled(
            'smart_galleries',
        );
        if ($smartGalleriesEnabled && isset($_POST['editorial_rating'])) {
            smart_gallery_assert_mutation_ready('image.editorial_rating');
        }
        if (
            !empty($_POST['nsfw_field_present'])
            && !nsfw_guard_schema_ready()
        ) {
            if (str_contains(
                (string) ($_SERVER['HTTP_ACCEPT'] ?? ''),
                'application/json',
            )) {
                admin_panel_error_response(
                    admin_nsfw_guard_mutation_error(),
                    503,
                );
                return;
            }
            flash_message('admin_notice', admin_nsfw_guard_mutation_error());
            redirect_to(url_for('admin_edit_image', ['id' => $image['id']]));
        }
        // Variable $visibility stores this steps working value.
        $visibility = in_array(
            $_POST['visibility'] ?? '',
            ['draft', 'public', 'private'],
            true,
        )
            ? (string) $_POST['visibility']
            : 'public';
        // Variable $fields stores this steps working value.
        $fields = [
            'title' => (string) $_POST['title'],
            'description' => (string) $_POST['description'],
            'visibility' => $visibility,
            'sort_order' => (int) $_POST['sort_order'],
        ];
        if (array_key_exists('description_overlay_overrides', $_POST)) {
            if (!\Gallery\Services\description_overlay_photo_schema_ready()) {
                admin_panel_error_response(
                    t(
                        'admin.gallery_editor.description_overlay.migration',
                        'Photo description overlay settings require the pending database migration.',
                    ),
                    503,
                );
                return;
            }
            try {
                $overlayOverrides =
                    \Gallery\Services\description_overlay_overrides_normalize(
                        $_POST['description_overlay_overrides'],
                        true,
                    );
            } catch (\InvalidArgumentException) {
                admin_panel_error_response(
                    t(
                        'admin.gallery_editor.description_overlay.invalid',
                        'One or more photo description overlay settings are invalid.',
                    ),
                    422,
                );
                return;
            }
            $hasPhotoOverrides = count(array_filter(
                $overlayOverrides['fields'],
                static fn(mixed $value): bool => $value !== null,
            )) > 0;
            $fields['description_overlay_json'] = $hasPhotoOverrides
                ? json_encode($overlayOverrides, JSON_THROW_ON_ERROR)
                : null;
        }
        if ($smartGalleriesEnabled && isset($_POST['editorial_rating'])) {
            $rating = max(0, min(5, (int) $_POST['editorial_rating']));
            $fields['editorial_rating'] = $rating > 0 ? $rating : null;
        }
        if (nsfw_guard_schema_ready()) {
            $fields['nsfw_enabled'] = !empty($_POST['nsfw_enabled']) ? 1 : 0;
        }
        if (thumbnail_bounds_schema_ready()) {
            // $thumbnailBounds stores the optional minimum and maximum responsive thumbnail sizes for this image.
            $thumbnailBounds = thumbnail_bound_pair_from_post(
                'image_thumbnail',
                $_POST,
            );
            $fields['thumbnail_min_size'] = $thumbnailBounds[0];
            $fields['thumbnail_max_size'] = $thumbnailBounds[1];
        }
        $descriptionRevision = (string) ($_POST['description_revision'] ?? '');
        $hasDescriptionRevision = array_key_exists('description_revision', $_POST);
        if (
            $hasDescriptionRevision
            && preg_match('/^[a-f0-9]{64}$/D', $descriptionRevision) !== 1
        ) {
            if ($wantsJson) {
                admin_public_inline_json_response(
                    admin_mutation_error_envelope(
                        t(
                            'admin.gallery_editor.image_save_invalid',
                            'The photo description could not be saved.',
                        ),
                        'image_description_revision_invalid',
                        admin_mutation_descriptor(
                            'image.update',
                            'image',
                            'update',
                            [(int) $image['id']],
                        ),
                    ),
                    422,
                );
                return;
            }
            flash_message('admin_notice', t(
                'admin.gallery_editor.image_description_conflict',
                'This photo description changed while you were editing. Keep '
                    . 'your draft and review the current description before '
                    . 'saving again.',
            ));
            redirect_to(url_for('admin_edit_image', ['id' => $image['id']]));
            return;
        }
        if (
            $hasDescriptionRevision
            && admin_image_post_is_description_only($image)
        ) {
            try {
                $saved = image_editor_update_description(
                    (int) $image['id'],
                    (int) ($image['gallery_id'] ?? 0),
                    $descriptionRevision,
                    (string) $fields['description'],
                );
                if ($wantsJson) {
                    $smartContext = admin_image_public_smart_gallery_context(
                        (int) ($_POST['source_smart_gallery_id'] ?? 0),
                    );
                    $response = admin_edit_image_description_success_response(
                        $saved,
                        $smartContext !== null,
                    );
                    if ($smartContext !== null) {
                        $response['contexts'][] = $smartContext;
                    }
                    admin_public_inline_json_response($response);
                    return;
                }
                redirect_to(url_for('admin_edit_image', [
                    'id' => $image['id'],
                    'saved' => 1,
                ]));
                return;
            } catch (ImageEditorDescriptionConflict $conflict) {
                admin_image_description_conflict_response(
                    (int) $image['id'],
                    $conflict->image,
                    $wantsJson,
                );
                return;
            } catch (\LengthException | \InvalidArgumentException $exception) {
                if ($wantsJson) {
                    admin_public_inline_json_response(
                        admin_mutation_error_envelope(
                            t(
                                'admin.gallery_editor.image_save_invalid',
                                'The photo description could not be saved.',
                            ),
                            $exception instanceof \LengthException
                                ? 'image_description_too_long'
                                : 'image_description_invalid',
                            admin_mutation_descriptor(
                                'image.update',
                                'image',
                                'update',
                                [(int) $image['id']],
                            ),
                        ),
                        422,
                    );
                    return;
                }
                flash_message('admin_notice', t(
                    'admin.gallery_editor.image_save_invalid',
                    'The photo description could not be saved.',
                ));
                redirect_to(url_for('admin_edit_image', ['id' => $image['id']]));
                return;
            }
        }
        $beforeTags = tag_names_for_entity('image', (int) $image['id']);
        try {
            if ($hasDescriptionRevision) {
                image_editor_update_fields_guarded(
                    (int) $image['id'],
                    (int) ($image['gallery_id'] ?? 0),
                    $fields,
                    $descriptionRevision,
                );
            } else {
                if (array_key_exists('description', $fields)) {
                    \Gallery\Services\image_editor_validate_description(
                        (string) $fields['description'],
                    );
                }
                image_editor_update_fields((int) $image['id'], $fields);
            }
        } catch (ImageEditorDescriptionConflict $conflict) {
            admin_image_description_conflict_response(
                (int) $image['id'],
                $conflict->image,
                $wantsJson,
            );
            return;
        } catch (\LengthException | \InvalidArgumentException $exception) {
            if ($wantsJson) {
                admin_public_inline_json_response(
                    admin_mutation_error_envelope(
                        t(
                            'admin.gallery_editor.image_save_invalid',
                            'The photo description could not be saved.',
                        ),
                        $exception instanceof \LengthException
                            ? 'image_description_too_long'
                            : 'image_description_invalid',
                        admin_mutation_descriptor(
                            'image.update',
                            'image',
                            'update',
                            [(int) $image['id']],
                        ),
                    ),
                    422,
                );
                return;
            }
            flash_message('admin_notice', t(
                'admin.gallery_editor.image_save_invalid',
                'The photo description could not be saved.',
            ));
            redirect_to(url_for('admin_edit_image', ['id' => $image['id']]));
            return;
        }
        if ($shouldUpdateLocalization) {
            content_save_localizations(
                'image',
                (int) $image['id'],
                $_POST['content_language'] ?? null,
                $_POST['translations'] ?? [],
            );
        }
        sync_entity_tags(
            'image',
            (int) $image['id'],
            (string) ($_POST['tags'] ?? ''),
        );
        if (
            public_path_schema_ready()
            && (
                (string) ($fields['title'] ?? '') !== (string) ($image['title'] ?? '')
                || (string) ($fields['visibility'] ?? '') !== (string) ($image['visibility'] ?? '')
            )
        ) {
            regenerate_public_paths();
        }
        // $image stores the freshly saved image metadata returned to side-panel saves.
        $image = find_image((int) $image['id'], true) ?: $image;
        if ($wantsJson) {
            $changedFields = [];
            foreach ([
                'title',
                'description',
                'visibility',
                'sort_order',
                'description_overlay_json',
                'nsfw_enabled',
                'editorial_rating',
                'thumbnail_min_size',
                'thumbnail_max_size',
            ] as $field) {
                $beforeValue = $beforeImage[$field] ?? null;
                $afterValue = $fields[$field] ?? $beforeValue;
                if ((string) ($beforeValue ?? '') !== (string) ($afterValue ?? '')) {
                    $changedFields[] = $field === 'description_overlay_json'
                        ? 'description_overlay'
                        : $field;
                }
            }
            if ($beforeTags !== tag_names_for_entity('image', (int) $image['id'])) {
                $changedFields[] = 'tags';
            }
            if ($shouldUpdateLocalization) {
                $changedFields[] = 'localizations';
            }
            header('Content-Type: application/json; charset=UTF-8');
            $response = admin_edit_image_success_response(
                $image,
                $changedFields,
                (string) ($_POST['panel'] ?? $_GET['panel'] ?? '') === '1',
            );
            $smartContext = admin_image_public_smart_gallery_context(
                (int) ($_POST['source_smart_gallery_id'] ?? 0),
                $changedFields,
            );
            if ($smartContext !== null) {
                $response['contexts'][] = $smartContext;
            }
            echo json_encode($response);
            return;
        }
        redirect_to(url_for('admin_edit_image', [
            'id' => $image['id'],
            'saved' => 1,
        ]));
    }
    $overlayGallery = find_gallery((int) ($image['gallery_id'] ?? 0));
    $overlayPresentation = \Gallery\Services\description_overlay_resolve(
        $overlayGallery['presentation_json'] ?? null,
        null,
    );
    $overlayEffective = \Gallery\Services\description_overlay_resolve(
        $overlayGallery['presentation_json'] ?? null,
        $image['description_overlay_json'] ?? null,
    );
    $overlayOverrides =
        \Gallery\Services\description_overlay_overrides_normalize(
            $image['description_overlay_json'] ?? null,
        );
    $thumbnailBoundsReady = thumbnail_bounds_schema_ready();
    $sourceSmartGalleryId = (int) ($_GET['source_smart_gallery_id'] ?? 0);
    if (
        $sourceSmartGalleryId < 1
        || !is_array(\Gallery\Services\smart_gallery_find_public_by_id(
            $sourceSmartGalleryId,
        ))
    ) {
        $sourceSmartGalleryId = 0;
    }
    \Gallery\Views\view_render_admin_edit_image([
        'image' => $image,
        'description_revision' => image_description_revision($image),
        'source_smart_gallery_id' => $sourceSmartGalleryId,
        'thumbnail_url' => thumbnail_url($image, 800),
        'csrf_html' => csrf_field(),
        'nsfw_ready' => nsfw_guard_schema_ready(),
        'smart_gallery_ready' =>
            feature_capability_effective_enabled('smart_galleries')
                && smart_gallery_schema_ready(),
        'thumbnail_bounds_ready' => $thumbnailBoundsReady,
        'thumbnail_bounds' => $thumbnailBoundsReady
            ? admin_image_thumbnail_bounds_view_model(
                isset($image['thumbnail_min_size'])
                    ? (int) $image['thumbnail_min_size']
                    : null,
                isset($image['thumbnail_max_size'])
                    ? (int) $image['thumbnail_max_size']
                    : null,
            ) : [],
        'tag_names' => tag_names_for_entity('image', (int) $image['id']),
        'tag_suggestions' => \Gallery\Services\all_tag_names(),
        'exif_ready' => exif_gps_schema_ready(),
        'has_gps' => image_has_gps($image),
        'ai_metadata' => admin_image_ai_metadata_view_model($image),
        'form_model' => admin_gallery_form_view_model('image', $image),
        'description_overlay' => [
            'ready' => \Gallery\Services\description_overlay_photo_schema_ready(),
            'baseline' => $overlayPresentation['config'],
            'config' => $overlayEffective['config'],
            'effective' => $overlayEffective['config'],
            'overrides' => $overlayOverrides['fields'],
            'sources' => $overlayEffective['sources'],
            'preview_image_url' => thumbnail_url($image, 800),
            'preview_description' => (string) ($image['description'] ?? ''),
        ],
    ]);
}
