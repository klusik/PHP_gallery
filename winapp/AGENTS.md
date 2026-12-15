# Windows companion instructions

Read [root AGENTS](../AGENTS.md), [winapp/README.md](README.md) and applicable
[checked authoring examples](../docs/AGENT_AUTHORING.md) before editing. CI and
packaging changes also require [.github rules](../.github/AGENTS.md) and
[scripts rules](../scripts/AGENTS.md); fixtures require
[tests rules](../tests/AGENTS.md).
For source ownership and focused test discovery, use the
[WinApp CODEMAP](../CODEMAP.md#winapp-source-ownership).

## Qt-only desktop runtime (Binding)

Internal safety mechanisms must preserve the user's ability to perform the
application's primary function. Historical state, recoverable inconsistencies
and unrelated operations must not indefinitely block new user intent. Automatic
recovery and isolation of unresolved historical work are preferred over
transferring internal state management to the user.

Follow the [Qt-only desktop runtime policy](../docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy).
Qt/PySide6 (Qt Widgets and Qt Quick) is the sole supported desktop GUI, not a
preferred alternative. Implement all GUI features, fixes, recovery and
maintenance exclusively in Qt. Do not restore Tkinter, Tcl/Tk, ttk, legacy
widgets, toolkit adapters, backend selectors or Tk fallback paths.

For every implementation, review and refactor, inspect affected code and its
callers for retired Tk remnants. If any are discovered, remove them in the
same change, even if unrelated to the original feature. Remove stale imports,
branches, modules, dependencies, packaging entries, active tests, fixtures,
benchmarks, CI selectors, translations and misleading current instructions.
Move still-required behavior and regression assertions to the Qt or shared
owner before removing obsolete code. Verify affected callers and hosted tests;
never silence a failure or drop shared behavior merely to remove Tk.

Implement queue, persistence, transport, authorization, SimConnect, AI and
other domain changes in the shared owner and qualify behavior directly.
Preserve existing profiles, credentials, history, queue journals, historical
evidence and negative checks that forbid Tk. Reading or ignoring old settings
and removing obsolete installed runtime files are compatibility operations,
not permission to retain or execute the retired GUI. Do not delete user data,
shared services, comments or docstrings on the basis of names alone; correct
stale descriptions in place. If safe removal is genuinely blocked, record the
exact blocker and keep the task incomplete rather than declaring cleanup done.

Never use Python `from __future__ import annotations` or function-local
imports. Put optional or platform-specific imports in module-level guards.
Resolve dependency cycles by moving ownership to an independent module.
Write factual docstrings
and native types with every new/changed named function, method or class;
describe
all parameters, concrete structures and return variants. Preserve comments and
complete native headers. Extend the existing owner instead of duplicating
policy.

Qt controls, dialogs and surfaces use their existing native presentation
owners and toolkit widgets. Keep widget construction and interaction policy in
the owning Qt presentation module; domain behavior belongs in shared owners.

For callbacks without explicit parameters, omit `Args:` and document `None`
only under `Returns:`. List only parameters present in the native signature.

Write Python parameters as Google-style `Args:` entries, for example
`enabled (bool): Whether this watcher admits UTC synchronization.` Write the
result under `Returns:`, including `None` for a procedure. Use the checked
Python example in
[authoring](../docs/AGENT_AUTHORING.md#python-native-annotations-and-typed-google-style-docstring)
when completing a declaration; parameter names, types and descriptions must
match its native signature, including optional and variadic arguments.
Describe callbacks with their `Callable` signatures, host objects with concrete
Pillow/PySide6/ctypes types, and JSON inputs with their actual elements/fields.

Before publishing Python source built through an API or escaped string,
inspect the returned blob at every replaced declaration boundary. Keep physical
line breaks as source lines; retain literal escapes only inside Python strings.

When a fixture bypasses a worker constructor, initialize its complete current
lifecycle state and preserve the behavioral assertions for existing consumers.
Give widget-constructor spies a distinct instance per call and model the
invoking
toplevel's numeric geometry when exercising shared dialog placement. Assert the
parent container's row separately from its child controls' rows after nesting.
For ReportLab documents, set forwarded canvas options on their document owner;
verify actual PDF catalog metadata and stable output hashes after manifest loss.
Keep binary assertion messages concise while retaining the exact conditions.

Scope simulated Windows platform attributes to the tested transport module's
namespace so host pathlib/profile lookup and diagnostic redaction retain the
runner's actual platform during portable native fixtures.

Supply every required sample-builder field in each replay phase, including
explicit zero vertical speed for fixed-altitude airborne and ground rows.
Review all related builder calls when adding vectors; keep the helper's required
arguments and behavioral assertions strict.

PHP Gallery remains authoritative for server authentication, validation, storage
and access policy; preserve the companion's documented compatibility
entrypoints.
Keep permanent Markdown and affected sections in all four TeX sources
synchronized.
Run the [authoring preflight and affected WinApp owners](../TESTING.md#agent-execution-rule)
where their prerequisites are available. Record portable and native Qt coverage
individually. Hosted central CI qualifies the exact candidate.

Preserve the independent WinApp version unless explicitly asked to change it.
Rebuild the installer only when shipped app code/assets/dependencies/runtime
binaries or installer/build behavior changed since the prior installer. CMS-only
markers, docs and test fixes leave winapp/dist untouched. Installer generation,
qualification and publication are separate; release rules are in RELEASE.md and
docs/AGENTS.md. Do not create deploy bundles or publish without explicit
authority.

When editing Google-style parameter docs, preserve the `Args:` heading for
all remaining parameters after removing implicit `self`/`cls`. Document each
variadic argument with its native element type, and retain concrete SDK argument
order in the prose. Keep continuation prose free of parameter-like `name:`
fragments so declaration scanners can distinguish it from parameter entries.
