<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/viewer_maintenance.php
 * Module Type: Service Module
 *
 * Purpose:
 *   Provides bounded cleanup for dormant viewer security and registration records.
 *
 * Responsibilities:
 *   - Remove expired one-time tokens, remember tokens, sessions, and share tokens in small batches
 *   - Remove viewer security events only after their retention deadline
 *   - Reconcile bounded viewer rate-limit and pending-registration storage through dedicated services
 *   - Continue expiry/data-retention cleanup even while viewer capabilities are disabled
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
 *   - Cleanup is intended for existing scheduled maintenance, never every normal request.
 *
 * Last Updated:
 *   2026-08-18
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\now_sql;
use function Gallery\Models\viewer_maintenance_model_delete_batch;

/**
 * Bound the amount of viewer security data deleted in one cleanup slice.
 * Type: int
 * Units: rows per request
 * Scope: default maximum deletion batch for viewer security maintenance
 * Consumers: viewer_maintenance_delete_batch
 * Rationale: cap database work and lock duration for each cooperative cleanup slice.
 * Value: 1,000 rows
 */
const VIEWER_MAINTENANCE_DEFAULT_DELETE_BATCH_LIMIT = 1000;

/**
 * Delete at most one bounded batch from an allowlisted viewer security table.
 *
 * @param string $kind Allowlisted semantic cleanup kind.
 * @param array<int,mixed> $params Fixed cleanup cutoff parameters.
 * @param int $limit Maximum rows deleted in this maintenance slice.
 * @return int Number of rows removed.
 */
function viewer_maintenance_delete_batch(
    string $kind,
    array $params,
    int $limit = VIEWER_MAINTENANCE_DEFAULT_DELETE_BATCH_LIMIT,
): int {
    return viewer_maintenance_model_delete_batch($kind, $params, $limit);
}

/**
 * Run one bounded viewer security cleanup slice.
 *
 * @return array<string,mixed> Cleanup counts or a fail-closed storage status.
 */
function viewer_security_maintenance_cleanup(): array
{
    $schema = schema_inspection_feature('viewer.security_maintenance', [
        schema_inspection_table('viewer_accounts'),
        schema_inspection_table('viewer_account_state'),
        schema_inspection_table('viewer_email_verification_tokens'),
        schema_inspection_table('viewer_password_reset_tokens'),
        schema_inspection_table('viewer_email_change_requests'),
        schema_inspection_table('viewer_remember_tokens'),
        schema_inspection_table('viewer_sessions'),
        schema_inspection_table('viewer_collection_share_tokens'),
        schema_inspection_table('viewer_security_events'),
        schema_inspection_table('viewer_rate_limit_buckets'),
        schema_inspection_table('viewer_rate_limits'),
        schema_inspection_table('viewer_invitations'),
        schema_inspection_table('viewer_registration_state'),
        schema_inspection_table('viewer_registration_requests'),
    ]);
    if (!schema_inspection_is_available($schema)) {
        return ['storage' => 'unavailable'];
    }

    $now = now_sql();
    $oldConsumedCutoff = date('Y-m-d H:i:s', time() - 604800);
    $result = [];
    $result['email_verification_tokens'] = viewer_maintenance_delete_batch('email_verification_tokens', [
        $now,
        $oldConsumedCutoff,
        $oldConsumedCutoff,
    ]);
    $result['password_reset_tokens'] = viewer_maintenance_delete_batch('password_reset_tokens', [
        $now,
        $oldConsumedCutoff,
        $oldConsumedCutoff,
    ]);
    $result['email_change_requests'] = viewer_maintenance_delete_batch('email_change_requests', [
        $now,
        $oldConsumedCutoff,
        $oldConsumedCutoff,
    ]);
    $result['remember_tokens'] = viewer_maintenance_delete_batch('remember_tokens', [
        $now,
        $oldConsumedCutoff,
    ]);
    $result['sessions'] = viewer_maintenance_delete_batch('sessions', [
        $now,
        $oldConsumedCutoff,
    ]);
    $result['collection_share_tokens'] = viewer_maintenance_delete_batch('collection_share_tokens', [
        $now,
        $oldConsumedCutoff,
    ]);
    $result['security_events'] = viewer_maintenance_delete_batch('security_events', [
        $now,
    ]);
    $result['rate_limits'] = viewer_rate_limit_cleanup();
    $result['registration'] = viewer_registration_maintenance_cleanup();
    $result['account_capacity'] = viewer_account_capacity_reconcile();
    return $result;
}
