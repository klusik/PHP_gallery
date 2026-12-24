<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/public_gallery_lightbox.php
 * Module Type: View
 *
 * Purpose:
 *   Renders public gallery lightbox attributes, hidden sources, and shell markup.
 *
 * Responsibilities:
 *   - Render lightbox presentation from controller-prepared data
 *   - Render authorized quick-tag controls for the active physical photo source
 *   - Escape all attribute payloads at the presentation boundary
 *   - Keep gallery policy, image lookup, GPS resolution, and vote persistence outside the view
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
 *   - Translation and escaping are presentation-only helpers used by this view.
 *
 * Last Updated:
 *   2026-12-12
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Render controller-prepared playback metadata for an authorized presentation.
 * @param string $snapshotJson Serialized versioned playback settings.
 * @return void Emit one escaped metadata element without looking up policy.
 */
function view_render_presentation_snapshot(string $snapshotJson): void
{
    echo "\n        " . '<meta name="gallery-presentation" content="' . e($snapshotJson) . '">';
}

/**
 * Render values shared by the current lightbox gallery or results fragment.
 * @param array{description_overlay_defaults?:array<string,bool|int|string>,
 *     lightbox_gallery_url?:string} $viewModel Prepared sparse caption defaults
 *     and an optional canonical return URL for a physical gallery.
 * @return string Escaped attributes for the lightbox configuration element.
 */
function view_lightbox_context_data_attributes(array $viewModel): string
{
    $attributes = '';
    $defaults = $viewModel['description_overlay_defaults'] ?? [];
    if ($defaults !== []) {
        $attributes .= "\n                        " . 'data-description-overlay-defaults="'
            . e(json_encode($defaults, JSON_THROW_ON_ERROR)) . '"';
    }
    $galleryUrl = $viewModel['lightbox_gallery_url'] ?? '';
    if ($galleryUrl !== '') {
        $attributes .= "\n                        " . 'data-lightbox-gallery-url="' . e($galleryUrl) . '"';
    }
    return $attributes;
}

/**
 * Build the shared data attributes consumed by the public lightbox.
 *
 * @param array{source_attribute:string,image_id:int,lightbox_index:?int,
 *     gallery_id:int,media_url:string,preview_url:string,page_url:string,
 *     gallery_url:string,title:string,description:string,score:int,vote:int,
 *     image_width:int,image_height:int,voting_allowed:bool,
 *     quality_dimensions:array{preview?:array{int,int},full?:array{int,int}},
 *     description_overlay_override:array<string,bool|int|string>,
 *     map_location:?array{lat:float,lng:float,title?:string,thumb?:string},
 *     source_gallery_id:int,source_gallery_title:string,
 *     source_gallery_breadcrumb:string,source_gallery_url:string,
 *     description_edit_enabled:bool,source_description:string,
 *     description_revision:string,description_source:string,
 *     description_edit_url:string,...} $viewModel Prepared image, feature, and
 *     navigation data. Empty optional values use the shared viewer context.
 * @return string Rendered attribute string.
 */
function view_lightbox_image_data_attributes(array $viewModel): string
{
    $mapLocation = $viewModel['map_location'] ?? null;
    $mapLocationAttribute = is_array($mapLocation)
        ? "\n                            " . 'data-photo-map-location="'
        . e(json_encode(
            $mapLocation,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ))
        . '"'
        : '';
    $votingAttribute = !empty($viewModel['voting_allowed'])
        ? "\n                            " . 'data-voting-allowed="1"'
        : '';
    $lightboxIndex = $viewModel['lightbox_index'] ?? null;
    $indexAttribute = is_int($lightboxIndex)
        ? "\n                            " . 'data-lightbox-index="' . max(0, $lightboxIndex) . '"'
        : '';
    $qualityDimensions = $viewModel['quality_dimensions'] ?? [];
    $qualityAttribute = $qualityDimensions !== []
        ? "\n                            " . 'data-lightbox-quality-dimensions="'
        . e(json_encode($qualityDimensions, JSON_THROW_ON_ERROR))
        . '"'
        : '';
    $descriptionOverlay = $viewModel['description_overlay_override'] ?? [];
    $descriptionOverlayAttribute = $descriptionOverlay !== []
        ? "\n                            " . 'data-description-overlay-override="'
            . e(json_encode($descriptionOverlay, JSON_THROW_ON_ERROR))
            . '"'
        : '';
    $fullUrl = $viewModel['media_url'] ?? '';
    $previewUrl = $viewModel['preview_url'] ?? '';
    $pageUrl = $viewModel['page_url'] ?? '';
    $galleryUrl = $viewModel['gallery_url'] ?? '';
    $description = $viewModel['description'] ?? '';
    $score = (int) ($viewModel['score'] ?? 0);
    $vote = (int) ($viewModel['vote'] ?? 0);
    $sourceGalleryTitle = trim(
        (string) ($viewModel['source_gallery_title'] ?? ''),
    );
    $sourceGalleryBreadcrumb = trim(
        (string) (
            $viewModel['source_gallery_breadcrumb'] ?? $sourceGalleryTitle
        ),
    );
    $sourceGalleryUrl = trim((string) ($viewModel['source_gallery_url'] ?? ''));
    $sourceGalleryAttribute =
        $sourceGalleryTitle !== '' && $sourceGalleryUrl !== ''
            ? "\n                            " . 'data-source-gallery-id="'
            . (int) ($viewModel['source_gallery_id'] ?? 0)
            . '"'
            . "\n                            " . 'data-source-gallery-title="'
            . e($sourceGalleryTitle)
            . '"'
            . "\n                            " . 'data-source-gallery-breadcrumb="'
            . e($sourceGalleryBreadcrumb)
            . '"'
            . "\n                            " . 'data-source-gallery-url="'
            . e($sourceGalleryUrl)
            . '"'
            : '';
    $descriptionEditAllowed = !empty($viewModel['description_edit_enabled']);
    $descriptionRevision = trim((string) ($viewModel['description_revision'] ?? ''));
    $descriptionEditSource = (string) ($viewModel['description_source'] ?? 'source');
    $descriptionEditAttribute = $descriptionEditAllowed
        ? "\n                            " . 'data-description-edit-enabled="1"'
            . "\n                            " . 'data-source-description="'
            . e((string) ($viewModel['source_description'] ?? ''))
            . '"'
                . "\n                            " . 'data-description-revision="'
            . e($descriptionRevision)
            . '"'
                . "\n                            " . 'data-description-source="'
            . e($descriptionEditSource)
            . '"'
                . "\n                            " . 'data-description-edit-url="'
            . e((string) ($viewModel['description_edit_url'] ?? ''))
            . '"'
        : '';

    return (
        (string) ($viewModel['source_attribute'] ?? '')
            . "\n                            " . 'data-image-id="'
            . (int) ($viewModel['image_id'] ?? 0)
            . '"'
            . $indexAttribute
            . "\n                            " . 'data-gallery-id="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '"'
            . "\n                            " . 'data-full-src="'
            . e($fullUrl)
            . '"'
            . ($previewUrl !== '' && $previewUrl !== $fullUrl
                ? "\n                            " . 'data-preview-src="' . e($previewUrl) . '"' : '')
            . $qualityAttribute
            . $descriptionOverlayAttribute
            . ($pageUrl !== '' ? "\n                            " . 'data-page-url="' . e($pageUrl) . '"' : '')
            . ($galleryUrl !== '' ? "\n                            " . 'data-gallery-url="' . e($galleryUrl) . '"' : '')
            . "\n                            " . 'data-title="'
            . e((string) ($viewModel['title'] ?? ''))
            . '"'
            . ($description !== '' ? "\n                            " . 'data-description="' . e($description) . '"' : '')
            . ($score !== 0 ? "\n                            " . 'data-score="' . $score . '"' : '')
            . ($vote !== 0 ? "\n                            " . 'data-user-vote="' . $vote . '"' : '')
            . "\n                            " . 'data-image-width="'
            . (int) ($viewModel['image_width'] ?? 0)
            . '"'
            . "\n                            " . 'data-image-height="'
            . (int) ($viewModel['image_height'] ?? 0)
            . '"'
            . $votingAttribute
            . $mapLocationAttribute
            . $sourceGalleryAttribute
            . $descriptionEditAttribute
    );
}

/**
 * Render an inert vote template for one hidden lightbox source.
 *
 * @param string $voteFormHtml Prepared vote-form HTML.
 * @return void Renders the vote form inside an inert template when non-empty.
 */
function view_render_lightbox_vote_template(string $voteFormHtml): void
{
    if ($voteFormHtml === '') {
        return;
    }
    echo
        '<template data-lightbox-vote-template>'
            . $voteFormHtml
            . '</template>';
}

/**
 * Render hidden ordered lightbox data for paginated galleries.
 *
 * @param array<int, array<string, mixed>> $nodes Prepared hidden source nodes.
 * @return void Emits ordered hidden lightbox source nodes.
 */
function view_render_lightbox_source_nodes(array $nodes): void
{
    echo "\n            " . '<div class="lightbox-source-list" hidden aria-hidden="true">';
    foreach ($nodes as $node) {
        echo "\n                <div " . (string) ($node['attributes'] ?? '') . '>';
        view_render_lightbox_vote_template(
            (string) ($node['vote_form_html'] ?? ''),
        );
        echo "\n                </div>";
    }
    echo "\n            </div>";
}

/**
 * Render the public lightbox shell.
 *
 * @param array{voting_allowed?:bool, maps_allowed?:bool,
 *     slideshow_allowed?:bool, browsing_mode?:string, gallery_map_url?:string,
 *     gallery_map_title?:string, viewer_favourite_html?:string,
 *     quick_tag_enabled?:bool,quick_tag_url?:string,quick_tag_csrf?:string,
 *     presentation?:array{autoplay?:bool,music?:bool,interval?:string,transition?:string}} $viewModel
 *     Prepared visibility flags, browsing mode, map labels/URL, escaped
 *     favourite markup and authorized quick-tag endpoint context.
 * @return void Emits the existing viewer shell and permitted runtime controls.
 */
function view_render_lightbox(array $viewModel): void
{
    $votingAllowed = !empty($viewModel['voting_allowed']);
    $mapsAllowed = !empty($viewModel['maps_allowed']);
    $slideshowAllowed = !empty($viewModel['slideshow_allowed']);
    $presentation = (array) ($viewModel['presentation'] ?? []);
    $presentationAttributes =
        ' data-presentation-autoplay="'
        . ($presentation['autoplay'] ?? true ? '1' : '0')
        . '"'
        . ' data-presentation-music="'
        . ($presentation['music'] ?? true ? '1' : '0')
        . '"'
        . ' data-presentation-interval="'
        . e((string) ($presentation['interval'] ?? 'medium'))
        . '"'
        . ' data-presentation-transition="'
        . e((string) ($presentation['transition'] ?? 'medium'))
        . '"';
    $lightboxBrowsingMode = (string) ($viewModel['browsing_mode'] ?? 'single');
    $galleryMapUrl = (string) ($viewModel['gallery_map_url'] ?? '');
    $galleryMapTitle = (string) ($viewModel['gallery_map_title'] ?? '');
    $viewerFavouriteHtml = (string) ($viewModel['viewer_favourite_html'] ?? '');
    $quickTagToolbarHtml = !empty($viewModel['quick_tag_enabled'])
        ? '<button type="button" class="lightbox-quick-photo-tag-button"'
            . ' data-quick-photo-tag-trigger data-quick-photo-tag-viewer'
            . ' data-quick-tag-available="0" data-quick-tag-url="'
            . e((string) ($viewModel['quick_tag_url'] ?? ''))
            . '" data-quick-tag-csrf="'
            . e((string) ($viewModel['quick_tag_csrf'] ?? ''))
            . '" aria-label="'
            . e(t('quick_photo_tags.add', 'Add photo tags'))
            . '" aria-haspopup="dialog" aria-expanded="false" title="'
            . e(t('quick_photo_tags.add', 'Add photo tags'))
            . '" hidden>'
            . view_admin_menu_icon('tags')
            . '<span class="visually-hidden">'
            . e(t('quick_photo_tags.add', 'Add photo tags'))
            . '</span></button>'
        : '';
    $quickTagHudHtml = $quickTagToolbarHtml === ''
        ? ''
        : str_replace(
            'lightbox-quick-photo-tag-button',
            'lightbox-quick-photo-tag-button lightbox-hud',
            $quickTagToolbarHtml,
        );
    $descriptionEditToolbarHtml = !empty($viewModel['description_edit_enabled'])
        ? '<button type="button" class="lightbox-description-edit-button"'
            . ' data-lightbox-description-edit aria-label="'
            . e(t('lightbox.edit_description', 'Edit description'))
            . '" aria-haspopup="dialog" aria-expanded="false" title="'
            . e(t('lightbox.edit_description', 'Edit description'))
            . '">' . view_admin_menu_icon('rename')
            . '<span class="visually-hidden">'
            . e(t('lightbox.edit_description', 'Edit description'))
            . '</span></button>'
        : '';
    $descriptionEditHudHtml = $descriptionEditToolbarHtml === ''
        ? ''
        : str_replace(
            'lightbox-description-edit-button',
            'lightbox-description-edit-button lightbox-hud',
            $descriptionEditToolbarHtml,
        );

    $votePanelHtml = $votingAllowed
        ? '<div class="lightbox-vote-panel" data-lightbox-vote-panel hidden></div>'
        : '';
    $galleryMapAttributes = $galleryMapUrl !== ''
        ? ' data-lightbox-gallery-map-url="'
        . e($galleryMapUrl)
        . '" data-lightbox-gallery-map-title="'
        . e($galleryMapTitle)
        . '"'
        : '';
    $zoomControlsHtml =
        "\n                            " . '<span class="lightbox-zoom-controls" data-lightbox-zoom-controls role="group" aria-label="'
        . e(t('lightbox.zoom_controls', 'Image zoom'))
        . '"><button type="button" data-lightbox-action="zoom-out" aria-label="'
        . e(t('lightbox.zoom_out', 'Zoom out'))
        . '" title="'
        . e(t('lightbox.zoom_out', 'Zoom out'))
        . '">−</button><button type="button" data-lightbox-action="zoom-reset" aria-label="'
        . e(t('lightbox.zoom_reset', 'Reset zoom'))
        . '" title="'
        . e(t('lightbox.zoom_reset', 'Reset zoom'))
        . '"><span data-lightbox-zoom-status aria-hidden="true">100%</span></button><button type="button" data-lightbox-action="zoom-in" aria-label="'
        . e(t('lightbox.zoom_in', 'Zoom in'))
        . '" title="'
        . e(t('lightbox.zoom_in', 'Zoom in'))
        . '">+</button></span>';
    $zoomHudControlsHtml =
        "\n                " . '<span class="lightbox-zoom-controls lightbox-zoom-controls-hud lightbox-hud" data-lightbox-zoom-controls role="group" aria-label="'
        . e(t('lightbox.zoom_controls', 'Image zoom'))
        . '"><button type="button" data-lightbox-action="zoom-out" aria-label="'
        . e(t('lightbox.zoom_out', 'Zoom out'))
        . '" title="'
        . e(t('lightbox.zoom_out', 'Zoom out'))
        . '">−</button><button type="button" data-lightbox-action="zoom-reset" aria-label="'
        . e(t('lightbox.zoom_reset', 'Reset zoom'))
        . '" title="'
        . e(t('lightbox.zoom_reset', 'Reset zoom'))
        . '"><span data-lightbox-zoom-status aria-hidden="true">100%</span></button><button type="button" data-lightbox-action="zoom-in" aria-label="'
        . e(t('lightbox.zoom_in', 'Zoom in'))
        . '" title="'
        . e(t('lightbox.zoom_in', 'Zoom in'))
        . '">+</button></span>';
    $slideshowToolbarHtml = $slideshowAllowed
        ? "\n                            " . '<button type="button" class="lightbox-slideshow-link" data-lightbox-action="slideshow" aria-label="'
        . e(t('lightbox.toggle_slideshow', 'Toggle slideshow'))
        . '" title="'
        . e(t('lightbox.toggle_slideshow', 'Toggle slideshow'))
        . '" aria-pressed="false">S '
        . e(t('lightbox.slideshow', 'slideshow'))
        . '</button>'
        : '';
    $slideshowHudHtml = $slideshowAllowed
        ? "\n                " . '<button type="button" class="lightbox-slideshow-button lightbox-hud" data-lightbox-action="slideshow" aria-label="'
        . e(t('lightbox.toggle_slideshow', 'Toggle slideshow'))
        . '" title="'
        . e(t('lightbox.toggle_slideshow', 'Toggle slideshow'))
        . '" aria-pressed="false">S</button>'
        : '';
    $slideshowSpeedHtml = '';
    if ($slideshowAllowed) {
        $slideshowSpeedHtml =
            "\n\n                <!-- Slideshow settings -->\n"
            . '                <div class="lightbox-slideshow-speeds lightbox-hud" data-lightbox-slideshow-speeds hidden>'
            . '<span class="visually-hidden" id="lightbox-slideshow-speed-help">'
            . e(t(
                'lightbox.slideshow_speed_help',
                'Changes take effect immediately. Use arrow keys to choose Fast, Medium or Slow.',
            ))
            . '</span>';
        foreach ([
            [
                'value' => 'interval',
                'label' => t(
                    'lightbox.slideshow_photo_speed',
                    'Photo change speed',
                ),
            ],
            [
                'value' => 'transition',
                'label' => t(
                    'lightbox.slideshow_transition_speed',
                    'Transition speed',
                ),
            ],
        ] as $speedControl) {
            $controlId = 'lightbox-slideshow-speed-' . $speedControl['value'];
            $slideshowSpeedHtml .=
                "\n                    " . '<label class="lightbox-slideshow-speed">'
                . '<span id="'
                . e($controlId)
                . '-label" title="'
                . e($speedControl['label'])
                . '">'
                . e($speedControl['label'])
                . '</span>'
                . "\n                        " . '<input type="range" min="0" max="2" step="1" value="1" data-lightbox-slideshow-speed="'
                . e($speedControl['value'])
                . '"'
                . ' aria-labelledby="'
                . e($controlId)
                . '-label" aria-describedby="lightbox-slideshow-speed-help"'
                . ' aria-valuetext="'
                . e(t('lightbox.slideshow_speed_medium', 'Medium'))
                . '">'
                . "\n                        " . '<span class="lightbox-slideshow-speed-options" aria-hidden="true">'
                . '<span data-lightbox-speed-option>'
                . e(t('lightbox.slideshow_speed_slow', 'Slow'))
                . '</span>'
                . '<span data-lightbox-speed-option class="is-selected">'
                . e(t('lightbox.slideshow_speed_medium', 'Medium'))
                . '</span>'
                . '<span data-lightbox-speed-option>'
                . e(t('lightbox.slideshow_speed_fast', 'Fast'))
                . '</span>'
                . '</span></label>';
        }
        $slideshowSpeedHtml .= '</div>';
    }
    $manualTransitionHtml =
        "\n                    " . '<div class="lightbox-manual-transition lightbox-hud"'
        . ' data-lightbox-manual-transition hidden>'
        . '<span class="visually-hidden" id="lightbox-manual-transition-help">'
        . e(t(
            'lightbox.manual_transition_help',
            'Choose how long manual fullscreen photo changes fade.',
        ))
        . '</span>'
        . "\n                    " . '<label class="lightbox-slideshow-speed">'
        . '<span id="lightbox-manual-transition-label" title="'
        . e(t('lightbox.manual_transition_duration', 'Manual transition'))
        . '">'
        . e(t('lightbox.manual_transition_duration', 'Manual transition'))
        . '</span>'
        . "\n                        " . '<input type="range" min="0" max="4" step="1" value="1"'
        . ' data-lightbox-manual-transition-duration'
        . ' aria-labelledby="lightbox-manual-transition-label"'
        . ' aria-describedby="lightbox-manual-transition-help"'
        . ' aria-valuetext="'
        . e(t('lightbox.transition_speed_fast', 'Fast'))
        . '">'
        . "\n                        " . '<span class="lightbox-slideshow-speed-options" aria-hidden="true">'
        . '<span data-lightbox-speed-option>'
        . e(t('lightbox.transition_speed_off', 'Off'))
        . '</span><span data-lightbox-speed-option class="is-selected">'
        . e(t('lightbox.transition_speed_fast', 'Fast'))
        . '</span><span data-lightbox-speed-option>'
        . e(t('lightbox.transition_speed_medium', 'Medium'))
        . '</span><span data-lightbox-speed-option>'
        . e(t('lightbox.transition_speed_slow', 'Slow'))
        . '</span><span data-lightbox-speed-option>'
        . e(t('lightbox.transition_speed_long', 'Very slow'))
        . '</span></span></label></div>';
    $helpShortcuts = $slideshowAllowed
        ? t(
            'lightbox.help_shortcuts',
            '←/→ photos, Shift+←/→ ±10 photos, +/− zoom, 0 reset, F fullscreen, M map, S slideshow, X close',
        )
        : t(
            'lightbox.help_shortcuts_no_slideshow',
            '←/→ photos, Shift+←/→ ±10 photos, +/− zoom, 0 reset, F fullscreen, M map, X close',
        );

    echo
        "\n\n            <!-- PHOTO VIEWER -->\n"
            . "            " . '<div class="lightbox"'
                . "\n"
            . "                " . 'role="dialog"'
                . "\n"
            . '                aria-label="'
            . e(t('lightbox.viewer_label', 'Photo viewer'))
            . '"'
                . "\n                " . 'data-lightbox'
            . "\n                " . 'data-lightbox-browsing-mode="'
            . e($lightboxBrowsingMode)
            . '"'
                . "\n                " . 'data-lightbox-maps-enabled="'
            . ($mapsAllowed ? '1' : '0')
            . '"'
                . "\n                " . 'data-lightbox-slideshow-enabled="'
            . ($slideshowAllowed ? '1' : '0')
            . '"'
            . $galleryMapAttributes
            . $presentationAttributes
            . "\n                " . 'data-lightbox-slideshow-visible-ms="2000"'
            . "\n                " . 'data-lightbox-slideshow-transition-ms="1000"'
            . "\n                " . 'data-lightbox-zoom-status-template="'
            . e(t('lightbox.zoom_status', 'Zoom {percent}'))
            . '"'
                . "\n                " . 'hidden>';
    // Activation needs an explicit action even when the link hides its HUD.
    echo
        "\n\n                <!-- Presentation activation -->\n"
            . '                <section class="presentation-consent ui-surface ui-surface--media ui-surface--elevated"'
            . ' data-presentation-consent data-modal-focus-scope'
            . ' role="group" aria-labelledby="presentation-consent-title" hidden>'
            . "\n                    " . '<h2 id="presentation-consent-title">'
            . e(t('presentation.confirm_start', 'Start presentation'))
            . '</h2>'
            . '<p>'
            . e(t(
                'presentation.activation_help',
                'Your browser needs a click to start with the link settings.',
            ))
            . '</p>'
            . "\n                    " . '<div class="presentation-consent-actions"><button type="button" class="ui-button ui-button--quiet"'
            . ' data-presentation-confirm>'
            . view_music_control_icon('play')
            . '<span>'
            . e(t('presentation.confirm_start', 'Start presentation'))
            . '</span></button><button type="button" class="ui-button ui-button--quiet ui-button--icon" data-presentation-cancel'
            . ' aria-label="'
            . e(t('lightbox.close', 'Close'))
            . '"'
            . ' title="'
            . e(t('lightbox.close', 'Close'))
            . '"><span aria-hidden="true">×</span></button>'
            . "</div>\n                </section>";
    echo
        "\n\n                <!-- Lightbox navigation -->\n"
            . '                <button class="lightbox-close lightbox-hud" type="button" data-lightbox-action="close">'
            . e(t('lightbox.close', 'Close'))
            . '</button>';
    echo
        "\n                " . '<span class="lightbox-mobile-counter lightbox-hud" data-lightbox-counter aria-hidden="true"></span>';
    echo
        "\n                " . '<button type="button" class="lightbox-nav lightbox-previous lightbox-hud" data-lightbox-action="previous" aria-label="'
            . e(t('lightbox.previous_image', 'Previous image'))
            . '">&lt;</button>';
    echo
        "\n\n                <!-- Image stage and progressive loading -->\n"
            . '                <figure>'
            . "\n                    " . '<button type="button"'
            . "\n                        " . 'class="lightbox-stage-link"'
            . "\n                        data-lightbox-stage"
            . "\n                        data-lightbox-zoom-viewport"
            . "\n                        " . 'aria-label="'
            . e(t(
                'lightbox.toggle_fullscreen_image',
                'Toggle fullscreen image',
            ))
            . '">'
                . "\n                        " . '<span class="lightbox-initial-loader"'
            . "\n                            data-lightbox-initial-loader"
            . "\n                            " . 'data-lightbox-loading-count-template="'
            . e(t(
                'lightbox.initial_loader_count',
                'Preparing photo {current} of {total}',
            ))
            . '"'
                . "\n                            " . 'role="status"'
            . "\n                            " . 'aria-live="polite"'
            . "\n                            hidden>"
            . "\n                            " . '<span class="lightbox-initial-loader-label"'
            . ' data-lightbox-initial-loader-label>'
            . e(t('lightbox.initial_loader', 'Preparing gallery...'))
            . '</span>'
            . "\n                            " . '<span class="lightbox-initial-loader-track" aria-hidden="true">'
            . '<span class="lightbox-initial-loader-fill" data-lightbox-initial-loader-fill></span></span>'
            . "\n                            " . '<span class="lightbox-initial-loader-count"'
            . ' data-lightbox-initial-loader-count></span>'
            . "\n                        </span>"
            . "\n                        " . '<span class="lightbox-zoom-surface" data-lightbox-zoom-surface>'
            . "\n                            " . '<img decoding="async" data-lightbox-img alt="">'
            . "\n                            " . '<span class="description-overlay"'
            . ' data-lightbox-description-overlay hidden aria-hidden="true"></span>'
            . "\n                        </span>"
            . "\n                    </button>"
            . "\n                    " . '<div class="lightbox-strip" data-lightbox-strip aria-label="'
            . e(t('lightbox.picture_strip_label', 'Nearby photos'))
            . '" hidden><div class="lightbox-strip-track" data-lightbox-strip-track></div></div>'
                . "\n                    " . '<figcaption class="lightbox-meta">'
                . "\n                        " . '<div class="lightbox-toolbar"><span class="lightbox-counter" data-lightbox-counter></span>'
            . $zoomControlsHtml
            . $quickTagToolbarHtml
            . $descriptionEditToolbarHtml
            . "\n                            " . '<button type="button" class="lightbox-fullscreen-link" data-lightbox-action="fullscreen" aria-label="'
            . e(t('lightbox.toggle_fullscreen', 'Toggle fullscreen'))
            . '" title="'
            . e(t('lightbox.toggle_fullscreen', 'Toggle fullscreen'))
            . '">F '
            . e(t('lightbox.fullscreen', 'fullscreen'))
            . '</button>'
            . $slideshowToolbarHtml
            . "\n                            " . '<button type="button" class="lightbox-map-button" data-lightbox-map hidden>&#128205; '
            . e(t('lightbox.map', 'Map'))
            . '</button>'
                . "\n                            " . '<button type="button" class="lightbox-help-button" data-lightbox-action="help" aria-expanded="false" aria-label="'
            . e(t('lightbox.help_label', 'Show controls and photo description'))
            . '" title="'
            . e(t('lightbox.help_label', 'Show controls and photo description'))
            . '">?</button>'
            . $viewerFavouriteHtml
            . $votePanelHtml
            . '</div>'
                . "\n                        " . '<h2 data-lightbox-title></h2>'
                . "\n                        " . '<p class="lightbox-source-gallery" data-lightbox-source-gallery data-source-gallery-label="'
            . e(t('smart_gallery.source_gallery', 'Source gallery'))
            . '" hidden></p>'
                . "\n                        " . '<div class="lightbox-help-panel" data-lightbox-help-panel hidden><strong>'
            . e(t('lightbox.help_title', 'Controls'))
            . '</strong><span>'
            . e($helpShortcuts)
            . '</span><div class="lightbox-help-description" data-lightbox-help-description hidden><strong>'
            . e(t('lightbox.photo_description', 'Photo description'))
            . '</strong><p id="lightbox-photo-description" data-lightbox-help-description-text></p>'
            . '</div></div>'
                . "\n                    " . '</figcaption>'
                . "\n                    " . '<div class="lightbox-map-split" data-lightbox-map-split hidden><button type="button" class="lightbox-map-split-close" data-lightbox-map-split-close aria-label="'
            . e(t('lightbox.close_map_split', 'Close map split'))
            . '">'
            . e(t('lightbox.close_map', 'Close map'))
            . '</button>'
                . "\n                        " . '<div class="lightbox-map-split-title" data-lightbox-map-split-title></div>'
                . "\n                        " . '<div class="lightbox-map-split-canvas" data-lightbox-map-split-canvas></div>'
                . "\n                        " . '<div class="lightbox-map-split-nav" aria-label="'
            . e(t(
                'lightbox.map_photo_navigation',
                'Photo navigation while map is open',
            ))
            . '"><button type="button" class="lightbox-map-split-nav-button" data-lightbox-action="previous">'
            . e(t('lightbox.previous_photo_short', '← Previous photo'))
            . '</button><button type="button" class="lightbox-map-split-nav-button" data-lightbox-action="next">'
            . e(t('lightbox.next_photo_short', 'Next photo →'))
            . "</button></div></div>\n                </figure>";
    echo
        "\n                " . '<button type="button" class="lightbox-nav lightbox-next lightbox-hud" data-lightbox-action="next" aria-label="'
            . e(t('lightbox.next_image', 'Next image'))
            . '">&gt;</button>';
    echo
        "\n                " . '<button type="button" class="lightbox-fullscreen-button lightbox-hud" data-lightbox-action="fullscreen" aria-label="'
            . e(t('lightbox.toggle_fullscreen', 'Toggle fullscreen'))
            . '" title="'
            . e(t('lightbox.toggle_fullscreen', 'Toggle fullscreen'))
            . '">F</button>';
    echo $descriptionEditHudHtml;
    echo $slideshowHudHtml;
    if (!empty($viewModel['description_edit_enabled'])) {
        echo "\n\n                <!-- Photo description editor -->\n"
            . '                <dialog class="ui-dialog ui-dialog--anchored lightbox-help-panel lightbox-description-dialog"'
            . ' data-lightbox-description-dialog data-ui-admin-scope'
            . ' data-description-edit-csrf="'
            . e((string) ($viewModel['description_edit_csrf'] ?? ''))
            . '" aria-labelledby="lightbox-description-label">'
            . "\n                    " . '<form class="ui-dialog__body" method="dialog" data-lightbox-description-form>'
                . "\n                        " . '<label class="ui-dialog__title" id="lightbox-description-label"'
            . ' for="lightbox-description-field">'
            . e(t('lightbox.photo_description', 'Photo description'))
            . '</label>'
                . "\n                        " . '<textarea class="ui-field__control" id="lightbox-description-field"'
            . ' data-lightbox-description-field rows="4"></textarea>'
            . "\n                        " . '<div role="status" aria-atomic="true">'
            . '<p class="ui-feedback lightbox-description-status" data-ui-state="unsaved" data-lightbox-description-status hidden></p></div>'
            . "\n                        " . '<div class="ui-dialog__actions lightbox-description-actions"><button type="button"'
            . ' class="ui-button ui-button--secondary" data-lightbox-description-cancel'
            . ' aria-label="' . e(t('lightbox.description_cancel', 'Cancel'))
            . '" title="' . e(t('lightbox.description_cancel', 'Cancel')) . '">'
            . view_admin_menu_icon('close')
            . '<span>'
            . e(t('lightbox.description_cancel', 'Cancel'))
            . '</span></button><button type="submit" class="ui-button"'
            . ' data-lightbox-description-save aria-label="'
            . e(t('lightbox.description_save', 'Save')) . '" title="'
            . e(t('lightbox.description_save', 'Save')) . '">'
            . view_admin_menu_icon('save')
            . '<span data-lightbox-description-save-label>'
            . e(t('lightbox.description_save', 'Save'))
            . "</span></button></div></form>\n                </dialog>"
            . '<span class="visually-hidden ui-feedback" role="status" data-ui-state="info" data-lightbox-description-receipt></span>';
    }
    echo $quickTagHudHtml;
    echo $slideshowSpeedHtml;
    echo "\n\n                <!-- Transition and music controls -->\n"
        . '                <div class="lightbox-hud-panel-stack">';
    echo $manualTransitionHtml;
    echo view_music_player_controls(true);
    echo '</div>';
    echo
        "\n                " . '<button type="button" class="lightbox-map-hud-button lightbox-hud" data-lightbox-map aria-label="'
            . e(t('lightbox.map', 'Map'))
            . '" title="'
            . e(t('lightbox.map', 'Map'))
            . '" hidden>M</button>';
    echo $zoomHudControlsHtml;
    echo
        "\n                " . '<span class="visually-hidden" data-lightbox-zoom-announcement role="status" aria-live="polite">'
            . e(t('lightbox.zoom_status', 'Zoom {percent}', [
                'percent' => '100%',
            ]))
            . '</span>';
    echo
        "\n                " . '<button type="button" class="lightbox-mobile-fullscreen-button" data-lightbox-action="fullscreen" aria-label="'
            . e(t('lightbox.toggle_fullscreen', 'Toggle fullscreen'))
            . '" title="'
            . e(t('lightbox.toggle_fullscreen', 'Toggle fullscreen'))
            . '">&#9974;</button>';
    echo "\n            </div>";
}

/**
 * Return one conventional compact player symbol from the fixed presentation set.
 * @param string $action Fixed playback, download, search, add or editor action symbol.
 * @return string Decorative SVG markup; unknown actions return an empty string.
 */
function view_music_control_icon(string $action): string
{
    if ($action === 'save') {
        return view_admin_menu_icon('save');
    }
    $shape = match ($action) {
        'play'
            => '<path d="m8 5 11 7-11 7Z" fill="currentColor" stroke="none"/>',
        'stop' => '<rect x="6" y="6" width="12" height="12" rx="1"'
            . ' fill="currentColor" stroke="none"/>',
        'previous' => '<path d="M5 5v14m13-14L7 12l11 7Z"/>',
        'next' => '<path d="M19 5v14M6 5l11 7-11 7Z"/>',
        'download' => '<path d="M12 3v12m-5-5 5 5 5-5M5 16v5h14v-5"/>',
        'upload' => '<path d="M12 16V3m-5 5 5-5 5 5M5 16v5h14v-5"/>',
        'share' => '<path d="M12 15V2m-5 5 5-5 5 5M7 11H4v10h16V11h-3"/>',
        'copy' => '<rect x="8" y="8" width="13" height="13" rx="2"/>'
            . '<path d="M16 8V3H3v13h5"/>',
        'document' => '<path d="M5 3h9l5 5v13H5ZM14 3v6h5M8 13h8m-8 4h6"/>',
        'music' => '<path d="M9 18V5l11-2v13M9 9l11-2"/>'
            . '<ellipse cx="6" cy="18" rx="3" ry="2"/>'
            . '<ellipse cx="17" cy="16" rx="3" ry="2"/>',
        'search' => '<circle cx="10.5" cy="10.5" r="6.5"/>'
            . '<path d="m16 16 5 5"/>',
        'add' => '<path d="M12 5v14m-7-7h14"/>',
        'locked' => '<rect x="5" y="10" width="14" height="11" rx="2"/>'
            . '<path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>',
        'up' => '<path d="M12 20V4m-6 6 6-6 6 6"/>',
        'down' => '<path d="M12 4v16m-6-6 6 6 6-6"/>',
        'delete'
            => '<path d="M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/>',
        default => '',
    };
    return $shape === ''
        ? ''
        : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor"'
        . ' stroke-width="1.7" stroke-linecap="round"'
        . ' stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . $shape
        . '</svg>';
}

/**
 * Render one configurable disclosure for explicit persistent link creation.
 * @param string $url Controller-prepared localized presentation snapshot URL.
 * @param string $identity Safe unique public/editor identity for fragment reuse.
 * @param string $csrf Controller-prepared session CSRF token; empty for isolated
 *     render consumers that cannot issue a persistent share request.
 * @return string Native disclosure, playback controls and selectable copy field.
 */
function view_presentation_share(
    string $url,
    string $identity,
    string $csrf = '',
): string {
    $label = t('presentation.share');
    $html =
        "\n                        " . '<details class="gallery-media-widget presentation-share-widget ui-disclosure ui-disclosure--popover"'
        . ' data-gallery-media-widget data-presentation-share-widget>'
        . "\n                            " . '<summary class="music-icon ui-disclosure__summary" aria-label="'
        . e($label)
        . '" title="'
        . e($label)
        . '" aria-expanded="false">'
        . view_music_control_icon('share')
        . '</summary>'
        . "\n                            " . '<section class="gallery-media-panel presentation-share-panel ui-surface ui-surface--media ui-surface--elevated" id="'
        . e('presentation-share-' . $identity)
        . '" data-gallery-media-panel'
        . ' data-presentation-share-panel data-presentation-url="'
        . e($url)
        . '" data-presentation-csrf="' . e($csrf)
        . '">'
            . "\n                                " . '<header><h3>'
        . e($label)
        . '</h3><button type="button"'
        . ' class="gallery-media-close ui-button ui-button--quiet ui-button--icon" data-media-close aria-label="'
        . e(t('lightbox.close'))
        . '"><span aria-hidden="true">×</span></button></header>'
        . "\n                                " . '<div class="gallery-media-body">'
            . "\n                                    " . '<div class="presentation-share-options">';
    foreach ([
        'autoplay' => 'presentation.autoplay',
        'music' => 'presentation.music',
        'fullscreen' => 'lightbox.fullscreen',
        'exclusive' => 'presentation.exclusive',
    ] as $key => $translation) {
        $compact = match ($key) {
            'autoplay' => 'presentation.autoplay_short',
            'music' => 'music.title',
            default => $translation,
        };
        $html .=
            "\n                                        " . '<label class="gallery-presentation-setting" title="'
            . e(t($translation))
            . '"><span>'
            . e(t($compact))
            . '</span><input class="ui-switch" type="checkbox" role="switch"'
            . ' aria-label="'
            . e(t($translation))
            . '"'
            . ' data-share-option="'
            . $key
            . '"'
            . ($key === 'exclusive' ? '' : ' checked')
            . '></label>';
    }
    $html .= '</div>';
    foreach ([
        'interval' => 'lightbox.slideshow_photo_speed',
        'transition' => 'lightbox.slideshow_transition_speed',
    ] as $key => $translation) {
        $html .=
            "\n                                    " . '<label class="presentation-share-speed" title="'
            . e(t($translation))
            . '"><span>'
            . e(t('presentation.' . $key . '_short'))
            . '</span><input type="range" min="0" max="2"'
            . ' aria-label="'
            . e(t($translation))
            . '"'
            . ' step="1" value="1" data-share-option="'
            . $key
            . '">'
            . '<output data-share-speed-label="'
            . $key
            . '"></output>';
        foreach (['slow', 'medium', 'fast'] as $speed) {
            $html .=
                '<span hidden data-share-speed="'
                . $speed
                . '">'
                . e(t('lightbox.slideshow_speed_' . $speed))
                . '</span>';
        }
        $html .= '</label>';
    }
    $html .=
        "\n                                    " . '<div class="presentation-share-link-row">'
        . '<label class="presentation-share-link"><span class="visually-hidden">'
        . e(t('presentation.link'))
        . '</span><input class="ui-field__control" type="url" readonly'
        . ' data-presentation-copy value=""></label>'
        . '<button type="button"'
        . ' class="music-icon ui-button ui-button--quiet ui-button--icon" data-presentation-copy-button title="'
        . e(t('presentation.copy'))
        . '" aria-label="'
        . e(t('presentation.copy'))
        . '">'
        . view_music_control_icon('copy')
        . '</button></div>'
            . "\n                                    " . '<output class="ui-feedback" data-ui-state="info" role="status" aria-live="polite"'
        . ' data-presentation-status data-copied="'
        . e(t('presentation.copied'))
        . '" data-copy-failed="'
        . e(t('presentation.copy_manually'))
        . '" data-link-pending="' . e(t('presentation.link_pending'))
        . '" data-link-failed="' . e(t('presentation.link_unavailable'))
        . '"></output>'
        . "\n                                    " . '<p class="presentation-share-help muted">'
        . e(t('presentation.exclusive_help'))
        . '</p>'
        . "\n                                </div>\n                            </section>\n                        </details>";
    return $html;
}

/**
 * Render shared icon-only playlist controls for a table or the photo viewer.
 * @param bool $viewer Whether this group belongs to the viewer HUD rather than a table.
 * @return string Accessible compact controls with no automatic playback.
 */
function view_music_player_controls(bool $viewer): string
{
    $html =
        "\n                    " . '<div class="music-player'
        . ($viewer ? ' lightbox-music lightbox-hud' : '')
        . '" '
        . (
            $viewer
                ? 'data-lightbox-music hidden'
                : 'data-gallery-music-controls'
        )
        . ' data-music-playback-error="'
        . e(t('music.playback_error'))
        . '"'
        . ' data-music-activation-required="'
        . e(t('presentation.enable_sound'))
        . '">'
        . "\n                    " . '<div class="music-player-actions" role="group" aria-label="'
        . e(t('music.title'))
        . '">';
    foreach ([
        'previous' => 'music.previous',
        'play' => 'music.play',
        'stop' => 'music.stop',
        'next' => 'music.next',
    ] as $action => $key) {
        $html .=
            "\n                            " . '<button type="button" class="music-icon" data-music-action="'
            . e($action)
            . '" title="'
            . e(t($key))
            . '" aria-label="'
            . e(t($key))
            . '"'
            . ($action === 'stop' ? ' disabled' : '')
            . '>'
            . view_music_control_icon($action)
            . '</button>';
    }
    return (
        $html
            . "\n                        " . '</div><span class="music-player-title" data-music-current-title></span>'
            . "\n                        " . '<output data-music-playback-status role="status"></output></div>'
    );
}

/**
 * Open an accessible compact attachment disclosure with an owned popup body.
 * @param string $id Unique gallery/surface presentation identity.
 * @param string $title Localized document or playlist label.
 * @param int $count Number of authorized entries supplied by the controller.
 * @param string $icon Trusted decorative SVG markup, or empty for no symbol.
 * @param bool $inline Whether an authenticated editor should render the
 *     panel body directly in its current tab; public callers retain disclosure.
 * @param string $toolbarHtml Trusted, accessible inline editor toolbar markup.
 * @return void Emit the inline editor section or native public disclosure.
 */
function view_media_panel_start(
    string $id,
    string $title,
    int $count,
    string $icon = '',
    bool $inline = false,
    string $toolbarHtml = '',
): void {
    if ($inline) {
        echo
            "\n                            " . '<div class="gallery-media-inline">'
                . '<header><h3>' . e($title) . '</h3>'
                . '<span class="gallery-media-count ui-chip-badge" data-ui-state="neutral">' . $count
                . '</span>' . $toolbarHtml
                . '</header>'
                    . "\n                                " . '<div class="gallery-media-body">';
        return;
    }
    echo
        "\n                            " . '<details class="gallery-media-widget ui-disclosure ui-disclosure--popover" data-gallery-media-widget>'
            . "\n                                " . '<summary class="ui-disclosure__summary" aria-controls="'
            . e($id)
            . '">'
            . $icon
            . '<span>'
            . e($title)
            . '</span>'
            . '<span class="gallery-media-count ui-chip-badge" data-ui-state="neutral">'
            . $count
            . '</span>'
            . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<path d="m9 5 7 7-7 7"/></svg></summary>'
            . "\n                                " . '<div class="gallery-media-panel ui-surface ui-surface--elevated" id="'
            . e($id)
            . '"'
            . ' data-gallery-media-panel role="region" aria-labelledby="'
            . e($id)
            . '-title">'
            . '<header><h3 id="'
            . e($id)
            . '-title">'
            . e($title)
            . '</h3>'
            . '<button type="button" class="gallery-media-close ui-button ui-button--quiet ui-button--icon"'
            . ' data-media-close aria-label="'
            . e(t('lightbox.close'))
            . '" title="'
            . e(t('lightbox.close'))
            . '">'
            . '<span aria-hidden="true">&#215;</span></button></header>'
            . "\n                                    " . '<div class="gallery-media-body">';
}

/**
 * Close only the structural containers opened by the shared media renderer.
 * @param bool $inline Whether the matching panel was rendered inline.
 * @return void Emit the matching panel's closing tags.
 */
function view_media_panel_end(bool $inline = false): void
{
    if ($inline) {
        echo "\n                                </div>\n                            </div>";
        return;
    }
    echo "\n                                    </div>"
        . "\n                                </div>\n                            </details>";
}

/**
 * Render the common responsive description, media and presentation hero row.
 * @param array{description_html:string,media_html:string,
 *     presentation_url?:string,presentation_music?:bool,
 *     presentation_csrf?:string} $model Escaped/rendered
 *     description and authorized attachment fragments, plus the prepared URL.
 * @return void Emit the same applet layout without discovering source policy
 *     or loading a caller's Markdown/link-metadata dependencies.
 */
function view_render_gallery_media_hero(array $model): void
{
    $descriptionHtml = $model['description_html'];
    $mediaHtml = $model['media_html'];
    $presentationUrl = (string) ($model['presentation_url'] ?? '');
    if ($presentationUrl !== '') {
        $mediaHtml .= view_public_gallery_presentation(
            $presentationUrl,
            !empty($model['presentation_music']),
            (string) ($model['presentation_csrf'] ?? ''),
        );
    }
    $hasDescription = trim($descriptionHtml) !== '';
    if ($hasDescription && $mediaHtml !== '') {
        echo "\n                " . '<div class="gallery-description-documents">';
    }
    if ($hasDescription) {
        echo
            "\n                    " . '<div class="hero-description gallery-description-rich">'
                . $descriptionHtml
                . '</div>';
    }
    if ($mediaHtml !== '') {
        echo
            "\n\n                    <!-- MEDIA ATTACHMENTS -->\n"
                . '                    <div class="gallery-attachment-applets"'
                . ' data-gallery-attachment-applets>'
                . $mediaHtml
                . "\n                    </div>";
    }
    if ($hasDescription && $mediaHtml !== '')
        echo "\n                </div>";
}

/**
 * Render a soundtrack presentation launcher and configurable share applet.
 * @param string $url Complete canonical, localized presentation launch URL.
 * @param bool $hasMusic Whether authorized music is available for this launch.
 * @param string $csrf Prepared session CSRF token; empty disables issuance.
 * @return string Escaped launcher and native share disclosure.
 */
function view_public_gallery_presentation(
    string $url,
    bool $hasMusic,
    string $csrf = '',
): string
{
    return (
        "\n\n                        <!-- Presentation and sharing controls -->\n"
            . '                        <div class="gallery-presentation ui-surface ui-surface--translucent" data-gallery-presentation>'
            . "\n                            " . '<p class="gallery-presentation-caption">'
            . e(t(
                $hasMusic
                    ? 'presentation.description'
                    : 'presentation.description_silent',
            ))
            . '</p>'
            . "\n                            " . '<div class="gallery-presentation-actions">'
            . "\n                                " . '<a class="button secondary ui-button ui-button--secondary" href="'
            . e($url)
            . '"'
            . ' data-gallery-presentation-start>'
            . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<path d="m8 4 13 8-13 8Z"/></svg>'
            . e(t('presentation.start'))
            . '</a>'
            . view_presentation_share($url, 'public-' . sha1($url), $csrf)
            . "\n                            </div>\n                        </div>"
    );
}
