<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: docs/performance/issue_404_baseline.md
Module Type: Performance evidence
Purpose: Preserve source-qualified baseline observations for issue 404.
Responsibilities: Distinguish measured cohorts, paired evidence and limitations.
Author: Rudolf Klusal
License: MIT License (see LICENSE file in repository)
-->

<a id="gallery-request-optimization-baseline"></a>
<a id="cohorts-and-method"></a>
<a id="p1-page-thumbnail-preload"></a>
<a id="separate-production-observations"></a>
<a id="retained-and-rejected-evidence"></a>

# Gallery request performance evidence

Smart HTML and Lightbox use the existing bounded
`thumbnail_bundles_preload()` after authorized pagination and before card
rendering. Preserve existing source identity, authorization, renderer formats
and collision/refusal behavior. No alternative cache, route or SQL owner.

Use [the controlled loopback procedure](gallery-http-comparison.md) for a
comparable source-qualified measurement. Keep session cohorts separate,
retain source/arm, exact raw observations and markup proof without credentials
or complete private exports. Compare paired controls; a separately sampled
production result or an unmatched source SHA does not establish a speedup.
[Exact #404 measurements and rejected alternatives](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/issue_404_baseline.md).
