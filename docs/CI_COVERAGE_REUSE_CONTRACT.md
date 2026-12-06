# CI qualification and release ownership

## Current operational contract

Feature pushes and the final source squash receive hosted BASIC syntax and named
declaration checks. `scripts/audit.php` and its registries remain the sole test
orchestrator. BASIC is feedback; it does not replace complete integration.

Integration authenticates the exact successful BASIC check run and its
associated suite's branch, SHA and Actions App identity. GitHub may associate a
REST-created check with an earlier suite for that same source; that aggregate's
status does not establish BASIC success. The selected preparation run's own
`check_suite_id`, completed successful suite and unique `Basic source checks`
job remain the execution authority.

In **Integrate into develop → Run workflow**, select **main or the intended
feature branch** in GitHub's workflow-ref selector, then select the source
branch.
An explicit repository-owner dispatch authorizes that immutable workflow/test
revision. Ordinary test, registry and evaluator changes need no preliminary main
installation. The selected workflow actually executes its changed tests.

The final source must be one commit S above observed develop P. Unprivileged
selection also compares complete tracked WinApp installer inputs against the
exact current `main` tree. A changed runtime, asset, dependency, build/installer
input or version requires a canonical `winapp/VERSION` strictly greater than
main's version. Tests, `winapp/README.md` and `winapp/AGENTS.md` are excluded,
matching installer rebuild scope. Repeated integrations of one upcoming version
remain allowed because the baseline is main, never the preceding develop commit.
Missing/truncated trees or version blobs block admission before preparation/FULL.

Sealing and publication repeat this check against current main, retaining
`winapp_version` with the main SHA, both versions and input-change decision.
A further main move before the protected ref update refuses that write. Sealed
execution reuse cannot waive current version admission. Historical no-write
recovery retains its original compatibility protocol. Release continues to trust
qualified develop and does not introduce another version-bump decision.

Unprivileged hosted preparation generates runtime modules, inventory and manifest
in dependency order. The privileged publisher accepts only those generated files, leases the
feature head, folds them into one final A when necessary and obtains fresh
BASIC.
A separate authority checkout scans clean A with BASIC; candidate execution has
read-only permissions and no persisted write credentials.

FULL runs the complete required matrix on A: shared source contracts, portable
Node/WinApp, required Linux/Windows packaging, one complete shared-fixture
central PHP regression/runtime report for each of MySQL 8.4, MariaDB 10.11 and
MariaDB 11.4, four shards for each PHP 8.1/8.5 source environment, required
Chromium and the aggregate. Each database profile runs route/runtime probes
first on the freshly seeded fixture, then the complete PHP regression suite;
the central audit executes that registry order sequentially and appends its
checkout-integrity task last. Contract 5 has 18 actual native owners and 27
logical result rows. The aggregate derives each database's four modulo 4
assignments from its complete raw central report and retains each child outcome;
these derived rows are not native Actions jobs. Contracts 1–4 retain their
authenticated historical owner mappings. Failed, missing, duplicated,
cancelled or unapproved skipped mandatory outcomes are not successful evidence.
No TeX manual impact: this changes maintainer CI scheduling and evidence
contracts without changing user-facing behavior or release instructions.

The shared source owner validates both complete analyzer inventories for A
against the same admitted file set. Every reliable source-contract finding
fails this owner, including a finding in a historical file outside the diff.
The zero-only policy uses frozen provenance and a reviewed classifier. Advisory
review candidates remain visible alongside the required results.

The required shared source owner runs `python-import-policy` over the complete
admitted Python tree of candidate A. Either absolute rule, postponed annotations
or a function-local import, fails this owner and blocks the protected
fast-forward. This scan does not use Git history.

The WinApp partition coordinator still discovers the complete canonical
inventory and requires the exact disjoint child-ID union. An explicitly selected
child loads only its owned local test modules, validates every requested identity
against standard discovery in those modules, and retains normal module/class
fixtures and the selected-subset report marker. This removes repeated unrelated
imports without narrowing parent coverage, adding a parallel registry or changing
the existing 90-second child and 480-second whole-run limits. Fourteen serial
groups give the native viewer two consecutive slices. The four measured
filesystem and preload classes, paired native visuals and Tk shell focus each
keep their own child. Native Watcher restart has two exact subgroups for
late recovery and tray exit, and for ordinary retry and ambiguous upload
recovery. Four deterministic, class-preserving children cover the canonical
remainder. The shell class owns a real Tk
focus operation that caused Linux/Xvfb SIGSEGVs in hosted partitions 7 on runs
310 and 8621, losing 537 otherwise-discovered test identities. A fresh Tcl/Tk
process preserves the actual focus assertion while limiting any native crash
to that class. In both attempts of Windows run `46786222307`, the remainder
child reached 90 seconds while running the last native Watcher restart case.
The whole restart class took 39.27 seconds in complete Windows run
`46774279089`. It gets an exclusive child so its paced restart and retry do
not consume time assigned to unrelated tests. The coordinator weights the
measured slower remainder classes
using hosted Windows timings. The Qt visual-delegated suite uses the native Qt
and wide viewport costs observed in run `45991503477`. The complete ordinary
suite uses its own weights to cover the Tk-only Windows environment.

The issue 445 Windows, Linux and macOS Qt qualification uses a registered two-suite
split to keep the measured visual class outside the ordinary coordinator's
unchanged 480-second ceiling. `winapp-partitioned-no-visual` discovers the same
complete canonical inventory, reports the exact `VisualParityTests` IDs as
delegated, and runs every other identity in ten class-preserving processes
with the unchanged 90-second child cap. The following `winapp-visual-parity`
suite reads that exact retained report and runs each delegated ID through
standard unittest discovery in its own 90-second child. It rejects a different
selected set or Python runtime. Each Qt job requires both
central audit results on the same checkout, platform and SHA. The ordinary
`winapp-partitioned` suite remains a complete eleven-process run for other
callers. The split does not change visual assertions, per-test limits, or the
ordinary suite's coverage; reports bind the nonvisual and delegated sets into
one exact, disjoint canonical identity union.

The optional `command-help` diagnostic runs the exact centrally selected Help
cases on Windows and macOS with both toolkits required. The selected outcomes
bind to the feature SHA and its `origin/main` merge-base. The complete ordinary
inventory still discovers the same cases for integration qualification.

For issue 445 visual opt-ins and prepared candidates, macOS runs the ordinary
suite first on the existing matrix runner and uploads its exact-SHA audit
artifact. A separate fresh `macos-15` runner downloads that artifact and runs
only the registered visual suite with the same pinned Python/dependencies. The
central audit verifies the ordinary artifact's clean checkout SHA, Python
runtime and complete delegated test-ID inventory before selecting any visual
child. This prevents earlier ordinary tests from leaving host state before the
native capture while preserving the same-run source proof. The visual job does
not grant, dismiss or bypass operating-system privacy prompts; a prompt remains
visible evidence and causes the capture to fail. Without visual opt-in, the
existing advisory macOS ordinary job remains the only macOS source run.

Source/test imports
are bootstrapped explicitly in every independent process. Unknown, unsafe,
duplicate or missing IDs and incomplete process/report evidence remain failures.
An import failure during canonical discovery reports the original discovery
traceback before invalid synthetic unittest IDs can reach a child.
The #445 Windows core-only owner also checks out the immutable Tk baseline
under the hosted cache. A separate interpreter runs that revision's canonical
discovery adapter. The current partition coordinator compares those IDs with
actual child outcomes and retains the two SHAs, missing IDs and current skip
reasons in `winapp-baseline-inventory.json`. Its result supplements the existing
exact child union and native regression outcomes.
The portable owner uses Python 3.14.10 and installs the constrained WinApp
core manifest. Its workflow contract verifies the exact manifest invocation,
the dependency check, and direct constrained Pillow, ReportLab, pypdf and
polib coverage. Qt and frozen builder packages remain in their dedicated owners.
Within the portable profile, the central audit runs the existing complete
partitioned WinApp coordinator but retains the required `winapp` task identity.
This keeps the full canonical test inventory and existing child and whole-run
limits while avoiding the observed full-discovery timeout; no tests are skipped.

Contract 4 dispatches macOS packaging independently from the selected feature
workflow after preparation, with the same exact candidate A and immutable base
P. Its central `production-package` suite retains actual outcomes and diagnostics
in a separate Actions run. Runner queues, timeout, cancellation, failure or a
dispatch refusal never delay or fail required integration. The advisory run
cannot emit the protected required-check context or cancel required FULL through
concurrency. Required Linux/Windows packaging and every functional owner remain
mandatory. Historical contracts 1–3 retain their original required macOS owner;
verified immutable workflow bytes decide the contract, never a missing job.

The owner-selected feature dispatcher may publish the protected non-force FF
after that complete qualification. A feature push or an unselected pull request
does not authorize the write. GitHub branch protections remain enforced.

## Seal execution before publication

The read-only **Retain integration execution** job uploads the original
`develop-integration-execution/develop-execution.json` before any develop write.
`qualify_only` performs preparation and complete qualification without writing
develop. To finish later, supply its run ID as `qualified_run`.

An unselected issue 445 desktop workflow call leaves a skipped job row in
GitHub Actions. The execution seal admits at most one such row on the current
integration run and attempt. The required FULL inventory and the independent
desktop qualification evidence keep their existing ownership.

Reuse requires the identical candidate SHA, complete Git input tree and develop
base. The original native owner IDs, run/attempt, workflow revision, explicit
owner dispatch, independent BASIC report and complete provider-authenticated
archive are rechecked. A failed publication after successfully sealed FULL may
resume without another FULL. Changed source/test/generated inputs invalidate
reuse. Cancelled or superseded execution is rejected.

Integration records use schema 2 with `feature_qualification`: input tree,
independent BASIC plus original artifact identity, and original FULL execution
run/attempt/workflow SHA. Publication has its own run identity and
exact-candidate
Actions checks. Whole-tree input identity is the conservative shared closure;
release-owned generation does not become a new functional candidate.

A required-check propagation rejection receives at most six writes, separated
by two seconds, with fresh leases and evidence. Other or ambiguous API failures
remain failures; use sealed execution to recover rather than rerunning tests.
The unchanged required context is `Complete required CI matrix`, Actions app
15368. The final integration record is retained for provenance and diagnostics.

After the successful develop fast-forward and integration-record upload, the
publisher automatically deletes only the selected remote `feature/*` branch.
The deletion uses an exact candidate-SHA Git lease, so concurrent new commits
refuse cleanup and remain intact. `qualify_only` and `recover_existing` keep the
source ref. A cleanup failure does not undo the completed integration or its
retained evidence; inspect the final step before retrying cleanup.

The publisher exposes that verified FULL through both Checks and Commit
Statuses.
GitHub can omit dispatch-suite Checks from its branch-rule rollup despite their
successful REST response. Only the privileged publisher has `statuses: write`;
it authenticates the Actions creator in the creation response and binds the same
required context to the exact SHA/run. Before every FF it rechecks that
immutable
status ID, successful state and workflow URL, retaining `matrix_status_id`.
Combined Status omits creator; its unchanged ID binds the authenticated author.
Both representations use the same real FULL.

## CI-only installation on main

When the maintainer needs changes installed on main before the next release,
base a CI-only feature on observed main and dispatch **Basic source checks**
with
`install_ci`. Squash the complete prepared tree, including bot commits, to one
commit above observed main first. The workflow rejects multiple commits before
generation and stops before FULL if generation publishes a child; apply the
squash checkpoint and obtain fresh BASIC. FULL retains that final SHA.
This reusable path prepares the branch and runs FULL plus the
authoritative release audit. It requires all 28 native owners, unchanged
source/main leases, CI/test/docs-only scope and effective main protections.

Only after the original installation record is uploaded does the workflow issue
the required `Release qualification` check and open a bot-authored PR. One real
human approval and normal protected auto-merge remain mandatory. No temporary
transport workflow, hard-coded current SHA/version exception, tag or release is
created by installation. Product changes stay on the normal develop path.

## Release trusts protected develop

**A commit admitted to protected develop is qualified.** A separately authorized
release freezes source A from that branch. It does not rerun BASIC/FULL,
download
historical test archives, compare evaluator versions or requalify the preceding
release. Historical Actions artifact expiry cannot invalidate a new release.

The release workflow assembles B: version/date metadata, editorial patch notes,
all four maintained manual sources/PDFs, production inventory, final manifest,
conditional installer and complete attachments. It still detects build failure,
missing files and stale generated hashes. Those are assembly failures, not a new
source qualification stage.

Lifecycle schema 4 explicitly records `protected-develop-v1`, frozen source/tree
and assembly outcome. It carries no synthetic BASIC delta or invented FULL PASS.
Git operations bind the actual main/release heads, origin, existing stable tag,
reviewed Q, merge parents/tree and immutable tag. Untagged protected main
maintenance merges are followed through their first-parent history to the real
stable tag, without changing the tag or replaying maintenance tests.

The workflow opens the release PR. After one human approval it completes the
protected merge, version tag, safe develop synchronization and authenticated
attachment filling of an unpublished draft. Manual **Publish release** stays
separate. Parallel develop work blocks an unsafe synchronization, not a correct
already completed tag/draft.

After `DRAFT_READY` and retention of the completion artifact, a final same-run
job automatically retires the exact release ref with a Q lease. It independently
checks assembly/review, immutable M/tag, retained M ancestry on both protected
branches, uploaded asset sizes/digests and branch dependencies. Failed or
missing
proof blocks cleanup; incomplete synchronization keeps the ref. Cleanup retries
use immutable Q and the retained artifact, including after a lost delete
response.
Publication remains manual. The existing separately reviewed retirement path
continues to serve historical refs; automatic cleanup never sweeps them.

Release preparation links the frozen main history before review without changing
the prepared tree. Schema-4 completion fast-forwards unchanged selected develop
to the actual tagged main commit, using verified source ancestry, assembly
qualification and scoped Actions status authority. Equal trees with different
histories do not qualify as synchronized. No commit is generated for this step.
The permanent receipt binds the actual main result/tree/base;
future initialization trusts protected develop instead of reopening historical
reconciliation archives. Only the post-assembly observer handles approval.

The target develop ruleset retains deletion/non-force protection, strict exact
Actions checks and no bypass while admitting reviewed main merge ancestry.
Historical linear policy remains readable for ordinary feature integration, but
release readiness and PR creation explicitly block it. Installing the example
policy or migrating already divergent refs needs separate maintainer action;
candidate execution never changes GitHub settings or forces a protected ref.

## Compatibility and acceptance

Readers retain historical integration schema 1, authority-update records and
release schemas 1–3 for immutable old evidence. Their old proof requirements
apply to those records; they are not prerequisites for new schema-4 releases.
Historical finite pins remain historical compatibility, never new permissions.

The registered feature qualification fixture exercises owner-selected feature
execution, complete adverse owner outcomes, corrupted archives, changed inputs
and publication recovery. Existing real-Git release/approval/tag/asset fixtures
retain their meaningful negative assertions. Update workflow consumers with the
changed ownership; do not weaken product assertions or add baseline debt.

Operational acceptance requires hosted feature qualification and the reviewed
installation. Report the exact candidate/base/workflow/run, required owner
results, repair iterations, avoidable FULL starts and unperformed live lifecycle
coverage. Human approval, publication and production smoke tests remain
distinct.
