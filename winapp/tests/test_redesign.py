# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Verify deterministic Windows uploader redesign behavior.
# Responsibilities:
#   - Exercise import, state and interface helpers without a live gallery server.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/tests/test_redesign.py
#
# Author:
#   Rudolf Klusal
#
# License:
#   MIT License (see LICENSE file in repository)
#
# Notes:
#   - Keep comments and docstrings intact when modifying this file.
"""Focused deterministic tests for the Windows uploader redesign."""

import importlib.machinery
import importlib.util
import hashlib
import io
import json
import email.message
import multiprocessing
import os
import queue
import shutil
import socket
import sys
import tempfile
import threading
import time
import types
from dataclasses import replace
from typing import Callable, NoReturn, Optional
from urllib import error, parse
import unittest
from watcher_test_support import initialize_watcher_fixture
from unittest import mock
import zipfile
from pathlib import Path

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

import logging
from logging.handlers import RotatingFileHandler

try:
    from PIL import Image, ImageDraw
except ImportError:
    Image = None

from uploader import http_transport, ui_theme
from uploader import flight_jobs, flight_workflow, linked_upload, macos_mode, ui_layout
from uploader import launcher
from uploader.ai import dependencies as ai_dependencies
from uploader.ai import heartbeat as ai_heartbeat
from uploader.ai import image_analysis as ai_image_analysis
from uploader.ai import worker as ai_worker
from uploader.imports import manual_upload as manual_upload_owner
from uploader.imports import policy as import_policy
from uploader.imports import preflight as preflight_owner
from uploader.watcher import runtime
from uploader.watcher import state as watcher_state
from uploader.watcher import configuration as watcher_configuration
from uploader.watcher.ui import imports_activity as watcher_ui_imports
from uploader.watcher.ui import photos_connection
from uploader.watcher.ui import support as watcher_ui_support
from uploader.watcher.ui import watcher as watcher_ui_watcher
from uploader.watcher.ui.event_pump import TkEventPump
from uploader.watcher.capture_session import (
    TkCaptureEventQueue, offer_capture_observation, publish_capture_control,
)
from uploader.watcher.workers import watcher as watcher_workers
from uploader.watcher.workers import common as watch_common, thumbnails
from uploader.game_context import GameContext
from uploader.gallery_lightbox import PhotoLightbox
from uploader.linking import UPLOAD_SCOPE, linking_issuer
from uploader.mode_coordinator import (
    ModeCoordinator,
    ModeCoordinatorError,
    ModeConfigPort,
    ModeVaultPort,
)
from uploader.upload_mode import (
    ModeRecord,
    encode_mode_record,
    profile_path_digest,
    UploadModeError,
    resolve_mode,
)
from uploader.config import CONFIG_SCHEMA_VERSION, DEFAULTS, migrate_config_payload
from uploader.linking import LinkedGallery, LinkingSession
from uploader.linking import LinkedGalleryPage
from uploader.gallery_catalogue_cache import (
    GalleryCatalogueCache, GalleryCatalogueSnapshot, GalleryCatalogueWriter,
)
from uploader.diagnostics import redact_text
from uploader.discovery import ArchiveLimits, cleanup_stale_staging, discover_folder, discover_selected_files, stage_zip_archive
from uploader.flight_jobs import ImportBindings
from uploader.linked_create import BoundCreateReceipt
from uploader.media import detect_suffix_capabilities, probe_file
from uploader.models import ImportItem, ImportJob, JsonValue, RECOVERABLE_ITEM_STATES
from uploader import photos_workspace
from uploader.state_store import (
    JobStateStore, atomic_write_json, default_upload_state, load_upload_state,
)

# Purpose: Bound synchronization with the fixture's blocked heartbeat request.
# Type: float. Units: seconds. Scope: one in-memory heartbeat synchronization.
# Consumers: heartbeat regression. Rationale: five seconds permits loaded CI
# workers to schedule without letting a failed fixture wait indefinitely.
TEST_HEARTBEAT_WAIT_SECONDS = 5.0

# Purpose: Keep the synthetic Watcher producer ahead of the paused Tk reader.
# Type: int. Units: current queue snapshots. Scope: one event queue regression.
# Consumers: test_tk_capture_queue_coalesces_snapshots_without_reordering_controls
# and test_tk_queue_real_projection_pressure_keeps_controls_and_activity.
# Rationale: A thousand offers exercise sustained coalescing without waiting.
TEST_TK_CAPTURE_SNAPSHOT_COUNT = 1000

# Purpose: Admit the fixture's already complete manual source without a delay.
# Type: float. Units: seconds. Scope: the manual Import retention regression.
# Consumers: MediaJobLifecycleTests manual FIFO configuration.
# Rationale: Zero avoids a stability wait for immutable test-authored bytes;
# the production Watcher stability preference remains unchanged.
TEST_IMPORT_STABLE_SECONDS = 0.0

# Purpose: Give black-bar trimming a known symmetric fixture boundary.
# Type: tuple[int, int]; Units: pixels; Scope: source-raster edge policy test.
# Consumers: PhotoPresentationPolicyTests.test_symmetric_black_edges_are_trimmed.
# Rationale: 120 by 100 makes the 10 px bars safely exceed the minimum width.
TEST_BLACK_BAR_IMAGE_SIZE = (120, 100)

# Purpose: Define clear symmetric letterbox bars in the trim fixture.
# Type: int; Units: pixels; Scope: synthetic source-raster edge test.
# Consumers: PhotoPresentationPolicyTests.
# Rationale: Ten pixel bands exceed the minimum while remaining under 12%.
TEST_BLACK_BAR_WIDTH = 10

# Purpose: Represent matched black sides around a dim flat photo scene.
# Type: tuple[int, int]. Units: pixels. Scope: low-texture matte regression.
# Consumers: PhotoPresentationPolicyTests flat-matte regression.
# Rationale: The 250 by 90 frame gives 20 px sides and a 21:9 interior.
TEST_FLAT_DARK_MATTE_SIZE = (250, 90)

# Purpose: Give the synthetic flat-scene mattes a known symmetric width.
# Type: int. Units: pixels. Scope: low-texture matte regression.
# Consumers: PhotoPresentationPolicyTests flat-matte regression.
# Rationale: 20 px yields a visible paired band within the 30% scan cap.
TEST_FLAT_DARK_MATTE_WIDTH = 20

# Purpose: Exercise a common 4:3 frame letterboxed inside a 16:9 raster.
# Type: tuple[int, int]; Units: pixels; Scope: combined matte fixture.
# Consumers: PhotoPresentationPolicyTests.
# Rationale: Side mattes are 12.5%; top mattes are 12.5%.
TEST_COMBINED_MATTE_SIZE = (160, 90)


def load_main_module() -> types.ModuleType:
    """Load the compatibility entry point without starting Tkinter.

    Returns:
        types.ModuleType: Executed uploader module used by the regression fixtures.
    """
    path = WINAPP_DIR / "gallery_watch_upload.pyw"
    loader = importlib.machinery.SourceFileLoader("gallery_watch_upload_test", str(path))
    spec = importlib.util.spec_from_loader(loader.name, loader)
    if spec is None:
        raise RuntimeError("Unable to create test module spec")
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


MAIN = load_main_module()


class WatcherAppMock(mock.Mock):
    """Provide class-dispatched Watcher helpers on isolated application mocks."""

    _watch_start_pending = False
    _watch_start_dispatching = False
    _watch_start_cleanup_owner = None
    _watch_start_thread = None
    _watch_start_result = None
    _watch_start_mode_work = None
    _watch_start_stale_results = None
    _watcher_key_checking = False

    def watcher_reset_blocked(self) -> bool:
        """Use the production reset fence when Watcher methods receive this mock.

        Returns:
            bool: Whether the fixture host has a pending or invalid reset.
        """
        return MAIN.WatcherApp.watcher_reset_blocked(self)

    def _watcher_start_owner_retained(self) -> bool:
        """Use the production predicate for physically retained preparation.

        Returns:
            bool: Whether Watcher start work still owns physical resources.
        """
        return MAIN.WatcherApp._watcher_start_owner_retained(self)

    def _show_watch_start_blocker(self, message: str) -> None:
        """Route startup admission feedback through the production helper.

        Args:
            message (str): Localized reason the Watcher action is blocked.

        Returns:
            None: Shows the existing concise startup status.
        """
        MAIN.WatcherApp._show_watch_start_blocker(self, message)

    def _publish_connection_text(
        self, field: str, message: str, **fields: str,
    ) -> None:
        """Route connection text through the real Watcher presentation helper.

        Args:
            field (str): Stable status or detail field to update.
            message (str): Source-language connection text.
            **fields (str): Optional values interpolated into the message.

        Returns:
            None: Updates this mock host through production behavior.
        """
        MAIN.WatcherApp._publish_connection_text(self, field, message, **fields)

    def _watcher_connection_selected(self) -> bool:
        """Use the real Watcher profile selection predicate on this mock.

        Returns:
            bool: Whether the current shared destination may feed Watcher.
        """
        return MAIN.WatcherApp._watcher_connection_selected(self)

    def _flush_visible_log(self) -> None:
        """Use the real bounded log flush when production event dispatch calls it.

        Returns:
            None: Appends any retained visible lines to the fixture text widget.
        """
        MAIN.WatcherApp._flush_visible_log(self)

    def _start_watcher(
        self, *, contextual_target: linked_upload.LinkedUploadTarget | None = None,
    ) -> None:
        """Delegate worker preparation to the real Watcher owner.

        Args:
            contextual_target (LinkedUploadTarget | None): Captured Photos
                target, or None for ordinary Watcher startup.

        Returns:
            None: Keeps lifecycle setup aligned with production behavior.
        """
        MAIN.WatcherApp._start_watcher(self, contextual_target=contextual_target)


def initialize_event_pump_fixture(app: MAIN.WatcherApp) -> None:
    """Give a constructor-bypassed host the real bounded event dispatcher.

    Args:
        app (MAIN.WatcherApp): Watcher host or mock used for one event test.

    Returns:
        None: Pump state is initialized and batch dispatch resolves to production.
    """
    root = getattr(app, "root", None)
    if root is None:
        root = mock.Mock()
        app.root = root
    app._drain_running = False
    app._event_pump = TkEventPump(root)
    app._event_drain_last_count = 0
    app._event_drain_total_count = 0
    app._event_drain_yield_count = 0
    app._event_drain_last_ms = 0.0
    app._event_drain_max_ms = 0.0
    app._activity_drawer_flush_count = 0
    app._pending_log_lines = []
    app._activity_tab_selected = False
    app._drain_event_batch = MAIN.WatcherApp._drain_event_batch.__get__(
        app, MAIN.WatcherApp,
    )
    app.refresh_contextual_watcher_copy = mock.Mock()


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

    def test_gallery_divider_host_bridge_persists_only_local_identity_state(self) -> None:
        """Round-trip the production host callbacks without any online write.

        Returns:
            None: A recreated host restores the saved per-gallery share from
                its real local view file; other accounts/sites remain isolated.
        """
        with tempfile.TemporaryDirectory() as directory, \
                mock.patch.object(watcher_state, 'CONFIG_DIR', Path(directory)):
            app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
            app.linking_manager = mock.Mock()
            session = mock.Mock(spec=LinkingSession)
            app.linking_manager.photos_site_identity.return_value = (
                'https://gallery.example.test', 7,
            )
            # 437 is an interior persisted share, distinct from auto/default.
            self.assertTrue(app.save_photos_folder_split(session, 11, 437))
            path = app._photos_tree_state_path(session)
            view_path = path.with_name(path.stem + '.view.json')
            document = json.loads(view_path.read_text(encoding='utf-8'))
            self.assertEqual({'11': '437'}, document['folder_splits'])
            restored = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
            restored.linking_manager = app.linking_manager
            self.assertEqual(437, restored.load_photos_folder_split(session, 11))
            self.assertIsNone(restored.load_photos_folder_split(session, 12))
            for identity in (('https://gallery.example.test', 8),
                             ('https://other.example.test', 7), None):
                app.linking_manager.photos_site_identity.return_value = identity
                self.assertIsNone(restored.load_photos_folder_split(session, 11))
            self.assertFalse(restored.save_photos_folder_split(session, 11, 600))
            self.assertEqual(document, json.loads(view_path.read_text(encoding='utf-8')))
            self.assertEqual([], session.mock_calls)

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

    def test_window_save_captures_pending_inspector_preference(self) -> None:
        """Save a right-sash drag even before its debounce callback fires.

        Returns:
            None: Closing or resizing the main window persists the desired
                inspector preference instead of transient pane geometry.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ui-layout.json"
            initial = ui_layout.ViewLayoutState(1000, 700, 20, 30, "normal", 210)
            ui_layout._write_ui_layout(path, initial)
            app = object.__new__(MAIN.WatcherApp)
            app.root = types.SimpleNamespace(
                state=lambda: "normal",
                attributes=lambda *_args: False,
                winfo_viewable=lambda: 1,
                winfo_width=lambda: 1000,
                winfo_height=lambda: 700,
                winfo_x=lambda: 20,
                winfo_y=lambda: 30,
            )
            app.exiting = False
            app._ui_layout_save_after = None
            app._ui_layout_path = path
            app._ui_layout_state = initial
            app._ui_layout_writer = ui_layout.AsyncLayoutWriter(path)
            app._ui_layout_generation = 0
            self.addCleanup(app._ui_layout_writer.seal)
            app.photos_workspace = types.SimpleNamespace(
                current_tree_width=lambda: None,
                current_info_width=lambda: 447,
            )
            with mock.patch.object(
                photos_connection, "_layout_display_bounds",
                return_value=(0, 0, 1600, 900),
            ):
                app._save_ui_layout_now()
            self.assertTrue(app._ui_layout_writer.flush(
                app._ui_layout_generation, TEST_HEARTBEAT_WAIT_SECONDS,
            ))
            loaded = ui_layout._read_ui_layout(
                path, (0, 0, 1600, 900), (840, 500),
            )

        self.assertEqual(447, loaded.photos_info_width)


    def test_window_saver_preserves_normal_rect_while_zoomed_or_hidden(self) -> None:
        """Save maximize state without replacing normal geometry with transient data.

        Returns:
            None: A later normal state updates geometry, while hidden state does not.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "ui-layout.json"
            initial = ui_layout.ViewLayoutState(1000, 700, 25, 40, "normal", 330)
            ui_layout._write_ui_layout(path, initial)

            fake_root = types.SimpleNamespace(
                state=lambda: "zoomed",
                attributes=lambda *_args: False,
                winfo_viewable=lambda: 1,
                winfo_width=lambda: 1600,
                winfo_height=lambda: 900,
                winfo_x=lambda: 0,
                winfo_y=lambda: 0,
                winfo_vrootx=lambda: 0,
                winfo_vrooty=lambda: 0,
                winfo_vrootwidth=lambda: 1600,
                winfo_vrootheight=lambda: 900,
            )
            app = object.__new__(MAIN.WatcherApp)
            app.root = fake_root
            app.exiting = False
            app._ui_layout_save_after = None
            app._ui_layout_path = path
            app._ui_layout_state = initial
            app._ui_layout_writer = ui_layout.AsyncLayoutWriter(path)
            app._ui_layout_generation = 0
            self.addCleanup(app._ui_layout_writer.seal)
            app.photos_workspace = types.SimpleNamespace(
                current_tree_width=lambda: None,
            )

            with mock.patch.object(
                photos_connection, "_layout_display_bounds",
                return_value=(0, 0, 1600, 900),
            ):
                app._save_ui_layout_now()
                self.assertTrue(app._ui_layout_writer.flush(
                    app._ui_layout_generation, TEST_HEARTBEAT_WAIT_SECONDS,
                ))
                self.assertEqual(
                    ui_layout.ViewLayoutState(1000, 700, 25, 40, "zoomed", 330),
                    ui_layout._read_ui_layout(path, (0, 0, 1600, 900), (840, 500)),
                )
                self.assertEqual(330, app._ui_layout_state.photos_tree_width)

                fake_root.state = lambda: "iconic"
                fake_root.winfo_viewable = lambda: 0
                app._save_ui_layout_now()
                self.assertEqual(
                    ui_layout.ViewLayoutState(1000, 700, 25, 40, "zoomed", 330),
                    ui_layout._read_ui_layout(path, (0, 0, 1600, 900), (840, 500)),
                )

                fake_root.state = lambda: "normal"
                fake_root.winfo_viewable = lambda: 1
                fake_root.winfo_width = lambda: 1100
                fake_root.winfo_height = lambda: 760
                fake_root.winfo_x = lambda: 80
                fake_root.winfo_y = lambda: 90
                app._save_ui_layout_now()

            self.assertTrue(app._ui_layout_writer.flush(
                app._ui_layout_generation, TEST_HEARTBEAT_WAIT_SECONDS,
            ))
            self.assertEqual(
                ui_layout.ViewLayoutState(1100, 760, 80, 90, "normal", 330),
                ui_layout._read_ui_layout(path, (0, 0, 1600, 900), (840, 500)),
            )

            fake_root.state = lambda: "iconic"
            fake_root.winfo_width = lambda: 1150
            fake_root.winfo_height = lambda: 770
            fake_root.winfo_x = lambda: -32000
            fake_root.winfo_y = lambda: -32000
            app._save_ui_layout_now(allow_iconic=True)
            self.assertTrue(app._ui_layout_writer.flush(
                app._ui_layout_generation, TEST_HEARTBEAT_WAIT_SECONDS,
            ))
            self.assertEqual(
                ui_layout.ViewLayoutState(1150, 770, 80, 90, "normal", 330),
                ui_layout._read_ui_layout(path, (0, 0, 1600, 900), (840, 500)),
            )


class PhotosInspectorPreferenceTests(unittest.TestCase):
    """Keep desired right-pane width independent of temporary geometry."""

    def test_current_width_prefers_a_pending_drag_value(self) -> None:
        """Expose the captured drag width before delayed disk persistence.

        Returns:
            None: A pending value wins over the last settled preference, then
                the saved desired value remains available when pending clears.
        """
        workspace = photos_workspace.PhotosWorkspace.__new__(
            photos_workspace.PhotosWorkspace,
        )
        workspace._pending_info_width = 447
        workspace._preferred_info_width = 250

        self.assertEqual(447, workspace.current_info_width())
        workspace._pending_info_width = None
        self.assertEqual(250, workspace.current_info_width())


class PhotosCatalogueHostTests(unittest.TestCase):
    """Keep Photos persistence, progress and host identity boundaries intact."""

    def test_partial_pages_survive_restart_without_dropping_known_rows(self) -> None:
        """Retain previous unmounted rows and new metadata before the last page.

        Returns:
            None: Restarted disk reads retain additions and renamed rows after
                a later page fails; only a complete live pass prunes absence.
        """
        prior = GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Previous parent'),
            LinkedGallery(2, 1, 'Previously visible child'),
        ), 'a' * 64)
        renamed = LinkedGallery(1, None, 'Renamed parent')
        added = LinkedGallery(3, 1, 'New child')
        workspace = mock.Mock()
        workspace._photo_diagnostic_lock = threading.Lock()
        workspace._catalogue_cache_snapshot = prior
        # Only the parent has reached Tk's current mount slice. The saved child
        # still belongs to the last-known tree and must survive the next save.
        workspace._galleries = {1: prior.galleries[0]}
        workspace._fresh_catalogue_ids = set()
        workspace._children_by_parent = {}
        workspace._pages_this_pass = 0
        workspace._catalogue_paused_for_preview = True
        workspace._remember_catalogue_progress.side_effect = lambda: (
            photos_workspace.PhotosWorkspace._remember_catalogue_progress(
                workspace,
            )
        )
        photos_workspace.PhotosWorkspace._accept_page(
            workspace, LinkedGalleryPage((renamed, added), 3),
        )
        snapshot = workspace._catalogue_cache_snapshot
        self.assertEqual(
            (renamed, prior.galleries[1], added), snapshot.galleries,
        )
        self.assertIsNone(snapshot.revision)
        workspace._queue_catalogue_snapshot_save.assert_called_once_with(snapshot)
        photos_workspace.PhotosWorkspace._accept_page(workspace, None)
        self.assertIs(snapshot, workspace._catalogue_cache_snapshot)

        with tempfile.TemporaryDirectory() as directory:
            cache = GalleryCatalogueCache(
                Path(directory) / 'catalogue',
                hashlib.sha256(b'partial catalogue fixture').hexdigest(),
            )
            self.assertTrue(cache.save(snapshot))
            reopened = GalleryCatalogueCache(cache._directory, cache._binding)
            self.assertEqual(snapshot, reopened.load())

    def test_progress_during_full_mount_keeps_confirmed_unmounted_rows(self) -> None:
        """Keep full-response metadata when creation arrives during UI batches.

        Returns:
            None: A confirmed new child extends the snapshot without restoring
                removed rows or replacing unmounted renamed descriptors.
        """
        confirmed = (
            LinkedGallery(1, None, 'Confirmed new parent title'),
            LinkedGallery(2, 1, 'Confirmed unmounted child'),
        )
        created = LinkedGallery(4, 1, 'Created during mounting')
        workspace = mock.Mock()
        workspace._catalogue_cache_snapshot = GalleryCatalogueSnapshot(
            confirmed, 'c' * 64,
        )
        # These distinct IDs model an old row, an absent server row, and the
        # confirmed creation. Only the creation has current live proof so far.
        workspace._galleries = {
            1: LinkedGallery(1, None, 'Old visible title'),
            3: LinkedGallery(3, None, 'Removed on server'),
            4: created,
        }
        workspace._fresh_catalogue_ids = {4}
        photos_workspace.PhotosWorkspace._remember_catalogue_progress(workspace)
        self.assertEqual(
            (*confirmed, created),
            workspace._catalogue_cache_snapshot.galleries,
        )
        self.assertIsNone(workspace._catalogue_cache_snapshot.revision)
        workspace._queue_catalogue_snapshot_save.assert_called_once_with(
            workspace._catalogue_cache_snapshot,
        )

    def test_accepted_catalogue_writes_finish_after_workspace_teardown(self) -> None:
        """Drain the newest pending metadata after session and UI teardown.

        Returns:
            None: One daemon owner finishes both serialized snapshots after the
                originating workspace is detached, without requiring the UI or
                network session to remain alive.
        """
        first = GalleryCatalogueSnapshot((LinkedGallery(1, None, 'First'),))
        latest = GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Renamed'),
            LinkedGallery(2, 1, 'Visible before closing'),
        ))
        started = threading.Event()
        release = threading.Event()
        latest_saved = threading.Event()
        workspace = mock.Mock()
        workspace._catalogue_cache = mock.Mock()
        workspace._session = object()
        workspace._destroyed = False
        workspace._cancel = threading.Event()
        workspace._catalogue_cache_writer = GalleryCatalogueWriter()

        def save(snapshot: GalleryCatalogueSnapshot) -> bool:
            """Hold the first write while a newer snapshot is coalesced.

            Args:
                snapshot (GalleryCatalogueSnapshot): Accepted display hints.
            Returns:
                bool: True after the controlled local writer is released.
            """
            if snapshot is first:
                started.set()
                if not release.wait(TEST_HEARTBEAT_WAIT_SECONDS):
                    raise TimeoutError('Catalogue writer was not released.')
            if snapshot is latest:
                latest_saved.set()
            return True

        workspace._catalogue_cache.save.side_effect = save
        photos_workspace.PhotosWorkspace._queue_catalogue_snapshot_save(
            workspace, first,
        )
        writer = None
        try:
            self.assertTrue(started.wait(TEST_HEARTBEAT_WAIT_SECONDS))
            writer = GalleryCatalogueWriter._process_worker
            self.assertIsNotNone(writer)
            assert writer is not None
            self.assertTrue(writer.daemon)
            photos_workspace.PhotosWorkspace._queue_catalogue_snapshot_save(
                workspace, latest,
            )
            workspace._destroyed = True
            workspace._cancel.set()
            workspace._session = None
        finally:
            release.set()
            if writer is not None:
                writer.join(TEST_HEARTBEAT_WAIT_SECONDS)
        self.assertIsNotNone(writer)
        assert writer is not None
        self.assertFalse(writer.is_alive())
        self.assertTrue(latest_saved.is_set())
        self.assertEqual(
            [mock.call(first), mock.call(latest)],
            workspace._catalogue_cache.save.call_args_list,
        )
        self.assertIsNone(GalleryCatalogueWriter._process_worker)
        self.assertIsNone(GalleryCatalogueWriter._process_pending)

    def test_photos_workspace_receives_account_bound_catalogue_owners(self) -> None:
        """Pass the host persistence owners without bypassing identity checks.

        Returns:
            None: Workspace callbacks stay bound to WatcherApp and the cache
                factory receives only verified account and approved scope data.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app._ui_layout_state = ui_layout.ViewLayoutState(
            1100, 760, 20, 30, 'normal', 210,
        )
        app._canvas_grid_enabled_at_startup = True
        address = mock.Mock()
        address.trace_add.return_value = 'photos-address-trace'
        app.linking_manager = types.SimpleNamespace(
            photos_session=mock.Mock(),
            linked_address=address,
            photos_site_identity=mock.Mock(
                return_value=('https://gallery.example/Galerie', 7),
            ),
        )
        app.flights = types.SimpleNamespace(
            ui_language=mock.Mock(get=mock.Mock(return_value='en')),
            toggle_simbrief=mock.Mock(),
        )
        app.events = mock.Mock()
        app.open_photos = mock.Mock()
        app.manage_gallery_link = mock.Mock()
        app.open_gallery_watcher = mock.Mock()
        app.simbrief_available = mock.Mock(return_value=False)
        app.load_photos_tree_state = mock.Mock(return_value={})
        app.save_photos_tree_state = mock.Mock()
        app.load_photos_selected_gallery = (
            MAIN.WatcherApp.load_photos_selected_gallery.__get__(
                app, MAIN.WatcherApp,
            )
        )
        app.save_photos_selected_gallery = (
            MAIN.WatcherApp.save_photos_selected_gallery.__get__(
                app, MAIN.WatcherApp,
            )
        )
        app.photos_catalogue_cache = MAIN.WatcherApp.photos_catalogue_cache.__get__(
            app, MAIN.WatcherApp,
        )
        app.load_photos_tree_width = mock.Mock(return_value=210)
        app.save_photos_tree_width = mock.Mock()
        app.save_photos_info_width = mock.Mock()
        app._sync_watcher_recording = mock.Mock()
        parent = mock.Mock()
        workspace = mock.Mock()
        with mock.patch.object(
            photos_connection, 'PhotosWorkspace', return_value=workspace,
        ) as build:
            MAIN.WatcherApp.build_photos_tab(app, parent)

        kwargs = build.call_args.kwargs
        self.assertIs(kwargs['canvas_grid_enabled'], True)
        self.assertIs(app, kwargs['load_selected_gallery'].__self__)
        self.assertIs(app, kwargs['save_selected_gallery'].__self__)
        self.assertIs(app, kwargs['load_card_format'].__self__)
        self.assertIs(app, kwargs['save_card_format'].__self__)
        self.assertEqual(250, kwargs['load_info_width']())
        self.assertIs(app.save_photos_info_width, kwargs['save_info_width'])
        cache_factory = kwargs['catalogue_cache']
        cache = mock.Mock()
        session = mock.Mock()
        session.approved_scope.return_value = 'galleries'
        with mock.patch.object(
            photos_connection.GalleryCatalogueCache, 'for_current_user',
            return_value=cache,
        ) as create_cache:
            self.assertIs(cache, cache_factory(session))
        create_cache.assert_called_once_with(
            'https://gallery.example/Galerie', 7, 'galleries',
        )
        workspace.grid.assert_called_once_with(row=0, column=0, sticky='nsew')
        app._sync_watcher_recording.assert_called_once_with()


class WatcherGalleryDisplayTests(unittest.TestCase):
    """Verify Photos navigation and the worker-owned header display headlessly."""

    def test_gallery_watcher_start_keeps_the_photos_tab(self) -> None:
        """Prepare capture through the existing owner without selecting Watcher.

        Returns:
            None: The exact session/gallery is handed off and no tab is changed.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.updates = mock.Mock(blocked=mock.Mock(return_value=False))
        app._watch_start_pending = False
        app._contextual_watch_target = None
        app.flights = mock.Mock(session_state=mock.Mock(return_value="idle"))
        app._set_watch_start_activity = mock.Mock()
        app.status_var = mock.Mock()
        app.select_tab = mock.Mock()
        app.linking_manager = mock.Mock()
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        gallery = LinkedGallery(1, None, "Capture gallery")
        with tempfile.TemporaryDirectory() as directory:
            app.watched_folder_var = mock.Mock(get=mock.Mock(return_value=directory))
            app.open_gallery_watcher(session, gallery)
        app.select_tab.assert_not_called()
        self.assertEqual(
            (session, gallery),
            app.linking_manager.start_photos_watcher.call_args.args[:2],
        )

    def test_restarted_photos_watcher_and_queue_refresh_open_saved_recovery(self) -> None:
        """Route both recovery entry points to the retained local session.

        Returns:
            None: The Photos action clears startup feedback and refresh opens
                recovery even with no live queue object.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.updates = mock.Mock(blocked=mock.Mock(return_value=False))
        app._watch_start_pending = False
        app.worker = None
        app.flights = mock.Mock(
            session_state=mock.Mock(return_value='pending'),
            text=mock.Mock(return_value='Uploads are paused.'),
        )
        app._set_watch_start_activity = mock.Mock()
        app.linking_manager = mock.Mock()
        app.write_log = mock.Mock()
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        gallery = LinkedGallery(1, None, 'Retained capture gallery')

        app.open_gallery_watcher(session, gallery)
        app._set_watch_start_activity.assert_called_with(False, 'Uploads are paused.')
        app.linking_manager.start_photos_watcher.assert_not_called()
        app.flights.show_recovery.assert_called_once_with()
        app.flights.show_recovery.reset_mock()
        app.refresh_upload_queue()
        app.flights.show_recovery.assert_called_once_with()
        self.assertEqual(
            [
                '[watcher-recovery] stage=photos_watcher; reason=retained_capture_pending',
                '[watcher-recovery] stage=refresh; reason=inspecting_saved_capture',
            ],
            [call.args[0] for call in app.write_log.call_args_list],
        )

    def test_queue_snapshots_count_admitted_photos_after_acknowledgement(self) -> None:
        """Count durable admitted generations before and after head acknowledgement.

        Returns:
            None: A persisted acknowledgement reduces the snapshot count by one.
        """
        with tempfile.TemporaryDirectory() as directory:
            folder = Path(directory)
            sources = [folder / name for name in ('first.png', 'second.png')]
            for source in sources:
                source.write_bytes(source.name.encode('ascii'))
            worker = watcher_workers.WatcherThread.__new__(watcher_workers.WatcherThread)
            initialize_watcher_fixture(worker, MAIN, self)
            worker.config.watched_folder = str(folder)
            worker.configure_drain(folder / 'session', ())
            worker._reconcile_watch_queue(folder)
            first = worker.events.get_nowait()
            self.assertIs(worker, first["payload"]["worker"])
            self.assertEqual(2, first["payload"]["queued_count"])
            head = worker._queue.head()
            worker.acknowledge_photo(Path(head.source.path))
            second = worker.events.get_nowait()
            self.assertEqual(1, second["payload"]["queued_count"])
            saved = flight_jobs.read_document(worker.drain_manifest)
            self.assertEqual(1, len(saved['pending']))
            self.assertEqual('acknowledged', saved['items'][0]['state'])

    def test_header_shows_numeric_groups_and_full_hover_description(self) -> None:
        """Keep visible Watcher state graphical and explanation on hover.

        Returns:
            None: Header exposes only the queue count and scan time as text.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.flights = types.SimpleNamespace(
            ui_language=mock.Mock(get=mock.Mock(return_value="en")),
        )
        app.gallery_title_var = mock.Mock(get=mock.Mock(return_value="Long gallery title"))
        app.watcher_activity_var = mock.Mock(get=mock.Mock(return_value="Watch: running"))
        app.watcher_header_count_var = mock.Mock()
        app.watcher_header_time_var = mock.Mock()
        app._watcher_queued_count = 3
        app._watcher_last_scan_at = None
        app._watch_start_pending = False
        app._watcher_header_hint = mock.Mock()
        app.worker = types.SimpleNamespace(
            is_alive=mock.Mock(return_value=True),
            stop_event=types.SimpleNamespace(is_set=mock.Mock(return_value=False)),
            drain_only=False,
            drain_event=types.SimpleNamespace(is_set=mock.Mock(return_value=False)),
            _update_pause_requested=mock.Mock(return_value=False),
        )
        status_image = object()
        app._watcher_header_status_icon = mock.Mock()
        app._watcher_header_status_icon.winfo_fpixels.return_value = 96.0
        app._watcher_header_icon_cache = {"ink:0:0": status_image}
        app._watcher_recording_pulse = False
        app._watcher_header_stop_button = mock.Mock()
        app._watcher_header_stop_button.winfo_manager.return_value = ""
        app.refresh_watcher_header()
        app.watcher_header_count_var.set.assert_called_with("3")
        app.watcher_header_time_var.set.assert_called_with("–:–")
        app._watcher_header_status_icon.configure.assert_called_with(
            image=status_image,
        )
        app._watcher_header_hint.set.assert_called_with(
            "Long gallery title · Watching\nQueued: 3 Photos\nLast scan: –:–",
        )
        app._watcher_header_stop_button.configure.assert_called_with(state="normal")
        app._watcher_header_stop_button.pack.assert_called_once_with(
            side="left", padx=(8, 0),
        )
        app.worker.drain_only = True
        app.refresh_watcher_header()
        app._watcher_header_stop_button.pack_forget.assert_called_once_with()


class PhotosWatcherHandoffTests(unittest.TestCase):
    """Guard the real Photos state transition on every portable WinApp run."""

    def _workspace(self) -> tuple[mock.Mock, mock.Mock, object]:
        """Prepare the complete state used by receipt and Watcher admission.

        Returns:
            tuple[mock.Mock, mock.Mock, object]: Workspace with concrete gallery,
                freshness and parent indexes plus mocked widget boundaries;
                spec-constrained live LinkingSession; current card identity.
        """
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        session.available.return_value = True
        session.can_upload.return_value = True
        card = object()
        workspace = mock.Mock()
        workspace._session = session
        workspace._session_provider.return_value = session
        workspace._context_card = card
        workspace._selected_gallery_id = None
        workspace._galleries = {}
        workspace._fresh_catalogue_ids = set()
        workspace._children_by_parent = {}
        workspace._text.side_effect = lambda key: key
        workspace._cache_after = None
        workspace._cache_worker = None
        workspace._cache_pending = {}
        workspace._destroyed = False
        return workspace, session, card

    def test_confirmed_receipts_reach_watcher_without_catalogue_reload(self) -> None:
        """Admit consecutive root and child results without acknowledgement.

        Returns:
            None: Each confirmed row is immediately usable. Only the later
                explicit Watcher action calls the host, without a reload.
        """
        # Positive synthetic IDs distinguish the parent and two new rows.
        for parent_id in (None, 1):
            with self.subTest(parent_id=parent_id):
                workspace, session, card = self._workspace()
                if parent_id is not None:
                    workspace._galleries[parent_id] = LinkedGallery(
                        parent_id, None, 'Parent',
                    )
                    workspace._fresh_catalogue_ids.add(parent_id)
                    workspace._selected_gallery_id = parent_id
                for gallery_id in (2, 3):
                    gallery = LinkedGallery(gallery_id, parent_id, 'Confirmed capture')
                    receipt = BoundCreateReceipt(gallery, 'a' * 64)
                    photos_workspace.PhotosWorkspace._creation_completed(
                        workspace, card, session, receipt,
                    )
                    self.assertEqual(gallery, workspace._galleries[gallery_id])
                    self.assertIn(gallery_id, workspace._fresh_catalogue_ids)
                    workspace._context_action.assert_called_with(
                        card, 'close', workspace._dismiss_context,
                    )
                    workspace._start_watcher.assert_not_called()
                photos_workspace.PhotosWorkspace._launch_watcher(
                    workspace, card, session, gallery,
                )
                workspace._start_watcher.assert_called_once_with(session, gallery)
                workspace._dismiss_context.assert_called_once_with()
                workspace.refresh_session.assert_not_called()

    def test_stale_receipts_never_publish_a_current_gallery(self) -> None:
        """Reject receipt publication after session replacement or expiry.

        Returns:
            None: The catalogue and freshness set stay empty.
        """
        gallery = LinkedGallery(2, None, 'Late capture')
        receipt = BoundCreateReceipt(gallery, 'b' * 64)
        for reason in ('workspace', 'provider', 'expired'):
            with self.subTest(reason=reason):
                workspace, session, card = self._workspace()
                if reason == 'workspace':
                    workspace._session = mock.Mock()
                elif reason == 'provider':
                    workspace._session_provider.return_value = mock.Mock()
                else:
                    session.available.return_value = False
                photos_workspace.PhotosWorkspace._creation_completed(
                    workspace, card, session, receipt,
                )
                self.assertEqual({}, workspace._galleries)
                self.assertEqual(set(), workspace._fresh_catalogue_ids)
                workspace._render_tree.assert_not_called()

    def test_open_watcher_action_requires_current_authority(self) -> None:
        """Permit equal renewal and visibly refuse stale gallery authority.

        Returns:
            None: Cached, changed, absent or unauthorized rows never reach the
                host; an equal immutable renewal remains usable.
        """
        gallery = LinkedGallery(2, None, 'Capture')
        for reason in (
            'equal', 'cached', 'changed', 'removed', 'expired', 'permission',
            'provider', 'workspace', 'host',
        ):
            with self.subTest(reason=reason):
                workspace, session, card = self._workspace()
                start = workspace._start_watcher
                workspace._galleries[gallery.gallery_id] = LinkedGallery(
                    gallery.gallery_id, gallery.parent_id, gallery.title,
                )
                workspace._fresh_catalogue_ids.add(gallery.gallery_id)
                if reason == 'cached':
                    workspace._fresh_catalogue_ids.clear()
                elif reason == 'changed':
                    workspace._galleries[gallery.gallery_id] = LinkedGallery(
                        gallery.gallery_id, None, 'Changed capture',
                    )
                elif reason == 'removed':
                    workspace._galleries.clear()
                elif reason == 'expired':
                    session.available.return_value = False
                elif reason == 'permission':
                    session.can_upload.return_value = False
                elif reason == 'provider':
                    workspace._session_provider.return_value = mock.Mock()
                elif reason == 'workspace':
                    workspace._session = mock.Mock()
                elif reason == 'host':
                    workspace._start_watcher = None
                photos_workspace.PhotosWorkspace._launch_watcher(
                    workspace, card, session, gallery,
                )
                if reason == 'equal':
                    start.assert_called_once_with(session, gallery)
                    workspace._dismiss_context.assert_called_once_with()
                else:
                    start.assert_not_called()
                    workspace._dismiss_context.assert_not_called()
                    workspace._context_status.assert_called_once_with(
                        card, 'watcher_unavailable',
                    )

    def test_immediate_cache_probe_retires_its_delayed_callback(self) -> None:
        """Cancel the actual timer owner before leaving an idle cache probe.

        Returns:
            None: A portable run also detects a lost pending timer reference.
        """
        workspace, _session, _card = self._workspace()
        workspace._session = None
        workspace._cache_after = 'synthetic-cache-timer'
        photos_workspace.PhotosWorkspace._start_cache_probe(workspace)
        workspace.after_cancel.assert_called_once_with('synthetic-cache-timer')
        self.assertIsNone(workspace._cache_after)


class PhotoPresentationPolicyTests(unittest.TestCase):
    """Keep Photos crops conservative and tooltip surfaces in-window."""

    def test_symmetric_black_edges_are_trimmed_without_mutating_source(self) -> None:
        """Trim only clear opposing bars and retain original source pixels.

        Returns:
            None: Crop bounds and untouched normalized source are verified.
        """
        if Image is None:
            self.skipTest("Pillow is an optional visual enhancement.")

        width, height = TEST_BLACK_BAR_IMAGE_SIZE
        band = TEST_BLACK_BAR_WIDTH
        source = Image.new("RGB", (width, height), "black")
        ImageDraw.Draw(source).rectangle(
            (0, band, width - 1, height - band - 1),
            fill="#b83d55",
        )
        lightbox = object.__new__(PhotoLightbox)
        self.assertEqual(
            (0, band, width, height - band),
            lightbox._trim_black_bars(source),
        )
        self.assertEqual((0, 0, 0), source.getpixel((0, 0)))
        self.assertEqual((184, 61, 85), source.getpixel((0, band)))

        one_sided = Image.new("RGB", (width, height), "#b83d55")
        ImageDraw.Draw(one_sided).rectangle(
            (0, 0, width - 1, band - 1),
            fill="black",
        )
        self.assertEqual(
            (0, 0, width, height),
            lightbox._trim_black_bars(one_sided),
        )
        dark = Image.new("RGB", (width, height), "black")
        self.assertEqual(
            (0, 0, width, height),
            lightbox._trim_black_bars(dark),
        )

    def test_content_fit_toggle_restores_original_frame(self) -> None:
        """Switch between detected content bounds and the complete frame.

        Returns:
            None: Both fit states retain the original Pillow image dimensions.
        """
        if Image is None:
            self.skipTest("Pillow is an optional visual enhancement.")

        width, height = TEST_BLACK_BAR_IMAGE_SIZE
        band = TEST_BLACK_BAR_WIDTH
        source = Image.new("RGB", (width, height), "black")
        ImageDraw.Draw(source).rectangle(
            (0, band, width - 1, height - band - 1), fill="#b83d55",
        )
        lightbox = object.__new__(PhotoLightbox)
        lightbox._source_image = source
        lightbox._crop_box = lightbox._trim_black_bars(source)
        lightbox._content_crop_enabled = True
        lightbox._zoom = 2.0
        lightbox._fullscreen_center = None
        lightbox._fit_tooltip = mock.Mock()
        lightbox.text = lambda key: key
        lightbox._render_image = lambda: None

        lightbox._fit_image()
        self.assertEqual((0, 0, width, height), lightbox._crop_box)
        self.assertFalse(lightbox._content_crop_enabled)
        self.assertEqual(1.0, lightbox._zoom)
        lightbox._fit_tooltip.set.assert_called_with("fit_content")
        lightbox._fit_image()
        self.assertEqual((0, band, width, height - band), lightbox._crop_box)
        self.assertTrue(lightbox._content_crop_enabled)
        lightbox._fit_tooltip.set.assert_called_with("show_original_frame")
        source.close()

    def test_fullscreen_exit_restores_controls_before_one_final_render(self) -> None:
        """Restore window controls and render once at the settled geometry.

        Returns:
            None: The previous window state and controls are restored before
                one default-quality image render.
        """
        if Image is None:
            self.skipTest("Tk is required for the lightbox control owner.")

        lightbox = object.__new__(PhotoLightbox)
        events: list[str] = []
        lightbox._fullscreen = True
        lightbox._fullscreen_restore = False
        lightbox._control_hide_job = "pending-control-hide"
        lightbox._active = True
        lightbox._source_image = object()
        lightbox._controls_visible = False
        lightbox.window = mock.Mock()
        lightbox._overlay = mock.Mock()
        lightbox._canvas = mock.Mock()
        lightbox._toolbar = mock.Mock()
        lightbox._previous_edge = mock.Mock()
        lightbox._next_edge = mock.Mock()
        lightbox._canvas.focus_set.side_effect = lambda: events.append("focus")
        lightbox._render_image = mock.Mock(
            side_effect=lambda: events.append("render"),
        )
        lightbox._toolbar.place.side_effect = lambda **kwargs: events.append(
            "toolbar",
        )
        lightbox._previous_edge.place.side_effect = (
            lambda **kwargs: events.append("previous")
        )
        lightbox._next_edge.place.side_effect = lambda **kwargs: events.append(
            "next",
        )
        lightbox._overlay.update_idletasks.side_effect = (
            lambda: events.append("geometry")
        )

        PhotoLightbox._toggle_fullscreen(lightbox)

        self.assertFalse(lightbox._fullscreen)
        self.assertIsNone(lightbox._fullscreen_restore)
        self.assertIsNone(lightbox._control_hide_job)
        self.assertTrue(lightbox._controls_visible)
        lightbox.window.attributes.assert_called_once_with(
            "-fullscreen",
            False,
        )
        lightbox.window.after_cancel.assert_called_once_with(
            "pending-control-hide",
        )
        # Fractions below are the existing Tk placement geometry: centered
        # toolbar near the top and navigation at the two horizontal edges.
        lightbox._toolbar.place.assert_called_once_with(
            relx=0.5, rely=0.025, anchor="n",
        )
        lightbox._previous_edge.place.assert_called_once_with(
            relx=0.025, rely=0.5, anchor="w",
        )
        lightbox._next_edge.place.assert_called_once_with(
            relx=0.975, rely=0.5, anchor="e",
        )
        lightbox._canvas.focus_set.assert_called_once_with()
        # No resampling override selects the renderer's settled LANCZOS path.
        lightbox._render_image.assert_called_once_with()
        self.assertLess(events.index("geometry"), events.index("focus"))
        self.assertLess(events.index("focus"), events.index("render"))

    def test_combined_side_and_top_mattes_are_detected(self) -> None:
        """Detect paired side and top bars without changing source pixels.

        Returns:
            None: The fitted box excludes all four synthetic mattes.
        """
        if Image is None:
            self.skipTest("Pillow is an optional visual enhancement.")

        width, height = TEST_COMBINED_MATTE_SIZE
        source = Image.new("RGB", (width, height), "black")
        ImageDraw.Draw(source).rectangle(
            (20, 11, width - 21, height - 12), fill="#376b91",
        )
        crop = object.__new__(PhotoLightbox)._trim_black_bars(source)
        self.assertEqual((20, 11, width - 20, height - 11), crop)
        self.assertEqual((0, 0, 0), source.getpixel((0, height // 2)))
        source.close()

    def test_cinematic_letterbox_is_detected(self) -> None:
        """Detect wide cinematic content without cropping its scene.

        Returns:
            None: Only the clear top and bottom matte bands are removed.
        """
        if Image is None:
            self.skipTest("Pillow is an optional visual enhancement.")

        source = Image.new("RGB", (220, 100), "black")
        ImageDraw.Draw(source).rectangle(
            (0, 20, 219, 79), fill="#376b91",
        )
        crop = object.__new__(PhotoLightbox)._trim_black_bars(source)
        self.assertEqual((0, 20, 220, 80), crop)
        source.close()

    def test_clean_21_by_9_photo_keeps_its_full_frame(self) -> None:
        """Keep a clean cinematic photograph untrimmed for laptop fit.

        Returns:
            None: Natural dark scene edges do not qualify as mattes.
        """
        if Image is None:
            self.skipTest("Pillow is an optional visual enhancement.")

        source = Image.new("RGB", (210, 90), "#07090b")
        ImageDraw.Draw(source).rectangle(
            (5, 5, 204, 84), fill="#111820",
        )
        crop = object.__new__(PhotoLightbox)._trim_black_bars(source)
        self.assertEqual((0, 0, 210, 90), crop)
        source.close()

    def test_flat_dark_scene_with_paired_black_mattes_is_trimmed(self) -> None:
        """Trim balanced black sides before a dim, low-texture scene.

        Returns:
            None: Both mattes are removed while the flat scene remains intact.
        """
        if Image is None:
            self.skipTest("Pillow is an optional visual enhancement.")

        width, height = TEST_FLAT_DARK_MATTE_SIZE
        band = TEST_FLAT_DARK_MATTE_WIDTH
        source = Image.new("RGB", (width, height), "black")
        for x in range(band, width - band):
            for y in range(height):
                source.putpixel((x, y), (16, 16, 16))
        crop = object.__new__(PhotoLightbox)._trim_black_bars(source)
        self.assertEqual((band, 0, width - band, height), crop)
        source.close()

    def test_inline_tooltip_uses_existing_surface_and_photo_style(self) -> None:
        """Host hover help in its existing glass surface without a Toplevel.

        Returns:
            None: The themed label is placed beside the trigger in-window.
        """

        widget = mock.Mock()
        widget.winfo_exists.return_value = True
        widget.winfo_ismapped.return_value = True
        widget.winfo_rootx.return_value = 30
        widget.winfo_rooty.return_value = 40
        widget.winfo_height.return_value = 24
        widget.winfo_pointerxy.return_value = (35, 45)
        widget.winfo_containing.return_value = widget
        widget.after.return_value = "tooltip-timer"
        surface = mock.Mock()
        surface._inline_tooltip_state = None
        surface.winfo_exists.return_value = True
        surface.winfo_ismapped.return_value = True
        surface.winfo_rootx.return_value = 0
        surface.winfo_rooty.return_value = 0
        surface.winfo_width.return_value = 500
        surface.winfo_height.return_value = 300
        label = mock.Mock()
        label.winfo_reqwidth.return_value = 100
        label.winfo_reqheight.return_value = 30

        with (
            mock.patch.object(
                ui_theme.ttk, "Label", return_value=label,
            ) as build_label,
            mock.patch.object(ui_theme.tk, "Toplevel") as transient_window,
        ):
            ui_theme.attach_inline_tooltip(widget, "Open photo", surface)
            enter = next(
                call.args[1]
                for call in widget.bind.call_args_list
                if call.args[0] == "<Enter>"
            )
            enter()
            show = widget.after.call_args.args[1]
            show()

        transient_window.assert_not_called()
        self.assertEqual(
            "Inline.Tooltip.TLabel",
            build_label.call_args.kwargs["style"],
        )
        self.assertEqual(
            min(
                ui_theme._HELP_TEXT_WRAP,
                max(1, 500 - 2 * ui_theme._INLINE_TOOLTIP_GAP),
            ),
            label.configure.call_args.kwargs["wraplength"],
        )
        label.place.assert_called_once_with(x=36, y=70, width=100)
        label.lift.assert_called_once_with()

        style = mock.Mock()
        style.theme_names.return_value = []
        style.element_names.return_value = []
        root = mock.Mock()
        root.winfo_fpixels.return_value = ui_theme._BASE_UI_DPI
        with (
            mock.patch.object(ui_theme.ttk, "Style", return_value=style),
            mock.patch.object(
                ui_theme, "_select_ui_font_family", return_value="Segoe UI",
            ),
            mock.patch.object(ui_theme, "_install_glossy_elements"),
        ):
            ui_theme.configure_theme(root)
        tooltip_style = next(
            call for call in style.configure.call_args_list
            if call.args == ("Inline.Tooltip.TLabel",)
        )
        self.assertEqual(ui_theme._PALETTE["surface_alt"],
                         tooltip_style.kwargs["background"])
        self.assertEqual(ui_theme._PALETTE["line"],
                         tooltip_style.kwargs["bordercolor"])
        self.assertEqual("solid", tooltip_style.kwargs["relief"])
        self.assertEqual(1, tooltip_style.kwargs["borderwidth"])
        self.assertEqual(ui_theme._INLINE_TOOLTIP_PADDING,
                         tooltip_style.kwargs["padding"])

    def test_tooltip_requires_actual_hover_and_recovers_missed_leave(self) -> None:
        """Refuse focus-only and stale delay activation, then track pointer exit.

        Returns:
            None: A missed Leave cannot retain a tooltip, and surface dismissal
                cancels delayed help before a content transition.
        """

        widget = mock.Mock()
        widget.winfo_pointerxy.return_value = (35, 45)
        widget.winfo_containing.return_value = widget
        widget.winfo_exists.return_value = True
        widget.winfo_ismapped.return_value = True
        widget.winfo_rootx.return_value = 30
        widget.winfo_rooty.return_value = 40
        widget.winfo_height.return_value = 24
        widget.after.side_effect = lambda _delay, _callback: (
            f'tooltip-{widget.after.call_count}'
        )
        surface = mock.Mock()
        surface._inline_tooltip_state = None
        surface.winfo_exists.return_value = True
        surface.winfo_ismapped.return_value = True
        surface.winfo_rootx.return_value = 0
        surface.winfo_rooty.return_value = 0
        surface.winfo_width.return_value = 500
        surface.winfo_height.return_value = 300
        label = mock.Mock()
        label.winfo_reqwidth.return_value = 100
        label.winfo_reqheight.return_value = 30

        with mock.patch.object(ui_theme.ttk, 'Label', return_value=label) as build:
            ui_theme.attach_inline_tooltip(widget, 'Photos', surface)
            bindings = {
                call.args[0]: call.args[1]
                for call in widget.bind.call_args_list
            }
            self.assertNotIn('<FocusIn>', bindings)
            bindings['<Enter>']()
            delayed = widget.after.call_args.args[1]
            widget.winfo_containing.return_value = None
            delayed()
            build.assert_not_called()

            widget.winfo_containing.return_value = widget
            bindings['<Enter>']()
            widget.after.call_args.args[1]()
            label.place.assert_called_once()
            self.assertEqual(
                ui_theme._TOOLTIP_POINTER_CHECK_MS,
                widget.after.call_args.args[0],
            )
            monitor = widget.after.call_args.args[1]
            widget.winfo_containing.return_value = None
            monitor()
            label.place_forget.assert_called_once()
            self.assertIsNone(surface._inline_tooltip_state)

            widget.winfo_containing.return_value = widget
            bindings['<Enter>']()
            pending = widget.after.call_args.args[1]
            ui_theme.hide_inline_tooltip(surface)
            pending()
            self.assertEqual(1, label.place.call_count)
            self.assertIsNone(surface._inline_tooltip_state)

    def test_icon_button_accepts_scoped_photo_style_and_tooltip_surface(self) -> None:
        """Route Photos icon controls through the themed in-window help path.

        Returns:
            None: Scoped style and existing tooltip host reach the button owner.
        """

        parent = mock.Mock()
        surface = mock.Mock()
        button = mock.Mock()
        with (
            mock.patch.object(
                ui_theme, "SmoothIconButton", return_value=button,
            ) as build,
            mock.patch.object(ui_theme, "attach_inline_tooltip") as inline,
            mock.patch.object(ui_theme, "_attach_tooltip") as popup,
        ):
            result = ui_theme.icon_button(
                parent,
                "□",
                lambda: None,
                "Fit photo",
                tooltip_surface=surface,
                style_override="Photos.Icon.TButton",
            )

        self.assertIs(button, result)
        self.assertEqual(
            "Photos.Icon.TButton",
            build.call_args.kwargs["style"],
        )
        inline.assert_called_once_with(button, "Fit photo", surface)
        popup.assert_not_called()

    def test_theme_uses_the_installed_segoe_alias_and_named_body_size(self) -> None:
        """Resolve the installed preferred face and preserve fixed-width text.

        Returns:
            None: Both Segoe variable family names precede the regular family.
                Named body fonts match the shared size and fixed width stays.
        """

        root = mock.Mock()
        fonts = {name: mock.Mock() for name in (
            "TkDefaultFont", "TkTextFont", "TkMenuFont", "TkHeadingFont",
            "TkCaptionFont", "TkSmallCaptionFont", "TkIconFont",
            "TkTooltipFont", "TkFixedFont",
        )}
        fonts["TkDefaultFont"].actual.return_value = "TkDefault"
        with (
            mock.patch.object(
                ui_theme.tkfont, "families",
                return_value=("TkDefault", "Segoe UI", "Segoe UI Variable Text"),
            ),
            mock.patch.object(
                ui_theme.tkfont, "nametofont",
                side_effect=lambda name, root=None: fonts[name],
            ),
        ):
            family = ui_theme._select_ui_font_family(root)

        self.assertEqual("Segoe UI Variable Text", family)
        fonts["TkDefaultFont"].configure.assert_called_once_with(
            family="Segoe UI Variable Text", size=ui_theme._UI_BODY_POINTS,
        )
        fonts["TkTextFont"].configure.assert_called_once_with(
            family="Segoe UI Variable Text", size=ui_theme._UI_BODY_POINTS,
        )
        fonts["TkHeadingFont"].configure.assert_called_once_with(
            family="Segoe UI Variable Text", weight="bold",
        )
        fonts["TkFixedFont"].configure.assert_not_called()
        root.option_add.assert_not_called()
        for available, expected in (
            (("TkDefault", "Segoe UI", "Segoe UI Variable"), "Segoe UI Variable"),
            (("TkDefault", "Segoe UI"), "Segoe UI"),
            (("TkDefault",), "TkDefault"),
        ):
            with (
                self.subTest(available=available),
                mock.patch.object(ui_theme.tkfont, "families", return_value=available),
                mock.patch.object(
                    ui_theme.tkfont, "nametofont",
                    side_effect=lambda name, root=None: fonts[name],
                ),
            ):
                self.assertEqual(expected, ui_theme._select_ui_font_family(root))

    def test_shared_tooltip_uses_the_existing_toplevel_surface(self) -> None:
        """Keep legacy tooltip callers inside their owning window.

        Returns:
            None: Shared help binding delegates to the inline themed surface.
        """

        widget = mock.Mock()
        surface = mock.Mock()
        widget.winfo_toplevel.return_value = surface
        with (
            mock.patch.object(ui_theme, "attach_inline_tooltip") as inline,
            mock.patch.object(ui_theme.tk, "Toplevel") as transient_window,
        ):
            ui_theme._attach_tooltip(widget, "Open photo")

        inline.assert_called_once_with(widget, "Open photo", surface)
        transient_window.assert_not_called()


class LinkedUploadHistoryTests(unittest.TestCase):
    """Preserve uncertainty across restarts and reject lost local history."""

    @unittest.skipUnless(sys.platform == 'darwin', 'Native macOS mode storage')
    def test_macos_local_profile_can_activate_a_browser_approved_target(self) -> None:
        """Persist the selected gallery and refuse key work after evidence loss.

        Returns:
            None: An empty profile admits the exact linked target and saves
                the watch folder. Restart needs a fresh live link.
        """

        with tempfile.TemporaryDirectory(prefix='phpgallery-mac-mode-') as directory:
            profile = Path(directory).resolve()
            path = profile / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            mode = MAIN.GuiModeOwner(
                store.mode_port(config), lambda: macos_mode.MacUploadModeStore(profile),
            )
            mode.initialize()
            self.assertEqual('first_setup', mode.view().state)
            saved = replace(config, watched_folder=str(profile))

            def save_folder() -> MAIN.ModeConfigPort:
                """Store the folder through the verified configuration owner.

                Returns:
                    MAIN.ModeConfigPort: Port for the newly saved configuration.
                """
                store.save(saved)
                return store.mode_port(saved)

            mode.save(save_folder, first_setup=True)
            session = mock.Mock(spec=LinkingSession)
            session.matches_issuer.return_value = True
            session.can_upload.return_value = True
            session.approved_scope.return_value = UPLOAD_SCOPE
            target = linked_upload.LinkedUploadTarget(
                session, 'http://localhost:8888/galerie', 7, 3, 'Mac gallery',
            )
            self.assertEqual('linked_active', mode.select_linked(target).state)
            with mode.acquire('linked', store.mode_port(saved)) as work:
                work.checkpoint()

            reopened = store.load()
            self.assertEqual(str(profile), reopened.watched_folder)
            self.assertEqual('', reopened.api_key)
            port = store.mode_port(reopened)
            restarted = MAIN.GuiModeOwner(
                port, lambda: macos_mode.MacUploadModeStore(profile),
            )
            restarted.initialize()
            self.assertEqual('linked_disconnected', restarted.view().state)
            with self.assertRaises(launcher.ModeCoordinatorError):
                restarted.acquire('legacy', port)

            (profile / 'upload-mode' / 'mode.json').unlink()
            with self.assertRaises(launcher.ModeCoordinatorError):
                restarted.select_linked(target)

    def test_target_switch_blocks_foreign_pending_import_after_restart(self) -> None:
        """Allow exact reconnect but not an unrelated linked or key destination.

        Returns:
            None: Durable accepted import ownership survives a lost local token.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.background_work_active = lambda: False
        app.config = MAIN.WatcherConfig()
        app.mode_owner = mock.Mock()
        issuer = 'http://localhost:8888/galerie'
        app.mode_owner.view.return_value = mock.Mock(record=mock.Mock(
            mode='linked', issuer=issuer, account_id=7, gallery_id=29,
        ))
        binding = linked_upload.linked_target_binding(issuer, 7, 29)
        app.flights = mock.Mock()
        app.flights.is_alive.return_value = False
        app.flights.busy.return_value = False
        app.flights.pending.return_value = []
        app.flights.binding.side_effect = ValueError('No live linked session.')
        app.flights.import_bindings.entries.return_value = {'pending': binding}
        temporary = tempfile.TemporaryDirectory(prefix='phpgallery-target-switch-')
        self.addCleanup(temporary.cleanup)
        app.job_store = JobStateStore(Path(temporary.name) / 'upload_state.json')
        pending = ImportJob.create('files', 'image.jpg', 'Display label only')
        pending.id = 'pending'
        pending.items = [
            ImportItem('item-1', '/unused/image.jpg', 'image.jpg', state='uploading'),
        ]
        document = default_upload_state()
        document['jobs'] = {pending.id: pending.to_dict()}
        atomic_write_json(app.job_store.path, document)
        with mock.patch.object(watcher_state, 'CONFIG_DIR', Path(temporary.name)):
            self.assertIsNone(app.linked_target_change_refusal(binding))
            app.flights.pending.assert_called_with(binding=binding)
            app.flights.binding.assert_not_called()
            self.assertIn('unfinished imports', app.linked_target_change_refusal('c' * 64))
            self.assertIn('unfinished imports', app.linked_target_change_refusal(None))
            app.flights.import_bindings.entries.return_value = {}
            self.assertIsNotNone(app.linked_target_change_refusal(binding))
            app.flights.import_bindings.entries.return_value = {'pending': binding}
            app.job_store.path.write_text('{bad JSON', encoding='utf-8')
            self.assertIn('history could not be verified',
                          app.linked_target_change_refusal(binding))
        app.flights.import_bindings.resolve.assert_not_called()

    def test_linked_zip_preflight_is_only_a_preview(self) -> None:
        """Keep ZIP preflight local and retain sources on inventory failure.

        Returns:
            None: Missing remote content uploads, while a failed check keeps staging.
        """
        for unavailable in (False, True):
            with self.subTest(unavailable=unavailable), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                archive = root / 'source.zip'
                contents = b'synthetic image'
                with zipfile.ZipFile(archive, 'w') as handle:
                    handle.writestr('image.jpg', contents)
                digest = hashlib.sha256(contents).hexdigest()
                target = mock.Mock()
                target.binding.return_value = 'a' * 64
                target.issuer, target.title, target.gallery_id = (
                    'https://gallery.example', 'Gallery', 7,
                )
                target.inventory.side_effect = [
                    RuntimeError('unavailable') if unavailable else {'existing': []},
                ]
                target.upload.return_value = {'uploaded': 1, 'scanned': 1}
                config = MAIN.WatcherConfig()
                events = queue.Queue()
                store = MAIN.JobStateStore(root / 'jobs.json')
                with mock.patch.object(watcher_state, 'CONFIG_DIR', root), mock.patch.object(
                    watcher_state, 'STAGING_ROOT', root / 'staging',
                ):
                    preflight = preflight_owner.ImportPreflightThread(
                        config, 'zip', [], None, archive, False, True,
                        events, store, target,
                    )
                    preflight.run()
                    emitted = []
                    while not events.empty():
                        emitted.append(events.get_nowait())
                    plan = next(event['payload']['plan'] for event in emitted
                                if event['kind'] == 'preflight_complete')
                    self.assertEqual(0, plan.duplicate_remote)
                    target.inventory.assert_not_called()
                    item = plan.job.items[0]
                    self.assertEqual('queued', item.state)
                    self.assertFalse(plan.job.delete_source_zip_after_success)
                    source = Path(item.path)
                    self.assertTrue(source.is_file())
                    self.assertTrue(archive.is_file())
                    worker = manual_upload_owner.ManualUploadThread(
                        config, [source], False, 1, 1, events,
                        plan.job, store, target,
                    )
                    worker.linked_state = MAIN.LinkedUploadState(target)
                    worker.upload_one('', source, 1, [], None, False)
                    self.assertEqual(1, target.inventory.call_count)
                    if unavailable:
                        target.upload.assert_not_called()
                        self.assertEqual('failed_retryable', item.state)
                        worker.finalize_job()
                        self.assertTrue(source.is_file())
                    else:
                        target.upload.assert_called_once()
                        self.assertEqual('', item.reason)
                        self.assertEqual('confirmed', item.state)
                    self.assertTrue(archive.is_file())

    def test_linked_source_replaced_during_inventory_is_not_skipped(self) -> None:
        """Keep a changed staged source unresolved after a remote match.

        Returns:
            None: The source, staged directory and archive remain untouched.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            staging = root / 'stage'
            staging.mkdir()
            source = staging / 'image.jpg'
            source.write_bytes(b'original')
            archive = root / 'source.zip'
            archive.write_bytes(b'archive')
            target = mock.Mock()
            target.binding.return_value = 'b' * 64
            target.issuer, target.title, target.gallery_id = (
                'https://gallery.example', 'Gallery', 7,
            )
            digest = hashlib.sha256(b'original').hexdigest()

            def replace_during_inventory(
                candidates: list[dict[str, MAIN.JsonValue]],
            ) -> dict[str, MAIN.JsonValue]:
                """Replace the source while the remote observation is in flight.

                Args:
                    candidates (list[dict[str, MAIN.JsonValue]]): Unused candidate
                        objects with client_id, filename, size and sha256 fields.

                Returns:
                    dict[str, MAIN.JsonValue]: An existing list containing one
                        object with the previously observed sha256 string.
                """
                replacement = root / 'replacement.jpg'
                replacement.write_bytes(b'original')
                replacement.replace(source)
                return {'existing': [{'sha256': digest}]}

            target.inventory.side_effect = replace_during_inventory
            job = MAIN.ImportJob.create('zip', str(archive), 'Gallery')
            job.staging_dir, job.source_zip = str(staging), str(archive)
            item = MAIN.ImportItem.create(source, 'image.jpg', from_archive=True)
            item.transition('queued')
            job.items = [item]
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                worker = manual_upload_owner.ManualUploadThread(
                    MAIN.WatcherConfig(), [source], False, 1, 1, queue.Queue(),
                    job, MAIN.JobStateStore(root / 'jobs.json'), target,
                )
                worker.linked_state = MAIN.LinkedUploadState(target)
                worker.upload_one('', source, 1, [], None, False)
                worker.finalize_job()
            self.assertEqual('failed_retryable', item.state)
            target.upload.assert_not_called()
            self.assertTrue(source.is_file())
            self.assertTrue(staging.is_dir())
            self.assertTrue(archive.is_file())

    def test_uncertain_zip_staging_survives_restart_cleanup(self) -> None:
        """Protect blocked linked work even when it is not retryable.

        Returns:
            None: The failed linked source remains identifiable after cleanup.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            uncertain = MAIN.ImportJob.create('zip', 'archive.zip', 'Gallery')
            item = MAIN.ImportItem.create(root / 'missing.jpg', 'image.jpg', from_archive=True)
            item.transition('failed_permanent', MAIN.LINKED_UPLOAD_UNCERTAIN_REASON)
            uncertain.items = [item]
            uncertain.finished_at = time.time()
            finished = MAIN.ImportJob.create('zip', 'other.zip', 'Gallery')
            done = MAIN.ImportItem.create(root / 'other.jpg', 'other.jpg', from_archive=True)
            done.transition('confirmed')
            finished.items = [done]
            finished.finished_at = time.time()
            for job in (uncertain, finished):
                folder = root / ('job-' + job.id)
                folder.mkdir()
                old = time.time() - 48 * 3600
                os.utime(folder, (old, old))
            protected = import_policy.protected_staging_job_ids(
                [uncertain, finished],
            )
            self.assertEqual([uncertain.id], protected)
            removed = cleanup_stale_staging(root, 24.0, protected)
            self.assertEqual([], removed)
            self.assertTrue((root / ('job-' + uncertain.id)).is_dir())
            self.assertTrue((root / ('job-' + finished.id)).is_dir())

    def test_recovery_probe_preserves_journal_and_checks_marker_identity(self) -> None:
        """Observe one hash without reading its source or resolving its marker.

        Returns:
            None: Only the unchanged exact marker can publish an observation.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            target = mock.Mock()
            target.binding.return_value = 'b' * 64
            target.issuer = 'https://gallery.example'
            target.user_id = 9
            target.gallery_id = 4
            target.session.matches_issuer.return_value = True
            target.session.identity.return_value.user_id = 9
            target.session.probe_uncertain_upload.return_value = 'present'
            app = object.__new__(MAIN.WatcherApp)
            app.linking_manager = mock.Mock()
            app.linking_manager.selected_upload_target.return_value = target
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                state = MAIN.LinkedUploadState(target)
                # The source intentionally does not exist and must never be opened.
                state.mark_uncertain(root / 'missing.jpg', 'a' * 64)
                original = state.path.read_bytes()
                result, marker = app.probe_linked_uncertain_upload(target, 123)
                self.assertEqual('present', result)
                target.session.probe_uncertain_upload.assert_called_once_with(4, 'a' * 64, 123)
                self.assertEqual(2, target.session.identity.call_count)
                self.assertEqual(original, state.path.read_bytes())
                publish = mock.Mock()
                self.assertTrue(app.publish_linked_recovery(target, marker, publish))
                publish.assert_called_once_with()
                changed = json.loads(original)
                key = next(iter(changed['failures']))
                changed['failures'][key]['last_error'] = 'different marker'
                state.path.write_text(json.dumps(changed), encoding='utf-8')
                self.assertFalse(app.publish_linked_recovery(target, marker, mock.Mock()))
                self.assertTrue(MAIN.LinkedUploadState(target).has_unresolved_upload())
                target.session.identity.return_value.user_id = 10
                target.session.probe_uncertain_upload.reset_mock()
                with self.assertRaises(ValueError):
                    app.probe_linked_uncertain_upload(target, 123)
                target.session.probe_uncertain_upload.assert_not_called()

    def test_qt_linked_recovery_preserves_uncertainty_for_the_original_target(self) -> None:
        """Drive the real linked journal through the shared Qt connection commands.

        Returns:
            None: Observation and stale targets preserve history byte-for-byte.
                Exact review allows other files and keeps the original fenced.
        """
        with tempfile.TemporaryDirectory() as directory:
            profile = Path(directory).resolve()
            session = mock.Mock(spec=LinkingSession)
            session.available.return_value = True
            session.can_upload.return_value = True
            session.matches_issuer.return_value = True
            session.approved_scope.return_value = UPLOAD_SCOPE
            session.identity.return_value.user_id = 9  # Synthetic Admin identity.
            session.probe_uncertain_upload.return_value = 'present'
            target = linked_upload.LinkedUploadTarget(
                session, 'https://gallery.example', 9, 4, 'Fixture gallery',
            )
            other = replace(target, gallery_id=target.gallery_id + 1)
            mode = mock.Mock(spec=MAIN.GuiModeOwner)
            mode.view.return_value = mock.Mock(state='linked_active', record=mock.Mock(
                issuer=target.issuer, account_id=target.user_id,
                gallery_id=target.gallery_id, scope=UPLOAD_SCOPE,
            ))
            desktop = watcher_configuration.DesktopConfiguration(
                MAIN.ConfigStore(profile / 'config.json'), MAIN.WatcherConfig(), mode,
            )
            desktop.target = target
            recovery = desktop.connections.recovery
            assert recovery is not None
            original_source = profile / 'missing.jpg'
            digest = 'a' * 64  # Structural SHA-256 spelling for an absent synthetic source.
            file_size = 128  # Bytes supplied for the synthetic read-only observation.
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                state = MAIN.LinkedUploadState(target)
                state.mark_uncertain(original_source, digest)
                retained = state.path.read_bytes()
                marker = recovery.review(target, None)
                self.assertIsNotNone(marker)
                observed, detected_marker = recovery.probe(target, file_size)
                self.assertEqual(('present', marker), (observed, detected_marker))
                session.probe_uncertain_upload.assert_called_once_with(target.gallery_id, digest, file_size)
                self.assertTrue(recovery.is_current(target, detected_marker))
                self.assertFalse(recovery.is_current(other, detected_marker))
                self.assertIsNone(recovery.review(other, detected_marker))
                self.assertEqual(retained, state.path.read_bytes())
                self.assertEqual(marker, recovery.review(target, detected_marker))
                self.assertFalse(recovery.is_current(target, detected_marker))
                verified = MAIN.LinkedUploadState(target)
                self.assertFalse(verified.has_unresolved_upload())
                self.assertTrue(verified.has_uncertain_source(original_source, digest))
                self.assertFalse(verified.retry_allowed(original_source, digest))
                self.assertFalse(original_source.exists())

    def test_recovery_refuses_races_and_a_busy_target(self) -> None:
        """Reject changed markers, identity loss and another target lease.

        Returns:
            None: Each refusal retains the unresolved source evidence.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            target = mock.Mock()
            target.binding.return_value = 'd' * 64
            target.issuer = 'https://gallery.example'
            target.user_id, target.gallery_id = 9, 4
            target.session.matches_issuer.return_value = True
            target.session.identity.return_value.user_id = 9
            app = object.__new__(MAIN.WatcherApp)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                state = MAIN.LinkedUploadState(target)
                state.mark_uncertain(root / 'missing.jpg', 'a' * 64)
                original = state.path.read_bytes()

                def change_marker(gallery_id: int, file_hash: str, size: int) -> str:
                    """Replace marker metadata during the simulated request.

                    Args:
                        gallery_id (int): Synthetic selected gallery identifier.
                        file_hash (str): Synthetic journaled SHA-256 digest.
                        size (int): Synthetic user-supplied size in bytes.

                    Returns:
                        str: A matching-bytes observation.
                    """
                    changed = json.loads(original)
                    key = next(iter(changed['failures']))
                    changed['failures'][key]['last_error'] = 'changed while probing'
                    state.path.write_text(json.dumps(changed), encoding='utf-8')
                    return 'present'

                target.session.probe_uncertain_upload.side_effect = change_marker
                with self.assertRaises(ValueError):
                    app.probe_linked_uncertain_upload(target, 123)
                state.path.write_bytes(original)
                target.session.probe_uncertain_upload.side_effect = None
                target.session.probe_uncertain_upload.return_value = 'unknown'
                first, second = mock.Mock(user_id=9), mock.Mock(user_id=10)
                target.session.identity.side_effect = [first, second]
                with self.assertRaises(ValueError):
                    app.probe_linked_uncertain_upload(target, 123)
                self.assertEqual(original, state.path.read_bytes())
                target.session.identity.side_effect = None
                target.session.probe_uncertain_upload.reset_mock()
                lease = linked_upload.LinkedTargetLease(root, target.binding())
                lease.acquire()
                try:
                    with self.assertRaises(RuntimeError):
                        app.probe_linked_uncertain_upload(target, 123)
                    target.session.probe_uncertain_upload.assert_not_called()
                finally:
                    lease.release()
                self.assertEqual(original, state.path.read_bytes())

    def test_recovery_requires_exactly_one_valid_uncertain_marker(self) -> None:
        """Refuse missing, duplicate and malformed marker histories.

        Returns:
            None: No recovery hash can be selected from ambiguous history.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            target = mock.Mock()
            target.binding.return_value = 'c' * 64
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                state = MAIN.LinkedUploadState(target)
                with self.assertRaises(ValueError):
                    state.recovery_marker()
                state.mark_uncertain(root / 'a.jpg', 'a' * 64)
                data = json.loads(state.path.read_text(encoding='utf-8'))
                data['failures']['another'] = {'uncertain': True, 'sha256': 'a' * 64}
                state.path.write_text(json.dumps(data), encoding='utf-8')
                with self.assertRaises(ValueError):
                    MAIN.LinkedUploadState(target).recovery_marker()

    def test_uncertain_hash_survives_restart_and_missing_history_fails_closed(self) -> None:
        """Keep an ambiguous upload blocked even under a different source path.

        Returns:
            None: A missing state document is never silently recreated.
        """
        with tempfile.TemporaryDirectory() as directory:
            target = mock.Mock()
            target.binding.return_value = 'b' * 64
            digest = 'c' * 64
            with mock.patch.object(watcher_state, 'CONFIG_DIR', Path(directory)):
                state = MAIN.LinkedUploadState(target)
                state.mark_uncertain(Path(directory) / 'source.jpg', digest)
                restored = MAIN.LinkedUploadState(target)
                self.assertTrue(restored.has_uncertain_hash(digest))
                self.assertFalse(restored.retry_allowed(Path(directory) / 'source.jpg', digest))
                restored.path.unlink()
                with self.assertRaises(ValueError):
                    restored.save()

    def test_review_retains_unknown_but_allows_other_source(self) -> None:
        """Acknowledge one exact marker without permitting its source to replay.

        Returns:
            None: Review permits a different file, preserves the old record
                across restart, and cannot be reused to rewrite its outcome.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'source.jpg'
            source.write_bytes(b'original retained bytes')
            digest = MAIN.sha256_file(source)
            target = mock.Mock()
            target.binding.return_value = 'b' * 64
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                lease = linked_upload.LinkedTargetLease(root, target.binding())
                lease.acquire()
                try:
                    state = MAIN.LinkedUploadState(target)
                    state.mark_uncertain(source, digest)
                    old_bytes = state.path.read_bytes()
                    with self.assertRaises(ValueError):
                        state.review_uncertainty('stale review')
                    self.assertEqual(old_bytes, state.path.read_bytes())
                    marker = state.recovery_marker()[1]
                    state.review_uncertainty(marker)
                    restarted = MAIN.LinkedUploadState(target)
                    self.assertFalse(restarted.has_unresolved_upload())
                    self.assertTrue(restarted.has_uncertain_hash(digest))
                    self.assertFalse(restarted.retry_allowed(root / 'copy.jpg', digest))
                    self.assertFalse(restarted.retry_allowed(source, 'f' * 64))
                    with self.assertRaises(ValueError):
                        restarted.mark_uploaded(source, digest, source.stat().st_size, {})
                    with self.assertRaises(ValueError):
                        restarted.mark_uncertain(root / 'copy.jpg', digest)
                    with self.assertRaises(ValueError):
                        restarted.review_uncertainty(marker)
                    fresh = root / 'fresh.jpg'
                    self.assertTrue(restarted.retry_allowed(fresh, 'f' * 64))
                    restarted.mark_uncertain(fresh, 'f' * 64)
                    self.assertTrue(restarted.has_unresolved_upload())
                    self.assertTrue(restarted.has_uncertain_hash(digest))
                    self.assertEqual(b'original retained bytes', source.read_bytes())
                finally:
                    lease.release()

    def test_reviewed_unknown_is_excluded_from_new_import_admission(self) -> None:
        """Keep an unknown original out of new jobs without blocking new files.

        Returns:
            None: First binding succeeds for the fresh source only, while the
                excluded bytes and uncertain journal remain unchanged.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'uncertain.jpg'
            fresh = root / 'new.jpg'
            source.write_bytes(b'retained original')
            fresh.write_bytes(b'other original')
            binding = 'a' * 64
            target = mock.Mock()
            target.binding.return_value = binding
            target.issuer, target.title, target.gallery_id = (
                'https://gallery.example', 'Gallery', 7,
            )
            target.inventory.return_value = {'existing': []}
            store = JobStateStore(root / 'upload_state.json')
            bindings = ImportBindings(root / 'flights')
            events = queue.Queue()
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                lease = linked_upload.LinkedTargetLease(root, binding)
                lease.acquire()
                try:
                    state = MAIN.LinkedUploadState(target)
                    state.mark_uncertain(source, MAIN.sha256_file(source))
                    state.review_uncertainty(state.recovery_marker()[1])
                    journal = state.path.read_bytes()
                finally:
                    lease.release()
                preflight = preflight_owner.ImportPreflightThread(
                    MAIN.WatcherConfig(), 'files', [source, fresh], None, None,
                    False, False, events, store, target,
                )
                preflight.run()
                plan = next(event['payload']['plan'] for event in events.queue
                            if event['kind'] == 'preflight_complete')
                bindings.admit_job(store, plan.job, binding)
                self.assertEqual({plan.job.id: binding}, bindings.entries())
                self.assertEqual([fresh], [Path(item.path) for item in plan.job.items])
                self.assertEqual(1, plan.job.skipped)
                self.assertEqual(journal, state.path.read_bytes())
                self.assertEqual(b'retained original', source.read_bytes())

    def test_linked_recovery_refuses_duplicate_and_nonfinite_json(self) -> None:
        """Never let another JSON field hide an uncertain linked upload.

        Returns:
            None: Ambiguous bytes are retained and startup fails closed.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            target = mock.Mock()
            target.binding.return_value = 'e' * 64
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                state = MAIN.LinkedUploadState(target)
                state.mark_uncertain(root / 'sent.jpg', 'a' * 64)
                original = json.dumps(json.loads(state.path.read_text(encoding='utf-8')))
                anchor = '"recent_events": []'
                self.assertIn(anchor, original)
                cases = (
                    original.replace(anchor, '"failures": {}, ' + anchor, 1),
                    original.replace(anchor, '"recent_events": [NaN]', 1),
                    original.replace(anchor, '"recent_events": [1e999]', 1),
                )
                for tampered in cases:
                    with self.subTest(tampered=hash(tampered)):
                        state.path.write_text(tampered, encoding='utf-8')
                        with self.assertRaises(ValueError):
                            MAIN.LinkedUploadState(target)
                        self.assertEqual(tampered, state.path.read_text(encoding='utf-8'))

    def test_uncertain_upload_blocks_different_content_at_same_path(self) -> None:
        """Keep A unresolved when the source changes A to B and back to A.

        Returns:
            None: Neither B nor the restored A may replace the recovery marker.
        """
        with tempfile.TemporaryDirectory() as directory:
            target = mock.Mock()
            target.binding.return_value = 'd' * 64
            path = Path(directory) / 'camera.jpg'
            digest_a, digest_b = 'a' * 64, 'b' * 64
            with mock.patch.object(watcher_state, 'CONFIG_DIR', Path(directory)):
                state = MAIN.LinkedUploadState(target)
                state.mark_uncertain(path, digest_a)
                with self.assertRaises(ValueError):
                    state.mark_uncertain(path, digest_b)
                with self.assertRaises(ValueError):
                    state.mark_uploaded(path, digest_b, 1, {'uploaded': 1})
                restored = MAIN.LinkedUploadState(target)
                self.assertTrue(restored.has_unresolved_upload())
                self.assertTrue(restored.has_uncertain_hash(digest_a))
                self.assertFalse(restored.has_uncertain_hash(digest_b))

    def test_fresh_linked_inventory_removes_previous_match(self) -> None:
        """Forget a deleted server image only after a successful fresh query.

        Returns:
            None: An inventory failure never counts as a successful absence.
        """
        digest = 'a' * 64
        target = mock.Mock()
        target.inventory.side_effect = [
            {'existing': [{'sha256': digest}]},
            {'existing': []},
            RuntimeError('offline'),
        ]
        inventory = http_transport.RemoteInventorySession(1, mock.Mock(), target)
        candidate = {'sha256': digest}
        self.assertTrue(inventory.refresh('', '', [candidate], force=True))
        self.assertTrue(inventory.has_hash(digest))
        self.assertTrue(inventory.refresh('', '', [candidate], force=True))
        self.assertFalse(inventory.has_hash(digest))
        self.assertFalse(inventory.refresh('', '', [candidate], force=True))

    def test_linked_inventory_failure_cannot_reuse_cached_match(self) -> None:
        """Forget an earlier positive match when the next check is uncertain.

        Returns:
            None: A failed refresh or recovery helper never confirms the upload.
        """
        digest = 'a' * 64
        target = mock.Mock()
        target.inventory.side_effect = [
            {'existing': [{'sha256': digest}]}, RuntimeError('unavailable'),
        ]
        inventory = http_transport.RemoteInventorySession(1, mock.Mock(), target)
        candidate = {'sha256': digest}
        self.assertTrue(inventory.refresh('', '', [candidate], force=True))
        self.assertTrue(inventory.has_hash(digest))
        self.assertFalse(inventory.refresh('', '', [candidate], force=True))
        self.assertFalse(inventory.has_hash(digest))
        self.assertFalse(inventory.confirm_after_failure('', '', candidate))
        self.assertEqual(2, target.inventory.call_count)

    def test_uncertain_target_blocks_watcher_and_manual_upload(self) -> None:
        """Retain the exact same-gallery marker across new and changed sources.

        Returns:
            None: Same bytes and changed bytes remain blocked without dispatch.
        """
        cases = (
            ('same_bytes', b'A', False),
            ('changed_file', b'B', True),
        )
        for case_name, candidate_bytes, change_original in cases:
            with self.subTest(case=case_name), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                uncertain_source = root / 'a.jpg'
                uncertain_source.write_bytes(b'A')
                target = mock.Mock()
                target.binding.return_value = 'e' * 64
                with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                    state = MAIN.LinkedUploadState(target)
                    original_digest = MAIN.sha256_file(uncertain_source)
                    state.mark_uncertain(uncertain_source, original_digest)
                    original_marker = state.recovery_marker()
                    original_marker_bytes = state.path.read_bytes()
                    if change_original:
                        source = uncertain_source
                        source.write_bytes(candidate_bytes)
                    else:
                        source = root / 'b.jpg'
                        source.write_bytes(candidate_bytes)

                    candidate_digest = MAIN.sha256_file(source)
                    watcher = object.__new__(watcher_workers.WatcherThread)
                    initialize_watcher_fixture(watcher, MAIN, self)
                    watcher._once_work = None
                    watcher.linked_target = target
                    watcher.state = state
                    watcher.drain_only = True
                    watcher.accepted_paths = {source}
                    watcher.initial_paths = set()
                    watcher._admission_lock = threading.RLock()
                    watcher.events = queue.Queue()
                    watcher.drain_event = threading.Event()
                    watcher.stop_event = threading.Event()
                    watcher.stability = mock.Mock()
                    watcher.stability.stable.return_value = True
                    watcher.persist_drain = mock.Mock()
                    watcher.remote_inventory = mock.Mock()
                    watcher.remote_inventory.refresh.return_value = True
                    watcher.remote_inventory.last_error = None
                    watcher.upload_watched_file = mock.Mock()
                    watcher.emit = mock.Mock()
                    watcher.scan_once(root, '')

                    queued = watcher._queue.head()
                    self.assertFalse(watcher.stop_event.is_set())
                    self.assertEqual('blocked', queued.state)
                    self.assertEqual('prior_upload_review', queued.phase)
                    self.assertEqual(
                        'Earlier linked upload has an unknown result; review required.',
                        queued.reason,
                    )
                    self.assertEqual(candidate_digest, queued.sha256)
                    self.assertEqual(original_marker, state.recovery_marker())
                    self.assertEqual(original_marker_bytes, state.path.read_bytes())
                    watcher.remote_inventory.refresh.assert_not_called()
                    watcher.upload_watched_file.assert_not_called()

                    manual = object.__new__(manual_upload_owner.ManualUploadThread)
                    manual._redirect_refused = threading.Event()
                    manual.linked_target = target
                    manual.linked_state = MAIN.LinkedUploadState(target)
                    self.assertEqual(state.path, manual.linked_state.path)
                    manual.remote_inventory = mock.Mock()
                    manual.wait_if_paused = mock.Mock(return_value=True)
                    manual.update_item = mock.Mock()
                    manual.emit = mock.Mock()
                    manual.stop_event = threading.Event()
                    manual.upload_one('', source, 1, [], None, False)
                    self.assertTrue(manual.stop_event.is_set())
                    manual.emit.assert_any_call(
                        'error', MAIN.LINKED_UPLOAD_UNCERTAIN_REASON,
                    )
                    manual.remote_inventory.refresh.assert_not_called()
                    target.upload.assert_not_called()
                    self.assertEqual(original_marker, manual.linked_state.recovery_marker())
                    self.assertEqual(original_marker_bytes, state.path.read_bytes())
                    self.assertEqual(candidate_bytes, source.read_bytes())

    def test_linked_thumbnail_snapshot_and_changed_source_block_upload(self) -> None:
        """Generate from captured A and refuse upload if the source becomes B.

        Returns:
            None: No remote operation runs with mismatched thumbnails.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'photo.jpg'
            source.write_bytes(b'A')
            digest = hashlib.sha256(b'A').hexdigest()

            def generate(
                snapshot: Path, _root: Path, _client_id: str,
            ) -> list[MAIN.LocalThumbnail]:
                """Change the original while inspecting the independent copy.

                Args:
                    snapshot (Path): Verified private source copy.
                    _root (Path): Unused fixture output root.
                    _client_id (str): Unused request identifier.

                Returns:
                    list[MAIN.LocalThumbnail]: Empty thumbnail descriptor list.
                """
                self.assertEqual(b'A', snapshot.read_bytes())
                source.write_bytes(b'B')
                return []

            with mock.patch.object(thumbnails, 'generate_local_thumbnails', side_effect=generate):
                thumbnails.generate_linked_thumbnails(source, root, 'request', digest)
            self.assertFalse((root / 'request' / 'source-snapshot').exists())

            worker = object.__new__(manual_upload_owner.ManualUploadThread)
            worker._redirect_refused = threading.Event()
            worker.linked_target = mock.Mock()
            worker.linked_state = mock.Mock()
            worker.remote_inventory = mock.Mock()
            worker.wait_if_paused = mock.Mock(return_value=True)
            worker.update_item = mock.Mock()
            worker.emit = mock.Mock()
            worker.progress_lock = threading.Lock()
            worker.stop_event = threading.Event()
            worker.failed = worker.completed_uploads = 0
            worker.upload_one('', source, 1, [], None, False, digest)
            worker.remote_inventory.refresh.assert_not_called()
            worker.linked_target.upload.assert_not_called()
            self.assertTrue(worker.stop_event.is_set())
            self.assertEqual(b'B', source.read_bytes())

    def test_thumbnail_pool_startup_failure_cleans_owned_directory(self) -> None:
        """Clean staging and any created process pool if pool creation fails.

        Returns:
            None: Both executor construction failure paths retain no staging.
        """
        for failure_at in ('process', 'upload'):
            with self.subTest(failure_at=failure_at):
                with tempfile.TemporaryDirectory() as directory:
                    staging = Path(directory) / 'thumbnails'
                    staging.mkdir()
                    worker = object.__new__(manual_upload_owner.ManualUploadThread)
                    worker._redirect_refused = threading.Event()
                    worker.thumbnail_workers = worker.upload_workers = 1
                    worker.emit = mock.Mock()
                    pool = mock.Mock()
                    process_error = RuntimeError('process pool failed')
                    upload_error = RuntimeError('upload pool failed')
                    process = mock.Mock(side_effect=process_error) if failure_at == 'process' else mock.Mock(return_value=pool)
                    upload = mock.Mock(side_effect=upload_error)
                    with mock.patch.object(runtime, 'local_thumbnail_supported', return_value=True), \
                            mock.patch.object(manual_upload_owner.tempfile, 'mkdtemp', return_value=str(staging)), \
                            mock.patch.object(manual_upload_owner.concurrent.futures, 'ProcessPoolExecutor', process), \
                            mock.patch.object(manual_upload_owner.concurrent.futures, 'ThreadPoolExecutor', upload):
                        with self.assertRaises(RuntimeError):
                            worker.run_with_client_thumbnails('')
                    self.assertFalse(staging.exists())
                    if failure_at == 'upload':
                        pool.shutdown.assert_called_once_with(wait=True, cancel_futures=True)
                    else:
                        upload.assert_not_called()


class FrozenDependencyTests(unittest.TestCase):
    """A frozen executable must never relaunch itself as a pip interpreter."""

    def test_frozen_dependency_actions_never_spawn_pip(self) -> None:
        """Keep frozen dependency actions from starting a pip process.

        Returns:
            None: Frozen desktop and AI dependency checks do not invoke pip.
        """
        with mock.patch.object(runtime.sys, "frozen", True, create=True), mock.patch.object(runtime.subprocess, "run") as run:
            with mock.patch.object(runtime, "Image", object()), mock.patch.object(runtime, "pystray", object()):
                self.assertTrue(runtime.install_dependencies_for_current_runtime()[0])
            with mock.patch.object(runtime, "Image", None):
                ok, message = runtime.install_dependencies_for_current_runtime()
                self.assertFalse(ok)
                self.assertIn("Reinstall", message)
            ok, message = ai_dependencies.install_semantic_ai_dependencies_for_current_runtime()
            self.assertFalse(ok)
            self.assertIn("Ollama", message)
            run.assert_not_called()


class ConfigStateTests(unittest.TestCase):
    """Configuration, persistence, migration, and redaction contracts."""

    def test_finish_clears_only_confirmed_captured_key_through_real_owner(self) -> None:
        """Hold revoke admission through the exact ConfigStore cleanup handoff.

        Returns:
            None: The saved key remains until server confirmation and GUI
                persistence; stale events and failed saves never clear a new key.
        """
        for outcome in ('saved', 'save_failed', 'new_generation', 'new_operation'):
            with self.subTest(outcome=outcome), tempfile.TemporaryDirectory() as directory:
                store = MAIN.ConfigStore(Path(directory) / 'config.json')
                config = store.load()
                config.gallery_url = 'http://localhost:8888/Galerie'
                config.api_key = 'pgu_finish_fixture'
                store.save(config)
                captured = MAIN.capture_worker_config(config)
                vault = mock.MagicMock()
                vault.transaction.return_value.__enter__.return_value.read.return_value = None
                owner = MAIN.GuiModeOwner(store.mode_port(config), lambda: vault)
                owner.initialize()
                app = WatcherAppMock()
                app.config = config
                app.config_store = store
                app.mode_owner = owner
                app._save_owned_config.side_effect = (
                    lambda proposed, **options: MAIN.WatcherApp._save_owned_config(
                        app, proposed, **options,
                    )
                )
                operation: flight_workflow.FinalizationWorker

                def server_confirmed() -> None:
                    """Model positive server response after the drain barrier.

                    Returns:
                        None: Records confirmation on this exact finalizer.
                    """
                    operation._gui_work.checkpoint()
                    operation.confirm_server_revocation()

                operation = flight_workflow.FinalizationWorker(
                    [], MAIN.normalize_upload_url(captured.gallery_url), captured.api_key,
                    lambda _cancel, _deadline: None, server_confirmed, True,
                    gui_admission=(owner, store.mode_port(captured)),
                    require_gui_admission=True,
                    config_generation=config._snapshot_token,
                )
                # Synchronous worker execution isolates handoff from scheduling;
                # production's callback-thread boundary has its own UI fixture.
                operation.run()
                self.addCleanup(operation._gui_work.close)
                app.flights.operation = operation
                self.assertEqual('saving_key', operation.snapshot().phase)
                self.assertEqual(
                    'pgu_finish_fixture',
                    json.loads(store.path.read_text(encoding='utf-8'))['api_key'],
                )
                with self.assertRaises(launcher.ModeCoordinatorError):
                    owner.save(mock.Mock())
                if outcome == 'new_operation':
                    app.flights.operation = mock.Mock()
                elif outcome == 'new_generation':
                    replacement = store.load()
                    replacement.api_key = 'pgu_replacement_fixture'
                    store.save(replacement)
                    app.config = replacement
                elif outcome == 'save_failed':
                    app._save_owned_config.side_effect = OSError('fixture disk failure')

                MAIN.WatcherApp.complete_legacy_revocation(app, operation)

                if outcome == 'saved':
                    self.assertEqual('', app.config.api_key)
                    self.assertEqual('', store.load().api_key)
                    self.assertEqual('completed', operation.snapshot().phase)
                elif outcome == 'new_operation':
                    self.assertEqual('pgu_finish_fixture', app.config.api_key)
                    app._save_owned_config.assert_not_called()
                    self.assertEqual('saving_key', operation.snapshot().phase)
                else:
                    self.assertEqual(
                        'pgu_replacement_fixture' if outcome == 'new_generation'
                        else 'pgu_finish_fixture', app.config.api_key,
                    )
                    self.assertEqual('error', operation.snapshot().phase)

    def test_captured_worker_config_is_independent_and_owner_checked(self) -> None:
        """Bind the exact sealed worker copy to the real saved config owner.

        Returns:
            None: Rejects mutation, stale copies and mismatched credentials.
        """
        with tempfile.TemporaryDirectory() as directory:
            store = MAIN.ConfigStore(Path(directory) / 'config.json')
            config = store.load()
            config.gallery_url = 'http://localhost:8888/Galerie'
            config.api_key = 'pgu_fixture'
            store.save(config)
            captured = MAIN.capture_worker_config(config)
            self.assertIsNot(captured, config)
            self.assertIs(captured._snapshot_token, config._snapshot_token)
            self.assertNotIn('pgu_fixture', repr(captured))
            with self.assertRaises(AttributeError):
                captured.api_key = 'pgu_other'
            with self.assertRaises(AttributeError):
                del captured._capture_sealed
            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = None
            owner = MAIN.GuiModeOwner(store.mode_port(config), lambda: vault)
            owner.initialize()
            work = owner.acquire('legacy', store.mode_port(captured))
            work.checkpoint()
            config.api_key = 'pgu_other'
            with self.assertRaises(launcher.ModeCoordinatorError):
                work.checkpoint()
            work.close()
            self.assertEqual('pgu_fixture', captured.api_key)

    def test_mode_coordinator_uses_real_config_port_and_preserves_key(self) -> None:
        """Exercise first setup, legacy and publication through the real port.

        Returns:
            None: A fake vault and real ConfigStore retain exact key and anchor.
        """

        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            config_path = r'C:\Users\Tester\config.json'
            vault = mock.MagicMock()
            transaction = vault.transaction.return_value.__enter__.return_value
            saved: list[ModeRecord | None] = [None]
            transaction.read.side_effect = lambda: saved[0]

            def write_mode(record: ModeRecord) -> None:
                """Store one typed mode record in the isolated vault double.

                Args:
                    record (ModeRecord): Exact selected mode generation.

                Returns:
                    None: Retains the record for subsequent reads.
                """
                saved[0] = record

            transaction.write.side_effect = write_mode
            with mock.patch.object(
                watcher_state._ConfigModeTransaction, 'config_path',
                new_callable=mock.PropertyMock, return_value=config_path,
            ):
                coordinator = ModeCoordinator(store.mode_port(config), vault)
                first = coordinator.refresh()
                self.assertEqual('first_setup', first.state)
                with self.assertRaises(ModeCoordinatorError):
                    coordinator.acquire_work(first, 'legacy')
                config.api_key = 'pgu_fixture'
                store.save(config)
                legacy = coordinator.refresh()
                self.assertEqual('legacy_unmigrated', legacy.state)
                with coordinator.acquire_work(legacy, 'legacy'):
                    pass
                record = ModeRecord(
                    'a' * 32, 'b' * 32, 'linked',
                    profile_path_digest(config_path),
                    'https://gallery.example', 7, UPLOAD_SCOPE, 9,
                )
                linked = coordinator.publish(legacy, record)
                self.assertEqual('linked_disconnected', linked.state)
                self.assertEqual(record, saved[0])
                config.watch_recursive = True
                store.save(config)
                with self.assertRaises(ModeCoordinatorError):
                    coordinator.acquire_work(linked, 'reconnect')
                self.assertEqual('linked_disconnected', coordinator.refresh().state)
                with store.mode_port(config).mode_transaction() as config_tx:
                    self.assertEqual(
                        encode_mode_record(record),
                        config_tx.read_mode_anchor(config_tx.snapshot()),
                    )
            self.assertEqual('pgu_fixture', json.loads(path.read_text())['api_key'])

    def test_mode_anchor_transaction_refreshes_only_bound_config(self) -> None:
        """Keep the live config usable while rejecting older settings copies.

        Returns:
            None: Verifies anchor CAS, token refresh and ordinary-save retention.
        """

        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            config.api_key = 'pgu_fixture'
            store.save(config)
            stale = replace(config, watch_recursive=True)
            record = ModeRecord(
                'a' * 32, 'b' * 32, 'linked',
                profile_path_digest(r'C:\Users\Tester\config.json'),
                'https://gallery.example', 7, UPLOAD_SCOPE, 9,
            )
            payload = encode_mode_record(record)
            port = store.mode_port(config)
            with port.mode_transaction() as transaction:
                before = transaction.snapshot()
                self.assertEqual(str(path), transaction.config_path)
                self.assertIsNone(transaction.read_mode_anchor(before))
                after = transaction.write_mode_anchor(before, payload)
                self.assertEqual(payload, transaction.read_mode_anchor(after))
                with self.assertRaises(OSError):
                    transaction.read_mode_anchor(before)
            with self.assertRaises(OSError):
                store.save(stale)
            config.watch_recursive = True
            store.save(config)
            with store.mode_port(config).mode_transaction() as transaction:
                self.assertEqual(payload, transaction.read_mode_anchor(transaction.snapshot()))
            self.assertEqual('pgu_fixture', json.loads(path.read_text())['api_key'])

    def test_mode_anchor_transaction_refuses_missing_or_stale_config(self) -> None:
        """Do not infer an anchor from first-run or a stale config object.

        Returns:
            None: Checks missing-file and stale-generation transaction refusal.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            with store.mode_port(config).mode_transaction() as transaction:
                missing = transaction.snapshot()
                self.assertEqual('missing', missing.state)
                with self.assertRaises(OSError):
                    transaction.read_mode_anchor(missing)
                with self.assertRaises(OSError):
                    transaction.write_mode_anchor(missing, b'{}')
            old = replace(config)
            store.save(config)
            with self.assertRaises(OSError):
                with store.mode_port(old).mode_transaction():
                    pass

    def test_mode_anchor_transaction_refuses_reentrant_config_operations(self) -> None:
        """A mode transaction excludes reentrant normal config operations.

        Returns:
            None: Refusals and caller failure still release the shared lock.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            store.save(config)
            with self.assertRaises(RuntimeError):
                with store.mode_port(config).mode_transaction() as transaction:
                    transaction.snapshot()
                    with self.assertRaises(OSError):
                        store.save(replace(config, api_key='pgu_new'))
                    with self.assertRaises(OSError):
                        store.load()
                    with self.assertRaises(OSError):
                        with store.mode_port(config).mode_transaction():
                            pass
                    self.assertEqual('valid', transaction.snapshot().state)
                    raise RuntimeError('fixture failure')
            self.assertEqual('', store.load().api_key)

    def test_mode_port_pins_both_config_owner_paths(self) -> None:
        """Refuse mismatched or subsequently changed config-owner paths.

        Returns:
            None: Stale paths cannot read or write the mode anchor.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            other = Path(directory) / 'other.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            store.save(config)
            other.write_text('{"api_key":"other"}', encoding='utf-8')
            store._snapshot_store.path = other
            with self.assertRaises(OSError):
                store.mode_port(config)
            store._snapshot_store.path = path
            port = store.mode_port(config)
            with port.mode_transaction() as transaction:
                snapshot = transaction.snapshot()
                store.path = other
                with self.assertRaises(OSError):
                    transaction.config_path
                with self.assertRaises(OSError):
                    transaction.snapshot()
                with self.assertRaises(OSError):
                    transaction.read_mode_anchor(snapshot)
                with self.assertRaises(OSError):
                    transaction.write_mode_anchor(snapshot, b'{}')
                store.path = path
                self.assertIs(snapshot, transaction.snapshot())
            self.assertEqual('other', json.loads(other.read_text())['api_key'])

    def test_mode_port_preserves_raw_argument_and_pins_owner(self) -> None:
        """Keep pre-Path syntax while observing the actual owned config path.

        Returns:
            None: Raw dot spelling survives and later substitution is refused.
        """
        with tempfile.TemporaryDirectory() as directory:
            raw = directory + os.sep + '.' + os.sep + 'config.json'
            path = Path(raw)
            args = MAIN.parse_args(['--config', raw])
            store = MAIN.ConfigStore(args.config)
            config = store.load()
            store.save(config)
            port = store.mode_port(config)
            with port.mode_transaction() as transaction:
                snapshot = transaction.snapshot()
                self.assertEqual(raw, transaction.config_path)
                self.assertNotEqual(raw, str(store.path))
                store._mode_raw_path = str(path)
                with self.assertRaises(OSError):
                    transaction.read_mode_anchor(snapshot)
                store._mode_raw_path = raw
                self.assertIsNone(transaction.read_mode_anchor(snapshot))
            path_store = MAIN.ConfigStore(path)
            path_config = path_store.load()
            with path_store.mode_port(path_config).mode_transaction() as transaction:
                self.assertEqual(str(path), transaction.config_path)

    def test_raw_windows_aliases_remain_visible_without_touching_unc(self) -> None:
        """Preserve UNC and alias bytes without opening their remote paths.

        Returns:
            None: Legacy absence is allowed; invalid v2 bindings are refused.
        """

        aliases = (r'C:\gallery\.\config.json', r'C:\gallery\..\config.json',
                   r'\\server\share\config.json')
        for raw in aliases:
            with self.subTest(raw=raw):
                args = MAIN.parse_args(['--config', raw])
                store = MAIN.ConfigStore(args.config)
                port = store.mode_port(MAIN.WatcherConfig())
                self.assertEqual(raw, port._raw_path)
                self.assertEqual(('legacy_unmigrated', None), resolve_mode(
                    None, None, config_verified=True, config_path=raw,
                ))
                with self.assertRaises(UploadModeError):
                    profile_path_digest(raw)

    def test_mode_port_refuses_unpersisted_live_config_changes(self) -> None:
        """Never bind mode evidence to different in-memory connection fields.

        Returns:
            None: Unsaved first-run and existing-config changes are refused.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            config.api_key = 'pgu_unsaved'
            with self.assertRaises(OSError):
                with store.mode_port(config).mode_transaction():
                    pass
            self.assertFalse(path.exists())
            store.save(config)
            with store.mode_port(config).mode_transaction() as transaction:
                self.assertEqual('valid', transaction.snapshot().state)
                config.api_key = 'pgu_changed_without_save'
                with self.assertRaises(OSError):
                    transaction.snapshot()
            self.assertEqual('pgu_unsaved', store.load().api_key)

    def test_first_launch_creates_parent_and_saves_legacy_config(self) -> None:
        """Allow a first-run or explicitly selected not-yet-created directory.

        Returns:
            None: Loads defaults and saves a gallery-scoped legacy key.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'new-profile' / 'config.json'
            store = MAIN.ConfigStore(path)
            config = store.load()
            config.api_key = 'pgu_fixture'
            config.gallery_url = 'http://localhost:8888/Galerie'
            store.save(config)
            self.assertEqual('pgu_fixture', MAIN.ConfigStore(path).load().api_key)

    def test_migration_and_save_preserve_unowned_config_values(self) -> None:
        """Keep saved credentials and opaque metadata through normal rewrites.

        Returns:
            None: Asserts migration and ordinary saving preserve unknown data.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            opaque = b'{"fraction":0.1234567890123456789,"s":"\\u0041"}'
            path.write_bytes(
                b'{"gallery_url":"http://localhost:8888/Galerie",'
                b'"api_key":"pgu_fixture","future_mode":' + opaque + b'}'
            )
            store = MAIN.ConfigStore(path)
            config = store.load()
            self.assertEqual('pgu_fixture', config.api_key)
            self.assertIn(b'"future_mode":' + opaque, path.read_bytes())
            store.save(replace(config, watch_recursive=True))
            self.assertIn(b'"future_mode":' + opaque, path.read_bytes())
            self.assertEqual('pgu_fixture', json.loads(path.read_text())['api_key'])

    def test_direct_first_save_retry_requires_unchanged_missing_snapshot(self) -> None:
        """Allow retry after pre-publication failure without ignoring a new file.

        Returns:
            None: Retries an unchanged missing path and refuses a raced creation.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            config = MAIN.WatcherConfig(api_key='pgu_fixture')
            with mock.patch('uploader.config_snapshot.os.fsync', side_effect=OSError):
                with self.assertRaises(OSError):
                    store.save(config)
            self.assertFalse(path.exists())
            store.save(config)
            self.assertEqual('pgu_fixture', json.loads(path.read_text())['api_key'])

            other_path = Path(directory) / 'other.json'
            other = MAIN.ConfigStore(other_path)
            other_config = MAIN.WatcherConfig(api_key='pgu_fixture')
            with mock.patch('uploader.config_snapshot.os.fsync', side_effect=OSError):
                with self.assertRaises(OSError):
                    other.save(other_config)
            other_path.write_text('{"api_key":"newer"}', encoding='utf-8')
            with self.assertRaises(OSError):
                other.save(other_config)
            self.assertEqual('newer', json.loads(other_path.read_text())['api_key'])

    def test_stale_config_copy_cannot_overwrite_newer_save(self) -> None:
        """Reject old UI copies even when the owner has a newer snapshot.

        Returns:
            None: Retains the current key and the latest validated file.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            store = MAIN.ConfigStore(path)
            current = store.load()
            old = replace(current, watch_recursive=True)
            latest = replace(current, api_key='pgu_new')
            store.save(latest)
            self.assertNotIn('_snapshot_token', latest.to_dict())
            self.assertNotIn('_snapshot_token', repr(latest))
            with self.assertRaises(OSError):
                store.save(old)
            self.assertEqual('pgu_new', json.loads(path.read_text())['api_key'])

    def test_corrupt_config_refuses_gui_and_command_admission(self) -> None:
        """Keep damaged configuration unchanged and prevent startup workers.

        Returns:
            None: Checks default Qt, explicit Legacy Tk, tray and command modes.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'config.json'
            original = b'{"api_key":"pgu_fixture",'
            path.write_bytes(original)
            for arguments in (
                [], ['--gui-backend', 'tkinter'], ['--once'], ['--startup'],
                ['--configure-startup'],
            ):
                with (
                    self.subTest(arguments=arguments),
                    mock.patch.object(watcher_state, 'CONFIG_DIR', path.parent),
                    mock.patch.object(launcher, 'WindowsInstance') as instance,
                    mock.patch.object(launcher, 'setup_logging'),
                    mock.patch.object(launcher, '_start_qt_supervisor') as supervise,
                    mock.patch.object(launcher, 'WatcherApp') as app,
                    mock.patch.object(launcher, 'run_once') as once,
                    mock.patch.object(launcher, 'synchronize_startup') as startup,
                    mock.patch.object(runtime, 'messagebox') as messages,
                    mock.patch.object(launcher.sys, 'stderr', io.StringIO()),
                ):
                    instance.return_value.acquire.return_value = True
                    self.assertEqual(1, launcher.main(arguments + ['--config', str(path)]))
                    supervise.assert_not_called()
                    app.assert_not_called()
                    once.assert_not_called()
                    startup.assert_not_called()
                    if '--once' in arguments or '--configure-startup' in arguments:
                        messages.showerror.assert_not_called()
                    else:
                        messages.showerror.assert_called_once()
                    self.assertEqual(original, path.read_bytes())

    def test_once_requires_real_mode_admission_for_the_complete_scan(self) -> None:
        """Hold the verified legacy work lease until the worker has returned.

        Returns:
            None: An unmigrated config uses the existing API-key worker once.
        """

        with tempfile.TemporaryDirectory() as directory:
            store = MAIN.ConfigStore(Path(directory) / 'config.json')
            config = store.load()
            config.gallery_url = 'http://localhost:8888/Galerie'
            config.api_key = 'pgu_fixture'
            store.save(config)
            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = None
            observed: list[ModeCoordinator] = []

            def coordinator_factory(port: ModeConfigPort, owner: ModeVaultPort) -> ModeCoordinator:
                """Keep the actual coordinator available for lease assertions.

                Args:
                    port (ModeConfigPort): ConfigStore-owned transaction port.
                    owner (ModeVaultPort): Synthetic mode vault transaction port.

                Returns:
                    ModeCoordinator: Actual coordinator used by the scan.
                """
                coordinator = ModeCoordinator(port, owner)
                observed.append(coordinator)
                return coordinator

            with mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                    mock.patch.object(launcher, 'ModeCoordinator', side_effect=coordinator_factory), \
                    mock.patch.object(launcher, 'setup_logging'), \
                    mock.patch.object(watcher_state, 'CONFIG_DIR', Path(directory) / 'profile'), \
                    mock.patch.object(launcher, 'WatcherThread') as worker:
                worker.return_value._queue = None
                worker.return_value._pending_transport = None
                def scan(_folder: Path, _url: str) -> None:
                    """Verify a transition cannot start while the scan is active.

                    Args:
                        _folder (Path): Unused fixture watch folder.
                        _url (str): Unused normalized upload endpoint.

                    Returns:
                        None: The actual admission lease is still held.
                    """
                    with self.assertRaises(ModeCoordinatorError):
                        observed[0].refresh()

                worker.return_value.scan_once.side_effect = scan
                self.assertEqual(0, launcher.run_once(config, store))
                worker.assert_called_once()
                self.assertIs(config, worker.call_args.args[0])
                worker.return_value.scan_once.assert_called_once()
                self.assertEqual('legacy_unmigrated', observed[0].refresh().state)
        with self.assertRaises(TypeError):
            launcher.run_once(MAIN.WatcherConfig())

    def test_once_checks_retained_capture_scope_before_scanning(self) -> None:
        """Apply the retained-root guard before the one-shot scanner can admit.

        Returns:
            None: Overlapping or unverifiable scopes stop safely; unrelated
                scopes continue through the existing one-shot owner.
        """
        scenarios = (
            ('overlap', True), ('unverifiable', OSError('private fixture path')),
            ('unrelated', False),
        )
        for scenario, result in scenarios:
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                folder = root / 'photos'
                folder.mkdir()
                store = MAIN.ConfigStore(root / 'config.json')
                config = store.load()
                config.gallery_url = 'http://localhost:8888/Galerie'
                config.api_key = 'pgu_fixture'
                config.watched_folder = str(folder)
                store.save(config)
                vault = mock.MagicMock()
                vault.transaction.return_value.__enter__.return_value.read.return_value = None
                with (
                    mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault),
                    mock.patch.object(launcher, 'setup_logging'),
                    mock.patch.object(watcher_state, 'CONFIG_DIR', root / 'profile'),
                    mock.patch.object(
                        launcher, 'capacity_handoff_overlaps',
                        side_effect=(result if isinstance(result, BaseException) else None),
                        return_value=(result if type(result) is bool else None),
                    ) as guard,
                    mock.patch.object(launcher, 'WatcherThread') as worker,
                    mock.patch.object(launcher.sys, 'stderr', io.StringIO()) as stderr,
                ):
                    worker.return_value._queue = None
                    worker.return_value._pending_transport = None
                    code = launcher.run_once(config, store)

                guard.assert_called_once_with(
                    root / 'profile', folder.absolute(), config.watch_recursive,
                )
                if scenario == 'unrelated':
                    self.assertEqual(0, code)
                    worker.return_value.scan_once.assert_called_once()
                    self.assertNotIn(str(folder), stderr.getvalue())
                else:
                    self.assertEqual(1, code)
                    worker.return_value.scan_once.assert_not_called()
                    self.assertNotIn(str(folder), stderr.getvalue())
                    self.assertNotIn('private fixture path', stderr.getvalue())

    def test_once_reports_live_transport_and_keeps_mode_owner_until_completion(self) -> None:
        """Observe held one-scan transport without releasing its admission fence.

        Returns:
            None: One bounded wait slice reports retention; a later physical
                completion releases the same mode owner and preserves return code.
        """
        with tempfile.TemporaryDirectory() as directory:
            store = MAIN.ConfigStore(Path(directory) / 'config.json')
            config = store.load()
            config.gallery_url = 'http://localhost:8888/Galerie'
            config.api_key = 'pgu_fixture'
            store.save(config)
            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = None
            observed: list[ModeCoordinator] = []
            wait_timeouts: list[float] = []

            def coordinator_factory(
                port: ModeConfigPort, owner: ModeVaultPort,
            ) -> ModeCoordinator:
                """Capture the real coordinator used for the once-mode scan.

                Args:
                    port (ModeConfigPort): ConfigStore transaction port.
                    owner (ModeVaultPort): Synthetic vault transaction port.
                Returns:
                    ModeCoordinator: The exact coordinator used by run_once.
                """
                coordinator = ModeCoordinator(port, owner)
                observed.append(coordinator)
                return coordinator

            pending = mock.Mock()

            def wait_for_transport(timeout: float) -> bool:
                """Model one timed observation followed by physical completion.

                Args:
                    timeout (float): Required bounded owner observation interval.
                Returns:
                    bool: False for the first observation, then physical completion.
                """
                wait_timeouts.append(timeout)
                with self.assertRaises(ModeCoordinatorError):
                    observed[0].refresh()
                with self.assertRaises(RuntimeError):
                    flight_jobs.WorkspaceLease(
                        watcher_state.CONFIG_DIR,
                        lock_name=launcher.WATCHER_ONCE_LOCK,
                    )
                competing_pipeline = linked_upload.UploadPipelineLease(
                    watcher_state.CONFIG_DIR,
                )
                with self.assertRaises(linked_upload.LinkingError):
                    competing_pipeline.acquire()
                return len(wait_timeouts) > 1

            pending.wait.side_effect = wait_for_transport
            expected_diagnostic = (
                '[watcher-recovery] stage=once; '
                'reason=transport_still_active; '
                'action=retaining_profile_and_upload_ownership'
            )
            with (
                mock.patch.object(
                    launcher, 'WindowsUploadModeStore', return_value=vault,
                ),
                mock.patch.object(
                    launcher, 'ModeCoordinator', side_effect=coordinator_factory,
                ),
                mock.patch.object(launcher, 'setup_logging'),
                mock.patch.object(
                    watcher_state, 'CONFIG_DIR', Path(directory) / 'profile',
                ),
                mock.patch.object(launcher, 'WatcherThread') as worker,
                mock.patch.object(launcher.logging, 'warning') as warning,
            ):
                worker.return_value._queue = None
                worker.return_value._pending_transport = pending
                self.assertEqual(0, launcher.run_once(config, store))

            self.assertEqual(
                [launcher.WATCHER_OWNER_WAIT_POLL_SECONDS] * 2,
                wait_timeouts,
            )
            warning.assert_called_once_with(expected_diagnostic)
            self.assertEqual('legacy_unmigrated', observed[0].refresh().state)

    def test_once_refuses_unavailable_or_first_setup_before_worker(self) -> None:
        """Treat missing config or a vault failure as no authority to scan.

        Returns:
            None: The worker is never constructed for either unavailable state.
        """
        for scenario in ('first_setup', 'vault_unavailable', 'vault_open_failure',
                         'mismatched_config', 'bad_anchor'):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as directory:
                store = MAIN.ConfigStore(Path(directory) / 'config.json')
                config = store.load()
                if scenario != 'first_setup':
                    store.save(config)
                if scenario == 'bad_anchor':
                    path = store.path
                    document = json.loads(path.read_text(encoding='utf-8'))
                    document['upload_mode_v2'] = {'invalid': True}
                    path.write_text(json.dumps(document), encoding='utf-8')
                    config = store.load()
                vault = mock.MagicMock()
                vault.transaction.return_value.__enter__.return_value.read.return_value = None
                if scenario == 'vault_unavailable':
                    vault.transaction.side_effect = OSError('fixture vault unavailable')
                if scenario == 'mismatched_config':
                    config = replace(config, api_key='pgu_unsaved')
                with mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                        mock.patch.object(launcher, 'WatcherThread') as worker, \
                        mock.patch.object(launcher.sys, 'stderr', io.StringIO()):
                    if scenario == 'vault_open_failure':
                        launcher.WindowsUploadModeStore.side_effect = OSError('fixture vault open failed')
                    self.assertEqual(1, launcher.run_once(config, store))
                    worker.assert_not_called()

    def test_once_rechecks_evidence_for_each_network_attempt(self) -> None:
        """Stop alternate routes, redirects and thumbnail fallback on mode drift.

        Returns:
            None: A real coordinator uses a fake vault and no network or
                Windows API; only verified attempts reach the fake transport.
        """
        scenarios = (
            'healthy', 'after_inventory', 'inventory_route', 'redirect',
            'upload_route', 'thumbnail_fallback', 'reconcile',
        )
        for scenario in scenarios:
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                source = root / 'photo.jpg'
                source.write_bytes(b'synthetic fixture photo')
                store = MAIN.ConfigStore(root / 'config.json')
                config = store.load()
                config.watched_folder = str(root)
                config.gallery_url = 'http://localhost:8888/Galerie'
                config.api_key = 'pgu_fixture'
                config.create_thumbnails = scenario == 'thumbnail_fallback'
                store.save(config)
                vault = mock.MagicMock()
                vault_reader = vault.transaction.return_value.__enter__.return_value
                vault_reader.read.return_value = None
                state = mock.MagicMock()
                state.already_uploaded_path.return_value = False
                state.already_uploaded_hash.return_value = False
                state.retry_allowed.return_value = True
                attempts: list[str] = []
                handlers: list[http_transport._GalleryKeyRedirectHandler] = []
                opener = mock.MagicMock()

                def make_opener(handler: http_transport._GalleryKeyRedirectHandler) -> mock.MagicMock:
                    """Capture the real redirect guard and return a fake opener.

                    Args:
                        handler (http_transport._GalleryKeyRedirectHandler): Guard for
                            the synthetic request's redirects.

                    Returns:
                        mock.MagicMock: Opener that never contacts a network.
                    """
                    handlers.append(handler)
                    return opener

                def open_request(http_request: http_transport.request.Request, timeout: float) -> mock.MagicMock:
                    """Simulate one request and optionally invalidate evidence.

                    Args:
                        http_request (http_transport.request.Request): Inventory or
                            multipart request submitted by the worker.
                        timeout (float): Existing socket timeout, unused here.

                    Returns:
                        mock.MagicMock: Context-managed synthetic JSON response.

                    Raises:
                        error.HTTPError: Synthetic routing-only 404.
                        error.URLError: Synthetic failed upload transport.
                        launcher.ModeCoordinatorError: Redirect evidence changed.
                    """
                    is_inventory = http_request.get_header('Content-type').startswith('application/json')
                    attempts.append('inventory' if is_inventory else 'upload')
                    if scenario == 'redirect' and is_inventory:
                        vault_reader.read.return_value = 'unavailable fixture evidence'
                        handlers[-1].redirect_request(
                            http_request, io.BytesIO(), 302, 'Found',
                            email.message.Message(),
                            'http://localhost:8888/Galerie/redirected',
                        )
                    if ((scenario == 'inventory_route' and is_inventory)
                            or (scenario == 'upload_route' and not is_inventory)):
                        vault_reader.read.return_value = 'unavailable fixture evidence'
                        raise error.HTTPError(
                            http_request.full_url, 404, 'Not Found', {},
                            io.BytesIO(b'non-JSON routing error'),
                        )
                    if scenario == 'thumbnail_fallback' and not is_inventory:
                        vault_reader.read.return_value = 'unavailable fixture evidence'
                        raise error.URLError('synthetic transport failure')
                    if scenario == 'reconcile' and not is_inventory:
                        vault_reader.read.return_value = 'unavailable fixture evidence'
                        raise error.URLError('Remote end closed connection without response')
                    if scenario == 'after_inventory' and is_inventory:
                        vault_reader.read.return_value = 'unavailable fixture evidence'
                    response = mock.MagicMock()
                    response_body = (
                        b'{"ok":true,"existing":[],"checked":1}' if is_inventory
                        else b'{"ok":true,"uploaded":1,"scanned":1}'
                    )
                    response.__enter__.return_value = io.BytesIO(response_body)
                    return response

                opener.open.side_effect = open_request
                with mock.patch.object(watcher_state, 'CONFIG_DIR', root / 'profile'), \
                        mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                        mock.patch.object(watcher_state, 'UploadState', return_value=state), \
                        mock.patch.object(watch_common, 'FileStabilityTracker') as stability, \
                        mock.patch.object(watcher_workers, 'SimConnectCameraClient'), \
                        mock.patch.object(launcher, 'setup_logging'), \
                        mock.patch.object(runtime, 'local_thumbnail_supported', return_value=True), \
                        mock.patch.object(thumbnails, 'generate_local_thumbnails', return_value=[]), \
                        mock.patch.object(http_transport.request, 'build_opener', side_effect=make_opener), \
                        mock.patch.object(launcher.sys, 'stderr', io.StringIO()):
                    stability.return_value.stable.return_value = True
                    result = launcher.run_once(config, store)
                if scenario == 'healthy':
                    self.assertEqual(0, result)
                    self.assertEqual(['inventory', 'upload'], attempts)
                    state.mark_uploaded.assert_not_called()
                else:
                    self.assertEqual(1, result)
                    expected = (['inventory', 'upload'] if scenario in
                                ('upload_route', 'thumbnail_fallback', 'reconcile')
                                else ['inventory'])
                    self.assertEqual(expected, attempts)
                    state.mark_uploaded.assert_not_called()
                    state.mark_failure.assert_not_called()

    def test_once_main_preserves_raw_config_argument(self) -> None:
        """Pass the original CLI spelling into the owned once-mode config port.

        Returns:
            None: The raw dot component survives while legacy scanning is admitted.
        """
        with tempfile.TemporaryDirectory() as directory:
            raw = directory + os.sep + '.' + os.sep + 'config.json'
            store = MAIN.ConfigStore(raw)
            config = store.load()
            store.save(config)
            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = None
            with mock.patch.object(launcher, 'WindowsInstance') as instance, \
                    mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                    mock.patch.object(launcher, 'ModeCoordinator', wraps=launcher.ModeCoordinator) as owner, \
                    mock.patch.object(launcher, 'setup_logging'), \
                    mock.patch.object(watcher_state, 'CONFIG_DIR', Path(directory) / 'profile'), \
                    mock.patch.object(launcher, 'WatcherThread') as worker:
                worker.return_value._queue = None
                worker.return_value._pending_transport = None
                instance.return_value.acquire.return_value = True
                self.assertEqual(0, launcher.main(['--once', '--config', raw]))
                self.assertEqual(raw, owner.call_args.args[0]._raw_path)
                worker.return_value.scan_once.assert_called_once()
                instance.return_value.close.assert_called_once()

    def test_once_refuses_persisted_linked_mode_before_worker(self) -> None:
        """An owned linked record cannot fall back to saved API-key scanning.

        Returns:
            None: Matching linked config and vault are observed but never scanned.
        """

        with tempfile.TemporaryDirectory() as directory:
            store = MAIN.ConfigStore(Path(directory) / 'config.json')
            config = store.load()
            store.save(config)
            raw = r'C:\Users\Tester\config.json'
            record = ModeRecord('a' * 32, 'b' * 32, 'linked', profile_path_digest(raw),
                                'https://gallery.example', 7, UPLOAD_SCOPE, 9)
            with store.mode_port(config).mode_transaction() as transaction:
                transaction.write_mode_anchor(transaction.snapshot(), encode_mode_record(record))
            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = record
            with mock.patch.object(watcher_state._ConfigModeTransaction, 'config_path',
                                   new_callable=mock.PropertyMock, return_value=raw), \
                    mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                    mock.patch.object(launcher, 'WatcherThread') as worker, \
                    mock.patch.object(launcher.sys, 'stderr', io.StringIO()):
                self.assertEqual(1, launcher.run_once(config, store))
                worker.assert_not_called()

    def test_once_accepts_confirmed_legacy_and_unmigrated_unc(self) -> None:
        """Permit only validated legacy evidence, including an unbound UNC path.

        Returns:
            None: Both cases admit the API-key scan with a synthetic vault.
        """

        for bound in (False, True):
            with self.subTest(bound=bound), tempfile.TemporaryDirectory() as directory:
                store = MAIN.ConfigStore(Path(directory) / 'config.json')
                config = store.load()
                store.save(config)
                raw = r'C:\Users\Tester\config.json' if bound else r'\\server\share\config.json'
                record = None
                if bound:
                    record = ModeRecord('a' * 32, 'b' * 32, 'legacy', profile_path_digest(raw))
                    with store.mode_port(config).mode_transaction() as transaction:
                        transaction.write_mode_anchor(transaction.snapshot(), encode_mode_record(record))
                vault = mock.MagicMock()
                vault.transaction.return_value.__enter__.return_value.read.return_value = record
                with mock.patch.object(watcher_state._ConfigModeTransaction, 'config_path',
                                       new_callable=mock.PropertyMock, return_value=raw), \
                        mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                        mock.patch.object(launcher, 'setup_logging'), \
                        mock.patch.object(watcher_state, 'CONFIG_DIR', Path(directory) / 'profile'), \
                        mock.patch.object(launcher, 'WatcherThread') as worker:
                    worker.return_value._queue = None
                    worker.return_value._pending_transport = None
                    self.assertEqual(0, launcher.run_once(config, store))
                    worker.return_value.scan_once.assert_called_once()

    def test_once_releases_lease_when_scan_fails(self) -> None:
        """Close admission after a failed scan without printing private values.

        Returns:
            None: Failure returns nonzero and coordinator can observe again.
        """

        with tempfile.TemporaryDirectory() as directory:
            store = MAIN.ConfigStore(Path(directory) / 'config.json')
            config = store.load()
            config.api_key = 'pgu_sensitive_fixture'
            store.save(config)
            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = None
            coordinator = ModeCoordinator(store.mode_port(config), vault)
            stderr = io.StringIO()
            with mock.patch.object(launcher, 'WindowsUploadModeStore', return_value=vault), \
                    mock.patch.object(launcher, 'ModeCoordinator', return_value=coordinator), \
                    mock.patch.object(launcher, 'setup_logging'), \
                    mock.patch.object(launcher, 'WatcherThread') as worker, \
                    mock.patch.object(launcher.sys, 'stderr', stderr):
                worker.return_value.scan_once.side_effect = OSError('pgu_sensitive_fixture')
                self.assertEqual(1, launcher.run_once(config, store))
            self.assertNotIn('pgu_sensitive_fixture', stderr.getvalue())
            self.assertEqual('legacy_unmigrated', coordinator.refresh().state)

    def test_restart_restores_saved_paths_and_local_options(self) -> None:
        """Keep prior folder, runtime and uploader choices across a new store.

        Returns:
            None: A fresh app configuration reader recovers the saved settings.
        """
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "config.json"
            saved = MAIN.WatcherConfig(
                watched_folder=str(Path(tmp) / "screenshots"),
                simconnect_dll_path=str(Path(tmp) / "SimConnect.dll"),
                gallery_url="https://gallery.test/index.php?page=upload_automation_upload",
                api_key="test-gallery-key",
                watch_recursive=True,
                sync_utc_time=True,
                delete_uploaded_files=False,
            )
            MAIN.ConfigStore(path).save(saved)
            restored = MAIN.ConfigStore(path).load()
            self.assertEqual(saved.to_dict(), restored.to_dict())

    def test_config_migration_preserves_legacy_keys_and_clamps_new_values(self) -> None:
        """Preserve legacy values while clamping new configuration fields.

        Returns:
            None: Confirms migrated schema, credentials and bounded preferences.
        """
        payload = {
            "gallery_url": "https://example.test",
            "api_key": "secret",
            "archive_max_entries": -4,
            "archive_max_compression_ratio": "999999",
            "manual_thumbnail_mode": "nonsense",
        }
        migrated, changed = migrate_config_payload(payload)
        self.assertTrue(changed)
        self.assertEqual(CONFIG_SCHEMA_VERSION, migrated["schema_version"])
        self.assertEqual("https://example.test", migrated["gallery_url"])
        self.assertEqual("secret", migrated["api_key"])
        self.assertEqual(10, migrated["archive_max_entries"])
        self.assertEqual(10000.0, migrated["archive_max_compression_ratio"])
        self.assertEqual("server", migrated["manual_thumbnail_mode"])

    def test_config_defaults_preserve_saved_deletion_opt_out(self) -> None:
        """Enable new Watcher deletion settings while preserving a saved off choice.

        Returns:
            None: Other existing configuration defaults retain their contract.
        """
        migrated, _ = migrate_config_payload({})
        self.assertFalse(migrated["watch_recursive"])
        self.assertTrue(migrated["delete_uploaded_files"])
        self.assertFalse(
            migrate_config_payload({"delete_uploaded_files": False})[0][
                "delete_uploaded_files"
            ]
        )
        self.assertEqual("server", migrated["manual_thumbnail_mode"])
        self.assertTrue(migrated["close_to_tray"])
        self.assertEqual(
            DEFAULTS["activity_history_limit"],
            migrated["activity_history_limit"],
        )

    def test_atomic_state_write_and_restart_job_recovery(self) -> None:
        """Persist queued job state and restore it from the durable store.

        Returns:
            None: Verifies the recovered job retains its identity and queued item.
        """
        with tempfile.TemporaryDirectory() as tmp:
            state = Path(tmp) / "state.json"
            atomic_write_json(state, {"schema_version": 2, "uploaded_paths": {}, "uploaded_hashes": {}, "failures": {}, "jobs": {}, "recent_events": []})
            store = JobStateStore(state)
            source = Path(tmp) / "photo.jpg"
            source.write_bytes(b"jpeg-like")
            job = ImportJob.create("files", "one file", "gallery")
            item = ImportItem.create(source)
            item.transition("queued")
            job.items = [item]
            job.bytes_total = item.size
            store.save_job(job)
            recovered = store.recoverable_jobs()
            self.assertEqual([job.id], [entry.id for entry in recovered])
            self.assertEqual("queued", recovered[0].items[0].state)

    def test_malformed_state_is_quarantined(self) -> None:
        """Move malformed upload state aside during recovery.

        Returns:
            None: Confirms defaults load and one malformed-state backup remains.
        """
        with tempfile.TemporaryDirectory() as tmp:
            state = Path(tmp) / "upload_state.json"
            state.write_text("{broken", encoding="utf-8")
            loaded = load_upload_state(state, quarantine_bad=True)
            self.assertEqual(2, loaded["schema_version"])
            quarantined = list(Path(tmp).glob("upload_state.json.malformed-*"))
            self.assertEqual(1, len(quarantined))

    def test_secret_and_path_redaction(self) -> None:
        """Remove credentials and local path details from diagnostic text.

        Returns:
            None: Confirms secrets and private filenames are redacted explicitly.
        """
        secret = "API-KEY-123"
        source = f"API key: {secret}\nAuthorization=Bearer-X\nC:\\Users\\Someone\\Pictures\\private.jpg"
        redacted = redact_text(source, [secret], redact_paths=True)
        self.assertNotIn(secret, redacted)
        self.assertNotIn("private.jpg", redacted)
        self.assertIn("[REDACTED]", redacted)
        self.assertIn("[LOCAL PATH]", redacted)


class URLAndUploadStateTests(unittest.TestCase):
    """Check URL handling and legacy upload state and inventory behavior."""

    def test_failed_fresh_inventory_cannot_reuse_an_older_match(self) -> None:
        """Discard stale positive hashes when the next legacy request fails.

        Returns:
            None: The same candidate is no longer a usable duplicate match.
        """
        inventory = http_transport.RemoteInventorySession(http_transport.DEFAULT_INVENTORY_REFRESH_SECONDS, mock.Mock())
        digest = 'a' * 64
        candidate = {'client_id': 'fixture', 'filename': 'photo.jpg',
                     'size': 5, 'sha256': digest}
        responses = [
            ({'ok': True, 'action': 'inventory',
              'existing': [{'sha256': digest}]},
             'https://gallery.example/api/upload'),
            RuntimeError('synthetic unavailable server'),
        ]
        with mock.patch.object(http_transport, 'post_json_resolved', side_effect=responses):
            self.assertTrue(inventory.refresh('https://gallery.example', 'key',
                                              [candidate], force=True))
            self.assertTrue(inventory.has_hash(digest))
            self.assertEqual('https://gallery.example/api/upload',
                             inventory.resolved_endpoint)
            self.assertFalse(inventory.refresh('https://gallery.example', 'key',
                                               [candidate], force=True))
        self.assertFalse(inventory.has_hash(digest))
        self.assertEqual('', inventory.resolved_endpoint)

    """Exercise legacy endpoint, credential redirect and upload state behavior."""

    def test_watcher_retains_pending_queue_after_unsafe_redirect(self) -> None:
        """Publish a safe failure and keep accepted photos for finalization.

        Returns:
            None: The persistent queue retains its exact pending photo and error.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'photo.jpg'
            source.write_bytes(b'fixture photo')
            watcher = object.__new__(watcher_workers.WatcherThread)
            initialize_watcher_fixture(watcher, MAIN, self)
            watcher._linked_lease = None
            watcher._once_work = None
            watcher._admission_lock = threading.RLock()
            watcher.stop_event = threading.Event()
            watcher.config = MAIN.WatcherConfig(watched_folder=str(root))
            watcher.accepted_paths = {source}
            watcher.initial_paths = set()
            watcher.initial_captured = True
            watcher.events = queue.Queue()
            watcher.drain_manifest = root / 'watch-drain.json'
            watcher.drain_only = True
            watcher.drain_requested_at = 0.0
            watcher.drain_error = ''
            watcher.emit = mock.Mock()
            watcher.configure_drain(root, ())
            watcher._reconcile_watch_queue(root)
            watcher.request_drain()
            watcher._run_owned = mock.Mock(
                side_effect=http_transport.GalleryKeyRedirectError('unsafe URL and key'),
            )
            watcher_workers.WatcherThread.run(watcher)
            saved = json.loads(watcher.drain_manifest.read_text(encoding='utf-8'))
            self.assertEqual([str(source)], saved['pending'])
            self.assertIn('redirect was refused', saved['error'])
            self.assertNotIn('unsafe URL and key', saved['error'])
            self.assertTrue(watcher.stop_event.is_set())
            watcher.emit.assert_called_once_with('error', saved['error'])

    def test_unsafe_redirect_does_not_trigger_thumbnail_fallback(self) -> None:
        """Refuse a second upload after a thumbnail request redirect fails.

        Returns:
            None: The redirect error escapes after exactly one multipart call.
        """
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'photo.jpg'
            source.write_bytes(b'fixture photo')
            watcher = object.__new__(watcher_workers.WatcherThread)
            initialize_watcher_fixture(watcher, MAIN, self)
            watcher._once_work = None
            watcher.linked_target = None
            watcher.config = MAIN.WatcherConfig(api_key='pgu_fixture', create_thumbnails=True)
            watcher.emit = mock.Mock()
            with mock.patch.object(runtime, 'local_thumbnail_supported', return_value=True), \
                    mock.patch.object(thumbnails, 'generate_local_thumbnails', return_value=[]), \
                    mock.patch.object(http_transport, 'multipart_upload',
                                      side_effect=http_transport.GalleryKeyRedirectError('refused')) as upload:
                with self.assertRaises(http_transport.GalleryKeyRedirectError):
                    watcher.upload_watched_file('http://localhost:8888/Galerie', source, {})
                upload.assert_called_once()

    def test_manual_redirect_refusal_stops_new_work_and_retains_source(self) -> None:
        """Keep ambiguous manual transfers unresolved after any redirect refusal.

        Returns:
            None: Inventory, upload and reconciliation failures stop the batch
                without confirming or retrying the retained original.
        """
        for scenario in ('inventory', 'upload'):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as directory:
                source = Path(directory) / 'photo.jpg'
                source.write_bytes(b'fixture photo')
                worker = object.__new__(manual_upload_owner.ManualUploadThread)
                worker._redirect_refused = threading.Event()
                worker.stop_event = threading.Event()
                worker.progress_lock = threading.Lock()
                worker.failed = worker.completed_uploads = 0
                worker.linked_target = None
                worker.linked_state = None
                worker.config = MAIN.WatcherConfig(api_key='pgu_fixture')
                worker.paths = [source]
                worker.wait_if_paused = mock.Mock(return_value=True)
                worker.update_item = mock.Mock()
                worker.emit = mock.Mock()
                worker.remote_inventory = mock.Mock()
                worker.remote_inventory.has_hash.return_value = False
                if scenario == 'inventory':
                    worker.remote_inventory.refresh.side_effect = http_transport.GalleryKeyRedirectError('unsafe details')
                upload_error = http_transport.GalleryKeyRedirectError('unsafe details')
                with mock.patch.object(http_transport, 'multipart_upload', side_effect=upload_error) as upload:
                    worker.upload_one('http://localhost:8888/Galerie', source, 1, [], None, False)
                self.assertEqual(0 if scenario == 'inventory' else 1, upload.call_count)
                self.assertTrue(worker.stop_event.is_set())
                self.assertTrue(worker._redirect_refused.is_set())
                self.assertEqual(b'fixture photo', source.read_bytes())
                final = worker.update_item.call_args
                self.assertEqual('failed_permanent', final.args[1])
                self.assertEqual(MAIN.LEGACY_UPLOAD_UNCERTAIN_REASON, final.args[2])
                with mock.patch.object(http_transport.request, 'build_opener') as opener:
                    with self.assertRaises(http_transport.GalleryKeyRedirectError):
                        http_transport._gallery_key_open(
                            http_transport.request.Request('http://localhost:8888/Galerie'),
                            1.0, worker._redirect_checkpoint,
                        )
                    opener.return_value.open.assert_not_called()

    def test_manual_422_after_dispatch_stays_uncertain(self) -> None:
        """Never treat a post-dispatch HTTP 422 as proof of no effect.

        Returns:
            None: The persisted uncertainty blocks retry and retains the source.
        """
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'photo.jpg'
            source.write_bytes(b'fixture photo')
            worker = object.__new__(manual_upload_owner.ManualUploadThread)
            worker._redirect_refused = threading.Event()
            worker.stop_event = threading.Event()
            worker.progress_lock = threading.Lock()
            worker.failed = worker.completed_uploads = 0
            worker.linked_target = None
            worker.linked_state = None
            worker.config = MAIN.WatcherConfig(api_key='pgu_fixture')
            worker.paths = [source]
            worker.wait_if_paused = mock.Mock(return_value=True)
            worker.update_item = mock.Mock()
            worker.emit = mock.Mock()
            worker.remote_inventory = mock.Mock()
            worker.remote_inventory.refresh.return_value = False
            with mock.patch.object(http_transport, 'multipart_upload',
                                   side_effect=RuntimeError('HTTP 422: fixture')) as upload:
                worker.upload_one('https://example.test', source, 1, [], None, False)
            upload.assert_called_once()
            self.assertEqual(MAIN.LEGACY_UPLOAD_UNCERTAIN_REASON,
                             worker.update_item.call_args.args[2])
            self.assertTrue(worker.stop_event.is_set())
            self.assertTrue(source.is_file())

    def test_manual_head_refusal_stops_before_upload(self) -> None:
        """Retain a manual batch when its first inventory redirect is unsafe.

        Returns:
            None: No upload mode is started and pending work is finalized safely.
        """
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'photo.jpg'
            source.write_bytes(b'fixture photo')
            config = MAIN.WatcherConfig(
                api_key='pgu_fixture', gallery_url='http://localhost:8888/Galerie',
            )
            worker = manual_upload_owner.ManualUploadThread(
                config, [source], False, config.manual_thumbnail_workers,
                config.manual_upload_workers, queue.Queue(),
            )
            worker.emit = mock.Mock()
            worker._run_fifo_import = mock.Mock(
                side_effect=http_transport.GalleryKeyRedirectError('unsafe details'),
            )
            worker.run_with_server_thumbnails = mock.Mock()
            worker.mark_remaining_cancelled = mock.Mock()
            worker.finalize_job = mock.Mock()
            manual_upload_owner.ManualUploadThread._run_owned(worker)
            self.assertTrue(worker.stop_event.is_set())
            self.assertTrue(worker._redirect_refused.is_set())
            worker.run_with_server_thumbnails.assert_not_called()
            worker.mark_remaining_cancelled.assert_called_once()
            worker.finalize_job.assert_called_once()
            self.assertEqual(b'fixture photo', source.read_bytes())
            self.assertTrue(any(call.args[0] == 'error' and 'unsafe details' not in call.args[1]
                                for call in worker.emit.call_args_list))

    def test_gallery_key_redirects_are_bounded_for_all_legacy_transports(self) -> None:
        """Keep key-bearing JSON, binary and multipart redirects on safe origins.

        Returns:
            None: Synthetic redirects and route fallback never contact a server.
        """
        scenarios = {
            'same': ('http://localhost:8888', 'http://localhost:8888/next', True),
            'upgrade': ('http://localhost:8888', 'https://localhost:8888/next', True),
            'standard_upgrade': ('http://localhost', 'https://localhost/next', True),
            'foreign': ('http://localhost:8888', 'http://other.example:8888/next', False),
            'port': ('http://localhost:8888', 'http://localhost:8889/next', False),
            'downgrade': ('https://localhost:8888', 'http://localhost:8888/next', False),
            'userinfo': ('http://localhost:8888', 'http://user@localhost:8888/next', False),
            'ftp': ('http://localhost:8888', 'ftp://localhost:8888/next', False),
            'chain': ('http://localhost:8888', 'https://localhost:8888/next', False),
            'fallback': ('http://localhost:8888', 'http://other.example:8888/next', False),
        }
        for transport in ('json', 'binary', 'multipart'):
            for scenario, (origin, destination, allowed) in scenarios.items():
                with self.subTest(transport=transport, scenario=scenario), \
                        tempfile.TemporaryDirectory() as directory:
                    source = Path(directory) / 'photo.jpg'
                    source.write_bytes(b'fixture photo')
                    target = Path(directory) / 'download.bin'
                    sent: list[http_transport.request.Request] = []
                    handlers: list[http_transport._GalleryKeyRedirectHandler] = []
                    opener = mock.MagicMock()

                    def make_opener(handler: http_transport._GalleryKeyRedirectHandler) -> mock.MagicMock:
                        """Capture the real credential policy for one fake opener.

                        Args:
                            handler (http_transport._GalleryKeyRedirectHandler): Policy
                                used for subsequent synthetic redirects.

                        Returns:
                            mock.MagicMock: Transport without network access.
                        """
                        handlers.append(handler)
                        return opener

                    def open_request(http_request: http_transport.request.Request, timeout: float) -> mock.MagicMock:
                        """Simulate route fallback and follow only approved hops.

                        Args:
                            http_request (http_transport.request.Request): API request.
                            timeout (float): Unused requested socket timeout.

                        Returns:
                            mock.MagicMock: Successful synthetic API response.

                        Raises:
                            error.HTTPError: Synthetic routing-only 404.
                            http_transport.GalleryKeyRedirectError: Unsafe redirect.
                        """
                        sent.append(http_request)
                        if scenario == 'fallback' and len(sent) == 1:
                            raise error.HTTPError(
                                http_request.full_url, 404, 'Not Found', {},
                                io.BytesIO(b'non-JSON route error'),
                            )
                        redirected = handlers[-1].redirect_request(
                            http_request, io.BytesIO(), 302, 'Found',
                            email.message.Message(), destination,
                        )
                        self.assertIsNotNone(redirected)
                        sent.append(redirected)
                        if scenario == 'chain':
                            handlers[-1].redirect_request(
                                redirected, io.BytesIO(), 302, 'Found',
                                email.message.Message(),
                                'https://other.example:8888/next',
                            )
                        response = mock.MagicMock()
                        response.__enter__.return_value = response
                        response.headers.get.return_value = 'application/octet-stream'
                        response.read.side_effect = (
                            [b'binary fixture', b''] if transport == 'binary'
                            else [b'{"ok":true,"uploaded":1}', b'']
                        )
                        return response

                    opener.open.side_effect = open_request

                    def invoke() -> None:
                        """Call the selected real API transport with fixture data.

                        Returns:
                            None: Completes only if the fake exchange succeeds.
                        """
                        if transport == 'json':
                            MAIN.post_json(origin, 'pgu_fixture', {'action': 'inventory'})
                        elif transport == 'binary':
                            MAIN.post_binary_to_file(origin, 'pgu_fixture', {'action': 'download'}, target)
                        else:
                            MAIN.multipart_upload(origin, 'pgu_fixture', source, False)

                    with mock.patch.object(http_transport.request, 'build_opener', side_effect=make_opener):
                        if allowed:
                            invoke()
                        else:
                            with self.assertRaises(http_transport.GalleryKeyRedirectError):
                                invoke()
                    self.assertEqual(2 if scenario in ('fallback', 'chain') or allowed else 1, len(sent))
                    self.assertTrue(all(
                        item.get_header('X-gallery-api-key') == 'pgu_fixture'
                        for item in sent
                    ))
                    self.assertTrue(all(
                        parse.urlsplit(item.full_url).hostname == 'localhost'
                        for item in sent
                    ))
                    if transport == 'binary':
                        self.assertEqual(allowed, target.exists())

    """Endpoint normalization, stability, deduplication, and retry behavior."""

    def test_legacy_upload_survives_unavailable_identity_linking(self) -> None:
        """Keep a saved legacy key usable on a nonlocal HTTP server.

        Returns:
            None: Config reload and multipart upload preserve the same API key.
        """

        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            photo = folder / 'photo.jpg'
            photo.write_bytes(b'legacy-image-bytes')
            store = MAIN.ConfigStore(folder / 'config.json')
            store.save(MAIN.WatcherConfig(
                gallery_url='http://old-gallery.example/Galerie',
                api_key='pgu_fixture_legacy',
            ))
            saved = store.load()
            self.assertEqual('', linking_issuer(saved.gallery_url))
            self.assertEqual('pgu_fixture_legacy', saved.api_key)

            response = mock.MagicMock()
            response.__enter__.return_value = response
            response.read.side_effect = [b'{"ok":true,"uploaded":1}', b'']
            with mock.patch.object(
                http_transport, '_gallery_key_open', return_value=response,
            ) as open_url:
                result = MAIN.multipart_upload(
                    saved.gallery_url, saved.api_key, photo, False,
                )
            self.assertTrue(result['ok'])
            sent = open_url.call_args.args[0]
            self.assertEqual(
                'http://old-gallery.example/Galerie/index.php?page=upload_automation_upload',
                sent.full_url,
            )
            self.assertEqual('pgu_fixture_legacy', sent.get_header('X-gallery-api-key'))
            self.assertIn(b'legacy-image-bytes', sent.data)
            self.assertEqual('pgu_fixture_legacy', store.load().api_key)

    def test_url_normalization(self) -> None:
        """Normalize unsupported, host-only and alternate upload addresses.

        Returns:
            None: Confirms accepted routes map to the canonical legacy endpoint.
        """
        self.assertEqual("", MAIN.normalize_upload_url("ftp://example.test/gallery"))
        self.assertEqual("https://example.test/index.php?page=upload_automation_upload", MAIN.normalize_upload_url("example.test"))
        self.assertEqual("https://example.test/index.php?page=upload_automation_upload", MAIN.normalize_upload_url("https://example.test/index.php"))
        self.assertEqual("https://example.test/index.php?page=upload_automation_upload", MAIN.normalize_upload_url("https://example.test/api/upload"))

    def test_config_store_migrates_clean_api_alias_to_canonical_query_endpoint(self) -> None:
        """Persist a clean upload alias as the canonical query endpoint.

        Returns:
            None: Confirms in-memory configuration and saved JSON use the same URL.
        """
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "config.json"
            config = MAIN.WatcherConfig(gallery_url="https://example.test/api/upload", api_key="pgu_secret")
            path.write_text(json.dumps(config.to_dict()), encoding="utf-8")
            loaded = MAIN.ConfigStore(path).load()
            self.assertEqual("https://example.test/index.php?page=upload_automation_upload", loaded.gallery_url)
            persisted = json.loads(path.read_text(encoding="utf-8"))
            self.assertEqual("https://example.test/index.php?page=upload_automation_upload", persisted["gallery_url"])

    def test_endpoint_candidates_canonicalize_clean_route_and_add_safe_alternate(self) -> None:
        """Order canonical legacy and clean API endpoint candidates safely.

        Returns:
            None: Checks canonical URLs and their same-origin alternate routes.
        """
        self.assertEqual(
            [
                "https://example.test/index.php?page=upload_automation_upload",
                "https://example.test/api/upload",
            ],
            MAIN.upload_endpoint_candidates("https://example.test/index.php?page=upload_automation_upload"),
        )
        self.assertEqual(
            [
                "https://example.test/gallery/index.php?page=upload_automation_upload",
                "https://example.test/gallery/api/upload",
            ],
            MAIN.upload_endpoint_candidates("https://example.test/gallery/api/upload"),
        )

    def test_extension_filtering_and_recursion_default(self) -> None:
        """Filter unsupported files and honor recursive folder discovery.

        Returns:
            None: Confirms flat and recursive scans report the expected images.
        """
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "a.jpg").write_bytes(b"a")
            (root / "b.txt").write_text("x", encoding="utf-8")
            child = root / "child"
            child.mkdir()
            (child / "c.png").write_bytes(b"c")
            flat = discover_folder(root, {".jpg", ".png"}, recursive=False)
            recursive = discover_folder(root, {".jpg", ".png"}, recursive=True)
            self.assertEqual(1, len(flat.items))
            self.assertEqual(2, len(recursive.items))
            self.assertEqual(1, flat.unsupported.get(".txt", 0))

    def test_file_stability_waits_for_unchanged_interval(self) -> None:
        """Wait until observed file bytes stay unchanged for the interval.

        Returns:
            None: Initial and changed bytes remain unstable until unchanged.
        """
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "copy.jpg"
            path.write_bytes(b"first")
            tracker = watch_common.FileStabilityTracker(0.5)
            self.assertFalse(tracker.stable(path))
            tracker._seen[path] = (path.stat().st_size, path.stat().st_mtime, time.time() - 1.0)
            self.assertTrue(tracker.stable(path))
            path.write_bytes(b"changed content")
            self.assertFalse(tracker.stable(path))

    def test_multipart_upload_falls_back_from_routing_404(self) -> None:
        """Retry multipart only for an external non-JSON routing 404.

        Returns:
            None: The alternate endpoint receives the original upload.
        """
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "photo.jpg"
            path.write_bytes(b"jpeg-like")
            calls = []

            class FakeResponse(io.BytesIO):
                """Stream one successful legacy multipart acknowledgement."""

                def __init__(self) -> None:
                    """Supply the synthetic reply with normal bounded reads.

                    Returns:
                        None: Provides a complete upload response ending at EOF.
                    """
                    super().__init__(b'{"ok":true,"uploaded":1,"stored":["photo.jpg"]}')

            original = http_transport._gallery_key_open

            def fake_urlopen(
                http_request: http_transport.request.Request,
                timeout: float,
            ) -> FakeResponse:
                """Simulate route rejection followed by a valid upload response.

                Args:
                    http_request (urllib.request.Request): Request whose target
                        URL is recorded and inspected for the fallback branch.
                    timeout (float): Transport timeout supplied to the opener.

                Returns:
                    FakeResponse: Successful upload response after fallback.

                Raises:
                    urllib.error.HTTPError: First legacy route is rejected so
                        the transport can exercise its documented fallback.
                """
                calls.append(http_request.full_url)
                if len(calls) == 1:
                    raise error.HTTPError(
                        http_request.full_url,
                        404,
                        "Not Found",
                        {},
                        io.BytesIO(b"<html><body>Not Found</body></html>"),
                    )
                return FakeResponse()

            http_transport._gallery_key_open = fake_urlopen
            try:
                result = MAIN.multipart_upload(
                    "https://example.test/index.php?page=upload_automation_upload",
                    "pgu_secret",
                    path,
                    False,
                )
            finally:
                http_transport._gallery_key_open = original

            self.assertTrue(result["ok"])
            self.assertEqual(
                [
                    "https://example.test/index.php?page=upload_automation_upload",
                    "https://example.test/api/upload",
                ],
                calls,
            )

    def test_multipart_rejects_changed_bytes_before_network(self) -> None:
        """Compare the bytes in the multipart body with the selected source.

        Returns:
            None: A changed source causes no HTTP request.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'photo.jpg'
            path.write_bytes(b'changed')
            digest = hashlib.sha256(b'original').hexdigest()
            with mock.patch.object(http_transport, '_gallery_key_open') as send:
                with self.assertRaises(ValueError):
                    MAIN.multipart_upload(
                        'https://example.test/gallery', 'test-key', path, False,
                        expected_sha256=digest, expected_size=len(b'original'),
                    )
            send.assert_not_called()

    def test_bound_multipart_never_replays_routing_404(self) -> None:
        """Do not send another image POST after an uncertain routing error.

        Returns:
            None: The selected alternate route is attempted exactly once.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'photo.jpg'
            path.write_bytes(b'image')
            digest = hashlib.sha256(b'image').hexdigest()
            endpoint = 'https://example.test/api/upload'
            failure = error.HTTPError(endpoint, 404, 'Not Found', {},
                                           io.BytesIO(b'<html>not found</html>'))
            with mock.patch.object(http_transport, '_gallery_key_open', side_effect=failure) as send:
                with self.assertRaises(RuntimeError):
                    MAIN.multipart_upload(
                        'https://example.test', 'test-key', path, False,
                        expected_sha256=digest, expected_size=5,
                        single_dispatch=True, selected_endpoint=endpoint,
                    )
            self.assertEqual(1, send.call_count)
            self.assertEqual(endpoint, send.call_args.args[0].full_url)
            self.assertFalse(send.call_args.kwargs['allow_redirects'])

    def test_bound_multipart_rejects_incomplete_ack(self) -> None:
        """Reject a successful-looking legacy reply without one upload.

        Returns:
            None: Neither a missing nor a zero upload count is accepted.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'photo.jpg'
            path.write_bytes(b'image')
            digest = hashlib.sha256(b'image').hexdigest()
            for payload in (b'{"ok":true}', b'{"ok":true,"uploaded":0}'):
                response = mock.MagicMock()
                response.__enter__.return_value = io.BytesIO(payload)
                with mock.patch.object(http_transport, '_gallery_key_open', return_value=response):
                    with self.assertRaises(RuntimeError):
                        MAIN.multipart_upload(
                            'https://example.test', 'test-key', path, False,
                            expected_sha256=digest, expected_size=5,
                            single_dispatch=True,
                        )

    def test_legacy_json_urlerror_preserves_dispatch_ambiguity(self) -> None:
        """Classify only known DNS/refusal failures as pre-dispatch.

        Returns:
            None: Admitted callbacks run once; only proven local failures may
                be retried by an owner as requests that never started.
        """
        cases = (
            (socket.gaierror('name resolution failed'), False),
            (ConnectionRefusedError('connection refused'), False),
            (ConnectionResetError('connection reset'), True),
        )
        for reason, expected_started in cases:
            with self.subTest(reason=type(reason).__name__):
                admission = mock.Mock()
                with mock.patch.object(
                    http_transport.request, 'build_opener',
                ) as build_opener:
                    build_opener.return_value.open.side_effect = error.URLError(reason)
                    with self.assertRaises(
                        http_transport.LegacyUploadResponseError,
                    ) as caught:
                        http_transport.post_json_resolved(
                            'https://gallery.example', 'fixture-key',
                            {'action': 'ai_next_job'},
                            before_request=admission,
                        )
                admission.assert_called_once_with()
                self.assertEqual(expected_started, caught.exception.request_started)
                self.assertIsNone(caught.exception.operation_finished)

    def test_only_exact_http_400_probe_proves_legacy_ai_support(self) -> None:
        """Recognize the deployed pre-recovery AI action through real decoding.

        Returns:
            None: One bounded HTTP response can negotiate the legacy protocol only
                when both the exact capability probe and refusal envelope match.
        """
        refusal = b'{"ok":false,"error":"Unknown AI analysis action."}'
        probe = {'action': 'ai_claim_status'}
        cases = (
            (400, refusal, probe, http_transport.LegacyAIClaimRecoveryUnsupported),
            (400, b'{"ok":false,"error":"Invalid request."}', probe,
             http_transport.LegacyUploadResponseError),
            (400, refusal, {'action': 'ai_claim_status', 'claim_attempt_id': 'other'},
             http_transport.LegacyUploadResponseError),
            (403, refusal, probe, http_transport.LegacyUploadResponseError),
        )
        for status, body, payload, expected in cases:
            with self.subTest(status=status, payload=payload, expected=expected):
                reply = error.HTTPError(
                    'https://gallery.example/index.php', status, 'Fixture response',
                    email.message.Message(), io.BytesIO(body),
                )
                with mock.patch.object(
                    http_transport, '_gallery_key_open', side_effect=reply,
                ) as send, self.assertRaises(expected) as caught:
                    http_transport.post_json_resolved(
                        'https://gallery.example', 'fixture-key', payload,
                    )
                send.assert_called_once()
                self.assertIs(type(caught.exception), expected)
                self.assertEqual(status, caught.exception.status)

    def test_legacy_response_limit_stops_without_route_replay(self) -> None:
        """Treat an oversized 404 body as ambiguous and do not retry its route.

        Returns:
            None: One multipart dispatch ends with a bounded transport error.
        """
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / 'photo.jpg'
            source.write_bytes(b'image')
            limit = 32  # Small fixture ceiling. The 404 is exactly one byte over.
            failure = error.HTTPError(
                'https://example.test/index.php', 404, 'Not Found',
                {}, io.BytesIO(b'x' * (limit + 1)),
            )
            with mock.patch.object(
                http_transport, 'LEGACY_METADATA_RESPONSE_MAX_BYTES', limit,
            ), mock.patch.object(
                http_transport, '_gallery_key_open', side_effect=failure,
            ) as send:
                with self.assertRaises(http_transport.LegacyUploadResponseError):
                    MAIN.multipart_upload(
                        'https://example.test', 'test-key', source, False,
                    )
            self.assertEqual(1, send.call_count)

    def test_legacy_binary_response_limit_removes_partial_asset(self) -> None:
        """Stop streamed asset overflow and discard its partial local file.

        Returns:
            None: One bounded download fails without retaining excess bytes.
        """
        class FakeResponse:
            """Stream a body larger than the configured asset ceiling."""

            def __init__(self) -> None:
                """Prepare the synthetic binary payload.

                Returns:
                    None: Initializes a readable body and content type.
                """
                self._body = io.BytesIO(b'asset exceeds limit')
                self.headers = {'Content-Type': 'image/jpeg'}

            def __enter__(self) -> "FakeResponse":
                """Return the response stream to the transport.

                Returns:
                    FakeResponse: This ready synthetic response.
                """
                return self

            def __exit__(
                self, exc_type: type[BaseException] | None,
                exc: BaseException | None, traceback: types.TracebackType | None,
            ) -> None:
                """Close the synthetic body after the request.

                Args:
                    exc_type (type[BaseException] | None): Exception class if raised.
                    exc (BaseException | None): Exception instance if raised.
                    traceback (types.TracebackType | None): Exception context if raised.
                Returns:
                    None: Releases the response without suppressing errors.
                """
                self._body.close()

            def read(self, size: int = -1) -> bytes:
                """Read the requested response bytes.

                Args:
                    size (int): Maximum bytes requested by the client.

                Returns:
                    bytes: The next response segment.
                """
                return self._body.read(size)

        with tempfile.TemporaryDirectory() as directory:
            target = Path(directory) / 'asset.jpg'
            response = FakeResponse()
            with mock.patch.object(
                http_transport, 'LEGACY_BINARY_RESPONSE_MAX_BYTES', 4,
            ), mock.patch.object(
                http_transport, '_gallery_key_open', return_value=response,
            ):
                with self.assertRaises(http_transport.LegacyUploadResponseError):
                    MAIN.post_binary_to_file(
                        'https://example.test', 'test-key',
                        {'action': 'ai_asset'}, target,
                    )
            self.assertFalse(target.exists())

    def test_ollama_metadata_read_is_bounded(self) -> None:
        """Use a bounded read for valid local vision output and excess bytes.

        Returns:
            None: Valid semantic metadata is retained and an oversized body
                is refused even when its prefix is valid JSON.
        """
        analyzer = ai_image_analysis.AIImageAnalyzer(MAIN.WatcherConfig())
        payload = json.dumps({"response": json.dumps({"labels": ["test"]})}).encode()
        response = mock.MagicMock()
        body = response.__enter__.return_value
        body.read.side_effect = [payload, payload + b' ']
        with tempfile.TemporaryDirectory() as folder:
            source = Path(folder) / 'fixture.jpg'
            source.write_bytes(b'local image')
            with mock.patch.object(
                ai_image_analysis, 'OLLAMA_RESPONSE_MAX_BYTES', len(payload),
            ), mock.patch.object(
                ai_image_analysis.request, 'urlopen', return_value=response,
            ):
                metadata, searchable = analyzer.analyze_with_ollama(source, {})
                self.assertEqual(['test'], metadata['labels'])
                self.assertIn('test', searchable)
                with self.assertRaisesRegex(RuntimeError, 'metadata size limit'):
                    analyzer.analyze_with_ollama(source, {})
        self.assertEqual([mock.call(len(payload) + 1)] * 2, body.read.call_args_list)

    def test_ambiguous_ai_success_completion_is_not_reported_again(self) -> None:
        """Do not send failed completion after dispatched success is uncertain.

        Returns:
            None: The claim is left to expire after one ambiguous completion.
        """
        heartbeat = mock.Mock()
        heartbeat.is_alive.return_value = False
        heartbeat.claim_rejected = threading.Event()
        heartbeat.claim_uncertain = threading.Event()
        analyzer = mock.Mock()
        analyzer.analyze.return_value = ({}, '')

        def download(
            _url: str, _key: str, _fields: dict[str, str], target: Path,
            timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
            before_request: Optional[Callable[[], None]] = None,
        ) -> tuple[str, int]:
            """Provide one local source image for the completion path.

            Args:
                _url (str): Unused endpoint.
                _key (str): Unused credential.
                _fields (dict[str, str]): AI asset request fields.
                target (Path): Temporary image path owned by the worker.
                timeout_seconds (float): Unused fixture timeout.
                before_request (Optional[Callable[[], None]]): Work checkpoint.

            Returns:
                tuple[str, int]: Synthetic image MIME type and size.
            """
            if before_request is not None:
                before_request()
            target.write_bytes(b'image')
            return 'image/jpeg', 5

        failures = (
            http_transport.LegacyUploadResponseError(200),
            RuntimeError('response could not verify the stored metadata'),
        )
        for reply_failure in failures:
            with mock.patch.object(ai_worker, 'ai_worker_id', return_value='fixture-worker'):
                # Each response models a separate worker lifecycle. The
                # preceding ambiguous result deliberately fenced its owner.
                worker = ai_worker.AIAnalysisWorkerThread(
                    MAIN.WatcherConfig(), queue.Queue(),
                )
            with self.subTest(reply_type=type(reply_failure).__name__), \
                    mock.patch.object(ai_worker, 'PeriodicAIHeartbeat', return_value=heartbeat), \
                    mock.patch.object(http_transport, 'post_binary_to_file', side_effect=download), \
                    mock.patch.object(http_transport, 'post_json', side_effect=reply_failure) as post_json, \
                    mock.patch.object(ai_worker, 'AIImageAnalyzer', return_value=analyzer), \
                    mock.patch.object(worker, 'report_failure') as report_failure:
                worker.process_job(
                    'https://gallery.example', 'fixture-key',
                    {'job_id': 7, 'claim_token': 'fixture-claim'}, 60,
                )
                post_json.assert_called_once()
                report_failure.assert_not_called()
                self.assertTrue(worker._claim_uncertain.is_set())

    def test_ambiguous_ai_job_claim_stops_polling(self) -> None:
        """Do not issue another claim after an unconfirmed claim response.

        Returns:
            None: One claim request leaves possible server ownership to expire.
        """
        config = MAIN.WatcherConfig(
            gallery_url='https://gallery.example', api_key='fixture-key',
            ai_worker_enabled=True,
        )
        with mock.patch.object(ai_worker, 'ai_worker_id', return_value='fixture-worker'):
            worker = ai_worker.AIAnalysisWorkerThread(config, queue.Queue())
        empty_journal = mock.Mock()
        empty_journal.load.return_value = None
        with mock.patch.object(ai_worker, 'enter_background_thread_mode'), \
                mock.patch.object(
                    ai_worker, 'AIClaimJournal', return_value=empty_journal,
                ), \
                mock.patch.object(
                    http_transport, 'post_json',
                    side_effect=[
                        http_transport.LegacyAIClaimRecoveryUnsupported(400),
                        http_transport.LegacyUploadResponseError(200),
                    ],
                ) as post_json:
            worker._run_owned()
        self.assertEqual(2, post_json.call_count)
        self.assertEqual('ai_claim_status', post_json.call_args_list[0].args[2]['action'])

    def test_malformed_ai_claim_response_stops_polling(self) -> None:
        """Stop after successful dispatch returns no verifiable claim shape.

        Returns:
            None: Missing, malformed and incomplete job payloads are terminal.
        """
        config = MAIN.WatcherConfig(
            gallery_url='https://gallery.example', api_key='fixture-key',
            ai_worker_enabled=True,
        )
        responses = (
            {'ok': True},
            {'ok': True, 'job': False},
            {'ok': True, 'job': {'job_id': 7, 'claim_token': ''}},
            {'ok': True, 'job': {
                'job_id': 7, 'claim_token': 'fixture-claim', 'image': None,
            }},
        )
        for response in responses:
            with self.subTest(response=response), mock.patch.object(
                ai_worker, 'ai_worker_id', return_value='fixture-worker',
            ):
                worker = ai_worker.AIAnalysisWorkerThread(config, queue.Queue())
                empty_journal = mock.Mock()
                empty_journal.load.return_value = None
                with mock.patch.object(ai_worker, 'enter_background_thread_mode'), \
                        mock.patch.object(
                            ai_worker, 'AIClaimJournal',
                            return_value=empty_journal,
                        ), \
                        mock.patch.object(
                            http_transport, 'post_json', side_effect=[
                                http_transport.LegacyAIClaimRecoveryUnsupported(400),
                                response,
                            ],
                        ) as post_json, mock.patch.object(
                            worker.stop_event, 'wait',
                            side_effect=lambda _seconds: worker.stop_event.set(),
                        ):
                    worker._run_owned()
                self.assertEqual(2, post_json.call_count)
                self.assertTrue(worker._claim_uncertain.is_set())

    def test_empty_ai_claim_response_waits_before_polling_again(self) -> None:
        """Accept only the explicit null-job response as an empty queue.

        Returns:
            None: A valid empty response waits and does not mark claim uncertain.
        """
        config = MAIN.WatcherConfig(
            gallery_url='https://gallery.example', api_key='fixture-key',
            ai_worker_enabled=True,
        )
        with mock.patch.object(
            ai_worker, 'ai_worker_id', return_value='fixture-worker',
        ):
            worker = ai_worker.AIAnalysisWorkerThread(config, queue.Queue())
        empty_journal = mock.Mock()
        empty_journal.load.return_value = None
        with mock.patch.object(ai_worker, 'enter_background_thread_mode'), \
                mock.patch.object(
                    ai_worker, 'AIClaimJournal', return_value=empty_journal,
                ), \
                mock.patch.object(
                    http_transport, 'post_json',
                    side_effect=[
                        http_transport.LegacyAIClaimRecoveryUnsupported(400),
                        {'ok': True, 'job': None, 'poll_after_seconds': 1},
                    ],
                ) as post_json, mock.patch.object(
                    worker.stop_event, 'wait',
                    side_effect=lambda _seconds: worker.stop_event.set(),
                ) as wait:
            worker._run_owned()
        self.assertEqual(2, post_json.call_count)
        wait.assert_called_once()
        self.assertFalse(worker._claim_uncertain.is_set())

    def test_ai_claim_retries_only_verified_pre_dispatch_failure(self) -> None:
        """Keep retry after transport proves the claim request never started.

        Returns:
            None: A known local connection failure permits one later poll.
        """
        config = MAIN.WatcherConfig(
            gallery_url='https://gallery.example', api_key='fixture-key',
            ai_worker_enabled=True,
        )
        with mock.patch.object(
            ai_worker, 'ai_worker_id', return_value='fixture-worker',
        ):
            worker = ai_worker.AIAnalysisWorkerThread(config, queue.Queue())
        no_claim = http_transport.LegacyUploadResponseError(
            None, request_started=False,
        )
        empty_journal = mock.Mock()
        empty_journal.load.return_value = None
        with mock.patch.object(ai_worker, 'enter_background_thread_mode'), \
                mock.patch.object(
                    ai_worker, 'AIClaimJournal', return_value=empty_journal,
                ), \
                mock.patch.object(
                    http_transport, 'post_json',
                    side_effect=[
                        http_transport.LegacyAIClaimRecoveryUnsupported(400),
                        no_claim,
                        {'ok': True, 'job': None, 'poll_after_seconds': 1},
                    ],
                ) as post_json, mock.patch.object(
                    worker.stop_event, 'wait',
                    side_effect=lambda _seconds: (
                        worker.stop() if post_json.call_count == 3 else None
                    ),
                ) as wait:
            worker._run_owned()
        self.assertEqual(3, post_json.call_count)
        self.assertEqual(2, wait.call_count)
        self.assertFalse(worker._claim_uncertain.is_set())

    def test_upload_state_hash_dedup_and_retry_backoff(self) -> None:
        """Deduplicate successful uploads and enforce retry backoff by hash.

        Returns:
            None: Checks receipts and permits retry after source content changes.
        """
        with tempfile.TemporaryDirectory() as tmp:
            state_path = Path(tmp) / "state.json"
            source = Path(tmp) / "photo.jpg"
            source.write_bytes(b"photo")
            state = MAIN.UploadState(state_path)
            file_hash = MAIN.sha256_file(source)
            state.mark_uploaded(source, file_hash, source.stat().st_size, {"ok": True, "uploaded": 1})
            self.assertTrue(state.already_uploaded_path(source, file_hash))
            self.assertTrue(state.already_uploaded_hash(file_hash))
            other = Path(tmp) / "other.jpg"
            other.write_bytes(b"other")
            other_hash = MAIN.sha256_file(other)
            state.mark_failure(other, other_hash, "temporary")
            self.assertFalse(state.retry_allowed(other, other_hash))
            self.assertTrue(state.retry_allowed(other, "different-hash"))


class ZipSafetyTests(unittest.TestCase):
    """Archive staging rejects unsafe paths and bounded-resource violations."""

    def limits(self, **overrides: int | float) -> ArchiveLimits:
        """Build archive limits with the requested numeric field overrides.

        Args:
            **overrides (int | float): ArchiveLimits numeric fields, such as
                ``max_entries`` or ``max_compression_ratio``, to replace.
        Returns:
            ArchiveLimits: Fixture defaults combined with the supplied overrides.
        """
        values = dict(max_entries=50, max_uncompressed_bytes=1024 * 1024, max_file_bytes=256 * 1024, max_compression_ratio=100.0)
        values.update(overrides)
        return ArchiveLimits(**values)

    def test_zip_rejects_traversal_absolute_drive_and_symlink_entries(self) -> None:
        """Reject unsafe ZIP paths and symbolic links during staging.

        Returns:
            None: Confirms only the safe member is extracted and escapes stay absent.
        """
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            archive_path = root / "input.zip"
            symlink = zipfile.ZipInfo("link.jpg")
            symlink.create_system = 3
            symlink.external_attr = (0o120777 << 16)
            with zipfile.ZipFile(archive_path, "w") as archive:
                archive.writestr("good/photo.jpg", b"good")
                archive.writestr("../escape.jpg", b"bad")
                archive.writestr("/absolute.jpg", b"bad")
                archive.writestr("C:/drive.jpg", b"bad")
                archive.writestr(symlink, b"target")
            result = stage_zip_archive(archive_path, root / "staging", "job1", {".jpg"}, self.limits())
            self.assertEqual(1, len(result.items))
            self.assertGreaterEqual(len(result.unsafe_entries), 4)
            self.assertFalse((root / "escape.jpg").exists())

    def test_zip_skips_unsupported_without_extracting(self) -> None:
        """Skip unsupported archive members without writing them to staging.

        Returns:
            None: Confirms only the accepted image exists in the staging directory.
        """
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            archive_path = root / "input.zip"
            with zipfile.ZipFile(archive_path, "w") as archive:
                archive.writestr("photo.jpg", b"good")
                archive.writestr("notes.txt", b"secret notes")
            result = stage_zip_archive(archive_path, root / "staging", "job2", {".jpg"}, self.limits())
            self.assertEqual(1, len(result.items))
            self.assertEqual(1, result.unsupported.get(".txt", 0))
            staged = Path(result.staging_dir)
            self.assertEqual(["photo.jpg"], sorted(path.name for path in staged.iterdir()))

    def test_zip_entry_count_limit_extracts_nothing(self) -> None:
        """Refuse an over-limit archive while retaining its empty staging owner.

        Returns:
            None: No entry is extracted and the rejected staging path survives.
        """
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            archive_path = root / "many.zip"
            with zipfile.ZipFile(archive_path, "w") as archive:
                for index in range(3):
                    archive.writestr(f"{index}.jpg", b"x")
            result = stage_zip_archive(archive_path, root / "staging", "job3", {".jpg"}, self.limits(max_entries=2))
            self.assertEqual([], result.items)
            self.assertTrue(result.staging_dir)
            self.assertTrue(Path(result.staging_dir).is_dir())
            self.assertEqual([], list(Path(result.staging_dir).iterdir()))
            self.assertTrue(any("entr" in warning.lower() for warning in result.warnings))

    def test_zip_per_file_and_ratio_limits(self) -> None:
        """Apply per-file size and archive compression-ratio limits.

        Returns:
            None: Confirms either limit prevents the oversized image from staging.
        """
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            big = root / "big.zip"
            with zipfile.ZipFile(big, "w", compression=zipfile.ZIP_DEFLATED) as archive:
                archive.writestr("big.jpg", b"A" * 8192)
            size_limited = stage_zip_archive(big, root / "staging1", "job4", {".jpg"}, self.limits(max_file_bytes=1024))
            self.assertEqual([], size_limited.items)
            ratio_limited = stage_zip_archive(big, root / "staging2", "job5", {".jpg"}, self.limits(max_compression_ratio=2.0))
            self.assertEqual([], ratio_limited.items)
            self.assertTrue(ratio_limited.warnings or ratio_limited.unsafe_entries)

    def test_malformed_zip_and_cleanup_retains_unverified_staging(self) -> None:
        """Keep unverified staging regardless of age and visible active job IDs.

        Returns:
            None: Malformed archives are refused and no aged directory is erased.
        """
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bad = root / "bad.zip"
            bad.write_bytes(b"not a zip")
            result = stage_zip_archive(bad, root / "staging", "job6", {".jpg"}, self.limits())
            self.assertEqual([], result.items)
            self.assertTrue(result.warnings)
            old = root / "cleanup" / "job-old"
            active = root / "cleanup" / "job-active"
            old.mkdir(parents=True)
            active.mkdir(parents=True)
            timestamp = time.time() - 48 * 3600
            os.utime(old, (timestamp, timestamp))
            os.utime(active, (timestamp, timestamp))
            removed = cleanup_stale_staging(root / "cleanup", 24.0, ["active"])
            self.assertEqual([], removed)
            self.assertTrue(old.exists())
            self.assertTrue(active.exists())


class MediaJobLifecycleTests(unittest.TestCase):
    """Media capability and durable job state contracts."""

    class FakeImageModule:
        """Provide only the Pillow APIs needed by capability fixtures."""

        @staticmethod
        def registered_extensions() -> dict[str, str]:
            """Report the formats available to the fake image decoder.

            Returns:
                dict[str, str]: Supported suffix-to-format names for the fixture.
            """
            return {".jpg": "JPEG", ".heic": "HEIC"}

        @staticmethod
        def open(_path: Path) -> NoReturn:
            """Reject every local decode to model an unsupported image payload.

            Args:
                _path (Path): Candidate image path passed by the capability probe.
            Returns:
                NoReturn: Always raises the decoder failure used by the fixture.
            """
            raise ValueError("decoder failed")

    def test_heic_dng_capabilities_do_not_conflate_server_and_local_support(self) -> None:
        """Report server upload and local preview support independently.

        Returns:
            None: Confirms HEIC and DNG expose their distinct capability flags.
        """
        caps = detect_suffix_capabilities({".jpg", ".heic", ".dng"}, self.FakeImageModule)
        self.assertTrue(caps[".heic"].server_uploadable)
        self.assertTrue(caps[".heic"].local_thumbnailable)
        self.assertTrue(caps[".dng"].server_uploadable)
        self.assertFalse(caps[".dng"].local_previewable)

    def test_decoder_failure_is_isolated_and_still_server_uploadable(self) -> None:
        """Keep decoder failure local while allowing server upload of the file.

        Returns:
            None: Confirms HEIC remains server-uploadable without a local preview.
        """
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "broken.heic"
            source.write_bytes(b"broken")
            cap = probe_file(source, {".heic"}, self.FakeImageModule)
            self.assertTrue(cap.server_uploadable)
            self.assertFalse(cap.local_previewable)
            self.assertIn("failed", cap.detail.lower())

    def test_job_transitions_progress_and_recovery(self) -> None:
        """Track retryable and terminal item transitions in durable job state.

        Returns:
            None: Checks counts and recoverability as the item changes state.
        """
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "a.jpg"
            source.write_bytes(b"1234")
            item = ImportItem.create(source)
            item.transition("queued")
            job = ImportJob.create("files", "a.jpg", "gallery")
            job.items = [item]
            job.bytes_total = item.size
            self.assertTrue(job.recoverable())
            item.transition("uploading")
            self.assertIn(item.state, RECOVERABLE_ITEM_STATES)
            item.transition("failed_retryable", "network")
            self.assertEqual(1, job.counts()["failed"])
            self.assertTrue(job.recoverable())
            item.transition("confirmed")
            job.bytes_sent = item.size
            job.finished_at = time.time()
            self.assertEqual(1, job.counts()["uploaded"])
            self.assertFalse(job.recoverable())

    def test_manual_worker_pause_resume_cancel_are_explicit_events(self) -> None:
        """Keep pause, resume and cancel controls on explicit worker state.

        Returns:
            None: Each action sets or clears only its corresponding event.
        """
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "a.jpg"
            source.write_bytes(b"x")
            job = ImportJob.create("files", "a.jpg", "gallery")
            job.items = [ImportItem.create(source)]
            events = queue.Queue()
            config = MAIN.WatcherConfig(gallery_url="https://example.test", api_key="key")
            worker = manual_upload_owner.ManualUploadThread(config, [source], False, 1, 1, events, job=job, job_store=None)
            worker.pause()
            self.assertTrue(worker.pause_event.is_set())
            worker.resume()
            self.assertFalse(worker.pause_event.is_set())
            worker.stop()
            self.assertTrue(worker.stop_event.is_set())

    def test_manual_fifo_keeps_source_with_watcher_deletion_enabled(self) -> None:
        """Keep a confirmed manual source despite the saved Watcher preference.

        Returns:
            None: The actual Import FIFO consumer confirms the job while
                retaining source bytes and leaving the shared config unchanged.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source = root / 'selected.jpg'
            original_bytes = b'manual import original bytes'
            source.write_bytes(original_bytes)
            store = JobStateStore(root / 'jobs.json')
            events = queue.Queue()
            config = MAIN.WatcherConfig(
                gallery_url='https://gallery.example.test/upload',
                api_key='fixture-key',
                watched_folder=str(root),
                delete_uploaded_files=True,
                stable_seconds=TEST_IMPORT_STABLE_SECONDS,
            )
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root):
                preflight = preflight_owner.ImportPreflightThread(
                    config, 'files', [source], None, None, False, False,
                    events, store,
                )
                preflight.run()
            preflight_events = list(events.queue)
            plan_event = next(
                event for event in preflight_events
                if event['kind'] == 'preflight_complete'
            )
            job = plan_event['payload']['plan'].job
            self.assertEqual(1, len(job.items))
            item = job.items[0]
            self.assertEqual(
                hashlib.sha256(original_bytes).hexdigest(), item.sha256,
            )
            self.assertEqual(len(original_bytes), item.size)
            worker = manual_upload_owner.ManualUploadThread(
                config, [source], False, 1, 1, events, job, store,
            )
            worker.remote_inventory = mock.Mock()
            worker.remote_inventory.refresh.return_value = True
            worker.remote_inventory.has_hash.return_value = False
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root), mock.patch.object(
                watcher_workers.WatcherThread, 'upload_watched_file',
                return_value={'ok': True, 'uploaded': 1, 'scanned': 0},
            ), mock.patch.object(
                watcher_workers.WatcherThread, 'sim_camera_metadata_fields', return_value={},
            ), mock.patch.object(watcher_workers, 'delete_verified_linked_source') as delete_source:
                manual_upload_owner.ManualUploadThread._run_owned(worker)

            self.assertEqual('confirmed', item.state)
            self.assertEqual(1, worker.uploaded)
            self.assertEqual(0, worker.failed)
            self.assertEqual(original_bytes, source.read_bytes())
            self.assertTrue(config.delete_uploaded_files)
            self.assertGreater(job.finished_at, 0.0)
            delete_source.assert_not_called()
            saved_job = store.get_job(job.id)
            self.assertIsNotNone(saved_job)
            assert saved_job is not None
            self.assertEqual('confirmed', saved_job.items[0].state)


class IsolationAndCallbackTests(unittest.TestCase):
    """No-live-gallery isolation checks for optional integrations and tray bridge."""

    def test_local_import_preflight_does_not_take_writer_pipeline_lease(self) -> None:
        """Keep local discovery independent from profile-wide upload ownership.

        Returns:
            None: Local source review completes without reserving the writer lane.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'photo.jpg'
            with Image.new('RGB', (12, 8), 'blue') as image:
                image.save(source)
            events = queue.Queue()
            config = MAIN.WatcherConfig()
            store = MAIN.JobStateStore(root / 'upload_state.json')
            with mock.patch.object(watcher_state, 'CONFIG_DIR', root), \
                    mock.patch.object(watcher_state, 'STATE_PATH', root / 'upload_state.json'), \
                    mock.patch.object(linked_upload.UploadPipelineLease, 'acquire') as acquire, \
                    mock.patch.object(linked_upload.UploadPipelineLease, 'release') as release:
                worker = preflight_owner.ImportPreflightThread(
                    config, 'files', [source], None, None, False, False,
                    events, store,
                )
                worker.run()

            emitted = []
            while not events.empty():
                emitted.append(events.get_nowait())
            self.assertIn('preflight_complete', [event['kind'] for event in emitted])
            acquire.assert_not_called()
            release.assert_not_called()

    def test_remote_confirmation_object_starts_empty(self) -> None:
        """Start remote inventory evidence without confirmed hashes.

        Returns:
            None: A new session does not claim any file is present remotely.
        """
        events = []
        session = http_transport.RemoteInventorySession(30.0, lambda level, message: events.append((level, message)))
        self.assertFalse(session.has_hash("a" * 64))


    def test_remote_confirmation_after_ambiguous_failure(self) -> None:
        """Legacy failure inventory checks current presence, not HTTP causality.

        Returns:
            None: Current presence is observed without claiming HTTP causality.
        """
        events = []
        digest = "b" * 64
        session = http_transport.RemoteInventorySession(30.0, lambda level, message: events.append((level, message)))
        original = http_transport.post_json_resolved
        http_transport.post_json_resolved = lambda url, *_args, **_kwargs: (
            {"ok": True, "action": "inventory", "checked": 1,
             "existing": [{"sha256": digest}]},
            MAIN.upload_endpoint_candidates(url)[0],
        )
        try:
            confirmed = session.confirm_after_failure("https://example.test/api/upload", "key", {"sha256": digest, "name": "a.jpg", "size": 1})
        finally:
            http_transport.post_json_resolved = original
        # This legacy inventory result establishes presence, not HTTP causality.
        self.assertTrue(confirmed)
        self.assertTrue(session.has_hash(digest))

    def test_logging_uses_bounded_rotation(self) -> None:
        """Check that diagnostics rotate within their owner limits.

        Returns:
            None: Inspects the actual rotating log handler configuration.
        """

        with tempfile.TemporaryDirectory() as tmp:
            root_logger = logging.getLogger()
            original_handlers = list(root_logger.handlers)
            original_dir = watcher_state.CONFIG_DIR
            original_log = launcher.LOG_PATH
            for handler in list(root_logger.handlers):
                root_logger.removeHandler(handler)
            watcher_state.CONFIG_DIR = Path(tmp)
            launcher.LOG_PATH = Path(tmp) / "watcher.log"
            try:
                launcher.setup_logging()
                handlers = [handler for handler in root_logger.handlers if isinstance(handler, RotatingFileHandler)]
                self.assertEqual(1, len(handlers))
                self.assertEqual(2 * 1024 * 1024, handlers[0].maxBytes)
                self.assertEqual(3, handlers[0].backupCount)
            finally:
                for handler in list(root_logger.handlers):
                    root_logger.removeHandler(handler)
                    handler.close()
                for handler in original_handlers:
                    root_logger.addHandler(handler)
                watcher_state.CONFIG_DIR = original_dir
                launcher.LOG_PATH = original_log

    def test_simconnect_missing_override_is_nonfatal(self) -> None:
        """Treat an unavailable explicit SimConnect DLL as a soft failure.

        Returns:
            None: Missing local DLL discovery reports diagnostics without raising.
        """
        missing_path = Path("Z:/definitely/missing/SimConnect.dll")
        client = watcher_workers.SimConnectCameraClient(str(missing_path))

        # Keep the test independent from the developer workstation. A Windows host may have a
        # valid SimConnect.dll in an SDK/common location, so an invalid override alone does not
        # guarantee that automatic fallback discovery will fail.
        with mock.patch.object(watcher_workers.os, "name", "nt"), mock.patch.object(
            client,
            "resolve_dll_path",
            return_value=(None, [missing_path]),
        ):
            location, message = client.current_camera_location()

        self.assertIsNone(location)
        self.assertIn("SimConnect.dll is unavailable", message)
        self.assertIn(str(missing_path), message)

    def test_ai_stop_is_independent_from_upload_worker_state(self) -> None:
        """Stop AI work through its own worker event.

        Returns:
            None: AI cancellation does not depend on upload worker state.
        """
        config = MAIN.WatcherConfig(gallery_url="https://example.test", api_key="key", ai_worker_enabled=True)
        events = queue.Queue()
        worker = ai_worker.AIAnalysisWorkerThread(config, events)
        worker.stop()
        self.assertTrue(worker.stop_event.is_set())

    def test_heartbeat_stop_waits_for_inflight_request_to_finish(self) -> None:
        """Signal a blocked heartbeat without pretending the request ended.

        Returns:
            None: No subsequent heartbeat is sent after the request returns.
        """
        entered = threading.Event()
        release = threading.Event()

        def request(_url: str, _key: str, _payload: dict[str, JsonValue],
                    timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS) -> dict[str, JsonValue]:
            """Hold one synthetic HTTP request until the fixture releases it.

            Args:
                _url (str): Unused fixture endpoint.
                _key (str): Unused synthetic credential.
                _payload (dict[str, JsonValue]): Unused heartbeat request fields.
                timeout_seconds (float): Unused request timeout.

            Returns:
                dict[str, JsonValue]: An empty synthetic response.
            """
            entered.set()
            if not release.wait(TEST_HEARTBEAT_WAIT_SECONDS):
                raise RuntimeError('Fixture heartbeat was not released.')
            return {}

        heartbeat = MAIN.PeriodicAIHeartbeat(
            'https://gallery.example', 'fixture-key', 7, 'fixture-claim', 60,
            lambda: (0, 'working'), lambda _level, _message: None,
        )
        # A zero fixture interval starts the controlled request without a sleep.
        heartbeat.interval = 0.0
        with mock.patch.object(http_transport, 'post_json', side_effect=request) as post:
            heartbeat.start()
            try:
                self.assertTrue(entered.wait(TEST_HEARTBEAT_WAIT_SECONDS))
                heartbeat.stop()
                self.assertTrue(heartbeat.stop_event.is_set())
                self.assertTrue(heartbeat.is_alive())
            finally:
                release.set()
                heartbeat.join(TEST_HEARTBEAT_WAIT_SECONDS)
            self.assertFalse(heartbeat.is_alive())
            post.assert_called_once()

    def test_ai_heartbeat_requires_matching_server_acceptance(self) -> None:
        """Retain authority only after a matching server heartbeat reply.

        Returns:
            None: Rejection and ambiguous replies stop the heartbeat without
                treating local lease time as proof of continuing authority.
        """
        cases = (
            ({'ok': True, 'job_id': 7}, True, False),
            ({'ok': True, 'job_id': 8}, False, True),
            (http_transport.LegacyUploadResponseError(409), False, False),
            (RuntimeError('synthetic timeout'), False, True),
        )
        for reply, accepted, uncertain in cases:
            with self.subTest(reply=type(reply).__name__):
                emitted: list[tuple[str, str]] = []
                heartbeat = ai_heartbeat.PeriodicAIHeartbeat(
                    'https://gallery.example', 'fixture-key', 7, 'claim', 60,
                    lambda: (1, 'working'),
                    lambda level, message: emitted.append((level, message)),
                )
                heartbeat.interval = 0.0

                # Admit one synthetic tick and retire the test worker before a
                # second call. The actual POST response classification runs.
                with (
                    mock.patch.object(heartbeat.stop_event, 'wait', side_effect=[False, True]),
                    mock.patch.object(
                        http_transport, 'post_json', return_value=reply,
                        side_effect=reply if isinstance(reply, Exception) else None,
                    ),
                ):
                    heartbeat.start()
                    heartbeat.join(TEST_HEARTBEAT_WAIT_SECONDS)
                self.assertFalse(heartbeat.is_alive())
                self.assertEqual(accepted, not (
                    heartbeat.claim_uncertain.is_set() or heartbeat.claim_rejected.is_set()
                ))
                self.assertEqual(uncertain, heartbeat.claim_uncertain.is_set())
                self.assertEqual(
                    isinstance(reply, http_transport.LegacyUploadResponseError)
                    and reply.status == 409,
                    heartbeat.claim_rejected.is_set(),
                )

    def test_ai_worker_discards_result_after_heartbeat_refusal(self) -> None:
        """Do not analyze or publish after the server rejects an AI claim.

        Returns:
            None: A definite claim refusal is retained as uncertainty locally.
        """
        worker = ai_worker.AIAnalysisWorkerThread(MAIN.WatcherConfig(), queue.Queue())
        heartbeat = ai_heartbeat.PeriodicAIHeartbeat(
            'https://gallery.example', 'fixture-key', 7, 'claim', 60,
            worker.current_progress, worker.emit,
            uncertain_event=worker._claim_uncertain,
        )
        heartbeat.interval = 0.0
        start_heartbeat = heartbeat.start

        def start_and_observe_rejection() -> None:
            """Let the production heartbeat receive its deterministic refusal.

            Returns:
                None: Starts the real thread and waits for its one bounded reply.
            Raises:
                TimeoutError: The heartbeat fixture did not finish in time.
            """
            start_heartbeat()
            heartbeat.join(TEST_HEARTBEAT_WAIT_SECONDS)
            if heartbeat.is_alive():
                raise TimeoutError('Heartbeat refusal was not observed.')

        payloads: list[dict[str, JsonValue]] = []

        def reject_heartbeat(
            _url: str,
            _key: str,
            payload: dict[str, JsonValue],
            timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
        ) -> dict[str, JsonValue]:
            """Return the server's authoritative expired-claim rejection.

            Args:
                _url (str): Synthetic Gallery endpoint.
                _key (str): Synthetic gallery API key.
                payload (dict[str, JsonValue]): Exact heartbeat request.
                timeout_seconds (float): Existing transport timeout.
            Returns:
                dict[str, JsonValue]: No successful reply; raises 409 metadata.
            Raises:
                http_transport.LegacyUploadResponseError: Server rejected token.
            """
            del _url, _key, timeout_seconds
            payloads.append(dict(payload))
            raise http_transport.LegacyUploadResponseError(409)

        with mock.patch.object(
            ai_worker, 'PeriodicAIHeartbeat', return_value=heartbeat,
        ), mock.patch.object(
            heartbeat, 'start', side_effect=start_and_observe_rejection,
        ), mock.patch.object(
            http_transport, 'post_json', side_effect=reject_heartbeat,
        ) as post, mock.patch.object(
            http_transport, 'post_binary_to_file',
        ) as download, mock.patch.object(
            ai_worker, 'AIImageAnalyzer',
        ) as analyzer, mock.patch.object(worker, 'report_failure') as failure:
            worker.process_job(
                'https://gallery.example', 'fixture-key',
                {'job_id': 7, 'claim_token': 'claim', 'image': {}}, 60,
            )
        self.assertEqual(['ai_heartbeat'], [row['action'] for row in payloads])
        post.assert_called_once()
        download.assert_not_called()
        analyzer.assert_not_called()
        failure.assert_not_called()
        self.assertTrue(worker._claim_uncertain.is_set())

    def test_ai_worker_retains_active_state_until_heartbeat_returns(self) -> None:
        """Keep the parent worker visible while its heartbeat request is blocked.

        Returns:
            None: Admission stays blocked until the real heartbeat thread ends.
        """
        entered = threading.Event()
        release = threading.Event()
        failed = threading.Event()
        retained_reported = threading.Event()
        job = {'job_id': 7, 'claim_token': 'fixture-claim', 'image': {}}
        config = MAIN.WatcherConfig(
            gallery_url='https://gallery.example', api_key='fixture-key',
            ai_worker_enabled=True,
        )
        gui_owner = mock.Mock(spec=MAIN.GuiModeOwner)
        gui_port = mock.Mock(spec=MAIN.ModeConfigPort)
        mode_work = mock.Mock()
        gui_owner.acquire.return_value = mode_work
        with mock.patch.object(ai_worker, 'ai_worker_id', return_value='fixture-worker'):
            worker = ai_worker.AIAnalysisWorkerThread(
                config, queue.Queue(), (gui_owner, gui_port),
            )
        heartbeat = MAIN.PeriodicAIHeartbeat(
            'https://gallery.example', 'fixture-key', 7, 'fixture-claim', 60,
            worker.current_progress, worker.emit,
        )
        # Start the synthetic heartbeat immediately without a timing sleep.
        heartbeat.interval = 0.0

        def request(_url: str, _key: str, payload: dict[str, JsonValue],
                    timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
                    before_request: Optional[Callable[[], None]] = None) -> dict[str, JsonValue]:
            """Supply one synthetic claim and hold its heartbeat in flight.

            Args:
                _url (str): Unused endpoint from the worker.
                _key (str): Unused synthetic credential.
                payload (dict[str, JsonValue]): Request action and job fields.
                timeout_seconds (float): Unused request timeout.
                before_request (Optional[Callable[[], None]]): Work checkpoint.

            Returns:
                dict[str, JsonValue]: Synthetic claim or accepted heartbeat.
            """
            if before_request is not None:
                before_request()
            if payload['action'] == 'ai_claim_status':
                raise http_transport.LegacyAIClaimRecoveryUnsupported(400)
            if payload['action'] == 'ai_next_job':
                return {'job': job}
            if payload['action'] != 'ai_heartbeat':
                raise AssertionError('Unexpected AI fixture request.')
            entered.set()
            if not release.wait(TEST_HEARTBEAT_WAIT_SECONDS):
                raise RuntimeError('Fixture heartbeat was not released.')
            heartbeat.stop()
            return {'ok': True, 'job_id': 7}

        def fail_download(
            _url: str, _key: str, _fields: dict[str, str], _target: Path,
            timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
            *, before_request: Callable[[], None] | None = None,
        ) -> tuple[str, int]:
            """Fail the synthetic download only after its heartbeat starts.

            Args:
                _url (str): Unused fixture endpoint.
                _key (str): Unused synthetic credential.
                _fields (dict[str, str]): Unused synthetic form fields.
                _target (Path): Unused fixture output path.
                timeout_seconds (float): Unused request timeout.
                before_request (Callable[[], None] | None): The admitted job's
                    exact claim and shutdown guard before simulated dispatch.

            Returns:
                tuple[str, int]: This fixture always raises instead.
            Raises:
                RuntimeError: The fixture did not admit its heartbeat.
                OSError: The synthetic asset download failed.
            """
            if not entered.wait(TEST_HEARTBEAT_WAIT_SECONDS):
                raise RuntimeError('Fixture heartbeat did not start.')
            if before_request is not None:
                before_request()
            raise OSError('Synthetic download failure.')

        def report_failure(
            _url: str, _key: str, _job: int, _claim: str,
            _filename: str, _exception: Exception, *,
            journal: ai_worker.AIClaimJournal | None = None,
            attempt_id: str | None = None,
        ) -> None:
            """Stop polling after the synthetic job fails, without network I/O.

            Args:
                _url (str): Unused fixture endpoint.
                _key (str): Unused synthetic credential.
                _job (int): Unused synthetic job ID.
                _claim (str): Unused synthetic claim.
                _filename (str): Unused asset name.
                _exception (Exception): Unused synthetic failure.
                journal (AIClaimJournal | None): The legacy server has no journal.
                attempt_id (str | None): The legacy job has no recovery nonce.

            Returns:
                None: Signals the fixture and stops the parent loop.
            """
            self.assertIsNone(journal)
            self.assertIsNone(attempt_id)
            worker.stop()
            failed.set()

        def observe_emit(level: str, message: str) -> None:
            """Signal when bounded observation reports a retained heartbeat.

            Args:
                level (str): Worker event severity.
                message (str): Worker event caption.

            Returns:
                None: Forwards the event and signals the exact warning.
            """
            if message == (
                'AI heartbeat request is still active; worker and mode access '
                'remain held.'
            ):
                retained_reported.set()
                raise OSError('Synthetic event delivery failure.')
            original_emit(level, message)

        original_emit = worker.emit

        app = object.__new__(MAIN.WatcherApp)
        app.worker = app.manual_worker = app.preflight_worker = None
        app.ai_worker = worker
        app.connection_test_running = False
        app.semantic_ai_install_running = False
        app.api_key_revoke_running = False
        with mock.patch.object(ai_worker, 'PeriodicAIHeartbeat', return_value=heartbeat), \
                mock.patch.object(http_transport, 'post_json', side_effect=request), \
                mock.patch.object(http_transport, 'post_binary_to_file', side_effect=fail_download), \
                mock.patch.object(worker, 'report_failure', side_effect=report_failure), \
                mock.patch.object(worker, 'emit', side_effect=observe_emit), \
                mock.patch.object(ai_worker, 'enter_background_thread_mode'):
            worker.start()
            try:
                self.assertTrue(retained_reported.wait(TEST_HEARTBEAT_WAIT_SECONDS))
                self.assertTrue(worker.is_alive())
                self.assertTrue(heartbeat.is_alive())
                self.assertTrue(app.background_work_active())
                self.assertTrue(worker._heartbeat_request_retained.is_set())
                gui_owner.acquire.assert_called_once_with('legacy', gui_port)
                mode_work.close.assert_not_called()
                self.assertFalse(failed.is_set())
            finally:
                release.set()
                self.assertTrue(failed.wait(TEST_HEARTBEAT_WAIT_SECONDS))
                worker.join(TEST_HEARTBEAT_WAIT_SECONDS)
            self.assertFalse(worker.is_alive())
            self.assertFalse(heartbeat.is_alive())
            self.assertFalse(worker._heartbeat_request_retained.is_set())
            self.assertFalse(app.background_work_active())
            mode_work.close.assert_called_once_with()

    def test_heartbeat_refusal_stops_parent_before_completion_request(self) -> None:
        """Propagate a terminal heartbeat refusal to the parent AI request.

        Returns:
            None: An already-running download may finish but completion cannot.
        """
        worker = ai_worker.AIAnalysisWorkerThread(MAIN.WatcherConfig(), queue.Queue())
        heartbeat = MAIN.PeriodicAIHeartbeat(
            'https://gallery.example', 'fixture-key', 7, 'fixture-claim', 60,
            worker.current_progress, worker.emit,
            before_request=worker._request_checkpoint,
            terminal_event=worker._terminal_refused,
        )
        heartbeat.interval = 0.0
        actions: list[str] = []
        entered_download = threading.Event()

        def post(_url: str, _key: str, payload: dict[str, JsonValue],
                 timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
                 before_request: Optional[Callable[[], None]] = None) -> dict[str, JsonValue]:
            """Deny the heartbeat while enforcing the parent request checkpoint.

            Args:
                _url (str): Unused fixture endpoint.
                _key (str): Unused fixture key.
                payload (dict[str, JsonValue]): AI action and its request fields.
                timeout_seconds (float): Unused request timeout.
                before_request (Optional[Callable[[], None]]): Admission check.

            Returns:
                dict[str, JsonValue]: Empty synthetic response if admitted.

            Raises:
                http_transport.GalleryKeyRedirectError: Terminal synthetic heartbeat refusal.
            """
            if before_request is not None:
                before_request()
            action = str(payload['action'])
            actions.append(action)
            if action == 'ai_heartbeat':
                if not entered_download.wait(TEST_HEARTBEAT_WAIT_SECONDS):
                    raise RuntimeError('Fixture download did not start.')
                raise http_transport.GalleryKeyRedirectError('fixture refusal')
            return {}

        def download(_url: str, _key: str, _fields: dict[str, str], path: Path,
                     timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
                     before_request: Optional[Callable[[], None]] = None) -> tuple[str, int]:
            """Let one admitted synthetic download finish after the refusal.

            Args:
                _url (str): Unused fixture endpoint.
                _key (str): Unused fixture key.
                _fields (dict[str, str]): Unused AI asset request fields.
                path (Path): Owned fixture output path.
                timeout_seconds (float): Unused request timeout.
                before_request (Optional[Callable[[], None]]): Admission check.

            Returns:
                tuple[str, int]: Synthetic content type and byte length.
            """
            if before_request is not None:
                before_request()
            entered_download.set()
            self.assertTrue(worker._terminal_refused.wait(TEST_HEARTBEAT_WAIT_SECONDS))
            path.write_bytes(b'fixture')
            return 'image/jpeg', len(b'fixture')

        analyzer = mock.Mock()
        analyzer.analyze.return_value = ({}, '')
        with mock.patch.object(ai_worker, 'PeriodicAIHeartbeat', return_value=heartbeat), \
                mock.patch.object(http_transport, 'post_json', side_effect=post), \
                mock.patch.object(http_transport, 'post_binary_to_file', side_effect=download), \
                mock.patch.object(ai_worker, 'AIImageAnalyzer', return_value=analyzer), \
                mock.patch.object(worker, 'report_failure') as failure:
            with self.assertRaises(http_transport.GalleryKeyRedirectError):
                worker.process_job('https://gallery.example', 'fixture-key',
                                   {'job_id': 7, 'claim_token': 'fixture-claim'}, 60)
        self.assertEqual(['ai_heartbeat'], actions)
        self.assertTrue(worker._terminal_refused.is_set())
        self.assertFalse(heartbeat.is_alive())
        failure.assert_not_called()

    def test_ai_heartbeat_start_failure_cleans_its_temp_directory(self) -> None:
        """Do not join an unstarted heartbeat or retain the owned temporary data.

        Returns:
            None: Failure is reported and the fixture directory is removed.
        """
        with mock.patch.object(ai_worker, 'ai_worker_id', return_value='fixture-worker'):
            worker = ai_worker.AIAnalysisWorkerThread(MAIN.WatcherConfig(), queue.Queue())
        heartbeat = mock.Mock()
        heartbeat.is_alive.return_value = False
        heartbeat.claim_rejected = threading.Event()
        heartbeat.claim_uncertain = threading.Event()
        heartbeat.start.side_effect = RuntimeError('Synthetic start failure.')
        with tempfile.TemporaryDirectory() as directory:
            owned = Path(directory) / 'job'
            owned.mkdir()
            with mock.patch.object(ai_worker, 'PeriodicAIHeartbeat', return_value=heartbeat), \
                    mock.patch.object(ai_worker.tempfile, 'mkdtemp', return_value=str(owned)), \
                    mock.patch.object(worker, 'report_failure') as report:
                worker.process_job('https://gallery.example', 'fixture-key',
                                   {'job_id': 7, 'claim_token': 'fixture-claim'}, 60)
            heartbeat.stop.assert_called_once()
            heartbeat.join.assert_not_called()
            report.assert_called_once()
            self.assertFalse(owned.exists())

    def test_ai_asset_path_failure_cleans_before_heartbeat_starts(self) -> None:
        """Clean an owned temp directory when choosing the asset path fails.

        Returns:
            None: No heartbeat is started or joined and the directory is removed.
        """
        with mock.patch.object(ai_worker, 'ai_worker_id', return_value='fixture-worker'):
            worker = ai_worker.AIAnalysisWorkerThread(MAIN.WatcherConfig(), queue.Queue())
        heartbeat = mock.Mock()
        heartbeat.is_alive.return_value = False
        heartbeat.claim_rejected = threading.Event()
        heartbeat.claim_uncertain = threading.Event()
        with tempfile.TemporaryDirectory() as directory:
            owned = Path(directory) / 'job'
            owned.mkdir()
            with mock.patch.object(ai_worker, 'PeriodicAIHeartbeat', return_value=heartbeat), \
                    mock.patch.object(ai_worker.tempfile, 'mkdtemp', return_value=str(owned)), \
                    mock.patch.object(ai_worker, 'extension_for_content_type',
                                      side_effect=ValueError('Synthetic path failure.')), \
                    mock.patch.object(worker, 'report_failure') as report:
                worker.process_job('https://gallery.example', 'fixture-key',
                                   {'job_id': 7, 'claim_token': 'fixture-claim'}, 60)
            heartbeat.start.assert_not_called()
            heartbeat.stop.assert_called_once()
            heartbeat.join.assert_not_called()
            report.assert_called_once()
            self.assertFalse(owned.exists())

    def test_tray_callbacks_schedule_on_ui_thread(self) -> None:
        """Schedule the tray start action through the Tk event queue.

        Returns:
            None: Invoking the queued callback performs the start action.
        """
        called = []

        class FakeRoot:
            """Capture Tk's scheduled callback without creating a root window."""

            def after(self, _delay: int, callback: Callable[[], None]) -> None:
                """Retain one callback requested through Tk's event queue.

                Args:
                    _delay (int): Requested delay in milliseconds.
                    callback (Callable[[], None]): No-argument action to run later.
                Returns:
                    None: Stores the callback for the test to invoke explicitly.
                """
                called.append(callback)

        fake = object.__new__(MAIN.WatcherApp)
        fake.exiting = False
        fake.root = FakeRoot()
        fake.start = lambda: called.append("started")
        MAIN.WatcherApp.tray_start_watching(fake)
        self.assertEqual(1, len(called))
        called[0]()
        self.assertIn("started", called)

    def test_api_key_request_blockers_are_specific(self) -> None:
        """List each active worker and connection flow blocking key changes.

        Returns:
            None: Confirms the blocker list names only currently active operations.
        """

        class AliveWorker:
            """Represent a worker that is still active during the key check."""

            def is_alive(self) -> bool:
                """Report that this fixture worker is still running.

                Returns:
                    bool: Always true for the blocker test fixture.
                """
                return True

        fake = object.__new__(MAIN.WatcherApp)
        fake.worker = AliveWorker()
        fake.manual_worker = None
        fake.preflight_worker = AliveWorker()
        fake.ai_worker = None
        fake.connection_test_running = True
        blockers = MAIN.WatcherApp.api_key_request_blockers(fake)
        self.assertEqual(
            [
                "watch-folder uploader is running",
                "import preflight is running",
                "connection test is running",
            ],
            blockers,
        )

    def test_revoke_upload_key_uses_current_key_and_revoke_action(self) -> None:
        """Send the saved key and revoke action to the canonical endpoint.

        Returns:
            None: The synthetic response confirms the request fields.
        """
        captured = {}

        class FakeResponse(io.BytesIO):
            """Stream the successful legacy API-key revocation result."""

            def __init__(self) -> None:
                """Supply one complete revocation response.

                Returns:
                    None: Provides a bounded readable stream ending at EOF.
                """
                super().__init__(b'{"ok":true,"action":"revoke","message":"API key revoked."}')

        original = http_transport._gallery_key_open

        def fake_urlopen(
            http_request: http_transport.request.Request,
            timeout: float,
        ) -> FakeResponse:
            """Capture one mocked API-key request and return its reply.

            Args:
                http_request (http_transport.request.Request): Request whose URL,
                    body and credential header are inspected by the test.
                timeout (float): Bounded transport timeout captured for assertion.
            Returns:
                FakeResponse: Synthetic successful API-key revocation response.
            """
            captured["url"] = http_request.full_url
            captured["body"] = json.loads(http_request.data.decode("utf-8"))
            captured["api_key"] = http_request.get_header("X-gallery-api-key")
            captured["timeout"] = timeout
            return FakeResponse()

        http_transport._gallery_key_open = fake_urlopen
        try:
            result = http_transport.revoke_upload_key("https://example.test/api/upload", "pgu_secret")
        finally:
            http_transport._gallery_key_open = original

        self.assertTrue(result["ok"])
        self.assertEqual("https://example.test/index.php?page=upload_automation_upload", captured["url"])
        self.assertEqual({"action": "revoke"}, captured["body"])
        self.assertEqual("pgu_secret", captured["api_key"])
        self.assertGreater(captured["timeout"], 0)

    def test_revoke_falls_back_from_non_json_index_404_to_clean_route(self) -> None:
        """Retry revocation on the alternate route after a non-JSON 404.

        Returns:
            None: Both attempted endpoints are checked in their expected order.
        """
        calls = []

        class FakeResponse(io.BytesIO):
            """Stream the successful revocation result on the alternate route."""

            def __init__(self) -> None:
                """Supply one complete revocation response after fallback.

                Returns:
                    None: Provides a bounded readable stream ending at EOF.
                """
                super().__init__(b'{"ok":true,"action":"revoke","message":"API key revoked."}')

        original = http_transport._gallery_key_open

        def fake_urlopen(
            http_request: http_transport.request.Request,
            timeout: float,
        ) -> FakeResponse:
            """Simulate route rejection followed by a valid revoke response.

            Args:
                http_request (urllib.request.Request): Request whose target
                    URL is recorded and inspected for the fallback branch.
                timeout (float): Transport timeout supplied to the opener.

            Returns:
                FakeResponse: Successful API-key revocation response.

            Raises:
                urllib.error.HTTPError: First legacy route is rejected so the
                    transport can exercise its documented fallback.
            """
            calls.append(http_request.full_url)
            if len(calls) == 1:
                raise error.HTTPError(
                    http_request.full_url,
                    404,
                    "Not Found",
                    {},
                    io.BytesIO(b"<!DOCTYPE HTML><html><body>Not Found</body></html>"),
                )
            return FakeResponse()

        http_transport._gallery_key_open = fake_urlopen
        try:
            result = http_transport.revoke_upload_key(
                "https://example.test/index.php?page=upload_automation_upload",
                "pgu_secret",
            )
        finally:
            http_transport._gallery_key_open = original

        self.assertTrue(result["ok"])
        self.assertEqual(
            [
                "https://example.test/index.php?page=upload_automation_upload",
                "https://example.test/api/upload",
            ],
            calls,
        )

    def test_upload_worker_count_is_single_request_for_shared_hosting(self) -> None:
        """Keep this install profile at one upload worker.

        Returns:
            None: Both configuration and resolver retain the single-worker cap.
        """
        self.assertEqual(1, MAIN.DEFAULT_UPLOAD_WORKERS)
        self.assertEqual(1, watcher_state.MAX_UPLOAD_WORKERS)
        self.assertEqual(1, MAIN.resolve_upload_worker_count(0))
        self.assertEqual(1, MAIN.resolve_upload_worker_count(8))

    def test_inventory_reconciliation_only_runs_for_ambiguous_transfer_failures(self) -> None:
        """Reconcile remote inventory only after ambiguous transfer failures.

        Returns:
            None: Distinguishes uncertain transport outcomes from authorization failures.
        """
        self.assertTrue(MAIN.upload_failure_needs_inventory_reconciliation(RuntimeError("HTTP 502: Bad Gateway")))
        self.assertTrue(MAIN.upload_failure_needs_inventory_reconciliation(RuntimeError("The read operation timed out")))
        self.assertTrue(MAIN.upload_failure_needs_inventory_reconciliation(RuntimeError("Remote end closed connection without response")))
        self.assertFalse(MAIN.upload_failure_needs_inventory_reconciliation(RuntimeError("HTTP 401: <html>Unauthorized</html>")))
        self.assertFalse(MAIN.upload_failure_needs_inventory_reconciliation(RuntimeError("HTTP 403: Forbidden")))
        self.assertFalse(MAIN.upload_failure_needs_inventory_reconciliation(RuntimeError("Invalid or revoked API key.")))


    def test_remote_inventory_is_database_only_until_failure_reconciliation(self) -> None:
        """Use the actual resolved metadata transport for both legacy probes.

        Returns:
            None: Routine inventory stays shallow; uncertain recovery checks deeply.
        """
        payloads = []
        original_post_json_resolved = http_transport.post_json_resolved

        def fake_post_json_resolved(
            upload_url: str, api_key: str, payload: dict[str, object],
            timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
        ) -> tuple[dict[str, object], str]:
            """Return a valid action and same-origin endpoint for the inventory.

            Args:
                upload_url (str): Legacy Gallery API address being queried.
                api_key (str): Mocked legacy key, never used over a network.
                payload (dict[str, object]): Exact action and deep-check request.
                timeout_seconds (float): Captured bounded request timeout.

            Returns:
                tuple[dict[str, object], str]: Inventory payload and the accepted resolved endpoint.
            """
            payloads.append(payload)
            return (
                {"ok": True, "action": "inventory", "existing": [],
                 "checked": len(payload.get("files", []))},
                MAIN.upload_endpoint_candidates(upload_url)[0],
            )

        http_transport.post_json_resolved = fake_post_json_resolved
        try:
            session = http_transport.RemoteInventorySession(1, lambda _level, _message: None)
            candidate = {"client_id": "x", "filename": "x.jpg", "size": 123, "sha256": "a" * 64}
            self.assertTrue(session.refresh("https://example.test/api/upload", "pgu_secret", [candidate], force=True))
            session.confirm_after_failure("https://example.test/api/upload", "pgu_secret", candidate)
        finally:
            http_transport.post_json_resolved = original_post_json_resolved

        self.assertFalse(payloads[0]["deep_check"])
        self.assertTrue(payloads[1]["deep_check"])

    def test_revoke_retries_one_gateway_failure_and_accepts_revoked_confirmation(self) -> None:
        """Retry one gateway error and accept an already revoked key.

        Returns:
            None: A transient failure is retried and revoked confirmation passes.
        """
        calls = []
        original_post_json = http_transport.post_json
        original_sleep = http_transport.time.sleep

        def fake_post_json(
            upload_url: str,
            api_key: str,
            payload: dict[str, JsonValue],
            timeout_seconds: float = MAIN.DEFAULT_TIMEOUT_SECONDS,
        ) -> NoReturn:
            """Record one metadata request and raise its configured failure.

            Args:
                upload_url (str): Legacy upload address passed to the request.
                api_key (str): Synthetic key passed to the request.
                payload (dict[str, JsonValue]): Action and file data submitted.
                timeout_seconds (float): Bounded request timeout value.
            Returns:
                NoReturn: The gateway or revoked-key error always aborts the request.
            """
            calls.append((upload_url, api_key, payload))
            if len(calls) == 1:
                raise RuntimeError("HTTP 502: <html><body><h1>502 Bad Gateway</h1></body></html>")
            raise RuntimeError("Invalid or revoked API key.")

        http_transport.post_json = fake_post_json
        http_transport.time.sleep = lambda _seconds: None
        try:
            result = http_transport.revoke_upload_key("https://example.test/api/upload", "pgu_secret")
        finally:
            http_transport.post_json = original_post_json
            http_transport.time.sleep = original_sleep

        self.assertTrue(result["ok"])
        self.assertTrue(result["reconciled_after_gateway_error"])
        self.assertEqual(2, len(calls))
        self.assertEqual({"action": "revoke"}, calls[0][2])
        self.assertEqual({"action": "revoke"}, calls[1][2])


    def test_watcher_uses_local_thumbnails_to_avoid_server_batch_generation(self) -> None:
        """Send locally generated watcher thumbnails with the legacy upload.

        Returns:
            None: Verifies thumbnail mapping and server generation settings.
        """
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "photo.jpg"
            source.write_bytes(b"source")
            calls = []
            messages = []
            original_supported = runtime.local_thumbnail_supported
            original_generate = thumbnails.generate_local_thumbnails
            original_upload = http_transport.multipart_upload

            def fake_generate(
                path: Path,
                output_root: Path,
                client_upload_id: str,
            ) -> list[MAIN.LocalThumbnail]:
                """Write and return one fake 300-pixel upload thumbnail.

                Args:
                    path (Path): Original image associated with generation.
                    output_root (Path): Isolated root for upload derivatives.
                    client_upload_id (str): Upload identity used as output directory.
                Returns:
                    list[MAIN.LocalThumbnail]: The generated thumbnail record.
                """
                generated = output_root / client_upload_id / "photo_thumb300.jpg"
                generated.parent.mkdir(parents=True, exist_ok=True)
                generated.write_bytes(b"thumb")
                return [MAIN.LocalThumbnail(path=generated, size=300, format="jpg")]

            def fake_upload(
                upload_url: str, api_key: str, path: Path, create_thumbnails: bool,
                thumbnails: list[MAIN.LocalThumbnail] | None = None,
                client_upload_id: str | None = None,
                metadata_fields: dict[str, str] | None = None,
                before_dispatch: Callable[[], None] | None = None,
            ) -> dict[str, MAIN.JsonValue]:
                """Observe prepared multipart inputs without starting network work.

                Args:
                    upload_url (str): Synthetic destination endpoint.
                    api_key (str): Synthetic legacy credential.
                    path (Path): Fixture original image.
                    create_thumbnails (bool): Server derivative-generation policy.
                    thumbnails (list[MAIN.LocalThumbnail] | None): Local variants
                        with path, format and long-side size, or None.
                    client_upload_id (str | None): Request-local association ID.
                    metadata_fields (dict[str, str] | None): Camera metadata fields.
                    before_dispatch (Callable[[], None] | None): Owned dispatch
                        callback; not invoked by this preparation-only spy.

                Returns:
                    dict[str, MAIN.JsonValue]: Synthetic positive upload counts.
                """
                calls.append({
                    "upload_url": upload_url,
                    "api_key": api_key,
                    "path": path,
                    "create_thumbnails": create_thumbnails,
                    "thumbnail_count": len(thumbnails or []),
                    "client_upload_id": client_upload_id,
                    "metadata_fields": metadata_fields,
                })
                return {"ok": True, "uploaded": 1, "scanned": 1}

            runtime.local_thumbnail_supported = lambda: True
            thumbnails.generate_local_thumbnails = fake_generate
            http_transport.multipart_upload = fake_upload
            watcher = object.__new__(watcher_workers.WatcherThread)
            initialize_watcher_fixture(watcher, MAIN, self)
            watcher._once_work = None
            watcher.linked_target = None
            watcher._linked_lease = None
            watcher.config = MAIN.WatcherConfig(api_key="pgu_secret", create_thumbnails=True)
            watcher.emit = lambda level, message: messages.append((level, message))
            try:
                result = watcher.upload_watched_file("https://example.test/api/upload", source, {"sim_camera_lat": "49.0"})
            finally:
                runtime.local_thumbnail_supported = original_supported
                thumbnails.generate_local_thumbnails = original_generate
                http_transport.multipart_upload = original_upload

            self.assertTrue(result["ok"])
            self.assertEqual(1, len(calls))
            self.assertFalse(calls[0]["create_thumbnails"])
            self.assertEqual(1, calls[0]["thumbnail_count"])
            self.assertTrue(calls[0]["client_upload_id"])
            self.assertEqual({"sim_camera_lat": "49.0"}, calls[0]["metadata_fields"])
            self.assertTrue(any("server-side batch generation skipped" in message for _level, message in messages))

    def test_gallery_json_404_does_not_trigger_route_fallback(self) -> None:
        """Keep a gallery-generated JSON 404 authoritative without retrying.

        Returns:
            None: Only the original endpoint receives the inventory request.
        """
        calls = []
        original = http_transport._gallery_key_open

        def fake_urlopen(
            http_request: http_transport.request.Request,
            timeout: float,
        ) -> NoReturn:
            """Reject an authoritative Gallery JSON 404 without fallback.

            Args:
                http_request (urllib.request.Request): Request whose URL is
                    attached to the synthetic HTTP failure.
                timeout (float): Transport timeout supplied to the opener.

            Returns:
                NoReturn: Always raises the synthetic HTTP error.

            Raises:
                urllib.error.HTTPError: Gallery JSON response is authoritative.
            """
            calls.append(http_request.full_url)
            raise error.HTTPError(
                http_request.full_url,
                404,
                "Not Found",
                {"Content-Type": "application/json"},
                io.BytesIO(b'{"ok":false,"error":"The gallery assigned to this API key no longer exists."}'),
            )

        http_transport._gallery_key_open = fake_urlopen
        try:
            with self.assertRaises(http_transport.LegacyUploadResponseError):
                MAIN.post_json(
                    "https://example.test/index.php?page=upload_automation_upload",
                    "pgu_secret",
                    {"action": "inventory", "files": []},
                )
        finally:
            http_transport._gallery_key_open = original

        self.assertEqual(["https://example.test/index.php?page=upload_automation_upload"], calls)


class SimConnectActivityTests(unittest.TestCase):
    """Keep queue routing separate from visible and persisted activity text."""

    def test_simconnect_event_routes_before_visible_marker_removal(self) -> None:
        """Keep operation and severity while removing the visible marker.

        Returns:
            None: Both queued events reach the logger and activity history with
                their original operation and classified severity.
        """
        app = WatcherAppMock()
        app.exiting = False
        app.events = queue.Queue()
        app.events.put(("warning", "[simconnect] Aircraft data packet rejected."))
        app.events.put(("info", "Watching folder"))
        app.manual_worker = None
        app.current_job = None
        app.classify_log_level.side_effect = ["warning", "success"]
        initialize_event_pump_fixture(app)

        MAIN.WatcherApp.drain_events(app)

        app.classify_log_level.assert_any_call("warning", "[simconnect] Aircraft data packet rejected.")
        app.write_log.assert_any_call("WARNING: Aircraft data packet rejected.", "warning")
        app.record_activity.assert_any_call("warning", "[simconnect] Aircraft data packet rejected.", "simconnect", job_id="")
        app.write_log.assert_any_call("INFO: Watching folder", "success")
        app.record_activity.assert_any_call("success", "Watching folder", "watcher", job_id="")

    def test_simconnect_activity_persists_without_duplicate_marker(self) -> None:
        """Store clean activity and publish its safe text in the live footer.

        Returns:
            None: Confirms the event, footer, and durable store use the safe text.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.api_key_var = mock.Mock()
        app.api_key_var.get.return_value = "private-key"
        app.activity_events = []
        app.config = types.SimpleNamespace(activity_history_limit=50)
        app.latest_activity_var = mock.Mock()
        app.latest_activity_label = None
        app.activity_writer = types.SimpleNamespace(submit=mock.Mock(return_value=True))
        app.job_store = mock.Mock()
        app._schedule_activity_drawer_refresh = mock.Mock()

        MAIN.WatcherApp.record_activity(app, "warning", "[simconnect] Failure private-key", "simconnect")

        event = app.activity_events[0]
        self.assertEqual("simconnect", event.operation)
        self.assertEqual("warning", event.level)
        self.assertEqual("Failure [REDACTED]", event.message)
        app.latest_activity_var.set.assert_called_once_with("Simconnect · Failure [REDACTED]")
        app.activity_writer.submit.assert_called_once_with(event)
        app.job_store.append_event.assert_not_called()


class NavigationTests(unittest.TestCase):
    """Keep screen navigation driven by stable task keys."""

    def test_select_tab_uses_the_registered_navigation_index(self) -> None:
        """Select a registered screen and ignore an unknown task key.

        Returns:
            None: Confirms selection is delegated to the registered notebook index.
        """
        app = mock.Mock()
        # Notebook indices are zero-based and start with the Photos workspace.
        app.tab_indices = {
            "photos": 0,
            "watch": 1,
            "import": 2,
            "activity": 3,
            "ai": 4,
            "settings": 5,
        }

        MAIN.WatcherApp.select_tab(app, "photos")
        MAIN.WatcherApp.select_tab(app, "activity")
        MAIN.WatcherApp.select_tab(app, "missing")

        self.assertEqual(
            [mock.call(0), mock.call(3)],
            app.notebook.select.call_args_list,
        )


class FlightDeliveryCoordinationTests(unittest.TestCase):
    """Preserve accepted import and connection state during finalization."""

    def test_abandon_action_respects_update_gate_and_needs_no_connection_test(self) -> None:
        """Make offline abandonment available for an untested saved key.

        Returns:
            None: A saved key opens abandonment directly; update ownership or
                a missing key prevents another lifecycle action.
        """
        app = WatcherAppMock()
        app.updates.blocked.return_value = False
        app.config.api_key = "revoked-key"
        app.linking_manager.linked_upload_mode_selected.return_value = False
        MAIN.WatcherApp.abandon_flight(app)
        app.flights.abandon.assert_called_once_with()
        app.test_connection.assert_not_called()
        app.flights.abandon.reset_mock()
        app.updates.blocked.return_value = True
        MAIN.WatcherApp.abandon_flight(app)
        app.updates.blocked.return_value = False
        app.config.api_key = ""
        MAIN.WatcherApp.abandon_flight(app)
        app.flights.abandon.assert_not_called()

    def test_forget_connection_persists_before_clearing_key_and_preserves_settings(self) -> None:
        """Keep the saved key on failure and remove only the confirmed credential.

        Returns:
            None: A mismatched connection and disk failure leave memory/UI
                untouched; success saves an empty key with other options intact.
        """
        app = WatcherAppMock()
        original = MAIN.WatcherConfig(
            gallery_url="https://deleted.test/", api_key="revoked-key",
            watched_folder="retained-folder", watch_recursive=True,
        )
        app.config = original
        app.flights.binding.return_value = "captured-binding"
        # Execute the real host save through the mocked mode owner; otherwise
        # a persistence error is not exercised by this uninitialized app.
        app.mode_owner.save.side_effect = lambda save, **_kwargs: save()
        app._save_owned_config.side_effect = (
            lambda config: MAIN.WatcherApp._save_owned_config(app, config)
        )
        with self.assertRaises(ValueError):
            MAIN.WatcherApp.forget_flight_connection(app, "another-binding")
        app.config_store.save.assert_not_called()
        app.config_store.save.side_effect = OSError("disk full")
        with self.assertRaises(OSError):
            MAIN.WatcherApp.forget_flight_connection(app, "captured-binding")
        self.assertIs(original, app.config)
        self.assertEqual("revoked-key", original.api_key)
        app.api_key_var.set.assert_not_called()
        app.config_store.save.side_effect = None
        MAIN.WatcherApp.forget_flight_connection(app, "captured-binding")
        self.assertEqual("", app.config.api_key)
        self.assertEqual("retained-folder", app.config.watched_folder)
        self.assertTrue(app.config.watch_recursive)
        self.assertEqual("https://deleted.test/", app.config.gallery_url)
        app.api_key_var.set.assert_called_once_with("")
        app.flights.revoked.assert_not_called()

    def test_fresh_owner_clears_legacy_key_only_after_explicit_local_action(self) -> None:
        """Retain the saved credential across owner loss until local cleanup.

        Returns:
            None: A fresh owner sees the old exact key after restart; explicit
                local cleanup persists its removal without a server-revoke claim.
        """
        with tempfile.TemporaryDirectory() as directory:
            profile = Path(directory)
            initial_store = MAIN.ConfigStore(profile / "config.json")
            saved = initial_store.load()
            saved.gallery_url = "https://restart-key.example.test/Galerie"
            saved.api_key = "retained-legacy-key"
            saved.watched_folder = "retained-folder"
            saved.watch_recursive = True
            initial_store.save(saved)

            vault = mock.MagicMock()
            vault.transaction.return_value.__enter__.return_value.read.return_value = None
            store = MAIN.ConfigStore(profile / "config.json")
            fresh_config = store.load()
            owner = MAIN.GuiModeOwner(store.mode_port(fresh_config), lambda: vault)
            owner.initialize()

            self.assertEqual("legacy_unmigrated", owner.view().state)
            self.assertEqual(
                "retained-legacy-key", fresh_config.api_key,
            )
            app = WatcherAppMock()
            app.config = fresh_config
            app.config_store = store
            app.mode_owner = owner
            app.api_key_var = mock.Mock()
            app.connection_status_var = mock.Mock()
            app.connection_detail_var = mock.Mock()
            app.gallery_label_var = mock.Mock()
            app.gallery_title_var = mock.Mock()
            app.refresh_connection_controls = mock.Mock()
            app.flights.binding.return_value = flight_jobs.connection_binding(
                MAIN.normalize_upload_url(fresh_config.gallery_url),
                fresh_config.api_key,
            )
            app._save_owned_config.side_effect = (
                lambda proposed, **options: MAIN.WatcherApp._save_owned_config(
                    app, proposed, **options,
                )
            )

            MAIN.WatcherApp.forget_flight_connection(
                app, app.flights.binding.return_value,
            )

            reopened = MAIN.ConfigStore(profile / "config.json").load()
            self.assertEqual("", reopened.api_key)
            self.assertEqual("retained-folder", reopened.watched_folder)
            self.assertTrue(reopened.watch_recursive)
            self.assertEqual(fresh_config.gallery_url, reopened.gallery_url)
            self.assertEqual("", app.config.api_key)
            app.flights.revoked.assert_not_called()

    def test_abandon_event_routes_only_the_captured_binding_to_local_cleanup(self) -> None:
        """Deliver worker abandonment to Tk without asserting server revocation.

        Returns:
            None: The structured event invokes the local acknowledgement and
                never enters the remote-revocation completion branch.
        """
        app = WatcherAppMock()
        app.exiting = False
        app.events = queue.Queue()
        app.events.put({"kind": "flight_abandoned",
                        "payload": {"binding": "captured-binding"}})
        initialize_event_pump_fixture(app)
        MAIN.WatcherApp.drain_events(app)
        app.flights.forgotten.assert_called_once_with("captured-binding")
        app.flights.revoked.assert_not_called()
        app.config_store.save.assert_not_called()

    def test_begin_flight_opens_connection_setup_for_legacy_upload_mode(self) -> None:
        """Keep legacy Begin discoverable without changing lifecycle routes.

        Returns:
            None: Missing or saved keys and a Photos-only link retain Begin;
                explicit linked targets reconnect and accepted work keeps its
                existing Finish, progress and recovery destinations.
        """
        app = WatcherAppMock()
        app.flight_action_state = MAIN.WatcherApp.flight_action_state.__get__(app)
        app.updates.blocked.return_value = False
        app.config.api_key = ""
        app.manual_worker = None
        app.flights.session_state.return_value = "idle"
        app.linking_manager.selected_upload_target.return_value = None
        app.linking_manager.linked_upload_mode_selected.return_value = False
        app.linking_manager.linked_address.get.return_value = ""
        self.assertEqual("begin", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.open_connection_dialog.assert_called_once_with()
        app.revoke_api_key.assert_not_called()

        app.open_connection_dialog.reset_mock()
        app.linking_manager.linked_address.get.return_value = (
            "https://photos-only.example/Galerie"
        )
        self.assertEqual("begin", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.open_connection_dialog.assert_called_once_with()

        app.open_connection_dialog.reset_mock()
        app.config.api_key = "saved-legacy-key"
        self.assertEqual("begin", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.open_connection_dialog.assert_called_once_with()

        app.linking_manager.selected_upload_target.return_value = mock.Mock()
        self.assertEqual("reconnect", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.reconnect_upload_gallery.assert_called_once_with()

        app.reconnect_upload_gallery.reset_mock()
        app.linking_manager.selected_upload_target.return_value = None
        app.linking_manager.linked_upload_mode_selected.return_value = True
        self.assertEqual("reconnect", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.reconnect_upload_gallery.assert_called_once_with()

        app.linking_manager.linked_upload_mode_selected.return_value = False
        app.manual_worker = mock.Mock()
        app.manual_worker.is_alive.return_value = True
        app.flights.session_state.return_value = "idle"
        self.assertEqual("idle", app.flight_action_state())
        app.manual_worker = None

        app.config.api_key = ""
        app.linking_manager.linked_upload_mode_selected.return_value = True
        app.linking_manager.selected_upload_target.return_value = mock.Mock()
        app.flights.session_state.return_value = "active"
        self.assertEqual("finish", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.flights.finish_report.assert_called_once_with(revoke=True)
        app.flights.session_state.return_value = "working"
        self.assertEqual("progress", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.flights.show_progress.assert_called_once_with()
        app.flights.session_state.return_value = "pending"
        self.assertEqual("recover", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        app.flights.show_recovery.assert_called_once_with()
        app.flights.session_state.return_value = "blocked"
        self.assertEqual("recover", app.flight_action_state())
        MAIN.WatcherApp.flight_action(app)
        self.assertEqual(2, app.flights.show_recovery.call_count)

    def test_legacy_begin_button_stays_visible_without_game_detection(self) -> None:
        """Keep Begin visible for legacy setup with either saved-key state.

        Returns:
            None: No running game, absent or saved API keys, and a linked Photos
                address all leave the primary Begin control visible.
        """
        for api_key in ("", "saved-legacy-key"):
            with self.subTest(api_key_saved=bool(api_key)):
                app = WatcherAppMock()
                gallery_url = "https://photos-only.example/Galerie"
                app.config = MAIN.WatcherConfig(
                    gallery_url=gallery_url, api_key=api_key,
                )
                app.flight_action_state = (
                    MAIN.WatcherApp.flight_action_state.__get__(app)
                )
                app.gallery_url_var.get.return_value = gallery_url
                app.api_key_var.get.return_value = api_key
                app.api_key_revoke_running = False
                app.api_key_request_blockers.return_value = []
                app.manual_worker = None
                app.flights.session_state.return_value = "idle"
                app.flights.ui_language.get.return_value = "en"
                app.simulator_presence = MAIN.GamePresence(
                    lambda: "", WINAPP_DIR,
                )
                app.linking_manager.selected_upload_target.return_value = None
                app.linking_manager.linked_upload_mode_selected.return_value = False
                app.linking_manager.linked_address.get.return_value = gallery_url

                self.assertEqual("begin", app.flight_action_state())
                MAIN.WatcherApp.refresh_connection_controls(app)

                app.finish_flight_button.grid.assert_called_once_with()
                app.finish_flight_button.grid_remove.assert_not_called()
                app.finish_flight_button.configure.assert_called_with(
                    text="Begin game…",
                )
                app.import_revoke_button.grid.assert_called_once_with()
                app.import_revoke_button.grid_remove.assert_not_called()
                app.import_revoke_button.configure.assert_called_with(
                    text="Begin game…",
                )

    def test_action_wording_tracks_simulator_and_saved_key_in_all_languages(self) -> None:
        """Keep Watcher and Import actions identical across presence changes.

        Returns:
            None: Both controls show localized game or flight Begin/Finish
                and Abandon wording while retaining their enabled state and
                saved key. SimBrief widgets change geometry only when flight
                detection changes.
        """

        expected = {
            "en": (
                "Begin game…", "Finish game…", "Begin flight…", "Finish flight…",
            ),
            "cs": (
                "Zahájit hru…", "Dokončit hru…", "Zahájit let…", "Dokončit let…",
            ),
            "de": (
                "Spiel beginnen…", "Spiel beenden…",
                "Flug beginnen…", "Flug abschließen…",
            ),
            "sv": (
                "Börja spel…", "Avsluta spel…",
                "Börja flygning…", "Slutför flygning…",
            ),
        }
        for language, labels in expected.items():
            app = WatcherAppMock()
            app.config = MAIN.WatcherConfig(gallery_url="https://gallery.test/")
            app.gallery_url_var.get.return_value = app.config.gallery_url
            app.api_key_revoke_running = False
            app.api_key_request_blockers.return_value = []
            app.flights.ui_language.get.return_value = language
            app.simulator_presence = MAIN.GamePresence(lambda: "", WINAPP_DIR)
            app.flights.text.side_effect = lambda key: app.simulator_presence.text(
                key, language
            )
            app.flight_action_state = MAIN.WatcherApp.flight_action_state.__get__(app)
            app.manual_worker = None
            app.linking_manager.selected_upload_target.return_value = None
            app.linking_manager.linked_upload_mode_selected.return_value = False
            app.linking_manager.linked_address.get.return_value = ""
            # For each presence context, check setup and live capture wording.
            states = ((False, ""), (False, "saved"), (True, ""), (True, "saved"))
            previous_availability = None
            for (available, key), label in zip(states, labels):
                with self.subTest(language=language, available=available, key=key):
                    app.simulator_presence.available = available
                    app.simulator_presence.context = (
                        GameContext("simconnect", "Flight Simulator", "flight")
                        if available else None
                    )
                    app.config.api_key = key
                    app.flights.session_state.return_value = "active" if key else "idle"
                    app.api_key_var.get.return_value = key
                    simbrief_widgets = (
                        app.simbrief_button, app.simbrief_settings_button,
                        app.simbrief_status_label,
                    )
                    for widget in simbrief_widgets:
                        widget.reset_mock()
                    MAIN.WatcherApp.refresh_connection_controls(app)
                    for button in (app.finish_flight_button, app.import_revoke_button):
                        button.configure.assert_called_with(text=label)
                        button.state.assert_called_with(["!disabled"])
                    for button in (app.abandon_flight_button, app.import_abandon_button):
                        if key:
                            button.configure.assert_called_with(
                                text=app.simulator_presence.text("abandon", language)
                            )
                            button.state.assert_called_with(["!disabled"])
                        else:
                            button.grid_remove.assert_called()
                    for widget in simbrief_widgets:
                        if available == previous_availability:
                            widget.grid.assert_not_called()
                            widget.grid_remove.assert_not_called()
                        elif available:
                            widget.grid.assert_called_once_with()
                            widget.grid_remove.assert_not_called()
                        else:
                            widget.grid_remove.assert_called_once_with()
                            widget.grid.assert_not_called()
                    self.assertEqual(key, app.config.api_key)
                    previous_availability = available

    def test_finish_flight_is_below_gallery_and_title_can_shrink(self) -> None:
        """Keep the finish action visible independently of gallery title length.

        Returns:
            None: Independent widget spies verify the action container below
                the title and recording state, Finish beside SimBrief within
                it, the expanding identity's source/title bindings, and the
                offline Abandon action. No Tk root is built.
        """
        app = mock.Mock()
        app.flights.text.return_value = "Finish flight…"
        app.flights.ui_language.get.return_value = "en"
        widgets = mock.Mock()
        # Distinct widgets preserve the real parent/child grid hierarchy.
        widgets.Frame.side_effect = lambda *_args, **_kwargs: mock.Mock()
        widgets.Button.side_effect = lambda *_args, **_kwargs: mock.Mock()
        widgets.Label.side_effect = lambda *_args, **_kwargs: mock.Mock()
        title_widget = mock.Mock()
        reset_icon = mock.Mock()
        with (
            mock.patch.object(runtime, "ttk", widgets),
            mock.patch.object(watcher_ui_watcher, "Button", widgets.Button),
            mock.patch.object(
                watcher_ui_watcher, "GalleryIdentityLabel", return_value=title_widget,
            ) as title_factory,
            mock.patch.object(watcher_ui_watcher, "GlassCard", side_effect=lambda *_args, **_kwargs: mock.Mock()),
            mock.patch.object(watcher_ui_watcher, "icon_button"),
            mock.patch.object(watcher_ui_watcher, "help_button"),
            mock.patch.object(watcher_ui_watcher, "create_smooth_icon", return_value=reset_icon),
        ):
            MAIN.WatcherApp.build_watch_tab(app, mock.Mock())
        buttons = {call.kwargs.get("command"): call
                   for call in widgets.Button.call_args_list}
        finish = buttons[app.flight_action]
        self.assertEqual("Finish flight…", finish.kwargs["text"])
        self.assertEqual(app.flight_action, finish.kwargs["command"])
        title = title_factory.call_args
        self.assertIs(app.watcher_gallery_label_var, title.args[1])
        self.assertIs(app.watcher_gallery_title_var, title.args[2])
        reset = buttons[app.request_watcher_reset]
        self.assertEqual("Watcher factory reset…", reset.kwargs["text"])
        self.assertIs(reset_icon, reset.kwargs["image"])
        app.watcher_reset_button.grid.assert_called_once_with(
            row=0, column=5, sticky="e", padx=(8, 0),
        )
        self.assertNotIn(app.choose_linked_gallery, buttons)
        title_widget.grid.assert_called_once_with(
            row=0, column=0, sticky="ew",
        )
        actions = finish.args[0]
        self.assertIsNot(actions, title.args[0])
        title.args[0].columnconfigure.assert_called_once_with(0, weight=1)
        title.args[0].grid.assert_called_once_with(row=0, column=0, sticky="ew")
        actions.grid.assert_called_once_with(
            row=1, column=0, columnspan=2, sticky="w", pady=(6, 0),
        )
        capture = next(
            call for call in widgets.Label.call_args_list
            if call.kwargs.get("style") == "Watcher.Active.TLabel"
        )
        self.assertEqual("● REC", capture.kwargs["text"])
        capture.args[0].grid.assert_called_once_with(
            row=0, column=1, sticky="e", padx=(16, 0),
        )
        app.watcher_capture_label.grid.assert_called_once_with(
            row=0, column=1, padx=(8, 0),
        )
        app.watcher_capture_label.grid_remove.assert_called_once_with()
        app.finish_flight_button.grid.assert_called_once_with(row=0, column=0, sticky="w")
        simbrief = buttons[app.flights.toggle_simbrief]
        self.assertIs(actions, simbrief.args[0])
        self.assertEqual(app.flights.toggle_simbrief, simbrief.kwargs["command"])
        abandon = buttons[app.abandon_flight]
        self.assertIs(actions, abandon.args[0])
        self.assertEqual(app.abandon_flight, abandon.kwargs["command"])
        app.abandon_flight_button.grid.assert_called_once_with(
            row=0, column=3, padx=(6, 0),
        )

    def test_watcher_run_reports_inventory_and_camera_startup_state(self) -> None:
        """Keep the original endpoint and SimConnect startup diagnostics visible.

        Returns:
            None: Confirms enabled and disabled metadata configurations are logged.
        """
        for camera_metadata_enabled in (True, False):
            with self.subTest(camera_metadata_enabled=camera_metadata_enabled):
                config = types.SimpleNamespace(
                    watched_folder=str(WINAPP_DIR),
                    gallery_url="https://gallery.example/",
                    api_key="gallery-key",
                    watch_recursive=False,
                    inventory_refresh_seconds=17.0,
                    attach_sim_camera_metadata=camera_metadata_enabled,
                )
                worker = object.__new__(watcher_workers.WatcherThread)
                initialize_watcher_fixture(worker, MAIN, self)
                worker._once_work = None
                worker.linked_target = None
                worker._linked_lease = None
                worker.state = mock.Mock()
                worker.config = config
                worker.stop_event = mock.Mock()
                worker.stop_event.is_set.return_value = True
                worker.initial_captured = True
                worker.events = queue.Queue()
                worker.drain_only = False
                worker.initial_paths = set()
                worker.emit = mock.Mock()
                worker.persist_drain = mock.Mock()
                worker.simconnect_client = mock.Mock()
                worker.simconnect_client.dll_resolution_message.return_value = (
                    "SimConnect.dll resolved"
                )

                watcher_workers.WatcherThread.run(worker)

                messages = [
                    call.args[1]
                    for call in worker.emit.call_args_list
                    if call.args[0] == "info"
                ]
                self.assertIn(
                    "Remote inventory reconnect interval: 17 seconds.",
                    messages,
                )
                if camera_metadata_enabled:
                    self.assertIn(
                        "[simconnect] Flight Simulator location metadata enabled. "
                        "Optional location reads have a bounded caller deadline.",
                        messages,
                    )
                    worker.simconnect_client.dll_resolution_message.assert_not_called()
                else:
                    self.assertIn(
                        "[simconnect] Flight Simulator location metadata disabled.",
                        messages,
                    )
                    worker.simconnect_client.dll_resolution_message.assert_not_called()

    def test_manual_job_admission_refuses_during_key_revocation(self) -> None:
        """Keep durable import work unbound until key revocation finishes.

        Returns:
            None: Confirms no endpoint binding or upload worker starts.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.api_key_revoke_running = True
        app.flights = mock.Mock()
        app.write_log = mock.Mock()
        job = types.SimpleNamespace(id="pending-job")
        paths = [Path("photo.jpg")]
        config = types.SimpleNamespace()

        with mock.patch.object(watcher_ui_imports, "create_import_worker") as worker_factory:
            MAIN.WatcherApp.launch_manual_job(app, job, paths, config)

        app.flights.import_bindings.bind.assert_not_called()
        app.flights.binding.assert_not_called()
        worker_factory.assert_not_called()
        app.write_log.assert_called_once()
        log_message = app.write_log.call_args.args[0].lower()
        self.assertIn("finishing", log_message)
        self.assertNotIn("revocation", log_message)

    def test_changed_preflight_binding_retains_zip_before_job_start(self) -> None:
        """Never apply gallery A's preflight to gallery B or delete its ZIP.

        Returns:
            None: A stale unstarted job is refused before binding or upload.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            archive = root / 'source.zip'
            archive.write_bytes(b'synthetic archive')
            staging = root / 'stage'
            staging.mkdir()
            source = staging / 'photo.jpg'
            source.write_bytes(b'synthetic image')
            job = MAIN.ImportJob.create('zip', str(archive), 'Gallery A')
            job.staging_dir, job.source_zip = str(staging), str(archive)
            item = MAIN.ImportItem.create(source, 'photo.jpg', from_archive=True)
            item.transition('queued')
            job.items = [item]
            old_generation, new_generation = object(), object()
            app = object.__new__(MAIN.WatcherApp)
            app.api_key_revoke_running = False
            app.linking_manager = mock.Mock()
            app.linking_manager.linked_upload_mode_selected.return_value = False
            app.manual_local_thumbnails_var = mock.Mock()
            app.manual_local_thumbnails_var.get.return_value = False
            app.flights = mock.Mock()
            app.flights.session_state.return_value = 'idle'
            app.flights.binding.return_value = 'b' * 64
            app.flights.import_bindings.entries.return_value = {}
            app._preflight_approved = (job.id, old_generation, 'a' * 64)
            app.job_store = mock.Mock()
            config = MAIN.WatcherConfig(_snapshot_token=new_generation)
            with mock.patch.object(runtime.messagebox, 'showerror') as error, \
                    mock.patch.object(watcher_ui_imports, 'create_import_worker') as worker:
                MAIN.WatcherApp.launch_manual_job(app, job, [source], config)
            error.assert_called_once()
            app.flights.import_bindings.bind.assert_not_called()
            app.job_store.save_job.assert_not_called()
            worker.assert_not_called()
            self.assertEqual(b'synthetic archive', archive.read_bytes())
            self.assertEqual(b'synthetic image', source.read_bytes())

    def test_legacy_duplicate_or_unproven_zip_is_not_removed(self) -> None:
        """Keep old ZIPs even if a legacy job claims all entries succeeded.

        Returns:
            None: Both confirmed-only and duplicate jobs retain their source.
        """
        for state in ('confirmed', 'skipped_duplicate'):
            with self.subTest(state=state), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                archive = root / 'source.zip'
                archive.write_bytes(b'synthetic archive')
                staging = root / 'stage'
                staging.mkdir()
                source = staging / 'photo.jpg'
                source.write_bytes(b'synthetic image')
                job = MAIN.ImportJob.create('zip', str(archive), 'Gallery')
                job.staging_dir, job.source_zip = str(staging), str(archive)
                job.delete_source_zip_after_success = True
                item = MAIN.ImportItem.create(source, 'photo.jpg', from_archive=True)
                item.transition(state)
                job.items = [item]
                worker = manual_upload_owner.ManualUploadThread(
                    MAIN.WatcherConfig(), [], False, 1, 1, queue.Queue(),
                    job, MAIN.JobStateStore(root / 'jobs.json'),
                )
                state_path = root / 'jobs.json'
                existing = default_upload_state()
                existing['jobs'] = {job.id: job.to_dict()}
                atomic_write_json(state_path, existing)
                worker.finalize_job()
                self.assertEqual(b'synthetic archive', archive.read_bytes())
                if state == 'skipped_duplicate':
                    self.assertTrue(source.exists())

    def test_late_connection_ready_does_not_persist_during_revocation(self) -> None:
        """Do not replace the captured connection while accepted work drains.

        Returns:
            None: Confirms a late resolved URL remains display-only during revoke.
        """
        saved_url = "https://gallery.example/old"
        resolved_url = "https://gallery.example/new"
        api_key = "gallery-key"
        app = object.__new__(MAIN.WatcherApp)
        app.exiting = False
        app.api_key_revoke_running = True
        app.connection_test_running = True
        app.events = queue.Queue()
        generation = object()
        app.events.put({
            "kind": "connection_ready",
            "payload": {
                "gallery_label": "parent/006",
                "gallery_title": "Renamed gallery / chapter",
                "normalized_url": resolved_url,
                "explicit_test": True,
                "config_generation": generation,
            },
        })
        app.config = types.SimpleNamespace(gallery_url=saved_url, api_key=api_key,
                                           _snapshot_token=generation)
        app.config_store = mock.Mock()
        app.linking_manager = mock.Mock()
        app.linking_manager.linked_upload_mode_selected.return_value = False
        app.linking_manager.selected_upload_target.return_value = None
        app.gallery_label_var = mock.Mock()
        app.gallery_title_var = mock.Mock()
        app.connection_status_var = mock.Mock()
        app.connection_detail_var = mock.Mock()
        app.gallery_url_var = mock.Mock()
        app.gallery_url_var.get.return_value = saved_url
        app.api_key_var = mock.Mock()
        app.api_key_var.get.return_value = api_key
        app.write_log = mock.Mock()
        app.record_activity = mock.Mock()
        app.refresh_revoke_button_state = mock.Mock()
        app.refresh_activity_monitor_state = mock.Mock()
        app.utc_sync = mock.Mock()
        app.utc_sync.status.return_value = "Idle"
        app.utc_sync_status_var = mock.Mock()
        app.root = mock.Mock()
        initialize_event_pump_fixture(app)

        MAIN.WatcherApp.drain_events(app)

        app.config_store.save.assert_not_called()
        self.assertEqual(saved_url, app.config.gallery_url)
        app.gallery_url_var.set.assert_not_called()
        app.connection_status_var.set.assert_called_once_with("Connected")
        app.gallery_label_var.set.assert_called_once_with("Target gallery: parent/006")
        app.gallery_title_var.set.assert_called_once_with("Renamed gallery / chapter")
        app.root.after.assert_called_once()

    def test_stale_connection_event_does_not_replace_current_gallery(self) -> None:
        """Discard metadata from a previously captured config generation.

        Returns:
            None: A stale event neither changes the label nor retains busy UI.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.exiting = False
        app.connection_test_running = True
        app.events = queue.Queue()
        app.events.put({'kind': 'connection_ready', 'payload': {
            'gallery_label': 'Old gallery', 'explicit_test': True,
            'config_generation': object(),
        }})
        app.config = types.SimpleNamespace(_snapshot_token=object())
        app.refresh_connection_controls = mock.Mock()
        app.gallery_label_var = mock.Mock()
        app.gallery_title_var = mock.Mock()
        app.refresh_revoke_button_state = mock.Mock()
        app.refresh_activity_monitor_state = mock.Mock()
        app.utc_sync = mock.Mock()
        app.utc_sync_status_var = mock.Mock()
        app.root = mock.Mock()
        initialize_event_pump_fixture(app)
        MAIN.WatcherApp.drain_events(app)
        app.gallery_label_var.set.assert_not_called()
        app.gallery_title_var.set.assert_not_called()
        self.assertFalse(app.connection_test_running)
        app.refresh_connection_controls.assert_called_once()

    def test_stale_preflight_event_retains_sources_and_does_not_publish_plan(self) -> None:
        """Do not publish gallery A's finished preflight after switching to B.

        Returns:
            None: The original ZIP and staging survive the discarded event.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            archive = root / 'source.zip'
            archive.write_bytes(b'archive')
            staged = root / 'staged.jpg'
            staged.write_bytes(b'image')
            app = object.__new__(MAIN.WatcherApp)
            app.exiting = False
            app.events = queue.Queue()
            ticket, old_generation, current_generation = object(), object(), object()
            app.preflight_worker = types.SimpleNamespace(_preflight_owner=ticket)
            app.config = types.SimpleNamespace(_snapshot_token=current_generation)
            app.events.put({'kind': 'preflight_complete', 'payload': {
                'preflight_owner': ticket, 'config_generation': old_generation,
                'preflight_binding': 'a' * 64,
            }})
            app._preflight_approved = ('old-job', old_generation, 'a' * 64)
            app.manual_plan = None
            app.preflight_progress = mock.Mock()
            app.manual_status_var = mock.Mock()
            app.manual_preflight_var = mock.Mock()
            app.refresh_revoke_button_state = mock.Mock()
            app.refresh_activity_monitor_state = mock.Mock()
            app.utc_sync = mock.Mock()
            app.utc_sync_status_var = mock.Mock()
            app.root = mock.Mock()
            initialize_event_pump_fixture(app)
            MAIN.WatcherApp.drain_events(app)
            self.assertIsNone(app._preflight_approved)
            self.assertIsNone(app.manual_plan)
            self.assertIsNone(app.preflight_worker)
            self.assertEqual(b'archive', archive.read_bytes())
            self.assertEqual(b'image', staged.read_bytes())

    def test_unsaved_connection_is_rejected_before_mode_admission(self) -> None:
        """Keep unsaved credentials out of the authoritative mode owner.

        Returns:
            None: Connection testing asks for Save and starts no worker.
        """
        app = mock.Mock()
        app.updates = None
        app.linking_manager.linked_upload_mode_selected.return_value = False
        app.api_key_revoke_running = False
        app.connection_test_running = False
        app.gallery_url_var.get.return_value = 'https://example.test/gallery'
        app.api_key_var.get.return_value = 'edited-key'
        app.current_config.return_value.to_dict.return_value = {'api_key': 'edited-key'}
        app.config.to_dict.return_value = {'api_key': 'saved-key'}
        with mock.patch.object(runtime.messagebox, 'showerror') as error, \
                mock.patch.object(watcher_state.threading, 'Thread') as worker:
            MAIN.WatcherApp.test_connection(app)
        error.assert_called_once()
        app.config_store.mode_port.assert_not_called()
        worker.assert_not_called()

    def test_source_deletion_keeps_replaced_photo_after_ack(self) -> None:
        """Keep a replacement path even after the original bytes were acknowledged.

        Returns:
            None: Captured-source mismatch prevents deletion and warns the user.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'photo.jpg'
            path.write_bytes(b'original')
            snapshot = linked_upload.capture_linked_source(
                path, hashlib.sha256(b'original').hexdigest(), 8,
            )
            path.write_bytes(b'replacement')
            worker = mock.Mock()
            watcher_workers.WatcherThread.delete_uploaded_file(worker, path, {
                'ok': True, 'uploaded': 1,
            }, snapshot)
            self.assertEqual(b'replacement', path.read_bytes())
            worker.emit.assert_called_once()

    def test_source_deletion_requires_positive_upload_confirmation(self) -> None:
        """Delete only the exact captured bytes with a positive upload count.

        Returns:
            None: The native delete owner runs for confirmed uploads only.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'photo.jpg'
            contents = b'confirmed photo'
            path.write_bytes(contents)
            snapshot = linked_upload.capture_linked_source(
                path, hashlib.sha256(contents).hexdigest(), len(contents),
            )
            worker = mock.Mock()
            with mock.patch.object(watcher_workers, 'delete_verified_linked_source') as delete:
                watcher_workers.WatcherThread.delete_uploaded_file(worker, path, {
                    'ok': True, 'uploaded': 1,
                }, snapshot)
                delete.assert_called_once_with(snapshot)
                watcher_workers.WatcherThread.delete_uploaded_file(worker, path, {
                    'ok': True, 'uploaded': 0,
                }, snapshot)
                delete.assert_called_once_with(snapshot)

    def test_replaced_source_remains_in_watcher_drain_after_upload(self) -> None:
        """Acknowledge original bytes while retaining replacement content separately.

        Returns:
            None: The confirmed generation stays acknowledged; replacement bytes stay pending.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'photo.jpg'
            source.write_bytes(b'original')
            worker = object.__new__(watcher_workers.WatcherThread)
            initialize_watcher_fixture(worker, MAIN, self)
            worker.config = MAIN.WatcherConfig(api_key='test-key')
            worker._once_work = None
            worker.linked_target = None
            worker.drain_only = True
            worker.accepted_paths = {source}
            worker.initial_paths = set()
            worker._admission_lock = threading.RLock()
            worker.events = queue.Queue()
            worker.drain_event = threading.Event()
            worker.stop_event = threading.Event()
            worker.stability = mock.Mock()
            worker.stability.stable.return_value = True
            worker.persist_drain = mock.Mock()
            worker.remote_inventory = mock.Mock()
            worker.remote_inventory.refresh.return_value = True
            worker.remote_inventory.has_hash.return_value = False
            worker.remote_skipped_paths = set()
            worker.emit = mock.Mock()
            worker.sim_camera_metadata_fields = mock.Mock(return_value={})

            def replace_source(
                upload_url: str, path: Path, metadata: dict[str, str],
                digest: str, size: int,
            ) -> dict[str, MAIN.JsonValue]:
                """Replace the photo before returning the earlier upload ACK.

                Args:
                    upload_url (str): Captured upload URL.
                    path (Path): Source path to replace.
                    metadata (dict[str, str]): Submitted metadata fields.
                    digest (str): Digest of the original bytes.
                    size (int): Length of the original bytes.

                Returns:
                    dict[str, MAIN.JsonValue]: Synthetic successful ACK fields.
                """
                replacement = root / 'replacement.jpg'
                replacement.write_bytes(b'replacement')
                replacement.replace(path)
                return {'ok': True, 'uploaded': 1}

            worker.upload_watched_file = replace_source
            worker.scan_once(root, 'https://example.test/gallery')
            worker._reconcile_watch_queue(root)
            self.assertIn(source, worker.accepted_paths)
            self.assertFalse(worker.stop_event.is_set())
            self.assertEqual('acknowledged', worker._queue.items()[0].state)
            self.assertEqual(2, worker._queue.head().sequence)
            self.assertEqual(b'replacement', source.read_bytes())

class WatcherActionTests(unittest.TestCase):
    """Keep the primary watcher action aligned with worker state."""

    def test_tk_capture_queue_coalesces_snapshots_without_reordering_controls(self) -> None:
        """Bound a paused Tk consumer while retaining exact terminal FIFO.

        Returns:
            None: One current snapshot survives, while every control remains
                nonblocking and in its original relative order.
        """
        events = TkCaptureEventQueue()
        app = object.__new__(MAIN.WatcherApp)
        app.events = events
        worker = object.__new__(watcher_workers.WatcherThread)
        worker.events = events
        worker._presentation_event_drop_warned = False
        app.worker = worker

        produced = threading.Event()
        controls = [
            {'kind': 'watch_finish_resume_ready', 'payload': {'sequence': 1}},
            ('info', 'Watcher stopped; pending photographs are retained.'),
            {'kind': 'watch_queue_recovered', 'payload': {'sequence': 2}},
        ]

        def produce_without_gui_reads() -> None:
            """Exercise the Watcher producer path while Tk is paused.

            Returns:
                None: Offers many current projections and then lossless controls.
            """
            midpoint = TEST_TK_CAPTURE_SNAPSHOT_COUNT // 2
            for revision in range(midpoint):
                worker._publish_observation({
                    'kind': 'watch_queue',
                    'payload': {'worker': worker, 'revision': revision},
                })
            events.put(controls[0])
            for revision in range(midpoint, TEST_TK_CAPTURE_SNAPSHOT_COUNT):
                worker._publish_observation({
                    'kind': 'watch_queue',
                    'payload': {'worker': worker, 'revision': revision},
                })
            for control in controls[1:]:
                events.put(control)
            produced.set()

        producer = threading.Thread(target=produce_without_gui_reads)
        producer.start()
        producer.join(TEST_HEARTBEAT_WAIT_SECONDS)
        self.assertFalse(producer.is_alive())
        self.assertTrue(produced.is_set())
        self.assertEqual(len(controls) + 1, events.qsize())

        observed = [events.get_nowait() for _ in range(events.qsize())]
        snapshot = {
            'kind': 'watch_queue',
            'payload': {
                'worker': worker, 'revision': TEST_TK_CAPTURE_SNAPSHOT_COUNT - 1,
            },
        }
        self.assertEqual([controls[0], snapshot, *controls[1:]], observed)

    def test_tk_queue_real_projection_pressure_keeps_controls_and_activity(self) -> None:
        """Bound real queue projections without losing controls or Activity.

        Returns:
            None: The production projector leaves one latest worker snapshot;
                terminal controls and generic Activity tuples stay lossless.
        """
        with tempfile.TemporaryDirectory() as directory:
            folder = Path(directory)
            source = folder / 'accepted.png'
            source.write_bytes(b'accepted source')
            events = TkCaptureEventQueue()
            worker = object.__new__(watcher_workers.WatcherThread)
            initialize_watcher_fixture(worker, MAIN, self)
            worker.events = events
            worker.config.watched_folder = str(folder)
            worker.configure_drain(folder / 'session', ())
            worker._reconcile_watch_queue(folder)
            while not events.empty():
                events.get_nowait()

            app = object.__new__(MAIN.WatcherApp)
            app.events = events
            app.worker = worker
            initial_sequence = worker._queue_projection_sequence
            controls = [
                {'kind': 'watch_finish_resume_ready', 'payload': {'sequence': 1}},
                {'kind': 'watch_queue_recovered', 'payload': {'sequence': 2}},
                {'kind': 'watch_force_finished', 'payload': {'sequence': 3}},
            ]
            activity = [
                ('info', 'Flight activity: airborne.'),
                ('warning', '[watcher-recovery] stage=retry; reason=held.'),
            ]

            publish_capture_control(events, controls[0])
            for revision in range(TEST_TK_CAPTURE_SNAPSHOT_COUNT // 2):
                worker._diagnostic_phase = f'pressure-{revision}'
                worker.emit_queue_snapshot()
            publish_capture_control(events, controls[1])
            worker.emit(*activity[0])
            for revision in range(
                    TEST_TK_CAPTURE_SNAPSHOT_COUNT // 2,
                    TEST_TK_CAPTURE_SNAPSHOT_COUNT):
                worker._diagnostic_phase = f'pressure-{revision}'
                worker.emit_queue_snapshot()
            worker.emit(*activity[1])
            publish_capture_control(events, controls[2])

            observed = [events.get_nowait() for _ in range(events.qsize())]
            snapshots = [
                event for event in observed
                if isinstance(event, dict) and event.get('kind') == 'watch_queue'
            ]
            self.assertEqual(1, len(snapshots))
            self.assertEqual(
                [controls[0], controls[1], activity[0], snapshots[0],
                 activity[1], controls[2]],
                observed,
            )
            payload = snapshots[0]['payload']
            self.assertIs(worker, payload['worker'])
            self.assertEqual(
                initial_sequence + TEST_TK_CAPTURE_SNAPSHOT_COUNT,
                worker._queue_projection_sequence,
            )
            self.assertEqual(
                f'pressure-{TEST_TK_CAPTURE_SNAPSHOT_COUNT - 1}',
                payload['consumer_phase'],
            )
            self.assertEqual(1, payload['queued_count'])

    def test_tk_capture_queue_discards_retired_worker_snapshot(self) -> None:
        """Keep coalesced state bound to the exact current worker identity.

        Returns:
            None: Worker rotation clears old state and refuses a late old event.
        """
        events = TkCaptureEventQueue()
        app = object.__new__(MAIN.WatcherApp)
        app.events = events
        old_worker = object()
        new_worker = object()
        app.worker = old_worker
        self.assertTrue(offer_capture_observation(events, {
            'kind': 'watch_queue',
            'payload': {'worker': old_worker, 'revision': 1},
        }))

        app.worker = new_worker
        self.assertTrue(offer_capture_observation(events, {
            'kind': 'watch_queue',
            'payload': {'worker': old_worker, 'revision': 2},
        }))
        self.assertTrue(events.empty())
        self.assertTrue(offer_capture_observation(events, {
            'kind': 'watch_queue',
            'payload': {'worker': new_worker, 'revision': 3},
        }))

        self.assertEqual(1, events.qsize())
        self.assertIs(new_worker, events.get_nowait()['payload']['worker'])

    def test_saved_key_primary_finish_revokes_while_stop_keeps_key(self) -> None:
        """Route only explicit saved-key mission Finish to revocation consent.

        Returns:
            None: The primary Finish captures revoke=True and ordinary Stop
                retains its separate non-revoking drain path.
        """
        app = WatcherAppMock()
        app.updates.blocked.return_value = False
        app._contextual_watch_target = None
        app.flight_action_state.return_value = 'finish'
        app._ordinary_restart_closing = False
        app.flights.lease = None

        MAIN.WatcherApp.flight_action(app)
        app.flights.finish_report.assert_called_once_with(revoke=True)
        app.flights.begin.assert_not_called()
        MAIN.WatcherApp.stop(app)
        app.flights.begin.assert_called_once_with(False)

    def test_preparing_watcher_rejects_duplicate_start_action(self) -> None:
        """Keep repeated primary clicks from entering startup twice.

        Returns:
            None: No lifecycle check or second start runs during preparation.
        """
        app = WatcherAppMock()
        app._watch_start_pending = True
        MAIN.WatcherApp.toggle_watcher(app)
        app.flights.session_state.assert_not_called()
        app.start.assert_not_called()

    def test_contextual_watcher_finish_latches_a_departed_simulator(self) -> None:
        """Use flight Finish only when this capture observed a simulator.

        Returns:
            None: Explicit game Finish and Stop both suppress report rendering.
        """
        app = WatcherAppMock()
        app._contextual_watch_target = linked_upload.LinkedUploadTarget(
            mock.Mock(), "https://gallery.example", 7, 9, "Screenshots",
            "synthetic watcher key",
        )
        app._contextual_watch_is_flight = False
        app._ordinary_restart_closing = False
        app.flights.lease = None
        app.updates.blocked.return_value = False
        app.flight_action_state.return_value = "finish"
        app.contextual_watcher_is_flight = (
            MAIN.WatcherApp.contextual_watcher_is_flight.__get__(app)
        )
        app.simbrief_available.return_value = False
        app.flights.recorder.diagnostics_snapshot.return_value = {"sample_count": 0}
        MAIN.WatcherApp.flight_action(app)
        app.flights.begin.assert_called_once_with(False, automatic=True, photos_only=True)
        app.flights.begin.reset_mock()
        MAIN.WatcherApp.stop(app)
        app.flights.begin.assert_called_once_with(False, photos_only=True)
        app.flights.finish_report.assert_not_called()

        app.simbrief_available.return_value = True
        self.assertTrue(app.contextual_watcher_is_flight())
        app.simbrief_available.return_value = False
        MAIN.WatcherApp.flight_action(app)
        app.flights.finish_report.assert_called_once_with()

    def test_contextual_watcher_closes_only_after_the_owned_queue_finishes(self) -> None:
        """Retain the issued key while the shared flight workflow still owns work.

        Returns:
            None: Idle cleanup revokes the exact gallery key off Tk.
        """
        app = WatcherAppMock()
        app.events = queue.Queue()
        app._watcher_key_closing = False
        session = mock.Mock()
        key = "synthetic watcher key"
        target = linked_upload.LinkedUploadTarget(
            session, "https://gallery.example", 7, 9, "Screenshots", key,
        )
        app._contextual_watch_target = target
        with mock.patch.object(watcher_state.threading, "Thread") as thread:
            for state in ("active", "working", "pending", "blocked"):
                app.flights.session_state.return_value = state
                MAIN.WatcherApp.release_contextual_watcher(app)
            thread.assert_not_called()
            app.flights.session_state.return_value = "idle"
            MAIN.WatcherApp.release_contextual_watcher(app)
            self.assertTrue(app._watcher_key_closing)
            thread.call_args.kwargs["target"]()
        session.close_watch_key.assert_called_once_with(target.gallery_id, key)
        self.assertEqual({
            "kind": "photos_watch_key_closed",
            "payload": {"target": target, "closed": True},
        }, app.events.get_nowait())

    def test_primary_action_starts_when_the_worker_is_stopped(self) -> None:
        """Start the ordinary Watcher even while a Photos gallery is selected.

        Returns:
            None: The ordinary action uses its saved destination path.
        """
        app = WatcherAppMock()
        app.worker = None
        app.flights.session_state.return_value = "idle"
        app.linking_manager.selected_upload_target.return_value = None
        app.photos_workspace.selected_watcher_gallery.return_value = (
            mock.Mock(), mock.Mock(),
        )

        MAIN.WatcherApp.toggle_watcher(app)

        app.start.assert_called_once_with()
        app.stop.assert_not_called()
        app.open_gallery_watcher.assert_not_called()

    def test_primary_action_stops_an_active_worker(self) -> None:
        """Stop the watcher when its worker is already active.

        Returns:
            None: Confirms the contextual action uses the existing stop path.
        """
        app = WatcherAppMock()
        app.worker.is_alive.return_value = True
        app.flights.session_state.return_value = "active"

        MAIN.WatcherApp.toggle_watcher(app)

        app.stop.assert_called_once_with()
        app.start.assert_not_called()

    def test_watcher_settings_require_stopping_the_live_worker(self) -> None:
        """Refuse edits while the watcher owns its active configuration.

        Returns:
            None: Confirms the stop-first message appears without opening a sheet.
        """
        app = WatcherAppMock()
        app.updates = None
        app.worker.is_alive.return_value = True

        with mock.patch.object(runtime, "messagebox") as dialogs, mock.patch.object(
            runtime,
            "tk",
        ) as tkinter:
            MAIN.WatcherApp.open_watcher_settings(app)

        dialogs.showinfo.assert_called_once()
        self.assertIn("Stop the watcher", dialogs.showinfo.call_args.args[1])
        tkinter.Toplevel.assert_not_called()

    def test_start_without_folder_explains_what_to_choose(self) -> None:
        """Handle the empty watch folder before any upload admission.

        Returns:
            None: Shows the missing-folder message without starting work.
        """
        app = WatcherAppMock()
        app.updates = None
        app.worker = None
        app.api_key_revoke_running = False
        app.watched_folder_var.get.return_value = ''
        with mock.patch.object(runtime, 'messagebox') as dialogs:
            MAIN.WatcherApp.start(app)
        dialogs.showinfo.assert_called_once_with(
            'Watch folder', 'Choose a folder to watch before starting.',
            parent=app.root,
        )
        app.flights.can_start.assert_not_called()
        app.capture_linked_target.assert_not_called()


class ScrollableFrameWheelTests(unittest.TestCase):
    """Route page wheel input without stealing other controls' scrolling."""

    def test_scrollbar_appears_only_for_overflowing_content(self) -> None:
        """Reclaim scrollbar width when the full page fits the viewport.

        Returns:
            None: Overflow shows the scrollbar and a full visible interval hides it.
        """
        frame = mock.Mock()
        frame.scrollbar.winfo_manager.return_value = ""
        MAIN.ScrollableFrame._set_scrollbar(frame, "0.0", "0.7")
        frame.scrollbar.pack.assert_called_once_with(side="right", fill="y")
        frame.scrollbar.winfo_manager.return_value = "pack"
        MAIN.ScrollableFrame._set_scrollbar(frame, "0.0", "1.0")
        frame.scrollbar.pack_forget.assert_called_once_with()

    def test_owned_child_wheel_scrolls_its_page_in_units(self) -> None:
        """Send a full wheel notch from a child to the owning page canvas.

        Returns:
            None: Confirms owned wheel input scrolls the page canvas.
        """
        frame = mock.Mock()
        frame._wheel_remainder = 0
        child = mock.Mock()
        child.master = frame
        event = mock.Mock()
        event.widget = child
        event.delta = watcher_ui_support.WINDOWS_MOUSEWHEEL_DELTA

        # Built-in identities cover isinstance checks without loading Tk widgets.
        fake_tk = types.SimpleNamespace(Text=list, Listbox=dict)
        fake_ttk = types.SimpleNamespace(Treeview=set, Combobox=tuple)
        with mock.patch.object(runtime, "tk", fake_tk), mock.patch.object(
            runtime,
            "ttk",
            fake_ttk,
        ):
            result = MAIN.ScrollableFrame._on_mousewheel(frame, event)

        self.assertEqual("break", result)
        frame.canvas.yview_scroll.assert_called_once_with(-1, "units")

    def test_unrelated_view_wheel_does_not_scroll_this_page(self) -> None:
        """Leave wheel events from another page unconsumed.

        Returns:
            None: Confirms unrelated widget ancestry is ignored.
        """
        frame = mock.Mock()
        frame._wheel_remainder = 0
        unrelated_view = mock.Mock()
        unrelated_view.master = None
        event = mock.Mock()
        event.widget = unrelated_view
        event.delta = watcher_ui_support.WINDOWS_MOUSEWHEEL_DELTA

        fake_tk = types.SimpleNamespace(Text=list, Listbox=dict)
        fake_ttk = types.SimpleNamespace(Treeview=set, Combobox=tuple)
        with mock.patch.object(runtime, "tk", fake_tk), mock.patch.object(
            runtime,
            "ttk",
            fake_ttk,
        ):
            result = MAIN.ScrollableFrame._on_mousewheel(frame, event)

        self.assertIsNone(result)
        frame.canvas.yview_scroll.assert_not_called()

    def test_native_inner_scrollers_keep_their_wheel_input(self) -> None:
        """Do not intercept wheel events owned by native scroll controls.

        Returns:
            None: Confirms Text, Listbox, Treeview and Combobox retain input.
        """
        frame = mock.Mock()
        frame._wheel_remainder = 0
        native_names = (
            "TextWidget",
            "ListboxWidget",
            "TreeviewWidget",
            "ComboboxWidget",
        )
        native_types = tuple(
            type(name, (), {})
            for name in native_names
        )
        fake_tk = types.SimpleNamespace(
            Text=native_types[0],
            Listbox=native_types[1],
        )
        fake_ttk = types.SimpleNamespace(
            Treeview=native_types[2],
            Combobox=native_types[3],
        )

        with mock.patch.object(runtime, "tk", fake_tk), mock.patch.object(
            runtime,
            "ttk",
            fake_ttk,
        ):
            for native_type in native_types:
                with self.subTest(widget_type=native_type.__name__):
                    child = native_type()
                    child.master = frame
                    event = mock.Mock()
                    event.widget = child
                    event.delta = watcher_ui_support.WINDOWS_MOUSEWHEEL_DELTA

                    result = MAIN.ScrollableFrame._on_mousewheel(frame, event)

                    self.assertIsNone(result)

        frame.canvas.yview_scroll.assert_not_called()


class TrayUpdateIndicatorTests(unittest.TestCase):
    """Keep an available update visible and actionable on app and tray surfaces."""

    def test_hidden_startup_restores_saved_maximize_only_after_user_open(self) -> None:
        """Retain hidden startup and apply saved maximization on visible restore.

        Returns:
            None: A healthy tray startup stays withdrawn until restore is invoked.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.exiting = False
        app.startup_waiting_for_tray = True
        app.startup_tray_deadline = 0.0
        app.window_hidden_to_tray = True
        app._ui_layout_state = ui_layout.ViewLayoutState(
            1000, 700, 25, 40, "zoomed", 250,
        )
        app.tray_icon = types.SimpleNamespace(visible=True)
        app.tray_thread = mock.Mock()
        app.tray_thread.is_alive.return_value = True
        app.write_log = mock.Mock()
        app.recovery_offer_pending = False
        app.root = mock.Mock()

        MAIN.WatcherApp.complete_startup(app)
        app.root.deiconify.assert_not_called()
        self.assertFalse(app.startup_waiting_for_tray)

        MAIN.WatcherApp.restore_from_tray(app)

        app.root.deiconify.assert_called_once_with()
        app.root.state.assert_called_once_with("zoomed")
        app.root.lift.assert_called_once_with()
        app.root.focus_force.assert_called_once_with()

    def test_macos_source_skips_background_pystray_startup(self) -> None:
        """Keep the macOS source window alive without entering AppKit on a worker.

        Returns:
            None: A present pystray dependency is never started on macOS.
        """
        app = object.__new__(MAIN.WatcherApp)
        icon_factory = mock.Mock()
        tray = types.SimpleNamespace(Icon=icon_factory)
        platform = types.SimpleNamespace(platform="darwin")

        with mock.patch.object(runtime, "sys", platform), \
                mock.patch.object(runtime, "pystray", tray), \
                mock.patch.object(runtime, "Image", object()):
            MAIN.WatcherApp.start_tray_icon(app)

        icon_factory.assert_not_called()

    def test_badge_uses_fresh_pixels_without_mutating_or_accumulating(self) -> None:
        """Compose marked and unmarked images from the unchanged source art.

        Returns:
            None: Confirms badge pixels are deterministic and source art survives.
        """
        if runtime.Image is None or runtime.ImageDraw is None:
            # Pillow remains optional for portable app runtimes; the dedicated
            # CI job sets this flag so pixel coverage cannot silently skip.
            if os.environ.get("PHP_GALLERY_REQUIRE_PILLOW") == "1":
                self.fail(
                    "Pillow is required for tray badge pixel coverage in this CI job."
                )
            self.skipTest("Pillow is unavailable")
        base = runtime.Image.new("RGBA", (32, 32), "#203040")
        original_pixels = base.tobytes()

        marked = MAIN.render_tray_icon(base, True)
        marked_again = MAIN.render_tray_icon(base, True)
        plain = MAIN.render_tray_icon(base, False)

        self.assertIsNot(marked, base)
        self.assertEqual(original_pixels, base.tobytes())
        self.assertEqual(marked.tobytes(), marked_again.tobytes())
        self.assertEqual(base.convert("RGBA").tobytes(), plain.tobytes())
        self.assertNotEqual(plain.tobytes(), marked.tobytes())
        self.assertEqual((217, 45, 63, 255), marked.getpixel((22, 11)))

        # The bundled artwork is 256 px; Windows tray display downsamples it
        # to 16 px, so inspect the rendered badge at its actual target size.
        large_base = runtime.Image.new("RGBA", (256, 256), "#203040")
        large_original_pixels = large_base.tobytes()
        large_marked = MAIN.render_tray_icon(large_base, True)
        large_plain = MAIN.render_tray_icon(large_base, False)
        resampling = runtime.Image.Resampling.LANCZOS
        marked_16 = large_marked.resize((16, 16), resampling)
        plain_16 = large_plain.resize((16, 16), resampling)
        red_pixels = [
            marked_16.getpixel((x, y))
            for x in range(9, 16)
            for y in range(0, 8)
        ]
        glyph_pixels = [
            marked_16.getpixel((x, y))
            for x in range(12, 14)
            for y in range(3, 6)
        ]

        self.assertEqual(large_original_pixels, large_base.tobytes())
        self.assertNotEqual(plain_16.tobytes(), marked_16.tobytes())
        # Red dominance detects the badge; a bright interior pixel detects the
        # exclamation stem or dot away from the circle's outer rim.
        self.assertTrue(
            any(red > green * 1.35 and red > blue * 1.2 for red, green, blue, _ in red_pixels)
        )
        self.assertTrue(
            any(red > 180 and green > 180 and blue > 180 for red, green, blue, _ in glyph_pixels)
        )

    def test_header_state_and_notice_route_survive_later_until_cleared(self) -> None:
        """Expose known version and route its click to the shared updater entry.

        Returns:
            None: Confirms Later leaves state and a clean check clears it.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.update_available_version = None
        app.check_updates_button = mock.Mock()
        app.update_banner = mock.Mock()
        app.update_banner_label = mock.Mock()
        app.tray_icon = mock.Mock()
        app.make_tray_icon_image = mock.Mock(
            side_effect=("marked-image", "plain-image")
        )
        app.tray_tooltip_text = mock.Mock(return_value="Update 0.4.1")
        app.build_tray_menu = mock.Mock(return_value="update-menu")
        app.updates = mock.Mock()
        app.restore_from_tray = mock.Mock()

        MAIN.WatcherApp.set_update_available(app, "  0.4.1  ")

        self.assertEqual("0.4.1", app.update_available_version)
        self.assertEqual("↑", app.check_updates_button.configure.call_args.kwargs["text"])
        header_command = app.check_updates_button.configure.call_args.kwargs["command"]
        self.assertIs(header_command.__self__, app)
        self.assertIs(header_command.__func__, MAIN.WatcherApp.open_update_notice)
        app.update_banner.grid.assert_called_once_with()
        self.assertEqual(
            "Update 0.4.1 available",
            app.update_banner_label.configure.call_args.kwargs["text"],
        )
        self.assertEqual("marked-image", app.tray_icon.icon)
        self.assertEqual("Update 0.4.1", app.tray_icon.title)
        self.assertEqual("update-menu", app.tray_icon.menu)
        app.tray_icon.update_menu.assert_called_once_with()
        MAIN.WatcherApp.open_update_notice(app)
        app.restore_from_tray.assert_called_once_with()
        app.updates.open_updates.assert_called_once_with()
        self.assertEqual("0.4.1", app.update_available_version)

        MAIN.WatcherApp.set_update_available(app, None)

        self.assertIsNone(app.update_available_version)
        self.assertEqual(
            "↻",
            app.check_updates_button.configure.call_args.kwargs["text"],
        )
        self.assertIs(
            app.updates.check,
            app.check_updates_button.configure.call_args.kwargs["command"],
        )
        app.update_banner.grid_remove.assert_called_once_with()
        self.assertEqual("plain-image", app.tray_icon.icon)
        self.assertEqual(2, app.tray_icon.update_menu.call_count)

    def test_tray_menu_and_tooltip_expose_version_within_windows_budget(self) -> None:
        """Show the version in the first tray action and bounded tooltip text.

        Returns:
            None: Confirms both available and no-update tray captions.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.update_available_version = "0.4.1"
        app.worker = None
        app.manual_worker = None
        app.ai_worker = None
        app.ai_worker_stop_requested = False
        app.current_job = None
        app.tray_open_updates = mock.Mock()
        app.tray_restore_window = mock.Mock()
        app.tray_open_activity = mock.Mock()
        app.tray_open_connection = mock.Mock()
        app.tray_revoke_api_key = mock.Mock()
        app.tray_toggle_import_pause = mock.Mock()
        app.tray_start_watching = mock.Mock()
        app.tray_stop_watching = mock.Mock()
        app.tray_start_ai_worker = mock.Mock()
        app.tray_stop_ai_worker = mock.Mock()
        app.tray_open_log_folder = mock.Mock()
        app.tray_exit_application = mock.Mock()

        menu_factory = mock.Mock(return_value="built-menu")
        menu_item_factory = mock.Mock(
            side_effect=lambda text, action, **kwargs: (text, action, kwargs)
        )
        menu_factory.SEPARATOR = object()
        with mock.patch.object(
            runtime,
            "pystray",
            types.SimpleNamespace(Menu=menu_factory, MenuItem=menu_item_factory),
        ):
            menu = MAIN.WatcherApp.build_tray_menu(app)

        self.assertEqual("built-menu", menu)
        first_item = menu_item_factory.call_args_list[0].args
        self.assertEqual("Update 0.4.1", first_item[0])
        self.assertIs(app.tray_open_updates, first_item[1])
        self.assertIn("Update 0.4.1", MAIN.WatcherApp.tray_tooltip_text(app))
        self.assertLessEqual(
            len(MAIN.WatcherApp.tray_tooltip_text(app)),
            watcher_ui_support.TRAY_TOOLTIP_MAX_LENGTH,
        )

        app.update_available_version = "v" * 200
        self.assertLessEqual(
            len(MAIN.WatcherApp.tray_tooltip_text(app)),
            watcher_ui_support.TRAY_TOOLTIP_MAX_LENGTH,
        )
        app.update_available_version = None
        self.assertEqual("Check for updates", MAIN.WatcherApp.tray_update_menu_label(app))

    def test_tray_menu_activation_queues_shared_update_notice(self) -> None:
        """Marshal tray menu activation onto the Tk UI thread.

        Returns:
            None: Confirms the tray callback schedules the shared notice route.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.schedule_ui = mock.Mock()
        app.open_update_notice = mock.Mock()

        MAIN.WatcherApp.tray_open_updates(app)

        app.schedule_ui.assert_called_once_with(app.open_update_notice)

    def test_monitor_refresh_updates_tooltip_without_replacing_badged_icon(self) -> None:
        """Keep operational status refreshes from replacing update pixels.

        Returns:
            None: Confirms routine worker updates refresh only tray text.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.worker = None
        app.manual_worker = None
        app.current_job = None
        app.ai_worker = None
        app.preflight_worker = None
        app.ai_worker_stop_requested = False
        app.watcher_activity_var = mock.Mock()
        app.watcher_activity_var.get.return_value = "Watch: stopped"
        app.flights = mock.Mock()
        app.flights.session_state.return_value = "idle"
        app.import_activity_var = mock.Mock()
        app.import_activity_var.get.return_value = "Import: idle"
        app.ai_activity_var = mock.Mock()
        app.refresh_watcher_action = mock.Mock()
        app.update_monitor_state = mock.Mock()
        app.tray_icon = mock.Mock()
        app.tray_icon.icon = "badged-image"
        app.tray_tooltip_text = mock.Mock(return_value="Update 0.4.1")

        MAIN.WatcherApp.refresh_activity_monitor_state(app)

        self.assertEqual("badged-image", app.tray_icon.icon)
        self.assertEqual("Update 0.4.1", app.tray_icon.title)

    def test_close_blocked_by_key_revocation_keeps_update_offer(self) -> None:
        """Keep recording and the update offer intact when revocation blocks exit.

        Returns:
            None: A rejected close does not stop recording or clear the offer.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._force_finished_workers = set()
        app._force_finished_operations = set()
        app.simulator_presence = mock.Mock()
        app.flights = mock.Mock()
        app.flights.is_alive.return_value = False
        app.utc_sync = mock.Mock()
        app.updates = mock.Mock()
        app.updates.request_close.return_value = False
        app.api_key_revoke_running = True
        app.exiting = False
        app.update_available_version = "0.4.1"
        app._save_ui_layout_now = mock.Mock()
        app.check_updates_button = None
        app.update_banner = None
        app.tray_icon = None

        with mock.patch.object(runtime, "messagebox") as dialogs:
            MAIN.WatcherApp.close(app)
        app.flights.stop.assert_not_called()
        app.utc_sync.stop.assert_not_called()

        self.assertFalse(app.exiting)
        app.simulator_presence.stop.assert_not_called()
        self.assertEqual("0.4.1", app.update_available_version)
        dialogs.showwarning.assert_called_once()

    def test_close_canceled_to_keep_tray_keeps_update_offer(self) -> None:
        """Keep update state when the operator withdraws a draining Exit.

        Returns:
            None: The configured close-to-tray choice cancels the exact poll,
                keeps the app and update offer active, and needs no question.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._force_finished_workers = set()
        app._force_finished_operations = set()
        app.simulator_presence = mock.Mock()
        app.flights = mock.Mock()
        app.flights.lease = None
        app.flights.is_alive.return_value = False
        app._resume_continuation = None
        app._update_continuation = None
        app._resume_retry_available = False
        app._after_update_nonce = None
        app.utc_sync = mock.Mock()
        app.utc_sync.is_alive.return_value = False
        app.updates = mock.Mock()
        app.updates.request_close.return_value = False
        app.api_key_revoke_running = False
        app.exiting = False
        # Exercise the late writer observed at final close after preparation.
        # Active capture preparation itself now has separate worker fixtures.
        app._ordinary_restart_prepared = True
        app._ordinary_restart_closing = False
        app.update_available_version = "0.4.1"
        app._save_ui_layout_now = mock.Mock()
        app.preflight_worker = None
        app.worker = mock.Mock()
        app.worker.is_alive.return_value = True
        app.worker.stop_event.is_set.return_value = False
        app.worker.drain_only = False
        app.worker.drain_event.is_set.return_value = False
        app.worker.initial_captured = True
        app.worker.linked_target = None
        app.manual_worker = None
        app.ai_worker = None
        app.api_key_revoke_thread = None
        app.ai_worker_stop_requested = False
        app.tray_icon = mock.Mock()
        app.close_to_tray_var = mock.Mock()
        app.close_to_tray_var.get.return_value = True
        app.status_var = mock.Mock()
        app.write_log = mock.Mock()
        app.hide_to_tray = mock.Mock()
        app.root = mock.Mock()
        app._watcher_recording_after = "watcher-recording-pulse"
        app._watcher_recording_active = True
        app._watcher_recording_pulse = True
        app._watcher_recording_target = None
        app.stop_tray_icon = mock.Mock()
        initialize_event_pump_fixture(app)

        with mock.patch.object(runtime, "messagebox") as dialogs:
            MAIN.WatcherApp.close(app)
            poll_after = app._orderly_close_tray_after
            self.assertIsNotNone(poll_after)
            self.assertTrue(app.exiting)
            MAIN.WatcherApp.request_window_close(app)
        dialogs.askyesno.assert_not_called()
        app.flights.stop.assert_called_once_with()

        self.assertFalse(app.exiting)
        self.assertEqual("0.4.1", app.update_available_version)
        app.hide_to_tray.assert_called_once_with()
        app.stop_tray_icon.assert_not_called()
        app.root.destroy.assert_not_called()
        self.assertIsNone(app._orderly_close_tray_after)
        self.assertEqual(
            [mock.call('watcher-recording-pulse'), mock.call(poll_after)],
            app.root.after_cancel.call_args_list,
        )
        self.assertIsNotNone(app._watcher_recording_after)
        self.assertTrue(app._watcher_recording_active)
        self.assertTrue(
            any(
                call.args[0] == MAIN.WATCHER_RECORDING_PULSE_MS
                and call.args[1] == app._pulse_watcher_recording
                for call in app.root.after.call_args_list
            )
        )
        app.simulator_presence.stop.assert_not_called()

    def test_update_close_exits_after_checkpoint_and_terminates_children(self) -> None:
        """Exit only after a durable checkpoint and settled app workers.

        Returns:
            None: Confirms child cleanup and process exit after admission checks.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._force_finished_workers = set()
        app._force_finished_operations = set()
        app.exiting = False
        app._save_ui_layout_now = mock.Mock()
        app._update_checkpoint_ready = True
        app._update_checkpoint_workers = ()
        app.updates = mock.Mock()
        app.api_key_revoke_running = False
        app.flights = mock.Mock()
        app.simulator_presence = mock.Mock()
        child = mock.Mock()
        failed_child = mock.Mock()
        failed_child.terminate.side_effect = OSError('already exited')
        with mock.patch.object(
            multiprocessing, 'active_children',
            return_value=[failed_child, child],
        ), mock.patch.object(
            os, '_exit', side_effect=SystemExit(0),
        ) as exit_process, mock.patch.object(runtime, 'messagebox') as dialogs:
            with self.assertRaises(SystemExit):
                MAIN.WatcherApp.close(app, for_update=True)
        self.assertTrue(app.exiting)
        failed_child.terminate.assert_called_once_with()
        child.terminate.assert_called_once_with()
        exit_process.assert_called_once_with(0)
        app.flights.stop.assert_not_called()
        app.simulator_presence.join.assert_not_called()
        app.updates.request_close.assert_not_called()
        dialogs.showwarning.assert_not_called()
        dialogs.askyesno.assert_not_called()

    def test_update_close_refuses_unready_checkpoint_or_active_writer(self) -> None:
        """Never terminate the app while accepted work lacks a safe checkpoint.

        Returns:
            None: An unready marker or live captured worker keeps the process
                open and does not terminate helper-owned child processes.
        """
        for ready, worker_alive in ((False, False), (True, True)):
            with self.subTest(ready=ready, worker_alive=worker_alive):
                app = object.__new__(MAIN.WatcherApp)
                app._force_finished_workers = set()
                app._force_finished_operations = set()
                app.exiting = False
                app._save_ui_layout_now = mock.Mock()
                app._update_checkpoint_ready = ready
                worker = mock.Mock()
                worker.is_alive.return_value = worker_alive
                app._update_checkpoint_workers = (worker,) if worker_alive else ()
                app.write_log = mock.Mock()
                child = mock.Mock()
                with mock.patch.object(
                    multiprocessing, 'active_children',
                    return_value=[child],
                ), mock.patch.object(
                    os, '_exit', side_effect=SystemExit(0),
                ) as exit_process:
                    MAIN.WatcherApp.close(app, for_update=True)
                self.assertFalse(app.exiting)
                exit_process.assert_not_called()
                child.terminate.assert_not_called()
                app.write_log.assert_called_once()

    def test_confirmed_close_clears_update_offer_before_teardown(self) -> None:
        """Clear the persistent offer only when shutdown reaches teardown.

        Returns:
            None: Confirms shutdown clears the version, stops presence checks
                and destroys Tk.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._force_finished_workers = set()
        app._force_finished_operations = set()
        app.linking_manager = mock.Mock()
        app.simulator_presence = mock.Mock()
        app.flights = mock.Mock()
        app.flights.lease = None
        app.flights.is_alive.return_value = False
        app._resume_continuation = None
        app._update_continuation = None
        app._resume_retry_available = False
        app._after_update_nonce = None
        app.utc_sync = mock.Mock()
        app.utc_sync.is_alive.return_value = False
        app.updates = mock.Mock()
        app.updates.request_close.return_value = False
        app.api_key_revoke_running = False
        app.exiting = False
        app._ordinary_restart_prepared = False
        app._ordinary_restart_closing = False
        app._save_ui_layout_now = mock.Mock()
        app.update_available_version = "0.4.1"
        app.check_updates_button = None
        app.update_banner = None
        app.tray_icon = None
        app.preflight_worker = None
        app.worker = None
        app.manual_worker = None
        app.ai_worker = None
        app.api_key_revoke_thread = None
        app.write_log = mock.Mock()
        app.stop_tray_icon = mock.Mock(
            side_effect=lambda: self.assertIsNone(app.update_available_version)
        )
        app.status_var = mock.Mock()
        app.root = mock.Mock()
        app._watcher_recording_after = "watcher-recording-pulse"
        app._watcher_recording_active = True
        app._watcher_recording_pulse = True
        app._watcher_recording_target = None
        app.root.destroy.side_effect = lambda: self.assertIsNone(
            app.update_available_version
        )

        MAIN.WatcherApp.close(app)
        app.flights.stop.assert_called_once_with()

        self.assertTrue(app.exiting)
        self.assertIsNone(app.update_available_version)
        app.stop_tray_icon.assert_called_once_with()
        app.root.destroy.assert_called_once_with()
        app.root.after_cancel.assert_called_once_with(
            "watcher-recording-pulse",
        )
        self.assertIsNone(app._watcher_recording_after)
        self.assertFalse(app._watcher_recording_active)
        app.linking_manager.close.assert_called_once_with()
        app.simulator_presence.stop.assert_called_once_with()

class GalleryLinkActionTests(unittest.TestCase):
    """Keep the app-wide linking action independent of API-key setup."""

    def test_link_actions_do_not_use_the_api_key_connection(self) -> None:
        """Route linking, switching and access management to their own addresses.

        Returns:
            None: The main action links or unlinks as appropriate; the picker
                and access controls use only the linking workspace's address.
        """
        for issuer in ("", "https://gallery.example/galerie"):
            with self.subTest(issuer=issuer):
                app = mock.Mock()
                app.updates.blocked.return_value = False
                app.gallery_url_var.get.return_value = "https://upload.example"
                app.api_key_var.get.return_value = "pgu_fixture"
                app.linking_manager.address.return_value = issuer
                app.linking_manager.linked_address.get.return_value = issuer

                MAIN.WatcherApp.link_gallery(app)
                if issuer:
                    MAIN.WatcherApp.choose_linked_gallery(app)
                    MAIN.WatcherApp.open_gallery_links(app)
                MAIN.WatcherApp.manage_gallery_link(app)

                expected = [mock.call(app.root, issuer, manage=True)]
                if issuer:
                    app.linking_manager.unlink.assert_called_once_with()
                    expected.insert(0, mock.call(app.root, issuer))
                else:
                    app.linking_manager.unlink.assert_not_called()
                app.linking_manager.open_address_dialog.assert_called_once_with()
                self.assertEqual(expected, app.linking_manager.open.call_args_list)
                app.linking_manager.link.assert_not_called()
                app.gallery_url_var.get.assert_not_called()
                app.open_connection_dialog.assert_not_called()
                app.api_key_var.get.assert_not_called()
                app.save_config.assert_not_called()


if __name__ == "__main__":
    unittest.main(verbosity=2)
