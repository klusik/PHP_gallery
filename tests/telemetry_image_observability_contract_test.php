<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/telemetry_image_observability_contract_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Protects browser image-performance and decoded-lightbox cache instrumentation.
 *
 * Responsibilities:
 *   - Verify decode telemetry measures only active visible-image decode work
 *   - Verify background preload paths do not receive visible telemetry ownership
 *   - Verify display telemetry begins after decode and ends at the presentation boundary
 *   - Verify decoded-lightbox cache telemetry is explicitly application-cache telemetry
 *   - Verify media variants remain normalized instead of exposing source URLs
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
 * Throw when one image observability source contract fails.
 *
 * @param bool $condition Whether the source contract passed.
 * @param string $label Failure message identifying the violated contract.
 * @return void
 */
function telemetry_image_observability_contract_assert(
    bool $condition,
    string $label,
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$root = dirname(__DIR__);
$usageSource = (string) file_get_contents($root . '/public/assets/usage.js');
$compatibilitySource = (string) file_get_contents($root
    . '/public/assets/telemetry.js');
$lightboxSource = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox.js');
$resourceSource = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox-resource-lifecycle.js');
$privacySource = (string) file_get_contents($root
    . '/app/services/telemetry_privacy.php');

telemetry_image_observability_contract_assert(
    hash('sha256', $usageSource) === hash('sha256', $compatibilitySource),
    'Canonical usage.js and compatibility telemetry.js must remain byte-identical.',
);
telemetry_image_observability_contract_assert(
    str_contains(
        $usageSource,
        'window.PHPGalleryTelemetryImageDecoded = function',
    )
        && str_contains(
            $usageSource,
            "baseEvent('client.performance.image_decode')",
        )
        && str_contains(
            $usageSource,
            'window.PHPGalleryTelemetryImageDisplayed = function',
        )
        && str_contains(
            $usageSource,
            "baseEvent('client.performance.image_display')",
        ),
    'Browser telemetry must expose documented image decode and display producers.',
);
telemetry_image_observability_contract_assert(
    str_contains(
        $usageSource,
        'display_width_bucket: visibleWidthBucket(displayWidth)',
    )
        && str_contains(
            $usageSource,
            'natural_width_bucket: visibleWidthBucket(naturalWidth)',
        ),
    'Image-performance geometry must be reduced to bounded width buckets before transport.',
);
telemetry_image_observability_contract_assert(
    str_contains($usageSource, 'function performanceTelemetrySampled()')
        && substr_count(
            $usageSource,
            'event.sampled_rate = performanceSamplingRate();',
        ) >= 3,
    'Page-load, image-decode, and image-display metrics must share the bounded performance sampling contract.',
);
telemetry_image_observability_contract_assert(
    php_source_contains(
        $privacySource,
        "'client.performance.image_decode' => ['display_width_bucket', 'natural_width_bucket']",
    )
        && php_source_contains(
            $privacySource,
            "'client.performance.image_display' => ['display_width_bucket', 'natural_width_bucket']",
        ),
    'Server privacy normalization must allow only the bounded image-performance context fields.',
);

telemetry_image_observability_contract_assert(
    str_contains($resourceSource, 'function loadFresh(src, options = {})')
        && str_contains($resourceSource, 'image.onload = () => {')
        && str_contains($resourceSource, 'decodeImage(image)')
        && str_contains(
            $lightboxSource,
            'function loadDecodedLightboxImage(src, options = {})',
        )
        && str_contains(
            $lightboxSource,
            'Number.isInteger(options.telemetryIndex)',
        )
        && str_contains(
            $lightboxSource,
            'Number.isInteger(options.telemetryToken)',
        )
        && str_contains($lightboxSource, 'cacheResultFor(loadedImage)'),
    'Decoded-resource timing must be owned by the resource module and visible attribution must require current lightbox ownership.',
);

$preloadStart = strpos($lightboxSource, 'function preloadDecodedLightboxImage');
$preloadEnd = $preloadStart === false
    ? false
    : strpos($lightboxSource, "\n    }", $preloadStart);
$preloadSource =
    $preloadStart !== false && $preloadEnd !== false
        ? substr($lightboxSource, $preloadStart, $preloadEnd - $preloadStart)
        : '';
telemetry_image_observability_contract_assert(
    $preloadSource !== ''
        && !php_source_contains($preloadSource, 'telemetryIndex')
        && !php_source_contains($preloadSource, 'telemetryToken')
        && !php_source_contains($preloadSource, 'telemetryVisibleImageDecoded'),
    'Adjacent background preloads must not emit the visible image-decode metric.',
);

$showStart = strpos($lightboxSource, 'function showLightboxImageSource');
$showEnd = $showStart === false
    ? false
    : strpos(
        $lightboxSource,
        'function lightboxQualityCandidatesForCard',
        $showStart,
    );
$showSource =
    $showStart !== false && $showEnd !== false
        ? substr($lightboxSource, $showStart, $showEnd - $showStart)
        : '';
telemetry_image_observability_contract_assert(
    $showSource !== ''
        && php_source_contains(
            $showSource,
            'const displayStartedAt = performance.now();',
        )
        && php_source_contains(
            $showSource,
            'telemetryVisibleImageDisplayed(',
        )
        && php_source_contains(
            $showSource,
            'index, token, options.card, adopted?.photo.src || src, adopted?.photo.image || decodedImage,',
        )
        && str_contains($showSource, 'performance.now() - (adopted?.startedAt ?? displayStartedAt),'),
    'Visible timing must start after decode and report the prepared photo only after its successful display.',
);
$openStart = strpos($lightboxSource, 'function openAt(index, options = {})');
$openEnd = $openStart === false ? false : strpos(
    $lightboxSource,
    'function commitLightboxCardMetadata(',
    $openStart,
);
$openSource = $openStart !== false && $openEnd !== false
    ? substr($lightboxSource, $openStart, $openEnd - $openStart) : '';
telemetry_image_observability_contract_assert(
    $openSource !== ''
        && str_contains($openSource, 'prepareLightboxTarget(card, preferFull, preparation,')
        && str_contains($openSource, 'telemetryIndex: normalizedIndex')
        && str_contains($openSource, 'telemetryToken: imageToken')
        && !str_contains($openSource, 'telemetryPhotoOpened(')
        && str_contains($lightboxSource, 'if (!lightboxPresentationIntro) reportDisplayedLightboxPhotoOpened();')
        && str_contains($lightboxSource, 'telemetryPhotoOpened(photo.card, photo.trigger);'),
    'An owned foreground target can report decode metrics, but photo-open telemetry requires the committed display.',
);
telemetry_image_observability_contract_assert(
    str_contains(
        $lightboxSource,
        'telemetryLightboxCacheEvent(`cache.lightbox.${result}`',
    )
        && str_contains($resourceSource, "name: 'miss'")
        && str_contains(
            $lightboxSource,
            "telemetryLightboxCacheEvent('cache.lightbox.evicted'",
        )
        && str_contains($resourceSource, "name: 'evicted'")
        && str_contains($lightboxSource, "'decoded_lightbox'")
        && str_contains(
            $lightboxSource,
            'This is not HTTP/browser cache telemetry.',
        )
        && str_contains(
            $lightboxSource,
            'decoded-lightbox cache owned by this module.',
        ),
    'Cache telemetry must describe only the decoded-lightbox application cache and must expose its scope explicitly.',
);
telemetry_image_observability_contract_assert(
    str_contains($lightboxSource, "return 'original';")
        && str_contains($lightboxSource, 'return `thumb_${width}`;')
        && str_contains($lightboxSource, "return 'unknown';"),
    'Lightbox media variants must be normalized to bounded variant labels instead of source URLs.',
);

echo "telemetry_image_observability_contract_test: ok\n";
