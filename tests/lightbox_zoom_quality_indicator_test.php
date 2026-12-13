<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_zoom_quality_indicator_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Protects visible and accessible feedback during full-quality image decoding.
 *
 * Responsibilities:
 *   - Show feedback only after a larger source is selected
 *   - Clear feedback on success, failure, navigation, close, and teardown
 *   - Keep the indicator pointer-transparent and reduced-motion safe
 *   - Announce the translated loading state without adding another live region
 *   - Keep one decorative byte-progress bar consistent across normal and fullscreen modes
 *
 * Author:
 *   Rudolf Klusal
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$lightboxSource = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox.js');
$lightboxStyles = (string) file_get_contents($root
    . '/public/assets/styles/lightbox.css');

/**
 * Throw when a quality-loading indicator expectation fails.
 *
 * @param bool $condition Assertion result.
 * @param string $message Failure diagnostic.
 * @return void Throw when the indicator expectation fails.
 */
function lightbox_zoom_quality_indicator_assert(
    bool $condition,
    string $message,
): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$loadingStart = strpos($lightboxSource, 'setLightboxQualityLoading(true);');
$decodeStart = strpos(
    $lightboxSource,
    'loadTrackedDecodedLightboxImage(desired.src, {',
);
lightbox_zoom_quality_indicator_assert(
    $loadingStart !== false
        && $decodeStart !== false
        && $loadingStart < $decodeStart,
    'The quality indicator must become active immediately before the tracked background download starts.',
);
lightbox_zoom_quality_indicator_assert(
    substr_count(
        $lightboxSource,
        'finalizeLightboxQualityRequest(qualityToken, qualityAbortController',
    ) >= 6,
    'Success, failure, and cancellation paths must clear the quality indicator.',
);
lightbox_zoom_quality_indicator_assert(
    str_contains($lightboxSource, "stageLink.setAttribute('aria-busy', 'true')")
        && str_contains(
            $lightboxSource,
            "stageLink.removeAttribute('aria-busy')",
        )
        && str_contains(
            $lightboxSource,
            'stageLink.dataset.qualityLoadingLabel = label',
        )
        && str_contains(
            $lightboxSource,
            'zoomAnnouncement.textContent = label',
        ),
    'The stage and existing polite status must expose translated loading state to assistive technology.',
);
lightbox_zoom_quality_indicator_assert(
    !str_contains($lightboxStyles, 'animation: lightbox-quality-spinner')
        && !str_contains($lightboxStyles, 'data-quality-loading-label')
        && str_contains($lightboxStyles, '.lightbox-quality-progress')
        && str_contains($lightboxStyles, 'pointer-events: none;'),
    'The obsolete pill/ring indicator must remain removed; the shared byte-progress bar must stay pointer-transparent.',
);
lightbox_zoom_quality_indicator_assert(
    str_contains($lightboxStyles, 'width: 100%;')
        && str_contains($lightboxStyles, 'transform: scaleX(0);')
        && str_contains($lightboxStyles, 'transform-origin: left center;'),
    'The progress fill must use a full-width transform-based track so rapid stream updates do not lag behind the byte metrics.',
);
lightbox_zoom_quality_indicator_assert(
    str_contains(
        $lightboxSource,
        "qualityProgress.className = 'lightbox-quality-progress';",
    )
        && str_contains($lightboxSource, 'qualityProgress.hidden = true;')
        && str_contains(
            $lightboxSource,
            "qualityProgress.setAttribute('aria-hidden', 'true');",
        )
        && str_contains(
            $lightboxSource,
            'qualityProgress.hidden = !(isLoading || navigationLoading || navigationError);',
        ),
    'The lightbox must expose one dedicated, decorative progress element shared by quality and navigation loading states.',
);
lightbox_zoom_quality_indicator_assert(
    str_contains(
        $lightboxStyles,
        '.lightbox.is-quality-loading:not(.is-initial-loading, .is-slideshow) .lightbox-quality-progress',
    )
        && str_contains(
            $lightboxStyles,
            '.lightbox.is-navigation-loading:not(.is-initial-loading, .is-slideshow) .lightbox-quality-progress',
        )
        && str_contains($lightboxStyles, '.lightbox-quality-progress[hidden]'),
    'The shared progress bar must be available for both quality promotion and navigation while respecting the [hidden] attribute.',
);

echo "Lightbox zoom quality indicator checks passed.\n";
