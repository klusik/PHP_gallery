<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: docs/SOURCE_CONTRACT_INVENTORY.md
Module Type: Source Review Inventory
Purpose: Record source coverage, remaining documentation debt and reviewed MVC ownership.
Responsibilities:
  - Preserve actionable counts, provenance exclusions and verification limitations.
Author: Rudolf Klusal
-->

# First-party source contract inventory

Run the [whole-tree source contracts](../TESTING.md#whole-tree-source-contracts).
Scans do not execute application files, open live configuration, query a
database or mutate gallery data. For current path/line/rule reports use JSON
output from [source documentation](../scripts/check_source_documentation.php)
and [policy constants](../scripts/check_policy_constants.php). Inspect actual
declarations, lifecycle and data shapes. Scanner silence cannot establish
complete language coverage or truthful comments.

<a id="measured-snapshot-and-completion-status"></a>

## Discovery, attribution and provenance

The shared owner is
[scripts/source_contracts/inventory.php](../scripts/source_contracts/inventory.php).
Directories are pruned before recursion; symlinks are never followed.
Installation/private exclusions: config.php, .env-prefixed files, custom.css,
cache, data, galleries, logs, tmp and generated HTTP monitor logs. Generated and
third-party tree exclusions: deploy, vendor, node_modules, Python
bytecode/caches/virtual environments. Tool-state exclusions: Git, IDE and
documented agent-local folders. The JSON exclusion list records encountered
paths;
their contents are neither read nor counted as first-party source.

The exact upstream SVG exclusions are not a first-party header allowlist:

| Paths | Existing provenance evidence |
| --- | --- |
| public/assets/flags/cz.svg, de.svg, gb.svg, se.svg | [lipis/flag-icons v7.2.3](https://github.com/lipis/flag-icons/tree/v7.2.3), served locally. [MIT license](../public/assets/flags/LICENSE.flag-icons.md) retains upstream attribution. |
| public/assets/link-icons/brands.svg | Bootstrap Icons derivation in public/assets/link-icons/README.md; LICENSE.bootstrap-icons.md retains upstream attribution. |

Require native headers for first-party SVGs outside these five exact paths.
YAML, HTML, TeX and Apache .htaccess use prolog-aware native comments.
Markdown author metadata uses HTML comments where required. Account for JSON,
.gitignore, text manifests, dependency lists and generated TeX, PDF and binary
artifacts without introducing invalid comments. Keep generated monitor HTML
outside the source inventory. Embedded languages and binary provenance still
need manual review.

## Declaration and docstring coverage limits

Use [declarations and data shapes](CODE_DOCUMENTATION.md#declarations-and-data-shapes)
and [enforcement](CODE_DOCUMENTATION.md#enforcement-and-integration).
Review behavioral side effects, complete exception contracts, sensitivity and
record semantics. Primitive agreement is not a general type checker.

## Constants: owners and remaining work

Duplicate names do not prove duplicate policy: namespaces,
classes, guarded compatibility definitions and separate JS modules require
tracing. Lexical consumer paths provide starting points, not a resolved
dependency graph. Zero/one counter initialization is excluded from assignment
candidates; literal timer arguments remain reviewable. Numeric values, source
snippets and string contents are never emitted.

| Policy family | Owner and required migration decision |
| --- | --- |
| Deployment-tunable runtime budgets | configuration_defaults.php via cms_runtime_limit(); retain administrator overrides and bounded validation. |
| Immutable protocol/schema/security vocabulary | app/policy_constants.php, Gallery\\Core namespace; parent owns active runtime migration. Do not copy invariants into writable defaults. |
| Browser policy | Existing prepared view models and focused module definitions; expose only required public values and trace fallbacks to their server owner. |
| Early runtime and standalone tools | Minimal immutable interface without configuration/bootstrap dependencies; developer-only output constants stay with their CLI owner. |
| CSS durations | Review visual policy and reduced-motion semantics, not every numeric style value. |
| Python/PowerShell/shell/batch | Assignment candidates only; native parsing and consumer tracing pending. |

Multi-constant statements, lower-case names, dynamic define names, configuration
map entries and repeated semantic strings require further inventory semantics.
Existing P1/P2 implementation documentation remains visible debt without a
baseline exemption. No magic-value-free claim is made. Remediation must identify
actual scope/units/rationale, preserve live configuration and never expose
secrets. Do not introduce named ONE/TWO constants without semantic policy.

<a id="changed-runtime-policy-gate-checkpoint"></a>

Follow [runtime enforcement](CODE_DOCUMENTATION.md#changed-runtime-policy-enforcement)
for immutable base failure, true field separation, moved-versus-copied
semantics and the difference between coverage review and strict findings.

## MVC advisory ownership review

Use [scoped MVC instructions](../app/AGENTS.md#strict-mvc-requirement) and `scripts/check_mvc_boundaries.php` for current rule ownership. Preserve these review boundaries:

- Deliberate HTTP/request/session/response and early diagnostic adapters differ from domain services. Keep compatibility wrappers, one-time storage and bounded private diagnostic cleanup.
- The converted core, security, service sessions, report-job parts and WebDAV mutation rules have explicit scopes. Other siblings and read-only infrastructure are not reclassified by proximity.
- Follow actual SQL/model ownership, normalized request context, moved filesystem ownership and caller-owned checkpoints when considering any outstanding advisory row. Preserve policy/authorization/cleanup decisions, including old configuration/auth/NSFW paths. Token review does not resolve dynamic calls, imports or object types; follow callers and check corresponding negatives.

<a id="verification-and-integration-handoff"></a>
<a id="changed-declaration-gate-remediation-queue"></a>
<a id="exact-changed-path-handoff"></a>

Use current [qualification](../TESTING.md#whole-tree-source-contracts) and the
[declaration contract](AGENT_AUTHORING.md#declaration-contracts), including
its opaque-unused PHP exception.
