# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_tk_linked_selection.py
# Module Type: Tk linked-selection regression tests
# Purpose: Keep verified gallery mode publication off the Tk event owner.
# Responsibilities:
#   - Verify the Settings worker retains exact target and current-view authority.
#   - Hold publication while proving caller progress and stale-view refusal.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise the Tk Settings owner used for explicit linked-gallery selection."""

import queue
import threading
import unittest
from types import SimpleNamespace
from typing import Callable
from unittest import mock

from uploader import linking
from uploader.linking.ui.manager import LinkingManager
from uploader.linked_upload import LinkedUploadTarget
from uploader.mode_coordinator import GuiModeOwner, ModeCoordinatorError
from uploader.watcher import state as watcher_state
from uploader.watcher.ui.photos_connection import PhotosConnectionMixin
from uploader.watcher.ui.settings.preferences import WatcherPreferencesMixin

# Purpose: Bound held Settings worker synchronization in this owner fixture.
# Type: float. Units: seconds. Scope: one linked-selection test phase.
# Consumers: TkLinkedSelectionTests. Rationale: A timeout detects a stalled
# event owner without adding a wall-clock sleep to the fixture.
LINKED_SELECTION_FIXTURE_WAIT_SECONDS = 3.0


class HeldSelectionModeOwner:
    """Block one mode selection and compare its captured current view."""

    def __init__(self) -> None:
        """Prepare two explicit worker barriers and one owner-issued view.

        Returns:
            None: No mode file, vault or UI toolkit is opened.
        """
        self.current_view = SimpleNamespace(state='legacy')
        self.entered = threading.Event()
        self.release = threading.Event()
        self.selected: LinkedUploadTarget | None = None

    def presentation_view(self) -> SimpleNamespace:
        """Return the immutable mode identity the caller can capture without I/O.

        Returns:
            SimpleNamespace: Current owner view identity for the fixture.
        """
        return self.current_view

    def select_linked(
        self, target: LinkedUploadTarget, *, expected_current: SimpleNamespace,
    ) -> None:
        """Hold the write lane, then reject a view changed before commit.

        Args:
            target (LinkedUploadTarget): Exact verified gallery selected by UI.
            expected_current (SimpleNamespace): View captured before worker entry.
        Returns:
            None: Stores the target only when the captured view still owns mode.
        Raises:
            ModeCoordinatorError: The current mode changed before publication.
            TimeoutError: The deterministic test did not release its write lane.
        """
        self.entered.set()
        if not self.release.wait(LINKED_SELECTION_FIXTURE_WAIT_SECONDS):
            raise TimeoutError('Linked selection owner was not released.')
        if self.current_view is not expected_current:
            raise ModeCoordinatorError('Upload mode changed before selection.')
        self.selected = target
        self.current_view = SimpleNamespace(state='linked_active')


class TkLinkedSelectionTests(unittest.TestCase):
    """Keep the explicit linked-selection commit off the UI event callback."""

    def setUp(self) -> None:
        """Build a widget-free composition of the real Settings and Photos owners.

        Returns:
            None: The physical Settings worker and event result path remain real.
        """
        self.host = object.__new__(SettingsSelectionHost)
        self.host.config = watcher_state.WatcherConfig()
        self.host.config_store = mock.Mock()
        self.host.mode_owner = HeldSelectionModeOwner()
        self.host.events = queue.Queue()
        self.host.updates = SimpleNamespace(blocked=lambda: False)
        self.host.api_key_revoke_running = False
        self.host._settings_save_pending = False
        self.host._settings_save_generation = 0
        self.host._settings_save_callbacks = (None, None)
        self.host._ordinary_restart_closing = False
        self.host._update_resume_generation = 0
        self.host._watcher_reset_running = False
        self.host._watcher_profile_invalid = False
        self.host._watcher_profile = None
        self.host.linked_workspace_ready = lambda: True
        self.host.linked_target_change_refusal = mock.Mock(return_value=None)
        self.cancelled = threading.Event()
        self.result: list[str | None] = []
        self.session = mock.Mock(spec=linking.LinkingSession)
        self.session.available.return_value = True
        self.session.can_upload.return_value = True
        self.session.matches_issuer.return_value = True
        self.session.approved_scope.return_value = linking.UPLOAD_SCOPE
        self.target = LinkedUploadTarget(
            self.session, 'https://gallery.example', 7, 42, 'Selected',
        )
        self.addCleanup(self.host.mode_owner.release.set)


class SettingsSelectionHost(PhotosConnectionMixin, WatcherPreferencesMixin):
    """Compose the two real owners needed by the Settings command fixture."""


class TkLinkedSelectionWorkerTests(TkLinkedSelectionTests):
    """Verify held publication, event-loop progress and stale-owner refusal."""

    def test_settings_worker_holds_exact_selection_and_rejects_stale_view(self) -> None:
        """Keep the event owner responsive and refuse a stale captured view.

        Returns:
            None: The real Settings result callback runs only after the held
                physical owner completes and reports an exact authority result.
        """
        guard_threads: list[threading.Thread] = []
        ui_thread = threading.current_thread()

        def verify_retained_work(
            binding: str, *, linked_selection_owner: threading.Event,
        ) -> None:
            """Record which owner checks the original retained work before publication.

            Args:
                binding (str): Exact prospective upload binding.
                linked_selection_owner (threading.Event): Exact cancellation
                    token of the admitted command.
            Returns:
                None: The fixture allows publication after validating the owner.
            """
            self.assertEqual(self.target.binding(), binding)
            self.assertIs(
                self.host._linked_target_selection_owner, linked_selection_owner,
            )
            guard_threads.append(threading.current_thread())

        self.host.linked_target_change_refusal.side_effect = verify_retained_work
        admitted = self.host.start_linked_target_selection(
            self.target, linking.UPLOAD_SCOPE, self.cancelled, self.result.append,
        )
        self.assertTrue(admitted)
        owner = self.host.mode_owner
        self.assertTrue(owner.entered.wait(LINKED_SELECTION_FIXTURE_WAIT_SECONDS))
        self.assertEqual(1, len(guard_threads))
        self.assertIsNot(ui_thread, guard_threads[0])
        self.assertTrue(self.host._settings_save_pending)
        self.assertEqual([], self.result)

        # Progress on the calling/UI thread remains possible while mode I/O waits.
        heartbeat = 0
        heartbeat += 1
        self.assertEqual(1, heartbeat)
        stale = SimpleNamespace(state='linked_active')
        owner.current_view = stale
        owner.release.set()

        payload = self.host.events.get(timeout=LINKED_SELECTION_FIXTURE_WAIT_SECONDS)
        self.host.finish_settings_save(payload['payload'])
        self.assertEqual(1, len(self.result))
        self.assertIn('unconfirmed', (self.result[0] or '').lower())
        self.assertIsNone(owner.selected)
        self.assertFalse(self.host._linked_target_selection_pending)


class HeldPickerSelection:
    """Retain the result continuation until the fixture releases the owner."""

    def __init__(self) -> None:
        """Initialize an empty result slot.

        Returns:
            None: No manager or thread is started.
        """
        self.callback: Callable[[str | None], None] | None = None

    def __call__(
        self, _target: LinkedUploadTarget, _scope: str,
        _cancelled: threading.Event, on_result: Callable[[str | None], None],
    ) -> bool:
        """Hold the explicit target result until the simulated write settles.

        Args:
            _target (LinkedUploadTarget): Captured target, unused by this gate.
            _scope (str): Captured scope, unused by this gate.
            _cancelled (threading.Event): Original selection lifetime.
            on_result (Callable[[str | None], None]): Tk result continuation.
        Returns:
            bool: True while the explicit target remains pending.
        """
        self.callback = on_result
        return True


class TkPickerSelectionOwnerTests(unittest.TestCase):
    """Keep the verified Tk choice pending until the Settings result returns."""

    def _manager(self, *, selection: HeldPickerSelection) -> tuple[
        LinkingManager, LinkedUploadTarget, linking.LinkedGallery,
    ]:
        """Build a widget-free picker owner for the exact selection callback.

        Args:
            selection (HeldPickerSelection): Deterministic Settings result gate.
        Returns:
            tuple[LinkingManager, LinkedUploadTarget, LinkedGallery]:
                Prepared manager, target and exact current server row.
        """
        manager = object.__new__(LinkingManager)
        session = mock.Mock(spec=linking.LinkingSession)
        session.can_upload.return_value = True
        session.matches_issuer.return_value = True
        session.approved_scope.return_value = linking.UPLOAD_SCOPE
        session.available.return_value = True
        issuer = 'https://gallery.example'
        gallery = linking.LinkedGallery(42, None, 'Selected')
        target = LinkedUploadTarget(session, issuer, 7, 42, 'Selected')
        manager._session = session
        manager._session_issuer = manager._current_issuer = issuer
        manager._session_user_id = 7
        manager._gallery_page = linking.LinkedGalleryPage((gallery,), None)
        manager._gallery_choice = mock.Mock()
        manager._gallery_choice.current.return_value = 0
        manager._gallery_cancel = threading.Event()
        manager._gallery_status = mock.Mock()
        manager._active_upload_target = None
        manager._selected_gallery = None
        manager._target_refusal = mock.Mock(return_value=None)
        manager._start_linked_target_selection = selection
        manager._commit_linked_target = mock.Mock(return_value=True)
        manager._notify_target_changed = mock.Mock()
        manager._shutting_down = False
        manager._window = None
        manager._owner = object()
        manager._cancel = threading.Event()
        manager._attempt = None
        manager._create_dispatch = None
        manager._handoff = None
        manager._abandon_link_attempt = mock.Mock()
        manager._cancel_gallery_search = mock.Mock()
        return manager, target, gallery

    @mock.patch('uploader.linking.ui.dialog.LINKING_UPLOAD_TARGET_READY', True)
    def test_picker_publishes_only_after_successful_owner_result(self) -> None:
        """Apply the still-current target after its owner confirms publication.

        Returns:
            None: No second click or synchronous commit is needed after the
                Settings owner reports success for the exact selected row.
        """
        selection = HeldPickerSelection()
        manager, target, gallery = self._manager(selection=selection)
        self.assertFalse(manager._apply_verified_upload_target(
            target, target.session, target.issuer, target.user_id, gallery,
            linking.UPLOAD_SCOPE, manager._gallery_cancel,
        ))
        self.assertIsNone(manager._active_upload_target)
        manager._target_refusal.assert_not_called()
        assert selection.callback is not None
        selection.callback(None)
        self.assertIs(manager._active_upload_target, target)
        self.assertIs(manager._selected_gallery, gallery)
        manager._notify_target_changed.assert_called_once()
        manager._commit_linked_target.assert_not_called()

    @mock.patch('uploader.linking.ui.dialog.LINKING_UPLOAD_TARGET_READY', True)
    def test_picker_choice_waits_for_owner_and_discards_stale_result(self) -> None:
        """Hold a choice, retain a close request, then reject stale UI state.

        Returns:
            None: Settings owns the operation until completion; stale UI state
                cannot republish the target or bypass the readback result.
        """
        selection = HeldPickerSelection()
        manager, target, gallery = self._manager(selection=selection)
        cancelled = manager._gallery_cancel
        self.assertFalse(manager._apply_verified_upload_target(
            target, target.session, target.issuer, target.user_id, gallery,
            linking.UPLOAD_SCOPE, cancelled,
        ))
        self.assertIsNone(manager._active_upload_target)
        self.assertIsNotNone(selection.callback)
        self.assertIsNotNone(manager._linked_target_selection_owner)
        manager._close_window()
        self.assertFalse(cancelled.is_set())

        # A newer row invalidates presentation while the persistent owner is held.
        manager._gallery_page = linking.LinkedGalleryPage(
            (linking.LinkedGallery(43, None, 'New row'),), None,
        )
        assert selection.callback is not None
        selection.callback(None)
        self.assertIsNone(manager._active_upload_target)
        self.assertIsNone(manager._selected_gallery)
        self.assertIn('unconfirmed', manager._gallery_status.set.call_args.args[0])
        self.assertTrue(cancelled.is_set())
        manager._commit_linked_target.assert_not_called()


class GuiModeOwnerExpectedViewTests(unittest.TestCase):
    """Keep captured-current fencing separate from same-target recovery rules."""

    def test_explicit_target_rejects_a_replaced_expected_current_view(self) -> None:
        """Reject stale current-view identity before entering the coordinator.

        Returns:
            None: Explicit target choice remains admissible only for its captured
                mode generation, without applying same-target recovery matching.
        """
        owner = object.__new__(GuiModeOwner)
        owner._lock = threading.RLock()
        owner._coordinator = mock.Mock()
        owner._view = SimpleNamespace(state='legacy')
        target = mock.Mock(spec=LinkedUploadTarget)
        with self.assertRaises(ModeCoordinatorError):
            owner.select_linked(target, expected_current=SimpleNamespace(state='legacy'))
        owner._coordinator.select_linked.assert_not_called()
