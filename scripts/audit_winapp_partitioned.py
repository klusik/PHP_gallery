#!/usr/bin/env python3
# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: scripts/audit_winapp_partitioned.py
# Module Type: WinApp Audit Coordinator
# Purpose: Run complete WinApp discovery in bounded serial child processes.
# Responsibilities:
#   - Partition every class deterministically with weighted native Qt chunks
#   - Require the complete disjoint test identity union before reporting success
#   - Preserve child reports, process outcomes and elapsed times for the PHP audit
#   - Atomically checkpoint discovery and each child's state for interrupted runs
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Coordinate complete WinApp discovery across bounded child processes."""

import json
import hashlib
import math
import os
import subprocess
import sys
import time
import unittest
from collections import OrderedDict
from pathlib import Path
import re
from typing import TypeAlias, TypeGuard

from scripts.audit_winapp_report import AuditReport
from scripts.audit_winapp_report import PartitionCoverageProof, PartitionProcess
from scripts.audit_winapp_report import (
    discover_canonical_suite, flatten_suite,
)
from scripts.audit_winapp_report import write_complete_report


# Purpose: Describe every value shape accepted from decoded JSON evidence.
# Type: recursive JSON value union. Units: values. Scope: untrusted report input.
# Consumers: validate_child_report(). Rationale: retain malformed JSON values
# for explicit runtime rejection while giving the declaration a concrete shape.
JSONValue: TypeAlias = (
    type(None) | bool | int | float | str | list["JSONValue"]
    | dict[str, "JSONValue"]
)


# Purpose: Bound untrusted selected-child test identity strings.
# Type: int. Units: characters. Scope: one child report test identifier.
# Consumers: validate_child_report().
# Rationale: Match the central PHP validator's established 4,096-character cap.
CHILD_TEST_ID_LIMIT = 4096

# Purpose: Bound untrusted selected-child outcome reasons and tracebacks.
# Type: int. Units: characters. Scope: one child report reason field.
# Consumers: validate_child_report().
# Rationale: Match the central PHP validator's established 16,384-character cap.
CHILD_REASON_LIMIT = 16384

# Purpose: Pin the only source accepted for the removed-test inventory proof.
# Type: 40-character commit SHA. Scope: WinApp inventory proof.
# Consumers: verify_baseline_inventory(). Rationale: this is the published
# WinApp 2.1.2 source whose test identities are being reviewed for retirement.
WINAPP_RETIREMENT_BASELINE_SHA = "1888993de210d998c9ce11a31b3b2f2064b4df78"

# Purpose: Keep the first diagnostic segment within one Windows runner budget.
# Type: int. Units: canonical partitions. Scope: ordinary Windows diagnostics.
# Consumers: windows_diagnostic_segments and the central PHP adapter.
# Rationale: Six weighted children fit one independent runner; the other runner
# owns the remaining eight groups. Runs 46806763111 and 46807958882 reached
# their aggregate limit when both segments were combined on one runner.
WINDOWS_DIAGNOSTIC_FIRST_COUNT = 6

# Purpose: Bind the second runner to the remaining ordinary partition inventory.
# Type: int. Units: canonical partitions. Scope: ordinary Windows diagnostics.
# Consumers: windows_diagnostic_segments and the central PHP adapter.
# Rationale: Eight completes the fourteen canonical children after the first
# six, keeping both runner segments within their existing aggregate deadline.
WINDOWS_DIAGNOSTIC_SECOND_COUNT = 8

# Purpose: Keep the native Qt shell owner below the unchanged child deadline.
# Type: int. Units: canonical selected-ID groups. Scope: QtBackendTests.
# Consumers: partition_test_ids() and the PHP partition proof validator.
# Rationale: Windows runtimes exceed one ordinary process budget; Linux uses
# fresh per-scene QApplication ownership. Eight contiguous selections retain all IDs.
QT_BACKEND_SPLIT_CLASS = "test_qt_backend.QtBackendTests"
QT_BACKEND_SPLIT_COUNT = 8

# Purpose: Identify Windows runs that use the measured selected-ID Qt chunks.
# Type: str. Units: schema marker. Scope: current split Windows diagnostics.
# Consumers: Windows segment/collection reports and PHP report validation.
# Rationale: distinguish current Qt chunk evidence from archived schema-one
# reports, whose historical split rules and identities remain unchanged.
WINDOWS_QT_SPLIT_PLAN_MODE = "windows-qt-split-v1"

# Purpose: Identify the only workflow input enabling Linux-native Qt chunks.
# Type: str. Units: environment variable name. Scope: hosted Linux and local integration.
# Consumers: Linux diagnostic workflow, local preflight and partition coordinator.
# Rationale: keep one QApplication per native case on XCB.
LINUX_QT_SPLIT_ENV = "PHP_GALLERY_AUDIT_WINAPP_LINUX_QT_SPLIT"
LINUX_QT_LOCAL_MODE = "--linux-local-integration"

# Purpose: Identify full Linux reports using the canonical Qt chunk plan.
# Type: str. Units: schema marker. Scope: hosted Linux native diagnostics.
# Consumers: report writer and PHP full-report validator.
# Rationale: make the current Linux plan explicit without changing archived
# schema-one, portable or Windows report interpretation.
LINUX_QT_SPLIT_PLAN_MODE = "linux-qt-split-v1"

# Purpose: Version the non-authoritative coordinator progress checkpoint.
# Type: int. Units: schema version. Scope: one WinApp partitioned audit run.
# Consumers: write_progress_snapshot() and the central PHP adapter.
# Rationale: expose discovery and child progress when the coordinator stops
# before it publishes its complete qualification report.
WINAPP_PROGRESS_SCHEMA_VERSION = 1

# Purpose: Spread costly native, FIFO and I/O owners across the remainder.
# Type: dict[str, int]. Units: equivalent ordinary test cases.
# Scope: weighted whole-class and selected Qt-class partition balancing.
# Consumers: partition_test_ids().
# Rationale: use about one case per 100 ms of measured class time. Windows
# runs 45751101072 and 45751719204 showed these classes taking 6 to 30 seconds,
# and the count-only split exceeded the unchanged 90-second child deadline.
# Historical runs measured the prior paired visual suite. Current class weights
# below apply to the retained Qt/native suite only.
# The incomplete Watcher integration class includes its remaining cases from
# the complete run. Other classes retain their actual case count.
# Windows run 45805805998 measured 19.8 seconds for the thumbnail session
# class and 11.4 seconds for the clean-source environment check. The same
# remainder partition then reached its unchanged deadline during teardown.
# Run 45932615592 spent 17.48 seconds across the first 16 recovery
# cases, 12.88 in queue tests, and 18.88 in native localization in the same
# overdue child. Recovery retains an allowance for its last case. The full
# Windows run 45860420889 spent 12.84 seconds on the retry progress case and
# ~24 seconds inside the native Qt cohorts. The complete ordinary suite also
# uses the same weighted whole-class distribution.
# Windows run 46771158582 measured about 11 seconds in WatchDrainTests and
# 6 seconds in WatchRecoveryNativeUiTests. Both attempts ran out of time
# in the shard holding the two restart journeys. Budget the two measured
# classes above their case counts to balance the remaining shards.
# Windows run 46781221955 reached the child deadline in remainder partition 9
# after 649 of 653 tests and reported no test failures. Its log measured about
# 7 seconds in ImportDestinationAdmissionTests, 5.4 in
# ImportQueueRestartRecoveryTests, 4.6 in ThumbnailCacheIndexTests, 4.1 in
# BackendPreferenceTests, and 3.4 in NativeWindowsProcessTests. Give these
# whole classes case-equivalent weights with a modest scheduling allowance so
# the greedy four-bucket assignment accounts for their observed Windows cost.
# In Windows run 46804172626, FlightReportTests took 9.67 seconds and the
# sustained Watcher workload remained active when their shared class shard
# reached 90 seconds. Weight both from that observation and the incomplete
# workload's remaining waves so the cost model distributes their disk I/O.
# Windows run 46882130908 exhausted the final remainder child after 650 of 726
# identities while adjacent children took 70.2 and 78.3 seconds. ImportPause
# took 11.05 seconds and WatcherContinuation 4.96 seconds in observed runs;
# reserve class-equivalent weights so four buckets spread both owners.
PARTITION_REMAINDER_CLASS_WEIGHTS = {
    "test_uploader_fifo.UploaderFifoTests": 225,
    "test_localization.NativeLocalizationTests": 190,
    "test_gallery_load_progress.NativeGalleryLoadProgressTests": 150,
    "test_qt_backend.QtBackendTests": 410,
    # Purpose: Separate measured native transport/session work from other
    # expensive Windows classes in the existing greedy partition assignment.
    # Type: int. Units: equivalent ordinary test cases.
    # Scope: test_app_linking.NativeMediaSessionTests.
    # Consumers: partition_test_ids().
    # Rationale: run 48241271944 measured 21.44 seconds, after 2.14 seconds in
    # the 43d2bf3f candidate. 250 reserves about 25 seconds at the map's
    # approximately 100 ms per equivalent case without changing child limits.
    "test_app_linking.NativeMediaSessionTests": 250,
    # Purpose: Keep the measured preload worker class apart from Qt/native I/O.
    # Type: int. Units: equivalent ordinary test cases.
    # Scope: test_gallery_preload.GalleryPreloadWorkerTests.
    # Consumers: partition_test_ids().
    # Rationale: run 48241271944 measured 18.15 seconds, after 14.52 seconds in
    # the 43d2bf3f candidate. 220 reserves about 22 seconds at the map's
    # approximately 100 ms per equivalent case.
    "test_gallery_preload.GalleryPreloadWorkerTests": 220,
    # Purpose: Keep QtLinkManagement's native fixture/runtime cost bounded.
    # Type: int. Units: equivalent ordinary test cases.
    # Scope: test_qt_link_management.QtLinkManagementTests.
    # Consumers: partition_test_ids().
    # Rationale: the timed child recorded 9.62 seconds for twelve methods;
    # a prior full run recorded 11.70 seconds for all 32 methods. 150 reserves
    # about 15 seconds at the map's approximately 100 ms per equivalent case.
    "test_qt_link_management.QtLinkManagementTests": 150,
    "test_qt_backend.QtWidePhotosViewportTests": 40,
    "test_watch_recovery_integration.WatchRecoveryIntegrationTests": 100,
    "test_watch_recovery.WatchRecoveryTests": 190,
    "test_watch_queue.WatchQueueTests": 130,
    "test_gallery_retry_progress.GalleryRetryProgressTests": 130,
    "test_flight_watch_drain.WatchDrainTests": 130,
    "test_watch_recovery_ui.WatchRecoveryNativeUiTests": 60,
    "test_thumbnail_batch_session.ThumbnailBatchSessionTests": 200,
    "test_source_backend_environment.SourceBackendEnvironment": 115,
    "test_flight_report.FlightReportTests": 90,
    "test_native_thumbnail_batch.NativeThumbnailBatchTests": 65,
    "test_canvas_gallery_grid.CanvasGalleryGridTests": 60,
    "test_import_destination_admission.ImportDestinationAdmissionTests": 75,
    "test_import_destination_admission.ImportQueueRestartRecoveryTests": 60,
    "test_gallery_read_linking.ThumbnailCacheIndexTests": 50,
    "test_gui_backend.BackendPreferenceTests": 45,
    "test_mode_windows_native.NativeWindowsProcessTests": 40,
    "test_watcher_liveness_workload.WatcherLivenessWorkloadTests": 175,
    "test_import_pause_native.ImportPauseNativeTests": 120,
    "test_watcher_continuation.WatcherContinuationTests": 90,
    # Windows run 47740417131 partition 3 spent about 50 seconds in the large
    # cache benchmark and another 23 seconds in the small benchmark before its
    # 90-second deadline. Keep these independently expensive whole classes in
    # separate outer shards; their measured work is not represented by one
    # ordinary test case in the discovery count.
    "test_gallery_read_linking.ThumbnailCacheLargeBenchmarkTests": 520,
    "test_gallery_read_linking.ThumbnailCacheSmallBenchmarkTests": 260,
    # Purpose: Isolate the complete native Watcher restart class from Qt and
    # other measured expensive owners in the greedy fourteen-shard plan.
    # Type: int. Units: equivalent ordinary test cases. Scope: one full
    # WatcherRestartNativeTests class. Consumers: partition_test_ids().
    # Rationale: candidate 3853fc14's Windows second-segment audit spent 18.728
    # seconds in late recovery before the next native journey began in a shard
    # also holding Qt and transport tests.
    # At the map's ~100 ms per equivalent case, 600 reserves about 60 seconds
    # for all three long journeys and avoids co-scheduling another heavy class.
    "test_watcher_restart_native.WatcherRestartNativeTests": 600,
}

# Purpose: Apply measured costs to ordinary Qt/native whole-class balancing.
# Type: dict[str, int]. Units: equivalent ordinary test cases.
# Scope: partitioned WinApp. Consumers: partition_test_ids().
# Rationale: previous Windows runs recorded costly QtBackend and wide viewport
# classes; explicit weights keep them distributed under unchanged time limits.

# The baseline checkout supplies its own canonical adapter. Use a separate
# interpreter to keep its imported modules independent of the tested source.
BASELINE_INVENTORY_PROGRAM = """import json
import unittest
from scripts.audit_winapp_report import discover_canonical_suite, flatten_suite

cases = flatten_suite(discover_canonical_suite())
if unittest.defaultTestLoader.errors:
    raise RuntimeError('Baseline canonical discovery failed.')
print(json.dumps([case.id() for case in cases]))
"""


def partition_test_ids(
    test_ids: list[str], count: int, *,
    class_weights: dict[str, int] = PARTITION_REMAINDER_CLASS_WEIGHTS,
    split_qt_backend: bool = True,
) -> list[list[str]]:
    """Balance canonical class groups across weighted audit child processes.

    Args:
        test_ids (list[str]): Canonical ordered unittest IDs.
        count (int): Required partition count.
        class_weights (dict[str, int]): Case-equivalent cost per measured class
            for this suite. Unlisted classes use their discovered case count.
        split_qt_backend (bool): Permit the measured QtBackend selection split
            for immutable-baseline, Windows diagnostic, or opted-in hosted
            Linux native runs.
    Returns:
        list[list[str]]: Disjoint IDs in stable shard order. Classes remain
            whole unless the QtBackend split is explicitly enabled; then that
            class uses eight balanced contiguous selections.
    Raises:
        ValueError: The requested count or discovered groups cannot produce
            unique, non-empty partitions.
    """
    if count < 2 or len(test_ids) != len(set(test_ids)):
        raise ValueError("Partition count or canonical test identities are invalid.")
    classes: OrderedDict[str, list[str]] = OrderedDict()
    for test_id in test_ids:
        class_id = test_id.rpartition('.')[0]
        if not class_id:
            raise ValueError(f"Canonical test identity lacks a class: {test_id}")
        classes.setdefault(class_id, []).append(test_id)
    # Keep every class intact except the native Qt shell owner whose full
    # Windows selection exceeds one ordinary child budget.
    weighted_classes: list[tuple[int, list[str], bool]] = []
    for class_id, class_tests in classes.items():
        if split_qt_backend and class_id == QT_BACKEND_SPLIT_CLASS:
            class_cost = max(len(class_tests), class_weights.get(class_id, 0))
            chunk_weight = (class_cost + QT_BACKEND_SPLIT_COUNT - 1) // QT_BACKEND_SPLIT_COUNT
            weighted_classes.extend(
                (max(len(chunk), chunk_weight), chunk, True)
                for chunk in split_canonical_ids(class_tests, QT_BACKEND_SPLIT_COUNT)
            )
        else:
            weighted_classes.append(
                (max(len(class_tests), class_weights.get(class_id, 0)), class_tests, False)
            )
    if len(weighted_classes) < count:
        raise ValueError("Canonical inventory has fewer weighted groups than partitions.")
    shards: list[list[str]] = [[] for _ in range(count)]
    weights = [0] * count
    qt_chunk_owners: set[int] = set()
    # Stable sort preserves original class discovery order for equal weights.
    for weight, class_tests, is_qt_chunk in sorted(
        weighted_classes, key=lambda item: -item[0],
    ):
        candidates = [
            index for index in range(count)
            if not is_qt_chunk or index not in qt_chunk_owners
        ]
        if not candidates:
            raise ValueError("Qt backend groups cannot have unique partition owners.")
        target = min(candidates, key=lambda index: (weights[index], index))
        shards[target].extend(class_tests)
        weights[target] += weight
        if is_qt_chunk:
            qt_chunk_owners.add(target)
    positions = {test_id: index for index, test_id in enumerate(test_ids)}
    return [sorted(shard, key=positions.__getitem__) for shard in shards]


def qt_backend_plan_matches(
    canonical_qt_ids: list[str], expected_ids: list[str],
    actual_chunks: list[list[str]], *, split_qt_backend: bool,
) -> bool:
    """Check QtBackend ownership against the selected whole or split plan.

    Args:
        canonical_qt_ids (list[str]): Ordered full canonical QtBackend IDs.
        expected_ids (list[str]): IDs in this full run or diagnostic segment.
        actual_chunks (list[list[str]]): QtBackend IDs grouped by actual owner.
        split_qt_backend (bool): Whether the validated-baseline or current
            native split plan requires the measured eight selections.
    Returns:
        bool: True only when actual Qt ownership exactly follows the selected
            plan and the IDs included in this run.
    """
    if not canonical_qt_ids:
        return not actual_chunks
    canonical_qt_set = set(canonical_qt_ids)
    scoped_qt_ids = [test_id for test_id in expected_ids if test_id in canonical_qt_set]
    if not scoped_qt_ids:
        return not actual_chunks
    if not split_qt_backend:
        return scoped_qt_ids == canonical_qt_ids and actual_chunks == [canonical_qt_ids]
    expected_chunks = split_canonical_ids(
        canonical_qt_ids, QT_BACKEND_SPLIT_COUNT,
    )
    if scoped_qt_ids != canonical_qt_ids:
        return all(chunk in expected_chunks for chunk in actual_chunks)
    return actual_chunks == expected_chunks


def split_canonical_ids(test_ids: list[str], count: int) -> list[list[str]]:
    """Split ordered canonical IDs into balanced contiguous selections.

    Args:
        test_ids (list[str]): Ordered IDs from one canonical unittest class.
        count (int): Number of required non-empty selected-ID groups.
    Returns:
        list[list[str]]: Stable contiguous groups differing in size by at most one.
    Raises:
        ValueError: The requested group count cannot be formed from these IDs.
    """
    if count < 1 or len(test_ids) < count:
        raise ValueError("Canonical class cannot fill the requested groups.")
    base, extra = divmod(len(test_ids), count)
    chunks: list[list[str]] = []
    offset = 0
    for index in range(count):
        size = base + (1 if index < extra else 0)
        chunks.append(test_ids[offset:offset + size])
        offset += size
    return chunks


def write_progress_snapshot(path: Path, state: dict[str, object]) -> None:
    """Atomically retain non-authoritative coordinator progress.

    Args:
        path (Path): Progress sidecar path beside the complete report.
        state (dict[str, object]): JSON-safe phase, child and outcome snapshot.
    Returns:
        None: Replaces the prior sidecar atomically after writing the new bytes.
    """
    snapshot = {
        "schema_version": WINAPP_PROGRESS_SCHEMA_VERSION,
        **state,
    }
    temporary_path = path.with_name(path.name + ".tmp")
    temporary_path.write_text(
        json.dumps(snapshot, indent=2, sort_keys=True) + "\n",
        encoding="utf-8",
    )
    temporary_path.replace(path)


def linux_qt_split_enabled(
    setting: str | None, platform: str, github_actions: str | None,
    baseline_path: str | None, windows_mode: str, *, local_integration: bool = False,
    partition_count: int = WINDOWS_DIAGNOSTIC_FIRST_COUNT + WINDOWS_DIAGNOSTIC_SECOND_COUNT,
) -> bool:
    """Admit the exact Qt split for Linux CI and verified local integration.

    Args:
        setting (str | None): The exact Linux split environment value.
        platform (str): Runtime platform identifier.
        github_actions (str | None): Hosted Actions marker from the process.
        baseline_path (str | None): Immutable baseline checkout path, if set.
        windows_mode (str): Windows segment mode or an empty string.
        local_integration (bool): Explicit local-integration coordinator mode.
        partition_count (int): Requested number of canonical partitions.
    Returns:
        bool: True for value ``1`` on an admitted Linux run of the full current inventory.
    Raises:
        ValueError: A nonempty setting is malformed or used outside its scope.
    """
    if setting in (None, ""):
        if local_integration:
            raise ValueError("Linux local integration requires the Qt process split.")
        return False
    if setting != "1":
        raise ValueError("Linux Qt split setting must use the exact value 1.")
    if (platform != "linux" or (github_actions != "true" and not local_integration)
            or baseline_path or windows_mode):
        raise ValueError("Linux Qt split requires current Linux CI or local integration.")
    if partition_count != WINDOWS_DIAGNOSTIC_FIRST_COUNT + WINDOWS_DIAGNOSTIC_SECOND_COUNT:
        raise ValueError("Linux Qt split requires the complete canonical partition plan.")
    return True


def validate_child_report(
    report: AuditReport | JSONValue,
) -> TypeGuard[AuditReport]:
    """Validate a selected-ID child report before any aggregate can normalize it.

    Args:
        report (AuditReport | JSONValue): A schema-1 audit mapping or any
            decoded JSON value: null, boolean, number, string, list of JSON
            values, or string-keyed mapping of JSON values. Acceptance requires
            the exact selected-ID report mapping with runtime, counts, named
            test/subtest outcomes, and fixture lists; malformed mappings and
            full-suite reports are refused.
    Returns:
        TypeGuard[AuditReport]: True only for a complete, self-consistent
            selected-partition report.
    """
    if not isinstance(report, dict) or set(report) != {
        "schema_version", "successful", "runtime", "counts", "tests",
        "fixture_errors", "fixture_skips",
    }:
        return False
    schema_version = report.get("schema_version")
    if type(schema_version) is not int or schema_version != 1:
        return False
    if not isinstance(report.get("successful"), bool):
        return False
    runtime = report.get("runtime")
    if not isinstance(runtime, dict) or set(runtime) != {
        "python_version", "python_implementation", "platform", "executable",
        "suite_settings",
    }:
        return False
    if not all(isinstance(runtime.get(key), str) and runtime[key]
               and len(runtime[key]) <= CHILD_TEST_ID_LIMIT
               for key in ("python_version", "python_implementation", "platform", "executable")):
        return False
    settings = runtime.get("suite_settings")
    if (not isinstance(settings, dict)
            or type(settings.get("verbosity")) is not int
            or settings != {
        "start_directory": "winapp/tests", "pattern": "test_*.py",
        "runner": "unittest.TextTestRunner", "verbosity": 1,
        "partition_selection": "selected-id-subset",
    }):
        return False
    counts = report.get("counts")
    count_keys = {
        "total", "passed", "failed", "errors", "skipped", "expected_failures",
        "unexpected_successes", "subtest_failures", "subtest_errors",
        "subtest_skips", "fixture_errors", "fixture_skips",
    }
    tests = report.get("tests")
    fixture_errors = report.get("fixture_errors")
    fixture_skips = report.get("fixture_skips")
    if (not isinstance(counts, dict) or set(counts) != count_keys
            or not all(type(value) is int and value >= 0 for value in counts.values())
            or not isinstance(tests, list) or not isinstance(fixture_errors, list)
            or not isinstance(fixture_skips, list)):
        return False
    computed = dict.fromkeys(count_keys, 0)
    seen_ids: set[str] = set()
    status_to_count = {
        "PASS": "passed", "FAIL": "failed", "ERROR": "errors", "SKIP": "skipped",
        "EXPECTED_FAILURE": "expected_failures",
        "UNEXPECTED_SUCCESS": "unexpected_successes",
    }
    for test in tests:
        if (not isinstance(test, dict) or set(test) != {
                "id", "status", "duration_seconds", "reason", "subtests",
        } or not isinstance(test.get("id"), str)
                or test["id"] in seen_ids
                or not isinstance(test.get("status"), str)
                or test["status"] not in status_to_count
                or not test["id"] or len(test["id"]) > CHILD_TEST_ID_LIMIT
                or any(ord(character) < 32 or ord(character) == 127
                       for character in test["id"])
                or type(test.get("duration_seconds")) not in (int, float)
                or not math.isfinite(test["duration_seconds"])
                or test["duration_seconds"] < 0
                or (test.get("reason") is not None and
                    (not isinstance(test["reason"], str)
                     or len(test["reason"]) > CHILD_REASON_LIMIT))
                or (test["status"] == "PASS" and test["reason"] is not None)
                or (test["status"] in {"FAIL", "ERROR", "SKIP", "EXPECTED_FAILURE"}
                    and (not isinstance(test["reason"], str)
                         or not test["reason"].strip()))
                or not isinstance(test.get("subtests"), list)):
            return False
        seen_ids.add(test["id"])
        computed["total"] += 1
        computed[status_to_count[test["status"]]] += 1
        seen_subtest_ids: set[str] = set()
        has_failing_child = False
        has_skipped_child = False
        for subtest in test["subtests"]:
            if (not isinstance(subtest, dict) or set(subtest) != {"id", "status", "reason"}
                    or not isinstance(subtest.get("id"), str)
                    or not subtest["id"] or len(subtest["id"]) > CHILD_TEST_ID_LIMIT
                    or subtest["id"] in seen_subtest_ids
                    or not isinstance(subtest.get("status"), str)
                    or subtest["status"] not in {"FAIL", "ERROR", "SKIP"}
                    or not isinstance(subtest.get("reason"), str)
                    or not subtest["reason"].strip()
                    or len(subtest["reason"]) > CHILD_REASON_LIMIT):
                return False
            seen_subtest_ids.add(subtest["id"])
            has_failing_child = has_failing_child or subtest["status"] in {"FAIL", "ERROR"}
            has_skipped_child = has_skipped_child or subtest["status"] == "SKIP"
            key = {"FAIL": "subtest_failures", "ERROR": "subtest_errors",
                   "SKIP": "subtest_skips"}[subtest["status"]]
            computed[key] += 1
        if ((has_failing_child and test["status"] not in {"FAIL", "ERROR"})
                or (has_skipped_child and test["status"] == "PASS")):
            return False
    seen_fixture_ids: set[str] = set()
    allowed_phases = {"setUpClass", "tearDownClass", "setUpModule", "tearDownModule"}
    for collection, count_key in ((fixture_errors, "fixture_errors"),
                                  (fixture_skips, "fixture_skips")):
        for item in collection:
            if (not isinstance(item, dict) or set(item) != {"phase", "id", "reason"}
                    or not all(isinstance(item.get(key), str) and item[key]
                               for key in ("phase", "id", "reason"))
                    or item["phase"] not in allowed_phases
                    or item["id"] in seen_fixture_ids
                    or len(item["id"]) > CHILD_TEST_ID_LIMIT
                    or len(item["reason"]) > CHILD_REASON_LIMIT):
                return False
            seen_fixture_ids.add(item["id"])
        computed[count_key] = len(collection)
    computed["errors"] += len(fixture_errors)
    has_failure = any(computed[key] for key in (
        "failed", "errors", "unexpected_successes", "subtest_failures",
        "subtest_errors", "fixture_errors",
    ))
    return (counts == computed and bool(tests or fixture_errors or fixture_skips)
            and report["successful"] is (not has_failure))


def merge_reports(
    reports: list[AuditReport | None], processes: list[PartitionProcess],
    expected_ids: list[str], duration: float,
    canonical_ids: list[str] | None = None,
    *, split_qt_backend: bool = True,
) -> tuple[AuditReport, bool]:
    """Merge original child outcomes and independently prove exact test coverage.

    Args:
        reports (list[AuditReport | None]): Child schema-1 reports in shard order.
        processes (list[PartitionProcess]): Actual child process evidence.
        expected_ids (list[str]): Expected IDs for this complete or segmented run.
        duration (float): Coordinator wall duration in seconds.
        canonical_ids (list[str] | None): Full canonical suite IDs for segment proofs
            and for a configured retirement-inventory check.
        split_qt_backend (bool): Whether ownership must match the exact
            eight-selection QtBackend plan. Portable runs require the whole
            QtBackend class in one child.
    Returns:
        tuple[AuditReport, bool]: Merged report and whether every child/report passed.
    """
    if len(reports) != len(processes) or len(processes) < 2:
        raise ValueError("Partition process and report counts are incomplete.")
    if any(report is not None and not validate_child_report(report)
           for report in reports):
        raise ValueError("A selected-ID child report failed schema or count validation.")
    for report, process in zip(reports, processes, strict=True):
        if report is None:
            if process["report_valid"] or process["report_successful"] is not None:
                raise ValueError("Missing or invalid child report has contradictory status.")
        elif (not process["report_valid"] or not process["report_present"]
              or process["report_successful"] is not report["successful"]
              or [item["id"] for item in report["tests"]]
              != process["observed_test_ids"]):
            raise ValueError("Child report conflicts with its retained process record.")
    present = [report for report in reports if report is not None]
    if not present:
        raise ValueError("No child produced a structured report.")
    runtime = present[0]["runtime"]
    for report in present[1:]:
        if report["runtime"] != runtime:
            raise ValueError("Partition runtime/source identities differ.")
    settings = runtime["suite_settings"]
    if settings.get("partition_selection") != "selected-id-subset":
        raise ValueError("Child report is not marked as selected partition evidence.")

    tests = [item for report in present for item in report["tests"]]
    observed_ids = [item["id"] for item in tests]
    unique_observed = len(observed_ids) == len(set(observed_ids))
    exact_union = (
        unique_observed
        and len(expected_ids) == len(set(expected_ids))
        and set(observed_ids) == set(expected_ids)
    )
    partition_expected_ids = [
        test_id for process in processes for test_id in process["expected_test_ids"]
    ]
    partition_observed_ids = [
        test_id for process in processes for test_id in process["observed_test_ids"]
    ]
    class_owners: dict[str, set[int]] = {}
    qt_backend_by_owner: dict[int, list[str]] = {}
    for process in processes:
        for test_id in process["expected_test_ids"]:
            class_id = test_id.rpartition('.')[0]
            class_owners.setdefault(class_id, set()).add(process["partition"])
            if class_id == QT_BACKEND_SPLIT_CLASS:
                qt_backend_by_owner.setdefault(process["partition"], []).append(test_id)
    canonical_inventory = canonical_ids if canonical_ids is not None else expected_ids
    qt_backend_ids = [
        test_id for test_id in canonical_inventory
        if test_id.rpartition('.')[0] == QT_BACKEND_SPLIT_CLASS
    ]
    ordered_qt_chunks = sorted(
        qt_backend_by_owner.values(),
        key=lambda chunk: min(qt_backend_ids.index(test_id) for test_id in chunk),
    )
    qt_backend_chunks_valid = qt_backend_plan_matches(
        qt_backend_ids,
        expected_ids,
        ordered_qt_chunks,
        split_qt_backend=split_qt_backend,
    )
    classes_are_whole = qt_backend_chunks_valid and all(
        class_id == QT_BACKEND_SPLIT_CLASS or len(owners) == 1
        for class_id, owners in class_owners.items()
    )
    inventory_complete = (
        exact_union
        and len(partition_expected_ids) == len(set(partition_expected_ids))
        and set(partition_expected_ids) == set(expected_ids)
        and partition_observed_ids == observed_ids
        and all(process["coverage_complete"] for process in processes)
        and classes_are_whole
    )
    # The aggregate describes the canonical full-suite selection.  Keep each
    # child's selected-ID marker in the retained child report and partition
    # proof, but do not copy that child-only setting into aggregate runtime.
    normalized_runtime = dict(runtime)
    normalized_runtime["suite_settings"] = {
        key: value for key, value in settings.items()
        if key != "partition_selection"
    }
    fixture_errors = [
        {**item, "id": f"partition-{index}: {item['id']}"}
        for index, report in enumerate(reports, start=1) if report is not None
        for item in report["fixture_errors"]
    ]
    fixture_skips = [
        {**item, "id": f"partition-{index}: {item['id']}"}
        for index, report in enumerate(reports, start=1) if report is not None
        for item in report["fixture_skips"]
    ]
    counts: dict[str, int] = {
        "total": 0, "passed": 0, "failed": 0, "errors": 0, "skipped": 0,
        "expected_failures": 0, "unexpected_successes": 0,
        "subtest_failures": 0, "subtest_errors": 0, "subtest_skips": 0,
        "fixture_errors": 0, "fixture_skips": 0,
    }
    status_keys = {
        "PASS": "passed", "FAIL": "failed", "ERROR": "errors",
        "SKIP": "skipped", "EXPECTED_FAILURE": "expected_failures",
        "UNEXPECTED_SUCCESS": "unexpected_successes",
    }
    for test in tests:
        counts["total"] += 1
        counts[status_keys[test["status"]]] += 1
        for subtest in test["subtests"]:
            key = {"FAIL": "subtest_failures", "ERROR": "subtest_errors",
                   "SKIP": "subtest_skips"}[subtest["status"]]
            counts[key] += 1
    counts["fixture_errors"] = len(fixture_errors)
    counts["fixture_skips"] = len(fixture_skips)
    counts["errors"] += len(fixture_errors)
    processes_passed = all(
        process["exit_code"] == 0 and not process["timed_out"]
        and process["report_present"] and process["report_valid"]
        and process["report_successful"] is True
        and process["coverage_complete"]
        for process in processes
    )
    proof: PartitionCoverageProof = {
        "partition_count": len(processes),
        "complete": inventory_complete,
        "exact_union": exact_union, "expected_test_ids": expected_ids,
        "observed_test_ids": observed_ids,
        "total_duration_seconds": duration,
    }
    merged: AuditReport = {
        "schema_version": 1,
        "successful": inventory_complete and processes_passed and not fixture_errors,
        "runtime": normalized_runtime,
        "counts": counts,
        "tests": tests,
        "fixture_errors": fixture_errors,
        "fixture_skips": fixture_skips,
        "partition_processes": processes,
        "partition_proof": proof,
    }
    return merged, merged["successful"]


def verify_baseline_inventory(
    output: Path, report: dict[str, object], child_timeout: int, *,
    inventory_only: bool = False,
) -> bool:
    """Compare reported Qt outcomes against immutable baseline test identities.

    Args:
        output (Path): Main report location in the central audit directory.
        report (AuditReport): Current complete or failed native partition report.
        child_timeout (int): Existing seconds available to a discovery child.
        inventory_only (bool): Record the exact inventory without qualifying a full report.
    Returns:
        bool: True when no inventory is configured or a full report matches
            the exact manifest. A configured inventory upgrades the report to
            schema 2; an inventory-only snapshot always returns False.
    Raises:
        RuntimeError: Hosted checkout identity or complete discovery cannot be proved.
    """
    if not inventory_only and not isinstance(report.get("successful"), bool):
        raise ValueError("A full WinApp report must include its success outcome.")
    baseline_path = os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR")
    if not baseline_path:
        return True
    expected_base = os.environ.get(
        "PHP_GALLERY_WINAPP_BASELINE_SHA", WINAPP_RETIREMENT_BASELINE_SHA,
    )
    expected_source = os.environ.get("ISSUE_445_SHA", "")
    root = Path.cwd().resolve(strict=True)
    baseline = Path(baseline_path).resolve(strict=True)
    if (os.environ.get("GITHUB_ACTIONS") != "true"
            or not baseline.is_relative_to(root / "cache")
            or expected_base != WINAPP_RETIREMENT_BASELINE_SHA or not expected_source):
        raise RuntimeError("Immutable baseline inventory requires isolated hosted checkouts.")
    for checkout, expected in ((baseline, expected_base), (root, expected_source)):
        observed = subprocess.run(
            ["git", "rev-parse", "HEAD"], cwd=checkout, timeout=child_timeout,
            capture_output=True, text=True, check=True,
        ).stdout.strip()
        if observed != expected:
            raise RuntimeError("A native regression checkpoint changed its source revision.")
    discovered = subprocess.run(
        [sys.executable, "-c", BASELINE_INVENTORY_PROGRAM], cwd=baseline,
        timeout=child_timeout, capture_output=True, text=True, check=True,
    )
    baseline_ids = json.loads(discovered.stdout)
    if (not isinstance(baseline_ids, list) or not baseline_ids
            or not all(isinstance(item, str) and item.startswith("test_") for item in baseline_ids)
            or len(baseline_ids) != len(set(baseline_ids))):
        raise RuntimeError("Baseline canonical discovery produced invalid or missing test IDs.")
    raw_partition_proof = report.get("partition_proof")
    current_ids = (
        raw_partition_proof.get("canonical_test_ids", [])
        if isinstance(raw_partition_proof, dict) else []
    )
    if (not isinstance(current_ids, list) or not current_ids
            or not all(isinstance(item, str) and item.startswith("test_") for item in current_ids)
            or len(current_ids) != len(set(current_ids))):
        raise RuntimeError("Current canonical discovery produced invalid or missing test IDs.")
    retired = sorted(set(baseline_ids) - set(current_ids))
    manifest_path = root / "winapp/tests/retired_test_ids_2.1.2.json"
    manifest_digest: str | None = None
    allowed_retired: list[str] | None = None
    if manifest_path.is_file():
        manifest_bytes = manifest_path.read_bytes()
        normalized_bytes = manifest_bytes.replace(b"\r\n", b"\n").replace(b"\r", b"\n")
        try:
            manifest = json.loads(normalized_bytes.decode("utf-8"))
        except (UnicodeDecodeError, json.JSONDecodeError):
            manifest = None
        if (isinstance(manifest, dict)
                and set(manifest) == {"baseline", "rationale", "retired_test_ids", "schema_version"}
                and manifest.get("schema_version") == 1
                and isinstance(manifest.get("rationale"), str)
                and isinstance(manifest.get("baseline"), dict)
                and manifest["baseline"] == {
                    "tag": "v_1.10.1",
                    "commit": expected_base,
                    "version": "2.1.2",
                }
                and isinstance(manifest.get("retired_test_ids"), list)
                and all(isinstance(item, str) for item in manifest["retired_test_ids"])
                and len(manifest["retired_test_ids"]) == len(set(manifest["retired_test_ids"]))):
            allowed_retired = sorted(manifest["retired_test_ids"])
            manifest_digest = hashlib.sha256(normalized_bytes).hexdigest()
    unexpected_missing = (
        sorted(set(retired) - set(allowed_retired)) if allowed_retired is not None else retired
    )
    exact_retirement = allowed_retired is not None and retired == allowed_retired
    proof: dict[str, object] = {
        "status": (
            "INVENTORY_ONLY" if inventory_only
            else "PASS" if exact_retirement else "FAIL"
        ),
        "source_sha": expected_source,
        "baseline_sha": expected_base,
        "manifest_sha256": manifest_digest,
        "baseline_test_ids": baseline_ids,
        "current_test_ids": current_ids,
        "retired_test_ids": retired,
        "missing_test_ids": unexpected_missing,
    }
    report["schema_version"] = 2
    report["source_sha"] = expected_source
    report["baseline_inventory"] = proof
    if not inventory_only:
        report["successful"] = report["successful"] and exact_retirement
    output.with_name("winapp-baseline-inventory.json").write_text(
        json.dumps(proof, indent=2), encoding="utf-8",
    )
    if not exact_retirement and not inventory_only:
        print(
            "Pinned baseline WinApp inventory does not match the reviewed retirement manifest.",
            file=sys.stderr,
        )
        print(json.dumps(proof, sort_keys=True), file=sys.stderr)
    # Inventory snapshots are diagnostic evidence only and never qualify as a
    # successful complete WinApp report, even when the exact sets match.
    return exact_retirement and not inventory_only


def attach_baseline_canonical_ids(
    report: dict[str, object], canonical_ids: list[str],
) -> None:
    """Attach the schema-2 canonical identity proof when inventory is configured.

    Args:
        report (dict[str, object]): Merged WinApp partition report to update.
        canonical_ids (list[str]): Full canonical test identity inventory.
    Returns:
        None: Adds the schema-2 field only for a configured baseline run.
    Raises:
        ValueError: The merged report lacks a mutable partition proof mapping.
    """
    if not os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"):
        return
    proof = report.get("partition_proof")
    if not isinstance(proof, dict):
        raise ValueError("A baseline inventory report requires a partition proof.")
    proof["canonical_test_ids"] = canonical_ids


def attach_portable_whole_class_proof(
    report: AuditReport, canonical_ids: list[str],
) -> None:
    """Mark the current full portable schema-1 whole-class plan explicitly.

    Args:
        report (AuditReport): Complete unsegmented portable partition report.
        canonical_ids (list[str]): Full canonical test identity inventory.
    Returns:
        None: Adds portable mode and canonical identities only without a
            configured baseline inventory.
    Raises:
        ValueError: The report is not schema 1 or lacks its partition proof.
    """
    if os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"):
        return
    if report.get("schema_version") != 1 or not isinstance(
        report.get("partition_proof"), dict,
    ):
        raise ValueError("Portable whole-class proof requires a schema-1 partition report.")
    report["plan_mode"] = "portable-whole-class-v1"
    report["canonical_test_ids"] = canonical_ids


def attach_windows_qt_split_proof(
    report: AuditReport, canonical_ids: list[str], segment: str | None,
) -> None:
    """Mark a current Windows run that uses the canonical Qt selection split.

    Args:
        report (AuditReport): Complete or segmented current Windows report.
        canonical_ids (list[str]): Full canonical test identity inventory.
        segment (str | None): ``first`` or ``second`` for partial evidence;
            ``None`` identifies the collected complete run.
    Returns:
        None: Adds the explicit plan marker, canonical IDs and optional segment.
    Raises:
        ValueError: The report is not a schema-one partition report or the
            requested segment is unsupported.
    """
    if (report.get("schema_version") != 1
            or not isinstance(report.get("partition_proof"), dict)
            or segment not in (None, "first", "second")):
        raise ValueError("Windows Qt split proof requires a current partition report.")
    qt_backend_ids = [
        test_id for test_id in canonical_ids
        if test_id.rpartition('.')[0] == QT_BACKEND_SPLIT_CLASS
    ]
    if (len(canonical_ids) != len(set(canonical_ids))
            or len(qt_backend_ids) < QT_BACKEND_SPLIT_COUNT):
        raise ValueError("Windows Qt split proof requires the complete Qt class inventory.")
    report["plan_mode"] = WINDOWS_QT_SPLIT_PLAN_MODE
    report["canonical_test_ids"] = canonical_ids
    if segment is not None:
        report["partition_proof"]["windows_segment"] = segment


def attach_linux_qt_split_proof(
    report: AuditReport, canonical_ids: list[str],
) -> None:
    """Mark full hosted Linux evidence using the canonical Qt selection split.

    Args:
        report (AuditReport): Complete unsegmented Linux partition report.
        canonical_ids (list[str]): Full canonical discovery IDs.
    Returns:
        None: Adds the Linux-only marker and complete canonical identity list.
    Raises:
        ValueError: The report is incomplete or the Qt class cannot form all
            canonical selections.
    """
    if (report.get("schema_version") != 1
            or not isinstance(report.get("partition_proof"), dict)):
        raise ValueError("Linux Qt split proof requires a full schema-one report.")
    qt_backend_ids = [
        test_id for test_id in canonical_ids
        if test_id.rpartition('.')[0] == QT_BACKEND_SPLIT_CLASS
    ]
    if (len(canonical_ids) != len(set(canonical_ids))
            or len(qt_backend_ids) < QT_BACKEND_SPLIT_COUNT):
        raise ValueError("Linux Qt split proof requires the complete Qt class inventory.")
    report["plan_mode"] = LINUX_QT_SPLIT_PLAN_MODE
    report["canonical_test_ids"] = canonical_ids


def windows_diagnostic_segments(
    shards: list[list[str]],
) -> dict[str, list[list[str]]]:
    """Split the ordinary Windows children into two exact runner segments.

    Args:
        shards (list[list[str]]): Complete ordered canonical partition IDs.
    Returns:
        dict[str, list[list[str]]]: The first and second runner's disjoint
            ordered partitions, in the same order used by ordinary discovery.
    Raises:
        ValueError: The ordinary diagnostic partition count changed.
    """
    if len(shards) != WINDOWS_DIAGNOSTIC_FIRST_COUNT + WINDOWS_DIAGNOSTIC_SECOND_COUNT:
        raise ValueError('Windows diagnostics require the complete partition plan.')
    split = WINDOWS_DIAGNOSTIC_FIRST_COUNT
    return {'first': shards[:split], 'second': shards[split:]}


def windows_segments_match_canonical(
    canonical_shards: list[list[str]], segments: dict[str, list[list[str]]],
) -> bool:
    """Require both runner segments to equal the fresh canonical split.

    Args:
        canonical_shards (list[list[str]]): Complete current weighted plan.
        segments (dict[str, list[list[str]]]): Submitted first/second runner
            partition lists.
    Returns:
        bool: True only for exact ordered segment keys and partition contents.
    """
    try:
        return segments == windows_diagnostic_segments(canonical_shards)
    except ValueError:
        return False


def windows_segment_expected_ids(
    canonical_ids: list[str], shards: list[list[str]],
) -> list[str]:
    """Return one segment's selected IDs in canonical discovery order.

    Args:
        canonical_ids (list[str]): Complete ordered unittest discovery IDs.
        shards (list[list[str]]): Weighted plan shards owned by one runner.
    Returns:
        list[str]: Exact segment subset in the canonical discovery order.
    Raises:
        ValueError: The canonical inventory or selected segment is duplicated,
            empty, or contains an ID absent from discovery.
    """
    selected_ids = [test_id for shard in shards for test_id in shard]
    selected_set = set(selected_ids)
    if (not canonical_ids or len(canonical_ids) != len(set(canonical_ids))
            or not selected_ids or len(selected_ids) != len(selected_set)
            or not selected_set.issubset(canonical_ids)):
        raise ValueError('Windows segment IDs do not match canonical discovery.')
    return [test_id for test_id in canonical_ids if test_id in selected_set]


def collect_windows_diagnostic(
    evidence: Path, source: str, base: str,
    canonical_ids: list[str],
    canonical_shards: list[list[str]],
    segments: dict[str, list[list[str]]],
) -> tuple[list[AuditReport | None], list[PartitionProcess], float]:
    """Verify local copies of original child reports from both Windows runners.

    Args:
        evidence (Path): Root of downloaded immutable Actions artifacts.
        source (str): Exact checked-out source commit.
        base (str): Immutable comparison base supplied by the central audit.
        canonical_ids (list[str]): Full canonical IDs in discovery order.
        canonical_shards (list[list[str]]): Fresh full plan recomputed from
            this checkout's current canonical discovery.
        segments (dict[str, list[list[str]]]): Expected original partition IDs
            grouped by the first and second runner.
    Returns:
        tuple[list[AuditReport | None], list[PartitionProcess], float]: Original
            validated reports and real process records in global canonical order,
            plus the longest observed runner execution in seconds.
    Raises:
        ValueError: An artifact has the wrong source, scope, child or proof.
        OSError: The required artifact cannot be read.
    """
    if not windows_segments_match_canonical(canonical_shards, segments):
        raise ValueError('Windows segment plan differs from current canonical discovery.')
    reports: list[AuditReport | None] = []
    processes: list[PartitionProcess] = []
    observed_wall = 0.0
    selected_attempt: int | None = None
    for segment, shards in segments.items():
        prefix = f'issue-380-winapp-windows-2025-{segment}-{source}-attempt-'
        attempts: dict[int, Path] = {}
        for path in evidence.glob(prefix + '*'):
            number = path.name.removeprefix(prefix)
            if not path.is_dir() or re.fullmatch(r'[1-9][0-9]*', number) is None:
                raise ValueError(f'The {segment} runner has an invalid artifact identity.')
            attempts[int(number)] = path
        if not attempts:
            raise ValueError(f'The {segment} runner has no retained evidence.')
        attempt = max(attempts)
        if selected_attempt is not None and attempt != selected_attempt:
            raise ValueError('Windows segment artifacts came from different workflow attempts.')
        selected_attempt = attempt
        artifact = attempts[attempt]
        audit = json.loads((artifact / 'latest.json').read_text(encoding='utf-8'))
        if (audit['schema_version'] != 1 or audit['status'] != 'PASS'
                or audit['profile'] != 'suite:winapp-partitioned'
                or audit['source'] != {
                    'head_sha': source, 'comparison_base': base,
                    'requested_base': base, 'worktree_dirty': False,
                }):
            raise ValueError(f'The {segment} runner did not pass on this exact source.')
        files = list(artifact.glob('*/winapp-partitioned-report.json'))
        if len(files) != 1:
            raise ValueError(f'The {segment} runner has no unique partition report.')
        parent_report = json.loads(files[0].read_text(encoding='utf-8'))
        parent_proof = parent_report['partition_proof']
        expected = windows_segment_expected_ids(canonical_ids, shards)
        if (parent_report['successful'] is not True
                or parent_proof['complete'] is not True
                or parent_proof['exact_union'] is not True
                or parent_proof['partition_count'] != len(shards)
                or parent_proof.get('windows_segment') != segment
                or parent_report.get('plan_mode') != WINDOWS_QT_SPLIT_PLAN_MODE
                or parent_report.get('canonical_test_ids') != canonical_ids
                or parent_proof['expected_test_ids'] != expected):
            raise ValueError(f'The {segment} runner did not prove its exact scope.')
        observed_wall = max(observed_wall, parent_proof['total_duration_seconds'])
        children = files[0].with_name('winapp-partitioned-report-partitions')
        for index, (shard, process) in enumerate(
            zip(shards, parent_report['partition_processes'], strict=True),
            start=1,
        ):
            selection = children / f'partition-{index}-ids.json'
            child_path = children / f'partition-{index}-report.json'
            child = json.loads(child_path.read_text(encoding='utf-8'))
            if (not validate_child_report(child)
                    or process['partition'] != index
                    or process['expected_test_ids'] != shard
                    or process['observed_test_ids'] != shard
                    or json.loads(selection.read_text(encoding='utf-8')) != shard):
                raise ValueError(f'The {segment} runner reported invalid child {index}.')
            reports.append(child)
            processes.append({**process, 'partition': len(processes) + 1})
    return reports, processes, observed_wall


def main(arguments: list[str]) -> int:
    """Run canonical WinApp partitions serially and write one complete report.

    Args:
        arguments (list[str]): Output path, partition count, per-child timeout,
            and optional Linux local integration or hosted Windows evidence mode.
    Returns:
        int: Zero only when the selected full run, Windows segment, or collected
            Windows evidence proves its configured exact coverage and passes.
    """
    if len(arguments) not in (3, 4):
        return 2
    output_path = Path(arguments[0]).expanduser().resolve()
    progress_path = output_path.with_name(
        output_path.name.removesuffix("-report.json") + "-progress.json",
    )
    progress_state: dict[str, object] | None = None
    try:
        partition_count = int(arguments[1])
        child_timeout = int(arguments[2])
        mode = arguments[3] if len(arguments) == 4 else ''
        windows_mode = mode.removeprefix('--windows-') if mode.startswith('--windows-') else ''
        if (mode not in ('', '--windows-first',
                         '--windows-second', '--windows-collect', LINUX_QT_LOCAL_MODE)
                or output_path.exists() or child_timeout < 1):
            return 2
        linux_qt_split = linux_qt_split_enabled(
            os.environ.get(LINUX_QT_SPLIT_ENV), sys.platform,
            os.environ.get('GITHUB_ACTIONS'),
            os.environ.get('PHP_GALLERY_WINAPP_BASELINE_DIR'), windows_mode,
            local_integration=mode == LINUX_QT_LOCAL_MODE,
            partition_count=partition_count,
        )
        if windows_mode and (
            sys.platform != 'win32' or os.environ.get('GITHUB_ACTIONS') != 'true'
            or os.environ.get('PHP_GALLERY_WINAPP_BASELINE_DIR')
        ):
            raise ValueError('Windows distribution requires an ordinary hosted diagnostic.')
        progress_state = {
            "phase": "discovering",
            "last_started_child": {
                "id": "canonical-discovery",
                "kind": "discovery",
                "status": "running",
                "report_file": None,
                "log_file": None,
            },
            "completed_children": [],
        }
        write_progress_snapshot(progress_path, progress_state)
        suite = discover_canonical_suite()
        if unittest.defaultTestLoader.errors:
            details = '\n'.join(unittest.defaultTestLoader.errors)
            raise ValueError('Canonical WinApp discovery failed:\n' + details)
        cases = flatten_suite(suite)
        canonical_ids = [case.id() for case in cases]
        progress_state["phase"] = "partition-planning"
        progress_state["last_started_child"] = {
            "id": "canonical-discovery",
            "kind": "discovery",
            "status": "completed",
            "report_file": None,
            "log_file": None,
        }
        progress_state["canonical_test_count"] = len(canonical_ids)
        write_progress_snapshot(progress_path, progress_state)
        if os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"):
            progress_state["phase"] = "baseline-inventory"
            progress_state["last_started_child"] = {
                "id": "baseline-inventory",
                "kind": "subprocess-group",
                "status": "running",
                "report_file": "winapp-baseline-inventory.json",
                "log_file": None,
            }
            write_progress_snapshot(progress_path, progress_state)
            inventory_snapshot: dict[str, object] = {
                "partition_proof": {
                    "partition_count": 0,
                    "complete": False,
                    "exact_union": False,
                    "expected_test_ids": [],
                    "observed_test_ids": [],
                    "canonical_test_ids": canonical_ids,
                    "total_duration_seconds": 0.0,
                },
                "partition_processes": [],
            }
            verify_baseline_inventory(
                output_path, inventory_snapshot, child_timeout,
                inventory_only=True,
            )
            progress_state["last_started_child"] = {
                "id": "baseline-inventory",
                "kind": "subprocess-group",
                "status": "completed",
                "report_file": "winapp-baseline-inventory.json",
                "log_file": None,
            }
            progress_state["phase"] = "partition-planning"
            write_progress_snapshot(progress_path, progress_state)
        expected_ids = canonical_ids
        shards = partition_test_ids(
            expected_ids, partition_count,
            split_qt_backend=bool(
                os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR")
                or windows_mode or linux_qt_split
            ),
        )
        progress_state["partition_count"] = len(shards)
        progress_state["phase"] = "partition-ready"
        write_progress_snapshot(progress_path, progress_state)
        if windows_mode:
            windows_segments = windows_diagnostic_segments(shards)
            if windows_mode == 'collect':
                progress_state["phase"] = "windows-collection"
                progress_state["last_started_child"] = {
                    "id": "windows-collection",
                    "kind": "provider-artifact-collection",
                    "status": "running",
                    "report_file": output_path.name,
                    "log_file": None,
                }
                write_progress_snapshot(progress_path, progress_state)
                source = os.environ.get('GITHUB_SHA', '')
                base = os.environ.get('PHP_GALLERY_SOURCE_BASE', '')
                evidence = Path(os.environ['PHP_GALLERY_AUDIT_WINAPP_WINDOWS_ARTIFACTS']).resolve(
                    strict=True,
                )
                if (not evidence.is_relative_to(Path.cwd().resolve() / 'cache')
                        or any(re.fullmatch(r'[0-9a-f]{40}', ref) is None
                               for ref in (source, base))):
                    raise ValueError('Windows evidence has no verified source or artifact root.')
                reports, process_records, duration = collect_windows_diagnostic(
                    evidence, source, base, canonical_ids, shards,
                    windows_segments,
                )
                merged, successful = merge_reports(
                    reports, process_records, canonical_ids, duration,
                    canonical_ids=canonical_ids,
                    split_qt_backend=True,
                )
                attach_windows_qt_split_proof(merged, canonical_ids, None)
                write_complete_report(output_path, merged)
                progress_state["phase"] = "complete"
                progress_state["last_started_child"] = {
                    "id": "windows-collection",
                    "kind": "provider-artifact-collection",
                    "status": "completed",
                    "report_file": output_path.name,
                    "log_file": None,
                }
                write_progress_snapshot(progress_path, progress_state)
                return 0 if successful else 1
            shards = windows_segments[windows_mode]
            local_ids = {case for shard in shards for case in shard}
            expected_ids = [case for case in canonical_ids if case in local_ids]
        run_directory = output_path.parent / (output_path.stem + "-partitions")
        run_directory.mkdir(parents=True, exist_ok=False)
        reports: list[AuditReport | None] = []
        process_records: list[PartitionProcess] = []
        started = time.perf_counter()
        for index, shard in enumerate(shards, start=1):
            ids_path = run_directory / f"partition-{index}-ids.json"
            report_path = run_directory / f"partition-{index}-report.json"
            log_path = run_directory / f"partition-{index}.log"
            ids_path.write_text(json.dumps(shard), encoding="utf-8")
            child_progress: dict[str, object] = {
                "id": f"partition-{index}",
                "kind": "partition-child",
                "status": "running",
                "test_count": len(shard),
                "report_file": report_path.name,
                "log_file": log_path.name,
            }
            progress_state["phase"] = "partition-child-running"
            progress_state["last_started_child"] = child_progress
            write_progress_snapshot(progress_path, progress_state)
            command = [
                sys.executable, "-m", "scripts.audit_winapp_report",
                str(report_path), f"--test-ids-file={ids_path}",
            ]
            child_started = time.perf_counter()
            exit_code: int | None = None
            timed_out = False
            with log_path.open("w", encoding="utf-8", errors="replace") as child_log:
                try:
                    completed = subprocess.run(
                        command, stdout=child_log, stderr=subprocess.STDOUT,
                        text=True, timeout=child_timeout, check=False,
                    )
                    exit_code = completed.returncode
                except subprocess.TimeoutExpired:
                    timed_out = True
                    child_log.write("\nChild timed out.\n")
            report: AuditReport | None = None
            report_file_present = report_path.is_file()
            if report_path.is_file():
                try:
                    decoded = json.loads(report_path.read_text(encoding="utf-8"))
                except json.JSONDecodeError:
                    decoded = None
                if validate_child_report(decoded):
                    report = decoded
            reports.append(report)
            observed_shard_ids = (
                [item["id"] for item in report["tests"]] if report else []
            )
            process_records.append({
                "partition": index, "test_count": len(shard),
                "exit_code": exit_code, "timed_out": timed_out,
                "duration_seconds": max(0.0, time.perf_counter() - child_started),
                "report_present": report_file_present,
                "report_valid": report is not None,
                "report_successful": report["successful"] if report else None,
                "coverage_complete": bool(report) and
                observed_shard_ids == shard,
                "expected_test_ids": shard,
                "observed_test_ids": observed_shard_ids,
            })
            child_progress.update({
                "status": "timed_out" if timed_out else "completed",
                "exit_code": exit_code,
                "report_present": report_file_present,
                "report_valid": report is not None,
                "coverage_complete": bool(report)
                and observed_shard_ids == shard,
            })
            progress_state["last_started_child"] = child_progress
            progress_state["completed_children"] = [
                *progress_state.get("completed_children", []),
                dict(child_progress),
            ]
            progress_state["phase"] = "partition-child-complete"
            write_progress_snapshot(progress_path, progress_state)
            print(json.dumps(process_records[-1], sort_keys=True), file=sys.stderr)
        duration = max(0.0, time.perf_counter() - started)
        merged, successful = merge_reports(
            reports, process_records, expected_ids, duration,
            canonical_ids=canonical_ids,
            split_qt_backend=bool(
                os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR")
                or windows_mode or linux_qt_split
            ),
        )
        attach_baseline_canonical_ids(merged, canonical_ids)
        if windows_mode in ('first', 'second'):
            attach_windows_qt_split_proof(merged, canonical_ids, windows_mode)
        merged["partition_processes"] = process_records
        if not windows_mode and not os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"):
            if linux_qt_split:
                attach_linux_qt_split_proof(merged, canonical_ids)
            else:
                attach_portable_whole_class_proof(merged, canonical_ids)
        write_complete_report(output_path, merged)
        progress_state["phase"] = "aggregate-report-written"
        write_progress_snapshot(progress_path, progress_state)
        if os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"):
            progress_state["phase"] = "baseline-inventory-verification"
            progress_state["last_started_child"] = {
                "id": "baseline-inventory-verification",
                "kind": "subprocess-group",
                "status": "running",
                "report_file": "winapp-baseline-inventory.json",
                "log_file": None,
            }
            write_progress_snapshot(progress_path, progress_state)
        baseline_complete = verify_baseline_inventory(output_path, merged, child_timeout)
        write_complete_report(output_path, merged)
        progress_state["phase"] = "complete"
        if os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"):
            progress_state["last_started_child"] = {
                "id": "baseline-inventory-verification",
                "kind": "subprocess-group",
                "status": "completed",
                "report_file": "winapp-baseline-inventory.json",
                "log_file": None,
            }
        write_progress_snapshot(progress_path, progress_state)
        return 0 if successful and baseline_complete else 1
    except Exception as error:
        if progress_state is not None:
            progress_state["phase"] = "coordinator-error"
            progress_state["error_type"] = type(error).__name__
            last_child = progress_state.get("last_started_child")
            if isinstance(last_child, dict) and last_child.get("status") == "running":
                last_child["status"] = "outcome_unknown"
            try:
                write_progress_snapshot(progress_path, progress_state)
            except OSError:
                pass
        print(
            f"Partitioned WinApp coordinator failed: {type(error).__name__}: {error}",
            file=sys.stderr,
        )
        return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
