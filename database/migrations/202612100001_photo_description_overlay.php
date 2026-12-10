<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: database/migrations/202612100001_photo_description_overlay.php
 * Module Type: Database Migration
 *
 * Purpose:
 *   Store sparse, per-photo description overlay presentation overrides.
 *
 * Responsibilities:
 *   - Add nullable versioned JSON override storage to image rows
 *   - Preserve all existing descriptions and default viewer behavior
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - NULL means every field inherits the active gallery presentation.
 *   - No gallery defaults are copied into image rows.
 */

declare(strict_types=1);

return [
    'ALTER TABLE images ADD COLUMN description_overlay_json TEXT NULL AFTER description',
];
