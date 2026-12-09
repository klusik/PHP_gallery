<?php

/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Verify public tag-page Theme overrides.
 * Responsibilities:
 *   - Check prepared Theme values and fallback behavior for tag presentation.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/tag_page_theme_model_test.php
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */
/**
 * Focused regression checks for public tag-page Theme overrides.
 */

declare(strict_types=1);

namespace Gallery\Services {
    $GLOBALS['tag_page_theme_test_settings'] = [];

    /**
     * Return a fixture setting without requiring a database.
     *
     * @param string $key Setting identifier to read.
     * @param ?string $default Value used when the setting is absent.
     * @return ?string Stored setting value, or the supplied fallback.
     */
    function app_setting(string $key, ?string $default = null): ?string
    {
        return array_key_exists($key, $GLOBALS['tag_page_theme_test_settings'])
            ? (string) $GLOBALS['tag_page_theme_test_settings'][$key]
            : $default;
    }

    /**
     * Minimal translation fallback for layout labels loaded by the service.
     *
     * @param string $key Translation key ignored by this fixture.
     * @param string $fallback Display text returned to the layout service.
     * @param array<array-key,mixed> $replace Ignored replacement values.
     * @return string The supplied fallback label unchanged.
     */
    function t(string $key, string $fallback = '', array $replace = []): string
    {
        unset($key, $replace);
        return $fallback;
    }
}

namespace {
    require_once __DIR__ . '/support/php_source.php';
    use function Gallery\Services\tag_page_gallery_description_layout;
    use function Gallery\Services\tag_page_gallery_grid_settings;

    require_once __DIR__ . '/../app/services/pagination.php';
    require_once __DIR__ . '/../app/services/gallery_description_layout.php';
    require_once __DIR__ . '/../app/services/seo_request_guard.php';

    /**
     * Fail the script when two focused values differ.
     *
     * @param bool|int|float|string|null $expected Expected scalar setting or presentation value.
     * @param bool|int|float|string|null $actual Actual scalar setting or presentation value.
     * @param string $message Failure diagnostic.
     * @return void Write the mismatch to STDERR and exit with failure when values differ.
     */
    function assert_tag_page_same(
        mixed $expected,
        mixed $actual,
        string $message,
    ): void {
        if ($expected !== $actual) {
            fwrite(
                STDERR,
                $message
                    . ': expected '
                    . var_export($expected, true)
                    . ', got '
                    . var_export($actual, true)
                    . PHP_EOL,
            );
            exit(1);
        }
    }

    $GLOBALS['tag_page_theme_test_settings'] = [
        'pagination_enabled' => '1',
        'pagination_columns' => '3',
        'pagination_rows' => '4',
        'theme_gallery_description_layout' => 'vertical',
    ];
    $inheritedGrid = tag_page_gallery_grid_settings();
    assert_tag_page_same(
        3,
        $inheritedGrid['columns'],
        'Unsaved tag grid inherits global columns',
    );
    assert_tag_page_same(
        4,
        $inheritedGrid['rows'],
        'Unsaved tag grid inherits global rows',
    );
    assert_tag_page_same(
        'vertical',
        tag_page_gallery_description_layout(),
        'Unsaved tag cards inherit global design',
    );

    $GLOBALS['tag_page_theme_test_settings']['tag_page_gallery_grid_columns'] = '5';
    $GLOBALS['tag_page_theme_test_settings']['tag_page_gallery_grid_rows'] = '2';
    $GLOBALS['tag_page_theme_test_settings']['tag_page_gallery_description_layout'] = 'horizontal';
    $overriddenGrid = tag_page_gallery_grid_settings();
    assert_tag_page_same(
        5,
        $overriddenGrid['columns'],
        'Tag grid overrides global columns',
    );
    assert_tag_page_same(
        2,
        $overriddenGrid['rows'],
        'Tag grid overrides global rows',
    );
    assert_tag_page_same(
        10,
        $overriddenGrid['items_per_page'],
        'Tag grid derives page capacity',
    );
    assert_tag_page_same(
        'horizontal',
        tag_page_gallery_description_layout(),
        'Tag cards override global design',
    );

    $publicTagsSource = (string) file_get_contents(__DIR__
        . '/../app/controllers/public_tags.php');
    assert_tag_page_same(
        true,
        php_source_contains(
            $publicTagsSource,
            'pagination_grid_columns_class($tagGridSettings)',
        ),
        'Tag page applies its grid class',
    );
    assert_tag_page_same(
        true,
        php_source_contains(
            $publicTagsSource,
            "['description_layout' => \$tagCardLayout]",
        ),
        'Tag page applies its card design',
    );
    assert_tag_page_same(
        true,
        php_source_contains($publicTagsSource, "'tag_gallery_page='"),
        'Tag pagination links emit the page key accepted by the request guard',
    );
    assert_tag_page_same(
        true,
        php_source_contains(
            $publicTagsSource,
            "(int) \$tagPagination['current_page'] > 1",
        ),
        'Tag canonical URLs distinguish page two while page one stays clean',
    );

    $generatedTagPagination = \Gallery\Services\pagination_model(
        24,
        1,
        3,
        4,
        'tag_gallery_page',
        null,
        static fn(int $pageNumber): string => '/tags/aviation?tag_gallery_page='
            . $pageNumber,
    );
    $generatedNextUrl = (string) $generatedTagPagination['next_url'];
    $generatedNextParts = parse_url($generatedNextUrl);
    $generatedNextQuery = [];
    parse_str(
        (string) ($generatedNextParts['query'] ?? ''),
        $generatedNextQuery,
    );
    assert_tag_page_same(
        [],
        \Gallery\Services\seo_request_guard_unexpected_query_parameters(
            'tag',
            $generatedNextQuery,
            (string) ($generatedNextParts['query'] ?? ''),
        ),
        'Anonymous generated tag next-page URL matches the guard schema',
    );

    echo "Tag page Theme model tests passed.\n";
}
