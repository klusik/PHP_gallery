<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/support/maintenance_center_checkpoint_fixture.php
 * Module Type: Regression Test Support
 *
 * Purpose:
 *   Provides deterministic clock and persisted-job seams for Maintenance Center tests.
 *
 * Responsibilities:
 *   - Supply a fixed SQL timestamp to the real Maintenance Center services
 *   - Persist and reload one actor-owned maintenance job through fixture globals
 *   - Model the schema revision and central mutation owner used by execution
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Core {
    /** Return the fixture's deterministic SQL timestamp.
     *
     * @return string Fixed MySQL DATETIME value used by checkpoint assertions.
     */
    function now_sql(): string
    {
        return '2026-01-02 03:04:05';
    }
}

namespace Gallery\Models {
    /** Load the fixture's persisted maintenance job by identifier.
     *
     * @param int $jobId Maintenance job identifier requested by the service.
     * @return array{id:int,actor_id:int,status:string,lock_key:?string,state_json:string,plan_json:string,...}|null
     *     Stored job row when identifiers match.
     */
    function maintenance_center_model_job(int $jobId): ?array
    {
        $row = $GLOBALS['maintenance_center_checkpoint_row'] ?? null;
        return is_array($row) && (int) ($row['id'] ?? 0) === $jobId
            ? $row
            : null;
    }

    /** Return the schema revision bound to the fixture plan.
     *
     * @return string Stable synthetic schema revision for plan freshness checks.
     */
    function maintenance_center_model_schema_revision(): string
    {
        return '1:fixture';
    }

    /** Return the fixture's current installation-wide mutation owner.
     *
     * @return array{id:int|string,actor_id:int|string,status:string,phase:string,updated_at:string}|null
     *     Owner projection when the stored row holds the central claim.
     */
    function maintenance_center_model_mutation_owner(): ?array
    {
        $row = $GLOBALS['maintenance_center_checkpoint_row'] ?? null;
        if (!is_array($row) || (string) ($row['lock_key'] ?? '') !== 'central') {
            return null;
        }
        return [
            'id' => $row['id'],
            'actor_id' => $row['actor_id'],
            'status' => (string) ($row['status'] ?? ''),
            'phase' => (string) ($row['phase'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /** Persist execution fields to the actor-owned fixture job row.
     *
     * @param int $jobId Maintenance job identifier being updated.
     * @param int $actorId Administrator identifier expected to own the row.
     * @param array{phase?:string,state_json?:string,progress_done?:int,progress_percent?:float,updated_at?:string,status?:string,finished_at?:string,lock_key?:?string,cancel_requested?:int,error_category?:?string,error_message?:?string} $fields Fields supplied by the production service.
     * @return bool True when matching persisted state was updated.
     */
    function maintenance_center_model_update_job(
        int $jobId,
        int $actorId,
        array $fields,
    ): bool {
        $row = $GLOBALS['maintenance_center_checkpoint_row'] ?? null;
        if (
            !is_array($row)
            || (int) ($row['id'] ?? 0) !== $jobId
            || (int) ($row['actor_id'] ?? 0) !== $actorId
        ) {
            return false;
        }
        $GLOBALS['maintenance_center_checkpoint_row'] = array_replace(
            $row,
            $fields,
        );
        return true;
    }

    /** Persist a terminal state and release the fixture's central mutation claim.
     *
     * @param int $jobId Maintenance job identifier being finished.
     * @param int $actorId Administrator identifier expected to own the row.
     * @param string $status Terminal lifecycle status.
     * @param string $phase Final lifecycle phase.
     * @param string $stateJson Serialized final state, including activity entries.
     * @param float $percent Final progress percentage.
     * @param string $now Deterministic completion timestamp.
     * @param string|null $errorCategory Optional stable failure category.
     * @param string|null $errorMessage Optional safe failure summary.
     * @return bool True when the actor-owned row was finalized.
     */
    function maintenance_center_model_finish_job(
        int $jobId,
        int $actorId,
        string $status,
        string $phase,
        string $stateJson,
        float $percent,
        string $now,
        ?string $errorCategory = null,
        ?string $errorMessage = null,
    ): bool {
        return maintenance_center_model_update_job($jobId, $actorId, [
            'status' => $status,
            'phase' => $phase,
            'state_json' => $stateJson,
            'progress_percent' => max(0.0, min(100.0, $percent)),
            'lock_key' => null,
            'cancel_requested' => 0,
            'error_category' => $errorCategory,
            'error_message' => $errorMessage,
            'updated_at' => $now,
            'finished_at' => $now,
        ]);
    }
}
