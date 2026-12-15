<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/public_gallery_cards.php
 * Module Type: Controller
 *
 * Purpose:
 *   Builds public gallery cards and card-level admin controls.
 *
 * Responsibilities:
 *   - Validate and route incoming request data
 *   - Call service-layer functions where possible
 *   - Return redirects, rendered views, or HTTP responses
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
 *   2026-10-20
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use RuntimeException;
use Throwable;
use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\anonymous_preview_url;
use function Gallery\Core\append_cms_footer_script;
use function Gallery\Core\append_cms_head_extras;
use function Gallery\Core\csrf_field;
use function Gallery\Core\csrf_token;
use function Gallery\Core\flash_message;
use function Gallery\Core\css_value;
use function Gallery\Core\current_user;
use function Gallery\Core\db;
use function Gallery\Core\e;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\image_alt_text;
use function Gallery\Core\image_public_url;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\request_method;
use function Gallery\Core\slugify;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\child_galleries;
use function Gallery\Services\child_galleries_tree_preload;
use function Gallery\Services\contained_tags_for_gallery;
use function Gallery\Services\current_user_is_known_under_18;
use function Gallery\Services\current_votes_for_images;
use function Gallery\Services\feature_flag_enabled;
use function Gallery\Services\find_gallery;
use function Gallery\Services\find_gallery_by_folder_path;
use function Gallery\Services\find_gallery_by_slug;
use function Gallery\Services\find_image;
use function Gallery\Services\gallery_access_lifetime_seconds;
use function Gallery\Services\gallery_benchmark_record_public_render;
use function Gallery\Services\gallery_access_requirement;
use function Gallery\Services\gallery_access_schema_ready;
use function Gallery\Services\gallery_allows_direct_public_request;
use function Gallery\Services\gallery_allows_gps_maps;
use function Gallery\Services\gallery_background_asset_url;
use function Gallery\Services\gallery_branch_image_count;
use function Gallery\Services\gallery_branch_image_counts;
use function Gallery\Services\gallery_branch_attachment_usage_counts;
use function Gallery\Services\gallery_branding_asset_url;
use function Gallery\Services\gallery_branding_schema_ready;
use function Gallery\Services\gallery_breadcrumb_ancestors;
use function Gallery\Services\gallery_cover_asset_url;
use function Gallery\Services\gallery_cover_collage_images;
use function Gallery\Services\gallery_cover_image;
use function Gallery\Services\gallery_cover_selection_revision;
use function Gallery\Services\gallery_date_range_display_value;
use function Gallery\Services\gallery_effective_count_badge_enabled;
use function Gallery\Services\gallery_count_badge_needs_total;
use function Gallery\Services\gallery_count_badge_presentation;
use function Gallery\Services\gallery_effective_description_layout;
use function Gallery\Services\gallery_description_layout_normalize;
use function Gallery\Services\gallery_effective_grid_settings;
use function Gallery\Services\gallery_effective_lightbox_browsing_mode;
use function Gallery\Services\gallery_count_dated_rows;
use function Gallery\Services\gallery_effective_visibility;
use function Gallery\Services\gallery_has_map_payload;
use function Gallery\Services\gallery_trash_auto_purge_enabled;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\gallery_trash_enabled;
use function Gallery\Services\gallery_trash_retention_days;
use function Gallery\Services\gallery_lightbox_browsing_mode_normalize;
use function Gallery\Services\gallery_sort_row_has_start_date;
use function Gallery\Services\gallery_sort_rows_by_date_preserving_undated_positions
;
use function Gallery\Services\translation_admin_language;
use function Gallery\Services\gallery_lightbox_excludes_restricted_nsfw;
use function Gallery\Services\gallery_lightbox_fetch_images;
use function Gallery\Services\gallery_lightbox_image_position;
use function Gallery\Services\gallery_lightbox_total_count;
use function Gallery\Services\gallery_nsfw_requirement;
use function Gallery\Services\gallery_voting_allowed;
use function Gallery\Services\grant_gallery_public_access;
use function Gallery\Services\grant_nsfw_guard_access;
use function Gallery\Services\image_has_gps;
use function Gallery\Services\image_map_point;
use function Gallery\Services\image_nsfw_restricted;
use function Gallery\Services\likely_gallery_destination_id;
use function Gallery\Services\main_page_gallery_grid_settings;
use function Gallery\Services\pagination_current_page;
use function Gallery\Services\pagination_gallery_clean_url;
use function Gallery\Services\pagination_grid_columns_class;
use function Gallery\Services\pagination_home_gallery_clean_url;
use function Gallery\Services\pagination_model;
use function Gallery\Services\pagination_photo_thumbnail_sizes_attribute;
use function Gallery\Services\pagination_slice_items;
use function Gallery\Services\picture_game_available;
use function Gallery\Services\public_gallery_media_manifest;
use function Gallery\Services\public_gallery_listing_sql_fragment;
use function Gallery\Services\public_gallery_metadata;
use function Gallery\Services\public_home_search_enabled;
use function Gallery\Services\public_image_display_title;
use function Gallery\Services\public_responsive_thumbnail_loading_attributes;
use function Gallery\Services\public_thumbnail_render_picture_html;
use function Gallery\Services\public_thumbnail_rendering_mode;
use function Gallery\Services\public_path_schema_ready;
use function Gallery\Services\public_render_profile_count;
use function Gallery\Services\public_render_profile_db;
use function Gallery\Services\public_render_profile_set_gallery;
use function Gallery\Services\public_render_profile_span;
use function Gallery\Services\public_render_profile_snapshot;
use function Gallery\Services\public_render_profile_start;
use function Gallery\Services\public_render_profile_with_thumbnail_purpose;
use function Gallery\Services\public_search_normalize_query;
use function Gallery\Services\public_search_query_length;
use function Gallery\Services\public_search_results;
use function Gallery\Services\gallery_date_view_model;
use function Gallery\Views\view_render_gallery_date;
use function Gallery\Views\view_render_pagination_controls;
use function Gallery\Services\resolve_public_gallery_path;
use function Gallery\Services\site_name;
use function Gallery\Services\t;
use function Gallery\Services\tags_for_entities;
use function Gallery\Services\tags_for_entity;
use function Gallery\Services\sort_public_hero_tag_groups;
use function Gallery\Services\smart_gallery_card_summaries;
use function Gallery\Services\smart_gallery_effective_presentation;
use function Gallery\Services\smart_gallery_thumbnail_sizes;
use function Gallery\Services\theme_hero_tag_display_all_enabled;
use function Gallery\Services\theme_hero_tag_scrollbar_enabled;
use function Gallery\Services\theme_hero_tag_scrollbar_rows;
use function Gallery\Services\theme_hero_tag_sort_mode;
use function Gallery\Services\theme_hero_tag_visible_limit;
use function Gallery\Services\telemetry_append_public_script;
use function Gallery\Services\thumbnail_bundle;
use function Gallery\Services\thumbnail_bundle_url;
use function Gallery\Services\thumbnail_bundles_preload;
use function Gallery\Services\thumbnail_picture_html;
use function Gallery\Services\visitor_can_access_gallery;
use function Gallery\Services\visitor_can_access_nsfw_content;
use function Gallery\Views\view_gallery_description_markdown_excerpt;
use function Gallery\Views\view_gallery_description_markdown_html;
use function Gallery\Views\view_render_gallery_json_ld;
use function Gallery\Views\view_render_public_seo_tags;
use function Gallery\Services\admin_log_event;

/**
 * Return the stable responsive loading attributes still used by public gallery cover thumbnails.
 *
 * The first visible cards should load during the initial page render, because
 * lazy-loading a whole first row can leave empty thumbnail slots that then pop
 * in one by one. Later rows remain lazy. Selected-gallery photo cards now obtain
 * their responsive or progressive policy from public_thumbnail_rendering.php.
 *
 * @param int $index Index value.
 * @return string Text result for the caller.
 */
function public_thumbnail_loading_attributes(int $index): string
{
    return public_responsive_thumbnail_loading_attributes($index);
}

/**
 * Build preloaded rendering context for public gallery cards.
 *
 * The card renderer remains responsible for HTML output. This controller helper
 * only coordinates service-layer lookups so visible cards can share batched
 * child-gallery, branch-count, cover, collage, and thumbnail-bundle work.
 *
 * @param array<int,array{id:int|string,title?:string,folder_path?:string,
 *     parent_id?:int|string|null,access_mode?:string,visibility?:string,
 *     count_badge_visibility?:string|null,cover_image_id?:int|string|null,
 *     cover_image_ids?:string|null,cover_image_path?:string|null}>
 *     $galleries Stored gallery identity, access, count and cover fields.
 * @param bool $publicOnly Apply public restrictions to cover selection.
 * @param bool $includeCounts Include image and unique attachment branch counts.
 * @return array<int,array{branch_image_count:int,total_image_count:?int,
 *     media_counts:array{music:int,pdf:int},cover_asset:string,
 *     cover:array{id:int|string,gallery_id:int|string,relative_path:string,
 *         filename?:string,visibility?:string}|null,
 *     collage:list<array{id:int|string,gallery_id:int|string,
 *         relative_path:string,filename?:string,visibility?:string}>}>
 *     Contexts keyed by gallery ID; unavailable or disallowed media counts are
 *     zero so their optional badges remain omitted without a per-card retry.
 */
function public_gallery_card_rendering_contexts(
    array $galleries,
    bool $publicOnly,
    bool $includeCounts,
): array {
    // $galleryIds stores visible gallery ids used for batched card context lookups.
    $galleryIds = array_values(array_unique(array_filter(
        array_map(
            static fn(array $gallery): int => (int) ($gallery['id'] ?? 0),
            $galleries,
        ),
        static fn(int $galleryId): bool => $galleryId > 0,
    )));
    if (!$galleryIds) {
        return [];
    }

    child_galleries_tree_preload($galleryIds, $publicOnly);

    // The displayed public number must follow normal visitor access even within Admin pages.
    $isCountAdmin =
        current_user() !== null
        && !current_user_is_known_under_18()
        && !admin_anonymous_preview_active();
    $countable = $includeCounts
        ? array_values(array_filter($galleries, static fn(array $g): bool => gallery_effective_count_badge_enabled(
            $g,
        )))
        : [];
    $countIds = array_values(array_unique(array_map(
        static fn(array $g): int => (int) $g['id'],
        $countable,
    )));
    // Counts are batched independently of thumbnail preparation and gallery-card iteration.
    $branchCounts = $countIds !== []
        ? gallery_branch_image_counts($countIds, true, true)
        : [];
    // Optional attachment badges follow the same public card policy as the
    // photo badge, even in an Admin session or a protected-card listing.
    $attachmentCountable = $includeCounts
        ? array_values(array_filter(
            $galleries,
            static fn(array $gallery): bool =>
                gallery_effective_count_badge_enabled($gallery)
                && gallery_access_requirement($gallery) === null,
        ))
        : [];
    $attachmentCountIds = array_values(array_unique(array_map(
        static fn(array $gallery): int => (int) $gallery['id'],
        $attachmentCountable,
    )));
    $pdfAttachmentCounts = $attachmentCountIds !== []
        ? gallery_branch_attachment_usage_counts($attachmentCountIds, 'pdf', true)
        : [];
    $musicAttachmentCounts = $attachmentCountIds !== []
        ? gallery_branch_attachment_usage_counts($attachmentCountIds, 'music', true)
        : [];
    $totalIds = $isCountAdmin
        ? array_values(array_unique(array_map(
            static fn(array $g): int => (int) $g['id'],
            array_values(array_filter($countable, static fn(array $g): bool => gallery_count_badge_needs_total(
                $g,
                true,
            ))),
        )))
        : [];
    $totalCounts = $totalIds !== []
        ? gallery_branch_image_counts($totalIds, false)
        : [];
    // $contexts stores preloaded rendering values keyed by gallery id.
    $contexts = [];
    // $thumbnailImages stores all cover and collage images whose thumbnail bundles can be warmed in one pass.
    $thumbnailImages = [];

    foreach ($galleries as $gallery) {
        // $galleryId stores the rendered gallery card id.
        $galleryId = (int) ($gallery['id'] ?? 0);
        if ($galleryId <= 0) {
            continue;
        }

        // $isProtectedPublicCard stores whether this public card must avoid exposing cover media.
        $isProtectedPublicCard =
            $publicOnly && gallery_access_requirement($gallery) !== null;
        // $context stores preloaded values for this card.
        $context = [
            'branch_image_count' => (int) ($branchCounts[$galleryId] ?? 0),
            'total_image_count' => array_key_exists($galleryId, $totalCounts)
                ? (int) $totalCounts[$galleryId]
                : null,
            'cover_asset' => '',
            'cover' => null,
            'collage' => [],
            'media_counts' => [
                'pdf' => (int) ($pdfAttachmentCounts[$galleryId] ?? 0),
                'music' => (int) ($musicAttachmentCounts[$galleryId] ?? 0),
            ],
        ];

        if (!$isProtectedPublicCard) {
            $context['cover_asset'] = gallery_cover_asset_url(
                $gallery,
                $publicOnly,
            );
            if ($context['cover_asset'] === '') {
                $context['cover'] = gallery_cover_image(
                    $galleryId,
                    $publicOnly,
                );
                if (is_array($context['cover'])) {
                    $thumbnailImages[(int) $context['cover']['id']] =
                        $context['cover'];
                } else {
                    $context['collage'] = gallery_cover_collage_images(
                        $galleryId,
                        $publicOnly,
                    );
                    foreach ($context['collage'] as $image) {
                        $thumbnailImages[(int) $image['id']] = $image;
                    }
                }
            }
        }

        $contexts[$galleryId] = $context;
    }

    thumbnail_bundles_preload(array_values($thumbnailImages));

    return $contexts;
}

/**
 * Emit one gallery card with its authorized cover, tags and optional controls.
 *
 * @param array{id:int|string,title?:string,description?:string|null,
 *     folder_path?:string,parent_id?:int|string|null,access_mode?:string,
 *     access_listing?:string,nsfw_enabled?:int|string,
 *     count_badge_visibility?:string|null,cover_image_id?:int|string|null,
 *     cover_image_ids?:string|null,cover_image_path?:string|null,
 *     visibility?:string,description_layout?:string|null,
 *     updated_at?:string|null} $gallery Gallery identity, content, access,
 *     cover choice and presentation settings.
 * @param bool $publicOnly Apply public access restrictions to cover and metadata selection.
 * @param bool $showPublicReorderHandle Show public reorder handle value.
 * @param bool $showSubgalleryBadge Show subgallery badge value.
 * @param int $cardIndex Zero-based card position used to prioritize thumbnail loading.
 * @param array{cover_asset?:string,cover?:array{id:int|string,
 *     gallery_id:int|string,relative_path:string,filename?:string,
 *     visibility?:string}|null,collage?:list<array{id:int|string,
 *     gallery_id:int|string,relative_path:string,filename?:string,
 *     visibility?:string}>,description_layout?:string|null,
 *     branch_image_count?:int,total_image_count?:int|null,
 *     media_counts?:array{music:int,pdf:int}} $cardContext Preloaded covers,
 *     layout and visitor-safe branch counts; a present media_counts key also
 *     prevents retrying unavailable optional counts during rendering.
 * @param bool $pictureManagerEnabled Whether this physical gallery card participates in Picture manager selection.
 * @return void Emits the prepared gallery card.
 */
function render_gallery_card(
    array $gallery,
    bool $publicOnly,
    bool $showPublicReorderHandle = false,
    bool $showSubgalleryBadge = false,
    int $cardIndex = 0,
    array $cardContext = [],
    bool $pictureManagerEnabled = false,
): void {
    // $isProtectedPublicCard stores an intermediate value used by the surrounding gallery workflow.
    $isProtectedPublicCard =
        $publicOnly && gallery_access_requirement($gallery) !== null;
    // $descriptionLayout stores the visual layout selected by Theme or the gallery override.
    $descriptionLayout = array_key_exists('description_layout', $cardContext)
        ? gallery_description_layout_normalize(
            $cardContext['description_layout'],
            gallery_effective_description_layout($gallery),
        )
        : gallery_effective_description_layout($gallery);
    // $coverAsset stores an optional branding/cover asset resolved before rendering.
    $coverAsset = $isProtectedPublicCard
        ? ''
        : (
            array_key_exists('cover_asset', $cardContext)
                ? (string) $cardContext['cover_asset']
                : public_render_profile_span(
                    'gallery_cover_asset_lookup',
                    static fn(): string => gallery_cover_asset_url(
                        $gallery,
                        $publicOnly,
                    ),
                )
        );
    // $cover stores the selected real image when no explicit asset is available.
    $cover = $isProtectedPublicCard || $coverAsset !== ''
        ? null
        : (
            array_key_exists('cover', $cardContext)
                ? $cardContext['cover']
                : public_render_profile_span(
                    'gallery_cover_image_lookup',
                    static fn(): ?array => gallery_cover_image(
                        (int) $gallery['id'],
                        $publicOnly,
                    ),
                )
        );
    // Admin-only totals also appear on a protected gallery card; anonymous protected cards keep the old rule.
    $isCountAdmin =
        current_user() !== null
        && !current_user_is_known_under_18()
        && !admin_anonymous_preview_active();
    $showCountBadge =
        (!$isProtectedPublicCard || $isCountAdmin)
        && $showSubgalleryBadge
        && gallery_effective_count_badge_enabled($gallery);
    // The public portion is the same access-filtered branch count seen by a visitor.
    $branchImageCount = $showCountBadge
        ? (
            array_key_exists('branch_image_count', $cardContext)
                ? (int) $cardContext['branch_image_count']
                : public_render_profile_span('gallery_branch_image_count', static fn(): int => gallery_branch_image_count(
                    (int) $gallery['id'],
                    true,
                    true,
                ))
        )
        : 0;
    $mediaCounts = ['music' => 0, 'pdf' => 0];
    if ($showCountBadge && gallery_access_requirement($gallery) === null) {
        if (array_key_exists('media_counts', $cardContext)) {
            $mediaCounts = $cardContext['media_counts'];
        } else {
            // Standalone cards share the same visitor-only reader as batched
            // listings. This path never rebuilds an unavailable projection.
            $galleryId = (int) $gallery['id'];
            $musicCounts = gallery_branch_attachment_usage_counts(
                [$galleryId],
                'music',
                true,
            );
            $pdfCounts = gallery_branch_attachment_usage_counts(
                [$galleryId],
                'pdf',
                true,
            );
            $mediaCounts = [
                'music' => (int) ($musicCounts[$galleryId] ?? 0),
                'pdf' => (int) ($pdfCounts[$galleryId] ?? 0),
            ];
        }
    }
    $totalImageCount = null;
    if (
        $showCountBadge
        && gallery_count_badge_needs_total($gallery, $isCountAdmin)
    ) {
        $totalImageCount = isset($cardContext['total_image_count'])
            ? (int) $cardContext['total_image_count']
            : gallery_branch_image_count((int) $gallery['id'], false);
    }
    $countBadgePresentation = gallery_count_badge_presentation(
        $gallery,
        $isCountAdmin,
        $branchImageCount,
        $totalImageCount === null ? null : (int) $totalImageCount,
    );
    // $galleryCardTags stores the tags shown in the card body. Own gallery tags win, then contained tags keep the old fallback useful.
    $galleryCardTags = $isProtectedPublicCard
        ? []
        : public_render_profile_span('gallery_card_tag_lookup', static function () use (
            $gallery,
            $publicOnly,
        ): array {
            // $ownTags stores tags attached directly to the gallery record.
            $ownTags = tags_for_entity('gallery', (int) $gallery['id']);
            if ($ownTags) {
                return $ownTags;
            }
            return contained_tags_for_gallery($gallery, $publicOnly);
        });
    // $effectiveVisibility stores the normalized card visibility used for admin-only visual state markers.
    $effectiveVisibility = gallery_effective_visibility($gallery);
    // $showAdminUnpublishedMarker keeps unpublished galleries visible to admins while making their non-public state obvious.
    $cardAdmin = current_user();
    $anonymousPreview = admin_anonymous_preview_active();
    $mutationMetadata = ($cardAdmin['role'] ?? '') === 'admin'
        && !$anonymousPreview;
    $showAdminUnpublishedMarker =
        $cardAdmin
        && !$anonymousPreview
        && $effectiveVisibility === 'unpublished';
    // $coverLoadingAttributes keeps above-the-fold gallery cards eager without forcing later rows to compete for bandwidth.
    $coverLoadingAttributes = public_thumbnail_loading_attributes($cardIndex);
    // $coverPictureHtml stores a stable existing thumbnail renderer result for the selected cover image.
    $coverPictureHtml = '';
    // $collagePictureHtml stores stable thumbnail renderer results for fallback collage images.
    $collagePictureHtml = [];
    if (!$isProtectedPublicCard && $coverAsset === '' && is_array($cover)) {
        $coverThumbnailBundle = public_render_profile_span('subgallery_cover_thumbnail_bundle', static fn(): array => thumbnail_bundle(
            $cover,
        ));
        $coverPictureHtml = public_render_profile_with_thumbnail_purpose(
            'subgallery cover stable picture',
            static fn(): string => thumbnail_picture_html(
                $cover,
                300,
                [300, 600, 800, 960],
                '(max-width: 299px) 300px, 800px',
                '',
                $coverLoadingAttributes,
                $coverThumbnailBundle,
            ),
        );
    } elseif (!$isProtectedPublicCard && $coverAsset === '') {
        // $collage stores this steps working value.
        $collage = array_key_exists('collage', $cardContext)
            ? (array) $cardContext['collage']
            : public_render_profile_span('gallery_cover_collage_lookup', static fn(): array => gallery_cover_collage_images(
                (int) $gallery['id'],
                $publicOnly,
            ));
        foreach ($collage as $image) {
            // Collage images must not use progressive replacement. A metagallery card contains several child covers, and independent delayed srcset upgrades make the card repaint in visible waves. Render a stable srcset immediately and let the browser choose the best candidate once.
            $collageThumbnailBundle = public_render_profile_span('subgallery_collage_thumbnail_bundle', static fn(): array => thumbnail_bundle(
                $image,
            ));
            $collagePictureHtml[] = public_render_profile_with_thumbnail_purpose(
                'subgallery collage stable picture',
                static fn(): string => thumbnail_picture_html(
                    $image,
                    300,
                    [300, 600, 800],
                    '(max-width: 520px) 300px, 420px',
                    '',
                    $coverLoadingAttributes,
                    $collageThumbnailBundle,
                ),
            );
        }
    }

    // Both card orientations consume the same saved Theme tag policy as opened galleries.
    $horizontalMetaHtml = '';
    $dateHtml = '';
    $tagListViewModel = [];
    if (!$isProtectedPublicCard) {
        ob_start();
        view_render_gallery_date(
            gallery_date_view_model($gallery),
            'gallery-card-date',
        );
        $dateHtml = (string) ob_get_clean();

        $sortedTagGroups = sort_public_hero_tag_groups([
            'gallery' => $galleryCardTags,
        ], theme_hero_tag_sort_mode());
        $cardTagViewModel = tag_list_view_model($sortedTagGroups['gallery']);
        $cardTagViewModel['visible_limit'] = theme_hero_tag_visible_limit();
        $cardTagViewModel['display_all'] = theme_hero_tag_display_all_enabled();
        $cardTagViewModel['scrollbar_enabled'] =
            theme_hero_tag_scrollbar_enabled();
        $cardTagViewModel['scrollbar_rows'] = theme_hero_tag_scrollbar_rows();
        $tagListViewModel = $cardTagViewModel;
    }

    // $adminControlsHtml keeps card controls inside the card while each compatibility wrapper owns policy preparation.
    ob_start();
    render_public_gallery_admin_visibility_menu($gallery);
    render_public_gallery_admin_edit_link($gallery, 'card');
    render_public_gallery_admin_delete_form($gallery, 'card');
    $adminControlsHtml = (string) ob_get_clean();

    \Gallery\Views\view_render_public_gallery_card([
        'gallery_id' => (int) $gallery['id'],
        'visit_key' => current_user() === null ? 'g:' . (int) $gallery['id'] : '',
        'title' => (string) ($gallery['title'] ?? ''),
        'url' => gallery_public_url($gallery),
        'visibility' => $effectiveVisibility,
        'updated_at' => (string) ($gallery['updated_at'] ?? ''),
        'cover_selection_revision' => $mutationMetadata
            ? gallery_cover_selection_revision($gallery) : '',
        'mutation_metadata' => $mutationMetadata,
        'description_layout' => $descriptionLayout,
        // A listed password-gated card may expose its title and link, but its
        // description and embedded links remain protected until access is granted.
        'description' => $isProtectedPublicCard
            ? '' : (string) ($gallery['description'] ?? ''),
        'description_links' => $isProtectedPublicCard
            ? [] : public_gallery_description_link_models(
                (string) ($gallery['description'] ?? ''),
            ),
        'is_protected' => $isProtectedPublicCard,
        'show_reorder_handle' => $showPublicReorderHandle,
        'picture_manager_enabled' => $pictureManagerEnabled,
        'show_unpublished_marker' => $showAdminUnpublishedMarker,
        'show_count_badge' => $showCountBadge,
        'branch_image_count' => $branchImageCount,
        'media_counts' => $mediaCounts,
        'count_badge' => $countBadgePresentation,
        'cover_asset' => $coverAsset,
        'cover_loading_attributes' => $coverLoadingAttributes,
        'cover_picture_html' => $coverPictureHtml,
        'collage_picture_html' => $collagePictureHtml,
        'horizontal_meta_html' => $horizontalMetaHtml,
        'date_html' => $dateHtml,
        'tag_list_view_model' => $tagListViewModel,
        'admin_controls_html' => $adminControlsHtml,
    ]);
}

/**
 * Render a placed Smart Gallery with the established public gallery-card structure.
 *
 * @param array{id?:int|string,title?:string,slug?:string,description?:string,placement?:string,placement_order?:int|string} $smartGallery Smart Gallery fields used to render its card.
 * @param int $cardIndex Index used to disambiguate responsive thumbnail markup.
 * @param array{valid?:bool,count?:int,cover?:array{id:int|string,
 *     gallery_id:int|string,relative_path:string,filename?:string}|null,
 *     source_gallery?:array{id?:int|string,folder_path?:string},
 *     media_counts?:array{music:int,pdf:int}} $cardContext Precomputed summary.
 * @return void Renders the card when its placement context is valid.
 */
function render_smart_gallery_card(
    array $smartGallery,
    int $cardIndex = 0,
    array $cardContext = [],
): void {
    $smartGalleryId = (int) ($smartGallery['id'] ?? 0);
    if ($smartGalleryId <= 0)
        return;
    if ($cardContext === []) {
        $contexts = smart_gallery_card_summaries([$smartGallery], true);
        $cardContext = (array) ($contexts[$smartGalleryId] ?? []);
    }
    if (
        $cardContext === []
        || (
            array_key_exists('valid', $cardContext)
            && empty($cardContext['valid'])
        )
    ) {
        return;
    }
    $count = max(0, (int) ($cardContext['count'] ?? 0));
    $cover = isset($cardContext['cover']) && is_array($cardContext['cover'])
        ? $cardContext['cover']
        : null;
    $sourceGallery = isset($cardContext['source_gallery'])
    && is_array($cardContext['source_gallery'])
        ? $cardContext['source_gallery']
        : [];
    $presentation = smart_gallery_effective_presentation($smartGallery);
    // $coverPictureHtml stores the existing responsive Smart Gallery thumbnail output.
    $coverPictureHtml = '';
    if (is_array($cover)) {
        $bundle = thumbnail_bundle($cover);
        $candidateSizes = $sourceGallery !== []
            ? smart_gallery_thumbnail_sizes(
                $presentation,
                $cover,
                $sourceGallery,
                [300, 600, 800, 960],
            ) : [300, 600, 800];
        $fallbackSize = (int) ($candidateSizes[0] ?? 300);
        $coverPictureHtml = public_thumbnail_render_picture_html(
            $cover,
            $fallbackSize,
            $candidateSizes,
            '(max-width: 520px) 300px, 420px',
            '',
            $cardIndex,
            $bundle,
            (string) $presentation['thumbnail_rendering_mode'],
        );
    }

    \Gallery\Views\view_render_public_smart_gallery_card([
        'gallery_id' => $smartGalleryId,
        'visit_key' => current_user() === null ? 's:' . $smartGalleryId : '',
        'title' => (string) ($smartGallery['title'] ?? ''),
        'description' => (string) ($smartGallery['description'] ?? ''),
        'url' => url_for('smart_gallery', [
            'slug' => (string) $smartGallery['slug'],
        ]),
        'count' => $count,
        'media_counts' => (array) ($cardContext['media_counts'] ?? []),
        'card_layout' => (string) ($presentation['card_layout'] ?? 'vertical'),
        'cover_picture_html' => $coverPictureHtml,
        'has_placement' => array_key_exists('placement', $smartGallery),
        'placement' => (string) ($smartGallery['placement'] ?? ''),
        'placement_order' => max(
            0,
            (int) ($smartGallery['placement_order'] ?? 0),
        ),
    ]);
}

/**
 * Render the compact public-page child-gallery creation entry point for logged-in admins.
 *
 * This opens the focused child-gallery creation form in the side panel.
 *
 * @param array<string,mixed> $gallery Parent gallery used for the child link.
 * @param string $placement Hero or card placement.
 * @return void Emit the admin link when inline administration is available.
 */
function render_public_gallery_admin_add_child_link(
    array $gallery,
    string $placement = 'card',
): void {
    $action = public_gallery_admin_creation_view_model($gallery, $placement);
    if ($action !== null) {
        \Gallery\Views\view_render_public_gallery_admin_add_child_link($action);
    }
}

/**
 * Prepare the existing inline creation workflow for a root or child gallery.
 * @param array{id?:int|string,title?:string}|null $parentGallery Parent context, or null for a root gallery.
 * @param string $placement Existing hero or card icon placement.
 * @return array{placement:string,title:string,url:string,panel_url:string}|null Prepared link, or null when inline administration is unavailable.
 */
function public_gallery_admin_creation_view_model(
    ?array $parentGallery = null,
    string $placement = 'hero',
): ?array {
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return null;
    }
    $parentId = (int) ($parentGallery['id'] ?? 0);
    $query = $parentId > 0 ? ['parent_id' => $parentId] : [];
    return [
        'placement' => $placement,
        'title' => (string) ($parentGallery['title'] ?? ''),
        'url' => url_for('admin_new_gallery', $query),
        'panel_url' => url_for('admin_new_gallery', $query + ['panel' => 1]),
    ];
}

/**
 * Render the compact public-page gallery edit entry point for logged-in admins.
 *
 * The link keeps the full admin edit route as its href while enhancing the click
 * into the existing side-panel workflow when JavaScript is available.
 *
 * @param array{id:int|string,title?:string} $gallery Gallery whose edit link is rendered.
 * @param string $placement Public-page placement that selects the compact link style.
 * @return void Outputs the gallery edit link when the current user may administer it.
 */
function render_public_gallery_admin_edit_link(
    array $gallery,
    string $placement = 'card',
): void {
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return;
    }
    \Gallery\Views\view_render_public_gallery_admin_edit_link([
        'placement' => $placement,
        'title' => (string) ($gallery['title'] ?? ''),
        'url' => url_for('admin_edit_gallery', ['id' => $gallery['id']]),
        'panel_url' => url_for('admin_edit_gallery', [
            'id' => $gallery['id'],
            'panel' => 1,
        ]),
        'admin_i18n_language' => translation_admin_language(),
    ]);
}

/**
 * Render the compact public-page gallery delete entry point for logged-in admins.
 *
 * This uses the existing public admin update route and keeps the action as an
 * explicit POST so browsers without JavaScript still have a safe CSRF-protected
 * fallback. JavaScript adds the confirmation prompt before the form is submitted.
 *
 * @param array{id:int|string,title?:string} $gallery Gallery fields used by the delete form.
 * @param string $placement Placement of the compact control, such as hero or card.
 * @return void Renders the delete form when inline administration is available.
 */
function render_public_gallery_admin_delete_form(
    array $gallery,
    string $placement = 'card',
): void {
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return;
    }
    \Gallery\Views\view_render_public_gallery_admin_delete_form([
        'placement' => $placement,
        'name' => trim((string) ($gallery['title'] ?? 'gallery')),
        'gallery_id' => (int) $gallery['id'],
        'action_url' => url_for('admin_public_update_gallery'),
        'csrf_html' => csrf_field(),
        'trash_enabled' => gallery_trash_enabled(),
        'auto_purge_enabled' => gallery_trash_auto_purge_enabled(),
        'retention_days' => gallery_trash_retention_days(),
    ]);
}

/**
 * Render the compact three-state visibility menu for one public gallery card.
 *
 * @param array{id?:int|string,title?:string,visibility?:string} $gallery Gallery fields used by the visibility menu.
 * @return void Renders the menu when inline administration is available.
 */
function render_public_gallery_admin_visibility_menu(array $gallery): void
{
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return;
    }
    $name = trim((string) ($gallery['title'] ?? 'gallery'));
    render_public_admin_visibility_menu(
        'gallery',
        (int) ($gallery['id'] ?? 0),
        $name,
        gallery_effective_visibility($gallery),
        url_for('admin_public_update_gallery'),
    );
}

/**
 * Render the compact public-page photo edit entry point for logged-in admins.
 *
 * The link falls back to the full admin edit image page and uses the current
 * side-panel loader when the gallery JavaScript is active.
 *
 * @param array{id:int|string,title?:string,relative_path?:string} $image Image fields used by the edit link.
 * @return void Renders the edit link when inline administration is available.
 */
function render_public_image_admin_edit_link(array $image): void
{
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return;
    }
    $title = trim((string) ($image['title'] ?? ''));
    $name = $title !== ''
        ? $title
        : (string) ($image['relative_path'] ?? 'photo');
    \Gallery\Views\view_render_public_image_admin_edit_link([
        'name' => $name,
        'url' => url_for('admin_edit_image', ['id' => $image['id']]),
        'panel_url' => url_for('admin_edit_image', [
            'id' => $image['id'],
            'panel' => 1,
        ]),
    ]);
}

/**
 * Render the compact public-page photo delete entry point for logged-in admins.
 *
 * The form reuses the existing public admin image update route. The route removes
 * the image row from the CMS and redirects back to the current public context
 * when JavaScript is unavailable.
 *
 * @param array{id:int|string,title?:string,relative_path?:string} $image Image fields used by the delete form.
 * @return void Renders the form when inline administration is available.
 */
function render_public_image_admin_delete_form(array $image): void
{
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return;
    }
    $title = trim((string) ($image['title'] ?? ''));
    $name = $title !== ''
        ? $title
        : (string) ($image['relative_path'] ?? 'photo');
    \Gallery\Views\view_render_public_image_admin_delete_form([
        'name' => $name,
        'image_id' => (int) $image['id'],
        'action_url' => url_for('admin_public_update_image'),
        'csrf_html' => csrf_field(),
    ]);
}

/**
 * Render the compact three-state visibility menu for one public image card.
 *
 * @param array{id?:int|string,title?:string,relative_path?:string,visibility?:string} $image Image fields used by the visibility menu.
 * @return void Renders the menu when inline administration is available.
 */
function render_public_image_admin_visibility_menu(array $image): void
{
    if (
        !current_user()
        || admin_anonymous_preview_active()
        || !feature_capability_effective_enabled('inline_administration')
    ) {
        return;
    }
    $title = trim((string) ($image['title'] ?? ''));
    $name = $title !== ''
        ? $title
        : (string) ($image['relative_path'] ?? 'photo');
    $visibility = (string) ($image['visibility'] ?? 'draft');
    render_public_admin_visibility_menu(
        'image',
        (int) ($image['id'] ?? 0),
        $name,
        $visibility === 'draft' ? 'unpublished' : $visibility,
        url_for('admin_public_update_image'),
    );
}

/**
 * Render shared accessible visibility-menu markup for a gallery or image card.
 *
 * @param string $kind Entity kind, either gallery or image.
 * @param int $entityId ID of the entity whose visibility is controlled.
 * @param string $name Human-readable entity name shown by the menu.
 * @param string $visibility Current public visibility state.
 * @param string $actionUrl URL receiving the visibility update.
 * @return void Renders the prepared menu through its view.
 */
function render_public_admin_visibility_menu(
    string $kind,
    int $entityId,
    string $name,
    string $visibility,
    string $actionUrl,
): void {
    if ($entityId <= 0)
        return;
    \Gallery\Views\view_render_public_admin_visibility_menu([
        'kind' => $kind,
        'entity_id' => $entityId,
        'name' => $name,
        'visibility' => $visibility,
        'action_url' => $actionUrl,
        'csrf_html' => csrf_field(),
    ]);
}

/**
 * Append browser-only history after a successful public document is prepared.
 * Administrator identity is checked directly, independently of preview/window.
 * @param string $opened Authorized physical/Smart detail key, or empty for a
 *     listing, denied page or standalone-image entry without a gallery visit.
 * @param list<string> $observed Gallery identities actually listed by another
 *     public discovery surface; observation never counts as a direct visit.
 * @return void Appends an escaped bounded payload and revisioned module import;
 *     unavailable optional evidence never breaks normal public navigation.
 */
function public_gallery_visit_progress(string $opened = '', array $observed = []): void
{
    if (current_user() !== null) {
        return;
    }
    try {
        $projection = \Gallery\Services\gallery_visit_projection($opened, $observed);
        $nodes = [];
        foreach ($projection['nodes'] as $key => $node) {
            $row = $node['row'];
            $smart = str_starts_with($key, 's:');
            $nodes[$key] = [
                'title' => (string) ($row['title'] ?? ''),
                'url' => $key === 'r:0' ? '' : ($smart
                    ? url_for('smart_gallery', ['slug' => (string) $row['slug']])
                    : gallery_public_url($row)),
                'children' => $node['children'],
                'watermark' => $node['watermark'],
            ];
        }
        // Root and rewritten public/index.php requests share the URL owner's
        // installation mount, never the executing script's physical directory.
        $mount = \Gallery\Core\request_script_base_path();
        $mount = rawurldecode($mount);
        if (DIRECTORY_SEPARATOR === '\\') {
            // Windows aliases /Galerie and /galerie address this same
            // installation; case-sensitive hosting retains distinct mounts.
            $mount = strtolower($mount);
        }
        $mount = $mount === '.' ? '/' : $mount;
        $payload = json_encode([
            'nodes' => $nodes,
            'opened' => isset($nodes[$opened]) ? $opened : '',
            'ready' => $projection['ready'],
            'storageKey' => 'php-gallery.visit-progress.v1:'
                . '/' . trim($mount, '/'),
            'strings' => array_combine(
                ['unseen', 'partial', 'seen', 'new', 'empty', 'unavailable',
                    'bell', 'mark_unseen', 'mark_all_seen', 'mark_all_unseen',
                    'local'],
                array_map(static fn(string $key): string => \Gallery\Services\t(
                    'gallery.visit.' . $key,
                ), ['unseen', 'partial', 'seen', 'new', 'empty', 'unavailable',
                    'bell', 'mark_unseen', 'mark_all_seen', 'mark_all_unseen',
                    'local']),
            ),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_THROW_ON_ERROR);
        $modulePath = 'assets/gallery-modules/gallery-visit-progress.js';
        $url = \Gallery\Core\asset_url($modulePath) . '?v='
            . filemtime(dirname(__DIR__, 2) . '/public/' . $modulePath);
        append_cms_footer_script(
            'import(' . json_encode($url, JSON_THROW_ON_ERROR) . ')'
            . '.then(m=>m.setupGalleryVisitProgress(' . $payload . '))'
            . '.catch(()=>{});',
        );
    } catch (\Throwable) {
        // Optional UI may be omitted without exposing partial/private evidence.
        error_log('Gallery visit projection is unavailable.');
    }
}
