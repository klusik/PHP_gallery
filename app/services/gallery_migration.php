<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/gallery_migration.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides gallery-to-gallery migration support over the existing API-key
 *   automation model.
 *
 * Responsibilities:
 *   - Build versioned gallery migration manifests
 *   - Validate exact-version compatibility for migration jobs
 *   - Persist small resumable migration job state files
 *   - Install originals, thumbnails, and gallery assets without regeneration
 *   - Keep outbound HTTP work bounded to one manifest or one ZIP package per request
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
 *   - Implementation lives in app/services/gallery_migration/; this file is the module entry point.
 *   - The require_once list preserves the historical app/services.php include contract.
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-09-06
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once dirname(__DIR__) . '/policy_constants.php';
require_once __DIR__ . '/gallery_edit_concurrency.php';
require_once __DIR__ . '/gallery_description_layout_compatibility.php';

/**
 * Identify the manifest contract version used by gallery migration peers.
 * Type: int. Units: protocol version. Scope: one migration manifest exchange.
 * Consumers: manifest creation and incoming manifest compatibility checks.
 * Rationale: Version 2 preserves the current source/target field contract.
 */
const GALLERY_MIGRATION_PROTOCOL_VERSION = 2;

/**
 * Retain the module's named HTTP timeout value without changing its public
 * namespace value.
 * Type: int. Units: seconds. Scope: intended migration request timeout.
 * Consumers: none in the current repository; the active timeout resolver uses
 *     GALLERY_MIGRATION_RECONNECT_SECONDS as its default instead.
 * Rationale: This declaration is currently unused; preserve it pending an
 *     owner decision about removal or a future explicit consumer.
 */
const GALLERY_MIGRATION_TIMEOUT_SECONDS = 45;

/**
 * Default the migration reconnect interval and timeout resolver fallback.
 * Type: int. Units: seconds. Scope: one resumable migration job/request.
 * Consumers: reconnect settings normalization and request timeout fallback.
 * Rationale: Thirty seconds bounds idle polling and remains the established
 *     service default.
 */
const GALLERY_MIGRATION_RECONNECT_SECONDS = 30;

/**
 * Bound the assets accepted or planned in one gallery migration package.
 * Type: int. Units: assets. Scope: one migration package/manifest.
 * Consumers: package planning, validation, and decoded manifest admission.
 * Rationale: 2048 caps large transfers and parsing work without changing the
 *     existing supported package size.
 */
const GALLERY_MIGRATION_PACKAGE_MAX_ASSETS = 2048;

// This module is split into focused part files under app/services/gallery_migration/.
// Shared constants stay above so every part resolves them in this namespace.
// Protocol compatibility, timeouts, and instance identity.
require_once __DIR__ . '/gallery_migration/versions.php';
// Request-owned transfer staging and cleanup; never accepts a browser-selected deletion path.
require_once __DIR__ . '/gallery_migration/temporary_files.php';
// Resumable job identity, persistence, and status reporting.
require_once __DIR__ . '/gallery_migration/jobs.php';
// Gallery and image metadata serialization.
require_once __DIR__ . '/gallery_migration/metadata.php';
// Asset enumeration, addressing, and source authorization.
require_once __DIR__ . '/gallery_migration/assets.php';
// Manifest construction, lookup, and validation.
require_once __DIR__ . '/gallery_migration/manifest.php';
// Bounded multi-asset transfer package planning.
require_once __DIR__ . '/gallery_migration/packages.php';
// Target gallery tree preparation and metadata application.
require_once __DIR__ . '/gallery_migration/target_setup.php';
// Asset installation and image row registration.
require_once __DIR__ . '/gallery_migration/install.php';
// Existing-file recovery for resumed migrations.
require_once __DIR__ . '/gallery_migration/recovery.php';
// Authenticated instance-to-instance HTTP transport.
require_once __DIR__ . '/gallery_migration/http.php';
