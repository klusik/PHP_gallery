# Issue #185 CI optimization baseline (historical)

The October 2026 measurements and decisions describe the original #185
optimization. For installed policy use the [current CI contract](CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract).
The [complete immutable source record](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/CI_TEST_OPTIMIZATION_BASELINE.md)
retains the original candidate matrices, phase evidence, source identities,
latency observations, coverage gaps, provenance and installation caveats.
These runs do not qualify a current candidate.

## CI optimization implementation baseline (2026-10-15)

Representative **before** evidence, all attempt 1:

- [FULL 38741037506](https://github.com/klusik/PHP_gallery/actions/runs/38741037506):
  candidate `eda8aade5c78ce969e68640cfcffdb908eee978e`, immutable base
  `23fd6c26a6117e1c5d61d3f6094ca98783a56553`, installed workflow
  `895cc70680dcec52d6b3b83b6e197b413f2a796f`. Workflow created/started
  13:14:36 UTC, updated/completed 13:22:06 UTC: 450 s, no provider-recorded
  initial
  queue delay. Sum of actual native job durations: 1,307 s including integration
  preparation/publish, or 1,217 s for the eleven FULL owners. Longest job: MySQL
  8.4 / PHP 8.3, 268 s. These are elapsed runner walls, not billable usage.
- [BASIC 38740881557](https://github.com/klusik/PHP_gallery/actions/runs/38740881557):
  same candidate/base, workflow 30 s, actual source job 25 s, central audit
  10.7696 s: PHP syntax 1,195 files / 7.1912 s, JS+MJS syntax 240 files /
  2.7125 s, declaration documentation 0.6564 s. Native initial queue is 3 s;
  GitHub's unrelated custom check rows are excluded from runner time.
- [Release 38742234930](https://github.com/klusik/PHP_gallery/actions/runs/38742234930):
  source A `eda8aade5c78ce969e68640cfcffdb908eee978e`, prepared Q
  `1a658ebe3383f3ac7424b166f6d6304075d346ab`, 339 s workflow wall.
  Production asset job 42 s, actual legacy package/checksum step 22 s.
  Four manual compilation 17 s. TinyTeX restore 0 s, install 2 s, package
  provisioning 77 s, verify 1 s and save 3 s: an observed cold path.

| FULL owner | Central audit s | PHP regression s | Old packaging child s | Runtime-plan child s |
| --- | ---: | ---: | ---: | ---: |
| MySQL 8.4 / PHP 8.3 | 225.3262 | 177.8494 | 51.1076 | 23.3651 |
| MariaDB 10.11 / PHP 8.3 | 172.1242 | 135.0019 | 45.3515 | 18.7598 |
| MariaDB 11.4 / PHP 8.5 | 192.7605 | 145.5436 | 49.4176 | 25.1379 |
| PHP 8.1 source | 131.3977 | 84.9293 | 34.1611 | 16.3547 |
| PHP 8.5 no-intl source | 129.7005 | 88.1861 | 34.1988 | 16.5818 |

Both slow children were serial barriers in all five profiles. The three existing
positive folder jobs lasted Ubuntu 15 s, Windows 38 s and macOS 35 s; they did
not prove ZIP content hashes. The new single PHP builder replaces shell deploy;
compact real-builder negative cases and full folder+ZIP SHA proofs belong to
three explicit OS packaging owners (Ubuntu/PHP 8.1, Windows/PHP 8.5 and
macOS/PHP 8.5), without SQL-profile repetition. Runtime
module scenarios remain intact; optimization targets repeated analysis cost.

The same MySQL report's next serial children were the real browser journey
23.0195 s, session-route contention 11.3324 s, widget browser 7.9808 s and
session
contention 7.0372 s. These protect actual HTTP/browser or session concurrency;
their isolation remains. The browser change removes an unconditional
per-mutation
delay and retains observable state waits. WinApp regression itself took 2.9195 s
(149 PASS / 1 installer-native SKIP), with no observed repeated dependency
install
that would justify a new Python cache. Node retained 49/49 PASS in 14.9356 s.

At measurement time the complete cache API inventory contained 34 same-key
TinyTeX caches on sibling release refs, approximately 72 MB each, and none on
`refs/heads/main`. Key:
`tinytex-v2-ubuntu24.04-x86_64-364e417dca2f751a09660d305ac3263e69afa943d95016927be355b5d2a4baff`.
The main-only toolchain cache warmer prepares that exact locked toolchain for
eligible default-branch restoration. It needs reviewed installation before
release branches can benefit. A warm-path saving is not yet measured.

Checkout and tool setup in the representative source job were 4+4+1 s;
MySQL containers 14 s, checkout 5 s, PHP 8 s and Node 3 s. This evidence does
not justify a Git object cache, self-hosting, paid images, workspace caches or
an empty npm cache. Full-history checkouts needed for immutable merge-base,
ancestry and tags remain; any narrower package checkout must retain its actual
freshness requirements. Database initialization remains disposable.

After measurements must use the exact prepared implementation candidate and
record setup, audit, package phases and native required results. Baseline and
implementation change source/configuration and run on fresh hosted machines;
comparison is observational, not a controlled same-SHA speedup or flakiness
rate.
Missing warm-cache/release live acceptance must remain explicit. No percentage
or billing improvement is inferred.

### First instrumented implementation run (not final qualification)

[Maintenance 38754164559](https://github.com/klusik/PHP_gallery/actions/runs/38754164559)
prepared `2fc50a83081afcaf58bd6bed304baeb555f4133d` against
`1a658ebe3383f3ac7424b166f6d6304075d346ab`. The complete 1,048-file folder and
ZIP content proof passed on all three OSes: builder total Linux 0.8769 s,
Windows 2.9461 s and macOS 2.2962 s. The compact smoke passed Linux 0.2420 s and
macOS 0.6563 s. Windows smoke failed at incorrect `mklink` command quoting;
Windows runtime-plan freshness also exposed a checkout line-ending mismatch.
Both are required failures, not accepted SKIPs.

All 49 Node fixtures passed in each PHP profile and required Chromium passed
34/34. The five PHP profiles were red at a computed-import diagnostic contract;
PHP 8.1 additionally exposed a cache fixture observing directory removal before
the aggregate log receipt persisted. Fixes retain the refusal/receipt
assertions,
use native verified Windows junctions and canonical CRLF-only plan comparison,
and wait for the actual durable receipt within the existing deadline.
The first run also exposed discarded successful-child profiling output. The
central audit now retains bounded numeric `AUDIT_METRICS` records in child JSON
and compact logs after PASS; malformed emitted records fail explicitly. The
runtime test's compiler/isolated-child phase values therefore remain accessible.
These observations are diagnostic evidence, not a green handoff or a flake rate.
Fresh exact-candidate qualification and final timings belong to the final run
linked in the implementation handoff; an earlier partial run never qualifies a
fix.

Snapshot: **2026-10-11**. Source branch: `develop`, commit
`5509c865ede3f54df87024ac8692fa5e3166ea1a`. This is an evidence and design
artifact, **not an active change to hosted test selection**.

## Maintainer cadence replacement (2026-10-12)

All earlier proposals in this historical baseline are superseded where they
require FULL on feature pushes or after develop has already advanced. The
current
source contract is
[CI_COVERAGE_REUSE_CONTRACT.md](CI_COVERAGE_REUSE_CONTRACT.md):
feature/squash BASIC, one FULL on prepared A before the Actions button performs
develop FF, then BASIC for the actual release A..B delta. Four manual builds,
notes/manifest preparation, assets and existing reviewed completion remain.
The button rejects unsquashed source and stale develop. Post-release pure FF
retains B qualification without another matrix. Source changes require hosted
qualification and protected installation; no timing reduction or live
integration
is inferred from this design. Historical measurements below retain their
original
scope and are not measurements of the new cadence.
## Parallel matrix follow-up, 2026-10-15

The new source contract is documented in `CI_COVERAGE_REUSE_CONTRACT.md` and
`../TESTING.md`. Protected installation is pending; feature maintenance evidence
must not be described as integrated execution.

The refreshed baseline is integration
[38776503559](https://github.com/klusik/PHP_gallery/actions/runs/38776503559),
candidate `24a8fefb9a4d1060e8227e8d2a370450556d5108`, base
`bd84446ee25062c7f47a44e43d6384d1a6ee61f8`. Workflow lifetime was 400 s,
and eleven FULL owners consumed 1,027 runner-seconds. MySQL's job was 209 s;
its central audit was 170.6014 s, including PHP 123.1000 s, Node 14.88 s and
WinApp 2.83 s. The 196-second audit step also includes disposable application
fixture setup/teardown. Preflight took 45 s before sibling eligibility.
Created-to-start gaps were generally 2–3 s, macOS 11 s and aggregate 10 s;
those gaps can include scheduling/provisioning and do not isolate queue time.

The real-browser journey, runtime plan and route contention children measured
20.2386, 16.9809 and 12.2828 s respectively. Runtime compilation is already
performed once; each independent loader child is part of the isolation proof.
Session setup already shares its application/database fixture. Browser waits
observe actual state transitions. None of those assertions or timing windows
was shortened. Four private runners per environment narrow the serial barriers
while preserving their complete semantics inside each shard.
