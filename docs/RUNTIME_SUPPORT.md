<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: docs/RUNTIME_SUPPORT.md
Module Type: Operator Guide
Purpose: Record reviewed PHP lifecycle policy and bounded disposable session evidence.
Responsibilities:
  - Distinguish compatibility, recommended deployments and measured test limitations.
Author: Rudolf Klusal
-->

# PHP runtime support

PHP 8.1 remains the minimum syntax/runtime compatibility target. This does not
mean PHP 8.1 receives upstream security fixes. Existing installations are not
locked out, upgraded, or reconfigured by the support policy.

Active GitHub CI uses PHP 8.1 for the compatibility floor and PHP 8.5 for the
newest representative. [Decision #223](https://github.com/klusik/PHP_gallery/issues/223#issuecomment-6194682975).
All three database engines retain their coverage on PHP 8.5. Intermediate
branches are not separate CI matrix entries. Historical reports and qualified
release records retain the runtime actually used; a CI representative does not
redefine the operator deployment policy below.

Use the latest patch release of a maintained PHP branch for deployment. The
reviewed deployment minimum is PHP 8.3; prefer PHP 8.5 for a new deployment
after
checking the application and image extensions in staging. PHP 8.4 is also a
maintained deployment target. PHP 8.2 has limited remaining upstream support and
is below the project's recommended deployment minimum.

## Reviewed upstream schedule

Verified against the official
[PHP supported versions table](https://www.php.net/supported-versions.php)
and [unsupported branches table](https://www.php.net/eol.php) on **2026-09-20**.
End dates are inclusive UTC calendar dates.

| PHP branch | Active support through | Security support through | Deployment guidance at review |
| --- | --- | --- | --- |
| 8.1 | Already ended | 2025-12-31 | Compatibility only; plan a maintained runtime upgrade |
| 8.2 | 2024-12-31 | 2026-12-31 | Below recommended deployment minimum |
| 8.3 | 2025-12-31 | 2027-12-31 | Maintained deployment minimum |
| 8.4 | 2026-12-31 | 2028-12-31 | Maintained deployment target |
| 8.5 | 2027-12-31 | 2029-12-31 | Preferred deployment target |

Review these dates when PHP announces lifecycle changes or a new branch, and
before the deployment minimum reaches its security-support deadline. Vendor
backports and exact patch-level vulnerability status are outside this branch
schedule; ask the hosting provider for those separately. A passing CI job does
not establish the patch level or extensions of a production web worker.

## Setup and runtime diagnostics

Check both the CLI used for maintenance and the web SAPI used by the site. They
can run different versions or load different extensions. Preserve the current
configuration, database, galleries and protected runtime storage while testing a
host upgrade. Exercise login, authenticated media, classic/browser upload,
thumbnail generation and any enabled image conversion in a disposable staging
installation before switching the host runtime.

The baseline remains PHP with PDO MySQL and the existing feature dependencies.
The CI workflow explicitly provisions `pdo_mysql`, `pdo_sqlite` (tests only),
`curl`, `gd`, `zip`, `dom` and `mbstring`; Unicode jobs also provision `intl`.
Imagick/HEIC/DNG capabilities still belong to Runtime Diagnostics' existing
image
checks. Their availability is not implied by the PHP version.

`app/policy_constants.php` owns all six immutable
`Gallery\Core\RUNTIME_SUPPORT_*`
definitions, including the reviewed inclusive UTC schedule. The runtime service
explicitly loads this dependency-free owner and imports only these definitions;
there is no bootstrap, configuration or database dependency and no service-local
constant alias. `app/services/runtime_support.php` remains the offline policy
evaluation and localized presentation-data owner.
`runtime_support_status()` returns the bounded advisory policy.
`runtime_support_health_status()` wraps that same policy with centrally
localized
plain-text labels and seven copy-report lines for the existing Admin dashboard
and Runtime Diagnostics. It has no SQL, network lookup, feature
flag, persistence, raw `phpinfo()` output, paths or request/cookie inputs. Its
`compatible` field describes the minimum version condition; it is not a test-run
attestation. Its `deployment_recommended` field also requires a reviewed branch
whose upstream support has not expired.

The lifecycle states are `active`, `security_only`, `end_of_life`, and
`unknown`.
Unlisted branches and evaluation before the review date are `unknown`; future
versions never acquire a green recommendation by numerical comparison alone.
Unknown, obsolete and below-policy branches set `action_required`. The model
includes only the branch, fixed policy values, reviewed dates, one official
reference URL, booleans, and at most two bounded suggested-check identifiers.
An expired minimum produces an advisory; it never changes application access.

## CI coverage and evidence

[Central gallery workflow](../.github/workflows/gallery-workflows.yml) owns exact
runtime jobs. Its current real-database owner uses PHP 8.5 with MySQL 8.4,
MariaDB 10.11 and MariaDB 11.4. Only the MySQL job adds the actual application
Chromium journeys. A separate required PHP 8.5/Node 22 Chromium job runs
`php scripts/audit.php --suite=browser-map` with
`PHP_GALLERY_BROWSER_REQUIRED=1`. Record the resolved browser version.
Missing/unstartable Chromium, skipped fixtures or zero browser cases fail.

Source-only runtime compatibility uses Unicode/intl on PHP 8.1 and ASCII with
intl disabled on PHP 8.5. Follow [Database support](DATABASE_SUPPORT.md) for
database-family scope, vendor lifecycle and historical representative evidence.
Do not infer qualification for untested combinations or separately maintained
vendor series. The real-database jobs require disposable workflows and no
skips. `GALLERY_SESSION_REQUIRED=1` makes the lightweight session test
mandatory; actual-route contention separately needs the disposable database.

The required database semantic fixture covers migration-created InnoDB/`utf8mb4`
schema, vote `CHECK` behavior, JSON validation/extraction, and advisory
`GET_LOCK()` behavior on both database families. The real-database workflow's
concurrency scenarios exercise transactional row locking separately. The
workflow
provisioner grants only the disposable test account the temporary-table
privilege
needed by the fixture. This is test setup; normal Gallery installation
credentials
do not receive an additional privilege requirement.

`runtime_normalization_environment_test.php` asserts that the actual installed
capabilities match `GALLERY_RUNTIME_NORMALIZATION=unicode|ascii`; a mislabeled
environment fails. It executes ASCII, fullwidth, combining-accent and ligature
cases through the actual normalization service. Unsuppressed PHP warnings and
deprecations in this smoke test become exceptions and fail the test. This strict
scope is not a promise that the historical central runner rejects every warning
in every other test. Existing complete title-service contracts remain part of
the central regression suite. The fallback retains the documented conservative
ASCII semantics from [Title completion](TITLE_COMPLETION.md).

[Original runtime support evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/RUNTIME_SUPPORT.md#ci-coverage-and-evidence)
records local PHP 8.3.30 Unicode and no-extension runs, render counts, tested PHP
branch states, fallback/locale checks and unexecuted qualification. Keep
localized surface, escaping, placeholder parity and PHP fallback assertions in
`runtime_support_surfaces_test.php`. CI configuration alone cannot prove a
matrix result, browser rendering or central FULL.

## Session contention measurement

`tests/session_contention_test.php` owns a separate disposable fixture in
`tests/support/session_contention.php`,
`tests/support/session_contention_runtime.php` and
`tests/fixtures/session_contention_router.php`. It does not edit or require the
existing `gallery_workflow*` fixture and never reads the site's configuration,
connects to its database, or copies its sessions. It needs CLI PHP, cURL,
`pdo_sqlite`, `proc_open`, and loopback listeners. The central PHP regression
discovery runs the test with its registered 90-second timeout; missing
prerequisites are explicit SKIP locally and
BLOCKED when `GALLERY_SESSION_REQUIRED=1`.

Three independent PHP HTTP workers share one newly owned temporary files-session
directory. One request enters a bounded slow-work barrier. Two authenticated
suggestion requests then run concurrently: one with the holder's cookie and one
with a different cookie. Three repetitions compare holding the session against
closing only the synthetic holder's session before slow work. The minimum
overlap
window is 900 ms **after both reader-start barriers are observed**. Holder and
reader readiness are each bounded to five seconds; the holder self-releases
after fifteen seconds, leaving room for both readiness phases and observation
if its parent disappears. HTTP transport is bounded to twenty seconds and the
registered whole-test timeout remains ninety seconds. Separate workers avoid
mistaking the PHP development server's single-worker queue for a session lock.

The fixture runs the real `cms_start_session()`, `current_user()`, title
controller, title service and model SQL against per-request SQLite sample rows.
It captures the existing `session_start_begin` and `session_start_end` marks.
HTTP first-byte and total times are reported separately. `session_start_ms`
includes lock acquisition, session storage I/O and decode time; PHP does not
expose pure lock-wait time. The barrier additionally proves whether each reader
finishes before the holder is released, without imposing a production timing
SLA.

[Controlled Windows/PHP 8.3.30 measurements](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/RUNTIME_SUPPORT.md#session-contention-measurement)
retain original medians, 12 original and 12 barrier-aware comparisons, delayed
reader timing and the earlier central-audit failure whose cause was not
identified. This demonstrates controlled files-handler contention, without
qualifying real login, production uploads/DB, other handlers, logout races or
close safety for all translation/flash/mutation paths.

Assert actual `session_start_begin` readiness before timing. A retained-lock
sample delays readiness by 1,150 ms and still requires the full overlap.
Verify same-cookie blocking, independent and early-close completion, anonymous
401, expected authenticated response and persisted CSRF/preferences. Logs carry
safe static assertion descriptions and bounded labels/timing/status/handler
only. A killed parent can leave owned fixtures. Verify the exact marker and
worker before manual cleanup.

<a id="actual-application-route-follow-up"></a>

### Actual application-route contention

`tests/session_route_contention_test.php` extends the evidence to the unchanged
Admin application lifecycle. Its new support files are
`tests/support/session_contention_application.php`,
`tests/support/session_contention_application_router.php`, and
`tests/support/session_contention_database.php`. It reuses the existing workflow
allocator for a fresh app clone and migrated MySQL database. Use three
separately owned workers/listeners, independent of the allocator's listener. Sessions,
configuration changes, translations and credentials exist only in the clone.

Both readers log in through the actual password form with genuine CSRF tokens;
invalid-CSRF submissions are refused and successful login regenerates the
session ID. Suggestion requests call the real `cms_run()` sequence, including
session startup, request initialization, authentication/translation restoration,
maintenance, dispatcher, title controller/service/model and response completion.
The long-work holder remains synthetic and authenticated. Only that holder's
fixture branch closes early; no application handler is replaced or changed.

[Actual route evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/RUNTIME_SUPPORT.md#actual-application-route-follow-up)
preserves the original 18 comparisons and median table, invalid-CSRF and
remember/logout counts, child environment isolation failure and exact rerun
scope. It does not certify the central rerun. Keep the 5-second readiness and
900 ms overlap.

Compare every session key around `cms_run()`, excluding shutdown callbacks.
Normal title/picker JSON had no observed late change. Report only allowed key
names and a bounded count. On the cloned Czech picker HTML fallback, persist
`cms_translation_missing` with language/CSRF. Remember-only access establishes
a new session; logout invalidates ordinary access and revoked remember reuse.
Only the allocator's explicit child identity/database fields override inherited
environment; assert that precedence before launch even with conflicting outer
workflow tokens and paths.

The central runner discovers the test with a 180-second whole-test timeout in
`php_test_requirements`; no new orchestration path is introduced. It requires
`pdo_mysql`, `curl`, `gd`, `zip`, `dom`, `mbstring`, child processes and
loopback
listeners. Use explicit `GALLERY_WORKFLOW_ENABLE=disposable-only` with the
existing dedicated database runner, or `GALLERY_SESSION_ENABLE=disposable-only`
plus `GALLERY_SESSION_MYSQL_BIN` pointing to a MySQL daemon for a newly owned
temporary data directory. Private-daemon startup verifies its data-directory
identity before creating any credential. It never discovers a site's database.
Missing prerequisites are SKIP, or BLOCKED with `GALLERY_WORKFLOW_REQUIRED=1`
or `GALLERY_SESSION_ROUTE_REQUIRED=1`; the lightweight fixture's separate
`GALLERY_SESSION_REQUIRED` switch does not force a database test in source-only
CI.

### Session-write review and decision

**Preserve production session ownership.** The disposable slow-work fixture
uses synthetic sessions; the real route fixture uses actual password/CSRF
login. Their files-handler results cover neither live uploads/hosting nor
other handlers. Closing a suggestion after it acquires the session cannot
remove waiting behind an upload. An earlier upload close requires separate
lifecycle review:

- `app/security.php::current_user()` can call
  `admin_auth_restore_persistent_login_from_request()`, which regenerates the
  session ID and persists `user_id`. Restoration must finish before closing.
- `app/bootstrap/request.php::cms_initialize_request()` runs translation
  bootstrap
  and Viewer remember restoration before dispatch. Translation context/language
  writes and missing-translation diagnostics in `app/services/translations.php`
  must remain persistent wherever the complete route lifecycle can reach them.
  The actual picker HTML fallback above demonstrates a late diagnostic write;
  treating the whole picker route as read-only would silently discard it.
- `app/controllers/admin_uploads.php` validates session CSRF and writes
  `admin_upload_error` after classic-upload failure; its form GET consumes that
  session value. An upload close before work would lose that error path unless
  it were deliberately migrated.
- `upload_automation_with_gallery_lock()` exists for automation ingestion, but
  this review does not establish that every classic/browser upload path uses
  sufficient operation/entity locking. The session lock must not be removed on
  that assumption. The parent's durable-move and retry-safety work is
  independent.

Even when title JSON does not write late state, keep the same session owner.
HTML fallback demonstrably writes diagnostic state, and shortening JSON
hold time lacks evidence of benefit.

Keep Admin reads out of `cms_route_is_read_only_media_asset()`. A further
proposal
to shorten a long-running upload's session hold needs a representative
disposable
upload/suggestion comparison and complete upload error/domain-lock review. This
investigation does not justify a global session-close refactor.

## Integrated presentation ownership

`app/services.php` loads the runtime service once before the dashboard service.
`admin_dashboard_view_model()` prepares `runtime_support_status` using
`runtime_support_health_status()`. `cms_admin_diagnostics()` prepares the same
model after administrator authorization and includes its `report_lines` in the
existing copy report without changing the positional environment rows.

The prepared field has three documented members: `policy` is the unchanged
offline lifecycle model, `labels` contains localized plain text, and
`report_lines` reuses those same labels. `policy.action_required` drives the
main
Maintenance badge, the deferred System Health subtab badge and suppression of
the System ready card. `view_render_admin_runtime_support_card()` in
`admin_dashboard_sections.php` is the shared escaping/markup owner; both the
dashboard and Runtime Diagnostics call it. Views neither observe the host nor
call the policy service. No schema capability, feature flag or diagnostics
route is added, and existing mutation/schema health registrations are preserved.

README requirements, shared-hosting installation and CLI setup guidance link to
this policy. The standalone installer's hard PHP 8.1 compatibility check remains
unchanged. `docs/OPERATIONS.md` did not exist at inspection, so no parallel
operations document was created.

The four new PHP regression entry points are `runtime_support_test.php`,
`runtime_normalization_environment_test.php`,
`runtime_support_surfaces_test.php`
and `session_contention_test.php`. The central runner discovers all four;
`scripts/audit_registry.php` gives the session fixture a 90-second timeout.
Parent orchestration owns the central audit and manifest refresh.

The registered `runtime_support_constants_test.php` guards the six definitions
in Core policy. It checks exact
values/types, absence of service-local aliases, dependency-free standalone
loading and 13 inclusive UTC lifecycle cases. This ownership change does not
revise the schedule, raise compatibility requirements or reconfigure a host.
The registered `session_route_contention_test.php` and its three support files
retain the 180-second timeout and disposable storage. Use the central registry,
source inventory and hosted manifest preparation.

### Translation catalog integration

The runtime service is the single owner of the following English fallback
strings. All 14 keys are installed in the maintained English, Czech, German and
Swedish JSON catalogs, with matching English/Czech legacy PHP fallback entries.
Preserve unrelated catalog entries. The existing `admin.dashboard.badge_action` key supplies the Action
label. The regression checks catalog completeness, unique runtime keys,
placeholder parity, fallback equality and rendering in all four languages.

| Key under `admin.runtime_support.` | English fallback | Placeholders |
| --- | --- | --- |
| `title` | PHP runtime support | None |
| `summary` | PHP {branch}: {state}. | `branch`, `state` |
| `state_active` | Active upstream support | None |
| `state_security_only` | Upstream security fixes only | None |
| `state_end_of_life` | Upstream support ended | None |
| `state_unknown` | Support status requires review | None |
| `security_until` | Upstream security support through {date}. | `date` |
| `security_unknown` | No reviewed security-support deadline is available for this branch. | None |
| `baseline` | Compatibility minimum: PHP {minimum}. Deployment baseline at policy review: PHP {maintained}; preferred branch: PHP {preferred}. | `minimum`, `maintained`, `preferred` |
| `guidance_maintained` | Keep this branch at its latest patch level and verify enabled extensions in staging. | None |
| `guidance_review` | Review the official PHP support schedule and confirm the hosting runtime before deployment. | None |
| `guidance_upgrade` | Plan a hosting upgrade to a maintained PHP branch and verify the application and enabled extensions in staging. | None |
| `reviewed` | Policy reviewed: {date}. | `date` |
| `reference` | Official PHP support schedule | None |
