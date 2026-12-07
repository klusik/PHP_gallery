# Project: PHP Gallery
# Module Type: Regression Test
# Purpose: Verify schema-specific proof fields and portable WinApp partition plans.
# Responsibilities:
#   - Keep archived schema-one and current marked portable proof shapes distinct.
#   - Retain canonical identity proofs for baseline-validated schema-two reports.
#   - Ensure portable partitions keep native Qt classes whole.
# File: tests/audit_winapp_partitioned_test.py
# Repository: https://github.com/klusik/PHP_gallery
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Focused schema and plan regressions for the WinApp partition coordinator."""

import os
import sys
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from scripts.audit_winapp_partitioned import (
    QT_BACKEND_SPLIT_CLASS,
    QT_BACKEND_SPLIT_COUNT,
    attach_baseline_canonical_ids,
    attach_portable_whole_class_proof,
    partition_test_ids,
    qt_backend_plan_matches,
    split_canonical_ids,
)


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


if __name__ == "__main__":
    unittest.main()
