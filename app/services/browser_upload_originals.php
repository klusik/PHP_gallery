<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/browser_upload_originals.php
 * Module Type: Service
 * Purpose: Register complete browser-staged files through the media owners.
 * Responsibilities: Recheck the destination and preserve exact commit identity.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use function Gallery\Core\normalize_relative_path;

/**
 * Load the existing attachment closure only for a PDF or music command.
 * @return void Attachment services are available to the authorized command.
 */
function browser_upload_load_attachment_owner(): void
{
    if (function_exists('Gallery\\Core\\cms_runtime_kernel')) {
        \Gallery\Core\cms_runtime_kernel()->load('gallery-pdf-documents');
    } else {
        require_once __DIR__ . '/gallery_pdf_documents.php';
        require_once __DIR__ . '/gallery_music.php';
    }
}

/**
 * Register a checksum-verified original while holding the existing writer lease.
 * @param int $actorId The freshly authenticated administrator.
 * @param int $galleryId The authorized physical destination identifier.
 * @param string $id Random browser upload key bound to this exact operation.
 * @param string $source Browser staging service's verified, confined local path.
 * @param array{kind:string,name:string,size:int,sha256:string,folder_path:string,source_index:int,upload_session_id:string,create_thumbnails:bool,convert_pages:bool,music_revision:string} $metadata Frozen original and destination identity.
 * @param callable(string,array<string,mixed>):void $checkpoint Persist exact registration evidence before any next write.
 * @param array<string,array<string,mixed>> $checkpoints Exact evidence from an interrupted finalization.
 * @return array<string,mixed> Bounded committed media receipt without credentials or temporary paths.
 */
function browser_upload_register_original(
    int $actorId,
    int $galleryId,
    string $id,
    string $source,
    array $metadata,
    callable $checkpoint,
    array $checkpoints,
): array {
    $writer = gallery_edit_writer_begin();
    try {
        $gallery = find_gallery($galleryId, true);
        $kind = $metadata['kind'];
        $capability = match ($kind) {
            'pdf' => 'gallery_pdf_documents',
            'music' => 'gallery_music',
            default => null,
        };
        if ($gallery === null || $gallery['folder_path'] !== $metadata['folder_path']
            || ($capability !== null && !feature_capability_effective_enabled($capability))
        ) {
            throw new BrowserUploadLargeFileException('upload_destination_unavailable');
        }
        gallery_upload_delegated_directory_identity($gallery['folder_path']);
        if ($kind === 'image') {
            return browser_upload_register_staged_image($gallery, $id, $source, $metadata, $checkpoint, $checkpoints);
        }

        browser_upload_load_attachment_owner();
        if ($kind === 'pdf') {
            $document = gallery_pdf_documents_attach(
                $gallery,
                $source,
                $metadata['name'],
                $metadata['name'],
                'manual',
                uploadId: gallery_pdf_documents_upload_id($actorId, $galleryId, $id),
                expectedSha256: $metadata['sha256'],
            );
            $result = [
                'document_id' => $document['id'],
                'convert_pages' => $metadata['convert_pages'],
            ];
        } else {
            // The playlist owner checks the original revision after exact replay.
            $revision = $metadata['music_revision'] !== ''
                ? $metadata['music_revision']
                : gallery_music_state($gallery)['write_revision'];
            $outcome = gallery_music_mutate(
                $gallery,
                $revision,
                'upload',
                source: $source,
                filename: $metadata['name'],
                uploadId: gallery_music_upload_id($actorId, $galleryId, $id),
                expectedSha256: $metadata['sha256'],
            );
            $result = [
                'track_id' => $outcome['track_id'],
                'music_revision' => $outcome['revision'],
                'catalog_sync_pending' => $outcome['catalog_sync_pending'],
            ];
        }
        gallery_attachment_storage_changed();
        return ['ok' => true] + $result;
    } catch (GalleryPdfSourceException | GalleryMusicUploadRefusal $exception) {
        throw new BrowserUploadLargeFileException('upload_invalid_media', $exception->getMessage());
    } finally {
        gallery_edit_writer_end($writer);
    }
}

/**
 * Apply the classic original validation and existing deterministic browser ordering.
 * @param array{id:int,folder_path:string} $gallery Persisted destination under the writer lease.
 * @param string $id Exact browser upload key, used only to identify private staging.
 * @param string $source Confined checksum-verified local source.
 * @param array{name:string,size:int,sha256:string,source_index:int,upload_session_id:string,create_thumbnails:bool} $metadata Frozen source and thumbnail preferences.
 * @param callable(string,array<string,mixed>):void $checkpoint Persist filename then row identity for crash recovery.
 * @param array<string,array<string,mixed>> $checkpoints Persisted evidence for an interrupted registration.
 * @return array{ok:true,uploaded:int,scanned:int,image_ids:list<int>,filenames:list<string>,thumbnails:int,thumbnail_failed:int} Acknowledged stored image and thumbnail counts.
 */
function browser_upload_register_staged_image(
    array $gallery,
    string $id,
    string $source,
    array $metadata,
    callable $checkpoint,
    array $checkpoints,
): array {
    try {
        gallery_upload_validate_original($source, $metadata['name']);
    } catch (RuntimeException $exception) {
        throw new BrowserUploadLargeFileException('upload_invalid_media', $exception->getMessage());
    }
    mutation_schema_assert_available(
        upload_ingestion_schema_status(),
        'browser_upload.register_staged_image',
        'Image upload requires the current gallery/image database schema. Run pending migrations first.',
        'Image upload schema is unavailable. The staged original was preserved.',
    );
    thumbnail_metadata_preflight_write_schema('browser_upload.staged_thumbnail_preflight');

    $galleryId = (int) $gallery['id'];
    $folder = gallery_upload_delegated_directory_identity($gallery['folder_path'])['directory'];
    $filename = $checkpoints['destination']['filename'] ?? null;
    if ($filename === null) {
        [$filename] = unique_gallery_upload_target($gallery, $metadata['name']);
        $checkpoint('destination', ['filename' => $filename]);
    }
    if (!is_string($filename) || normalize_relative_path($filename) !== $filename
        || str_contains($filename, '/') || !\Gallery\Core\is_supported_image_path($filename)
    ) {
        throw new BrowserUploadLargeFileException('upload_storage');
    }

    $imageId = (int) ($checkpoints['image']['id'] ?? 0);
    $scanned = 0;
    if ($imageId > 0) {
        // Renaming is allowed after the row identity has been durably recorded.
        $image = find_image($imageId, true);
        if (!is_array($image) || (int) $image['gallery_id'] !== $galleryId) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
    } else {
        $target = $folder . DIRECTORY_SEPARATOR . $filename;
        $temporary = $folder . DIRECTORY_SEPARATOR . '.browser-original-' . hash('sha256', $id) . '.tmp';
        browser_upload_install_staged_image(
            $source,
            $target,
            $temporary,
            $metadata,
            $checkpoint,
            $checkpoints['installed_inode'] ?? null,
        );
        $scanned = scan_gallery_selected_uploaded_images($galleryId, [$filename]);
        $image = uploaded_gallery_image_row_by_path($galleryId, $filename);
        if ($image === null) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
        $imageId = (int) $image['id'];
        $checkpoint('image', ['id' => $imageId]);
    }

    $relative = (string) $image['relative_path'];
    $identity = gallery_upload_delegated_file_identity($gallery['folder_path'], $relative);
    if ($identity['size'] !== $metadata['size']
        || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $folder . '/' . $relative))
    ) {
        throw new BrowserUploadLargeFileException('upload_storage');
    }
    if ($metadata['upload_session_id'] !== '') {
        browser_upload_apply_source_sort_order(
            $galleryId,
            [$relative => $metadata['source_index']],
            browser_upload_session_sort_base($galleryId, $metadata['upload_session_id']),
        );
    }
    if ($imageId > 0 && admin_upload_auto_rename_enabled()
        && !array_key_exists('renamed', $checkpoints)
    ) {
        gallery_upload_auto_rename_image_ids($galleryId, [$imageId]);
        $image = find_image($imageId, true) ?? $image;
        $checkpoint('renamed', ['done' => true]);
    }
    $thumbnail = $metadata['create_thumbnails']
        ? create_image_thumbnails_result($image, $gallery)
        : ['created' => 0, 'failed' => 0];
    return [
        'ok' => true,
        'uploaded' => 1,
        'scanned' => $scanned,
        'image_ids' => [$imageId],
        'filenames' => [(string) $image['relative_path']],
        'thumbnails' => (int) $thumbnail['created'],
        'thumbnail_failed' => (int) $thumbnail['failed'],
    ];
}

/**
 * Install the original atomically after staging and verifying it on the target filesystem.
 * @param string $source Verified browser staging file.
 * @param string $target Exact reserved gallery filename.
 * @param string $temporary Private sibling .tmp excluded from delivery and indexing.
 * @param array{size:int,sha256:string} $metadata Expected complete-byte identity.
 * @param callable(string,array<string,mixed>):void $checkpoint Persist the prepared inode before publishing it.
 * @param array{dev:int,ino:int}|null $installedIdentity Prior install witness when recovering after interruption.
 * @return void Leaves the exact verified original at its reserved target or throws.
 */
function browser_upload_install_staged_image(
    string $source,
    string $target,
    string $temporary,
    array $metadata,
    callable $checkpoint,
    ?array $installedIdentity,
): void {
    clearstatcache(true, $target);
    if (is_link($target) || is_link($temporary)) {
        throw new BrowserUploadLargeFileException('upload_storage');
    }
    if (file_exists($target)) {
        $stat = @lstat($target);
        if ($installedIdentity === null || !is_array($stat)
            || $stat['dev'] !== $installedIdentity['dev']
            || $stat['ino'] !== $installedIdentity['ino']
            || !is_file($target) || $stat['size'] !== $metadata['size']
            || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $target))
        ) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
        return;
    }
    if (file_exists($temporary) && (!is_file($temporary) || !@unlink($temporary))) {
        throw new BrowserUploadLargeFileException('upload_storage');
    }
    $input = @fopen($source, 'rb');
    $output = @fopen($temporary, 'xb');
    try {
        if (!is_resource($input) || !is_resource($output)) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
        @chmod($temporary, 0600);
        if (@stream_copy_to_stream($input, $output, $metadata['size'] + 1) !== $metadata['size']
            || !@fflush($output) || !@fsync($output)
            || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $temporary))
        ) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
        $stat = fstat($output);
        if (!is_array($stat) || $stat['ino'] < 1) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
        $checkpoint('installed_inode', ['dev' => $stat['dev'], 'ino' => $stat['ino']]);
        if (file_exists($target) || is_link($target) || !@rename($temporary, $target)) {
            throw new BrowserUploadLargeFileException('upload_storage');
        }
    } finally {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
