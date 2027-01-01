<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/gallery_lightbox.php
 * Module Type: Controller
 *
 * Purpose:
 *   Streams lazy JSON metadata for public lightbox navigation.
 *
 * Responsibilities:
 *   - Enforce the same gallery access rules as the public gallery page
 *   - Return small ordered windows of image metadata for asynchronous navigation
 *   - Keep visitor-specific vote state out of shared caches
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
 *   2026-12-12
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\current_user;
use function Gallery\Core\csrf_token;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\image_public_media_url;
use function Gallery\Core\image_public_url;
use function Gallery\Core\url_for;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\tags_for_entities;
use function Gallery\Services\tag_media_type_schema_state;
use function Gallery\Services\current_user_is_known_under_18;
use function Gallery\Services\current_viewer;
use function Gallery\Services\current_votes_for_images;
use function Gallery\Services\content_localize_entities;
use function Gallery\Services\content_localize_entity;
use function Gallery\Services\image_description_revision;
use function Gallery\Services\find_gallery;
use function Gallery\Services\find_image;
use function Gallery\Services\gallery_allows_gps_maps;
use function Gallery\Services\gallery_benchmark_record_auxiliary_render;
use function Gallery\Services\gallery_benchmark_request_trace_enabled;
use function Gallery\Services\gallery_benchmark_trace_mark;
use function Gallery\Services\gallery_lightbox_excludes_restricted_nsfw;
use function Gallery\Services\gallery_lightbox_fetch_images;
use function Gallery\Services\gallery_lightbox_image_position;
use function Gallery\Services\gallery_lightbox_total_count;
use function Gallery\Services\gallery_voting_allowed;
use function Gallery\Services\image_has_gps;
use function Gallery\Services\image_map_point;
use function Gallery\Services\image_nsfw_restricted;
use function Gallery\Services\public_image_display_title;
use function Gallery\Services\public_render_profile_snapshot;
use function Gallery\Services\public_render_profile_start;
use function Gallery\Services\public_render_profile_with_thumbnail_purpose;
use function Gallery\Services\thumbnail_bundle;
use function Gallery\Services\thumbnail_bundles_preload;
use function Gallery\Services\thumbnail_bundle_url;
use function Gallery\Services\lightbox_original_encoded_bytes;
use function Gallery\Services\lightbox_zoom_quality_dimensions;
use function Gallery\Services\description_overlay_public_defaults;
use function Gallery\Services\description_overlay_public_overrides;
use function Gallery\Services\image_map_card_location;
use function Gallery\Services\translation_active_language;
use function Gallery\Services\visitor_can_access_gallery;
use function Gallery\Services\visitor_can_access_gallery_without_admin_bypass;
use function Gallery\Services\viewer_favourites_for_image_ids;
use function Gallery\Services\viewer_favourites_storage_available;
use function Gallery\Services\viewer_source_image_can_reference;

/**
 * Send a JSON response for the lazy lightbox endpoint.
 *
 * @param array<string, mixed> $payload JSON-serializable response fields.
 * @param int $status HTTP status code.
 * @return void Sends the no-store JSON response.
 */
function gallery_lightbox_json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Release the PHP session lock before expensive read-only lightbox metadata work.
 *
 * Gallery authorization, viewer identity, vote/favourite state, NSFW access, and
 * the CSRF token required by rendered vote forms must be captured first. Closing
 * the session afterwards keeps the in-memory values readable while allowing a
 * pagination or reload request from the same visitor to run concurrently.
 * @return void Release an active PHP session lock when one is open.
 */
function cms_release_gallery_lightbox_session_lock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (function_exists(
            'Gallery\\Services\\gallery_benchmark_trace_mark',
        )) {
            gallery_benchmark_trace_mark('lightbox_session_release_begin');
        }
        session_write_close();
        if (function_exists(
            'Gallery\\Services\\gallery_benchmark_trace_mark',
        )) {
            gallery_benchmark_trace_mark('lightbox_session_release_end');
        }
    }
}

/**
 * Convert one image row into the browser metadata shape used by lazy lightbox navigation.
 *
 * @param array<string,mixed> $image Image database row with a score column.
 * @param array<string,mixed> $gallery Gallery database row.
 * @param int $index Zero-based gallery-local lightbox index.
 * @param bool $mapsAllowed True when GPS metadata may be exposed for this gallery.
 * @param bool $votingAllowed True when vote controls should be available.
 * @param array<int,int> $votesById Current viewer vote state keyed by image id.
 * @param bool $includeSourceGalleryContext Whether physical-source context should be exposed to the lightbox UI.
 * @param bool $quickTagEnabled Whether the active administrator may quick-tag this source image.
 * @param list<array{id:int,name:string,slug:string}> $quickPhotoTags Direct image-tag snapshot for this source image.
 * @param array<string,bool|int|string> $overlayDefaults Public caption defaults for this response window.
 * @param bool $sharedGalleryUrl Whether the response carries a common physical gallery URL.
 * @return array{id:int,index:int,gallery_id:int,source_gallery_id:int,full_src:string,
 *     full_bytes?:int,preview_src?:string,quality_dimensions?:array{preview?:array{int,int},full?:array{int,int}},
 *     page_url:string,gallery_url?:string,title:string,description:string,score:int,
 *     user_vote:int,width:int,height:int,description_overlay_override?:array<string,bool|int|string>,
 *     map_location?:array{lat:float,lng:float,title?:string,thumb?:string},
 *     voting_allowed:bool,vote_form_html:string,source_gallery_title?:string,
 *     source_gallery_breadcrumb?:string,source_gallery_url?:string,quick_tag_enabled:bool,
 *     quick_photo_tags:list<array{id:int,name:string,slug:string}>,description_edit_enabled?:bool,
 *     source_description?:string,description_source?:string,description_revision?:string,
 *     description_edit_url?:string} JSON-ready authorized window item.
 */
function gallery_lightbox_json_item(
    array $image,
    array $gallery,
    int $index,
    bool $mapsAllowed,
    bool $votingAllowed,
    array $votesById,
    bool $includeSourceGalleryContext = false,
    bool $quickTagEnabled = false,
    array $quickPhotoTags = [],
    array $overlayDefaults = [],
    bool $sharedGalleryUrl = false,
): array {
    $thumbnailBundle = public_render_profile_with_thumbnail_purpose('lazy lightbox bundle discovery', static fn(): array => thumbnail_bundle(
        $image,
    ));
    $mediaUrl = image_public_media_url($image, $gallery);
    $previewUrl = public_render_profile_with_thumbnail_purpose('lazy lightbox preview 1600', static fn(): string => thumbnail_bundle_url(
        $thumbnailBundle,
        1600,
    ));
    $mapPoint = $mapsAllowed && image_has_gps($image)
        ? public_render_profile_with_thumbnail_purpose('lazy lightbox map preview 300', static fn(): array => image_map_point(
            $image,
            $gallery,
            true,
            $thumbnailBundle,
        ))
        : null;
    $imageId = (int) $image['id'];
    $displayTitle = public_image_display_title($image, $gallery);
    $score = (int) ($image['score'] ?? 0);
    $vote = $votesById[$imageId] ?? 0;
    static $descriptionEditorAllowed = null;
    if ($descriptionEditorAllowed === null) {
        $descriptionEditor = current_user();
        $descriptionEditorAllowed = is_array($descriptionEditor)
            && ($descriptionEditor['role'] ?? '') === 'admin'
            && !admin_anonymous_preview_active()
            && feature_capability_effective_enabled('inline_administration');
    }
    $descriptionEditEnabled = $imageId > 0 && $descriptionEditorAllowed;
    $item = [
        'id' => $imageId,
        'index' => $index,
        'gallery_id' => (int) $gallery['id'],
        'source_gallery_id' => (int) $gallery['id'],
        'full_src' => $mediaUrl,
        'page_url' => image_public_url($image, $gallery),
        'title' => $displayTitle,
        'description' => (string) ($image['description'] ?? ''),
        'score' => $score,
        'user_vote' => $vote,
        'width' => (int) ($image['width'] ?? 0),
        'height' => (int) ($image['height'] ?? 0),
        'voting_allowed' => $votingAllowed,
        'vote_form_html' => render_vote_form_html(
            $imageId,
            $score,
            $vote,
            $votingAllowed,
        ),
        'quick_tag_enabled' => $quickTagEnabled,
        'quick_photo_tags' => $quickPhotoTags,
    ];
    $fullBytes = lightbox_original_encoded_bytes($image);
    if ($fullBytes !== null) {
        $item['full_bytes'] = $fullBytes;
    }
    if ($previewUrl !== '' && $previewUrl !== $mediaUrl) {
        $item['preview_src'] = $previewUrl;
    }
    $qualityDimensions = lightbox_zoom_quality_dimensions(
        $image,
        $previewUrl,
        $mediaUrl,
        $thumbnailBundle,
    );
    if ($qualityDimensions !== []) {
        $item['quality_dimensions'] = $qualityDimensions;
    }
    $overlayOverride = description_overlay_public_overrides(
        $overlayDefaults,
        $image['description_overlay_json'] ?? null,
    );
    if ($overlayOverride !== []) {
        $item['description_overlay_override'] = $overlayOverride;
    }
    if ($mapPoint !== null) {
        $item['map_location'] = image_map_card_location(
            $mapPoint,
            $displayTitle,
            $previewUrl,
            $mediaUrl,
        );
    }
    if ($descriptionEditEnabled) {
        $sourceDescription = (string) ($image['source_description'] ?? $image['description'] ?? '');
        $revisionImage = $image;
        $revisionImage['description'] = $image['source_description']
            ?? $image['description'] ?? null;
        $item['description_edit_enabled'] = true;
        $item['source_description'] = $sourceDescription;
        $item['description_source'] = (string) (
            $image['_content_localization']['description_source'] ?? 'source'
        );
        $item['description_revision'] = image_description_revision($revisionImage);
        $item['description_edit_url'] = url_for(
            'admin_edit_image',
            ['id' => $imageId],
        );
    }
    if ($includeSourceGalleryContext) {
        $sourceContext = is_array(
            $gallery['_smart_gallery_source_context'] ?? null,
        )
            ? $gallery['_smart_gallery_source_context']
            : [
                'id' => (int) $gallery['id'],
                'title' => (string) ($gallery['title'] ?? ''),
                'breadcrumb' => (string) ($gallery['title'] ?? ''),
                'url' => gallery_public_url($gallery),
            ];
        $item['source_gallery_id'] = (int) (
            $sourceContext['id'] ?? $gallery['id']
        );
        $item['source_gallery_title'] = (string) (
            $sourceContext['title']
            ?? $gallery['title']
            ?? ''
        );
        $item['source_gallery_breadcrumb'] = (string) (
            $sourceContext['breadcrumb']
            ?? $sourceContext['title']
            ?? ''
        );
        $item['source_gallery_url'] = (string) (
            $sourceContext['url'] ?? gallery_public_url($gallery)
        );
    }
    if (!$sharedGalleryUrl) {
        $galleryUrl = gallery_public_url($gallery);
        if ($galleryUrl !== ($item['source_gallery_url'] ?? '')) {
            $item['gallery_url'] = $galleryUrl;
        }
    }
    return $item;
}

/**
 * Return an asynchronous ordered metadata window for the public gallery lightbox.
 * @return void Authorize the request and emit the ordered lightbox metadata response.
 */
function cms_gallery_lightbox_data(): void
{
    $benchmarkTracing =
        function_exists(
            'Gallery\\Services\\gallery_benchmark_request_trace_enabled',
        ) && gallery_benchmark_request_trace_enabled();
    if ($benchmarkTracing) {
        gallery_benchmark_trace_mark('lightbox_controller_enter');
        public_render_profile_start(
            'gallery_lightbox',
            (int) ($_GET['id'] ?? 0),
        );
    }
    $gallery = find_gallery((int) ($_GET['id'] ?? 0));
    $anonymousPreview = admin_anonymous_preview_active();
    $viewer = $anonymousPreview
        ? null
        : (current_user_is_known_under_18() ? null : current_user());
    $publicOnly = !$viewer;

    if (!$gallery) {
        gallery_lightbox_json_response([
            'ok' => false,
            'error' => 'not_found',
        ], 404);
        return;
    }
    if ($publicOnly && !($anonymousPreview
        ? visitor_can_access_gallery_without_admin_bypass($gallery)
        : visitor_can_access_gallery($gallery))) {
        gallery_lightbox_json_response([
            'ok' => false,
            'error' => 'forbidden',
        ], 403);
        return;
    }

    $limit = max(1, min(80, (int) ($_GET['limit'] ?? 60)));
    $excludeRestrictedNsfw = gallery_lightbox_excludes_restricted_nsfw(
        $gallery,
        $publicOnly,
    );
    $total = gallery_lightbox_total_count(
        $gallery,
        $publicOnly,
        $excludeRestrictedNsfw,
    );
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    // $targetImageId optionally asks the endpoint for the window containing one map-selected photo.
    $targetImageId = max(0, (int) ($_GET['target_image_id'] ?? 0));
    // $targetIndex remains null when the requested image is outside this authorized lightbox scope.
    $targetIndex = null;
    if ($targetImageId > 0) {
        $targetImage = find_image($targetImageId);
        if ($targetImage) {
            $candidateIndex = gallery_lightbox_image_position(
                $targetImage,
                $gallery,
                $publicOnly,
                $excludeRestrictedNsfw,
            );
            if ($candidateIndex >= 0) {
                $targetIndex = $candidateIndex;
                $offset = max(0, min(
                    max(0, $total - $limit),
                    $candidateIndex - intdiv($limit, 2),
                ));
            }
        }
    }
    if ($total > 0 && $offset >= $total) {
        $offset = max(0, $total - $limit);
    }

    $images = gallery_lightbox_fetch_images(
        $gallery,
        $publicOnly,
        $offset,
        $limit,
        $excludeRestrictedNsfw,
    );
    $contentLanguage = translation_active_language();
    $imageIds = array_map(
        static fn(array $image): int => (int) $image['id'],
        $images,
    );
    $votesById = current_votes_for_images($imageIds);
    $quickTagUser = current_user();
    $quickTagEnabled =
        is_array($quickTagUser)
        && ($quickTagUser['role'] ?? '') === 'admin'
        && !$anonymousPreview
        && feature_capability_effective_enabled('inline_administration')
        && tag_media_type_schema_state() !== 'unknown';
    $quickTagsById = [];
    if ($quickTagEnabled) {
        foreach (tags_for_entities('image', $imageIds) as $taggedImageId => $rows) {
            $quickTagsById[(int) $taggedImageId] = array_map(
                static fn(array $tag): array => [
                    'id' => (int) ($tag['id'] ?? 0),
                    'name' => (string) ($tag['name'] ?? ''),
                    'slug' => (string) ($tag['slug'] ?? ''),
                ],
                $rows,
            );
        }
    }
    $viewerPrincipal = $anonymousPreview ? null : current_viewer();
    $viewerFavouriteStates = $viewerPrincipal !== null
    && viewer_favourites_storage_available()
        ? viewer_favourites_for_image_ids(
            (int) $viewerPrincipal['id'],
            $imageIds,
        )
        : null;
    $viewerFavouriteRequiresSourceRecheck =
        is_array($viewerFavouriteStates) && $viewer !== null;
    $mapsAllowed = gallery_allows_gps_maps($gallery);
    $votingAllowed = gallery_voting_allowed($gallery);
    $nsfwAllowed = !$excludeRestrictedNsfw;
    if ($votingAllowed) {
        csrf_token();
    }

    cms_release_gallery_lightbox_session_lock();

    $gallery = content_localize_entity('gallery', $gallery, $contentLanguage);
    $images = content_localize_entities('image', $images, $contentLanguage);
    $renderImages = [];
    foreach ($images as $rowIndex => $image) {
        if (
            $publicOnly
            && image_nsfw_restricted($image, $gallery)
            && !$nsfwAllowed
        ) {
            continue;
        }
        $renderImages[$rowIndex] = $image;
    }
    thumbnail_bundles_preload(array_values($renderImages));
    $overlayDefaults = description_overlay_public_defaults(
        $gallery['presentation_json'] ?? null,
    );
    $items = [];

    foreach ($renderImages as $rowIndex => $image) {
        $items[] = gallery_lightbox_json_item(
            $image,
            $gallery,
            $offset + $rowIndex,
            $mapsAllowed,
            $votingAllowed,
            $votesById,
            false,
            $quickTagEnabled,
            $quickTagsById[(int) $image['id']] ?? [],
            overlayDefaults: $overlayDefaults,
            sharedGalleryUrl: true,
        );
        if (
            is_array($viewerFavouriteStates)
            && (
                !$viewerFavouriteRequiresSourceRecheck
                || viewer_source_image_can_reference((int) $image['id'])
            )
        ) {
            $lastItemIndex = array_key_last($items);
            if ($lastItemIndex !== null) {
                $items[$lastItemIndex]['viewer_favourite'] =
                    !empty($viewerFavouriteStates[(int) $image['id']]);
            }
        }
    }

    if ($benchmarkTracing) {
        gallery_benchmark_trace_mark('lightbox_payload_ready', [
            'offset' => $offset,
            'limit' => $limit,
            'items' => count($items),
        ]);
        gallery_benchmark_record_auxiliary_render(
            $gallery,
            public_render_profile_snapshot(),
            'lightbox_metadata',
        );
    }

    gallery_lightbox_json_response([
        'ok' => true,
        'gallery_id' => (int) $gallery['id'],
        'gallery_url' => gallery_public_url($gallery),
        ...($overlayDefaults !== [] ? ['description_overlay_defaults' => $overlayDefaults] : []),
        'total' => $total,
        'offset' => $offset,
        'limit' => $limit,
        'count' => count($items),
        'target_index' => $targetIndex,
        'items' => $items,
    ]);
}
