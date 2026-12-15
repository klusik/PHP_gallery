<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/gallery_pdf_documents.php
 * Module Type: Service Module
 * Purpose: Store independent original PDF documents inside physical galleries.
 * Responsibilities:
 *   - Validate gallery confinement, PDF bytes and document metadata
 *   - Serialize and atomically publish gallery-scoped attachment operations
 *   - Keep general PDF documents separate from SimBrief OFP manifests
 *   - Measure confined PDF/music originals for explicit Admin storage jobs
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 * Last Updated: 2026-10-12
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once __DIR__ . '/../runtime/storage_observer.php';

use function Gallery\Core\storage_observer_call;
use function Gallery\Core\storage_observer_add;
use RuntimeException;

require_once __DIR__ . '/gallery_pdf_settings.php';

/**
 * Measure indexed attachment originals without decoding or hashing payloads.
 *
 * Storage accounting is independent of visibility, download permission and
 * feature state. Each physical copy consumes bytes; a Smart playlist consumes
 * none. Central music references contribute no per-gallery bytes; retained
 * migration cleanup records still describe a local physical copy. Central
 * originals are counted once by the SQL repository aggregate. Invalid indexes
 * remain untouched and contribute a warning, while other
 * independent categories are still measured. Unindexed staging/backup files
 * and sidecar metadata are intentionally outside these original-media totals.
 *
 * @param array{id:int,folder_path:string} $gallery Registered physical gallery.
 * @param string|null $onlyKind Optional pdf, music or ofp import category;
 *     null measures all original categories for explicit reconciliation.
 * @return array{pdf_count:int,pdf_bytes:int,music_count:int,music_bytes:int,
 *     errors:int} Known confined originals and partial-accounting warnings.
 */
function gallery_attachment_storage_summary(
    array $gallery,
    ?string $onlyKind = null,
): array {
    $summary = [
        'pdf_count' => 0,
        'pdf_bytes' => 0,
        'music_count' => 0,
        'music_bytes' => 0,
        'errors' => 0,
    ];
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        $summary['errors']++;
        return $summary;
    }
    foreach (['pdf', 'music'] as $kind) {
        if ($onlyKind !== null && $onlyKind !== $kind)
            continue;
        try {
            $rawMusic = $kind === 'music'
                ? \Gallery\Models\gallery_music_model_read(
                    $root . '/.gallery-music',
                )
                : null;
            $entries = $kind === 'pdf'
                ? gallery_pdf_documents_read_index($root)
                : $rawMusic['tracks'];
        } catch (RuntimeException) {
            $summary['errors']++;
            continue;
        }
        if ($kind === 'music') {
            // Shared originals are counted once by the repository aggregate.
            // The crash journal still owns a local copy until verified unlink.
            $entries = array_merge(
                array_values(array_filter(
                    $rawMusic['tracks'],
                    static fn(array $track): bool => empty($track['asset_id']),
                )),
                array_map(
                    static fn(array $entry): array => [
                        'id' => $entry['track_id'],
                        'size' => $entry['size'],
                    ],
                    $rawMusic['legacy_cleanup'] ?? [],
                ),
            );
        }
        foreach ($entries as $entry) {
            storage_observer_add('counts.' . $kind . '_originals_checked');
            $relative = $kind === 'pdf'
                ? '/.gallery-pdf-documents/' . gallery_pdf_documents_storage_name($entry)
                : '/.gallery-music/' . $entry['id'] . '.bin';
            $bytes = gallery_attachment_storage_file_size($root, $relative);
            if ($bytes === null) {
                $summary['errors']++;
                continue;
            }
            if ($bytes !== $entry['size'])
                $summary['errors']++;
            $summary[$kind . '_count']++;
            $summary[$kind . '_bytes'] += $bytes;
        }
    }
    if ($onlyKind !== null && $onlyKind !== 'ofp')
        return $summary;
    $ofp = simbrief_ofp_local_pdf_path($gallery);
    if ($ofp !== null) {
        $bytes = gallery_attachment_storage_file_size(
            $root,
            '/' . basename($ofp),
        );
        if ($bytes === null) {
            $summary['errors']++;
        } else {
            $summary['pdf_count']++;
            $summary['pdf_bytes'] += $bytes;
        }
    } else {
        $registeredOfp = simbrief_ofp_gallery_manifest($gallery)['ofp_pdf_file'] ?? '';
        if ($registeredOfp !== ''
            || storage_observer_call('fs.file_exists', static fn(): bool => file_exists($root
                . '/simbrief-ofp.pdf'))
            || storage_observer_call('fs.is_link', static fn(): bool => is_link($root
                . '/simbrief-ofp.pdf'))) {
            $summary['errors']++;
        }
    }
    return $summary;
}

/**
 * Stat one expected original while refusing symlinks and escaped paths.
 * @param string $root Canonical confined physical gallery directory.
 * @param string $relative Fixed sidecar path built from a validated opaque ID.
 * @return int|null Actual bytes, including zero, or null for an unsafe/missing
 *     or unreadable original. This is accounting, not media integrity proof.
 */
function gallery_attachment_storage_file_size(
    string $root,
    string $relative,
): ?int {
    $candidate = $root . $relative;
    $resolved = storage_observer_call('fs.realpath', static fn(): string|false => realpath(
        $candidate,
    ));
    if (
        $resolved === false
        || storage_observer_call('fs.is_link', static fn(): bool => is_link(
            $candidate,
        ))
        || storage_observer_call('fs.is_link', static fn(): bool => is_link(dirname(
            $candidate,
        )))
        || !storage_observer_call('fs.is_file', static fn(): bool => is_file(
            $resolved,
        ))
        || !\Gallery\Core\path_inside($root, $resolved)
    ) {
        return null;
    }
    $bytes = storage_observer_call(
        'fs.filesize',
        static fn(): int|false => @filesize($resolved),
    );
    return $bytes === false ? null : max(0, $bytes);
}

/** Report a conclusive refusal before an original PDF or its index is modified. */
final class GalleryPdfSourceException extends RuntimeException
{
}

/**
 * Derive a stable document ID from one actor-bound browser upload key.
 * @param int $actorId The freshly authenticated administrator.
 * @param int $galleryId The authorized physical destination.
 * @param string $key Validated random 64-character hexadecimal upload key.
 * @return string Stable 32-character ID in the ordinary PDF index.
 */
function gallery_pdf_documents_upload_id(int $actorId, int $galleryId, string $key): string
{
    return substr(hash('sha256', "browser-pdf:$actorId:$galleryId:$key"), 0, 32);
}

/**
 * Bound a document's display title in the existing attachment index.
 * Type: int. Units: UTF-8 bytes. Scope: manual and legacy OFP titles.
 * Consumers: attachment creation and metadata updates.
 * Rationale: 240 bytes preserves the established title limit.
 */
const GALLERY_PDF_DOCUMENT_TITLE_MAX_BYTES = 240;

/** Resolve an index entry's current physical PDF basename.
 * @param array{id:string,storage_filename?:string} $entry Trusted document identity and optional named storage.
 * @return string Named PDF basename, or the historical opaque-id basename for an older record.
 * @throws RuntimeException When a named-storage value cannot safely identify a direct PDF.
 */
function gallery_pdf_documents_storage_name(array $entry): string
{
    if (isset($entry['storage_filename'])) {
        if (!gallery_pdf_filename_valid($entry['storage_filename']))
            throw new RuntimeException('PDF document filename is unsafe.');
        return $entry['storage_filename'];
    }
    // Older indexes used opaque disk names. Retain their existing bytes until
    // an explicit rename safely moves them and commits a named-storage entry.
    return $entry['id'] . '.pdf';
}

/** Permissions for the shared PDF/OFP source-mutation lock.
 * Type: int. Units: POSIX permission bits.
 * Scope: one persistent gallery attachment lock file, created or opened by
 *   source mutation and reconciliation paths.
 * Consumers: gallery_pdf_documents_usage_source_lock,
 *   gallery_attachment_usage_acquire_root_lock.
 * Rationale: keep the coordination inode private to the application account.
 * Value: 0600.
 */
const GALLERY_PDF_DOCUMENTS_USAGE_LOCK_MODE = 0600;

/**
 * Resolve a physical gallery directory without following a gallery symlink.
 *
 * @param array{id:int,folder_path:string} $gallery Persisted physical owner.
 * @return ?string Confined absolute directory, or null if the gallery is unsafe.
 */
function gallery_pdf_documents_gallery_directory(array $gallery): ?string
{
    if (
        (int) ($gallery['id'] ?? 0) < 1
        || !function_exists(__NAMESPACE__ . '\\gallery_abs_path')
        || !function_exists(__NAMESPACE__ . '\\galleries_root')
        || !function_exists('Gallery\\Core\\path_inside')
    ) {
        return null;
    }
    $relative = trim((string) ($gallery['folder_path'] ?? ''));
    if ($relative === '' || str_contains($relative, "\0")) {
        return null;
    }
    $candidate = gallery_abs_path($relative);
    $resolved = storage_observer_call('fs.realpath', static fn(): string|false => realpath(
        $candidate,
    ));
    $base = storage_observer_call('fs.realpath', static fn(): string|false => realpath(
        galleries_root(),
    ));
    if (
        $resolved === false
        || $base === false
        || storage_observer_call('fs.is_link', static fn(): bool => is_link(
            $candidate,
        ))
        || !\Gallery\Core\path_inside($base, $resolved)
    ) {
        return null;
    }
    return $resolved;
}

/**
 * Validate bounded samples and stream the digest of a local PDF.
 *
 * @param string $source Local source file selected by an authenticated caller.
 * @param int $maxBytes General PDF ceiling by default; legacy consumers pass their own ceiling.
 * @return array{size:int,sha256:string} Validated source size and exact-byte digest.
 * @throws GalleryPdfSourceException When the source is not a bounded, complete PDF.
 */
function gallery_pdf_documents_validate_pdf_source(
    string $source,
    int $maxBytes = GALLERY_PDF_DOCUMENT_MAX_BYTES,
): array {
    if (!is_file($source) || is_link($source)) {
        throw new GalleryPdfSourceException('Select a readable PDF file.');
    }
    $size = @filesize($source);
    if (
        $size === false
        || $size < GALLERY_PDF_DOCUMENT_MIN_BYTES
        || $size > $maxBytes
    ) {
        throw new GalleryPdfSourceException(
            'The PDF is outside the allowed size range.',
        );
    }
    $handle = @fopen($source, 'rb');
    if ($handle === false) {
        throw new GalleryPdfSourceException('The uploaded PDF cannot be read.');
    }
    try {
        $header = fread($handle, GALLERY_PDF_DOCUMENT_PROBE_BYTES);
        if (fseek($handle, max(0, $size - GALLERY_PDF_DOCUMENT_PROBE_BYTES), SEEK_SET) !== 0) {
            throw new GalleryPdfSourceException('The uploaded PDF is incomplete.');
        }
        $tail = stream_get_contents($handle, GALLERY_PDF_DOCUMENT_PROBE_BYTES);
    } finally {
        fclose($handle);
    }
    if (!is_string($header) || !str_starts_with($header, '%PDF-')
        || !is_string($tail) || !str_contains($tail, '%%EOF')
    ) {
        throw new GalleryPdfSourceException('The file is not a valid PDF document.');
    }
    $mime = function_exists('finfo_open')
        ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($header)
        : null;
    if ($mime !== null && !in_array($mime, ['application/pdf', 'application/x-pdf'], true)) {
        throw new GalleryPdfSourceException('The file is not a valid PDF document.');
    }
    $digest = hash_file('sha256', $source);
    if (!is_string($digest)) {
        throw new GalleryPdfSourceException('The PDF digest could not be calculated.');
    }
    return ['size' => $size, 'sha256' => $digest];
}

/**
 * Read document metadata and reserved legacy-OFP visibility from the trusted index.
 *
 * @param string $root Existing confined gallery directory.
 * @return array{documents:array<string,array{id:string,size:int,sha256:string,filename:string,title:string,provenance:string,created_at:string,updated_at:string,hidden:bool,storage_filename?:string}>,ofp_hidden:bool} Valid manual records and the legacy OFP visibility value.
 * @throws RuntimeException When the index or storage directory is unsafe.
 */
function gallery_pdf_documents_read_index_state(string $root): array
{
    $directory = $root . DIRECTORY_SEPARATOR . '.gallery-pdf-documents';
    if (storage_observer_call('fs.is_link', static fn(): bool => is_link(
        $directory,
    ))) {
        throw new RuntimeException('PDF document storage is unsafe.');
    }
    if (!storage_observer_call('fs.is_dir', static fn(): bool => is_dir(
        $directory,
    ))) {
        return ['documents' => [], 'ofp_hidden' => false];
    }
    $indexPath = $directory . DIRECTORY_SEPARATOR . 'index.json';
    if (storage_observer_call('fs.is_link', static fn(): bool => is_link(
        $indexPath,
    ))) {
        throw new RuntimeException('PDF document index is unsafe.');
    }
    if (!storage_observer_call('fs.is_file', static fn(): bool => is_file(
        $indexPath,
    ))) {
        return ['documents' => [], 'ofp_hidden' => false];
    }
    if (
        (int) storage_observer_call(
            'fs.filesize',
            static fn(): int|false => @filesize($indexPath),
        ) > 262144
    ) {
        throw new RuntimeException(
            'PDF document index exceeds its storage limit.',
        );
    }
    $decoded = json_decode(
        (string) storage_observer_call(
            'fs.read.pdf_index',
            static fn(): string|false => @file_get_contents($indexPath),
        ),
        true,
    );
    if (
        !is_array($decoded)
        || ($decoded['format'] ?? '') !== 'php_gallery_pdf_documents_v1'
        || !is_array($decoded['documents'] ?? null)
        || (
            array_key_exists('ofp_hidden', $decoded)
            && !is_bool($decoded['ofp_hidden'])
        )
    ) {
        throw new RuntimeException(
            'PDF document index is invalid and was preserved.',
        );
    }
    $documents = [];
    foreach ($decoded['documents'] as $id => $entry) {
        if (
            !is_string($id)
            || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1
            || !is_array($entry)
            || ($entry['id'] ?? null) !== $id
            || !is_int($entry['size'] ?? null)
            || !is_string($entry['sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
            || !is_string($entry['filename'] ?? null)
            || !is_string($entry['title'] ?? null)
            || !is_string($entry['provenance'] ?? null)
            || !is_string($entry['created_at'] ?? null)
            || !is_string($entry['updated_at'] ?? null)
            || (isset($entry['storage_filename'])
                && (!is_string($entry['storage_filename'])
                    || !gallery_pdf_filename_valid($entry['storage_filename'])))
            || (
                array_key_exists('hidden', $entry)
                && !is_bool($entry['hidden'])
            )
        ) {
            throw new RuntimeException(
                'PDF document index contains an invalid record and was preserved.',
            );
        }
        $entry['hidden'] = $entry['hidden'] ?? false;
        $documents[$id] = $entry;
    }
    return [
        'documents' => $documents,
        'ofp_hidden' => (bool) ($decoded['ofp_hidden'] ?? false),
    ];
}

/**
 * Read only manual PDF records from the gallery attachment index.
 * @param string $root Existing confined gallery directory.
 * @return array<string,array{id:string,size:int,sha256:string,filename:string,title:string,provenance:string,created_at:string,updated_at:string,hidden:bool,storage_filename?:string}> Valid records keyed by opaque id.
 * @throws RuntimeException When the index or storage directory is unsafe.
 */
function gallery_pdf_documents_read_index(string $root): array
{
    return gallery_pdf_documents_read_index_state($root)['documents'];
}

/** Mark PDF usage dirty before a source mutation when its schema is available.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery.
 * @param string $operation Stable source-mutation identifier for diagnostics.
 * @return string|null Dirty generation token, or null for confirmed legacy schema.
 * @throws RuntimeException When schema readiness or dirty marking cannot be verified.
 */
function gallery_pdf_documents_usage_begin(
    array $gallery,
    string $operation,
): ?string {
    if (
        !function_exists(
            'Gallery\\Services\\presentation_gallery_attachment_usage_schema_status',
        )
        || !function_exists(
            'Gallery\\Services\\presentation_schema_assert_known',
        )
    ) {
        throw new RuntimeException(
            'PDF attachment usage schema readiness is unavailable.',
        );
    }
    $status = \Gallery\Services\presentation_gallery_attachment_usage_schema_status();
    \Gallery\Services\presentation_schema_assert_known($status, $operation);
    if (($status['state'] ?? '') === 'missing') {
        return null;
    }
    if (($status['state'] ?? '') !== 'available') {
        throw new RuntimeException(
            'PDF attachment usage schema readiness is unavailable.',
        );
    }
    if (!function_exists('Gallery\\Models\\gallery_model_attachment_usage_mark_dirty')) {
        throw new RuntimeException(
            'PDF attachment usage storage is unavailable.',
        );
    }
    return \Gallery\Models\gallery_model_attachment_usage_mark_dirty(
        (int) $gallery['id'],
        'pdf',
    );
}

/** Acquire the shared OFP/PDF source lock before a manual PDF's sidecar lock.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery.
 * @return resource Exclusive root lock shared by PDF and OFP source mutations.
 * @throws RuntimeException When the gallery lock is unsafe or unavailable.
 */
function gallery_pdf_documents_usage_source_lock(array $gallery): mixed
{
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        throw new RuntimeException(
            'PDF attachment storage is unavailable or unsafe.',
        );
    }
    $path = $root . DIRECTORY_SEPARATOR . '.simbrief-ofp-upload.lock';
    if (is_link($path)) {
        throw new RuntimeException('PDF attachment storage is unsafe.');
    }
    $lock = @fopen($path, 'c');
    if ($lock === false) {
        throw new RuntimeException('PDF attachment storage cannot be locked.');
    }
    @chmod($path, GALLERY_PDF_DOCUMENTS_USAGE_LOCK_MODE);
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException('PDF attachment storage is busy.');
    }
    return $lock;
}

/** Publish current PDF sidecar state using the token from before its mutation.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery.
 * @param string|null $revision Dirty generation token, or null for legacy schema.
 * @param array<string,array{id:string,sha256:string,hidden:bool,storage_filename?:string}> $documents Trusted current manual PDF rows keyed by opaque ID.
 * @param bool $ofpHidden Whether the legacy OFP PDF is hidden from visitors.
 * @param array{ofp_pdf_file?:string,ofp_pdf_sha256?:string}|null $ofpManifest Current or just-committed OFP manifest, or null to read it from its trusted owner.
 * @return void Leaves usage dirty when digest state is incomplete or publication loses its CAS token.
 */
function gallery_pdf_documents_usage_publish(
    array $gallery,
    ?string $revision,
    array $documents,
    bool $ofpHidden,
    ?array $ofpManifest = null,
): void {
    if ($revision === null) {
        return;
    }
    if (!function_exists('Gallery\\Models\\gallery_model_attachment_usage_replace')) {
        error_log('PDF attachment usage projection publication was unavailable.');
        return;
    }
    $items = [];
    foreach ($documents as $id => $document) {
        $digest = $document['sha256'] ?? null;
        if (!is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            error_log('PDF attachment usage projection remained dirty after an invalid digest.');
            return;
        }
        $items[] = [
            'source_id' => 'document:' . $id,
            'sha256' => $digest,
            'asset_id' => null,
            'album_id' => null,
            'hidden' => (bool) ($document['hidden'] ?? false),
        ];
    }
    if ($ofpManifest === null) {
        if (!function_exists(
            'Gallery\\Services\\simbrief_ofp_gallery_manifest',
        )) {
            error_log('PDF attachment usage projection remained dirty because the OFP owner was unavailable.');
            return;
        }
        try {
            $ofpManifest = \Gallery\Services\simbrief_ofp_gallery_manifest(
                $gallery,
            );
        } catch (\Throwable) {
            error_log('PDF attachment usage projection remained dirty because the OFP manifest could not be read.');
            return;
        }
    }
    if (is_string($ofpManifest['ofp_pdf_file'] ?? null) && gallery_pdf_filename_valid($ofpManifest['ofp_pdf_file'])) {
        $digest = $ofpManifest['ofp_pdf_sha256'] ?? null;
        if (!is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            error_log('PDF attachment usage projection remained dirty pending the legacy OFP digest.');
            return;
        }
        $items[] = [
            'source_id' => 'ofp',
            'sha256' => $digest,
            'asset_id' => null,
            'album_id' => null,
            'hidden' => $ofpHidden,
        ];
    }
    try {
        if (!\Gallery\Models\gallery_model_attachment_usage_replace(
            (int) $gallery['id'],
            'pdf',
            $items,
            $revision,
        )) {
            error_log('PDF attachment usage projection publication was superseded.');
        } else {
            gallery_visit_content_update([(int) $gallery['id']]);
        }
    } catch (\Throwable) {
        error_log('PDF attachment usage projection publication failed safely.');
    }
}

/**
 * List valid general PDF document metadata for one physical gallery.
 *
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery row.
 * @return list<array{id:string,size:int,sha256:string,filename:string,title:string,provenance:string,created_at:string,updated_at:string,hidden:bool,storage_filename?:string}> Ordered document metadata; an unsafe or missing gallery has no entries.
 */
function gallery_pdf_documents_list(array $gallery): array
{
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        return [];
    }
    $documents = gallery_pdf_documents_read_index($root);
    $result = [];
    foreach ($documents as $id => $metadata) {
        $path =
            $root
            . DIRECTORY_SEPARATOR
            . '.gallery-pdf-documents'
            . DIRECTORY_SEPARATOR
            . gallery_pdf_documents_storage_name($metadata);
        if (
            is_link($path)
            || !is_file($path)
            || (int) @filesize($path) !== $metadata['size']
            || !hash_equals(
                $metadata['sha256'],
                (string) @hash_file('sha256', $path),
            )
        ) {
            continue;
        }
        $result[] = $metadata;
    }
    return $result;
}

/**
 * Attach a new original PDF or replace one after explicit confirmation.
 *
 * @param array{id:int,folder_path:string} $gallery Persisted physical owner.
 * @param string $source Local validated upload temporary file.
 * @param string $filename Original user-facing filename; stored as metadata only.
 * @param string $title User-facing document title.
 * @param string $provenance Short origin label describing how the PDF was obtained.
 * @param ?string $replaceId Existing opaque document id to replace, or null to add.
 * @param bool $confirmed Whether the caller received explicit replacement confirmation.
 * @param ?string $uploadId Server-derived attachment identity for one replayable addition.
 * @param ?string $expectedSha256 Frozen source digest for an assembled browser original.
 * @return array{id:string,size:int,sha256:string,filename:string,title:string,provenance:string,created_at:string,updated_at:string,hidden:bool,storage_filename?:string} Saved document metadata.
 * @throws RuntimeException When validation, confirmation, locking or atomic publication fails.
 */
function gallery_pdf_documents_attach(
    array $gallery,
    string $source,
    string $filename,
    string $title,
    string $provenance,
    ?string $replaceId = null,
    bool $confirmed = false,
    ?string $uploadId = null,
    ?string $expectedSha256 = null,
): array {
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        throw new RuntimeException(
            'The selected gallery folder is unavailable.',
        );
    }
    $validated = gallery_pdf_documents_validate_pdf_source($source);
    if ($expectedSha256 !== null && !hash_equals($expectedSha256, $validated['sha256'])) {
        throw new GalleryPdfSourceException('The PDF source failed integrity validation.');
    }
    $filename = basename(str_replace('\\', '/', trim($filename)));
    $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?? '';
    $filename = trim(substr($filename, 0, 240));
    $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $title) ?? '');
    $provenance = trim(
        preg_replace('/[\x00-\x1F\x7F]/u', '', $provenance) ?? '',
    );
    if (
        $filename === ''
        || $title === ''
        || strlen($title) > GALLERY_PDF_DOCUMENT_TITLE_MAX_BYTES
        || $provenance === ''
        || strlen($provenance) > 80
    ) {
        throw new GalleryPdfSourceException(
            'Provide a filename, a title and a short document origin.',
        );
    }
    if ($uploadId !== null && (
        $replaceId !== null || preg_match('/^[a-f0-9]{32}$/D', $uploadId) !== 1
    )) {
        throw new GalleryPdfSourceException('The PDF upload identity is invalid.');
    }
    if (
        $replaceId !== null
        && preg_match('/^[a-f0-9]{32}$/D', $replaceId) !== 1
    ) {
        throw new RuntimeException('The selected PDF document id is invalid.');
    }
    $directory = $root . DIRECTORY_SEPARATOR . '.gallery-pdf-documents';
    if (
        is_link($directory)
        || (
            !is_dir($directory)
            && !@mkdir($directory, 0700)
        )
    ) {
        throw new RuntimeException(
            'PDF document storage is unavailable or unsafe.',
        );
    }
    $usageLock = gallery_pdf_documents_usage_source_lock($gallery);
    $lockPath = $directory . DIRECTORY_SEPARATOR . '.lock';
    if (is_link($lockPath)) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage is unsafe.');
    }
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage cannot be locked.');
    }
    @chmod($lockPath, 0600);
    $stagePdf = '';
    $stageIndex = '';
    $backupPdf = '';
    $backupIndex = '';
    $restoreTarget = '';
    $committed = false;
    $usageRevision = null;
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('PDF document storage is busy.');
        }
        $indexState = gallery_pdf_documents_read_index_state($root);
        $documents = $indexState['documents'];
        if ($replaceId !== null && !isset($documents[$replaceId])) {
            throw new RuntimeException(
                'The PDF document no longer exists. Reload the gallery editor.',
            );
        }
        if ($replaceId !== null && !$confirmed) {
            throw new RuntimeException(
                'Replacing an existing PDF requires explicit confirmation.',
            );
        }
        if ($uploadId !== null) {
            $id = $uploadId;
            $existing = $documents[$id] ?? null;
            if ($existing !== null) {
                $original = gallery_pdf_documents_read($gallery, $id);
                if ($original !== null
                    && $existing['size'] === $validated['size']
                    && hash_equals($existing['sha256'], $validated['sha256'])
                    && $existing['filename'] === $filename
                    && $existing['title'] === $title
                    && $existing['provenance'] === $provenance
                ) {
                    return $existing;
                }
                throw new RuntimeException('The existing PDF upload could not be verified.');
            }
            // A stopped process may have installed the exact original before its
            // index. Reuse its identity, but never overwrite unrelated bytes.
            $installed = $directory . DIRECTORY_SEPARATOR . $id . '.pdf';
            if (is_link($installed) || (file_exists($installed)
                && (!is_file($installed)
                    || (int) @filesize($installed) !== $validated['size']
                    || !hash_equals($validated['sha256'], (string) @hash_file('sha256', $installed))
                )
            )) {
                throw new RuntimeException('The existing PDF upload could not be verified.');
            }
        } elseif ($replaceId === null) {
            $id = bin2hex(random_bytes(16));
            while (
                isset($documents[$id])
                || file_exists($directory . DIRECTORY_SEPARATOR . $id . '.pdf')
            ) {
                $id = bin2hex(random_bytes(16));
            }
        } else {
            $id = $replaceId;
        }
        $now = gmdate('Y-m-d\\TH:i:s\\Z');
        $old = $documents[$id] ?? null;
        $entry = [
            'id' => $id,
            'size' => $validated['size'],
            'sha256' => $validated['sha256'],
            'filename' => $filename,
            'title' => $title,
            'provenance' => $provenance,
            'hidden' => is_array($old)
                ? (bool) ($old['hidden'] ?? false)
                : false,
            'created_at' => is_array($old) ? $old['created_at'] : $now,
            'updated_at' => $now,
        ];
        if (is_array($old) && isset($old['storage_filename'])) {
            // Confirmed replacement preserves a previously chosen disk name.
            $entry['storage_filename'] = gallery_pdf_documents_storage_name($old);
            $entry['filename'] = $entry['storage_filename'];
            $entry['title'] = $entry['storage_filename'];
        }
        $documents[$id] = $entry;
        $json = json_encode(
            [
                'format' => 'php_gallery_pdf_documents_v1',
                'documents' => $documents,
                'ofp_hidden' => $indexState['ofp_hidden'],
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($json) || strlen($json) > 262144) {
            throw new RuntimeException(
                'PDF document index cannot be stored safely.',
            );
        }
        $suffix = bin2hex(random_bytes(12));
        $targetPdf = $directory . DIRECTORY_SEPARATOR . gallery_pdf_documents_storage_name($entry);
        $indexPath = $directory . DIRECTORY_SEPARATOR . 'index.json';
        if (is_link($targetPdf) || is_link($indexPath)) {
            throw new RuntimeException('PDF document storage is unsafe.');
        }
        $stagePdf =
            $directory . DIRECTORY_SEPARATOR . '.' . $suffix . '.pdf.tmp';
        $stageIndex =
            $directory . DIRECTORY_SEPARATOR . '.' . $suffix . '.index.tmp';
        if (
            !gallery_pdf_documents_copy_source(
                $source,
                $stagePdf,
                $validated['size'],
            )
            || !hash_equals(
                $validated['sha256'],
                (string) @hash_file('sha256', $stagePdf),
            )
            || @file_put_contents($stageIndex, $json . "\n", LOCK_EX)
                !== (strlen($json) + 1)
        ) {
            throw new RuntimeException(
                'The PDF document could not be staged completely.',
            );
        }
        $usageRevision = gallery_pdf_documents_usage_begin(
            $gallery,
            'gallery_pdf_documents_attach',
        );
        @chmod($stageIndex, 0600);
        if (is_file($targetPdf)) {
            $backupPdf =
                $directory . DIRECTORY_SEPARATOR . '.' . $suffix . '.pdf.bak';
            if (!@rename($targetPdf, $backupPdf)) {
                throw new RuntimeException(
                    'The existing PDF could not be protected for replacement.',
                );
            }
            $restoreTarget = $targetPdf;
        }
        if (is_file($indexPath)) {
            $backupIndex =
                $directory . DIRECTORY_SEPARATOR . '.' . $suffix . '.index.bak';
            if (!@copy($indexPath, $backupIndex)) {
                if ($backupPdf !== '')
                    @rename($backupPdf, $targetPdf);
                $backupPdf = '';
                throw new RuntimeException(
                    'The existing PDF index could not be backed up.',
                );
            }
            @chmod($backupIndex, 0600);
        }
        if (!@rename($stagePdf, $targetPdf)) {
            throw new RuntimeException(
                'The PDF document could not be installed.',
            );
        }
        $stagePdf = '';
        if (!@rename($stageIndex, $indexPath)) {
            @unlink($targetPdf);
            if ($backupPdf !== '')
                @rename($backupPdf, $targetPdf);
            if ($backupIndex !== '')
                @unlink($backupIndex);
            $backupPdf = '';
            $backupIndex = '';
            throw new RuntimeException(
                'The PDF index could not be installed; the prior document was restored.',
            );
        }
        $stageIndex = '';
        foreach ([$backupPdf, $backupIndex] as $backup) {
            if ($backup !== '')
                @unlink($backup);
        }
        $backupPdf = '';
        $backupIndex = '';
        $committed = true;
        gallery_attachment_storage_record(
            (int) $gallery['id'],
            'pdf',
            $documents,
        );
        gallery_pdf_documents_usage_publish(
            $gallery,
            $usageRevision,
            $documents,
            $indexState['ofp_hidden'],
        );
        return $entry;
    } finally {
        if (!$committed && $backupPdf !== '' && $restoreTarget !== '') {
            if (is_file($restoreTarget))
                @unlink($restoreTarget);
            @rename($backupPdf, $restoreTarget);
            $backupPdf = '';
        }
        foreach ([
            $stagePdf,
            $stageIndex,
            $backupPdf,
            $backupIndex,
        ] as $temporary) {
            if ($temporary !== '' && is_file($temporary))
                @unlink($temporary);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
    }
}

/**
 * Copy a source PDF into a private exclusive staging file with a byte ceiling.
 *
 * @param string $source Validated local source path.
 * @param string $destination New staging path that must not already exist.
 * @param int $expectedSize Expected source byte count from validation.
 * @return bool True when the exact expected number of bytes was copied.
 */
function gallery_pdf_documents_copy_source(
    string $source,
    string $destination,
    int $expectedSize,
): bool {
    $input = @fopen($source, 'rb');
    $output = @fopen($destination, 'xb');
    if ($input === false || $output === false) {
        if (is_resource($input))
            fclose($input);
        if (is_resource($output))
            fclose($output);
        return false;
    }
    @chmod($destination, 0600);
    $copied = 0;
    try {
        while (!feof($input)) {
            $chunk = fread($input, 65536);
            if (!is_string($chunk) || ($chunk === '' && !feof($input)))
                return false;
            $copied += strlen($chunk);
            if (
                $copied > $expectedSize
                || fwrite($output, $chunk) !== strlen($chunk)
            )
                return false;
        }
        return fflush($output) && $copied === $expectedSize;
    } finally {
        fclose($input);
        fclose($output);
    }
}

/**
 * Resolve one verified original PDF by its opaque gallery-scoped document id.
 *
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery row.
 * @param string $id Opaque 32-character lowercase hexadecimal document id.
 * @return ?array{path:string,metadata:array{id:string,size:int,sha256:string,filename:string,title:string,provenance:string,created_at:string,updated_at:string,hidden:bool,storage_filename?:string}} Confined original path and trusted metadata, or null when unavailable.
 */
function gallery_pdf_documents_read(array $gallery, string $id): ?array
{
    if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
        return null;
    }
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null) {
        return null;
    }
    $documents = gallery_pdf_documents_read_index($root);
    $metadata = $documents[$id] ?? null;
    if (!is_array($metadata)) {
        return null;
    }
    $directory = $root . DIRECTORY_SEPARATOR . '.gallery-pdf-documents';
    $path = $directory . DIRECTORY_SEPARATOR . gallery_pdf_documents_storage_name($metadata);
    $resolvedDirectory = realpath($directory);
    $resolved = realpath($path);
    if (
        $resolvedDirectory === false
        || $resolved === false
        || is_link($directory)
        || is_link($path)
        || !\Gallery\Core\path_inside($root, $resolvedDirectory)
        || !\Gallery\Core\path_inside($resolvedDirectory, $resolved)
        || !is_file($resolved)
        || (int) @filesize($resolved) !== $metadata['size']
        || !hash_equals(
            $metadata['sha256'],
            (string) @hash_file('sha256', $resolved),
        )
    ) {
        return null;
    }
    return ['path' => $resolved, 'metadata' => $metadata];
}

/**
 * Change whether one indexed manual PDF is visible to gallery visitors.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery row.
 * @param string $id Opaque document id selected from the gallery's trusted index.
 * @param bool $hidden Whether public and shared visitors must be denied the PDF.
 * @return bool True when the stored visibility changed; false when the document is absent.
 * @throws RuntimeException When the storage cannot be safely locked or atomically updated.
 */
function gallery_pdf_documents_set_hidden(
    array $gallery,
    string $id,
    bool $hidden,
): bool {
    return gallery_pdf_documents_update_metadata($gallery, $id, $hidden);
}

/**
 * Change a PDF's disk filename and index, or only its visibility, under one lock.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery.
 * @param string $id Opaque manual document id, or ofp for the legacy attachment.
 * @param bool|null $hidden New visibility, or null to preserve its current value.
 * @param string|null $title Requested disk/display filename, or null to preserve it.
 * @param string|null $expectedTitle Previously displayed title, or null for visibility-only callers.
 * @return bool True after persistence; false when the document is absent.
 * @throws RuntimeException When storage, title or the prior title cannot be verified.
 */
function gallery_pdf_documents_update_metadata(
    array $gallery, string $id, ?bool $hidden = null,
    ?string $title = null, ?string $expectedTitle = null,
): bool {
    if ($title !== null) {
        $title = gallery_pdf_filename_for_title($title);
        if ($id === 'ofp') return simbrief_ofp_rename_pdf($gallery, $title, $expectedTitle);
    }
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null || ($id !== 'ofp' && preg_match('/^[a-f0-9]{32}$/D', $id) !== 1))
        return false;
    if ($id === 'ofp' && simbrief_ofp_local_pdf_path($gallery) === null)
        return false;
    $directory = $root . DIRECTORY_SEPARATOR . '.gallery-pdf-documents';
    $usageLock = gallery_pdf_documents_usage_source_lock($gallery);
    if ($id === 'ofp' && !is_link($directory) && !is_dir($directory)) {
        if (!@mkdir($directory, 0700)) {
            flock($usageLock, LOCK_UN);
            fclose($usageLock);
            throw new RuntimeException('PDF document storage is unavailable.');
        }
    }
    if (is_link($directory) || !is_dir($directory)) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        return false;
    }
    $lockPath = $directory . DIRECTORY_SEPARATOR . '.lock';
    if (is_link($lockPath)) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage is unsafe.');
    }
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage cannot be locked.');
    }
    $stage = '';
    $renamedFrom = '';
    $renamedTo = '';
    $moved = false;
    $committed = false;
    $usageRevision = null;
    try {
        if (!flock($lock, LOCK_EX))
            throw new RuntimeException('PDF document storage is busy.');
        $indexState = gallery_pdf_documents_read_index_state($root);
        $documents = $indexState['documents'];
        if ($id !== 'ofp' && !isset($documents[$id]))
            return false;
        $currentTitle = $id === 'ofp'
            ? gallery_pdf_documents_ofp_title($gallery)
            : $documents[$id]['title'];
        if ($expectedTitle !== null && $expectedTitle !== $currentTitle) {
            throw new RuntimeException('The document title changed. Reload the document list.');
        }
        if ($id === 'ofp') {
            if ($hidden !== null) $indexState['ofp_hidden'] = $hidden;
        } else {
            if ($hidden !== null) $documents[$id]['hidden'] = $hidden;
            if ($title !== null) {
                $original = gallery_pdf_documents_read($gallery, $id);
                if ($original === null)
                    throw new RuntimeException('The original PDF could not be verified.');
                $renamedFrom = $original['path'];
                $renamedTo = $directory . DIRECTORY_SEPARATOR . $title;
                if ($renamedFrom !== $renamedTo
                    && (file_exists($renamedTo) || is_link($renamedTo))) {
                    throw new RuntimeException('A PDF with that filename already exists.');
                }
                $documents[$id]['title'] = $title;
                $documents[$id]['filename'] = $title;
                $documents[$id]['storage_filename'] = $title;
            }
            $documents[$id]['updated_at'] = gmdate('Y-m-d\\TH:i:s\\Z');
        }
        $json = json_encode(
            [
                'format' => 'php_gallery_pdf_documents_v1',
                'documents' => $documents,
                'ofp_hidden' => $indexState['ofp_hidden'],
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($json) || strlen($json) > 262144)
            throw new RuntimeException(
                'PDF document index cannot be stored safely.',
            );
        $indexPath = $directory . DIRECTORY_SEPARATOR . 'index.json';
        if (is_link($indexPath))
            throw new RuntimeException('PDF document index is unsafe.');
        $stage =
            $directory
            . DIRECTORY_SEPARATOR
            . '.'
            . bin2hex(random_bytes(12))
            . '.index.tmp';
        if (
            @file_put_contents($stage, $json . "\n", LOCK_EX)
            !== (strlen($json) + 1)
        )
            throw new RuntimeException(
                'Updated PDF visibility could not be staged.',
            );
        $usageRevision = gallery_pdf_documents_usage_begin(
            $gallery,
            'gallery_pdf_documents_visibility',
        );
        @chmod($stage, 0600);
        if ($renamedFrom !== '' && $renamedFrom !== $renamedTo) {
            if (!@rename($renamedFrom, $renamedTo))
                throw new RuntimeException('The PDF file could not be renamed.');
            $moved = true;
        }
        if (!@rename($stage, $indexPath))
            throw new RuntimeException(
                'Updated PDF visibility could not be installed.',
            );
        $stage = '';
        $committed = true;
        gallery_pdf_documents_usage_publish(
            $gallery,
            $usageRevision,
            $documents,
            $indexState['ofp_hidden'],
        );
        return true;
    } finally {
        if ($moved && !$committed && $renamedFrom !== '' && $renamedFrom !== $renamedTo
            && !file_exists($renamedFrom) && is_file($renamedTo)) {
            // A failed index commit retains the original mapping and restores
            // its file. Never unlink a PDF when rollback cannot be confirmed.
            @rename($renamedTo, $renamedFrom);
        }
        if ($stage !== '' && is_file($stage))
            @unlink($stage);
        flock($lock, LOCK_UN);
        fclose($lock);
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
    }
}

/**
 * Read the legacy OFP's actual disk filename for display and editing.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery.
 * @return string Actual PDF basename, or SimBrief OFP when no valid source exists.
 */
function gallery_pdf_documents_ofp_title(array $gallery): string
{
    $path = simbrief_ofp_local_pdf_path($gallery);
    return $path === null ? 'SimBrief OFP' : basename($path);
}

/**
 * Read the persisted hidden state for a manual PDF or the legacy SimBrief OFP.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery row.
 * @param string $id Opaque manual document id or the reserved legacy id `ofp`.
 * @return bool Whether the document is hidden; old or missing metadata defaults to visible.
 */
function gallery_pdf_documents_hidden(array $gallery, string $id): bool
{
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null)
        return false;
    try {
        $state = gallery_pdf_documents_read_index_state($root);
    } catch (\Throwable) {
        return true;
    }
    if ($id === 'ofp')
        return $state['ofp_hidden'];
    return (bool) ($state['documents'][$id]['hidden'] ?? false);
}

/**
 * Change visibility of the legacy gallery-local SimBrief OFP without deleting it.
 * @param array{id:int,folder_path:string} $gallery Persisted physical gallery row.
 * @param bool $hidden Whether public and shared visitors must be denied the OFP.
 * @return bool True when the visibility marker was atomically stored.
 * @throws RuntimeException When the gallery storage cannot be safely locked or updated.
 */
function gallery_pdf_documents_set_ofp_hidden(
    array $gallery,
    bool $hidden,
): bool {
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null)
        throw new RuntimeException(
            'The selected gallery folder is unavailable.',
        );
    $directory = $root . DIRECTORY_SEPARATOR . '.gallery-pdf-documents';
    if (
        is_link($directory)
        || (
            !is_dir($directory)
            && !@mkdir($directory, 0700)
        )
    )
        throw new RuntimeException(
            'PDF document storage is unavailable or unsafe.',
        );
    $usageLock = gallery_pdf_documents_usage_source_lock($gallery);
    $lockPath = $directory . DIRECTORY_SEPARATOR . '.lock';
    if (is_link($lockPath)) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage is unsafe.');
    }
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage cannot be locked.');
    }
    $stage = '';
    $usageRevision = null;
    try {
        if (!flock($lock, LOCK_EX))
            throw new RuntimeException('PDF document storage is busy.');
        $indexPath = $directory . DIRECTORY_SEPARATOR . 'index.json';
        if (is_link($indexPath))
            throw new RuntimeException('PDF document index is unsafe.');
        $indexState = gallery_pdf_documents_read_index_state($root);
        $indexState['ofp_hidden'] = $hidden;
        $stage =
            $directory
            . DIRECTORY_SEPARATOR
            . '.'
            . bin2hex(random_bytes(12))
            . '.index.tmp';
        $json = json_encode(
            [
                'format' => 'php_gallery_pdf_documents_v1',
                'documents' => $indexState['documents'],
                'ofp_hidden' => $hidden,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (
            !is_string($json)
            || strlen($json) > 262144
            || @file_put_contents($stage, $json . "\n", LOCK_EX)
                !== (strlen($json) + 1)
        )
            throw new RuntimeException('OFP visibility could not be staged.');
        $usageRevision = gallery_pdf_documents_usage_begin(
            $gallery,
            'gallery_pdf_documents_ofp_visibility',
        );
        @chmod($stage, 0600);
        if (!@rename($stage, $indexPath))
            throw new RuntimeException(
                'OFP visibility could not be installed.',
            );
        $stage = '';
        gallery_pdf_documents_usage_publish(
            $gallery,
            $usageRevision,
            $indexState['documents'],
            $hidden,
        );
        return true;
    } finally {
        if ($stage !== '' && is_file($stage))
            @unlink($stage);
        flock($lock, LOCK_UN);
        fclose($lock);
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
    }
}

/**
 * Delete one original PDF only after explicit confirmation.
 *
 * @param array{id:int,folder_path:string} $gallery Persisted physical owner.
 * @param string $id Opaque document id selected from the gallery's trusted index.
 * @param bool $confirmed Whether the caller received explicit deletion confirmation.
 * @return bool True when the document was deleted; false when it no longer exists.
 * @throws RuntimeException When confirmation is missing or safe atomic deletion fails.
 */
function gallery_pdf_documents_delete(
    array $gallery,
    string $id,
    bool $confirmed = false,
): bool {
    $root = gallery_pdf_documents_gallery_directory($gallery);
    if ($root === null || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
        return false;
    }
    if (!$confirmed) {
        throw new RuntimeException(
            'Deleting a PDF document requires explicit confirmation.',
        );
    }
    $directory = $root . DIRECTORY_SEPARATOR . '.gallery-pdf-documents';
    if (is_link($directory) || !is_dir($directory))
        return false;
    $usageLock = gallery_pdf_documents_usage_source_lock($gallery);
    $lockPath = $directory . DIRECTORY_SEPARATOR . '.lock';
    if (is_link($lockPath)) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage is unsafe.');
    }
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
        throw new RuntimeException('PDF document storage cannot be locked.');
    }
    $backupPdf = '';
    $stageIndex = '';
    $usageRevision = null;
    try {
        if (!flock($lock, LOCK_EX))
            throw new RuntimeException('PDF document storage is busy.');
        $indexState = gallery_pdf_documents_read_index_state($root);
        $documents = $indexState['documents'];
        if (!isset($documents[$id]))
            return false;
        $path = $directory . DIRECTORY_SEPARATOR . gallery_pdf_documents_storage_name($documents[$id]);
        $indexPath = $directory . DIRECTORY_SEPARATOR . 'index.json';
        if (is_link($path) || is_link($indexPath) || !is_file($path)) {
            throw new RuntimeException(
                'PDF document storage is unsafe or incomplete.',
            );
        }
        unset($documents[$id]);
        $json = json_encode(
            [
                'format' => 'php_gallery_pdf_documents_v1',
                'documents' => $documents,
                'ofp_hidden' => $indexState['ofp_hidden'],
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($json))
            throw new RuntimeException(
                'PDF document index cannot be stored safely.',
            );
        $suffix = bin2hex(random_bytes(12));
        $backupPdf =
            $directory . DIRECTORY_SEPARATOR . '.' . $suffix . '.pdf.bak';
        $stageIndex =
            $directory . DIRECTORY_SEPARATOR . '.' . $suffix . '.index.tmp';
        if (
            @file_put_contents($stageIndex, $json . "\n", LOCK_EX)
            !== (strlen($json) + 1)
        ) {
            throw new RuntimeException(
                'Updated PDF document index could not be staged.',
            );
        }
        $usageRevision = gallery_pdf_documents_usage_begin(
            $gallery,
            'gallery_pdf_documents_delete',
        );
        @chmod($stageIndex, 0600);
        if (!@rename($path, $backupPdf))
            throw new RuntimeException(
                'The original PDF could not be protected for deletion.',
            );
        if (!@rename($stageIndex, $indexPath)) {
            @rename($backupPdf, $path);
            $backupPdf = '';
            throw new RuntimeException(
                'The updated PDF index could not be installed; the original was restored.',
            );
        }
        $stageIndex = '';
        @unlink($backupPdf);
        $backupPdf = '';
        gallery_attachment_storage_record(
            (int) $gallery['id'],
            'pdf',
            $documents,
        );
        gallery_pdf_documents_usage_publish(
            $gallery,
            $usageRevision,
            $documents,
            $indexState['ofp_hidden'],
        );
        return true;
    } finally {
        foreach ([$backupPdf, $stageIndex] as $temporary) {
            if ($temporary !== '' && is_file($temporary))
                @unlink($temporary);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        flock($usageLock, LOCK_UN);
        fclose($usageLock);
    }
}
