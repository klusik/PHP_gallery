<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_storage_inspector_media.php
 * Module Type: Service Module
 * Purpose: Project indexed media and verify only selected Storage inspector files.
 * Responsibilities: Keep interactive Storage inspection in its explicit route closure.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Models\gallery_attachment_storage_model_inspector_music_repository;
use function Gallery\Models\gallery_attachment_storage_model_inspector_page;
use function Gallery\Models\gallery_model_find_by_id;
use function Gallery\Models\admin_storage_statistics_model_inspector_group;
use function Gallery\Models\admin_storage_statistics_model_inspector_source;
use function Gallery\Models\admin_storage_statistics_model_inspector_thumbnails;

/**
 * Provide a bounded current view of indexed source images without filesystem work.
 *
 * @param string $context Admitted source scope.
 * @param string $target Optional group identity.
 * @return list<array{name:string,size:string,id:string,inspectable:bool,preview:?array{small:string,large:string}}> Source names and indexed size values.
 */
function admin_storage_statistics_inspector_sources(string $context = 'source-images', string $target = ''): array
{
    $rows = match ($context) {
        'source-images' => admin_storage_statistics_model_inspector_group('all', []),
        'source-type' => preg_match('/\A[a-z0-9]{1,12}\z/', $target)
            ? admin_storage_statistics_model_inspector_group('type', [$target])
            : throw new \InvalidArgumentException('Invalid source type'),
        'source-gallery' => preg_match('/\A[1-9][0-9]{0,19}\z/', $target)
            ? admin_storage_statistics_model_inspector_group('gallery', [$target]) : [],
        'source-bucket' => admin_storage_statistics_inspector_bucket($target),
        'source-largest' => admin_storage_statistics_model_inspector_group('largest', []),
        'source-masters' => admin_storage_statistics_model_inspector_group('dng', []),
    };
    $previews = $context === 'source-masters' ? [] : admin_storage_statistics_inspector_list_previews($rows);
    return array_map(
        /** Format an indexed source row. @param array{image_id:int|string,filename:string,file_size:int|string|null} $row Source metadata. @return array{name:string,size:string,id:string,inspectable:bool,preview:?array{small:string,large:string}} Source label and size. */
        static fn (array $row): array => [
            'name' => (string) $row['filename'],
            'size' => $context !== 'source-masters' && (int) $row['file_size'] > 0
                ? \Gallery\Core\format_bytes((int) $row['file_size']) : '—',
            'id' => (string) $row['image_id'],
            'inspectable' => true,
            'preview' => $previews[$row['image_id']] ?? null,
        ],
        $rows,
    );
}

/**
 * Select small and hover variants from the current source page in one batch.
 *
 * @param list<array{image_id:int|string,filename:string,file_size:int|string|null}> $rows Current bounded source page.
 * @return array<int|string,array{small:string,large:string}> Indexed variant identities keyed by original image.
 */
function admin_storage_statistics_inspector_list_previews(array $rows): array
{
    if ($rows === []) {
        return [];
    }
    $images = array_map('strval', array_column($rows, 'image_id'));
    $variants = admin_storage_statistics_inspector_thumbnail_rows(null, null, null, $images);
    $previews = [];
    $hover = [];
    foreach ($variants as $variant) {
        $id = $variant['image_id'];
        $previews[$id] ??= ['small' => (string) $variant['id'], 'large' => (string) $variant['id']];
        if ((int) $variant['size_px'] >= ADMIN_STORAGE_INSPECTOR_HOVER_VARIANT_WIDTH && !isset($hover[$id])) {
            $previews[$id]['large'] = (string) $variant['id'];
            $hover[$id] = true;
        }
    }
    return $previews;
}

/**
 * Preferred minimum hover variant width. Type: integer. Units: pixels. Scope: one listed image.
 * Consumers: inspector variant selection. Rationale: choose the smallest existing derivative suitable for the enlarged preview.
 *
 * @var int
 */
const ADMIN_STORAGE_INSPECTOR_HOVER_VARIANT_WIDTH = 600;

/**
 * Read a live source page using the same inclusive lower and exclusive upper bounds as its overview group.
 *
 * @param string $target Overview size-bucket key.
 * @return list<array{image_id:int|string,filename:string,file_size:int|string|null}> Matching indexed sources.
 */
function admin_storage_statistics_inspector_bucket(string $target): array
{
    $range = admin_storage_statistics_size_bounds()[$target] ?? null;
    if ($range === null) {
        return [];
    }
    [$lower, $upper] = $range;
    return $upper !== null
        ? admin_storage_statistics_model_inspector_group('bucket', [$lower, $upper])
        : admin_storage_statistics_model_inspector_group('bucket-open', [$lower]);
}

/**
 * Return cached chart groups with scoped links to live file lists.
 *
 * @param string $context Overview chart context.
 * @return list<array{name:string,size:string,id:string,context:string}> Cached label, bytes and a context target.
 */
function admin_storage_statistics_inspector_groups(string $context): array
{
    [$key, $field, $action] = match ($context) {
        'source-types' => ['type_rows', 'extension', 'source-type'],
        'source-buckets' => ['size_bucket_rows', 'bucket_key', 'source-bucket'],
        'source-galleries' => ['largest_gallery_rows', 'gallery_id', 'source-gallery'],
        'source-generated' => ['generated_type_rows', 'format', 'source-thumbnails'],
    };
    $snapshot = admin_storage_statistics_cached_snapshot(checkFreshness: false);
    $groups = [];
    foreach ($snapshot[$key] ?? [] as $row) {
        if (!is_array($row) || !isset($row['label'], $row['bytes'])) {
            continue;
        }
        $label = isset($row['label_key']) ? t($row['label_key'], $row['label']) : $row['label'];
        $groups[] = [
            'name' => $label,
            'size' => \Gallery\Core\format_bytes((int) $row['bytes']),
            'id' => (string) ($row[$field] ?? ''),
            'context' => ($row['kind'] ?? '') === 'display_master' ? 'source-masters' : $action,
        ];
    }
    return $groups;
}

/**
 * Prepare current or cached overview links for one aggregate media context.
 *
 * @param string $context Admitted aggregate media context.
 * @return list<array{name:string,size:string,id:string,context:string}> Media links and recorded storage estimates.
 */
function admin_storage_statistics_inspector_media_links(string $context): array
{
    if (in_array($context, ['source-pdf', 'source-music'], true)) {
        $kind = $context === 'source-pdf' ? 'pdf' : 'music';
        $links = array_map(
            /** Map one gallery accounting row. @param array{id:int|string,title:string,file_bytes:int|string} $row Accounting row. @return array{name:string,size:string,id:string,context:string} Gallery detail link. */
            static fn (array $row): array => [
                'name' => $row['title'] !== '' ? $row['title'] : '#' . $row['id'],
                'size' => \Gallery\Core\format_bytes((int) $row['file_bytes']),
                'id' => (string) $row['id'],
                'context' => 'source-' . $kind . '-gallery',
            ],
            gallery_attachment_storage_model_inspector_page($kind),
        );
        if ($kind === 'music' && db_table_exists('music_repository_assets')) {
            array_unshift($links, [
                'name' => t('admin.storage.inspector.repository', 'Music library'),
                'size' => '—',
                'id' => '',
                'context' => 'source-music-repository',
            ]);
        }
        return $links;
    }

    $snapshot = admin_storage_statistics_cached_snapshot(checkFreshness: false);
    $groups = [
        ['source-images', 'original_bytes', t('admin.storage.source_only', 'Source photos only')],
        ['source-thumbnails', 'generated_thumbnail_bytes', t('admin.storage.generated_thumbnails', 'Generated thumbnails')],
        ['source-masters', 'display_master_bytes', t('admin.storage.display_masters', 'Display masters')],
    ];
    if ($context === 'source-all-media') {
        $groups[] = ['source-pdf', 'pdf_bytes', t('admin.storage.pdf_originals', 'PDF originals')];
        $groups[] = ['source-music', 'music_bytes', t('admin.storage.music_originals', 'Music originals')];
    }
    $links = [];
    foreach ($groups as [$action, $key, $label]) {
        $links[] = ['name' => $label, 'size' => \Gallery\Core\format_bytes((int) ($snapshot[$key] ?? 0)), 'id' => '', 'context' => $action];
    }
    return $links;
}

/**
 * Read indexed attachment identities for one physical gallery.
 *
 * @param string $kind Exact PDF or music category.
 * @param array{id:int,folder_path:string} $gallery Persisted owner.
 * @param string $root Resolved confined gallery root.
 * @return array<string,array{filename:string,size:?int,relative:string,routable?:bool}> Indexed display names and private relative paths.
 */
function admin_storage_statistics_inspector_attachment_index(string $kind, array $gallery, string $root): array
{
    $records = [];
    if ($kind === 'pdf') {
        foreach (gallery_pdf_documents_read_index($root) as $entry) {
            $records[$entry['id']] = [
                'filename' => $entry['filename'], 'size' => (int) $entry['size'],
                'relative' => '/.gallery-pdf-documents/' . gallery_pdf_documents_storage_name($entry),
            ];
        }
        $ofp = simbrief_ofp_gallery_manifest($gallery)['ofp_pdf_file'] ?? null;
        if (is_string($ofp) && gallery_pdf_filename_valid($ofp)) {
            $records['ofp'] = ['filename' => $ofp, 'size' => null, 'relative' => '/' . $ofp];
        }
        return $records;
    }

    $music = \Gallery\Models\gallery_music_model_read($root . '/.gallery-music');
    foreach ($music['tracks'] as $entry) {
        if (empty($entry['asset_id'])) {
            $records[$entry['id']] = [
                'filename' => $entry['filename'], 'size' => (int) $entry['size'],
                'relative' => '/.gallery-music/' . $entry['id'] . '.bin', 'routable' => true,
            ];
        }
    }
    foreach ($music['legacy_cleanup'] ?? [] as $entry) {
        $id = $entry['track_id'];
        $records[$id] ??= ['filename' => $id . '.bin', 'size' => (int) $entry['size'], 'relative' => '/.gallery-music/' . $id . '.bin'];
    }
    return $records;
}

/**
 * Read one admitted attachment index or the central registered music inventory.
 *
 * @param string $context Admitted attachment list context.
 * @param string $target Scoped gallery identity, unused for the central catalog.
 * @return list<array{name:string,size:string,context:string,id:string}> Indexed original filenames and recorded sizes.
 */
function admin_storage_statistics_inspector_attachment_files(string $context, string $target): array
{
    if ($context === 'source-music-repository') {
        return array_map(
            /** Present a central original. @param array{id:string,filename:string,byte_size:int|string} $row Indexed original. @return array{name:string,size:string,context:string,id:string} Display data. */
            static fn (array $row): array => [
                'name' => $row['filename'], 'size' => \Gallery\Core\format_bytes((int) $row['byte_size']),
                'context' => 'attachment-detail', 'id' => 'repository:0:' . $row['id'],
            ],
            gallery_attachment_storage_model_inspector_music_repository(),
        );
    }
    $id = filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $gallery = $id === false ? null : gallery_model_find_by_id($id);
    $root = $gallery === null ? null : gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        return [];
    }
    $kind = $context === 'source-pdf-gallery' ? 'pdf' : 'music';
    $rows = [];
    foreach (array_slice(admin_storage_statistics_inspector_attachment_index($kind, $gallery, $root), 0, \Gallery\Models\ADMIN_DATABASE_INSPECTOR_PAGE_SIZE, true) as $key => $entry) {
        $rows[] = [
            'name' => $entry['filename'],
            'size' => $entry['size'] === null ? '—' : \Gallery\Core\format_bytes($entry['size']),
            'context' => 'attachment-detail',
            'id' => $kind . ':' . $id . ':' . $key,
        ];
    }
    return $rows;
}

/**
 * Show or explicitly verify one indexed attachment identified by its category and owner.
 *
 * @param string $target Opaque category, gallery and attachment identity.
 * @param bool $verify Whether to perform the physical file check.
 * @return array{sourceDetail:array<string,string>,attachment:bool,galleryId?:int,attachmentRoute?:string,attachmentKey?:string,repositoryAvailable?:bool} Metadata and admitted routing identities.
 */
function admin_storage_statistics_inspector_attachment_detail(string $target, bool $verify): array
{
    $missing = ['sourceDetail' => [], 'attachment' => true];
    if (!preg_match('/\A(pdf|music|repository):([0-9]{1,20}):([a-f0-9]{32}|ofp)\z/', $target, $matches)) {
        return $missing;
    }
    [, $kind, $owner, $key] = $matches;
    if ($kind === 'repository') {
        $row = gallery_attachment_storage_model_inspector_music_repository($key)[0] ?? null;
        if ($row === null) {
            return $missing;
        }
        $entry = ['filename' => $row['filename'], 'size' => (int) $row['byte_size'], 'relative' => '/' . $key . '.bin'];
        $root = $verify ? music_repository_directory(false) : null;
    } else {
        $id = filter_var($owner, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $gallery = $id === false ? null : gallery_model_find_by_id($id);
        $root = $gallery === null ? null : gallery_pdf_documents_gallery_directory($gallery);
        if ($root === null) {
            return $missing;
        }
        $entry = admin_storage_statistics_inspector_attachment_index($kind, $gallery, $root)[$key] ?? null;
        if ($entry === null) {
            return $missing;
        }
    }
    $data = [
        'name' => $entry['filename'],
        'path' => ltrim($entry['relative'], '/'),
        'recorded' => $entry['size'] === null ? '—' : \Gallery\Core\format_bytes($entry['size']),
    ];
    if ($verify) {
        clearstatcache(true);
        $bytes = $root === null ? null : gallery_attachment_storage_file_size($root, $entry['relative']);
        $data['file-status'] = $bytes === null
            ? t('admin.configuration_audit.value_status.missing', 'Missing') : t('admin.upload.available', 'Available');
        $data['verified'] = $bytes === null ? '—' : \Gallery\Core\format_bytes($bytes);
    }
    $result = ['sourceDetail' => $data, 'attachment' => true];
    if ($kind === 'repository') {
        $result['repositoryAvailable'] = !$verify || $bytes !== null;
    } else {
        $result['sourceDetail']['gallery'] = (string) $gallery['title'];
        $result['galleryId'] = $id;
        if ((!$verify || $bytes !== null) && ($kind === 'pdf' || !empty($entry['routable']))) {
            $result['attachmentRoute'] = $kind === 'pdf' ? 'gallery_ofp_pdf' : 'gallery_music';
            $result['attachmentKey'] = $key;
        }
    }
    return $result;
}

/**
 * Prepare current thumbnail metadata from the same configured scope as storage statistics.
 *
 * @param ?string $image Optional source image for a variant comparison.
 * @param ?string $format Optional exact thumbnail format.
 * @return list<array{name:string,size:string,id:string,context:string,inspectable:bool}> Indexed variants and source identities.
 */
function admin_storage_statistics_inspector_thumbnails(?string $image = null, ?string $format = null): array
{
    return array_map(
        /** Format an indexed variant. @param array{filename:string,format:string,size_px:int|string,file_size:int|string|null,image_id:int|string,id:int|string} $row Variant metadata. @return array{name:string,size:string,id:string,context:string,inspectable:bool} Variant display values. */
        static fn (array $row): array => [
            'name' => ($image === null ? $row['filename'] . ' · ' : '')
                . strtoupper($row['format']) . ' · ' . $row['size_px'] . ' px',
            'size' => (int) $row['file_size'] > 0
                ? \Gallery\Core\format_bytes((int) $row['file_size']) : '—',
            'id' => (string) $row['id'],
            'context' => 'thumbnail-detail',
            'inspectable' => true,
        ],
        admin_storage_statistics_inspector_thumbnail_rows($image, $format, null),
    );
}

/**
 * Read approved thumbnail metadata in the current configured storage scope.
 *
 * @param ?string $image Optional source identity.
 * @param ?string $format Optional exact thumbnail format.
 * @param ?string $variant Optional exact variant identity.
 * @param list<string> $pageImages Optional bounded source page to batch.
 * @return list<array{id:string|int,image_id:string|int,filename:string,format:string,size_px:string|int,file_size:string|int|null,width:string|int|null,height:string|int|null}> Read-only thumbnail metadata.
 */
function admin_storage_statistics_inspector_thumbnail_rows(?string $image, ?string $format, ?string $variant, array $pageImages = []): array
{
    $sizes = array_values(array_unique(array_filter(
        array_map('intval', thumbnail_sizes()),
        static fn (int $size): bool => $size > 0,
    )));
    if ($sizes === []) {
        return [];
    }
    if ($pageImages !== []) {
        // The current schema is required for list admission. Unknown or older metadata stays a placeholder.
        try {
            return admin_storage_statistics_model_inspector_thumbnails($sizes, true, null, null, null, $pageImages);
        } catch (\PDOException) {
            return [];
        }
    }
    if (!admin_storage_statistics_thumbnail_metadata_available()) {
        return [];
    }
    $matchVersion = function_exists('Gallery\Services\db_column_exists')
        && db_column_exists('image_thumbnail_variants', 'derivative_version')
        && db_column_exists('images', 'thumbnail_derivative_version');
    return admin_storage_statistics_model_inspector_thumbnails($sizes, $matchVersion, $image, $format, $variant);
}

/**
 * Resolve an admitted indexed thumbnail to its current naming inputs.
 *
 * @param string $id Exact indexed variant identity.
 * @return ?array{row:array,source:array,gallery:array,relative:string} Metadata and safely derived relative path.
 */
function admin_storage_statistics_inspector_thumbnail_record(string $id): ?array
{
    $row = admin_storage_statistics_inspector_thumbnail_rows(null, null, $id)[0] ?? null;
    if ($row === null) {
        return null;
    }
    $source = admin_storage_statistics_model_inspector_source(
        (string) $row['image_id'], db_column_exists('images', 'thumbnail_derivative_version'),
        db_column_exists('images', 'thumbnail_source_identity_version'),
    );
    if ($source === null) {
        return null;
    }
    $gallery = admin_storage_statistics_gallery_shape($source);
    $image = admin_storage_statistics_image_shape($source);
    $image['thumbnail_source_identity_version'] = (int) $source['thumbnail_source_identity_version'];
    if (!thumbnail_legacy_identity_owned($image)) {
        return null;
    }
    $relative = thumbnail_metadata_relative_path($image, (int) $row['size_px'], $row['format']);
    return compact('row', 'source', 'gallery', 'relative');
}

/**
 * Return an indexed thumbnail's recorded or explicitly verified details.
 *
 * @param string $id Exact indexed variant identity.
 * @param bool $verify Whether to check current physical existence and size.
 * @return array{details:array<string,string>,image:string,galleryId:?int,compareOriginal:bool} Metadata, gallery and original identity.
 */
function admin_storage_statistics_inspector_thumbnail_detail(string $id, bool $verify): array
{
    $record = admin_storage_statistics_inspector_thumbnail_record($id);
    if ($record === null) {
        return ['details' => [], 'image' => '', 'galleryId' => null, 'compareOriginal' => false];
    }
    $row = $record['row'];
    $details = [
        'gallery' => $record['source']['gallery_title'],
        'path' => $record['relative'],
        'format' => strtoupper($row['format']),
        'recorded' => (int) $row['file_size'] > 0 ? \Gallery\Core\format_bytes((int) $row['file_size']) : '—',
        'dimensions' => $row['width'] && $row['height'] ? $row['width'] . ' × ' . $row['height'] : '—',
    ];
    if ($verify) {
        clearstatcache(true);
        $root = gallery_pdf_documents_gallery_directory($record['gallery']);
        $size = $root === null ? null : gallery_attachment_storage_file_size($root, '/' . $record['relative']);
        $details['file-status'] = $size === null
            ? t('admin.configuration_audit.value_status.missing', 'Missing') : t('admin.upload.available', 'Available');
        $details['verified'] = $size === null ? '—' : \Gallery\Core\format_bytes($size);
    }
    return [
        'details' => $details,
        'image' => (string) $row['image_id'],
        'galleryId' => (int) $record['source']['gallery_id'],
        'compareOriginal' => admin_storage_statistics_inspector_inline_image($record['source']['mime_type']),
    ];
}

/**
 * Maximum admitted preview size. Type: integer. Units: bytes. Scope: one image.
 * Consumers: inspector preview. Rationale: bound an explicitly requested image stream.
 *
 * @var int
 */
const ADMIN_STORAGE_INSPECTOR_PREVIEW_BYTES = 5 * 1024 * 1024;

/**
 * Maximum admitted new-tab media size. Type: integer. Units: bytes. Scope: one stream.
 * Consumers: inspector external media actions. Rationale: bound an explicit full-size read.
 *
 * @var int
 */
const ADMIN_STORAGE_INSPECTOR_EXTERNAL_MEDIA_BYTES = 100 * 1024 * 1024;

/**
 * Resolve an indexed image or exact derivative without invoking public media repair.
 *
 * @param string $id Exact source or variant identity.
 * @param string $kind Admitted image context.
 * @param bool $external Whether the user opened the exact file in a new tab.
 * @return ?array{stream:resource,bytes:int,mime:string} Confined readable image.
 */
function admin_storage_statistics_inspector_preview(string $id, string $kind, bool $external): ?array
{
    if ($kind === 'thumbnail-preview') {
        $record = admin_storage_statistics_inspector_thumbnail_record($id);
        if ($record === null) {
            return null;
        }
        $gallery = $record['gallery'];
        $relative = '/' . $record['relative'];
        $format = $record['row']['format'];
    } else {
        $row = admin_storage_statistics_model_inspector_source(
            $id, db_column_exists('images', 'thumbnail_derivative_version'),
            db_column_exists('images', 'thumbnail_source_identity_version'),
        );
        if ($row === null) {
            return null;
        }
        $gallery = admin_storage_statistics_gallery_shape($row);
        if ($kind === 'source-master-preview') {
            $image = admin_storage_statistics_image_shape($row);
            $image['thumbnail_source_identity_version'] = (int) $row['thumbnail_source_identity_version'];
            if (!image_uses_dng_display_derivatives($row) || !thumbnail_legacy_identity_owned($image)) {
                return null;
            }
            $relative = '/thumbs/' . dng_display_master_filename($image);
            $format = 'webp';
        } else {
            $relative = '/' . \Gallery\Core\normalize_relative_path($row['relative_path']);
            $format = match ($row['mime_type']) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => $external && image_uses_dng_display_derivatives($row) ? 'dng' : null,
            };
        }
    }
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null || $format === null) {
        return null;
    }
    $file = admin_storage_statistics_inspector_open(
        $root, $relative, $external ? ADMIN_STORAGE_INSPECTOR_EXTERNAL_MEDIA_BYTES : ADMIN_STORAGE_INSPECTOR_PREVIEW_BYTES,
    );
    if ($file === null) {
        return null;
    }
    ['stream' => $stream, 'bytes' => $bytes] = $file;
    $magic = fread($stream, 12);
    $mime = is_string($magic) ? match ($format) {
        'webp' => str_starts_with($magic, 'RIFF') && substr($magic, 8, 4) === 'WEBP' ? 'image/webp' : null,
        'jpg' => str_starts_with($magic, "\xff\xd8\xff") ? 'image/jpeg' : null,
        'png' => str_starts_with($magic, "\x89PNG\r\n\x1a\n") ? 'image/png' : null,
        'dng' => str_starts_with($magic, "II\x2a\x00") || str_starts_with($magic, "MM\x00\x2a") ? 'application/octet-stream' : null,
        'gif' => str_starts_with($magic, 'GIF87a') || str_starts_with($magic, 'GIF89a') ? 'image/gif' : null,
        default => null,
    } : null;
    if ($mime === null || !rewind($stream)) {
        fclose($stream);
        return null;
    }
    return ['stream' => $stream, 'bytes' => $bytes, 'mime' => $mime];
}

/**
 * Open one exact regular file under a canonical root without following aliases.
 *
 * @param string $root Canonical authorized storage root.
 * @param string $relative Server-derived root-relative path with leading slash.
 * @param int $limit Maximum admitted stream size.
 * @return ?array{stream:resource,bytes:int} Open verified file and observed size.
 */
function admin_storage_statistics_inspector_open(string $root, string $relative, int $limit): ?array
{
    clearstatcache(true);
    $bytes = gallery_attachment_storage_file_size($root, $relative);
    if ($bytes === null || $bytes <= 0 || $bytes > $limit) {
        return null;
    }
    $candidate = $root . $relative;
    $before = @lstat($candidate);
    if (realpath($candidate) !== $candidate || $before === false || ($before['mode'] & 0170000) !== 0100000) {
        return null;
    }
    $stream = @fopen($candidate, 'rb');
    if ($stream === false) {
        return null;
    }
    $actual = fstat($stream);
    clearstatcache(true);
    if ($actual === false || ($actual['mode'] & 0170000) !== 0100000
        || $actual['dev'] !== $before['dev'] || $actual['ino'] !== $before['ino']
        || $actual['size'] !== $bytes || realpath($candidate) !== $candidate
    ) {
        fclose($stream);
        return null;
    }
    return ['stream' => $stream, 'bytes' => $bytes];
}

/**
 * Open the exact registered repository asset after an explicit inspector request.
 *
 * @param string $target Opaque inspector attachment identity.
 * @return ?array{stream:resource,bytes:int,mime:string} Confined and verified audio.
 */
function admin_storage_statistics_inspector_repository_audio(string $target): ?array
{
    if (!preg_match('/\Arepository:0:([a-f0-9]{32})\z/', $target, $matches)) {
        return null;
    }
    $asset = gallery_attachment_storage_model_inspector_music_repository($matches[1])[0] ?? null;
    if ($asset === null || !in_array($asset['mime'], ['audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/ogg', 'audio/wav', 'audio/flac'], true)) {
        return null;
    }
    $root = realpath(music_repository_directory(false));
    if ($root === false) {
        return null;
    }
    $file = admin_storage_statistics_inspector_open($root, '/' . $matches[1] . '.bin', ADMIN_STORAGE_INSPECTOR_EXTERNAL_MEDIA_BYTES);
    if ($file === null) {
        return null;
    }
    $digest = hash_init('sha256');
    $read = hash_update_stream($digest, $file['stream'], $file['bytes']);
    if ($read !== $file['bytes'] || $read !== (int) $asset['byte_size']
        || !hash_equals($asset['sha256'], hash_final($digest)) || !rewind($file['stream'])
    ) {
        fclose($file['stream']);
        return null;
    }
    return $file + ['mime' => $asset['mime']];
}

/**
 * Project one indexed original without exposing its absolute path.
 *
 * @param array{gallery_title:string,gallery_folder_path:string,relative_path:string,mime_type:?string,file_size:int|string|null,width:int|string|null,height:int|string|null} $row Source metadata.
 * @param bool $verify Whether to check current physical metadata.
 * @return array<string,string> Source details.
 */
function admin_storage_statistics_inspector_source_view(array $row, bool $verify): array
{
    $details = [
        'gallery' => $row['gallery_title'],
        'path' => $row['relative_path'],
        'format' => $row['mime_type'] ?? '—',
        'recorded' => (int) $row['file_size'] > 0 ? \Gallery\Core\format_bytes((int) $row['file_size']) : '—',
        'dimensions' => $row['width'] && $row['height'] ? $row['width'] . ' × ' . $row['height'] : '—',
    ];
    if ($verify) {
        clearstatcache(true);
        $root = gallery_pdf_documents_gallery_directory(admin_storage_statistics_gallery_shape($row));
        $relative = \Gallery\Core\normalize_relative_path($row['relative_path']);
        $size = $root === null ? null : gallery_attachment_storage_file_size($root, '/' . $relative);
        $exists = $size !== null;
        $details['file-status'] = $exists
            ? t('admin.upload.available', 'Available')
            : t('admin.configuration_audit.value_status.missing', 'Missing');
        $details['verified'] = $size === null ? '—' : \Gallery\Core\format_bytes($size);
    }
    return $details;
}

/**
 * Return admitted navigation targets for an indexed original.
 *
 * @param array{image_id:int|string,gallery_id:int|string,gallery_title:string} $row Indexed source identity.
 * @return list<array{name:string,context:string,id:string}> Gallery and related database navigation.
 */
function admin_storage_statistics_inspector_source_links(array $row): array
{
    return [
        ['name' => $row['gallery_title'] ?: '#' . $row['gallery_id'], 'context' => 'source-gallery', 'id' => (string) $row['gallery_id']],
        ['name' => t('admin.storage.inspector.data', 'Data'), 'context' => 'source-record', 'id' => (string) $row['image_id']],
    ];
}

/**
 * Identify original formats admitted for signature-checked inline viewing.
 *
 * @param ?string $mime Recorded original MIME type.
 * @return bool Whether the inspector has a safe raster representation.
 */
function admin_storage_statistics_inspector_inline_image(?string $mime): bool
{
    return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
}

/**
 * Prepare the indexed source detail and allowlisted navigation using one lookup.
 *
 * @param string $id Validated source image identity.
 * @param bool $verify Whether to check current physical metadata.
 * @return array{sourceDetail:array<string,string>,sourceLinks:list<array{name:string,context:string,id:string}>,galleryId:?int,sourcePreview:bool,masterCandidate:bool} Details and available navigation.
 */
function admin_storage_statistics_inspector_original(string $id, bool $verify = false): array
{
    $row = admin_storage_statistics_model_inspector_source($id);
    return [
        'sourceDetail' => $row === null ? [] : admin_storage_statistics_inspector_source_view($row, $verify),
        'sourceLinks' => $row === null ? [] : admin_storage_statistics_inspector_source_links($row),
        'galleryId' => $row === null ? null : (int) $row['gallery_id'],
        'sourcePreview' => $row !== null && admin_storage_statistics_inspector_inline_image($row['mime_type']),
        'masterCandidate' => $row !== null && image_uses_dng_display_derivatives($row),
    ];
}

/**
 * Verify one existing DNG display master without generating derivatives.
 *
 * @param string $id Validated indexed source identity.
 * @return array{sourceDetail:array<string,string>,masterDetail:bool,galleryId?:int} Observed metadata and owning gallery.
 */
function admin_storage_statistics_inspector_master(string $id): array
{
    $missing = ['sourceDetail' => [], 'masterDetail' => true];
    $row = admin_storage_statistics_model_inspector_source(
        $id, db_column_exists('images', 'thumbnail_derivative_version'),
        db_column_exists('images', 'thumbnail_source_identity_version'),
    );
    if ($row === null || !image_uses_dng_display_derivatives($row)) {
        return $missing;
    }
    $image = admin_storage_statistics_image_shape($row);
    $image['thumbnail_source_identity_version'] = (int) $row['thumbnail_source_identity_version'];
    if (!thumbnail_legacy_identity_owned($image)) {
        return $missing;
    }
    $gallery = admin_storage_statistics_gallery_shape($row);
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        return $missing;
    }
    clearstatcache(true);
    $relative = '/thumbs/' . dng_display_master_filename($image);
    $bytes = gallery_attachment_storage_file_size($root, $relative);
    return ['sourceDetail' => [
        'gallery' => $row['gallery_title'],
        'format' => 'WEBP',
        'path' => ltrim($relative, DIRECTORY_SEPARATOR),
        'file-status' => $bytes === null
            ? t('admin.configuration_audit.value_status.missing', 'Missing')
            : t('admin.upload.available', 'Available'),
        'verified' => $bytes === null ? '—' : \Gallery\Core\format_bytes($bytes),
    ], 'masterDetail' => true, 'galleryId' => (int) $row['gallery_id']];
}
