# CLI tooling, audit and packaging instructions

Read [root](../AGENTS.md) and [checked examples](../docs/AGENT_AUTHORING.md).
For scanner, audit, CI composition or evidence changes, read
[CI instructions](../.github/AGENTS.md) and the
[CI contract](../docs/CI_COVERAGE_REUSE_CONTRACT.md). Use local
[authoring preflight](../TESTING.md#agent-execution-rule) and affected suites.

## WinApp Qt-only tooling

Apply the [Qt policy](../docs/WINAPP_GUI_BACKENDS.md) to active scripts, audit
selectors, packaging and performance harnesses. Remove discovered Tk/Tcl
remnants in the same change. Port required checks to Qt/shared owners. Preserve
immutable proof and upgrade cleanup under the
[evidence contract](../docs/WINAPP_GUI_BACKENDS.md#remove-discovered-tk-remnants-in-the-same-change).
Never drop coverage to pass or retain executable references to deleted Tk
modules. Keep zero-tolerance AST/packaging checks in `python-import-policy`
before hosted BASIC and in shared FULL. Preserve file/line findings, negative
fixtures and fail-closed parsing.

## Source, generated artifacts and inventory

- Use `scripts/audit.php` as sole orchestrator for syntax, contracts, Node/PHP
  fixtures, WinApp and compact PASS/FAIL/SKIP/BLOCKED reports.
  `scripts/audit_registry.php` owns suites, profiles and exceptional invocations.
  `scripts/audit_php_registry.php` owns PHP selection and serial reasons.
  Keep `tests/run.php` a compatibility wrapper only. Never duplicate the
  registry in YAML.
- Hosted preparation owns reviewed runtime modules, production inventory, then
  complete-file manifest. Keep deterministic order and avoid unnecessary
  rewrites or timestamp changes for identical generator inputs. Never edit
  generated outputs or bypass stale guards. Follow
  [preparation/membership](../TESTING.md#generated-candidate-preparation) and
  [runtime graph invariants](../app/AGENTS.md).
- Build production folders/ZIPs with `scripts/package_production.php`. Refuse
  stale integrity before staging and verify actual selected bytes. Do not repair
  generated state in packaging. `scripts/release_files.php` inspects membership
  only. Exclude tests, media and installation state. Never restore shell deploy,
  interactive packaging or FTP credential/upload paths. Follow
  [artifact rules](../docs/AGENTS.md) and [release policy](../RELEASE.md).
- Refresh `app/core-manifest.json` for updater-managed changes before release
  commit, archive or production handoff. Include it in explicitly requested
  affected-files ZIPs with managed files. Never hash truncated Contents API data.

## Source-contract scope

- Enforce [root Python import rules](../AGENTS.md#code-and-declaration-essentials)
  in the existing AST scanner. Preserve conditional dependencies at module scope.
- Reuse declaration/header/policy scanners without rule duplication. Retain the
  named-declaration and historical presence checks' anonymous-function
  exemption. Keep native typing, class docs and parsing independent. Preserve
  checked examples and negative cases in AGENT_AUTHORING.md.
- Enforce root numeric policy in tools, test bridges and delegated children.
  Follow [configuration/literal rules](../docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts).
  Inventory the whole tree including tools. Fix reliable findings and keep
  zero-only policy, frozen provenance and an empty MVC signature list. Use the
  read-only compatibility checker for baseline diagnostics. Reject recovery that
  adds allowances. [Source owners](../TESTING.md#whole-tree-source-contracts).
- Follow [installed BASIC/header scopes](../docs/CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract).
  Reuse `header_issues()`, inventory and selection semantics in authority
  changes. Retain diagnostics and explicitly qualify/install changed authority.
- `authoring` checks the worktree against a verified immutable base. `quick`
  combines selected functional/runtime probes and narrower source checks.
  `full` keeps complete owners and `release` adds lifecycle checks. Establish
  hosted coverage through installed workflow ownership. Missing required
  runtime, base or parser coverage is BLOCKED.
- Enforce trusted include and request-memory ceilings with owned disposable
  fixtures on registered routes, otherwise explicit SKIP. Treat file/include
  totals as observations without growth gates and HTTP timing as advisory. Keep absolute
  CLI and supported per-request HTTP allocation checks. See
  [testing](../TESTING.md) and the [CI contract](../docs/CI_COVERAGE_REUSE_CONTRACT.md)
  for runtime and parallel ownership.
