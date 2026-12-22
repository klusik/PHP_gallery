# CI and local qualification inventory for #567

Original #567 comparison base: `3e57893391f61b90d279d1fd5b85cf00314aa01d`.
[PR #568](https://github.com/klusik/PHP_gallery/pull/568) reports local
authoring 9/9, integration 18/18, PHP 459, Node 61, Chromium 55, WinApp 1,423
passes and 28 expected skips. The [hosted artifact](https://github.com/klusik/PHP_gallery/actions/runs/50439756092)
independently binds `67a68c6d`, 61 Node successes and all 1,451 portable
WinApp identities (1,227 passes and 224 declared skips).
[Issue #567](https://github.com/klusik/PHP_gallery/issues/567). [Original evidence](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/CI_LOCAL_QUALIFICATION_567.md#L3-L14)

## Default execution of the two profiles

The protected integration inherited BASIC job runs both profiles on a read-only
GitHub-hosted Ubuntu runner after candidate preparation. A failed or incomplete
profile blocks FULL. Its `develop-integration-hosted-qualification` artifact
retains source-bound audit, progress and fixture cleanup reports. Agent
workspaces may continue to use focused checks without duplicating complete
hosted qualification. The owner table and measurements below describe the
profile contracts and the original #567 comparison.

## Owners and execution boundaries

The audit registry defines the suite inventory. `audit.php` owns suite
execution and child deadlines. The hosted workflows provide isolated owners,
immutable checkout inputs and retained evidence. Their exact-A checks protect
the selected candidate independently of the local authoring fingerprint.
[Audit registry](../scripts/audit_registry.php) ·
[Qualification contract](CI_COVERAGE_REUSE_CONTRACT.md).

| Mechanism | Entry point, trigger and dependencies | Runtime, scheduling and retained evidence |
| --- | --- | --- |
| Authoring | `audit.php --profile=authoring` on a full-history checkout with current `origin/main` | PHP, Node, Python AST and Git. Nine ordered suites, bounded child processes, start/end worktree and index fingerprints, source-failure JSON and logs. |
| Generated artifacts | `prepare_candidate.php` writes modules, inventory and manifest in dependency order. `manifest` uses its read-only check. | Local and hosted candidate preflight require freshness. Hosted preparation and each positive package verify their own exact source inputs and generated contents. |
| Environment preflight | `gallery_workflow_run.php --preflight-local-integration` after admission to an owned database and HTTP fixture | CLI/runtime probes, writable temporary storage, actual Apache PHP and Chromium requests, and native Linux Qt preflight. Retains the selected environment and progress. |
| Local integration | `gallery_workflow_run.php --audit-local-integration` wraps the central 18-suite profile | Disposable DB and HTTP server, source identity before and after, candidate integrity suites first, then all functional suites. The [launcher](../scripts/gallery_workflow_run.php) allows 3,000 seconds for the complete Linux fixture; the historical 2,400-second cap interrupted Chromium. Individual suite and child limits still apply. |
| PHP regressions | `php-regression` locally and in eight PHP source shards and three shared DB owners in hosted FULL | PHP 8.1 Unicode and PHP 8.5 ASCII source shards, PHP 8.5 Unicode DB owners. Registry deadlines and exclusive barriers protect stateful children. Hosted jobs have 25-minute source and 45-minute DB ceilings. |
| Database and HTTP | `gallery_workflow_run.php` owns migration, seeding, loopback HTTP and teardown. Each DB FULL owner runs request probes before its complete PHP regressions. | MySQL 8.4, MariaDB 10.11 and MariaDB 11.4 retain independent fixtures and engine outcomes. The hosted MySQL lane also executes the real-application Chromium journeys. The aggregate derives each engine's four logical shards from its actual child results. |
| Apache | `cli_http_boundary_test.php` uses the shared Apache fixture configuration. Local preflight checks a PHP response first. | Disposable loopback configuration and MIME map. The full regression exercises protected trees and public routing. Hosted controls retain the documented per-owner Apache disposition. |
| Node | `node-full` in local integration and the hosted portable owner | Node 22, browser-independent registry, bounded process pool and stable output order. The framework-free checkout needs no npm installation. |
| Chromium | `browser-map` in local integration and the required hosted Chromium job. The shared DevTools helper owns browser identity and teardown. | PHP 8.5, Node 22 and pinned Pillow for the WinApp-serving fixture. The browser uses its sandbox, private profiles and loopback origins. Hosted ceiling is 25 minutes. Per-fixture checkpoints and suite case counts survive individual failures. |
| Portable WinApp | `portable` owns `node-full` and the complete core WinApp inventory on hosted Ubuntu | The pinned core Python environment exercises the same test identities under portable admission. Its platform and native Qt skips remain explicit. Hosted ceiling is 15 minutes. |
| Native WinApp | `winapp-partitioned --local-winapp`, local integration and the native Linux diagnostic share Xvfb preflight. Windows diagnostics retain their native segments. | CPython, PySide6, XCB, proportional fonts and 1280 × 1024 × 24. One process per opted-in native Linux case. Fourteen partitions retain ordered disjoint IDs and child/proof reports. Local limits are 35 seconds per native child, 240 seconds per partition and 1,200 seconds for the coordinator. |
| BASIC | `candidate-preparation.yml` runs on feature push and exact prepared candidate dispatch | Ubuntu source syntax, declaration and whole-tree Python-policy checks, bounded by the 10-minute BASIC job. Recorded evidence binds the actual run, attempt and exact approved SHA. |
| FULL | `gallery-workflows.yml` is called under the protected integration workflow | Candidate preflight and shared source contracts start together. Green preflight admits the platform, database, source and browser matrix. Contract 5 authenticates 18 native owners and 27 logical result rows. |
| Protected develop | `develop-integration.yml` selects S/P/W, prepares A, authenticates BASIC and FULL, seals and publishes | Serialized leases, immutable candidate and comparison tree, bounded provider reconciliation and same-candidate publication recovery. The seal supports a publish-only retry and keeps mandatory results independent of advisory jobs. |
| Packaging and installer | `production-package` on Linux and Windows in ordinary FULL. Installer and installed-client verification use their dedicated Windows qualification paths. | Hosted package ceiling is 10 minutes. Packaging retains the exact candidate, manifest and produced folder/ZIP verification. Installer qualification retains native install/upgrade evidence and applies the WinApp input/version rule. |
| Release and advisory jobs | `release-qualification.yml` owns release-specific source, asset and installer verification. macOS packaging, WinApp diagnostics and website are independent workflows. | Release tests and actual platform-specific evidence retain their own candidates and admission. Advisory macOS does not extend the mandatory critical path. Website checks are separate from the gallery browser registry. |

Successful checks keep bounded console output and retain details in the
owning report. Routine regressions have no blanket retries. The protected
workflow reconciles ambiguous provider responses against the original run
and reuses only an authorized sealed result under its candidate, attempt,
tree and base checks. The eight source shards already use the validated
short checkout path where the comparison proof permits it.
[Observation and recovery policy](CI_COVERAGE_REUSE_CONTRACT.md#integration-diagnostics-and-timing-observations-476).

## Baseline and retained optimizations

Historical #568 timings, in seconds: fresh FULL 320 elapsed from first
mandatory native start to aggregate and 1,471 summed native-job seconds.
MySQL 8.4 finished last at 261 after preflight. Chromium 207, portable 112,
database owners 623 summed, PHP source owners 295 summed, BASIC 51.
Fresh FULL qualified but publication failed. Sealed recovery published and
spent 172 summed job seconds. Billed runner minutes unavailable.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/50439573923) ·
[FULL](https://github.com/klusik/PHP_gallery/actions/runs/50439756092) ·
[Recovery](https://github.com/klusik/PHP_gallery/actions/runs/50441011248).

Unchanged `3e578933` local: 1,112.36 including fixture lifecycle,
1,102.78 central, 546.55 WinApp (543.16 partition execution); all 14
reported. PHP 458/459, Node 61/61, Chromium 55/55, WinApp 1,422/1,451
with 28 expected skips. Apache lacked its distribution-relative MIME map;
the fixture now provides its own. Watcher narrow layout failed reproducibly
with Liberation Mono and passed with DejaVu Sans on the same baseline.
Preflight verifies the effective font. [Original evidence](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/CI_LOCAL_QUALIFICATION_567.md#L63-L86)

Five alternating runs of the same isolated Photos case on the same
Cloud runtime measured a median of 2.89 seconds with source bytecode cold
and 1.91 seconds with checked-hash source bytecode. The preparation step
took 1.94 seconds. The measurement includes Python initialization, fixture
work and process exit. Local preflight refreshes the source cache once,
then each isolated case reads it. Source bytecode stays within WinApp source
and test directories, which preserves the updater's exact managed-file check.
The prepared virtual environment and
wheel cache reuse the declared requirements. Source fingerprints, checked-hash
validation, installed-version probes and the child exit checks retain the
qualification boundaries.

Whole-tree syntax discovery excludes the ignored `.agent-local` directory used
by the prepared environment. Its pinned Qt packages include QML scripts with
Qt-specific syntax. The same selection rule applies to PHP, JavaScript and
evaluator-triggered full-tree fallback.

The local widget browser test exposed a shutdown race after the browser
root exited. The exact descendant identities now drain within the existing
graceful exit budget. A fault fixture reproduces the former forced termination
with a healthy renderer still finishing its exit. The same fixture verifies
the repair and keeps hung-browser escalation covered.

Keep the #476 30-run measurement cohort open. Compare fresh ordinary
FULL-plus-publish samples under the same contract. The local baseline's
font and Apache failures and the cross-runner differences belong alongside
the measurements. CPU totals and per-owner times describe the measured work.
Peak process-tree RAM, provider-billed minutes and per-owner cache hits were
unavailable in the baseline.

## Acceptance evidence

| #567 area | Reconciliation |
| --- | --- |
| Local and hosted configuration, suite inventory and overlaps | The owner table and canonical setup record the local services, portable exceptions and platform-specific evidence. |
| Functional prerequisites, exact display and coordinator admission | #568 supplied the local Qt mode and runtime checks. The shared preflight adds actual geometry, fonts, required local capabilities and the common hosted native Linux entrypoint. |
| Qt process isolation and lifecycle | #568 separated the shared creation crash from the Photos process-finalization crash and changed the test fixtures. Retain the fixes and check child exit independently of the assertion report. |
| Affected Qt groups and 14-partition qualification | Compare the focused and complete candidate records in the #567 integration report. The baseline locally discovered all 1,451 identities. |
| Progress, crash, timeouts, interruptions and source binding | The run-specific checkpoint records counters and diagnostics. The lease detects interrupted writers. The final central report and fixture result establish complete local qualification. |
| Preparation, cache correctness and test orchestration | The single local environment setup reuses declared pins. Candidate integrity runs before functional suites, with the original 18-suite inventory and the same hosted coverage. |
| Hosted reuse and platform evidence | Preserve the authenticated #476 recovery, shared DB fixtures, shallow source checkout proof, Windows/Linux packaging and separate advisory checks. |
| Baseline and measured efficiency | The baseline and focused comparison are recorded above. Record the exact final local and hosted timings, counts, run IDs and develop SHA in #567. |
