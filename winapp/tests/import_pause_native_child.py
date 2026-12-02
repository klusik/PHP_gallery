# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/import_pause_native_child.py
# Module Type: Isolated native Import restart fixture
# Purpose: Exercise persistent Import pause in one real native window per process.
# Responsibilities: Drive Pause, ordinary restart and explicit Resume while
#   the shared accepted-work owner retains source, order and receipt evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Run one native phase of the Import pause qualification."""

from contextlib import ExitStack
import errno
import hashlib
import json
import logging
import os
from pathlib import Path
import sys
from threading import Event, enumerate as enumerate_threads
import time
from types import SimpleNamespace
from typing import Callable
from unittest import mock

from uploader import http_transport, ui_shell
from uploader import thumbnail_batch_preference
from uploader.config import THUMBNAIL_BATCH_CHOICES, load_thumbnail_batch_size
from uploader.flight_jobs import ImportBindings, connection_binding
from uploader.gui_backend_profile import inspect_gui_profile_work
from uploader.import_commands import import_approval
from uploader.localization import gettext
from uploader.mode_admission import ModeView
from uploader.mode_coordinator import GuiModeOwner
from uploader.models import ImportJob, JsonValue
from uploader.state_store import JobStateStore
from uploader.ui_layout import AsyncLayoutWriter, ViewLayoutState
from uploader.watcher import runtime, state as watcher_state
from uploader.watcher import queue as watcher_queue
from uploader.watcher.queue import WatchQueueItem, WatchQueueStore
from uploader.watcher.workers import watcher as watcher_worker

if sys.argv[1:2] == ['tk']:
    from uploader.watcher.ui import app as watcher_app
elif sys.argv[1:2] == ['qt']:
    from PySide6.QtCore import QEvent, QThreadPool, QTimer
    from PySide6.QtWidgets import QApplication, QDialog, QMessageBox
    from uploader import support_report
    from uploader.launcher import desktop_import_actions
    from uploader.qt_application import QtWindow
    from uploader.qt_import import PreparedImport

if sys.argv[1:3] == ['qt', 'endurance']:
    from qt_import_endurance_child_fixture import run_qt_endurance

# Purpose: Bound both native phases and their synthetic in-flight response.
# Type: float. Units: seconds. Scope: one isolated Import stage.
# Consumers: ImportPauseScene and its native drivers. Rationale: 18 seconds
# covers cold native display and durable readback within the parent deadline.
IMPORT_PAUSE_STAGE_SECONDS = 18.0
# Purpose: Yield between simulated event-loop observations without busy spinning.
# Type: float. Units: seconds. Scope: native Import fixture pump.
# Consumers: ImportPauseScene.observe. Rationale: 10 ms services native timers
# without introducing fixed delays into the actual test checkpoints.
IMPORT_PAUSE_POLL_SECONDS = 0.01
# Purpose: Observe independent event turns before authorizing a saved Resume.
# Type: int. Units: callbacks. Scope: one idle paused window.
# Consumers: ImportPauseScene.exercise. Rationale: Two turns distinguish real
# event delivery from an immediate read of the startup label.
IMPORT_PAUSE_IDLE_TURNS = 2
# Purpose: Add a real changed layout for the final native close sample.
# Type: tuple[int, int]. Units: client pixels. Scope: one isolated native window.
# Consumers: run_tk and run_qt. Rationale: A 968 by 570 window fits the hosted
# desktop and differs from the app's initial placement in both toolkits.
IMPORT_CLOSE_LAYOUT_SIZE = (968, 570)
# Purpose: Keep two independent sharing refusals in one user's preference command.
# Type: int. Units: failed writes. Scope: one isolated native Tk or Qt fixture.
# Consumers: ImportPauseScene.exercise_batch_preference.
# Rationale: Two failures exercise the shared bounded backoff before exact save.
IMPORT_BATCH_PREFERENCE_REFUSALS = 2
# Purpose: Exercise repeated navigation after the accepted Import completes.
# Type: int. Units: page-navigation cycles. Scope: one resumed native window.
# Consumers: ImportPauseScene.exercise_navigation_endurance. Rationale: Six
# full cycles compare retained toolkit owners after warm-up without a long burn.
IMPORT_ENDURANCE_CYCLES = 6
# Purpose: Let page selection and scheduled callbacks reach a stable checkpoint.
# Type: int. Units: event-loop turns. Scope: one endurance sample.
# Consumers: ImportPauseScene.exercise_navigation_endurance. Rationale: Two
# observed turns drain immediate projections while preserving real UI dispatch.
IMPORT_ENDURANCE_SETTLE_TURNS = 2
# Purpose: Age the concurrent Qt storage and Import response observation.
# Type: int. Units: seconds per virtual day. Scope: cached Import Support.
# Consumers: run_qt.observe_held_preference. Rationale: Daily samples prove
# the live-owner diagnostic remains meaningful beyond short retry intervals.
IMPORT_DUAL_HOLD_DAY_SECONDS = 24 * 60 * 60
# Purpose: Limit fixture inventory retries to two identical safe observations.
# Type: int. Units: failed requests. Scope: third source in one Qt resumed Import.
# Consumers: ImportPauseScene.inventory_request and run_qt.
# Rationale: Two failures prove repeated recovery without extending the native stage.
IMPORT_INVENTORY_RETRY_FAILURES = 2
# Purpose: Make durable pre-send network retries observable inside the native deadline.
# Type: tuple[float, float]. Units: seconds. Scope: fixture FIFO inventory backoff.
# Consumers: WatchQueueStore.defer during the resumed Qt Import.
# Rationale: Subsecond waits retain the real retry owner while avoiding a long test delay.
IMPORT_INVENTORY_RETRY_SECONDS = (0.05, 0.1)


class ImportPauseScene:
    """Share one real accepted profile and deterministic transport boundaries."""

    def __init__(self, profile: Path, phase: str) -> None:
        """Load the exact accepted job for one fresh native process.

        Args:
            profile (Path): Temporary profile solely owned by the parent test.
            phase (str): Active pause, restarted resume, or initial endurance run.
        Returns:
            None: Prepares one synthetic mode owner and isolated response barriers.
        Raises:
            AssertionError: The fixture lacks exactly one seeded job.
        """
        self.profile = profile
        self.phase = phase
        self.config_store = watcher_state.ConfigStore(profile / 'config.json')
        self.config = self.config_store.load()
        self.jobs = JobStateStore(profile / 'upload_state.json')
        jobs = self.jobs.inspect_jobs_for_target_change()
        if len(jobs) != 1:
            raise AssertionError('The fixture must have one exact import job.')
        self.job = jobs[0]
        self.binding = connection_binding(
            http_transport.normalize_upload_url(self.config.gallery_url),
            self.config.api_key,
        )
        self.journal_path = profile / 'import-queues' / self.job.id / 'watch-drain.json'
        self.mode = mock.MagicMock(spec=GuiModeOwner)
        view = ModeView('legacy_unmigrated', None)
        self.mode.view.return_value = view
        self.mode.presentation_view.return_value = view
        ticket = self.mode.acquire.return_value
        ticket.__enter__.return_value = ticket
        ticket.__exit__.return_value = False
        self.transmitting = Event()
        self.release = Event()
        self.hold_resumed_transfer = False
        self.sent: list[dict[str, JsonValue]] = []
        self.prompts: list[str] = []
        self.inventory_flaps_enabled = False
        self.inventory_target_attempts = 0
        self.inventory_target_failures = 0
        self.inventory_attempt_started = [Event() for _ in range(
            IMPORT_INVENTORY_RETRY_FAILURES,
        )]
        self.inventory_attempt_release = [Event() for _ in range(
            IMPORT_INVENTORY_RETRY_FAILURES,
        )]
        self.inventory_retry_persisted = [Event() for _ in range(
            IMPORT_INVENTORY_RETRY_FAILURES,
        )]
        self.inventory_retry_release = [Event() for _ in range(
            IMPORT_INVENTORY_RETRY_FAILURES,
        )]
        self.inventory_retry_checkpoint: dict[str, JsonValue] = {}
        self.deadline = time.monotonic() + IMPORT_PAUSE_STAGE_SECONDS

    def saved(self) -> ImportJob:
        """Observe the accepted ledger independently of the visible status.

        Returns:
            ImportJob: The original durable row observed in this stage.
        Raises:
            AssertionError: The original job disappeared.
        """
        job = self.jobs.get_job(self.job.id)
        if job is None:
            raise AssertionError('The accepted Import row disappeared.')
        return job

    def transfer(
        self, endpoint: str, api_key: str, source: Path, _thumbnails: bool,
        *, before_dispatch: Callable[[], None], **_prepared: object,
    ) -> dict[str, JsonValue]:
        """Hold pause/resume transfers and allow endurance transfers to settle.

        Args:
            endpoint (str): Exact selected legacy upload route.
            api_key (str): Private fixture legacy credential.
            source (Path): Original accepted source owned by the FIFO.
            _thumbnails (bool): Existing server-derivative setting.
            before_dispatch (Callable[[], None]): Real durable attempt checkpoint.
            **_prepared (object{}): Multipart and timeout settings already admitted.
        Returns:
            dict[str, JsonValue]: A single successful synthetic upload response.
        Raises:
            AssertionError: Another target or source attempted to dispatch.
            TimeoutError: The window did not release the held response.
        """
        if (connection_binding(endpoint, api_key) != self.binding
                or source not in {Path(item.path) for item in self.job.items}):
            raise AssertionError('The import attempted to use another source or target.')
        before_dispatch()
        self.sent.append({
            'file': source.name, 'sha256': hashlib.sha256(source.read_bytes()).hexdigest(),
        })
        if (self.phase == 'pause' or self.hold_resumed_transfer) and not self.transmitting.is_set():
            self.transmitting.set()
            if not self.release.wait(IMPORT_PAUSE_STAGE_SECONDS):
                raise TimeoutError('The held Import response was never released.')
        return {'ok': True, 'uploaded': 1, 'scanned': 1}

    def inventory_request(
        self, upload_url: str, api_key: str, payload: dict[str, JsonValue],
        timeout_seconds: float = http_transport.DEFAULT_TIMEOUT_SECONDS,
        before_request: Callable[[], None] | None = None,
    ) -> tuple[dict[str, JsonValue], str]:
        """Return fixture inventory or hold and fail two safe third-head reads.

        Args:
            upload_url (str): Exact normalized request route selected by the worker.
            api_key (str): In-memory credential for the accepted legacy binding.
            payload (dict[str, JsonValue]): Inventory action and original candidates.
            timeout_seconds (float): Existing transport request budget.
            before_request (Callable[[], None] | None): Existing dispatch checkpoint.
        Returns:
            tuple[dict[str, JsonValue], str]: Empty exact inventory and its accepted endpoint.
        Raises:
            AssertionError: A non-inventory request changes the fixture's contract.
            OSError: One controlled pre-send inventory request experiences a network flap.
            TimeoutError: The native owner did not release a held inventory observation.
        """
        if connection_binding(upload_url, api_key) != self.binding:
            raise AssertionError('Inventory used another saved gallery binding.')
        if before_request is not None:
            before_request()
        if payload.get('action') != 'inventory':
            raise AssertionError('The fixture observed a non-inventory request.')
        raw_files = payload.get('files', [])
        candidates = raw_files if isinstance(raw_files, list) else []
        target_hash = self.job.items[-1].sha256 if self.job.items else ''
        target_request = any(
            isinstance(candidate, dict) and candidate.get('sha256') == target_hash
            for candidate in candidates
        )
        if self.inventory_flaps_enabled and target_request:
            attempt = self.inventory_target_attempts
            self.inventory_target_attempts += 1
            if attempt < IMPORT_INVENTORY_RETRY_FAILURES:
                self.inventory_attempt_started[attempt].set()
                if not self.inventory_attempt_release[attempt].wait(
                        IMPORT_PAUSE_STAGE_SECONDS):
                    raise TimeoutError('The fixture did not release inventory retry.')
                self.inventory_target_failures += 1
                raise OSError(errno.ENETUNREACH, 'Fixture inventory network is unavailable.')
        endpoint = http_transport.upload_endpoint_candidates(upload_url)[0]
        return ({'action': 'inventory', 'checked': len(candidates), 'existing': []}, endpoint)

    def observe(
        self, pump: Callable[[], None], predicate: Callable[[], bool], label: str,
    ) -> None:
        """Service the native event loop until the requested condition holds.

        Args:
            pump (Callable[[], None]): One actual native dispatch turn.
            predicate (Callable[[], bool]): Passive phase evidence to wait for.
            label (str): Bounded diagnostic explaining what timed out.
        Returns:
            None: The exact milestone is observable before the shared deadline.
        Raises:
            AssertionError: The child missed the phase deadline.
        """
        while not predicate() and time.monotonic() < self.deadline:
            pump()
            time.sleep(IMPORT_PAUSE_POLL_SECONDS)
        if not predicate():
            raise AssertionError('Import fixture did not reach ' + label + '.')

    def exercise(
        self, pump: Callable[[], None], idle: Callable[[Callable[[], None]], None],
        busy: Callable[[], bool], status: Callable[[], str],
        selected: Callable[[], str | None], can_resume: Callable[[], bool],
        pause: Callable[[], None], resume: Callable[[], None],
        support_report: Callable[[], str],
        *, resume_checkpoint: Callable[[], None] | None = None,
    ) -> dict[str, JsonValue]:
        """Verify pause or explicit resume through the real native controls.

        Args:
            pump (Callable[[], None]): One native event-loop turn.
            idle (Callable[[Callable[[], None]], None]): Native idle callback.
            busy (Callable[[], bool]): Whether the native Import still has an owner.
            status (Callable[[], str]): Current native Import caption.
            selected (Callable[[], str | None]): The selected persisted job ID.
            can_resume (Callable[[], bool]): Whether the visible Resume is enabled.
            pause (Callable[[], None]): Invoke the visible Pause action once.
            resume (Callable[[], None]): Invoke the visible Resume action once.
            support_report (Callable[[], str]): Read the native cached Support report.
            resume_checkpoint (Callable[[], None] | None): Optional independent
                observations while the exact resumed upload is physically held.
        Returns:
            dict[str, JsonValue]: Measured actions, transport and durable outcomes.
        Raises:
            AssertionError: Pause or explicit Resume did not preserve the owner.
        """
        observed_turns = 0
        held_import_support = False
        if self.phase == 'pause':
            self.observe(pump, self.transmitting.is_set, 'a real admitted attempt')
            pause()
            if not busy() or self.saved().paused or len(self.sent) != 1:
                raise AssertionError('The held request was dropped or Pause was acknowledged early.')
            heartbeat = Event()
            idle(heartbeat.set)
            self.observe(pump, heartbeat.is_set, 'a responsive turn with upload held')
            observed_turns = 1
            diagnostics = support_report()
            # The legacy caller is physically retained. Its transport has no
            # independent completion witness until the response is available.
            if ('Import health: active' not in diagnostics
                    or 'Import transport: unknown' not in diagnostics
                    or 'Import phase age seconds:' not in diagnostics
                    or self.config.api_key in diagnostics):
                fields = [
                    line.partition(':')[0] for line in diagnostics.splitlines()
                    if line.startswith(('Import health:', 'Import transport:', 'Import phase age seconds:'))
                ]
                raise AssertionError(f'Support missed cached held-Import evidence in {fields!r}.')
            held_import_support = True
            self.release.set()
            self.observe(
                pump, lambda: not busy() and can_resume() and self.saved().paused,
                'committed pause and physical worker retirement',
            )
            if len(self.sent) != 1:
                raise AssertionError('A following source started after Pause was requested.')
            if 'Import health: idle' not in support_report():
                raise AssertionError('Support retained a live Import after the worker retired.')
            actions = ['pause']
        else:
            self.observe(
                pump, lambda: can_resume() and selected() == self.job.id,
                'passively selected original paused import',
            )
            for _turn in range(IMPORT_PAUSE_IDLE_TURNS):
                heartbeat = Event()
                idle(heartbeat.set)
                self.observe(pump, heartbeat.is_set, 'a paused startup event turn')
                observed_turns += 1
            if busy() or self.sent or not self.saved().paused:
                raise AssertionError('The restarted Import moved before explicit Resume.')
            if status() != gettext('Import paused'):
                raise AssertionError(f'The restarted window described the pause as {status()!r}.')
            resume()
            if resume_checkpoint is not None:
                resume_checkpoint()
            self.observe(
                pump, lambda: not busy() and self.saved().finished_at > 0,
                'terminal original Import after one Resume',
            )
            actions = ['resume']
        job = self.saved()
        journal = WatchQueueStore.read_journal(self.journal_path)
        return {
            'job_id': job.id, 'started_at': job.started_at, 'finished_at': job.finished_at,
            'paused': job.paused, 'pause_revision': job.pause_revision,
            'order': [item.id for item in job.items], 'attempts': [item.attempt_count for item in job.items],
            'states': [item.state for item in job.items], 'transport': self.sent,
            'binding': ImportBindings(self.profile / 'flights').entries()[job.id],
            'pending': journal['pending'], 'fifo': journal['items'], 'actions': actions,
            'responsive_turns': observed_turns,
            'held_import_support': held_import_support,
        }

    def close_with_held_layout(
        self, layout: AsyncLayoutWriter, setup: Callable[[], None],
        close: Callable[[], None], closed: Callable[[], bool],
        pump: Callable[[], None], idle: Callable[[Callable[[], None]], None],
    ) -> None:
        """Keep the normal close responsive while a final layout write waits.

        Args:
            layout (AsyncLayoutWriter): Actual toolkit-neutral profile writer.
            setup (Callable[[], None]): Set a changed native window placement.
            close (Callable[[], None]): Ordinary close through this native shell.
            closed (Callable[[], bool]): Proof that this native window retired.
            pump (Callable[[], None]): Service one turn in its actual event loop.
            idle (Callable[[Callable[[], None]], None]): Post a native heartbeat.
        Returns:
            None: One pending placement can finish before ordinary teardown.
        Raises:
            AssertionError: Close loses its live event loop or the changed sample.
        """
        started, release_layout, pulsed = Event(), Event(), Event()
        publish = layout._publish

        def held_write(path: Path, state: ViewLayoutState) -> None:
            """Hold the real file publisher after its physical lease enters.

            Args:
                path (Path): Exact isolated profile's layout destination.
                state (ViewLayoutState): Captured final geometry sample.
            Returns:
                None: Publishes the original sample after the native heartbeat.
            Raises:
                TimeoutError: The fixture did not release its held layout write.
            """
            started.set()
            if not release_layout.wait(IMPORT_PAUSE_STAGE_SECONDS):
                raise TimeoutError('The fixture did not release the optional layout write.')
            publish(path, state)

        with mock.patch.object(layout, '_publish', side_effect=held_write):
            try:
                setup()
                pump()
                close()
                self.observe(pump, started.is_set, 'a physical optional layout write')
                idle(pulsed.set)
                self.observe(pump, pulsed.is_set, 'a native turn during the layout wait')
                if closed():
                    raise AssertionError('The window retired before its released final sample.')
            finally:
                release_layout.set()
            self.observe(pump, closed, 'ordinary close after optional layout release')
        document = json.loads(layout.path.read_text(encoding='utf-8'))
        expected_width, expected_height = IMPORT_CLOSE_LAYOUT_SIZE
        if (document['window']['width'], document['window']['height']) != (expected_width, expected_height):
            raise AssertionError('The final native layout was not retained.')

    def exercise_batch_preference(
        self, choose: Callable[[int], None], current: Callable[[], int],
        pump: Callable[[], None], idle: Callable[[Callable[[], None]], None],
        held_checkpoint: Callable[[], None] | None = None,
    ) -> int:
        """Use one native activation through temporary storage unavailability.

        Args:
            choose (Callable[[int], None]): Activate the actual native choice once.
            current (Callable[[], int]): Current effective Photos batch size.
            pump (Callable[[], None]): Service one turn in its actual event loop.
            idle (Callable[[Callable[[], None]], None]): Post an independent heartbeat.
            held_checkpoint (Callable[[], None] | None): Optional native-only
                observations to run while the exact storage writer is blocked.
        Returns:
            int: The actual write attempts before one verified preference commit.
        Raises:
            AssertionError: A held refusal changes the effective draft or blocks the GUI.
        """
        previous = current()
        desired = next(value for value in THUMBNAIL_BATCH_CHOICES if value != previous)
        started, release_preference, pulsed = Event(), Event(), Event()
        original_save = thumbnail_batch_preference.save_thumbnail_batch_size
        attempts: list[int] = []

        def sometimes_locked(profile: Path, size: int) -> None:
            """Hold and refuse two writes before verifying the same choice normally.

            Args:
                profile (Path): Exact temporary profile owned by this native case.
                size (int): The immutable user-selected thumbnail batch size.
            Returns:
                None: Actual completion and readback after storage becomes available.
            Raises:
                BlockingIOError: The first two publication attempts are temporarily held.
            """
            attempts.append(size)
            if len(attempts) <= IMPORT_BATCH_PREFERENCE_REFUSALS:
                started.set()
                if not release_preference.wait(IMPORT_PAUSE_STAGE_SECONDS):
                    raise TimeoutError('The fixture did not release its preference write.')
                raise BlockingIOError(errno.EBUSY, 'Fixture preference is temporarily busy.')
            original_save(profile, size)

        with mock.patch.object(thumbnail_batch_preference, 'save_thumbnail_batch_size', side_effect=sometimes_locked):
            try:
                choose(desired)
                self.observe(pump, started.is_set, 'a held preference write')
                idle(pulsed.set)
                self.observe(pump, pulsed.is_set, 'responsive UI while its preference is held')
                if held_checkpoint is not None:
                    held_checkpoint()
                if current() != previous or load_thumbnail_batch_size(self.profile) != previous:
                    raise AssertionError('The new preference became effective before verification.')
            finally:
                release_preference.set()
            self.observe(pump, lambda: current() == desired, 'the same saved preference after retry')
        if (attempts != [desired] * (IMPORT_BATCH_PREFERENCE_REFUSALS + 1)
                or load_thumbnail_batch_size(self.profile) != desired):
            raise AssertionError('The preference was duplicated or changed after refusal.')
        return len(attempts)

    def exercise_navigation_endurance(
        self, visit: Callable[[str], None], pump: Callable[[], None],
        idle: Callable[[Callable[[], None]], None],
        sample: Callable[[], dict[str, JsonValue]],
    ) -> dict[str, JsonValue]:
        """Measure retained native owners across completed-phase page visits.

        Args:
            visit (Callable[[str], None]): Select a real Settings, Photos or
                Activity page in the current native window.
            pump (Callable[[], None]): Dispatch one actual toolkit event turn.
            idle (Callable[[Callable[[], None]], None]): Post a native idle pulse.
            sample (Callable[[], dict[str, JsonValue]]): Count actual toolkit
                and thread owners plus relative profile file sizes.
        Returns:
            dict[str, JsonValue]: Warm baseline, per-cycle measurements and
                exact zero-growth results for observable owner counts and bytes.
        Raises:
            AssertionError: Repeated navigation retains additional measured work.
        """
        pages = ('settings', 'photos', 'activity')

        def settle_pages() -> None:
            """Visit three real pages and observe their native idle work.

            Returns:
                None: Leaves Activity selected after settled event turns.
            """
            for page in pages:
                visit(page)
                pulse = Event()
                idle(pulse.set)
                self.observe(pump, pulse.is_set, 'a page-navigation heartbeat')
            for _turn in range(IMPORT_ENDURANCE_SETTLE_TURNS):
                pulse = Event()
                idle(pulse.set)
                self.observe(pump, pulse.is_set, 'a settled Activity checkpoint')

        settle_pages()
        baseline = sample()
        observations: list[dict[str, JsonValue]] = []
        for _cycle in range(IMPORT_ENDURANCE_CYCLES):
            settle_pages()
            current = sample()
            observations.append(current)
            if current != baseline:
                raise AssertionError(
                    'Completed page navigation retained extra native resources: '
                    f'baseline={baseline!r}, observed={current!r}.'
                )
        return {
            'cycles': IMPORT_ENDURANCE_CYCLES,
            'baseline': baseline,
            'observations': observations,
            'zero_growth': True,
        }


def owned_profile_state_bytes(profile: Path) -> dict[str, JsonValue]:
    """Measure all fixture-owned files except immutable original inputs.

    Args:
        profile (Path): Temporary profile shared by the two native phases.
    Returns:
        dict[str, JsonValue]: Relative file names and exact byte sizes, plus
            file count and total bytes for repeatable checkpoint comparison.
    """
    sources = profile / 'sources'
    files: list[list[str | int]] = []
    for path in sorted(profile.rglob('*')):
        if not path.is_file() or path == sources or sources in path.parents:
            continue
        files.append([path.relative_to(profile).as_posix(), path.stat().st_size])
    return {
        'file_count': len(files),
        'total_bytes': sum(entry[1] for entry in files),
        'files': files,
    }


def run_tk(scene: ImportPauseScene, patches: ExitStack) -> dict[str, JsonValue]:
    """Drive the real Tk Import controls after normal native startup.

    Args:
        scene (ImportPauseScene): Fresh imported job and held transfer boundary.
        patches (ExitStack): Stage-bounded synthetic platform boundaries.
    Returns:
        dict[str, JsonValue]: Tk recovery and shutdown results.
    """
    for name in ('_initialize_gui_mode', 'start_tray_icon', 'configure_window_icon'):
        patches.enter_context(mock.patch.object(watcher_app.WatcherApp, name))
    patches.enter_context(mock.patch.object(watcher_app, 'GuiModeOwner', return_value=scene.mode))
    patches.enter_context(mock.patch.object(watcher_app, 'synchronize_startup'))
    patches.enter_context(mock.patch.object(watcher_app.GamePresence, 'start'))
    patches.enter_context(mock.patch.object(watcher_app.UpdateController, 'automatic_check'))
    for name in ('askyesno', 'askyesnocancel', 'showerror', 'showinfo', 'showwarning'):
        patches.enter_context(mock.patch.object(
            runtime.messagebox, name,
            side_effect=lambda *args, _name=name, **_kwargs: (
                scene.prompts.append(f'{_name} {args[:2]}')
            ),
        ))
    app = watcher_app.WatcherApp(config_store=scene.config_store)
    app._gui_mode_ready = True
    destroyed = Event()

    def observe_root_destroy(event: runtime.tk.Event) -> None:
        """Record that the main window actually ended through ordinary close.

        Args:
            event (runtime.tk.Event): Native destroy notification for a widget.
        Returns:
            None: Signals only destruction of the app's original root.
        """
        if event.widget is app.root:
            destroyed.set()

    def choose_batch_size(size: int) -> None:
        """Trigger the actual Tk picker bound to the Settings preference.

        Args:
            size (int): Supported request size selected once by the fixture.
        Returns:
            None: Uses Tk's native selection notification for the chosen value.
        Raises:
            AssertionError: The settings preference picker is absent.
        """
        descendants = list(app.root.winfo_children())
        while descendants:
            child = descendants.pop()
            if (isinstance(child, runtime.ttk.Combobox)
                    and str(child.cget('textvariable')) == str(app.thumbnail_batch_size_var)):
                child.set(str(size))
                child.event_generate('<<ComboboxSelected>>')
                return
            descendants.extend(child.winfo_children())
        raise AssertionError('The native Tk thumbnail batch picker is missing.')

    def sample_resources() -> dict[str, JsonValue]:
        """Count settled Tk callbacks, Python threads and owned profile bytes.

        Returns:
            dict[str, JsonValue]: Observable native owner counts and a complete
                relative file-size map excluding immutable source images.
        """
        callback_ids = app.root.tk.call('after', 'info')
        callback_count = (
            len(callback_ids) if isinstance(callback_ids, tuple)
            else int(bool(callback_ids))
        )
        worker_handles = (
            app.manual_worker, app.ai_worker,
            getattr(app, '_settings_save_worker', None),
            getattr(app, '_watch_start_thread', None),
            getattr(app, '_thumbnail_batch_worker', None),
        )
        state = owned_profile_state_bytes(scene.profile)
        return {
            'pending_after_callbacks': callback_count,
            'retained_worker_handle_count': sum(
                worker is not None for worker in worker_handles
            ),
            'live_python_thread_count': len(enumerate_threads()),
            'owned_state_bytes': state['total_bytes'],
            'owned_state_files': state['files'],
        }

    try:
        # The fixture admits a legacy mode without the real Windows vault.
        # Verify the same capture-side profile fact the background startup
        # owner normally publishes before the Import controls are available.
        if app.flights.session_state(inspect=True) != 'idle':
            raise AssertionError('The isolated Tk profile did not verify as idle.')
        if scene.phase == 'pause':
            app._preflight_approved = import_approval(
                scene.job.id, app.config._snapshot_token, scene.binding,
            )
            app.launch_manual_job(scene.job, [Path(item.path) for item in scene.job.items], app.config)
            if app.manual_worker is None:
                raise AssertionError(f'Tk did not admit its initial Import. Prompts: {scene.prompts!r}')
        evidence = scene.exercise(
            app.root.update, app.root.after_idle,
            lambda: bool(app.manual_worker and app.manual_worker.is_alive()),
            app.manual_status_var.get, lambda: app.current_job.id if app.current_job else None,
            lambda: app.resume_import_button.instate(['!disabled']),
            app.pause_import_button.invoke, app.resume_import_button.invoke,
            app.support_report,
        )
        app.root.bind('<Destroy>', observe_root_destroy, add='+')
        if scene.phase == 'pause':
            app.close(restart=True)
            scene.observe(app.root.update, destroyed.is_set, 'ordinary Tk restart close')
        else:
            app.select_tab('settings')
            evidence['batch_preference_attempts'] = scene.exercise_batch_preference(
                choose_batch_size, lambda: app._thumbnail_batch_size,
                app.root.update, app.root.after_idle,
            )
            evidence['navigation_endurance'] = scene.exercise_navigation_endurance(
                app.select_tab, app.root.update, app.root.after_idle,
                sample_resources,
            )
            width, height = IMPORT_CLOSE_LAYOUT_SIZE
            scene.close_with_held_layout(
                app._ui_layout_writer, lambda: app.root.geometry(f'{width}x{height}'),
                app.close, destroyed.is_set, app.root.update, app.root.after_idle,
            )
            evidence['held_layout_close_responsive'] = True
        evidence['restart_requested'] = getattr(app, '_restart_requested', False) is True
        return evidence
    finally:
        scene.release.set()
        worker = app.manual_worker
        if worker is not None and worker.is_alive():
            worker.stop()
            worker.join(IMPORT_PAUSE_STAGE_SECONDS)
        app.activity_writer.close(IMPORT_PAUSE_STAGE_SECONDS)
        try:
            app.root.destroy()
        except runtime.tk.TclError:
            pass


def run_qt(scene: ImportPauseScene, patches: ExitStack) -> dict[str, JsonValue]:
    """Drive the real Qt Import controls and its startup selection path.

    Args:
        scene (ImportPauseScene): Fresh imported job and held transfer boundary.
        patches (ExitStack): Stage-bounded synthetic platform boundaries.
    Returns:
        dict[str, JsonValue]: Qt recovery and normal shell shutdown results.
    """
    scene.inventory_flaps_enabled = scene.phase == 'resume'
    for name in ('question', 'critical', 'information', 'warning'):
        patches.enter_context(mock.patch.object(
            QMessageBox, name,
            side_effect=lambda *_args, _name=name, **_kwargs: (
                scene.prompts.append(_name) or QMessageBox.StandardButton.No
            ),
        ))
    patches.enter_context(mock.patch.object(
        QDialog, 'exec', side_effect=lambda *_args: scene.prompts.append('exec') or 0,
    ))
    application = QApplication([])
    actions = desktop_import_actions(scene.config_store, scene.config, lambda: scene.mode)
    window = QtWindow(
        scene.profile, runtime.APP_VERSION, scene.config.gallery_url,
        scene.config.activity_history_limit, False, import_actions=actions,
    )
    flow = window.import_flow
    if flow is None:
        raise AssertionError('The Qt Import commands were not mounted.')

    def choose_batch_size(size: int) -> None:
        """Trigger the existing Qt picker selection signal in the real window.

        Args:
            size (int): Supported request size selected once by the fixture.
        Returns:
            None: Qt delivers the activated selection to its actual Settings owner.
        """
        picker = window.settings.batch_size
        index = picker.findData(size)
        picker.setCurrentIndex(index)
        picker.activated.emit(index)

    def sample_resources() -> dict[str, JsonValue]:
        """Count settled Qt widgets, timers, workers and owned profile bytes.

        Returns:
            dict[str, JsonValue]: Observable native owner counts and a complete
                relative file-size map excluding immutable source images.
        """
        timers = window.findChildren(QTimer)
        worker_handles = (
            flow._worker, flow._upload,
            window.settings._batch_save_thread,
            window.settings._runtime_save_thread,
        )
        state = owned_profile_state_bytes(scene.profile)
        return {
            'native_widget_count': len(application.allWidgets()),
            'native_timer_count': len(timers),
            'active_native_timer_count': sum(timer.isActive() for timer in timers),
            'retained_worker_handle_count': sum(
                worker is not None for worker in worker_handles
            ),
            'active_thread_pool_workers': QThreadPool.globalInstance().activeThreadCount(),
            'live_python_thread_count': len(enumerate_threads()),
            'owned_state_bytes': state['total_bytes'],
            'owned_state_files': state['files'],
        }

    held_preference_samples: list[dict[str, JsonValue]] = []

    def target_queue_state() -> tuple[str, int] | None:
        """Read the exact third source's durable queue state without mutation.

        Returns:
            tuple[str, int] | None: State and queue retry count for the original
                third item, or None while its journal cannot be read.
        """
        try:
            journal = WatchQueueStore.read_journal(scene.journal_path)
        except (OSError, ValueError):
            return None
        rows = journal.get('items')
        if not isinstance(rows, list):
            return None
        target_path = scene.job.items[-1].path
        for row in rows:
            if (isinstance(row, dict) and isinstance(row.get('source'), dict)
                    and row['source'].get('path') == target_path
                    and isinstance(row.get('state'), str)
                    and type(row.get('attempts')) is int):
                return row['state'], row['attempts']
        return None

    def observe_network_flaps_after_upload() -> None:
        """Keep the same Qt window live through two safe Import inventory failures.

        Returns:
            None: Settings and Photos remain usable while the third original
                waits on exact inventory retry state before its single dispatch.
        Raises:
            AssertionError: A failure advances the Import attempt or changes its FIFO.
        """
        scene.release.set()
        scene.observe(
            application.processEvents, scene.inventory_attempt_started[0].is_set,
            'the first held third-item inventory request',
        )
        failures: list[dict[str, JsonValue]] = []
        heartbeat_pages = ('settings', 'photos')
        saved_job_bytes = scene.jobs.path.read_bytes()
        upload = flow._upload
        if upload is None or not upload.is_alive():
            raise AssertionError('The same resumed Import worker retired before recovery.')
        for index, page in enumerate(heartbeat_pages):
            scene.observe(
                application.processEvents,
                scene.inventory_attempt_started[index].is_set,
                f'the held third-item inventory attempt {index + 1}',
            )
            if target_queue_state() != ('inventory', index):
                raise AssertionError('Inventory did not retain the exact FIFO head.')
            if len(scene.sent) != 1 or flow._upload is not upload or not upload.is_alive():
                raise AssertionError('Inventory retry changed the active Import owner.')
            window.show_page(page)
            pulse = Event()
            QTimer.singleShot(0, pulse.set)
            scene.observe(
                application.processEvents, pulse.is_set,
                f'Qt {page.title()} heartbeat during inventory retry',
            )
            if (window.tabs.currentWidget() is not window._pages[page]
                    or window.settings.batch != load_thumbnail_batch_size(scene.profile)
                    or scene.jobs.path.read_bytes() != saved_job_bytes
                    or len(scene.sent) != 1):
                raise AssertionError('A page heartbeat changed the accepted Import or Settings.')
            scene.inventory_attempt_release[index].set()
            scene.observe(
                application.processEvents,
                scene.inventory_retry_persisted[index].is_set,
                f'durable pre-send retry {index + 1}',
            )
            if target_queue_state() != ('retry_wait', index + 1):
                raise AssertionError('The durable retry gate preceded its exact queue state.')
            pulse = Event()
            QTimer.singleShot(0, pulse.set)
            scene.observe(
                application.processEvents, pulse.is_set,
                f'Qt {page.title()} heartbeat during durable retry wait',
            )
            job = scene.saved()
            journal = WatchQueueStore.read_journal(scene.journal_path)
            pending = journal.get('pending')
            if (job.items[-1].attempt_count != 0
                    or len(scene.sent) != 1
                    or not isinstance(pending, list)
                    or pending != [scene.job.items[-1].path]):
                raise AssertionError('A failed inventory check advanced or reordered work.')
            failures.append({
                'page': page,
                'heartbeat': True,
                'inventory_failure': index + 1,
                'queue_retry_attempts': index + 1,
                'job_upload_attempts': job.items[-1].attempt_count,
                'dispatches': len(scene.sent),
                'same_import_worker': flow._upload is upload and upload.is_alive(),
                'pending': list(pending),
                'fifo_order': [item.id for item in job.items],
                'resources': sample_resources(),
            })
            scene.inventory_retry_release[index].set()
        scene.inventory_retry_checkpoint = {
            'source': Path(scene.job.items[-1].path).name,
            'requests_before_final_success': IMPORT_INVENTORY_RETRY_FAILURES,
            'failures': scene.inventory_target_failures,
            'pages': list(heartbeat_pages),
            'failure_observations': failures,
            'binding': ImportBindings(scene.profile / 'flights').entries()[scene.job.id],
            'started_at': scene.saved().started_at,
            'job_attempts_before_final_retry': scene.saved().items[-1].attempt_count,
            'dispatches_before_final_retry': len(scene.sent),
        }

    def observe_held_preference(previous_batch: int, desired_size: int) -> None:
        """Navigate Qt pages while the same Settings and Import owners wait.

        Args:
            previous_batch (int): Effective local preference before the action.
            desired_size (int): Exact local preference requested once.
        Returns:
            None: Records both owner identities, virtual phase age, native
                resources and unchanged FIFO observations.
        Raises:
            AssertionError: An owner changed, early work advanced or a page stalled.
        """
        worker = window.settings._batch_save_thread
        upload = flow._upload
        if (worker is None or not worker.isRunning()
                or upload is None or not upload.is_alive()):
            raise AssertionError('The Qt preference and resumed Import were not both live.')
        facts = upload.latest_import_health()
        if facts is None or facts.consumer_phase_started_monotonic is None:
            raise AssertionError('The held resumed Import omitted its phase onset.')
        phase_start = facts.consumer_phase_started_monotonic
        wall_at_checkpoint = time.time()
        journal_bytes = scene.journal_path.read_bytes()
        journal = WatchQueueStore.read_journal(scene.journal_path)
        pending = journal['pending']
        if not isinstance(pending, list) or not pending:
            raise AssertionError('The held resumed Import omitted its pending FIFO.')
        observed_at = time.monotonic()
        for day, page in enumerate(('photos', 'activity'), start=1):
            window.show_page(page)
            pulse = Event()
            QTimer.singleShot(0, pulse.set)
            scene.observe(
                application.processEvents, pulse.is_set,
                f'Qt {page.title()} heartbeat during held preference write',
            )
            if (window.settings._batch_save_thread is not worker
                    or not worker.isRunning()
                    or flow._upload is not upload or not upload.is_alive()
                    or worker.size != desired_size
                    or worker.outcome.failure
                    or len(scene.sent) != 1 or scene.release.is_set()
                    or window.settings.batch != previous_batch
                    or load_thumbnail_batch_size(scene.profile) != previous_batch
                    or scene.journal_path.read_bytes() != journal_bytes):
                raise AssertionError(
                    'Qt changed a held owner, its verified value or the original FIFO.',
                )
            # Age the real cached facts at the reporting boundary only. The
            # event loop, retry timers and held provider keep their real clocks.
            virtual_age = day * IMPORT_DUAL_HOLD_DAY_SECONDS
            clock = SimpleNamespace(
                monotonic=mock.Mock(return_value=phase_start + virtual_age),
                time=mock.Mock(return_value=wall_at_checkpoint + virtual_age),
            )
            with mock.patch.object(support_report, 'time', clock):
                diagnostic = window._current_live_support_report()
            expected_age = f'Import phase age seconds: {virtual_age:.1f}'
            if ('Import health: active' not in diagnostic
                    or 'Import transport: unknown' not in diagnostic
                    or expected_age not in diagnostic
                    or scene.config.api_key in diagnostic):
                raise AssertionError('Qt Support lost the aged active Import observation.')
            sample = sample_resources()
            sample['page'] = page
            sample['preference_writer_running'] = worker.isRunning()
            sample['preference_writer_size'] = worker.size
            sample['minimum_age_since_writer_observed_seconds'] = max(
                0.0, time.monotonic() - observed_at,
            )
            sample['virtual_import_phase_age_seconds'] = virtual_age
            sample['same_live_import_worker'] = flow._upload is upload and upload.is_alive()
            sample['import_dispatches_while_held'] = len(scene.sent)
            sample['pending_fifo_count'] = len(pending)
            sample['held_fifo_sha256'] = hashlib.sha256(journal_bytes).hexdigest()
            sample['serviced_heartbeats'] = len(held_preference_samples) + 1
            held_preference_samples.append(sample)

    preference_attempts = 0

    def verify_preference_during_resumed_import() -> None:
        """Save one local choice while the authorized resumed upload overlaps it.

        Returns:
            None: The verified local write settles before the held upload can finish.
        Raises:
            AssertionError: The worker sends anything other than the exact next original.
        """
        nonlocal preference_attempts
        try:
            scene.observe(
                application.processEvents, scene.transmitting.is_set,
                'the held first response after explicit Resume',
            )
            next_source = Path(scene.job.items[1].path).name
            if [entry['file'] for entry in scene.sent] != [next_source]:
                raise AssertionError('Resume overtook the original FIFO head.')
            window.show_page('settings')
            previous_batch = window.settings.batch
            desired_size = next(
                value for value in THUMBNAIL_BATCH_CHOICES if value != previous_batch
            )
            preference_attempts = scene.exercise_batch_preference(
                choose_batch_size, lambda: window.settings.batch, application.processEvents,
                lambda callback: QTimer.singleShot(0, callback),
                lambda: observe_held_preference(previous_batch, desired_size),
            )
            if not flow.busy() or len(scene.sent) != 1 or scene.saved().finished_at:
                raise AssertionError('The upload retired before the concurrent preference verified.')
            observe_network_flaps_after_upload()
        finally:
            scene.release.set()

    try:
        window.show()
        window.show_page('import')
        if scene.phase == 'pause':
            approval = import_approval(scene.job.id, scene.config._snapshot_token, scene.binding)
            owner = actions.admit(scene.job, approval, False, flow._events)
            flow._preparing = 'upload'
            flow._start_worker(PreparedImport(owner))
            flow._prepared('')
        else:
            scene.hold_resumed_transfer = True
            admission = inspect_gui_profile_work(scene.profile, legacy_import_binding=scene.binding)
            if admission.blocked or admission.recoverable_imports != (scene.job.id,):
                raise AssertionError('The exact paused Qt import was not admitted for presentation.')
            window.operator.review_startup_import(admission.recoverable_imports[0])
        evidence = scene.exercise(
            application.processEvents, lambda callback: QTimer.singleShot(0, callback),
            flow.busy, flow.status.text, window.operator.selected_import_id,
            flow.resume_button.isEnabled, flow.pause_button.click, flow.resume_button.click,
            window._current_live_support_report,
            resume_checkpoint=verify_preference_during_resumed_import if scene.phase == 'resume' else None,
        )
        if scene.phase == 'pause':
            window.restart()
            scene.observe(application.processEvents, lambda: window._shutdown_done, 'ordinary Qt restart close')
        else:
            evidence['batch_preference_attempts'] = preference_attempts
            evidence['network_retry_checkpoint'] = scene.inventory_retry_checkpoint
            measured_pages = [sample['page'] for sample in held_preference_samples]
            if measured_pages != ['photos', 'activity']:
                raise AssertionError(
                    'Qt did not retain one exact preference writer through both page heartbeats.',
                )
            evidence['held_preference_checkpoint'] = {
                'pages': measured_pages,
                'serviced_heartbeats': len(held_preference_samples),
                'same_writer': True,
                'writer_size': window.settings.batch,
                'samples': held_preference_samples,
                'old_value_preserved_until_release': True,
                'normal_retry_committed': (
                    load_thumbnail_batch_size(scene.profile) == window.settings.batch
                ),
                'verified_before_import_release': True,
            }
            evidence['navigation_endurance'] = scene.exercise_navigation_endurance(
                window.show_page, application.processEvents,
                lambda callback: QTimer.singleShot(0, callback),
                sample_resources,
            )
            scene.close_with_held_layout(
                window._layout_writer, lambda: window.resize(*IMPORT_CLOSE_LAYOUT_SIZE),
                window.exit_window, lambda: window._shutdown_done,
                application.processEvents, lambda callback: QTimer.singleShot(0, callback),
            )
            evidence['held_layout_close_responsive'] = True
            scene.inventory_retry_checkpoint['requests_after_recovery'] = (
                scene.inventory_target_attempts
            )
            scene.inventory_retry_checkpoint['failures_after_recovery'] = (
                scene.inventory_target_failures
            )
            scene.inventory_retry_checkpoint['final_job_attempts'] = (
                [item.attempt_count for item in scene.saved().items]
            )
            scene.inventory_retry_checkpoint['final_pending'] = (
                WatchQueueStore.read_journal(scene.journal_path)['pending']
            )
        evidence['restart_requested'] = window.restart_requested
        return evidence
    finally:
        scene.release.set()
        for release in scene.inventory_attempt_release:
            release.set()
        for release in scene.inventory_retry_release:
            release.set()
        owner = flow._upload
        if owner is not None and owner.is_alive():
            owner.stop()
            owner.join(IMPORT_PAUSE_STAGE_SECONDS)
        window.shutdown()
        window.deleteLater()
        application.sendPostedEvents(window, QEvent.Type.DeferredDelete.value)
        application.quit()


def main(argv: list[str]) -> int:
    """Run one toolkit and phase in an independent GUI process.

    Args:
        argv (list[str]): Exact toolkit, phase, isolated profile and report path.
    Returns:
        int: Zero after native teardown and complete evidence publication.
    Raises:
        ValueError: A selector does not name one of the known paths.
        AssertionError: The fixture displayed an unexpected modal prompt.
    """
    toolkit, phase, profile, output = argv
    if (toolkit not in ('tk', 'qt')
            or phase not in ('pause', 'resume', 'endurance')
            or phase == 'endurance' and toolkit != 'qt'):
        raise ValueError('Unknown native Import pause fixture request.')
    logging.basicConfig(level=logging.INFO)
    scene = ImportPauseScene(Path(profile), phase)
    with ExitStack() as patches:
        patches.enter_context(mock.patch.object(watcher_state, 'CONFIG_DIR', scene.profile))
        patches.enter_context(mock.patch.object(watcher_state, 'CONFIG_PATH', scene.config_store.path))
        patches.enter_context(mock.patch.object(watcher_state, 'STATE_PATH', scene.jobs.path))
        patches.enter_context(mock.patch.object(watcher_state, 'LOG_PATH', scene.profile / 'watcher.log'))
        patches.enter_context(mock.patch.object(watcher_worker.watch_common.FileStabilityTracker, 'stable', return_value=True))
        patches.enter_context(mock.patch.object(watcher_worker.WatcherThread, 'sim_camera_metadata_fields', return_value={}))
        if toolkit == 'qt' and phase == 'resume':
            patches.enter_context(mock.patch.object(
                http_transport, 'post_json_resolved', side_effect=scene.inventory_request,
            ))
            original_defer = WatchQueueStore.defer

            def defer_with_durable_gate(
                store: WatchQueueStore, item: WatchQueueItem, reason: str,
                phase: str, status: int | None = None,
                retry_after: float | None = None, *,
                wall_anchor: float | None = None,
            ) -> WatchQueueItem:
                """Hold after the exact target retry is durably published.

                Args:
                    store (WatchQueueStore): Real queue owner performing the update.
                    item (WatchQueueItem): Exact FIFO item being deferred.
                    reason (str): Original fixed safe failure reason.
                    phase (str): Original local retry phase.
                    status (int | None): Original optional response status.
                    retry_after (float | None): Original optional delay hint.
                    wall_anchor (float | None): Original optional shared time anchor.
                Returns:
                    WatchQueueItem: The real verified deferred queue item.
                Raises:
                    TimeoutError: The Qt owner did not inspect the durable retry.
                """
                deferred = original_defer(
                    store, item, reason, phase, status, retry_after,
                    wall_anchor=wall_anchor,
                )
                if (phase == 'inventory' and item.source.path == scene.job.items[-1].path
                        and 0 < scene.inventory_target_failures
                        <= IMPORT_INVENTORY_RETRY_FAILURES):
                    retry_index = scene.inventory_target_failures - 1
                    scene.inventory_retry_persisted[retry_index].set()
                    if not scene.inventory_retry_release[retry_index].wait(
                            IMPORT_PAUSE_STAGE_SECONDS):
                        raise TimeoutError('Qt did not release the durable retry gate.')
                return deferred

            patches.enter_context(mock.patch.object(
                WatchQueueStore, 'defer', defer_with_durable_gate,
            ))
        elif phase != 'endurance':
            patches.enter_context(mock.patch.object(
                http_transport.RemoteInventorySession, 'refresh', return_value=True,
            ))
        if phase != 'endurance':
            patches.enter_context(mock.patch.object(
                watcher_queue, 'WATCH_QUEUE_RETRY_SECONDS',
                IMPORT_INVENTORY_RETRY_SECONDS,
            ))
            patches.enter_context(mock.patch.object(
                http_transport.RemoteInventorySession, 'has_hash', return_value=False,
            ))
        patches.enter_context(mock.patch.object(http_transport, 'multipart_upload', side_effect=scene.transfer))
        patches.enter_context(mock.patch.object(ui_shell, '_show_notice', side_effect=lambda *_a, **_kw: scene.prompts.append('notice')))
        patches.enter_context(mock.patch.object(ui_shell, '_prompt', side_effect=lambda *_a, **_kw: scene.prompts.append('decision')))
        if toolkit == 'tk':
            evidence = run_tk(scene, patches)
        elif phase == 'endurance':
            evidence = run_qt_endurance(scene, patches, owned_profile_state_bytes)
        else:
            evidence = run_qt(scene, patches)
    if scene.prompts:
        raise AssertionError('Unexpected Import modal prompts: ' + ', '.join(scene.prompts))
    Path(output).write_text(json.dumps({
        **evidence, 'process_id': os.getpid(), 'prompt_count': len(scene.prompts),
    }), encoding='utf-8')
    return 0


if __name__ == '__main__':
    raise SystemExit(main(sys.argv[1:]))
