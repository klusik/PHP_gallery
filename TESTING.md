# Testing Guide

This guide applies to PHP Gallery Version 1.17.5.

## Start here

Apply the [root verification contract](AGENTS.md#mandatory-agent-verification-contract)
and [scoped test instructions](tests/AGENTS.md). Select affected cases in
`scripts/audit_registry.php` and `scripts/audit_php_registry.php`. The
registries own executable discovery and ordinary/capacity admission.
[CODEMAP](CODEMAP.md) links feature source owners, contracts and verification.

| Change | Procedure |
| --- | --- |
| PHP/MVC/source | [Execution](#agent-execution-rule), [source contracts](#whole-tree-source-contracts) |
| Schema and real HTTP | [Fixtures](#runtime-and-isolated-fixtures), [schema](docs/AGENT_SCHEMA_POLICY.md), [DB support](docs/DATABASE_SUPPORT.md) |
| Browser and UI | [Chromium](#required-chromium-ci), [observation](#browser-observation-contract) |
| Viewer, media, linking | [Viewer security](docs/VIEWER_SECURITY_FOUNDATIONS.md#locate-an-active-boundary), [native discovery](#public-app-linking-discovery) |
| WinApp | [Qt verification](#winapp-verification-priorities), [diagnostics](#winapp-diagnostics) |
| Packaging, updater and release | [Production](docs/PRODUCTION_FILES.md), [installed update](#installed-updater-acceptance), [release](#release-preparation-and-handoff) |
| Recovery | [Recovery assurance](docs/RECOVERY_ASSURANCE.md), [off-host recovery](docs/RECOVERY_OFF_HOST.md) |

## Agent execution rule

Use full Git history, verify authorized working branch/remote and refresh
origin/main and origin/develop before selecting comparison or writing.
Authoring uses the unique merge-base of HEAD and fetched main. An explicit
`PHP_GALLERY_SOURCE_BASE` must match that SHA. Compare current disk bytes,
staged/unstaged/untracked admitted changes, moves and committed branch changes.
Retain worktree/index fingerprints before and after, scope, base and suite
outcomes. Missing/ambiguous history, or source changed during execution, blocks.
A pre-commit equivalent needs an isolated staged snapshot.

```bash
php scripts/audit.php --profile=authoring
```

```bash
php scripts/audit.php --profile=local-focused
```

Focused local feedback requires approved branch, fetched develop ancestry,
complete Git inventory with reasons and only reviewed changed leaves. Adds,
deletes, renames, file type changes, shared locale/scheduler/frontend/fixture/
policy or unknown paths require complete local integration. Shared inputs and authorization in a leased ref-delete step after
protected publication both require the complete local-integration profile. Verify generated state, locale and runtime modules.
Retain source-bound plan, authoring and selected results. Missing selected
coverage blocks. Selected local tests always run fresh. A reporting
`local-focused` invocation still accepts `--reuse-local-focused=FILE` for CLI
compatibility and proceeds without reading the file.

```bash
php scripts/gallery_workflow_run.php --audit-local-integration
```

The launcher owns disposable DB and Apache PHP HTTP, runs complete PHP/Node,
real Chromium, partitioned native Qt and exact source/package/generated
preflight. PHP/Node SKIP blocks. Use pinned Python, PHP CLI 8.5 with 512M and
Node 22. Use a non-Windows host for
multi-worker PHP coverage. Preflight-only PASS is incomplete. Require all
eighteen suites, integrity before functionality, fixture teardown and unchanged
source. Linux overall deadline 50 minutes, with owner deadlines retained.
[Full runtime/owner table](docs/CI_LOCAL_QUALIFICATION_567.md#owners-and-execution-boundaries)
and [disposable DB](docs/GALLERY_WORKFLOWS.md#already-disposable-database-services-and-ci)
define prerequisites. As needed choose private `TMPDIR` that permits creation,
locking, renaming and positive Linux inodes.

```bash
export PHP_GALLERY_PYTHON
PHP_GALLERY_PYTHON="$(php scripts/gallery_workflow_run.php --prepare-local-python)"
php scripts/gallery_workflow_run.php --preflight-local-integration
php scripts/audit.php --suite=winapp-partitioned --local-winapp
```

```bash
php scripts/audit.php --local-status 'cache/test-audit/local-<run-id>/progress.json'
```

Use the printed exact run directory. A released progress lease with a running
checkpoint is `INTERRUPTED`. Restart complete qualification after verified
repair. Keep preflight and platform outputs separate from independent hosted
qualification. Follow the [installed CI contract](docs/CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract)
and [scoped operations](.github/AGENTS.md#current-operational-sequence).
Default full qualification is the authorized hosted workflow. After exact
fresh BASIC and shared-contract preflight, hosted authoring and disposable
local integration run alongside native FULL for the final prepared SHA. Both
branches must succeed before sealing and protected publication. Hosted fixture,
suite and cleanup evidence belongs to `develop-integration-hosted-qualification`.
Shared preflight failures retain `develop-integration-shared-preflight` when an
audit report is available. Avoid duplicate full workspace audit.

### Profile reference

| Profile | Scope |
| --- | --- |
| `quick` | `php-fast`/fast Node, MVC, Python policy, changed source/contracts/lint and runtime probes. No complete PHP, whole-tree inventory, WinApp, slow Node or Chromium. Missing Git may expand lint to whole source. |
| `basic` | PHP/JS/MJS syntax and named declarations; with changed mode require immutable comparison and expand scope for changed evaluators/config. Hosted BASIC runs full Python/Qt policy separately. |
| `authoring`, `local-focused`, `local-integration` | Worktree/authorized leaf feedback/disposable complete run as above. |
| `full` | Complete PHP and Node including slow ZIP64, source enforcement, WinApp, registered Chromium, syntax and runtime probes. Hosted required owners cannot skip. |
| `release` | Full plus release consistency, unchanged source fingerprints, core manifest freshness and Git diff check when metadata exists. Manual approval is separate. |

Use `php scripts/audit.php --suite=<id>` for existing selective owners.
`php tests/run.php` is compatibility for `--suite=php-regression --no-report`.
Use the owning exact Node invocation, not a filesystem glob (ZIP paths,
slow workload and browser dependencies differ). Capacity work only by explicit
owner request via [standalone capacity policy](docs/CI_COVERAGE_REUSE_CONTRACT.md#owner-requested-admin-log-capacity).

### Remote work checkpoints

```bash
set -euo pipefail
test "$(git symbolic-ref --short HEAD)" = "$branch"
node --input-type=module -e '
  import {validIntegrationBranch} from "./.github/scripts/integration-branches.mjs";
  if (!validIntegrationBranch(process.argv[1])) process.exit(1);
' "$branch"
ref="refs/heads/$branch"
advertised=$(git ls-remote origin "$ref" | cut -f1)
test "$advertised" = "$expected"
outgoing=$(git rev-parse HEAD)
if test -n "$expected"; then
    git merge-base --is-ancestor "$expected" "$outgoing"
fi
git push origin "$outgoing:$ref"
test "$(git ls-remote --exit-code origin "$ref" | cut -f1)" = "$outgoing"
git branch --set-upstream-to="origin/$branch" "$branch"
```

Follow [branch authority](AGENTS.md#branch-authorization-and-repository-safety).
Push only the authorized feature ref, verify expected remote head and ancestry,
push exact committed SHA, read back and record. Fetch and preserve others' work
on ref movement. Reconcile remote SHA after ambiguous response before any retry.
Confirm both origin URLs identify `klusik/PHP_gallery`. Stage explicit paths.
Review every outgoing commit, its message, binary content and bytes deleted by
later commits. Exclude credentials, private configuration, workstation state
and private fixture data. Push shareable authorized checkpoints even when
application checks are pending or failing. BASIC supplies source feedback.
Preserve reviewed checkpoints. Squash in-scope feature work with an exact
old-head lease and verify the resulting tree. Refresh develop at integration,
verify prepared artifacts and reevaluate
affected evidence. Private staging or push does not authorize protected
publication, release or source cleanup. Use the checked push example only on
an already authorized ref with reviewed `branch` and `expected` values.

### Generated candidate preparation

Hosted preparation owns modules, reviewed inventory and core manifest in
dependency order and exact-A freshness. Preserve reviewed source membership
and verify final generated bytes on exact SHA. When explicitly authorized
locally, use disposable staged membership and `php scripts/prepare_candidate.php`
then `--check`; hosted preparation can regenerate under its lease. Do not copy
temporary local metadata into a qualified candidate without requalification.
[Package ownership](docs/PRODUCTION_FILES.md#preparing-reviewed-inputs).

### Hosted coverage ownership

Use [exact source admission](docs/CI_COVERAGE_REUSE_CONTRACT.md#exact-source-admission),
[platform owners](docs/CI_COVERAGE_REUSE_CONTRACT.md#platform-and-owner-map)
and [sealing/publication](docs/CI_COVERAGE_REUSE_CONTRACT.md#seal-execution-before-publication).
Record run/attempt, branch/candidate SHA, immutable base, original report
identities, mandatory results and gaps. Separate advisory owner results.
Use current installed CI policy. Protected reuse requires authenticated
candidate, proof and live leases. Release authority remains separate.

### Failure inventory and repair batches

Use saved report JSON, standalone WinApp reports, hosted diagnostic JSON or
interrupted `progress.json` with its `task-*.json` siblings. Retain other
available reports independently. Review diagnostics for private text before
sharing. Batch actual FAIL/timeout/BLOCKED after restoring prerequisites.
A report is evidence and cannot introduce a command or capacity workload.

```bash
mkdir -p cache/test-audit/repair-before
php scripts/failure_inventory.php cache/test-audit/repair-before \
  'cache/test-audit/local-<run-id>/report.json' path/to/integration-diagnostics.json
```

```bash
php scripts/gallery_workflow_run.php --audit-diagnostics \
  cache/test-audit/repair-before/failure-inventory.json node-full
```

```bash
php scripts/audit.php --profile=local-integration --diagnostic-inventory=INVENTORY.json
```

Direct browser/Node/native diagnosis uses existing required executable without
DB/Apache. Web owners keep the disposable fixture and prerequisites. Use
registered child IDs for supported owners and complete suite for other owners,
including WinApp, or explicit additional suite. Unexecuted/hosted-only owners
need explicit suitable selection. Compare with
`php scripts/failure_inventory.php --compare BEFORE.json AFTER.json`.
Resolution needs unique explicit PASS and matching identity, suite, immutable
base and environment. Missing, mismatched, skipped and incomplete outcomes
stay open. Repair evidence does not qualify candidate.

Read the exact run's `source-failures.md` and linked JSON before raw logs.
Preserve the first failure. Retry only after an evidenced source/input change
or a diagnosed infrastructure failure and keep both results.

#### Diagnostic proportionality

Start an unexplained failure with the smallest safe change to the existing
owner's report or assertion that distinguishes plausible causes. Name the
owner, failure path and decision the evidence enables. Record the symptom,
confirmed or unknown cause, available and missing evidence, improvement,
verification and next action. Improve evidence within the current authorization.
Record a separate scoped follow-up when the change would expand it.

Add a recorder, state boundary, artifact or abstraction only when existing
owners cannot safely capture the evidence. Justify material changes in
production and test LOC, coupling, state count, synchronization, regression
risk and ongoing maintenance against a simpler alternative. Keep production
and fixture owners separate where trust, timing or lifetime differ. Judge
proportionality by the failure modes distinguished and contracts preserved.

Prefer failure-time capture. Bound output and overhead, redact sensitive data,
preserve the original error and distinguish cleanup failures. Verify actual
emitted evidence under controlled failure when practical. Record the removal
or consolidation trigger for temporary diagnostics and the support value and
owner for permanent evidence. Do not substitute retries, longer timeouts, skips
or weaker assertions for diagnosis. [Policy record](https://github.com/klusik/PHP_gallery/issues/762).

<a id="database-support-evidence"></a>

### Runtime and isolated fixtures

Use PHP ≥8.1 with ctype/JSON/PDO/tokenizer/process, Git, Python ≥3.10
AST and hosted Node 22 modes for authoring. Override through
`PHP_GALLERY_GIT`, `PHP_GALLERY_PYTHON`, `PHP_GALLERY_NODE`. No Composer,
npm, database or browser necessary for source preflight. Run real PHP/DB/HTTP
in owned migrated data with separate processes, no production data/credentials.
WinApp portable uses pinned core requirements; native uses pinned Qt and real
display. Local/native Linux share Xvfb 1280 × 1024 × 24/XCB/font, hash bytecode
and native clean child exits. Use the existing owner deadlines and retain
preflight and cleanup proof. Required missing coverage is BLOCKED, optional
unavailable is SKIP, with reason. PASS means executed successfully. The audit
exits 0/1/2 for PASS/FAIL/BLOCKED.

### HTTP fixture contract

Model each endpoint's real shape including missing fields. Probe semantic
request allowlists with each route's valid base query, actual same-origin URL
and unknown/repeated rejection. Distinguish failed write vs failed readback
or lost reply. Keep report inputs owned across loops. Update route markers and
actual shared CSS when markup changes. Test verified-list omission separately
from integrity-read exceptions, with negative payloads and owning retry.

### Fixture source and adapter contract

Preserve exact literal assertions, all actual import paths, bare revision
tokens and old signatures when changing interfaces. Fully qualified PHP fixture
calls use single namespace separators; escaped literals are separate.
Document mock methods and actual argument/data shapes. Audit every single/bulk
adapter/source extraction including terminal cleanup. Assert status, error and
unchanged persistence independently with bounded diagnostics.

### Bounded worker fixture contract

Observe true mutation before crash. Keep metadata/dot-entry accounting,
real deadlines, caps and durable continuation. Distinguish cycle, regional
and lifetime counts, incomplete progress and permanent receipt evidence.
Require incomplete-check markers and counters in status, messages, diagnostics
and browser progress. Cover fresh cycles and durable continuation with the
existing fixture, including exhaustion before a first slice.
ZIP expiry requires producer-format proof, age and shared lease. ctime proves
replacement only, and chmod does not renew retention.

### Async fixture contract

Identify each in-flight phase and terminal next action. Await failed reads and
returned callbacks, including cross-realm timers. Capture phase counters and
wait for its own resolver. Await exact published revision before teardown.
Serve exact visible URL/method/envelope/generation. Capture layout before each
operation and retain revision, node and scroll through validation/completion.

## Whole-tree source contracts

[Current declaration and source enforcement](docs/CODE_DOCUMENTATION.md),
[ownership inventory](docs/SOURCE_CONTRACT_INVENTORY.md) and
[authoring](docs/AGENT_AUTHORING.md) own parser and review scope. Preserve
whole-tree strict findings and unchanged immutable comparison, real owner
reports and blocked unsupported input. MVC requires zero strict violations
and empty baseline signature list. Baseline creation/refresh forbidden.
`mvc-architecture.json` uses nonexecuting token inventory and semantic
review candidates; strict decisions remain independent. [PHP scheduling](#php-worker-scheduling)
and [runtime plan](#runtime-plan-qualification) own real runtime fixture routes.

For the whole-tree zero ratchet, retain complete nonempty, matching
`source-documentation.json`, `source-policy.json` and `source-debt-ratchet.json`.
Require integer-zero caps for every reliable rule, including new categories
and unchanged files. Unknown rules, invalid coverage, inconsistent evidence
or drift block. `php scripts/generate_source_debt_baseline.php --check` is
read-only, and initialization/refresh are forbidden. Review the advisory
`constant.duplicate_name_review`, `policy.script_assignment_review` and
`policy.css_duration_review` at each owner for scope/consumers, actual
binding/units and cascade/reduced motion respectively.

### Audit report locations

```text
cache/test-audit/latest.md
cache/test-audit/latest.json
cache/test-audit/<run-id>/report.md
cache/test-audit/<run-id>/report.json
cache/test-audit/<run-id>/mvc-architecture.json
cache/test-audit/<run-id>/*.log
```

### Split modules and source fixtures

Use `tests/support/module_source.php` `module_source()` or existing
`contract_file()` to read entry and parts in actual require order, including
unsplit and browser paths. Bracketed PHP namespace puts `require_once` inside
its namespace. Use `tests/support/php_source.php` `php_source_contains()` for
formatting tolerance, keeping order, operators, literals and parentheses exact.
Use `php_source_contract_tokens()` when exact call counts matter. Preserve raw
markup/partial-string semantics and paragraph continuation. Keep test negatives
under the actual source helper owner. [Split modules](ARCHITECTURE.md#split-modules).

### Functional smoke scope

For controller/form/Admin/display changes, test touched flow and ordinary
browsing. For routing/auth/mutations/upload/media/feature policy exercise
Admin sign-in, gallery CRUD, upload and public render, Lightbox/navigation,
affected routes/tools, and separate fresh and upgrade paths when schema changes.
Keep real failure, negative authorization and state/readback cases in scope.

### Admin side-panel mutation pipeline

Run `php scripts/check_admin_mutation_contracts.php` plus owning PHP/Node and
protected full at exact prepared SHA. Deploy ZIP without tests cannot supply
this proof. Preserve canonical envelope/IDs, mutation coordinator retries and
dynamic controls, direct-card lookup before counts, explicit
`gallery_visibility` with effective value, same-origin forms and valid JSON on
Admin/CSRF/delete errors. JavaScript success keeps panel mounted, exact URL,
no navigation/reload/history rewrite, and supports a second mutation. Back/
forward and ordinary no-JavaScript POST redirects still work. Test affected
create/edit/delete/visibility/reparent, upload/move, scan, rename, organize,
duplicate, tag, image reorder and Smart placement on disposable data.
For current-card create/delete and off-page child prove direct card first,
then full count only when destination is off-page. Require `application/json`,
`auth.admin_required` and `security.invalid_csrf` rather than HTML. Check
injected warning cannot break JSON. Keep exact persisted effects before
reporting success. [Shared panel owner](docs/ADMIN_PANEL_LIFECYCLE.md).

## Required Chromium CI

The registered suite `browser-map` runs real Chromium with owned loopback,
sandbox, private profile and exact executable. Select `PHP_GALLERY_BROWSER`
when needed and set `PHP_GALLERY_BROWSER_REQUIRED=1` for required coverage.
Missing required Chromium blocks. Keep source/fixture and production owner
results separate. Neither an isolated fixture nor CSS class grep proves
production rendering. [Browser lifecycle](docs/BROWSER_LIFECYCLE.md) and
[component contract](docs/UI_COMPONENT_CATALOG.md) own relevant interaction.

Zero executed browser cases, unstartable Chromium or a required fixture skip
fail or block. MySQL additionally requires the owned real-application journey.
MariaDB lanes declare that journey's skips. Use **Artifacts > required-chromium**
for `latest.md`, `latest.json` and `browser-map.log` while the seven-day
artifact is available. The runner path is local. Preserve failure evidence
and repair the underlying cause before requalification.

The shared fixture owns Chromium's inherited DevTools pipe. A successful
`Browser.getVersion` establishes protocol readiness before target attachment
and loopback document readiness. Its absolute lifecycle deadline reserves
process and profile cleanup. The PHP audit retains the last child stage on
watchdog expiry. The registered `headless_browser_fixture_lifecycle_test.mjs`
injects deterministic transport, result and shutdown faults through the
same helper. Run it with `node --unhandled-rejections=strict tests/headless_browser_fixture_lifecycle_test.mjs`.
`php tests/audit_runner_test.php` exercises the Linux outer watchdog against an
unresponsive Node fixture with a detached Chromium descendant. It verifies
that independent recovery settles the owned descendant and preserves both the
audit timeout and an unrelated process with a look-alike profile argument.

### Chromium performance profiles

Routine browser fixtures retain advisory [performance evidence](docs/BROWSER_LIFECYCLE.md#chromium-performance-evidence)
without adding browser cases. For an explicit Linux capture, use one registered
browser-map fixture or a name from `tests/support/chromium_performance_registry.json`.

```bash
mkdir -p cache
jq -n --arg candidate "$(git rev-parse HEAD)" '{
  schema_version: 1, occurrences: [],
  chromium_performance: {
    candidate_sha: $candidate, mode: "trace", kind: "scenario",
    target: "lightbox-map-navigation"
  }
}' > cache/chromium-profile-request.json
PHP_GALLERY_BROWSER=/usr/bin/chromium php scripts/audit.php \
  --profile=local-integration --diagnostic-inventory=cache/chromium-profile-request.json
```

Choose one of `trace`, `cpu`, `network`, `heap` or `render`. Use `kind: "fixture"`
with an existing browser-map test filename. Read the selected fixture's
`performance.profile` status and artifact filename in `cache/test-audit/`.

On hosted Actions dispatch the selected branch as the repository owner.

```bash
gh workflow run winapp-gallery-sections.yml --ref <working-branch> \
  -f profile=browser-performance \
  -f browser_performance=trace:scenario:lightbox-map-navigation
```

The selection syntax is `MODE:KIND:TARGET`. The hosted job validates its exact
checkout and retains `chromium-profile-<sha>`. This opt-in evidence stays
outside ordinary qualification and contains one selected capture.

### Browser observation contract

<a id="owned-browser-fixture-reliability"></a>

Check actual desktop/narrow rendering and computed cascade, both Theme modes,
accessibility, keyboard/focus and native HTML. Compare density with same
content, fixed viewport and 100% zoom. Keep physical devices, other browser
engines, assistive tech, deployed hardware and visual review independent.
Preserve owned target and origin during passive rechecks, and never replay
side effects to recover an observation. Verify manual/no-JavaScript fallback
and exact import revision chain where applicable.

### Component ownership and photo overlays

Apply [component enforcement](docs/UI_COMPONENT_CATALOG.md#enforcement-and-verification).
Registered source guard and full Chromium require canonical markup/tokens,
negative CSS competitor and state/variant contracts, real loaded cascade at
same Theme/state/locale/viewport. Test keyboard, translations, forced colors,
reduced motion. Safari physical behavior and assistive tech remain separate.

- Use the [breadcrumb owners](docs/BREADCRUMBS.md#existing-integration-inventory)
  for actual Theme/gallery POST, inheritance, no-script, 320 px wrapping and
  restore. Keep documented enum lists in sync with `breadcrumb_style_registry()`
  and preserve physical photo provenance in Smart Galleries.
- The registered map browser owner checks saved routes without photo cards
  with or without lightbox markup, including fit/reset, unchanged URL,
  teardown/remount and no-coordinate empty state. A Leaflet double cannot
  establish installed tile-provider behavior.
- `lightbox_dev_dashboard_browser_test.mjs` owns the DEV-off import boundary,
  old/current asset revision, sanitized URLs, separate Expand/Freeze/Collapse,
  native fullscreen ownership, responsive diagnostics without nested scrolling
  and teardown without diagnostic media requests. Review detail panes in
  windowed and native fullscreen, desktop and narrow/short landscape.
Run `--inventory=/path/to/extracted/tree` only on a trusted exact candidate to
review current source markers. Counts/markers alone do not prove ownership.
Keep actual standalone/mounted editor selection/draft and rendered operational
controls, request isolation, safe failure and interrupted inspection.
For photo descriptions compare wide/narrow/mobile fields, all gallery states,
explicit false/zero vs null, malformed stored input, stage/photo identity and
fullscreen/slideshow/Help semantics. Use production PHP+Chromium and disposable
HTTP for current source scope and all four languages.

## WinApp verification priorities

Qt/PySide6 is sole supported backend. Keep retired Tk identities and upgrade
evidence as history; equivalent current behavior needs actual Qt/shared
coverage. Use [Qt runtime/ownership](docs/WINAPP_GUI_BACKENDS.md) and
[WinApp verification](winapp/README.md#verification). Exercise current user
goal, interventions, failure and recovery, retained context and results.
Portable includes explicit platform skips. Installed acceptance needs native
exact installer/profile and actual platform behavior. Fresh install is not
upgrade evidence.

### WinApp diagnostics

<a id="winapp-gallery-controls"></a>
<a id="winapp-flight-overlay-qualification"></a>

```text
gh workflow run winapp-gallery-sections.yml --ref <working-branch> -f profile=source-contracts -f source_contract_candidate=<sha> -f source_contract_base=<sha>
```

Use exact candidate SHA and immutable base through the central audit inventory.
Select the documented opt-in inputs in
[`winapp-gallery-sections.yml`](.github/workflows/winapp-gallery-sections.yml).
The gallery profile can use an ancestor visual baseline and installed upgrade.
Reuse installer builds only from a matching successful same-workflow,
same-repository and same-branch build run with authenticated unchanged inputs
apart from the existing test-only exemptions. Preserve separate build and
test provenance. Scope command help, native UI, Watcher recovery, browser
and linking diagnostics independently. Capacity requires explicit approval.
Separate portable, native Qt and installed runs; keep exact child IDs,
disjoint report proof, runtime/attempt, screenshots, cleanup and native exit.
No missing child, duplicate, malformed report or SKIP qualifies required
coverage. Keep restart/capture/capacity dispatch scopes distinct.
[CI platform owner map](docs/CI_COVERAGE_REUSE_CONTRACT.md#platform-and-owner-map).

The installed live-update report records the authenticated candidate Setup's
fixed PE version through the updater backend. Each journey also records the
backend's absent and active observations of the fixture-owned launcher before
launch and when its Qt window is visible.
For a failed historical 2.2.1 upgrade, follow the installed report's
`reported_predecessor.failure_diagnostics` link to the last attempted operation,
failure UTC time, preceding milestones, owned setup and process observations,
and the native error chain.
Require separate evidence before attributing an access error to a lock or
permissions policy.

For native Windows split, require complete canonical `QtBackendTests` ID
coverage over eight contiguous chunks, exact segment size/subset and whole
other classes, matching source/base/attempt, and exact disjoint union. Linux
`ui-regression` and full `watcher-recovery` may use the scoped Linux Qt split
with fourteen outer partitions and the same eight chunks validated only for
full results. Do not change portable or pinned-baseline plans. A reporting
fence does not excuse a missing process exit. Distinguish the existing
35-second native child/90-second partition limits from the separate 90-second
serial Python child/480-second aggregate and any selected diagnostic budgets.
Current focused Watcher selection retains exact suite IDs, zero missing/skip
coverage, 150-second per-job existing Windows selected audit and separate
restart job. Keep actual macOS optional status separate from required Linux/
Windows jobs. Existing installs and queue fixtures exercise executable identity,
ordinary Qt closure and authentic source/installer bytes; standalone build
smoke cannot qualify UAC or installed upgrade. Use distinct reporting of native
and installed artifacts under the actual current
[WinApp verification contract](docs/WINAPP_GUI_BACKENDS.md#native-integration-acceptance).

## Public app-linking discovery

<a id="link-discovery-rate-and-https-fixtures"></a>

Use [v1 discovery](docs/APP_LINKING_PHASE_0.md#discovery-route-contract),
[exchange](docs/APP_LINKING_PHASE_0.md#experimental-linking-implementation-and-operating-prerequisites),
[media](docs/APP_LINKING_PHASE_0.md#current-m5-media-and-presentation-source),
[compatibility](docs/COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads)
and [queue](docs/UPLOADER_QUEUE.md). Keep anonymous/service/real HTTPS/browser,
source/runtime fixtures, native vault and installed OS evidence separate.
Verify exact issuer/scheme/mount, bounded unauthenticated discovery, one-use
consent, scope/refresh/pruning/revocation and unchanged legacy uploads. Explicit
legacy offline requires HTTPS. Direct localhost with both endpoints loopback
can admit supported temporary and rolling approval. Never fall back after
authentication refusal, cancellation or throttling. Verify old-client/server
compatibility separately from installed binaries,
[reciprocal B2 fixtures](docs/performance/issue_362_thumbnail_batch_v1.md#documentation-impact),
[B3 bounded accounting](docs/performance/issue_362_thumbnail_batch_v1.md#rate-accounting-and-client-recovery),
[C1 exact-source transport](docs/performance/issue_362_thumbnail_batch_v1.md#c1-current-sha-tree-diagnostics)
and [staging](docs/performance/issue_362_thumbnail_batch_v1.md#d-staging-acceptance-and-rollout-gate).
Separate actual verified caller consent from observed callback preparation.

### Filesystem discovery and linked access

Existing completed discovery counts are observations. Before importing, recheck
current candidate and ancestor identities under the writer lease. Refuse marker
or uncertainty; never treat old job rows as fresh authority. The disabled
paginated discovery variant caps a step at 4,096 directory entries including dot
entries; exhaustion or unverifiable marker refuses and partial rows do not
publish. No current hosted acceptance for the disabled full-preview/import
fence combination. Preserve read-only/current path observation, stale snapshot,
uncertain ownership and mutation refusal under registered discovery/create
fixtures. Linked day-v1 tests verify sliding only on confirmed authenticated
use, exact deadlines, old-server/failed renewal, expired/revoked/wrong-key
refusal and original `pgu_` independence. Verify real MySQL and native consent
separately where required.

<a id="21-release-preparation-and-handoff"></a>

### Release preparation and handoff

[Release lifecycle](docs/RELEASE_LIFECYCLE.md) owns the exact A/Q/P/M transitions,
active permission checks and immutable tag/draft state. [Qualification](docs/RELEASE_QUALIFICATION.md)
owns manual and automated evidence. [Maintainer checklist](docs/MAINTAINER_RELEASE_CHECKLIST.md)
owns actual operation. Local or hosted source PASS does not authorize release,
replace manual signoff or establish uploaded assets. Retain all required legal,
manual and production metadata. If behavior is unchanged, record **No TeX manual
impact** with reason. Generate PDFs only when the existing procedure or requested
diagnosis requires them.

The maintainer selects the authorized Begin Release workflow and version.
Protected develop A is separately frozen. Checked origin/predecessor evidence
binds the initiating event/ref/SHA and run/attempt before assembly. Require
bounded notes handoff/validation, exact Q assets including four PDFs, and
one real owner review of unchanged Q against observed P. Authenticate actual
protected merge M=[P,Q]/tree(Q), create-only tag and unchanged A→M non-force
synchronization. No equality-only replay on new schema 4. Require uploaded
original exact assets and completion report for **DRAFT_READY**. Publish the
exact draft covered by the release PR approval. Parallel develop or an ambiguous
write requires
readback and guard reconciliation; no write retry based on a timeout alone.
Branch retirement uses the exact Q lease after verified synchronization. The
lease does not authorize deleting legacy refs.
Use [maintainer checklist](docs/MAINTAINER_RELEASE_CHECKLIST.md).
`release-bootstrap.yml` has historical format consumers and current source
contract checks. It is workflow-call-only and ordinary schema-4 assembly never
invokes it or repeats protected FULL. Keep legacy validation without importing
its authority into current releases.

### Settings, support and readability acceptance

| Owner | Boundary to verify |
| --- | --- |
| [Version email](docs/AUTOUPDATE.md#administrator-version-emails) | `admin_release_email_test.php` uses SQLite and intercepted mail/socket, four locales, real Admin-only query, background locale, default PHP mail without sender, SMTP, opt-out, schema missing/unknown, same/downgrade and injection refusal independent of password reset. Browser Account autosave/refusal/uncertain lock, focus and narrow targets render actual complete CSS. Preserve anonymous dashboard auth-before-presentation and memory. Host email/inbox/installed upgrade remain separate. |
| [Setup and address](docs/ADMIN_SETTINGS_INVENTORY.md#setup-wizard-presentation-and-staged-apply) | Eight wizard sections at desktop/mobile, launcher after navigation/save, in-step/subgroups and include toggles retain draft, no persistence before approval, existing Theme/GPS/tags/media preview and both thumbnail renderers, skip/back/next/changed first, explicit Apply and stale/concurrent refusal. Keep owner-bound draft, rollback/URL compensation, telemetry locks and privacy. Address test changes top-level `base_url` only, native/no-JS redirect to the site section, rejects empty/credential/query/fragment/bad URL and unwritable/computed config without modifying bytes or DB. |
| [Temporary Admin access](docs/TEMPORARY_ADMIN_ACCESS.md) | Focused source contract requires hash-backed one-use UTC-expiring invitation/session, revoke/audit, narrow route/identity/CSRF, no URL or audit secret, localized management. Real disposable migration/HTTP/browser is separate. |
| [Readability](docs/CODE_READABILITY.md) | Manual advisory, exact workflow/event source, `--profile=readability`, complete language inventory and HTML/Markdown/JSON/log artifacts. Findings exit zero; operational failure visible. No required gate change. |
| [Gallery maintenance](docs/CACHE_MAINTENANCE.md) | Manual Create all thumbnails with/without Include subgalleries, scope exact selected branch. Default browser mode in gallery and Maintenance, server mode selectable, in-panel progress and retained editor tabs. Metadata Organizer actual move updates physical location, failure reports safe reason and preserves journal. These are manual browser/disk evidence, not release audit replacement. |

### Gallery and browser fixture acceptance

| Owner | Distinct real and negative cases |
| --- | --- |
| [Gallery consistency](docs/GALLERY_CONSISTENCY.md) | Source planners: exact bytes/mtime, missing originals/metadata/variants/decoder, exclusive owned path, deduplicated tasks, canonical disk title and stale report refusal; request-local dictionary reuse preserves translations and defaults. Real migrated HTTP: Admin/CSRF, dry-run/export, selected repairs, canonical conflicting sidecar/folder, authorized ticket ZIP despite forged selection, requested variants only, loss/replay receipt semantics plus independent confirmation. Repair child then parent under same report, preserve proposal/receipt identity and reject earlier batch. Browser lost reply/partial output/disabled PHP fallback, widths/help/focus and retained selection across pages. Keep large RAW/codecs/FS races/accessibility open, and bound real route dependencies. |
| Visit Progress and notification | Real old-entry migration replacement exercises negative undefined-symbol reference, independent explicit PDO, dirty attachments, repeat and rollback. SQLite adapters do not replace native MySQL/MariaDB. Browser model keeps seen vs visit, physical vs Smart identity, bottom-up/New/watermarks, branch undo/concurrent reset and stale writers in both directions. Bell read-all never marks visits; visit controls keep New and unrelated history. Model/controller archive exact sources, generation and mount, Admin preview suppresses. Real bell CSS/focus/44px/outside Escape, short list no scroll and long viewport scroll with bulk retained, anonymous/Admin/pw/NSFW, both renderers, actual cross-tab/storage/touch/AT separate. |
| Creation, search and parent/card display | Actual Home search/root+ widths 32px adjacent/320px container, clear/no-search geometry and 44px touch. Invalidate before debounce and after parse, late rank cannot steal explicit selection, unique ARIA IDs, Enter/IME/Escape. Parent cards align page, no outer border/bg/shadow/pad, sort/reorder/page retained. Use isolated migrated nested site and two Admins for unpublished title-only mounted create, Identity/API/Access/Display/Media after wrapping and scrolling, in-panel Save/reopen, real permission and fresh/upgrade schema distinctions. Before migration, title-only works but Remember refuses without mutation; unknown blocks writes. After migration, numeric ID versus pilot name clear the alternate, explicit Remember owns per-Admin defaults and unchecked retains old. SimBrief precreation draft is same-session, 30 min, stale request preserves new description, optional failure leaves created row. Check saved localization/tags and quiet identity prefill, one-time API key copy/revoke, compact gate/help and advanced Display controls. Test no-JS full options, parent/context retention, separate upload and one-key replay. Card native radio/compiler actual Display/breadcrumb renderer, exact crop and stale/uncertain/no-duplicate/unchanged revision checks, database/sidecar/Trash rollback and both content modes. |
| [Text localization](docs/AGENT_AUTHORING.md) | Existing content-localization, AI, language preference, dictionary and migration cases preserve all maintained locales, invalid/blank/unclassified, field fallback, caption nonmixing, FormData and cache, access before translation, server card/SEO/search and review-only provider. Never change paths/slugs/order/filename/visibility/access/NSFW/media authority. Use actual document catalogue href, independent role/cookie/locale and mount, unauthorized scope/logout/cache validators. |
| Thumbnail smoke | Isolated many photos, anonymous/Admin and cold throttled widths. Default progressive and upgraded responsive default migration bump, native picture/img, 300px-first when present, active small vs inert larger, loaded-small and near≈720 px before refinement, max two jobs with visible priority. Keep aspect/dimensions before decode, smaller retained on failure, no fake progress, DPR upgrades only, no duplicate/downgrade. Responsive sends full bounded WebP/JPG and both work without JS. Keep photo/access/link/alt fallback. |
| Picture manager and bulk search | Empty HUD hides until hover/focus, selection holds it, empty resets hiding. Collapsed count, all/clear/range, exact mixed selection actions (no mixed move), destination keyboard and file fallback, new-child parent/title and actual move/copy only disposable. Dismiss help and verify local overflow/44px both widths, error/completion, exact fit after native fullscreen transient one-pixel visual viewport; use layout viewport when needed. Search partial/approximate/accent/collapsed ancestors, intersect status, safe selection and restored collapse; maintain search on refresh, watch three map modes/voting coupling and no lost-write replay. Live navigation is read-only. |
| Compact Appearance | Native five subsections, factory data/help/URL, exact switch csrf/revision/admission, save only scoped field and preserve other draft. Production fixture keeps native preview/resize before mock switch auth/success/refusal/pending and lost reply. Await two native frames instead of bypassing rendering evaluation. Preserve cascades and control separator/focus at both widths. |
| Public markup comparisons | Use exact same isolated source/DB/preferences/origin and fresh role-specific jars, source-bound nonce and route-probe records. Actual same-origin resources, localization separate, no source changes disguised by count comparison. Count DOM/attribute/decoded bytes, body/encoded/gzip independently and first/repeat warmed client; decoded photo and map readiness. Existing fixture checks localized asset URI, copied process roles, real Admin vs anonymous preview and unavailable controls. Earlier #415 Save, #522 payload/locale baselines and fixed sample data are comparisons of their revisions only. Current ownership belongs to Admin scoped saves and public workflow/CDP tests. |

## Verification by feature

<a id="viewer-phase-0-security-foundation-coverage"></a>
<a id="viewer-phase-05-registrationmail-abuse-foundation-coverage"></a>
<a id="viewer-phase-06-authenticationrequest-security-foundation-coverage"></a>
<a id="viewer-phase-07-lifecyclecontent-authorization-coverage"></a>
<a id="phase-10-invite-only-viewer-account-boundary"></a>
<a id="phase-43-first-party-adaptive-anti-automation-gate"></a>
<a id="schema-inspection-reliability-regression-coverage"></a>
<a id="phase-9-security-and-authentication-schema-policy-tests"></a>
<a id="phase-10-destructive-and-ingestion-schema-policy-tests"></a>
<a id="phase-11-optional-presentation-and-reporting-schema-policy-tests"></a>
<a id="public-download-hardening-stage-1"></a>
<a id="public-download-hardening-stage-2"></a>
<a id="public-download-hardening-stage-3"></a>
<a id="public-download-hardening-stage-4"></a>
<a id="public-download-hardening-stage-5"></a>
<a id="public-download-hardening-stage-6"></a>
<a id="public-download-hardening-stage-7"></a>

Read the current thematic owner before changing its fixture. Preserve exact
negative cases, same-input proof and disposable/live distinctions.

| Task | Active owner or acceptance |
| --- | --- |
| Lightbox and web HDR | [Production browser/device cases](docs/BROWSER_LIFECYCLE.md#native-browser-and-device-acceptance-for-lightbox) and [physical HDR](docs/BROWSER_LIFECYCLE.md#physical-hdr-evidence). Separate model/computed CSS from actual display and OS evidence. |
| Viewer | [Disposable HTTPS/DB acceptance](docs/VIEWER_SECURITY_FOUNDATIONS.md#disposable-https-and-real-database-acceptance) and [focused commands](docs/VIEWER_SECURITY_FOUNDATIONS.md#focused-viewer-diagnosis-commands). Optional MySQL races retain their own SKIP and may not be inferred from static/model assertions. |
| Downloads | [Public download capabilities](ARCHITECTURE.md#public-download-capabilities). Preserve conflicting header/query denial, early method refusal before traversal, noindex on downloads only, no ZIP build on legacy GET/HEAD, recomputed source bytes, exact refusal/eviction and leased fallback/cleanup. |
| Release email, updater and recurring work | [Updater and notification policy](docs/AUTOUPDATE.md), [request scheduling](docs/REQUEST_SCHEDULER.md), [Admin panel lifecycle](docs/ADMIN_PANEL_LIFECYCLE.md). Verify real transport, no background start before authorization, already-running ownership and required cron/HTTP evidence separately. |
| Public metadata and startup | [Routing](docs/HTTP_ENTRYPOINTS.md), [SEO](docs/SEO_PUBLIC_URL_CONTRACTS.md), [frontend](docs/FRONTEND_OPERATIONAL_POLICY.md), [image decode](docs/IMAGE_DECODE_POLICY.md), [public widgets](docs/PUBLIC_CONTENT_WIDGETS.md). Preserve exact route/media identity and current browser/locale/fallback tests. |
| Gallery edits, organization and support | [Workflow](docs/GALLERY_WORKFLOWS.md), [gallery consistency](docs/GALLERY_CONSISTENCY.md), [cooperative galleries](docs/COOPERATIVE_GALLERIES.md), [settings](docs/ADMIN_SETTINGS_INVENTORY.md), [temporary access](docs/TEMPORARY_ADMIN_ACCESS.md). Distinguish ordinary operation, authorized explicit mutation, refusal with unchanged storage, readback, rollback and lost response. |
| Gallery photo controls, upload, headings and overlays | [UI catalog](docs/UI_COMPONENT_CATALOG.md), [Admin design](docs/ADMIN_DESIGN.md), [upload selection](docs/UPLOAD_SELECTION.md), [preload](docs/ADMIN_IMAGES_PRELOAD.md) and [title completion](docs/TITLE_COMPLETION.md). Use actual markup/routes plus native/no-JavaScript and original-byte evidence. |
| Maintenance and archives | [Cache maintenance](docs/CACHE_MAINTENANCE.md), [archive recovery](docs/ADMIN_LOG_ARCHIVE_RECOVERY.md), [database maintenance](DATABASE.md). Keep bounded ordinary jobs, retained checkpoints and separate owner-only capacity proof. |
| Music and PDF attachment storage | [Gallery music](docs/GALLERY_MUSIC.md), [PDF](docs/GALLERY_PDF.md). Verify current publication, exact authorization, safe cleanup and independent unqualified device/host scope. |
| Visual CSS and PDF | [Editor](docs/LIVE_VISUAL_CSS_EDITOR.md#test-and-manual-coverage-plan), [PDF conversion and acceptance](docs/GALLERY_PDF.md#verification-status), [SimBrief OFP](docs/SIMBRIEF_OFP.md). Keep production PHP, authorization, actual browsers and physical device evidence separate. |
| Gallery lifecycle | [Trash and migration](docs/GALLERY_WORKFLOWS.md#disposable-trash-and-gallery-migration-acceptance), and [Smart Galleries](docs/SMART_GALLERIES.md#disposable-site-and-manual-browser-acceptance). |
| WinApp | [Native integration acceptance](docs/WINAPP_GUI_BACKENDS.md#native-integration-acceptance), [installed flight/report](docs/WINAPP_STABILIZATION.md#installed-flight-and-report-acceptance), [native linking/Photos](docs/APP_LINKING_PHASE_0.md#native-linking-and-photos-acceptance), [installed Watcher](docs/UPLOADER_QUEUE.md#installed-watcher-acceptance) and [overlay support](docs/WINAPP_OVERLAY.md#support-diagnostics). |

Use registered `winapp-command-help`, `winapp-simbrief-preview` and
`winapp-watcher-liveness` where admitted. Local Overlay diagnosis uses the
matching backend and test selection:

```sh
PYTHONPATH=winapp python -m unittest discover -s winapp/tests -p 'test_overlay_*.py'
PYTHONPATH=winapp python -m unittest discover -s winapp/tests -p 'test_qt_overlay_*.py'
php scripts/audit.php --suite=browser-map
```

The native Watcher `restart-qt` partition retains
`watcher-restart-qt-late-failure.json` in its existing liveness artifact when the
late saved Finish scenario fails. Use its last child checkpoint, wait condition,
and loopback request ordinals to align Qt readiness, saved-state recovery, and
transport outcomes. Request bodies, credentials, profile paths and raw child
output are excluded. The process record leaves the exit code unknown when the
parent timeout makes it unavailable.

The WinApp thumbnail cache process regression reports a failed writer's phase
and the last non-lock refusal alongside bounded per-writer timing and
cross-process lock facts. It distinguishes temporary-file operations, atomic
replacement and SQLite accounting, with file metadata observed before cleanup
and separate cleanup errors. The test report excludes cache keys, paths, media
and raw exception messages. Controlled faults and a synchronized same-entry
replacement test qualify with the existing ordinary quota regression.

### Flight recording and report delivery

[Installed acceptance](docs/WINAPP_STABILIZATION.md#installed-flight-and-report-acceptance)
covers exact Windows operation, same captured session, native simulator, privacy,
report verification and delivery. Keep synthetic ABI/PDF proof distinct from
actual device, hosting, printed layout and output evidence.

<a id="public-lightbox-zoom-verification"></a>
<a id="issue-510-baseline-browser-observations"></a>
<a id="physical-display-and-feature-media-acceptance"></a>

### Web lightbox HDR transition qualification

Use [web HDR acceptance](docs/BROWSER_LIFECYCLE.md#physical-hdr-evidence) for
classification, transition, native fullscreen and physical display evidence.
Log browser/OS/display/source and distinguish captures/automated evidence.

<a id="smart-galleries"></a>
<a id="synchronous-public-smart-gallery-reads-419"></a>

### Synchronous public Smart Gallery reads

Use [Smart Gallery acceptance](docs/SMART_GALLERIES.md#disposable-site-and-manual-browser-acceptance)
and [count proof](docs/performance/smart-count-scope.md). Retain separate
source-count/filter cases, cache/generation/cursor and actual anonymous/Admin
availability and authorized media checks through disposable HTTP.

### Documentation and declaration types across PHP, JavaScript and Python

See [whole-tree source contracts](#whole-tree-source-contracts) for read-only
inventories versus strict declared gate, named current contracts and
evidence authority. Keep advisory readability independent.

<a id="generated-html-source-522-p2-e"></a>

### Generated HTML source

Use [SEO markup contracts](docs/SEO_PUBLIC_URL_CONTRACTS.md) and existing
generated HTML fixtures. Retain generated source comments/order and actual
public URLs/output, exact locale/source provenance, fixture coverage versus live.

<a id="html-section-comments-and-seo-qualification-522-p2-e-through-p2-g"></a>

### HTML section comments and SEO qualification

Use same fixture/database/origin/settings across comparisons. Compare parsed
DOM and attribute order where required, decoded JSON/JSON-LD, text/script/style
and authorized links. Ignore generated token/asset identities only where they
are intentionally variable. Record raw identity/transfer/local compressed
bytes separately; width is advisory. Verify crawler image MIME/size, old/new
thumbnail policies, mounted front controller/trusted HTTPS, authorized and
password views, ordinary/Smart current page, Admin fragments and empty/single
cases across locales. Comment counts match rendered groups; source indentation
and parser semantics are separate checks. Test deferred viewer on anonymous Home
without player/admin-table CSS, and preserve Theme preset URL and installation
Custom CSS. Retain existing matched public and Admin geometry and no-JS links.

Use [SEO markup contracts](docs/SEO_PUBLIC_URL_CONTRACTS.md) and
[generated-source verification](#generated-html-source-522-p2-e).
Report exact source and fixture/hosted rendering, including actual language,
mount/rewrite and header behavior. Historical paired size/timing does not
qualify active route behavior.

### Headless installer dependency checks

Use [WinApp native integration acceptance](docs/WINAPP_GUI_BACKENDS.md#native-integration-acceptance).
Run the registered installer dependency refusal without a display or build
packages when supported by the fixture. The real setup uses its declared
Qt/runtime/build preflight and independent installed Windows evidence.

<a id="qualification-lifecycle-235"></a>

### Qualification lifecycle

Use [hosted coverage](#hosted-coverage-ownership) and
[release qualification boundary](docs/RELEASE_LIFECYCLE.md#qualification-boundary).
Old lifecycle outcomes retain scope without qualifying a new protected write.

### Runtime plan qualification

Compare immutable P and exact prepared A using the protected evaluator.
Retain `runtime-plan-admission.json` and
`runtime-plan-admission.json.report.json` with provenance, comparison digest,
policy inputs and any review. Authenticate the route/module closure, source and
artifact identity. Reports distinguish unchanged, reduction, governed review and
hard failure. Required owners/direct-load rules, absolute ceilings and real
route probes cannot be approved away. [Runtime-plan architecture](ARCHITECTURE.md).

Before dispatching or retrying integration, confirm that the selected SHA is the
final prepared A above the observed P. Check the retained
`develop-integration-inherited-basic` artifact for a verified comparator report
for that exact pair. Use the installed [protected-policy equivalence proof](docs/CI_COVERAGE_REUSE_CONTRACT.md#protected-policy-equivalence) in
the authorized integration. If protected equivalence remains unresolved, supply the authorized
`runtime_plan_review` JSON at dispatch with `candidate_sha`, `report_sha256`,
`decision: approve` and the review reason. For a new pair, derive the report
with P's `.github/scripts/runtime-plan-admission.mjs`, comparator and baseline.
If preparation changes A, get fresh BASIC and recompute the review on that SHA.
The active dispatch input is immutable. Use `qualified_run` with the review
when complete execution is already sealed.

### Route lifecycle performance probes

The `runtime-performance` owner uses real loopback `public/index.php` and one
fresh isolated CLI request per case, with nonce-bound response/status and real
Admin login. Record initial and three warm observations, warm median/MAD,
source SHAs, fixture counts, PHP/DB/runtime, includes/cache, PDO operations and
bootstrap/loader/wall timing. `getrusage()` block deltas are not syscall counts.
Timing is descriptive; timeout cannot supply a response. The protected
registry `scripts/audit_route_probe_registry.php` sets absolute PHP peaks:
robots 32 MiB; Home/thumbnail/media/telemetry (including denied) 40 MiB;
gallery/Admin (including denied)/Maintenance Center 48 MiB. Isolated CLI peak
applies on all PHP; PHP 8.2+ also enforces resettable HTTP peak (8.1 worker
high-water only). Shared FULL P/A use separate equal seeded/migrated schemas on
same engine. Retain `runtime-performance` → `details.route_evidence` in raw
`hosted-full-db`; authenticate report digest and exact protected budgets in
`full-ci-logical-owner-proof.json`. [Runtime plan](#runtime-plan-qualification).

### Module loader phase measurement

Use [runtime plan](#runtime-plan-qualification) and [module-loading measurements](docs/MODULE_LOADING_PERFORMANCE.md).
Separate compilation from isolated child wall/summed execution. Keep bounded
numeric `AUDIT_METRICS`; malformed metrics fail, not disappear. No runtime
evidence from generating the static plan alone. Keep the existing 240-second
FULL/release compiler/freshness fixture allowance in `scripts/audit_registry.php`.
Run separate clean composed and legacy children for every module, comparing
actual include order and route behavior. Quick structural/kernel coverage does
not supply that execution evidence.

For explicitly authorized diagnosis, set `GALLERY_WORKFLOW_ENABLE=disposable-only`,
`GALLERY_WORKFLOW_MYSQL_BIN` to a MySQL 8 `mysqld`,
`PHP_GALLERY_LOADER_LABEL=before|after` and `PHP_GALLERY_LOADER_OPCACHE=off|on`.
Run `php scripts/gallery_workflow_mysql.php --loader-benchmark`. The loader
report uses `PHP_GALLERY_LOADER_TRACE=1` and
`cache/test-audit/loader-{before|after}-{off|on}.json`. Keep interpreter flags
confined to the disposable server and trace real routes with their response
assertions and all nine CLI lifecycle probes.

### Clean PHP include-phase probes

Run clean child using the selected applicable owner; preserve early runtime
one-file/dependency-free boundary and 16 MiB ceiling. Include-only bootstrap
admits up to 40 files and 16 MiB before `cms_run()`, without DB/session or
application execution.
[Runtime plan](#runtime-plan-qualification) and
[production inventory/compatibility](docs/PRODUCTION_FILES.md#inspection-and-required-proof)
keep membership separate from real exact-byte package and installed-reader tests.

### PHP worker scheduling

Use `audit_partition_php_tests()` and the existing registry for disjoint
hosted shards, never YAML copies. Verify source, comparison base, exact
owner/shard coordinates and actual suite identity. Retain exclusive barriers,
separate fixtures, bounded `proc_open` worker pool and ordered normalized
output. Parallel completions cannot bypass cursor or process ownership.
Provider scheduling and installed concurrency remain separate from local runs.
The portable pool covers PHP/JS syntax and PHP/Node/Chromium fixtures.
`PHP_GALLERY_AUDIT_WORKERS` accepts integer 1–8, defaults to 4 and blocks on
invalid input. Lint PHP with `-n -l`. Drain parallel work before exclusive
fixtures. Preserve their order, start each timeout at child start and keep
file-backed output, per-case exit/failure and deterministic report order.
On Windows, flush RUN and terminal result reports so file-backed child
captures cannot hide a stuck process. Diagnose the first missing outcome.

### Installed updater acceptance

Use [download sources and transfers](docs/AUTOUPDATE.md#download-source-and-interrupted-transfers),
[recovery admission](docs/AUTOUPDATE.md#recovery-admission), [live file replacement](docs/AUTOUPDATE.md#live-file-replacement)
and [explicit FTP recovery](docs/AUTOUPDATE.md#overwrite-only-ftp-completion).
Isolated production update fixtures prove immutable tag/commit/asset and digest,
legacy same-commit fallback only, clean Range restart, path/size and local
source protection, exact per-file replace, safe failed readback or activation,
and migration-ledger replay. Before an ordinary first live write check schema
and original snapshot. Explicit FTP recovery preserves original bytes and
may use forward repair without a historical DB rollback witness, subject to
its existing authority and exact package safeguards. A killed worker, paused
manual owner and interrupted
write-intent each retain their own eligibility/deadline. Never cancel/rollback
DB or release a job after write intent as if no change occurred. Use exact
original-byte proof to release untouched pre-activation ownership, with current
60/120/240 s retry, 30 min release and 10 min killed-manual inspection limits.
Keep real update, installed UAC and provider behavior separate. Reject old
updater evidence as proof first-hop installation works. Browser verification
includes same-job reopen/durable continuation, contention, invalid/oversize
archive before activation, no-JS POST and in-panel/no-navigation enhanced
completion, and redacted generic diagnostics. Only use destructive fixtures
under explicit disposable filesystem/database ownership.

### Focused owner checks

Use the registered profile for qualification. These direct commands reproduce
applicable owner failures on disposable inputs.

```bash
php -l path/to/file.php
```

```bash
php scripts/audit.php --profile=full
```

```text
php tests/gallery_migration_model_test.php
php tests/mutation_schema_policy_test.php
php tests/stage3_auxiliary_mutation_contract_test.php
php tests/translation_catalog_consistency_test.php
node --check public/assets/gallery-modules/admin-gallery-migration.js
```

```text
php tests/admin_support_access_test.php
```

```text
php tests/seo_lightbox_target_guard_test.php
node tests/lightbox_map_navigation_test.mjs
node tests/lightbox_map_browser_test.mjs "C:\Program Files\Google\Chrome\Application\chrome.exe"
```

```bash
php tests/admin_settings_registry_test.php
php tests/admin_settings_normalization_test.php
php tests/admin_settings_controller_test.php
php tests/admin_settings_entry_runtime_test.php
php tests/uploads_settings_merge_test.php
php tests/admin_settings_navigation_contract_test.php
php tests/admin_settings_rendering_contract_test.php
```

```bash
php scripts/check_admin_mutation_contracts.php
```

```bash
php tests/smart_gallery_rules_test.php
php tests/smart_gallery_cycle_placement_test.php
php tests/smart_gallery_presentation_test.php
php tests/smart_gallery_public_contract_test.php
```

```powershell
php tests/public_language_preference_test.php
php tests/translation_catalog_consistency_test.php
```

```bash
php scripts/check_source_documentation.php --strict --json
php scripts/check_source_documentation.php --changed --base=HEAD^ --json
```


See [native declaration contracts](docs/AGENT_AUTHORING.md#declaration-contracts).

```bash
php tests/gallery_visibility_model_test.php
php tests/duplicate_photo_detector_test.php
php tests/duplicate_photo_ledger_test.php
php tests/browser_upload_settings_test.php
php tests/gallery_public_paths_test.php
php tests/migration_consistency_test.php
php tests/migration_legacy_runner_compatibility_test.php
php tests/database_maintenance_test.php
php tests/database_maintenance_schema_repair_test.php
php tests/updater_safety_model_test.php
php tests/updater_resumable_state_machine_test.php
php tests/thumbnail_warmup_model_test.php
php tests/public_thumbnail_rendering_model_test.php
php tests/public_thumbnail_markup_test.php
php tests/hero_tag_theme_model_test.php
php tests/tag_metadata_mysql_compatibility_test.php
php tests/translation_catalog_consistency_test.php
php tests/lightbox_zoom_lifecycle_test.php
php tests/lightbox_zoom_integration_test.php
php tests/lightbox_zoom_translation_test.php
php tests/lightbox_zoom_quality_candidates_test.php
php tests/lightbox_zoom_quality_rendering_test.php
php tests/lightbox_zoom_quality_lifecycle_test.php
php tests/lightbox_zoom_quality_indicator_test.php
node tests/lightbox_zoom_model_test.mjs
node tests/progressive_thumbnail_renderer_test.mjs
```

```php
/**
 * Preserve the supplied selected record count.
 * @param int $count Selected record count.
 * @return int Preserved selected record count.
 */
function preserve_count(int $count): int { return $count; }
```

```javascript
/**
 * Preserve the supplied selected record count.
 * @param {number} count Selected record count.
 * @returns {number} Preserved selected record count.
 */
function preserveCount(count) { return count; }
```

```python
def preserve_count(count: int) -> int:
    """Preserve the supplied selected record count.

    @param int count Selected record count.
    @return int Preserved selected record count.
    """
    return count
```
