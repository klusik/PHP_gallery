# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/qt_import_endurance_child_fixture.py
# Module Type: Isolated native Qt Import endurance driver
# Purpose: Exercise repeated safe retry aging in one actual Qt Import process.
# Responsibilities:
#   - Start one persisted six-source preflight through the visible Qt command.
#   - Advance only the accepted Import and FIFO owner clocks at held retry gates.
#   - Measure Qt owner queues and verify exact ordered receipts and attempts.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Drive one Qt Import through six virtual retry days and a held Activity write."""

import errno
import hashlib
from pathlib import Path
import time as real_time
from contextlib import ExitStack
from threading import Event, Lock
from typing import Callable, Protocol
from unittest import mock

from PySide6.QtCore import QEvent, QTimer
from PySide6.QtWidgets import QApplication, QDialog, QMessageBox

from uploader import http_transport
from uploader.flight_jobs import connection_binding
from uploader.imports import manual_upload
from uploader.launcher import desktop_import_actions
from uploader.linked_upload import LinkedUploadTarget
from uploader.mode_coordinator import GuiModeOwner
from uploader.models import ImportJob, ImportPlan, JsonValue
from uploader.qt_application import QtWindow
from qt_import_endurance_measurements import QtImportEnduranceProbe
from uploader.watcher import runtime, state as watcher_state
from uploader.watcher.queue import WatchQueueItem, WatchQueueStore
from uploader.watcher.workers import watcher as watcher_worker

# Purpose: Advance one held retry by a simulated calendar day.
# Type: int. Units: virtual seconds. Scope: one Import inventory failure.
# Consumers: run_qt_endurance. Rationale: One day makes queue and receipt ages
# measurable while the native event loop and all physical waits remain real.
QT_IMPORT_ENDURANCE_DAY_SECONDS = 24 * 60 * 60
# Purpose: Keep each staged durable failure observable exactly once.
# Type: int. Units: failure events. Scope: one original Import source.
# Consumers: run_qt_endurance. Rationale: Each source gets one pre-send failure
# followed by the normal bounded same-head retry and one original upload.
QT_IMPORT_ENDURANCE_FAILURES_PER_SOURCE = 1
# Purpose: Keep the native seeded accepted FIFO exact and fully measurable.
# Type: int. Units: original PNGs. Scope: one isolated Qt Start workflow.
# Consumers: run_qt_endurance. Rationale: Six originals give one safe retry
# per source across six virtual days without increasing any production cap.
QT_IMPORT_ENDURANCE_SOURCE_COUNT = 6


class ImportScenePort(Protocol):
    """Describe the existing native child state consumed by the Qt driver."""

    profile: Path
    config_store: watcher_state.ConfigStore
    config: watcher_state.WatcherConfig
    job: ImportJob
    binding: str
    mode: GuiModeOwner
    sent: list[dict[str, JsonValue]]
    prompts: list[str]
    deadline: float

    def saved(self) -> ImportJob:
        """Read the exact persisted Import job used by the child.

        Returns:
            ImportJob: Current original accepted job projection.
        Raises:
            AssertionError: The accepted row is absent.
        """

    def observe(
        self, pump: Callable[[], None], predicate: Callable[[], bool], label: str,
    ) -> None:
        """Pump actual Qt turns until one stage-bounded condition is true.

        Args:
            pump (Callable[[], None]): Qt event-loop dispatch operation.
            predicate (Callable[[], bool]): Exact awaited local owner state.
            label (str): Safe timeout description for the fixture failure.
        Returns:
            None: The exact condition became observable before child timeout.
        Raises:
            AssertionError: The child missed the shared native deadline.
        """


class ImportVirtualClock:
    """Advance only the Import and its shared Watcher consumer clocks."""

    def __init__(self) -> None:
        """Capture real clock origins for the isolated virtual owner.

        Returns:
            None: Initializes wall and monotonic values without changing Python time.
        """
        self._lock = Lock()
        self._wall = real_time.time()
        self._monotonic = real_time.monotonic()

    def time(self) -> float:
        """Read the current virtual Unix clock under its owner lock.

        Returns:
            float: Virtual wall seconds for durable queue retry evidence.
        """
        with self._lock:
            return self._wall

    def monotonic(self) -> float:
        """Read the current virtual elapsed clock under its owner lock.

        Returns:
            float: Virtual monotonic seconds for same-process retry deadlines.
        """
        with self._lock:
            return self._monotonic

    def sleep(self, seconds: float) -> None:
        """Keep any incidental worker sleep on the real physical clock.

        Args:
            seconds (float): Existing Import-owned bounded sleep duration.
        Returns:
            None: Uses the original nonvirtual wait implementation.
        """
        real_time.sleep(seconds)

    def advance(self, seconds: float) -> None:
        """Move both Import-owned clocks forward by one held retry interval.

        Args:
            seconds (float): Positive simulated elapsed time in seconds.
        Returns:
            None: Advances only this fixture clock's wall and monotonic values.
        Raises:
            ValueError: The requested virtual time is not positive and finite.
        """
        if seconds <= 0:
            raise ValueError('Virtual Import time advance must be positive.')
        with self._lock:
            self._wall += seconds
            self._monotonic += seconds


class InventoryFaultBoundary:
    """Fail the first inventory request for each accepted source exactly once."""

    def __init__(self, scene: ImportScenePort) -> None:
        """Bind endpoint, API-key scope and exact accepted item hashes.

        Args:
            scene (ImportScenePort): Existing fixture's durable six-item job.
        Returns:
            None: Prepares source-keyed call and failure counters.
        """
        self.scene = scene
        self.by_hash = {item.sha256: Path(item.path).name for item in scene.job.items}
        self.calls = {Path(item.path).name: 0 for item in scene.job.items}
        self.failures = {Path(item.path).name: 0 for item in scene.job.items}
        self.first_inventory_entered = Event()
        self.first_inventory_release = Event()

    def post_json(
        self, upload_url: str, api_key: str, payload: dict[str, JsonValue],
        timeout_seconds: float = http_transport.DEFAULT_TIMEOUT_SECONDS,
        before_request: Callable[[], None] | None = None,
    ) -> tuple[dict[str, JsonValue], str]:
        """Return exact empty inventory after one controlled pre-send failure.

        Args:
            upload_url (str): Captured endpoint selected by the real consumer.
            api_key (str): In-memory credential for the accepted legacy binding.
            payload (dict[str, JsonValue]): Exact inventory action and candidate.
            timeout_seconds (float): Existing bounded HTTP request timeout.
            before_request (Callable[[], None] | None): Existing authorization
                and dispatch checkpoint before the synthetic network boundary.
        Returns:
            tuple[dict[str, JsonValue], str]: Exact empty inventory and endpoint.
        Raises:
            AssertionError: The request changes accepted source or binding scope.
            OSError: One safe synthetic inventory network failure for this source.
        """
        if connection_binding(upload_url, api_key) != self.scene.binding:
            raise AssertionError('Inventory escaped the accepted Import binding.')
        if payload.get('action') != 'inventory':
            raise AssertionError('The fixture observed a non-inventory request.')
        candidates = payload.get('files')
        if not isinstance(candidates, list) or len(candidates) != 1:
            raise AssertionError('The accepted Import inventory was not head-only.')
        candidate = candidates[0]
        if not isinstance(candidate, dict):
            raise AssertionError('The inventory head is malformed.')
        digest = candidate.get('sha256')
        name = self.by_hash.get(digest) if isinstance(digest, str) else None
        if name is None:
            raise AssertionError('Inventory changed the exact accepted source hash.')
        if before_request is not None:
            before_request()
        self.calls[name] += 1
        if self.failures[name] < QT_IMPORT_ENDURANCE_FAILURES_PER_SOURCE:
            if name == Path(self.scene.job.items[0].path).name:
                self.first_inventory_entered.set()
                remaining = max(0.0, self.scene.deadline - real_time.monotonic())
                if not self.first_inventory_release.wait(remaining):
                    raise TimeoutError('The fixture did not release its initial queue sample.')
            self.failures[name] += 1
            raise OSError(errno.ENETUNREACH, 'Fixture inventory network is unavailable.')
        endpoint = http_transport.upload_endpoint_candidates(upload_url)[0]
        return ({'action': 'inventory', 'checked': 1, 'existing': []}, endpoint)


def run_qt_endurance(
    scene: ImportScenePort, patches: ExitStack,
    profile_bytes: Callable[[Path], dict[str, JsonValue]],
) -> dict[str, JsonValue]:
    """Run one explicitly started Import through six virtual safe retries.

    Args:
        scene (ImportScenePort): Seeded unstarted six-source accepted job.
        patches (mock._patch): Parent-owned cleanup stack for native seams.
        profile_bytes (Callable[[Path], dict[str, JsonValue]]): Existing complete
            profile measurement excluding immutable source images.
    Returns:
        dict[str, JsonValue]: Original ordered receipts, owner metrics and retry ages.
    Raises:
        AssertionError: Any recovery action, source reorder or duplicate dispatch occurs.
        TimeoutError: A held physical worker or Activity writer misses its deadline.
    """
    if (len(scene.job.items) != QT_IMPORT_ENDURANCE_SOURCE_COUNT
            or any(item.state != 'queued' for item in scene.job.items)):
        raise AssertionError('Endurance requires six ordered unstarted accepted sources.')
    if scene.job.started_at != 0 or scene.job.restart_state is not None:
        raise AssertionError('Endurance source must have no previous run intent.')
    for item in scene.job.items:
        if (len(item.sha256) != 64 or not Path(item.path).is_file()
                or hashlib.sha256(Path(item.path).read_bytes()).hexdigest() != item.sha256):
            raise AssertionError('An original accepted source changed before Start.')

    application = QApplication([])
    actions = desktop_import_actions(
        scene.config_store, scene.config, lambda: scene.mode,
    )
    window = QtWindow(
        scene.profile, runtime.APP_VERSION, scene.config.gallery_url,
        scene.config.activity_history_limit, False, import_actions=actions,
    )
    flow = window.import_flow
    if flow is None or window._activity_writer is None:
        raise AssertionError('Qt Import or the optional Activity writer is unavailable.')
    activity_writer = window._activity_writer
    flow.set_admission_locked(False)
    window.show()
    window.show_page('import')
    application.processEvents()
    if window.operator.imports.layout_body.indexOf(flow) < 0 or not flow.isVisible():
        raise AssertionError('The real Import panel was not mounted in the visible workspace.')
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

    clock = ImportVirtualClock()
    probe = QtImportEnduranceProbe(window, clock.monotonic, profile_bytes)
    probe.hold_activity(patches)
    network = InventoryFaultBoundary(scene)
    patches.enter_context(mock.patch.object(
        http_transport, 'post_json_resolved', side_effect=network.post_json,
    ))
    original_queue_factory = manual_upload._import_queue_for_binding

    def virtual_queue(
        job: ImportJob, binding: str, linked_target: LinkedUploadTarget | None,
        *, scope: str | None = None,
    ) -> WatchQueueStore:
        """Attach the test clock to this actual Import queue owner only.

        Args:
            job (ImportJob): Exact job admitted through the visible Qt Start.
            binding (str): Current captured legacy destination fingerprint.
            linked_target (LinkedUploadTarget | None): No delegated target in
                this legacy-key fixture.
            scope (str | None): Existing optional scope passed by the worker.
        Returns:
            WatchQueueStore: Original queue owner with its virtual wall clock.
        """
        journal = original_queue_factory(job, binding, linked_target, scope=scope)
        journal.clock = clock.time
        return journal

    patches.enter_context(mock.patch.object(
        manual_upload, 'time', clock,
    ))
    patches.enter_context(mock.patch.object(
        watcher_worker, 'time', clock,
    ))
    patches.enter_context(mock.patch.object(
        manual_upload, '_import_queue_for_binding', side_effect=virtual_queue,
    ))

    worker_failure_events = [Event() for _item in scene.job.items]
    worker_failure_release = [Event() for _item in scene.job.items]
    original_failure_handler = watcher_worker.WatcherThread._handle_watch_failure

    def hold_after_retry_deadlines(
        consumer: watcher_worker.WatcherThread, item: WatchQueueItem,
        failure: Exception | None, phase: str,
    ) -> None:
        """Hold after the real failure handler stores both retry deadlines.

        Args:
            consumer (WatcherThread): Actual FIFO consumer owned by the Import.
            item (WatchQueueItem): Exact original source rejected before upload.
            failure (Exception | None): Real captured synthetic transport failure.
            phase (str): Actual worker phase classified by its owner.
        Returns:
            None: Restores the same Import after the test advances virtual clocks.
        Raises:
            TimeoutError: The parent driver did not release this exact retry.
        """
        original_failure_handler(consumer, item, failure, phase)
        name = Path(item.source.path).name
        if (phase != 'inventory' or not isinstance(failure, OSError)
                or network.failures.get(name) != QT_IMPORT_ENDURANCE_FAILURES_PER_SOURCE):
            return
        index = [Path(row.path).name for row in scene.job.items].index(name)
        worker_failure_events[index].set()
        remaining = max(0.0, scene.deadline - real_time.monotonic())
        if not worker_failure_release[index].wait(remaining):
            raise TimeoutError('Qt did not release the original inventory retry.')

    patches.enter_context(mock.patch.object(
        watcher_worker.WatcherThread, '_handle_watch_failure', hold_after_retry_deadlines,
    ))

    actions_at_start: list[str] = []
    recovery_actions: list[str] = []
    flow.start_button.clicked.connect(
        lambda _checked=False: actions_at_start.append('start'),
    )
    for action_name, button in (
        ('pause', flow.pause_button), ('resume', flow.resume_button),
        ('cancel', flow.cancel_button), ('retry', flow.retry_button),
    ):
        button.clicked.connect(
            lambda _checked=False, name=action_name: recovery_actions.append(name),
        )

    plan = ImportPlan(job=scene.job)
    flow._preflight_event('preflight_complete', {
        'plan': plan,
        'config_generation': scene.config._snapshot_token,
        'preflight_binding': scene.binding,
    })
    flow._refresh_actions()
    if not flow.start_button.isVisible() or not flow.start_button.isEnabled():
        raise AssertionError('The persisted preflight result did not enable visible Start.')
    warm_baseline = probe.sample()
    expected_paths = [str(Path(item.path)) for item in scene.job.items]
    start_monotonic = clock.monotonic()
    samples: list[dict[str, JsonValue]] = [{
        'phase': 'warm_baseline', 'virtual_day': 0,
        'virtual_elapsed_seconds': 0,
        'import_phase_age_seconds': 0,
        'last_useful_progress_age_seconds': None,
        'pending_count': 0,
        'pending_sources': [],
        'resource_metrics': warm_baseline,
    }]
    flow.start_button.click()
    if actions_at_start != ['start']:
        raise AssertionError('Exactly one visible Start action must admit the workload.')
    scene.observe(
        application.processEvents,
        lambda: flow._upload is not None and flow._upload.is_alive(),
        'the normal Start-admitted Import worker',
    )
    worker = flow._upload
    if worker is None:
        raise AssertionError('The real Start did not retain its upload worker.')
    original_names = [Path(item.path).name for item in scene.job.items]
    original_order = [item.id for item in scene.job.items]
    original_consumer: watcher_worker.WatcherThread | None = None

    try:
        scene.observe(
            application.processEvents, network.first_inventory_entered.is_set,
            'the first actual Import inventory request',
        )
        scene.observe(
            application.processEvents, probe.activity_entered.is_set,
            'the held Activity append during initial Import',
        )
        baseline_pulse = Event()
        QTimer.singleShot(0, baseline_pulse.set)
        scene.observe(
            application.processEvents, baseline_pulse.is_set,
            'Qt heartbeat during held initial network and Activity work',
        )
        first_journal = WatchQueueStore.read_journal(scene.journal_path)
        first_pending = first_journal.get('pending')
        first_rows = first_journal.get('items')
        if (first_pending != expected_paths or not isinstance(first_rows, list)
                or not isinstance(first_rows[0], dict)
                or not isinstance(first_rows[0].get('source'), dict)
                or first_rows[0]['source'].get('path') != expected_paths[0]
                or first_rows[0].get('state') != 'inventory'
                or scene.sent):
            raise AssertionError('Initial Import did not retain the exact full FIFO before failure.')
        baseline_metrics = probe.sample()
        baseline_activity = baseline_metrics.get('activity_writer')
        if not isinstance(baseline_activity, dict) or baseline_activity.get('writing') is not True:
            raise AssertionError('The real optional Activity writer was not held at baseline.')
        samples.append({
            'phase': 'baseline',
            'virtual_day': 0,
            'virtual_elapsed_seconds': clock.monotonic() - start_monotonic,
            'import_phase_age_seconds': clock.monotonic() - start_monotonic,
            'last_useful_progress_age_seconds': None,
            'pending_count': len(first_pending),
            'pending_sources': [Path(path).name for path in first_pending],
            'queue_head_state': first_rows[0]['state'],
            'queue_head_attempts': first_rows[0]['attempts'],
            'qt_heartbeat': True,
            'resource_metrics': baseline_metrics,
        })
        network.first_inventory_release.set()
        for index, name in enumerate(original_names):
            scene.observe(
                application.processEvents, worker_failure_events[index].is_set,
                f'the durable safe retry for {name}',
            )
            scene.observe(
                application.processEvents, probe.activity_entered.is_set,
                'the held real Activity append',
            )
            if flow._upload is not worker or not worker.is_alive():
                raise AssertionError('A retry replaced or lost the one Import worker.')
            consumer = worker._fifo_consumer
            if consumer is None or not worker.is_alive():
                raise AssertionError('The exact Import lost its shared FIFO consumer.')
            if original_consumer is None:
                original_consumer = consumer
            elif consumer is not original_consumer:
                raise AssertionError('A retry replaced the original FIFO consumer.')
            held_pulse = Event()
            QTimer.singleShot(0, held_pulse.set)
            scene.observe(
                application.processEvents, held_pulse.is_set,
                f'Qt heartbeat during held {name} network and Activity work',
            )
            journal = WatchQueueStore.read_journal(scene.journal_path)
            rows = journal.get('items')
            pending = journal.get('pending')
            if not isinstance(rows, list) or not isinstance(pending, list):
                raise AssertionError('The durable FIFO omitted its exact item projection.')
            expected_pending = [str(Path(item.path)) for item in scene.job.items[index:]]
            if pending != expected_pending:
                raise AssertionError('A retry changed the original accepted FIFO order.')
            if len(scene.sent) != index:
                raise AssertionError('An upload dispatched while its head retry was unresolved.')
            live_job = scene.saved()
            if [item.id for item in live_job.items] != original_order:
                raise AssertionError('The accepted job reordered during retry recovery.')
            if live_job.restart_state != 'running' or live_job.started_at <= 0:
                raise AssertionError('The exact visible Start intent was not durably active.')
            if (original_consumer is None
                    or original_consumer._last_receipt_sequence != index):
                raise AssertionError('Durable receipt progress differs from the accepted FIFO prefix.')
            expected_attempts = [1] * index + [0] * (len(original_names) - index)
            if [item.attempt_count for item in live_job.items] != expected_attempts:
                raise AssertionError('A safe inventory failure advanced an upload attempt.')
            row = next((candidate for candidate in rows
                        if isinstance(candidate, dict)
                        and isinstance(candidate.get('source'), dict)
                        and candidate['source'].get('path') == expected_pending[0]), None)
            if (not isinstance(row, dict) or row.get('state') != 'retry_wait'
                    or row.get('attempts') != 1):
                raise AssertionError('The exact queue head did not retain one retry outcome.')
            due_at = row.get('next_retry_at')
            monotonic_deadline = consumer._retry_monotonic_deadlines.get(
                str(row.get('item_id', '')),
            )
            if not isinstance(due_at, (int, float)) or not isinstance(
                    monotonic_deadline, (int, float)):
                raise AssertionError('The real failure owner omitted a retry deadline.')
            positive_wall_delay = due_at - clock.time()
            positive_monotonic_delay = monotonic_deadline - clock.monotonic()
            if positive_wall_delay <= 0 or positive_monotonic_delay <= 0:
                raise AssertionError('Retry was not scheduled in the future before aging.')
            requests_before_deadline = network.calls[name]
            if requests_before_deadline != 1:
                raise AssertionError('The safe inventory request repeated before its deadline.')

            # Keep the network handler blocked while both owner clocks age.
            clock.advance(QT_IMPORT_ENDURANCE_DAY_SECONDS)
            live_rows = WatchQueueStore.read_journal(scene.journal_path).get('items')
            if not isinstance(live_rows, list):
                raise AssertionError('The aged retry lost its durable queue projection.')
            pending_items = [
                item for item in live_rows
                if isinstance(item, dict) and item.get('state') not in ('acknowledged', 'skipped')
            ]
            oldest_source_time = min(
                float(item['source']['first_seen']) for item in pending_items
                if isinstance(item.get('source'), dict)
                and isinstance(item['source'].get('first_seen'), (int, float))
            )
            useful_progress_age = (
                None if consumer._last_receipt_monotonic is None else
                clock.monotonic() - consumer._last_receipt_monotonic
            )
            sample = probe.sample()
            event_metrics = sample.get('import_queue')
            activity_metrics = sample.get('activity_writer')
            if not isinstance(event_metrics, dict) or not isinstance(activity_metrics, dict):
                raise AssertionError('Qt owner metrics omitted Import or Activity state.')
            if activity_metrics.get('writing') is not True:
                raise AssertionError('The independent Activity writer was not held during retry.')
            import_owner_metrics = sample.get('import_workers')
            if (not isinstance(import_owner_metrics, dict)
                    or import_owner_metrics.get('live_count') != 1):
                raise AssertionError('A retry changed the single live Import worker count.')
            if (clock.time() - due_at <= 0
                    or clock.monotonic() - monotonic_deadline <= 0
                    or network.calls[name] != 1):
                raise AssertionError('The retry was not aged past both original deadlines.')
            samples.append({
                'phase': 'retry',
                'source': name,
                'virtual_day': index + 1,
                'qt_heartbeat': True,
                'virtual_elapsed_seconds': clock.monotonic() - start_monotonic,
                'import_phase_age_seconds': (
                    clock.monotonic() - consumer._diagnostic_phase_started_monotonic
                ),
                'last_useful_progress_age_seconds': useful_progress_age,
                'pending_count': len(pending_items),
                'pending_sources': [
                    str(Path(item['source']['path']).name)
                    for item in pending_items
                    if isinstance(item.get('source'), dict)
                    and isinstance(item['source'].get('path'), str)
                ],
                'queue_head_state': row['state'],
                'queue_head_attempts': row['attempts'],
                'queue_retry_due_at': due_at,
                'queue_retry_due_in_seconds': due_at - clock.time(),
                'monotonic_retry_due_in_seconds': (
                    monotonic_deadline - clock.monotonic()
                ),
                'scheduled_retry_delay_seconds': positive_wall_delay,
                'scheduled_monotonic_delay_seconds': positive_monotonic_delay,
                'oldest_pending_age_seconds': clock.time() - oldest_source_time,
                'requests_before_virtual_deadline': requests_before_deadline,
                'job_upload_attempts': expected_attempts,
                'dispatches': list(scene.sent),
                'live_import_worker': worker.is_alive(),
                'resource_metrics': sample,
            })
            worker_failure_release[index].set()

        scene.observe(
            application.processEvents,
            lambda: not worker.is_alive() and not flow.busy(),
            'all six original imports to settle',
        )
        final_job = scene.saved()
        final_journal = WatchQueueStore.read_journal(scene.journal_path)
        final_pending = final_journal.get('pending')
        probe.activity_release.set()
        def activity_and_queues_idle() -> bool:
            """Check public Activity flush and Import mailbox idle state.

            Returns:
                bool: Actual Activity and Import event queues are drained.
            """
            return activity_writer.poll_flush() is True and probe.import_events.empty()

        scene.observe(
            application.processEvents, activity_and_queues_idle,
            'the released optional Activity writer and drained Import mailbox',
        )
        final_sample = probe.sample()
        import_owner_metrics = final_sample.get('import_workers')
        receipts = [
            item for item in final_job.items
            if item.state == 'confirmed'
            and item.attempt_count == 1
            and item.server_result.get('uploaded') == 1
            and type(item.server_result.get('scanned')) is int
        ]
        expected_dispatches = [
            {'file': Path(item.path).name,
             'sha256': hashlib.sha256(Path(item.path).read_bytes()).hexdigest()}
            for item in final_job.items
        ]
        if (not isinstance(final_pending, list) or final_pending
                or [Path(item.path).name for item in final_job.items] != original_names
                or [item.attempt_count for item in final_job.items]
                != [1] * QT_IMPORT_ENDURANCE_SOURCE_COUNT
                or len(receipts) != QT_IMPORT_ENDURANCE_SOURCE_COUNT
                or scene.sent != expected_dispatches
                or {name: network.failures[name] for name in original_names}
                != {name: QT_IMPORT_ENDURANCE_FAILURES_PER_SOURCE for name in original_names}
                or network.calls != {name: 2 for name in original_names}
                or flow._upload is not None or flow.busy()
                or not activity_and_queues_idle()
                or not isinstance(import_owner_metrics, dict)
                or import_owner_metrics.get('live_count') != 0
                or final_job.restart_state != 'finished'
                or final_job.finished_at <= 0
                or actions_at_start != ['start']
                or recovery_actions):
            raise AssertionError('The endurance workload did not settle one exact receipt per source.')
        samples.append({
            'phase': 'final',
            'virtual_day': QT_IMPORT_ENDURANCE_SOURCE_COUNT,
            'virtual_elapsed_seconds': clock.monotonic() - start_monotonic,
            'import_phase_age_seconds': clock.monotonic() - start_monotonic,
            'last_useful_progress_age_seconds': (
                None if original_consumer is None
                or original_consumer._last_receipt_monotonic is None else
                clock.monotonic() - original_consumer._last_receipt_monotonic
            ),
            'pending_count': len(final_pending),
            'pending_sources': [],
            'resource_metrics': final_sample,
        })

        if probe.activity_hold_timed_out.is_set():
            raise TimeoutError('The optional Activity writer hold exceeded its bound.')
        fault_owners_remaining = sum(
            not release.is_set() for release in worker_failure_release
        ) + int(not network.first_inventory_release.is_set())
        if fault_owners_remaining != 0:
            raise AssertionError('A synthetic retry owner remained held at final settlement.')
        return {
            'workload_kind': 'initial_import',
            'job_id': final_job.id,
            'accepted_sources': original_names,
            'faults': dict(network.failures),
            'dispatches': list(scene.sent),
            'confirmed_receipts': len(receipts),
            'upload_attempts': [item.attempt_count for item in final_job.items],
            'recovery_actions': recovery_actions,
            'actions_at_start': actions_at_start,
            'samples': samples,
            'virtual_elapsed_seconds': clock.monotonic() - start_monotonic,
            'activity_writer': {
                'entered': probe.activity_entered.is_set(),
                'released': probe.activity_release.is_set(),
                'held_through_retry_samples': all(
                    sample.get('resource_metrics', {}).get('activity_writer', {}).get('writing') is True
                    for sample in samples if sample.get('phase') == 'retry'
                ),
            },
            'fault_owners_remaining': fault_owners_remaining,
            'settled': True,
            'prompt_count': len(scene.prompts),
        }
    finally:
        probe.activity_release.set()
        network.first_inventory_release.set()
        for release in worker_failure_release:
            release.set()
        worker = flow._upload
        if worker is not None and worker.is_alive():
            worker.stop()
            worker.join(max(0.0, scene.deadline - real_time.monotonic()))
        if not window._shutdown_done:
            window.exit_window()
            scene.observe(
                application.processEvents, lambda: window._shutdown_done,
                'ordinary Qt endurance window close',
            )
        window.deleteLater()
        application.sendPostedEvents(window, QEvent.Type.DeferredDelete.value)
        application.quit()
