# Project: PHP Gallery
# Module Type: Regression Test
# Purpose: Verify structured per-test reporting for canonical WinApp unittest discovery.
# Responsibilities:
#   - Cover individual unittest outcomes, subtests and fixture errors.
#   - Protect report completeness, uniqueness, counts and native unittest success semantics.
#   - Retain selected-child failure reasons and the atomic coordinator checkpoint.
#   - Preserve historical proof schemas and exact partition plan ownership.
# File: winapp/tests/test_audit_reporting.py
# Repository: https://github.com/klusik/PHP_gallery
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify schema-versioned WinApp audit reports without running the production suite."""

import copy
import hashlib
import io
import json
import os
import subprocess
import sys
import unittest
from tempfile import TemporaryDirectory
from typing import BinaryIO
from unittest import mock
from pathlib import Path

project_root = Path(__file__).resolve().parents[2]
if str(project_root) not in sys.path:
    sys.path.insert(0, str(project_root))

from scripts.audit_winapp_report import AuditReport, report_suite
from scripts.audit_winapp_report import discover_canonical_suite, flatten_suite, main
from scripts.audit_winapp_report import discover_selected_suite
from scripts import audit_winapp_report as reporting
from scripts.audit_winapp_partitioned import (
    LINUX_QT_SPLIT_PLAN_MODE,
    QT_BACKEND_SPLIT_CLASS,
    QT_BACKEND_SPLIT_COUNT,
    WINDOWS_QT_SPLIT_PLAN_MODE,
    attach_baseline_canonical_ids,
    attach_linux_qt_split_proof,
    attach_portable_whole_class_proof,
    attach_windows_qt_split_proof,
    collect_windows_diagnostic,
    linux_qt_split_enabled,
    merge_reports,
    partition_test_ids,
    qt_backend_plan_matches,
    split_canonical_ids,
    validate_child_report,
    verify_baseline_inventory,
    windows_diagnostic_segments,
    windows_segment_expected_ids,
    windows_segments_match_canonical,
    write_progress_snapshot,
)
from winapp.tests.native_qt_fixture import NativeQtTestCase


class AuditReportingTests(unittest.TestCase):
    """Protect structured WinApp unittest outcomes and report accounting."""

    def test_inventory_only_proof_is_readable_but_never_qualifies_full_report(self) -> None:
        """Retain exact baseline inventory without treating it as full-suite PASS.

        Returns:
            None: Exact source and ID sets are recorded; a snapshot remains
                diagnostic-only and a full report missing success is rejected.
        """
        with TemporaryDirectory() as temporary:
            root = Path(temporary)
            baseline = root / "cache" / "baseline"
            baseline.mkdir(parents=True)
            audit_directory = root / "cache" / "audit"
            audit_directory.mkdir()
            manifest_path = root / "winapp" / "tests" / "retired_test_ids_2.1.2.json"
            manifest_path.parent.mkdir(parents=True)
            manifest_bytes = (
                (project_root / "winapp/tests/retired_test_ids_2.1.2.json")
                .read_bytes().replace(b"\r\n", b"\n").replace(b"\r", b"\n")
            )
            manifest_path.write_bytes(
                manifest_bytes.replace(b"\n", b"\r\n"),
            )
            manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
            kept_id = "test_audit_fixture.AuditFixtureTests.test_kept"
            baseline_ids = sorted([*manifest["retired_test_ids"], kept_id])
            source_sha = "f" * 40
            baseline_sha = "1888993de210d998c9ce11a31b3b2f2064b4df78"
            mocked_runs = [
                mock.Mock(stdout=baseline_sha + "\n"),
                mock.Mock(stdout=source_sha + "\n"),
                mock.Mock(stdout=json.dumps(baseline_ids)),
            ]
            environment = {
                "GITHUB_ACTIONS": "true",
                "PHP_GALLERY_WINAPP_BASELINE_DIR": str(baseline),
                "PHP_GALLERY_WINAPP_BASELINE_SHA": baseline_sha,
                "ISSUE_445_SHA": source_sha,
            }
            report = {
                "partition_proof": {"canonical_test_ids": [kept_id]},
                "partition_processes": [],
            }
            with mock.patch.dict(os.environ, environment, clear=True), \
                    mock.patch("scripts.audit_winapp_partitioned.Path.cwd", return_value=root), \
                    mock.patch(
                        "scripts.audit_winapp_partitioned.subprocess.run",
                        side_effect=mocked_runs,
                    ):
                qualified = verify_baseline_inventory(
                    audit_directory / "report.json", report, 10, inventory_only=True,
                )
                proof = report["baseline_inventory"]
                self.assertFalse(qualified)
                self.assertEqual("INVENTORY_ONLY", proof["status"])
                self.assertEqual(source_sha, report["source_sha"])
                self.assertEqual(baseline_sha, proof["baseline_sha"])
                self.assertEqual(baseline_ids, proof["baseline_test_ids"])
                self.assertEqual([kept_id], proof["current_test_ids"])
                self.assertEqual(manifest["retired_test_ids"], proof["retired_test_ids"])
                self.assertEqual(
                    hashlib.sha256(manifest_bytes).hexdigest(),
                    proof["manifest_sha256"],
                )
                self.assertNotIn("successful", report)
                self.assertTrue((audit_directory / "winapp-baseline-inventory.json").is_file())
                with self.assertRaisesRegex(ValueError, "must include its success outcome"):
                    verify_baseline_inventory(
                        audit_directory / "report.json",
                        {"partition_proof": {"canonical_test_ids": [kept_id]}},
                        10,
                    )

    def test_selected_discovery_loads_only_owned_modules_and_rejects_unknown_ids(self) -> None:
        """Scope child imports while preserving exact requested case identities.

        Returns:
            None: Only selected local modules are discovered in stable order;
                unrelated cases, unsafe names, duplicates and unknown IDs refuse.
        """
        first = mock.Mock(spec=unittest.TestCase)
        first.id.return_value = 'test_alpha.Example.test_first'
        second = mock.Mock(spec=unittest.TestCase)
        second.id.return_value = 'test_beta.Example.test_second'
        unrelated = mock.Mock(spec=unittest.TestCase)
        unrelated.id.return_value = 'test_alpha.Other.test_unselected'
        with mock.patch.object(unittest.defaultTestLoader, 'discover', side_effect=[
            unittest.TestSuite([first, unrelated]), unittest.TestSuite([second]),
        ]) as discover:
            suite = discover_selected_suite([second.id(), first.id()])
        self.assertEqual([first.id(), second.id()], [case.id() for case in flatten_suite(suite)])
        self.assertEqual(['test_alpha.py', 'test_beta.py'],
                         [call.kwargs['pattern'] for call in discover.call_args_list])
        self.assertIn(str(project_root / 'winapp'), sys.path)
        for ids in ([], [first.id(), first.id()], ['../outside.Example.test_one'],
                    ['test_alpha.Missing.test_unknown']):
            with self.subTest(ids=ids), mock.patch.object(
                unittest.defaultTestLoader, 'discover', return_value=unittest.TestSuite([first]),
            ):
                with self.assertRaises(ValueError):
                    discover_selected_suite(ids)

    def test_selected_discovery_reports_module_import_failures(self) -> None:
        """Retain loader diagnostics when selected modules cannot be imported.

        Returns:
            None: The exact missing selected identity and bounded discovery error
                reach the adapter report instead of a generic discovery message.
        """
        loader = unittest.defaultTestLoader
        prior_errors = list(loader.errors)
        loader.errors.clear()
        selected_id = 'test_alpha.Example.test_missing'

        def discover_with_import_error(
            start_dir: str, *, pattern: str,
        ) -> unittest.TestSuite:
            """Model standard loader evidence for a selected-module import error.

            Args:
                start_dir (str): Test directory passed to standard discovery.
                pattern (str): Selected module filename pattern.
            Returns:
                unittest.TestSuite: Empty suite representing the failed import.
            """
            loader.errors.append('Traceback: selected module import failed')
            return unittest.TestSuite()

        try:
            with mock.patch.object(loader, 'discover', side_effect=discover_with_import_error):
                with self.assertRaises(ValueError) as raised:
                    discover_selected_suite([selected_id])
        finally:
            loader.errors[:] = prior_errors
        self.assertIn(selected_id, str(raised.exception))
        self.assertIn('selected module import failed', str(raised.exception))

    def test_selected_cli_keeps_subset_reporting_and_skips_full_child_discovery(self) -> None:
        """Exercise selected-child report publication without unrelated discovery.

        Returns:
            None: The child executes its supplied suite, marks subset evidence,
                writes the exact successful ID and never reloads the full suite.
        """
        case = unittest.FunctionTestCase(lambda: None)
        case.id = lambda: 'test_alpha.Example.test_one'
        with TemporaryDirectory() as directory:
            output = Path(directory) / 'report.json'
            selection = Path(directory) / 'ids.json'
            selection.write_text(json.dumps([case.id()]), encoding='utf-8')
            observed_selection_paths: list[str | None] = []
            original_report_suite = reporting.report_suite

            def observe_report_selection(
                suite: unittest.TestSuite,
                stream: io.TextIOBase,
                *,
                partition_child: bool = False,
            ) -> AuditReport:
                """Record the exact selected-ID witness during suite execution.

                Args:
                    suite (unittest.TestSuite): Selected suite to report.
                    stream (io.TextIOBase): Report progress stream.
                    partition_child (bool): Whether exact subset progress is enabled.

                Returns:
                    AuditReport: Original structured report for this suite.
                """
                observed_selection_paths.append(
                    os.environ.get(reporting.SELECTED_TEST_IDS_FILE_ENV),
                )
                return original_report_suite(
                    suite, stream, partition_child=partition_child,
                )

            with (
                mock.patch.object(reporting, 'discover_selected_suite',
                                  return_value=unittest.TestSuite([case])) as selected,
                mock.patch.object(reporting, 'discover_canonical_suite') as complete,
                mock.patch.object(
                    reporting, 'report_suite', side_effect=observe_report_selection,
                ),
                mock.patch.object(reporting.sys, 'stderr', io.StringIO()),
                mock.patch.dict(
                    reporting.os.environ,
                    {reporting.SELECTED_TEST_IDS_FILE_ENV: 'prior-selection'},
                ),
            ):
                self.assertEqual(0, main([str(output), '--test-ids-file=' + str(selection)]))
                self.assertEqual(
                    [str(selection.resolve())], observed_selection_paths,
                )
                self.assertEqual(
                    'prior-selection',
                    os.environ[reporting.SELECTED_TEST_IDS_FILE_ENV],
                )
            selected.assert_called_once_with([case.id()])
            complete.assert_not_called()
            report = json.loads(output.read_text(encoding='utf-8'))
            self.assertTrue(report['successful'])
            self.assertEqual([case.id()], [row['id'] for row in report['tests']])
            self.assertEqual('selected-id-subset',
                             report['runtime']['suite_settings']['partition_selection'])

    def test_native_qt_delegation_keeps_exact_selected_class_ids(self) -> None:
        """Limit nested Qt execution to validated selected IDs from the class.

        Returns:
            None: Requested cases remain in canonical order and unrelated IDs
                are excluded without coercing identity values.
        """
        class_prefix = (
            f'{NativeQtTestCase.__module__}.{NativeQtTestCase.__qualname__}.'
        )
        first_id = class_prefix + 'test_first'
        second_id = class_prefix + 'test_second'
        other_id = 'test_other.OtherTests.test_unrelated'
        with TemporaryDirectory() as directory:
            selection = Path(directory) / 'ids.json'
            selection.write_text(
                json.dumps([second_id, other_id]), encoding='utf-8',
            )
            with mock.patch.dict(
                os.environ,
                {reporting.SELECTED_TEST_IDS_FILE_ENV: str(selection)},
            ):
                selected = NativeQtTestCase._selected_native_ids(
                    [first_id, second_id],
                )
        self.assertEqual([second_id], selected)

    def test_native_qt_delegation_rejects_noncanonical_class_identity(self) -> None:
        """Reject selected Qt IDs that do not exist in canonical discovery.

        Returns:
            None: A typo or forged class identity cannot broaden child execution.
        """
        class_prefix = (
            f'{NativeQtTestCase.__module__}.{NativeQtTestCase.__qualname__}.'
        )
        with TemporaryDirectory() as directory:
            selection = Path(directory) / 'ids.json'
            selection.write_text(
                json.dumps([class_prefix + 'test_missing']), encoding='utf-8',
            )
            with mock.patch.dict(
                os.environ,
                {reporting.SELECTED_TEST_IDS_FILE_ENV: str(selection)},
            ):
                with self.assertRaises(AssertionError):
                    NativeQtTestCase._selected_native_ids(
                        [class_prefix + 'test_known'],
                    )

    def test_native_qt_delegation_rejects_failed_child_teardown(self) -> None:
        """Refuse a green test row from a child whose class teardown failed.

        Returns:
            None: The parent records the child fixture failure and its exit.
        """
        class TeardownProbe(NativeQtTestCase):
            """Produce real unittest outcomes with and without delegation."""

            @classmethod
            def setUpClass(cls) -> None:
                """Delegate through the ordinary native fixture entry point.

                Returns:
                    None: Only the outer fixture starts a child.
                """
                cls.delegate_native_cases()

            def test_body(self) -> None:
                """Check that the parent never executes the body.

                Returns:
                    None: The child fixture flag is set.
                """
                self.assertEqual(os.environ.get('PHP_GALLERY_NATIVE_QT_FIXTURES'), '1')

            @classmethod
            def tearDownClass(cls) -> None:
                """Fail the native fixture after the body succeeds.

                Returns:
                    None: The outer fixture performs no native teardown.
                """
                if os.environ.get('PHP_GALLERY_NATIVE_QT_FIXTURES') == '1':
                    raise RuntimeError('controlled native teardown failure')

        with mock.patch.dict(os.environ, {'PHP_GALLERY_NATIVE_QT_FIXTURES': '1'}):
            child_report = report_suite(
                unittest.TestSuite([TeardownProbe('test_body')]), io.StringIO(),
                partition_child=True,
            )
        self.assertTrue(validate_child_report(child_report))
        self.assertFalse(child_report['successful'])
        self.assertEqual('PASS', child_report['tests'][0]['status'])
        self.assertEqual('tearDownClass', child_report['fixture_errors'][0]['phase'])

        def finish_child(
            args: list[str], *, cwd: Path, env: dict[str, str], stdout: BinaryIO, stderr: int,
        ) -> mock.Mock:
            """Write the canonical child report and expose its process exit.

            Args:
                args (list[str]): Adapter command with the owned report path.
                cwd (Path): Repository root of the child process.
                env (dict[str, str]): Environment with the native child flag.
                stdout (BinaryIO): Owned log stream that receives the child traceback.
                stderr (int): Child log redirection.
            Returns:
                mock.Mock: Completed process with the native failure exit.
            """
            self.assertEqual(project_root, cwd)
            self.assertEqual('1', env['PHP_GALLERY_NATIVE_QT_FIXTURES'])
            self.assertEqual(subprocess.STDOUT, stderr)
            reporting.write_complete_report(Path(args[3]), child_report)
            stdout.write(child_report['fixture_errors'][0]['reason'].encode('utf-8'))
            return mock.Mock(returncode=1, **{'poll.return_value': 1})

        with mock.patch.dict(os.environ, {'PHP_GALLERY_NATIVE_QT_FIXTURES': '0'}):
            os.environ.pop(reporting.SELECTED_TEST_IDS_FILE_ENV, None)
            with mock.patch('winapp.tests.native_qt_fixture.subprocess.Popen', side_effect=finish_child), \
                    mock.patch('sys.stderr', new_callable=io.StringIO) as stderr:
                parent = report_suite(
                    unittest.TestSuite([TeardownProbe('test_body')]), io.StringIO(),
                )
        self.assertFalse(parent['successful'])
        self.assertEqual([], parent['tests'])
        evidence = parent['fixture_errors'][0]['reason']
        self.assertIn('tearDownClass', evidence)
        self.assertIn('controlled native teardown failure', stderr.getvalue())
        self.assertIn('exit 1', evidence)

    def test_selected_child_progress_is_flushed_without_changing_reports(self) -> None:
        """Emit per-test progress only for selected child execution.

        Returns:
            None: Default reporting stays quiet and both reports retain counts.
        """
        class SampleCase(unittest.TestCase):
            """Supply one deterministic test to both reporting modes."""

            def test_sample(self) -> None:
                """Complete one selected child case successfully.

                Returns:
                    None: The result owner observes one successful case.
                """
                self.assertTrue(True)

        normal_stream = io.StringIO()
        selected_stream = io.StringIO()
        normal = report_suite(
            unittest.defaultTestLoader.loadTestsFromTestCase(SampleCase),
            normal_stream,
        )
        selected = report_suite(
            unittest.defaultTestLoader.loadTestsFromTestCase(SampleCase),
            selected_stream, partition_child=True,
        )
        test_id = normal['tests'][0]['id']
        self.assertNotIn('START ', normal_stream.getvalue())
        self.assertNotIn('END ', normal_stream.getvalue())
        self.assertIn(f'START {test_id}\n', selected_stream.getvalue())
        self.assertRegex(selected_stream.getvalue(),
                         r'END .*\.test_sample PASS [0-9]+\.[0-9]{3}s\n')
        self.assertEqual(normal['counts'], selected['counts'])
        self.assertTrue(normal['successful'])
        self.assertTrue(selected['successful'])

    def test_selected_child_progress_flushes_failure_and_error_reasons(self) -> None:
        """Retain adverse reasons before unittest's final summary is printed.

        Returns:
            None: Selected-child progress includes full failure and error
                details even when unittest's trailing traceback output is absent.
        """
        class FailingCase(unittest.TestCase):
            """Supply one assertion failure and one test error."""

            def test_expected_mismatch(self) -> None:
                """Fail with one fixed reason safe in audit diagnostics.

                Returns:
                    None: The reporter captures the assertion without raising
                        out of the unittest runner.
                """
                self.fail('controlled failure reason')

            def test_unexpected_runtime_error(self) -> None:
                """Raise one fixed exception for selected-child diagnostics.

                Returns:
                    None: The report classifies the callback as an error.
                """
                raise RuntimeError('controlled error reason')

        stream = io.StringIO()
        with mock.patch.object(unittest.TextTestResult, 'printErrors'):
            report = report_suite(
                unittest.defaultTestLoader.loadTestsFromTestCase(FailingCase),
                stream, partition_child=True,
            )
        output = stream.getvalue()
        self.assertFalse(report['successful'])
        self.assertEqual(1, report['counts']['failed'])
        self.assertEqual(1, report['counts']['errors'])
        self.assertRegex(
            output,
            r'END .*\.test_expected_mismatch FAIL [0-9]+\.[0-9]{3}s\n'
            r'Traceback \(most recent call last\):\n',
        )
        self.assertIn('AssertionError: controlled failure reason', output)
        self.assertRegex(
            output,
            r'END .*\.test_unexpected_runtime_error ERROR [0-9]+\.[0-9]{3}s\n'
            r'Traceback \(most recent call last\):\n',
        )
        self.assertIn('RuntimeError: controlled error reason', output)

    def test_canonical_discovery_uses_the_complete_suite_only(self) -> None:
        """Keep the complete supported WinApp suite as the only full selector.

        Returns:
            None: Discovery records the complete pattern and obsolete native
                selection flags are rejected by the adapter.
        """
        with mock.patch.object(unittest.defaultTestLoader, 'discover') as discover:
            discover_canonical_suite()
            self.assertEqual('test_*.py', discover.call_args.kwargs['pattern'])
        report = report_suite(unittest.TestSuite(), io.StringIO())
        self.assertFalse(report['successful'])
        self.assertEqual('test_*.py', report['runtime']['suite_settings']['pattern'])
        self.assertEqual(2, main(['unused-output.json', '--other-selection']))
        self.assertEqual(2, main(['unused-output.json', '--native-only']))
        self.assertEqual(2, main(['unused-output.json', '--test-ids-file=']))
        with self.assertRaises(TypeError):
            flatten_suite(unittest.TestSuite([object()]))

    def test_partition_assignment_keeps_classes_whole_and_is_deterministic(self) -> None:
        """Balance all canonical IDs without splitting test classes.

        Returns:
            None: Exact union, disjointness, class ownership and stable order hold.
        """
        test_ids = [
            'pkg.alpha.Alpha.test_one', 'pkg.alpha.Alpha.test_two',
            'pkg.beta.Beta.test_one', 'pkg.beta.Beta.test_two',
            'pkg.gamma.Gamma.test_one', 'pkg.delta.Delta.test_one',
            'pkg.epsilon.Epsilon.test_one',
        ]
        first = partition_test_ids(test_ids, 2)
        second = partition_test_ids(test_ids, 2)
        self.assertEqual(first, second)
        self.assertEqual(set(test_ids), set(first[0]) | set(first[1]))
        self.assertFalse(set(first[0]) & set(first[1]))
        for class_name in ('Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'):
            matching = [index for index, shard in enumerate(first)
                        if any(f'.{class_name}.' in test_id for test_id in shard)]
            self.assertEqual(1, len(matching))
        fallback = partition_test_ids(test_ids, 4)
        fallback_ids = [test_id for shard in fallback for test_id in shard]
        self.assertEqual(set(test_ids), set(fallback_ids))
        self.assertEqual(len(fallback_ids), len(set(fallback_ids)))
        self.assertEqual(4, len(fallback))
        for class_name in ('Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'):
            matching = [index for index, shard in enumerate(fallback)
                        if any(f'.{class_name}.' in test_id for test_id in shard)]
            self.assertEqual(1, len(matching))
        full_fallback = partition_test_ids(test_ids, 5)
        self.assertEqual(set(test_ids), {
            test_id for shard in full_fallback for test_id in shard
        })
        self.assertEqual(5, len(full_fallback))
        for class_name in ('Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'):
            matching = [index for index, shard in enumerate(full_fallback)
                        if any(f'.{class_name}.' in test_id for test_id in shard)]
            self.assertEqual(1, len(matching))

    def test_partition_splits_qt_backend_into_exact_native_groups(self) -> None:
        """Split only the timed-out Qt class into balanced exact selections.

        Returns:
            None: Eight contiguous Qt selections have unique owners, other
                classes remain whole, and every canonical ID is retained.
        """
        qt_ids = [f'{QT_BACKEND_SPLIT_CLASS}.test_case_{index}' for index in range(17)]
        qt_chunks = split_canonical_ids(qt_ids, QT_BACKEND_SPLIT_COUNT)
        self.assertEqual([3, 2, 2, 2, 2, 2, 2, 2], [len(chunk) for chunk in qt_chunks])
        other_ids = [
            f'test_extra.Class{index}.test_case'
            for index in range(6)
        ]
        test_ids = [*qt_ids, *other_ids]
        shards = partition_test_ids(test_ids, 14, class_weights={})
        flattened = [item for shard in shards for item in shard]
        self.assertEqual(set(test_ids), set(flattened))
        self.assertEqual(len(test_ids), len(set(flattened)))
        actual_qt_chunks = []
        for shard in shards:
            selected = [item for item in shard if item.startswith(QT_BACKEND_SPLIT_CLASS + '.')]
            if selected:
                actual_qt_chunks.append(selected)
        actual_qt_chunks.sort(key=lambda chunk: qt_ids.index(chunk[0]))
        self.assertEqual(qt_chunks, actual_qt_chunks)

        self.assertEqual(QT_BACKEND_SPLIT_COUNT, len(actual_qt_chunks))
        self.assertEqual(shards, partition_test_ids(test_ids, 14, class_weights={}))
        for class_id in {item.rpartition('.')[0] for item in other_ids}:
            owners = [shard for shard in shards if any(
                item.rpartition('.')[0] == class_id for item in shard
            )]
            self.assertEqual(1, len(owners))

    def test_partition_separates_thumbnail_benchmarks_without_dropping_ids(self) -> None:
        """Keep both measured cache workloads in separate required shards.

        Returns:
            None: All 31 selected identities remain required and the two
                expensive benchmark classes have distinct owners.
        """
        benchmark_classes = {
            "test_gallery_read_linking.ThumbnailCacheLargeBenchmarkTests",
            "test_gallery_read_linking.ThumbnailCacheSmallBenchmarkTests",
        }
        benchmark_ids = {
            f"{class_id}.test_indexed_batch_has_constant_directory_work"
            for class_id in benchmark_classes
        }
        test_ids = [
            *sorted(benchmark_ids),
            *[f"test_qt_backend.QtBackendTests.test_case_{index:03d}" for index in range(8)],
            *[
                f"test_fixture_{index:02d}.Fixture{index}.test_case"
                for index in range(21)
            ],
        ]
        shards = partition_test_ids(test_ids, 14)
        flattened = [test_id for shard in shards for test_id in shard]
        self.assertEqual(set(test_ids), set(flattened))
        self.assertEqual(len(test_ids), len(flattened))
        benchmark_owners = {
            index for index, shard in enumerate(shards)
            if set(shard) & benchmark_ids
        }
        self.assertEqual(2, len(benchmark_owners))

    def test_windows_diagnostics_keep_every_partition_in_order(self) -> None:
        """Use the existing Windows children without changing their membership.

        Returns:
            None: The exact fourteen children form disjoint ordered 6/8 segments.
        """
        shards = [
            [f'test_fixture_{index}.Fixture.test_case']
            for index in range(14)
        ]
        segments = windows_diagnostic_segments(shards)
        self.assertEqual(shards, [*segments['first'], *segments['second']])
        self.assertEqual(6, len(segments['first']))
        self.assertEqual(8, len(segments['second']))
        with self.assertRaises(ValueError):
            windows_diagnostic_segments(shards[:-1])

    def test_windows_collection_rejects_another_source_before_reading_children(self) -> None:
        """Require clean source and comparison identities on every runner.

        Returns:
            None: Wrong source/base artifact metadata fails before child reports
                are opened, even when the current 14-shard plan is valid.
        """
        source, wrong_source = 'a' * 40, 'c' * 40
        base, different_base = 'b' * 40, 'd' * 40
        canonical_ids = [
            *(
                f'{QT_BACKEND_SPLIT_CLASS}.test_case_{index}'
                for index in range(QT_BACKEND_SPLIT_COUNT)
            ),
            *(
                f'test_windows_fixture.Class{index}.test_case'
                for index in range(20)
            ),
        ]
        shards = partition_test_ids(
            canonical_ids, 14, class_weights={},
        )
        segments = windows_diagnostic_segments(shards)
        with TemporaryDirectory() as folder:
            root = Path(folder)
            artifact = root / f'issue-380-winapp-windows-2025-first-{source}-attempt-1'
            artifact.mkdir()
            for observed_source, observed_base in (
                (source, different_base),
                (wrong_source, base),
            ):
                with self.subTest(
                    observed_source=observed_source,
                    observed_base=observed_base,
                ):
                    (artifact / 'latest.json').write_text(json.dumps({
                        'schema_version': 1, 'status': 'PASS',
                        'profile': 'suite:winapp-partitioned',
                        'source': {
                            'head_sha': observed_source,
                            'comparison_base': observed_base,
                            'requested_base': observed_base,
                            'worktree_dirty': False,
                        },
                    }), encoding='utf-8')
                    with self.assertRaisesRegex(ValueError, 'this exact source'):
                        collect_windows_diagnostic(
                            root, source, base, canonical_ids, shards, segments,
                        )

    def test_partition_merge_rejects_missing_duplicate_and_unsuccessful_children(self) -> None:
        """Prevent incomplete, duplicated or failed child evidence from passing.

        Returns:
            None: Five real successful reports with the exact ID union qualify.
        """
        class AlphaCase(unittest.TestCase):
            """Provide one passing class for coordinator evidence tests."""

            def test_alpha(self) -> None:
                """Pass one synthetic selected-ID test.

                Returns:
                    None: The synthetic assertion completes successfully.
                """

        class BetaCase(unittest.TestCase):
            """Provide a second passing class for coordinator evidence tests."""

            def test_beta(self) -> None:
                """Pass one synthetic selected-ID test.

                Returns:
                    None: The synthetic assertion completes successfully.
                """

        class GammaCase(unittest.TestCase):
            """Provide a third passing class for coordinator evidence tests."""

            def test_gamma(self) -> None:
                """Pass one synthetic selected-ID test.

                Returns:
                    None: The synthetic assertion completes successfully.
                """

        class DeltaCase(unittest.TestCase):
            """Provide a fourth passing class for coordinator evidence tests."""

            def test_delta(self) -> None:
                """Pass one synthetic selected-ID test.

                Returns:
                    None: The synthetic assertion completes successfully.
                """

        class EpsilonCase(unittest.TestCase):
            """Provide a fifth passing class for coordinator evidence tests."""

            def test_epsilon(self) -> None:
                """Pass one synthetic selected-ID test.

                Returns:
                    None: The synthetic assertion completes successfully.
                """

        reports = [
            report_suite(
                unittest.defaultTestLoader.loadTestsFromTestCase(case_type),
                io.StringIO(), partition_child=True,
            )
            for case_type in (AlphaCase, BetaCase, GammaCase, DeltaCase, EpsilonCase)
        ]
        expected_ids = [test['id'] for report in reports for test in report['tests']]
        self.assertTrue(all(validate_child_report(report) for report in reports))
        bool_schema_version = copy.deepcopy(reports[0])
        bool_schema_version['schema_version'] = True
        self.assertFalse(validate_child_report(bool_schema_version))
        bool_verbosity = copy.deepcopy(reports[0])
        bool_verbosity['runtime']['suite_settings']['verbosity'] = True
        self.assertFalse(validate_child_report(bool_verbosity))
        malformed = copy.deepcopy(reports[0])
        malformed['tests'][0]['duration_seconds'] = float('nan')
        self.assertFalse(validate_child_report(malformed))
        contradictory = copy.deepcopy(reports[0])
        contradictory['tests'][0]['subtests'] = [{
            'id': 'child-failure', 'status': 'FAIL', 'reason': 'Controlled failure.',
        }]
        contradictory['counts']['subtest_failures'] = 1
        self.assertFalse(validate_child_report(contradictory))
        processes = [
            {
                'partition': index, 'test_count': 1, 'exit_code': 0,
                'timed_out': False, 'duration_seconds': 0.1,
                'report_present': True, 'report_valid': True,
                'report_successful': True,
                'coverage_complete': True,
                'expected_test_ids': [report['tests'][0]['id']],
                'observed_test_ids': [report['tests'][0]['id']],
            }
            for index, report in enumerate(reports, start=1)
        ]
        merged, successful = merge_reports(reports, processes, expected_ids, 0.5)
        self.assertTrue(successful)
        self.assertEqual(5, merged['counts']['total'])
        self.assertEqual(
            'test_*.py',
            merged['runtime']['suite_settings']['pattern'],
        )
        self.assertNotIn(
            'partition_selection', merged['runtime']['suite_settings'],
        )
        self.assertTrue(all(
            report['runtime']['suite_settings']['partition_selection']
            == 'selected-id-subset'
            for report in reports
        ))

        missing, complete = merge_reports(
            [reports[0], None, reports[2], reports[3], reports[4]],
            [processes[0], {
                **processes[1], 'exit_code': None, 'timed_out': True,
                'report_present': False, 'report_valid': False,
                'report_successful': None,
                'coverage_complete': False, 'observed_test_ids': [],
            }, processes[2], processes[3], processes[4]],
            expected_ids, 0.5,
        )
        self.assertFalse(complete)
        self.assertFalse(missing['partition_proof']['complete'])
        self.assertNotIn(
            'partition_selection', missing['runtime']['suite_settings'],
        )

        duplicate_report = dict(reports[1])
        duplicate_report['tests'] = list(reports[0]['tests'])
        duplicate_report['counts'] = dict(reports[0]['counts'])
        duplicate_processes = [dict(process) for process in processes]
        duplicate_processes[1]['observed_test_ids'] = expected_ids[:1]
        duplicate_processes[1]['coverage_complete'] = False
        duplicate, duplicate_success = merge_reports(
            [reports[0], duplicate_report, reports[2], reports[3], reports[4]],
            duplicate_processes,
            expected_ids, 0.5,
        )
        self.assertFalse(duplicate_success)
        self.assertNotIn(
            'partition_selection', duplicate['runtime']['suite_settings'],
        )
        self.assertFalse(duplicate_success)
        self.assertFalse(duplicate['partition_proof']['complete'])
        self.assertFalse(duplicate['partition_proof']['exact_union'])
        self.assertEqual(
            [expected_ids[0], expected_ids[0], expected_ids[2], expected_ids[3],
             expected_ids[4]],
            [test['id'] for test in duplicate['tests']],
        )
        self.assertEqual(5, duplicate['counts']['total'])

        failed_report = copy.deepcopy(reports[0])
        failed_report['successful'] = False
        failed_report['tests'][0]['status'] = 'FAIL'
        failed_report['tests'][0]['reason'] = 'Controlled assertion failure.'
        failed_report['counts']['passed'] = 0
        failed_report['counts']['failed'] = 1
        self.assertTrue(validate_child_report(failed_report))
        failed_processes = [dict(process) for process in processes]
        failed_processes[0]['exit_code'] = 1
        failed_processes[0]['report_successful'] = False
        failed, complete = merge_reports(
            [failed_report, reports[1], reports[2], reports[3], reports[4]],
            failed_processes, expected_ids, 0.5,
        )
        self.assertFalse(complete)
        self.assertFalse(failed['successful'])

        failed_exit_processes = [dict(process) for process in processes]
        failed_exit_processes[0]['exit_code'] = 9
        failed_exit, complete = merge_reports(
            reports, failed_exit_processes, expected_ids, 0.5,
        )
        self.assertFalse(complete)
        self.assertFalse(failed_exit['successful'])

    def report_case(self, case_type: type[unittest.TestCase]) -> AuditReport:
        """Run one local fixture case through the public structured report seam.

        Args:
            case_type (type[unittest.TestCase]): Locally defined synthetic test class.
        Returns:
            AuditReport: Complete report produced from that one class suite.
        """
        suite = unittest.defaultTestLoader.loadTestsFromTestCase(case_type)
        return report_suite(suite, io.StringIO())

    def test_success_and_runtime_are_reported(self) -> None:
        """Record a successful test by its canonical identity and runtime profile.

        Returns:
            None: The assertions verify the success record and runtime metadata.
        """
        class PassingCase(unittest.TestCase):
            """Supply one successful synthetic test case."""

            def test_pass(self) -> None:
                """Complete without an error.

                Returns:
                    None: The synthetic test succeeds without a value.
                """
                self.assertTrue(True)

        report = self.report_case(PassingCase)
        expected_case = PassingCase("test_pass")
        test = report["tests"][0]
        self.assertEqual(report["schema_version"], 1)
        self.assertTrue(report["successful"])
        self.assertEqual(test["id"], expected_case.id())
        self.assertEqual(test["status"], "PASS")
        self.assertIsNone(test["reason"])
        self.assertGreaterEqual(test["duration_seconds"], 0.0)
        self.assertEqual(report["counts"]["total"], 1)
        self.assertEqual(report["counts"]["passed"], 1)
        self.assertIn("python_version", report["runtime"])
        self.assertIn("python_implementation", report["runtime"])
        self.assertIn("platform", report["runtime"])
        self.assertIn("executable", report["runtime"])

    def test_skip_reason_is_preserved(self) -> None:
        """Preserve the factual reason attached to a normal unittest skip.

        Returns:
            None: The assertions verify named skip status and reason.
        """
        class SkippedCase(unittest.TestCase):
            """Supply one deliberately skipped synthetic test case."""

            def test_skip(self) -> None:
                """Skip with a stable explanatory reason.

                Returns:
                    None: The synthetic test reports a skip instead of returning.
                """
                self.skipTest("controlled skip reason")

        report = self.report_case(SkippedCase)
        self.assertTrue(report["successful"])
        self.assertEqual(report["tests"][0]["status"], "SKIP")
        self.assertEqual(report["tests"][0]["reason"], "controlled skip reason")
        self.assertEqual(report["counts"]["skipped"], 1)

    def test_failure_and_error_have_distinct_outcomes(self) -> None:
        """Separate assertion failures from unexpected exceptions and keep details.

        Returns:
            None: The assertions verify distinct failing and error records.
        """
        class FailedCase(unittest.TestCase):
            """Supply one assertion failure."""

            def test_failure(self) -> None:
                """Raise a regular unittest assertion failure.

                Returns:
                    None: The test fails by raising an assertion exception.
                """
                self.fail("controlled assertion failure")

        class ErroredCase(unittest.TestCase):
            """Supply one unexpected test exception."""

            def test_error(self) -> None:
                """Raise an unexpected exception during the test body.

                Returns:
                    None: The test errors by raising a value exception.
                """
                raise ValueError("controlled test error")

        failure = self.report_case(FailedCase)
        error = self.report_case(ErroredCase)
        self.assertFalse(failure["successful"])
        self.assertEqual(failure["tests"][0]["status"], "FAIL")
        self.assertIn("controlled assertion failure", failure["tests"][0]["reason"])
        self.assertFalse(error["successful"])
        self.assertEqual(error["tests"][0]["status"], "ERROR")
        self.assertIn("controlled test error", error["tests"][0]["reason"])

    def test_subtest_failure_and_skip_are_individual(self) -> None:
        """Report subtest assertion and skip outcomes under their parent test.

        Returns:
            None: The assertions verify individual nested outcomes and counts.
        """
        class SubtestCase(unittest.TestCase):
            """Supply one failing and one skipped subtest."""

            def test_subtests(self) -> None:
                """Exercise distinct failure and skip outcomes in one test.

                Returns:
                    None: The subtests emit their outcomes through unittest callbacks.
                """
                with self.subTest("failure"):
                    self.fail("controlled subtest failure")
                with self.subTest("skip"):
                    self.skipTest("controlled subtest skip")

        report = self.report_case(SubtestCase)
        parent = report["tests"][0]
        self.assertFalse(report["successful"])
        self.assertEqual(parent["status"], "FAIL")
        self.assertEqual([item["status"] for item in parent["subtests"]], ["FAIL", "SKIP"])
        self.assertIn("controlled subtest failure", parent["subtests"][0]["reason"])
        self.assertIn("controlled subtest skip", parent["subtests"][1]["reason"])
        self.assertEqual(report["counts"]["subtest_failures"], 1)
        self.assertEqual(report["counts"]["subtest_skips"], 1)

    def test_class_setup_error_is_separate_fixture_evidence(self) -> None:
        """Retain class setup failures even when no ordinary test starts.

        Returns:
            None: The assertions verify named setup fixture evidence.
        """
        class SetupErrorCase(unittest.TestCase):
            """Supply a failing class-level setup fixture."""

            @classmethod
            def setUpClass(cls) -> None:
                """Raise a controlled error before test methods run.

                Returns:
                    None: Class setup fails before the test body is reached.
                """
                raise RuntimeError("controlled class setup error")

            def test_unreached(self) -> None:
                """Remain unexecuted when class setup fails.

                Returns:
                    None: This body is unreachable after class setup failure.
                """
                self.fail("class setup should prevent this test")

        report = self.report_case(SetupErrorCase)
        self.assertFalse(report["successful"])
        self.assertEqual(report["tests"], [])
        self.assertEqual(report["counts"]["total"], 0)
        self.assertEqual(report["counts"]["fixture_errors"], 1)
        self.assertEqual(report["fixture_errors"][0]["phase"], "setUpClass")
        self.assertIn("controlled class setup error", report["fixture_errors"][0]["reason"])

    def test_teardown_error_is_not_a_pass(self) -> None:
        """Turn a test teardown exception into an explicit ERROR outcome.

        Returns:
            None: The assertions verify teardown failure supersedes body success.
        """
        class TeardownErrorCase(unittest.TestCase):
            """Supply a passing body followed by a failing teardown."""

            def test_body(self) -> None:
                """Complete the body before teardown raises.

                Returns:
                    None: The body succeeds before teardown emits an error.
                """
                self.assertTrue(True)

            def tearDown(self) -> None:
                """Raise a controlled teardown exception.

                Returns:
                    None: Teardown always raises RuntimeError for the report.
                """
                raise RuntimeError("controlled teardown error")

        report = self.report_case(TeardownErrorCase)
        self.assertFalse(report["successful"])
        self.assertEqual(report["tests"][0]["status"], "ERROR")
        self.assertIn("controlled teardown error", report["tests"][0]["reason"])

    def test_teardown_skip_does_not_erase_body_failure(self) -> None:
        """Keep an assertion failure when teardown later reports a skip.

        Returns:
            None: The assertions verify status precedence and both factual reasons.
        """
        class FailureThenSkipCase(unittest.TestCase):
            """Supply a failing body followed by a skipped teardown."""

            def test_body(self) -> None:
                """Fail before teardown reports its independent skip.

                Returns:
                    None: The body emits the primary assertion failure.
                """
                self.fail("controlled body failure")

            def tearDown(self) -> None:
                """Report a skip after the body has already failed.

                Returns:
                    None: Teardown emits the later lower-priority skip outcome.
                """
                self.skipTest("controlled teardown skip")

        report = self.report_case(FailureThenSkipCase)
        test = report["tests"][0]
        self.assertFalse(report["successful"])
        self.assertEqual(test["status"], "FAIL")
        self.assertIn("controlled body failure", test["reason"])
        self.assertIn("controlled teardown skip", test["reason"])

    def test_subtest_error_remains_stronger_than_later_failure(self) -> None:
        """Retain an earlier subtest error and both reasons after a later failure.

        Returns:
            None: The assertions verify severity ordering and reason preservation.
        """
        class ErrorThenFailureCase(unittest.TestCase):
            """Supply an errored subtest followed by an assertion failure."""

            def test_subtests(self) -> None:
                """Emit an unexpected error and then a separate assertion failure.

                Returns:
                    None: Both nested outcomes reach the structured result callback.
                """
                with self.subTest("error child"):
                    raise ValueError("controlled subtest error")
                with self.subTest("failure child"):
                    self.fail("controlled later subtest failure")

        report = self.report_case(ErrorThenFailureCase)
        test = report["tests"][0]
        self.assertFalse(report["successful"])
        self.assertEqual(test["status"], "ERROR")
        self.assertEqual([item["status"] for item in test["subtests"]], ["ERROR", "FAIL"])
        self.assertIn("controlled subtest error", test["reason"])
        self.assertIn("controlled later subtest failure", test["reason"])

    def test_expected_failure_and_unexpected_success_are_explicit(self) -> None:
        """Keep expected failures and unexpected successes distinct from PASS.

        Returns:
            None: The assertions verify both distinct expected-failure outcomes.
        """
        class ExpectedFailureCase(unittest.TestCase):
            """Supply one expected failure accepted by unittest semantics."""

            @unittest.expectedFailure
            def test_expected_failure(self) -> None:
                """Fail in the way this fixture explicitly expects.

                Returns:
                    None: The expected assertion failure is reported distinctly.
                """
                self.fail("controlled expected failure")

        class UnexpectedSuccessCase(unittest.TestCase):
            """Supply one test that violates its expected-failure marker."""

            @unittest.expectedFailure
            def test_unexpected_success(self) -> None:
                """Pass despite the expected-failure marker.

                Returns:
                    None: The unexpected success is reported distinctly.
                """
                self.assertTrue(True)

        expected = self.report_case(ExpectedFailureCase)
        unexpected = self.report_case(UnexpectedSuccessCase)
        self.assertTrue(expected["successful"])
        self.assertEqual(expected["tests"][0]["status"], "EXPECTED_FAILURE")
        self.assertEqual(expected["counts"]["expected_failures"], 1)
        self.assertFalse(unexpected["successful"])
        self.assertEqual(unexpected["tests"][0]["status"], "UNEXPECTED_SUCCESS")
        self.assertEqual(unexpected["counts"]["unexpected_successes"], 1)

    def test_class_teardown_error_is_a_fixture_error(self) -> None:
        """Preserve class teardown errors independently of passing test bodies.

        Returns:
            None: The assertions verify separate class teardown evidence.
        """
        class TeardownClassErrorCase(unittest.TestCase):
            """Supply a passing test followed by a failing class teardown."""

            def test_body(self) -> None:
                """Complete normally before class teardown executes.

                Returns:
                    None: The body succeeds before the fixture error is emitted.
                """
                self.assertTrue(True)

            @classmethod
            def tearDownClass(cls) -> None:
                """Raise a controlled class teardown exception.

                Returns:
                    None: Class teardown always raises RuntimeError for the report.
                """
                raise RuntimeError("controlled class teardown error")

        report = self.report_case(TeardownClassErrorCase)
        self.assertFalse(report["successful"])
        self.assertEqual(report["tests"][0]["status"], "PASS")
        self.assertEqual(report["fixture_errors"][0]["phase"], "tearDownClass")
        self.assertEqual(report["counts"]["errors"], 1)

    def test_duplicate_canonical_identity_cannot_report_success(self) -> None:
        """Reject a complete-looking suite whose cases share one canonical ID.

        Returns:
            None: The assertions verify duplicate identity makes success false.
        """
        class DuplicateIdentityCase(unittest.TestCase):
            """Supply passing tests that intentionally collide by identity."""

            def id(self) -> str:
                """Return the same identity for both synthetic instances.

                Returns:
                    str: The deliberately duplicated canonical identity.
                """
                return "synthetic.duplicate"

            def test_duplicate(self) -> None:
                """Complete successfully while exposing the duplicate identity.

                Returns:
                    None: The synthetic test succeeds with a colliding ID.
                """
                self.assertTrue(True)

        suite = unittest.TestSuite([
            DuplicateIdentityCase("test_duplicate"),
            DuplicateIdentityCase("test_duplicate"),
        ])
        report = report_suite(suite, io.StringIO())
        self.assertFalse(report["successful"])
        self.assertEqual(report["counts"]["total"], 2)
        self.assertEqual([test["id"] for test in report["tests"]], ["synthetic.duplicate"] * 2)

    def test_empty_suite_is_not_successful(self) -> None:
        """Reject an empty discovery result as an unsuccessful adapter report.

        Returns:
            None: The assertion verifies that empty discovery cannot qualify.
        """
        report = report_suite(unittest.TestSuite(), io.StringIO())
        self.assertFalse(report["successful"])
        self.assertEqual(report["counts"]["total"], 0)
        self.assertEqual(report["tests"], [])

    def test_fixture_skip_is_named_separately(self) -> None:
        """Retain a class setup skip as fixture evidence with its reason.

        Returns:
            None: The assertions verify named fixture skip accounting.
        """
        class SetupSkipCase(unittest.TestCase):
            """Supply a deliberately skipped class setup fixture."""

            @classmethod
            def setUpClass(cls) -> None:
                """Skip class execution before any test case starts.

                Returns:
                    None: Setup reports a controlled fixture skip.
                """
                raise unittest.SkipTest("controlled fixture skip")

            def test_unreached(self) -> None:
                """Remain unexecuted after class setup skips.

                Returns:
                    None: This body is unreachable after fixture skip.
                """
                self.fail("class setup skip should prevent this test")

        report = self.report_case(SetupSkipCase)
        self.assertTrue(report["successful"])
        self.assertEqual(report["tests"], [])
        self.assertEqual(report["counts"]["fixture_skips"], 1)
        self.assertEqual(report["fixture_skips"][0]["phase"], "setUpClass")
        self.assertIn("controlled fixture skip", report["fixture_skips"][0]["reason"])

    def test_skipped_subtest_has_named_child_and_parent_skip(self) -> None:
        """Retain a subtest skip while avoiding an inferred parent pass.

        Returns:
            None: The assertions verify both child evidence and parent semantics.
        """
        class SubtestSkipCase(unittest.TestCase):
            """Supply one subtest that terminates the parent outcome as skipped."""

            def test_subtest_skip(self) -> None:
                """Skip one nested test operation.

                Returns:
                    None: The unittest skip callback records nested evidence.
                """
                with self.subTest("controlled child"):
                    self.skipTest("controlled subtest skip")

        report = self.report_case(SubtestSkipCase)
        parent = report["tests"][0]
        self.assertTrue(report["successful"])
        self.assertEqual(parent["status"], "SKIP")
        self.assertIn("did not report parent success", parent["reason"])
        self.assertEqual(parent["subtests"][0]["status"], "SKIP")
        self.assertIn("controlled subtest skip", parent["subtests"][0]["reason"])
        self.assertEqual(report["counts"]["subtest_skips"], 1)

    def test_repeated_subtest_identity_keeps_every_event(self) -> None:
        """Keep repeated canonical subtest labels by adding event ordinals.

        Returns:
            None: The assertions verify distinct identities for repeated outcomes.
        """
        class RepeatedSubtestCase(unittest.TestCase):
            """Supply identical failing subtest descriptions twice."""

            def test_repeated(self) -> None:
                """Emit two failures with the same original subtest identity.

                Returns:
                    None: Both events are retained as distinct report rows.
                """
                for _ in range(2):
                    with self.subTest("same child"):
                        self.fail("repeated subtest failure")

        report = self.report_case(RepeatedSubtestCase)
        children = report["tests"][0]["subtests"]
        self.assertEqual(len(children), 2)
        self.assertNotEqual(children[0]["id"], children[1]["id"])


class ProgressSnapshotTests(unittest.TestCase):
    """Keep the atomic checkpoint readable across interrupted coordinator phases."""

    def test_progress_snapshot_replaces_prior_state_without_a_partial_file(self) -> None:
        """Persist only the latest JSON-safe state using atomic replacement.

        Returns:
            None: The exact phase and last child survive replacement and the
                temporary write file is not left behind.
        """
        with TemporaryDirectory() as temporary_directory:
            path = Path(temporary_directory) / 'winapp-progress.json'
            write_progress_snapshot(path, {
                'phase': 'discovering',
                'last_started_child': {
                    'id': 'canonical-discovery',
                    'status': 'running',
                    'report_file': None,
                    'log_file': None,
                },
                'completed_children': [],
            })
            write_progress_snapshot(path, {
                'phase': 'partition-child-running',
                'last_started_child': {
                    'id': 'partition-3',
                    'status': 'running',
                    'report_file': 'partition-3-report.json',
                    'log_file': 'partition-3.log',
                },
                'completed_children': [
                    {
                        'id': 'partition-2',
                        'status': 'completed',
                        'report_file': 'partition-2-report.json',
                        'log_file': 'partition-2.log',
                    },
                ],
            })
            snapshot = json.loads(path.read_text(encoding='utf-8'))
            self.assertEqual(snapshot['schema_version'], 1)
            self.assertEqual(snapshot['phase'], 'partition-child-running')
            self.assertEqual(snapshot['last_started_child']['id'], 'partition-3')
            self.assertEqual(snapshot['last_started_child']['log_file'], 'partition-3.log')
            self.assertEqual(len(snapshot['completed_children']), 1)
            self.assertFalse(Path(str(path) + '.tmp').exists())


class BaselineCanonicalProofTests(unittest.TestCase):
    """Protect historical report schemas and exact coordinator plan boundaries."""

    def test_portable_schema_one_omits_canonical_inventory_field(self) -> None:
        """Leave the optional baseline inventory field out of portable proof.

        Returns:
            None: Schema one remains valid when no baseline inventory is configured.
        """
        report = {
            "schema_version": 1,
            "partition_proof": {
                "expected_test_ids": ["test_fixture.Case.test_one"],
                "observed_test_ids": ["test_fixture.Case.test_one"],
            },
        }
        with mock.patch.dict(os.environ, {"PHP_GALLERY_WINAPP_BASELINE_DIR": ""}):
            attach_baseline_canonical_ids(
                report, ["test_fixture.Case.test_one"],
            )
        self.assertNotIn("canonical_test_ids", report["partition_proof"])
        self.assertEqual(report["schema_version"], 1)

    def test_current_portable_schema_one_marks_exact_canonical_plan(self) -> None:
        """Mark only the current portable plan while retaining exact ID lists.

        Returns:
            None: The marker and canonical inventory are top-level current-plan
                proof fields, separate from the archived schema-one proof body.
        """
        canonical_ids = [
            "test_fixture.Case.test_one",
            "test_fixture.Case.test_two",
        ]
        report = {
            "schema_version": 1,
            "partition_proof": {
                "expected_test_ids": canonical_ids,
                "observed_test_ids": canonical_ids,
            },
        }
        with mock.patch.dict(os.environ, {"PHP_GALLERY_WINAPP_BASELINE_DIR": ""}):
            attach_portable_whole_class_proof(report, canonical_ids)
        self.assertEqual(report["plan_mode"], "portable-whole-class-v1")
        self.assertEqual(report["canonical_test_ids"], canonical_ids)
        self.assertEqual(
            report["partition_proof"]["expected_test_ids"], canonical_ids,
        )
        self.assertEqual(
            report["partition_proof"]["observed_test_ids"], canonical_ids,
        )
        self.assertNotIn("canonical_test_ids", report["partition_proof"])

    def test_configured_inventory_keeps_schema_two_canonical_ids(self) -> None:
        """Bind schema two to the configured canonical baseline inventory.

        Returns:
            None: The exact current canonical IDs remain in the proof.
        """
        canonical_ids = ["test_fixture.Case.test_one"]
        report = {
            "schema_version": 2,
            "partition_proof": {
                "expected_test_ids": canonical_ids,
                "observed_test_ids": canonical_ids,
            },
        }
        with mock.patch.dict(
            os.environ,
            {"PHP_GALLERY_WINAPP_BASELINE_DIR": "/isolated/baseline"},
        ):
            attach_baseline_canonical_ids(report, canonical_ids)
        self.assertEqual(
            report["partition_proof"]["canonical_test_ids"], canonical_ids,
        )
        self.assertEqual(report["schema_version"], 2)

    def test_portable_plan_keeps_qt_class_whole_and_verified_plan_splits_it(self) -> None:
        """Reserve the measured Qt split for matched baseline validation.

        Returns:
            None: Portable IDs retain one Qt owner; baseline mode retains all
                identities across the measured eight-way Qt selection split.
        """
        # Seventeen IDs leave a remainder when split into eight canonical groups.
        qt_ids = [
            f"{QT_BACKEND_SPLIT_CLASS}.test_case_{index}"
            for index in range(17)
        ]
        other_ids = [
            f"test_extra.Class{index}.test_case" for index in range(14)
        ]
        test_ids = [*qt_ids, *other_ids]
        portable = partition_test_ids(
            test_ids, 14, class_weights={}, split_qt_backend=False,
        )
        portable_owners = [
            shard for shard in portable
            if any(item.startswith(QT_BACKEND_SPLIT_CLASS + ".") for item in shard)
        ]
        self.assertEqual(len(portable_owners), 1)
        self.assertEqual(
            set(test_ids), {item for shard in portable for item in shard},
        )

        baseline = partition_test_ids(
            test_ids, 14, class_weights={}, split_qt_backend=True,
        )
        qt_selections = [
            [item for item in shard if item.startswith(QT_BACKEND_SPLIT_CLASS + ".")]
            for shard in baseline
            if any(item.startswith(QT_BACKEND_SPLIT_CLASS + ".") for item in shard)
        ]
        self.assertEqual(len(qt_selections), QT_BACKEND_SPLIT_COUNT)
        self.assertEqual(set(qt_ids), {item for group in qt_selections for item in group})
        self.assertEqual(set(test_ids), {item for shard in baseline for item in shard})

    def test_merge_requires_qt_ownership_for_the_selected_plan(self) -> None:
        """Accept one portable Qt owner and exact eight baseline selections.

        Returns:
            None: The merge gate rejects partial or cross-plan Qt ownership.
        """
        # Seventeen IDs leave a remainder when split into eight canonical groups.
        qt_ids = [
            f"{QT_BACKEND_SPLIT_CLASS}.test_case_{index}"
            for index in range(17)
        ]
        chunks = split_canonical_ids(qt_ids, QT_BACKEND_SPLIT_COUNT)
        self.assertTrue(qt_backend_plan_matches(
            qt_ids, qt_ids, [qt_ids], split_qt_backend=False,
        ))
        self.assertFalse(qt_backend_plan_matches(
            qt_ids, qt_ids, chunks, split_qt_backend=False,
        ))
        self.assertTrue(qt_backend_plan_matches(
            qt_ids, qt_ids, chunks, split_qt_backend=True,
        ))
        self.assertFalse(qt_backend_plan_matches(
            qt_ids, qt_ids, [qt_ids], split_qt_backend=True,
        ))

    def test_windows_segments_use_the_same_canonical_qt_split(self) -> None:
        """Keep both Windows segments bound to the current complete plan.

        Returns:
            None: The exact six/eight segment split preserves all canonical
                IDs and uses only the same eight Qt selections as collection.
        """
        # Seventeen IDs leave a remainder when split into eight canonical groups.
        qt_ids = [
            f"{QT_BACKEND_SPLIT_CLASS}.test_case_{index}"
            for index in range(17)
        ]
        other_ids = [
            f"test_extra.Class{index}.test_case" for index in range(20)
        ]
        canonical_ids = [*qt_ids, *other_ids]
        shards = partition_test_ids(canonical_ids, 14, class_weights={})
        segments = windows_diagnostic_segments(shards)
        self.assertTrue(windows_segments_match_canonical(shards, segments))
        flattened = [
            test_id for segment in segments.values()
            for shard in segment for test_id in shard
        ]
        self.assertEqual(len(flattened), len(set(flattened)))
        self.assertEqual(set(flattened), set(canonical_ids))
        first_segment_flattened = [
            test_id for shard in segments["first"] for test_id in shard
        ]
        first_segment_discovery_order = windows_segment_expected_ids(
            canonical_ids, segments["first"],
        )
        first_segment_ids = set(first_segment_flattened)
        self.assertEqual(
            first_segment_discovery_order,
            [test_id for test_id in canonical_ids if test_id in first_segment_ids],
        )
        self.assertNotEqual(first_segment_flattened, first_segment_discovery_order)
        qt_chunks = [
            [test_id for test_id in shard if test_id.startswith(QT_BACKEND_SPLIT_CLASS + ".")]
            for shard in shards
            if any(test_id.startswith(QT_BACKEND_SPLIT_CLASS + ".") for test_id in shard)
        ]
        self.assertEqual(qt_chunks, split_canonical_ids(qt_ids, QT_BACKEND_SPLIT_COUNT))
        malformed_segments = {
            "first": segments["first"],
            "second": [*segments["second"][:-1], segments["first"][0]],
        }
        self.assertFalse(
            windows_segments_match_canonical(shards, malformed_segments),
        )

        report = {
            "schema_version": 1,
            "partition_proof": {"partition_count": 14},
        }
        attach_windows_qt_split_proof(report, canonical_ids, "second")
        self.assertEqual(report["plan_mode"], WINDOWS_QT_SPLIT_PLAN_MODE)
        self.assertEqual(report["canonical_test_ids"], canonical_ids)
        self.assertEqual(report["partition_proof"]["windows_segment"], "second")
        incomplete = {
            "schema_version": 1,
            "partition_proof": {"partition_count": 14},
        }
        with self.assertRaises(ValueError):
            attach_windows_qt_split_proof(
                incomplete, other_ids, "first",
            )

    def test_linux_local_integration_requires_the_exact_current_split(self) -> None:
        """Admit the local CI display plan without borrowing hosted authority.

        Returns:
            None: Accepts the explicit Linux local mode and rejects other inventory scopes.
        """
        self.assertTrue(linux_qt_split_enabled(
            "1", "linux", None, None, "", local_integration=True,
        ))
        # One missing partition invalidates the fourteen-partition native plan.
        with self.assertRaisesRegex(ValueError, "complete canonical partition plan"):
            linux_qt_split_enabled(
                "1", "linux", None, None, "",
                local_integration=True, partition_count=13,
            )
        for setting, platform, baseline, windows_mode in (
            (None, "linux", None, ""),
            ("1", "win32", None, ""),
            ("1", "linux", "/cache/baseline", ""),
            ("1", "linux", None, "first"),
        ):
            with self.subTest(
                setting=setting, platform=platform, baseline=baseline, mode=windows_mode,
            ):
                with self.assertRaises(ValueError):
                    linux_qt_split_enabled(
                        setting, platform, None, baseline, windows_mode, local_integration=True,
                    )

    def test_linux_qt_split_is_opt_in_and_full_report_only(self) -> None:
        """Enable native Qt chunks only for the exact hosted Linux mode.

        Returns:
            None: Other platforms and baseline/Windows runs stay whole-class;
                the Linux proof carries the exact full canonical inventory.
        """
        self.assertTrue(linux_qt_split_enabled(
            "1", "linux", "true", None, "",
        ))
        self.assertFalse(linux_qt_split_enabled(
            None, "linux", "true", None, "",
        ))
        for setting, platform, hosted, baseline, windows_mode in (
            ("1", "win32", "true", None, ""),
            ("1", "linux", "false", None, ""),
            ("1", "linux", "true", "/cache/baseline", ""),
            ("1", "linux", "true", None, "first"),
        ):
            with self.subTest(
                platform=platform, hosted=hosted,
                baseline=baseline, windows_mode=windows_mode,
            ):
                with self.assertRaises(ValueError):
                    linux_qt_split_enabled(
                        setting, platform, hosted, baseline, windows_mode,
                    )
        with self.assertRaises(ValueError):
            linux_qt_split_enabled("true", "linux", "true", None, "")

        qt_ids = [
            f"{QT_BACKEND_SPLIT_CLASS}.test_case_{index}"
            for index in range(QT_BACKEND_SPLIT_COUNT)
        ]
        canonical_ids = [
            *qt_ids,
            "test_linux_fixture.OtherTests.test_case",
        ]
        report = {
            "schema_version": 1,
            "partition_proof": {"partition_count": 14},
        }
        attach_linux_qt_split_proof(report, canonical_ids)
        self.assertEqual(report["plan_mode"], LINUX_QT_SPLIT_PLAN_MODE)
        self.assertEqual(report["canonical_test_ids"], canonical_ids)
        with self.assertRaises(ValueError):
            attach_linux_qt_split_proof(report, [
                "test_linux_fixture.OtherTests.test_case",
            ])


if __name__ == "__main__":
    unittest.main()
