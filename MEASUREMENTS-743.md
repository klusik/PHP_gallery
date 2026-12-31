## Complete scenario measurements and durable evidence index

This index supplements the [original audit](https://github.com/klusik/PHP_gallery/issues/743#issuecomment-8265078625), [matched comparison](https://github.com/klusik/PHP_gallery/issues/743#issuecomment-8265361796), and [integration evidence](https://github.com/klusik/PHP_gallery/issues/743#issuecomment-8265805532). Those comments retain the exact UTC timestamps, revisions, mode/link parameters, screenshots, opacity findings and limitations. The transfer optimization is separately measured in [#745](https://github.com/klusik/PHP_gallery/issues/745).

| Replay | Unrounded measurements | Raw input and timelines |
|---|---|---|
| Audit | [Summary](https://github.com/klusik/PHP_gallery/blob/a5855c5f42a577afaaa1f56d6ae5b8427503cdd7/summary.json) | [Capture and trace](https://github.com/klusik/PHP_gallery/blob/a5855c5f42a577afaaa1f56d6ae5b8427503cdd7/capture.zip) |
| Audit controls | [Summary](https://github.com/klusik/PHP_gallery/blob/a5855c5f42a577afaaa1f56d6ae5b8427503cdd7/followup-summary.json) | [Control capture](https://github.com/klusik/PHP_gallery/blob/a5855c5f42a577afaaa1f56d6ae5b8427503cdd7/followup.zip) |
| Continuity fix | [Summary](https://github.com/klusik/PHP_gallery/blob/0bb3c41df4ff016f4111c0fb31b73f4eb9d30b25/comparison-summary.json) | [Matched capture](https://github.com/klusik/PHP_gallery/blob/0bb3c41df4ff016f4111c0fb31b73f4eb9d30b25/comparison.zip) |
| Final focus | [Summary](https://github.com/klusik/PHP_gallery/blob/0bb3c41df4ff016f4111c0fb31b73f4eb9d30b25/focused-summary.json) | [Exact runtime replay](https://github.com/klusik/PHP_gallery/blob/0bb3c41df4ff016f4111c0fb31b73f4eb9d30b25/post-final.zip) |

[Original opacity graph](https://github.com/klusik/PHP_gallery/blob/a5855c5f42a577afaaa1f56d6ae5b8427503cdd7/interrupted-opacity.png?raw=true) · [Before/after opacity graph](https://github.com/klusik/PHP_gallery/blob/0bb3c41df4ff016f4111c0fb31b73f4eb9d30b25/opacity-before-after.png?raw=true) · [Opacity sample values](https://github.com/klusik/PHP_gallery/blob/0bb3c41df4ff016f4111c0fb31b73f4eb9d30b25/opacity-comparison.json).

Timing cells use median/P95/max [n] when available. Last-intent timing is one observation per replay. An em dash indicates an unavailable or empty sample. Bytes are application body writes or the indicated memory estimate. The linked raw JSON preserves individual input, presentation, opacity, transfer, decode and resource events with their original precision. An unshown body can still be useful speculation. Cache lookups include preview and pending-flight reuse. The hosted measurements cover browser presentation and do not establish luminance on a physical HDR display.

### Frame and decode timing in ms

| Replay / scenario | Navigation interval | First visible | Full visible | Preview → original | Preview visible | Preview censored count | Last intent → HDR | Native decode | Frame interval | Long tasks |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Audit · `forward` | 449.70/449.70/449.70 [1] | 124.25/149.40/149.40 [2] | 124.25/149.40/149.40 [2] | — | — | 0 | 149.40 | 1.55/1.80/1.80 [2] | 16.70/16.70/16.80 [101] | — |
| Audit · `reverse` | 466.50/466.50/466.50 [1] | 57.75/99.30/99.30 [2] | 57.75/99.30/99.30 [2] | — | — | 0 | 16.20 | 1.70/1.70/1.70 [2] | 16.70/16.70/16.80 [46] | — |
| Audit · `preview` | 433.40/433.40/433.40 [1] | 99.15/99.20/99.20 [2] | 632.45/1,165.70/1,165.70 [2] | 1,066.60/1,066.60/1,066.60 [1] | 1,066.60/1,066.60/1,066.60 [1] | 0 | 1,165.70 | 1.25/1.30/1.30 [2] | 16.70/16.70/16.80 [162] | — |
| Audit · `promotion` | 1,516.90/1,516.90/1,516.90 [1] | 57.90/99.70/99.70 [2] | 649.50/1,166.30/1,166.30 [2] | 591.60/1,066.60/1,066.60 [2] | 591.60/1,066.60/1,066.60 [2] | 0 | 132.70 | 1.30/1.30/1.30 [3] | 16.70/16.80/16.80 [163] | — |
| Audit · `takeover` | 449.90/449.90/449.90 [1] | 116.05/132.80/132.80 [2] | 216.10/299.40/299.40 [2] | 200.10/200.10/200.10 [1] | 200.10/200.10/200.10 [1] | 0 | 132.80 | 1.80/2.00/2.00 [3] | 16.70/16.70/16.80 [100] | — |
| Audit · `250-cold` | 250.00/266.60/266.60 [7] | 16.30/116.30/116.30 [8] | 1,049.70/1,049.70/1,049.70 [1] | 1,033.20/1,033.20/1,033.20 [1] | 233.85/1,033.20/1,033.20 [8] | 7 | 1,049.70 | 120.10/120.60/120.60 [3] | 16.70/16.80/16.80 [321] | — |
| Audit · `250-warm` | 250.00/266.90/266.90 [7] | 16.35/82.90/82.90 [8] | 208.00/216.30/216.30 [2] | 191.65/200.00/200.00 [2] | 225.35/250.50/250.50 [8] | 6 | 216.30 | 88.05/88.30/88.30 [4] | 16.70/16.80/16.80 [166] | — |
| Audit · `50-cold` | 50.00/66.80/66.80 [15] | 16.30/16.40/16.40 [15] | 2,399.60/2,399.60/2,399.60 [1] | 2,383.20/2,383.20/2,383.20 [1] | 33.70/2,383.20/2,383.20 [15] | 14 | 2,399.60 | 88.90/91.20/91.20 [3] | 16.70/16.70/16.80 [501] | — |
| Audit · `50-warm` | 50.00/57.90/57.90 [15] | 16.40/16.50/16.50 [15] | 208.50/208.50/208.50 [1] | 199.90/199.90/199.90 [1] | 33.60/199.90/199.90 [15] | 14 | 208.50 | 88.10/89.30/89.30 [3] | 16.70/16.70/16.80 [106] | — |
| Audit · `250-reverse` | 250.00/266.70/266.70 [9] | 16.20/82.80/82.80 [10] | 2,399.70/2,399.70/2,399.70 [1] | 2,383.30/2,383.30/2,383.30 [1] | 233.70/2,383.30/2,383.30 [10] | 9 | 2,399.70 | 87.60/88.80/88.80 [3] | 16.70/16.70/16.80 [590] | — |
| Audit · `1000-cold` | 999.90/1,000.10/1,000.10 [3] | 16.20/66.10/66.10 [4] | 1,066.00/1,066.00/1,066.00 [1] | 1,049.90/1,049.90/1,049.90 [1] | 983.80/1,049.90/1,049.90 [4] | 3 | 1,066.00 | 88.45/120.20/120.20 [6] | 16.70/16.70/16.80 [346] | — |
| Audit · `3000-cold` | 3,008.10/3,016.30/3,016.30 [2] | 149.80/149.90/149.90 [3] | 149.90/1,032.90/1,032.90 [3] | 949.90/949.90/949.90 [1] | 949.90/949.90/949.90 [1] | 0 | 149.80 | 88.00/120.00/120.00 [4] | 16.70/16.70/66.70 [455] | 78.50/80/80 [2] |
| Audit · `3000-warm` | 3,008.10/3,016.40/3,016.40 [2] | 149.60/149.70/149.70 [3] | 149.70/199.50/199.50 [3] | 116.70/116.70/116.70 [1] | 116.70/116.70/116.70 [1] | 0 | 149.70 | 105.90/123.00/123.00 [4] | 16.70/16.80/66.70 [406] | 78.00/78/78 [2] |
| Audit controls · `ready-c` | 466.40/466.40/466.40 [1] | 99.25/99.30/99.30 [2] | 99.25/99.30/99.30 [2] | — | — | 0 | 99.30 | 1.40/1.40/1.40 [1] | 16.70/16.80/16.80 [101] | — |
| Audit controls · `near-complete-reverse` | 1,016.85/2,001.70/2,001.70 [2] | 15.70/99.50/99.50 [3] | 2,415.60/2,415.60/2,415.60 [1] | 2,399.90/2,399.90/2,399.90 [1] | 1,902.20/2,399.90/2,399.90 [3] | 2 | 2,415.60 | 121.40/121.50/121.50 [3] | 16.70/16.70/16.80 [451] | — |
| Audit controls · `preload-overlap` | — | 64.60/64.60/64.60 [1] | 4,164.40/4,164.40/4,164.40 [1] | 4,099.80/4,099.80/4,099.80 [1] | 4,099.80/4,099.80/4,099.80 [1] | 0 | 4,164.40 | 88.10/90.80/90.80 [3] | 16.70/16.70/16.80 [420] | — |
| Continuity fix · `ready-c` | 449.80/449.80/449.80 [1] | 90.95/99.20/99.20 [2] | 90.95/99.20/99.20 [2] | — | — | 0 | 82.70 | — | 16.70/16.80/16.80 [96] | — |
| Continuity fix · `forward` | 433.20/433.20/433.20 [1] | 91.00/99.30/99.30 [2] | 91.00/99.30/99.30 [2] | — | — | 0 | 82.70 | 2.10/2.10/2.10 [1] | 16.70/16.70/16.80 [94] | — |
| Continuity fix · `reverse` | 433.20/433.20/433.20 [1] | 57.60/99.20/99.20 [2] | 57.60/99.20/99.20 [2] | — | — | 0 | 16.00 | 1.40/1.40/1.40 [1] | 16.70/16.80/16.80 [75] | — |
| Continuity fix · `preview` | 433.20/433.20/433.20 [1] | 90.95/99.20/99.20 [2] | 149.25/199.30/199.30 [2] | 116.60/116.60/116.60 [1] | 116.60/116.60/116.60 [1] | 0 | 199.30 | 1.70/1.70/1.70 [1] | 16.70/16.70/16.80 [94] | — |
| Continuity fix · `promotion` | 1,500.00/1,500.00/1,500.00 [1] | 57.90/99.60/99.60 [2] | 649.55/1,166.20/1,166.20 [2] | 591.65/1,066.60/1,066.60 [2] | 591.65/1,066.60/1,066.60 [2] | 0 | 132.90 | 1.45/1.50/1.50 [2] | 16.70/16.70/16.80 [162] | — |
| Continuity fix · `takeover` | 483.50/483.50/483.50 [1] | 91.15/99.60/99.60 [2] | 191.10/299.50/299.50 [2] | 199.90/199.90/199.90 [1] | 199.90/199.90/199.90 [1] | 0 | 82.70 | 1.95/2.20/2.20 [2] | 16.70/16.80/16.80 [99] | — |
| Continuity fix · `250-cold` | 250/266.90/266.90 [7] | 16.20/82.90/82.90 [8] | 1,049.40/1,049.40/1,049.40 [1] | 1,033.30/1,033.30/1,033.30 [1] | 233.80/1,033.30/1,033.30 [8] | 7 | 1,049.40 | 110.80/111.90/111.90 [3] | 16.70/16.80/16.80 [318] | — |
| Continuity fix · `250-warm` | 250.00/267.00/267.00 [7] | 16.25/83.00/83.00 [8] | 199.50/199.70/199.70 [2] | 183.35/183.40/183.40 [2] | 233.70/250.70/250.70 [8] | 6 | 199.70 | 93.30/93.50/93.50 [3] | 16.70/16.70/16.80 [157] | — |
| Continuity fix · `50-cold` | 50.00/66.80/66.80 [15] | 16.30/16.40/16.40 [15] | 2,399.50/2,399.50/2,399.50 [1] | 2,383.20/2,383.20/2,383.20 [1] | 33.70/2,383.20/2,383.20 [15] | 14 | 2,399.50 | 92.60/92.80/92.80 [3] | 16.70/16.70/16.80 [502] | — |
| Continuity fix · `50-warm` | 50.00/60.40/60.40 [15] | 16.30/16.50/16.50 [15] | 206.00/206.00/206.00 [1] | 200.00/200.00/200.00 [1] | 33.70/200.00/200.00 [15] | 14 | 206.00 | 92.80/93.10/93.10 [3] | 16.70/16.70/16.80 [107] | — |
| Continuity fix · `250-reverse` | 250.00/266.80/266.80 [9] | 16.20/82.90/82.90 [10] | 2,382.70/2,382.70/2,382.70 [1] | 2,366.50/2,366.50/2,366.50 [1] | 233.75/2,366.50/2,366.50 [10] | 9 | 2,382.70 | 93/93.40/93.40 [3] | 16.70/16.70/16.80 [586] | — |
| Continuity fix · `1000-cold` | 1,000.00/1,016.70/1,016.70 [3] | 16.20/82.80/82.80 [4] | 1,016.10/1,016.10/1,016.10 [2] | 999.95/1,000.00/1,000.00 [2] | 991.85/1,000.00/1,000.00 [4] | 2 | 1,016.10 | 92.60/110.20/110.20 [5] | 16.70/16.80/16.80 [331] | — |
| Continuity fix · `3000-cold` | 3,008.25/3,016.60/3,016.60 [2] | 149.50/166.20/166.20 [3] | 166.20/1,016.10/1,016.10 [3] | 933.20/933.20/933.20 [1] | 933.20/933.20/933.20 [1] | 0 | 149.50 | 110.65/112.20/112.20 [4] | 16.70/16.70/83.30 [452] | 82.50/83/83 [2] |
| Continuity fix · `3000-warm` | 3,008.10/3,016.50/3,016.50 [2] | 149.60/149.80/149.80 [3] | 149.80/182.90/182.90 [3] | 100.00/100.00/100.00 [1] | 100.00/100.00/100.00 [1] | 0 | 149.80 | 103.10/121.50/121.50 [4] | 16.70/16.80/66.60 [404] | 82.00/82/82 [2] |
| Final focus · `ready-c` | 433.40/433.40/433.40 [1] | 91.00/99.40/99.40 [2] | 91.00/99.40/99.40 [2] | — | — | 0 | 82.60 | — | 16.70/16.70/16.80 [94] | — |
| Final focus · `reverse` | 433.60/433.60/433.60 [1] | 57.50/99.30/99.30 [2] | 57.50/99.30/99.30 [2] | — | — | 0 | 15.70 | 1.20/1.20/1.20 [1] | 16.70/16.80/16.80 [74] | — |
| Final focus · `preview` | 433.40/433.40/433.40 [1] | 90.85/99.20/99.20 [2] | 149.20/199.20/199.20 [2] | 116.70/116.70/116.70 [1] | 116.70/116.70/116.70 [1] | 0 | 199.20 | 1.50/1.50/1.50 [1] | 16.70/16.70/16.80 [94] | — |

### Transfer timing and outcomes

| Replay / scenario | Selected → request start ms | Selected → first body ms | Started | Completed | Aborted | Repeated URLs | Peak concurrent | HTTP cache hits |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Audit · `forward` | — | — | 0 | 0 | 0 | 0 | 0 | 1 |
| Audit · `reverse` | — | — | 0 | 0 | 0 | 0 | 0 | 1 |
| Audit · `preview` | — | — | 0 | 0 | 0 | 0 | 0 | 1 |
| Audit · `promotion` | — | — | 0 | 0 | 0 | 0 | 0 | 1 |
| Audit · `takeover` | — | — | 0 | 0 | 0 | 0 | 0 | 1 |
| Audit · `250-cold` | 1.99/2.75/2.75 [8] | 55.95/62.99/62.99 [8] | 10 | 3 | 7 | 1 | 2 | 0 |
| Audit · `250-warm` | 2.03/2.98/2.98 [6] | 57.49/66.73/66.73 [6] | 6 | 0 | 6 | 0 | 2 | 4 |
| Audit · `50-cold` | 2.01/2.86/2.86 [16] | 117.62/117.62/117.62 [1] | 18 | 3 | 15 | 5 | 2 | 0 |
| Audit · `50-warm` | 1.74/2.46/2.46 [14] | — | 14 | 0 | 14 | 4 | 2 | 4 |
| Audit · `250-reverse` | 1.86/2.89/2.89 [10] | 107.94/117.64/117.64 [10] | 12 | 3 | 9 | 5 | 2 | 0 |
| Audit · `1000-cold` | 2.44/2.76/2.76 [4] | 52.58/54.62/54.62 [4] | 5 | 5 | 0 | 0 | 1 | 1 |
| Audit · `3000-cold` | 2.80/2.80/2.80 [1] | 54.38/54.38/54.38 [1] | 4 | 4 | 0 | 0 | 1 | 0 |
| Audit · `3000-warm` | — | — | 0 | 0 | 0 | 0 | 0 | 4 |
| Audit controls · `ready-c` | — | — | 0 | 0 | 0 | 0 | 0 | 1 |
| Audit controls · `near-complete-reverse` | 2.27/2.85/2.85 [3] | 114.83/127.62/127.62 [2] | 4 | 2 | 2 | 2 | 2 | 1 |
| Audit controls · `preload-overlap` | 2.55/2.55/2.55 [1] | 110.52/110.52/110.52 [1] | 3 | 3 | 0 | 0 | 2 | 0 |
| Continuity fix · `ready-c` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Continuity fix · `forward` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Continuity fix · `reverse` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Continuity fix · `preview` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Continuity fix · `promotion` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Continuity fix · `takeover` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Continuity fix · `250-cold` | 2.18/3.14/3.14 [8] | 59.37/64.45/64.45 [8] | 10 | 3 | 7 | 1 | 2 | 0 |
| Continuity fix · `250-warm` | 2.09/2.77/2.77 [6] | 53.19/63.20/63.20 [6] | 6 | 0 | 6 | 0 | 2 | 3 |
| Continuity fix · `50-cold` | 1.97/2.77/2.77 [16] | 107.87/107.87/107.87 [1] | 18 | 3 | 15 | 5 | 2 | 0 |
| Continuity fix · `50-warm` | 1.95/2.70/2.70 [14] | — | 14 | 0 | 14 | 4 | 2 | 4 |
| Continuity fix · `250-reverse` | 2.23/3.06/3.06 [10] | 111.96/114.79/114.79 [10] | 12 | 3 | 9 | 5 | 2 | 0 |
| Continuity fix · `1000-cold` | 2.11/3.10/3.10 [4] | 52.26/52.89/52.89 [4] | 5 | 5 | 0 | 0 | 1 | 0 |
| Continuity fix · `3000-cold` | 3.08/3.08/3.08 [1] | 52.98/52.98/52.98 [1] | 4 | 4 | 0 | 0 | 1 | 0 |
| Continuity fix · `3000-warm` | — | — | 0 | 0 | 0 | 0 | 0 | 4 |
| Final focus · `ready-c` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Final focus · `reverse` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |
| Final focus · `preview` | — | — | 0 | 0 | 0 | 0 | 0 | 0 |

### Payload bytes by attribution

| Replay / scenario | Total | After first input | Aborted | After departure | Outside neighbors | Speculative | Unshown | Selected but unshown | Near-complete aborts |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Audit · `forward` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit · `reverse` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit · `preview` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit · `promotion` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit · `takeover` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit · `250-cold` | 32,002,698 | 32,002,698 | 12,373,185 | 6,752,886 | 0 | 6,543,171 | 25,459,527 | 18,916,356 | — |
| Audit · `250-warm` | 10,276,035 | 10,276,035 | 10,276,035 | 209,715 | 0 | 0 | 10,276,035 | 10,276,035 | — |
| Audit · `50-cold` | 19,629,513 | 19,629,513 | 0 | 6,543,171 | 0 | 6,543,171 | 13,086,342 | 6,543,171 | — |
| Audit · `50-warm` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit · `250-reverse` | 23,954,878 | 23,954,878 | 4,325,365 | 6,621,814 | 0 | 6,543,171 | 17,411,707 | 10,868,536 | — |
| Audit · `1000-cold` | 32,715,855 | 32,715,855 | 0 | 0 | 0 | 6,543,171 | 26,172,684 | 19,629,513 | — |
| Audit · `3000-cold` | 26,172,684 | 26,172,684 | 0 | 0 | 0 | 6,543,171 | 6,543,171 | 0 | — |
| Audit · `3000-warm` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit controls · `ready-c` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Audit controls · `near-complete-reverse` | 19,063,210 | 19,063,210 | 5,976,868 | 6,621,814 | 0 | 0 | 6,543,171 | 6,543,171 | 5,976,868 |
| Audit controls · `preload-overlap` | 19,629,513 | 18,921,726 | 0 | 0 | 0 | 13,086,342 | 13,086,342 | 0 | — |
| Continuity fix · `ready-c` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `forward` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `reverse` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `preview` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `promotion` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `takeover` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `250-cold` | 31,792,983 | 31,792,983 | 12,163,470 | 6,543,171 | 0 | 6,543,171 | 25,249,812 | 18,706,641 | — |
| Continuity fix · `250-warm` | 10,695,465 | 10,695,465 | 10,695,465 | 419,430 | 0 | 0 | 10,695,465 | 10,695,465 | — |
| Continuity fix · `50-cold` | 19,629,513 | 19,629,513 | 0 | 6,543,171 | 0 | 6,543,171 | 13,086,342 | 6,543,171 | — |
| Continuity fix · `50-warm` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Continuity fix · `250-reverse` | 23,876,235 | 23,876,235 | 4,246,722 | 6,543,171 | 0 | 6,543,171 | 17,333,064 | 10,789,893 | — |
| Continuity fix · `1000-cold` | 32,715,855 | 32,715,855 | 0 | 0 | 0 | 6,543,171 | 19,629,513 | 13,086,342 | — |
| Continuity fix · `3000-cold` | 26,172,684 | 26,172,684 | 0 | 0 | 0 | 6,543,171 | 6,543,171 | 0 | — |
| Continuity fix · `3000-warm` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Final focus · `ready-c` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Final focus · `reverse` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |
| Final focus · `preview` | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | — |

### Selection, decoding and resource counts

| Replay / scenario | First frame observed | Direct Full | Already ready Full | Full decodes | Unshown Full decodes | Unshown selected Full decodes | Cache hits | Cache misses | Joined active flights | Peak decoded cache entries | Peak presentation surfaces |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Audit · `forward` | 2 | 2 | 1 | 2 | 0 | 0 | 2 | 3 | 0 | 6 | 2 |
| Audit · `reverse` | 2 | 2 | 2 | 2 | 1 | 0 | 1 | 2 | 0 | 6 | 2 |
| Audit · `preview` | 2 | 1 | 1 | 2 | 0 | 0 | 2 | 3 | 0 | 6 | 2 |
| Audit · `promotion` | 2 | 0 | 0 | 3 | 0 | 0 | 2 | 4 | 0 | 6 | 2 |
| Audit · `takeover` | 2 | 1 | 0 | 3 | 0 | 0 | 2 | 4 | 0 | 6 | 2 |
| Audit · `250-cold` | 8 | 0 | 0 | 3 | 2 | 1 | 8 | 10 | 0 | 12 | 2 |
| Audit · `250-warm` | 8 | 0 | 0 | 4 | 1 | 0 | 8 | 10 | 0 | 12 | 2 |
| Audit · `50-cold` | 15 | 0 | 0 | 3 | 2 | 1 | 16 | 18 | 0 | 12 | 2 |
| Audit · `50-warm` | 15 | 0 | 0 | 3 | 2 | 1 | 16 | 18 | 0 | 12 | 2 |
| Audit · `250-reverse` | 10 | 0 | 0 | 3 | 2 | 1 | 10 | 12 | 0 | 12 | 2 |
| Audit · `1000-cold` | 4 | 0 | 0 | 6 | 5 | 4 | 4 | 6 | 0 | 12 | 2 |
| Audit · `3000-cold` | 3 | 2 | 2 | 4 | 1 | 0 | 3 | 3 | 0 | 12 | 2 |
| Audit · `3000-warm` | 3 | 2 | 2 | 4 | 1 | 0 | 3 | 3 | 0 | 12 | 2 |
| Audit controls · `ready-c` | 2 | 2 | 2 | 1 | 0 | 0 | 2 | 2 | 0 | 6 | 2 |
| Audit controls · `near-complete-reverse` | 3 | 0 | 0 | 3 | 1 | 1 | 3 | 5 | 0 | 12 | 2 |
| Audit controls · `preload-overlap` | 1 | 0 | 0 | 3 | 2 | 0 | 1 | 3 | 0 | 12 | 2 |
| Continuity fix · `ready-c` | 2 | 2 | 2 | 0 | 0 | 0 | 2 | 2 | 0 | 6 | 2 |
| Continuity fix · `forward` | 2 | 2 | 1 | 1 | 0 | 0 | 2 | 3 | 0 | 6 | 2 |
| Continuity fix · `reverse` | 2 | 2 | 2 | 1 | 1 | 0 | 1 | 2 | 0 | 6 | 2 |
| Continuity fix · `preview` | 2 | 1 | 1 | 1 | 0 | 0 | 2 | 3 | 0 | 6 | 2 |
| Continuity fix · `promotion` | 2 | 0 | 0 | 2 | 0 | 0 | 2 | 4 | 0 | 6 | 2 |
| Continuity fix · `takeover` | 2 | 1 | 0 | 2 | 0 | 0 | 2 | 4 | 0 | 6 | 2 |
| Continuity fix · `250-cold` | 8 | 0 | 0 | 3 | 2 | 1 | 8 | 10 | 0 | 12 | 2 |
| Continuity fix · `250-warm` | 8 | 0 | 0 | 3 | 1 | 0 | 8 | 10 | 0 | 12 | 2 |
| Continuity fix · `50-cold` | 15 | 0 | 0 | 3 | 2 | 1 | 16 | 18 | 0 | 12 | 2 |
| Continuity fix · `50-warm` | 15 | 0 | 0 | 3 | 2 | 1 | 16 | 18 | 0 | 12 | 2 |
| Continuity fix · `250-reverse` | 10 | 0 | 0 | 3 | 2 | 1 | 10 | 12 | 0 | 12 | 2 |
| Continuity fix · `1000-cold` | 4 | 0 | 0 | 5 | 3 | 2 | 4 | 6 | 0 | 12 | 2 |
| Continuity fix · `3000-cold` | 3 | 2 | 2 | 4 | 1 | 0 | 3 | 3 | 0 | 12 | 2 |
| Continuity fix · `3000-warm` | 3 | 2 | 2 | 4 | 1 | 0 | 3 | 3 | 0 | 12 | 2 |
| Final focus · `ready-c` | 2 | 2 | 2 | 0 | 0 | 0 | 2 | 2 | 0 | 6 | 2 |
| Final focus · `reverse` | 2 | 2 | 2 | 1 | 1 | 0 | 1 | 2 | 0 | 6 | 2 |
| Final focus · `preview` | 2 | 1 | 1 | 1 | 0 | 0 | 2 | 3 | 0 | 6 | 2 |

### Peak resource bytes and cleanup

| Replay / scenario | Peak encoded | Peak estimated retained | Decoded budget | Peak sampled JS heap |
|---|---:|---:|---:|---:|
| Audit · `forward` | 0 | 28,835,464 | 402,653,184 | 62,083,338 |
| Audit · `reverse` | 0 | 28,835,464 | 402,653,184 | 63,056,138 |
| Audit · `preview` | 0 | 28,835,464 | 402,653,184 | 64,729,909 |
| Audit · `promotion` | 0 | 28,835,464 | 402,653,184 | 66,953,740 |
| Audit · `takeover` | 0 | 28,835,464 | 402,653,184 | 4,824,569 |
| Audit · `250-cold` | 0 | 361,372,617 | 402,653,184 | 16,831,549 |
| Audit · `250-warm` | 0 | 361,372,617 | 402,653,184 | 23,044,585 |
| Audit · `50-cold` | 0 | 361,372,617 | 402,653,184 | 13,462,124 |
| Audit · `50-warm` | 0 | 361,372,617 | 402,653,184 | 24,169,310 |
| Audit · `250-reverse` | 0 | 361,372,617 | 402,653,184 | 13,374,336 |
| Audit · `1000-cold` | 0 | 361,372,617 | 402,653,184 | 24,589,533 |
| Audit · `3000-cold` | 0 | 361,372,617 | 402,653,184 | 22,635,184 |
| Audit · `3000-warm` | 0 | 361,372,617 | 402,653,184 | 24,018,626 |
| Audit controls · `ready-c` | 0 | 28,835,500 | 402,653,184 | 62,055,450 |
| Audit controls · `near-complete-reverse` | 0 | 388,460,745 | 402,653,184 | 90,129,969 |
| Audit controls · `preload-overlap` | 0 | 400,540,227 | 402,653,184 | 16,473,690 |
| Continuity fix · `ready-c` | 0 | 28,835,500 | 402,653,184 | 63,281,944 |
| Continuity fix · `forward` | 0 | 29,449,900 | 402,653,184 | 64,530,106 |
| Continuity fix · `reverse` | 0 | 28,835,500 | 402,653,184 | 4,040,398 |
| Continuity fix · `preview` | 0 | 29,449,900 | 402,653,184 | 6,273,748 |
| Continuity fix · `promotion` | 0 | 28,989,100 | 402,653,184 | 6,339,373 |
| Continuity fix · `takeover` | 0 | 29,449,900 | 402,653,184 | 6,035,362 |
| Continuity fix · `250-cold` | 0 | 361,372,617 | 402,653,184 | 18,214,513 |
| Continuity fix · `250-warm` | 0 | 361,372,617 | 402,653,184 | 19,187,950 |
| Continuity fix · `50-cold` | 0 | 361,372,617 | 402,653,184 | 11,972,503 |
| Continuity fix · `50-warm` | 0 | 361,372,617 | 402,653,184 | 23,664,742 |
| Continuity fix · `250-reverse` | 0 | 361,372,617 | 402,653,184 | 25,604,610 |
| Continuity fix · `1000-cold` | 0 | 361,372,617 | 402,653,184 | 17,867,206 |
| Continuity fix · `3000-cold` | 0 | 361,372,617 | 402,653,184 | 13,883,111 |
| Continuity fix · `3000-warm` | 0 | 361,372,617 | 402,653,184 | 24,368,652 |
| Final focus · `ready-c` | 0 | 28,835,500 | 402,653,184 | 63,478,796 |
| Final focus · `reverse` | 0 | 28,835,500 | 402,653,184 | 64,514,018 |
| Final focus · `preview` | 0 | 29,449,900 | 402,653,184 | 66,249,094 |

The after-close counters were zero in all included replays.
