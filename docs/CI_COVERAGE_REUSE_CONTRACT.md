# CI qualification and release ownership

## Current operational contract

Feature pushes and the final source squash receive hosted BASIC syntax and named
declaration checks. The same fail-fast audit step first runs the complete
`python-import-policy` suite, including Qt-only enforcement, and retains its
separate JSON evidence. The historical central BASIC profile/task list stays
unchanged for inherited evidence readers. Failure or incomplete coverage in
either command fails the hosted BASIC job. `scripts/audit.php` and its registries
remain the sole test orchestrator. BASIC does not replace complete integration.

Before the reusable ordinary matrix starts, read-only `candidate-preflight`
checks the exact checkout, generated-state freshness, workflow integrity and
the cheap immutable-base changed-source native-header contract. That early
header check is a narrow blocker; the shared `source-contracts` owner still
runs the full source/header, declaration, inventory and policy contracts on
the candidate. Do not remove or narrow shared coverage because the preflight
found the same path.

The prepared-BASIC dispatcher first adopts the newest authorized run for the
exact feature branch and prepared SHA, whether it is queued, active or
successful. A terminal failed/cancelled run blocks; it is not silently
redispatched. After an ambiguous dispatch reply, reconcile the workflow-run
index against branch, SHA, workflow path, event, owner/bot actor and attempt;
bounded transient reads are allowed, but a second mutating dispatch is not.
Provider visibility that cannot be reconciled blocks with a specific
diagnostic. Once preparation changes the candidate SHA, only fresh BASIC for
that final SHA can qualify it.

## Regression and capacity qualification

Every effective test owner is classified in the central audit inventory by
owner, purpose, workload class and permitted profile. Workload classes are
source/unit contract, functional/integration regression, and
capacity/stress/soak/benchmark. Classification covers delegated children,
recursive discovery, wrappers and build/install tools; an unclassified or
conflicting execution fails its audit contract. Workflow YAML is not a second
test registry.

Ordinary FULL always runs the short, real functional and security regressions
needed for the candidate. It must not execute a full-scale capacity workload
directly or through an aggregate, test wrapper, discovery path, database lane,
retry or resume. The two Admin log test files retain their complete 200,000-row
capacity workloads and assertions. Their no-argument invocation is the short
regression variant, and the explicit `--capacity` variant is admitted only by
the corresponding central `log-archive-capacity` or `log-export-capacity`
profile. Both use the production owner/entrypoint and preserve real database,
filesystem, scheduler, process and artifact behavior. The archive and export
regression dataset sizes follow their respective internal boundaries, not one
shared arbitrary row count.

Capacity profiles remain independently runnable on request and are mandatory
when candidate changes can affect their contract. Compute relevance from an
immutable base SHA to the exact candidate SHA using central dependency and
ownership contracts. Consider service/model call paths, schema and SQL,
scheduler/admission, checkpoint persistence, filesystem/storage, compression,
verification/integrity, locking/concurrency, shared runtime, test/config
changes, and path additions, renames or removals. An existing PHP view can be
classified as disjoint when both generated plans register it and exclude it
from the archive, maintenance and Admin Logs dependency closures. The gate
preserves both paths of a rename and treats unresolved changes conservatively.
When impact is unclear, require the relevant profile or record an explicit
reviewed resolution. A disjoint candidate records authenticated
`not_applicable` evidence per profile. That decision is distinct from SKIP,
PASS, waiver and missing evidence.

Capacity qualification requires a demonstrated change to a workload, its
actual runtime/test dependencies, or the qualification contract. A new release,
version constant, ordinary application change, routine regression assertion,
or generated integrity metadata does not establish impact. Runtime-closure
membership alone is not evidence: compare immutable before/after content and
explain the behavioral effect using trusted test ownership and dependency
evidence. Keep archive and export owners independent. Resolve routine changes
precisely while retaining fail-closed handling for genuinely unknown impact;
do not add catch-all rules for tests, controllers, PHP files or version bumps.
Each integration report must give the base and candidate SHAs, changed paths,
per-owner classification and reason, dependency evidence, unresolved inputs,
dispatch/reuse rationale and final decision for archive and export. A qualified
change to this decision policy must be qualified once under the currently
trusted policy; later disjoint changes use the now-trusted policy's ordinary
impact decision. Applicability and equivalence are separate per-owner decisions.
The trusted evaluator fingerprints the effective workload from immutable trees,
including resolved runtime and test dependency closures, generated plans,
workload parameters, registry/policy inputs and required engine matrix. It
compares original and target fingerprints under the same frozen develop parent;
unresolved inputs block equivalence. Archive and export may therefore reuse
independently when one owner's inputs remain identical. This is owner-level
qualification evidence reuse, not reuse of ordinary FULL or a relaxation of
the candidate/base requirements for protected publication.

Shared source containers contribute their executable inputs per owner. The
central registry contributes the selected capacity row, test requirements and
launcher/admission logic. Routine rows can change independently when their
declarations are inert. Workflow projections retain admission for all jobs and
complete blocks for jobs that can participate in capacity execution, authority
or publication. Include transitively loaded helpers that can affect those
blocks. Evaluate a new shared root by tracing its actual consumers.

For loaded PHP, bind top-level effects and the reachable declarations. Keep
complete source whenever a callable target or load boundary cannot be proved.
The workload graph distinguishes a literal, unused-result `require_once` from
the behavior of its target. A complete owner graph may omit that load and its
file identity when the target contains only unobservable project declarations
and similarly proved loads. The same projection determines the owner's order
and source edges in valid generated runtime metadata. Selected module roots,
observed callable names, top-level effects, observable file loads and
unsupported or unresolved inputs retain their identities. The impact report
keeps the original Git object identities and the reason each owner excluded
the declaration files.
For a modified standalone deployment PHP page, compare regular objects of
the same mode and verify the request and document envelope in both trees.
Require complete, equal capacity inputs and prove the disposable source copy
and loopback startup boundary. The checkout PHP execution scope follows loads
through the registered workload and its helpers. A call to an application
declaration loaded from the validated copy retains that filesystem origin.
Keep root entries selected by either owner, entries copied into either
fixture, and explicit or unresolved checkout observations in qualification.
The recorded standalone page decision identifies both Git objects. Other
root PHP changes remain subject to the ordinary conservative path rules.
Catalog input identities include the effective owner lookup values, fallback
readers and the supported parser and resource shape. Named probes for dynamic
lookups report their source sites. Compare actual mode and object identity as
well as the projection. Root-anchored ignore rules can be independent when
they cannot match any consumed checkout or disposable fixture source path.

Input equivalence also includes the execution environment. Capacity jobs use
the pinned checkout, PHP setup and artifact-upload action revisions, plus
digest-pinned database images. The trusted evaluator observes the target PHP
patch, hosted runner OS/image version and architecture. Version-2 capacity
attestations bind each lane's observed PHP patch, runner identity and database
image digest alongside the authenticated central audit report. Reuse requires
every original lane for that owner to match the trusted target observation and
the declared engine matrix. If the target probe is unavailable, or any lane's
PHP patch, runner image/architecture or database digest differs, the old result
is not equivalent; qualify that owner afresh. Do not infer the target runtime
from an old artifact or from mutable action/image tags.

Schema-1 attestations remain readable for the transition in which the trusted
develop parent still dispatches the prior capacity workflow. Such evidence can
support a fresh exact-candidate result under that transition workflow; it does
not establish cross-SHA environment equivalence because it has no authenticated
runner/database identity. Once the version-2 producer is trusted, only its
complete environment-bound attestations can be reused across sibling SHAs.

Selection and publication run the capacity evaluator from the immutable
protected develop parent. Integrate changes to that evaluator through the
previously trusted workflow before relying on its decisions. The
`log-capacity-impact` Actions artifact records the Git objects behind each
decision, including `not_applicable`, with its dispatch count and any reuse
reason. The integration record binds the report digest and provider artifact
identity. Publication recomputes the impact and authenticates the report bytes.

The immutable qualification evidence binds base and candidate SHAs, workflow
revision, central policy/classifier version, authorized owner dispatch,
effective test inventory and arguments, required platform coverage, run and
attempt identity, and original per-test results/artifacts. Protected
integration validates relevance, completeness, authentication, exact identity
and required PASS results. Any relevant missing, failed, stale, invalid or
mismatched result blocks integration. Evidence reuse requires identical
relevant code, tests, configuration and policy inputs and verified artifact
identity; historic success for the same test name is not sufficient. Run a
fresh qualification when reuse cannot be proved. A capacity cost exception
requires named owner review, measurements and documented rationale, and does
not waive correctness, security or lifecycle coverage.

The gate discovers eligible provider runs automatically, can join compatible
in-flight work, and also supports an explicitly supplied evidence run. Discovery
is bounded to the 14-day evidence window. A marker is only a lookup
aid: Git identities and the full successful original run/attempt, workflow,
owner/engine jobs, reports, attestations and provider artifacts are
independently authenticated. The receipt identifies original and target SHAs,
the owner fingerprint comparison and the evidence provenance. Reused work is
never represented as having executed against the target SHA. The prepared
candidate still needs its own BASIC and FULL.

Apply the same classification to PHP, Node, Chromium, WinApp, build/install
and benchmark owners. A longer runtime alone does not make a functional,
security or compatibility test a capacity test. Reclassification must keep
ordinary required behavior covered and update central admission checks,
effective-inventory validation, evidence rules and negative tests together.
Those negative tests reject an unclassified or renamed capacity workload,
direct or nested invocation from FULL, duplicate qualification, optionalizing a
required profile, and missing, failed, stale or mismatched relevant evidence.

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
admitted Python/PYW/spec tree and WinApp requirement inputs of candidate A.
Postponed annotations, function-local imports and actual retired Tk dependencies
fail this owner and block the protected fast-forward. This scan does not use
Git history, changed-only scope or a debt baseline. The same policy runs before
hosted BASIC. See [Qt-only enforcement](WINAPP_GUI_BACKENDS.md#automatic-enforcement).

The WinApp partition coordinator discovers the complete canonical current
inventory and requires the exact disjoint child-ID union. Selected children
load only their owned test modules, validate identities against standard
discovery and retain module/class fixtures and selected-subset reports.
Unknown, duplicate or missing IDs, discovery errors and incomplete
process/report evidence remain failures. Do not relax time budgets or
remove coverage to obtain a pass.

Current WinApp is Qt-only. The ordinary partitioned suite exercises shared
domain behavior and supported Qt tests through the central audit. The
portable core owner uses the constrained Python 3.14.10 dependencies; report
dependency/platform skips separately. Native Qt qualification installs the
declared Qt dependencies and requires the exact passing structured report
after artifact retention. A successful portable job is not proof of native
Qt coverage. The Windows issue 445 baseline-backed owner compares the
pinned published 2.1.2 inventory against the current candidate using the
explicit retired-test manifest. Preserve historical proof and verify
replacement coverage for shared behavior. Baseline-free and
baseline-backed report schemas retain their separate ownership checks.

The former Tk-only and paired visual-delegation routes, backend-switch
fixtures and historical partition weights are not current qualification
instructions. Preserve dated evidence and use the registered Qt-only
owners for native visuals, Help, gallery, Watcher and installed upgrade
checks. If obsolete Tk invocations or selectors are discovered, remove
them in the same change; preserve useful assertions in Qt/shared tests.
See the [Qt-only policy](WINAPP_GUI_BACKENDS.md).

Contract 4 dispatches macOS packaging independently from the selected feature
workflow after preparation, with the same exact candidate A and immutable base
P. Its central `production-package` suite retains actual outcomes and diagnostics
in a separate Actions run. Runner queues, timeout, cancellation, failure or a
dispatch refusal never delay or fail required integration. The advisory run
cannot emit the protected required-check context or cancel required FULL through
concurrency. Required Linux/Windows packaging and every functional owner remain
mandatory. Historical contracts 1–3 retain their original required macOS owner;
verified immutable workflow bytes decide the contract, never a missing job.

Before dispatch, it searches the exact branch/SHA for a matching workflow
identity, immutable source base, provider actor/title and single advisory job.
One authenticated queued/running job or successful completed job is adopted;
failed/cancelled runs are not reused. Multiple or incomplete matching records
produce a bounded nonblocking refusal. `fresh_advisory_macos` deliberately
bypasses reuse and requests a new advisory run.

The owner-selected feature dispatcher may publish the protected non-force FF
after that complete qualification. A feature push or an unselected pull request
does not authorize the write. GitHub branch protections remain enforced.

## Seal execution before publication

The read-only **Retain integration execution** job uploads the original
`develop-integration-execution/develop-execution.json` before any develop write.
`qualify_only` performs preparation and complete qualification without writing
develop. To finish later, supply its run ID as `qualified_run`.

An unselected issue 445 desktop workflow or isolated capacity call can leave a
skipped job row in GitHub Actions. The execution seal admits each known skipped
placeholder at most once on the current run and attempt. The separate capacity
gate must succeed and the normal FULL inventory rejects any capacity execution.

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
publisher automatically deletes only the selected remote `feature/*` branch
with an exact candidate-SHA lease, so concurrent new commits refuse cleanup and
remain intact. `qualify_only` and `recover_existing` keep the source ref. If
cleanup fails after publication, use the `cleanup_run` input in a new
owner-dispatched workflow from protected `develop`, naming the retained successful
publication run. This cleanup-only path authenticates the original publication
attempt, schema-2 integration record, complete paginated Checks, exact status and
current `develop == candidate`, then deletes only the leased source ref. It
cannot publish to develop or repeat FULL/capacity work. A cleanup failure does
not undo the completed integration or its retained evidence; a moved source
branch remains intact.

The publisher exposes that verified FULL through both Checks and Commit
Statuses.
GitHub can omit dispatch-suite Checks from its branch-rule rollup despite their
successful REST response. Only the privileged publisher has `statuses: write`;
it creates the required context once, then reconciles the combined status and
the bounded immutable status history to authenticate the Actions bot creator,
exact SHA, state and workflow URL. It never blindly repeats a status POST after
an ambiguous reply. Before every FF it rechecks that immutable status ID and
provenance, retaining `matrix_status_id` and `matrix_status_target_url` in the
record. Both Checks and Commit Statuses represent the same real FULL.
After creation, the publisher reads each Check's exact external ID and the
Commit Status rollup and history within bounded windows. If GitHub temporarily
omits a record, it waits for the exact ID using read-only requests.

`qualified_run` is publish-only recovery for an already sealed successful
execution. It reuses the authenticated original BASIC and FULL provenance,
including the FULL owner set, capacity decision/evidence, run and attempt,
workflow identity, artifacts and candidate/base/tree. It does not generate a
new candidate, dispatch FULL, or rerun capacity qualification. Preparation is
skipped; the exact candidate and source/develop leases are revalidated before
the protected publication. Any changed candidate, base, tree, invalid seal,
missing original artifact or failed owner blocks reuse. If a later API reply is
lost, reconcile provider state before attempting another protected write.

## Integration diagnostics and timing observations (#476)

The ordinary adverse-path diagnostics job is read-only, has no downstream
consumers and cannot gate qualification or publication. It summarizes frozen
S/P/A and workflow identities, current phase/run attempt, queue and elapsed
times, owner start offsets/results, failed steps and available artifact
identities. It runs for failed, cancelled, incomplete and missing-predecessor
paths; it is not a continuous timing collector or a substitute for provider
records. Provider/API reporting failure remains advisory. Separate setup,
test, artifact and cross-workflow wait durations only when the provider records
expose those boundaries; otherwise report them as unavailable rather than
estimating them.

Portable WinApp retains a progress report through discovery and each partition.
It identifies the last started child and its log when execution stops before the
complete report. Required Chromium retains its existing per-fixture diagnostics.

The #476 long-term check is based on 30 naturally occurring, comparable
ordinary FULL-plus-publish runs after the relevant change. Do not dispatch runs
to fill the sample. Capture each parent workflow's exact run and attempt, source
S, prepared candidate A, immutable develop base P, workflow SHA, final
conclusion, `develop-integration-execution` seal and `develop-integration-record`. Fetch job
records for the exact attempt (including paginated `/attempts/{attempt}/jobs`)
and preserve native job IDs, names, conclusion, timestamps and URLs. Include a
sample only when it completed the ordinary fresh FULL path and successful
publication; exclude `qualify_only`, `qualified_run`, `recover_existing`,
cleanup-only, failed/incomplete, diagnostic-only and fresh-capacity executions.
Record exclusions and their timing and conclusions separately.

For each included run report dispatch-to-completion elapsed time, parent
workflow active span, FULL wall time and critical path, sum of native FULL job
time, and per-owner queue/setup/test timing when available. Keep provider queue
time and waits on other workflows separate from active runner work. Report
provider-accounted minutes only when explicitly available; summed job seconds
are runner time, not billed minutes. Report fresh capacity dispatch/runtime,
advisory macOS, BASIC, and any queue/wait components in separate columns or
tables; never fold them into ordinary FULL time. Preserve the raw run/job links
and publication record identifiers alongside any derived table.

At n=30, publish sample count and missing-field counts, median and nearest-rank
P95 for elapsed and runner-time measures. Report per-run observations and
relevant failures alongside the ordinary-success cohort. Compare with the preserved historical baseline
and reference timing from run 48745783959 only as context, clearly labeling
different contracts and non-comparable fields. Existing elapsed estimates or
the 30-item timing helper alone do not prove this acceptance criterion.
Until 30 comparable natural runs exist, leave the observation item open and
make no claim that the elapsed-time goals have been met.

The eight PHP source jobs use a depth-two checkout for an explicitly pinned
ordinary develop integration. The job verifies A, its sole parent P and
ancestry before the existing audit. It fetches full history if the available
shallow objects cannot establish P, then checks the exact identities again.
Other callers use full history. The matched diagnostic found checkout changes
of 15.46s to 4.38s on PHP 8.1 Unicode and 11.53s to 3.46s on PHP 8.5 ASCII.
Each pair used the same A/P/W and preserved all 114 selected child identities,
invocations and expected skips in shard 1 of 4. These are sample checkout
durations for two representative lanes. [Matched diagnostic](https://github.com/klusik/PHP_gallery/actions/runs/48758035254)

## Capacity admission and FULL failure lifecycle

All develop integrations share one `develop-integration` concurrency group with
`cancel-in-progress: false`. Admission and protected publication are serialized
for develop. A read-only job derives applicability from the frozen develop
policy while ordinary FULL runs. The capacity gate accepts that job's sealed
non-applicability report or checks for authentic evidence after ordinary FULL
succeeds. It dispatches only an applicable owner still lacking evidence. This
adds the FULL interval to the critical path of fresh capacity qualifications.
Failed FULL attempts consume zero new capacity runner time. Compare actual
provider job times by disposition and record the time spent analyzing inputs
and authenticating evidence independently.

When a frozen workflow runs capacity alongside FULL, the existing failure
lifecycle may cancel queued capacity work carrying the exact exclusive
integration and attempt marker. It preserves started, shared and manual work.
Completed successful evidence remains reusable after unrelated FULL or
integration failure. A later candidate still needs its own successful BASIC
and FULL and a complete result for every applicable capacity owner.

The capacity receipt reports one state per owner: `not_applicable`,
`applicable_reused`, `applicable_fresh`, or a concrete unresolved/blocked or
failed outcome. The integration record also retains exact dispatch counts and
the original evidence identities. Do not claim hosted success or measured time
savings from local fixtures or policy tests.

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
