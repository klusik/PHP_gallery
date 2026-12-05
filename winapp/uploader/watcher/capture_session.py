# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/capture_session.py
# Module Type: Desktop capture composition
# Purpose: Share durable flight startup and present Watcher commands.
# Responsibilities: Preserve the recorder and plan owners across toolkits.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Toolkit-independent capture admission and presentation contracts."""

from collections import OrderedDict
from contextlib import ExitStack
from dataclasses import dataclass
import math
from pathlib import Path
from queue import Full, Queue
from threading import Event, Lock, Thread
from typing import Callable, Literal, Protocol

from ..discovery import inspect_folder_counts
from ..flight_jobs import (
    FlightPreferences, SessionPlan, WatcherContinuation, WorkspaceLease,
    pending_sessions,
)
from ..flight_recorder import FlightRecorder
from ..flight_simbrief import DispatchPlan
from ..flight_workflow import FinalizationWorker
from ..linked_upload import LinkedTargetLease, LinkedUploadTarget, UploadPipelineLease
from .queue import WatchQueueStore
from .recovery import WatchRecoveryRemote, WatchRecoverySnapshot
from .health import WatchHealthSnapshot
from .profile import (
    ActiveCaptureJournalWitness,
    active_capture_journal_witness,
    active_capture_expects_journal,
    release_pristine_active_capture_scope,
    require_capacity_handoff_resolved,
)

CaptureDecision = Literal['receipt', 'skip', 'approve', 'earlier', 'continue', 'repair']
CaptureEvent = tuple[str, str] | dict[str, object]
CaptureEvents = Queue[CaptureEvent]


class WatchFolderRequired(ValueError):
    """Signal that Qt needs a usable source folder before starting Watcher."""


class TkCaptureEventQueue(Queue[CaptureEvent]):
    """Coalesce only current Watcher queue projections for the Tk consumer."""

    def __init__(self) -> None:
        """Create an unbounded control FIFO with one replaceable snapshot slot.

        Returns:
            None: Initializes Queue-compatible storage and no current worker.
        """
        super().__init__()
        self._current_worker: Thread | None = None
        self._watch_queue_observation: object | None = None

    def _init(self, maxsize: int) -> None:
        """Use keyed FIFO storage to remove one observation without a scan.

        Args:
            maxsize (int): Standard Queue capacity, unbounded for this owner.
        Returns:
            None: Allocates the initially empty event storage.
        """
        self.queue: OrderedDict[object, CaptureEvent] = OrderedDict()

    def _put(self, item: CaptureEvent) -> None:
        """Append a lossless control while the Queue lock is held.

        Args:
            item (CaptureEvent): Event handed to the regular Queue producer.
        Returns:
            None: Retains the exact event at the end of the FIFO.
        """
        self.queue[object()] = item

    def _get(self) -> CaptureEvent:
        """Consume the oldest event while the Queue lock is held.

        Returns:
            CaptureEvent: The next lossless control or current snapshot.
        """
        key, event = self.queue.popitem(last=False)
        if key is self._watch_queue_observation:
            self._watch_queue_observation = None
        return event

    def set_current_worker(self, worker: Thread | None) -> None:
        """Bind coalescing to the exact worker currently presented by Tk.

        Args:
            worker (Thread | None): Current Watcher thread identity, or None
                while no worker owns the Watcher presentation.
        Returns:
            None: Removes any queued projection belonging to a retired worker.
        """
        with self.not_full:
            if worker is self._current_worker:
                return
            self._current_worker = worker
            prior = self._watch_queue_observation
            if prior is not None:
                del self.queue[prior]
                self._watch_queue_observation = None
                self.unfinished_tasks -= 1
                if self.unfinished_tasks == 0:
                    self.all_tasks_done.notify_all()

    def offer_observation(self, event: CaptureEvent) -> bool:
        """Coalesce only a current worker's replaceable queue projection.

        Args:
            event (CaptureEvent): Watcher projection or ordinary event. Other
                event types are retained losslessly in the control FIFO.
        Returns:
            bool: True if handled without backpressure. Obsolete projections
                are discarded as stale, not because the queue reached capacity.
        """
        if not self._is_watch_queue_event(event):
            self.put_nowait(event)
            return True
        payload = event.get('payload')
        worker = payload.get('worker') if isinstance(payload, dict) else None
        with self.not_full:
            if worker is not self._current_worker:
                return True
            prior = self._watch_queue_observation
            if prior is None:
                self.unfinished_tasks += 1
            else:
                del self.queue[prior]
            key = object()
            self.queue[key] = event
            self._watch_queue_observation = key
            self.not_empty.notify()
            return True

    @staticmethod
    def _is_watch_queue_event(event: CaptureEvent) -> bool:
        """Identify the sole event whose current projection is replaceable.

        Args:
            event (CaptureEvent): Event emitted by a Watcher producer.
        Returns:
            bool: True only for the current queue snapshot kind.
        """
        payload = event.get('payload') if isinstance(event, dict) else None
        return (
            isinstance(event, dict)
            and event.get('kind') == 'watch_queue'
            and isinstance(payload, dict)
            and payload.get('worker') is not None
        )

class CaptureEventMailbox(Queue[CaptureEvent]):
    """Keep replaceable UI telemetry out of reserved control capacity.

    Attributes:
        dropped_observations (int): Count of telemetry refused at the reserve
            boundary or when all bounded slots are occupied.
    """

    def __init__(self, capacity: int, control_reserve: int) -> None:
        """Create a bounded FIFO with protected room for critical callbacks.

        Args:
            capacity (int): Total queued event capacity.
            control_reserve (int): Slots observations cannot consume.
        Returns:
            None: Creates an ordinary Queue-compatible event mailbox.
        Raises:
            ValueError: Capacity is nonpositive or the reserve is outside it.
        """
        if capacity <= 0 or control_reserve < 0 or control_reserve >= capacity:
            raise ValueError('Capture event capacity and control reserve are invalid.')
        super().__init__(maxsize=capacity)
        self._observation_limit = capacity - control_reserve
        self._dropped_observations = 0
        self._latest_watch_queue_event: dict[str, object] | None = None

    @property
    def dropped_observations(self) -> int:
        """Return the number of replaceable observations refused at admission.

        Returns:
            int: Bounded mailbox overflow count for noncritical UI events.
        """
        with self.mutex:
            return self._dropped_observations

    @property
    def latest_watch_queue_event(self) -> dict[str, object] | None:
        """Return the last current queue view without waiting for FIFO space.

        Returns:
            dict[str, object] | None: One cached replaceable queue event, or
                None until the worker has published its first snapshot.
        """
        with self.mutex:
            return self._latest_watch_queue_event

    def offer_observation(self, event: CaptureEvent) -> bool:
        """Append one presentation event without waiting for a consumer.

        Args:
            event (CaptureEvent): Status or current projection, never a command
                completion that the owner must deliver losslessly.
        Returns:
            bool: True when admitted below the control reserve; False when the
                UI is behind and the caller must rely on authoritative owner state.
        """
        with self.not_full:
            if isinstance(event, dict) and event.get('kind') == 'watch_queue':
                self._latest_watch_queue_event = event
            if self._qsize() >= self._observation_limit:
                self._dropped_observations = min(
                    self._dropped_observations + 1, self.maxsize,
                )
                return False
            self._put(event)
            self.unfinished_tasks += 1
            self.not_empty.notify()
            return True


def offer_capture_observation(events: CaptureEvents, event: CaptureEvent) -> bool:
    """Offer replaceable presentation data without waiting for the GUI.

    Args:
        events (CaptureEvents): Tk coalescing queue, bounded Qt mailbox, or
            an ordinary Queue-compatible event destination.
        event (CaptureEvent): Status or current queue projection, not a command
            completion or decision result.
    Returns:
        bool: True when the mailbox handled the event without backpressure.
            False means a bounded mailbox has no room for the observation.
    """
    publisher = getattr(events, 'offer_observation', None)
    if callable(publisher):
        return bool(publisher(event))
    try:
        events.put_nowait(event)
    except Full:
        return False
    return True


def publish_capture_control(events: CaptureEvents, event: CaptureEvent) -> None:
    """Retain lossless controls while coalescing callbacks Qt reads as state.

    Args:
        events (CaptureEvents): Native Qt mailbox or toolkit event queue.
        event (CaptureEvent): Lifecycle or terminal owner callback.
    Returns:
        None: Keeps terminal control in FIFO order; Qt readiness callbacks are
            represented by the current capture owner's scalar snapshot instead.
    """
    if isinstance(events, CaptureEventMailbox) and isinstance(event, dict):
        if event.get('kind') in {'watcher_start_ready', 'watcher_start_finished'}:
            return
        payload = event.get('payload')
        if (event.get('kind') == 'watch_stop_retained'
                and isinstance(payload, dict)
                and payload.get('on_persisted') is None):
            # Qt polls the owner's lifecycle snapshot; this wake is replaceable.
            events.offer_observation(event)
            return
    events.put(event)


@dataclass(frozen=True)
class CaptureStatus:
    """Read-only scalar view of the live Watcher and recorder lifetimes."""

    phase: str = 'idle'
    alive: bool = False
    # Type: bool. Units: worker state. Scope: one Watcher worker thread.
    # Consumers: Qt shell monitor. Rationale: Match Tk's actual worker test,
    # without conflating UTC or finalizer ownership with Watcher activity.
    watcher_worker_active: bool = False
    # Type: bool. Units: command availability. Scope: current Watcher and
    # finalizer admission fence. Consumers: Qt Watcher Stop controls.
    # Rationale: Match Tk's worker-live and pre-server-request guard.
    interrupt_available: bool = False
    capturing: bool = False
    finishing: bool = False
    # Type: bool. Units: finalizer intent. Scope: the current live finalizer.
    # Consumers: Qt shell close admission. Rationale: distinguish the exact
    # ordinary Finish owner from revoke, abandonment and independent reports.
    ordinary_finish: bool = False
    recording: bool = False
    samples: int = 0
    utc: str = ''
    utc_enabled: bool = False
    # Type: int. Units: in-process demand generation. Scope: one UTC manager.
    # Consumers: Qt retained-close owner. Rationale: Reject a replacement UTC
    # demand even if it starts and drains between shell timer observations.
    utc_generation: int = 0
    # Type: int. Units: in-process reservation generation. Scope: one physical
    # UTC owner. Consumers: Qt retained-close owner. Rationale: Match the
    # exact native owner whose release was observed when Exit or Restart began.
    utc_owner_identity: int = 0
    # Type: bool. Units: physical owner state. Scope: current UTC reservation.
    # Consumers: Qt retained-close owner. Rationale: Keep the shell open until
    # the exact native thread and any pending startup admission have released.
    utc_owner_alive: bool = False
    # Type: bool. Units: close-admission fact. Scope: current capture owners.
    # Consumers: Qt retained-close owner. Rationale: Recheck the same physical
    # and temporary-authority fences after UTC release as before admission.
    utc_close_uncontested: bool = False
    # Type: bool. Units: sole physical owner. Scope: active native lifetimes.
    # Consumers: Qt retained-close admission. Rationale: Centralize the
    # capture owner's proof that no other Watcher resource remains active.
    utc_only_owner: bool = False
    finalizer_identity: int = 0
    error: str = ''
    telemetry: tuple[float | None, float | None, float | None] | None = None
    dispatch_route: str = ''
    more_retained: bool = False
    can_checkpoint: bool = False
    restart_saved: bool = False
    resume_available: bool = False
    context_cleanup_failed: bool = False
    # Type: int. Units: in-process generation. Scope: one contextual
    # Watcher key owner. Consumers: Qt deferred Finish close. Rationale: Keep
    # the exact temporary authority fenced until confirmed local detachment.
    contextual_target_identity: int = 0
    revocation_cleanup_pending: bool = False
    legacy_mode: bool = False
    linked_mode: bool = False
    # Type: tuple[str, int, int] | None. Units: issuer/account/gallery ID.
    # Scope: one currently capturing linked Watcher worker.
    # Consumers: Qt Photos recording marker. Rationale: Project only its
    # captured non-secret target; never infer it from the current selection.
    capture_target: tuple[str, int, int] | None = None
    abandon_cleanup_pending: bool = False
    force_finish_available: bool = False
    progress_done: int = 0
    progress_total: int = 0
    progress_detail: str = ''
    # Type: float. Units: monotonic seconds. Scope: one finalizer operation.
    # Consumers: Qt progress timing. Rationale: Copy real worker clocks only.
    progress_started: float = 0.0
    progress_phase_started: float = 0.0
    # Type: float | None. Units: seconds. Scope: current measured transfer phase.
    # Consumers: Qt progress timing. Rationale: Preserve the finalizer's observed ETA.
    eta_seconds: float | None = None
    rendering_languages: tuple[str, ...] = ()
    rendered_languages: tuple[str, ...] = ()
    # Type: bool. Units: startup phase. Scope: one active Watcher worker.
    # Consumers: QtCapture. Rationale: Keep the native busy state visible until
    # the existing initial directory snapshot is accepted by the worker.
    watcher_starting: bool = False


def watcher_interrupt_available(
    watcher_active: bool, server_request_sent: bool,
) -> bool:
    """Match Tk's Stop action to its live-worker and request boundary.

    Args:
        watcher_active (bool): Whether the actual Watcher worker is alive.
        server_request_sent (bool): Whether its finalizer crossed the upload
            request boundary.
    Returns:
        bool: True only while the existing Watcher Stop command is admissible.
    """
    return watcher_active and not server_request_sent


@dataclass(frozen=True)
class WatchFolderInspection:
    """Carry the selected folder and summary counts to the UI."""

    folder: str
    supported: int
    unsupported: int
    error: str = ''


@dataclass(frozen=True)
class RetainedQueueSummary:
    """Carry a bounded read-only count for one exact retained Watcher binding.

    Attributes:
        session_count (int): Matching unfinished flight sessions in stable order.
        photo_count (int | None): Unresolved entries in the oldest queue, or None
            when that session has no committed photo journal.
        head_name (str): Basename of the oldest queued source, without its path.
    """

    session_count: int
    photo_count: int | None
    head_name: str


def inspect_retained_queue(
    root: Path, binding: str, cancelled: Event,
) -> RetainedQueueSummary | None:
    """Read retained queue counts without repairing or resuming the journal.

    Args:
        root (Path): Existing profile flight workspace.
        binding (str): Exact saved legacy or linked upload fingerprint.
        cancelled (Event): Current UI request fence.
    Returns:
        RetainedQueueSummary | None: Bounded summary, or None after cancellation.
    Raises:
        OSError: A matching journal cannot be read safely.
        ValueError: Matching plan or journal metadata is inconclusive.
    """
    if cancelled.is_set():
        return None
    plans = pending_sessions(root, binding)
    if cancelled.is_set():
        return None
    if not plans:
        return RetainedQueueSummary(0, 0, '')
    plan = plans[0]
    journal_path = plan.directory / 'watch-drain.json'
    try:
        journal = WatchQueueStore.read_journal(journal_path)
    except FileNotFoundError:
        return None if cancelled.is_set() else RetainedQueueSummary(
            len(plans), None, '',
        )
    if cancelled.is_set():
        return None
    version = journal.get('schema_version', 1)
    pending = journal.get('pending')
    if (type(version) is not int or version not in (1, 2)
            or journal.get('binding', binding) != binding
            or (version == 2 and (
                journal.get('binding') != binding
                or journal.get('session_id') != plan.session_id
            ))
            or not isinstance(pending, list)
            or any(not isinstance(path, str) for path in pending)):
        raise ValueError('Retained capture journal needs review.')
    head_name = Path(pending[0]).name if pending else ''
    if cancelled.is_set():
        return None
    return RetainedQueueSummary(len(plans), len(pending), head_name)


@dataclass(frozen=True)
class StartupFinishCandidate:
    """Identify one exact ordinary Finish eligible for quiet Qt resumption.

    Attributes:
        binding (str): Verified saved upload destination fingerprint.
        session_id (str): Exact unfinished durable flight plan identity.
        cutoff (float): Positive Finish cutoff already persisted to its journal.
        scope (str): Exact saved linked upload scope, when present.
    """

    binding: str
    session_id: str
    cutoff: float
    scope: str = ''


@dataclass(frozen=True)
class PendingFinishCaptureWitness:
    """Pin one plan and active source scope while its journal is unavailable.

    Attributes:
        plan (SessionPlan): Equality snapshot of every persisted plan field.
        active_capture (ActiveCaptureJournalWitness): Exact durable source
            marker; it can authorize observation only, never Finish by itself.
    """

    plan: SessionPlan
    active_capture: ActiveCaptureJournalWitness


def inspect_pending_finish_capture(
    plan: SessionPlan, binding: str,
) -> PendingFinishCaptureWitness | None:
    """Capture exact plan and active-scope evidence during Finish inspection.

    The returned witness permits same-owner observation, not a Finish
    dispatch. Callers still require ``inspect_finish_plan`` to return a real,
    frozen journal candidate before they can authorize Finish.

    Args:
        plan (SessionPlan): The single unfinished plan observed for this binding.
        binding (str): Freshly verified destination fingerprint.
    Returns:
        PendingFinishCaptureWitness | None: Exact plan and active-scope copy,
            or None when no eligible plan and matching marker remain. The same
            projection can be compared when the journal later becomes readable.
    Raises:
        OSError: A present active scope marker is unsafe or unreadable.
    """
    if (plan.binding != binding or plan.completed or plan.local_only
            or plan.abandoned):
        return None
    active_capture = active_capture_journal_witness(plan.directory, binding)
    if (active_capture is None or active_capture.session_id != plan.session_id):
        return None
    captured_plan = SessionPlan(
        directory=plan.directory, binding=plan.binding,
        languages=tuple(plan.languages), reports_enabled=plan.reports_enabled,
        completed=plan.completed, local_only=plan.local_only,
        abandoned=plan.abandoned, receipts=dict(plan.receipts), error=plan.error,
        reports_require_telemetry=plan.reports_require_telemetry,
    )
    return PendingFinishCaptureWitness(captured_plan, active_capture)


@dataclass(frozen=True)
class StartupFinishAttempt:
    """Carry a retry outcome and the first verified destination binding.

    Attributes:
        binding (str | None): Exact binding pinned across transient retries.
        admitted (bool): Whether the existing Finish owner was admitted.
        retry_io (bool): Whether transient read-side I/O may be retried.
    """

    binding: str | None
    admitted: bool
    retry_io: bool = False


class StartupFinishIntent:
    """Arbitrate explicit cancellation against the first Finish side effect.

    Cancellation succeeds only before the command claims admission. The lock
    protects two booleans only and is never held during persistence or worker IO.

    Attributes:
        expected_candidate (StartupFinishCandidate | None): Optional exact
            profile-admitted session and cutoff required at command admission.
        cancellation (Event): Pre-claim cancellation observed by native access.
    """

    def __init__(
        self, expected_candidate: StartupFinishCandidate | None = None,
    ) -> None:
        """Create a cancellable startup Finish intent with an optional exact pin.

        Args:
            expected_candidate (StartupFinishCandidate | None): Exact binding,
                session and cutoff already verified by profile admission.

        Returns:
            None: Initializes the short admission arbitration state.
        """
        self._lock = Lock()
        self.cancellation = Event()
        self._claimed = False
        self.expected_candidate = expected_candidate

    def is_set(self) -> bool:
        """Return whether pre-claim cancellation fenced this intent.

        Returns:
            bool: True only when cancellation won before admission claim.
        """
        return self.cancellation.is_set()

    def claim(self) -> bool:
        """Claim the existing Finish owner unless cancellation already won.

        Returns:
            bool: True when this command crossed the admission boundary.
        """
        with self._lock:
            if self.cancellation.is_set() or self._claimed:
                return False
            self._claimed = True
            return True

    def cancel(self) -> bool:
        """Cancel before claim, or report that accepted work owns the intent.

        Returns:
            bool: True when cancellation won; False after admission was claimed.
        """
        with self._lock:
            if self._claimed:
                return False
            self.cancellation.set()
            return True


def inspect_startup_finish(
    root: Path, binding: str, cancelled: Event | StartupFinishIntent, *,
    expected_candidate: StartupFinishCandidate | None = None,
) -> StartupFinishCandidate | None:
    """Return only one exact, durable, ordinary Finish candidate.

    Retained Stop, force Finish, completed and ambiguous work remain available
    to explicit Review. This function only reads existing plan and journal data.
    A missing journal for an independently armed capture is a retryable read,
    since the original file may become available again.

    Args:
        root (Path): Current profile's flight workspace.
        binding (str): Freshly verified saved upload destination fingerprint.
        cancelled (Event | StartupFinishIntent): UI lifetime/cancellation fence.
        expected_candidate (StartupFinishCandidate | None): Exact binding,
            session and cutoff that a late profile admission already verified.
    Returns:
        StartupFinishCandidate | None: One eligible exact Finish, or None.
    Raises:
        OSError: Plan or journal evidence could not be read safely.
        ValueError: Matching evidence is malformed or inconclusive.
    """
    if cancelled.is_set():
        return None
    if (expected_candidate is not None
            and expected_candidate.binding != binding):
        return None
    plans = pending_sessions(root, binding)
    if cancelled.is_set() or len(plans) != 1:
        return None
    candidate = inspect_finish_plan(plans[0], binding)
    if expected_candidate is not None and candidate != expected_candidate:
        return None
    return None if cancelled.is_set() else candidate


def inspect_finish_plan(plan: SessionPlan, binding: str) -> StartupFinishCandidate | None:
    """Verify the same saved Finish for either desktop startup owner.

    Args:
        plan (SessionPlan): The single pending plan supplied by the current owner.
        binding (str): Freshly verified destination fingerprint.
    Returns:
        StartupFinishCandidate | None: Exact saved Finish or no admissible intent.
    Raises:
        OSError: Expected journal or scope evidence is unavailable.
        ValueError: The journal cannot be decoded safely.
    """
    if plan.binding != binding or plan.completed or plan.abandoned or plan.local_only:
        return None
    try:
        journal = WatchQueueStore.read_journal(
            plan.directory / 'watch-drain.json',
        )
    except FileNotFoundError:
        if active_capture_expects_journal(plan.directory, binding):
            raise
        return None
    cutoff = journal.get('cutoff')
    scope = journal.get('scope', '')
    if (
        journal.get('schema_version') != 2
        or journal.get('binding') != binding
        or journal.get('session_id') != plan.session_id
        or journal.get('frozen') is not True
        or journal.get('completed') is not False
        or journal.get('retained_stop', False) is not False
        or journal.get('force_finished', False) is not False
        or not isinstance(scope, str)
        or type(cutoff) not in (int, float)
        or cutoff <= 0
    ):
        return None
    try:
        verified_cutoff = float(cutoff)
    except OverflowError:
        return None
    if not math.isfinite(verified_cutoff):
        return None
    return StartupFinishCandidate(binding, plan.session_id, verified_cutoff, scope)


def inspect_watch_folder(
    folder: Path, supported_suffixes: set[str], recursive: bool,
    cancelled: Event,
) -> WatchFolderInspection | None:
    """Use shared discovery rules for a cancellable read-only folder summary.

    Args:
        folder (Path): Current configured Watcher directory.
        supported_suffixes (set[str]): Shared image suffix allowlist.
        recursive (bool): Whether the saved Watcher options include descendants.
        cancelled (Event): Read-lane fence checked before and after discovery.
    Returns:
        WatchFolderInspection | None: Count-only result, or no result after cancel.
    """
    if cancelled.is_set():
        return None
    try:
        if not folder.is_dir():
            return WatchFolderInspection(str(folder), 0, 0, 'missing')
        counts = inspect_folder_counts(
            folder, supported_suffixes, recursive, cancelled,
        )
    except (OSError, ValueError, RuntimeError):
        return WatchFolderInspection(str(folder), 0, 0, 'failed')
    if counts is None or cancelled.is_set():
        return None
    return WatchFolderInspection(
        str(folder), counts[0], counts[1],
    )


@dataclass(frozen=True)
class CaptureReview:
    """Carry one exact recovery decision witness and its enabled operations.

    Attributes:
        can_repair (bool): Whether the existing background owner verified that
            an exact saved decision can be retried for this snapshot.
    """

    snapshot: WatchRecoverySnapshot
    can_receipt: bool
    can_approve: bool
    preview: bytes | None = None
    target_label: str = ''
    can_repair: bool = False


class CaptureCommands(Protocol):
    """Desktop commands presented by Qt without exposing a credential to widgets."""

    events: CaptureEvents

    def start(self) -> None:
        """Start the configured Watcher and Flight recorder with current authority.

        Returns:
            None: Starts admitted work or raises before new capture is active.
        """

    def cancel_start(self) -> Literal['accepted', 'not_ready', 'too_late']:
        """Cancel read-only startup before its durable session boundary.

        Returns:
            Literal['accepted', 'not_ready', 'too_late']: Whether the current
                read-only owner accepted cancellation, has not registered yet,
                or crossed the durable publication boundary.
        """

    def start_contextual(
        self, prepare_target: Callable[[Event], LinkedUploadTarget], cancelled: Event,
    ) -> None:
        """Start Watcher with a registered temporary key for this Photos gallery.

        Args:
            prepare_target (Callable[[Event], LinkedUploadTarget]): Verifies and
                selects the exact gallery and registers its temporary key after
                the previous Watcher writer has stopped.
            cancelled (Event): The current Photos action's cancellation signal.
        Returns:
            None: Transfers the key to the admitted worker when startup succeeds.
        """

    def retry_context_cleanup(self) -> None:
        """Retry closure of the exact temporary key after its writers stopped.

        Returns:
            None: Clears the retained key only after verified closure.
        """

    def finish(self) -> None:
        """Finish the original queue, telemetry and eligible report delivery.

        Returns:
            None: Starts the common finalization worker.
        """

    def resume_pending_finish(
        self, intent: StartupFinishIntent, expected_binding: str | None = None,
    ) -> StartupFinishAttempt:
        """Resume only an exact ordinary persisted Finish after startup.

        Args:
            intent (StartupFinishIntent): Shared cancellation/admission arbitration.
            expected_binding (str | None): Binding pinned by an earlier retry.
        Returns:
            StartupFinishAttempt: Exact authority and admission outcome.
        """

    def force_finish(self) -> bool:
        """Persist terminal retention for the exact active Finish plans.

        Returns:
            bool: True only after queue and plan abandonment read back.
        """

    def revoke_legacy(self) -> None:
        """Finish verified Watcher work and revoke its saved legacy key.

        Returns:
            None: Starts the shared finalizer after explicit UI confirmation.
        """

    def complete_legacy_revocation(self, operation: FinalizationWorker) -> bool:
        """Clear the saved key after this operation's positive server proof.

        Args:
            operation (FinalizationWorker): Exact worker from its revoke event.
        Returns:
            bool: True only after atomic local cleanup; False retains recovery state.
        """

    def abandon_capture(self) -> bool:
        """Stop and close the captured Watcher plans under their current mode.

        Returns:
            bool: True after terminal plan readback and any exact local key cleanup.
        """

    def complete_legacy_abandon(self) -> bool:
        """Retry only the saved local key cleanup after durable abandonment.

        Returns:
            bool: True after the exact captured key was removed from settings.
        """

    def interrupt(self) -> None:
        """Persist the retained cutoff and stop capture under the live leases.

        Returns:
            None: The exact original sources remain available for review.
        """

    def recover(self) -> None:
        """Acquire an existing unambiguous queue in review-only mode.

        Returns:
            None: The operator still controls any head decision or new transfer.
        """

    def close_retained(self) -> None:
        """Close the exact inactive capture locally with its sources retained.

        Returns:
            None: Reads back terminal journal and plan markers under their leases.
        """

    def reset_watcher(self) -> None:
        """Apply the explicitly authorized Watcher-only factory reset.

        Returns:
            None: Persists the same default profile and retains unrelated files.
        """

    def checkpoint_restart(self) -> None:
        """Pause the existing acquisition without creating a Finish cutoff.

        Returns:
            None: A verified same-version continuation is ready for relaunch.
        """

    def checkpoint_update(self, ticket: Path) -> None:
        """Bind the same active capture to a verified installer helper ticket.

        Args:
            ticket (Path): Exact prepared private installer ticket.
        Returns:
            None: Pauses the capture and binds its original identity before proceed.
        """

    def resume_checkpoint(self) -> None:
        """Continue the admitted original Watcher and flight recording.

        Returns:
            None: Opens paused writers only after the original consent is consumed.
        """

    def refresh(self) -> None:
        """Request a bounded local rescan without resetting the existing FIFO.

        Returns:
            None: Signals the current worker if it has a queue.
        """

    def set_preferences(self, preferences: FlightPreferences) -> None:
        """Change Flight preferences and the current acquisition gate.

        Args:
            preferences (FlightPreferences): Current user-selected recording,
                report and language choices.
        Returns:
            None: Applies the preference under the flight workspace owner.
        """

    def review(self) -> CaptureReview | None:
        """Read the actual queue head and validate decision availability.

        Returns:
            CaptureReview | None: Exact current review evidence or no live owner.
        """

    def watcher_health(self) -> WatchHealthSnapshot | None:
        """Read the cached, redacted Watcher liveness projection.

        Returns:
            WatchHealthSnapshot | None: Current owner health, or no live Watcher.
        """

    def watcher_worker_identity(self) -> int | None:
        """Return the identity of the current live Watcher without reading it.

        Returns:
            int | None: Current worker identity, or None when no worker is live.
        """

    def review_remote(
        self, review: CaptureReview, cancelled: Event,
    ) -> WatchRecoveryRemote | None:
        """Read optional remote evidence under the original recovery target.

        Args:
            review (CaptureReview): Exact snapshot held by the visible dialog.
            cancelled (Event): Set when the dialog is dismissed or replaced.

        Returns:
            WatchRecoveryRemote | None: Authorized preview bytes and evidence
                kind, or None when the request is stale or unavailable.
        """

    def dispatch_identity(self) -> str:
        """Read the last successfully loaded SimBrief account identity.

        Returns:
            str: The saved pilot ID or username, or empty on first use.
        """

    def load_dispatch(self, identity: str) -> str:
        """Fetch an OFP for the current capture or the next flight.

        Args:
            identity (str): Explicit user-entered SimBrief pilot ID or username.
        Returns:
            str: The accepted planned airport pair, ready for display.
        """

    def inspect_watch_folder(self, cancelled: Event) -> WatchFolderInspection | None:
        """Inspect the configured source without touching Watcher state.

        Args:
            cancelled (Event): Current read-view cancellation fence.
        Returns:
            WatchFolderInspection | None: Counts only, or no result if cancelled.
        """

    def delete_uploaded_after_upload(self) -> bool:
        """Read the effective saved and Watcher-profile deletion preference.

        Returns:
            bool: True only when the current Watcher source policy deletes originals.
        """

    def set_utc_sync(self, enabled: bool) -> bool:
        """Publish the Watcher UTC preference through its runtime owner.

        Args:
            enabled (bool): Requested opt-in state.
        Returns:
            bool: The immediately applied runtime preference.
        Raises:
            RuntimeError: Finalization, reset or shutdown prevents enabling.
        """

    def load_saved_dispatch(self, session: Path, identity: str) -> str:
        """Fetch and attach an OFP to one exact stopped saved flight.

        Args:
            session (Path): Selected completed session directory.
            identity (str): Explicit SimBrief pilot ID or username.
        Returns:
            str: Accepted planned airport pair for the saved report detail.
        """

    def clear_dispatch(self) -> None:
        """Detach the active or staged flight plan under its existing owner.

        Returns:
            None: Releases the selected route without rewriting saved reports.
        """

    def attach_dispatch(self, session: Path, source: Path) -> str:
        """Attach a selected archived OFP to a stopped saved flight.

        Args:
            session (Path): Exact selected saved flight directory.
            source (Path): User-selected local JSON or XML OFP.
        Returns:
            str: The accepted planned airport pair.
        """

    def report_target(self) -> tuple[str, str] | None:
        """Project an active Watcher or current verified upload destination.

        Returns:
            tuple[str, str] | None: Exact binding and display name, when
                available without restoring or starting a connection.
        """

    def prepare_report_upload(
        self, directory: Path, editions: tuple[tuple[str, str], ...], binding: str,
    ) -> tuple[FinalizationWorker, WorkspaceLease | None]:
        """Verify saved editions and return their worker plus lease ownership.

        Args:
            directory (Path): Exact approved stopped flight.
            editions (tuple[tuple[str, str], ...]): Selected revision and language IDs.
            binding (str): Destination shown in the approval dialog.
        Returns:
            tuple[FinalizationWorker, WorkspaceLease | None]: Unstarted report-only
                delivery worker and an independent lease to release after it ends;
                None means the active capture owner retains the lease.
        """

    def prepare_report_creation(self, directory: Path, binding: str) -> FinalizationWorker:
        """Bind a new PDF revision to the currently active Watcher destination.

        Args:
            directory (Path): Stopped flight whose archive owns the new revision.
            binding (str): Exact active target selected for local render and delivery.
        Returns:
            FinalizationWorker: Existing worker for creation and delivery as one action.
        """

    def reconcile_workers(
        self, *, retire_context: bool = True, start_utc: bool = True,
    ) -> None:
        """Reconcile source acquisition with the exact photograph owner.

        Args:
            retire_context (bool): No dependent report or gallery writer still
                owns the stopped capture's temporary access.
            start_utc (bool): Lifecycle admission permits a pending UTC start.
        Returns:
            None: Keeps the recorder and UTC lifetime tied to the exact capture.
        """

    def decide(self, review: CaptureReview, decision: CaptureDecision) -> None:
        """Apply one explicit safe disposition or exact saved-intent retry.

        Args:
            review (CaptureReview): Exact immutable snapshot last shown.
            decision (CaptureDecision): Explicit requested disposition.
        Returns:
            None: Persists the reviewed decision and wakes its original owner.
        """

    def snapshot(self) -> CaptureStatus:
        """Project current activity without making any server or simulator call.

        Returns:
            CaptureStatus: Scalar desktop state and recent instrument sample.
        """

    def inspect_retained_queue(
        self, cancelled: Event,
    ) -> RetainedQueueSummary | None:
        """Read a retained queue summary for the current saved binding.

        Args:
            cancelled (Event): Current UI read-lane cancellation fence.
        Returns:
            RetainedQueueSummary | None: Count-only local metadata, or no result
                after cancellation.
        Raises:
            OSError: The exact saved journal could not be read safely.
            ValueError: The saved target or matching queue is inconclusive.
        """

    def close(self) -> None:
        """Release the session owner only after every writer has stopped.

        Returns:
            None: Releases the existing workspace lease when safe.
        """


def prepare_capture_recording(
    workspace: Path, preferences: FlightPreferences, binding: str,
    gallery: str, dll_path: str, emit: Callable[[str, str], None], *,
    dispatch: DispatchPlan | None = None, photos_only: bool = False,
    reports_require_telemetry: bool = False,
    factory: Callable[[Path, str, str, Callable[[str, str], None]], FlightRecorder] = FlightRecorder,
) -> tuple[FlightRecorder, SessionPlan]:
    """Prepare a recorder and preserve report preferences until Finish.

    Args:
        workspace (Path): Flight workspace already leased by the caller.
        preferences (FlightPreferences): Already selected recording/report choices.
        binding (str): Exact saved gallery or API-key destination fingerprint.
        gallery (str): Non-secret identity recorded in the session metadata.
        dll_path (str): User-selected SimConnect DLL or empty for normal resolution.
        emit (Callable[[str, str], None]): Thread-safe status sink.
        dispatch (DispatchPlan | None): Current explicitly loaded SimBrief plan.
        photos_only (bool): Suppress automatic reports for this capture.
        reports_require_telemetry (bool): Require samples from this run when
            startup could not classify the capture as a flight.
        factory (Callable[[Path, str, str, Callable[[str, str], None]], FlightRecorder]):
            Recorder accepting the workspace, gallery, DLL and event sink.
    Returns:
        tuple[FlightRecorder, SessionPlan]: Prepared idle recorder and exact
            durably stored plan. The desktop starts both workers after admission.
    """
    recorder = factory(workspace, gallery, dll_path, emit)
    if not preferences.recording:
        recorder.pause()
    directory = recorder.directory
    directory.mkdir(parents=True, exist_ok=True)
    if dispatch is not None:
        dispatch.save(directory)
    plan = SessionPlan(
        directory=directory, binding=binding, languages=preferences.languages,
        reports_enabled=not photos_only and preferences.reports and preferences.recording,
        local_only=False,
        reports_require_telemetry=reports_require_telemetry,
    )
    plan.save()
    return recorder, plan


def suppress_empty_capture_reports(
    plans: list[SessionPlan], recorder: FlightRecorder | None,
) -> None:
    """Close a deferred flight plan as photos only when no samples were admitted.

    Args:
        plans (list[SessionPlan]): In-memory plans for this Finish operation.
        recorder (FlightRecorder | None): The current recorder after its stop
            request, or None when finishing a retained session from disk.
    Returns:
        None: Clears the report requirement on the matching empty plan. The
            finalizer persists the decision after the photo queue drains.
    """
    if recorder is None or not recorder.stop_event.is_set():
        return
    for plan in plans:
        if (plan.reports_require_telemetry and plan.reports_enabled
                and plan.directory == recorder.directory
                and not plan.receipts and not recorder.has_report_samples()):
            plan.reports_enabled = False


def start_capture_recorder(
    recorder: FlightRecorder, emit: Callable[[str, str], None],
    unavailable_message: str,
) -> bool:
    """Start an optional recorder while preserving any thread that began.

    Args:
        recorder (FlightRecorder): Fresh recorder already bound to its durable
            session plan.
        emit (Callable[[str, str], None]): Thread-safe warning sink.
        unavailable_message (str): Localized explanation for a recorder that
            failed before its thread started.
    Returns:
        bool: True when the recorder thread started or remains alive after a
            start error; False only when startup failed before thread creation.
    """
    try:
        recorder.start()
    except (OSError, RuntimeError):
        if recorder.ident is not None or recorder.is_alive():
            return True
        emit('warning', unavailable_message)
        return False
    return True


def persist_retained_capture_closure(
    profile: Path, lease: WorkspaceLease, plan: SessionPlan, linked: bool,
    cutoff: float, step: Callable[[str], None], *,
    active_pipeline: UploadPipelineLease | None = None,
    active_target: LinkedTargetLease | None = None,
) -> None:
    """Close one inactive reviewed capture under its original durable owners.

    Args:
        profile (Path): Existing uploader profile containing the pipeline lock.
        lease (WorkspaceLease): Exact stopped flight workspace and authoring lease.
        plan (SessionPlan): Original inspected and explicitly selected plan.
        linked (bool): Whether the saved local mode uses an exact linked target.
        cutoff (float): Unix timestamp of the explicit local closure.
        step (Callable[[str], None]): Receives the current fixed diagnostic stage.
        active_pipeline (UploadPipelineLease | None): Original live writer's
            pipeline lease held in its Force Finish publication fence, if any.
        active_target (LinkedTargetLease | None): Original live writer's lease
            for this exact linked binding, if held by the same publication fence.
    Returns:
        None: The original journal and plan have durable local terminal markers.
    """
    require_capacity_handoff_resolved(plan.directory)
    with ExitStack() as ownership:
        step('pipeline_lease')
        if active_pipeline is None:
            pipeline = UploadPipelineLease(profile)
            pipeline.acquire()
            ownership.callback(pipeline.release)
        else:
            if active_pipeline._native is None:
                raise RuntimeError('Active upload pipeline ownership is unavailable.')
            active_pipeline._native.verify()
        if linked:
            step('target_lease')
            if active_target is None:
                target = LinkedTargetLease(profile, plan.binding)
                target.acquire()
                ownership.callback(target.release)
            else:
                if active_target._native is None or active_target._binding != plan.binding:
                    raise RuntimeError('Active linked target ownership is unavailable.')
                active_target._native.verify()
        pristine_shell = False
        journal: WatchQueueStore | None = None
        step('workspace_and_plan')
        lease.verify()
        if (plan.directory.resolve(strict=True) != lease.root.resolve(strict=True) / plan.session_id
                or SessionPlan.load(plan.directory) != plan):
            raise ValueError('Retained flight plan changed during review.')
        step('journal_read')
        path = plan.directory / 'watch-drain.json'
        try:
            row = WatchQueueStore.read_journal(path)
        except FileNotFoundError:
            # The recorder plan may be created before the first photo journal.
            pass
        else:
            step('journal_validate')
            folder, recursive, scope = row.get('folder'), row.get('recursive'), row.get('scope', '')
            if (not isinstance(folder, str) or not Path(folder).is_absolute()
                    or type(recursive) is not bool or not isinstance(scope, str)
                    or (row.get('schema_version') == 2 and bool(scope) != linked)):
                raise ValueError('Retained capture boundary is unavailable.')
            journal = WatchQueueStore(path, plan.binding, Path(folder), recursive, scope=scope)
            journal.restore(for_close=True)
            step('journal_terminal_write')
            journal.force_finish(cutoff)
            pristine_shell = _is_pristine_unscanned_journal(journal)
        step('plan_terminal_write')
        plan.persist_abandoned(lease)
        if pristine_shell and journal is not None:
            step('empty_shell_scope_release')
            closed_plan = SessionPlan.load(plan.directory, check_queue=False)
            release_pristine_active_capture_scope(profile, closed_plan, journal)
        step('lease_release')


def _is_pristine_unscanned_journal(queue: WatchQueueStore) -> bool:
    """Recognize only an empty queue shell that never began source discovery.

    Args:
        queue (WatchQueueStore): Close-verified journal after Force Finish.
    Returns:
        bool: True when no baseline, scan, accepted item, or transport exists.
    """
    row = queue.data
    return (
        row.get('initial_captured') is False
        and all(row.get(field) == [] for field in (
            'initial', 'initial_sources', 'items', 'pending',
        ))
        and row.get('scan_generation') == 0
        and row.get('last_scan_at') == 0
        and row.get('last_change_scan_generation') == 0
        and row.get('recovery_intent') is None
        and row.get('approved_upload') is None
        and row.get('force_finished') is True
        and row.get('completed') is False
        and row.get('frozen') is True
        and type(row.get('cutoff')) in (int, float)
        and math.isfinite(float(row.get('cutoff', 0)))
        and row.get('cutoff', 0) > 0
        and row.get('force_finished_at') == row.get('cutoff')
    )


def verify_unfrozen_capture(
    lease: WorkspaceLease, record: WatcherContinuation,
) -> tuple[SessionPlan, WatchQueueStore]:
    """Verify exact restart evidence without consuming consent or opening a writer.

    Args:
        lease (WorkspaceLease): Current native flight owner.
        record (WatcherContinuation): Exact selected restart marker.
    Returns:
        tuple[SessionPlan, WatchQueueStore]: Original plan and ordered read-only queue.
    Raises:
        ValueError: The capture is terminal, ambiguous, or needs explicit review.
    """
    lease.verify()
    directory = lease.root / record.session_id
    if directory.is_symlink() or directory.resolve(strict=True).parent != lease.root.resolve(strict=True):
        raise ValueError('The accepted session could not be verified.')
    plan = SessionPlan.load(directory)
    path = directory / 'watch-drain.json'
    row = WatchQueueStore.read_journal(path)
    folder, recursive = row.get('folder'), row.get('recursive')
    if (plan.binding != record.binding or plan.completed or plan.abandoned or plan.local_only
            or not isinstance(folder, str) or not Path(folder).is_absolute()
            or type(recursive) is not bool or row.get('frozen') is not False
            or row.get('cutoff') != 0 or row.get('error')):
        raise ValueError('The Watcher queue needs review before updating.')
    queue = WatchQueueStore(path, plan.binding, Path(folder), recursive, scope=record.approved_scope)
    queue.restore(read_only=True)
    if (queue.force_finished or queue.data.get('retained_stop') is True
            or queue.data.get('order_verified') is not True
            or queue.data.get('recovery_intent') or queue.data.get('approved_upload')
            or any(item.state in ('uncertain', 'blocked', 'auth_required') for item in queue.items())):
        raise ValueError('The Watcher queue needs review before updating.')
    return plan, queue
