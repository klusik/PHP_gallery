# PHP application instructions

Read [root instructions](../AGENTS.md), applicable [schema policy](../docs/AGENT_SCHEMA_POLICY.md)
and [task routing](../CODEMAP.md).
Give Admin compact summaries and contextual controls. Show uncertainty
and partial counts for absent, partial, corrupt or stale indexes. None proves
absence of user data. Confirm only the selected irreversible action needing consent.

## PHP runtime and graph

Keep functions small and explicit, preserve request authority/feature hooks
and name controllers by feature, e.g. `admin_galleries_edit.php`.

Use reviewed `app/runtime/modules.php`. Edit authored roots/dependencies and
regenerate via hosted preparation. Production must not scan sources, compile
dependencies or load all features. Public requests never load legacy umbrellas.
Keep `app/bootstrap_full.php` and individual umbrellas for existing CLI/tests.

Inspect the full trusted-base route closure before adding or reusing an owner.
Require valid references, acyclicity, unchanged route ownership and no new
duplicate direct owners per closure. Measure file/module/route closure deltas
against the immutable trusted base and explicitly review actual structural
growth. Label estimates. Historical counts/timings inform review without setting
caps. Enforce [absolute budgets and graph checks](../ARCHITECTURE.md#runtime-plan-review).

Keep named typed presentation helpers with their view owner. Load it in render
fixtures and retire obsolete dynamic-call review entries. Follow [numeric policy](../docs/AGENT_AUTHORING.md#numeric-and-runtime-policy-contracts)
for bounded PHP parameter defaults and [Split Modules](../ARCHITECTURE.md#split-modules)
for model/service/controller splits.

## Schema and security boundaries

Use explicit `available`, `missing`, `unknown` at sensitive security, mutation
and optional presentation/reporting boundaries. Failed inspection is unknown.
Avoid ambiguous Boolean probes. `app/services/schema_inspection.php` observes
and caches per request. Domain services own availability and mutation policy.
Keep optional probes lazy on passive Admin/public requests.

Preflight all required schema before irreversible DB, filesystem, derivative
or active-file mutation. Confirmed absence permits documented compatibility
or migration/repair bootstrap only. Refuse or safely pause on unknown before
partial commit. Migration callbacks must tolerate preloaded old runtime: file
replacement plus `require_once` cannot load new symbols. Follow the
[schema policy](../docs/AGENT_SCHEMA_POLICY.md) and [migration rules](../DATABASE.md#migration-system).

Dispatcher and security services authorize independently of UI visibility.
Fail closed if guards cannot verify security conditions. Check visibility,
access and NSFW before output on protected gallery, media, thumbnail, metadata
and download routes. Verify consent server-side for the specific irreversible
operation.

Scope photo operation admission and receipts to current authorization, target
and exact original. Verify the staged file and its durable publication before
committing the image and receipt together. A missing receipt never authorizes
an independent replay. Preserve operation identity across image removal.

Never log passwords, tokens, cookies, CSRF values, OAuth secrets, DSNs, API keys
or credentials. Omit raw SQL, PDO exceptions and sensitive paths from public
errors and security diagnostics. Use [bounded fields](../docs/AGENT_SCHEMA_POLICY.md#gallery-access-and-administrator-authentication).

## Updater boundaries

Visitor-started stable updates must work without login, JS or hosting cron.
Trust only published stable GitHub releases for automatic updates. Verify exact
tag/commit, release/asset identity, size, SHA-256, layout and target version before
installing. Require a strictly newer version for automatic stable installation.
Keep explicit supported rollback/reinstall admission and durable pinned artifact
identities/checkpoints.

Send internal continuations only to configured `base_url` with TLS verification,
never incoming Host or arbitrary URLs. Preflight the complete update and
required schema before active-file replacement. Preserve backup and existing
recovery/rollback boundaries. Follow the [updater contract](../docs/AUTOUPDATE.md).

## Runnable checkout handoff

Follow the [runnable checkout contract](../ARCHITECTURE.md#runnable-checkout-handoff)
for hosted outputs, optional route admission and requested localhost smoke.

## Admin log archive work ownership

Use one provably owned workspace with durable recovery. Reconcile before
allocation. Verify published segments before deleting represented rows. Follow
[archive recovery](../docs/ADMIN_LOG_ARCHIVE_RECOVERY.md#zero-orphaned-archive-artifacts)
and [archive operations](../docs/ADMIN_LOG_ARCHIVE_RECOVERY.md#maintenance-diagnostics-workflow).

## Translation Catalog Ownership

Add new user-facing keys and values to all EN/CS/DE/SV JSON catalogs in
`app/lang/`. JSON owns new keys. Check key/placeholder parity across catalogs
and call sites. Follow [compatibility generation and loading](../ARCHITECTURE.md#translation-compatibility).

Follow [migration naming and authoring](../DATABASE.md#migration-authoring-guidelines).
Place framework-free JS/CSS in `public/assets/`.

## Strict MVC Requirement

Apply root MVC to new or materially refactored responsibilities. Keep SQL and
schema-specific query construction in models. Pass semantic inputs. Controllers
prepare complete view models. Views never consult domain policy or request state
to decide rendering. Models must never read request globals or render output.

Controllers prepare and pass complete localized public action URLs to views.
Resolve locale/session in request policy, including `translation_active_language()`.
Extend existing owners. Preserve docstrings/comments during moves.

Review schema readiness, old-field precedence, atomic updates and
failure/reconciliation as one persistence transition. Prevent old values from
silently overriding newly saved modes.

Keep `scripts/check_mvc_boundaries.php` at zero strict findings and
`scripts/mvc_boundary_baseline.json` empty and read-only. Fix violations in their
owning layer. Review domain/architecture signals via the separate runtime inventory.
For public rendering follow audience, serialization and
[generated markup](../ARCHITECTURE.md#generated-html) contracts and their
[HTTP/locale checks](../TESTING.md#html-section-comments-and-seo-qualification-522-p2-e-through-p2-g).

## Capability Policy Guidelines

Keep one capability/setting owner in the existing registry and route policy.
Reuse domain settings via adapters. Forbid shadow flags and writes to derived
state. Separate persisted preference from effective dependency-aware availability.
Master OFF preserves rows, files, ledgers, translations, tags, Trash and subordinate
preferences unless explicitly specified otherwise. Re-enabling exposes preserved state.

Register stable keys and compound route requirements in the
[capability registry](../ARCHITECTURE.md#canonical-capability-policy). Enforce
via dispatcher. Apply one effective policy to controls/actions, gating only
feature-owned affordances on shared pages. Keep safe read-only diagnostics when
only destructive/installer actions are disabled. Register Admin Settings discovery.
Keep complex actions with existing specialists. Extend focused registry,
dependency, health and OFF-path contracts.

Seed fresh defaults only for writable persisted sources via the existing
lifecycle marker. Upgrade fallbacks must never rewrite administrator preferences.
Keep legacy feature-flag wrappers and semantics until migrated callers, safe
regression evidence and authorized retirement permit removal.

## Admin Side-Panel Interaction Priority

Complete right-side panel actions in place via AJAX. Keep the panel open and
URL stable without reload/navigation. Retain direct-page/no-JS POST/redirect
fallback. Bind dynamic controls and prevent generic takeover. For new/changed
actions, verify stable URL, open panel and re-rendered controls without
whole-page rebinding.

Pass the [canonical mutation envelope](../ARCHITECTURE.md#canonical-admin-mutation-completion-pipeline)
unchanged through batching to shared `admin-mutation-completion.js`. Replace
only owned fragments or affected elements. The coordinator alone owns refresh,
retry, stale/cache and out-of-order handling and postcondition verification.
Preserve canonical helper metadata/API checks. Run the existing hosted
mutation-contract suite for persistent response or wiring changes.

For explicitly requested one-click/in-place actions, add browser confirmation
or intermediate navigation only when the feature requires confirmation.
Destructive actions must use existing authentication, CSRF, authorization,
path-safety and mutation services.
