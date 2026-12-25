# PHP symbol catalogue

This developer tool reads repository-authored PHP declared in the Git index. Stage newly authored PHP before indexing it. It reads current worktree bytes and records whether Git reports local changes. Keep local configuration, dependencies and data outside the tracked source inventory. The catalogue and HTML live under the existing Git-ignored `cache/` directory, which the production inventory excludes.

## Set up and query

Use PHP 8.1+ with tokenizer and Git. Generation needs `nikic/PHP-Parser` v5.6.2 in the local cache. Download the [v5.6.2 source archive](https://github.com/nikic/PHP-Parser/archive/refs/tags/v5.6.2.tar.gz), verify SHA-256 `8a3aac686d9b1bcf2fb3ff0c495aad8f38862bd92136c90c86744207e62652aa`, and extract the top-level `PHP-Parser-5.6.2` directory under `cache/symbol-catalogue/`. The parser has no production or Composer installation requirement.

```sh
php tools/symbol-catalogue/cli.php status
php tools/symbol-catalogue/cli.php generate
php tools/symbol-catalogue/cli.php search download --kind=function --limit=8
php tools/symbol-catalogue/cli.php symbol 'Gallery\Controllers\cms_download_gallery_file'
php tools/symbol-catalogue/cli.php callees 'Gallery\Controllers\cms_download_gallery_file' --depth=2 --limit=12
php tools/symbol-catalogue/cli.php callers 'Gallery\Controllers\cms_stream_progressive_download_source' --context=production
php tools/symbol-catalogue/cli.php paths 'Gallery\Controllers\cms_stream_progressive_download_source' --context=production --json
php tools/symbol-catalogue/cli.php impact-file app/controllers/downloads.php --depth=2 --limit=10
php tools/symbol-catalogue/cli.php unresolved app/controllers/ --context=production
php tools/symbol-catalogue/cli.php roots download_gallery
php tools/symbol-catalogue/cli.php review --kind=function --limit=10
php tools/symbol-catalogue/cli.php components disconnected --limit=5
php tools/symbol-catalogue/cli.php components cycles --limit=5
php tools/symbol-catalogue/cli.php html
```

Open `cache/symbol-catalogue/explorer.html` in a browser. Use `open cache/symbol-catalogue/explorer.html` on macOS, `start "" cache\symbol-catalogue\explorer.html` in Windows Command Prompt, or `xdg-open cache/symbol-catalogue/explorer.html` on Linux. The HTML embeds repository source metadata and PHPDoc. Keep it local.

`--help` lists commands, exit codes and options. Callers and callees default to distance 1. Paths and impact default to depth 8. Result limits default to 20. A short-name collision returns occurrence IDs for a second, exact lookup. `--json` returns the same results as a machine-readable object. An absent, stale or invalid index requires explicit generation. A parse failure reports the affected files and keeps the previous snapshot, which remains stale until its original inputs are restored or a complete rebuild succeeds.

## Analysis contract

The runtime-module compiler's canonical handler reader supplies HTTP roots from `app/bootstrap/dispatch.php`. The runtime-dependency tokenizer serves module load closures. Its one-context-per-file model, body-bearing declaration selection and deduplicated dependency edges suit that operation. This catalogue needs lexical scope per namespace, precise default and type syntax, abstract/interface methods, separate source occurrences and structured dynamic call sites. PHP-Parser provides that AST and name resolution as a pinned developer-only dependency. The existing declaration checks still own source documentation policy. Git controls catalogue membership and the production inventory controls package membership.

The schema stores source declarations and source-spelled signatures, raw PHPDoc and documented exceptions, inferred edges, runtime contexts, and resolution evidence separately. IDs include declaration kind, qualified name, relative path and byte position. Dynamic sites preserve reasons. External means the analyzer found a static name without an admitted repository declaration. PHPDoc evidence is advisory. Calls are conditional possibilities. Parameter and lexical receiver hints are local. Virtual dispatch, mutations of inferred receivers, runtime values, reflection, complex trait adaptations and dynamic includes can affect the real target. Source-location ranges point to the working bytes that were indexed.

Roots include the authoritative HTTP dispatch table, explicit front controllers and compatibility/lifecycle scripts, and discovered development and test entries. Reachability follows resolved executable calls, supported callback registrations and includes. A path is source-backed evidence of possible execution. Documentation and type edges inform impact queries. If roots are missing or a production-reached owner has an unresolved executable edge, every symbol outside the resolved production closure carries the uncertainty flag. The primary label still records the strongest resolved evidence, including non-production-only paths. Unknown external consumers remain possible. Review disconnected groups and cycles as candidates and verify the source and lifecycle before changing or removing code.

The index uses stable Git path ordering and canonical JSON. The revision combines the exact commit, dirty state and fingerprint over source, shipped root inputs, tooling and the local parser implementation. The CLI hashes inputs before queries without parsing them. Generation verifies the captured inputs again before replacing the old snapshot. The standalone HTML identifies its indexed revision; use CLI `status` for current checkout freshness. The source fixture is discoverable by the regular PHP audit. Run `php tests/symbol_catalogue_test.php` with the parser installed to include the AST, CLI, determinism and snapshot checks.
