<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/public_search.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles the HTTP boundary for optional progressive public search requests.
 *
 * Responsibilities:
 *   - Validate browser-supplied search and phase parameters
 *   - Resolve optional gallery-branch context without exposing inaccessible galleries
 *   - Delegate search execution to service-layer orchestration
 *   - Return bounded JSON responses and HTTP error status codes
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
 *   - Database access and search ranking belong in model/service layers, not here.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use const Gallery\Services\PUBLIC_SEARCH_MIN_QUERY_LENGTH;
use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\current_user;
use function Gallery\Core\url_for;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\find_gallery;
use function Gallery\Services\gallery_allows_direct_public_request;
use function Gallery\Services\public_home_search_enabled;
use function Gallery\Services\public_search_normalize_query;
use function Gallery\Services\public_search_phase_results;
use function Gallery\Services\public_search_phase_supported;
use function Gallery\Services\public_search_query_length;
use function Gallery\Services\public_search_results;
use function Gallery\Services\t;
use function Gallery\Services\translation_bootstrapped_language;
use function Gallery\Services\visitor_can_access_gallery_without_admin_bypass;

/**
 * Schedule successive browser search work after input settles.
 * Type: array{delay_ms:int,media_delay_ms:int,descriptive_delay_ms:int,deep_delay_ms:int}.
 * Units: milliseconds. Scope: one enabled public search bar.
 * Consumers: public_search_bar_view_model and the browser's progressive search.
 * Rationale: retain the input debounce and progressively defer heavier phases.
 */
const PUBLIC_SEARCH_BAR_DELAYS_MS = [
    'delay_ms' => 200,
    'media_delay_ms' => 100,
    'descriptive_delay_ms' => 300,
    'deep_delay_ms' => 550,
];

/**
 * Prepare the public-search bar presentation model for one public page.
 *
 * @param array{id:int}|null $gallery Optional gallery context.
 * @return array{enabled:bool,search_url:string,search_id:string,context_id:string,
 *     gallery_id:int|null,aria_label:string,placeholder:string,context_label:string,
 *     clear_label:string,loading_label:string,empty_label:string,error_label:string,
 *     min_length:int,delay_ms:int,media_delay_ms:int,descriptive_delay_ms:int,
 *     deep_delay_ms:int} Complete presentation data for Home or one gallery, including disabled bars.
 */
function public_search_bar_view_model(?array $gallery = null): array
{
    $enabled = public_home_search_enabled();
    $galleryId = $gallery ? (int) ($gallery['id'] ?? 0) : 0;
    $searchId = $galleryId > 0
        ? 'public-gallery-search-input-' . $galleryId
        : 'public-home-search-input';
    $contextId = $galleryId > 0
        ? 'public-gallery-search-context-' . $galleryId
        : '';

    return [
        'enabled' => $enabled,
        'search_url' => url_for('public_search', admin_anonymous_preview_active()
            ? ['view_as' => 'anonymous'] : []),
        'search_id' => $searchId,
        'context_id' => $contextId,
        'gallery_id' => $galleryId > 0 ? $galleryId : null,
        'aria_label' => $galleryId > 0
            ? t('search.gallery_label', 'Search this gallery and all galleries')
            : t('search.home_label', 'Search galleries and photos'),
        'placeholder' => $galleryId > 0
            ? t(
                'search.gallery_placeholder',
                'Search this gallery, subgalleries, tags, photos...',
            )
            : t('search.placeholder', 'Search galleries, tags, photos...'),
        'context_label' => t(
            'search.context_current_gallery',
            'Search only this gallery and its subgalleries',
        ),
        'clear_label' => t('search.clear', 'Clear search'),
        'loading_label' => t('search.loading', 'Searching...'),
        'empty_label' => t('search.empty', 'No matches found.'),
        'error_label' => t(
            'search.error',
            'Search is temporarily unavailable.',
        ),
        'min_length' => PUBLIC_SEARCH_MIN_QUERY_LENGTH,
    ] + PUBLIC_SEARCH_BAR_DELAYS_MS;
}

/**
 * Return JSON results for the optional public live search.
 *
 * @return void Emits JSON results or an HTTP error response.
 */
function cms_public_search(): void
{
    header('Content-Type: application/json; charset=utf-8');
    if (!public_home_search_enabled()) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'disabled']);
        return;
    }

    $query = public_search_normalize_query((string) ($_GET['q'] ?? ''));
    if (public_search_query_length($query) < PUBLIC_SEARCH_MIN_QUERY_LENGTH) {
        echo json_encode(['ok' => true, 'query' => $query, 'results' => []]);
        return;
    }

    try {
        $phase = trim((string) ($_GET['phase'] ?? ''));
        $contextGallery = public_search_context_from_request();
        $adminAction = [];
        $isAdmin = (current_user()['role'] ?? '') === 'admin';
        $anonymousPreview = $isAdmin ? admin_anonymous_preview_active() : null;
        if ($isAdmin
            && !$anonymousPreview
            && feature_capability_effective_enabled('smart_galleries')) {
            $adminAction = [
                'save_smart_gallery_url' => url_for('admin_smart_galleries', ['from_search' => $query]),
                'save_smart_gallery_label' => t('smart_gallery.save_search', 'Save search as Smart Gallery'),
            ];
        }

        if ($phase !== '' && !public_search_phase_supported($phase)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'invalid_phase']);
            return;
        }

        $anonymousPreview ??= admin_anonymous_preview_active();
        $contentLanguage = translation_bootstrapped_language();
        if ($phase !== '') {
            echo json_encode([
                'ok' => true,
                'query' => $query,
                'phase' => $phase,
                'phase_complete' => true,
                'results' => public_search_phase_results(
                    $phase,
                    $query,
                    14,
                    $contextGallery,
                    $anonymousPreview,
                    $contentLanguage,
                ),
            ] + $adminAction);
            return;
        }

        echo json_encode([
            'ok' => true,
            'query' => $query,
            'results' => public_search_results(
                $query,
                14,
                $contextGallery,
                $anonymousPreview,
                $contentLanguage,
            ),
        ] + $adminAction);
    } catch (Throwable $exception) {
        admin_log_event(
            'warning',
            'public_search.failed',
            'Public search request failed.',
            [
                'exception' => $exception->getMessage(),
            ],
        );
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'search_failed']);
    }
}

/**
 * Return a public search context model from the current request.
 * Anonymous preview cannot scope a search using administrator-only access.
 *
 * @return ?array Structured result data for the caller.
 */
function public_search_context_from_request(): ?array
{
    $contextOnly = (string) ($_GET['context_only'] ?? '') === '1';
    $galleryId = (int) ($_GET['gallery_id'] ?? 0);
    if (!$contextOnly || $galleryId <= 0) {
        return null;
    }

    $gallery = find_gallery($galleryId, true);
    if (!$gallery || !gallery_allows_direct_public_request($gallery)
        || (admin_anonymous_preview_active()
            && !visitor_can_access_gallery_without_admin_bypass($gallery))) {
        return null;
    }

    return $gallery;
}
