# Regression and fixture instructions

Read [root AGENTS](../AGENTS.md), the relevant [TESTING.md](../TESTING.md)
section,
and [checked authoring examples](../docs/AGENT_AUTHORING.md) before editing.
Tests are plain CLI PHP scripts, not PHPUnit; keep new fixtures executable as
`php tests/<name>_test.php`. Hosted `scripts/audit.php` owns execution and
registry
selection. Root CI-first rules override example commands; do not run local test
loops by default. Cover behavior with focused existing owners where practical;
require a browser/database only when the behavior needs one.

## Workload class and fixture admission

Every test owner and its effective children inherit one central audit
classification: source/unit contract, functional/integration regression, or
capacity/stress/soak/benchmark. State the owner, purpose and admission profile
at the central registry; do not create a second filename list in a workflow.
Audit discovery and wrapper tests must inspect effective execution, including
recursive discovery, delegates, process children and build/install tools.
Unknown, contradictory or unauthorized workload admission is a contract failure.

Keep the ordinary FULL path representative and bounded while preserving real
production entrypoints and required behavior. A short regression does not use
mocks in place of required database, filesystem, HTTP, process, authorization,
integrity or recovery behavior. Preserve exact identity checks, failure
backoff, idempotence, negative cases and security boundaries.

Large datasets, repeated timing samples, soak loops and resource-limit probes
belong in explicit capacity profiles. For Admin log archive and export work,
keep the full-scale test files and all important assertions intact; ordinary
invocation is the short regression variant, while `--capacity` is admitted only
by central `log-archive-capacity` or `log-export-capacity`. Keep both paths on
the same production entrypoints and as much of the same fixture infrastructure
as practical. Do not infer the archive and export regression sizes from one
another; derive each from its actual boundaries. Do not nest or indirectly
invoke a capacity path from an ordinary owner.

Capacity selection is based on immutable base/candidate impact and the owning
dependency contract. Relevant or unclear impact requires the applicable
capacity run; unrelated changes need an authenticated `not_applicable`
decision, which is not PASS, SKIP or a waiver. Keep the candidate, base, test
inventory, platforms, audit policy and original results together in immutable
evidence. Do not reuse stale, incomplete or unbound evidence. Cost exceptions
require owner-reviewed measurements and justification; watchdog increases
alone are not justification.

Admission regressions must prove the policy is enforced against effective
execution, including an unclassified or renamed capacity test, direct and
wrapper/nested invocation from an ordinary profile, duplicate qualification,
and a relevant capacity run that is skipped, fails or has stale evidence.
Changing only a test's label or making its profile optional must not satisfy
the contract.

Test capacity applicability and input equivalence as separate decisions.
Fixtures cover owner-specific effective input fingerprints, dynamic or
unresolved dependency edges, automatic discovery/join within artifact
retention, and explicit manual dispatch. Verify every original successful
run's required owners, database lanes, attempt identity, provider artifacts and
attestations before issuing a target receipt. Exercise not-applicable,
applicable/reused, applicable/fresh, unresolved/blocked and failed states.
Cover FULL failure before dispatch and after dispatch: only queued automatic
work exclusively owned by that attempt may be cancelled. Started, manual and
shared work continues, and completed successful evidence remains reusable.
Exact markers are lookup hints, never equivalence proof. Branch policy,
declaration and ABI checks remain independent mandatory coverage.

For other PHP, Node, Chromium, WinApp, build/install and benchmark owners,
classify from actual workload and assertions. Preserve bounded functional,
security and compatibility tests even when they take time. Move or re-profile
only a workload whose purpose and execution are genuinely capacity, stress,
soak or benchmark; length by itself is insufficient.

## WinApp Qt-only tests

WinApp has one desktop GUI: Qt/PySide6. Remove discovered retired Tk fixtures,
selectors, mocks and active test routes in the same change. Move still-needed
behavioral assertions to the Qt or toolkit-independent owner; do not discard
coverage, alter historical inventories or relax qualification to hide failures.
Retain negative assertions forbidding Tk and exact predecessor/upgrade evidence.
See the [Qt-only policy](../docs/WINAPP_GUI_BACKENDS.md).

## Fixture ownership and evidence

- Load the actual source owner before its first assertion. Keep shared source
  reads above all consumers, and import/fully qualify native exceptions inside
  PHP namespaces, including negative branches.
  When expanding an isolated bootstrap, remove shims now supplied by a newly
  loaded source owner. Keep replacements only at external test boundaries.
- For migration callbacks, preload the old runtime owner before replacing its
  bytes, then execute the real callback with populated inputs. Include an
  undefined-call negative control, explicit PDO ownership, replay and SQL rollback;
  a fresh-install-only test does not cover already included upgrade code.
- Model each provider endpoint's actual response separately, including omitted
  fields; creation, collection and combined responses need not share a shape.
  Seed request-guard probes with each route's own valid base query. Compare
  semantic allowlists and exercise generated same-origin public URLs through
  the confined transport, retaining unknown/repeated-value rejection.
- After a write, distinguish failed persistence from failed readback or a lost
  reply: uncertainty does not imply rollback. When replacing page markup, update
  route-probe markers and load every shared stylesheet in its browser fixture.
  Use resource-specific names for response bodies and retained original paths
  in long workflow fixtures; preserve later phases' owned values across loops.
- When an owner exposes a filtered verified list, assert its actual
  unavailable result (for example, no receipt) separately from exceptions raised
  when a listed item fails a later integrity read. Keep missing/corrupt payloads
  as explicit negative cases and verify recovery through the owning retry path.
- Give every independent child its own explicit minimal bootstrap, including
  Core path-policy dependencies for passive services. Parent-loaded functions
  do not establish child dependencies. Assert the child's real exit status,
  stderr and persisted evidence; synchronize exact success markers with
  coverage.
- Refresh the parent's PHP stat cache before asserting paths changed by an
  independent HTTP server or worker. A successful child unlink does not clear
  a previously cached positive `is_file()` result in the parent process.
- Read a whole split module with `module_source()` from
  `support/module_source.php`.
  Never require a part outside its module. Preserve path-depth regression
  coverage
  in `module_split_path_resolution_test.php` when moving filesystem expressions.
- Use named constants for timers/sleeps, child deadlines and other operational
  numeric policies, with actual values and rationale even in fixture bridges.
  Explain structural literals and exact boundary vectors at their assertions.
  Keep complete native headers, truthful named
  declaration docs/types/shapes and purpose docs for every anonymous class too.
  These remain required in fixtures.
- Attach purpose, `Type`, `Units`, `Scope`, `Consumers` and `Rationale` to each
  numeric policy owner, stating its actual default/bound, owner and consumer.
  Preserve scanner scope; fixture exemptions do not waive the authoring rule.
- Preserve strict literal expectations when runtime/owner matrices or browser
  import URLs change. For covered Admin import relationships use the existing
  relational contract, as explained in the authoring reference.
- Always search fixtures for both complete imports and bare revision tokens,
  plus the old callable signature, when changing a browser module interface.
  Update every affected extraction/assertion while retaining behavioral checks.
- Always use single namespace separators in executable fully qualified PHP
  fixture calls. Double separators belong only to escaped string literals;
  review the executable and string layers separately before committing adapters.
- Document named object-literal mock methods with the same declaration contract
  as production methods, and describe assertion inputs with their actual scalar,
  ordered-list or row-field shapes.
- For each async phase, identify the in-flight operation, terminal success/error
  and next permitted action. Await failed reads before changing mocked
  connectivity;
  await returned async timer callbacks before asserting their terminal phase,
  including across VM realms, rather than guessing a fixed microtask count.
  For repeated browser API calls, compare counters with the current phase's
  snapshot and await its own deferred resolver; an earlier success does not
  establish readiness of a newly opened control.
  Await the released write's expected revision before owner teardown. Serve the
  coordinator's visible URL with the real method/envelope and owner generation.
  Capture layout immediately before each operation; preserve exact revision,
  node
  and scroll assertions after completion, accounting for prior validation
  reflow.
- Audit every source-extraction dependency against its adapter table, including
  single/bulk owned delegates and argument shapes. Name missing adapters safely.
  Include stop/cleanup delegates reached only by a newly added terminal path.
- Assert negative HTTP status, error contract and unchanged persistence
  separately;
  report safe test-authored expected/actual values and assertion call sites.

## Bounded workers, caches and interruption

Define counters relative to their identity: a new manual cycle starts fresh,
regional continuations advance their own durable round, and lifetime confirmed
removal receipts survive both. Keep the current incomplete-check marker and
counters visible across status, messages, diagnostics and browser progress.
Extend the existing fixture for both fresh-cycle and continuation behavior.

Size crash admission for the worker's real observation semantics, including
metadata and dot entries. Reuse the neighboring fixture's setup and assert the
intended physical mutation before interruption; retain production caps/suite
limits. Assert short-opportunity caps, durable continuation progress and
admission exhausting a deadline without assuming a first-attempt slice.

For ZIP expiry, require positive producer-format proof, creation/payload age and
the shared construction/serving lease. ctime detects replacement, not birth or
renewed TTL after permission changes. Keep current manual-operation counters
separate from retained regional observations and lifetime removal receipts.

## Browser and isolated rendering fixtures

Every owned headless Chromium journey uses
`tests/support/headless_browser_fixture.mjs`; do not add another DevTools
launcher for an audit owner or benchmark. The shared fixture owns endpoint-file
verification, the loopback protocol, monotonic phase deadlines, bounded close,
exact child/descendant cleanup and its disposable profile. Preserve its native
input path and each caller's existing assertions. Owners with phases outside
the helper (for example GeckoDriver session creation) emit a stable
`BROWSER PHASE <lowercase-stage>` line before the awaited operation and persist
the last fixture step in `cache/test-audit/`; the central audit reports the last
stage when its outer watchdog expires. Add deterministic process/protocol fault
coverage to the central registry when lifecycle ownership changes.

After a production media swap, query the currently owned image node again before
asserting decode or geometry. Keep identity/source assertions: a detached
initial
placeholder cannot establish the state of its decoded replacement.
When a load listener owns final image geometry, observe completion of that event
before checking bounds. Image complete/naturalWidth can precede the queued load
event; preserve strict geometry assertions and report actual bounds on failure.
For a lazily mounted overlay, open it before querying its image and register the
load observer synchronously before yielding the opening task.
Passive browser observations can cross a fixture reload. Admit a lost execution
context only after verifying the exact surviving page target and loopback origin;
retain the original deadline and terminal result requirement. Never replay
mutating input or suppress application exceptions and unrelated protocol errors.
An omitted target URL needs matching committed main-frame URL and security
origin; empty or malformed URLs alone do not establish fixture ownership.
When a counter announces navigation intent before media commit, await the target
image identity and completed decode before asserting its final geometry.

Hold a follow-up passive read while asserting a mutation response, then release
it separately to test refresh without racing snapshots. For live filtering,
exercise old responses during debounce and old JSON bodies finishing after newer
results; commits and history must belong to the captured current request URL.

Send browser-harness controls (such as viewport changes) through the captured
native fetch, outside application mocks. Keep product method/credential
assertions
strict. Isolated render fixtures explicitly require the owning view module
before
calling its named typed presentation helper.

The required `browser-tests` job sets `PHP_GALLERY_BROWSER_REQUIRED=1` and uses
central `--suite=browser-map`. Missing, unstartable or silently skipped Chromium
must fail. Database/runtime jobs disable browsers at job scope. Local optional
discovery and the disposable DB browser journey remain supported; an isolated
fixture PASS does not qualify a live installation. Preserve the manual matrices
in TESTING.md and report unperformed coverage.

## Parallel resource isolation

The PHP registry owns `quick_tests` and explicit `serial_tests` reasons. Put
unsafe shared-resource, contention or nested-process fixtures behind those
exclusive barriers; never encode filenames in the scheduler. Each child keeps
separate captured output and a timeout from its own start; reporting order stays
deterministic. The bounded pool defaults to four, allows
`PHP_GALLERY_AUDIT_WORKERS=1` through `8`, and blocks invalid values.

Hosted PHP shards must form a complete disjoint partition on the same candidate.
Keep every shard's barriers and private DB/HTTP/workspace resources. Independent
GitHub runner jobs differ from processes sharing one runner. Matrix/evidence
changes also require [.github/AGENTS.md](../.github/AGENTS.md).
