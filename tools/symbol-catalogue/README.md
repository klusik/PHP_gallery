# PHP symbol catalogue

This developer tool reads repository-authored PHP declared in the Git index. Stage newly authored PHP before indexing it. It reads current worktree bytes and records whether Git reports local changes. Keep local configuration, dependencies and data outside the tracked source inventory. The catalogue and HTML live under the existing Git-ignored `cache/` directory, which the production inventory excludes.

## Set up and query

Use PHP 8.1+ with tokenizer and Git. Generation needs `nikic/PHP-Parser` v5.6.2 in the local cache. Download the [v5.6.2 source archive](https://github.com/nikic/PHP-Parser/archive/refs/tags/v5.6.2.tar.gz), verify SHA-256 `8a3aac686d9b1bcf2fb3ff0c495aad8f38862bd92136c90c86744207e62652aa`, and extract the top-level `PHP-Parser-5.6.2` directory under `cache/symbol-catalogue/`. The parser has no production or Composer installation requirement.

```sh
catalogue() { php -d memory_limit=2G tools/symbol-catalogue/cli.php "$@"; }
catalogue status
catalogue generate
catalogue search download --kind=function --limit=8
catalogue symbol 'Gallery\Controllers\cms_download_gallery_file'
catalogue callees 'Gallery\Controllers\cms_download_gallery_file' --depth=2 --limit=12
catalogue callers 'Gallery\Controllers\cms_stream_progressive_download_source' --context=production
catalogue paths 'Gallery\Controllers\cms_stream_progressive_download_source' --context=production --json
catalogue impact-file app/controllers/downloads.php --depth=2 --limit=10
catalogue unresolved app/controllers/ --context=production
catalogue roots download_gallery
catalogue review --source-context=production --path=app/ --kind=function --limit=10
catalogue review --source-context=production --path=app/ --kind=function --incoming=none
catalogue review --source-context=production --path=app/ --kind=function --runtime-context=test-only
catalogue review --source-context=production --path=app/ --kind=function --group-by=file --json
catalogue components disconnected --source-context=production --kind=function --limit=5 --member-limit=3
catalogue components cycles --orphans-only --limit=5 --member-limit=3
catalogue html
```

Open `cache/symbol-catalogue/explorer.html` in a browser. Use `open cache/symbol-catalogue/explorer.html` on macOS, `start "" cache\symbol-catalogue\explorer.html` in Windows Command Prompt, or `xdg-open cache/symbol-catalogue/explorer.html` on Linux. Select **Potential orphans** for production-authored application functions with no resolved production path. The five overlapping presets count matching symbols or groups, and the summary shows the denominator. Open a group for paged members or select a symbol for graph and location evidence. Use **Advanced filters** to extend review to lifecycle code or other declaration kinds. **All symbols** restores general browsing. The HTML embeds repository source metadata and PHPDoc. Keep it local.

`--help` lists commands, exit codes and options. Callers and callees default to distance 1. Paths and impact default to depth 8. Result limits default to 20. A short-name collision returns occurrence IDs for a second, exact lookup. `--json` returns the same results as a machine-readable object. An absent, stale or invalid index requires explicit generation. A parse failure reports the affected files and keeps the previous snapshot, which remains stale until its original inputs are restored or a complete rebuild succeeds.

For review, search and components, `--source-context` filters declaration provenance and `--runtime-context` filters known root paths. `test-only` matches exactly the test runtime context. `--reference-context` matches incoming resolved executable references in these list views and filters traversed edges in reference/impact queries. Legacy `--context` keeps its combined context behavior for lists, edge context for traversals, and root context for paths. `--incoming=none|known` tests all resolved executable references before filtering the result list. Filters precede truncation. `--group-by=directory|file` counts all matches before limiting groups. Component rows report the original size, the filtered size, and member truncation separately from result truncation. Use `--orphans-only` to exclude production-reached cycles.

Use the 2 GiB limit for all invocations as a tested operating reserve. With PHP 8.4.28 on Debian Codex Cloud (16 GiB cgroup limit), one pilot generation of a 103,033,849-byte index took 11.14 s and peaked at 485,852 KiB RSS. Representative queries took 0.84–2.14 s and peaked at 574,708–574,976 KiB RSS. PHP 8.5.12 on macOS exhausted a 256 MiB PHP limit. These measurements do not establish a minimum requirement. Status still decodes the canonical snapshot and checks its schema, completeness and captured inputs. A separate metadata sidecar would require an integrity and atomic consistency contract with the snapshot, so the index remains a single file.

## Analysis contract

The runtime-module compiler's canonical handler reader supplies HTTP roots from `app/bootstrap/dispatch.php`. The runtime-dependency tokenizer serves module load closures. Its one-context-per-file model, body-bearing declaration selection and deduplicated dependency edges suit that operation. This catalogue needs lexical scope per namespace, precise default and type syntax, abstract/interface methods, separate source occurrences and structured dynamic call sites. PHP-Parser provides that AST and name resolution as a pinned developer-only dependency. The existing declaration checks still own source documentation policy. Git controls catalogue membership and the production inventory controls package membership.

The schema stores source declarations and source-spelled signatures, raw PHPDoc and documented exceptions, inferred edges, runtime contexts, and resolution evidence separately. IDs include declaration kind, qualified name, relative path and byte position. Dynamic sites preserve reasons. External means the analyzer found a static name without an admitted repository declaration. PHPDoc evidence is advisory. Calls are conditional possibilities. Parameter and lexical receiver hints are local. Virtual dispatch, mutations of inferred receivers, runtime values, reflection, complex trait adaptations and dynamic includes can affect the real target. Source-location ranges point to the working bytes that were indexed.

Roots include the authoritative HTTP dispatch table, explicit front controllers and documented compatibility/lifecycle scripts (including the cooperative renewal operator CLI), and discovered development and test entries. Reachability follows resolved executable calls, supported callback registrations and includes. A path is source-backed evidence of possible execution. Documentation and type edges inform impact queries. If roots are missing or a production-reached owner has an unresolved executable edge, every symbol outside the resolved production closure carries the uncertainty flag. The coverage evidence distinguishes known root gaps, unresolved executable references at production-reached sites, and possible external consumers. Symbol and paths results include bounded local unresolved sites. The primary label still records the strongest resolved evidence, including non-production-only paths. Unknown external consumers remain possible. Review disconnected groups and cycles as candidates and verify the source and lifecycle before changing or removing code.

A direct call to a uniquely indexed function can supply a method receiver through a native return type naming an indexed final class. Namespace and import resolution use the declaration and call site respectively. A public method declared on that class or inherited through an unambiguous class chain supplies the target. Unknown ancestors, trait-dependent lookup, open polymorphism, magic dispatch and PHPDoc-only hints retain unresolved evidence. Nullable returns (`?T` or `T|null`) support both ordinary and nullsafe calls. The edge records the factory, nullability and nullsafe syntax, and represents possible execution on the object branch. First-class callable references remain non-executable.

A direct `$this->property->method()` call in an instance method can use a native declared or constructor-promoted property type. The property is looked up by its case-sensitive name in the lexical class or its unambiguous inheritance chain. An extensible lexical class requires a private property declared in that class. A final lexical class can also use visible inherited properties. Dynamic property names, trait-dependent lookup, property hooks, inaccessible declarations and unproved types retain unresolved evidence. The target uses the same final-class and public-method checks as factory-return receivers. The `receiver_property` evidence identifies the declaring class occurrence, property name and declaration line, and records nullability and nullsafe syntax. Type references and first-class callable references do not establish executable reachability.

Direct calls can carry literal callable and inline closure arguments into parameters used only as variable invocations. Each inferred edge stays at the supplying call site and records the invoker location, so distinct callers do not share callback reachability. Single unmodified straight-line lexical assignments also contribute possible targets. Unsupported argument binding, conditional or ambiguous assignments, escaped parameters and unknown targets retain unresolved evidence. The reviewed Maintenance Center analysis and execution projections read their respective literal `analyzer` and `executor` targets from the existing registry AST. Both keep the dynamic edge for unmodeled alternatives.

The index uses stable Git path ordering and canonical JSON. The revision combines the exact commit, dirty state and fingerprint over source, shipped root inputs, tooling and the local parser implementation. The CLI hashes inputs before queries without parsing them. Generation verifies the captured inputs again before replacing the old snapshot. The standalone HTML identifies its indexed revision; use CLI `status` for current checkout freshness. The source fixture is discoverable by the regular PHP audit. Run `php tests/symbol_catalogue_test.php` with the parser installed to include the AST, CLI, determinism and snapshot checks.
