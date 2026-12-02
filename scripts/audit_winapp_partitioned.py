#!/usr/bin/env python3
# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: scripts/audit_winapp_partitioned.py
# Module Type: WinApp Audit Coordinator
# Purpose: Run complete WinApp discovery in bounded serial child processes.
# Responsibilities:
#   - Split measured viewer IDs and partition other classes deterministically
#   - Require the complete disjoint test identity union before reporting success
#   - Preserve child reports, process outcomes and elapsed times for the PHP audit
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Coordinate complete WinApp discovery across bounded child processes."""

import json
import math
import os
import subprocess
import sys
import time
import unittest
from collections import OrderedDict
from pathlib import Path
import re
from typing import Literal, TypeAlias, TypeGuard

from scripts.audit_winapp_report import AuditReport
from scripts.audit_winapp_report import PartitionCoverageProof, PartitionProcess
from scripts.audit_winapp_report import (
    VISUAL_PARITY_CLASS_ID, discover_canonical_suite, flatten_suite,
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

# Purpose: Split the measured viewer module across two bounded children.
# Type: int. Units: child processes. Scope: partitioned WinApp.
# Consumers: partition_test_ids(). Rationale: Windows runs 46875760768 and
# 46877731130 independently reached the unchanged child deadline in different
# final viewer cases. Two contiguous, disjoint slices keep each child bounded.
PARTITION_VIEWER_SHARD_COUNT = 2

# Purpose: Identify the only module allowed to span partition children.
# Type: str. Units: unittest module name. Scope: partitioned WinApp.
# Consumers: partition_test_ids(). Rationale: the measured viewer module is
# split by test identity; all other isolated and remainder classes stay whole.
PARTITION_VIEWER_MODULE = "test_native_gallery_viewer"

# Purpose: Identify the only native restart class split by method identity.
# Type: str. Units: canonical unittest class identity. Scope: full WinApp split.
# Consumers: partition_test_ids() and the audited split-membership proof.
# Rationale: run 46889997728 hit 90 seconds after 66.493 seconds in three
# successful Tk journeys. Separate the late/tray paths from retry/lost reply.
PARTITION_WATCHER_RESTART_CLASS = (
    "test_watcher_restart_native.WatcherRestartNativeTests"
)

# Purpose: Keep late Finish and held tray Exit together in the first subgroup.
# Type: tuple[str, ...]. Units: unittest method names. Scope: restart class split.
# Consumers: _watcher_restart_group(). Rationale: retain the exact late recovery
# and held-close evidence under one child while leaving retry/lost IDs together.
PARTITION_WATCHER_RESTART_LATE_METHODS = (
    "test_qt_late_saved_finish_recovers_inside_responsive_shell",
    "test_tk_late_saved_finish_recovers_inside_responsive_shell",
    "test_tk_tray_exit_waits_for_exact_active_upload",
)
PARTITION_WATCHER_RESTART_GROUPS = ('late', 'other')


# Purpose: Isolate measured native classes and the crash-prone Tk shell class.
# Type: tuple[str, ...]. Units: unittest module/class identities.
# Scope: partitioned WinApp. Consumers: partition_test_ids().
# Rationale: the two filesystem cohorts and real-session preload benchmark each
# approach the existing child deadline and must not share another slow owner.
# The durable dense-return case has the same filesystem cost and its own class.
# Paired native visual captures keep their existing child deadline. The real
# Tk centered-panel focus test repeatedly segfaulted Linux/Xvfb partitions 7
# in hosted runs 310 and 8621, losing 537 otherwise-discovered identities;
# isolating its class gives it a fresh Tcl/Tk process without removing focus.
# Windows runs 46786222307 and its retry timed out in the remainder child while
# WatcherRestartNativeTests was still running. A completed Windows profile
# measured the whole class at 39.27 seconds; isolating it leaves three balanced
# remainder buckets with cross-run modeled maxima below 77 seconds.
PARTITION_ISOLATED_CLASSES = (
    "test_gallery_read_linking.ThumbnailCacheSmallBenchmarkTests",
    "test_gallery_read_linking.ThumbnailCacheLargeBenchmarkTests",
    "test_gallery_preload.GalleryPreloadWorkerTests",
    "test_native_gallery_dense_return.NativeGalleryDenseReturnTests",
    "test_gui_visual_parity.VisualParityTests",
    "test_ui_shell.EmbeddedShellTests",
    PARTITION_WATCHER_RESTART_CLASS,
)


# Purpose: Split only the canonical remainder into four serial child processes.
# Type: int. Units: remainder child processes. Scope: partitioned WinApp.
# Consumers: partition_test_ids(). Rationale: the last remainder child again
# reached the unchanged 90-second cap on Windows after 650 of 726 identities;
# its neighboring children took 70.2 and 78.3 seconds. Four whole-class
# buckets spread measured owner groups without reducing coverage.
PARTITION_REMAINDER_SHARD_COUNT = 4

# Purpose: Keep native viewer and headless benchmark work on one Windows runner.
# Type: int. Units: canonical partitions. Scope: ordinary Windows diagnostics.
# Consumers: windows_diagnostic_segments and the central PHP adapter.
# Rationale: Six puts both viewer slices and four isolated media/benchmark
# children on one runner. The other runner owns the remaining eight groups. Runs
# 46806763111 and 46807958882 reached their 480 s aggregate limit when combined.
WINDOWS_DIAGNOSTIC_FIRST_COUNT = 6

# Purpose: Bind the second runner to the remaining ordinary partition inventory.
# Type: int. Units: canonical partitions. Scope: ordinary Windows diagnostics.
# Consumers: windows_diagnostic_segments and the central PHP adapter.
# Rationale: Eight completes the fourteen canonical children after the first
# six, keeping both runner segments within their existing aggregate deadline.
WINDOWS_DIAGNOSTIC_SECOND_COUNT = 8

# Purpose: Spread costly native, FIFO and I/O owners across the remainder.
# Type: dict[str, int]. Units: equivalent ordinary test cases.
# Scope: remainder class balancing. Consumers: partition_test_ids().
# Rationale: use about one case per 100 ms of measured class time. Windows
# runs 45751101072 and 45751719204 showed these classes taking 6 to 30 seconds,
# and the count-only split exceeded the unchanged 90-second child deadline.
# Run 45781059052 measured about 50 seconds for the real paired windows and
# Czech states together. The full paired visual owner now has a fresh child
# deadline; other measured classes keep their hosted-cost weights.
# The incomplete Watcher integration class includes its remaining cases from
# the complete run. Other classes retain their actual case count.
# Windows run 45805805998 measured 19.8 seconds for the thumbnail session
# class and 11.4 seconds for the clean-source environment check. The same
# remainder partition then reached its unchanged deadline during teardown.
# Tk-only run 45932615592 spent 17.48 seconds across the first 16 recovery
# cases, 12.88 in queue tests, and 18.88 in native localization in the same
# overdue child. Recovery retains an allowance for its last case. The full
# Windows run 45860420889 spent 12.84 seconds on the retry progress case and
# ~24 seconds inside the native Qt cohorts. The complete ordinary suite also
# uses this distribution for its core-only Tk environment.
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
    "test_qt_backend.QtBackendTests": 260,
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
}

# Purpose: Balance the ordinary remainder of the Qt visual-delegated owner.
# Type: dict[str, int]. Units: equivalent ordinary test cases.
# Scope: winapp-partitioned-no-visual. Consumers: partition_nonvisual_test_ids().
# Rationale: run 45991503477 reached the child cap after 35.8 seconds in
# QtBackendTests and 3.8 seconds in the wide viewport class. The 41- and
# 4-second weights completed all nine shards on 45993687942. Its Tk-only job
# showed a different cost profile because it cannot run the Qt cases.
PARTITION_VISUAL_DELEGATED_CLASS_WEIGHTS = {
    **PARTITION_REMAINDER_CLASS_WEIGHTS,
    "test_qt_backend.QtBackendTests": 410,
    "test_qt_backend.QtWidePhotosViewportTests": 40,
}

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


def _watcher_restart_group(method_id: str) -> Literal['late', 'other']:
    """Assign one native Watcher restart method to its only allowed child group.

    Args:
        method_id (str): Method name of a canonical Watcher restart test.
    Returns:
        Literal['late', 'other']: Late recovery and tray exit, or ordinary retry
            and ambiguous upload recovery.
    """
    return 'late' if method_id in PARTITION_WATCHER_RESTART_LATE_METHODS else 'other'


def _canonical_partition_count(isolated_classes: tuple[str, ...]) -> int:
    """Count viewer slices, isolated owners and whole-class remainder buckets.

    Args:
        isolated_classes (tuple[str, ...]): Canonical classes with dedicated children.
    Returns:
        int: The complete child count for this canonical split shape.
    """
    added_restart_groups = (
        len(PARTITION_WATCHER_RESTART_GROUPS) - 1
        if PARTITION_WATCHER_RESTART_CLASS in isolated_classes else 0
    )
    return (len(isolated_classes) + PARTITION_VIEWER_SHARD_COUNT
            + added_restart_groups + PARTITION_REMAINDER_SHARD_COUNT)


def partition_test_ids(
    test_ids: list[str], count: int, *,
    isolated_classes: tuple[str, ...] = PARTITION_ISOLATED_CLASSES,
    class_weights: dict[str, int] = PARTITION_REMAINDER_CLASS_WEIGHTS,
) -> list[list[str]]:
    """Split the viewer module and balance the remaining classes by cost.

    Args:
        test_ids (list[str]): Canonical ordered unittest IDs.
        count (int): Required partition count.
        isolated_classes (tuple[str, ...]): Complete measured-class set to
            isolate when the configured partition shape is available.
        class_weights (dict[str, int]): Case-equivalent cost per measured class
            for this suite. Unlisted classes use their discovered case count.
    Returns:
        list[list[str]]: Disjoint IDs in stable shard order. Viewer IDs use
            two contiguous slices, isolated classes own one shard each except
            the two exact Watcher restart method groups, and the remainder is
            class-preserving.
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
    # The viewer slices and configured isolated classes occupy separate groups.
    # Remainder buckets are class-balanced after the exclusive groups.
    isolation_group_count = _canonical_partition_count(isolated_classes)
    if count != isolation_group_count and len(classes) < count:
        raise ValueError("Canonical inventory has fewer classes than partitions.")
    if count == isolation_group_count:
        viewer_ids: list[str] = []
        benchmark_ids_by_class: dict[str, list[str]] = {
            class_id: [] for class_id in isolated_classes
            if class_id != PARTITION_WATCHER_RESTART_CLASS
        }
        watcher_restart_ids: dict[str, list[str]] = {}
        if PARTITION_WATCHER_RESTART_CLASS in isolated_classes:
            watcher_restart_ids = {group: [] for group in PARTITION_WATCHER_RESTART_GROUPS}
        remaining_ids: list[str] = []
        for test_id in test_ids:
            class_id, _, method_id = test_id.rpartition('.')
            module_name = class_id.rpartition('.')[0]
            if module_name == PARTITION_VIEWER_MODULE:
                viewer_ids.append(test_id)
            elif watcher_restart_ids and class_id == PARTITION_WATCHER_RESTART_CLASS:
                watcher_restart_ids[_watcher_restart_group(method_id)].append(test_id)
            elif class_id in benchmark_ids_by_class:
                benchmark_ids_by_class[class_id].append(test_id)
            else:
                remaining_ids.append(test_id)
        isolated_ids = [
            benchmark_ids_by_class[class_id]
            for class_id in isolated_classes
            if class_id != PARTITION_WATCHER_RESTART_CLASS
        ]
        if (len(viewer_ids) < PARTITION_VIEWER_SHARD_COUNT
                or not all(isolated_ids)
                or not all(watcher_restart_ids.values())
                or not remaining_ids):
            raise ValueError(
                "Canonical inventory cannot fill every isolated group and remainder shard."
            )
        viewer_split, extra_id = divmod(len(viewer_ids), PARTITION_VIEWER_SHARD_COUNT)
        viewer_split += extra_id
        viewer_shards = [
            viewer_ids[:viewer_split], viewer_ids[viewer_split:],
        ]
        remainder_shards = partition_test_ids(
            remaining_ids, PARTITION_REMAINDER_SHARD_COUNT,
            class_weights=class_weights,
        )
        isolated_groups: list[list[str]] = []
        for class_id in isolated_classes:
            if class_id == PARTITION_WATCHER_RESTART_CLASS:
                isolated_groups.extend(watcher_restart_ids.values())
            else:
                isolated_groups.append(benchmark_ids_by_class[class_id])
        shards = [*viewer_shards, *isolated_groups, *remainder_shards]
        return shards

    shards: list[list[str]] = [[] for _ in range(count)]
    weights = [0] * count
    weighted_classes = [
        (max(len(ids), class_weights.get(class_id, 0)), ids)
        for class_id, ids in classes.items()
    ]
    # Stable sort preserves original class discovery order for equal weights.
    for weight, class_tests in sorted(weighted_classes, key=lambda item: -item[0]):
        target = min(range(count), key=lambda index: (weights[index], index))
        shards[target].extend(class_tests)
        weights[target] += weight
    positions = {test_id: index for index, test_id in enumerate(test_ids)}
    return [sorted(shard, key=positions.__getitem__) for shard in shards]


def partition_nonvisual_test_ids(
    test_ids: list[str],
) -> tuple[list[list[str]], list[str]]:
    """Partition canonical IDs except the separately audited visual class.

    Args:
        test_ids (list[str]): Complete standard unittest discovery order.
    Returns:
        tuple[list[list[str]], list[str]]: Twelve ordered ordinary shards and
            the exact delegated visual-class identities. Viewer IDs are split
            into two contiguous children; every other ordinary class stays whole.
    Raises:
        ValueError: Canonical discovery lacks or duplicates the visual class.
    """
    delegated = [
        test_id for test_id in test_ids
        if test_id.rpartition('.')[0] == VISUAL_PARITY_CLASS_ID
    ]
    if not delegated or len(delegated) != len(set(delegated)):
        raise ValueError('Canonical discovery has no unique visual test identities.')
    delegated_set = set(delegated)
    ordinary_ids = [test_id for test_id in test_ids if test_id not in delegated_set]
    ordinary_isolates = tuple(
        class_id for class_id in PARTITION_ISOLATED_CLASSES
        if class_id != VISUAL_PARITY_CLASS_ID
    )
    expected_count = _canonical_partition_count(ordinary_isolates)
    return partition_test_ids(
        ordinary_ids, expected_count, isolated_classes=ordinary_isolates,
        class_weights=PARTITION_VISUAL_DELEGATED_CLASS_WEIGHTS,
    ), delegated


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
) -> tuple[AuditReport, bool]:
    """Merge original child outcomes and independently prove exact test coverage.

    Args:
        reports (list[AuditReport | None]): Child schema-1 reports in shard order.
        processes (list[PartitionProcess]): Actual child process evidence.
        expected_ids (list[str]): Canonical full-discovery test IDs.
        duration (float): Coordinator wall duration in seconds.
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
    class_owners: dict[str, int] = {}
    restart_owners: dict[str, int] = {}
    classes_are_whole = True
    for process in processes:
        for test_id in process["expected_test_ids"]:
            class_id, _, method_id = test_id.rpartition('.')
            if class_id == PARTITION_WATCHER_RESTART_CLASS:
                subgroup = _watcher_restart_group(method_id)
                prior_owner = restart_owners.setdefault(subgroup, process["partition"])
                classes_are_whole = classes_are_whole and prior_owner == process["partition"]
                continue
            prior_owner = class_owners.setdefault(class_id, process["partition"])
            same_owner = prior_owner == process["partition"]
            allowed_viewer_split = (
                class_id.startswith(PARTITION_VIEWER_MODULE + '.')
                and {prior_owner, process["partition"]} == {1, 2}
            )
            classes_are_whole = classes_are_whole and (same_owner or allowed_viewer_split)
    classes_are_whole = (
        classes_are_whole and len(set(restart_owners.values())) == len(restart_owners)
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
    output: Path, report: AuditReport, child_timeout: int,
) -> bool:
    """Compare reported Tk regression outcomes against immutable baseline IDs.

    Args:
        output (Path): Main report location in the central audit directory.
        report (AuditReport): Current complete or failed native partition report.
        child_timeout (int): Existing seconds available to a discovery child.
    Returns:
        bool: True when every baseline test reached the current report, or this
            run has no baseline inventory input.
    Raises:
        RuntimeError: Hosted checkout identity or complete discovery cannot be proved.
    """
    baseline_path = os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR")
    if not baseline_path:
        return True
    expected_base = os.environ.get("PHP_GALLERY_SOURCE_BASE", "")
    expected_source = os.environ.get("ISSUE_445_SHA", "")
    root = Path.cwd().resolve(strict=True)
    baseline = Path(baseline_path).resolve(strict=True)
    if (os.environ.get("GITHUB_ACTIONS") != "true"
            or not baseline.is_relative_to(root / "cache")
            or not expected_base or not expected_source or expected_base == expected_source):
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
    observed_tests = {test["id"]: test for test in report["tests"]}
    missing = sorted(set(baseline_ids) - observed_tests.keys())
    skipped = {
        identity: observed_tests[identity]["reason"] for identity in baseline_ids
        if identity in observed_tests and observed_tests[identity]["status"] == "SKIP"
    }
    proof = {
        "status": "PASS" if not missing else "FAIL",
        "source_sha": expected_source,
        "baseline_sha": expected_base,
        "baseline_test_ids": baseline_ids,
        "missing_baseline_ids": missing,
        "current_skips_among_baseline_ids": skipped,
        "current_test_count": len(observed_tests),
    }
    output.with_name("winapp-baseline-inventory.json").write_text(
        json.dumps(proof, indent=2), encoding="utf-8",
    )
    if missing:
        print(f"Baseline WinApp regression identities absent: {missing}", file=sys.stderr)
    return not missing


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


def collect_windows_diagnostic(
    evidence: Path, source: str, base: str, segments: dict[str, list[list[str]]],
) -> tuple[list[AuditReport | None], list[PartitionProcess], float]:
    """Verify local copies of original child reports from both Windows runners.

    Args:
        evidence (Path): Root of downloaded immutable Actions artifacts.
        source (str): Exact checked-out source commit.
        base (str): Immutable comparison base supplied by the central audit.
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
    reports: list[AuditReport | None] = []
    processes: list[PartitionProcess] = []
    observed_wall = 0.0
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
        artifact = attempts[max(attempts)]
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
        expected = [case for shard in shards for case in shard]
        if (parent_report['successful'] is not True
                or parent_proof['complete'] is not True
                or parent_proof['exact_union'] is not True
                or parent_proof['partition_count'] != len(shards)
                or parent_proof.get('windows_segment') != segment
                or set(parent_proof['expected_test_ids']) != set(expected)):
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
            and optional visual delegation or hosted Windows evidence mode.
    Returns:
        int: Zero only when all complete child reports prove and pass full discovery.
    """
    if len(arguments) not in (3, 4):
        return 2
    output_path = Path(arguments[0]).expanduser().resolve()
    try:
        partition_count = int(arguments[1])
        child_timeout = int(arguments[2])
        mode = arguments[3] if len(arguments) == 4 else ''
        delegate_visual = mode == '--delegate-visual'
        windows_mode = mode.removeprefix('--windows-') if mode.startswith('--windows-') else ''
        if (mode not in ('', '--delegate-visual', '--windows-first',
                         '--windows-second', '--windows-collect')
                or output_path.exists() or child_timeout < 1):
            return 2
        if windows_mode and (
            sys.platform != 'win32' or os.environ.get('GITHUB_ACTIONS') != 'true'
            or os.environ.get('PHP_GALLERY_WINAPP_BASELINE_DIR')
        ):
            raise ValueError('Windows distribution requires an ordinary hosted diagnostic.')
        suite = discover_canonical_suite()
        if unittest.defaultTestLoader.errors:
            details = '\n'.join(unittest.defaultTestLoader.errors)
            raise ValueError('Canonical WinApp discovery failed:\n' + details)
        cases = flatten_suite(suite)
        canonical_ids = [case.id() for case in cases]
        if delegate_visual:
            shards, delegated_ids = partition_nonvisual_test_ids(canonical_ids)
            if len(shards) != partition_count:
                raise ValueError(
                    'The delegated visual partition count does not match policy.'
                )
            delegated_set = set(delegated_ids)
            expected_ids = [test_id for test_id in canonical_ids if test_id not in delegated_set]
        else:
            expected_ids = canonical_ids
            delegated_ids = []
            shards = partition_test_ids(expected_ids, partition_count)
        if windows_mode:
            windows_segments = windows_diagnostic_segments(shards)
            if windows_mode == 'collect':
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
                    evidence, source, base, windows_segments,
                )
                merged, successful = merge_reports(
                    reports, process_records, canonical_ids, duration,
                )
                write_complete_report(output_path, merged)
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
        duration = max(0.0, time.perf_counter() - started)
        merged, successful = merge_reports(
            reports, process_records, expected_ids, duration,
        )
        if delegate_visual:
            merged['partition_proof']['delegated_test_ids'] = delegated_ids
            merged['partition_proof']['canonical_test_ids'] = canonical_ids
        if windows_mode in ('first', 'second'):
            merged['partition_proof']['windows_segment'] = windows_mode
        merged["partition_processes"] = process_records
        write_complete_report(output_path, merged)
        for record in process_records:
            print(json.dumps(record, sort_keys=True), file=sys.stderr)
        baseline_complete = verify_baseline_inventory(output_path, merged, child_timeout)
        return 0 if successful and baseline_complete else 1
    except Exception as error:
        print(
            f"Partitioned WinApp coordinator failed: {type(error).__name__}: {error}",
            file=sys.stderr,
        )
        return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
