# Gallery improvement review and implementation history

This permanent archive preserves the original review, implementation progress,
and unresolved operational choices requested by the maintainer. It replaces
`TEMP_GALLERY_IMPROVEMENT_PLAN.md` for the 0.104.1 release; nothing from the
original review was discarded. Statements below about pending commits or
version 0.104 describe the implementation handoff, not the current release.
Current behavior belongs to the linked permanent guides. Current release
evidence belongs to `cache/release-qualification/0.104.1/` and is not inferred
from the historical full audit recorded here.

## Implementation progress - 20 September 2026

Code and tooling for all six retained priorities are integrated, with the final
full audit passing without skips. The original success criteria are not all
operationally proven: no real off-host backup was supplied, and physical-device
or assistive-technology results must not be inferred from automated checks.
Additional test scenarios and the replay-protection choice remain explicit
below. Existing localhost/Galerie data was not used as a disposable test
fixture.

Work log: repository began clean. The original review below is retained for
backward searchability. No release version change or Git commit is requested.

### Implementation ledger

| Priority | Implemented | Verification / remaining work |
| --- | --- | --- |
| 1. Recovery | CLI recovery-set inventory, isolated-file validation, original/manifest hashes, explicit operator evidence, synthetic corruption/omission drill, off-host runbook. | 67 focused assertions passed; central recovery contracts pass. Real provider/off-host restore, agreed recovery-time/data-loss targets, restored DB/login/access/Trash checks remain pending. The tool cannot certify provider snapshots or enforce network isolation. |
| 2. Real workflows | Disposable generated MySQL database/application fixture; real HTTP persistence, upload retry, access/CSRF/session/Trash checks; real browser create, multipart upload, edit, visibility, Trash restore, stale editor-response and expired-session journey; MySQL/MariaDB CI job; central-audit registration. | Final central full audit passes with real MySQL/Chromium workflows and the existing database concurrency test enabled; zero skips. Generated databases, application copies and private MySQL directories were cleaned. Hosted CI has not run. Prepared-worker browser uploads, reordered POST responses and physical disconnect injection remain additional coverage gaps; see the permanent guide. |
| 3. Completion correctness | Grapheme-safe NFKC suffix mapping; conservative old-browser fallback; IME/modifier/selection guards; two-stage Escape; accessible help and live announcement in all four maintained languages; delegated replacement-form handling. | Actual Chromium DOM-event fixture passed during development. Human screen-reader/platform-IME review remains pending; synthetic events are not proof of assistive-technology behavior. |
| 4. Completion scale | Admin-only no-store JSON endpoint; strict MVC; no embedded title catalog; at most eight results, 1,024 normalized titles, three page queries, 16 KiB JSON; debounce/cancellation/stale suppression. | Real model/service/controller fixtures at 100/1,000/10,000 rows pass. SQLite synthetic common-prefix response at 10,000 rows: 749 bytes / 2.057 ms median, versus 1,957,789 bytes in the reconstructed old escaped catalog. Complete page/phone latency and production MySQL plans are not measured. Bounded scans deliberately omit old matches; SQL LIMIT does not bound engine scan/sort time. |
| 5. Viewer lifecycle | One nearby-preview queue owner, explicit reset/disposal, shared cancellation and bounded concurrency; existing foreground/media/zoom owners preserved; complete import cache-revision chain updated. | 12 runtime cases pass, including repeated teardown/reopen and both renderer labels. Combined compressed payload grows slightly; no startup speedup is claimed. Physical phone/desktop profiling remains pending; no speculative lazy loading added. |
| 6. Release evidence | Artifact-bound human review ledger, PDF page-render command, exact before/after audit fingerprints, stale approval rejection, pending/failed/manual states separate from automated PASS, compact release handoff. | Isolated contracts pass and preview rendering works. No actual PDF visual approval, release audit, publication, tag, or commit is claimed for this implementation task. |

### Permanent implementation references

- Recovery: [CLI/evidence contract](RECOVERY_ASSURANCE.md),
  [off-host procedure](RECOVERY_OFF_HOST.md).
- Isolated workflow/CI setup: [GALLERY_WORKFLOWS.md](GALLERY_WORKFLOWS.md).
- Completion budgets, normalization and measurements:
  [TITLE_COMPLETION.md](TITLE_COMPLETION.md).
- Viewer ownership and honest compression accounting:
  [BROWSER_LIFECYCLE.md](BROWSER_LIFECYCLE.md).
- Qualification commands and artifact invalidation:
  [RELEASE_QUALIFICATION.md](RELEASE_QUALIFICATION.md),
  [RELEASE.md](../RELEASE.md).

### Verification history

- Read-only local checks: localhost/Galerie returned HTTP 200; anonymous
  title-completion endpoint returned JSON 401 with private/no-store caching. No
  live content mutation was used as a test.
- Initial central quick run (`20260919-223451-22492`): integration failed on
  stale import-version assertions and missing source documentation. A verbose
  Node assertion also exposed a Windows pipe deadlock; only that owned stalled
  child was stopped. The runner now uses temporary file-backed output streams
  and tests large dual-stream output plus hard timeouts.
- Second quick run (`20260919-224402-45624`): 187 PHP passed / one header
  failure / three environment skips; 17 Node and 36 WinApp tests passed; MVC,
  mutation contracts and syntax passed. The remaining size-helper header was
  corrected. Skips were the two opt-in disposable workflow tests and the
  existing database concurrency test.
- First isolated full audit (`20260919-230210-48240`): PASS, 191 PHP / 18 Node /
  36 WinApp / two standalone Chromium fixtures, zero skips; real workflow and
  database-concurrency coverage ran. The disposable database, application copy
  and private MySQL directory were cleaned. Final markup review then added an
  explicit translated input label so the nested live region cannot change the
  field's accessible name.
- Final isolated full audit (`20260919-230636-38872`): PASS after that
  correction, all nine suites, 191 PHP / 18 Node / 36 WinApp / two standalone
  Chromium fixtures, zero skips or failures. PHP syntax: 771 files; JavaScript
  syntax: 90 files. MVC: zero strict violations, with 27 existing advisory
  review candidates. Duration 145.34 seconds.
  The original local report was not checked in. The recorded outcome above
  is the retained evidence.
- Final managed source changes were followed by manifest generation and
  `--check`: current version 0.104, 672 managed files. No release metadata, Git
  staging, commit, tag, push or publication was performed. Existing site
  configuration, media and database were not modified.
- The final fixture owner reported successful cleanup of the generated
  database/application copy and shutdown/removal of the private MySQL instance.
  These were synthetic, regenerable test data only.
- Initialized actual 0.104 qualification evidence for source fingerprint
  `bb1716a7958381b559933784e28d0d31674fe746ecada988f7d4e031a9bb5b9d`.
  The original local qualification record was not checked in.
  Qualification correctly remains INCOMPLETE: all human checks are pending and
  this implementation's full audit is not substituted for a release audit.

- Browser CPU measurement: the same newest ASCII title was selected at all
  fixture sizes. In Chromium 153, the old 10,000-title matcher took 0.7914 ms
  per lookup versus 0.0020 ms with eight returned candidates. This excludes
  rendering, debounce and HTTP latency. See the permanent completion guide and
  ignored `cache/benchmarks/title-completion-browser.json`.

### Follow-up choice

Creation and classic multipart upload have no general server-side replay key.
Browser double-click suppression is covered; prepared ZIP batch retry is
covered.
Replaying an already completed create POST can still create a suffixed copy.
The user has been asked whether to add persistent server-side retry protection
or preserve that established behavior. No new replay-storage policy has been
silently introduced as part of the test work.

## Original source review (retained for history)

The [20 September 2026 review and its six issue records](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/GALLERY_IMPROVEMENT_HISTORY.md#original-source-review-retained-for-history)
preserve the original findings, proposals and acceptance criteria. They describe
the 0.104 source snapshot. Restore verification, browser/database coverage, title
completion and qualification requirements belong to their [current owners](../CODEMAP.md#task-routing).
