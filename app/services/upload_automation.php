<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/upload_automation.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides reusable application logic for API-key based upload automation.
 *
 * Responsibilities:
 *   - Generate and store one-way hashed gallery upload API keys
 *   - Resolve API keys to a single allowed gallery
 *   - Keep automation authorization separate from browser sessions
 *   - Avoid reimplementing gallery upload, scan, and thumbnail behavior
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

namespace Gallery\Services;

use DirectoryIterator;
use RuntimeException;
use Throwable;
use function Gallery\Core\is_supported_image_path;
use function Gallery\Core\normalize_relative_path;
use function Gallery\Core\now_sql;
use function Gallery\Models\image_model_direct_inventory_summary;
use function Gallery\Models\image_model_direct_rows_by_checksums;
use function Gallery\Models\image_model_direct_rows_by_checksums_bounded;
use function Gallery\Models\image_model_find_by_path_hash;
use function Gallery\Models\image_model_relative_paths_for_gallery_ids;
use function Gallery\Models\image_model_set_checksums_for_gallery_ids;
use function Gallery\Models\image_model_set_gps_metadata_for_ids;
use function Gallery\Models\photo_upload_operation_admit;
use function Gallery\Models\photo_upload_operation_complete;
use function Gallery\Models\photo_upload_operation_find;
use function Gallery\Models\upload_automation_model_acquire_gallery_lock;
use function Gallery\Models\upload_automation_model_inventory_locks_owned;
use function Gallery\Models\upload_automation_model_active_tokens_for_gallery;
use function Gallery\Models\upload_automation_model_active_tokens_for_manager;
use function Gallery\Models\upload_automation_model_create_token;
use function Gallery\Models\upload_automation_model_find_active_token_by_hash;
use function Gallery\Models\upload_automation_model_mark_token_used;
use function Gallery\Models\upload_automation_model_release_gallery_lock;
use function Gallery\Models\upload_automation_model_revoke_token;

/**
 * Upload automation service model.
 *
 * Tokens are scoped to one gallery. The raw token is shown only once during
 * generation, while only a SHA-256 hash is stored in the database.
 */

/**
 * Return whether the upload automation token table is available.
 *
 * @return bool True when the condition matches.
 */
function upload_automation_schema_ready(): bool
{
    return schema_inspection_is_available(upload_automation_schema_status());
}

/**
 * Return the visible prefix used for newly generated upload API keys.
 *
 * @return string Trimmed API key from the dedicated header, Bearer authorization value, or scalar form value; array form values produce an empty string.
 */
function upload_automation_token_prefix(): string
{
    return 'pgu_';
}

/**
 * Generate a new raw API key for one gallery upload automation configuration.
 *
 * @return string Text result for the caller.
 */
function upload_automation_generate_token_value(): string
{
    return upload_automation_token_prefix() . bin2hex(random_bytes(32));
}

/**
 * Return the stable database hash for one raw API key.
 *
 * @param string $token Token value.
 * @return string Text result for the caller.
 */
function upload_automation_token_hash(string $token): string
{
    return hash('sha256', trim($token));
}

/**
 * Normalize the optional human label stored with an API key.
 *
 * @param string $label Label value.
 * @return string Text result for the caller.
 */
function upload_automation_normalize_label(string $label): string
{
    // $label stores the compact label that will be visible in the gallery editor.
    $label = trim(preg_replace('/\s+/', ' ', $label) ?? '');
    if ($label === '') {
        return 'Folder watcher';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($label, 0, 190);
    }
    return substr($label, 0, 190);
}

/**
 * Create a new active API key for one gallery and return the raw value once.
 *
 * @param int $galleryId Gallery identifier.
 * @param ?int $createdByUserId Created by user id identifier.
 * @param string $label Label value.
 * @return array{token:string,id:int,label:string} Structured result data for the caller.
 */
function create_gallery_upload_automation_token(
    int $galleryId,
    ?int $createdByUserId,
    string $label = '',
): array {
    mutation_schema_assert_available(
        upload_automation_schema_status(),
        'upload_automation.create_token',
        t(
            'upload_automation.error.migration_required',
            'Upload automation database table is missing. Run pending migrations first.',
        ),
        t(
            'upload_automation.error.schema_unknown',
            'Upload automation is temporarily unavailable because its database schema could not be verified. No API key was created.',
        ),
    );

    // $gallery stores the gallery that owns the new API key.
    $gallery = find_gallery($galleryId, true) ?: find_gallery($galleryId);
    if (!$gallery) {
        throw new RuntimeException(t(
            'gallery.error.not_found',
            'Gallery not found.',
        ));
    }

    // $token stores the raw value that is shown to the admin only once.
    $token = upload_automation_generate_token_value();
    // $normalizedLabel stores the display label saved beside the hash.
    $normalizedLabel = upload_automation_normalize_label($label);
    $tokenId = upload_automation_model_create_token(
        $galleryId,
        upload_automation_token_hash($token),
        $normalizedLabel,
        $createdByUserId,
        now_sql(),
    );

    return [
        'token' => $token,
        'id' => $tokenId,
        'label' => $normalizedLabel,
    ];
}

/**
 * Return active upload automation API keys for one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @return list<array{id:int,gallery_id:int,label:string,active:int,created_at:string,last_used_at:?string,revoked_at:?string}> Active key metadata for one gallery; raw secrets are excluded.
 */
function gallery_upload_automation_tokens(int $galleryId): array
{
    $schemaStatus = upload_automation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return [];
    }
    mutation_schema_assert_known(
        $schemaStatus,
        'upload_automation.list_tokens',
        t(
            'upload_automation.error.schema_unknown',
            'Upload automation is temporarily unavailable because its database schema could not be verified.',
        ),
    );

    return upload_automation_model_active_tokens_for_gallery($galleryId);
}

/**
 * Return active upload automation API keys across all galleries.
 *
 * @return list<array{id:int,gallery_id:int,label:string,active:int,created_at:string,last_used_at:?string,revoked_at:?string,gallery_title:string,gallery_slug:string,created_by_username:?string,created_by_display_name:?string}> Active key metadata across galleries; raw secrets are excluded.
 */
function upload_automation_tokens_for_manager(): array
{
    $schemaStatus = upload_automation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return [];
    }
    mutation_schema_assert_known(
        $schemaStatus,
        'upload_automation.list_tokens',
        t(
            'upload_automation.error.schema_unknown',
            'Upload automation is temporarily unavailable because its database schema could not be verified.',
        ),
    );

    return upload_automation_model_active_tokens_for_manager();
}

/**
 * Revoke one upload automation API key for a gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $tokenId Token id identifier.
 * @return bool True when the condition matches.
 */
function revoke_gallery_upload_automation_token(
    int $galleryId,
    int $tokenId,
): bool {
    mutation_schema_assert_available(
        upload_automation_revocation_schema_status(),
        'upload_automation.revoke_token',
        t(
            'upload_automation.error.migration_required',
            'Upload automation database table is missing. Run pending migrations first.',
        ),
        t(
            'upload_automation.error.schema_unknown',
            'Upload automation is temporarily unavailable because the API-key revocation schema could not be verified. No API key was changed.',
        ),
    );

    return upload_automation_model_revoke_token(
        $galleryId,
        $tokenId,
        now_sql(),
    );
}

/**
 * Resolve a raw API key into the active token row that authorizes an upload.
 *
 * @param string $token Token value.
 * @return ?array Structured result data for the caller.
 */
function find_upload_automation_token(string $token): ?array
{
    // $normalizedToken stores the trimmed token as sent by the watcher app.
    $normalizedToken = trim($token);
    if ($normalizedToken === '') {
        return null;
    }
    mutation_schema_assert_available(
        upload_automation_schema_status(),
        'upload_automation.authenticate',
        t(
            'upload_automation.error.migration_required',
            'Upload automation database table is missing. Run pending migrations first.',
        ),
        t(
            'upload_automation.error.schema_unknown',
            'Upload automation authentication is temporarily unavailable because its database schema could not be verified.',
        ),
    );

    return upload_automation_model_find_active_token_by_hash(upload_automation_token_hash(
        $normalizedToken,
    ));
}

/**
 * Record the most recent successful use of one upload automation API key.
 *
 * @param int $tokenId Token id identifier.
 * @return void
 */
function mark_upload_automation_token_used(int $tokenId): void
{
    mutation_schema_assert_available(
        upload_automation_schema_status(),
        'upload_automation.mark_used',
        t(
            'upload_automation.error.migration_required',
            'Upload automation database table is missing. Run pending migrations first.',
        ),
        t(
            'upload_automation.error.schema_unknown',
            'Upload automation usage metadata could not be updated because its database schema could not be verified.',
        ),
    );

    upload_automation_model_mark_token_used($tokenId, now_sql());
}

/**
 * Normalize one client inventory row submitted by the companion app.
 *
 * Inventory rows are intentionally small. The client sends the original local
 * filename, byte size, and SHA-256 hash it already calculated before upload.
 * The gallery answers whether the scoped target gallery already contains the
 * same content, so interrupted transfer batches can continue without sending
 * confirmed files again.
 *
 * @param array<string,mixed> $row Client-submitted file descriptor.
 * @return array{client_id:string,filename:string,size:int,sha256:string}|null Normalized row or null when the row is unusable.
 */
function upload_automation_normalize_inventory_row(array $row): ?array
{
    // $sha256 stores the content hash supplied by the active gallery or companion app.
    $sha256 = strtolower(trim((string) ($row['sha256'] ?? '')));
    if ($sha256 === '' || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
        return null;
    }

    // $filename stores only a basename. Remote inventory never trusts client paths.
    $filename = basename(str_replace(
        '\\',
        '/',
        trim((string) ($row['filename'] ?? '')),
    ));
    if ($filename === '') {
        $filename = $sha256;
    }

    // $size stores the byte length as a defensive secondary match check.
    $size = max(0, (int) ($row['size'] ?? 0));
    // $clientId is echoed back so a caller can map responses without trusting filenames.
    $clientId = trim((string) ($row['client_id'] ?? ''));
    if ($clientId === '') {
        $clientId = $sha256;
    }

    return [
        'client_id' => $clientId,
        'filename' => $filename,
        'size' => $size,
        'sha256' => $sha256,
    ];
}

/**
 * Normalize a client-submitted inventory request.
 *
 * @param array<string,mixed> $payload Decoded JSON payload from the API request.
 * @return array<int,array{client_id:string,filename:string,size:int,sha256:string}> Clean candidate rows capped to a safe maximum.
 */
function upload_automation_inventory_candidates(array $payload): array
{
    // $rawRows stores the user-provided list from the JSON body.
    $rawRows = $payload['files'] ?? [];
    if (!is_array($rawRows)) {
        return [];
    }

    // $candidates stores de-duplicated rows keyed by content hash.
    $candidates = [];
    foreach ($rawRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $candidate = upload_automation_normalize_inventory_row($row);
        if ($candidate === null) {
            continue;
        }
        $candidates[$candidate['sha256']] = $candidate;
        if (count($candidates) >= 5000) {
            break;
        }
    }

    return array_values($candidates);
}

/**
 * Return a compact direct-image fingerprint for one gallery inventory response.
 *
 * @param int $galleryId Gallery being inspected.
 * @return string Stable fingerprint based on the current indexed direct images.
 */
function upload_automation_gallery_inventory_fingerprint(int $galleryId): string
{
    $row = image_model_direct_inventory_summary($galleryId);
    return hash('sha256', json_encode([
        'image_count' => (int) ($row['image_count'] ?? 0),
        'newest_update' => (string) ($row['newest_update'] ?? ''),
        'total_size' => (string) ($row['total_size'] ?? '0'),
    ], JSON_UNESCAPED_SLASHES));
}

/**
 * Return database matches for inventory candidates by SHA-256 checksum.
 *
 * @param int $galleryId Gallery whose direct images are searched.
 * @param array<int,array{client_id:string,filename:string,size:int,sha256:string}> $candidates Normalized client inventory candidates.
 * @param bool $boundedMatches Select one representative per checksum for
 *     delegated inventory; false preserves the legacy lookup.
 * @return array<string,array<string,mixed>> Remote rows keyed by checksum.
 */
function upload_automation_inventory_db_matches(
    int $galleryId,
    array $candidates,
    bool $boundedMatches = false,
): array {
    // $hashes stores the submitted content hashes that are cheap to compare with indexed image rows.
    $hashes = array_values(array_unique(array_map(
        static fn(array $row): string => (string) $row['sha256'],
        $candidates,
    )));
    if (!$hashes) {
        return [];
    }

    // $matches stores rows keyed by remote checksum_sha256.
    $matches = [];
    foreach (array_chunk($hashes, 250) as $hashChunk) {
        $rows = $boundedMatches
            ? image_model_direct_rows_by_checksums_bounded($galleryId, $hashChunk)
            : image_model_direct_rows_by_checksums($galleryId, $hashChunk);
        foreach ($rows as $row) {
            $hash = strtolower((string) ($row['checksum_sha256'] ?? ''));
            if ($hash === '') {
                continue;
            }
            $matches[$hash] = [
                'image_id' => (int) ($row['id'] ?? 0),
                'filename' => (string) ($row['filename'] ?? ''),
                'relative_path' => (string) ($row['relative_path'] ?? ''),
                'file_size' => (int) ($row['file_size'] ?? 0),
                'sha256' => $hash,
                'matched_by' => 'checksum_sha256',
            ];
        }
    }

    return $matches;
}

/**
 * Return direct filesystem matches for inventory candidates that are not indexed yet.
 *
 * This catches the narrow failure case where an upload request stored the file on
 * disk but the HTTP response was lost before the client saw success. Only files
 * whose size appears in the submitted candidate set are hashed, which keeps the
 * reconnect probe bounded even in larger galleries.
 *
 * @param array<string,mixed> $gallery Gallery row that owns the scoped API key.
 * @param array<int,array{client_id:string,filename:string,size:int,sha256:string}> $candidates Normalized client inventory candidates.
 * @param array<string,array<string,mixed>> $knownMatches Existing checksum matches from the database.
 * @return array<string,array<string,mixed>> Additional remote rows keyed by checksum.
 */
function upload_automation_inventory_disk_matches(
    array $gallery,
    array $candidates,
    array $knownMatches,
): array {
    // $missingBySize stores only hashes that still need a disk-level check.
    $missingBySize = [];
    foreach ($candidates as $candidate) {
        $hash = (string) $candidate['sha256'];
        if (isset($knownMatches[$hash])) {
            continue;
        }
        $size = (int) $candidate['size'];
        if ($size <= 0) {
            continue;
        }
        $missingBySize[$size][$hash] = true;
    }
    if (!$missingBySize) {
        return [];
    }

    // $root stores the gallery folder assigned to the authenticated API key.
    $root = gallery_abs_path((string) ($gallery['folder_path'] ?? ''));
    if (!is_dir($root)) {
        return [];
    }

    // $matches stores newly found disk matches keyed by content hash.
    $matches = [];
    foreach (new DirectoryIterator($root) as $file) {
        if (
            !$file->isFile()
            || !is_supported_image_path($file->getFilename())
        ) {
            continue;
        }
        $size = $file->getSize();
        if (!isset($missingBySize[$size])) {
            continue;
        }
        $hash = strtolower(
            (string) (hash_file('sha256', $file->getPathname()) ?: ''),
        );
        if ($hash === '' || !isset($missingBySize[$size][$hash])) {
            continue;
        }
        $matches[$hash] = [
            'image_id' => 0,
            'filename' => $file->getFilename(),
            'relative_path' => normalize_relative_path($file->getFilename()),
            'file_size' => $size,
            'sha256' => $hash,
            'matched_by' => 'disk_sha256',
        ];
    }

    return $matches;
}

/**
 * Build the API response that tells the active side which files already exist.
 *
 * @param int $galleryId Gallery id authorized by the API key.
 * @param array{folder_path?:string|null, title?:string|null} $gallery
 *     Authorized gallery row with its physical folder and current display
 *     title.
 * @param array<int, array{client_id:string, filename:string, size:int,
 *     sha256:string}> $candidates Normalized client inventory candidates.
 * @param bool $deepCheck Whether to perform the bounded filesystem fallback
 *     used only after ambiguous upload failures.
 * @param bool $boundedMatches Select the complete one-row-per-hash database
 *     lookup for delegated inventory; false retains the legacy lookup.
 * @return array{ok:bool, action:string, gallery_id:int, gallery_title:string,
 *     gallery_folder:string, checked:int, matched:int,
 *     existing:list<array{client_id:string, filename:string, size:int,
 *     sha256:string, remote_filename:string, remote_relative_path:string,
 *     remote_image_id:int, matched_by:string}>, deep_check_applied:bool,
 *     fingerprint:string, server_time:string} JSON-safe inventory with separate
 *     display title and physical folder.
 */
function upload_automation_gallery_inventory_response(
    int $galleryId,
    array $gallery,
    array $candidates,
    bool $deepCheck = false,
    bool $boundedMatches = false,
): array {
    // $dbMatches stores the normal indexed-image matches. Routine inventory remains database-only.
    $dbMatches = upload_automation_inventory_db_matches(
        $galleryId,
        $candidates,
        $boundedMatches,
    );
    // $deepCandidates bounds the expensive disk fallback to a tiny recovery request.
    $deepCandidates = $deepCheck ? array_slice($candidates, 0, 8) : [];
    // $diskMatches stores fallback direct-file matches only for interrupted upload recovery.
    $diskMatches = $deepCandidates
        ? upload_automation_inventory_disk_matches(
            $gallery,
            $deepCandidates,
            $dbMatches,
        )
        : [];
    // $matches stores the combined remote truth keyed by content hash.
    $matches = array_replace($diskMatches, $dbMatches);

    // $existing stores rows the client can use to skip already transferred files.
    $existing = [];
    foreach ($candidates as $candidate) {
        $hash = (string) $candidate['sha256'];
        if (!isset($matches[$hash])) {
            continue;
        }
        $remote = $matches[$hash];
        $existing[] = [
            'client_id' => (string) $candidate['client_id'],
            'filename' => (string) $candidate['filename'],
            'size' => (int) $candidate['size'],
            'sha256' => $hash,
            'remote_filename' => (string) ($remote['filename'] ?? ''),
            'remote_relative_path' => (string) ($remote['relative_path'] ?? ''),
            'remote_image_id' => (int) ($remote['image_id'] ?? 0),
            'matched_by' => (string) (
                $remote['matched_by'] ?? 'checksum_sha256'
            ),
        ];
    }

    return [
        'ok' => true,
        'action' => 'inventory',
        'gallery_id' => $galleryId,
        'gallery_title' => (string) ($gallery['title'] ?? ''),
        'gallery_folder' => (string) ($gallery['folder_path'] ?? ''),
        'checked' => count($candidates),
        'matched' => count($existing),
        'existing' => $existing,
        'deep_check_applied' => $deepCheck && $deepCandidates !== [],
        'fingerprint' =>
            upload_automation_gallery_inventory_fingerprint($galleryId),
        'server_time' => now_sql(),
    ];
}

/**
 * Extract an upload automation API key from common HTTP locations.
 *
 * @param string $headerToken Optional key from the dedicated HTTP header.
 * @param string $authorization Optional Authorization header, including Bearer scheme.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $postToken Optional form token. Arrays are rejected as empty; other values are string-cast and trimmed if no header or Bearer token was found.
 * @return string Text result for the caller.
 */
function upload_automation_request_token(
    string $headerToken = '',
    string $authorization = '',
    mixed $postToken = '',
): string {
    $headerToken = trim($headerToken);
    if ($headerToken !== '') {
        return $headerToken;
    }

    $authorization = trim($authorization);
    if (
        $authorization !== ''
        && preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) === 1
    ) {
        return trim((string) $match[1]);
    }

    return is_array($postToken) ? '' : trim((string) $postToken);
}

/**
 * Convert uploaded files from either images[] or image into the existing upload service shape.
 *
 * @param ?array{name:list<string>,type:list<string>,tmp_name:list<string>,error:list<int>,size:list<int>,full_path?:list<string>} $images PHP multi-file upload group; passed through unchanged when present.
 * @param ?array{name:string,type:string,tmp_name:string,error:int,size:int} $image PHP single-file upload entry used only when images[] is absent.
 * @return ?array{name:list<string>,type:list<string>,tmp_name:list<string>,error:list<int>,size:list<int>,full_path?:list<string>} Normalized multi-file shape, or null when no valid single or multi-file entry is supplied.
 */
function upload_automation_uploaded_files(?array $images, ?array $image): ?array
{
    if (is_array($images)) {
        return $images;
    }

    if (!is_array($image)) {
        return null;
    }

    // $file stores the single-file upload shape used by simple clients.
    $file = $image;
    return [
        'name' => [(string) ($file['name'] ?? '')],
        'type' => [(string) ($file['type'] ?? '')],
        'tmp_name' => [(string) ($file['tmp_name'] ?? '')],
        'error' => [(int) ($file['error'] ?? UPLOAD_ERR_NO_FILE)],
        'size' => [(int) ($file['size'] ?? 0)],
    ];
}

/**
 * Normalize one client-generated upload identifier.
 *
 * The identifier is not trusted for authorization. It is only a request-local
 * correlation value used to connect one original image with the thumbnail files
 * generated for it by the Windows companion app.
 *
 * @param string $clientId Client id identifier.
 * @return string Text result for the caller.
 */
function upload_automation_normalize_client_id(string $clientId): string
{
    // $clientId stores a compact ASCII-only correlation value supplied by the client.
    $clientId = trim($clientId);
    if (
        $clientId === ''
        || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $clientId) !== 1
    ) {
        return '';
    }

    return $clientId;
}

/**
 * Return request-local image IDs submitted beside images[].
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $rawIds One submitted identifier or an array of identifiers aligned with upload order. Non-array input is wrapped as the sole candidate; each candidate is string-cast and normalized, and array keys become integer upload indexes.
 * @return array<int,string> Normalized client correlation IDs keyed by upload index; scalar input is treated as index zero.
 */
function upload_automation_image_client_ids(mixed $rawIds): array
{
    // $rawIds stores submitted IDs aligned with the images[] multipart field order.
    if (!is_array($rawIds)) {
        $rawIds = [$rawIds];
    }

    // $ids stores normalized correlation values by original upload index.
    $ids = [];
    foreach ($rawIds as $index => $rawId) {
        $ids[(int) $index] = upload_automation_normalize_client_id(
            (string) $rawId,
        );
    }

    return $ids;
}

/**
 * Parse optional Flight Simulator camera metadata from the upload request.
 *
 * @param array<string,mixed> $input Submitted upload fields containing
 *     simulator source and camera coordinates.
 * @return array{lat:float,lng:float,altitude:float|null,source:string}|null Structured result data for the caller.
 */
function upload_automation_sim_camera_metadata(array $input): ?array
{
    $rawSource = $input['sim_location_source'] ?? '';
    if (is_array($rawSource)) {
        return null;
    }

    $source = trim((string) $rawSource);
    if ($source !== 'simconnect_camera') {
        return null;
    }

    $latitude = upload_automation_float_field(
        $input['sim_camera_latitude'] ?? null,
    );
    $longitude = upload_automation_float_field(
        $input['sim_camera_longitude'] ?? null,
    );
    $altitude = upload_automation_float_field(
        $input['sim_camera_altitude'] ?? null,
    );
    if ($latitude === null || $longitude === null) {
        return null;
    }
    if (
        $latitude < -90.0
        || $latitude > 90.0
        || $longitude < -180.0
        || $longitude > 180.0
    ) {
        return null;
    }

    return [
        'lat' => round($latitude, 7),
        'lng' => round($longitude, 7),
        'altitude' => $altitude === null ? null : round($altitude, 2),
        'source' => $source,
    ];
}

/**
 * Parse one finite floating-point POST field.
 *
 * @param scalar|array<array-key,mixed>|null $raw Raw submitted field; arrays are rejected and other supported scalar values are string-coerced before numeric validation.
 * @return ?float Numeric result for the caller.
 */
function upload_automation_float_field(mixed $raw): ?float
{
    if (is_array($raw)) {
        return null;
    }

    $text = trim((string) $raw);
    if ($text === '') {
        return null;
    }

    $value = filter_var($text, FILTER_VALIDATE_FLOAT);
    return $value === false ? null : (float) $value;
}

/**
 * Persist content hashes for images accepted through the upload automation API.
 *
 * The targeted upload scanner intentionally skips SHA-256 work so normal browser
 * uploads stay lightweight on shared hosting. The automation inventory protocol,
 * however, uses checksum_sha256 as its database-only duplicate key. Hash only the
 * small set of images accepted by this API request so routine watcher inventory is
 * authoritative immediately after a successful upload or process restart.
 *
 * @param int $galleryId Target gallery authorized by the API key.
 * @param array<string,mixed> $gallery Gallery row authorized by the API key.
 * @param array<string,mixed> $stored Stored upload result containing image ids.
 * @return array{hashed:int,persisted:int,skipped:int,failed:int,errors:array<int,string>} Checksum indexing result.
 */
function upload_automation_refresh_stored_checksums(
    int $galleryId,
    array $gallery,
    array $stored,
): array {
    $result = [
        'hashed' => 0,
        'persisted' => 0,
        'skipped' => 0,
        'failed' => 0,
        'errors' => [],
    ];
    $imageIds = array_values(array_unique(array_filter(
        array_map('intval', (array) ($stored['image_ids'] ?? [])),
        static fn(int $id): bool => $id > 0,
    )));
    if ($galleryId <= 0 || $imageIds === []) {
        return $result;
    }

    $root = gallery_abs_path((string) ($gallery['folder_path'] ?? ''));
    $realRoot = realpath($root);
    if (!is_string($realRoot) || !is_dir($realRoot)) {
        $result['failed'] = count($imageIds);
        $result['errors'][] = 'Gallery folder is unavailable while indexing upload checksums.';
        return $result;
    }

    $relativePaths = image_model_relative_paths_for_gallery_ids(
        $galleryId,
        $imageIds,
    );
    $checksums = [];
    foreach ($imageIds as $imageId) {
        try {
            $relative = normalize_relative_path(
                (string) ($relativePaths[$imageId] ?? ''),
            );
        } catch (Throwable) {
            $relative = '';
        }
        if ($relative === '') {
            $result['failed']++;
            $result['errors'][] = 'Stored image row has no valid gallery-relative path.';
            continue;
        }

        $candidate =
            $realRoot
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $realPath = realpath($candidate);
        if (
            !is_string($realPath)
            || !is_file($realPath)
            || (
                $realPath !== $realRoot
                && !str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR)
            )
        ) {
            $result['failed']++;
            $result['errors'][] = 'Stored image file is unavailable while indexing its checksum.';
            continue;
        }

        $checksum = strtolower((string) (hash_file('sha256', $realPath) ?: ''));
        if (preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
            $result['failed']++;
            $result['errors'][] = 'Stored image checksum could not be calculated.';
            continue;
        }

        $checksums[$imageId] = $checksum;
        $result['hashed']++;
    }

    if ($checksums === []) {
        return $result;
    }

    $counts = image_model_set_checksums_for_gallery_ids(
        $galleryId,
        $checksums,
        now_sql(),
    );
    $result['persisted'] = (int) ($counts['updated'] ?? 0);
    $result['skipped'] = (int) ($counts['skipped'] ?? 0);
    return $result;
}

/**
 * Attach parsed Flight Simulator camera metadata to stored image rows.
 *
 * @param int $galleryId Target gallery authorized by the API key.
 * @param array{image_ids?:list<int>} $stored Stored upload result with image
 *     identities.
 * @param array{lat:float,lng:float,altitude:float|null,source:string}|null $metadata Parsed metadata.
 * @return array{attached:int,skipped:int,error:string} Structured result data for the caller.
 */
function upload_automation_apply_sim_camera_metadata(
    int $galleryId,
    array $stored,
    ?array $metadata,
): array {
    $result = ['attached' => 0, 'skipped' => 0, 'error' => ''];
    if ($metadata === null) {
        return $result;
    }
    if (!exif_gps_schema_ready()) {
        $result['skipped'] = count((array) ($stored['image_ids'] ?? []));
        $result['error'] = 'GPS metadata columns are unavailable.';
        return $result;
    }

    $imageIds = array_values(array_filter(array_map(
        'intval',
        (array) ($stored['image_ids'] ?? []),
    )));
    if (!$imageIds) {
        $result['error'] = 'No stored image rows were available for camera metadata.';
        return $result;
    }

    try {
        $counts = image_model_set_gps_metadata_for_ids(
            $galleryId,
            $imageIds,
            (float) $metadata['lat'],
            (float) $metadata['lng'],
            isset($metadata['altitude']) ? (float) $metadata['altitude'] : null,
            now_sql(),
        );
        $result['attached'] = $counts['updated'];
        $result['skipped'] = $counts['skipped'];
    } catch (Throwable $exception) {
        $result['attached'] = 0;
        $result['skipped'] = count($imageIds);
        $result['error'] = $exception->getMessage();
    }

    return $result;
}

/**
 * Return validated client-generated thumbnail upload entries.
 *
 * The accepted format mirrors PHP Gallery's own responsive thumbnail cache:
 * known thumbnail sizes only, JPG or WebP only, and image content validated with
 * getimagesize(). Unknown, missing, or mismatched metadata causes the single
 * submitted thumbnail to be rejected before it can be written into a gallery.
 *
 * @param ?array<string,mixed> $files PHP multi-file upload descriptor.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $clientIds Client correlation IDs indexed by thumbnail entry; non-array input is treated as a one-entry list, then candidates are string-cast and validated.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $sizes Requested thumbnail pixel sizes indexed by entry; non-array input is treated as a one-entry list and values are normalized against supported sizes.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $formats Requested thumbnail formats indexed by entry; non-array input is treated as a one-entry list and values are normalized against supported formats.
 * @return list<array{tmp_name:string,name:string,size_px:int,format:string,client_id:string}> Validated temporary thumbnail entries.
 */
function upload_automation_client_thumbnail_entries(
    ?array $files,
    mixed $clientIds,
    mixed $sizes,
    mixed $formats,
): array {
    if (
        !is_array($files)
        || empty($files['name'])
        || !is_array($files['name'])
    ) {
        return [];
    }

    // $clientIds stores thumbnail-to-image correlation IDs aligned by index.
    // $sizes stores target long-side sizes aligned by index.
    // $formats stores target file formats aligned by index.
    if (!is_array($clientIds)) {
        $clientIds = [$clientIds];
    }
    if (!is_array($sizes)) {
        $sizes = [$sizes];
    }
    if (!is_array($formats)) {
        $formats = [$formats];
    }

    // $entries stores thumbnail files that passed all request-level validation.
    $entries = [];
    foreach ($files['name'] as $index => $name) {
        // $error stores the PHP upload status for this thumbnail file.
        $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(upload_error_message($error));
        }

        // $tmpName stores the uploaded temporary file that PHP created for this request.
        $tmpName = (string) ($files['tmp_name'][$index] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_unavailable',
                'Uploaded client thumbnail is not available.',
            ));
        }

        // $clientId stores the request-local image correlation value.
        $clientId = upload_automation_normalize_client_id(
            (string) ($clientIds[$index] ?? ''),
        );
        if ($clientId === '') {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_client_id_missing',
                'Uploaded client thumbnail is missing its image correlation ID.',
            ));
        }

        // $size stores the target long-side thumbnail size.
        $size = (int) ($sizes[$index] ?? 0);
        if (!in_array($size, thumbnail_sizes(), true)) {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_size_invalid',
                'Uploaded client thumbnail uses an unsupported size.',
            ));
        }

        // $format stores the target thumbnail format.
        $format = strtolower((string) ($formats[$index] ?? ''));
        if (!in_array($format, ['jpg', 'webp'], true)) {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_format_invalid',
                'Uploaded client thumbnail uses an unsupported format.',
            ));
        }
        // Do not reject the whole automation request when a compatibility-capable
        // client submits a valid thumbnail format that the active server policy
        // does not currently use. The Windows uploader deliberately sends both
        // JPG and WebP so the same client works against legacy and modern
        // installations. Policy filtering belongs to the install phase, where an
        // otherwise valid extra variant can be counted as skipped without
        // preventing the original image and required variants from being stored.
        //
        // Unknown formats are still rejected above, and MIME/geometry validation
        // below still applies before any accepted upload entry reaches storage.

        // $info stores image metadata used to reject wrong or damaged thumbnail files.
        $info = @getimagesize($tmpName);
        if ($info === false || empty($info['mime'])) {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_invalid',
                'Uploaded client thumbnail is not a valid image.',
            ));
        }
        // $mime stores the detected image MIME type for format validation.
        $mime = (string) $info['mime'];
        if (
            $format === 'jpg'
            && !in_array($mime, ['image/jpeg', 'image/pjpeg'], true)
        ) {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_format_mismatch',
                'Uploaded client thumbnail MIME type does not match its target format.',
            ));
        }
        if ($format === 'webp' && $mime !== 'image/webp') {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_format_mismatch',
                'Uploaded client thumbnail MIME type does not match its target format.',
            ));
        }
        // $longSide stores the decoded thumbnail long side for size validation.
        $longSide = max((int) ($info[0] ?? 0), (int) ($info[1] ?? 0));
        if ($longSide > ($size + 4)) {
            throw new RuntimeException(t(
                'upload_automation.error.thumbnail_dimensions_invalid',
                'Uploaded client thumbnail is larger than its declared target size.',
            ));
        }

        $entries[] = [
            'tmp_name' => $tmpName,
            'name' => (string) $name,
            'size_px' => $size,
            'format' => $format,
            'client_id' => $clientId,
        ];
    }

    return $entries;
}

/**
 * Build a map from client upload IDs to stored gallery image records.
 *
 * @param int $galleryId Gallery that received the originals.
 * @param list<string> $clientIds Normalized IDs aligned with original uploads.
 * @param array{filenames?:list<string>} $stored Upload result filenames
 *     aligned with the same original order.
 * @return array<string,array<string,mixed>> Stored image rows keyed by
 *     normalized client ID.
 */
function upload_automation_client_image_map(
    int $galleryId,
    array $clientIds,
    array $stored,
): array {
    // $filenames stores final filenames after PHP Gallery normalized and de-duplicated them.
    $filenames = array_values((array) ($stored['filenames'] ?? []));
    // $map stores stored image rows by request-local client ID.
    $map = [];

    foreach ($filenames as $index => $filename) {
        // $clientId stores the ID originally submitted beside this image index.
        $clientId = upload_automation_normalize_client_id(
            (string) ($clientIds[$index] ?? ''),
        );
        if ($clientId === '') {
            continue;
        }

        // $image stores the database row created by the existing scan pipeline.
        // Do not use find_image_by_path() here. During scan_gallery_images(), that
        // helper may cache a negative lookup before inserting the new row. This
        // upload request needs a fresh database read so client thumbnails can be
        // attached immediately after the original was scanned.
        $image = upload_automation_find_image_by_path_uncached(
            $galleryId,
            normalize_relative_path((string) $filename),
        );
        if (is_array($image)) {
            $map[$clientId] = $image;
        }
    }

    return $map;
}

/**
 * Fetch one image row without using the process-local lookup cache.
 *
 * The normal finder intentionally caches misses for page rendering and repeated
 * maintenance reads. Upload automation runs the scanner and then immediately
 * needs the just-created image row in the same PHP request, so a stale cached
 * miss would incorrectly reject every client-generated thumbnail.
 *
 * @param int $galleryId Gallery that should contain the image.
 * @param string $relativePath Normalized image path inside the gallery folder.
 * @return array<string mixed>|null Fresh image row, or null when not found.
 */
function upload_automation_find_image_by_path_uncached(
    int $galleryId,
    string $relativePath,
): ?array {
    // $normalizedPath stores the canonical path used by the image hash index.
    $normalizedPath = normalize_relative_path($relativePath);
    return image_model_find_by_path_hash($galleryId, hash(
        'sha256',
        $normalizedPath,
    ));
}

/**
 * Execute upload automation work under a short gallery-scoped MySQL lock.
 *
 * Parallel manual uploads can send several requests to the same gallery at the
 * same time. Each request moves one original file and then reuses the existing
 * scanner, which scans the whole gallery folder. Without a gallery-level lock,
 * two PHP workers can both decide that the same newly discovered file is absent
 * and then race each other into the unique image-path index. The lock serializes
 * only the server-side store/scan/thumbnail-install phase for one gallery while
 * the Windows app can still generate thumbnails in parallel and upload request
 * bodies concurrently.
 *
 * @template TResult
 * @param int $galleryId Gallery being modified by the automation endpoint.
 * @param callable():TResult $callback Zero-argument work callback run while the gallery lock is held; its return value is passed through unchanged, and thrown exceptions propagate after the lock is released.
 * @return TResult Value returned by the callback while the gallery lock is held.
 */
function upload_automation_with_gallery_lock(
    int $galleryId,
    callable $callback,
): mixed {
    if (!upload_automation_model_acquire_gallery_lock($galleryId, 10)) {
        throw new RuntimeException(t(
            'upload_automation.error.gallery_busy',
            'The target gallery is busy processing another upload. Please retry shortly.',
        ));
    }

    try {
        return $callback();
    } finally {
        upload_automation_model_release_gallery_lock($galleryId);
    }
}

/**
 * Read the durable outcome of an authorized photo upload operation.
 *
 * Missing operations and inaccessible reservations share the same response.
 * A missing operation is an unknown upload outcome for an observing client.
 *
 * @param array{id:int,folder_path:string} $gallery Currently authorized gallery.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param string $operationId Stable client operation identifier.
 * @return array{state:string,operation_id:string,gallery_id:int,receipt?:array{image_id:int,sha256:string,size:int}} Bounded pending, unknown or confirmed result.
 */
function upload_automation_photo_operation_status(
    array $gallery,
    string $principalHash,
    string $operationId,
): array {
    mutation_schema_assert_available(
        photo_upload_operation_schema_status(), 'upload.photo_operation_status',
        'Photo receipt storage requires the current schema.',
        'Photo receipt storage could not be verified.',
    );
    $result = ['operation_id' => $operationId, 'gallery_id' => $gallery['id']];
    $operation = photo_upload_operation_find(
        $operationId, $principalHash, $gallery['id'], hash('sha256', $gallery['folder_path']),
    );
    if ($operation === null) {
        return ['state' => 'unknown'] + $result;
    }
    if ($operation['image_id'] === null && $operation['committed_at'] === null) {
        return ['state' => 'pending'] + $result;
    }
    $imageId = (int) $operation['image_id'];
    $size = (int) $operation['source_size'];
    if ($imageId <= 0 || !is_string($operation['committed_at']) || $size <= 0
        || preg_match('/\A[a-f0-9]{64}\z/D', $operation['source_sha256']) !== 1
    ) {
        throw new GalleryUploadStagingException('Photo upload receipt is inconsistent.');
    }
    return ['state' => $operation['postprocessed_at'] === null ? 'registered' : 'confirmed'] + $result + ['receipt' => [
        'image_id' => $imageId, 'sha256' => $operation['source_sha256'], 'size' => $size,
    ]];
}

/**
 * Reserve validated immutable intent before admitting a photo mutation.
 *
 * @param array{id:int,folder_path:string} $gallery Currently authorized gallery.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param array{id:string,request_hash:string,sha256:string,size:int} $intent Validated immutable original and request identity.
 * @return bool Whether exact readback confirms the admitted intent.
 */
function upload_automation_reserve_photo_operation(
    array $gallery,
    string $principalHash,
    array $intent,
): bool {
    mutation_schema_assert_available(
        photo_upload_operation_schema_status(), 'upload.photo_operation_reserve',
        'Photo receipt storage requires the current schema.',
        'Photo receipt storage could not be verified.',
    );
    $rootHash = hash('sha256', $gallery['folder_path']);
    photo_upload_operation_admit(
        $intent['id'], $principalHash, $gallery['id'], $rootHash,
        $intent['request_hash'], $intent['sha256'], $intent['size'],
    );
    $row = photo_upload_operation_find($intent['id'], $principalHash, $gallery['id'], $rootHash);
    return $row !== null
        && hash_equals($row['request_hash'], $intent['request_hash'])
        && hash_equals($row['source_sha256'], $intent['sha256'])
        && (int) $row['source_size'] === $intent['size'];
}

/**
 * Hash the exact original naming and derivative request semantics.
 *
 * @param string $filename Original filename before safe storage normalization.
 * @param bool $createThumbnails Whether server derivatives are requested.
 * @param array{lat:float,lng:float,altitude:float|null,source:string}|null $camera Canonical capture metadata, when supplied.
 * @return string Stable SHA-256 request fingerprint.
 */
function upload_automation_photo_request_hash(
    string $filename,
    bool $createThumbnails,
    ?array $camera,
): string {
    return hash('sha256', json_encode(
        [$filename, $createThumbnails, $camera],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
    ));
}

/**
 * Validate the supported metadata-only reservation input.
 *
 * @param array<string,mixed> $request Untrusted reservation payload.
 * @return array{id:string,request_hash:string,sha256:string,size:int}|null Validated intent or invalid input.
 */
function upload_automation_photo_operation_intent(array $request): ?array
{
    $operationId = $request['operation_id'] ?? null;
    $filename = $request['filename'] ?? null;
    $size = $request['size'] ?? null;
    $sha256 = $request['sha256'] ?? null;
    $create = $request['create_thumbnails'] ?? null;
    if (!is_string($operationId) || preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1
        || !is_string($filename) || $filename === '' || !is_supported_image_path($filename)
        || str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, "\0")
        || !is_int($size) || $size <= 0 || !is_bool($create)
        || !is_string($sha256) || preg_match('/\A[a-f0-9]{64}\z/D', $sha256) !== 1
    ) {
        return null;
    }

    return [
        'id' => $operationId, 'request_hash' => upload_automation_photo_request_hash($filename, $create, null),
        'sha256' => $sha256, 'size' => $size,
    ];
}

/**
 * Commit or reconcile one admitted companion photo under the shared writer.
 *
 * @param array{id:int,folder_path:string} $gallery Initially authorized gallery.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param string $operationId Stable client operation identifier.
 * @param string $requestHash Digest of immutable upload request semantics.
 * @param array{tmp_name:string,name:string,size:int} $entry Validated upload entry.
 * @param bool $createThumbnails Whether the immutable request enables server derivatives.
 * @param callable():bool $authorized Recheck the exact target and current credential on the server.
 * @return array{state:string,operation_id:string,gallery_id:int,receipt?:array{image_id:int,sha256:string,size:int}} Persisted receipt after successful registration or same-operation replay.
 */
function upload_automation_store_photo_operation(
    array $gallery,
    string $principalHash,
    string $operationId,
    string $requestHash,
    array $entry,
    bool $createThumbnails,
    callable $authorized,
): array {
    $galleryId = $gallery['id'];
    return upload_automation_with_gallery_lock($galleryId, static function () use (
        $gallery, $galleryId, $principalHash, $operationId, $requestHash, $entry, $createThumbnails, $authorized,
    ): array {
        $writer = gallery_edit_writer_begin();
        try {
            if (!$authorized() || !upload_automation_model_inventory_locks_owned($galleryId, $writer)) {
                throw new GalleryUploadStagingException('Photo upload authority is unavailable.');
            }
            $status = upload_automation_photo_operation_status($gallery, $principalHash, $operationId);
            $row = photo_upload_operation_find(
                $operationId, $principalHash, $galleryId, hash('sha256', $gallery['folder_path']),
            );
            $sourceHash = @hash_file('sha256', $entry['tmp_name']);
            if ($sourceHash === false) {
                throw new GalleryUploadStagingException('Photo upload source could not be inspected.');
            }
            if ($row === null || !hash_equals($row['request_hash'], $requestHash)
                || (int) $row['source_size'] !== $entry['size']
                || !hash_equals($row['source_sha256'], $sourceHash)
            ) {
                throw new PhotoUploadOperationConflict('Photo upload replay conflicts with its reservation.');
            }
            if ($status['state'] === 'pending') {
                gallery_upload_register_operation_original($gallery, $operationId, $principalHash, $requestHash, $entry);
                $status = upload_automation_photo_operation_status($gallery, $principalHash, $operationId);
            }
            if ($status['state'] === 'registered' && $authorized()) {
                $imageId = (int) $status['receipt']['image_id'];
                upload_automation_finish_photo_operation(
                    $gallery, $principalHash, $operationId, $imageId, $createThumbnails,
                );
                $status = upload_automation_photo_operation_status($gallery, $principalHash, $operationId);
            }
            if ($status['state'] !== 'confirmed'
                || !upload_automation_model_inventory_locks_owned($galleryId, $writer) || !$authorized()
            ) {
                throw new GalleryUploadStagingException('Photo upload result is unavailable.');
            }
            return $status;
        } finally {
            gallery_edit_writer_end($writer);
        }
    });
}

/**
 * Finish the existing gallery presentation and derivative work for a registered photo.
 *
 * @param array{id:int,folder_path:string} $gallery Target revalidated under the gallery writer.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param string $operationId Stable client operation identifier.
 * @param int $imageId Image ID from the durable receipt.
 * @param bool $createThumbnails Whether the immutable request enables server derivatives.
 * @return void Persists completion after exact image and derivative verification.
 * @internal Runs under the same authoritative writer as original registration.
 */
function upload_automation_finish_photo_operation(
    array $gallery,
    string $principalHash,
    string $operationId,
    int $imageId,
    bool $createThumbnails,
): void {
    $galleryId = $gallery['id'];
    $rootHash = hash('sha256', $gallery['folder_path']);
    $operation = photo_upload_operation_find($operationId, $principalHash, $galleryId, $rootHash);
    $image = find_image($imageId, true);
    $currentGallery = find_gallery($galleryId, true);
    if ($operation === null || (int) $operation['image_id'] !== $imageId || !is_array($image)
        || (int) $image['gallery_id'] !== $galleryId || !is_array($currentGallery)
        || ($currentGallery['folder_path'] ?? null) !== $gallery['folder_path']
    ) {
        throw new GalleryUploadStagingException('Registered photo is unavailable for postprocessing.');
    }
    $filename = (string) $image['relative_path'];
    $proof = gallery_upload_delegated_file_identity($gallery['folder_path'], $filename);
    if ($proof['dev'] !== (int) $operation['staged_device']
        || $proof['ino'] !== (int) $operation['staged_inode']
        || $proof['size'] !== (int) $operation['source_size']
        || !hash_equals($operation['source_sha256'], (string) @hash_file(
            'sha256', $proof['directory'] . DIRECTORY_SEPARATOR . $filename,
        ))
    ) {
        throw new GalleryUploadStagingException('Registered photo changed before postprocessing.');
    }
    if ($filename === $operation['destination_name'] && admin_upload_auto_rename_enabled()) {
        $rename = gallery_upload_auto_rename_image_ids($galleryId, [$imageId]);
        if (($rename['failures'] ?? []) !== []) {
            throw new GalleryUploadStagingException('Registered photo could not be renamed.');
        }
    }
    scan_gallery_refresh_after_changes($currentGallery, 1, ['public_path_scope' => 'gallery_images']);
    $derived = upload_automation_generate_derivatives(['image_ids' => [$imageId]], $currentGallery, $createThumbnails);
    if ($derived['failed'] !== 0 || !photo_upload_operation_complete(
        $operationId, $principalHash, $galleryId, $rootHash, $imageId,
    )) {
        throw new GalleryUploadStagingException('Registered photo postprocessing remains pending.');
    }
}

/**
 * Limit checksum diagnostic details retained after a partially successful upload.
 * Type: int. Units: error messages. Scope: one automation upload response.
 * Consumers: upload_automation_store_images.
 * Rationale: 3 messages preserve the existing bounded client diagnostic.
 */
const UPLOAD_AUTOMATION_POST_UPLOAD_ERROR_LIMIT = 3;

/** Refuse an upload that cannot match the exact durable reservation. */
final class PhotoUploadOperationConflict extends RuntimeException
{
}

/**
 * Require every delegated original to have a current matching gallery row.
 *
 * @param int $galleryId Current authorized target gallery ID.
 * @param array{folder_path:string,...} $gallery Fresh authorized gallery row.
 * @param array{uploaded?:int,filenames?:list<string>,image_ids?:list<int>,scan_failed_filenames?:list<string>,delegated_receipts?:array<int,array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int,dev:int,ino:int,size:int,mtime:int}>,...} $stored Upload owner's internal result.
 * @param int $expectedUploads Number of accepted original files in this request.
 * @return void Returns only when each final filename resolves to its reported ID.
 * @throws Throwable When registration or storage observation is uncertain.
 */
function upload_automation_assert_delegated_registration(
    int $galleryId,
    array $gallery,
    array $stored,
    int $expectedUploads,
): void {
    $filenames = $stored['filenames'] ?? null;
    $ids = $stored['image_ids'] ?? null;
    $receipts = $stored['delegated_receipts'] ?? null;
    if ($galleryId <= 0 || $expectedUploads <= 0
        || ($stored['uploaded'] ?? null) !== $expectedUploads
        || ($stored['scan_failed_filenames'] ?? null) !== []
        || !is_array($filenames) || !array_is_list($filenames)
        || !is_array($ids) || !array_is_list($ids)
        || !is_array($receipts) || count($receipts) !== $expectedUploads
        || count($filenames) !== $expectedUploads
        || count($ids) !== $expectedUploads) {
        throw new RuntimeException('Uploaded image registration is unavailable.');
    }
    foreach ($filenames as $filename) {
        if (!is_string($filename) || $filename === '') {
            throw new RuntimeException('Uploaded image registration is unavailable.');
        }
    }
    foreach ($ids as $id) {
        if (!is_int($id) || $id <= 0) {
            throw new RuntimeException('Uploaded image registration is unavailable.');
        }
    }
    $resolvedIds = uploaded_gallery_image_ids($galleryId, $filenames);
    if (count(array_unique($ids)) !== $expectedUploads
        || count($resolvedIds) !== $expectedUploads) {
        throw new RuntimeException('Uploaded image registration is unavailable.');
    }
    sort($ids);
    sort($resolvedIds);
    if ($ids !== $resolvedIds) {
        throw new RuntimeException('Uploaded image registration is unavailable.');
    }
    $paths = image_model_relative_paths_for_gallery_ids($galleryId, $ids);
    foreach ($ids as $id) {
        $path = $paths[$id] ?? null;
        if (!is_string($path) || !isset($receipts[$id])
            || gallery_upload_delegated_file_identity(
                $gallery['folder_path'], $path,
            ) !== $receipts[$id]) {
            throw new RuntimeException('Uploaded image registration is unavailable.');
        }
    }
}

/**
 * Store previously validated uploads using the shared gallery mutation owner.
 *
 * The caller must authenticate and authorize the target gallery first. This
 * service preserves the gallery lock around the store/scan, checksum update,
 * optional camera metadata and client thumbnail installation. Its returned
 * post-upload diagnostics do not turn a successfully stored upload into failure.
 *
 * @param int $galleryId Authorized destination gallery identifier.
 * @param array<string,scalar|null> $gallery Existing target row for post-store checks.
 * @param list<array{tmp_name:string,name:string,size:int}> $entries Validated original uploads.
 * @param list<array{tmp_name:string,name:string,size_px:int,format:string,client_id:string}> $clientThumbnailEntries Validated thumbnail uploads.
 * @param array<int,string> $imageClientIds Correlation IDs keyed by original index.
 * @param array{lat:float,lng:float,altitude:float|null,source:string}|null $simCameraMetadata Optional camera metadata.
 * @param callable():bool|null $authorizeBeforeStore Delegated live-authority check, or null for legacy.
 * @param bool|null $delegatedCreateThumbnails Delegated derivative policy, or null for legacy.
 * @param (callable():(array{id:int|string,folder_path:string,title:string,...}|null))|null $resolveDelegatedGallery Live delegated gallery check, or null for legacy.
 * @return array{stored:array{uploaded:int,filenames:list<string>,image_ids:list<int>,scanned:int,scan_failed_filenames:list<string>,renamed:int,rename_warnings:list<string>,rename_failures:list<string>,upload_events:list<array{time:string,elapsed_ms:int,message:string,context:array{}}>,delegated_receipts?:array<int,array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int,dev:int,ino:int,size:int,mtime:int}>},client_thumbnails:array{installed:int,skipped:int,failed:int,errors:list<string>},sim_camera_metadata:array{attached:int,skipped:int,error:string},post_upload_errors:list<string>,derivatives?:array{created:int,failed:int,errors:list<string>,post_upload_errors:list<string>}} Stored originals and bounded diagnostics.
 * @throws Throwable On refused authority, ambiguous registration or storage failure.
 */
function upload_automation_store_images(
    int $galleryId,
    array $gallery,
    array $entries,
    array $clientThumbnailEntries,
    array $imageClientIds,
    ?array $simCameraMetadata,
    ?callable $authorizeBeforeStore = null,
    ?bool $delegatedCreateThumbnails = null,
    ?callable $resolveDelegatedGallery = null,
): array {
    if ($delegatedCreateThumbnails !== null
        && ($authorizeBeforeStore === null || $resolveDelegatedGallery === null)) {
        throw new RuntimeException('Delegated upload authority is unavailable.');
    }
    // $postUploadErrors stores optional post-store failures that must not poison the original upload response.
    $postUploadErrors = [];
    // $uploadResult stores the gallery mutation result produced under a
    // short gallery-scoped advisory lock. The existing scanner reconciles
    // the whole target folder, so the companion app intentionally serializes
    // network uploads. The lock remains authoritative for other clients and
    // prevents two PHP workers from inserting the same discovered image row
    // concurrently.
    $uploadResult = upload_automation_with_gallery_lock($galleryId, function () use (
        $galleryId,
        $gallery,
        $entries,
        $clientThumbnailEntries,
        $imageClientIds,
        $simCameraMetadata,
        $authorizeBeforeStore,
        $delegatedCreateThumbnails,
        $resolveDelegatedGallery,
        &$postUploadErrors,
    ): array {
        $postResult = null;
        $finish = static function (array $stored) use (
            $galleryId, $gallery, $clientThumbnailEntries, $imageClientIds,
            $simCameraMetadata, $delegatedCreateThumbnails,
            $resolveDelegatedGallery, $entries, &$postUploadErrors, &$postResult,
        ): void {
            if ($delegatedCreateThumbnails !== null) {
                $current = $resolveDelegatedGallery === null
                    ? null : $resolveDelegatedGallery();
                if (!is_array($current)
                    || ($current['folder_path'] ?? null) !== ($gallery['folder_path'] ?? null)) {
                    // Originals may already be committed; the caller must not
                    // present this failure as proof that the upload rolled back.
                    throw new RuntimeException('Upload authority is unavailable.');
                }
                $gallery = $current;
                upload_automation_assert_delegated_registration(
                    $galleryId, $gallery, $stored, count($entries),
                );
            }
            // Populate the checksum index; delegated inventory independently
            // verifies positive files and legacy keeps its existing behavior.
            try {
                $checksumResult = upload_automation_refresh_stored_checksums(
                    $galleryId,
                    $gallery,
                    $stored,
                );
                if ((int) ($checksumResult['failed'] ?? 0) > 0) {
                    $postUploadErrors[] =
                        'Upload checksum indexing was incomplete: '
                        . implode('; ', array_slice(
                            (array) ($checksumResult['errors'] ?? []),
                            0,
                            UPLOAD_AUTOMATION_POST_UPLOAD_ERROR_LIMIT,
                        ));
                }
            } catch (Throwable $exception) {
                $postUploadErrors[] =
                    'Upload checksum indexing failed: '
                    . $exception->getMessage();
            }
            // $simCameraResult stores the optional GPS metadata update for accepted screenshot uploads.
            $simCameraResult = ['attached' => 0, 'skipped' => 0, 'error' => ''];
            try {
                $simCameraResult = upload_automation_apply_sim_camera_metadata(
                    $galleryId,
                    $stored,
                    $simCameraMetadata,
                );
                if ((string) ($simCameraResult['error'] ?? '') !== '') {
                    $postUploadErrors[] =
                        'Flight Simulator camera metadata was skipped: '
                        . (string) $simCameraResult['error'];
                }
            } catch (Throwable $exception) {
                $simCameraResult = [
                    'attached' => 0,
                    'skipped' => count((array) ($stored['image_ids'] ?? [])),
                    'error' => $exception->getMessage(),
                ];
                $postUploadErrors[] =
                    'Flight Simulator camera metadata failed: '
                    . $exception->getMessage();
            }

            // $clientThumbnailResult stores the thumbnails installed from the client request.
            $clientThumbnailResult = [
                'installed' => 0,
                'skipped' => 0,
                'failed' => 0,
                'errors' => [],
            ];
            try {
                $clientThumbnailResult = upload_automation_install_client_thumbnails(
                    $galleryId,
                    $gallery,
                    $clientThumbnailEntries,
                    $imageClientIds,
                    $stored,
                );
            } catch (Throwable $exception) {
                $clientThumbnailResult = [
                    'installed' => 0,
                    'skipped' => 0,
                    'failed' => count($clientThumbnailEntries),
                    'errors' => [$exception->getMessage()],
                ];
                $postUploadErrors[] =
                    'Client thumbnail installation failed: '
                    . $exception->getMessage();
            }

            $postResult = [$clientThumbnailResult, $simCameraResult];
            if ($delegatedCreateThumbnails !== null) {
                $postResult[] = upload_automation_generate_derivatives(
                    $stored, $gallery, $delegatedCreateThumbnails,
                );
                $current = $resolveDelegatedGallery === null
                    ? null : $resolveDelegatedGallery();
                if (!is_array($current)
                    || ($current['folder_path'] ?? null) !== ($gallery['folder_path'] ?? null)) {
                    throw new RuntimeException('Upload authority is unavailable.');
                }
                upload_automation_assert_delegated_registration(
                    $galleryId, $current, $stored, count($entries),
                );
            }
        };
        // Delegated post-store work stays within both leases; legacy keeps its
        // established ordering and performs post-store work after writer release.
        $stored = store_uploaded_gallery_images(
            $galleryId, $entries, null, $authorizeBeforeStore,
            $delegatedCreateThumbnails === null ? null : $finish,
            $delegatedCreateThumbnails !== null,
            $delegatedCreateThumbnails === null ? null
                : static fn(string $writerLock): bool =>
                    upload_automation_model_inventory_locks_owned($galleryId, $writerLock),
        );
        if ($delegatedCreateThumbnails === null) {
            $finish($stored);
        }
        if (!is_array($postResult)) {
            throw new RuntimeException('Upload post-store result is unavailable.');
        }
        return [$stored, ...$postResult];
    });
    // $stored stores the existing upload pipeline result after filesystem storage and image scan.
    $stored = $uploadResult[0];
    // $clientThumbnailResult stores the thumbnails installed from the client request.
    $clientThumbnailResult = $uploadResult[1];
    // $simCameraResult stores the optional camera-location metadata outcome.
    $simCameraResult = $uploadResult[2];
    $result = [
        'stored' => $stored,
        'client_thumbnails' => $clientThumbnailResult,
        'sim_camera_metadata' => $simCameraResult,
        'post_upload_errors' => $postUploadErrors,
    ];
    if ($delegatedCreateThumbnails !== null) {
        $result['derivatives'] = $uploadResult[3];
    }
    return $result;
}

/**
 * Generate requested server derivatives for previously stored images.
 *
 * The caller must authorize the gallery and pass the preceding store result.
 * Individual thumbnail failures remain partial outcomes, as in the legacy API.
 *
 * @param array{image_ids:list<int>} $stored Store result with accepted image IDs.
 * @param array<string,scalar|null> $gallery Authorized gallery row including
 *     fields consumed by the existing thumbnail generation owner.
 * @param bool $createThumbnails Whether to generate server derivatives now.
 * @return array{created:int,failed:int,errors:list<string>,post_upload_errors:list<string>}
 *     Counts and nonfatal diagnostics.
 */
function upload_automation_generate_derivatives(
    array $stored,
    array $gallery,
    bool $createThumbnails,
): array {
    $postUploadErrors = [];
    // $thumbnails stores the count of generated thumbnails and display derivatives.
    $thumbnails = 0;
    // $thumbnailFailed stores derivative failures reported by the thumbnail service.
    $thumbnailFailed = 0;
    // $thumbnailErrors stores concise thumbnail diagnostics for JSON and logs.
    $thumbnailErrors = [];

    if ($createThumbnails) {
        foreach ((array) ($stored['image_ids'] ?? []) as $imageId) {
            try {
                // $image stores the image row created or updated by the scan.
                $image = find_image((int) $imageId);
                if (!$image) {
                    continue;
                }
                // $thumbnailResult stores per-image derivative generation counts.
                $thumbnailResult = create_image_thumbnails_result(
                    $image,
                    $gallery,
                );
                $thumbnails += (int) ($thumbnailResult['created'] ?? 0);
                $thumbnailFailed += (int) ($thumbnailResult['failed'] ?? 0);
                foreach ((array) (
                    $thumbnailResult['errors'] ?? []
                ) as $thumbnailError) {
                    $thumbnailErrors[] = (string) $thumbnailError;
                }
            } catch (Throwable $exception) {
                $thumbnailFailed++;
                $thumbnailErrors[] = $exception->getMessage();
                $postUploadErrors[] =
                    'Thumbnail generation failed: '
                    . $exception->getMessage();
            }
        }
    }

    return [
        'created' => $thumbnails,
        'failed' => $thumbnailFailed,
        'errors' => $thumbnailErrors,
        'post_upload_errors' => $postUploadErrors,
    ];
}

/**
 * Install client-generated thumbnails into the gallery thumbnail cache.
 *
 * This function writes only files that correspond to images accepted by the
 * existing upload pipeline. It does not create image records and it does not
 * decide the target gallery independently from the API key.
 *
 * @param int $galleryId Target gallery authorized by the API key.
 * @param array<string,mixed> $gallery Target gallery row with folder path.
 * @param list<array{tmp_name:string,name:string,size_px:int,format:string,client_id:string}> $thumbnailEntries Validated client thumbnail uploads.
 * @param list<string> $imageClientIds Normalized IDs aligned with original uploads.
 * @param array{filenames?:list<string>} $stored Original upload result.
 * @return array{installed:int,skipped:int,failed:int,errors:array<int,string>} Structured result data for the caller.
 */
function upload_automation_install_client_thumbnails(
    int $galleryId,
    array $gallery,
    array $thumbnailEntries,
    array $imageClientIds,
    array $stored,
): array {
    if (!$thumbnailEntries) {
        return [
            'installed' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];
    }

    // $imageMap stores accepted original images by their request-local client ID.
    $imageMap = upload_automation_client_image_map(
        $galleryId,
        $imageClientIds,
        $stored,
    );
    // $result stores counters returned to the client and admin logs.
    $result = ['installed' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];

    gallery_thumbs_dir($gallery, true);
    foreach ($thumbnailEntries as $entry) {
        // $clientId stores the original image correlation value for this thumbnail.
        $clientId = upload_automation_normalize_client_id(
            (string) ($entry['client_id'] ?? ''),
        );
        // $image stores the final image row belonging to this thumbnail.
        $image = $imageMap[$clientId] ?? null;
        if (!is_array($image)) {
            $result['skipped']++;
            $result['errors'][] = 'No stored image matched one uploaded client thumbnail.';
            continue;
        }
        $format = strtolower((string) ($entry['format'] ?? ''));
        if (
            function_exists(
                'Gallery\\Services\\thumbnail_policy_format_allowed',
            )
            && !thumbnail_policy_format_allowed($format)
        ) {
            // Compatibility clients may submit both JPG and WebP because the
            // active server policy is not known before upload. Treat an otherwise
            // valid but currently unnecessary variant as an expected skip rather
            // than a partial upload error. This keeps modern WebP-only servers and
            // legacy JPG+WebP servers compatible with the same Windows uploader.
            $result['skipped']++;
            continue;
        }

        try {
            // $targetPath stores the final gallery thumbnail cache path.
            $targetPath = thumbnail_abs_path(
                $image,
                $gallery,
                (int) $entry['size_px'],
                $format,
            );
            // $targetDir stores the parent folder for the generated thumbnail file.
            $targetDir = dirname($targetPath);
            if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true)) {
                throw new RuntimeException(t(
                    'upload_automation.error.thumbnail_target_dir_failed',
                    'Could not create the gallery thumbnail folder.',
                ));
            }
            if (!move_uploaded_file((string) $entry['tmp_name'], $targetPath)) {
                throw new RuntimeException(t(
                    'upload_automation.error.thumbnail_store_failed',
                    'Could not store a client-generated thumbnail.',
                ));
            }
            @touch($targetPath, time());
            if (function_exists(
                'Gallery\\Services\\thumbnail_metadata_record_file',
            )) {
                // $metadataResult stores validation and DB registration for the uploaded client thumbnail.
                $metadataResult = thumbnail_metadata_record_file(
                    $image,
                    $gallery,
                    (int) $entry['size_px'],
                    $format,
                    $targetPath,
                    image_abs_path($image, $gallery),
                    true,
                );
                if (
                    empty($metadataResult['valid'])
                    && (string) ($metadataResult['status'] ?? '')
                        !== 'metadata_unavailable'
                ) {
                    $result['failed']++;
                    $result['errors'][] = 'Client-generated thumbnail geometry did not match the original image.';
                    continue;
                }
            }
            $result['installed']++;
        } catch (Throwable $exception) {
            $result['failed']++;
            $result['errors'][] = $exception->getMessage();
        }
    }

    $result['errors'] = array_values(array_unique(array_filter(array_map(
        'strval',
        $result['errors'],
    ))));
    if (
        $result['installed'] > 0
        && function_exists(
            'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear',
        )
    ) {
        thumbnail_maintenance_summary_cache_clear();
    }

    return $result;
}

/**
 * Convert common submitted truthy values into a boolean flag.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Boolean, integer, or string flag candidate. Null and the empty string return the supplied default; booleans pass through, and every other value is string-cast and compared case-insensitively with '1', 'true', 'yes', or 'on'. Non-matching values return false.
 * @param bool $default Default value when no explicit value is available.
 * @return bool Boolean value for booleans; otherwise true for '1', 'true', 'yes', or 'on' (case-insensitive), false for other strings, or the supplied default for null/empty input.
 */
function upload_automation_bool(mixed $value, bool $default = false): bool
{
    if ($value === null || $value === '') {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    return in_array(
        strtolower((string) $value),
        ['1', 'true', 'yes', 'on'],
        true,
    );
}
