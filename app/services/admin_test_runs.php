<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/admin_test_runs.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides opt-in, administrator-triggered full request test runs for public and Smart Galleries.
 *
 * Responsibilities:
 *   - Create short-lived test-run contexts without exposing diagnostics to anonymous visitors
 *   - Record request/bootstrap/session/maintenance/dispatch/database/process lifecycle details
 *   - Track all PHP requests caused by one browser test through sidecar files and measure concurrency
 *   - Inventory safe application caches, updater/maintenance states, locks, PHP runtime resources, and worker caps
 *   - Persist a detailed JSON report and optional ZIP download artifact under the application cache directory
 *   - Keep the diagnostic runner bounded so the test itself does not become a load generator
 *   - Own the shared module constants and load the part files below in dependency order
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
 *   - Implementation lives in app/services/admin_test_runs/; this file is the module entry point.
 *   - The require_once list preserves the historical app/services.php include contract.
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *   - Test runs never sleep to simulate throttling and never intentionally create parallel PHP probes.
 *
 * Last Updated:
 *   2026-09-06
 */

declare(strict_types=1);

namespace Gallery\Services;

// Keep request_data() available when this service module is loaded in isolation.
require_once dirname(__DIR__) . '/request_data.php';

/**
 * Name the cookie carrying the current administrator test-run token.
 * Type: string. Units: cookie name.
 * Scope: one browser's active Admin test-run context.
 * Consumers: context cookie issuance and removal.
 * Rationale: keep the session cookie identity stable across service parts.
 */
const ADMIN_TEST_RUN_COOKIE = 'gallery_admin_test_run';

/**
 * Bound how long an Admin test-run context remains valid.
 * Type: integer. Units: seconds from run creation.
 * Scope: active Admin test-run cookie and persisted run context.
 * Consumers: context validation, cookie expiry and run lifecycle metadata.
 * Rationale: retire stale instrumentation state without retaining it indefinitely.
 */
const ADMIN_TEST_RUN_TTL_SECONDS = 600;

/**
 * Identify the structure version of persisted Admin test-run reports.
 * Type: integer. Units: report schema version.
 * Scope: stored test-run report payloads.
 * Consumers: lifecycle report payload creation.
 * Rationale: permit explicit interpretation of persisted report shape.
 */
const ADMIN_TEST_RUN_SCHEMA_VERSION = 2;

/**
 * Identify the diagnostics implementation that produced a test-run report.
 * Type: string. Units: diagnostic build identifier.
 * Scope: persisted Admin test-run diagnostics.
 * Consumers: run lifecycle report metadata.
 * Rationale: distinguish diagnostic revisions without changing report schema.
 */
const ADMIN_TEST_RUN_DIAGNOSTICS_VERSION = '20260821-admin-test-run-v1.1.3';

/**
 * Bound database query events recorded for one instrumented PHP request.
 * Type: integer. Units: query events per request.
 * Scope: Admin test-run database instrumentation.
 * Consumers: query event recording cap.
 * Rationale: limit report growth for requests with unusually many queries.
 */
const ADMIN_TEST_RUN_MAX_DB_EVENTS_PER_REQUEST = 2500;

/**
 * Bound filesystem entries inspected during one cache snapshot.
 * Type: integer. Units: entries per cache scan.
 * Scope: Admin test-run cache diagnostics.
 * Consumers: cache scanner entry cap and progress metadata.
 * Rationale: prevent a large cache tree from causing unbounded diagnostic work.
 */
const ADMIN_TEST_RUN_CACHE_SCAN_ENTRY_CAP = 25000;

/**
 * Bound the single-pass cache inventory used by Admin test-run analysis.
 * Type: float. Units: milliseconds per traversal.
 * Scope: default cache inventory time budget when no caller override is set.
 * Consumers: admin_test_run_cache_inventory_single_pass().
 * Rationale: let analysis return a partial inventory before a slow cache walk stalls the report.
 */
const ADMIN_TEST_RUN_CACHE_SCAN_TIME_BUDGET_MS = 250.0;

/**
 * Bound the number of persisted diagnostic reports retained by cleanup.
 * Type: integer. Units: report files.
 * Scope: Admin test-run artifact retention.
 * Consumers: artifact retention metadata and cleanup pruning.
 * Rationale: keep report count finite even when individual files are small.
 */
const ADMIN_TEST_RUN_MAX_REPORTS = 20;

/**
 * Bound aggregate bytes retained for Admin test-run reports.
 * Type: integer. Units: bytes across retained reports.
 * Scope: Admin test-run artifact retention.
 * Consumers: retention metadata and cleanup pruning.
 * Rationale: cap disk use independently of report count.
 */
const ADMIN_TEST_RUN_MAX_REPORT_STORAGE_BYTES = 209715200;

/**
 * Bound filesystem entries processed by a single cleanup operation.
 * Type: integer. Units: entries per cleanup call.
 * Scope: Admin test-run artifact and cache cleanup.
 * Consumers: cleanup loops and continuation state.
 * Rationale: preserve responsiveness by yielding after a finite amount of work.
 */
const ADMIN_TEST_RUN_CLEANUP_ENTRY_CAP = 2000;

/**
 * Bound elapsed work for each Admin test-run cleanup slice.
 * Type: float. Units: milliseconds per cleanup call.
 * Scope: Admin test-run artifact and cache cleanup.
 * Consumers: cleanup deadlines and continuation state.
 * Rationale: keep cleanup responsive even when individual filesystem operations are slow.
 */
const ADMIN_TEST_RUN_CLEANUP_TIME_BUDGET_MS = 80.0;

// This module is split into focused part files under app/services/admin_test_runs/.
// Shared constants stay above so every part resolves them in this namespace.
// Run token validation and filesystem path resolution.
require_once __DIR__ . '/admin_test_runs/paths.php';
// Artifact persistence, bounded pruning, and ZIP packaging.
require_once __DIR__ . '/admin_test_runs/storage.php';
// Active-run cookie, ownership checks, and target normalization.
require_once __DIR__ . '/admin_test_runs/context.php';
// Bounded runtime, cache, lock, and subsystem snapshots.
require_once __DIR__ . '/admin_test_runs/snapshot.php';
// Run creation, per-request boundaries, and finalization.
require_once __DIR__ . '/admin_test_runs/lifecycle.php';
// Hot-path instrumentation recorded during an active run.
require_once __DIR__ . '/admin_test_runs/recording.php';
// Concurrency and database summaries over recorded requests.
require_once __DIR__ . '/admin_test_runs/summary.php';
// Admin side-panel rendering for test runs.
require_once __DIR__ . '/admin_test_runs/panel.php';
