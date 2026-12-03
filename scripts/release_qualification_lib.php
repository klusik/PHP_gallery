<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/release_qualification_lib.php
 * Module Type: Release Qualification Library
 *
 * Purpose:
 *   Owns the release evidence schema and the ordered support-module contract.
 *
 * Responsibilities:
 *   - Bind manual review and audit evidence to versioned content snapshots
 *
 * Author:
 *   Rudolf Klusal
 * Contact:
 *   https://github.com/klusik
 * License:
 *   MIT License (see LICENSE file in repository)
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 * Last Updated:
 *   2026-09-20
 */

declare(strict_types=1);

namespace PhpGallery\ReleaseQualification;

/**
 * Version the persisted release-qualification record structure.
 * Type: integer. Units: record schema version.
 * Scope: serialized release-qualification records.
 * Consumers: record creation and schema validation.
 * Rationale: reject unsupported record layouts rather than interpreting them as current.
 */
const SCHEMA_VERSION = 1;

/**
 * Version the source-scope fingerprint contract independently of record layout.
 * Type: integer. Units: source-scope version.
 * Scope: release-qualification candidate fingerprints.
 * Consumers: fingerprint creation and record identity validation.
 * Rationale: allow scope semantics to evolve without conflating them with record schema.
 */
const SCOPE_VERSION = 1;

/**
 * Define the manual checks required before and after release publication.
 * Type: array<string,array{label:string,phase:string}>.
 * Units: check identifiers with a display label and lifecycle phase.
 * Scope: release-qualification records and operator completion workflow.
 * Consumers: record initialization, key validation and manual-check updates.
 * Rationale: keep the current publication checklist explicit and reject missing or unknown checks.
 */
const MANUAL_CHECKS = [
    'pdf-title' => [
        'label' => 'PDF title, target version and edition date',
        'phase' => 'pre-publication',
    ],
    'pdf-contents' => [
        'label' => 'PDF table of contents',
        'phase' => 'pre-publication',
    ],
    'pdf-index' => ['label' => 'PDF index', 'phase' => 'pre-publication'],
    'pdf-changed-pages' => [
        'label' => 'PDF changed feature sections',
        'phase' => 'pre-publication',
    ],
    'pdf-links-layout' => [
        'label' => 'PDF bookmarks, internal links and page layout',
        'phase' => 'pre-publication',
    ],
    'browser-smoke' => [
        'label' => 'Applicable browser smoke workflows',
        'phase' => 'pre-publication',
    ],
    'post-publication-smoke' => [
        'label' => 'Published updater, migrations, login, gallery and integrity smoke',
        'phase' => 'post-publication',
    ],
];

require_once __DIR__ . '/release_lib.php';
require_once __DIR__ . '/audit_lib.php';
require_once __DIR__ . '/release_qualification/fingerprint.php';
require_once __DIR__ . '/release_qualification/record.php';
require_once __DIR__ . '/release_qualification/audit.php';
require_once __DIR__ . '/release_qualification/preview.php';
require_once __DIR__ . '/release_qualification/cli.php';
