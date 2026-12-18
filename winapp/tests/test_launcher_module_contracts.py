# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_launcher_module_contracts.py
# Module Type: Windows Source Contract Tests
# Purpose: Keep the Qt launcher boundary and executable bootstrap stable.
# Responsibilities: Verify the early bootstrap, supervised Qt route, and removal
#   of the retired desktop runtime from current entrypoints.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Guard the Qt-only WinApp executable and launcher composition boundary."""

import ast
import json
from pathlib import Path
import tempfile
import unittest

from uploader.qt_startup import (
    QT_STARTUP_RESPONSE, _read_startup_document, report_qt_startup,
)

WINAPP_DIR = Path(__file__).resolve().parents[1]


class LauncherModuleContracts(unittest.TestCase):
    """Keep the stable executable facade and Qt startup handshake aligned."""

    def test_executable_is_an_early_bootstrap_and_compatibility_facade(self) -> None:
        """Keep executable definitions in their package owners.

        Returns:
            None: The `.pyw` handles early flags and imports its launcher facade.
        """
        path = WINAPP_DIR / "gallery_watch_upload.pyw"
        source = path.read_text(encoding="utf-8")
        tree = ast.parse(source, filename=str(path))
        definitions = {
            node.name for node in tree.body
            if isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef, ast.ClassDef))
        }
        forbidden = {
            "WatcherApp", "WatcherThread", "ManualUploadThread",
            "ImportPreflightThread", "AIAnalysisWorkerThread", "AIImageAnalyzer",
            "DesktopCapture", "DesktopConfiguration", "main", "run_once",
            "parse_args",
        }
        self.assertTrue(forbidden.isdisjoint(definitions))
        self.assertIn("from uploader.launcher import", source)
        self.assertNotIn("tkinter", source.lower())

    def test_launcher_uses_the_single_qt_startup_route(self) -> None:
        """Keep desktop launch behind the Qt child readiness handshake.

        Returns:
            None: The launcher exposes no toolkit selector or UI fallback.
        """
        launcher = (WINAPP_DIR / "uploader" / "launcher.py").read_text(encoding="utf-8")
        startup = (WINAPP_DIR / "uploader" / "qt_startup.py").read_text(encoding="utf-8")
        self.assertIn("from .qt_startup import", launcher)
        self.assertIn('QT_CHILD_OPTION = "--qt-child"', startup)
        self.assertIn("supervise_qt_startup", launcher)
        self.assertNotIn("--gui-backend", launcher + startup)
        self.assertNotIn("tkinter", launcher.lower() + startup.lower())

    def test_qt_startup_report_writes_the_atomic_readiness_response(self) -> None:
        """Write a response the parent can match to its exact Qt child.

        Returns:
            None: The nonce and ready state are present in the atomically written file.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            report_qt_startup(directory, "child-nonce", "ready")
            expected = {
                "nonce": "child-nonce", "state": "ready", "reason": None,
            }
            response = directory / QT_STARTUP_RESPONSE
            self.assertEqual(expected, json.loads(response.read_text(encoding="utf-8")))
            self.assertEqual(expected, _read_startup_document(response))

    def test_update_helper_uses_qt_for_its_progress_window(self) -> None:
        """Require the installed helper's current UI route to use Qt widgets.

        Returns:
            None: The helper loads its own PySide6 dialog and status controls.
        """
        helper = (WINAPP_DIR / "uploader" / "update_helper.py").read_text(encoding="utf-8")
        progress = (WINAPP_DIR / "uploader" / "qt_update_progress.py").read_text(encoding="utf-8")
        self.assertIn("from PySide6.QtWidgets import QApplication", helper)
        self.assertIn("from uploader.qt_update_progress import UpdateProgressDialog", helper)
        self.assertIn("window = UpdateProgressDialog(force_request.set)", helper)
        widgets = {
            alias.name for node in ast.walk(ast.parse(progress))
            if isinstance(node, ast.ImportFrom) and node.module == "PySide6.QtWidgets"
            for alias in node.names
        }
        self.assertTrue({"QDialog", "QLabel", "QProgressBar", "QPushButton"} <= widgets)
        self.assertIn("class UpdateProgressDialog(QDialog)", progress)
        self.assertNotIn("tkinter", (helper + progress).lower())
        self.assertNotIn("update_ui", (helper + progress).lower())


if __name__ == "__main__":
    unittest.main()
