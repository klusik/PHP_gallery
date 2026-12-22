# Building the PHP Gallery manual

Follow the [manual authoring and PDF review rules](AGENTS.md#all-manual-language-editions).
Ordinary work preserves edition version/date markers. The release tooling
synchronizes markers without writing technical prose.

The GitHub-hosted release workflow compiles all four manuals together after the
final release source/metadata edits and before the final manifest and
exact-candidate audit. It uses the locked TinyTeX/TeX Live toolchain documented
in `RELEASE.md`.

The `manual-toolchain-cache.yml` workflow warms the exact existing TinyTeX key
only from reviewed `main`, on toolchain-input changes or explicit dispatch.
Release branches can restore an eligible default-branch cache; sibling release
branch caches cannot provide that shared owner. A hit is verified with the
existing locked provenance/package checks. A miss uses the unchanged frozen
install/provision path. No workspace, credentials, PDFs or qualification results
are cached. The workflow needs maintainer-controlled installation before it can
improve cross-release reuse; a feature run does not establish a warm release.

For an explicitly requested local build or diagnosis of a concrete
compiler/layout failure, the manual also supports a standard MiKTeX or TeX Live
installation with `pdflatex` and `makeindex`. Run the commands from the `docs/`
directory:

```text
pdflatex PHP_Gallery_Manual.tex
makeindex PHP_Gallery_Manual.idx
pdflatex PHP_Gallery_Manual.tex
pdflatex PHP_Gallery_Manual.tex
```

The first pass writes cross-reference and index data. `makeindex` creates the
sorted keyword index. The final two passes resolve the table of contents,
citations, index page numbers, PDF bookmarks, and internal links.

The expected deliverable is `PHP_Gallery_Manual.pdf`. LaTeX intermediate files
are excluded by the opt-in policy in `.gitignore`.

The document uses A4 paper and the `article` class. It requires common LaTeX
packages supplied by normal MiKTeX and TeX Live installations. Package
installation prompts may appear during the first compilation on a minimal MiKTeX
setup.

## English typography

In `PHP_Gallery_Manual.tex` prose, bind short function words forward with
nonbreaking `~` even across source wraps. Apply throughout headings, captions,
lists, footnotes and explanatory table text. Bind standalone one-letter words
(typically `a` and `I`), ordinary two-letter words, and appropriate common
three-letter function words (`the`, `and`, `for`, `but`, `nor`, `yet`, `are`,
`was`, `can`, `may`, `has`, `had`, `did`, `not`, `per`, `via`) case-insensitively.
Chain naturally, as in `on~the~menu`. Leave uppercase technical abbreviations
and operators (`UI`, `IP`, `OS`, `DB`, `ID`, `AND`, `OR`, `NOT`) untouched.
Do not alter commands, arguments, URLs, paths, setting names, labels,
references, citation/index keys, math, literal strings, listings or verbatim.

## Release-documentation workflow

`RELEASE.md` is authoritative for the complete release sequence. This section
documents only the manual-specific portion and must not be interpreted as a
second release checklist. `scripts/prepare_release.php <version>` updates
`\version` and `\manualdate` mechanically; maintainers still review all four
manual sources before the final release batch build.

For a release, start from a clean release branch and compare the working tree
with the exact previous release tag before editing the manual. Review every
intervening commit and changed path, especially migrations, browser
entrypoints/cache keys, translations, generated files, and packaging policy.
Update the runtime version in `app/bootstrap.php`, the release entry and
`v_<version>` tag in `release-metadata.json`, and the newest `PATCH_NOTES.md`
entry before changing the edition metadata above. Review the release-specific
sections of `README.md`, `ARCHITECTURE.md`, `DATABASE.md`, `TESTING.md`,
`CODEMAP.md`, and `docs/ADMIN_SETTINGS_INVENTORY.md` for stale behavior
descriptions.

Check compiler success and final reference/index/layout warnings. Review
references, index entries, screenshots, command examples and implementation
descriptions in the source against the project. Enforce the
[manual opening and visual review policy](AGENTS.md#all-manual-language-editions).
Intermediates (`.aux`, `.idx`, `.ilg`, `.log`) remain ignored.
`docs/PHP_Gallery_Manual.pdf` is the tracked English release artifact.

The manual build does not refresh application integrity data. Hosted candidate
preparation regenerates and checks the manifest after ordinary source edits;
final GitHub-hosted release preparation rebuilds all four PDFs and then
regenerates the final manifest before exact-SHA qualification. Local
`generate_manifest.php` and `--check` are reserved for explicitly requested
offline recovery/diagnosis. A clean generated-state check is required before a
deployment ZIP or release publication, but a local PASS is not a replacement for
hosted qualification. Inspect the final archive listing and confirm the manual
PDF, migrations, patch notes, release metadata, and manifest are present. The
`CMS_VERSION`, patch-note heading, release-metadata key/tag, PDF edition,
archive/release name, and annotated Git tag must all agree before publishing.
After publication, smoke-test an updater upgrade from the previous stable tag
and verify migrations, Admin login, public rendering, and the integrity page.

## Translated editions

Czech, German and Swedish editions use `PHP_Gallery_Manual_CZ`,
`PHP_Gallery_Manual_DE` and `PHP_Gallery_Manual_SV` as their source/PDF
basenames.
Run the same four-pass sequence for each basename, including `makeindex` on its
own `.idx` file. Release tooling owns each edition's `\version` and localized `\manualdate`.
`scripts/prepare_release.php` mechanically updates English only. Hosted release
preparation aligns all four; maintainers still review translated markers and
manual content. The title, footer, introduction and references reuse these
commands.
