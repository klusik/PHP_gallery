<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/gallery_visit_controller_test.php
 * Module Type: Controller Regression
 * Purpose: Verify canonical installation history keys and Admin exclusion.
 * Responsibilities: Exercise the real payload controller and mount resolver
 *   with a bounded synthetic projection, without installation data or sessions.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** @var array{id:int}|null Explicit synthetic authenticated identity. */
    $visitControllerUser = null;
    /**
     * Supply the fixture's actual identity independently of preview flags.
     * @return array{id:int}|null Synthetic Admin or anonymous identity.
     */
    function current_user(): ?array
    {
        return $GLOBALS['visitControllerUser'];
    }

    /**
     * Capture trusted JSON and the external module tag for assertions.
     * @param string $html Prepared escaped footer markup.
     * @return void Retains the markup for payload inspection.
     */
    function append_cms_footer_html(string $html): void
    {
        $GLOBALS['cms_footer_html'][] = $html;
    }

    /**
     * Capture the public message groups for this request.
     * @param string ...$features Public browser translation groups.
     * @return void Record requested groups for the test request.
     */
    function register_public_browser_i18n_features(string ...$features): void
    {
        $GLOBALS['registered_browser_features'] = $features;
    }

    /**
     * Resolve a fixture asset without configuration or a database.
     * @param string $path Relative production browser-module path.
     * @return string Root-relative asset URL used only in captured markup.
     */
    function asset_url(string $path): string
    {
        return '/public/' . $path;
    }

}

namespace Gallery\Services {
    /**
     * Supply an empty successful projection without discovering domain data.
     * @param string $opened Unused current detail identity.
     * @param list<string> $observed Unused listed gallery identities.
     * @return array{nodes:array{},ready:bool} Known empty public evidence.
     */
    function gallery_visit_projection(
        string $opened = '',
        array $observed = [],
    ): array {
        return ['nodes' => [], 'ready' => true];
    }

}

namespace {
    require_once dirname(__DIR__) . '/app/helpers_request.php';
    require_once dirname(__DIR__) . '/app/controllers/public_gallery_cards.php';
    require_once dirname(__DIR__) . '/app/views/layout.php';

    // These are structural deployment variants, not operational size policies.
    foreach (['', '/Galerie', '/other-installation'] as $mount) {
        $expectedMount = DIRECTORY_SEPARATOR === '\\' ? strtolower($mount) : $mount;
        foreach (['/index.php', '/public/index.php'] as $frontController) {
            $_SERVER['SCRIPT_NAME'] = $mount . $frontController;
            $GLOBALS['cms_footer_html'] = [];
            $GLOBALS['registered_browser_features'] = [];
            \Gallery\Controllers\public_gallery_visit_progress();
            $footer = implode('', $GLOBALS['cms_footer_html'] ?? []);
            if (!preg_match('/data-gallery-visit-config>(.*?)<\/script>/s', $footer, $matches)) {
                throw new RuntimeException('Production payload was not emitted.');
            }
            if (!str_starts_with($matches[1], "\n{\n")) {
                throw new RuntimeException('Visit Progress must emit readable JSON.');
            }
            $payload = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
            $expected = 'php-gallery.visit-progress.v1:' . ($expectedMount ?: '/');
            if ($payload['storageKey'] !== $expected) {
                throw new RuntimeException('History key differs across front controllers.');
            }
            if (isset($payload['strings'])) {
                throw new RuntimeException('Public payload retained translation strings.');
            }
            if ($GLOBALS['registered_browser_features'] !== ['visit']
                || !str_contains($footer, 'type="module" src="/public/assets/gallery-modules/gallery-visit-progress.js?v=')) {
                throw new RuntimeException('Visit translations and initialization must use their shared assets.');
            }
        }
    }

    $visitControllerUser = ['id' => 1];
    foreach (['', 'anonymous', 'visual'] as $preview) {
        $_GET['preview'] = $preview;
        $GLOBALS['cms_footer_html'] = [];
        $GLOBALS['registered_browser_features'] = [];
        \Gallery\Controllers\public_gallery_visit_progress();
        if ($GLOBALS['cms_footer_html'] !== [] || $GLOBALS['registered_browser_features'] !== []) {
            throw new RuntimeException('Admin identity received visitor history UI.');
        }
    }
    echo "PASS canonical visitor history mounts and Admin identity exclusion\n";
}
