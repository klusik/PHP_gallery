<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_zoom_lifecycle_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Protects reset and recalculation boundaries for public lightbox zoom state.
 *
 * Responsibilities:
 *   - Keep displayed zoom while a different photo is pending or fails
 *   - Reset logical zoom only when the replacement photo commits
 *   - Require close and slideshow startup to clear presentation state
 *   - Require decoded-image replacement to remeasure the active viewport
 *   - Preserve the shared navigation path for arrows, strip, swipe, and slideshow
 *
 * Author:
 *   Rudolf Klusal
 *
 * Last Updated:
 *   2026-08-16
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$lightboxSource = (string) file_get_contents($root
    . '/public/assets/gallery-modules/lightbox.js');

/**
 * Throw when a lightbox zoom lifecycle contract is absent.
 *
 * @param bool $condition Assertion result.
 * @param string $message Failure diagnostic.
 * @return void Returns normally when the lifecycle contract holds.
 */
function lightbox_zoom_lifecycle_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$openStart = strpos($lightboxSource, 'function openAt(index, options = {})');
$openEnd = strpos(
    $lightboxSource,
    'function step(offset, options = {})',
    $openStart === false ? 0 : $openStart,
);
lightbox_zoom_lifecycle_assert(
    $openStart !== false && $openEnd !== false,
    'Canonical openAt/step navigation functions are missing.',
);
$openSource = substr(
    $lightboxSource,
    (int) $openStart,
    (int) $openEnd - (int) $openStart,
);
lightbox_zoom_lifecycle_assert(
    !str_contains($openSource, 'resetLightboxZoom(false, true);')
        && str_contains(
            $openSource,
            'const recoverWithPreview = preferFull && !lightboxSlideshowActive && !lightboxPresentationIntro;',
        )
        && str_contains($openSource, 'prepareLightboxTarget(card, preferFull,'),
    'A pending navigation must keep the current displayed photo and zoom model alive.',
);

$commitStart = strpos($lightboxSource, 'function commitPreparedLightboxImage(');
$commitEnd = strpos($lightboxSource, 'function positionLightboxTransitionImage(', $commitStart === false ? 0 : $commitStart);
lightbox_zoom_lifecycle_assert(
    $commitStart !== false && $commitEnd !== false,
    'Prepared-image commit boundary is missing.',
);
$commitSource = substr($lightboxSource, (int) $commitStart, (int) $commitEnd - (int) $commitStart);
$photoChangePosition = strpos($commitSource, 'const changesPhoto = previousImage.dataset.lightboxImageId !== imageId;');
$resetAtCommitPosition = strpos($commitSource, 'if (changesPhoto) resetLightboxZoom(false, true);');
$metadataCommitPosition = strpos($commitSource, 'options.onCommit?.();');
lightbox_zoom_lifecycle_assert(
    $photoChangePosition !== false
        && $resetAtCommitPosition !== false
        && $metadataCommitPosition !== false
        && $photoChangePosition < $resetAtCommitPosition
        && $resetAtCommitPosition < $metadataCommitPosition,
    'A new photo resets zoom and updates displayed identity only at the prepared-image commit.',
);

$fullscreenStart = strpos($lightboxSource, 'function ensureCurrentLightboxFullSource()');
$fullscreenEnd = strpos(
    $lightboxSource,
    'function cancelAutomaticLightboxNavigation',
    $fullscreenStart === false ? 0 : $fullscreenStart,
);
lightbox_zoom_lifecycle_assert(
    $fullscreenStart !== false && $fullscreenEnd !== false,
    'Fullscreen source preparation boundary is missing.',
);
$fullscreenSource = substr(
    $lightboxSource,
    (int) $fullscreenStart,
    (int) $fullscreenEnd - (int) $fullscreenStart,
);
$activeQualityPosition = strpos($fullscreenSource, 'const activeQuality =');
$adoptedQualityPosition = strpos($fullscreenSource, 'const adoptedQuality =');
$terminalFailurePosition = strpos(
    $fullscreenSource,
    "throw new Error('Tracked full-source preparation failed.')",
);
$newPreparationPosition = strpos($fullscreenSource, 'if (!activeQuality && !mode.target)');
$modeInstallationPosition = strpos($fullscreenSource, ': mode.target.then(');
lightbox_zoom_lifecycle_assert(
    $activeQualityPosition !== false
        && $adoptedQualityPosition !== false
        && $terminalFailurePosition !== false
        && $newPreparationPosition !== false
        && $modeInstallationPosition !== false
        && $activeQualityPosition < $adoptedQualityPosition
        && $adoptedQualityPosition < $newPreparationPosition
        && $newPreparationPosition < $terminalFailurePosition
        && $terminalFailurePosition < $modeInstallationPosition
        && str_contains($fullscreenSource, 'mode.target = prepareLightboxSource('),
    'Fullscreen must adopt an active full-quality request and must not retry after its terminal failure.',
);
lightbox_zoom_lifecycle_assert(
    str_contains($fullscreenSource, 'const photo = displayedLightboxPhoto;')
        && str_contains($fullscreenSource, 'const {card} = photo;')
        && str_contains($fullscreenSource, '&& ownsDisplayedLightboxPhoto(photo)')
        && str_contains($fullscreenSource, 'lightboxCatalogKey === catalogKey')
        && str_contains($fullscreenSource, 'authorized?.dataset.sourceGalleryId')
        && str_contains($fullscreenSource, 'authorized?.dataset.fullSrc')
        && str_contains($commitSource, 'String(options.card.dataset.imageId || index)'),
    'Same-photo fullscreen preparation and commit must keep the displayed card when its catalog position has changed.',
);

$closeStart = strpos($lightboxSource, 'function close()');
$closeEnd = strpos(
    $lightboxSource,
    "document.addEventListener('click'",
    $closeStart === false ? 0 : $closeStart,
);
lightbox_zoom_lifecycle_assert(
    $closeStart !== false && $closeEnd !== false,
    'Canonical lightbox close boundary is missing.',
);
$closeSource = substr(
    $lightboxSource,
    (int) $closeStart,
    (int) $closeEnd - (int) $closeStart,
);
lightbox_zoom_lifecycle_assert(
    str_contains($closeSource, 'resetLightboxZoom(false);'),
    'Closing the lightbox must clear zoom state.',
);

$slideshowStart = strpos(
    $lightboxSource,
    'async function startLightboxSlideshow(musicOverride = null)',
);
$slideshowEnd = strpos(
    $lightboxSource,
    'function stopLightboxSlideshow',
    $slideshowStart === false ? 0 : $slideshowStart,
);
lightbox_zoom_lifecycle_assert(
    $slideshowStart !== false && $slideshowEnd !== false,
    'Slideshow lifecycle functions are missing.',
);
$slideshowSource = substr(
    $lightboxSource,
    (int) $slideshowStart,
    (int) $slideshowEnd - (int) $slideshowStart,
);
lightbox_zoom_lifecycle_assert(
    str_contains($slideshowSource, 'resetLightboxZoom(false, true);')
        && str_contains($slideshowSource, 'applyLightboxZoomState(false);'),
    'Starting slideshow must clear manual zoom and immediately retain the fitted crop.',
);

lightbox_zoom_lifecycle_assert(
    str_contains(
        $lightboxSource,
        'updateNormalLightboxStageSizeFromLoadedImage(loadedImage)',
    )
        && str_contains($lightboxSource, 'scheduleLightboxZoomReclamp();'),
    'Decoded preview/full-image replacement must schedule a bounded zoom recalculation.',
);
lightbox_zoom_lifecycle_assert(
    str_contains($lightboxSource, 'openAt(nextIndex, options);'),
    'Previous/next navigation must keep using openAt.',
);
lightbox_zoom_lifecycle_assert(
    str_contains(
        $lightboxSource,
        "openAt(stripIndex, {telemetryTrigger: 'click'});",
    ),
    'Picture-strip navigation must keep using openAt with the bounded click telemetry origin.',
);
$stripReplaceStart = strpos($lightboxSource, 'function replacePictureStripItems(items = null)');
$stripReplaceEnd = strpos(
    $lightboxSource,
    'function renderPictureStrip(centerIndex, animate = true)',
    $stripReplaceStart === false ? 0 : $stripReplaceStart,
);
lightbox_zoom_lifecycle_assert(
    $stripReplaceStart !== false && $stripReplaceEnd !== false,
    'Picture-strip replacement cleanup boundary is missing.',
);
$stripReplaceSource = substr(
    $lightboxSource,
    (int) $stripReplaceStart,
    (int) $stripReplaceEnd - (int) $stripReplaceStart,
);
lightbox_zoom_lifecycle_assert(
    str_contains($stripReplaceSource, 'window.clearTimeout(pictureStripAnimationTimer);')
        && str_contains($stripReplaceSource, "pictureStripAnimationTimer = null;")
        && str_contains($stripReplaceSource, "preview.removeAttribute('src')")
        && str_contains($stripReplaceSource, 'pictureStripTrack.replaceChildren(items);'),
    'Replacing strip thumbnails must cancel the prior animation timer and release outgoing preview sources.',
);
lightbox_zoom_lifecycle_assert(
    str_contains(
        $lightboxSource,
        "zoomSurface.style.removeProperty('transform');",
    ),
    'Canonical reset must remove the zoom-surface transform.',
);

echo "Lightbox zoom lifecycle checks passed.\n";
