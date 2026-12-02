# Project: PHP Gallery
# Module Type: Regression Test
# Purpose: Verify structured per-test reporting for canonical WinApp unittest discovery.
# Responsibilities:
#   - Cover individual unittest outcomes, subtests and fixture errors.
#   - Protect report completeness, uniqueness, counts and native unittest success semantics.
#   - Retain selected-child failure reasons before a timeout can discard its report.
# File: winapp/tests/test_audit_reporting.py
# Repository: https://github.com/klusik/PHP_gallery
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify schema-versioned WinApp audit reports without running the production suite."""

import copy
import io
import json
import os
import sys
import unittest
from tempfile import TemporaryDirectory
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
    PARTITION_VIEWER_MODULE, PARTITION_WATCHER_RESTART_CLASS,
    collect_windows_diagnostic, merge_reports,
    partition_nonvisual_test_ids,
    partition_test_ids, windows_diagnostic_segments,
)
from scripts.audit_winapp_partitioned import validate_child_report
from winapp.tests.native_qt_fixture import NativeQtTestCase


class AuditReportingTests(unittest.TestCase):
    """Protect structured WinApp unittest outcomes and report accounting."""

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
                native_only: bool = False,
                partition_child: bool = False,
            ) -> AuditReport:
                """Record the exact selected-ID witness during suite execution.

                Args:
                    suite (unittest.TestSuite): Selected suite to report.
                    stream (io.TextIOBase): Report progress stream.
                    native_only (bool): Whether the suite is a native diagnostic.
                    partition_child (bool): Whether exact subset progress is enabled.

                Returns:
                    AuditReport: Original structured report for this suite.
                """
                observed_selection_paths.append(
                    os.environ.get(reporting.SELECTED_TEST_IDS_FILE_ENV),
                )
                return original_report_suite(
                    suite, stream, native_only=native_only,
                    partition_child=partition_child,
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

    def test_native_diagnostic_is_explicit_and_preserves_full_discovery(self) -> None:
        """Bind diagnostic reports to their exact selected native fixture.

        Returns:
            None: Defaults keep full discovery, the native flag records its
                narrower pattern, and unrecognized selectors are refused.
        """
        with mock.patch.object(unittest.defaultTestLoader, 'discover') as discover:
            discover_canonical_suite()
            self.assertEqual('test_*.py', discover.call_args.kwargs['pattern'])
            discover_canonical_suite(native_only=True)
            self.assertEqual(
                'test_native_gallery_*.py',
                discover.call_args.kwargs['pattern'],
            )
        # An intentionally empty supplied suite records selection metadata;
        # it still cannot become successful evidence without any actual test.
        report = report_suite(
            unittest.TestSuite(), io.StringIO(), native_only=True,
        )
        self.assertFalse(report['successful'])
        self.assertEqual(
            'test_native_gallery_*.py',
            report['runtime']['suite_settings']['pattern'],
        )
        self.assertEqual(2, main(['unused-output.json', '--other-selection']))
        self.assertEqual(
            2,
            main(['unused-output.json', '--native-only', '--native-only']),
        )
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

    def test_partition_isolates_slow_canonical_groups(self) -> None:
        """Split the viewer module and isolate costly classes.

        Returns:
            None: Fourteen deterministic shards preserve exact disjoint
                coverage, including two viewer slices and two restart groups.
        """
        viewer_ids = [
            'test_native_gallery_viewer.NativeGalleryViewerTests.test_one',
            'test_native_gallery_viewer.NativeGalleryViewerTests.test_two',
            'test_native_gallery_viewer.OtherViewerTests.test_three',
        ]
        small_benchmark_ids = [
            'test_gallery_read_linking.ThumbnailCacheSmallBenchmarkTests.test_four',
        ]
        large_benchmark_ids = [
            'test_gallery_read_linking.ThumbnailCacheLargeBenchmarkTests.test_five',
        ]
        preload_benchmark_ids = [
            'test_gallery_preload.GalleryPreloadWorkerTests.test_six',
            'test_gallery_preload.GalleryPreloadWorkerTests.test_seven',
        ]
        dense_return_ids = [
            'test_native_gallery_dense_return.NativeGalleryDenseReturnTests.test_dense_return',
        ]
        visual_ids = [
            'test_gui_visual_parity.VisualParityTests.test_views',
            'test_gui_visual_parity.VisualParityTests.test_pending_recovery',
        ]
        embedded_shell_ids = [
            'test_ui_shell.EmbeddedShellTests.test_centered_panel_keeps_margins_without_compositing',
        ]
        watcher_restart_ids = [
            'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_late_saved_finish_recovers_inside_responsive_shell',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_late_saved_finish_recovers_inside_responsive_shell',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_tray_exit_waits_for_exact_active_upload',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_lost_reply_retains_exact_head_after_restart',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_saved_retry_finishes_with_zero_interaction',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_lost_reply_retains_exact_head_after_restart',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_tk_saved_retry_finishes_with_zero_interaction',
        ]
        complement_ids = [
            'test_upload.UploadTests.test_eight',
            'test_sync.SyncTests.test_nine',
            'test_upload.UploadTests.test_ten',
            'test_read.ReadTests.test_eleven',
        ]
        weighted_ids = [
            'test_uploader_fifo.UploaderFifoTests.test_receipts',
            'test_localization.NativeLocalizationTests.test_messages',
            'test_import_pause_native.ImportPauseNativeTests.test_pause',
            'test_watcher_continuation.WatcherContinuationTests.test_resume',
        ]
        canonical_ids = (
            viewer_ids + small_benchmark_ids + large_benchmark_ids
            + preload_benchmark_ids + dense_return_ids + visual_ids
            + embedded_shell_ids + watcher_restart_ids
            + complement_ids
        )

        shards = partition_test_ids(canonical_ids + weighted_ids, 14)

        self.assertEqual(viewer_ids[:2], shards[0])
        self.assertEqual(viewer_ids[2:], shards[1])
        self.assertEqual(set(small_benchmark_ids), set(shards[2]))
        self.assertEqual(set(large_benchmark_ids), set(shards[3]))
        self.assertEqual(set(preload_benchmark_ids), set(shards[4]))
        self.assertEqual(set(dense_return_ids), set(shards[5]))
        self.assertEqual(set(visual_ids), set(shards[6]))
        self.assertEqual(set(embedded_shell_ids), set(shards[7]))
        # The first three fixture methods are the late and tray journeys.
        self.assertEqual(watcher_restart_ids[:3], shards[8])
        self.assertEqual(watcher_restart_ids[3:], shards[9])
        self.assertEqual(set(weighted_ids[:1]), set(shards[10]))
        self.assertEqual(set(weighted_ids[1:2]), set(shards[11]))
        self.assertEqual(set(weighted_ids[2:3]), set(shards[12]))
        self.assertEqual(
            set(complement_ids + weighted_ids[3:]), set(shards[13]),
        )
        self.assertEqual(shards, partition_test_ids(canonical_ids + weighted_ids, 14))
        weighted_shards = partition_test_ids(canonical_ids + weighted_ids, 14)
        weighted_owners: set[int] = set()
        for identity in weighted_ids:
            owners = [index for index, shard in enumerate(weighted_shards) if identity in shard]
            self.assertEqual(1, len(owners))
            weighted_owners.update(owners)
        self.assertEqual(len(weighted_ids), len(weighted_owners))
        flattened_ids = [test_id for shard in shards for test_id in shard]
        expected_ids = canonical_ids + weighted_ids
        self.assertEqual(set(expected_ids), set(flattened_ids))
        self.assertEqual(len(expected_ids), len(flattened_ids))
        for class_id in {
            test_id.rpartition('.')[0] for test_id in canonical_ids
        }:
            if class_id.startswith(PARTITION_VIEWER_MODULE + '.'):
                continue
            owners = [
                index for index, shard in enumerate(shards)
                if any(test_id.rpartition('.')[0] == class_id for test_id in shard)
            ]
            self.assertEqual(
                2 if class_id == PARTITION_WATCHER_RESTART_CLASS else 1,
                len(owners),
            )
        incomplete_groups = [
            test_id for test_id in canonical_ids
            if not test_id.startswith((
                'test_native_gallery_viewer.',
                'test_gui_visual_parity.VisualParityTests.',
                'test_ui_shell.EmbeddedShellTests.',
                'test_watcher_restart_native.WatcherRestartNativeTests.',
            ))
        ]
        incomplete_groups.append('test_extra.ExtraTests.test_ten')
        with self.assertRaises(ValueError):
            partition_test_ids(incomplete_groups, 14)

    def test_split_inventory_delegates_only_exact_visual_class_ids(self) -> None:
        """Keep the Windows Qt visual class out of the bounded ordinary run.

        Returns:
            None: Thirteen ordinary shards and one explicit
                delegated class form the exact disjoint canonical inventory.
        """
        canonical_ids = [
            'test_native_gallery_viewer.NativeGalleryViewerTests.test_viewer',
            'test_native_gallery_viewer.NativeGalleryViewerTests.test_catalogue',
            'test_gallery_read_linking.ThumbnailCacheSmallBenchmarkTests.test_small',
            'test_gallery_read_linking.ThumbnailCacheLargeBenchmarkTests.test_large',
            'test_gallery_preload.GalleryPreloadWorkerTests.test_preload',
            'test_native_gallery_dense_return.NativeGalleryDenseReturnTests.test_dense',
            'test_ui_shell.EmbeddedShellTests.test_centered_panel_keeps_margins_without_compositing',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_late_saved_finish_recovers_inside_responsive_shell',
            'test_watcher_restart_native.WatcherRestartNativeTests.test_qt_saved_retry_finishes_with_zero_interaction',
            'test_gui_visual_parity.VisualParityTests.test_photos',
            'test_gui_visual_parity.VisualParityTests.test_watcher',
            'test_upload.UploadTests.test_upload',
            'test_sync.SyncTests.test_sync',
            'test_read.ReadTests.test_read',
            'test_misc.MiscTests.test_misc',
        ]

        shards, delegated = partition_nonvisual_test_ids(canonical_ids)
        ordinary_ids = [test_id for shard in shards for test_id in shard]

        self.assertEqual(13, len(shards))
        self.assertEqual([canonical_ids[0]], shards[0])
        self.assertEqual([canonical_ids[1]], shards[1])
        self.assertEqual(
            [test_id for test_id in canonical_ids
             if test_id.startswith('test_gui_visual_parity.VisualParityTests.')],
            delegated,
        )
        self.assertEqual(
            [test_id for test_id in canonical_ids if test_id not in delegated],
            ordinary_ids,
        )
        self.assertEqual(len(ordinary_ids), len(set(ordinary_ids)))
        self.assertFalse(any(
            test_id.startswith('test_gui_visual_parity.VisualParityTests.')
            for test_id in ordinary_ids
        ))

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
            None: Even a passing runner's report is refused for a changed base.
        """
        source, base, different_base = 'a' * 40, 'b' * 40, 'c' * 40
        with TemporaryDirectory() as folder:
            root = Path(folder)
            artifact = root / f'issue-380-winapp-windows-2025-first-{source}-attempt-1'
            artifact.mkdir()
            (artifact / 'latest.json').write_text(json.dumps({
                'schema_version': 1, 'status': 'PASS',
                'profile': 'suite:winapp-partitioned',
                'source': {
                    'head_sha': source, 'comparison_base': different_base,
                    'requested_base': different_base, 'worktree_dirty': False,
                },
            }), encoding='utf-8')
            with self.assertRaisesRegex(ValueError, 'this exact source'):
                collect_windows_diagnostic(
                    root, source, base,
                    {'first': [['test_fixture.Fixture.test_case']]},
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


if __name__ == "__main__":
    unittest.main()
