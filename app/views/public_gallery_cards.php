<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/public_gallery_cards.php
 * Module Type: View
 *
 * Purpose:
 *   Renders public physical/Smart Gallery cards and compact administrator card
 *   controls from controller-prepared presentation state.
 *
 * Responsibilities:
 *   - Render physical gallery cards without performing domain lookups
 *   - Render Smart Gallery cards from prepared summary/thumbnail state
 *   - Render public-page Admin add/edit/delete/visibility controls
 *   - Consume prepared URLs, CSRF fragments, and trusted presentation fragments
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
 *   - The controller owns feature policy, gallery/image policy, persistence,
 *     thumbnail selection, URL generation, and mutation configuration.
 *
 * Last Updated:
 *   2026-10-20
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Map canonical orientation to the permanent historical public CSS hook.
 * Old vertical hooks styled photo beside text; old horizontal hooks styled photo above.
 * Keeping those class meanings preserves existing custom styles without rewriting CSS.
 * @param string $layout Canonical horizontal (beside) or vertical (above) orientation.
 * @return string Historical public class suffix matching the requested actual appearance.
 */
function view_public_gallery_description_layout_hook(string $layout): string
{
    return $layout === 'horizontal' ? 'vertical' : 'horizontal';
}

/**
 * Render one physical public gallery card.
 *
 * @param array{
 *     gallery_id?:int,
 *     title?:string,
 *     url?:string,
 *     visibility?:string,
 *     description_layout?:string,
 *     is_protected?:bool,
 *     show_reorder_handle?:bool,
 *     show_unpublished_marker?:bool,
 *     show_count_badge?:bool,
 *     picture_manager_enabled?:bool,
 *     branch_image_count?:int,
 *     count_badge?:array{admin?:bool,mode?:string,public_count?:int,
 *         all_count?:int,icons?:bool},
 *     media_counts?:array{music:int,pdf:int},
 *     cover_asset?:string,
 *     cover_picture_html?:string,
 *     collage_picture_html?:list<string>,
 *     cover_loading_attributes?:string,
 *     cover_selection_revision?:string,
 *     mutation_metadata?:bool,
 *     updated_at?:string,
 *     description?:string,
 *     description_links?:array<string,array{icon_id:?string,cached_url:?string}>,
 *     horizontal_meta_html?:string,
 *     date_html?:string,
 *     tag_list_view_model?:array{items:list<array{name:string,href:?string}>,
 *         label:?string,visible_limit?:int,display_all?:bool,
 *         scrollbar_enabled?:bool,scrollbar_rows?:int},
 *     tag_list_html?:string,
 *     admin_controls_html?:string,
 *     visit_key?:string
 * } $viewModel Controller-prepared card state and policy-approved unique descendant media counts.
 * @return void Emits canonical card content using compatible historical CSS classes.
 */
function view_render_public_gallery_card(array $viewModel): void
{
    $galleryId = (int) ($viewModel['gallery_id'] ?? 0);
    $visitAttribute = !empty($viewModel['visit_key'])
        ? "\n                            " . 'data-visit-key="' . e((string) $viewModel['visit_key']) . '"' : '';
    $title = (string) ($viewModel['title'] ?? '');
    $url = (string) ($viewModel['url'] ?? '');
    $visibility = (string) ($viewModel['visibility'] ?? 'unpublished');
    $descriptionLayout = (string) (
        $viewModel['description_layout'] ?? 'vertical'
    );
    $isProtected = !empty($viewModel['is_protected']);
    $showReorderHandle = !empty($viewModel['show_reorder_handle']);
    $showUnpublishedMarker = !empty($viewModel['show_unpublished_marker']);
    $showCountBadge = !empty($viewModel['show_count_badge']);
    $pictureManagerEnabled = !empty($viewModel['picture_manager_enabled']);
    $branchImageCount = max(0, (int) ($viewModel['branch_image_count'] ?? 0));
    $mediaCounts = is_array($viewModel['media_counts'] ?? null)
        ? $viewModel['media_counts']
        : [];
    $musicFileCount = max(0, (int) ($mediaCounts['music'] ?? 0));
    $pdfFileCount = max(0, (int) ($mediaCounts['pdf'] ?? 0));
    $showMediaCountBadges = !$isProtected
        && $showCountBadge
        && ($musicFileCount > 0 || $pdfFileCount > 0);
    $coverAsset = (string) ($viewModel['cover_asset'] ?? '');
    $coverPictureHtml = (string) ($viewModel['cover_picture_html'] ?? '');
    $collagePictureHtml = array_values(array_filter(
        (array) ($viewModel['collage_picture_html'] ?? []),
        static fn(mixed $html): bool => is_string($html) && $html !== '',
    ));
    $coverLoadingAttributes = (string) (
        $viewModel['cover_loading_attributes'] ?? ''
    );
    $descriptionPreview = view_gallery_description_markdown_excerpt(
        (string) ($viewModel['description'] ?? ''),
    );
    $descriptionHtml = view_gallery_description_markdown_html(
        $descriptionPreview,
        (array) ($viewModel['description_links'] ?? []),
    );

    $galleryCardClass =
        'gallery-card is-gallery-description-'
        . view_public_gallery_description_layout_hook($descriptionLayout)
        . ($isProtected ? ' is-protected-gallery' : '')
        . ($showReorderHandle ? ' has-public-reorder-handle' : '')
        . ($pictureManagerEnabled ? ' has-picture-manager-select' : '')
        . ($showUnpublishedMarker ? ' is-admin-unpublished-gallery' : '');

    echo
        "\n                        " . '<article class="'
            . e($galleryCardClass)
            . '"'
                . "\n                            " . 'data-gallery-id="'
            . $galleryId
            . '"' . $visitAttribute
            . (
                $pictureManagerEnabled
                    ? "\n                            " . 'data-picture-manager-gallery data-picture-manager-gallery-id="'
                    . $galleryId
                    . '"'
                        . "\n                            " . 'aria-selected="false"'
                    : ''
            );
    if (!empty($viewModel['mutation_metadata'])) {
        echo "\n                            " . 'data-gallery-visibility="'
            . e($visibility)
            . '"'
                . "\n                            " . 'data-gallery-updated-at="'
            . e((string) ($viewModel['updated_at'] ?? ''))
            . '"'
                . "\n                            " . 'data-public-cover-selection-revision="'
            . e((string) ($viewModel['cover_selection_revision'] ?? ''))
            . '"'
                . "\n                            " . 'data-public-gallery-order-item data-public-order-id="'
            . $galleryId . '"';
    }
    echo '>';
    if ($showUnpublishedMarker) {
        echo
            '<span class="admin-gallery-visibility-marker" title="'
                . e(t(
                    'gallery.card.unpublished_admin_hint',
                    'Only logged-in admins can see this gallery in listings.',
                ))
                . '">'
                . e(t('gallery.visibility.unpublished', 'unpublished'))
                . '</span>';
    }
    $adminControlsHtml = (string) ($viewModel['admin_controls_html'] ?? '');
    $hasCardActions = $showReorderHandle
        || $pictureManagerEnabled
        || trim($adminControlsHtml) !== '';
    if ($hasCardActions) {
        echo '<div class="public-gallery-card-action-row">';
        if ($pictureManagerEnabled) {
            $selectLabel = t('picture_manager.select_gallery', 'Select gallery');
            echo
                '<button type="button" class="picture-manager-select-button picture-manager-gallery-select-button"'
                    . "\n                            " . 'data-picture-manager-select aria-pressed="false"'
                    . "\n                            " . 'aria-label="'
                    . e($selectLabel)
                    . '" title="'
                    . e($selectLabel)
                    . '"><span aria-hidden="true">✓</span><span class="visually-hidden">'
                    . e($selectLabel)
                    . '</span></button>';
        }
        if ($showReorderHandle) {
            $moveLabel = t('gallery.reorder.move_gallery', 'Move gallery');
            echo
                '<button type="button" class="public-reorder-handle public-gallery-reorder-handle public-gallery-card-reorder-handle"'
                    . "\n                            " . 'data-public-reorder-handle aria-label="'
                    . e(t(
                        'gallery.reorder.drag_subgallery_aria',
                        'Drag subgallery to reorder visible subgalleries',
                    ))
                    . '" title="'
                    . e(t(
                        'gallery.reorder.drag_subgallery_title',
                        'Drag to reorder this visible subgallery',
                    ))
                    . '">' . view_admin_menu_icon('move')
                    . '<span class="visually-hidden">'
                    . e($moveLabel)
                    . '</span></button>';
        }
        echo $adminControlsHtml;
        echo '</div>';
    }

    echo
        '<a class="gallery-card-media" href="'
            . e($url)
            . '"'
                . "\n                            " . 'aria-label="'
            . e(t('gallery.card.open_gallery', 'Open gallery {title}', [
                'title' => $title,
            ]))
            . '">';
    if ($showCountBadge || $showMediaCountBadges) {
        echo '<span class="gallery-card-media-count-stack">';
        if ($showCountBadge) {
            $badge = (array) ($viewModel['count_badge'] ?? []);
            if (!empty($badge['admin'])) {
                echo
                    '<span class="subgallery-stack-badge gallery-count-badge-admin"'
                        . "\n                            " . 'aria-label="'
                        . e(view_gallery_count_admin_label($badge))
                        . '">';
                view_gallery_count_admin_values($badge);
                echo '</span>';
            } else {
                // Preserve the existing single public photo-count badge.
                echo
                    '<span class="subgallery-stack-badge"'
                        . "\n                            " . 'aria-label="'
                        . e(t(
                            'gallery.card.subgallery_image_count',
                            'Subgallery containing {count} images',
                            ['count' => $branchImageCount],
                        ))
                        . '"><span class="subgallery-stack-icon"'
                            . "\n                            " . 'aria-hidden="true"><span></span><span></span><span></span></span><span class="subgallery-stack-count">'
                        . $branchImageCount
                        . '</span></span>';
            }
        }
        if ($showMediaCountBadges) {
            view_render_gallery_media_count_badges($mediaCounts);
        }
        echo '</span>';
    }
    if ($isProtected) {
        echo
            '<span class="gallery-collage gallery-locked-preview"'
                . "\n                            " . 'aria-hidden="true">'
                . e(t('gallery.card.protected', 'Protected'))
                . '</span>';
    } elseif ($coverAsset !== '') {
        echo
            '<img decoding="async" '
                . $coverLoadingAttributes
                . ' src="'
                . e($coverAsset)
                . '" alt="">';
    } elseif ($coverPictureHtml !== '') {
        echo $coverPictureHtml;
    } elseif ($collagePictureHtml !== []) {
        echo
            '<span class="gallery-collage collage-count-'
                . count($collagePictureHtml)
                . '">';
        foreach ($collagePictureHtml as $pictureHtml) {
            echo $pictureHtml;
        }
        echo '</span>';
    }
    echo '</a>';

    echo
        '<div class="gallery-card-body"><h2><a class="gallery-card-title-link" href="'
            . e($url)
            . '">'
            . e($title)
            . '</a></h2>';
    $horizontalMetaHtml = (string) ($viewModel['horizontal_meta_html'] ?? '');
    if (!$isProtected) {
        $dateHtml = (string) ($viewModel['date_html'] ?? '');
        echo $dateHtml;
        // Older presentation callers may still provide their combined metadata fragment.
        if ($dateHtml === '' && $horizontalMetaHtml !== '') {
            echo
                '<div class="gallery-card-meta-row">'
                    . $horizontalMetaHtml
                    . '</div>';
        }
    }
    if ($descriptionHtml !== '') {
        echo
            '<div class="gallery-card-description gallery-card-description-rich">'
                . $descriptionHtml
                . '</div>';
    }
    if ($isProtected) {
        echo
            '<p class="muted gallery-card-count">'
                . e(t('gallery.card.protected_gallery', 'Protected gallery'))
                . '</p>';
    } else {
        if ($showCountBadge) {
            echo
                '<p class="muted gallery-card-count gallery-card-count-visual-hidden">'
                    . e(t('gallery.image_count', '{count} images', [
                        'count' => $branchImageCount,
                    ]))
                    . '</p>';
        }
        if (is_array($viewModel['tag_list_view_model'] ?? null)) {
            $tagListViewModel = $viewModel['tag_list_view_model'];
            $tagListViewModel['public_title'] = $title;
            $tagListViewModel['public_description_html'] = $descriptionHtml;
            $tagListViewModel['public_date_html'] = $dateHtml;
            view_render_gallery_card_tags($tagListViewModel);
        } else {
            echo (string) ($viewModel['tag_list_html'] ?? '');
        }
    }
    echo '</div>';
    echo "\n                        </article>";
}

/**
 * Render the shared nonzero PDF/music count badges for cards and hero actions.
 *
 * The caller supplies counts from a visitor-authorized projection. Unknown
 * values are represented as null and deliberately never rendered as zero.
 *
 * @param array{pdf?:?int,music?:?int} $counts Known unique content counts.
 * @param bool $hero Whether badges live in the opened gallery hero action bar.
 * @return void Emit accessible icons and counts for available media only.
 */
function view_render_gallery_media_count_badges(
    array $counts,
    bool $hero = false,
): void {
    $valueClass = $hero
        ? 'gallery-hero-count-value'
        : 'subgallery-stack-count';
    $badgeClass = $hero
        ? 'gallery-hero-count-badge'
        : 'subgallery-stack-badge';

    $pdf = $counts['pdf'] ?? null;
    if (is_int($pdf) && $pdf > 0) {
        echo
            '<span class="' . $badgeClass . ' gallery-media-count-badge"'
            . ' role="img" aria-label="'
            . e(t(
                'gallery.card.pdf_file_count',
                '{count} unique PDF files in this gallery and subgalleries',
                ['count' => $pdf],
            ))
            . '"><svg class="gallery-media-count-icon gallery-media-count-icon-pdf" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 2.75h8l4 4v14.5H6zM14 2.75v4h4M8.5 12h7M8.5 15h7M8.5 18h4"/></svg><span class="'
            . $valueClass . '">' . $pdf . '</span></span>';
    }
    $music = $counts['music'] ?? null;
    if (is_int($music) && $music > 0) {
        echo
            '<span class="' . $badgeClass . ' gallery-media-count-badge"'
            . ' role="img" aria-label="'
            . e(t(
                'gallery.card.music_file_count',
                '{count} unique music files in this gallery and subgalleries',
                ['count' => $music],
            ))
            . '"><svg class="gallery-media-count-icon gallery-media-count-icon-music" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 18V5l11-2v13M9 9l11-2"/><ellipse cx="6" cy="18" rx="3" ry="2"/><ellipse cx="17" cy="16" rx="3" ry="2"/></svg><span class="'
            . $valueClass . '">' . $music . '</span></span>';
    }
}

/**
 * Render one placed Smart Gallery card.
 *
 * @param array{gallery_id?:int,title?:string,url?:string,description?:string,
 *     count?:int,media_counts?:array{music?:int,pdf?:int},card_layout?:string,
 *     cover_picture_html?:string,has_placement?:bool,placement?:string,
 *     placement_order?:int,visit_key?:string} $viewModel Prepared virtual card.
 * @return void Emits the placed card with historical appearance-compatible class hooks.
 */
function view_render_public_smart_gallery_card(array $viewModel): void
{
    $smartGalleryId = (int) ($viewModel['gallery_id'] ?? 0);
    $visitAttribute = !empty($viewModel['visit_key'])
        ? "\n                            " . 'data-visit-key="' . e((string) $viewModel['visit_key']) . '"' : '';
    $url = (string) ($viewModel['url'] ?? '');
    $title = (string) ($viewModel['title'] ?? '');
    $count = max(0, (int) ($viewModel['count'] ?? 0));
    $placementAttributes = '';
    if (!empty($viewModel['has_placement'])) {
        $placementAttributes =
            "\n                            " . 'data-smart-gallery-placement="'
            . e((string) ($viewModel['placement'] ?? ''))
            . '"';
        $placementAttributes .=
            "\n                            " . 'data-smart-gallery-placement-order="'
            . max(0, (int) ($viewModel['placement_order'] ?? 0))
            . '"';
    }

    echo
        "\n                        " . '<article class="gallery-card smart-gallery-card is-gallery-description-'
            . view_public_gallery_description_layout_hook(
                (string) ($viewModel['card_layout'] ?? 'vertical'),
            )
            . '"'
                . "\n                            " . 'data-smart-gallery-id="'
            . $smartGalleryId
            . '"'
            . $visitAttribute
            . $placementAttributes
            . '>';
    echo
        '<a class="gallery-card-media" href="'
            . e($url)
            . '"'
                . "\n                            " . 'aria-label="'
            . e(t('smart_gallery.open_named', 'Open Smart Gallery {title}', [
                'title' => $title,
            ]))
            . '">';
    echo '<span class="gallery-card-media-count-stack">';
    echo
        '<span class="subgallery-stack-badge"'
            . "\n                            " . 'aria-label="'
            . e(t(
                'gallery.card.subgallery_image_count',
                'Subgallery containing {count} images',
                ['count' => $count],
            ))
            . '"><span class="subgallery-stack-icon"'
                . "\n                            " . 'aria-hidden="true"><span></span><span></span><span></span></span><span class="subgallery-stack-count">'
            . $count
            . '</span></span>';
    view_render_gallery_media_count_badges(
        (array) ($viewModel['media_counts'] ?? []),
    );
    echo '</span>';
    $coverPictureHtml = (string) ($viewModel['cover_picture_html'] ?? '');
    if ($coverPictureHtml !== '') {
        echo $coverPictureHtml;
    } else {
        echo
            '<span class="gallery-collage gallery-empty-preview"'
                . "\n                            " . 'aria-hidden="true">'
                . e(t('smart_gallery.empty_card', 'Smart Gallery'))
                . '</span>';
    }
    echo
        '</a><div class="gallery-card-body"><p class="admin-kicker">'
            . e(t('smart_gallery.public_kicker', 'Smart Gallery'))
            . '</p><h2><a class="gallery-card-title-link" href="'
            . e($url)
            . '">'
            . e($title)
            . '</a></h2>';
    $description = trim((string) ($viewModel['description'] ?? ''));
    if ($description !== '') {
        echo '<p class="gallery-card-description">' . e($description) . '</p>';
    }
    echo
        '<p class="muted gallery-card-count">'
            . e(t('gallery.image_count', '{count} images', ['count' => $count]))
            . "</p></div>\n                        </article>";
}

/**
 * Render the prepared public-page root or child gallery creation entry point.
 *
 * @param array{placement?:string,title?:string,url?:string,panel_url?:string,label?:string,show_label?:bool} $viewModel Prepared root or child action, with an optional visible onboarding label.
 * @return void Emit the prepared creation link.
 */
function view_render_public_gallery_admin_add_child_link(array $viewModel): void
{
    $placement = (string) ($viewModel['placement'] ?? 'card');
    $title = (string) ($viewModel['title'] ?? '');
    $defaultLabel = $placement === 'hero'
        ? t('gallery.add_here', 'Add gallery here')
        : t('gallery.add_inside', 'Add gallery inside {title}', [
            'title' => $title,
        ]);
    $label = (string) ($viewModel['label'] ?? $defaultLabel);
    $showLabel = !empty($viewModel['show_label']);
    $class = $showLabel
        ? 'button public-home-first-gallery-button'
        : (
            $placement === 'hero'
                ? 'public-admin-add-gallery-button public-admin-add-gallery-button-hero hero-icon-button'
                : 'public-admin-add-gallery-button public-admin-add-gallery-button-card'
        );
    echo
        '<a class="'
            . e($class)
            . '" href="'
            . e((string) ($viewModel['url'] ?? ''))
            . '" data-gallery-side-panel-link data-admin-side-panel-workflow="create" data-admin-side-panel-kicker="'
            . e(t('gallery.workflow', 'Gallery workflow'))
            . '" data-admin-side-panel-title="'
            . e(t('gallery.add_here', 'Add gallery here'))
            . '" data-gallery-side-panel-url="'
            . e((string) ($viewModel['panel_url'] ?? ''))
            . '" aria-label="'
            . e($label)
            . '" title="'
            . e($label)
            . '"><span aria-hidden="true">+</span><span class="'
            . ($showLabel ? 'public-home-create-label' : 'visually-hidden')
            . '">'
            . e($label)
            . '</span></a>';
}

/**
 * Render the public-page gallery edit entry point.
 *
 * @param array{placement?:string,title?:string,url?:string,panel_url?:string,admin_i18n_language?:string} $viewModel Controller-prepared gallery-edit state.
 * @return void Outputs the public-page gallery edit link.
 */
function view_render_public_gallery_admin_edit_link(array $viewModel): void
{
    $placement = (string) ($viewModel['placement'] ?? 'card');
    $title = (string) ($viewModel['title'] ?? '');
    $label = $placement === 'hero'
        ? t('gallery.edit_current', 'Edit current gallery')
        : t('gallery.edit_named', 'Edit gallery {title}', ['title' => $title]);
    $class = $placement === 'hero'
        ? 'public-admin-edit-button public-admin-edit-button-hero'
        : 'public-admin-edit-button public-admin-edit-button-card';
    echo
        '<a class="'
            . e($class)
            . '" href="'
            . e((string) ($viewModel['url'] ?? ''))
            . '" data-gallery-side-panel-link data-admin-side-panel-workflow="gallery-edit" data-admin-i18n-language="'
            . e((string) ($viewModel['admin_i18n_language'] ?? 'en'))
            . '" data-admin-side-panel-kicker="'
            . e(t('gallery.editor', 'Gallery editor'))
            . '" data-admin-side-panel-title="'
            . e(t('gallery.edit', 'Edit gallery'))
            . '" data-gallery-side-panel-url="'
            . e((string) ($viewModel['panel_url'] ?? ''))
            . '" aria-label="'
            . e($label)
            . '" title="'
            . e($label)
            . '"><span aria-hidden="true">&#9998;</span><span class="visually-hidden">'
            . e($label)
            . '</span></a>';
}

/**
 * Render the public-page gallery delete/trash form.
 *
 * @param array<string,mixed> $viewModel Controller-prepared gallery-delete state.
 * @return void Emits the public gallery delete/trash form.
 */
function view_render_public_gallery_admin_delete_form(array $viewModel): void
{
    $placement = (string) ($viewModel['placement'] ?? 'card');
    $name = (string) ($viewModel['name'] ?? 'gallery');
    $trashEnabled = !empty($viewModel['trash_enabled']);
    $label = $trashEnabled
        ? (
            $placement === 'hero'
                ? t('gallery.trash_current', 'Move current gallery to trash')
                : t('gallery.trash_named', 'Move gallery {name} to trash', [
                    'name' => $name,
                ])
        )
        : (
            $placement === 'hero'
                ? t('gallery.remove_current', 'Remove current gallery from CMS')
                : t('gallery.remove_named', 'Remove gallery {name} from CMS', [
                    'name' => $name,
                ])
        );
    $class = $placement === 'hero'
        ? 'public-admin-delete-form public-admin-delete-form-hero'
        : 'public-admin-delete-form public-admin-delete-form-card';

    echo
        '<form class="'
            . e($class)
            . '" method="post" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" data-public-admin-card-action data-public-admin-delete-form data-public-admin-delete-name="'
            . e($name)
            . '" data-public-admin-delete-kind="gallery" data-public-admin-delete-mode="'
            . ($trashEnabled ? 'trash' : 'permanent')
            . '" data-public-admin-delete-auto-purge-enabled="'
            . (!empty($viewModel['auto_purge_enabled']) ? '1' : '0')
            . '" data-public-admin-delete-retention-days="'
            . (int) ($viewModel['retention_days'] ?? 0)
            . '">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="gallery_id" value="'
            . (int) ($viewModel['gallery_id'] ?? 0)
            . '">';
    echo '<input type="hidden" name="action" value="delete">';
    echo
        '<button type="submit" class="public-admin-card-action-button public-admin-delete-button" aria-label="'
            . e($label)
            . '" title="'
            . e($label)
            . '"><span aria-hidden="true">&#128465;</span><span class="visually-hidden">'
            . e($label)
            . '</span></button>';
    echo '</form>';
}

/**
 * Render the public-page photo edit entry point.
 *
 * @param array<string,mixed> $viewModel Controller-prepared photo-edit state, including optional Admin bulk placement.
 * @return void Emits the public photo edit link.
 */
function view_render_public_image_admin_edit_link(array $viewModel): void
{
    $name = (string) ($viewModel['name'] ?? 'photo');
    $label = t('gallery.edit_photo_named', 'Edit photo {name}', [
        'name' => $name,
    ]);
    echo
        '<a class="'
            . (!empty($viewModel['image_bulk'])
                ? 'ui-button ui-button--quiet ui-button--icon'
                : 'public-admin-edit-button public-admin-edit-button-card public-admin-edit-button-photo')
            . '" href="'
            . e((string) ($viewModel['url'] ?? ''))
            . '" data-gallery-side-panel-link data-admin-side-panel-workflow="image-edit" data-admin-side-panel-kicker="'
            . e(t('gallery.photo_editor', 'Photo editor'))
            . '" data-admin-side-panel-title="'
            . e(t('gallery.edit_photo', 'Edit photo'))
            . '" data-gallery-side-panel-url="'
            . e((string) ($viewModel['panel_url'] ?? ''))
            . '" aria-label="'
            . e($label)
            . '" title="'
            . e($label)
            . '"><span aria-hidden="true">&#9998;</span><span class="visually-hidden">'
            . e($label)
            . '</span></a>';
}

/**
 * Render the public-page photo delete form.
 *
 * @param array<string,mixed> $viewModel Controller-prepared photo-delete state.
 * @return void Emits the public-card form or a row-action button for the image bulk form.
 */
function view_render_public_image_admin_delete_form(array $viewModel): void
{
    $name = (string) ($viewModel['name'] ?? 'photo');
    $imageId = (int) ($viewModel['image_id'] ?? 0);
    $label = t('gallery.remove_photo_named', 'Remove photo {name} from CMS', [
        'name' => $name,
    ]);
    if (!empty($viewModel['image_bulk'])) {
        echo
            '<button type="submit" class="ui-button ui-button--danger ui-button--icon" name="action" value="delete:'
                . $imageId
                . '" data-admin-image-delete-single data-admin-image-row-action data-image-id="'
                . $imageId
                . '" data-image-name="'
                . e($name)
                . '" aria-label="'
                . e($label)
                . '" title="'
                . e($label)
                . '"><span aria-hidden="true">&#128465;</span><span class="visually-hidden">'
                . e($label)
                . '</span></button>';
        return;
    }
    echo
        '<form class="public-admin-delete-form public-admin-delete-form-card public-admin-delete-form-photo" method="post" action="'
            . e((string) ($viewModel['action_url'] ?? ''))
            . '" data-public-admin-card-action data-public-admin-delete-form data-public-admin-delete-name="'
            . e($name)
            . '" data-public-admin-delete-kind="photo">';
    echo (string) ($viewModel['csrf_html'] ?? '');
    echo '<input type="hidden" name="image_id" value="' . $imageId . '">';
    echo '<input type="hidden" name="action" value="delete">';
    echo
        '<button type="submit" class="public-admin-card-action-button public-admin-delete-button" aria-label="'
            . e($label)
            . '" title="'
            . e($label)
            . '"><span aria-hidden="true">&#128465;</span><span class="visually-hidden">'
            . e($label)
            . '</span></button>';
    echo '</form>';
}

/**
 * Render the shared three-state visibility menu for a gallery or image card.
 *
 * @param array<string,mixed> $viewModel Prepared entity/state/URL/CSRF markup; embedded and image-bulk modes avoid nested forms.
 * @return void
 */
function view_render_public_admin_visibility_menu(array $viewModel): void
{
    $entityId = (int) ($viewModel['entity_id'] ?? 0);
    if ($entityId <= 0) {
        return;
    }
    $kind = (string) ($viewModel['kind'] ?? 'image');
    $name = (string) ($viewModel['name'] ?? '');
    $visibility = (string) ($viewModel['visibility'] ?? 'unpublished');
    $visibility = in_array(
        $visibility,
        ['public', 'unpublished', 'private'],
        true,
    )
        ? $visibility
        : 'unpublished';
    $idField = $kind === 'gallery' ? 'gallery_id' : 'image_id';
    $imageBulk = !empty($viewModel['image_bulk']) && $kind === 'image';
    $embedded = !empty($viewModel['embedded']) || $imageBulk;
    $galleryTree = $embedded && $kind === 'gallery';
    $canonicalMenu = $galleryTree || $imageBulk;
    $label = t(
        'gallery.visibility.change_named',
        'Change visibility for {name}',
        ['name' => $name],
    );
    $options = [
        'public' => [
            'public-admin-visibility-icon-public',
            t('gallery.visibility.public', 'Published'),
        ],
        'unpublished' => [
            'public-admin-visibility-icon-unpublished',
            t('gallery.visibility.unpublished', 'Unpublished'),
        ],
        'private' => [
            'public-admin-visibility-icon-private',
            t('gallery.visibility.private', 'Private'),
        ],
    ];

    echo
        '<details class="public-admin-visibility-menu '
            . (
                $embedded
                    ? 'public-admin-visibility-menu-embedded'
                    : 'public-admin-visibility-menu-card'
            )
            . ($canonicalMenu ? ' ui-disclosure ui-disclosure--popover' : '')
            . '" data-public-admin-card-action data-public-admin-visibility-menu'
            . (
                $imageBulk
                    ? ' data-admin-image-row-visibility data-image-id="'
                    . $entityId
                    . '"'
                    : (
                        $embedded
                            ? ' data-admin-gallery-visibility data-action-url="'
                                . e((string) ($viewModel['action_url'] ?? ''))
                                . '" data-gallery-id="'
                                . $entityId
                                . '" data-edit-revision="'
                                . e(
                                    (string) (
                                        $viewModel['edit_revision'] ?? ''
                                    ),
                                )
                                . '"'
                            : ''
                    )
            )
            . '>';
    echo
        '<summary class="'
            . match (true) {
                $imageBulk => 'ui-button ui-button--quiet ui-button--icon ui-disclosure__summary ',
                $galleryTree => 'ui-disclosure__summary ',
                default => 'public-admin-card-action-button ',
            }
            . 'public-admin-visibility-trigger" aria-label="'
            . e($label . ': ' . $options[$visibility][1])
            . '" title="'
            . e($label . ': ' . $options[$visibility][1])
            . '"><span class="public-admin-visibility-icon '
            . e($options[$visibility][0])
            . '" aria-hidden="true"><span class="public-admin-visibility-eye">&#128065;</span></span><span class="visually-hidden">'
            . e($label)
            . '</span></summary>';
    echo
        '<div class="public-admin-visibility-options'
            . ($canonicalMenu ? ' ui-surface ui-surface--elevated ui-tabs ui-tabs--segments' : '')
            . ($galleryTree ? ' ui-surface--translucent' : '')
            . '" role="group" aria-label="'
            . e($label)
            . '">';
    foreach ($options as $value => $option) {
        if ($imageBulk) {
            $bulkAction = $value === 'unpublished' ? 'draft' : $value;
            echo
                '<button type="submit" name="action" value="'
                    . e($bulkAction . ':' . $entityId)
                    . '" data-admin-image-row-action data-image-id="'
                    . $entityId
                    . '" class="ui-tabs__item public-admin-visibility-option'
                    . ($visibility === $value ? ' is-current' : '')
                    . '" aria-pressed="'
                    . ($visibility === $value ? 'true' : 'false')
                    . '" title="'
                    . e((string) $option[1])
                    . '"><span class="public-admin-visibility-icon '
                    . e((string) $option[0])
                    . '" aria-hidden="true"><span class="public-admin-visibility-eye">&#128065;</span></span><span class="admin-gallery-visibility-option-label">'
                    . e((string) $option[1])
                    . '</span></button>';
            continue;
        }
        if (!$embedded) {
            echo
                '<form method="post" action="'
                    . e((string) ($viewModel['action_url'] ?? ''))
                    . '" data-public-admin-visibility-form data-public-admin-visibility-kind="'
                    . e($kind)
                    . '">'
                    . (string) ($viewModel['csrf_html'] ?? '');
            echo
                '<input type="hidden" name="'
                    . e($idField)
                    . '" value="'
                    . $entityId
                    . '"><input type="hidden" name="action" value="'
                    . e($value)
                    . '">';
        }
        echo
            '<button type="'
                . ($embedded ? 'button' : 'submit')
                . '"'
                . (
                    $embedded
                        ? ' data-admin-gallery-visibility-choice data-visibility="'
                        . e($value)
                        . '"'
                        : ''
                )
                . ' class="public-admin-visibility-option'
                . ($galleryTree ? ' ui-tabs__item' : '')
                . ($visibility === $value ? ' is-current' : '')
                . '" aria-pressed="'
                . ($visibility === $value ? 'true' : 'false')
                . '" title="'
                . e((string) $option[1])
                . '"><span class="public-admin-visibility-icon '
                . e((string) $option[0])
                . '" aria-hidden="true"><span class="public-admin-visibility-eye">&#128065;</span></span><span class="'
                . (
                    $embedded
                        ? 'admin-gallery-visibility-option-label'
                        : 'visually-hidden'
                )
                . '">'
                . e((string) $option[1])
                . '</span></button>';
        if (!$embedded)
            echo '</form>';
    }
    echo '</div></details>';
}

/**
 * Produce the accessible administrator-only explanation of displayed counts.
 *
 * @param array<string,mixed> $badge Privileged server-prepared count model.
 * @return string Translated description, including descendant gallery scope.
 */
function view_gallery_count_admin_label(array $badge): string
{
    $mode = (string) ($badge['mode'] ?? 'public');
    $public = max(0, (int) ($badge['public_count'] ?? 0));
    $all = max(0, (int) ($badge['all_count'] ?? 0));
    return match ($mode) {
        'both' => t(
            'gallery.count_badge.admin_both_aria',
            'Public photos: {public}; all photos: {all}. Includes subgalleries.',
            ['public' => $public, 'all' => $all],
        ),
        'all' => t(
            'gallery.count_badge.admin_all_aria',
            'All photos in this gallery and subgalleries: {count}',
            ['count' => $all],
        ),
        default => t(
            'gallery.count_badge.admin_public_aria',
            'Public photos in this gallery and subgalleries: {count}',
            ['count' => $public],
        ),
    };
}

/**
 * Render one compact mode-aware Admin count inside an existing badge wrapper.
 *
 * @param array<string,mixed> $badge Privileged controller-prepared count model.
 * @return void Emits escaped numeric content and decorative local SVG/CSS icons.
 */
function view_gallery_count_admin_values(array $badge): void
{
    $mode = (string) ($badge['mode'] ?? 'public');
    $parts = $mode === 'both' ? ['public', 'all'] : [$mode];
    foreach ($parts as $index => $part) {
        if (!in_array($part, ['public', 'all'], true)) {
            continue;
        }
        if ($index > 0) {
            echo
                '<span class="gallery-count-separator" aria-hidden="true">/</span>';
        }
        echo '<span class="gallery-count-segment">';
        if (!empty($badge['icons'])) {
            if ($part === 'public') {
                echo
                    '<svg class="gallery-count-eye-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2.2 12s3.6-7 9.8-7 9.8 7 9.8 7-3.6 7-9.8 7S2.2 12 2.2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
            } else {
                echo
                    '<span class="subgallery-stack-icon" aria-hidden="true"><span></span><span></span><span></span></span>';
            }
        }
        $count = $part === 'all'
            ? (int) ($badge['all_count'] ?? 0)
            : (int) ($badge['public_count'] ?? 0);
        echo
            '<span class="gallery-count-number">'
                . max(0, $count)
                . '</span></span>';
    }
}
