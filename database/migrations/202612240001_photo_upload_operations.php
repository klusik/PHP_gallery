<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: database/migrations/202612240001_photo_upload_operations.php
 * Module Type: Database Migration
 * Purpose: Persist exact companion photo upload intents and receipts.
 * Responsibilities:
 *   - Serialize admission by upload operation identity
 *   - Retain replay fences after image, gallery or authorization removal
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

return [
    "CREATE TABLE IF NOT EXISTS photo_upload_operations (
        operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        principal_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        gallery_id BIGINT UNSIGNED NOT NULL,
        gallery_root_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_size BIGINT UNSIGNED NOT NULL,
        destination_name VARCHAR(255) NULL,
        staged_device BIGINT UNSIGNED NULL,
        staged_inode BIGINT UNSIGNED NULL,
        image_id BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL,
        committed_at DATETIME NULL,
        postprocessed_at DATETIME NULL,
        PRIMARY KEY (operation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
