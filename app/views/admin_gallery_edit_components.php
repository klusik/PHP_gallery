<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_gallery_edit_components.php
 * Module Type: View
 *
 * Purpose:
 *   Renders remaining Gallery Editor presentation components from controller-prepared state.
 *
 * Responsibilities:
 *   - Render AI metadata regeneration controls
 *   - Render image bulk/move toolbar
 *   - Render gallery branding asset controls
 *   - Render the Admin image reorder browser controller script
 *   - Render description overlay settings and the shared-renderer preview
 *
 * Author:
 *   Rudolf Klusal
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Feature/schema policy, gallery lookup, branding URL resolution, destination picker generation,
 *     URL generation, and CSRF issuance remain outside this view.
 *
 * Last Updated:
 *   2026-12-10
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Place infrequent API maintenance tools behind a collapsed disclosure.
 *
 * @param string $label Controller-prepared summary label.
 * @param string $contentHtml Trusted HTML from the existing tool renderers.
 * @return void Emit the advanced tools section when it has content.
 */
function view_render_admin_gallery_advanced_tools(
    string $label,
    string $contentHtml,
): void {
    if (trim($contentHtml) === '') {
        return;
    }
    echo
        '<details class="ui-disclosure admin-editor-advanced-tools"><summary class="ui-disclosure__summary">'
            . e($label)
            . '</summary><div class="ui-disclosure__body admin-editor-advanced-tools-content">'
            . $contentHtml
            . '</div></details>';
}

/**
 * Render gallery-scoped AI metadata regeneration controls.
 *
 * @param array{enabled?:bool,schema_ready?:bool,confirm_message?:string,
 *     confirm_json?:string,action_url?:string,csrf_html?:string,gallery_id?:int}
 *     $viewModel Prepared AI reprocess availability and authorized form values.
 * @return void Render the regeneration controls when enabled.
 */
function view_render_admin_gallery_ai_reprocess_panel(array $viewModel): void
{
    if (empty($viewModel['enabled'])) {
        return;
    }
    echo
        '<div class="ui-surface ui-surface--subtle admin-edit-card is-wide admin-ai-reprocess-panel"><div class="admin-gallery-api-tool-heading"><h3>'
            . e(t(
                'admin.gallery_editor.ai_reprocess_title',
                'AI metadata regeneration',
            ))
            . '</h3><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t(
                'admin.gallery_editor.ai_reprocess_title',
                'AI metadata regeneration',
            ))
            . '" title="'
            . e(t(
                'admin.gallery_editor.ai_reprocess_title',
                'AI metadata regeneration',
            ))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.gallery_editor.ai_reprocess_help',
                'Use this when photos were already processed with an older local analyzer and you want the Windows worker to generate fresh internal search metadata for this gallery. This resets queue/result rows on the server and immediately creates fresh queue jobs for the same model generation where possible. The heavy analysis still runs on the Windows app.',
            ))
            . '</div></details></div>';
    if (empty($viewModel['schema_ready'])) {
        echo
            '<p class="ui-feedback" data-ui-state="warning">'
                . e(t(
                    'admin.gallery_editor.ai_reprocess_migration_hidden',
                    'AI metadata regeneration will be available after the AI image-analysis migration is applied.',
                ))
                . '</p></div>';
        return;
    }
    $confirmMessage = (string) ($viewModel['confirm_message'] ?? '');
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" class="admin-inline-form" data-admin-panel-ai-reprocess-form data-confirm="'
            . e($confirmMessage)
            . '" onsubmit="return confirm('
            . e((string) ($viewModel['confirm_json'] ?? ''))
            . ');">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '"><input type="hidden" name="return_tab" value="admin-edit-api">';
    echo
        '<button type="submit" name="action" value="force_ai_reprocess" class="ui-button ui-button--danger">'
            . e(t(
                'admin.gallery_editor.ai_reprocess_button',
                'Force AI metadata regeneration',
            ))
            . '</button>';
    echo
        '<details class="ui-help admin-gallery-api-tool-note" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t(
                'admin.gallery_editor.ai_reprocess_title',
                'AI metadata regeneration',
            ))
            . '" title="'
            . e(t(
                'admin.gallery_editor.ai_reprocess_title',
                'AI metadata regeneration',
            ))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.gallery_editor.ai_reprocess_note',
                'After pressing this, keep or start the AI metadata worker with the backend and model version you want to use.',
            ))
            . '</div></details></form></div>';
}

/**
 * Render bulk image actions and controller-prepared bounded destination
 * controls.
 * @param array{gallery_id?:int,
 *     browser_thumbnail_rebuild_config?:array{enabled:bool, ...},
 *     parent_picker_html?:string, parent_picker_id?:string,
 *     destination_picker_id?:string, csrf_html?:string, bulk_action_url?:string,
 *     ...} $viewModel Prepared image action URLs, browser rebuild mode and
 *     bounded destination picker markup.
 * @return void Render gallery actions and move controls.
 */
function view_render_admin_image_bulk_toolbar(array $viewModel): void
{
    $galleryId = (int) ($viewModel['gallery_id'] ?? 0);
    $browserRebuildConfig = is_array(
        $viewModel['browser_thumbnail_rebuild_config'] ?? null,
    )
        ? $viewModel['browser_thumbnail_rebuild_config']
        : ['enabled' => false];
    $browserRebuildJson = json_encode(
        $browserRebuildConfig,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
    if (!is_string($browserRebuildJson)) {
        $browserRebuildJson = '{}';
    }
    echo
        '<div class="admin-edit-image-toolbar ui-surface ui-surface--translucent" data-admin-image-move-toolbar><div class="admin-image-bulk-primary">';
    echo
        '<label class="admin-image-select-all"><input type="checkbox" data-select-all="image_ids[]"> '
            . e(t('admin.gallery_editor.select_all_images'))
            . '</label>';
    echo
        '<span class="admin-image-selection-count ui-chip-badge" data-ui-state="neutral" data-admin-image-selected-count>'
            . e(t('admin.gallery_editor.selected_count_zero'))
            . '</span>';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.gallery_editor.bulk_action'))
            . '</span><select class="ui-field__control" name="action" data-admin-image-bulk-action><option value="public">'
            . e(t('admin.gallery_editor.set_public'))
            . '</option><option value="draft">'
            . e(t('admin.gallery_editor.set_draft'))
            . '</option><option value="private">'
            . e(t('admin.gallery_editor.set_private'))
            . '</option><option value="cover">'
            . e(t('admin.gallery_editor.set_as_title_picture'))
            . '</option><option value="thumbs">'
            . e(t('admin.gallery_editor.create_thumbnails'))
            . '</option><option value="nsfw_on">'
            . e(t('admin.gallery_editor.mark_nsfw'))
            . '</option><option value="nsfw_off">'
            . e(t('admin.gallery_editor.remove_nsfw'))
            . '</option><option value="delete">'
            . e(t('admin.gallery_editor.delete_selected_photos'))
            . '</option><option value="move_existing" hidden>'
            . e(t('admin.gallery_editor.move_existing'))
            . '</option><option value="move_new" hidden>'
            . e(t('admin.gallery_editor.move_new'))
            . '</option></select></label>';
    echo
        '<button type="submit" class="ui-button">'
            . e(t('admin.gallery_editor.apply_to_selected'))
            . '</button><button type="button" class="ui-button ui-button--secondary" data-admin-image-move-open>'
            . e(t('admin.gallery_editor.move_selected_photos'))
            . '</button>';
    echo
        '<details class="admin-image-maintenance ui-disclosure"><summary class="ui-disclosure__summary">'
            . e(t('admin.gallery_editor.images_maintenance', 'Thumbnail tools'))
            . '</summary><div class="admin-image-maintenance-options ui-disclosure__body"><button type="submit" class="ui-button ui-button--secondary" name="thumbnail_gallery_id" value="'
            . $galleryId
            . '" data-create-all-thumbnails formaction="'
            . e((string) ($viewModel['thumbnail_url'] ?? ''))
            . '">'
            . e(t('admin.gallery_editor.create_gallery_thumbnails'))
            . '</button><label class="admin-compact-toggle browser-thumbnail-rebuild-toggle"><input class="ui-switch" type="checkbox" name="browser_thumbnail_rebuild" value="1" data-browser-thumbnail-rebuild-toggle data-browser-thumbnail-rebuild-config="'
            . e($browserRebuildJson)
            . '"'
            . (
                empty($browserRebuildConfig['enabled'])
                    ? ' disabled'
                    : ' checked'
            )
            . '> <span>'
            . e(t(
                'admin.thumbnails.browser_rebuild_label',
                'Browser-side thumbnail rebuild',
            ))
            . '</span></label><label class="admin-compact-toggle"><input class="ui-switch" type="checkbox" name="include_subgalleries" value="1"> <span>'
            . e(t(
                'admin.gallery_editor.thumbnails_include_subgalleries',
                'Include subgalleries',
            ))
            . '</span></label></div></details></div>';
    echo
        '<section class="admin-image-move-panel ui-surface ui-surface--subtle" data-admin-image-move-panel hidden aria-label="'
            . e(t('admin.gallery_editor.move_selected_photos'))
            . '">';
    echo
        '<div class="admin-image-move-panel-head"><h3>'
            . e(t('admin.gallery_editor.move_selected_photos'))
            . '</h3><span class="admin-image-move-count-pill ui-chip-badge" data-ui-state="neutral" data-admin-image-selected-count>'
            . e(t('admin.gallery_editor.selected_count_zero'))
            . '</span><button type="button" class="admin-image-move-close ui-button ui-button--quiet ui-button--icon" data-admin-image-move-cancel aria-label="'
            . e(t('admin.gallery_editor.close_move_panel'))
            . '">' . view_admin_menu_icon('close') . '</button></div>';
    echo
        '<ol class="admin-image-move-steps" aria-label="'
            . e(t('admin.gallery_editor.move_progress'))
            . '">';
    foreach ([
        ['action', 'step_choose_action', 'step_choose_action_help'],
        ['target', 'step_target', 'step_target_help'],
        ['confirm', 'step_confirm', 'step_confirm_help'],
        ['complete', 'step_complete', 'step_complete_help'],
    ] as $index => $step) {
        echo
            '<li class="admin-image-move-step'
                . ($index === 0 ? ' is-active' : '')
                . '" data-admin-image-move-step="'
                . e($step[0])
                . '"' . ($index === 0 ? ' aria-current="step"' : '')
                . '><strong>'
                . e(t('admin.gallery_editor.' . $step[1]))
                . '</strong><p class="muted">'
                . e(t('admin.gallery_editor.' . $step[2]))
                . '</p></li>';
    }
    echo
        '</ol><p class="admin-image-move-lead muted">'
            . e(t('admin.gallery_editor.move_lead'))
            . '</p>';
    echo
        '<div class="admin-image-move-choice-grid ui-tabs ui-tabs--segments" role="group" aria-label="'
            . e(t('admin.gallery_editor.move_action'))
            . '">';
    foreach (['move_existing', 'move_new'] as $choice) {
        echo '<button type="button" class="admin-image-move-choice ui-tabs__item"'
            . ' data-admin-image-move-choice="' . e($choice) . '" aria-pressed="false">'
            . '<span class="admin-image-move-choice-copy"><strong>'
            . e(t('admin.gallery_editor.' . $choice)) . '</strong><small>'
            . e(t('admin.gallery_editor.' . $choice . '_help')) . '</small></span></button>';
    }
    echo '</div>';
    echo
        '<div class="admin-image-move-targets"><div class="admin-image-move-target ui-field" data-admin-image-move-existing hidden>'
            . '<label class="ui-field__label" for="' . e((string) ($viewModel['destination_picker_id'] ?? '')) . '">'
            . e(t('admin.gallery_editor.destination_gallery'))
            . '</label>'
            . (string) ($viewModel['destination_picker_html'] ?? '')
            . '<small class="ui-field__description">'
            . e(t('admin.gallery_editor.destination_help'))
            . '</small></div>';
    echo
        '<div class="admin-image-move-target admin-image-move-new" data-admin-image-move-new hidden><div class="ui-field">'
            . '<label class="ui-field__label" for="' . e((string) ($viewModel['parent_picker_id'] ?? '')) . '">'
            . e(t('admin.gallery_editor.parent_gallery'))
            . '</label>'
            . (string) ($viewModel['parent_picker_html'] ?? '')
            . '</div><label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.gallery_editor.new_gallery_title'))
            . '</span><input class="ui-field__control" type="text" name="new_gallery_title" placeholder="'
            . e(t('admin.gallery_editor.example_gallery_title'))
            . '"></label><label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.gallery_editor.optional_folder_slug'))
            . '</span><input class="ui-field__control" type="text" name="new_gallery_folder_name" readonly placeholder="'
            . e(t('admin.gallery_editor.derive_from_title'))
            . '"></label><small class="ui-field__description admin-image-move-new-hint">'
            . e(t('admin.gallery_editor.new_gallery_move_help'))
            . '</small></div></div>';
    echo
        '<div class="admin-image-move-confirm"><div><strong>'
            . e(t('admin.gallery_editor.move_summary'))
            . '</strong><p class="ui-feedback" data-ui-state="info" data-admin-image-move-summary role="status">'
            . e(t('admin.gallery_editor.move_summary_empty'))
            . '</p></div><button type="button" class="ui-button ui-button--secondary" data-admin-image-move-cancel>'
            . e(t('admin.gallery_editor.cancel'))
            . '</button><button class="ui-button" type="submit" name="move_images" value="1" data-admin-image-move-submit disabled>'
            . e(t('admin.gallery_editor.move_selected_now'))
            . '</button></div></section></div>';
}

/**
 * Render optional gallery branding uploads, current assets, and contextual help.
 *
 * @param array{schema_ready:bool,assets:list<array{kind:string,label:string,description:string,url:string}>,form_id?:string} $viewModel Controller-prepared gallery branding state and optional native form owner.
 * @return void Emit the branding fieldset without discovering domain state.
 */
function view_render_admin_gallery_branding_fields(array $viewModel): void
{
    $formId = trim((string) ($viewModel['form_id'] ?? ''));
    $formAttribute = $formId !== ''
        ? ' form="' . e($formId) . '"'
        : '';
    if (empty($viewModel['schema_ready'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'admin.gallery_editor.branding_migration_required',
                    'Gallery branding assets will be available after the branding migration is applied.',
                ))
                . '</p>';
        return;
    }
    $brandingHelp = t(
        'admin.gallery_editor.branding_optional_help',
        'All branding images are optional. Existing galleries render exactly as before until one of these assets is uploaded.',
    );
    $brandingHelpLabel = t(
        'admin.gallery_editor.help_for',
        'Help for {label}',
        ['label' => t(
            'admin.gallery_editor.gallery_branding',
            'Gallery branding',
        )],
    );
    echo
        '<fieldset class="form-grid admin-branding-assets"><legend>'
            . e(t('admin.gallery_editor.gallery_branding', 'Gallery branding'))
            . '</legend><details class="ui-help admin-gallery-branding-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e($brandingHelpLabel)
            . '" title="'
            . e($brandingHelpLabel)
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e($brandingHelp)
            . '</div></details>';
    foreach ((array) ($viewModel['assets'] ?? []) as $asset) {
        $kind = (string) ($asset['kind'] ?? '');
        $label = (string) ($asset['label'] ?? '');
        $description = (string) ($asset['description'] ?? '');
        $assetUrl = (string) ($asset['url'] ?? '');
        $assetHelpLabel = t(
            'admin.gallery_editor.help_for',
            'Help for {label}',
            ['label' => $label],
        );
        echo
            '<div class="admin-branding-asset admin-gallery-branding-row ui-surface ui-surface--subtle"><div class="admin-branding-copy"><strong>'
                . e($label)
                . '</strong><details class="ui-help admin-gallery-branding-row-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
                . e($assetHelpLabel)
                . '" title="'
                . e($assetHelpLabel)
                . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
                . e($description)
                . '</div></details></div>';
        if ($assetUrl !== '') {
            echo
                '<div class="admin-branding-current"><img class="admin-branding-preview admin-branding-preview-'
                    . e($kind)
                    . '" src="'
                    . e($assetUrl)
                    . '" alt=""><label class="checkbox-label"><input type="checkbox" name="remove_branding_'
                    . e($kind)
                    . '" value="1"'
                    . $formAttribute
                    . '> '
                    . e(t(
                        'admin.gallery_editor.branding_remove_current',
                        'Remove current {asset}',
                        ['asset' => strtolower($label)],
                    ))
                    . '</label></div>';
        } else {
            echo
                '<p class="muted admin-gallery-branding-state">'
                    . e(t(
                        'admin.gallery_editor.branding_not_configured',
                        'No {asset} is configured.',
                        ['asset' => strtolower($label)],
                    ))
                    . '</p>';
        }
        $formatHelp = t(
            'admin.gallery_editor.branding_formats_help',
            'Accepted formats: JPG, PNG, GIF, WebP. Maximum size: 8 MB.',
        );
        echo
            '<div class="admin-gallery-branding-upload"><label class="ui-field"><span class="ui-field__label">'
                . e(t(
                    'admin.gallery_editor.branding_upload_replace',
                    'Upload or replace {asset}',
                    ['asset' => strtolower($label)],
                ))
                . '</span><input class="ui-field__control" type="file" name="branding_'
                . e($kind)
                . '_upload"'
                . $formAttribute
                . ' accept="image/jpeg,image/png,image/gif,image/webp"></label><details class="ui-help admin-gallery-branding-format-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
                . e($formatHelp)
                . '" title="'
                . e($formatHelp)
                . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
                . e($formatHelp)
                . '</div></details></div></div>';
    }
    echo '</fieldset>';
}

/**
 * Renders the Admin edit-gallery image reorder controller directly next to the
 * table it controls.
 *
 * The project-wide gallery.js file still contains public gallery behavior and
 * other Admin helpers, but row sorting is deliberately initialized inline here.
 * This avoids the failure mode seen in Chrome where a table-row drag handle is
 * styled correctly yet the external delegated handler is not the active handler
 * receiving the first mouse movement. The script uses a custom mouse/pointer
 * fallback instead of HTML5 drag-and-drop, so it does not depend on browser
 * drag images, table-row draggable support, or dragover/drop acceptance rules.
 *
 * @return void Emits the inline Admin image-reordering initialization beside its table.
 */
function view_render_admin_image_reorder_script(): void
{
    echo <<<'HTML'
    <script>
    (function () {
        'use strict';

        /**
         * Finds the single Admin image ordering table on the edit-gallery page.
         *
         * @return {HTMLTableElement|null} Reorder table, or null on other pages.
         */
        function findImageOrderTable() {
            return document.querySelector('[data-admin-image-order-table]');
        }

        /**
         * Updates the visible reorder status text without throwing on older markup.
         *
         * @param {string} message Message displayed to the gallery administrator.
         * @param {string} state Small state token used by CSS for color feedback.
         * @return {void}
         */
        function setImageOrderStatus(message, state) {
            var status = document.querySelector('[data-admin-image-order-status]');
            if (!status) {
                return;
            }
            status.textContent = message;
            status.dataset.state = state;
        }

        /**
         * Returns the current visual image id order from the table body.
         *
         * @param {HTMLTableSectionElement} tableBody Body containing image rows.
         * @return {string[]} Ordered image ids as strings for JSON submission.
         */
        function readImageOrder(tableBody) {
            return Array.prototype.slice.call(tableBody.querySelectorAll('[data-admin-image-order-row]'))
                .map(function (row) {
                    return row.dataset.imageId || '';
                })
                .filter(function (imageId) {
                    return imageId !== '';
                });
        }

        /**
         * Builds a floating copy of the row so movement is visible immediately.
         *
         * @param {HTMLTableRowElement} sourceRow Row being moved.
         * @return {HTMLTableElement} Fixed-position table containing cloned row.
         */
        function buildImageOrderGhost(sourceRow) {
            var sourceBox = sourceRow.getBoundingClientRect();
            var ghostTable = document.createElement('table');
            var ghostBody = document.createElement('tbody');
            var ghostRow = sourceRow.cloneNode(true);
            var sourceCells = Array.prototype.slice.call(sourceRow.children);
            var ghostCells = Array.prototype.slice.call(ghostRow.children);

            sourceCells.forEach(function (cell, index) {
                if (ghostCells[index]) {
                    ghostCells[index].style.width = cell.getBoundingClientRect().width + 'px';
                }
            });

            ghostRow.removeAttribute('data-admin-image-order-row');
            ghostRow.querySelectorAll('[name]').forEach(function (field) {
                field.removeAttribute('name');
            });

            ghostTable.className = 'admin-image-order-ghost';
            ghostTable.style.left = sourceBox.left + 'px';
            ghostTable.style.width = sourceBox.width + 'px';
            ghostTable.appendChild(ghostBody);
            ghostBody.appendChild(ghostRow);
            document.body.appendChild(ghostTable);
            return ghostTable;
        }

        /**
         * Creates the placeholder row that marks where the real row will be dropped.
         *
         * @param {HTMLTableRowElement} sourceRow Row being moved.
         * @return {HTMLTableRowElement} Placeholder row with matching height.
         */
        function buildImageOrderPlaceholder(sourceRow) {
            var placeholderRow = document.createElement('tr');
            var placeholderCell = document.createElement('td');
            placeholderRow.className = 'admin-image-order-placeholder';
            placeholderRow.setAttribute('aria-hidden', 'true');
            placeholderCell.colSpan = Math.max(1, sourceRow.children.length);
            placeholderCell.style.height = sourceRow.getBoundingClientRect().height + 'px';
            placeholderRow.appendChild(placeholderCell);
            return placeholderRow;
        }

        /**
         * Locates the table row whose midpoint is below the current pointer.
         *
         * @param {HTMLTableSectionElement} tableBody Body containing sortable rows.
         * @param {number} pointerY Current pointer Y coordinate in viewport space.
         * @return {HTMLTableRowElement|null} Row to insert before, or null to append.
         */
        function findImageOrderInsertionRow(tableBody, pointerY) {
            var rows = Array.prototype.slice.call(tableBody.querySelectorAll('[data-admin-image-order-row]:not(.is-reorder-hidden)'));
            var closestOffset = Number.NEGATIVE_INFINITY;
            var closestRow = null;

            rows.forEach(function (row) {
                var rowBox = row.getBoundingClientRect();
                var offset = pointerY - rowBox.top - (rowBox.height / 2);
                if (offset < 0 && offset > closestOffset) {
                    closestOffset = offset;
                    closestRow = row;
                }
            });

            return closestRow;
        }

        /**
         * Persists the current table order through the dedicated PHP endpoint.
         *
         * @param {HTMLTableSectionElement} tableBody Body containing ordered image rows.
         * @param {HTMLFormElement} form Existing bulk form containing CSRF and gallery id.
         * @param {string} reorderUrl Endpoint generated by PHP for image sorting.
         * @return {Promise<void>} Completes after the request succeeds or fails.
         */
        function saveImageOrder(tableBody, form, reorderUrl) {
            var csrfInput = form.querySelector('input[name="csrf_token"]');
            var galleryInput = form.querySelector('input[name="gallery_id"]');
            var bodyData = new FormData();

            if (!csrfInput || !galleryInput || !reorderUrl) {
                setImageOrderStatus('Image order could not be saved because the form metadata is missing.', 'error');
                return Promise.resolve();
            }

            bodyData.set('csrf_token', csrfInput.value);
            bodyData.set('gallery_id', galleryInput.value);
            bodyData.set('image_order', JSON.stringify(readImageOrder(tableBody)));
            bodyData.set('ajax');
            setImageOrderStatus('Saving new image order...', 'saving');

            return fetch(reorderUrl, {
                method: 'POST',
                body: bodyData,
                headers: {'Accept': 'application/json'}
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error('The server rejected the reorder request.');
                }
                return response.json();
            }).then(function (result) {
                if (!result.ok) {
                    throw new Error(result.message || 'Image order could not be saved.');
                }
                setImageOrderStatus(result.message || 'Image order saved.', 'saved');
            }).catch(function (error) {
                setImageOrderStatus(error.message || 'Image order could not be saved.', 'error');
            });
        }

        /**
         * Returns a human-comparable image name for a sortable table row.
         *
         * The PHP renderer stores the raw relative path in data-image-name so the
         * sorting logic is not forced to parse visible text. The cell text fallback
         * keeps the feature usable if older cached markup is present during an
         * update or while a browser has a stale admin page open.
         *
         * @param {HTMLTableRowElement} row Image row rendered by the edit-gallery table.
         * @return {string} Name used for locale-aware filename sorting.
         */
        function readSortableImageName(row) {
            var fallbackCell = row.querySelector('[data-admin-image-name-cell]');
            return (row.dataset.imageName || (fallbackCell ? fallbackCell.textContent : '') || '').trim();
        }

        /**
         * Updates the Name header to describe the next click direction accurately.
         *
         * @param {HTMLButtonElement} sortButton Header button that starts name sorting.
         * @param {string} nextDirection Direction that the next click will apply.
         * @param {string} currentDirection Direction currently represented by the table.
         * @return {void}
         */
        function updateNameSortHeader(sortButton, nextDirection, currentDirection) {
            var sortHeader = sortButton.closest('th');
            var arrow = sortButton.querySelector('[aria-hidden="true"]');
            sortButton.dataset.sortDirection = nextDirection;
            sortButton.setAttribute('aria-label', nextDirection === 'asc' ? 'Sort photos by name from A to Z' : 'Sort photos by name from Z to A');
            if (sortHeader) {
                sortHeader.setAttribute('aria-sort', currentDirection === 'asc' ? 'ascending' : 'descending');
            }
            if (arrow) {
                arrow.textContent = currentDirection === 'asc' ? '↑' : '↓';
            }
        }

        /**
         * Sorts the current image rows by filename and persists the resulting order.
         *
         * The same reorder endpoint is used as the drag-and-drop path. That keeps
         * all validation in one server-side place: gallery id validation, CSRF
         * verification, exact image-set comparison, transactional sort_order writes,
         * and admin logging are identical for manual and automatic ordering.
         *
         * @param {MouseEvent} clickEvent Click event from the Name header button.
         * @return {void}
         */
        function handleNameSortClick(clickEvent) {
            var sortButton = clickEvent.target.closest('[data-admin-image-name-sort]');
            var table = findImageOrderTable();
            var toolbar = document.querySelector('[data-admin-image-order-toolbar]');
            var form = document.querySelector('[data-admin-image-bulk-form]');
            var tableBody = table ? table.querySelector('tbody') : null;
            var rows;
            var direction;
            var multiplier;
            var collator;

            if (!sortButton || !table || !toolbar || !form || !tableBody || window.__adminImageOrderDragActive) {
                return;
            }

            clickEvent.preventDefault();
            clickEvent.stopPropagation();

            rows = Array.prototype.slice.call(tableBody.querySelectorAll('[data-admin-image-order-row]'));
            if (rows.length < 2) {
                setImageOrderStatus('There is only one image, so sorting is not needed.', 'idle');
                return;
            }

            direction = sortButton.dataset.sortDirection === 'desc' ? 'desc' : 'asc';
            multiplier = direction === 'asc' ? 1 : -1;
            collator = new Intl.Collator(undefined, {numeric: true, sensitivity: 'base'});

            rows.map(function (row, index) {
                return {row: row, index: index, name: readSortableImageName(row)};
            }).sort(function (left, right) {
                var compared = collator.compare(left.name, right.name);
                if (compared !== 0) {
                    return compared * multiplier;
                }
                return left.index - right.index;
            }).forEach(function (entry) {
                tableBody.appendChild(entry.row);
            });

            updateNameSortHeader(sortButton, direction === 'asc' ? 'desc' : 'asc', direction);
            saveImageOrder(tableBody, form, toolbar.dataset.reorderUrl || '');
        }

        /**
         * Starts the fallback sorter from the first captured mouse or pointer press.
         *
         * @param {MouseEvent|PointerEvent} startEvent Original press event on the handle.
         * @return {void}
         */
        function startImageOrderDrag(startEvent) {
            var handle = startEvent.target.closest('[data-admin-image-drag-handle]');
            var table = findImageOrderTable();
            var toolbar = document.querySelector('[data-admin-image-order-toolbar]');
            var form = document.querySelector('[data-admin-image-bulk-form]');
            var row = handle ? handle.closest('[data-admin-image-order-row]') : null;
            var tableBody = table ? table.querySelector('tbody') : null;
            var originalIndex;
            var pointerOffsetY;
            var ghostTable;
            var placeholderRow;
            var active = true;

            if (!handle || !table || !toolbar || !form || !row || !tableBody || startEvent.button !== 0 || window.__adminImageOrderDragActive) {
                return;
            }

            window.__adminImageOrderDragActive = true;
            startEvent.preventDefault();
            startEvent.stopPropagation();
            if (typeof startEvent.stopImmediatePropagation === 'function') {
                startEvent.stopImmediatePropagation();
            }

            originalIndex = Array.prototype.slice.call(tableBody.querySelectorAll('[data-admin-image-order-row]')).indexOf(row);
            pointerOffsetY = startEvent.clientY - row.getBoundingClientRect().top;
            ghostTable = buildImageOrderGhost(row);
            placeholderRow = buildImageOrderPlaceholder(row);

            tableBody.insertBefore(placeholderRow, row.nextSibling);
            row.classList.add('is-reorder-hidden');
            handle.classList.add('is-dragging');
            document.body.classList.add('admin-image-order-active');
            setImageOrderStatus('Dragging. Release the mouse to save the new position.', 'dragging');

            /**
             * Moves the ghost and placeholder to the pointer position.
             *
             * @param {MouseEvent|PointerEvent} moveEvent Movement event captured on document.
             * @return {void}
             */
            function moveDrag(moveEvent) {
                var beforeRow;
                if (!active) {
                    return;
                }
                moveEvent.preventDefault();
                ghostTable.style.top = (moveEvent.clientY - pointerOffsetY) + 'px';
                beforeRow = findImageOrderInsertionRow(tableBody, moveEvent.clientY);
                if (beforeRow) {
                    tableBody.insertBefore(placeholderRow, beforeRow);
                } else {
                    tableBody.appendChild(placeholderRow);
                }
            }

            /**
             * Removes all temporary drag state and optionally commits the row move.
             *
             * @param {boolean} commit Whether the row should be inserted at placeholder.
             * @return {HTMLTableRowElement} The moved row.
             */
            function cleanupDrag(commit) {
                active = false;
                window.__adminImageOrderDragActive = false;
                document.removeEventListener('mousemove', moveDrag, true);
                document.removeEventListener('mouseup', finishDrag, true);
                document.removeEventListener('pointermove', moveDrag, true);
                document.removeEventListener('pointerup', finishDrag, true);
                document.removeEventListener('pointercancel', cancelDrag, true);
                document.removeEventListener('keydown', handleKeydown, true);

                if (commit && placeholderRow.parentNode === tableBody) {
                    tableBody.insertBefore(row, placeholderRow);
                }
                row.classList.remove('is-reorder-hidden');
                handle.classList.remove('is-dragging');
                placeholderRow.remove();
                ghostTable.remove();
                document.body.classList.remove('admin-image-order-active');
                return row;
            }

            /**
             * Commits the new position and saves it when the row actually moved.
             *
             * @param {MouseEvent|PointerEvent} finishEvent Release event captured on document.
             * @return {void}
             */
            function finishDrag(finishEvent) {
                var finalRow;
                var finalIndex;
                if (!active) {
                    return;
                }
                finishEvent.preventDefault();
                finishEvent.stopPropagation();
                finalRow = cleanupDrag(true);
                finalIndex = Array.prototype.slice.call(tableBody.querySelectorAll('[data-admin-image-order-row]')).indexOf(finalRow);
                if (finalIndex !== originalIndex) {
                    saveImageOrder(tableBody, form, toolbar.dataset.reorderUrl || '');
                } else {
                    setImageOrderStatus('Order unchanged.', 'idle');
                }
            }

            /**
             * Cancels the active drag, used by pointer cancellation and Escape.
             *
             * @param {Event} cancelEvent Cancellation event.
             * @return {void}
             */
            function cancelDrag(cancelEvent) {
                if (!active) {
                    return;
                }
                cancelEvent.preventDefault();
                cleanupDrag(false);
                setImageOrderStatus('Order unchanged.', 'idle');
            }

            /**
             * Lets the administrator cancel a drag with Escape.
             *
             * @param {KeyboardEvent} keyEvent Keyboard event captured during drag.
             * @return {void}
             */
            function handleKeydown(keyEvent) {
                if (keyEvent.key === 'Escape') {
                    cancelDrag(keyEvent);
                }
            }

            moveDrag(startEvent);
            document.addEventListener('mousemove', moveDrag, true);
            document.addEventListener('mouseup', finishDrag, true);
            document.addEventListener('pointermove', moveDrag, true);
            document.addEventListener('pointerup', finishDrag, true);
            document.addEventListener('pointercancel', cancelDrag, true);
            document.addEventListener('keydown', handleKeydown, true);
        }

        document.addEventListener('mousedown', startImageOrderDrag, true);
        document.addEventListener('pointerdown', startImageOrderDrag, true);
        document.addEventListener('click', handleNameSortClick, true);
        setImageOrderStatus('Drag handles ready. Click Name to sort by filename.', 'idle');
    }());
    </script>
    HTML;
}

/**
 * Resolve one translated description-overlay field label.
 *
 * @param string $key Overlay label suffix in the translation catalog.
 * @param string $fallback English fallback used when no translation exists.
 * @param array<string,string> $labels Optional prepared label overrides keyed by suffix.
 * @return string Localized or prepared label text.
 */
function view_admin_description_overlay_label(
    string $key,
    string $fallback,
    array $labels,
): string {
    return (string) (
        $labels[$key]
        ?? t('admin.gallery_editor.description_overlay.' . $key, $fallback)
    );
}

/**
 * Format one effective description-overlay value for readable Admin status.
 *
 * @param string $field Normalized overlay field name.
 * @param bool|int|string|null $value Effective normalized setting scalar.
 * @param array<string,string> $labels Optional prepared label overrides keyed by suffix.
 * @return string Localized enum/boolean text or a value with its CSS unit.
 */
function view_admin_description_overlay_format_value(
    string $field,
    mixed $value,
    array $labels,
): string {
    if (is_bool($value)) {
        return view_admin_description_overlay_label(
            $value ? 'show' : 'hide',
            $value ? 'Show' : 'Hide',
            $labels,
        );
    }
    if ($field === 'font') {
        return view_admin_description_overlay_label(
            'font_' . $value,
            (string) $value,
            $labels,
        );
    }
    if ($field === 'position') {
        return view_admin_description_overlay_label(
            'position_' . str_replace('-', '_', (string) $value),
            (string) $value,
            $labels,
        );
    }
    if ($field === 'align') {
        return view_admin_description_overlay_label(
            'align_' . $value,
            (string) $value,
            $labels,
        );
    }
    $unit = in_array($field, ['size', 'outline_width', 'shadow_blur'], true)
        ? ' px'
        : (in_array($field, ['opacity', 'shadow_strength'], true) ? '%' : '');
    return (string) $value . $unit;
}

/**
 * Render a gallery mode or effect switch, or the corresponding photo override.
 *
 * @param array{prefix:string,values:array<string,mixed>,
 *     inherited:array<string,mixed>|null,labels:array<string,string>} $form
 *     Form prefix, editable values, optional inherited values and labels.
 * @param string $field Overlay field key.
 * @param string $fallback English field label.
 * @return void Emit a switch or an Inherit/Show/Hide select.
 */
function view_render_admin_description_overlay_boolean(
    array $form,
    string $field,
    string $fallback,
): void {
    $labels = $form['labels'];
    $label = e(view_admin_description_overlay_label($field, $fallback, $labels));
    $name = e($form['prefix'] . '[' . $field . ']');
    $fieldAttribute = ' data-description-overlay-field="' . e($field) . '"';
    $value = $form['values'][$field] ?? null;
    if ($form['inherited'] !== null) {
        $inherit = view_admin_description_overlay_label('inherit', 'Inherit', $labels);
        $inherited = view_admin_description_overlay_format_value(
            $field,
            (bool) ($form['inherited'][$field] ?? false),
            $labels,
        );
        echo '<label class="description-overlay-field ui-field"><span class="ui-field__label">'
            . $label . '</span><select class="ui-field__control" name="'
            . $name . '"' . $fieldAttribute . '><option value=""'
            . ($value === null ? ' selected' : '') . '>'
            . e($inherit . ' · ' . $inherited)
            . '</option><option value="1"' . ($value === true ? ' selected' : '')
            . '>' . e(view_admin_description_overlay_label('show', 'Show', $labels))
            . '</option><option value="0"' . ($value === false ? ' selected' : '')
            . '>' . e(view_admin_description_overlay_label('hide', 'Hide', $labels))
            . '</option></select></label>';
        return;
    }
    echo '<input type="hidden" name="' . $name . '" value="0">'
        . '<label class="description-overlay-switch">'
        . '<input type="checkbox" class="ui-switch" role="switch" name="'
        . $name . '" value="1"' . $fieldAttribute
        . (!empty($value) ? ' checked' : '') . '><span>'
        . $label . '</span></label>';
}

/**
 * Render a bounded numeric overlay control with its localized label and unit.
 *
 * @param array{prefix:string,values:array<string,mixed>,
 *     inherited:array<string,mixed>|null,labels:array<string,string>} $form
 *     Form prefix, editable values, optional inherited values and labels.
 * @param string $field Overlay field key.
 * @param array{int,int,int,string,string} $bounds Minimum, maximum, step,
 *     fallback English label and CSS unit (empty for unitless values).
 * @return void Emit a number input with an inherited placeholder for photos.
 */
function view_render_admin_description_overlay_number(
    array $form,
    string $field,
    array $bounds,
): void {
    [$min, $max, $step, $fallback, $unit] = $bounds;
    $inherited = $form['inherited'];
    $value = $form['values'][$field] ?? ($inherited === null ? $min : '');
    echo '<label class="description-overlay-field ui-field"><span class="ui-field__label">'
        . e(view_admin_description_overlay_label($field, $fallback, $form['labels']))
        . ($unit !== '' ? ' <small class="muted">' . e($unit) . '</small>' : '')
        . '</span><input class="ui-field__control" type="number" name="' . e($form['prefix'] . '[' . $field . ']')
        . '" min="' . $min . '" max="' . $max . '" step="' . $step . '" value="'
        . e((string) $value) . '"' . ($inherited !== null
            ? ' placeholder="' . e((string) ($inherited[$field] ?? '')) . '"'
            : '') . ' data-description-overlay-field="' . e($field) . '"></label>';
}

/**
 * Render a gallery color picker or a photo's optional hex color override.
 *
 * @param array{prefix:string,values:array<string,mixed>,
 *     inherited:array<string,mixed>|null,labels:array<string,string>} $form
 *     Form prefix, editable values, optional inherited values and labels.
 * @param string $field Overlay field key.
 * @param string $fallback English field label.
 * @param string $default Default six-digit hex color including its hash prefix.
 * @return void Emit a color input or an inheritable photo text field.
 */
function view_render_admin_description_overlay_color(
    array $form,
    string $field,
    string $fallback,
    string $default,
): void {
    $inherited = $form['inherited'];
    $value = $form['values'][$field] ?? ($inherited === null ? $default : '');
    echo '<label class="description-overlay-field ui-field"><span class="ui-field__label">'
        . e(view_admin_description_overlay_label($field, $fallback, $form['labels']))
        . '</span><input class="ui-field__control" type="'
        . ($inherited === null ? 'color' : 'text') . '" name="'
        . e($form['prefix'] . '[' . $field . ']') . '" value="' . e((string) $value)
        . '"' . ($inherited !== null
            ? ' pattern="#[0-9A-Fa-f]{6}" maxlength="7" placeholder="'
                . e((string) ($inherited[$field] ?? $default)) . '"'
            : '') . ' data-description-overlay-field="' . e($field) . '"></label>';
}

/**
 * Render independent gallery switches or inherited photo choices with a live overlay preview.
 *
 * @param array<string,mixed> $model Prepared overlay values, effective values,
 *     labels, preview image URL and preview description.
 * @param 'gallery'|'photo'|'smart' $owner Entity whose native form owns these fields.
 * @return void Emit controls inside the caller's existing save form.
 */
function view_render_admin_description_overlay_editor(
    array $model,
    string $owner,
): void {
    $owner = in_array($owner, ['photo', 'smart'], true) ? $owner : 'gallery';
    $prefix = match ($owner) {
        'photo' => 'description_overlay_overrides',
        'smart' => 'presentation_description_overlay',
        default => 'description_overlay',
    };
    $overlay = is_array($model['description_overlay'] ?? null)
        ? $model['description_overlay']
        : $model;
    $values = (array) ($overlay['config'] ?? $overlay['description_overlay'] ?? []);
    $effective = (array) (
        $overlay['effective']
        ?? $overlay['description_overlay_effective']
        ?? $values
    );
    $overrides = (array) ($overlay['overrides'] ?? $overlay['description_overlay_overrides'] ?? []);
    $labels = (array) ($overlay['labels'] ?? $model['description_overlay_labels'] ?? []);
    $previewConfig = $effective;
    $baselineConfig = (array) ($overlay['baseline'] ?? $values);
    $previewDescription = (string) (
        $overlay['preview_description']
        ?? $model['description_overlay_preview_description']
        ?? ''
    );
    $previewImage = (string) (
        $overlay['preview_image_url']
        ?? $model['description_overlay_preview_image_url']
        ?? ''
    );
    if ($owner !== 'photo' && trim($previewDescription) === '') {
        $previewDescription = view_admin_description_overlay_label(
            'sample_caption',
            'A quiet moment, preserved in light.',
            $labels,
        );
    }
    $sources = (array) ($overlay['sources'] ?? $model['description_overlay_sources'] ?? []);
    $encodeFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
    $form = [
        'prefix' => $prefix,
        'values' => $owner === 'photo' ? $overrides : $values,
        'inherited' => $owner === 'photo' ? $baselineConfig : null,
        'labels' => $labels,
    ];

    echo '<section class="description-overlay-editor ui-surface ui-surface--translucent" data-description-overlay-editor="'
        . e($owner) . '"><header class="description-overlay-editor-head"><h3>'
        . e(view_admin_description_overlay_label('title', 'Description overlay', $labels))
        . '</h3></header><div class="description-overlay-editor-layout">'
        . '<div class="description-overlay-controls">';

    echo '<fieldset class="description-overlay-modes"><legend>'
        . e(view_admin_description_overlay_label('modes', 'Viewer modes', $labels))
        . '</legend><div class="description-overlay-mode-options">';
    foreach ([
        'slideshow' => 'Slideshow',
        'fullscreen' => 'Fullscreen',
        'lightbox' => 'Lightbox',
    ] as $field => $fallback) {
        view_render_admin_description_overlay_boolean($form, $field, $fallback);
    }
    echo '</div></fieldset><div class="description-overlay-basic">'
        . '<div class="description-overlay-choices">';
    $selects = [
        'font' => ['sans' => 'Sans', 'serif' => 'Serif', 'mono' => 'Monospace'],
        'position' => array_combine(
            ['top-left', 'top-center', 'top-right', 'bottom-left', 'bottom-center', 'bottom-right'],
            ['Top left', 'Top center', 'Top right', 'Bottom left', 'Bottom center', 'Bottom right'],
        ),
        'align' => ['left' => 'Left', 'center' => 'Center', 'right' => 'Right'],
    ];
    foreach ($selects as $field => $options) {
        $value = $owner === 'photo' ? ($overrides[$field] ?? null) : ($values[$field] ?? '');
        $fieldLabelKey = $field === 'font' ? 'typeface' : $field;
        echo '<label class="description-overlay-field ui-field"><span class="ui-field__label">'
            . e(view_admin_description_overlay_label($fieldLabelKey, ucfirst($field), $labels))
            . '</span><select class="ui-field__control" name="'
            . e($prefix . '[' . $field . ']') . '" data-description-overlay-field="'
            . e($field) . '">';
        if ($owner === 'photo') {
            echo '<option value=""' . ($value === null ? ' selected' : '') . '>'
                . e(view_admin_description_overlay_label('inherit', 'Inherit', $labels)) . ' · '
                . e(view_admin_description_overlay_format_value($field, $baselineConfig[$field] ?? '', $labels))
                . '</option>';
        }
        foreach ($options as $option => $optionLabel) {
            $optionKey = $field === 'position'
                ? 'position_' . str_replace('-', '_', (string) $option)
                : ($field === 'align' ? 'align_' . $option : $field . '_' . $option);
            echo '<option value="' . e((string) $option) . '"'
                . ($value === $option ? ' selected' : '') . '>'
                . e(view_admin_description_overlay_label($optionKey, $optionLabel, $labels)) . '</option>';
        }
        echo '</select></label>';
    }
    echo '</div><div class="description-overlay-text-settings">';
    $numeric = [
        'size' => [16, 64, 1, 'Size', 'px'],
        'weight' => [300, 800, 100, 'Weight', ''],
        'opacity' => [0, 100, 1, 'Text opacity', '%'],
        'outline_width' => [0, 4, 1, 'Outline width', 'px'],
        'shadow_blur' => [0, 24, 1, 'Shadow blur', 'px'],
        'shadow_strength' => [0, 100, 1, 'Shadow strength', '%'],
    ];
    foreach (['size', 'weight', 'opacity'] as $field) {
        view_render_admin_description_overlay_number($form, $field, $numeric[$field]);
    }
    view_render_admin_description_overlay_color($form, 'color', 'Text color', '#ffffff');
    echo '</div></div><details class="description-overlay-advanced ui-disclosure"><summary class="ui-disclosure__summary">'
        . e(view_admin_description_overlay_label('advanced_effects', 'Advanced effects', $labels))
        . '</summary><div class="description-overlay-effects ui-disclosure__body">';
    echo '<div>';
    view_render_admin_description_overlay_boolean($form, 'outline', 'Outline');
    echo '<div class="description-overlay-style-grid" data-effect-dependency="outline">';
    view_render_admin_description_overlay_color($form, 'outline_color', 'Outline color', '#000000');
    view_render_admin_description_overlay_number($form, 'outline_width', $numeric['outline_width']);
    echo '</div></div><div>';
    view_render_admin_description_overlay_boolean($form, 'shadow', 'Soft shadow');
    echo '<div class="description-overlay-style-grid" data-effect-dependency="shadow">';
    view_render_admin_description_overlay_color($form, 'shadow_color', 'Shadow color', '#000000');
    view_render_admin_description_overlay_number($form, 'shadow_blur', $numeric['shadow_blur']);
    view_render_admin_description_overlay_number($form, 'shadow_strength', $numeric['shadow_strength']);
    echo '</div></div></div></details>';
    if ($owner === 'photo') {
        echo '<details class="description-overlay-effective ui-disclosure"><summary class="ui-disclosure__summary">'
            . e(view_admin_description_overlay_label('effective_values', 'Effective values', $labels))
            . '</summary><dl class="ui-disclosure__body">';
        foreach ($effective as $field => $value) {
            if ($field === 'version') {
                continue;
            }
            $source = (string) ($sources[$field] ?? 'default');
            $sourceKey = match ($source) {
                'photo' => 'source_photo',
                'gallery', 'presentation' => 'source_gallery',
                default => 'source_default',
            };
            $effectiveKey = $field === 'font' ? 'typeface' : (string) $field;
            $displayValue = view_admin_description_overlay_format_value((string) $field, $value, $labels);
            echo '<div><dt>' . e(view_admin_description_overlay_label($effectiveKey, ucfirst((string) $field), $labels))
                . '</dt><dd>' . e($displayValue)
                . ' <span class="muted">· ' . e(view_admin_description_overlay_label($sourceKey, ucfirst($source), $labels))
                . '</span></dd></div>';
        }
        echo '</dl></details>'
            . '<button type="button" class="description-overlay-reset ui-button ui-button--quiet" data-description-overlay-reset>'
            . e(view_admin_description_overlay_label('reset_all', 'Reset photo overrides', $labels))
            . '</button>';
    }
    echo '</div><div class="description-overlay-preview-wrap">'
        . '<label class="description-overlay-field description-overlay-preview-mode ui-field"><span class="ui-field__label">'
        . e(view_admin_description_overlay_label('preview_mode', 'Preview mode', $labels))
        . '</span><select class="ui-field__control" data-description-overlay-preview-mode>'
        . '<option value="slideshow">' . e(view_admin_description_overlay_label('slideshow', 'Slideshow', $labels)) . '</option>'
        . '<option value="fullscreen">' . e(view_admin_description_overlay_label('fullscreen', 'Fullscreen', $labels)) . '</option>'
        . '<option value="lightbox">' . e(view_admin_description_overlay_label('lightbox', 'Lightbox', $labels)) . '</option>'
        . '</select></label><div class="description-overlay-preview"'
        . ' data-description-overlay-preview'
        . ' data-description-overlay-config="'
        . e((string) json_encode($previewConfig, $encodeFlags))
        . '" data-description-overlay-baseline="'
        . e((string) json_encode($baselineConfig, $encodeFlags))
        . '" data-description-overlay-description="' . e($previewDescription) . '">';
    if ($previewImage !== '') {
        echo '<img src="' . e($previewImage) . '" alt="" loading="lazy" decoding="async">';
    } else {
        echo '<div class="description-overlay-fixture" aria-hidden="true"></div>';
    }
    echo '<div class="description-overlay"'
        . ' data-description-overlay-target hidden aria-hidden="true"></div>'
        . '</div><div class="muted" data-description-overlay-status data-empty-label="'
        . e(view_admin_description_overlay_label('empty', 'No photo description to preview', $labels))
        . '" data-disabled-label="'
        . e(view_admin_description_overlay_label('mode_disabled', 'Overlay is off in this mode', $labels))
        . '" aria-live="polite"></div>';
    echo '</div></div></section>';
}
