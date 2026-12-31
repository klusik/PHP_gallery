## Full/HDR transfer comparison

[Baseline comment](https://github.com/klusik/PHP_gallery/issues/745#issuecomment-8265916424) · [PR #746](https://github.com/klusik/PHP_gallery/pull/746)

| Measurement | Checkout / scope | UTC and evidence |
|---|---|---|
| Protected baseline | `837490a08f8c6712b9e2d09e6c1352ea965ddfa0` | 2026-12-31T21:24:57Z protected publication |
| Baseline controlled replay | `8252accd39324e62a0b5cf95b706a7ff0372be7c`; identical lightbox bytes to protected baseline | 2026-12-31T21:36:45Z · [run 53042134613](https://github.com/klusik/PHP_gallery/actions/runs/53042134613) |
| Baseline cadence | `d6ee76ab37c03417812abb1a62413e3e5667d881` app, `546c0af373137017d7c91afa49403492ba7b9d4e` fixture | 2026-12-31T20:59:00Z · [#743 cadence](https://github.com/klusik/PHP_gallery/actions/runs/53037122857) |
| Earlier GREEN checkpoint | `159cf4ba4bba715bebff6ca9adb31f71a98256d3` diagnostic | [run 53042631987](https://github.com/klusik/PHP_gallery/actions/runs/53042631987) |
| Comparative GREEN | `e54fbbada16ad43eef9acb79c27923cecef0a4db` diagnostic; restart suppression present | 2026-12-31T21:45:13Z · [run 53043036802](https://github.com/klusik/PHP_gallery/actions/runs/53043036802) |
| Source checkpoint | `5634df2c6f9089d0c80f3b6efe52d07f22863e84` | Supersedes the comparison code for prior-card attribution, cached-target suppression and exact-entry cleanup. |
| Reviewed candidate | `b769f536bded55c0ad45c16e2751f6ed2d0e46e4` | Adds the BASIC declaration correction, with no runtime difference from the reviewed source checkpoint. |

The primary comparison uses Chrome 158.0.8127.88 on hosted Linux x64, 1440 × 900 viewport, the existing gain-map JPEG of 6,543,171 bytes (4032 × 3024), HDR media URLs and SDR previews. Controlled cases use the 234,656-byte preview (1008 × 756). Cadence preserves the #743 small preview, 500 ms manual fades and cold/warm HTTP cache protocol. The shared body cap is 3 or 8 MiB/s, with 100 or 40 ms simulated minimum response delay and 25 ms emission quanta. Solo disables Full speculation with the fixture's slow connection policy and keeps a ready preview. “Visible” is the first rAF sample above the same 5% source contribution threshold used by #743. Input/viewport sampling plus screenshots check continuity and ownership. They do not measure display HDR luminance or real HTTP/2 or HTTP/3 stream priorities.

A synchronous exact-entry lease bridges reselection across navigation generation cancellation, including when a no-store response is already decoding. A different original requiring network bytes aborts costly competing speculative Fetch work. Its canceled speculative URL can be selected immediately, while redundant speculation is suppressed for the same selected intent. An immediately adjacent, fresh response can finish with at most 768 KiB left if the remaining bytes do not exceed the bytes already received and its total fits the existing encoded budget. A qualifying relinquished transfer finishes encoded when unselected; a return adopts its pending response or decodes those bytes exactly once. Unknown or invalid length, out-of-window ownership and cache privacy prevent this retention. Encoded expiry uses both Age and apparent age from Date, then the lifecycle's monotonic clock. The queue retains its one speculative original slot and its existing memory caps. A request-start Fetch priority hint does not change the transport priority of a running request.

![Original bytes before and after](transfer-bytes.png)
![Last selection to first visible original](foreground-latency.png)

Bytes below come from server body writes. Repeated prefix bytes are overlap with earlier attempts for the exact URL, which restart at byte zero. An unshown completed response may remain useful in the same window or a later warm HTTP replay. Aborted payload is measured work that failed to produce a reusable body.

| Scenario | Started/completed/aborted | Body B | Δ B | Aborted B | Post-departure B | Exact-URL repeats | Re-sent prefix B |
|---|---:|---:|---:|---:|---:|---:|---:|
| near-complete-reverse | 4/2/2 → 3/2/1 | 18,984,567 → 13,086,342 | -5,898,225 (-31.1%) | 5,898,225 → 0 | 6,543,171 → 6,621,814 | 2 → 1 | 5,898,225 → 0 |
| preload-overlap | 3/3/0 → 3/2/1 | 19,629,513 → 13,794,129 | -5,835,384 (-29.7%) | 0 → 707,787 | 0 → 0 | 0 → 0 | 0 → 0 |
| foreground-solo | 1/1/0 → 1/1/0 | 6,543,171 → 6,543,171 | +0 (+0.0%) | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 |
| 250-cold | 10/3/7 → 9/2/7 | 31,792,983 → 25,040,097 | -6,752,886 (-21.2%) | 12,163,470 → 11,953,755 | 6,543,171 → 209,715 | 1 → 0 | 1,887,435 → 0 |
| 250-warm | 6/0/6 → 7/0/7 | 10,695,465 → 11,953,755 | +1,258,290 (+11.8%) | 10,695,465 → 11,953,755 | 419,430 → 209,715 | 0 → 0 | 0 → 0 |
| 50-cold | 18/3/15 → 18/3/15 | 19,629,513 → 19,629,513 | +0 (+0.0%) | 0 → 0 | 6,543,171 → 6,543,171 | 5 → 5 | 0 → 0 |
| 50-warm | 14/0/14 → 14/0/14 | 0 → 0 | +0 | 0 → 0 | 0 → 0 | 4 → 4 | 0 → 0 |
| 250-reverse | 12/3/9 → 11/2/9 | 23,876,235 → 17,411,707 | -6,464,528 (-27.1%) | 4,246,722 → 4,325,365 | 6,543,171 → 78,643 | 5 → 4 | 2,280,647 → 1,887,432 |
| 1000-cold | 5/5/0 → 5/5/0 | 32,715,855 → 32,715,855 | +0 (+0.0%) | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 |
| 3000-cold | 4/4/0 → 4/4/0 | 26,172,684 → 26,172,684 | +0 (+0.0%) | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 |
| 3000-warm | 0/0/0 → 0/0/0 | 0 → 0 | +0 | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 |
| nearby-tail-overlap | — → 3/3/0 | — → 19,629,513 | — | — → 0 | — → 644,946 | — → 0 | — → 0 |

Latencies use median/P95/max [n] where multiple input events qualified. Last-selection latency is one timed result per cell. Warm and cold cells are ordered replays, rather than independent randomized samples. Cache lookup totals include previews and exact in-memory joins, so they are not HTTP hit rates.

| Scenario | Navigation → first frame | Preview → original | Selected first body | Last selection → original [1] | Full direct hit | Cache hits/lookups |
|---|---|---|---|---:|---:|---:|
| near-complete-reverse | 16.0/99.3/99.3 [3] → 15.8/99.2/99.2 [3] | 2399.9/2399.9/2399.9 [1] → 349.9/349.9/349.9 [1] | 108.3/112.9/112.9 [2] → 52.1/104.1/104.1 [2] | 2415.9 → 365.7 | 0/3 → 0/3 | 3/8 → 4/8 |
| preload-overlap | 64.4/64.4/64.4 [1] → 80.7/80.7/80.7 [1] | 4066.5/4066.5/4066.5 [1] → 2283.2/2283.2/2283.2 [1] | 109.7/109.7/109.7 [1] → 110.6/110.6/110.6 [1] | 4130.9 → 2363.9 | 0/1 → 0/1 | 1/4 → 1/4 |
| foreground-solo | 82.7/82.7/82.7 [1] → 82.6/82.6/82.6 [1] | 2316.6/2316.6/2316.6 [1] → 2266.5/2266.5/2266.5 [1] | 127.3/127.3/127.3 [1] → 104.2/104.2/104.2 [1] | 2399.3 → 2349.1 | 0/1 → 0/1 | 1/4 → 1/4 |
| 250-cold | 16.2/82.9/82.9 [8] → 16.2/66.2/66.2 [8] | 1033.3/1033.3/1033.3 [1] → 966.6/966.6/966.6 [1] | 59.4/64.5/64.5 [8] → 56.8/61.5/61.5 [8] | 1049.4 → 982.5 | 0/8 → 0/8 | 8/18 → 8/18 |
| 250-warm | 16.2/83.0/83.0 [8] → 16.1/66.3/66.3 [8] | 183.3/183.4/183.4 [2] → 183.2/183.2/183.2 [1] | 53.2/63.2/63.2 [6] → 57.2/59.0/59.0 [7] | 199.7 → 198.0 | 0/8 → 0/8 | 8/18 → 8/18 |
| 50-cold | 16.3/16.4/16.4 [15] → 16.2/16.3/16.3 [15] | 2383.2/2383.2/2383.2 [1] → 2383.2/2383.2/2383.2 [1] | 107.9/107.9/107.9 [1] → 117.7/117.7/117.7 [1] | 2399.5 → 2399.5 | 0/16 → 0/16 | 16/34 → 16/34 |
| 50-warm | 16.3/16.5/16.5 [15] → 16.3/16.4/16.4 [15] | 200.0/200.0/200.0 [1] → 166.6/166.6/166.6 [1] | — → — | 206.0 → 183.0 | 0/16 → 0/16 | 16/34 → 16/34 |
| 250-reverse | 16.2/82.9/82.9 [10] → 16.1/66.2/66.2 [10] | 2366.5/2366.5/2366.5 [1] → 2383.3/2383.3/2383.3 [1] | 112.0/114.8/114.8 [10] → 112.6/124.6/124.6 [10] | 2382.7 → 2399.2 | 0/10 → 0/10 | 10/22 → 10/22 |
| 1000-cold | 16.2/82.8/82.8 [4] → 16.1/66.2/66.2 [4] | 1000.0/1000.0/1000.0 [2] → 966.6/999.9/999.9 [4] | 52.3/52.9/52.9 [4] → 52.3/53.9/53.9 [4] | 1016.1 → 1016.1 | 0/4 → 0/4 | 4/10 → 4/10 |
| 3000-cold | 149.5/166.2/166.2 [3] → 116.5/133.0/133.0 [3] | 933.2/933.2/933.2 [1] → 900.0/900.0/900.0 [1] | 53.0/53.0/53.0 [1] → 53.0/53.0/53.0 [1] | 149.5 → 116.5 | 2/3 → 2/3 | 3/6 → 3/6 |
| 3000-warm | 149.6/149.8/149.8 [3] → 116.3/116.5/116.5 [3] | 100.0/100.0/100.0 [1] → 33.3/33.3/33.3 [1] | — → — | 149.8 → 116.3 | 2/3 → 2/3 | 3/6 → 3/6 |
| nearby-tail-overlap | — → 48.5/82.8/82.8 [2] | — → 2433.2/2433.2/2433.2 [1] | — → 110.4/117.5/117.5 [2] | — → 2447.4 | — → 0/2 | — → 2/6 |

| Scenario | Unshown body B | Completed native decodes | Unshown native decodes | Peak transfers | Peak estimated B | Peak encoded B |
|---|---:|---:|---:|---:|---:|---:|
| near-complete-reverse | 6,543,171 → 6,543,171 | 3 → 3 | 1 → 1 | 2 → 2 | 388,460,745 → 388,460,745 | 0 → 0 |
| preload-overlap | 13,086,342 → 7,250,958 | 3 → 2 | 2 → 1 | 2 → 2 | 400,540,227 → 378,422,595 | 0 → 0 |
| foreground-solo | 0 → 0 | 1 → 1 | 0 → 0 | 1 → 1 | 296,901,699 → 296,901,699 | 0 → 0 |
| 250-cold | 25,249,812 → 18,496,926 | 3 → 2 | 2 → 1 | 2 → 2 | 361,372,617 → 275,948,355 | 0 → 0 |
| 250-warm | 10,695,465 → 11,953,755 | 3 → 2 | 1 → 1 | 2 → 2 | 361,372,617 → 275,948,355 | 0 → 0 |
| 50-cold | 13,086,342 → 13,086,342 | 3 → 3 | 2 → 2 | 2 → 2 | 361,372,617 → 361,372,617 | 0 → 0 |
| 50-warm | 0 → 0 | 3 → 4 | 2 → 3 | 2 → 2 | 361,372,617 → 361,372,617 | 0 → 0 |
| 250-reverse | 17,333,064 → 10,868,536 | 3 → 2 | 2 → 1 | 2 → 2 | 361,372,617 → 275,948,355 | 0 → 0 |
| 1000-cold | 19,629,513 → 6,543,171 | 5 → 5 | 3 → 1 | 1 → 1 | 361,372,617 → 361,372,617 | 0 → 0 |
| 3000-cold | 6,543,171 → 6,543,171 | 4 → 4 | 1 → 1 | 1 → 1 | 361,372,617 → 361,372,617 | 0 → 0 |
| 3000-warm | 0 → 0 | 4 → 4 | 1 → 1 | 0 → 0 | 361,372,617 → 361,372,617 | 0 → 0 |
| nearby-tail-overlap | — → 13,086,342 | — → 2 | — → 1 | — → 2 | — → 329,651,523 | — → 6,543,171 |

### Interpretation and regression evidence

- **Near-complete reversal:** 5,898,225 previously written bytes were discarded and repeated at baseline. Post-change B kept the same response across B → C → B. The last selection reached visible HDR in **365.7 ms rather than 2,415.9 ms (−2,050.2 ms, −84.9%)**. Total measured body savings were **5.90 MB**. The remaining duplicate *attempt* is a different URL whose first canceled request wrote zero bytes.
- **Sustained preload competition:** the competing B body was released after writing **707,787 B**, and B did not restart speculatively for that selection. Total body traffic fell **5.84 MB** and C reached visible HDR in **2,363.9 ms rather than 4,130.9 ms (−1,767.0 ms, −42.8%)**. Solo controls were 2,399.3 ms baseline and 2,349.1 ms post-change. The active-preemption result was 14.8 ms above its post-change solo control. The cold projection is descriptive, not a population test.
- **Retained competitor:** with a real JPEG tail close to the allowed maximum, C reached full at **2,447.4 ms**, **98.3 ms above** its post-change solo control. B finished encoded at **6,543,171 B**, below the existing **24 MiB** cap. B had no visible selected occurrence in this scenario, so its body is reported as unshown even though a return can reuse it. Retention trades bounded competition for avoiding a discard and repeat when the user reverses.
- **Cadence:** 250 ms cold saved **6.75 MB (−21.2%)** with one fewer start, no byte-prefix repeat, and a stable **16.2 ms** first-frame median. The warm replay wrote **1.26 MB more (+11.8%)** because the preceding optimized cold replay left fewer completed HTTP entries to reuse. Its original after the last input reached the frame threshold faster, and initial frame latency did not rise. The 50 ms slow-profile baseline already canceled most of its abandoned requests before body bytes. The lack of a byte reduction there is expected. The grouped 250 ms reversal replay saved **6.46 MB (−27.1%)**. Useful completed speculation and unshown work are visible separately in the retained data.
- **Continuity (#743):** in ready-C, outgoing opacity was preserved across the new input and the first visible C was **82.7 ms**; the retired source did not return opaque in either early frame. At most **two presentation surfaces** were observed in every replay. The existing presentation pipeline controls preview substitution and HDR composition; no transfer scheduling timer was added to navigation or preview.
- **Deterministic tests:** actual RED behavior was observed in the baseline controls (restarted near-complete B and sustained B/C transfer overlap). Candidate Chromium assertions passed for the exact pending B response, true cancellation of the expensive competitor, no speculative restart, the bounded retained encoded tail and the visual interruption path. Node tests cover the same owner across response streaming and native decode, generation release, expiry, unknown length, no-store, Vary star, distant eviction, existing pressure/cleanup and an encoded body's replacement decode cancellation. An earlier diagnostic infrastructure attempt failed because the progress route was missing; it contributes no measurements.
- **Limits:** only one replay per condition is represented here. The link equal-shares application writes and does not model every deployed server or browser scheduler. Headless output does not establish HDR luminance.

[Baseline raw data](baseline-raw.zip) · [Comparative raw data and trace](comparison-raw.zip) · [Hosted screenshots](https://github.com/klusik/PHP_gallery/actions/runs/53043036802/artifacts/18360719741) · [Matched numeric results and timeline](matched.json) · [Source aggregation](compare.py)
