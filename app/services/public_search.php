<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/public_search.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides reusable application logic for the optional public live search.
 *
 * Responsibilities:
 *   - Read the global public search setting
 *   - Orchestrate compatibility public-search policy and result shaping
 *   - Return compact result models for the browser search UI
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
 *   - SQL/PDO access belongs in app/models/public_search.php.
 *
 * Last Updated:
 *   2026-09-19
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\current_user;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\image_public_url;
use function Gallery\Models\public_search_model_compatibility_gallery_rows;
use function Gallery\Models\public_search_model_compatibility_image_rows;

/**
 * Name the setting controlling the public home-page search surface.
 * Type: string. Units: app-setting key. Scope: site-level public UI preference.
 * Consumers: public_home_search_enabled and its Admin save helper.
 * Rationale: Keep the persisted key stable while the feature capability gate
 *     remains the authoritative runtime override.
 */
const PUBLIC_HOME_SEARCH_SETTING = 'public_home_search_enabled';

/**
 * Bound the default number of cards returned by one public home search.
 * Type: int. Units: result cards. Scope: one public search response.
 * Consumers: public_search_results default argument.
 * Rationale: Twelve cards provide a useful mixed gallery/photo list without
 *     expanding the initial response.
 */
const PUBLIC_HOME_SEARCH_RESULT_LIMIT = 12;

/**
 * Require enough query text to admit a public search.
 * Type: int. Units: query characters, or bytes in the legacy length fallback.
 * Scope: public search admission, parsed terms, phase discovery and diagnostics.
 * Consumers: search controllers, services and the prepared search bar.
 * Rationale: preserve the two-character boundary before any search work.
 */
const PUBLIC_SEARCH_MIN_QUERY_LENGTH = 2;

/**
 * Bound alternatives in a Boolean search expression.
 * Type: int. Units: OR groups. Scope: public and native gallery search.
 * Consumers: public_search_parse_groups.
 * Rationale: four alternatives bound the query work while permitting OR.
 */
const PUBLIC_SEARCH_QUERY_GROUP_LIMIT = 4;

/**
 * Bound required terms across a Boolean search expression.
 * Type: int. Units: terms or quoted phrases. Scope: one parsed expression.
 * Consumers: public_search_parse_groups.
 * Rationale: twelve terms bound the number of database match expressions.
 */
const PUBLIC_SEARCH_QUERY_TERM_LIMIT = 12;

/**
 * Return whether public search is enabled, defaulting on without changing saved preferences.
 *
 * @return bool True when the condition matches.
 */
function public_home_search_enabled(): bool
{
    if (
        function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        )
        && !feature_capability_effective_enabled('public_search')
    ) {
        return false;
    }
    return app_setting(PUBLIC_HOME_SEARCH_SETTING, '1') === '1';
}

/**
 * Persist the global public home search setting.
 *
 * @param bool $enabled Enabled flag.
 * @return void Persists the normalized '1' or '0' setting value.
 */
function set_public_home_search_enabled(bool $enabled): void
{
    set_app_setting(PUBLIC_HOME_SEARCH_SETTING, $enabled ? '1' : '0');
}

/**
 * Normalize a browser-supplied public search query.
 *
 * @param string $query Query value.
 * @return string Text result for the caller.
 */
function public_search_normalize_query(string $query): string
{
    $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
    if (function_exists('mb_substr')) {
        return mb_substr($query, 0, 120);
    }
    return substr($query, 0, 120);
}

/**
 * Flush the current unquoted token into the Boolean search groups.
 *
 * A named call is required here so the selective runtime dependency compiler
 * can resolve this parser without introducing an unreviewed variable callable.
 *
 * @param array<int,array<int,string>> $groups Completed disjunction groups, modified by reference.
 * @param array<int,string> $current Current conjunction operands, modified by reference.
 * @param string $token Pending unquoted term, consumed by reference.
 * @return void
 */
function public_search_flush_query_token(
    array &$groups,
    array &$current,
    string &$token,
): void {
    if ($token === '') {
        return;
    }
    $word = $token;
    $token = '';
    if ($word === 'AND') {
        return;
    }
    if ($word === 'OR') {
        if ($current !== []) {
            $groups[] = $current;
            $current = [];
        }
        return;
    }
    $current[] = $word;
}

/**
 * Parse public search into OR groups of AND terms and quoted exact phrases.
 *
 * Unquoted spaces, commas, semicolons, slashes and ampersands imply AND.
 * The explicit uppercase OR keyword or a pipe starts a new alternative.
 * A matching pair of common straight/typographic quotes preserves internal
 * whitespace as one ordered substring. Apostrophes within ordinary words
 * remain literal. Unclosed quotes are treated as separators while typing.
 *
 * A bounded number of terms prevents pathological dynamic search expressions.
 * An over-limit query returns no matches rather than silently dropping terms.
 *
 * @param string $query Normalized browser query.
 * @param array<int,array<int,true>>|null $quoted Optional caller-initialized map
 *     filled with the positions of quoted terms in each returned group.
 * @return array<int,array<int,string>> OR groups containing required terms.
 */
function public_search_parse_groups(string $query, ?array &$quoted = null): array
{
    if ($quoted !== null) {
        $quoted = [];
    }
    $chars = preg_split('//u', $query, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars)) {
        return [];
    }
    $quotes = [
        '"' => '"',
        "'" => "'",
        '„' => '“',
        '“' => '”',
        '”' => '“',
        '«' => '»',
        '‹' => '›',
        '‚' => '‘',
        '‘' => '’',
        '「' => '」',
        '『' => '』',
    ];
    $groups = [];
    $current = [];
    $token = '';

    $count = count($chars);
    for ($i = 0; $i < $count; $i++) {
        $char = $chars[$i];
        if ($token === '' && isset($quotes[$char])) {
            $closer = $quotes[$char];
            $closingIndex = -1;
            for ($j = $i + 1; $j < $count; $j++) {
                if ($chars[$j] === $closer) {
                    $closingIndex = $j;
                    break;
                }
            }
            if ($closingIndex >= 0) {
                $phrase = trim(implode('', array_slice(
                    $chars,
                    $i + 1,
                    $closingIndex - $i - 1,
                )));
                if ($phrase !== '') {
                    if ($quoted !== null) {
                        $quoted[count($groups)][count($current)] = true;
                    }
                    $current[] = $phrase;
                }
                $i = $closingIndex;
                continue;
            }
            // An incomplete opening quote must not block incremental typing.
            continue;
        }
        if ($char === '|') {
            public_search_flush_query_token($groups, $current, $token);
            if ($current !== []) {
                $groups[] = $current;
                $current = [];
            }
            continue;
        }
        if (preg_match('/^[\p{Z}\s,;\/&]+$/u', $char) === 1) {
            public_search_flush_query_token($groups, $current, $token);
            continue;
        }
        $token .= $char;
    }
    public_search_flush_query_token($groups, $current, $token);
    if ($current !== []) {
        $groups[] = $current;
    }

    $terms = 0;
    foreach ($groups as $group) {
        $terms += count($group);
    }
    if (count($groups) > PUBLIC_SEARCH_QUERY_GROUP_LIMIT
        || $terms > PUBLIC_SEARCH_QUERY_TERM_LIMIT) {
        if ($quoted !== null) {
            $quoted = [];
        }
        return [];
    }
    return $groups;
}

/**
 * Return compact public search results for galleries and photos.
 *
 * @param string $query Search text normalized before candidate lookup.
 * @param int $limit Maximum number of gallery and photo result cards; defaults
 *     to the public home search result policy and is capped at 30.
 * @param ?array{id:int,folder_path:string} $contextGallery Optional gallery branch that limits matches to its subtree.
 * @param bool|null $anonymousPreview Verified restrictive audience, or null for a legacy request-bound caller.
 * @param string|null $contentLanguage Prepared content language, or null for a legacy request-bound caller.
 * @return list<array{key:string,type:'gallery'|'photo',label:string,title:string,subtitle:string,url:string,score:int}> Ranked public gallery and photo result cards, or an empty list when the query is invalid.
 */
function public_search_results(
    string $query,
    int $limit = PUBLIC_HOME_SEARCH_RESULT_LIMIT,
    ?array $contextGallery = null,
    ?bool $anonymousPreview = null,
    ?string $contentLanguage = null,
): array {
    $query = public_search_normalize_query($query);
    if (public_search_query_length($query) < PUBLIC_SEARCH_MIN_QUERY_LENGTH) {
        return [];
    }
    $groups = public_search_parse_groups($query);
    if ($groups === []) {
        return [];
    }
    if (count($groups) === 1 && count($groups[0]) === 1) {
        // Keep the optimized historic path for one word or one exact phrase.
        $query = $groups[0][0];
        if (public_search_query_length($query) < PUBLIC_SEARCH_MIN_QUERY_LENGTH) {
            return [];
        }
    } else {
        return public_search_compound_results($groups, $limit, $contextGallery, $anonymousPreview, $contentLanguage);
    }

    $limit = max(1, min(30, $limit));
    $galleryLimit = max(4, (int) ceil($limit * 0.6));
    $imageLimit = max(4, $limit - $galleryLimit + 4);
    $galleryResults = public_search_gallery_results(
        $query,
        $galleryLimit,
        $contextGallery,
        $anonymousPreview,
        $contentLanguage,
    );
    $imageResults = public_search_image_results(
        $query,
        $imageLimit,
        $contextGallery,
        $anonymousPreview,
        $contentLanguage,
    );

    $merged = [];
    foreach ($galleryResults as $result) {
        $merged[] = $result;
    }
    foreach ($imageResults as $result) {
        $merged[] = $result;
    }

    usort($merged, static function (array $left, array $right): int {
        $scoreCompare =
            (int) ($right['score'] ?? 0) <=> (int) ($left['score'] ?? 0);
        if ($scoreCompare !== 0) {
            return $scoreCompare;
        }
        return strcasecmp(
            (string) ($left['title'] ?? ''),
            (string) ($right['title'] ?? ''),
        );
    });

    return array_slice(array_map(static function (array $result): array {
        $result['rank'] = (int) ($result['score'] ?? 0);
        unset($result['score']);
        return $result;
    }, $merged), 0, $limit);
}

/**
 * Return the user-visible query length in characters.
 *
 * @param string $query Query value.
 * @return int Integer result for the caller.
 */
function public_search_query_length(string $query): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($query);
    }
    return strlen($query);
}

/**
 * Use the prepared content language or preserve lazy legacy locale resolution.
 *
 * @param string|null $contentLanguage Resolved request content language, or null for a standalone caller.
 * @return string Language code used for authored content lookup.
 */
function public_search_content_language(?string $contentLanguage): string
{
    return $contentLanguage ?? translation_active_language();
}

/**
 * Return whether public-search persistence must restrict galleries to listed access.
 *
 * Public visibility/access policy stays in the service layer, while the model
 * translates this semantic decision into SQL.
 *
 * @return bool True when public queries must require listed galleries.
 */
function public_search_listing_requires_listed(): bool
{
    gallery_visibility_assert_public_policy_available();
    gallery_access_assert_public_policy_available();
    return gallery_access_schema_ready();
}

/**
 * Retain live identity revalidation at the existing search authorization point.
 *
 * Only callers using the legacy PHP contract resolve the request audience here.
 * An explicit restrictive audience survives subsequent identity changes, and
 * the ordinary authorization operation still determines current resource access.
 *
 * @param bool|null $anonymousPreview Verified restrictive audience, or null for a legacy caller.
 * @return bool Whether access must exclude administrator bypass.
 */
function public_search_live_preview_mode(?bool $anonymousPreview): bool
{
    if ($anonymousPreview === null) {
        return admin_anonymous_preview_active();
    }
    current_user();
    return $anonymousPreview;
}

/**
 * Return whether one gallery may be exposed by public search to this visitor.
 *
 * Search is a discovery surface, so direct-URL reachability is not sufficient:
 * the gallery must be publicly listed and the current visitor must satisfy the
 * same inherited password, share-link, and NSFW policy as the gallery page.
 * Anonymous preview uses the existing visitor-only authorization boundary.
 *
 * @param array<string,mixed> $gallery Canonical gallery row checked against public listing and visitor access policy.
 * @param bool|null $anonymousPreview Verified restrictive audience, or null for a legacy request-bound caller.
 * @return bool True when the gallery may appear in public search results.
 */
function public_search_gallery_visible_to_current_visitor(
    array $gallery,
    ?bool $anonymousPreview = null,
): bool {
    return (
        gallery_is_public_listed($gallery)
            && (public_search_live_preview_mode($anonymousPreview)
                ? visitor_can_access_gallery_without_admin_bypass($gallery)
                : visitor_can_access_gallery($gallery))
    );
}

/**
 * Return whether one image may be exposed by public search to this visitor.
 *
 * The gallery must remain publicly listed, while image visibility, inherited
 * gallery authorization, and image/gallery NSFW policy are delegated to the
 * canonical public-image authorization helper. Anonymous preview deliberately
 * uses the visitor-only variant rather than the administrator bypass.
 *
 * @param array<string,mixed> $image Search image row checked against public visibility policy.
 * @param array<string,mixed> $gallery Canonical owning gallery row used for inherited access checks.
 * @param bool|null $anonymousPreview Verified restrictive audience, or null for a legacy request-bound caller.
 * @return bool True when the image may appear in public search results.
 */
function public_search_image_visible_to_current_visitor(
    array $image,
    array $gallery,
    ?bool $anonymousPreview = null,
): bool {
    return (
        gallery_is_public_listed($gallery)
            && (public_search_live_preview_mode($anonymousPreview)
                ? public_image_visible_to_current_visitor_without_admin_bypass(
                    $image, $gallery,
                )
                : public_image_visible_to_current_visitor($image, $gallery))
    );
}

/**
 * Return whether local AI metadata may participate in public search.
 *
 * The capability master is checked before schema inspection so disabling local
 * AI metadata preserves stored rows without continuing to query or rank by them.
 *
 * @return bool True when AI-backed search enrichment is available.
 */
function public_search_ai_metadata_ready(): bool
{
    if (
        function_exists(__NAMESPACE__
            . '\\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('ai_image_metadata')
    ) {
        return false;
    }
    return (
        function_exists(__NAMESPACE__ . '\\ai_image_analysis_schema_ready')
            && ai_image_analysis_schema_ready()
    );
}

/**
 * Return gallery matches for the public search endpoint.
 *
 * @param string $query Query value.
 * @param int $limit Maximum number of items.
 * @param ?array{id:int,folder_path:string} $contextGallery Optional gallery scope for the search.
 * @param bool|null $anonymousPreview Verified restrictive audience, or null for a legacy request-bound caller.
 * @param string|null $contentLanguage Prepared content language, or null for a legacy request-bound caller.
 * @return list<array{key:string,type:string,label:string,title:string,subtitle:string,url:string,score:int}> Ranked gallery result cards visible to this visitor.
 */
function public_search_gallery_results(
    string $query,
    int $limit,
    ?array $contextGallery = null,
    ?bool $anonymousPreview = null,
    ?string $contentLanguage = null,
): array {
    $listedOnly = public_search_listing_requires_listed();
    $aiSearchReady = public_search_ai_metadata_ready();
    $contentLanguage = public_search_content_language($contentLanguage);
    $localizedGallerySearchReady =
        content_localization_enabled()
        && content_localization_schema_ready('gallery');
    $tagMediaTypeState = tag_media_type_schema_state();

    nsfw_guard_assert_public_policy_available();
    $allowNsfw = !nsfw_guard_schema_ready()
        || (public_search_live_preview_mode($anonymousPreview)
            ? visitor_can_access_nsfw_content_without_admin_bypass()
            : visitor_can_access_nsfw_content());

    $galleryRows = public_search_model_compatibility_gallery_rows(
        $query,
        $listedOnly,
        $contextGallery,
        $aiSearchReady,
        $localizedGallerySearchReady,
        $contentLanguage,
        $tagMediaTypeState,
        $limit,
        $allowNsfw,
    );
    $authorizedGalleryRows = [];
    foreach ($galleryRows as $gallery) {
        if (public_search_gallery_visible_to_current_visitor($gallery, $anonymousPreview)) {
            $authorizedGalleryRows[] = $gallery;
        }
    }
    $galleryRows = $authorizedGalleryRows;
    if ($localizedGallerySearchReady) {
        $galleryRows = content_localize_entities(
            'gallery',
            $galleryRows,
            $contentLanguage,
        );
    }

    $results = [];
    foreach ($galleryRows as $gallery) {
        $tagNames = trim((string) ($gallery['gallery_tag_names'] ?? ''));
        $containedTags = trim((string) ($gallery['image_tag_names'] ?? ''));
        $details = [];
        if ($tagNames !== '') {
            $details[] = t(
                'search.tags_prefix',
                'Tags: {tags}',
                ['tags' => public_search_compact_text($tagNames, 120)],
            );
        }
        if ($containedTags !== '' && $containedTags !== $tagNames) {
            $details[] = t(
                'search.photo_tags_prefix',
                'Photo tags: {tags}',
                ['tags' => public_search_compact_text($containedTags, 120)],
            );
        }
        $description = public_search_compact_text(
            (string) ($gallery['description'] ?? ''),
            180,
        );
        if ($description !== '') {
            $details[] = $description;
        }
        $score =
            (int) ($gallery['exact_title_score'] ?? 0)
            + (int) ($gallery['title_score'] ?? 0)
            + (int) ($gallery['gallery_tag_score'] ?? 0)
            + (int) ($gallery['image_name_score'] ?? 0)
            + (int) ($gallery['ai_score'] ?? 0);
        $results[] = [
            'key' => 'gallery:' . (int) ($gallery['id'] ?? 0),
            'type' => 'gallery',
            'label' => t('search.type_gallery', 'Gallery'),
            'title' => (string) $gallery['title'],
            'subtitle' => implode(' · ', array_filter($details)),
            'url' => gallery_public_url($gallery),
            'score' => $score,
        ];
    }

    return $results;
}

/**
 * Return image matches for the public search endpoint.
 *
 * @param string $query Query value.
 * @param int $limit Maximum number of items.
 * @param ?array{id:int,folder_path:string} $contextGallery Optional gallery scope for the search.
 * @param bool|null $anonymousPreview Verified restrictive audience, or null for a legacy request-bound caller.
 * @param string|null $contentLanguage Prepared content language, or null for a legacy request-bound caller.
 * @return list<array{key:string,type:string,label:string,title:string,subtitle:string,url:string,score:int}> Ranked image result cards with authorized gallery context.
 */
function public_search_image_results(
    string $query,
    int $limit,
    ?array $contextGallery = null,
    ?bool $anonymousPreview = null,
    ?string $contentLanguage = null,
): array {
    $listedOnly = public_search_listing_requires_listed();
    $aiSearchReady = public_search_ai_metadata_ready();
    $contentLanguage = public_search_content_language($contentLanguage);
    $localizedSearchReady =
        content_localization_enabled()
        && content_localization_schema_ready('image');
    $tagMediaTypeState = tag_media_type_schema_state();

    $rows = public_search_model_compatibility_image_rows(
        $query,
        $listedOnly,
        $contextGallery,
        $aiSearchReady,
        $localizedSearchReady,
        $contentLanguage,
        $tagMediaTypeState,
        $limit,
    );

    // Re-fetch canonical gallery rows before exposing image metadata. The legacy
    // compatibility query intentionally projects only a bounded gallery subset,
    // which is not sufficient for inherited NSFW/password authorization.
    $authorizedRows = [];
    $galleries = [];
    foreach ($rows as $row) {
        $galleryId = (int) ($row['matched_gallery_id'] ?? 0);
        if ($galleryId <= 0) {
            continue;
        }
        if (!array_key_exists($galleryId, $galleries)) {
            $galleries[$galleryId] = find_gallery($galleryId);
        }
        $gallery = $galleries[$galleryId] ?? null;
        if (
            !is_array($gallery)
            || !public_search_image_visible_to_current_visitor($row, $gallery, $anonymousPreview)
        ) {
            continue;
        }
        $authorizedRows[] = $row;
    }
    $authorizedGalleries = [];
    foreach ($galleries as $galleryId => $gallery) {
        if (
            !is_array($gallery)
            || !public_search_gallery_visible_to_current_visitor($gallery, $anonymousPreview)
        ) {
            continue;
        }
        $authorizedGalleries[(int) $galleryId] = $gallery;
    }
    // A source denied by the later live gallery check cannot authorize a
    // previously admitted photo. Filter before translating photo metadata.
    $rows = content_localize_entities(
        'image',
        array_values(array_filter(
            $authorizedRows,
            static fn(array $row): bool => isset(
                $authorizedGalleries[(int) $row['matched_gallery_id']],
            ),
        )),
        $contentLanguage,
    );

    $localizedGalleries = content_localize_entities(
        'gallery',
        array_values($authorizedGalleries),
        $contentLanguage,
    );
    $galleries = [];
    foreach ($localizedGalleries as $localizedGallery) {
        $galleries[(int) ($localizedGallery['id'] ?? 0)] = $localizedGallery;
    }
    $results = [];
    foreach ($rows as $row) {
        $galleryId = (int) ($row['matched_gallery_id'] ?? 0);
        $gallery = $galleries[$galleryId] ?? public_search_gallery_from_image_row(
            $row,
        );
        $title = trim((string) ($row['title'] ?? ''));
        if ($title === '') {
            $title = (string) (
                $row['filename'] ?? t('search.untitled_photo', 'Untitled photo')
            );
        }
        $details = [];
        $details[] = t('search.in_gallery', 'In {gallery}', [
            'gallery' => (string) ($gallery['title'] ?? ''),
        ]);
        $tagNames = trim((string) ($row['image_tag_names'] ?? ''));
        if ($tagNames !== '') {
            $details[] = t(
                'search.tags_prefix',
                'Tags: {tags}',
                ['tags' => public_search_compact_text($tagNames, 120)],
            );
        }
        $description = public_search_compact_text(
            (string) ($row['description'] ?? ''),
            160,
        );
        if ($description !== '') {
            $details[] = $description;
        }
        $score =
            (int) ($row['exact_name_score'] ?? 0)
            + (int) ($row['name_score'] ?? 0)
            + (int) ($row['tag_score'] ?? 0)
            + (int) ($row['ai_score'] ?? 0);
        $results[] = [
            'key' => 'photo:' . (int) ($row['id'] ?? 0),
            'type' => 'photo',
            'label' => t('search.type_photo', 'Photo'),
            'title' => $title,
            'subtitle' => implode(' · ', array_filter($details)),
            'url' => image_public_url($row, $gallery),
            'score' => $score,
        ];
    }

    return $results;
}

/**
 * Build a gallery-shaped array from a joined image search row.
 *
 * @param array<string,mixed> $row Joined compatibility-search row containing matched_gallery_* columns.
 * @return array{id:int|string,parent_id:int|string|null,title:string,url_slug:string,url_path:string,folder_path:string} Gallery identity, hierarchy, and public URL fields extracted from the joined row.
 */
function public_search_gallery_from_image_row(array $row): array
{
    $gallery = [];
    foreach ($row as $key => $value) {
        if (!str_starts_with((string) $key, 'matched_gallery_')) {
            continue;
        }
        $gallery[substr((string) $key, 16)] = $value;
    }
    $gallery['id'] = $row['matched_gallery_id'] ?? 0;
    $gallery['title'] = $row['matched_gallery_title'] ?? '';
    $gallery['url_slug'] = $row['matched_gallery_url_slug'] ?? '';
    $gallery['url_path'] = $row['matched_gallery_url_path'] ?? '';
    return $gallery;
}

/**
 * Collapse rich text into a short one-line search result detail.
 *
 * @param string $text Rich gallery description or photo detail text.
 * @param int $limit Maximum displayed characters, including an ellipsis.
 * @return string Bounded single-line plain text; empty when no text remains.
 */
function public_search_compact_text(string $text, int $limit): string
{
    $text = gallery_description_plain_text($text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? '';
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, max(1, $limit - 1))) . '…';
    }
    if (strlen($text) <= $limit) {
        return $text;
    }
    return rtrim(substr($text, 0, max(1, $limit - 3))) . '...';
}
