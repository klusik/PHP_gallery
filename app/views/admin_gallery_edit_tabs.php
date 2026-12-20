<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_gallery_edit_tabs.php
 * Module Type: View
 *
 * Purpose:
 *   Renders narrow presentation fragments used by the Admin gallery editor tabs.
 *
 * Responsibilities:
 *   - Render the Media tab fields from controller-prepared presentation data
 *   - Render the upload API manager action without leaking markup into controllers
 *   - Keep gallery-editor tab presentation free of request, persistence, and policy lookups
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
 *   - Dynamic HTML fragments passed by controllers must already come from trusted project renderers.
 *   - Do not read request globals or call models/services from this view.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Render the editable Media-tab field group.
 *
 * @param array{labels:array<string,string>,cover_options_html:string,cover_multi_count:int,cover_automatic_selected:bool,cover_legacy_selected:bool,cover_automatic_available:bool,branding_fields_html:string,cover_asset_schema_ready:bool,background_source_schema_ready:bool,settings_form_id:string,background_source?:string|null} $viewModel Controller-prepared cover state, localized labels, form association, and trusted option/branding fragments.
 * @return void Emit Media controls and their compact help disclosures.
 */
function view_render_admin_gallery_media_fields(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $coverOptionsHtml = (string) ($viewModel['cover_options_html'] ?? '');
    $coverMultiCount = (int) ($viewModel['cover_multi_count'] ?? 0);
    $coverMultiOption = $coverMultiCount > 0
        ? '<option value="multi" selected>'
        . e((string) ($labels['cover_multi_selected'] ?? 'Selected photos'))
        . '</option>'
        : '';
    $coverAutomaticSelected = !empty($viewModel['cover_automatic_selected'])
        ? ' selected'
        : '';
    $coverLegacySelected = !empty($viewModel['cover_legacy_selected'])
        ? ' selected'
        : '';
    $coverAutomaticOption = !empty($viewModel['cover_automatic_available'])
        ? '<option value="automatic"'
        . $coverAutomaticSelected
        . '>'
        . e((string) ($labels['automatic'] ?? 'Automatic (2 photos)'))
        . '</option>'
        : '';
    $brandingFieldsHtml = (string) ($viewModel['branding_fields_html'] ?? '');
    $coverAssetSchemaReady = (bool) (
        $viewModel['cover_asset_schema_ready'] ?? false
    );
    $backgroundSourceSchemaReady = (bool) (
        $viewModel['background_source_schema_ready'] ?? false
    );
    $backgroundSource = $viewModel['background_source'] ?? null;
    $formAttribute = ' form="' . e($viewModel['settings_form_id']) . '"';

    $mediaTitle = (string) (
        $labels['media_title'] ?? t(
            'admin.gallery_editor.media_title',
            'Thumbnail, branding, and background',
        )
    );
    $mediaHelp = (string) (
        $labels['media_help'] ?? t(
            'admin.gallery_editor.media_help',
            'Optional visual assets override theme fallbacks only for this gallery.',
        )
    );
    echo
        '<div class="admin-gallery-media-heading"><div><p class="admin-kicker">'
            . e(t('admin.gallery_editor.media_kicker', 'Media'))
            . '</p><h2>'
            . e($mediaTitle)
            . '</h2></div>';
    view_render_admin_gallery_display_help($mediaTitle, $mediaHelp);
    echo '</div>';

    echo '<div class="admin-edit-card-grid admin-gallery-media-workspace">';
    $coverHelp = (string) (
        $labels['cover_auto_help']
        ?? 'Automatic selects up to two pictures from this gallery or its subgalleries.'
    );
    echo
        '<section class="admin-edit-card admin-gallery-media-card admin-gallery-media-cover ui-surface ui-surface--translucent" aria-label="'
            . e((string) ($labels['title_picture'] ?? 'Title picture'))
            . '"><div class="admin-gallery-media-field"><label class="ui-field"><span class="ui-field__label">'
            . e((string) ($labels['title_picture'] ?? 'Title picture'))
            . '</span><select class="ui-field__control" name="cover_image_id"'
            . $formAttribute
            . '><option value="0"'
            . $coverLegacySelected
            . '>'
            . e(
                (string) (
                    $labels['cover_legacy']
                    ?? 'Default (original gallery behavior)'
                ),
            )
            . '</option>'
            . $coverAutomaticOption
            . $coverMultiOption
            . $coverOptionsHtml
            . '</select></label>';
    view_render_admin_gallery_display_help(
        (string) ($labels['title_picture'] ?? 'Title picture'),
        $coverHelp,
    );
    echo '</div>';
    if ($coverAssetSchemaReady) {
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(
                    (string) (
                        $labels['upload_gallery_thumbnail']
                        ?? 'Upload gallery thumbnail'
                    ),
                )
                . '</span><input class="ui-field__control" type="file" name="cover_upload"'
                . $formAttribute
                . ' accept="image/*"><span class="ui-field__description">'
                . e(
                    (string) (
                        $labels['gallery_thumbnail_upload_help']
                        ?? 'This is stored separately from gallery images.'
                    ),
                )
                . '</span></label>';
    } else {
        echo
            '<p class="muted">'
                . e(
                    (string) (
                        $labels['gallery_thumbnail_migration_hidden']
                        ?? 'Uploadable gallery thumbnails will be available after the gallery thumbnail migration is applied.'
                    ),
                )
                . '</p>';
    }
    echo '</section>';

    echo
        '<section class="admin-edit-card admin-gallery-media-card admin-gallery-media-branding ui-surface ui-surface--translucent" aria-label="'
            . e(t('admin.gallery_editor.gallery_branding', 'Gallery branding'))
            . '">'
            . $brandingFieldsHtml
            . '</section>';

    echo
        '<section class="admin-edit-card admin-gallery-media-card admin-gallery-media-background ui-surface ui-surface--translucent" aria-label="'
            . e((string) ($labels['background_source'] ?? 'Background source'))
            . '">';
    if ($backgroundSourceSchemaReady) {
        echo
            '<div class="admin-gallery-media-field"><label class="ui-field"><span class="ui-field__label">'
                . e(
                    (string) (
                        $labels['background_source'] ?? 'Background source'
                    ),
                )
                . '</span><select class="ui-field__control" name="background_source"'
                . $formAttribute
                . '>';
        echo
            '<option value=""'
                . ($backgroundSource === null ? ' selected' : '')
                . '>'
                . e(
                    (string) (
                        $labels['use_theme_background']
                        ?? 'Use theme background'
                    ),
                )
                . '</option>';
        echo
            '<option value="upload"'
                . ($backgroundSource === 'upload' ? ' selected' : '')
                . '>'
                . e(
                    (string) (
                        $labels['upload_new_image'] ?? 'Upload new image'
                    ),
                )
                . '</option>';
        echo
            '<option value="existing"'
                . ($backgroundSource === 'existing' ? ' selected' : '')
                . '>'
                . e(
                    (string) (
                        $labels['pick_existing_gallery_images']
                        ?? 'Pick from existing gallery images'
                    ),
                )
                . '</option>';
        echo
            '<option value="collage"'
                . ($backgroundSource === 'collage' ? ' selected' : '')
                . '>'
                . e(
                    (string) (
                        $labels['generate_collage_public']
                        ?? 'Generate collage from public galleries'
                    ),
                )
                . '</option>';
        $backgroundHelp = (string) (
            $labels['background_source_help']
            ?? 'If unset, the gallery inherits the Theme background.'
        );
        echo '</select></label>';
        view_render_admin_gallery_display_help(
            (string) ($labels['background_source'] ?? 'Background source'),
            $backgroundHelp,
        );
        echo '</div>';
    } else {
        echo
            '<p class="muted">'
                . e(
                    (string) (
                        $labels['background_migration_hidden']
                        ?? 'Background source selection will be available after the background migration is applied.'
                    ),
                )
                . '</p>';
    }
    echo '</section></div>';
}

/**
 * Render the Admin upload API manager shortcut.
 *
 * @param array{href?:string,label?:string} $viewModel Prepared URL and label.
 * @return void Renders the API manager shortcut link.
 */
function view_render_admin_upload_automation_manager_action(array $viewModel): void
{
    echo
        '<div class="admin-upload-automation-actions"><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['href'] ?? ''))
            . '">'
            . e((string) ($viewModel['label'] ?? 'Open API manager'))
            . '</a></div>';
}

/**
 * Render the editable Access-tab field group.
 *
 * @param array<string, mixed> $viewModel Controller-prepared access state, labels,
 *     trusted option fragments, publication_state (available/missing/unknown),
 *     scheduled_publish_value (UTC datetime-local string),
 *     scheduled_publish_label (UTC SQL timestamp) and publication_unlisted flag.
 * @return void Render the access fields.
 */
function view_render_admin_gallery_access_fields(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $accessReady = (bool) ($viewModel['access_ready'] ?? false);
    $shareTokenReady = (bool) ($viewModel['share_token_ready'] ?? false);
    $hasPassword = (bool) ($viewModel['has_password'] ?? false);
    $hasShareTokenHash = (bool) ($viewModel['has_share_token_hash'] ?? false);
    $currentAccessType = (string) (
        $viewModel['current_access_type'] ?? 'normal'
    );
    $shareUrl = $viewModel['share_url'] ?? null;
    $shareLabel = $viewModel['share_label'] ?? null;
    $shareUnavailableMessage = $viewModel['share_unavailable_message'] ?? null;
    $shareStorageMessage = (string) ($viewModel['share_storage_message'] ?? '');
    $accessUnavailableMessage =
        $viewModel['access_unavailable_message'] ?? null;
    $nsfwState = (string) ($viewModel['nsfw_state'] ?? 'missing');

    $helpLabel = t(
        'admin.gallery_editor.access_help_label',
        'About visibility and protection',
    );
    echo '<div class="admin-access-compact">';
    echo
        '<section class="admin-access-protection ui-surface ui-surface--translucent" aria-label="'
            . e($helpLabel)
            . '">';
    echo '<div class="admin-access-main">';
    echo
        '<div class="admin-access-field"><label class="ui-field"><span class="ui-field__label">'
            . e((string) ($labels['visibility'] ?? 'Visibility'))
            . '</span><select class="ui-field__control" name="visibility">'
            . (string) ($viewModel['visibility_options_html'] ?? '')
            . '</select></label>';
    if (!empty($viewModel['publication_unlisted'])) {
        echo '<small class="ui-field__description admin-access-field-status">'
            . e(t('publication.unlisted')) . '</small>';
    }
    echo '</div><div class="admin-access-field admin-access-publication">';
    if (($viewModel['publication_state'] ?? '') === 'available') {
        echo '<label class="ui-field"><span class="ui-field__label admin-access-field-title">'
            . e(t('publication.schedule')) . '</span>'
            . '<input class="ui-field__control" name="scheduled_publish_at" type="datetime-local"'
            . ' data-publication-utc-time'
            . ' data-local-help="'
            . e(t('publication.local_help') . ' ' . t('publication.listing_help'))
            . '"'
            . ' data-local-invalid="' . e(t('publication.local_invalid')) . '"'
            . ' value="' . e((string) ($viewModel['scheduled_publish_value'] ?? ''))
            . '" aria-describedby="gallery-publication-help">'
            . '<small data-publication-timezone>UTC</small></label>';
    } else {
        echo '<small class="muted">' . e(t('publication.unavailable')) . '</small>';
    }
    if (!empty($viewModel['scheduled_publish_label'])) {
        echo '<small class="ui-feedback" data-ui-state="info" role="status">'
            . e(t('publication.pending', null, [
                'time' => (string) $viewModel['scheduled_publish_label'] . ' UTC',
            ])) . '</small>';
    }
    echo '<details class="ui-help admin-gallery-media-help" data-gallery-media-widget>'
        . '<summary class="ui-help__trigger" aria-controls="gallery-publication-help" aria-label="' . e(t('publication.schedule'))
        . '">?</summary>'
        . '<div class="ui-help__panel" id="gallery-publication-help" data-gallery-media-panel>'
        . e(t('publication.help')) . '</div></details></div>';
    if ($accessReady) {
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e((string) ($labels['password_lock'] ?? 'Password lock'))
                . '</span><select class="ui-field__control" name="access_type"><option value="normal"'
                . ($currentAccessType === 'normal' ? ' selected' : '')
                . '>'
                . e((string) ($labels['no_password'] ?? 'No password'))
                . '</option><option value="password"'
                . ($currentAccessType === 'password' ? ' selected' : '')
                . '>'
                . e(
                    (string) (
                        $labels['require_password'] ?? 'Require password'
                    ),
                )
                . '</option></select></label>';
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(
                    (string) (
                        $labels['new_gallery_password']
                        ?? 'New gallery password'
                    ),
                )
                . '</span><input class="ui-field__control" name="access_password" type="password" autocomplete="new-password" placeholder="'
                . e(
                    (string) (
                        $labels['keep_password_help']
                        ?? 'Leave empty to keep the current gallery password.'
                    ),
                )
                . '"></label>';
    }
    echo '</div><div class="admin-access-inline-options">';
    if ($accessReady && $hasPassword) {
        echo
            '<label class="checkbox-label"><input type="checkbox" name="clear_access_password" value="1"> '
                . e(
                    (string) (
                        $labels['clear_password']
                        ?? 'Clear current gallery password'
                    ),
                )
                . '</label>';
    }
    if ($nsfwState === 'available') {
        echo
            '<input type="hidden" name="nsfw_field_present" value="1"><label class="checkbox-label"><input class="ui-switch" type="checkbox" name="nsfw_enabled" value="1"'
                . (
                    (bool) ($viewModel['nsfw_enabled'] ?? false)
                        ? ' checked'
                        : ''
                )
                . '> '
                . e((string) ($labels['mark_nsfw'] ?? 'Mark as NSFW / 18+'))
                . '</label>';
    }
    echo
        '<details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-controls="gallery-access-help" aria-label="'
            . e($helpLabel)
            . '" title="'
            . e($helpLabel)
            . '">?</summary><div class="ui-help__panel" id="gallery-access-help" data-gallery-media-panel><p>'
            . e((string) ($labels['visibility_help'] ?? ''))
            . '</p><p>'
            . e((string) ($labels['password_lock_help'] ?? ''))
            . '</p>';
    if ($nsfwState === 'available') {
        echo '<p>' . e((string) ($labels['nsfw_help'] ?? '')) . '</p>';
    }
    echo '<p>' . e((string) ($labels['non_expiring_link_help'] ?? '')) . '</p>';
    if ($shareStorageMessage !== '') {
        echo '<p>' . e($shareStorageMessage) . '</p>';
    }
    echo '</div></details></div></section>';
    if (
        !$accessReady
        && is_string($accessUnavailableMessage)
        && $accessUnavailableMessage !== ''
    ) {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
            . e($accessUnavailableMessage) . '</div>';
    }
    if ($nsfwState !== 'available') {
        echo
            '<div class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
                . e(
                    (string) (
                        $labels[$nsfwState === 'unknown'
                            ? 'nsfw_inspection_failed'
                            : 'nsfw_migration_hidden'] ?? ''
                    ),
                )
                . '</div>';
    }

    if ($accessReady) {
        echo
            '<section class="admin-access-share ui-surface ui-surface--translucent" aria-label="'
                . e(
                    (string) (
                        $labels['share_link_expiry'] ?? 'Share link expiry'
                    ),
                )
                . '"><div class="admin-access-share-row"><label class="ui-field"><span class="ui-field__label">'
                . e(
                    (string) (
                        $labels['share_link_expiry'] ?? 'Share link expiry'
                    ),
                )
                . '</span><input class="ui-field__control" name="access_token_expires_at" type="datetime-local" value="'
                . e((string) ($viewModel['share_expiry_value'] ?? ''))
                . '"></label><div class="admin-access-share-actions">';
        if ($shareTokenReady) {
            echo
                '<button type="submit" class="ui-button ui-button--secondary" name="access_action" value="generate_link">'
                    . e(
                        (string) (
                            $labels['generate_regenerate_share_link']
                            ?? 'Generate/regenerate share link'
                        ),
                    )
                    . '</button>';
        }
        if ($hasShareTokenHash) {
            echo
                '<button type="submit" class="ui-button ui-button--danger" name="access_action" value="revoke_link">'
                    . e(
                        (string) (
                            $labels['revoke_share_link'] ?? 'Revoke share link'
                        ),
                    )
                    . '</button>';
        }
        echo '</div></div>';
        if (
            is_string($shareUrl)
            && $shareUrl !== ''
            && is_string($shareLabel)
            && $shareLabel !== ''
        ) {
            echo
                '<label class="admin-access-share-url ui-field"><span class="ui-field__label">'
                    . e($shareLabel)
                    . '</span><input class="ui-field__control" readonly value="'
                    . e($shareUrl)
                    . '"></label>';
        } elseif (
            is_string($shareUnavailableMessage)
            && $shareUnavailableMessage !== ''
        ) {
            echo '<p class="muted">' . e($shareUnavailableMessage) . '</p>';
        } else {
            echo
                '<p class="muted admin-access-share-empty">'
                    . e(
                        (string) (
                            $labels['no_active_share_link']
                            ?? 'No share link is active.'
                        ),
                    )
                    . '</p>';
        }
        if (!$shareTokenReady && $shareStorageMessage !== '') {
            echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
                . e($shareStorageMessage) . '</div>';
        }
        echo '</section>';
    }
    echo '</div>';
}

/**
 * Render compact gallery context and secondary shortcuts above the editor tabs.
 *
 * @param array<string, mixed> $viewModel Controller-prepared gallery title, summary cards, labels, and action links.
 * @return void Emits native disclosure menus that also work without JavaScript.
 * @author Rudolf Klusal
 */
function view_render_admin_gallery_overview(array $viewModel): void
{
    $hero = (array) ($viewModel['hero'] ?? []);
    $metrics = (array) ($viewModel['metrics'] ?? []);
    $actions = (array) ($hero['actions'] ?? []);
    $summaryLabel = (string) ($viewModel['summary_label'] ?? 'Gallery summary');
    $actionsLabel = (string) ($hero['actions_aria_label'] ?? 'Gallery actions');

    echo
        '<header class="admin-workspace-header admin-edit-gallery-hero admin-gallery-editor-overview"><h1>'
            . e((string) ($hero['title'] ?? ''))
            . '</h1><div class="admin-gallery-editor-menus admin-hero-actions">';
    if ($actions !== []) {
        echo
            '<details class="admin-gallery-editor-menu ui-disclosure"><summary class="ui-disclosure__summary">'
                . e($actionsLabel)
                . '</summary><nav class="admin-gallery-editor-popover admin-gallery-editor-action-list ui-surface ui-surface--elevated" aria-label="'
                . e($actionsLabel)
                . '">';
        foreach ($actions as $action) {
            if (is_array($action)) {
                echo view_admin_ui_action_link_html($action);
            }
        }
        echo '</nav></details>';
    }
    if ($metrics !== []) {
        echo
            '<details class="admin-gallery-editor-menu admin-gallery-editor-context ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-controls="gallery-editor-context" aria-label="'
                . e($summaryLabel)
                . '" title="'
                . e($summaryLabel)
                . '">?</summary><div class="ui-help__panel" id="gallery-editor-context" data-gallery-media-panel>';
        view_render_admin_metric_grid(
            $metrics,
            'admin-metric-grid admin-edit-gallery-summary',
            $summaryLabel,
        );
        echo '</div></details>';
    }
    echo '</div></header>';
}

/**
 * Keep gallery saving beside the sticky section navigation on every tab.
 * @param list<array{id:string,label?:string,badge?:int,disabled?:bool}> $tabs
 *     Controller-prepared editor sections and counts.
 * @param string $activeId Selected main section.
 * @param int $galleryId Authorized gallery whose settings form owns Save.
 * @return void Emit the existing tabs and a natively associated submit button.
 */
function view_render_admin_gallery_editor_tabs(
    array $tabs,
    string $activeId,
    int $galleryId,
): void {
    ob_start();
    view_render_admin_tabs($tabs, $activeId);
    $tabsHtml = (string) ob_get_clean();
    $saveLabel = t('admin.gallery_editor.save_gallery', 'Save gallery');
    $saveHtml = '<button type="submit" class="admin-gallery-top-save ui-button ui-button--quiet"'
        . ' form="admin-gallery-settings-' . $galleryId . '" title="'
        . e($saveLabel) . '" aria-label="' . e($saveLabel) . '">'
        . view_music_control_icon('save') . '<span>'
        . e(t('admin.common.save', 'Save')) . '</span></button>';
    echo str_replace('</nav>', $saveHtml . '</nav>', $tabsHtml);
}

/**
 * Render the Identity tab from controller-prepared presentation data.
 *
 * @param array{active?:bool,gallery:array{title?:string,description?:string,
 *     slug?:string,sort_order?:int},labels?:array<string,string>,
 *     folder_name?:string,tags?:string,tag_suggestions_attribute?:string,
 *     date_fields_html?:string,description_hint_html?:string,
 *     localization_html?:string,source_language_html?:string,
 *     simbrief_html?:string,openai_html?:string,parent_picker_html?:string,parent_picker_id?:string,
 *     tag_datalist_html?:string,smart_attachments?:array{metadata_ready:bool,
 *     migration_notice_html:string,definitions:list<array{id:int,title:string,
 *     edit_url:string,visibility_state:string,assigned:bool,placement:string,
 *     placement_order:int,relationship_valid:bool}>,create_url:string,
 *     labels:array<string,string>}|null} $viewModel Prepared values and trusted
 *     date, localization, parent picker and optional-feature fragments.
 * @return void Emits Identity fields and the controller-prepared parent picker fragment.
 * @author Rudolf Klusal
 */
function view_render_admin_gallery_identity_tab(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $gallery = (array) ($viewModel['gallery'] ?? []);
    $smartAttachments = $viewModel['smart_attachments'] ?? null;

    ob_start();
    echo '<div class="admin-edit-card-grid admin-gallery-identity-layout">';
    echo
        '<div class="ui-surface ui-surface--subtle admin-edit-card is-wide admin-gallery-identity-card" data-content-localization><div class="admin-gallery-identity-text"><div class="admin-gallery-identity-title"><div class="admin-gallery-identity-title-heading"><label class="ui-field__label" for="admin-gallery-title">'
            . e((string) ($labels['title'] ?? 'Title'))
            . '</label>'
            . (string) ($viewModel['source_language_html'] ?? '')
            . '</div><input class="ui-field__control" id="admin-gallery-title" name="title" value="'
            . e((string) ($gallery['title'] ?? ''))
            . '" autocomplete="off" required></div>';
    echo
        '<div class="admin-editor-description-field ui-field"><label class="ui-field__label" for="admin-gallery-description">'
            . e((string) ($labels['description'] ?? 'Description'))
            . '</label><textarea class="ui-field__control" id="admin-gallery-description"'
            . ' name="description" rows="4" data-gallery-description-textarea data-openai-description-textarea>'
            . e((string) ($gallery['description'] ?? ''))
            . '</textarea>';
    echo (string) ($viewModel['description_hint_html'] ?? '') . '</div>';
    echo
        '<div class="ui-field admin-gallery-identity-tags"><label class="ui-field__label" for="admin-gallery-tags">'
            . e((string) ($labels['tags'] ?? 'Tags'))
            . '</label><input class="ui-field__control" id="admin-gallery-tags" name="tags" value="'
            . e((string) ($viewModel['tags'] ?? ''))
            . '" list="tag-suggestions" aria-describedby="admin-gallery-tags-hint" data-tag-input'
            . (string) ($viewModel['tag_suggestions_attribute'] ?? '')
            . '><span class="ui-field__description" id="admin-gallery-tags-hint">'
            . e((string) ($labels['tags_help'] ?? ''))
            . '</span></div></div>';
    echo
        '<div class="admin-gallery-identity-tools"><div class="admin-editor-date">'
            . (string) ($viewModel['date_fields_html'] ?? '')
            . '</div><div class="admin-gallery-identity-simbrief">'
            . (string) ($viewModel['simbrief_html'] ?? '');
    echo '</div></div>';
    echo
        '<div class="admin-gallery-identity-language">'
            . (string) ($viewModel['localization_html'] ?? '')
            . '</div></div>';

    if (is_array($smartAttachments)) {
        view_render_admin_gallery_smart_attachments($smartAttachments);
    }

    $advancedSummary = trim((string) ($gallery['slug'] ?? ''));
    $folderSummary = trim((string) ($viewModel['folder_name'] ?? ''));
    if ($folderSummary !== '' && $folderSummary !== $advancedSummary) {
        $advancedSummary .=
            ($advancedSummary !== '' ? ' · ' : '') . $folderSummary;
    }
    echo
        '<details class="ui-disclosure admin-gallery-advanced-settings"><summary class="ui-disclosure__summary">'
            . e(t(
                'admin.gallery_editor.advanced_settings',
                'Advanced gallery settings',
            ))
            . (
                $advancedSummary !== ''
                    ? ' <span class="muted admin-gallery-advanced-summary">'
                    . e($advancedSummary)
                    . '</span>'
                    : ''
            )
            . '</summary><div class="ui-disclosure__body admin-edit-card-grid">';
    echo (string) ($viewModel['openai_html'] ?? '');
    echo
        '<div class="admin-edit-card admin-gallery-advanced-identity ui-surface ui-surface--flat"><label class="ui-field"><span class="ui-field__label">'
            . e((string) ($labels['slug'] ?? 'Slug'))
            . '</span><input class="ui-field__control" name="slug" value="'
            . e((string) ($gallery['slug'] ?? ''))
            . '" autocomplete="off" required aria-describedby="admin-gallery-slug-help"><span class="ui-field__description" id="admin-gallery-slug-help">'
            . e((string) ($labels['slug_help'] ?? ''))
            . '</span></label><label class="ui-field"><span class="ui-field__label">'
            . e((string) ($labels['folder_name'] ?? 'Folder name'))
            . '</span><input class="ui-field__control" name="folder_name" value="'
            . e((string) ($viewModel['folder_name'] ?? ''))
            . '" autocomplete="off" readonly aria-describedby="admin-gallery-folder-help"><span class="ui-field__description" id="admin-gallery-folder-help">'
            . e((string) ($labels['folder_rename_help'] ?? ''))
            . '</span></label></div>';
    echo
        '<div class="admin-edit-card admin-gallery-advanced-placement ui-surface ui-surface--flat"><div class="admin-gallery-advanced-parent ui-field"><label class="ui-field__label" for="'
            . e((string) ($viewModel['parent_picker_id'] ?? '')) . '">'
            . e((string) ($labels['parent_gallery'] ?? 'Parent gallery'))
            . '</label>'
            . (string) ($viewModel['parent_picker_html'] ?? '')
            . '</div><label class="ui-field"><span class="ui-field__label">'
            . e((string) ($labels['sort_order'] ?? 'Sort order'))
            . '</span><input class="ui-field__control" name="sort_order" type="number" value="'
            . (int) ($gallery['sort_order'] ?? 0)
            . '"></label></div>';
    echo '</div></details></div>';
    echo (string) ($viewModel['tag_datalist_html'] ?? '');

    view_render_admin_tab_panel(
        'admin-edit-identity',
        (string) ob_get_clean(),
        (bool) ($viewModel['active'] ?? false),
        'admin-workspace--form ui-surface ui-surface--flat',
    );
}

/**
 * Render searchable attachment additions and editable attached rows.
 *
 * @param array{metadata_ready:bool,migration_notice_html:string,
 *     definitions:list<array{id:int,title:string,edit_url:string,
 *     visibility_state:string,assigned:bool,placement:string,
 *     placement_order:int,relationship_valid:bool}>,create_url:string,
 *     labels:array<string,string>} $viewModel Prepared rows, destinations,
 *     schema availability and localized labels.
 * @return void Emit staged fields inside the existing gallery save form.
 */
function view_render_admin_gallery_smart_attachments(array $viewModel): void
{
    $labels = $viewModel['labels'];
    $definitions = $viewModel['definitions'];
    $title = $labels['title'];
    echo '<section class="admin-edit-card is-wide admin-gallery-smart-attachments ui-surface ui-surface--translucent"'
        . ' data-smart-attachments><div class="admin-smart-attachment-heading">'
        . '<h3>' . e($title) . '</h3>';
    view_render_admin_gallery_display_help(
        $title,
        $labels['help'] . ' ' . $labels['order_help'] . ' ' . $labels['save_hint'],
    );
    echo '</div>';
    if (!$viewModel['metadata_ready']) {
        echo $viewModel['migration_notice_html'];
    } else {
        echo '<input type="hidden" name="smart_gallery_children_present" value="1">'
            . '<div data-smart-attachment-rows>';
        $attached = 0;
        foreach ($definitions as $definition) {
            if (!$definition['assigned']) {
                continue;
            }
            $attached++;
            view_render_admin_gallery_smart_attachment_row($definition, $labels);
        }
        echo '</div><p class="ui-feedback" data-ui-state="info" data-smart-attachment-empty'
            . ($attached > 0 ? ' hidden' : '') . '>'
            . e($labels['none_attached']) . '</p>';
        echo '<div class="admin-smart-attachment-actions">'
            . '<details class="admin-inline-help admin-smart-attachment-picker ui-disclosure ui-disclosure--popover"'
            . ' data-smart-attachment-picker><summary class="ui-disclosure__summary">'
            . '<span aria-hidden="true">+</span> ' . e($labels['add'])
            . '</summary><div class="admin-inline-help-content ui-surface ui-surface--translucent ui-surface--elevated">'
            . '<label class="ui-field"><span class="ui-field__label">' . e($labels['search']) . '</span>'
            . '<input class="ui-field__control" type="search" data-smart-attachment-search'
            . ' autocomplete="off"></label>'
            . '<div data-smart-attachment-results></div>'
            . '<p class="ui-feedback" data-ui-state="info" role="status" data-smart-attachment-status'
            . ' data-hint="' . e($labels['search_hint']) . '"'
            . ' data-empty="' . e($labels['no_matches']) . '"'
            . '>'
            . e($labels['search_hint']) . '</p></div></details>'
            . '<a class="ui-button ui-button--quiet" href="' . e($viewModel['create_url']) . '"'
            . ' target="_blank" rel="noopener">'
            . e($labels['create']) . ' <span aria-hidden="true">↗</span></a>'
            . '</div>';
        echo '<script type="application/json" data-smart-attachment-catalog>'
            . json_encode($definitions, JSON_HEX_TAG | JSON_HEX_AMP
                | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)
            . '</script><template data-smart-attachment-template>';
        view_render_admin_gallery_smart_attachment_row([
            'id' => 0, 'title' => '', 'edit_url' => '',
            'visibility_state' => '', 'assigned' => true,
            'placement' => 'bottom', 'placement_order' => 0,
            'relationship_valid' => true,
        ], $labels);
        echo '</template><noscript><details class="ui-disclosure"><summary class="ui-disclosure__summary">'
            . e($labels['add']) . '</summary><div class="ui-disclosure__body">';
        foreach ($definitions as $definition) {
            if (!$definition['assigned']) {
                view_render_admin_gallery_smart_attachment_row($definition, $labels);
            }
        }
        echo '</div></details></noscript>';
    }
    echo '</section>';
}

/**
 * Render one attachment's native selection, placement and order fields.
 *
 * @param array{id:int,title:string,edit_url:string,visibility_state:string,
 *     assigned:bool,placement:string,placement_order:int,
 *     relationship_valid:bool} $definition Prepared attachment or template row.
 * @param array<string,string> $labels Localized field and action labels.
 * @return void Emit fields preserving the server's existing attachment payload.
 */
function view_render_admin_gallery_smart_attachment_row(
    array $definition,
    array $labels,
): void {
    $id = $definition['id'];
    $name = 'smart_gallery_children[' . $id . ']';
    echo '<div class="admin-smart-attachment-row" data-smart-attachment-id="'
        . $id . '"><div class="admin-smart-attachment-name">'
        . '<label class="admin-smart-attachment-selection">'
        . '<input type="checkbox" name="' . $name . '[enabled]" value="1"'
        . ($definition['assigned'] ? ' checked' : '') . '>'
        . '<span>' . e($definition['title']) . '</span></label>'
        . '<a class="ui-button ui-button--quiet" data-smart-attachment-title href="' . e($definition['edit_url'])
        . '" target="_blank" rel="noopener">' . e($definition['title'])
        . ' <span aria-hidden="true">↗</span></a>'
        . '<small data-smart-attachment-state>'
        . e($definition['visibility_state']) . '</small></div><label class="ui-field">'
        . '<span class="ui-field__label">' . e($labels['placement']) . '</span>'
        . '<select class="ui-field__control" name="' . $name . '[placement]">';
    foreach (['top', 'bottom'] as $placement) {
        echo '<option value="' . $placement . '"'
            . ($definition['placement'] === $placement ? ' selected' : '')
            . '>' . e($labels['placement_' . $placement]) . '</option>';
    }
    // These native bounds mirror smart_gallery_attachment_order_value();
    // the service remains authoritative for the per-parent order policy.
    echo '</select></label><label class="ui-field">'
        . '<span class="ui-field__label">' . e($labels['order']) . '</span>'
        . '<input class="ui-field__control" type="number" min="-100000" max="100000" name="'
        . $name . '[placement_order]" value="'
        . $definition['placement_order'] . '"></label>'
        . '<button type="button" class="button secondary ui-button ui-button--quiet"'
        . ' data-smart-attachment-remove hidden>' . e($labels['detach'])
        . '</button>';
    if ($definition['assigned'] && !$definition['relationship_valid']) {
        echo '<p class="error ui-feedback" data-ui-state="error">'
            . e($labels['relationship_invalid']) . '</p>';
    }
    echo '</div>';
}

/**
 * Render a compact explanation beside a Display field.
 *
 * @param string $label Field label used for the disclosure's accessible name.
 * @param string $help Controller-prepared explanatory text.
 * @return void Emit shared help with native disclosure and anchored enhancement.
 */
function view_render_admin_gallery_display_help(
    string $label,
    string $help,
): void {
    if (trim($help) === '') {
        return;
    }
    $helpLabel = t('admin.gallery_editor.help_for', 'Help for {label}', [
        'label' => $label,
    ]);
    echo
        '<details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e($helpLabel)
            . '" title="'
            . e($helpLabel)
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e($help)
            . '</div></details>';
}

/**
 * Render a gallery-owned binary preference or staged bulk-intent switch.
 *
 * @param string $name Existing submitted field name.
 * @param array{label:string,checked?:bool,help?:string,factory?:string} $item Prepared localized
 *     label, checked state, factory description and contextual explanation.
 * @param bool $autosave Whether this is an independently persisted preference;
 *     false retains explicit full-form saving for recursive bulk intent.
 * @return void Emit the native switch, help and an accessible local save status.
 */
function view_render_admin_gallery_display_switch(
    string $name,
    array $item,
    bool $autosave = true,
): void {
    echo '<div class="admin-display-switch-row"><label class="checkbox-label">'
        . '<input' . ($autosave ? ' class="ui-switch"' : '') . ' type="checkbox" name="' . e($name) . '" value="1"'
        . (!empty($item['checked']) ? ' checked' : '')
        . (isset($item['factory'])
            ? ' title="' . e($item['factory']) . '" aria-description="'
                . e($item['factory']) . '"'
            : '')
        . ($autosave ? ' data-gallery-display-preference' : '')
        . '> <span>' . e($item['label']) . '</span></label>';
    view_render_admin_gallery_display_help(
        $item['label'],
        (string) ($item['help'] ?? ''),
    );
    echo '<span class="ui-feedback" data-ui-state="info" data-gallery-display-status role="status"></span></div>';
}

/**
 * Render one prepared presentation selector without querying domain policy.
 *
 * @param string $name Existing submitted field name.
 * @param array{label:string,current?:string|null,inherit_label?:string,
 *     options?:list<array{value:string,label:string}>,help?:string} $item Prepared
 *     current choice, optional inherit choice, localized options and help.
 * @return void Emit a labelled native select and its contextual help.
 */
function view_render_admin_gallery_display_select(string $name, array $item): void
{
    $current = (string) ($item['current'] ?? 'inherit');
    echo '<div class="admin-display-option"><label class="ui-field"><span class="ui-field__label">'
        . e($item['label']) . '</span><select class="ui-field__control" name="' . e($name) . '">';
    $options = (array) ($item['options'] ?? []);
    if (isset($item['inherit_label'])) {
        array_unshift($options, [
            'value' => 'inherit',
            'label' => $item['inherit_label'],
        ]);
    }
    foreach ($options as $option) {
        $value = (string) $option['value'];
        echo '<option value="' . e($value) . '"'
            . ($current === $value ? ' selected' : '') . '>'
            . e((string) $option['label']) . '</option>';
    }
    echo '</select></label>';
    view_render_admin_gallery_display_help(
        $item['label'],
        (string) ($item['help'] ?? ''),
    );
    echo '</div>';
}

/**
 * Render Display as independent translucent groups with native form controls.
 *
 * @param array{active?:bool,
 *     grid?:array{ready?:bool,title?:string,help?:string,columns?:int,rows?:int,
 *         max_columns?:int,max_rows?:int,default_columns?:int,default_rows?:int,
 *         override_enabled?:bool,override_label?:string,columns_label?:string,
 *         rows_label?:string,use_for_subgalleries?:bool,recursive_label?:string,
 *         default_status_label?:string,custom_status_label?:string,
 *         reset_default_label?:string,migration_message?:string},
 *     photo_card_ratio?:array{current:string,label:string,help:string,
 *         options:list<array{value:string,label:string,ratio:string}>},
 *     filenames?:array{ready?:bool,checked?:bool,label:string,help?:string,
 *         migration_message?:string},
 *     newest_uploads_first?:array{ready?:bool,checked?:bool,label:string,help?:string,factory?:string},
 *     voting?:array{visible?:bool,checked?:bool,label:string,help?:string},
 *     picture_game?:array{visible?:bool,checked?:bool,label:string},
 *     gps?:array{state?:string,current_mode?:string,label?:string,help?:string,
 *         options?:list<array{value:string,label:string}>,checked?:bool,
 *         legacy_label?:string,legacy_help?:string},
 *     description_layout?:array{ready?:bool,current?:string|null,label?:string,
 *         inherit_label?:string,help?:string,migration_message?:string,
 *         options?:list<array{value:string,label:string}>},
 *     description_overlay?:array{ready:bool,...<string,mixed>},
 *     count_badge?:array{ready?:bool,current?:string,label?:string,help?:string,
 *         migration_message?:string,options?:list<array{value:string,label:string}>},
 *     lightbox?:array{state?:string,current?:string,label?:string,help?:string,
 *         inherit_label?:string,migration_message?:string,
 *         options?:list<array{value:string,label:string}>},
 *     breadcrumb_style?:array{field_name:string,current:string,label:string,
 *         help?:string,options:list<array{value:string,label:string,...}>},
 *     thumbnail_bounds?:array{ready?:bool,title?:string,help?:string,
 *         control_html?:string,recursive_label?:string,recursive_help?:string,
 *         migration_message?:string}} $viewModel Controller-prepared stored
 *     values, readiness, labels, help and choice lists; views query no policy.
 * @return void Render the Display tab and all form controls.
 */
function view_render_admin_gallery_display_tab(array $viewModel): void
{
    ob_start();
    echo '<div class="admin-display-layout">';

    $grid = (array) ($viewModel['grid'] ?? []);
    if ((bool) ($grid['ready'] ?? false)) {
        $gridTitle = (string) ($grid['title'] ?? 'Display grid');
        echo
            '<section class="admin-display-grid-primary admin-display-group ui-surface ui-surface--translucent"><div class="admin-display-section-head"><h3>'
                . e($gridTitle)
                . '</h3>';
        view_render_admin_gallery_display_help(
            $gridTitle,
            (string) ($grid['help'] ?? ''),
        );
        echo
            '</div><div class="admin-display-grid-mode" data-gallery-grid-mode data-default-columns="'
                . (int) ($grid['default_columns'] ?? $grid['columns'] ?? 1)
                . '" data-default-rows="'
                . (int) ($grid['default_rows'] ?? $grid['rows'] ?? 1)
                . '" data-default-label="'
                . e(
                    (string) (
                        $grid['default_status_label'] ?? 'Default settings'
                    ),
                )
                . '" data-custom-label="'
                . e(
                    (string) (
                        $grid['custom_status_label'] ?? 'Custom settings'
                    ),
                )
                . '"><span class="ui-feedback" data-ui-state="info" data-gallery-grid-status role="status" hidden></span><button type="button" class="ui-button ui-button--secondary" data-gallery-grid-reset hidden>'
                . e(
                    (string) (
                        $grid['reset_default_label'] ?? 'Reset to default'
                    ),
                )
                . '</button><label class="checkbox-label admin-grid-override-fallback" data-gallery-grid-override-fallback><input class="ui-switch" type="checkbox" name="grid_override_enabled" value="1" data-gallery-grid-override-enabled'
                . (
                    (bool) ($grid['override_enabled'] ?? false)
                        ? ' checked'
                        : ''
                )
                . '> '
                . e((string) ($grid['override_label'] ?? ''))
                . '</label></div>';
        echo
            '<div class="admin-edit-range-grid"><label>'
                . e((string) ($grid['columns_label'] ?? ''))
                . ' <span class="muted" data-gallery-grid-columns-display>'
                . (int) ($grid['columns'] ?? 1)
                . '</span><input type="range" name="grid_columns" min="1" max="'
                . (int) ($grid['max_columns'] ?? 1)
                . '" value="'
                . (int) ($grid['columns'] ?? 1)
                . '" data-gallery-grid-columns></label>';
        echo
            '<label>'
                . e((string) ($grid['rows_label'] ?? ''))
                . ' <span class="muted" data-gallery-grid-rows-display>'
                . (int) ($grid['rows'] ?? 1)
                . '</span><input type="range" name="grid_rows" min="1" max="'
                . (int) ($grid['max_rows'] ?? 1)
                . '" value="'
                . (int) ($grid['rows'] ?? 1)
                . '" data-gallery-grid-rows></label></div>';
        echo
            '<div class="admin-display-grid-footer"><label class="checkbox-label"><input class="ui-switch" type="checkbox" name="grid_use_for_subgalleries" value="1"'
                . (
                    (bool) ($grid['use_for_subgalleries'] ?? true)
                        ? ' checked'
                        : ''
                )
                . '> '
                . e((string) ($grid['recursive_label'] ?? ''))
                . '</label></div></section>';
    } else {
        echo
            '<div class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
                . e((string) ($grid['migration_message'] ?? ''))
                . '</div>';
    }

    $ratio = (array) ($viewModel['photo_card_ratio'] ?? []);
    echo '<section class="admin-display-group ui-surface ui-surface--translucent"><h3>'
        . e(t('admin.gallery_editor.display_photos', 'Photo cards'))
        . '</h3>';
    if ($ratio !== []) {
        echo '<fieldset class="admin-display-ratio"><legend>'
            . e((string) $ratio['label']) . '</legend>';
        view_render_admin_gallery_display_help(
            (string) $ratio['label'],
            (string) $ratio['help'],
        );
        echo '<div class="admin-display-ratio-options ui-tabs ui-tabs--segments">';
        foreach ($ratio['options'] as $index => $option) {
            $value = (string) $option['value'];
            // The default glyph depicts the historic desktop crop only;
            // its actual mobile layout remains governed by the existing CSS.
            $previewRatio = $option['ratio'] !== ''
                ? (string) $option['ratio']
                : '4 / 3';
            $controlId = 'gallery-photo-card-ratio-' . $index;
            echo '<input class="ui-tabs__radio" id="' . e($controlId)
                . '" type="radio" name="gallery_photo_card_ratio"'
                . ' value="' . e($value) . '"'
                . ($ratio['current'] === $value ? ' checked' : '')
                . '><label class="ui-tabs__item" for="' . e($controlId)
                . '"><span class="admin-display-ratio-glyph" aria-hidden="true"'
                . ' style="--format-ratio: ' . e($previewRatio) . '"></span>'
                . '<span>' . e((string) $option['label']) . '</span></label>';
        }
        echo '</div></fieldset>';
    }
    $filenames = (array) ($viewModel['filenames'] ?? []);
    if (!empty($filenames['ready'])) {
        view_render_admin_gallery_display_switch('show_filenames', $filenames);
    }
    $newestUploads = (array) ($viewModel['newest_uploads_first'] ?? []);
    if (!empty($newestUploads['ready'])) {
        echo '<input type="hidden" name="newest_uploads_first_present" value="1">';
        view_render_admin_gallery_display_switch(
            'newest_uploads_first',
            $newestUploads,
        );
    }
    echo '</section>';

    echo '<section class="admin-display-group ui-surface ui-surface--translucent"><h3>'
        . e(t('admin.gallery_editor.display_gallery_cards', 'Gallery cards'))
        . '</h3>';
    $descriptionLayout = (array) ($viewModel['description_layout'] ?? []);
    $countBadge = (array) ($viewModel['count_badge'] ?? []);
    $lightbox = (array) ($viewModel['lightbox'] ?? []);
    $gps = (array) ($viewModel['gps'] ?? []);
    foreach ([
        ['name' => 'description_layout', 'item' => $descriptionLayout],
        ['name' => 'count_badge_visibility', 'item' => $countBadge],
    ] as $field) {
        if (empty($field['item']['ready'])) {
            continue;
        }
        view_render_admin_gallery_display_select(
            $field['name'],
            $field['item'],
        );
    }
    echo '</section>';

    echo '<section class="admin-display-group ui-surface ui-surface--translucent"><h3>'
        . e(t('admin.gallery_editor.display_navigation', 'Navigation and maps'))
        . '</h3>';
    if (($lightbox['state'] ?? '') === 'ready') {
        view_render_admin_gallery_display_select(
            'lightbox_browsing_mode',
            $lightbox,
        );
    }
    if (($gps['state'] ?? '') === 'override') {
        $gps['current'] = $gps['current_mode'];
        view_render_admin_gallery_display_select('gps_map_enabled', $gps);
    } elseif (($gps['state'] ?? '') === 'legacy') {
        $gps['label'] = $gps['legacy_label'];
        $gps['help'] = $gps['legacy_help'];
        view_render_admin_gallery_display_switch('gps_map_enabled', $gps);
    }
    $breadcrumbStyle = (array) ($viewModel['breadcrumb_style'] ?? []);
    if ($breadcrumbStyle !== []) {
        $label = (string) $breadcrumbStyle['label'];
        echo '<details class="admin-display-subsection ui-disclosure"><summary class="ui-disclosure__summary">'
            . e($label) . '</summary><div class="admin-display-subsection-content ui-disclosure__body">';
        view_render_admin_gallery_display_help(
            $label,
            (string) ($breadcrumbStyle['help'] ?? ''),
        );
        view_render_breadcrumb_style_picker($breadcrumbStyle);
        echo '</div></details>';
    }
    echo '</section>';

    $voting = (array) ($viewModel['voting'] ?? []);
    $pictureGame = (array) ($viewModel['picture_game'] ?? []);
    if (!empty($voting['visible']) || !empty($pictureGame['visible'])) {
        echo '<section class="admin-display-group ui-surface ui-surface--translucent"><h3>'
            . e(t('admin.gallery_editor.display_interactions', 'Visitor interactions'))
            . '</h3>';
        if (!empty($voting['visible'])) {
            view_render_admin_gallery_display_switch('voting_enabled', $voting);
        }
        if (!empty($pictureGame['visible'])) {
            view_render_admin_gallery_display_switch(
                'picture_game_enabled',
                $pictureGame,
            );
        }
        echo '</section>';
    }

    $thumbnailBounds = (array) ($viewModel['thumbnail_bounds'] ?? []);
    if (!empty($thumbnailBounds['ready'])) {
        $title = (string) $thumbnailBounds['title'];
        echo '<section class="admin-display-group ui-surface ui-surface--translucent"><h3>' . e($title);
        view_render_admin_gallery_display_help(
            $title,
            (string) ($thumbnailBounds['help'] ?? ''),
        );
        echo '</h3>' . (string) ($thumbnailBounds['control_html'] ?? '');
        // Recursive copying is a staged bulk action, not a saved preference.
        $recursive = [
            'label' => (string) $thumbnailBounds['recursive_label'],
            'help' => (string) $thumbnailBounds['recursive_help'],
        ];
        view_render_admin_gallery_display_switch(
            'gallery_thumbnail_bounds_recursive',
            $recursive,
            false,
        );
        echo '</section>';
    }
    foreach ([$filenames, $descriptionLayout, $countBadge, $lightbox, $thumbnailBounds] as $item) {
        if (!empty($item['migration_message'])
            && empty($item['ready'])
            && ($item['state'] ?? 'migration') === 'migration') {
            echo '<p class="muted admin-display-unavailable">'
                . e((string) $item['migration_message']) . '</p>';
        }
    }
    echo '</div>';
    if (!empty($viewModel['description_overlay']['ready'])) {
        view_render_admin_description_overlay_editor($viewModel, 'gallery');
    }
    view_render_admin_tab_panel(
        'admin-edit-display',
        (string) ob_get_clean(),
        (bool) ($viewModel['active'] ?? false),
        'ui-surface ui-surface--flat',
    );
}

/**
 * Render the Images tab from controller-prepared rows and URLs.
 *
 * @param array{active:bool,deferred?:bool,gallery_id:int,csrf_html:string,bulk_action_url:string,reorder_url:string,bulk_toolbar_html:string,scan_action:array{url:string,label:string},intro:array{kicker:string,title:string,actions:list<array{label:string,url:string,class:string,attributes:array<string,string|bool>}>,actions_html?:string},images:list<array{id:int,relative_path:string,visibility:string,thumbnail_url:string,preview_url:string,capture_date:string,created_at?:string,move_aria:string,cover_label:string,cover_state?:'off'|'single'|'multi',cover_mode?:'legacy'|'single'|'automatic'|'multi',cover_multi_supported?:bool,edit_url:string,panel_url:string}>,cover_selection_mode?:'legacy'|'single'|'automatic'|'multi',cover_selection_revision?:string,cover_multi_supported?:bool,edit_revision?:string,preference_url?:string,newest_uploads_first?:array{ready:bool,checked:bool,factory:string,label:string,help:string,save_label:string},labels:array<string,string>} $viewModel Prepared image rows, three-state cover revision, read-only preload choice, trusted form fragments, localized labels and authorized action URLs.
 * @return void Render compact image controls using the shared public-card renderers.
 */
function view_render_admin_gallery_images_tab(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $intro = (array) ($viewModel['intro'] ?? []);
    $scanAction = (array) ($viewModel['scan_action'] ?? []);
    if ((string) ($scanAction['url'] ?? '') !== '') {
        ob_start();
        echo
            '<form method="post" action="'
                . e((string) $scanAction['url'])
                . '" data-admin-panel-scan-images-form>'
                . (string) ($viewModel['csrf_html'] ?? '');
        echo
            '<input type="hidden" name="gallery_id" value="'
                . (int) ($viewModel['gallery_id'] ?? 0)
                . '"><button type="submit" class="ui-button ui-button--secondary">'
                . e((string) ($scanAction['label'] ?? ''))
                . '</button></form>';
        $intro['actions_html'] = (string) ob_get_clean();
    }

    ob_start();
    echo '<div class="admin-gallery-images">';
    echo '<div class="admin-image-header ui-surface ui-surface--translucent">';
    view_render_admin_tab_intro($intro);
    $preference = (array) ($viewModel['newest_uploads_first'] ?? []);
    if (!empty($preference['ready'])) {
        $owner = 'admin-gallery-settings-' . (int) ($viewModel['gallery_id'] ?? 0);
        echo '<form method="post" class="admin-image-order-preference" action="'
            . e((string) ($viewModel['preference_url'] ?? ''))
            . '" data-gallery-preference-editor="' . e($owner) . '">'
            . (string) ($viewModel['csrf_html'] ?? '')
            . '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0) . '">'
            . '<input type="hidden" name="edit_revision" value="'
            . e((string) ($viewModel['edit_revision'] ?? '')) . '">'
            . '<input type="hidden" name="action" value="save_display_preference">'
            . '<input type="hidden" name="preference" value="newest_uploads_first">'
            . '<input type="hidden" name="value" value="0">'
            . '<div class="admin-display-switch-row"><label class="checkbox-label">'
            . '<input class="ui-switch" type="checkbox" name="value" value="1"'
            . (!empty($preference['checked']) ? ' checked' : '')
            . ' data-gallery-display-preference="newest_uploads_first"'
            . ' title="' . e((string) ($preference['factory'] ?? ''))
            . '" aria-description="' . e((string) ($preference['factory'] ?? ''))
            . '"> <span>' . e((string) ($preference['label'] ?? ''))
            . '</span></label>';
        view_render_admin_gallery_display_help(
            (string) ($preference['label'] ?? ''),
            (string) ($preference['help'] ?? ''),
        );
        echo '<span class="ui-feedback" data-ui-state="info" data-gallery-display-status role="status" aria-live="polite"></span>'
            . '<noscript><button class="ui-button" type="submit">'
            . e((string) ($preference['save_label'] ?? 'Save gallery'))
            . '</button></noscript></div></form>';
    }
    echo '</div>';
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['bulk_action_url'] ?? ''))
            . '" data-admin-image-bulk-form data-cover-selection-mode="'
            . e((string) ($viewModel['cover_selection_mode'] ?? 'legacy'))
            . '" data-cover-selection-revision="'
            . e((string) ($viewModel['cover_selection_revision'] ?? ''))
            . '" data-cover-multi-label="'
            . e((string) ($labels['cover_multi_label'] ?? 'Selected photos'))
            . '" data-cover-multi-supported="'
            . (!empty($viewModel['cover_multi_supported']) ? '1' : '0')
            . '">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="gallery_id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '">';
    echo
        '<input type="hidden" name="cover_selection_revision" value="'
            . e((string) ($viewModel['cover_selection_revision'] ?? ''))
            . '">';
    echo '<input type="hidden" name="return_tab" value="admin-edit-images">';
    echo
        '<output class="ui-feedback" data-ui-state="warning" data-admin-image-cover-status data-cover-limit-message="'
            . e(
                (string) (
                    $labels['cover_limit']
                    ?? 'Choose at most four title-picture photos.'
                ),
            )
            . '" role="status" aria-live="polite"></output>';
    echo (string) ($viewModel['bulk_toolbar_html'] ?? '');
    echo
        '<div class="admin-image-order-toolbar ui-surface ui-surface--translucent" data-admin-image-order-toolbar data-reorder-url="'
            . e((string) ($viewModel['reorder_url'] ?? ''))
            . '">';
    echo
        '<div class="admin-image-view-controls"><label class="admin-compact-toggle"><input class="ui-switch" type="checkbox" data-admin-image-names-toggle checked> <span>'
            . e((string) ($labels['show_names'] ?? 'Show filenames'))
            . '</span></label><button type="button" class="ui-button ui-button--secondary admin-image-default-button" data-admin-image-names-default data-saved-message="'
            . e((string) ($labels['names_default_saved'] ?? ''))
            . '" data-unavailable-message="'
            . e((string) ($labels['names_unavailable'] ?? ''))
            . '">'
            . e((string) ($labels['save_names_default'] ?? 'Use as default'))
            . '</button><span class="visually-hidden" data-admin-image-names-status role="status"></span></div>';
    echo
        '<div class="admin-image-sort-controls"><button type="button" class="admin-image-name-sort ui-button ui-button--quiet" data-admin-image-name-sort data-sort-direction="asc" aria-label="'
            . e((string) ($labels['sort_a_z'] ?? ''))
            . '">'
            . e((string) ($labels['name'] ?? 'Name'))
            . ' <span aria-hidden="true">↕</span></button><button type="button" class="admin-image-name-sort ui-button ui-button--quiet" data-admin-image-capture-date-sort data-sort-direction="asc" aria-label="'
            . e((string) ($labels['sort_capture_date'] ?? ''))
            . '">'
            . e((string) ($labels['capture_date'] ?? 'Date taken'))
            . ' <span aria-hidden="true">↕</span></button><button type="submit" class="admin-image-name-sort ui-button ui-button--quiet" data-admin-image-newest-sort name="order_mode" value="newest" formaction="'
            . e((string) ($viewModel['reorder_url'] ?? ''))
            . '">'
            . e((string) ($labels['newest_first'] ?? 'Sort newest uploads first'))
            . '</button><span class="admin-image-order-status" data-admin-image-order-status aria-live="polite">'
            . e((string) ($labels['order_unchanged'] ?? ''))
            . '</span>';
    view_render_admin_gallery_display_help(
        (string) ($labels['drag_title'] ?? ''),
        (string) ($labels['drag_help'] ?? ''),
    );
    echo '</div></div>';
    echo
        '<table class="admin-image-order-table ui-table" data-admin-image-order-table><thead><tr><th class="admin-image-order-cell ui-table__heading" scope="col"><span class="visually-hidden">'
            . e((string) ($labels['move'] ?? 'Move'))
            . '</span></th><th class="admin-image-thumbnail-cell ui-table__heading" scope="col">'
            . e((string) ($labels['preview'] ?? 'Preview'))
            . '</th><th class="ui-table__heading" scope="col" data-admin-image-name-cell>'
            . e((string) ($labels['name'] ?? 'Name'))
            . '</th><th class="admin-image-actions-cell ui-table__heading" scope="col">'
            . e((string) ($labels['actions'] ?? 'Actions'))
            . '</th></tr></thead><tbody>';
    view_render_admin_gallery_image_rows(
        (array) ($viewModel['images'] ?? []),
        $labels,
        (bool) ($viewModel['deferred'] ?? false),
    );
    echo '</tbody></table></form></div>';
    view_render_admin_tab_panel(
        'admin-edit-images',
        (string) ob_get_clean(),
        (bool) ($viewModel['active'] ?? false),
        'ui-surface ui-surface--flat',
    );
}

/**
 * Render the opening tag and hidden transport fields for the shared gallery editor form.
 *
 * @param array{csrf_html?:string,gallery_id?:int,edit_revision?:string} $viewModel Transport fields from the same snapshot as the rendered editor values.
 * @return void Emits the multipart form opening and hidden identity/revision fields.
 * @author Rudolf Klusal
 */
function view_render_admin_gallery_editor_form_open(array $viewModel): void
{
    // Native form association keeps presentation controls in the media tab
    // attached to the same guarded settings submit, including without JS.
    $formId = 'admin-gallery-settings-' . (int) ($viewModel['gallery_id'] ?? 0);
    echo
        '<form id="'
            . $formId
            . '" method="post" enctype="multipart/form-data" class="admin-edit-gallery-form" autocomplete="off" data-admin-gallery-settings-form>'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '">';
    echo
        '<input type="hidden" name="edit_revision" value="'
            . e((string) ($viewModel['edit_revision'] ?? ''))
            . '">';
    echo '<input type="hidden" name="return_tab" value="admin-edit-identity">';
}

/**
 * Render the save bar and closing tag for the shared gallery editor form.
 *
 * @param array{save_label?:string,help?:string} $viewModel Prepared save labels.
 * @return void Emits the persistent save control and closes the shared settings form.
 */
function view_render_admin_gallery_editor_form_close(array $viewModel): void
{
    $saveLabel = (string) ($viewModel['save_label'] ?? 'Save gallery');
    echo
        '<div class="admin-edit-gallery-savebar ui-surface ui-surface--elevated" data-admin-gallery-savebar>'
            . '<button type="submit" class="ui-button ui-button--icon" data-admin-gallery-settings-save aria-label="'
            . e($saveLabel)
            . '" title="'
            . e($saveLabel)
            . '">'
            . view_admin_menu_icon('save')
            . '</button><span class="muted">'
            . e((string) ($viewModel['help'] ?? ''))
            . '</span></div>';
    echo '</form>';
}

/**
 * Render independently saved physical-gallery ZIP opt-in switches.
 *
 * This fragment lives outside the editor's shared settings form; each POST
 * retains its own CSRF token. Global ON overrides these saved gallery choices
 * only for archive inclusion, never for access or attachment visibility.
 *
 * @param array{gallery_id:int,action_url:string,csrf_html:string,
 *     pdf_gallery:bool,music_gallery:bool,pdf_global:bool,
 *     music_global:bool} $settings Prepared Admin archive preferences.
 * @return void Emit two accessible standalone preference forms.
 */
function view_render_admin_gallery_archive_preferences(
    array $settings,
): void {
    $id = (int) ($settings['gallery_id'] ?? 0);
    $action = e((string) ($settings['action_url'] ?? ''));
    $csrf = (string) ($settings['csrf_html'] ?? '');
    echo '<section class="admin-edit-card gallery-archive-options ui-surface ui-surface--translucent">'
        . '<h3>' . e(t('download.archive.title', 'Include originals in ZIP'))
        . '</h3><p class="muted">'
        . e(t(
            'download.archive.hierarchy',
            'All archive switches are off by default. Global ON overrides'
                . ' gallery/item preferences only for ZIP inclusion.'
                . ' Private, hidden and disabled media stay protected.',
        ))
        . '</p>';
    foreach (['pdf', 'music'] as $kind) {
        $saved = !empty($settings[$kind . '_gallery']);
        $global = !empty($settings[$kind . '_global']);
        $label = $kind === 'pdf'
            ? t('download.archive.gallery_pdf', 'Include gallery PDFs in ZIP')
            : t('download.archive.gallery_music', 'Include gallery music in ZIP');
        echo '<form method="post" action="' . $action
            . '" class="gallery-archive-option">'
            . $csrf
            . '<input type="hidden" name="id" value="' . $id . '">'
            . '<input type="hidden" name="archive_media_action" value="save">'
            . '<input type="hidden" name="archive_media_kind" value="'
            . e($kind) . '">'
            . '<input type="hidden" name="archive_media_scope" value="gallery">'
            . '<input type="hidden" name="archive_media_enabled" value="0">'
            . '<label><input class="ui-switch" type="checkbox" role="switch"'
            . ' name="archive_media_enabled" value="1"'
            . ($saved ? ' checked' : '')
            . '> ' . e($label) . '</label>'
            . '<button type="submit" class="ui-button ui-button--secondary">'
            . e(t('admin.common.save', 'Save')) . '</button></form>';
        if ($global) {
            echo '<p class="muted">'
                . e(t(
                    'download.archive.global_active',
                    'Global ZIP inclusion is ON; this gallery preference is'
                        . ' preserved but overridden while global stays ON.',
                ))
                . '</p>';
        }
    }
    echo '</section>';
}

/**
 * Render one Media tab with only the available nested sections.
 * @param array{active:bool,active_section:string,presentation_html:string,
 *     documents_html:string,music_html:string,artwork_html:string,
 *     images_html?:string,import_html?:string,upload_url?:string,
 *     upload_panel_url?:string,
 *     archive_settings?:array{gallery_id:int,action_url:string,csrf_html:string,
 *     pdf_gallery:bool,music_gallery:bool,pdf_global:bool,music_global:bool},
 *     settings_form_id:string}
 *     $model Authorized fragments with independent or associated form owners.
 * @return void Emit the scoped Media subtabs and their content panels.
 */
function view_render_admin_gallery_media_tab(array $model): void
{
    $sections = [];
    if (($model['images_html'] ?? '') !== '') {
        $sections['images'] = [
            'label' => t('admin.gallery_editor.tab_images', 'Images'),
            'html' => $model['images_html'],
        ];
    }
    if ($model['music_html'] !== '') {
        $sections['music'] = [
            'label' => t('music.title', 'Music'),
            'html' => $model['music_html'],
        ];
    }
    if ($model['documents_html'] !== '') {
        $sections['pdf'] = [
            'label' => t('admin.gallery_editor.media_section_pdf', 'PDF'),
            'html' => $model['documents_html'],
        ];
    }
    if ($model['presentation_html'] !== '') {
        $sections['presentation'] = [
            'label' => t(
                'admin.gallery_editor.media_section_presentation',
                'Presentation',
            ),
            'html' => $model['presentation_html'],
        ];
    }
    if (($model['import_html'] ?? '') !== '') {
        $sections['import'] = [
            'label' => t('gallery_migration.import_tab', 'Import gallery'),
            'html' => $model['import_html'],
        ];
    }
    $sections['artwork'] = [
        'label' => t(
            'admin.gallery_editor.media_section_artwork',
            'Artwork',
        ),
        'html' => $model['artwork_html'],
    ];
    $html = '<div class="gallery-editor-media" data-admin-subtab-scope>';
    if (($model['upload_url'] ?? '') !== '') {
        $html .= '<div class="gallery-media-upload-toolbar"><a class="ui-button"'
            . ' href="' . e($model['upload_url']) . '"'
            . ' data-gallery-side-panel-link'
            . ' data-admin-side-panel-workflow="upload"'
            . ' data-admin-side-panel-title="'
            . e(t('admin.upload.upload_files', 'Upload files'))
            . '" data-gallery-side-panel-url="'
            . e($model['upload_panel_url'] ?? $model['upload_url']) . '">'
            . view_music_control_icon('upload') . '<span>'
            . e(t('admin.upload.upload_files', 'Upload files'))
            . '</span></a></div>';
    }
    if (is_array($model['archive_settings'] ?? null)) {
        ob_start();
        view_render_admin_gallery_archive_preferences(
            $model['archive_settings'],
        );
        $sections['archive'] = [
            'label' => t('download.archive.title', 'Include originals in ZIP'),
            'html' => (string) ob_get_clean(),
        ];
    }
    $activeSection = isset($sections[$model['active_section']])
        ? $model['active_section']
        : (string) array_key_first($sections);
    $html .= '<input type="hidden" name="return_media_section" value="'
        . e($activeSection) . '" form="'
        . e($model['settings_form_id']) . '">';
    $html .= '<div class="admin-subtabs ui-tabs ui-tabs--nested gallery-editor-media-tabs"'
        . ' data-admin-subtabs role="tablist" aria-label="'
        . e(t('admin.gallery_editor.media_sections', 'Media sections'))
        . '">';
    foreach ($sections as $sectionKey => $section) {
        $panelId = 'admin-gallery-media-' . $sectionKey;
        $selected = $sectionKey === $activeSection;
        $controlId = $sectionKey === 'images'
            ? 'admin-edit-images-control' : $panelId . '-tab';
        $html .= '<button id="' . $controlId . '" type="button"'
            . ' role="tab" data-admin-subtab-target="' . $panelId
            . '" aria-controls="' . $panelId . '" aria-selected="'
            . ($selected ? 'true' : 'false') . '" tabindex="'
            . ($selected ? '0' : '-1') . '" data-admin-media-section="'
            . e($sectionKey) . '" class="ui-tabs__item '
            . ($selected ? 'is-active' : '') . '">'
            . e($section['label']) . '</button>';
    }
    $html .= '</div>';
    foreach ($sections as $sectionKey => $section) {
        $panelId = 'admin-gallery-media-' . $sectionKey;
        $selected = $sectionKey === $activeSection;
        $controlId = $sectionKey === 'images'
            ? 'admin-edit-images-control' : $panelId . '-tab';
        $html .= '<section id="' . $panelId
            . '" role="tabpanel" data-admin-subtab-panel aria-labelledby="' . $controlId
            . '"' . ($selected ? '' : ' hidden') . '>'
            . $section['html'] . '</section>';
    }
    $html .= '</div>';
    view_render_admin_tab_panel(
        'admin-edit-media',
        $html,
        $model['active'],
        'ui-surface ui-surface--flat',
    );
}

/**
 * Render discoverable presentation preferences beside the media applets.
 * @param array{gallery_id:int,ready:bool,settings:array{version:int,enabled:bool,autoplay:bool,
 *     music:bool,interval:string,transition:string},url:string,csrf?:string} $model
 *     Controller-prepared preferences and localized public snapshot URL.
 * @return void Emit native controls associated with the guarded gallery form.
 */
function view_render_admin_gallery_presentation(array $model): void
{
    $settings = $model['settings'];
    $form = 'admin-gallery-settings-' . $model['gallery_id'];
    echo
        '<section class="gallery-presentation-settings ui-surface ui-surface--translucent"'
            . ' data-gallery-presentation data-gallery-presentation-editor>'
            . '<header><span class="music-icon" aria-hidden="true">'
            . view_music_control_icon('play')
            . '</span><h3>'
            . e(t('presentation.settings'))
            . '</h3></header>';
    if (!$model['ready']) {
        echo '<p class="muted">' . e(t('presentation.migration')) . '</p>';
    } else {
        echo
            '<input type="hidden" name="gallery_presentation_present"'
                . ' value="1" form="'
                . $form
                . '">';
        foreach ([
            'enabled' => 'presentation.visible',
            'autoplay' => 'presentation.autoplay',
            'music' => 'presentation.music',
        ] as $key => $label) {
            echo
                '<label class="gallery-presentation-setting"><span>'
                    . e(t($label))
                    . '</span><input class="ui-switch" type="checkbox" role="switch"'
                    . ' name="gallery_presentation_'
                    . $key
                    . '" value="1"'
                    . ' form="'
                    . $form
                    . '"'
                    . ($settings[$key] ? ' checked' : '')
                    . '></label>';
        }
        foreach ([
            'interval' => 'lightbox.slideshow_photo_speed',
            'transition' => 'lightbox.slideshow_transition_speed',
        ] as $key => $label) {
            echo
                '<label class="gallery-presentation-setting ui-field"><span class="ui-field__label">'
                    . e(t($label))
                    . '</span><select class="ui-field__control" name="gallery_presentation_'
                    . $key
                    . '" form="'
                    . $form
                    . '">';
            foreach (['slow', 'medium', 'fast'] as $speed) {
                echo
                    '<option value="'
                        . $speed
                        . '"'
                        . ($settings[$key] === $speed ? ' selected' : '')
                        . '>'
                        . e(t('lightbox.slideshow_speed_' . $speed))
                        . '</option>';
            }
            echo '</select></label>';
        }
    }
    echo
        '<details class="ui-help gallery-presentation-help" data-gallery-media-widget>'
            . '<summary class="ui-help__trigger" aria-label="'
            . e(t('presentation.link_help'))
            . '" title="'
            . e(t('presentation.link_help'))
            . '">?</summary><div class="ui-help__panel" data-gallery-media-panel><p>'
            . e(t('presentation.link_help'))
            . '</p></div></details>'
            . '<div class="gallery-presentation-actions">';
    if ($model['ready']) {
        echo
            '<button type="submit" class="music-icon ui-button ui-button--quiet ui-button--icon" form="'
                . $form
                . '" title="'
                . e(t('presentation.save'))
                . '" aria-label="'
                . e(t('presentation.save'))
                . '">'
                . view_music_control_icon('save')
                . '</button>';
    }
    foreach (['play' => 'presentation.preview'] as $icon => $label) {
        echo
            '<a class="music-icon ui-button ui-button--quiet ui-button--icon" href="'
                . e($model['url'])
                . '" data-presentation-preview'
                . ($icon === 'play' ? ' target="_blank" rel="noopener"' : '')
                . ' title="'
                . e(t($label))
                . '" aria-label="'
                . e(t($label))
                . '">'
                . view_music_control_icon($icon)
                . '</a>';
    }
    echo
        view_presentation_share(
            $model['url'],
            'editor-' . $model['gallery_id'],
            (string) ($model['csrf'] ?? ''),
        )
            . '</div></section>';
}

/**
 * Render a no-JavaScript conflict review without merging or resubmitting stale settings.
 *
 * @param array{message:string,reload_url:string,latest:array,draft:array,labels:array<string,string>} $viewModel Prepared secret-free comparison and entered draft.
 * @return void
 */
function view_render_admin_gallery_edit_conflict(array $viewModel): void
{
    $labels = $viewModel['labels'];
    echo
        '<section class="admin-edit-card ui-surface" data-gallery-edit-conflict>'
            . '<p class="ui-feedback ui-feedback--notice" data-ui-state="warning" role="alert">'
            . e($viewModel['message'])
            . '</p>';
    echo
        '<p>'
            . e($labels['help'])
            . '</p><a class="button ui-button" href="'
            . e($viewModel['reload_url'])
            . '" target="_blank" rel="noopener">'
            . e($labels['open'])
            . '</a>';
    foreach (['draft', 'latest'] as $section) {
        echo '<h2>' . e($labels[$section]) . '</h2>';
        foreach ($viewModel[$section] as $field => $value) {
            $text = is_array($value)
                ? (string) json_encode(
                    $value,
                    JSON_PRETTY_PRINT
                        | JSON_UNESCAPED_UNICODE
                        | JSON_INVALID_UTF8_SUBSTITUTE,
                )
                : (string) $value;
            echo
                '<label class="ui-field"><span class="ui-field__label">'
                    . e((string) $field)
                    . '</span><textarea class="ui-field__control" readonly rows="3">'
                    . e($text)
                    . '</textarea></label>';
        }
    }
    echo '</section>';
}

/**
 * Render one-time gallery-editor notices prepared by the controller.
 *
 * @param array<string, mixed> $viewModel Controller-prepared notice messages and trusted migration fragment.
 * @return void Renders the prepared gallery-editor notices.
 */
function view_render_admin_gallery_editor_notices(array $viewModel): void
{
    foreach ((array) ($viewModel['messages'] ?? []) as $message) {
        $message = (string) $message;
        if ($message !== '') {
            echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info">' . e($message) . '</div>';
        }
    }
    echo (string) ($viewModel['migration_notice_html'] ?? '');
}

/**
 * Render an isolated manual OFP attachment and reviewed SimBrief dispatch card.
 *
 * The card is outside the gallery-settings form, including when rendered inside
 * the admin side panel. No control mutates dates, route geometry, descriptions,
 * the original imported OFP JSON, or gallery images.
 *
 * @param array{gallery?:array{id?:int,title?:string},has_pdf?:bool,occupied?:bool,
 *     prefill?:array{has_snapshot?:bool,fields?:array<string,array{value?:string,
 *     source?:string}>},action_url?:string,csrf_html?:string,provenance?:string,
 *     pdf_view_url?:string,pdf_download_url?:string,pdf_filename?:string} $viewModel Prepared gallery,
 *     safe dispatch values and validated document actions.
 * @return void Safe, accessible admin-only document controls.
 */
function view_render_admin_simbrief_legacy_panel(array $viewModel): void
{
    $gallery = (array) ($viewModel['gallery'] ?? []);
    $galleryId = (int) ($gallery['id'] ?? 0);
    $galleryTitle = trim((string) ($gallery['title'] ?? ''));
    $hasPdf = !empty($viewModel['has_pdf']);
    $occupied = !empty($viewModel['occupied']);
    $prefill = (array) ($viewModel['prefill'] ?? []);
    $fields = (array) ($prefill['fields'] ?? []);
    $action = (string) ($viewModel['action_url'] ?? '');
    $csrf = (string) ($viewModel['csrf_html'] ?? '');
    $provenance = (string) ($viewModel['provenance'] ?? '');
    $labels = [
        'orig' => t('admin.legacy_ofp.field_orig', 'Departure ICAO'),
        'dest' => t('admin.legacy_ofp.field_dest', 'Arrival ICAO'),
        'date' => t('admin.legacy_ofp.field_date', 'Departure date'),
        'deph' => t('admin.legacy_ofp.field_deph', 'Departure hour (UTC)'),
        'depm' => t('admin.legacy_ofp.field_depm', 'Departure minute (UTC)'),
        'type' => t('admin.legacy_ofp.field_type', 'Aircraft ICAO type'),
        'airline' => t('admin.legacy_ofp.field_airline', 'Airline ICAO'),
        'fltnum' => t('admin.legacy_ofp.field_fltnum', 'Flight number'),
        'callsign' => t('admin.legacy_ofp.field_callsign', 'Callsign'),
        'reg' => t('admin.legacy_ofp.field_reg', 'Aircraft registration'),
        'route' => t('admin.legacy_ofp.field_route', 'Planned route'),
        'fl' => t('admin.legacy_ofp.field_fl', 'Cruise flight level'),
        'altn' => t('admin.legacy_ofp.field_altn', 'Alternate ICAO'),
        'pax' => t('admin.legacy_ofp.field_pax', 'Passengers'),
    ];
    $sourceLabels = [
        'saved_ofp' => t(
            'admin.legacy_ofp.source_saved_ofp',
            'Saved SimBrief snapshot',
        ),
        'route_map' => t(
            'admin.legacy_ofp.source_route_map',
            'Stored route map, verify',
        ),
        'gallery_date' => t(
            'admin.legacy_ofp.source_gallery_date',
            'Gallery date, confirm it is the departure date',
        ),
        'missing' => t(
            'admin.legacy_ofp.source_missing',
            'Unknown, leave blank or enter manually',
        ),
    ];

    echo
        '<details class="ui-disclosure admin-simbrief-legacy-disclosure">'
            . '<summary class="ui-disclosure__summary"><span>'
            . e(t('admin.legacy_ofp.title', 'Legacy flight plan (OFP)'))
            . '</span><span class="ui-chip-badge admin-simbrief-legacy-summary-status" data-ui-state="'
            . ($hasPdf ? 'positive' : ($occupied ? 'caution' : 'neutral'))
            . '">'
            . e($hasPdf
                ? t('admin.legacy_ofp.pdf_present', 'PDF attached')
                : (
                    $occupied
                        ? t('admin.legacy_ofp.pdf_invalid', 'PDF needs repair')
                        : t('admin.legacy_ofp.upload_title', 'Upload OFP PDF')
                ))
            . '</span></summary>'
            . '<section class="ui-disclosure__body admin-simbrief-legacy-card" data-simbrief-legacy-panel aria-label="'
            . e(t('admin.legacy_ofp.title', 'Legacy flight plan (OFP)'))
            . '">';
    echo
        '<p class="ui-field__description">'
            . e(t(
                'admin.legacy_ofp.description',
                'Attach a saved PDF or prepare a new historical SimBrief dispatch for this gallery only. No bulk requests are made.',
            ))
            . '</p>';

    if ($hasPdf) {
        $provenanceLabels = [
            'original_simbrief_import' => t(
                'admin.legacy_ofp.provenance_original',
                'Original saved SimBrief import',
            ),
            'retrospective_user_generated' => t(
                'admin.legacy_ofp.provenance_retrospective',
                'Newly generated retrospective OFP',
            ),
            'manually_supplied' => t(
                'admin.legacy_ofp.provenance_manual',
                'Manually supplied document',
            ),
        ];
        echo
            '<p class="ui-field__description admin-simbrief-legacy-present">'
                . e(
                    $provenanceLabels[$provenance] ?? t(
                        'admin.legacy_ofp.provenance_unspecified',
                        'Existing attachment, origin not recorded',
                    ),
                )
                . '</p>';
        echo '<div class="admin-simbrief-legacy-actions">';
        foreach ([
            'document' => ['pdf_view_url', 'admin.legacy_ofp.view'],
            'download' => ['pdf_download_url', 'admin.legacy_ofp.download'],
        ] as $icon => [$urlKey, $labelKey]) {
            echo
                '<a class="ui-button ui-button--quiet ui-button--icon" href="'
                    . e((string) ($viewModel[$urlKey] ?? ''))
                    . '" aria-label="'
                    . e(t($labelKey))
                    . '" title="'
                    . e(t($labelKey))
                    . '"'
                    . (
                        $icon === 'download'
                            ? ' download="' . e((string) ($viewModel['pdf_filename'] ?? 'simbrief-ofp.pdf')) . '"'
                            : ' target="_blank" rel="noopener noreferrer"'
                    )
                    . '>'
                    . view_music_control_icon($icon)
                    . '</a>';
        }
        echo '</div>';
    } elseif ($occupied) {
        echo
            '<p class="ui-feedback ui-feedback--notice admin-simbrief-legacy-warning" data-ui-state="warning">'
                . e(t(
                    'admin.legacy_ofp.pdf_invalid',
                    'A PDF file exists but failed validation. It will not be served; repair requires explicit replacement.',
                ))
                . '</p>';
    } else {
        echo
            '<p class="ui-feedback" data-ui-state="info">'
                . e(
                    !empty($prefill['has_snapshot'])
                        ? t(
                            'admin.legacy_ofp.pdf_missing_snapshot',
                            'No valid PDF is attached. Saved SimBrief data is available for reviewing the dispatch inputs.',
                        )
                        : t(
                            'admin.legacy_ofp.pdf_missing',
                            'No OFP PDF or saved SimBrief snapshot is available. Fill in only details you can confirm.',
                        ),
                )
                . '</p>';
    }

    // A saved PDF does not prevent an explicitly requested revised dispatch.
    // Re-dispatch only prepares inputs; the archived PDF is never overwritten.
    $reviewLabel = $hasPdf
        ? t(
            'admin.legacy_ofp.revise_existing',
            'Prepare revised OFP in SimBrief',
        )
        : t(
            'admin.legacy_ofp.open_review',
            'Create historical OFP / Open prefilled SimBrief',
        );
    $reviewHelp = $hasPdf
        ? t(
            'admin.legacy_ofp.revise_existing_help',
            'Review or change the flight details, then generate a new plan on the SimBrief site. The current PDF remains unchanged until you explicitly upload and confirm a replacement.',
        )
        : t(
            'admin.legacy_ofp.dispatch_no_generation',
            'You will review the fields here first. SimBrief opens in a new tab, where you must sign in if required and select Generate yourself.',
        );
    echo
        '<div class="admin-simbrief-legacy-actions"><button type="button"'
            . ' class="ui-button ui-button--secondary" data-simbrief-dispatch-open>'
            . view_music_control_icon('document')
            . '<span>' . e($reviewLabel) . '</span></button></div>';
    echo '<p class="ui-field__description">' . e($reviewHelp) . '</p>';

    $uploadAction = $occupied ? 'replace_pdf' : 'upload_pdf';
    if ($hasPdf) {
        echo
            '<details class="ui-disclosure admin-simbrief-legacy-replace"><summary class="ui-disclosure__summary">'
                . e(t(
                    'admin.legacy_ofp.replace_toggle',
                    'Replace existing OFP PDF (separate action)',
                ))
                . '</summary><div class="ui-disclosure__body">';
    } else {
        echo
            '<h4>'
                . e(
                    $occupied
                        ? t(
                            'admin.legacy_ofp.replace_toggle',
                            'Replace existing OFP PDF (separate action)',
                        )
                        : t('admin.legacy_ofp.upload_title', 'Upload OFP PDF'),
                )
                . '</h4>';
    }
    echo
        '<form method="post" enctype="multipart/form-data" action="'
            . e($action)
            . '" data-simbrief-ofp-upload-form>';
    echo
        $csrf
            . '<input type="hidden" name="id" value="'
            . $galleryId
            . '"><input type="hidden" name="simbrief_action" value="'
            . e($uploadAction)
            . '">';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.legacy_ofp.choose_pdf', 'Select PDF (maximum 25 MiB)'))
            . '</span><input class="ui-field__control" type="file" name="simbrief_ofp_pdf" accept=".pdf,application/pdf" required></label>';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t(
                'admin.legacy_ofp.origin_label',
                'Origin of the uploaded PDF (record only)',
            ))
            . '</span><select class="ui-field__control" name="ofp_provenance">';
    echo
        '<option value="retrospective_user_generated">'
            . e(t(
                'admin.legacy_ofp.provenance_retrospective',
                'Newly generated retrospective OFP',
            ))
            . '</option>';
    echo
        '<option value="manually_supplied">'
            . e(t(
                'admin.legacy_ofp.provenance_manual',
                'Manually supplied document',
            ))
            . '</option></select></label>';
    echo
        '<p class="ui-field__description">'
            . e(t(
                'admin.legacy_ofp.provenance_only',
                'This selector only records where the uploaded PDF came from; it does not generate or download one. To create a new plan, use the SimBrief button above, download the PDF there, then select that file here.',
            ))
            . '</p>';
    echo
        '<p class="ui-field__description">'
            . e(t(
                'admin.legacy_ofp.not_original',
                'A newly generated OFP is not the original flight-day plan. Weather, NOTAMs, AIRAC, fuel and routing may differ.',
            ))
            . '</p>';
    if ($occupied) {
        echo
            '<label class="checkbox-label admin-simbrief-legacy-consent"><input type="checkbox" name="confirm_replace" value="1" required> '
                . e(t(
                    'admin.legacy_ofp.confirm_replace',
                    'I confirm I want to replace the existing PDF. This does not modify the saved SimBrief JSON or gallery details.',
                ))
                . '</label>';
    }
    $uploadLabel = $occupied
        ? t('admin.legacy_ofp.replace_button', 'Confirm PDF replacement')
        : t('admin.legacy_ofp.upload_button', 'Attach PDF to this gallery');
    echo
        '<div class="admin-simbrief-legacy-actions"><button type="submit" class="ui-button'
            . ($occupied ? ' ui-button--danger' : ' ui-button--secondary') . '">'
            . view_music_control_icon('upload')
            . '<span>' . e($uploadLabel) . '</span></button></div>'
            . '<output class="ui-feedback" data-ui-state="info" role="status" aria-live="polite" data-simbrief-ofp-upload-status></output></form>';
    if ($hasPdf) {
        echo '</div></details>';
    }

    // The same review workflow remains available when a valid PDF is present.
    // JavaScript mounts a cloned native dialog inside the drawer root or body.
    echo '<template data-simbrief-dispatch-template>';
    echo
        '<dialog class="ui-dialog admin-simbrief-dispatch-dialog" data-simbrief-dispatch-dialog aria-labelledby="admin-simbrief-dispatch-title-'
            . $galleryId
            . '">';
    echo '<form class="ui-dialog__body" method="dialog" data-simbrief-dispatch-form>';
    echo
        '<header class="ui-dialog__header"><h2 class="ui-dialog__title" id="admin-simbrief-dispatch-title-'
            . $galleryId
            . '">'
            . e(t(
                'admin.legacy_ofp.review_title',
                'Review SimBrief dispatch inputs',
            ))
            . '</h2>';
    echo
        '<p>'
            . e(t('admin.legacy_ofp.gallery_identity', 'Gallery'))
            . ': <strong>'
            . e($galleryTitle)
            . '</strong> (#'
            . $galleryId
            . ')</p>';
    echo
        '<p class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
            . e(t(
                'admin.legacy_ofp.historical_warning',
                'This creates a new retrospective flight plan. Historical dates may be unsupported or adjusted by SimBrief. Current weather, AIRAC, routing, NOTAMs and fuel will not match the original flight day.',
            ))
            . '</p>';
    echo
        '<p class="muted">'
            . e(t(
                'admin.legacy_ofp.review_help',
                'Only the edited values below will be sent to the official SimBrief dispatch options page. Fields are not saved to the gallery. Empty optional fields are omitted.',
            ))
            . '</p></header>';
    echo '<div class="admin-simbrief-dispatch-fields">';
    foreach ($labels as $key => $label) {
        $entry = (array) ($fields[$key] ?? []);
        $value = (string) ($entry['value'] ?? '');
        $source = (string) ($entry['source'] ?? 'missing');
        $inputType = $key === 'date'
            ? 'date'
            : (
                in_array($key, ['deph', 'depm', 'fl', 'pax'], true)
                    ? 'number'
                    : 'text'
            );
        $attributes = '';
        if (
            $key === 'deph'
            || $key === 'depm'
            || $key === 'pax'
            || $key === 'fl'
        ) {
            $attributes =
                ' min="0" max="'
                . (
                    $key === 'deph'
                        ? '23'
                        : (
                            $key === 'depm'
                                ? '59'
                                : ($key === 'fl' ? '600' : '999')
                        )
                )
                . '" step="1"';
        }
        if ($key === 'route') {
            $attributes = ' maxlength="500"';
        } elseif ($inputType === 'text') {
            $attributes = ' maxlength="32"';
        }
        $required = in_array($key, ['orig', 'dest'], true) ? ' required' : '';
        $fieldClass =
            'admin-simbrief-dispatch-field'
            . ($key === 'date' ? ' admin-simbrief-dispatch-field-date' : '');
        echo
            '<label class="'
            . $fieldClass . ' ui-field'
                . '"><span class="ui-field__label">'
                . e($label)
                . ($required !== '' ? ' *' : '')
                . '</span>';
        echo
            '<input name="'
                . e($key)
                . '" type="'
                . $inputType
                . '" class="ui-field__control" value="'
                . e($value)
                . '" autocomplete="off"'
                . $attributes
                . $required
                . '>';
        echo
            '<small class="ui-field__description">'
                . e($sourceLabels[$source] ?? $sourceLabels['missing'])
                . '</small></label>';
    }
    echo
        '</div><output class="ui-feedback admin-simbrief-dispatch-error" data-ui-state="error" role="alert" data-simbrief-dispatch-error></output>';
    echo
        '<footer class="ui-dialog__actions"><button type="button" class="ui-button ui-button--secondary" data-simbrief-dispatch-cancel>'
            . e(t('admin.legacy_ofp.cancel', 'Cancel / Back'))
            . '</button>';
    echo
        '<button type="submit" class="ui-button" data-simbrief-dispatch-confirm>'
            . e(t(
                'admin.legacy_ofp.confirm_dispatch',
                'Open SimBrief Dispatch',
            ))
            . '</button></footer>';
    echo '</form></dialog></template>';
    echo '</section></details>';
}

/**
 * Render canonical image rows for a complete table or a bounded deferred batch.
 * @param list<array{id:int,relative_path:string,visibility:string,thumbnail_url:string,preview_url:string,capture_date:string,created_at?:string,move_aria:string,cover_label:string,cover_state?:'off'|'single'|'multi',cover_mode?:'legacy'|'single'|'automatic'|'multi',cover_multi_supported?:bool,edit_url:string,panel_url:string}> $images Prepared row presentation data including the canonical star state and registration time.
 * @param array<string,string> $labels Localized row control labels.
 * @param bool $deferred Whether thumbnail sources belong to the bounded preload owner.
 * @return void Emit identical row actions while optionally withholding thumbnail requests.
 */
function view_render_admin_gallery_image_rows(
    array $images,
    array $labels,
    bool $deferred = false,
): void {
    foreach ($images as $image) {
        $imageId = (int) ($image['id'] ?? 0);
        $relativePath = (string) ($image['relative_path'] ?? '');
        $coverState = (string) (
            $image['cover_state']
            ?? (
                (string) ($image['cover_label'] ?? '') !== '' ? 'single' : 'off'
            )
        );
        $isCover = $coverState !== 'off';
        $isMultiCover = $coverState === 'multi';
        $coverMode = (string) ($image['cover_mode'] ?? 'single');
        $coverMultiSupported = (bool) (
            $image['cover_multi_supported'] ?? false
        );
        $coverLabel = $isMultiCover
            ? (string) ($labels['cover_reset'] ?? 'Use only this photo')
            : (
                $isCover
                    ? (string) (
                        $coverMultiSupported
                            ? $labels['cover_arm'] ?? 'Also select other photos'
                            : $image['cover_label'] ?? 'Title picture'
                    )
                    : (string) (
                        $coverMode === 'multi'
                            ? $labels['cover_add'] ?? 'Add to title pictures'
                            : $labels['set_cover'] ?? 'Set as title picture'
                    )
            );
        echo
            '<tr class="ui-table__row" data-admin-image-order-row data-image-id="'
                . $imageId
                . '" data-image-name="'
                . e($relativePath)
                . '" data-image-captured-at="'
                . e((string) ($image['capture_date'] ?? ''))
                . '" data-image-created-at="'
                . e((string) ($image['created_at'] ?? ''))
                . '"><td class="admin-image-order-cell ui-table__cell"><button type="button" class="admin-image-drag-handle ui-button ui-button--quiet ui-button--icon" data-admin-image-drag-handle aria-label="'
                . e((string) ($image['move_aria'] ?? ''))
                . '" title="'
                . e((string) ($labels['drag_title'] ?? ''))
                . '">↕</button></td>';
        echo
            '<td class="admin-image-thumbnail-cell ui-table__cell"><div class="admin-image-thumbnail"><button type="button" class="admin-image-preview-button" data-admin-image-preview data-preview-src="'
                . e((string) ($image['preview_url'] ?? ''))
                . '" data-preview-name="'
                . e($relativePath)
                . '" data-preview-close-label="'
                . e((string) ($labels['close_preview'] ?? 'Close preview'))
                . '" aria-label="'
                . e(
                    (string) ($labels['preview'] ?? 'Preview')
                        . ' '
                        . $relativePath,
                )
                . '"><img class="admin-thumb" decoding="async" loading="lazy" '
                . ($deferred ? 'data-admin-preload-src' : 'src')
                . '="'
                . e((string) ($image['thumbnail_url'] ?? ''))
                . '" alt=""></button>';
        echo
            '<label class="picture-manager-select-button admin-image-select" title="'
                . e(
                    (string) ($labels['select'] ?? 'Select')
                        . ' '
                        . $relativePath,
                )
                . '"><input type="checkbox" name="image_ids[]" value="'
                . $imageId
                . '" aria-label="'
                . e(
                    (string) ($labels['select'] ?? 'Select')
                        . ' '
                        . $relativePath,
                )
                . '"><span aria-hidden="true">✓</span></label></div></td>';
        echo
            '<td class="ui-table__cell" data-admin-image-name-cell title="'
                . e($relativePath)
                . '"><span class="admin-image-filename">'
                . e($relativePath)
                . '</span></td><td class="admin-image-actions-cell ui-table__cell"><div class="admin-image-row-actions ui-table__actions" role="group" aria-label="'
                . e((string) ($labels['actions'] ?? 'Actions'))
                . '"><span data-admin-image-visibility-cell>';
        view_render_public_admin_visibility_menu([
            'image_bulk' => true,
            'entity_id' => $imageId,
            'kind' => 'image',
            'name' => $relativePath,
            'visibility' => (string) ($image['visibility'] ?? 'unpublished'),
        ]);
        echo
            '</span><span data-admin-image-cover-cell><button type="submit" class="admin-image-cover-button ui-button ui-button--quiet ui-button--icon'
                . ($isCover ? ' is-cover' : '')
                . ($isMultiCover ? ' is-cover-multi' : '')
                . '" name="action" value="cover:'
                . $imageId
                . '" data-admin-image-row-action data-admin-image-cover-star data-cover-state="'
                . e($coverState)
                . '" data-cover-label-single="'
                . e((string) ($labels['set_cover'] ?? 'Set as title picture'))
                . '" data-cover-label-arm="'
                . e(
                    (string) (
                        $labels['cover_arm'] ?? 'Also select other photos'
                    ),
                )
                . '" data-cover-label-add="'
                . e((string) ($labels['cover_add'] ?? 'Add to title pictures'))
                . '" data-cover-label-reset="'
                . e((string) ($labels['cover_reset'] ?? 'Use only this photo'))
                . '" data-image-id="'
                . $imageId
                . '" aria-pressed="'
                . ($isCover ? 'true' : 'false')
                . '" title="'
                . e($coverLabel)
                . '" aria-label="'
                . e($coverLabel . ' ' . $relativePath)
                . '"><span aria-hidden="true">'
                . ($isCover ? '★' : '☆')
                . '</span></button></span>';
        view_render_public_image_admin_edit_link([
            'image_bulk' => true,
            'name' => $relativePath,
            'url' => (string) ($image['edit_url'] ?? ''),
            'panel_url' => (string) ($image['panel_url'] ?? ''),
        ]);
        view_render_public_image_admin_delete_form([
            'image_bulk' => true,
            'name' => $relativePath,
            'image_id' => $imageId,
        ]);
        echo '</div></td></tr>';
    }
}

/**
 * Render the compact top-of-editor loading state independently of the settings form.
 * @param array{gallery_id:int,total:int,requested:bool,endpoint:string,labels:array<string,string>} $viewModel Authorized transport identity and localized progress/retry labels.
 * @return void Emit an indeterminate accessible progress strip and compact retry control.
 */
function view_render_admin_gallery_images_loading(array $viewModel): void
{
    echo
        '<div class="admin-images-preload ui-progress" data-ui-state="preparing" data-gallery-images-preload data-gallery-id="'
            . $viewModel['gallery_id']
            . '" data-total="'
            . $viewModel['total']
            . '" data-requested="'
            . ($viewModel['requested'] ? '1' : '0')
            . '" data-endpoint="'
            . e($viewModel['endpoint'])
            . '"';
    foreach ($viewModel['labels'] as $key => $label) {
        echo ' data-label-' . e($key) . '="' . e($label) . '"';
    }
    echo
        '><progress class="ui-progress__bar ui-progress__bar--compact" data-images-preload-bar max="100" aria-label="'
            . e($viewModel['labels']['preparing'])
            . '"></progress>';
    echo
        '<small class="ui-progress__label" data-images-preload-status>'
            . e($viewModel['labels']['preparing'])
            . '</small><span class="visually-hidden" role="status" aria-live="polite" data-images-preload-announcement></span>';
    echo
        '<button type="button" class="ui-button ui-button--secondary" data-images-preload-retry hidden>'
            . e($viewModel['labels']['retry'])
            . '</button></div>';
}

/**
 * Render an inert Images placeholder with a normal-page compatibility link.
 * @param array{fallback_url:string,label:string} $viewModel Complete editor URL and localized preparing label.
 * @return void Emit the unselected Images panel without image rows or thumbnail requests.
 */
function view_render_admin_gallery_images_placeholder(array $viewModel): void
{
    view_render_admin_tab_panel(
        'admin-edit-images',
        '<p>'
            . e($viewModel['label'])
            . '</p><noscript><a href="'
            . e($viewModel['fallback_url'])
            . '">'
            . e($viewModel['label'])
            . '</a></noscript>',
        false,
    );
}

/**
 * Render a demand-loaded image-dependent tool without evaluating its expensive plan.
 * @param array{endpoint:string,label:string} $viewModel Authenticated tool URL and localized pending label.
 * @return void Emit a placeholder consumed by the shared deferred-tab loader.
 */
function view_render_admin_gallery_tool_placeholder(array $viewModel): void
{
    echo
        '<div data-admin-gallery-tool-placeholder data-endpoint="'
            . e($viewModel['endpoint'])
            . '"><span role="status">'
            . e($viewModel['label'])
            . '</span></div>';
}
