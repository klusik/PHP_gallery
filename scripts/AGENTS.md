# CLI tooling, audit and packaging instructions

Read [root AGENTS](../AGENTS.md) and
[checked authoring examples](../docs/AGENT_AUTHORING.md).
For scanner/audit/CI composition or evidence changes also read
[.github instructions](../.github/AGENTS.md) and the
[CI technical contract](../docs/CI_COVERAGE_REUSE_CONTRACT.md).
Use the [authoring preflight](../TESTING.md#agent-execution-rule) and affected
registered suites in the agent workspace. Hosted preparation owns the generated
artifacts below.

## WinApp Qt-only tooling

Apply the [Qt-only policy](../docs/WINAPP_GUI_BACKENDS.md) to all active WinApp
scripts, audit selectors, packaging and performance harnesses. Remove any
retired Tk/Tcl code or references discovered during a task in the same change;
port still-needed checks to Qt/shared owners. Preserve immutable historical
proof, upgrade cleanup and negative checks. Do not remove coverage to obtain a
passing audit, or leave executable references to deleted Tk modules. Maintain
the zero-tolerance AST/packaging checks in `python-import-policy`, invoked
before hosted BASIC and by the shared FULL owner. Preserve exact file/line
findings, negative fixtures and fail-closed parser coverage.

## Source, generated artifacts and inventory

`scripts/audit.php` is the sole test orchestrator, including syntax, contracts,
Node fixtures, PHP regressions, WinApp and compact PASS/FAIL/SKIP/BLOCKED
reporting.
`scripts/audit_registry.php` owns profiles/suites and exceptional invocations;
`scripts/audit_php_registry.php` owns PHP selection/serial reasons.
`tests/run.php`
is a compatibility wrapper, never an agent verification entrypoint. Do not
create
a parallel test registry in YAML.

Finish source/tests/permanent docs and stage new/deleted membership before the
source commit: inventory reads Git's index. Include development/documentation
paths in source-review inventory even when excluded from production. Production
file-set equality alone does not prove complete inventory freshness.

Hosted `prepare_candidate.php` prepares reviewed runtime modules, production
inventory and final complete-file manifest hashes in dependency order, followed
by read-only `--check`. Identical inputs must not rewrite artifacts/timestamps.
Edit authored runtime roots/dependencies, not generated modules.php. Preserve
graph invariants and treat closure/count changes as review evidence, as described
in [app instructions](../app/AGENTS.md). Local preparation is maintainer recovery
only when explicitly requested or hosted preparation is unavailable.

`scripts/package_production.php` is the canonical PHP folder/ZIP builder. It
refuses stale generated integrity before staging and verifies actual selected
bytes. It does not repair generated state. `scripts/release_files.php` is a
policy-inspection bridge; membership alone is not content integrity. Production
packages exclude tests, media and installation state. Historical shell deploy,
interactive packaging and FTP credential/upload paths are removed; do not
restore
them. Default release artifact restrictions are in
[docs/AGENTS.md](../docs/AGENTS.md) and [RELEASE.md](../RELEASE.md).

Any updater-managed change needs a fresh `app/core-manifest.json` before a
release
commit, archive or production handoff. An explicitly requested affected-files
ZIP
containing managed files must include that fresh manifest. Never hash truncated
Contents API data.

## Source-contract scope

The central Python import policy always rejects postponed annotations and
function-local imports. Keep both absolute rules in the existing AST scanner
and preserve module-level conditional dependencies.

Reuse existing declaration/header/policy scanners; do not duplicate their rules.
The named-declaration scanners and historical presence check share the anonymous
function exemption; native typing, class documentation and parser coverage
remain
independent. Preserve checked examples and negative cases in AGENT_AUTHORING.md.

Always use descriptive named constants for operational numbers in tools,
including
timeouts, decoder depths, size/count limits, retry intervals and defaults.
Attach
purpose, `Type`, `Units`, `Scope`, `Consumers` and `Rationale` to each owner;
state
the actual value and why it fits the protected operation. For format-native
named
YAML/JSON settings, document the same facts in attached comments or the
permanent
configuration reference. Explain grammar offsets and test boundary values
locally
instead of inventing configuration for structural arithmetic. Review every new
numeric policy in the batch, including its test bridge and delegated children.
Whole-tree policy inventory covers tooling as well as runtime source. Repair
every reliable finding and retain the zero-only policy and frozen provenance.
Use the read-only compatibility checker for baseline diagnostics. Preserve the
MVC checker's empty signature list and reject recovery paths that could create
allowances. [Source-contract owners](../TESTING.md#whole-tree-source-contracts).

BASIC checks syntax and changed declaration docs. The whole-tree source gate
owns native attribution headers and zero reliable findings. Adding a
cheap changed-header gate is a separate evaluator/CI change: reuse
`header_issues()`
and the existing inventory/selection semantics, retain diagnostics and
explicitly
qualify/install any affected CI authority before relying on it.

`authoring` checks the current working tree against a verified immutable base.
`quick` combines curated functional checks, runtime probes and a narrower source
check set. `full` retains the
complete owners and `release` adds release checks under the release lifecycle.
Use installed workflow ownership to establish hosted coverage. Missing required
runtime, base or parser coverage is BLOCKED.

Preserve hard include-probe and request-memory ceilings where declared by the
trusted registry. Route probes cover their registered routes with an owned
disposable fixture (otherwise explicit SKIP). Route file/include totals are
structural observations, not growth gates. Route HTTP timing is informational;
isolated CLI allocation and supported per-request HTTP allocation retain their
absolute memory checks. Detailed runtime and parallel ownership remains in
TESTING.md and the CI technical contract.
