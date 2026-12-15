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

After each meaningful edit batch, run `php scripts/audit.php --profile=authoring`
in the agent workspace. Repair findings before committing. Run affected
functional and isolated integration owners before pushing. Match staged source
to tested bytes or check a clean checkout of the intended commit. Delegated
workers report checks and the coordinator verifies the combined candidate.

See [TESTING.md](TESTING.md#agent-execution-rule) for setup, bases and results.
Hosted preparation owns modules, inventory and complete-file manifest hashes.
Check hosted BASIC on the pushed SHA. Integration requires exact BASIC and FULL.
Follow the [protected workflow](.github/AGENTS.md), [coverage contract](docs/CI_COVERAGE_REUSE_CONTRACT.md)
and [release lifecycle](docs/RELEASE_LIFECYCLE.md) for separate authorization,
candidate preparation, seals, leases and publication.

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
- Use focused imperative commits. Report behavior, schema/filesystem impact,
  exact-SHA checks, [persisted metadata](app/AGENTS.md) and gaps. GitHub titles,
  bodies and comments use English. Chat may be Czech.

Keep root at 6-10 kB. Keep lessons topical and measure prevention.
