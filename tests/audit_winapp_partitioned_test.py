# Project: PHP Gallery
# Module Type: Regression Test
# Purpose: Verify schema-specific proof fields and Windows Qt partition plans.
# Responsibilities:
#   - Keep archived schema-one and current marked proof shapes distinct.
#   - Retain canonical identity proofs for baseline-validated schema-two reports.
#   - Ensure portable plans keep Qt whole and Windows plans use exact Qt chunks.
#   - Verify atomic coordinator progress checkpoints survive state replacement.
# File: tests/audit_winapp_partitioned_test.py
# Repository: https://github.com/klusik/PHP_gallery
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Focused schema and plan regressions for the WinApp partition coordinator."""

import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from scripts.audit_winapp_partitioned import (
    QT_BACKEND_SPLIT_CLASS,
    QT_BACKEND_SPLIT_COUNT,
    LINUX_QT_SPLIT_PLAN_MODE,
    WINDOWS_QT_SPLIT_PLAN_MODE,
    attach_baseline_canonical_ids,
    attach_portable_whole_class_proof,
    attach_linux_qt_split_proof,
    attach_windows_qt_split_proof,
    linux_qt_split_enabled,
    partition_test_ids,
    qt_backend_plan_matches,
    split_canonical_ids,
    write_progress_snapshot,
    windows_diagnostic_segments,
    windows_segment_expected_ids,
    windows_segments_match_canonical,
)


class ProgressSnapshotTests(unittest.TestCase):
    """Keep the atomic checkpoint readable across interrupted coordinator phases."""

    def test_progress_snapshot_replaces_prior_state_without_a_partial_file(self) -> None:
        """Persist only the latest JSON-safe state using atomic replacement.

        Returns:
            None: The exact phase and last child survive replacement and the
                temporary write file is not left behind.
        """
        with tempfile.TemporaryDirectory() as temporary_directory:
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
    """Keep portable schema 1 and inventory-backed schema 2 proofs distinct."""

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
        with patch.dict(os.environ, {"PHP_GALLERY_WINAPP_BASELINE_DIR": ""}):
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
        with patch.dict(os.environ, {"PHP_GALLERY_WINAPP_BASELINE_DIR": ""}):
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
        with patch.dict(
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
        self.assertEqual(len(segments["first"]), 6)
        self.assertEqual(len(segments["second"]), 8)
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
        self.assertEqual(
            set(first_segment_discovery_order), set(first_segment_flattened),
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
        with self.assertRaisesRegex(ValueError, "complete canonical partition plan"):
            linux_qt_split_enabled("1", "linux", None, None, "", local_integration=True, partition_count=13)
        for setting, platform, baseline, windows_mode in (
            (None, "linux", None, ""),
            ("1", "win32", None, ""),
            ("1", "linux", "/cache/baseline", ""),
            ("1", "linux", None, "first"),
        ):
            with self.subTest(setting=setting, platform=platform, baseline=baseline, mode=windows_mode):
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
