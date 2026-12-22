# WinApp media performance: A1 baseline and measurement handoff

**Author:** Rudolf Klusal  
**Related issue:** #362, stage A1  
**Source reviewed:** `develop` at `1c1e2e9145cd92cb2f0ee731da5655c900d4d3e1` (PHP Gallery 1.0.10, 2026-11-10)  
**Status:** A1 partial execution. Current-source audit and reproducible isolated PHP CLI subcomponent measurements are completed; end-to-end WinApp/API/MariaDB/WEDOS baseline remains **UNKNOWN** and A1 is **NOT COMPLETE**.

**Retirement note (Qt-only):** This is historical A1 evidence, not an active qualification route. The Tk-dependent connected A1 client, HTTP driver and mutation helper were retired; their exact source remains in [the pre-retirement commit](https://github.com/klusik/PHP_gallery/tree/1fdc5105e745e451fbadd598ca03347c2d43b373/tools/perf). The shared seed and the active thumbnail-batch/tree-catalogue provisioner remain available. Current Qt and shared-domain tests own ongoing coverage.

## Historical scope and evidence

The initial source audit and isolated PHP CLI measurements are preserved in
the [A1 historical handoff](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WINAPP_MEDIA_A1_BASELINE.md).
That pinned document holds the audited call paths, workloads T1–T8, warmup
and trial methodology, PHP-only timings, pending instrumentation, test-script
identities, hosted diagnostics, and output/provenance requirements. The
subcomponent evidence separated CLI from client, network, database, UI paint
and real hosting occupancy. It authorizes no runtime deployment, staging or
production load. Check [#362](https://github.com/klusik/PHP_gallery/issues/362)
for the remaining gates before interpreting historical gaps as open or closed.

Apply the current [Qt and shared-domain verification route](../winapp/AGENTS.md#verification-and-packaging)
for ongoing changes. Batch transports, caching and instrumentation retain
authorization, request bounds, fallback compatibility and resource attribution.
No current capacity claim follows from the historical experiments.

## Final verified hosted A1.2 evidence (2026-11-10)

The [dedicated connected WinApp/PHP/MariaDB report](performance/issue_362_a1_connected_20261110.md)
records the exact immutable source SHA
`f308a96739398b40b903fa212bf3cc956e581df2`,
[hosted A1 workflow #42872280320](https://github.com/klusik/PHP_gallery/actions/runs/42872280320)
(**SUCCESS**), [BASIC #42872280542](https://github.com/klusik/PHP_gallery/actions/runs/42872280542)
(**SUCCESS**), independently verified raw evidence, timings,
and all remaining T1–T8 limitations.

In this completed run, the actual 120-thumbnail WinApp cold transport
finished in **8,514.562 ms**; the new client session had **120 warm disk
hits with zero thumbnail GETs**, and the same-session bounded decoded
RAM cache had **120 hits**. The real FIFO Watcher `inventory()` completed
before later preload work in **148.498 ms**. The full 10,001-gallery
legacy traversal is deliberately **BLOCKED** by the unchanged per-IP
rate limiter at 79 of 201 pages (3,950 galleries, actual HTTP 429).
Those are distinct protocol observations; they do not establish
Tk GUI paint or WEDOS worker capacity.

**A1 is PARTIAL, not complete.** The issue checkbox must remain
unchecked. The standalone original 2026-11-10 baseline is unchanged.
No local test, FULL, integration, release, production authorization
change, batch media API or TeX manual update was performed.

## A1.4 actual source-mutation correctness, final qualification

A1.2 and the earlier A1.3 reports above remain historical, immutable
observations. The later complete A1 run [42882790798](https://github.com/klusik/PHP_gallery/actions/runs/42882790798)
at source SHA `69fb9f13668ff6fc97852004382ab84446774311`
finished all **201** legacy pages and **10,001** rows with pacing and
**zero HTTP 429**. Its [BASIC companion](https://github.com/klusik/PHP_gallery/actions/runs/42882790524)
also passed. It is **not** a valid T3 content-correctness pass: the
`issue-362-a1-client-mutate.json` raw fixture showed
`replacement_network=0`, `replacement_source=disk`, and missing
before/after thumbnail ETags after replacing a real photograph. The old
assertions did not compare the body to the current server response.

A1.4 removes that false-positive acceptance, without changing the
shared-hosting rate limiter or disabling photo caching. The PHP native
media catalogue now tries the same original display fallback as the
authorized thumbnail route, but obtains a strong validator **only**
through its existing 128 KiB per-file hashing budget. Oversized
originals keep no catalogue ETag. The public WinApp preserves latest
authorized descriptor epochs, rejects old/deleted descriptors, and
requires an actual authorized conditional binary revalidation when a
new page has no content validator. Confirmed same-page bodies retain
their normal cached reuse. The native viewer scopes decoded pixels and
already-mounted `PhotoImage` tiles to those same metadata epochs.

The owned scanner mutation fixture now covers a small replaced original
with strong ETag, a deliberately oversized replaced original without
a metadata ETag, independently fetched SHA-256 and decoded pixels,
unchanged-photo cache retention, cross-page and cross-session
revalidation, an actual newly added photo and a deleted photo whose
old descriptor must be refused. The disposable router also tests HTML
502/503 in addition to prior JSON faults. The existing Windows native
suite is supplemented with a real Tk tile-refresh regression. No
duplicate T6 stress method or additional one-off workflow was added.

Full baseline metrics, hosted source provenance, explicit measurement
boundaries, and A2/B1/C1/C2 gates are in
[the A1.4 final technical report](performance/issue_362_a1_final_20261110.md).
The final issue #362 comment links the subsequently qualified exact-SHA
GitHub Actions runs and raw artifacts. Completion requires their
independent verification; a green job without matching content
assertions never suffices. Older results above are not retroactively
relabeled as measurements of the repaired code.

**No TeX manual impact:** only internal cache validity, private
authorization-proof bookkeeping, and disposable CI measurements change.
The public API-key surface, user-visible flows, setup, translations,
administrator procedures, and documented TeX commands do not change.
