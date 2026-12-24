# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/desktop.py
# Module Type: Windows Desktop Controller
# Purpose: Coordinate native flight capture and desktop configuration lifecycle.
# Responsibilities:
#   - Own Qt capture, drain, recovery and finalization behavior.
#   - Persist desktop configuration through shared Watcher state and mode owners.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own desktop capture coordination and its saved preferences."""

from dataclasses import replace
from pathlib import Path
from typing import Callable, Literal
from uploader import update_helper
from uploader.config import (
    BYTES_PER_GIB,
    MAX_THUMBNAIL_WORKERS,
    MAX_UPLOAD_WORKERS,
)
from uploader.desktop_connection import (
    ConnectionActions,
    ConnectionTestResult,
    LinkedRecoveryActions,
    RuntimeSettings,
    RuntimeValues,
    open_saved_upload_session,
)
from uploader.diagnostics import redact_text
from uploader.flight_dispatch_owner import (
    live_dispatch_identity, remember_live_dispatch_identity,
    capture_saved_dispatch_target,
    persist_saved_dispatch,
)
from uploader.flight_jobs import (
    FlightPreferences,
    ImportBindings,
    SessionPlan,
    WatcherContinuation,
    WorkspaceLease,
    connection_binding,
    pending_sessions,
    read_document,
    report_revisions,
)
from uploader.flight_navdata import remember_plan
from uploader.flight_recorder import FlightRecorder
from uploader.flight_telemetry import FlightTelemetry
from uploader.flight_report_translations import (
    legacy_revoke_blocker_key,
    recovery_text,
    tr,
)
from uploader.flight_simbrief import (
    DispatchPlan,
    fetch_dispatch,
    import_dispatch,
    load_dispatch,
)
from uploader.flight_workflow import (
    FINALIZATION_DRAIN_SECONDS,
    FinalizationWorker,
    WatchedReportTarget,
    create_local_report_worker,
)
from uploader.http_transport import (
    normalize_upload_url,
    post_json_resolved,
    revoke_upload_key,
)
from uploader.overlay.input import OverlayInput
from uploader.linked_upload import (
    LinkingError,
    LinkedUploadTarget,
    UploadPipelineLease,
    linked_target_binding,
    verify_linked_upload_target,
)
from uploader.linking.core import (
    LinkingError, LinkingReconnectRequired, LinkingResponseError, LinkingGrantRejected,
    LinkingRefreshRejected,
)
from uploader.localization import (
    current_language,
    gettext,
    gettext_noop,
)
from uploader.mode_admission import LEGACY_UPLOAD_STATES
from uploader.mode_coordinator import (
    CoordinatedWork,
    GuiModeOwner,
    ModeConfigPort,
    ModeCoordinatorError,
    ModeView,
)
from uploader.models import JsonValue
from uploader.simconnect_time import UtcSyncManager
from uploader.state_store import (
    JobStateStore,
    accepted_work_owner,
    atomic_write_json,
)
from uploader.upload_mode import ModeRecord
from uploader.watcher.capture_session import (
    CaptureEventMailbox,
    CaptureDecision,
    CaptureReview,
    CaptureStatus,
    ContextualWatcherTarget,
    RetainedQueueSummary,
    WatchFolderInspection,
    WatchFolderRequired,
    WatcherSwitchNeedsReview,
    StartupFinishAttempt,
    StartupFinishCandidate,
    StartupFinishIntent,
    inspect_startup_finish,
    inspect_retained_queue,
    inspect_watch_folder,
    offer_capture_observation,
    persist_retained_capture_closure,
    prepare_capture_recording,
    start_capture_recorder,
    suppress_empty_capture_reports,
    verify_unfrozen_capture,
    watcher_interrupt_available,
)
from uploader.watcher.profile import (
    ActiveCaptureJournalWitness,
    WATCHER_ONCE_LOCK,
    WATCHER_PREFERENCE_TYPES,
    WatcherProfile,
    _local_entry,
    active_capture_journal_witness,
    capacity_handoff_overlaps,
    discard_capture_queues,
    discard_capture_admission_markers,
    discard_watcher_continuations,
    discard_once_queues,
)
from uploader.watcher.queue import WatchQueueStore
from uploader.watcher.recovery import (
    WatchRecoveryRemote,
    read_recovery_preview,
)
from uploader.watcher.health import WatchHealthSnapshot, project_watch_health
from uploader.watcher.state import (
    AI_DETECTION_RANGE,
    AI_WORKER_MAX_LEASE_SECONDS,
    AI_WORKER_MIN_LEASE_SECONDS,
    AI_WORKER_MIN_POLL_SECONDS,
    CONFIG_DIR,
    ConfigStore,
    MIN_INTERVAL_SECONDS,
    MIN_INVENTORY_REFRESH_SECONDS,
    MIN_STABLE_SECONDS,
    STAGING_RETENTION_RANGE,
    STATE_PATH,
    SUPPORTED_SUFFIXES,
    WatcherConfig,
    ZIP_ENTRY_RANGE,
    ZIP_EXPANSION_RANGE,
    ZIP_FILE_RANGE,
    ZIP_TOTAL_RANGE,
    _ConfigModePort,
    capture_worker_config,
    probe_linked_upload_outcome,
    publish_linked_upload_observation,
    review_linked_upload_marker,
)
from uploader.watcher.workers.watcher import (
    WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS,
    WatcherLifecycleSnapshot, WatcherThread,
)
from uploader.windows_game_processes import msfs_running
from uploader.windows_startup import synchronize_startup
import logging
import math
import sqlite3
import threading
import time
import uuid
from . import runtime, state as watcher_state
from .workers import watcher as watcher_worker
from .update_policy import UPDATE_CHECKPOINT_TIMEOUT_SECONDS
from .workers.watcher import WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS
from .event_policy import WATCHER_EVENT_BATCH_LIMIT
from .configuration import DesktopConfiguration
from .utc_preference import UtcPreference

# Purpose: Bound unconsumed Watcher events while the desktop is repainting.
# Type: int. Units: events. Scope: one Qt capture owner.
# Consumers: DesktopCapture.events. Rationale: Four ordinary event batches
# absorb short GUI delays; observations use latest-value storage, leaving
# critical callbacks in their reserved FIFO slots.
CAPTURE_EVENT_CAPACITY = WATCHER_EVENT_BATCH_LIMIT * 4
# Purpose: Keep a bounded set of lossless desktop lifecycle callbacks available.
# Type: int. Units: events. Scope: current Qt Watcher capture mailbox.
# Consumers: create_capture_event_mailbox. Rationale: One live Watcher can have
#   at most a few ready, terminal and revocation callbacks awaiting GUI polling.
CAPTURE_EVENT_CONTROL_RESERVE = 16


def _witness_matches_folder(
    witness: ActiveCaptureJournalWitness, folder: Path,
) -> bool:
    """Treat an unreadable source witness as potentially overlapping.

    Args:
        witness (ActiveCaptureJournalWitness): Durable source-root identity.
        folder (Path): Currently configured physical source root.
    Returns:
        bool: True when the witness resolves to this folder or its identity
            cannot be established safely.
    """
    try:
        return Path(witness.folder).resolve(strict=True) == folder
    except (OSError, RuntimeError):
        return True


def _later_cross_binding_capture_overlaps(
    root: Path, candidate: SessionPlan, queue: WatchQueueStore, folder: Path,
) -> bool:
    """Detect later capture history that makes an open legacy queue ambiguous.

    Args:
        root (Path): Owned workspace containing retained session history.
        candidate (SessionPlan): Earlier queue considered for automatic resume.
        queue (WatchQueueStore): Already verified original journal and source policy.
        folder (Path): Resolved source configured for the proposed resume.
    Returns:
        bool: True when a later session from another binding captured from an
            overlapping source and therefore may contain post-switch files.
    Raises:
        OSError: Retained session history cannot be read safely.
        ValueError: A later session has malformed evidence that could overlap.
    """
    try:
        candidate_started = float(queue.data['capture_started_at'])
        if not math.isfinite(candidate_started) or candidate_started <= 0:
            raise ValueError('Invalid original startup boundary.')
    except (KeyError, TypeError, ValueError, OverflowError) as error:
        raise ValueError(recovery_text(
            current_language(), 'watcher_start_resume_invalid',
        )) from error
    original_signatures = {
        source['signature'] for source in queue.data.get('initial_sources', [])
    }
    original_signatures.update(item.source.signature for item in queue.items())
    for directory in sorted(root.iterdir()):
        if directory == candidate.directory or directory.is_symlink() or not directory.is_dir():
            continue
        completion = directory / 'completion.json'
        journal = directory / 'watch-drain.json'
        if not completion.exists() or not journal.exists():
            continue
        plan = SessionPlan.load(directory, check_queue=False)
        if plan.binding == candidate.binding:
            continue
        try:
            row = WatchQueueStore.read_journal(journal)
            other_started = float(row['capture_started_at'])
            if not math.isfinite(other_started) or other_started <= 0:
                raise ValueError('Invalid earlier startup boundary.')
            stored = row['folder']
            other_recursive = row['recursive']
            if not isinstance(stored, str) or type(other_recursive) is not bool:
                raise ValueError('Invalid stored source scope.')
            # Completed captures can point at an archived folder. Its recorded
            # path still establishes overlap without reopening the old source.
            other_folder = Path(stored).resolve()
        except (KeyError, OSError, TypeError, ValueError, RuntimeError, OverflowError) as error:
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_target_conflict',
            )) from error
        candidate_contains_other = queue.recursive and other_folder.is_relative_to(folder)
        other_contains_candidate = other_recursive and folder.is_relative_to(other_folder)
        if (other_folder == folder or candidate_contains_other
                or other_contains_candidate):
            # A legacy clock can move backwards. For older wall timestamps,
            # rely on the candidate's actual exclusions or FIFO as well.
            previous_items = row.get('items')
            if (other_started < candidate_started and row.get('completed') is True
                    and isinstance(previous_items, list) and all(
                        isinstance(item, dict) and isinstance(item.get('source'), dict)
                        and item['source'].get('signature') in original_signatures
                        for item in previous_items
                    )):
                continue
            return True
    return False


def _retained_stop_matches_worker(
    worker: WatcherThread, row: dict[str, JsonValue], cutoff: float,
) -> bool:
    """Verify a retained cutoff still belongs to the exact prior queue owner.

    Args:
        worker (WatcherThread): Exact worker being retired for a new Start.
        row (dict[str, JsonValue]): Readback-confirmed durable journal document.
        cutoff (float): Exact cutoff admitted for this retained Stop.
    Returns:
        bool: True when queue identity and retained cutoff match the worker.
    """
    journal = worker._queue
    stored_folder = row.get('folder')
    return (
        journal is not None
        and worker.drain_manifest == journal.path
        and cutoff > 0 and math.isfinite(cutoff)
        and row.get('session_id') == journal.path.parent.name
        and row.get('binding') == journal.binding
        and row.get('scope') == journal.scope
        and isinstance(stored_folder, str) and Path(stored_folder) == journal.folder
        and row.get('recursive') is journal.recursive
        and row.get('retained_stop') is True
        and row.get('cutoff') == cutoff
    )


def inspect_direct_start_resume(
    root: Path, binding: str, scope: str, folder: Path, recursive: bool,
) -> tuple[SessionPlan, WatchQueueStore] | None:
    """Find one open retained queue matching the direct Watcher start scope.

    Args:
        root (Path): Owned flight workspace containing durable session plans.
        binding (str): Verified legacy or linked upload destination fingerprint.
        scope (str): Exact approved linked scope, or empty for a legacy key.
        folder (Path): Currently configured Watcher source directory.
        recursive (bool): Currently configured source recursion policy.
    Returns:
        tuple[SessionPlan, WatchQueueStore] | None: One plan and its fully
            validated read-only journal, or None when no retained queue matches.
    Raises:
        OSError: A matching queue, source identity or protection witness is unsafe.
        ValueError: Matching history is ambiguous, terminal or cannot be resumed
            without changing its destination or original admission boundary.
    """
    current_folder = folder.resolve(strict=True)
    matching: list[tuple[SessionPlan, WatchQueueStore]] = []
    for plan in pending_sessions(root, binding):
        journal_path = plan.directory / 'watch-drain.json'
        try:
            row = WatchQueueStore.read_journal(journal_path)
        except FileNotFoundError:
            witness = active_capture_journal_witness(plan.directory, binding)
            if witness is not None:
                if _witness_matches_folder(witness, current_folder):
                    raise ValueError(
                        recovery_text(current_language(), 'watcher_start_resume_missing')
                    )
            continue
        except (OSError, ValueError, RuntimeError) as error:
            try:
                witness = active_capture_journal_witness(plan.directory, binding)
            except (OSError, RuntimeError):
                witness = None
            if witness is not None:
                if _witness_matches_folder(witness, current_folder):
                    raise ValueError(recovery_text(
                        current_language(), 'watcher_start_target_conflict',
                    )) from error
                continue
            raise ValueError(
                recovery_text(current_language(), 'watcher_start_resume_invalid')
            ) from error

        stored_folder = row.get('folder')
        stored_recursive = row.get('recursive')
        if not isinstance(stored_folder, str) or type(stored_recursive) is not bool:
            witness = active_capture_journal_witness(plan.directory, binding)
            if witness is not None and not _witness_matches_folder(witness, current_folder):
                continue
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_resume_invalid',
            ))
        try:
            same_source = Path(stored_folder).resolve(strict=True) == current_folder
        except (OSError, RuntimeError):
            witness = active_capture_journal_witness(plan.directory, binding)
            if witness is not None and not _witness_matches_folder(witness, current_folder):
                continue
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_scope_unverified',
            )) from None
        if not same_source:
            continue
        if stored_recursive is not recursive:
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_resume_policy',
            ))
        queue = WatchQueueStore(
            journal_path, binding, Path(stored_folder), stored_recursive, scope=scope,
        )
        try:
            queue.restore(read_only=True)
        except (OSError, ValueError, RuntimeError) as error:
            raise ValueError(
                recovery_text(current_language(), 'watcher_start_target_conflict')
            ) from error
        witness = active_capture_journal_witness(plan.directory, binding)
        try:
            folder_info = Path(stored_folder).stat()
            witness_folder = (
                Path(witness.folder).resolve(strict=True)
                if witness is not None else None
            )
        except (OSError, RuntimeError) as error:
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_scope_unverified',
            )) from error
        if (witness is None or witness.session_id != plan.session_id
                or witness.binding != binding or witness.scope != scope
                or witness.recursive is not stored_recursive
                or witness_folder != current_folder
                or (witness.folder_device, witness.folder_inode)
                != (int(folder_info.st_dev), int(folder_info.st_ino))):
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_scope_unverified',
            ))
        if (queue.data.get('initial_captured') is not True
                or queue.data.get('frozen') is not False
                or queue.data.get('cutoff') != 0
                or queue.data.get('order_verified') is not True
                or queue.force_finished
                or queue.data.get('retained_stop') is True
                or plan.local_only or plan.abandoned):
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_resume_terminal',
            ))
        if _later_cross_binding_capture_overlaps(
            root, plan, queue, current_folder,
        ):
            raise ValueError(recovery_text(
                current_language(), 'watcher_start_target_conflict',
            ))
        matching.append((plan, queue))
    if len(matching) > 1:
        raise ValueError(recovery_text(
            current_language(), 'watcher_start_resume_ambiguous',
        ))
    return matching[0] if matching else None


def create_capture_event_mailbox() -> CaptureEventMailbox:
    """Create the production bounded FIFO shared by Qt and its Watcher worker.

    Returns:
        CaptureEventMailbox: Queue-compatible delivery with sixteen slots
            reserved for ordered control and terminal callbacks.
    """
    return CaptureEventMailbox(
        CAPTURE_EVENT_CAPACITY, CAPTURE_EVENT_CONTROL_RESERVE,
    )

# Purpose: Observe the durable photo and recorder drain on its worker thread.
# Type: float. Units: seconds. Scope: one Qt finalization barrier.
# Consumers: DesktopCapture._wait_for_drain. Rationale: A tenth of a second
# matches the cadence of the stable Flight desktop drain.
CAPTURE_DRAIN_POLL_SECONDS = 0.1

class DesktopCapture:
    """Own native capture commands using the existing recorder and FIFO worker."""

    def __init__(
        self, store: watcher_state.ConfigStore, saved: Callable[[], watcher_state.WatcherConfig], owner: GuiModeOwner,
        target: Callable[[], LinkedUploadTarget | None],
        reconnect: Callable[[], None] | None = None,
        persist_revoked_config: Callable[[watcher_state.WatcherConfig, CoordinatedWork], watcher_state.WatcherConfig] | None = None,
        persist_abandoned_config: Callable[[watcher_state.WatcherConfig, str], watcher_state.WatcherConfig] | None = None,
        utc_preference: UtcPreference | None = None,
        startup_finish_restore: Callable[[StartupFinishCandidate, threading.Event], None] | None = None,
        flight_telemetry: FlightTelemetry | None = None,
    ) -> None:
        """Bind to the same saved configuration and mode owner as the other views.

        Args:
            store (ConfigStore): Existing owner of saved host settings.
            saved (Callable[[], WatcherConfig]): Exact current persisted snapshot.
            owner (GuiModeOwner): Shared admission for credentials and worker effects.
            target (Callable[[], LinkedUploadTarget | None]): Currently verified
                linked upload target when the saved mode is linked.
            reconnect (Callable[[], None] | None): Renew the same approved
                native grant when continuing a verified restart.
            persist_revoked_config (Callable[[WatcherConfig, CoordinatedWork], WatcherConfig] | None):
                Existing host transaction for the exact confirmed key cleanup.
            persist_abandoned_config (Callable[[WatcherConfig, str], WatcherConfig] | None):
                Existing host transaction for local cleanup after plan abandonment.
            utc_preference (UtcPreference | None): Shared immediate UTC intent
                and retrying persistence owner, when supplied by the host; created
                here from the legacy choice when omitted.
            startup_finish_restore (Callable[[StartupFinishCandidate, threading.Event], None] | None):
                Exact saved-grant restore for a profile-pinned Finish and its
                own pre-admission cancellation signal.
            flight_telemetry (FlightTelemetry | None): Desktop profile acquisition,
                or None for a standalone Watcher command owner.
        Returns:
            None: Creates an idle owner without opening any native connection.
        """
        self.store = store
        self.saved = saved
        self.owner = owner
        self.target = target
        self.reconnect = reconnect
        self.startup_finish_restore = startup_finish_restore
        self._flight_telemetry = flight_telemetry
        self._dispatch_lock = threading.Lock()
        self.persist_revoked_config = persist_revoked_config
        self.persist_abandoned_config = persist_abandoned_config
        self.events: CaptureEventMailbox = create_capture_event_mailbox()
        self.root = watcher_state.CONFIG_DIR / 'flights'
        self.lease: WorkspaceLease | None = None
        self.worker: WatcherThread | None = None
        self.recorder: FlightRecorder | None = None
        self.finalizer: FinalizationWorker | None = None
        self.utc = UtcSyncManager(self.emit)
        self.dispatch: DispatchPlan | None = None
        self.active_dispatch: DispatchPlan | None = None
        self._overlay_dispatch_session: str | None = None
        self.capture_closed = False
        self.more_retained = False
        self._worker_transition = threading.Lock()
        self._start_cancel_lock = threading.Condition()
        self._start_cancel: threading.Event | None = None
        self._waiting_start_cancel: threading.Event | None = None
        self._waiting_start_cancel_target: tuple[str, int, int] | None = None
        self._start_cancel_target: tuple[str, int, int] | None = None
        self._start_cancel_available = False
        self.restart_record: WatcherContinuation | None = None
        self.restart_saved = False
        self.restart_ordinary = True
        self.reset_completed = False
        self.contextual_target: LinkedUploadTarget | None = None
        # Type: int. Units: owner generation. Scope: contextual temporary key.
        # Consumers: immutable close-lifecycle projection. Rationale: Avoid
        # object-ID reuse when a newer target replaces a detached owner.
        self._contextual_target_generation = 0
        self._context_cleanup: threading.Thread | None = None
        self._context_cleanup_failed = False
        self._context_cleanup_due = False
        self._context_starting = False
        self._revocation_operation: FinalizationWorker | None = None
        self._abandon_config: watcher_state.WatcherConfig | None = None
        self._linked_abandon_session_path: Path | None = None
        try:
            profile = WatcherProfile.load(self.root)
        except OSError:
            # Reset remains available when the dedicated record is malformed;
            # all capture commands re-read and validate it before using it.
            profile = None
        self.utc_preference = utc_preference or UtcPreference(
            self.root,
            profile.preferences['sync_utc_time'] if profile is not None
            else self.saved().sync_utc_time,
            self.emit,
        )
        if profile is not None and profile.pending:
            self.utc_preference.reset()

    def emit(self, level: str, message: str) -> None:
        """Send status to the current desktop and shared log.

        Args:
            level (str): Worker activity severity.
            message (str): Existing worker's operator-visible caption.
        Returns:
            None: Queues the redacted caption without invoking GUI widgets.
        """
        context = self.contextual_target
        secrets = [self.saved().api_key.strip()]
        if context is not None and context.watch_key is not None:
            secrets.append(context.watch_key)
        message = redact_text(message, secrets, redact_paths=False)
        logging.log(logging.WARNING if level == 'warning' else
                    logging.ERROR if level == 'error' else logging.INFO, message)
        if not offer_capture_observation(self.events, (level, message)):
            if self.events.dropped_observations == 1:
                logging.warning(
                    'Qt event mailbox is full; replaceable presentation messages were dropped.'
                )

    def _connection(
        self, *, allow_start_rebind: bool = False,
    ) -> tuple[watcher_state.WatcherConfig, ModeConfigPort, LinkedUploadTarget | None, str]:
        """Capture exact saved credentials and Watcher-profile overrides.

        Args:
            allow_start_rebind (bool): Permit explicit Start to replace a stale
                or interrupted reset binding with its currently verified target.
        Returns:
            tuple[WatcherConfig, ModeConfigPort, LinkedUploadTarget | None, str]:
                Immutable Watcher configuration, mode port, bound target and
                its immutable destination fingerprint.
        """
        config = self.saved()
        shared = capture_worker_config(config)
        port = self.store.mode_port(shared)
        mode = self.owner.view()
        target = None
        if mode.state in LEGACY_UPLOAD_STATES:
            url, key = normalize_upload_url(config.gallery_url), config.api_key.strip()
            if not url or not key:
                raise ValueError('Gallery URL and API key are required before starting the watcher.')
            binding = connection_binding(url, key)
        elif mode.state == 'linked_active':
            target = self.target()
            if target is None or not target.session.can_upload():
                raise ValueError('Reconnect the selected gallery before continuing.')
            binding = target.binding()
        else:
            raise ValueError('The saved upload connection could not be verified.')
        context = self.contextual_target
        if context is not None:
            if (target is None or context.binding() != target.binding()
                    or context.session is not target.session):
                raise ValueError('Reconnect the selected gallery before continuing.')
            target = context
        profile = WatcherProfile.load(self.root)
        if profile is not None:
            if ((profile.pending or profile.binding != binding)
                    and not allow_start_rebind):
                raise ValueError('The saved Watcher configuration belongs to another connection.')
            shared = capture_worker_config(replace(config, **profile.preferences))
        return shared, port, target, binding

    def _workspace(self) -> WorkspaceLease:
        """Verify the exact flight workspace before a lifecycle command writes.

        Returns:
            WorkspaceLease: The current owner's verified lease.
        """
        if self.lease is None:
            self.lease = WorkspaceLease(self.root)
        self.lease.verify()
        return self.lease

    def _watcher_start_has_live_owner(self) -> bool:
        """Check every physical owner a direct Watcher Start must preserve.

        Returns:
            bool: True while a worker, recorder, finalizer, revocation or
                contextual-access cleanup thread is still alive.
        """
        return any(
            owner is not None and owner.is_alive()
            for owner in (
                self.worker, self.recorder, self.finalizer,
                self._revocation_operation, self._context_cleanup,
            )
        )

    def _live_worker_matches_contextual_target(
        self, selected_target: tuple[str, int, int] | None,
    ) -> bool:
        """Compare a Photos destination with the physical worker's bound target.

        Args:
            selected_target (tuple[str, int, int] | None): Expected issuer,
                administrator and gallery identity from the menu action.

        Returns:
            bool: True only when the current physical worker owns that exact
                linked destination; no saved or contextual target is inferred.
        """
        worker = self.worker
        if worker is None or not worker.is_alive():
            return False
        target = getattr(worker, 'linked_target', None)
        if selected_target is None or not isinstance(target, LinkedUploadTarget):
            return False
        return selected_target == (
            target.issuer, target.user_id, target.gallery_id,
        )

    def _live_worker_matches_contextual_prior(
        self, contextual_target: ContextualWatcherTarget | None,
    ) -> bool:
        """Verify a menu witness before stopping its prior linked worker.

        Args:
            contextual_target (ContextualWatcherTarget | None): Exact prior
                and selected identities, or None for a compatible old caller.

        Returns:
            bool: True when no live linked worker conflicts with the menu-time
                prior identity, or no prior-target witness was supplied.
        """
        if contextual_target is None:
            return True
        worker = self.worker
        if worker is None or not worker.is_alive():
            return True
        target = getattr(worker, 'linked_target', None)
        if not isinstance(target, LinkedUploadTarget):
            return True
        return contextual_target.previous_target == (
            target.issuer, target.user_id, target.gallery_id,
        )

    def cancel_start(self) -> Literal['accepted', 'not_ready', 'too_late']:
        """Cancel startup only before durable capture preparation begins.

        Returns:
            Literal['accepted', 'not_ready', 'too_late']: Whether the current
                read-only owner accepted cancellation, has not registered yet,
                or crossed the durable publication boundary.
        """
        with self._start_cancel_lock:
            if self._waiting_start_cancel is not None:
                self._waiting_start_cancel.set()
                self._start_cancel_lock.notify_all()
                return 'accepted'
            cancelled = self._start_cancel
            if cancelled is None or not self._start_cancel_available:
                if self._start_cancel is None:
                    return 'not_ready'
                return 'too_late'
            cancelled.set()
            return 'accepted'

    def start(self) -> None:
        """Start one durable capture after validating the connection and preferences.

        Returns:
            None: Owns the recorder, photo worker and optional UTC worker.
        Raises:
            RuntimeError: This request was withdrawn before durable publication.
        """
        self._start_command()

    def _start_command(
        self, prepare_target: Callable[[threading.Event], LinkedUploadTarget] | None = None,
        cancelled: threading.Event | None = None,
        contextual_target: ContextualWatcherTarget | tuple[str, int, int] | None = None,
    ) -> None:
        """Serialize direct and contextual Start through one owner generation.

        Args:
            prepare_target (Callable[[Event], LinkedUploadTarget] | None):
                Verify and select the requested Photos gallery after the old
                owner stops. None starts the current Watcher connection.
            cancelled (Event | None): Exact Qt action lifetime, or None to
                create one for the Watcher workspace Start.
            contextual_target (ContextualWatcherTarget | tuple[str, int, int] | None):
                Menu-time prior and selected identities, an older selected-only
                identity, or None for compatible direct callers.
        Returns:
            None: An idle Watcher request or an explicit Photos target switch
                owns shutdown and new preparation.
        Raises:
            RuntimeError: A later Start or cancellation withdrew this request,
                or a Watcher owner is already active.
        """
        cancelled = cancelled if cancelled is not None else threading.Event()
        source = 'photos' if prepare_target is not None else 'watcher'
        target_witness = (
            contextual_target
            if isinstance(contextual_target, ContextualWatcherTarget) else None
        )
        selected_target = (
            target_witness.selected_target if target_witness is not None
            else contextual_target
            if isinstance(contextual_target, tuple) else None
        )
        with self._start_cancel_lock:
            self._check_start_cancel(cancelled)
            if (source == 'photos'
                    and not self._live_worker_matches_contextual_prior(target_witness)):
                raise RuntimeError(gettext(
                    'The Watcher target changed. Reopen this gallery menu.',
                ))
            if (source == 'photos' and selected_target is not None
                    and self._live_worker_matches_contextual_target(selected_target)):
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if (source == 'photos' and selected_target is not None
                    and self._start_cancel is not None
                    and self._start_cancel_target == selected_target):
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if (source == 'photos' and selected_target is not None
                    and self._waiting_start_cancel is not None
                    and self._waiting_start_cancel_target == selected_target):
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if source == 'watcher' and self._watcher_start_has_live_owner():
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if (source == 'watcher'
                    and (self._start_cancel is not None
                         or self._waiting_start_cancel is not None)):
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if self._waiting_start_cancel is not None:
                self._waiting_start_cancel.set()
            self._waiting_start_cancel = cancelled
            self._waiting_start_cancel_target = selected_target
            if self._start_cancel is not None:
                logging.info('Qt Watcher Start: source=%s stage=superseding', source)
                if self._start_cancel_available:
                    self._start_cancel.set()
            self._start_cancel_lock.notify_all()
            while self._start_cancel is not None and not cancelled.is_set():
                self._start_cancel_lock.wait(CAPTURE_DRAIN_POLL_SECONDS)
            if self._waiting_start_cancel is cancelled:
                self._waiting_start_cancel = None
                self._waiting_start_cancel_target = None
            if cancelled.is_set():
                logging.info('Qt Watcher Start: source=%s stage=withdrawn', source)
            self._check_start_cancel(cancelled)
            if source == 'watcher' and self._watcher_start_has_live_owner():
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if (source == 'watcher'
                    and (self._start_cancel is not None
                         or self._waiting_start_cancel is not None)):
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            if (source == 'photos'
                    and not self._live_worker_matches_contextual_prior(target_witness)):
                raise RuntimeError(gettext(
                    'The Watcher target changed. Reopen this gallery menu.',
                ))
            if (source == 'photos' and selected_target is not None
                    and self._live_worker_matches_contextual_target(selected_target)):
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            self._start_cancel = cancelled
            self._start_cancel_target = selected_target
            self._start_cancel_available = True
        self._context_starting = prepare_target is not None
        logging.info('Qt Watcher Start: source=%s stage=admitted', source)
        previous: LinkedUploadTarget | None = None
        target: LinkedUploadTarget | None = None
        phase = 'stop_previous' if source == 'photos' else 'prepare_capture'
        try:
            if source == 'photos':
                if not self._live_worker_matches_contextual_prior(target_witness):
                    raise RuntimeError(gettext(
                        'The Watcher target changed. Reopen this gallery menu.',
                    ))
                if self._live_worker_matches_contextual_target(selected_target):
                    raise RuntimeError(gettext(
                        'Wait for the current Watcher operation to finish.',
                    ))
                self._stop_previous_capture_for_start()
            self._check_start_cancel(cancelled)
            if source == 'watcher' and self._watcher_start_has_live_owner():
                raise RuntimeError(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            previous = self.contextual_target
            self.contextual_target = None
            self._context_cleanup_due = False
            self._context_cleanup_failed = False
            if prepare_target is not None:
                if self.lease is not None:
                    self.lease.release()
                    self.lease = None
                phase = 'check_folder'
                profile = WatcherProfile.load(self.root)
                folder = (str(profile.preferences['watched_folder'])
                          if profile is not None else self.saved().watched_folder)
                self._require_watch_folder(folder)
                logging.info('Qt Watcher Start: source=photos stage=folder_ready')
                self._check_start_cancel(cancelled)
                phase = 'prepare_target'
                target = prepare_target(cancelled)
                if target.watch_key is None:
                    raise ValueError('The selected gallery does not have Watcher access.')
                if (selected_target is not None
                        and selected_target != (
                            target.issuer, target.user_id, target.gallery_id,
                        )):
                    raise RuntimeError(gettext(
                        'Wait for the current Watcher operation to finish.',
                    ))
                self._check_start_cancel(cancelled)
            self.contextual_target = target
            if target is not None:
                self._contextual_target_generation += 1
            phase = 'start_capture'
            self._start_capture(cancelled)
            logging.info('Qt Watcher Start: source=%s stage=worker_started', source)
        except BaseException as error:
            if target is not None and (self.worker is None or not self.worker.is_alive()):
                self.contextual_target = None
            logging.warning(
                'Qt Watcher Start: source=%s stage=%s error=%s cancelled=%s',
                source, phase, type(error).__name__, cancelled.is_set(),
            )
            raise
        finally:
            self._context_starting = False
            retire_target = target is not None and self.contextual_target is not target
            with self._start_cancel_lock:
                if self._start_cancel is cancelled:
                    self._start_cancel = None
                    self._start_cancel_target = None
                    self._start_cancel_available = False
                    self._start_cancel_lock.notify_all()
            if previous is not None and previous is not target:
                self._retire_start_key(previous)
            if target is not None and retire_target:
                self._retire_start_key(target)

    def _retire_start_key(self, target: LinkedUploadTarget) -> None:
        """Close temporary access that has no active Watcher worker.

        Args:
            target (LinkedUploadTarget): Exact stopped or unstarted key owner.
        Returns:
            None: Requests closure of this key generation and logs the result.
        """
        if target.watch_key is None:
            return
        try:
            target.session.close_watch_key(target.gallery_id, target.watch_key)
            logging.info('Qt Watcher Start: stage=temporary_key_closed')
        except (OSError, RuntimeError, ValueError) as error:
            logging.warning('Qt Watcher Start: stage=close_key error=%s', type(error).__name__)
            self.emit('warning', gettext_noop(
                'Previous temporary gallery access could not be closed.',
            ))

    def _stop_previous_capture_for_start(self) -> None:
        """Stop prior Watcher lifecycle work before honoring a new Start.

        Returns:
            None: Active physical writers have exited while their queue and
                destination evidence remain retained for the original gallery.
        Raises:
            RuntimeError: Startup was cancelled while waiting for an earlier owner.
            WatcherSwitchNeedsReview: The old queue cutoff cannot be durably verified.
        """
        worker, recorder, finalizer = self.worker, self.recorder, self.finalizer
        revocation = self._revocation_operation
        physical = tuple(
            item for item in (worker, finalizer, revocation)
            if item is not None and item.is_alive()
        )
        if not physical and (recorder is None or not recorder.is_alive()):
            return
        logging.info('Qt Watcher Start: stage=waiting_for_previous_owner')
        if finalizer is not None and finalizer.is_alive():
            finalizer.cancel.set()
        if (revocation is not None and revocation.is_alive()
                and not revocation.server_revocation_confirmed):
            revocation.cancel.set()
        retained_cutoff: float | None = None
        journal_path: Path | None = None
        if worker is not None and worker in physical:
            journal_path = worker.drain_manifest
            if journal_path is None:
                raise WatcherSwitchNeedsReview(
                    'Previous Watcher cutoff was not retained safely. Its queue was kept.',
                )
            with self._worker_transition:
                started = worker.start_retained_stop_publication()
                if (not started and not worker._retained_stop_publishing.is_set()
                        and not worker._retained_stop_durable):
                    raise WatcherSwitchNeedsReview(
                        'Previous Watcher cutoff was not retained safely. Its queue was kept.',
                    )
            while not worker._retained_stop_publication_done.wait(
                timeout=CAPTURE_DRAIN_POLL_SECONDS,
            ):
                if self._start_cancel is not None and self._start_cancel.is_set():
                    raise RuntimeError(gettext(
                        'Watcher start cancelled while the previous upload finished.',
                    ))
            retained_cutoff = worker._retained_stop_cutoff
            try:
                retained = WatchQueueStore.read_journal(journal_path)
            except (OSError, ValueError, RuntimeError) as error:
                raise WatcherSwitchNeedsReview(
                    'Previous Watcher cutoff could not be verified. Its queue was retained.',
                ) from error
            if (worker._retained_stop_publication_error
                    or not worker._retained_stop_durable
                    or not _retained_stop_matches_worker(
                        worker, retained, retained_cutoff,
                    )):
                raise WatcherSwitchNeedsReview(
                    'Previous Watcher cutoff was not retained safely. Its queue was kept.',
                )
        if recorder is not None and recorder.is_alive():
            recorder.stop()
        self.utc.stop()
        while any(owner.is_alive() for owner in physical):
            if self._start_cancel is not None and self._start_cancel.is_set():
                raise RuntimeError(gettext(
                    'Watcher start cancelled while the previous upload finished.',
                ))
            for owner in physical:
                if owner.is_alive():
                    owner.join(timeout=CAPTURE_DRAIN_POLL_SECONDS)
        if worker is not None and retained_cutoff is not None and journal_path is not None:
            try:
                retained = WatchQueueStore.read_journal(journal_path)
            except (OSError, ValueError, RuntimeError) as error:
                raise WatcherSwitchNeedsReview(
                    'Previous Watcher queue changed before its stop was confirmed.',
                ) from error
            if not _retained_stop_matches_worker(
                worker, retained, retained_cutoff,
            ):
                raise WatcherSwitchNeedsReview(
                    'Previous Watcher queue changed before its stop was confirmed.',
                )
        self.worker = None
        self.recorder = None
        self.finalizer = None
        logging.info('Qt Watcher Start: stage=previous_owner_stopped')

    def _check_start_cancel(self, cancelled: threading.Event) -> None:
        """Stop read-only startup before any durable plan or worker exists.

        Args:
            cancelled (threading.Event): Exact generation's operator request.
        Returns:
            None: Continues only while the same preparation remains admitted.
        Raises:
            RuntimeError: The operator withdrew this pre-publication request.
        """
        if cancelled.is_set():
            raise RuntimeError(gettext(
                'Watcher startup cancelled before a session was prepared.',
            ))

    def _close_start_cancel_window(self, cancelled: threading.Event) -> None:
        """Atomically close cancellation before durable session publication.

        Args:
            cancelled (threading.Event): Exact generation's cancellation request.
        Returns:
            None: Later cancellation requests are refused without releasing owners.
        Raises:
            RuntimeError: Cancellation won before the durable boundary.
        """
        with self._start_cancel_lock:
            self._check_start_cancel(cancelled)
            self._start_cancel_available = False

    def _start_capture(self, cancelled: threading.Event) -> None:
        """Validate read-only startup inputs, then publish and start capture.

        Args:
            cancelled (threading.Event): Current generation's cancellation token.
        Returns:
            None: Owns the recorder, photo worker and optional UTC worker.
        Raises:
            RuntimeError: Capture is already active or startup was cancelled.
            ValueError: Saved state, source folder or target cannot be verified.
        """
        if any(owner is not None and owner.is_alive()
               for owner in (self.worker, self.recorder, self.finalizer)):
            raise RuntimeError('The previous Watcher still owns an active operation.')
        self._workspace()
        self._check_start_cancel(cancelled)
        config, port, target, binding = self._connection(
            allow_start_rebind=True,
        )
        self._check_start_cancel(cancelled)
        self._require_watch_folder(config.watched_folder)
        self._check_start_cancel(cancelled)
        preferences = FlightPreferences.load(self.root)
        self._check_start_cancel(cancelled)
        kind = 'linked' if target is not None else 'legacy'
        with self.owner.acquire(kind, port):
            try:
                resume = inspect_direct_start_resume(
                    self.root, binding, (
                        target.session.approved_scope() if target is not None else ''
                    ), Path(config.watched_folder), config.watch_recursive,
                )
            except (OSError, RuntimeError, ValueError) as error:
                self.more_retained = True
                raise
            self._check_start_cancel(cancelled)
            explicit_photos_target = self._context_starting and target is not None
            explicit_photos_fresh_start = explicit_photos_target and resume is None
            if not explicit_photos_fresh_start:
                try:
                    overlap = capacity_handoff_overlaps(
                        watcher_state.CONFIG_DIR,
                        resume[1].folder if resume is not None
                        else Path(config.watched_folder).absolute(),
                        resume[1].recursive if resume is not None
                        else config.watch_recursive,
                        active_session_id=(resume[0].session_id
                                           if resume is not None else None),
                        binding=binding,
                        scope=(resume[1].scope if resume is not None
                               else target.session.approved_scope()
                               if target is not None else ''),
                    )
                except (OSError, RuntimeError, ValueError) as error:
                    self.more_retained = True
                    raise ValueError(recovery_text(
                        current_language(), 'watcher_start_scope_unverified',
                    )) from error
                if overlap:
                    self.more_retained = True
                    raise ValueError(recovery_text(
                        current_language(), 'watcher_start_scope_overlap',
                    ))
            self._close_start_cancel_window(cancelled)
            discard_watcher_continuations(self._workspace())
            self.restart_record = None
            self.restart_saved = False
            profile = WatcherProfile.load(self.root)
            if profile is not None and (
                profile.pending or profile.binding != binding
            ):
                replace(profile, pending=False, binding=binding).save(
                    self._workspace(),
                )
            if resume is None:
                worker = WatcherThread(
                    config, self.events, target, gui_admission=(self.owner, port),
                )
                dispatch = self._flight_telemetry.recording_dispatch() if self._flight_telemetry else self.dispatch
                recorder, plan = prepare_capture_recording(
                    self.root, preferences, binding, (
                        target.issuer + ' #' + str(target.gallery_id)
                        if target is not None
                        else normalize_upload_url(config.gallery_url)
                    ), config.simconnect_dll_path, self.emit,
                    dispatch=None if self._flight_telemetry is not None else dispatch,
                    factory=FlightRecorder,
                    reports_require_telemetry=(
                        target is not None and target.watch_key is not None
                        and not msfs_running()
                    ),
                )
            else:
                plan, queue_owner = resume
                worker = WatcherThread(
                    config, self.events, target, gui_admission=(self.owner, port),
                    watch_folder_override=queue_owner.folder,
                    watch_recursive_override=queue_owner.recursive,
                )
                identity = (
                    target.issuer + ' #' + str(target.gallery_id)
                    if target is not None
                    else normalize_upload_url(config.gallery_url)
                )
                recorder = None
                try:
                    recorder = FlightRecorder.from_session(
                        plan.directory, identity, config.simconnect_dll_path,
                        self.emit,
                    )
                    if not preferences.recording:
                        recorder.pause()
                except (OSError, RuntimeError, ValueError):
                    self.emit(
                        'warning',
                        tr(current_language(), 'recorder_start_unavailable'),
                    )
            try:
                if resume is None:
                    worker.configure_drain(
                        plan.directory, None,
                        fresh_start=explicit_photos_fresh_start,
                    )
                else:
                    worker.configure_drain(plan.directory, (), resume=True)
                self.recorder, self.worker, self.finalizer = recorder, worker, None
                self.capture_closed = False
                self.reset_completed = False
                if recorder is not None and self._flight_telemetry is not None:
                    recorder.bind_telemetry(self._flight_telemetry, new_session=resume is None)
                if recorder is not None and not start_capture_recorder(
                    recorder, self.emit,
                    tr(current_language(), 'recorder_start_unavailable'),
                ):
                    self.recorder = None
                worker.start()
            except Exception:
                if worker.ident is None:
                    if recorder is not None:
                        recorder.stop()
                    if worker._linked_lease is not None:
                        worker._linked_lease.release()
                    raise
                # The started worker still owns its lease and exact gallery key.
            if resume is None:
                self.active_dispatch, self.dispatch = dispatch, None
            else:
                try:
                    self.active_dispatch = load_dispatch(plan.directory)
                except (OSError, RuntimeError, ValueError):
                    self.active_dispatch = None
            self._overlay_dispatch_session = plan.session_id
        self.refresh_utc_sync()

    @staticmethod
    def _require_watch_folder(folder: str) -> None:
        """Validate the configured source off the Qt event loop.

        Args:
            folder (str): Exact source from the current Watcher preferences.
        Returns:
            None: The configured folder is available for this start.
        Raises:
            WatchFolderRequired: The folder is unset or unavailable.
        """
        if not folder or not Path(folder).is_dir():
            raise WatchFolderRequired('Choose a folder to watch before starting.')

    def refresh_utc_sync(self) -> None:
        """Bind the latest runtime opt-in to this exact admitted Watcher worker.

        Returns:
            None: Stops old admission or starts the existing UTC manager.
        """
        worker = self.worker
        if worker is not None and self._utc_capture_allowed(worker):
            self.utc.start(
                worker.config.simconnect_dll_path,
                lambda: self._utc_capture_allowed(worker),
                owner=worker,
            )
        else:
            self.utc.stop()

    def _utc_capture_allowed(self, worker: WatcherThread) -> bool:
        """Check only current capture and lifecycle facts on either thread.

        Args:
            worker (WatcherThread): Exact capture which requested UTC updates.
        Returns:
            bool: Whether this capture still allows new UTC writes.
        """
        return (
            self.utc_preference.enabled and self.worker is worker and worker.is_alive()
            and not worker.stop_event.is_set() and not worker.drain_event.is_set()
            and not worker._update_pause_requested()
            and not self.capture_closed and not self.reset_completed
        )

    def set_utc_sync(self, enabled: bool) -> bool:
        """Publish UTC intent immediately and revoke manager authority on OFF.

        Args:
            enabled (bool): Requested Watcher UTC correction preference.
        Returns:
            bool: Immediately published runtime choice.
        Raises:
            ValueError: The requested choice is not a boolean.
            RuntimeError: Finalization, reset or lifecycle ownership blocks enable.
        """
        if type(enabled) is not bool:
            raise ValueError('UTC synchronization choice is invalid.')
        if enabled:
            state = self.snapshot()
            if (
                state.finishing
                or self._revocation_operation is not None
                and self._revocation_operation.is_alive()
            ):
                raise RuntimeError('Wait for the current operation to finish.')
        self.utc_preference.set_enabled(enabled)
        if enabled:
            self.refresh_utc_sync()
        else:
            self.utc.stop()
        return self.utc_preference.enabled

    def start_contextual(
        self, prepare_target: Callable[[threading.Event], LinkedUploadTarget],
        cancelled: threading.Event,
        contextual_target: ContextualWatcherTarget | tuple[str, int, int] | None = None,
    ) -> None:
        """Retain one exact Photos Watcher credential while its worker owns work.

        Args:
            prepare_target (Callable[[Event], LinkedUploadTarget]): Prepares the
                selected gallery and exact key after the old owner stops.
            cancelled (Event): Cancellation fence for this Photos command.
            contextual_target (ContextualWatcherTarget | tuple[str, int, int] | None):
                Menu-time prior and selected identities, an older selected-only
                identity, or None for a compatible caller without a witness.
        Returns:
            None: Takes ownership after the ordinary capture start succeeds.
        """
        self._start_command(prepare_target, cancelled, contextual_target)

    def retry_context_cleanup(self) -> None:
        """Close a stopped capture's exact key through its original live session.

        Returns:
            None: Releases only that in-memory credential after server confirmation.
        """
        if self.snapshot().alive:
            raise RuntimeError('Wait for the current operation to finish.')
        self._close_contextual_access()

    def _close_contextual_access(self) -> None:
        """Wait for server confirmation of the exact owned temporary key closure.

        Returns:
            None: Releases the successful generation or retains it for retry.
        """
        target = self.contextual_target
        if target is None or target.watch_key is None:
            return
        try:
            target.session.close_watch_key(target.gallery_id, target.watch_key)
        except (OSError, RuntimeError, ValueError):
            self._context_cleanup_failed = True
            raise ValueError(gettext_noop('Watcher access could not be closed. Retry.')) from None
        if self.contextual_target is target:
            self.contextual_target = None
        self._context_cleanup_failed = False
        self._context_cleanup_due = False

    def finish(self) -> None:
        """Stop new capture and finalize the exact saved queue and report plan.

        Returns:
            None: Starts the shared finalizer or retains a refused session.
        """
        self._finish(revoke=False)

    def resume_pending_finish(
        self, intent: StartupFinishIntent,
        expected_binding: str | None = None,
    ) -> StartupFinishAttempt:
        """Resume one exact persisted Finish or repair an interrupted local closure.

        Args:
            intent (StartupFinishIntent): Shared cancellation/admission arbitration.
            expected_binding (str | None): Binding pinned by an earlier retry.
        Returns:
            StartupFinishAttempt: Exact binding and honest admission outcome.
        """
        if intent.is_set() or self.snapshot().alive or self.reset_completed:
            return StartupFinishAttempt(expected_binding, False)
        if (self.restart_record is not None or self.restart_saved
                or self._context_cleanup_failed or self._context_cleanup_due
                or self._context_starting):
            return StartupFinishAttempt(expected_binding, False)
        candidate_pin = intent.expected_candidate
        needs_restore = False
        try:
            self._workspace()
        except OSError:
            return StartupFinishAttempt(expected_binding, False, retry_io=True)
        except (RuntimeError, ValueError):
            return StartupFinishAttempt(expected_binding, False)
        try:
            _config, _port, _target, binding = self._connection()
        except OSError:
            return StartupFinishAttempt(expected_binding, False, retry_io=True)
        except ValueError:
            if candidate_pin is None or self.startup_finish_restore is None:
                return StartupFinishAttempt(expected_binding, False)
            needs_restore = True
            binding = candidate_pin.binding
        if (candidate_pin is not None
                and candidate_pin.binding != binding):
            return StartupFinishAttempt(None, False)
        if expected_binding is not None and binding != expected_binding:
            return StartupFinishAttempt(None, False)
        try:
            candidate = inspect_startup_finish(
                self.root, binding, intent,
                expected_candidate=candidate_pin,
            )
        except OSError:
            return StartupFinishAttempt(binding, False, retry_io=True)
        except ValueError as error:
            if isinstance(error.__cause__, OSError):
                return StartupFinishAttempt(binding, False, retry_io=True)
            return StartupFinishAttempt(binding, False)
        if intent.is_set() or self.snapshot().alive:
            return StartupFinishAttempt(binding, False)
        if candidate is None:
            if candidate_pin is not None or needs_restore:
                return StartupFinishAttempt(binding, False)
            try:
                repaired = self._resume_published_force_finish(binding, _target, intent)
            except OSError:
                return StartupFinishAttempt(binding, False, retry_io=True)
            except (RuntimeError, ValueError):
                return StartupFinishAttempt(binding, False)
            return StartupFinishAttempt(binding, repaired)
        try:
            mode = self.owner.view()
            if needs_restore:
                if (mode.state not in ('linked_active', 'linked_disconnected')
                        or candidate_pin is None or self.startup_finish_restore is None
                        or candidate.scope == ''):
                    return StartupFinishAttempt(binding, False)
                self.startup_finish_restore(candidate, intent.cancellation)
                _config, _port, _target, restored_binding = self._connection()
                if (restored_binding != binding or _target is None
                        or _target.session.approved_scope() != candidate.scope
                        or self.owner.view().state != 'linked_active'):
                    return StartupFinishAttempt(None, False)
                if inspect_startup_finish(
                    self.root, binding, intent, expected_candidate=candidate,
                ) != candidate:
                    return StartupFinishAttempt(None, False)
            elif mode.state == 'linked_active':
                target = self.target()
                if (target is not None and (
                        target.binding() != candidate.binding
                        or target.session.approved_scope() != candidate.scope)):
                    return StartupFinishAttempt(None, False)
        except LinkingResponseError as error:
            transient = error.reason in (
                'dns_failure', 'connect_failure', 'tls_failure', 'timeout',
                'transport_failure',
            ) and error.operation_finished is not None and error.operation_finished.is_set()
            safe_read = error.route in (
                'app_linking_discovery', 'app_linking_identity',
                'app_linking_galleries',
            )
            safe_refresh = error.route == 'app_linking_token' and not error.request_started
            return StartupFinishAttempt(
                binding, False,
                retry_io=transient and (safe_read or safe_refresh),
            )
        except (LinkingReconnectRequired, LinkingGrantRejected, LinkingRefreshRejected):
            return StartupFinishAttempt(binding, False)
        except LinkingError:
            return StartupFinishAttempt(binding, False)
        except OSError:
            return StartupFinishAttempt(binding, False, retry_io=True)
        except (RuntimeError, ValueError):
            return StartupFinishAttempt(binding, False)
        try:
            admitted = self._finish(
                revoke=False, startup_candidate=candidate,
                startup_intent=intent,
            )
        except (OSError, RuntimeError, ValueError):
            return StartupFinishAttempt(binding, False)
        return StartupFinishAttempt(binding, bool(admitted))

    def _resume_published_force_finish(
        self, binding: str, target: LinkedUploadTarget | None, intent: StartupFinishIntent,
    ) -> bool:
        """Repair a torn plan publication after the exact queue was force-finished.

        Args:
            binding (str): Verified current gallery binding.
            target (LinkedUploadTarget | None): Current linked target, or None for legacy.
            intent (StartupFinishIntent): Claim and cancellation fence for this startup command.
        Returns:
            bool: True after the original plan reaches durable local closure.
        Raises:
            OSError: Temporary publication failure leaves the original queue marker retained.
            ValueError: Saved or current ownership evidence changed.
            RuntimeError: The existing persistence owner could not be acquired.
        """
        plans = pending_sessions(self.root, binding)
        if len(plans) != 1 or plans[0].local_only or plans[0].abandoned:
            return False
        plan = plans[0]
        try:
            journal = WatchQueueStore.read_journal(plan.directory / 'watch-drain.json')
        except FileNotFoundError:
            return False
        scope = target.session.approved_scope() if target is not None else ''
        if target is not None and (not isinstance(scope, str) or not scope):
            return False
        force_at = journal.get('force_finished_at')
        if (journal.get('schema_version') != 2 or journal.get('binding') != binding
                or journal.get('session_id') != plan.session_id or journal.get('scope') != scope
                or journal.get('frozen') is not True or journal.get('force_finished') is not True
                or journal.get('completed') is not False or type(force_at) not in (int, float)
                or not math.isfinite(force_at) or force_at <= 0):
            return False
        if not intent.claim():
            return False
        persist_retained_capture_closure(
            watcher_state.CONFIG_DIR, self._workspace(), plan, target is not None,
            float(force_at), lambda _step: None, published_force_scope=scope,
        )
        self.capture_closed = True
        self.more_retained = False
        self.emit('success', recovery_text(current_language(), 'force_finish_saved'))
        return True

    def revoke_legacy(self) -> None:
        """Start the existing Finish barrier with explicit legacy revocation.

        Returns:
            None: Starts shared draining and finalization, or raises before admission.

        Raises:
            ValueError: The selected mode or exact pending Watcher plans are unavailable.
            RuntimeError: Another finalizer or local cleanup still owns the capture.
        """
        self._finish(revoke=True)

    def _finish(
        self, *, revoke: bool,
        startup_candidate: StartupFinishCandidate | None = None,
        startup_intent: StartupFinishIntent | None = None,
    ) -> bool | None:
        """Run Finish with the captured legacy revoke intent when requested.

        Args:
            revoke (bool): Explicitly confirmed legacy-key revocation request.
            startup_candidate (StartupFinishCandidate | None): Exact candidate
                that permits automatic startup continuation after revalidation.
            startup_intent (StartupFinishIntent | None): Cancellation fence for
                startup-only admission before the existing Finish owner starts.
        Returns:
            bool | None: Startup calls receive an admission result; ordinary
                Finish callers receive None after the existing path completes.
        Raises:
            ValueError: The selected mode or exact pending Watcher plans are unavailable.
            RuntimeError: Another finalizer or local cleanup still owns the capture.
        """
        if self._revocation_operation is not None and self._revocation_operation.local_cleanup_pending:
            raise RuntimeError('Confirmed revocation cleanup must finish first.')
        if self._abandon_config is not None:
            raise RuntimeError('Retry local key cleanup before starting another capture action.')
        if self._linked_abandon_session_path is not None:
            raise RuntimeError('Retry flight abandonment before starting another capture action.')
        if self.finalizer is not None and self.finalizer.is_alive():
            if revoke:
                raise RuntimeError('Wait for the current operation to finish.')
            return False if startup_candidate is not None else None
        if self.finalizer is not None and self.finalizer.local_cleanup_pending:
            raise RuntimeError('Confirmed revocation cleanup must finish first.')
        if revoke and self.persist_revoked_config is None:
            raise RuntimeError('Local key cleanup is unavailable.')
        if revoke and self.owner.view().state not in LEGACY_UPLOAD_STATES:
            raise ValueError('Revoke is available only for the saved API-key connection.')
        if revoke and (self.worker is not None and self.worker._recovery_review_only):
            raise ValueError('Review pending uploads before revoking the API key.')
        self._workspace()
        config, port, target, binding = self._connection()
        if revoke and target is not None:
            raise ValueError('API-key revocation cannot use a linked gallery target.')
        worker = self.worker
        plans = pending_sessions(self.root, binding)
        if startup_candidate is not None:
            if (startup_intent is None or startup_intent.is_set()
                    or len(plans) != 1 or plans[0].session_id != startup_candidate.session_id
                    or startup_candidate.binding != binding
                    or (startup_intent.expected_candidate is not None
                        and startup_candidate != startup_intent.expected_candidate)
                    or inspect_startup_finish(
                        self.root, binding, startup_intent,
                        expected_candidate=startup_intent.expected_candidate,
                    ) != startup_candidate):
                raise ValueError('The saved Finish session changed during startup.')
            if (target is not None and startup_candidate.scope
                    != target.session.approved_scope()):
                raise ValueError('The saved Finish authorization scope changed.')
        elif worker is not None and worker.is_alive():
            manifest = worker.drain_manifest
            active_directory = manifest.parent.resolve() if manifest is not None else None
            active_plan = next((
                candidate for candidate in plans
                if candidate.directory.resolve() == active_directory
            ), None)
            if active_plan is None:
                raise ValueError('The active Watcher session could not be verified.')
            # Finish only the session owned by the live worker. Older queues
            # remain bound to their own target and available for recovery.
            plans = [active_plan]
        if not plans and not revoke:
            raise ValueError('No unambiguous pending Watcher session is available.')
        if not plans and worker is not None and worker.is_alive():
            raise ValueError('The active Watcher session could not be verified.')
        plan = plans[0] if plans else None
        if plan is not None and worker is not None and worker.is_alive():
            coordinator = None
            if (worker._queue is None or worker._queue.binding != binding
                    or worker.drain_manifest is None or worker.drain_manifest.parent != plan.directory):
                raise ValueError('Pending photographs belong to another gallery connection.')
            if worker._recovery_review_only:
                coordinator = worker.recovery_coordinator
                if coordinator is None:
                    raise ValueError('Review pending upload')
            if startup_intent is not None and not startup_intent.claim():
                return False
            if coordinator is not None:
                if not coordinator.resume_pending_at_start():
                    raise ValueError('Review pending upload')
                worker.apply_recovery_decision()
            worker.request_drain()
        elif plan is not None:
            if startup_intent is not None and not startup_intent.claim():
                return False
            worker = watcher_worker.create_resumed_watch_worker(
                plan.directory, config, self.events, (self.owner, port), target,
                continue_retained=startup_candidate is None,
            )
            self.worker = worker
        self.utc.stop()
        if self.recorder is not None:
            self.recorder.stop()
        suppress_empty_capture_reports(plans, self.recorder)
        self.capture_closed = False
        remote = any(item.reports_enabled and not item.local_only and not item.abandoned for item in plans)
        url = normalize_upload_url(config.gallery_url) if (remote or revoke) and target is None else ''
        key = config.api_key.strip() if (remote or revoke) and target is None else ''
        operation_box: dict[str, FinalizationWorker] = {}
        capture_drained = False

        def submit_revoke() -> None:
            """Submit this finalizer's exact authenticated legacy revoke request.

            Returns:
                None: Queues local cleanup only after positive server proof.
            Raises:
                RuntimeError: The exact ticket or positive response is unavailable.
            """
            operation = operation_box.get('operation')
            if (operation is None or operation is not self.finalizer
                    or operation._gui_work is None
                    or operation._gui_work.kind != 'legacy_revoke'
                    or not operation.wants_revoke or not operation.server_request_sent):
                raise RuntimeError('Revocation ownership is unavailable.')
            pipeline = UploadPipelineLease(watcher_state.CONFIG_DIR)
            try:
                try:
                    pipeline.acquire()
                except LinkingError as exc:
                    raise RuntimeError(
                        tr(current_language(), 'legacy_revoke_pipeline_busy'),
                    ) from exc

                def checkpoint_request() -> None:
                    """Recheck the exact saved key and admitted revoke ticket.

                    Returns:
                        None: The captured URL, key and owner remain current.

                    Raises:
                        RuntimeError: Saved credentials or operation authority changed.
                    """
                    current = self.saved()
                    if (current._snapshot_token is not operation.config_generation
                            or current.api_key.strip() != operation.api_key
                            or normalize_upload_url(current.gallery_url)
                            != operation.upload_url):
                        raise RuntimeError(
                            'Captured revocation configuration changed.',
                        )
                    operation._gui_work.checkpoint()

                checkpoint_request()
                blockers = ImportBindings(self.root).legacy_revoke_blockers(
                    JobStateStore(watcher_state.STATE_PATH),
                    connection_binding(operation.upload_url, operation.api_key),
                )
                blocker_key = legacy_revoke_blocker_key(blockers)
                if blocker_key:
                    raise RuntimeError(tr(current_language(), blocker_key))
                response = revoke_upload_key(
                    operation.upload_url, operation.api_key,
                    before_request=checkpoint_request,
                )
                if response.get('ok') is not True or response.get('action') != 'revoke':
                    raise RuntimeError('Server revocation is unconfirmed.')
                operation.confirm_server_revocation()
                self._revocation_operation = operation
                self.events.put({
                    'kind': 'api_key_revoked', 'payload': {'operation': operation},
                })
            finally:
                pipeline.release()

        def wait_for_capture(
            cancelled: threading.Event, deadline: float,
        ) -> None:
            """Drain exact Watcher plans or verify the explicit idle-key case.

            Args:
                cancelled (threading.Event): Finalizer's cancellation fence.
                deadline (float): Shared monotonic drain deadline.
            Returns:
                None: No unowned Watcher plan or writer remains before revoke.
            Raises:
                InterruptedError: The operation was cancelled before revocation.
                RuntimeError: Idle state or pending ownership changed.
                TimeoutError: Existing capture writers did not finish in time.
            """
            nonlocal capture_drained
            if plans and not capture_drained:
                if startup_candidate is not None:
                    self._wait_for_drain(
                        plans[0], worker, cancelled, deadline,
                        await_uncertain_review=True,
                    )
                else:
                    self._wait_for_queues(
                        plans, worker, config, port, target, cancelled, deadline,
                    )
                capture_drained = True
                return
            if cancelled.is_set():
                raise InterruptedError('API-key revocation was cancelled.')
            while self.worker is not None and self.worker.is_alive():
                if cancelled.is_set():
                    raise InterruptedError('API-key revocation was cancelled.')
                if time.monotonic() >= deadline:
                    raise TimeoutError('Watcher work is still finishing.')
                cancelled.wait(CAPTURE_DRAIN_POLL_SECONDS)
            if pending_sessions(self.root, binding):
                raise RuntimeError('New Watcher work appeared before API-key revocation.')

        operation = FinalizationWorker(
            plans, url, key,
            wait_for_capture,
            submit_revoke if revoke else lambda: None, revoke,
            emit=self.emit, linked_target=target if remote else None,
            gui_admission=(self.owner, port) if (remote or revoke) and target is None else None,
            require_gui_admission=(remote or revoke) and target is None,
            config_generation=config._snapshot_token if revoke else None,
        )
        operation_box['operation'] = operation
        self.finalizer = operation
        if revoke:
            self._revocation_operation = operation
        operation.start()
        return True

    def complete_legacy_revocation(self, operation: FinalizationWorker) -> bool:
        """Persist only this operation's positively confirmed key revocation.

        Args:
            operation (FinalizationWorker): Exact finalizer carried by its event.
        Returns:
            bool: True only after atomic config cleanup; False while retryable or refused.
        """
        if (operation is not self._revocation_operation
                or operation is not self.finalizer or operation.is_alive()
                or not operation.server_revocation_confirmed
                or self.persist_revoked_config is None):
            return False
        work: CoordinatedWork | None = None
        try:
            work = operation.revocation_work()
            work.checkpoint()
            config = self.saved()
            if (operation.config_generation is None
                    or operation.config_generation is not config._snapshot_token
                    or operation.api_key != config.api_key.strip()
                    or operation.upload_url != normalize_upload_url(config.gallery_url)
                    or self.owner.view().state not in LEGACY_UPLOAD_STATES):
                raise ValueError('Captured revocation configuration changed.')
            cleared = self.persist_revoked_config(replace(config, api_key=''), work)
            if cleared.api_key != '':
                raise RuntimeError('Saved API-key cleanup could not be verified.')
        except Exception:
            retryable = False
            if work is not None:
                try:
                    work.checkpoint()
                    retryable = True
                except RuntimeError:
                    pass
            operation.confirm_local_cleanup(
                'Server revocation confirmed; local key cleanup needs review.',
                retryable=retryable,
            )
            self.emit('error', gettext_noop(
                'Server revocation confirmed; local key cleanup needs review.',
            ))
            return False
        self._revocation_operation = None
        operation.confirm_local_cleanup()
        self.emit('success', gettext_noop(
            'API key revoked and removed from local configuration.',
        ))
        return True

    def abandon_capture(self) -> bool:
        """Stop the verified capture and retain all files before local closure.

        Returns:
            bool: True after durable abandonment and any atomic key cleanup; False
                when terminal work is saved but configuration cleanup needs retry.
        Raises:
            ValueError: Mode, accepted imports, or exact plan cannot be verified.
            RuntimeError: Existing finalization or another writer prevents closure.
            OSError: The queue and flight terminal markers cannot be persisted.
        """
        if self._abandon_config is not None:
            return self.complete_legacy_abandon()
        state = self.snapshot()
        if (state.finishing or state.revocation_cleanup_pending or self._context_starting
                or (self._context_cleanup is not None and self._context_cleanup.is_alive())):
            raise RuntimeError('Wait for the current operation to finish.')
        mode = self.owner.view()
        record = mode.record
        linked = bool(record is not None and record.mode == 'linked')
        config = None
        if linked:
            if (record is None or record.issuer is None
                    or record.account_id is None or record.gallery_id is None):
                raise ValueError('The saved upload connection could not be verified.')
            binding = linked_target_binding(record.issuer, record.account_id, record.gallery_id)
        else:
            if mode.state not in LEGACY_UPLOAD_STATES or self.persist_abandoned_config is None:
                raise ValueError('Local API-key abandonment requires the saved key connection.')
            config = self.saved()
            url = normalize_upload_url(config.gallery_url)
            key = config.api_key.strip()
            if not url or not key:
                raise ValueError('A saved API-key connection is required.')
            binding = connection_binding(url, key)
        lease = self._workspace()
        plans = pending_sessions(self.root, binding)
        pending_cohort = tuple(plans)
        worker = self.worker
        recorder = self.recorder
        retry_path = self._linked_abandon_session_path if linked else None
        live_recorder = recorder is not None and recorder.is_alive()
        live_worker = worker is not None and worker.is_alive()
        active_directory: Path | None = None
        if linked:
            if live_recorder and recorder is not None:
                active_directory = recorder.directory.resolve(strict=True)
            if live_worker and worker is not None:
                if (worker._queue is None or worker._queue.binding != binding
                        or worker.drain_manifest is None):
                    raise ValueError('The active linked flight could not be verified.')
                worker_directory = worker.drain_manifest.parent.resolve(strict=True)
                if active_directory is not None and active_directory != worker_directory:
                    raise ValueError('The active linked flight could not be verified.')
                active_directory = worker_directory
        if linked and retry_path is None and active_directory is not None:
            active_plans = [
                plan for plan in plans
                if plan.directory.resolve(strict=True) == active_directory
            ]
            if len(active_plans) != 1:
                raise ValueError('The active linked flight could not be verified.')
            plans = active_plans
            retry_path = active_directory
            self._linked_abandon_session_path = retry_path
        elif retry_path is not None:
            resolved_retry_path = retry_path.resolve(strict=True)
            if (retry_path.is_symlink()
                    or resolved_retry_path.parent != self.root.resolve(strict=True)):
                raise ValueError('The linked flight closure could not be verified.')
            if active_directory is not None and active_directory != resolved_retry_path:
                raise ValueError('The active linked flight changed during closure.')
            plans = [
                plan for plan in plans
                if plan.directory.resolve(strict=True) == resolved_retry_path
            ]
            if not plans:
                completed = SessionPlan.load(retry_path)
                if (completed.binding != binding or not completed.completed
                        or not completed.abandoned):
                    raise ValueError('The linked flight closure could not be verified.')
        if not plans and retry_path is None:
            raise ValueError('No unambiguous pending Watcher session is available.')
        if not linked and worker is not None and worker.is_alive():
            if (worker._queue is None or worker._queue.binding != binding
                    or worker.drain_manifest is None
                    or not any(worker.drain_manifest.parent == plan.directory for plan in plans)):
                raise ValueError('Pending photographs belong to another gallery connection.')
        if any(active is not None and active.is_alive()
               for active in (worker, recorder, self.utc)):
            self.interrupt()
            deadline = time.monotonic() + FINALIZATION_DRAIN_SECONDS
            while any(
                active is not None and active.is_alive()
                for active in (self.worker, self.recorder, self.utc)
            ):
                if time.monotonic() >= deadline:
                    raise TimeoutError('Workers are still stopping; local key retained.')
                time.sleep(CAPTURE_DRAIN_POLL_SECONDS)
        if self.restart_record is not None:
            record = self.restart_record
            if (not any(record.session_id == plan.session_id for plan in plans)
                    or WatcherContinuation.load(lease) != record
                    or self.restart_ordinary
                    and WatcherContinuation.load(lease, ordinary_restart=True) != record):
                raise ValueError('The restart checkpoint could not be verified.')
            cancelled = replace(record, phase='cancelled')
            cancelled.save(lease)
            if self.restart_ordinary:
                cancelled.save(lease, ordinary_restart=True)
            self.restart_record = None
            self.restart_saved = False
        cutoff = time.time()
        for plan in plans:
            persist_retained_capture_closure(
                watcher_state.CONFIG_DIR, lease, plan, linked, cutoff, lambda _step: None,
            )
        self._linked_abandon_session_path = None
        self.worker, self.recorder, self.finalizer = None, None, None
        self.capture_closed = True
        closed_ids = {plan.session_id for plan in plans}
        self.more_retained = any(
            plan.session_id not in closed_ids for plan in pending_cohort
        )
        self._context_cleanup_due = linked
        if config is None:
            self.emit('success', tr(current_language(), 'flight_abandoned'))
            return True
        self._abandon_config = config
        return self.complete_legacy_abandon()

    def complete_legacy_abandon(self) -> bool:
        """Remove only the captured key after its plan is durably abandoned.

        Returns:
            bool: True after the exact local-only cleanup is verified; False
                retains the captured config for a safe retry.
        """
        config = self._abandon_config
        if config is None or self.persist_abandoned_config is None:
            return False
        if self.snapshot().finishing:
            return False
        try:
            current = self.saved()
            binding = connection_binding(
                normalize_upload_url(config.gallery_url), config.api_key.strip(),
            )
            if (self.owner.view().state not in LEGACY_UPLOAD_STATES
                    or current._snapshot_token is not config._snapshot_token
                    or current.api_key.strip() != config.api_key.strip()
                    or normalize_upload_url(current.gallery_url)
                    != normalize_upload_url(config.gallery_url)):
                raise ValueError('Saved connection changed after flight abandonment.')
            pipeline = UploadPipelineLease(watcher_state.CONFIG_DIR)
            try:
                pipeline.acquire()
            except LinkingError:
                self.emit(
                    'error', tr(current_language(), 'legacy_revoke_pipeline_busy'),
                )
                return False
            try:
                current = self.saved()
                if (current._snapshot_token is not config._snapshot_token
                        or current.api_key.strip() != config.api_key.strip()
                        or normalize_upload_url(current.gallery_url)
                        != normalize_upload_url(config.gallery_url)):
                    raise ValueError(
                        'Saved connection changed after flight abandonment.',
                    )
                blockers = ImportBindings(self.root).legacy_revoke_blockers(
                    JobStateStore(watcher_state.STATE_PATH), binding,
                )
                blocker_key = legacy_revoke_blocker_key(blockers)
                if blocker_key:
                    self.emit('error', tr(current_language(), blocker_key))
                    return False
                cleared = self.persist_abandoned_config(
                    replace(current, api_key=''), binding,
                )
            finally:
                pipeline.release()
            if cleared.api_key != '':
                raise RuntimeError('Saved API-key cleanup could not be verified.')
        except Exception:
            self.emit(
                'error', recovery_text(current_language(), 'watch_recovery_close_failed'),
            )
            return False
        self._abandon_config = None
        self.emit('success', tr(current_language(), 'flight_abandoned'))
        return True

    def _wait_for_queues(
        self, plans: list[SessionPlan], first: WatcherThread | None,
        config: watcher_state.WatcherConfig, port: ModeConfigPort, target: LinkedUploadTarget | None,
        cancelled: threading.Event, deadline: float,
    ) -> None:
        """Drain each exact original session in stable order before reporting.

        Args:
            plans (list[SessionPlan]): Original binding-matched sessions in order.
            first (WatcherThread | None): The started first queue, when work remains.
            config (WatcherConfig): Immutable Watcher settings for any later queue.
            port (ModeConfigPort): Verified saved configuration admission.
            target (LinkedUploadTarget | None): Original delegated target or legacy mode.
            cancelled (threading.Event): Exact finalization cancellation fence.
            deadline (float): Shared absolute deadline covering the whole drain.
        Returns:
            None: Every present photo journal reached its original terminal boundary.
        """
        self._wait_for_drain(plans[0], first, cancelled, deadline)
        for plan in plans[1:]:
            with self._worker_transition:
                if cancelled.is_set() or time.monotonic() >= deadline:
                    raise InterruptedError('Pending work is retained.')
                worker = watcher_worker.create_resumed_watch_worker(
                    plan.directory, config, self.events, (self.owner, port), target,
                    continue_retained=True,
                )
                self.worker = worker
            self._wait_for_drain(plan, worker, cancelled, deadline)

    def _wait_for_drain(
        self, plan: SessionPlan, worker: WatcherThread | None,
        cancelled: threading.Event, deadline: float, *,
        await_uncertain_review: bool = False,
    ) -> None:
        """Verify the accepted cutoff before allowing dependent report delivery.

        Args:
            plan (SessionPlan): Exact durable session selected by Finish.
            worker (WatcherThread | None): Current or restored photograph owner.
            cancelled (threading.Event): Finalizer's explicit cancellation gate.
            deadline (float): Existing monotonic graceful drain deadline.
            await_uncertain_review (bool): Keep an exact startup Finish alive
                within its existing deadline while Review can resolve its head.
        Returns:
            None: Recorder and the original photo queue reached their drain
                boundary. UTC synchronization is independently stopped but is
                not a photo/report writer.
        """
        recorder = self.recorder
        report_recorder_required = (
            plan.reports_enabled and not plan.abandoned
            and recorder is not None
            and Path(recorder.directory) == plan.directory
        )
        while ((recorder is not None and report_recorder_required
                and recorder.is_alive())
               or (worker is not None and worker.is_alive())):
            if cancelled.is_set():
                raise InterruptedError('Pending work is retained.')
            if worker is not None and worker._queue is not None:
                # In-memory witness only; the terminal cutoff is read from disk below.
                head = worker._queue.head()
                if head is not None and (
                    (head.state == 'uncertain' and not await_uncertain_review)
                    or head.state in ('blocked', 'auth_required')
                    or (head.state == 'retry_wait' and head.phase == 'source')
                ):
                    raise RuntimeError('Review pending upload')
            if time.monotonic() >= deadline:
                raise TimeoutError('Pending work is retained.')
            cancelled.wait(CAPTURE_DRAIN_POLL_SECONDS)
        if report_recorder_required and recorder is not None:
            verify_checkpoint = getattr(
                recorder, 'verify_terminal_checkpoint', None,
            )
            if not callable(verify_checkpoint) or not verify_checkpoint():
                raise RuntimeError(
                    'Flight recorder checkpoint is not terminal; reports are retained.'
                )
        path = plan.directory / 'watch-drain.json'
        if not path.exists() and worker is None:
            return
        row = WatchQueueStore.read_journal(path)
        if (row.get('binding') != plan.binding or row.get('frozen') is not True
                or not row.get('cutoff') or row.get('pending') != []
                or row.get('schema_version') == 2 and row.get('completed') is not True):
            raise RuntimeError('The captured Watcher queue is missing; recovery is required.')

    def interrupt(self) -> None:
        """Retain the current queue and stop the recorder and UTC acquisition.

        Returns:
            None: Admits cutoff publication off this command lane and leaves
                live HTTP under the original worker until it exits.
        """
        if self.finalizer is not None and self.finalizer.is_alive():
            self.finalizer.cancel.set()
        publisher_started = True
        with self._worker_transition:
            worker = self.worker
            if worker is not None and worker.is_alive():
                if not watcher_worker.watch_recovery_owner_held(worker):
                    raise RuntimeError('Wait for the current operation to finish.')
                publisher_started = worker.start_retained_stop_publication()
        self.utc.stop()
        if self.recorder is not None:
            self.recorder.stop()
        if not publisher_started:
            self.emit(
                'warning',
                gettext_noop('Pending uploads could not be retained safely.'),
            )

    def lifecycle_snapshot(self) -> WatcherLifecycleSnapshot | None:
        """Read the current Watcher owner state without touching its journal.

        Returns:
            WatcherLifecycleSnapshot | None: Current publication, transport
                and lease-release state, or None without a Watcher worker.
        """
        worker = self.worker
        return worker.lifecycle_snapshot() if worker is not None else None

    def force_finish(self) -> bool:
        """Terminalize the admitted Finish cohort while its writer keeps ownership.

        Returns:
            bool: True after queue and plan terminal markers read back.
        Raises:
            ValueError: The operation, plan or live worker identity is ambiguous.
            RuntimeError: The request is already beyond its safe Finish barrier.
            OSError: Terminal queue or plan state cannot be durably published.
        """
        operation = self.finalizer
        if operation is None:
            raise ValueError('There is no active Finish operation to release.')
        if self._revocation_operation is not None and self._revocation_operation.server_revocation_confirmed:
            raise RuntimeError('Confirmed key cleanup must finish before Force Finish.')
        if self._abandon_config is not None:
            raise RuntimeError('Local key cleanup must finish before Force Finish.')
        if self._linked_abandon_session_path is not None:
            raise RuntimeError('Retry flight abandonment before Force Finish.')
        if self._context_cleanup_failed:
            raise RuntimeError('Watcher access cleanup must finish before Force Finish.')
        plans = {plan.directory.resolve(): plan for plan in operation.plans}
        lease = self._workspace()
        mode = self.owner.view()
        linked = bool(mode.record is not None and mode.record.mode == 'linked')
        if linked:
            record = mode.record
            if (record is None or record.issuer is None
                    or record.account_id is None or record.gallery_id is None):
                raise ValueError('Force Finish target identity is unavailable.')
            binding = linked_target_binding(
                record.issuer, record.account_id, record.gallery_id,
            )
        elif mode.state in LEGACY_UPLOAD_STATES:
            config = self.saved()
            binding = connection_binding(
                normalize_upload_url(config.gallery_url), config.api_key.strip(),
            )
        else:
            raise ValueError('Force Finish upload mode is unavailable.')
        pending = {plan.directory.resolve(): plan for plan in pending_sessions(self.root, binding)}
        if (not plans or len(plans) != len(operation.plans) or plans != pending
                or any(path != lease.root.resolve() / plan.session_id
                       for path, plan in plans.items())):
            raise ValueError('Force Finish pending-work identity changed.')
        cutoff = 0.0
        queue_store = None
        active_path = None
        pipeline = None
        target_lease = None
        admitted_worker = None
        publication_error = ''
        with self._worker_transition:
            worker = self.worker
            live_worker = worker if worker is not None and worker.is_alive() else None
            if live_worker is None:
                if not operation.cancel_drain_for_terminal_retention():
                    raise RuntimeError('Force Finish is available only during the capture drain.')
            else:
                manifest = live_worker.drain_manifest
                active_path = manifest.parent.resolve() if manifest is not None else None
                queue_store = live_worker._queue
                if (active_path not in plans or queue_store is None
                        or queue_store.binding != binding):
                    raise ValueError('Force Finish worker ownership changed.')
                pipeline = live_worker._pipeline_lease
                target_lease = live_worker._linked_lease
                if linked and (
                    target_lease is None or target_lease._binding != binding
                ):
                    raise RuntimeError('The live linked-target lease is unavailable.')
                admission = live_worker.begin_force_finish_publication(
                    id(operation), operation.cancel_drain_for_terminal_retention,
                )
                if admission == 'worker_unavailable':
                    raise RuntimeError(
                        'Watcher lease release or another publication already started.'
                    )
                if admission == 'finalizer_unavailable':
                    raise RuntimeError('Force Finish is available only during the capture drain.')
                admitted_worker = live_worker
            cutoff = float(getattr(operation, '_force_finish_cutoff', 0.0) or 0.0)
            if cutoff <= 0:
                cutoff = time.time()
            operation._force_finish_cutoff = cutoff
        try:
            self.utc.stop()
            if live_worker is not None:
                native_pipeline = getattr(pipeline, '_native', None)
                if native_pipeline is None:
                    raise RuntimeError('The live upload pipeline lease is unavailable.')
                native_pipeline.verify()
                native_target = getattr(target_lease, '_native', None)
                if linked and native_target is None:
                    raise RuntimeError('The live linked-target lease is unavailable.')
                if native_target is not None:
                    native_target.verify()
            if live_worker is not None and queue_store is not None:
                lease.verify()
                queue_store.force_finish(cutoff)
                manifest = live_worker.drain_manifest
                if manifest is None:
                    raise OSError('Force-finished queue manifest is unavailable.')
                queue_row = WatchQueueStore.read_journal(manifest)
                force_finished = queue_row.get('force_finished') is True
                already_completed = (
                    queue_row.get('completed') is True
                    and queue_row.get('pending') == []
                    and not force_finished
                )
                force_finish_readback = (
                    force_finished
                    and queue_row.get('force_finished_at') == cutoff
                    and queue_row.get('completed') is False
                )
                if (queue_row.get('binding') != binding
                        or queue_row.get('frozen') is not True
                        or not queue_row.get('cutoff')
                        or not (already_completed or force_finish_readback)):
                    raise OSError('Force-finished queue marker did not read back.')
                live_worker.mark_force_finish_durable()
            recorder = self.recorder
            if recorder is not None and recorder.is_alive():
                recorder.stop()
                recorder.join(timeout=FINALIZATION_DRAIN_SECONDS)
                if recorder.is_alive():
                    raise TimeoutError('Flight recorder still owns the captured plan.')
            for path, plan in plans.items():
                if path == active_path and queue_store is not None:
                    plan.persist_abandoned(lease)
                else:
                    persist_retained_capture_closure(
                        watcher_state.CONFIG_DIR, lease, plan, linked, cutoff, lambda _step: None,
                        active_pipeline=pipeline, active_target=target_lease,
                    )
        except Exception as exc:
            publication_error = type(exc).__name__
            raise
        finally:
            if admitted_worker is not None:
                admitted_worker.complete_force_finish_publication(publication_error)
        self.capture_closed = True
        self.more_retained = False
        self._context_cleanup_due = True
        if live_worker is not None:
            live_worker._diagnostic_phase = 'force_finished'
            live_worker.stop()
        pending_transport = bool(
            worker is not None and (
                worker._transport_active.is_set()
                or worker._pending_transport is not None
                and not worker._pending_transport.is_set()
            )
        )
        message_key = (
            'force_finish_transport_active' if pending_transport else 'force_finish_saved'
        )
        self.emit('success', recovery_text(current_language(), message_key))
        return True

    def recover(self) -> None:
        """Admit only the exact previous queue and hold every pending transfer.

        Returns:
            None: Starts review-only recovery, leaving decisions to the operator.
        """
        if self.worker is not None and self.worker.is_alive():
            return
        self._workspace()
        config, port, target, binding = self._connection()
        plans = pending_sessions(self.root, binding)
        if not plans:
            raise ValueError('No unambiguous pending Watcher session is available.')
        self.finalizer = None
        self.worker = watcher_worker.create_resumed_watch_worker(
            plans[0].directory, config, self.events, (self.owner, port), target,
            review_only=True,
        )

    def close_retained(self) -> None:
        """Close the exact inactive original session with retained local evidence.

        Returns:
            None: The same shared terminal journal and plan markers read back.
        """
        if self.snapshot().alive:
            raise RuntimeError('Wait for the current operation to finish.')
        lease = self._workspace()
        mode = self.owner.view()
        linked = mode.record is not None and mode.record.mode == 'linked'
        if linked:
            record = mode.record
            assert record is not None and record.issuer is not None
            assert record.account_id is not None and record.gallery_id is not None
            binding = linked_target_binding(record.issuer, record.account_id, record.gallery_id)
        elif mode.state in LEGACY_UPLOAD_STATES:
            config = self.saved()
            binding = connection_binding(normalize_upload_url(config.gallery_url), config.api_key)
        else:
            raise ValueError('The saved upload connection could not be verified.')
        plans = pending_sessions(self.root, binding)
        if not plans:
            raise ValueError('No unambiguous pending Watcher session is available.')
        if self.restart_record is not None:
            record = self.restart_record
            if (record.session_id != plans[0].session_id or WatcherContinuation.load(lease) != record
                    or self.restart_ordinary and WatcherContinuation.load(lease, ordinary_restart=True) != record):
                raise ValueError('The restart checkpoint could not be verified. Review pending uploads.')
            cancelled = replace(record, phase='cancelled')
            cancelled.save(lease)
            if self.restart_ordinary:
                cancelled.save(lease, ordinary_restart=True)
            self.restart_record = None
            self.restart_saved = False
        persist_retained_capture_closure(watcher_state.CONFIG_DIR, lease, plans[0], linked, time.time(), lambda _step: None)
        self.worker, self.recorder, self.finalizer = None, None, None
        self.capture_closed = True
        self.more_retained = len(plans) > 1
        self._context_cleanup_due = not self.more_retained

    def reset_watcher(self) -> None:
        """Reset only Watcher under its durable intent and writer barriers.

        Returns:
            None: The original factory defaults read back after owned cleanup.
        """
        self.reset_completed = False
        lease = self._workspace()
        values = watcher_state.WatcherConfig().to_dict()
        profile = WatcherProfile(True, '', {key: values[key] for key in WATCHER_PREFERENCE_TYPES})
        profile.save(lease)
        self.utc_preference.reset()
        if self.finalizer is not None:
            self.finalizer.cancel.set()
        with self._worker_transition:
            worker = self.worker
            if worker is not None and worker.is_alive():
                worker.request_factory_reset_stop()
        self.utc.stop()
        if self.recorder is not None:
            self.recorder.stop()
        deadline = time.monotonic() + UPDATE_CHECKPOINT_TIMEOUT_SECONDS
        owners = tuple(dict.fromkeys(
            owner for owner in (
                self.worker, self.recorder, self.finalizer,
                self._revocation_operation, self.utc,
            ) if owner is not None
        ))
        for owner in owners:
            if owner.is_alive():
                owner.join(timeout=max(0.0, deadline - time.monotonic()))
        if any(owner.is_alive() for owner in owners):
            raise TimeoutError('Watcher reset is waiting for a physical owner to stop.')
        once = WorkspaceLease(watcher_state.CONFIG_DIR, lock_name=WATCHER_ONCE_LOCK)
        try:
            discard_once_queues(watcher_state.CONFIG_DIR)
        finally:
            once.release()
        discard_capture_queues(lease)
        discard_capture_admission_markers(watcher_state.CONFIG_DIR)
        replace(profile, pending=False).save(lease)
        self.worker, self.recorder, self.finalizer = None, None, None
        self._revocation_operation = None
        self._abandon_config = None
        self._linked_abandon_session_path = None
        self.active_dispatch = None
        self.restart_record = None
        self.restart_saved = False
        self.capture_closed = False
        self.more_retained = False
        self.reset_completed = True
        self._context_cleanup_failed = False
        self._context_cleanup_due = True
        self.emit('success', gettext_noop('Watcher reset complete. Choose a connection and folder to start.'))

    def checkpoint_restart(self) -> None:
        """Save ordinary restart consent after the current writers finish pausing.

        Returns:
            None: No live recorder or transfer remains after the marker pair verifies.
        """
        self._pause_for_continuation(runtime.APP_VERSION, uuid.uuid4().hex, ordinary=True)

    def checkpoint_update(self, ticket: Path) -> None:
        """Pause capture and bind its exact prepared installed-helper ticket.

        Args:
            ticket (Path): Fresh verified update ticket created by the native helper.
        Returns:
            None: The helper may proceed after capture and ticket both read back.
        """
        selected = update_helper.load_ticket(ticket)
        self._pause_for_continuation(selected.target_version, selected.session_id, ordinary=False)
        update_helper.bind_capture_resume(ticket, True)

    def _pause_for_continuation(self, version: str, nonce: str, *, ordinary: bool) -> None:
        """Wait for writer quiescence before publishing a verified checkpoint.

        Args:
            version (str): Same version for restart or exact installer target version.
            nonce (str): Existing restart consent or verified helper session ID.
            ordinary (bool): Publish matching ordinary restart evidence when true.
        Returns:
            None: The exact unfrozen capture and its one-use marker are ready.
        """
        worker = self.worker
        if worker is None or not self.snapshot().can_checkpoint or worker.drain_manifest is None:
            raise ValueError('The current Watcher must finish preparation or recovery first.')
        lease = self._workspace()
        _config, _port, target, binding = self._connection()
        plans = pending_sessions(self.root, binding)
        if len(plans) != 1 or plans[0].directory != worker.drain_manifest.parent:
            raise ValueError('The current Watcher session could not be verified.')
        record = WatcherContinuation(
            plans[0].session_id, binding, WatcherContinuation.profile_digest(lease.root),
            runtime.APP_VERSION, version, '', 'linked' if target is not None else 'legacy',
            target is not None and target.watch_key is not None, time.time(), 'preparing',
            approved_scope=target.session.approved_scope() if target is not None else '',
        )
        record.save(lease)
        worker.request_update_pause()
        self.utc.stop()
        if self.recorder is not None:
            self.recorder.stop()
        try:
            self._join_capture_writers()
            verify_unfrozen_capture(lease, record)
            if target is not None and (worker.state is None or worker.state.has_unresolved_upload()):
                raise ValueError('An upload is unconfirmed; update postponed.')
            self._close_contextual_access()
            prepared = replace(record, update_session=nonce, phase='prepared')
            prepared.save(lease)
            if ordinary:
                prepared.save(lease, ordinary_restart=True)
            self.restart_record = prepared
            self.restart_saved = ordinary
            self.restart_ordinary = ordinary
        except (OSError, RuntimeError, ValueError):
            self.more_retained = True
            # A refused checkpoint must leave the same unfrozen originals
            # available for explicit review rather than imply a safe restart.
            current = WatcherContinuation.load(lease)
            if (current is not None and current.session_id == record.session_id
                    and current.binding == record.binding and current.created == record.created):
                cancelled = replace(current, update_session=current.update_session or uuid.uuid4().hex, phase='cancelled')
                cancelled.save(lease)
                if ordinary:
                    cancelled.save(lease, ordinary_restart=True)
            raise

    def _join_capture_writers(self) -> None:
        """Wait under the existing checkpoint budget for actual writer termination.

        Returns:
            None: Watcher, recorder, UTC and finalization have released all work.
        Raises:
            TimeoutError: An admitted writer still owns its operation.
        """
        deadline = time.monotonic() + UPDATE_CHECKPOINT_TIMEOUT_SECONDS
        for active in (self.worker, self.recorder, self.utc, self.finalizer):
            if active is not None and active.is_alive():
                active.join(timeout=max(0.0, deadline - time.monotonic()))
        if self.snapshot().alive:
            raise TimeoutError('Current work is still finishing; update postponed.')

    def resume_checkpoint(self) -> None:
        """Resume the original recording after verifying the one-use restart consent.

        Returns:
            None: Reopens the exact original source boundary and recorder identity.
        """
        record = self.restart_record
        if record is None or self.snapshot().alive:
            raise ValueError('The saved Watcher checkpoint could not be verified. Review pending uploads.')
        lease = self._workspace()
        ordinary = self.restart_ordinary
        if (WatcherContinuation.load(lease) != record
                or ordinary and WatcherContinuation.load(lease, ordinary_restart=True) != record):
            raise ValueError('The restart checkpoint could not be verified. Review pending uploads.')
        plan, queue_owner = verify_unfrozen_capture(lease, record)
        if record.contextual and self.contextual_target is not None:
            self._close_contextual_access()
        if record.mode == 'linked' and self.target() is None and self.reconnect is not None:
            self.reconnect()
        config, port, target, binding = self._connection()
        if (binding != record.binding or (target is None) != (record.mode == 'legacy')
                or target is not None and target.session.approved_scope() != record.approved_scope):
            raise ValueError('The original upload target changed. Select it before resuming.')
        claimed = replace(record, phase='claimed')
        if ordinary:
            claimed.save(lease, ordinary_restart=True)
        claimed.save(lease)
        self.restart_record = claimed
        worker = None
        recorder = None
        consumed = replace(claimed, phase='consumed')
        try:
            if record.contextual and target is not None:
                key = target.session.open_watch_key(target.gallery_id)
                try:
                    target = replace(target, watch_key=key)
                except (RuntimeError, ValueError):
                    target.session.close_watch_key(target.gallery_id, key)
                    raise
                self.contextual_target = target
                self._contextual_target_generation += 1
            worker = WatcherThread(
                config, self.events, target, gui_admission=(self.owner, port),
                watch_folder_override=queue_owner.folder, watch_recursive_override=queue_owner.recursive,
            )
            worker.configure_drain(plan.directory, (), resume=True, continuation=True)
            worker._continuation_ready = threading.Event()
            identity = (target.issuer + ' #' + str(target.gallery_id)
                        if target is not None else normalize_upload_url(config.gallery_url))
            recorder = FlightRecorder.from_session(plan.directory, identity, config.simconnect_dll_path, self.emit)
            if self._flight_telemetry is not None:
                recorder.bind_telemetry(self._flight_telemetry)
            if not FlightPreferences.load(lease.root).recording:
                recorder.pause()
            self.active_dispatch = load_dispatch(plan.directory)
            self._overlay_dispatch_session = plan.session_id
            self.worker, self.recorder, self.finalizer = worker, recorder, None
            recorder.start()
            worker.start()
            if not worker._continuation_ready.wait(WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS):
                raise ValueError('Watcher stopped before resume was confirmed. Review pending uploads before trying again.')
            if (WatcherContinuation.load(lease) != claimed
                    or ordinary and WatcherContinuation.load(lease, ordinary_restart=True) != claimed):
                raise ValueError('The restart checkpoint could not be verified. Review pending uploads.')
            if ordinary:
                consumed.save(lease, ordinary_restart=True)
            consumed.save(lease)
            if not worker.admit_continuation():
                raise ValueError('Watcher stopped before resume was confirmed. Review pending uploads before trying again.')
        except (OSError, RuntimeError, ValueError):
            # The consumer's gate remains closed. Restore only the exact
            # marker pair owned by this attempt so consent remains retryable.
            if worker is not None:
                worker.request_update_pause()
            if recorder is not None:
                recorder.stop()
            if worker is not None and not worker.is_alive() and worker._linked_lease is not None:
                worker._linked_lease.release()
            self._context_cleanup_due = record.contextual
            if (WatcherContinuation.load(lease) in (claimed, consumed)
                    and (not ordinary or WatcherContinuation.load(
                        lease, ordinary_restart=True,
                    ) in (claimed, consumed))):
                claimed.save(lease)
                if ordinary:
                    claimed.save(lease, ordinary_restart=True)
            raise
        self.restart_record = None
        self.restart_saved = False
        self.more_retained = False
        self.refresh_utc_sync()

    def refresh(self) -> None:
        """Request a rescan from the original worker without changing the queue.

        Returns:
            None: Coalesces a rescan with existing local producer activity.
        """
        if self.worker is not None and self.worker.is_alive():
            self.worker.request_refresh()

    def set_preferences(self, preferences: FlightPreferences) -> None:
        """Save and apply Flight capture and report choices.

        Args:
            preferences (FlightPreferences): New recording, report and language
                preferences captured from the active desktop.
        Returns:
            None: Pauses or resumes the current recorder after preference save.
        """
        if self.finalizer is not None and self.finalizer.is_alive():
            raise RuntimeError('Wait for the current operation to finish.')
        lease = self._workspace()
        preferences.save(lease.root)
        recorder = self.recorder
        if recorder is not None and recorder.is_alive() and not recorder.stop_event.is_set():
            if preferences.recording:
                recorder.resume()
            else:
                recorder.pause()
            plan = SessionPlan.load(recorder.directory)
            plan.reports_enabled = preferences.reports
            plan.languages = preferences.languages
            plan.save()

    def review(self) -> CaptureReview | None:
        """Read the exact head and the shared coordinator's allowed decisions.

        Returns:
            CaptureReview | None: Original head and its decision availability.
        """
        worker = self.worker
        if worker is None or not watcher_worker.watch_recovery_owner_held(worker):
            return None
        owner = worker.recovery_coordinator
        snapshot = owner.snapshot() if owner is not None else None
        if owner is None or snapshot is None:
            return None
        try:
            preview, _digest = read_recovery_preview(snapshot)
        except (OSError, ValueError):
            preview = None
        transport_active = getattr(snapshot, 'transport_active', False)
        repairing = snapshot.recovery_intent_pending and worker.saved_decision_retry_pending()
        can_repair = (
            not transport_active
            and getattr(snapshot, 'recovery_intent_pending', False)
            and not repairing
            and owner.can_repair_interrupted_decision(snapshot)
        )
        target = worker.linked_target
        return CaptureReview(
            snapshot,
            not transport_active and owner.can_confirm_receipt(snapshot),
            not transport_active and preview is not None
            and owner.can_approve_photo_upload(snapshot), preview,
            target.title if target is not None else '',
            can_repair, repairing,
        )

    def watcher_health(self) -> WatchHealthSnapshot | None:
        """Project the current worker's cached liveness facts without I/O.

        Returns:
            WatchHealthSnapshot | None: Current bounded health view, or None
                when there is no live Watcher worker.
        """
        worker = self.worker
        if worker is None or not worker.is_alive():
            return None
        return project_watch_health(
            worker.health_snapshot(), now_monotonic=time.monotonic(),
            now_wall=time.time(),
        )

    def watcher_worker_identity(self) -> int | None:
        """Return the current live Watcher identity without touching its queue.

        Returns:
            int | None: Current worker identity, or None after worker retirement.
        """
        worker = self.worker
        return id(worker) if worker is not None and worker.is_alive() else None

    def review_remote(
        self, review: CaptureReview, cancelled: threading.Event,
    ) -> WatchRecoveryRemote | None:
        """Expose optional remote evidence for one still-current recovery view.

        Args:
            review (CaptureReview): Pinned review previously read by this view.
            cancelled (threading.Event): Cancellation owned by the review dialog.

        Returns:
            WatchRecoveryRemote | None: Authorized comparison bytes and their
                kind, or None after cancellation, rebinding or head replacement.
        """
        worker = self.worker
        if (cancelled.is_set() or worker is None
                or not watcher_worker.watch_recovery_owner_held(worker)):
            return None
        coordinator = worker.recovery_coordinator
        if coordinator is None:
            return None
        witness = review.snapshot
        current = coordinator.snapshot()
        if current is None or current.decision_token != witness.decision_token:
            return None
        result = worker.load_watch_recovery_remote(witness, cancelled)
        if (result is None or cancelled.is_set() or self.worker is not worker
                or not watcher_worker.watch_recovery_owner_held(worker)):
            return None
        current = coordinator.snapshot()
        if current is None or current.decision_token != witness.decision_token:
            return None
        return result

    def dispatch_identity(self) -> str:
        """Read the exact shared SimBrief identity without fetching a plan.

        Returns:
            str: Remembered successful identity or an empty initial form.
        """
        if self._flight_telemetry is not None:
            return live_dispatch_identity(self.root.parent)
        try:
            value = read_document(self.root / 'simbrief-account.json').get('identity')
        except ValueError:
            return ''
        return value if isinstance(value, str) else ''

    def load_dispatch(self, identity: str) -> str:
        """Fetch and attach a plan to the originally selected capture.

        Args:
            identity (str): Explicit SimBrief pilot ID or username.
        Returns:
            str: Local route caption after saving or staging the exact plan.
        """
        captured_recorder = self.recorder
        recorder_was_alive = bool(
            captured_recorder is not None and captured_recorder.is_alive()
        )
        recorder = captured_recorder if recorder_was_alive else None
        finalizer = self.finalizer
        finalizer_was_alive = bool(finalizer is not None and finalizer.is_alive())
        telemetry = self._flight_telemetry
        if recorder_was_alive or telemetry is None:
            self._workspace()
        request = telemetry.begin_dispatch() if telemetry is not None else None
        try:
            plan = fetch_dispatch(identity)
            with self._dispatch_lock:
                current_recorder = self.recorder
                current_finalizer = self.finalizer
                if (current_recorder is not captured_recorder
                        or bool(current_recorder and current_recorder.is_alive()) != recorder_was_alive
                        or current_finalizer is not finalizer
                        or bool(current_finalizer and current_finalizer.is_alive()) != finalizer_was_alive):
                    raise ValueError('Watcher capture changed while SimBrief was loading.')
                if finalizer_was_alive or (recorder is not None and recorder.stop_event.is_set()):
                    raise ValueError('Wait for the current operation to finish.')
                if telemetry is not None and request is not None:
                    telemetry.finish_dispatch(request, plan)
                if recorder is None:
                    self.dispatch = plan
                else:
                    recorder.set_dispatch(plan)
                    self.active_dispatch = plan
                if telemetry is not None:
                    remember_live_dispatch_identity(self.root.parent, identity)
                else:
                    atomic_write_json(self.root / 'simbrief-account.json', {'identity': identity.strip()})
        except (OSError, RuntimeError, ValueError):
            if telemetry is not None and request is not None:
                telemetry.fail_dispatch(request)
            raise
        if recorder is None and telemetry is not None:
            return f'{plan.origin} → {plan.destination}'
        return self._dispatch_route(plan)

    def load_saved_dispatch(self, session: Path, identity: str) -> str:
        """Fetch and attach a SimBrief plan to one stopped saved session.

        Args:
            session (Path): Exact selected historical flight directory.
            identity (str): Explicit SimBrief pilot ID or username.
        Returns:
            str: Accepted route caption after the guarded local attachment.
        Raises:
            OSError: Provider or local persistence failed.
            RuntimeError: A finalizer or other workspace owner is active.
            ValueError: The selected session or identity is no longer valid.
        """
        lease = self._workspace()
        recorder = self.recorder
        active_session = (
            recorder.directory if recorder is not None and recorder.is_alive() else None
        )
        finalizer_active = self.finalizer is not None and self.finalizer.is_alive()
        target = capture_saved_dispatch_target(
            self.root, lease, session, active_session, finalizer_active,
        )
        plan = fetch_dispatch(identity)
        current_recorder = self.recorder
        if current_recorder is not recorder:
            raise ValueError('Watcher capture changed while SimBrief was loading.')
        current_session = (
            current_recorder.directory
            if current_recorder is not None and current_recorder.is_alive() else None
        )
        current_finalizer = self.finalizer
        persist_saved_dispatch(
            self.root, lease, target, identity, plan,
            active_session=current_session,
            finalizer_active=(
                current_finalizer is not None and current_finalizer.is_alive()
            ),
        )
        return self._dispatch_route(plan)

    def clear_dispatch(self) -> None:
        """Explicitly detach the current OFP without changing existing PDFs.

        Returns:
            None: Clears the active recorder's OFP and the staged local draft.
        """
        with self._dispatch_lock:
            if self.finalizer is not None and self.finalizer.is_alive():
                raise ValueError('Wait for the current operation to finish.')
            recorder = self.recorder
            recording = recorder is not None and recorder.is_alive()
            if recording or self._flight_telemetry is None:
                self._workspace()
            if recording and recorder is not None:
                recorder.set_dispatch(None)
                self.active_dispatch = None
            if self._flight_telemetry is not None:
                self._flight_telemetry.clear_dispatch()
            self.dispatch = None

    def attach_dispatch(self, session: Path, source: Path) -> str:
        """Use the shared archived OFP reader for an exact completed recording.

        Args:
            session (Path): Selected existing flight directory under this profile.
            source (Path): Operator-selected JSON or XML OFP.
        Returns:
            str: Import success caption using the accepted planned airport pair.
        """
        self._workspace()
        if (session.parent != self.root or session.is_symlink()
                or session.resolve(strict=True).parent != self.root.resolve(strict=True)
                or read_document(session / 'session.json').get('recording_ended') is not True
                or self.recorder is not None and self.recorder.is_alive() and self.recorder.directory == session
                or self.finalizer is not None and self.finalizer.is_alive()):
            raise ValueError('Select a saved flight.')
        plan = import_dispatch(source)
        plan.save(session)
        return self._dispatch_route(plan)

    def _dispatch_route(self, plan: DispatchPlan) -> str:
        """Retain optional waypoint evidence and return the accepted route caption.

        Args:
            plan (DispatchPlan): Newly verified attached or staged provider plan.
        Returns:
            str: ICAO origin and destination for the current operation.
        """
        try:
            remember_plan(self.root, plan)
        except (OSError, sqlite3.Error):
            self.emit('warning', 'SimBrief navigation cache is unavailable.')
        return f'{plan.origin} → {plan.destination}'

    def _watched_report_target(self) -> WatchedReportTarget | None:
        """Capture the existing active upload authority for a saved report.

        Returns:
            WatchedReportTarget | None: Same live gallery and credentials as Watcher.
        """
        if self._linked_abandon_session_path is not None:
            return None
        worker = self.worker
        if (worker is None or not worker.is_alive() or not worker.initial_captured
                or worker.drain_only or worker.stop_event.is_set() or worker.drain_event.is_set()
                or worker._update_pause_requested() or worker._recovery_review_only
                or worker._force_finish_requested.is_set()):
            return None
        target = worker.linked_target
        if target is not None:
            if target.session.can_upload():
                return WatchedReportTarget(target.title or f'{target.issuer} #{target.gallery_id}', linked_target=target)
            return None
        endpoint, key = normalize_upload_url(worker.config.gallery_url), worker.config.api_key.strip()
        if not (endpoint and key and worker._gui_admission is not None):
            return None
        return WatchedReportTarget(endpoint, upload_url=endpoint, api_key=key, gui_admission=worker._gui_admission)

    def _report_capture_active(self) -> bool:
        """Refuse idle report routing while capture lifecycle work is active.

        Returns:
            bool: True while a Watcher, recorder, finalizer, UTC worker,
                contextual cleanup or connection transition could own state.
        """
        return bool(
            self._context_starting
            or self._context_cleanup_failed or self._abandon_config is not None
            or self._linked_abandon_session_path is not None
            or (self._revocation_operation is not None
                and self._revocation_operation.local_cleanup_pending)
            or any(
                worker is not None and worker.is_alive()
                for worker in (
                    self.worker, self.recorder, self.finalizer, self.utc,
                    self._context_cleanup, self._revocation_operation,
                )
            )
        )

    def _current_report_target(self) -> WatchedReportTarget | None:
        """Capture only the currently verified linked or legacy upload mode.

        Returns:
            WatchedReportTarget | None: Exact current upload authority without
                starting a connection or restoring a saved grant.
        Raises:
            ModeCoordinatorError: The current upload mode cannot be verified.
            OSError: The saved legacy connection cannot be read.
            RuntimeError: The selected linked grant is unavailable.
            ValueError: The current upload configuration is invalid.
        """
        mode = self.owner.view()
        if mode.state == 'linked_active':
            record = mode.record
            target = self.target()
            if (record is None or record.mode != 'linked' or target is None
                    or not target.session.available()
                    or not target.session.can_upload()
                    or not target.session.matches_issuer(target.issuer)
                    or record.issuer != target.issuer
                    or record.account_id != target.user_id
                    or record.gallery_id != target.gallery_id
                    or record.scope != target.session.approved_scope()
                    or target.watch_key is not None):
                return None
            return WatchedReportTarget(
                target.title or f'{target.issuer} #{target.gallery_id}',
                linked_target=target,
            )
        if mode.state in LEGACY_UPLOAD_STATES:
            config = capture_worker_config(self.saved())
            endpoint = normalize_upload_url(config.gallery_url)
            key = config.api_key.strip()
            if not endpoint or not key:
                return None
            port = self.store.mode_port(config)
            return WatchedReportTarget(
                endpoint, upload_url=endpoint, api_key=key,
                gui_admission=(self.owner, port),
            )
        return None

    def report_target(self) -> tuple[str, str] | None:
        """Project the active Watcher or verified idle destination for review.

        Returns:
            tuple[str, str] | None: Exact binding and display name, or None
                when mode evidence or active capture state is unavailable.
        """
        target = self._watched_report_target()
        if target is None and not self._report_capture_active():
            try:
                target = self._current_report_target()
            except (ModeCoordinatorError, OSError, RuntimeError, ValueError):
                return None
        return (target.binding(), target.label) if target is not None else None

    def inspect_watch_folder(
        self, cancelled: threading.Event,
    ) -> WatchFolderInspection | None:
        """Read configured Watcher options for a queue-independent summary.

        Args:
            cancelled (threading.Event): Current Qt read-lane cancellation fence.
        Returns:
            WatchFolderInspection | None: Count summary or no result after cancel.
        """
        config = self.saved()
        profile = WatcherProfile.load(self.root)
        if profile is not None:
            config = replace(config, **profile.preferences)
        if not config.watched_folder.strip():
            return WatchFolderInspection('', 0, 0, 'missing')
        return inspect_watch_folder(
            Path(config.watched_folder), watcher_state.SUPPORTED_SUFFIXES,
            config.watch_recursive, cancelled,
        )

    def delete_uploaded_after_upload(self) -> bool:
        """Read the effective source-deletion preference through its owner.

        Returns:
            bool: Current shared preference or verified Watcher-profile override.
        Raises:
            OSError: A present Watcher profile cannot be safely verified.
        """
        config = self.saved()
        profile = WatcherProfile.load(self.root)
        if profile is not None:
            config = replace(config, **profile.preferences)
        return config.delete_uploaded_files

    def prepare_report_upload(
        self, directory: Path, editions: tuple[tuple[str, str], ...], binding: str,
    ) -> tuple[FinalizationWorker, WorkspaceLease | None]:
        """Build a report-only worker under active or independent lease ownership.

        Args:
            directory (Path): Exact stopped flight selected in the catalogue.
            editions (tuple[tuple[str, str], ...]): Approved revision and language pairs.
            binding (str): Verified active destination shown to the operator.
        Returns:
            tuple[FinalizationWorker, WorkspaceLease | None]: Unstarted writer
                and its independently owned lease, or None when the active
                capture owner already retains the workspace lease.
        Raises:
            OSError: The stopped flight workspace cannot be leased or read.
            ValueError: Mode, target, session or selected edition changed.
            RuntimeError: Capture lifecycle work prevents independent admission.
        """
        active_target = self._watched_report_target()
        if active_target is not None:
            if active_target.binding() != binding:
                raise ValueError('The current Watcher destination changed.')
            plan, target = self._verified_active_report(directory, binding)
            lease = None
        else:
            if self._report_capture_active():
                raise RuntimeError('Wait for the current Watcher operation to finish.')
            target = self._current_report_target()
            if target is None or target.binding() != binding:
                raise ValueError('The selected report destination changed.')
            if self.lease is not None:
                self.lease.verify()
                self.lease.release()
                self.lease = None
            lease = WorkspaceLease(self.root)
            try:
                plan = self._verified_saved_report(directory, lease)
                current = self._current_report_target()
                if current is None or current.binding() != binding:
                    raise ValueError('The selected report destination changed.')
                target = current
            except BaseException:
                lease.release()
                raise

        try:
            revisions = {
                revision.report_id: revision
                for revision in report_revisions(directory)
            }
            chosen = {}
            for identifier, language in editions:
                revision = revisions.get(identifier)
                if revision is None or language not in revision.files:
                    raise ValueError('The selected report is unavailable.')
                subset = chosen.setdefault(identifier, replace(revision, files={}))
                subset.files[language] = revision.files[language]
            if not chosen:
                raise ValueError('The selected report is unavailable.')
            plan = replace(plan, languages=tuple(dict.fromkeys(
                language for revision in chosen.values()
                for language in revision.files
            )))
            worker = FinalizationWorker(
                [plan], '', '', lambda _cancel, _deadline: None,
                lambda: None, False, saved_revisions=tuple(chosen.values()),
                watched_target=target, emit=self.emit,
            )
            return worker, lease
        except BaseException:
            if lease is not None:
                lease.release()
            raise

    def prepare_report_creation(self, directory: Path, binding: str) -> FinalizationWorker:
        """Generate and deliver a new local edition through the active Watcher.

        Args:
            directory (Path): Exact stopped flight chosen in the native catalogue.
            binding (str): Expected verified active destination shown during approval.
        Returns:
            FinalizationWorker: Existing render-and-delivery worker with its destination.
        """
        plan, target = self._verified_active_report(directory, binding)
        if self.dispatch is not None:
            self.dispatch.save(directory)
        return create_local_report_worker(plan, watched_target=target, emit=self.emit)

    def _verified_active_report(self, directory: Path, binding: str) -> tuple[SessionPlan, WatchedReportTarget]:
        """Read the exact saved source under its already owned Watcher lease.

        Args:
            directory (Path): Selected local stopped flight under the current workspace.
            binding (str): Non-secret exact target shown to the operator.
        Returns:
            tuple[SessionPlan, WatchedReportTarget]: Validated plan and live destination.
        """
        target = self._watched_report_target()
        if target is None or target.binding() != binding or self.lease is None:
            raise ValueError('The current Watcher session could not be verified.')
        return self._verified_saved_report(directory, self.lease), target

    def _verified_saved_report(
        self, directory: Path, lease: WorkspaceLease,
    ) -> SessionPlan:
        """Verify one stopped saved session while holding its workspace lease.

        Args:
            directory (Path): Exact selected session below the flight workspace.
            lease (WorkspaceLease): Active or independently acquired workspace owner.
        Returns:
            SessionPlan: Validated immutable session plan for report-only delivery.
        Raises:
            OSError: The workspace or saved session cannot be read safely.
            ValueError: The selected path is not a confined stopped session.
        """
        lease.verify()
        if (directory.parent != self.root or directory.is_symlink()
                or directory.resolve(strict=True).parent != self.root.resolve(strict=True)
                or not _local_entry(directory / 'session.json')
                or not _local_entry(directory / 'completion.json')
                or read_document(directory / 'session.json').get('recording_ended') is not True):
            raise ValueError('Select a saved flight.')
        return SessionPlan.load(directory)

    def reconcile_workers(
        self, *, retire_context: bool = True, start_utc: bool = True,
    ) -> None:
        """Stop invalid native acquisition or reconcile eligible UTC demand.

        Args:
            retire_context (bool): No dependent report or gallery writer owns
                the stopped worker's temporary access.
            start_utc (bool): Lifecycle admission permits a pending UTC start.
        Returns:
            None: Keeps the same session available for Finish or explicit recovery.
        """
        worker = self.worker
        if worker is not None and not worker.is_alive():
            self.utc.stop()
            if self.recorder is not None and self.recorder.is_alive():
                self.recorder.stop()
            if self.finalizer is None and not self.restart_saved:
                self.more_retained = True
        elif start_utc:
            self.utc.reconcile()
        if (self.finalizer is not None and not self.finalizer.is_alive()
                and self.finalizer.snapshot().phase == 'completed' and not self.more_retained):
            self._context_cleanup_due = True
        if (retire_context and not self._context_starting
                and self.contextual_target is not None and self._context_cleanup_due
                and not self._context_cleanup_failed and not self.snapshot().alive):
            cleanup = threading.Thread(target=self._retire_contextual_access, name='QtWatcherKeyClose', daemon=True)
            self._context_cleanup = cleanup
            try:
                cleanup.start()
            except RuntimeError:
                self._context_cleanup_failed = True

    def _retire_contextual_access(self) -> None:
        """Revoke stopped Watcher authority through the original network gate.

        Returns:
            None: Keeps a visible retry when the remote response is unconfirmed.
        """
        try:
            self._close_contextual_access()
        except ValueError:
            self.emit('warning', gettext_noop('Watcher access could not be closed. Retry.'))

    def decide(self, review: CaptureReview, decision: CaptureDecision) -> None:
        """Apply one confirmed disposition or exact saved-intent retry.

        Args:
            review (CaptureReview): Latest displayed immutable decision witness.
            decision (CaptureDecision): Operator-confirmed action for this view.
        Returns:
            None: Lets the original consumer observe the resulting durable state.
        """
        worker = self.worker
        if worker is None or not watcher_worker.watch_recovery_owner_held(worker):
            raise ValueError('The saved photo journal could not be read.')
        owner = worker.recovery_coordinator
        if owner is None:
            raise ValueError('The saved photo journal could not be read.')
        witness = review.snapshot
        if decision == 'receipt':
            owner.confirm_receipt(witness)
        elif decision == 'skip':
            owner.skip_head(witness)
        elif decision == 'approve':
            owner.approve_photo_upload(witness)
        elif decision == 'earlier':
            owner.review_earlier_blocker(witness)
        elif decision == 'continue':
            owner.resume_retained(witness)
        elif decision == 'repair':
            current = owner.snapshot()
            if (not review.can_repair or current is None
                    or current.decision_token != witness.decision_token
                    or not owner.can_repair_interrupted_decision(witness)):
                raise ValueError('The saved recovery decision is not ready to retry.')
            owner.repair_interrupted_decision()
        else:
            raise ValueError('Unknown Watcher review decision.')
        worker.apply_recovery_decision()

    def overlay_input(self) -> OverlayInput:
        """Read the currently owned flight cache without requesting telemetry.

        Returns:
            OverlayInput: A read-only session view with fresh telemetry and
                optional SimBrief enrichment matched to that recorder.
        """
        if self._flight_telemetry is not None:
            return self._flight_telemetry.overlay_input()
        recorder = self.recorder
        if recorder is None or not recorder.is_alive() or recorder.stop_event.is_set():
            return OverlayInput()
        frame = recorder.latest_observation()
        session_id = recorder.session_id
        dispatch = (
            self.active_dispatch if self._overlay_dispatch_session == session_id
            else None
        )
        if recorder is not self.recorder or recorder.stop_event.is_set():
            return OverlayInput()
        sample, received = frame if frame is not None else (None, None)
        return OverlayInput(session_id, sample, received, recorder.aircraft, dispatch)

    def snapshot(self) -> CaptureStatus:
        """Read worker, terminal and sensor state for the current repaint.

        Cached mode presentation stays on the last verified generation while
        a Settings write is in progress.
        Command admission and mutations continue to use the owner's verified
        ``view()`` path.

        Returns:
            CaptureStatus: Display values for the current repaint only.
        """
        worker, recorder, finalizer = self.worker, self.recorder, self.finalizer
        watching = worker is not None and worker.is_alive()
        recording = recorder is not None and recorder.is_alive()
        capture_target = None
        if (watching and not worker.stop_event.is_set() and not worker.drain_only
                and not worker.drain_event.is_set()
                and getattr(worker, 'initial_captured', True)):
            target = getattr(worker, 'linked_target', None)
            if isinstance(target, LinkedUploadTarget):
                # The live worker obtained this exact target through the shared
                # verifier. Project its identity without rerunning URL parsing.
                capture_target = target.issuer, target.user_id, target.gallery_id
        finalizing = finalizer is not None and finalizer.is_alive()
        progress = finalizer.snapshot() if finalizer is not None else None
        ordinary_finish = getattr(finalizer, 'is_ordinary_finish', None)
        closing_access = self._context_cleanup is not None and self._context_cleanup.is_alive()
        utc_generation, utc_owner_identity, utc_alive = (
            self.utc.ownership_snapshot()
        )
        phase = progress.phase if progress is not None else (
            'watching' if watching else 'reset' if self.reset_completed else 'idle'
        )
        if self.capture_closed and not watching and not recording:
            phase = 'closed'
        sample = recorder.telemetry_snapshot() if recording else None
        dispatch = self.active_dispatch if recording else (
            self._flight_telemetry.recording_dispatch() if self._flight_telemetry else self.dispatch
        )
        revocation_pending = bool(
            self._revocation_operation is not None
            and self._revocation_operation.server_revocation_confirmed
            and self._revocation_operation.snapshot().phase != 'completed'
        )
        abandon_pending = (
            self._abandon_config is not None
            or self._linked_abandon_session_path is not None
        )
        presentation_reader = getattr(self.owner, 'presentation_view', None)
        mode = presentation_reader() if callable(presentation_reader) else None
        legacy_mode = (
            isinstance(mode, ModeView) and mode.state in LEGACY_UPLOAD_STATES
        )
        linked_mode = (
            isinstance(mode, ModeView) and mode.record is not None
            and mode.record.mode == 'linked'
        )
        utc_close_uncontested = bool(
            not watching and not recording and not closing_access
            and not finalizing and self.contextual_target is None
            and not self._context_starting and not self._context_cleanup_due
            and not self._context_cleanup_failed
            and not revocation_pending and not abandon_pending
        )
        return CaptureStatus(
            phase=phase, alive=bool(watching or recording or utc_alive or closing_access
                                    or finalizing
                                    or revocation_pending or abandon_pending),
            watcher_worker_active=watching,
            watcher_starting=bool(
                watching and not getattr(worker, 'initial_captured', True)
                and not getattr(worker, 'drain_only', False)
                and not worker.stop_event.is_set() and not worker.drain_event.is_set()
            ),
            interrupt_available=watcher_interrupt_available(
                watching,
                finalizer is not None and finalizer.server_request_sent,
            ),
            capturing=bool(watching and not worker.drain_event.is_set()
                           and not worker.stop_event.is_set()),
            finishing=finalizing,
            ordinary_finish=bool(
                finalizer is not None and callable(ordinary_finish)
                and ordinary_finish() is True
            ),
            recording=bool(recording and not recorder.pause_event.is_set()
                           and not recorder.stop_event.is_set()),
            samples=int(recorder.diagnostics_snapshot()['sample_count']) if recorder is not None else 0,
            utc=self.utc.status(),
            utc_enabled=self.utc_preference.enabled,
            utc_generation=utc_generation,
            utc_owner_identity=utc_owner_identity,
            utc_owner_alive=utc_alive,
            utc_close_uncontested=utc_close_uncontested,
            utc_only_owner=utc_alive and utc_close_uncontested,
            finalizer_identity=id(finalizer) if finalizer is not None else 0,
            error=(progress.error if progress is not None and progress.error
                   else worker.drain_error if worker is not None else ''),
            telemetry=(sample['indicated_airspeed_mps'], sample['altitude_m'],
                       sample['vertical_speed_mps']) if sample is not None else None,
            dispatch_route=f'{dispatch.origin} → {dispatch.destination}' if dispatch is not None else '',
            more_retained=self.more_retained,
            can_checkpoint=bool(watching and worker.initial_captured and not worker.drain_only
                                and not revocation_pending and not abandon_pending
                                and not worker._recovery_review_only and not worker._update_pause_requested()
                                and not worker.stop_event.is_set() and not worker.drain_event.is_set()
                                and not worker.drain_error and (progress is None or not finalizer.is_alive())),
            restart_saved=self.restart_saved,
            resume_available=self.restart_record is not None and not self.restart_saved,
            context_cleanup_failed=self._context_cleanup_failed,
            contextual_target_identity=(
                self._contextual_target_generation
                if self.contextual_target is not None else 0
            ),
            revocation_cleanup_pending=revocation_pending,
            legacy_mode=legacy_mode,
            linked_mode=linked_mode,
            capture_target=capture_target,
            abandon_cleanup_pending=abandon_pending,
            force_finish_available=bool(
                finalizer is not None and finalizer.is_alive()
                and not finalizer.server_request_sent
                and progress is not None
                and progress.phase == 'draining'
                and bool(finalizer.plans) and not finalizer.cancel.is_set()
                and not finalizer.abandonment
            ),
            progress_done=progress.done if progress is not None else 0,
            progress_total=progress.total if progress is not None else 0,
            progress_detail=progress.detail if progress is not None else '',
            progress_started=progress.started if progress is not None else 0.0,
            progress_phase_started=(
                progress.phase_started if progress is not None else 0.0
            ),
            eta_seconds=progress.eta_seconds if progress is not None else None,
            rendering_languages=progress.rendering_languages if progress is not None else (),
            rendered_languages=progress.rendered_languages if progress is not None else (),
        )

    def _retained_binding(self, mode: ModeView) -> str:
        """Fingerprint only the exact saved legacy or linked Watcher target.

        Args:
            mode (ModeView): Owner-issued saved upload-mode snapshot.
        Returns:
            str: Non-secret binding used by pending-session discovery.
        Raises:
            ValueError: The saved selected target cannot be verified locally.
        """
        record = mode.record
        if mode.state in LEGACY_UPLOAD_STATES:
            config = self.saved()
            url, key = normalize_upload_url(config.gallery_url), config.api_key.strip()
            if not url or not key:
                raise ValueError('The saved upload target could not be verified.')
            return connection_binding(
                url, key,
            )
        if (mode.state in ('linked_active', 'linked_disconnected')
                and record is not None and record.mode == 'linked'
                and isinstance(record.issuer, str)
                and type(record.account_id) is int
                and type(record.gallery_id) is int):
            return linked_target_binding(
                record.issuer, record.account_id, record.gallery_id,
            )
        raise ValueError('The saved upload target could not be verified.')

    def inspect_retained_queue(
        self, cancelled: threading.Event,
    ) -> RetainedQueueSummary | None:
        """Read retained queue counts using the current saved mode fingerprint.

        Args:
            cancelled (threading.Event): Current Qt read-lane cancellation fence.
        Returns:
            RetainedQueueSummary | None: Count-only local metadata, or no result
                after cancellation.
        Raises:
            OSError: The exact queue journal could not be read safely.
            ValueError: The saved binding or matching queue is inconclusive.
        """
        mode = self.owner.view()
        binding = self._retained_binding(mode)
        summary = inspect_retained_queue(self.root, binding, cancelled)
        if cancelled.is_set():
            return None
        current = self.owner.view()
        if (current.state != mode.state or current.record != mode.record
                or self._retained_binding(current) != binding):
            raise ValueError('The saved upload target changed during review.')
        return summary

    def close(self) -> None:
        """Release the workspace only after active writers and requests have ended.

        Returns:
            None: Safe to close or switch the desktop backend.
        """
        if self.snapshot().alive:
            raise RuntimeError('Wait for the current operation to finish.')
        if self.lease is not None:
            self.lease.release()
            self.lease = None
