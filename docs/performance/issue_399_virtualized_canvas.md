# Photos metadata ordering and retries

<a id="decoded-thumbnail-cache-capacity-experiment"></a>
<a id="frozen-primary-comparison-and-archived-readout"></a>
<a id="g4-adoption-gate-outcome"></a>
<a id="winapp-virtualized-tk-canvas-comparison-historical"></a>

## Current Photos metadata-order cache

The cache improves same-session reopening. Cold newest-first still needs a
complete ordered scan, and metadata grants no access to image bytes.

Photos metadata ordering has a separate in-memory, current-session cache of
complete metadata only: at most four galleries and 10,000 rows total, with
freshness measured from the start of the complete fetch using
`PHOTO_CACHE_FRESH_SECONDS` (60 seconds). Reopening can show the cached order
immediately while the normal full refresh runs. This cache holds no image bytes
or decoded-image pool and never grants or renews binary-media proof; proof
identities and TTLs are unchanged. A RAM thumbnail hit is checked before a
background proof refresh, a pending disk read does not suppress that RAM hit,
and a late binary response cannot replace the currently matching image. A RAM miss, including an evicted or expired entry needing proof, still waits for catalogue reconciliation before disk or network fallback. Renewal,
workspace close, and HTTP 401/403/404 clear the metadata cache. An interrupted
ordinary refresh may retain an older unexpired complete snapshot; expired order
is not shown. The first newest-first open without a complete current-session
snapshot still needs the full serial ascending API read: the disk tree cache has
no photo IDs or titles, and the server exposes no reverse cursor. This does not
claim to fix the historical cold-open delay or timeout. For a timeout while awaiting response headers on the read with phase `media` and route `app_linking_media`, with no HTTP status, the validated prefix and cursor are retained. One full refresh invocation permits at most one automatic retry, and only when the prior physical completion event is absent or set. If it is unset, the refresh returns the existing error without waiting or scheduling another attempt, preserving the safe cursor for manual Retry. The retry uses the existing per-request timeout; neither that limit nor metadata freshness is extended. Cancellation, authorization failure, or a malformed response discards partial state. HTTP 429 continues through its existing quota/Retry-After path. A cold open still requires the complete ordered scan.


[Original Canvas and decoded-memory experiment evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/issue_399_virtualized_canvas.md)
records the retired renderer comparisons. Use the [current Qt runtime](../WINAPP_GUI_BACKENDS.md) for renderer verification.
