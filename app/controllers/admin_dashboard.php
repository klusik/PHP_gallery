<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_dashboard.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles request-level application logic for the Admin dashboard.
 *
 * Responsibilities:
 *   - Validate admin access and request methods
 *   - Build dashboard view models through the model/service layer
 *   - Dispatch rendering to view modules or redirects to route targets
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
 *
 * Last Updated:
 *   2026-06-13
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use const Gallery\Services\ADMIN_STORAGE_STATISTICS_DEFAULT_BATCH_SIZE;
use const Gallery\Services\ADMIN_STORAGE_STATISTICS_MAX_BATCH_SIZE;
use function Gallery\Core\e;
use function Gallery\Core\flash_message;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_footer;
use function Gallery\Core\request_method;
use function Gallery\Core\current_user;
use function Gallery\Core\csrf_token;
use function Gallery\Core\cms_runtime_kernel;
use function Gallery\Core\require_admin;
use function Gallery\Core\run_migrations;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\admin_dashboard_notice_messages;
use function Gallery\Services\configuration_audit_read;
use function Gallery\Services\admin_dashboard_view_model;
use function Gallery\Services\maintenance_center_dashboard_status;
use function Gallery\Services\admin_database_usage_recompute_statistics;
use function Gallery\Services\admin_database_usage_summary;
use function Gallery\Services\database_maintenance_cleanup_state;
use function Gallery\Services\database_maintenance_load_report;
use function Gallery\Services\database_maintenance_schema_repair_readiness;
use function Gallery\Services\admin_render_profile_start;
use function Gallery\Services\admin_render_profile_panel_model;
use function Gallery\Services\admin_render_profile_span;
use function Gallery\Services\admin_storage_statistics_cached_snapshot;
use function Gallery\Services\admin_storage_statistics_process_job;
use function Gallery\Services\admin_storage_statistics_start_job;
use function Gallery\Services\admin_storage_refresh_all_start;
use function Gallery\Services\admin_storage_refresh_all_step;
use function Gallery\Services\admin_storage_refresh_error_payload;
use function Gallery\Services\exif_gps_default_enabled;
use function Gallery\Services\exif_gps_override_schema_ready;
use function Gallery\Services\dev_mode_enabled;
use function Gallery\Services\url_rewrite_compatibility;
use function Gallery\Services\url_rewrite_enabled;
use function Gallery\Services\presentation_schema_log_degraded;
use function Gallery\Services\schema_inspection_is_unknown;
use function Gallery\Services\schema_inspection_is_available;
use function Gallery\Services\presentation_gps_override_schema_status;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\flight_map_update_navdata_from_ourairports;
use function Gallery\Services\flight_map_navdata_refresh;
use function Gallery\Services\flight_map_navdata_status;
use function Gallery\Core\admin_wants_json;
use function Gallery\Core\admin_mutation_success_envelope;
use function Gallery\Core\admin_mutation_error_envelope;
use function Gallery\Core\admin_mutation_descriptor;
use function Gallery\Core\admin_mutation_panel_metadata;
use function Gallery\Services\public_home_search_enabled;
use function Gallery\Services\reset_all_gallery_gps_map_overrides;
use function Gallery\Services\seo_request_guard_enabled;
use function Gallery\Services\seo_request_guard_logging_enabled;
use function Gallery\Services\set_dev_mode_enabled;
use function Gallery\Services\set_exif_gps_default_enabled;
use function Gallery\Services\set_public_home_search_enabled;
use function Gallery\Services\set_seo_request_guard_enabled;
use function Gallery\Services\set_seo_request_guard_logging_enabled;
use function Gallery\Services\set_url_rewrite_enabled;
use function Gallery\Services\t;
use function Gallery\Views\view_admin_storage_snapshot_status;
use function Gallery\Views\view_render_admin_dashboard;
use function Gallery\Views\view_render_admin_dashboard_galleries_panel;
use function Gallery\Views\view_render_admin_dashboard_summary;
use function Gallery\Views\view_render_admin_render_profile_panel;
use function Gallery\Views\view_render_admin_dashboard_maintenance_panel;
use function Gallery\Views\view_render_admin_devmode_panel;
use function Gallery\Views\view_render_admin_migration_notice;
use function Gallery\Views\view_render_admin_navdata_maintenance_card;
use function Gallery\Views\view_render_admin_storage_statistics_page;
use function Gallery\Views\view_render_admin_storage_statistics_panel;
use function Gallery\Views\view_render_admin_url_rewrite_card;
use function Gallery\Views\view_render_admin_url_rewrite_warning;
use function Gallery\Services\admin_log_event;

/**
 * Render the main Admin dashboard.
 * @return void Outputs Overview/Galleries or redirects legacy maintenance links.
 */
function cms_admin(): void
{
    require_admin();
    admin_render_profile_start('admin_dashboard');
    // Saved links retain their selected tool after maintenance moved to the
    // central workspace. No maintenance model is loaded by ordinary Overview.
    $requestedMaintenanceTab = strtolower(trim(
        (string) ($_GET['maintenance_tab'] ?? ''),
    ));
    $maintenanceDeepLink = in_array(
        $requestedMaintenanceTab,
        ['content', 'media', 'navigation', 'system', 'trash'],
        true,
    );
    $requestedTab = (string) ($_GET['dashboard_tab'] ?? '');
    if ($maintenanceDeepLink || $requestedTab === 'maintenance') {
        redirect_to(url_for('admin_maintenance_center', [
            'tab' => 'tools',
            'maintenance_tab' => $maintenanceDeepLink
                ? $requestedMaintenanceTab : 'media',
        ]));
        return;
    }
    $activeTab = $requestedTab === 'galleries' ? 'galleries' : 'overview';
    // Explicit URLs also serve no-JavaScript navigation; ordinary Overview paints before totals are read.
    $surface = $activeTab === 'galleries'
        ? 'galleries'
        : ($requestedTab === 'overview' ? 'overview' : 'shell');
    $dashboardModel = admin_dashboard_prepare_gallery_controls(admin_dashboard_view_model(
        false,
        $surface,
    ));
    $dashboardModel['active_tab'] = $activeTab;
    $dashboardUser = current_user();
    $dashboardActorId = is_array($dashboardUser)
        ? max(0, (int) ($dashboardUser['id'] ?? 0))
        : 0;
    $dashboardModel['maintenance_center_status'] = maintenance_center_dashboard_status(
        $dashboardActorId > 0 ? $dashboardActorId : null,
    );
    $dashboardModel['maintenance_loaded'] = false;
    $dashboardModel['requested_maintenance_tab'] = $requestedMaintenanceTab;
    try {
        $dashboardModel['configuration_audit'] = configuration_audit_read(
            $dashboardActorId > 0 && is_array($dashboardUser) && empty($dashboardUser['support_access'])
                ? $dashboardActorId : null,
            false,
        );
    } catch (Throwable) {
        $dashboardModel['configuration_audit'] = [
            'freshness' => 'failed',
            'counts' => [],
        ];
    }
    $dashboardModel['configuration_audit']['csrf'] = empty($dashboardUser['support_access']) ? csrf_token() : '';
    $dashboardModel['configuration_audit']['read_only'] = !empty($dashboardUser['support_access']);
    $dashboardModel['notices'] = admin_dashboard_notice_messages(
        $_GET,
        (string) flash_message('admin_notice'),
    );
    admin_render_profile_span('render_dashboard', static function () use (
        $dashboardModel,
    ): void {
        view_render_admin_dashboard($dashboardModel);
    });
    view_render_admin_render_profile_panel(
        admin_render_profile_panel_model(),
        false,
    );
    admin_render_profile_span('render_footer', static function (): void {
        render_footer();
    });
}

/**
 * Render one read-only dashboard fragment after its tab becomes visible.
 *
 * @return void Emits authenticated JSON containing prepared HTML, or a bounded retryable error.
 */
function cms_admin_dashboard_fragment(): void
{
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    if (request_method() !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo json_encode(['ok' => false]);
        return;
    }
    $surface = (string) ($_GET['surface'] ?? '');
    if (!in_array($surface, ['overview', 'galleries', 'cache'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
        return;
    }
    // Persist the form token before releasing the session so background reads never hold up other tabs/actions.
    csrf_token();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $bufferLevel = ob_get_level();
    try {
        if ($surface === 'cache') {
            // This surface reads persisted evidence only; it cannot admit a worker.
            $status = \Gallery\Services\cache_lifecycle_status();
            ob_start();
            \Gallery\Views\view_render_admin_dashboard_cache_lifecycle_card(
                $status,
            );
            echo json_encode(
                [
                    'ok' => true,
                    'html' => (string) ob_get_clean(),
                    'cache_lifecycle' => $status,
                ],
                JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR,
            );
            return;
        }
        $model = admin_dashboard_prepare_gallery_controls(admin_dashboard_view_model(
            false,
            $surface,
        ));
        ob_start();
        if ($surface === 'galleries') {
            view_render_admin_dashboard_galleries_panel($model);
        } else {
            view_render_admin_dashboard_summary($model);
        }
        $html = (string) ob_get_clean();
        echo json_encode(
            [
                'ok' => true,
                'html' => $html,
                'total_galleries' => $model['total_galleries'],
            ],
            JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR,
        );
    } catch (Throwable $exception) {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        http_response_code(503);
        admin_log_event(
            'warning',
            'admin.dashboard_fragment_failed',
            'Dashboard summary or gallery list is temporarily unavailable.',
            [
                'surface' => $surface,
                'exception_class' => $exception::class,
            ],
            ['category' => 'admin', 'severity' => 'warning'],
        );
        echo json_encode([
            'ok' => false,
            'error' => t(
                'admin.dashboard.load_failed',
                'Could not load this section. Try again.',
            ),
        ], JSON_UNESCAPED_UNICODE);
    }
}

/**
 * Prepare transport metadata for gallery controls without exposing stored credentials.
 * @param array{galleries?:list<array{id:int|string,title:string,view_edit_revision?:int|null,view_quick_access_ready?:bool,view_visibility?:string,view_own_password_enabled?:bool,access_mode?:string,...}>,...} $model Prepared dashboard domain data and gallery rows.
 * @return array{galleries?:list<array{id:int|string,title:string,...}>,gallery_controls:array{feature_plan_url:string,feature_apply_url:string},...} Dashboard with credential-free row controls and feature-plan destinations.
 */
function admin_dashboard_prepare_gallery_controls(array $model): array
{
    $model['gallery_controls'] = [
        'feature_plan_url' => url_for('admin_gallery_features_plan'),
        'feature_apply_url' => url_for('admin_gallery_features_apply'),
    ];
    foreach ($model['galleries'] ?? [] as $index => $gallery) {
        $id = (int) $gallery['id'];
        $revision = $gallery['view_edit_revision'] ?? null;
        if (!empty($gallery['view_quick_access_ready'])) {
            $model['galleries'][$index]['view_visibility_menu'] = [
                'embedded' => true,
                'kind' => 'gallery',
                'entity_id' => $id,
                'name' => (string) $gallery['title'],
                'visibility' => (string) $gallery['view_visibility'],
                'action_url' => url_for('admin_public_update_gallery'),
                'edit_revision' => $revision,
            ];
            $model['galleries'][$index]['view_password_control'] = [
                'action_url' => url_for('admin_gallery_password'),
                'gallery_id' => $id,
                'edit_revision' => $revision,
                'enabled' => !empty($gallery['view_own_password_enabled']),
                'token_only' => empty($gallery['view_own_password_enabled'])
                    && (string) ($gallery['access_mode'] ?? 'normal') === 'password',
            ];
        }
    }
    return $model;
}

/**
 * Render the deferred Admin dashboard Maintenance tab.
 *
 * This endpoint keeps database metadata, navdata, and maintenance status
 * queries out of the initial dashboard navigation request.
 * @return void Emits the authenticated Maintenance HTML in a JSON response.
 */
function cms_admin_dashboard_maintenance(): void
{
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    $bufferLevel = ob_get_level();
    try {
        $model = admin_dashboard_view_model(true, 'shell');
        $requestedMaintenanceTab = strtolower(trim(
            (string) ($_GET['maintenance_tab'] ?? ''),
        ));
        $model['requested_maintenance_tab'] = in_array(
            $requestedMaintenanceTab,
            ['content', 'media', 'navigation', 'system', 'trash'],
            true,
        )
            ? $requestedMaintenanceTab
            : '';
        ob_start();
        view_render_admin_dashboard_maintenance_panel($model);
        $html = (string) ob_get_clean();
        echo json_encode(
            ['ok' => true, 'html' => $html],
            JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR,
        );
    } catch (Throwable $exception) {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        http_response_code(500);
        $diagnosticId = bin2hex(random_bytes(6));
        admin_log_event(
            'warning',
            'admin.dashboard_maintenance_load_failed',
            'Admin dashboard maintenance panel failed to render.',
            [
                'diagnostic_id' => $diagnosticId,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'maintenance_tab' => (string) ($_GET['maintenance_tab'] ?? ''),
            ],
            ['category' => 'admin', 'severity' => 'warning'],
        );
        echo json_encode([
            'ok' => false,
            'error' => 'Maintenance rendering failed.',
            'diagnostic_id' => $diagnosticId,
        ], JSON_UNESCAPED_SLASHES);
    }
}

/**
 * Record browser-observed failures from the deferred Admin maintenance request.
 *
 * @return void Records a bounded diagnostic event and emits a JSON success
 *     response; non-POST requests receive HTTP 405 without a body.
 */
function cms_admin_dashboard_maintenance_client_log(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        http_response_code(405);
        return;
    }
    verify_csrf();
    $context = [
        'endpoint' => substr((string) ($_POST['endpoint'] ?? ''), 0, 1000),
        'http_status' => (int) ($_POST['http_status'] ?? 0),
        'content_type' => substr(
            (string) ($_POST['content_type'] ?? ''),
            0,
            200,
        ),
        'browser_error' => substr(
            (string) ($_POST['browser_error'] ?? ''),
            0,
            1000,
        ),
        'response_snippet' => substr(
            (string) ($_POST['response_snippet'] ?? ''),
            0,
            2000,
        ),
        'page_url' => substr((string) ($_POST['page_url'] ?? ''), 0, 1000),
    ];
    admin_log_event(
        'warning',
        'admin.dashboard_maintenance_browser_failed',
        'Browser could not load the Admin dashboard maintenance panel.',
        $context,
        ['category' => 'admin', 'severity' => 'warning'],
    );
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true], JSON_UNESCAPED_SLASHES);
}

/**
 * Render the dedicated Admin storage statistics view.
 *
 * @return void Emits the selected Admin storage statistics tab as HTML.
 */
function cms_admin_storage_statistics(): void
{
    require_admin();
    $activeTab = (string) ($_GET['tab'] ?? 'files');
    if (!in_array($activeTab, ['files', 'database', 'maintenance'], true)) {
        $activeTab = 'files';
    }
    $statistics = $activeTab === 'files'
    && function_exists(
        'Gallery\\Services\\admin_storage_statistics_cached_snapshot',
    )
        ? admin_storage_statistics_cached_snapshot(true)
        : null;
    $databaseUsage = $activeTab === 'database'
    && function_exists('Gallery\\Services\\admin_database_usage_summary')
        ? admin_database_usage_summary()
        : null;
    $databaseMaintenance = [];
    if ($activeTab === 'maintenance') {
        if (!function_exists('Gallery\\Views\\view_render_admin_database_maintenance_panel')
            && function_exists('Gallery\\Core\\cms_runtime_kernel')) {
            cms_runtime_kernel()->load('domain-admin-database-maintenance');
        }
        $databaseMaintenance = [
            'report' => function_exists(
                'Gallery\\Services\\database_maintenance_load_report',
            )
                ? database_maintenance_load_report()
                : null,
            'cleanup_state' => function_exists(
                'Gallery\\Services\\database_maintenance_cleanup_state',
            )
                ? database_maintenance_cleanup_state()
                : [],
            'repair_readiness' => function_exists(
                'Gallery\\Services\\database_maintenance_schema_repair_readiness',
            )
                ? database_maintenance_schema_repair_readiness()
                : [],
            'mutations_enabled' => feature_capability_effective_enabled(
                'advanced_database_maintenance',
            ),
        ];
    }
    $notice = (string) flash_message('admin_notice');
    view_render_admin_storage_statistics_page(
        $statistics,
        $databaseUsage,
        $activeTab,
        $notice,
        $databaseMaintenance,
    );
}

/**
 * Process browser-driven storage statistics update requests.
 *
 * @return void Emits bounded storage refresh progress as JSON.
 */
function cms_admin_storage_statistics_update(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }

    $bufferLevel = ob_get_level();
    ob_start();
    $action = (string) ($_POST['action'] ?? 'step');
    try {
        verify_csrf();
        if ($action === 'all_start') {
            $payload = admin_storage_refresh_all_start(
                (int) (current_user()['id'] ?? 0),
            );
        } elseif ($action === 'all_step') {
            $workflowId = strtolower(trim(
                (string) ($_POST['workflow_id'] ?? ''),
            ));
            $payload = admin_storage_refresh_all_step(
                $workflowId,
                (int) (current_user()['id'] ?? 0),
            );
        } elseif ($action === 'start') {
            $state = admin_storage_statistics_start_job();
            $payload = admin_storage_statistics_controller_payload($state);
        } else {
            $batchSize = max(1, min(
                ADMIN_STORAGE_STATISTICS_MAX_BATCH_SIZE,
                (int) (
                    $_POST['batch_size']
                    ?? ADMIN_STORAGE_STATISTICS_DEFAULT_BATCH_SIZE
                ),
            ));
            $state = admin_storage_statistics_process_job($batchSize);
            $payload = admin_storage_statistics_controller_payload($state);
        }

        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        admin_storage_statistics_json_response($payload);
    } catch (Throwable $exception) {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        if (in_array($action, ['all_start', 'all_step'], true)) {
            $diagnosticId = bin2hex(random_bytes(6));
            admin_log_event(
                'error',
                'storage.refresh_all_request_failed',
                'Admin storage refresh could not continue.',
                [
                    'action' => $action,
                    'exception_class' => $exception::class,
                    'diagnostic_id' => $diagnosticId,
                ],
                ['category' => 'database', 'severity' => 'error'],
            );
            $payload = admin_storage_refresh_error_payload();
            $payload['diagnostic_id'] = $diagnosticId;
            admin_storage_statistics_json_response($payload);
            return;
        }
        admin_log_event(
            'error',
            'storage_statistics.update_failed',
            'Admin storage statistics update failed.',
            ['exception' => $exception->getMessage()],
        );
        admin_storage_statistics_json_response([
            'ok' => false,
            'status' => 'error',
            'error' => $exception->getMessage(),
        ]);
    }
}

/**
 * Process an explicit database table statistics recompute request.
 *
 * @return void Recomputes database usage statistics and redirects to the
 *     database statistics tab with a flash notice.
 */
function cms_admin_database_usage_recompute(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }

    verify_csrf();
    try {
        $report = function_exists(
            'Gallery\\Services\\admin_database_usage_recompute_statistics',
        )
            ? admin_database_usage_recompute_statistics()
            : [
                'ok' => false,
                'error' => 'Database usage service is not available.',
            ];
        if (!empty($report['ok'])) {
            flash_message('admin_notice', t(
                'admin.database_usage.recompute_done',
                'Database statistics recomputed. Analyzed {tables} table(s) in {seconds} second(s).',
                [
                    'tables' => (string) (int) ($report['table_count'] ?? 0),
                    'seconds' => number_format(
                        (float) ($report['duration_seconds'] ?? 0.0),
                        3,
                    ),
                ],
            ));
        } else {
            flash_message('admin_notice', t(
                'admin.database_usage.recompute_partial',
                'Database statistics recompute finished with {failed} failed table(s). Check Admin logs for details.',
                [
                    'failed' => (string) (int) (
                        $report['failed_table_count'] ?? 0
                    ),
                ],
            ));
        }
    } catch (Throwable $exception) {
        admin_log_event(
            'error',
            'database_usage.recompute_failed',
            'Admin database statistics recompute failed.',
            ['exception' => $exception->getMessage()],
            ['category' => 'database', 'severity' => 'error'],
        );
        flash_message('admin_notice', t(
            'admin.database_usage.recompute_failed',
            'Database statistics recompute failed: {error}',
            ['error' => $exception->getMessage()],
        ));
    }

    redirect_to(url_for('admin_storage_statistics', ['tab' => 'database']));
}

/**
 * Build the JSON payload for a storage statistics Ajax response.
 *
 * @param array<string,mixed> $state Storage job state fields used to prepare
 *     the progress response and optional rendered snapshot.
 * @return array{ok:bool,status:string,processed:int,total:int,percent:float,message:string,html?:string,status_text?:string} Progress fields and, when a snapshot exists, its rendered panel.
 */
function admin_storage_statistics_controller_payload(array $state): array
{
    $status = (string) ($state['status'] ?? 'running');
    $message = (string) ($state['message'] ?? '');
    if ($message === '' && $status === 'missing') {
        $message = t(
            'admin.storage.progress_missing_job',
            'No running storage statistics job was found.',
        );
    } elseif ($status === 'stale') {
        $message = t(
            'admin.storage.progress_stale',
            'Gallery data changed while statistics were being calculated. Start a new update.',
        );
    }

    $payload = [
        'ok' => !empty($state['ok']),
        'status' => $status,
        'processed' => (int) ($state['processed'] ?? 0),
        'total' => (int) ($state['total'] ?? 0),
        'percent' => (float) ($state['percent'] ?? 0.0),
        'message' => $message,
    ];

    if (is_array($state['snapshot'] ?? null)) {
        ob_start();
        view_render_admin_storage_statistics_panel($state['snapshot']);
        $payload['html'] = (string) ob_get_clean();
        $payload['status_text'] = view_admin_storage_snapshot_status(
            $state['snapshot'],
        );
    }

    return $payload;
}

/**
 * Emit a JSON response for storage statistics endpoints.
 *
 * @param array{ok?:bool,status?:string,processed?:int,total?:int,percent?:float,message?:string,workflow_id?:string,workflow_status?:string,phase?:string,phase_percent?:float,overall_percent?:float,stages?:list<array<string,mixed>>,html?:string,status_text?:string,error?:string,diagnostic_id?:string} $payload Storage update response fields in either workflow envelope.
 * @return void Emits a no-store JSON response.
 */
function admin_storage_statistics_json_response(array $payload): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Backward-compatible wrapper for older controller/view code.
 *
 * @return void Emits the URL rewrite warning markup through the view helper.
 */
function render_admin_url_rewrite_warning(): void
{
    view_render_admin_url_rewrite_warning([
        'url_rewrite_compatibility' => url_rewrite_compatibility(),
    ]);
}

/**
 * Backward-compatible wrapper for older controller/view code.
 *
 * @param string $className Class name value.
 * @return void Emits the URL rewrite card markup through the view helper.
 */
function render_admin_url_rewrite_card(string $className): void
{
    view_render_admin_url_rewrite_card($className, [
        'url_rewrite_enabled' => url_rewrite_enabled(),
        'url_rewrite_compatibility' => url_rewrite_compatibility(),
    ]);
}

/**
 * Resolve owned Maintenance preference targets without accepting arbitrary URLs.
 *
 * @param string $fallbackUrl Existing direct-page destination for unmarked requests.
 * @return string Fixed content/system destination or the supplied controller fallback.
 */
function admin_dashboard_content_return_url(string $fallbackUrl): string
{
    $tab = $_POST['maintenance_return'] ?? '';
    return (
        in_array($tab, ['content', 'system'], true)
            ? url_for('admin_maintenance_center', [
                'tab' => 'tools',
                'maintenance_tab' => $tab,
            ])
            : $fallbackUrl
    );
}

/**
 * Complete an enhanced Maintenance preference write with authoritative values.
 *
 * @param array<string,bool> $values Persisted booleans keyed by this route's
 *     existing checkbox field names; never inferred from the submitted intent.
 * @param string $message Localized success or safe capability/schema refusal.
 * @param bool $ok Whether the permitted write completed successfully.
 * @return bool True after emitting JSON; false leaves the classic POST fallback.
 */
function admin_dashboard_content_json_response(
    array $values,
    string $message,
    bool $ok = true,
): bool {
    if (!admin_wants_json()) {
        return false;
    }
    $mutation = admin_mutation_descriptor('settings.update', 'settings', 'update');
    $fallback = [
        'redirect_url' => admin_dashboard_content_return_url(url_for('admin')),
    ];
    $payload = $ok
        ? admin_mutation_success_envelope($message, $mutation, null, [], $fallback)
        : admin_mutation_error_envelope(
            $message,
            'settings_refused',
            $mutation,
            $fallback,
        );
    $payload['setting_values'] = $values;
    http_response_code($ok ? 200 : 422);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return true;
}

/**
 * Persist the URL rewrite admin setting and return to its originating control group.
 *
 * @return void Emit authoritative JSON for autosave or redirect the classic POST.
 */
function cms_admin_url_rewrite(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();
    set_url_rewrite_enabled(isset($_POST['url_rewrite_enabled']));
    if (admin_dashboard_content_json_response(
        ['url_rewrite_enabled' => url_rewrite_enabled()],
        t('admin.dashboard.notice_url_rewrite_saved', 'URL rewrite setting saved.'),
    )) {
        return;
    }
    flash_message(
        'admin_notice',
        ''
            . t(
                'admin.dashboard.notice_url_rewrite_saved',
                'URL rewrite setting saved.',
            )
            . '',
    );
    redirect_to(admin_dashboard_content_return_url(url_for('admin', [
        'url_rewrite_saved' => 1,
    ])));
}

/**
 * Persist the optional public search setting and retain the selected maintenance group.
 *
 * @return void Emit persisted search state/refusal as JSON or retain the classic redirect.
 */
function cms_admin_public_search_settings(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();
    if (
        function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        )
        && !feature_capability_effective_enabled('public_search')
    ) {
        if (admin_dashboard_content_json_response(
            ['public_home_search_enabled' => public_home_search_enabled()],
            t(
                'admin.dashboard.notice_public_search_disabled',
                'Public search is disabled in Admin > Features.',
            ),
            false,
        )) {
            return;
        }
        flash_message('admin_notice', t(
            'admin.dashboard.notice_public_search_disabled',
            'Public search is disabled in Admin > Features.',
        ));
        redirect_to(admin_dashboard_content_return_url(url_for('admin')));
    }
    set_public_home_search_enabled(isset($_POST['public_home_search_enabled']));
    admin_log_event(
        'info',
        'settings.public_search_updated',
        'Admin updated the public home search setting.',
        [
            'enabled' => public_home_search_enabled(),
        ],
    );
    if (admin_dashboard_content_json_response(
        ['public_home_search_enabled' => public_home_search_enabled()],
        t('admin.dashboard.notice_public_search_saved', 'Public search setting saved.'),
    )) {
        return;
    }
    flash_message('admin_notice', t(
        'admin.dashboard.notice_public_search_saved',
        'Public search setting saved.',
    ));
    redirect_to(admin_dashboard_content_return_url(url_for('admin')));
}

/**
 * Persist the GPS map default or reset gallery overrides without changing that default.
 *
 * @return void Emit authoritative JSON for a verified default save/refusal;
 *     classic and bulk-reset requests retain their owned redirects.
 */
function cms_admin_exif_gps_settings(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();
    $schemaStatus = presentation_gps_override_schema_status();
    if (!schema_inspection_is_available($schemaStatus)) {
        $message = schema_inspection_is_unknown($schemaStatus)
            ? t(
                'admin.dashboard.exif_gps_schema_unknown',
                'EXIF/GPS defaults were not changed because the gallery override schema could not be verified. Check System Health.',
            )
            : t(
                'admin.dashboard.exif_gps_requires_migration',
                'EXIF/GPS default controls will be available after the database migration is applied.',
            );
        if (admin_dashboard_content_json_response(
            ['exif_gps_default_enabled' => exif_gps_default_enabled()],
            $message,
            false,
        )) {
            if (schema_inspection_is_unknown($schemaStatus)) {
                presentation_schema_log_degraded($schemaStatus, 'gps_default_setting_save');
            }
            return;
        }
        if (schema_inspection_is_unknown($schemaStatus)) {
            presentation_schema_log_degraded(
                $schemaStatus,
                'gps_default_setting_save',
            );
            flash_message('admin_notice', t(
                'admin.dashboard.exif_gps_schema_unknown',
                'EXIF/GPS defaults were not changed because the gallery override schema could not be verified. Check System Health.',
            ));
        } else {
            flash_message('admin_notice', t(
                'admin.dashboard.exif_gps_requires_migration',
                'EXIF/GPS default controls will be available after the database migration is applied.',
            ));
        }
        redirect_to(admin_dashboard_content_return_url(url_for('admin')));
    }

    // The dedicated bulk reset must not infer an unchecked default from its absent checkbox.
    $resetOnly = ($_POST['reset_gallery_overrides_only'] ?? '') === '1';
    if (!$resetOnly) {
        set_exif_gps_default_enabled(
            !empty($_POST['exif_gps_default_enabled']),
        );
    }
    // $resetCount stores how many explicit gallery overrides were removed.
    $resetCount = !empty($_POST['reset_gallery_overrides'])
        ? reset_all_gallery_gps_map_overrides()
        : 0;
    admin_log_event(
        'info',
        'settings.exif_gps_updated',
        'Admin updated EXIF/GPS display defaults.',
        [
            'default_enabled' => exif_gps_default_enabled(),
            'reset_gallery_overrides' => $resetCount,
        ],
    );

    if (!$resetOnly && empty($_POST['reset_gallery_overrides'])
        && admin_dashboard_content_json_response(
            ['exif_gps_default_enabled' => exif_gps_default_enabled()],
            t('admin.dashboard.notice_exif_gps_saved', 'EXIF/GPS defaults saved.'),
        )) {
        return;
    }

    if ($resetOnly) {
        flash_message('admin_notice', t(
            'admin.dashboard.content_gps_reset_done',
            'Reset {count} gallery GPS override(s). The global default was kept.',
            ['count' => (string) $resetCount],
        ));
    } elseif ($resetCount > 0) {
        flash_message('admin_notice', t(
            'admin.dashboard.notice_exif_gps_saved_with_reset',
            'EXIF/GPS defaults saved. Reset {count} gallery override(s).',
            ['count' => (string) $resetCount],
        ));
    } else {
        flash_message('admin_notice', t(
            'admin.dashboard.notice_exif_gps_saved',
            'EXIF/GPS defaults saved.',
        ));
    }
    redirect_to(admin_dashboard_content_return_url(url_for('admin')));
}

/**
 * Persist crawler protection settings and retain the selected maintenance group.
 *
 * @return void Emit authoritative protection/logging JSON or retain the classic redirect.
 */
function cms_admin_seo_guard_settings(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();

    set_seo_request_guard_enabled(!empty($_POST['seo_request_guard_enabled']));
    set_seo_request_guard_logging_enabled(
        !empty($_POST['seo_request_guard_logging_enabled']),
    );
    admin_log_event(
        'info',
        'settings.seo_request_guard_updated',
        'Admin updated SEO request guard settings.',
        [
            'enabled' => seo_request_guard_enabled(),
            'logging_enabled' => seo_request_guard_logging_enabled(),
        ],
        ['category' => 'security', 'severity' => 'info'],
    );

    if (admin_dashboard_content_json_response(
        [
            'seo_request_guard_enabled' => seo_request_guard_enabled(),
            'seo_request_guard_logging_enabled' => seo_request_guard_logging_enabled(),
        ],
        t('admin.dashboard.notice_seo_guard_saved', 'SEO request guard setting saved.'),
    )) {
        return;
    }

    flash_message('admin_notice', t(
        'admin.dashboard.notice_seo_guard_saved',
        'SEO request guard setting saved.',
    ));
    redirect_to(admin_dashboard_content_return_url(
        url_for('admin') . '#admin-tab-maintenance',
    ));
}

/**
 * Backward-compatible wrapper for older controller/view code.
 *
 * @param bool $flightNavdataReady Flight navdata ready value.
 * @param array<string,mixed> $flightNavdataStatus Flight navdata status fields
 *     consumed by the view helper.
 * @return void Emits the navigation data maintenance card markup.
 */
function render_admin_navdata_maintenance_card(
    bool $flightNavdataReady,
    array $flightNavdataStatus,
): void {
    view_render_admin_navdata_maintenance_card(
        $flightNavdataReady,
        $flightNavdataStatus,
    );
}

/**
 * Refresh navigation data in place after authentication and CSRF checks.
 *
 * @return void Emits AJAX completion or the ordinary POST fallback.
 */
function cms_admin_update_navdata(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();

    // Accept only the two owned surfaces, including the non-JavaScript return path.
    $returnPage = ($_POST['navdata_return_page'] ?? '') === 'admin_navdata'
        ? 'admin_navdata'
        : 'admin';
    try {
        $async = admin_wants_json();
        if ($async) {
            // Downloads and database import must not hold this visitor's session.
            session_write_close();
            ignore_user_abort(true);
        }
        $outcome = flight_map_navdata_refresh(
            !empty($_POST['navdata_check_due']),
        );
        $result = (array) $outcome['result'];
        if ($async) {
            if ($outcome['state'] === 'updated') {
                admin_log_event(
                    'info',
                    'flight_map.navdata_updated',
                    'Admin updated flight-map navdata from OurAirports.',
                    $result,
                );
            }
            $message = $outcome['state'] === 'updated'
                ? t('admin.dashboard.notice_navdata_updated', [
                    'airports' => (int) ($result['airports'] ?? 0),
                    'navaids' => (int) ($result['navaids'] ?? 0),
                    'skipped' => (int) ($result['skipped'] ?? 0),
                    'deleted' => (int) ($result['deleted'] ?? 0),
                ])
                : t(
                    $outcome['state'] === 'busy'
                        ? 'admin.dashboard.navdata_busy'
                        : 'admin.dashboard.navdata_current',
                );
            $payload = admin_mutation_success_envelope(
                $message,
                admin_mutation_descriptor(
                    'navigation_data.refresh',
                    'navigation_data',
                    'refresh',
                ),
                admin_mutation_panel_metadata('navigation_data'),
                [],
                ['redirect_url' => url_for($returnPage)],
            );
            $status = flight_map_navdata_status();
            ob_start();
            view_render_admin_navdata_maintenance_card(
                !empty($status['ready']),
                $status,
                $returnPage,
            );
            $payload['html'] = (string) ob_get_clean();
            $payload['state'] = $outcome['state'];
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
            echo json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
            return;
        }
        admin_log_event(
            'info',
            'flight_map.navdata_updated',
            'Admin updated flight-map navdata from OurAirports.',
            $result,
        );
        flash_message('admin_notice', t(
            'admin.dashboard.notice_navdata_updated',
            'Updated flight-map navdata. Imported {airports} airport identifier(s), {navaids} navaid(s), skipped {skipped} row(s), removed {deleted} stale row(s).',
            [
                'airports' => (int) ($result['airports'] ?? 0),
                'navaids' => (int) ($result['navaids'] ?? 0),
                'skipped' => (int) ($result['skipped'] ?? 0),
                'deleted' => (int) ($result['deleted'] ?? 0),
            ],
        ));
    } catch (Throwable $exception) {
        if (admin_wants_json()) {
            $reference = bin2hex(random_bytes(6));
            admin_log_event(
                'error',
                'flight_map.navdata_failed',
                'Navigation data refresh failed.',
                [
                    'reference' => $reference,
                    'exception_class' => $exception::class,
                ],
            );
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
            http_response_code(503);
            echo json_encode([
                'ok' => false,
                'message' => t('admin.dashboard.notice_navdata_failed', [
                    'error' => 'Reference: ' . $reference,
                ]),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        admin_log_event(
            'error',
            'flight_map.navdata_failed',
            'Admin flight-map navdata update failed.',
            ['exception' => $exception->getMessage()],
        );
        flash_message('admin_notice', t(
            'admin.dashboard.notice_navdata_failed',
            'Flight-map navdata update failed: {error}',
            ['error' => $exception->getMessage()],
        ));
    }

    redirect_to(url_for($returnPage));
}

/**
 * Backward-compatible wrapper for older controller/view code.
 *
 * @return void Renders the development-mode panel.
 */
function render_admin_devmode_panel(): void
{
    view_render_admin_devmode_panel(['dev_mode_enabled' => dev_mode_enabled()]);
}

/**
 * Persist the admin dev mode setting.
 *
 * @return void Emit canonical JSON for autosave or redirect the classic POST
 *     to its owned Maintenance target after saving the authenticated preference.
 */
function cms_admin_devmode(): void
{
    require_admin();
    if (request_method() !== 'POST') {
        cms_not_found();
        return;
    }
    verify_csrf();
    set_dev_mode_enabled(isset($_POST['dev_mode_enabled']));
    $message = t(
        'admin.dashboard.notice_devmode_saved',
        'Dev mode setting saved.',
    );
    if (admin_dashboard_content_json_response(
        ['dev_mode_enabled' => dev_mode_enabled()],
        $message,
    )) {
        return;
    }
    flash_message('admin_notice', e($message));
    redirect_to(admin_dashboard_content_return_url(url_for('admin')));
}

/**
 * Backward-compatible wrapper for older controller/view code.
 *
 * @param string $message Message value.
 * @return void Renders the migration notice with the supplied message.
 */
function render_admin_migration_notice(string $message): void
{
    view_render_admin_migration_notice($message);
}

/**
 * Run pending database migrations from the Admin dashboard.
 *
 * @return void
 */
function cms_admin_run_migrations(): void
{
    require_admin();
    verify_csrf();
    try {
        // $ran stores an intermediate value used by the surrounding gallery workflow.
        $ran = run_migrations();
        if ($ran) {
            admin_log_event(
                'info',
                'migrations.ran',
                'Admin ran pending migrations.',
                ['versions' => $ran],
            );
            flash_message(
                'admin_notice',
                ''
                    . e(t(
                        'admin.dashboard.notice_migrations_applied',
                        'Applied migrations:',
                    ))
                    . ' '
                    . implode(', ', $ran)
                    . '.',
            );
            redirect_to(url_for('admin'));
        }
        admin_log_event(
            'info',
            'migrations.current',
            'Admin checked migrations and database was already current.',
        );
        flash_message(
            'admin_notice',
            ''
                . e(t(
                    'admin.dashboard.notice_database_current',
                    'Database is already current.',
                ))
                . '',
        );
        redirect_to(url_for('admin'));
    } catch (Throwable $exception) {
        admin_log_event(
            'error',
            'migrations.failed',
            'Admin migration run failed.',
            ['exception_type' => get_debug_type($exception)],
        );
        flash_message(
            'admin_notice',
            e(t(
                'admin.dashboard.notice_migration_failed',
                'Database migration could not be completed. Retry from this page; if it still fails, review Runtime diagnostics.',
            )),
        );
        redirect_to(url_for('admin'));
    }
}
