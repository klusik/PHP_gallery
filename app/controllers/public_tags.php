<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/public_tags.php
 * Module Type: Refactored Module
 *
 * Purpose:
 *   Renders public tag pages and tag UI fragments.
 *
 * Responsibilities:
 *   - Keep behavior compatible with the previous combined implementation
 *   - Prepare bounded tag previews for physical and Smart photo cards
 *   - Expose focused functions for one feature responsibility
 *   - Avoid coupling unrelated workflows into one large source file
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
 *   2026-10-21
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\append_cms_head_extras;
use function Gallery\Core\current_user;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\url_for;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\find_tag_by_slug;
use function Gallery\Services\gallery_description_metadata_text;
use function Gallery\Services\pagination_current_page;
use function Gallery\Services\pagination_grid_columns_class;
use function Gallery\Services\pagination_model;
use function Gallery\Services\pagination_slice_items;
use function Gallery\Services\public_galleries_for_tag;
use function Gallery\Views\view_render_pagination_controls;
use function Gallery\Views\view_render_public_tag_canonical_link;
use function Gallery\Views\view_public_seo_description_html;
use function Gallery\Services\t;
use function Gallery\Services\tag_description_schema_ready;
use function Gallery\Services\tag_page_gallery_description_layout;
use function Gallery\Services\tag_page_gallery_grid_settings;
use function Gallery\Views\view_render_compact_tag_list;
use function Gallery\Views\view_render_public_tag_admin_actions;
use function Gallery\Views\view_render_public_tag_admin_delete_form;
use function Gallery\Views\view_render_public_tag_page;
use function Gallery\Views\view_render_tag_list;

// Bound clickable tags shown in compact photo-card previews.
// Type: integer. Units: linked photo-tag preview entries.
// Scope: physical-gallery and Smart Gallery photo-card tag previews only.
// Consumers: render_photo_card_tag_preview() and the compact tag-list default.
// Rationale: three links and one passive ellipsis keep photo overlays compact.
const PHOTO_CARD_TAG_PREVIEW_LIMIT = 3;

/**
 * Tag and voting controllers.
 *
 * This module contains public tag landing pages, public vote handling, and the
 * shared rendering helpers for tag chips and image vote forms. It is separated
 * from the main controller file so gallery page rendering can stay focused on
 * layout while the interaction metadata routes remain easy to review.
 */

/**
 * Public tag-filter page listing galleries associated with a tag.
 *
 * @return void Renders the responsive tagged-gallery listing or not-found page.
 */
function cms_tag(): void
{
    // Variable $tag stores this steps working value.
    $tag = find_tag_by_slug((string) ($_GET['slug'] ?? ''));
    if (!$tag) {
        cms_not_found();
        return;
    }
    // Variable $galleries stores this steps working value.
    $galleries = public_galleries_for_tag((int) $tag['id']);
    if ($galleries === [] && (!current_user() || admin_anonymous_preview_active())) {
        cms_not_found();
        return;
    }
    // $tagGridSettings stores the Theme override dedicated to public tag pages.
    $tagGridSettings = tag_page_gallery_grid_settings();
    // $tagPagination stores page links and slicing bounds for the tagged gallery list.
    $tagPagination = pagination_model(
        count($galleries),
        pagination_current_page('tag_gallery_page'),
        (int) $tagGridSettings['columns'],
        (int) $tagGridSettings['rows'],
        'tag_gallery_page',
        null,
        static function (int $pageNumber) use ($tag): string {
            $baseUrl = url_for('tag', ['slug' => (string) $tag['slug']]);
            return $pageNumber <= 1
                ? $baseUrl
                : $baseUrl
                . (str_contains($baseUrl, '?') ? '&' : '?')
                . 'tag_gallery_page='
                . $pageNumber;
        },
    );
    $visibleGalleries = !empty($tagGridSettings['enabled'])
        ? pagination_slice_items($galleries, $tagPagination)
        : $galleries;
    $tagCardLayout = tag_page_gallery_description_layout();
    $pageTitle = t('public.tag.title_value', 'Tag: {tag}', [
        'tag' => (string) $tag['name'],
    ]);
    $pagination = !empty($tagGridSettings['enabled']) ? $tagPagination : [];
    $paginationLabel = t('public.tag.pagination_label', 'Tagged gallery pages');
    $canonicalUrl = url_for('tag', ['slug' => (string) $tag['slug']]);
    if (
        !empty($tagGridSettings['enabled'])
        && (int) $tagPagination['current_page'] > 1
    ) {
        $canonicalUrl .= (str_contains($canonicalUrl, '?') ? '&' : '?')
            . 'tag_gallery_page='
            . (int) $tagPagination['current_page'];
    }
    $descriptionEnabled = tag_description_schema_ready();
    $description = (string) ($tag['description'] ?? '');
    ob_start();
    view_render_public_tag_canonical_link($canonicalUrl);
    if ($descriptionEnabled) {
        echo view_public_seo_description_html(
            gallery_description_metadata_text($description),
        );
    }
    append_cms_head_extras((string) ob_get_clean());

    ob_start();
    view_render_pagination_controls($pagination, $paginationLabel);
    $paginationHtml = (string) ob_get_clean();

    ob_start();
    foreach ($visibleGalleries as $cardIndex => $gallery) {
        render_gallery_card($gallery, true, false, false, (int) $cardIndex, [
            'description_layout' => $tagCardLayout,
        ]);
    }
    $galleryCardsHtml = (string) ob_get_clean();

    ob_start();
    render_back_to_top_button();
    $backToTopHtml = (string) ob_get_clean();

    $adminActions = public_tag_admin_actions_view_model($tag);
    $viewModel = [
        'title' => $pageTitle,
        'breadcrumbs' => \Gallery\Services\breadcrumb_view_model(
            [
                [
                    'label' => t('public.gallery.galleries', 'Galleries'),
                    'url' => url_for('home'),
                ],
                ['label' => $pageTitle, 'current' => true],
            ],
            \Gallery\Services\theme_breadcrumb_style(),
            t('public.common.breadcrumbs', 'Breadcrumbs'),
        ),
        'tag_id' => (int) $tag['id'],
        'gallery_count' => count($galleries),
        'canonical_url' => !empty($adminActions['enabled']) ? $canonicalUrl : '',
        'admin_actions' => $adminActions,
        'description_enabled' => $descriptionEnabled,
        'description' => $description,
        'gallery_count_label' => t(
            'public.tag.gallery_count',
            '{count} galleries',
            ['count' => count($galleries)],
        ),
        'has_galleries' => $galleries !== [],
        'pagination_top_html' => $paginationHtml,
        'pagination_bottom_html' => $paginationHtml,
        'grid_class' => pagination_grid_columns_class($tagGridSettings),
        'gallery_cards_html' => $galleryCardsHtml,
        'back_to_top_html' => $backToTopHtml,
    ];

    public_gallery_visit_progress('', array_map(
        static fn(array $gallery): string => 'g:' . (int) $gallery['id'],
        $visibleGalleries,
    ));
    render_header($pageTitle);
    view_render_public_tag_page($viewModel);
    render_footer();
}

/**
 * Prepare compact public tag Admin actions for the presentation layer.
 *
 * @param array{id?:int|string,name?:string} $tag Tag fields used to prepare Admin actions.
 * @return array{enabled:false}|array{enabled:true,tag_id:int,name:string,edit_label:string,delete_label:string,edit_url:string,panel_url:string,panel_kicker:string,panel_title:string,delete_url:string,return_url:string} Prepared Admin action presentation model.
 */
function public_tag_admin_actions_view_model(array $tag): array
{
    if (!current_user() || admin_anonymous_preview_active()) {
        return ['enabled' => false];
    }

    $name = trim((string) ($tag['name'] ?? 'tag'));
    return [
        'enabled' => true,
        'tag_id' => (int) ($tag['id'] ?? 0),
        'name' => $name,
        'edit_label' => t('gallery.edit_tag_named', 'Edit tag {name}', [
            'name' => $name,
        ]),
        'delete_label' => t(
            'gallery.remove_tag_named',
            'Remove tag {name} from CMS',
            ['name' => $name],
        ),
        'edit_url' => url_for('admin_tags', ['id' => (int) ($tag['id'] ?? 0)]),
        'panel_url' => url_for('admin_tags', [
            'id' => (int) ($tag['id'] ?? 0),
            'panel' => 1,
        ]),
        'panel_kicker' => t('gallery.tag_editor', 'Tag editor'),
        'panel_title' => t('gallery.edit_tag', 'Edit tag'),
        'delete_url' => url_for('admin_tags', [
            'id' => (int) ($tag['id'] ?? 0),
        ]),
        'return_url' => url_for('home'),
    ];
}

/**
 * Render compact public tag admin actions for logged-in admins.
 *
 * The edit action uses the reusable right-side admin panel. The delete action
 * remains a CSRF-protected form with a normal POST fallback, matching gallery
 * and photo contextual controls on public pages.
 *
 * @param array{id?:int|string,name?:string} $tag Tag fields used to prepare Admin actions.
 * @return void Renders the compact edit and delete controls.
 */
function render_public_tag_admin_actions(array $tag): void
{
    view_render_public_tag_admin_actions(public_tag_admin_actions_view_model(
        $tag,
    ));
}

/**
 * Render the public tag delete action for logged-in admins.
 *
 * @param array{id?:int|string,name?:string} $tag Tag fields used to prepare the delete form.
 * @return void Renders the delete form.
 */
function render_public_tag_admin_delete_form(array $tag): void
{
    view_render_public_tag_admin_delete_form(public_tag_admin_actions_view_model(
        $tag,
    ));
}

/**
 * Prepare clickable tag pills for the presentation layer.
 *
 * @param list<array{name?:string,slug?:string}> $tags Tag rows used to build clickable pills.
 * @param ?string $label Label value.
 * @return array{items:list<array{name:string,href:?string}>,label:?string} Prepared tag-list presentation model.
 */
function tag_list_view_model(array $tags, ?string $label = null): array
{
    $publicTagBrowsingEnabled = feature_capability_effective_enabled(
        'public_tag_browsing',
    );
    $items = [];
    foreach ($tags as $tag) {
        $items[] = [
            'name' => (string) ($tag['name'] ?? ''),
            'href' => $publicTagBrowsingEnabled
                ? url_for('tag', ['slug' => (string) ($tag['slug'] ?? '')])
                : null,
        ];
    }

    return ['items' => $items, 'label' => $label];
}

/**
 * Render clickable tag pills.
 *
 * @param list<array{name?:string,slug?:string}> $tags Tag rows containing display names and optional browse slugs.
 * @param ?string $label Optional accessible label for the tag list.
 * @return void Emit the prepared public tag-list markup.
 */
function render_tag_list(array $tags, ?string $label = null): void
{
    view_render_tag_list(tag_list_view_model($tags, $label));
}

/**
 * Render the bounded direct-tag preview used by public photo cards.
 * @param list<array{name?:string,slug?:string}> $tags All direct tags assigned to the photo.
 * @return void Emits up to three linked tags and an ellipsis when more exist.
 */
function render_photo_card_tag_preview(array $tags): void
{
    if ($tags === []) {
        return;
    }

    $viewModel = tag_list_view_model($tags);
    $viewModel['photo_card_preview_limit'] = PHOTO_CARD_TAG_PREVIEW_LIMIT;
    view_render_tag_list($viewModel);
}

/**
 * Render a one-line tag preview for horizontal gallery cards.
 *
 * Full gallery pages still render every tag through render_tag_list(). This
 * helper keeps card metadata visually stable beside the optional manual date
 * by showing the first tags inline and replacing the remaining tags with a
 * compact ellipsis indicator.
 *
 * @param list<array{name?:string,slug?:string}> $tags Tag rows containing display names and optional browse slugs.
 * @param int $visibleLimit Maximum number of tag pills shown before the ellipsis.
 * @return void Emit the bounded compact tag-list markup.
 */
function render_compact_tag_list(
    array $tags,
    int $visibleLimit = PHOTO_CARD_TAG_PREVIEW_LIMIT,
): void
{
    if (!$tags) {
        return;
    }

    $visibleLimit = max(1, $visibleLimit);
    $visibleTags = array_slice($tags, 0, $visibleLimit);
    $hiddenCount = max(0, count($tags) - count($visibleTags));
    $viewModel = tag_list_view_model($visibleTags);
    $viewModel['hidden_count'] = $hiddenCount;
    $viewModel['more_label'] = $hiddenCount > 0
        ? t('gallery.more_tags', '{count} more tags', ['count' => $hiddenCount])
        : '';
    view_render_compact_tag_list($viewModel);
}
