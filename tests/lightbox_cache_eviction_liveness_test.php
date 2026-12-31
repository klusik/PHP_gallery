<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_cache_eviction_liveness_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Protects decoded-image cache eviction and preload accounting from abandoning lightbox navigation.
 *
 * Responsibilities:
 *   - Require the existing source-index lookup during decoded-cache eviction
 *   - Keep optional cache telemetry isolated from viewer/cache control flow
 *   - Require balanced preload concurrency when a preload throws synchronously
 *   - Keep shared full-target preparation failures within foreground navigation ownership
 *   - Require synchronous foreground setup failures to terminate through navigation ownership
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

$root = dirname(__DIR__);
$source = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox.js');
$resourceSource = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox-resource-lifecycle.js');
$preloadSource = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox-preload-lifecycle.js');

/**
 * Throw when a decoded-cache/navigation liveness contract fails.
 *
 * @param bool $condition Assertion result.
 * @param string $message Failure diagnostic.
 * @return void Throws when the liveness condition is false.
 */
function lightbox_cache_eviction_liveness_assert(
    bool $condition,
    string $message,
): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Extract a JavaScript function up to the next named function.
 *
 * @param string $source JavaScript source.
 * @param string $name Function name to locate.
 * @param string $nextName Next function name used as the slice boundary.
 * @return string Function source or an empty string.
 */
function lightbox_cache_eviction_liveness_function(
    string $source,
    string $name,
    string $nextName,
): string {
    $start = strpos($source, 'function ' . $name . '(');
    if ($start === false) {
        return '';
    }
    $end = strpos($source, 'function ' . $nextName . '(', $start + 1);
    return $end === false ? '' : substr($source, $start, $end - $start);
}

lightbox_cache_eviction_liveness_assert(
    str_contains($resourceSource, 'if (!entry?.settled)')
        && str_contains($resourceSource, 'cache.delete(src);')
        && str_contains(
            $resourceSource,
            'if (cache.get(src) !== entry || epoch !== insertionEpoch)',
        ),
    'The resource owner must evict settled entries only and fence late cache completion by epoch and exact entry.',
);
lightbox_cache_eviction_liveness_assert(
    str_contains($source, 'function telemetryLightboxCacheEvent(')
        && str_contains($source, 'window.PHPGalleryTelemetryCacheEvent(')
        && str_contains($source, '} catch (error) {'),
    'Optional cache telemetry must remain isolated in the coordinator and cannot interrupt cache control flow.',
);

$drainSource = lightbox_cache_eviction_liveness_function(
    $preloadSource,
    'drainLightboxPreloadQueue',
    'reportError',
);
lightbox_cache_eviction_liveness_assert(
    $drainSource !== '',
    'Queued preload drain helper is missing.',
);
$incrementPosition = strpos($drainSource, 'activeLightboxPreloads += 1;');
$tryPosition = strpos(
    $drainSource,
    'try {',
    $incrementPosition === false ? 0 : $incrementPosition,
);
$preloadPosition = strpos(
    $drainSource,
    'preloadPromise = preload(',
    $tryPosition === false ? 0 : $tryPosition,
);
$catchPosition = strpos(
    $drainSource,
    '} catch (error) {',
    $preloadPosition === false ? 0 : $preloadPosition,
);
$syncReleasePosition = strpos(
    $drainSource,
    'releaseSlot(item.src, activeRecord);',
    $catchPosition === false ? 0 : $catchPosition,
);
$asyncReleasePosition = strpos(
    $drainSource,
    'releaseSlot(item.src, activeRecord);',
    $syncReleasePosition === false ? 0 : $syncReleasePosition + 1,
);
$settlementPosition = strpos(
    $drainSource,
    'Promise.resolve(preloadPromise).then(',
);
$releaseSource = lightbox_cache_eviction_liveness_function(
    $preloadSource,
    'releaseSlot',
    'reportError',
);
lightbox_cache_eviction_liveness_assert(
    $incrementPosition !== false
        && $tryPosition !== false
        && $preloadPosition !== false
        && $catchPosition !== false
        && $syncReleasePosition !== false
        && $incrementPosition < $tryPosition
        && $tryPosition < $preloadPosition
        && $preloadPosition < $catchPosition
        && $catchPosition < $syncReleasePosition
        && $asyncReleasePosition !== false
        && $settlementPosition !== false
        && $syncReleasePosition < $asyncReleasePosition
        && $asyncReleasePosition < $settlementPosition
        && str_contains($releaseSource, 'activeLightboxPreloads = Math.max(0, activeLightboxPreloads - 1);')
        && str_contains($releaseSource, "if (record.item.kind === 'full') activeOriginalPreloads -= 1;"),
    'Every queued preload slot must be released for both synchronous throws and asynchronous settlement.',
);

$openSource = lightbox_cache_eviction_liveness_function(
    $source,
    'openAt',
    'step',
);
lightbox_cache_eviction_liveness_assert(
    $openSource !== '',
    'openAt() source is missing.',
);
$preparationPosition = strpos(
    $openSource,
    'initialMainPromise = showReadyPreview',
);
$sourceSetupTryPosition = strrpos(
    substr($openSource, 0, $preparationPosition === false ? 0 : $preparationPosition),
    'try {',
);
$sourceSetupCatchPosition = strpos(
    $openSource,
    "presentationFailureReason = lightboxNavigationExceptionReason('source-setup', error);",
    $preparationPosition === false ? 0 : $preparationPosition,
);
$finalizePosition = strpos($openSource, 'Promise.resolve(initialMainPromise)');
lightbox_cache_eviction_liveness_assert(
    str_contains($openSource, 'options.preparedPhoto')
        && str_contains($openSource, 'signal: lightboxNavigation.signal')
        && str_contains($openSource, 'prepareLightboxTarget(card, preferFull,')
        && str_contains($openSource, 'presentLightboxPreviewAndOriginal(')
        && str_contains($openSource, 'presentLightboxPreparedTarget(')
        && $preparationPosition !== false
        && $sourceSetupTryPosition !== false
        && $sourceSetupCatchPosition !== false
        && $finalizePosition !== false
        && $sourceSetupTryPosition < $preparationPosition
        && $preparationPosition < $sourceSetupCatchPosition
        && $sourceSetupCatchPosition < $finalizePosition,
    'Shared prepared foreground work must preserve the prepared source, use current navigation cancellation, and route setup failures through owned finalization.',
);
$preparedPresentation = lightbox_cache_eviction_liveness_function(
    $source,
    'presentLightboxPreparedTarget',
    'updateLightboxResourcePresentation',
);
lightbox_cache_eviction_liveness_assert(
    str_contains($preparedPresentation, 'index, token, prepared.src, altText, prepared.image')
        && str_contains($preparedPresentation, 'fullSource: prepared.fullSource')
        && str_contains($preparedPresentation, 'prepared.release();'),
    'The exact prepared image must survive through display ownership, then release its admission lease.',
);

$reasonSource = lightbox_cache_eviction_liveness_function(
    $source,
    'lightboxNavigationExceptionReason',
    'beginLightboxNavigationTransaction',
);
lightbox_cache_eviction_liveness_assert(
    $reasonSource !== '' && str_contains($reasonSource, '.slice(0, 64)'),
    'Navigation setup/rejection diagnostics must remain bounded for the DEV overlay.',
);

fwrite(STDOUT, "Lightbox decoded-cache eviction liveness checks passed.\n");
