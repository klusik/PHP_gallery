# Repository Guidelines

## Interactive communication and progress

- Use Czech for user-facing communication. Preserve project languages for
  source, comments, docstrings, commits, issues, PRs and docs.
- Report active work and waits every 2–5 minutes in 1–4 sentences. Start with
  actual `HH:MM:SS UTC`, adding the date across midnight or for clarity.
  Give progress, evidence, current work, blockers and next steps. Separate
  local checks, hosted qualification and integration.
- Report percentages only with measured denominators. Flag unexpected errors
  promptly, keep atomic work intact and resume reporting when possible.
  Work autonomously. Never start polls, agents, commands, costly work or
  automation solely to report.
- Keep docs, issue/PR bodies and comments, agent prompts, CI reports and
  handoffs concise, structured and precise. Prefer headings, actionable bullets,
  tables and checklists where useful. Keep issue/PR bodies self-contained.
  Formatting is flexible and advisory. [Communication guide](docs/AGENT_AUTHORING.md#technical-communication).

### Instruction and Markdown density

- Maximize density across Markdown, including exempt README/PATCH_NOTES.
  Use direct technical statements and precise identifiers. Remove redundancy
  before splitting. Keep rationale only where it matters, with canonical owners.
- Write AGENTS.md as normative contracts: short imperative bullets and minimal
  thematic headings. Preserve scope, conditions, exceptions and strength.
- Preserve exact examples, legal and mechanically consumed content, evidence,
  and usable procedures. Avoid minification, fragmentation and semantic loss.
- Document the current system only in all Markdown, including README. Exempt
  files named PATCH_NOTES.md at any path. Omit development chronology, completed
  phases, historical behavior, past test results and obsolete designs. Update
  canonical contracts in place. Preserve active compatibility, migration,
  recovery and acceptance requirements. Keep history in Git, issues, PRs and
  qualification records.

## User Experience First (Binding Product Rule)

- Apply **user need → desired UX → interaction design → architecture → implementation**
  in proposals, implementation and review for web, Admin, WinApp and future apps.
- Define intent, mental model, invariants and UX evidence per the [design contract](docs/PRODUCT_DESIGN_PRINCIPLES.md).
- Recover safe work automatically. Preserve authorization and data. Prioritize
  mobile tasks with compact functional icons, contextual actions and progressive
  disclosure. Compare changed layouts at matched viewports.

## WinApp Qt-only (Binding)

- Use Qt/PySide6 exclusively. Never implement, maintain or reintroduce
  Tkinter, Tcl/Tk, ttk or their selectors, fallbacks and adapters.
- Apply [Qt remediation](winapp/AGENTS.md#qt-only-desktop-runtime-binding) to
  affected code and callers.

## Authoring Contract (Read Before Editing)

- Find scoped AGENTS for actual edited paths, even from root. Read only the
  applicable sections once. Verify branch, scope, owners, implementation,
  callers, tests and docs. User rules prevail.
- Ship declarations with docstrings, types, policy comments, headers and
  permanent docs.

## Required area instructions

Use [task routing](CODEMAP.md#task-routing) for owners, contracts and checks.
Apply the [web UI rules](public/assets/AGENTS.md#web-ui-contract) to all visible
web changes, including PHP-only markup.

- [app](app/AGENTS.md) — PHP, schema, security, Admin, updates.
- [assets](public/assets/AGENTS.md) — browser, UI, media.
- [tests](tests/AGENTS.md) — fixtures and harnesses.
- [scripts](scripts/AGENTS.md) — CLI, audit, generators, packaging.
- [CI](.github/AGENTS.md) — workflows, protected integration or release.
- [WinApp](winapp/AGENTS.md) — companion or installer.
- [docs](docs/AGENTS.md) — documentation, manuals, patch notes.

## Branch authorization and repository safety

- Run Git commands outside the sandbox. Verify repo, scope, local/remote HEAD
  and write access. Implementation authorizes working-branch creation,
  checkout, commit, exact feature push and BASIC. Reuse an explicitly selected
  suitable branch. Minimize interruptions. Ask for unclear scope or missing
  access and obtain required approvals. Missing identity/access blocks CI.
- Never directly mutate `develop` or `main` by Git or API, including push,
  force-push, fast-forward, reset, deletion, ref update or merge. Require
  separate explicit authorization for integration, squash, release, tags and
  publication. Develop integration grants no release authority. Use approved
  protected workflows.
- Verify heads before writes. Preserve concurrent work and integrate bot
  changes before fixes. Use fast-forward feature pushes and exact leases for
  authorized rewrites. Follow [branch and push procedure](TESTING.md#remote-work-checkpoints)
  and the [squash checkpoint](.github/AGENTS.md#squash-checkpoint-after-preparation).
- Keep credentials, `config.php`, uploads, caches, deploy archives and local
  agent state out of Git. Use `config.example.php`, existing access services and
  [local state policy](docs/PRODUCTION_FILES.md#local-development-state).
  Revalidate saved paths before retrying missing tools.

## Code and declaration essentials

- Use PHP 8.1+, four spaces and `declare(strict_types=1);` in new PHP files.
- Keep public JS/CSS framework-free and builds free of Composer and Node.
- Never use `from __future__ import annotations` or import inside functions
  across the admitted Python tree, regardless of Git history. Keep conditional
  imports at module scope. Require native typing and preserve docstrings.
- Keep [readability](docs/CODE_READABILITY.md) advisory, never a CI gate.
- Apply `Controller -> Service -> Model` to new or materially refactored work.
  Models own SQL/PDO/persistence/mapping. Services own policy, orchestration
  and filesystems. Controllers own HTTP/auth/CSRF/responses/view models.
  Views present prepared data. Pass semantic inputs.
- Extend existing owners. Never duplicate helpers or implementations.
  Maintain zero MVC baseline debt and zero reliable whole-tree findings and
  MVC signatures. Fix at source. Preserve fail-closed checks and frozen
  evidence. Add no MVC exceptions or bypasses.
- Retire supported fallbacks only with proof of safe retirement and maintainer
  approval. Verify versions and usage. Record [retirement evidence](docs/COMPATIBILITY_LIFECYCLE.md#retiring-a-record).

### Declaration documentation and types

- Apply the [declaration contract](docs/AGENT_AUTHORING.md#declaration-contracts)
  to added or changed declarations, including body-only edits, named nested
  functions and classes. Start with factual purpose before tags.
- Attach PHPDoc/JSDoc immediately above the declaration. Make the Python
  docstring its first statement. Preserve existing docstrings and comments.
- Match actual parameter names, types and descriptions and every return
  variant and its meaning, including `void`, `None` and `null`.
- Exempt anonymous functions, closures, arrows and anonymous callbacks only
  from declaration docstrings. Keep native typing. Explicitly type PHP
  callback parameters, including anonymous and arrow callbacks in `array_map()`.
- Never add a named helper solely for documentation checks.
- Use typed Google-style `Args:` and `Returns:` in Python. Retain
  [legacy parser compatibility](docs/AGENT_AUTHORING.md#python-native-annotations-and-typed-google-style-docstring).
- Document collection elements, record fields and structures. Do not use bare
  `Array`/`Object`, `mixed`, `any` or wildcards for known structures. Retain
  [existing exceptions](docs/AGENT_AUTHORING.md#javascript-summary-concrete-fields-and-nullable-return).

### Native attribution and numeric policy

- Add [project headers](docs/AGENT_AUTHORING.md#new-file-attribution) to new
  files in checked scope: Project, Repository, File, Module Type, Purpose,
  Responsibilities, Author and License. Correct copied paths and describe
  actual responsibilities. Use native leading comments for PHP, JS, CSS,
  Python, YAML, shell, TeX, SVG and other admitted formats.
- Name new or materially changed operational values at their owning sites in
  code, tools and tests, including timeouts, retry/sleep intervals,
  size/count/depth bounds and runtime defaults. Use named intervals for every
  new timer or sleep, including fixtures.
- Document value, purpose, Type, Units, Scope, Consumers and Rationale at the
  owner. Accept `@var`/`@type`. Derive rationale from protected behavior or
  explicit design decisions. Never invent it. [Numeric policy](docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts).

## Mandatory Agent Verification Contract

- Push meaningful reviewed checkpoints on authorized working branches before
  complete qualification where appropriate. Use quick targeted local checks
  and reproduce concrete failures.
- Use approved read-only hosted complete qualification (currently authoring
  and disposable local integration). Require exact prepared SHA BASIC and
  FULL, authenticated reports and source fingerprints. Missing or failed
  coverage blocks qualification. Do not repeat a complete workspace audit
  after authoritative hosted qualification passes.
- Follow the [installed contract](docs/CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract)
  and [equivalence proof](docs/CI_COVERAGE_REUSE_CONTRACT.md#protected-policy-equivalence).
  Carry authorized develop integration through qualification and installed
  admission. Record exact owner review for unresolved protected changes or
  decisions outside the authorized scope. Historical evidence
  grants no current protected write authority. Preserve guarantees through
  approved [#606 changes](https://github.com/klusik/PHP_gallery/issues/606).

### Systemic regression resolution

- Reproduce shared implementation, lifecycle, fixture, dependency, cleanup or
  infrastructure failures locally. Repair equivalent owners and call sites.
  Check affected cases before requalification via the central planner.
- Preserve assertions and reporting. Increase timeouts only with evidence the
  limit is wrong. Never substitute more time for fixing the cause.

## Regression and capacity workload policy

- Classify workloads and delegated children with the [central registry](tests/AGENTS.md#workload-class-and-fixture-admission).
  Run bounded routine regressions. Require explicit owner request for
  capacity/stress work under [existing admission](.github/AGENTS.md#owner-requested-admin-log-capacity).
  Identify the workload and explain material impact.

## Before-commit and handoff checklist

- Review the full diff, tools and fixtures. Stage additions/deletions.
- Update contracts and affected [manuals](docs/AGENTS.md) or record
  `No TeX manual impact` with a reason.
- Use focused imperative commits. Report behavior, schema, files, persisted
  metadata, exact-SHA checks and gaps. Update affected issues with evidence.
  Use English for technical Markdown and GitHub. [Traceability](docs/AGENT_AUTHORING.md#github-issue-traceability).
- Keep root at 6–10 kB. Keep lessons topical and measure prevention.
