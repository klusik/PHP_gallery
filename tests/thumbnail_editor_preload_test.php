<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/thumbnail_editor_preload_test.php
 * Module Type: Regression Test
 * Purpose: Prove exact existing-thumbnail preload never falls back to larger resources or generation.
 * Responsibilities: Exercise the real read-only resolver and preserve ordinary preview fallback.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);
namespace Gallery\Core {
    /**
     * Return the isolated request identity.
     * @return array{id:int,role:string}|null Signed-in administrator or anonymous visitor.
     */
    function current_user(): ?array
    {
        return $GLOBALS['preload_user'] ?? null;
    }

    /**
     * Return the request method at the isolated HTTP boundary.
     * @return string GET for derivative reads.
     */
    function request_method(): string
    {
        return 'GET';
    }
}

namespace Gallery\Services {
    /** Admit the synthetic source identity.
     * @param array{id:int} $image Fixture image.
     * @return bool True for the owned source.
     */
    function thumbnail_legacy_identity_owned(array $image): bool
    {
        return true;
    }

    /** Return supported fixture derivative sizes.
     * @return list<int> Small table and large preview sizes.
     */
    function thumbnail_sizes(): array
    {
        return [300, 900];
    }

    /** Return supported fixture derivative formats.
     * @return list<string> Supported formats.
     */
    function thumbnail_policy_requested_formats(): array
    {
        return ['jpg', 'webp'];
    }

    /** Resolve a test-owned derivative and record exact candidate probes.
     * @param array{id:int} $image Fixture identity.
     * @param array{folder_path:string} $gallery Fixture ownership.
     * @param int $size Requested derivative size in pixels.
     * @param string $format Requested derivative format.
     * @return string Confined fixture path.
     */
    function thumbnail_abs_path(
        array $image,
        array $gallery,
        int $size,
        string $format,
    ): string {
        $GLOBALS['preload_probes'][] = [$size, $format];
        return $GLOBALS['preload_fixture'] . '/' . $size . '.' . $format;
    }
}

namespace Gallery\Services {
    /** Select ordinary visual-preview request semantics in the fixture.
     * @param array<string,string> $query Synthetic request parameters.
     * @return bool Whether the isolated request uses the preview policy.
     */
    function public_visual_preview_is_active(array $query): bool
    {
        return ($query['fixture_preview'] ?? '') === '1';
    }
}

namespace Gallery\Services {
    /**
     * Record a write-path entry without requiring a live metadata database.
     * @param array{id:int} $image Fixture image.
     * @param int $size Requested derivative size in pixels.
     * @param string $format Requested derivative format.
     * @return void Increments the fixture write counter.
     */
    function thumbnail_metadata_delete_variant(array $image, int $size, string $format): void
    {
        $GLOBALS['preload_writes']++;
        throw new \LogicException('A read-only request entered the derivative write path.');
    }
}

namespace {
    require_once dirname(__DIR__) . '/app/services/thumbnail_generation.php';
    require_once dirname(__DIR__) . '/app/controllers/public_media.php';
    if (($argv[1] ?? null) === '--shared-contracts') {
        require_once __DIR__ . '/support/audit_route_probe_fixture.php';
        $definitions = require dirname(__DIR__) . '/scripts/audit_route_probe_registry.php';
        $checks = [];
        $uri = null;
        $_GET = [];
        $started = microtime(true);
        try {
            $uri = \GalleryWorkflow\audit_route_probe_thumbnail_preparation($definitions['thumb'], 1);
            $expected = '/index.php?page=thumb&id=1&size=300&format=webp';
            if ($uri !== $expected) {
                throw new \RuntimeException('Expected ' . $expected . ', got ' . $uri . '.');
            }
            $GLOBALS['preload_user'] = ['id' => 1, 'role' => 'admin'];
            if (!\Gallery\Controllers\cms_public_media_can_repair()) {
                throw new \RuntimeException('Expected an authenticated GET to permit fixture preparation.');
            }
            $checks[] = ['id' => 'thumb-probe-preparation', 'status' => 'PASS',
                'duration_seconds' => microtime(true) - $started];
        } catch (\Throwable $exception) {
            $checks[] = ['id' => 'thumb-probe-preparation', 'status' => 'FAIL', 'phase' => 'fixture-setup',
                'expected' => 'authenticated preparation of the same anonymous probe variant',
                'actual' => $uri ?? ($definitions['thumb']['request_uri'] ?? 'missing probe definition'),
                'reason' => $exception->getMessage(), 'duration_seconds' => microtime(true) - $started];
        } finally {
            unset($GLOBALS['preload_user']);
        }

        $fixture = sys_get_temp_dir() . '/gallery-thumb-preflight-' . bin2hex(random_bytes(8));
        if (!mkdir($fixture, 0700)) {
            $checks[] = ['id' => 'anonymous-missing-derivative', 'status' => 'FAIL', 'phase' => 'fixture-setup',
                'environment_problem' => true, 'reason' => 'Cannot create an isolated derivative directory.'];
        } else {
            $GLOBALS['preload_fixture'] = $fixture;
            $GLOBALS['preload_probes'] = [];
            $GLOBALS['preload_writes'] = 0;
            $_GET = [];
            $started = microtime(true);
            $result = null;
            $error = null;
            try {
                $result = \Gallery\Controllers\cms_resolve_thumbnail_response_file(
                    ['id' => 1], ['folder_path' => 'fixture'], 300, 'webp',
                );
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
            } finally {
                $derivativeExists = is_file($fixture . '/300.webp');
                if ($derivativeExists) {
                    unlink($fixture . '/300.webp');
                }
                rmdir($fixture);
            }
            $passed = $error === null && $result === null && !$derivativeExists
                && $GLOBALS['preload_probes'] === [[300, 'webp']] && $GLOBALS['preload_writes'] === 0;
            $checks[] = [
                'id' => 'anonymous-missing-derivative',
                'status' => $passed ? 'PASS' : 'FAIL',
                'phase' => 'application-contract',
                'assertion_location' => 'cms_resolve_thumbnail_response_file',
                'expected' => 'missing derivative returns null with zero write-path entries',
                'actual' => 'result=' . get_debug_type($result)
                    . ', lookup=' . json_encode($GLOBALS['preload_probes'], JSON_THROW_ON_ERROR)
                    . ', derivative created=' . ($derivativeExists ? 'yes' : 'no')
                    . ', write-path entries=' . $GLOBALS['preload_writes'],
                'reason' => $error,
                'application_regression_confirmed' => !$passed && $GLOBALS['preload_writes'] > 0,
                'duration_seconds' => microtime(true) - $started,
            ];
        }
        echo json_encode(['tests' => $checks], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(in_array('FAIL', array_column($checks, 'status'), true) ? 1 : 0);
    }
    if (
        !function_exists('imagecreatetruecolor')
        || !function_exists('imagejpeg')
    ) {
        echo
            "SKIP: GD JPEG encoding is unavailable for exact derivative fixtures.\n";
        exit(0);
    }
    $base = dirname(__DIR__) . '/cache';
    if (!is_dir($base)) {
        mkdir($base, 0777, true);
    }
    $fixture = $base . '/editor-preload-' . bin2hex(random_bytes(8));
    mkdir($fixture);
    $GLOBALS['preload_fixture'] = $fixture;
    $GLOBALS['preload_probes'] = [];
    $image = ['id' => 1];
    $gallery = ['folder_path' => 'fixture'];
    /** Require one exact-resource postcondition.
     * @param bool $condition Observed behavior.
     * @param string $message Failure diagnosis.
     * @return void Throw for an unsafe resource decision.
     */
    function editor_thumbnail_assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    try {
        file_put_contents($fixture . '/900.jpg', 'synthetic larger derivative');
        file_put_contents($fixture . '/300.webp', 'synthetic alternate format');
        $_GET = ['existing_only' => '1'];
        $result = \Gallery\Controllers\cms_resolve_thumbnail_response_file(
            $image,
            $gallery,
            300,
            'jpg',
        );
        editor_thumbnail_assert(
            $result === null && $GLOBALS['preload_probes'] === [[300, 'jpg']],
            'Strict preload cannot inspect or select larger/alternate resources.',
        );
        $tiny = imagecreatetruecolor(1, 1);
        imagejpeg($tiny, $fixture . '/300.jpg');
        imagedestroy($tiny);
        $GLOBALS['preload_probes'] = [];
        $result = \Gallery\Controllers\cms_resolve_thumbnail_response_file(
            $image,
            $gallery,
            300,
            'jpg',
        );
        editor_thumbnail_assert(
            $result !== null
                && $result['path'] === $fixture . '/300.jpg'
                && $GLOBALS['preload_probes'] === [[300, 'jpg']],
            'Strict preload returns only the requested existing derivative.',
        );
        unlink($fixture . '/300.jpg');
        unlink($fixture . '/300.webp');
        $_GET = ['fixture_preview' => '1'];
        $result = \Gallery\Controllers\cms_resolve_thumbnail_response_file(
            $image,
            $gallery,
            300,
            'jpg',
        );
        editor_thumbnail_assert(
            $result !== null && $result['path'] === $fixture . '/900.jpg',
            'Ordinary visual-preview nearest-existing fallback remains compatible.',
        );
        $source = file_get_contents(
            dirname(__DIR__) . '/app/services/thumbnail_sources.php',
        );
        $start = strpos($source, 'function thumbnail_editor_preload_url');
        $urlOwner = substr(
            $source,
            $start,
            strpos($source, 'function thumbnail_editor_preview_url', $start)
                - $start,
        );
        editor_thumbnail_assert(
            str_contains($urlOwner, "'size' => 300")
                && str_contains($urlOwner, "'existing_only' => 1")
                && !str_contains($urlOwner, 'image_public_media_url')
                && !str_contains($urlOwner, 'thumbnail_url('),
            'Preload URL never enters original-media fallback or filesystem enumeration.',
        );
    } finally {
        foreach (['300.jpg', '300.webp', '900.jpg'] as $file) {
            if (is_file($fixture . '/' . $file)) {
                unlink($fixture . '/' . $file);
            }
        }
        rmdir($fixture);
    }
    echo
        "PASS: exact read-only thumbnail preload and ordinary preview compatibility.\n";
}
