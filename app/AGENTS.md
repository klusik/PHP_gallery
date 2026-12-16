# PHP application instructions

Read [the root contract](../AGENTS.md) first. These rules cover application PHP,
route/runtime ownership, optional capabilities and Admin panel behavior.
For schema-sensitive changes also read
[schema policy](../docs/AGENT_SCHEMA_POLICY.md)
and the relevant DATABASE.md/TESTING.md sections. Authoring syntax belongs in
[the checked examples](../docs/AGENT_AUTHORING.md).

Before Admin presentation changes, read [the design contract](../docs/ADMIN_DESIGN.md).
Use the compact media-player/WinApp visual language. Legacy large blue buttons
with white text are not the design reference for new work.

Prepare compact summaries and context-specific controls for the Admin view.
An absent, partial, corrupt or stale internal index cannot establish that the
user has no data. Express uncertainty and partial counts explicitly. Present
irreversible confirmations only for the selected operation that needs consent.
Verify consent on the server for that operation.

## Coding Style & Naming Conventions

Use the [component catalog](../docs/UI_COMPONENT_CATALOG.md) when composing
shared controls, surfaces, navigation, row tools and tags. Keep native form
semantics, request authority and feature-owned hooks at the existing boundary.
Use `declare(strict_types=1);` in new PHP files and follow the existing 4-space
indentation style. Keep functions small and explicit. New or materially
refactored features should follow the project MVC boundary: models own SQL/data
access, services own reusable domain orchestration and policy, controllers own
HTTP/request-response flow, and views own HTML presentation. Do not move SQL
into controllers/views merely for convenience, and do not let model modules read
request globals or render output. Name controller files by feature area, for
example `admin_galleries_edit.php` or `public_media.php`.

Web requests use the small PHP 8.1-compatible Core runtime in `app/runtime/`;
existing procedural controllers remain the route handlers, and
`app/bootstrap/dispatch.php` remains the canonical route/security table. Runtime
feature loading uses the reviewed generated `app/runtime/modules.php` plan.
Update its authored dependency/root inputs and let hosted preparation regenerate
the plan when route dependencies change. The compiler and source/root policy
checks are development tooling; production performs no source scan or dependency
compilation and has no load-all fallback. Public requests never load umbrella
files. `app/bootstrap_full.php` is the explicit convenience for legacy CLI/test
consumers that need them together; consumers may continue requiring individual
compatibility umbrellas directly. Before adding a dependency edge, inspect the
complete existing closure and reuse an owner only when its whole closure
belongs to the consumer. Preserve valid references, acyclic dependencies,
route ownership, and the prohibition on new duplicate direct ownership within
a route. Record module/file/closure counts as structural evidence for review;
historical growth allowances are not current hard caps. Use named
typed presentation helpers in runtime-scanned views; isolated render fixtures
explicitly load the view owner and retire obsolete dynamic-call review entries.

For a bounded numeric runtime-policy default, define a named constant with the
attached six-field policy comment and use that constant in parameter defaults.
Keep the policy explanation with the owning constant instead of embedding a
multiline comment in a callable signature; keep PHPDoc focused on the callable
contract.

Before adding runtime owners, record trusted-base counts and expected
structural deltas. Label estimates and compare the exact prepared candidate
plan with the immutable trusted base. Structural growth requires explicit
review; graph violations and absolute request-resource ceilings remain hard.
Keep shared media-layout helpers in an existing shared view owner and pass
prepared description HTML. Leave caller-specific Markdown/link discovery with
its current owner so sharing a hero does not expand unrelated route closures.
Keep compact help and factory-value renderers used by several Admin views in
the existing shared UI owner. Review every rendering fixture's imports and
stubs when moving a helper. Preserve each caller's existing translation key,
fallback explanation and setting scope when compacting a shared control;
place long explanations in contextual help on the edited surface.
When a caller explicitly loads a deferred owner, register both its module roots
and the guarded call edges in runtime_module_roots.php; keep presence checks
before the load and actual deferred calls after it.

## Runnable checkout handoff

CI regeneration prepares its temporary checkout, not the developer's checkout.
After route/root or updater-managed input changes, persist the complete canonical
hosted `app/runtime/modules.php`, `app/production-files.json` and
`app/core-manifest.json` outputs on the authorized feature branch. Use the approved
preparation path or its exact-source-SHA artifact and review all three together.
An optional route still needs a plan entry with its capability OFF: startup
validates every registered route, including routes not advertised in discovery.

Before claiming a runnable checkout, qualify the persisted commit and compare
its generated files with that SHA's hosted re-preparation outputs. Later edits
invalidate this proof. Use [authoring and focused tests](../TESTING.md#agent-execution-rule)
for source and fixture feedback. Never hand-edit the plan, compile during web
requests or bypass the stale guard.
Do not dispatch protected integration/release merely to obtain generated files.

When localhost smoke is explicitly requested, reload the exact mount and open a
content route after persistence. On `Server error`, correlate its visible
reference with the configured PHP emergency log, repair the owning state and
repeat the browser check. CI success alone is not evidence that localhost runs.

## Admin log archive work ownership

Maintain zero orphaned archive artifacts. Temporary JSON, HTML and ZIP bytes
belong to one identified, active or safely recoverable job with a deterministic
workspace and a durable checkpoint. Reconcile under the archive lease before
new allocation. Preserve only verified continuation data, remove invalid or
obsolete work, and apply bounded retry when safe cleanup is blocked. Test hard
process loss and repeated failures independently of exception cleanup. Publish
and verify archive segments before deleting their exact represented row
identities. [Archive recovery contract](../docs/ADMIN_LOG_ARCHIVE_RECOVERY.md)

Present Maintenance & archives as one metric strip, one compact retention
summary with an editor on demand, and a wide day list with discovery status
in its header. Keep advanced diagnostics in a collapsed disclosure. Maintain
access to historical and segmented archives independently of cleanup and
distinguish confirmed removal receipts from current inventory observations.
On mobile, prioritize browsing with compact archive rows and contextual
secondary actions. Keep the date filter, full policy and diagnostics on demand.
Retain the same server-backed routes, navigation and authorized actions.

## Translation Catalog Ownership

Author built-in translation keys and values in all EN/CS/DE/SV
`app/lang/*.json` catalogs. Review new literal call sites against matching
keys and placeholders. Regenerate the standalone PHP compatibility dictionaries
with `php scripts/generate_translation_fallbacks.php` and commit the outputs
with their JSON sources. The generator preserves historical membership using
`scripts/translation_fallback_keys.txt`. Add new user-facing keys to JSON.
The loader still supports PHP-only custom packs.

When a model, service, or controller module grows past comfortable reading
length, split it into part files inside a sibling directory named after the
module, and keep the original file as the module entry point holding the module
docblock, shared constants, shared types, and an ordered `require_once` list. Do
not register part files in a top-level layer loader and do not require a part
file from outside its own module, so the historical include contract and load
order stay intact. A part file lives one directory deeper than the entry file,
so re-base every filesystem-relative expression you move into one: the project
root is `dirname(__DIR__, 3)`, and the `dirname(__DIR__, 2)` that was correct in
the entry file silently resolves to `app/` instead. Byte-identical function
bodies do not prove equivalence here, and `php -l` cannot catch it;
`tests/module_split_path_resolution_test.php` enforces the depth and the
resulting storage locations. Widen any path filter that names its own module,
such as backtrace filtering, to cover the whole part directory. Source-level
contract checks must read the whole module: tests use `module_source()` from
`tests/support/module_source.php`, and
`scripts/check_admin_mutation_contracts.php` does the same inside
`contract_file()`. The current split modules are listed under "Split Modules" in
`ARCHITECTURE.md`. Migration files must be timestamp-prefixed, such as
`202606040001_mobile_webdav_upload_tokens.php`. JavaScript and CSS assets should
stay framework-free and be placed in `public/assets/`.

## Strict MVC Requirement

MVC is mandatory for all new code and for any responsibility being materially
refactored. The canonical dependency direction is
`Controller -> Service -> Model`; controllers select views and pass prepared
view-model data. Do not use a controller, service, generic helper, bootstrap
file, or view as a temporary place for SQL. Do not make a view call a
feature-policy/domain service to discover what it should render.

Use these ownership rules:

- Models: SQL, PDO, persistence, schema-specific query construction, row
  mapping.
- Services: reusable use cases, validation independent of HTTP transport, domain
  policy, orchestration, filesystem workflows.
- Controllers: request globals, route/request normalization, authentication/CSRF
  boundary checks, response type/status/headers, service calls, view-model
  preparation.
- Views: markup and presentation-only formatting from already prepared data.

Always prepare complete localized public action URLs in the controller. Pass
the final URL into the view; locale/session resolution belongs with request
policy, including calls to `translation_active_language()`.

Before adding a helper, search for the existing domain owner and
extend/centralize it instead of creating a near-duplicate. Semantic inputs must
cross layers, not SQL fragments. For example, a service may pass a gallery scope
or ID to a model, but not `$whereSql`. Keep existing docstrings/comments when
moving code.

Review persistence as one transition: schema readiness, old fields that take
precedence, atomic updates and failure/reconciliation. A newly saved mode must
not remain silently overridden by an old value.

`scripts/check_mvc_boundaries.php` requires zero strict violations across its
scope and an empty, read-only `scripts/mvc_boundary_baseline.json`. Repair any
strict finding in its owning layer. The separate runtime inventory supports
review of domain boundaries and broader architecture signals.

For public renderer changes, use the existing audience, serialization and
generated markup contracts and their HTTP and locale qualification owners.
[Generated HTML](../ARCHITECTURE.md#generated-html) ·
[Public response checks](../TESTING.md#html-section-comments-and-seo-qualification-522-p2-e-through-p2-g).

## Capability Policy Guidelines

`app/services/feature_flags.php` is the compatibility entry point for the
canonical optional-capability policy implemented in
`app/services/feature_flags/`. Before adding a new toggle, route guard, or
feature-specific enable helper, search the registry and existing domain service
first. Reuse an existing capability or storage owner when the new behavior is
another surface of the same feature. Do not create a second setting merely
because one controller needs a differently named check.

When adding or changing a capability:

1. Register the canonical key in `feature_capability_definitions()` and keep the
   key stable. Declare group, label, description, dependencies, explicit owned
   routes or prefixes, data-disable policy, behavior tags, and specialized
   Settings destination where applicable.
2. Choose one storage owner. Plain capability switches use the existing
   `feature_flag.<key>.enabled` app-setting convention. Existing domain-owned
   masters must use a `domain_adapter`; an already established scalar may use an
   explicit `app_setting` source. Do not shadow an existing domain setting with
   a second feature flag. Derived/read-only state is not writable.
3. Distinguish configured state from effective state.
   `feature_capability_configured_enabled()` is the persisted administrator
   preference. `feature_capability_effective_enabled()` additionally applies
   dependencies and is the normal runtime/UI availability check. Legacy
   `feature_flag_enabled()` intentionally means configured state for
   compatibility and must not be substituted for dependency-aware gating without
   reviewing the caller.
4. Put route ownership in the canonical registry. Routes requiring more than one
   capability belong in `feature_capability_multi_route_requirements()` using
   `all_of` or `any_of`; do not approximate a compound requirement with one
   arbitrary owner. The dispatcher in `app/bootstrap/dispatch.php` enforces
   these requirements before controller execution.
5. Master OFF is non-destructive unless a future design explicitly documents
   otherwise. Preserve subsystem rows, files, review ledgers, translations,
   tags, Trash contents, and subordinate preferences. Turning a capability back
   on should expose the same stored state.
6. Hide capability-owned navigation and controls with the same effective policy
   that protects their actions. For shared pages containing both core and
   optional actions, gate the individual mutation or UI affordance rather than
   making the whole page optional. Read-only diagnostics may remain available
   when only destructive/installer actions are disabled.
7. Preserve schema laziness. Admin > Features health may consume an already
   resolved schema state, but opening the page must not fan out optional
   table/column probes. Feature policy chooses availability;
   `schema_inspection.php`, mutation schema policy, and presentation schema
   policy remain the schema authorities.
8. Fresh-install defaults are allowed only for writable persisted sources and
   are seeded through the existing lifecycle marker. An upgrade fallback and a
   fresh-install default are different concepts; do not rewrite an existing
   administrator preference during upgrade.
9. Register global discoverability through the existing Admin Settings registry
   instead of creating a parallel Settings index. Specialized mutation pages
   remain the owner of their own complex settings and actions.
10. Extend the focused capability contracts when registry structure, adapters,
    routes, dependency semantics, Admin health, or expensive OFF-path behavior
    changes. The authoritative handoff is still the central audit described
    above, not a manual stack of focused tests.

Compatibility wrappers such as `feature_flag_enabled()`,
`set_feature_flag_enabled()`, and `feature_flag_for_route()` remain
intentionally supported because existing callers and tests use them. Do not
remove or silently change their semantics unless all callers are migrated and
the regression suite proves the compatibility contract can be retired.

## Admin Side-Panel Interaction Priority
Treat the existing Admin right-side panel as the primary interaction surface for
every action launched from that panel. When JavaScript is enabled, panel forms
and buttons must complete in place through the existing side-panel/AJAX
workflow: keep the panel open, do not navigate to a standalone Admin route, do
not change `window.location`, and do not reload the page. A normal POST/redirect
route may remain only as a non-JavaScript or direct-page fallback; it must not
be the normal behavior of an action initiated inside the panel.

Because side-panel content is injected dynamically, bind handlers in a way that
also covers newly rendered panel fragments and prevent generic form handlers
from taking over panel-owned actions. When a JavaScript module that owns a panel
action changes, update its cache-busting import so deployed browsers cannot
continue running an older handler. Add focused regression checks for panel
persistence and in-place refresh whenever a side-panel action is added or
changed.

Persistent mutations launched from the right-side panel, including review/ignore
ledgers and reset actions, must use the JSON/AJAX path as the primary browser
pipeline and replace only the owned panel fragment or affected page elements.
Treat the POST/redirect implementation as fallback compatibility. For every new
panel button, test that the browser URL is unchanged, the panel remains open,
and a dynamically re-rendered copy of the same control is still intercepted
without rebinding the whole page.

Every successful persistent side-panel AJAX mutation must return the canonical
envelope built by `app/helpers_mutation.php`: `ok`, `message`, typed `mutation`
metadata with stable `entity_ids`, optional `panel` refresh metadata, explicit
affected `contexts` with observable postconditions where meaningful, and
`fallback` metadata for direct-page use. Browser code must preserve that
envelope through batching/aggregation and pass it to
`public/assets/gallery-modules/admin-mutation-completion.js`; do not reconstruct
completion semantics from workflow-specific top-level URLs, counters, or flags.
Public refresh retry, cache/stale-read handling, postcondition verification, and
stale/out-of-order suppression belong only to the shared coordinator. Workflow
modules may own progress UI and their panel fragment, but must not add a
parallel refresh/retry pipeline. The hosted central mutation-contract suite must
cover `scripts/check_admin_mutation_contracts.php` whenever persistent panel
responses or wiring change.

Do not invent browser confirmation dialogs or extra intermediate navigation for
an explicitly requested one-click/in-place panel action unless the feature
requirements specifically call for confirmation. Destructive operations must
still use the existing authentication, CSRF, authorization, path-safety, and
mutation services.
