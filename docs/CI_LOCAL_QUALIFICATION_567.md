# CI and local qualification inventory for #567

Use this owner map with the [installed CI contract](CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract)
and [testing guide](../TESTING.md#agent-execution-rule). Exact local and hosted
results remain bound to their own source, runtime and test selection.

## Default execution of the two profiles

The protected integration inherited BASIC job runs both profiles on a read-only
GitHub-hosted Ubuntu runner after candidate preparation. A failed or incomplete
profile blocks FULL. Its `develop-integration-hosted-qualification` artifact
retains source-bound audit, progress and fixture cleanup reports. Agent
workspaces may continue to use focused checks without duplicating complete
hosted qualification.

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
| Local integration | `gallery_workflow_run.php --audit-local-integration` wraps the central 18-suite profile | Disposable DB and HTTP server, source identity before and after, candidate integrity suites first, then all functional suites. The [launcher](../scripts/gallery_workflow_run.php) allows 3,000 seconds for the complete Linux fixture. Individual suite and child limits still apply. |
| PHP regressions | `php-regression` locally and in eight PHP source shards and three shared DB owners in hosted FULL | PHP 8.1 Unicode and PHP 8.5 ASCII source shards, PHP 8.5 Unicode DB owners. Registry deadlines and exclusive barriers protect stateful children. Hosted jobs have 25-minute source and 45-minute DB ceilings. |
| Database and HTTP | `gallery_workflow_run.php` owns migration, seeding, loopback HTTP and teardown. Each DB FULL owner runs request probes before its complete PHP regressions. | MySQL 8.4, MariaDB 10.11 and MariaDB 11.4 retain independent fixtures and engine outcomes. The hosted MySQL lane also executes the real-application Chromium journeys. The aggregate derives each engine's four logical shards from its actual child results. |
| Apache | `cli_http_boundary_test.php` uses the shared Apache fixture configuration. Local preflight checks a PHP response first. | Disposable loopback configuration and MIME map. The full regression exercises protected trees and public routing. Hosted controls retain the documented per-owner Apache disposition. |
| Node | `node-full` in standalone local integration and the required portable FULL owner | Node 22, browser-independent registry, bounded process pool and stable output order. The framework-free checkout needs no npm installation. |
| Chromium | `browser-map` in standalone local integration and the required native FULL Chromium job. The shared DevTools helper owns browser identity and teardown. | PHP 8.5, Node 22 and pinned Pillow for the WinApp-serving fixture. The browser uses its sandbox, private profiles and loopback origins. Hosted ceiling is 25 minutes. Per-fixture checkpoints and suite case counts survive individual failures. |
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

<a id="baseline-and-retained-optimizations"></a>

## Local preflight and isolation

Use the fixture-owned Apache MIME map and verify actual font and Qt display.
Refresh checked-hash source bytecode once under WinApp source/tests only to
preserve exact updater membership. Each isolated case uses that cache. Keep
pinned venv/wheels, start/end fingerprints, hash and installed-version probes,
and child exit proof. Whole-tree PHP/JS syntax selection and triggered fallback
exclude ignored `.agent-local`, including its Qt QML syntax.

The local browser fault fixture distinguishes a still-healthy renderer exiting
after the browser root from a genuine hang. Drain exact descendants within the
graceful budget and retain hung-browser escalation coverage.

Keep the [#476 natural 30-run cohort](CI_COVERAGE_REUSE_CONTRACT.md#integration-diagnostics-and-timing-observations-476)
open. Record runner, font and Apache differences and unavailable provider fields.
Use [original #567/#568 results and comparisons](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/CI_LOCAL_QUALIFICATION_567.md)
only for their measured scope.

## Acceptance evidence

Verify actual geometry, fonts, required capabilities and native Linux entrypoint.
Preserve process isolation for both shared creation and Photos finalization.
Require child exit independently of assertions and complete fourteen-partition
ID/proof. The final central report and fixture teardown establish completion.
Progress lease/counters diagnose interruptions. Keep candidate integrity before
functional suites, exact source and current native/portable/platform scopes.

Retain source-bound local and hosted timings, counts, run/attempt and develop
SHA. [Issue #567](https://github.com/klusik/PHP_gallery/issues/567) tracks its
acceptance. [CI policy](CI_COVERAGE_REUSE_CONTRACT.md#platform-and-owner-map)
owns authenticated recovery, shared DB fixtures, bounded checkout and native
versus advisory results.


### Hosted failure diagnostics

The central audit uses the versioned failure inventory diagnostic contract for
both retained owner reports and Actions failure messages. Occurrences retain
the original result, normalized status, owner, source/run identity, phase,
duration, coverage and available assertion/process fields. Actions shows a
bounded redacted projection in the console and job summary. Structured
expected/actual fields are shown when supplied by the owner. Original reports
and private child output remain the complete evidence.

Timeout, cancellation, native abort/segmentation and missing evidence describe
observed outcomes. Startup and infrastructure clues require explicit producer
context. A matched baseline or confirmed application regression requires
separate evidence. An unclassified failure still fails qualification. The
diagnostic projection grants no publication authority.

Hosted disposable integration probes the canonical PHP/Node/media and
temporary filesystem prerequisites before provisioning the DB. The complete
local audit still checks the effective runtime, isolated database, Apache,
Chromium and native Qt before functional execution.

Chromium fixtures use a private profile and Linux XDG config/cache directories.
A fixture publishes its exact terminal `BROWSER PASS` or `BROWSER FAIL` marker
after the last assertion. Other page text leaves the completion wait active.
The harness keeps atomic, per-profile checkpoints and emits structured failure
evidence for the audit. The Actions projection includes observed endpoint-file
state, CDP method/deadline state, and browser exit/signal where available.
A missing endpoint, an unverified endpoint and a post-connect command timeout
represent different observations. Compare those with the retained stage timings
and sanitized stderr before attributing failures or changing deadlines.
