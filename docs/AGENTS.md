# Documentation and manual instructions

Apply to all repository Markdown and maintained TeX. Use root AGENTS and
[CODEMAP](../CODEMAP.md) to find owners, rule sections and tests for actual
edited paths. Read relevant sections only.

## Maintaining instructions

- Give each normative rule one owner. Link elsewhere. Replace superseded
  instructions and remove duplicates. Update existing contracts when behavior,
  ownership, verification or other current information changes. Issue
  implementation alone does not warrant more prose.
- Keep TESTING, ARCHITECTURE and DATABASE as current entry points. Never use
  them as append-only implementation logs or append completed phases as
  parallel specifications. Retain immutable references where needed for
  current requirements, evidence or provenance. Preserve open commitments,
  executable examples, legal notices and release markers. Historical reports
  provide no write or qualification authority.
- Target 6–8 kB root AGENTS (10 kB upper), 6 kB scoped AGENTS (8 kB upper),
  16 KiB discovery chains (20 KiB upper), 56 kB all AGENTS, 15 kB root indexes,
  and 5–12 kB topical Markdown (20 kB upper). Target 3,000,000 non-exempt
  UTF-8 bytes overall, with 3,150,000 as the ceiling without maintainer approval.
  Preserve binding rules and document genuine exceptions. No fragmentation,
  minification, bulk instruction loading or archive dumping. Exempt only
  basenames README.md and PATCH_NOTES.md (case-insensitive). Keep redundant
  policy and reports out of exempt files. Keep discovery chains comfortably
  below the [default 32 KiB context cap](https://learn.chatgpt.com/docs/agent-configuration/agents-md).
- Preserve checked-example markers, order and valid examples in
  [AGENT_AUTHORING.md](AGENT_AUTHORING.md). Use its
  [reports](AGENT_AUTHORING.md#measuring-prevention) for first-pass authoring,
  repair commits and avoidable FULL starts.

## WinApp Qt-only documentation (Binding)

Describe only Qt/PySide6 in current WinApp guidance and examples. Correct
retired Tk implementation references in the same change. Preserve dated results,
provenance and release facts under the
[Qt-only evidence policy](WINAPP_GUI_BACKENDS.md#remove-discovered-tk-remnants-in-the-same-change).

## Continuous Documentation Synchronization

Update affected permanent contracts in the same batch as material product,
admin, architecture, security, migration, deployment, compatibility, updater,
CI, test, tooling or workflow changes. Capture current behavior at its owner.
Review documentation impact before committing, hosted preparation and
qualification. Keep internal Git, CI, test, build and release procedures in
maintainer references. Record `No TeX manual impact` with the reason in the
handoff or issue when usage and administration are unaffected.

## Runtime-plan policy documentation

Align architecture and verification with implemented authority. Separate hard
graph invariants and request limits from structural observations. Record exact
route coverage, measurement conditions, evidence provenance, review outcomes
and unsupported metrics. Keep dated counts and timings historical unless
trusted policy establishes a current bound.

## LaTeX Manual Typography

### TeX and Markdown source readability (advisory)

Prefer semantic prose wraps at existing spaces. Preserve meaning, paragraphs,
Markdown structure, TeX bindings, commands, arguments and literal blocks.
Keep edits focused and retain indivisible constructs. Follow
[advisory width guidance](CODE_READABILITY.md#rules-measurement-and-exceptions).
Readability never gates CI.

### All manual language editions

Update affected user or admin guidance in all four EN/CZ/DE/SV
`PHP_Gallery_Manual*.tex` sources in the same batch. Keep feature coverage,
deployment, upgrades, compatibility and operating guidance equivalent.
Edit sources only during ordinary development. No routine PDF build or commit.
Follow [edition markers, build and English typography](LATEX_BUILD.md).

After successful builds, review sources, compiler diagnostics and existing
automated checks. Do not routinely extract PDF text, render pages, capture
screenshots or contact sheets, or visually inspect PDFs. Inspect only affected
pages on explicit request or for a concrete build/layout defect. No routine
human PDF approval gate.

Keep the manual permanent product documentation. Move directly from the
purpose and reading guide to usage. Keep per-version news and patch notes out
of the opening.
Put release history in PATCH_NOTES.md or a deliberate manual appendix if needed.

## Patch Notes Guidelines

Change PATCH_NOTES.md only on explicit request or during release preparation.
Follow PATCH_NOTES_TEMPLATE.md and the existing style. Preserve historical
entries unless explicitly asked to edit them.

## Release Preparation Artifact Policy

Create deployment folders, release ZIPs, clean packaging staging trees, checksum
files or handoff bundles in `deploy/` only on explicit request for a particular
package or archive. Keep central audit and qualification evidence in existing
ignored `cache/` locations.

Follow the [Windows installer contract](../RELEASE.md#windows-installer-change-detection).
Require release metadata, all four manual editions/PDFs, manifest freshness
and the authoritative release audit.

## Release Manifest Handoff Requirement

Refresh `app/core-manifest.json` after any updater-managed file change and before
creating a production archive, affected-files ZIP, release commit or handoff.
After the source commit, hosted preparation runs
`php scripts/prepare_candidate.php` then read-only `--check`, generating the
manifest last after runtime and inventory preparation. The production builder
refuses stale integrity data before staging, verifies actual bytes for every
selected file before publication, and never repairs generated state. Include
the refreshed manifest in any affected-files ZIP containing a managed file
with a covered hash. A stale manifest makes even a valid GitHub release
uninstallable.
