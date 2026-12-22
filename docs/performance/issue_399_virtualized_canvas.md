# WinApp virtualized Tk Canvas comparison (historical)

The [pinned experimental protocol and checkpoint ledger](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/performance/issue_399_virtualized_canvas.md) preserve
the retired Tk commands, workload and raw evidence indexes. The historical
primary matrix used 100/500/2000 photos, 12 pilots, 60 repeated baselines and
120 paired-comparison processes. The 5000-photo/79-page case was a separate
nonblocking stress profile. The [Qt-only runtime](../WINAPP_GUI_BACKENDS.md)
owns current presentation and qualification. The metadata-order section below
records its separate compatibility contract.

## Frozen primary comparison and archived readout

The registered central audit completed **120/120 compare processes** for the
candidate `5e9a050df977dae9423096e4df77864c625b8441` against baseline A
`ab245719ddf65ccba51a83ac10564a795a03dee9` in
[workflow run 44052468689](https://github.com/klusik/PHP_gallery/actions/runs/44052468689).
The run used an EPYC 9V74 host and retained artifact
[14317966343](https://github.com/klusik/PHP_gallery/actions/runs/44052468689/artifacts/14317966343)
(SHA-256 `6d4791dd65bac19b8369972c81882b4637df6c9b031525aa8c3a4060711ea102`).
This records the central audit's completed process set; it does not assert a
performance improvement or physical presentation latency.

The post-run job-summary publication exceeded its 1 MiB limit after the driver
wrote both its complete Markdown summary and concise JSON. The archived
`summary.md` remains the precomputed comparison readout. A diagnostics-only
reader may expose that Markdown from this exact owned artifact; it does not run
benchmark children, recalculate statistics, or qualify its own candidate. The
original full JSON, raw records, and raw events remain in the artifact.

The permanent protocol remains the primary profile: stage `compare`, baseline A
above, extents 100/500/2000, cold/warm caches, and ten matched process pairs per
cell (120 compare children). The earlier one-artifact diagnostics selection and
`diagnostics_only` flag are temporary readout configuration and are not part of
the default protocol. The separate 5000-photo stress remains nonblocking for
this primary comparison.

## G4 adoption gate outcome

The central audit passed all 120 scheduled compare processes. The stored
`scroll100/cold` cell nevertheless violates the adoption guard for both settled
wheel metrics. These are means of per-process p95 observations; the intervals
are the existing paired bootstrap 95% confidence bounds for B − A, with ten
matched process pairs:

| Metric | Optimized control A | Canvas candidate B | Existing paired 95% CI for B − A |
| --- | ---: | ---: | ---: |
| `wheel_slow_settled_p95_ms` | 46.855 ms | 78.149 ms | [22.277, 40.705] ms |
| `wheel_fast_settled_p95_ms` | 26.608 ms | 43.017 ms | [11.994, 22.815] ms |

Both regressions exceed the stated 10 ms and 20% G4 guard. The measured result
remains a **historical G4 NO-GO** for general performance qualification; it is
not reclassified or erased by the later product decision. On 2026-11-17, after
the user's positive desktop scrolling experience, the owner selected Canvas as
the persisted default for new profiles and legacy profiles missing the setting.
Explicit saved False and environment value 0 or an invalid present value retain
the native renderer. This is a product priority decision, not a statistical PASS.
The G4 experiment does not measure physical display latency or establish
accessibility acceptance.

The TeX manuals summarize the current default and native fallback and link to
this historical result; they do not repeat the full statistics table.



## Current Photos metadata-order cache

The metadata-order cache is distinct from the planned decoded-PIL capacity
experiment below. It improves same-session reopening only; it does not provide
a cold newest-first index or authorize image bytes.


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

## Decoded-thumbnail cache capacity experiment

`issue_399_tk_cache_protocol.json` compares two allowlisted treatments on
one exact application SHA, 16 MiB / 256 entries and 256 MiB / 4,096 entries.
Only the in-memory decoded-thumbnail limits vary. Both treatments use the same identity
index. One lazy decoded-PIL LRU is shared within the live Photos session, not a
256 MiB allocation per viewer. Disk-cache and photo-detail quotas, validator
rules and TTL remain unchanged. Session entries survive gallery switches and
clear at workspace/session teardown; a standalone viewer's own cache clears on
close. PhotoImages can still be recreated when bounded Tk slots re-admit
viewport items; a shared PIL hit avoids decode work only when cache proof
remains eligible. Four-bytes-per-pixel accounting is conservative and excludes
allocator, Tk and widget overhead; 256 MiB is a decoded-cache cap, not an RSS
limit.

The [hosted profile](../../TESTING.md#issue-399-decoded-thumbnail-capacity-comparison)
uses one job per renderer, extent and phase. The sweep jobs compare cold and
warm with ten independent matched pairs per regime on one Windows host. Each sweep
verifies the exact distinct photo indices painted into current Tk images down
and back. Warm priming uses the same traversal before remounting with the
retained decoded cache. The separate switch jobs prime a full sweep and then
measure the full original catalogue after returning from a second gallery.
The 21:9 card format lets the native Windows grid represent enough rows for
the whole synthetic catalogue. The viewport and admitted synthetic image
bodies are identical between treatments. The fixture uses verified public
thumbnail batches so the existing steady production batch size participates.
The benchmark covers the framed path at the synthetic media seam, with no
real HTTP or server-side throughput measurement.

The report keeps per-process hits, misses, evictions, decode attempts, Tk
publication p95/p99, CPU and peak working set. The 20,000-event cap and 90-second
child / 2,400-second driver bounds apply. All twelve jobs need complete samples
before there is a full capacity result. The 5,000-photo case remains separate
nonblocking stress. The historical G4 NO-GO applies to the original renderer
comparison. Canvas remains the persisted default within Legacy Tk for a new
or missing renderer setting. Saved False or the environment override can
select native widgets. Hardware presentation and accessibility require their
own evidence.

No TeX manual impact. This hosted benchmark exercises the two existing renderers
and the current cache implementation in disposable processes. The manuals'
product behavior, settings, compatibility and release procedures still apply.
