# Issue #745 prepared-runtime replay

[Issue #745](https://github.com/klusik/PHP_gallery/issues/745) · [Baseline comment](https://github.com/klusik/PHP_gallery/issues/745#issuecomment-8265916424) · [Comparison comment](https://github.com/klusik/PHP_gallery/issues/745#issuecomment-8266352335)

## Provenance

- Prepared candidate `ec5f67ff9023a82a2ec267ea97d10c1ad452c973`, sole parent `837490a08f8c6712b9e2d09e6c1352ea965ddfa0`. The independent review confirmed generated manifest data was the only prepared change from `b769f536bded55c0ad45c16e2751f6ed2d0e46e4`.
- The diagnostic commit `6ff12b5e4c419ea649066c46c8ffe93a7ac21893` has identical `public/assets` Git bytes to the prepared candidate. It uses the #736 fixture with instrumentation and a focused scenario subset. The exact candidate's native qualification runs separately. [Focused diagnostic](https://github.com/klusik/PHP_gallery/actions/runs/53044584937) · [Exact qualification](https://github.com/klusik/PHP_gallery/actions/runs/53044450101).
- Headless Chrome 158.0.8127.88 on hosted Linux x64, recorded at `2026-12-31T21:57:15.933Z` UTC, 1440 × 900. Existing `4032 × 3024` gain-map JPEG, 6,543,171 bytes. Same path selection, previews, 500 ms fades, cache ordering, 3/8 MiB/s link caps and 25 ms emission quantum as the earlier comparison. See `lightbox-interrupt-audit/media.json` in `chromium.zip` for per-scenario parameters. This evidence covers visual continuity and resource ownership in headless mode. Physical HDR luminance is outside its scope.

## Selected results

Each value in the last-selection timing column is one observation per replay. The full matrix and prepared-runtime repeat are independent executions, so small differences include scheduling and body-write quantization. Byte counts describe server body writes.

| Scenario | Before bytes | Prepared-runtime bytes | Byte difference | Last selection to visible original, before → prepared runtime |
|---|---:|---:|---:|---:|
| Near-complete reversal | 18,984,567 | 13,086,342 | −5,898,225 (−31.1%) | 2,415.9 → 366.2 ms |
| Competing preload | 19,629,513 | 13,872,772 | −5,756,741 (−29.3%) | 4,130.9 → 2,364.4 ms |
| Foreground alone | 6,543,171 | 6,543,171 | 0 | 2,399.3 → 2,349.2 ms |
| Retained short tail | — | 19,629,513 | — | 2,480.7 ms, +131.5 ms versus prepared solo |
| 250 ms cold | 31,792,983 | 25,249,812 | −6,543,171 (−20.6%) | 1,049.4 → 1,032.8 ms |
| 250 ms warm | 10,695,465 | 12,373,185 | +1,677,720 (+15.7%) | 199.7 → 183.0 ms |

At 250 ms cold, first-frame median/P95/max was 16.2/82.9/82.9 ms → 16.3/82.8/82.8 ms (eight selections each). The warm replay reused fewer completed HTTP cache entries because it followed its own cold replay. The cold and warm sequence together saved 4,865,451 bytes in the prepared replay. This ordered pair is a fixture result, not a population estimate.

In ready-C, outgoing opacity was 0.342 at the new input and 0.342 at +0.9 ms, then 0.048 in the first frame and retired by the second. C crossed the visibility threshold at +82.9 ms. There were zero early fully opaque outgoing frames and at most two presentation surfaces. The archived filmstrip and trace record the associated layer/source timeline. The near-tail run retained 6,543,171 encoded bytes, with two active transfers maximum. Cache and presentation cleanup counters were zero after close in these replays.

![Prepared replay transfer bytes](transfer-bytes.png)
![Prepared replay foreground latency](foreground-latency.png)

## Reproduction

Run from the root of this evidence branch with Python 3 and Matplotlib installed. This rebuilds the prepared-runtime summary and charts from archived raw input and from the existing joined baseline and full-matrix analysis in `issue-745/matched.json`.

```sh
unzip -q issue-745/prepared-replay/chromium.zip -d /tmp/php-gallery-745-replay
python3 analyze.py /tmp/php-gallery-745-replay/lightbox-interrupt-audit > issue-745/prepared-replay/summary.json
python3 issue-745/prepared-replay/plot.py
```

To re-run Chromium itself, dispatch the registered `browser-performance` profile with `trace:fixture:lightbox_race_browser_test.mjs` at the recorded diagnostic checkout. Verify the dispatched SHA and Chrome version before comparing results. Preserve cold then warm order and retain the transfer ledger with frame events so that body-write counts, cache ownership and observed presentation can be interpreted separately.
