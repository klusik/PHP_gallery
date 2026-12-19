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

Read scoped AGENTS before editing. User rules prevail. Verify branch and scope.
Review existing owners, implementations, callers, and test and documentation
contracts. Render affected [Public/Admin UI](docs/ADMIN_DESIGN.md) at desktop
and narrow widths.

For reusable Web controls, use the owner in the [component catalog](docs/UI_COMPONENT_CATALOG.md).
Review rendered production examples independently and keep the shared CSS
ownership check passing when extending a component.
Use the catalog's maintenance contract to record consumer coverage and variant changes.

Write declarations and their complete contracts together. Update affected
docstrings, types, policy comments, headers and permanent docs in the same edit.
Review the [combined change and its consumers](docs/AGENT_AUTHORING.md).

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

[CI history](docs/AGENT_CI_HISTORY.md) grants no permission or install proof.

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

**Readability is advisory, never a CI gate.** Follow the
[layout and focused-diff guidance](docs/CODE_READABILITY.md).

New/materially refactored responsibilities require `Controller -> Service -> Model`.
Models own SQL/PDO/persistence/mapping; services own policy/orchestration/filesystems;
controllers own HTTP/auth/CSRF/responses/prepared view models; views own presentation.
Find existing owners; pass semantic inputs, never SQL fragments. Views cannot
discover domain policy. Never add MVC baseline debt.

- Add the required [native attribution](docs/AGENT_AUTHORING.md#new-file-attribution)
  to new sources and correct copied paths.
- Complete the [declaration contracts](docs/AGENT_AUTHORING.md#declaration-contracts)
  for new or changed declarations, including anonymous classes and nested named
  declarations. Type PHP callback parameters natively and preserve comments.
- Name and document [numeric policies](docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts)
  at their owners. Explain structural literals locally.
- Keep zero reliable findings across the admitted tree and zero MVC signatures.
  Fix violations at source. Preserve fail-closed checks and frozen evidence.
- Changed fallbacks need reason, protected behavior/environment, owner and
  retirement proof/permanent-support rationale. Record high-impact regression/
  usage evidence (or unknown) in lifecycle docs; retain support until safe
  retirement, never infer versions/usage.

## Mandatory Agent Verification Contract

Use focused checks during edits. Before a feature push or protected dispatch,
require a complete local `local-integration` audit and `authoring` on the same
candidate. Fix failed or missing local coverage and match tested bytes to Git.
[Local qualification](TESTING.md#agent-execution-rule).

Use the disposable fixture's local prerequisite command and focused suite
entrypoints during development. Follow the run-specific progress JSON and open
only the relevant failure log. An interrupted or timed-out run requires focused
diagnosis and a fresh complete candidate audit. Require the complete local JSON
and matching authoring fingerprint before exact-SHA hosted qualification.

Hosted preparation owns generated metadata. Require exact-SHA BASIC and FULL
under the [protected workflow](.github/AGENTS.md), [coverage contract](docs/CI_COVERAGE_REUSE_CONTRACT.md)
and [release lifecycle](docs/RELEASE_LIFECYCLE.md).

### Systemic regression resolution

When a test failure reveals a shared implementation, lifecycle, fixture,
dependency, cleanup or infrastructure defect, inspect all affected owners and
equivalent call sites before starting another complete qualification run.

Do not repeatedly repair individual manifestations of the same underlying defect.

Reproduce the failure locally, identify the shared cause, inspect the complete
affected scope, implement a consolidated correction and verify all affected
cases with focused tests.

Only then repeat the complete local integration audit against the final candidate.

Do not weaken assertions, suppress failures or increase timeouts without
evidence that the existing limit is incorrect.

Prefer one complete systemic correction over multiple sequential qualification failures.

## Regression and capacity workload policy

Classify actual workloads and delegated children through the [central registry
rules](tests/AGENTS.md#workload-class-and-fixture-admission). Routine qualification
runs the bounded regressions. Use standalone capacity profiles only on explicit
owner request. Explain any material impact and identify the relevant workload.
[Admin log capacity](.github/AGENTS.md#owner-requested-admin-log-capacity).

## Before-commit and handoff checklist

- Review the whole diff, including tools and fixtures. Stage new and deleted paths.
- Update permanent docs and all affected TeX editions. For internal changes,
  record `No TeX manual impact` with the reason. Follow the [docs rules](docs/AGENTS.md).
- Make focused imperative commits. Report behavior, schema/filesystem impact,
  [persisted metadata](app/AGENTS.md), exact-SHA checks and gaps. Update issues.
  Use English on GitHub and in technical docs. [Issue traceability](docs/AGENT_AUTHORING.md#github-issue-traceability).

Keep root at 6-10 kB. Keep lessons topical and measure prevention.
