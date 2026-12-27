# Maintainer checklist: feature to published release

Feature agents complete in-scope review, testing, qualification and protected
develop integration. The maintainer approves the exact release PR once before
main integration and publication. Use the
[release lifecycle](RELEASE_LIFECYCLE.md#qualification-boundary) for guards.
Retirement planning needs explicit `ELIGIBLE` before the separate approval.

## Integrate the completed feature

- [ ] Choose main or intended feature in **Integrate into develop → Run
  workflow → Use workflow from**, then its source branch. Changed tests/CI
  run from the selected revision without prior main installation.
- [ ] Require exact-candidate BASIC and FULL, then guarded non-force FF.
  `qualify_only` seals without develop write. `qualified_run` reuses only
  identical candidate/tree/base after failed publication. See
  [sealed recovery](CI_COVERAGE_REUSE_CONTRACT.md#seal-execution-before-publication).
- [ ] For separate CI-only installation, base on main and dispatch **Basic
  source checks** with `install_ci`. Wait for all FULL owners and release
  audit and approve the bot-created main PR once.

## Create the release branch

- [ ] For the main-following release model, review develop's history policy:
  admit main's reviewed merge commits while keeping deletion/non-force
  protection,
  strict Actions checks and no bypass. A remaining linear-history requirement is
  an explicit readiness blocker. This is a separate maintainer configuration
  step;
  the workflow never changes settings. Existing divergent refs need no reset for
  the next release; its source retains them before the reviewed FF joins main.
- [ ] Start from current FULL-qualified develop A. Create and push
  `release/v_X.Y[.Z]` for the intended next version.
- [ ] Alternatively, run **Begin Release** from a branch containing the intended
  workflow revision (normally develop), with version `v_X.Y[.Z]`. It reads
  current develop independently of the selected workflow ref, freezes A,
  creates the release branch and explicitly dispatches its assembly. Inspect the
  frozen-source summary. Retry an unchanged ref after a lost acknowledgement;
  resume assembly directly if that release ref has already advanced.
- [ ] Wait for automatic preparation, notes, all four manuals/PDFs, manifest and
  complete attachments. Release trusts protected develop and does
  not repeat source audits or historical evidence validation.
- [ ] On **NOTES_PENDING**, download `release-notes-handoff`, give `prompt.txt`
  to any chosen AI, review its single-line JSON, then paste it into
  **Release qualification -> Run workflow -> external_notes** on the same
  release branch. The bundle README gives the exact CLI continuation when the
  main-branch UI does not yet expose the button. Large changes bypass Copilot;
  missing allowance/provider failure exports the same complete evidence.
  A pending handoff has no qualification or PR. Changed evidence needs a new
  bundle; continuation preserves the exact release PR review and draft checks.

## Review and approve the release PR

- [ ] Review the bot-created PR to main: exact Q, notes, manuals and outstanding
  manual coverage. Submit **Review changes -> Approve** once.
- [ ] Automatic completion performs protected merge, immutable tag and safe
  develop FF to the exact tagged main SHA, without a content-copy commit.
  Confirm develop = main after completion. Parallel work may block
  synchronization
  independently; it never authorizes a merge, reset or rebase of develop.

## Review and publish the completed draft

- [ ] Require **DRAFT_READY**. Verify original ZIP, integrity/version metadata,
  four manuals, qualification archive, checksums, notes and both completion
  receipts. Verify installer with `winapp-update.json`: exact qualification
  artifact or verified pinned predecessor pair when shipped WinApp is unchanged.
- [ ] Confirm **Retire release branch after verified draft and retained
  evidence** reports `RETIRED`/`ALREADY_DELETED`. [The leased check](RELEASE_LIFECYCLE.md#automatic-ready-draft-branch-retirement)
  verifies Q, M/tag, protected ancestry, full assets and dependencies.
  Incomplete develop synchronization skips and retains branch. Cleanup
  failure retries only that job; prepared draft and publication remain valid.
  Immutable-SHA retry handles already deleted ref.
- [ ] Under the exact release PR approval, check outstanding release evidence
  and publish the verified draft. Verify publication through GitHub. Actions
  artifacts are diagnostic; ordinary release needs no manual upload, asset
  attachment or ZIP extraction.
- [ ] On **TAGGED / DRAFT_PENDING**, repair the reported asset/provenance
  prerequisite and rerun same completion. Keep draft unpublished until
  **DRAFT_READY**. Existing identical assets and merge/tag stay intact;
  add missing assets, refuse conflicts and leave published releases read-only.
  Transfers already retry up to three times. Lost draft response reconciles.

## Verify Pages deployment

- [ ] Once, set **Settings -> Pages -> Build and deployment -> Source -> GitHub
  Actions**. Keep **github-pages** restricted to branch **main**, with no tag
  deployment access or bypass.
- [ ] Stable publication starts **Project website** in tag context. Its
  **Refresh
  published website through reviewed main** job dispatches a separate main run.
  The tag-context handoff cannot deploy.
- [ ] Wait for the new main **Project website** build, website qualification and
  **Deploy reviewed website to Pages** to succeed.
- [ ] Retry configuration/transport failures using **Project website -> Run
  workflow -> Use workflow from: main**; there are no inputs. Do not rerun the
  historical rejected tag deployment.
- [ ] Check [the live site](https://phpgallery.site/) on
  desktop/mobile:
  EN/CS/DE/SV, docs navigation, published version and pinned README/patch
  notes/PDF links.

## Retire a retained historical release branch

Current synchronized schema-4 releases clean their own branch automatically
after `DRAFT_READY`. Use this separate reviewed path for historical/retained
refs;
it does not change its published-release prerequisite or environment approval.

- [ ] Require published release/evidence, qualified Q retained in protected
  linear
  develop and no open dependent PR or active release qualification/promotion.
- [ ] Open **Reviewed release branch retirement -> Run workflow**:

| Field | Planning run | Deletion run after `ELIGIBLE` |
| --- | --- | --- |
| Use workflow from | `main` | `main` |
| release_branch | exact retained `release/v_X.Y[.Z]` | the same exact branch |
| mode | `plan` | `retire` |
| manual_review | empty | permalink to owner's explicit cleanup acceptance |

- [ ] Run `plan`; require **ELIGIBLE** and its expected SHA. `BLOCKED` or errors
  require fixing the stated prerequisite, not deleting manually as a substitute.
- [ ] Record owner acceptance for this exact branch: confirm published original
  assets, qualified Q retained on develop and explicit cleanup approval.
- [ ] Run `retire` with the `manual_review` permalink, then approve the waiting
  **release-retirement** environment. The sole owner may self-review; admin
  bypass is disabled. Fresh validation and exact SHA lease precede deletion.
  Tags, assets and protected refs stay intact. Review each branch separately.
  [Earlier rollout](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/MAINTAINER_RELEASE_CHECKLIST.md#retire-a-retained-historical-release-branch).
- [ ] Feature branch deletion is optional after its content reaches develop and
  a completed release. The retirement action handles only release refs.
