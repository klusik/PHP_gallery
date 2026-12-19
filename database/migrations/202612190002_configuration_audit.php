<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: database/migrations/202612190002_configuration_audit.php
 * Module Type: Database migration
 * Purpose: Store the current Configuration Audit and account acknowledgements.
 * Responsibilities: Create replay-safe tables and initialize the singleton row.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

return [
    "CREATE TABLE IF NOT EXISTS configuration_audit_state (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
        published_generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
        last_attempt_at BIGINT UNSIGNED NULL,
        last_success_at BIGINT UNSIGNED NULL,
        last_duration_ms INT UNSIGNED NULL,
        outcome ENUM('never', 'running', 'succeeded', 'failed', 'superseded') NOT NULL DEFAULT 'never',
        revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        total INT UNSIGNED NOT NULL DEFAULT 0,
        non_default INT UNSIGNED NOT NULL DEFAULT 0,
        issues INT UNSIGNED NOT NULL DEFAULT 0,
        recommendations INT UNSIGNED NOT NULL DEFAULT 0,
        critical INT UNSIGNED NOT NULL DEFAULT 0,
        covered INT UNSIGNED NOT NULL DEFAULT 0,
        payload MEDIUMTEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "INSERT IGNORE INTO configuration_audit_state (id) VALUES (1)",
    "CREATE TABLE IF NOT EXISTS configuration_audit_acknowledgements (
        actor_id BIGINT UNSIGNED NOT NULL,
        finding_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        created_at BIGINT UNSIGNED NOT NULL,
        expires_at BIGINT UNSIGNED NULL,
        PRIMARY KEY (actor_id, finding_id),
        KEY configuration_audit_ack_expiry (expires_at),
        CONSTRAINT configuration_audit_ack_actor_fk FOREIGN KEY (actor_id)
            REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
