<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/smart_galleries.php
 * Module Type: View
 *
 * Purpose:
 *   Renders Smart Gallery administration and public presentation from controller-prepared view models.
 *
 * Responsibilities:
 *   - Render the Smart Gallery admin list and editor workspace
 *   - Render direct-photo-tag rules within the existing nested rule editor
 *   - Render presentation override controls and placement management
 *   - Render prepared Smart Gallery image cards and quick-tag popup controls
 *   - Render the public Smart Gallery page shell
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
 *   - Translation and escaping are presentation dependencies.
 *   - Request parsing, authorization, persistence, media URL resolution,
 *     thumbnail policy, viewer ownership checks, and lightbox policy remain in controllers/services.
 *
 * Last Updated:
 *   2026-10-21
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Services\t;

/**
 * Render the complete Smart Gallery administration page.
 *
 * @param array{page_title?:string,create_url?:string,notice?:string,error?:string,
 *     rows?:list<array{title:string,slug:string,url:string,public_url:string,
 *     status_label:string,placement_label:string}>,editor?:array<string,mixed>}
 *     $viewModel Prepared index rows and optional editor model.
 * @return void Emits the compact list and optional editor workspace.
 */
function view_render_admin_smart_galleries(array $viewModel): void
{
    render_header((string) ($viewModel['page_title'] ?? ''));
    echo
        '<div class="admin-smart-galleries-page"><header class="ui-surface ui-surface--translucent admin-smart-galleries-toolbar"><h1>'
            . e(t('smart_gallery.admin_title', 'Smart Galleries'))
            . '</h1><a class="ui-button" href="'
            . e((string) ($viewModel['create_url'] ?? ''))
            . '" data-gallery-side-panel-link data-admin-side-panel-workflow="smart-gallery" data-admin-side-panel-title="'
            . e(t('smart_gallery.create', 'Create Smart Gallery'))
            . '">'
            . e(t('smart_gallery.create', 'Create Smart Gallery'))
            . '</a></header>';
    echo
        '<p class="muted admin-smart-galleries-intro">'
            . e(t(
                'smart_gallery.intro',
                'Images stay in their physical galleries. Membership changes immediately when metadata changes.',
            ))
            . '</p>';

    $notice = (string) ($viewModel['notice'] ?? '');
    $error = (string) ($viewModel['error'] ?? '');
    if ($notice !== '') {
        echo '<p class="ui-feedback" data-ui-state="success" role="status">'
            . e($notice) . '</p>';
    }
    if ($error !== '') {
        echo '<p class="ui-feedback" data-ui-state="error" role="alert">'
            . e($error) . '</p>';
    }

    $rows = (array) ($viewModel['rows'] ?? []);
    $editor = $viewModel['editor'] ?? null;
    if (is_array($editor)) {
        echo
            '<details class="ui-disclosure admin-smart-gallery-index"><summary class="ui-disclosure__summary">'
                . e(t('smart_gallery.existing', 'Existing Smart Galleries'))
                . ' <span class="ui-chip-badge admin-smart-gallery-count" data-ui-state="neutral">'
                . count($rows)
                . '</span></summary>';
    } else {
        echo
            '<section class="ui-surface ui-surface--translucent admin-smart-gallery-index"><h2>'
                . e(t('smart_gallery.existing', 'Existing Smart Galleries'))
                . ' <span class="ui-chip-badge admin-smart-gallery-count" data-ui-state="neutral">'
                . count($rows)
                . '</span></h2>';
    }
    if ($rows === []) {
        echo
            '<p class="ui-feedback" data-ui-state="info">'
                . e(t(
                    'smart_gallery.none',
                    'No Smart Galleries have been created.',
                ))
                . '</p>';
    }
    echo '<ul class="ui-list admin-smart-gallery-list">';
    foreach ($rows as $row) {
        $editAttributes =
            ' href="'
            . e((string) ($row['url'] ?? ''))
            . '" data-gallery-side-panel-link data-admin-side-panel-workflow="smart-gallery" data-admin-side-panel-title="'
            . e((string) ($row['title'] ?? ''))
            . '"';
        echo
            '<li><div class="ui-list__group admin-smart-gallery-row"><div class="admin-smart-gallery-row-name"><a'
                . $editAttributes
                . '><strong>'
                . e((string) ($row['title'] ?? ''))
                . '</strong></a><small>'
                . e((string) ($row['slug'] ?? ''))
                . '</small></div>';
        echo
            '<div class="admin-smart-gallery-row-state"><span class="ui-chip-badge admin-smart-gallery-state" data-ui-state="neutral">'
                . e((string) ($row['status_label'] ?? ''))
                . '</span><small>'
                . e((string) ($row['placement_label'] ?? ''))
                . '</small></div>';
        echo '<div class="admin-smart-gallery-row-actions">';
        view_render_smart_gallery_open_link(
            (string) ($row['public_url'] ?? ''),
        );
        echo
            '<a class="ui-button ui-button--secondary"'
                . $editAttributes
                . '>'
                . e(t('smart_gallery.edit', 'Edit'))
            . '</a></div></div></li>';
    }
    echo is_array($editor) ? '</ul></details>' : '</ul></section>';
    if (is_array($editor)) {
        echo
            '<section class="ui-surface ui-surface--translucent admin-smart-gallery-workspace" data-smart-gallery-editor-workspace>';
        view_render_smart_gallery_editor($editor);
        echo '</section>';
    }
    echo '</div>';
    render_footer();
}

/**
 * Render a direct public gallery action without taking over the editor's tab.
 *
 * @param string $publicUrl Prepared published/enabled destination, or an empty value.
 * @return void Emits a link or an explained unavailable action.
 */
function view_render_smart_gallery_open_link(string $publicUrl): void
{
    if ($publicUrl !== '') {
        echo
            '<a class="ui-button ui-button--secondary" href="'
                . e($publicUrl)
                . '" target="_blank" rel="noopener" data-smart-gallery-open-public>'
                . e(t('smart_gallery.view_gallery', 'View gallery'))
                . ' <span aria-hidden="true">&#8599;</span></a>';
    } else {
        echo
            '<span class="admin-smart-gallery-view-unavailable" title="'
                . e(t(
                    'smart_gallery.view_unavailable',
                    'Publish and enable this gallery to open it.',
                ))
                . '">'
                . e(t(
                    'smart_gallery.view_unavailable_short',
                    'Not published or disabled',
                ))
                . '</span>';
    }
}

/**
 * Render the Smart Gallery editor workspace, including prepared presentation controls.
 *
 * @param array{gallery?:array{title?:string,slug?:string,description?:string,
 *     visibility?:string,sort_direction?:string},existing?:bool,gallery_id?:int,
 *     public_url?:string,form_action?:string,csrf_html?:string,enabled?:bool,
 *     catalog_json?:string,tags_json?:string,photo_tags_json?:string,
 *     galleries_json?:string,rules_json?:string,
 *     placement_modes?:list<array{value:string,label:string,selected:bool}>,
 *     sort_modes?:list<array{value:string,label:string,selected:bool}>,
 *     presentation_controls?:array<string,mixed>,preview_count?:?int,
 *     preview_cards?:array<string,mixed>,placements?:list<array{id:int,
 *     title:string,folder_path:string,edit_url:string,parent_restricted:bool,
 *     relationship_valid:bool,placement:string,placement_order:int}>}
 *     $viewModel Prepared fields, rule catalog, preview and placement state.
 * @return void Emits compact controls while preserving every form field and panel-owned action.
 */
function view_render_smart_gallery_editor(array $viewModel): void
{
    $gallery = (array) ($viewModel['gallery'] ?? []);
    $ruleLabels = [];
    foreach ([
        'match',
        'all',
        'any',
        'exclude',
        'all_help',
        'any_help',
        'exclude_help',
        'add_condition',
        'add_group',
        'group_help',
        'remove_condition',
        'remove_group',
        'field',
        'comparison',
        'value',
        'select_value',
        'no_value',
        'empty',
        'from',
        'to',
        'missing_reference',
        'legacy_tag_field',
        'photo_tag_field',
        'legacy_tag_scope_help',
        'photo_tag_scope_help',
    ] as $key) {
        $ruleLabels[$key] = t('smart_gallery.rules.' . $key);
    }
    echo
        '<div class="admin-smart-gallery-editor"><div class="admin-smart-gallery-editor-toolbar"><h2>'
            . e(
                !empty($viewModel['existing'])
                    ? t('admin.menu.settings', 'Settings')
                    : t('smart_gallery.create', 'Create Smart Gallery'),
            )
            . '</h2>';
    if (!empty($viewModel['existing']))
        view_render_smart_gallery_open_link(
            (string) ($viewModel['public_url'] ?? ''),
        );
    echo '</div>';
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['form_action'] ?? ''))
            . '" data-smart-gallery-editor data-smart-gallery-panel-form data-smart-gallery-rule-labels="'
            . e((string) json_encode(
                $ruleLabels,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ))
            . '" data-smart-gallery-catalog="'
            . e((string) ($viewModel['catalog_json'] ?? '{}'))
            . '" data-smart-gallery-tags="'
            . e((string) ($viewModel['tags_json'] ?? '[]'))
            . '" data-smart-gallery-photo-tags="'
            . e((string) ($viewModel['photo_tags_json'] ?? '[]'))
            . '" data-smart-gallery-galleries="'
            . e((string) ($viewModel['galleries_json'] ?? '[]'))
            . '">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo '<div class="admin-smart-gallery-identity">';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.title', 'Title'))
            . '</span><input class="ui-field__control" name="title" required value="'
            . e((string) ($gallery['title'] ?? ''))
            . '"></label>';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.slug', 'Public URL slug'))
            . '</span><input class="ui-field__control" name="slug" title="'
            . e(t(
                'smart_gallery.slug_help',
                'Leave blank to generate it automatically from the title.',
            ))
            . '" value="'
            . e((string) ($gallery['slug'] ?? ''))
            . '"></label>';
    echo
        '<label class="ui-field admin-smart-gallery-description"><span class="ui-field__label">'
            . e(t('smart_gallery.description', 'Description'))
            . '</span><textarea class="ui-field__control" name="description" rows="2">'
            . e((string) ($gallery['description'] ?? ''))
            . '</textarea></label></div>';
    echo
        '<fieldset class="admin-smart-gallery-placement"><legend>'
            . e(t('smart_gallery.placement', 'Public placement'))
            . '</legend><label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.placement_mode', 'Show this Smart Gallery as'))
            . '</span><select class="ui-field__control" name="placement_mode" data-smart-gallery-placement-mode>';
    foreach ((array) ($viewModel['placement_modes'] ?? []) as $option) {
        echo
            '<option value="'
                . e((string) ($option['value'] ?? ''))
                . '"'
                . (!empty($option['selected']) ? ' selected' : '')
                . '>'
                . e((string) ($option['label'] ?? ''))
                . '</option>';
    }
    echo
        '</select></label><p class="ui-field__description">'
            . e(t(
                'smart_gallery.placement_help',
                'Root lists the Smart Gallery on the homepage. Subgallery mode lets you attach it beneath any number of physical galleries from each gallery editor.',
            ))
            . '</p></fieldset>';

    echo
        '<section class="admin-smart-gallery-status"><div class="admin-smart-gallery-options"><label class="admin-smart-gallery-enabled"><input class="ui-switch" type="checkbox" name="enabled" value="1"'
            . (!empty($viewModel['enabled']) ? ' checked' : '')
            . '> '
            . e(t('smart_gallery.active_label', 'Gallery active'))
            . '</label><label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.visibility', 'Visibility'))
            . '</span><select class="ui-field__control" name="visibility"><option value="private">'
            . e(t('smart_gallery.private', 'Private'))
            . '</option><option value="public"'
            . (($gallery['visibility'] ?? '') === 'public' ? ' selected' : '')
            . '>'
            . e(t('smart_gallery.public', 'Published'))
            . '</option></select></label><label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.sort', 'Sort'))
            . '</span><select class="ui-field__control" name="sort_mode">';
    foreach ((array) ($viewModel['sort_modes'] ?? []) as $option) {
        echo
            '<option value="'
                . e((string) ($option['value'] ?? ''))
                . '"'
                . (!empty($option['selected']) ? ' selected' : '')
                . '>'
                . e((string) ($option['label'] ?? ''))
                . '</option>';
    }
    echo
        '</select></label><label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.direction', 'Direction'))
            . '</span><select class="ui-field__control" name="sort_direction"><option value="desc">'
            . e(t('smart_gallery.desc', 'Descending'))
            . '</option><option value="asc"'
            . (($gallery['sort_direction'] ?? '') === 'asc' ? ' selected' : '')
            . '>'
            . e(t('smart_gallery.asc', 'Ascending'))
            . '</option></select></label></div><p class="ui-field__description">'
            . e(t(
                'smart_gallery.enabled_help',
                'Public viewing requires an active, published gallery. Switching it off keeps its settings and rules.',
            ))
            . '</p></section>';

    echo
        '<section class="admin-smart-gallery-rules"><h3>'
            . e(t('smart_gallery.rules_title', 'Photo selection rules'))
            . '</h3><p class="muted admin-smart-gallery-rules-intro">'
            . e(t(
                'smart_gallery.rules_help',
                'Photos that match these conditions appear here automatically. Their original galleries stay unchanged.',
            ))
            . '</p><input type="hidden" name="rules_json" value="'
            . e((string) ($viewModel['rules_json'] ?? ''))
            . '" data-smart-gallery-rules><div class="smart-rule-builder" data-smart-rule-builder></div>'
            . '<noscript><p class="ui-feedback" data-ui-state="warning">'
            . e(t(
                'smart_gallery.javascript_required',
                'JavaScript is required for the visual nested rule editor. Existing rules remain safe and can still be previewed or saved unchanged.',
            ))
            . '</p></noscript></section>';

    $presentationControls = (array) ($viewModel['presentation_controls'] ?? []);
    echo
        '<details class="ui-disclosure admin-smart-gallery-details"><summary class="ui-disclosure__summary"><span>'
            . e(t('smart_gallery.presentation', 'Presentation')) . '</span>'
            . '<span class="muted">'
            . e((string) ($presentationControls['source_label'] ?? ''))
            . '</span></summary><div class="ui-disclosure__body">';
    view_render_smart_gallery_presentation_controls($presentationControls);
    echo '</div></details>';
    if (
        array_key_exists('preview_count', $viewModel)
        && $viewModel['preview_count'] !== null
    ) {
        echo
            '<p class="ui-feedback ui-feedback--notice" data-ui-state="info" role="status">'
                . e(t(
                    'smart_gallery.preview_count',
                    'This Smart Gallery currently matches {count} images.',
                    ['count' => (int) $viewModel['preview_count']],
                ))
                . '</p>';
        if (is_array($viewModel['preview_cards'] ?? null)) {
            echo
                '<div class="admin-smart-gallery-preview"><h3>'
                    . e(t(
                        'smart_gallery.preview_cards',
                        'Presentation preview',
                    ))
                    . '</h3><p class="muted">'
                    . e(t(
                        'smart_gallery.preview_cards_help',
                        'The preview uses real matching photos and the effective Smart Gallery presentation settings.',
                    ))
                    . '</p>';
            view_render_smart_gallery_image_cards(
                (array) $viewModel['preview_cards'],
            );
            echo '</div>';
        }
    }
    echo
        '<div class="ui-surface admin-smart-gallery-save-bar"><button name="action" value="preview" class="ui-button ui-button--secondary">'
            . e(t('smart_gallery.preview', 'Preview'))
            . '</button><button name="action" value="save" class="ui-button">'
            . e(t('smart_gallery.save', 'Save Smart Gallery'))
            . '</button></div></form>';

    if (empty($viewModel['existing'])) {
        echo '</div>';
        return;
    }

    $placements = (array) ($viewModel['placements'] ?? []);
    echo
        '<details class="ui-disclosure admin-smart-gallery-details admin-smart-gallery-placements"><summary class="ui-disclosure__summary">'
            . e(t('smart_gallery.used_in', 'Used in physical galleries'))
            . ' <span class="ui-chip-badge admin-smart-gallery-count" data-ui-state="neutral">'
            . count($placements)
            . '</span></summary><div class="ui-disclosure__body"><p class="ui-field__description">'
            . e(t(
                'smart_gallery.used_in_help',
                'These galleries currently show this Smart Gallery as a subgallery. Removing one location does not affect the others.',
            ))
            . '</p>';
    if ($placements === []) {
        echo
            '<p class="muted">'
                . e(t(
                    'smart_gallery.used_nowhere',
                    'This Smart Gallery is not currently attached beneath a physical gallery.',
                ))
                . '</p>';
    } else {
        echo '<div class="admin-smart-gallery-placement-list">';
        foreach ($placements as $placement) {
            echo
                '<div class="admin-smart-gallery-placement-row"><a href="'
                    . e((string) ($placement['edit_url'] ?? ''))
                    . '"><strong>'
                    . e((string) ($placement['title'] ?? ''))
                    . '</strong><small>'
                    . e((string) ($placement['folder_path'] ?? ''))
                    . '</small>';
            if (!empty($placement['parent_restricted'])) {
                echo
                    '<small>'
                        . e(t(
                            'smart_gallery.parent_policy_applies',
                            'Parent access policy still applies to this placement.',
                        ))
                        . '</small>';
            }
            if (empty($placement['relationship_valid'])) {
                echo
                    '<small class="ui-feedback" data-ui-state="error">'
                        . e(t(
                            'smart_gallery.relationship_invalid_short',
                            'Relationship needs repair.',
                        ))
                        . '</small>';
            }
            echo
                '</a><form method="post" action="'
                    . e((string) ($viewModel['form_action'] ?? ''))
                    . '" data-smart-gallery-panel-form>'
                    . (string) ($viewModel['csrf_html'] ?? '')
                    . '<input type="hidden" name="id" value="'
                    . (int) ($viewModel['gallery_id'] ?? 0)
                    . '"><input type="hidden" name="gallery_id" value="'
                    . (int) ($placement['id'] ?? 0)
                    . '"><label class="ui-field"><span class="ui-field__label">'
                    . e(t(
                        'smart_gallery.attachment_placement',
                        'Placement for this parent',
                    ))
                    . '</span><select class="ui-field__control" name="attachment_placement"><option value="top"'
                    . (
                        ($placement['placement'] ?? '') === 'top'
                            ? ' selected'
                            : ''
                    )
                    . '>'
                    . e(t(
                        'smart_gallery.placement_top',
                        'Above gallery content',
                    ))
                    . '</option><option value="bottom"'
                    . (
                        ($placement['placement'] ?? '') !== 'top'
                            ? ' selected'
                            : ''
                    )
                    . '>'
                    . e(t(
                        'smart_gallery.placement_bottom',
                        'Below gallery content',
                    ))
                    . '</option></select></label><label class="ui-field"><span class="ui-field__label">'
                    . e(t('smart_gallery.attachment_order', 'Order'))
                    . '</span><input class="ui-field__control" type="number" min="-100000" max="100000" name="attachment_order" value="'
                    . (int) ($placement['placement_order'] ?? 0)
                    . '"></label><div class="button-row"><button name="action" value="update_placement" class="ui-button ui-button--secondary">'
                    . e(t('smart_gallery.save_placement', 'Save placement'))
                    . '</button><button name="action" value="remove_placement" class="ui-button ui-button--secondary">'
                    . e(t('smart_gallery.hide_from_here', 'Detach'))
                    . '</button></div></form></div>';
        }
        echo '</div>';
    }
    echo '</div></details>';
    echo
        '<details class="ui-disclosure admin-smart-gallery-details admin-smart-gallery-management"><summary class="ui-disclosure__summary">'
            . e(t('smart_gallery.manage', 'Manage gallery'))
            . '</summary><div class="ui-disclosure__body button-row"><form method="post" action="'
            . e((string) ($viewModel['form_action'] ?? ''))
            . '" data-smart-gallery-panel-form>'
            . (string) ($viewModel['csrf_html'] ?? '')
            . '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '"><button name="action" value="duplicate" class="ui-button ui-button--secondary">'
            . e(t('smart_gallery.duplicate', 'Duplicate'))
            . '</button></form><form method="post" action="'
            . e((string) ($viewModel['form_action'] ?? ''))
            . '" data-smart-gallery-panel-form onsubmit="return confirm(this.dataset.confirm)" data-confirm="'
            . e(t(
                'smart_gallery.delete_confirm',
                'Delete this Smart Gallery definition? Images and files will not be deleted.',
            ))
            . '">'
            . (string) ($viewModel['csrf_html'] ?? '')
            . '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '"><button name="action" value="delete" class="ui-button ui-button--danger">'
            . e(t('smart_gallery.delete', 'Delete'))
            . '</button></form></div></details></div>';
}

/**
 * Render canonical Smart Gallery presentation and independent music defaults.
 * @param array{presentation?:array<string,int|bool|string|null>,
 *     has_override?:bool,source_label?:string,max_columns?:int,max_rows?:int,
 *     items_per_page?:int,pagination_safety_limit?:int,
 *     description_overlay?:array<string,mixed>,
 *     thumbnail_bounds?:array{values:list<int>,min_index:int,max_index:int},
 *     thumbnail_modes?:list<array{value:string,label:string,selected:bool}>,
 *     card_layouts?:list<array{value:string,label:string,selected:bool}>,
 *     lightbox_modes?:list<array{value:string,label:string,selected:bool}>,
 *     capability_masters?:array{maps:bool,lightbox:bool,voting:bool,
 *     downloads:bool},breadcrumb_style_picker?:array{field_name:string,
 *     label:string,current:string,options:list<array{value:string,label:string,
 *     preview:array{style_class?:string,
 *     items?:list<array{label:string,current?:bool}>}}>}} $viewModel Prepared
 *     controls, inherited values and presentation-only option previews.
 * @return void Emit the independent presentation fieldset without domain reads.
 */
function view_render_smart_gallery_presentation_controls(array $viewModel): void
{
    $presentation = (array) ($viewModel['presentation'] ?? []);
    $thumbnailBounds = (array) ($viewModel['thumbnail_bounds'] ?? []);
    $masters = (array) ($viewModel['capability_masters'] ?? []);
    $paginationEnabled = !empty($presentation['pagination_enabled']);
    $itemsPerPage = (int) ($viewModel['items_per_page'] ?? 1);

    echo
        '<fieldset class="admin-smart-gallery-presentation"><legend>'
            . e(t('smart_gallery.presentation', 'Presentation'))
            . '</legend>';
    echo
        '<label class="admin-smart-gallery-presentation-toggle"><input class="ui-switch" type="checkbox" name="presentation_override_enabled" value="1" data-smart-gallery-presentation-toggle'
            . (!empty($viewModel['has_override']) ? ' checked' : '')
            . '> '
            . e(t(
                'smart_gallery.presentation_override',
                'Override Theme defaults for this Smart Gallery',
            ))
            . '</label>';
    echo
        '<p class="muted">'
            . e(t(
                'smart_gallery.presentation_help',
                'When disabled, the Smart Gallery inherits the current Theme and site defaults. Because one Smart Gallery can have multiple placements, presentation never inherits from a physical parent gallery.',
            ))
            . '</p>';
    echo
        '<p class="muted"><strong>'
            . e(t('smart_gallery.presentation_source', 'Presentation source:'))
            . '</strong> '
            . e((string) ($viewModel['source_label'] ?? ''))
            . '</p>';

    echo
        '<div class="admin-edit-card-grid admin-smart-gallery-presentation-fields" data-smart-gallery-presentation-fields>';
    echo '<div class="ui-surface ui-surface--flat admin-edit-card is-wide">';
    echo '<h3>' . e(t('smart_gallery.display_grid', 'Display grid')) . '</h3>';
    echo '<div class="admin-edit-range-grid">';
    echo
        '<label>'
            . e(t('smart_gallery.grid_columns', 'Columns'))
            . ' <span class="muted" data-gallery-grid-columns-display>'
            . (int) ($presentation['grid_columns'] ?? 1)
            . '</span><input type="range" min="1" max="'
            . (int) ($viewModel['max_columns'] ?? 1)
            . '" name="presentation_grid_columns" value="'
            . (int) ($presentation['grid_columns'] ?? 1)
            . '" data-gallery-grid-columns data-smart-gallery-grid-columns></label>';
    echo
        '<label class="admin-smart-gallery-pagination-dependent'
            . ($paginationEnabled ? '' : ' is-inactive')
            . '" data-smart-gallery-rows-control aria-disabled="'
            . ($paginationEnabled ? 'false' : 'true')
            . '">'
            . e(t('smart_gallery.grid_rows', 'Rows per page'))
            . ' <span class="muted" data-gallery-grid-rows-display>'
            . (int) ($presentation['grid_rows'] ?? 1)
            . '</span><input type="range" min="1" max="'
            . (int) ($viewModel['max_rows'] ?? 1)
            . '" name="presentation_grid_rows" value="'
            . (int) ($presentation['grid_rows'] ?? 1)
            . '" data-gallery-grid-rows data-smart-gallery-grid-rows></label>';
    echo '</div>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_pagination_enabled" value="1" data-smart-gallery-pagination-toggle'
            . ($paginationEnabled ? ' checked' : '')
            . '> '
            . e(t('smart_gallery.pagination_enabled', 'Use pagination'))
            . '</label>';
    echo
        '<p class="muted" data-smart-gallery-pagination-active-status'
            . ($paginationEnabled ? '' : ' hidden')
            . '>'
            . e(t('smart_gallery.items_per_page', 'Items per page:'))
            . ' <strong data-smart-gallery-items-per-page>'
            . $itemsPerPage
            . '</strong></p>';
    echo
        '<p class="muted" data-smart-gallery-pagination-inactive-status'
            . ($paginationEnabled ? ' hidden' : '')
            . '>'
            . e(t(
                'smart_gallery.rows_inactive_help',
                'Rows per page is stored but does not limit results until pagination is enabled.',
            ))
            . '</p>';
    echo
        '<p class="muted">'
            . e(t(
                'smart_gallery.pagination_safety_help',
                'Large result sets are paginated automatically for safety above {limit} matching images.',
                [
                    'limit' => (string) (
                        $viewModel['pagination_safety_limit'] ?? 200
                    ),
                ],
            ))
            . '</p>';
    echo '</div>';

    echo '<div class="ui-surface ui-surface--flat admin-edit-card is-wide">';
    render_admin_thumbnail_bound_slider(
        'presentation_thumbnail',
        (array) ($thumbnailBounds['values'] ?? []),
        (int) ($thumbnailBounds['min_index'] ?? 0),
        (int) ($thumbnailBounds['max_index'] ?? 0),
        t(
            'smart_gallery.thumbnail_quality_bounds',
            'Responsive thumbnail quality bounds',
        ),
        t(
            'smart_gallery.thumbnail_quality_bounds_help',
            'Optional additional guardrails for automatic thumbnail selection. Leave the bounds at their outer positions to keep the inherited candidate range.',
        ),
    );
    echo
        '<p class="muted">'
            . e(t(
                'smart_gallery.thumbnail_source_guardrails',
                'Smart Gallery bounds can only narrow the available thumbnail candidates. Source-gallery and individual-photo bounds remain authoritative.',
            ))
            . '</p>';
    echo '</div>';

    echo '<div class="ui-surface ui-surface--flat admin-edit-card">';
    echo '<h3>' . e(t('smart_gallery.rendering', 'Rendering')) . '</h3>';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.thumbnail_renderer', 'Thumbnail renderer'))
            . '</span><select class="ui-field__control" name="presentation_thumbnail_rendering_mode">';
    foreach ((array) ($viewModel['thumbnail_modes'] ?? []) as $option) {
        echo
            '<option value="'
                . e((string) ($option['value'] ?? ''))
                . '"'
                . (!empty($option['selected']) ? ' selected' : '')
                . '>'
                . e((string) ($option['label'] ?? ''))
                . '</option>';
    }
    echo '</select></label>';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t(
                'smart_gallery.placed_card_layout',
                'Placed Smart Gallery card layout',
            ))
            . '</span><select class="ui-field__control" name="presentation_card_layout">';
    foreach ((array) ($viewModel['card_layouts'] ?? []) as $option) {
        echo
            '<option value="'
                . e((string) ($option['value'] ?? ''))
                . '"'
                . (!empty($option['selected']) ? ' selected' : '')
                . '>'
                . e((string) ($option['label'] ?? ''))
                . '</option>';
    }
    echo '</select></label>';
    echo
        '<p class="muted">'
            . e(t(
                'smart_gallery.placed_card_layout_help',
                'This layout controls the Smart Gallery card when it is placed on the homepage or beneath a physical gallery. It does not change the result photo cards.',
            ))
            . '</p>';
    view_render_breadcrumb_style_picker(
        (array) ($viewModel['breadcrumb_style_picker'] ?? []),
    );
    echo
        '<p class="muted">'
            . e(t(
                'admin.gallery_editor.breadcrumb_style_help',
                'Choose the breadcrumb appearance for this gallery. Inherit from Theme uses the default style configured in Theme settings.',
            ))
            . '</p>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_metadata_visible" value="1"'
            . (!empty($presentation['metadata_visible']) ? ' checked' : '')
            . '> '
            . e(t(
                'smart_gallery.metadata_visible',
                'Show photo metadata overlays',
            ))
            . '</label>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_source_gallery_visible" value="1"'
            . (
                !empty($presentation['source_gallery_visible'])
                    ? ' checked'
                    : ''
            )
            . '> '
            . e(t(
                'smart_gallery.source_gallery_visible',
                'Show source gallery',
            ))
            . '</label>';
    echo '</div>';

    echo '<div class="ui-surface ui-surface--flat admin-edit-card">';
    echo
        '<h3>'
            . e(t('smart_gallery.viewer_features', 'Viewer features'))
            . '</h3>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_map_enabled" value="1"'
            . (!empty($presentation['map_enabled']) ? ' checked' : '')
            . '> '
            . e(t('smart_gallery.map_enabled', 'Enable aggregate GPS map'))
            . '</label>';
    if (empty($masters['maps'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'smart_gallery.map_master_suppressed',
                    'Currently suppressed by the site-wide EXIF GPS Gallery Maps capability. The Smart Gallery preference is preserved.',
                ))
                . '</p>';
    }
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_lightbox_enabled" value="1"'
            . (!empty($presentation['lightbox_enabled']) ? ' checked' : '')
            . '> '
            . e(t('smart_gallery.lightbox_enabled', 'Enable lightbox'))
            . '</label>';
    if (empty($masters['lightbox'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'smart_gallery.lightbox_master_suppressed',
                    'Currently suppressed by the site-wide Lightbox capability. The Smart Gallery preference is preserved.',
                ))
                . '</p>';
    }
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('smart_gallery.lightbox_mode', 'Lightbox browsing mode'))
            . '</span><select class="ui-field__control" name="presentation_lightbox_browsing_mode">';
    foreach ((array) ($viewModel['lightbox_modes'] ?? []) as $option) {
        echo
            '<option value="'
                . e((string) ($option['value'] ?? ''))
                . '"'
                . (!empty($option['selected']) ? ' selected' : '')
                . '>'
                . e((string) ($option['label'] ?? ''))
                . '</option>';
    }
    echo '</select></label>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_slideshow_enabled" value="1"'
            . (!empty($presentation['slideshow_enabled']) ? ' checked' : '')
            . '> '
            . e(t(
                'smart_gallery.slideshow_enabled',
                'Enable slideshow controls',
            ))
            . '</label>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox"'
            . ' name="presentation_music_enabled" value="1"'
            . (!empty($presentation['music_enabled']) ? ' checked' : '')
            . '> '
            . e(t('music.default'))
            . '</label>';
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_voting_enabled" value="1"'
            . (!empty($presentation['voting_enabled']) ? ' checked' : '')
            . '> '
            . e(t(
                'smart_gallery.voting_enabled',
                'Enable visitor voting where the source gallery allows it',
            ))
            . '</label>';
    if (empty($masters['voting'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'smart_gallery.voting_master_suppressed',
                    'Currently suppressed by the site-wide Image Voting capability. The Smart Gallery preference is preserved.',
                ))
                . '</p>';
    }
    echo
        '<label class="checkbox-label"><input class="ui-switch" type="checkbox" name="presentation_download_enabled" value="1"'
            . (!empty($presentation['download_enabled']) ? ' checked' : '')
            . '> '
            . e(t(
                'smart_gallery.download_enabled',
                'Allow Smart Gallery download when site downloads are enabled',
            ))
            . '</label>';
    if (empty($masters['downloads'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'smart_gallery.download_master_suppressed',
                    'Currently suppressed by the site-wide Downloads capability. The Smart Gallery preference is preserved.',
                ))
                . '</p>';
    }
    echo '</div>';
    $overlay = (array) ($viewModel['description_overlay'] ?? []);
    if (!empty($overlay['ready'])) {
        view_render_admin_description_overlay_editor(
            ['description_overlay' => $overlay],
            'smart',
        );
    }
    echo '</div></fieldset>';
}

/**
 * Render prepared Smart Gallery image cards.
 *
 * @param array{
 *     grid_class:string,
 *     cards:list<array{
 *         url:string,image_id:int,source_gallery_id:int,
 *         quick_tag_enabled:bool,
 *         quick_photo_tags:list<array{id:int,name:string,slug:string}>,
 *         attributes_html:string,favourite_attribute_html:string,
 *         thumbnail_html:string,favourite_html:string,collection_html:string,
 *         vote_html:string,
 *         source_gallery:?array{
 *             id:int,title:string,breadcrumb:string,
 *             breadcrumb_compact:string,url:string
 *         },
 *         metadata_visible:bool,title:string,description:string,tags_html:string
 *     }>,
 *     quick_tag_enabled:bool
 * } $viewModel Controller-prepared Smart Gallery grid and physical-source
 *     photo records, including direct tags and per-image edit eligibility.
 * @return void Writes the prepared image-card grid.
 */
function view_render_smart_gallery_image_cards(array $viewModel): void
{
    $cards = (array) ($viewModel['cards'] ?? []);
    $cardCount = count($cards);
    echo
        "\n\n                        <!-- PHOTO GRID: " . $cardCount
            . ($cardCount === 1 ? ' photo card' : ' photo cards') . " -->\n"
            . '                        <section class="grid gallery-image-grid'
            . e((string) ($viewModel['grid_class'] ?? ''))
            . '"'
                . "\n                                " . 'data-gallery-image-list>';
    foreach ($cards as $card) {
        echo
            "\n                            " . '<article class="image-card"'
                . (string) ($card['attributes_html'] ?? '')
                . (string) ($card['favourite_attribute_html'] ?? '')
                . '>'
                    . "\n                                " . '<div class="image-stage">'
                    . "\n                                    " . '<a class="image-preview-link" href="'
                . e((string) ($card['url'] ?? ''))
                . '">'
                . (string) ($card['thumbnail_html'] ?? '')
                . '</a>';
        echo (string) ($card['favourite_html'] ?? '');
        echo (string) ($card['collection_html'] ?? '');
        echo (string) ($card['vote_html'] ?? '');
        $sourceGallery = $card['source_gallery'] ?? null;
        if (
            is_array($sourceGallery)
            && trim((string) ($sourceGallery['title'] ?? '')) !== ''
            && trim((string) ($sourceGallery['url'] ?? '')) !== ''
        ) {
            $sourceGalleryPath = trim(
                (string) (
                    $sourceGallery['breadcrumb_compact']
                    ?? $sourceGallery['breadcrumb']
                    ?? $sourceGallery['title']
                ),
            );
            $sourceGalleryFullPath = trim(
                (string) ($sourceGallery['breadcrumb'] ?? $sourceGalleryPath),
            );
            $sourceGalleryLabel = t(
                'smart_gallery.source_gallery_link',
                'Source gallery: {title}',
                ['title' => $sourceGalleryFullPath],
            );
            echo
                "\n                                    " . '<a class="smart-gallery-source-badge" href="'
                    . e((string) $sourceGallery['url'])
                    . '"'
                        . "\n                                " . 'data-smart-gallery-source-link aria-label="'
                    . e($sourceGalleryLabel)
                    . '" title="'
                    . e($sourceGalleryFullPath)
                    . '"><span class="smart-gallery-source-badge-icon"'
                        . "\n                                " . 'aria-hidden="true">&#128193;</span><span class="smart-gallery-source-badge-path">'
                    . e($sourceGalleryPath)
                    . '</span></a>';
        }
        if (!empty($card['metadata_visible'])) {
            echo "\n                                    " . '<div class="image-meta image-meta-overlay">';
            if ((string) ($card['title'] ?? '') !== '') {
                echo "\n                                        <h2>" . e((string) $card['title']) . '</h2>';
            }
            if ((string) ($card['description'] ?? '') !== '') {
                echo "\n                                        <p>" . e((string) $card['description']) . '</p>';
            }
            if (trim((string) ($card['tags_html'] ?? '')) !== '') {
                echo "\n                                        " . '<div class="public-photo-tag-footer">'
                    . (string) $card['tags_html']
                    . '</div>';
            }
            echo '</div>';
        }
        echo '</div>';
        if (
            !empty($card['quick_tag_enabled'])
            && (int) ($card['image_id'] ?? 0) > 0
        ) {
            echo "\n                                " . '<div class="public-photo-action-row">';
            view_render_quick_photo_tag_button($card);
            echo '</div>';
        }
        echo "\n                            </article>";
    }
    echo "\n                        </section>";
}

/**
 * Render grouped source-gallery provenance and temporary source filtering.
 *
 * @param array<string,mixed> $summary Controller-prepared grouped source state.
 * @return void Writes grouped source-gallery provenance and its filter controls.
 */
function view_render_smart_gallery_source_summary(array $summary): void
{
    $items = array_values(array_filter(
        (array) ($summary['items'] ?? []),
        'is_array',
    ));
    $galleryCount = max(0, (int) ($summary['gallery_count'] ?? count($items)));
    $totalImages = max(0, (int) ($summary['total_images'] ?? 0));
    if ($galleryCount <= 0 || $totalImages <= 0 || $items === [])
        return;

    $selectedGalleryId = max(0, (int) ($summary['selected_gallery_id'] ?? 0));
    $summaryLabel = t(
        'smart_gallery.source_summary',
        '{count} photos from {galleries} source galleries',
        ['count' => $totalImages, 'galleries' => $galleryCount],
    );
    $selectedTitle = '';
    foreach ($items as $item) {
        if (!empty($item['selected'])) {
            $selectedTitle = trim(
                (string) (
                    $item['breadcrumb_compact']
                    ?? $item['breadcrumb']
                    ?? $item['title']
                    ?? ''
                ),
            );
            break;
        }
    }

    echo
        '<details class="smart-gallery-source-summary"'
            . ($selectedGalleryId > 0 ? ' open' : '')
            . '>';
    echo '<summary><span>' . e($summaryLabel) . '</span>';
    if ($selectedTitle !== '') {
        echo
            '<span class="smart-gallery-source-summary-active">'
                . e(t('smart_gallery.source_filter_active', 'Source: {title}', [
                    'title' => $selectedTitle,
                ]))
                . '</span>';
    }
    echo '</summary>';
    echo
        '<nav class="smart-gallery-source-filter-list" aria-label="'
            . e(t(
                'smart_gallery.source_filter_label',
                'Filter Smart Gallery by source gallery',
            ))
            . '">';

    $clearUrl = trim((string) ($summary['clear_url'] ?? ''));
    if ($clearUrl !== '') {
        echo
            '<a class="smart-gallery-source-filter-chip'
                . ($selectedGalleryId <= 0 ? ' is-active' : '')
                . '" href="'
                . e($clearUrl)
                . '"'
                . ($selectedGalleryId <= 0 ? ' aria-current="page"' : '')
                . '>';
        echo
            '<span>'
                . e(t('smart_gallery.source_filter_all', 'All sources'))
                . '</span><strong>'
                . $totalImages
                . '</strong></a>';
    }

    foreach ($items as $item) {
        $galleryId = max(0, (int) ($item['gallery_id'] ?? 0));
        $title = trim((string) ($item['title'] ?? ''));
        $sourcePath = trim(
            (string) (
                $item['breadcrumb_compact']
                ?? $item['breadcrumb']
                ?? $title
            ),
        );
        $sourceFullPath = trim((string) ($item['breadcrumb'] ?? $sourcePath));
        $filterUrl = trim((string) ($item['filter_url'] ?? ''));
        $sourceUrl = trim((string) ($item['source_url'] ?? ''));
        $imageCount = max(0, (int) ($item['image_count'] ?? 0));
        if (
            $galleryId <= 0
            || $sourcePath === ''
            || $filterUrl === ''
            || $imageCount <= 0
        )
            continue;

        $selected = !empty($item['selected']);
        echo '<span class="smart-gallery-source-filter-entry">';
        echo
            '<a class="smart-gallery-source-filter-chip'
                . ($selected ? ' is-active' : '')
                . '" href="'
                . e($filterUrl)
                . '"'
                . ($selected ? ' aria-current="page"' : '')
                . ' aria-label="'
                . e(t(
                    'smart_gallery.source_filter_one',
                    'Filter by source gallery: {title}',
                    ['title' => $sourceFullPath],
                ))
                . '" title="'
                . e($sourceFullPath)
                . '">';
        echo
            '<span>'
                . e($sourcePath)
                . '</span><strong>'
                . $imageCount
                . '</strong></a>';
        if ($sourceUrl !== '') {
            echo
                '<a class="smart-gallery-source-filter-origin" href="'
                    . e($sourceUrl)
                    . '" aria-label="'
                    . e(t(
                        'smart_gallery.source_open_gallery',
                        'Open source gallery: {title}',
                        ['title' => $sourceFullPath],
                    ))
                    . '" title="'
                    . e(t(
                        'smart_gallery.source_open_gallery',
                        'Open source gallery: {title}',
                        ['title' => $sourceFullPath],
                    ))
                    . '">&#8599;</a>';
        }
        echo '</span>';
    }

    echo '</nav></details>';
}

/**
 * Render a published Smart Gallery with shared hero applets and photo controls.
 * @param array{title?:string,description?:string,total?:int,
 *     breadcrumbs?:array{aria_label?:string,style_class?:string,
 *     items?:list<array{label:string,url:?string,current:bool}>},
 *     download?:array{id:int,action_url?:string,capability:string,
 *     start_url:string,label:string}|null,map_available?:bool,map_url?:string,
 *     source_summary?:array{gallery_count?:int,total_images?:int,
 *     selected_gallery_id?:int,selected_valid?:bool,clear_url?:string,
 *     items?:list<array{gallery_id:int,title:string,breadcrumb:string,
 *     breadcrumb_compact:string,source_url:string,image_count:int,
 *     selected:bool,filter_url?:string}>},pagination_html?:string,
 *     lightbox_enabled?:bool,lightbox_endpoint?:string,
 *     description_overlay_defaults?:array<string,bool|int|string>,
 *     lightbox_browsing_mode?:string,lightbox_html?:string,media_html?:string,
 *     presentation_url?:string,presentation_music?:bool,presentation_csrf?:string,
 *     cards?:array{grid_class?:string,cards?:list<array{attributes_html?:string,
 *     favourite_attribute_html?:string,url?:string,thumbnail_html?:string,
 *     favourite_html?:string,collection_html?:string,vote_html?:string,
 *     source_gallery?:array{title:string,url:string,breadcrumb?:string,
 *     breadcrumb_compact?:string}|null,metadata_visible?:bool,title?:string,
 *     description?:string,tags_html?:string}>}} $viewModel Authorized page,
 *     source provenance and prepared card/attachment markup.
 * @return void Emit the public hero, playlist, image grid and existing viewer.
 */
function view_render_public_smart_gallery(array $viewModel): void
{
    render_header((string) ($viewModel['title'] ?? ''));
    view_render_breadcrumbs((array) ($viewModel['breadcrumbs'] ?? []));
    echo
        "\n\n            <!-- HERO BAR -->\n"
            . '            <section class="hero">'
            . "\n                " . '<div class="hero-topbar">'
            . "\n                    " . '<div class="hero-primary"><div><p class="admin-kicker">'
            . e(t('smart_gallery.public_kicker', 'Smart Gallery'))
            . "</p>\n                        <h1>"
            . e((string) ($viewModel['title'] ?? ''))
            . '</h1>'
                . "\n                        " . '<p class="muted">'
            . e(t('smart_gallery.dynamic_count', '{count} matching images', [
                'count' => (int) ($viewModel['total'] ?? 0),
            ]))
            . '</p></div></div>'
            . "\n                    " . '<div class="hero-meta"><div class="hero-actions"'
            . "\n                            " . 'aria-label="'
            . e(t('gallery.actions', 'Gallery actions'))
            . '">';
    $mediaCounts = (array) ($viewModel['media_counts'] ?? []);
    if (
        (int) ($mediaCounts['pdf'] ?? 0) > 0
        || (int) ($mediaCounts['music'] ?? 0) > 0
    ) {
        echo "\n                            " . '<div class="gallery-hero-media-counts">';
        view_render_gallery_media_count_badges($mediaCounts, true);
        echo '</div>';
    }
    $download = $viewModel['download'] ?? null;
    if (is_array($download)) {
        echo
            "\n                            " . '<form class="public-download-legacy-form" method="post" action="'
                . e((string) ($download['action_url'] ?? ''))
                . '"><input type="hidden" name="id" value="'
                . (int) ($download['id'] ?? 0)
                . '"><input type="hidden" name="capability" value="'
                . e((string) ($download['capability'] ?? ''))
                . '"><button type="submit" class="button hero-icon-button hero-download-button"'
                    . "\n                        " . 'data-gallery-download data-gallery-download-start-url="'
                . e((string) ($download['start_url'] ?? ''))
                . '"'
                    . "\n                        " . 'data-gallery-download-title="'
                . e((string) ($viewModel['title'] ?? ''))
                . '"'
                    . "\n                        " . 'aria-label="'
                . e((string) ($download['label'] ?? ''))
                . '" title="'
                . e((string) ($download['label'] ?? ''))
                . '">' . view_admin_menu_icon('save') . '<span class="visually-hidden">'
                . e((string) ($download['label'] ?? ''))
                . '</span></button></form>';
    }
    if (
        !empty($viewModel['map_available'])
        && trim((string) ($viewModel['map_url'] ?? '')) !== ''
    ) {
        $mapLabel = t('smart_gallery.show_map', 'Show Smart Gallery map');
        echo
            '<button type="button" class="button secondary hero-icon-button smart-gallery-map-button"'
                . "\n                        " . 'data-gallery-map-url="'
                . e((string) $viewModel['map_url'])
                . '"'
                    . "\n                        " . 'data-gallery-map-title="'
                . e((string) ($viewModel['title'] ?? ''))
                . '"'
                    . "\n                        " . 'aria-label="'
                . e($mapLabel)
                . '" title="'
                . e($mapLabel)
                . '"><span aria-hidden="true">&#128205;</span><span class="visually-hidden">'
                . e($mapLabel)
                . '</span></button>';
    }
    echo '</div></div></div>';
    $description = (string) ($viewModel['description'] ?? '');
    view_render_gallery_media_hero([
        // Preserve Smart descriptions as escaped plain text while physical
        // galleries retain their own existing rich-description formatter.
        'description_html' => trim($description) !== ''
            ? '<p>' . e($description) . '</p>'
            : '',
        'media_html' => (string) ($viewModel['media_html'] ?? ''),
        'presentation_url' => (string) ($viewModel['presentation_url'] ?? ''),
        'presentation_music' => !empty($viewModel['presentation_music']),
        'presentation_csrf' => (string) ($viewModel['presentation_csrf'] ?? ''),
    ]);
    echo "\n            </section>";

    $smartGalleryId = (int) ($viewModel['smart_gallery_id'] ?? 0);
    echo "\n            " . '<div data-smart-gallery-query data-smart-gallery-id="'
        . $smartGalleryId
        . '">'
            . "\n                " . '<div data-smart-gallery-results data-smart-gallery-id="'
        . $smartGalleryId
        . '">';
    view_render_smart_gallery_source_summary(
        (array) ($viewModel['source_summary'] ?? []),
    );
    echo (string) ($viewModel['pagination_html'] ?? '');
    if (!empty($viewModel['lightbox_enabled'])) {
        echo
            "\n                    " . '<div data-lightbox-config data-lightbox-endpoint="'
                . e((string) ($viewModel['lightbox_endpoint'] ?? ''))
                . '"'
                    . "\n                        " . 'data-lightbox-total="'
                . (int) ($viewModel['total'] ?? 0)
                . '"'
                    . "\n                        " . 'data-lightbox-window-size="60"'
                    . "\n                        " . 'data-lightbox-browsing-mode="'
                . e((string) ($viewModel['lightbox_browsing_mode'] ?? ''))
                . '"'
                    . "\n                        " . 'data-lightbox-maps-enabled="'
                . (!empty($viewModel['map_available']) ? '1' : '0')
                . '"'
                    . "\n                        " . 'data-lightbox-gallery-map-url="'
                . e((string) ($viewModel['map_url'] ?? ''))
                . '"'
                    . "\n                        " . 'data-lightbox-gallery-map-title="'
                . e((string) ($viewModel['title'] ?? ''))
                . '"'
                . view_lightbox_context_data_attributes($viewModel)
                . '>';
    }
    view_render_smart_gallery_image_cards((array) ($viewModel['cards'] ?? []));
    if (!empty($viewModel['lightbox_enabled'])) {
        echo '</div>';
    }
    echo (string) ($viewModel['pagination_html'] ?? '');
    echo '</div></div>';
    view_render_quick_photo_tag_popover($viewModel);
    echo (string) ($viewModel['lightbox_html'] ?? '');
    if (is_array($download)) {
        view_render_gallery_download_dialog();
    }
}
