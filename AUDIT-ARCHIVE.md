# Lightbox audit evidence and diagnostic history

The complete measurement ledgers for [issue #743](MEASUREMENTS-743.md) and
[issue #745](issue-745/METRICS.md) link the original reports, measurements,
plots, scenario parameters, and integration records. The original archive files
and their immutable GitHub SHA links are preserved.

The `diagnostics/743-evidence` ref retains `6ff12b5e4c419ea649066c46c8ffe93a7ac21893`
and its reachable diagnostic checkouts in its ancestry. The archive merge
preserves the evidence directory tree, while its diagnostic parent preserves
all runnable fixture revisions. Links using immutable SHAs continue to resolve
after removal of the temporary `diagnostics/lightbox-interrupt-audit` ref.

Fetch the evidence ref before checking out recorded diagnostic SHAs. Use a
short-lived ref at the exact diagnostic commit when a hosted diagnostic replay
requires a GitHub workflow ref. Verify the application and fixture SHA and
browser version before comparing measurements.

The archive also retains the old Lightbox progress source at
`873e1bcdc65492f766b2f2b0837e0f9e42e4da7a` from closed PR #701. Its patch ID,
excluding the generated core manifest, matches the integrated #700 commit
`a0138751d6b857e058cccf50b16b35b66a6d7974`. The original commit remains anchored
after cleanup of `fix/hdr-fullscreen-progress`.
