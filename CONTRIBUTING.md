# Contributing to PHP Gallery

Thanks for taking the time to improve PHP Gallery. Bug reports, focused fixes,
documentation improvements, and carefully scoped feature proposals are welcome.

## Before opening an issue

- Use the repository's bug report, feature request, or accessibility issue form
  when it fits. Include the exact PHP Gallery version and enough steps to
  reproduce the behavior.
- Use [GitHub Discussions](https://github.com/klusik/PHP_gallery/discussions)
  for general questions and installation help.
- Do not post credentials, private gallery links, personal data, or security
  vulnerabilities publicly. Follow [SECURITY.md](.github/SECURITY.md) for
  vulnerability reports.

## Development expectations

PHP Gallery targets PHP 8.1 and newer, has no Composer or Node build, and uses
plain PHP, JavaScript, and CSS. Read the repository's `AGENTS.md` and relevant
architecture documentation before changing code. In particular:

- Keep new and materially refactored code within the controller/service/model/
  view ownership rules documented in `AGENTS.md`.
- Follow existing naming, formatting, source documentation, and compatibility
  conventions. Do not add `from __future__ import annotations` to Python code.
  Write each named declaration and its complete contract in the same edit:
  purpose before tags, every parameter, actual return variants, concrete shapes
  and native types. Runtime policy sites independently need purpose, type,
  units,
  scope, consumers and rationale. Use the scanner-checked examples in
  [the authoring reference](docs/AGENT_AUTHORING.md); tag-only comments are
  incomplete.
- Add schema changes under the [migration authoring contract](DATABASE.md#migration-authoring-guidelines).
  Preserve upgrade compatibility and cover behavior through the central audit where
  practical.
- Update permanent Markdown for material changes in the same batch. Synchronize
  all four TeX manual sources when product usage or administration changes.
  Record `No TeX manual impact` for internal changes with a brief reason.
  Release preparation owns PDF builds and release notes. [Documentation rules](docs/AGENTS.md).
- Keep changes focused. Do not include local configuration, credentials,
  uploads, caches, generated deployment archives, or unrelated formatting
  changes.
- For a new or materially changed compatibility branch, explain its reason,
  protected behavior/version/environment, owner, and safe retirement condition
  or permanent-support rationale in the change description. Record high-impact
  paths in [the compatibility registry](docs/COMPATIBILITY_LIFECYCLE.md).
  Mark unmeasured usage and uncertain dates as unknown; removal needs evidence
  that the recorded condition is met.

## Preparing and verifying an ordinary source candidate

Read the [agent verification contract](AGENTS.md#mandatory-agent-verification-contract).
Before writing, verify the current working branch/HEAD, remote head and explicit
branch-scoped user authorization plus usable write permission. Agents must never
directly mutate `develop` or `main`, even through APIs or broad credentials.
Missing authorization or access is BLOCKED before writes.

Finish source, tests, permanent Markdown and affected TeX sections. Leave
PDFs, manual version/date metadata and patch notes to release preparation.
Run `php scripts/audit.php --profile=authoring` before protected integration.
Repair the complete set of findings and run the affected
functional and integration owners on disposable fixtures. Record unavailable
coverage and check that staged contents match the tested state. See
[the central testing guide](TESTING.md#agent-execution-rule).

Save meaningful batches as atomic commits during development. Push the exact authorized `feature/*`, `fix/*`, `bugfix/*`,
`hotfix/*` or `codex/*` ref after checking for concurrent changes. Inspect the
hosted [BASIC results](.github/workflows/candidate-preparation.yml) for that SHA.
Authorized [develop integration](.github/workflows/develop-integration.yml)
prepares generated runtime modules, inventory and full-file hashes and
qualifies the exact prepared SHA with the required BASIC and FULL owners.
Release qualification follows [RELEASE.md](RELEASE.md).

Read the hosted summaries and `source-failures.md` before opening linked JSON
or raw logs. Preserve all mandatory coverage and zero source-contract debt.
Handoff evidence includes the workflow URL, branch, prepared SHA, immutable
comparison base, required job results, and material or manual gaps. Integration
requires successful current hosted evidence for every mandatory owner.

## Guarded release contribution policy

The authoritative contract is
[docs/RELEASE_LIFECYCLE.md](docs/RELEASE_LIFECYCLE.md).
A release begins from an explicitly selected immutable `develop` SHA and a
reviewed previous stable `main` tag. Hosted source-only Stage A and Stage B
precede Copilot/TeX, and the exact prepared candidate is qualified through the
full CI matrix. Existing protected promotion tooling owns the `release -> main`
PR and publication; feature agents never push to `develop` or `main`.

A published tag remains pending until the owner performs a genuine FF to exact Q
or an exact-qualified single-parent equivalent L over parallel develop work.
Require full three-way tree/patch evidence and preserved development history;
matching version metadata/notes alone is insufficient. New develop merge commits
and mandatory develop PRs are incompatible with this model.
Cleanup uses a separately approved exact-ref lease, not routine branch pruning.
If `main` advanced, retain the bounded `release-main-recovery` artifact and
qualify a new reviewed candidate. Missing server-side protections remain
**BLOCKED**, regardless of fixture test results. Ordinary development never
rebuilds tracked manual PDFs.

## Pull requests

1. Start from verified `origin/develop` or the explicitly selected working
   branch and keep the change focused.
2. Explain the user-visible behavior and the reason for the change. Link a
   related issue when one exists.
3. Describe schema, filesystem, compatibility, security, or configuration
   effects when applicable.
4. State the audit profile and result, plus any relevant skips or manual checks
   that remain. Record the final candidate SHA and immutable comparison base,
   and identify the applicable authoring contracts reviewed.
5. Include before/after screenshots for visible UI changes when useful, and
   mention any setup needed to reproduce them.

Opening a pull request does not authorize a release, publication, or deployment.

## Maintainer release workflow

Push a new `release/v_X.Y[.Z]` from develop, wait for automatic preparation and
exact-Q hosted qualification, then approve the bot PR once. Automation performs
a protected standard merge, immutable tag and safe develop FF; GitHub Release
publication stays manual. The maintainer authorizes protected develop
integration to fast-forward to the single qualified squash commit. See
[the release lifecycle](docs/RELEASE_LIFECYCLE.md) for policy visibility,
retries,
parallel develop and separately authorized live acceptance.
