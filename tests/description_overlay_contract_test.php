<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/description_overlay_contract_test.php
 * Module Type: Regression Test
 * Purpose: Verify bounded photo-description overlay normalization and inheritance.
 * Responsibilities: Exercise gallery defaults, sparse photo overrides, explicit false and invalid values through the owning service.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/services/gallery_lightbox_mode.php';

/** Require one contract invariant with actionable context.
 * @param bool $condition Expected invariant.
 * @param string $message Assertion description.
 * @return void Throws when the invariant is false.
 */
function description_overlay_require(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$defaults = \Gallery\Services\description_overlay_defaults();
$galleryRaw = [
    'version' => 1,
    'slideshow' => true,
    'fullscreen' => false,
    'lightbox' => true,
    'font' => 'serif',
    'size' => 41,
    'opacity' => 73,
];
$normalized = \Gallery\Services\description_overlay_normalize($galleryRaw);
$overrides = \Gallery\Services\description_overlay_overrides_normalize([
    'version' => 1,
    'fields' => [
        'slideshow' => false,
        'font' => null,
        'size' => 55,
    ],
]);
$resolved = \Gallery\Services\description_overlay_resolve($galleryRaw, $overrides);

description_overlay_require(
    $defaults['slideshow'] === false && $defaults['fullscreen'] === false
        && $defaults['lightbox'] === false,
    'all viewer modes default disabled',
);
description_overlay_require(
    $resolved['config']['slideshow'] === false
        && $resolved['sources']['slideshow'] === 'photo',
    'explicit photo false overrides enabled gallery value',
);
description_overlay_require(
    $resolved['config']['font'] === 'serif'
        && $resolved['sources']['font'] === 'gallery',
    'null photo field inherits current gallery value',
);
description_overlay_require(
    $resolved['config']['size'] === 55
        && $resolved['sources']['size'] === 'photo',
    'photo size override resolves independently',
);
description_overlay_require(
    $resolved['config']['outline'] === $defaults['outline']
        && $resolved['sources']['outline'] === 'default',
    'unconfigured fields retain the safe default',
);
$publicDefaults = \Gallery\Services\description_overlay_public_defaults($galleryRaw);
$publicPhoto = \Gallery\Services\description_overlay_public_overrides(
    $publicDefaults,
    ['fields' => ['slideshow' => false, 'size' => null, 'opacity' => 73]],
);
description_overlay_require(
    $publicDefaults === ['slideshow' => true,
        'lightbox' => true, 'font' => 'serif', 'size' => 41, 'opacity' => 73]
        && $publicPhoto === ['slideshow' => false],
    'public payload keeps gallery styling with modes off and only differing photo fields',
);
$zeroGallery = ['version' => 1, 'opacity' => 0];
$zeroDefaults = \Gallery\Services\description_overlay_public_defaults($zeroGallery);
$zeroPhoto = \Gallery\Services\description_overlay_public_overrides(
    $zeroDefaults, ['fields' => ['opacity' => 0, 'shadow' => false, 'size' => null]],
);
description_overlay_require(
    $zeroDefaults === ['opacity' => 0] && $zeroPhoto === ['shadow' => false],
    'public sparse projection preserves zero and false and collapses null/equal values',
);
$malformedPublic = \Gallery\Services\description_overlay_public_defaults(
    ['version' => 1, 'size' => 900],
);
$malformedPhoto = \Gallery\Services\description_overlay_public_overrides(
    $malformedPublic, ['version' => 8, 'fields' => ['lightbox' => true]],
);
description_overlay_require(
    $malformedPublic === [] && $malformedPhoto === [],
    'malformed gallery and unsupported photo documents project no public overrides',
);

$invalid = \Gallery\Services\description_overlay_normalize([
    'version' => 1,
    'slideshow' => 'yes',
    'font' => 'https://example.invalid/font.css',
    'size' => 900,
    'color' => 'red; background:url(javascript:alert(1))',
]);
description_overlay_require(
    $invalid['slideshow'] === $defaults['slideshow']
        && $invalid['font'] === $defaults['font']
        && $invalid['size'] === $defaults['size']
        && $invalid['color'] === $defaults['color'],
    'malformed values fail closed to canonical defaults',
);

$legacy = \Gallery\Services\description_overlay_resolve(null, null);
$defaultFields = $defaults;
unset($defaultFields['version']);
description_overlay_require(
    $legacy['config'] === $defaults
        && count($legacy['sources']) === count($defaultFields),
    'legacy missing settings resolve complete defaults and provenance',
);
$resetField = \Gallery\Services\description_overlay_overrides_normalize([
    'version' => 1,
    'fields' => ['size' => null],
]);
$resetAll = \Gallery\Services\description_overlay_overrides_normalize(null);
description_overlay_require(
    $resetField['fields']['size'] === null && $resetAll['fields'] === [],
    'individual and all-photo resets preserve sparse inheritance',
);
$corruptStoredOverride = \Gallery\Services\description_overlay_overrides_normalize([
    'version' => 1,
    'fields' => ['size' => 999, 'unexpected_private_field' => 'sentinel'],
]);
$futureStoredOverride = \Gallery\Services\description_overlay_overrides_normalize([
    'version' => 9,
    'fields' => ['lightbox' => true],
]);
description_overlay_require(
    $corruptStoredOverride['fields'] === []
        && $futureStoredOverride['fields'] === [],
    'malformed and unknown-version stored photo overrides safely inherit',
);

$jsonRoundTrip = \Gallery\Services\description_overlay_normalize(
    json_encode($normalized, JSON_THROW_ON_ERROR),
);
description_overlay_require(
    $jsonRoundTrip === $normalized,
    'versioned JSON configuration round-trips through normalization',
);
$invalidOverrideRejected = false;
try {
    \Gallery\Services\description_overlay_overrides_normalize([
        'version' => 1,
        'fields' => ['size' => 999],
    ], true);
} catch (InvalidArgumentException) {
    $invalidOverrideRejected = true;
}
description_overlay_require(
    $invalidOverrideRejected,
    'invalid submitted photo overrides are rejected rather than silently saved',
);
