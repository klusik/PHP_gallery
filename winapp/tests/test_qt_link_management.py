# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_link_management.py
# Module Type: Qt link-management regression
# Purpose: Qualify Photos Connect and scoped grant controls through native Qt actions.
# Responsibilities: Guard first-setup cancellation, stale snapshots and target ownership.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Exercise native Photos first setup and scoped grant management."""

import os
from dataclasses import replace
from pathlib import Path
import sys
import tempfile
import threading
import time
import unittest
from typing import Callable
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from native_qt_fixture import NativeQtTestCase
from uploader.watcher.state import WatcherConfig
from uploader.credential_store import NativeCredentialStore

QT_LOAD_ERROR: ImportError | OSError | None = None
try:
    from PySide6.QtCore import QEventLoop, QTimer
    from PySide6.QtWidgets import (
        QApplication, QCheckBox, QDialog, QLabel, QLineEdit, QPushButton,
    )
    from uploader.linking import (
        ADMIN_MEDIA_SCOPE_SUFFIX, GALLERY_SEARCH_SUFFIX, ROLLING_SCOPE_SUFFIX,
        GALLERIES_SCOPE, ROLLING_UPLOAD_SCOPE, LinkingAttempt, LinkingSession,
        UPLOAD_SCOPE,
    )
    from uploader.config import save_ui_language
    from uploader.desktop_connection import ConnectionActions, RuntimeSettings
    from uploader.flight_report_translations import tr
    from uploader.gallery_view_preferences import PhotosTreePreferences
    from uploader.linked_upload import LinkedUploadTarget
    from uploader.localization import LANGUAGE_NAMES, configure_language, current_language, gettext
    from uploader.offline_linking import OfflineBinding
    from uploader.qt_application import QtWindow
    from uploader.photos.qt.link_management import ScopeLinkAuthority
    from uploader.qt_photos import PhotosUploadUpgrade
    from uploader.qt_theme import apply_qt_theme
    from uploader.upload_mode import ModeRecord
except (ImportError, OSError) as error:
    QT_LOAD_ERROR = error
    QApplication = None
    QDialog = object
    QLineEdit = object
    QtWindow = object
    PhotosUploadUpgrade = object
    ModeRecord = object
    LinkedUploadTarget = object
    LinkingSession = object
    OfflineBinding = object
    PhotosTreePreferences = object
    ConnectionActions = object
    ScopeLinkAuthority = object

# Purpose: Bound the real public-capability fixture without making network calls.
# Type: int. Units: milliseconds. Scope: one capability result delivery.
# Consumers: QtLinkManagementTests.wait_for.
# Rationale: Five seconds covers hosted Qt startup and queued lane delivery.
CAPABILITY_WAIT_MS = 5000
# Purpose: Yield between checks while the real Qt event loop delivers worker results.
# Type: int. Units: milliseconds. Scope: one management-dialog observation.
# Consumers: QtLinkManagementTests.wait_for.
# Rationale: 20 ms avoids a busy loop while keeping the native test responsive.
CAPABILITY_POLL_MS = 20
# Purpose: Keep the synthetic refresh valid while testing the normal GUI handoff.
# Type: int. Units: seconds. Scope: native linked Admin consent fixture.
# Consumers: QtLinkManagementTests._admin_upgrade_handoff. Rationale: 60
# exceeds the native dialog and source fixture's setup time without waiting.
SYNTHETIC_REFRESH_LIFETIME = 60


@unittest.skipIf(
    QApplication is None and os.environ.get('PHP_GALLERY_REQUIRE_QT') != '1',
    'Optional Qt dependencies are absent.',
)
class QtLinkManagementTests(NativeQtTestCase):
    """Keep the explicit grant UI tied to current shared connection owners."""

    @classmethod
    def setUpClass(cls) -> None:
        """Create the isolated fixture's QApplication and shared theme.

        Returns:
            None: The native child owns all modal widget interactions.
        """
        if QApplication is None:
            raise AssertionError('Hosted Qt dependencies are required.') from QT_LOAD_ERROR
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])
        cls.application.setQuitOnLastWindowClosed(False)
        apply_qt_theme(cls.application)

    def wait_for(self, condition: Callable[[], bool]) -> None:
        """Wait for queued capability discovery to update native controls.

        Args:
            condition (Callable[[], bool]): The exact requested widget state.
        Returns:
            None: Returns when the condition is true or fails at the bound.
        """
        if condition():
            return
        loop = QEventLoop()
        poll = QTimer()
        poll.setInterval(CAPABILITY_POLL_MS)
        poll.timeout.connect(lambda: loop.quit() if condition() else None)
        deadline = QTimer()
        deadline.setSingleShot(True)
        deadline.timeout.connect(loop.quit)
        poll.start()
        deadline.start(CAPABILITY_WAIT_MS)
        loop.exec()
        poll.stop()
        deadline.stop()
        self.assertTrue(condition())

    def _window(
        self, folder: str, state: dict[str, object], selected: mock.Mock,
        *, language: str = 'en',
    ) -> QtWindow:
        """Create a real Settings and Photos shell with observable mode owners.

        Args:
            folder (str): Temporary profile directory for this native fixture.
            state (dict[str, object]): Mutable saved and active snapshots.
            selected (mock.Mock): Upload target writer boundary to monitor.
            language (str): Persisted native application language for this profile.
        Returns:
            QtWindow: Visible shell using the real Settings Manage link button.
        """
        connections = ConnectionActions(
            selected, mock.Mock(), lambda: state['saved'], lambda: state['active'],
        )
        address = 'https://gallery.example.test/index.php'
        config = WatcherConfig()
        config.gallery_url = address
        profile = Path(folder)
        save_ui_language(profile, language)
        settings = RuntimeSettings(
            config.to_dict, lambda values: {**config.to_dict(), **values},
        )
        window = QtWindow(
            profile, '1.8.0', address, 100, False,
            connections=connections, runtime_settings=settings,
        )
        self.addCleanup(window.shutdown)
        self.addCleanup(window.close)
        window.show()
        window.show_page('settings')
        QApplication.processEvents()
        return window

    def _open_manage_link(self, window: QtWindow) -> QDialog:
        """Open Manage from Settings and await its verified asynchronous setup.

        Args:
            window (QtWindow): Visible native shell with a Manage link action.
        Returns:
            QDialog: The visible, issuer-bound Photos scope dialog.
        """
        button = window.settings.manage_links_button
        self.assertIsNotNone(button)
        assert button is not None
        button.click()
        self.wait_for(lambda: window.photos._scope_dialog is not None)
        dialog = window.photos._scope_dialog
        self.assertIsNotNone(dialog)
        assert dialog is not None
        self.assertTrue(dialog.isVisible(), 'The Settings action did not show its permission window.')
        self.assertIs(dialog.parentWidget(), window)
        return dialog

    def test_first_connect_withdraws_held_vault_before_authorization_request(self) -> None:
        """Cancel ordinary Photos Connect while its native provider is held.

        Returns:
            None: One public Connect action keeps Qt responsive; Exit withdraws
                its exact late result before any browser, exchange or target effect.
        """
        issuer = 'https://gallery.example.test'
        state: dict[str, object] = {'saved': None, 'active': None}
        entered, release, heartbeat, returned, attempt_closed = (
            threading.Event(), threading.Event(), threading.Event(),
            threading.Event(), threading.Event(),
        )
        provider_threads: list[int] = []
        self.addCleanup(release.set)
        with tempfile.TemporaryDirectory() as folder:
            selected = mock.Mock()
            window = self._window(folder, state, selected)
            photos = window.photos
            store = mock.create_autospec(
                NativeCredentialStore, instance=True, spec_set=True,
            )
            attempt = mock.Mock(spec=LinkingAttempt)
            native_thread = threading.get_ident()

            def observe_attempt_retired() -> None:
                """Record release by the background owner after its late provider.

                Returns:
                    None: Only the worker's terminal cleanup releases this barrier.
                """
                if threading.get_ident() != native_thread:
                    attempt_closed.set()

            attempt.close.side_effect = observe_attempt_retired

            def hold_native_store(_profile: Path) -> NativeCredentialStore:
                """Hold the saved/native provider before browser discovery.

                Args:
                    _profile (Path): Exact temporary profile requested by Photos.
                Returns:
                    NativeCredentialStore: Fixture provider after Exit withdrawal.
                Raises:
                    TimeoutError: The fixture did not release its provider.
                """
                provider_threads.append(threading.get_ident())
                entered.set()
                if not release.wait(CAPABILITY_WAIT_MS / 1000):
                    raise TimeoutError('First-connect provider was not released.')
                returned.set()
                return store

            with (
                mock.patch(
                    'uploader.photos.qt.link_management.desktop_upload_vault',
                    side_effect=hold_native_store,
                ) as vault_provider,
                mock.patch(
                    'uploader.photos.qt.link_management.LinkingAttempt',
                    return_value=attempt,
                ) as attempt_factory,
                mock.patch(
                    'uploader.photos.qt.link_management.webbrowser.open',
                ) as browser,
            ):
                try:
                    window.show_page('photos')
                    connect = photos.findChild(QPushButton, 'photosConnectButton')
                    self.assertIsNotNone(connect)
                    assert connect is not None
                    connect.click()
                    dialog = photos._authorization_dialog
                    self.assertIsNotNone(dialog)
                    assert dialog is not None
                    address = dialog.findChild(QLineEdit, 'photosAuthorizationAddress')
                    submit = dialog.findChild(QPushButton, 'photosAuthorizationSubmit')
                    self.assertIsNotNone(address)
                    self.assertIsNotNone(submit)
                    assert address is not None and submit is not None
                    address.setText(issuer)
                    self.assertEqual(issuer, address.text())
                    submit.click()

                    self.wait_for(entered.is_set)
                    self.assertNotIn(threading.get_ident(), provider_threads)
                    attempt_factory.assert_called_once_with(
                        issuer, scope=GALLERIES_SCOPE,
                    )
                    heartbeat_timer = QTimer()
                    heartbeat_timer.setSingleShot(True)
                    heartbeat_timer.timeout.connect(heartbeat.set)
                    heartbeat_timer.start(0)
                    self.wait_for(heartbeat.is_set)
                    self.assertTrue(dialog.isVisible())
                    browser.assert_not_called()

                    window.exit_window()
                    self.wait_for(lambda: window._shutdown_done)
                    release.set()
                    self.wait_for(returned.is_set)
                    self.wait_for(attempt_closed.is_set)
                    vault_provider.assert_called_once_with(Path(folder))
                    attempt.push_request.assert_not_called()
                    attempt.wait_for_callback.assert_not_called()
                    attempt.exchange_once.assert_not_called()
                    attempt.exchange_offline_once.assert_not_called()
                    browser.assert_not_called()
                    selected.assert_not_called()
                    self.assertIsNone(state['saved'])
                    self.assertIsNone(state['active'])
                    store.read.assert_not_called()
                    store.write.assert_not_called()
                    store.delete.assert_not_called()
                    self.assertIsNone(self.application.activeModalWidget())
                    activity = window._activity_writer
                    if activity is not None:
                        self.wait_for(lambda: activity.poll_close() is not None)
                    layout_thread = window._layout_writer._thread
                    if layout_thread is not None:
                        self.wait_for(lambda: not layout_thread.is_alive())
                finally:
                    release.set()
                    if not window._shutdown_done:
                        window.exit_window()
                        self.wait_for(lambda: window._shutdown_done)

    def _admin_upgrade_handoff(
        self, window: QtWindow, state: dict[str, object],
    ) -> tuple[
        PhotosUploadUpgrade, ModeRecord, LinkedUploadTarget,
        LinkingSession, LinkingSession, OfflineBinding, mock.Mock,
    ]:
        """Prepare a real modal and typed renewal result for one owner fixture.

        Args:
            window (QtWindow): Visible Qt shell retaining the existing Photos grant.
            state (dict[str, object]): Current mode/target owner snapshots.
        Returns:
            tuple: Handoff, prior mode/target, sessions, binding, and owner callback.
        """
        issuer, account, gallery = 'https://gallery.example.test', 7, 31
        previous_scope = ROLLING_UPLOAD_SCOPE
        approved_scope = UPLOAD_SCOPE + ADMIN_MEDIA_SCOPE_SUFFIX + ROLLING_SCOPE_SUFFIX
        previous_session = mock.Mock(spec=LinkingSession)
        previous_session.available.return_value = True
        previous_session.matches_issuer.return_value = True
        previous_session.can_upload.return_value = True
        previous_session.approved_scope.return_value = previous_scope
        previous_target = LinkedUploadTarget(
            previous_session, issuer, account, gallery, 'Target gallery',
        )
        previous_mode = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64, issuer, account,
            previous_scope, gallery,
        )
        new_session = mock.Mock(spec=LinkingSession)
        new_session.available.return_value = True
        new_session.matches_issuer.return_value = True
        new_session.can_upload.return_value = True
        new_session.can_read_admin_media.return_value = True
        new_session.can_list_galleries.return_value = True
        new_session.approved_scope.return_value = approved_scope
        new_target = LinkedUploadTarget(
            new_session, issuer, account, gallery, 'Target gallery',
        )
        binding = OfflineBinding(issuer, account, approved_scope)
        updated_mode = ModeRecord(
            previous_mode.profile_id, 'd' * 32, 'linked',
            previous_mode.profile_path_hash, issuer, account, approved_scope, gallery,
        )
        state['saved'] = previous_mode
        state['active'] = previous_target

        def commit_scope_upgrade(
            expected_mode: ModeRecord, expected_target: LinkedUploadTarget,
            target: LinkedUploadTarget,
        ) -> bool:
            """Publish only the exact same selected issuer/account/gallery fixture.

            Args:
                expected_mode (ModeRecord): Captured prior linked selection.
                expected_target (LinkedUploadTarget): Captured live target.
                target (LinkedUploadTarget): Fresh server-verified replacement.
            Returns:
                bool: True only after the fixture's exact expected state matches.
            """
            if (state['saved'] != expected_mode or state['active'] is not expected_target
                    or target is not new_target):
                return False
            state['saved'] = updated_mode
            state['active'] = new_target
            return True

        commit = mock.Mock(side_effect=commit_scope_upgrade)
        window.photos.connections = ConnectionActions(
            mock.Mock(), mock.Mock(), lambda: state['saved'],
            lambda: state['active'], commit_scope_upgrade=commit,
            present_mode=lambda: state['saved'],
        )
        window.photos._session = previous_session
        window.photos._identity = issuer, account
        window.photos._open_authorization_dialog(
            True, previous_mode, (issuer, account), False,
        )
        dialog = window.photos._authorization_dialog
        self.assertIsNotNone(dialog)
        assert dialog is not None
        self.assertTrue(dialog.isVisible())
        handoff = PhotosUploadUpgrade(
            new_session, previous_session, new_target, previous_mode,
            previous_target, binding, mock.Mock(), previous_scope,
            'refresh-fixture-only', time.monotonic() + SYNTHETIC_REFRESH_LIFETIME,
            (), PhotosTreePreferences(),
        )
        return (
            handoff, previous_mode, previous_target, previous_session,
            new_session, binding, commit,
        )

    def test_admin_scope_preflight_is_responsive_and_withdraws_on_close(self) -> None:
        """Close Admin approval while its prior upload owner is being checked.

        Returns:
            None: One held mode read leaves Qt live, and a late observation
                cannot open the browser or replace the original Photos grant.
        """
        state: dict[str, object] = {'saved': None, 'active': None}
        entered, release = threading.Event(), threading.Event()
        self.addCleanup(release.set)
        with tempfile.TemporaryDirectory() as folder:
            selected = mock.Mock()
            window = self._window(folder, state, selected)
            (_handoff, previous_mode, previous_target, previous_session,
             _new_session, _binding, commit) = self._admin_upgrade_handoff(window, state)
            connections = window.photos.connections
            assert connections is not None
            reader_threads: list[int] = []

            def read_saved_mode() -> ModeRecord:
                """Return the original saved mode once the native view withdraws.

                Returns:
                    ModeRecord: The prior mode captured by the same profile.
                Raises:
                    TimeoutError: The fixture did not release its provider.
                """
                reader_threads.append(threading.get_ident())
                entered.set()
                if not release.wait(CAPABILITY_WAIT_MS / 1000):
                    raise TimeoutError('Admin preflight provider was not released.')
                return previous_mode

            window.photos.connections = replace(connections, saved=read_saved_mode)
            dialog = window.photos._authorization_dialog
            assert dialog is not None
            submit = dialog.findChild(QPushButton, 'photosAuthorizationSubmit')
            assert submit is not None
            with (
                mock.patch('uploader.photos.qt.link_management.LinkingAttempt') as attempt,
                mock.patch('uploader.photos.qt.link_management.webbrowser.open') as browser,
            ):
                submit.click()
                self.wait_for(entered.is_set)
                heartbeat = threading.Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                self.assertTrue(dialog.isVisible())
                self.assertNotIn(threading.get_ident(), reader_threads)
                dialog.reject()
                release.set()
                self.wait_for(lambda: not window.photos._admin_authorization_preflight.busy())
                self.assertIsNone(window.photos._authorization_dialog)
                attempt.assert_not_called()
                browser.assert_not_called()
            self.assertIs(previous_session, window.photos._session)
            self.assertIs(previous_target, state['active'])
            self.assertIs(previous_mode, state['saved'])
            selected.assert_not_called()
            commit.assert_not_called()

    def test_admin_scope_upgrade_commits_same_target_through_held_dialog(self) -> None:
        """Keep the original target and Qt responsive during a protected upgrade.

        Returns:
            None: One background vault transaction publishes the verified same
                target only after its held provider returns.
        """
        state: dict[str, object] = {'saved': None, 'active': None}
        entered, release = threading.Event(), threading.Event()
        self.addCleanup(release.set)
        provider_threads: list[int] = []
        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, mock.Mock())
            (handoff, previous_mode, previous_target, previous_session,
             new_session, _binding, commit) = self._admin_upgrade_handoff(window, state)

            def persist_upgrade(
                _path: Path, _store: NativeCredentialStore, _binding: OfflineBinding,
                previous_scope: str, _refresh: str, _remaining: int,
                *, commit: Callable[[], bool] | None = None,
            ) -> None:
                """Exercise the mode publication callback at the vault boundary.

                Args:
                    _path (Path): Existing profile hint owner supplied by Photos.
                    _store (NativeCredentialStore): Existing native vault owner.
                    _binding (OfflineBinding): New exact saved scope binding.
                    previous_scope (str): Scope whose native credential is replaced.
                    _refresh (str): New fixture refresh value.
                    _remaining (int): Remaining fixture lifetime in seconds.
                    commit (Callable[[], bool] | None): Exact existing mode owner.
                Returns:
                    None: Fails unless the captured mode and target commit succeeds.
                Raises:
                    TimeoutError: The fixture did not release its vault provider.
                """
                provider_threads.append(threading.get_ident())
                self.assertEqual(previous_mode.scope, previous_scope)
                self.assertIsNotNone(commit)
                assert commit is not None
                entered.set()
                if not release.wait(CAPABILITY_WAIT_MS / 1000):
                    raise TimeoutError('Admin publication provider was not released.')
                self.assertTrue(commit())

            with (
                mock.patch(
                    'uploader.photos.qt.media.saved_desktop_gallery_binding',
                    return_value=OfflineBinding(
                        handoff.binding.issuer, handoff.binding.account_id,
                        handoff.previous_scope,
                    ),
                ),
                mock.patch(
                    'uploader.photos.qt.media.persist_browser_scope_upgrade',
                    side_effect=persist_upgrade,
                ) as persist,
            ):
                dialog = window.photos._authorization_dialog
                assert dialog is not None
                self.assertTrue(dialog.isVisible())
                window.photos._finish_admin_upload_upgrade(handoff)
                self.wait_for(entered.is_set)
                heartbeat = threading.Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                self.assertIs(state['saved'], previous_mode)
                self.assertIs(state['active'], previous_target)
                self.assertIs(window.photos._session, previous_session)
                self.assertTrue(window.photos.busy())
                self.assertNotIn(threading.get_ident(), provider_threads)
                release.set()
                self.wait_for(lambda: not window.photos._maintenance.busy())

            self.assertEqual(previous_mode.scope, handoff.previous_scope)
            self.assertEqual(state['saved'].scope, handoff.binding.scope)
            self.assertIs(state['active'].session, new_session)
            self.assertIs(window.photos._session, new_session)
            self.assertIsNone(window.photos._authorization_dialog)
            persist.assert_called_once()
            commit.assert_called_once_with(previous_mode, previous_target, handoff.target)
            previous_session.disable_renewal.assert_called_once()
            new_session.enable_renewal.assert_called_once()
            new_session.close.assert_not_called()

    def test_admin_scope_upgrade_refuses_stale_mode_target_and_binding(self) -> None:
        """Keep the old target when any captured renewal owner has changed.

        Returns:
            None: Each stale case leaves the modal and old Photos session intact.
        """
        stale_mode = ModeRecord(
            'e' * 32, 'f' * 32, 'linked', 'c' * 64,
            'https://gallery.example.test', 7,
            ROLLING_UPLOAD_SCOPE, 31,
        )
        for changed in ('mode', 'target', 'binding', 'deadline'):
            with self.subTest(changed=changed), tempfile.TemporaryDirectory() as folder:
                state: dict[str, object] = {'saved': None, 'active': None}
                window = self._window(folder, state, mock.Mock())
                (handoff, previous_mode, previous_target, previous_session,
                 new_session, _binding, commit) = self._admin_upgrade_handoff(window, state)
                binding = OfflineBinding(
                    handoff.binding.issuer, handoff.binding.account_id,
                    handoff.previous_scope,
                )
                if changed == 'mode':
                    state['saved'] = stale_mode
                elif changed == 'target':
                    state['active'] = object()
                elif changed == 'binding':
                    binding = OfflineBinding(
                        binding.issuer, binding.account_id,
                        UPLOAD_SCOPE + GALLERY_SEARCH_SUFFIX + ROLLING_SCOPE_SUFFIX,
                    )
                else:
                    handoff = replace(handoff, refresh_deadline=time.monotonic())
                with (
                    mock.patch(
                        'uploader.photos.qt.media.saved_desktop_gallery_binding',
                        return_value=binding,
                    ),
                    mock.patch(
                        'uploader.photos.qt.media.persist_browser_scope_upgrade',
                    ) as persist,
                ):
                    dialog = window.photos._authorization_dialog
                    assert dialog is not None
                    self.assertTrue(dialog.isVisible())
                    window.photos._finish_admin_upload_upgrade(handoff)
                    self.wait_for(lambda: not window.photos._maintenance.busy())
                persist.assert_not_called()
                commit.assert_not_called()
                self.assertIs(window.photos._session, previous_session)
                self.assertTrue(dialog.isVisible())
                new_session.close.assert_called_once()
                expected_mode = stale_mode if changed == 'mode' else previous_mode
                self.assertEqual(expected_mode, state['saved'])
                if changed == 'target':
                    self.assertIsNot(state['active'], previous_target)
                else:
                    self.assertIs(state['active'], previous_target)
                dialog.reject()

    def test_capabilities_enable_explicit_scope_without_selecting_upload_target(self) -> None:
        """Drive capability discovery, permission dependencies and exact start.

        Returns:
            None: Explicit consent starts with the chosen scope and does not
                write or replace the shared physical upload target.
        """
        capabilities = frozenset({
            'galleries:list', 'gallery:upload', 'gallery:read',
            'galleries:create', 'gallery:visibility', 'media:read',
        })
        state: dict[str, object] = {'saved': None, 'active': None}
        selected = mock.Mock()
        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, selected)
            with mock.patch(
                'uploader.photos.qt.link_management.discover_linking_capabilities',
                return_value=capabilities,
            ):
                dialog = self._open_manage_link(window)
                update = dialog.findChild(QPushButton, 'photosLinkScopeUpdate')
                browse = dialog.findChild(QCheckBox, 'photosLinkScopeBrowse')
                upload = dialog.findChild(QCheckBox, 'photosLinkScopeUpload')
                self.assertIsNotNone(update)
                self.assertIsNotNone(browse)
                self.assertIsNotNone(upload)
                assert update is not None and browse is not None and upload is not None
                self.wait_for(update.isEnabled)
                self.assertTrue(upload.isEnabled(), 'Discovered gallery uploads remain disabled.')
                upload.click()
                self.assertTrue(upload.isChecked(), 'The operator upload checkbox did not toggle.')
                self.assertTrue(browse.isChecked(), 'Upload must also request gallery listing.')
                self.assertTrue(update.isEnabled(), 'A valid upload scope must remain submittable.')
                with mock.patch.object(window.photos, '_authorize') as authorize:
                    update.click()
                    self.wait_for(lambda: authorize.called)
                    authorize.assert_called_once()
                    self.assertEqual((True,), authorize.call_args.args)
                    self.assertEqual(
                        'https://gallery.example.test',
                        authorize.call_args.kwargs['address_override'],
                    )
                    self.assertEqual(
                        UPLOAD_SCOPE,
                        authorize.call_args.kwargs['requested_scope'],
                    )
                    self.assertIsInstance(
                        authorize.call_args.kwargs['scope_authority'],
                        ScopeLinkAuthority,
                    )
                    self.wait_for(lambda: window.photos._scope_dialog is None)
                self.assertIsNone(window.photos._scope_dialog)
                self.assertIsNone(state['saved'])
                self.assertIsNone(state['active'])
                selected.assert_not_called()

    def test_manage_apply_preflights_off_gui_and_hands_off_exact_scope(self) -> None:
        """Keep the explicit Apply click responsive through exact mode preflight.

        Returns:
            None: One held authority read leaves Qt responsive and starts the
                same user-selected scope exactly once after release.
        """
        state: dict[str, object] = {'saved': None, 'active': None}
        selected = mock.Mock()
        entered, release = threading.Event(), threading.Event()
        holding = threading.Event()
        readers: list[int] = []

        def read_mode() -> ModeRecord | None:
            """Observe the selected mode and hold only the Apply preflight.

            Returns:
                ModeRecord | None: Current exact saved selection.
            Raises:
                TimeoutError: The fixture did not release its read barrier.
            """
            readers.append(threading.get_ident())
            if holding.is_set() and not entered.is_set():
                entered.set()
                if not release.wait(CAPABILITY_WAIT_MS / 1000):
                    raise TimeoutError('Manage Apply preflight was not released.')
            return state['saved']

        def read_active() -> LinkedUploadTarget | None:
            """Return the current exact target for the Apply read owner.

            Returns:
                LinkedUploadTarget | None: Current target snapshot.
            """
            return state['active']

        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, selected)
            connections = window.photos.connections
            assert connections is not None
            window.photos.connections = replace(
                connections, saved=read_mode, active=read_active,
            )
            try:
                with mock.patch(
                    'uploader.photos.qt.link_management.discover_linking_capabilities',
                    return_value=frozenset({'galleries:list', 'gallery:upload'}),
                ):
                    dialog = self._open_manage_link(window)
                    update = dialog.findChild(QPushButton, 'photosLinkScopeUpdate')
                    upload = dialog.findChild(QCheckBox, 'photosLinkScopeUpload')
                    assert update is not None and upload is not None
                    self.wait_for(update.isEnabled)
                    upload.click()
                    self.assertTrue(upload.isChecked())
                    holding.set()
                    with mock.patch.object(window.photos, '_authorize') as authorize:
                        update.click()
                        self.wait_for(entered.is_set)
                        self.assertIs(window.photos._scope_dialog, dialog)
                        self.assertTrue(dialog.isVisible())
                        heartbeat = threading.Event()
                        QTimer.singleShot(0, heartbeat.set)
                        self.wait_for(heartbeat.is_set)
                        self.assertFalse(authorize.called)
                        release.set()
                        self.wait_for(lambda: authorize.called)
                        authorize.assert_called_once()
                        self.assertEqual(
                            'https://gallery.example.test',
                            authorize.call_args.kwargs['address_override'],
                        )
                        self.assertEqual(
                            UPLOAD_SCOPE,
                            authorize.call_args.kwargs['requested_scope'],
                        )
                        authority = authorize.call_args.kwargs['scope_authority']
                        self.assertIsInstance(authority, ScopeLinkAuthority)
                        self.assertEqual(
                            'https://gallery.example.test', authority.issuer,
                        )
                        self.assertIsNone(authority.saved)
                        self.assertIsNone(authority.target)
                    self.assertNotIn(threading.get_ident(), readers)
                    selected.assert_not_called()
            finally:
                release.set()

    def test_manage_apply_rechecks_authority_after_approved_callback(self) -> None:
        """Reject an approved browser response after its saved owner changes.

        Returns:
            None: Current mode or target changes prevent token exchange, grant
                writes, Photos replacement and upload-target selection.
        """
        issuer = 'https://gallery.example.test'
        account = 7
        initial_mode = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, account, ROLLING_UPLOAD_SCOPE, 31,
        )
        binding = OfflineBinding(issuer, account, ROLLING_UPLOAD_SCOPE)

        for changed in ('mode', 'target'):
            with self.subTest(changed=changed), tempfile.TemporaryDirectory() as folder:
                original_session = mock.Mock(spec=LinkingSession)
                original_session.available.return_value = True
                original_session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
                original_target = LinkedUploadTarget(
                    original_session, issuer, account, 31, 'Saved target',
                )
                changed_session = mock.Mock(spec=LinkingSession)
                changed_session.available.return_value = True
                changed_session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
                changed_target = LinkedUploadTarget(
                    changed_session, issuer, account, 32, 'Replacement target',
                )
                approved_session = mock.Mock(spec=LinkingSession)
                approved_session.approved_scope.return_value = UPLOAD_SCOPE
                approved_session.matches_issuer.return_value = True
                approved_session.can_upload.return_value = True
                approved_session.can_list_galleries.return_value = True
                approved_session.identity.return_value = mock.Mock(user_id=account)
                state: dict[str, object] = {
                    'saved': initial_mode, 'active': original_target,
                }
                selected = mock.Mock()
                entered, release = threading.Event(), threading.Event()
                vault = mock.create_autospec(
                    NativeCredentialStore, instance=True, spec_set=True,
                )

                def hold_approved_callback(_attempt: LinkingAttempt) -> str:
                    """Hold the real Apply worker after simulated browser approval.

                    Args:
                        _attempt (LinkingAttempt): Exact attempt blocked at callback.
                    Returns:
                        str: A valid approval result after the saved owner changes.
                    Raises:
                        TimeoutError: The fixture did not release its callback.
                    """
                    entered.set()
                    if not release.wait(CAPABILITY_WAIT_MS / 1000):
                        raise TimeoutError('Manage Apply callback was not released.')
                    return 'approved'

                window = self._window(folder, state, selected)
                page_before = window.tabs.currentWidget()
                try:
                    with (
                        mock.patch(
                            'uploader.photos.qt.link_management.discover_linking_capabilities',
                            return_value=frozenset({'galleries:list', 'gallery:upload'}),
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.desktop_upload_vault',
                            return_value=vault,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                            return_value=binding,
                        ),
                        mock.patch(
                            'uploader.linking.attempt.LinkingAttempt.push_request',
                            return_value=mock.Mock(
                                authorization_url=issuer + '/approval-fixture',
                            ),
                        ) as push_request,
                        mock.patch(
                            'uploader.linking.attempt.LinkingAttempt.wait_for_callback',
                            autospec=True,
                            side_effect=hold_approved_callback,
                        ) as wait_callback,
                        mock.patch(
                            'uploader.linking.attempt.LinkingAttempt.exchange_once',
                            return_value=approved_session,
                        ) as exchange,
                        mock.patch(
                            'uploader.photos.qt.link_management.read_gallery_tree',
                            return_value=(),
                        ) as read_tree,
                        mock.patch(
                            'uploader.photos.qt.link_management.webbrowser.open',
                            return_value=True,
                        ) as open_browser,
                        mock.patch(
                            'uploader.photos.qt.link_management.remember_desktop_transient_link',
                        ) as save_transient,
                        mock.patch(
                            'uploader.photos.qt.link_management.persist_browser_upload_grant',
                        ) as save_upload_grant,
                        mock.patch(
                            'uploader.photos.qt.link_management.persist_browser_scope_upgrade',
                        ) as save_scope_upgrade,
                        mock.patch(
                            'uploader.photos.qt.link_management.save_offline_binding',
                        ) as save_binding,
                        mock.patch(
                            'uploader.photos.qt.link_management.store_approved_refresh',
                        ) as save_refresh,
                        mock.patch(
                            'uploader.photos.qt.link_management.save_recent_gallery_addresses',
                        ) as save_recent,
                    ):
                        dialog = self._open_manage_link(window)
                        update = dialog.findChild(QPushButton, 'photosLinkScopeUpdate')
                        upload = dialog.findChild(QCheckBox, 'photosLinkScopeUpload')
                        assert update is not None and upload is not None
                        self.wait_for(update.isEnabled)
                        upload.click()
                        self.assertTrue(upload.isChecked())
                        update.click()
                        self.wait_for(entered.is_set)
                        self.assertTrue(open_browser.called)
                        self.assertEqual(UPLOAD_SCOPE, window.photos._attempt._scope)
                        self.assertIsNone(window.photos._session)
                        self.assertIsNone(window.photos._identity)

                        if changed == 'mode':
                            state['saved'] = ModeRecord(
                                initial_mode.profile_id, 'd' * 32,
                                initial_mode.mode, initial_mode.profile_path_hash,
                                initial_mode.issuer, initial_mode.account_id,
                                initial_mode.scope, initial_mode.gallery_id,
                            )
                        else:
                            state['active'] = changed_target
                        release.set()
                        self.wait_for(lambda: not window.photos._load.busy())

                        push_request.assert_called_once()
                        wait_callback.assert_called_once()
                        exchange.assert_not_called()
                        approved_session.identity.assert_not_called()
                        read_tree.assert_not_called()
                        save_transient.assert_not_called()
                        save_upload_grant.assert_not_called()
                        save_scope_upgrade.assert_not_called()
                        save_binding.assert_not_called()
                        save_refresh.assert_not_called()
                        save_recent.assert_not_called()
                        vault.write.assert_not_called()
                        selected.assert_not_called()
                        self.assertIsNone(window.photos._session)
                        self.assertIsNone(window.photos._identity)
                        self.assertIs(window.tabs.currentWidget(), page_before)
                        if changed == 'target':
                            self.assertIs(state['active'], changed_target)
                        else:
                            self.assertEqual('d' * 32, state['saved'].generation)
                finally:
                    release.set()
                    window.shutdown()

    def test_manage_action_preflights_stale_authority_without_dispatch(self) -> None:
        """Withdraw stale Manage actions before any authorization or mutation.

        Returns:
            None: Held preflights remain responsive and a changed mode, target,
                binding, or dialog lifetime prevents dispatch of every action.
        """
        issuer = 'https://gallery.example.test'
        account = 7
        initial_mode = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, account, ROLLING_UPLOAD_SCOPE, 31,
        )
        upload_mode = ModeRecord(
            'a' * 32, 'd' * 32, 'linked', 'c' * 64,
            issuer, account, ROLLING_UPLOAD_SCOPE, 31,
        )
        binding = OfflineBinding(issuer, account, ROLLING_UPLOAD_SCOPE)

        for action in ('apply', 'disconnect', 'forget'):
            for cancel_by in ('close', 'change'):
                with self.subTest(action=action, cancel_by=cancel_by), tempfile.TemporaryDirectory() as folder:
                    active_session = mock.Mock(spec=LinkingSession)
                    active_session.available.return_value = True
                    active_session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
                    active_session.can_list_galleries.return_value = True
                    active_session.can_upload.return_value = True
                    active_session.can_read_gallery_detail.return_value = False
                    active_session.can_create_gallery.return_value = False
                    active_session.can_change_gallery_visibility.return_value = False
                    active_session.can_read_media.return_value = False
                    original_target = LinkedUploadTarget(
                        active_session, issuer, account, 31, 'Saved target',
                    )
                    changed_session = mock.Mock(spec=LinkingSession)
                    changed_target = LinkedUploadTarget(
                        changed_session, issuer, account, 32, 'Changed target',
                    )
                    initial_saved = (
                        None if action == 'apply'
                        else initial_mode
                    )
                    initial_active = (
                        original_target if action == 'disconnect' else None
                    )
                    state: dict[str, object] = {
                        'saved': initial_saved,
                        'active': initial_active,
                        'binding': binding if action == 'forget' else None,
                    }
                    selected = mock.Mock()
                    entered, release = threading.Event(), threading.Event()
                    holding = threading.Event()

                    def read_mode() -> ModeRecord | None:
                        """Observe saved mode, holding the action's exact reread.

                        Returns:
                            ModeRecord | None: Current mode record.
                        Raises:
                            TimeoutError: The fixture did not release its barrier.
                        """
                        if (action != 'forget' and holding.is_set()
                                and not entered.is_set()):
                            entered.set()
                            if not release.wait(CAPABILITY_WAIT_MS / 1000):
                                raise TimeoutError('Manage action preflight was not released.')
                        return state['saved']

                    def read_active() -> LinkedUploadTarget | None:
                        """Return the current exact upload target.

                        Returns:
                            LinkedUploadTarget | None: Current target snapshot.
                        """
                        return state['active']

                    def read_binding(_path: Path, _issuer: str) -> OfflineBinding | None:
                        """Return the fixture's current offline-link observation.

                        Args:
                            _path (Path): Temporary profile's binding path.
                            _issuer (str): Exact selected gallery issuer.
                        Returns:
                            OfflineBinding | None: Current binding snapshot.
                        """
                        if (action == 'forget' and holding.is_set()
                                and not entered.is_set()):
                            entered.set()
                            if not release.wait(CAPABILITY_WAIT_MS / 1000):
                                raise TimeoutError(
                                    'Manage binding preflight was not released.',
                                )
                        return state['binding']

                    window = self._window(folder, state, selected)
                    connections = window.photos.connections
                    assert connections is not None
                    window.photos.connections = replace(
                        connections, saved=read_mode, active=read_active,
                    )
                    if action == 'disconnect':
                        window.photos._session = active_session
                        window.photos._identity = (issuer, account)
                    try:
                        with (
                            mock.patch(
                                'uploader.photos.qt.link_management.discover_linking_capabilities',
                                return_value=frozenset({
                                    'galleries:list', 'gallery:upload', 'offline_access',
                                }),
                            ),
                            mock.patch(
                                'uploader.photos.qt.link_management.desktop_upload_vault',
                                return_value=mock.create_autospec(
                                    NativeCredentialStore, instance=True, spec_set=True,
                                ),
                            ),
                            mock.patch(
                                'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                                side_effect=read_binding,
                            ),
                            mock.patch.object(window.photos, '_authorize') as authorize,
                            mock.patch.object(window.photos, '_run_gallery_action') as run_action,
                            mock.patch.object(window.photos, 'forget_uploads') as forget,
                            mock.patch.object(
                                window.photos, '_confirm_forget_uploads', return_value=True,
                            ) as confirm,
                            mock.patch(
                                'uploader.photos.qt.link_management.revoke_saved_gallery_grant',
                            ) as revoke,
                            mock.patch(
                                'uploader.photos.qt.link_management.forget_browser_upload_grant',
                            ) as delete,
                        ):
                            dialog = self._open_manage_link(window)
                            button_name = {
                                'apply': 'photosLinkScopeUpdate',
                                'disconnect': 'photosLinkDisconnect',
                                'forget': 'photosLinkForgetSaved',
                            }[action]
                            button = dialog.findChild(QPushButton, button_name)
                            self.assertIsNotNone(button)
                            assert button is not None
                            self.wait_for(button.isEnabled)
                            holding.set()
                            button.click()
                            self.wait_for(entered.is_set)
                            heartbeat = threading.Event()
                            QTimer.singleShot(0, heartbeat.set)
                            self.wait_for(heartbeat.is_set)
                            self.assertIs(window.photos._scope_dialog, dialog)
                            self.assertTrue(dialog.isVisible())
                            if cancel_by == 'close':
                                dialog.reject()
                            elif action == 'apply':
                                state['saved'] = upload_mode
                            elif action == 'disconnect':
                                state['active'] = changed_target
                            else:
                                state['binding'] = OfflineBinding(
                                    issuer, account, UPLOAD_SCOPE,
                                )
                            release.set()
                            if cancel_by == 'close':
                                self.wait_for(lambda: not window.photos._scope_discovery.busy())
                                self.assertIsNone(window.photos._scope_dialog)
                            else:
                                status = dialog.findChild(QLabel, 'photosLinkManagementStatus')
                                assert status is not None
                                self.wait_for(lambda: status.text() == 'Gallery connection is unavailable.')
                                self.assertTrue(dialog.isVisible())
                            authorize.assert_not_called()
                            run_action.assert_not_called()
                            forget.assert_not_called()
                            revoke.assert_not_called()
                            delete.assert_not_called()
                            confirm.assert_not_called()
                            selected.assert_not_called()
                    finally:
                        release.set()
                        window.shutdown()

    def test_manage_disconnect_and_forget_use_held_physical_owner(self) -> None:
        """Keep confirmed Manage mutations inside the protected Qt worker.

        Returns:
            None: Exact Disconnect and Forget work remains responsive while
                its real maintenance lane is held at the external provider.
                One Exit or Restart waits for the same owner.
        """
        issuer = 'https://gallery.example.test'
        account = 7
        saved = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, account, ROLLING_UPLOAD_SCOPE, 31,
        )
        binding = OfflineBinding(issuer, account, ROLLING_UPLOAD_SCOPE)

        for action in ('disconnect', 'forget'):
            with self.subTest(action=action), tempfile.TemporaryDirectory() as folder:
                session = mock.Mock(spec=LinkingSession)
                session.available.return_value = True
                session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
                session.can_list_galleries.return_value = True
                session.can_upload.return_value = True
                session.can_read_gallery_detail.return_value = False
                session.can_create_gallery.return_value = False
                session.can_change_gallery_visibility.return_value = False
                session.can_read_media.return_value = False
                target = LinkedUploadTarget(
                    session, issuer, account, 31, 'Exact selected gallery',
                )
                state: dict[str, object] = {
                    'saved': saved,
                    'active': target if action == 'disconnect' else None,
                }
                selected = mock.Mock()
                entered, release = threading.Event(), threading.Event()
                owner_threads: list[int] = []
                invocations: list[tuple[object, ...]] = []
                store = mock.create_autospec(
                    NativeCredentialStore, instance=True, spec_set=True,
                )

                def hold_revoke(
                    profile: Path, address: str, account_id: int,
                    expected_binding: OfflineBinding, vault: NativeCredentialStore,
                ) -> bool:
                    """Hold the real Disconnect worker at its revocation provider.

                    Args:
                        profile (Path): Exact temporary profile being changed.
                        address (str): Canonical issuer captured by Manage.
                        account_id (int): Live approved account owned by the link.
                        expected_binding (OfflineBinding): Captured hint.
                        vault (NativeCredentialStore): Exact credential provider.
                    Returns:
                        bool: Confirmed revocation for the exact saved binding.
                    Raises:
                        TimeoutError: The fixture did not release its provider.
                    """
                    invocations.append((
                        profile, address, account_id, expected_binding, vault,
                    ))
                    owner_threads.append(threading.get_ident())
                    entered.set()
                    if not release.wait(CAPABILITY_WAIT_MS / 1000):
                        raise TimeoutError('Disconnect provider was not released.')
                    return True

                def hold_forget(
                    profile: Path, mode: ModeRecord, *,
                    expected_binding: OfflineBinding | None = None,
                ) -> None:
                    """Hold the real Forget worker at its credential provider.

                    Args:
                        profile (Path): Exact temporary profile being changed.
                        mode (ModeRecord): Exact persisted mode confirmed in Manage.
                        expected_binding (OfflineBinding | None): Captured binding.
                    Returns:
                        None: The physical provider is released by the fixture.
                    Raises:
                        TimeoutError: The fixture did not release its provider.
                    """
                    invocations.append((profile, mode, expected_binding))
                    owner_threads.append(threading.get_ident())
                    entered.set()
                    if not release.wait(CAPABILITY_WAIT_MS / 1000):
                        raise TimeoutError('Forget provider was not released.')

                window = self._window(folder, state, selected)
                if action == 'disconnect':
                    window.photos._session = session
                    window.photos._identity = (issuer, account)
                try:
                    with (
                        mock.patch(
                            'uploader.photos.qt.link_management.discover_linking_capabilities',
                            return_value=frozenset({
                                'galleries:list', 'gallery:upload', 'offline_access',
                            }),
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.desktop_upload_vault',
                            return_value=store,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                            return_value=binding,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.revoke_saved_gallery_grant',
                            side_effect=hold_revoke,
                        ) as revoke,
                        mock.patch(
                            'uploader.photos.qt.link_management.forget_browser_upload_grant',
                            side_effect=hold_forget,
                        ) as forget,
                        mock.patch.object(
                            window.photos, '_confirm_forget_uploads', return_value=True,
                        ) as confirm,
                    ):
                        dialog = self._open_manage_link(window)
                        button_name = (
                            'photosLinkDisconnect' if action == 'disconnect'
                            else 'photosLinkForgetSaved'
                        )
                        button = dialog.findChild(QPushButton, button_name)
                        assert button is not None
                        self.wait_for(button.isEnabled)
                        button.click()
                        self.wait_for(entered.is_set)
                        heartbeat = threading.Event()
                        QTimer.singleShot(0, heartbeat.set)
                        self.wait_for(heartbeat.is_set)
                        self.assertTrue(window.photos.busy())
                        self.assertTrue(window.photos.removing_link())
                        self.assertTrue(window.operator_busy())
                        owner = window.photos.link_write_owner()
                        self.assertIsNotNone(owner)
                        assert owner is not None
                        self.assertTrue(owner.active())
                        if action == 'forget':
                            self.assertIsNone(state['active'])
                        else:
                            self.assertIs(target, state['active'])
                        self.assertNotIn(threading.get_ident(), owner_threads)
                        if action == 'disconnect':
                            revoke.assert_called_once_with(
                                Path(folder), issuer, account, binding, store,
                            )
                            forget.assert_not_called()
                            session.revoke.assert_not_called()
                        else:
                            confirm.assert_called_once_with(issuer)
                            forget.assert_called_once_with(
                                Path(folder), saved, expected_binding=binding,
                            )
                            revoke.assert_not_called()
                        if action == 'disconnect':
                            window.exit_window()
                        else:
                            window.restart()
                        self.assertFalse(window._shutdown_done)
                        self.assertTrue(owner.active())
                        release.set()
                        self.wait_for(lambda: window._shutdown_done)
                        self.assertFalse(window.photos.removing_link())
                        self.assertIs(window.photos.link_write_owner(), owner)
                        self.assertFalse(owner.active())
                        self.assertEqual(action == 'forget', window.restart_requested)
                        self.assertIs(state['saved'], saved)
                        selected.assert_not_called()
                        if action == 'disconnect':
                            self.assertIsNone(window.photos._session)
                            self.assertIs(state['active'], target)
                            session.close.assert_called_once_with()
                            session.disable_renewal.assert_called_once_with()
                        else:
                            self.assertIsNone(window.photos._session)
                            self.assertIsNone(state['active'])
                        self.assertEqual(1, len(invocations))
                finally:
                    release.set()
                    window.shutdown()

    def test_stale_active_target_refuses_scope_start(self) -> None:
        """Reject a grant submission after the shared target snapshot changes.

        Returns:
            None: The dialog remains available and no authorization or target
                writer runs against stale mode state.
        """
        state: dict[str, object] = {'saved': None, 'active': None}
        selected = mock.Mock()
        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, selected)
            with mock.patch(
                'uploader.photos.qt.link_management.discover_linking_capabilities',
                return_value=frozenset({'galleries:list', 'gallery:upload'}),
            ):
                dialog = self._open_manage_link(window)
                update = dialog.findChild(QPushButton, 'photosLinkScopeUpdate')
                self.assertIsNotNone(update)
                assert update is not None
                self.wait_for(update.isEnabled)
                state['active'] = object()
                with mock.patch.object(window.photos, '_authorize') as authorize:
                    update.click()
                    self.wait_for(lambda: not window.photos._scope_discovery.busy())
                    authorize.assert_not_called()
                self.assertTrue(dialog.isVisible())
                status = dialog.findChild(QLabel, 'photosLinkManagementStatus')
                self.assertIsNotNone(status)
                assert status is not None
                self.assertEqual('Gallery connection is unavailable.', status.text())
                selected.assert_not_called()

    def test_closing_read_only_live_grant_does_not_disconnect_it(self) -> None:
        """Keep an existing current grant unchanged when its dialog is closed.

        Returns:
            None: Granted permissions are disabled and dismissing the dialog
                does not close or replace the active Photos session.
        """
        state: dict[str, object] = {'saved': None, 'active': None}
        selected = mock.Mock()
        session = mock.Mock(spec=LinkingSession)
        session.available.return_value = True
        session.approved_scope.return_value = UPLOAD_SCOPE
        session.can_list_galleries.return_value = True
        session.can_upload.return_value = True
        session.can_read_gallery_detail.return_value = False
        session.can_create_gallery.return_value = False
        session.can_change_gallery_visibility.return_value = False
        session.can_read_media.return_value = False
        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, selected)
            window.photos._session = session
            window.photos._identity = ('https://gallery.example.test', 7)
            dialog = self._open_manage_link(window)
            upload = dialog.findChild(QCheckBox, 'photosLinkScopeUpload')
            self.assertIsNotNone(upload)
            assert upload is not None
            self.assertTrue(upload.isChecked(), 'The active upload permission is missing from the dialog.')
            self.assertFalse(upload.isEnabled(), 'The current live grant must be read-only.')
            dialog.reject()
            QApplication.processEvents()
            self.assertIs(window.photos._session, session)
            session.close.assert_not_called()
            selected.assert_not_called()

    def test_direct_saved_reapproval_withdraws_held_preflight_on_exit(self) -> None:
        """Close the real Qt window during a saved-link authority read.

        Returns:
            None: One held provider leaves Qt responsive and its late result
                cannot open a browser, write the vault or select a target.
        """
        issuer = 'https://gallery.example.test'
        saved = ModeRecord('a' * 32, 'b' * 32, 'linked', 'c' * 64,
                           issuer, 7, ROLLING_UPLOAD_SCOPE, 31)
        binding = OfflineBinding(issuer, 7, ROLLING_UPLOAD_SCOPE)
        state: dict[str, object] = {'saved': saved, 'active': None}
        entered, release = threading.Event(), threading.Event()
        heartbeat, returned = threading.Event(), threading.Event()
        readers: list[int] = []
        self.addCleanup(release.set)

        def held_hint(_path: Path, _issuer: str) -> OfflineBinding:
            """Hold the exact hint read until the original view exits.

            Args:
                _path (Path): Temporary profile's original offline link path.
                _issuer (str): Captured canonical saved issuer.
            Returns:
                OfflineBinding: Original account and upload scope.
            Raises:
                TimeoutError: The fixture did not release its held provider.
            """
            readers.append(threading.get_ident())
            entered.set()
            if not release.wait(CAPABILITY_WAIT_MS / 1000):
                raise TimeoutError('Saved-link preflight did not release.')
            returned.set()
            return binding

        with tempfile.TemporaryDirectory() as folder:
            selected, rebind = mock.Mock(), mock.Mock()
            window = self._window(folder, state, selected)
            connections = window.photos.connections
            assert connections is not None
            window.photos.connections = replace(connections, select_reapproved=rebind)
            with (
                mock.patch(
                    'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                    side_effect=held_hint,
                ),
                mock.patch('uploader.photos.qt.link_management.desktop_upload_vault'),
                mock.patch('uploader.photos.qt.link_management.LinkingAttempt') as attempt,
                mock.patch('uploader.photos.qt.link_management.webbrowser.open') as browser,
            ):
                window.photos.reapprove_uploads()
                self.wait_for(entered.is_set)
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                self.assertNotIn(threading.get_ident(), readers)
                window.exit_window()
                self.wait_for(lambda: window._shutdown_done)
                release.set()
                self.wait_for(returned.is_set)
                attempt.assert_not_called()
                browser.assert_not_called()
                selected.assert_not_called()
                rebind.assert_not_called()
                self.assertIs(saved, state['saved'])

    def test_direct_saved_reapproval_fences_late_target_and_waits_for_write(self) -> None:
        """Keep exact saved-link authority across browser reply and vault write.

        Returns:
            None: A changed target prevents exchange and persistence. Exit
                during an admitted write waits for the exact original rebind.
                Successful reapproval retains an independently browsed gallery.
        """
        issuer = 'https://gallery.example.test'
        account, gallery = 7, 31  # Existing fixture Admin and gallery identities.
        saved = ModeRecord('a' * 32, 'b' * 32, 'linked', 'c' * 64,
                           issuer, account, ROLLING_UPLOAD_SCOPE, gallery)
        binding = OfflineBinding(issuer, account, ROLLING_UPLOAD_SCOPE)
        for scenario in ('late-target', 'write-exit', 'keep-view'):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as folder:
                previous = mock.Mock(spec=LinkingSession)
                previous.available.return_value = True
                previous.approved_scope.return_value = saved.scope
                old_target = LinkedUploadTarget(previous, issuer, account, gallery, 'Original')
                new_session = mock.Mock(spec=LinkingSession)
                new_session.available.return_value = True
                new_session.can_upload.return_value = True
                new_session.can_list_galleries.return_value = True
                new_session.matches_issuer.return_value = True
                new_session.approved_scope.return_value = saved.scope
                new_session.identity.return_value.user_id = account
                new_target = LinkedUploadTarget(new_session, issuer, account, gallery, 'Original')
                state: dict[str, object] = {'saved': saved, 'active': old_target}
                selected = mock.Mock()
                rebind = mock.Mock(side_effect=lambda *_args: state.update(active=new_target))
                window = self._window(folder, state, selected)
                window.photos._session = previous
                window.photos._identity = issuer, account
                gallery_in_view = gallery + 1
                window.photos._gallery_id = gallery_in_view
                before_page = window.tabs.currentWidget()
                connections = window.photos.connections
                assert connections is not None
                window.photos.connections = replace(connections, select_reapproved=rebind)
                entered, release = threading.Event(), threading.Event()
                attempt = mock.Mock(spec=LinkingAttempt)
                attempt.push_request.return_value.authorization_url = issuer + '/fixture-consent'
                attempt.requests_offline_access.return_value = True
                attempt.exchange_offline_once.return_value = (
                    new_session, 'fixture-refresh', SYNTHETIC_REFRESH_LIFETIME,
                )

                def hold_effect() -> None:
                    """Hold the current synthetic browser or vault boundary.

                    Returns:
                        None: Releases when the native heartbeat and assertions finish.
                    Raises:
                        TimeoutError: The fixture did not release the boundary.
                    """
                    entered.set()
                    if not release.wait(CAPABILITY_WAIT_MS / 1000):
                        raise TimeoutError('Direct saved-link reapproval did not release.')

                def approved_callback() -> str:
                    """Return simulated explicit approval for the captured exact scope.

                    Returns:
                        str: Approved after any held browser fixture returns.
                    """
                    if scenario == 'late-target':
                        hold_effect()
                    return 'approved'

                attempt.wait_for_callback.side_effect = approved_callback
                try:
                    with (
                        mock.patch(
                            'uploader.photos.qt.link_management.desktop_upload_vault',
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                            return_value=binding,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.LinkingAttempt',
                            return_value=attempt,
                        ) as create_attempt,
                        mock.patch(
                            'uploader.photos.qt.link_management.webbrowser.open',
                            return_value=True,
                        ) as browser,
                        mock.patch(
                            'uploader.photos.qt.link_management.verify_linked_upload_target',
                            return_value=new_target,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.read_gallery_tree',
                            return_value=(),
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.persist_browser_upload_grant',
                            side_effect=lambda *args, **kwargs: hold_effect(),
                        ) as persist,
                    ):
                        window.photos.reapprove_uploads()
                        self.wait_for(entered.is_set)
                        heartbeat = threading.Event()
                        QTimer.singleShot(0, heartbeat.set)
                        self.wait_for(heartbeat.is_set)
                        self.assertIs(window.tabs.currentWidget(), before_page)
                        self.assertIs(window.photos._session, previous)
                        create_attempt.assert_called_once_with(issuer, scope=saved.scope)
                        browser.assert_called_once()
                        if scenario == 'late-target':
                            state['active'] = replace(old_target, gallery_id=gallery + 1)
                        elif scenario == 'write-exit':
                            owner = window.photos.link_write_owner()
                            assert owner is not None
                            self.assertTrue(owner.active())
                            window.exit_window()
                            self.assertFalse(window._shutdown_done)
                            self.assertTrue(owner.active())
                        release.set()
                        if scenario == 'late-target':
                            self.wait_for(lambda: not window.photos._load.busy())
                            attempt.exchange_offline_once.assert_not_called()
                            persist.assert_not_called()
                            rebind.assert_not_called()
                            self.assertIs(window.photos._session, previous)
                        elif scenario == 'write-exit':
                            self.wait_for(lambda: window._shutdown_done)
                            persist.assert_called_once()
                            rebind.assert_called_once_with(new_target, saved, old_target, binding)
                        else:
                            self.wait_for(lambda: not window.photos._load.busy())
                            persist.assert_called_once()
                            rebind.assert_called_once_with(new_target, saved, old_target, binding)
                            self.assertIs(window.tabs.currentWidget(), before_page)
                            self.assertIs(window.photos._session, previous)
                            self.assertEqual(gallery_in_view, window.photos._gallery_id)
                            previous.close.assert_not_called()
                        new_session.close.assert_not_called()
                        selected.assert_not_called()
                        self.assertIs(saved, state['saved'])
                finally:
                    release.set()
                    window.shutdown()

    def test_scoped_reconnect_checks_saved_authority_off_gui(self) -> None:
        """Keep the explicit reconnect click responsive through exact reread.

        Returns:
            None: One held binding check leaves Qt responsive and hands the same
                saved mode to the existing authoritative restore owner.
        """
        issuer = 'https://gallery.example.test'
        saved = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, 7, ROLLING_UPLOAD_SCOPE, 31,
        )
        binding = OfflineBinding(issuer, 7, ROLLING_UPLOAD_SCOPE)
        state: dict[str, object] = {'saved': saved, 'active': None}
        selected = mock.Mock()
        entered, release = threading.Event(), threading.Event()
        readers: list[int] = []
        mode_readers: list[int] = []
        active_readers: list[int] = []
        binding_reads = 0

        def read_binding(_path: Path, _issuer: str) -> OfflineBinding:
            """Hold the explicit reconnect's exact saved binding reread.

            Args:
                _path (Path): The isolated profile's offline hint path.
                _issuer (str): Canonical linking installation.
            Returns:
                OfflineBinding: Unchanged captured offline scope.
            Raises:
                TimeoutError: The fixture did not release its barrier.
            """
            nonlocal binding_reads
            binding_reads += 1
            readers.append(threading.get_ident())
            if binding_reads == 2:
                entered.set()
                if not release.wait(CAPABILITY_WAIT_MS / 1000):
                    raise TimeoutError('Reconnect binding check was not released.')
            return binding

        def read_mode() -> ModeRecord:
            """Return the unchanged selected mode and record its thread.

            Returns:
                ModeRecord: Current saved linked mode.
            """
            mode_readers.append(threading.get_ident())
            return saved

        def read_active() -> LinkedUploadTarget | None:
            """Return the exact absent live target on its worker thread.

            Returns:
                LinkedUploadTarget | None: No live target is selected.
            """
            active_readers.append(threading.get_ident())
            return None

        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, selected)
            connections = window.photos.connections
            assert connections is not None
            window.photos.connections = replace(
                connections, saved=read_mode, active=read_active,
            )
            vault = mock.create_autospec(
                NativeCredentialStore, instance=True, spec_set=True,
            )
            try:
                with (
                    mock.patch(
                        'uploader.photos.qt.link_management.desktop_upload_vault',
                        return_value=vault,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                        side_effect=read_binding,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.discover_linking_capabilities',
                        return_value=frozenset({'galleries:list'}),
                    ),
                ):
                    dialog = self._open_manage_link(window)
                    reconnect = dialog.findChild(QPushButton, 'photosLinkReconnectSaved')
                    self.assertIsNotNone(reconnect)
                    assert reconnect is not None
                    self.wait_for(reconnect.isEnabled)
                    with mock.patch.object(window.photos, '_authorize') as authorize:
                        reconnect.click()
                        self.wait_for(entered.is_set)
                        self.assertFalse(authorize.called)
                        heartbeat = threading.Event()
                        QTimer.singleShot(0, heartbeat.set)
                        self.wait_for(heartbeat.is_set)
                        self.assertEqual(2, binding_reads)
                        self.assertFalse(reconnect.isEnabled())
                        reconnect.click()
                        release.set()
                        self.wait_for(lambda: authorize.called)
                        authorize.assert_called_once_with(True, saved)
                        self.assertIsNone(window.photos._scope_dialog)
                        self.assertEqual(2, binding_reads)
                        self.assertTrue(readers)
                        self.assertTrue(mode_readers)
                        self.assertTrue(active_readers)
                        main_thread = threading.get_ident()
                        self.assertTrue(all(
                            reader != threading.get_ident() for reader in readers
                        ))
                        self.assertNotIn(main_thread, mode_readers)
                        self.assertNotIn(main_thread, active_readers)
                    selected.assert_not_called()
            finally:
                release.set()

    def test_scoped_reconnect_refuses_binding_changed_during_check(self) -> None:
        """Keep a changed offline hint from starting a stale reconnect.

        Returns:
            None: A changed binding leaves the scoped dialog open without consent
                or upload-target publication.
        """
        issuer = 'https://gallery.example.test'
        saved = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, 7, ROLLING_UPLOAD_SCOPE, 31,
        )
        binding = OfflineBinding(issuer, 7, ROLLING_UPLOAD_SCOPE)
        state: dict[str, object] = {'saved': saved, 'active': None}
        selected = mock.Mock()
        entered, release = threading.Event(), threading.Event()
        reads = 0
        mode_readers: list[int] = []
        active_readers: list[int] = []

        def changed_binding(_path: Path, _issuer: str) -> OfflineBinding | None:
            """Return the captured hint then a different current observation.

            Args:
                _path (Path): The isolated profile's offline hint path.
                _issuer (str): Canonical linking installation.
            Returns:
                OfflineBinding | None: Original setup snapshot, then absence.
            Raises:
                TimeoutError: The fixture did not release its barrier.
            """
            nonlocal reads
            reads += 1
            if reads == 2:
                entered.set()
                if not release.wait(CAPABILITY_WAIT_MS / 1000):
                    raise TimeoutError('Stale reconnect check was not released.')
                return None
            return binding

        def read_mode() -> ModeRecord:
            """Return the unchanged selected mode and record its thread.

            Returns:
                ModeRecord: Current saved linked mode.
            """
            mode_readers.append(threading.get_ident())
            return saved

        def read_active() -> LinkedUploadTarget | None:
            """Return the unchanged absent target and record its thread.

            Returns:
                LinkedUploadTarget | None: No live target is selected.
            """
            active_readers.append(threading.get_ident())
            return None

        with tempfile.TemporaryDirectory() as folder:
            window = self._window(folder, state, selected)
            connections = window.photos.connections
            assert connections is not None
            window.photos.connections = replace(
                connections, saved=read_mode, active=read_active,
            )
            vault = mock.create_autospec(
                NativeCredentialStore, instance=True, spec_set=True,
            )
            try:
                with (
                    mock.patch(
                        'uploader.photos.qt.link_management.desktop_upload_vault',
                        return_value=vault,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                        side_effect=changed_binding,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.discover_linking_capabilities',
                        return_value=frozenset({'galleries:list'}),
                    ),
                ):
                    dialog = self._open_manage_link(window)
                    reconnect = dialog.findChild(QPushButton, 'photosLinkReconnectSaved')
                    assert reconnect is not None
                    self.wait_for(reconnect.isEnabled)
                    with mock.patch.object(window.photos, '_authorize') as authorize:
                        reconnect.click()
                        self.wait_for(entered.is_set)
                        release.set()
                        self.wait_for(lambda: not window.photos._scope_discovery.busy())
                        self.assertTrue(dialog.isVisible())
                        authorize.assert_not_called()
                        selected.assert_not_called()
                        status = dialog.findChild(QLabel, 'photosLinkManagementStatus')
                        assert status is not None
                        self.assertEqual('Gallery connection is unavailable.', status.text())
                        main_thread = threading.get_ident()
                        self.assertTrue(mode_readers)
                        self.assertTrue(active_readers)
                        self.assertNotIn(main_thread, mode_readers)
                        self.assertNotIn(main_thread, active_readers)
            finally:
                release.set()

    def test_permission_captions_are_localized_in_every_desktop_language(self) -> None:
        """Open the native Settings grant editor under each registered language.

        Returns:
            None: Window title and visible permission controls use the catalogue
                of the current native frontend without choosing an upload target.
        """
        self.addCleanup(configure_language, current_language())
        for language in LANGUAGE_NAMES:
            with self.subTest(language=language), tempfile.TemporaryDirectory() as folder:
                configure_language(language)
                selected = mock.Mock()
                window = self._window(
                    folder, {'saved': None, 'active': None}, selected, language=language,
                )
                try:
                    with mock.patch(
                        'uploader.photos.qt.link_management.discover_linking_capabilities',
                        return_value=frozenset({'galleries:list', 'gallery:upload'}),
                    ):
                        dialog = self._open_manage_link(window)
                        upload = dialog.findChild(QCheckBox, 'photosLinkScopeUpload')
                        update = dialog.findChild(QPushButton, 'photosLinkScopeUpdate')
                        assert upload is not None and update is not None
                        self.wait_for(update.isEnabled)
                        self.assertEqual(gettext('Manage link'), dialog.windowTitle())
                        self.assertEqual(gettext('Allow gallery uploads'), upload.text())
                        self.assertEqual(tr(language, 'linking_start'), update.text())
                        self.assertTrue(upload.isVisibleTo(dialog))
                        self.assertTrue(update.isVisibleTo(dialog))
                        if language != 'en':
                            self.assertNotEqual('Manage link', dialog.windowTitle())
                        dialog.reject()
                        selected.assert_not_called()
                finally:
                    window.exit_window()
                    self.wait_for(lambda: window._shutdown_done)
                    layout_thread = window._layout_writer._thread
                    if layout_thread is not None:
                        self.wait_for(lambda: not layout_thread.is_alive())
                    activity = window._activity_writer
                    if activity is not None:
                        self.wait_for(lambda: activity.poll_close() is not None)
