<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_uploads.php
 * Module Type: View
 *
 * Purpose:
 *   Renders Admin upload page, side-panel workflows, and upload form fragments.
 *
 * Responsibilities:
 *   - Render upload page and side-panel shells from controller-prepared state
 *   - Render existing-gallery and create-gallery upload forms
 *   - Render browser-assisted upload controls
 *
 * Author:
 *   Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Upload persistence, source validation, gallery lookup, capability detection, CSRF issuance,
 *     option generation, browser config, and mutation response policy remain outside this view.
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
 * Render clipboard instructions and a localized live status for an upload selection.
 * @param bool $panelMode True only for the enhanced right-hand upload drawer.
 * @param bool $showHelp Whether this form needs its own help instead of shared support help.
 * @return void Emit presentation metadata consumed by the clipboard selection module.
 */
function view_render_admin_upload_clipboard_hint(
    bool $panelMode = false,
    bool $showHelp = true,
): void
{
    if ($showHelp) {
        $helpId = $panelMode ? 'admin-upload-panel-clipboard-help' : 'admin-upload-page-clipboard-help';
        echo
            '<details class="gallery-upload-help ui-help"><summary class="ui-help__trigger" aria-label="'
                . e(t('admin.upload.help', 'Upload help'))
                . '" aria-controls="' . $helpId
                . '">?</summary><div class="ui-help__panel" id="'
                . $helpId . '"><p>'
                . e(t('admin.upload.media_files_help'))
                . '</p><p>'
                . e(t(
                    'admin.upload.clipboard_hint',
                    'Choose or drop images, or paste from the clipboard with Ctrl+V (Windows/Linux) or Cmd+V (macOS). Focus the upload area to add images; pasting in text fields edits their text.',
                ))
                . '</p><p>'
                . e(t('pdf.upload.attach_help'))
                . '</p></div></details>';
    }
    echo
        '<p class="ui-feedback" data-ui-state="info" role="status" data-gallery-upload-selection-status data-added="'
            . e(t(
                'admin.upload.clipboard_added',
                'Added {count} clipboard image(s). Submit the form to upload.',
            ))
            . '" data-unavailable="'
            . e(t(
                'admin.upload.clipboard_unavailable',
                'This browser could not add clipboard images. Choose or drop files instead.',
            ))
            . '"></p>';
    // Only enhanced right-side drawer forms get a local thumbnail queue.
    // Full-page forms preserve their native selection and progressive fallback.
    if ($panelMode) {
        $labels = [
            'summary' => t(
                'admin.upload.queue_summary',
                '{count} selected · {size}',
            ),
            'clear' => t('admin.upload.queue_clear', 'Clear selection'),
            'remove' => t('admin.upload.queue_remove', 'Remove {name}'),
            'earlier' => t('admin.upload.queue_earlier', 'Move {name} earlier'),
            'later' => t('admin.upload.queue_later', 'Move {name} later'),
            'empty-file' => t(
                'admin.upload.queue_empty_file',
                'Empty file, upload may fail',
            ),
            'repeated-name' => t(
                'admin.upload.queue_repeated_name',
                'Repeated filename; these are separate selected files',
            ),
            'large-preview' => t(
                'admin.upload.queue_large_preview',
                'Preview skipped for large source',
            ),
            'preview-unavailable' => t(
                'admin.upload.queue_preview_unavailable',
                'Preview unavailable; the original remains selected for upload',
            ),
            'unnamed' => t('admin.upload.queue_unnamed', 'Unnamed image'),
            'unsupported-format' => t(
                'admin.upload.queue_unsupported_format',
                'This format may not be supported for upload',
            ),
            'pdf-document' => t('pdf.queue_document', 'PDF document'),
            'audio-document' => t('music.queue_document'),
            'zip-requires-browser' => t(
                'admin.upload.queue_zip_requires_browser',
                'ZIP requires browser-assisted upload',
            ),
            'browser-format' => t(
                'admin.upload.queue_browser_format',
                'Use classic upload for this format',
            ),
            'large-upload' => t(
                'admin.upload.queue_large_upload',
                'Exceeds the reported per-file server limit ({size})',
            ),
            'assignment-unavailable' => t(
                'admin.upload.clipboard_unavailable',
                'This browser could not add clipboard images. Choose or drop files instead.',
            ),
            'unsent-title' => t(
                'admin.upload.queue_unsent_title',
                'Unsent images',
            ),
            'unsent-warning' => t(
                'admin.upload.queue_unsent_warning',
                'Selected images exist only in this browser. Discard them before leaving this upload panel?',
            ),
            'keep-editing' => t(
                'admin.upload.queue_keep_editing',
                'Continue adding images',
            ),
            'discard' => t(
                'admin.upload.queue_discard',
                'Discard selection and leave',
            ),
        ];
        echo
            '<div class="gallery-upload-queue ui-surface ui-surface--subtle" data-gallery-upload-preview hidden';
        foreach ($labels as $key => $translation) {
            echo ' data-' . $key . '="' . e((string) $translation) . '"';
        }
        echo '></div>';
    }
}

/**
 * Render localized automatic iCloud import controls and their explicit manual alternative.
 * @return void Emit unnamed browser-local URL controls, never bearer transport fields.
 */
function view_render_admin_icloud_source(): void
{
    $labels = [
        'album',
        'link',
        'assisted',
        'invalid',
        'files-required',
        'browser-required',
        'private-required',
        'start',
    ];
    echo '<details class="admin-side-panel-field-wide ui-disclosure" data-icloud-source';
    foreach ($labels as $label) {
        echo
            ' data-'
                . $label
                . '="'
                . e(t('admin.icloud.' . str_replace('-', '_', $label)))
                . '"';
    }
    echo '><summary class="ui-disclosure__summary">' . e(t('admin.icloud.title'))
        . '</summary><div class="ui-disclosure__body">';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.icloud.url'))
            . '</span><input class="ui-field__control" type="url" maxlength="2048" data-icloud-url autocomplete="off" spellcheck="false"></label>';
    echo '<p class="muted">' . e(t('admin.icloud.import_help')) . '</p>';
    echo
        '<button type="button" class="ui-button" data-icloud-validate data-icloud-import>'
            . e(t('admin.icloud.start'))
            . '</button> ';
    echo
        '<button type="button" class="ui-button ui-button--secondary" data-icloud-clear>'
            . e(t('admin.icloud.clear'))
            . '</button>';
    echo '<p class="ui-feedback" data-ui-state="info" role="status" aria-live="polite" data-icloud-status></p>';
    echo
        '<div data-icloud-guidance hidden><p data-icloud-product="photos-link">'
            . e(t('admin.icloud.link_help'))
            . '</p>';
    echo
        '<p data-icloud-product="shared-album">'
            . e(t('admin.icloud.album_help'))
            . '</p>';
    echo
        '</div><details class="ui-disclosure" data-icloud-help><summary class="ui-disclosure__summary">'
            . e(t('admin.icloud.more_options'))
            . '</summary><div class="ui-disclosure__body">';
    echo
        '<p>'
            . e(t('admin.icloud.unavailable_help'))
            . '</p><p>'
            . e(t('admin.icloud.privacy'))
            . '</p>';
    echo
        '<button type="button" class="ui-button ui-button--secondary" data-icloud-open hidden>'
            . e(t('admin.icloud.open'))
            . '</button></div></details> ';
    echo
        '<button type="button" class="ui-button ui-button--secondary" data-icloud-cancel hidden>'
            . e(t('admin.icloud.cancel'))
            . '</button>';
    echo
        '<button type="submit" class="ui-button" data-icloud-retry hidden>'
            . e(t('admin.icloud.retry'))
            . '</button>';
    echo
        '<noscript><p>'
            . e(t('admin.icloud.no_js'))
            . '</p></noscript></div></details>';
}

/**
 * Render the full Admin uploads page.
 *
 * @param array<string,mixed> $viewModel Controller-prepared full upload page.
 * @return void
 */
function view_render_admin_upload_page(array $viewModel): void
{
    $title = (string) ($viewModel['title'] ?? '');
    render_header($title);
    echo
        '<section class="hero ui-surface ui-surface--flat"><h1>'
            . e($title)
            . '</h1><nav class="nav"><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['dashboard_url'] ?? ''))
            . '">'
            . e((string) ($viewModel['dashboard_label'] ?? ''))
            . '</a><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['new_gallery_url'] ?? ''))
            . '">'
            . e((string) ($viewModel['new_gallery_label'] ?? ''))
            . '</a></nav></section>';
    foreach ((array) ($viewModel['notices'] ?? []) as $notice) {
        if ((string) $notice !== '') {
            echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info">'
                . e((string) $notice) . '</div>';
        }
    }
    echo (string) ($viewModel['support_html'] ?? '');
    foreach ((array) ($viewModel['form_fragments'] ?? []) as $fragment) {
        echo (string) $fragment;
    }
    render_footer();
}

/**
 * Render the controller-prepared upload workflow inside the Admin side panel.
 *
 * @param array{create_mode?:bool,notices?:list<string>,support_html?:string,
 *     form_html?:string} $viewModel Prepared mode, notices and trusted fragments.
 * @return void Emit errors, compact support help, and the prepared form.
 */
function view_render_admin_upload_side_panel(array $viewModel): void
{
    echo '<div class="admin-side-panel-stack" data-admin-upload-panel>';
    if (!empty($viewModel['create_mode'])) {
        echo
            '<div class="admin-side-panel-copy"><p class="admin-kicker">'
                . e(t('gallery.workflow', 'Gallery workflow'))
                . '</p><h2>'
                . e(t(
                    'admin.upload.create_gallery_here',
                    'Create gallery here',
                ))
                . '</h2><p class="muted">'
                . e(t(
                    'admin.upload.create_gallery_here_help',
                    'Create a child gallery and upload photos in the same workflow. Photos are optional, so the gallery can still be created empty when needed.',
                ))
                . '</p></div>';
    }
    foreach ((array) ($viewModel['notices'] ?? []) as $notice) {
        if ((string) $notice !== '') {
            echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info">'
                . e((string) $notice) . '</div>';
        }
    }
    echo (string) ($viewModel['form_html'] ?? '');
    echo (string) ($viewModel['support_html'] ?? '');
    echo '</div>';
}

/**
 * Render the controller-prepared browser upload toggle.
 *
 * @param array{disabled?:bool,class_name?:string,encoded_config?:string,help_id:string}
 *     $viewModel Prepared browser capability and encoded processing settings.
 * @return void Emit the enabled or disabled browser-preparation checkbox.
 */
function view_render_admin_upload_browser_checkbox(array $viewModel): void
{
    $disabled = !empty($viewModel['disabled']);
    $label = t(
        'admin.upload.browser_client_upload_label',
        'Prepare thumbnails and ZIP batches in this browser',
    );
    echo
        '<label class="'
            . e((string) ($viewModel['class_name'] ?? 'browser-upload-toggle'))
            . '"><input class="ui-switch" type="checkbox" name="browser_client_upload" value="1" data-browser-upload-toggle data-browser-upload-config="'
            . e((string) ($viewModel['encoded_config'] ?? '{}'))
            . '"'
            . ($disabled ? '' : ' checked')
            . ($disabled ? ' disabled' : '')
            . '> <span>'
            . e($label)
            . '</span></label><details class="ui-help"><summary class="ui-help__trigger" aria-label="'
            . e($label)
            . '" aria-controls="' . e($viewModel['help_id'])
            . '">?</summary><div class="ui-help__panel" id="'
            . e($viewModel['help_id']) . '"><p>'
            . e(t(
                'admin.upload.browser_client_upload_help',
                'Checked by default. When selected photos are present, browser-side processing is strict: preparation failures stop the upload instead of silently switching thumbnail generation to PHP. Uncheck this option to use the standard server-side path.',
            ))
            . '</p><p>'
            . e(t(
                'admin.upload.browser_zip_help',
                'You may also select ZIP archives. Supported images are extracted locally; other entries are skipped. ZIP import never uses the PHP fallback.',
            ))
            . '</p></div></details>';
}

/**
 * Render an existing-gallery upload form with attachment-only PDF defaults and
 *     collapsed opt-in conversion controls.
 *
 * @param array{panel_mode?:bool, action_url?:string,
 *     pdf_attachment_url?:string, music_attachment_url?:string,
 *     music_playlist_url?:string, music_accept_value?:string,
 *     csrf_html?:string, operation_key?:string, gallery_id?:int,
 *     target_title?:string, gallery_options_html?:string, accept_value?:string,
 *     pdf_render_dpi?:int, browser_checkbox_html?:string,
 *     pdf_enabled?:bool,music_enabled?:bool} $viewModel
 *     Controller-prepared target context and image/PDF/music presentation
 *     hints.
 * @return void Emit the native/AJAX-compatible form without resolving domain policy.
 */
function view_render_admin_upload_existing_gallery_form(array $viewModel): void
{
    $panelMode = !empty($viewModel['panel_mode']);
    $pdfEnabled = $viewModel['pdf_enabled'] ?? true;
    $musicAttributes =
        ' data-music-attachment-url="'
        . e((string) ($viewModel['music_attachment_url'] ?? ''))
        . '" data-music-playlist-url="'
        . e((string) ($viewModel['music_playlist_url'] ?? ''))
        . '" data-music-upload-error="'
        . e(t('music.failed'))
        . '" data-music-upload-unknown="'
        . e(t('music.upload_unknown'))
        . '"';
    if ($panelMode) {
        echo
            '<section class="admin-side-panel-card admin-side-panel-upload-card ui-surface ui-surface--translucent">'
                . '<form method="post" action="'
                . e((string) ($viewModel['action_url'] ?? ''))
                . '" enctype="multipart/form-data" class="admin-side-panel-form"'
                . ' data-gallery-upload-form data-pdf-attachment-url="'
                . e((string) ($viewModel['pdf_attachment_url'] ?? ''))
                . '" data-gallery-panel-close-on-success="1"'
                . $musicAttributes
                . '>'
                . (string) ($viewModel['csrf_html'] ?? '');
        echo '<input type="hidden" name="panel" value="1">';
    } else {
        echo
            '<section class="panel ui-surface ui-surface--translucent"><h2>'
                . e(t(
                    'admin.upload.upload_existing_title',
                    'Upload into existing gallery',
                ))
                . '</h2><form method="post" action="'
                . e((string) ($viewModel['action_url'] ?? ''))
                . '" enctype="multipart/form-data" class="form-grid"'
                . ' data-gallery-upload-form data-pdf-attachment-url="'
                . e((string) ($viewModel['pdf_attachment_url'] ?? ''))
                . '"'
                . $musicAttributes
                . '>'
                . (string) ($viewModel['csrf_html'] ?? '');
    }
    echo '<input type="hidden" name="upload_mode" value="existing">';
    echo
        '<input type="hidden" name="operation_key" value="'
            . e((string) ($viewModel['operation_key'] ?? ''))
            . '" data-admin-operation-key>';
    if ($panelMode && (int) ($viewModel['gallery_id'] ?? 0) > 0) {
        echo
            '<input type="hidden" name="gallery_id" value="'
                . (int) $viewModel['gallery_id']
                . '">';
        echo
            '<div class="admin-side-panel-target"><span>'
                . e(t('admin.upload.target_gallery', 'Target gallery'))
                . '</span><strong>'
                . e((string) ($viewModel['target_title'] ?? ''))
                . '</strong></div>';
    } else {
        echo
            '<label class="ui-field'
                . (
                    $panelMode
                        ? ' admin-side-panel-field admin-side-panel-field-wide'
                        : ''
                )
                . '"><span class="ui-field__label">'
                . e(t('admin.upload.gallery', 'Gallery'))
                . '</span><select class="ui-field__control" name="gallery_id" required>'
                . (string) ($viewModel['gallery_options_html'] ?? '')
                . '</select></label>';
    }
    $existingGalleryAccept =
        trim((string) ($viewModel['accept_value'] ?? ''), ',')
        . ($pdfEnabled ? ',.pdf,application/pdf' : '')
        . ','
        . (string) ($viewModel['music_accept_value'] ?? '');
    echo
        '<label tabindex="0" data-gallery-upload-drop-zone'
            . ($panelMode ? ' class="admin-side-panel-file-drop"' : '')
            . '><span class="admin-side-panel-file-title">'
            . e(t('admin.upload.media_files_label', 'Files'))
            . '</span>'
            . '<input name="images[]" type="file" accept="'
            . e($existingGalleryAccept)
            . '" multiple></label>';
    view_render_admin_upload_clipboard_hint($panelMode, false);
    echo '<details class="gallery-upload-advanced ui-disclosure"><summary class="ui-disclosure__summary">'
        . e(t('pdf.upload.advanced', 'Advanced'))
        . '</summary><div class="gallery-upload-advanced-content ui-disclosure__body">';
    if ($pdfEnabled) {
        echo
            '<div class="gallery-upload-pdf-options"'
                . ' data-gallery-upload-pdf-options><h4>'
                . e(t('pdf.documents', 'Documents / PDFs'))
                . '</h4><div data-gallery-upload-pdf-advanced>';
        echo
            '<label><input class="ui-switch" type="checkbox" name="pdf_convert_pages" value="1"'
                . ' data-gallery-upload-pdf-convert> <span>'
                . e(t(
                    'pdf.upload.convert_pages',
                    'Also convert PDF pages to PNG',
                ))
                . '</span></label><p class="muted">'
                . e(t(
                    'pdf.convert_help',
                    'Render pages in this browser; choose a private subgallery'
                        . ' or append them at the end of this gallery.'
                        . ' The original PDF remains unchanged.',
                ))
                . '</p>';
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(t('pdf.destination', 'PNG page destination'))
                . '</span><select class="ui-field__control" name="pdf_target_mode" data-gallery-upload-pdf-target>'
                . '<option value="child">'
                . e(t('pdf.private_child', 'Create private subgallery'))
                . '</option><option value="append">'
                . e(t(
                    'pdf.append',
                    'Append after the last photo in this gallery',
                ))
                . '</option></select></label><label class="ui-field"><span class="ui-field__label">'
                . e(t('pdf.dpi', 'PDF page rendering resolution (DPI)'))
                . '</span><select class="ui-field__control" name="pdf_dpi" data-gallery-upload-pdf-dpi>';
        foreach ([96, 150, 200, 300, 600, 1200, 2400] as $dpi) {
            $selected = $dpi === (int) ($viewModel['pdf_render_dpi'] ?? 150);
            echo
                '<option value="'
                    . $dpi
                    . '"'
                    . ($selected ? ' selected' : '')
                    . '>'
                    . $dpi
                    . ' DPI</option>';
        }
        echo
            '</select><span class="ui-field__description">'
                . e(t(
                    'pdf.dpi_help',
                    'Higher DPI increases dimensions, memory, upload size and'
                        . ' processing time. PNG pages are lossless.',
                ))
                . '</span></label></div></div>';
    }
    view_render_admin_icloud_source();
    echo
        '<label'
            . ($panelMode ? ' class="admin-side-panel-thumbnail-toggle"' : '')
            . '><input class="ui-switch" type="checkbox" name="create_thumbnails" value="1" checked> <span>'
            . e(t(
                'admin.upload.create_thumbnails_after_upload',
                'Create optimized thumbnails after upload',
            ))
            . '</span></label>';
    echo (string) ($viewModel['browser_checkbox_html'] ?? '');
    echo '</div></details>';
    if ($panelMode) {
        echo
            '<div class="admin-side-panel-actions"><button type="submit" class="ui-button" data-gallery-panel-submit data-gallery-upload-submit>'
                . e(t('admin.upload.upload_images', 'Upload'))
                . '</button></div>';
    } else {
        echo
            '<button type="submit" class="ui-button" data-gallery-upload-submit>'
                . e(t('admin.upload.upload_images', 'Upload'))
                . '</button>';
    }
    echo '</form></section>';
}

/**
 * Render the create-gallery upload form from controller-prepared presentation data.
 * @param array{panel_mode?:bool,action_url?:string,csrf_html?:string,
 *     gallery_fields_html?:string,accept_value?:string,
 *     browser_checkbox_html?:string,pdf_attachment_url?:string,
 *     music_attachment_url?:string,music_playlist_url?:string} $viewModel
 *     Prepared gallery fields, accepted originals and transport controls.
 * @return void Emit the native/AJAX-compatible upload controls.
 */
function view_render_admin_upload_new_gallery_form(array $viewModel): void
{
    $panelMode = !empty($viewModel['panel_mode']);
    $attachmentAttributes = ' data-pdf-attachment-url="'
        . e((string) ($viewModel['pdf_attachment_url'] ?? ''))
        . '" data-music-attachment-url="'
        . e((string) ($viewModel['music_attachment_url'] ?? ''))
        . '" data-music-playlist-url="'
        . e((string) ($viewModel['music_playlist_url'] ?? ''))
        . '" data-music-upload-error="' . e(t('music.failed'))
        . '" data-music-upload-unknown="' . e(t('music.upload_unknown')) . '"';
    if (!$panelMode) {
        echo
            '<section class="panel ui-surface ui-surface--translucent"><h2>'
                . e(t(
                    'admin.upload.create_and_upload_title',
                    'Create gallery and upload photos',
                ))
                . '</h2>';
        echo
            '<form method="post" action="'
                . e((string) ($viewModel['action_url'] ?? ''))
                . '" enctype="multipart/form-data" class="form-grid" data-gallery-upload-form'
                . $attachmentAttributes . '>'
                . (string) ($viewModel['csrf_html'] ?? '');
        echo '<input type="hidden" name="upload_mode" value="new">';
        echo (string) ($viewModel['gallery_fields_html'] ?? '');
        echo
            '<label tabindex="0" data-gallery-upload-drop-zone>'
                . e(t('admin.upload.title', 'Upload files'))
                . '<input name="images[]" type="file" accept="'
                . e((string) ($viewModel['accept_value'] ?? ''))
                . '" multiple required></label>';
        view_render_admin_icloud_source();
        view_render_admin_upload_clipboard_hint();
        echo
            '<label><input class="ui-switch" type="checkbox" name="create_thumbnails" value="1" checked> '
                . e(t(
                    'admin.upload.create_thumbnails_after_upload',
                    'Create optimized thumbnails after upload',
                ))
                . '</label>';
        echo (string) ($viewModel['browser_checkbox_html'] ?? '');
        echo
            '<button type="submit" class="ui-button" data-gallery-upload-submit>'
                . e(t(
                    'admin.upload.create_gallery_and_upload',
                    'Create gallery and upload',
                ))
                . '</button></form></section>';
        return;
    }

    echo
        '<section class="admin-side-panel-workflow" data-gallery-panel-workflow>';
    echo
        '<div class="admin-side-panel-progress-anchor" data-gallery-panel-progress-anchor></div>';
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" enctype="multipart/form-data" class="admin-side-panel-form" data-gallery-upload-form data-gallery-panel-close-on-success="1"'
            . $attachmentAttributes . '>'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo '<input type="hidden" name="upload_mode" value="new">';
    echo (string) ($viewModel['gallery_fields_html'] ?? '');
    echo '<div class="admin-side-panel-card admin-side-panel-upload-card ui-surface ui-surface--translucent">';
    echo
        '<div class="admin-side-panel-card-heading"><div><p class="admin-kicker">'
            . e(t('admin.upload.optional_photos', 'Optional photos'))
            . '</p><h3>'
            . e(t('admin.upload.upload_now', 'Upload now'))
            . '</h3></div><p class="muted">'
            . e(t(
                'admin.upload.optional_photos_help',
                'Leave this empty to create only the gallery.',
            ))
            . '</p></div>';
    echo
        '<label tabindex="0" data-gallery-upload-drop-zone class="admin-side-panel-file-drop"><span class="admin-side-panel-file-title">'
            . e(t('admin.upload.title', 'Upload files'))
            . '</span><input name="images[]" type="file" accept="'
            . e((string) ($viewModel['accept_value'] ?? ''))
            . '" multiple><span class="muted">'
            . e(t(
                'admin.upload.multiple_files_help',
                'Multiple files are supported. The existing upload pipeline and thumbnail generation are reused.',
            ))
            . '</span></label>';
    view_render_admin_icloud_source();
    view_render_admin_upload_clipboard_hint($panelMode);
    echo
        '<label class="admin-side-panel-thumbnail-toggle"><input class="ui-switch" type="checkbox" name="create_thumbnails" value="1" checked> <span>'
            . e(t(
                'admin.upload.create_thumbnails_after_upload',
                'Create optimized thumbnails after upload',
            ))
            . '</span></label>';
    echo (string) ($viewModel['browser_checkbox_html'] ?? '');
    echo '</div>';
    echo
        '<div class="admin-side-panel-actions"><button type="submit" class="ui-button" data-gallery-panel-submit data-gallery-upload-submit>'
            . e(t('admin.upload.create_gallery', 'Create gallery'))
            . '</button><p class="muted">'
            . e(t(
                'admin.upload.progress_top_panel_during_upload',
                'Progress appears at the top of this panel during upload.',
            ))
            . '</p></div>';
    echo '</form></section>';
}
