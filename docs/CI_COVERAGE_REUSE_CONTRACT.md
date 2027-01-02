# CI qualification and release ownership

## Current operational contract

Follow [push procedure](../TESTING.md#remote-work-checkpoints) and the
[ordered execution rule](../TESTING.md#agent-execution-rule).

| Boundary | Required evidence |
| --- | --- |
| Feature push or final squash | Hosted BASIC first runs full `python-import-policy` including Qt-only with separate JSON, then changed PHP/JS/MJS syntax and named declarations against the frozen ancestor. Count languages separately. Record evaluator/parser/config-triggered whole-tree fallback. Missing base, incomplete inputs or failure blocks. Preserve historical BASIC task lists for inherited readers. |
| Prepared candidate | [Authenticate exact source](#exact-source-admission): newest authorized run for branch and prepared SHA, including queued/running/successful states. Terminal failure/cancel blocks. Ambiguous dispatch requires bounded workflow path/event/branch/SHA/actor/attempt reconciliation before any write. Unresolved visibility blocks with a specific diagnostic. New SHA needs fresh BASIC. |
| Before FULL | Read-only `candidate-preflight`: exact checkout, generated freshness, workflow integrity and immutable-base changed native headers. Shared owner still checks whole-tree source/header/declaration/inventory/policy; preflight success never narrows it. |
| Exact complete qualification | Owner-authorized read-only GitHub Actions executes authoring and disposable local integration alongside FULL after common admission and early preflight, on final prepared SHA. Retain source-bound reports in `develop-integration-hosted-qualification`. |

Website preview is independent. Bot writes delegate reusable matrix without
recursive qualification. Central audit/registries remain sole owners pending
#606. FULL retains whole-tree syntax and required owners. Leaf-focused local
preflight diagnoses generated state; shared or unknown inputs require full local
integration. Local and native Linux Qt share Xvfb/font/dependency/isolation
preflight. Portable core evidence is separate. [Owners](CI_LOCAL_QUALIFICATION_567.md#owners-and-execution-boundaries).

## Owner-requested Admin log capacity

The central audit registry classifies each effective owner by purpose,
workload and permitted profile. It covers delegated children, discovery,
wrappers, recursive discovery, subprocesses and build/install tools. Unknown
or conflicting execution fails its audit
contract. An ordinary FULL run retains the real bounded archive and export
regressions and all other mandatory owners. Running a capacity profile
through a nested owner is invalid.

Develop integration and release preparation require no capacity dispatch,
wait, decision or historical proof, including for archive and export changes.
Report meaningful capacity impact and recommend specific workloads to the
owner. Start capacity work only when the task explicitly includes it. Dispatch
through the authorized owner identity without a separate routine confirmation.

Use direct **Isolated gallery workflows** dispatch from the current policy
revision with `log_capacity` (`archive`, `export` or `all`), the exact prepared
`checkout_ref` and its `source_base`. Admission and each workload job check
the initiating and triggering actor. Each selected profile runs independently
on pinned MariaDB 10.11, MariaDB 11.4 and MySQL 8.4 through the central audit.
Each lane verifies the original 200,000-row workload, PASS, exact test and
arguments, candidate/base/workflow SHA, run/attempt, environment and raw
report digest. Preserve failure diagnostics and each successful lane's
attestation. Find invocation details in [TESTING.md](../TESTING.md).


## Exact source admission

Integration authenticates the exact successful BASIC check run and its
associated suite's branch, SHA and Actions App identity. GitHub may associate a
REST-created check with an earlier suite for that same source; that aggregate's
status does not establish BASIC success. The selected preparation run's own
`check_suite_id`, completed successful suite and unique `Basic source checks`
job remain the execution authority.

For in-scope develop integration, dispatch the intended workflow ref with the
source branch through the authenticated repository owner account. Verify the
GitHub login before dispatch. The workflow checks the provider-recorded actor,
triggering actor and live repository permissions. Missing owner dispatch
access blocks dispatch.

```bash
gh api user --jq .login
gh workflow run develop-integration.yml --ref <workflow-ref> -f source_branch=<working-branch>
```

A repair, rebase or replacement working branch may need a new authenticated
dispatch, covered by the same in-scope integration authorization. Check the
live develop and working ref, prepare one squash, push with an exact lease
when replacing a remote head, and wait for BASIC on the new SHA. Reconcile
ambiguous dispatches against provider runs before retrying. Use `qualified_run`
for eligible sealed recovery of the identical candidate rather than repeating
FULL. A changed candidate needs its own qualification. Ordinary test, fixture
and CI edits use the selected workflow/test revision and native required owners.
Select a workflow revision with the current capacity policy.
An older workflow trying to start that gate from a frozen post-retirement
develop tree fails before planning or dispatch.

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

Fresh hosted qualification runs `shared-thumbnail-contracts` during the
authenticated exact-checkout step, before web, Qt and DB provisioning. The
central audit requires a complete successful child result for anonymous
missing-derivative handling and for the route probe's authenticated setup
request. The live probe uses the same preparation helper. Its actual HTTP
response, WebP generation, seeded social-preview image, grouped-log persistence,
engine-specific SQL and race coverage stay with their fixture owners.
BASIC stays source-only. FULL still requires the same native owners. The sealed
hosted receipt authenticates the checkout step under its original workflow
revision. Approval-only resume follows the existing sealed admission contract.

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

For independent advisory macOS admission and reuse by exact A/P,
follow the [platform and owner map](#platform-and-owner-map).

The owner-selected feature dispatcher may publish the protected non-force FF
after that complete qualification. A feature push or an unselected pull request
does not authorize the write. GitHub branch protections remain enforced.

## Commit authorship

Follow [project authorship](../AGENTS.md#branch-authorization-and-repository-safety).
Default to including generated outputs in the final authored feature commit.
Use [candidate preparation](../TESTING.md#generated-candidate-preparation) and
commit the generated outputs with their source changes. The workflow retains
that commit when preparation confirms the exact tree. The publisher still
authenticates BASIC, FULL, the seal and live ref leases.

Git CLI maintenance preparation copies the original author's name, email and
date. Release preparation and its history link use the project author while Git
records the Actions committer. Keep the GitHub-generated identity for the signed
Commits API paths (automatic integration preparation and immutable release origin)
and the server-created release merge. [GitHub bot verification](https://docs.github.com/en/authentication/managing-commit-signature-verification/about-commit-signature-verification#signature-verification-for-bots)
requires the App request to omit custom author, committer and signature metadata.
These paths would need a separate approved signing mechanism to change authorship
and preserve verification.

## Prepared candidate checkpoint

After maintainer-controlled installation of the automatic mode, the integration
input `auto_squash_generated` defaults to true. In-scope development covers
the exact selected feature-ref replacement after read-only preparation of the
three allowlisted generated files. Preserve the original message, record
`Prepared-From`, and bind fresh BASIC/native checks and FULL to the new SHA.
No-op preparation preserves SHA. Recovery and CI-authority updates retain their
existing paths. Failure, timeout or moved refs stop; do not retry writes
blindly.
Feature source alone does not install this behavior into main.

Count every generated bot commit. Only when installed automatic mode is disabled
or unavailable and preparation publishes a child, stop before expensive FULL and
perform the in-scope manual checkpoint: fetch its head, preserve the
prepared tree, squash the feature onto the same observed develop base, and
verify
tree identity (plus reviewed fixes), exact parent, one commit and clean
checkout.
Push with the exact old-head `--force-with-lease`, obtain fresh BASIC and retry.
Repeat if another child appears; idempotent preparation and FULL must retain the
final one-commit candidate that integration will fast-forward.

## Platform and owner map

During develop integration the hosted fixture delegates only the suites in
`develop_integration_full_suites`. The execution seal requires the hosted job
and every native owner on the exact candidate, base and tree.

| Delegated suite | Required native FULL owner | Coverage |
| --- | --- | --- |
| `node-full` | Portable Node and WinApp | Same registered non-browser cases, arguments and timeouts on Linux with Node 22 and PHP 8.5. Every case must execute successfully. |
| `browser-map` | Required Chromium fixtures | Same registered browser cases and private loopback profiles, including Lightbox and the WinApp overlay. Chromium, rendering fonts and pinned raster dependencies are required. |
| `source-contract-inventory`, `python-import-policy`, `ci-workflow-contract` | Shared source contracts | Whole-tree inventory and import policy plus repository workflow-integrity assertions. |

Hosted authoring retains early source feedback. The hosted fixture retains
changed-source scope, generated-state freshness, native Qt, DB and Apache
coverage and the Chromium startup probe used by its real-app journeys.
Standalone local integration still executes all its registered suites.
Native real-app browser journeys and per-engine database evidence remain
required.

- Contract 5 has 18 mandatory native owners, including Linux/Windows
  packaging. Three database lanes retain complete central runtime/regression
  reports. Authenticate each service image against its engine axis. Each PHP
  producer binds its ordered modulo-four test assignments to the report bytes.
  The aggregate checks assignments independently and derives outcomes from
  those same bytes. Keep 27 logical results
  distinct from native jobs. Bind each suite/shard and mandatory aggregate
  member to the exact candidate. Keep private resources and exclusive barriers;
  independent runners differ from local concurrent processes.
- Contract 4 split advisory macOS packaging into the separate central
  `production-package` run on exact prepared A/P. Contract 5 retains that
  boundary. Use the selected feature workflow. Search exact branch/SHA, base,
  workflow identity, provider actor/title and one advisory job. Adopt exactly
  one authenticated active or successful run; never reuse failed/cancelled
  work. Ambiguous/incomplete history gives a bounded nonblocking refusal.
  `fresh_advisory_macos` requests fresh dispatch. Preserve actual outcomes and
  diagnostics; queue, timeout, cancellation, failure or refusal never gate
  integration or share protected check context/concurrency.
- Verify immutable original workflow bytes for historical owner maps.
  Contracts 1–3 require their own macOS coverage; a missing job cannot
  reinterpret the policy.

## Seal execution before publication

The read-only **Retain integration execution** job uploads the original
`develop-integration-execution/develop-execution.json` before any develop write.
`qualify_only` performs preparation and complete qualification without writing
develop. To finish later, supply its run ID as `qualified_run`.

A disabled issue 445 desktop owner or a manual-only job in a reusable workflow
can appear as a skipped row. The execution seal admits each known skipped
placeholder at most once on the current run and attempt. The normal FULL
inventory rejects any capacity execution.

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
cannot publish to develop or repeat FULL work. A cleanup failure does
not undo the completed integration or its retained evidence; a moved source
branch remains intact.

The verified publisher alone has `statuses: write`. Publish both exact-A
Checks and Commit Status for the same real FULL: GitHub's branch rollup may
omit successful dispatch-suite Checks. Create the required status once and
read back rollup and bounded immutable status history. Authenticate creator,
workflow URL, exact SHA/state and each exact Check external ID. On temporary
omission, wait read-only for the exact identity. Reconcile ambiguous replies;
never repeat a blind status POST. Before each FF recheck status provenance and
record `matrix_status_id` and `matrix_status_target_url`.

`qualified_run` skips generated preparation and fresh FULL. A hosted receipt
in the original execution seal additionally permits reuse of authoring and
disposable local integration. Independently validate the successful original
checkout verification, authoring, provisioning, local integration, immutable
checkout, report retention and cleanup steps from the exact provider
run/attempt. Bind the hosted artifact ID and digest to that run and its
workflow SHA and require it to remain available. Native job and step
conclusions establish execution. The hosted report is retained diagnostic
evidence and cannot grant authority by declaring its own PASS.

When resuming sealed FULL, compare the immutable original and current workflow
and audit inputs under `.github/` and `scripts/`. Changed or unverifiable
authority requires fresh qualification. Historical seals remain readable under
their originating owner contract. Scoped hosted receipts require the same source branch and exact A/P/tree.
The dispatcher SHA may equal the original dispatcher or differ solely in
regular generated preparation outputs, as proved from complete immutable
provider trees. The hosted jobs check out A and bind every scoped input to it.
The producer records its fetched main SHA and unique authoring merge base
before running the suites and rechecks main and develop in the immutable
checkout afterward. Verify the scope artifact and the complete hosted
report archive against their provider digests. Require live main to match
the captured main SHA for reuse. Historical receipts without scope retain the
original exact-dispatcher and protected-path proof. Absent or incompatible
evidence runs the hosted gate. A malformed, missing or expired claimed receipt
blocks. An original failed run can supply hosted evidence only if the protected
publisher alone failed after successful qualification and sealing.

The resume restores authenticated independent BASIC bytes only when their
recorded workflow SHA matches the current authority. When only the hosted
proof transfers across workflow SHAs, run the inexpensive independent BASIC
and shared preflight under the current authority. Recheck latest feature BASIC, owner dispatch and current
permissions, frozen runtime-plan comparison and any required exact-report
approval, original native FULL verification, live main/version admission,
required status checks and source/develop leases. The sealer and publisher
independently revalidate hosted reuse and verify that the native hosted steps
were skipped exactly on that path. Reconcile provider state after any lost
reply.

### Recover one complete branch before sealing

For an admitted exact prepared feature candidate with one successful branch
and a failed sibling, dispatch the standard workflow with
`branch_run=RUN/1`. Select the same source branch and exact workflow SHA.
Selection verifies the original failed dispatch, the original and triggering
maintainer, successful admission jobs, identical A/P/tree/W, the complete
successful branch and its authenticated retained artifacts. Only an
unsuperseded first attempt is eligible. GitHub reruns reuse original inputs and
actor privileges and may retain upstream jobs from an earlier attempt.
The installed evidence readers require independently authenticated producer
attempts, so mixed native reruns are ineligible.

Hosted reuse checks the successful native job and its steps, report and input
scope, and the same live main. FULL reuse checks the required native owners
and the complete runtime aggregate. The scheduler retains the normal
preparation, latest BASIC, current frozen-P comparison and shared preflight.
Incompatible or unavailable original evidence schedules both branches. A
prepared SHA change also schedules both branches. A later evidence or lease
change blocks sealing or publication.

The schema-2 feature evidence in the existing execution seal records the
recovered branch and prior run/attempt, the original FULL producer and owner
IDs, and the hosted producer and artifact identities. The successful sibling
can supply evidence only after the current attempt also passes its required
branch. The sealer and the protected publisher independently reproduce that
evidence. The publisher requires the complete current seal and verifies the
existing status and lease contract. Publication-only recovery also accepts
valid mixed seals. Release evidence readers authenticate the completed seal
on the publishing attempt for a mixed record.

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

The selected workflow logs one `Operation diagnostics` JSON record per
instrumented command process, including failure when the process can exit
normally. Selection, preparation publication, independent BASIC, sealing,
protected publication and cleanup recovery use the shared
[release operation schema](RELEASE_LIFECYCLE.md#operation-diagnostics).
Frozen-base evaluation, shell preparation and cleanup, hosted qualification
and opaque Actions transfers also have provider step or job durations where
available. An older authority revision only supplies its installed diagnostics.
Use the immutable selected workflow and frozen base when attributing coverage.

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
cleanup-only, failed/incomplete and diagnostic-only executions.
Record exclusions and their timing and conclusions separately.

For each included run report dispatch-to-completion elapsed time, parent
workflow active span, FULL wall time and critical path, sum of native FULL job
time, and per-owner queue/setup/test timing when available. Keep provider queue
time and waits on other workflows separate from active runner work. Report
provider-accounted minutes only when explicitly available; summed job seconds
are reported as runner time. Report advisory macOS, BASIC and queue or wait
components independently of ordinary FULL time. Preserve the raw run/job links
and publication record identifiers alongside any derived table.

At n=30, publish sample count and missing-field counts, median and nearest-rank
P95 for elapsed and runner-time measures. Report per-run observations and
relevant failures alongside the ordinary-success cohort. Label differences
when using [historical baselines and reference timing](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/CI_COVERAGE_REUSE_CONTRACT.md#integration-diagnostics-and-timing-observations-476). Existing elapsed estimates or
the 30-item timing helper alone do not prove this acceptance criterion.
Until 30 comparable natural runs exist, leave the observation item open and
make no claim that the elapsed-time goals have been met.

For the eight PHP source jobs, depth two applies only to pinned ordinary
integration. Prove exact A, sole parent P and ancestry; fetch full history
and repeat proof if shallow objects are insufficient. Other callers use full
history. [Source-matched diagnostic evidence](https://github.com/klusik/PHP_gallery/actions/runs/48758035254).

## Develop integration concurrency

Develop integration uses a shared `develop-integration` concurrency group with
`cancel-in-progress: false`. Admission and protected publication are serialized
for develop. Execution seals require successful exact-candidate BASIC and FULL.
A manual capacity request has its own per-run group and cannot cancel the
required matrix or affect publication.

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

Protected develop admits the qualified source. Use the
[release qualification boundary](RELEASE_LIFECYCLE.md#qualification-boundary),
[identity rules](RELEASE_LIFECYCLE.md#source-and-git-identities) and
[completion and synchronization](RELEASE_LIFECYCLE.md#develop-synchronization-draft-and-attachments).
Historical Actions artifact expiry cannot invalidate a new schema-4 release.
Release readiness and PR creation block a historical linear-only develop policy
that cannot admit the reviewed main merge. Installing example policy or migrating
divergent refs requires separate maintainer action. Candidate execution never
changes GitHub settings or forces a protected ref.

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


## Protected policy equivalence

Publication checks two separate gates. The repository checks the protected
runtime plan and policy inputs using immutable develop and candidate trees.
GitHub independently requires its exact-candidate matrix status and a
fast-forward to develop. A valid runtime graph cannot waive review of changed
runner policy. [Original review and permitted reuse](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/CI_COVERAGE_REUSE_CONTRACT.md#protected-policy-equivalence).

An authenticated owner dispatch covers structural observations from the
frozen develop comparator when it reports zero problems and immutable
provider trees confirm that every protected policy input is unchanged.
Publication still needs the exact candidate's successful native owners,
retained evidence and live ref leases. The original report stays in the seal.

The development request covers normal protected develop publication after
mandatory qualification and independent admission. Escalate only unresolved
blockers or operations requiring a material scope change.

The installed PHP equivalence proof compares complete immutable provider trees
and blobs. The frozen comparator must pass with the identical generated runtime
plan. The executing publisher and proof must match the versions in protected
develop. Admitted changes include same-line attribution prose, inert serial
registry reasons, removal of the verified manual-only Admin Updates preview
barrier, and the recognized dependency walks that skip trivia or unused runtime
class edges. Compare the remaining tooling bytes exactly. Existing regression
sources can change under their own native qualification owners. Application
inputs, qualifier authority, selected test owners and mandatory evidence retain
their protected checks. Generated manifest renewal is allowed by preparation.

The installed publisher also admits one new literal `domain-*` module
appended to the module declarations in `scripts/runtime_module_roots.php`. The current declarations
remain byte-identical. The module name must be new and its roots must be
literal Gallery symbols. No other change to workflow or tool files is admitted
by this rule. The publisher independently verifies immutable P/A blobs and
its own installed bytes. The frozen comparator must report zero problems and
exact-candidate qualification remains mandatory.

Any other edit to reviewed policy, missing evidence, unsupported syntax or
unproven equivalence keeps the existing owner-review rule. The safe subset
does not establish equivalence for changes to runner logic, test scope or skip
semantics. A successful comparison is logged with the base, candidate and
report digest. Existing receipts and publication recovery retain their
original schema.
