<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/controllers/admin_uploads/large_files.php
 * Module Type: Controller Part
 * Purpose: Serve the resumable original commands on the browser upload route.
 * Responsibilities: Authorize multipart commands and return canonical receipts.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Controllers;

use Gallery\Services\BrowserUploadLargeFileException;
use RuntimeException;
use Throwable;
use function Gallery\Core\admin_mutation_descriptor;
use function Gallery\Core\admin_mutation_error_envelope;
use function Gallery\Core\admin_mutation_panel_metadata;
use function Gallery\Core\admin_mutation_postcondition;
use function Gallery\Core\admin_mutation_public_gallery_context;
use function Gallery\Core\admin_mutation_success_envelope;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\url_for;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\browser_upload_fragment_bytes;
use function Gallery\Services\browser_upload_large_file_admit;
use function Gallery\Services\browser_upload_large_file_begin;
use function Gallery\Services\browser_upload_large_file_cancel;
use function Gallery\Services\browser_upload_large_file_finalize;
use function Gallery\Services\browser_upload_large_file_status;
use function Gallery\Services\browser_upload_register_original;
use function Gallery\Services\browser_upload_server_upload_limit_bytes;
use function Gallery\Services\browser_upload_settings;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\find_gallery;
use function Gallery\Services\gallery_lightbox_total_count;
use function Gallery\Services\gallery_music_formats;
use function Gallery\Services\t;

/**
 * Read a string from the multipart command, rejecting array-shaped fields.
 * @param string $name Exact form field name.
 * @return string Submitted text, or an empty string when the field was omitted.
 */
function admin_upload_original_field(string $name): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value)) {
        throw new BrowserUploadLargeFileException('upload_invalid');
    }
    return $value;
}

/**
 * Read one nonnegative integer without coercing invalid or overflowing input.
 * @param string $name Exact form field name.
 * @param int $default Value for an omitted field.
 * @return int An in-range number or the supplied default.
 */
function admin_upload_original_integer(string $name, int $default = 0): int
{
    $value = admin_upload_original_field($name);
    if ($value === '') {
        return $default;
    }
    $integer = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0]],
    );
    if ($integer === false) {
        throw new BrowserUploadLargeFileException('upload_invalid');
    }
    return $integer;
}

/**
 * Admit only the original types supported by the existing media owners.
 * @param string $kind PDF, image or music command kind.
 * @param string $name Original basename, never a requested storage path.
 * @param int $size Logical file size, including all fragments.
 * @return int The logical maximum enforced again by the staging service.
 */
function admin_upload_original_max_bytes(string $kind, string $name, int $size): int
{
    switch ($kind) {
        case 'pdf':
            if (preg_match('/\.pdf$/iD', $name) !== 1) {
                throw new BrowserUploadLargeFileException('upload_invalid_media');
            }
            if ($size < \Gallery\Services\GALLERY_PDF_DOCUMENT_MIN_BYTES) {
                throw new BrowserUploadLargeFileException('upload_invalid_media');
            }
            return \Gallery\Services\GALLERY_PDF_DOCUMENT_MAX_BYTES;
        case 'music':
            \Gallery\Services\browser_upload_load_attachment_owner();
            if (!isset(gallery_music_formats()[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
                throw new BrowserUploadLargeFileException('upload_invalid_media');
            }
            return \Gallery\Core\GALLERY_MUSIC_ORIGINAL_MAX_BYTES;
        default:
            if (!\Gallery\Core\is_supported_image_path($name)) {
                throw new BrowserUploadLargeFileException('upload_invalid_media');
            }
            return \Gallery\Services\BROWSER_UPLOAD_IMAGE_ORIGINAL_MAX_BYTES;
    }
}

/**
 * Resolve a fresh physical destination for the authenticated command.
 * @param int $galleryId Requested gallery identifier.
 * @param string $kind Already validated PDF, image or music kind.
 * @return array{id:int,folder_path:string} Active gallery row authorized for the current administrator.
 */
function admin_upload_original_destination(int $galleryId, string $kind): array
{
    $capability = match ($kind) {
        'pdf' => 'gallery_pdf_documents',
        'music' => 'gallery_music',
        default => null,
    };
    if ($capability !== null && !feature_capability_effective_enabled($capability)) {
        throw new BrowserUploadLargeFileException('upload_disabled');
    }
    $gallery = find_gallery($galleryId, true);
    if ($gallery === null || (string) ($gallery['folder_path'] ?? '') === '') {
        throw new BrowserUploadLargeFileException('upload_destination_unavailable');
    }
    return $gallery;
}

/**
 * Send a localized refusal for an original transfer command.
 * @param string $reason Stable upload refusal code.
 * @return void Write a failure envelope with authoritative retry semantics.
 */
function admin_upload_original_error(string $reason): void
{
    [$status, $message] = match ($reason) {
        'upload_csrf' => [403, t('admin.upload.error_invalid_csrf')],
        'upload_disabled' => [403, t('browser_upload.error_disabled')],
        'upload_missing', 'upload_expired' => [410, t('browser_upload.original_expired')],
        'upload_too_large' => [422, t('browser_upload.original_size')],
        'upload_chunk_too_large' => [413, t('browser_upload.original_request_size')],
        'upload_invalid_media' => [422, t('browser_upload.original_invalid')],
        'upload_destination_unavailable' => [404, t('gallery.error.not_found')],
        'upload_busy', 'upload_incomplete' => [409, t('browser_upload.original_retry')],
        'upload_conflict', 'upload_chunk_conflict' => [409, t('browser_upload.original_conflict')],
        'upload_integrity', 'upload_chunk_invalid' => [422, t('browser_upload.original_integrity')],
        'upload_capacity' => [507, t('browser_upload.original_capacity')],
        'upload_storage' => [503, t('browser_upload.original_storage')],
        default => [422, t('browser_upload.original_invalid')],
    };
    $response = admin_mutation_error_envelope($message, $reason);
    $response['retryable'] = in_array($reason, [
        'upload_busy', 'upload_chunk_too_large', 'upload_storage', 'upload_incomplete',
    ], true);
    $response['definitive'] = in_array($reason, [
        'upload_invalid', 'upload_invalid_media', 'upload_too_large', 'upload_integrity',
    ], true);
    admin_upload_browser_json_response($response, $status);
}

/**
 * Render one completed original as a canonical persistent admin mutation.
 * @param array{id:int,folder_path:string} $gallery Fresh authorized gallery row.
 * @param string $kind PDF, image or music original.
 * @param array<string,mixed> $receipt Durable media receipt with its canonical identity.
 * @return array<string,mixed> Mutation envelope and fresh attachment controls where needed.
 */
function admin_upload_original_result(array $gallery, string $kind, array $receipt): array
{
    $galleryId = (int) $gallery['id'];
    $images = $kind === 'image';
    $tab = $images
        ? ['tab' => 'admin-edit-images']
        : ['tab' => 'admin-edit-media', 'media_section' => $kind];
    $editUrl = url_for('admin_edit_gallery', ['id' => $galleryId] + $tab);
    $descriptor = $images
        ? admin_mutation_descriptor('image.upload', 'image', 'upload', $receipt['image_ids'])
        : admin_mutation_descriptor('gallery.' . $kind . '.upload', 'gallery', 'update', [$galleryId]);
    $url = gallery_public_url($gallery);
    $context = admin_mutation_public_gallery_context(
        $galleryId,
        $url,
        $images ? admin_mutation_postcondition('gallery_image_count', [
            'gallery_id' => $galleryId,
            'count' => gallery_lightbox_total_count($gallery, false, false),
        ]) : null,
    );
    $response = admin_mutation_success_envelope(
        t('admin.upload.complete', 'Upload complete.'),
        $descriptor,
        admin_mutation_panel_metadata('gallery-edit', $editUrl, true),
        [$context],
        ['redirect_url' => $editUrl],
    ) + [
        'gallery_id' => $galleryId,
        'gallery_url' => $url,
        'edit_url' => $editUrl,
        'redirect_url' => $editUrl,
    ] + $receipt;
    if ($kind === 'pdf' && !empty($receipt['convert_pages'])) {
        \Gallery\Services\browser_upload_load_attachment_owner();
        if (!function_exists(__NAMESPACE__ . '\\admin_gallery_pdf_documents_html')) {
            require_once __DIR__ . '/../gallery_pdf_documents.php';
        }
        $response['panel_html'] = admin_gallery_pdf_documents_html($gallery);
    }
    return $response;
}

/**
 * Handle authenticated original transfer commands on the established upload route.
 * @param int $actorId The current administrator from the request boundary.
 * @return void Send a scoped acknowledgement, definitive failure or committed mutation.
 */
function admin_upload_original_request(int $actorId): void
{
    header('Cache-Control: private, no-store');
    try {
        admin_upload_browser_verify_csrf();
    } catch (RuntimeException) {
        admin_upload_original_error('upload_csrf');
        return;
    }
    try {
        require_once __DIR__ . '/../../services/browser_upload_originals.php';
        $settings = browser_upload_settings();
        if (empty($settings['enabled'])) {
            throw new BrowserUploadLargeFileException('upload_disabled');
        }
        $action = admin_upload_original_field('large_file_action');
        $kind = admin_upload_original_field('kind');
        if (!in_array($kind, ['image', 'pdf', 'music'], true)) {
            throw new BrowserUploadLargeFileException('upload_invalid');
        }
        $galleryId = admin_upload_original_integer('gallery_id');
        $id = admin_upload_original_field('upload_id');
        $gallery = admin_upload_original_destination($galleryId, $kind);
        $folder = (string) $gallery['folder_path'];
        $state = match ($action) {
            'begin' => admin_upload_original_begin($actorId, $gallery, $id, $kind),
            'status' => browser_upload_large_file_status($actorId, $galleryId, $id, $kind, $folder),
            'fragment' => admin_upload_original_admit(
                $actorId,
                $gallery,
                $id,
                $kind,
                browser_upload_fragment_bytes(browser_upload_server_upload_limit_bytes(), $settings),
            ),
            'finalize' => browser_upload_large_file_finalize(
                $actorId,
                $galleryId,
                $id,
                static fn(string $source, array $metadata, callable $checkpoint, array $checkpoints): array =>
                    browser_upload_register_original(
                        $actorId, $galleryId, $id, $source, $metadata, $checkpoint, $checkpoints,
                    ),
                $kind,
                $folder,
            ),
            'cancel' => browser_upload_large_file_cancel($actorId, $galleryId, $id, $kind, $folder),
            default => throw new BrowserUploadLargeFileException('upload_invalid'),
        };
        if (is_array($state['result'])) {
            $state['result'] = admin_upload_original_result($gallery, $kind, $state['result']);
        }
        admin_upload_browser_json_response(['ok' => true] + $state);
    } catch (BrowserUploadLargeFileException $exception) {
        admin_upload_original_error($exception->reason);
    } catch (Throwable $exception) {
        // Keep private paths, fragment digests and transfer identifiers out of regular responses/logs.
        admin_log_event('error', 'gallery.browser_original_failed', 'Browser original upload failed.', [
            'exception' => get_class($exception),
        ]);
        admin_upload_original_error('upload_storage');
    }
}

/**
 * Freeze the logical original description before the first fragment is admitted.
 * @param int $actorId Authenticated administrator identifier.
 * @param array{id:int,folder_path:string} $gallery Fresh authorized destination.
 * @param string $id Lowercase hexadecimal browser identity.
 * @param string $kind Admitted PDF, image or music type.
 * @return array{state:string,next_offset:int,result:array<string,mixed>|null} Session receipt.
 */
function admin_upload_original_begin(int $actorId, array $gallery, string $id, string $kind): array
{
    $name = admin_upload_original_field('name');
    $size = admin_upload_original_integer('size');
    return browser_upload_large_file_begin($actorId, (int) $gallery['id'], $id, [
        'kind' => $kind,
        'name' => $name,
        'size' => $size,
        'sha256' => admin_upload_original_field('sha256'),
        'source_index' => admin_upload_original_integer('source_index'),
        'upload_session_id' => admin_upload_original_field('upload_session_id'),
        'create_thumbnails' => admin_upload_original_field('create_thumbnails') === '1',
        'convert_pages' => admin_upload_original_field('convert_pages') === '1',
        'music_revision' => admin_upload_original_field('music_revision'),
        'folder_path' => (string) $gallery['folder_path'],
    ], admin_upload_original_max_bytes($kind, $name, $size));
}

/**
 * Admit one actual PHP multipart upload into its bound transfer.
 * @param int $actorId Authenticated administrator identifier.
 * @param array{id:int,folder_path:string} $gallery Fresh authorized destination.
 * @param string $id Lowercase hexadecimal browser identity.
 * @param string $kind Admitted PDF, image or music type.
 * @param int $maxBytes Effective fragment payload ceiling.
 * @return array{state:string,next_offset:int,result:array<string,mixed>|null} Acknowledged progress.
 */
function admin_upload_original_admit(
    int $actorId,
    array $gallery,
    string $id,
    string $kind,
    int $maxBytes,
): array {
    $file = $_FILES['fragment'] ?? [];
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new BrowserUploadLargeFileException('upload_chunk_too_large');
    }
    if ($error === UPLOAD_ERR_PARTIAL) {
        throw new BrowserUploadLargeFileException('upload_incomplete');
    }
    $source = $file['tmp_name'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source)) {
        throw new BrowserUploadLargeFileException('upload_chunk_invalid');
    }
    return browser_upload_large_file_admit(
        $actorId,
        (int) $gallery['id'],
        $id,
        admin_upload_original_integer('offset'),
        admin_upload_original_field('fragment_sha256'),
        $source,
        $maxBytes,
        $kind,
        (string) $gallery['folder_path'],
    );
}
