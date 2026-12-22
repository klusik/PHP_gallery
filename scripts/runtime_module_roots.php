<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/runtime_module_roots.php
 * Module Type: Development Configuration
 * Purpose: Describe logical lifecycle/domain roots and reviewed deferred dependencies.
 * Responsibilities: Keep loading policy explicit while the compiler owns mechanical file closures.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

return [
    'modules' => [
        // The existing Admin log owner also serves public incident hooks on demand.
        'domain-admin-logs' => [
            'Gallery\\Services\\admin_log_incident_observe',
            'Gallery\\Services\\admin_log_incident_recover',
            'Gallery\\Services\\admin_log_incident_probe',
            'Gallery\\Services\\admin_log_incident_buffer',
        ],
        // The authorized storage maintenance tab explicitly loads this panel owner.
        'domain-admin-database-maintenance' => [
            'Gallery\\Views\\view_render_admin_database_maintenance_panel',
        ],
        // Discovery loads this existing owner only when preparing capabilities.
        // Its historical linking handlers already own the complete closure.
        'domain-admin-auth' => [
            'Gallery\\Controllers\\app_linking_discovery_model',
        ],
        'request-policy' => [
            'Gallery\\Core\\current_user',
            'Gallery\\Services\\auth_admin_session_lifetime_seconds',
            'Gallery\\Services\\seo_request_guard_enforcement_decision',
            'Gallery\\Services\\translation_bootstrap_request',
            'Gallery\\Core\\send_security_headers',
            'Gallery\\Services\\schema_inspection_prime_table_snapshots',
            'Gallery\\Services\\feature_flag_route_enabled',
            'Gallery\\Services\\seo_request_guard_route_robots_header_value',
            'Gallery\\Services\\public_visual_preview_is_active',
            'Gallery\\Services\\public_visual_preview_request_decision',
            'Gallery\\Services\\public_visual_preview_inherit_referrer_context',
        ],
        // One preview-only document root; dispatch inspects CSS before the renderer calls the background-context function.
        'visual-preview-document' => [
            'Gallery\\Services\\custom_css_visual_preview_inspection_decision',
            'Gallery\\Services\\theme_background_visual_editor_context',
        ],
        'routing-paths' => [
            'Gallery\\Services\\find_gallery_by_public_path',
            'Gallery\\Services\\resolve_public_gallery_path',
        ],
        'public-policy' => [
            'Gallery\\Services\\gallery_visibility_assert_public_policy_available',
            'Gallery\\Services\\gallery_access_assert_public_policy_available',
            'Gallery\\Services\\nsfw_guard_assert_public_policy_available',
        ],
        // PDF and audio attachments share this established attachment owner.
        // Retain its established machine name and shared routing/access closure.
        // Music-tag titles and Trash catalog snapshots load it only on demand.
        'gallery-pdf-documents' => [
            'Gallery\\Services\\upload_flight_report_status',
            'Gallery\\Services\\upload_flight_report_attach',
            'Gallery\\Services\\find_gallery_by_public_path',
            'Gallery\\Services\\resolve_public_gallery_path',
            'Gallery\\Services\\simbrief_ofp_local_pdf_path',
            'Gallery\\Services\\gallery_pdf_documents_read',
            'Gallery\\Services\\gallery_pdf_documents_read_index_state',
            'Gallery\\Services\\gallery_attachment_storage_summary',
            'Gallery\\Services\\gallery_pdf_publication_forces_private',
            'Gallery\\Controllers\\gallery_pdf_documents_view_model',
            'Gallery\\Controllers\\gallery_pdf_documents_smart_view_model',
            'Gallery\\Views\\view_render_gallery_pdf_documents',
            'Gallery\\Controllers\\cms_gallery_music',
            'Gallery\\Controllers\\gallery_music_view_model',
            'Gallery\\Controllers\\gallery_music_smart_view_model',
            'Gallery\\Views\\view_render_gallery_music',
            'Gallery\\Services\\gallery_attachment_usage_reconcile_batch',
            'Gallery\\Services\\gallery_pdf_documents_usage_source_lock',
            'Gallery\\Services\\gallery_pdf_documents_usage_begin',
            'Gallery\\Services\\gallery_pdf_documents_usage_publish',
        ],
        'schema-unavailable-response' => [
            'Gallery\\Controllers\\cms_public_schema_unavailable',
        ],
        // Authenticated document actions load the uploader only after the public attachment list is prepared.
        'domain-admin-uploads' => [
            'Gallery\\Controllers\\gallery_pdf_documents_admin_controls',
        ],
        // The authorized multipart commands and private maintenance have
        // separate roots so ordinary uploads and public requests stay narrow.
        'browser-original-upload' => [
            'Gallery\\Controllers\\admin_upload_original_request',
        ],
        'browser-upload-staging' => [
            'Gallery\\Services\\browser_upload_large_file_cleanup',
        ],
        // Settings-only and rendering callers share each owner independently.
        'breadcrumb-policy' => [
            'Gallery\\Services\\breadcrumb_view_model',
            'Gallery\\Services\\breadcrumb_style_picker_options',
        ],
        // Authored overlays are shared by public cards/navigation and Admin
        // presentation; keep their storage files out of duplicated route owners.
        'content-localization' => [
            'Gallery\\Services\\content_localize_entity',
            'Gallery\\Services\\content_localize_entities',
        ],
        'breadcrumb-presentation' => [
            'Gallery\\Services\\breadcrumb_view_model',
            'Gallery\\Views\\view_render_breadcrumbs',
            'Gallery\\Views\\view_render_breadcrumb_style_picker',
        ],
        'feature-disabled-response' => [
            'Gallery\\Core\\cms_apply_feature_disabled_route_response',
        ],
        'viewer-identity' => [
            'Gallery\\Core\\viewer_identity_remember_restore_request',
        ],
        'database-observer' => [
            'Gallery\\Services\\telemetry_observe_db_query',
        ],
        'request-maintenance' => [
            'Gallery\\Services\\application_autoupdate_maybe_run',
        ],
        'archive-request-trigger' => [
            'Gallery\\Services\\admin_log_archive_register_request_trigger',
            // Reuse this existing observation root only after a response or
            // an authenticated status/action boundary requests the planner.
            'Gallery\\Services\\request_scheduler_tick',
            'Gallery\\Services\\request_scheduler_observe_task',
            'Gallery\\Services\\request_scheduler_execute_owner',
            'Gallery\\Models\\telemetry_maintenance_model_latest_run',
            'Gallery\\Models\\maintenance_center_model_mutation_owner',
        ],
        'site-request-trigger' => [
            'Gallery\\Services\\request_scheduler_register_visit',
            'Gallery\\Services\\site_maintenance_register_request_trigger',
            'Gallery\\Services\\gallery_publication_request',
        ],
        'site-maintenance-work' => [
            // Only a nonempty indexed due list admits publication's existing
            // writer/sidecar closure. This adds no logical lifecycle module.
            'Gallery\\Services\\gallery_editor_publish_due',
            // Reuse the established private-worker closure for durable media
            // admission; ordinary attachment/public rendering stays unchanged.
            'Gallery\\Services\\gallery_attachment_usage_background_start',
            'Gallery\\Services\\gallery_attachment_usage_background_run',
            'Gallery\\Services\\cache_lifecycle_chain_runtime_available',
            'Gallery\\Services\\cache_lifecycle_chain_start',
            'Gallery\\Services\\cache_lifecycle_chain_run',
            'Gallery\\Services\\cache_lifecycle_visitor_run',
            'Gallery\\Services\\cache_lifecycle_scheduled_run',
            'Gallery\\Services\\cache_lifecycle_scheduled_slice',
            'Gallery\\Services\\cache_lifecycle_status',
            'Gallery\\Services\\site_maintenance_cache_lifecycle_action',
            'Gallery\\Services\\site_maintenance_run',
            'Gallery\\Services\\application_update_run_scheduled_cache_cleanup',
            'Gallery\\Services\\application_update_cache_cleanup_status',
        ],
        'archive-maintenance-work' => [
            'Gallery\\Services\\admin_log_archive_maintenance_run',
            'Gallery\\Services\\admin_log_export_jobs_maintenance_run',
            'Gallery\\Services\\admin_log_export_jobs_scheduler_status',
        ],
        // The minute evaluator and its configuration owners load only after
        // scheduler admission or an explicit authenticated write.
        'configuration-audit-work' => [
            'Gallery\\Services\\configuration_audit_run',
            'Gallery\\Services\\configuration_audit_action',
        ],
        'updater-work' => [
            'Gallery\\Services\\application_update_background_chain_start',
            'Gallery\\Services\\application_update_background_chain_run',
            'Gallery\\Services\\application_update_job_worker_diagnostic',
            'Gallery\\Services\\application_update_continue_background_job',
            'Gallery\\Services\\application_autoupdate_dry_run',
            'Gallery\\Services\\application_autoupdate_run_installing_check',
        ],
        'request-diagnostics' => [
            // Incident state shares this existing opt-in loader; ordinary requests
            // reach it only after a persisted incident or a new diagnostic event.
            'Gallery\\Services\\admin_log_incident_observe',
            'Gallery\\Services\\admin_log_incident_recover',
            'Gallery\\Services\\admin_log_incident_probe',
            'Gallery\\Services\\admin_log_incident_buffer',
            'Gallery\\Services\\admin_test_run_bind_request_transport_context',
            'Gallery\\Services\\admin_test_run_request_begin',
            'Gallery\\Services\\admin_test_run_request_header_intents',
            'Gallery\\Services\\admin_test_run_register_final_shutdown_observer',
            'Gallery\\Services\\admin_test_run_response_logical_finish',
            'Gallery\\Services\\admin_test_run_active',
            'Gallery\\Services\\admin_test_run_record_db_query',
            'Gallery\\Services\\admin_test_run_record_db_connection',
            'Gallery\\Services\\admin_test_run_record_db_prepare',
            'Gallery\\Services\\admin_test_run_record_db_transaction',
            'Gallery\\Services\\admin_test_run_record_maintenance_event',
        ],
        'benchmark-diagnostics' => [
            'Gallery\\Services\\gallery_benchmark_trace_mark',
            'Gallery\\Services\\gallery_benchmark_record_request_completion',
        ],
    ],
    // Distinct public surfaces share some declarations but need different domain closures.
    'handler_modules' => [
        // Consistency is the explicit catalog/disk inventory and ingestion
        // workflow. Reuse discovery's existing auth, catalog, scanner and
        // thumbnail closure instead of creating another logical domain root.
        'Gallery\\Controllers\\cms_admin_gallery_consistency' => 'domain-admin-galleries-discovery',
        // The Admin owner already contains the complete layout/auth closure;
        // retain the lightweight private-worker route owner separately.
        'Gallery\\Controllers\\cms_admin_cron_overview' => 'domain-admin-maintenance-center',
        'Gallery\\Controllers\\cms_admin_cron_status' => 'domain-admin-maintenance-center',
        'Gallery\\Controllers\\cms_admin_cron_run' => 'domain-admin-maintenance-center',
        'Gallery\\Controllers\\cms_admin_cron_token' => 'domain-admin-maintenance-center',
        'Gallery\\Controllers\\cms_request_scheduler_cron' => 'domain-site-maintenance',
        'Gallery\\Controllers\\cms_home' => 'public-home',
        'Gallery\\Controllers\\cms_gallery' => 'public-gallery',
        'Gallery\\Controllers\\cms_robots_txt' => 'public-robots',
        // Discovery uses the existing lightweight public HTTP controller closure.
        'Gallery\\Controllers\\cms_app_linking_discovery' => 'public-robots',
        // Linking is an account/authentication concern. This proposed shared
        // owner changes the Admin auth closure and needs generated-plan review.
        'Gallery\\Controllers\\cms_app_linking_push' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_start' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_consent' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_token' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_identity' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_galleries' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_gallery_detail' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_thumbnail_batch' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_media' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_gallery_create' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_gallery_create_status' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_gallery_create_abandon' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_gallery_visibility' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_inventory' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_upload' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_revoke' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_app_linking_devices' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_sitemap_xml' => 'public-sitemap',
        'Gallery\\Controllers\\cms_media' => 'public-media',
        'Gallery\\Controllers\\cms_gallery_ofp_pdf' => 'gallery-pdf-documents',
        'Gallery\\Controllers\\cms_gallery_music' => 'gallery-pdf-documents',
        // Music identities reuse the shared taxonomy administration owner.
        // One catalog administration root owns the shared taxonomy operations.
        'Gallery\\Controllers\\cms_admin_music' => 'domain-admin-tags',
        // Support-grant routes share the already established Admin authentication owner.
        'Gallery\\Controllers\\cms_admin_support' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_admin_support_redeem' => 'domain-admin-auth',
        'Gallery\\Controllers\\cms_public_media' => 'public-media',
        'Gallery\\Controllers\\cms_thumb' => 'public-thumbnails',
        'Gallery\\Controllers\\cms_public_thumb' => 'public-thumbnails',
        'Gallery\\Controllers\\cms_not_found' => 'http-not-found',
    ],
    // These existing roots have stable lifecycle/domain ownership. The compiler
    // creates an edge only when the owner's complete historic closure is present.
    'shared_modules' => [
        'database-observer',
        'request-policy',
        'routing-paths',
        'breadcrumb-policy',
        'breadcrumb-presentation',
        'content-localization',
        'gallery-pdf-documents',
    ],
    'module_dependencies' => [
        // Thumbnail delivery already contains the full public-media closure.
        // Reuse that byte-delivery owner: no new files or logical roots, while
        // removing duplicate ownership and retaining the route module budget.
        'public-thumbnails' => ['public-media'],
        // The full gallery editor already contains the complete metadata owner
        // closure, including cover selection. Reuse that existing domain owner
        // without adding a module, widening PHP closures or duplicating its files.
        'domain-admin-galleries-edit-page' => [
            'domain-admin-galleries-edit-metadata',
        ],
        // Image reorder already owns the entire not-found response closure.
        // Reuse its existing module when the writer lease is loaded rather
        // than duplicating files or widening this route's actual closure.
        'domain-admin-images-reorder' => ['http-not-found'],
        // Setup's existing full response closure already contains every file
        // owned by the not-found renderer. Share that owner without widening
        // setup's file set; this avoids duplicate direct ownership while mail stays
        // only in account and updater consumers, not passive maintenance reads.
        'domain-setup' => ['http-not-found'],
        // Theme's gallery picker/preview already contains the complete access
        // policy closure. Reuse its established owner without adding files or
        // logical modules when scoped saves load canonical mutation responses.
        'domain-admin-theme' => ['public-policy'],
        // Telemetry already includes gallery access in its Admin layout. Reuse
        // that complete policy closure while adding canonical scoped responses;
        // this preserves file counts and duplicate/module ceilings.
        'domain-admin-telemetry' => ['public-policy'],
        // Reuse the existing maintenance owner only where its complete historical
        // closure is already present, including Admin authentication. The edge
        // replaces four duplicated files without broadening any route's closure.
        // Authentication already contains the entire public-access policy
        // closure. Give its gallery access file the shared owner and keep
        // the native picker's reused search grammar within the duplicate cap.
        'domain-admin-auth' => ['request-maintenance', 'public-policy'],
        'domain-admin-test-runs' => ['request-maintenance'],
        'domain-site-maintenance' => ['request-maintenance'],
        'domain-updates' => ['request-maintenance'],
        'site-maintenance-work' => ['request-maintenance'],
        'updater-work' => ['request-maintenance'],
        // Rendering follows view-model preparation and reuses its shared Core dependencies.
        'breadcrumb-presentation' => ['breadcrumb-policy'],
    ],
    // Dispatch loads public policy before only these sensitive route families.
    'route_dependencies' => [
        'public-policy' => [
            'home',
            'gallery',
            'smart_gallery',
            'gallery_access',
            'share',
            'tag',
            'sitemap',
            'picture_game',
            'media',
            'gallery_ofp_pdf',
            'gallery_music',
            'thumb',
            'public_media',
            'public_thumb',
            'thumbnail_warmup',
            'gallery_cover_asset',
            'gallery_branding_asset',
            'vote',
            'gallery_map_data',
            'gallery_lightbox_data',
            'smart_gallery_lightbox_data',
            'smart_gallery_map_data',
            'public_search',
            'download_gallery_start',
            'download_gallery',
            'download_gallery_manifest',
            'download_gallery_file',
            'download_smart_gallery_start',
            'download_smart_gallery',
            'download_smart_gallery_manifest',
            'download_smart_gallery_file',
        ],
    ],
    // Injected loaders execute before deferred worker calls. Guarded diagnostics
    // hooks are supplied by the opt-in request-diagnostics lifecycle module.
    'deferred_calls' => [
        'Gallery\\Controllers\\cms_admin_upload_browser_batch' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Controllers\\admin_upload_original_request',
        ],
        'Gallery\\Services\\browser_upload_load_attachment_owner' => [
            'Gallery\\Core\\cms_runtime_kernel',
        ],
        'Gallery\\Services\\maintenance_center_browser_upload_staging_cleanup' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Services\\browser_upload_large_file_cleanup',
        ],
        'Gallery\\Controllers\\admin_upload_original_result' => [
            'Gallery\\Controllers\\admin_gallery_pdf_documents_html',
        ],
        'Gallery\\Controllers\\admin_upload_original_max_bytes' => [
            'Gallery\\Services\\gallery_music_formats',
        ],
        'Gallery\\Services\\browser_upload_register_original' => [
            'Gallery\\Services\\gallery_pdf_documents_attach',
            'Gallery\\Services\\gallery_pdf_documents_upload_id',
            'Gallery\\Services\\gallery_music_state',
            'Gallery\\Services\\gallery_music_mutate',
            'Gallery\\Services\\gallery_music_upload_id',
        ],
        // The authorized storage maintenance tab loads its existing panel owner.
        // The ordinary dashboard shares the storage view without the maintenance panel.
        'Gallery\\Controllers\\cms_admin_storage_statistics' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Views\\view_render_admin_database_maintenance_panel',
        ],
        'Gallery\\Views\\view_render_admin_storage_statistics_page' => [
            'Gallery\\Views\\view_render_admin_database_maintenance_panel',
        ],
        // Incident call sites load the fixed owner before using its guarded API.
        // Preserve the error/recovery hooks without adding their implementation to ordinary closures.
        'Gallery\\Services\\auth_log_schema_unavailable' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Services\\admin_log_incident_observe',
        ],
        'Gallery\\Services\\auth_persistent_login_incident_probe_allowed' => [
            'Gallery\\Core\\admin_log_incident_load_if_present',
            'Gallery\\Services\\admin_log_incident_probe',
        ],
        'Gallery\\Services\\auth_persistent_login_mark_incident_recovered' => [
            'Gallery\\Core\\admin_log_incident_load_if_present',
            'Gallery\\Services\\admin_log_incident_recover',
        ],
        'Gallery\\Services\\telemetry_flush_db_query_buffer' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Core\\admin_log_incident_load_if_present',
            'Gallery\\Services\\admin_log_incident_observe',
            'Gallery\\Services\\admin_log_incident_recover',
        ],
        'Gallery\\Services\\telemetry_log_collection_failure' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Services\\admin_log_incident_observe',
        ],
        'Gallery\\Services\\telemetry_log_collection_recovery' => [
            'Gallery\\Core\\admin_log_incident_load_if_present',
            'Gallery\\Services\\admin_log_incident_recover',
        ],
        'Gallery\\Services\\thumbnail_warmup_log_refusal' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Services\\admin_log_incident_observe',
        ],
        'Gallery\\Services\\seo_request_guard_status' => [
            'Gallery\\Core\\admin_log_incident_load_if_present',
            'Gallery\\Services\\admin_log_incident_buffer',
        ],
        'Gallery\\Services\\seo_request_guard_log_rejection' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Services\\admin_log_incident_observe',
        ],
        'Gallery\\Services\\admin_log_archive_schedule_after_result' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Core\\admin_log_incident_load_if_present',
            'Gallery\\Services\\admin_log_incident_observe',
            'Gallery\\Services\\admin_log_incident_recover',
        ],
        'Gallery\\Services\\admin_log_archive_maintenance_run' => [
            'Gallery\\Core\\admin_log_incident_load',
            'Gallery\\Services\\admin_log_incident_buffer',
        ],
        // Both authenticated transports load the existing attachment owner.
        // This moves the report service into that owner without adding a module
        // or eagerly loading PDF storage for account/ordinary photo requests.
        'Gallery\\Controllers\\app_linking_handle_flight_report' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Services\\upload_flight_report_status',
            'Gallery\\Services\\upload_flight_report_attach',
        ],
        'Gallery\\Controllers\\upload_automation_handle_flight_report_status' => [
            'Gallery\\Services\\upload_flight_report_status',
        ],
        'Gallery\\Controllers\\upload_automation_handle_flight_report_upload' => [
            'Gallery\\Services\\upload_flight_report_attach',
        ],
        'Gallery\\Controllers\\cms_app_linking_discovery' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Controllers\\app_linking_discovery_model',
        ],
        // Only authorized native presentation and track requests explicitly
        // load the complete existing attachment owner. Native photo reads and
        // linking auth add no music catalog dependency to the runtime plan.
        'Gallery\\Controllers\\cms_app_linking_media' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Controllers\\gallery_music_stream_document',
        ],
        // Native delete loads the existing bulk owner only for an authorized POST.
        'Gallery\\Controllers\\app_linking_media_photo_delete' => [
            'Gallery\\Core\\cms_runtime_kernel',
        ],
        'Gallery\\Services\\app_linking_admin_media_delete_photos' => [
            'Gallery\\Services\\gallery_edit_writer_begin',
            'Gallery\\Services\\gallery_edit_writer_end',
            'Gallery\\Services\\delete_gallery_images_owned',
        ],
        'Gallery\\Services\\app_linking_media_presentation' => [
            'Gallery\\Services\\gallery_music_playlist',
        ],
        'Gallery\\Services\\app_linking_media_track_playable' => [
            'Gallery\\Services\\gallery_music_track_visible',
        ],
        'Gallery\\Services\\app_linking_media_track' => [
            'Gallery\\Services\\gallery_music_track',
        ],
        // Scoped browser requests explicitly load the inventory/dashboard
        // owners before validating tickets or acquiring their writer lease.
        'Gallery\\Services\\browser_thumbnail_rebuild_consistency_target' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Services\\gallery_consistency_browser_target',
        ],
        'Gallery\\Services\\browser_thumbnail_rebuild_store_consistency_batch' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Services\\gallery_edit_writer_begin',
            'Gallery\\Services\\gallery_edit_writer_end',
            'Gallery\\Services\\gallery_linked_reservation_assert_admin_write',
        ],
        'Gallery\\Controllers\\cms_admin_gallery_consistency_browser_config' => [
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Services\\browser_thumbnail_rebuild_browser_config',
        ],
        // The new native Maintenance Center tab loads the already reviewed
        // gallery inventory owner before delegating; its default tab stays lazy.
        'Gallery\\Controllers\\cms_admin_maintenance_center' => [
            'Gallery\\Controllers\\cms_admin_gallery_consistency',
            'Gallery\\Services\\admin_dashboard_view_model',
            'Gallery\\Views\\view_render_admin_dashboard_maintenance_panel',
        ],
        // Explicit consistency jobs load the already complete dashboard owner
        // before journal reads or thumbnail/storage cache invalidation. The
        // report page and ordinary discovery never acquire these worker edges.
        'Gallery\\Services\\gallery_consistency_load_maintenance_owner' => [
            'Gallery\\Core\\cms_runtime_kernel',
            // Presence probes precede the explicit load too; they are not
            // eager ownership edges into the discovery page's closure.
            'Gallery\\Models\\gallery_image_move_model_pending',
            'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear',
        ],
        'Gallery\\Services\\gallery_consistency_start' => [
            'Gallery\\Services\\gallery_image_move_pending',
        ],
        'Gallery\\Services\\gallery_consistency_repair_step' => [
            'Gallery\\Services\\gallery_image_move_pending',
        ],
        'Gallery\\Services\\gallery_consistency_repair_target' => [
            'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear',
        ],
        'Gallery\\Services\\gallery_consistency_browser_verify' => [
            'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear',
        ],
        // Core bootstrap requires dispatch.php before Kernel::run enters any
        // controller. Root presentations re-enter that already loaded security
        // boundary; feature plans must not acquire its bootstrap dependency tree.
        'Gallery\\Controllers\\public_presentation_root' => [
            'Gallery\\Core\\cms_dispatch_page',
        ],
        // The security owner calls this optional Admin adapter only when its
        // declaration is already present. Public POSTs use the existing local
        // JSON detector; CSRF verification must not eagerly load Admin helpers.
        'Gallery\\Core\\security_request_wants_json' => [
            'Gallery\\Core\\admin_wants_json',
        ],
        // Admin boundaries load the existing lifecycle owner before scheduler calls.
        'Gallery\\Controllers\\admin_cron_rows' => [
            'Gallery\\Services\\request_scheduler_snapshot',
        ],
        'Gallery\\Controllers\\cms_admin_cron_overview' => [
            'Gallery\\Services\\request_scheduler_host_url',
        ],
        'Gallery\\Controllers\\cms_admin_cron_run' => [
            'Gallery\\Services\\request_scheduler_task_names',
            'Gallery\\Services\\request_scheduler_tick',
        ],
        'Gallery\\Controllers\\cms_admin_cron_token' => [
            'Gallery\\Services\\request_scheduler_host_token',
            'Gallery\\Services\\request_scheduler_host_url',
        ],
        'Gallery\\Controllers\\cms_request_scheduler_cron' => [
            'Gallery\\Services\\request_scheduler_host_token',
            'Gallery\\Services\\request_scheduler_tick',
            'Gallery\\Services\\request_scheduler_claim_host_call',
        ],

        'Gallery\\Services\\gallery_publication_request' => [
            'Gallery\\Services\\gallery_editor_publish_due',
        ],
        // Scheduler loads existing owners explicitly; passive reads never load workers.
        'Gallery\\Services\\request_scheduler_register_visit' => [
            'Gallery\\Services\\gallery_publication_request',
            'Gallery\\Services\\site_maintenance_finish_response_before_background_work',
            'Gallery\\Services\\request_scheduler_tick',
        ],
        'Gallery\\Services\\request_scheduler_snapshot' => [
            'Gallery\\Services\\request_scheduler_observe_task',
        ],
        'Gallery\\Services\\request_scheduler_tick' => [
            'Gallery\\Services\\site_maintenance_fire_background_worker',
            'Gallery\\Models\\maintenance_center_model_mutation_owner',
        ],
        'Gallery\\Services\\request_scheduler_work' => [
            'Gallery\\Services\\request_scheduler_observe_task',
            'Gallery\\Services\\request_scheduler_execute_owner',
            'Gallery\\Models\\maintenance_center_model_mutation_owner',
        ],
        'Gallery\\Services\\request_scheduler_execute_owner' => [
            'Gallery\\Services\\configuration_audit_run',
            'Gallery\\Services\\admin_log_archive_maintenance_run',
            'Gallery\\Services\\admin_log_export_jobs_maintenance_run',
            'Gallery\\Services\\application_update_background_chain_start',
            'Gallery\\Services\\application_autoupdate_dry_run',
            'Gallery\\Services\\application_autoupdate_run_installing_check',
            'Gallery\\Services\\site_maintenance_run',
            'Gallery\\Services\\cache_lifecycle_visitor_run',
            'Gallery\\Services\\cache_lifecycle_chain_start',
            'Gallery\\Services\\application_update_run_scheduled_cache_cleanup',
            'Gallery\\Services\\site_maintenance_telemetry_worker_run',
            'Gallery\\Services\\gallery_attachment_usage_background_start',
        ],
        'Gallery\\Controllers\\cms_admin_configuration_audit' => [
            'Gallery\\Services\\configuration_audit_action',
        ],

        // The Maintenance task loader selects the complete attachment owner
        // before either callback. Passive maintenance pages do not load it.
        'Gallery\\Services\\maintenance_center_analyze_music_repository' => [
            'Gallery\\Services\\music_repository_schema_status',
        ],
        'Gallery\\Services\\maintenance_center_execute_music_repository' => [
            'Gallery\\Services\\gallery_music_migrate_repository',
        ],
        'Gallery\\Services\\maintenance_center_analyze_log_exports' => [
            'Gallery\\Services\\admin_log_export_jobs_scheduler_status',
        ],
        'Gallery\\Services\\maintenance_center_execute_log_exports' => [
            'Gallery\\Services\\admin_log_export_jobs_maintenance_run',
        ],
        'Gallery\\Services\\maintenance_center_execute_attachment_usage' => [
            'Gallery\\Services\\gallery_attachment_usage_reconcile_batch',
        ],
        // Public registration reads only the durable setting. Its successful
        // response callback loads the existing private-worker owner for kickoff.
        'Gallery\\Services\\site_maintenance_register_attachment_usage_trigger' => [
            'Gallery\\Services\\gallery_attachment_usage_background_start',
        ],
        'Gallery\\Services\\gallery_attachment_usage_background_run' => [
            // The strict controller loads the attachment owner before this
            // bounded source reader; admission alone never loads its closure.
            'Gallery\\Services\\gallery_attachment_usage_reconcile_batch',
        ],
        'Gallery\\Services\\simbrief_description_save_ofp_for_gallery' => [
            // The injected request bridge obtains the kernel before loading the
            // attachment owner for this save path.
            'Gallery\\Core\\cms_runtime_kernel',
            'Gallery\\Services\\gallery_pdf_documents_usage_source_lock',
            'Gallery\\Services\\gallery_pdf_documents_usage_begin',
            'Gallery\\Services\\gallery_pdf_documents_read_index_state',
            'Gallery\\Services\\gallery_pdf_documents_usage_publish',
        ],
        // The updater-only transport branch explicitly requires the lightweight
        // cache runtime policy before this shared single-worker admission check.
        'Gallery\\Services\\site_maintenance_fire_background_worker' => [
            'Gallery\\Services\\cache_lifecycle_chain_runtime_available',
        ],
        'Gallery\\Core\\cms_register_update_background_continuation' => [
            'Gallery\\Services\\application_update_background_chain_start',
        ],
        'Gallery\\Controllers\\cms_site_maintenance_cron' => [
            'Gallery\\Services\\request_scheduler_work',
            'Gallery\\Services\\application_update_background_chain_run',
            // The exclusive token-authenticated media branch loads this owner;
            // it does not enter the scheduled site/cache maintenance worker.
            'Gallery\\Services\\gallery_attachment_usage_background_run',
        ],
        // Explicit storage jobs load the existing attachment owner. Cached
        // Admin reads and ordinary public routes do not acquire its closure.
        'Gallery\\Services\\admin_storage_statistics_attachment_batch' => [
            'Gallery\\Services\\gallery_attachment_storage_summary',
        ],
        // GitHub writes explicitly load the producer-lease owner immediately before
        // acquisition; read-only public routes do not need that storage module.
        'Gallery\\Services\\cms_github_api_write_cache' => [
            'Gallery\\Services\\cache_lifecycle_producer_lease',
        ],
        // Historical media&ofp=1 links select the PDF route module before its handler runs.
        'Gallery\\Controllers\\cms_media' => [
            'Gallery\\Controllers\\cms_gallery_ofp_pdf',
        ],
        // The request bridge is loaded before route dispatch; its request-local kernel
        // explicitly loads the attachment owner at the authenticated report boundary.
        'Gallery\\Controllers\\upload_automation_handle_flight_report_action' =>
            [
                'Gallery\\Core\\cms_runtime_kernel',
            ],
        // The authenticated flight-report handler loads the existing attachment module
        // immediately before either service action; defer these edges to avoid duplicating
        // gallery_pdf_documents.php in the upload route closure.
        'Gallery\\Services\\upload_flight_report_status' => [
            'Gallery\\Services\\gallery_pdf_documents_list',
            'Gallery\\Services\\gallery_pdf_documents_read',
        ],
        'Gallery\\Services\\upload_flight_report_attach' => [
            'Gallery\\Services\\gallery_pdf_documents_validate_pdf_source',
            'Gallery\\Services\\gallery_pdf_documents_attach',
        ],
        // The OFP reader's file explicitly requires gallery_pdf_settings.php
        // before declaring this function, including for standalone consumers.
        // Its portable filename policy therefore needs no additional public
        // route-plan ownership or eager attachment-module load.
        'Gallery\\Services\\simbrief_ofp_local_pdf_path' => [
            'Gallery\\Services\\gallery_pdf_filename_valid',
        ],
        // Reserved PDF children and attached documents load these modules before use.
        'Gallery\\Services\\gallery_effective_visibility' => [
            'Gallery\\Services\\gallery_pdf_publication_forces_private',
        ],
        // Music title policy is needed for music-tag usage only; Trash requires
        // physical playlist/catalog readers only while capturing or restoring music.
        // All deferred callers load the established gallery-pdf-documents root.
        'Gallery\\Services\\admin_tag_usage_rows' => [
            'Gallery\\Services\\music_catalog_display_title',
        ],
        'Gallery\\Services\\gallery_trash_music_catalog_write_mode' => [
            'Gallery\\Services\\music_catalog_physical_write_mode',
        ],
        'Gallery\\Services\\gallery_trash_capture_snapshot' => [
            'Gallery\\Services\\gallery_music_state',
            'Gallery\\Models\\music_catalog_model_trash_track_refs',
        ],
        'Gallery\\Services\\restore_gallery_trash_entry_owned' => [
            'Gallery\\Services\\gallery_music_state',
            'Gallery\\Services\\music_catalog_restore_trash_snapshot',
        ],
        'Gallery\\Controllers\\render_public_gallery_branding_header' => [
            'Gallery\\Controllers\\gallery_music_view_model',
            'Gallery\\Views\\view_render_gallery_music',
            'Gallery\\Controllers\\gallery_pdf_documents_view_model',
            'Gallery\\Views\\view_render_gallery_pdf_documents',
        ],
        // Smart media uses the same complete attachment owner only after
        // canonical source membership and PDF/music presence are resolved.
        'Gallery\\Controllers\\cms_smart_gallery' => [
            'Gallery\\Controllers\\gallery_music_smart_view_model',
            'Gallery\\Views\\view_render_gallery_music',
            'Gallery\\Controllers\\gallery_pdf_documents_smart_view_model',
            'Gallery\\Views\\view_render_gallery_pdf_documents',
        ],
        'Gallery\\Controllers\\gallery_pdf_documents_view_model' => [
            'Gallery\\Controllers\\gallery_pdf_documents_admin_controls',
        ],
        // Dispatch loads the preview-document module before inspection; shared layout invokes the context function only after inspection passes.
        'Gallery\\Controllers\\shared_layout_header_model' => [
            'Gallery\\Services\\theme_background_visual_editor_context',
        ],
        // The database boundary always reports central telemetry. Admin test-run
        // instrumentation is optional and is loaded only when the opted-in
        // request-diagnostics lifecycle module is selected before the first query.
        'Gallery\\Core\\db' => [
            'Gallery\\Services\\admin_test_run_active',
            'Gallery\\Core\\AdminTestRunPDO',
            'Gallery\\Core\\AdminTestRunPDOStatement',
            'Gallery\\Services\\admin_test_run_record_db_connection',
        ],
        'Gallery\\Core\\database_dispatch_query_observation' => [
            'Gallery\\Services\\admin_test_run_record_db_query',
        ],
        'Gallery\\Core\\AdminTestRunPDOStatement' => [
            'Gallery\\Core\\database_dispatch_query_observation',
        ],
        'Gallery\\Core\\AdminTestRunPDO' => [
            'Gallery\\Core\\database_dispatch_query_observation',
            'Gallery\\Services\\admin_test_run_record_db_prepare',
            'Gallery\\Services\\admin_test_run_record_db_transaction',
        ],
        'Gallery\\Services\\application_autoupdate_maybe_run' => [
            'Gallery\\Services\\application_update_failed_recovery_due',
            'Gallery\\Services\\application_update_continue_background_job',
            'Gallery\\Services\\application_autoupdate_dry_run',
            'Gallery\\Services\\application_autoupdate_run_installing_check',
            'Gallery\\Services\\admin_test_run_record_maintenance_event',
        ],
        // These installer branches run only after the injected updater-work
        // loader, or inside the explicit domain-updates Admin/legacy owner.
        // Shared cached-status readers must not eagerly own worker code.
        'Gallery\\Services\\application_autoupdate_dry_run_locked' => [
            'Gallery\\Services\\application_update_safe_error',
        ],
        'Gallery\\Services\\application_autoupdate_run_installing_check_locked' => [
            'Gallery\\Services\\application_update_start_job',
            'Gallery\\Services\\application_update_safe_error',
        ],
        'Gallery\\Services\\install_application_beta' => [
            'Gallery\\Services\\application_update_start_job',
        ],
        'Gallery\\Services\\restore_application_stable_release' => [
            'Gallery\\Services\\application_update_start_job',
        ],
        'Gallery\\Services\\clean_reinstall_current_application_version' => [
            'Gallery\\Services\\application_update_start_job',
        ],
        'Gallery\\Services\\install_application_update' => [
            'Gallery\\Services\\application_update_start_job',
        ],
        // This legacy diagnostic probes only owners already loaded by its
        // request. Its function_exists guard deliberately retains unknown data.
        'Gallery\\Services\\admin_test_run_subsystem_snapshot' => [
            'Gallery\\Services\\application_update_job_public_state',
        ],
        'Gallery\\Services\\site_maintenance_register_request_trigger' => [
            'Gallery\\Services\\site_maintenance_run',
            'Gallery\\Services\\admin_test_run_record_maintenance_event',
        ],
        'Gallery\\Services\\site_maintenance_register_cache_trigger' => [
            // The callback explicitly loads lightweight storage before this
            // interval; workers follow only after the reviewed work loader.
            'Gallery\\Services\\CACHE_LIFECYCLE_REFRESH_SECONDS',
            'Gallery\\Services\\cache_lifecycle_visitor_run',
            'Gallery\\Services\\cache_lifecycle_chain_start',
        ],
        'Gallery\\Services\\admin_log_archive_register_request_trigger' => [
            'Gallery\\Services\\admin_log_archive_maintenance_run',
            'Gallery\\Services\\admin_test_run_record_maintenance_event',
        ],
    ],
];
