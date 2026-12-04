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
 * Rationale: retain eight exclusive groups (two viewer slices, four measured
 * owners, paired visuals and the crash-prone Tk shell class), split the
 * measured Watcher restart class into two exact method groups, and divide the
 * canonical remainder into four class-preserving children. Linux/Xvfb runs 310 and
 * 8621 crashed in the Tk focus test and lost 537 identities; a fresh child
 * isolates its Tcl/Tk lifetime without changing its assertions. Windows runs
 * 46786222307 and its retry timed out in the remainder child during
 * WatcherRestartNativeTests; the completed class measured 39.27 seconds, and
 * isolation keeps modeled remainder children below 77 seconds. The full
 * run 46882130908 exhausted the final remainder child after 650 of 726 cases;
 * run 46889997728 put all seven restart IDs in one 90-second child. Two exact
 * restart groups and four remainder children spread measured work. The process
 * total becomes fourteen; existing child/run deadlines stay unchanged.
 */
const AUDIT_WINAPP_PARTITION_COUNT = 14;

/**
 * Define nonvisual partition count when Windows or macOS Qt delegates visuals.
 * @var int
 * Units: child processes. Scope: issue 445 Windows/macOS Qt qualification.
 * Consumers: audit_validate_winapp_report() and split coordinator invocation.
 * Rationale: retain two viewer slices, five isolated nonvisual classes, two
 * restart method groups and four remainder shards under unchanged 90-second
 * child/480-second run limits.
 */
const AUDIT_WINAPP_NONVISUAL_PARTITION_COUNT = 13;

/**
 * Define the first Windows diagnostic segment as the first canonical groups.
 * @var int
 * Units: canonical child partitions. Scope: explicit Windows diagnostic mode.
 * Consumers: audit_validate_winapp_report().
 * Rationale: six groups fit one independent runner while keeping the original
 * coordinator child timeout and complete report validation.
 */
const AUDIT_WINAPP_WINDOWS_FIRST_SEGMENT_PARTITION_COUNT = 6;

/**
 * Define the second Windows diagnostic segment as the remaining canonical groups.
 * @var int
 * Units: canonical child partitions. Scope: explicit Windows diagnostic mode.
 * Consumers: audit_validate_winapp_report().
 * Rationale: eight groups complete the fourteen-partition plan after the first six
 * groups run on the other independent runner.
 */
const AUDIT_WINAPP_WINDOWS_SECOND_SEGMENT_PARTITION_COUNT = 8;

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
 * Identify the command discovery regression cases on native desktops.
 * @var list<string>
 * Units: fully qualified unittest IDs. Scope: focused WinApp command help audit.
 * Consumers: audit_run_winapp() and audit_validate_winapp_report().
 * Rationale: Keep native Help, keyboard focus and locale evidence available
 * when unrelated ordinary partitions cannot complete on a hosted desktop.
 */
const AUDIT_WINAPP_COMMAND_HELP_TEST_IDS = [
    'test_application_shell.ApplicationShellTests.test_menu_routes_commands_to_their_task_menus',
    'test_command_help_gui.CommandHelpQtTests.test_contextual_f1_and_repeated_open_close',
    'test_command_help_gui.CommandHelpQtTests.test_hidden_menu_bar_provides_the_real_path',
    'test_command_help_gui.CommandHelpQtTests.test_real_menu_search_navigation_and_show_do_not_dispatch',
    'test_command_help_gui.CommandHelpQtTests.test_saved_report_menu_uses_existing_actions_and_gates',
    'test_command_help_gui.CommandHelpTkTests.test_f1_escape_and_repeated_panel_lifecycle',
    'test_command_help_gui.CommandHelpTkTests.test_help_opens_inside_the_saved_reports_grab',
    'test_command_help_gui.CommandHelpTkTests.test_search_navigation_and_show_preserve_real_menu_routes',
    'test_help_search.HelpSearchTests.test_case_accents_czech_alias_and_hyphen_normalize',
    'test_help_search.HelpSearchTests.test_context_availability_and_live_breadcrumbs_do_not_stale_cache',
    'test_help_search.HelpSearchTests.test_context_breaks_duplicate_label_ties_but_not_stronger_matches',
    'test_help_search.HelpSearchTests.test_empty_query_returns_all_topics_with_context_first',
    'test_help_search.HelpSearchTests.test_exact_and_prefix_label_matches_rank_first',
    'test_help_search.HelpSearchTests.test_group_order_and_deterministic_duplicate_label_results',
    'test_help_search.HelpSearchTests.test_partial_multiword_typos_do_not_return_unrelated_entries',
    'test_help_search.HelpSearchTests.test_path_description_alias_and_multiple_words_are_searchable',
    'test_help_search.HelpSearchTests.test_shortcut_chords_and_conservative_typo_are_searchable',
    'test_help_search.HelpSearchTests.test_timing_observation_is_finite_without_machine_threshold',
    'test_localization.CatalogTests.test_catalogs_cover_literals_and_keep_format_fields',
    'test_localization.NativeLocalizationTests.test_settings_menu_choices_and_restart_action_in_every_locale',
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
    'test_activity_writer.ActivityWriterTests.test_held_activity_sidecar_does_not_block_real_import_save',
    'test_activity_writer.ActivityWriterTests.test_transient_sidecar_write_reuses_exact_batch',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_ai_journal_is_independent_of_accepted_work',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_capability_probe_recovers_after_server_pause_without_new_claim',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_claim_nonce_uses_server_clock_and_is_not_bearer_token',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_completion_direction_is_durable_and_cannot_be_reversed',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_failed_completion_marker_stops_before_mutation_admission',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_failed_required_write_does_not_publish_claim_intent',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_journal_persists_only_non_secret_attempt_and_reads_it_back',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_key_rotation_and_issuer_change_select_separate_journals',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_live_completion_marker_waits_without_reanalysis',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_live_uncertain_completion_reloads_marker_before_next_status',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_malformed_journal_fails_closed',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_pending_intent_blocks_legacy_fallback_after_downgrade',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_process_replacement_recovers_lost_claim_reply',
    'test_ai_worker_recovery.AIClaimRecoveryTests.test_unknown_status_reissues_only_the_persisted_attempt',
    'test_app_linking.LinkingDeliveryTests.test_discovery_transport_failure_does_not_request_new_consent',
    'test_app_linking.LinkingDeliveryTests.test_held_discovery_headers_keep_saved_link_passive_and_local_account_progressing',
    'test_app_linking.LinkingDeliveryTests.test_pre_dispatch_refresh_failure_keeps_saved_link_retryable',
    'test_app_linking.LinkingTransportTests.test_foreground_stays_ahead_of_sustained_preloads',
    'test_app_linking.LinkingTransportTests.test_held_response_headers_retain_slot_until_next_caller_progresses',
    'test_app_linking.LinkingTransportTests.test_late_dns_does_not_start_connection_and_bounds_new_workers',
    'test_app_linking.LinkingTransportTests.test_tcp_connect_deadline_keeps_owner_and_prevents_late_tls',
    'test_app_linking.LinkingTransportTests.test_tls_handshake_deadline_retains_one_physical_owner_and_bounds_next_caller',
    'test_app_linking.LinkingTransportTests.test_transport_failed_start_fences_delayed_target',
    'test_app_linking.LinkingTransportTests.test_transport_keeps_its_fifo_ticket_across_cancellation_polls',
    'test_app_linking.LinkingTransportTests.test_transport_observer_reports_live_phase_and_completion_event',
    'test_app_linking.LinkingTransportTests.test_transport_start_exception_retains_admitted_worker',
    'test_app_linking.NativeMediaSessionTests.test_foreground_detail_bypasses_held_thumbnail_cache_lock',
    'test_app_linking.NativeMediaTransportTests.test_loopback_upload_disconnect_mid_body_keeps_one_dispatch',
    'test_app_linking.NativeMediaTransportTests.test_loopback_upload_lost_reply_keeps_one_ambiguous_dispatch',
    'test_application_shell.ApplicationShellTests.test_support_log_reader_coalesces_and_fences_old_generation',
    'test_application_shell.ApplicationShellTests.test_support_reader_start_exception_after_entry_retains_owner',
    'test_application_shell.ApplicationShellTests.test_support_reader_start_refusal_fences_late_target',
    'test_audit_reporting.AuditReportingTests.test_native_qt_delegation_keeps_exact_selected_class_ids',
    'test_audit_reporting.AuditReportingTests.test_native_qt_delegation_rejects_noncanonical_class_identity',
    'test_audit_reporting.AuditReportingTests.test_selected_cli_keeps_subset_reporting_and_skips_full_child_discovery',
    'test_canvas_renderer_setting.CanvasRendererSettingTests.test_blocked_immediate_save_rolls_back_without_write',
    'test_canvas_renderer_setting.CanvasRendererSettingTests.test_failed_immediate_save_restores_saved_switch',
    'test_canvas_renderer_setting.CanvasRendererSettingTests.test_setting_save_does_not_hot_switch_current_process',
    'test_credential_refresh_fence.CredentialRefreshFenceTests.test_pre_dispatch_abort_preserves_exact_original_credential',
    'test_credential_refresh_fence.CredentialRefreshFenceTests.test_pre_dispatch_abort_refuses_changed_original_or_marker',
    'test_flight_delivery.FlightDeliveryTests.test_response_body_requires_declared_content_length_at_eof',
    'test_flight_delivery.FlightDeliveryTests.test_slow_response_body_reconciles_without_upload_replay',
    'test_flight_jobs.FlightJobsTests.test_completed_remote_restore_requires_every_receipt',
    'test_flight_jobs.FlightJobsTests.test_legacy_revoke_allows_completed_unbound_history_and_blocks_alias',
    'test_flight_jobs.FlightJobsTests.test_preferences_sync_and_resolve_late_replace_error',
    'test_flight_jobs.FlightJobsTests.test_session_plan_sync_and_readback_refusal_are_not_success',
    'test_flight_jobs.FlightJobsTests.test_watcher_continuation_sync_failure_keeps_prior_checkpoint',
    'test_flight_jobs.FlightJobsTests.test_workspace_lease_is_exclusive_and_releasable',
    'test_flight_jobs.FlightJobsTests.test_workspace_lease_reports_changed_identity_without_owner_data',
    'test_flight_recorder.FlightAnalysisReplayTests.test_native_close_failure_retains_recorder_until_release_is_confirmed',
    'test_flight_recorder.FlightAnalysisReplayTests.test_quit_close_hold_reopens_inside_one_recorder',
    'test_flight_recorder.FlightAnalysisReplayTests.test_resume_restores_only_verified_dense_rollout_capture',
    'test_flight_recorder.FlightAnalysisReplayTests.test_resume_uses_sample_log_after_checkpoint_publication_interruption',
    'test_flight_recorder.FlightAnalysisReplayTests.test_terminal_checkpoint_readback_gates_analysis',
    'test_flight_recorder.FlightAnalysisReplayTests.test_terminal_checkpoint_reverification_detects_metadata_change',
    'test_flight_simbrief.FlightDispatchTests.test_map_tile_body_deadline_rejects_late_partial_response',
    'test_flight_simbrief.FlightDispatchTests.test_simbrief_long_retry_after_does_not_bypass_fetch_deadline',
    'test_flight_simbrief.FlightDispatchTests.test_simbrief_nontransient_http_error_is_not_retried',
    'test_flight_simbrief.FlightDispatchTests.test_simbrief_oversized_body_is_terminal_without_retry',
    'test_flight_simbrief.FlightDispatchTests.test_simbrief_retries_one_transient_get_within_shared_deadline',
    'test_flight_simbrief.FlightDispatchTests.test_simbrief_retry_jitter_respects_floor_and_shared_deadline',
    'test_flight_simbrief.FlightDispatchTests.test_simbrief_total_deadline_stops_a_slow_drip',
    'test_flight_ui.FlightUITests.test_abandon_cleanup_is_bound_and_persistence_failure_is_retryable',
    'test_flight_ui.FlightUITests.test_admitted_exit_blocks_new_flight_work',
    'test_flight_ui.FlightUITests.test_analysis_wait_requires_live_recorder_terminal_checkpoint',
    'test_flight_ui.FlightUITests.test_legacy_revoke_refuses_while_profile_upload_owner_is_held',
    'test_flight_ui.FlightUITests.test_photo_only_finalization_skips_telemetry_analysis',
    'test_flight_ui.FlightUITests.test_photo_only_finish_does_not_wait_for_retired_recorder_or_utc',
    'test_flight_ui.FlightUITests.test_revoke_transport_uses_captured_fence_until_gui_acknowledges_cleanup',
    'test_flight_ui.FlightUITests.test_stop_stops_watcher_and_utc_but_leaves_ai_and_manual_alone',
    'test_flight_ui.FlightUITests.test_tk_photo_only_finish_and_import_activity_ignore_held_recorder_close',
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
    'test_flight_watch_drain.WatchDrainTests.test_qt_start_rebinds_retained_capture_and_excludes_initial_files',
    'test_flight_watch_drain.WatchDrainTests.test_real_worker_keeps_initial_boundary_uninitialized_on_partial_scan',
    'test_flight_watch_drain.WatchDrainTests.test_recoverable_import_review_defers_missing_source_probe_to_worker',
    'test_flight_watch_drain.WatchDrainTests.test_report_drain_requires_live_recorder_terminal_checkpoint',
    'test_flight_watch_drain.WatchDrainTests.test_report_finish_waits_for_real_recorder_checkpoint',
    'test_flight_watch_drain.WatchDrainTests.test_retired_utc_reader_does_not_hold_photo_report_drain',
    'test_flight_watch_drain.WatchDrainTests.test_slow_optional_simconnect_read_does_not_hold_screenshot_upload',
    'test_flight_watch_drain.WatchDrainTests.test_start_manual_upload_defers_missing_source_probe_to_worker',
    'test_flight_watch_drain.WatchDrainTests.test_start_manual_upload_reports_live_restart_update_and_detail_fences',
    'test_flight_watch_drain.WatchDrainTests.test_tk_start_reports_existing_reset_restart_update_and_pending_fences',
    'test_flight_watch_drain.WatchDrainTests.test_watcher_start_error_cleans_prestart_only_and_retains_live_owner',
    'test_flight_workflow.FlightWorkflowTests.test_receipt_sync_failure_reconciles_before_retrying_saved_upload',
    'test_gallery_catalogue_cache.GalleryCatalogueCacheTests.test_held_optional_save_does_not_keep_process_alive',
    'test_gallery_catalogue_cache.GalleryCatalogueCacheTests.test_writer_coalesces_process_wide_behind_one_daemon',
    'test_gallery_catalogue_cache.GalleryCatalogueCacheTests.test_writer_start_failure_is_rejected_without_stale_admission',
    'test_gallery_controls.GalleryControlTests.test_viewport_retry_observes_deadline_physical_release_and_backoff',
    'test_gui_backend.BackendPreferenceTests.test_capture_admission_preserves_original_queue_without_dispatch',
    'test_gui_backend.BackendPreferenceTests.test_legacy_recovery_reuses_exact_binding_and_never_rewrites_unknown_work',
    'test_gui_backend.BackendPreferenceTests.test_preference_writers_resolve_late_replace_errors_without_retry',
    'test_gui_backend.BackendPreferenceTests.test_running_import_reconnects_only_the_verified_original_link',
    'test_gui_visual_parity.NativeTkSavedLinkTests.test_tk_saved_link_retries_after_passive_wait',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_binding_first_admission_retains_binding_when_state_exceeds_cap',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_binding_first_admission_retains_binding_when_state_sync_fails',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_binding_ledger_cap_and_sync_refusals_keep_prior_bytes',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_import_size_refusal_keeps_prior_snapshot_retryable',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_import_snapshot_fsync_failure_keeps_prior_bytes_and_allows_retry',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_legacy_watcher_merge_refusal_preserves_import_row_and_retries',
    'test_import_destination_admission.ImportDestinationAdmissionTests.test_repeated_large_import_history_retains_authority_after_restart',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_confirmed_job_repairs_lagging_journal_without_replay',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_explicit_import_resume_preserves_pause_until_exact_worker_admission',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_missing_journal_blocks_attempted_single_item_and_allows_untouched_predecessor',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_pause_and_cancel_withdraw_prepared_import_dispatch',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_running_import_holds_attempt_without_receipt_and_committed_cancel',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_running_import_recovers_only_original_unsent_head_after_receipt',
    'test_import_destination_admission.ImportQueueRestartRecoveryTests.test_unverified_saved_import_outcome_does_not_clear_or_dispatch_head',
    'test_import_pause_endurance.ImportPauseEnduranceTests.test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage',
    'test_import_pause_native.ImportPauseNativeTests.test_qt_import_multi_day_failures_remain_bounded',
    'test_import_pause_native.ImportPauseNativeTests.test_qt_pause_survives_restart_until_explicit_resume',
    'test_import_pause_native.ImportPauseNativeTests.test_tk_pause_survives_restart_until_explicit_resume',
    'test_import_progress_presentation.ImportProgressPresentationTests.test_tk_import_retry_caption_clears_and_preserves_a_pause',
    'test_linked_upload.LinkedUploadTests.test_older_lease_is_never_stolen',
    'test_linked_upload.LinkedUploadTests.test_target_lease_refuses_competing_owner_and_preserves_replacement',
    'test_mode_coordinator.ModeCoordinatorTests.test_gui_save_is_serialized_with_active_and_child_work',
    'test_mode_coordinator.ModeCoordinatorTests.test_local_preflight_releases_mode_ticket_before_hash_work',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_cache_worker_start_failures_retain_request_and_physical_owner',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_catalogue_worker_start_refusal_can_retry_on_same_workspace',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_context_callback_failure_does_not_strand_later_results',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_context_start_failures_keep_one_create_owner',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_dead_detail_worker_without_terminal_shows_scoped_retry',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_foreground_photo_selection_interrupts_thumbnail_batch',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_legacy_transient_thumbnail_failure_retries_unsent_suffix',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_page_detail_manual_slideshow_and_close',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_pixel_limit_fallback_uses_only_authorized_thumbnail_once',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_preload_diagnostic_reaches_copy_and_log_for_exact_session',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_preload_start_refusal_retries_same_explicit_action_once',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_repeated_photos_retry_releases_callbacks',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_started_catalogue_owner_survives_late_start_exception',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_thumbnail_batch_stops_at_throttle_and_retries_explicitly',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_thumbnail_worker_start_refusal_keeps_retryable_fifo',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_transient_thumbnail_batch_failure_retries_passively',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_viewer_worker_start_refusal_retries_exact_read_once',
    'test_native_gallery_viewer.NativeGalleryViewerTests.test_worker_exit_cannot_strand_its_last_queued_thumbnail',
    'test_native_tk_a22.NativeTkA22Tests.test_import_photos_and_activity_remain_available_during_native_recorder_release',
    'test_offline_linking.OfflineLinkingTests.test_concurrent_expired_requests_share_one_verified_renewal',
    'test_offline_linking.OfflineLinkingTests.test_passive_restore_retries_only_after_discovery_owner_releases',
    'test_offline_linking.OfflineLinkingTests.test_passive_restore_retries_only_proven_unstarted_refresh',
    'test_offline_linking.OfflineLinkingTests.test_pre_dispatch_renewal_failure_keeps_live_session_retryable',
    'test_offline_linking.OfflineLinkingTests.test_proven_pre_dispatch_failure_releases_only_its_refresh_fence',
    'test_photos_refresh_retention.PhotosRefreshRetentionTests.test_changed_gallery_clears_previous_rows_before_read',
    'test_photos_refresh_retention.PhotosRefreshRetentionTests.test_only_typed_throttle_with_retry_after_becomes_retry_result',
    'test_photos_refresh_retention.PhotosRefreshRetentionTests.test_refresh_retains_rows_selection_and_single_read',
    'test_photos_refresh_retention.PhotosRefreshRetentionTests.test_replacement_session_clears_same_gallery_rows',
    'test_photos_refresh_retention.PhotosRefreshRetentionTests.test_retry_waits_for_lane_and_rechecks_exact_authority',
    'test_qt_ai_close.QtAiWindowCloseTests.test_close_waits_for_real_ai_heartbeat_and_claim_completion',
    'test_qt_backend.QtBackendTests.test_activity_close_flush_stays_responsive_and_keeps_latest_choice',
    'test_qt_backend.QtBackendTests.test_ai_settings_and_dependency_actions_share_the_profile_and_fence',
    'test_qt_backend.QtBackendTests.test_ai_start_waits_for_async_settings_readback_and_preserves_retry',
    'test_qt_backend.QtBackendTests.test_capture_admission_ignores_independent_preparation_and_read_owners',
    'test_qt_backend.QtBackendTests.test_capture_finish_uses_real_fifo_recorder_and_staged_simbrief_plan',
    'test_qt_backend.QtBackendTests.test_capture_preferences_refresh_only_mutations_off_gui_thread',
    'test_qt_backend.QtBackendTests.test_capture_utc_stop_stays_responsive_during_native_write',
    'test_qt_backend.QtBackendTests.test_close_during_watcher_start_retries_cancellation_and_exits_once',
    'test_qt_backend.QtBackendTests.test_close_waits_for_held_ai_owner_thread',
    'test_qt_backend.QtBackendTests.test_connection_settings_mode_read_does_not_block_qt',
    'test_qt_backend.QtBackendTests.test_exit_waits_for_verified_settings_save_and_preserves_failed_draft',
    'test_qt_backend.QtBackendTests.test_explicit_exit_cancels_waiting_restart',
    'test_qt_backend.QtBackendTests.test_finish_close_waits_for_exact_context_key_cleanup',
    'test_qt_backend.QtBackendTests.test_full_event_mailbox_does_not_hold_receipt_progress',
    'test_qt_backend.QtBackendTests.test_gallery_music_popup_allows_hide_after_native_disposal',
    'test_qt_backend.QtBackendTests.test_held_saved_browse_keeps_consent_passive_and_local_work',
    'test_qt_backend.QtBackendTests.test_import_capture_guard_tracks_live_upload_not_stale_presentation',
    'test_qt_backend.QtBackendTests.test_import_retry_status_tracks_live_fifo_on_native_timer',
    'test_qt_backend.QtBackendTests.test_late_profile_recovery_discards_work_on_close_or_replacement',
    'test_qt_backend.QtBackendTests.test_legacy_revoke_waits_for_consent_and_retries_only_local_cleanup',
    'test_qt_backend.QtBackendTests.test_live_qt_utc_off_uses_shared_owner_and_survives_write_failure',
    'test_qt_backend.QtBackendTests.test_manage_link_discards_stale_mode_snapshot',
    'test_qt_backend.QtBackendTests.test_manage_link_mode_and_vault_reads_keep_qt_responsive',
    'test_qt_backend.QtBackendTests.test_normal_close_checkpoints_active_capture_without_relaunch',
    'test_qt_backend.QtBackendTests.test_pending_startup_refresh_offers_exact_saved_link_reapproval',
    'test_qt_backend.QtBackendTests.test_photos_retries_catalogue_after_typed_transport_failure',
    'test_qt_backend.QtBackendTests.test_photos_retries_missing_thumbnails_after_physical_release',
    'test_qt_backend.QtBackendTests.test_qt_preload_worker_start_refusal_restores_owner',
    'test_qt_backend.QtBackendTests.test_qt_review_pins_the_secondary_upload_blocker',
    'test_qt_backend.QtBackendTests.test_qt_start_filesystem_wait_is_event_held_and_cancellable',
    'test_qt_backend.QtBackendTests.test_qt_support_report_includes_cached_updater_phase',
    'test_qt_backend.QtBackendTests.test_qt_updater_session_retirement_keeps_gui_responsive',
    'test_qt_backend.QtBackendTests.test_read_lane_construction_failure_recovers_admission',
    'test_qt_backend.QtBackendTests.test_read_lane_owner_poll_recovers_a_dropped_wake',
    'test_qt_backend.QtBackendTests.test_read_lane_refused_start_fences_delayed_target',
    'test_qt_backend.QtBackendTests.test_read_lane_start_exception_keeps_admitted_result',
    'test_qt_backend.QtBackendTests.test_read_lane_start_failure_releases_foreground_admission',
    'test_qt_backend.QtBackendTests.test_read_lane_terminal_and_stale_disposal_survive_callback_failures',
    'test_qt_backend.QtBackendTests.test_read_lane_terminal_is_independent_of_full_data_mailbox',
    'test_qt_backend.QtBackendTests.test_real_transport_keeps_qt_activity_review_and_retained_source',
    'test_qt_backend.QtBackendTests.test_recovery_intent_pending_blocks_qt_review_decisions',
    'test_qt_backend.QtBackendTests.test_restart_and_exit_wait_for_exact_draining_utc_owner',
    'test_qt_backend.QtBackendTests.test_restart_keeps_worker_alive_until_it_finishes',
    'test_qt_backend.QtBackendTests.test_restart_rechecks_after_settings_owner_settles_once',
    'test_qt_backend.QtBackendTests.test_restart_wait_is_cancelled_when_another_owner_supersedes_it',
    'test_qt_backend.QtBackendTests.test_restart_waits_for_exact_admitted_finish_and_latest_choice',
    'test_qt_backend.QtBackendTests.test_retained_stop_projection_keeps_live_review_available',
    'test_qt_backend.QtBackendTests.test_retired_recorder_allows_independent_import_browse_and_activity',
    'test_qt_backend.QtBackendTests.test_runtime_settings_save_failure_keeps_editable_draft',
    'test_qt_backend.QtBackendTests.test_runtime_settings_save_keeps_qt_responsive_and_guards_storage',
    'test_qt_backend.QtBackendTests.test_saved_api_key_mode_publication_keeps_qt_responsive',
    'test_qt_backend.QtBackendTests.test_select_watcher_folder_keeps_qt_responsive_and_applies_verified_value',
    'test_qt_backend.QtBackendTests.test_startup_finish_retries_once_on_the_qt_command_lane',
    'test_qt_backend.QtBackendTests.test_startup_profile_rechecks_held_work_without_blocking_qt',
    'test_qt_backend.QtBackendTests.test_update_busy_indicator_ticks_until_held_checkpoint_finishes',
    'test_qt_backend.QtBackendTests.test_watcher_progress_opens_review_before_optional_remote_preview',
    'test_qt_backend.QtBackendTests.test_windows_startup_setting_runs_off_qt_and_retains_verified_choice',
    'test_qt_backend_preference_worker.QtBackendPreferenceWorkerTests.test_backend_write_is_off_gui_and_later_cancel_follow_verified_readback',
    'test_qt_backend_preference_worker.QtBackendPreferenceWorkerTests.test_language_write_is_held_without_changing_effective_locale',
    'test_qt_capture_preferences.QtCapturePreferenceStartupTests.test_closed_read_cannot_replace_new_views_verified_snapshot',
    'test_qt_capture_preferences.QtCapturePreferenceStartupTests.test_first_use_defaults_are_verified_asynchronously',
    'test_qt_capture_preferences.QtCapturePreferenceStartupTests.test_saved_preferences_load_off_gui_and_gate_edits',
    'test_qt_capture_preferences.QtCapturePreferenceStartupTests.test_transient_preferences_read_retries_once_without_write',
    'test_qt_capture_preferences.QtCapturePreferenceStartupTests.test_transient_retry_does_not_turn_disappearance_into_defaults',
    'test_qt_import_startup_recovery.QtImportStartupRecoveryTests.test_late_armed_import_recovers_once_without_leaving_current_page',
    'test_qt_import_startup_recovery.QtImportStartupRecoveryTests.test_late_paused_import_appears_without_switching_pages',
    'test_qt_import_startup_recovery.QtImportStartupRecoveryTests.test_quit_withdraws_late_armed_import_before_worker_start',
    'test_qt_link_management.QtLinkManagementTests.test_admin_scope_preflight_is_responsive_and_withdraws_on_close',
    'test_qt_link_management.QtLinkManagementTests.test_admin_scope_upgrade_commits_same_target_through_held_dialog',
    'test_qt_link_management.QtLinkManagementTests.test_admin_scope_upgrade_refuses_stale_mode_target_and_binding',
    'test_qt_link_management.QtLinkManagementTests.test_direct_saved_reapproval_fences_late_target_and_waits_for_write',
    'test_qt_link_management.QtLinkManagementTests.test_direct_saved_reapproval_withdraws_held_preflight_on_exit',
    'test_qt_link_management.QtLinkManagementTests.test_first_connect_withdraws_held_vault_before_authorization_request',
    'test_qt_link_management.QtLinkManagementTests.test_manage_action_preflights_stale_authority_without_dispatch',
    'test_qt_link_management.QtLinkManagementTests.test_manage_apply_preflights_off_gui_and_hands_off_exact_scope',
    'test_qt_link_management.QtLinkManagementTests.test_manage_apply_rechecks_authority_after_approved_callback',
    'test_qt_link_management.QtLinkManagementTests.test_manage_disconnect_and_forget_use_held_physical_owner',
    'test_qt_link_management.QtLinkManagementTests.test_scoped_reconnect_checks_saved_authority_off_gui',
    'test_qt_link_management.QtLinkManagementTests.test_scoped_reconnect_refuses_binding_changed_during_check',
    'test_qt_startup_finish.QtStartupFinishTests.test_ambiguous_sessions_remain_review_only',
    'test_qt_startup_finish.QtStartupFinishTests.test_cold_linked_finish_restores_only_exact_saved_authorization',
    'test_qt_startup_finish.QtStartupFinishTests.test_command_lane_rechecks_restored_finish_and_keeps_legacy_path',
    'test_qt_startup_finish.QtStartupFinishTests.test_finish_journal_replacement_blocks_credential_restore',
    'test_qt_startup_finish.QtStartupFinishTests.test_force_finished_session_remains_review_only',
    'test_qt_startup_finish.QtStartupFinishTests.test_only_one_ordinary_durable_finish_is_eligible',
    'test_qt_startup_finish.QtStartupFinishTests.test_startup_finish_claim_arbitrates_cancel_order',
    'test_recovery_retry_owners.RecoveryRetryOwnerTests.test_gallery_owners_keep_independent_backoff_and_retry_after_floor',
    'test_recovery_retry_owners.RecoveryRetryOwnerTests.test_watcher_retry_after_is_persisted_and_health_clears_after_recovery',
    'test_redesign.ConfigStateTests.test_once_checks_retained_capture_scope_before_scanning',
    'test_redesign.ConfigStateTests.test_once_reports_live_transport_and_keeps_mode_owner_until_completion',
    'test_redesign.FlightDeliveryCoordinationTests.test_fresh_owner_clears_legacy_key_only_after_explicit_local_action',
    'test_redesign.IsolationAndCallbackTests.test_ai_asset_path_failure_cleans_before_heartbeat_starts',
    'test_redesign.IsolationAndCallbackTests.test_ai_heartbeat_requires_matching_server_acceptance',
    'test_redesign.IsolationAndCallbackTests.test_ai_heartbeat_start_failure_cleans_its_temp_directory',
    'test_redesign.IsolationAndCallbackTests.test_ai_worker_discards_result_after_heartbeat_refusal',
    'test_redesign.IsolationAndCallbackTests.test_ai_worker_retains_active_state_until_heartbeat_returns',
    'test_redesign.IsolationAndCallbackTests.test_local_import_preflight_does_not_take_writer_pipeline_lease',
    'test_redesign.PhotosCatalogueHostTests.test_accepted_catalogue_writes_finish_after_workspace_teardown',
    'test_redesign.TrayUpdateIndicatorTests.test_close_canceled_to_keep_tray_keeps_update_offer',
    'test_redesign.URLAndUploadStateTests.test_ai_claim_retries_only_verified_pre_dispatch_failure',
    'test_redesign.URLAndUploadStateTests.test_ambiguous_ai_job_claim_stops_polling',
    'test_redesign.URLAndUploadStateTests.test_ambiguous_ai_success_completion_is_not_reported_again',
    'test_redesign.URLAndUploadStateTests.test_empty_ai_claim_response_waits_before_polling_again',
    'test_redesign.URLAndUploadStateTests.test_gallery_key_redirects_are_bounded_for_all_legacy_transports',
    'test_redesign.URLAndUploadStateTests.test_legacy_binary_response_limit_removes_partial_asset',
    'test_redesign.URLAndUploadStateTests.test_legacy_json_urlerror_preserves_dispatch_ambiguity',
    'test_redesign.URLAndUploadStateTests.test_legacy_response_limit_stops_without_route_replay',
    'test_redesign.URLAndUploadStateTests.test_malformed_ai_claim_response_stops_polling',
    'test_redesign.URLAndUploadStateTests.test_ollama_metadata_read_is_bounded',
    'test_redesign.URLAndUploadStateTests.test_only_exact_http_400_probe_proves_legacy_ai_support',
    'test_redesign.UiLayoutPreferenceTests.test_window_save_captures_pending_inspector_preference',
    'test_redesign.UiLayoutPreferenceTests.test_window_saver_preserves_normal_rect_while_zoomed_or_hidden',
    'test_redesign.WatcherActionTests.test_tk_capture_queue_coalesces_snapshots_without_reordering_controls',
    'test_redesign.WatcherActionTests.test_tk_capture_queue_discards_retired_worker_snapshot',
    'test_redesign.WatcherActionTests.test_tk_queue_real_projection_pressure_keeps_controls_and_activity',
    'test_self_update.SelfUpdateTests.test_installer_transfer_deadline_covers_open_and_body_reads',
    'test_self_update.SelfUpdateTests.test_same_release_manifest',
    'test_simconnect_flight.SimConnectFlightTests.test_failed_native_close_keeps_exact_handle_for_retry',
    'test_simconnect_flight.SimConnectFlightTests.test_stalled_optional_read_keeps_single_physical_owner',
    'test_simconnect_time.UtcLifecycleTests.test_admitted_start_exception_retains_owner_until_physical_exit',
    'test_simconnect_time.UtcLifecycleTests.test_live_tk_utc_off_survives_write_failure_and_restart',
    'test_simconnect_time.UtcLifecycleTests.test_manager_retains_cancelled_workers_for_update_drain',
    'test_simconnect_time.UtcLifecycleTests.test_manager_start_failure_fences_late_worker_entry',
    'test_simconnect_time.UtcLifecycleTests.test_rapid_toggle_keeps_latest_runtime_choice',
    'test_simconnect_time.UtcLifecycleTests.test_toggle_changes_only_runtime_preference_and_stops_immediately',
    'test_simconnect_time.UtcLifecycleTests.test_watcher_admission_and_tray_share_start_stop',
    'test_simconnect_time.UtcTransportTests.test_manager_retains_owner_through_held_native_open_and_close',
    'test_simconnect_time.UtcTransportTests.test_stop_returns_while_native_transmit_is_held',
    'test_simconnect_time.UtcTransportTests.test_watcher_stop_retains_held_manager_owner_without_blocking_tk',
    'test_support_report.SupportReportTests.test_live_snapshot_uses_only_fixed_cached_owner_fields',
    'test_thumbnail_batch_preference.ThumbnailBatchPreferenceTests.test_cancelled_selection_does_not_retry',
    'test_thumbnail_batch_preference.ThumbnailBatchPreferenceTests.test_known_transient_refusal_retries_exact_selection',
    'test_thumbnail_batch_preference.ThumbnailBatchPreferenceTests.test_permanent_refusal_does_not_retry',
    'test_thumbnail_batch_preference.ThumbnailBatchPreferenceTests.test_terminal_failure_keeps_draft_without_restarting_worker',
    'test_thumbnail_batch_preference.ThumbnailBatchPreferenceTests.test_worker_returns_exact_generation_without_gui_calls',
    'test_tk_linked_selection.GuiModeOwnerExpectedViewTests.test_explicit_target_rejects_a_replaced_expected_current_view',
    'test_tk_linked_selection.TkLinkedSelectionWorkerTests.test_settings_worker_holds_exact_selection_and_rejects_stale_view',
    'test_tk_linked_selection.TkPickerSelectionOwnerTests.test_picker_choice_waits_for_owner_and_discards_stale_result',
    'test_tk_linked_selection.TkPickerSelectionOwnerTests.test_picker_publishes_only_after_successful_owner_result',
    'test_tk_settings_async_save.TkSettingsAsyncSaveTests.test_ai_worker_waits_for_the_async_settings_owner',
    'test_tk_settings_async_save.TkSettingsAsyncSaveTests.test_command_only_settings_owner_holds_mode_callback_and_close',
    'test_tk_settings_async_save.TkSettingsAsyncSaveTests.test_connection_editor_is_wired_to_readback_owned_save',
    'test_tk_settings_async_save.TkSettingsAsyncSaveTests.test_failure_retains_the_current_config_and_reports_on_delivery',
    'test_tk_settings_async_save.TkSettingsAsyncSaveTests.test_verified_connection_route_save_waits_for_readback',
    'test_tk_settings_async_save.TkSettingsAsyncSaveTests.test_write_runs_off_tk_and_result_updates_only_on_delivery',
    'test_ui_layout_writer.AsyncLayoutWriterTests.test_failure_is_reported_and_a_later_sample_can_recover',
    'test_ui_layout_writer.AsyncLayoutWriterTests.test_pending_layout_samples_coalesce_to_latest_state',
    'test_ui_layout_writer.AsyncLayoutWriterTests.test_start_refusal_can_be_recovered_by_the_next_sample',
    'test_ui_layout_writer.AsyncLayoutWriterTests.test_successor_publication_follows_sealed_old_active_lease',
    'test_ui_shell.EmbeddedShellTests.test_updater_indicator_animates_during_checkpoint_and_stops_on_failure',
    'test_update_ui.UpdateControllerTests.test_cancel_while_download_fsync_is_held_waits_for_worker_completion',
    'test_update_ui.UpdateControllerTests.test_checkpoint_preparation_does_not_block_updater_poll',
    'test_update_ui.UpdateControllerTests.test_checkpoint_prepare_failure_requests_continuation_cancellation',
    'test_update_ui.UpdateControllerTests.test_install_hands_off_with_active_background_work',
    'test_update_ui.UpdateControllerTests.test_only_ready_event_requests_whole_process_exit',
    'test_update_ui.UpdateControllerTests.test_source_mode_offers_installer_without_draining',
    'test_update_ui.UpdateControllerTests.test_worker_base_exception_reports_failure_and_disables_auto_install',
    'test_update_ui.UpdateControllerTests.test_worker_exit_without_target_gets_one_safe_terminal',
    'test_update_ui.UpdateControllerTests.test_worker_refused_start_fences_delayed_target',
    'test_update_ui.UpdateControllerTests.test_worker_start_exception_after_admission_keeps_owner',
    'test_update_ui.UpdateControllerTests.test_worker_start_failure_releases_prepared_gate',
    'test_upload_transport_recovery.UploadTransportRecoveryTests.test_retry_after_validation_includes_http_dates_and_ambiguity',
    'test_upload_transport_recovery.UploadTransportRecoveryTests.test_subprocess_owns_profile_and_target_until_release',
    'test_uploader_fifo.UploaderFifoTests.test_force_stop_holds_pipeline_until_cutoff_readback_and_request_end',
    'test_uploader_fifo.UploaderFifoTests.test_held_initial_fingerprint_does_not_block_new_head_dispatch',
    'test_uploader_fifo.UploaderFifoTests.test_inventory_503_retry_after_uses_live_deadline_after_backward_wall_jump',
    'test_uploader_fifo.UploaderFifoTests.test_inventory_503_retry_after_uses_live_deadline_after_forward_wall_jump',
    'test_uploader_fifo.UploaderFifoTests.test_live_transport_event_keeps_review_passive_and_pipeline_fenced',
    'test_uploader_fifo.UploaderFifoTests.test_safe_retry_trace_is_a_a_b_c',
    'test_watch_force_finish.WatchForceFinishTests.test_late_ack_retains_source_and_real_leases_until_transport_returns',
    'test_watch_force_finish.WatchForceFinishTests.test_ordinary_tk_close_observes_native_release_without_joining',
    'test_watch_health.WatchHealthTests.test_active_physical_transport_never_becomes_a_failed_write',
    'test_watch_health.WatchHealthTests.test_cached_lease_owner_stage_reason_and_held_age_are_projected',
    'test_watch_health.WatchHealthTests.test_caption_and_tooltip_localize_all_owner_details',
    'test_watch_health.WatchHealthTests.test_completed_lifecycle_phase_does_not_remain_a_wait',
    'test_watch_health.WatchHealthTests.test_durable_force_finish_projects_retained_work',
    'test_watch_health.WatchHealthTests.test_elapsed_wall_jump_does_not_hide_monotonic_stall',
    'test_watch_health.WatchHealthTests.test_empty_active_capture_requires_responsive_producer_evidence',
    'test_watch_health.WatchHealthTests.test_empty_idle_queue_stays_healthy_despite_old_receipt',
    'test_watch_health.WatchHealthTests.test_expired_live_retry_ignores_backward_wall_deadline',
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
    'test_watch_health.WatchHealthTests.test_temporary_retry_monotonic_deadline_replaces_forward_wall_deadline',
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
    'test_watch_queue.WatchQueueTests.test_failed_restore_cannot_authorize_empty_initialization',
    'test_watch_queue.WatchQueueTests.test_force_finished_active_capture_witness_is_not_released',
    'test_watch_queue.WatchQueueTests.test_hard_limit_uses_exact_pretty_utf8_journal_bytes',
    'test_watch_queue.WatchQueueTests.test_journal_read_refuses_offline_link_and_replaced_handle',
    'test_watch_queue.WatchQueueTests.test_lost_readback_after_replace_keeps_call_unconfirmed',
    'test_watch_queue.WatchQueueTests.test_partial_discovery_keeps_safe_candidates_and_reports_incomplete_subtree',
    'test_watch_queue.WatchQueueTests.test_partial_discovery_rechecks_ancestor_identity_before_admitting_descendants',
    'test_watch_queue.WatchQueueTests.test_partial_discovery_reports_unavailable_root_as_incomplete',
    'test_watch_queue.WatchQueueTests.test_partial_queue_admission_withholds_final_scan_barrier',
    'test_watch_queue.WatchQueueTests.test_pristine_prearmed_shell_closure_releases_only_exact_active_scope',
    'test_watch_queue.WatchQueueTests.test_projection_repair_recovers_after_disk_full_and_replace_denial',
    'test_watch_queue.WatchQueueTests.test_read_only_normalization_keeps_literal_write_baseline',
    'test_watch_queue.WatchQueueTests.test_read_only_pending_order_repair_witnesses_later_mutation',
    'test_watch_queue.WatchQueueTests.test_recursive_discovery_refuses_a_directory_redirect_before_descent',
    'test_watch_queue.WatchQueueTests.test_reparse_tag_detection_keeps_provider_and_rejects_redirects',
    'test_watch_queue.WatchQueueTests.test_restore_pending_order_from_verified_capture_fifo',
    'test_watch_queue.WatchQueueTests.test_restore_refuses_unproved_pending_order',
    'test_watch_queue.WatchQueueTests.test_session_fallback_blocks_closure_until_registry_readback',
    'test_watch_queue.WatchQueueTests.test_strict_discovery_refuses_an_incomplete_initial_boundary',
    'test_watch_queue.WatchQueueTests.test_transient_post_write_read_error_recovers_exact_queue_row',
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
    'test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_repeated_retry_keeps_deadline_without_duplicate_activity',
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
    'test_watcher_continuation.DesktopCaptureUtcPreferenceTests.test_finalization_refuses_utc_preference_change',
    'test_watcher_continuation.DesktopCaptureUtcPreferenceTests.test_off_ignores_mode_owner_and_survives_restart',
    'test_watcher_continuation.DesktopCaptureUtcPreferenceTests.test_profile_legacy_choice_migrates_to_independent_utc_owner',
    'test_watcher_continuation.DesktopCaptureUtcPreferenceTests.test_shared_preference_uses_utc_owner_without_mode_transaction',
    'test_watcher_continuation.WatcherContinuationTests.test_deferred_close_is_cancelled_after_explicit_lifecycle_change',
    'test_watcher_continuation.WatcherContinuationTests.test_deferred_close_reenters_once_after_verified_settings_save',
    'test_watcher_continuation.WatcherContinuationTests.test_empty_checkpoint_cancellation_restores_only_current_utc_demand',
    'test_watcher_continuation.WatcherContinuationTests.test_finish_close_waits_for_exact_context_key_detachment',
    'test_watcher_continuation.WatcherContinuationTests.test_lifecycle_result_fallback_recovers_lost_publication_wake',
    'test_watcher_continuation.WatcherContinuationTests.test_ordinary_checkpoint_start_raise_after_entry_keeps_owner',
    'test_watcher_continuation.WatcherContinuationTests.test_ordinary_checkpoint_worker_start_refusal_rejects_late_entry',
    'test_watcher_continuation.WatcherContinuationTests.test_ordinary_close_continues_after_cancelled_watcher_start',
    'test_watcher_continuation.WatcherContinuationTests.test_ordinary_close_keeps_tcl_responsive_during_real_lease_verification',
    'test_watcher_continuation.WatcherContinuationTests.test_ordinary_close_waits_for_exact_admitted_finish',
    'test_watcher_continuation.WatcherContinuationTests.test_pending_finish_retries_transient_inspection_without_a_second_click',
    'test_watcher_continuation.WatcherContinuationTests.test_recovery_review_poll_times_out_without_releasing_live_owner',
    'test_watcher_continuation.WatcherContinuationTests.test_restart_waits_for_exact_ai_worker_release_and_latest_close',
    'test_watcher_continuation.WatcherContinuationTests.test_watch_diagnostic_uses_cached_health_while_journal_lock_is_held',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_cancel_after_durable_startup_receipt_never_starts_watcher',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_inspection_does_not_change_live_status_or_persisted_journal',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_primary_start_allows_cold_binding_to_reach_async_preflight',
    'test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_startup_filesystem_wait_is_event_held_and_cancellable',
    'test_watcher_liveness_workload.WatcherLivenessWorkloadTests.test_finished_capture_restarts_same_queue_without_replaying_ambiguous_upload',
    'test_watcher_liveness_workload.WatcherLivenessWorkloadTests.test_held_activity_finish_projection_and_restart_success',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_late_saved_finish_recovers_inside_responsive_shell',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_lost_reply_retains_exact_head_after_restart',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_saved_retry_finishes_with_zero_interaction',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_late_saved_finish_recovers_inside_responsive_shell',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_lost_reply_retains_exact_head_after_restart',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_saved_retry_finishes_with_zero_interaction',
    'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_tray_exit_waits_for_exact_active_upload',
    'test_watcher_utc_preference.UtcPreferenceTests.test_changes_are_immediate_and_latest_intent_wins',
    'test_watcher_utc_preference.UtcPreferenceTests.test_confirmed_off_clears_only_matching_restart_marker',
    'test_watcher_utc_preference.UtcPreferenceTests.test_inherited_matching_off_marker_survives_failed_storage',
    'test_watcher_utc_preference.UtcPreferenceTests.test_invalid_existing_sidecar_fails_closed',
    'test_watcher_utc_preference.UtcPreferenceTests.test_legacy_value_is_used_only_without_a_sidecar',
    'test_watcher_utc_preference.UtcPreferenceTests.test_mismatched_marker_is_ignored_and_preserved',
    'test_watcher_utc_preference.UtcPreferenceTests.test_refused_writer_start_does_not_escape_poll',
    'test_watcher_utc_preference.UtcPreferenceTests.test_reset_queues_off_but_explicit_later_on_can_supersede',
    'test_watcher_utc_preference.UtcPreferenceTests.test_start_error_after_target_entry_keeps_the_live_writer',
    'test_watcher_utc_preference.UtcPreferenceTests.test_unknown_stale_on_repairs_off_and_passively_recovers',
    'test_windows_startup.StartupPreferenceTests.test_blocked_and_failed_switch_saves_preserve_saved_state',
    'test_windows_startup.StartupPreferenceTests.test_startup_registration_runs_off_tk_and_reports_on_tk',
    'test_windows_startup.StartupPreferenceTests.test_startup_switch_saves_only_the_selected_preference',
];

/**
 * Assign the single Watcher registry to exact native qualification jobs.
 *
 * @return array{core:list<string>,qt-first:list<string>,qt-second:list<string>,restart-qt:list<string>,restart-tk:list<string>} Disjoint ordered IDs for shared, Qt widget and per-backend restart coverage.
 */
function audit_winapp_watcher_liveness_partitions(): array
{
    $core = [];
    $qt = [];
    $qtRestart = [];
    $tkRestart = [];
    foreach (AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS as $id) {
        if (
            str_starts_with($id, 'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_')
            || str_starts_with($id, 'test_import_pause_native.ImportPauseNativeTests.test_qt_')
        ) {
            $qtRestart[] = $id;
        } elseif (
            str_starts_with($id, 'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_')
            || str_starts_with($id, 'test_import_pause_native.ImportPauseNativeTests.test_tk_')
        ) {
            $tkRestart[] = $id;
        } elseif (
            str_starts_with($id, 'test_qt_backend.QtBackendTests.')
            || str_starts_with($id, 'test_qt_backend_preference_worker.QtBackendPreferenceWorkerTests.')
            || str_starts_with($id, 'test_qt_capture_preferences.QtCapturePreferenceStartupTests.')
            || str_starts_with($id, 'test_qt_import_startup_recovery.QtImportStartupRecoveryTests.')
            || str_starts_with($id, 'test_qt_link_management.QtLinkManagementTests.')
        ) {
            $qt[] = $id;
        } else {
            $core[] = $id;
        }
    }
    // Two equal Qt runner slices keep fresh widget processes within the audit
    // deadline. The first runner takes the extra case when the count is odd.
    $split = intdiv(count($qt) + 1, 2);
    return [
        'core' => $core,
        'qt-first' => array_slice($qt, 0, $split),
        'qt-second' => array_slice($qt, $split),
        // Each backend retains its real retry floors and separate child launches.
        'restart-qt' => $qtRestart,
        'restart-tk' => $tkRestart,
    ];
}

/**
 * Recognize the original exact selection and the hosted partitions.
 *
 * @param list<string>|null $ids Expected canonical test IDs, if selected.
 * @return bool True only for an exact, complete Watcher selection.
 */
function audit_winapp_is_watcher_liveness_selection(?array $ids): bool
{
    return $ids === AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS
        || ($ids !== null && in_array(
            $ids, audit_winapp_watcher_liveness_partitions(), true,
        ));
}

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
 * @return array{valid:bool,reason:?string,successful:?bool,runtime:array{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:array{start_directory:string,pattern:string,runner:string,verbosity:int}}|null,counts:array{total:int,passed:int,failed:int,errors:int,skipped:int,expected_failures:int,unexpected_successes:int,subtest_failures:int,subtest_errors:int,subtest_skips:int,fixture_errors:int,fixture_skips:int},tests:list<array{id:string,status:string,reason:?string,duration_seconds:float,subtests:list<array{id:string,status:string,reason:string}>}>,fixture_errors:list<array{phase:string,id:string,reason:string}>,fixture_skips:list<array{phase:string,id:string,reason:string}>,partition_processes?:list<array{partition:int,test_count:int,exit_code:?int,timed_out:bool,duration_seconds:float,report_present:bool,report_valid:bool,report_successful:?bool,coverage_complete:bool,expected_test_ids:list<string>,observed_test_ids:list<string>}>,partition_proof?:array{partition_count:int,complete:bool,exact_union:bool,expected_test_ids:list<string>,observed_test_ids:list<string>,total_duration_seconds:int|float,delegated_test_ids?:list<string>,canonical_test_ids?:list<string>,windows_segment?:'first'|'second'}|null,gaps:list<string>} Validated schema-v1 evidence with calculated counts and coverage.
 * @param bool $nativeOnly Require the explicit native-viewer diagnostic pattern instead of complete discovery; default false never accepts a diagnostic as full evidence.
 * @param bool $partitioned Require the configured partition count and complete identity proof; default false retains the original schema contract.
 * @param bool $delegatedVisual Require the split proof with exactly one delegated visual class.
 * @param list<string>|null $selectedTestIds Require the exact ordered visual, SimBrief, or Watcher liveness IDs when non-null.
 * @param int|null $partitionCount Explicit ordinary Windows diagnostic segment count, restricted to six; null retains full-suite defaults.
 * @param 'first'|'second'|null $partitionSegment Exact Windows segment identity; required with an explicit segment count.
 */
function audit_validate_winapp_report(
    array $report,
    bool $nativeOnly = false,
    bool $partitioned = false,
    bool $delegatedVisual = false,
    ?array $selectedTestIds = null,
    ?int $partitionCount = null,
    ?string $partitionSegment = null,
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
    $expectedSegmentCount = match ($partitionSegment) {
        'first' => AUDIT_WINAPP_WINDOWS_FIRST_SEGMENT_PARTITION_COUNT,
        'second' => AUDIT_WINAPP_WINDOWS_SECOND_SEGMENT_PARTITION_COUNT,
        default => null,
    };
    if ($partitionCount !== $expectedSegmentCount
        || ($partitionSegment !== null
            && ($expectedSegmentCount === null || !$partitioned || $delegatedVisual))) {
        return $invalid('invalid-partition-scope');
    }
    if ($partitioned) {
        $expectedPartitionCount = $partitionCount
            ?? ($delegatedVisual
                ? AUDIT_WINAPP_NONVISUAL_PARTITION_COUNT
                : AUDIT_WINAPP_PARTITION_COUNT);
        $rawProcesses = $report['partition_processes'];
        $rawProof = $report['partition_proof'];
        if (!is_array($rawProcesses) || !array_is_list($rawProcesses)
            || count($rawProcesses) !== $expectedPartitionCount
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
        if ($partitionSegment !== null) {
            $expectedProofKeys[] = 'windows_segment';
        }
        $actualProofKeys = array_keys($rawProof);
        sort($expectedProofKeys, SORT_STRING);
        sort($actualProofKeys, SORT_STRING);
        if ($actualProofKeys !== $expectedProofKeys
            || $rawProof['partition_count'] !== $expectedPartitionCount
            || ($partitionSegment !== null
                && ($rawProof['windows_segment'] ?? null) !== $partitionSegment)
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
        $restartClass = 'test_watcher_restart_native.WatcherRestartNativeTests';
        $restartLateMethods = [
            'test_qt_late_saved_finish_recovers_inside_responsive_shell',
            'test_tk_late_saved_finish_recovers_inside_responsive_shell',
            'test_tk_tray_exit_waits_for_exact_active_upload',
        ];
        $restartSubgroupOwners = [];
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
                if ($classId === $restartClass) {
                    $methodId = substr($testId, $separator + 1);
                    $subgroup = in_array($methodId, $restartLateMethods, true)
                        ? 'late'
                        : 'other';
                    if (isset($restartSubgroupOwners[$subgroup])
                        && $restartSubgroupOwners[$subgroup] !== $index + 1) {
                        return $invalid('partition-split-test-class');
                    }
                    $restartSubgroupOwners[$subgroup] = $index + 1;
                    continue;
                }
                $classOwners[$classId] ??= [];
                $classOwners[$classId][$index + 1] = true;
                if (count($classOwners[$classId]) > 1) {
                    // Only the two ordered viewer slices can share a class.
                    $viewerChildren = array_keys($classOwners[$classId]);
                    sort($viewerChildren, SORT_NUMERIC);
                    $viewerSplit = str_starts_with(
                        $classId, 'test_native_gallery_viewer.',
                    ) && $viewerChildren === [1, 2];
                    if (!$viewerSplit) {
                        return $invalid('partition-split-test-class');
                    }
                }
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
        $hasExactRestartGroups = isset(
            $restartSubgroupOwners['late'], $restartSubgroupOwners['other'],
        ) && $restartSubgroupOwners['late'] !== $restartSubgroupOwners['other'];
        if ($partitionSegment === 'first'
            ? $restartSubgroupOwners !== [] : !$hasExactRestartGroups) {
            return $invalid('partition-split-test-class');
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
            && !audit_winapp_is_watcher_liveness_selection($selectedTestIds)
            && $selectedTestIds !== AUDIT_WINAPP_WATCHER_CAPACITY_TEST_IDS
            && $selectedTestIds !== AUDIT_WINAPP_COMMAND_HELP_TEST_IDS) {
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
 * @param int|null $partitionCount Explicit ordinary Windows diagnostic segment count, restricted to six; null retains full-suite defaults.
 * @param 'first'|'second'|null $partitionSegment Exact Windows segment identity; required with an explicit segment count.
 * @return array{status:string,valid:bool,reason:?string,successful:?bool,runtime:array{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:array{start_directory:string,pattern:string,runner:string,verbosity:int}}|null,counts:array{total:int,passed:int,failed:int,errors:int,skipped:int,expected_failures:int,unexpected_successes:int,subtest_failures:int,subtest_errors:int,subtest_skips:int,fixture_errors:int,fixture_skips:int},tests:list<array{id:string,status:string,reason:?string,duration_seconds:float,subtests:list<array{id:string,status:string,reason:string}>}>,fixture_errors:list<array{phase:string,id:string,reason:string}>,fixture_skips:list<array{phase:string,id:string,reason:string}>,partition_processes?:list<array{partition:int,test_count:int,exit_code:?int,timed_out:bool,duration_seconds:float,report_present:bool,report_valid:bool,report_successful:?bool,coverage_complete:bool,expected_test_ids:list<string>,observed_test_ids:list<string>}>,partition_proof?:array{partition_count:int,complete:bool,exact_union:bool,expected_test_ids:list<string>,observed_test_ids:list<string>,total_duration_seconds:int|float,delegated_test_ids?:list<string>,canonical_test_ids?:list<string>,windows_segment?:'first'|'second'}|null,gaps:list<string>,process:array{exit_code:?int,timed_out:bool,duration_seconds:float},problems:list<string>} Normalized status and validated evidence.
 */
function audit_evaluate_winapp_report(
    ?string $contents,
    array $process,
    bool $nativeOnly = false,
    bool $partitioned = false,
    bool $delegatedVisual = false,
    ?array $selectedTestIds = null,
    ?int $partitionCount = null,
    ?string $partitionSegment = null,
): array
{
    $empty = audit_validate_winapp_report(
        [], $nativeOnly, $partitioned, $delegatedVisual, $selectedTestIds,
        $partitionCount, $partitionSegment,
    );
    $decoded = $contents === null ? null : json_decode($contents, true);
    $validation = is_array($decoded)
        ? audit_validate_winapp_report(
            $decoded, $nativeOnly, $partitioned, $delegatedVisual,
            $selectedTestIds, $partitionCount, $partitionSegment,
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
    $livenessSkipped = audit_winapp_is_watcher_liveness_selection($selectedTestIds)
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
