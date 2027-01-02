# Repository Guidelines

## Interactive communication and progress

- Use Czech for user-facing communication and project languages for source,
  comments, docstrings, commits, issues, PRs and docs.
- Prefix every user-facing message, including first update, questions,
  blockers, waits and final handoff, with actual `HH:MM:SS UTC` from a reliable
  clock. Add the date across midnight or when needed.
- Report active work and waits every 2–5 minutes in 1–4 sentences. Separate
  local checks, hosted qualification and integration. State evidence, blockers
  and next steps. Give percentages only with measured denominators.
- Flag unexpected errors promptly, preserve atomic work and resume reporting.
  Never start polls, agents, commands or automation solely to report.
- Keep docs, prompts, CI reports and handoffs concise and issue/PR messages
  self-contained. Use structure where useful. [Communication guide](docs/AGENT_AUTHORING.md#technical-communication).

### Instruction and Markdown density

- Write dense, precise Markdown and short imperative AGENTS contracts. Preserve
  scope, conditions, exceptions, exact examples, legal and mechanically consumed
  content, evidence and executable procedures. Keep rationale at canonical owners.
- Document the current system only, including in README. Exempt every
  `PATCH_NOTES.md`. Update contracts in place, preserve active compatibility,
  migration, recovery and acceptance, and keep chronology in Git, issues, PRs
  and qualification records. Avoid minification and semantic loss.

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

- Find scoped AGENTS for actual edited paths, even from root. Read applicable
  sections once. Verify branch, scope, owners, implementation,
  callers, tests and docs. User rules prevail.
- Ship declarations with docstrings, types, policy comments, headers and
  permanent docs.

## Required area instructions

Use [task routing](CODEMAP.md#task-routing) and scoped owners
[app](app/AGENTS.md), [assets](public/assets/AGENTS.md),
[tests](tests/AGENTS.md), [scripts](scripts/AGENTS.md), [CI](.github/AGENTS.md),
[WinApp](winapp/AGENTS.md) and [docs](docs/AGENTS.md). Apply the
[web UI rules](public/assets/AGENTS.md#web-ui-contract) to all visible web
changes, including PHP-only markup.

## Branch authorization and repository safety

- In-scope work authorizes branch/PR work, review, testing, qualification,
  leased feature squash and protected develop integration. Arrange required
  independent review. Reuse a suitable selected branch.
- Escalate material scope changes or blockers. Require access, evidence and gates.
- Run Git outside the sandbox. Verify scope, heads and access. Preserve concurrent
  work and reconcile bot changes before fixes. Use [fast-forward pushes](TESTING.md#remote-work-checkpoints)
  and [exact leases](.github/AGENTS.md#squash-checkpoint-after-preparation).
- Use Rudolf Klusal <klusik@klusik.cz> (GitHub `klusik`) as author for
  owner-authorized project work. Preserve existing authors and actual committer,
  signatures and publish authority. Set authorship before qualification.
  Follow [signed automation limits](docs/CI_COVERAGE_REUSE_CONTRACT.md#commit-authorship).
- Use installed workflows and authenticated dispatch for `develop` and `main`.
  Prohibit direct writes and bypass.
- The [exact release PR](docs/RELEASE_LIFECYCLE.md#approval-and-automatic-completion)
  is the sole standard human approval before `main` integration and publication
  of the approved version. Ordinary development grants no release authority.
- Exclude credentials, `config.php`, uploads, caches, deploy archives and agent
  state. Use `config.example.php`, existing access services and the
  [local state policy](docs/PRODUCTION_FILES.md#local-development-state).
  Recheck saved paths before retrying missing tools.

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
  to added and changed declarations, including body-only edits, named nested
  functions and classes. State purpose before tags. Place PHPDoc/JSDoc immediately
  above declarations and Python docstrings first. Preserve existing comments.
- Match names, types, descriptions and all return variants, including
  `void`, `None` and `null`. Exempt only anonymous callables from docstrings.
  Keep native typing and explicitly type PHP callbacks, including `array_map()`.
  Never add named helpers solely for documentation checks.
- Use typed Google-style Python `Args:` and `Returns:` with
  [legacy parser compatibility](docs/AGENT_AUTHORING.md#python-native-annotations-and-typed-google-style-docstring).
  Describe known collection elements and record fields. Avoid bare `Array`/
  `Object`, `mixed`, `any` and wildcards. Retain
  [existing exceptions](docs/AGENT_AUTHORING.md#javascript-summary-concrete-fields-and-nullable-return).

### Native attribution and numeric policy

- Use native leading [project headers](docs/AGENT_AUTHORING.md#new-file-attribution)
  on new admitted files: Project, Repository, File, Module Type, Purpose,
  Responsibilities, Author and License. Correct copied paths and responsibilities.
- Name new/materially changed operational values at their code, tool or test
  owner, including all new timer/sleep intervals, bounds and defaults. Document
  value, purpose, Type, Units, Scope, Consumers and Rationale. Accept `@var`/
  `@type`. Derive rationale from protected behavior or explicit decisions.
  [Numeric policy](docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts).

## Mandatory Agent Verification Contract

- Push meaningful reviewed checkpoints before complete qualification where
  appropriate. Run focused local checks and reproduce failures.
- Use installed read-only hosted authoring and disposable local integration.
  Require exact prepared SHA BASIC and FULL, authenticated reports and source
  fingerprints. Missing or failed coverage blocks qualification. Do not repeat the
  complete workspace audit after authoritative hosted success.
- Complete develop integration under the
  [installed contract](docs/CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract)
  and [equivalence proof](docs/CI_COVERAGE_REUSE_CONTRACT.md#protected-policy-equivalence).
  Record required independent exact-candidate review. Escalate unresolved
  protected changes or material scope changes. Historical evidence grants no
  write authority. Preserve guarantees through approved
  [#606 changes](https://github.com/klusik/PHP_gallery/issues/606).

### Systemic regression resolution

- Reproduce shared implementation, lifecycle, fixture, dependency, cleanup or
  infrastructure failures locally. Repair equivalent owners and call sites.
  Check affected cases before requalification via the central planner.
- Preserve assertions and reporting. Increase timeouts only with evidence the
  limit is wrong. Never substitute more time for fixing the cause.

## Regression and capacity workload policy

- Classify workloads and delegated children with the [central registry](tests/AGENTS.md#workload-class-and-fixture-admission).
  Run bounded routine regressions. Reserve capacity/stress work for explicitly
  scoped tasks and [existing admission](.github/AGENTS.md#owner-requested-admin-log-capacity).
  Identify the workload and explain material impact.

## Before-commit and handoff checklist

- Review the full diff, tools and fixtures. Stage additions/deletions.
- Update contracts and affected [manuals](docs/AGENTS.md) or record
  `No TeX manual impact` with a reason.
- Use focused imperative commits. Report behavior, schema, files, persisted
  metadata, exact-SHA checks and gaps. Update affected issues with evidence.
  Use English for technical Markdown and GitHub. [Traceability](docs/AGENT_AUTHORING.md#github-issue-traceability).
- Keep root at 6–10 kB. Keep lessons topical and measure prevention.
