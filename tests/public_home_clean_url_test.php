<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/public_home_clean_url_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Keeps the public site/home link on the clean deployment root whenever URL
 *   rewriting is enabled and usable.
 *
 * Responsibilities:
 *   - Prevent public branding/breadcrumb links from unnecessarily emitting index.php?page=home
 *   - Preserve query-string compatibility when rewrite support is unavailable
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

declare(strict_types=1);

require_once __DIR__ . '/support/php_source.php';

/**
 * Throw when a clean-home URL source contract is not satisfied.
 *
 * @param bool $condition Assertion condition.
 * @param string $label Assertion label.
 * @return void Returns normally when the URL contract holds.
 */
function assert_public_home_clean_url(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$source = (string) file_get_contents(__DIR__ . '/../app/helpers_request.php');
$seoSource = (string) file_get_contents(__DIR__
    . '/../app/services/seo_request_guard.php');
$requestBootstrapSource = (string) file_get_contents(__DIR__
    . '/../app/bootstrap/request.php');
require_once __DIR__ . '/../app/services/seo_request_guard.php';

assert_public_home_clean_url(
    php_source_contains(
        $source,
        "if (\$page === 'home' && \$params === [] && url_rewrite_should_emit_clean_urls())",
    )
        && php_source_contains($source, 'return base_url();'),
    'url_for(home) must prefer the clean deployment root when rewrite support is usable.',
);

assert_public_home_clean_url(
    php_source_contains($seoSource, "if (\$page === 'home' && \$unexpected !== [])")
        && php_source_contains($seoSource, "'action' => 'redirect'")
        && php_source_contains(
            $seoSource,
            "['gallery_page', 'view_as', 'lang', 'preview']",
        )
        && php_source_contains(
            $requestBootstrapSource,
            "header('Location: ' . \$location, true, \$status);",
        ),
    'Unexpected homepage query parameters must permanently redirect while retaining only supported homepage parameters.',
);

$ordinaryUnexpected = \Gallery\Services\seo_request_guard_unexpected_query_parameters('home', [
    'gallery_page' => '2',
    'view_as' => 'anonymous',
    'lang' => 'cs',
]);
assert_public_home_clean_url(
    $ordinaryUnexpected === [],
    'Ordinary supported homepage query parameters must remain accepted.',
);
$unknownOrdinaryParameters = \Gallery\Services\seo_request_guard_unexpected_query_parameters('home', [
    'gallery_page' => '2',
    'unexpected' => 'value',
]);
assert_public_home_clean_url(
    $unknownOrdinaryParameters === ['unexpected'],
    'Ordinary unknown homepage parameters must remain subject to canonical cleanup.',
);
$previewUnexpected = \Gallery\Services\seo_request_guard_unexpected_query_parameters('home', [
    'gallery_page' => '2',
    'view_as' => 'anonymous',
    'lang' => 'cs',
    'preview' => 'visual',
    'unexpected' => 'value',
]);
assert_public_home_clean_url(
    $previewUnexpected === ['unexpected'],
    'Preview context may be retained without making other homepage query keys valid.',
);

assert_public_home_clean_url(
    php_source_contains(
        $seoSource,
        "\$location = rtrim(public_base_url(), '/') . '/';",
    )
        && php_source_contains(
            $seoSource,
            "\$location .= '?' . http_build_query(\$retained);",
        ),
    'Homepage canonical redirects must use the existing canonical base and explicitly control query-string output.',
);

assert_public_home_clean_url(
    php_source_contains($source, "\$params = ['page' => \$page] + \$params;")
        && php_source_contains(
            $source,
            "return base_url('index.php?' . http_build_query(\$params));",
        ),
    'The generic index.php query-string fallback must remain available.',
);

fwrite(STDOUT, "Public home clean URL tests passed.\n");
