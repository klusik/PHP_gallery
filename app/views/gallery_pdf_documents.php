<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/views/gallery_pdf_documents.php
 * Module Type: View
 * Purpose: Present gallery PDF attachments and explicit conversion destinations.
 * Responsibilities: Render prepared document links, management and progress controls.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);
namespace Gallery\Views;

require_once __DIR__ . '/public_gallery_lightbox.php';

use function Gallery\Core\e;
use function Gallery\Core\format_bytes;
use function Gallery\Services\t;

/**
 * Render a persisted DPI selection and its visible or collapsed guidance.
 * @param int $dpi Current administrator resolution in dots per inch.
 * @param bool $compactHelp Whether to collapse the longer DPI explanation.
 * @return void Emit the select and a visible or collapsible help paragraph.
 */
function view_render_gallery_pdf_resolution(
    int $dpi,
    bool $compactHelp = false,
): void
{
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('pdf.dpi', 'PDF page rendering resolution (DPI)'))
            . '</span><select name="dpi" class="ui-field__control">';
    foreach ([96, 150, 200, 300, 600, 1200, 2400] as $choice) {
        echo
            '<option value="'
                . $choice
                . '"'
                . ($choice === $dpi ? ' selected' : '')
                . '>'
                . $choice
                . ' DPI</option>';
    }
    $help = e(t(
        'pdf.dpi_help',
        'Higher DPI increases dimensions, memory, upload size and'
            . ' processing time. PNG pages are lossless.',
    ));
    echo '</select></label>';
    echo $compactHelp
        ? '<details class="gallery-pdf-help ui-disclosure"><summary class="ui-disclosure__summary">'
            . e(t('pdf.dpi', 'PDF page rendering resolution (DPI)'))
            . '</summary><p class="muted ui-disclosure__body">' . $help . '</p></details>'
        : '<p class="muted">' . $help . '</p>';
}

/**
 * Render explicit page destinations; retaining only the PDF remains the upload default.
 * @param bool $upload Whether the attachment-only option applies to this upload.
 * @return void Emit the conversion destination selector.
 */
function view_render_gallery_pdf_destination(bool $upload): void
{
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('pdf.destination', 'PNG page destination'))
            . '</span><select name="target_mode" class="ui-field__control">';
    if ($upload) {
        echo
            '<option value="none">'
                . e(t('pdf.attach_only', 'Keep PDF only'))
                . '</option>';
    }
    echo
        '<option value="child">'
            . e(t('pdf.private_child', 'Create private subgallery'))
            . '</option>';
    echo
        '<option value="append">'
            . e(t('pdf.append', 'Append after the last photo in this gallery'))
            . '</option></select></label>';
}

/**
 * Render the inline editor list or public document disclosure and conversion controls.
 * @param array{gallery_id:int,admin:bool,editor:bool,action_url:string,
 *     csrf_html:string,operation_key:string,dpi:int,browser_config:string,
 *     language:string,archive_global?:bool,archive_gallery?:bool,
 *     documents:list<array{id:string,title:string,filename:string,size:int,
 *     hidden:bool,version:string,view_url:string,download_url:string,
 *     archive_in_zip?:bool}>} $model Safe documents with source versions for
 *     page-count cache identity.
 * @return void Emit an inline editor table/forms or public media disclosure,
 *     with attachment actions independent of the gallery settings form.
 */
function view_render_gallery_pdf_documents(array $model): void
{
    if (!$model['editor'] && $model['documents'] === []) {
        return;
    }
    $adminEditor = $model['editor'] && $model['admin'];
    $headingClass = $adminEditor ? ' class="ui-table__heading"' : '';
    $cellClass = $adminEditor ? ' ui-table__cell' : '';
    $iconClass = ' ui-button ui-button--quiet ui-button--icon';
    $documentCount = count($model['documents']);
    $label = $model['editor']
        ? 'PDF document editor'
        : 'PDF documents: ' . $documentCount
            . ($documentCount === 1 ? ' document' : ' documents');
    echo
        "\n\n                        <!-- " . $label . " -->\n"
            . '                        <section class="gallery-pdf-documents'
            . ($model['editor'] ? ' gallery-pdf-inline-editor' : '')
            . ' ui-surface ui-surface--translucent'
            . '" data-gallery-pdf-documents>';
    if (!$model['editor']) {
        // Summarize only the controller-authorized list, including its OFP.
        echo
            "\n                            " . '<dl class="gallery-media-summary">'
                . "\n                                <div><dt>"
                . e(t('media_summary.files'))
                . '</dt><dd>'
                . $documentCount
                . "</dd></div>\n                                <div><dt>"
                . e(t('pdf.size'))
                . '</dt><dd>'
                . e(format_bytes((int) array_sum(array_column(
                    $model['documents'],
                    'size',
                ))))
                . "</dd></div>\n                                <div><dt>"
                . e(t('pdf.pages'))
                . '</dt><dd data-pdf-page-total title="'
                . e(t('pdf.pages_unavailable'))
                . '">…</dd></div>'
                    . "\n                            " . '</dl>';
    }
    $surface = $model['editor'] ? 'editor' : 'public';
    $panelId = 'gallery-pdf-list-' . $model['gallery_id'] . '-' . $surface;
    $sharedIcons = count($model['documents']) > 1;
    view_media_panel_start(
        $panelId,
        t('pdf.documents', 'Documents / PDFs'),
        $documentCount,
        view_music_control_icon('document'),
        $model['editor'],
    );
    if ($sharedIcons) {
        // Keep the definitions beside the panel so replacing an editor fragment
        // also replaces its symbols. Single-row panels can draw both icons inline.
        echo "\n                                        " . '<svg class="visually-hidden" width="0" height="0"'
            . ' aria-hidden="true" focusable="false"><defs>';
        foreach (['view', 'download'] as $icon) {
            echo '<symbol id="' . e($panelId . '-' . $icon)
                . '" viewBox="0 0 24 24">' . view_gallery_pdf_icon_geometry($icon)
                . '</symbol>';
        }
        echo '</defs></svg>';
    }
    echo
        "\n                                        " . '<table class="gallery-pdf-table'
            . ($model['admin'] ? ' is-admin' : '')
            . ($adminEditor ? ' ui-table' : '')
            . '">'
                . "\n                                            " . '<colgroup><col class="gallery-pdf-title-column">'
            . '<col class="gallery-pdf-size-column">'
            . '<col class="gallery-pdf-pages-column">'
            . '<col class="gallery-pdf-actions-column"></colgroup>'
                . "\n                                            " . '<thead>'
            . "\n                                                " . '<tr>'
                . "\n                                                    " . '<th scope="col"' . $headingClass . '>'
            . e(t('pdf.title', 'Document title'))
            . '</th>'
                . "\n                                                    " . '<th scope="col"' . $headingClass . '>'
            . e(t('pdf.size', 'Size'))
            . '</th>'
                . "\n                                                    " . '<th scope="col"' . $headingClass . '>'
            . e(t('pdf.pages', 'Pages'))
            . '</th>'
                . "\n                                                    " . '<th scope="col"' . $headingClass . '><span class="visually-hidden">'
            . e(t('common.actions', 'Actions'))
            . "</span></th>\n                                                </tr>\n                                            </thead>\n                                            <tbody>";
    foreach ($model['documents'] as $document) {
        $controlsId =
            'gallery-pdf-controls-'
            . $model['gallery_id']
            . '-'
            . $document['id']
            . '-'
            . ($model['editor'] ? 'editor' : 'public');
        echo
            "\n                                                <tr" . ($adminEditor ? ' class="ui-table__row"' : '')
                . '>'
                    . "\n                                                    " . '<th scope="row" class="gallery-pdf-name'
                . ($adminEditor ? ' ui-table__row-heading' : '') . '">'
                . ($model['editor'] && $model['admin']
                    ? '<div class="gallery-pdf-title" data-pdf-title>' : '')
                . '<a data-pdf-title-link href="'
                . e($document['view_url'])
                . '" title="'
                . e($document['title'])
                . '" data-simbrief-ofp-open data-ofp-url="'
                . e($document['view_url'])
                . '">'
                . e($document['title'])
                . '</a>';
        if ($model['editor'] && $model['admin']) {
            $renameLabel = t('pdf.rename', 'Rename PDF');
            echo '<form method="post" action="' . e($model['action_url'])
                . '" data-pdf-title-form>' . $model['csrf_html']
                . '<input type="hidden" name="id" value="' . (int) $model['gallery_id']
                . '"><input type="hidden" name="document_id" value="' . e($document['id'])
                . '"><input type="hidden" name="pdf_action" value="rename">'
                . '<input type="hidden" name="expected_title" value="' . e($document['title'])
                . '"><input type="hidden" name="pdf_ui_language" value="' . e($model['language'])
                . '"><input class="ui-field__control" data-pdf-title-input type="text" name="pdf_title" hidden required'
                . ' value="' . e($document['title']) . '" aria-label="'
                . e(t('pdf.title', 'Document title')) . '">'
                . '<button type="button" class="gallery-pdf-icon' . $iconClass . '" data-pdf-title-edit'
                . ' title="' . e($renameLabel) . '" aria-label="' . e($renameLabel) . '">'
                . view_gallery_pdf_icon('rename') . '</button>'
                . '<output data-pdf-title-status role="status" aria-live="polite"></output>'
                . '</form>';
        }
        if ($model['editor'] && $model['admin']) echo '</div>';
        if (!empty($document['hidden'])) {
            echo
                '<small class="visually-hidden">'
                    . e(t('pdf.hidden', 'Hidden'))
                    . '</small>';
        }
        echo
            '</th>'
                . "\n                                                    " . '<td class="gallery-pdf-number' . $cellClass . '" data-label="'
                . e(t('pdf.size', 'Size')) . '">'
                . e(format_bytes($document['size']))
                . '</td>'
                    . "\n                                                    " . '<td class="gallery-pdf-number' . $cellClass . '" data-label="'
                . e(t('pdf.pages', 'Pages')) . '">'
                . '<span data-pdf-page-count data-pdf-url="'
                . e($document['view_url'])
                . '" data-pdf-version="'
                . e($document['version'])
                . '" data-page-count-title="'
                . e(t('pdf.pages_unavailable', 'Page count unavailable'))
                . '">—</span></td>'
                    . "\n                                                    " . '<td' . ($adminEditor ? ' class="ui-table__cell"' : '')
                . '><div class="gallery-pdf-actions'
                . ($adminEditor ? ' ui-table__actions" role="group" aria-label="'
                    . e(t('common.actions', 'Actions')) : '')
                . '">';
        echo
            "\n                                                            " . '<a class="gallery-pdf-icon'
                . $iconClass . '"'
                    . "\n                                                                " . 'href="'
                . e($document['view_url'])
                . '"'
                    . "\n                                                                " . 'data-simbrief-ofp-open'
                . "\n                                                                " . 'data-ofp-url="'
                . e($document['view_url'])
                . '"'
                    . "\n                                                                " . 'aria-label="'
                . e(t('pdf.view', 'View PDF'))
                . '"'
                    . "\n                                                                " . 'title="'
                . e(t('pdf.view', 'View PDF'))
                . '">'
                . view_gallery_pdf_icon(
                    'view',
                    $sharedIcons ? $panelId . '-view' : null,
                )
                . '</a>';
        echo
            "\n                                                            " . '<a class="gallery-pdf-icon'
                . $iconClass . '"'
                    . "\n                                                                " . 'href="'
                . e($document['download_url'])
                . '"'
                    . "\n                                                                " . 'download="'
                . e($document['filename'])
                . '"'
                    . "\n                                                                " . 'aria-label="'
                . e(t('pdf.download', 'Download original PDF'))
                . '"'
                    . "\n                                                                " . 'title="'
                . e(t('pdf.download', 'Download original PDF'))
                . '">'
                . view_gallery_pdf_icon(
                    'download',
                    $sharedIcons ? $panelId . '-download' : null,
                )
                . '</a>';
        if ($model['editor'] && $model['admin']) {
            $archiveAllowed = !empty($document['archive_in_zip']);
            $archiveOverride = !empty($model['archive_global'])
                || !empty($model['archive_gallery']);
            $archiveLabel = $archiveAllowed
                ? t('download.archive.item_exclude', 'Exclude from gallery ZIP')
                : t('download.archive.item_include', 'Include in gallery ZIP');
            echo '<form method="post" action="'
                . e((string) $model['action_url'])
                . '" class="gallery-archive-item-form">'
                . $model['csrf_html']
                . '<input type="hidden" name="id" value="'
                . (int) $model['gallery_id']
                . '"><input type="hidden" name="archive_media_action"'
                . ' value="save"><input type="hidden"'
                . ' name="archive_media_scope" value="item">'
                . '<input type="hidden" name="archive_media_kind"'
                . ' value="pdf"><input type="hidden"'
                . ' name="archive_media_item_id" value="'
                . e((string) $document['id'])
                . '"><input type="hidden" name="archive_media_enabled"'
                . ' value="' . ($archiveAllowed ? '0' : '1') . '">'
                . '<button type="submit" class="gallery-pdf-icon' . $iconClass . '"'
                . ' aria-label="' . e($archiveLabel)
                . '" title="' . e($archiveLabel)
                . ($archiveOverride ? ' (global/gallery override)' : '')
                . '" aria-pressed="' . ($archiveAllowed ? 'true' : 'false')
                . '">' . view_gallery_pdf_icon(
                    $archiveAllowed ? 'download' : 'locked',
                    $archiveAllowed && $sharedIcons ? $panelId . '-download' : null,
                )
                . '</button></form>';
        }
        if ($model['admin']) {
            echo
                '<button type="button" class="gallery-pdf-icon' . $iconClass . '"'
                    . ' data-pdf-toggle aria-controls="'
                    . e($controlsId)
                    . '" aria-expanded="false" aria-label="'
                    . e(t('pdf.convert', 'Convert PDF pages to PNG'))
                    . '" title="'
                    . e(t('pdf.convert', 'Convert PDF pages to PNG'))
                    . '">'
                    . view_gallery_pdf_icon('convert')
                    . '</button>';
            $visibilityLabel = !empty($document['hidden'])
                ? t('pdf.show', 'Show PDF to visitors')
                : t('pdf.hide', 'Hide PDF from visitors');
            foreach (['visibility', 'delete'] as $action) {
                $label = $action === 'delete'
                    ? t('pdf.delete', 'Delete PDF')
                    : $visibilityLabel;
                echo
                    '<form method="post" action="'
                        . e($model['action_url'])
                        . '" data-pdf-attachment-form'
                        . (
                            $action === 'delete'
                                ? ' data-pdf-delete-confirm="'
                                . e(t(
                                    'pdf.delete_confirm',
                                    'Delete this original PDF?'
                                        . ' Generated photos and galleries are preserved.',
                                ))
                                . '"'
                                : ''
                        )
                        . '>'
                        . $model['csrf_html'];
                echo
                    '<input type="hidden" name="id" value="'
                        . $model['gallery_id']
                        . '"><input type="hidden" name="document_id" value="'
                        . e($document['id'])
                        . '"><input type="hidden" name="pdf_action" value="'
                        . $action
                        . '"><input type="hidden" name="pdf_surface" value="'
                        . $surface
                        . '"><input type="hidden" name="pdf_ui_language" value="'
                        . e($model['language'])
                        . '">';
                echo
                    $action === 'delete'
                        ? '<input type="hidden" name="confirmed" value="0">'
                        : '<input type="hidden" name="hidden" value="'
                            . (!empty($document['hidden']) ? '0' : '1')
                            . '">';
                echo
                    '<button type="submit" class="gallery-pdf-icon' . $iconClass . '" title="'
                        . e($label)
                        . '" aria-label="'
                        . e($label)
                        . '">'
                        . view_gallery_pdf_icon(
                            $action === 'delete'
                                ? 'delete'
                                : (
                                    !empty($document['hidden'])
                                        ? 'show'
                                        : 'hide'
                                ),
                        )
                        . '</button><output class="ui-feedback" data-ui-state="info" data-pdf-status role="status"></output>'
                        . '</form>';
            }
        }
        echo "</div></td>\n                                                </tr>";
        if ($model['admin']) {
            echo
                "\n                                                " . '<tr id="'
                    . e($controlsId)
                    . '" data-pdf-controls hidden>'
                        . "\n                                                    " . '<td colspan="4">';
            $convertHelp = e(t(
                'pdf.convert_help',
                'Render pages in this browser;'
                    . ' choose a private subgallery or append after this'
                    . ' gallery’s last photo. The original PDF remains'
                    . ' unchanged.',
            ));
            echo $model['editor']
                ? '<details class="gallery-pdf-help ui-disclosure"><summary class="ui-disclosure__summary">'
                    . e(t('pdf.convert', 'Convert PDF pages to PNG'))
                    . '</summary><p class="muted ui-disclosure__body">'
                    . $convertHelp
                    . '</p></details>'
                : '<p class="muted">' . $convertHelp . '</p>';
            echo
                '<form method="post" action="'
                    . e($model['action_url'])
                    . '" data-pdf-convert-form data-pdf-url="'
                    . e($document['view_url'])
                    . '">';
            echo
                '<input type="hidden" name="pdf_ui_language" value="'
                    . e($model['language'])
                    . '"><input type="hidden" name="pdf_surface" value="'
                    . $surface
                    . '">';
            echo
                $model['csrf_html']
                    . '<input type="hidden" name="pdf_action"'
                    . ' value="browser_required">'
                    . '<input type="hidden" name="id" value="'
                    . $model['gallery_id']
                    . '"><input type="hidden" name="document_id" value="'
                    . e($document['id'])
                    . '"><input type="hidden" name="operation_key" value="'
                    . e($model['operation_key'])
                    . '">';
            echo
                '<input type="hidden" name="gallery_id" value="'
                    . $model['gallery_id']
                    . '">'
                    . '<input type="checkbox" hidden checked'
                    . ' name="create_thumbnails" value="1">'
                    . '<input type="checkbox" hidden checked'
                    . ' data-browser-upload-toggle data-browser-upload-config="'
                    . e($model['browser_config'])
                    . '">';
            view_render_gallery_pdf_destination(false);
            view_render_gallery_pdf_resolution(
                $model['dpi'],
                $model['editor'],
            );
            echo
                '<label><input type="checkbox" name="allow_new" value="1"> '
                    . e(t(
                        'pdf.confirm_new',
                        'Create a new result if the source, DPI or destination'
                            . ' differs; preserve earlier results.',
                    ))
                    . '</label>';
            echo
                '<button type="submit" class="gallery-pdf-icon' . $iconClass . '" title="'
                    . e(t('pdf.convert'))
                    . '" aria-label="'
                    . e(t('pdf.convert'))
                    . '">'
                    . view_gallery_pdf_icon('convert')
                    . '</button>'
                    . '<button type="button" class="gallery-pdf-icon' . $iconClass . '"'
                    . ' title="'
                    . e(t('pdf.cancel'))
                    . '" aria-label="'
                    . e(t('pdf.cancel'))
                    . '" data-pdf-cancel hidden>'
                    . view_gallery_pdf_icon('cancel')
                    . '</button><div data-upload-progress hidden></div>'
                    . '<output class="ui-feedback" data-ui-state="info" role="status" aria-live="polite" data-pdf-status>'
                    . '</output></form>';
            if ($model['editor'] && $document['id'] !== 'ofp') {
                echo
                    '<details class="ui-disclosure"><summary class="ui-disclosure__summary">'
                        . e(t('pdf.manage', 'Replace / delete PDF'))
                        . '</summary>'
                        . '<form class="ui-disclosure__body" method="post" enctype="multipart/form-data" action="'
                        . e($model['action_url'])
                        . '" data-pdf-attachment-form>';
                echo
                    $model['csrf_html']
                        . '<input type="hidden" name="id" value="'
                        . $model['gallery_id']
                        . '"><input type="hidden" name="document_id" value="'
                        . e($document['id'])
                        . '">';
                echo
                    '<label>'
                        . e(t('pdf.choose', 'Choose PDF'))
                        . '<input type="file" name="pdf_file"'
                        . ' accept=".pdf,application/pdf"></label><label>'
                        . '<input type="checkbox" name="confirmed" value="1" required> '
                        . e(t(
                            'pdf.confirm_manage',
                            'Confirm replacement or deletion'
                                . ' of this PDF. Generated photos are preserved.',
                        ))
                        . '</label>';
                echo
                    '<button name="pdf_action" value="replace" type="submit"'
                        . ' class="gallery-pdf-icon' . $iconClass . '" title="'
                        . e(t('pdf.replace'))
                        . '" aria-label="'
                        . e(t('pdf.replace'))
                        . '">'
                        . view_gallery_pdf_icon('replace')
                        . '</button>'
                        . '<button name="pdf_action" value="delete" type="submit"'
                        . ' class="gallery-pdf-icon ui-button ui-button--danger ui-button--icon" title="'
                        . e(t('pdf.delete'))
                        . '" aria-label="'
                        . e(t('pdf.delete'))
                        . '">'
                        . view_gallery_pdf_icon('delete')
                        . '</button>'
                        . '<output class="ui-feedback" data-ui-state="info" data-pdf-status role="status" aria-live="polite">'
                        . '</output></form></details>';
            }
            echo "</td>\n                                                </tr>";
        }
    }
    echo "\n                                            </tbody>\n                                        </table>";
    view_media_panel_end($model['editor']);
    echo "\n                        </section>";
}

/**
 * Return a decorative text-sized SVG for one gallery PDF action.
 * @param string $action View, download, convert, upload, replace, cancel,
 *     delete, locked, show, hide or rename action identifier.
 * @param ?string $symbolId Local definition ID when the panel reuses this
 *     action's geometry. Defaults to drawing the geometry directly.
 * @return string SVG markup; accessible names belong to the enclosing control.
 */
function view_gallery_pdf_icon(string $action, ?string $symbolId = null): string
{
    $geometry = $symbolId === null
        ? view_gallery_pdf_icon_geometry($action)
        : '<use href="#' . e($symbolId) . '"></use>';
    return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
        . $geometry . '</svg>';
}

/**
 * Return the canonical geometry for one gallery PDF action.
 * @param string $action PDF action identifier, with the eye glyph as the default.
 * @return string Static SVG paths and shapes.
 */
function view_gallery_pdf_icon_geometry(string $action): string
{
    return match ($action) {
        'rename' => '<path d="m15 4 5 5M4 20l5-1L21 7a2 2 0 0 0-5-5L4 14v6Z"/>',
        'upload' => '<path d="M12 16V3m-5 5 5-5 5 5M4 16v5h16v-5"/>',
        'replace'
            => '<path d="M4 10a8 8 0 0 1 14-4l2 2M20 3v5h-5M20 14a8 8 0 0 1-14 4l-2-2M4 21v-5h5"/>',
        'cancel' => '<path d="m6 6 12 12M6 18 18 6"/>',
        'locked' => '<rect x="5" y="10" width="14" height="11" rx="2"/>'
            . '<path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>',
        'download' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/>',
        'convert'
            => '<path d="M4 4h11v6M4 4v16h16v-9M14 3l6 6h-6M8 13h8m-8 4h5"/>',
        'delete'
            => '<path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>',
        'hide'
            => '<path d="m3 3 18 18M10 5h2c6 0 10 7 10 7s-1 3-4 5M6 6C3 8 2 12 2 12s4 7 10 7h2M9 9a4 4 0 0 0 6 6"/>',
        default => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
    };
}
