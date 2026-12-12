<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/image_editor_mutations.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides image editor persistence use-cases above the image model layer.
 *
 * Responsibilities:
 *   - Persist semantic editable image fields
 *   - Keep timestamps and image-table SQL outside HTTP controllers
 *   - Share one persistence path between full Admin edit and inline edit workflows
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
 *   - Localization, tags, public-path regeneration, and responses stay with their existing orchestrators.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\now_sql;
use function Gallery\Models\image_model_find_by_id;
use function Gallery\Services\image_description_revision;
use function Gallery\Models\image_model_update_fields;
use function Gallery\Models\image_model_update_fields_guarded_by_description;

require_once __DIR__ . '/gallery_edit_concurrency.php';

/** Bound one image description to its physical MySQL TEXT storage capacity.
 * Type: int. Units: UTF-8 bytes. Scope: MySQL images.description TEXT storage.
 * Consumers: all Admin image editor mutation paths.
 * Rationale: validation before persistence prevents exceeding the column limit.
 * Value: 65,535 bytes, the maximum capacity of MySQL TEXT.
 */
const IMAGE_EDITOR_DESCRIPTION_MAX_BYTES = 65535;

/**
 * Report a stale description edit together with the authoritative current row.
 *
 * @param array<string,mixed>|null $image Current physical image row, if present.
 */
final class ImageEditorDescriptionConflict extends \RuntimeException
{
    /** @var array<string,mixed>|null */
    public readonly ?array $image;

    /**
     * Create a conflict carrying the current source identity and metadata.
     *
     * @param array<string,mixed>|null $image Current physical row, or null if missing.
     * @return void Initializes the conflict context.
     */
    public function __construct(?array $image)
    {
        parent::__construct('The image description changed while it was being edited.');
        $this->image = $image;
    }
}

/**
 * Validate source description bytes accepted by the existing TEXT column.
 *
 * @param string $description Exact submitted source description.
 * @return void Returns normally when the value fits valid UTF-8 TEXT storage.
 * @throws \InvalidArgumentException When the bytes are not valid UTF-8.
 * @throws \LengthException When the MySQL TEXT storage byte limit is exceeded.
 */
function image_editor_validate_description(string $description): void
{
    if (preg_match('//u', $description) !== 1) {
        throw new \InvalidArgumentException('The image description must be valid UTF-8.');
    }
    if (strlen($description) > IMAGE_EDITOR_DESCRIPTION_MAX_BYTES) {
        throw new \LengthException('The image description exceeds the storage limit.');
    }
}

/**
 * Persist a description-only edit with exact-byte optimistic concurrency.
 *
 * @param int $imageId Stable physical image identifier.
 * @param int $galleryId Expected physical source gallery.
 * @param string $expectedRevision Opaque token from the opened image.
 * @param string $description Exact replacement; empty text clears the caption.
 * @return array<string,mixed> Canonical current row, including exact source text.
 * @throws ImageEditorDescriptionConflict When the source changed or moved.
 * @throws \LengthException When the MySQL TEXT storage byte limit is exceeded.
 */
function image_editor_update_description(
    int $imageId,
    int $galleryId,
    string $expectedRevision,
    string $description,
): array {
    image_editor_validate_description($description);
    $current = image_model_find_by_id($imageId);
    if (
        !is_array($current)
        || (int) ($current['gallery_id'] ?? 0) !== $galleryId
    ) {
        throw new ImageEditorDescriptionConflict(
            is_array($current) ? $current : null,
        );
    }
    $currentDescription = $current['description'] ?? null;
    $currentCaption = (string) ($currentDescription ?? '');
    if (!hash_equals(
        image_description_revision($current),
        $expectedRevision,
    )) {
        // A retry after a lost acknowledgment succeeds only for its exact value.
        if ($currentCaption !== $description) {
            throw new ImageEditorDescriptionConflict($current);
        }
        gallery_visit_content_update([$galleryId]);
        return $current;
    }
    if ($currentCaption === $description) {
        return $current;
    }
    if ($currentCaption !== $description) {
        $written = image_model_update_fields_guarded_by_description(
            $imageId,
            $galleryId,
            ['description' => $description],
            is_string($currentDescription) ? $currentDescription : null,
            now_sql(),
        );
        if (!$written) {
            $current = image_model_find_by_id($imageId);
            if (
                !is_array($current)
                || (int) ($current['gallery_id'] ?? 0) !== $galleryId
                || (string) (($current['description'] ?? null) ?? '') !== $description
            ) {
                throw new ImageEditorDescriptionConflict(
                    is_array($current) ? $current : null,
                );
            }
            gallery_visit_content_update([$galleryId]);
            return $current;
        }
    }
    $updated = image_model_find_by_id($imageId);
    if (
        !is_array($updated)
        || (int) ($updated['gallery_id'] ?? 0) !== $galleryId
        || ($updated['description'] ?? null) !== $description
    ) {
        throw new ImageEditorDescriptionConflict(
            is_array($updated) ? $updated : null,
        );
    }
    gallery_visit_content_update([$galleryId]);
    return $updated;
}

/**
 * Persist full editor fields only if the opened source description is current.
 *
 * @param int $imageId Stable physical image identifier.
 * @param int $galleryId Expected physical source gallery.
 * @param array<string,mixed> $fields Semantic editable fields.
 * @param string $expectedRevision Revision from the opened full editor.
 * @return void Persists fields and refreshes the source membership.
 * @throws ImageEditorDescriptionConflict When a concurrent description edit won.
 */
function image_editor_update_fields_guarded(
    int $imageId,
    int $galleryId,
    array $fields,
    string $expectedRevision,
): void {
    if (array_key_exists('description', $fields)) {
        image_editor_validate_description((string) $fields['description']);
    }
    $current = image_model_find_by_id($imageId);
    if (
        !is_array($current)
        || (int) ($current['gallery_id'] ?? 0) !== $galleryId
        || !hash_equals(
            image_description_revision(
                is_array($current) ? $current : ['id' => $imageId],
            ),
            $expectedRevision,
        )
    ) {
        throw new ImageEditorDescriptionConflict(
            is_array($current) ? $current : null,
        );
    }
    $writer = array_key_exists('title', $fields) || array_key_exists('sort_order', $fields)
        ? gallery_edit_writer_begin() : null;
    try {
        if (!image_model_update_fields_guarded_by_description(
            $imageId,
            $galleryId,
            $fields,
            $current['description'] ?? null,
            now_sql(),
        )) {
            throw new ImageEditorDescriptionConflict(
                image_model_find_by_id($imageId),
            );
        }
    } finally {
        if ($writer !== null) {
            gallery_edit_writer_end($writer);
        }
    }
    $image = find_image($imageId, true);
    if (is_array($image)) {
        gallery_visit_content_update([(int) $image['gallery_id']]);
    }
}

/**
 * Persist semantic image editor fields and update the row timestamp.
 *
 * @param int $imageId Image identifier.
 * @param array{title?:string|null,description?:string|null,description_overlay_json?:string|null,visibility?:string,
 *     sort_order?:int,editorial_rating?:int|null,nsfw_enabled?:int,
 *     thumbnail_min_size?:int|null,thumbnail_max_size?:int|null} $fields
 *     Semantic fields admitted by the existing image model.
 * @return void Persists the fields and refreshes this source's membership only.
 * @throws GalleryEditConflict If another writer owns a name/order change.
 */
function image_editor_update_fields(int $imageId, array $fields): void
{
    // Inline edits also own two inputs to rename planning: title and order.
    $writer = array_key_exists('title', $fields) || array_key_exists('sort_order', $fields)
        ? gallery_edit_writer_begin() : null;
    try {
        image_model_update_fields($imageId, $fields, now_sql());
    } finally {
        if ($writer !== null) {
            gallery_edit_writer_end($writer);
        }
    }
    $image = find_image($imageId, true);
    if (is_array($image)) {
        gallery_visit_content_update([(int) $image['gallery_id']]);
    }
}
