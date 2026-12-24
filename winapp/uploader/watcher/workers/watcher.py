# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/workers/watcher.py
# Module Type: Windows Watcher Worker
# Purpose: Observe a configured folder and drain its durable FIFO upload queue.
# Responsibilities:
#   - Coordinate Watcher scans, retry state, linked transport and recovery.
#   - Preserve one-use continuation admission and retained capture boundaries.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own the background Watcher that scans and uploads stable files."""

import hashlib
import json
import logging
from random import random
import os
import re
import stat
import tempfile
import threading
import time
import uuid
from dataclasses import asdict, dataclass, replace
from pathlib import Path
from typing import Any, Callable, Dict, Iterable, Literal, Optional, Tuple

from ... import http_transport
from ...diagnostics import (
    capture_watch_incident, update_watch_incident_result,
)
from ...http_transport import UploadPreparationError
from ...discovery import (
    WatchDirectorySignal, discover_watch_sources_partial,
)
from ...flight_jobs import connection_binding, read_document
from ...http_transport import GalleryKeyRedirectError
from ...linking import (
    LINKING_GALLERY_ID_MAX,
    LinkingRefreshRejected,
    LinkingResponseError,
)
from ...linking.core import (
    LinkingTransportObservation,
    LinkingTransportObserver,
)
from ...localization import gettext, gettext_noop
from ...mode_admission import LEGACY_UPLOAD_STATES
from ...mode_coordinator import (
    CoordinatedWork,
    GuiModeOwner,
    ModeConfigPort,
    ModeCoordinatorError,
)
from ...retry_timing import bounded_retry_delay
from ...models import JsonValue, PhotoUploadIdentity
from ...simconnect_location import (
    SIMCONNECT_NOT_RUNNING_MESSAGE,
    SimConnectCameraClient,
)
from ...windows_game_processes import msfs_running
from ...watcher.queue import (
    WATCH_QUEUE_RECONCILE_SECONDS,
    WATCH_QUEUE_STABILITY_MIN_SECONDS,
    QueueAdmissionCapacityError,
    WatchQueueItem,
    WatchSource,
    WatchQueueStore,
    WatchRecoveryError,
    observe_watch_source,
)
from ...watcher.recovery import (
    PREVIEW_MAX_BYTES,
    WatchRecoveryCoordinator,
    WatchRecoveryRemote,
    WatchRecoverySnapshot,
)
from ...watcher.health import (
    WATCH_HEALTH_NO_PROGRESS_SECONDS, WatchConsumerProgressPhase,
    WatchHealthFacts, WatchHealthLeaseFact, WatchHealthRecoveryOwner,
    WatchProducerPhase, WatchRecoveryState, project_watch_health,
)
from ...watcher.profile import (
    active_capture_journal_witness,
    arm_active_capture_scope,
    capacity_handoff_overlaps,
    record_capacity_handoff,
    record_unverified_capacity_handoff,
    release_completed_active_capture_scope,
)
from ...linked_upload import (
    LinkedTargetLease,
    LinkedTargetLeaseError,
    LinkedThumbnail,
    LinkedUploadTarget,
    UploadPipelineLease,
    _FileSegment,
    _file_segment,
    delete_verified_linked_source,
    read_verified_linked_source,
    verify_linked_source,
)
# Purpose: Bound authorized gallery traversal used only for a recovery preview.
# Type: int. Units: pages. Scope: one recovery dialog's observation fallback.
# Consumers: WatcherThread.load_watch_recovery_remote.
# Rationale: An incomplete catalogue is reported unavailable instead of guessed latest.
WATCH_RECOVERY_PREVIEW_PAGE_LIMIT = 32
# Purpose: Stop admitting recovery preview pages after the elapsed budget.
# Type: float. Units: seconds. Scope: one recovery dialog's observation fallback.
# Consumers: WatcherThread.load_watch_recovery_remote.
# Rationale: One active media request retains its own session timeout; larger
#   traversals are reported unavailable instead of delaying explicit review.
WATCH_RECOVERY_PREVIEW_TIME_LIMIT_SECONDS = 15.0

from .. import runtime, state as watcher_state
from ..capture_session import (
    CaptureEvent, CaptureEvents, offer_capture_observation,
    publish_capture_control,
)
from . import common as watch_common, thumbnails

ForceFinishAdmission = Literal[
    'admitted', 'worker_unavailable', 'finalizer_unavailable',
]
WatchProducerRecoveryStrategy = Literal[
    'wake_discovery', 'restart_producer', 'reload_journal',
    'retain_owner', 'retry_consumer',
]

# Purpose: Bound safe supervisor exception categories emitted to diagnostics.
# Type: int. Units: characters. Scope: one exception-class label.
# Consumers: _safe_supervisor_error_category.
# Rationale: Error types are useful diagnostics; messages and locals are private.
SUPERVISOR_ERROR_TYPE_NAME_LIMIT = 64


def _safe_supervisor_error_category(failure: BaseException) -> str:
    """Return a bounded exception class label without its message or locals.

    Args:
        failure (BaseException): Exception caught at a supervision boundary.
    Returns:
        str: ASCII identifier bounded to the configured type-name limit.
    """
    category = type(failure).__name__
    if not category.isascii() or not category.isidentifier():
        return 'UnknownError'
    return category[:SUPERVISOR_ERROR_TYPE_NAME_LIMIT] or 'UnknownError'


WatchProducerRecoveryResult = Literal[
    'recovering', 'recovered', 'retained', 'failed', 'cancelled',
]
WatchQueueFaultOwner = Literal['producer', 'consumer']


class PhotoOperationReceiptUnknown(RuntimeError):
    """Keep automatic observation bound to a reservation the server cannot currently prove."""


# Purpose: Poll update pause without changing Stop's cutoff fence.
# Type: float. Units: seconds. Scope: one watcher scan-interval wait.
# Consumers: WatcherThread._run_owned. Rationale: bounded responsiveness while
# keeping update pause independent from drain_event and stop_event.
WATCHER_UPDATE_PAUSE_POLL_SECONDS = 0.1
# Purpose: Keep liveness checks independent from the upload consumer and Qt lane.
# Type: float. Units: seconds. Scope: one active Watcher capture supervisor.
# Consumers: WatcherThread._supervise_capture_producer.
# Rationale: One-second observation is well below the 60-second health budget
#   while leaving producer, consumer and filesystem work on their own owners.
WATCHER_PRODUCER_SUPERVISION_POLL_SECONDS = 1.0
# Purpose: Pace repeated local discovery, journal and producer restart attempts.
# Type: float. Units: seconds. Scope: one Watcher producer failure streak.
# Consumers: WatcherThread._producer_retry_delay.
# Rationale: Exponential local backoff capped at 30 seconds avoids recovery
#   storms while periodically retrying retained source work without network I/O.
WATCHER_PRODUCER_RETRY_BASE_SECONDS = 1.0
WATCHER_PRODUCER_RETRY_MAX_SECONDS = 30.0
WATCHER_PRODUCER_RETRY_EXPONENT_LIMIT = 5
# Purpose: Retry a failed native directory signal while periodic scans continue.
# Type: float. Units: seconds. Scope: one Watcher folder notification handle.
# Consumers: WatcherThread._produce_photographs.
# Rationale: A 30-second handle retry does not gate the existing one-second
#   reconciliation fallback and bounds native handle creation after OS faults.
WATCHER_SIGNAL_RETRY_SECONDS = 30.0
# Purpose: Space retained-owner observations and the one startup sharing retry.
# Type: float. Units: seconds. Scope: one retained Watcher worker wait.
# Consumers: WatcherThread._run_owned, WatcherThread._record_failure.
# Rationale: A quarter second keeps observation responsive without busy polling;
# the same owner retains its leases while a transient Windows reader can close.
WATCHER_OWNER_WAIT_POLL_SECONDS = 0.25
# Purpose: Require the host to durably consume the one-use update checkpoint
# before a resumed watcher may begin its first scan or dispatch.
# Type: float; Units: seconds; Scope: one prepared Watcher continuation.
# Consumers: WatcherThread._run_owned. Rationale: 15 seconds covers ordinary
# Qt event handling while bounding a lost host acknowledgement.
WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS = 15.0
# Structural Win32 FILE_ATTRIBUTE_REPARSE_POINT mask used by path checks.
# Type: int. Units: attribute bitmask. Scope: update continuation paths.
# Consumers: WatcherThread._validate_continuation_path. Rationale: older Python
# builds do not expose the stat module constant, so retain the documented ABI bit.
WATCHER_REPARSE_POINT_ATTRIBUTE = getattr(stat, 'FILE_ATTRIBUTE_REPARSE_POINT', 0x0400)


@dataclass(frozen=True)
class WatcherLifecycleSnapshot:
    """Expose publication and physical-owner state without journal access.

    Fields distinguish requested intent, durable readback, live transport and
    worker teardown. Error strings contain only fixed phase names or exception
    class names and never include paths, credentials or server response text.
    """

    retained_stop_requested: bool
    retained_stop_publishing: bool
    retained_stop_durable: bool
    retained_stop_error: str
    force_finish_requested: bool
    force_finish_publishing: bool
    force_finish_durable: bool
    force_finish_error: str
    physical_transport_active: bool | None
    worker_active: bool
    lease_release_started: bool
    lifecycle_phase: str | None = None
    lifecycle_started_monotonic: float | None = None
    lifecycle_failed: bool = False
    lifecycle_durable: bool | None = None
    discovery_incomplete: bool = False
    discovery_reason: str | None = None
    discovery_checkpoint_monotonic: float | None = None




class WatcherThread(threading.Thread):
    """
    Background worker that scans, uploads, and reports status events.

    The worker uses polling rather than OS-specific filesystem notifications.
    Polling is less elegant, but it is robust on Windows network folders, synced
    folders, camera import folders, and other locations where notification APIs
    can behave inconsistently.
    """

    def __init__(
        self, config: watcher_state.WatcherConfig, events: CaptureEvents,
        linked_target: Optional[LinkedUploadTarget] = None,
        once_work: Optional[CoordinatedWork] = None,
        gui_admission: Optional[Tuple[GuiModeOwner, ModeConfigPort]] = None,
        watch_folder_override: Optional[Path] = None,
        watch_recursive_override: Optional[bool] = None,
    ) -> None:
        """
        Create a watcher worker.

        Args:
            config (WatcherConfig): Runtime configuration captured when the
                worker starts.
            events (CaptureEvents): Thread-safe FIFO used to deliver lossless
                control callbacks and replaceable presentation observations.
            linked_target (Optional[LinkedUploadTarget]): Captured delegated
                destination, or None for the existing API-key workflow.
            once_work (Optional[CoordinatedWork]): Admitted once-mode work to
                recheck before each request; None for ordinary GUI workers.
            gui_admission (Optional[Tuple[GuiModeOwner, ModeConfigPort]]): GUI
                owner and port for this exact captured worker configuration.
            watch_folder_override (Optional[Path]): Previously admitted drain
                folder, or None for the captured configuration folder.
            watch_recursive_override (Optional[bool]): Previously admitted drain
                recursion choice, or None for the captured setting.

        Returns:
            None: Create a watcher worker.
        """
        super().__init__(daemon=True)
        self.config = config
        self.linked_target = linked_target
        self._once_work = once_work
        self._gui_admission = gui_admission
        self._watch_folder_override = watch_folder_override
        self._watch_recursive_override = watch_recursive_override
        self._fresh_start = False
        self.events = events
        self.stop_event = threading.Event()
        self.update_pause_event = threading.Event()
        self._linked_lease = (LinkedTargetLease(watcher_state.CONFIG_DIR, linked_target.binding())
                              if linked_target is not None else None)
        # New legacy work never reads or rewrites the old unbound history.
        self.state: Optional[watcher_state.LinkedUploadState] = None
        self.stability = watch_common.FileStabilityTracker(config.stable_seconds)
        self.remote_inventory = http_transport.RemoteInventorySession(
            config.inventory_refresh_seconds, self.emit, linked_target,
            once_work.checkpoint if once_work is not None else None,
        )
        self.remote_skipped_paths: Set[Tuple[Path, str]] = set()
        self._legacy_failed_paths: Dict[Tuple[Path, str], Tuple[int, float]] = {}
        self.initial_paths: Set[Path] = set()
        self._admission_lock = threading.RLock()
        self.initial_captured = False
        self.accepted_paths: Set[Path] = set()
        self.drain_event = threading.Event()
        self.drain_only = False
        self.drain_manifest: Optional[Path] = None
        self.drain_requested_at = 0.0
        self.drain_started_monotonic = 0.0
        self.drain_error = ""
        self._continuation_gate: threading.Event | None = None
        self._diagnostic_phase = 'startup'
        self._diagnostic_phase_started_monotonic: float | None = time.monotonic()
        self._initialize_queue_runtime()
        self.simconnect_client = SimConnectCameraClient(config.simconnect_dll_path, event_sink=self.emit)
        # Publish a complete snapshot by assignment; the UI never probes SimConnect.
        self.simconnect_diagnostics = self.simconnect_client.diagnostics_snapshot()

    def _initialize_queue_runtime(self) -> None:
        """Create complete local producer/consumer coordination without disk access.

        Returns:
            None: Initializes fresh events, queue ownership and transfer observers.
        """
        self._queue: WatchQueueStore | None = None
        self._producer_thread: threading.Thread | None = None
        self._producer_control_lock = threading.Lock()
        self._producer_generation = 0
        self._producer_restart_attempts = 0
        self._producer_restart_not_before_monotonic = 0.0
        self._producer_exit_observed_generation = 0
        self._discovery_retry_attempts = 0
        self._producer_signal_error_code: int | None = None
        self._producer_signal_error_reported = False
        self._producer_supervisor_stop = threading.Event()
        self._producer_supervisor_wake = threading.Event()
        self._producer_supervisor_thread: threading.Thread | None = None
        self._producer_supervisor_error_reported = False
        self._consumer_supervisor_error_reported = False
        self._worker_generation_id = uuid.uuid4().hex
        self._active_watch_incident_id: str | None = None
        self._active_watch_incident_generation = 0
        self._active_watch_incident_strategy: str | None = None
        self._active_watch_incident_result: WatchProducerRecoveryResult | None = None
        self._active_watch_incident_verified_baseline: float | None = None
        self._producer_recovery_wake_generation = 0
        self._incident_capture_warning_emitted = False
        self._producer_stop = threading.Event()
        self._producer_wake = threading.Event()
        self._consumer_wake = threading.Event()
        self._refresh_lock = threading.Lock()
        self._scan_lock = threading.Lock()
        self._producer_error = ''
        self._discovery_incomplete = False
        self._discovery_failure_counts: Dict[str, int] = {}
        self._queue_persistence_error = ''
        self._queue_persistence_state_lock = threading.Lock()
        self._queue_persistence_fault_generation = 0
        self._queue_persistence_fault_owner: WatchQueueFaultOwner | None = None
        self._consumer_incident_id: str | None = None
        self._consumer_incident_progress_baseline: tuple[
            float | None, WatchConsumerProgressPhase | None,
        ] | None = None
        self._consumer_incident_retained = False
        self._consumer_recovery_state: WatchRecoveryState | None = None
        self._ownership_cleanup_error = ''
        self._profile_lease_failure: WatchHealthLeaseFact | None = None
        self._target_lease_failure: WatchHealthLeaseFact | None = None
        self._queue_projection_lock = threading.Lock()
        self._latest_queue_projection: Dict[str, Any] | None = None
        self._queue_projection_sequence = 0
        self._published_queue_projection_sequence = 0
        self._presentation_event_drop_warned = False
        self._capacity_warning_emitted = False
        self._retry_monotonic_deadlines: dict[str, float] = {}
        self._reported_retry: tuple[str, str, str, int | None, str] | None = None
        self._reported_source_boundary: tuple[str, str] | None = None
        self._producer_heartbeat_monotonic: float | None = None
        self._producer_started_monotonic: float | None = None
        self._producer_phase: WatchProducerPhase | None = None
        self._producer_phase_started_monotonic: float | None = None
        self._producer_scan_started_monotonic: float | None = None
        self._last_completed_scan_monotonic: float | None = None
        self._last_completed_scan_wall: float | None = None
        self._last_verified_scan_monotonic: float | None = None
        self._last_verified_scan_wall: float | None = None
        self._consecutive_scan_failures = 0
        self._last_successful_scan_monotonic: float | None = None
        self._last_successful_scan_wall: float | None = None
        self._last_complete_scan_evidence: tuple[
            tuple[int, int], int, float,
        ] | None = None
        self._armed_root_identity: tuple[int, int] | None = None
        self._last_admitted_wall: float | None = None
        self._last_admitted_monotonic: float | None = None
        self._consumer_heartbeat_monotonic: float | None = None
        self._consumer_progress_key: tuple[str, int] | None = None
        self._consumer_progress_rank = -1
        self._consumer_progress_monotonic: float | None = None
        self._consumer_progress_wall: float | None = None
        self._consumer_progress_phase: WatchConsumerProgressPhase | None = None
        self._producer_recovery_state: WatchRecoveryState | None = None
        self._last_receipt_monotonic: float | None = None
        self._last_receipt_wall: float | None = None
        self._last_receipt_sequence = 0
        self._last_terminal_monotonic: float | None = None
        self._last_terminal_wall: float | None = None
        self._last_terminal_sequence = 0
        self._first_pending_monotonic: float | None = None
        self._health_head_item_id = ''
        self._pipeline_held = False
        self._lifecycle_wait = ''
        self._lifecycle_phase: str | None = None
        self._lifecycle_started_monotonic: float | None = None
        self._lifecycle_failed = False
        self._lifecycle_durable: bool | None = None
        self._discovery_reason: str | None = None
        self._discovery_checkpoint_monotonic: float | None = None
        self._discovery_started_monotonic: float | None = None
        self._health_facts = WatchHealthFacts()
        self._refresh_pending = False
        self._pending_transport: threading.Event | None = None
        self._transport_active = threading.Event()
        self._linking_transport_generation = 0
        self._linking_transport_observation: tuple[
            int, LinkingTransportObservation,
        ] | None = None
        self._active_queue_item: WatchQueueItem | None = None
        self._watch_dispatch_started = False
        self._dispatch_permitted: Callable[[], bool] | None = None
        self._dispatch_refused_for_intent = threading.Event()
        self._dispatch_observer: Optional[Callable[[], None]] = None
        self._ack_observer: Optional[Callable[[Dict[str, JsonValue]], None]] = None
        self._last_upload_payload: Dict[str, JsonValue] = {}
        self._client_thumbnail_preference = True
        self._initial_hash_attempted: Set[str] = set()
        self._initial_fingerprint_lock = threading.Lock()
        self._initial_fingerprint_ready = threading.Event()
        self._initial_fingerprint_result: tuple[WatchSource | None, str | None] | None = None
        self._initial_fingerprint_thread: threading.Thread | None = None
        self._expected_source_hashes: Dict[str, str] = {}
        self._queue_directory_override: Optional[Path] = None
        self._recovery_review_only = False
        self._saved_decision_retry_at = 0.0
        self._saved_decision_failures = 0
        self._saved_decision_refused_id: str | None = None
        self._continue_retained = False
        self._force_stop_requested = threading.Event()
        self._force_finish_requested = threading.Event()
        self._force_finish_publishing = threading.Event()
        self._force_finish_publication_done = threading.Event()
        self._force_finish_publication_done.set()
        self._force_finish_cutoff = 0.0
        self._force_finish_operation_id = 0
        self._retained_stop_publishing = threading.Event()
        self._retained_stop_publication_done = threading.Event()
        self._retained_stop_publication_done.set()
        self._retained_stop_cutoff = 0.0
        self._retained_stop_publication_error = ''
        self._force_finish_publication_error = ''
        self._retained_stop_durable = False
        self._force_finish_durable = False
        self._keep_sources_after_stop = False
        self._recovery_gate = threading.Lock()
        self._force_finish_lease_lock = threading.RLock()
        self._lease_release_started = False
        self._pipeline_lease: UploadPipelineLease | None = None
        self.recovery_coordinator: WatchRecoveryCoordinator | None = None

    def stop(self) -> None:
        """Request cancellation while retaining the durable photograph queue.

        Returns:
            None: Stops observation without acknowledging unfinished files.
        """
        with self._admission_lock:
            self.stop_event.set()

    def request_factory_reset_stop(self) -> None:
        """Stop capture and prevent new dispatch or late source deletion.

        Returns:
            None: Wakes both loops while an already admitted transport keeps
                its owner until the actual request ends.
        """
        self._keep_sources_after_stop = True
        self._force_stop_requested.set()
        self.stop_event.set()
        self._producer_stop.set()
        self._signal_producer_wake()
        self._consumer_wake.set()

    def request_update_pause(self) -> None:
        """Finish the current photo operation and pause before another path.

        Returns:
            None: Requests a resumable pause without setting Stop cutoff,
                freezing the queue or interrupting an in-flight acknowledgement.
        """
        pause_event = getattr(self, 'update_pause_event', None)
        if pause_event is not None:
            lock = getattr(self, '_admission_lock', None)
            if lock is None:
                pause_event.set()
            else:
                with lock:
                    pause_event.set()

    def admit_continuation(self) -> bool:
        """Release a resumed watcher only after its nonce is durably consumed.

        Returns:
            bool: True when a continuation gate opened; False when Stop,
                drain or update pause already prevents safe admission. An
                ordinary watcher without a gate is admitted unchanged.
        """
        gate = getattr(self, '_continuation_gate', None)
        if gate is None:
            return True
        with self._admission_lock:
            if gate.is_set():
                return True
            if (self.stop_event.is_set() or self.drain_event.is_set()
                    or self._update_pause_requested()):
                return False
            gate.set()
        return True

    def _update_pause_requested(self) -> bool:
        """Read the independent update pause without changing Stop state.

        Returns:
            bool: True when the worker must leave its current scan boundary.
                Missing state is treated as unpaused for older isolated fixtures.
        """
        pause_event = getattr(self, 'update_pause_event', None)
        return pause_event is not None and pause_event.is_set()

    @staticmethod
    def _validate_continuation_path(
        value: str, folder: Path, recursive: bool,
    ) -> Path:
        """Validate one persisted path against the original scan boundary.

        Args:
            value (str): Absolute path recorded by the original watcher.
            folder (Path): Exact original watched folder.
            recursive (bool): Original recursion setting.

        Returns:
            Path: Original lexical path after proving it resolves within scope.

        Raises:
            ValueError: The path is relative, redirected, nested out of scope
                or cannot be verified through its existing components.
        """
        candidate = Path(value)
        try:
            if not candidate.is_absolute():
                raise ValueError("Continuation path is not absolute.")
            root = folder.resolve(strict=True)
            if (folder.is_symlink()
                    or not folder.is_dir()
                    or getattr(folder.lstat(), 'st_file_attributes', 0)
                    & WATCHER_REPARSE_POINT_ATTRIBUTE):
                raise ValueError("Continuation folder is redirected.")
            resolved = candidate.resolve(strict=False)
            if (resolved == root or not resolved.is_relative_to(root)
                    or (not recursive and resolved.parent != root)):
                raise ValueError("Continuation path escaped its original folder.")
            # Resolve containment canonically, but walk the persisted lexical
            # spelling. Windows may expand an 8.3 ancestor in `resolve()`.
            lexical_root = Path(os.path.abspath(folder))
            cursor = Path(os.path.abspath(candidate))
            if cursor != lexical_root and lexical_root not in cursor.parents:
                raise ValueError("Continuation path escaped its original folder.")
            while True:
                try:
                    info = cursor.lstat()
                except FileNotFoundError:
                    pass
                else:
                    if (stat.S_ISLNK(info.st_mode)
                            or getattr(info, 'st_file_attributes', 0)
                            & WATCHER_REPARSE_POINT_ATTRIBUTE):
                        raise ValueError("Continuation path is redirected.")
                if cursor == lexical_root:
                    break
                cursor = cursor.parent
            return candidate
        except (OSError, RuntimeError):
            raise ValueError("Continuation path could not be verified.") from None

    def configure_drain(
        self, directory: Path, initial: Iterable[Path] | None,
        resume: bool = False, *, continuation: bool = False,
        fresh_start: bool = False,
    ) -> None:
        """Persist photograph admission before starting the watcher thread.

        Args:
            directory (Path): Connection-bound flight session workspace.
            initial (Iterable[Path] | None): Captured startup exclusions, or
                None to capture the initial folder on the worker before REC.
            resume (bool): Restore the original accepted session without
                recapturing exclusions or inventing a Finish cutoff.
            continuation (bool): Restore an exact unfinished update continuation
                while retaining its unfrozen original admission boundary.
            fresh_start (bool): Admit a new Qt capture after its complete initial
                scan, while preserving historical queue evidence separately.

        Returns:
            None: Binds a durable queue without scanning historical files.

        Raises:
            ValueError: Resume state, folder, recursion or source paths do not
                match the original captured boundary.
        """
        if continuation and not resume:
            raise ValueError('Update continuation requires an existing drain manifest.')
        if fresh_start and resume:
            raise ValueError('A fresh capture cannot resume an older queue.')
        self._fresh_start = fresh_start
        continuation_row: Dict[str, Any] | None = None
        if continuation:
            manifest = directory / "watch-drain.json"
            continuation_row = read_document(manifest)
            captured_folder = (
                getattr(self, '_watch_folder_override', None)
                or Path(self.config.watched_folder)
            )
            recursive_override = getattr(self, '_watch_recursive_override', None)
            captured_recursive = (
                self.config.watch_recursive
                if recursive_override is None else recursive_override
            )
            stored_folder = continuation_row.get('folder')
            # Windows Path equality normalizes slash spelling but keeps this
            # exact lexical boundary; canonical containment and reparse checks
            # below remain independent and unchanged.
            same_folder = (
                isinstance(stored_folder, str)
                and Path(stored_folder) == Path(captured_folder)
            )
            cutoff = continuation_row.get('cutoff')
            initial_values = continuation_row.get('initial')
            pending_values = continuation_row.get('pending')
            if (type(continuation_row.get('schema_version')) is not int
                    or continuation_row.get('schema_version') not in (1, 2)
                    or not same_folder
                    or type(captured_recursive) is not bool
                    or continuation_row.get('recursive') is not captured_recursive
                    or continuation_row.get('initial_captured') is not True
                    or continuation_row.get('frozen') is not False
                    or type(cutoff) not in (int, float) or cutoff != 0
                    or continuation_row.get('error') != ''):
                raise ValueError('Update continuation no longer matches its original boundary.')
            if (not isinstance(initial_values, list)
                    or any(not isinstance(value, str) for value in initial_values)
                    or not isinstance(pending_values, list)
                    or any(not isinstance(value, str) for value in pending_values)
                    or (continuation_row['schema_version'] == 1 and (
                        len(set(initial_values)) != len(initial_values)
                        or len(set(pending_values)) != len(pending_values)
                        or set(initial_values).intersection(pending_values)))):
                raise ValueError('Update continuation path history needs review.')
            for value in (*initial_values, *pending_values):
                self._validate_continuation_path(
                    value, captured_folder, captured_recursive,
                )
        if self.linked_target is not None:
            if self._linked_lease is None:
                raise ValueError('Linked upload lease is unavailable.')
            try:
                self._linked_lease.acquire()
            except LinkedTargetLeaseError as exc:
                self._target_lease_failure = WatchHealthLeaseFact(
                    "target", exc.reason, exc.stage,
                    observed_monotonic=time.monotonic(),
                )
                raise
            try:
                state = watcher_state.LinkedUploadState(self.linked_target)
                if resume and not state.preexisting:
                    raise ValueError('Linked upload history is missing; review before recovery.')
                if not resume:
                    # Record destination-owned history before accepting a file.
                    state.save()
                self.state = state
            except Exception:
                self._linked_lease.release()
                raise
        self.drain_manifest = directory / "watch-drain.json"
        folder = (getattr(self, '_watch_folder_override', None)
                  or Path(self.config.watched_folder)).absolute()
        recursive = getattr(self, '_watch_recursive_override', None)
        if recursive is None:
            recursive = self.config.watch_recursive
        binding = (self.linked_target.binding() if self.linked_target is not None
                   else connection_binding(http_transport.normalize_upload_url(self.config.gallery_url),
                                           self.config.api_key.strip()))
        if resume:
            witness = active_capture_journal_witness(directory, binding)
            if witness is not None:
                self._armed_root_identity = (
                    witness.folder_device, witness.folder_inode,
                )
        else:
            try:
                folder_info = folder.stat()
                self._armed_root_identity = (
                    int(folder_info.st_dev), int(folder_info.st_ino),
                )
            except OSError:
                self._armed_root_identity = None
        self._queue = WatchQueueStore(
            self.drain_manifest, binding, folder, recursive,
            scope=(self.linked_target.session.approved_scope()
                   if self.linked_target is not None else ''),
        )
        active_scope_armed = False
        try:
            if resume:
                self._queue.restore()
            else:
                # Persist only an empty shell first. An explicit initial list
                # is not made authoritative until source-scope protection reads
                # back, so an arm failure cannot swallow it as baseline history.
                self._queue.initialize(None)
            if self.drain_manifest.parent.parent == watcher_state.CONFIG_DIR / 'flights':
                # Arm after the empty journal is durable but before the worker
                # can establish the first baseline or accept a source.
                arm_active_capture_scope(
                    watcher_state.CONFIG_DIR, directory, binding,
                    self._queue.scope, folder, recursive,
                    str(self._queue.data.get('session_id', '')),
                    allow_historical_overlap=fresh_start,
                )
                active_scope_armed = True
            if not resume and initial is not None:
                observations = [
                    observe_watch_source(path, time.time()) for path in initial
                ]
                self._queue.capture_initial(observations)
            if active_scope_armed:
                witness = active_capture_journal_witness(directory, binding)
                if witness is None:
                    raise OSError(
                        'Active capture scope was not verified after arming.'
                    )
                self._armed_root_identity = (
                    witness.folder_device, witness.folder_inode,
                )
            elif not resume and not fresh_start:
                # Direct isolated/legacy callers have no active-scope witness;
                # preserve their established lexical-directory compatibility.
                try:
                    folder_info = folder.stat()
                    self._armed_root_identity = (
                        int(folder_info.st_dev), int(folder_info.st_ino),
                    )
                except OSError:
                    self._armed_root_identity = None
        except Exception:
            if self._linked_lease is not None:
                self._linked_lease.release()
            raise
        self._admission_lock = self._queue.lock
        self.initial_paths = {Path(value) for value in self._queue.data['initial']}
        self.initial_captured = self._queue.data['initial_captured'] is True
        self._continuation_gate = threading.Event() if continuation else None
        self.drain_requested_at = float(self._queue.data['cutoff'])
        self.drain_only = self.drain_requested_at > 0
        if self.drain_only:
            self.drain_event.set()
            self.drain_started_monotonic = time.monotonic()
        if self._queue.force_finished or self._queue.data.get('retained_stop') is True:
            self._retained_stop_durable = (
                self._queue.data.get('retained_stop') is True
            )
            self._force_finish_durable = self._queue.force_finished
            self._set_lifecycle_phase(None, durable=True)
        self.persist_drain()

    def persist_drain(self) -> None:
        """Retain current queue evidence without reordering or inventing a cutoff.

        Returns:
            None: Refreshes the compatibility count and retains current failures.
        """
        journal = getattr(self, '_queue', None)
        if journal is not None:
            with journal.lock:
                self.accepted_paths = {Path(item.source.path) for item in journal.items()
                                       if item.state not in ('acknowledged', 'skipped')}
                if self.drain_error:
                    journal.record_error(self.drain_error)

    def acknowledge_photo(
        self,
        path: Path,
        disposition: str = 'uploaded',
        *,
        expected_item: WatchQueueItem | None = None,
    ) -> None:
        """Acknowledge only the current head after durable positive disposition.

        Args:
            path (Path): Exact source path belonging to the current queue head.
            disposition (str): Uploaded or duplicate positive disposition.
            expected_item (WatchQueueItem | None): Optional pinned FIFO witness
                for internal pipeline callers; path-only direct callers retain
                their compatibility entry point.

        Returns:
            None: Persists acknowledgement before exposing the following item.

        Raises:
            ValueError: The path or pinned generation is not the current head.
            OSError: Durable acknowledgement cannot be confirmed.
        """
        journal = self._queue
        if journal is None:
            raise ValueError('Only the oldest accepted photograph can be acknowledged.')
        with journal.lock:
            item = journal.head()
            if (item is None or item.source.path != str(path)
                    or expected_item is not None
                    and (item.item_id, item.sequence, item.source.signature)
                    != (expected_item.item_id, expected_item.sequence,
                        expected_item.source.signature)):
                raise ValueError(
                    'Only the pinned oldest accepted generation can be acknowledged.'
                )
            journal.update(
                item, state='acknowledged', reason='', next_retry_at=0.0,
                disposition=disposition,
            )
        self._reported_retry = None
        self._last_terminal_monotonic = time.monotonic()
        self._last_terminal_wall = time.time()
        self._last_terminal_sequence = item.sequence
        if disposition in ('uploaded', 'confirmed_by_receipt'):
            self._last_receipt_monotonic = self._last_terminal_monotonic
            self._last_receipt_wall = self._last_terminal_wall
            self._last_receipt_sequence = item.sequence
            self._record_consumer_progress(item, 'receipt_confirmed')
        else:
            self._record_consumer_progress(item, 'terminal_disposition')
        self.persist_drain()
        self.emit_queue_snapshot()
        self._signal_producer_wake()

    def emit_queue_snapshot(self) -> None:
        """Publish exact session, scan, intent and dispatch state without UI access.

        Returns:
            None: Queues counts, flight/queue identities, cutoff, last scan,
                durable head phase, current transport identity and retained
                progress diagnostics.
        """
        journal = getattr(self, '_queue', None)
        if journal is None:
            return
        projection_sequence = 0
        with journal.lock:
            items = journal.items()
            self.accepted_paths = {
                Path(item.source.path) for item in items
                if item.state not in ('acknowledged', 'skipped')
            }
            head = next((item for item in items
                         if item.state not in ('acknowledged', 'skipped')), None)
            detail = {
                'worker': self, 'queued_count': len(self.accepted_paths),
                'acknowledged_count': sum(
                    item.state == 'acknowledged' for item in items
                ),
                'skipped_count': sum(item.state == 'skipped' for item in items),
                'session_id': journal.data['session_id'],
                'flight_session_id': (
                    self.drain_manifest.parent.name
                    if self.drain_manifest is not None else ''
                ),
                'target_binding': journal.binding,
                'finish_intent': bool(journal.data.get('cutoff')),
                'force_finished': journal.force_finished,
                'force_finished_at': journal.force_finished_at,
                'intent': (
                    'force_finished' if journal.force_finished else
                    'finish' if journal.data.get('cutoff') else 'capture'
                ),
                'snapshot_at': time.time(),
                'cutoff': journal.data['cutoff'],
                'last_scan_generation': journal.scan_generation,
                'completed': journal.data.get('completed') is True,
                'head_id': head.item_id if head is not None else '',
                'head_sequence': head.sequence if head is not None else 0,
                'head_file': Path(head.source.path).name if head is not None else '',
                'head_phase': head.phase if head is not None else '',
                'photo_operation_retry': bool(head is not None and head.photo_operation_gallery_id and head.state == 'retry_wait'),
                'state': ('blocked' if self._queue_persistence_error
                          or self._ownership_cleanup_error
                          or journal.data.get('order_verified') is not True
                          else head.state if head is not None else 'idle'),
                'reason': (self._ownership_cleanup_error
                           or self._queue_persistence_error or self._producer_error
                           or str(journal.data.get('error') or '')
                           or (head.reason if head is not None else '')),
                'producer_error': self._producer_error,
                'discovery_incomplete': self._discovery_incomplete,
                'discovery_failure_counts': dict(self._discovery_failure_counts),
                'discovery_reason': self._discovery_reason,
                'discovery_checkpoint_monotonic': self._discovery_checkpoint_monotonic,
                'queue_persistence_error': self._queue_persistence_error,
                'ownership_cleanup_error': self._ownership_cleanup_error,
                'retry_at': head.next_retry_at if head is not None else 0.0,
                'last_scan': journal.last_scan_at,
                'last_progress': journal.data['last_change_at'],
                'last_failure': journal.data['last_failure'],
                'consumer_heartbeat_monotonic': self._consumer_heartbeat_monotonic,
                'producer_heartbeat_monotonic': self._producer_heartbeat_monotonic,
                'last_successful_scan_monotonic': self._last_successful_scan_monotonic,
                'last_successful_scan_wall': self._last_successful_scan_wall,
                'last_receipt_monotonic': self._last_receipt_monotonic,
                'last_receipt_wall': self._last_receipt_wall,
                'last_journal_publication_monotonic': (
                    journal.last_publication_monotonic
                ),
                'last_journal_publication_wall': journal.last_publication_wall,
                'consumer_progress_monotonic': self._consumer_progress_monotonic,
                'consumer_progress_wall': self._consumer_progress_wall,
                'consumer_progress_phase': self._consumer_progress_phase,
                'last_terminal_monotonic': self._last_terminal_monotonic,
                'last_terminal_wall': self._last_terminal_wall,
                'producer_running': bool(self._producer_thread is not None
                                         and self._producer_thread.is_alive()),
                'dispatch_active': bool(
                    self._transport_active.is_set()
                    or self._pending_transport is not None
                    and not self._pending_transport.is_set()
                ),
                'active_item_id': (
                    self._active_queue_item.item_id
                    if self._active_queue_item is not None else ''
                ),
                'active_item_sequence': (
                    self._active_queue_item.sequence
                    if self._active_queue_item is not None else 0
                ),
                'force_finish_pending': self._force_finish_requested.is_set(),
                'retained_stop_publication_error': self._retained_stop_publication_error,
                'force_finish_publication_error': self._force_finish_publication_error,
                'consumer_phase': self._diagnostic_phase,
                'lifecycle_wait': self._lifecycle_wait,
                'transport_physical_active': self._physical_transport_state(),
            }
            terminal = [item for item in items
                        if item.state in ('acknowledged', 'skipped')]
            receipts = [item for item in items if item.state == 'acknowledged'
                        and item.disposition in ('uploaded', 'confirmed_by_receipt')]
            latest_terminal = max(terminal, key=lambda item: item.disposition_at,
                                  default=None)
            latest_receipt = max(receipts, key=lambda item: item.disposition_at,
                                 default=None)
            if head is None:
                self._health_head_item_id = ''
                self._first_pending_monotonic = None
            elif head.item_id != self._health_head_item_id:
                self._health_head_item_id = head.item_id
                self._first_pending_monotonic = time.monotonic()
            detail.update({
                'last_terminal_sequence': (
                    latest_terminal.sequence if latest_terminal is not None else 0
                ),
                'last_terminal_disposition': (
                    latest_terminal.disposition if latest_terminal is not None else ''
                ),
                'last_terminal_persisted_wall': (
                    latest_terminal.disposition_at if latest_terminal is not None else 0.0
                ),
                'last_receipt_sequence': (
                    latest_receipt.sequence if latest_receipt is not None else 0
                ),
                'last_receipt_disposition': (
                    latest_receipt.disposition if latest_receipt is not None else ''
                ),
                'last_receipt_persisted_wall': (
                    latest_receipt.disposition_at if latest_receipt is not None else 0.0
                ),
            })
            self._health_facts = WatchHealthFacts(
                producer_phase=self._producer_phase,
                producer_started_monotonic=self._producer_started_monotonic,
                producer_heartbeat_monotonic=self._producer_heartbeat_monotonic,
                producer_phase_started_monotonic=(
                    self._producer_phase_started_monotonic
                ),
                producer_scan_started_monotonic=(
                    self._producer_scan_started_monotonic
                ),
                last_completed_scan_monotonic=(
                    self._last_completed_scan_monotonic
                ),
                last_completed_scan_wall=self._last_completed_scan_wall,
                last_verified_scan_monotonic=(
                    self._last_verified_scan_monotonic
                ),
                last_verified_scan_wall=self._last_verified_scan_wall,
                consecutive_scan_failures=self._consecutive_scan_failures,
                last_successful_scan_wall=self._last_successful_scan_wall,
                last_successful_scan_monotonic=self._last_successful_scan_monotonic,
                last_journal_publication_monotonic=(
                    journal.last_publication_monotonic
                ),
                last_journal_publication_wall=journal.last_publication_wall,
                last_admitted_wall=self._last_admitted_wall,
                last_admitted_monotonic=self._last_admitted_monotonic,
                last_confirmed_upload_wall=(
                    self._last_receipt_wall if self._last_receipt_wall is not None
                    else latest_receipt.disposition_at if latest_receipt is not None else None
                ),
                last_confirmed_upload_monotonic=(
                    self._last_receipt_monotonic
                    if latest_receipt is not None
                    and latest_receipt.sequence == self._last_receipt_sequence else None
                ),
                last_terminal_disposition_wall=(
                    latest_terminal.disposition_at if latest_terminal is not None else None
                ),
                last_terminal_disposition_monotonic=(
                    self._last_terminal_monotonic
                    if latest_terminal is not None
                    and latest_terminal.sequence == self._last_terminal_sequence else None
                ),
                first_pending_monotonic=self._first_pending_monotonic,
                consumer_phase=self._diagnostic_phase,
                consumer_phase_started_monotonic=(
                    self._diagnostic_phase_started_monotonic
                ),
                consumer_heartbeat_monotonic=self._consumer_heartbeat_monotonic,
                consumer_progress_monotonic=self._consumer_progress_monotonic,
                consumer_progress_wall=self._consumer_progress_wall,
                consumer_progress_phase=self._consumer_progress_phase,
                recovery_state=self._producer_recovery_state,
                head_state=head.state if head is not None else 'idle',
                head_phase=head.phase if head is not None else None,
                photo_operation_retry=bool(head is not None and head.photo_operation_gallery_id and head.state == 'retry_wait'),
                pending_count=sum(
                    item.state not in ('acknowledged', 'skipped') for item in items
                ),
                retry_at_wall=head.next_retry_at if head is not None else None,
                retry_monotonic_deadline=(
                    self._retry_monotonic_deadlines.get(head.item_id)
                    if head is not None else None
                ),
                http_status=head.http_status if head is not None else None,
                physical_transport_active=self._health_physical_transport_state(),
                transport_phase=self._health_facts.transport_phase,
                transport_phase_started_monotonic=(
                    self._health_facts.transport_phase_started_monotonic
                ),
                transport_request_started=(
                    self._health_facts.transport_request_started
                ),
                receipt_state=(
                    'unknown' if self._queue_persistence_error else
                    'confirmed' if latest_receipt is not None else 'none'
                ),
                producer_failure=bool(self._producer_error),
                journal_failure=bool(self._queue_persistence_error),
                lifecycle_wait=bool(self._lifecycle_wait),
                pipeline_held=(self._pipeline_held
                               if self._pipeline_lease is not None else None),
                capture_active=bool(
                    not self.stop_event.is_set() and not self.drain_event.is_set()
                    and journal.data.get('retained_stop') is not True
                ),
                finish_active=self.drain_event.is_set(),
                retained_stop=journal.data.get('retained_stop') is True,
            )
            self._queue_projection_sequence += 1
            projection_sequence = self._queue_projection_sequence
        with self._queue_projection_lock:
            if projection_sequence < self._published_queue_projection_sequence:
                return
            self._published_queue_projection_sequence = projection_sequence
            lifecycle = self.lifecycle_snapshot()
            detail.update({
                'consumer_phase': self._diagnostic_phase,
                'lifecycle_wait': self._lifecycle_wait,
                'dispatch_active': bool(
                    self._transport_active.is_set()
                    or self._pending_transport is not None
                    and not self._pending_transport.is_set()
                ),
                'transport_physical_active': self._physical_transport_state(),
                'force_finish_pending': self._force_finish_requested.is_set(),
                'retained_stop_publication_error': self._retained_stop_publication_error,
                'force_finish_publication_error': self._force_finish_publication_error,
                'ownership_cleanup_error': self._ownership_cleanup_error,
                'retained_stop_requested': lifecycle.retained_stop_requested,
                'retained_stop_publishing': lifecycle.retained_stop_publishing,
                'retained_stop_durable': lifecycle.retained_stop_durable,
                'retained_stop_error': lifecycle.retained_stop_error,
                'force_finish_requested': lifecycle.force_finish_requested,
                'force_finish_publishing': lifecycle.force_finish_publishing,
                'force_finish_durable': lifecycle.force_finish_durable,
                'force_finish_error': lifecycle.force_finish_error,
                'worker_active': lifecycle.worker_active,
                'lease_release_started': lifecycle.lease_release_started,
                'lifecycle_phase': lifecycle.lifecycle_phase,
                'lifecycle_started_monotonic': lifecycle.lifecycle_started_monotonic,
                'lifecycle_failed': lifecycle.lifecycle_failed,
                'lifecycle_durable': lifecycle.lifecycle_durable,
                'discovery_incomplete': lifecycle.discovery_incomplete,
                'discovery_reason': lifecycle.discovery_reason,
                'discovery_checkpoint_monotonic': (
                    lifecycle.discovery_checkpoint_monotonic
                ),
            })
            if lifecycle.retained_stop_durable:
                detail['retained_stop'] = True
                detail['finish_intent'] = True
                detail['cutoff'] = self._retained_stop_cutoff
                detail['intent'] = 'finish'
            if lifecycle.retained_stop_error or lifecycle.force_finish_error:
                detail['state'] = 'blocked'
                detail['reason'] = (
                    'Watcher publication failed; error type='
                    + (lifecycle.retained_stop_error or lifecycle.force_finish_error)
                )
            if self._ownership_cleanup_error:
                detail['state'] = 'blocked'
                detail['reason'] = self._ownership_cleanup_error
            self._latest_queue_projection = dict(detail)
            self._publish_observation({'kind': 'watch_queue', 'payload': detail})

    def health_snapshot(self) -> WatchHealthFacts:
        """Return cached redacted worker facts without queue or filesystem access.

        Returns:
            WatchHealthFacts: Immutable heartbeat, scan, disposition, head,
                producer, transport, lease and lifecycle facts from the latest
                projection. Lease diagnostics are immutable memory reads only.
        """
        observation = getattr(self, '_linking_transport_observation', None)
        current_observation = (
            observation[1]
            if observation is not None
            and observation[0] == getattr(self, '_linking_transport_generation', 0)
            else None
        )
        observation_active = (
            current_observation is not None
            and not current_observation.operation_finished.is_set()
        )
        pipeline_diagnostic = (
            self._pipeline_lease.diagnostic
            if self._pipeline_lease is not None else None
        )
        profile_lease = self._profile_lease_failure or (
            WatchHealthLeaseFact(
                "profile", pipeline_diagnostic.reason,
                pipeline_diagnostic.stage,
                pipeline_diagnostic.held_since_monotonic,
            )
            if pipeline_diagnostic is not None else
            WatchHealthLeaseFact("profile", "unknown", None)
        )
        target_diagnostic = (
            self._linked_lease.diagnostic
            if self._linked_lease is not None else None
        )
        target_lease = (
            self._target_lease_failure
            if self._target_lease_failure is not None else
            WatchHealthLeaseFact("target", "not_applicable", None)
            if self.linked_target is None else
            WatchHealthLeaseFact(
                "target", target_diagnostic.reason, target_diagnostic.stage,
                target_diagnostic.held_since_monotonic,
            )
            if target_diagnostic is not None else
            WatchHealthLeaseFact("target", "unknown", None)
        )
        producer_recovery_state = self._producer_recovery_state
        consumer_recovery_state = self._consumer_recovery_state
        if producer_recovery_state is not None:
            recovery_owner: WatchHealthRecoveryOwner = 'producer'
            recovery_state = producer_recovery_state
        elif consumer_recovery_state is not None:
            recovery_owner = 'consumer'
            recovery_state = consumer_recovery_state
        else:
            recovery_owner = 'none'
            recovery_state = None
        journal = self._queue
        publication = (
            journal.last_verified_publication
            if journal is not None else (None, None)
        )
        return replace(
            self._health_facts,
            producer_phase=self._producer_phase,
            producer_started_monotonic=self._producer_started_monotonic,
            producer_heartbeat_monotonic=self._producer_heartbeat_monotonic,
            producer_phase_started_monotonic=(
                self._producer_phase_started_monotonic
            ),
            producer_scan_started_monotonic=(
                self._producer_scan_started_monotonic
            ),
            last_completed_scan_monotonic=self._last_completed_scan_monotonic,
            last_completed_scan_wall=self._last_completed_scan_wall,
            last_verified_scan_monotonic=self._last_verified_scan_monotonic,
            last_verified_scan_wall=self._last_verified_scan_wall,
            last_admitted_monotonic=self._last_admitted_monotonic,
            consecutive_scan_failures=self._consecutive_scan_failures,
            last_journal_publication_monotonic=publication[0],
            last_journal_publication_wall=publication[1],
            consumer_phase=self._diagnostic_phase,
            consumer_phase_started_monotonic=(
                self._diagnostic_phase_started_monotonic
            ),
            consumer_heartbeat_monotonic=self._consumer_heartbeat_monotonic,
            consumer_progress_monotonic=self._consumer_progress_monotonic,
            consumer_progress_wall=self._consumer_progress_wall,
            consumer_progress_phase=self._consumer_progress_phase,
            recovery_state=recovery_state,
            recovery_owner=recovery_owner,
            producer_failure=bool(self._producer_error),
            journal_failure=bool(self._queue_persistence_error),
            lifecycle_wait=bool(self._lifecycle_wait),
            capture_active=bool(not self.stop_event.is_set()
                                and not self.drain_event.is_set()
                                and not self._health_facts.retained_stop),
            finish_active=self.drain_event.is_set(),
            retained_stop=self._health_facts.retained_stop,
            physical_transport_active=(
                current_observation.transport_started
                and not current_observation.operation_finished.is_set()
                if current_observation is not None else
                self._health_physical_transport_state()
            ),
            transport_phase=(
                current_observation.step if observation_active else None
            ),
            transport_phase_started_monotonic=(
                current_observation.step_started_monotonic
                if observation_active else None
            ),
            transport_request_started=(
                current_observation.request_started
                if observation_active else None
            ),
            lifecycle_phase=self._lifecycle_phase,
            lifecycle_started_monotonic=self._lifecycle_started_monotonic,
            lifecycle_failed=self._lifecycle_failed,
            lifecycle_durable=self._lifecycle_durable,
            discovery_incomplete=self._discovery_incomplete,
            discovery_reason=self._discovery_reason,
            discovery_checkpoint_monotonic=self._discovery_checkpoint_monotonic,
            discovery_started_monotonic=self._discovery_started_monotonic,
            pipeline_held=(self._pipeline_held
                           if self._pipeline_lease is not None else None),
            lease_facts=(profile_lease, target_lease),
        )

    def _observe_linking_transport(
        self, generation: int, observation: LinkingTransportObservation,
    ) -> None:
        """Cache exact linked transport phase and its completion witness.

        Args:
            observation (LinkingTransportObservation): Redacted phase and exact
                completion Event from one linked upload transport owner.
            generation (int): Watcher-local request generation which rejects
                observations arriving after a later request has begun.

        Returns:
            None: Updates immutable health facts without I/O or shared locks.
        """
        if generation != getattr(self, '_linking_transport_generation', 0):
            return
        self._linking_transport_observation = (generation, observation)

    def _new_linking_transport_observer(self) -> LinkingTransportObserver:
        """Start one passive linked-transport observation generation.

        Returns:
            LinkingTransportObserver: Callback that caches only observations
                belonging to the exact upload generation it was created for.
        """
        self._linking_transport_generation = getattr(
            self, '_linking_transport_generation', 0,
        ) + 1
        generation = self._linking_transport_generation
        self._linking_transport_observation = None

        def observe(observation: LinkingTransportObservation) -> None:
            """Retain one matching transport snapshot without touching owners.

            Args:
                observation (LinkingTransportObservation): Fixed step and
                    actual operation completion witness.

            Returns:
                None: Ignores stale generations and stores no request data.
            """
            self._observe_linking_transport(generation, observation)

        return observe

    def lifecycle_snapshot(self) -> WatcherLifecycleSnapshot:
        """Read publication and owner state without the queue or journal lock.

        Returns:
            WatcherLifecycleSnapshot: Requested and durable retained-stop and
                Force Finish state, publication errors, physical transport,
                worker liveness and lease-release admission.
        """
        return WatcherLifecycleSnapshot(
            retained_stop_requested=bool(self._retained_stop_cutoff),
            retained_stop_publishing=self._retained_stop_publishing.is_set(),
            retained_stop_durable=self._retained_stop_durable,
            retained_stop_error=self._retained_stop_publication_error,
            force_finish_requested=self._force_finish_requested.is_set(),
            force_finish_publishing=self._force_finish_publishing.is_set(),
            force_finish_durable=self._force_finish_durable,
            force_finish_error=self._force_finish_publication_error,
            physical_transport_active=self._physical_transport_state(),
            worker_active=self.is_alive(),
            lease_release_started=self._lease_release_started,
            lifecycle_phase=self._lifecycle_phase,
            lifecycle_started_monotonic=self._lifecycle_started_monotonic,
            lifecycle_failed=self._lifecycle_failed,
            lifecycle_durable=self._lifecycle_durable,
            discovery_incomplete=self._discovery_incomplete,
            discovery_reason=self._discovery_reason,
            discovery_checkpoint_monotonic=self._discovery_checkpoint_monotonic,
        )

    def _physical_transport_state(self) -> bool | None:
        """Report event-proven physical completion without guessing from age.

        Returns:
            bool | None: True for an unfinished completion event, False when
                idle, or None while dispatch is active without its own witness.
        """
        pending = self._pending_transport
        if pending is not None and not pending.is_set():
            return True
        if self._transport_active.is_set():
            return None
        return False

    def _health_physical_transport_state(self) -> bool | None:
        """Report network completion separately from caller receipt processing.

        Returns:
            bool | None: Event-proven transport activity/completion, or unknown
                while a dispatch caller has no transport completion witness.
        """
        observation = getattr(self, '_linking_transport_observation', None)
        if (observation is not None
                and observation[0] == getattr(self, '_linking_transport_generation', 0)):
            if not observation[1].transport_started:
                return False
            return not observation[1].operation_finished.is_set()
        pending = self._pending_transport
        if pending is not None:
            return not pending.is_set()
        if self._transport_active.is_set():
            return None
        return False

    def _set_lifecycle_wait(self, owner: str) -> None:
        """Publish a supervised owner wait without releasing its lease.

        Args:
            owner (str): Stable local owner phase, or empty after completion.

        Returns:
            None: Updates cached health and the existing queue projection.
        """
        if self._lifecycle_wait == owner:
            return
        self._lifecycle_wait = owner
        if owner:
            self._set_diagnostic_phase('shutdown_wait')
            lifecycle_owner = {
                'retained_stop_publication': 'retained_stop_publication',
                'force_finish_publication': 'force_finish_publication',
                'producer_exit': 'producer_exit',
                'physical_transport_exit': 'physical_transport_completion',
                'physical_transport_completion': 'physical_transport_completion',
                'recovery_decision_exit': 'recovery_decision_exit',
            }.get(owner)
            if lifecycle_owner is not None:
                self._set_lifecycle_phase(lifecycle_owner)
        elif self._lifecycle_phase in {
                'producer_exit', 'physical_transport_completion',
                'recovery_decision_exit', 'ownership_cleanup',
        } and not self._lifecycle_failed:
            self._set_lifecycle_phase(None)
        self._health_facts = replace(
            self._health_facts, lifecycle_wait=bool(owner),
            consumer_phase=self._diagnostic_phase,
        )
        self._publish_lifecycle_projection_safely()

    def _set_lifecycle_phase(
        self, phase: str | None, *, failed: bool = False,
        durable: bool | None = None,
    ) -> None:
        """Update cached lifecycle owner facts without reading durable state.

        Args:
            phase (str | None): Stable lifecycle owner or None after completion.
            failed (bool): Whether the current publication or cleanup failed.
            durable (bool | None): Durable readback result when applicable.

        Returns:
            None: Resets the monotonic onset only when the owner changes.
        """
        if phase != self._lifecycle_phase:
            self._lifecycle_phase = phase
            self._lifecycle_started_monotonic = (
                time.monotonic() if phase is not None else None
            )
        self._lifecycle_failed = failed
        self._lifecycle_durable = durable
        self._health_facts = replace(
            self._health_facts,
            lifecycle_phase=phase,
            lifecycle_started_monotonic=self._lifecycle_started_monotonic,
            lifecycle_failed=failed,
            lifecycle_durable=durable,
        )

    def _set_discovery_state(
        self, incomplete: bool, reason: str | None = None,
    ) -> None:
        """Cache redacted discovery health and its in-process checkpoint.

        Args:
            incomplete (bool): Whether the latest reconciliation is incomplete.
            reason (str | None): Stable reason ID, never a path or exception text.

        Returns:
            None: Updates lock-free health facts from worker-owned memory.
        """
        was_incomplete = self._discovery_incomplete
        self._discovery_incomplete = incomplete
        self._discovery_reason = reason if incomplete else None
        self._discovery_checkpoint_monotonic = (
            time.monotonic() if incomplete else None
        )
        if incomplete and not was_incomplete:
            self._discovery_started_monotonic = time.monotonic()
        elif not incomplete:
            self._discovery_started_monotonic = None
        if incomplete and self._lifecycle_phase is None:
            self._set_lifecycle_phase('discovery')
        elif not incomplete and self._lifecycle_phase == 'discovery':
            self._set_lifecycle_phase(None)
        self._health_facts = replace(
            self._health_facts,
            discovery_incomplete=incomplete,
            discovery_reason=reason if incomplete else None,
            discovery_checkpoint_monotonic=(
                self._discovery_checkpoint_monotonic
            ),
            discovery_started_monotonic=self._discovery_started_monotonic,
        )

    def _set_diagnostic_phase(self, phase: str) -> None:
        """Record the onset of a new consumer phase for independent age display.

        Args:
            phase (str): Stable non-secret consumer owner phase.

        Returns:
            None: Keeps phase onset separate from heartbeat/progress timestamps.
        """
        if phase != self._diagnostic_phase:
            self._diagnostic_phase = phase
            self._diagnostic_phase_started_monotonic = time.monotonic()
            self._health_facts = replace(
                self._health_facts,
                consumer_phase=phase,
                consumer_phase_started_monotonic=(
                    self._diagnostic_phase_started_monotonic
                ),
            )

    def _set_producer_phase(self, phase: WatchProducerPhase) -> None:
        """Record the producer's shared typed phase and its monotonic onset.

        Args:
            phase (WatchProducerPhase): Active capture producer phase.
        Returns:
            None: Keeps phase duration separate from heartbeat and scan evidence.
        """
        if phase != self._producer_phase:
            self._producer_phase = phase
            self._producer_phase_started_monotonic = time.monotonic()

    def _record_consumer_progress(
        self,
        item: WatchQueueItem,
        phase: WatchConsumerProgressPhase,
    ) -> None:
        """Record one distinct FIFO head milestone, never a heartbeat/retry.

        Args:
            item (WatchQueueItem): Exact durable head whose stage advanced.
            phase (WatchConsumerProgressPhase): Fixed meaningful progress stage.
        Returns:
            None: Updates cached monotonic and wall evidence only for a new
                head/milestone pair; repeated same-stage retries do not reset it.
        """
        phases: tuple[WatchConsumerProgressPhase, ...] = (
            'head_selected', 'stability_verified', 'source_prepared',
            'inventory_complete', 'dispatch_recorded', 'receipt_confirmed',
            'terminal_disposition',
        )
        key = (item.item_id, item.sequence)
        rank = phases.index(phase)
        if (key == self._consumer_progress_key
                and rank <= self._consumer_progress_rank):
            return
        self._consumer_progress_key = key
        self._consumer_progress_rank = rank
        self._consumer_progress_monotonic = time.monotonic()
        self._consumer_progress_wall = time.time()
        self._consumer_progress_phase = phase

    def _armed_root_identity_issue(
        self, observed: tuple[int, int] | None,
    ) -> str | None:
        """Classify unavailable versus positively changed armed root identity.

        Args:
            observed (tuple[int, int] | None): Current physical device/inode,
                or None when the root could not be verified.
        Returns:
            str | None: Exact localized retry/reconnect guidance, or None when
                the armed identity matches or legacy/direct mode has no witness.
        """
        expected = self._armed_root_identity
        if expected is None:
            return None
        if observed is None:
            return gettext_noop(
                'Check access to the watched folder. WinApp will retry automatically.'
            )
        if observed != expected:
            return gettext_noop(
                'Reconnect the original watched folder. Pending uploads are kept.'
            )
        return None

    def _seed_pending_stability(self) -> None:
        """Start monotonic quiet intervals for all unresolved queue sources.

        Returns:
            None: Observes eligible pending paths concurrently so FIFO recovery
                does not add one full stability wait per photo.
        """
        journal = self._queue
        if journal is None:
            return
        for item in journal.items():
            if item.state not in ('acknowledged', 'skipped'):
                self.stability.observe(Path(item.source.path))

    def _restore_initial_publication(
        self, observations: list[WatchSource],
    ) -> bool:
        """Resolve ambiguous initial-boundary publication through exact restore.

        Args:
            observations (list[WatchSource]): Exact complete scan whose initial
                boundary may have reached disk before its writer reported failure.
        Returns:
            bool: True if that exact boundary is durably present; False only for
                the verified unchanged empty shell, safe for a fresh rescan.
        Raises:
            OSError: Journal restore cannot establish its durable bytes.
            ValueError: A different or partial boundary now owns this session.
        """
        journal = self._queue
        if journal is None:
            raise ValueError('Watcher has no initial capture journal.')
        journal.restore(for_close=True, read_only=True)
        data = journal.data
        expected_paths = [source.path for source in observations]
        expected_sources = [asdict(source) for source in observations]
        if data.get('initial_captured') is True:
            if (data.get('initial') != expected_paths
                    or data.get('initial_sources') != expected_sources):
                raise ValueError('Initial capture publication changed its exact scan.')
            return True
        if (data.get('initial_captured') is False
                and data.get('initial') == []
                and data.get('initial_sources') == []
                and data.get('items') == []
                and data.get('pending') == []
                and data.get('force_finished') is not True
                and data.get('retained_stop') is not True):
            return False
        raise ValueError('Initial capture journal is not an empty or exact boundary.')

    def _activate_initial_boundary(self, observations: list[WatchSource]) -> None:
        """Expose only a confirmed startup boundary to the running capture.

        Args:
            observations (list[WatchSource]): Exact complete initial scan already
                confirmed in the current durable journal.
        Returns:
            None: Sets the in-memory baseline and retains any concurrent Finish.
        """
        self.initial_paths = {Path(value.path) for value in observations}
        self.initial_captured = True
        self._producer_error = ''
        if self.drain_event.is_set() or self.stop_event.is_set():
            self.drain_only = True

    def _publish_lifecycle_projection_safely(self) -> None:
        """Keep optional lifecycle telemetry from interrupting owner signals.

        Returns:
            None: Logs projection failure while preserving in-memory status.
        """
        try:
            self._publish_lifecycle_projection()
        except Exception:  # noqa: BLE001
            logging.warning('Watcher lifecycle telemetry could not be published.')

    def _publish_lifecycle_projection(self) -> None:
        """Publish lifecycle state from memory without entering the journal lock.

        Returns:
            None: Refreshes replaceable UI telemetry while durable writers may
                still own the queue journal.
        """
        with self._queue_projection_lock:
            latest = self._latest_queue_projection
            detail = dict(latest) if latest is not None else None
            if detail is None:
                return
            lifecycle = self.lifecycle_snapshot()
            detail.update({
                'consumer_phase': self._diagnostic_phase,
                'lifecycle_wait': self._lifecycle_wait,
                'dispatch_active': bool(
                    self._transport_active.is_set()
                    or self._pending_transport is not None
                    and not self._pending_transport.is_set()
                ),
                'transport_physical_active': self._physical_transport_state(),
                'force_finish_pending': self._force_finish_requested.is_set(),
                'retained_stop_publication_error': self._retained_stop_publication_error,
                'force_finish_publication_error': self._force_finish_publication_error,
                'ownership_cleanup_error': self._ownership_cleanup_error,
                'retained_stop_requested': lifecycle.retained_stop_requested,
                'retained_stop_publishing': lifecycle.retained_stop_publishing,
                'retained_stop_durable': lifecycle.retained_stop_durable,
                'retained_stop_error': lifecycle.retained_stop_error,
                'force_finish_requested': lifecycle.force_finish_requested,
                'force_finish_publishing': lifecycle.force_finish_publishing,
                'force_finish_durable': lifecycle.force_finish_durable,
                'force_finish_error': lifecycle.force_finish_error,
                'worker_active': lifecycle.worker_active,
                'lease_release_started': lifecycle.lease_release_started,
                'lifecycle_phase': lifecycle.lifecycle_phase,
                'lifecycle_started_monotonic': lifecycle.lifecycle_started_monotonic,
                'lifecycle_failed': lifecycle.lifecycle_failed,
                'lifecycle_durable': lifecycle.lifecycle_durable,
                'discovery_incomplete': lifecycle.discovery_incomplete,
                'discovery_reason': lifecycle.discovery_reason,
                'discovery_checkpoint_monotonic': (
                    lifecycle.discovery_checkpoint_monotonic
                ),
            })
            if lifecycle.retained_stop_durable:
                detail['retained_stop'] = True
                detail['finish_intent'] = True
                detail['cutoff'] = self._retained_stop_cutoff
                detail['intent'] = 'finish'
            if lifecycle.retained_stop_error or lifecycle.force_finish_error:
                detail['state'] = 'blocked'
                detail['reason'] = (
                    'Watcher publication failed; error type='
                    + (lifecycle.retained_stop_error or lifecycle.force_finish_error)
                )
            if self._ownership_cleanup_error:
                detail['state'] = 'blocked'
                detail['reason'] = self._ownership_cleanup_error
            self._publish_observation({'kind': 'watch_queue', 'payload': detail})

    def request_drain(self) -> None:
        """Persist one user Finish cutoff while allowing active acknowledgement.

        Returns:
            None: Wakes local reconciliation and consumer without cancelling HTTP.
        """
        with self._admission_lock:
            if not self.drain_event.is_set():
                self.drain_requested_at = time.time()
                self.drain_started_monotonic = time.monotonic()
                if self._queue is None:
                    raise RuntimeError('Watcher has no durable capture journal.')
                self._queue.finish(self.drain_requested_at)
                self.drain_event.set()
                self.drain_only = True
        self._signal_producer_wake()
        self._consumer_wake.set()

    def request_refresh(self) -> None:
        """Coalesce a manual rescan without changing retry or transport ownership.

        Returns:
            None: Schedules discovery only for a nonterminal session; never starts
                Finish or reopens a force-finished queue.
        """
        if (self._force_finish_durable or self._force_finish_requested.is_set()
                or self._force_finish_publishing.is_set()
                or self._queue is not None
                and self._queue.data.get('force_finished') is True):
            self._publish_observation((
                'warning', gettext_noop(
                    'Force-finished queue is retained and cannot be refreshed.'
                ),
            ))
            return
        with self._refresh_lock:
            if self._refresh_pending:
                merged = True
            else:
                self._refresh_pending = True
                merged = False
        if merged:
            self._signal_producer_wake()
            self._consumer_wake.set()
            self._publish_observation((
                'info', gettext_noop(
                    'Queue refresh merged with the pending request.'
                ),
            ))
            return
        self._signal_producer_wake()
        self._consumer_wake.set()
        self._publish_observation((
            'info', gettext_noop(
                'Queue refresh requested; FIFO and retry deadlines retained.'
            ),
        ))

    def _record_queue_persistence_fault(
        self,
        message: str,
        *,
        owner: WatchQueueFaultOwner = 'consumer',
    ) -> int:
        """Advance the journal fault revision before publishing its error state.

        Args:
            message (str): Fixed local explanation without user paths or secrets.
            owner (WatchQueueFaultOwner): Owner that observed the failure.
                A consumer failure survives subsequent producer failures until
                the consumer verifies the exact journal after physical exit.
        Returns:
            int: Exact fault revision that a later durable recovery must match.
        """
        with self._queue_persistence_state_lock:
            self._queue_persistence_fault_generation += 1
            if self._queue_persistence_fault_owner != 'consumer' or owner == 'consumer':
                self._queue_persistence_error = message
                self._queue_persistence_fault_owner = owner
            return self._queue_persistence_fault_generation

    def _queue_persistence_fault_revision(self) -> int:
        """Read the current journal fault generation without touching the journal.

        Returns:
            int: Monotonic in-process revision for stale-clear rejection.
        """
        with self._queue_persistence_state_lock:
            return self._queue_persistence_fault_generation

    def _clear_queue_persistence_fault(
        self,
        revision: int,
        *,
        owner: WatchQueueFaultOwner | None = None,
    ) -> bool:
        """Clear only the exact fault whose durable journal evidence was checked.

        Args:
            revision (int): Fault generation captured before restore/publication.
            owner (WatchQueueFaultOwner | None): Optional exact owner constraint.
        Returns:
            bool: Whether that generation was still current and was cleared.
        """
        with self._queue_persistence_state_lock:
            if (revision != self._queue_persistence_fault_generation
                    or owner is not None
                    and self._queue_persistence_fault_owner != owner):
                return False
            self._queue_persistence_error = ''
            self._queue_persistence_fault_owner = None
            return True

    def begin_retained_stop(self) -> float:
        """Fence new photograph admission before publishing a retained cutoff.

        Returns:
            float: First operator cutoff, reused on publication retry.
        """
        with self._force_finish_lease_lock:
            if (self._lease_release_started or not self.is_alive()
                    or self._pipeline_lease is None
                    or self._force_finish_publishing.is_set()
                    or self._retained_stop_publishing.is_set()):
                raise RuntimeError('Watcher ownership is already retiring.')
            if not self._retained_stop_cutoff:
                self._retained_stop_cutoff = time.time()
            self._recovery_review_only = True
            self._force_stop_requested.set()
            self._retained_stop_publication_error = ''
            self._set_lifecycle_phase(
                'retained_stop_publication', durable=None,
            )
            self._retained_stop_publishing.set()
            self._retained_stop_publication_done.clear()
            self._keep_sources_after_stop = True
            self._producer_stop.set()
            self._signal_producer_wake()
            cutoff = self._retained_stop_cutoff
        self._publish_lifecycle_projection_safely()
        return cutoff

    def publish_retained_stop(self, cutoff: float) -> None:
        """Persist the cutoff and request stop while keeping live HTTP ownership.

        Args:
            cutoff (float): Exact timestamp admitted by begin_retained_stop.
        Returns:
            None: Stops this worker only after durable queue retention.
        """
        error = ''
        try:
            if self._queue is None:
                raise RuntimeError('Watcher has no durable capture journal.')
            self._queue.stop_and_retain(cutoff)
            if self._queue.data.get('retained_stop') is not True:
                raise OSError('Retained Stop marker did not read back.')
            # A prior Finish already owns the first cutoff. Publish that exact
            # retained value to the handoff after the journal confirms it.
            self._retained_stop_cutoff = float(self._queue.data['cutoff'])
            self.stop()
        except Exception as exc:
            error = type(exc).__name__
            raise
        finally:
            self.complete_retained_stop_publication(error)

    def start_retained_stop_publication(
        self, on_persisted: Optional[Callable[[bool], None]] = None,
    ) -> bool:
        """Admit and supervise durable Stop publication off the UI lane.

        Args:
            on_persisted (Callable[[bool], None] | None): Optional UI-owned
                callback carried in the terminal control event.

        Returns:
            bool: True when the publisher thread started; False when admission
                or thread startup failed and the terminal result is queryable.
        """
        try:
            cutoff = self.begin_retained_stop()
        except RuntimeError:
            if on_persisted is not None:
                on_persisted(False)
            return False

        def publish() -> None:
            """Persist the admitted cutoff and report its verified outcome.

            Returns:
                None: Publishes one terminal UI control after durable readback.
            """
            error = ''
            error_type = ''
            try:
                self.publish_retained_stop(cutoff)
            except Exception as exc:  # noqa: BLE001
                error = 'Pending uploads could not be retained safely.'
                error_type = type(exc).__name__
            publish_capture_control(self.events, {
                'kind': 'watch_stop_retained',
                'payload': {
                    'worker': self, 'error': error, 'error_type': error_type,
                    'on_persisted': on_persisted,
                },
            })

        publisher = threading.Thread(
            target=publish, name='PHPGalleryRetainWatcherStop', daemon=True,
        )
        try:
            publisher.start()
        except Exception:  # noqa: BLE001
            if publisher.ident is not None or publisher.is_alive():
                # Some native/mock start failures arrive after the real thread
                # began; that thread remains the publication owner.
                return True
            self.complete_retained_stop_publication('publisher_start_failed')
            if on_persisted is not None:
                on_persisted(False)
            return False
        return True

    def complete_retained_stop_publication(self, error: str = '') -> None:
        """Publish a retained-stop worker's durable result to live observers.

        Args:
            error (str): Safe publication error type or empty on success.

        Returns:
            None: Marks publication terminal without claiming cutoff success.
        """
        with self._force_finish_lease_lock:
            self._retained_stop_publication_error = error
            if not error and self._queue is not None:
                self._retained_stop_durable = (
                    self._queue.data.get('retained_stop') is True
                )
                if self._retained_stop_durable:
                    self._health_facts = replace(
                        self._health_facts, retained_stop=True,
                        finish_active=True, capture_active=False,
                    )
            if error:
                self._set_diagnostic_phase('retained_stop_failed')
            self._set_lifecycle_phase(
                'retained_stop_publication' if error else None,
                failed=bool(error),
                durable=self._retained_stop_durable if not error else False,
            )
            self._retained_stop_publishing.clear()
            self._retained_stop_publication_done.set()
        self._publish_lifecycle_projection_safely()

    def complete_force_finish_publication(self, error: str = '') -> None:
        """Publish Force Finish completion or failure independently of callbacks.

        Args:
            error (str): Safe publication error type or empty on success.

        Returns:
            None: Makes the result queryable before releasing its admission fence.
        """
        with self._force_finish_lease_lock:
            self._force_finish_publication_error = error
            if error:
                self._set_diagnostic_phase('force_finish_failed')
            self._set_lifecycle_phase(
                'force_finish_publication' if error else None,
                failed=bool(error),
                durable=self._force_finish_durable if not error else False,
            )
            self._force_finish_publishing.clear()
            self._force_finish_publication_done.set()
        self._publish_lifecycle_projection_safely()

    def mark_force_finish_durable(self) -> None:
        """Record successful Force Finish readback in the lock-free view.

        Returns:
            None: Marks this session durable after its journal confirms the write.
        """
        self._force_finish_durable = True
        self._set_lifecycle_phase(None, durable=True)
        self._publish_lifecycle_projection_safely()

    def begin_force_finish_publication(
        self, operation_id: int, admit_finalizer: Callable[[], bool],
    ) -> ForceFinishAdmission:
        """Admit one publisher before this worker's owned leases are retired.

        Args:
            operation_id (int): Identity of the exact captured finalizer.
            admit_finalizer (Callable[[], bool]): Short finalizer admission
                callback; it only takes the finalizer state lock and sets its
                cancellation fence.

        Returns:
            ForceFinishAdmission: Admission outcome. Finalizer refusal leaves
                all Watcher publication and stop state unchanged.
        """
        with self._force_finish_lease_lock:
            if (self._force_finish_publishing.is_set()
                    or self._retained_stop_publishing.is_set()
                    or self.is_alive() and self._lease_release_started):
                return 'worker_unavailable'
            if not admit_finalizer():
                return 'finalizer_unavailable'
            self._force_finish_publication_error = ''
            self._force_finish_publishing.set()
            self._force_finish_publication_done.clear()
            self._force_finish_operation_id = operation_id
            self._force_finish_requested.set()
            self._force_stop_requested.set()
            self._keep_sources_after_stop = True
            self._producer_stop.set()
            self._signal_producer_wake()
            self._set_diagnostic_phase('force_finish_persisting')
            self._set_lifecycle_phase('force_finish_publication', durable=None)
        self._publish_lifecycle_projection_safely()
        return 'admitted'

    def apply_recovery_decision(self) -> None:
        """Wake only the current owner after the shared coordinator saves a decision.

        Returns:
            None: Preserves review-only state until the durable stop flag clears.
        """
        if self._queue is None or not self.is_alive() or self.stop_event.is_set():
            return
        terminal = [item for item in self._queue.items()
                    if item.state in ('acknowledged', 'skipped')]
        latest_terminal = max(terminal, key=lambda item: item.disposition_at,
                              default=None)
        if (latest_terminal is not None
                and latest_terminal.sequence != self._last_terminal_sequence):
            self._last_terminal_sequence = latest_terminal.sequence
            self._last_terminal_wall = latest_terminal.disposition_at
            self._last_terminal_monotonic = time.monotonic()
        receipts = [item for item in terminal if item.state == 'acknowledged'
                    and item.disposition in ('uploaded', 'confirmed_by_receipt')]
        latest_receipt = max(receipts, key=lambda item: item.disposition_at,
                             default=None)
        if (latest_receipt is not None
                and latest_receipt.sequence != self._last_receipt_sequence):
            self._last_receipt_sequence = latest_receipt.sequence
            self._last_receipt_wall = latest_receipt.disposition_at
            self._last_receipt_monotonic = time.monotonic()
        resume_stopped_producer = self._force_stop_requested.is_set()
        self._recovery_review_only = bool(
            self._queue.data.get('retained_stop') is True
            or self._retained_stop_publishing.is_set()
        )
        if not self._retained_stop_publishing.is_set() and not self._recovery_review_only:
            self._force_stop_requested.clear()
            self._retained_stop_cutoff = 0.0
            if resume_stopped_producer:
                self._producer_stop.clear()
                self._signal_producer_wake()
        self.emit_queue_snapshot()
        if not self._recovery_review_only:
            self._consumer_wake.set()

    def _reconcile_watch_queue(self, folder: Path) -> int:
        """Persist safe observations and carry complete-scan proof separately.

        Args:
            folder (Path): Original captured source directory.

        Returns:
            int: Newly accepted generations from this complete or partial scan.

        Raises:
            OSError: Local discovery or durable publication fails.
            ValueError: The original journal or source boundary cannot be verified.
        """
        with self._scan_lock:
            if self._force_stop_requested.is_set():
                return 0
            with self._queue_persistence_state_lock:
                fault_revision = self._queue_persistence_fault_generation
                fault_owner = self._queue_persistence_fault_owner
            publication_before = (
                self._queue.last_verified_publication
                if self._queue is not None else (None, None)
            )
            recursive = getattr(self, '_watch_recursive_override', None)
            if recursive is None:
                recursive = self.config.watch_recursive
            try:
                discovery = discover_watch_sources_partial(
                    folder, watcher_state.SUPPORTED_SUFFIXES, recursive,
                )
                observations = list(discovery.sources)
                scan_complete = discovery.complete
                native_scan_completed_monotonic = time.monotonic()
                native_scan_completed_wall = time.time()
                self._last_completed_scan_monotonic = (
                    native_scan_completed_monotonic
                )
                self._last_completed_scan_wall = native_scan_completed_wall
                if scan_complete:
                    self._last_successful_scan_monotonic = (
                        native_scan_completed_monotonic
                    )
                    self._last_successful_scan_wall = native_scan_completed_wall
            except (OSError, ValueError, RuntimeError):
                self._last_completed_scan_monotonic = time.monotonic()
                self._last_completed_scan_wall = time.time()
                self._producer_error = (
                    'Local discovery is incomplete; accepted queue work remains eligible.'
                )
                self._set_discovery_state(True, 'scan_incomplete')
                self._discovery_failure_counts = {'scan_failed': 1}
                raise
            root_issue = self._armed_root_identity_issue(
                discovery.root_identity,
            )
            if root_issue is not None:
                self._last_complete_scan_evidence = None
                self._set_discovery_state(True, 'scan_incomplete')
                message = root_issue
                if self._producer_error != message:
                    self._producer_error = message
                    self._publish_observation(('error', message))
                raise ValueError('Capture folder identity changed.')
            self._set_discovery_state(
                not scan_complete,
                'scan_incomplete' if not scan_complete else None,
            )
            self._discovery_failure_counts = dict(discovery.failure_counts)
            if self._force_stop_requested.is_set():
                return 0
            if self._queue is None:
                # --once owns a separate resumable queue; it intentionally has
                # no startup exclusions. GUI capture always configures a session.
                binding = connection_binding(
                    http_transport.normalize_upload_url(self.config.gallery_url),
                    self.config.api_key.strip(),
                )
                directory = (self._queue_directory_override
                             or watcher_state.CONFIG_DIR / 'once-queues' / binding)
                self._queue = WatchQueueStore(
                    directory / 'watch-drain.json', binding, folder.absolute(), recursive,
                )
                if self._queue.path.exists():
                    self._queue.restore()
                else:
                    self._queue.initialize([])
                self._admission_lock = self._queue.lock
            try:
                added = self._queue.reconcile(
                    observations, scan_complete=scan_complete,
                )
                reconciliation_deferred = self._queue.reconciliation_deferred
                if reconciliation_deferred:
                    scan_complete = False
                if scan_complete:
                    self._queue.record_error('')
                self.persist_drain()
            except QueueAdmissionCapacityError:
                try:
                    record_capacity_handoff(
                        watcher_state.CONFIG_DIR, self._queue.path.parent,
                        self._queue.binding, self._queue.scope,
                        self._queue.folder, self._queue.recursive,
                        str(self._queue.data.get('session_id', '')),
                    )
                except (OSError, ValueError, RuntimeError):
                    try:
                        record_unverified_capacity_handoff(
                            watcher_state.CONFIG_DIR, self._queue.path.parent,
                            self._queue.binding, self._queue.scope,
                            self._queue.folder, self._queue.recursive,
                            str(self._queue.data.get('session_id', '')),
                        )
                    except (OSError, ValueError, RuntimeError):
                        self._producer_error = gettext(
                            'Both capacity handoff records failed. Keep this exact session '
                            'open and its original photos for review; the durable active-folder '
                            'protection still blocks overlapping Watcher starts. Use ordinary '
                            'Import only for photos confirmed absent from this session’s '
                            'accepted FIFO.'
                        )
                    else:
                        self._producer_error = gettext(
                            'The profile capacity registry could not be saved, but this '
                            'session’s safety record was retained. Keep this exact session '
                            'open until registry confirmation. Use ordinary Import only for '
                            'photos confirmed absent from its accepted FIFO.'
                        )
                else:
                    self._producer_error = gettext(
                        'Watcher reached its safe capture capacity. Keep the original photos '
                        'and review this exact session. Use ordinary Import only for photos '
                        'confirmed absent from its accepted FIFO. To continue with Watcher, '
                        'start in a separate empty folder, wait for the initial scan to finish, '
                        'then add only those confirmed never-admitted originals.'
                    )
                self._set_discovery_state(True, 'capacity_refused')
                self.emit_queue_snapshot()
                raise
            except (OSError, ValueError, RuntimeError):
                message = (
                    'Queue publication is unconfirmed; accepted work is paused.'
                )
                self._record_queue_persistence_fault(message, owner='producer')
                self._set_discovery_state(True, 'journal_unavailable')
                self._publish_observation(('error', message))
                self.emit_queue_snapshot()
                raise
            self._seed_pending_stability()
            if reconciliation_deferred:
                self._producer_error = (
                    'Reconciliation is deferred while recovery is active; '
                    'the complete scan will be retried.'
                )
                self._set_discovery_state(True, 'scan_incomplete')
                self._discovery_failure_counts = {'recovery_decision_active': 1}
            if scan_complete and discovery.root_identity is not None:
                self._last_complete_scan_evidence = (
                    discovery.root_identity, self._queue.scan_generation,
                    self._queue.last_scan_at,
                )
            else:
                self._last_complete_scan_evidence = None
            if self._queue.capacity_warning and not self._capacity_warning_emitted:
                self._capacity_warning_emitted = True
                self.emit('warning', gettext_noop(
                    'Capture history is nearing its safe capacity. Finish or review retained work.'
                ))
            publication_after = self._queue.last_verified_publication
            publication_verified = publication_after != publication_before
            if publication_verified and fault_owner == 'producer':
                self._clear_queue_persistence_fault(
                    fault_revision, owner='producer',
                )
            if scan_complete:
                self._producer_error = ''
                self._set_discovery_state(False)
                self._discovery_failure_counts = {}
                if not self._queue_persistence_error:
                    self._last_verified_scan_monotonic = time.monotonic()
                    self._last_verified_scan_wall = time.time()
            elif not reconciliation_deferred:
                self._producer_error = (
                    'Recursive discovery is incomplete; uncovered sources will be retried.'
                )
                self._set_discovery_state(True, 'scan_incomplete')
                self._discovery_failure_counts = dict(discovery.failure_counts)
            if added:
                self._last_admitted_wall = time.time()
                self._last_admitted_monotonic = time.monotonic()
            with self._refresh_lock:
                refresh_pending = self._refresh_pending
                self._refresh_pending = False
            if refresh_pending:
                refresh_state = 'complete' if scan_complete else 'incomplete'
                self.emit('info', f'Queue refresh {refresh_state}: accepted={added}; '
                          f'pending={len(self.accepted_paths)}. Active transport retained.')
            self.emit_queue_snapshot()
            self._consumer_wake.set()
            return added

    def _record_signal_failure(self, error_code: int | None) -> None:
        """Publish one fixed notification warning per unchanged native failure.

        Args:
            error_code (int | None): Win32 failure code, or None when unavailable.
        Returns:
            None: Keeps periodic reconciliation authoritative and logs no path.
        """
        if (self._producer_signal_error_reported
                and error_code == self._producer_signal_error_code):
            return
        self._producer_signal_error_code = error_code
        self._producer_signal_error_reported = True
        self._publish_observation((
            'warning',
            'Folder notifications are unavailable; periodic checks continue.',
        ))

    def _producer_generation_is_current(self, generation: int) -> bool:
        """Check the producer start fence using only its short control lock.

        Args:
            generation (int): Generation captured when this physical thread started.
        Returns:
            bool: Whether this worker remains the sole current producer owner.
        """
        with self._producer_control_lock:
            return generation == self._producer_generation

    def _produce_photographs(
        self, folder: Path, generation: int | None = None,
    ) -> None:
        """Reconcile notifications and missed events throughout upload/backoff.

        Args:
            folder (Path): Original captured source directory.
            generation (int | None): Start fence supplied by the supervisor;
                None supports existing direct test/compatibility callers.
        Returns:
            None: Stops only with this exact owner; failures retain all sources.
        """
        current_generation = (
            self._producer_generation if generation is None else generation
        )
        if not self._producer_generation_is_current(current_generation):
            return
        self._producer_started_monotonic = time.monotonic()
        self._set_producer_phase('starting')
        signal: WatchDirectorySignal | None = None
        signal_retry_after = 0.0
        next_scan = 0.0
        discovery_dirty = True
        self._discovery_retry_attempts = 0
        try:
            signal = WatchDirectorySignal(folder, self._queue.recursive)
            if signal.failed:
                signal_retry_after = (
                    time.monotonic() + WATCHER_SIGNAL_RETRY_SECONDS
                )
                self._record_signal_failure(signal.failure_code)
                signal.close()
                signal = None
        except (OSError, AttributeError, RuntimeError, ValueError):
            signal_retry_after = time.monotonic() + WATCHER_SIGNAL_RETRY_SECONDS
            self._record_signal_failure(None)
        try:
            while (not self._producer_stop.is_set()
                   and self._producer_generation_is_current(current_generation)):
                now = time.monotonic()
                self._producer_heartbeat_monotonic = now
                requested = self._take_producer_wake()
                discovery_dirty = discovery_dirty or requested
                if signal is None and now >= signal_retry_after:
                    try:
                        candidate_signal = WatchDirectorySignal(
                            folder, self._queue.recursive,
                        )
                    except (OSError, AttributeError, RuntimeError, ValueError):
                        candidate_signal = None
                    if candidate_signal is not None and candidate_signal.failed:
                        self._record_signal_failure(
                            candidate_signal.failure_code,
                        )
                        candidate_signal.close()
                        candidate_signal = None
                    if candidate_signal is None:
                        signal_retry_after = (
                            time.monotonic() + WATCHER_SIGNAL_RETRY_SECONDS
                        )
                    else:
                        signal = candidate_signal
                        self._producer_signal_error_code = None
                        self._producer_signal_error_reported = False
                signaled = False
                if signal is not None:
                    try:
                        signaled = signal.changed()
                    except (OSError, AttributeError, RuntimeError, ValueError):
                        signaled = True
                        signal_failed = True
                    else:
                        signal_failed = bool(getattr(signal, 'failed', False))
                    if signal_failed:
                        failure_code = getattr(signal, 'failure_code', None)
                        self._record_signal_failure(
                            failure_code if type(failure_code) is int else None,
                        )
                        signal.close()
                        signal = None
                        signal_retry_after = (
                            time.monotonic() + WATCHER_SIGNAL_RETRY_SECONDS
                        )
                discovery_dirty = discovery_dirty or signaled
                if time.monotonic() >= next_scan:
                    discovery_dirty = False
                    self._set_producer_phase('scanning')
                    scan_started = time.monotonic()
                    self._producer_scan_started_monotonic = scan_started
                    verified_before = self._last_verified_scan_monotonic
                    previous_error = self._producer_error
                    scan_failed = False
                    try:
                        self._reconcile_watch_queue(folder)
                    except (OSError, ValueError, RuntimeError):
                        scan_failed = True
                        if (not self._queue_persistence_error
                                and self._discovery_reason
                                != 'source_boundary_changed'):
                            self._producer_error = (
                                'Local queue discovery failed; accepted work remains eligible.'
                            )
                        if previous_error != self._producer_error:
                            self._publish_observation((
                                'error', self._producer_error,
                            ))
                    finally:
                        self._last_completed_scan_monotonic = time.monotonic()
                        self._last_completed_scan_wall = time.time()
                    verified_after = self._last_verified_scan_monotonic
                    scan_verified = (
                        not scan_failed
                        and not self._discovery_incomplete
                        and not self._queue_persistence_error
                        and verified_after is not None
                        and verified_after >= scan_started
                        and (verified_before is None
                             or verified_after > verified_before)
                    )
                    if scan_verified:
                        self._consecutive_scan_failures = 0
                        self._discovery_retry_attempts = 0
                        with self._producer_control_lock:
                            self._producer_restart_attempts = 0
                            self._producer_restart_not_before_monotonic = 0.0
                        self._mark_producer_recovery_verified(current_generation)
                        next_scan = (
                            time.monotonic() + WATCH_QUEUE_RECONCILE_SECONDS
                        )
                    else:
                        self._consecutive_scan_failures += 1
                        self._discovery_retry_attempts += 1
                        discovery_dirty = True
                        next_scan = (
                            time.monotonic() + self._producer_retry_delay(
                                self._discovery_retry_attempts,
                            )
                        )
                self._set_producer_phase('waiting')
                self._producer_wake.wait(WATCHER_UPDATE_PAUSE_POLL_SECONDS)
        except Exception:  # noqa: BLE001
            self._producer_error = 'Capture producer stopped; automatic recovery is pending.'
            if self._producer_generation_is_current(current_generation):
                self._set_producer_phase('stopped')
            self._publish_observation((
                'error', self._producer_error,
            ))
        finally:
            if signal is not None:
                signal.close()
            if (self._producer_stop.is_set()
                    and self._producer_generation_is_current(current_generation)):
                self._set_producer_phase('stopped')

    def _ensure_capture_producer(self, folder: Path) -> bool:
        """Start a missing local observer without entering journal lock order.

        Args:
            folder (Path): Original journal-bound capture directory.

        Returns:
            bool: True if a new physical producer starts, otherwise False.
        """
        with self._producer_control_lock:
            if (self._producer_stop.is_set() or self.stop_event.is_set()
                    or self._force_stop_requested.is_set()
                    or self._producer_thread is not None
                    and self._producer_thread.is_alive()):
                return False
            now = time.monotonic()
            if (self._producer_generation > 0
                    and now < self._producer_restart_not_before_monotonic):
                return False
            self._producer_generation += 1
            generation = self._producer_generation
            producer = threading.Thread(
                target=self._produce_photographs, args=(folder, generation),
                name=f'PHPGalleryCaptureProducer-{generation}', daemon=True,
            )
            self._producer_thread = producer
            try:
                producer.start()
            except (RuntimeError, OSError):
                if producer.ident is not None or producer.is_alive():
                    # A test adapter or platform may report a start failure
                    # after the native thread already acquired ownership.
                    self._producer_thread = producer
                    self._producer_error = (
                        'Capture producer start result is uncertain; its owner is retained.'
                    )
                    return False
                self._producer_thread = None
                self._producer_restart_attempts += 1
                self._producer_restart_not_before_monotonic = (
                    time.monotonic() + self._producer_retry_delay(
                        self._producer_restart_attempts,
                    )
                )
                self._producer_error = (
                    'Capture producer could not start; accepted queue work is retained.'
                )
                return False
            return True

    def _signal_producer_wake(self) -> None:
        """Set producer and supervisor wake events under their tiny owner lock.

        Returns:
            None: Makes refresh/recovery observable without journal or filesystem work.
        """
        with self._producer_control_lock:
            self._producer_wake.set()
            self._producer_supervisor_wake.set()

    def _take_producer_wake(self) -> bool:
        """Atomically consume the coalesced wake flag without losing a request.

        Returns:
            bool: Whether a caller requested a producer scan before this pass.
        """
        with self._producer_control_lock:
            requested = self._producer_wake.is_set()
            self._producer_wake.clear()
            return requested

    @staticmethod
    def _producer_retry_delay(failure_count: int) -> float:
        """Return bounded exponential local retry delay for one failure streak.

        Args:
            failure_count (int): Consecutive failed local owner attempts.
        Returns:
            float: Retry delay from one second through the 30-second ceiling.
        """
        exponent = min(
            max(0, failure_count - 1), WATCHER_PRODUCER_RETRY_EXPONENT_LIMIT,
        )
        return min(
            WATCHER_PRODUCER_RETRY_BASE_SECONDS * (2 ** exponent),
            WATCHER_PRODUCER_RETRY_MAX_SECONDS,
        )

    def _start_producer_supervisor(self, folder: Path) -> None:
        """Start the single bounded liveness owner for this capture session.

        Args:
            folder (Path): Original source folder bound to this queue session.
        Returns:
            None: Starts one daemon supervisor without journal access.
        """
        with self._producer_control_lock:
            current = self._producer_supervisor_thread
            if current is not None and current.is_alive():
                return
            if self._producer_supervisor_stop.is_set():
                return
            supervisor = threading.Thread(
                target=self._supervise_capture_producer,
                args=(folder,), name='PHPGalleryCaptureSupervisor', daemon=True,
            )
            self._producer_supervisor_thread = supervisor
            try:
                supervisor.start()
            except (RuntimeError, OSError):
                if supervisor.ident is None and not supervisor.is_alive():
                    self._producer_supervisor_thread = None
                self._producer_recovery_state = 'retaining_owner'
                self._publish_observation((
                    'error', 'Capture supervision could not start; queue retained.',
                ))

    def _supervise_capture_producer(self, folder: Path) -> None:
        """Check producer ownership independently of consumer and journal work.

        Args:
            folder (Path): Original source folder for bounded producer recovery.
        Returns:
            None: Stops on explicit session stop and retains a live physical owner.
        """
        while not self._producer_supervisor_stop.is_set():
            with self._producer_control_lock:
                self._producer_supervisor_wake.clear()
            try:
                self._supervise_capture_producer_once(folder)
            except Exception as failure:  # noqa: BLE001
                self._producer_recovery_state = 'retaining_owner'
                if not self._producer_supervisor_error_reported:
                    self._producer_supervisor_error_reported = True
                    self._publish_observation((
                        'error',
                        'Capture supervision failed unexpectedly ('
                        f'{_safe_supervisor_error_category(failure)}); '
                        'queue retained.',
                    ))
            self._producer_supervisor_wake.wait(
                WATCHER_PRODUCER_SUPERVISION_POLL_SECONDS,
            )

    def _supervise_capture_producer_once(
        self,
        folder: Path,
        *,
        now_monotonic: float | None = None,
    ) -> None:
        """Apply one deterministic ownership-safe producer supervision step.

        Args:
            folder (Path): Original source folder for a replacement producer.
            now_monotonic (float | None): Optional monotonic time for deterministic
                integration fixtures; production uses the current monotonic clock.
        Returns:
            None: Wakes one live stalled owner or starts one dead-owner replacement.
                Every replacement remains bounded and requires a fresh verified scan.
        """
        now = time.monotonic() if now_monotonic is None else now_monotonic
        if (self._producer_supervisor_stop.is_set()
                or self.stop_event.is_set()
                or self._force_stop_requested.is_set()
                or self._update_pause_requested()):
            self._producer_recovery_state = None
            self._consumer_recovery_state = None
            return
        try:
            self._supervise_consumer_progress(now)
        except Exception as failure:  # noqa: BLE001
            if not self._consumer_supervisor_error_reported:
                self._consumer_supervisor_error_reported = True
                self._publish_observation((
                    'error',
                    'Consumer recovery supervision failed unexpectedly ('
                    f'{_safe_supervisor_error_category(failure)}); '
                    'producer supervision continues.',
                ))
        with self._producer_control_lock:
            producer = self._producer_thread
            generation = self._producer_generation
            restart_not_before = self._producer_restart_not_before_monotonic
            wake_generation = self._producer_recovery_wake_generation
        if producer is not None and producer.is_alive():
            health = project_watch_health(
                replace(self.health_snapshot(), capture_active=True),
                now_monotonic=now, now_wall=time.time(),
            )
            stalled = any(
                condition.owner == 'producer'
                and condition.reason_id == 'producer_no_progress'
                and condition.elapsed_seconds is not None
                and condition.elapsed_seconds >= WATCH_HEALTH_NO_PROGRESS_SECONDS
                for condition in health.active_conditions
            )
            if not stalled:
                with self._producer_control_lock:
                    incident = self._active_watch_incident_id
                    promote_recovery = (
                        self._producer_thread is producer
                        and self._producer_generation == generation
                        and self._producer_recovery_state == 'retaining_owner'
                    )
                    if promote_recovery:
                        self._producer_recovery_state = (
                            'retrying' if incident is not None else None
                        )
                if promote_recovery and incident is not None:
                    self._set_producer_incident_result(
                        incident, 'recovering',
                    )
                return
            incident = self._begin_producer_incident('wake_discovery', producer)
            if incident is None:
                self._producer_recovery_state = 'retaining_owner'
                return
            if wake_generation != generation:
                with self._producer_control_lock:
                    if (self._producer_thread is not producer
                            or self._producer_generation != generation
                            or not producer.is_alive()):
                        return
                    self._producer_recovery_wake_generation = generation
                self._producer_recovery_state = 'retrying'
                self._signal_producer_wake()
                self._set_producer_incident_result(incident, 'recovering')
            else:
                was_retaining = self._producer_recovery_state == 'retaining_owner'
                self._producer_recovery_state = 'retaining_owner'
                self._set_producer_incident_result(incident, 'retained')
                if not was_retaining:
                    self._publish_observation((
                        'warning',
                        'Capture producer remains active without verified progress; its owner is retained.',
                    ))
            return
        if producer is not None and producer.ident is not None:
            with self._producer_control_lock:
                if self._producer_exit_observed_generation < generation:
                    self._producer_exit_observed_generation = generation
                    self._producer_restart_attempts += 1
                    delay = self._producer_retry_delay(
                        self._producer_restart_attempts,
                    )
                    self._producer_restart_not_before_monotonic = now + delay
                restart_not_before = self._producer_restart_not_before_monotonic
        self._producer_error = (
            'Capture producer stopped; accepted work is retained for recovery.'
        )
        self._producer_recovery_state = 'retrying'
        if now < restart_not_before:
            return
        incident = self._begin_producer_incident('restart_producer', producer)
        if incident is None:
            self._producer_recovery_state = 'retaining_owner'
            return
        with self._producer_control_lock:
            if (self._producer_thread is not producer
                    or producer is not None and producer.is_alive()
                    or self._producer_generation != generation):
                return
        # `_ensure_capture_producer` owns the same short lock while fencing
        # generation creation. A competing start sees the live thread and exits.
        started = self._ensure_capture_producer(folder)
        with self._producer_control_lock:
            replacement_generation = self._producer_generation
            replacement = self._producer_thread
            replacement_is_live = (
                replacement is not None and replacement.is_alive()
            )
        active_replacement = (
            replacement_generation > generation and replacement_is_live
        )
        with self._producer_control_lock:
            incident_is_active = self._active_watch_incident_id == incident
            if incident_is_active:
                self._producer_recovery_state = (
                    'retrying' if started or active_replacement
                    else 'retaining_owner'
                )
        if incident_is_active and (started or active_replacement):
            self._set_producer_incident_result(incident, 'recovering')
            if started:
                self._publish_observation((
                    'warning', 'Capture producer restarted; verifying a fresh scan.',
                ))
        elif incident_is_active:
            self._set_producer_incident_result(incident, 'retained')

    def _supervise_consumer_progress(self, now_monotonic: float) -> None:
        """Record long consumer stalls and wake only the existing safe owner.

        Args:
            now_monotonic (float): Monotonic time supplied by the supervisor.
        Returns:
            None: Captures before a wake, retains physical owners, and clears
                the incident only after a distinct consumer milestone advances.
        """
        facts = self.health_snapshot()
        health = project_watch_health(
            facts, now_monotonic=now_monotonic, now_wall=time.time(),
        )
        stalled = any(
            condition.owner == 'consumer'
            and condition.reason_id == 'consumer_no_progress'
            and condition.elapsed_seconds is not None
            and condition.elapsed_seconds >= WATCH_HEALTH_NO_PROGRESS_SECONDS
            for condition in health.active_conditions
        )
        current_progress = (
            facts.consumer_progress_monotonic, facts.consumer_progress_phase,
        )
        with self._producer_control_lock:
            incident_id = self._consumer_incident_id
            baseline = self._consumer_incident_progress_baseline
            consumer_recovered = (
                incident_id is not None and current_progress != baseline
            )
            if consumer_recovered:
                self._consumer_incident_id = None
                self._consumer_incident_progress_baseline = None
                self._consumer_incident_retained = False
                self._consumer_recovery_state = None
        if consumer_recovered:
            assert incident_id is not None
            try:
                update_watch_incident_result(
                    watcher_state.CONFIG_DIR, incident_id, 'recovered',
                )
            except Exception:  # noqa: BLE001
                self._publish_observation((
                    'warning', 'Watcher incident outcome could not be cached.',
                ))
            return
        pending = self._pending_transport
        physically_retained = (
            pending is not None and not pending.is_set()
            and not self._transport_active.is_set()
            and self._lifecycle_wait == 'physical_transport_completion'
        )
        if physically_retained and incident_id is None:
            with self._producer_control_lock:
                producer = self._producer_thread
            captured = self._capture_producer_incident(
                'retain_owner', producer,
            )
            if captured is not None:
                incident_id = captured[0]
                with self._producer_control_lock:
                    self._consumer_incident_id = incident_id
                    self._consumer_incident_progress_baseline = current_progress
                    self._consumer_incident_retained = True
                self._consumer_recovery_state = 'retaining_owner'
                try:
                    update_watch_incident_result(
                        watcher_state.CONFIG_DIR, incident_id, 'retained',
                    )
                except Exception:  # noqa: BLE001
                    self._publish_observation((
                        'warning', 'Watcher incident outcome could not be cached.',
                    ))
            return
        if not stalled:
            if incident_id is None:
                self._consumer_recovery_state = None
            return
        if incident_id is None:
            with self._producer_control_lock:
                producer = self._producer_thread
            captured = self._capture_producer_incident(
                'retry_consumer', producer,
            )
            if captured is None:
                self._consumer_recovery_state = 'retaining_owner'
                return
            incident_id = captured[0]
            with self._producer_control_lock:
                self._consumer_incident_id = incident_id
                self._consumer_incident_progress_baseline = current_progress
                self._consumer_incident_retained = False
                self._consumer_wake.set()
            self._consumer_recovery_state = 'retrying'
            try:
                update_watch_incident_result(
                    watcher_state.CONFIG_DIR, incident_id, 'recovering',
                )
            except Exception:  # noqa: BLE001
                self._publish_observation((
                    'warning', 'Watcher incident outcome could not be cached.',
                ))
            return
        if not self._consumer_incident_retained:
            with self._producer_control_lock:
                self._consumer_incident_retained = True
            self._consumer_recovery_state = 'retaining_owner'
            try:
                update_watch_incident_result(
                    watcher_state.CONFIG_DIR, incident_id, 'retained',
                )
            except Exception:  # noqa: BLE001
                self._publish_observation((
                    'warning', 'Watcher incident outcome could not be cached.',
                ))
            self._publish_observation((
                'warning',
                'Queue consumer remains active without verified progress; its current owner is retained.',
            ))

    def _producer_incident_event_state(self) -> str:
        """Return fixed wake and lock state without acquiring the scan lock.

        Returns:
            str: Validated diagnostic grammar for producer/consumer wake flags
                and the nonblocking scan-lock observation.
        """
        try:
            scan_lock_state = 'owned' if self._scan_lock.locked() else 'free'
        except (AttributeError, RuntimeError):
            scan_lock_state = 'unknown'
        return (
            f'producer_stop={int(self._producer_stop.is_set())};'
            f'producer_wake={int(self._producer_wake.is_set())};'
            f'consumer_wake={int(self._consumer_wake.is_set())};'
            f'scan_lock={scan_lock_state}'
        )

    def _capture_producer_incident(
        self,
        strategy: WatchProducerRecoveryStrategy,
        producer: threading.Thread | None,
    ) -> tuple[str, int, float | None] | None:
        """Capture cached incident facts before a producer wake or restart.

        Args:
            strategy (WatchProducerRecoveryStrategy): Fixed minimal recovery
                action planned after this snapshot.
            producer (threading.Thread | None): Exact producer owner observed by
                the supervisor; only its integer identity is passed to diagnostics.
        Returns:
            tuple[str, int, float | None] | None: Incident ID, producer
                generation and verified-scan baseline, or None if capture failed.
        """
        facts = self.health_snapshot()
        health = project_watch_health(
            replace(facts, capture_active=True),
            now_monotonic=time.monotonic(), now_wall=time.time(),
        )
        journal = self._queue
        session_id = (
            str(journal.data.get('session_id', 'unknown'))
            if journal is not None else 'unknown'
        )
        projection = self._latest_queue_projection
        admitted_count: int | None = None
        acknowledged_count: int | None = None
        unresolved_count: int | None = health.pending_count
        if isinstance(projection, dict):
            queued = projection.get('queued_count')
            acknowledged = projection.get('acknowledged_count')
            skipped = projection.get('skipped_count')
            if (type(queued) is int and type(acknowledged) is int
                    and type(skipped) is int):
                admitted_count = queued + acknowledged + skipped
            acknowledged_count = (
                acknowledged if type(acknowledged) is int else None
            )
            unresolved = projection.get('queued_count')
            unresolved_count = unresolved if type(unresolved) is int else None
        with self._producer_control_lock:
            producer_generation = self._producer_generation
        try:
            incident_id = capture_watch_incident(
                watcher_state.CONFIG_DIR, session_id,
                self._worker_generation_id, producer_generation,
                health, strategy, self._producer_incident_event_state(),
                producer_ident=producer.ident if producer is not None else None,
                consumer_ident=self.ident,
                admitted_count=admitted_count,
                acknowledged_count=acknowledged_count,
                unresolved_count=unresolved_count,
            )
            return (
                incident_id, producer_generation,
                facts.last_verified_scan_monotonic,
            )
        except Exception:  # noqa: BLE001
            if not self._incident_capture_warning_emitted:
                self._incident_capture_warning_emitted = True
                self._publish_observation((
                    'warning',
                    'Watcher incident capture could not be cached; queue retained.',
                ))
            return None

    def _begin_producer_incident(
        self,
        strategy: WatchProducerRecoveryStrategy,
        producer: threading.Thread | None,
    ) -> str | None:
        """Record one deduplicated onset and bind it to a scan baseline.

        Args:
            strategy (WatchProducerRecoveryStrategy): Fixed minimal recovery
                action planned after incident capture.
            producer (threading.Thread | None): Exact producer owner observed by
                the supervisor for the frame snapshot.
        Returns:
            str | None: Active incident ID, or None when capture failed.
        """
        with self._producer_control_lock:
            current_generation = self._producer_generation
            active_id = self._active_watch_incident_id
            if (active_id is not None
                    and self._active_watch_incident_generation
                    == current_generation
                    and self._active_watch_incident_strategy == strategy):
                return active_id
        if active_id is not None:
            try:
                update_watch_incident_result(
                    watcher_state.CONFIG_DIR, active_id, 'retained',
                )
            except Exception:  # noqa: BLE001
                self._publish_observation((
                    'warning',
                    'Watcher incident outcome could not be cached.',
                ))
        captured = self._capture_producer_incident(strategy, producer)
        if captured is None:
            return None
        incident_id, generation, baseline = captured
        with self._producer_control_lock:
            if generation != self._producer_generation:
                return None
            self._active_watch_incident_id = incident_id
            self._active_watch_incident_generation = generation
            self._active_watch_incident_strategy = strategy
            self._active_watch_incident_result = 'recovering'
            self._active_watch_incident_verified_baseline = baseline
        return incident_id

    def _set_producer_incident_result(
        self,
        incident_id: str,
        result: WatchProducerRecoveryResult,
    ) -> None:
        """Update one captured incident through the diagnostics memory lane.

        Args:
            incident_id (str): Exact opaque ID returned by incident capture.
            result (WatchProducerRecoveryResult): Fixed recovery lifecycle result.
        Returns:
            None: Updates process-local history without waiting on the journal.
        """
        with self._producer_control_lock:
            if (incident_id != self._active_watch_incident_id
                    or result == self._active_watch_incident_result):
                return
            self._active_watch_incident_result = result
        try:
            update_watch_incident_result(
                watcher_state.CONFIG_DIR, incident_id, result,
            )
        except Exception:  # noqa: BLE001
            self._publish_observation((
                'warning',
                'Watcher incident outcome could not be cached.',
            ))

    def _mark_producer_recovery_verified(self, generation: int) -> None:
        """Close an incident only after this generation verifies a fresh scan.

        Args:
            generation (int): Producer generation that completed discovery.
        Returns:
            None: Marks recovery complete only when its verified scan is newer
                than the incident baseline for the same Watcher owner.
        """
        with self._producer_control_lock:
            incident_id = self._active_watch_incident_id
            baseline = self._active_watch_incident_verified_baseline
            latest = self._last_verified_scan_monotonic
            if (incident_id is None or generation != self._producer_generation
                    or latest is None
                    or baseline is not None and latest <= baseline):
                return
            self._active_watch_incident_id = None
            self._active_watch_incident_generation = 0
            self._active_watch_incident_verified_baseline = None
            self._active_watch_incident_strategy = None
            self._active_watch_incident_result = None
            self._producer_recovery_wake_generation = 0
            self._producer_restart_attempts = 0
            self._producer_restart_not_before_monotonic = 0.0
            self._producer_recovery_state = None
        try:
            update_watch_incident_result(
                watcher_state.CONFIG_DIR, incident_id, 'recovered',
            )
        except Exception:  # noqa: BLE001
            self._publish_observation((
                'warning',
                'Watcher incident outcome could not be cached.',
            ))

    def _cancel_watch_recovery_incidents(self) -> None:
        """Close temporary incidents when this exact worker intentionally stops.

        Returns:
            None: Clears cached recovery UX and marks unfinished episodes cancelled.
        """
        with self._producer_control_lock:
            incident_ids = tuple(
                incident_id for incident_id in (
                    self._active_watch_incident_id,
                    self._consumer_incident_id,
                ) if incident_id is not None
            )
            self._active_watch_incident_id = None
            self._active_watch_incident_generation = 0
            self._active_watch_incident_strategy = None
            self._active_watch_incident_result = None
            self._active_watch_incident_verified_baseline = None
            self._consumer_incident_id = None
            self._consumer_incident_progress_baseline = None
            self._consumer_incident_retained = False
            self._consumer_recovery_state = None
            self._producer_recovery_state = None
        for incident_id in incident_ids:
            try:
                update_watch_incident_result(
                    watcher_state.CONFIG_DIR, incident_id, 'cancelled',
                )
            except Exception:  # noqa: BLE001
                self._publish_observation((
                    'warning', 'Watcher incident outcome could not be cached.',
                ))

    def emit(self, level: str, message: str) -> None:
        """
        Send a message to the UI queue and the persistent log file.

        Args:
            level (str): Logging level name such as info, warning, or error.
            message (str): Human-readable status message.

        Returns:
            None: Send a message to the UI queue and the persistent log file.
        """
        log_method = getattr(logging, level if level in {"debug", "info", "warning", "error"} else "info")
        log_method(message)
        self._publish_observation((level, message))

    def _publish_observation(self, event: CaptureEvent) -> None:
        """Publish replaceable UI telemetry without holding the worker on Qt.

        Args:
            event (CaptureEvent): Status text or a current queue projection.
        Returns:
            None: Drops only presentation data when the bounded desktop queue
                is full; durable queue and health facts remain authoritative.
        """
        offer_capture_observation(self.events, event)

    def _initialize_recovery_coordinator(
        self, pipeline: UploadPipelineLease,
    ) -> None:
        """Bind recovery decisions to this worker's existing upload leases.

        Args:
            pipeline (UploadPipelineLease): Held pipeline fence owned by run().

        Returns:
            None: Installs recovery callbacks for the restored exact queue.
        """
        journal = self._queue
        if journal is None:
            return

        def receipt_lookup(item: WatchQueueItem) -> bool:
            """Prove exact queue acknowledgement from persisted response history.

            Args:
                item (WatchQueueItem): Candidate exact queue head.

            Returns:
                bool: True only for a matching local success response.
            """
            return self._has_exact_saved_watch_receipt(item)

        def linked_review(item: WatchQueueItem, disposition: str) -> None:
            """Review only the marker owned by this exact queue generation.

            Args:
                item (WatchQueueItem): Exact reviewed queue head.
                disposition (str): Receipt, skip, prior review or one-photo approval.

            Returns:
                None: Retains the linked uncertainty as reviewed evidence.
            """
            if self.linked_target is None:
                return
            state = self.state
            if state is None:
                return
            if disposition == 'approved_photo_upload':
                intent = journal.data.get('recovery_intent')
                if (not isinstance(intent, dict)
                        or intent.get('item_id') != item.item_id
                        or intent.get('source_path') != item.source.path
                        or intent.get('head_sha256') != item.sha256
                        or not isinstance(intent.get('approval_token'), str)):
                    raise ValueError('Approved linked upload intent is unavailable.')
                state.approve_uncertain_repeat(
                    Path(item.source.path), item.sha256, intent['approval_token'],
                )
                return
            failure = state.data['failures'].get(item.source.path)
            if (not isinstance(failure, dict)
                    or failure.get('uncertain') is not True
                    or failure.get('sha256') != item.sha256):
                return
            if failure.get('reviewed') is True:
                return
            if disposition == 'confirmed_by_receipt' and not receipt_lookup(item):
                raise ValueError('Exact durable upload receipt is unavailable.')
            marker_row = next((row for row in state.recovery_markers()
                               if row[0] == item.source.path
                               and row[1] == item.sha256), None)
            if marker_row is None:
                raise ValueError('Linked upload marker changed during review.')
            marker = marker_row[2]
            state.review_uncertainty(marker)

        def earlier_blocker_details(
            item: WatchQueueItem,
        ) -> tuple[str, str, str]:
            """Return exact prior uncertain marker identity without changing it.

            Args:
                item (WatchQueueItem): Current head blocked before dispatch.

            Returns:
                tuple[str, str, str]: Marker digest, prior path and attempted hash.
            """
            state = self.state
            if state is None:
                raise ValueError('Earlier linked upload history is unavailable.')
            intent = journal.data.get('recovery_intent')
            if isinstance(intent, dict) and intent.get('item_id') == item.item_id:
                prior_path = intent.get('blocker_path')
                prior_hash = intent.get('blocker_sha256')
                prior_marker = intent.get('blocker_marker')
                if (isinstance(prior_path, str) and isinstance(prior_hash, str)
                        and isinstance(prior_marker, str)
                        and state.recovery_marker_status(
                            prior_path, prior_hash, prior_marker,
                        ) is not None):
                    return prior_marker, prior_path, prior_hash
            marker_row = next(iter(state.recovery_markers()), None)
            if marker_row is None:
                raise ValueError('Earlier linked upload identity is unavailable.')
            prior_path, marker_hash, marker = marker_row
            return marker, prior_path, marker_hash

        def earlier_blocker_review(item: WatchQueueItem, marker: str) -> None:
            """Review the existing older linked uncertainty under its lease.

            Args:
                item (WatchQueueItem): Never-dispatched current head B.
                marker (str): Exact earlier uncertainty marker shown to the user.

            Returns:
                None: Marks only the existing earlier uncertainty as reviewed.
            """
            state = self.state
            if state is None:
                raise ValueError('Earlier linked upload history is unavailable.')
            intent = journal.data.get('recovery_intent')
            if not isinstance(intent, dict):
                raise ValueError('Earlier linked review intent is unavailable.')
            prior_path = intent.get('blocker_path')
            prior_hash = intent.get('blocker_sha256')
            expected_marker = intent.get('blocker_marker')
            if not isinstance(prior_path, str) or not isinstance(prior_hash, str):
                raise ValueError('Earlier linked review identity is unavailable.')
            if expected_marker != marker:
                raise ValueError('Earlier linked review marker changed.')
            reviewed = state.recovery_marker_status(prior_path, prior_hash, marker)
            if reviewed is None:
                raise ValueError('Earlier linked upload marker changed.')
            if reviewed:
                return
            state.review_uncertainty(marker)

        mode = 'linked' if self.linked_target is not None else 'legacy'

        def current_mode() -> str:
            """Read the live GUI mode and reject unavailable/stale ownership.

            Returns:
                str: Current linked mode, either verified API-key mode as
                    legacy, or unavailable on mismatch.
            """
            admission = getattr(self, '_gui_admission', None)
            if admission is None:
                return mode
            try:
                state = admission[0].view().state
            except (ModeCoordinatorError, RuntimeError):
                return 'unavailable'
            if state in LEGACY_UPLOAD_STATES:
                return 'legacy'
            if state == 'linked_active':
                return 'linked'
            return 'unavailable'

        def current_binding() -> str:
            """Checkpoint current worker admission before recovery decisions.

            Returns:
                str: Exact admitted binding, or unavailable when config changed.
            """
            if self._lease_release_started:
                return 'unavailable'
            if self._once_work is not None:
                try:
                    self._once_work.checkpoint()
                except (ModeCoordinatorError, ValueError, RuntimeError):
                    return 'unavailable'
            return journal.binding if current_mode() == mode else 'unavailable'

        self.recovery_coordinator = WatchRecoveryCoordinator(
            journal, pipeline, self._linked_lease, receipt_lookup,
            lambda: self._physical_transport_state() is not False,
            current_binding, current_mode, linked_review,
            earlier_blocker_details=earlier_blocker_details,
            earlier_blocker_review=earlier_blocker_review,
            decision_gate=self._recovery_gate,
            decision_allowed=lambda: not self._lease_release_started,
        )
        self._watch_mode_reader = current_mode
        self._watch_binding_reader = current_binding

    def _has_exact_saved_watch_receipt(self, item: WatchQueueItem) -> bool:
        """Prove a queue-bound server insertion from durable linked history.

        Args:
            item (WatchQueueItem): Exact item whose dispatch may have completed.

        Returns:
            bool: True only for its validated fresh-insert response and image ID.
        """
        state = self.state
        target = self.linked_target
        if state is None or target is None or not item.sha256:
            return False
        record = state.data['uploaded_paths'].get(item.source.path)
        response = record.get('response', {}) if isinstance(record, dict) else {}
        if item.photo_operation_gallery_id:
            if (not isinstance(record, dict) or record.get('sha256') != item.sha256
                    or not isinstance(response, dict) or response.get('queue_item_id') != item.item_id
                    or item.photo_operation_gallery_id != target.gallery_id):
                return False
            identity = PhotoUploadIdentity(item.item_id, target.gallery_id, item.sha256, item.source.size)
            fields = {
                key: value for key, value in response.items()
                if key not in ('uploaded', 'scanned', 'image_ids', 'queue_item_id')
            }
            try:
                status, _image_id = identity.observe(fields)
            except ValueError:
                return False
            return status == 'confirmed'
        image_ids = response.get('image_ids') if isinstance(response, dict) else None
        filenames = response.get('filenames') if isinstance(response, dict) else None
        return bool(
            isinstance(record, dict)
            and isinstance(response, dict)
            and record.get('sha256') == item.sha256
            and response.get('queue_item_id') == item.item_id
            and response.get('ok') is True
            and response.get('upload_evidence') == 'fresh_insert_v1'
            and type(response.get('gallery_id')) is int
            and response.get('gallery_id') == target.gallery_id
            and type(response.get('uploaded')) is int
            and response.get('uploaded') == 1
            and type(response.get('scanned')) is int
            and response.get('scanned') >= 0
            and isinstance(image_ids, list) and len(image_ids) == 1
            and type(image_ids[0]) is int
            and 0 < image_ids[0] <= LINKING_GALLERY_ID_MAX
            and isinstance(filenames, list) and len(filenames) == 1
            and isinstance(filenames[0], str) and bool(filenames[0])
        )

    def load_watch_recovery_remote(
        self, snapshot: WatchRecoverySnapshot,
        cancelled: threading.Event | None = None,
    ) -> WatchRecoveryRemote | None:
        """Read the last exact checkable receipt image or a catalogue observation.

        Args:
            snapshot (WatchRecoverySnapshot): Head and authority captured for review.
            cancelled (threading.Event | None): Optional dialog-owned read fence.

        Returns:
            WatchRecoveryRemote | None: Authorized bounded bytes and their display
                label, or None for a lost binding, incomplete catalogue or absent
                image. The bytes grant no recovery decision authority.
        """
        target = self.linked_target
        if target is None:
            return None

        def current() -> bool:
            """Check that the same target still authorizes the optional read.

            Returns:
                bool: Current uncancelled target matches the reviewed binding.
            """
            return (
                (cancelled is None or not cancelled.is_set())
                and self.linked_target is target
                and target.binding() == snapshot.target_binding
                and target.session.can_upload()
            )

        if not current():
            return None
        items = self._queue.items() if self._queue is not None else []
        confirmed = next((item for item in reversed(items)
                          if item.state == 'acknowledged'
                          and item.sequence == snapshot.last_confirmed_sequence), None)
        photo_id: int | None = None
        evidence_kind: Literal['receipt', 'observation'] = 'observation'
        if confirmed is not None and self.state is not None:
            record = self.state.data['uploaded_paths'].get(confirmed.source.path, {})
            response = record.get('response', {}) if isinstance(record, dict) else {}
            image_ids = response.get('image_ids') if isinstance(response, dict) else None
            if (self._has_exact_saved_watch_receipt(confirmed)
                    and isinstance(image_ids, list) and len(image_ids) == 1):
                photo_id = image_ids[0]
                evidence_kind = 'receipt'
        if photo_id is None:
            started = time.monotonic()
            after_id: int | None = None
            last_photo = None
            for _page_index in range(WATCH_RECOVERY_PREVIEW_PAGE_LIMIT):
                if (time.monotonic() - started
                        >= WATCH_RECOVERY_PREVIEW_TIME_LIMIT_SECONDS or not current()):
                    return None
                page = target.session.media_page(
                    target.gallery_id, after_id, cancelled=cancelled,
                )
                if page.photos:
                    last_photo = page.photos[-1]
                after_id = page.next_after
                if after_id is None:
                    break
            else:
                return None
            if last_photo is None:
                return None
            photo_id = last_photo.image_id
        if not current():
            return None
        body, _mime = target.session.media_photo(
            target.gallery_id, photo_id, True, cancelled=cancelled,
            cache_eligible=False, preload_eligible=False,
        )
        if not current() or len(body) > PREVIEW_MAX_BYTES:
            return None
        return body, evidence_kind

    def run(self) -> None:
        """Run the watcher while retaining its target lease through shutdown.

        Returns:
            None: Reports unsafe redirects, retains pending work and releases
                an acquired lease after the worker has stopped.
        """
        gui_work: Optional[CoordinatedWork] = None
        pipeline = UploadPipelineLease(watcher_state.CONFIG_DIR)
        self._pipeline_lease = pipeline
        try:
            try:
                pipeline.acquire()
            except LinkedTargetLeaseError as exc:
                self._profile_lease_failure = WatchHealthLeaseFact(
                    "profile", exc.reason, exc.stage,
                    observed_monotonic=time.monotonic(),
                )
                raise
            self._pipeline_held = True
            gui_admission = getattr(self, '_gui_admission', None)
            if gui_admission is not None:
                owner, port = gui_admission
                kind = 'linked' if self.linked_target is not None else 'legacy'
                gui_work = owner.acquire(kind, port)
                self._once_work = gui_work
                self.remote_inventory.before_request = gui_work.checkpoint
            self._run_owned()
        except (GalleryKeyRedirectError, ModeCoordinatorError) as exc:
            self.drain_error = ('Gallery API redirect was refused; pending photographs are retained.'
                                if isinstance(exc, GalleryKeyRedirectError) else
                                'Upload mode could not be verified; pending photographs are retained.')
            self.stop_event.set()
            try:
                self.persist_drain()
            finally:
                self.emit('error', self.drain_error)
        except Exception as exc:  # noqa: BLE001
            self.drain_error = self._unexpected_error_summary(exc)
            self.stop_event.set()
            try:
                self.persist_drain()
            except Exception:  # noqa: BLE001
                self.drain_error += ' Recovery state could not be persisted.'
            finally:
                self.emit('error', self.drain_error)
        finally:
            while True:
                if not self._retained_stop_publication_done.wait(
                        WATCHER_OWNER_WAIT_POLL_SECONDS):
                    self._set_lifecycle_wait('retained_stop_publication')
                    continue
                self._set_lifecycle_wait('')
                wait_force_finish = False
                release_admitted = False
                with self._force_finish_lease_lock:
                    if (not self._retained_stop_publication_done.is_set()
                            or not self._force_finish_publication_done.is_set()):
                        wait_force_finish = True
                    else:
                        self._lease_release_started = True
                        release_admitted = True
                if wait_force_finish:
                    if not self._force_finish_publication_done.wait(
                            WATCHER_OWNER_WAIT_POLL_SECONDS):
                        self._set_lifecycle_wait('force_finish_publication')
                    continue
                if release_admitted:
                    while not self._recovery_gate.acquire(
                            timeout=WATCHER_OWNER_WAIT_POLL_SECONDS):
                        self._set_lifecycle_wait('recovery_decision_exit')
                    self._recovery_gate.release()
                    self._set_lifecycle_wait('')
                    self._set_lifecycle_phase('ownership_cleanup')
                    release_errors = []
                    if gui_work is not None:
                        try:
                            gui_work.close()
                        except Exception as exc:  # noqa: BLE001
                            release_errors.append(('mode', type(exc).__name__))
                        else:
                            self._once_work = None
                    try:
                        pipeline.release()
                    except Exception as exc:  # noqa: BLE001
                        release_errors.append(('pipeline', type(exc).__name__))
                    else:
                        self._pipeline_held = False
                        self._pipeline_lease = None
                    if self._linked_lease is not None:
                        try:
                            self._linked_lease.release()
                        except Exception as exc:  # noqa: BLE001
                            release_errors.append(('target', type(exc).__name__))
                        else:
                            self._linked_lease = None
                    if release_errors:
                        self._ownership_cleanup_error = (
                            'Watcher ownership cleanup needs recovery: '
                            + ', '.join(f'{owner}={error}'
                                        for owner, error in release_errors)
                        )
                        self._set_diagnostic_phase('ownership_cleanup_failed')
                        self._health_facts = replace(
                            self._health_facts, lifecycle_wait=True,
                            consumer_phase=self._diagnostic_phase,
                        )
                        self._set_lifecycle_phase(
                            'ownership_cleanup', failed=True,
                        )
                    else:
                        self._set_lifecycle_phase(None)
                    publish_capture_control(self.events, {
                        "kind": "watcher_start_finished",
                        "payload": {"worker": self},
                    })
                    break
            if self._queue_persistence_error or self._ownership_cleanup_error:
                self._publish_lifecycle_projection_safely()

    def _unexpected_error_summary(self, error: BaseException) -> str:
        """Describe an unexpected worker error without its sensitive message.

        Args:
            error (BaseException): Exception caught at the watcher owner boundary.

        Returns:
            str: Fixed phase, safe class name and last local source location.
        """
        phase = getattr(self, '_diagnostic_phase', 'worker')
        if phase not in {
            'startup', 'continuation_admission', 'initial_scan', 'scan',
            'candidate', 'initial_fingerprint', 'inventory', 'upload',
            'acknowledgement', 'shutdown_wait', 'completed', 'stopped',
            'force_finished', 'worker',
        }:
            phase = 'worker'
        error_type = type(error).__name__
        if re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]{0,63}', error_type) is None:
            error_type = 'Exception'
        source = 'unknown'
        current = error.__traceback__
        while current is not None:
            code = current.tb_frame.f_code
            source_path = Path(code.co_filename).as_posix().casefold()
            legacy_label = 'winapp/gallery_watch_upload.pyw'
            legacy_source = (
                source_path == legacy_label
                or source_path.endswith('/' + legacy_label)
            )
            worker_label = 'winapp/uploader/watcher/workers/watcher.py'
            worker_source = (
                source_path == worker_label
                or source_path.endswith('/' + worker_label)
            )
            if ((legacy_source or worker_source)
                    and current.tb_frame.f_locals.get('self') is self):
                function = code.co_name
                if re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]{0,63}', function):
                    label = worker_label if worker_source else 'gallery_watch_upload.pyw'
                    source = f'{label}:WatcherThread.{function}:{current.tb_lineno}'
            current = current.tb_next
        return (
            f'Watcher failed phase={phase} error_type={error_type} '
            f'source={source}; pending photographs are retained.'
        )

    def _run_owned(self) -> None:
        """Observe sources or drain one recoverable queue until its terminal state.

        Returns:
            None: Pending/error/force-finished state survives restart; a durable
                force-finish marker prevents recovery or automatic replay.
        """
        folder = (getattr(self, '_watch_folder_override', None)
                  or Path(self.config.watched_folder))
        if self._queue is not None and self._queue.data.get('initial_captured') is True:
            try:
                self._queue.restore()
            except PermissionError:
                # Windows readers can briefly deny atomic replacement. Retry
                # strict verification once with the same physical leases.
                if self.stop_event.wait(WATCHER_OWNER_WAIT_POLL_SECONDS):
                    return
                self._queue.restore()
            self._retained_stop_durable = (
                self._queue.data.get('retained_stop') is True
            )
            self._force_finish_durable = self._queue.force_finished
            self._set_lifecycle_phase(
                None,
                durable=(True if self._retained_stop_durable
                         or self._force_finish_durable else None),
            )
            if self._retained_stop_durable:
                self._health_facts = replace(
                    self._health_facts, retained_stop=True,
                    finish_active=True, capture_active=False,
                )
            self.drain_requested_at = float(self._queue.data['cutoff'])
            self.drain_only = self.drain_requested_at > 0
            if self.drain_only:
                self.drain_event.set()
        if self._queue is not None and self._queue.force_finished:
            self._force_finish_requested.set()
            self._force_stop_requested.set()
            self._producer_stop.set()
            self.stop_event.set()
            self._set_producer_phase('finished')
            self._set_diagnostic_phase('force_finished')
            self.emit_queue_snapshot()
            self.emit('warning', gettext_noop('Watcher session was explicitly force-finished; pending sources remain retained.'))
            return
        pipeline = self._pipeline_lease
        if pipeline is not None and self._queue is not None:
            self._initialize_recovery_coordinator(pipeline)
            self._retry_saved_recovery_decision()
            if self._queue.data.get('retained_stop') is True:
                self._recovery_review_only = not (
                    self._continue_retained and not self._recovery_review_only
                    and self.recovery_coordinator is not None
                    and self.recovery_coordinator.resume_pending_at_start()
                )
        self._set_diagnostic_phase('startup')
        recursive_override = getattr(self, '_watch_recursive_override', None)
        recursive = (self.config.watch_recursive if recursive_override is None
                     else recursive_override)
        if self.linked_target is not None and self.state is None:
            self.drain_error = 'Linked upload recovery state is unavailable.'
            self.persist_drain()
            self.emit('error', self.drain_error)
            return
        upload_url = (self.linked_target.issuer if self.linked_target is not None
                      else http_transport.normalize_upload_url(self.config.gallery_url))
        if (not upload_url
                or self._armed_root_identity is None and not folder.is_dir()
                or (self.linked_target is None and not self.config.api_key.strip())):
            self.drain_error = "Readable watch folder and saved connection required."
            self.persist_drain()
            self.emit("error", self.drain_error)
            return
        if not self.initial_captured:
            try:
                if not self._fresh_start and capacity_handoff_overlaps(
                    watcher_state.CONFIG_DIR, folder.absolute(), recursive,
                    active_session_id=(
                        str(self._queue.data.get('session_id', ''))
                        if self._queue is not None else None
                    ),
                    binding=(self._queue.binding if self._queue is not None else ''),
                    scope=(self._queue.scope if self._queue is not None else ''),
                ):
                    self.drain_error = gettext(
                        'This folder overlaps an earlier Watcher capture. Review that exact '
                        'session first. Use ordinary Import only for photos confirmed absent '
                        'from its accepted FIFO, or start Watcher in a separate empty folder, '
                        'wait for its initial scan to finish, then add only those photos. '
                        'Keep the original session and photos for review.'
                    )
                    self.stop_event.set()
                    self.persist_drain()
                    self.emit('error', self.drain_error)
                    return
            except (OSError, ValueError, RuntimeError):
                self.drain_error = gettext(
                    'Earlier capture handoff could not be verified. Review retained '
                    'capture history before starting another session.'
                )
                self.stop_event.set()
                self.persist_drain()
                self.emit('error', self.drain_error)
                return
            if self._update_pause_requested():
                self.persist_drain()
                return
            initial_attempt = 0
            uncertain_initial: list[WatchSource] | None = None
            while not self.initial_captured:
                if (self.stop_event.is_set() or self.drain_event.is_set()
                        or self._update_pause_requested()):
                    self.persist_drain()
                    return
                message = ''
                if uncertain_initial is not None:
                    try:
                        committed = self._restore_initial_publication(
                            uncertain_initial,
                        )
                    except (OSError, RuntimeError):
                        message = gettext_noop(
                            'Watcher is waiting to verify the startup queue. Pending uploads are kept.'
                        )
                    except ValueError:
                        self.drain_error = gettext_noop(
                            'Startup queue could not be verified. Keep the original folder and review this session.'
                        )
                        self.stop_event.set()
                        self._publish_observation(('error', self.drain_error))
                        return
                    else:
                        if committed:
                            self._set_discovery_state(False)
                            with self._admission_lock:
                                self._activate_initial_boundary(uncertain_initial)
                            uncertain_initial = None
                            break
                        # The shell is exact, so retry this same complete scan.
                        # A newer scan would silently widen the historical
                        # baseline merely because publication needed recovery.
                        try:
                            root_info = self._queue.folder.stat()
                            root_observation = (
                                int(root_info.st_dev), int(root_info.st_ino),
                            )
                        except OSError:
                            root_observation = None
                        root_issue = self._armed_root_identity_issue(
                            root_observation,
                        )
                        if root_issue is not None:
                            self._set_discovery_state(True, 'scan_incomplete')
                            message = root_issue
                        else:
                            try:
                                with self._admission_lock:
                                    self._queue.capture_initial(uncertain_initial)
                                    self._activate_initial_boundary(uncertain_initial)
                            except (OSError, ValueError, RuntimeError):
                                message = gettext_noop(
                                    'Watcher is waiting to verify the startup queue. Pending uploads are kept.'
                                )
                            else:
                                self._set_discovery_state(False)
                                uncertain_initial = None
                                break
                if not message:
                    self._set_diagnostic_phase('initial_scan')
                    try:
                        discovery = discover_watch_sources_partial(
                            folder, watcher_state.SUPPORTED_SUFFIXES, recursive,
                        )
                    except (OSError, ValueError, RuntimeError):
                        discovery = None
                    root_issue = (
                        None if discovery is None else
                        self._armed_root_identity_issue(discovery.root_identity)
                    )
                    if root_issue is not None:
                        self._set_discovery_state(True, 'scan_incomplete')
                        message = root_issue
                    elif discovery is None or not discovery.complete:
                        self._set_discovery_state(True, 'scan_incomplete')
                        message = gettext_noop(
                            'Check access to the watched folder. WinApp will retry automatically.'
                        )
                    else:
                        observations = list(discovery.sources)
                        # Keep this first complete scan even if rechecking the
                        # same root or publishing its baseline must wait.
                        uncertain_initial = observations
                        self._set_discovery_state(False)
                        try:
                            root_info = self._queue.folder.stat()
                            root_observation = (
                                int(root_info.st_dev), int(root_info.st_ino),
                            )
                        except OSError:
                            root_observation = None
                        root_issue = self._armed_root_identity_issue(
                            root_observation,
                        )
                        if root_issue is not None:
                            self._set_discovery_state(True, 'scan_incomplete')
                            message = root_issue
                        else:
                            try:
                                with self._admission_lock:
                                    self._queue.capture_initial(observations)
                                    self._activate_initial_boundary(observations)
                            except (OSError, ValueError, RuntimeError):
                                message = gettext_noop(
                                    'Watcher is waiting to verify the startup queue. Pending uploads are kept.'
                                )
                if self.initial_captured:
                    break
                if self._producer_error != message:
                    self._producer_error = message
                    self._publish_observation(('warning', message))
                if (self.stop_event.wait(
                        self._producer_retry_delay(initial_attempt + 1))):
                    return
                initial_attempt += 1
        if not self.drain_only and not self.stop_event.is_set():
            publish_capture_control(self.events, {
                "kind": "watcher_start_ready",
                "payload": {"worker": self, "ignored": len(self.initial_paths)},
            })
        gate = getattr(self, '_continuation_gate', None)
        if gate is not None:
            self._set_diagnostic_phase('continuation_admission')
            ready = getattr(self, '_continuation_ready', None)
            if ready is not None:
                ready.set()
            deadline = (
                time.monotonic()
                + WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS
            )
            while not gate.is_set():
                if (self.stop_event.is_set() or self.drain_event.is_set()
                        or self._update_pause_requested()):
                    self.persist_drain()
                    return
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    with self._admission_lock:
                        if gate.is_set():
                            continue
                        self.drain_error = (
                            'Update resume confirmation timed out; pending '
                            'photographs are retained.'
                        )
                        self.stop_event.set()
                    self.persist_drain()
                    self.emit('error', self.drain_error)
                    return
                gate.wait(min(
                    remaining, WATCHER_UPDATE_PAUSE_POLL_SECONDS,
                ))
            if (self.stop_event.is_set() or self.drain_event.is_set()
                    or self._update_pause_requested()):
                self.persist_drain()
                return
        self.emit("info", f"Watching {folder}")
        self.emit("info", f"Upload endpoint: {upload_url}")
        self.emit(
            "info",
            f"Remote inventory reconnect interval: {self.config.inventory_refresh_seconds:g} seconds.",
        )
        if self.config.attach_sim_camera_metadata:
            self.emit(
                "info",
                "[simconnect] Flight Simulator location metadata enabled. "
                "Optional location reads have a bounded caller deadline.",
            )
        else:
            self.emit(
                "info",
                "[simconnect] Flight Simulator location metadata disabled.",
            )
        self.emit(
            "info",
            f"Ignoring {len(self.initial_paths)} existing image file(s).",
        )
        if self.stop_event.is_set() or self._update_pause_requested():
            self.persist_drain()
            return
        if not self._force_stop_requested.is_set():
            self._producer_stop.clear()
        self._seed_pending_stability()
        self._ensure_capture_producer(folder)
        self._start_producer_supervisor(folder)
        try:
            while (not self.stop_event.is_set()
                   and not self._update_pause_requested()):
                self._consumer_heartbeat_monotonic = time.monotonic()
                self._set_diagnostic_phase('scan')
                try:
                    if self._queue_persistence_error and (
                            self._physical_transport_state() is False):
                        # Exact readback can settle either owner's fault and may
                        # persist normalization of an interrupted dispatch.
                        recovery_revision = (
                            self._queue_persistence_fault_revision()
                        )
                        self._queue.restore()
                        if self._clear_queue_persistence_fault(recovery_revision):
                            self._signal_producer_wake()
                    if not self._queue_persistence_error:
                        self.scan_once(
                            folder, upload_url, allow_inline_discovery=False,
                        )
                        if self._queue.head() is None and not self.drain_event.is_set():
                            self._warm_initial_fingerprint()
                except (ModeCoordinatorError, GalleryKeyRedirectError):
                    raise
                except (OSError, ValueError, RuntimeError):
                    message = (
                        'Queue persistence needs recovery; sources retained.'
                    )
                    self._record_queue_persistence_fault(message)
                try:
                    # Preserve producer scan-lock -> journal-lock order at Finish.
                    if (self.drain_event.is_set()
                            and self._scan_lock.acquire(blocking=False)):
                        try:
                            if (not self._producer_error
                                    and not self._queue_persistence_error
                                    and not self._discovery_incomplete
                                    and self._queue.complete(max(
                                        WATCH_QUEUE_STABILITY_MIN_SECONDS,
                                        self.config.stable_seconds,
                                    ))):
                                scan_evidence = getattr(
                                    self, '_last_complete_scan_evidence', None,
                                )
                                if (scan_evidence is not None
                                        and self.drain_manifest is not None
                                        and self.drain_manifest.parent
                                        == self._queue.path.parent):
                                    try:
                                        release_completed_active_capture_scope(
                                            watcher_state.CONFIG_DIR,
                                            self._queue, scan_evidence,
                                        )
                                    except (OSError, RuntimeError, ValueError):
                                        # Keep the marker; next matching Start
                                        # verifies it outside the profile lock.
                                        pass
                                break
                        finally:
                            self._scan_lock.release()
                except (OSError, ValueError):
                    message = (
                        'Final queue acknowledgement could not be persisted.'
                    )
                    self._record_queue_persistence_fault(message)
                    self._publish_observation(('error', message))
                self._consumer_wake.wait(WATCH_QUEUE_RECONCILE_SECONDS)
                self._consumer_wake.clear()
        finally:
            self._set_producer_phase(
                'finished' if self._queue.data.get('completed') is True
                else 'stopping',
            )
            self._producer_supervisor_stop.set()
            self._signal_producer_wake()
            supervisor = self._producer_supervisor_thread
            while supervisor is not None and supervisor.is_alive():
                supervisor.join(timeout=WATCHER_OWNER_WAIT_POLL_SECONDS)
            self._producer_stop.set()
            self._signal_producer_wake()
            producer = self._producer_thread
            while producer is not None and producer.is_alive():
                producer.join(timeout=WATCHER_OWNER_WAIT_POLL_SECONDS)
                if producer.is_alive():
                    self._set_lifecycle_wait('producer_exit')
            # A caller deadline does not attest termination of DNS/socket work.
            # Keep this worker's leases until the actual admitted request ends.
            pending = self._pending_transport
            while pending is not None and not pending.wait(
                    WATCHER_OWNER_WAIT_POLL_SECONDS):
                self._set_lifecycle_wait('physical_transport_exit')
            self._set_lifecycle_wait('')
            self._cancel_watch_recovery_incidents()
        self.persist_drain()
        self._set_diagnostic_phase(
            'completed' if self._queue.data['completed'] else 'stopped'
        )
        self.emit_queue_snapshot()
        self.emit('info', gettext_noop('Watcher stopped; pending photographs are retained.'))

    def saved_decision_retry_pending(self) -> bool:
        """Project whether the live owner has scheduled its own decision retry.

        Returns:
            bool: An active owner will recheck the same saved decision after
                the transient local failure. This fact grants no authorization.
        """
        return self.is_alive() and self._saved_decision_retry_at > 0

    def _retry_saved_recovery_decision(self) -> bool:
        """Settle a previously authorized local decision before FIFO dispatch.

        Returns:
            bool: Whether an unresolved decision requires this pass to stop.
            Exact disappearance after the coordinator publishes releases the
            fence. Missing or changed evidence retains the original decision.

        Raises:
            RuntimeError: The existing authority or persistence owner refused
                a state transition for a reason other than local I/O.
        """
        journal = self._queue
        owner = self.recovery_coordinator
        intent = journal.data.get('recovery_intent') if journal is not None else None
        if not isinstance(intent, dict):
            self._saved_decision_retry_at = 0.0
            self._saved_decision_failures = 0
            self._saved_decision_refused_id = None
            return False
        head = journal.head()
        if (owner is None or head is None or journal.force_finished
                or self._force_finish_requested.is_set()
                or self.stop_event.is_set() or self._update_pause_requested()
                or self._physical_transport_state() is not False
                or journal.recovery_decision_active.is_set()
                or self._saved_decision_refused_id == head.item_id
                or time.monotonic() < self._saved_decision_retry_at):
            return True
        try:
            owner.repair_interrupted_decision()
        except OSError as error:
            self._saved_decision_failures += 1
            delay = bounded_retry_delay(
                self._producer_retry_delay(self._saved_decision_failures),
                WATCHER_PRODUCER_RETRY_MAX_SECONDS, 0.0,
                repeated=self._saved_decision_failures > 1, jitter_sample=random(),
            )
            self._saved_decision_retry_at = time.monotonic() + delay
            if self._saved_decision_failures == 1:
                logging.info('Saved Watcher decision awaits local persistence: %s', type(error).__name__)
            return True
        except ValueError as error:
            if journal.recovery_decision_active.is_set():
                return True
            self._saved_decision_refused_id = head.item_id
            logging.info('Saved Watcher decision requires exact evidence: %s', type(error).__name__)
            return True
        self.apply_recovery_decision()
        self._saved_decision_retry_at = 0.0
        self._saved_decision_failures = 0
        self._saved_decision_refused_id = None
        return isinstance(journal.data.get('recovery_intent'), dict)

    def scan_once(
        self,
        folder: Path,
        upload_url: str,
        *,
        allow_inline_discovery: bool = True,
    ) -> None:
        """Reconcile direct callers, then advance heads until the first unresolved item.

        Args:
            folder (Path): Original source folder, already observed by a live producer.
            upload_url (str): Captured legacy endpoint or linked issuer.
            allow_inline_discovery (bool): Explicit direct/--once compatibility
                permission to reconcile on the consumer; GUI capture passes False
                and keeps discovery on its independently supervised producer.

        Returns:
            None: Preserves strict FIFO across success, local waits and all failures.

        Raises:
            OSError: Accepted queue evidence cannot be durably published.
            ValueError: Source, target or queue ownership cannot be verified.
            ModeCoordinatorError: Current upload-mode evidence changed.
            GalleryKeyRedirectError: A credential-bearing redirect is unsafe.
        """
        if allow_inline_discovery:
            try:
                self._reconcile_watch_queue(folder)
            except (OSError, ValueError, RuntimeError):
                if self._queue_persistence_error:
                    return
        while not self.stop_event.is_set() and not self._update_pause_requested():
            if self._retry_saved_recovery_decision():
                return
            before = self._queue.head()
            if before is None:
                return
            while (self._recovery_review_only and not self.stop_event.is_set()
                   and not self._update_pause_requested()):
                if isinstance(self._queue.data.get('recovery_intent'), dict):
                    return
                self._consumer_wake.wait(WATCHER_UPDATE_PAUSE_POLL_SECONDS)
                self._consumer_wake.clear()
            self._consume_head(folder, upload_url)
            after = self._queue.head()
            if after is not None and after.item_id == before.item_id:
                return

    def _consume_head(self, folder: Path, upload_url: str) -> None:
        """Serialize queue advancement against one explicit recovery decision.

        Args:
            folder (Path): Original capture folder for direct --once reconciliation.
            upload_url (str): Captured legacy upload endpoint or linked issuer.

        Returns:
            None: Advances one head while excluding concurrent review mutation.
        """
        with self._recovery_gate:
            self._consume_head_under_recovery_gate(folder, upload_url)

    def _consume_head_under_recovery_gate(
        self, folder: Path, upload_url: str,
    ) -> None:
        """Advance only the oldest durable source generation through its pipeline.

        Args:
            folder (Path): Original capture folder for direct --once reconciliation.
            upload_url (str): Captured legacy upload endpoint or linked issuer.

        Returns:
            None: Resolves one head or retains its exact blocking/retry state;
                a pending force-finish intent prevents any new dispatch.

        Raises:
            OSError: Durable queue evidence cannot be published.
            ValueError: Source/queue ownership cannot be established.
            ModeCoordinatorError: Current upload-mode evidence changed.
            GalleryKeyRedirectError: A credential-bearing redirect is unsafe.
        """
        journal = self._queue
        if journal is None or journal.data.get('order_verified') is not True:
            self.drain_error = 'Legacy queue has no provable FIFO order; review required.'
            self.persist_drain()
            self.emit_queue_snapshot()
            return
        if self._force_finish_requested.is_set() or journal.force_finished:
            return
        if journal.data.get('retained_stop') is True:
            self._recovery_review_only = True
            return
        item = journal.head()
        if item is None:
            return
        if item.state in ('dispatching', 'uploading'):
            # A write-ahead state may represent a request whose reply was lost.
            # Never replay it; exact restore converts interrupted dispatch to
            # uncertain and keeps the original receipt/review boundary.
            if (self._pending_transport is None
                    or self._pending_transport.is_set()):
                try:
                    journal.restore()
                except (OSError, ValueError, RuntimeError):
                    self._record_queue_persistence_fault(
                        'Interrupted upload result remains unconfirmed.',
                        owner='consumer',
                    )
            return
        self._record_consumer_progress(item, 'head_selected')
        approved_upload = journal.approved_upload_matches(
            item, 'linked' if self.linked_target is not None else 'legacy',
        )
        if self._pending_transport is not None and not self._pending_transport.is_set():
            return
        path = Path(item.source.path)
        if item.state == 'uncertain' and not item.photo_operation_gallery_id:
            # A locally saved live acknowledgement can survive a subsequent
            # queue-publication failure. A hash-only inventory match cannot.
            if self._has_exact_saved_watch_receipt(item):
                self.acknowledge_photo(path, expected_item=item)
            return
        if item.state == 'auth_required':
            if self.linked_target is None or not self.linked_target.session.can_upload():
                return
            # Only a usable replacement session with the journal's exact
            # verified binding/scope can recover a rejected authorization.
            item = journal.update(item, state='observed', reason='')
        if item.state == 'blocked':
            return
        monotonic_deadline = self._retry_monotonic_deadlines.get(item.item_id)
        if monotonic_deadline is not None:
            if time.monotonic() < monotonic_deadline:
                return
        elif time.time() < item.next_retry_at:
            return
        self._retry_monotonic_deadlines.pop(item.item_id, None)
        if self.stop_event.is_set() or self._update_pause_requested():
            return
        self._active_queue_item = item
        self._watch_dispatch_started = False
        self._dispatch_refused_for_intent.clear()
        acknowledged = False
        try:
            operation_endpoint = ''
            if item.photo_operation_gallery_id:
                item, operation_endpoint, recovered = self._observe_photo_operation(item, upload_url)
                self._active_queue_item = item
                if recovered is not None:
                    self._acknowledge_watched_upload(path, item, recovered)
                    acknowledged = True
                    return
            self._set_diagnostic_phase('candidate')
            if not path.is_file():
                self._defer_source_boundary(
                    item,
                    'Oldest photograph is missing; restore its source.',
                    'Check access to the watched folder. WinApp will retry automatically.',
                )
                return
            stable = self.stability.stable(path)
            if not stable:
                if item.state != 'stabilizing':
                    journal.update(item, state='stabilizing', phase='stability', reason='')
                return
            self._record_consumer_progress(item, 'stability_verified')
            source_metadata = path.lstat()
            observed_source = observe_watch_source(
                path, time.time(), info=source_metadata,
            )
            if observed_source.signature != item.source.signature:
                journal.update(item, state='blocked', phase='source',
                               reason='Accepted source generation changed; review required.')
                return
            source_segment = _file_segment(path, metadata=source_metadata)
            file_hash = read_verified_linked_source(source_segment)
            source_snapshot = replace(
                source_segment, expected_sha256=file_hash,
            )
            if (approved_upload or item.photo_operation_gallery_id) and file_hash != item.sha256:
                journal.update(item, state='blocked', phase='source',
                               reason='Approved source bytes changed; review required.')
                return
            expected = self._expected_source_hashes.get(str(path))
            if expected and expected != file_hash:
                journal.update(item, state='blocked', phase='source',
                               reason='Accepted import source bytes changed; review required.')
                return
            size = source_snapshot.size
            item = journal.update(item, sha256=file_hash, state='preparing', phase='hash')
            self._record_consumer_progress(item, 'source_prepared')
            self._active_queue_item = item
            approved_upload = journal.approved_upload_matches(
                item, 'linked' if self.linked_target is not None else 'legacy',
            )
            owned_photo = (str(path), file_hash, item.item_id) if item.photo_operation_gallery_id else None
            if self.linked_target is not None and (
                    self.state.has_unresolved_upload(owned_photo=owned_photo) if owned_photo is not None
                    else self.state.has_unresolved_upload()):
                journal.update(item, state='blocked', phase='prior_upload_review',
                               reason='Earlier linked upload has an unknown result; review required.')
                return
            if (self.linked_target is not None
                    and self.state.has_uncertain_source(path, file_hash)
                    and owned_photo is None
                    and not approved_upload):
                journal.update(item, state='uncertain', phase='recovery',
                               reason='This source has an unknown earlier upload; review required.')
                return
            confirmed_hash = any(
                other.state == 'acknowledged' and other.sha256 == file_hash
                for other in journal.items()
            )
            if self.linked_target is not None:
                confirmed_hash = confirmed_hash or self.state.already_uploaded_hash(file_hash)
            if str(path) in journal.data['initial']:
                initial_hash = journal.data.get('initial_hashes', {}).get(str(path))
                if initial_hash is None:
                    journal.update(item, state='blocked', phase='source',
                                   reason='Changed historical source has no original fingerprint; review required.')
                    return
                confirmed_hash = confirmed_hash or initial_hash == file_hash
            if confirmed_hash and not item.photo_operation_gallery_id:
                if not self._verify_duplicate_boundary(
                        item, path, file_hash, source_snapshot):
                    return
                self.acknowledge_photo(
                    path, 'duplicate', expected_item=item,
                )
                self.emit('info', f'Skipped confirmed bytes on this target: {path.name}')
                return
            if not item.inventory_ready and not item.photo_operation_gallery_id:
                self._set_diagnostic_phase('inventory')
                item = journal.update(item, state='inventory', phase='inventory')
                self._active_queue_item = item
                ready = self.remote_inventory.refresh(
                    upload_url, self.config.api_key.strip(),
                    [http_transport.inventory_candidate(path, file_hash, size)], force=True,
                )
                if not ready:
                    failure = self.remote_inventory.last_error
                    self._handle_watch_failure(item, failure, 'inventory')
                    return
                verify_linked_source(source_snapshot)
                if self.remote_inventory.has_hash(file_hash):
                    if not self._verify_duplicate_boundary(
                            item, path, file_hash, source_snapshot):
                        return
                    self.acknowledge_photo(
                        path, 'duplicate', expected_item=item,
                    )
                    self.emit('info', f'Skipped already present on gallery: {path.name}')
                    return
                item = journal.update(item, inventory_ready=True, state='preparing',
                                      phase='preparation', reason='')
                self._record_consumer_progress(item, 'inventory_complete')
                self._active_queue_item = item
            self._set_diagnostic_phase('upload')
            self.emit('info', f'Uploading {path.name} '
                      f'[item={item.item_id}; seq={item.sequence}]')
            metadata = self.sim_camera_metadata_fields(path)
            capability = getattr(self.remote_inventory, 'photo_operation_gallery_id', None)
            if (not item.photo_operation_gallery_id
                    and (self.linked_target is None or isinstance(self.linked_target, LinkedUploadTarget))
                    and not approved_upload and not metadata and size > 0
                    and type(capability) is int and capability > 0
                    and (not self.config.create_thumbnails or not self._client_thumbnail_preference)):
                item = journal.update(
                    item, state='preparing', photo_operation_gallery_id=capability,
                    photo_operation_thumbnails=bool(self.config.create_thumbnails),
                )
                self._active_queue_item = item
                item, operation_endpoint, recovered = self._observe_photo_operation(item, upload_url)
                self._active_queue_item = item
                if recovered is not None:
                    self._acknowledge_watched_upload(path, item, recovered)
                    acknowledged = True
                    return
            if item.photo_operation_gallery_id:
                identity = PhotoUploadIdentity(item.item_id, item.photo_operation_gallery_id, file_hash, size)
                if self.linked_target is None:
                    result = http_transport.multipart_upload(
                        operation_endpoint, self.config.api_key.strip(), path, bool(item.photo_operation_thumbnails),
                        before_request=self._once_work.checkpoint if self._once_work is not None else None,
                        expected_sha256=file_hash, expected_size=size, selected_endpoint=operation_endpoint,
                        single_dispatch=True, before_dispatch=self._mark_watch_dispatch, photo_operation=identity,
                    )
                else:
                    if self._once_work is not None:
                        self._once_work.checkpoint()
                    result = self.linked_target.upload(
                        path, bool(item.photo_operation_thumbnails), file_hash, photo_operation=identity,
                        before_dispatch=self._mark_watch_dispatch,
                        transport_observer=self._new_linking_transport_observer(),
                    )
                payload = self._operation_acknowledgement(identity, result)
            else:
                payload = self.upload_watched_file(
                    upload_url, path, metadata, file_hash, size,
                )
            self._acknowledge_watched_upload(path, item, payload)
            acknowledged = True
            self.emit('info', f'Uploaded {path.name}: '
                      f'uploaded={payload.get("uploaded", 0)}, '
                      f'scanned={payload.get("scanned", 0)}, '
                      f'renamed={payload.get("renamed", 0)}')
            if (self.config.delete_uploaded_files
                    and not self._keep_sources_after_stop
                    and journal.data.get('retained_stop') is not True):
                self.delete_uploaded_file(path, payload, source_snapshot)
        except (ModeCoordinatorError, GalleryKeyRedirectError):
            raise
        except Exception as failure:  # noqa: BLE001
            if acknowledged:
                # Optional cleanup/logging cannot undo a confirmed disposition.
                self.emit('warning', gettext_noop('Confirmed upload retained; optional cleanup failed.'))
            elif (self._dispatch_refused_for_intent.is_set()
                  and not self._watch_dispatch_started):
                # Both transports may wrap the local refusal. Preserve any
                # remaining physical owner without spending a retry or attempt.
                finished = getattr(failure, 'operation_finished', None)
                if isinstance(finished, threading.Event):
                    self._pending_transport = finished
            else:
                phase = (
                    'photo_receipt' if isinstance(failure, PhotoOperationReceiptUnknown)
                    else 'upload' if self._watch_dispatch_started else 'preparation'
                )
                self._handle_watch_failure(item, failure, phase)
        finally:
            self._transport_active.clear()
            self._active_queue_item = None
            self.emit_queue_snapshot()

    def _warm_initial_fingerprint(self) -> None:
        """Schedule or merge one optional historical fingerprint while idle.

        The daemon helper owns only stat/hash/stat. The FIFO consumer never
        waits for it and alone may persist a completed exact-signature result.
        Unknown original bytes require review if that same path later changes;
        they never authorize reupload.

        Returns:
            None: Merges a completed verified result or starts one bounded owner.
        """
        self._merge_initial_fingerprint_result()
        thread = self._initial_fingerprint_thread
        if thread is not None:
            if thread.is_alive():
                return
            self._merge_initial_fingerprint_result()
            self._initial_fingerprint_thread = None
        for raw in self._queue.data.get('initial_sources', []):
            value = raw['path']
            if (value in self._initial_hash_attempted
                    or value in self._queue.data['initial_hashes']):
                continue
            self._initial_hash_attempted.add(value)
            path = Path(value)
            expected_signature = raw['signature']
            self._set_diagnostic_phase('initial_fingerprint')
            self._initial_fingerprint_ready.clear()
            self._initial_fingerprint_result = None
            thread = threading.Thread(
                target=self._read_initial_fingerprint,
                args=(path, expected_signature),
                name='WatcherInitialFingerprint', daemon=True,
            )
            self._initial_fingerprint_thread = thread
            try:
                thread.start()
            except RuntimeError:
                self._initial_fingerprint_thread = None
                self._set_diagnostic_phase('scan')
            return

    def _read_initial_fingerprint(self, path: Path, expected_signature: str) -> None:
        """Read one historical source without owning journal publication.

        Args:
            path (Path): Original source path from the committed startup boundary.
            expected_signature (str): Exact original source generation signature.

        Returns:
            None: Publishes only a detached source/hash result for the consumer.
        """
        result: tuple[WatchSource | None, str | None] = (None, None)
        try:
            before = observe_watch_source(path, time.time())
            if before.signature == expected_signature:
                digest = http_transport.sha256_file(path)
                after = observe_watch_source(path, time.time())
                if after.signature == before.signature:
                    result = (before, digest)
        except (OSError, ValueError, RuntimeError):
            pass  # Optional baseline evidence never accepts or drops a photograph.
        finally:
            with self._initial_fingerprint_lock:
                self._initial_fingerprint_result = result
                self._initial_fingerprint_ready.set()

    def _merge_initial_fingerprint_result(self) -> None:
        """Persist a completed helper result under the original queue owner.

        Returns:
            None: Stores only an exact path/signature pair still present in the
                current verified startup exclusion set.
        """
        if not self._initial_fingerprint_ready.is_set():
            return
        with self._initial_fingerprint_lock:
            result = self._initial_fingerprint_result
            self._initial_fingerprint_result = None
            self._initial_fingerprint_ready.clear()
        if result is None:
            return
        source, digest = result
        if source is not None and digest is not None and self._queue is not None:
            self._queue.remember_initial_hash(source, digest)

    def _defer_source_boundary(
        self, item: WatchQueueItem, reason: str, message: str,
    ) -> None:
        """Keep the exact FIFO head locally retryable after transient access loss.

        Args:
            item (WatchQueueItem): Pinned unresolved queue head.
            reason (str): Fixed local explanation persisted without source data.
            message (str): Bounded operator guidance emitted on a state change.
        Returns:
            None: Persists a source-phase retry and its monotonic deadline.
        """
        journal = self._queue
        if journal is None:
            return
        wall_anchor = journal.clock()
        deferred = journal.defer(
            item, reason, 'source', wall_anchor=wall_anchor,
        )
        self._retry_monotonic_deadlines[item.item_id] = (
            time.monotonic() + max(0.0, deferred.next_retry_at - wall_anchor)
        )
        self._dispatch_refused_for_intent.set()
        fault = (item.item_id, reason)
        if self._reported_source_boundary != fault:
            self._reported_source_boundary = fault
            self._publish_observation(('warning', gettext_noop(message)))

    def _verify_duplicate_boundary(
        self,
        item: WatchQueueItem,
        path: Path,
        expected_hash: str,
        source_snapshot: _FileSegment | None = None,
    ) -> bool:
        """Revalidate root, FIFO head and source bytes before duplicate ack.

        Args:
            item (WatchQueueItem): Exact head pinned before inventory/hash work.
            path (Path): Original accepted source path.
            expected_hash (str): Digest that justified the duplicate decision.
            source_snapshot (_FileSegment | None): Optional linked-source witness to
                revalidate after remote inventory work.
        Returns:
            bool: Whether the exact original generation remains safe to ack;
                transient observation failure defers it and changed bytes block it.
        """
        journal = self._queue
        if journal is None:
            return False
        current = journal.head()
        if (current is None or current.item_id != item.item_id
                or current.sequence != item.sequence
                or current.source.signature != item.source.signature):
            return False
        if self._armed_root_identity is not None:
            try:
                root_info = journal.folder.stat()
                identity = (int(root_info.st_dev), int(root_info.st_ino))
            except OSError:
                self._defer_source_boundary(
                    item,
                    'Original capture folder is temporarily unavailable; retrying.',
                    'Check access to the watched folder. WinApp will retry automatically.',
                )
                return False
            if identity != self._armed_root_identity:
                self._defer_source_boundary(
                    item,
                    'Original capture folder identity is not currently verified.',
                    'Reconnect the original watched folder. Pending uploads are kept.',
                )
                return False
        try:
            if source_snapshot is None:
                metadata = path.lstat()
                observed = observe_watch_source(
                    path, time.time(), info=metadata,
                )
                if observed.signature != item.source.signature:
                    raise ValueError('Accepted source generation changed.')
                source_snapshot = capture_linked_source(
                    path, expected_hash, metadata.st_size, metadata=metadata,
                )
            digest = read_verified_linked_source(source_snapshot)
        except OSError:
            self._defer_source_boundary(
                item,
                'Accepted source is temporarily unavailable; retrying.',
                'Check access to the watched folder. WinApp will retry automatically.',
            )
            return False
        except (ValueError, RuntimeError):
            journal.update(
                item, state='blocked', phase='source',
                reason='Accepted source generation could not be verified; review required.',
            )
            return False
        if digest != expected_hash:
            journal.update(
                item, state='blocked', phase='source',
                reason='Accepted source bytes changed before duplicate disposition; review required.',
            )
            return False
        self._reported_source_boundary = None
        return True

    def _observe_photo_operation(
        self, item: WatchQueueItem, upload_url: str,
    ) -> tuple[WatchQueueItem, str, dict[str, JsonValue] | None]:
        """Recover or reserve the same selected operation on its bound server.

        Args:
            item (WatchQueueItem): Head with a persistently selected photo protocol.
            upload_url (str): Exact endpoint root of this queue's legacy API-key binding.
        Returns:
            tuple[WatchQueueItem, str, dict[str, JsonValue] | None]: Read-back
                head, selected HTTP endpoint, and an exact recovered receipt if done.
        Raises:
            RuntimeError: The result is unknown or current ownership cannot be checked.
            ValueError: The server evidence does not match the saved operation.
        """
        identity = PhotoUploadIdentity(item.item_id, item.photo_operation_gallery_id, item.sha256, item.source.size)
        filename = None if item.photo_operation_reserved else Path(item.source.path).name
        if self.linked_target is None:
            request = identity.state_request(filename, bool(item.photo_operation_thumbnails))
            response, endpoint = http_transport.post_json_resolved(
                upload_url, self.config.api_key.strip(), request,
                before_request=self._once_work.checkpoint if self._once_work is not None else None,
            )
        else:
            if self._once_work is not None:
                self._once_work.checkpoint()
            response = self.linked_target.photo_operation_state(
                identity, filename=filename, create_thumbnails=bool(item.photo_operation_thumbnails),
            )
            endpoint = upload_url
        state, _image_id = identity.observe(response)
        if state == 'unknown':
            raise PhotoOperationReceiptUnknown('The saved photo operation is awaiting server evidence.')
        if not item.photo_operation_reserved:
            item = self._queue.update(item, photo_operation_reserved=True)
        result = self._operation_acknowledgement(identity, response) if state == 'confirmed' else None
        return item, endpoint, result

    @staticmethod
    def _operation_acknowledgement(
        identity: PhotoUploadIdentity, response: dict[str, JsonValue],
    ) -> dict[str, JsonValue]:
        """Project one exact terminal server receipt into the existing acknowledgement.

        Args:
            identity (PhotoUploadIdentity): Accepted operation and original.
            response (dict[str, JsonValue]): Scoped server response.
        Returns:
            dict[str, JsonValue]: Existing result counts and exact receipt evidence.
        Raises:
            ValueError: The response could not confirm the same original.
        """
        state, image_id = identity.observe(response)
        if state != 'confirmed' or image_id is None:
            raise ValueError('Photo upload is awaiting its durable receipt.')
        return {**response, 'uploaded': 1, 'scanned': 1, 'image_ids': [image_id]}

    def _acknowledge_watched_upload(
        self, path: Path, item: WatchQueueItem, payload: dict[str, JsonValue],
    ) -> None:
        """Publish the positive acknowledgement before another FIFO head can run.

        Args:
            path (Path): Exact original associated with the head.
            item (WatchQueueItem): Pinned prior head and immutable original.
            payload (dict[str, JsonValue]): Verified live or reconciled upload result.
        Returns:
            None: Retains existing accepted-job and queue publication order.
        """
        self._transport_active.clear()
        self._last_upload_payload = payload
        if self._once_work is not None:
            self._once_work.checkpoint()
        self._set_diagnostic_phase('acknowledgement')
        if self.linked_target is not None and not (
                item.photo_operation_gallery_id and self._has_exact_saved_watch_receipt(item)):
            self.state.mark_uploaded(path, item.sha256, item.source.size, {
                **payload, 'queue_item_id': item.item_id,
            })
        if self._ack_observer is not None:
            self._ack_observer(payload)
        self.acknowledge_photo(path, expected_item=item)
        self.remote_skipped_paths.add((path, item.sha256))

    def _mark_watch_dispatch(self) -> None:
        """Write ahead immediately before the prepared head's HTTP dispatch.

        Returns:
            None: Records possible mutation before HTTP bytes, after local preparation.

        Raises:
            ValueError: The current head or immutable source generation changed.
            OSError: Required durable write-ahead evidence cannot be saved.
            UploadPreparationError: Stop or an exact operator command withdrew
                dispatch authority before the write-ahead marker.
        """
        item = self._active_queue_item
        if item is None or not item.sha256:
            raise ValueError('Upload has no owned FIFO head.')
        if item.photo_operation_gallery_id and not item.photo_operation_reserved:
            raise ValueError('Photo operation reservation was not verified before dispatch.')
        if self._force_stop_requested.is_set():
            raise UploadPreparationError(
                'Stop was requested before this upload began.'
            )
        if self._dispatch_permitted is not None and not self._dispatch_permitted():
            self._dispatch_refused_for_intent.set()
            raise UploadPreparationError('Import dispatch was paused or cancelled.')
        if (self._pending_transport is not None
                and self._pending_transport.is_set()):
            self._pending_transport = None
        if self._armed_root_identity is not None:
            try:
                root_info = self._queue.folder.stat()
                current_root_identity = (
                    int(root_info.st_dev), int(root_info.st_ino),
                )
            except OSError:
                self._defer_source_boundary(
                    item,
                    'Original capture folder is temporarily unavailable; retrying.',
                    'Check access to the watched folder. WinApp will retry automatically.',
                )
                raise UploadPreparationError(
                    'Capture folder identity could not be verified before dispatch.'
                )
            if current_root_identity != self._armed_root_identity:
                self._defer_source_boundary(
                    item,
                    'Original capture folder identity is not currently verified.',
                    'Reconnect the original watched folder. Pending uploads are kept.',
                )
                raise UploadPreparationError(
                    'Capture folder identity changed before dispatch.'
                )
        try:
            source_now = observe_watch_source(
                Path(item.source.path), time.time(),
            )
        except OSError:
            self._defer_source_boundary(
                item,
                'Accepted source is temporarily unavailable; retrying.',
                'Check access to the watched folder. WinApp will retry automatically.',
            )
            raise UploadPreparationError(
                'Accepted source could not be observed before dispatch.'
            )
        except (ValueError, RuntimeError):
            self._queue.update(
                item, state='blocked', phase='source',
                reason='Accepted source generation could not be verified before dispatch.',
            )
            self._dispatch_refused_for_intent.set()
            raise UploadPreparationError(
                'Accepted source generation could not be verified before dispatch.'
            )
        if source_now.signature != item.source.signature:
            self._queue.update(
                item, state='blocked', phase='source',
                reason='Accepted source generation changed before dispatch; review required.',
            )
            self._dispatch_refused_for_intent.set()
            raise UploadPreparationError(
                'Accepted source generation changed before dispatch.'
            )
        approval = None
        mode_reader = getattr(self, '_watch_mode_reader', None)
        binding_reader = getattr(self, '_watch_binding_reader', None)
        current_mode = (mode_reader() if callable(mode_reader)
                        else 'linked' if self.linked_target is not None else 'legacy')
        current_binding = binding_reader() if callable(binding_reader) else self._queue.binding
        pending_approval = self._queue.approved_upload_matches(item)
        if pending_approval:
            if (current_binding != self._queue.binding
                    or not self._queue.approved_upload_matches(item, current_mode)):
                raise ValueError('Approved photo target changed before dispatch.')
            approval = self._queue.begin_approved_upload_dispatch(item, current_mode)
        else:
            self._queue.update(item, state='dispatching', phase='upload', reason='')
        self._record_consumer_progress(item, 'dispatch_recorded')
        self._watch_dispatch_started = True
        if self.linked_target is not None:
            if approval is None:
                if item.photo_operation_gallery_id:
                    self.state.mark_uncertain(Path(item.source.path), item.sha256, photo_operation_id=item.item_id)
                else:
                    self.state.mark_uncertain(Path(item.source.path), item.sha256)
            else:
                token = approval.get('token')
                if not isinstance(token, str):
                    raise ValueError('Consumed photo approval token is malformed.')
                self.state.mark_uncertain(
                    Path(item.source.path), item.sha256,
                    user_confirmed_repeat=True, approval_token=token,
                )
        if self._dispatch_observer is not None:
            self._dispatch_observer()
        self._transport_active.set()

    def _handle_watch_failure(
        self, item: WatchQueueItem, failure: Exception | None, phase: str,
    ) -> None:
        """Classify head failure without stopping capture or guessing upload outcome.

        Args:
            item (WatchQueueItem): Exact head which owns the failing workflow.
            failure (Exception | None): Structured transport/local failure, if available.
            phase (str): Inventory, preparation or upload stage reached by this item.

        Returns:
            None: Persists retry, authentication or uncertainty, keeping later
                items blocked and reporting each unchanged retry fault once.
        """
        journal = self._queue
        current = journal.head()
        if current is None or current.item_id != item.item_id:
            return
        status = getattr(failure, 'status', None)
        retry_after = getattr(failure, 'retry_after_seconds', None)
        finished = getattr(failure, 'operation_finished', None)
        status = status if type(status) is int and 100 <= status <= 599 else None
        retry_after = retry_after if type(retry_after) is int and retry_after > 0 else None
        diagnosis = (' ' + failure.safe_summary
                     if isinstance(failure, LinkingResponseError) else '')
        finished = finished if isinstance(finished, threading.Event) else None
        sent = getattr(failure, 'request_started', True) is not False
        rejected = getattr(failure, 'definitely_rejected', False) is True
        if isinstance(finished, threading.Event):
            self._pending_transport = finished
        safe = (current.photo_operation_gallery_id > 0 or phase != 'upload'
                or not self._watch_dispatch_started or rejected or not sent)
        if not safe:
            journal.update(current, state='uncertain', phase=phase, http_status=status,
                           reason='Upload result is unknown; review required. Later items blocked.'
                           + diagnosis)
        else:
            if finished is not None and not finished.is_set():
                journal.update(current, state='retry_wait', phase=phase,
                               reason='Waiting for the original transport owner to finish.')
                self.emit_queue_snapshot()
                # Only the consumer waits; discovery keeps journaling new photos.
                while not finished.wait(WATCHER_OWNER_WAIT_POLL_SECONDS):
                    self._set_lifecycle_wait('physical_transport_completion')
                self._set_lifecycle_wait('')
            if (self.linked_target is not None and self._watch_dispatch_started
                    and not current.photo_operation_gallery_id):
                self.state.release_rejected_attempt(Path(item.source.path), item.sha256)
            if (isinstance(failure, LinkingRefreshRejected)
                    or self.linked_target is not None
                    and not self.linked_target.session.can_upload()
                    or status in (401, 403)
                    and (self.linked_target is None
                         or not self.linked_target.session.can_upload())):
                journal.update(current, state='auth_required', phase=phase,
                               http_status=status, reason='Upload authorization requires attention.'
                               + diagnosis)
            elif status is not None and 400 <= status < 500 and status not in (401, 429):
                journal.update(current, state='blocked', phase=phase, http_status=status,
                               reason='Server refused this photograph; review required.' + diagnosis)
            else:
                wall_anchor = journal.clock()
                deferred = journal.defer(
                    current,
                    ('The saved photo operation is awaiting server evidence.' if phase == 'photo_receipt'
                     else 'Rate limit; waiting to retry the same photograph.' if status == 429
                     else 'Temporary failure; retrying the same photograph automatically.')
                    + diagnosis,
                    phase, status, retry_after, wall_anchor=wall_anchor,
                )
                # Anchor the live retry to the exact jittered journal interval,
                # including its Retry-After floor, before wall time can jump.
                delay = max(0.0, deferred.next_retry_at - wall_anchor)
                self._retry_monotonic_deadlines[item.item_id] = (
                    time.monotonic() + delay
                )
        state = journal.head()
        if state is None:
            return
        if state.state == 'retry_wait':
            # The journal and Health keep every attempt and its live deadline.
            # Activity needs a new warning only when the exact condition changes.
            fault = (state.item_id, state.source.signature, phase, status, state.reason)
            if self._reported_retry == fault:
                return
            self._reported_retry = fault
        else:
            self._reported_retry = None
        self.emit('warning', f'Upload queue: item={state.item_id}; seq={state.sequence}; '
                  f'phase={phase}; http={status}; state={state.state}; '
                  f'retry_at={state.next_retry_at:.3f}; {state.reason}')

    def upload_watched_file(
        self, upload_url: str, path: Path, metadata_fields: Dict[str, str],
        file_hash: str = '',
        expected_size: Optional[int] = None,
    ) -> Dict[str, Any]:
        """
        Upload one stable watched file with local thumbnails when available.

        Synchronous server-side generation of all responsive variants can keep one
        PHP worker busy long enough for a shared-hosting proxy to return 502 even
        though the original was stored successfully. Raster files that Pillow can
        decode therefore use the same client-thumbnail protocol as manual import.
        HEIC/HEIF/DNG and local decode failures fall back to the authoritative PHP
        thumbnail pipeline.

        Args:
            upload_url (str): Normalized gallery automation endpoint.
            path (Path): Stable watched source file.
            metadata_fields (Dict[str, str]): Optional multipart metadata
                fields.
            file_hash (str): Captured source SHA-256, or empty for an older
                direct caller without a candidate.
            expected_size (Optional[int]): Captured byte length, or None for
                an older direct caller without a candidate.

        Returns:
            Dict[str, Any]: Upload response with ok, uploaded/scanned counts
                and optional filename, rename and metadata result fields.

        Raises:
            ModeCoordinatorError: Once-mode evidence changed before a request.
            GalleryKeyRedirectError: A credential-bearing redirect is unsafe.
        """
        create_server_thumbnails = bool(self.config.create_thumbnails)
        local_suffixes = {".jpg", ".jpeg", ".png", ".gif", ".webp"}
        request_options = (
            {'before_request': self._once_work.checkpoint}
            if self._once_work is not None else {}
        )
        if self.linked_target is not None:
            if self._once_work is not None:
                self._once_work.checkpoint()
            if (not create_server_thumbnails or not self._client_thumbnail_preference
                    or not runtime.local_thumbnail_supported()
                    or path.suffix.lower() not in local_suffixes):
                if isinstance(self.linked_target, LinkedUploadTarget):
                    return self.linked_target.upload(
                        path, create_server_thumbnails, file_hash,
                        metadata=metadata_fields,
                        before_dispatch=self._mark_watch_dispatch,
                        transport_observer=(
                            self._new_linking_transport_observer()
                        ),
                    )
                return self.linked_target.upload(
                    path, create_server_thumbnails, file_hash,
                    metadata=metadata_fields,
                    before_dispatch=self._mark_watch_dispatch,
                )
            client_upload_id = uuid.uuid4().hex
            with tempfile.TemporaryDirectory(
                    prefix="php-gallery-watch-thumbs-", ignore_cleanup_errors=True) as directory:
                linked_thumbnails = thumbnails.generate_linked_thumbnails(
                    path, Path(directory), client_upload_id, file_hash,
                )
                if http_transport.sha256_file(path) != file_hash:
                    raise ValueError('Source changed during linked thumbnail generation.')
                converted = tuple(
                    LinkedThumbnail(item.path, item.size, item.format)
                    for item in linked_thumbnails
                )
                if self._once_work is not None:
                    self._once_work.checkpoint()
                if isinstance(self.linked_target, LinkedUploadTarget):
                    return self.linked_target.upload(
                        path, False, file_hash, converted, client_upload_id,
                        metadata_fields,
                        before_dispatch=self._mark_watch_dispatch,
                        transport_observer=(
                            self._new_linking_transport_observer()
                        ),
                    )
                return self.linked_target.upload(
                    path, False, file_hash, converted, client_upload_id, metadata_fields,
                    before_dispatch=self._mark_watch_dispatch,
                )
        if (not create_server_thumbnails or not self._client_thumbnail_preference
                or not runtime.local_thumbnail_supported() or path.suffix.lower() not in local_suffixes):
            return http_transport.multipart_upload(
                upload_url,
                self.config.api_key.strip(),
                path,
                create_server_thumbnails,
                metadata_fields=metadata_fields,
                **({"expected_sha256": file_hash, "expected_size": expected_size,
                    "single_dispatch": True,
                    "selected_endpoint": self.remote_inventory.resolved_endpoint}
                       if file_hash else {}),
                before_dispatch=self._mark_watch_dispatch,
                **request_options,
            )

        client_upload_id = uuid.uuid4().hex
        with tempfile.TemporaryDirectory(
                prefix="php-gallery-watch-thumbs-", ignore_cleanup_errors=True) as temp_dir_name:
            temp_root = Path(temp_dir_name)
            upload_attempted = False
            try:
                local_thumbnails = thumbnails.generate_local_thumbnails(
                    path, temp_root, client_upload_id,
                )
                self.emit("info", f"Generated {len(local_thumbnails)} local thumbnail file(s) for {path.name}; server-side batch generation skipped.")
                upload_attempted = True
                return http_transport.multipart_upload(
                    upload_url,
                    self.config.api_key.strip(),
                    path,
                    False,
                    thumbnails=local_thumbnails,
                    client_upload_id=client_upload_id,
                    metadata_fields=metadata_fields,
                    **({"expected_sha256": file_hash, "expected_size": expected_size,
                    "single_dispatch": True,
                    "selected_endpoint": self.remote_inventory.resolved_endpoint}
                       if file_hash else {}),
                    before_dispatch=self._mark_watch_dispatch,
                **request_options,
                )
            except (ModeCoordinatorError, GalleryKeyRedirectError):
                raise
            except Exception as exc:  # noqa: BLE001
                if upload_attempted:
                    raise
                self.emit("warning", f"Local thumbnails failed for {path.name}; falling back to server generation: {exc}")
                return http_transport.multipart_upload(
                    upload_url,
                    self.config.api_key.strip(),
                    path,
                    True,
                    metadata_fields=metadata_fields,
                    **({"expected_sha256": file_hash, "expected_size": expected_size,
                    "single_dispatch": True,
                    "selected_endpoint": self.remote_inventory.resolved_endpoint}
                       if file_hash else {}),
                    before_dispatch=self._mark_watch_dispatch,
                **request_options,
                )

    def sim_camera_metadata_fields(self, path: Path) -> Dict[str, str]:
        """
        Return Flight Simulator camera metadata fields for one watched upload.

        The historical method/field names also cover aircraft-position results.
        Acquire coordinates only while MSFS 2020/2024 is running, publish the
        completed diagnostic snapshot, and log the actual provider source. Any host/API
        exception returns no extra form fields so optional GPS cannot block
        thumbnails, uploading, retry state or confirmed-source deletion.

        Args:
            path (Path): Local image path about to be uploaded.

        Returns:
            Dict[str, str]: Multipart form fields, or an empty dictionary when
                unavailable.
        """
        if not self.config.attach_sim_camera_metadata:
            return {}

        try:
            location, message, diagnostics = (
                self.simconnect_client.current_location_snapshot(msfs_running)
            )
            if diagnostics is not None:
                self.simconnect_diagnostics = diagnostics
            else:
                self.simconnect_diagnostics = {
                    "last_result": "unavailable",
                    "reason": message,
                    "connection": "unknown",
                }
            if location is None:
                if message != SIMCONNECT_NOT_RUNNING_MESSAGE:
                    self.emit("warning", f"[simconnect] Simulator location unavailable for {path.name}: {message} Upload will continue without simulator location.")
                return {}

            fields = location.upload_fields()
            self.emit(
                "info",
                (
                    f"[simconnect] Attached Flight Simulator location for {path.name}: "
                    f"source={location.source}, lat={location.latitude:.7f}, lng={location.longitude:.7f}, "
                    f"alt={location.altitude:.2f} ft."
                ),
            )
            return fields
        except Exception as exc:  # noqa: BLE001
            # Optional host integration must never turn a valid photo into an upload failure.
            self.simconnect_diagnostics = {"last_result": "failed", "reason": str(exc), "connection": "unknown"}
            self.emit("warning", f"[simconnect] Simulator location acquisition failed for {path.name}: {exc}. Upload will continue without simulator location.")
            return {}

    def delete_uploaded_file(
        self, path: Path, payload: Dict[str, Any],
        snapshot: _FileSegment | None = None,
    ) -> None:
        """Delete only a Windows source matching exact upload evidence.

        Args:
            path (Path): Local image path that was submitted.
            payload (Dict[str, Any]): Gallery response with ok/uploaded and
                optional metadata, validated by the upload owner.
            snapshot (_FileSegment | None): Captured source identity and digest;
                None for direct callers without a verified candidate.

        Returns:
            None: Deletes the exact positively uploaded source, or retains it
                with a warning when safe same-handle deletion is unavailable.
        """
        if (payload.get('ok') is not True or type(payload.get('uploaded')) is not int
                or payload.get('uploaded') != 1 or snapshot is None
                or snapshot.path != path):
            self.emit(
                'warning',
                f'Kept {path.name}: upload confirmation or source identity was unavailable.',
            )
            return
        try:
            delete_verified_linked_source(snapshot)
        except Exception:  # noqa: BLE001
            self.emit(
                'warning',
                f'Kept {path.name}: the confirmed source could not be safely deleted.',
            )
            return
        self.emit('info', f'Deleted confirmed upload source: {path.name}')


def watch_recovery_owner_held(worker: WatcherThread) -> bool:
    """Check whether a worker retains every lease required for recovery review.

    Args:
        worker (WatcherThread): Current worker associated with a recovery owner.

    Returns:
        bool: True while its pipeline and any linked target lock remain held.
    """
    pipeline = getattr(worker, '_pipeline_lease', None)
    linked = getattr(worker, '_linked_lease', None)
    return bool(
        not getattr(worker, '_lease_release_started', False)
        and pipeline is not None and pipeline._native is not None
        and (linked is None or linked._native is not None)
    )

def create_resumed_watch_worker(
    directory: Path, config: watcher_state.WatcherConfig, events: CaptureEvents,
    admission: tuple[GuiModeOwner, ModeConfigPort], target: LinkedUploadTarget | None,
    *, review_only: bool = False, continue_retained: bool = False,
) -> WatcherThread | None:
    """Restore a photo journal through the existing capture worker.

    Args:
        directory (Path): Exact matching session already selected by the
            desktop under its flight workspace owner.
        config (WatcherConfig): Frozen Watcher settings and current endpoint.
        events (CaptureEvents): Desktop lifecycle and status mailbox.
        admission (tuple[GuiModeOwner, ModeConfigPort]): Current GUI mode and
            its exact immutable configuration port.
        target (LinkedUploadTarget | None): Exact saved linked target or
            None when the verified connection uses an API key.
        review_only (bool): Withhold new dispatch pending explicit review.
        continue_retained (bool): Explicitly release a verified retained stop.
    Returns:
        WatcherThread | None: Started existing owner or no unfinished photo work.
    Raises:
        WatchRecoveryError: The retained folder, journal or target is unsafe.
    """
    try:
        row = WatchQueueStore.read_journal(directory / 'watch-drain.json')
    except FileNotFoundError:
        return None
    except (OSError, ValueError) as exc:
        raise WatchRecoveryError(
            'journal_read_failed', 'The saved photo journal could not be read.',
        ) from exc
    pending, frozen = row.get('pending'), row.get('frozen')
    if not isinstance(pending, list) or not isinstance(frozen, bool):
        raise WatchRecoveryError('journal_malformed', 'Pending photograph queue is malformed.')
    if row.get('force_finished') is True:
        if continue_retained:
            raise WatchRecoveryError(
                'local_close_incomplete', 'Finish closing the retained capture locally.',
            )
        return None
    if not pending and frozen and (row.get('schema_version') == 1 or row.get('completed') is True):
        return None
    if row.get('initial_captured', True) is not True:
        raise WatchRecoveryError('initial_scan_incomplete', 'The original startup scan was interrupted.')
    folder, recursive = row.get('folder'), row.get('recursive')
    if not isinstance(folder, str) or not Path(folder).is_absolute() or not isinstance(recursive, bool):
        raise WatchRecoveryError(
            'folder_boundary_invalid', 'The original Watcher folder could not be verified.',
        )
    if (target is not None and row.get('schema_version') == 2
            and row.get('scope', '') != target.session.approved_scope()):
        raise WatchRecoveryError(
            'approval_scope_changed', 'Reconnect with the original Watcher upload permissions.',
        )
    worker = WatcherThread(
        config, events, target, gui_admission=admission,
        watch_folder_override=Path(folder), watch_recursive_override=recursive,
    )
    try:
        worker.configure_drain(directory, (), resume=True)
        worker._recovery_review_only = review_only
        worker._continue_retained = continue_retained
        worker.request_drain()
        worker.start()
    except Exception:
        if worker._linked_lease is not None:
            worker._linked_lease.release()
        raise
    return worker
