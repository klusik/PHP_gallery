<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: docs/performance/route-path-context.md
Module Type: Rejected Performance Experiment Reference
Purpose: Preserve negative evidence for a removed public route-path memo.
Responsibilities: Record source cohorts, paired timings, compatibility failure and retained regressions.
Author: Rudolf Klusal
License: MIT License (see LICENSE file in repository)
-->

<a id="rejected-immediately-preceding-public-image-route-memo"></a>

# Public image route-path ownership

image_public_route_path() computes from current image/gallery fields and
canonical fallback precedence on each call. Keep mounted URL/rewrite, preview
audience, revision and authorization with their existing owners. Thumbnail
batch URL construction and schema observation remain independent.
[Rejected memo and original paired evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/route-path-context.md).

In `public_media_url_rewrite_test.php`, check repeated inputs, intervening
images and same-ID changes to image `url_slug`/`filename` and gallery
`url_path`/`slug`/`folder_path`/`title`. Preserve fallback precedence and
missing/null/empty filenames. Locale tests use `setlocale(LC_CTYPE, '0')`,
restore the original and compare an alternate installed locale against
`slugify()`. No alternate installed locale emits a real SKIP, which cannot qualify a mandatory focused
child as PASS. Host/mount/rewrite/preview/revision matrices remain strict.
`gallery_public_paths_test.php` retains Czech/Unicode/entity normalization
coverage, and the existing runtime environment fixture covers installed
Unicode/ASCII capabilities. No new Normalizer-availability injection is claimed.
