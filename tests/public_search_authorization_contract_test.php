<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/public_search_authorization_contract_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Locks visitor-aware authorization at the public-search presentation boundary.
 *
 * Responsibilities:
 *   - Keep public search restricted to publicly listed galleries
 *   - Reuse canonical visitor gallery/image authorization for password, share-link, and NSFW policy
 *   - Protect both compatibility and progressive search hydration paths
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - This focused contract uses small policy stubs for helper behavior and source checks for call-site coverage.
 *   - Keep comments and docstrings intact when modifying this file.
 */

declare(strict_types=1);

namespace Gallery\Core;

/**
 * Select the fixture's explicit anonymous-preview audience.
 * @return bool Whether Admin bypass must be suppressed for this request.
 */
function admin_anonymous_preview_active(): bool
{
    $GLOBALS['public_search_fixture_preview_reads'] = ($GLOBALS['public_search_fixture_preview_reads'] ?? 0) + 1;
    return !empty($GLOBALS['public_search_fixture_preview']);
}

/**
 * Revalidate the fixture's current identity at a search access boundary.
 * @return array{role:string}|null Live identity or absence after revocation.
 */
function current_user(): ?array
{
    $GLOBALS['public_search_fixture_identity_reads'] = ($GLOBALS['public_search_fixture_identity_reads'] ?? 0) + 1;
    return !empty($GLOBALS['public_search_fixture_identity_revoked']) ? null : ['role' => 'admin'];
}

namespace Gallery\Services;

require_once __DIR__ . '/support/php_source.php';

/** Test whether a gallery passes the public-listing half of search eligibility.
 *
 * @param array<string,mixed> $gallery Gallery row containing the fixture listing marker.
 * @return bool True when the fixture marks the gallery as publicly listed.
 */
function gallery_is_public_listed(array $gallery): bool
{
    return !empty($gallery['test_listed']);
}

/** Test whether the fixture grants the visitor access to a gallery.
 *
 * @param array<string,mixed> $gallery Gallery row containing the fixture access marker.
 * @return bool True when the fixture marks visitor access as granted.
 */
function visitor_can_access_gallery(array $gallery): bool
{
    return (!empty($gallery['test_admin_bypass']) && \Gallery\Core\current_user() !== null)
        || visitor_can_access_gallery_without_admin_bypass($gallery);
}

/**
 * Check only the fixture's ordinary visitor grant.
 * @param array{test_access_granted?:bool} $gallery Simulated gallery grant.
 * @return bool Whether the visitor has independent access.
 */
function visitor_can_access_gallery_without_admin_bypass(array $gallery): bool
{
    return !empty($gallery['test_access_granted']);
}

/**
 * Test stub for canonical visitor image authorization.
 *
 * @param array{visibility?:string,test_nsfw_blocked?:bool} $image Image row with the fixture visibility controls.
 * @param array{test_access_granted?:bool} $gallery Gallery row with the fixture access decision.
 * @return bool Whether the public image is visible to the simulated visitor.
 */
function public_image_visible_to_current_visitor(
    array $image,
    array $gallery,
): bool {
    return (string) ($image['visibility'] ?? '') === 'public'
        && ((!empty($gallery['test_admin_bypass']) && \Gallery\Core\current_user() !== null)
            || public_image_visible_to_current_visitor_without_admin_bypass(
                $image, $gallery,
            ));
}

/**
 * Evaluate public image access without the fixture's administrator identity.
 * @param array{visibility?:string,test_nsfw_blocked?:bool} $image Visibility and guard state.
 * @param array{test_access_granted?:bool} $gallery Independent gallery grant.
 * @return bool Whether the ordinary visitor may access this image.
 */
function public_image_visible_to_current_visitor_without_admin_bypass(
    array $image,
    array $gallery,
): bool {
    return (string) ($image['visibility'] ?? '') === 'public'
        && visitor_can_access_gallery_without_admin_bypass($gallery)
        && empty($image['test_nsfw_blocked']);
}

require_once dirname(__DIR__) . '/app/services/public_search.php';

/**
 * Throw when one public-search authorization invariant fails.
 *
 * @param bool $condition Authorization contract result.
 * @param string $message Failure diagnostic.
 * @return void Throw when the expected authorization invariant is false.
 */
function public_search_authorization_assert(
    bool $condition,
    string $message,
): void {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

public_search_authorization_assert(
    public_search_gallery_visible_to_current_visitor([
        'test_listed' => true,
        'test_access_granted' => true,
    ]),
    'A listed gallery with current visitor access must remain searchable.',
);
public_search_authorization_assert(
    !public_search_gallery_visible_to_current_visitor([
        'test_listed' => false,
        'test_access_granted' => true,
    ]),
    'An unlisted/unpublished gallery must not become discoverable merely because its direct URL is reachable.',
);
public_search_authorization_assert(
    !public_search_gallery_visible_to_current_visitor([
        'test_listed' => true,
        'test_access_granted' => false,
    ]),
    'A listed password/NSFW gallery must not expose search metadata before visitor authorization.',
);
public_search_authorization_assert(
    public_search_image_visible_to_current_visitor(
        ['visibility' => 'public'],
        ['test_listed' => true, 'test_access_granted' => true],
    ),
    'A public image in an authorized listed gallery must remain searchable.',
);
public_search_authorization_assert(
    !public_search_image_visible_to_current_visitor(
        ['visibility' => 'public', 'test_nsfw_blocked' => true],
        ['test_listed' => true, 'test_access_granted' => true],
    ),
    'Search must delegate image/gallery NSFW policy to canonical image authorization.',
);

// The same authenticated identity must not grant access in visitor preview.
$adminOnlyGallery = ['test_listed' => true, 'test_admin_bypass' => true];
$publicImage = ['visibility' => 'public'];
public_search_authorization_assert(
    public_search_gallery_visible_to_current_visitor($adminOnlyGallery)
        && public_search_image_visible_to_current_visitor($publicImage, $adminOnlyGallery),
    'Ordinary Admin search retains authorized access.',
);
$GLOBALS['public_search_fixture_preview'] = true;
public_search_authorization_assert(
    !public_search_gallery_visible_to_current_visitor($adminOnlyGallery)
        && !public_search_image_visible_to_current_visitor($publicImage, $adminOnlyGallery),
    'Anonymous preview must not inherit Admin gallery or image authority.',
);
$visitorGallery = $adminOnlyGallery + ['test_access_granted' => true];
public_search_authorization_assert(
    public_search_gallery_visible_to_current_visitor($visitorGallery)
        && public_search_image_visible_to_current_visitor($publicImage, $visitorGallery)
        && !public_search_image_visible_to_current_visitor(
            $publicImage + ['test_nsfw_blocked' => true], $visitorGallery,
        ),
    'Preview retains independent grants but not the Admin NSFW bypass.',
);
unset($GLOBALS['public_search_fixture_preview']);

$previewReads = $GLOBALS['public_search_fixture_preview_reads'];
$GLOBALS['public_search_fixture_identity_reads'] = 0;
public_search_authorization_assert(
    !public_search_gallery_visible_to_current_visitor($adminOnlyGallery, true)
        && !public_search_image_visible_to_current_visitor($publicImage, $adminOnlyGallery, true)
        && $GLOBALS['public_search_fixture_identity_reads'] === 2,
    'An explicit restrictive search must ignore the conflicting ambient flag and revalidate identity at each boundary.',
);
$GLOBALS['public_search_fixture_preview'] = true;
public_search_authorization_assert(
    public_search_gallery_visible_to_current_visitor($adminOnlyGallery, false)
        && public_search_image_visible_to_current_visitor($publicImage, $adminOnlyGallery, false),
    'An explicitly ordinary search retains live authorized access independently of the ambient flag.',
);
$GLOBALS['public_search_fixture_identity_revoked'] = true;
public_search_authorization_assert(
    !public_search_gallery_visible_to_current_visitor($adminOnlyGallery, false)
        && !public_search_image_visible_to_current_visitor($publicImage, $adminOnlyGallery, false)
        && public_search_gallery_visible_to_current_visitor($visitorGallery, true)
        && $GLOBALS['public_search_fixture_preview_reads'] === $previewReads,
    'Ordinary mode must not replace a revoked identity, and restrictive mode must retain independent grants.',
);

$compatibilitySource = (string) file_get_contents(
    dirname(__DIR__) . '/app/services/public_search.php',
);
$progressiveSource = (string) file_get_contents(
    dirname(__DIR__) . '/app/services/public_search_progressive.php',
);

public_search_authorization_assert(
    substr_count(
        $compatibilitySource,
        'public_search_gallery_visible_to_current_visitor(',
    ) >= 3
        && str_contains(
            $compatibilitySource,
            'public_search_image_visible_to_current_visitor($row, $gallery, $anonymousPreview)',
        ),
    'Compatibility public search must revalidate gallery and image metadata with visitor-aware service policy.',
);
public_search_authorization_assert(
    php_source_contains(
        $progressiveSource,
        'public_search_gallery_visible_to_current_visitor($gallery, $anonymousPreview)',
    )
        && php_source_contains(
            $progressiveSource,
            'public_search_image_visible_to_current_visitor($row, $gallery, $anonymousPreview)',
        )
        && php_source_contains(
            $progressiveSource,
            'public_search_model_gallery_tag_name_rows($authorizedGalleryIds, tag_media_type_schema_state())',
        )
        && php_source_contains(
            $progressiveSource,
            'public_search_model_image_tag_name_rows($authorizedImageIds, tag_media_type_schema_state())',
        ),
    'Progressive search hydration must authorize before enriching protected gallery/image metadata.',
);
$galleryAuthorizationOffset = strpos(
    $progressiveSource,
    'public_search_gallery_visible_to_current_visitor($gallery, $anonymousPreview)',
);
$galleryTagReadOffset = strpos(
    $progressiveSource,
    'public_search_model_gallery_tag_name_rows(',
);
$imageAuthorizationOffset = strpos(
    $progressiveSource,
    'public_search_image_visible_to_current_visitor($row, $gallery, $anonymousPreview)',
);
$imageTagReadOffset = strpos(
    $progressiveSource,
    'public_search_model_image_tag_name_rows(',
);
public_search_authorization_assert(
    is_int($galleryAuthorizationOffset)
        && is_int($galleryTagReadOffset)
        && $galleryAuthorizationOffset < $galleryTagReadOffset
        && is_int($imageAuthorizationOffset)
        && is_int($imageTagReadOffset)
        && $imageAuthorizationOffset < $imageTagReadOffset,
    'Progressive hydration must authorize each visitor-visible gallery/image set before querying its tag enrichment.',
);

echo "public_search_authorization_contract_test: ok\n";
