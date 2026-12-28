<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_storage_statistics.php
 * Module Type: View Module
 *
 * Purpose:
 *   Renders detailed Admin dashboard storage statistics.
 *
 * Responsibilities:
 *   - Keep storage statistic markup outside the dashboard controller
 *   - Render compact summary cards and CSS-based charts without JavaScript
 *   - Format byte counts consistently with the Admin dashboard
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

namespace Gallery\Views;

use function Gallery\Core\csrf_token;
use function Gallery\Core\e;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\url_for;
use function Gallery\Core\format_bytes;
use function Gallery\Services\t;

/**
 * Render the dedicated Admin storage statistics page.
 *
 * @param ?array $statistics Statistics value.
 * @param ?array $databaseUsage Database usage value.
 * @param string $activeTab Active tab value.
 * @param string $notice Notice value.
 * @param array<string, mixed> $databaseMaintenance Explicit maintenance view model.
 * @param bool $inspectorEnabled Whether this principal may open inspector contexts.
 * @param string $inspectorScope Opaque installation and account preference scope.
 * @return void
 */
function view_render_admin_storage_statistics_page(
    ?array $statistics,
    ?array $databaseUsage = null,
    string $activeTab = 'files',
    string $notice = '',
    array $databaseMaintenance = [],
    bool $inspectorEnabled = false,
    string $inspectorScope = '',
): void {
    $activeTab = view_admin_storage_statistics_normalize_tab($activeTab);
    render_header(t('admin.storage.page_title', 'Storage statistics'));

    echo
        '<section class="ui-surface ui-surface--flat admin-operational-hero admin-storage-hero"><div><p class="admin-kicker">'
            . e(t('admin.storage.kicker', 'Storage'))
            . '</p><h1>'
            . e(t('admin.storage.page_title', 'Storage statistics'))
            . '</h1></div>';
    echo
        '<div class="admin-hero-actions"><a class="ui-button ui-button--secondary" href="'
            . e(url_for('admin'))
            . '">'
            . e(t('admin.storage.back_to_dashboard', 'Back to dashboard'))
            . '</a></div></section>';

    view_render_admin_storage_statistics_notice($notice);
    echo '<section class="ui-surface ui-surface--translucent admin-storage-controls">';
    view_render_admin_storage_statistics_tabs($activeTab);
    echo
        '<div class="admin-storage-update-all" data-admin-storage-statistics data-update-url="'
            . e(url_for('admin_storage_statistics_update'))
            . '" data-csrf-token="'
            . e(csrf_token())
            . '">';
    echo
        '<div class="admin-storage-update-actions"><button type="button" class="ui-button" data-admin-storage-update-button>'
            . view_admin_menu_icon('update')
            . '<span data-admin-storage-update-button-label>'
            . e(t('admin.storage.update_all_button', 'Update all'))
            . '</span></button><span class="ui-feedback" data-admin-storage-status data-ui-state="info" role="status">'
            . e(t('admin.storage.update_all_ready', 'Ready'))
            . '</span><details class="admin-storage-help ui-help"><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.storage.update_all_help_label', 'Storage update help'))
            . '">?</summary><div class="ui-help__panel">'
            . e(t(
                'admin.storage.update_all_help',
                'Update file statistics, refresh database estimates with ANALYZE TABLE, and run the read-only database inspection. This does not clean data, repair schema, or optimize tables.',
            ))
            . '</div></details></div>';
    echo
        '<div class="admin-storage-progress ui-progress" data-ui-state="ready" data-admin-storage-progress hidden><progress class="ui-progress__bar" max="100" data-admin-storage-progress-fill aria-label="'
            . e(t(
                'admin.storage.update_all_progress_label',
                'Storage update progress',
            ))
            . '"></progress><div class="admin-storage-progress-meta"><span class="ui-progress__label" data-admin-storage-progress-label>'
            . e(t(
                'admin.storage.update_all_starting',
                'Preparing the storage update.',
            ))
            . '</span><span class="ui-progress__value" data-admin-storage-progress-count></span></div></div>';
    echo '</div></section>';
    if ($inspectorEnabled && $activeTab !== 'maintenance') {
        view_render_admin_storage_inspector($inspectorScope);
    }
    echo '<div class="admin-storage-content" data-admin-storage-content>';

    if ($activeTab === 'database') {
        if (function_exists(
            'Gallery\\Views\\view_render_admin_database_usage_panel',
        )) {
            view_render_admin_database_usage_panel($databaseUsage, $inspectorEnabled);
        }
        echo '</div>';
        render_footer();
        return;
    }
    if ($activeTab === 'maintenance') {
        if (function_exists(
            'Gallery\\Views\\view_render_admin_database_maintenance_panel',
        )) {
            view_render_admin_database_maintenance_panel(
                is_array($databaseMaintenance['report'] ?? null)
                    ? $databaseMaintenance['report']
                    : null,
                is_array($databaseMaintenance['cleanup_state'] ?? null)
                    ? $databaseMaintenance['cleanup_state']
                    : [],
                is_array($databaseMaintenance['repair_readiness'] ?? null)
                    ? $databaseMaintenance['repair_readiness']
                    : [],
                !empty($databaseMaintenance['mutations_enabled']),
            );
        }
        echo '</div>';
        render_footer();
        return;
    }

    echo '<div data-admin-storage-results>';
    if (is_array($statistics) && $statistics !== []) {
        view_render_admin_storage_statistics_panel($statistics, $inspectorEnabled);
    } else {
        view_render_admin_storage_empty_panel();
    }
    echo '</div>';

    echo '</div>';
    render_footer();
}

/**
 * Render the dormant shared inspector outside replaceable overview fragments.
 *
 * @param string $scope Opaque installation and account preference scope.
 * @return void Outputs one closed dialog with localized controls and feedback.
 */
function view_render_admin_storage_inspector(string $scope): void
{
    echo '<dialog class="ui-dialog ui-dialog--workspace" data-ui-admin-scope data-storage-inspector'
        . ' aria-labelledby="storage-inspector-title" data-endpoint="'
        . e(url_for('admin_storage_inspector')) . '" data-csrf="'
        . e(csrf_token()) . '" data-inspector-scope="' . e($scope) . '" data-table-label="'
        . e(t('admin.database_usage.table_count', 'Tables')) . '" data-size-label="'
        . e(t('admin.database_maintenance.size', 'Size')) . '" data-table-caption="'
        . e(t('admin.database_usage.all_tables_title', 'Largest DB tables')) . '" data-count-label="'
        . e(t('admin.storage.inspector.count', 'Count rows')) . '"';
    foreach ([
        'name' => t('admin.gallery_report.export.filename', 'Filename'),
        'gallery' => t('admin.storage.inspector.gallery', 'Gallery'),
        'path' => t('admin.storage.inspector.path', 'Path'),
        'format' => t('admin.storage.inspector.format', 'Format'),
        'recorded' => t('admin.storage.inspector.recorded', 'Indexed size'),
        'dimensions' => t('admin.storage.inspector.dimensions', 'Dimensions'),
        'verified' => t('admin.storage.inspector.verified', 'Verified size'),
        'file-status' => t('admin.gallery_report.export.exists', 'Exists'),
        'data' => t('admin.database_usage.sql_data_pages', 'SQL data pages'),
        'indexes' => t('admin.database_usage.sql_indexes', 'SQL indexes'),
        'size' => t('admin.database_maintenance.size', 'Size'),
        'rows' => t('admin.database_usage.estimated_rows', 'Estimated rows'),
        'exact' => t('admin.storage.inspector.exact', 'Exact rows'),
        'engine' => t('admin.database_maintenance.engine', 'Engine'),
        'collation' => t('admin.database_maintenance.collation', 'Collation'),
    ] as $field => $label) {
        echo ' data-stat-' . $field . '="' . e($label) . '"';
    }
    foreach ([
        'verify' => t('admin.storage.inspector.verify', 'Verify file'),
        'cached' => t('admin.storage.inspector.cached', 'Cached totals'),
        'display-master' => t('admin.storage.display_masters', 'Display masters'),
        'masters' => t('admin.storage.inspector.master_candidates', 'DNG sources'),
        'master-verify' => t('admin.storage.inspector.master_verify', 'Verify display master'),
        'thumbnails' => t('admin.storage.generated_thumbnails', 'Generated thumbnails'),
        'source' => t('admin.storage.source_only', 'Source photos only'),
        'source-column' => t('admin.gallery_report.export.filename', 'Filename'),
        'data' => t('admin.storage.inspector.data', 'Data'),
        'prev' => t('admin.storage.inspector.prev', 'Previous page'),
        'next' => t('admin.storage.inspector.next', 'Next page'),
        'definition' => t('admin.storage.inspector.definition', 'Definition'),
        'statistics' => t('admin.storage.inspector.statistics', 'Statistics'),
        'columns' => t('admin.storage.inspector.columns', 'Columns'),
        'indexes' => t('admin.storage.inspector.indexes', 'Indexes'),
        'constraints' => t('admin.storage.inspector.constraints', 'Constraints'),
        'references' => t('admin.storage.inspector.references', 'Foreign keys'),
        'export-csv' => t('admin.storage.inspector.export_csv', 'Export this page as CSV'),
        'export-json' => t('admin.storage.inspector.export_json', 'Export this page as JSON'),
        'reset' => t('admin.storage.inspector.reset', 'Reset settings'),
        'forward' => t('admin.storage.inspector.forward', 'Referenced records'),
        'reverse' => t('admin.storage.inspector.reverse', 'Referencing records'),
        'presets' => t('admin.storage.inspector.presets', 'Filter presets'),
        'preset-name' => t('admin.storage.inspector.preset_name', 'Preset name'),
        'save-preset' => t('admin.storage.inspector.save_preset', 'Save preset'),
        'delete-preset' => t('admin.storage.inspector.delete_preset', 'Delete preset'),
        'add-filter' => t('admin.storage.inspector.add_filter', 'Add filter'),
        'remove-filter' => t('admin.storage.inspector.remove_filter', 'Remove filter'),
        'contains' => t('admin.storage.inspector.contains', 'Contains'),
        'starts' => t('admin.storage.inspector.starts', 'Starts with'),
        'null' => t('admin.storage.inspector.null', 'Is NULL'),
        'not-null' => t('admin.storage.inspector.not_null', 'Is not NULL'),
        'column-width' => t('admin.storage.inspector.column_width', 'Column width'),
        'move-earlier' => t('admin.storage.inspector.move_earlier', 'Move earlier'),
        'move-later' => t('admin.storage.inspector.move_later', 'Move later'),
        'export-page' => t('admin.storage.inspector.export_page', 'This page'),
        'export-filtered' => t('admin.storage.inspector.export_filtered', 'Export filtered rows'),
        'export-all-columns' => t('admin.storage.inspector.export_all_columns', 'All permitted columns'),
        'export-limited' => t('admin.storage.inspector.export_limited', 'Export limit reached'),
        'sql-time' => t('admin.storage.inspector.sql_time', 'SQL time'),
        'server-time' => t('admin.storage.inspector.server_time', 'Server time'),
        'request-time' => t('admin.storage.inspector.request_time', 'Request time'),
        'query-count' => t('admin.storage.inspector.query_count', 'SQL queries'),
        'returned-rows' => t('admin.storage.inspector.returned_rows', 'Returned rows'),
        'response-bytes' => t('admin.storage.inspector.response_bytes', 'Response bytes'),
        'diagnostics' => t('admin.storage.inspector.diagnostics', 'Diagnostics'),
        'variant' => t('admin.storage.inspector.variant', 'Variant'),
        'edit-external' => t('admin.storage.inspector.edit_external', 'Edit in new tab'),
        'open-external' => t('admin.storage.inspector.open_external', 'Open in new tab'),
        'compare' => t('admin.storage.inspector.compare', 'Compare'),
        'preview' => t('admin.storage.inspector.preview', 'Preview'),
        'original' => t('admin.storage.inspector.original', 'Original'),
        'tab-unavailable' => t('admin.storage.inspector.tab_unavailable', 'Unavailable for this table'),
        'browse-limited' => t('admin.storage.inspector.browse_limited', 'Browse limit reached'),
        'operator' => t('admin.storage.inspector.operator', 'Operator'),
        'page-size' => t('admin.storage.inspector.page_size', 'Rows per page'),
        'copy-ddl' => t('admin.storage.inspector.copy_ddl', 'Copy SQL'),
        'copy-record' => t('admin.storage.inspector.copy_record', 'Copy record'),
        'filter' => t('admin.storage.inspector.filter', 'Filter'),
        'apply' => t('admin.storage.inspector.apply', 'Apply'),
        'clear' => t('admin.storage.inspector.clear', 'Clear'),
        'refresh' => t('admin.storage.inspector.refresh', 'Refresh'),
        'value' => t('admin.storage.inspector.value', 'Value'),
    ] as $field => $label) {
        echo ' data-inspector-label-' . $field . '="' . e($label) . '"';
    }
    echo '><header class="ui-dialog__header ui-dialog__workspace-header">'
        . '<h2 class="ui-dialog__title" id="storage-inspector-title" tabindex="-1"></h2>';
    foreach ([
        'back' => ['back', t('admin.storage.inspector.back', 'Back')],
        'expand' => ['expand', t('admin.storage.inspector.expand', 'Fullscreen')],
        'close' => ['close', t('admin.storage.inspector.close', 'Close')],
    ] as $action => [$icon, $label]) {
        echo '<button type="button" class="ui-button ui-button--quiet ui-button--icon" data-inspector-'
            . $action . ' aria-label="' . e($label) . '" title="' . e($label) . '"'
            . ($action === 'expand' ? ' aria-pressed="false"' : '')
            . ($action === 'back' ? ' hidden' : '') . '>'
            . view_admin_menu_icon($icon) . '</button>';
    }
    echo '</header>'
        . '<template data-inspector-icon="photo">' . view_admin_menu_icon('gallery-background') . '</template>'
        . '<template data-inspector-icon="preview">' . view_admin_menu_icon('gallery-eye') . '</template>'
        . '<template data-inspector-icon="edit-external">' . view_admin_menu_icon('rename') . '</template>'
        . '<template data-inspector-icon="open-external">' . view_admin_menu_icon('external-link') . '</template>'
        . '<div class="ui-dialog__body" data-inspector-body></div>'
        . '<p class="ui-feedback" role="status" data-ui-state="working" data-inspector-loading hidden>'
        . e(t('admin.storage.inspector.loading', 'Loading…')) . '</p>'
        . '<p class="ui-feedback" role="alert" data-ui-state="error" data-inspector-error hidden>'
        . e(t('admin.storage.inspector.error', 'Could not load details.')) . '</p>'
        . '<p class="ui-feedback" data-ui-state="info" data-inspector-empty hidden>'
        . e(t('admin.storage.inspector.empty', 'No details available.')) . '</p></dialog>';
}

/**
 * Render the local tab navigation for the dedicated storage statistics page.
 *
 * @param string $activeTab Active tab value.
 * @return void
 */
function view_render_admin_storage_statistics_tabs(string $activeTab): void
{
    $activeTab = view_admin_storage_statistics_normalize_tab($activeTab);
    $tabs = [
        'files' => [
            'label' => t('admin.storage.tab_files', 'Files'),
            'url' => url_for('admin_storage_statistics', ['tab' => 'files']),
            'icon' => 'galleries',
        ],
        'database' => [
            'label' => t('admin.storage.tab_database', 'Database'),
            'url' => url_for('admin_storage_statistics', ['tab' => 'database']),
            'icon' => 'report',
        ],
        'maintenance' => [
            'label' => t(
                'admin.storage.tab_database_maintenance',
                'DB maintenance',
            ),
            'url' => url_for('admin_storage_statistics', [
                'tab' => 'maintenance',
            ]),
            'icon' => 'maintenance',
        ],
    ];

    echo
        '<nav class="admin-storage-tabs ui-tabs ui-tabs--nested" aria-label="'
            . e(t('admin.storage.tabs_aria', 'Storage statistics sections'))
            . '">';
    echo '<div class="admin-storage-tab-list ui-tabs__list">';
    foreach ($tabs as $tabKey => $tab) {
        $isActive = $activeTab === $tabKey;
        echo
            '<a class="admin-storage-tab ui-tabs__item"'
                . ($isActive ? ' aria-current="page"' : '')
                . ' href="'
                . e((string) $tab['url'])
                . '">';
        echo
            '<span class="admin-storage-tab-label">'
                . view_admin_menu_icon((string) $tab['icon'])
                . e((string) $tab['label'])
                . '</span>';
        echo '</a>';
    }
    echo '</div></nav>';
}

/**
 * Normalize the requested storage statistics tab.
 *
 * @param string $activeTab Active tab value.
 * @return string Text result for the caller.
 */
function view_admin_storage_statistics_normalize_tab(string $activeTab): string
{
    return in_array($activeTab, ['files', 'database', 'maintenance'], true)
        ? $activeTab
        : 'files';
}

/**
 * Render a storage-page notice when a controller action sets one.
 *
 * @param string $notice Notice text.
 * @return void Renders the notice when non-empty.
 */
function view_render_admin_storage_statistics_notice(string $notice): void
{
    $notice = trim($notice);
    if ($notice === '') {
        return;
    }
    echo '<div class="admin-storage-notice ui-feedback ui-feedback--notice" data-ui-state="info" role="status">' . e($notice) . '</div>';
}

/**
 * Render an empty placeholder before the first statistics scan exists.
 *
 * @return void Outputs the empty-state storage panel.
 */
function view_render_admin_storage_empty_panel(): void
{
    echo
        '<section class="admin-storage-panel ui-surface ui-surface--translucent admin-storage-empty-panel">'
            . '<div class="admin-panel-heading"><div><p class="admin-kicker">'
            . e(t('admin.storage.kicker', 'Storage'))
            . '</p><h2>'
            . e(t(
                'admin.storage.no_snapshot_title',
                'No detailed statistics yet',
            ))
            . '</h2></div><details class="admin-storage-help ui-help"><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.storage.chart_help_label', 'Chart explanations'))
            . '">?</summary><div class="ui-help__panel">'
            . e(t(
                'admin.storage.no_snapshot_hint',
                'Use Update all to measure photos, derivatives, PDF/music'
                    . ' originals and charts.',
            ))
            . '</div></details></div></section>';
}

/**
 * Return a short status label for the cached statistics snapshot.
 *
 * @param ?array $statistics Statistics value.
 * @return string Text result for the caller.
 */
function view_admin_storage_snapshot_status(?array $statistics): string
{
    if (!is_array($statistics) || $statistics === []) {
        return t(
            'admin.storage.no_snapshot_status',
            'No cached detailed statistics yet.',
        );
    }
    $generatedAt = view_admin_storage_int($statistics, 'generated_at');
    $status = $generatedAt > 0
        ? t(
            'admin.storage.cached_snapshot_status',
            'Last calculated {time}.',
            ['time' => date('Y-m-d H:i', $generatedAt)],
        )
        : t(
            'admin.storage.cached_snapshot_status_unknown_time',
            'Cached statistics are available.',
        );
    if (!empty($statistics['cache_stale'])) {
        $status .= ' '
        . t(
            'admin.storage.cached_snapshot_stale',
            'Gallery data changed since then, update is recommended.',
        );
    }
    return $status;
}

/**
 * Render the detailed storage statistics panel on the dashboard overview.
 *
 * @param array<string,int|float|string|bool|list<array{key:string,label:string,
 *     count:int,bytes:int,percent?:float,extension?:string,mime_type?:string,
 *     bucket_key?:string,label_key?:string,gallery_id?:int,folder_path?:string,
 *     kind?:string,format?:string}>> $statistics Cached byte/count totals,
 *     fingerprint/date/status scalars and source/derivative chart rows.
 * @param bool $inspectorEnabled Whether source inspection is available.
 * @return void Outputs the detailed storage statistics panel when a snapshot exists.
 */
function view_render_admin_storage_statistics_panel(array $statistics, bool $inspectorEnabled = false): void
{
    if ($statistics === []) {
        return;
    }

    $originalBytes = view_admin_storage_int($statistics, 'original_bytes');
    $thumbnailBytes = view_admin_storage_int(
        $statistics,
        'generated_thumbnail_bytes',
    );
    $displayMasterBytes = view_admin_storage_int(
        $statistics,
        'display_master_bytes',
    );
    $totalPictureBytes = view_admin_storage_int(
        $statistics,
        'total_picture_bytes',
    );
    $pdfBytes = view_admin_storage_int($statistics, 'pdf_bytes');
    $musicBytes = view_admin_storage_int($statistics, 'music_bytes');
    $pdfCount = view_admin_storage_int($statistics, 'pdf_count');
    $musicCount = view_admin_storage_int($statistics, 'music_count');
    $totalMediaBytes = view_admin_storage_int($statistics, 'total_media_bytes');
    $attachmentErrors = view_admin_storage_int(
        $statistics,
        'attachment_scan_errors',
    );
    $imageCount = view_admin_storage_int($statistics, 'image_count');
    $thumbnailCount = view_admin_storage_int(
        $statistics,
        'generated_thumbnail_count',
    );
    $displayMasterCount = view_admin_storage_int(
        $statistics,
        'display_master_count',
    );
    $averageOriginalBytes = view_admin_storage_int(
        $statistics,
        'average_original_bytes',
    );
    $largestOriginalBytes = view_admin_storage_int(
        $statistics,
        'largest_original_bytes',
    );
    $largestOriginalName = (string) (
        $statistics['largest_original_name'] ?? ''
    );
    $unknownSourceSizeCount = view_admin_storage_int(
        $statistics,
        'unknown_source_size_count',
    );
    $scanErrors = view_admin_storage_int($statistics, 'thumbnail_scan_errors');
    $generatedPercent = (float) (
        $statistics['generated_to_original_percent'] ?? 0.0
    );
    $generatedAt = view_admin_storage_int($statistics, 'generated_at');

    echo
        '<section class="admin-storage-panel ui-surface ui-surface--translucent" aria-label="'
            . e(t('admin.storage.panel_aria', 'Storage statistics'))
            . '">';
    echo
        '<div class="admin-panel-heading admin-storage-heading"><div><p class="admin-kicker">'
            . e(t('admin.storage.kicker', 'Storage'))
            . '</p><h2>'
            . e(t('admin.storage.title', 'Media storage details'))
            . '</h2></div>';
    view_render_admin_storage_chart_help([
        [
            t('admin.storage.title', 'Media storage'),
            t(
                'admin.storage.description',
                'Photo sizes come from the database. Update all measures'
                    . ' derivatives and indexed PDF/music originals.',
            ),
        ],
        [
            t('admin.storage.source_only', 'Source photos only'),
            t(
                'admin.storage.source_only_hint',
                '{count} indexed image(s), excluding generated thumbnails.',
                ['count' => (string) $imageCount],
            ),
        ],
        [
            t('admin.storage.generated_thumbnails', 'Generated thumbnails'),
            t(
                'admin.storage.generated_thumbnails_hint',
                '{count} generated JPG/WebP thumbnail file(s).',
                ['count' => (string) $thumbnailCount],
            ),
        ],
        [
            t('admin.storage.display_masters', 'Display masters'),
            t(
                'admin.storage.display_masters_hint',
                '{count} generated DNG browser-display master file(s).',
                ['count' => (string) $displayMasterCount],
            ),
        ],
        [
            t('admin.storage.total_with_generated', 'All picture storage'),
            t(
                'admin.storage.total_with_generated_hint',
                'Source photos plus generated picture derivatives. Generated media is {percent}% of source size.',
                ['percent' => number_format($generatedPercent, 1)],
            ),
        ],
        [
            t('admin.storage.file_types_title', 'Source file types'),
            t(
                'admin.storage.file_types_hint',
                'Grouped by file extension and weighted by source bytes.',
            ),
        ],
        [
            t('admin.storage.size_buckets_title', 'Source file sizes'),
            t(
                'admin.storage.size_buckets_hint',
                'Grouped by original file-size range and weighted by source bytes.',
            ),
        ],
        [
            t('admin.storage.largest_galleries_title', 'Largest galleries'),
            t(
                'admin.storage.largest_galleries_hint',
                'Top galleries by indexed source-photo bytes.',
            ),
        ],
        [
            t('admin.storage.generated_types_title', 'Generated media types'),
            t(
                'admin.storage.generated_types_hint',
                'Generated thumbnail and display-master files found on disk.',
            ),
        ],
    ]);
    echo '</div>';

    echo '<div class="admin-storage-summary-grid">';
    view_render_admin_storage_summary_card(
        t('admin.storage.source_only', 'Source photos only'),
        format_bytes($originalBytes),
        t(
            'admin.storage.source_only_hint',
            '{count} indexed image(s), excluding generated thumbnails.',
            ['count' => (string) $imageCount],
        ),
        'galleries',
        $inspectorEnabled ? 'source-images' : '',
    );
    view_render_admin_storage_summary_card(
        t('admin.storage.generated_thumbnails', 'Generated thumbnails'),
        format_bytes($thumbnailBytes),
        t(
            'admin.storage.generated_thumbnails_hint',
            '{count} generated JPG/WebP thumbnail file(s).',
            ['count' => (string) $thumbnailCount],
        ),
        'smart',
        $inspectorEnabled ? 'source-thumbnails' : '',
    );
    view_render_admin_storage_summary_card(
        t('admin.storage.display_masters', 'Display masters'),
        format_bytes($displayMasterBytes),
        t(
            'admin.storage.display_masters_hint',
            '{count} generated DNG browser-display master file(s).',
            ['count' => (string) $displayMasterCount],
        ),
        'report',
        $inspectorEnabled ? 'source-masters' : '',
    );
    view_render_admin_storage_summary_card(
        t('admin.storage.total_with_generated', 'All picture storage'),
        format_bytes($totalPictureBytes),
        t(
            'admin.storage.total_with_generated_hint',
            'Source photos plus generated picture derivatives. Generated media is {percent}% of source size.',
            ['percent' => number_format($generatedPercent, 1)],
        ),
        'overview',
        $inspectorEnabled ? 'source-all-pictures' : '',
    );
    view_render_admin_storage_summary_card(
        t('admin.storage.pdf_originals', 'PDF originals'),
        format_bytes($pdfBytes),
        t(
            'admin.storage.pdf_originals_hint',
            '{count} gallery document(s), including SimBrief PDFs.',
            ['count' => (string) $pdfCount],
        ),
        'report',
        $inspectorEnabled ? 'source-pdf' : '',
    );
    view_render_admin_storage_summary_card(
        t('admin.storage.music_originals', 'Music originals'),
        format_bytes($musicBytes),
        t(
            'admin.storage.music_originals_hint',
            '{count} stored audio file(s), including hidden and locked tracks.',
            ['count' => (string) $musicCount],
        ),
        'galleries',
        $inspectorEnabled ? 'source-music' : '',
    );
    view_render_admin_storage_summary_card(
        t('admin.storage.total_media', 'All media storage'),
        format_bytes($totalMediaBytes),
        t(
            'admin.storage.total_media_hint',
            'Pictures and their derivatives plus PDF and music originals.',
        ),
        'overview',
        $inspectorEnabled ? 'source-all-media' : '',
    );
    echo '</div>';

    echo '<div class="admin-storage-facts">';
    echo
        '<span' . view_admin_storage_inspector_attributes(
                $inspectorEnabled ? 'source-images' : '',
                t('admin.storage.image_count', 'Indexed images'),
            ) . '><strong>'
            . e(t('admin.storage.image_count', 'Indexed images'))
            . '</strong> '
            . e(number_format($imageCount))
            . '</span>';
    echo
        '<span' . view_admin_storage_inspector_attributes(
                $inspectorEnabled ? 'source-thumbnails' : '',
                t('admin.storage.generated_thumbnail_count', 'Generated thumbnails'),
            ) . '><strong>'
            . e(t(
                'admin.storage.generated_thumbnail_count',
                'Generated thumbnails',
            ))
            . '</strong> '
            . e(number_format($thumbnailCount))
            . '</span>';
    echo
        '<span' . view_admin_storage_inspector_attributes(
                $inspectorEnabled ? 'source-masters' : '',
                t('admin.storage.display_master_count', 'Display masters'),
            ) . '><strong>'
            . e(t('admin.storage.display_master_count', 'Display masters'))
            . '</strong> '
            . e(number_format($displayMasterCount))
            . '</span>';
    echo
        '<span' . view_admin_storage_inspector_attributes(
                $inspectorEnabled ? 'source-images' : '',
                t('admin.storage.average_source_size', 'Average source size'),
            ) . '><strong>'
            . e(t('admin.storage.average_source_size', 'Average source size'))
            . '</strong> '
            . e(format_bytes($averageOriginalBytes))
            . '</span>';
    echo
        '<span' . view_admin_storage_inspector_attributes(
                $inspectorEnabled ? 'source-largest' : '',
                t('admin.storage.largest_source', 'Largest source'),
            ) . '><strong>'
            . e(t('admin.storage.largest_source', 'Largest source'))
            . '</strong> '
            . e(format_bytes($largestOriginalBytes))
            . (
                $largestOriginalName !== ''
                    ? ' <em>' . e($largestOriginalName) . '</em>'
                    : ''
            )
            . '</span>';
    if ($unknownSourceSizeCount > 0) {
        echo
            '<span' . view_admin_storage_inspector_attributes(
                $inspectorEnabled ? 'source-bucket' : '',
                t('admin.storage.unknown_source_sizes', 'Unknown source sizes'), '', 'unknown',
            ) . '><strong>'
                . e(t(
                    'admin.storage.unknown_source_sizes',
                    'Unknown source sizes',
                ))
                . '</strong> '
                . (int) $unknownSourceSizeCount
                . '</span>';
    }
    if ($scanErrors > 0) {
        echo
            '<span><strong>'
                . e(t('admin.storage.scan_warnings', 'Scan warnings'))
                . '</strong> '
                . (int) $scanErrors
                . '</span>';
    }
    if ($attachmentErrors > 0) {
        echo
            '<span class="ui-chip-badge" data-ui-state="caution" role="status" title="'
                . e(t(
                    'admin.storage.attachment_warnings_hint',
                    'Some originals or indexes could not be read.'
                        . ' Totals include only measured files.',
                ))
                . '"><strong>'
                . e(t(
                    'admin.storage.attachment_warnings',
                    'Partial attachment accounting',
                ))
                . '</strong> '
                . $attachmentErrors
                . '</span>';
    }
    if ($generatedAt > 0) {
        echo
            '<span><strong>'
                . e(t('admin.storage.calculated', 'Calculated'))
                . '</strong> '
                . e(date('Y-m-d H:i', $generatedAt))
                . '</span>';
    }
    if (!empty($statistics['cache_stale'])) {
        echo
            '<span class="admin-storage-stale ui-chip-badge" data-ui-state="caution"><strong>'
                . e(t('admin.storage.stale_badge', 'Stale'))
                . '</strong> '
                . e(t('admin.storage.stale_hint', 'Update recommended'))
                . '</span>';
    }
    echo '</div>';

    echo
        '<div class="admin-storage-chart-columns"><div class="admin-storage-chart-column">';
    view_render_admin_storage_bar_chart(
        t('admin.storage.file_types_title', 'Source file types'),
        t(
            'admin.storage.file_types_hint',
            'Grouped by file extension and weighted by source bytes.',
        ),
        view_admin_storage_array($statistics, 'type_rows'),
        t('admin.storage.empty_file_types', 'No indexed images yet.'),
        $inspectorEnabled ? 'source-types' : '', 'source-type', 'extension',
    );
    view_render_admin_storage_bar_chart(
        t('admin.storage.largest_galleries_title', 'Largest galleries'),
        t(
            'admin.storage.largest_galleries_hint',
            'Top galleries by indexed source-photo bytes.',
        ),
        view_admin_storage_array($statistics, 'largest_gallery_rows'),
        t(
            'admin.storage.empty_largest_galleries',
            'No galleries with indexed images yet.',
        ),
        $inspectorEnabled ? 'source-galleries' : '', 'source-gallery', 'gallery_id',
    );
    echo '</div><div class="admin-storage-chart-column">';
    view_render_admin_storage_bar_chart(
        t('admin.storage.size_buckets_title', 'Source file sizes'),
        t(
            'admin.storage.size_buckets_hint',
            'Grouped by original file-size range and weighted by source bytes.',
        ),
        view_admin_storage_array($statistics, 'size_bucket_rows'),
        t(
            'admin.storage.empty_size_buckets',
            'No source-size information yet.',
        ),
        $inspectorEnabled ? 'source-buckets' : '', 'source-bucket', 'bucket_key',
    );
    view_render_admin_storage_bar_chart(
        t('admin.storage.generated_types_title', 'Generated media types'),
        t(
            'admin.storage.generated_types_hint',
            'Generated thumbnail and display-master files found on disk.',
        ),
        view_admin_storage_array($statistics, 'generated_type_rows'),
        t(
            'admin.storage.empty_generated_types',
            'No generated picture derivatives were found.',
        ),
        $inspectorEnabled ? 'source-generated' : '', 'source-thumbnails', 'format',
    );
    echo '</div></div>';
    echo '</section>';
}

/**
 * Prepare unobtrusive inspector attributes for an existing overview element.
 *
 * @param string $context Admitted inspector context, or empty for a passive element.
 * @param string $label Localized heading and accessible name.
 * @param string $table Optional exact database table name.
 * @param string $target Optional scoped context target.
 * @return string Escaped attributes including their leading space.
 */
function view_admin_storage_inspector_attributes(
    string $context,
    string $label,
    string $table = '',
    string $target = '',
): string {
    if ($context === '') {
        return '';
    }
    return ' data-storage-inspector-context="' . e($context)
        . '" data-storage-inspector-title="' . e($label)
        . '" aria-label="' . e($label)
        . '" aria-haspopup="dialog" role="button" tabindex="0"'
        . ($table !== '' ? ' data-storage-inspector-table="' . e($table) . '"' : '')
        . ($target !== '' ? ' data-storage-inspector-target="' . e($target) . '"' : '');
}

/**
 * Render one compact storage summary card.
 *
 * @param string $label Label value.
 * @param string $value Value to process.
 * @param string $hint Hint value.
 * @param string $icon Optional icon identifier supported by the Admin SVG helper.
 * @param string $context Optional inspector context for this summary.
 * @return void Outputs one labeled storage summary card.
 */
function view_render_admin_storage_summary_card(
    string $label,
    string $value,
    string $hint,
    string $icon = '',
    string $context = '',
): void {
    echo
        '<article class="admin-storage-summary-card ui-surface ui-surface--flat"'
            . ($context === '' ? '' : ' data-storage-inspector-context="' . e($context)
                . '" data-storage-inspector-title="' . e($label)
                . '" aria-label="' . e($label . ': ' . $value)
                . '" aria-haspopup="dialog" role="button" tabindex="0"')
            . '><span class="admin-storage-summary-label">'
            . ($icon !== '' ? view_admin_menu_icon($icon) : '')
            . e($label)
            . '</span><strong>'
            . e($value)
            . '</strong><small>'
            . e($hint)
            . '</small></article>';
}

/**
 * Render a CSS-based horizontal bar chart.
 *
 * @param string $title Title value.
 * @param string $hint Hint value.
 * @param array<int, array{label?: string, label_key?: string, count?: int|string, bytes?: int|string, percent?: float|int|string, folder_path?: string, ...}> $rows Prepared storage chart rows, including localized labels and proportions.
 * @param string $emptyText Message displayed when no positive count or byte totals exist.
 * @param string $context Optional group-list context.
 * @param string $rowContext Inspector context used by each eligible row.
 * @param string $targetField Field holding the row's scope key.
 * @return void Outputs the storage chart markup.
 */
function view_render_admin_storage_bar_chart(
    string $title,
    string $hint,
    array $rows,
    string $emptyText,
    string $context = '',
    string $rowContext = '',
    string $targetField = '',
): void {
    echo
        '<article class="admin-storage-chart-card ui-surface ui-surface--subtle"><div class="admin-storage-chart-heading"><strong'
            . view_admin_storage_inspector_attributes($context, $title) . '>'
            . e($title)
            . '</strong><small>'
            . e($hint)
            . '</small></div>';
    $rows = array_values(array_filter(
        $rows,
        static fn(array $row): bool => (
            (int) ($row['count'] ?? 0) > 0 || (int) ($row['bytes'] ?? 0) > 0
        ),
    ));
    if ($rows === []) {
        echo '<p class="muted">' . e($emptyText) . '</p></article>';
        return;
    }

    echo '<div class="admin-storage-bar-list">';
    foreach ($rows as $row) {
        $label = view_admin_storage_row_label($row);
        $bytes = max(0, (int) ($row['bytes'] ?? 0));
        $count = max(0, (int) ($row['count'] ?? 0));
        $percent = min(100.0, max(0.0, (float) ($row['percent'] ?? 0.0)));
        $path = trim((string) ($row['folder_path'] ?? ''));
        $details = t(
            'admin.storage.chart_row_details',
            '{size}, {count} file(s)',
            [
                'size' => format_bytes($bytes),
                'count' => (string) $count,
            ],
        );
        if ($path !== '') {
            $details .= ' · ' . $path;
        }
        $target = (string) ($row[$targetField] ?? '');
        $action = ($row['kind'] ?? '') === 'display_master' ? 'source-masters' : $rowContext;
        echo '<div class="admin-storage-bar-row"'
            . view_admin_storage_inspector_attributes($context !== '' ? $action : '', $label, '', $target)
            . '>';
        echo
            '<div class="admin-storage-bar-meta"><span>'
                . e($label)
                . '</span><small>'
                . e($details)
                . '</small></div>';
        echo
            '<div class="admin-storage-bar-track" role="meter" aria-label="'
                . e($title . ': ' . $label)
                . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'
                . e(number_format($percent, 1, '.', ''))
                . '"><span class="admin-storage-bar-fill" aria-hidden="true" style="--admin-storage-bar: '
                . e(number_format($percent, 1, '.', ''))
                . '%"></span></div>';
        echo '</div>';
    }
    echo '</div></article>';
}

/**
 * Render one optional explanation disclosure for a group of storage charts.
 *
 * @param array<int, array{0: string, 1: string}> $items Chart titles and concise explanations.
 * @return void
 */
function view_render_admin_storage_chart_help(array $items): void
{
    echo
        '<details class="admin-storage-help ui-help"><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.storage.chart_help_label', 'Chart explanations'))
            . '">?</summary><div class="ui-help__panel"><ul>';
    foreach ($items as $item) {
        echo
            '<li><strong>'
                . e((string) ($item[0] ?? ''))
                . ':</strong> '
                . e((string) ($item[1] ?? ''))
                . '</li>';
    }
    echo '</ul></div></details>';
}

/**
 * Return a translated label for one chart row.
 *
 * @param array{key:string,label:string,count:int,bytes:int,percent?:float,extension?:string,mime_type?:string,bucket_key?:string,label_key?:string,gallery_id?:int,folder_path?:string,kind?:string,format?:string} $row Storage chart row with fallback label fields.
 * @return string Text result for the caller.
 */
function view_admin_storage_row_label(array $row): string
{
    $fallback = trim((string) ($row['label'] ?? ''));
    $labelKey = trim((string) ($row['label_key'] ?? ''));
    if ($labelKey !== '') {
        return t($labelKey, $fallback !== '' ? $fallback : $labelKey);
    }
    return $fallback !== ''
        ? $fallback
        : t('admin.storage.unknown_label', 'Unknown');
}

/**
 * Return a safe integer from a storage statistics array.
 *
 * @param array<string,mixed> $statistics Statistics snapshot keyed by metric or chart name.
 * @param string $key Lookup key.
 * @param int $fallback Fallback value.
 * @return int Integer result for the caller.
 */
function view_admin_storage_int(
    array $statistics,
    string $key,
    int $fallback = 0,
): int {
    return (int) ($statistics[$key] ?? $fallback);
}

/**
 * Return a safe array from a storage statistics array.
 *
 * @param array<string,mixed> $statistics Storage snapshot keyed by its metric and chart-row names.
 * @param string $key Lookup key.
 * @return list<array{key:string,label:string,count:int,bytes:int,percent?:float,extension?:string,mime_type?:string,bucket_key?:string,label_key?:string,gallery_id?:int,folder_path?:string,kind?:string,format?:string}> Selected chart rows, or an empty list when the field is absent or not a list.
 */
function view_admin_storage_array(array $statistics, string $key): array
{
    return is_array($statistics[$key] ?? null) ? $statistics[$key] : [];
}
