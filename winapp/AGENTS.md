# Windows companion instructions

Read relevant [WinApp owners and tests](../CODEMAP.md#winapp-source-ownership)
and [product sections](README.md). Apply scoped CI, scripts and test instructions
for packaging, qualification or fixture changes.

## Qt-only desktop runtime (Binding)

Keep the primary task usable. Historical state, recoverable inconsistencies and
unrelated operations must not indefinitely block new intent. Prefer safe
automatic recovery and isolate unresolved work without burdening the user.

Persist exact upload intent before dispatch and trust only verified server
receipts for completion and source deletion. Reconcile ambiguous outcomes under
the same supported operation identity. Retain the original and the legacy
review barrier when the server cannot prove the outcome. Keep one physical
mutating owner until its release is observed. Keep ordinary recovery non-modal,
bounded and off the GUI thread. Preserve damaged state and verified recovery
evidence. Treat a native test process failure as a failure even after assertions
or a result report succeed.

Inspect affected code and callers in every change and review. Move required
behavior and regression assertions to Qt or shared owners before removing active
Tk remnants in the same change, even outside the feature. Verify callers, hosted
coverage and shipped payload where applicable. Preserve failures and shared
behavior. Report exact safety or verification blockers and keep work incomplete.
Retry a refused startup Import with its exact prepared thread and bounded
monotonic timing. Retain any physically entered owner and honor explicit exit.
Never delete user data, shared services, comments or docstrings based on Tk
names. Correct obsolete prose in place. Follow
[retirement and evidence](../docs/WINAPP_GUI_BACKENDS.md#remove-discovered-tk-remnants-in-the-same-change).

Reuse native Qt Widgets, Qt Quick surfaces and dialogs. Qt owners construct
widgets and own interactions. Shared owners implement and qualify queue,
persistence, transport, authorization, SimConnect, AI and other domain behavior.
PHP Gallery owns server authentication, validation, storage and access. Preserve
documented compatibility entrypoints. Retain profiles, credentials, history and
queue journals through recovery and upgrade. Read legacy settings and remove
owned obsolete runtime files without executing Tk. See
[Activity ownership](../docs/UPLOADER_QUEUE.md#ownership-and-durable-admission)
and [AI recovery boundaries](../docs/WINAPP_STABILIZATION.md#persistence-evidence-and-recovery-boundaries).

Guard optional and platform imports at module scope. Resolve cycles in an
independent shared module. Document callbacks with concrete `Callable`
signatures, host objects with actual Pillow/PySide6/ctypes types, and JSON with
actual elements and fields. Follow the
[Python source blob check](../docs/AGENT_AUTHORING.md#python-source-written-through-apis-or-escaped-strings).

## Verification and packaging

Use [fixture contracts](../docs/WINAPP_GUI_BACKENDS.md#fixture-contracts) and
run [authoring preflight and affected WinApp owners](../TESTING.md#agent-execution-rule)
where prerequisites exist. Report [portable and native coverage separately](../docs/WINAPP_GUI_BACKENDS.md#automatic-enforcement).
Qualify the exact candidate through the authoritative hosted check.

Keep the independent WinApp version unless explicitly requested, including for
CMS-only changes. Qualify generated installers autonomously. Verify each
generation, qualification and publication step. Publish only under the
approved release PR for that version. Follow the
[installer contract](../RELEASE.md#windows-installer-change-detection) and
[artifact policy](../docs/AGENTS.md#release-preparation-artifact-policy).
