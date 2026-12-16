<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/public_seo.php
 * Module Type: Controller
 *
 * Purpose:
 *   Prepares crawler-facing SEO view models for public gallery pages.
 *
 * Responsibilities:
 *   - Resolve canonical/social metadata before Views render tags
 *   - Resolve safe JSON-LD image entries and thumbnail fallbacks
 *   - Apply NSFW, sitemap date, metadata, and profiling policies outside Views
 *   - Keep SEO Views independent from Service-layer calls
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
 *   - This controller prepares data only and must not emit SEO markup.
 *
 * Last Updated:
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use function Gallery\Core\absolute_public_url;
use function Gallery\Core\canonical_url_for_gallery;
use function Gallery\Core\gallery_social_preview_image;
use function Gallery\Core\image_alt_text;
use function Gallery\Core\image_public_url;
use function Gallery\Services\content_language_og_locale;
use function Gallery\Services\gallery_description_metadata_text;
use function Gallery\Services\image_nsfw_restricted;
use function Gallery\Services\public_gallery_metadata;
use function Gallery\Services\public_render_profile_count;
use function Gallery\Services\public_render_profile_with_thumbnail_purpose;
use function Gallery\Services\public_sitemap_image_last_modified;
use function Gallery\Services\public_sitemap_lastmod;
use function Gallery\Services\site_name;
use function Gallery\Services\thumbnail_url;
use function Gallery\Services\translation_active_language;

/**
 * Prepare localized crawler text from the same authorized source as the page.
 *
 * @param array{title:string,description:string,tags:list<string>} $metadata Resolved gallery sidecar and localized fields.
 * @return array{title:string,description:string,tags:list<string>} Same title and tags with a plain description or the title fallback.
 */
function public_seo_gallery_metadata(array $metadata): array
{
    $description = gallery_description_metadata_text($metadata['description']);
    $metadata['description'] = $description !== '' ? $description : $metadata['title'];
    return $metadata;
}

/**
 * Prepare canonical, OpenGraph, and Twitter metadata for one public gallery.
 *
 * @param array<string,mixed> $gallery Gallery row.
 * @param array<int,array<string,mixed>> $images Public gallery images.
 * @param ?array{title:string,description:string,tags:list<string>} $metadata Already prepared crawler text, or null to resolve it here.
 * @return array{title:string,description:string,canonical:string,preview_image:?array{url:string,type:string,width:int,height:int,alt:string},site_name:string,og_locale:string} Canonical and social metadata passed to the SEO view.
 */
function public_seo_tags_view_model(
    array $gallery,
    array $images = [],
    ?array $metadata = null,
): array {
    $metadata ??= public_seo_gallery_metadata(public_gallery_metadata($gallery));
    return [
        'title' => $metadata['title'],
        'description' => $metadata['description'],
        'canonical' => canonical_url_for_gallery($gallery),
        'preview_image' => gallery_social_preview_image($gallery, $images),
        'site_name' => site_name(),
        'og_locale' => content_language_og_locale(
            translation_active_language(),
        ),
    ];
}

/**
 * Prepare ImageGallery JSON-LD data for one public gallery.
 *
 * @param array<string,mixed> $gallery Gallery row.
 * @param array<int,array<string,mixed>> $images Public gallery images.
 * @param array<int,array{seo_content_url?:string,seo_thumbnail_url?:string,seo_content_dimensions?:?array{width:int,height:int},...}> $publicMediaManifest Request-local media manifest keyed by image id.
 * @param ?array{title:string,description:string,tags:list<string>} $metadata Already prepared crawler text, or null to resolve it here.
 * @phpstan-type PublicGalleryJsonLd array{'@context':string,'@type':string,name:string,description:string,url:string,image:list<array{'@type':string,position:int,name:string,description:string,contentUrl:string,thumbnailUrl:string,url:string,width?:int,height?:int,dateModified?:string}>,keywords?:list<string>}
 * @return PublicGalleryJsonLd Prepared ImageGallery structured data for the JSON-LD view.
 */
function public_gallery_json_ld_view_model(
    array $gallery,
    array $images = [],
    array $publicMediaManifest = [],
    ?array $metadata = null,
): array {
    $items = [];
    $position = 1;
    $jsonLdImages = array_slice($images, 0, 20);
    public_render_profile_count('seo_json_ld_images', count($jsonLdImages));

    foreach ($jsonLdImages as $image) {
        if (
            ($image['visibility'] ?? 'public') !== 'public'
            || image_nsfw_restricted($image, $gallery)
        ) {
            continue;
        }
        $imageName = gallery_description_metadata_text(
            image_alt_text($image, $gallery, $position),
        );
        if ($imageName === '') {
            $imageName = image_alt_text(['description' => ''] + $image, $gallery, $position);
        }
        $manifestEntry = is_array(
            $publicMediaManifest[(int) ($image['id'] ?? 0)] ?? null,
        )
            ? $publicMediaManifest[(int) ($image['id'] ?? 0)]
            : [];
        $contentUrl = (string) ($manifestEntry['seo_content_url'] ?? '');
        if ($contentUrl === '') {
            $contentUrl = public_render_profile_with_thumbnail_purpose(
                'seo json-ld visible content 1200 fallback',
                static fn(): string => thumbnail_url($image, 1200, 'jpg'),
            );
        } else {
            public_render_profile_count('seo_json_ld_manifest_hits');
        }
        $thumbnailUrl = (string) ($manifestEntry['seo_thumbnail_url'] ?? '');
        if ($thumbnailUrl === '') {
            $thumbnailUrl = public_render_profile_with_thumbnail_purpose(
                'seo json-ld thumbnail 800 fallback',
                static fn(): string => thumbnail_url($image, 800, 'jpg'),
            );
        } else {
            public_render_profile_count('seo_json_ld_manifest_hits');
        }

        $item = [
            '@type' => 'ImageObject',
            'position' => $position++,
            'name' => $imageName,
            'description' => $imageName,
            'contentUrl' => absolute_public_url($contentUrl),
            'thumbnailUrl' => absolute_public_url($thumbnailUrl),
            'url' => absolute_public_url(image_public_url($image, $gallery)),
        ];
        if (isset($manifestEntry['seo_content_dimensions'])) {
            $item += $manifestEntry['seo_content_dimensions'];
        }
        $dateModified = public_sitemap_lastmod(public_sitemap_image_last_modified(
            $image,
        ));
        if ($dateModified !== null) {
            $item['dateModified'] = $dateModified;
        }
        $items[] = $item;
    }

    $metadata ??= public_seo_gallery_metadata(public_gallery_metadata($gallery));
    $jsonLd = [
        '@context' => 'https://schema.org',
        '@type' => 'ImageGallery',
        'name' => $metadata['title'],
        'description' => $metadata['description'],
        'url' => canonical_url_for_gallery($gallery),
        'image' => $items,
    ];
    if (!empty($metadata['tags'])) {
        $jsonLd['keywords'] = $metadata['tags'];
    }
    return $jsonLd;
}
