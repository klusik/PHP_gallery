# CI and GitHub automation instructions

Read [root AGENTS](../AGENTS.md), the relevant [TESTING.md](../TESTING.md)
section
and [CI_COVERAGE_REUSE_CONTRACT.md](../docs/CI_COVERAGE_REUSE_CONTRACT.md).
These rules also apply to CI/audit/evidence owners under scripts/ and tests/.
The root branch authorization and prohibition on agent develop/main writes apply
throughout. Feature edits never authorize themselves as protected CI authority.

## WinApp Qt-only qualification

Apply the [Qt-only runtime policy](../docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy)
to active workflows and evidence. Remove discovered Tk/Tcl setup, selectors,
fixtures, benchmark invocations and fallback qualification in the same change.
Preserve historical baseline IDs and immutable evidence for retirement or
upgrade checks; never make obsolete Tk paths part of current qualification.
Exercise affected native Qt and shared tests through the central audit, retain
exact identities, and do not count skipped Qt cases or missing reports as a
native pass. Hosted BASIC must run the whole-tree `python-import-policy`
suite before the retained BASIC profile; both must pass. Preserve its separate
JSON evidence and keep the shared FULL source-contract owner blocking. Do not
allowlist retired imports, weaken coverage or change historic report identities.

## Owner-requested Admin log capacity

The repository owner ended automatic Admin log capacity qualification in #490
because repeated false activations, instability and cost delayed routine
integration. Develop integration and release preparation have no capacity
planning, dispatch, wait, evidence authentication or reuse step. Ordinary
BASIC, FULL and protected publication apply, including changes to log archive
or export. Select an authorized integration workflow revision with the current
capacity policy.

Use the central audit registry for workload classification and execution. FULL
keeps the short archive and export regressions along with source, functional,
security, database and platform coverage. Classify delegated children and
verify the actual arguments. Unknown or conflicting classifications and
capacity execution from a routine profile fail the audit contract.

The repository owner can directly dispatch **Isolated gallery workflows**
from the current policy revision with `log_capacity` set to `archive`,
`export` or `all`, a full prepared `checkout_ref` and its immutable
`source_base`. Admission and each workload job check both the original and
triggering actor, including failed-job reruns.
It runs the central `log-archive-capacity` or `log-export-capacity` profile
on each pinned database engine with the original 200,000-row workload, full
assertions and authenticated report metadata. Report the measured result of
each requested lane. Historical reports remain available by original run
and SHA. See the [CI coverage contract](../docs/CI_COVERAGE_REUSE_CONTRACT.md#owner-requested-admin-log-capacity).

If a proposed change can materially affect capacity, tell the owner which
behavior and workload are affected and recommend the relevant archive or
export test. Run it only on an explicit owner request.

## Current operational sequence

1. Save meaningful batches on the authorized working branch under the
   [working push procedure](../TESTING.md#remote-work-checkpoints). Ordinary
   pushes receive BASIC feedback for their exact SHA and may also match a scoped
   CI trigger such as the website preview. Protected integration is dispatched
   separately. Finalize source, tests, permanent docs and membership staging,
   then use [targeted workspace checks](../TESTING.md#agent-execution-rule)
   to diagnose ordinary implementation failures before protected dispatch.'"
2. In **Integrate into develop**, select the authorized feature workflow ref
   and its source branch. This executes the approved workflow revision with the
   hosted profile gates even when main still holds an earlier release revision.
   Select one S directly above observed develop P. The prepared-BASIC dispatcher
   adopts only the newest authorized run for that exact branch/SHA, including
   queued or active work; a terminal failure blocks. After an ambiguous dispatch
   reply, reconcile provider run identity and bounded visibility before deciding
   whether evidence exists. Never blindly dispatch again. If preparation changes
   S into A, authenticate BASIC for exact final A before FULL.
3. Hosted preparation generates runtime modules, inventory and manifest;
   publishers
   recheck source/develop leases. The reviewed automatic mode conditionally
   replaces
   only the selected feature commit using its exact old SHA, retains the
   prepared
   tree above P, then dispatches and authenticates fresh BASIC before FULL.
   Read-only
   candidate preflight refuses stale generated state. The read-only inherited
   BASIC job runs canonical authoring and disposable local-integration on final
   A before FULL. Both profiles must pass and retain their exact-source reports.
   No duplicate complete agent-workspace audit is required. Bot commits do not
   recursively trigger qualification; the caller invokes the reusable matrix.
4. Apply the manual squash checkpoint below when automatic mode is disabled or
   unavailable in the installed workflow and preparation publishes a child.
   FULL qualifies exact A. Seal execution before publication; `qualify_only`
   leaves
   develop unchanged, and `qualified_run` reuses sealed identical A/P after a
   publication failure. Changed inputs require new execution. Agents never
   dispatch protected integration without maintainer authorization.
   Publish and recheck both the exact-SHA Checks and Actions Commit Status for
   the required context; dispatch-suite Checks alone can be absent from GitHub's
   branch-rule rollup. Grant `statuses: write` only to that verified publisher.
5. A separately authorized release trusts frozen A from protected develop and
   assembles B without another source audit or historical qualification replay.
   Preserve assembly integrity, Git leases, approval, merge/tag and draft
   boundaries.
   Retain frozen main before review with the same prepared tree. After approval,
   FF unchanged develop to the actual tagged main commit: require develop =
   main,
   not merely equal trees. Never manufacture a content-copy synchronization
   commit. Block incompatible history protection or concurrent work; never
   force.
   Keep assembly-bound status/proof distinct from new functional FULL.

Before another hosted run, consolidate failed-owner results across shards and
reproduce the failure with the affected local owner where its environment is
available.
Record cause (source/test/contract/infrastructure), evidence, repair, equivalent
consumers and remaining uncertainty in the working summary; repair the complete
related class. Justify changed expectations against production behavior and
retain
negative/security assertions. This review does not replace hosted qualification.

BASIC remains syntax plus changed named-declaration docs. The read-only
candidate preflight now runs the cheap immutable-base changed-source header
check alongside generated-state and workflow integrity checks before expensive
owners. The required shared source owner still enforces complete inventory,
whole-tree header/source contracts and zero reliable findings on the exact
candidate; the early subset does not replace or weaken it. Review complete
new/moved headers before committing; existing scanners remain the rule owners.

`qualified_run` resumes publication using a successful execution seal. It
skips candidate generation and FULL, and authenticates the identical
candidate/tree/base, original BASIC and FULL owners, run/attempt, workflow
identity and retained artifacts. Changed or incomplete provenance
blocks. A lost provider reply requires authoritative state reconciliation
before another protected write. A post-publication cleanup failure is separate:
`cleanup_run` starts an owner-dispatched cleanup-only invocation, authenticates
the retained successful publication record/checks/status and current
`develop == candidate`, then deletes only the exact leased source branch. It
cannot publish or rerun qualification; moved source refs remain intact.

The adverse-path integration diagnostics job is read-only, advisory, and has
no downstream consumers. It summarizes frozen S/P/A, run/attempt, phase,
owner outcomes, available queue/elapsed timing, artifacts and a recovery hint.
Unavailable provider fields remain unavailable; diagnostics never establish a
missing required PASS.

## Squash checkpoint after preparation

After maintainer-controlled installation of the automatic mode, the integration
input `auto_squash_generated` defaults to true. It authorizes only the exact
selected feature-ref replacement: preserve the original message, record
`Prepared-From`, and bind fresh BASIC/native checks and FULL to the new SHA.
No-op preparation preserves SHA. Recovery and CI-authority updates retain their
existing paths. Failure, timeout or moved refs stop; do not retry writes
blindly.
Feature source alone does not install this behavior into main.

Count every generated bot commit. Only when installed automatic mode is disabled
or unavailable and preparation publishes a child, stop before expensive FULL and
use the separately authorized manual checkpoint: fetch its head, preserve the
prepared tree, squash the feature onto the same observed develop base, and
verify
tree identity (plus reviewed fixes), exact parent, one commit and clean
checkout.
Push with the exact old-head `--force-with-lease`, obtain fresh BASIC and retry.
Repeat if another child appears; idempotent preparation and FULL must retain the
final one-commit candidate that integration will fast-forward.

## Workflow authoring and evidence

- `scripts/audit.php` remains the only test orchestrator; use its registries,
  profiles and explicit delegation. Do not add YAML-maintained test lists.
- Put complete native attribution headers on new shell/PowerShell, MJS/JS, YAML
  workflow copies and composite actions: Project, Repository, actual File path,
  Module Type, Purpose, Responsibilities, Author and License. Correct archived
  workflow paths too. BASIC cannot waive whole-tree/header regression contracts.
- Update every literal runtime/matrix expectation with the owner change. Keep
  strict assertions and retain failed preflight child logs in hosted artifacts;
  an exit code without the referenced diagnostic is insufficient.
- A reusable FULL job below optional ancestors needs an explicit status function
  and direct dependency success conditions. Cover skipped optional ancestors and
  adverse direct dependencies. Require published SHA = selected one-commit
  source
  before FULL; generated children go through the squash checkpoint.
- Current contract 5 requires Linux/Windows packaging among 18 native FULL
  owners. Three shared-fixture database jobs each retain one complete central
  regression/runtime report; the aggregate proves their exact four-way logical
  test assignment, preserving exactly 27 logical result rows without relabeling
  them as native jobs. Contract 4 and earlier retain their historical owner
  maps. Dispatch advisory macOS from the selected feature workflow on the exact
  prepared SHA/base in a separate run. Unless `fresh_advisory_macos` is
  explicitly selected, adopt one matching authenticated active or successful
  run. Failed/cancelled runs are not reusable; an ambiguous matching history
  returns a nonblocking refusal, and explicit fresh dispatch remains available.
  Preserve its real result; runner waits, failure, timeout or
  dispatch refusal cannot block integration or share the protected aggregate
  context/concurrency. Historical contracts 1–3 retain mandatory macOS through
  authenticated immutable workflow bytes.
- Bind delegated suites and every PHP shard to the same exact candidate. Require
  all native owners in aggregates and authenticated readers. For contract 5,
  authenticate the database service image against its engine axis and prove
  each derived row matches the exact modulo-four assignment from its complete
  raw report. Preserve exclusive barriers and private resources.
  Distinguish separate runner jobs from processes sharing one runner.
- Inspect compact summaries first, `source-failures.md` once for a failed batch,
  linked JSON for full evidence, and raw logs only for FAIL/BLOCKED/material
  SKIP.
  Keep missing/skipped/cancelled/stale mandatory jobs distinct from success.
- Record workflow URL, exact branch/SHA/base, required owners and manual/missing
  coverage. Preserve complete original artifact bytes/provider identity and
  never
  fabricate missing bypass-policy inventory. Missing history/base is BLOCKED.

## Authority changes and release controls

An explicit owner dispatch authorizes the selected feature workflow/test
revision.
Require the actual native FULL owners and independent BASIC on the final
candidate;
do not require candidate audit/registry bytes to equal main/develop. Preserve
historical `authority_update` readers for old records, not as a prerequisite for
new work. Runtime-plan qualification uses the comparator, route budgets, and
historical snapshot from immutable develop P. Keep the paired request evidence
for P and the exact prepared A in the native FULL reports. Review structural or
policy changes against their retained dependency diff and measured resources.
Before requesting owner review for a protected PHP change, check whether
publication proved equivalent attribution prose from immutable provider trees.
The installed develop verifier owns this narrow proof. It requires the same
runtime plan, executable bytes, line positions, annotations and qualification
inputs. For changes outside the proof, bind the authorized owner's rationale to
A and the comparison report digest. Preserve the existing publication gate and
GitHub required status.
Keep historical readers bound to the workflow that produced their evidence.

For a CI-only main installation, base the feature on main and dispatch
**Basic source checks** with `install_ci`: complete FULL plus release audit
produces
a bot PR under unchanged human-review protections. Squash onto observed main
first, including bot commits; preparation must retain that SHA before FULL.
If it publishes a child, stop at the checkpoint and obtain fresh BASIC after
squash.
No temporary transport or
version-specific exception is needed.
[Historical notes](../docs/AGENT_CI_HISTORY.md)
never authorize protected writes.

Before CI-only main installation, preserve the stable tag and actual main base.
Release predecessor discovery follows protected main's first-parent merge
history
to the existing stable tag without replaying historical tests or adding version
pins.
Create release branches only when separately authorized.
An erroneous unpublished attempt/source must be preserved in explicit archive
refs before an authorized leased branch replacement; never rewrite its origin or
evidence. Existing tags/assets/publications stay immutable; routine ref pruning
is not part of delivery.

Release lifecycle changes must read the complete RELEASE_LIFECYCLE.md contract:
human exact-candidate approval, protected merge M/tree(Q), immutable tag and
idempotent unpublished draft remain separate stages. Preserve create-only
verified
assets, bounded transport retries, lost-response inventory reconciliation and
post-tag recovery without rollback. Parallel develop work blocks reconciliation,
never the completed tag. Agents do not publish, bypass policy or perform
protected
writes. GitHub issue titles, bodies and every comment are always English.
