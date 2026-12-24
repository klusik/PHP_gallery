# Disposable gallery workflow tests

The Priority 2 baseline exercises a real migrated database and the actual PHP
HTTP
routes in a temporary application copy. It never loads the checkout's
config.php,
copies its gallery/data/cache directories, or connects to its configured
database.
All sample photographs and credentials are generated for the run.

The [visual-preview contract](LIVE_VISUAL_CSS_EDITOR.md#existing-owners-and-boundaries)
owns request audience, 409 refusal, routes and asset policy. The #127 real HTTP
fixture verifies canonical same-origin fallback from an inaccessible gallery to
the nearest accessible ancestor or Home. Match `url_path`, not folder name.
Test clean/front-controller routes, exact preview and audience markers and
notice, private no-store, ordinary visitor password behavior, locked card
without sensitive markup, private-child omission, refused unrelated/query or
cross-origin URLs, protected original/thumbnail denial and no persistent
writes. Check installed and saved `@import` refusal, including HEAD.

Live Admin Chromium switches audience on a protected signed-in gallery, checks
the canonical destination, markers and localized notice, preserves draft and
Admin URL, emits no mutation, and restores Back. Separate controlled redirect
coverage verifies pending File, history, notice cleanup and semantic controls.
These fixtures do not establish device acceptance.

The live browser journey checks standalone Admin appearance in Settings
and Create Gallery, plus the gallery, photo and tag drawers in public pages. It saves public colors and type, uploads installed CSS,
saves final overrides and compares resolved styles across the Admin shell,
navigation, surfaces, fields and actions. It checks inherited token isolation
and direct Custom CSS effects in the shared public document. It checks the public document and
the sandboxed visual editor, the real Settings AJAX form replacement, a new
Admin login and recovery through Theme. The appearance changes use the same
disposable installation and mutation endpoints as the rest of the workflow.

## Entry points

The central audit remains the test orchestrator. The full and release profiles,
and the explicit `php-regression` suite, discover
tests/gallery_workflow_safety_test.php,
tests/gallery_workflow_integration_test.php,
tests/gallery_workflow_browser_test.php and
tests/public_widget_persistence_browser_test.php through PHP regression
discovery.
Both browser tests use the shared owned HTTP/database fixture and run serially
against its live Chromium and widget state; the persistence test owns and
removes
its unique widget row and verifies the table digest returns to baseline.
The quick profile uses its curated PHP subset and does not run these disposable
database workflow fixtures. The historical `--quick` convenience flag on either
workflow launcher delegates straight to the central quick profile without
creating a database, application copy or daemon; use `--audit` or `--release`
for workflow qualification.
The distinct `--audit-quick` mode provisions the same owned database/application
fixture around one central quick audit and requires all nine actual route
lifecycle measurements. It retains the quick profile's curated PHP subset and
does not claim full HTTP/concurrency/browser workflow qualification.
The browser PHP entry point launches tests/gallery_workflow_browser.mjs using
the
same standalone headless Chromium approach as the existing map fixture. It needs
no browser tool runtime, npm install, Playwright, Selenium, or Composer
dependency.
The disposable PHP router forwards application requests to the copied
`public/index.php` and normalizes `SCRIPT_NAME` to that front controller while
preserving `REQUEST_URI`. This keeps the app's mount-path derivation based on
the
front-controller script, as it is for a rewritten Apache request, rather than on
the clean asset URL that selected the fixture router.

Ordinary audits without a disposable fixture run the safety test and explicitly
SKIP the HTTP and browser integration tests. A skip is not full-stack evidence.
GALLERY_WORKFLOW_REQUIRED=1 makes missing integration prerequisites BLOCKED with
a
nonzero exit code. Explicit GALLERY_WORKFLOW_BROWSER=disabled records only
browser
coverage as SKIP, including when workflows are required. Integration PHP tests
have a 180-second child limit. The full Gallery browser test has a 300-second
child limit for its 240-second result window plus browser startup, shutdown and
fixture cleanup; the separate public-widget browser test has a 225-second limit
for its 165-second result window and the same lifecycle overhead.

Prerequisites: PHP 8.1+ with pdo_mysql, curl, gd, zip, dom and mbstring;
Node.js;
an installed Chrome/Chromium/Edge; and either MySQL 8 locally or a disposable
MySQL/MariaDB service. Browser execution preserves Chromium's sandbox. Running
Chromium as root without a working sandbox is unsupported.

On Codex Cloud, launch the existing browser runner as the workspace user in
an execution context that allows Chromium to create its own user namespace.
If the restricted shell reports `/proc/self/uid_map: Read-only file system`,
verify with `unshare -Ur true` in the approved execution context, then run
`node tests/component_library_browser_test.mjs /usr/bin/chromium` there.
A successful fixture reports its verified loopback DevTools endpoint and
`PASS production component library`. Keep the stock browser arguments and
its browser sandbox. Run the disposable full-stack fixture in the same
execution context with `GALLERY_WORKFLOW_BROWSER=/usr/bin/chromium`.

## Local disposable MySQL

The authored-content language fixture selects `sample-1.jpg` and `sample-2.jpg`
by filename and sets their photo order explicitly. Filesystem scan order and
auto-increment IDs must not choose which photo exercises untranslated source
fallback or the translated social-preview caption outside the selected page.

Set GALLERY_WORKFLOW_ENABLE to the exact value disposable-only,
GALLERY_WORKFLOW_MYSQL_BIN to an existing MySQL 8 mysqld executable, and
GALLERY_WORKFLOW_BROWSER to an installed Chromium executable. An optional
GALLERY_WORKFLOW_NODE overrides the Node executable.

~~~powershell
$env:GALLERY_WORKFLOW_ENABLE = 'disposable-only'
$env:GALLERY_WORKFLOW_MYSQL_BIN = 'D:\laragonwebserver\bin\mysql\mysql-8.4.3-winx64\bin\mysqld.exe'
$env:GALLERY_WORKFLOW_BROWSER = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
php scripts/gallery_workflow_mysql.php --development
~~~

The paths above are workstation examples. Agents may reuse the verified paths
in ignored .agent-local/gallery-workflow-tools.json. No credentials belong
there.
The launcher uses --no-defaults for initialization and serving, a fresh random
system temporary directory, a random loopback port, and disables MySQL X and
binary logging. It verifies the connected server's data directory before
changing
credentials or issuing SHUTDOWN. It generates a dedicated account whose grants
cover only the escaped gallery_workflow_ database-name prefix.

Use `--development` for the HTTP/browser fixture group during implementation.
When the affected PHP cases need the disposable database, use
`--audit-php-regression` to run the existing central PHP regression suite.
Choose `--audit` when the work needs a full local run on one fixture.

~~~text
php scripts/gallery_workflow_mysql.php --audit
~~~

That mode delegates once to `php scripts/audit.php --profile=full` and supplies
the seeded fixture to both the workflow tests and
`viewer_phase07_mysql_concurrency_test.php`. The central audit reports under
`cache/test-audit`. Protected qualification uses the hosted candidate and its
required database owners. [Agent verification](../TESTING.md#agent-execution-rule).

When the local planner requires the complete profile, pass `--audit-local-integration` to
either fixture launcher. It supplies the same disposable application to the
`local-integration` audit. Provide Chromium, the native WinApp Qt dependencies,
and the Apache executable, module directory and PHP module through
`PHP_GALLERY_APACHE`, `PHP_GALLERY_APACHE_MODULE_DIR` and
`PHP_GALLERY_APACHE_PHP_MODULE`.

Use a clean source checkout and a writable temporary directory on a filesystem
that reports ordinary positive inode numbers. A PHP CLI memory limit of
512 MiB leaves room for source tokenization during the full regression.
The [Linux WinApp preflight](../TESTING.md#agent-execution-rule) checks the
qualified Python, Qt dependencies and Xvfb setup before the suite starts.

Use `--preflight-local-integration` to validate an already disposable
database and the local execution capabilities without starting the regression
inventory. The same fixture launchers perform the full audit with
`--audit-local-integration`. Each launcher prints the run-specific
`progress.json` path. Its sibling `fixture-outcome.json` records the fixture
exit, including cleanup and post-audit checks. Use the central status command
to read both outcomes.

For release preparation, finish the version, documentation, manual, and manifest
steps in `RELEASE.md` and initialize the qualification fingerprint first. Then
use the same prerequisite environment with:

~~~text
php scripts/gallery_workflow_mysql.php --release
~~~

This provisions the owned fixture around exactly one
`php scripts/audit.php --profile=release` invocation; it does not run `full`
beforehand. Both central modes require the same database/HTTP and concurrency
PASS
records, plus browser PASS when not explicitly disabled, and preserve the
central
reports. An independently provisioned disposable
service can likewise use `scripts/gallery_workflow_run.php --release`.

The local daemon launcher uses MySQL 8 initialization flags. A MariaDB
executable
is not interchangeable with it; MariaDB coverage uses the CI service below.

## Already disposable database services and CI

scripts/gallery_workflow_run.php --audit can use an independently provisioned
disposable service when these explicit environment variables are supplied:

| Variable | Required value |
| --- | --- |
| GALLERY_WORKFLOW_ENABLE | disposable-only |
| GALLERY_WORKFLOW_DB_HOST | literal 127.0.0.1 |
| GALLERY_WORKFLOW_DB_PORT | dedicated port 1024–65535, excluding 3306 |
| GALLERY_WORKFLOW_DB_USER | gallery_workflow_runner |
| GALLERY_WORKFLOW_DB_PASSWORD | dedicated password of at least 16 characters |
| GALLERY_WORKFLOW_BROWSER | existing Chromium executable, or explicit disabled for browser-only opt-out |

There is no accepted input database name or arbitrary DSN. The runner chooses
gallery_workflow_ followed by 24 random hex characters, uses CREATE DATABASE
without IF NOT EXISTS, and drops only a database it successfully created.
The account needs only schema-local `SELECT`, `INSERT`, `UPDATE`, `DELETE`,
`CREATE`, `ALTER`, `DROP`, `INDEX`, and `REFERENCES` permissions for that
prefix.
The engine contract also needs schema-local `CREATE TEMPORARY TABLES` for its
connection-owned JSON table; this is a test prerequisite, not a production
grant.
It does not need `TRIGGER`, `SUPER`, an `ALL PRIVILEGES` grant, or authority
over
server-global settings. Never repurpose an administrator or production account.

The [central gallery workflow](../.github/workflows/gallery-workflows.yml)
uses independent MySQL 8.4, MariaDB 10.11 and MariaDB 11.4 containers on
dedicated port 13316 with no host data volumes. Its explicit reusable
`audit_profile=release` adds an isolated central release-profile owner; that
input does not replace the ordinary matrix. For current protected release
admission, preparation, notes, PDFs and inventory, follow
[release preparation](../RELEASE.md#prepare-the-release). Current assembly
starts from protected qualified source and does not repeat source
qualification. The earlier coupled release/matrix process remains
[historical evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/GALLERY_WORKFLOWS.md#already-disposable-database-services-and-ci).
During development, keep all four manual sources aligned and build tracked
PDFs together when the release preparation contract calls for it.

The CI bootstrap `scripts/gallery_workflow_ci.php` requires GitHub Actions,
verifies the disposable service hostname, creates a restricted runner with a
random password and removes root credentials from child environments. Keep
the service bootstrap password out of installation configuration. Current
[runtime coverage](RUNTIME_SUPPORT.md#ci-coverage-and-evidence) distinguishes
the unique real-site MySQL Chromium journeys from required `browser-map`.
Browser-only opt-out does not waive DB, HTTP, engine, image-move crash or
row-lock workflow PASS. Absent/skipped/unregistered coverage cannot qualify.
Keep local browser discovery and overrides. Upload compact audit reports under
the existing workflow's artifact policy.

After verifying the disposable service identity, the CI bootstrap creates the
runner with exactly that schema-local grant. It neither reads nor changes binary
logging policy or any other server-global setting. The revision migration is
ordinary portable table DDL: interrupted installation may leave the revision
column present without its migration ledger row, and replay must accept that
duplicate column without requiring any additional database authority.

The actual MySQL concurrency fixture verifies that the application advances a
gallery revision explicitly before side effects, rejects stale editor forms, and
keeps every registered filesystem writer behind the shared busy-lock wrapper.
Database-trigger interception and ad hoc SQL issued outside those application
boundaries are not part of the product contract. Local source-policy tests or
private MySQL runs do not establish that either CI container image has executed
successfully.

`tests/gallery_workflow_ci_trigger_policy_test.php` exercises the actual
bootstrap statements with inert PDO/environment adapters. The historical
filename
now guards removal of trigger-era authority: it covers ownership refusal before
account changes, the exact schema-local grant, absence of server-global SQL, and
root credential removal. It opens no database connection and does not invoke CI
or the central audit.

## Assertions and present limits

The HTTP journey performs real administrator login; rejects anonymous and
invalid
CSRF create/upload/edit/delete/restore attempts; creates a nested gallery;
uploads
a generated JPEG with multipart transport; edits metadata and visibility; moves
a
subtree to Trash and restores it; and rejects mutation after logout. It verifies
database rows, sidecars, parent relationships, original hashes, media responses,
and absence of extra rows/files after retry.

Prepared ZIP upload retry discards the first successful HTTP result and resends
the same session/batch. The test requires identical durable image identity and
file counts. This models lost-response retry; it does not inject a TCP
disconnect
during response streaming. Repeated restore must not duplicate the subtree.

The CMS intentionally allows direct URLs for unpublished galleries, while hiding
them from ordinary listings. Private visibility and password protection are the
media authorization denial cases. The test preserves that distinction.

The full-stack Chromium journey covers dynamically opened creation, two
immediate
button clicks with a delayed response, consecutive edits after real editor
replacement, multipart upload with a generated browser File, private/public
visibility changes and anonymous media checks, recoverable card deletion,
restore
inside a dynamically opened Trash fragment, and submission after logout while an
editor remains open. It checks unchanged document/URL, an open panel, replaced
fragments, SQL/sidecar state, Trash ledger state, and the restored original's
hash.
One real PHP editor response is held while a later save and refresh complete;
releasing that old response must leave the newer editor intact.

The browser selects the product's standard multipart option. The default
browser-prepared worker/thumbnail pipeline, real elapsed-time session expiry
(logout is used to invalidate the session deterministically), and physical
transport disconnects remain unimplemented test scenarios. Reordered mutation
POST responses themselves are not covered by the editor-GET reordering case.

Server-side create-gallery and classic multipart-upload requests do not have a
general idempotency key. Replaying those POSTs can create suffixed duplicates.
This baseline checks browser button suppression for create and server batch
identity for prepared upload; it does not claim arbitrary POST replay safety.
Trusted physical pointer/keyboard delivery, assistive technology, mobile browser
coverage, and deliberately injected production-code mutations are not part of
this standalone fixture.

## Cleanup and failures

Fixture ownership uses a random token and a marker in a direct child of the
system
temporary directory. Broad paths, wrong markers, arbitrary database names,
remote
hosts, and default ports are refused. Cleanup does not follow symbolic links.
The application server is stopped before its database and files are removed;
the local daemon is shut down only after its data-directory identity is
verified.

Errors report bounded assertion stages. HTTP bodies, database exceptions,
cookies, CSRF values and credentials are not copied to console or CI artifacts.
Transient diagnostic logs are private fixture files removed on normal cleanup.
A killed parent process or machine crash can leave a temporary directory or
child
process; cleanup failures are nonzero and require checking exact ownership
before
manual removal. No broad process-name kill or recursive deletion of a shared
temporary/workspace root is appropriate.

## Disposable Trash and gallery migration acceptance

- **Recoverable Trash.** On a disposable migrated installation, delete nested
  galleries with originals, thumbnails, branding/sidecars, translations and
  tags from each supported Admin delete surface. Verify immediate public
  removal, durable Trash entry and exact hierarchy/metadata restoration. An
  occupied original path refuses without overwriting live content. Exercise
  permanent removal and Empty Trash across more than one batch with the
  Maintenance panel and URL retained. OFF changes future gallery deletes only.
  After a paused purge period, re-enable to verify a fresh retention window,
  scheduled reconciliation and purge. Missing or unknown Trash schema refuses
  recoverable deletion before DB/filesystem mutation. Individual photo
  deletion stays permanently destructive and outside this flow.
- **Recursive migration.** Use two same-version disposable installations with
  gallery-scoped keys. Push and pull with descendants included/excluded. Target
  creates a child under the selected receiving gallery without moving or
  overwriting it. Check originals, existing thumbnail formats, hierarchy,
  branding, translations and flight-map data. Interrupt a package and confirm
  resumed status skips already installed asset keys; completion needs all
  packages. Reject version mismatch, wrong-gallery key, invalid membership,
  checksum mismatch, path-like ZIP names, unknown schema and over-limit
  packages before unauthorized target writes. Revoke test keys afterward.

## Gallery integrity and ordering acceptance

The disposable workflow owns displaced-folder refusal and original-ID/hash
preservation, duplicate-title creation/replay, suffix selection past occupied
disk/catalog slots, descendant paths and photos, stable sibling URLs and numbered
sidecar import. Use independent authenticated sessions for edit revisions and
postcondition verification, and exact irreversible-state checks for image-move
interruption/recovery. The names-only report never proposes repairing a valid
numeric suffix. Retain central profile coverage for replay-safe operation keys,
raster decode admission, bounded destination search and partial DDL replay.
Browser seams do not replace owned real browser interactions or platform and
assistive-technology acceptance.

The Display registration-order opt-in sorts newest registered first, with
stable ID ties and direct-gallery scope. Check classic/prepared upload and WebDAV
scan, autosave, one-time reordering, private photos and retained narrow drawer.
`admin_gallery_images_deferred_test.php` covers same-time ID ties, gallery scope
and transaction rollback; the Display fixture verifies the opt-in rendering.
