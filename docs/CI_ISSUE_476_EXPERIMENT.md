# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
#
# File: docs/CI_ISSUE_476_EXPERIMENT.md
# Module Type: Maintainer Documentation
#
# Purpose:
#   Describes the diagnostic grouped FULL matrix for Issue 476.
#
# Responsibilities:
#   - Explain A/P/W binding, grouping modes and retained shard evidence
#   - State the coverage, skip and failure rules of the diagnostic aggregate
#   - Separate experimental evidence from protected FULL qualification
#
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

# Issue 476 grouped matrix experiment

## Scope and authority

`.github/workflows/full-experiment-matrix.yml` is called by the registered
feature workflow. It runs the existing central audit profiles and required
owner lanes as a read-only diagnostic. Its aggregate is named **Issue 476 diagnostic aggregate**
and does not publish the protected FULL status, write a branch, or qualify a
commit for integration. A successful experiment is evidence for a proposal
only. The final candidate still needs the ordinary exact-SHA BASIC and required
FULL process before any separately approved integration.

The caller supplies three immutable identities:

- **A** is the application commit checked out by each owner.
- **P** is the exact sole parent of A and the comparison base.
- **W** is the selected feature workflow commit that contains the caller and
  this diagnostic workflow.

Preflight checks the exact A checkout, clean source tree, `A^ = P`, and
`W = github.sha`. Reports and shard artifacts retain A, P, W and the sample
slug. A changed A, P, or W is a different experiment and requires a new run.
The application checkout remains A throughout a run; W supplies only the
workflow definition.

## Owner mapping

The diagnostic retains the 27 logical outcomes from the established FULL
matrix:

| Logical owners | Count | Coverage |
| --- | ---: | --- |
| Candidate preflight, whole-tree source contracts, portable WinApp/Node | 3 | Existing central preflight and owner profiles on A |
| Production package | 2 | Linux with PHP 8.1 and Windows with PHP 8.5 |
| Real database and application workflows | 12 | MySQL 8.4, MariaDB 10.11 and MariaDB 11.4; four PHP shards per engine |
| PHP runtime compatibility | 8 | PHP 8.1 Unicode and PHP 8.5 ASCII; four shards per environment |
| Required Chromium fixtures | 1 | Existing browser-map suite; MySQL also runs the assigned real-application Chromium journeys |
| Diagnostic aggregate | 1 | Checks native owners and every retained logical shard outcome |

The grouping input changes runner boundaries only. `two` runs shard indices
1 and 2, then 3 and 4, in separate jobs for each database or PHP environment.
`four` runs indices 1 through 4 serially in one job per environment. Both modes
keep the canonical shard total at four and preserve the package, portable,
standalone browser, preflight and source-contract lanes on A.

The portable owner defaults to `monolithic`, which runs A's existing
`--profile=portable`. The optional `partitioned` variant runs the same central
Node suite and the central `winapp-partitioned` suite through the selected W
helper. That helper proves the exact baseline WinApp ID inventory, allowed skip
IDs and reasons, and complete disjoint partition union. Node remains required
and fully passing in both variants. This is a runner-shape comparison and adds
no Tk tests or changes to WinApp coverage.

The central selector remains the only test inventory owner. Preflight derives
the PHP test-name inventory from A's `tests/*_test.php` files and canonical
`packaging_tests` registry. For each of the five database/runtime environments,
the aggregate checks each report's exact shard index, total, selected count and
test names against the central sorted modulo-four partition. It requires the
four namesets to be pairwise disjoint and their union to equal the complete A
inventory. It also checks each child's status, exit code and timeout, the
required hosted-full test IDs, and the report's A/P/owner identity.

Skip acceptance is pinned to successful FULL #607. Each shard's sorted
`{id,status,reason}` entries are hashed from the structured PHP child identity
and exact `php-regression.log` continuation. Source-only PHP shard skip
fingerprints are retained per index (9, 8, 8 and 3 skips in each runtime
environment). The DB baseline permits the Apache-fixture CLI skip on shard 1;
MariaDB shard 1 also permits the two exact browser-disabled skips. MySQL
requires a discovered Chromium executable and those assigned browser tests to
pass. Every other skip set, failed, blocked, timed-out, missing or stale
outcome fails the diagnostic aggregate. For each database
shard, the workflow creates a fresh random schema and copied application. The
fixed disposable SQL account is removed between invocations only after the
workflow verifies the loopback service hostname and exact account identity.
Failure to clean it up stops the group. No production database or application
data is used.

## Evidence and comparisons

Grouped jobs retain one artifact containing separate database/PHP/shard
directories. Each shard directory and each required non-shard owner artifact
include adjacent A/P/W/sample provenance. The structured diagnostic aggregate
also records these identities, owner outcomes and all twenty logical shard
results. Each shard directory includes environment identities, the
central JSON and Markdown reports, the PHP regression log, captured process
output, per-shard timestamps and elapsed seconds. The runner records its OS,
PHP/Node versions, CPU and memory in job logs; MySQL shard artifacts also record
the browser version. No package-manager cache is configured in these jobs.
GitHub job start and end times supply runner wall duration;
queue/provisioning cannot be separated from those timestamps using the
available run data.

The registered caller performs only feature/ref/A/P/W and clean-tree admission
for grouped runs. The reusable workflow performs the canonical generated-state
preflight once; the caller's redundant PHP/Node setup and preflight artifact
are omitted in grouped mode. Ordinary workflow runs and the separate portable
diagnostic retain their existing preflight behavior.

Compare only runs with the same A and P, and use the exact W recorded for each
sample. The sample slug must be unique so Actions concurrency does not cancel a
different sample. The historical successful FULL remains the baseline; do not
rerun it as a control. Report queue/provisioning, setup, test duration, matrix
critical path and summed runner time separately when those data are available.
Runner seconds include parallel jobs and are not a billing estimate.

For this internal workflow change, **No TeX manual impact**: Gallery users and
administrators see no product behavior or operating change. Maintainer
references and Issue 476 carry the experiment procedure and results.
