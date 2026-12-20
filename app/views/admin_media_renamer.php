<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_media_renamer.php
 * Module Type: View
 *
 * Purpose:
 *   Renders the Admin Media Renamer page, gallery panel, forms, plan tables,
 *   and execution details from controller-prepared presentation state.
 *
 * Responsibilities:
 *   - Render the site-wide Media Renamer workspace
 *   - Render the reusable gallery-level Media Renamer panel
 *   - Render dry-run plan and execution-detail tables
 *   - Consume prepared URLs, CSRF fragments, and normalized display state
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
 *   - Translation and escaping are presentation helpers.
 *   - Request parsing, rename planning/execution, feature policy, diagnostics,
 *     URL generation, CSRF generation, and persistence remain outside the view.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Services\t;

/**
 * Render the complete site-wide Media Renamer page.
 *
 * @param array{page_title?:string,admin_url?:string,workspace_html?:string} $viewModel Controller-prepared page state.
 * @return void Writes escaped presentation markup.
 */
function view_render_admin_media_renamer_page(array $viewModel): void
{
    render_header((string) ($viewModel['page_title'] ?? ''));
    echo '<section class="admin-dashboard-hero admin-media-renamer-hero ui-surface ui-surface--flat">';
    echo
        '<div><p class="admin-kicker">'
            . e(t('admin.media_renamer.kicker', 'Maintenance'))
            . '</p><h1>'
            . e(t('admin.media_renamer.heading', 'Context-aware file renamer'))
            . '</h1><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.intro',
                'Preview and physically rename image files from gallery context and photo order. Database rows, generated derivatives, public paths, and stale download ZIP archives are updated after execution.',
            ))
            . '</div></details></div>';
    echo
        '<nav class="admin-hero-actions"><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['admin_url'] ?? ''))
            . '" aria-label="'
            . e(t('admin.media_renamer.back_to_admin', 'Back to admin'))
            . '" title="'
            . e(t('admin.media_renamer.back_to_admin', 'Back to admin'))
            . '"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 5-7 7 7 7M5 12h15"/></svg></a></nav>';
    echo '</section>';
    echo (string) ($viewModel['workspace_html'] ?? '');
    render_footer();
}

/**
 * Render the site-wide Media Renamer workspace.
 *
 * @param array{log_url?:string,detail_url?:string,csrf_html?:string,notice?:string,scope_form_html?:string,has_plans?:bool,plan_table_html?:string,execution_details_html?:string,apply_form_html?:string} $viewModel Controller-prepared workspace state.
 * @return void Writes escaped presentation markup.
 */
function view_render_admin_media_renamer_site_workspace(array $viewModel): void
{
    echo
        '<div class="admin-media-renamer-workspace" data-admin-media-renamer-workspace="site" data-media-renamer-log-url="'
            . e((string) ($viewModel['log_url'] ?? ''))
            . '">';
    echo '<form hidden method="post" data-media-renamer-reader action="'
        . e((string) ($viewModel['detail_url'] ?? '')) . '">'
        . (string) ($viewModel['csrf_html'] ?? '') . '</form>';
    echo
        '<div class="ui-progress ui-surface ui-surface--subtle admin-media-renamer-progress" data-ui-state="ready" data-admin-media-renamer-progress hidden><progress class="ui-progress__bar" max="100" aria-label="'
            . e(t('admin.media_renamer.page_title', 'Media renamer'))
            . '" data-admin-media-renamer-progress-bar></progress><p class="ui-progress__label" role="status" data-admin-media-renamer-progress-text></p></div>';
    $notice = (string) ($viewModel['notice'] ?? '');
    if ($notice !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">' . e($notice) . '</div>';
    }
    echo (string) ($viewModel['scope_form_html'] ?? '');
    echo (string) ($viewModel['execution_details_html'] ?? '');

    if (!empty($viewModel['has_plans'])) {
        echo '<section class="admin-media-renamer-preview ui-surface ui-surface--translucent">';
        echo
            '<div class="admin-tab-intro"><div><p class="admin-kicker">'
                . e(t('admin.media_renamer.preview_kicker', 'Dry run'))
                . '</p><h2>'
                . e(t(
                    'admin.media_renamer.preview_title',
                    'Generated rename plan',
                ))
                . '</h2></div><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
                . e(t('admin.media_renamer.help', 'Help'))
                . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
                . e(t(
                    'admin.media_renamer.preview_help',
                    'Analysis uses database records only. Expand a gallery to inspect filenames; physical file safety is checked during renaming.',
                ))
                . '</div></details></div>';
        echo '<div data-media-renamer-proposals>'
            . (string) ($viewModel['plan_table_html'] ?? '') . '</div>';
        echo (string) ($viewModel['apply_form_html'] ?? '');
        echo '</section>';
    }
    echo '</div>';
}

/**
 * Render the gallery-level Media Renamer panel.
 *
 * @param array{log_url?:string, notice?:string, pattern_form_html?:string,
 *     error?:string, plan_table_html?:string, execution_details_html?:string,
 *     rename_count?:int, rename_image_ids?:list<int>, apply_url?:string,
 *     csrf_html?:string, detail_url?:string, gallery_id?:int, pattern?:string} $viewModel Prepared
 *     panel fragments and gallery identity; candidate IDs are fetched only on apply.
 * @return void Render the gallery-level Media Renamer panel.
 */
function view_render_admin_media_renamer_gallery_panel(array $viewModel): void
{
    echo
        '<div class="admin-media-renamer-workspace" data-admin-media-renamer-workspace="gallery" data-media-renamer-log-url="'
            . e((string) ($viewModel['log_url'] ?? ''))
            . '">';
    echo '<form hidden method="post" data-media-renamer-reader action="'
        . e((string) ($viewModel['detail_url'] ?? '')) . '">'
        . (string) ($viewModel['csrf_html'] ?? '') . '</form>';
    $notice = (string) ($viewModel['notice'] ?? '');
    if ($notice !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">' . e($notice) . '</div>';
    }
    echo
        '<div class="admin-media-renamer-heading"><p class="admin-kicker">'
            . e(t('admin.media_renamer.gallery_kicker', 'File maintenance'))
            . '</p><h2>'
            . e(t(
                'admin.media_renamer.gallery_title',
                'Rename files in this gallery',
            ))
            . '</h2><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t(
                'admin.media_renamer.gallery_title',
                'Rename files in this gallery',
            ))
            . '" title="'
            . e(t(
                'admin.media_renamer.gallery_title',
                'Rename files in this gallery',
            ))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.gallery_help',
                'Generated names use this gallery folder context and the current image order. This physically renames files on disk.',
            ))
            . '</div></details></div>';
    echo (string) ($viewModel['pattern_form_html'] ?? '');

    $error = (string) ($viewModel['error'] ?? '');
    if ($error !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert">' . e($error) . '</div></div>';
        return;
    }

    echo '<div data-media-renamer-proposals>'
        . (string) ($viewModel['plan_table_html'] ?? '') . '</div>';
    echo (string) ($viewModel['execution_details_html'] ?? '');

    $renameCount = max(0, (int) ($viewModel['rename_count'] ?? 0));
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['apply_url'] ?? ''))
            . '" class="admin-inline-form" data-admin-media-renamer-form'
            . ' data-media-renamer-apply="gallery"'
            . ' data-media-renamer-lazy-candidates="1"'
            . ' data-media-renamer-apply-total="' . $renameCount . '"'
            . ' data-media-renamer-target="#admin-edit-renamer">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo '<input type="hidden" name="action" value="rename_files">';
    echo '<input type="hidden" name="gallery_ids[]" value="'
        . (int) ($viewModel['gallery_id'] ?? 0) . '">';
    foreach ($viewModel['rename_image_ids'] ?? [] as $imageId) {
        echo '<input type="hidden" name="rename_candidate_image_ids[]" value="'
            . (int) $imageId . '">';
    }
    echo
        '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '">';
    echo '<input type="hidden" name="return_tab" value="admin-edit-renamer">';
    echo
        '<input type="hidden" name="renamer_pattern" value="'
            . e((string) ($viewModel['pattern'] ?? ''))
            . '">';
    echo
        '<label class="checkbox-label admin-media-renamer-confirm">'
            . '<input type="checkbox" name="confirm_media_rename"'
            . ' value="1" required'
            . ($renameCount > 0 ? '' : ' disabled')
            . '> '
            . e(t(
                'admin.media_renamer.reviewed_checkbox',
                'I want to rename files on disk using the selected naming pattern.',
            ))
            . '</label>';
    echo
        '<button type="submit" name="action" value="rename_files" class="ui-button ui-button--danger"'
            . ($renameCount > 0 ? '' : ' disabled')
            . '>'
            . e(t(
                'admin.media_renamer.apply_gallery_button',
                'Apply rename to this gallery',
            ))
            . '</button>';
    if ($renameCount <= 0) {
        echo
            '<span class="muted">'
                . e(t(
                    'admin.media_renamer.nothing_to_rename',
                    'No files currently need renaming.',
                ))
                . '</span>';
    }
    echo
        '</form><div class="ui-progress ui-surface ui-surface--subtle admin-media-renamer-progress" data-ui-state="ready" data-admin-media-renamer-progress hidden><progress class="ui-progress__bar" max="100" aria-label="'
            . e(t('admin.media_renamer.page_title', 'Media renamer'))
            . '" data-admin-media-renamer-progress-bar></progress><p class="ui-progress__label" role="status" data-admin-media-renamer-progress-text></p></div>';
    echo '</div>';
}

/**
 * Render the gallery-level GET pattern preview form.
 *
 * @param array<string,mixed> $viewModel Controller-prepared pattern-form state.
 * @return void Render the gallery-level GET pattern preview form.
 */
function view_render_admin_media_renamer_pattern_preview_form(array $viewModel): void
{
    echo
        '<form method="get" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" class="admin-edit-card is-wide admin-media-renamer-pattern-form ui-surface ui-surface--translucent" data-admin-media-renamer-form data-media-renamer-target="#admin-edit-renamer">';
    echo '<input type="hidden" name="page" value="admin_edit_gallery">';
    echo
        '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '">';
    echo '<input type="hidden" name="tab" value="admin-edit-renamer">';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.media_renamer.pattern_label', 'Filename pattern'))
            . '</span><input class="ui-field__control" type="text" name="renamer_pattern" value="'
            . e((string) ($viewModel['pattern'] ?? ''))
            . '" placeholder="'
            . e((string) ($viewModel['default_pattern'] ?? ''))
            . '"></label>';
    echo
        '<details class="ui-help admin-media-renamer-pattern-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.pattern_label', 'Filename pattern'))
            . '" title="'
            . e(t('admin.media_renamer.pattern_label', 'Filename pattern'))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.pattern_help',
                'Wildcards: {wildcards}',
                ['wildcards' => (string) ($viewModel['pattern_help'] ?? '')],
            ))
            . '</div></details>';
    echo
        '<button type="submit" class="ui-button ui-button--secondary">'
            . e(t(
                'admin.media_renamer.update_preview_button',
                'Update preview',
            ))
            . '</button>';
    echo '</form>';
}

/**
 * Render the site-wide gallery selection form.
 *
 * @param array{gallery_rows?:list<array{id:int,title:string,selector_label:string,edit_url:string,folder_path:string,direct_image_count:int,rename_candidate_count?:int}>,selected_scope?:string,selected_gallery_ids?:list<int>,selected_single_gallery_id?:int,rename_availability_checked?:bool,pending_total?:int,action_url?:string,csrf_html?:string,hide_empty_galleries?:bool,hide_done_galleries?:bool,availability_payload?:string,pattern?:string,default_pattern?:string,pattern_help?:string} $viewModel Controller-prepared scope state.
 * @return void Writes escaped presentation markup.
 */
function view_render_admin_media_renamer_scope_form(array $viewModel): void
{
    $galleryRows = (array) ($viewModel['gallery_rows'] ?? []);
    $selectedScope = (string) ($viewModel['selected_scope'] ?? 'selected');
    $selectedMap = array_fill_keys(
        array_map('intval', (array) ($viewModel['selected_gallery_ids'] ?? [])),
        true,
    );
    $selectedSingleGalleryId = (int) (
        $viewModel['selected_single_gallery_id'] ?? 0
    );
    $renameAvailabilityChecked =
        !empty($viewModel['rename_availability_checked']);
    $pendingTotal = max(0, (int) ($viewModel['pending_total'] ?? 0));

    echo '<section class="admin-media-renamer-scope ui-surface ui-surface--translucent">';
    echo
        '<div class="admin-tab-intro"><div><h2>'
            . e(t('admin.media_renamer.scope_title', 'Choose galleries'))
            . '</h2></div><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.scope_help',
                'Start with a dry-run preview. Applying a rename requires a second confirmation.',
            ))
            . '</div></details></div>';
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" data-admin-media-renamer-form data-media-renamer-target="[data-admin-media-renamer-workspace=site]">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo '<div class="admin-media-renamer-scope-grid">';
    echo
        '<fieldset class="admin-edit-card admin-media-renamer-scope-card ui-surface ui-surface--flat"><legend>'
            . e(t('admin.media_renamer.scope_mode_legend', 'Rename scope'))
            . '</legend>';
    echo
        '<div class="ui-tabs ui-tabs--segments ui-tabs__list admin-media-renamer-scope-buttons" role="radiogroup" aria-label="'
            . e(t('admin.media_renamer.scope_mode_legend', 'Rename scope'))
            . '">';
    echo
        '<div class="admin-media-renamer-scope-option"><label><input class="ui-tabs__radio" type="radio" name="renamer_scope" data-renamer-scope-choice value="all"'
            . ($selectedScope === 'all' ? ' checked' : '')
            . '><span class="ui-tabs__item admin-media-renamer-scope-button"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg><strong>'
            . e(t('admin.media_renamer.scope_all', 'All galleries'))
            . '</strong></span></label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.scope_all_help',
                'Preview every gallery currently visible in this selector.',
            ))
            . '</div></details></div>';
    echo
        '<div class="admin-media-renamer-scope-option"><label><input class="ui-tabs__radio" type="radio" name="renamer_scope" data-renamer-scope-choice value="single"'
            . ($selectedScope === 'single' ? ' checked' : '')
            . '><span class="ui-tabs__item admin-media-renamer-scope-button"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="4" y="5" width="16" height="14" rx="2"/><path d="m7 15 3-3 3 3 3-4 3 4"/></svg><strong>'
            . e(t('admin.media_renamer.scope_single', 'Single gallery'))
            . '</strong></span></label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.scope_single_help',
                'Choose exactly one gallery from the dropdown.',
            ))
            . '</div></details></div>';
    echo
        '<div class="admin-media-renamer-scope-option"><label><input class="ui-tabs__radio" type="radio" name="renamer_scope" data-renamer-scope-choice value="selected"'
            . ($selectedScope === 'selected' ? ' checked' : '')
            . '><span class="ui-tabs__item admin-media-renamer-scope-button"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m3 6 2 2 4-4M12 6h9M3 12l2 2 4-4M12 12h9M3 18l2 2 4-4M12 18h9"/></svg><strong>'
            . e(t('admin.media_renamer.scope_selected', 'Checked galleries'))
            . '</strong></span></label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.scope_selected_help',
                'Use the checkboxes in the gallery list below.',
            ))
            . '</div></details></div>';
    echo '</div></fieldset>';

    echo '<div class="admin-edit-card admin-media-renamer-options-card ui-surface ui-surface--subtle">';
    echo
        '<label class="admin-media-renamer-single ui-field"><span class="ui-field__label">'
            . e(t('admin.media_renamer.single_gallery', 'Single gallery'))
            . '</span><select name="single_gallery_id" class="ui-field__control"><option value="0">'
            . e(t('admin.media_renamer.choose_gallery', 'Choose gallery'))
            . '</option>';
    foreach ($galleryRows as $gallery) {
        $id = (int) ($gallery['id'] ?? 0);
        echo
            '<option value="'
                . $id
                . '"'
                . ($selectedSingleGalleryId === $id ? ' selected' : '')
                . '>'
                . e((string) ($gallery['selector_label'] ?? '#' . $id))
                . '</option>';
    }
    echo '</select></label>';
    echo
        '<label class="checkbox-label admin-media-renamer-hide-empty"><input class="ui-switch" type="checkbox" role="switch" name="hide_empty_galleries" value="1"'
            . (!empty($viewModel['hide_empty_galleries']) ? ' checked' : '')
            . '> <span><strong>'
            . e(t(
                'admin.media_renamer.hide_empty_galleries',
                'Hide galleries with 0 pictures',
            ))
            . '</strong></span></label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.hide_empty_galleries_help',
                'Useful for parent folders that only contain subgalleries. When enabled, All galleries also skips them.',
            ))
            . '</div></details>';
    echo
        '<label class="checkbox-label admin-media-renamer-hide-done"><input class="ui-switch" type="checkbox" role="switch" name="hide_done_galleries" value="1"'
            . (!empty($viewModel['hide_done_galleries']) ? ' checked' : '')
            . '> <span><strong>'
            . e(t(
                'admin.media_renamer.hide_done_galleries',
                'Hide galleries with 0 pictures to rename',
            ))
            . '</strong></span></label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.hide_done_galleries_help',
                'Uses the latest availability check. Already-renamed galleries stay visible until you run Check availability.',
            ))
            . '</div></details>';
    echo
        '<input type="hidden" name="rename_availability_checked" value="'
            . ($renameAvailabilityChecked ? '1' : '0')
            . '">';
    echo
        '<input type="hidden" name="rename_availability_payload" value="'
            . e((string) ($viewModel['availability_payload'] ?? ''))
            . '">';
    $checkAvailabilityLabel = t(
        'admin.media_renamer.check_availability_button',
        'Check availability',
    );
    echo
        '<button type="submit" class="ui-button ui-button--secondary" name="renamer_action" value="check_availability" data-media-renamer-availability-button data-original-label="'
            . e($checkAvailabilityLabel)
            . '">'
            . e($checkAvailabilityLabel)
            . '</button>';
    if ($renameAvailabilityChecked) {
        echo
            '<span class="ui-feedback" data-ui-state="info">'
                . e(t(
                    'admin.media_renamer.availability_summary',
                    '{count} files still need renaming in the shown galleries.',
                    ['count' => (string) $pendingTotal],
                ))
                . '</span>';
    }
    echo '</div>';
    echo
        '<div class="admin-edit-card admin-media-renamer-pattern-card ui-surface ui-surface--subtle"><label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.media_renamer.pattern_label', 'Filename pattern'))
            . '</span><input class="ui-field__control" type="text" name="renamer_pattern" value="'
            . e((string) ($viewModel['pattern'] ?? ''))
            . '" placeholder="'
            . e((string) ($viewModel['default_pattern'] ?? ''))
            . '"></label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.pattern_help',
                'Wildcards: {wildcards}',
                ['wildcards' => (string) ($viewModel['pattern_help'] ?? '')],
            ))
            . '</div></details></div></div>';

    echo
        '<div class="admin-media-renamer-gallery-list-header"><strong>'
            . e(t('admin.media_renamer.gallery_list_title', 'Gallery list'))
            . '</strong><span class="muted">'
            . e(t(
                'admin.media_renamer.gallery_list_count',
                '{count} galleries shown',
                ['count' => (string) count($galleryRows)],
            ))
            . '</span></div>';
    echo
        '<label class="admin-media-renamer-search ui-field"><span class="ui-field__label">'
            . e(t('admin.media_renamer.find_gallery', 'Find gallery'))
            . '</span><input class="ui-field__control" type="search" data-media-renamer-search aria-controls="media-renamer-gallery-list" placeholder="'
            . e(t('admin.media_renamer.find_gallery', 'Find gallery'))
            . '"></label><output class="ui-feedback" data-ui-state="info" data-media-renamer-search-status aria-live="polite"></output>';
    echo
        '<ul class="admin-media-renamer-gallery-picker ui-list ui-surface ui-surface--subtle" id="media-renamer-gallery-list" tabindex="0">';
    foreach ($galleryRows as $gallery) {
        $id = (int) ($gallery['id'] ?? 0);
        $title = (string) ($gallery['title'] ?? '#' . $id);
        echo
            '<li class="admin-media-renamer-gallery-choice ui-list__group"><label><input type="checkbox" name="gallery_ids[]" value="'
                . $id
                . '"'
                . (isset($selectedMap[$id]) ? ' checked' : '')
                . '><span><strong>'
                . e($title)
                . '</strong><small title="'
                . e((string) ($gallery['folder_path'] ?? ''))
                . '">'
                . e((string) ($gallery['folder_path'] ?? ''))
                . '</small></span></label>';
        echo
            '<span class="admin-media-renamer-gallery-count" title="'
                . e(t('admin.media_renamer.images', 'Images'))
                . '">'
                . '<span class="subgallery-stack-icon" aria-hidden="true"><span></span><span></span><span></span></span>'
                . (int) ($gallery['direct_image_count'] ?? 0)
                . '</span>';
        echo
            '<span class="admin-media-renamer-gallery-count" title="'
                . e(t('admin.media_renamer.to_rename', 'To rename'))
                . '">'
                . '<span aria-hidden="true">→ </span>'
                . (
                    $renameAvailabilityChecked
                        ? '<span class="admin-media-renamer-status is-checked" role="img" aria-label="'
                        . e(t('admin.media_renamer.checked', 'Checked'))
                        . '" title="'
                        . e(t('admin.media_renamer.checked', 'Checked'))
                        . '">✓</span> '
                        . (int) ($gallery['rename_candidate_count'] ?? 0)
                        : '<span class="admin-media-renamer-status" role="img" aria-label="'
                        . e(t('admin.media_renamer.not_checked', 'Not checked'))
                        . '" title="'
                        . e(t('admin.media_renamer.not_checked', 'Not checked'))
                        . '">○</span>'
                )
                . '</span>';
        echo
            '<a class="ui-button ui-button--quiet ui-button--icon" href="'
                . e((string) ($gallery['edit_url'] ?? ''))
                . '" aria-label="'
                . e(
                    $title . ' — '
                        . t('admin.media_renamer.open_gallery', 'Open gallery'),
                )
                . '" title="'
                . e(t('admin.media_renamer.open_gallery', 'Open gallery'))
                . '"><span aria-hidden="true">↗</span></a></li>';
    }
    echo '</ul>';
    echo
        '<div class="admin-edit-gallery-savebar"><button class="ui-button" type="submit" name="renamer_action" value="preview">'
            . e(t('admin.media_renamer.preview_button', 'Preview rename plan'))
            . '</button><span class="muted">'
            . e(t(
                'admin.media_renamer.preview_button_help',
                'No file or database changes are made during preview.',
            ))
            . '</span></div>';
    echo
        '<button type="submit" name="renamer_action" value="filter" data-media-renamer-filter-refresh hidden></button>';
    echo '</form></section>';
}

/**
 * Render the site-wide apply confirmation form.
 *
 * @param array{rename_count?:int,candidate_image_ids?:list<int>,selected_gallery_ids?:list<int>,action_url?:string,csrf_html?:string,selected_scope?:string,selected_single_gallery_id?:int,pattern?:string,hide_empty_galleries?:bool,hide_done_galleries?:bool,rename_availability_checked?:bool,availability_payload?:string} $viewModel Controller-prepared apply state with no eager candidate list for current clients.
 * @return void Emits the site-wide apply confirmation form.
 */
function view_render_admin_media_renamer_apply_form(array $viewModel): void
{
    $renameCount = max(0, (int) ($viewModel['rename_count'] ?? 0));
    $candidateImageIds = array_map(
        'intval',
        (array) ($viewModel['candidate_image_ids'] ?? []),
    );
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" class="admin-inline-form" data-admin-media-renamer-form'
            . ' data-media-renamer-target="'
            . '[data-admin-media-renamer-workspace=site]"'
            . ' data-media-renamer-apply-total="'
            . $renameCount
            . '" data-media-renamer-lazy-candidates="1'
            . '">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo '<input type="hidden" name="renamer_action" value="apply">';
    echo
        '<input type="hidden" name="renamer_scope" value="'
            . e((string) ($viewModel['selected_scope'] ?? 'selected'))
            . '">';
    echo
        '<input type="hidden" name="single_gallery_id" value="'
            . (int) ($viewModel['selected_single_gallery_id'] ?? 0)
            . '">';
    echo
        '<input type="hidden" name="renamer_pattern" value="'
            . e((string) ($viewModel['pattern'] ?? ''))
            . '">';
    echo
        '<input type="hidden" name="hide_empty_galleries" value="'
            . (!empty($viewModel['hide_empty_galleries']) ? '1' : '0')
            . '">';
    echo
        '<input type="hidden" name="hide_done_galleries" value="'
            . (!empty($viewModel['hide_done_galleries']) ? '1' : '0')
            . '">';
    echo
        '<input type="hidden" name="rename_availability_checked" value="'
            . (!empty($viewModel['rename_availability_checked']) ? '1' : '0')
            . '">';
    echo
        '<input type="hidden" name="rename_availability_payload" value="'
            . e((string) ($viewModel['availability_payload'] ?? ''))
            . '">';
    foreach ((array) ($viewModel['selected_gallery_ids'] ?? []) as $galleryId) {
        echo
            '<input type="hidden" name="gallery_ids[]" value="'
                . (int) $galleryId
                . '">';
    }
    foreach ($candidateImageIds as $imageId) {
        echo
            '<input type="hidden" name="rename_candidate_image_ids[]" value="'
                . $imageId
                . '">';
    }
    echo
        '<label class="checkbox-label">'
            . '<input type="checkbox" name="confirm_media_rename"'
            . ' value="1" required'
            . ($renameCount > 0 ? '' : ' disabled')
            . '> '
            . e(t(
                'admin.media_renamer.reviewed_checkbox',
                'I want to rename files on disk using the selected naming pattern.',
            ))
            . '</label>';
    $buttonLabel = t(
        'admin.media_renamer.apply_site_button',
        'Apply planned renames',
    );
    echo
        '<button type="submit" class="ui-button ui-button--danger" data-media-renamer-apply-button data-original-label="'
            . e($buttonLabel)
            . '"'
            . ($renameCount > 0 ? '' : ' disabled')
            . '>'
            . e($buttonLabel)
            . '</button>';
    if ($renameCount <= 0) {
        echo
            '<span class="muted">'
                . e(t(
                    'admin.media_renamer.nothing_to_rename',
                    'No files currently need renaming.',
                ))
                . '</span>';
    }
    echo '</form>';
}

/**
 * Render dry-run plan tables grouped by gallery.
 *
 * @param array{aggregate?:array{total?:int,rename?:int,already_matches?:int,warnings?:int,missing?:int,collision?:int,skipped?:int},plans?:list<array{gallery:array{id?:int,title?:string,folder_path?:string},preview_only?:bool,pattern?:string,detail_url?:string,summary?:array{total:int,rename:int,warnings:int,...},items:list<array{status?:string,old_relative_path?:string,new_relative_path?:string,status_label?:string,notes_text?:string}>}>} $viewModel Controller-prepared summary or compatibility plan-table state.
 * @return void Writes escaped presentation markup.
 */
function view_render_admin_media_renamer_plan_table(array $viewModel): void
{
    $aggregate = (array) ($viewModel['aggregate'] ?? []);
    $plans = (array) ($viewModel['plans'] ?? []);
    if (!empty($plans[0]['preview_only'])) {
        echo '<div class="admin-media-renamer-totals">';
        foreach ([
            ['total', 'admin.media_renamer.metric_total', 'Files'],
            ['rename', 'admin.media_renamer.metric_rename', 'Will rename'],
            ['already_matches', 'admin.media_renamer.metric_ok', 'Already ok'],
            ['warnings', 'admin.media_renamer.metric_warnings', 'Warnings'],
        ] as [$key, $label, $fallback]) {
            echo '<span>' . e(t($label, $fallback)) . ' <strong>'
                . (int) ($aggregate[$key] ?? 0) . '</strong></span>';
        }
        echo '</div><div class="admin-media-renamer-plan-groups">';
        foreach ($plans as $plan) {
            $gallery = $plan['gallery'];
            view_render_admin_media_renamer_lazy_gallery([
                'gallery_id' => (int) $gallery['id'], 'title' => (string) ($gallery['title'] ?? ''),
                'path' => (string) ($gallery['folder_path'] ?? ''),
                'total' => (int) $plan['summary']['total'], 'rename' => (int) $plan['summary']['rename'],
                'failed' => (int) $plan['summary']['warnings'], 'mode' => 'preview_details',
                'pattern' => (string) $plan['pattern'], 'detail_url' => (string) $plan['detail_url'],
            ]);
        }
        echo '</div>';
        return;
    }
    echo '<div class="admin-metric-grid admin-media-renamer-summary">';
    echo
        '<div class="admin-metric-card"><span>'
            . e(t('admin.media_renamer.metric_total', 'Files'))
            . '</span><strong>'
            . (int) ($aggregate['total'] ?? 0)
            . '</strong><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.metric_total_help',
                'Direct images in the selected galleries.',
            ))
            . '</div></details></div>';
    echo
        '<div class="admin-metric-card"><span>'
            . e(t('admin.media_renamer.metric_rename', 'Will rename'))
            . '</span><strong>'
            . (int) ($aggregate['rename'] ?? 0)
            . '</strong><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.metric_rename_help',
                'Physical files and database rows to update.',
            ))
            . '</div></details></div>';
    echo
        '<div class="admin-metric-card"><span>'
            . e(t('admin.media_renamer.metric_ok', 'Already ok'))
            . '</span><strong>'
            . (int) ($aggregate['already_matches'] ?? 0)
            . '</strong><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.metric_ok_help',
                'Files already match the generated name.',
            ))
            . '</div></details></div>';
    echo
        '<div class="admin-metric-card"><span>'
            . e(t('admin.media_renamer.metric_warnings', 'Warnings'))
            . '</span><strong>'
            . (int) (
                ($aggregate['warnings'] ?? 0)
                + ($aggregate['missing'] ?? 0)
                + ($aggregate['collision'] ?? 0)
                + ($aggregate['skipped'] ?? 0)
            )
            . '</strong><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.media_renamer.help', 'Help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.media_renamer.metric_warnings_help',
                'Missing files, collisions, suffix adjustments, or skipped rows.',
            ))
            . '</div></details></div>';
    echo '</div>';

    echo '<div class="admin-media-renamer-plan-list">';
    foreach ((array) ($viewModel['plans'] ?? []) as $plan) {
        $gallery = (array) ($plan['gallery'] ?? []);
        $items = (array) ($plan['items'] ?? []);
        $title = (string) (
            $gallery['title'] ?? t(
                'admin.media_renamer.untitled_gallery',
                'Untitled gallery',
            )
        );
        $path = (string) ($gallery['folder_path'] ?? '');
        if (!empty($plan['preview_only'])) {
            view_render_admin_media_renamer_lazy_gallery([
                'gallery_id' => (int) $gallery['id'], 'title' => $title, 'path' => $path,
                'total' => (int) ($plan['summary']['total'] ?? 0),
                'rename' => (int) ($plan['summary']['rename'] ?? 0),
                'failed' => (int) ($plan['summary']['warnings'] ?? 0),
                'mode' => 'preview_details', 'pattern' => (string) ($plan['pattern'] ?? ''),
                'detail_url' => (string) ($plan['detail_url'] ?? ''),
            ]);
            continue;
        }
        if (!$items) {
            echo
                '<div class="admin-media-renamer-empty-plan" title="'
                    . e(
                        $path . ' — '
                            . t(
                                'admin.media_renamer.no_images',
                                'This gallery has no direct image files to rename.',
                            ),
                    )
                    . '"><strong>'
                    . e($title)
                    . '</strong><span>'
                    . e($path)
                    . '</span><small>0 · '
                    . e(t('admin.media_renamer.metric_total', 'Files'))
                    . '</small></div>';
            continue;
        }
        echo
            '<details class="admin-edit-card is-wide admin-media-renamer-plan-card ui-disclosure">';
        echo
            '<summary class="ui-disclosure__summary"><strong>'
                . e($title)
                . '</strong><code title="'
                . e($path)
                . '">'
                . e($path)
                . '</code><span>'
                . count($items)
                . ' · '
                . e(t('admin.media_renamer.metric_total', 'Files'))
                . '</span></summary>';
        echo
            '<div class="admin-log-table-wrap ui-disclosure__body"><table class="admin-log-table admin-media-renamer-plan-table ui-table"><thead><tr><th class="ui-table__heading" scope="col">'
                . e(t('admin.media_renamer.old_name', 'Old filename'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.media_renamer.new_name', 'Suggested filename'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.media_renamer.status', 'Status'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.media_renamer.notes', 'Notes'))
                . '</th></tr></thead><tbody>';
        foreach ($items as $item) {
            echo
                '<tr class="admin-media-renamer-row ui-table__row is-'
                    . e((string) ($item['status'] ?? 'skipped'))
                    . '">';
            echo
                '<th class="ui-table__row-heading" scope="row"><code>'
                    . e((string) ($item['old_relative_path'] ?? ''))
                    . '</code></th>';
            echo
                '<td class="ui-table__cell"><code>'
                    . e((string) ($item['new_relative_path'] ?? ''))
                    . '</code></td>';
            echo '<td class="ui-table__cell">' . e((string) ($item['status_label'] ?? '')) . '</td>';
            $notes = (string) ($item['notes_text'] ?? '');
            echo
                '<td class="ui-table__cell">'
                    . (
                        $notes !== ''
                            ? e($notes)
                            : '<span class="muted">'
                            . e(t('admin.media_renamer.no_notes', 'No notes.'))
                            . '</span>'
                    )
                    . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></details>';
    }
    echo '</div>';
}

/**
 * Render execution details after an apply run.
 *
 * @param array{report_token?:string,report_error?:string,galleries?:list<array{gallery_id:int,gallery:string,total:int,renamed:int,failed:int,detail_url:string,...}>,details?:list<array{gallery:string,old:string,new:string,status?:string,status_label?:string,notes_text?:string,...}>} $viewModel Compact report overview or explicitly supplied compatibility rows.
 * @return void Emits the execution details when present.
 */
function view_render_admin_media_renamer_execution_details(array $viewModel): void
{
    if (!empty($viewModel['report_error'])) {
        echo '<p class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">' . e($viewModel['report_error']) . '</p>';
    }
    $galleries = (array) ($viewModel['galleries'] ?? []);
    if ($galleries !== []) {
        echo '<section data-media-renamer-report class="admin-media-renamer-report"><h3>'
            . e(t('admin.media_renamer.process_title', 'Last run details')) . '</h3>';
        foreach ($galleries as $gallery) {
            view_render_admin_media_renamer_lazy_gallery([
                'gallery_id' => (int) $gallery['gallery_id'],
                'title' => (string) $gallery['gallery'], 'total' => (int) $gallery['total'],
                'rename' => (int) $gallery['renamed'], 'failed' => (int) $gallery['failed'],
                'mode' => 'report_details',
                'report_token' => (string) ($viewModel['report_token'] ?? ''),
                'detail_url' => (string) ($gallery['detail_url'] ?? ''),
            ]);
        }
        echo '</section>';
        return;
    }
    $details = (array) ($viewModel['details'] ?? []);
    if (!$details) {
        return;
    }
    echo
        '<section class="admin-edit-card is-wide admin-media-renamer-process-card ui-surface ui-surface--translucent">';
    echo
        '<h3>'
            . e(t('admin.media_renamer.process_title', 'Last run details'))
            . '</h3>';
    echo
        '<p class="muted">'
            . e(t(
                'admin.media_renamer.process_help',
                'This shows exactly which files were renamed, skipped, already matched, or failed safety checks.',
            ))
            . '</p>';
    echo
        '<div class="admin-log-table-wrap"><table class="admin-log-table admin-media-renamer-process-table ui-table"><thead><tr><th class="ui-table__heading" scope="col">'
            . e(t('admin.media_renamer.gallery', 'Gallery'))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.media_renamer.old_name', 'Old filename'))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.media_renamer.new_name', 'Suggested filename'))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.media_renamer.status', 'Status'))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.media_renamer.notes', 'Notes'))
            . '</th></tr></thead><tbody>';
    foreach ($details as $detail) {
        echo
            '<tr class="admin-media-renamer-row ui-table__row is-'
                . e((string) ($detail['status'] ?? 'skipped'))
                . '">';
        echo '<td class="ui-table__cell">' . e((string) ($detail['gallery'] ?? '')) . '</td>';
        echo '<th class="ui-table__row-heading" scope="row"><code>' . e((string) ($detail['old'] ?? '')) . '</code></th>';
        echo '<td class="ui-table__cell"><code>' . e((string) ($detail['new'] ?? '')) . '</code></td>';
        echo '<td class="ui-table__cell">' . e((string) ($detail['status_label'] ?? '')) . '</td>';
        echo '<td class="ui-table__cell">' . e((string) ($detail['notes_text'] ?? '')) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';
}

/**
 * Render one trusted Media Renamer fragment prepared by its controller wrapper.
 *
 * @param string $html Prepared Media Renamer HTML fragment.
 * @return void Emits the prepared fragment.
 */
function view_render_admin_media_renamer_fragment(string $html): void
{
    echo $html;
}

/**
 * Render one compact gallery overview without materializing filename rows.
 * @param array{gallery_id:int,title:string,path?:string,total:int,rename:int,failed?:int,mode:string,pattern?:string,report_token?:string,detail_url:string} $viewModel Prepared counters, read-only request identity and no-script destination.
 * @return void Emits an accessible disclosure whose details load on demand.
 */
function view_render_admin_media_renamer_lazy_gallery(array $viewModel): void
{
    $report = $viewModel['mode'] === 'report_details';
    echo '<details class="admin-media-renamer-lazy ui-disclosure" data-media-renamer-detail'
        . ' data-detail-mode="' . e($viewModel['mode']) . '"'
        . ' data-detail-gallery="' . $viewModel['gallery_id'] . '"'
        . ' data-detail-pattern="' . e((string) ($viewModel['pattern'] ?? '')) . '"'
        . ' data-report-token="' . e((string) ($viewModel['report_token'] ?? '')) . '">';
    echo '<summary class="ui-disclosure__summary"><strong>' . e($viewModel['title']) . '</strong>';
    if (!empty($viewModel['path'])) {
        echo '<code title="' . e($viewModel['path']) . '">' . e($viewModel['path']) . '</code>';
    }
    echo '<span><b>' . $viewModel['rename'] . '</b> '
        . e($report ? t('admin.media_renamer.renamed_files', 'Renamed')
            : t('admin.media_renamer.metric_rename', 'Will rename'))
        . ' · ' . $viewModel['total'] . ' '
        . e(t('admin.media_renamer.metric_total', 'Files')) . '</span>';
    if (!empty($viewModel['failed'])) {
        echo '<small>' . $viewModel['failed'] . ' '
            . e(t('admin.media_renamer.metric_warnings', 'Warnings')) . '</small>';
    }
    echo '</summary><div class="ui-disclosure__body"><div data-media-renamer-detail-body></div>'
        . '<p class="muted" role="status" aria-live="polite" data-media-renamer-detail-status hidden></p>'
        . '<button type="button" class="ui-button ui-button--secondary" data-media-renamer-detail-more hidden>'
        . e(t('admin.media_renamer.load_more_files', 'Load more files')) . '</button>'
        . '<noscript><a class="ui-button ui-button--secondary" href="' . e($viewModel['detail_url']) . '">'
        . e(t('admin.media_renamer.show_files', 'Show files')) . '</a></noscript></div></details>';
}

/**
 * Keep explicit detail paging usable without JavaScript.
 * @param array{return_url:string,next_url:string} $viewModel Prepared same-origin destinations.
 * @return void Emits the next page and return actions when available.
 */
function view_render_admin_media_renamer_detail_navigation(array $viewModel): void
{
    echo '<nav class="admin-media-renamer-detail-navigation ui-navigation" aria-label="'
        . e(t('admin.media_renamer.process_title', 'Last run details')) . '">';
    if ($viewModel['next_url'] !== '') {
        echo '<a class="ui-navigation__link" href="' . e($viewModel['next_url']) . '">'
            . e(t('admin.media_renamer.load_more_files', 'Load more files')) . '</a> ';
    }
    echo '<a class="ui-navigation__link" href="' . e($viewModel['return_url']) . '">'
        . e(t('admin.media_renamer.back_to_overview', 'Back to overview')) . '</a></nav>';
}

/**
 * Render only one explicitly requested page of old/new filename evidence.
 * @param array{rows:list<array{old:string,new:string,status_label:string,notes_text:string}>} $viewModel Prepared escaped-at-output presentation rows.
 * @return void Emits a compact responsive table or an explicit empty-page message.
 */
function view_render_admin_media_renamer_file_page(array $viewModel): void
{
    if ($viewModel['rows'] === []) {
        echo '<p class="muted">' . e(t('admin.media_renamer.nothing_to_rename',
            'No files currently need renaming.')) . '</p>';
        return;
    }
    $old = t('admin.media_renamer.old_name', 'Old filename');
    $new = t('admin.media_renamer.new_name', 'Suggested filename');
    $status = t('admin.media_renamer.status', 'Status');
    echo '<table class="admin-media-renamer-file-page ui-table"><thead><tr><th class="ui-table__heading" scope="col">' . e($old)
        . '</th><th class="ui-table__heading" scope="col">' . e($new) . '</th><th class="ui-table__heading" scope="col">' . e($status) . '</th></tr></thead><tbody>';
    foreach ($viewModel['rows'] as $row) {
        echo '<tr class="ui-table__row"><td class="ui-table__cell" data-label="' . e($old) . '"><code>' . e($row['old'])
            . '</code></td><td class="ui-table__cell" data-label="' . e($new) . '"><code>' . e($row['new'])
            . '</code></td><td class="ui-table__cell" data-label="' . e($status) . '">' . e($row['status_label']);
        if ($row['notes_text'] !== '') echo '<small>' . e($row['notes_text']) . '</small>';
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}
