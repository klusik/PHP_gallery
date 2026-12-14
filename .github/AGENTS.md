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

## Capacity qualification admission and evidence

Use the central audit registry as the sole workload classifier and executor.
Ordinary FULL requires its bounded source, unit, functional, security and
integration regressions; it must not start full-scale capacity, stress, soak
or benchmark workloads directly or through nested wrappers. Add no workflow
YAML filename inventory. The central audit must validate effective discovery,
delegated owners, child arguments and profile admission, and fail closed for
unknown/conflicting classes or capacity execution from a non-capacity profile.

Admin log full-scale tests remain independently dispatchable through the
central `log-archive-capacity` and `log-export-capacity` profiles. Each profile
uses the original test owner with its explicit `--capacity` mode and preserves
the established complete assertions. Ordinary FULL executes each owner's
short default regression. Dispatch capacity work only on the exact prepared
candidate SHA after comparing it with the immutable base.

The qualification decision follows the changed dependency and ownership
closure, including services, models, SQL/schema, scheduling, persistence,
filesystem, compression, integrity, locking, shared runtime, test/config and
file add/remove effects. Do not select all PHP capacity tests for every PHP
edit; do not rely on filename patterns alone. An ambiguous impact is required
or must receive an explicit reviewed resolution. A disjoint candidate records
an authenticated `not_applicable` result for each capacity profile; this is a
decision, not SKIP, PASS, a waiver or missing evidence.

Require capacity work only for a demonstrated change to the workload, its
actual runtime/test dependencies, or the qualification contract. New releases,
version constants, routine application changes, ordinary regression assertions
and generated integrity metadata do not establish impact. Runtime-closure
membership alone is not evidence; compare immutable before/after content and
document the behavioral impact using trusted test ownership and dependency
evidence. Keep archive and export decisions independent. Resolve routine
changes precisely while retaining fail-closed handling for genuinely unknown
impact; do not introduce catch-all rules for tests, controllers, PHP files or
version bumps. Reports must explain each owner's decision, changed inputs,
evidence and unresolved dependencies. Qualify changes to the decision policy
once under the currently trusted policy; later disjoint changes use that now
trusted policy's ordinary decision.

Review every common qualification root with its consumers and transitive load
effects. Bind selected registration, admission, execution environment and
proven PHP reachability for each owner. Preserve effective lookup values and
catalog loader limits. Keep full identities for unresolved semantics and
record the source location of the fallback. Measure workload, dispatch counts,
analysis time and runner cost when changing a qualification contract.

Before a feature retry following an unexpected capacity dispatch, run the
read-only plan with the exact prepared candidate and installed develop SHA.
Use the execution closure for PHP include changes and generated plan changes.
An unobservable declaration load needs a closed graph proof that covers
callable names, file observers and top-level effects. Keep full runtime module
roots and any unproved load binding.

For each applicable capacity owner, build a trusted effective-input fingerprint
from both immutable trees. It includes the resolved workload, runtime and test
dependency graphs, generated plan, registry and policy inputs, and required
engine matrix. Unresolved edges prevent equivalence. Archive and export
fingerprints and decisions stay independent. The gate can discover and join
equivalent provider runs automatically, or accept an explicit run selection,
subject to the 14-day artifact retention window. Manual dispatch remains
supported. Revalidate the complete original successful invocation and all
required lanes, artifacts and attestations. The owner receipt binds original
and target SHAs, run/attempt, fingerprints and equivalence reason without
representing reused work as newly executed. Keep named states for
not-applicable, applicable/reused, applicable/fresh, unresolved/blocked and
failed. Exact automatic request markers and Git identity checks aid discovery
but do not prove equivalence by themselves.

The shared develop-integration concurrency group serializes admission for the
single protected target. Run read-only capacity planning alongside FULL. Require
successful ordinary FULL before admitting fresh automatic capacity work. Preserve
the exact frozen policy and its evidence. For an older workflow already running
capacity during FULL, cancel only queued capacity work exclusively owned by that
automatic attempt. Preserve started, manual, shared and reusable work. Keep exact
branch policy, declaration documentation and ABI/runtime compatibility as
independent qualification contracts and fingerprint inputs wherever applicable.

Required evidence is immutable and binds the base SHA, candidate SHA, workflow
revision, central classification/admission policy, owner-selected dispatch,
effective test inventory and arguments, required platform matrix, run/attempt,
and the original per-test outcomes and artifacts. Integration verifies that
the decision is current for the exact candidate and policy, every required
profile/test/platform passed when relevant, and the original evidence is
authenticated. Invalid, stale, incomplete or mismatched evidence blocks the
protected integration. Reuse is allowed only after verifying identical
relevant source/test/policy inputs and complete artifact identity; otherwise
rerun the selected qualification. Cost exceptions require named owner review,
workload measurements and a documented reason, and cannot waive correctness
or security coverage.

Audit all effective owners across PHP, Node, Chromium, WinApp, build/install
and benchmark workflows. Retain required lifecycle, compatibility and
security checks. Any reclassification must update the central audit owner,
dispatch/evidence validation and negative admission tests together. Never make
a capacity profile merely advisory while its result remains required for
relevant changes.

## Current operational sequence

1. Finish source, tests, permanent docs and membership staging; commit and push
   only the working branch authorized by the task under root AGENTS, with an
   exact ref and a checked
   remote-head lease. `candidate-preparation.yml` is currently **Basic source
   checks** on ordinary feature pushes: BASIC `--changed`, no preparation/FULL.
2. In **Integrate into develop**, select the intended main or feature workflow
   ref in GitHub and its source branch. The owner-selected feature workflow
   executes its changed tests/CI; it needs no preliminary main installation.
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
   candidate preflight refuses stale generated state. Bot commits do not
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

Before retrying, consolidate failed-owner results, deduplicating repeated
shards.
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

`qualified_run` is publish-only recovery: it skips candidate generation, FULL
and capacity dispatch while authenticating the identical candidate/tree/base,
original BASIC and FULL owners, capacity decision/evidence, run/attempt,
workflow identity and original artifacts. Changed or incomplete provenance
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
Bind the authorized owner's rationale to A and the comparison report digest.
An unresolved review or missing required evidence blocks protected publication.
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
