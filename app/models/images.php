<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/images.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns reusable image-row persistence that is independent of HTTP and presentation.
 *
 * Responsibilities:
 *   - Persist bulk image visibility and NSFW state
 *   - Count direct image rows belonging to one gallery
 *   - Keep image-table SQL out of controllers and service orchestration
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
 *   - Callers must pass already-normalized positive image identifiers.
 *
 * Last Updated:
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Models;

use InvalidArgumentException;
use function Gallery\Core\db;

/**
 * Purpose: Set the default direct-image candidate count for automatic cover resolution.
 * Type: int.
 * Units: Candidate image rows.
 * Scope: One gallery's direct images; default value 2, with caller values limited to 1-4.
 * Consumers: image_model_direct_cover_candidates() and the automatic gallery-cover resolver.
 * Rationale: Preserve the two-photo default while keeping candidate reads within the four supported manual-cover slots.
 */
const IMAGE_MODEL_AUTOMATIC_COVER_CANDIDATE_LIMIT = 2;

/**
 * Keep newly sorted image positions compatible with manual reordering.
 * Type: int. Units: sort-order points. Scope: one gallery's direct images.
 * Consumers: image_model_order_newest_first().
 * Rationale: A step of ten matches the existing manual reorder writer and
 * leaves space between neighboring positions.
 */
const IMAGE_MODEL_ORDER_STEP = 10;

/** Select bounded potential thumbnail-name conflicts through indexed semantic identities.
 * Non-ASCII characters widen to single-character patterns so binary database
 * collations cannot hide case-equivalent names. Services filter the bounded superset.
 * ASCII matching uses the installed MySQL utf8mb4_unicode_ci filename collation.
 * SQLite additionally widens K/S because its LIKE omits Kelvin/long-S Unicode folds.
 * @param int $galleryId Positive gallery owner identifier.
 * @param list<int> $imageIds Selected source identifiers, including projected renames.
 * @param list<string> $effectiveStems Literal effective thumbnail stems.
 * @param list<string> $candidatePathHashes Canonical lowercase SHA-256 relative-path digests.
 * @param bool $hasIdentityVersion Whether the naming-version column is verified available.
 * @param int $limit Positive shared candidate/lookahead bound, at most 4097 rows.
 * @return list<array{
 *     id:int|string,
 *     filename:string,
 *     relative_path:string,
 *     thumbnail_source_identity_version:int|string
 * }> Potential conflicts across every access class.
 */
function image_model_thumbnail_identity_candidates(
    int $galleryId,
    array $imageIds,
    array $effectiveStems,
    array $candidatePathHashes,
    bool $hasIdentityVersion,
    int $limit,
): array {
    if (
        $galleryId < 1
        || $limit < 1
        || $limit > 4097
        || count($imageIds) > 256
        || count($effectiveStems) > 128
        || count($candidatePathHashes) > 256
    ) {
        throw new InvalidArgumentException(
            'Invalid thumbnail identity candidate bounds.',
        );
    }
    foreach ($imageIds as $id) {
        if (!is_int($id) || $id < 1) {
            throw new InvalidArgumentException(
                'Invalid thumbnail source identifier.',
            );
        }
    }
    foreach ($effectiveStems as $stem) {
        if (!is_string($stem) || $stem === '' || strlen($stem) > 255) {
            throw new InvalidArgumentException(
                'Invalid thumbnail identity stem.',
            );
        }
    }
    foreach ($candidatePathHashes as $hash) {
        if (
            !is_string($hash)
            || preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid thumbnail identity digest.',
            );
        }
    }
    $version = $hasIdentityVersion
        ? 'thumbnail_source_identity_version'
        : '0 AS thumbnail_source_identity_version';
    $select =
        'SELECT id, filename, relative_path, '
        . $version
        . ' FROM images WHERE gallery_id = ? AND ';
    $database = db();
    $sqlite = $database->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $branches = [];
    $params = [];
    if ($imageIds !== []) {
        $branches[] =
            $select
            . 'id IN ('
            . implode(',', array_fill(0, count($imageIds), '?'))
            . ')';
        array_push($params, $galleryId, ...$imageIds);
    }
    foreach (array_unique($effectiveStems) as $stem) {
        $branches[] =
            $select
            . "(filename = ? OR filename LIKE ? ESCAPE '=' OR filename LIKE ? ESCAPE '=')";
        $prefix = str_replace(['=', '%', '_'], ['==', '=%', '=_'], $stem);
        $prefix = preg_replace('/[^\x00-\x7F]/u', '_', $prefix);
        if ($prefix === null) {
            throw new InvalidArgumentException(
                'Invalid thumbnail identity encoding.',
            );
        }
        // SQLite's ASCII-only LIKE misses Unicode folds K/K and S/ſ. MySQL's
        // installed Unicode collation already includes their primary UCA weights.
        if ($sqlite) {
            $prefix = str_replace(['k', 'K', 's', 'S'], '_', $prefix);
        }
        array_push($params, $galleryId, $stem, $prefix, $prefix . '.%');
    }
    if ($hasIdentityVersion && $candidatePathHashes !== []) {
        $branches[] =
            $select
            . 'relative_path_hash IN ('
            . implode(',', array_fill(0, count($candidatePathHashes), '?'))
            . ')';
        array_push($params, $galleryId, ...$candidatePathHashes);
    }
    if ($branches === []) {
        return [];
    }
    $stmt = $database->prepare(
        'SELECT * FROM ('
            . implode(' UNION ', $branches)
            . ') AS identity_candidates LIMIT '
            . $limit,
    );
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * Update one explicitly supported scalar image column for a set of rows.
 *
 * @param array<int,int> $imageIds Positive image identifiers.
 * @param string $column Supported images column name.
 * @param int|string $value Integer NSFW state or visibility string written to selected images.
 * @param string $now Shared SQL timestamp for every touched row.
 * @return int Number of rows reported as changed by the database driver.
 */
function image_model_update_scalar_for_ids(
    array $imageIds,
    string $column,
    mixed $value,
    string $now,
): int {
    if ($imageIds === []) {
        return 0;
    }

    if (!in_array($column, ['visibility', 'nsfw_enabled'], true)) {
        throw new InvalidArgumentException(
            'Unsupported image bulk-update column.',
        );
    }

    $placeholders = implode(',', array_fill(0, count($imageIds), '?'));
    $stmt = db()->prepare(
        'UPDATE images SET '
            . $column
            . ' = ?, updated_at = ? WHERE id IN ('
            . $placeholders
            . ')',
    );
    $stmt->execute(array_merge([$value, $now], $imageIds));
    return $stmt->rowCount();
}

/**
 * Persist one visibility value for selected images.
 *
 * @param array<int,int> $imageIds Positive image identifiers.
 * @param string $visibility Storage visibility value.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function image_model_set_visibility(
    array $imageIds,
    string $visibility,
    string $now,
): int {
    return image_model_update_scalar_for_ids(
        $imageIds,
        'visibility',
        $visibility,
        $now,
    );
}

/**
 * Persist NSFW Guard state for selected images.
 *
 * @param array<int,int> $imageIds Positive image identifiers.
 * @param bool $enabled Whether the selected images require NSFW access.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function image_model_set_nsfw_enabled(
    array $imageIds,
    bool $enabled,
    string $now,
): int {
    return image_model_update_scalar_for_ids(
        $imageIds,
        'nsfw_enabled',
        $enabled ? 1 : 0,
        $now,
    );
}

/**
 * Count direct image rows stored in one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @return int Number of direct image rows.
 */
function image_model_count_for_gallery(int $galleryId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM images WHERE gallery_id = ?');
    $stmt->execute([$galleryId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Prepare the shared allowlisted SQL assignments for image editor mutations.
 *
 * @param array<string,mixed> $fields Semantic editable fields.
 * @return array{assignments:list<string>,params:list<mixed>} Safe assignments and bound values.
 */
function image_model_update_field_assignments(array $fields): array
{
    $allowedColumns = [
        'title',
        'description',
        'description_overlay_json',
        'visibility',
        'sort_order',
        'editorial_rating',
        'nsfw_enabled',
        'thumbnail_min_size',
        'thumbnail_max_size',
    ];

    $assignments = [];
    $params = [];
    foreach ($fields as $column => $value) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported image update field.',
            );
        }
        $assignments[] = $column . ' = ?';
        $params[] = $value;
    }
    return ['assignments' => $assignments, 'params' => $params];
}

/**
 * Persist a semantic set of editable image fields for one image row.
 *
 * @param int $imageId Image identifier.
 * @param array<string,mixed> $fields Allowlisted editable fields prepared by service.
 * @param string $now SQL timestamp written to updated_at.
 * @return void Persists supplied fields and updates the row timestamp.
 */
function image_model_update_fields(
    int $imageId,
    array $fields,
    string $now,
): void {
    if ($imageId <= 0 || $fields === []) {
        return;
    }
    $prepared = image_model_update_field_assignments($fields);
    $assignments = $prepared['assignments'];
    $params = $prepared['params'];
    $assignments[] = 'updated_at = ?';
    $params[] = $now;
    $params[] = $imageId;

    $stmt = db()->prepare(
        'UPDATE images SET ' . implode(', ', $assignments) . ' WHERE id = ?',
    );
    $stmt->execute($params);
}

/**
/**
 * Persist editable fields only while the observed source description is current.
 *
 * @param int $imageId Stable image identifier.
 * @param int $galleryId Expected physical source gallery.
 * @param array<string,mixed> $fields Allowlisted image fields prepared by service.
 * @param ?string $expectedDescription Exact source value observed by the editor.
 * @param string $now SQL timestamp written to updated_at.
 * @return bool Whether a row matched the expected source description.
 */
function image_model_update_fields_guarded_by_description(
    int $imageId,
    int $galleryId,
    array $fields,
    ?string $expectedDescription,
    string $now,
): bool {
    if ($imageId <= 0 || $galleryId <= 0 || $fields === []) {
        return false;
    }
    $prepared = image_model_update_field_assignments($fields);
    $assignments = $prepared['assignments'];
    $params = $prepared['params'];
    $assignments[] = 'updated_at = ?';
    $params[] = $now;
    $params[] = $imageId;
    $params[] = $galleryId;
    $pdo = db();
    $sqlite = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
    if ($expectedDescription === null) {
        $predicate = 'description IS NULL';
    } else {
        $predicate = $sqlite
            ? 'description = ? COLLATE BINARY'
            : 'BINARY description = BINARY ?';
        $params[] = $expectedDescription;
    }
    $stmt = $pdo->prepare(
        'UPDATE images SET ' . implode(', ', $assignments)
            . ' WHERE id = ? AND gallery_id = ? AND ' . $predicate,
    );
    $stmt->execute($params);
    if ($stmt->rowCount() > 0) {
        return true;
    }
    // MySQL reports changed rows rather than matched rows. Accept an unchanged
    // same-value write only when every requested field and the guard still match.
    $current = image_model_find_by_id($imageId);
    if (
        !is_array($current)
        || (int) ($current['gallery_id'] ?? 0) !== $galleryId
        || (($current['description'] ?? null) !== $expectedDescription)
    ) {
        return false;
    }
    foreach ($fields as $field => $expectedValue) {
        $actualValue = $current[$field] ?? null;
        if ($actualValue === $expectedValue) {
            continue;
        }
        if (
            $actualValue === null
            || $expectedValue === null
            || !is_scalar($actualValue)
            || !is_scalar($expectedValue)
            || (string) $actualValue !== (string) $expectedValue
        ) {
            return false;
        }
    }
    return true;
}

/**
 * Return grouped direct image counts for selected galleries.
 *
 * @param array<int,int> $galleryIds Positive gallery identifiers.
 * @param bool $publicOnly Whether only public image rows are counted.
 * @return array<int,int> Direct image counts keyed by gallery id.
 */
function image_model_counts_for_galleries(
    array $galleryIds,
    bool $publicOnly,
): array {
    if ($galleryIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($galleryIds), '?'));
    $sql =
        'SELECT gallery_id, COUNT(*) AS image_count FROM images WHERE gallery_id IN ('
        . $placeholders
        . ')';
    $params = $galleryIds;
    if ($publicOnly) {
        $sql .= ' AND visibility = ?';
        $params[] = 'public';
    }
    $sql .= ' GROUP BY gallery_id';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $counts = [];
    foreach ($stmt->fetchAll() as $row) {
        $galleryId = (int) ($row['gallery_id'] ?? 0);
        if ($galleryId > 0) {
            $counts[$galleryId] = (int) ($row['image_count'] ?? 0);
        }
    }
    return $counts;
}

/**
 * Fetch one image row by numeric identifier.
 *
 * @param int $imageId Image identifier.
 * @return array<string,mixed>|null Matching row.
 */
function image_model_find_by_id(int $imageId): ?array
{
    $stmt = db()->prepare('SELECT * FROM images WHERE id = ?');
    $stmt->execute([$imageId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return the shared opaque revision for a photo's canonical description.
 *
 * SQL NULL and empty text both represent an empty caption to public renderers.
 * The conditional persistence writer still compares their stored values exactly.
 *
 * @param array{id:int|string,description?:string|null} $image Physical image row.
 * @return string Stable SHA-256 token scoped to this image identity.
 */
function image_model_description_revision(array $image): string
{
    return hash(
        'sha256',
        "image-description-v1\0" . (string) $image['id'] . "\0S"
            . (string) ($image['description'] ?? ''),
    );
}

/**
 * Fetch one image row by gallery id and normalized relative-path hash.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $relativePathHash SHA-256 normalized relative path hash.
 * @return array<string,mixed>|null Matching row.
 */
function image_model_find_by_path_hash(
    int $galleryId,
    string $relativePathHash,
): ?array {
    $stmt = db()->prepare(
        'SELECT * FROM images WHERE gallery_id = ? AND relative_path_hash = ?',
    );
    $stmt->execute([$galleryId, $relativePathHash]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return direct image rows for one gallery in display order.
 *
 * @param int $galleryId Gallery identifier.
 * @param bool $publicOnly Whether only public image rows are returned.
 * @return array<int,array<string,mixed>> Direct image rows.
 */
function image_model_rows_for_gallery(int $galleryId, bool $publicOnly): array
{
    $sql = "SELECT * FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%'";
    if ($publicOnly) {
        $sql .= " AND visibility = 'public'";
    }
    $sql .= ' ORDER BY sort_order, filename';
    $stmt = db()->prepare($sql);
    $stmt->execute([$galleryId]);
    return $stmt->fetchAll();
}

/**
 * Return a deterministic bounded set of direct photos suitable for an automatic cover.
 * Uses the same order and public-only filter as the historical single cover.
 *
 * @param int $galleryId Physical gallery owner.
 * @param bool $publicOnly Restrict candidates to published photos for visitors.
 * @param int $limit Number of candidates; default 2 and accepted range 1-4.
 * @return list<array{
 *     id:int|string,
 *     gallery_id:int|string,
 *     relative_path:string,
 *     filename:string,
 *     visibility:string,
 *     sort_order:int|string,
 *     nsfw_enabled?:int|string|null,
 *     title?:string|null,
 *     exif_taken_at?:string|null
 * }> Ordered direct image rows for the cover resolver.
 */
function image_model_direct_cover_candidates(
    int $galleryId,
    bool $publicOnly,
    int $limit = IMAGE_MODEL_AUTOMATIC_COVER_CANDIDATE_LIMIT,
): array {
    if ($galleryId <= 0 || $limit < 1 || $limit > 4) {
        return [];
    }
    $sql = "SELECT * FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%'";
    if ($publicOnly) {
        $sql .= " AND visibility = 'public'";
    }
    $sql .=
        " ORDER BY CASE WHEN visibility = 'public' THEN 0 ELSE 1 END, sort_order, filename, id LIMIT "
        . $limit;
    $stmt = db()->prepare($sql);
    $stmt->execute([$galleryId]);
    return $stmt->fetchAll() ?: [];
}

/**
 * Return the preferred direct cover candidate for one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param bool $publicOnly Whether the candidate must be public.
 * @return array{
 *     id:int|string,
 *     gallery_id:int|string,
 *     relative_path:string,
 *     filename:string,
 *     visibility:string,
 *     sort_order:int|string,
 *     nsfw_enabled?:int|string|null,
 *     title?:string|null,
 *     exif_taken_at?:string|null
 * }|null Preferred direct image row, or null when no candidate exists.
 */
function image_model_first_direct_cover_candidate(
    int $galleryId,
    bool $publicOnly,
): ?array {
    return (
        image_model_direct_cover_candidates($galleryId, $publicOnly, 1)[0]
            ?? null
    );
}

/**
 * Return direct EXIF date-range aggregates grouped by gallery.
 *
 * @return array<int,array<string,mixed>> Gallery-level EXIF date aggregates.
 */
function image_model_gallery_exif_date_ranges(): array
{
    $sql = "SELECT gallery_id, MIN(DATE(exif_taken_at)) AS suggested_start, MAX(DATE(exif_taken_at)) AS suggested_end, COUNT(*) AS image_count
        FROM images
        WHERE exif_taken_at IS NOT NULL AND exif_taken_at > '1000-01-01 00:00:00'
        GROUP BY gallery_id";
    return db()->query($sql)->fetchAll();
}

/**
 * Persist scanner-owned display metadata fields for one image row.
 *
 * The caller performs schema capability checks before passing fields so this
 * primitive can remain independent of migration and feature policy services.
 *
 * @param int $imageId Image identifier.
 * @param array{
 *     display_width?:int|null,
 *     display_height?:int|null,
 *     exif_orientation?:int|null,
 *     thumbnail_metadata_refreshed_at?:string|null
 * } $fields Allowlisted scanner display metadata values.
 * @return void Persists supplied display metadata; invalid columns raise InvalidArgumentException.
 */
function image_model_update_scan_display_metadata(
    int $imageId,
    array $fields,
): void {
    if ($imageId <= 0 || $fields === []) {
        return;
    }

    $allowedColumns = [
        'display_width',
        'display_height',
        'exif_orientation',
        'thumbnail_metadata_refreshed_at',
    ];
    $assignments = [];
    $params = [];
    foreach ($fields as $column => $value) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported image scan display field.',
            );
        }
        $assignments[] = '`' . $column . '` = ?';
        $params[] = $value;
    }
    $params[] = $imageId;

    $stmt = db()->prepare(
        'UPDATE images SET ' . implode(', ', $assignments) . ' WHERE id = ?',
    );
    $stmt->execute($params);
}

/**
 * Increment the scanner-owned thumbnail derivative generation for one image.
 *
 * @param int $imageId Image identifier.
 * @return void Increments the persisted thumbnail generation for the image.
 */
function image_model_increment_thumbnail_derivative_version(int $imageId): void
{
    $stmt = db()->prepare(
        'UPDATE images SET thumbnail_derivative_version = thumbnail_derivative_version + 1 WHERE id = ?',
    );
    $stmt->execute([$imageId]);
}

/**
 * Delete compact thumbnail variant metadata for one image.
 *
 * @param int $imageId Image identifier.
 * @return void Deletes all stored thumbnail-variant metadata rows for the image.
 */
function image_model_delete_thumbnail_variants(int $imageId): void
{
    $stmt = db()->prepare(
        'DELETE FROM image_thumbnail_variants WHERE image_id = ?',
    );
    $stmt->execute([$imageId]);
}

/**
 * Insert one scanner-discovered image row.
 * New sources explicitly use canonical naming even after interrupted default DDL.
 *
 * @param array{
 *     gallery_id?:int,
 *     relative_path?:string,
 *     relative_path_hash?:string,
 *     filename?:string,
 *     title?:string|null,
 *     width?:int|null,
 *     height?:int|null,
 *     mime_type?:string|null,
 *     file_size?:int|null,
 *     modified_at?:string|null,
 *     exif_taken_at?:string|null,
 *     exif_camera_make?:string|null,
 *     exif_camera_model?:string|null,
 *     exif_lens_model?:string|null,
 *     exif_focal_length?:string|null,
 *     exif_aperture?:string|null,
 *     exif_exposure_time?:string|null,
 *     exif_iso?:int|null,
 *     gps_lat?:float|null,
 *     gps_lng?:float|null,
 *     gps_altitude?:float|null,
 *     gps_extracted_at?:string|null,
 *     checksum_sha256?:string|null,
 *     sort_order?:int,
 *     created_at?:string,
 *     updated_at?:string
 * } $fields Allowlisted insert columns. Scanner registration supplies gallery
 *     id, relative path and hash, filename, title, sort order, and timestamps.
 *     EXIF metadata is optional.
 * @return int Newly created image identifier.
 */
function image_model_insert_scan_row(array $fields): int
{
    if ($fields === []) {
        throw new InvalidArgumentException(
            'Image scan insert fields cannot be empty.',
        );
    }

    $allowedColumns = [
        'gallery_id',
        'relative_path',
        'relative_path_hash',
        'filename',
        'title',
        'width',
        'height',
        'mime_type',
        'file_size',
        'modified_at',
        'exif_taken_at',
        'exif_camera_make',
        'exif_camera_model',
        'exif_lens_model',
        'exif_focal_length',
        'exif_aperture',
        'exif_exposure_time',
        'exif_iso',
        'gps_lat',
        'gps_lng',
        'gps_altitude',
        'gps_extracted_at',
        'checksum_sha256',
        'sort_order',
        'created_at',
        'updated_at',
    ];
    $columns = [];
    $values = [];
    foreach ($fields as $column => $value) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported image scan insert field.',
            );
        }
        $columns[] = $column;
        $values[] = $value;
    }

    $columns[] = 'thumbnail_source_identity_version';
    $values[] = 1;
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO images ('
            . implode(', ', $columns)
            . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?'))
            . ')',
    );
    $stmt->execute($values);
    return (int) $pdo->lastInsertId();
}

/**
 * Update scanner-owned source and EXIF metadata for one image row.
 *
 * @param int $imageId Image identifier.
 * @param array{
 *     filename?:string,
 *     width?:int|null,
 *     height?:int|null,
 *     mime_type?:string|null,
 *     file_size?:int|null,
 *     modified_at?:string|null,
 *     exif_taken_at?:string|null,
 *     exif_camera_make?:string|null,
 *     exif_camera_model?:string|null,
 *     exif_lens_model?:string|null,
 *     exif_focal_length?:string|null,
 *     exif_aperture?:string|null,
 *     exif_exposure_time?:string|null,
 *     exif_iso?:int|null,
 *     gps_lat?:float|null,
 *     gps_lng?:float|null,
 *     gps_altitude?:float|null,
 *     gps_extracted_at?:string|null,
 *     checksum_sha256?:string|null
 * } $fields Allowlisted scanner source and metadata values.
 * @param string $now SQL timestamp written to updated_at.
 * @return void Persists scanner-owned fields and the shared update timestamp.
 */
function image_model_update_scan_row(
    int $imageId,
    array $fields,
    string $now,
): void {
    if ($imageId <= 0 || $fields === []) {
        return;
    }

    $allowedColumns = [
        'filename',
        'width',
        'height',
        'mime_type',
        'file_size',
        'modified_at',
        'exif_taken_at',
        'exif_camera_make',
        'exif_camera_model',
        'exif_lens_model',
        'exif_focal_length',
        'exif_aperture',
        'exif_exposure_time',
        'exif_iso',
        'gps_lat',
        'gps_lng',
        'gps_altitude',
        'gps_extracted_at',
        'checksum_sha256',
    ];
    $assignments = [];
    $params = [];
    foreach ($fields as $column => $value) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported image scan update field.',
            );
        }
        $assignments[] = $column . ' = ?';
        $params[] = $value;
    }
    $assignments[] = 'updated_at = ?';
    $params[] = $now;
    $params[] = $imageId;

    $stmt = db()->prepare(
        'UPDATE images SET ' . implode(', ', $assignments) . ' WHERE id = ?',
    );
    $stmt->execute($params);
}

/**
 * Calculate the append sort order for a newly discovered image.
 *
 * @param int $galleryId Gallery identifier.
 * @return int Next sort order spaced by ten.
 */
function image_model_next_sort_order(int $galleryId): int
{
    $stmt = db()->prepare(
        'SELECT COALESCE(MAX(sort_order), 0) FROM images WHERE gallery_id = ?',
    );
    $stmt->execute([$galleryId]);
    return (int) $stmt->fetchColumn() + 10;
}

/**
 * Persist direct images in descending registration order for one gallery.
 *
 * Equal timestamps are resolved by descending image ID because registration
 * timestamps have second precision. Callers serialize gallery writers.
 *
 * @param int $galleryId Gallery whose direct images are being ordered.
 * @param string $now SQL timestamp written to the reordered rows.
 * @return void Saves the complete order in an owned or existing transaction.
 */
function image_model_order_newest_first(int $galleryId, string $now): void
{
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    try {
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        $select = $pdo->prepare(
            "SELECT id FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%' ORDER BY created_at DESC, id DESC",
        );
        $select->execute([$galleryId]);
        $ids = $select->fetchAll(\PDO::FETCH_COLUMN);
        $update = $pdo->prepare(
            'UPDATE images SET sort_order = ?, updated_at = ? WHERE gallery_id = ? AND id = ?',
        );
        foreach ($ids as $index => $id) {
            $update->execute([
                ($index + 1) * IMAGE_MODEL_ORDER_STEP,
                $now,
                $galleryId,
                (int) $id,
            ]);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (\Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Return metadata-organizer image rows for one gallery in deterministic order.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $offset Row offset.
 * @param int $limit Maximum rows, or zero for all rows.
 * @return array<int,array<string,mixed>> Organizer source image rows.
 */
function image_model_metadata_organizer_rows(
    int $galleryId,
    int $offset = 0,
    int $limit = 0,
): array {
    $offset = max(0, $offset);
    $limit = max(0, $limit);
    $sql = 'SELECT id, gallery_id, relative_path, filename, title, exif_taken_at, sort_order, visibility
        FROM images
        WHERE gallery_id = ?
        ORDER BY exif_taken_at, sort_order, filename, id';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute([$galleryId]);
    return $stmt->fetchAll();
}

/**
 * Return the next metadata-organizer candidate rows within a capture-date range.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $minDate Inclusive lower YYYY-MM-DD boundary.
 * @param string $maxDate Inclusive upper YYYY-MM-DD boundary.
 * @param int $limit Maximum candidate rows.
 * @return array<int,array<string,mixed>> Candidate image rows.
 */
function image_model_metadata_organizer_candidates(
    int $galleryId,
    string $minDate,
    string $maxDate,
    int $limit,
): array {
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare("SELECT id, gallery_id, relative_path, filename, title, exif_taken_at, sort_order, visibility
        FROM images
        WHERE gallery_id = ?
          AND exif_taken_at IS NOT NULL
          AND TRIM(exif_taken_at) <> ''
          AND SUBSTR(exif_taken_at, 1, 10) >= ?
          AND SUBSTR(exif_taken_at, 1, 10) <= ?
        ORDER BY exif_taken_at, sort_order, filename, id
        LIMIT " . $limit);
    $stmt->execute([$galleryId, $minDate, $maxDate]);
    return $stmt->fetchAll();
}

/**
 * Count metadata-organizer candidate rows within a capture-date range.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $minDate Inclusive lower YYYY-MM-DD boundary.
 * @param string $maxDate Inclusive upper YYYY-MM-DD boundary.
 * @return int Number of remaining candidate rows.
 */
function image_model_metadata_organizer_candidate_count(
    int $galleryId,
    string $minDate,
    string $maxDate,
): int {
    $stmt = db()->prepare("SELECT COUNT(*)
        FROM images
        WHERE gallery_id = ?
          AND exif_taken_at IS NOT NULL
          AND TRIM(exif_taken_at) <> ''
          AND SUBSTR(exif_taken_at, 1, 10) >= ?
          AND SUBSTR(exif_taken_at, 1, 10) <= ?");
    $stmt->execute([$galleryId, $minDate, $maxDate]);
    return (int) $stmt->fetchColumn();
}

/**
 * Return a compact summary for direct images in one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @return array{image_count:int,newest_id:int,newest_update:string,total_size:string} Direct-image inventory summary.
 */
function image_model_direct_inventory_summary(int $galleryId): array
{
    $stmt = db()->prepare(
        "SELECT COUNT(*) AS image_count, COALESCE(MAX(id), 0) AS newest_id, "
            . "COALESCE(MAX(updated_at), '') AS newest_update, "
            . 'COALESCE(SUM(COALESCE(file_size, 0)), 0) AS total_size '
            . "FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%'",
    );
    $stmt->execute([$galleryId]);
    $row = $stmt->fetch() ?: [];
    return [
        'image_count' => (int) ($row['image_count'] ?? 0),
        'newest_id' => (int) ($row['newest_id'] ?? 0),
        'newest_update' => (string) ($row['newest_update'] ?? ''),
        'total_size' => (string) ($row['total_size'] ?? '0'),
    ];
}

/**
 * Read direct indexed photos for an already authorized Admin gallery.
 *
 * @param int $galleryId Exact authorized physical gallery ID.
 * @param int $afterId Exclusive image ID cursor or zero for the first page.
 * @param int $limit Positive row limit including a possible lookahead.
 * @param bool $includeGps Whether verified GPS coordinates are selected.
 * @return list<array{id:int|string,gallery_id:int|string,filename:string,relative_path:string,visibility:string,nsfw_enabled:int|string,file_size:int|string|null,gps_lat?:float|string|null,gps_lng?:float|string|null}>
 *     Indexed direct photos in increasing ID order.
 */
function image_model_linked_admin_photo_page(
    int $galleryId,
    int $afterId,
    int $limit,
    bool $includeGps,
): array {
    $coordinates = $includeGps ? ', gps_lat, gps_lng' : '';
    $stmt = db()->prepare(
        'SELECT id, gallery_id, filename, relative_path, visibility, nsfw_enabled, file_size'
            . $coordinates . ' FROM images '
            . "WHERE gallery_id = ? AND id > ? AND relative_path NOT LIKE '%/%' "
            . 'ORDER BY id LIMIT ?',
    );
    $stmt->bindValue(1, $galleryId, \PDO::PARAM_INT);
    $stmt->bindValue(2, $afterId, \PDO::PARAM_INT);
    $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Lock a direct photo for its caller's live Admin authority transaction.
 *
 * @param int $galleryId Exact gallery to which the photo must belong.
 * @param int $imageId Positive selected photo ID.
 * @return array{id:int|string,filename:string,visibility:string,nsfw_enabled:int|string,file_size:int|string|null}|null
 *     Current editable photo fields, or null if the photo is no longer direct.
 * @throws \RuntimeException When the caller has no active transaction.
 */
function image_model_linked_admin_photo_lock(int $galleryId, int $imageId): ?array
{
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new \RuntimeException('Missing photo visibility transaction.');
    }
    $stmt = $pdo->prepare(
        'SELECT id, filename, visibility, nsfw_enabled, file_size FROM images '
            . "WHERE gallery_id = ? AND id = ? AND relative_path NOT LIKE '%/%' "
            . 'FOR UPDATE',
    );
    $stmt->execute([$galleryId, $imageId]);
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Return direct image rows matching a bounded set of SHA-256 checksums.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,string> $hashes Lowercase SHA-256 checksums.
 * @return array<int,array<string,mixed>> Matching image rows.
 */
function image_model_direct_rows_by_checksums(
    int $galleryId,
    array $hashes,
): array {
    if ($hashes === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($hashes), '?'));
    $stmt = db()->prepare(
        "SELECT id, filename, relative_path, file_size, checksum_sha256 FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%' AND checksum_sha256 IN ($placeholders)",
    );
    $stmt->execute(array_merge([$galleryId], $hashes));
    return $stmt->fetchAll() ?: [];
}

/**
 * Bound one delegated inventory checksum lookup to its existing chunk size.
 * Type: int. Units: distinct SHA-256 hashes. Scope: one SQL query.
 * Consumers: image_model_direct_rows_by_checksums_bounded.
 * Rationale: 250 matches the existing service chunk and bounds result rows.
 */
const IMAGE_MODEL_DELEGATED_INVENTORY_HASH_LIMIT = 250;

/**
 * Return one deterministic direct image row per requested checksum.
 *
 * Grouping chooses the lowest image ID for each present checksum before rows
 * are fetched. Thus duplicate stored images cannot expand the PHP result and
 * no requested distinct checksum is lost to an arbitrary row limit.
 *
 * @param int $galleryId Positive gallery identifier.
 * @param list<string> $hashes Unique normalized lowercase SHA-256 values.
 * @return list<array{id:int|string,filename:string,relative_path:string,file_size:int|string|null,checksum_sha256:string}>
 *     At most one representative per requested checksum, ordered by database.
 * @throws InvalidArgumentException When the candidate set exceeds its bounds.
 */
function image_model_direct_rows_by_checksums_bounded(
    int $galleryId,
    array $hashes,
): array {
    if ($galleryId <= 0 || count($hashes) > IMAGE_MODEL_DELEGATED_INVENTORY_HASH_LIMIT
        || !array_is_list($hashes)) {
        throw new InvalidArgumentException('Invalid inventory checksum set.');
    }
    foreach ($hashes as $hash) {
        if (!is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
            throw new InvalidArgumentException('Invalid inventory checksum.');
        }
    }
    if (count(array_unique($hashes)) !== count($hashes)) {
        throw new InvalidArgumentException('Duplicate inventory checksum.');
    }
    if ($hashes === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($hashes), '?'));
    $stmt = db()->prepare(
        'SELECT i.id, i.filename, i.relative_path, i.file_size, i.checksum_sha256 '
            . 'FROM images i INNER JOIN ('
            . 'SELECT MIN(id) AS id FROM images WHERE gallery_id = ? '
            . "AND relative_path NOT LIKE '%/%' AND checksum_sha256 IN ($placeholders) "
            . 'GROUP BY checksum_sha256) AS chosen ON chosen.id = i.id',
    );
    $stmt->execute(array_merge([$galleryId], $hashes));
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Persist authoritative SHA-256 checksums for selected images in one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,string> $checksumsByImageId Lowercase or uppercase SHA-256 values keyed by image id.
 * @param string $now Shared update timestamp.
 * @return array{updated:int,skipped:int} Persistence counters.
 */
function image_model_set_checksums_for_gallery_ids(
    int $galleryId,
    array $checksumsByImageId,
    string $now,
): array {
    if ($galleryId <= 0 || $checksumsByImageId === []) {
        return ['updated' => 0, 'skipped' => count($checksumsByImageId)];
    }

    $stmt = db()->prepare(
        'UPDATE images SET checksum_sha256 = ?, updated_at = ? WHERE id = ? AND gallery_id = ?',
    );
    $updated = 0;
    $skipped = 0;
    foreach ($checksumsByImageId as $imageId => $checksum) {
        $imageId = (int) $imageId;
        $checksum = strtolower(trim((string) $checksum));
        if ($imageId <= 0 || preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
            $skipped++;
            continue;
        }

        $stmt->execute([$checksum, $now, $imageId, $galleryId]);
        if ($stmt->rowCount() > 0) {
            $updated++;
        } else {
            $skipped++;
        }
    }

    return ['updated' => $updated, 'skipped' => $skipped];
}

/**
 * Persist one GPS metadata tuple for selected images that belong to one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,int> $imageIds Positive image identifiers.
 * @param float $latitude Latitude value.
 * @param float $longitude Longitude value.
 * @param ?float $altitude Optional altitude value.
 * @param string $now Shared extraction/update timestamp.
 * @return array{updated:int,skipped:int} Persistence counters.
 */
function image_model_set_gps_metadata_for_ids(
    int $galleryId,
    array $imageIds,
    float $latitude,
    float $longitude,
    ?float $altitude,
    string $now,
): array {
    if ($imageIds === []) {
        return ['updated' => 0, 'skipped' => 0];
    }
    $stmt = db()->prepare(
        'UPDATE images SET gps_lat = ?, gps_lng = ?, gps_altitude = ?, gps_extracted_at = ?, updated_at = ? WHERE id = ? AND gallery_id = ?',
    );
    $updated = 0;
    $skipped = 0;
    foreach ($imageIds as $imageId) {
        $stmt->execute([
            $latitude,
            $longitude,
            $altitude,
            $now,
            $now,
            $imageId,
            $galleryId,
        ]);
        if ($stmt->rowCount() > 0) {
            $updated++;
        } else {
            $skipped++;
        }
    }
    return ['updated' => $updated, 'skipped' => $skipped];
}

/**
 * Load public image rows for a bounded set of canonical image identifiers.
 *
 * @param array<int,int> $imageIds Positive image identifiers.
 * @return array<int,array<string,mixed>> Public image rows keyed by image id.
 */
function image_model_public_rows_by_ids(array $imageIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return [];
    }
    $rows = [];
    foreach (array_chunk($ids, 200) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = db()->prepare(
            'SELECT * FROM images WHERE id IN ('
                . $placeholders
                . ') AND visibility = ?',
        );
        $stmt->execute(array_merge($chunk, ['public']));
        foreach ($stmt->fetchAll() as $row) {
            $imageId = (int) ($row['id'] ?? 0);
            if ($imageId > 0) {
                $rows[$imageId] = $row;
            }
        }
    }
    return $rows;
}

/**
 * Return existing image identifiers constrained to one gallery while preserving caller order.
 *
 * @param array<int,int|string> $imageIds Candidate identifiers normalized to positive integers.
 * @param int $galleryId Gallery that must own each returned image.
 * @return array<int,int> Existing identifiers in the same order as the input set.
 */
function image_model_existing_ids_for_gallery(
    int $galleryId,
    array $imageIds,
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($galleryId <= 0 || $ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        'SELECT id FROM images WHERE gallery_id = ? AND id IN ('
            . $placeholders
            . ')',
    );
    $stmt->execute(array_merge([$galleryId], $ids));
    $existingMap = array_fill_keys(
        array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)),
        true,
    );
    return array_values(array_filter(
        $ids,
        static fn(int $id): bool => isset($existingMap[$id]),
    ));
}

/**
 * Return relative paths keyed by image id for rows constrained to one gallery.
 *
 * The path query also establishes existence and gallery ownership in one read.
 *
 * @param array<int,int|string> $imageIds Candidate identifiers normalized to positive integers.
 * @param int $galleryId Gallery that must own each returned path.
 * @return array<int,string> Relative paths keyed by image id.
 */
function image_model_relative_paths_for_gallery_ids(
    int $galleryId,
    array $imageIds,
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn (int $id): bool => $id > 0,
    )));
    if ($galleryId <= 0 || $ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        'SELECT id, relative_path FROM images WHERE gallery_id = ? AND id IN ('
            . $placeholders
            . ')',
    );
    $stmt->execute(array_merge([$galleryId], $ids));
    $paths = [];
    foreach ($stmt->fetchAll() as $row) {
        $imageId = (int) ($row['id'] ?? 0);
        if ($imageId > 0) {
            $paths[$imageId] = (string) ($row['relative_path'] ?? '');
        }
    }
    return $paths;
}

/**
 * Return arbitrary image rows keyed by id for one bounded identifier set.
 *
 * @param array<int,int> $imageIds Candidate image identifiers.
 * @return array<int,array<string,mixed>> Image rows keyed by id.
 */
function image_model_rows_by_ids(array $imageIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return [];
    }

    $rows = [];
    foreach (array_chunk($ids, 200) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = db()->prepare(
            'SELECT * FROM images WHERE id IN (' . $placeholders . ')',
        );
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll() as $row) {
            $imageId = (int) ($row['id'] ?? 0);
            if ($imageId > 0) {
                $rows[$imageId] = $row;
            }
        }
    }
    return $rows;
}

/**
 * Apply deterministic upload-session sort orders using precomputed relative-path hashes.
 *
 * @param array<string,int> $sourceIndexByPathHash Source indexes keyed by SHA-256 relative-path hash.
 * @param int $galleryId Gallery containing candidate image rows.
 * @param int $sortBase Starting sort order before source-index offsets are applied.
 * @param string $now Shared SQL timestamp written to changed rows.
 * @return int Number of rows reported as changed.
 */
function image_model_apply_upload_sort_order(
    int $galleryId,
    array $sourceIndexByPathHash,
    int $sortBase,
    string $now,
): int {
    if ($galleryId <= 0 || $sourceIndexByPathHash === []) {
        return 0;
    }

    $select = db()->prepare(
        'SELECT id FROM images WHERE gallery_id = ? AND relative_path_hash = ? LIMIT 1',
    );
    $update = db()->prepare(
        'UPDATE images SET sort_order = ?, updated_at = ? WHERE id = ?',
    );
    $changed = 0;
    foreach ($sourceIndexByPathHash as $pathHash => $sourceIndex) {
        if (
            !is_string($pathHash)
            || preg_match('/^[a-f0-9]{64}$/', $pathHash) !== 1
        ) {
            continue;
        }
        $select->execute([$galleryId, $pathHash]);
        $imageId = (int) ($select->fetchColumn() ?: 0);
        if ($imageId <= 0) {
            continue;
        }
        $sortOrder = $sortBase + (max(0, (int) $sourceIndex) * 10);
        $update->execute([$sortOrder, $now, $imageId]);
        $changed += $update->rowCount() > 0 ? 1 : 0;
    }
    return $changed;
}

/**
 * Return direct image identifiers for selected galleries in stable gallery/image order.
 *
 * @param array<int,int> $galleryIds Gallery identifiers.
 * @return array<int,int> Image identifiers.
 */
function image_model_direct_ids_for_galleries(array $galleryIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $galleryIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        "SELECT id FROM images WHERE gallery_id IN ($placeholders) AND relative_path NOT LIKE '%/%' ORDER BY gallery_id, sort_order, filename",
    );
    $stmt->execute($ids);
    return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
}

/** Return every direct image identifier in stable gallery-folder/image order.
 * @return list<int> Image identifiers ordered by gallery folder, sort order, and filename.
 */
function image_model_all_direct_ids_ordered(): array
{
    $rows = db()
        ->query(
            "SELECT i.id FROM images i JOIN galleries g ON g.id = i.gallery_id WHERE i.relative_path NOT LIKE '%/%' ORDER BY g.folder_path, i.sort_order, i.filename",
        )
        ->fetchAll(\PDO::FETCH_COLUMN);
    return array_map('intval', $rows);
}

/**
 * Insert or update one image row during a trusted gallery migration import.
 *
 * The service has already filtered optional columns through schema policy. This
 * model still validates every column name against the migration persistence
 * allowlist before composing SQL.
 * Inserts explicitly select canonical thumbnail naming; updates preserve the
 * existing naming marker and never import a source installation's marker.
 *
 * @param int $galleryId Target gallery identifier.
 * @param ?int $existingImageId Existing image identifier, or null for insert.
 * @param array<string,mixed> $fields Schema-filtered image metadata.
 * @param string $now Shared SQL timestamp.
 * @return int Persisted image identifier.
 */
function image_model_migration_upsert(
    int $galleryId,
    ?int $existingImageId,
    array $fields,
    string $now,
): int {
    $allowedColumns = [
        'relative_path',
        'relative_path_hash',
        'filename',
        'title',
        'description',
        'description_overlay_json',
        'content_language',
        'width',
        'height',
        'mime_type',
        'file_size',
        'modified_at',
        'checksum_sha256',
        'sort_order',
        'visibility',
        'exif_taken_at',
        'exif_camera_make',
        'exif_camera_model',
        'exif_lens_model',
        'exif_focal_length',
        'exif_aperture',
        'exif_exposure_time',
        'exif_iso',
        'gps_lat',
        'gps_lng',
        'gps_altitude',
        'gps_extracted_at',
        'nsfw_enabled',
        'thumbnail_min_size',
        'thumbnail_max_size',
    ];

    foreach (array_keys($fields) as $column) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported gallery migration image field.',
            );
        }
    }

    if ($existingImageId !== null && $existingImageId > 0) {
        $updateFields = $fields;
        unset(
            $updateFields['relative_path'],
            $updateFields['relative_path_hash'],
        );
        if ($updateFields !== []) {
            $assignments = [];
            $values = [];
            foreach ($updateFields as $column => $value) {
                $assignments[] = $column . ' = ?';
                $values[] = $value;
            }
            $assignments[] = 'updated_at = ?';
            $values[] = $now;
            $values[] = $existingImageId;
            $stmt = db()->prepare(
                'UPDATE images SET '
                    . implode(', ', $assignments)
                    . ' WHERE id = ?',
            );
            $stmt->execute($values);
        }
        return $existingImageId;
    }

    $insertFields = $fields;
    $insertFields['gallery_id'] = $galleryId;
    $insertFields['created_at'] = $now;
    $insertFields['updated_at'] = $now;
    $insertFields['thumbnail_source_identity_version'] = 1;
    $columns = array_keys($insertFields);
    $stmt = db()->prepare(
        'INSERT INTO images ('
            . implode(', ', $columns)
            . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?'))
            . ')',
    );
    $stmt->execute(array_values($insertFields));
    return (int) db()->lastInsertId();
}

/**
 * Read a bounded page of direct editor images without filtering access classes.
 * The authenticated controller owns permission; the ordering matches the legacy
 * gallery list, with id breaking filename ties deterministically.
 * @param int $galleryId Positive gallery identity.
 * @param int $offset Nonnegative row offset.
 * @param int $limit Page size between one and one hundred rows.
 * @return list<array{
 *     id:int|string,
 *     gallery_id:int|string,
 *     relative_path:string,
 *     filename:string,
 *     visibility:string,
 *     sort_order:int|string,
 *     exif_taken_at?:string|null,
 *     title?:string|null,
 *     width?:int|string|null,
 *     height?:int|string|null,
 *     updated_at?:string|null,
 *     modified_at?:string|null,
 *     thumbnail_source_identity_version?:int|string|null,
 *     thumbnail_derivative_version?:int|string|null,
 *     thumbnail_min_size?:int|string|null,
 *     thumbnail_max_size?:int|string|null
 * }>  Stored direct image identities, presentation values and optional
 *     derivative metadata; unprojected persistence fields are preserved for
 *     compatibility.
 */
function image_model_editor_page(int $galleryId, int $offset, int $limit): array
{
    if ($galleryId < 1 || $offset < 0 || $limit < 1 || $limit > 100) {
        throw new InvalidArgumentException('Invalid editor page bounds.');
    }
    $stmt = db()->prepare(
        "SELECT * FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%' ORDER BY sort_order, filename, id LIMIT "
            . $limit
            . ' OFFSET '
            . $offset,
    );
    $stmt->execute([$galleryId]);
    return $stmt->fetchAll();
}

/**
 * Observe direct editor membership and ordering without materializing image rows.
 * Weighted order detects ordinary reordering even when the unweighted sum stays
 * unchanged; this observation is a drift guard, not a database snapshot lock.
 * @param int $galleryId Positive gallery identity.
 * @return array{total:int,revision:string} Direct row count and opaque inventory observation.
 */
function image_model_editor_inventory(int $galleryId): array
{
    $stmt = db()->prepare(
        "SELECT COUNT(*) AS total, COALESCE(MAX(updated_at), '') AS newest,
        COALESCE(SUM(id), 0) AS identities, COALESCE(SUM(id * sort_order), 0) AS ordering
        FROM images WHERE gallery_id = ? AND relative_path NOT LIKE '%/%'",
    );
    $stmt->execute([$galleryId]);
    $row = $stmt->fetch() ?: [];
    return [
        'total' => (int) ($row['total'] ?? 0),
        'revision' => hash('sha256', (string) json_encode($row)),
    ];
}
