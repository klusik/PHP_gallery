# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_redesign.py
# Module Type: Regression Test
# Purpose: Preserve toolkit-free layout persistence regressions from the redesign suite.
# Responsibilities:
#   - Verify persisted window geometry remains bounded and separate from uploads.
# Author: Rudolf Klusal
"""Toolkit-free regression cases for persisted window layout values."""

import json
from pathlib import Path
import tempfile
import unittest

from uploader import ui_layout


class UiLayoutPreferenceTests(unittest.TestCase):
    """Keep desktop geometry preferences bounded and separate from uploads."""

    def test_layout_round_trip_preserves_unrelated_preferences(self) -> None:
        """Persist layout fields atomically without dropping other sections.

        Returns:
            None: Window and Photos fields round-trip beside unrelated values.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ui-layout.json"
            state = ui_layout.ViewLayoutState(1024, 720, 40, 55, "zoomed", 280)
            ui_layout._write_ui_layout(path, state)
            document = json.loads(path.read_text(encoding="utf-8"))
            document["other"] = {"keep": True}
            path.write_text(json.dumps(document), encoding="utf-8")

            updated = ui_layout.ViewLayoutState(
                1100, 760, 60, 65, "normal", 310, 447,
            )
            ui_layout._write_ui_layout(path, updated)

            self.assertEqual(
                updated,
                ui_layout._read_ui_layout(path, (0, 0, 1600, 900), (840, 500)),
            )
            self.assertEqual(
                {"keep": True},
                json.loads(path.read_text(encoding="utf-8"))["other"],
            )
            self.assertEqual(
                447,
                json.loads(path.read_text(encoding="utf-8"))[
                    "photos"]["info_width"],
            )

    def test_legacy_layout_defaults_and_clamps_inspector_width(self) -> None:
        """Default older profiles and bound malformed inspector widths.

        Returns:
            None: Legacy documents use the compact default and oversized values
                clamp to the saved-layout maximum.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ui-layout.json"
            path.write_text(json.dumps({
                "version": 1,
                "window": {"width": 1000, "height": 700, "x": 0, "y": 0},
                "photos": {"tree_width": 210},
            }), encoding="utf-8")
            legacy = ui_layout._read_ui_layout(
                path, (0, 0, 1600, 900), (840, 500),
            )
            document = json.loads(path.read_text(encoding="utf-8"))
            document["photos"]["info_width"] = 9000
            path.write_text(json.dumps(document), encoding="utf-8")
            clamped = ui_layout._read_ui_layout(
                path, (0, 0, 1600, 900), (840, 500),
            )

        self.assertEqual(250, legacy.photos_info_width)
        self.assertEqual(600, clamped.photos_info_width)

    def test_layout_load_clamps_monitor_and_invalid_values(self) -> None:
        """Clamp saved geometry to current bounds and reject booleans as ints.

        Returns:
            None: The result is visible, minimum-sized and within this display.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ui-layout.json"
            path.write_text(json.dumps({
                "version": 1,
                "window": {
                    "width": 99999, "height": 2, "x": -9000, "y": 8000,
                    "state": "fullscreen",
                },
                "photos": {"tree_width": True},
            }), encoding="utf-8")

            state = ui_layout._read_ui_layout(
                path, (-100, 20, 1200, 800), (840, 500),
            )

        self.assertEqual(
            ui_layout.ViewLayoutState(1200, 500, -100, 320, "normal", 210),
            state,
        )
