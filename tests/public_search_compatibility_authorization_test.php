<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/public_search_compatibility_authorization_test.php
 * Module Type: Regression Test
 * Purpose: Verify live source denial in compatibility search responses.
 * Responsibilities:
 *   - Exercise canonical password unlock policy over the photo and gallery checks.
 *   - Verify the IDs admitted to localization and emitted in the response.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Return the anonymous fixture identity.
     * @return null Anonymous fixture identity.
     */
    function current_user(): ?array
    {
        return null;
    }

    /**
     * Return a deterministic result URL.
     * @param array{id:int} $row Synthetic photo row.
     * @param array{id:int} $gallery Owning gallery.
     * @return string Fixture photo URL.
     */
    function image_public_url(array $row, array $gallery): string
    {
        return '/fixture/photo/' . $row['id'];
    }
}

namespace Gallery\Models {
    /**
     * Return no direct gallery matches for the fixture query.
     * @param string $query Normalized search query.
     * @param bool $listedOnly Whether discovery requires a listed source.
     * @param array{folder_path:string}|null $contextGallery Optional branch.
     * @param bool $aiSearchReady Whether AI matches are available.
     * @param bool $localizedGallerySearchReady Whether localized matches are available.
     * @param string $contentLanguage Content language code.
     * @param string $tagMediaTypeState Tag schema state.
     * @param int $limit Maximum rows.
     * @param bool $allowNsfw Whether NSFW matches are allowed.
     * @return list<array{id:int}> Empty gallery result list.
     */
    function public_search_model_compatibility_gallery_rows(
        string $query,
        bool $listedOnly,
        ?array $contextGallery,
        bool $aiSearchReady,
        bool $localizedGallerySearchReady,
        string $contentLanguage,
        string $tagMediaTypeState,
        int $limit,
        bool $allowNsfw = true,
    ): array {
        return [];
    }

    /**
     * Return a public photo with a password-protected source.
     * @param string $query Normalized search query.
     * @param bool $listedOnly Whether discovery requires a listed source.
     * @param array{folder_path:string}|null $contextGallery Optional branch.
     * @param bool $aiSearchReady Whether AI matches are available.
     * @param bool $localizedSearchReady Whether localized matches are available.
     * @param string $contentLanguage Content language code.
     * @param string $tagMediaTypeState Tag schema state.
     * @param int $limit Maximum rows.
     * @return list<array{id:int,gallery_id:int,visibility:string,title:string,matched_gallery_id:int,matched_gallery_title:string}> Synthetic result rows.
     */
    function public_search_model_compatibility_image_rows(
        string $query,
        bool $listedOnly,
        ?array $contextGallery,
        bool $aiSearchReady,
        bool $localizedSearchReady,
        string $contentLanguage,
        string $tagMediaTypeState,
        int $limit,
    ): array {
        $GLOBALS['search_auth_model_language'] = $contentLanguage;
        return [[
            'id' => 51,
            'gallery_id' => 17,
            'visibility' => 'public',
            'title' => 'Synthetic fixture photo',
            'matched_gallery_id' => 17,
            'matched_gallery_title' => 'Synthetic fixture gallery',
        ]];
    }
}

namespace Gallery\Services {
    /**
     * Use the feature setting default in this fixture.
     * @param string $key Application setting key.
     * @param string $fallback Configured default.
     * @return string Default value.
     */
    function app_setting(string $key, string $fallback): string
    {
        return $fallback;
    }

    /**
     * Return fixture time at each canonical unlock check.
     * @return int Unix time in seconds, advancing between checks when requested.
     */
    function time(): int
    {
        $now = $GLOBALS['search_auth_time'];
        if ($GLOBALS['search_auth_advance']) {
            ++$GLOBALS['search_auth_time'];
        }
        return $now;
    }

    /**
     * Return the canonical fixture gallery for its ID.
     * @param int $id Requested gallery ID.
     * @param bool $fresh Whether to refresh the row.
     * @return array{id:int,parent_id:null,visibility:string,access_mode:string,access_listing:string}|null Fixture gallery or absence.
     */
    function find_gallery(int $id, bool $fresh = false): ?array
    {
        $gallery = $GLOBALS['search_auth_gallery'] ?? null;
        return ($gallery['id'] ?? null) === $id ? $gallery : null;
    }

    /**
     * Supply the standalone fixture's lack of a bootstrapped language.
     * @return null Standalone scope without a prepared language.
     */
    function translation_bootstrapped_language(): ?string
    {
        return null;
    }

    /**
     * Return the fixture content language.
     * @return string Language code.
     */
    function translation_active_language(): string
    {
        $GLOBALS['search_auth_active_language_reads'] = ($GLOBALS['search_auth_active_language_reads'] ?? 0) + 1;
        return 'en';
    }

    /**
     * Disable translation storage for the fixture.
     * @return bool Whether translation storage is enabled.
     */
    function content_localization_enabled(): bool
    {
        return false;
    }

    /**
     * Supply the verified tag schema state.
     * @return string Tag media schema state.
     */
    function tag_media_type_schema_state(): string
    {
        return 'available';
    }

    /**
     * Record the rows admitted to localization.
     * @param string $type Entity type.
     * @param list<array{id:int,...}> $rows Rows admitted for enrichment.
     * @param string|null $language Language override.
     * @return list<array{id:int,...}> Unchanged fixture rows.
     */
    function content_localize_entities(string $type, array $rows, ?string $language = null): array
    {
        $GLOBALS['search_auth_localized'][$type] = array_column($rows, 'id');
        $GLOBALS['search_auth_locale'][$type] = $language;
        return $rows;
    }

    /**
     * Return the fallback label for the isolated response.
     * @param string $key Translation key.
     * @param string $fallback Default label.
     * @param array<string,string> $params Label arguments.
     * @return string Fallback label with placeholders resolved.
     */
    function t(string $key, string $fallback, array $params = []): string
    {
        return preg_replace_callback('/\{([^}]+)\}/',
            static fn(array $match): string => $params[$match[1]] ?? $match[0],
            $fallback,
        ) ?? $fallback;
    }
}


namespace {
    use function Gallery\Controllers\cms_public_search;
    use function Gallery\Services\gallery_access_lifetime_seconds;
    use function Gallery\Services\gallery_access_session_key;
    use function Gallery\Services\schema_inspection_set_query_executor_for_tests;

    require_once __DIR__ . '/../app/helpers_request.php';
    require_once __DIR__ . '/../app/services/schema_inspection.php';
    require_once __DIR__ . '/../app/services/gallery_access.php';
    require_once __DIR__ . '/../app/services/gallery_description_layout.php';
    require_once __DIR__ . '/../app/services/public_search.php';
    require_once __DIR__ . '/../app/controllers/public_search.php';

    schema_inspection_set_query_executor_for_tests(static fn(): bool => true);
    $GLOBALS['search_auth_gallery'] = [
        'id' => 17,
        'parent_id' => null,
        'visibility' => 'public',
        'access_mode' => 'password',
        'access_listing' => 'listed',
    ];
    $sessionKey = gallery_access_session_key(17);
    foreach ([
        'current throughout' => [0, false, [51]],
        'already expired' => [1, false, []],
        'expires between checks' => [0, true, []],
    ] as $case => [$secondsPastLifetime, $advanceClock, $expectedIds]) {
        $now = time();
        $GLOBALS['search_auth_time'] = $now + $secondsPastLifetime;
        $GLOBALS['search_auth_advance'] = $advanceClock;
        $GLOBALS['search_auth_localized'] = [];
        $_SESSION[$sessionKey] = $now - gallery_access_lifetime_seconds();
        $_GET = ['q' => 'fixture'];

        ob_start();
        cms_public_search();
        $response = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        $expectedKeys = array_map(static fn(int $id): string => 'photo:' . $id, $expectedIds);
        if (($response['ok'] ?? false) !== true
            || array_keys($response) !== ['ok', 'query', 'results']
            || array_column($response['results'], 'key') !== $expectedKeys
            || ($GLOBALS['search_auth_localized']['image'] ?? []) !== $expectedIds
            || isset($_SESSION[$sessionKey]) !== ($expectedIds !== [])
        ) {
            throw new \RuntimeException('Compatibility search source authorization failed: ' . $case);
        }
    }

    $GLOBALS['search_auth_advance'] = false;
    $_SESSION[$sessionKey] = $GLOBALS['search_auth_time'];
    $activeLanguageReads = $GLOBALS['search_auth_active_language_reads'];
    foreach (['en', 'cs', 'de', 'sv'] as $language) {
        $cards = \Gallery\Services\public_search_results(
            'fixture',
            anonymousPreview: false,
            contentLanguage: $language,
        );
        if ($GLOBALS['search_auth_model_language'] !== $language
            || $GLOBALS['search_auth_locale'] !== ['image' => $language, 'gallery' => $language]
            || array_column($cards, 'label') !== ['Photo']
            || $GLOBALS['search_auth_active_language_reads'] !== $activeLanguageReads
        ) {
            throw new \RuntimeException('Explicit content language must reach matching and hydration independently of the UI.');
        }
    }

    echo "Compatibility search authorization checks passed.\n";
}
