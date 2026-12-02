<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: database/migrations/202612020001_ai_claim_recovery.php
 * Module Type: Database Migration
 *
 * Purpose:
 *   Adds bounded idempotency records for restart-safe AI queue claims.
 *
 * Responsibilities:
 *   - Bind one hashed client attempt to its exact authenticated claim scope
 *   - Retain claimed, empty, and terminal outcomes for a bounded interval
 *   - Serialize duplicate attempt admission through a unique key
 *   - Preserve a monotonic per-key admission floor after attempt pruning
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
 *   - Raw attempt identifiers and API credentials are never stored.
 *   - Keep comments and docstrings intact when modifying this file.
 */

declare(strict_types=1);

return [
    "CREATE TABLE IF NOT EXISTS image_ai_claim_recovery_clocks (
        upload_token_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        admission_floor_epoch BIGINT UNSIGNED NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL,
        CONSTRAINT image_ai_claim_recovery_clock_token_foreign
            FOREIGN KEY (upload_token_id)
            REFERENCES gallery_upload_tokens(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS image_ai_claim_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        attempt_hash CHAR(64) NOT NULL,
        upload_token_id BIGINT UNSIGNED NOT NULL,
        gallery_id BIGINT UNSIGNED NOT NULL,
        worker_id VARCHAR(190) NOT NULL,
        model_name VARCHAR(120) NOT NULL,
        model_version VARCHAR(120) NOT NULL,
        lease_seconds INT UNSIGNED NOT NULL,
        job_id BIGINT UNSIGNED NULL,
        claim_token_hash CHAR(64) NOT NULL,
        state ENUM('pending','claimed','empty','succeeded','failed') NOT NULL,
        retain_until DATETIME NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY image_ai_claim_attempt_hash_unique (attempt_hash),
        KEY image_ai_claim_attempt_retention_index (retain_until),
        KEY image_ai_claim_attempt_token_retention_index (upload_token_id, retain_until),
        KEY image_ai_claim_attempt_scope_index (upload_token_id, gallery_id, worker_id),
        KEY image_ai_claim_attempt_job_token_index (job_id, claim_token_hash),
        CONSTRAINT image_ai_claim_attempt_token_foreign
            FOREIGN KEY (upload_token_id)
            REFERENCES gallery_upload_tokens(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
