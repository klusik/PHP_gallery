<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_winapp.php
 * Module Type: Audit Evidence Validator
 * Purpose: Validate structured outcomes from the central WinApp unittest discovery.
 * Responsibilities:
 *   - Require complete per-test and fixture evidence before reporting WinApp coverage.
 *   - Reconcile ordinary, delegated and selected-ID reports with exact identity unions.
 *   - Preserve the unchanged full-suite and selected native diagnostic contracts.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace PhpGallery\Audit;

/**
 * Define the fixed full-suite partition count owned by the central audit.
 * @var int
 * Units: child processes. Scope: the optional partitioned WinApp full suite.
 * Consumers: audit_validate_winapp_report() and audit.php's coordinator call.
 * Rationale: retain seven exclusive groups (the viewer, four measured owners,
 * paired visuals and the crash-prone Tk shell class) and split the canonical
 * remainder into three class-preserving children. Linux/Xvfb runs 310 and
 * 8621 crashed in the Tk focus test and lost 537 identities; a fresh child
 * isolates its Tcl/Tk lifetime without changing its assertions. The full
 * process total becomes ten; existing child/run deadlines stay unchanged.
 */
const AUDIT_WINAPP_PARTITION_COUNT = 10;

/**
 * Define nonvisual partition count when Windows or macOS Qt delegates visuals.
 * @var int
 * Units: child processes. Scope: issue 445 Windows/macOS Qt qualification.
 * Consumers: audit_validate_winapp_report() and split coordinator invocation.
 * Rationale: retain the viewer, five isolated nonvisual classes and three
 * remainder shards under unchanged 90-second child/480-second run limits.
 */
const AUDIT_WINAPP_NONVISUAL_PARTITION_COUNT = 9;

/**
 * Identify the only class delegated to the separate visual audit suite.
 * @var string
 * Units: canonical unittest class identity. Scope: issue 445 Windows Qt split.
 * Scope: issue 445 Windows/macOS Qt split qualification.
 * Consumers: split partition proof and dedicated visual report validation.
 * Rationale: bind both audit suites to the existing paired production class.
 */
const AUDIT_WINAPP_DELEGATED_VISUAL_CLASS =
    'test_gui_visual_parity.VisualParityTests';

/**
 * Identify the independent Qt case that captures both SimBrief Photos previews.
 * @var string
 * Units: fully qualified unittest ID.
 * Scope: opt-in SimBrief Photos screenshot audit.
 * Consumers: audit_run_winapp() and audit_validate_winapp_report().
 * Rationale: Use the exact before-and-after case for selection and evidence
 * validation. The delegated visual class has its own identity.
 */
const AUDIT_WINAPP_SIMBRIEF_PREVIEW_TEST_ID =
    'test_qt_backend.QtBackendTests.test_photos_simbrief_gallery_preview_screenshots';

/**
 * Identify the opt-in Watcher journal capacity benchmark.
 * @var list<string>
 * Units: fully qualified unittest IDs. Scope: hosted capacity diagnostics.
 * Consumers: audit_run_winapp() and audit_validate_winapp_report().
 * Rationale: Keep 20k-generation scale measurements out of broad and baseline
 * replay profiles while preserving exact selected-test evidence.
 */
const AUDIT_WINAPP_WATCHER_CAPACITY_TEST_IDS = [
    'test_watch_queue_capacity.WatchQueueCapacityTests.test_journal_capacity_scaling',
];

/**
 * Identify the exact portable and native regressions in Watcher liveness checks.
 * @var list<string>
 * Units: fully qualified unittest IDs. Scope: opt-in Windows Watcher liveness audit.
 * Consumers: audit_run_winapp() and audit_validate_winapp_report().
 * Rationale: Bind each focused owner to the hosted report and require native
 * Tk and Qt cases without accepting broad suite discovery or skipped coverage.
 */
const AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS = [
    'test_app_linking.LinkingTransportTests.test_transport_observer_reports_live_phase_and_completion_event',
    'test_app_linking.NativeMediaTransportTests.test_loopback_upload_lost_reply_keeps_one_ambiguous_dispatch',
    'test_audit_reporting.AuditReportingTests.test_native_qt_delegation_keeps_exact_selected_class_ids',
    'test_audit_reporting.AuditReportingTests.test_native_qt_delegation_rejects_noncanonical_class_identity',
    'test_audit_reporting.AuditReportingTests.test_selected_cli_keeps_subset_reporting_and_skips_full_child_discovery',
    'test_flight_jobs.FlightJobsTests.test_legacy_revoke_allows_completed_unbound_history_and_blocks_alias',
    'test_flight_jobs.FlightJobsTests.test_workspace_lease_is_exclusive_and_releasable',
    'test_flight_jobs.FlightJobsTests.test_workspace_lease_reports_changed_identity_without_owner_data',
    'test_flight_recorder.FlightAnalysisReplayTests.test_terminal_checkpoint_readback_gates_analysis',
    'test_flight_recorder.FlightAnalysisReplayTests.test_terminal_checkpoint_reverification_detects_metadata_change',
    'test_flight_ui.FlightUITests.test_abandon_cleanup_is_bound_and_persistence_failure_is_retryable',
    'test_flight_ui.FlightUITests.test_analysis_wait_requires_live_recorder_terminal_checkpoint',
    'test_flight_ui.FlightUITests.test_legacy_revoke_refuses_while_profile_upload_owner_is_held',
    'test_flight_ui.FlightUITests.test_photo_only_finalization_skips_telemetry_analysis',
    'test_flight_ui.FlightUITests.test_photo_only_finish_does_not_wait_for_retired_recorder_or_utc',
    'test_flight_ui.FlightUITests.test_revoke_transport_uses_captured_fence_until_gui_acknowledges_cleanup',
    'test_flight_ui.FlightUITests.test_stop_stops_watcher_and_utc_but_leaves_ai_and_manual_alone',
    'test_flight_watch_drain.WatchDrainTests.test_accepted_drain_progresses_when_capture_discovery_fails',
    'test_flight_watch_drain.WatchDrainTests.test_desktop_interrupt_uses_background_retention_publisher',
    'test_flight_watch_drain.WatchDrainTests.test_item_capacity_refusal_keeps_accepted_head_eligible',
    'test_flight_watch_drain.WatchDrainTests.test_open_watched_folder_cancels_stale_selection',
    'test_flight_watch_drain.WatchDrainTests.test_open_watched_folder_keeps_filesystem_wait_off_tk',
    'test_flight_watch_drain.WatchDrainTests.test_open_watched_folder_start_error_retains_live_owner',
    'test_flight_watch_drain.WatchDrainTests.test_optional_recorder_prestart_failure_keeps_photo_owner_admissible',
    'test_flight_watch_drain.WatchDrainTests.test_optional_recorder_start_error_preserves_started_thread',
    'test_flight_watch_drain.WatchDrainTests.test_partial_recursive_scan_admits_safe_subtree_then_recovers_complete_scan',
    'test_flight_watch_drain.WatchDrainTests.test_partial_scan_in_progress_cannot_complete_finished_queue',
    'test_flight_watch_drain.WatchDrainTests.test_photo_only_qt_drain_ignores_retired_recorder_and_utc',
    'test_flight_watch_drain.WatchDrainTests.test_qt_start_capacity_handoff_refuses_before_creating_session',
    'test_flight_watch_drain.WatchDrainTests.test_real_worker_keeps_initial_boundary_uninitialized_on_partial_scan',
    'test_flight_watch_drain.WatchDrainTests.test_recoverable_import_review_defers_missing_source_probe_to_worker',
    'test_flight_watch_drain.WatchDrainTests.test_report_drain_requires_live_recorder_terminal_checkpoint',
    'test_flight_watch_drain.WatchDrainTests.test_retired_utc_reader_does_not_hold_photo_report_drain',
    'test_flight_watch_drain.WatchDrainTests.test_slow_optional_simconnect_read_does_not_hold_screenshot_upload',
    'test_flight_watch_drain.WatchDrainTests.test_start_manual_upload_defers_missing_source_probe_to_worker',
    'test_flight_watch_drain.WatchDrainTests.test_start_manual_upload_reports_live_restart_update_and_detail_fences',
    'test_flight_watch_drain.WatchDrainTests.test_tk_start_reports_existing_reset_restart_update_and_pending_fences',
    'test_flight_watch_drain.WatchDrainTests.test_watcher_start_error_cleans_prestart_only_and_retains_live_owner',
    'test_linked_upload.LinkedUploadTests.test_older_lease_is_never_stolen',
    'test_linked_upload.LinkedUploadTests.test_target_lease_refuses_competing_owner_and_preserves_replacement',
    'test_mode_coordinator.ModeCoordinatorTests.test_local_preflight_releases_mode_ticket_before_hash_work',
    'test_qt_backend.QtBackendTests.test_capture_admission_ignores_independent_preparation_and_read_owners',
    'test_qt_backend.QtBackendTests.test_full_event_mailbox_does_not_hold_receipt_progress',
    'test_qt_backend.QtBackendTests.test_import_capture_guard_tracks_live_upload_not_stale_presentation',
    'test_qt_backend.QtBackendTests.test_legacy_revoke_waits_for_consent_and_retries_only_local_cleanup',
    'test_qt_backend.QtBackendTests.test_qt_review_pins_the_secondary_upload_blocker',
    'test_qt_backend.QtBackendTests.test_qt_start_filesystem_wait_is_event_held_and_cancellable',
    'test_qt_backend.QtBackendTests.test_read_lane_owner_poll_recovers_a_dropped_wake',
    'test_qt_backend.QtBackendTests.test_read_lane_start_failure_releases_foreground_admission',
    'test_qt_backend.QtBackendTests.test_read_lane_terminal_and_stale_disposal_survive_callback_failures',
    'test_qt_backend.QtBackendTests.test_read_lane_terminal_is_independent_of_full_data_mailbox',
    'test_qt_backend.QtBackendTests.test_real_transport_keeps_qt_activity_review_and_retained_source',
    'test_qt_backend.QtBackendTests.test_recovery_intent_pending_blocks_qt_review_decisions',
    'test_qt_backend.QtBackendTests.test_retained_stop_projection_keeps_live_review_available',
    'test_qt_backend.QtBackendTests.test_watcher_progress_opens_review_before_optional_remote_preview',
    'test_redesign.ConfigStateTests.test_once_checks_retained_capture_scope_before_scanning',
    'test_redesign.ConfigStateTests.test_once_reports_live_transport_and_keeps_mode_owner_until_completion',
    'test_redesign.FlightDeliveryCoordinationTests.test_fresh_owner_clears_legacy_key_only_after_explicit_local_action',
    'test_redesign.IsolationAndCallbackTests.test_ai_worker_retains_active_state_until_heartbeat_returns',
    'test_redesign.IsolationAndCallbackTests.test_local_import_preflight_does_not_take_writer_pipeline_lease',
    'test_simconnect_flight.SimConnectFlightTests.test_stalled_optional_read_keeps_single_physical_owner',
    'test_support_report.SupportReportTests.test_live_snapshot_uses_only_fixed_cached_owner_fields',
    'test_upload_transport_recovery.UploadTransportRecoveryTests.test_subprocess_owns_profile_and_target_until_release',
    'test_uploader_fifo.UploaderFifoTests.test_force_stop_holds_pipeline_until_cutoff_readback_and_request_end',
    'test_uploader_fifo.UploaderFifoTests.test_held_initial_fingerprint_does_not_block_new_head_dispatch',
    'test_uploader_fifo.UploaderFifoTests.test_live_transport_event_keeps_review_passive_and_pipeline_fenced',
    'test_uploader_fifo.UploaderFifoTests.test_safe_retry_trace_is_a_a_b_c',
    'test_watch_force_finish.WatchForceFinishTests.test_late_ack_retains_source_and_real_leases_until_transport_returns',
    'test_watch_health.WatchHealthTests.test_active_physical_transport_never_becomes_a_failed_write',
    'test_watch_health.WatchHealthTests.test_cached_lease_owner_stage_reason_and_held_age_are_projected',
    'test_watch_health.WatchHealthTests.test_caption_and_tooltip_localize_all_owner_details',
    'test_watch_health.WatchHealthTests.test_completed_lifecycle_phase_does_not_remain_a_wait',
    'test_watch_health.WatchHealthTests.test_durable_force_finish_projects_retained_work',
    'test_watch_health.WatchHealthTests.test_elapsed_wall_jump_does_not_hide_monotonic_stall',
    'test_watch_health.WatchHealthTests.test_empty_active_capture_requires_responsive_producer_evidence',
    'test_watch_health.WatchHealthTests.test_empty_idle_queue_stays_healthy_despite_old_receipt',
    'test_watch_health.WatchHealthTests.test_future_ordinary_retry_waits_but_expired_cycle_can_stall',
    'test_watch_health.WatchHealthTests.test_in_flight_dispatch_keeps_receipt_unknown_after_prior_success',
    'test_watch_health.WatchHealthTests.test_incomplete_discovery_keeps_reason_and_checkpoint_age',
    'test_watch_health.WatchHealthTests.test_journal_failure_is_actionable_and_never_projects_healthy',
    'test_watch_health.WatchHealthTests.test_linked_transport_phase_age_and_dispatch_certainty_are_independent',
    'test_watch_health.WatchHealthTests.test_owner_ages_and_simultaneous_conditions_remain_distinct',
    'test_watch_health.WatchHealthTests.test_pre_dispatch_attempt_has_no_receipt_beside_prior_success',
    'test_watch_health.WatchHealthTests.test_publication_wait_exposes_phase_age_and_failed_outcome',
    'test_watch_health.WatchHealthTests.test_rate_limit_monotonic_deadline_survives_forward_wall_jump',
    'test_watch_health.WatchHealthTests.test_recent_pending_progress_is_not_labeled_as_a_stall',
    'test_watch_health.WatchHealthTests.test_recent_terminal_disposition_resets_stall_age',
    'test_watch_health.WatchHealthTests.test_transport_idle_and_unknown_are_explicit_states',
    'test_watch_health.WatchHealthTests.test_uncertain_head_waits_for_passive_transport_state_before_review',
    'test_watch_health.WatchHealthTests.test_unknown_transport_ownership_is_not_reported_as_failed',
    'test_watch_health.WatchHealthTests.test_valid_rate_limit_preserves_deadline_and_monotonic_age',
    'test_watch_queue.WatchQueueTests.test_active_capture_scope_blocks_overlap_until_exact_clean_cutoff',
    'test_watch_queue.WatchQueueTests.test_active_recovery_intent_defers_scan_without_false_freshness',
    'test_watch_queue.WatchQueueTests.test_active_scope_completion_preserves_journal_path_spelling',
    'test_watch_queue.WatchQueueTests.test_admission_reserve_keeps_room_to_acknowledge_existing_head',
    'test_watch_queue.WatchQueueTests.test_capacity_handoff_survives_queue_retirement_and_blocks_overlapping_scope',
    'test_watch_queue.WatchQueueTests.test_complete_discovery_carries_verified_selected_root_identity',
    'test_watch_queue.WatchQueueTests.test_force_finished_active_capture_witness_is_not_released',
    'test_watch_queue.WatchQueueTests.test_hard_limit_uses_exact_pretty_utf8_journal_bytes',
    'test_watch_queue.WatchQueueTests.test_lost_readback_after_replace_keeps_call_unconfirmed',
    'test_watch_queue.WatchQueueTests.test_partial_discovery_keeps_safe_candidates_and_reports_incomplete_subtree',
    'test_watch_queue.WatchQueueTests.test_partial_discovery_rechecks_ancestor_identity_before_admitting_descendants',
    'test_watch_queue.WatchQueueTests.test_partial_discovery_reports_unavailable_root_as_incomplete',
    'test_watch_queue.WatchQueueTests.test_partial_queue_admission_withholds_final_scan_barrier',
    'test_watch_queue.WatchQueueTests.test_pristine_prearmed_shell_closure_releases_only_exact_active_scope',
    'test_watch_queue.WatchQueueTests.test_recursive_discovery_refuses_a_directory_redirect_before_descent',
    'test_watch_queue.WatchQueueTests.test_reparse_tag_detection_keeps_provider_and_rejects_redirects',
    'test_watch_queue.WatchQueueTests.test_session_fallback_blocks_closure_until_registry_readback',
    'test_watch_queue.WatchQueueTests.test_strict_discovery_refuses_an_incomplete_initial_boundary',
    'test_watch_queue.WatchQueueTests.test_unreadable_capacity_handoff_fails_closed',
    'test_watch_queue.WatchQueueTests.test_unrelated_active_root_is_not_probed_during_start_guard',
    'test_watch_recovery.WatchRecoveryTests.test_passive_snapshot_ignores_gate_and_mutation_fails_fast',
    'test_watch_recovery.WatchRecoveryTests.test_prior_uncertainty_review_unblocks_unsent_head_without_ack',
    'test_watch_recovery.WatchRecoveryTests.test_rate_limited_upload_cannot_be_skipped',
    'test_watch_recovery.WatchRecoveryTests.test_stabilizing_source_can_be_skipped_only_without_live_transport',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_earlier_unknown_blocks_then_reviews_and_sends_same_head_once',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_held_source_read_keeps_journal_available_and_rejects_stale_head',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_interrupted_approval_retains_intent_when_source_changed',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_interrupted_approval_retains_intent_when_target_changes',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_lifecycle_wait_projection_does_not_take_journal_lock',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_multiple_unknown_markers_review_distinctly_and_keep_source_blocked',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_passive_recovery_snapshot_does_not_wait_for_consumer_gate',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_prior_unknown_marker_is_reviewed_by_fresh_owner_after_restart',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_recovery_snapshot_carries_exact_attempts_and_saved_retry_deadline',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_retry_after_validation_survives_queue_restart',
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_unresolved_intent_shows_retained_status_without_impossible_actions',
    'test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_force_finish_progress_action_desktop_and_narrow',
    'test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_native_dialog_actions_close_and_responsive_render',
    'test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_real_transport_keeps_tk_activity_review_and_retained_source',
    'test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_transport_active_keeps_local_review_and_disables_mutations',
    'test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_uncertain_finish_enters_needs_attention_without_waiting_forever',
    'test_watcher_continuation.DesktopCaptureRevocationTests.test_active_force_finish_publishes_before_stopping_exact_worker',
    'test_watcher_continuation.DesktopCaptureRevocationTests.test_active_linked_force_finish_keeps_the_captured_scope_and_target_lease',
    'test_watcher_continuation.DesktopCaptureRevocationTests.test_force_finish_refuses_after_finalizer_enters_report_analysis',
    'test_watcher_continuation.DesktopCaptureRevocationTests.test_idle_revoke_uses_finalizer_and_refuses_stale_local_cleanup',
    'test_watcher_continuation.DesktopCaptureRevocationTests.test_mode_presentation_cache_does_not_wait_for_settings_lock',
    'test_watcher_continuation.WatcherContinuationTests.test_lifecycle_result_fallback_recovers_lost_publication_wake',
    'test_watcher_continuation.WatcherContinuationTests.test_recovery_review_poll_times_out_without_releasing_live_owner',
    'test_watcher_continuation.WatcherContinuationTests.test_watch_diagnostic_uses_cached_health_while_journal_lock_is_held',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_cancel_after_durable_startup_receipt_never_starts_watcher',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_inspection_does_not_change_live_status_or_persisted_journal',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_primary_start_allows_cold_binding_to_reach_async_preflight',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_startup_filesystem_wait_is_event_held_and_cancellable',
    'test_watcher_liveness_workload.WatcherLivenessWorkloadTests.test_mixed_faults_preserve_useful_progress',
];

/**
 * Validate a complete version-one WinApp unittest evidence document.
 *
 * The report records unittest callbacks; aggregate counts alone never establish
 * individual test coverage. Invalid or incomplete documents return no trusted
 * per-test counts and include a stable reason for the audit task.
 * The default requires complete discovery; only an explicit diagnostic caller
 * may require the narrower native-viewer pattern instead.
 *
 * @param array<string,mixed> $report Untrusted schema-1 object with exactly `schema_version:int`, `successful:bool`, `runtime:{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:{start_directory:'winapp/tests',pattern:'test_*.py'|'test_native_gallery_*.py',runner:'unittest.TextTestRunner',verbosity:1}}`, `counts:{total:int,passed:int,failed:int,errors:int,skipped:int,expected_failures:int,unexpected_successes:int,subtest_failures:int,subtest_errors:int,subtest_skips:int,fixture_errors:int,fixture_skips:int}`, `tests:list<{id:string,status:'PASS'|'FAIL'|'ERROR'|'SKIP'|'EXPECTED_FAILURE'|'UNEXPECTED_SUCCESS',duration_seconds:int|float,reason:?string,subtests:list<{id:string,status:'FAIL'|'ERROR'|'SKIP',reason:string}>}>`, `fixture_errors:list<{phase:'setUpClass'|'tearDownClass'|'setUpModule'|'tearDownModule',id:string,reason:string}>` and same-shaped `fixture_skips`; partitioned mode additionally requires one ordered process record per configured partition and complete proof identity lists.
 * @return array{valid:bool,reason:?string,successful:?bool,runtime:array{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:array{start_directory:string,pattern:string,runner:string,verbosity:int}}|null,counts:array{total:int,passed:int,failed:int,errors:int,skipped:int,expected_failures:int,unexpected_successes:int,subtest_failures:int,subtest_errors:int,subtest_skips:int,fixture_errors:int,fixture_skips:int},tests:list<array{id:string,status:string,reason:?string,duration_seconds:float,subtests:list<array{id:string,status:string,reason:string}>}>,fixture_errors:list<array{phase:string,id:string,reason:string}>,fixture_skips:list<array{phase:string,id:string,reason:string}>,partition_processes?:list<array{partition:int,test_count:int,exit_code:?int,timed_out:bool,duration_seconds:float,report_present:bool,report_valid:bool,report_successful:?bool,coverage_complete:bool,expected_test_ids:list<string>,observed_test_ids:list<string>}>,partition_proof?:array{partition_count:int,complete:bool,exact_union:bool,expected_test_ids:list<string>,observed_test_ids:list<string>,total_duration_seconds:int|float,delegated_test_ids?:list<string>,canonical_test_ids?:list<string>}|null,gaps:list<string>} Validated schema-v1 evidence with calculated counts and coverage.
 * @param bool $nativeOnly Require the explicit native-viewer diagnostic pattern instead of complete discovery; default false never accepts a diagnostic as full evidence.
 * @param bool $partitioned Require the configured partition count and complete identity proof; default false retains the original schema contract.
 * @param bool $delegatedVisual Require the split proof with exactly one delegated visual class.
 * @param list<string>|null $selectedTestIds Require the exact ordered visual, SimBrief, or Watcher liveness IDs when non-null.
 */
function audit_validate_winapp_report(
    array $report,
    bool $nativeOnly = false,
    bool $partitioned = false,
    bool $delegatedVisual = false,
    ?array $selectedTestIds = null,
): array
{
    $emptyCounts = [
        'total' => 0,
        'passed' => 0,
        'failed' => 0,
        'errors' => 0,
        'skipped' => 0,
        'expected_failures' => 0,
        'unexpected_successes' => 0,
        'subtest_failures' => 0,
        'subtest_errors' => 0,
        'subtest_skips' => 0,
        'fixture_errors' => 0,
        'fixture_skips' => 0,
    ];
    $invalid = static function (string $reason) use (
        $report,
        $emptyCounts,
        $partitioned,
        $delegatedVisual,
    ): array {
        $result = [
            'valid' => false,
            'reason' => $reason,
            'successful' => is_bool($report['successful'] ?? null)
                ? $report['successful']
                : null,
            'runtime' => null,
            'counts' => $emptyCounts,
            'tests' => [],
            'fixture_errors' => [],
            'fixture_skips' => [],
            'gaps' => [],
        ];
        if ($partitioned) {
            $result['partition_processes'] = [];
            $result['partition_proof'] = null;
        }
        return $result;
    };
    $expectedTopKeys = [
        'schema_version',
        'successful',
        'runtime',
        'counts',
        'tests',
        'fixture_errors',
        'fixture_skips',
    ];
    if ($partitioned) {
        $expectedTopKeys[] = 'partition_processes';
        $expectedTopKeys[] = 'partition_proof';
    }
    $actualTopKeys = array_keys($report);
    sort($expectedTopKeys, SORT_STRING);
    sort($actualTopKeys, SORT_STRING);
    if (
        $actualTopKeys !== $expectedTopKeys
        || ($report['schema_version'] ?? null) !== 1
    ) {
        return $invalid('missing-or-unsupported-report-schema');
    }

    $partitionFailure = false;
    $partitionProcesses = [];
    $partitionProof = null;
    if ($partitioned) {
        $rawProcesses = $report['partition_processes'];
        $rawProof = $report['partition_proof'];
        if (!is_array($rawProcesses) || !array_is_list($rawProcesses)
            || count($rawProcesses) !== (
                $delegatedVisual
                    ? AUDIT_WINAPP_NONVISUAL_PARTITION_COUNT
                    : AUDIT_WINAPP_PARTITION_COUNT
            )
            || !is_array($rawProof)
            || array_is_list($rawProof)) {
            return $invalid('invalid-partition-evidence');
        }
        $expectedProofKeys = [
            'partition_count', 'complete', 'exact_union', 'expected_test_ids',
            'observed_test_ids', 'total_duration_seconds',
        ];
        if ($delegatedVisual) {
            $expectedProofKeys[] = 'delegated_test_ids';
            $expectedProofKeys[] = 'canonical_test_ids';
        }
        $actualProofKeys = array_keys($rawProof);
        sort($expectedProofKeys, SORT_STRING);
        sort($actualProofKeys, SORT_STRING);
        if ($actualProofKeys !== $expectedProofKeys
            || $rawProof['partition_count'] !== (
                $delegatedVisual
                    ? AUDIT_WINAPP_NONVISUAL_PARTITION_COUNT
                    : AUDIT_WINAPP_PARTITION_COUNT
            )
            || !is_bool($rawProof['complete'])
            || !is_bool($rawProof['exact_union'])
            || !is_array($rawProof['expected_test_ids'])
            || !array_is_list($rawProof['expected_test_ids'])
            || !is_array($rawProof['observed_test_ids'])
            || !array_is_list($rawProof['observed_test_ids'])
            || (!is_int($rawProof['total_duration_seconds'])
                && !is_float($rawProof['total_duration_seconds']))
            || !is_finite((float) $rawProof['total_duration_seconds'])
            || $rawProof['total_duration_seconds'] < 0) {
            return $invalid('invalid-partition-proof');
        }
        $expectedIds = $rawProof['expected_test_ids'];
        $observedIds = $rawProof['observed_test_ids'];
        if (!array_is_list($expectedIds) || !array_is_list($observedIds)
            || count(array_filter($expectedIds, 'is_string')) !== count($expectedIds)
            || count(array_filter($observedIds, 'is_string')) !== count($observedIds)) {
            return $invalid('invalid-partition-test-identities');
        }
        $delegatedIds = [];
        $canonicalIds = [];
        if ($delegatedVisual) {
            $delegatedIds = $rawProof['delegated_test_ids'] ?? null;
            $canonicalIds = $rawProof['canonical_test_ids'] ?? null;
            if (!is_array($delegatedIds) || !array_is_list($delegatedIds)
                || !is_array($canonicalIds) || !array_is_list($canonicalIds)
                || count(array_filter($delegatedIds, 'is_string')) !== count($delegatedIds)
                || count(array_filter($canonicalIds, 'is_string')) !== count($canonicalIds)
                || $delegatedIds === []
                || count($delegatedIds) !== count(array_unique($delegatedIds))
                || count($canonicalIds) !== count(array_unique($canonicalIds))
                || count($canonicalIds) !== count($expectedIds) + count($delegatedIds)
                || count(array_unique(array_merge($expectedIds, $delegatedIds)))
                    !== count($canonicalIds)
                || array_diff($canonicalIds, array_merge($expectedIds, $delegatedIds)) !== []
                || array_diff(array_merge($expectedIds, $delegatedIds), $canonicalIds) !== []) {
                return $invalid('invalid-delegated-visual-identity-proof');
            }
            foreach ($delegatedIds as $testId) {
                if (!str_starts_with(
                    $testId,
                    AUDIT_WINAPP_DELEGATED_VISUAL_CLASS . '.',
                )) {
                    return $invalid('unexpected-delegated-visual-test-class');
                }
            }
        }
        $exactUnion = count($expectedIds) > 0
            && count($expectedIds) === count(array_unique($expectedIds))
            && count($observedIds) === count(array_unique($observedIds))
            && count($expectedIds) === count($observedIds)
            && array_diff($expectedIds, $observedIds) === []
            && array_diff($observedIds, $expectedIds) === [];
        $partitionComplete = $exactUnion;
        $partitionExpectedIds = [];
        $partitionObservedIds = [];
        $classOwners = [];
        foreach ($rawProcesses as $index => $processRecord) {
            $processKeys = [
                'partition', 'test_count', 'exit_code', 'timed_out',
                'duration_seconds', 'report_present', 'report_valid',
                'report_successful',
                'coverage_complete', 'expected_test_ids', 'observed_test_ids',
            ];
            if (!is_array($processRecord) || array_is_list($processRecord)) {
                return $invalid('invalid-partition-process');
            }
            $actualProcessKeys = array_keys($processRecord);
            sort($processKeys, SORT_STRING);
            sort($actualProcessKeys, SORT_STRING);
            if ($actualProcessKeys !== $processKeys
                || $processRecord['partition'] !== $index + 1
                || !is_int($processRecord['test_count'])
                || $processRecord['test_count'] < 1
                || (!is_int($processRecord['exit_code'])
                    && $processRecord['exit_code'] !== null)
                || !is_bool($processRecord['timed_out'])
                || (!is_int($processRecord['duration_seconds'])
                    && !is_float($processRecord['duration_seconds']))
                || !is_finite((float) $processRecord['duration_seconds'])
                || $processRecord['duration_seconds'] < 0
                || !is_bool($processRecord['report_present'])
                || !is_bool($processRecord['report_valid'])
                || ($processRecord['report_valid']
                    && !$processRecord['report_present'])
                || (!$processRecord['report_valid']
                    && $processRecord['report_successful'] !== null)
                || ($processRecord['report_valid']
                    && !is_bool($processRecord['report_successful']))
                || (!is_bool($processRecord['report_successful'])
                    && $processRecord['report_successful'] !== null)
                || !is_bool($processRecord['coverage_complete'])
                || !is_array($processRecord['expected_test_ids'])
                || !array_is_list($processRecord['expected_test_ids'])
                || !is_array($processRecord['observed_test_ids'])
                || !array_is_list($processRecord['observed_test_ids'])
                || count(array_filter(
                    $processRecord['expected_test_ids'],
                    'is_string',
                )) !== count($processRecord['expected_test_ids'])
                || count(array_filter(
                    $processRecord['observed_test_ids'],
                    'is_string',
                )) !== count($processRecord['observed_test_ids'])
                || $processRecord['test_count']
                    !== count($processRecord['expected_test_ids'])) {
                return $invalid('invalid-partition-process');
            }
            $shardComplete = $processRecord['expected_test_ids']
                === $processRecord['observed_test_ids'];
            if ($processRecord['coverage_complete'] !== $shardComplete) {
                return $invalid('partition-shard-proof-mismatch');
            }
            foreach ($processRecord['expected_test_ids'] as $testId) {
                $separator = strrpos($testId, '.');
                if ($separator === false) {
                    return $invalid('invalid-partition-test-identities');
                }
                $classId = substr($testId, 0, $separator);
                if (isset($classOwners[$classId])
                    && $classOwners[$classId] !== $index + 1) {
                    return $invalid('partition-split-test-class');
                }
                $classOwners[$classId] = $index + 1;
            }
            array_push($partitionExpectedIds, ...$processRecord['expected_test_ids']);
            array_push($partitionObservedIds, ...$processRecord['observed_test_ids']);
            $partitionComplete = $partitionComplete
                && $processRecord['coverage_complete'];
            $partitionFailure = $partitionFailure
                || $processRecord['exit_code'] !== 0
                || $processRecord['timed_out']
                || !$processRecord['report_present']
                || !$processRecord['report_valid']
                || $processRecord['report_successful'] !== true
                || !$processRecord['coverage_complete'];
            $partitionProcesses[] = $processRecord;
        }
        $sortedExpectedIds = $expectedIds;
        $sortedPartitionExpectedIds = $partitionExpectedIds;
        $sortedObservedIds = $observedIds;
        $sortedPartitionObservedIds = $partitionObservedIds;
        sort($sortedExpectedIds, SORT_STRING);
        sort($sortedPartitionExpectedIds, SORT_STRING);
        sort($sortedObservedIds, SORT_STRING);
        sort($sortedPartitionObservedIds, SORT_STRING);
        if ($sortedExpectedIds !== $sortedPartitionExpectedIds
            || $sortedObservedIds !== $sortedPartitionObservedIds
            || $rawProof['exact_union'] !== $exactUnion
            || $rawProof['complete'] !== $partitionComplete) {
            return $invalid('partition-proof-does-not-match-identities');
        }
        $partitionFailure = $partitionFailure || !$partitionComplete;
        $partitionProof = $rawProof;
    }
    if (!is_bool($report['successful'])) {
        return $invalid('invalid-successful-flag');
    }

    $runtime = $report['runtime'];
    $runtimeKeys = [
        'python_version',
        'python_implementation',
        'platform',
        'executable',
        'suite_settings',
    ];
    if (!is_array($runtime) || array_is_list($runtime)) {
        return $invalid('invalid-runtime-metadata');
    }
    $actualRuntimeKeys = array_keys($runtime);
    sort($runtimeKeys, SORT_STRING);
    sort($actualRuntimeKeys, SORT_STRING);
    if ($actualRuntimeKeys !== $runtimeKeys) {
        return $invalid('incomplete-runtime-metadata');
    }
    foreach ([
        'python_version',
        'python_implementation',
        'platform',
        'executable',
    ] as $key) {
        if (
            !is_string($runtime[$key])
            || trim($runtime[$key]) === ''
            || strlen($runtime[$key]) > 4096
        ) {
            return $invalid('invalid-runtime-metadata');
        }
    }
    $suiteSettings = $runtime['suite_settings'];
    $expectedSuiteSettings = [
        'start_directory' => 'winapp/tests',
        'pattern' => $nativeOnly ? 'test_native_gallery_*.py' : 'test_*.py',
        'runner' => 'unittest.TextTestRunner',
        'verbosity' => 1,
    ];
    if ($selectedTestIds !== null) {
        $expectedSuiteSettings['partition_selection'] = 'selected-id-subset';
    }
    $suiteSettingKeys = array_keys($expectedSuiteSettings);
    $actualSuiteSettingKeys = is_array($suiteSettings)
        ? array_keys($suiteSettings)
        : [];
    sort($suiteSettingKeys, SORT_STRING);
    sort($actualSuiteSettingKeys, SORT_STRING);
    if (
        !is_array($suiteSettings)
        || array_is_list($suiteSettings)
        || $actualSuiteSettingKeys !== $suiteSettingKeys
    ) {
        return $invalid('unexpected-unittest-suite-settings');
    }
    foreach ($expectedSuiteSettings as $key => $expectedValue) {
        if ($suiteSettings[$key] !== $expectedValue) {
            return $invalid('unexpected-unittest-suite-settings');
        }
    }

    $countKeys = array_keys($emptyCounts);
    $reportedCounts = $report['counts'];
    if (!is_array($reportedCounts) || array_is_list($reportedCounts)) {
        return $invalid('invalid-counts-object');
    }
    $actualCountKeys = array_keys($reportedCounts);
    sort($countKeys, SORT_STRING);
    sort($actualCountKeys, SORT_STRING);
    if ($actualCountKeys !== $countKeys) {
        return $invalid('incomplete-counts-object');
    }
    foreach ($countKeys as $key) {
        if (!is_int($reportedCounts[$key]) || $reportedCounts[$key] < 0) {
            return $invalid('invalid-count-value');
        }
    }

    $rawTests = $report['tests'];
    if (!is_array($rawTests) || !array_is_list($rawTests)) {
        return $invalid('missing-or-empty-test-results');
    }
    $rawFixtureErrors = $report['fixture_errors'];
    if (!is_array($rawFixtureErrors) || !array_is_list($rawFixtureErrors)) {
        return $invalid('invalid-fixture-errors');
    }
    $rawFixtureSkips = $report['fixture_skips'];
    if (!is_array($rawFixtureSkips) || !array_is_list($rawFixtureSkips)) {
        return $invalid('invalid-fixture-skips');
    }
    if (!$partitioned && $rawTests === [] && $rawFixtureErrors === []
        && $rawFixtureSkips === []) {
        return $invalid('missing-or-empty-test-results');
    }

    $allowedStatuses = [
        'PASS',
        'FAIL',
        'ERROR',
        'SKIP',
        'EXPECTED_FAILURE',
        'UNEXPECTED_SUCCESS',
    ];
    $computed = $emptyCounts;
    $tests = [];
    $gaps = [];
    $seenTestIds = [];
    foreach ($rawTests as $test) {
        $expectedTestKeys = [
            'id',
            'status',
            'duration_seconds',
            'reason',
            'subtests',
        ];
        if (!is_array($test) || array_is_list($test)) {
            return $invalid('invalid-test-result');
        }
        $actualTestKeys = array_keys($test);
        sort($expectedTestKeys, SORT_STRING);
        sort($actualTestKeys, SORT_STRING);
        if ($actualTestKeys !== $expectedTestKeys) {
            return $invalid('incomplete-test-result');
        }
        $id = $test['id'];
        $status = $test['status'];
        $duration = $test['duration_seconds'];
        $reason = $test['reason'];
        $subtests = $test['subtests'];
        if (
            !is_string($id)
            || trim($id) === ''
            || strlen($id) > 4096
            || preg_match('/[\x00-\x1F\x7F]/', $id) === 1
            || isset($seenTestIds[$id])
        ) {
            return $invalid('invalid-or-duplicate-test-id');
        }
        if (!is_string($status) || !in_array($status, $allowedStatuses, true)) {
            return $invalid('unknown-test-status');
        }
        if (
            (
                !is_int($duration)
                && !is_float($duration)
            )
            || !is_finite((float) $duration)
            || $duration < 0
        ) {
            return $invalid('invalid-test-duration');
        }
        if (
            $reason !== null
            && (
                !is_string($reason)
                || strlen($reason) > 16384
            )
        ) {
            return $invalid('invalid-test-reason');
        }
        if ($status === 'PASS' && $reason !== null) {
            return $invalid('passing-test-has-reason');
        }
        if (
            in_array(
                $status,
                ['FAIL', 'ERROR', 'SKIP', 'EXPECTED_FAILURE'],
                true,
            )
            && (
                !is_string($reason)
                || trim($reason) === ''
            )
        ) {
            return $invalid('test-outcome-missing-reason');
        }
        if (!is_array($subtests) || !array_is_list($subtests)) {
            return $invalid('invalid-subtest-list');
        }
        $seenSubtestIds = [];
        $normalizedSubtests = [];
        $hasFailingSubtest = false;
        $hasSkippedSubtest = false;
        foreach ($subtests as $subtest) {
            $expectedSubtestKeys = ['id', 'status', 'reason'];
            if (!is_array($subtest) || array_is_list($subtest)) {
                return $invalid('invalid-subtest-result');
            }
            $actualSubtestKeys = array_keys($subtest);
            sort($expectedSubtestKeys, SORT_STRING);
            sort($actualSubtestKeys, SORT_STRING);
            if ($actualSubtestKeys !== $expectedSubtestKeys) {
                return $invalid('incomplete-subtest-result');
            }
            $subtestId = $subtest['id'];
            $subtestStatus = $subtest['status'];
            $subtestReason = $subtest['reason'];
            if (
                !is_string($subtestId)
                || trim($subtestId) === ''
                || strlen($subtestId) > 4096
                || preg_match('/[\x00-\x1F\x7F]/', $subtestId) === 1
                || isset($seenSubtestIds[$subtestId])
            ) {
                return $invalid('invalid-or-duplicate-subtest-id');
            }
            if (
                !is_string($subtestStatus)
                || !in_array($subtestStatus, ['FAIL', 'ERROR', 'SKIP'], true)
            ) {
                return $invalid('unknown-subtest-status');
            }
            if (
                !is_string($subtestReason)
                || trim($subtestReason) === ''
                || strlen($subtestReason) > 16384
            ) {
                return $invalid('invalid-subtest-reason');
            }
            $seenSubtestIds[$subtestId] = true;
            $normalizedSubtests[] = [
                'id' => $subtestId,
                'status' => $subtestStatus,
                'reason' => $subtestReason,
            ];
            $subtestCounter = match ($subtestStatus) {
                'FAIL' => 'subtest_failures',
                'ERROR' => 'subtest_errors',
                'SKIP' => 'subtest_skips',
            };
            $computed[$subtestCounter]++;
            if (in_array($subtestStatus, ['FAIL', 'ERROR'], true)) {
                $hasFailingSubtest = true;
                $gaps[] =
                    $id
                    . ' subtest '
                    . $subtestId
                    . ' '
                    . $subtestStatus
                    . ': '
                    . $subtestReason;
            } elseif ($subtestStatus === 'SKIP') {
                $hasSkippedSubtest = true;
                $gaps[] =
                    $id . ' subtest ' . $subtestId . ' SKIP: ' . $subtestReason;
            }
        }
        if (
            (
                $hasFailingSubtest
                && !in_array($status, ['FAIL', 'ERROR'], true)
            )
            || (
                $hasSkippedSubtest
                && $status === 'PASS'
            )
        ) {
            return $invalid('parent-outcome-inconsistent-with-subtest');
        }
        $seenTestIds[$id] = true;
        $computed['total']++;
        $counter = match ($status) {
            'PASS' => 'passed',
            'FAIL' => 'failed',
            'ERROR' => 'errors',
            'SKIP' => 'skipped',
            'EXPECTED_FAILURE' => 'expected_failures',
            'UNEXPECTED_SUCCESS' => 'unexpected_successes',
        };
        $computed[$counter]++;
        if ($status === 'SKIP') {
            $gaps[] = $id . ' SKIP: ' . $reason;
        } elseif ($status === 'EXPECTED_FAILURE') {
            $gaps[] = $id . ' EXPECTED_FAILURE: ' . $reason;
        } elseif ($status === 'UNEXPECTED_SUCCESS') {
            $gaps[] = $id . ' UNEXPECTED_SUCCESS';
        } elseif (in_array($status, ['FAIL', 'ERROR'], true)) {
            $gaps[] = $id . ' ' . $status . ': ' . $reason;
        }
        $tests[] = [
            'id' => $id,
            'status' => $status,
            'reason' => $reason,
            'duration_seconds' => (float) $duration,
            'subtests' => $normalizedSubtests,
        ];
    }

    if ($partitioned) {
        $reportedTestIds = array_column($tests, 'id');
        $observedTestIds = $partitionProof['observed_test_ids'];
        $reportedProcessTests = array_sum(array_column(
            $partitionProcesses,
            'test_count',
        ));
        $sortedReportedIds = $reportedTestIds;
        $sortedObservedIds = $observedTestIds;
        sort($sortedReportedIds, SORT_STRING);
        sort($sortedObservedIds, SORT_STRING);
        if ($sortedReportedIds !== $sortedObservedIds
            || $reportedProcessTests !== count($partitionProof['expected_test_ids'])) {
            return $invalid('partition-report-identities-disagree');
        }
        if ($partitionFailure) {
            $gaps[] = 'Partition child exit, report or complete identity proof failed.';
        }
    }
    if ($selectedTestIds !== null) {
        if (!array_is_list($selectedTestIds)
            || $selectedTestIds === []
            || count($selectedTestIds) !== count(array_unique($selectedTestIds))
            || count(array_filter($selectedTestIds, 'is_string')) !== count($selectedTestIds)
            || array_column($tests, 'id') !== $selectedTestIds) {
            return $invalid('selected-test-identities-do-not-match');
        }
        if ($selectedTestIds !== [AUDIT_WINAPP_SIMBRIEF_PREVIEW_TEST_ID]
            && $selectedTestIds !== AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS
            && $selectedTestIds !== AUDIT_WINAPP_WATCHER_CAPACITY_TEST_IDS) {
            foreach ($selectedTestIds as $testId) {
                if (!str_starts_with(
                    $testId,
                    AUDIT_WINAPP_DELEGATED_VISUAL_CLASS . '.',
                )) {
                    return $invalid('unexpected-selected-test-class');
                }
            }
        }
    }

    $fixtureErrors = [];
    $fixtureSkips = [];
    $seenFixtureIds = [];
    $allowedFixturePhases = [
        'setUpClass',
        'tearDownClass',
        'setUpModule',
        'tearDownModule',
    ];
    foreach ($rawFixtureErrors as $fixtureError) {
        $expectedFixtureKeys = ['phase', 'id', 'reason'];
        if (!is_array($fixtureError) || array_is_list($fixtureError)) {
            return $invalid('invalid-fixture-error');
        }
        $actualFixtureKeys = array_keys($fixtureError);
        sort($expectedFixtureKeys, SORT_STRING);
        sort($actualFixtureKeys, SORT_STRING);
        if (
            $actualFixtureKeys !== $expectedFixtureKeys
            || !is_string($fixtureError['phase'])
            || trim($fixtureError['phase']) === ''
            || !in_array($fixtureError['phase'], $allowedFixturePhases, true)
            || strlen($fixtureError['phase']) > 256
            || !is_string($fixtureError['id'])
            || trim($fixtureError['id']) === ''
            || strlen($fixtureError['id']) > 4096
            || !is_string($fixtureError['reason'])
            || trim($fixtureError['reason']) === ''
            || strlen($fixtureError['reason']) > 16384
        ) {
            return $invalid('invalid-fixture-error');
        }
        $fixtureIdentity = $fixtureError['id'];
        if (isset($seenFixtureIds[$fixtureIdentity])) {
            return $invalid('duplicate-fixture-identity');
        }
        $seenFixtureIds[$fixtureIdentity] = true;
        $fixtureErrors[] = [
            'phase' => $fixtureError['phase'],
            'id' => $fixtureError['id'],
            'reason' => $fixtureError['reason'],
        ];
        $gaps[] =
            $fixtureError['id']
            . ' fixture '
            . $fixtureError['phase']
            . ': '
            . $fixtureError['reason'];
    }
    foreach ($rawFixtureSkips as $fixtureSkip) {
        $expectedFixtureKeys = ['phase', 'id', 'reason'];
        if (!is_array($fixtureSkip) || array_is_list($fixtureSkip)) {
            return $invalid('invalid-fixture-skip');
        }
        $actualFixtureKeys = array_keys($fixtureSkip);
        sort($expectedFixtureKeys, SORT_STRING);
        sort($actualFixtureKeys, SORT_STRING);
        if (
            $actualFixtureKeys !== $expectedFixtureKeys
            || !is_string($fixtureSkip['phase'])
            || trim($fixtureSkip['phase']) === ''
            || !in_array($fixtureSkip['phase'], $allowedFixturePhases, true)
            || strlen($fixtureSkip['phase']) > 256
            || !is_string($fixtureSkip['id'])
            || trim($fixtureSkip['id']) === ''
            || strlen($fixtureSkip['id']) > 4096
            || !is_string($fixtureSkip['reason'])
            || trim($fixtureSkip['reason']) === ''
            || strlen($fixtureSkip['reason']) > 16384
        ) {
            return $invalid('invalid-fixture-skip');
        }
        $fixtureIdentity = $fixtureSkip['id'];
        if (isset($seenFixtureIds[$fixtureIdentity])) {
            return $invalid('duplicate-fixture-identity');
        }
        $seenFixtureIds[$fixtureIdentity] = true;
        $fixtureSkips[] = [
            'phase' => $fixtureSkip['phase'],
            'id' => $fixtureSkip['id'],
            'reason' => $fixtureSkip['reason'],
        ];
        $gaps[] =
            $fixtureSkip['id']
            . ' fixture '
            . $fixtureSkip['phase']
            . ' SKIP: '
            . $fixtureSkip['reason'];
    }
    $computed['fixture_errors'] = count($fixtureErrors);
    $computed['errors'] += count($fixtureErrors);
    $computed['fixture_skips'] = count($fixtureSkips);
    foreach ($countKeys as $key) {
        if ($computed[$key] !== $reportedCounts[$key]) {
            return $invalid('reported-counts-do-not-match-outcomes');
        }
    }

    $hasFailure =
        $computed['failed'] > 0
        || $computed['errors'] > 0
        || $computed['unexpected_successes'] > 0
        || $computed['subtest_failures'] > 0
        || $computed['subtest_errors'] > 0
        || $computed['fixture_errors'] > 0;
    if ($report['successful'] === ($hasFailure || $partitionFailure)) {
        return $invalid('successful-flag-disagrees-with-outcomes');
    }

    $validated = [
        'valid' => true,
        'reason' => null,
        'successful' => $report['successful'],
        'runtime' => [
            'python_version' => $runtime['python_version'],
            'python_implementation' => $runtime['python_implementation'],
            'platform' => $runtime['platform'],
            'executable' => $runtime['executable'],
            'suite_settings' => $expectedSuiteSettings,
        ],
        'counts' => $computed,
        'tests' => $tests,
        'fixture_errors' => $fixtureErrors,
        'fixture_skips' => $fixtureSkips,
        'gaps' => $gaps,
    ];
    if ($partitioned) {
        $validated['partition_processes'] = $partitionProcesses;
        $validated['partition_proof'] = $partitionProof;
    }
    return $validated;
}

/**
 * Evaluate the adapter's saved JSON together with its real process outcome.
 *
 * A zero process exit is insufficient without a complete report, and a report
 * cannot erase a timeout or a nonzero process result. Missing or malformed
 * JSON on an otherwise successful process is blocked evidence.
 *
 * @param string|null $contents Exact saved adapter report bytes, or null when the output file is missing or unreadable.
 * @param array{exit_code:?int,timed_out:bool,duration_seconds:int|float} $process Bounded process result returned by the central audit runner.
 * @param bool $nativeOnly Validate only the explicitly selected native viewer pattern.
 * @param bool $partitioned Validate ordered children and their exact identity union.
 * @param bool $delegatedVisual Require canonical IDs to include the split visual class.
 * @param list<string>|null $selectedTestIds Require this exact selected test order.
 * @return array{status:string,valid:bool,reason:?string,successful:?bool,runtime:array{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:array{start_directory:string,pattern:string,runner:string,verbosity:int}}|null,counts:array{total:int,passed:int,failed:int,errors:int,skipped:int,expected_failures:int,unexpected_successes:int,subtest_failures:int,subtest_errors:int,subtest_skips:int,fixture_errors:int,fixture_skips:int},tests:list<array{id:string,status:string,reason:?string,duration_seconds:float,subtests:list<array{id:string,status:string,reason:string}>}>,fixture_errors:list<array{phase:string,id:string,reason:string}>,fixture_skips:list<array{phase:string,id:string,reason:string}>,partition_processes?:list<array{partition:int,test_count:int,exit_code:?int,timed_out:bool,duration_seconds:float,report_present:bool,report_valid:bool,report_successful:?bool,coverage_complete:bool,expected_test_ids:list<string>,observed_test_ids:list<string>}>,partition_proof?:array{partition_count:int,complete:bool,exact_union:bool,expected_test_ids:list<string>,observed_test_ids:list<string>,total_duration_seconds:int|float,delegated_test_ids?:list<string>,canonical_test_ids?:list<string>}|null,gaps:list<string>,process:array{exit_code:?int,timed_out:bool,duration_seconds:float},problems:list<string>} Normalized status and validated evidence.
 */
function audit_evaluate_winapp_report(
    ?string $contents,
    array $process,
    bool $nativeOnly = false,
    bool $partitioned = false,
    bool $delegatedVisual = false,
    ?array $selectedTestIds = null,
): array
{
    $empty = audit_validate_winapp_report(
        [], $nativeOnly, $partitioned, $delegatedVisual, $selectedTestIds,
    );
    $decoded = $contents === null ? null : json_decode($contents, true);
    $validation = is_array($decoded)
        ? audit_validate_winapp_report(
            $decoded, $nativeOnly, $partitioned, $delegatedVisual, $selectedTestIds,
        )
        : $empty;
    if (!$validation['valid']) {
        $validation['reason'] = $contents === null
            ? 'missing-report-file'
            : (
                json_last_error() === JSON_ERROR_NONE
                    ? $validation['reason']
                    : 'malformed-report-json'
            );
    }

    $exitCode = is_int($process['exit_code'] ?? null)
        ? $process['exit_code']
        : null;
    $timedOut = is_bool($process['timed_out'] ?? null)
        ? $process['timed_out']
        : true;
    $duration = $process['duration_seconds'] ?? null;
    $validDuration =
        (is_int($duration) || is_float($duration))
        && is_finite((float) $duration)
        && $duration >= 0;
    $normalizedProcess = [
        'exit_code' => $exitCode,
        'timed_out' => $timedOut,
        'duration_seconds' => $validDuration ? (float) $duration : 0.0,
    ];
    $problems = [];
    if (!$validation['valid']) {
        $problems[] =
            'WinApp structured report is unavailable or invalid: '
            . ($validation['reason'] ?? 'unknown reason')
            . '.';
    }
    if ($timedOut) {
        $problems[] = 'Python WinApp unittest discovery timed out.';
    }
    if ($exitCode !== 0) {
        $problems[] =
            'Python WinApp reporting adapter exited with code '
            . ($exitCode ?? 'unavailable')
            . '.';
    }
    if (!$validDuration) {
        $problems[] = 'Python WinApp process duration is unavailable or invalid.';
    }
    if ($validation['valid'] && !$validation['successful']) {
        $problems[] = 'WinApp unittest reported unsuccessful outcomes.';
    }

    $partitionChildFailed = false;
    foreach ($validation['partition_processes'] ?? [] as $partitionProcess) {
        $partitionChildFailed = $partitionChildFailed
            || ($partitionProcess['exit_code'] ?? null) !== 0
            || ($partitionProcess['timed_out'] ?? true)
            || !($partitionProcess['report_present'] ?? false)
            || !($partitionProcess['report_valid'] ?? false)
            || ($partitionProcess['report_successful'] ?? null) !== true
            || !($partitionProcess['coverage_complete'] ?? false);
    }
    $processFailed = $timedOut || $exitCode !== 0 || !$validDuration
        || $partitionChildFailed;
    $status = $processFailed
        ? STATUS_FAIL
        : (
            !$validation['valid']
                ? ($partitioned ? STATUS_FAIL : STATUS_BLOCKED)
                : (!$validation['successful'] ? STATUS_FAIL : STATUS_PASS)
        );
    $livenessSkipped = $selectedTestIds === AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS
        && $validation['valid']
        && ($validation['counts']['passed'] !== count($selectedTestIds)
            || $validation['counts']['skipped'] > 0
            || $validation['counts']['subtest_skips'] > 0
            || $validation['counts']['fixture_skips'] > 0);
    if ($livenessSkipped) {
        $status = STATUS_FAIL;
        $problems[] = 'Selected Watcher liveness tests did not all pass.';
    }
    $capacitySkipped = $selectedTestIds === AUDIT_WINAPP_WATCHER_CAPACITY_TEST_IDS
        && $validation['valid']
        && ($validation['counts']['passed'] !== count($selectedTestIds)
            || $validation['counts']['skipped'] > 0
            || $validation['counts']['subtest_skips'] > 0
            || $validation['counts']['fixture_skips'] > 0);
    if ($capacitySkipped) {
        $status = STATUS_FAIL;
        $problems[] = 'Selected Watcher capacity benchmark did not fully pass.';
    }
    $result = [
        'status' => $status,
        'valid' => $validation['valid'],
        'reason' => $validation['reason'],
        'successful' => $validation['successful'],
        'runtime' => $validation['runtime'],
        'counts' => $validation['counts'],
        'tests' => $validation['tests'],
        'fixture_errors' => $validation['fixture_errors'],
        'fixture_skips' => $validation['fixture_skips'],
        'gaps' => $validation['gaps'],
        'process' => $normalizedProcess,
        'problems' => $problems,
    ];
    if ($partitioned) {
        $result['partition_processes'] = $validation['partition_processes'];
        $result['partition_proof'] = $validation['partition_proof'];
    }
    return $result;
}
