# Regression and fixture instructions

Read root, the relevant [test procedure](../TESTING.md#start-here) and
[checked examples](../docs/AGENT_AUTHORING.md). Use focused existing owners
with isolated browser/DB fixtures as needed. Keep PHP regressions executable
via `php tests/<name>_test.php`.

## Workload class and fixture admission

- Classify actual purpose, work and assertions across runtimes as source/unit,
  functional/integration or capacity/stress/soak/benchmark. Record owner, purpose
  and admission profile in the sole central registry. Use the
  [effective workload contract](../docs/CI_COVERAGE_REUSE_CONTRACT.md#owner-requested-admin-log-capacity).
  Re-profile only genuine capacity workloads. Duration alone does not classify
  bounded functional/security/compatibility work as capacity.
- Keep ordinary FULL representative, bounded and based on real production
  entrypoints. Never substitute mocks for required DB, filesystem, HTTP, process,
  authorization, integrity or recovery behavior. Keep identity checks, failure
  backoff, idempotence, negative cases and security boundaries.
- Keep large datasets, timing repeats, soak and resource-limit probes in explicit
  capacity profiles. Preserve full-scale Admin archive/export fixtures and
  assertions. Ordinary invocation selects short regression. Admit `--capacity`
  only through `log-archive-capacity` or `log-export-capacity`. Share production
  entrypoints and fixture infrastructure as practical. Size each regression
  from its own boundaries. Never invoke capacity directly or indirectly from
  routine owners.
- Follow root authorization and the
  [Admin log evidence contract](../docs/CI_COVERAGE_REUSE_CONTRACT.md#owner-requested-admin-log-capacity).
  Test admission against unclassified/renamed tests and direct/nested/wrapper
  calls from routine profiles. Prove only direct owner dispatch admits manual
  profiles. Retain ordinary BASIC, FULL, declaration and ABI checks for exact SHA.

## WinApp Qt-only tests

Use Qt/PySide6 alone. Remove discovered retired Tk fixtures, selectors, mocks
and active routes in the same change. Port needed assertions to Qt or shared
owners. Preserve coverage, historical inventories and qualification under the
[Qt evidence contract](../docs/WINAPP_GUI_BACKENDS.md#remove-discovered-tk-remnants-in-the-same-change).

## Fixture ownership and evidence

- Load the real owner before assertions. Keep shared reads above all consumers.
  Import/qualify native PHP exceptions in namespaces, including negative paths.
  Remove shims when their real owner loads. Replace external boundaries only.
- Fresh-install coverage never replaces existing-install upgrade coverage.
  Follow the [loaded-runtime fixture contract](../docs/AGENT_SCHEMA_POLICY.md#migration-callbacks-and-upgrade-coverage).
- Use owner-specific responses with independent negative status, persistence
  and recovery assertions. Apply [HTTP fixture rules](../TESTING.md#http-fixture-contract).
- Give every child an explicit minimal bootstrap, including passive Core
  path policy. Verify its real exit status, stderr and persisted evidence.
  Synchronize exact success markers with coverage. Clear the parent's PHP
  stat cache before checking paths changed by independent HTTP/worker owners.
- Read split modules via `module_source()` in `support/module_source.php`.
  Never require a part outside its module. Keep
  `module_split_path_resolution_test.php` path-depth coverage after moves.
- Apply root declaration, header and numeric rules to fixtures and bridges,
  including timers/deadlines. Keep scanner scope, [class purpose](../docs/AGENT_AUTHORING.md#declaration-contracts)
  and [structural boundary](../docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts)
  rules even when fixture gates have exemptions.
- Preserve literals and scoped relational Admin imports. Keep exact adapter
  coverage and safe assertion diagnostics in the
  [source/adapter contract](../TESTING.md#fixture-source-and-adapter-contract).
  Use phase-owned results, snapshots and deferred resolvers under the
  [async contract](../TESTING.md#async-fixture-contract).

- Wait for the observable readiness, progress or completion that an assertion
  requires. Use explicit synchronization or bounded polling against a
  monotonic deadline. Give subprocesses exact owners and verify their exit
  and cleanup. Record the last observed stage when a deadline expires. Use a
  fixed delay only for a tested timing contract or a documented fixture need.

## Bounded workers, caches and interruption

Bind phases and persisted counters to owner identities. Test caps, work before
interruption and durable continuation under the
[bounded worker contract](../TESTING.md#bounded-worker-fixture-contract).

## Browser and isolated rendering fixtures

- Use `tests/support/headless_browser_fixture.mjs` for every owned headless
  Chromium journey, including audits and benchmarks. Never add a DevTools
  launcher. Keep spawn-owned DevTools descriptors, loopback HTTP, monotonic
  phase deadlines, bounded close, exact process-tree cleanup and
  disposable profiles. Arm Linux recovery before spawn and preserve the
  watchdog's timeout independently of the recovery checkpoint. Preserve native
  input and caller assertions.
- Keep browser performance measurements advisory. Use the existing owned
  CDP session, bounded numeric evidence and explicit mode-specific profiling
  under the [performance contract](../docs/BROWSER_LIFECYCLE.md#chromium-performance-evidence).
- For external phases such as GeckoDriver session creation, emit
  `BROWSER PHASE <lowercase-stage>` before awaiting. Persist the last step in
  `cache/test-audit/` so the audit can report it on watchdog expiry. Register
  deterministic process/protocol fault coverage when lifecycle ownership changes.
- Exercise production node identity, decode, layout, bounded reload recovery
  and stale handling under the [browser observation contract](../TESTING.md#browser-observation-contract).
  Keep hosted coverage and exact results per the
  [Chromium contract](../TESTING.md#required-chromium-ci).

## Parallel resource isolation

- Keep `quick_tests` and explicit `serial_tests` reasons in the PHP registry. Use exclusive
  barriers for unsafe shared resources, contention and nested processes. Never
  encode filenames in the scheduler. Capture each child's output separately,
  time it from its own start and report in deterministic order. The pool
  defaults to four; `PHP_GALLERY_AUDIT_WORKERS=1` through `8` override it.
  Block other values.
- Isolate database, workspace and browser profile for mutating fixtures.
  Restore changed settings/files even on assertion failure. Assert rendered
  structure and decoded values. Preserve indentation and line-ending assertions
  for source formatting. [HTML checks](../TESTING.md#html-section-comments-and-seo-qualification-522-p2-e-through-p2-g).
- Require complete disjoint hosted PHP shards on one candidate. Keep each
  shard's barriers and private DB/HTTP/workspace. Distinguish independent runner
  jobs from shared-runner processes. Use [CI rules](../.github/AGENTS.md) for
  matrix/evidence changes.
