<?php

/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Protect gallery download HTTP authorization and response flow.
 * Responsibilities:
 *   - Exercise controllers with isolated dependencies and deterministic request inputs.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/gallery_download_controller_test.php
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

namespace Gallery\Services {
    /**
     * Represent a controlled manifest failure returned through the HTTP fixture.
     *
     * The message is intentionally safe so response assertions can inspect it.
     */
    final class GalleryDownloadManifestException extends \RuntimeException
    {
        /** Return the stable fixture reason expected by the production controller.
         *
         * @return string Stable manifest failure category.
         */
        public function reason(): string
        {
            return 'manifest_failed';
        }
    }

    /** Minimal capability-validation exception used by the controller fixture. */
    final class DownloadCapabilityException extends \RuntimeException {}

    /** Fixture legacy-fallback health refusal with the production reason contract. */
    final class LegacyDownloadBuildUnavailableException extends
        \RuntimeException
    {
        /** Return the stable fixture reason.
         *
         * @return string Stable legacy-build refusal category.
         */
        public function reason(): string
        {
            return 'legacy_cache_unavailable';
        }
    }

    /**
     * Identify ordinary gallery resources with the production token gallery.
     * Type: string. Units: resource discriminator. Scope: controller fixture.
     * Consumers: downloads controller capability issuance and validation.
     * Rationale: retain resource separation without loading token persistence.
     */
    const DOWNLOAD_CAPABILITY_RESOURCE_GALLERY = 'gallery';

    /**
     * Identify Smart Gallery resources with the production smart_gallery token.
     * Type: string. Units: resource discriminator. Scope: controller fixture.
     * Consumers: downloads controller capability issuance and validation.
     * Rationale: exercise Smart Gallery authorization independently offline.
     */
    const DOWNLOAD_CAPABILITY_RESOURCE_SMART_GALLERY = 'smart_gallery';

    /**
     * Identify progressive download capabilities with the progressive token.
     * Type: string. Units: scope discriminator. Scope: controller fixture.
     * Consumers: progressive manifest and download controller branches.
     * Rationale: preserve scope checks while transport remains a test double.
     */
    const DOWNLOAD_CAPABILITY_SCOPE_PROGRESSIVE = 'progressive';

    /**
     * Identify legacy archive capabilities with the production legacy token.
     * Type: string. Units: scope discriminator. Scope: controller fixture.
     * Consumers: legacy ZIP controller branch and capability validation.
     * Rationale: test archive fallback separately from progressive downloads.
     */
    const DOWNLOAD_CAPABILITY_SCOPE_LEGACY = 'legacy';

    /** Test double for find_gallery().
     *
     * @param int $id Gallery identifier used to index the fixture rows.
     * @return array<string,mixed>|null Fixture gallery row, or null when absent.
     */
    function find_gallery(int $id): ?array
    {
        return $GLOBALS['gallery_download_controller_galleries'][$id] ?? null;
    }

    /** Test double for visitor_can_access_gallery().
     *
     * @param array<string,mixed> $gallery Fixture gallery row with optional allowed flag.
     * @return bool Whether the fixture row is marked as accessible.
     */
    function visitor_can_access_gallery(array $gallery): bool
    {
        return !empty($gallery['allowed']);
    }

    /**
     * Test double for gallery_download_manifest().
     *
     * @param array<string,mixed> $gallery Gallery row supplied to the manifest owner.
     * @return array{ok:bool,filename:string,files:list<array{name:string,size:int,url:string}>,total_files:int,total_bytes:int} Deterministic fixture manifest or a controlled failure.
     */
    function gallery_download_manifest(array $gallery): array
    {
        $GLOBALS['gallery_download_controller_manifest_calls']++;
        if (!empty($GLOBALS['gallery_download_controller_manifest_error'])) {
            throw new GalleryDownloadManifestException(
                'manifest failed safely',
            );
        }
        return $GLOBALS['gallery_download_controller_manifest'];
    }

    /**
     * Test double for gallery_download_legacy_manifest_is_safe().
     *
     * @param array{total_files?:int,total_bytes?:int} $manifest Manifest size counters.
     * @return bool Whether the fixture manifest stays within the legacy bounds.
     */
    function gallery_download_legacy_manifest_is_safe(array $manifest): bool
    {
        return (
            (int) ($manifest['total_files'] ?? 0) <= 1000
                && (int) ($manifest['total_bytes'] ?? 0) <= 268435456
        );
    }

    /**
     * Test double for gallery_download_authorized_source().
     *
     * @param int $galleryId Authorized gallery identifier.
     * @param int $imageId Requested image identifier.
     * @return ?array{path:string,filename:string,size:int,version:string} Authorized fixture source or null when unavailable.
     */
    function gallery_download_authorized_source(
        int $galleryId,
        int $imageId,
    ): ?array {
        return (
            $GLOBALS['gallery_download_controller_sources'][$galleryId
                . ':'
                . $imageId] ?? null
        );
    }

    /**
     * Test double for the legacy-only cache capability gate.
     *
     * @return void Throw the fixture unavailable exception when legacy building is disabled.
     */
    function legacy_download_artifact_require_build_capability(): void
    {
        if (empty($GLOBALS['gallery_download_controller_legacy_available'])) {
            throw new LegacyDownloadBuildUnavailableException(
                'legacy unavailable safely',
            );
        }
    }

    /** Test double for build_legacy_gallery_zip().
     *
     * @param int $galleryId Gallery whose requested archive is being built.
     * @param array<string,mixed> $manifest Prepared manifest supplied by the controller.
     * @return string Fixed unused archive path returned by this stub.
     */
    function build_legacy_gallery_zip(int $galleryId, array $manifest): string
    {
        $GLOBALS['gallery_download_controller_build_calls']++;
        return '/tmp/unused.zip';
    }

    /**
     * Test double for legacy_download_artifact_stream_descriptor().
     *
     * @param string $filePath Archive path selected for streaming.
     * @param string $downloadName Client-facing download name.
     * @return array{status:int,path:string,filename:string,mime:string,length:int,cache_control:string,retry_after:int,message:string,lease_handle:null} Deterministic private ZIP stream descriptor.
     */
    function legacy_download_artifact_stream_descriptor(
        string $filePath,
        string $downloadName,
    ): array {
        $GLOBALS['gallery_download_controller_send_calls']++;
        return [
            'status' => 200,
            'path' => $filePath,
            'filename' => $downloadName,
            'mime' => 'application/zip',
            'length' => 1,
            'cache_control' => 'private, no-store',
            'retry_after' => 0,
            'message' => '',
            'lease_handle' => null,
        ];
    }

    /** Test double for legacy_download_artifact_stream_release().
     *
     * @param resource|null $leaseHandle Production passes a cache stream lease
     *     resource or null; this fixture's descriptor always supplies null.
     * @return void No lease is acquired at this fixture boundary, so release is inert.
     */
    function legacy_download_artifact_stream_release(mixed $leaseHandle): void {}

    /** Test double for t().
     *
     * @param string $key Translation key requested by the controller.
     * @param string $fallback English fixture fallback text.
     * @param array<string,scalar|null> $replace Optional placeholder substitutions.
     * @return string The supplied fallback text.
     */
    function t(string $key, string $fallback, array $replace = []): string
    {
        return $fallback;
    }

    /**
     * Test double for admin_log_event().
     *
     * @param string $level Event severity.
     * @param string $event Stable event identifier.
     * @param string $message Safe event summary.
     * @param array<string,scalar|null|array<string,scalar|null>> $context Bounded structured event context.
     * @param array<string,scalar|null> $options Event logging options.
     * @return void Discard logging in this controller-only fixture.
     */
    function admin_log_event(
        string $level,
        string $event,
        string $message,
        array $context = [],
        array $options = [],
    ): void {}

    /**
     * Accept the fixture capability while exercising the production transport and scope checks.
     *
     * @param string $token Presented fixture capability token.
     * @param string $resourceType Capability resource type.
     * @param int $resourceId Capability resource identifier.
     * @param string $scope Required capability scope.
     * @return array{} Empty validated capability metadata for this fixture.
     */
    function download_capability_validate(
        string $token,
        string $resourceType,
        int $resourceId,
        string $scope,
    ): array {
        if ($token !== 'valid-capability') {
            throw new DownloadCapabilityException('invalid fixture capability');
        }
        return [];
    }

    /**
     * Issue a deterministic fixture capability for confirmation rendering paths.
     *
     * @param string $resourceType Capability resource type.
     * @param int $resourceId Capability resource identifier.
     * @param string $scope Capability scope.
     * @param ?int $issuedAt Optional issue time in Unix seconds.
     * @return string Stable fixture token accepted by the validation double.
     */
    function download_capability_issue(
        string $resourceType,
        int $resourceId,
        string $scope,
        ?int $issuedAt = null,
    ): string {
        return 'valid-capability';
    }

    /**
     * Keep manifest profiling outside this controller-only fixture.
     *
     * @param string $resourceType Profiled resource type.
     * @param int $resourceId Profiled resource identifier.
     * @return void Ignore profiling in this controller-focused fixture.
     */
    function download_manifest_profile_begin(
        string $resourceType,
        int $resourceId,
    ): void {}

    /** Keep manifest profiling outside this controller-only fixture.
     *
     * @return void No profile is active in this controller-only fixture.
     */
    function download_manifest_profile_finish(): void {}

    /** Keep manifest profiling outside this controller-only fixture.
     *
     * @return array<string,string> No additional response headers are supplied.
     */
    function download_manifest_profile_response_headers(): array
    {
        return [];
    }

    /**
     * Keep manifest-cache invalidation observable only in dedicated cache tests.
     *
     * @param string $resourceType Cached resource type.
     * @param int $resourceId Cached resource identifier.
     * @param string $revision Cached manifest revision.
     * @param int $imageId Source image identifier.
     * @param string $version Observed source version.
     * @param int $expectedSize Manifested source size in bytes.
     * @param int $actualSize Current source size in bytes.
     * @return bool False because this controller fixture does not invalidate cache entries.
     */
    function download_manifest_cache_invalidate_source_mismatch(
        string $resourceType,
        int $resourceId,
        string $revision,
        int $imageId,
        string $version,
        int $expectedSize,
        int $actualSize,
    ): bool {
        return false;
    }

    /** Return a stable generic archive diagnostic for this isolated controller fixture.
     *
     * @param \Throwable $exception Failure observed by the controller; its message is ignored.
     * @return string Constant safe diagnostic category.
     */
    function gallery_zip_failure_reason(\Throwable $exception): string
    {
        return 'test';
    }

    /** Return a deterministic request identifier for bounded failure diagnostics.
     *
     * @return string Stable fixture request identifier.
     */
    function telemetry_request_id(): string
    {
        return 'download-controller-test';
    }

    /** Return a deterministic client address for bounded failure diagnostics.
     *
     * @return string Loopback address used in fixture diagnostics.
     */
    function request_client_ip(): string
    {
        return '127.0.0.1';
    }

    /** Return a deterministic privacy-safe fingerprint for bounded failure diagnostics.
     *
     * @param string $purpose Fingerprint purpose label supplied by the caller.
     * @param string $value Sensitive value intentionally ignored by the stub.
     * @return string Fixed non-sensitive fixture fingerprint.
     */
    function viewer_security_fingerprint(string $purpose, string $value): string
    {
        return 'fixture-fingerprint';
    }

    /** Test double for build_all_zip().
     *
     * @return string Fixed unused archive path returned by this stub.
     */
    function build_all_zip(): string
    {
        return '/tmp/unused.zip';
    }

    /** Test double for build_smart_gallery_zip().
     *
     * @param array<string,mixed> $gallery Prepared Smart Gallery row.
     * @return string Fixed unused archive path returned by this stub.
     */
    function build_smart_gallery_zip(array $gallery): string
    {
        return '/tmp/unused.zip';
    }

    /** Test double for build_selected_images_zip().
     *
     * @param int $galleryId Gallery owning the requested images.
     * @param list<int> $ids Ordered requested image identifiers.
     * @return string Fixed unused archive path returned by this stub.
     */
    function build_selected_images_zip(int $galleryId, array $ids): string
    {
        return '/tmp/unused.zip';
    }

    /** Test double for smart_gallery_effective_presentation().
     *
     * @param array<string,mixed> $gallery Smart Gallery row to prepare.
     * @return array<string,mixed> Empty prepared values for this isolated route fixture.
     */
    function smart_gallery_effective_presentation(array $gallery): array
    {
        return [];
    }

    /** Test double for smart_gallery_find_public_by_id().
     *
     * @param int $id Smart Gallery identifier requested by the controller.
     * @return null No Smart Gallery is exposed by this fixture.
     */
    function smart_gallery_find_public_by_id(int $id): ?array
    {
        return null;
    }

    /** Test double for smart_gallery_zip_failure_reason().
     *
     * @param \Throwable $exception Failure observed by the controller; its message is ignored.
     * @return string Constant safe diagnostic category.
     */
    function smart_gallery_zip_failure_reason(\Throwable $exception): string
    {
        return 'test';
    }
}

namespace Gallery\Core {
    /** Return the fixture request method used by the production download controller.
     *
     * @return string Uppercase request method, defaulting to GET when unset.
     */
    function request_method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /** Return centralized runtime limits without duplicating production numeric policy.
     *
     * @param string $key Runtime limit key requested by the controller.
     * @return int|float Configured numeric limit; unknown keys throw.
     */
    function cms_runtime_limit(string $key): int|float
    {
        static $limits = null;
        if ($limits === null) {
            $defaults = require
                dirname(__DIR__) . '/app/configuration_defaults.php';
            $limits = is_array($defaults['runtime_limits'] ?? null)
                ? $defaults['runtime_limits']
                : [];
        }
        if (!array_key_exists($key, $limits) || !is_numeric($limits[$key])) {
            throw new \InvalidArgumentException('Unknown runtime limit in download controller fixture: '
                . $key);
        }
        return $limits[$key] + 0;
    }

    /** Test double for slugify().
     *
     * @param string $value Title supplied for slug generation.
     * @return string Fixed slug used by controller route assertions.
     */
    function slugify(string $value): string
    {
        return 'gallery';
    }

    /** Test double for require_admin().
     *
     * @return void This route fixture does not model administrator sessions.
     */
    function require_admin(): void {}

    /** Test double for verify_csrf().
     *
     * @return void This route fixture does not model CSRF tokens.
     */
    function verify_csrf(): void {}
}

namespace Gallery\Controllers {
    /** Test double for cms_not_found().
     *
     * @return void Set the response to 404 and emit the fixture body.
     */
    function cms_not_found(): void
    {
        http_response_code(404);
        echo 'not found';
    }

    /** Test double for picture_manager_image_ids_from_post().
     *
     * @return list<int> No selected image identifiers are supplied.
     */
    function picture_manager_image_ids_from_post(): array
    {
        return [];
    }

    /** Test double for picture_manager_require_logged_in_user().
     *
     * @return void This fixture does not model logged-in user state.
     */
    function picture_manager_require_logged_in_user(): void {}

    /** Test double for picture_manager_source_gallery_from_post().
     *
     * @return array<string,mixed> Empty source gallery data for this fixture.
     */
    function picture_manager_source_gallery_from_post(): array
    {
        return [];
    }

    require_once dirname(__DIR__) . '/app/controllers/downloads.php';
}

namespace Gallery\Tests {
    use function Gallery\Controllers\cms_download_gallery;
    use function Gallery\Controllers\cms_download_gallery_file;
    use function Gallery\Controllers\cms_download_gallery_manifest;

    /** Test double for expect().
     *
     * @param bool $condition Whether the route contract passed.
     * @param string $message Assertion failure explanation.
     * @return void Exit with failure when the condition is false.
     */
    function expect(bool $condition, string $message): void
    {
        if (!$condition) {
            fwrite(STDERR, $message . "\n");
            exit(1);
        }
    }

    /** Test double for runRequest().
     *
     * @param callable():void $callback Controller action executed within output capture.
     * @return array{0:int,1:string} HTTP response status and captured body.
     */
    function runRequest(callable $callback): array
    {
        http_response_code(200);
        header_remove();
        ob_start();
        $callback();
        return [http_response_code(), (string) ob_get_clean()];
    }

    $GLOBALS['gallery_download_controller_galleries'] = [
        1 => ['id' => 1, 'title' => 'Allowed', 'allowed' => true],
        2 => ['id' => 2, 'title' => 'Denied', 'allowed' => false],
    ];
    $GLOBALS['gallery_download_controller_manifest'] = [
        'ok' => true,
        'filename' => 'allowed.zip',
        'files' => [['name' => 'a.jpg', 'size' => 4, 'url' => '/source']],
        'total_files' => 1,
        'total_bytes' => 4,
    ];
    $GLOBALS['gallery_download_controller_manifest_error'] = false;
    $GLOBALS['gallery_download_controller_manifest_calls'] = 0;
    $GLOBALS['gallery_download_controller_legacy_available'] = true;
    $GLOBALS['gallery_download_controller_sources'] = [];
    $GLOBALS['gallery_download_controller_build_calls'] = 0;
    $GLOBALS['gallery_download_controller_send_calls'] = 0;

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['id' => '999', 'capability' => 'valid-capability'];
    [$status] = runRequest(static function (): void {
        cms_download_gallery_manifest();
    });
    expect($status === 404, 'Unknown gallery manifest must return 404.');

    $_GET = ['id' => '2', 'capability' => 'valid-capability'];
    [$status] = runRequest(static function (): void {
        cms_download_gallery_manifest();
    });
    expect($status === 404, 'Unauthorized gallery manifest must return 404.');

    $_GET = ['id' => '1', 'capability' => 'valid-capability'];
    [$status, $body] = runRequest(
        static function (): void {
            cms_download_gallery_manifest();
        },
    );
    expect($status === 200, 'Authorized gallery manifest must return 200.');
    $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect(
        ($decoded['ok'] ?? false) === true
            && ($decoded['total_bytes'] ?? -1) === 4,
        'Authorized manifest JSON must be returned intact.',
    );

    $GLOBALS['gallery_download_controller_legacy_available'] = false;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['id' => '1', 'capability' => 'valid-capability'];
    [$status, $body] = runRequest(
        static function (): void {
            cms_download_gallery_manifest();
        },
    );
    expect(
        $status === 200,
        'Progressive manifest capability must remain available when only the legacy ZIP cache is unhealthy.',
    );
    expect(
        (json_decode($body, true, flags: JSON_THROW_ON_ERROR)['ok'] ?? false)
            === true,
        'Progressive manifest response must remain intact when legacy fallback is unavailable.',
    );

    $manifestCallsBeforeLegacyRefusal =
        $GLOBALS['gallery_download_controller_manifest_calls'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['id' => '1', 'capability' => 'valid-capability'];
    $_GET = [];
    [$status, $body] = runRequest(static function (): void {
        cms_download_gallery();
    });
    expect(
        $status === 503,
        'Unavailable legacy server ZIP fallback must return a controlled 503 response.',
    );
    expect(
        str_contains($body, 'legacy unavailable safely'),
        'Unavailable legacy response must remain visitor-safe and bounded.',
    );
    expect(
        $GLOBALS['gallery_download_controller_manifest_calls']
            === $manifestCallsBeforeLegacyRefusal,
        'Legacy cache health must fail before manifest enumeration.',
    );
    expect(
        $GLOBALS['gallery_download_controller_build_calls'] === 0,
        'Unavailable legacy fallback must fail before ZIP construction.',
    );
    $GLOBALS['gallery_download_controller_legacy_available'] = true;

    $GLOBALS['gallery_download_controller_manifest_error'] = true;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = ['id' => '1', 'capability' => 'valid-capability'];
    [$status, $body] = runRequest(
        static function (): void {
            cms_download_gallery_manifest();
        },
    );
    expect(
        $status === 422 && str_contains($body, 'manifest failed safely'),
        'Manifest preparation failure must return bounded 422 JSON.',
    );
    $GLOBALS['gallery_download_controller_manifest_error'] = false;

    $GLOBALS['gallery_download_controller_manifest'] = [
        'ok' => true,
        'filename' => 'large.zip',
        'files' => [],
        'total_files' => 1001,
        'total_bytes' => 1,
    ];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['id' => '1', 'capability' => 'valid-capability'];
    $_GET = [];
    [$status] = runRequest(static function (): void {
        cms_download_gallery();
    });
    expect(
        $status === 422,
        'Oversized legacy POST download must fail before server ZIP construction.',
    );
    expect(
        $GLOBALS['gallery_download_controller_build_calls'] === 0,
        'Oversized legacy download must not call build_legacy_gallery_zip().',
    );

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = [
        'gallery_id' => '1',
        'image_id' => '999',
        'v' => 'aaaaaaaaaaaaaaaa',
        'capability' => 'valid-capability',
    ];
    [$status] = runRequest(static function (): void {
        cms_download_gallery_file();
    });
    expect(
        $status === 404,
        'Unknown or unauthorized image source must return 404.',
    );

    $GLOBALS['gallery_download_controller_sources']['1:10'] = [
        'path' => '/tmp/unused.jpg',
        'filename' => 'photo.jpg',
        'size' => 4,
        'version' => 'aaaaaaaaaaaaaaaa',
    ];
    $_GET = [
        'gallery_id' => '1',
        'image_id' => '10',
        'v' => 'bbbbbbbbbbbbbbbb',
        'capability' => 'valid-capability',
    ];
    [$status] = runRequest(static function (): void {
        cms_download_gallery_file();
    });
    expect(
        $status === 409,
        'Changed source version must return 409 after authorization.',
    );

    $sourceFixture =
        sys_get_temp_dir()
        . '/gallery-download-controller-source-'
        . bin2hex(random_bytes(4))
        . '.jpg';
    file_put_contents($sourceFixture, 'TEST');
    try {
        $GLOBALS['gallery_download_controller_sources']['1:10'] = [
            'path' => $sourceFixture,
            'filename' => 'quoted"\\name.jpg',
            'size' => 4,
            'version' => 'aaaaaaaaaaaaaaaa',
        ];
        $_GET = [
            'gallery_id' => '1',
            'image_id' => '10',
            'v' => 'aaaaaaaaaaaaaaaa',
            'capability' => 'valid-capability',
        ];
        [$status, $body] = runRequest(
            static function (): void {
                cms_download_gallery_file();
            },
        );
        expect(
            $status === 200 && $body === 'TEST',
            'Authorized source route must stream the original bytes successfully.',
        );
    } finally {
        @unlink($sourceFixture);
    }

    echo "gallery_download_controller_test: ok\n";
}
