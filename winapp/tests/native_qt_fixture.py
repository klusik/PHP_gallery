# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/native_qt_fixture.py
# Module Type: Native Qt qualification fixture
# Purpose: Keep native Qt GUI cases on their own platform event-loop owner.
# Responsibilities: Reuse the canonical audit adapter and report its exact case outcomes.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Run native Qt fixture classes in their own canonical audit child."""

import faulthandler
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from threading import enumerate as active_threads, main_thread
import time
from typing import Callable
import unittest

from scripts.audit_winapp_partitioned import validate_child_report
from scripts.audit_winapp_report import SELECTED_TEST_IDS_FILE_ENV, TestReport

# Purpose: Bound the independent Qt class within one canonical audit partition.
# Type: int. Units: seconds. Scope: one QApplication fixture process.
# Consumers: NativeQtTestCase._run_native_child.
# Rationale: 35 retains the established one-process cap under the parent partition.
NATIVE_QT_FIXTURE_SECONDS = 35
# Purpose: Bound the number of native scenes owned by one Windows process.
# Type: int. Units: exact tests. Scope: one Windows Qt fixture process.
# Consumers: NativeQtTestCase._run_native_group. Rationale: Windows run
# 47729298619 spent 34.16 seconds in four completed QtBackend cases within
# one eight-case cohort before the 35-second child bound. Three-case groups
# keep those exact native scenes below the unchanged child deadline; outer
# selected-ID shards bound total class time under the 90-second partition cap.
NATIVE_QT_CASES_PER_DESKTOP_PROCESS = 3
# Purpose: Keep focused Windows widget scenes in independent Qt processes.
# Type: int. Units: exact tests. Scope: focused Windows widget liveness jobs.
# Consumers: NativeQtTestCase._run_native_group. Rationale: Run 46805848233
# stopped at QWidget construction after just two earlier close scenes even
# in a shorter cohort. Each focused Windows widget case needs a fresh wrapper
# graph. Separate jobs retain the original audit and process deadlines.
NATIVE_QT_FOCUSED_WIDGETS_PER_DESKTOP_PROCESS = 1
# Purpose: Keep standard Linux Qt widget suites below the fixture bound.
# Type: int. Units: exact test cases. Scope: one Linux Qt fixture process.
# Consumers: NativeQtTestCase._run_native_group. Rationale: Preserve the
# established grouping for standard Linux qualification runs.
NATIVE_QT_CASES_PER_LINUX_PROCESS = 20
# Purpose: Enable single-case native Qt Linux diagnostic children.
# Type: str. Units: environment variable name. Scope: opted-in Linux audits.
# Consumers: NativeQtTestCase._run_native_group. Rationale: Fresh QApplication
# owners isolate observed native Qt scene teardown faults during diagnosis.
NATIVE_QT_LINUX_SPLIT_ENV = 'PHP_GALLERY_AUDIT_WINAPP_LINUX_QT_SPLIT'
# Purpose: Bound each opted-in Linux native Qt diagnostic child.
# Type: int. Units: exact test cases. Scope: one opted-in Linux child.
# Consumers: NativeQtTestCase._run_native_group. Rationale: One test owns the
# child QApplication from setup through native teardown and process exit.
NATIVE_QT_CASES_PER_LINUX_SPLIT_PROCESS = 1
# Purpose: Limit macOS native Qt scene ownership per process.
# Type: int. Units: exact tests. Scope: one macOS Qt fixture process.
# Consumers: NativeQtTestCase._run_native_group. Rationale: Three cohorts
# reduce the observed post-report stall exposure while preserving every case
# and both existing process deadlines.
NATIVE_QT_CASES_PER_DARWIN_PROCESS = 16
# Purpose: Identify a child that wrote its report but did not exit.
# Type: float. Units: seconds. Scope: native fixture shutdown observation.
# Consumers: _observe_native_shutdown. Rationale: Two seconds leaves time for
# a trace within the unchanged process deadline, including the observed macOS stall.
NATIVE_QT_SHUTDOWN_TRACE_SECONDS = 2.0
# Purpose: Bound Apple sampler startup and capture after its requested interval.
# Type: float. Units: seconds. Scope: one Darwin native child sample.
# Consumers: NativeQtTestCase._run_native_child. Rationale: Five seconds allows
# sampler attach overhead beyond its one-second stack collection while leaving
# time for the existing child deadline to observe orderly process exit.
NATIVE_QT_DARWIN_SAMPLE_TIMEOUT_SECONDS = 5.0
# Purpose: Bound one Apple process stack sample.
# Type: int. Units: seconds. Scope: Darwin native fixture diagnosis.
# Consumers: NativeQtTestCase._run_native_child.
# Rationale: A one-second sample leaves time to enforce the unchanged deadline.
NATIVE_QT_DARWIN_SAMPLE_SECONDS = 1
# Purpose: Bound retained Apple sample output per native child.
# Type: int. Units: bytes. Scope: one Darwin child diagnostic.
# Consumers: NativeQtTestCase._run_native_child.
# Rationale: A short process sample should retain enough stack detail without
# allowing diagnostic output to grow the fixture log without limit.
NATIVE_QT_DARWIN_SAMPLE_LOG_BYTES = 262144
# Purpose: Recheck child report and exit state during final shutdown diagnosis.
# Type: float. Units: seconds. Scope: Darwin native fixture child monitoring.
# Consumers: NativeQtTestCase._run_native_child. Rationale: 50 ms notices a
# late canonical report promptly without adding GUI work to the child.
NATIVE_QT_DARWIN_SAMPLE_POLL_SECONDS = 0.05


def linux_qt_case_isolation_enabled() -> bool:
    """Identify Linux fixture processes that each own one native case.

    Returns:
        bool: The Linux audit selected one QApplication per native case.
    """
    return sys.platform == 'linux' and os.environ.get(NATIVE_QT_LINUX_SPLIT_ENV) == '1'


def _observe_native_shutdown() -> None:
    """Trace any child still alive after its native test cleanup completes.

    Returns:
        None: Reports remaining non-daemon thread types and schedules a traceback
            without changing normal exit or the hard parent deadline.
    """
    workers = tuple(type(thread).__name__ for thread in active_threads()
                    if thread is not main_thread() and not thread.daemon)
    print(f'Native Qt cleanup finished; remaining non-daemon threads: {workers!r}',
          file=sys.stderr, flush=True)
    faulthandler.dump_traceback_later(
        NATIVE_QT_SHUTDOWN_TRACE_SECONDS, file=sys.stderr,
    )


class NativeQtTestCase(unittest.TestCase):
    """Preserve test IDs while isolating each native event-loop owner."""

    _native_report: dict[str, TestReport] | None = None

    @classmethod
    def delegate_native_cases(cls) -> bool:
        """Run the fixture's exact native case set outside the current process.

        Returns:
            bool: True in the parent after collecting real results. The native
                child returns False and initializes its own QApplication.
        """
        if os.environ.get('PHP_GALLERY_NATIVE_QT_FIXTURES') == '1':
            cls.addClassCleanup(_observe_native_shutdown)
            return False
        cls._native_report = cls._run_native_group()
        return True

    @classmethod
    def _run_native_group(cls) -> dict[str, TestReport]:
        """Use the canonical adapter for the class's exact native test inventory.

        Returns:
            dict[str, TestReport]: Validated exact outcomes indexed by test ID.
        Raises:
            AssertionError: A child crashed, exceeded its time budget or reported
                incomplete coverage.
        """
        canonical_ids = [
            case.id()
            for case in unittest.defaultTestLoader.loadTestsFromTestCase(cls)
        ]
        ids = cls._selected_native_ids(canonical_ids)
        if sys.platform == 'darwin':
            cohort_size = NATIVE_QT_CASES_PER_DARWIN_PROCESS
        elif sys.platform == 'win32':
            partition = os.environ.get('PHP_GALLERY_WATCH_LIVENESS_PARTITION')
            cohort_size = (
                NATIVE_QT_FOCUSED_WIDGETS_PER_DESKTOP_PROCESS
                if partition in ('qt-first', 'qt-second')
                else NATIVE_QT_CASES_PER_DESKTOP_PROCESS
            )
        elif sys.platform == 'linux':
            cohort_size = (
                NATIVE_QT_CASES_PER_LINUX_SPLIT_PROCESS
                if linux_qt_case_isolation_enabled()
                else NATIVE_QT_CASES_PER_LINUX_PROCESS
            )
        else:
            return cls._run_native_child(ids)
        if len(ids) <= cohort_size:
            return cls._run_native_child(ids)
        reports: dict[str, TestReport] = {}
        for start in range(0, len(ids), cohort_size):
            cases = ids[start:start + cohort_size]
            reports.update(cls._run_native_child(cases))
        return reports

    @classmethod
    def _selected_native_ids(cls, canonical_ids: list[str]) -> list[str]:
        """Keep a delegated Qt child within its validated parent selection.

        Args:
            canonical_ids (list[str]): IDs discovered by unittest for this class.

        Returns:
            list[str]: Exact requested IDs in canonical class order, or the full
                canonical list when the audit is running complete discovery.

        Raises:
            AssertionError: The selected-ID witness is malformed, duplicated,
                or requests a non-canonical case from this class.
        """
        selection_path = os.environ.get(SELECTED_TEST_IDS_FILE_ENV)
        if selection_path is None:
            return canonical_ids
        try:
            requested = json.loads(
                Path(selection_path).read_text(encoding='utf-8'),
            )
        except (OSError, json.JSONDecodeError) as error:
            raise AssertionError(
                f'Native Qt selection witness is unreadable: {type(error).__name__}.'
            ) from error
        if (not isinstance(requested, list)
                or not all(isinstance(test_id, str) for test_id in requested)
                or len(requested) != len(set(requested))):
            raise AssertionError('Native Qt selection witness is not a unique string list.')
        class_prefix = f'{cls.__module__}.{cls.__qualname__}.'
        requested_for_class = [
            test_id for test_id in requested
            if test_id.startswith(class_prefix)
        ]
        canonical_set = set(canonical_ids)
        if (not requested_for_class
                or any(test_id not in canonical_set for test_id in requested_for_class)):
            raise AssertionError(
                'Native Qt selection witness does not match canonical class IDs.'
            )
        requested_set = set(requested_for_class)
        return [test_id for test_id in canonical_ids if test_id in requested_set]

    @classmethod
    def _run_native_child(cls, ids: list[str]) -> dict[str, TestReport]:
        """Run one Qt-owned process with the selected canonical IDs.

        Args:
            ids (list[str]): Original uninterrupted segment of class case IDs.
        Returns:
            dict[str, TestReport]: Complete exact outcomes indexed by test ID.
        Raises:
            AssertionError: The child failed its process or evidence contract.
            RuntimeError: The child reported a class or module fixture outcome
                that the parent cannot represent as individual cases.
        """
        environment = dict(
            os.environ, PHP_GALLERY_NATIVE_QT_FIXTURES='1', PYTHONFAULTHANDLER='1',
        )
        root = Path(__file__).resolve().parents[2]
        with tempfile.TemporaryDirectory() as folder, tempfile.TemporaryFile(mode='w+b') as log:
            ids_path = Path(folder) / 'ids.json'
            result_path = Path(folder) / 'results.json'
            sample_path = Path(folder) / 'native-qt.sample.txt'
            ids_path.write_text(json.dumps(ids), encoding='utf-8')
            child = None
            timed_out = False
            sample_error = None
            # A native helper can inherit the output handle. The temporary
            # stream is independent of both pipe EOF and the report directory.
            try:
                child = subprocess.Popen(
                    [sys.executable, '-m', 'scripts.audit_winapp_report', str(result_path),
                     f'--test-ids-file={ids_path}'],
                    cwd=root, env=environment, stdout=log, stderr=subprocess.STDOUT,
                )
                deadline = time.monotonic() + NATIVE_QT_FIXTURE_SECONDS
                if sys.platform == 'darwin':
                    report_observed_at = None
                    sampled = False
                    while child.poll() is None and time.monotonic() < deadline:
                        observed_at = time.monotonic()
                        if result_path.is_file() and report_observed_at is None:
                            report_observed_at = observed_at
                        if (not sampled and report_observed_at is not None
                                and observed_at - report_observed_at
                                >= NATIVE_QT_SHUTDOWN_TRACE_SECONDS):
                            sampled = True
                            remaining = max(0.0, deadline - time.monotonic())
                            try:
                                subprocess.run(
                                    ['/usr/bin/sample', str(child.pid),
                                     str(NATIVE_QT_DARWIN_SAMPLE_SECONDS),
                                     '-file', str(sample_path)],
                                    timeout=min(
                                        NATIVE_QT_DARWIN_SAMPLE_TIMEOUT_SECONDS,
                                        remaining,
                                    ),
                                    check=True, stdout=subprocess.DEVNULL,
                                    stderr=subprocess.DEVNULL,
                                )
                            except (OSError, subprocess.SubprocessError) as error:
                                sample_error = type(error).__name__
                            if not sample_path.is_file() and sample_error is None:
                                sample_error = 'OutputMissing'
                            continue
                        remaining = max(0.0, deadline - time.monotonic())
                        time.sleep(min(
                            NATIVE_QT_DARWIN_SAMPLE_POLL_SECONDS,
                            max(0.0, remaining),
                        ))
                if child.poll() is None:
                    try:
                        child.wait(timeout=max(0.0, deadline - time.monotonic()))
                    except subprocess.TimeoutExpired:
                        timed_out = True
            finally:
                if child is not None and child.poll() is None:
                    child.kill()
                    child.wait()
            log.seek(0)
            output = log.read().decode('utf-8', errors='replace')
            if sample_path.is_file():
                with sample_path.open('rb') as sample_log:
                    output += '\n' + sample_log.read(NATIVE_QT_DARWIN_SAMPLE_LOG_BYTES).decode(
                        'utf-8', errors='replace',
                    )
                    if sample_log.read(1):
                        output += '\n[Apple sample output truncated]\n'
            if sample_error is not None:
                output += f'\n[Apple sample unavailable: {sample_error}]\n'
            if child is None or timed_out:
                last_case = 'no case started'
                own_cases = set(ids)
                finished: set[str] = set()
                case_seconds = 0.0
                for line in output.splitlines():
                    fields = line.split()
                    if len(fields) >= 2 and fields[0] in ('START', 'END') and fields[1] in own_cases:
                        last_case = f'{fields[0]} {fields[1]}'
                        if fields[0] == 'END' and fields[1] not in finished:
                            finished.add(fields[1])
                            if len(fields) >= 4:
                                try:
                                    case_seconds += float(fields[3].removesuffix('s'))
                                except ValueError:
                                    pass  # A truncated progress line still identifies the case.
                report_timing = (
                    f'{max(0.0, time.time() - result_path.stat().st_mtime):.2f}s before the timeout'
                    if result_path.is_file() else 'not written'
                )
                _earlier, marker, shutdown = output.rpartition('Native Qt cleanup finished;')
                if marker:
                    print(marker + shutdown, file=sys.stderr, end='')
                raise AssertionError(
                    f'Native Qt fixture exceeded {NATIVE_QT_FIXTURE_SECONDS} seconds '
                    f'with last observed case {last_case}. '
                    f'Completed {len(finished)}/{len(ids)} in {case_seconds:.2f}s of case time; '
                    f'report {report_timing}.',
                )
            print(output, file=sys.stderr, end='')
            if child.returncode not in (0, 1) or not result_path.is_file():
                raise AssertionError(f'Native Qt fixture process exited with {child.returncode}.')
            report = json.loads(result_path.read_text(encoding='utf-8'))
            if not validate_child_report(report):
                raise AssertionError('Native Qt fixture process did not provide a valid report.')
            if report['successful'] != (child.returncode == 0):
                raise AssertionError(f'Native Qt fixture report disagrees with process exit {child.returncode}.')
            # Class and module outcomes have no row to replay in the parent.
            fixture_outcomes = report['fixture_errors'] or report['fixture_skips']
            if fixture_outcomes:
                # The child output above retains the original traceback.
                fixture_id = fixture_outcomes[0]['id']
                raise RuntimeError(
                    f'Native Qt fixture {fixture_id} cannot be replayed '
                    f'(exit {child.returncode}). See child output.',
                )
            if [row['id'] for row in report['tests']] != ids:
                raise AssertionError('Native Qt fixture process did not report the exact test inventory.')
            return {row['id']: row for row in report['tests']}

    def _callTestMethod(self, method: Callable[[], None]) -> None:
        """Keep native results visible to the central partition coordinator.

        Args:
            method (Callable[[], None]): Current canonical test method.
        Returns:
            None: Runs the body inside the child or projects its status in the parent.
        """
        if self._native_report is None:
            super()._callTestMethod(method)
            return
        row = self._native_report[self.id()]
        if row['status'] == 'SKIP':
            self.skipTest(row['reason'] or 'Native Qt fixture skipped.')
        if row['status'] == 'ERROR':
            raise RuntimeError(row['reason'] or 'Native Qt fixture test errored.')
        if row['status'] != 'PASS':
            self.fail(row['reason'] or row['status'])
