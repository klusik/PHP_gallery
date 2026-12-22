# Repository Guidelines

## Interactive communication and progress

Use Czech for all user-facing communication in Web Gallery, WinApp, docs,
analysis, testing and CI, including progress, explanations, findings, problems
and final summaries. Follow project language rules for code, comments, docstrings,
commits, GitHub issues, PRs and docs. Preserve existing source file languages.

Report in one to four sentences every 2–5 minutes during active work, setup,
builds, tests and CI waits. Start with actual `HH:MM:SS UTC` from the working
environment. Add the UTC date across midnight or for clarity. Give completed
work, verified results, current work, blockers and next steps. Distinguish
implementation, local verification, remote qualification and integration. Use
percentages only with a measured denominator. Keep atomic work intact and resume
reporting when possible. Report unexpected errors and material blockers promptly.
Proceed autonomously within scope. Create no polls, agents, commands, costly work
or automation solely to report.

## User Experience First (Binding Product Rule)

Apply **user need → desired UX → interaction design → architecture → implementation**
in proposals, implementation and review for web, Admin, Qt-only WinApp and future
apps. Define intent, mental model, invariants and UX evidence per the [design
contract](docs/PRODUCT_DESIGN_PRINCIPLES.md). Recover safe work automatically and
preserve authorization and data. Follow the [density contract](docs/ADMIN_DESIGN.md#admin-information-density)
on every Admin screen. Prioritize the primary mobile task, with compact functional
icons, contextual actions and progressive disclosure. Compare changed layouts at
matched viewports before handoff.

## WinApp Qt-only (Binding)

Qt/PySide6 is the sole desktop GUI. Never implement, maintain or reintroduce
Tk/Tcl (including tkinter, ttk, selectors, fallbacks and adapters). Remove any
discovered remnants in the same change, even outside original scope. Port needed
behavior/tests to Qt or shared owners. Preserve data, upgrade compatibility,
historical evidence and negative checks. Update callers, tooling, tests and docs.
Follow the [Qt-only policy](docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy).

## Authoring Contract (Read Before Editing)

Read scoped AGENTS and verify branch, scope, owners, implementations, callers,
tests and docs before editing. User rules prevail. Render affected [UI](docs/ADMIN_DESIGN.md)
at desktop and narrow widths.

Before adding UI, check the [Component Catalog](docs/UI_COMPONENT_CATALOG.md) and
`view_ui_component_registry()`. Use an applicable canonical variant. Extend its
owner first when a variant is missing. Review production renders independently,
keep ownership checks passing and record consumers and changes in the catalog.

Ship declarations with their docstrings, types, policy comments, headers and
permanent docs. [Review the change and its consumers](docs/AGENT_AUTHORING.md).

## Required area instructions

| Affected area | Required instructions/reference |
| --- | --- |
| PHP/MVC/runtime/capabilities/Admin | [app](app/AGENTS.md), [architecture](ARCHITECTURE.md) |
| Schema/access/auth/mutation readiness | [policy](docs/AGENT_SCHEMA_POLICY.md), [database](DATABASE.md) |
| Browser/assets/thumbnails/lightbox/OFP | [assets](public/assets/AGENTS.md) |
| All public/Admin UI, panels, popups and controls | [design contract](docs/ADMIN_DESIGN.md) |
| Fixtures/children/browser harnesses | [test rules](tests/AGENTS.md), relevant [testing](TESTING.md) section |
| CLI/audit/scanners/inventory/packaging | [tools](scripts/AGENTS.md) |
| CI/evidence/preparation/integration | [CI rules](.github/AGENTS.md), [contract](docs/CI_COVERAGE_REUSE_CONTRACT.md) |
| Windows companion/installer | [WinApp rules](winapp/AGENTS.md), [readme](winapp/README.md) |
| Docs anywhere/manuals/notes | [docs rules](docs/AGENTS.md) |
| Declaration/header/policy | [examples](docs/AGENT_AUTHORING.md) |
| Compatibility | [lifecycle contract](docs/COMPATIBILITY_LIFECYCLE.md) |
| Releases | [RELEASE.md](RELEASE.md), [lifecycle](docs/RELEASE_LIFECYCLE.md), [docs rules](docs/AGENTS.md) |

[CI history](docs/AGENT_CI_HISTORY.md) grants no permission or install proof.

## Branch authorization and repository safety

Run all Git commands outside the sandbox.

Verify local and remote HEAD, repository, scope and write access. Implementation
authorizes feature creation from verified `origin/develop`, checkout, commits,
exact feature push and BASIC. Reuse an explicitly selected suitable branch. Use
`feature/` for new work. Allowed prefixes: `feature/`, `fix/`, `bugfix/`, `hotfix/`,
`codex/`. Ask only about missing access or genuinely unclear scope. Missing
identity/access blocks CI qualification.

**Never directly mutate `develop`/`main`** by Git or API (push, force-push, FF,
reset, delete, ref update or merge). Integration, squash, release, tags and
publication require separate explicit authorization. Use approved maintainer
workflows for protected writes. Preserve all protections.

Check remote heads before writes. Use fast-forward updates and exact refs
(`git push origin HEAD:refs/heads/feature/example`) for ordinary working pushes.
Integrate concurrent bot commits before fixes and preserve others' work. For authorized squash, use an
exact old-head lease and the [checkpoint](.github/AGENTS.md#squash-checkpoint-after-preparation).
Avoid routine ref pruning.

Create features with `git switch --no-track --create feature/name origin/develop`.
First push with `git push --set-upstream origin HEAD:refs/heads/feature/name`.
Check `git branch -vv` and commit equality after creation/push and before handoff.
Track the same-named origin ref.

Keep credentials, config.php, caches, uploads and deploy archives out of Git.
Use config.example.php and existing access services. Ignore local settings,
paths and notes in `.claude/`, `.codex/`, `.agent/`, `.agent-local/` and new
state folders. Exclude local state from packages. Track `.agents/` and `.github/`.
Revalidate saved paths before retrying missing tools.

## Code and declaration essentials

Use PHP 8.1+, four spaces and `declare(strict_types=1);` in new PHP files.
Keep public JS/CSS framework-free and builds free of Composer and Node. Across
the admitted Python tree, regardless of Git history, never use
`from __future__ import annotations`. Imports, including conditional imports,
belong at module scope.

**Readability is advisory, never a CI gate.** Follow the
[layout and focused-diff guidance](docs/CODE_READABILITY.md).

Apply `Controller -> Service -> Model` to new or materially refactored work.
Models own SQL/PDO/persistence/mapping, services policy/orchestration/filesystems,
controllers HTTP/auth/CSRF/responses/view models, and views presentation. Reuse
owners, pass semantic inputs and keep SQL in models and policy out of views.
Avoid new MVC baseline debt.

- Add [native attribution](docs/AGENT_AUTHORING.md#new-file-attribution) to new
  sources and correct copied paths.
- Apply [declaration contracts](docs/AGENT_AUTHORING.md#declaration-contracts)
  to new or changed declarations, including anonymous classes and nested named
  declarations. Natively type PHP callback parameters and preserve comments.
- Name and document [numeric policies](docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts)
  at their owners. Explain structural literals locally.
- Keep zero reliable whole-tree findings and MVC signatures. Fix at source.
  Preserve fail-closed checks and frozen evidence.
- Document changed fallbacks' reason, protected behavior/environment, owner and
  retirement proof or permanent-support rationale. Record high-impact regression
  and usage evidence (or unknown) in lifecycle docs. Retain support until safe
  retirement. Verify versions and usage.

## Mandatory Agent Verification Contract

Save reviewed batches directly on the authorized working branch using the
[working push procedure](TESTING.md#remote-work-checkpoints). Work in progress
may be committed and pushed before application qualification. Run quick targeted
checks in the agent workspace when useful. The owner-authorized protected
integration runs the canonical `authoring` and complete disposable
`local-integration` profiles on a standard read-only GitHub Actions runner
against the exact prepared SHA. This is the default complete qualification
path. Preserve both reports and their source fingerprints. Missing or failed
coverage blocks FULL and publication. A second complete audit in Codex is
unnecessary when the hosted profiles pass. The [compact failure inventory](TESTING.md#failure-inventory-and-repair-batches)
and restrained diagnostic batches identify the smallest useful recovery.

Protected policy review uses the [immutable equivalence check](docs/CI_COVERAGE_REUSE_CONTRACT.md#protected-policy-equivalence)
where it can prove the qualification contract is unchanged. Record the exact
owner review for changes outside that proof.

Hosted preparation owns generated metadata. Require exact-SHA BASIC and FULL per
the [protected workflow](.github/AGENTS.md), [coverage contract](docs/CI_COVERAGE_REUSE_CONTRACT.md)
and [release lifecycle](docs/RELEASE_LIFECYCLE.md).

### Systemic regression resolution

For shared implementation, lifecycle, fixture, dependency, cleanup or
infrastructure failures, reproduce locally, identify the cause and review all
affected owners and equivalent call sites. Correct the shared cause and test
all affected cases before qualifying the final candidate at the scope selected
by the central planner. Preserve assertions and failure reporting. Increase timeouts only
with evidence the current limit is incorrect.

## Regression and capacity workload policy

Classify workloads and delegated children per the [central registry](tests/AGENTS.md#workload-class-and-fixture-admission).
Routine qualification runs bounded regressions. Standalone capacity profiles
require explicit owner request. Identify the workload and explain material impact.
[Admin log capacity](.github/AGENTS.md#owner-requested-admin-log-capacity).

## Before-commit and handoff checklist

- Review the whole diff including tools and fixtures. Stage additions/deletions.
- Update permanent docs and affected TeX editions. For internal changes, explain
  `No TeX manual impact`. Follow the [docs rules](docs/AGENTS.md).
- Make focused imperative commits. Report behavior, schema/filesystem impact,
  [persisted metadata](app/AGENTS.md), exact-SHA checks and gaps. Update issues.
  Use English on GitHub and in technical docs. [Traceability](docs/AGENT_AUTHORING.md#github-issue-traceability).

Keep root at 6-10 kB. Keep lessons topical and measure prevention.
