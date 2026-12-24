# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/imports/manual_upload.py
# Module Type: Windows Import Worker
# Purpose: Execute accepted manual imports through the shared durable upload pipeline.
# Responsibilities:
#   - Process one admitted import job while retaining its mode and pipeline leases.
#   - Persist item outcomes and bounded progress snapshots for the desktop.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own the background worker for accepted manual imports."""

import concurrent.futures
from dataclasses import replace
import copy
import logging
import os
import re
import shutil
import tempfile
import threading
import time
import uuid
from pathlib import Path
from queue import Full
from typing import Any, Dict, List, Optional, Tuple, TypedDict, Union

from .. import http_transport
from ..http_transport import GalleryKeyRedirectError, LINKED_INVENTORY_BATCH_SIZE, LocalThumbnail
from ..flight_jobs import ImportBindings, connection_binding
from ..import_ui_snapshot import ImportItemView, ImportProgressSnapshot, new_worker_generation
from ..linked_upload import LinkedTargetLease, LinkedThumbnail, LinkedUploadTarget, UploadPipelineLease, capture_linked_source, verify_linked_source
from ..localization import gettext_noop
from ..mode_admission import WorkKind
from ..mode_coordinator import CoordinatedWork, GuiModeOwner, ModeConfigPort, ModeCoordinatorError
from ..import_commands import (
    ImportCompletion, ImportEvents, can_rebuild_import_queue, read_verified_import_retry,
)
from ..models import (
    ImportItem, ImportJob, ITEM_ACTIVE_STATES, LEGACY_UPLOAD_UNCERTAIN_REASON,
    LINKED_UPLOAD_UNCERTAIN_REASON, RECOVERABLE_ITEM_STATES, JsonValue, PhotoUploadIdentity,
)
from ..state_store import (
    JobStateStore, TransientImportReadError, is_transient_local_read_error,
)
from ..watcher.health import WatchHealthFacts
from ..watcher.queue import WatchQueueItem, WatchQueueStore, WatchSource, observe_watch_source
from ..watcher import runtime, state as watcher_state
from ..watcher.state import ConfigStore, WatcherConfig, capture_worker_config
from ..watcher.workers import thumbnails
from ..watcher.workers.watcher import WatcherThread, WATCHER_UPDATE_PAUSE_POLL_SECONDS
from .policy import WATCHER_IMPORT_TREE_ROW_LIMIT

# Purpose: Recheck manual-upload stop state while thumbnails are being prepared.
# Type: float. Units: seconds. Scope: one ManualUploadThread thumbnail wait.
# Consumers: ManualUploadThread.run_with_client_thumbnails. Rationale: retain
# the existing 100 ms wake interval without busy polling pending futures.
MANUAL_THUMBNAIL_RESULT_POLL_SECONDS = 0.1

# Purpose: Observe the shared transport owner without releasing its pipeline lease.
# Type: float. Units: seconds. Scope: one Import FIFO worker's transport wait.
# Consumers: ManualUploadThread.consume_upload_fifo.
# Rationale: A quarter second keeps the waiting worker supervised without busy polling.
IMPORT_TRANSPORT_OWNER_WAIT_POLL_SECONDS = 0.25

# Purpose: Bound exact pause checkpoint retries after an uncertain local readback.
# Type: int. Units: save attempts. Scope: one Import worker's durable Pause.
# Consumers: ManualUploadThread._persist_requested_pause.
# Rationale: JobStateStore already retries one transient readback; two more exact
#   CAS attempts cover brief profile contention without repeating a verified write.
IMPORT_PAUSE_SAVE_ATTEMPTS = 3

# Purpose: Pace retries of an unconfirmed Import pause checkpoint.
# Type: float. Units: seconds. Scope: one persistent Pause operation.
# Consumers: ManualUploadThread._persist_requested_pause.
# Rationale: A quarter-second pause avoids a hot loop while keeping Pause responsive.
IMPORT_PAUSE_SAVE_RETRY_SECONDS = 0.25

# Purpose: Bound retries of transient reads for one exact Import recovery.
# Type: int. Units: read attempts. Scope: one Import recovery preparation.
# Consumers: prepare_paused_import_resume and read_running_import_recovery.
# Rationale: Three complete state, binding and FIFO observations cover two
#   short sharing interruptions without admitting missing or divergent evidence.
IMPORT_RESUME_READ_ATTEMPTS = 3

# Purpose: Pace transient exact-Import read retries while file owners release.
# Type: tuple[float, ...]. Units: seconds. Scope: one Import recovery preparation.
# Consumers: prepare_paused_import_resume and read_running_import_recovery.
# Rationale: Increasing 100 ms and 200 ms waits cover state, binding or FIFO reads.
IMPORT_RESUME_READ_RETRY_DELAYS_SECONDS = (0.1, 0.2)


class _ImportJobControlPayload(TypedDict):
    """Pause or resume event fields sent to the import interface.

    Attributes:
        generation (int): Worker generation owning the command result.
        paused (bool): Whether the worker is paused after this event.
    """

    generation: int
    paused: bool


class _ImportJobProgressPayload(TypedDict):
    """Progress event fields carrying one durable progress snapshot.

    Attributes:
        snapshot (ImportProgressSnapshot): Current bounded item and byte counts.
    """

    snapshot: ImportProgressSnapshot


class _ImportJobCompletedPayload(TypedDict):
    """Terminal worker event fields for the accepted import job.

    Attributes:
        generation (int): Worker generation that reached this boundary.
        cancelled (bool): Whether cancellation was durably committed.
        paused (bool): Whether a persistent pause was committed.
        needs_review (bool): Whether durable completion requires review.
    """

    generation: int
    cancelled: bool
    paused: bool
    needs_review: bool


class _ImportThumbnailFallbackPayload(TypedDict):
    """Fallback notice fields when local thumbnail preparation fails.

    Attributes:
        filename (str): Source filename associated with the fallback.
        reason (str): Local decoder or thumbnail preparation error detail.
    """

    filename: str
    reason: str


ImportStructuredPayload = Union[
    _ImportJobControlPayload,
    _ImportJobProgressPayload,
    _ImportJobCompletedPayload,
    _ImportThumbnailFallbackPayload,
]


class ManualUploadThread(threading.Thread):
    """
    Background worker for manual bulk uploads.

    The worker keeps manual uploading separate from watch-folder polling while
    reusing captured configuration, endpoint normalization, API-key headers, and
    multipart upload function. Client-side thumbnail generation is optional and
    runs in a worker pool before each image is uploaded.
    """

    def __init__(
        self,
        config: watcher_state.WatcherConfig,
        paths: List[Path],
        client_thumbnails: bool,
        thumbnail_workers: int,
        upload_workers: int,
        events: ImportEvents,
        job: Optional[ImportJob] = None,
        job_store: Optional[JobStateStore] = None,
        linked_target: Optional[LinkedUploadTarget] = None,
        gui_admission: Optional[Tuple[GuiModeOwner, ModeConfigPort]] = None,
        resume_paused: bool = False,
        resume_running: bool = False,
        record_initial_run: bool = False,
    ) -> None:
        """
        Create a manual upload worker.

        Args:
            config (WatcherConfig): Shared connection configuration captured
                from the UI.
            paths (List[Path]): Image paths selected by the user for manual
                upload.
            client_thumbnails (bool): Whether to generate responsive thumbnails
                on.
            thumbnail_workers (int): Process count used for local thumbnail
                work.
            upload_workers (int): Thread count used for concurrent HTTP
                uploads.
            events (ImportEvents): Thread-safe destination for status and
                structured lifecycle events.
            job (Optional[ImportJob]): Worker-owned durable job copy used for
                progress and restart recovery.
            job_store (Optional[JobStateStore]): Shared state store for job and
                activity persistence.
            linked_target (Optional[LinkedUploadTarget]): Captured delegated
                gallery, or None for the saved gallery API-key connection.
            gui_admission (Optional[Tuple[GuiModeOwner, ModeConfigPort]]): GUI
                owner and exact immutable worker configuration port.
            resume_paused (bool): Whether the operator explicitly authorized
                this worker to revalidate and resume the saved pause revision.
            resume_running (bool): Whether strict cold recovery admitted the
                exact previously running job and retained FIFO.
            record_initial_run (bool): Whether the exact newly admitted GUI Start
                may create the first cold-run marker after FIFO durability.

        Returns:
            None: Create a manual upload worker.
        """
        super().__init__(daemon=True)
        self.config = config
        self.linked_target = linked_target
        self._gui_admission = gui_admission
        self._gui_work: Optional[CoordinatedWork] = None
        self._linked_lease = (LinkedTargetLease(watcher_state.CONFIG_DIR, linked_target.binding())
                              if linked_target is not None else None)
        self.linked_state: Optional[watcher_state.LinkedUploadState] = None
        self.paths = paths
        self.client_thumbnails = client_thumbnails
        self.thumbnail_workers = watcher_state.resolve_thumbnail_worker_count(thumbnail_workers)
        # One delegated mutation at a time protects its durable write-ahead
        # marker and prevents same-target workers from racing recovery.
        self.upload_workers = (1 if linked_target is not None
                               else watcher_state.resolve_upload_worker_count(upload_workers))
        self.events = events
        self.stop_event = threading.Event()
        self._redirect_refused = threading.Event()
        self.pause_event = threading.Event()
        self._persistent_pause_requested = threading.Event()
        self._pause_committed = False
        self._resume_paused = resume_paused
        self._resume_running = resume_running
        if record_initial_run and (
                gui_admission is None or job_store is None or job is None
                or job.started_at != 0 or job.restart_state is not None
                or job.paused or resume_paused or resume_running):
            raise ValueError('Only a fresh admitted Import Start can record run intent.')
        self._initial_start_pending = record_initial_run
        self._cancel_requested = False
        self._cancel_committed = False
        self._dispatch_intent_lock = threading.Lock()
        self.uploaded = 0
        self.failed = 0
        self.skipped_existing = 0
        self.completed_uploads = 0
        self.progress_lock = threading.Lock()
        self.remote_inventory = http_transport.RemoteInventorySession(
            config.inventory_refresh_seconds, self.emit, linked_target,
            self._redirect_checkpoint if linked_target is None else None,
        )
        self.job = job
        self.job_store = job_store
        self.job_lock = threading.RLock()
        self.import_generation = new_worker_generation()
        self.import_job_id = job.id if job is not None else ""
        self._progress_lock = threading.Lock()
        self._progress_snapshot: ImportProgressSnapshot | None = None
        self._import_completion: ImportCompletion | None = None
        self._progress_rows: dict[int, ImportItemView] = {}
        self._dirty_job_items: set[int] = set()
        self._fifo_rebuild_allowed = False
        self._fifo_consumer: WatcherThread | None = None
        self.item_by_path: Dict[str, ImportItem] = {}
        self._job_item_indices: dict[int, int] = {}
        if self.job is not None:
            for index, item in enumerate(self.job.items):
                self.item_by_path[os.path.normcase(os.path.abspath(item.path))] = item
                self._job_item_indices[id(item)] = index


    def _redirect_checkpoint(self) -> None:
        """Reject another manual request after an unsafe redirect was refused.

        Returns:
            None: This batch has not observed an unsafe redirect.

        Raises:
            GalleryKeyRedirectError: This batch must retain unfinished sources.
        """
        if self._redirect_refused.is_set():
            raise GalleryKeyRedirectError('Gallery API redirect was refused.')
        work = getattr(self, '_gui_work', None)
        if work is not None:
            work.checkpoint()

    def _stop_for_unsafe_redirect(self, path: Path, *, mode_error: bool = False) -> None:
        """Retain one ambiguous item and stop new requests after a refusal.

        Args:
            path (Path): Local source whose outcome must be reviewed.
            mode_error (bool): True when mode evidence rather than a redirect failed.

        Returns:
            None: Marks the item unresolved and signals the batch to stop.
        """
        self._redirect_refused.set()
        self.stop_event.set()
        with self.progress_lock:
            self.failed += 1
            self.completed_uploads += 1
        reason = ('Upload mode could not be verified' if mode_error
                  else 'Gallery API redirect was refused')
        uncertain = (LINKED_UPLOAD_UNCERTAIN_REASON if self.linked_target is not None
                     else LEGACY_UPLOAD_UNCERTAIN_REASON)
        self.update_item(
            path, 'failed_permanent', uncertain,
        )
        self.emit('error', reason + '; import sources are retained.')

    def stop(self) -> None:
        """Cancel new dispatch while letting the current request settle.

        Returns:
            None: Signals cancellation of this exact Import worker.
        """
        with self._dispatch_intent_lock:
            self._cancel_requested = True
            self.stop_event.set()
            self.pause_event.clear()
            self._persistent_pause_requested.clear()

    def pause(self) -> None:
        """Pause submission of new work while in-flight requests finish.

        Returns:
            None: Signals the pause and queues the worker's lifecycle transition.
        """
        self.set_paused(True)
        self.emit("info", gettext_noop("Manual import paused. In-flight requests may still finish."))
        self.emit_structured(
            "job_control", {"generation": self.import_generation, "paused": True},
        )

    def resume(self) -> None:
        """Resume a previously paused manual import.

        Returns:
            None: Signals the resume and queues the worker's lifecycle transition.
        """
        self.set_paused(False)
        self.emit("info", gettext_noop("Manual import resumed."))
        self.emit_structured(
            "job_control", {"generation": self.import_generation, "paused": False},
        )

    def set_paused(self, paused: bool) -> None:
        """Gate submission when the presentation already owns the pause feedback.

        Args:
            paused (bool): True to pause new work or false to allow the next head.
        Returns:
            None: Updates only the shared worker flag, without staging another event.
        """
        with self._dispatch_intent_lock:
            if paused:
                self.pause_event.set()
            elif not self._persistent_pause_requested.is_set():
                self.pause_event.clear()

    def request_persistent_pause(self) -> bool:
        """Stop dispatch and request durable parking at the next FIFO boundary.

        Returns:
            bool: True when one persistent pause request was admitted.
        """
        if (self.job is None or self.job_store is None or self.job.paused
                or not self.job.recoverable()):
            return False
        with self._dispatch_intent_lock:
            if (self.stop_event.is_set()
                    or self._persistent_pause_requested.is_set()):
                return False
            self._persistent_pause_requested.set()
            self.pause_event.set()
        return True

    def _can_dispatch_current_import(self) -> bool:
        """Observe the exact operator intent before writing a dispatch marker.

        Returns:
            bool: True when this worker may admit its prepared head. Only
                the in-memory intent is protected by this short lock.
        """
        with self._dispatch_intent_lock:
            return not (self.stop_event.is_set() or self.pause_event.is_set())

    def wait_if_paused(self) -> bool:
        """Hold a volatile pause until the next accepted control command.

        Returns:
            bool: True to continue or false to finish cancellation or save Pause.
        """
        while (self.pause_event.is_set() and not self.stop_event.is_set()
               and not self._persistent_pause_requested.is_set()):
            self.stop_event.wait(0.1)
        return (not self.stop_event.is_set()
                and not self._persistent_pause_requested.is_set())

    def emit_structured(self, kind: str, payload: ImportStructuredPayload) -> None:
        """Send one typed UI event without letting worker threads touch Tk widgets.

        Args:
            kind (str): Event variant name such as job_control, job_progress,
                job_completed, or thumbnail_fallback.
            payload (ImportStructuredPayload): Fields for one supported event;
                progress carries an ImportProgressSnapshot.

        Returns:
            None: Enqueues the payload and job ID when present. A saturated
                queue leaves terminal delivery to the verified completion slot.
        """
        event = {"kind": kind, "payload": dict(payload)}
        if self.job is not None:
            event["job_id"] = self.job.id
        if kind == 'job_completed' and self.latest_import_completion() is not None:
            try:
                self.events.put_nowait(event)
            except Full:
                logging.debug('Import completion remains available for worker observation.')
        else:
            self.events.put(event)

    def item_for_path(self, path: Path) -> Optional[ImportItem]:
        """Return the durable item record associated with one local path.

        Args:
            path (Path): Local source path used by this worker.

        Returns:
            Optional[ImportItem]: Matching job item, or None when the path is
                not part of the accepted job.
        """
        return self.item_by_path.get(os.path.normcase(os.path.abspath(str(path))))

    def persist_job(self, *, complete_rows: bool = True) -> None:
        """Publish a bounded UI revision after the exact durable save succeeds.

        Args:
            complete_rows (bool): Include the complete visible prefix at start,
                cancellation and finish. Ordinary transitions send dirty rows.

        Returns:
            None: Queues a presentation revision after save and readback.

        Raises:
            OSError: The original durable job write or verification failed.
            ValueError: Job identity or durable item evidence could not be saved.
            RuntimeError: The accepted-work owner could not be acquired.
        """
        if self.job is None or self.job_store is None:
            return
        with self.job_lock:
            self.job_store.save_job(self.job)
            self._publish_progress_snapshot(complete_rows=complete_rows)

    def _publish_progress_snapshot(self, *, complete_rows: bool) -> None:
        """Publish the current persisted job without making another disk write.

        Args:
            complete_rows (bool): Include the full visible prefix when true.
        Returns:
            None: Queues one immutable progress revision for the UI owner.
        """
        if self.job is None:
            return
        previous = self._progress_snapshot
        snapshot = ImportProgressSnapshot.from_job(
            self.job,
            self.import_generation,
            previous.revision + 1 if previous is not None else 1,
            WATCHER_IMPORT_TREE_ROW_LIMIT,
            None if complete_rows or previous is None else frozenset(
                self._dirty_job_items,
            ),
        )
        with self._progress_lock:
            if snapshot.complete_rows:
                self._progress_rows.clear()
            self._progress_rows.update(
                (row.source_index, row) for row in snapshot.items
            )
            self._progress_snapshot = snapshot
        self._dirty_job_items.clear()
        self.emit_structured("job_progress", {"snapshot": snapshot})

    def _persist_requested_pause(self) -> bool:
        """Write and verify one exact paused snapshot after the FIFO settles.

        Returns:
            bool: True only when the exact pause revision is durable.
        Raises:
            OSError: A bounded exact write retry could not be completed.
            RuntimeError: Pause readback conflicts with the expected job snapshot.
            ValueError: Pause metadata or the accepted job changed.
        """
        if (self.job is None or self.job_store is None
                or not self._persistent_pause_requested.is_set()
                or self.stop_event.is_set()):
            return False
        with self.job_lock:
            before = self.job
            if before.paused or not before.recoverable():
                return False
            if type(self.client_thumbnails) is not bool:
                raise ValueError('Import thumbnail preference is malformed.')
            # The physical FIFO is settled. Its sole writer can reuse the
            # immutable item collection through the status-only replacement.
            expected_revision = before.pause_revision
            candidate = replace(
                before, paused=True, pause_revision=expected_revision + 1,
                pause_client_thumbnails=self.client_thumbnails,
            )

        confirmed = False
        last_error: Exception | None = None
        for attempt in range(IMPORT_PAUSE_SAVE_ATTEMPTS):
            try:
                self.job_store.save_job(
                    candidate, expected_pause_revision=expected_revision,
                )
                confirmed = True
                break
            except Exception as exc:  # noqa: BLE001
                last_error = exc
                try:
                    # The normal history loader can quarantine invalid JSON.
                    # Reconciliation must keep the literal accepted ledger in
                    # place when it cannot prove this exact durable checkpoint.
                    observed = next((
                        row for row in self.job_store.inspect_jobs_for_target_change()
                        if row.id == candidate.id
                    ), None)
                except Exception:  # noqa: BLE001
                    observed = None
                if observed is not None and observed.to_dict() == candidate.to_dict():
                    confirmed = True
                    break
                if observed is not None and observed.to_dict() != before.to_dict():
                    raise RuntimeError(
                        'Import pause state changed before it could be confirmed.',
                    ) from None
                if attempt + 1 < IMPORT_PAUSE_SAVE_ATTEMPTS:
                    time.sleep(IMPORT_PAUSE_SAVE_RETRY_SECONDS)
        if not confirmed:
            raise OSError('Import pause could not be confirmed.') from last_error

        with self.job_lock:
            self.job = candidate
            self._publish_progress_snapshot(complete_rows=True)
            self._pause_committed = True
        return True

    def _commit_explicit_resume(self, binding: str) -> None:
        """Clear Pause only under the worker's real upload and mode admission.

        Args:
            binding (str): Fingerprint of the currently admitted destination.
        Returns:
            None: The exact paused job is verified and reopened for dispatch.
        Raises:
            OSError: Accepted state cannot be read or published.
            ValueError: The paused revision, original order or source changed.
            RuntimeError: Admission or the persisted transition is unconfirmed.
        """
        if self.job is None or self.job_store is None or self._gui_work is None:
            raise ValueError('Resume requires the original accepted Import owner.')
        self._gui_work.checkpoint()
        saved = read_verified_import_retry(
            self.job_store, ImportBindings(watcher_state.CONFIG_DIR / 'flights'),
            self.job.id, binding=binding, generation=self.config._snapshot_token,
            approval=None, allow_paused=True,
        )
        # A failed validation leaves the existing Pause visible after teardown.
        self._pause_committed = saved.paused
        if not saved.paused or saved.to_dict() != self.job.to_dict():
            raise ValueError('The original Import pause changed before Resume.')
        paths, _uncertain = _verified_paused_import_sources(saved, binding, self.linked_target)
        if paths != self.paths or self.stop_event.is_set():
            raise ValueError('The original Import sources could not be resumed.')
        expected = saved.pause_revision
        saved.paused = False
        saved.pause_revision = expected + 1
        saved.finished_at = 0.0
        self.job_store.save_job(saved, expected_pause_revision=expected)
        # The accepted source objects and indices remain stable in this worker.
        self.job.paused = False
        self.job.pause_revision = saved.pause_revision
        self.job.finished_at = 0.0
        self._pause_committed = False

    def _recheck_running_import(self, upload_url: str) -> None:
        """Revalidate cold-run intent after the worker acquires all real owners.

        Args:
            upload_url (str): Exact normalized legacy endpoint or linked issuer.
        Returns:
            None: Keeps dispatch closed unless the accepted job and FIFO still match.
        Raises:
            OSError: Accepted job, binding or FIFO cannot be read.
            ValueError: The accepted running identity or source order changed.
        """
        if self.job is None or self.job_store is None:
            raise ValueError('Cold Import recovery requires its accepted job.')
        binding = (self.linked_target.binding() if self.linked_target is not None
                   else connection_binding(upload_url, self.config.api_key.strip()))
        scope = (self.linked_target.session.approved_scope()
                 if self.linked_target is not None else '')
        fresh = read_verified_import_retry(
            self.job_store, ImportBindings(watcher_state.CONFIG_DIR / 'flights'),
            self.job.id, binding=binding,
            generation=self.config._snapshot_token, approval=None,
            allow_running=True,
        )
        paths, uncertain = verified_running_import_sources(fresh, binding, scope)
        expected_paths = [Path(item.path) for item in fresh.items]
        if (uncertain or fresh.to_dict() != self.job.to_dict()
                or paths != expected_paths or self.paths != expected_paths
                or fresh.restart_client_thumbnails is not self.client_thumbnails):
            raise ValueError('The original running Import changed before dispatch.')

    def latest_import_projection(self) -> ImportProgressSnapshot | None:
        """Recover the complete bounded projection after a GUI revision gap.

        Returns:
            ImportProgressSnapshot | None: Latest saved revision with its rows,
                or None before any save. No job lock, disk or Tk is involved.
        """
        with self._progress_lock:
            snapshot = self._progress_snapshot
            if snapshot is None or snapshot.complete_rows:
                return snapshot
            return replace(
                snapshot, items=tuple(self._progress_rows.values()), complete_rows=True,
            )

    def latest_import_completion(self) -> ImportCompletion | None:
        """Return terminal evidence retained after physical lease cleanup.

        Returns:
            ImportCompletion | None: This generation's in-memory terminal state,
                or None until the worker has reached its cleanup boundary.
        """
        with self._progress_lock:
            return self._import_completion

    def latest_import_retry_health(self) -> WatchHealthFacts | None:
        """Project a live Import retry without reading its durable queue.

        Returns:
            WatchHealthFacts | None: Cached exact-head retry facts while the
                same active Import owns the retry, otherwise None.
        """
        if self.pause_event.is_set() or self.stop_event.is_set():
            return None
        facts = self.latest_import_health()
        return facts if facts is not None and facts.head_state == 'retry_wait' else None

    def latest_import_health(self) -> WatchHealthFacts | None:
        """Read cached FIFO health even while Pause is draining a request.

        Returns:
            WatchHealthFacts | None: Immutable worker observations without disk,
                queue locks or transport calls, or None before FIFO admission.
        """
        consumer = self._fifo_consumer
        return consumer.health_snapshot() if consumer is not None else None

    def update_item(
        self,
        path: Path,
        state: str,
        reason: str = "",
        file_hash: str = "",
        server_result: dict[str, JsonValue] | None = None,
        increment_attempt: bool = False,
        count_bytes: bool = False,
    ) -> None:
        """Apply one durable item transition and save the enclosing job.

        Args:
            path (Path): Accepted local source whose existing item is changed.
            state (str): Requested import state as validated by the item model.
            reason (str): Optional presentation detail about the transition.
            file_hash (str): Optional verified source digest.
            server_result (dict[str, JsonValue] | None): Server response fields from
                which the allowed receipt summary is retained.
            increment_attempt (bool): Record a dispatched transport attempt.
            count_bytes (bool): Advance durable byte progress on confirmation.

        Returns:
            None: Saves the changed item or leaves an unknown path alone.

        Raises:
            OSError: The required save or readback failed.
            ValueError: The transition or durable identity is invalid.
            RuntimeError: Durable accepted-work ownership is unavailable.
        """
        item = self.item_for_path(path)
        if item is None or self.job is None:
            return
        with self.job_lock:
            previous_state = item.state
            item.transition(state, reason)
            self._dirty_job_items.add(self._job_item_indices[id(item)])
            if file_hash:
                item.sha256 = file_hash
            if increment_attempt:
                item.attempt_count += 1
            if server_result is not None:
                allowed = {"uploaded", "scanned", "filenames", "client_thumbnails"}
                item.server_result = {key: value for key, value in server_result.items() if key in allowed}
            if count_bytes and previous_state != "confirmed":
                self.job.bytes_sent = min(self.job.bytes_total, self.job.bytes_sent + max(0, item.size))
        self.persist_job(complete_rows=False)

    def mark_remaining_cancelled(self) -> None:
        """Persist cancellation for work that never reached a terminal state.

        Returns:
            None: Marks active items cancelled and saves only when state changed.
        """
        if self.job is None:
            return
        changed = False
        with self.job_lock:
            for item in self.job.items:
                if item.state in ITEM_ACTIVE_STATES:
                    item.transition("cancelled", "Import cancelled before this item completed.")
                    changed = True
        if changed:
            self.persist_job()

    def finalize_job(self) -> None:
        """Persist the terminal batch while retaining all original ZIP sources.

        Returns:
            None: Finishes the job without deleting source or staged media.
        """
        if self.job is None:
            return
        if self.job_store is None:
            return
        with self.job_lock:
            previous_finished_at = self.job.finished_at
            previous_restart_state = self.job.restart_state
            self.job.finished_at = time.time()
            transition = None
            if self.job.restart_state == 'running':
                transition = 'cancel' if self._cancel_requested else 'finish'
                self.job.restart_state = (
                    'cancelled' if self._cancel_requested else 'finished'
                )
            try:
                if transition is None:
                    self.job_store.save_job(self.job)
                else:
                    self.job_store.save_job(self.job, run_transition=transition)
            except Exception:
                self.job.finished_at = previous_finished_at
                self.job.restart_state = previous_restart_state
                raise
            self._publish_progress_snapshot(complete_rows=True)
            if self._cancel_requested:
                self._cancel_committed = True
        # A local confirmed/duplicate state does not attest a durable
        # server image-operation receipt or prove absent historical work.
        # Keep extracted originals even when every item looks successful.
        if self.job.staging_dir:
            self.emit(
                "warning",
                gettext_noop(
                    "Import staging sources retained; safe automatic deletion "
                    "requires server-bound operation receipts."
                ),
            )
        if (self.linked_target is None and self.job.delete_source_zip_after_success
                and self.job.source_zip):
            self.emit(
                "warning",
                gettext_noop(
                    "Legacy upload cannot verify the destination for ZIP cleanup; "
                    "the source ZIP is retained."
                ),
            )


    def emit(self, level: str, message: str, *, wait: bool = True) -> None:
        """
        Send a status message to the GUI and persistent log.

        Args:
            level (str): Logging level name such as info, warning, or error.
            message (str): Human-readable status message.
            wait (bool): Wait for room during normal progress. Terminal
                diagnostics always reach the log and need no view to drain.

        Returns:
            None: Send a status message to the GUI and persistent log.
        """
        try:
            self.events.put((level, message), block=wait)
        except Full:
            logging.debug('Import terminal diagnostic remains available in the log.')
        log_method = getattr(logging, level if level in {"debug", "info", "warning", "error"} else "info")
        log_method(message)

    def run(self) -> None:
        """Retain the target lease throughout one manual import worker.

        Returns:
            None: Releases transport ownership and reports this generation's
                actual lifecycle outcome. Incomplete work remains recoverable.
        """
        pipeline = UploadPipelineLease(watcher_state.CONFIG_DIR)
        completed = False
        try:
            pipeline.acquire()
            if self._gui_admission is not None:
                owner, port = self._gui_admission
                kind = 'linked' if self.linked_target is not None else 'legacy'
                self._gui_work = owner.acquire(kind, port)
                self.remote_inventory.before_request = self._redirect_checkpoint
            if self.linked_target is not None:
                if self._linked_lease is None:
                    raise ValueError('Linked gallery lease is unavailable.')
                self._linked_lease.acquire()
                self.linked_state = watcher_state.LinkedUploadState(self.linked_target)
            self._run_owned()
            completed = True
        except (OSError, ValueError, RuntimeError) as exc:
            self.emit('error', f'Import cannot acquire safe recovery state: {exc}', wait=False)
        finally:
            cleanup_errors = []
            if self._linked_lease is not None:
                try:
                    self._linked_lease.release()
                except Exception as exc:  # noqa: BLE001
                    cleanup_errors.append(('target', type(exc).__name__))
            if self._gui_work is not None:
                try:
                    self._gui_work.close()
                except Exception as exc:  # noqa: BLE001
                    cleanup_errors.append(('mode', type(exc).__name__))
            try:
                pipeline.release()
            except Exception as exc:  # noqa: BLE001
                cleanup_errors.append(('pipeline', type(exc).__name__))
            if cleanup_errors:
                completed = False
                try:
                    self.emit(
                        'error', 'Import ownership cleanup needs recovery: '
                        + ', '.join(f'{owner}={error}'
                                    for owner, error in cleanup_errors),
                        wait=False,
                    )
                except Exception:  # noqa: BLE001
                    logging.exception('Import ownership cleanup report was lost.')
            if self.import_job_id:
                last_saved = self._progress_snapshot
                paused = self._pause_committed and not cleanup_errors
                completion = ImportCompletion(
                    self.import_job_id, self.import_generation,
                    self._cancel_requested and self._cancel_committed, paused,
                    not completed or last_saved is None or not paused and not last_saved.finished_at,
                )
                with self._progress_lock:
                    self._import_completion = completion
                self.emit_structured("job_completed", {
                    "generation": completion.generation,
                    "cancelled": completion.cancelled,
                    "paused": completion.paused,
                    "needs_review": completion.needs_review,
                })

    def _run_owned(self) -> None:
        """Run the selected manual upload mode under its captured owner.

        Returns:
            None: Records item outcomes without retrying ambiguous transfers.
        Raises:
            OSError: Accepted queue or receipt persistence could not be verified.
            ValueError: Accepted source, order or upload outcome needs review.
        """
        upload_url = (self.linked_target.issuer if self.linked_target is not None
                      else http_transport.normalize_upload_url(self.config.gallery_url))
        if (not upload_url
                or (self.linked_target is None and not self.config.api_key.strip())
                or (self.linked_target is not None
                    and not self.linked_target.session.can_upload())):
            if self._resume_running:
                raise ValueError(
                    'The original Import authorization is unavailable; review is required.',
                )
            reason = ('Linked gallery session expired; reconnect before continuing.'
                      if self.linked_target is not None
                      else 'Gallery URL and API key are required.')
            self.emit('error', reason)
            if self.job is not None and not self._resume_paused:
                for path in self.paths:
                    self.update_item(
                        path, 'failed_retryable' if self.linked_target is not None
                        else 'failed_permanent', reason,
                    )
                self.finalize_job()
            return
        if self.job is not None and self.job.paused and not self._resume_paused:
            raise ValueError('This Import requires explicit Resume.')
        if self._resume_running:
            self._recheck_running_import(upload_url)
        if (self.linked_target is not None and (
                self.job is None or self.job_store is None
                or any(self.item_for_path(path) is None for path in self.paths))):
            self.emit('error', gettext_noop('Linked import requires a durable item recovery record.'))
            return
        if self.linked_state is not None and self.linked_state.has_unresolved_upload():
            owned_photo = self._linked_photo_operation_witness()
            if owned_photo is None or self.linked_state.has_unresolved_upload(owned_photo=owned_photo):
                self.emit('error', LINKED_UPLOAD_UNCERTAIN_REASON)
                return
        if not self.paths:
            self.emit("warning", gettext_noop("No manual upload files were selected."))
            if self.job is not None:
                self.finalize_job()
            return

        if self._resume_paused:
            binding = (self.linked_target.binding() if self.linked_target is not None
                       else connection_binding(upload_url, self.config.api_key.strip()))
            self._commit_explicit_resume(binding)

        if self.job is not None:
            # Capture pre-dispatch authority before marking this invocation
            # started. Starting a fresh batch must not invalidate its order.
            self._fifo_rebuild_allowed = can_rebuild_import_queue(self.job)
            journal_path = (
                watcher_state.CONFIG_DIR / 'import-queues' / self.job.id
                / 'watch-drain.json'
            )
            if (not journal_path.exists()
                    and not self._fifo_rebuild_allowed):
                self.emit(
                    'error', 'Import queue order is missing; accepted sources '
                    'remain saved for review.',
                )
                return

        if self.job is not None and not self._resume_running:
            with self.job_lock:
                if self.job.started_at <= 0 and not self._initial_start_pending:
                    self.job.started_at = time.time()
                self.job.finished_at = 0.0
                for path in self.paths:
                    item = self.item_for_path(path)
                    if item is not None and item.state in RECOVERABLE_ITEM_STATES:
                        item.transition("queued")
            self.persist_job()

        self.emit("info", f"Manual upload started: {len(self.paths)} file(s).")
        self.emit("info", f"Upload endpoint: {upload_url}")
        self.emit("info", f"Remote inventory reconnect interval: {self.config.inventory_refresh_seconds:g} seconds.")

        try:
            self._run_fifo_import(upload_url)
            if (self._persistent_pause_requested.is_set()
                    and self._persist_requested_pause()):
                self.emit('info', gettext_noop(
                    'Manual import paused after the current upload settled.',
                ))
                return
        except (GalleryKeyRedirectError, ModeCoordinatorError) as exc:
            self._redirect_refused.set()
            self.stop_event.set()
            reason = ('Upload mode could not be verified' if isinstance(exc, ModeCoordinatorError)
                      else 'Gallery API redirect was refused')
            self.emit('error', reason + '; import sources are retained.')
        # A refused durable witness must leave the accepted job unfinished.
        # Only a settled FIFO or an explicit stop reaches terminal publication.
        if self.stop_event.is_set():
            self.mark_remaining_cancelled()
        self.finalize_job()

        if self.stop_event.is_set():
            self.emit("info", f"Manual upload stopped: uploaded={self.uploaded}, skipped_existing={self.skipped_existing}, failed={self.failed}.")
        else:
            self.emit("info", f"Manual upload finished: uploaded={self.uploaded}, skipped_existing={self.skipped_existing}, failed={self.failed}.")


    def _run_fifo_import(self, upload_url: str) -> None:
        """Use the same head-only consumer for imports, including staged ZIP images.

        The Import consumer uses a private config snapshot with watched-source
        deletion disabled; the saved preference remains available to Watcher.

        Args:
            upload_url (str): Captured legacy endpoint or linked issuer.

        Returns:
            None: Retains order, backoff and unknown results in the accepted job queue.

        Raises:
            OSError: Accepted source or durable job/queue evidence is unavailable.
            ValueError: Job identity or immutable source selection changed.
        """
        if self.job is None or self.job_store is None:
            raise ValueError('Import requires a durable accepted job.')
        binding = (self.linked_target.binding() if self.linked_target is not None
                   else connection_binding(upload_url, self.config.api_key.strip()))
        scope = (self.linked_target.session.approved_scope()
                 if self.linked_target is not None else '')
        journal = _import_queue_for_binding(self.job, binding, self.linked_target)
        if journal.path.exists():
            journal.restore()
        else:
            if not self._fifo_rebuild_allowed:
                raise ValueError('Accepted Import order needs review before retry.')
            journal.initialize([])
            observations: List[WatchSource] = []
            for original in self.job.items:
                try:
                    observed = observe_watch_source(Path(original.path), time.time())
                except OSError:
                    observed = WatchSource(original.path, '', original.size,
                                           self.job.created_at, 0.0,
                                           time.time(), 'accepted_import_order')
                observations.append(observed)
            journal.reconcile(observations)
        if self._initial_start_pending:
            _verify_initial_import_fifo(self.job, journal)
            if self.stop_event.is_set() and not self._cancel_requested:
                raise ValueError('Import was stopped before its first durable run intent.')
            with self.job_lock:
                self.job.started_at = time.time()
                self.job.finished_at = 0.0
                self.job.restart_state = 'running'
                self.job.restart_client_thumbnails = self.client_thumbnails
                self.job_store.save_job(self.job, run_transition='start')
                self._initial_start_pending = False
                self._publish_progress_snapshot(complete_rows=True)
        elif self._resume_running:
            # The worker rechecked this exact job and FIFO under its ordinary
            # physical, mode and destination leases before entering this method.
            verified_paths, ambiguous = verified_running_import_sources(
                self.job, binding, scope,
            )
            if ambiguous or verified_paths != self.paths:
                raise ValueError('The running Import FIFO changed before dispatch.')
        # Import-selected originals are retained independently of the Watcher
        # preference. Keep the saved/shared config unchanged for later Watcher
        # sessions and give this consumer an Import-specific snapshot.
        consumer_config = replace(self.config, delete_uploaded_files=False)
        consumer = WatcherThread(consumer_config, self.events, self.linked_target,
                                 once_work=self._gui_work)
        consumer._queue = journal
        consumer._admission_lock = journal.lock
        consumer.state = self.linked_state
        consumer.remote_inventory = self.remote_inventory
        consumer.stop_event = self.stop_event
        consumer._dispatch_permitted = self._can_dispatch_current_import
        consumer._client_thumbnail_preference = self.client_thumbnails
        consumer._expected_source_hashes = {item.path: item.sha256 for item in self.job.items}
        # The accepted static selection needs no second producer. This owning
        # worker already holds both native leases through consumer completion.
        consumer._producer_thread = threading.current_thread()
        self._fifo_consumer = consumer
        completed = {item.id for item in self.job.items
                     if item.state in ('confirmed', 'skipped_duplicate')}

        def dispatched() -> None:
            """Persist the current import attempt before its single HTTP request.

            Returns:
                None: Updates only the accepted head, retaining the shared queue marker.
            """
            item = journal.head()
            if item is None:
                raise ValueError('Import dispatch has no queue head.')
            self.update_item(Path(item.source.path), 'uploading',
                             file_hash=item.sha256, increment_attempt=True)

        def acknowledged(payload: Dict[str, JsonValue]) -> None:
            """Retain a validated live reply in the existing accepted import owner.

            Args:
                payload (Dict[str, JsonValue]): Validated upload counts, image IDs,
                    filenames, scanner evidence and optional thumbnail summaries.

            Returns:
                None: Publishes the job acknowledgement before advancing its FIFO.
            """
            item = journal.head()
            if item is None:
                raise ValueError('Import acknowledgement has no queue head.')
            self.update_item(Path(item.source.path), 'confirmed', file_hash=item.sha256,
                             server_result=payload, count_bytes=True)

        consumer._dispatch_observer = dispatched
        consumer._ack_observer = acknowledged
        try:
            while not self.stop_event.is_set():
                if not self.wait_if_paused():
                    break
                head = journal.head()
                if head is None:
                    break
                source_item = self.item_for_path(Path(head.source.path))
                if source_item is None:
                    raise ValueError('FIFO source is absent from the accepted import.')
                if source_item.state in ('confirmed', 'skipped_duplicate'):
                    result = source_item.server_result
                    uploaded, scanned = result.get('uploaded'), result.get('scanned')
                    if (source_item.state != 'confirmed'
                            or source_item.attempt_count <= 0
                            or re.fullmatch(r'[0-9a-f]{64}', source_item.sha256) is None
                            or (head.sha256 and head.sha256 != source_item.sha256)
                            or type(uploaded) is not int or uploaded != 1
                            or type(scanned) is not int or scanned < 0):
                        raise ValueError(
                            'The saved Import outcome lacks a matching upload receipt; '
                            'review is required.',
                        )
                    if head.photo_operation_gallery_id:
                        _verify_import_photo_receipt(head, result)
                    # The accepted job acknowledgement was saved before its
                    # queue acknowledgement. Recover it locally, never by
                    # starting another transfer or treating inventory as proof.
                    journal.update(
                        head, state='acknowledged', sha256=source_item.sha256,
                        disposition='uploaded', reason='', next_retry_at=0.0,
                    )
                    continue
                if source_item.sha256 and head.sha256 and source_item.sha256 != head.sha256:
                    journal.update(head, state='blocked', phase='source',
                                   reason='Accepted import source bytes changed; review required.')
                # One head per iteration also honors Pause before B starts
                # inventory; the capture consumer's multi-head scan is not
                # needed for this static accepted selection.
                consumer._consume_head(Path(head.source.path).parent, upload_url)
                for item in journal.items():
                    original = self.item_for_path(Path(item.source.path))
                    if item.state != 'acknowledged' or original.id in completed:
                        continue
                    if original.state != 'confirmed':
                        self.update_item(Path(item.source.path), 'skipped_duplicate',
                                         'Confirmed content already exists on this target.',
                                         file_hash=item.sha256)
                        self.skipped_existing += 1
                    else:
                        self.uploaded += 1
                    self.completed_uploads += 1
                    completed.add(original.id)
                current = journal.head()
                if current is not None and (
                        current.state in ('auth_required', 'blocked')
                        or (current.state == 'uncertain' and not current.photo_operation_gallery_id)):
                    self.failed += 1
                    self.update_item(Path(current.source.path), 'failed_permanent',
                                     (LINKED_UPLOAD_UNCERTAIN_REASON if self.linked_target is not None
                                      else LEGACY_UPLOAD_UNCERTAIN_REASON)
                                     if current.state == 'uncertain' else current.reason,
                                     file_hash=current.sha256)
                    self.emit('error', current.reason)
                    break
                if self._persistent_pause_requested.is_set():
                    break
                self.stop_event.wait(WATCHER_UPDATE_PAUSE_POLL_SECONDS)
        finally:
            pending = consumer._pending_transport
            if pending is not None:
                reported_wait = False
                while not pending.wait(IMPORT_TRANSPORT_OWNER_WAIT_POLL_SECONDS):
                    if not reported_wait:
                        reported_wait = True
                        self.emit('warning', gettext_noop(
                            'Import is waiting for its original upload transport to finish; writer ownership is retained.'
                        ))
            self._fifo_consumer = None

    def _linked_photo_operation_witness(self) -> tuple[str, str, str] | None:
        """Identify at most one unresolved operation owned by this accepted Import.

        Returns:
            tuple[str, str, str] | None: Exact current path, digest and operation
                ID, or None when this worker cannot observe the pending marker.
        """
        job = self.job
        target = self.linked_target
        if job is None or target is None:
            return None
        journal = _import_queue_for_binding(job, target.binding(), target)
        try:
            journal.restore(read_only=True)
        except FileNotFoundError:
            return None
        head = journal.head()
        if (head is None or not head.photo_operation_reserved
                or head.photo_operation_gallery_id != target.gallery_id):
            return None
        item = self.item_for_path(Path(head.source.path))
        if item is None or item.sha256 != head.sha256 or item.size != head.source.size:
            return None
        return head.source.path, head.sha256, head.item_id

    def preload_remote_inventory(self, upload_url: str) -> None:
        """
        Ask the gallery which selected files are already present before a batch.

        Args:
            upload_url (str): Normalized PHP Gallery upload endpoint.

        Returns:
            None: Ask the gallery which selected files are already present
                before a batch.
        """
        candidates: List[Dict[str, Any]] = []
        for path in self.paths:
            if self.stop_event.is_set():
                return
            try:
                candidates.append(http_transport.inventory_candidate(path))
            except OSError as exc:
                self.emit("warning", f"Cannot include {path.name} in remote inventory preload: {exc}")
        if candidates:
            if self.linked_target is not None:
                for start in range(0, len(candidates), LINKED_INVENTORY_BATCH_SIZE):
                    chunk = candidates[start:start + LINKED_INVENTORY_BATCH_SIZE]
                    if not self.remote_inventory.refresh(
                        upload_url, self.config.api_key.strip(), chunk, force=True,
                    ):
                        self.emit('warning', gettext_noop('Linked inventory preload incomplete; individual files will be rechecked.'))
                        break
            else:
                self.remote_inventory.refresh(upload_url, self.config.api_key.strip(), candidates, force=True)

    def remote_skip_before_work(self, upload_url: str, path: Path, file_hash: str, size: int) -> bool:
        """
        Return whether an upload should be skipped because the gallery has it.

        Args:
            upload_url (str): Normalized PHP Gallery upload endpoint.
            path (Path): Local image path being considered.
            file_hash (str): SHA-256 hash of the local image.
            size (int): Local file size in bytes.

        Returns:
            bool: True when the remote gallery confirms the file already
                exists.
        """
        candidate = http_transport.inventory_candidate(path, file_hash, size)
        refreshed = self.remote_inventory.refresh(
            upload_url, self.config.api_key.strip(), [candidate],
            force=True,
        )
        if self.linked_target is not None and not refreshed:
            raise RuntimeError('Linked gallery inventory is unavailable.')
        if not refreshed or not self.remote_inventory.has_hash(file_hash):
            return False
        with self.progress_lock:
            self.skipped_existing += 1
            self.completed_uploads += 1
        self.update_item(path, "skipped_duplicate", "Gallery inventory already contains this content.", file_hash=file_hash)
        self.emit("info", f"Skipped already present on gallery: {path.name}")
        return True


    def run_with_server_thumbnails(self, upload_url: str) -> None:
        """
        Upload selected originals and ask PHP Gallery to create thumbnails.

        This mode keeps the upload executor structure used by the client-thumbnail
        pipeline, but the resolved network worker count is one. PHP Gallery already
        serializes mutations for one gallery, so concurrent requests would only hold
        extra PHP workers and can starve normal gallery page requests on shared hosting.

        Args:
            upload_url (str): Normalized PHP Gallery upload endpoint.

        Returns:
            None: Upload selected originals and ask PHP Gallery to create
                thumbnails.
        """
        self.emit("info", f"Uploading with {self.upload_workers} upload thread(s).")
        with concurrent.futures.ThreadPoolExecutor(max_workers=self.upload_workers) as executor:
            pending: Dict[concurrent.futures.Future[None], Path] = {}
            path_iterator = iter(enumerate(self.paths, start=1))
            queue_limit = max(1, self.upload_workers * 2)

            def submit_next() -> bool:
                """
                Submit one server-thumbnail upload when input remains.

                Returns:
                    bool: True when an upload task was queued.
                """
                if not self.wait_if_paused():
                    return False
                try:
                    index, path = next(path_iterator)
                except StopIteration:
                    return False
                self.update_item(path, "queued")
                future = executor.submit(self.upload_one, upload_url, path, index, [], None, True)
                pending[future] = path
                return True

            for _ in range(queue_limit):
                if not submit_next():
                    break

            while pending:
                if self.stop_event.is_set():
                    return
                done, _ = concurrent.futures.wait(pending.keys(), timeout=0.2, return_when=concurrent.futures.FIRST_COMPLETED)
                if not done:
                    continue
                for future in done:
                    pending.pop(future)
                    try:
                        future.result()
                    except Exception as exc:  # noqa: BLE001
                        with self.progress_lock:
                            self.failed += 1
                        self.emit("error", f"Manual upload worker crashed: {exc}")
                    if not self.stop_event.is_set():
                        submit_next()


    def run_with_client_thumbnails(self, upload_url: str) -> None:
        """
        Generate thumbnails in separate processes and upload in parallel threads.

        This is a producer-consumer pipeline tuned for large manual batches. CPU
        heavy resize and encode work runs in a ProcessPoolExecutor so Windows can
        schedule it across many CPU cores. Network-bound multipart uploads run in
        a separate ThreadPoolExecutor. Thumbnail generation, uploading, and temp
        file cleanup overlap, but both queues remain bounded so a 500-photo batch
        does not fill the disk with completed thumbnail sets waiting to upload.

        Args:
            upload_url (str): Normalized PHP Gallery upload endpoint.

        Returns:
            None: Generate thumbnails in separate processes and upload in
                parallel threads.
        """
        if not runtime.local_thumbnail_supported():
            self.emit("warning", gettext_noop("Local thumbnails are unavailable; falling back to server-side thumbnail generation."))
            self.run_with_server_thumbnails(upload_url)
            return

        temp_root = Path(tempfile.mkdtemp(prefix="php_gallery_thumbs_"))
        try:
            thumbnail_executor = concurrent.futures.ProcessPoolExecutor(max_workers=self.thumbnail_workers)
        except BaseException:
            shutil.rmtree(temp_root, ignore_errors=True)
            raise
        try:
            upload_executor = concurrent.futures.ThreadPoolExecutor(max_workers=self.upload_workers)
        except BaseException:
            try:
                thumbnail_executor.shutdown(wait=True, cancel_futures=True)
            finally:
                shutil.rmtree(temp_root, ignore_errors=True)
            raise
        pending_thumbnails: Dict[concurrent.futures.Future[List[LocalThumbnail]], Tuple[int, Path, str, str]] = {}
        pending_uploads: Dict[concurrent.futures.Future[None], Tuple[Path, Path]] = {}
        path_iterator = iter(enumerate(self.paths, start=1))
        thumbnail_queue_limit = max(1, self.thumbnail_workers * 2)
        upload_queue_limit = max(1, self.upload_workers * 2)

        def submit_next_thumbnail() -> bool:
            """
            Submit one thumbnail job to the process pool when input remains.

            Files already confirmed by the remote gallery are consumed here
            without starting local thumbnail generation. The loop continues until
            it either queues real work or exhausts the selected file list.

            Returns:
                bool: True when a thumbnail task was submitted.
            """
            while not self.stop_event.is_set():
                if not self.wait_if_paused():
                    return False
                try:
                    index, path = next(path_iterator)
                except StopIteration:
                    return False
                try:
                    self.update_item(path, "hashing")
                    file_hash = http_transport.sha256_file(path)
                    size = path.stat().st_size
                except OSError as exc:
                    with self.progress_lock:
                        self.failed += 1
                        self.completed_uploads += 1
                    self.update_item(path, "failed_permanent", f"Cannot read source file: {exc}")
                    self.emit("error", f"Cannot read {path.name}: {exc}")
                    continue
                try:
                    if (self.linked_target is None
                            and self.remote_skip_before_work(upload_url, path, file_hash, size)):
                        continue
                except RuntimeError as exc:
                    with self.progress_lock:
                        self.failed += 1
                        self.completed_uploads += 1
                    self.update_item(path, 'failed_retryable', str(exc))
                    self.emit('error', f'Linked inventory unavailable for {path.name}.')
                    self.stop_event.set()
                    return False
                client_upload_id = uuid.uuid4().hex
                self.update_item(path, "staged", file_hash=file_hash)
                if self.linked_target is not None:
                    future = thumbnail_executor.submit(
                        thumbnails.generate_linked_thumbnails, path, temp_root, client_upload_id, file_hash,
                    )
                else:
                    future = thumbnail_executor.submit(thumbnails.generate_local_thumbnails, path, temp_root, client_upload_id)
                pending_thumbnails[future] = (index, path, client_upload_id, file_hash)
                return True
            return False

        def submit_upload(
            path: Path,
            index: int,
            thumbnails: List[LocalThumbnail],
            client_upload_id: Optional[str],
            create_server_thumbnails: bool,
            cleanup_dir: Path,
            expected_sha256: str,
        ) -> None:
            """
            Submit one upload job to the upload thread pool.

            Args:
                path (Path): Original image path to upload.
                index (int): One-based item index for progress messages.
                thumbnails (List[LocalThumbnail]): Local thumbnail files to
                    include in the request.
                client_upload_id (Optional[str]): Request-local ID mapping
                    thumbnails to the.
                create_server_thumbnails (bool): Whether the server should
                    generate.
                cleanup_dir (Path): Temporary directory to delete after upload.
                expected_sha256 (str): Hash captured before thumbnail generation.

            Returns:
                None: Submit one upload job to the upload thread pool.
            """
            if not self.wait_if_paused():
                return
            self.update_item(path, "queued")
            future = upload_executor.submit(
                self.upload_one,
                upload_url,
                path,
                index,
                thumbnails,
                client_upload_id,
                create_server_thumbnails,
                expected_sha256 if self.linked_target is not None else '',
            )
            pending_uploads[future] = (path, cleanup_dir)

        def drain_completed_uploads(wait_for_one: bool) -> None:
            """
            Collect completed upload jobs and remove their temp directories.

            Args:
                wait_for_one (bool): When True, wait until at least one upload
                    has.

            Returns:
                None: Collect completed upload jobs and remove their temp
                    directories.
            """
            if not pending_uploads:
                return
            timeout = None if wait_for_one else 0
            done, _ = concurrent.futures.wait(
                pending_uploads.keys(),
                timeout=timeout,
                return_when=concurrent.futures.FIRST_COMPLETED,
            )
            for future in done:
                _path, cleanup_dir = pending_uploads.pop(future)
                try:
                    future.result()
                except Exception as exc:  # noqa: BLE001
                    with self.progress_lock:
                        self.failed += 1
                    self.emit("error", f"Manual upload worker crashed: {exc}")
                finally:
                    shutil.rmtree(cleanup_dir, ignore_errors=True)

        try:
            for _ in range(thumbnail_queue_limit):
                if not submit_next_thumbnail():
                    break

            self.emit(
                "info",
                f"Generating thumbnails with {self.thumbnail_workers} worker process(es) and uploading with {self.upload_workers} thread(s).",
            )

            while pending_thumbnails or pending_uploads:
                if self.stop_event.is_set():
                    return

                while len(pending_uploads) >= upload_queue_limit:
                    drain_completed_uploads(wait_for_one=True)
                    if self.stop_event.is_set():
                        return

                drain_completed_uploads(wait_for_one=False)

                if not pending_thumbnails:
                    drain_completed_uploads(wait_for_one=True)
                    continue

                done, _ = concurrent.futures.wait(
                    pending_thumbnails.keys(),
                    timeout=MANUAL_THUMBNAIL_RESULT_POLL_SECONDS,
                    return_when=concurrent.futures.FIRST_COMPLETED,
                )
                if not done:
                    continue

                for future in done:
                    index, path, client_upload_id, expected_sha256 = pending_thumbnails.pop(future)
                    thumbnail_dir = temp_root / client_upload_id
                    try:
                        thumbnails = future.result()
                        self.emit("info", f"Generated {len(thumbnails)} thumbnail file(s) for {path.name}.")
                        submit_upload(path, index, thumbnails, client_upload_id, False, thumbnail_dir, expected_sha256)
                    except Exception as exc:  # noqa: BLE001
                        if self.linked_target is not None:
                            self.update_item(path, 'failed_retryable', str(exc))
                            self.emit('error', f'Linked thumbnail generation failed for {path.name}.')
                            self.stop_event.set()
                            continue
                        self.emit("warning", f"Local thumbnails failed for {path.name}; asking server to create them: {exc}")
                        self.emit_structured("thumbnail_fallback", {"filename": path.name, "reason": str(exc)})
                        submit_upload(path, index, [], None, True, thumbnail_dir, expected_sha256)

                    if not self.stop_event.is_set() and len(pending_thumbnails) < thumbnail_queue_limit:
                        submit_next_thumbnail()

            drain_completed_uploads(wait_for_one=False)
        finally:
            try:
                thumbnail_executor.shutdown(wait=True, cancel_futures=True)
            finally:
                try:
                    upload_executor.shutdown(wait=True, cancel_futures=True)
                finally:
                    for _path, cleanup_dir in list(pending_uploads.values()):
                        shutil.rmtree(cleanup_dir, ignore_errors=True)
                    shutil.rmtree(temp_root, ignore_errors=True)


    def upload_one(
        self,
        upload_url: str,
        path: Path,
        index: int,
        thumbnails: List[LocalThumbnail],
        client_upload_id: Optional[str],
        create_server_thumbnails: bool,
        expected_sha256: str = '',
    ) -> None:
        """
        Upload one original, optionally with locally generated thumbnails.

        Args:
            upload_url (str): Normalized PHP Gallery upload endpoint.
            path (Path): Original image path to upload.
            index (int): One-based item index for status messages.
            thumbnails (List[LocalThumbnail]): Local thumbnail files to submit
                with the original.
            client_upload_id (Optional[str]): Request-local ID mapping
                derivatives to this original.
            create_server_thumbnails (bool): Whether PHP Gallery should
                generate thumbnails.
            expected_sha256 (str): Source hash before linked thumbnail work,
                or empty when no linked snapshot was generated.

        Returns:
            None: Records a confirmed, skipped or failed disposition; retains
                an unknown original excluded from dispatch after review.
        """
        if not self.wait_if_paused():
            return
        candidate: Optional[Dict[str, Any]] = None
        linked_send_started = False
        legacy_send_started = False
        try:
            self.update_item(path, "hashing")
            file_hash = http_transport.sha256_file(path)
            if self.linked_target is not None and expected_sha256 and file_hash != expected_sha256:
                raise ValueError('Source changed during linked thumbnail generation.')
            size = path.stat().st_size
            linked_source = (capture_linked_source(path, file_hash, size)
                             if self.linked_target is not None else None)
            candidate = http_transport.inventory_candidate(path, file_hash, size)
            if (self.linked_state is not None
                    and self.linked_state.has_unresolved_upload()):
                self.update_item(path, 'failed_permanent', LINKED_UPLOAD_UNCERTAIN_REASON)
                self.emit('error', LINKED_UPLOAD_UNCERTAIN_REASON)
                self.stop_event.set()
                return
            if (self.linked_state is not None
                    and self.linked_state.has_uncertain_source(path, file_hash)):
                with self.progress_lock:
                    self.failed += 1
                    self.completed_uploads += 1
                self.update_item(path, 'failed_permanent', LINKED_UPLOAD_UNCERTAIN_REASON)
                self.emit('warning', f'Kept {path.name}; its prior upload remains uncertain.')
                return
            inventory_ready = self.remote_inventory.refresh(
                upload_url, self.config.api_key.strip(), [candidate],
                force=True,
            )
            if self.linked_target is not None and not inventory_ready:
                raise RuntimeError('Linked gallery inventory is unavailable.')
            if inventory_ready and self.remote_inventory.has_hash(file_hash):
                if linked_source is not None:
                    verify_linked_source(linked_source)
                with self.progress_lock:
                    self.skipped_existing += 1
                    self.completed_uploads += 1
                self.update_item(path, "skipped_duplicate", "Gallery inventory already contains this content.", file_hash=file_hash)
                self.emit("info", f"Skipped already present on gallery: {path.name}")
                return

            if not self.wait_if_paused():
                return
            if self.linked_state is not None:
                # Share the write-ahead marker with watcher and future imports.
                self.linked_state.mark_uncertain(path, file_hash)
            self.update_item(
                path, 'failed_permanent' if self.linked_target is not None else 'uploading',
                LINKED_UPLOAD_UNCERTAIN_REASON if self.linked_target is not None else '',
                file_hash=file_hash, increment_attempt=True,
            )
            self.emit("info", f"Uploading {index}/{len(self.paths)}: {path.name}")
            if self.linked_target is not None:
                # The durable item marker precedes all network side effects.
                linked_send_started = True
                self._redirect_checkpoint()
                payload = self.linked_target.upload(
                    path, create_server_thumbnails, file_hash,
                    tuple(LinkedThumbnail(item.path, item.size, item.format)
                          for item in thumbnails), client_upload_id or '',
                )
                self.linked_state.mark_uploaded(path, file_hash, size, payload)
            else:
                legacy_send_started = True
                payload = http_transport.multipart_upload(
                    upload_url,
                    self.config.api_key.strip(),
                    path,
                    create_server_thumbnails,
                    thumbnails=thumbnails,
                    client_upload_id=client_upload_id,
                    before_request=self._redirect_checkpoint,
                    expected_sha256=file_hash, expected_size=size,
                    single_dispatch=True,
                    selected_endpoint=self.remote_inventory.resolved_endpoint,
                )
            with self.progress_lock:
                self.uploaded += int(payload.get("uploaded", 0) or 0)
                self.completed_uploads += 1
            self.update_item(path, "confirmed", file_hash=file_hash, server_result=payload, count_bytes=True)
            installed = 0
            failed_thumbnails = 0
            thumbnail_errors: List[str] = []
            client_result = payload.get("client_thumbnails")
            if isinstance(client_result, dict):
                installed = int(client_result.get("installed", 0) or 0)
                failed_thumbnails = int(client_result.get("failed", 0) or 0)
                raw_errors = client_result.get("errors")
                if isinstance(raw_errors, list):
                    thumbnail_errors = [str(item) for item in raw_errors[:3]]
            renamed = int(payload.get("renamed", 0) or 0)
            self.emit("info", f"Uploaded {path.name}: uploaded={payload.get('uploaded', 0)}, scanned={payload.get('scanned', 0)}, renamed={renamed}, client_thumbnails={installed}")
            rename_failures = payload.get("rename_failures")
            if isinstance(rename_failures, list) and rename_failures:
                self.emit("warning", f"Upload succeeded but automatic rename policy was not fully enforced for {path.name}: {'; '.join(str(item) for item in rename_failures[:3])}")
            if failed_thumbnails or thumbnail_errors:
                details = "; ".join(thumbnail_errors) if thumbnail_errors else "no detailed server message"
                self.emit("warning", f"Client thumbnails were partially rejected for {path.name}: failed={failed_thumbnails}; {details}. Server-side generation remains authoritative.")
        except (GalleryKeyRedirectError, ModeCoordinatorError) as exc:
            # A redirect can arrive after an original was accepted; never turn
            # that ambiguous result into an automatic retry or confirmation.
            self._stop_for_unsafe_redirect(path, mode_error=isinstance(exc, ModeCoordinatorError))
        except Exception as exc:  # noqa: BLE001
            if self.linked_target is not None:
                with self.progress_lock:
                    self.failed += 1
                    self.completed_uploads += 1
                if linked_send_started:
                    if candidate is not None and self.linked_state is not None:
                        try:
                            self.linked_state.mark_uncertain(
                                path, str(candidate.get('sha256', '')),
                            )
                        except (OSError, ValueError):
                            self.emit('error', gettext_noop('Linked recovery marker could not be refreshed.'))
                    self.update_item(path, 'failed_permanent', LINKED_UPLOAD_UNCERTAIN_REASON)
                    self.emit('error', LINKED_UPLOAD_UNCERTAIN_REASON)
                else:
                    self.update_item(path, 'failed_retryable', str(exc))
                    self.emit('error', f'Linked upload could not start: {exc}')
                self.stop_event.set()
                return
            if legacy_send_started:
                with self.progress_lock:
                    self.failed += 1
                    self.completed_uploads += 1
                self.update_item(path, 'failed_permanent', LEGACY_UPLOAD_UNCERTAIN_REASON)
                self.emit('error', LEGACY_UPLOAD_UNCERTAIN_REASON)
                self.stop_event.set()
                return
            try:
                if (
                    candidate is not None
                    and http_transport.upload_failure_needs_inventory_reconciliation(exc)
                    and self.remote_inventory.confirm_after_failure(upload_url, self.config.api_key.strip(), candidate)
                ):
                    with self.progress_lock:
                        self.skipped_existing += 1
                        self.completed_uploads += 1
                    file_hash = str(candidate.get("sha256", ""))
                    # This path is reached only before legacy HTTP dispatch.
                    # Matching gallery inventory is a duplicate-skip hint, not
                    # an immutable receipt for any particular upload attempt.
                    self.update_item(
                        path,
                        "skipped_duplicate",
                        "Matching content is already indexed; no upload was dispatched by this attempt.",
                        file_hash=file_hash,
                    )
                    self.emit("warning", f"Pre-dispatch operation failed for {path.name}; existing gallery inventory matches the content, so this attempt was skipped without an upload receipt. Original error: {exc}")
                    return
            except (GalleryKeyRedirectError, ModeCoordinatorError) as exc:
                self._stop_for_unsafe_redirect(path, mode_error=isinstance(exc, ModeCoordinatorError))
                return
            except Exception as confirm_exc:  # noqa: BLE001
                self.emit("warning", f"Could not confirm remote inventory after failure for {path.name}: {confirm_exc}")
            with self.progress_lock:
                self.failed += 1
                self.completed_uploads += 1
            message = str(exc)
            lower = message.lower()
            permanent = any(token in lower for token in ["api key", "authentication", "unauthorized", "forbidden", "unsupported", "invalid gallery", "http 400", "http 401", "http 403", "http 404", "http 422"])
            state = "failed_permanent" if permanent else "failed_retryable"
            self.update_item(path, state, message)
            self.emit("error", f"Manual upload failed for {path.name}: {exc}")


def create_import_worker(
    config_store: ConfigStore, config: WatcherConfig, owner: GuiModeOwner,
    job_store: JobStateStore, job: ImportJob, paths: list[Path],
    linked_target: LinkedUploadTarget | None, use_local_thumbnails: bool,
    events: ImportEvents, *, resume_paused: bool = False,
    resume_running: bool = False,
    record_initial_run: bool = False,
) -> ManualUploadThread:
    """Construct the same upload worker from either desktop's admitted job.

    Args:
        config_store (ConfigStore): Existing owner of the exact saved config.
        config (WatcherConfig): Saved selection rechecked for this operation.
        owner (GuiModeOwner): Desktop mode admission owner.
        job_store (JobStateStore): Existing durable Import job owner.
        job (ImportJob): Already admitted neutral job to copy for the worker.
        paths (list[Path]): Verified original inputs for the selected attempt.
        linked_target (LinkedUploadTarget | None): Delegated target or legacy mode.
        use_local_thumbnails (bool): Accepted preference after runtime checks.
        events (ImportEvents): Presentation destination of worker status and
            structured lifecycle events.
        resume_paused (bool): Require the exact persisted pause during worker
            admission and clear it before dispatch.
        resume_running (bool): Require the exact strict running job and FIFO
            under this worker's physical admission before any dispatch.
        record_initial_run (bool): Set only by exact newly reviewed GUI Start;
            permits first-run intent after its durable FIFO is verified.
    Returns:
        ManualUploadThread: Unstarted existing worker with immutable settings.
    """
    captured = capture_worker_config(config)
    return ManualUploadThread(
        captured, list(paths), use_local_thumbnails, config.manual_thumbnail_workers,
        config.manual_upload_workers, events,
        # The worker owns mutations. The UI can hold an independent review copy.
        job=copy.deepcopy(job), job_store=job_store, linked_target=linked_target,
        gui_admission=(owner, config_store.mode_port(captured)),
        resume_paused=resume_paused,
        resume_running=resume_running,
        record_initial_run=record_initial_run,
    )


def _import_queue_for_binding(
    job: ImportJob, binding: str, linked_target: LinkedUploadTarget | None,
    *, scope: str | None = None,
) -> WatchQueueStore:
    """Address the accepted FIFO with its original selection and scope.

    Args:
        job (ImportJob): Independently loaded accepted job and source selection.
        binding (str): Current authorized destination fingerprint.
        linked_target (LinkedUploadTarget | None): Authorized linked target or
            None for the saved legacy gallery key.
        scope (str | None): Exact already verified scope for a passive cold
            read, or None to obtain it from the live linked target.
    Returns:
        WatchQueueStore: The exact queue owner, with no reads or writes yet.
    """
    directory = watcher_state.CONFIG_DIR / 'import-queues' / job.id
    return WatchQueueStore(
        directory / 'watch-drain.json', binding, watcher_state.CONFIG_DIR.absolute(), False,
        allowed_paths=tuple(item.path for item in job.items),
        scope=(scope if scope is not None else
               linked_target.session.approved_scope()
               if linked_target is not None else ''),
    )


def _verify_initial_import_fifo(
    job: ImportJob, queue: WatchQueueStore,
) -> None:
    """Prove the newly accepted FIFO is pristine before recording first run.

    Args:
        job (ImportJob): Exact newly accepted preflight with no run marker.
        queue (WatchQueueStore): Just initialized or restored exact FIFO owner.
    Returns:
        None: Permits the running marker only for this exact pre-dispatch queue.
    Raises:
        OSError: An accepted source identity cannot be read.
        ValueError: The FIFO is not the complete immutable selection or contains
            any evidence that dispatch may already have begun.
    """
    entries = queue.items()
    if (queue.data.get('order_verified') is not True
            or len(entries) != len(job.items)
            or queue.data.get('cutoff') != 0
            or queue.data.get('frozen') is not False
            or queue.data.get('retained_stop') is not False
            or queue.data.get('force_finished') is not False
            or queue.data.get('completed') is not False
            or queue.data.get('recovery_intent') is not None
            or queue.data.get('approved_upload') is not None
            or tuple(entry.source.path for entry in entries)
            != tuple(item.path for item in job.items)):
        raise ValueError('Initial Import FIFO does not match the accepted selection.')
    for item, entry in zip(job.items, entries):
        if (item.state not in ('discovered', 'validating', 'staged', 'hashing', 'queued')
                or item.attempt_count != 0 or item.server_result
                or item.reason and ('uncertain' in item.reason.lower()
                                    or 'unconfirmed' in item.reason.lower())
                or entry.state not in ('observed', 'stabilizing', 'preparing', 'inventory')
                or entry.attempts != 0 or entry.sha256
                or not re.fullmatch(r'[0-9a-f]{64}', item.sha256)):
            raise ValueError('Initial Import FIFO contains prior dispatch evidence.')
        path = Path(item.path)
        observed = observe_watch_source(path, entry.source.first_seen)
        if (observed.signature != entry.source.signature
                or observed.size != item.size):
            raise ValueError('An accepted Import source generation changed before Start.')


def _verify_import_photo_receipt(entry: WatchQueueItem, result: dict[str, JsonValue]) -> None:
    """Verify a persisted capable receipt against its original FIFO identity.

    Args:
        entry (WatchQueueItem): Exact reserved FIFO item with original digest and size.
        result (dict[str, JsonValue]): Saved state, receipt and normalized image counts/IDs.
    Returns:
        None: The exact receipt can settle the local FIFO without network work.
    Raises:
        ValueError: Reservation, receipt, original or normalized counts conflict.
    """
    if not entry.photo_operation_reserved:
        raise ValueError('The confirmed Import item lacks its photo reservation.')
    identity = PhotoUploadIdentity(
        entry.item_id, entry.photo_operation_gallery_id, entry.sha256, entry.source.size,
    )
    fields = {
        key: value for key, value in result.items() if key not in ('uploaded', 'scanned', 'image_ids')
    }
    state, image_id = identity.observe(fields)
    ids = result.get('image_ids')
    if (state != 'confirmed' or type(image_id) is not int
            or not isinstance(ids, list) or len(ids) != 1
            or type(ids[0]) is not int or ids[0] != image_id):
        raise ValueError('The saved Import receipt does not match its FIFO image.')


def verified_running_import_sources(
    job: ImportJob, binding: str, scope: str, *,
    cancelled: threading.Event | None = None,
) -> tuple[list[Path], int]:
    """Read exact running Import/FIFO evidence without mutating either ledger.

    Args:
        job (ImportJob): Freshly read strict running job from the accepted ledger.
        binding (str): Exact verified saved connection or linked gallery fingerprint.
        scope (str): Exact linked upload scope, or an empty string for legacy mode.
        cancelled (threading.Event | None): Optional passive preparation fence
            checked before each source hash; it grants no state mutation.
    Returns:
        tuple[list[Path], int]: Original ordered paths when unresolved work has
            pre-send proof or a supported exact identity for server observation,
            plus the count of legacy ambiguous items.
            A nonzero count means no worker may be admitted.
    Raises:
        OSError: The retained queue or an unresolved original source is unavailable.
        ValueError: Job, FIFO order, source generation, receipt or dispatch state
            does not match the exact accepted running intent.
    """
    if (not job.items or job.restart_state != 'running' or job.paused
            or job.finished_at != 0
            or job.started_at <= 0 or type(job.restart_client_thumbnails) is not bool
            or not re.fullmatch(r'[0-9a-f]{64}', binding)
            or not isinstance(scope, str)):
        raise ValueError('The Import has no exact running recovery intent.')
    queue = _import_queue_for_binding(job, binding, None, scope=scope)
    queue.restore(read_only=True)
    entries = queue.items()
    if (queue.data.get('order_verified') is not True
            or len(entries) != len(job.items)
            or queue.data.get('cutoff') != 0
            or queue.data.get('frozen') is not False
            or queue.data.get('retained_stop') is not False
            or queue.data.get('force_finished') is not False
            or queue.data.get('completed') is not False
            or queue.data.get('recovery_intent') is not None
            or queue.data.get('approved_upload') is not None
            or tuple(entry.source.path for entry in entries)
            != tuple(item.path for item in job.items)):
        raise ValueError('The original Import FIFO order could not be verified.')
    ambiguous = 0
    result: list[Path] = []
    uncertain_item_ids = {
        entry.item_id for entry in entries if entry.state == 'uncertain'
    }
    current_head = next((entry for entry in entries
                         if entry.state not in ('acknowledged', 'skipped')), None)
    for item, entry in zip(job.items, entries):
        if cancelled is not None and cancelled.is_set():
            return [], 0
        if item.state == 'confirmed':
            receipt = item.server_result
            if (not re.fullmatch(r'[0-9a-f]{64}', item.sha256)
                    or item.attempt_count < 1
                    or entry.sha256 != item.sha256
                    or not isinstance(receipt, dict)
                    or type(receipt.get('uploaded')) is not int
                    or receipt.get('uploaded') != 1
                    or type(receipt.get('scanned')) is not int
                    or receipt.get('scanned', -1) < 0):
                raise ValueError('A confirmed Import item lacks its exact receipt.')
            acknowledged = (entry.state == 'acknowledged'
                            and entry.disposition == 'uploaded')
            if entry.photo_operation_gallery_id:
                _verify_import_photo_receipt(entry, receipt)
            receipt_lag = (
                current_head is not None and entry.item_id == current_head.item_id
                and (entry.state == 'uncertain' or (
                    entry.photo_operation_reserved and entry.state in ('preparing', 'retry_wait')
                ))
            )
            if not (acknowledged or receipt_lag):
                raise ValueError('A confirmed Import receipt does not match its FIFO row.')
            result.append(Path(item.path))
            continue
        if item.state == 'skipped_duplicate':
            if (not re.fullmatch(r'[0-9a-f]{64}', item.sha256)
                    or item.attempt_count != 0 or item.server_result
                    or entry.sha256 != item.sha256
                    or entry.state != 'acknowledged'
                    or entry.disposition != 'duplicate'):
                raise ValueError('A duplicate Import result lacks exact FIFO evidence.')
            result.append(Path(item.path))
            continue
        if (current_head is not None and entry.item_id == current_head.item_id
                and entry.photo_operation_gallery_id > 0 and entry.photo_operation_reserved
                and entry.state in ('preparing', 'dispatching', 'uncertain', 'retry_wait')
                and item.state in ('queued', 'uploading') and not item.server_result
                and item.sha256 == entry.sha256 and item.size == entry.source.size):
            # The consumer observes this exact reservation before reading or
            # sending an original. Unknown server evidence cannot create a new reservation.
            result.append(Path(item.path))
            continue
        if (entry.item_id in uncertain_item_ids
                or item.state not in ('discovered', 'validating', 'staged', 'hashing', 'queued')
                or item.attempt_count != 0 or item.server_result
                or item.reason and ('uncertain' in item.reason.lower()
                                    or 'unconfirmed' in item.reason.lower())):
            ambiguous += 1
            continue
        safe_queue_state = entry.state in (
            'observed', 'stabilizing', 'preparing', 'inventory',
        ) or (entry.state == 'retry_wait' and entry.phase != 'upload')
        if not safe_queue_state:
            raise ValueError('The oldest Import FIFO outcome needs Review.')
        if item.sha256 != entry.sha256 and entry.sha256:
            raise ValueError('The accepted Import source hash changed in its FIFO.')
        if not re.fullmatch(r'[0-9a-f]{64}', item.sha256):
            raise ValueError('The accepted Import item has no exact source hash.')
        path = Path(item.path)
        try:
            before = observe_watch_source(path, entry.source.first_seen)
            digest = http_transport.sha256_file(path)
            after = observe_watch_source(path, entry.source.first_seen)
        except OSError as error:
            if not isinstance(error, FileNotFoundError) and not is_transient_local_read_error(error):
                raise
            # This exact pre-dispatch slot can wait for its original. The live
            # consumer still checks its recorded generation and digest before sending.
            result.append(path)
            continue
        if (before.signature != entry.source.signature
                or after.signature != before.signature
                or before.size != item.size or digest != item.sha256):
            raise ValueError('An accepted Import source generation changed.')
        result.append(path)
    return ([] if ambiguous else result), ambiguous


def read_running_import_recovery(
    owner: GuiModeOwner, config: ModeConfigPort, kind: WorkKind,
    job_store: JobStateStore, job_id: str, *, binding: str, scope: str,
    generation: object | None, cancelled: threading.Event | None = None,
) -> tuple[ImportJob | None, list[Path], int]:
    """Read exact Import recovery facts through bounded transient contention.

    Args:
        owner (GuiModeOwner): Existing desktop admission owner for this profile.
        config (ModeConfigPort): Port for the exact saved config snapshot.
        kind (WorkKind): Legacy upload, linked upload or saved-link reconnect.
        job_store (JobStateStore): Accepted Import ledger for this profile.
        job_id (str): Exact original running job requested by startup.
        binding (str): Current verified destination fingerprint.
        scope (str): Original linked scope or empty for a saved API key.
        generation (object{} | None): Opaque saved config generation or no loaded config.
        cancelled (threading.Event | None): Current preparation lifetime.
    Returns:
        tuple[ImportJob | None, list[Path], int]: Accepted job, its exact ordered
            paths, and ambiguous attempt count. Cancellation returns no job or paths.
    Raises:
        OSError: Accepted state or original source/FIFO evidence is unavailable.
        ValueError: The saved binding, running intent or original source differs.
        RuntimeError: Authorized mode or accepted-work ownership is unavailable.
    """
    bindings = ImportBindings(watcher_state.CONFIG_DIR / 'flights')
    for attempt in range(IMPORT_RESUME_READ_ATTEMPTS):
        if cancelled is not None and cancelled.is_set():
            return None, [], 0
        try:
            with owner.acquire(kind, config):
                job = read_verified_import_retry(
                    job_store, bindings, job_id, binding=binding,
                    generation=generation, approval=None, allow_running=True,
                )
                paths, ambiguous = verified_running_import_sources(
                    job, binding, scope, cancelled=cancelled,
                )
            if cancelled is not None and cancelled.is_set():
                return None, [], 0
            return job, paths, ambiguous
        except (OSError, TransientImportReadError) as error:
            transient = (
                isinstance(error, TransientImportReadError)
                or is_transient_local_read_error(error)
            )
            if not transient or attempt + 1 >= IMPORT_RESUME_READ_ATTEMPTS:
                raise
            delay = IMPORT_RESUME_READ_RETRY_DELAYS_SECONDS[attempt]
            if cancelled is None:
                time.sleep(delay)
            elif cancelled.wait(delay):
                return None, [], 0
    raise OSError('Running Import FIFO could not be read.')


def prepare_running_import_recovery(
    config_store: ConfigStore, config: WatcherConfig, owner: GuiModeOwner,
    job_store: JobStateStore, job_id: str,
    linked_target: LinkedUploadTarget | None, events: ImportEvents, *,
    cancelled: threading.Event | None = None,
) -> tuple[ManualUploadThread | None, int]:
    """Prepare one exact unpaused Import whose original run was interrupted.

    The passive check holds mode admission only while reading the current saved
    binding, job and FIFO. The returned worker repeats the check after acquiring
    its actual pipeline, mode and linked-target leases before any dispatch.

    Args:
        config_store (ConfigStore): Host owner of the saved settings transaction.
        config (WatcherConfig): Current immutable saved gallery configuration.
        owner (GuiModeOwner): Shared desktop mode admission coordinator.
        job_store (JobStateStore): Accepted Import ledger for this profile.
        job_id (str): Exact previously running job identifier.
        linked_target (LinkedUploadTarget | None): Current verified linked target,
            or None for the saved API-key connection.
        events (ImportEvents): Worker lifecycle destination.
        cancelled (threading.Event | None): Caller-owned cancellation signal checked
            before reading and before worker construction.
    Returns:
        tuple[ManualUploadThread | None, int]: Unstarted exact recovery worker and
            ambiguous item count, or no worker when it is cancelled or unsafe.
    Raises:
        OSError: Accepted state or original source/FIFO evidence is unavailable.
        ValueError: Saved binding, strict run marker or FIFO/source identity differs.
        RuntimeError: Mode admission or accepted-work ownership is unavailable.
    """
    if cancelled is not None and cancelled.is_set():
        return None, 0
    captured = capture_worker_config(config)
    kind = 'linked' if linked_target is not None else 'legacy'
    binding = (
        linked_target.binding() if linked_target is not None else
        connection_binding(
            http_transport.normalize_upload_url(captured.gallery_url),
            captured.api_key.strip(),
        )
    )
    scope = (linked_target.session.approved_scope()
             if linked_target is not None else '')
    job, paths, ambiguous = read_running_import_recovery(
        owner, config_store.mode_port(captured), kind, job_store, job_id,
        binding=binding, scope=scope, generation=captured._snapshot_token,
        cancelled=cancelled,
    )
    if job is None or ambiguous:
        return None, ambiguous
    if type(job.restart_client_thumbnails) is not bool:
        raise ValueError('The accepted thumbnail preference is malformed.')
    return create_import_worker(
        config_store, captured, owner, job_store, job, paths,
        linked_target, job.restart_client_thumbnails, events,
        resume_running=True,
    ), 0


def _verified_paused_import_sources(
    job: ImportJob, binding: str, linked_target: LinkedUploadTarget | None,
) -> tuple[list[Path], int]:
    """Read exact paused FIFO evidence without changing the saved command.

    Args:
        job (ImportJob): Independently loaded paused accepted job.
        binding (str): Current authorized destination fingerprint.
        linked_target (LinkedUploadTarget | None): Authorized linked target or
            None for the saved legacy gallery key.
    Returns:
        tuple[list[Path], int]: Ordered available sources and the number of
            unresolved attempts. Any unresolved attempt holds the entire FIFO.
    Raises:
        OSError: The original journal could not be read.
        ValueError: The pause, original order or current source is unverified.
    """
    if not job.paused or job.pause_revision < 1 or job.pause_client_thumbnails is None:
        raise ValueError('This import has no verified durable Pause to resume.')
    queue = _import_queue_for_binding(job, binding, linked_target)
    queue.restore(read_only=True)
    recorded = queue.items()
    if (queue.data.get('order_verified') is not True
            or tuple(entry.source.path for entry in recorded)
            != tuple(item.path for item in job.items)):
        raise ValueError('The original Import order changed; review is required.')
    paths: list[Path] = []
    uncertain = 0
    for item, entry in zip(job.items, recorded):
        if item.state == 'skipped_duplicate':
            if (entry.state != 'acknowledged' or entry.disposition != 'duplicate'
                    or not item.sha256 or item.sha256 != entry.sha256
                    or item.attempt_count or entry.attempts):
                raise ValueError('A saved duplicate needs exact original FIFO evidence.')
        elif item.state != 'confirmed':
            if (entry.state == 'uncertain'
                    or item.reason in (LINKED_UPLOAD_UNCERTAIN_REASON, LEGACY_UPLOAD_UNCERTAIN_REASON)):
                uncertain += 1
                continue
            path = Path(item.path)
            if entry.state in ('acknowledged', 'blocked') or not path.is_file():
                raise ValueError('An original Import source needs review before Resume.')
            paths.append(path)
    return ([] if uncertain else paths), uncertain


def prepare_paused_import_resume(
    config_store: ConfigStore, config: WatcherConfig, owner: GuiModeOwner,
    job_store: JobStateStore, job_id: str,
    linked_target: LinkedUploadTarget | None, events: ImportEvents, *,
    cancelled: threading.Event | None = None,
) -> tuple[ManualUploadThread | None, int]:
    """Prepare one explicit resume of the exact durably paused Import.

    The helper briefly owns mode admission for read-only validation. The
    returned worker revalidates the original job and clears Pause under its
    ordinary mode, pipeline and target leases once the caller starts it.

    Args:
        config_store (ConfigStore): Host-owned settings and mode transaction.
        config (WatcherConfig): Current immutable saved gallery configuration.
        owner (GuiModeOwner): Shared desktop mode admission coordinator.
        job_store (JobStateStore): Accepted Import ledger for this profile.
        job_id (str): Exact paused history identifier selected by the operator.
        linked_target (LinkedUploadTarget | None): Current approved target, or
            None for the saved legacy gallery key.
        events (ImportEvents): Worker lifecycle destination.
        cancelled (threading.Event | None): Caller-owned cancellation signal
            checked before each observation and during bounded backoff.

    Returns:
        tuple[ManualUploadThread | None, int]: An unstarted worker and unknown
            outcomes excluded from retry, no worker when nothing is safe, or
            (None, 0) when the caller cancels preparation.

    Raises:
        OSError: Accepted state or its original FIFO evidence is unavailable.
        ValueError: Binding, pause marker, sources or queue order is unverified.
        RuntimeError: The mode or accepted-work owner cannot be acquired.
    """
    captured = capture_worker_config(config)
    kind = 'linked' if linked_target is not None else 'legacy'
    binding = (
        linked_target.binding() if linked_target is not None else
        connection_binding(
            http_transport.normalize_upload_url(captured.gallery_url),
            captured.api_key.strip(),
        )
    )
    bindings = ImportBindings(watcher_state.CONFIG_DIR / 'flights')
    for attempt in range(IMPORT_RESUME_READ_ATTEMPTS):
        if cancelled is not None and cancelled.is_set():
            return None, 0
        mode_work = owner.acquire(kind, config_store.mode_port(captured))
        retry_error: OSError | TransientImportReadError | None = None
        try:
            try:
                job = read_verified_import_retry(
                    job_store, bindings, job_id, binding=binding,
                    generation=captured._snapshot_token, approval=None,
                    allow_paused=True,
                )
                paths, uncertain = _verified_paused_import_sources(
                    job, binding, linked_target,
                )
            except (OSError, TransientImportReadError) as error:
                transient = (
                    isinstance(error, TransientImportReadError)
                    or is_transient_local_read_error(error)
                )
                if not transient or attempt + 1 >= IMPORT_RESUME_READ_ATTEMPTS:
                    raise
                retry_error = error
            else:
                if cancelled is not None and cancelled.is_set():
                    return None, 0
                if not paths:
                    return None, uncertain
                worker = create_import_worker(
                    config_store, captured, owner, job_store, job, paths,
                    linked_target, job.pause_client_thumbnails is True, events,
                    resume_paused=True,
                )
                return worker, uncertain
        finally:
            # Never keep mode admission across a retry delay or next read.
            mode_work.close()
        if retry_error is not None:
            if cancelled is None:
                time.sleep(IMPORT_RESUME_READ_RETRY_DELAYS_SECONDS[attempt])
            elif cancelled.wait(IMPORT_RESUME_READ_RETRY_DELAYS_SECONDS[attempt]):
                return None, 0
    raise OSError('Paused Import FIFO could not be read.') from retry_error
