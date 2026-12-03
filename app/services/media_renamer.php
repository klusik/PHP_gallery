<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/media_renamer.php
 * Module Type: Service
 *
 * Purpose:
 *   Builds and executes deterministic context-aware image filename rename plans.
 *
 * Responsibilities:
 *   - Generate safe ASCII filenames from gallery context and image order
 *   - Preview physical file renames without changing disk or database state
 *   - Rename originals and generated derivatives with rollback on failure
 *   - Update image database rows and invalidate dependent generated assets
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
 *   2026-08-26
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once __DIR__ . '/gallery_edit_concurrency.php';
require_once __DIR__ . '/media_renamer/preview.php';
require_once __DIR__ . '/media_renamer/reports.php';
require_once __DIR__ . '/media_renamer/candidate_plan.php';

use RuntimeException;
use Throwable;
use function Gallery\Core\normalize_relative_path;
use function Gallery\Core\now_sql;
use function Gallery\Core\path_inside;
use function Gallery\Models\gallery_edit_model_catalogue_revision;
use function Gallery\Models\media_renamer_model_all_gallery_ids;
use function Gallery\Models\media_renamer_model_apply_updates;
use function Gallery\Models\media_renamer_model_delete_download_archives;
use function Gallery\Models\media_renamer_model_download_archives;
use function Gallery\Models\media_renamer_model_existing_gallery_ids;
use function Gallery\Models\media_renamer_model_gallery_rows;
use function Gallery\Models\media_renamer_model_image_gallery_rows;
use function Gallery\Models\media_renamer_model_indexed_paths;
use function Gallery\Models\media_renamer_model_naming_scope;
use const Gallery\Core\MEDIA_RENAMER_PHYSICAL_BATCH_SIZE;

/**
 * Bound collision retries while allocating a same-directory staging path.
 * Type: int.
 * Units: candidate names per source file.
 * Scope: media-renamer filesystem staging.
 * Consumers: media_renamer_staging_path().
 * Rationale: 100 preserves the existing bounded retry budget; full SHA-256
 * names make accidental collisions exceptional without an unbounded loop.
 */
const MEDIA_RENAMER_STAGING_ATTEMPTS = 100;

/**
 * Bound the deterministic filenames generated for a source image.
 * Type: int. Units: candidate filenames. Scope: one image and naming pattern.
 * Consumers: indexed and physical filename selection, numbered name matching.
 * Rationale: 100 retains the existing base name and suffixes _2 through _100.
 */
const MEDIA_RENAMER_FILENAME_ATTEMPTS = 100;

/**
 * Reserve portable filename space for originals and derivative names.
 * Type: int. Units: ASCII bytes. Scope: one generated original filename.
 * Consumers: media_renamer_build_filename(). Rationale: 240 preserves the
 * established filesystem budget without discarding sequence placeholders.
 */
const MEDIA_RENAMER_FILENAME_MAX_BYTES = 240;

/**
 * Retain a meaningful minimum stem under the existing safe extension policy.
 * Type: int. Units: ASCII bytes. Scope: generated filename stems.
 * Consumers: media_renamer_build_filename(). Rationale: 16 preserves the
 * original minimum and leaves room for an identity-preserving digest fallback.
 */
const MEDIA_RENAMER_STEM_MIN_BYTES = 16;

/**
 * Preserve identity when literal/repeated-token patterns cannot otherwise fit.
 * Type: int. Units: hexadecimal characters. Scope: overlong literal stems.
 * Consumers: media_renamer_pattern_stem(). Rationale: 12 retains 48 digest
 * bits within the minimum stem; ordinary sequence patterns keep actual digits.
 */
const MEDIA_RENAMER_STEM_DIGEST_CHARS = 12;

/**
 * Return gallery rows with direct-image counts for the site-wide renamer UI.
 *
 * @param bool $hideEmptyGalleries Whether galleries with no direct images are
 *     excluded; defaults to false and retains empty galleries.
 * @return list<array<string,mixed>&array{id:int|string,title:string,folder_path:string,direct_image_count:int|string}> Gallery rows with direct-image counts in stable filesystem order.
 */
function media_renamer_gallery_rows(bool $hideEmptyGalleries = false): array
{
    return media_renamer_model_gallery_rows($hideEmptyGalleries);
}

/**
 * Return every gallery id in stable filesystem order.
 *
 * @param bool $hideEmptyGalleries Hide empty galleries value.
 * @return array<int> Structured result data for the caller.
 */
function media_renamer_all_gallery_ids(bool $hideEmptyGalleries = false): array
{
    return media_renamer_model_all_gallery_ids($hideEmptyGalleries);
}

/**
 * Add pending-rename counts to gallery rows and optionally keep only galleries with rename candidates.
 *
 * Availability is intentionally database-only. The preview and apply workflows still build full
 * safety plans with filesystem checks, but this lightweight count keeps the on-demand admin filter
 * fast for large galleries where the database is the canonical media index.
 *
 * @param array<int,array<string,mixed>> $galleryRows Gallery rows value.
 * @param string $pattern Pattern value.
 * @param bool $hideWithoutRenameCandidates Hide without rename candidates value.
 * @return array{rows:array<int,array<string,mixed>>,availability:array<int,array<string,int>>} Structured result data for the caller.
 */
function media_renamer_gallery_rows_with_rename_availability(
    array $galleryRows,
    string $pattern = '',
    bool $hideWithoutRenameCandidates = false,
): array {
    $rows = [];
    $galleryIds = [];
    $pattern = media_renamer_normalize_pattern($pattern);

    foreach ($galleryRows as $galleryRow) {
        $galleryId = (int) ($galleryRow['id'] ?? 0);
        if ($galleryId > 0) {
            $galleryIds[] = $galleryId;
        }
    }

    $availability = media_renamer_availability_for_gallery_ids(
        $galleryIds,
        $pattern,
    );

    foreach ($galleryRows as $galleryRow) {
        $galleryId = (int) ($galleryRow['id'] ?? 0);
        if ($galleryId <= 0) {
            continue;
        }

        $counts = (array) ($availability[$galleryId] ?? []);
        $renameCount = (int) ($counts['rename_count'] ?? 0);
        $warningCount = (int) ($counts['warning_count'] ?? 0);

        if ($hideWithoutRenameCandidates && $renameCount <= 0) {
            continue;
        }

        $galleryRow['rename_candidate_count'] = $renameCount;
        $galleryRow['rename_warning_count'] = $warningCount;
        $rows[] = $galleryRow;
    }

    return [
        'rows' => $rows,
        'availability' => $availability,
    ];
}

/**
 * Return pending-rename availability counts for selected gallery ids.
 *
 * This function is used by the admin "Check availability" button and must not touch
 * the filesystem. Full previews and physical rename actions use media_renamer_plan_for_gallery().
 *
 * @param array<int|string> $galleryIds Gallery ids value.
 * @param string $pattern Pattern value.
 * @return array<int,array<string,int>> Structured result data for the caller.
 */
function media_renamer_availability_for_gallery_ids(
    array $galleryIds,
    string $pattern = '',
): array {
    $availability = [];
    $pattern = media_renamer_normalize_pattern($pattern);

    foreach (media_renamer_existing_gallery_ids($galleryIds) as $galleryId) {
        try {
            $availability[$galleryId] = media_renamer_db_availability_for_gallery(
                $galleryId,
                $pattern,
            );
        } catch (Throwable $exception) {
            $availability[$galleryId] = [
                'rename_count' => 0,
                'warning_count' => 1,
            ];
        }
    }

    return $availability;
}

/**
 * Count pending renames for one gallery using only indexed database state.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $pattern Pattern value.
 * @return array{rename_count:int,warning_count:int} Availability counts for the admin filter.
 */
function media_renamer_db_availability_for_gallery(
    int $galleryId,
    string $pattern = '',
): array {
    $gallery = find_gallery($galleryId, true);
    if (!$gallery) {
        throw new RuntimeException(t(
            'admin.media_renamer.error_gallery_missing',
            'Gallery was not found.',
        ));
    }

    $images = gallery_images($galleryId, false);
    $pattern = media_renamer_normalize_pattern($pattern);
    $contextBase = media_renamer_gallery_context_base($gallery);
    $selectedImageIds = array_fill_keys(
        array_map(static fn(array $image): int => (int) $image['id'], $images),
        true,
    );
    $indexedRelativePathImageIds =
        media_renamer_indexed_relative_path_image_ids($galleryId);
    $usedTargetPaths = [];
    $renameCount = 0;
    $warningCount = 0;
    $sequence = 1;

    foreach ($images as $image) {
        $oldRelativePath = normalize_relative_path(
            (string) ($image['relative_path'] ?? ''),
        );
        $oldFilename = (string) (
            $image['filename'] ?? basename($oldRelativePath)
        );
        $warnings = [];

        if ($oldRelativePath === '' || str_contains($oldRelativePath, '/')) {
            $warningCount++;
            $sequence++;
            continue;
        }

        $target = media_renamer_unique_target_from_database(
            $gallery,
            $image,
            $contextBase,
            $pattern,
            $sequence,
            media_renamer_safe_extension($oldFilename),
            $selectedImageIds,
            $indexedRelativePathImageIds,
            $usedTargetPaths,
            $warnings,
        );

        if ($target === null) {
            $warningCount++;
            $sequence++;
            continue;
        }

        if ($oldRelativePath !== (string) ($target['relative_path'] ?? '')) {
            $renameCount++;
        }

        $warningCount += count($warnings);
        $sequence++;
    }

    return [
        'rename_count' => $renameCount,
        'warning_count' => $warningCount,
    ];
}

/**
 * Return indexed image paths for a gallery keyed by comparable relative path.
 *
 * @param int $galleryId Gallery identifier.
 * @return array<string,int> Image ids keyed by normalized relative path.
 */
function media_renamer_indexed_relative_path_image_ids(int $galleryId): array
{
    $paths = [];

    foreach (media_renamer_model_indexed_paths($galleryId) as $image) {
        $relativePath = normalize_relative_path(
            (string) ($image['relative_path'] ?? ''),
        );
        if ($relativePath === '') {
            continue;
        }
        $paths[media_renamer_path_key($relativePath)] = (int) (
            $image['id'] ?? 0
        );
    }

    return $paths;
}

/**
 * Find a safe target filename by checking planned names and database-indexed paths only.
 *
 * An indexed name with an exact generated collision suffix is a valid result
 * of the same pattern and sequence. It does not need a new preview proposal.
 *
 * @param array{id:int|string,title?:string,folder_path:string,...} $gallery Gallery identity and naming context.
 * @param array{id:int|string,relative_path:string,filename?:string,title?:?string,...} $image Indexed image and naming fields.
 * @param string $contextBase Expanded gallery text.
 * @param string $pattern Requested filename pattern.
 * @param int $sequence Image position in the gallery.
 * @param string $extension Sanitized source extension.
 * @param array<int,bool> $selectedImageIds IDs of images available for planning.
 * @param array<string,int> $indexedRelativePathImageIds Database-indexed image ids keyed by relative path.
 * @param array<string,int> $usedTargetPaths Planned target paths keyed by relative path.
 * @param list<string> $warnings Receives an adjustment note when a new suffix is allocated.
 * @return array{filename:string,relative_path:string}|null Matching or available
 *     relative filename, or null when the allocation budget is exhausted.
 */
function media_renamer_unique_target_from_database(
    array $gallery,
    array $image,
    string $contextBase,
    string $pattern,
    int $sequence,
    string $extension,
    array $selectedImageIds,
    array $indexedRelativePathImageIds,
    array &$usedTargetPaths,
    array &$warnings,
): ?array {
    $imageId = (int) ($image['id'] ?? 0);
    $existing = media_renamer_matching_numbered_filename(
        $gallery, $image, $contextBase, $pattern, $sequence, $extension,
    );
    if ($existing !== null) {
        $existingKey = media_renamer_path_key($existing);
        if (($indexedRelativePathImageIds[$existingKey] ?? null) === $imageId
            && !isset($usedTargetPaths[$existingKey])) {
            $usedTargetPaths[$existingKey] = $imageId;
            return ['filename' => $existing, 'relative_path' => $existing];
        }
    }

    $collisionCount = 0;
    for ($suffix = 0; $suffix < MEDIA_RENAMER_FILENAME_ATTEMPTS; $suffix++) {
        $filename = media_renamer_build_filename(
            $contextBase,
            $sequence,
            $extension,
            $suffix,
            $pattern,
            $gallery,
            $image,
        );
        $relativePath = $filename;
        $targetKey = media_renamer_path_key($relativePath);

        if (isset($usedTargetPaths[$targetKey])) {
            $collisionCount++;
            continue;
        }

        $conflictImageId = (int) (
            $indexedRelativePathImageIds[$targetKey] ?? 0
        );
        if (
            $conflictImageId > 0
            && $conflictImageId !== $imageId
            && !isset($selectedImageIds[$conflictImageId])
        ) {
            $collisionCount++;
            continue;
        }

        $usedTargetPaths[$targetKey] = $imageId;
        if ($collisionCount > 0 || $suffix > 0) {
            $warnings[] = t(
                'admin.media_renamer.warning_collision_adjusted',
                'The preferred filename was already occupied, so a deterministic suffix was added.',
            );
        }
        return ['filename' => $filename, 'relative_path' => $relativePath];
    }

    return null;
}

/**
 * Add previously checked pending-rename counts to gallery rows and optionally filter them.
 *
 * @param array<int,array<string,mixed>> $galleryRows Gallery rows value.
 * @param array<int,array<string,int>> $availability Availability value.
 * @param bool $hideWithoutRenameCandidates Hide without rename candidates value.
 * @return array<int,array<string,mixed>> Structured result data for the caller.
 */
function media_renamer_gallery_rows_with_submitted_availability(
    array $galleryRows,
    array $availability,
    bool $hideWithoutRenameCandidates = false,
): array {
    $rows = [];

    foreach ($galleryRows as $galleryRow) {
        $galleryId = (int) ($galleryRow['id'] ?? 0);
        $counts = (array) ($availability[$galleryId] ?? []);
        $renameCount = (int) ($counts['rename_count'] ?? 0);
        $warningCount = (int) ($counts['warning_count'] ?? 0);

        if ($hideWithoutRenameCandidates && $renameCount <= 0) {
            continue;
        }

        $galleryRow['rename_candidate_count'] = $renameCount;
        $galleryRow['rename_warning_count'] = $warningCount;
        $rows[] = $galleryRow;
    }

    return $rows;
}

/**
 * Filter gallery ids to galleries that still have at least one pending rename candidate.
 *
 * @param array<int|string> $galleryIds Gallery ids value.
 * @param string $pattern Pattern value.
 * @return array<int> Structured result data for the caller.
 */
function media_renamer_gallery_ids_with_pending_renames(
    array $galleryIds,
    string $pattern = '',
): array {
    $filtered = [];
    $availability = media_renamer_availability_for_gallery_ids(
        $galleryIds,
        $pattern,
    );

    foreach (media_renamer_existing_gallery_ids($galleryIds) as $galleryId) {
        $counts = (array) ($availability[$galleryId] ?? []);
        if ((int) ($counts['rename_count'] ?? 0) > 0) {
            $filtered[] = $galleryId;
        }
    }

    return $filtered;
}

/**
 * Normalize requested gallery ids to existing galleries only.
 *
 * @param array<int|string> $galleryIds Gallery ids value.
 * @return array<int> Structured result data for the caller.
 */
function media_renamer_existing_gallery_ids(array $galleryIds): array
{
    return media_renamer_model_existing_gallery_ids($galleryIds);
}

/**
 * Build database-only summary previews without inspecting physical files.
 *
 * @param array<int|string> $galleryIds Gallery ids value.
 * @param string $pattern Pattern value.
 * @return list<array{gallery:array{id:int|string,title?:string,folder_path:string,...},items:list<array{gallery_id:int,image_id:int,old_relative_path:string,new_relative_path:string,status:string,warnings:list<string>,can_rename:bool}>,summary:array{total:int,rename:int,already_matches:int,missing:int,collision:int,skipped:int,warnings:int},context_base:string,pattern:string,selected_image_ids:list<int>,preview_only:bool,candidate_image_ids:list<int>,next_offset:?int}> Compact UI plans; physical execution owns its separate fresh safety plan.
 */
function media_renamer_plans_for_galleries(
    array $galleryIds,
    string $pattern = '',
): array {
    $plans = [];
    foreach (media_renamer_existing_gallery_ids($galleryIds) as $galleryId) {
        $plans[] = media_renamer_database_preview($galleryId, $pattern);
    }
    return $plans;
}

/**
 * Build a complete dry-run rename plan for one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $pattern Pattern value.
 * @return array<string,mixed> Structured result data for the caller.
 */
function media_renamer_plan_for_gallery(
    int $galleryId,
    string $pattern = '',
): array {
    return media_renamer_plan_for_gallery_selection($galleryId, [], $pattern);
}

/**
 * Build one media-renamer plan for a bounded image selection while preserving
 * sequence numbers from the complete gallery order.
 *
 * Non-selected images are treated as fixed occupied files. This distinction is
 * essential for upload-time auto-renaming: a batch containing only newly
 * uploaded rows must never plan as if every older gallery image will be staged
 * and moved in the same transaction.
 * Files already named by the pattern count toward the result even when their
 * unchanged paths are omitted from the detail rows.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,int|string> $imageIds Selected image ids. Empty means all images.
 * @param string $pattern Pattern value.
 * @param array<int,int> $sequenceByImageId Frozen positive positions from apply preparation; empty retains classic complete-gallery numbering.
 * @return array{gallery:array{id:int|string,folder_path:string,title?:string,...},items:list<array{gallery_id:int,image_id:int,old_relative_path:string,new_relative_path:string,status:string,warnings:list<string>,can_rename:bool,...}>,summary:array{total:int,rename:int,already_matches:int,missing:int,collision:int,skipped:int,warnings:int},context_base:string,pattern:string,selected_image_ids:list<int>,requested_sequences:array<int,int>} Fresh physical safety plan and its exact original position map.
 * @throws RuntimeException When the gallery is unavailable or the frozen
 *     selection no longer matches its direct indexed originals.
 */
function media_renamer_plan_for_gallery_selection(
    int $galleryId,
    array $imageIds = [],
    string $pattern = '',
    array $sequenceByImageId = [],
): array {
    $gallery = find_gallery($galleryId, true);
    if (!$gallery) {
        throw new RuntimeException(t(
            'admin.media_renamer.error_gallery_missing',
            'Gallery was not found.',
        ));
    }

    $images = gallery_images($galleryId, false);
    $requestedIds = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    $selectAll = $requestedIds === [];
    $selectedImageIds = $selectAll
        ? array_fill_keys(
            array_map(
                static fn(array $image): int => (int) $image['id'],
                $images,
            ),
            true,
        )
        : array_fill_keys($requestedIds, true);
    $selectedImages = $selectAll
        ? $images
        : array_values(array_filter(
            $images,
            static fn(array $image): bool => isset(
                $selectedImageIds[(int) ($image['id'] ?? 0)],
            ),
        ));

    if ($sequenceByImageId !== [] && (count($selectedImages) !== count($requestedIds)
        || count($sequenceByImageId) !== count($requestedIds)
        || count(array_unique($sequenceByImageId)) !== count($sequenceByImageId))) {
        throw new RuntimeException('Frozen rename positions must cover the exact selection.');
    }
    foreach ($sequenceByImageId as $imageId => $fixedSequence) {
        if (!isset($selectedImageIds[$imageId]) || !is_int($fixedSequence) || $fixedSequence <= 0) {
            throw new RuntimeException('Invalid frozen rename sequence.');
        }
    }

    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    $pattern = media_renamer_normalize_pattern($pattern);
    $contextBase = media_renamer_gallery_context_base($gallery);
    // Only selected sources are considered movable. Files and derivatives owned
    // by non-selected images remain hard collision boundaries for this batch.
    $currentFileKeys = media_renamer_current_file_keys(
        $selectedImages,
        $gallery,
    );
    $usedTargetPaths = [];
    $items = [];
    $hiddenMatches = 0;
    $sequence = 1;

    foreach ($images as $image) {
        $imageId = (int) ($image['id'] ?? 0);
        if ($selectAll || isset($selectedImageIds[$imageId])) {
            $item = media_renamer_plan_item(
                $gallery,
                $galleryRoot,
                $contextBase,
                $pattern,
                $image,
                $sequenceByImageId[$imageId] ?? $sequence,
                $selectedImageIds,
                $currentFileKeys,
                $usedTargetPaths,
            );
            if (media_renamer_plan_item_is_hidden_noop($item)) {
                $hiddenMatches++;
            } else {
                $items[] = $item;
            }
        }
        $sequence++;
    }

    $summary = media_renamer_summarize_items($items);
    $summary['total'] += $hiddenMatches;
    $summary['already_matches'] += $hiddenMatches;
    return [
        'gallery' => $gallery,
        'items' => $items,
        'summary' => $summary,
        'context_base' => $contextBase,
        'pattern' => $pattern,
        // Capture the exact semantic selection, including hidden no-op images.
        // An empty stored selection must never later expand to newly added rows.
        'selected_image_ids' => array_map(
            'intval',
            array_keys($selectedImageIds),
        ),
        'requested_sequences' => $sequenceByImageId,
    ];
}

/**
 * Return true for no-op rows that should stay out of previews and apply details.
 *
 * Already-renamed files are intentionally treated as invisible no-ops. This keeps
 * repeated preview/apply runs focused only on files that still need a physical
 * rename or require operator attention, while the deterministic sequence still
 * advances according to the gallery image order.
 *
 * @param array{status?:string,warnings?:list<string>,can_rename?:bool} $item Planned image outcome fields used to recognize an invisible no-op.
 * @return bool True when the condition matches.
 */
function media_renamer_plan_item_is_hidden_noop(array $item): bool
{
    return (
        (string) ($item['status'] ?? '') === 'already_matches'
            && empty($item['warnings'])
            && empty($item['can_rename'])
    );
}

/**
 * Build one row inside a dry-run plan.
 *
 * @param array<string,mixed> $gallery Gallery row providing identity, folder and title.
 * @param string $galleryRoot Gallery root value.
 * @param string $contextBase Context base value.
 * @param string $pattern Pattern value.
 * @param array<string,mixed> $image Image row providing identity, filename, path and title.
 * @param int $sequence Sequence value.
 * @param array<int,bool> $selectedImageIds Selected image ids value.
 * @param array<string,bool> $currentFileKeys Current file keys value.
 * @param array<string,int> $usedTargetPaths Used target paths filesystem path.
 * @return array{gallery_id:int,image_id:int,image:array<string,mixed>,target_image:array<string,mixed>,old_relative_path:string,old_filename:string,new_relative_path:string,new_filename:string,status:string,warnings:list<string>,can_rename:bool} Dry-run outcome for one image.
 */
function media_renamer_plan_item(
    array $gallery,
    string $galleryRoot,
    string $contextBase,
    string $pattern,
    array $image,
    int $sequence,
    array $selectedImageIds,
    array $currentFileKeys,
    array &$usedTargetPaths,
): array {
    $oldRelativePath = normalize_relative_path(
        (string) ($image['relative_path'] ?? ''),
    );
    $oldFilename = (string) ($image['filename'] ?? basename($oldRelativePath));
    $warnings = [];

    if ($oldRelativePath === '' || str_contains($oldRelativePath, '/')) {
        return media_renamer_item_result(
            $gallery,
            $image,
            $oldRelativePath,
            $oldFilename,
            '',
            '',
            'skipped',
            [t(
                'admin.media_renamer.warning_nested_path',
                'Only direct image files in the gallery folder are renamed.',
            )],
            false,
        );
    }

    $sourcePath = image_abs_path($image, $gallery);
    if (!thumbnail_path_inside_existing_gallery($galleryRoot, $sourcePath)) {
        return media_renamer_item_result(
            $gallery,
            $image,
            $oldRelativePath,
            $oldFilename,
            '',
            '',
            'skipped',
            [t(
                'admin.media_renamer.warning_source_outside_gallery',
                'Source file is outside the gallery folder.',
            )],
            false,
        );
    }

    if (!is_file($sourcePath)) {
        return media_renamer_item_result(
            $gallery,
            $image,
            $oldRelativePath,
            $oldFilename,
            '',
            '',
            'missing',
            [t(
                'admin.media_renamer.warning_missing_file',
                'Source file is missing on disk.',
            )],
            false,
        );
    }

    $extension = media_renamer_safe_extension($oldFilename);
    $target = media_renamer_unique_target(
        $gallery,
        $galleryRoot,
        $image,
        $contextBase,
        $pattern,
        $sequence,
        $extension,
        $selectedImageIds,
        $currentFileKeys,
        $usedTargetPaths,
        $warnings,
    );
    if ($target === null) {
        return media_renamer_item_result(
            $gallery,
            $image,
            $oldRelativePath,
            $oldFilename,
            '',
            '',
            'collision',
            array_merge($warnings, [t(
                'admin.media_renamer.warning_no_collision_free_target',
                'No safe collision-free target filename could be found.',
            )]),
            false,
        );
    }

    $newFilename = $target['filename'];
    $newRelativePath = $target['relative_path'];
    $targetPath = $galleryRoot . DIRECTORY_SEPARATOR . $newFilename;
    if (!thumbnail_path_inside_existing_gallery($galleryRoot, $targetPath)) {
        return media_renamer_item_result(
            $gallery,
            $image,
            $oldRelativePath,
            $oldFilename,
            $newRelativePath,
            $newFilename,
            'collision',
            [t(
                'admin.media_renamer.warning_target_outside_gallery',
                'Generated target path is outside the gallery folder.',
            )],
            false,
        );
    }

    if ($oldRelativePath === $newRelativePath) {
        return media_renamer_item_result(
            $gallery,
            $image,
            $oldRelativePath,
            $oldFilename,
            $newRelativePath,
            $newFilename,
            'already_matches',
            $warnings,
            false,
        );
    }

    return media_renamer_item_result(
        $gallery,
        $image,
        $oldRelativePath,
        $oldFilename,
        $newRelativePath,
        $newFilename,
        'rename',
        $warnings,
        true,
    );
}

/**
 * Return a normalized plan row.
 *
 * @param array<string,mixed> $gallery Gallery row supplying its ID.
 * @param array<string,mixed> $image Original image row, copied into target_image when no target is planned.
 * @param string $oldRelativePath Old relative path filesystem path.
 * @param string $oldFilename Old filename value.
 * @param string $newRelativePath New relative path filesystem path.
 * @param string $newFilename New filename value.
 * @param string $status Status value.
 * @param list<string> $warnings Human-readable reasons attached to this outcome.
 * @param bool $canRename Can rename value.
 * @return array{gallery_id:int,image_id:int,image:array<string,mixed>,target_image:array<string,mixed>,old_relative_path:string,old_filename:string,new_relative_path:string,new_filename:string,status:string,warnings:list<string>,can_rename:bool} Normalized planned result row.
 */
function media_renamer_item_result(
    array $gallery,
    array $image,
    string $oldRelativePath,
    string $oldFilename,
    string $newRelativePath,
    string $newFilename,
    string $status,
    array $warnings,
    bool $canRename,
): array {
    $targetImage = $image;
    if ($newRelativePath !== '') {
        $targetImage['relative_path'] = $newRelativePath;
        $targetImage['relative_path_hash'] = hash('sha256', $newRelativePath);
        $targetImage['filename'] = $newFilename;
    }

    return [
        'gallery_id' => (int) ($gallery['id'] ?? 0),
        'image_id' => (int) ($image['id'] ?? 0),
        'image' => $image,
        'target_image' => $targetImage,
        'old_relative_path' => $oldRelativePath,
        'old_filename' => $oldFilename,
        'new_relative_path' => $newRelativePath,
        'new_filename' => $newFilename,
        'status' => $status,
        'warnings' => array_values(array_filter(
            array_map('strval', $warnings),
            static fn(string $warning): bool => trim($warning) !== '',
        )),
        'can_rename' => $canRename,
    ];
}

/**
 * Find a safe target filename for one image and reserve it inside the plan.
 *
 * Retain a compatible numbered name only for a source already verified by
 * the caller. New targets still require ownership and derivative checks.
 *
 * @param array{id:int|string,title?:string,folder_path:string,...} $gallery Gallery identity and naming context.
 * @param string $galleryRoot Verified physical location of this gallery.
 * @param array{id:int|string,relative_path:string,filename?:string,title?:?string,...} $image Indexed image with a verified direct source file.
 * @param string $contextBase Expanded gallery text.
 * @param string $pattern Requested filename pattern.
 * @param int $sequence Current or frozen position for this image.
 * @param string $extension Sanitized source extension.
 * @param array<int,bool> $selectedImageIds Images admitted to the physical batch.
 * @param array<string,bool> $currentFileKeys Selected source and derivative paths.
 * @param array<string,int> $usedTargetPaths Reserved absolute target keys and owner IDs.
 * @param list<string> $warnings Receives an adjustment note when a new suffix is allocated.
 * @return array{filename:string,relative_path:string}|null Matching or available
 *     relative filename, or null when every candidate is blocked.
 */
function media_renamer_unique_target(
    array $gallery,
    string $galleryRoot,
    array $image,
    string $contextBase,
    string $pattern,
    int $sequence,
    string $extension,
    array $selectedImageIds,
    array $currentFileKeys,
    array &$usedTargetPaths,
    array &$warnings,
): ?array {
    $imageId = (int) ($image['id'] ?? 0);
    $existing = media_renamer_matching_numbered_filename(
        $gallery, $image, $contextBase, $pattern, $sequence, $extension,
    );
    if ($existing !== null) {
        $existingKey = media_renamer_path_key(
            $galleryRoot . DIRECTORY_SEPARATOR . $existing,
        );
        if (isset($currentFileKeys[$existingKey])
            && !isset($usedTargetPaths[$existingKey])) {
            $usedTargetPaths[$existingKey] = $imageId;
            return ['filename' => $existing, 'relative_path' => $existing];
        }
    }

    $collisionCount = 0;
    for ($suffix = 0; $suffix < MEDIA_RENAMER_FILENAME_ATTEMPTS; $suffix++) {
        $filename = media_renamer_build_filename(
            $contextBase,
            $sequence,
            $extension,
            $suffix,
            $pattern,
            $gallery,
            $image,
        );
        $relativePath = $filename;
        $targetPath = $galleryRoot . DIRECTORY_SEPARATOR . $filename;
        $targetKey = media_renamer_path_key($targetPath);

        if (isset($usedTargetPaths[$targetKey])) {
            $collisionCount++;
            continue;
        }

        $conflict = find_image_by_path((int) $gallery['id'], $relativePath);
        if (
            $conflict
            && (int) ($conflict['id'] ?? 0) !== $imageId
            && !isset($selectedImageIds[(int) $conflict['id']])
        ) {
            $collisionCount++;
            continue;
        }

        if (file_exists($targetPath) && !isset($currentFileKeys[$targetKey])) {
            $collisionCount++;
            continue;
        }

        $targetImage = $image;
        $targetImage['relative_path'] = $relativePath;
        $targetImage['filename'] = $filename;
        if (media_renamer_target_derivative_conflicts(
            $image,
            $targetImage,
            $gallery,
            $currentFileKeys,
        )) {
            $collisionCount++;
            continue;
        }

        $usedTargetPaths[$targetKey] = $imageId;
        if ($collisionCount > 0 || $suffix > 0) {
            $warnings[] = t(
                'admin.media_renamer.warning_collision_adjusted',
                'The preferred filename was already occupied, so a deterministic suffix was added.',
            );
        }
        return ['filename' => $filename, 'relative_path' => $relativePath];
    }

    return null;
}

/**
 * Return true when generated target derivative paths would overwrite stale files.
 *
 * @param array<string,mixed> $sourceImage Original image row.
 * @param array<string,mixed> $targetImage Candidate image row with its proposed path.
 * @param array<string,mixed> $gallery Gallery row used to resolve derivative paths.
 * @param array<string,bool> $currentFileKeys Current file keys value.
 * @return bool True when the condition matches.
 */
function media_renamer_target_derivative_conflicts(
    array $sourceImage,
    array $targetImage,
    array $gallery,
    array $currentFileKeys,
): bool {
    foreach (thumbnail_sizes() as $size) {
        foreach (['jpg', 'webp'] as $format) {
            $targetPath = thumbnail_abs_path(
                $targetImage,
                $gallery,
                (int) $size,
                $format,
            );
            $targetKey = media_renamer_path_key($targetPath);
            if (
                file_exists($targetPath)
                && !isset($currentFileKeys[$targetKey])
            ) {
                return true;
            }
        }
    }

    if (
        function_exists('Gallery\\Services\\image_uses_dng_display_derivatives')
        && image_uses_dng_display_derivatives($sourceImage)
    ) {
        $targetPath = dng_display_master_abs_path(
            $targetImage,
            $gallery,
            false,
        );
        $targetKey = media_renamer_path_key($targetPath);
        if (file_exists($targetPath) && !isset($currentFileKeys[$targetKey])) {
            return true;
        }
    }

    return false;
}

/**
 * Return current original and derivative file keys for selected images.
 *
 * @param array<int,array<string,mixed>> $images Images value.
 * @param array<string,mixed> $gallery Gallery row used to resolve original and derivative paths.
 * @return array<string,bool> Normalized absolute file path keys occupied by the selected images and their derivatives.
 */
function media_renamer_current_file_keys(array $images, array $gallery): array
{
    $keys = [];
    foreach ($images as $image) {
        try {
            $keys[media_renamer_path_key(image_abs_path(
                $image,
                $gallery,
            ))] = true;
            foreach (thumbnail_sizes() as $size) {
                foreach (['jpg', 'webp'] as $format) {
                    $keys[media_renamer_path_key(thumbnail_abs_path(
                        $image,
                        $gallery,
                        (int) $size,
                        $format,
                    ))] = true;
                }
            }
            if (
                function_exists(
                    'Gallery\\Services\\image_uses_dng_display_derivatives',
                )
                && image_uses_dng_display_derivatives($image)
            ) {
                $keys[media_renamer_path_key(dng_display_master_abs_path(
                    $image,
                    $gallery,
                    false,
                ))] = true;
            }
        } catch (Throwable) {
        }
    }
    return $keys;
}

/**
 * Return a platform-aware comparable key for a filesystem path.
 *
 * @param string $path Filesystem path.
 * @return string Text result for the caller.
 */
function media_renamer_path_key(string $path): string
{
    $normalized = function_exists(
        'Gallery\\Services\\gallery_normalize_filesystem_path',
    )
        ? gallery_normalize_filesystem_path($path)
        : str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($normalized) : $normalized;
}

/**
 * Build the normalized automatic filename context from the gallery hierarchy and title.
 *
 * Parent folders remain part of the context, while the current gallery leaf uses the
 * display title when one is available. This keeps the default automatic naming stable
 * for normally created galleries, where folder name and title describe the same leaf,
 * and makes a later gallery-title rename visible to availability checks and dry runs.
 *
 * @param array<string,mixed> $gallery Gallery row supplying the folder path and optional title.
 * @return string Text result for the caller.
 */
function media_renamer_gallery_context_base(array $gallery): string
{
    $folderPath = normalize_relative_path(
        (string) ($gallery['folder_path'] ?? ''),
    );
    $segments = $folderPath !== '' ? explode('/', $folderPath) : [];
    $title = media_renamer_ascii_slug((string) ($gallery['title'] ?? ''));

    if ($title !== '') {
        if ($segments) {
            array_pop($segments);
        }
        $parentPath = media_renamer_ascii_slug(implode('_', $segments));
        return $parentPath !== '' ? $parentPath . '_' . $title : $title;
    }

    $pathBase = media_renamer_gallery_path_base($gallery);
    return $pathBase !== '' ? $pathBase : 'gallery';
}

/**
 * Build the normalized physical gallery path placeholder value.
 *
 * This remains separate from the automatic filename context so an explicit
 * {gallery_path} custom pattern continues to mean the actual on-disk hierarchy.
 *
 * @param array<string,mixed> $gallery Gallery row supplying the folder path and optional title.
 * @return string Text result for the caller.
 */
function media_renamer_gallery_path_base(array $gallery): string
{
    $folderPath = normalize_relative_path(
        (string) ($gallery['folder_path'] ?? ''),
    );
    return media_renamer_ascii_slug(str_replace('/', '_', $folderPath));
}

/**
 * Convert text into a lowercase ASCII underscore identifier usable in filenames.
 *
 * @param string $value Value to process.
 * @return string Text result for the caller.
 */
function media_renamer_ascii_slug(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($converted) && $converted !== '') {
            $value = $converted;
        }
    }

    $value = strtolower($value);
    $value = str_replace(['/', '\\'], '_', $value);
    $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? '';
    $value = trim($value, '_');
    $value = preg_replace('/_+/', '_', $value) ?? '';
    return $value;
}

/**
 * Preserve the source extension while keeping the final suffix filesystem-safe.
 *
 * @param string $filename Filename value.
 * @return string Text result for the caller.
 */
function media_renamer_safe_extension(string $filename): string
{
    $extension = (string) pathinfo($filename, PATHINFO_EXTENSION);
    $extension = preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? '';
    return $extension !== '' ? $extension : 'jpg';
}

/**
 * Return the default wildcard pattern used by the renamer UI.
 *
 * @return string Text result for the caller.
 */
function media_renamer_default_pattern(): string
{
    return '{gallery_context}_{seq4}';
}

/**
 * Normalize a submitted wildcard pattern while preserving its placeholders.
 *
 * @param string $pattern Pattern value.
 * @return string Text result for the caller.
 */
function media_renamer_normalize_pattern(string $pattern): string
{
    $pattern = trim($pattern);
    return $pattern !== '' ? $pattern : media_renamer_default_pattern();
}

/**
 * Render a short readable list of wildcard placeholders for the admin UI.
 *
 * @return string Text result for the caller.
 */
function media_renamer_pattern_help_text(): string
{
    return '{gallery_context}, {gallery_path}, {gallery_title}, {photo_title}, {old_name}, {old_stem}, {image_id}, {seq}, {seq2}, {seq3}, {seq4}, {seq5}';
}

/**
 * Build the target filename stem from a wildcard pattern.
 *
 * @param string $pattern Pattern value.
 * @param string $contextBase Context base value.
 * @param int $sequence Sequence value.
 * @param array{id?:int|string,title?:string,folder_path?:string,...} $gallery Gallery naming context.
 * @param array{id?:int|string,title?:string,filename?:string,relative_path?:string,...} $image Image naming context.
 * @param ?int $maxBytes Optional ASCII byte budget; null preserves full expansion.
 * @return string Expanded ASCII stem; descriptive text is shortened before
 *     numeric identity tokens when a budget is provided.
 */
function media_renamer_pattern_stem(
    string $pattern,
    string $contextBase,
    int $sequence,
    array $gallery,
    array $image,
    ?int $maxBytes = null,
): string {
    $pattern = media_renamer_normalize_pattern($pattern);
    $oldFilename = (string) (
        $image['filename'] ?? basename((string) ($image['relative_path'] ?? ''))
    );
    $oldStem = (string) pathinfo($oldFilename, PATHINFO_FILENAME);
    $photoTitle = trim((string) ($image['title'] ?? ''));
    $galleryTitle = trim((string) ($gallery['title'] ?? ''));
    $replacements = [
        '{gallery_context}' => $contextBase,
        '{gallery_path}' => media_renamer_gallery_path_base($gallery),
        '{gallery_title}' => media_renamer_ascii_slug($galleryTitle),
        '{photo_title}' => media_renamer_ascii_slug($photoTitle),
        '{old_name}' => media_renamer_ascii_slug($oldFilename),
        '{old_stem}' => media_renamer_ascii_slug($oldStem),
        '{image_id}' => (string) max(0, (int) ($image['id'] ?? 0)),
        '{seq}' => (string) max(1, $sequence),
        '{seq2}' => str_pad((string) max(1, $sequence), 2, '0', STR_PAD_LEFT),
        '{seq3}' => str_pad((string) max(1, $sequence), 3, '0', STR_PAD_LEFT),
        '{seq4}' => str_pad((string) max(1, $sequence), 4, '0', STR_PAD_LEFT),
        '{seq5}' => str_pad((string) max(1, $sequence), 5, '0', STR_PAD_LEFT),
    ];

    $stem = media_renamer_ascii_slug(strtr($pattern, $replacements));
    if ($stem === '') {
        // Apply the supported default before fitting, so an empty expansion
        // cannot bypass the filename budget through its fallback context.
        $pattern = media_renamer_default_pattern();
        $stem = media_renamer_ascii_slug(strtr($pattern, $replacements));
    }
    if ($maxBytes !== null && strlen($stem) > $maxBytes) {
        // Shorten descriptive expansions before substitution. Sequence/image
        // identities and their position in the requested pattern survive; a
        // plain tail cut would erase {seq4} from long gallery-context names.
        $textKeys = ['{gallery_context}', '{gallery_path}', '{gallery_title}',
            '{photo_title}', '{old_name}', '{old_stem}'];
        while (strlen($stem) > $maxBytes) {
            $longest = null;
            $longestBytes = 0;
            foreach ($textKeys as $key) {
                $expandedBytes = strlen($replacements[$key]) * substr_count($pattern, $key);
                if ($expandedBytes > $longestBytes) {
                    $longest = $key;
                    $longestBytes = $expandedBytes;
                }
            }
            if ($longest === null) {
                break;
            }
            $count = substr_count($pattern, $longest);
            $remove = (int) ceil((strlen($stem) - $maxBytes) / $count);
            $replacements[$longest] = rtrim(substr($replacements[$longest], 0,
                max(0, strlen($replacements[$longest]) - $remove)), '_');
            $stem = media_renamer_ascii_slug(strtr($pattern, $replacements));
        }
        if (strlen($stem) > $maxBytes) {
            // Literal-only/repeated-identity patterns may themselves exceed the
            // filesystem budget. Preserve their complete identity in a digest
            // instead of collapsing distinct sequences to one truncated name.
            $digest = substr(hash('sha256', $stem), 0, MEDIA_RENAMER_STEM_DIGEST_CHARS);
            $stem = rtrim(substr($stem, 0, $maxBytes - strlen($digest) - 1), '_')
                . '_' . $digest;
        }
    }
    return $stem;
}

/**
 * Build a filename with context, order, optional collision suffix, and extension.
 *
 * @param string $contextBase Context base value.
 * @param int $sequence Sequence value.
 * @param string $extension Extension value.
 * @param int $suffix Suffix value.
 * @param string $pattern Pattern value.
 * @param array{id?:int|string,title?:string,folder_path?:string,...} $gallery Gallery naming context.
 * @param array{id?:int|string,title?:string,filename?:string,relative_path?:string,...} $image Image naming context.
 * @return string Bounded filename retaining sequence/image identity and the
 *     collision suffix within the established ASCII byte budget.
 */
function media_renamer_build_filename(
    string $contextBase,
    int $sequence,
    string $extension,
    int $suffix = 0,
    string $pattern = '',
    array $gallery = [],
    array $image = [],
): string {
    $extensionPart = '.' . $extension;
    $suffixPart = $suffix > 0 ? '_' . ($suffix + 1) : '';
    $maxStemLength = max(
        MEDIA_RENAMER_STEM_MIN_BYTES,
        MEDIA_RENAMER_FILENAME_MAX_BYTES - strlen($suffixPart) - strlen($extensionPart),
    );
    $stem = media_renamer_pattern_stem(
        $pattern,
        $contextBase,
        $sequence,
        $gallery,
        $image,
        $maxStemLength,
    );
    $stem = trim($stem, '_');
    if ($stem === '') {
        $stem =
            'gallery_'
            . str_pad((string) max(1, $sequence), 4, '0', STR_PAD_LEFT);
    }
    return $stem . $suffixPart . $extensionPart;
}

/**
 * Recognize a filename generated with a collision suffix for this exact row.
 *
 * Rebuild the complete bounded filename so unrelated prefixes, old sequence
 * positions and malformed suffixes cannot qualify as matches.
 *
 * @param array{id?:int|string,title?:string,folder_path?:string,...} $gallery Current gallery naming context.
 * @param array{id?:int|string,title?:?string,filename?:string,relative_path?:string,...} $image Current image naming context and indexed path.
 * @param string $contextBase Expanded gallery context.
 * @param string $pattern Selected naming pattern.
 * @param int $sequence Current or frozen sequence position for this row.
 * @param string $extension Sanitized source extension.
 * @return ?string Exact compatible numbered filename, or null if it differs
 *     from the current naming policy.
 */
function media_renamer_matching_numbered_filename(
    array $gallery,
    array $image,
    string $contextBase,
    string $pattern,
    int $sequence,
    string $extension,
): ?string {
    $current = normalize_relative_path((string) ($image['relative_path'] ?? ''));
    $stem = pathinfo($current, PATHINFO_FILENAME);
    if (preg_match('/_([1-9][0-9]*)\z/', $stem, $match) !== 1) {
        return null;
    }

    // The first collision is _2. The builder receives the zero-based index.
    $number = (int) $match[1];
    if ($number < 2 || $number > MEDIA_RENAMER_FILENAME_ATTEMPTS) {
        return null;
    }

    $expected = media_renamer_build_filename(
        $contextBase, $sequence, $extension, $number - 1, $pattern, $gallery, $image,
    );
    return $current === $expected ? $current : null;
}

/**
 * Summarize plan item states for UI and final flash messages.
 *
 * @param array<int,array<string,mixed>> $items Items value.
 * @return array<string,int> Structured result data for the caller.
 */
function media_renamer_summarize_items(array $items): array
{
    $summary = [
        'total' => count($items),
        'rename' => 0,
        'already_matches' => 0,
        'missing' => 0,
        'collision' => 0,
        'skipped' => 0,
        'warnings' => 0,
    ];

    foreach ($items as $item) {
        $status = (string) ($item['status'] ?? 'skipped');
        if (!array_key_exists($status, $summary)) {
            $summary[$status] = 0;
        }
        $summary[$status]++;
        if (!empty($item['warnings'])) {
            $summary['warnings'] += count((array) $item['warnings']);
        }
    }

    return $summary;
}

/**
 * Execute a rename operation for one gallery from a freshly generated plan.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $pattern Pattern value.
 * @return array<string,mixed> Structured result data for the caller.
 */
function media_renamer_execute_gallery(
    int $galleryId,
    string $pattern = '',
): array {
    $writerLock = gallery_edit_writer_begin();
    try {
        return media_renamer_execute_gallery_owned($galleryId, $pattern);
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Plan and execute one gallery rename under stable ownership.
 *
 * Internal implementation: enter through media_renamer_execute_gallery() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $pattern Requested filename pattern.
 * @return array<string,int|list<string>|list<array<string,mixed>>> Gallery identity, rename/derivative counters, per-image details, warnings and failures.
 * @author Rudolf Klusal
 */
function media_renamer_execute_gallery_owned(
    int $galleryId,
    string $pattern = '',
): array {
    return media_renamer_execute_plan(media_renamer_plan_for_gallery(
        $galleryId,
        $pattern,
    ));
}

/**
 * Bind the current catalogue generation to the gallery's own naming context.
 *
 * @param int $galleryId Exact physical gallery identity from the confirmation.
 * @param bool $initialize Initialize the generation on the first plan only.
 * @return string SHA-256 of the generation, title and folder path read under
 *     the existing gallery writer lease using two indexed point lookups.
 * @throws MediaRenamerCandidatePlanUnavailable If the gallery or marker is lost.
 */
function media_renamer_candidate_revision(int $galleryId, bool $initialize = false): string
{
    $scope = media_renamer_model_naming_scope($galleryId);
    if ($scope === null) {
        throw new MediaRenamerCandidatePlanUnavailable('Candidate gallery is unavailable.');
    }
    $revision = gallery_edit_model_catalogue_revision($initialize);
    if ($revision === null) {
        throw new MediaRenamerCandidatePlanUnavailable('Candidate revision is unavailable.');
    }

    return hash('sha256', serialize([$revision, $scope['title'], $scope['folder_path']]));
}

/**
 * Freeze a catalogue snapshot at confirmation or read its next candidate page.
 *
 * @param string $owner Authenticated account/session hash.
 * @param string $token Exact plan token, or empty to start at offset zero.
 * @param int $galleryId Gallery selected for this confirmation.
 * @param string $pattern Filename pattern submitted for this confirmation.
 * @param int $offset Displacement among rename candidates, beginning at zero.
 * @return array{plan_token:string,candidate_image_ids:list<int>,candidate_sequences:list<int>,next_offset:?int,applied_offset:int} One immutable candidate slice and its identity.
 * @throws MediaRenamerCandidatePlanUnavailable If the scope, storage or page is stale.
 */
function media_renamer_confirmed_candidate_page(
    string $owner, string $token, int $galleryId, string $pattern, int $offset,
): array {
    if ($token === '' && $offset !== 0) {
        throw new MediaRenamerCandidatePlanUnavailable('Candidate plan is required.');
    }
    $pattern = media_renamer_normalize_pattern($pattern);
    $writer = gallery_edit_writer_begin(true);
    try {
        $revision = media_renamer_candidate_revision($galleryId, $token === '');
        if ($token === '') {
            $token = media_renamer_candidate_plan_create($owner, $galleryId, $pattern, $revision);
        }
        return ['plan_token' => $token] + media_renamer_candidate_plan_page(
            $owner, $token, $galleryId, $pattern, $revision, $offset,
        );
    } finally {
        gallery_edit_writer_end($writer);
    }
}

/**
 * Execute exactly the next confirmed slice under the gallery writer lease.
 *
 * @param string $owner Authenticated account/session hash.
 * @param string $token Exact confirmation plan identity.
 * @param int $galleryId Gallery selected for this confirmation.
 * @param string $pattern Filename pattern submitted for this confirmation.
 * @param int $offset Expected cursor among confirmed candidates.
 * @param list<int> $imageIds Exact candidate IDs the browser is acknowledging.
 * @return array{gallery_id:int,renamed:int,already_matches:int,missing:int,skipped:int,collisions:int,derivatives_moved:int,derivatives_cleaned:int,derivative_failures:int,zip_archives_deleted:int,titles_updated:int,details:list<array{gallery_id:int,gallery:string,image_id:int,old:string,new:string,status:string,notes:list<string>}>,warnings:list<string>,failures:list<string>} Confirmed physical outcomes and any continuation warning.
 * @throws MediaRenamerCandidatePlanUnavailable If the next authorized batch cannot be established.
 * @throws RuntimeException If the physical outcome cannot be verified.
 */
function media_renamer_execute_candidate_batch(
    string $owner, string $token, int $galleryId, string $pattern, int $offset, array $imageIds,
): array {
    $pattern = media_renamer_normalize_pattern($pattern);
    $writer = gallery_edit_writer_begin(true);
    try {
        $revision = media_renamer_candidate_revision($galleryId);
        $page = media_renamer_candidate_plan_page(
            $owner, $token, $galleryId, $pattern, $revision, $offset,
            MEDIA_RENAMER_PHYSICAL_BATCH_SIZE,
        );
        if ($imageIds === [] || $offset !== $page['applied_offset']
            || $imageIds !== $page['candidate_image_ids']) {
            throw new MediaRenamerCandidatePlanUnavailable('Candidate batch is stale.');
        }

        $positions = array_combine($imageIds, $page['candidate_sequences']);
        // Enter the normal writer, which invalidates the previous revision
        // before inspecting originals, derivative ownership or live targets.
        $result = media_renamer_execute_gallery_image_batch(
            $galleryId, $imageIds, $pattern, $positions,
        );
        $processed = $result['renamed'] + $result['already_matches']
            + $result['missing'] + $result['skipped'] + $result['collisions'];
        if ($processed !== count($imageIds)) {
            throw new RuntimeException('Rename batch outcome could not be verified.');
        }

        try {
            // Only these confirmed writes may carry the old sequence map into
            // the current generation. An interrupted write leaves it stale.
            media_renamer_candidate_plan_advance(
                $owner, $token, $galleryId, $pattern, $revision,
                media_renamer_candidate_revision($galleryId), $offset, $processed,
            );
        } catch (Throwable) {
            $result['warnings'][] = t('admin.media_renamer.plan_unavailable',
                'The rename plan is unavailable or the gallery changed. Preview the rename plan again before applying.');
        }
        return $result;
    } finally {
        gallery_edit_writer_end($writer);
    }
}

/**
 * Execute a bounded set of image renames inside one gallery from a freshly generated plan.
 *
 * The full gallery plan is still generated first, so deterministic sequence numbers and
 * collision checks remain based on complete gallery order. Only the requested image ids
 * are physically renamed in this request.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int|string> $imageIds Image ids value.
 * @param string $pattern Pattern value.
 * @param array<int,int> $sequenceByImageId Frozen original positions for these IDs; empty uses classic numbering.
 * @return array{gallery_id?:int,galleries_requested?:int,galleries_processed?:int,renamed:int,already_matches:int,missing:int,skipped:int,collisions:int,derivatives_moved:int,derivatives_cleaned:int,derivative_failures:int,zip_archives_deleted:int,titles_updated:int,details:list<array{gallery_id:int,gallery:string,image_id:int,old:string,new:string,status:string,notes:list<string>}>,warnings:list<string>,failures:list<string>} Confirmed counters and bounded-batch outcomes.
 */
function media_renamer_execute_gallery_image_batch(
    int $galleryId,
    array $imageIds,
    string $pattern = '',
    array $sequenceByImageId = [],
): array {
    $writerLock = gallery_edit_writer_begin();
    try {
        return media_renamer_execute_gallery_image_batch_owned(
            $galleryId,
            $imageIds,
            $pattern,
            $sequenceByImageId,
        );
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Plan and execute selected image renames under stable ownership.
 *
 * Internal implementation: enter through media_renamer_execute_gallery_image_batch() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param int $galleryId Gallery identifier.
 * @param list<int|string> $imageIds Explicit image selection; no positive IDs means no work.
 * @param string $pattern Requested filename pattern.
 * @param array<int,int> $sequenceByImageId Frozen original positions for this exact selection; empty uses classic numbering.
 * @return array{gallery_id?:int,galleries_requested?:int,galleries_processed?:int,renamed:int,already_matches:int,missing:int,skipped:int,collisions:int,derivatives_moved:int,derivatives_cleaned:int,derivative_failures:int,zip_archives_deleted:int,titles_updated:int,details:list<array{gallery_id:int,gallery:string,image_id:int,old:string,new:string,status:string,notes:list<string>}>,warnings:list<string>,failures:list<string>} Selected-image outcomes; empty selection yields zero counters.
 * @author Rudolf Klusal
 */
function media_renamer_execute_gallery_image_batch_owned(
    int $galleryId,
    array $imageIds,
    string $pattern = '',
    array $sequenceByImageId = [],
): array {
    $requested = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        /**
         * Retain only positive semantic image identifiers in this explicit batch.
         * @param int $id Integer-normalized submitted image ID.
         * @return bool Whether the ID can identify a persisted image.
         * @author Rudolf Klusal
         */
        static fn(int $id): bool => $id > 0,
    )));
    if (!$requested) {
        return media_renamer_empty_execution_result(0);
    }

    return media_renamer_execute_plan(media_renamer_plan_for_gallery_selection(
        $galleryId,
        $requested,
        $pattern,
        $sequenceByImageId,
    ));
}

/**
 * Execute a bounded set of image renames grouped by gallery.
 *
 * This is used by the AJAX batch runner so long site-wide operations are split into
 * multiple short requests instead of one request that can hit shared-hosting timeouts.
 *
 * @param array<int|string> $imageIds Image ids value.
 * @param string $pattern Pattern value.
 * @param array<int,int> $sequenceByImageId Frozen positions keyed by image identity; empty uses classic numbering.
 * @return array{galleries_requested:int,galleries_processed:int,renamed:int,already_matches:int,missing:int,skipped:int,collisions:int,derivatives_moved:int,derivatives_cleaned:int,derivative_failures:int,zip_archives_deleted:int,titles_updated:int,details:list<array{gallery_id:int,gallery:string,image_id:int,old:string,new:string,status:string,notes:list<string>}>,warnings:list<string>,failures:list<string>} Aggregated physical batch outcomes.
 */
function media_renamer_execute_image_batch(
    array $imageIds,
    string $pattern = '',
    array $sequenceByImageId = [],
): array {
    $writerLock = gallery_edit_writer_begin();
    try {
        return media_renamer_execute_image_batch_owned($imageIds, $pattern, $sequenceByImageId);
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Resolve image ownership and execute the grouped rename batch.
 *
 * Internal implementation: enter through media_renamer_execute_image_batch() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param list<int|string> $imageIds Explicit image selection grouped by current gallery ownership.
 * @param string $pattern Requested filename pattern.
 * @param array<int,int> $sequenceByImageId Frozen positions grouped by current image ownership; empty uses classic numbering.
 * @return array{galleries_requested:int,galleries_processed:int,renamed:int,already_matches:int,missing:int,skipped:int,collisions:int,derivatives_moved:int,derivatives_cleaned:int,derivative_failures:int,zip_archives_deleted:int,titles_updated:int,details:list<array{gallery_id:int,gallery:string,image_id:int,old:string,new:string,status:string,notes:list<string>}>,warnings:list<string>,failures:list<string>} Gallery/request counters and independent gallery failures.
 * @author Rudolf Klusal
 */
function media_renamer_execute_image_batch_owned(
    array $imageIds,
    string $pattern = '',
    array $sequenceByImageId = [],
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        /**
         * Exclude nonpositive selection IDs before querying current image ownership.
         * @param int $id Integer-normalized submitted image ID.
         * @return bool Whether the ID belongs in the ownership lookup.
         * @author Rudolf Klusal
         */
        static fn(int $id): bool => $id > 0,
    )));
    $result = media_renamer_empty_execution_result(0);
    if (!$ids) {
        return $result;
    }

    $byGallery = [];
    foreach (media_renamer_model_image_gallery_rows($ids) as $row) {
        $galleryId = (int) ($row['gallery_id'] ?? 0);
        $imageId = (int) ($row['id'] ?? 0);
        if ($galleryId <= 0 || $imageId <= 0) {
            continue;
        }
        $byGallery[$galleryId][] = $imageId;
    }

    $result['galleries_requested'] = count($byGallery);
    foreach ($byGallery as $galleryId => $galleryImageIds) {
        try {
            $galleryResult = media_renamer_execute_gallery_image_batch(
                (int) $galleryId,
                $galleryImageIds,
                $pattern,
                array_intersect_key($sequenceByImageId, array_fill_keys($galleryImageIds, true)),
            );
            $result['galleries_processed']++;
            media_renamer_merge_execution_result($result, $galleryResult);
        } catch (Throwable $exception) {
            $gallery = find_gallery((int) $galleryId, true);
            $label = $gallery
                ? (string) ($gallery['folder_path'] ?? '#' . $galleryId)
                : '#' . $galleryId;
            $result['failures'][] = $label . ': ' . $exception->getMessage();
        }
    }

    return $result;
}

/**
 * Return an initialized aggregate execution result.
 *
 * @param int $requestedGalleries Requested galleries value.
 * @return array<string,mixed> Structured result data for the caller.
 */
function media_renamer_empty_execution_result(int $requestedGalleries = 0): array
{
    return [
        'galleries_requested' => $requestedGalleries,
        'galleries_processed' => 0,
        'renamed' => 0,
        'already_matches' => 0,
        'missing' => 0,
        'skipped' => 0,
        'collisions' => 0,
        'derivatives_moved' => 0,
        'derivatives_cleaned' => 0,
        'derivative_failures' => 0,
        'zip_archives_deleted' => 0,
        'titles_updated' => 0,
        'details' => [],
        'warnings' => [],
        'failures' => [],
    ];
}

/**
 * Merge one gallery or batch result into an aggregate result.
 *
 * @param array<string,mixed> $target Target value.
 * @param array<string,mixed> $source Source value.
 * @return void Adds counters and appends details, warnings and failures to $target.
 */
function media_renamer_merge_execution_result(
    array &$target,
    array $source,
): void {
    foreach ([
        'renamed',
        'already_matches',
        'missing',
        'skipped',
        'collisions',
        'derivatives_moved',
        'derivatives_cleaned',
        'derivative_failures',
        'zip_archives_deleted',
        'titles_updated',
    ] as $key) {
        $target[$key] = (int) ($target[$key] ?? 0) + (int) ($source[$key] ?? 0);
    }
    foreach ((array) ($source['details'] ?? []) as $detail) {
        $target['details'][] = $detail;
    }
    foreach ((array) ($source['warnings'] ?? []) as $warning) {
        $target['warnings'][] = (string) $warning;
    }
    foreach ((array) ($source['failures'] ?? []) as $failure) {
        $target['failures'][] = (string) $failure;
    }
}

/**
 * Execute rename operations for several galleries.
 *
 * @param array<int|string> $galleryIds Gallery ids value.
 * @param string $pattern Pattern value.
 * @return array<string,mixed> Structured result data for the caller.
 */
function media_renamer_execute_galleries(
    array $galleryIds,
    string $pattern = '',
): array {
    $writerLock = gallery_edit_writer_begin();
    try {
        return media_renamer_execute_galleries_owned($galleryIds, $pattern);
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Resolve and execute gallery rename plans under stable ownership.
 *
 * Internal implementation: enter through media_renamer_execute_galleries() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param list<int|string> $galleryIds Explicit gallery selection; missing galleries are omitted by the canonical resolver.
 * @param string $pattern Requested filename pattern.
 * @return array<string,int|list<string>|list<array<string,mixed>>> Gallery/request counters, merged per-image details, warnings and independent gallery failures.
 * @author Rudolf Klusal
 */
function media_renamer_execute_galleries_owned(
    array $galleryIds,
    string $pattern = '',
): array {
    $result = media_renamer_empty_execution_result(count($galleryIds));

    foreach (media_renamer_existing_gallery_ids($galleryIds) as $galleryId) {
        try {
            $galleryResult = media_renamer_execute_gallery(
                $galleryId,
                $pattern,
            );
            $result['galleries_processed']++;
            media_renamer_merge_execution_result($result, $galleryResult);
        } catch (Throwable $exception) {
            $gallery = find_gallery($galleryId, true);
            $label = $gallery
                ? (string) ($gallery['folder_path'] ?? '#' . $galleryId)
                : '#' . $galleryId;
            $result['failures'][] = $label . ': ' . $exception->getMessage();
        }
    }

    return $result;
}

/**
 * Execute one precomputed plan with physical file renames and database updates.
 *
 * @param array{gallery:array<string,mixed>,selected_image_ids:list<int>,items:list<array<string,mixed>>,pattern:string,summary:array<string,int>} $plan Canonical selection plan; full gallery and item snapshots are revalidated under writer ownership.
 * @return array<string,mixed> Structured result data for the caller.
 */
function media_renamer_execute_plan(array $plan): array
{
    $writerLock = gallery_edit_writer_begin();
    try {
        return media_renamer_execute_plan_owned($plan);
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Execute a rename plan while retaining filesystem and metadata ownership.
 *
 * Internal implementation: enter through media_renamer_execute_plan() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param array{gallery:array<string, mixed>, selected_image_ids:list<int>,
 *     items:list<array<string, mixed>>, pattern:string, summary:array<string,
 *     int>} $plan Canonical selection plan; changed gallery or item snapshots
 *     cause a conflict before filesystem work.
 * @return array{gallery_id:int, renamed:int, already_matches:int, missing:int,
 *     skipped:int, collisions:int, derivatives_moved:int,
 *     derivatives_cleaned:int, derivative_failures:int,
 *     zip_archives_deleted:int, titles_updated:int,
 *     details:list<array{gallery_id:int, gallery:string, image_id:int,
 *     old:string, new:string, status:string, notes:list<string>}>,
 *     warnings:list<string>, failures:list<string>} Confirmed original/cache
 *     outcomes and explicit warnings.
 * @author Rudolf Klusal
 */
function media_renamer_execute_plan_owned(array $plan): array
{
    $plan = media_renamer_refresh_execution_plan($plan);
    $gallery = (array) ($plan['gallery'] ?? []);
    $galleryId = (int) ($gallery['id'] ?? 0);
    if ($galleryId <= 0) {
        throw new RuntimeException(t(
            'admin.media_renamer.error_gallery_missing',
            'Gallery was not found.',
        ));
    }

    $items = array_values(array_filter(
        (array) ($plan['items'] ?? []),
        /**
         * Select only executable rename entries from the revalidated plan.
         * @param array{can_rename?:bool,status?:string} $item Planned image outcome and eligibility.
         * @return bool Whether this entry requires a physical rename.
         * @author Rudolf Klusal
         */
        static fn(array $item): bool => (
            !empty($item['can_rename'])
            && (string) ($item['status'] ?? '') === 'rename'
        ),
    ));
    $summary = (array) ($plan['summary'] ?? []);
    $result = [
        'gallery_id' => $galleryId,
        'renamed' => 0,
        'already_matches' => (int) ($summary['already_matches'] ?? 0),
        'missing' => (int) ($summary['missing'] ?? 0),
        'skipped' => (int) ($summary['skipped'] ?? 0),
        'collisions' => (int) ($summary['collision'] ?? 0),
        'derivatives_moved' => 0,
        'derivatives_cleaned' => 0,
        'derivative_failures' => 0,
        'zip_archives_deleted' => 0,
        'titles_updated' => 0,
        'details' => media_renamer_execution_details_for_plan($plan, []),
        'warnings' => [],
        'failures' => [],
    ];

    if (!$items) {
        return $result;
    }

    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    $manifest = media_renamer_file_manifest($gallery, $galleryRoot, $items);
    $preInvalidation = media_renamer_preinvalidate_thumbnail_caches(
        $items,
        $gallery,
        $galleryRoot,
        array_values(array_map(
            static fn(array $entry): string => $entry['from'],
            array_filter(
                $manifest,
                static fn(array $entry): bool => $entry['kind'] === 'derivative',
            ),
        )),
    );
    $approvedOldDerivatives = $preInvalidation['approved_old_derivatives'];
    $stagedFiles = [];
    $finalFiles = [];

    try {
        foreach ($manifest as $entry) {
            $stagingPath = media_renamer_staging_path((string) $entry['from']);
            if (!@rename((string) $entry['from'], $stagingPath)) {
                if (media_renamer_manifest_entry_is_optional_derivative(
                    $entry,
                )) {
                    // A locked cache may be discarded, but must not survive
                    // under a filename that will acquire another owner.
                    media_renamer_discard_thumbnail_file($entry['from'], $galleryRoot);
                    $result['derivative_failures']++;
                    $result['warnings'][] = media_renamer_derivative_move_warning(
                        $entry,
                        'stage',
                    );
                    continue;
                }
                throw new RuntimeException(t(
                    'admin.media_renamer.error_stage_failed',
                    'Could not stage file for rename: {file}',
                    ['file' => basename((string) $entry['from'])],
                ));
            }
            $entry['staging'] = $stagingPath;
            $stagedFiles[] = $entry;
        }

        foreach ($stagedFiles as $entry) {
            if ($entry['kind'] === 'derivative') {
                // Publish pixels only after the new persisted source owns them.
                continue;
            }
            $targetDir = dirname((string) $entry['to']);
            if (
                !is_dir($targetDir)
                && !@mkdir($targetDir, 0775, true)
                && !is_dir($targetDir)
            ) {
                if (media_renamer_manifest_entry_is_optional_derivative(
                    $entry,
                )) {
                    media_renamer_restore_staged_entry($entry);
                    $result['derivative_failures']++;
                    $result['warnings'][] = media_renamer_derivative_move_warning(
                        $entry,
                        'target_dir',
                    );
                    continue;
                }
                throw new RuntimeException(t(
                    'admin.media_renamer.error_target_dir_failed',
                    'Could not create target folder for generated files.',
                ));
            }
            if (!@rename((string) $entry['staging'], (string) $entry['to'])) {
                if (media_renamer_manifest_entry_is_optional_derivative(
                    $entry,
                )) {
                    media_renamer_restore_staged_entry($entry);
                    $result['derivative_failures']++;
                    $result['warnings'][] = media_renamer_derivative_move_warning(
                        $entry,
                        'finish',
                    );
                    continue;
                }
                throw new RuntimeException(t(
                    'admin.media_renamer.error_final_failed',
                    'Could not finish file rename: {file}',
                    ['file' => basename((string) $entry['to'])],
                ));
            }
            $finalFiles[] = $entry;
        }

        $databaseResult = media_renamer_update_database_rows($items);
        thumbnail_legacy_identity_cache_clear();
    } catch (Throwable $exception) {
        media_renamer_rollback_file_moves($finalFiles, $stagedFiles);
        throw $exception;
    }

    try {
        $cleanupResult = media_renamer_cleanup_generated_derivatives(
            $items,
            $gallery,
            array_values($approvedOldDerivatives),
        );
    } catch (Throwable $exception) {
        $cleanupResult = [
            'cleaned' => 0, 'failures' => 1,
            'warnings' => [$exception->getMessage()],
        ];
    }
    $thumbnailResult = media_renamer_restore_thumbnail_caches(
        $stagedFiles,
        $items,
        $gallery,
        $galleryRoot,
    );

    $result['renamed'] = count($items);
    $result['titles_updated'] = (int) ($databaseResult['titles_updated'] ?? 0);
    $result['details'] = media_renamer_execution_details_for_plan($plan, array_map(
        /**
         * Identify the successfully renamed image for the completion detail table.
         * @param array{image_id?:int|string} $item Executed rename entry.
         * @return int Persisted image ID, or zero for an invalid entry.
         * @author Rudolf Klusal
         */
        static fn(array $item): int => (int) ($item['image_id'] ?? 0),
        $items,
    ));
    $result['derivatives_moved'] = $thumbnailResult['moved'];
    $result['derivatives_cleaned'] =
        (int) ($cleanupResult['cleaned'] ?? 0) + $preInvalidation['cleaned'];
    $result['derivative_failures'] += (int) ($cleanupResult['failures'] ?? 0);
    $result['derivative_failures'] += $thumbnailResult['failures'];
    $result['warnings'] = array_merge($result['warnings'], $thumbnailResult['warnings']);
    foreach ((array) ($cleanupResult['warnings'] ?? []) as $warning) {
        $result['warnings'][] = (string) $warning;
    }
    $result['zip_archives_deleted'] = media_renamer_clear_download_archives([
        $galleryId,
    ]);

    if (function_exists(
        'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear',
    )) {
        thumbnail_maintenance_summary_cache_clear();
    }
    if (public_path_schema_ready()) {
        if (function_exists(
            'Gallery\\Services\\regenerate_gallery_image_public_slugs',
        )) {
            regenerate_gallery_image_public_slugs($galleryId);
        } elseif (function_exists(
            'Gallery\\Services\\regenerate_public_paths',
        )) {
            regenerate_public_paths();
        }
    }
    $updatedGallery = find_gallery($galleryId, true);
    if (
        $updatedGallery
        && function_exists('Gallery\\Services\\write_gallery_sidecar')
    ) {
        write_gallery_sidecar($updatedGallery);
    }

    return $result;
}

/**
 * Reload a plan's semantic identities and refuse changed gallery/image snapshots.
 *
 * Called only while execute_plan() retains writer ownership. Full-row equality
 * also protects pre-revision installations; it is not a timestamp comparison.
 * Rebuilding from explicit image IDs rechecks ownership, paths and collisions.
 * Changed plans are refused, never silently merged or expanded to all images.
 *
 * @param array<string,mixed> $plan Plan returned by the canonical selection planner.
 * @return array<string,mixed> Freshly rebuilt equivalent plan, safe for file execution.
 * @throws GalleryEditConflict If the gallery, selection or source/target plan changed.
 * @author Rudolf Klusal
 */
function media_renamer_refresh_execution_plan(array $plan): array
{
    $snapshot = (array) ($plan['gallery'] ?? []);
    $galleryId = (int) ($snapshot['id'] ?? 0);
    $gallery = $galleryId > 0 ? find_gallery($galleryId, true) : null;
    if (
        !$gallery
        || $gallery !== $snapshot
        || !is_array($plan['selected_image_ids'] ?? null)
    ) {
        throw new GalleryEditConflict(gallery_edit_comparison($gallery ?? []));
    }
    $imageIds = array_values(array_unique(array_filter(
        array_map('intval', $plan['selected_image_ids']),
        /**
         * Keep the explicit positive selection without expanding an empty plan.
         * @param int $id Integer-normalized planned image ID.
         * @return bool Whether this ID is eligible for plan reconstruction.
         * @author Rudolf Klusal
         */
        static fn(int $id): bool => $id > 0,
    )));
    if (!$imageIds) {
        if (($plan['items'] ?? []) !== []) {
            throw new GalleryEditConflict(gallery_edit_comparison($gallery));
        }
        $plan['gallery'] = $gallery;
        return $plan;
    }
    $fresh = media_renamer_plan_for_gallery_selection(
        $galleryId,
        $imageIds,
        (string) ($plan['pattern'] ?? ''),
        (array) ($plan['requested_sequences'] ?? []),
    );
    if ($fresh['items'] !== ($plan['items'] ?? null)) {
        throw new GalleryEditConflict(gallery_edit_comparison($gallery));
    }
    return $fresh;
}

/**
 * Build human-readable execution details for every row in a plan.
 *
 * @param array{gallery?:array<string,mixed>,items?:list<array<string,mixed>>} $plan Planned gallery and image outcomes.
 * @param array<int,int> $renamedImageIds Image ids that were physically renamed.
 * @return list<array{gallery_id:int,gallery:string,image_id:int,old:string,new:string,status:string,notes:list<string>}> Human-readable result for each planned image.
 */
function media_renamer_execution_details_for_plan(
    array $plan,
    array $renamedImageIds,
): array {
    $renamedMap = array_fill_keys(array_map('intval', $renamedImageIds), true);
    $details = [];
    $gallery = (array) ($plan['gallery'] ?? []);
    $galleryLabel = (string) (
        $gallery['folder_path']
        ?? $gallery['title']
        ?? ''
    );

    foreach ((array) ($plan['items'] ?? []) as $item) {
        $imageId = (int) ($item['image_id'] ?? 0);
        $plannedStatus = (string) ($item['status'] ?? 'skipped');
        $status = isset($renamedMap[$imageId]) ? 'renamed' : $plannedStatus;
        $notes = (array) ($item['warnings'] ?? []);
        if ($status === 'renamed') {
            $notes[] = t(
                'admin.media_renamer.detail_renamed',
                'Renamed on disk and database row updated.',
            );
        } elseif ($status === 'already_matches') {
            $notes[] = t(
                'admin.media_renamer.detail_already_matches',
                'No action needed because the file already has the generated name.',
            );
        } elseif ($status === 'missing') {
            $notes[] = t(
                'admin.media_renamer.detail_missing',
                'Skipped because the source file was not found on disk.',
            );
        } elseif ($status === 'collision') {
            $notes[] = t(
                'admin.media_renamer.detail_collision',
                'Skipped because no safe target name was available.',
            );
        } elseif ($status === 'skipped') {
            $notes[] = t(
                'admin.media_renamer.detail_skipped',
                'Skipped by safety rules.',
            );
        }
        $details[] = [
            'gallery_id' => (int) ($item['gallery_id'] ?? $gallery['id'] ?? 0),
            'gallery' => $galleryLabel,
            'image_id' => $imageId,
            'old' => (string) ($item['old_relative_path'] ?? ''),
            'new' => (string) ($item['new_relative_path'] ?? ''),
            'status' => $status,
            'notes' => array_values(array_unique(array_filter(
                array_map('strval', $notes),
                static fn(string $note): bool => trim($note) !== '',
            ))),
        ];
    }

    return $details;
}

/**
 * Build physical file moves for originals and existing generated derivatives.
 *
 * @param array{id:int|string, folder_path:string} $gallery Physical gallery
 *     used to resolve source and destination files.
 * @param string $galleryRoot Gallery root value.
 * @param list<array{image:array{id:int|string, gallery_id:int|string,
 *     filename:string, relative_path:string,
 *     thumbnail_source_identity_version?:int|string},
 *     target_image:array{id:int|string, gallery_id:int|string, filename:string,
 *     relative_path:string, thumbnail_source_identity_version?:int|string},
 *     old_relative_path?:string, image_id?:int}> $items Revalidated
 *     original/target source identities and labels.
 * @return list<array{from:string, to:string, kind:string, label:string,
 *     required:bool}> Safety-checked original and derivative moves.
 */
function media_renamer_file_manifest(
    array $gallery,
    string $galleryRoot,
    array $items,
): array {
    $manifest = [];
    $targetKeys = [];
    $sourceImages = array_map(
        static fn(array $item): array => (array) ($item['image'] ?? []),
        $items,
    );
    $occupiedSourceKeys = media_renamer_current_file_keys(
        $sourceImages,
        $gallery,
    );

    foreach ($items as $item) {
        $image = (array) ($item['image'] ?? []);
        $targetImage = (array) ($item['target_image'] ?? []);
        $label = (string) (
            $item['old_relative_path']
            ?? '#' . (int) ($item['image_id'] ?? 0)
        );

        $sourceOriginal = image_abs_path($image, $gallery);
        $targetOriginal = image_abs_path($targetImage, $gallery);
        media_renamer_add_manifest_entry(
            $manifest,
            $targetKeys,
            $occupiedSourceKeys,
            $galleryRoot,
            $sourceOriginal,
            $targetOriginal,
            'original',
            $label,
            true,
        );

        // Shared or unverified legacy cache bytes cannot be transferred. The
        // existing invalidation owner handles those artifacts conservatively.
        if (!thumbnail_legacy_identity_owned($image)) {
            continue;
        }
        foreach (thumbnail_sizes() as $size) {
            foreach (['jpg', 'webp'] as $format) {
                media_renamer_add_manifest_entry(
                    $manifest,
                    $targetKeys,
                    $occupiedSourceKeys,
                    $galleryRoot,
                    thumbnail_abs_path($image, $gallery, (int) $size, $format),
                    thumbnail_abs_path($targetImage, $gallery, (int) $size, $format),
                    'derivative',
                    $label,
                    false,
                );
            }
        }
    }

    return $manifest;
}

/**
 * Invalidate unpreserved old/prospective caches before source ownership
 * changes.
 *
 * Every source membership is verified before the first cache deletion.
 * Canonical and
 * legacy swaps cannot transfer old private pixels into a public derivative
 * identity.
 * DNG display masters retain their image-ID ownership and are left for normal
 * cleanup.
 * @param list<array{image:array{id:int|string, gallery_id:int|string,
 *     filename:string, relative_path:string,
 *     thumbnail_source_identity_version?:int|string},
 *     target_image:array{id:int|string, gallery_id:int|string, filename:string,
 *     relative_path:string, thumbnail_source_identity_version?:int|string}}>
 *     $items Revalidated source and provisional target identities.
 * @param array{id:int|string, folder_path:string} $gallery Owning physical
 *     gallery used for bounded derivative path construction.
 * @param string $galleryRoot Existing absolute directory bounding all
 *     invalidated cache files.
 * @param list<string> $preservedSourcePaths Exclusively owned thumbnail sources
 *     admitted to the staging manifest; other caches remain subject to
 *     invalidation.
 * @return array{approved_old_derivatives:array<int, string>, cleaned:int}
 *     Preapproved old paths and count of thumbnail files removed before rename.
 */
function media_renamer_preinvalidate_thumbnail_caches(
    array $items,
    array $gallery,
    string $galleryRoot,
    array $preservedSourcePaths = [],
): array {
    // Admitted exclusively owned sources will be staged before row changes.
    // Invalidate every other old/prospective cache, including stale swap targets.
    $approvedOldDerivatives = [];
    $preRenameDerivatives = [];
    $cleaned = 0;
    $preserved = [];
    foreach ($preservedSourcePaths as $path) {
        $preserved[media_renamer_path_key($path)] = true;
    }
    foreach ($items as $item) {
        $sourceImage = (array) ($item['image'] ?? []);
        thumbnail_source_identity_invalidation_stem($sourceImage);
        foreach (media_renamer_generated_derivative_paths(
            $sourceImage,
            $gallery,
        ) as $path) {
            $approvedOldDerivatives[media_renamer_path_key($path)] = $path;
            if (
                preg_match('/_thumb[0-9]+\.(?:jpg|webp)$/i', basename($path))
                === 1
            ) {
                $preRenameDerivatives[media_renamer_path_key($path)] = $path;
            }
        }
        foreach (media_renamer_generated_derivative_paths(
            (array) $item['target_image'],
            $gallery,
        ) as $path) {
            if (
                preg_match('/_thumb[0-9]+\.(?:jpg|webp)$/i', basename($path))
                === 1
            ) {
                $preRenameDerivatives[media_renamer_path_key($path)] = $path;
            }
        }
    }
    // Failure must leave source names and rows unchanged. A stale private cache
    // must never survive a completed rename into a newly public source identity.
    foreach ($preRenameDerivatives as $path) {
        if (isset($preserved[media_renamer_path_key($path)])) {
            continue;
        }
        if (!is_file($path)) {
            continue;
        }
        if (
            !thumbnail_path_inside_existing_gallery($galleryRoot, $path)
            || !@unlink($path)
        ) {
            throw new RuntimeException(
                'Thumbnail cache could not be invalidated before rename.',
            );
        }
        $cleaned++;
    }
    return [
        'approved_old_derivatives' => array_values($approvedOldDerivatives),
        'cleaned' => $cleaned,
    ];
}

/**
 * Remove an unusable thumbnail without admitting an out-of-gallery path.
 * @param string $path Existing cache or same-directory staging path.
 * @param string $galleryRoot Existing absolute gallery directory.
 * @return void Removes the file, or throws rather than retaining unsafe bytes.
 */
function media_renamer_discard_thumbnail_file(string $path, string $galleryRoot): void
{
    if (!is_file($path)) {
        return;
    }
    if (!thumbnail_path_inside_existing_gallery($galleryRoot, $path) || !@unlink($path)) {
        throw new RuntimeException('Unusable thumbnail cache could not be removed.');
    }
}

/**
 * Publish staged thumbnails only to their newly persisted exclusive owners.
 * @param list<array{from:string, to:string, kind:string, label:string,
 *     required:bool, staging:string}> $stagedFiles Original and thumbnail
 *     entries staged before source mutation.
 * @param list<array{target_image:array{id:int|string, filename:string,
 *     relative_path:string}}> $items Committed rename rows carrying expected
 *     destination identities.
 * @param array{id:int|string, folder_path:string} $gallery Gallery that bounds
 *     source ownership and all cache paths.
 * @param string $galleryRoot Existing absolute gallery directory.
 * @return array{moved:int, failures:int, warnings:list<string>} Restored
 *     thumbnail count and explicit nonfatal cache failures after originals have
 *     committed.
 */
function media_renamer_restore_thumbnail_caches(
    array $stagedFiles,
    array $items,
    array $gallery,
    string $galleryRoot,
): array {
    $result = ['moved' => 0, 'failures' => 0, 'warnings' => []];
    $allowed = [];
    foreach ($items as $item) {
        $target = $item['target_image'];
        try {
            $image = find_image((int) ($target['id'] ?? 0), true);
        } catch (Throwable $exception) {
            $result['warnings'][] = $exception->getMessage();
            continue;
        }
        if (!$image
            || (int) ($image['gallery_id'] ?? 0) !== (int) $gallery['id']
            || ($image['relative_path'] ?? '') !== ($target['relative_path'] ?? '')
            || ($image['filename'] ?? '') !== ($target['filename'] ?? '')
            || !thumbnail_legacy_identity_owned($image)
        ) {
            continue;
        }
        foreach (media_renamer_generated_derivative_paths($image, $gallery) as $path) {
            $allowed[media_renamer_path_key($path)] = true;
        }
    }
    foreach ($stagedFiles as $entry) {
        if ($entry['kind'] !== 'derivative') {
            continue;
        }
        try {
            if (!isset($allowed[media_renamer_path_key($entry['to'])])
                || !thumbnail_path_inside_existing_gallery($galleryRoot, $entry['to'])
                || !thumbnail_path_inside_existing_gallery($galleryRoot, $entry['staging'])
                || !@rename($entry['staging'], $entry['to'])
            ) {
                throw new RuntimeException(media_renamer_derivative_move_warning($entry, 'finish'));
            }
            $result['moved']++;
        } catch (Throwable $exception) {
            // Originals are already committed. A locked/unverifiable derivative
            // remains an explicit cache warning, never a rollback of user files.
            $result['failures']++;
            $result['warnings'][] = $exception->getMessage();
            try {
                media_renamer_discard_thumbnail_file($entry['staging'], $galleryRoot);
            } catch (Throwable $cleanupException) {
                $result['warnings'][] = $cleanupException->getMessage();
            }
        }
    }
    return $result;
}

/**
 * Remove generated derivatives for old and new names after a successful original rename.
 *
 * Thumbnail cache names are invalidated before ownership changes, because stale pixels
 * must not transfer between source identities. This final cleanup removes remaining
 * approved artifacts; moving derivatives can fail on Windows when another process has
 * an open handle. Normal regeneration for an explicitly renamed source remains intact.
 *
 * @param array<int,array<string,mixed>> $items Executed rename entries containing source and provisional target rows.
 * @param array<string,mixed> $gallery Owning gallery row used to bound derivative paths.
 * @param array<int,string> $approvedOldDerivatives Old derivative paths whose ownership was verified before the rename.
 * @return array{cleaned:int,failures:int,warnings:array<int,string>} Cleanup counts and safe filesystem warnings.
 */
function media_renamer_cleanup_generated_derivatives(
    array $items,
    array $gallery,
    array $approvedOldDerivatives = [],
): array {
    $result = ['cleaned' => 0, 'failures' => 0, 'warnings' => []];
    $paths = [];
    foreach ($approvedOldDerivatives as $path) {
        $paths[media_renamer_path_key($path)] = $path;
    }

    foreach ($items as $item) {
        $targetImage = (array) ($item['target_image'] ?? []);
        $image = find_image((int) ($targetImage['id'] ?? 0), true);
        if (
            !$image
            || (int) ($image['gallery_id'] ?? 0) !== (int) ($gallery['id'] ?? 0)
            || !thumbnail_legacy_identity_owned($image)
        ) {
            continue;
        }
        foreach (media_renamer_generated_derivative_paths(
            $image,
            $gallery,
        ) as $path) {
            $paths[media_renamer_path_key($path)] = $path;
        }
    }

    foreach ($paths as $path) {
        if (!is_file($path)) {
            continue;
        }
        clearstatcache(true, $path);
        if (@unlink($path)) {
            $result['cleaned']++;
            continue;
        }

        $result['failures']++;
        $reason = media_renamer_last_filesystem_error();
        $message = t(
            'admin.media_renamer.warning_derivative_cleanup',
            'Could not remove generated derivative cache file: {file}',
            [
                'file' => basename($path),
            ],
        );
        if ($reason !== '') {
            $message .= ' (' . $reason . ')';
        }
        $message .= '. '
        . t(
            'admin.media_renamer.warning_derivative_stale_safe',
            'The original image rename is complete; this stale cache file is safe to remove later.',
        );
        $result['warnings'][] = $message;
    }

    return $result;
}

/**
 * Return generated derivative paths belonging to one image row.
 *
 * @param array<string,mixed> $image Image row used to derive thumbnail paths.
 * @param array<string,mixed> $gallery Owning gallery row used to resolve derivative paths.
 * @return list<string> Absolute paths of generated thumbnail and optional DNG display files.
 */
function media_renamer_generated_derivative_paths(
    array $image,
    array $gallery,
): array {
    $paths = [];
    foreach (thumbnail_sizes() as $size) {
        foreach (['jpg', 'webp'] as $format) {
            $paths[] = thumbnail_abs_path(
                $image,
                $gallery,
                (int) $size,
                $format,
            );
        }
    }

    if (
        function_exists('Gallery\\Services\\image_uses_dng_display_derivatives')
        && image_uses_dng_display_derivatives($image)
    ) {
        $paths[] = dng_display_master_abs_path($image, $gallery, false);
    }

    return $paths;
}

/**
 * Add one source-to-target file move to a manifest after safety checks.
 *
 * @param array<int,array{from:string,to:string,kind:string,label:string,required:bool}> $manifest Manifest value.
 * @param array<string,bool> $targetKeys Target keys value.
 * @param array<string,bool> $occupiedSourceKeys Normalized source paths currently owned by the selected images.
 * @param string $galleryRoot Gallery root value.
 * @param string $sourcePath Source filesystem path.
 * @param string $targetPath Target filesystem path.
 * @param string $kind Kind value.
 * @param string $label Label value.
 * @param bool $required Whether failure to move this file aborts the rename.
 * @return void Appends a validated move entry, or does nothing for identical paths.
 */
function media_renamer_add_manifest_entry(
    array &$manifest,
    array &$targetKeys,
    array $occupiedSourceKeys,
    string $galleryRoot,
    string $sourcePath,
    string $targetPath,
    string $kind,
    string $label,
    bool $required,
): void {
    if (
        media_renamer_path_key($sourcePath) === media_renamer_path_key(
            $targetPath,
        )
    ) {
        return;
    }
    if (
        !thumbnail_path_inside_existing_gallery($galleryRoot, $sourcePath)
        || !thumbnail_path_inside_existing_gallery($galleryRoot, $targetPath)
    ) {
        throw new RuntimeException(
            $label . ': '
                . t(
                    'admin.media_renamer.error_manifest_outside_gallery',
                    'A planned file path is outside the gallery folder.',
                ),
        );
    }
    if (!is_file($sourcePath)) {
        if ($required) {
            throw new RuntimeException(
                $label . ': '
                    . t(
                        'admin.media_renamer.error_source_missing',
                        'Source file disappeared before rename.',
                    ),
            );
        }
        return;
    }

    $targetKey = media_renamer_path_key($targetPath);
    if (isset($targetKeys[$targetKey])) {
        throw new RuntimeException(
            $label . ': '
                . t(
                    'admin.media_renamer.error_duplicate_target',
                    'Two planned files target the same path.',
                ),
        );
    }
    if (file_exists($targetPath)) {
        $sourceKey = media_renamer_path_key($sourcePath);
        if (
            $sourceKey !== $targetKey
            && !isset($occupiedSourceKeys[$targetKey])
        ) {
            throw new RuntimeException(
                $label . ': '
                    . t(
                        'admin.media_renamer.error_target_exists',
                        'Target file already exists.',
                    ),
            );
        }
    }

    $targetKeys[$targetKey] = true;
    $manifest[] = [
        'from' => $sourcePath,
        'to' => $targetPath,
        'kind' => $kind,
        'label' => $label,
        'required' => $required,
    ];
}

/**
 * Return true when a manifest entry is a generated derivative that may be skipped safely.
 *
 * @param array{kind?:string,required?:bool} $entry Manifest move fields used to identify optional derivatives.
 * @return bool True when the condition matches.
 */
function media_renamer_manifest_entry_is_optional_derivative(array $entry): bool
{
    return (
        (string) ($entry['kind'] ?? '') === 'derivative'
            && empty($entry['required'])
    );
}

/**
 * Build a warning for a generated derivative that could not be moved.
 *
 * @param array{label?:string,from?:string} $entry Derivative manifest entry whose move failed.
 * @param string $phase Failed stage: stage, target_dir, finish, or another move step.
 * @return string Text result for the caller.
 */
function media_renamer_derivative_move_warning(
    array $entry,
    string $phase,
): string {
    $label = (string) ($entry['label'] ?? '');
    $file = basename((string) ($entry['from'] ?? ''));
    $reason = media_renamer_last_filesystem_error();
    $phaseLabel = match ($phase) {
        'stage' => t(
            'admin.media_renamer.warning_derivative_stage',
            'could not stage generated derivative',
        ),
        'target_dir' => t(
            'admin.media_renamer.warning_derivative_target_dir',
            'could not prepare target folder for generated derivative',
        ),
        'finish' => t(
            'admin.media_renamer.warning_derivative_finish',
            'could not finish generated derivative rename',
        ),
        default => t(
            'admin.media_renamer.warning_derivative_move',
            'could not move generated derivative',
        ),
    };

    $message = trim($label . ': ' . $phaseLabel . ': ' . $file);
    if ($reason !== '') {
        $message .= ' (' . $reason . ')';
    }
    $message .= '. '
    . t(
        'admin.media_renamer.warning_derivative_regenerate',
        'The original image rename can continue; the derivative can be regenerated later.',
    );
    return $message;
}

/**
 * Return the last PHP filesystem warning, if one was recorded.
 *
 * @return string Text result for the caller.
 */
function media_renamer_last_filesystem_error(): string
{
    $error = error_get_last();
    $message = is_array($error) ? (string) ($error['message'] ?? '') : '';
    return $message !== '' ? substr($message, 0, 240) : '';
}

/**
 * Put a staged optional derivative back to its original filename.
 *
 * @param array{staging?:string|null,from?:string|null} $entry Internal staged-file record containing the temporary path and original path.
 * @return void Renames the staged file back only when both paths are present,
 *     the staged file exists, and the original path is still free.
 */
function media_renamer_restore_staged_entry(array $entry): void
{
    $staging = (string) ($entry['staging'] ?? '');
    $source = (string) ($entry['from'] ?? '');
    if ($staging === '' || $source === '' || !is_file($staging)) {
        return;
    }
    if (!file_exists($source)) {
        @rename($staging, $source);
    }
}

/**
 * Return an unused, fixed-length temporary path next to a source file.
 *
 * The 83-byte staging basename excludes the original basename, so a valid
 * long original does not become invalid when temporary metadata is added.
 * Same-directory staging retains the existing physical rename and rollback.
 *
 * @param string $sourcePath Absolute path of the original being staged.
 * @return string Unused same-directory path; allocation does not create a file.
 * @throws RuntimeException If every bounded candidate is already occupied.
 */
function media_renamer_staging_path(string $sourcePath): string
{
    $directory = dirname($sourcePath);
    for ($index = 0; $index < MEDIA_RENAMER_STAGING_ATTEMPTS; $index++) {
        $identity =
            $sourcePath
            . '|'
            . microtime(true)
            . '|'
            . random_int(1, PHP_INT_MAX)
            . '|'
            . $index;
        $candidate =
            $directory
            . DIRECTORY_SEPARATOR
            . '.media-renamer-'
            . hash('sha256', $identity)
            . '.tmp';
        if (!file_exists($candidate)) {
            return $candidate;
        }
    }
    throw new RuntimeException(t(
        'admin.media_renamer.error_temp_failed',
        'Could not allocate a temporary rename path.',
    ));
}

/**
 * Restore files after a failed physical or database rename step.
 *
 * @param list<array{from:string,to:string}> $finalFiles Completed moves to restore in reverse order.
 * @param list<array{from:string,staging:string}> $stagedFiles Staged originals to restore in reverse order.
 * @return void Restores completed and staged files where their original paths are free.
 */
function media_renamer_rollback_file_moves(
    array $finalFiles,
    array $stagedFiles,
): void {
    for ($index = count($finalFiles) - 1; $index >= 0; $index--) {
        $entry = $finalFiles[$index];
        if (
            is_file((string) ($entry['to'] ?? ''))
            && !is_file((string) ($entry['from'] ?? ''))
        ) {
            @rename((string) $entry['to'], (string) $entry['from']);
        }
    }

    for ($index = count($stagedFiles) - 1; $index >= 0; $index--) {
        $entry = $stagedFiles[$index];
        if (
            is_file((string) ($entry['staging'] ?? ''))
            && !is_file((string) ($entry['from'] ?? ''))
        ) {
            @rename((string) $entry['staging'], (string) $entry['from']);
        }
    }
}

/**
 * Update image rows after physical files have been moved into their final names.
 *
 * @param list<array{image?:array<string,mixed>,image_id?:int,new_relative_path?:string,new_filename?:string}> $items Executed rename rows whose database metadata must be updated.
 * @return array{titles_updated:int} Count of automatically derived titles changed by the rename.
 */
function media_renamer_update_database_rows(array $items): array
{
    $now = now_sql();
    $result = ['titles_updated' => 0];
    $updates = [];
    foreach ($items as $item) {
        $image = (array) ($item['image'] ?? []);
        $imageId = (int) ($item['image_id'] ?? 0);
        $finalRelativePath = normalize_relative_path(
            (string) ($item['new_relative_path'] ?? ''),
        );
        $finalFilename = (string) (
            $item['new_filename'] ?? basename($finalRelativePath)
        );
        $finalTitle = media_renamer_title_after_rename($image, $finalFilename);
        if ($finalTitle !== ($image['title'] ?? null)) {
            $result['titles_updated']++;
        }
        $updates[] = [
            'id' => $imageId,
            'temp_relative_path' =>
                '__media_renamer_tmp_'
                    . $imageId
                    . '_'
                    . substr(
                        hash(
                            'sha256',
                            (string) microtime(true)
                                . random_int(1, PHP_INT_MAX),
                        ),
                        0,
                        16,
                    )
                    . '.tmp',
            'relative_path' => $finalRelativePath,
            'filename' => $finalFilename,
            'title' => $finalTitle,
        ];
    }
    media_renamer_model_apply_updates($updates, $now);
    return $result;
}

/**
 * Return the stored title after a rename.
 *
 * Titles created automatically from the old filename are moved to the new
 * filename stem. Manually authored titles are preserved.
 *
 * @param array<string,mixed> $image Image row supplying the current title.
 * @param string $newFilename New filename value.
 * @return ?string Preserved manual title, renamed filename stem for automatic titles, or null.
 */
function media_renamer_title_after_rename(
    array $image,
    string $newFilename,
): ?string {
    $title = trim((string) ($image['title'] ?? ''));
    if ($title === '') {
        return $image['title'] ?? null;
    }

    $oldFilename = trim((string) ($image['filename'] ?? ''));
    $oldRelativePath = normalize_relative_path(
        (string) ($image['relative_path'] ?? ''),
    );
    $oldStem = trim((string) pathinfo(
        $oldFilename !== '' ? $oldFilename : basename($oldRelativePath),
        PATHINFO_FILENAME,
    ));
    $oldRelativeStem = trim((string) pathinfo(
        basename($oldRelativePath),
        PATHINFO_FILENAME,
    ));
    if (
        $title === $oldFilename
        || $title === $oldStem
        || $title === $oldRelativeStem
    ) {
        return (string) pathinfo($newFilename, PATHINFO_FILENAME);
    }

    return $image['title'] ?? null;
}

/**
 * Remove stale generated ZIP archives after filenames change.
 *
 * @param array<int> $galleryIds Gallery ids value.
 * @return int Integer result for the caller.
 */
function media_renamer_clear_download_archives(array $galleryIds): int
{
    if (!function_exists('zip_cache_dir')) {
        return 0;
    }

    $galleryIds = array_values(array_unique(array_filter(
        array_map('intval', $galleryIds),
        static fn(int $id): bool => $id > 0,
    )));
    $rows = media_renamer_model_download_archives($galleryIds);
    if ($rows === []) {
        return 0;
    }

    $deleteIds = [];
    foreach ($rows as $row) {
        $filePath = (string) ($row['file_path'] ?? '');
        if (
            $filePath !== ''
            && is_file($filePath)
            && path_inside(zip_cache_dir(), $filePath)
        ) {
            @unlink($filePath);
        }
        $deleteIds[] = (int) ($row['id'] ?? 0);
    }

    return media_renamer_model_delete_download_archives($deleteIds);
}
