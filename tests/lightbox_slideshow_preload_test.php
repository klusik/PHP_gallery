<?php

/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Protect slideshow and preload coordination.
 * Responsibilities:
 *   - Check shared full-image preparation and bounded slideshow navigation gates.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_slideshow_preload_test.php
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

/**
 * Regression contract for the shared full-image preparation lifecycle.
 *
 * The automatic slideshow must begin loading the next protected full source while
 * the current photo is still visible, then advance only after both the display
 * interval and the shared decoded full-size preparation have completed. Manual
 * fullscreen and slideshow steps share resources; ordinary browsing stays preview-first.
 */

$sourcePath = dirname(__DIR__) . '/public/assets/gallery-modules/lightbox.js';
$source = file_get_contents($sourcePath);
if (!is_string($source)) {
    fwrite(STDERR, "Unable to read lightbox.js\n");
    exit(1);
}

/**
 * Fail the regression script with one precise contract message.
 */
/**
 * Assert a slideshow preload expectation.
 * @param bool $condition Whether the expected preload state holds.
 * @param string $message Failure description.
 * @return void Returns normally when the condition is true.
 */
function slideshow_preload_assert(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$targetStart = strpos($source, 'function prepareLightboxTarget(');
$targetEnd = strpos(
    $source,
    'function lightboxHasReadySource(',
    $targetStart === false ? 0 : $targetStart,
);
slideshow_preload_assert(
    $targetStart !== false && $targetEnd !== false,
    'Shared foreground preparation helper is missing.',
);
$targetSource = substr(
    $source,
    (int) $targetStart,
    (int) $targetEnd - (int) $targetStart,
);
slideshow_preload_assert(
    str_contains($targetSource, 'selectLightboxSources(')
        && str_contains($targetSource, 'preferFull'),
    'Shared preparation must select the exact source according to the requested quality policy.',
);
slideshow_preload_assert(
    str_contains($targetSource, 'prepareLightboxSource(card, primary, options)'),
    'The required representation must use shared source preparation.',
);

$resourceStart = strpos($source, 'async function prepareLightboxSource(');
$resourceEnd = strpos(
    $source,
    'function presentLightboxPreparedTarget(',
    $resourceStart === false ? 0 : $resourceStart,
);
slideshow_preload_assert(
    $resourceStart !== false && $resourceEnd !== false,
    'Shared representation preparation helper is missing.',
);
$resourceSource = substr(
    $source,
    (int) $resourceStart,
    (int) $resourceEnd - (int) $resourceStart,
);
slideshow_preload_assert(
    str_contains($resourceSource, 'loadDecodedLightboxImage('),
    'Foreground and slideshow preparation must use reusable decoded-resource ownership.',
);

$prepareStart = strpos($source, 'function prepareLightboxSlideshowImage(');
$prepareEnd = strpos(
    $source,
    'function syncLightboxSlideshowControls()',
    $prepareStart === false ? 0 : $prepareStart,
);
slideshow_preload_assert(
    $prepareStart !== false && $prepareEnd !== false,
    'Slideshow sparse-window preparation wrapper is missing.',
);
$prepareSource = substr(
    $source,
    (int) $prepareStart,
    (int) $prepareEnd - (int) $prepareStart,
);
slideshow_preload_assert(
    str_contains($prepareSource, 'fetchLightboxWindowAround(normalizedIndex)'),
    'Slideshow preparation must support sparse paginated gallery metadata.',
);
slideshow_preload_assert(
    str_contains($prepareSource, 'prepareLightboxTarget(')
        && !str_contains($prepareSource, 'loadFresh('),
    'Slideshow lookahead must delegate to the shared reusable foreground preparation path.',
);
$scheduleStart = strpos($source, 'function scheduleLightboxSlideshowNext()');
$scheduleEnd = strpos(
    $source,
    'async function startLightboxSlideshow(musicOverride = null)',
    $scheduleStart === false ? 0 : $scheduleStart,
);
slideshow_preload_assert(
    $scheduleStart !== false && $scheduleEnd !== false,
    'Slideshow scheduler is missing.',
);
$scheduleSource = substr(
    $source,
    (int) $scheduleStart,
    (int) $scheduleEnd - (int) $scheduleStart,
);
$preparePosition = strpos(
    $scheduleSource,
    'prepareLightboxSlideshowImage(nextIndex, preloadController.signal)',
);
$timerPosition = strpos($scheduleSource, 'window.setTimeout(() =>');
$readyGatePosition = strpos(
    $scheduleSource,
    'preparedImagePromise.then((prepared) =>',
);
$openPosition = strpos($scheduleSource, 'openAt(nextIndex, {');
slideshow_preload_assert(
    str_contains(
        $scheduleSource,
        'const preloadController = new AbortController();',
    ),
    'Each slideshow cycle must own a cancellable next-image preload.',
);
slideshow_preload_assert(
    str_contains(
        $scheduleSource,
        'lightboxSlideshowPreloadController = preloadController;',
    ),
    'The active slideshow preload controller must be retained for stop/close cancellation.',
);
slideshow_preload_assert(
    $preparePosition !== false
        && $timerPosition !== false
        && $preparePosition < $timerPosition,
    'Next full-image preload must start before the slideshow timer expires.',
);
slideshow_preload_assert(
    $readyGatePosition !== false && $timerPosition < $readyGatePosition,
    'Automatic advance must wait for the preload only after the display timer gate opens.',
);
slideshow_preload_assert(
    $openPosition !== false && $readyGatePosition < $openPosition,
    'Automatic slideshow navigation must occur only inside the decoded-image readiness gate.',
);
slideshow_preload_assert(
    str_contains($scheduleSource, 'preparedPhoto: prepared'),
    'Automatic slideshow navigation must pass the exact reusable prepared photo into the display path.',
);

$openStart = strpos($source, 'function openAt(index, options = {})');
$openEnd = strpos(
    $source,
    'function step(offset, options = {})',
    $openStart === false ? 0 : $openStart,
);
slideshow_preload_assert(
    $openStart !== false && $openEnd !== false,
    'Lightbox navigation function is missing.',
);
$openSource = substr(
    $source,
    (int) $openStart,
    (int) $openEnd - (int) $openStart,
);
slideshow_preload_assert(
    str_contains($openSource, 'prepareLightboxTarget(')
        && str_contains($openSource, 'preferFull'),
    'Fullscreen, manual, and slideshow navigation must prepare through the shared source policy.',
);

$clearStart = strpos($source, 'function clearLightboxSlideshowTimer()');
$clearEnd = strpos(
    $source,
    'function prepareLightboxSlideshowImage(',
    $clearStart === false ? 0 : $clearStart,
);
slideshow_preload_assert(
    $clearStart !== false && $clearEnd !== false,
    'Slideshow timer cancellation helper is missing.',
);
$clearSource = substr(
    $source,
    (int) $clearStart,
    (int) $clearEnd - (int) $clearStart,
);
slideshow_preload_assert(
    str_contains($clearSource, 'lightboxSlideshowPreloadController.abort();'),
    'Stopping or replacing a slideshow cycle must abort its unfinished full-image preload.',
);

fwrite(STDOUT, "lightbox slideshow preload contract: OK\n");
