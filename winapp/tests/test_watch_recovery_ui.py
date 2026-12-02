# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watch_recovery_ui.py
# Module Type: Regression Test
# Purpose: Verify localized Watcher recovery and Finish UI behavior/layout.
# Responsibilities:
#   - Require explicit receipt semantics in every supported locale.
#   - Keep cancellation and skip copy distinct and source-preserving.
#   - Exercise native desktop/narrow review states when the display is required.
#   - Capture the actual Finish progress escape action at desktop and narrow sizes.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Check recovery wording and render the native Watcher recovery dialog."""

import base64
import gc
import hashlib
import http.server
import io
import json
import queue
import os
import socket
import string
import sys
import tempfile
import threading
import time
import unittest
from unittest import mock
import ctypes
from ctypes import wintypes
from dataclasses import dataclass, replace
from math import nextafter
from pathlib import Path
from typing import Callable
import tkinter as tk
from tkinter import ttk
from types import SimpleNamespace

from PIL import Image, ImageGrab
from uploader.watcher.recovery_ui import WatchRecoveryReviewDialog
from uploader import linking as app_linking
from uploader.linked_upload import LinkedUploadTarget, UploadPipelineLease
from uploader.linking.core import LinkingError
from uploader.watcher import state as watcher_state
from uploader.watcher.ui import app as watcher_app
from uploader.watcher.workers import watcher as watcher_worker
from uploader.watcher.health import WatchHealthFacts, project_watch_health
from uploader.flight_ui import FlightUI
from uploader.flight_workflow import FlightProgress
from uploader.watcher.queue import observe_watch_source
from uploader.ui_theme import configure_theme

from uploader.flight_report_translations import (
    _WATCH_RECOVERY_LABELS,
    recovery_text,
    tr,
)

# Purpose: Require visible evidence images to include real window content.
# Type: int. Units: distinct RGB colors. Scope: native progress screenshot check.
# Consumers: capture_force_finish_window. Rationale: A varied rendered UI cannot be a blank/console capture.
FORCE_FINISH_SCREENSHOT_COLOR_MINIMUM = 6

QA_DIR = os.environ.get("PHP_GALLERY_WATCH_RECOVERY_QA_DIR", "")
REQUIRE_TK = os.environ.get("PHP_GALLERY_REQUIRE_WATCH_RECOVERY_TK") == "1"
# Purpose: Select the actual top-level HWND for native Windows screenshots.
# Type: int. Units: Win32 ancestor constant. Scope: recovery UI screenshot capture.
# Consumers: native_capture_handle. Rationale: GA_ROOT excludes Tk child-widget handles.
WIN32_GA_ROOT = 2
# Purpose: Identify the fixture image rendered in the local evidence panel.
# Type: tuple[int, int, int]. Units: RGB color channels. Scope: screenshot evidence.
# Consumers: WatchRecoveryNativeUiTests.capture. Rationale: The cyan image proves the captured window is the dialog.
LOCAL_PREVIEW_MARKER = (34, 170, 204)
# Purpose: Identify the fixture image rendered in the remote evidence panel.
# Type: tuple[int, int, int]. Units: RGB color channels. Scope: screenshot evidence.
# Consumers: WatchRecoveryNativeUiTests.capture. Rationale: The blue image proves the captured window is the dialog.
REMOTE_PREVIEW_MARKER = (32, 64, 160)
# Purpose: Allow minimal color conversion variation in the native screenshot.
# Type: int. Units: RGB channel steps. Scope: screenshot marker assertion.
# Consumers: WatchRecoveryNativeUiTests.capture. Rationale: Two channel steps tolerate platform capture rounding.
PREVIEW_MARKER_TOLERANCE = 2
# Purpose: Bound asynchronous UI fixture completion without hanging native CI.
# Type: float. Units: seconds. Scope: recovery UI tests.
# Consumers: native preview and decision waits. Rationale: Two seconds allows scheduling but keeps failures actionable.
UI_ASYNC_WAIT_SECONDS = 2.0
# Purpose: Bound the final configure event after the narrow resize.
# Type: float. Units: seconds. Scope: responsive native UI fixture.
# Consumers: narrow-window screenshot capture. Rationale: One second allows Tk geometry negotiation.
NARROW_RESIZE_WAIT_SECONDS = 1.0
# Purpose: Let Tk poll queued worker results between fixture assertions.
# Type: float. Units: seconds. Scope: native Tk test loop.
# Consumers: preview and decision waits. Rationale: 10 ms yields promptly without busy polling.
UI_POLL_INTERVAL_SECONDS = 0.01
# Purpose: Set a bounded synthetic Finish regression deadline.
# Type: float. Units: seconds. Scope: uncertain Finish test.
# Consumers: wait_for_workers deadline. Rationale: The expected attention exception is immediate.
FINISH_TEST_DEADLINE_SECONDS = 30.0
# Purpose: Produce a scrollable evidence body in the narrow native fixture.
# Type: int. Units: repeated detail fragments. Scope: mouse-wheel interaction test.
# Consumers: WatchRecoveryNativeUiTests. Rationale: Forty fragments force vertical overflow without resizing the dialog.
SCROLL_FIXTURE_DETAIL_FRAGMENTS = 40
# Purpose: Generate one ordinary Windows mouse-wheel step in the UI fixture.
# Type: int. Units: Win32 wheel delta. Scope: evidence scroll regression.
# Consumers: WatchRecoveryNativeUiTests. Rationale: 120 is the standard single-notch delta.
SCROLL_FIXTURE_WHEEL_DELTA = -120
# Purpose: Reproduce a monotonic-clock rounding boundary in the countdown.
# Type: float. Units: synthetic monotonic seconds. Scope: completed progress UI.
# Consumers: Native WatchRecovery countdown fixture.
# Rationale: Just below 128, adding the three-second interval rounds the
# deadline to 131, so the remaining floating-point value is greater than 3.
AUTOCLOSE_FIXTURE_MONOTONIC_SECONDS = nextafter(128.0, 0.0)


@dataclass(frozen=True)
class Snapshot:
    """Supply the immutable recovery fields consumed by the dialog fixture."""

    item_id: str
    sequence: int
    source_path: str
    source_signature: str
    source_size: int
    source_mtime_ns: int
    sha256: str
    state: str
    target_binding: str
    session_id: str
    pending_count: int
    acknowledged_count: int
    skipped_count: int
    last_confirmed: str
    progress: str
    progress_at: float
    error: str
    captured_at: float
    last_confirmed_sequence: int
    last_confirmed_at: float
    phase: str
    http_status: int | None
    review_blocked_by_earlier_upload: bool = False
    retained_stop: bool = False
    prior_blocker_marker: str = ""
    prior_blocker_path: str = ""
    prior_blocker_sha256: str = ""
    prior_blocker_target_binding: str = ""
    transport_active: bool = False
    recovery_intent_pending: bool = False


class FakeCoordinator:
    """Model exact-head decisions and count calls made by visible controls."""

    def __init__(self, snapshot: Snapshot) -> None:
        """Keep the fixture snapshot and decision counters.

        Args:
            snapshot (Snapshot): Immutable pending head rendered by the dialog.
        Returns:
            None: Initializes deterministic test state.
        """
        self.current = snapshot
        self.receipts = 0
        self.skips = 0
        self.prior_reviews = 0
        self.resumes = 0
        self.upload_approvals = 0
        self.upload_approval_available = True
        self.approval_started: threading.Event | None = None
        self.approval_release: threading.Event | None = None

    def snapshot(self) -> Snapshot:
        """Return the currently captured immutable head.

        Returns:
            Snapshot: Current test head.
        """
        return self.current

    def confirm_receipt(self, snapshot: Snapshot) -> Snapshot:
        """Count a receipt-only decision and preserve the fixture head.

        Args:
            snapshot (Snapshot): Displayed head token.
        Returns:
            Snapshot: Same head in this non-mutating fixture.
        """
        if snapshot != self.current:
            raise ValueError("stale snapshot")
        self.receipts += 1
        return self.current

    def skip_head(self, snapshot: Snapshot) -> Snapshot:
        """Count an explicit skip and preserve the fixture head.

        Args:
            snapshot (Snapshot): Displayed head token.
        Returns:
            Snapshot: Same head in this non-mutating fixture.
        """
        if snapshot != self.current:
            raise ValueError("stale snapshot")
        self.skips += 1
        return self.current

    def review_earlier_blocker(self, snapshot: Snapshot) -> Snapshot:
        """Record a separate review of the earlier upload blocking this item.

        Args:
            snapshot (Snapshot): Displayed never-sent head token.
        Returns:
            Snapshot: Current item remains unchanged and unsent.
        """
        if snapshot != self.current or not snapshot.review_blocked_by_earlier_upload:
            raise ValueError("stale or unrelated blocker")
        self.prior_reviews += 1
        return self.current

    def resume_retained(self, snapshot: Snapshot) -> Snapshot:
        """Count an explicit resume of a retained queue.

        Args:
            snapshot (Snapshot): Displayed retained queue head.
        Returns:
            Snapshot: Current fixture view after the explicit choice.
        """
        if (snapshot != self.current or snapshot.state not in {
                "observed", "stabilizing", "preparing", "inventory", "retry_wait"
        } or snapshot.phase == "source"
                or snapshot.review_blocked_by_earlier_upload):
            raise ValueError("queue is not retained")
        self.resumes += 1
        return self.current

    def can_approve_photo_upload(self, snapshot: Snapshot) -> bool:
        """Report whether the captured uncertain source is locally approvable.

        Args:
            snapshot (Snapshot): Exact displayed queue-head token.
        Returns:
            bool: True only for the current eligible fixture head.
        """
        return snapshot == self.current and self.upload_approval_available

    def approve_photo_upload(self, snapshot: Snapshot) -> Snapshot | None:
        """Record one explicit approval while preserving the exact fixture head.

        Args:
            snapshot (Snapshot): Exact displayed queue-head token.
        Returns:
            Snapshot | None: Current head when approved, or None when stale.
        """
        if not self.can_approve_photo_upload(snapshot):
            return None
        if self.approval_started is not None:
            self.approval_started.set()
        if self.approval_release is not None:
            self.approval_release.wait(UI_ASYNC_WAIT_SECONDS)
        if snapshot != self.current:
            return None
        self.upload_approvals += 1
        self.upload_approval_available = False
        return self.current


def make_snapshot(path: Path) -> Snapshot:
    """Build exact source metadata for the local preview fixture.

    Args:
        path (Path): Retained local image used in this fixture.
    Returns:
        Snapshot: Head snapshot with matching source size, time and hash.
    """
    info = path.stat()
    content = path.read_bytes()
    observed = observe_watch_source(path, time.time())
    return Snapshot("item-1", 444, str(path), observed.signature, info.st_size,
                    info.st_mtime_ns, hashlib.sha256(content).hexdigest(),
                    "uncertain", "target-021", "session-1", 81, 443, 0,
                    "item-443", "443 acknowledged", time.time(), "HTTP 503",
                    observed.captured_at, 443, time.time(), "dispatching", 503)


class WatchRecoveryTranslationTests(unittest.TestCase):
    """Keep recovery decisions distinct in all maintained locales."""

    def test_all_locales_describe_receipt_skip_and_keep_pending(self) -> None:
        """Require explicit and non-overlapping decision labels.

        Returns:
            None: Fails if any maintained locale loses the key semantics.
        """
        for language in ("en", "cs", "de", "sv"):
            with self.subTest(language=language):
                confirm = recovery_text(language, "watch_recovery_confirm").lower()
                skip = recovery_text(language, "watch_recovery_skip").lower()
                cancel = recovery_text(language, "watch_recovery_cancel").lower()
                approve_upload = recovery_text(
                    language, "watch_recovery_approve_upload",
                ).lower()
                approve_hint = recovery_text(
                    language, "watch_recovery_approve_hint",
                )
                self.assertNotEqual(confirm, skip)
                self.assertNotEqual(skip, cancel)
                self.assertTrue(confirm)
                self.assertTrue(skip)
                self.assertTrue(cancel)
                self.assertTrue(approve_upload)
                self.assertTrue(approve_hint)

    def test_unknown_locale_uses_english_receipt_label(self) -> None:
        """Keep unsupported locales understandable through English fallback.

        Returns:
            None: Asserts the exact fallback action label.
        """
        self.assertEqual(
            "Confirm already uploaded (receipt)",
            recovery_text("xx", "watch_recovery_confirm"),
        )

    def test_locale_keys_and_format_fields_match_english(self) -> None:
        """Require complete four-language labels and matching format fields.

        Returns:
            None: Detects missing labels or unsafe mismatched placeholders.
        """
        english_keys = set(_WATCH_RECOVERY_LABELS["en"])
        formatter = string.Formatter()
        for language in ("cs", "de", "sv"):
            self.assertEqual(english_keys, set(_WATCH_RECOVERY_LABELS[language]))
            for key in sorted(english_keys):
                english_fields = {
                    field for _, field, _, _ in formatter.parse(
                        _WATCH_RECOVERY_LABELS["en"][key]
                    ) if field
                }
                localized_fields = {
                    field for _, field, _, _ in formatter.parse(
                        _WATCH_RECOVERY_LABELS[language][key]
                    ) if field
                }
                self.assertEqual(english_fields, localized_fields,
                                 f"{language}.{key}")


class WatchRecoveryNativeUiTests(unittest.TestCase):
    """Exercise visible decisions, close behavior and responsive screenshots."""

    def setUp(self) -> None:
        """Finish the native fixtures' Tk object cleanup on the GUI thread.

        Returns:
            None: After widget teardown, collects unreachable Tk variable
                cycles before any unrelated test starts a new worker.
        """
        # A later finalizer collected two abandoned Tk variables off-thread
        # in hosted run 46819529149, spending its dispatch deadline in Tcl.
        self.addCleanup(gc.collect)

    def test_native_dialog_actions_close_and_responsive_render(self) -> None:
        """Render both widths and ensure closing leaves recovery untouched.

        Returns:
            None: Validates the native Tk controls and writes QA screenshots.
        """
        try:
            root = tk.Tk()
        except tk.TclError as exc:
            if REQUIRE_TK:
                self.fail(f"Required native Tk display is unavailable: {exc}")
            self.skipTest(f"Tk display is unavailable: {exc}")
        root.title("Watcher recovery UI fixture")
        root.geometry("900x650+10+10")
        configure_theme(root)
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / "pending.png"
            Image.new("RGB", (64, 48), "#22aacc").save(source)
            coordinator = FakeCoordinator(make_snapshot(source))
            dialog = WatchRecoveryReviewDialog(
                root, coordinator, "en", "Gallery 021")
            dialog.window.winfo_toplevel().geometry("740x520+30+30")
            root.update()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while (not hasattr(dialog.local_image, "image")
                   or not dialog._upload_approval_available) \
                    and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertTrue(dialog._upload_approval_available)
            self.assertIn(dialog.approve_upload_button,
                          dialog.visible_action_buttons)
            self.assertTrue(
                dialog.approve_upload_button.instate(["!disabled"]),
            )
            self.assertTrue(dialog.confirm_button.instate(["disabled"]))
            self.assertEqual(
                recovery_text("en", "watch_recovery_approve_upload"),
                dialog.approve_upload_button.cget("text"),
            )
            self.assertEqual(
                recovery_text("en", "watch_recovery_approve_hint"),
                dialog.status.get(),
            )
            self.capture(dialog, "desktop.png")
            self.assert_actions_inside(dialog)
            dialog.window.winfo_toplevel().geometry("390x560+30+30")
            root.update()
            self.capture(dialog, "approve-upload-narrow.png")
            self.assert_actions_inside(dialog)
            dialog.window.winfo_toplevel().geometry("740x520+30+30")
            root.update()
            dialog.approve_upload_button.invoke()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while dialog.busy and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertEqual(1, coordinator.upload_approvals)
            self.assertIn(dialog.approve_upload_button,
                          dialog.visible_action_buttons)
            self.assertTrue(dialog.approve_upload_button.instate(["disabled"]))
            self.assertFalse(dialog.skip_button.instate(["disabled"]))
            dialog.skip_button.invoke()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while dialog.busy and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertEqual(1, coordinator.skips)
            coordinator.skips = 0
            skip_cases = (
                (replace(coordinator.current, state="stabilizing",
                         phase="stability", http_status=None), True),
                (replace(coordinator.current, state="retry_wait",
                         phase="stability", http_status=None), True),
                (replace(coordinator.current, state="retry_wait",
                         phase="preparation", http_status=None), True),
                (replace(coordinator.current, state="retry_wait",
                         phase="upload", http_status=429), False),
                (replace(coordinator.current, state="uncertain",
                         review_blocked_by_earlier_upload=True), False),
                (replace(coordinator.current, state="uncertain",
                         transport_active=True), False),
                (replace(coordinator.current, state="uncertain",
                         recovery_intent_pending=True), False),
            )
            for candidate, can_skip in skip_cases:
                dialog.snapshot = candidate
                dialog.populate()
                self.assertEqual(
                    can_skip, dialog.skip_button in dialog.visible_action_buttons,
                )
                self.assertEqual(
                    can_skip, dialog.skip_button.instate(["!disabled"]),
                )
            dialog.snapshot = coordinator.current
            dialog.populate()
            dialog.window.winfo_toplevel().geometry("390x560+30+30")
            root.update()
            deadline = time.time() + NARROW_RESIZE_WAIT_SECONDS
            while root.winfo_width() < 390 and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.capture(dialog, "narrow.png")
            self.assert_actions_inside(dialog)
            saved_status = dialog.status.get()
            dialog.status.set("Retained queue evidence "
                              * SCROLL_FIXTURE_DETAIL_FRAGMENTS)
            root.update()
            dialog.canvas.update_idletasks()
            self.assertLess(dialog.canvas.yview()[1], 1.0)
            footer_y = dialog.visible_action_buttons[0].winfo_rooty()
            dialog.local_label.event_generate(
                "<MouseWheel>", delta=SCROLL_FIXTURE_WHEEL_DELTA)
            root.update()
            self.assertGreater(dialog.canvas.yview()[0], 0.0)
            self.assertEqual(footer_y, dialog.visible_action_buttons[0].winfo_rooty())
            dialog.status.set(saved_status)
            dialog.canvas.yview_moveto(0.0)
            root.update()
            legacy = replace(coordinator.current, source_mtime_ns=0, sha256="")
            coordinator.current = legacy
            dialog.snapshot = legacy
            dialog.populate()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            loaded_label = recovery_text("en", "watch_recovery_local_loaded")
            while loaded_label not in dialog.local_var.get() \
                    and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertIn(loaded_label, dialog.local_var.get())
            old_info = source.stat()
            replacement = Path(directory) / "replacement.png"
            Image.new("RGB", (64, 48), "#aa3344").save(replacement)
            os.utime(replacement, ns=(old_info.st_atime_ns, old_info.st_mtime_ns))
            os.replace(replacement, source)
            dialog.snapshot = legacy
            dialog.populate()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            replaced_label = recovery_text("en", "watch_recovery_local_replaced")
            while replaced_label not in dialog.local_var.get() \
                    and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertIn(replaced_label, dialog.local_var.get())
            self.assertIn(dialog.approve_upload_button,
                          dialog.visible_action_buttons)
            self.assertTrue(dialog.approve_upload_button.instate(["disabled"]))
            old_started = threading.Event()
            old_release = threading.Event()
            current_started = threading.Event()
            current_release = threading.Event()

            def remote_loader(snapshot: Snapshot) -> tuple[bytes, str]:
                """Hold two remote responses to deliver the old one last.

                Args:
                    snapshot (Snapshot): Exact queue view requesting remote evidence.
                Returns:
                    tuple[bytes, str]: Fixture thumbnail and evidence classification.
                """
                color = "#a02020"
                if snapshot.item_id == "item-1":
                    old_started.set()
                    old_release.wait(UI_ASYNC_WAIT_SECONDS)
                else:
                    color = "#2040a0"
                    current_started.set()
                    current_release.wait(UI_ASYNC_WAIT_SECONDS)
                output = io.BytesIO()
                Image.new("RGB", (16, 16), color).save(output, format="PNG")
                return output.getvalue(), "observation"

            dialog.remote_loader = remote_loader
            dialog.load_previews(legacy)
            old_worker = dialog._preview_workers[-1]
            self.assertTrue(old_started.wait(UI_ASYNC_WAIT_SECONDS))
            current = replace(make_snapshot(source), item_id="item-current")
            coordinator.current = current
            coordinator.upload_approval_available = True
            dialog.snapshot = current
            dialog.populate()
            self.assertFalse(dialog._upload_approval_available)
            self.assertIn(dialog.approve_upload_button,
                          dialog.visible_action_buttons)
            self.assertTrue(dialog.approve_upload_button.instate(["disabled"]))
            current_worker = dialog._preview_workers[-1]
            self.assertTrue(current_started.wait(UI_ASYNC_WAIT_SECONDS))
            dialog.poll_worker_results()
            self.assertTrue(dialog._upload_approval_available)
            self.assertTrue(dialog.approve_upload_button.instate(["!disabled"]))
            self.assertFalse(current_release.is_set())
            current_release.set()
            current_worker.join(UI_ASYNC_WAIT_SECONDS)
            self.assertFalse(current_worker.is_alive())
            dialog.poll_worker_results()
            current_image = dialog.remote_image.image
            self.assertEqual(
                recovery_text("en", "watch_recovery_remote_observation"),
                dialog.remote_var.get(),
            )
            old_release.set()
            old_worker.join(UI_ASYNC_WAIT_SECONDS)
            self.assertFalse(old_worker.is_alive())
            dialog.poll_worker_results()
            self.assertIs(current_image, dialog.remote_image.image)
            self.assertTrue(dialog.confirm_button.instate(["disabled"]))
            prior = replace(current,
                            review_blocked_by_earlier_upload=True,
                            error="Earlier linked upload has an unknown result; review required",
                            prior_blocker_marker="A#443",
                            prior_blocker_path="C:/retained/older-uncertain-A.png",
                            prior_blocker_sha256=("abcdef0123456789" * 4),
                            prior_blocker_target_binding="target-021")
            coordinator.current = prior
            dialog.snapshot = prior
            dialog.populate()
            prior_preview = dialog._preview_workers[-1]
            prior_preview.join(UI_ASYNC_WAIT_SECONDS)
            self.assertFalse(prior_preview.is_alive())
            dialog.poll_worker_results()
            dialog.window.winfo_toplevel().geometry("740x600+30+30")
            root.update()
            self.capture(dialog, "prior-desktop.png")
            prior_status = dialog.status.get()
            self.assertIn("This photo was not sent", prior_status)
            self.assertIn("A#443", prior_status)
            self.assertIn("older-uncertain-A.png", prior_status)
            self.assertIn("abcdef0123456789", prior_status)
            self.assertIn("target-021", prior_status)
            self.assertNotIn(dialog.confirm_button, dialog.visible_action_buttons)
            self.assertNotIn(dialog.skip_button, dialog.visible_action_buttons)
            self.assertNotIn(dialog.approve_upload_button,
                             dialog.visible_action_buttons)
            dialog.window.winfo_toplevel().geometry("390x650+30+30")
            root.update()
            self.capture(dialog, "prior-narrow.png")
            self.assert_actions_inside(dialog)
            dialog.review_earlier()
            dialog.review_earlier()
            self.assertEqual(
                recovery_text("en", "watch_recovery_hide_processing"),
                dialog.cancel_button.cget("text"),
            )
            self.assertEqual(
                recovery_text("en", "watch_recovery_decision_processing"),
                dialog.status.get(),
            )
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while dialog.busy and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertEqual(1, coordinator.prior_reviews)
            self.assertEqual(0, coordinator.receipts)
            self.assertEqual(0, coordinator.skips)
            retained = replace(coordinator.current, state="retry_wait",
                               phase="retry_backoff", retained_stop=True,
                               review_blocked_by_earlier_upload=False,
                               error="Retry scheduled after a rate limit.")
            coordinator.current = retained
            dialog.snapshot = retained
            dialog.populate()
            retained_preview = dialog._preview_workers[-1]
            retained_preview.join(UI_ASYNC_WAIT_SECONDS)
            self.assertFalse(retained_preview.is_alive())
            dialog.poll_worker_results()
            self.assertIn(
                recovery_text("en", "watch_recovery_retained_stop"),
                dialog.status.get(),
            )
            self.assertIn("Retry scheduled after a rate limit.", dialog.status.get())
            dialog.window.winfo_toplevel().geometry("740x600+30+30")
            root.update()
            self.capture(dialog, "retained-desktop.png")
            self.assertIn(dialog.resume_button, dialog.visible_action_buttons)
            self.assertNotIn(dialog.skip_button, dialog.visible_action_buttons)
            dialog.window.winfo_toplevel().geometry("390x650+30+30")
            root.update()
            self.capture(dialog, "retained-narrow.png")
            self.assert_actions_inside(dialog)
            dialog.close()
            root.update()
            self.assertEqual(0, coordinator.receipts)
            self.assertEqual(0, coordinator.skips)
            safe_head = replace(
                make_snapshot(source), state="observed", phase="stabilizing",
                retained_stop=False, error="",
            )
            coordinator.current = safe_head
            restored_dialog = WatchRecoveryReviewDialog(
                root, coordinator, "en", "Gallery 021")
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while restored_dialog._snapshot_pending and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertFalse(restored_dialog._snapshot_pending)
            self.assertIn(restored_dialog.resume_button,
                          restored_dialog.visible_action_buttons)
            self.assertTrue(restored_dialog.resume_button.instate(["!disabled"]))
            self.assertNotIn(restored_dialog.confirm_button,
                             restored_dialog.visible_action_buttons)
            self.assertNotIn(restored_dialog.skip_button,
                             restored_dialog.visible_action_buttons)
            self.assertNotIn(restored_dialog.approve_upload_button,
                             restored_dialog.visible_action_buttons)
            self.assertIn(
                recovery_text("en", "watch_recovery_resume_available"),
                restored_dialog.status.get(),
            )
            restored_dialog.resume_button.invoke()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while restored_dialog.busy and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertEqual(1, coordinator.resumes)
            restored_dialog.close()
            root.update()
            czech_source = Path(directory) / "czech-pending.png"
            Image.new("RGB", (64, 48), LOCAL_PREVIEW_MARKER).save(czech_source)
            czech_coordinator = FakeCoordinator(make_snapshot(czech_source))
            czech_dialog = WatchRecoveryReviewDialog(
                root, czech_coordinator, "cs", "Galerie 021")
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while (not czech_dialog._upload_approval_available
                   and time.time() < deadline):
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertTrue(czech_dialog._upload_approval_available)
            self.assertEqual(
                recovery_text("cs", "watch_recovery_approve_upload"),
                czech_dialog.approve_upload_button.cget("text"),
            )
            self.assertEqual(
                recovery_text("cs", "watch_recovery_approve_hint"),
                czech_dialog.status.get(),
            )
            czech_dialog.window.winfo_toplevel().geometry("740x520+30+30")
            root.update()
            self.capture(czech_dialog, "approve-upload-czech-desktop.png")
            czech_dialog.window.winfo_toplevel().geometry("390x650+30+30")
            root.update()
            self.capture(czech_dialog, "approve-upload-czech-narrow.png")
            self.assert_actions_inside(czech_dialog)
            czech_coordinator.approval_started = threading.Event()
            czech_coordinator.approval_release = threading.Event()
            czech_dialog.approve_upload_button.invoke()
            self.assertTrue(czech_coordinator.approval_started.wait(
                UI_ASYNC_WAIT_SECONDS,
            ))
            self.assertTrue(czech_dialog.busy)
            self.assertTrue(czech_dialog.approve_upload_button.instate(
                ["disabled"],
            ))
            self.assertTrue(czech_dialog.skip_button.instate(["disabled"]))
            self.assertTrue(czech_dialog.confirm_button.instate(["disabled"]))
            czech_dialog.approve_upload_button.invoke()
            czech_dialog.cancel_button.invoke()
            self.assertTrue(czech_dialog.window.winfo_exists())
            self.assertEqual(0, czech_coordinator.upload_approvals)
            self.assertEqual("uncertain", czech_coordinator.current.state)
            changed_head = replace(
                czech_coordinator.current, item_id="changed-head",
            )
            czech_coordinator.current = changed_head
            czech_coordinator.approval_release.set()
            decision_thread = czech_dialog._decision_thread
            self.assertIsNotNone(decision_thread)
            decision_thread.join(UI_ASYNC_WAIT_SECONDS)
            self.assertFalse(decision_thread.is_alive())
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while czech_dialog.window.winfo_exists() and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertFalse(czech_dialog.window.winfo_exists())
            self.assertEqual(0, czech_coordinator.upload_approvals)
            self.assertEqual("changed-head", czech_coordinator.current.item_id)
            self.assertEqual("uncertain", czech_coordinator.current.state)
            root.update()
            cleared_dialog = WatchRecoveryReviewDialog(
                root, SimpleNamespace(snapshot=lambda: None), "en", "Gallery 021",
            )
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while cleared_dialog._snapshot_pending and time.time() < deadline:
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertFalse(cleared_dialog._snapshot_pending)
            self.assertNotIn(cleared_dialog.approve_upload_button,
                             cleared_dialog.visible_action_buttons)
            cleared_dialog.close()
            root.update()
        root.destroy()

    def test_transport_active_keeps_local_review_and_disables_mutations(self) -> None:
        """Keep passive evidence visible without waiting on a live transport.

        Returns:
            None: Local review remains available while every mutation stays
                disabled and optional remote loading is deferred.
        """
        try:
            root = tk.Tk()
        except tk.TclError as exc:
            if REQUIRE_TK:
                self.fail(f"Required native Tk display is unavailable: {exc}")
            self.skipTest(f"Tk display is unavailable: {exc}")
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / "pending.png"
            Image.new("RGB", (64, 48), "#22aacc").save(source)
            snapshot = replace(make_snapshot(source), transport_active=True)
            coordinator = FakeCoordinator(snapshot)
            coordinator.can_confirm_receipt = mock.Mock(return_value=True)
            health = project_watch_health(
                WatchHealthFacts(
                    pending_count=2, last_confirmed_upload_wall=1.0,
                ), now_monotonic=20.0, now_wall=20.0,
            )
            remote_calls: list[Snapshot] = []

            def remote_loader(item: Snapshot) -> tuple[bytes, str]:
                """Count optional requests that must wait for transport idle.

                Args:
                    item (Snapshot): Current immutable recovery head.
                Returns:
                    tuple[bytes, str]: Synthetic comparison image and type.
                """
                remote_calls.append(item)
                return b"", "observation"

            dialog = WatchRecoveryReviewDialog(
                root, coordinator, "en", "Gallery", remote_loader=remote_loader,
                health_snapshot=health,
            )
            dialog.window.winfo_toplevel().geometry("740x520+30+30")
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while (dialog.local_var.get().find(
                    recovery_text("en", "watch_recovery_local_loaded")) < 0
                    and time.time() < deadline):
                root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertIn(
                recovery_text("en", "watch_recovery_transport_active"),
                dialog.status.get(),
            )
            self.assertEqual(
                recovery_text("en", "watch_recovery_transport_active"),
                dialog.remote_var.get(),
            )
            details = dialog.details.get("1.0", "end")
            self.assertIn("Head attempts: 0", details)
            self.assertIn(
                "Saved retry deadline (wall time): "
                + dialog.text("watch_recovery_none"), details,
            )
            self.assertTrue(dialog.approve_upload_button.instate(["disabled"]))
            self.assertTrue(dialog.confirm_button.instate(["disabled"]))
            self.assertTrue(dialog.skip_button.instate(["disabled"]))
            self.assertEqual([], remote_calls)
            self.assertIn(
                recovery_text("en", "watch_health_caption").format(
                    status=recovery_text("en", "watch_health_" + health.status),
                    reason=recovery_text(
                        "en", "watch_health_reason_" + health.reason_id,
                    ),
                    pending=health.pending_count,
                    confirmed=time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(1.0)),
                ), details,
            )
            self.capture(dialog, "transport-active-desktop.png")
            dialog.window.winfo_toplevel().geometry("390x560+30+30")
            root.update()
            self.capture(dialog, "transport-active-narrow.png")
            dialog.close()
            root.destroy()

    def test_real_transport_keeps_tk_activity_review_and_retained_source(self) -> None:
        """Keep the real Tk owner visible through a held linked request.

        Returns:
            None: Activity and Review remain available while retained Stop is
                read back, a second writer is refused, and one exact late
                receipt is acknowledged without deleting its original.
        """
        request_entered = threading.Event()
        response_release = threading.Event()
        received_bodies: list[bytes] = []
        response_body = json.dumps({
            "ok": True, "gallery_id": 42, "uploaded": 1, "scanned": 0,
            "image_ids": [73], "filenames": ["held-original.png"],
            "upload_evidence": "fresh_insert_v1",
        }).encode("utf-8")

        class HeldUploadHandler(http.server.BaseHTTPRequestHandler):
            """Hold the real linked request until the UI persists Stop."""

            def do_POST(self) -> None:
                """Record one complete request before returning its receipt.

                Returns:
                    None: Sends the exact positive response after release.
                """
                length = int(self.headers.get("Content-Length", "0"))
                received_bodies.append(self.rfile.read(length))
                request_entered.set()
                # The test releases the response after retained Stop or in
                # cleanup. The individual Tk steps have their own watchdogs.
                response_release.wait()
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Cache-Control", "no-store")
                self.send_header("Content-Length", str(len(response_body)))
                self.end_headers()
                self.wfile.write(response_body)

            def log_message(
                self, format: str,
                *_args: str | int | float | bytes | None,
            ) -> None:
                """Keep fixture request metadata out of native test output.

                Args:
                    format (str): Standard library access-log format.
                    *_args (str | int | float | bytes | None): Values formatted
                        into the standard-library access log.
                Returns:
                    None: Suppresses standard-library access logging.
                """
                return

        try:
            root = tk.Tk()
        except tk.TclError as exc:
            if REQUIRE_TK:
                self.fail(f"Required native Tk display is unavailable: {exc}")
            self.skipTest(f"Tk display is unavailable: {exc}")
        root.destroy()

        server = http.server.ThreadingHTTPServer(
            ("127.0.0.1", 0), HeldUploadHandler,
        )
        server.daemon_threads = True
        server_thread = threading.Thread(
            target=server.serve_forever, name="TkHeldWatcherUploadFixture",
            daemon=True,
        )
        server_thread.start()
        temporary = tempfile.TemporaryDirectory(prefix="tk-held-watcher-")
        profile = Path(temporary.name)
        folder = profile / "screenshots"
        folder.mkdir()
        source = folder / "held-original.png"
        Image.new("RGB", (2, 2), "#2288aa").save(source, format="PNG")
        issuer = f"http://localhost:{server.server_port}/Galerie"
        token = app_linking.TOKEN_PREFIX + base64.urlsafe_b64encode(
            b"A" * 32,
        ).rstrip(b"=").decode("ascii")
        native_getaddrinfo = socket.getaddrinfo

        def resolve_fixture_host(
            host: str | bytes, port: str | int | None,
            family: int = 0, type: int = 0, proto: int = 0, flags: int = 0,
        ) -> list[tuple[int, int, int, str, tuple[str, int]]]:
            """Resolve only the named fixture issuer to its IPv4 listener.

            Args:
                host (str | bytes): Requested issuer host.
                port (str | int | None): Requested fixture port.
                family (int): Requested address family.
                type (int): Requested socket type.
                proto (int): Requested protocol number.
                flags (int): Native resolver flags.
            Returns:
                list[tuple[int, int, int, str, tuple[str, int]]]: The exact
                    fixture listener address.
            Raises:
                AssertionError: A request targets another host or port.
            """
            if host != "localhost" or port != server.server_port:
                raise AssertionError("Unexpected loopback fixture resolver target.")
            return native_getaddrinfo(
                "127.0.0.1", port, family, type, proto, flags,
            )

        store = watcher_state.ConfigStore(profile / "config.json")
        config = watcher_state.WatcherConfig(
            gallery_url=issuer, api_key="fixture-key",
            watched_folder=str(folder), watch_recursive=False,
            delete_uploaded_files=True, create_thumbnails=False,
            attach_sim_camera_metadata=False, stable_seconds=0.0,
        )
        store.save(config)
        session = app_linking.LinkingSession(
            issuer, token,
            time.monotonic() + 120, app_linking.UPLOAD_SCOPE,
        )
        target = LinkedUploadTarget(
            session, issuer, 7, 42, "Held gallery",
        )
        app = None
        worker = None
        contender = UploadPipelineLease(profile)
        profile_config_patch = mock.patch.object(
            watcher_state, "CONFIG_DIR", profile,
        )
        profile_config_patch_started = False
        resolver_patch = mock.patch.object(
            socket, "getaddrinfo", side_effect=resolve_fixture_host,
        )
        try:
            resolver_patch.start()
            profile_config_patch.start()
            profile_config_patch_started = True
            with mock.patch.object(watcher_state, "STATE_PATH", profile / "state.json"), \
                    mock.patch.object(watcher_app, "synchronize_startup"), \
                    mock.patch.object(watcher_app.WatcherApp, "start_tray_icon"), \
                    mock.patch.object(watcher_app.WatcherApp, "configure_window_icon"), \
                    mock.patch.object(watcher_app.WatcherApp, "_initialize_gui_mode"), \
                    mock.patch.object(watcher_app.GamePresence, "start"):
                app = watcher_app.WatcherApp(config_store=store)
            app.root.title("Held Watcher transport fixture")
            app.root.geometry("900x650+10+10")
            worker = watcher_worker.WatcherThread(
                config, app.events, linked_target=target,
            )
            worker.configure_drain(profile / "capture-session", [])
            worker._queue.reconcile([
                observe_watch_source(source, time.time()),
            ])
            worker.stability = mock.Mock()
            worker.stability.stable.return_value = True
            worker.remote_inventory = mock.Mock()
            worker.remote_inventory.refresh.return_value = True
            worker.remote_inventory.has_hash.return_value = False
            worker.remote_inventory.last_error = None
            app.worker = worker
            # Keep the application-owned lifecycle real while replacing only
            # the native tray service boundary.
            app.tray_icon = mock.Mock()
            worker.start()

            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while not request_entered.is_set() and time.time() < deadline:
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            head = worker._queue.head()
            head_state = head.state if head is not None else "none"
            self.assertTrue(
                request_entered.is_set(),
                f"phase={worker._diagnostic_phase}; "
                f"head={head_state}; "
                f"worker-error={'present' if worker.drain_error else 'none'}",
            )
            self.assertEqual(1, len(received_bodies))
            self.assertTrue(source.exists())
            app.hide_to_tray()
            app.root.update()
            self.assertTrue(app.window_hidden_to_tray)
            self.assertTrue(worker.is_alive())
            self.assertTrue(source.exists())
            self.assertEqual(1, len(received_bodies))
            app.restore_from_tray()
            app.root.update()
            self.assertFalse(app.window_hidden_to_tray)
            self.assertIs(app.worker, worker)
            self.assertTrue(worker.is_alive())
            self.assertEqual(1, len(received_bodies))

            app.select_tab('watcher')
            app.root.update()
            review_button = app.watch_review_action_button
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while (review_button.winfo_manager() != 'pack'
                   and time.time() < deadline):
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertEqual('pack', review_button.winfo_manager())
            self.assertTrue(review_button.winfo_ismapped())
            self.assertEqual('normal', str(review_button.cget('state')))
            review_button.invoke()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while (getattr(app, "_watch_recovery_dialog", None) is None
                   and time.time() < deadline):
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            dialog = app._watch_recovery_dialog
            self.assertIsNotNone(dialog)
            assert dialog is not None
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while dialog._snapshot_pending and time.time() < deadline:
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertIn(
                recovery_text("en", "watch_recovery_transport_active"),
                dialog.status.get(),
            )
            for button in (
                dialog.confirm_button, dialog.approve_upload_button,
                dialog.skip_button,
            ):
                self.assertTrue(button.instate(["disabled"]))

            self.assertTrue(dialog.window.winfo_exists())
            self.assertTrue(source.exists())
            self.assertEqual(1, len(received_bodies))

            dialog.cancel_button.invoke()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while dialog.window.winfo_exists() and time.time() < deadline:
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertFalse(dialog.window.winfo_exists())
            app.select_tab("activity")
            app.root.update()
            self.assertEqual(
                app.tab_indices["activity"], app.notebook.index("current"),
            )
            self.assertTrue(source.exists())
            self.assertEqual(1, len(received_bodies))
            app.select_tab("watcher")
            app.refresh_watcher_action()
            app.root.update()
            self.assertTrue(app.watch_recovery_action_button.winfo_ismapped())
            self.assertTrue(app.watch_recovery_action_button.instate(["!disabled"]))
            app.watch_recovery_action_button.invoke()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while (not worker.lifecycle_snapshot().retained_stop_durable
                   and time.time() < deadline):
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertTrue(worker.lifecycle_snapshot().retained_stop_durable)
            self.assertTrue(worker.is_alive())
            self.assertTrue(source.exists())
            self.assertEqual(1, len(received_bodies))
            with self.assertRaises(LinkingError):
                contender.acquire()

            response_release.set()
            deadline = time.time() + UI_ASYNC_WAIT_SECONDS
            while worker.is_alive() and time.time() < deadline:
                app.root.update()
                time.sleep(UI_POLL_INTERVAL_SECONDS)
            self.assertFalse(worker.is_alive())
            item = worker._queue.items()[0]
            self.assertEqual("acknowledged", item.state)
            self.assertTrue(worker._has_exact_saved_watch_receipt(item))
            self.assertTrue(source.exists())
            self.assertEqual(1, len(received_bodies))
        finally:
            response_release.set()
            if worker is not None and worker.is_alive():
                worker.stop()
                worker.join(UI_ASYNC_WAIT_SECONDS)
            if app is not None:
                dialog = getattr(app, "_watch_recovery_dialog", None)
                if dialog is not None:
                    try:
                        if dialog.window.winfo_exists():
                            dialog.close()
                    except tk.TclError:
                        pass
                try:
                    app.simulator_presence.stop()
                except (AttributeError, RuntimeError):
                    pass
                try:
                    app.root.destroy()
                except tk.TclError:
                    pass
                flight_lease = getattr(
                    getattr(app, "flights", None), "lease", None,
                )
                if flight_lease is not None:
                    flight_lease.release()
            else:
                try:
                    root.destroy()
                except tk.TclError:
                    pass
            contender.release()
            if profile_config_patch_started:
                profile_config_patch.stop()
            resolver_patch.stop()
            server.shutdown()
            server.server_close()
            server_thread.join(UI_ASYNC_WAIT_SECONDS)
            temporary.cleanup()

    def test_force_finish_progress_action_desktop_and_narrow(self) -> None:
        """Render matching capture actions at desktop and narrow widths.

        Returns:
            None: Checks both applicable actions across locales, retires them
                during reports, and verifies retained closure fits the overlay.
        """
        try:
            root = tk.Tk()
        except tk.TclError as exc:
            if REQUIRE_TK:
                self.fail(f"Required native Tk display is unavailable: {exc}")
            self.skipTest(f"Tk display is unavailable: {exc}")
        root.title("Force Finish progress fixture")
        configure_theme(root)
        force_callbacks: list[Callable[[str], None]] = []
        progress = FlightProgress(
            phase='draining', detail='0 pending · final scan in progress',
            done=2, total=10, render_session='fixture-flight',
            rendering_languages=('en', 'cs', 'de', 'sv'),
        )
        operation = SimpleNamespace(
            saved_upload=False,
            local_reports=False,
            abandonment=False,
            server_request_sent=False,
            plans=[SimpleNamespace(
                session_id='fixture-flight', reports_enabled=True,
                languages=('en', 'cs', 'de', 'sv'), receipts={},
                completed=False, local_only=False,
            )],
            cancel=threading.Event(),
            snapshot=lambda: progress,
        )
        host = SimpleNamespace(
            root=root,
            status_var=tk.StringVar(root, value="Working"),
            worker=SimpleNamespace(
                is_alive=lambda: True, _recovery_review_only=True,
            ),
            linking_manager=SimpleNamespace(
                linked_upload_mode_selected=lambda: False,
                selected_upload_target=lambda: None,
            ),
            reconnect_upload_gallery=lambda: None,
            force_finish_flight=lambda on_result: force_callbacks.append(on_result) or True,
            open_watch_recovery_review=lambda: None,
            stop_and_keep_watch_pending=lambda on_persisted: False,
        )
        ui = FlightUI.__new__(FlightUI)
        ui.host = host
        ui.operation = operation
        ui.automatic_operation = None
        ui._progress_generation = 1
        ui._force_finish_pending = False
        ui._capture_recovery_results = queue.Queue()
        ui._capture_recovery_worker = None
        ui._capture_recovery_restore_attempted = False
        ui._capture_recovery_restore_pending = False
        ui._capture_recovery_retry_at = None
        ui._retained_capture = None
        ui._retained_capture_closing = False
        ui._preparing_progress = False
        ui._progress_local_mode = False
        ui._animation_running = False
        ui.report_upload_button = None
        ui.independent_operation = lambda: False
        ui.session_state = lambda: "working"
        ui.pending_revoke_intent = lambda: False
        ui.dialog_owner = lambda: root
        language = tk.StringVar(root, value="en")
        ui.ui_language = language
        host.simulator_presence = SimpleNamespace(
            flight_detected=False,
            text=lambda key, selected_language: tr(selected_language, key),
        )
        ui.capture_text = FlightUI.capture_text.__get__(ui, FlightUI)
        ui.text = FlightUI.text.__get__(ui, FlightUI)
        ui.phase_var = tk.StringVar(root, value="Finishing")
        ui.detail_var = tk.StringVar(root, value="")
        ui.time_var = tk.StringVar(root, value="")
        ui.dialog = None
        ui.progress_buttons = {}
        ui.progress_actions = None
        ui.refresh_tasks = FlightUI.refresh_tasks.__get__(ui, FlightUI)
        ui.refresh_progress_actions = FlightUI.refresh_progress_actions.__get__(
            ui, FlightUI,
        )
        ui.show_progress = FlightUI.show_progress.__get__(ui, FlightUI)
        self.addCleanup(
            self.cleanup_force_finish_progress_fixture,
            ui, root, force_callbacks,
        )
        ui.show_progress()
        window = ui.dialog
        self.assertIsNotNone(window)
        window.winfo_toplevel().geometry("900x650+10+10")
        root.update()
        capture_actions = {"watch_recovery_resume_pending", "force_stop_watch"}
        registered_actions = capture_actions | {"watch_recovery_close"}
        self.assertEqual(registered_actions, set(ui.progress_buttons))
        self.assertEqual(
            capture_actions,
            {key for key, button in ui.progress_buttons.items() if button.winfo_ismapped()},
        )
        self.assertFalse(ui.task_frame.winfo_manager())
        self.assertEqual(tr("en", "phase_draining"), ui.phase_var.get())
        self.assert_progress_controls_inside(window, ui)
        self.capture_force_finish_window(window, ui, "automatic-capture-desktop.png")

        window.winfo_toplevel().geometry("390x560+10+10")
        root.update()
        self.assertEqual(registered_actions, set(ui.progress_buttons))
        for locale in ("en", "cs", "de", "sv"):
            language.set(locale)
            ui.refresh_progress_actions()
            root.update()
            self.assertEqual(
                capture_actions,
                {key for key, button in ui.progress_buttons.items() if button.winfo_ismapped()},
            )
            self.assert_progress_controls_inside(window, ui)
        language.set("en")
        ui.refresh_progress_actions()
        root.update()
        self.capture_force_finish_window(window, ui, "automatic-capture-narrow.png")
        host.worker = None
        self.assertFalse(any(isinstance(child, tk.Toplevel) for child in root.winfo_children()))
        progress.phase = 'generating'
        ui.phase_var.set(tr('en', 'phase_generating'))
        ui.bar['value'] = progress.done * 100 / progress.total
        ui.activity_bar.start()
        ui.detail_var.set('EN, CS, DE, SV (2/10)')
        ui.time_var.set('Elapsed time: 27s · Time in this phase: 3s · Estimating…')
        ui.refresh_tasks()
        # Tick refreshes both the report rows and the new phase's actions.
        ui.refresh_progress_actions()
        root.update()
        self.assertEqual(4, len(ui.task_tree.get_children()))
        self.assertTrue(ui.task_tree.winfo_ismapped())
        self.assertFalse(any(button.winfo_ismapped() for button in ui.progress_buttons.values()))
        self.assert_progress_controls_inside(window, ui)
        last_row = ui.task_tree.bbox(ui.task_tree.get_children()[-1])
        self.assertTrue(last_row, 'The last report edition must remain visible.')
        self.assertLessEqual(last_row[1] + last_row[3], ui.task_tree.winfo_height())
        self.capture_force_finish_window(window, ui, 'finish-reports-narrow.png')
        window.winfo_toplevel().geometry('900x650+10+10')
        root.update()
        self.capture_force_finish_window(window, ui, 'finish-reports-desktop.png')
        progress.phase = 'completed'
        progress.done = progress.total
        operation.plans[0].completed = True
        operation.plans[0].receipts = {code: 'fixture-digest' for code in ('en', 'cs', 'de', 'sv')}
        ui.phase_var.set(tr('en', 'phase_completed'))
        ui.bar['value'] = 100
        ui.activity_bar.stop()
        ui.activity_bar.grid_remove()
        ui.refresh_tasks()
        ui.refresh_progress_actions()
        with mock.patch(
            'uploader.flight_ui.time.monotonic',
            return_value=AUTOCLOSE_FIXTURE_MONOTONIC_SECONDS,
        ):
            ui.refresh_autoclose()
            root.update()
            self.assertEqual(
                tr('en', 'progress_autoclose').format(seconds=3),
                ui.completion_var.get(),
            )
            self.assertTrue(ui.autoclose_frame.winfo_ismapped())
            self.capture_force_finish_window(
                window, ui, 'finish-completed-countdown.png',
            )
        ui.keep_progress_open()
        self.assertFalse(ui.autoclose_frame.winfo_manager())
        progress.phase = 'draining'
        ui.refresh_progress_actions()
        # The legacy Force finish publisher remains fenced outside recovery UI.
        ui.force_finish()
        self.assertEqual(1, len(force_callbacks))
        self.assertTrue(ui._force_finish_pending)
        self.assertFalse(any(
            button.winfo_ismapped() for button in ui.progress_buttons.values()
        ))
        callback = force_callbacks.pop(0)
        callback("pending_transport")
        del callback
        self.assertTrue(operation.cancel.is_set())
        self.assertIsNone(ui.operation)
        self.assertEqual(
            recovery_text("en", "force_finish_transport_active"),
            host.status_var.get(),
        )
        ui._retained_capture = object()
        ui.session_state = lambda: "pending"
        retained_actions = registered_actions - {"force_stop_watch"}
        for geometry in ('900x650+10+10', '390x560+10+10'):
            window.winfo_toplevel().geometry(geometry)
            ui.show_progress()
            ui.time_var.set(tr('en', 'watch_recovery_counts').format(
                sessions=1, photos=1,
            ))
            root.update()
            self.assertEqual(
                retained_actions,
                {key for key, button in ui.progress_buttons.items() if button.winfo_ismapped()},
            )
            self.assert_progress_controls_inside(window, ui)

    def cleanup_force_finish_progress_fixture(
        self, ui: FlightUI, root: tk.Tk,
        callbacks: list[Callable[[str], None]],
    ) -> None:
        """Break fixture callback/Tk cycles and destroy native widgets on Tk.

        Args:
            ui (FlightUI): Constructor-bypassed adapter used by the fixture.
            root (tk.Tk): Main-thread interpreter that owns fixture variables.
            callbacks (list[Callable[[str], None]]): Host callback references
                whose closures retain the adapter until the host reports a result.
        Returns:
            None: Releases callback and widget references before destroying Tk.
        """
        callbacks.clear()
        window = ui.dialog
        if window is not None and window.winfo_exists():
            window.destroy()
        ui.dialog = None
        ui.progress_buttons.clear()
        host = ui.host
        ui.host = None
        ui.operation = None
        ui.automatic_operation = None
        ui.progress_actions = None
        ui.task_tree = None
        ui.task_frame = None
        ui.autoclose_frame = None
        ui.completion_var = None
        ui.progress_detail_label = None
        ui.bar = None
        ui.activity_bar = None
        ui.phase_var = None
        ui.detail_var = None
        ui.time_var = None
        ui.ui_language = None
        ui.capture_text = None
        ui.text = None
        ui.refresh_tasks = None
        ui.refresh_progress_actions = None
        ui.show_progress = None
        ui.dialog_owner = None
        host.status_var = None
        host.simulator_presence = None
        host.linking_manager = None
        host.root = None
        root.destroy()

    def assert_progress_controls_inside(
        self, window: tk.Misc, ui: FlightUI,
    ) -> None:
        """Keep every currently visible action within its progress toplevel.

        Args:
            window (tk.Misc): Native progress window whose bounds are tested.
            ui (FlightUI): Progress owner with the rendered action controls.
        Returns:
            None: Fails if a visible action is clipped by the current geometry.
        """
        left = window.winfo_rootx()
        top = window.winfo_rooty()
        right = left + window.winfo_width()
        bottom = top + window.winfo_height()
        for label, button in ui.progress_buttons.items():
            if not button.winfo_ismapped():
                continue
            self.assertGreaterEqual(button.winfo_rootx(), left)
            self.assertGreaterEqual(button.winfo_rooty(), top)
            self.assertLessEqual(button.winfo_rootx() + button.winfo_width(), right)
            self.assertLessEqual(button.winfo_rooty() + button.winfo_height(), bottom)
            self.assertGreaterEqual(button.winfo_width(), button.winfo_reqwidth(), label)

    def capture_force_finish_window(
        self, window: tk.Misc, ui: FlightUI, filename: str,
    ) -> None:
        """Capture a visible progress window directly by its native HWND.

        Args:
            window (tk.Misc): Actual FlightUI progress to capture.
            ui (FlightUI): Progress owner whose visible controls are measured.
            filename (str): PNG artifact name in the hosted QA directory.
        Returns:
            None: Saves the rendered window when screenshot evidence is enabled.
        """
        window.deiconify()
        window.winfo_toplevel().attributes("-topmost", True)
        window.lift()
        window.focus_force()
        window.update()
        window.update_idletasks()
        self.assert_progress_controls_inside(window, ui)
        self.assertGreater(window.winfo_width(), 0)
        self.assertGreater(window.winfo_height(), 0)
        if not QA_DIR:
            if REQUIRE_TK:
                self.fail("Native progress screenshots require PHP_GALLERY_WATCH_RECOVERY_QA_DIR.")
            return
        destination = Path(QA_DIR)
        destination.mkdir(parents=True, exist_ok=True)
        if sys.platform == "win32":
            handle = self.native_capture_handle(window)
            image = ImageGrab.grab(window=handle)
        else:
            image = ImageGrab.grab((
                window.winfo_rootx(), window.winfo_rooty(),
                window.winfo_rootx() + window.winfo_width(),
                window.winfo_rooty() + window.winfo_height(),
            ))
        self.assertGreater(image.width, 0)
        self.assertGreater(image.height, 0)
        self.assertGreater(
            len(set(image.convert("RGB").getdata())),
            FORCE_FINISH_SCREENSHOT_COLOR_MINIMUM,
        )
        image.save(destination / filename, format="PNG")

    def assert_actions_inside(self, dialog: WatchRecoveryReviewDialog) -> None:
        """Verify visible controls remain inside the native window bounds.

        Args:
            dialog (WatchRecoveryReviewDialog): Rendered native recovery dialog.
        Returns:
            None: Fails when a visible action crosses the dialog boundary.
        """
        dialog.window.update_idletasks()
        left, top = dialog.window.winfo_rootx(), dialog.window.winfo_rooty()
        right, bottom = left + dialog.window.winfo_width(), top + dialog.window.winfo_height()
        for button in dialog.visible_action_buttons:
            x, y = button.winfo_rootx(), button.winfo_rooty()
            self.assertGreaterEqual(x, left)
            self.assertGreaterEqual(y, top)
            self.assertLessEqual(x + button.winfo_width(), right)
            self.assertLessEqual(y + button.winfo_height(), bottom)
        for label in (dialog.remote_label, dialog.local_label, dialog.status_label):
            self.assertLessEqual(int(label.cget("wraplength")), label.winfo_width())

    def test_finish_actions_delegate_and_stop_retains_cancel_state(self) -> None:
        """Keep Force Continue and Stop/keep routed through the host owner.

        Returns:
            None: Confirms no direct success or queue mutation is fabricated.
        """
        calls: list[str] = []
        cancel = threading.Event()
        host = SimpleNamespace(
            open_watch_recovery_review=lambda: calls.append("review"),
            stop_and_keep_watch_pending=lambda on_persisted: (
                calls.append("stop-retain"), on_persisted(True), True
            )[-1],
        )
        adapter = object.__new__(FlightUI)
        adapter._progress_generation = 0
        adapter._force_finish_pending = False
        adapter.host = host
        adapter.operation = SimpleNamespace(cancel=cancel, server_request_sent=False)
        adapter.detail_var = SimpleNamespace(set=lambda _value: None)
        adapter.text = lambda key: key
        adapter.force_continue_watch()
        adapter.force_stop_watch()
        self.assertEqual(["review", "stop-retain"], calls)
        self.assertTrue(cancel.is_set())
        failed_cancel = threading.Event()
        failed_details: list[str] = []
        failed = object.__new__(FlightUI)
        failed._progress_generation = 0
        failed._force_finish_pending = False
        failed.host = SimpleNamespace(
            stop_and_keep_watch_pending=lambda on_persisted: (
                on_persisted(False), True
            )[-1],
        )
        failed.operation = SimpleNamespace(cancel=failed_cancel, server_request_sent=False)
        failed.detail_var = SimpleNamespace(set=failed_details.append)
        failed.text = lambda key: key
        failed.force_stop_watch()
        self.assertFalse(failed_cancel.is_set())
        self.assertEqual(
            ["watch_stop_stopping", "watch_stop_not_persisted"], failed_details)

    def test_uncertain_finish_enters_needs_attention_without_waiting_forever(self) -> None:
        """Distinguish an unknown upload from other blocked Finish states.

        Returns:
            None: Unknown results, definitive blockers, retry waits, active
                transport and a verified terminal queue retain distinct outcomes.
        """
        cases = (
            ("uncertain", "upload", "HTTP 503; result unknown", "attention"),
            ("blocked", "prior_upload_review", "Earlier upload needs review", "attention"),
            ("auth_required", "upload", "Gallery access is required", "attention"),
            ("missing", "source", "Source file is unavailable", "attention"),
            ("retry_wait", "source", "Source path is unavailable", "attention"),
            ("retry_wait", "upload", "Temporary transport refusal", "retry"),
            ("dispatching", "upload", "Request is still active", "active"),
        )
        for state, phase, reason, outcome in cases:
            with self.subTest(state=state, phase=phase), tempfile.TemporaryDirectory() as directory:
                queue_path = Path(directory) / "watch-drain.json"
                item = {
                    "sequence": 444, "state": state, "phase": phase,
                    "source": {"path": str(Path(directory) / "pending.png")},
                    "reason": reason,
                }
                retry_at = time.time() + FINISH_TEST_DEADLINE_SECONDS
                if outcome == "retry":
                    item["next_retry_at"] = retry_at
                queue_path.write_text(json.dumps({
                    "pending": ["head"], "items": [item],
                }), encoding="utf-8")
                phases: list[tuple[str, str]] = []
                operation = SimpleNamespace(
                    wants_revoke=False,
                    plans=[SimpleNamespace(
                        directory=Path(directory), abandoned=False,
                        reports_enabled=False,
                    )],
                    update=lambda phase, detail="": phases.append((phase, detail)),
                )
                transport_active = threading.Event()
                if outcome in {"attention", "active"}:
                    transport_active.set()
                alive_worker = SimpleNamespace(
                    is_alive=lambda: True, drain_manifest=queue_path,
                    _transport_active=transport_active,
                )
                host = SimpleNamespace(
                    worker=alive_worker,
                    utc_sync=SimpleNamespace(is_alive=lambda: False),
                    semantic_ai_install_running=False,
                )
                adapter = object.__new__(FlightUI)
                adapter._progress_generation = 0
                adapter._force_finish_pending = False
                adapter.operation = operation
                adapter.host = host
                adapter.recorder = None
                adapter.resume_workers = []
                deadline = (
                    time.monotonic() - 1 if outcome in {"retry", "active"}
                    else time.monotonic() + FINISH_TEST_DEADLINE_SECONDS
                )
                error_type = TimeoutError if outcome in {"retry", "active"} else RuntimeError
                with (
                    mock.patch("uploader.flight.ui.progress.current_language", return_value="en"),
                    self.assertRaises(error_type) as raised,
                ):
                    adapter.wait_for_workers(threading.Event(), deadline)

                self.assertEqual("draining", phases[0][0])
                self.assertIn("#444 pending.png: " + state, phases[0][1])
                self.assertIn(reason, phases[0][1])
                self.assertTrue(alive_worker.is_alive())
                self.assertEqual(outcome in {"attention", "active"}, transport_active.is_set())
                if outcome == "attention":
                    heading = (
                        recovery_text("en", "watch_needs_attention")
                        if state == "uncertain" else tr("en", "phase_error")
                    )
                    self.assertEqual("error", phases[-1][0])
                    self.assertTrue(str(raised.exception).startswith(heading + ": "))
                else:
                    self.assertEqual("draining", phases[-1][0])
                    self.assertIsInstance(raised.exception, TimeoutError)
                    if outcome == "retry":
                        retry_label = recovery_text("en", "watch_retry_at").format(
                            timestamp=time.strftime(
                                "%Y-%m-%d %H:%M:%S", time.localtime(retry_at),
                            ),
                        )
                        self.assertIn(retry_label, phases[0][1])

        with tempfile.TemporaryDirectory() as directory:
            queue_path = Path(directory) / "watch-drain.json"
            queue_path.write_text(json.dumps({
                "schema_version": 2, "pending": [], "frozen": True,
                "cutoff": time.time(), "completed": True,
                "items": [{"sequence": 444, "state": "acknowledged",
                           "source": {"path": str(Path(directory) / "pending.png")}}],
            }), encoding="utf-8")
            phases: list[tuple[str, str]] = []
            operation = SimpleNamespace(
                wants_revoke=False,
                plans=[SimpleNamespace(
                    directory=Path(directory), abandoned=False,
                    reports_enabled=False,
                )],
                update=lambda phase, detail="": phases.append((phase, detail)),
            )
            host = SimpleNamespace(
                worker=None,
                utc_sync=SimpleNamespace(is_alive=lambda: False),
                semantic_ai_install_running=False,
            )
            adapter = object.__new__(FlightUI)
            adapter.operation = operation
            adapter.host = host
            adapter.recorder = None
            adapter.resume_workers = []
            adapter.import_bindings = SimpleNamespace(entries=lambda: {})
            adapter.wait_for_workers(
                threading.Event(), time.monotonic() + FINISH_TEST_DEADLINE_SECONDS,
            )
            self.assertEqual([], phases)

    def capture(self, dialog: WatchRecoveryReviewDialog, filename: str) -> None:
        """Save one rendered native dialog size when QA capture is configured.

        Args:
            dialog (WatchRecoveryReviewDialog): Dialog and evidence widgets to capture.
            filename (str): Desktop or narrow screenshot basename.
        Returns:
            None: Writes a PNG artifact when the QA directory is configured.
        """
        if not QA_DIR:
            if REQUIRE_TK:
                self.fail("Native Tk screenshots require PHP_GALLERY_WATCH_RECOVERY_QA_DIR.")
            return
        destination = Path(QA_DIR)
        destination.mkdir(parents=True, exist_ok=True)
        window = dialog.window
        window.deiconify()
        window.winfo_toplevel().attributes("-topmost", True)
        window.lift()
        window.focus_force()
        window.update()
        window.update_idletasks()
        self.assertTrue(dialog.details.winfo_ismapped())
        self.assertGreater(dialog.details.winfo_width(), 0)
        self.assertGreater(dialog.details.winfo_height(), 0)
        detail_text = dialog.details.get("1.0", "end-1c")
        self.assertIsNotNone(dialog.snapshot)
        details_template = dialog.text("watch_recovery_file_details")
        target_heading = details_template.split(
            "{binding}", 1,
        )[0].rsplit("\n", 1)[-1]
        attempts_retry_line = details_template.rsplit("\n", 1)[-1]
        next_retry_at = getattr(dialog.snapshot, "next_retry_at", 0.0)
        attempts = getattr(dialog.snapshot, "attempts", 0)
        retry_at = (
            time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(
                next_retry_at,
            )) if next_retry_at
            else dialog.text("watch_recovery_none")
        )
        attempts_retry_heading = attempts_retry_line.format(
            attempts=attempts, retry_at=retry_at,
        )
        self.assertIn("SHA-256:", detail_text)
        self.assertIn(target_heading, detail_text)
        self.assertIn(attempts_retry_heading, detail_text)
        self.assertIn(dialog.snapshot.target_binding, detail_text)
        self.assertIn(dialog.snapshot.sha256[:16], detail_text)
        self.assertIn("#444", dialog.local_var.get())
        self.assertEqual(
            ttk.Style(window).lookup("TFrame", "background"),
            dialog.details.cget("background"),
        )
        canvas_top = dialog.canvas.winfo_rooty()
        canvas_bottom = canvas_top + dialog.canvas.winfo_height()
        details_top = dialog.details.winfo_rooty()
        details_bottom = details_top + dialog.details.winfo_height()
        self.assertGreater(details_bottom, canvas_top)
        self.assertLess(details_top, canvas_bottom)
        try:
            if sys.platform == "win32":
                capture_handle = self.native_capture_handle(window)
                image = ImageGrab.grab(window=capture_handle)
            else:
                x, y = window.winfo_rootx(), window.winfo_rooty()
                image = ImageGrab.grab((
                    x, y, x + window.winfo_width(), y + window.winfo_height(),
                ))
        finally:
            window.winfo_toplevel().attributes("-topmost", False)
        self.assertGreater(image.width, 0)
        self.assertGreater(image.height, 0)
        colors = image.convert("RGB").getdata()
        def matches_marker(pixel: tuple[int, int, int],
                           marker: tuple[int, int, int]) -> bool:
            """Compare one pixel with a known recovery preview marker.

            Args:
                pixel (tuple[int, int, int]): Captured RGB pixel.
                marker (tuple[int, int, int]): Expected fixture RGB value.
            Returns:
                bool: True when all channels fall within screenshot tolerance.
            """
            return all(
                abs(actual - expected) <= PREVIEW_MARKER_TOLERANCE
                for actual, expected in zip(pixel, marker)
            )

        self.assertTrue(any(
            matches_marker(pixel, LOCAL_PREVIEW_MARKER)
            or matches_marker(pixel, REMOTE_PREVIEW_MARKER)
            for pixel in colors
        ), "Captured window image has no recovery preview marker.")
        image.save(destination / filename)

    def native_capture_handle(self, window: tk.Misc) -> int:
        """Resolve and validate the actual top-level Windows window handle.

        Args:
            window (tk.Misc): Native recovery dialog to capture.
        Returns:
            int: Valid top-level HWND accepted by Pillow ImageGrab.
        Raises:
            AssertionError: Tk does not map to a valid Win32 top-level window.
        """
        user32 = ctypes.windll.user32
        user32.GetAncestor.argtypes = [wintypes.HWND, wintypes.UINT]
        user32.GetAncestor.restype = wintypes.HWND
        user32.IsWindow.argtypes = [wintypes.HWND]
        user32.IsWindow.restype = wintypes.BOOL
        child_handle = wintypes.HWND(window.winfo_id())
        root_handle = user32.GetAncestor(child_handle, WIN32_GA_ROOT)
        self.assertTrue(root_handle)
        self.assertTrue(user32.IsWindow(root_handle))
        return int(root_handle)


if __name__ == "__main__":
    unittest.main()
