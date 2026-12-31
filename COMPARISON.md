# Post-implementation evidence for #743

[Original baseline comment](https://github.com/klusik/PHP_gallery/issues/743#issuecomment-8265078625) · [PR #744](https://github.com/klusik/PHP_gallery/pull/744)

## Source identity and observations

| Measurement | Checkout and UTC | Evidence |
|---|---|---|
| Baseline production | `f56abae9766a1773392d0dcfb3e3119b4efb0630` | [Stock run](https://github.com/klusik/PHP_gallery/actions/runs/53032935655) |
| Baseline visual/cadence | `39e854326732dfb9c4ad660820f1fa9eca02be54` · 2026-12-31T20:30:25Z | [Run](https://github.com/klusik/PHP_gallery/actions/runs/53033435077) |
| Baseline ready-C control | `a71edb657338122ed435c8febcfc9e8d6463ae60` · 2026-12-31T20:32:59Z | [Run](https://github.com/klusik/PHP_gallery/actions/runs/53033891932) |
| RED regression on baseline app bytes | `74b24d8c9b03a7a717eea9f3cd598f197fcd4ca9` · 2026-12-31T20:49:47Z | [Run](https://github.com/klusik/PHP_gallery/actions/runs/53036130059) |
| GREEN visual/cadence and permanent regression | App `d6ee76ab37c03417812abb1a62413e3e5667d881`, fixture `546c0af373137017d7c91afa49403492ba7b9d4e` · 2026-12-31T20:59:00Z | [Run](https://github.com/klusik/PHP_gallery/actions/runs/53037122857) |
| Final source and focused GREEN regression | App `ac056b360fc7a1f064da121d9425b880401a7d4c`, fixture `b88f40c659a6da07732ebc5c809852cbe8c3297d` · 2026-12-31T21:00:30Z | [Run](https://github.com/klusik/PHP_gallery/actions/runs/53037431319) |

The visual/cadence comparison used Linux x64 hosted `ubuntu-24.04`, Chrome `158.0.8127.88`, 1440 × 900 viewport, the same native F input and app arrow events, the same HDR originals and SDR previews, same cold/warm HTTP cache setup, same 1,000 ms visual and 500 ms cadence fades, and same shared 8 MiB/s–40 ms and 3 MiB/s–100 ms body profiles. The final source adjustment concerns exit from F and its photo-open reporting. Its focused replay includes the permanent native-exit regression, ready-C, reversal, and a held C original. The eight cadence cells use the earlier comparison SHA and deliberately avoid a third repetition of the whole matrix.

The new manual intent retains the live stage and opaque native backing at the currently computed opacity. Reversal animates from this sampled value. A third target can prepare immediately. Once ready, a short proportional leg lowers the upper slot's contribution to 0.02 and lets the newest decoded node reuse that slot over the same backing. Promotion keeps the active opacity curve and adopts the exact original. The latest generation decides commit and clears the old backing on completion, close or mode change. The fallback keeps the existing immediate preview swap. The resource/preload limits and policies are unchanged.

## Visual continuity

![Baseline and retargeted opacity](opacity-before-after.png)

These samples count fully opaque old-stage contributions in the first two rAF observations after the interrupt. The reverse row includes the originally abrupt A snap even though A is the requested destination. A later smooth reversal reaching full A is expected. Opacity values are computed source contribution. SDR screenshots and gain-map carrier identity leave physical HDR luminance unmeasured.

| Case | Baseline opacity before → after | Post-change before → after | Old source fully opaque in first two frames |
|---|---:|---:|---:|
| A → B → C, both originals ready | 0.273 → 1.000 | 0.294 → 0.294 | 2 → 0 |
| A → B → C, forward replay | 0.295 → 1.000 | 0.317 → 0.317 | 2 → 0 |
| A → B → A | 0.273 → 1.000 | 0.317 → 0.317 | 2 → 0 |
| C original held, C preview available | 0.318 → 1.000 | 0.318 → 0.318 | 2 → 0 |
| Interrupt B preview → B original promotion | 0.295 → 1.000 | 0.318 → 0.318 | 0 → 0 |
| Original adopts the incoming B preview, then C interrupts | 0.294 → 1.000 | 0.252 → 0.252 | 2 → 0 |

Across the six controlled interruptions, the median/P95/max synchronous opacity jump was **+0.706/+0.727/+0.727 [6] → 0/0/0 [6]**. The first-two-frame opaque old-source total was **10 → 0**. All six controlled active blends were interrupted in each revision.

- **Ready C:** baseline +5.9 ms A was 1.000, with A remaining 1.000 at +16.0 and +32.7 ms. C was first observable at +99.3 ms. Post-change A remained 0.294 in the input task and reached 0.030 on the first frame; by the second frame the stage contained C over the kept B backing. C reached the source-contribution threshold at +82.7 ms, **−16.6 ms / −16.7% [1]**.
- **Reverse:** post-change A was 0.317 in the input task and approximately 0.326 and 0.339 in the next two samples. A already contributed before the input. The first sampled frame with the selected photo was +16.0 ms, versus +16.2 ms in the baseline. A reached full opacity through the reversal curve.
- **Promotion:** the same-photo SDR preview disposed by the input no longer jumps to opacity 1 in the input task. The next ready preview switches in the first observed frame; original promotion remains a fade. When C’s original is released after C's preview installation, it can replace the preview during the new fade. This controlled release is tied to installation, so earlier installation changes the wall-clock instant at which the fixture releases the response.
- **Native representation adoption:** the B original takes over the running cover without resetting the outgoing opacity before the next navigation. The permanent fixture checks exact node and animation identity. The comparison graph uses the same sampling procedure as the baseline, and retained PNGs are SDR checkpoints around the input.

## Cadence and transfer regression controls

Timing cells are **median/P95/max [n]** in ms. A first-frame sample starts at the same 5% visual-contribution threshold used in the audit. Samples stop at supersession. Each cadence/cache cell is one replay with the listed input/promotion observations, rather than a population estimate. Starts/completes/aborts count server-side original transfers, with bytes counting body writes. An interrupted fade in this table means an active two-layer blend with the outgoing stage below 1 at the next input. Different completion order can move that count without changing navigation count.

| Scenario | First frame before → after | Median Δ | Promotion before → after | Median Δ | Stop to full before → after [1] |
|---|---|---:|---|---:|---:|
| 250-cold | 16.3/116.3/116.3 [8] → 16.2/82.9/82.9 [8] | -0.1 (-0.6%) | 1033.2/1033.2/1033.2 [1] → 1033.3/1033.3/1033.3 [1] | +0.1 (+0.0%) | 1049.7 → 1049.4 |
| 250-warm | 16.4/82.9/82.9 [8] → 16.2/83.0/83.0 [8] | -0.1 (-0.6%) | 191.7/200.0/200.0 [2] → 183.3/183.4/183.4 [2] | -8.3 (-4.3%) | 216.3 → 199.7 |
| 50-cold | 16.3/16.4/16.4 [15] → 16.3/16.4/16.4 [15] | +0.0 (+0.0%) | 2383.2/2383.2/2383.2 [1] → 2383.2/2383.2/2383.2 [1] | +0.0 (+0.0%) | 2399.6 → 2399.5 |
| 50-warm | 16.4/16.5/16.5 [15] → 16.3/16.5/16.5 [15] | -0.1 (-0.6%) | 199.9/199.9/199.9 [1] → 200.0/200.0/200.0 [1] | +0.1 (+0.1%) | 208.5 → 206.0 |
| 250-reverse | 16.2/82.8/82.8 [10] → 16.2/82.9/82.9 [10] | +0.0 (+0.0%) | 2383.3/2383.3/2383.3 [1] → 2366.5/2366.5/2366.5 [1] | -16.8 (-0.7%) | 2399.7 → 2382.7 |
| 1000-cold | 16.2/66.1/66.1 [4] → 16.2/82.8/82.8 [4] | +0.0 (+0.0%) | 1049.9/1049.9/1049.9 [1] → 1000.0/1000.0/1000.0 [2] | -50.0 (-4.8%) | 1066.0 → 1016.1 |
| 3000-cold | 149.8/149.9/149.9 [3] → 149.5/166.2/166.2 [3] | -0.3 (-0.2%) | 949.9/949.9/949.9 [1] → 933.2/933.2/933.2 [1] | -16.7 (-1.8%) | 149.8 → 149.5 |
| 3000-warm | 149.6/149.7/149.7 [3] → 149.6/149.8/149.8 [3] | +0.0 (+0.0%) | 116.7/116.7/116.7 [1] → 100.0/100.0/100.0 [1] | -16.7 (-14.3%) | 149.7 → 149.8 |

| Scenario | Original body B before → after | Δ body B | Starts/complete/abort before → after | Duplicate attempts before → after | Interrupted fades before → after |
|---|---:|---:|---:|---:|---:|
| 250-cold | 32,002,698 → 31,792,983 | -209,715 (-0.7%) | 10/3/7 → 10/3/7 | 1 → 1 | 1 → 1 |
| 250-warm | 10,276,035 → 10,695,465 | +419,430 (+4.1%) | 6/0/6 → 6/0/6 | 0 → 0 | 2 → 2 |
| 50-cold | 19,629,513 → 19,629,513 | +0 (+0.0%) | 18/3/15 → 18/3/15 | 5 → 5 | 0 → 0 |
| 50-warm | 0 → 0 | +0 | 14/0/14 → 14/0/14 | 4 → 4 | 1 → 1 |
| 250-reverse | 23,954,878 → 23,876,235 | -78,643 (-0.3%) | 12/3/9 → 12/3/9 | 5 → 5 | 1 → 1 |
| 1000-cold | 32,715,855 → 32,715,855 | +0 (+0.0%) | 5/5/0 → 5/5/0 | 0 → 0 | 0 → 3 |
| 3000-cold | 26,172,684 → 26,172,684 | +0 (+0.0%) | 4/4/0 → 4/4/0 | 0 → 0 | 0 → 0 |
| 3000-warm | 0 → 0 | +0 | 0/0/0 → 0/0/0 | 0 → 0 | 0 → 0 |

The paired cadence cells stayed at **12 cache entries**, **2 presentation surfaces** and **361,372,617 B** peak estimated retained bytes against a **402,653,184 B** budget. Close drained fetches, preloads, decoded cache and both presentation slots in every case. Maximum active original transfers stayed at **0–2** per cell. The 250 ms cold body-byte delta was one 209,715 B chunk; 250 ms warm gained two chunks with identical start/complete/abort counts. Small timing and transfer differences are descriptive at this sample size. The 1 s cold cell registered three actual interruptions instead of zero because samples met the active-opacity criterion before the next input; one more selected original reached the visibility threshold. Its first-frame P95 grew by one frame, while the median stayed stable. The faster and slower rates stayed near a one-frame median for initial response. Direct-ready behavior, two-surface and decoded resource bounds remained intact.

## Regression and limitations

RED reproduced **0.294415 → 1.000** on unchanged baseline app bytes. The deterministic Chromium fixture now checks forward retargeting, explicit reversal, repeat, the first two frame samples, stage/metadata ownership, mid-fade original adoption, S entry and stop, F exit and photo-open, and close/reopen. The adaptive and stock fixture assertions remain in place for preview-to-preview, held transfers, original adoption, Off, reduced motion and slideshow composition. An independent Sol High review on the final source reproduced the additional earlier F-exit telemetry defect and verified both SDR and HDR exit cases on a supplemental Chromium 156 loopback test. Hosted Chrome 158 provides the primary visual and regression evidence. Neither headless renderer measures physical HDR luminance, nor do fixed-share loopback profiles model real HTTP/2 or HTTP/3 prioritization. Mixed-aspect geometry outside the existing browser fixture remains a device validation item.

[Comparison raw timelines, filmstrip PNGs and #736 trace](comparison.zip) · [Focused final timelines](post-final.zip) · [Computed opacity samples](opacity-comparison.json) · [Cadence summary](comparison-summary.json)
