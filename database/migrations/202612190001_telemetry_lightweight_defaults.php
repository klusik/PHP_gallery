<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: database/migrations/202612190001_telemetry_lightweight_defaults.php
 * Module Type: Database Migration
 * Purpose: Seed lightweight SQL observations and aggregate-only media collection.
 * Responsibilities:
 *   - Preserve existing collection, privacy, sampling and retention settings.
 *   - Keep explicit detail choices through interrupted and repeated upgrades.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

return [
    'INSERT INTO telemetry_settings (setting_key, setting_value, updated_at)'
        . " VALUES ('telemetry_database_fingerprints_enabled', '0', NOW()),"
        . " ('telemetry_media_detail_enabled', '0', NOW())"
        . ' ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key)',
];
