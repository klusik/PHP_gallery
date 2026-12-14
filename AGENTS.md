# Repository Guidelines

## User Experience First (Binding Product Rule)

**User need → desired user experience → interaction design → architecture →
technical implementation.** All developers and agents must apply the
[product design contract](docs/PRODUCT_DESIGN_PRINCIPLES.md) in proposals,
implementation, and review across the web, Admin, WinApp (Qt-only),
and future apps. Define intent, the mental model, invariants and UX evidence.
Recover safe work automatically and preserve authorization and data.
Apply the [Admin density contract](docs/ADMIN_DESIGN.md#admin-information-density)
to every Admin screen. Design narrow workflows around the mobile user's primary
task. Use compact functional icons, contextual actions and progressive disclosure.
Compare changed layouts at matched viewports before handoff.

## WinApp Qt-only (Binding)

Qt/PySide6 is the sole supported desktop GUI. Never implement, maintain or
reintroduce Tk/Tcl (including tkinter, ttk, selectors, fallbacks and adapters).
During any task, if a retired Tk remnant is discovered, remove it in the same
change; port still-needed behavior/tests to Qt or shared owners. Do not defer
cleanup merely because it was not the original task. Preserve user data,
upgrade compatibility, historical evidence and explicit negative checks.
Update affected callers, tooling, tests and docs. Follow the
[Qt-only policy](docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy).

## Authoring Contract (Read Before Editing)

Read affected rules and nested AGENTS before editing. User rules prevail.
Verify branch, scope, owners and declaration examples. Public/Admin UI changes
follow the [design contract](docs/ADMIN_DESIGN.md) and require rendered desktop
and narrow verification.

For reusable Web controls, use the owner in the [component catalog](docs/UI_COMPONENT_CATALOG.md).
Review rendered production examples independently and keep the shared CSS
ownership check passing when extending a component.
Use the catalog's maintenance contract to record consumer coverage and variant changes.

Write declarations and permanent docs together. Preserve comments, address
recurring faults and keep types, checks, limits and baselines strict.
Complete the [authoring impact review](docs/AGENT_AUTHORING.md) before FULL.

## Read the applicable area before editing

| Affected area | Required instructions/reference |
| --- | --- |
| PHP/MVC/runtime/capabilities/Admin | [app rules](app/AGENTS.md), [architecture](ARCHITECTURE.md) |
| Schema/access/auth/mutation readiness | [schema policy](docs/AGENT_SCHEMA_POLICY.md), [database](DATABASE.md) |
| Browser/assets/thumbnails/lightbox/OFP | [asset rules](public/assets/AGENTS.md) |
| Every public/Admin UI, panel, popup or control | [mandatory design contract](docs/ADMIN_DESIGN.md) |
| Fixtures/children/browser harnesses | [test rules](tests/AGENTS.md), relevant [testing](TESTING.md) section |
| CLI/audit/scanners/inventory/packaging | [tool rules](scripts/AGENTS.md) |
| CI/evidence/preparation/integration | [CI rules](.github/AGENTS.md), [CI contract](docs/CI_COVERAGE_REUSE_CONTRACT.md) |
| Windows companion/installer | [WinApp rules](winapp/AGENTS.md), [readme](winapp/README.md) |
| Docs anywhere/manuals/notes | [docs rules](docs/AGENTS.md) |
| Declaration/header/policy | [examples](docs/AGENT_AUTHORING.md) |
| Compatibility | [lifecycle contract](docs/COMPATIBILITY_LIFECYCLE.md) |
| Releases | [RELEASE.md](RELEASE.md), [lifecycle](docs/RELEASE_LIFECYCLE.md), [docs rules](docs/AGENTS.md) |

Scoped rules preserve authorization, CI and security.
[CI history](docs/AGENT_CI_HISTORY.md) grants no permission or install proof.

For Admin log archive/export capacity qualification, apply the distinct
not-applicable, fresh and reused evidence states in the CI contract. Reuse must
prove equivalent per-owner workload inputs from immutable trees and authenticate
the complete original provider run and artifacts; unresolved inputs remain
conservative. Do not equate reuse with a new run or let it replace exact-candidate
BASIC/FULL, branch policy, declaration documentation or ABI/runtime checks.

## Branch authorization and repository safety

Run all Git commands outside the sandbox.

Verify local and remote HEAD, repository, task scope and write access.
Implementation authorizes feature creation from verified `origin/develop`,
checkout, commits, exact feature push and hosted BASIC. Reuse an explicitly
selected suitable branch. New work uses `feature/`.
Allowed prefixes are `feature/`, `fix/`, `bugfix/`, `hotfix/` and `codex/`.
Request only missing access or genuinely unclear scope. Missing identity/access
blocks CI qualification.

**Never directly mutate `develop`/`main`**, by Git or API: no push, force-push,
FF, reset, deletion, ref update or merge. Integration, squash, release, tags and
publication need separate explicit authorization. Feature work grants none.
Protected writes belong to approved maintainer workflows; no protection changes
or bypass.

Check remote heads before writes. Use non-forced ordinary updates and exact refs
(`git push origin HEAD:refs/heads/feature/example`); integrate concurrent bot
commits before fixes. Never overwrite another writer. An authorized feature
squash requires an exact old-head lease and the
[checkpoint](.github/AGENTS.md#squash-checkpoint-after-preparation).
Do not routinely prune refs.

Create features with `git switch --no-track --create feature/name origin/develop`.
First push with `git push --set-upstream origin HEAD:refs/heads/feature/name`.
Check `git branch -vv` and commit equality after creation/push and before
handoff. Every tracked branch uses its same-named origin ref.

Keep credentials, config.php, caches, uploads and deploy archives out of Git.
Use config.example.php and existing access services. Ignore tool paths,
settings and notes in `.claude/`, `.codex/`, `.agent/`, `.agent-local/`, and
new local state folders. Track `.agents/` and `.github/`. Keep local state out
of packages. Revalidate saved tool paths before retrying missing executables.

## Code and declaration essentials

PHP 8.1+, four-space indentation, `declare(strict_types=1);` in new PHP files;
no Composer or Node build, framework-free public JS/CSS. Never use Python
`from __future__ import annotations` or import inside functions or methods.
Conditional imports are allowed at module scope. Both absolute rules cover the
whole admitted Python tree independently of Git history.

**Readability is advisory, never a CI gate.** Prefer <=80 columns; consider
splitting at 81-100, actively above 100. Preserve semantics/comments and focused
diffs; use [the complete rules/exceptions](docs/CODE_READABILITY.md).

New/materially refactored responsibilities require `Controller -> Service -> Model`.
Models own SQL/PDO/persistence/mapping; services own policy/orchestration/filesystems;
controllers own HTTP/auth/CSRF/responses/prepared view models; views own presentation.
Find existing owners; pass semantic inputs, never SQL fragments. Views cannot
discover domain policy. Never add MVC baseline debt.

[The complete authoring rules](docs/AGENT_AUTHORING.md) govern declarations,
types, headers, policies and narrow exceptions.

- New sources need native-comment Project, Repository, tracked File, Module Type,
  Purpose, Responsibilities, Author (Rudolf Klusal), License. Correct copied paths.
- Document changed or new named functions and methods with purpose, typed and
  described parameters, defaults, nullability, variadics, all return variants, and
  concrete collection/object shapes. Use PHPDoc/JSDoc above declarations and typed
  Google `Args:`/`Returns:` in Python docstrings. Native types apply independently.
  Document PHP constructor/destructor returns without declaring native return types.
- Document every class, including anonymous classes, and nested named declarations.
  Anonymous callbacks/arrows and variables/constants/properties are exempt from
  declaration docstrings. Type explicit PHP callback parameters natively. Preserve
  reasoning in comments and keep docs attached to their declaration or policy owner.
- Name numeric policies in code/config, including tooling and fixtures. State the
  value, purpose, `Type:` or `@var`/`@type`, `Units:`, `Scope:`, `Consumers:` and
  `Rationale:` at the owner. Explain structural literals locally.
- Maintain zero reliable findings across the entire admitted tree. Repair violations
  at source and preserve fail-closed coverage, classifier checks and frozen evidence.
- Changed fallbacks need reason, protected behavior/environment, owner and
  retirement proof/permanent-support rationale. Record high-impact regression/
  usage evidence (or unknown) in lifecycle docs; retain support until safe
  retirement, never infer versions/usage.

## Mandatory Agent Verification Contract

**CI-first, working-branch-only writes override local test instructions.**
`scripts/audit.php` is the sole orchestrator; no parallel YAML test registry.
No routine local audits/lint/tests/generators or repeats of green CI. Local
focused diagnosis requires an observed environment-specific CI failure,
inaccessible CI or explicit user request. Red/slow CI remains available;
local evidence never replaces hosted qualification.

Finish source, tests and docs, commit, push the exact branch and check hosted
**Basic source checks**. BASIC checks syntax and changed declarations. Review
headers before commit. `candidate-preflight` also checks immutable-base changed
source headers before the expensive matrix; the required shared source owner
still performs complete source/header inventory and policy coverage. This
early check does not replace or narrow FULL owners.

Integration/release require separate approval and all candidate, seal, lease,
owner, FULL, protected-FF, assembly and publication rules in
[CI instructions](.github/AGENTS.md), [coverage contract](docs/CI_COVERAGE_REUSE_CONTRACT.md),
[RELEASE.md](RELEASE.md) and [lifecycle](docs/RELEASE_LIFECYCLE.md).

Hosted preparation owns modules, index inventory and complete-file manifest
hashes in dependency order. Stage every new/deleted path, including development/
docs; edit authored inputs, never modules.php. Never hash truncated Contents API
data; later edits invalidate evidence. Read compact summaries, source-failures.md
once per failed batch, then linked JSON; raw logs only for FAIL/BLOCKED/material
SKIP. Immutable bases: feature BASIC origin/main merge-base, integration observed
develop P, release delta A. Missing history/base is BLOCKED, never HEAD.

Handoff reports the workflow URL, branch, exact checked/prepared SHA, immutable
base, required results and missing/manual coverage. Qualification requires
current successful mandatory checks. Distinguish BASIC, FULL, open PR, merge/tag,
draft and publication.

## Regression and capacity workload policy

Classify tests through the central audit registry by owner, purpose and
execution class: source/unit contract, functional/integration regression, or
capacity/stress/soak/benchmark qualification. The effective workload includes
delegated children and nested discovery; a small wrapper does not change the
class of a large child. Unclassified, conflicting or profile-ineligible
execution must fail its audit contract.

Ordinary FULL keeps the short representative functional and security
regressions required for the relevant behavior. It must not start a full-scale
capacity workload implicitly or through a wrapper. Capacity tests retain their
full workload, assertions and value, but use an explicit central capacity
profile. For the Admin log jobs that profile is `log-archive-capacity` or
`log-export-capacity`; the same test entrypoint may select a short default or
explicit `--capacity` workload. Do not duplicate test registries in workflow
YAML or hide expensive setup behind a regression label.

Derive per-owner capacity relevance from immutable base/candidate workloads,
dependencies and qualification inputs. Bind loaded effects and reachable PHP
declarations. Project shared registries, workflows and catalogs using trusted
semantics. Document the owners of each new shared qualification root. Prove
disjoint routine tests, version markers and generated metadata from their
contents. Record `not_applicable` for disjoint owners and qualify affected or
unresolved owners. Report changed inputs, reasons and unresolved edges.
Qualify policy changes under frozen develop. Admit fresh work after ordinary
FULL succeeds. Bind evidence and same-parent reuse to candidate, base, policy,
workflow, inventory, platforms and results. Invalid evidence blocks admission.
Require explicit owner review and workload evidence for cost exceptions.

Review PHP, Node, Chromium, WinApp, build/install and benchmark owners under
the same policy. Preserve required lifecycle, security and compatibility
coverage. A long owner is not automatically a capacity test; use its actual
dataset, measurements, execution path and purpose to make the classification.

## Before-commit and handoff checklist

- Review the whole diff/new files, tools/fixtures included; check declarations,
  headers/paths, types/shapes and policy comments.
- Preserve MVC, security/routes and Admin contracts; finish permanent docs with code.
- Keep user and administrator guidance aligned in all four affected TeX sources.
  For internal changes, update the maintainer references and record
  `No TeX manual impact` with reason. Follow docs rules for PDFs, markers and typography.
- PATCH_NOTES.md, packages/installers and release actions require their authorized
  lifecycle. Use focused imperative commits; explain behavior, schema/filesystem
  impact and validation.
- Verify exact-SHA CI and [persisted metadata](app/AGENTS.md); state gaps.
  All GitHub titles, bodies and comments are English; chat may be Czech.

Keep root at 6-10 kB. Keep lessons topical and measure prevention.
