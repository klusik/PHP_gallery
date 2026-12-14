<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_component_catalog_access_test.php
 * Module Type: Regression Test
 * Purpose: Verify the component catalog route is admin-gated and GET-only.
 * Responsibilities: Exercise the production Theme controller with isolated authorization and render boundaries.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Enforce fixture identity exactly as the production authorization boundary requires.
     * @return void Returns for an administrator and throws for an anonymous request.
     */
    function require_admin(): void
    {
        $GLOBALS['catalog_admin_checks']++;
        if (!$GLOBALS['catalog_is_admin'])
            throw new \RuntimeException('unauthorized');
    }

    /** Return the method under test without application bootstrap.
     * @return string Exact simulated request method.
     */
    function request_method(): string
    {
        return $GLOBALS['catalog_method'];
    }
}

namespace Gallery\Services {
    /** Avoid unrelated Theme feature lookup in the catalog-only controller fixture.
     * @param string $capability Capability key.
     * @return bool No feature controls are rendered on the catalog route.
     */
    function feature_capability_effective_enabled(string $capability): bool
    {
        throw new \RuntimeException('catalog route must not query feature capabilities');
    }
}

namespace Gallery\Views {
    /** Record the production catalog render boundary without invoking unrelated layout state.
     * @param string $palette Prepared preview palette.
     * @return void Increments the number of catalog renders.
     */
    function view_render_admin_component_catalog(string $palette): void
    {
        $GLOBALS['catalog_renders']++;
        $GLOBALS['catalog_palette'] = $palette;
    }
}

namespace {
    $GLOBALS['catalog_is_admin'] = false;
    $GLOBALS['catalog_method'] = 'GET';
    $GLOBALS['catalog_admin_checks'] = 0;
    $GLOBALS['catalog_renders'] = 0;
    require_once dirname(__DIR__) . '/app/controllers/admin_theme.php';

    /** Assert a focused route invariant.
     * @param bool $condition Expected invariant.
     * @param string $message Failure context.
     * @return void Throws on regression.
     */
    function catalog_check(bool $condition, string $message): void
    {
        if (!$condition)
            throw new \RuntimeException($message);
    }

    $_GET = ['components' => '1'];
    $_POST = [];
    try {
        \Gallery\Controllers\cms_admin_theme();
        throw new \RuntimeException('anonymous catalog request was not denied');
    } catch (\RuntimeException $error) {
        catalog_check($error->getMessage() === 'unauthorized', 'anonymous catalog GET is denied by the admin boundary');
    }
    catalog_check($GLOBALS['catalog_renders'] === 0, 'anonymous request never reaches catalog rendering');

    $GLOBALS['catalog_is_admin'] = true;
    $_GET['palette'] = 'dark';
    \Gallery\Controllers\cms_admin_theme();
    catalog_check($GLOBALS['catalog_renders'] === 1, 'authorized GET renders the catalog');
    catalog_check($GLOBALS['catalog_palette'] === 'dark', 'authorized GET previews a known palette');

    $_GET['palette'] = 'other';
    \Gallery\Controllers\cms_admin_theme();
    catalog_check($GLOBALS['catalog_palette'] === 'active', 'unknown palette falls back to the active Theme');

    foreach (['POST', 'HEAD'] as $method) {
        $GLOBALS['catalog_method'] = $method;
        http_response_code(200);
        ob_start();
        \Gallery\Controllers\cms_admin_theme();
        $body = ob_get_clean();
        catalog_check(http_response_code() === 405, $method . ' is rejected with HTTP 405');
        catalog_check($GLOBALS['catalog_renders'] === 2, $method . ' does not render or mutate the catalog');
        catalog_check($body === '', 'method rejection emits no catalog content');
    }

    echo "PASS protected catalog GET-only route and palette selection\n";
}
