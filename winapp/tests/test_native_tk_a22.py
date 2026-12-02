# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_native_tk_a22.py
# Module Type: Windows Tk Native Regression Test
# Purpose: Keep independent Tk work usable during native recorder release.
# Responsibilities:
#   - Exercise actual Import preflight controls and durable local draft creation.
#   - Keep Photos browser actions and visible Activity available while a real
#     FlightRecorder thread is held at its native close boundary.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify native Tk workflows alongside a held FlightRecorder release."""

import importlib.machinery
import importlib.util
import os
import queue
import sys
import tempfile
import threading
import time
from pathlib import Path
from types import ModuleType, SimpleNamespace
import unittest
from unittest import mock

try:
    import tkinter as tk
except ModuleNotFoundError as exc:
    if exc.name not in ('tkinter', '_tkinter'):
        raise
    tk = None

try:
    from PIL import Image
except ModuleNotFoundError as exc:
    if exc.name != 'PIL':
        raise
    Image = None

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

if tk is not None and Image is not None and sys.platform == 'win32':
    from uploader import flight_recorder as flight_recorder_module
    from uploader.flight_recorder import FlightRecorder
    from uploader.linking import LinkedGallery, LinkingSession
    from uploader.linking.ui.manager import LinkingManager
    from uploader.photos_workspace import PhotosWorkspace
    from uploader.state_store import ActivityWriter, JobStateStore
    from uploader.ui_shell import initialize_shell
    from uploader.ui_theme import configure_theme
    from uploader.watcher import state as watcher_state

# Purpose: Bound native thread and durable event completion waits.
# Type: float. Units: seconds. Scope: one native Tk A2.2 regression.
# Consumers: NativeTkA22Tests.test_import_photos_and_activity_remain_available_during_native_recorder_release.
# Rationale: Fifteen seconds covers hosted file hashing and native Tk delivery.
NATIVE_TK_A22_WAIT_SECONDS = 15.0


def load_launcher() -> ModuleType:
    """Import the real Watcher declarations without starting its application.

    Returns:
        ModuleType: Launcher module exposing the production WatcherApp class.

    Raises:
        RuntimeError: Source loading could not create a module specification.
    """
    loader = importlib.machinery.SourceFileLoader(
        'native_tk_a22_fixture', str(WINAPP_DIR / 'gallery_watch_upload.pyw'),
    )
    spec = importlib.util.spec_from_loader(loader.name, loader)
    if spec is None:
        raise RuntimeError('Could not create the Watcher source import spec.')
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


class NativeTkA22Tests(unittest.TestCase):
    """Keep Import, Photos and Activity responsive during native release."""

    def test_import_photos_and_activity_remain_available_during_native_recorder_release(self) -> None:
        """Exercise independent native Tk journeys while the recorder is held.

        Returns:
            None: Local preflight, Photos browser handoff and durable visible
                Activity complete before the exact recorder releases SimConnect.
        """
        required_native = (
            os.environ.get('PHP_GALLERY_REQUIRE_WATCH_RECOVERY_TK') == '1'
        )
        if tk is None:
            if required_native:
                self.fail('Native recovery coverage requires tkinter.')
            self.skipTest('tkinter is unavailable.')
        if Image is None:
            if required_native:
                self.fail('Native recovery coverage requires Pillow.')
            self.skipTest('Pillow is unavailable.')
        if sys.platform != 'win32':
            if required_native:
                self.fail('Required native Watcher coverage needs Windows Tk.')
            self.skipTest('Native Watcher Tk coverage runs on Windows.')

        main = load_launcher()
        temporary_owner = tempfile.TemporaryDirectory()
        self.addCleanup(temporary_owner.cleanup)
        profile = Path(temporary_owner.name).resolve()
        (profile / 'flights').mkdir()
        source = profile / 'manual-input.jpg'
        with Image.new('RGB', (64, 48), 'green') as fixture:
            fixture.save(source)

        store = main.ConfigStore(str(profile / 'config.json'))
        config = store.load()
        config.gallery_url = 'https://gallery.example.test/'
        config.api_key = 'fixture-only-key'
        store.save(config)
        state_path = profile / 'upload_state.json'

        try:
            root = tk.Tk()
        except tk.TclError as exc:
            if required_native:
                self.fail(f'Required native Tk root is unavailable: {exc}')
            self.skipTest(str(exc))
        self.addCleanup(root.destroy)
        initialize_shell(root)
        configure_theme(root)
        root.geometry('1100x760+20+20')

        app = object.__new__(main.WatcherApp)
        app.root = root
        app.config = config
        app.config_store = store
        app.job_store = JobStateStore(state_path, config.activity_history_limit)
        app.activity_writer = ActivityWriter(app.job_store)
        self.addCleanup(app.activity_writer.close, NATIVE_TK_A22_WAIT_SECONDS)
        app.events = queue.Queue()
        app.mode_owner = mock.Mock()
        app.mode_owner.acquire.return_value = mock.Mock()
        app.mode_owner.acquire.return_value.close = mock.Mock()
        app.exiting = False
        app.window_hidden_to_tray = False
        app.api_key_revoke_running = False
        app.api_key_var = tk.StringVar(root, value=config.api_key)
        app.latest_activity_var = tk.StringVar(root, value='')
        app.latest_activity_label = None
        app.activity_events = []
        app._pending_activity_footer = None
        app._activity_render_after_id = None
        app._activity_drawer_flush_count = 0
        app._activity_drawer_dirty = False
        app._activity_tab_selected = True
        app.activity_filter_var = tk.StringVar(root, value='All')
        app.activity_job_summary_var = tk.StringVar(root, value='')
        app.manual_paths = []
        app.manual_folder = None
        app.manual_zip = None
        app.manual_plan = None
        app.current_job = None
        app.manual_worker = None
        app.preflight_worker = None
        app._preflight_approved = None
        app._import_detail_request = None
        app.media_capabilities = {}
        app.updates = None
        app.manual_selection_var = tk.StringVar(root, value='')
        app.manual_preflight_var = tk.StringVar(root, value='')
        app.manual_progress_var = tk.DoubleVar(root, value=0.0)
        app.manual_progress_text_var = tk.StringVar(root, value='')
        app.manual_status_var = tk.StringVar(root, value='')
        app.import_activity_var = tk.StringVar(root, value='')
        app.manual_folder_recursive_var = tk.BooleanVar(root, value=False)
        app.delete_source_zip_var = tk.BooleanVar(root, value=False)
        app.manual_local_thumbnails_var = tk.BooleanVar(root, value=False)
        app.import_details_visible_var = tk.BooleanVar(root, value=False)
        app.gallery_label_var = tk.StringVar(root, value='Fixture gallery')
        app.gallery_title_var = tk.StringVar(root, value='Fixture gallery')
        app.connection_status_var = tk.StringVar(root, value='Connected')
        app.flights = SimpleNamespace(
            text=lambda key: key, ui_language=tk.StringVar(root, value='en'),
        )
        app.watched_folder_var = tk.StringVar(root, value=str(profile))
        app.current_config = lambda: config
        app.capture_linked_target = lambda: None
        app._discard_unstarted_import_preflight = lambda: True
        app.refresh_thumbnail_controls = mock.Mock()
        app.refresh_revoke_button_state = mock.Mock()
        app.refresh_job_history = mock.Mock()
        app.configure_log_tags = mock.Mock()
        app._activity_tab_selected = True

        outer = main.runtime.ttk.Frame(root)
        outer.pack(fill='both', expand=True)
        pages = {
            name: main.runtime.ttk.Frame(outer)
            for name in ('import', 'activity')
        }
        pages['import'].pack(fill='both', expand=True)
        app.build_manual_tab(pages['import'])
        app.build_activity_tab(pages['activity'])
        root.update()

        close_entered = threading.Event()
        release_close = threading.Event()

        class HeldRecorderClient:
            """Hold only the external SimConnect close call."""

            def stop(self) -> None:
                """Wait until all native UI work has been exercised.

                Returns:
                    None: Releases when the enclosing fixture signals cleanup.

                Raises:
                    TimeoutError: The fixture did not release this owner.
                """
                close_entered.set()
                if not release_close.wait(NATIVE_TK_A22_WAIT_SECONDS):
                    raise TimeoutError('Held recorder close was not released.')

        recorder = FlightRecorder(
            profile / 'flights', 'fixture gallery', '',
            lambda _level, _message: None,
        )
        recorder.stop()
        with mock.patch.object(
            flight_recorder_module, 'SimConnectFlightClient',
            return_value=HeldRecorderClient(),
        ), mock.patch.object(
            watcher_state, 'CONFIG_DIR', profile,
        ), mock.patch.object(
            watcher_state, 'STATE_PATH', state_path,
        ), mock.patch(
            'uploader.watcher.runtime.filedialog.askopenfilenames',
            return_value=(str(source),),
        ), mock.patch(
            'uploader.linking.ui.manager.webbrowser.open', return_value=True,
        ) as browser:
            recorder.start()
            try:
                self.assertTrue(
                    close_entered.wait(NATIVE_TK_A22_WAIT_SECONDS),
                    'Real FlightRecorder did not reach its native close boundary.',
                )
                self.assertTrue(recorder.is_alive())
                app.select_manual_files()
                worker = app.preflight_worker
                self.assertIsNotNone(worker)
                assert worker is not None
                worker.join(NATIVE_TK_A22_WAIT_SECONDS)
                self.assertFalse(worker.is_alive())
                complete = None
                while not app.events.empty():
                    event = app.events.get_nowait()
                    if event.get('kind') == 'preflight_complete':
                        complete = event['payload'].get('plan')
                self.assertIsNotNone(complete, 'Tk Import did not finish local preflight.')
                assert complete is not None
                app.render_preflight_plan(complete)
                self.assertTrue(app.start_import_button.winfo_ismapped())
                self.assertEqual('normal', str(app.start_import_button['state']))
                self.assertTrue(source.exists(), 'Preflight must retain the local source.')
                self.assertTrue(recorder.is_alive())

                outer.pack_forget()
                session = mock.create_autospec(
                    LinkingSession, instance=True, spec_set=True,
                )
                issuer = 'https://gallery.example.test/Galerie'
                session.available.return_value = True
                session.matches_issuer.side_effect = lambda value: value == issuer
                session.can_create_gallery.return_value = False
                session.can_change_gallery_visibility.return_value = False
                session.can_read_admin_media.return_value = True
                session.can_read_media.return_value = False
                session.can_upload.return_value = False
                manager = LinkingManager(root)
                manager._session = session
                manager._session_issuer = issuer
                manager._session_user_id = 1
                photos = PhotosWorkspace(
                    root, lambda: None, mock.Mock(), lambda: 'en',
                    manager=manager,
                )
                photos.pack(fill='both', expand=True)
                photos._session = session
                photos._session_provider = lambda: session
                photos.panes.grid()
                gallery = LinkedGallery(17, None, 'Held recorder fixture')
                photos._galleries[gallery.gallery_id] = gallery
                photos._fresh_catalogue_ids.add(gallery.gallery_id)
                photos._gallery_info = mock.Mock()
                session.can_list_galleries.return_value = True
                manager._current_issuer = issuer
                manager._shutting_down = False
                photos.tree.insert(
                    '', 'end', iid=str(gallery.gallery_id),
                    text=gallery.title,
                )
                root.update()
                self.assertTrue(photos.tree.winfo_ismapped())
                event = mock.Mock()
                event.widget = photos.tree
                event.x_root = photos.tree.winfo_rootx() + 20
                event.y_root = photos.tree.winfo_rooty() + 20
                photos._gallery_context(gallery.gallery_id, event)
                context_card = photos._context_card
                self.assertIsNotNone(context_card)
                assert context_card is not None
                edit_button = next(
                    widget for widget in self._descendants(context_card)
                    if widget.winfo_class() in ('TButton', 'Button')
                    and widget.cget('text') == photos._text('edit_gallery')
                )
                edit_button.invoke()
                self.assertEqual(1, browser.call_count)
                self.assertIn('open_panel=1', browser.call_args.args[0])
                self.assertTrue(recorder.is_alive())
                photos.destroy()

                pages['import'].pack_forget()
                pages['activity'].pack(fill='both', expand=True)
                outer.pack(fill='both', expand=True)
                root.update()
                self.assertTrue(app.activity_drawer.winfo_ismapped())

                message = 'A2.2 native Tk Activity fixture.'
                app.record_activity('info', message, 'import')
                deadline = time.monotonic() + NATIVE_TK_A22_WAIT_SECONDS
                persisted = []
                while time.monotonic() < deadline:
                    root.update()
                    persisted = JobStateStore(
                        state_path, read_only=True,
                    ).list_events()
                    if any(event.message == message for event in persisted):
                        break
                    time.sleep(0.01)
                self.assertTrue(
                    any(event.message == message for event in persisted),
                    'Tk Activity event was not durably written.',
                )
                app.refresh_activity_drawer()
                visible = [
                    app.activity_drawer.item(row, 'values')[-1]
                    for row in app.activity_drawer.get_children('')
                ]
                self.assertIn(message, visible)
                self.assertTrue(recorder.is_alive())
            finally:
                release_close.set()
                recorder.join(NATIVE_TK_A22_WAIT_SECONDS)
            self.assertFalse(recorder.is_alive())
            self.assertTrue(recorder.completed)

    @staticmethod
    def _descendants(widget: 'tk.Misc') -> list['tk.Misc']:
        """Return the actual descendants owned by a Tk surface.

        Args:
            widget (tk.Misc): Context surface whose nested controls are searched.

        Returns:
            list[tk.Misc]: Descendants in traversal order.
        """
        output = []
        pending = list(widget.winfo_children())
        while pending:
            child = pending.pop()
            output.append(child)
            pending.extend(child.winfo_children())
        return output
