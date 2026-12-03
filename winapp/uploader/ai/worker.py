# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/ai/worker.py
# Module Type: AI Job Worker
# Purpose: Claim and process Gallery-owned AI metadata jobs in a background thread.
# Responsibilities:
#   - Retain GUI mode admission while polling, downloading and reporting jobs.
#   - Keep worker identity and optional image-analysis helpers in canonical modules.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own the background worker for Gallery-assigned AI jobs."""

import ctypes
import logging
import mimetypes
import os
import queue
import re
import secrets
import shutil
import tempfile
import threading
import uuid
from pathlib import Path
from typing import Any, Dict, Optional, Tuple, TypedDict

from .. import http_transport
from ..http_transport import (
    DEFAULT_TIMEOUT_SECONDS, GalleryKeyRedirectError,
    LegacyAIClaimRecoveryUnsupported, LegacyUploadResponseError,
)
from ..localization import gettext_noop
from ..mode_coordinator import GuiModeOwner, ModeConfigPort, ModeCoordinatorError
from ..models import JsonValue
from ..watcher import state as watcher_state
from ..watcher.state import ConfigStore, capture_worker_config
from .. import watcher
from .image_analysis import AIImageAnalyzer
from .heartbeat import PeriodicAIHeartbeat
from .recovery import AIClaimAttempt, AIClaimJournal

# Purpose: Recheck physical AI heartbeat completion without hiding a live owner.
# Type: float. Units: seconds. Scope: one heartbeat teardown observation.
# Consumers: AIAnalysisWorkerThread.process_job. Rationale: One-second joins
# keep the worker observable while retaining its mode lease until HTTP returns.
AI_HEARTBEAT_TEARDOWN_POLL_SECONDS = 1.0

# Purpose: Bound exact AI attempt reconciliation after restart or lost replies.
# Type: int. Units: status/replay cycles. Scope: one persisted attempt.
# Consumers: AIAnalysisWorkerThread._resolve_attempt.
# Rationale: Three server-authoritative reads/replays allow brief transport
#   recovery while retaining unresolved intent for a later process.
AI_CLAIM_RECOVERY_ATTEMPTS = 3

# Purpose: Space bounded retries after a confirmed transient recovery transport.
# Type: float. Units: seconds. Scope: one AI status read or reconciliation.
# Consumers: AIAnalysisWorkerThread._resolve_attempt and _probe_claim_recovery.
# Rationale: One second gives the endpoint a brief recovery opportunity while
#   keeping Stop responsive and never overlapping physical HTTP requests.
AI_CLAIM_RECOVERY_RETRY_DELAY_SECONDS = 1.0

# Purpose: Space passive status reads while completion direction remains unknown.
# Type: float. Units: seconds. Scope: one submitted AI completion marker.
# Consumers: AIAnalysisWorkerThread._run_recovery_claim_loop.
# Rationale: Five-second observations avoid load while keeping Stop responsive.
AI_CLAIM_RECOVERY_OBSERVE_SECONDS = 5.0

# Purpose: Cap passive retry spacing during a continuing server outage.
# Type: float. Units: seconds. Scope: local delay for repeated AI observations.
# Consumers: AIAnalysisWorkerThread._wait_recovery_backoff.
# Rationale: Thirty seconds limits repeated fast failures while keeping Stop
#   responsive. A longer validated server pause still takes precedence.
AI_CLAIM_RECOVERY_BACKOFF_MAX_SECONDS = 30.0


class AIClaimJob(TypedDict):
    """Describe the exact job fields needed by the recovery owner."""

    job_id: int
    claim_token: str
    image: Dict[str, JsonValue]


class AIRecoveryReply(TypedDict, total=False):
    """Describe known capability, status and idempotent-claim response fields."""

    ok: bool
    supported: bool
    claim_recovery_version: int
    server_time: int
    claim_attempt_id: str
    state: str
    claim_state: str
    job: Optional[AIClaimJob]


class AIClaimPendingState(TypedDict):
    """Hold an exact journal attempt, phase and any live response job."""

    attempt: AIClaimAttempt
    phase: str
    job: Optional[AIClaimJob]

def extension_for_content_type(content_type: str, fallback_name: str) -> str:
    """
    Return a safe filename suffix for a downloaded AI job asset.

    Args:
        content_type (str): Response Content-Type header.
        fallback_name (str): Original filename from the claimed job payload.

    Returns:
        str: File extension including the leading dot.
    """
    fallback_suffix = Path(fallback_name).suffix.lower()
    if fallback_suffix in watcher_state.SUPPORTED_SUFFIXES:
        return fallback_suffix
    mime = content_type.split(";", 1)[0].strip().lower()
    guessed = mimetypes.guess_extension(mime) or ""
    if guessed.lower() in {".jpe"}:
        return ".jpg"
    return guessed if guessed else ".img"


def ai_worker_id() -> str:
    """
    Return a stable local worker id for server-side lease diagnostics.

    The value is not a secret and is not used for authorization. It lets the
    server show which companion app instance currently owns a claim.

    Returns:
        str: Stable worker identifier for this Windows profile and machine.
    """
    watcher_state.CONFIG_DIR.mkdir(parents=True, exist_ok=True)
    worker_path = watcher_state.CONFIG_DIR / "worker_id.txt"
    try:
        if worker_path.is_file():
            existing = worker_path.read_text(encoding="utf-8").strip()
            if existing:
                return existing
        generated = f"{os.environ.get('COMPUTERNAME', 'windows').strip() or 'windows'}:{uuid.uuid4().hex}"
        worker_path.write_text(generated, encoding="utf-8")
        return generated
    except OSError:
        return f"temporary:{uuid.uuid4().hex}"


def enter_background_thread_mode() -> None:
    """
    Ask Windows to schedule the current thread as background work.

    This keeps optional image analysis from competing aggressively with the tray
    UI and ordinary uploads. Unsupported platforms silently continue because the
    worker can still run correctly without this scheduling hint.

    Returns:
        None: Applies a Windows background priority hint when available.
    """
    if os.name != "nt":
        return
    try:
        kernel32 = ctypes.windll.kernel32  # type: ignore[attr-defined]
        thread_handle = kernel32.GetCurrentThread()
        thread_mode_background_begin = 0x00010000
        if kernel32.SetThreadPriority(thread_handle, thread_mode_background_begin):
            return
        thread_priority_below_normal = -1
        kernel32.SetThreadPriority(thread_handle, thread_priority_below_normal)
    except Exception:  # noqa: BLE001
        logging.debug("Could not set background thread priority.", exc_info=True)


class AIAnalysisWorkerThread(threading.Thread):
    """
    Background worker that asks PHP Gallery for server-assigned AI jobs.

    It never scans the gallery by itself. The server is authoritative: each poll
    either returns one claimed job with a lease token or no job. This makes it
    safe to run several companion app instances against the same gallery key.
    """

    def __init__(self, config: watcher_state.WatcherConfig, events: "queue.Queue[Tuple[str, str]]",
                 gui_admission: Optional[Tuple[GuiModeOwner, ModeConfigPort]] = None) -> None:
        """
        Create a background AI-analysis worker.

        Args:
            config (WatcherConfig): Runtime configuration captured when the
                worker starts.
            events (queue.Queue[Tuple[str, str]]): Queue used to send status
                lines back to the UI.
            gui_admission (Optional[Tuple[GuiModeOwner, ModeConfigPort]]): GUI
                owner and port for the exact captured AI configuration.

        Returns:
            None: Create a background AI-analysis worker.
        """
        super().__init__(name="PHPGalleryAIAnalysisWorker", daemon=True)
        self.config = config
        self.events = events
        self._gui_admission = gui_admission
        self._gui_work: Optional[CoordinatedWork] = None
        self._terminal_refused = threading.Event()
        self._claim_uncertain = threading.Event()
        self._recovery_wait_notice_sent = False
        self._recovery_backoff_seconds = 0.0
        self._heartbeat_request_retained = threading.Event()
        self.stop_event = threading.Event()
        self.worker_id = ai_worker_id()
        self._claim_journal: Optional[AIClaimJournal] = None
        self.progress_lock = threading.Lock()
        self.progress_percent = 0
        self.progress_message = "Starting."

    def stop(self) -> None:
        """
        Request the worker loop to stop.

        Returns:
            None: Signals the worker's stop event.
        """
        self.stop_event.set()

    def _request_checkpoint(self) -> None:
        """Stop every new AI request after a shared terminal refusal.

        Returns:
            None: The AI job and any GUI work remain admitted.

        Raises:
            GalleryKeyRedirectError: A heartbeat already refused a redirect.
            ModeCoordinatorError: Current mode evidence cannot admit a request.
            RuntimeError: The server claim authority became uncertain.
        """
        self._recovery_request_checkpoint()
        if self._claim_uncertain.is_set():
            raise RuntimeError('AI server claim authority is unavailable.')

    def _recovery_request_checkpoint(self) -> None:
        """Authorize passive exact-attempt reconciliation while fenced.

        Returns:
            None: Current Gallery identity and GUI work admission remain valid.

        Raises:
            GalleryKeyRedirectError: Current Gallery authorization is unavailable.
            ModeCoordinatorError: Current GUI mode evidence cannot admit a request.
        """
        if self._terminal_refused.is_set():
            raise GalleryKeyRedirectError('Gallery authorization is unavailable.')
        if self._gui_work is not None:
            self._gui_work.checkpoint()

    def _claim_admission_checkpoint(self) -> None:
        """Cancel new AI job admission after the user's explicit Stop request.

        Returns:
            None: One new claim request may proceed under current GUI admission.

        Raises:
            InterruptedError: Worker Stop was requested before claim dispatch.
            GalleryKeyRedirectError: Current Gallery authorization is unavailable.
            ModeCoordinatorError: Current GUI mode evidence cannot admit a request.
        """
        if self.stop_event.is_set():
            raise InterruptedError('AI worker stopped before claim admission.')
        self._request_checkpoint()

    def emit(self, level: str, message: str) -> None:
        """
        Send one worker event to the UI and file log.

        Args:
            level (str): Severity label.
            message (str): Human-readable status text.

        Returns:
            None: Send one worker event to the UI and file log.
        """
        logging.log(logging.ERROR if level == "error" else logging.INFO, "%s", message)
        self.events.put((level, message))

    def update_progress(self, percent: int, message: str) -> None:
        """
        Store the current progress text used by heartbeat requests.

        Args:
            percent (int): Integer progress from 0 to 99 while running.
            message (str): Short status text.

        Returns:
            None: Store the current progress text used by heartbeat requests.
        """
        with self.progress_lock:
            self.progress_percent = max(0, min(99, int(percent)))
            self.progress_message = message

    def current_progress(self) -> Tuple[int, str]:
        """
        Return the latest heartbeat progress tuple.

        Returns:
            Tuple[int, str]: Progress percent and message.
        """
        with self.progress_lock:
            return self.progress_percent, self.progress_message

    def _wait_for_heartbeat(self, heartbeat: PeriodicAIHeartbeat) -> None:
        """Retain worker visibility until the physical heartbeat request ends.

        Args:
            heartbeat (PeriodicAIHeartbeat): Active request owner to observe.

        Returns:
            None: Clears retained state only after the heartbeat thread exits.
        """
        if heartbeat.is_alive():
            heartbeat.join(AI_HEARTBEAT_TEARDOWN_POLL_SECONDS)
        if heartbeat.is_alive():
            self._heartbeat_request_retained.set()
            try:
                self.emit(
                    'warning',
                    gettext_noop(
                        'AI heartbeat request is still active; worker '
                        'and mode access remain held.',
                    ),
                )
            except Exception:  # noqa: BLE001
                logging.warning(
                    'Could not publish retained AI heartbeat state.',
                    exc_info=True,
                )
        while heartbeat.is_alive():
            heartbeat.join(AI_HEARTBEAT_TEARDOWN_POLL_SECONDS)
        if heartbeat.claim_rejected.is_set() or heartbeat.claim_uncertain.is_set():
            self._claim_uncertain.set()
        self._heartbeat_request_retained.clear()

    def run(self) -> None:
        """Hold the GUI work lease across AI jobs and their heartbeats.

        Returns:
            None: Stops on unavailable mode and releases its own work lease.
        """
        try:
            if self._gui_admission is not None:
                owner, port = self._gui_admission
                self._gui_work = owner.acquire('legacy', port)
            self._run_owned()
        except (ModeCoordinatorError, GalleryKeyRedirectError):
            self._terminal_refused.set()
            self.emit('error', gettext_noop('Gallery authorization could not be verified; AI worker stopped.'))
        finally:
            if self._gui_work is not None:
                self._gui_work.close()

    def _run_owned(self) -> None:
        """Poll until stopped or server claim authority becomes uncertain.

        Returns:
            None: Processes claims but does not resume after ambiguous ownership.
        """
        enter_background_thread_mode()
        upload_url = http_transport.normalize_upload_url(self.config.gallery_url)
        api_key = self.config.api_key.strip()
        if not self.config.ai_worker_enabled:
            self.emit("info", gettext_noop("AI metadata worker is disabled in configuration."))
            return
        if not upload_url or not api_key:
            self.emit("error", gettext_noop("AI metadata worker needs Gallery URL and API key."))
            return

        poll_seconds = max(watcher_state.AI_WORKER_MIN_POLL_SECONDS, float(self.config.ai_worker_poll_seconds or watcher_state.DEFAULT_AI_WORKER_POLL_SECONDS))
        lease_seconds = watcher_state.clamp_int(
            int(self.config.ai_worker_lease_seconds or watcher_state.DEFAULT_AI_WORKER_LEASE_SECONDS),
            watcher_state.AI_WORKER_MIN_LEASE_SECONDS, watcher_state.AI_WORKER_MAX_LEASE_SECONDS,
        )
        model_name = self.config.ai_model_name.strip() or watcher_state.AI_MODEL_NAME_DEFAULT
        model_version = self.config.ai_model_version.strip() or watcher_state.AI_MODEL_VERSION_DEFAULT
        self.emit("info", f"AI metadata worker started as {self.worker_id} using {model_name} {model_version}.")

        try:
            self._claim_journal = AIClaimJournal(upload_url, api_key)
            capability = self._probe_claim_recovery(upload_url, api_key)
            if capability is None:
                # Only the exact old-server action refusal selects legacy mode.
                self._run_legacy_claim_loop(
                    upload_url, api_key, model_name, model_version,
                    lease_seconds, poll_seconds,
                )
                return
            if capability['supported'] is not True:
                if self._claim_journal.load() is not None:
                    raise RuntimeError(
                        'AI claim recovery is unavailable for a pending claim.'
                    )
                self._run_legacy_claim_loop(
                    upload_url, api_key, model_name, model_version,
                    lease_seconds, poll_seconds,
                )
                return
            self._run_recovery_claim_loop(
                upload_url, api_key, model_name, model_version,
                lease_seconds, poll_seconds,
            )
        except (ModeCoordinatorError, GalleryKeyRedirectError):
            self._terminal_refused.set()
            raise
        except InterruptedError:
            return
        except Exception as exc:  # noqa: BLE001
            self._claim_uncertain.set()
            logging.warning(
                'AI claim recovery stopped with unresolved state: %s', exc,
                exc_info=True,
            )
            self.emit(
                'warning',
                gettext_noop(
                    'AI processing stopped because WinApp could not check the task with the gallery.'
                ),
            )
            return

        self.emit("info", gettext_noop("AI metadata worker stopped."))

    def _run_legacy_claim_loop(
        self, upload_url: str, api_key: str, model_name: str,
        model_version: str, lease_seconds: int, poll_seconds: float,
    ) -> None:
        """Use the original claim protocol only after explicit old-server proof.

        Args:
            upload_url (str): Normalized upload endpoint.
            api_key (str): Current Gallery-scoped API key.
            model_name (str): Captured local analyzer name.
            model_version (str): Captured local analyzer version.
            lease_seconds (int): Requested lease extension.
            poll_seconds (float): Delay after a safely empty legacy poll.

        Returns:
            None: Processes legacy jobs until stopped or ownership is uncertain.
        """
        if self._claim_journal is not None and self._claim_journal.load() is not None:
            raise RuntimeError('A pending AI claim requires recovery support.')
        while not self.stop_event.is_set():
            verified_claim = False
            try:
                claimed = http_transport.post_json(
                    upload_url, api_key,
                    {
                        'action': 'ai_next_job', 'worker_id': self.worker_id,
                        'model_name': model_name,
                        'model_version': model_version,
                        'lease_seconds': lease_seconds,
                    },
                    timeout_seconds=60,
                    before_request=self._claim_admission_checkpoint,
                )
                job = claimed.get('job')
                if job is None and 'job' in claimed:
                    wait_seconds = float(
                        claimed.get('poll_after_seconds') or poll_seconds
                    )
                    self.update_progress(0, 'No job available.')
                    self.stop_event.wait(max(
                        watcher_state.AI_WORKER_MIN_POLL_SECONDS, wait_seconds,
                    ))
                    continue
                if not self._valid_claim_job(job):
                    raise ValueError(
                        'AI claim response does not prove a job or empty queue.'
                    )
                verified_claim = True
                self.process_job(upload_url, api_key, job, lease_seconds)
                if self._claim_uncertain.is_set():
                    break
            except (ModeCoordinatorError, GalleryKeyRedirectError):
                self._terminal_refused.set()
                raise
            except InterruptedError:
                return
            except Exception as exc:  # noqa: BLE001
                if self._claim_uncertain.is_set():
                    break
                if (
                    not verified_claim and isinstance(
                        exc, LegacyUploadResponseError,
                    ) and not exc.request_started
                ):
                    self.emit('warning', f'AI metadata worker poll failed: {exc}')
                    self.stop_event.wait(poll_seconds)
                    continue
                self._claim_uncertain.set()
                self.emit(
                    'warning',
                    gettext_noop(
                        'AI completion was not confirmed. The claim is retained.'
                    ) if verified_claim else gettext_noop(
                        'AI job claim was not confirmed. The worker stopped.'
                    ),
                )
                break

    def _probe_claim_recovery(
        self, upload_url: str, api_key: str,
    ) -> Optional[AIRecoveryReply]:
        """Observe authenticated capability and recover a temporary connection.

        Args:
            upload_url (str): Normalized upload endpoint.
            api_key (str): Current Gallery-scoped API key.

        Returns:
            Optional[AIRecoveryReply]: Valid capability, or None only for the
                exact legacy HTTP 400 capability refusal.

        Raises:
            InterruptedError: The operator stopped the worker.
            LegacyUploadResponseError: The server permanently refused the read.
            ValueError: The capability response is malformed.
        """
        while True:
            if self.stop_event.is_set():
                raise InterruptedError('AI worker stopped before capability read.')
            try:
                response = http_transport.post_json(
                    upload_url, api_key, {'action': 'ai_claim_status'},
                    timeout_seconds=60,
                    before_request=self._claim_admission_checkpoint,
                )
            except LegacyAIClaimRecoveryUnsupported:
                return None
            except LegacyUploadResponseError as exc:
                if not self._recovery_retryable(exc):
                    raise
                self._emit_recovery_wait_notice(capability=True)
                self._wait_recovery_backoff(exc.retry_after_seconds)
            else:
                break
        if (response.get('ok') is not True
                or type(response.get('server_time')) is not int
                or response['server_time'] < 0
                or type(response.get('supported')) is not bool
                or type(response.get('claim_recovery_version')) is not int
                or response['claim_recovery_version'] not in (0, 1)
                or (response['supported']
                    != (response['claim_recovery_version'] == 1))):
            raise ValueError('AI claim recovery capability is malformed.')
        self._recovery_wait_notice_sent = False
        self._recovery_backoff_seconds = 0.0
        return response

    def _run_recovery_claim_loop(
        self, upload_url: str, api_key: str, model_name: str,
        model_version: str, lease_seconds: int, poll_seconds: float,
    ) -> None:
        """Resolve one durable attempt before admitting the next AI claim.

        Args:
            upload_url (str): Normalized upload endpoint.
            api_key (str): Current Gallery-scoped API key.
            model_name (str): Captured local analyzer name.
            model_version (str): Captured local analyzer version.
            lease_seconds (int): Requested lease extension.
            poll_seconds (float): Delay after an explicit empty attempt.
        Returns:
            None: Stops on uncertain state and admits polling only after terminal
                proof for the previous exact attempt.

        Raises:
            RuntimeError: Stored intent cannot be resolved with bounded retries.
            ValueError: A server response does not match the exact attempt.
        """
        journal = self._claim_journal
        if journal is None:
            raise RuntimeError('AI recovery storage is unavailable.')
        document = journal.load()
        pending: Optional[AIClaimPendingState] = (
            None if document is None else {
                'attempt': document['attempt'],
                'phase': document['phase'],
                'job': None,
            }
        )
        if pending is not None:
            prior = pending['attempt']
            if (prior['worker_id'] != self.worker_id
                    or prior['model_name'] != model_name
                    or prior['model_version'] != model_version):
                raise RuntimeError(
                    'Pending AI claim belongs to a different worker/model setup.'
                )
        while not self.stop_event.is_set():
            if pending is None:
                capability = self._probe_claim_recovery(upload_url, api_key)
                if capability is None or capability.get('supported') is not True:
                    raise RuntimeError('AI claim recovery capability was lost.')
                if self.stop_event.is_set():
                    return
                server_time = capability['server_time']
                attempt = self._new_attempt(
                    server_time, self.worker_id, model_name, model_version,
                    lease_seconds,
                )
                journal.save(attempt, 'processing')
                pending = {
                    'attempt': attempt, 'phase': 'processing', 'job': None,
                }

            attempt = pending['attempt']
            outcome = self._resolve_attempt(
                upload_url, api_key, journal, pending,
            )
            if outcome == 'claimed':
                if pending['phase'] in {
                        'submitting_success', 'submitting_failure'}:
                    if self.stop_event.is_set():
                        return
                    self._emit_recovery_wait_notice()
                    self.stop_event.wait(AI_CLAIM_RECOVERY_OBSERVE_SECONDS)
                    continue
                job = pending['job']
                if job is None:
                    raise ValueError('AI recovered claim has no in-memory job.')
                self.process_job(
                    upload_url, api_key, job, attempt['lease_seconds'],
                    journal=journal, attempt_id=attempt['attempt_id'],
                )
                if self._claim_uncertain.is_set():
                    if self.stop_event.is_set():
                        return
                    refreshed = journal.load()
                    if (refreshed is None
                            or refreshed['attempt'] != attempt):
                        raise RuntimeError(
                            'AI recovery intent changed after an uncertain result.'
                        )
                    pending['phase'] = refreshed['phase']
                    pending['job'] = None
                    continue
                pending = None
                continue
            if outcome == 'pending':
                # The exact status owner has already waited or observed Stop.
                continue
            # Only exact server terminal states can release a durable intent.
            journal.clear(attempt['attempt_id'])
            self._claim_uncertain.clear()
            self._recovery_wait_notice_sent = False
            self._recovery_backoff_seconds = 0.0
            pending = None
            if outcome == 'empty':
                self.update_progress(0, 'No job available.')
                self.stop_event.wait(max(
                    watcher_state.AI_WORKER_MIN_POLL_SECONDS, poll_seconds,
                ))
            elif outcome == 'rejected':
                # Rejected means the old attempt was authoritatively fenced.
                continue

    def _resolve_attempt(
        self, upload_url: str, api_key: str, journal: AIClaimJournal,
        pending: AIClaimPendingState,
    ) -> str:
        """Read exact server state and replay only the same idempotent intent.

        Args:
            upload_url (str): Normalized upload endpoint.
            api_key (str): Current Gallery-scoped API key.
            journal (AIClaimJournal): Protected local owner of the attempt.
            pending (AIClaimPendingState): Validated attempt and optional live job.

        Returns:
            str: Authoritative state for this exact persisted attempt.

        Raises:
            RuntimeError: Three reconciliation cycles cannot prove an outcome.
            ValueError: A status/claim response is malformed or mismatched.
        """
        attempt = pending['attempt']
        for retry_index in range(AI_CLAIM_RECOVERY_ATTEMPTS):
            self._recovery_request_checkpoint()
            try:
                status = http_transport.post_json(
                    upload_url, api_key,
                    {
                        'action': 'ai_claim_status',
                        'claim_attempt_id': attempt['attempt_id'],
                        'worker_id': attempt['worker_id'],
                        'model_name': attempt['model_name'],
                        'model_version': attempt['model_version'],
                    },
                    timeout_seconds=60,
                    before_request=self._recovery_request_checkpoint,
                )
            except LegacyUploadResponseError as exc:
                if not self._wait_for_recovery_retry(exc, retry_index):
                    if self._recovery_retryable(exc):
                        return 'pending'
                    raise
                continue
            state = self._validate_recovery_status(status, attempt)
            if state == 'unknown':
                if pending['phase'] != 'processing':
                    self._emit_recovery_wait_notice()
                    self._wait_recovery_backoff()
                    if (self.stop_event.is_set()
                            or retry_index + 1 >= AI_CLAIM_RECOVERY_ATTEMPTS):
                        return 'pending'
                    continue
                if self.stop_event.is_set():
                    return 'pending'
                # The server guarantees exact-ID admission and durable empty rows.
                # Reissue only the complete request already stored before dispatch.
                try:
                    claimed = http_transport.post_json(
                        upload_url, api_key,
                        self._next_job_payload(attempt),
                        timeout_seconds=60,
                        before_request=self._claim_admission_checkpoint,
                    )
                except LegacyUploadResponseError as exc:
                    if not self._wait_for_recovery_retry(exc, retry_index):
                        if self._recovery_retryable(exc):
                            return 'pending'
                        raise
                    continue
                state = self._validate_claim_reply(claimed, attempt)
                self._recovery_backoff_seconds = 0.0
                if state == 'claimed':
                    journal.save(attempt, pending['phase'])
                    pending['job'] = claimed['job']
                    self._claim_uncertain.clear()
                    return state
                if state == 'empty':
                    return state
                # A terminal replay response also resolves the exact old attempt.
                return state
            if state == 'claimed':
                job = status.get('job')
                if not self._valid_recovery_job(job, attempt):
                    raise ValueError('AI recovered claim does not match intent.')
                journal.save(attempt, pending['phase'])
                pending['job'] = job
                self._recovery_backoff_seconds = 0.0
                if pending['phase'] == 'processing':
                    self._claim_uncertain.clear()
                return state
            if state in {
                    'succeeded', 'failed', 'expired', 'empty', 'rejected'}:
                self._recovery_backoff_seconds = 0.0
                return state
        raise RuntimeError('AI claim outcome remains unresolved.')

    def _wait_for_recovery_retry(
        self, error: LegacyUploadResponseError, retry_index: int,
    ) -> bool:
        """Wait only after an eligible transport failure, without replaying blind.

        Args:
            error (LegacyUploadResponseError): Bounded HTTP failure metadata.
            retry_index (int): Current zero-based position in the bounded loop.

        Returns:
            bool: True when a fresh status read may follow, False when the
                failure is permanent or this attempt exhausted its retry budget.
        """
        if not self._recovery_retryable(error):
            return False
        if self.stop_event.is_set():
            return False
        self._emit_recovery_wait_notice()
        logging.warning(
            'AI claim recovery transport is transient; retrying exact attempt '
            'after a fresh status read (http=%s, request_started=%s).',
            error.status, error.request_started,
        )
        self._wait_recovery_backoff(error.retry_after_seconds)
        return (retry_index + 1 < AI_CLAIM_RECOVERY_ATTEMPTS
                and not self.stop_event.is_set())

    def _wait_recovery_backoff(self, retry_after_seconds: int | None = None) -> None:
        """Use a bounded increasing delay between repeated safe status reads.

        Args:
            retry_after_seconds (int | None): Validated server delay in seconds,
                or None when the local retry policy supplies the whole wait.
        Returns:
            None: Waits cancellably for the longer of server and local delay.
        """
        if self._recovery_backoff_seconds <= 0:
            delay = AI_CLAIM_RECOVERY_RETRY_DELAY_SECONDS
        else:
            delay = min(
                AI_CLAIM_RECOVERY_BACKOFF_MAX_SECONDS,
                self._recovery_backoff_seconds * 2.0,
            )
        self._recovery_backoff_seconds = delay
        self.stop_event.wait(max(delay, retry_after_seconds or 0))

    def _emit_recovery_wait_notice(self, *, capability: bool = False) -> None:
        """Publish one passive status until the current read recovers.

        Args:
            capability (bool): True during the initial AI availability read.
        Returns:
            None: Prevents repeated recovery polling from flooding the UI log.
        """
        if self._recovery_wait_notice_sent:
            return
        self._recovery_wait_notice_sent = True
        message = (
            gettext_noop('The gallery is unavailable for AI processing. WinApp will check again.')
            if capability else gettext_noop(
                'WinApp is waiting for the gallery to confirm the previous AI task. It will check again.',
            )
        )
        self.emit('warning', message)

    @staticmethod
    def _recovery_retryable(error: LegacyUploadResponseError) -> bool:
        """Classify only bounded transient transport/gateway outcomes.

        Args:
            error (LegacyUploadResponseError): HTTP status and dispatch facts.

        Returns:
            bool: True for connection loss, rate limiting or a transient gateway.
        """
        return error.status in {None, 429, 502, 503, 504}

    @staticmethod
    def _new_attempt(
        server_time: int, worker_id: str, model_name: str, model_version: str,
        lease_seconds: int,
    ) -> AIClaimAttempt:
        """Create one server-clock-prefixed attempt identifier.

        Args:
            server_time (int): Authenticated Gallery time in epoch seconds.
            worker_id (str): Stable local worker identity.
            model_name (str): Exact normalized model name for server scope.
            model_version (str): Exact normalized model version for server scope.
            lease_seconds (int): Captured requested lease duration.

        Returns:
            AIClaimAttempt: Exact bounded fields persisted before dispatch.

        Raises:
            ValueError: Server time cannot fit the defined 32-bit prefix.
        """
        if type(server_time) is not int or not 0 <= server_time <= 0xFFFFFFFF:
            raise ValueError('AI server time cannot form a claim attempt.')
        return {
            'attempt_id': f'{server_time:08x}{secrets.token_hex(28)}',
            'worker_id': worker_id,
            'model_name': model_name,
            'model_version': model_version,
            'lease_seconds': lease_seconds,
        }

    def _next_job_payload(
        self, attempt: AIClaimAttempt,
    ) -> Dict[str, JsonValue]:
        """Build the exact recovery-aware claim request from durable fields.

        Args:
            attempt (AIClaimAttempt): Persisted attempt and owner configuration.

        Returns:
            Dict[str, JsonValue]: Exact idempotency request for the same attempt.
        """
        return {
            'action': 'ai_next_job', 'worker_id': attempt['worker_id'],
            'model_name': attempt['model_name'],
            'model_version': attempt['model_version'],
            'lease_seconds': attempt['lease_seconds'],
            'claim_attempt_id': attempt['attempt_id'],
        }

    @staticmethod
    def _valid_claim_job(job: JsonValue) -> bool:
        """Check the minimum exact fields required before processing a claim.

        Args:
            job (JsonValue): Candidate job from an authenticated server reply.

        Returns:
            bool: True when the claim has a positive ID, token and image object.
        """
        return (
            isinstance(job, dict)
            and type(job.get('job_id')) is int and job['job_id'] > 0
            and isinstance(job.get('claim_token'), str)
            and bool(job['claim_token'].strip())
            and isinstance(job.get('image'), dict)
        )

    def _valid_recovery_job(
        self, job: JsonValue, attempt: AIClaimAttempt,
    ) -> bool:
        """Require a usable fresh token in the exact status response's job.

        Args:
            job (JsonValue): Candidate recovered job object.
            attempt (AIClaimAttempt): Persisted exact worker/model request.

        Returns:
            bool: True only for a valid job and nonempty server-derived token.
        """
        if not self._valid_claim_job(job) or not isinstance(job, dict):
            return False
        claim_token = job.get('claim_token')
        return (
            bool(attempt['attempt_id'])
            and isinstance(claim_token, str)
            and re.fullmatch(r'[a-f0-9]{64}', claim_token) is not None
        )

    def _validate_recovery_status(
        self, response: AIRecoveryReply, attempt: AIClaimAttempt,
    ) -> str:
        """Validate status identity and the exact protocol's state vocabulary.

        Args:
            response (AIRecoveryReply): Authenticated status response.
            attempt (AIClaimAttempt): Persisted exact attempt.

        Returns:
            str: One recognized state from the version-one recovery protocol.

        Raises:
            ValueError: Response version, identity, clock or state is malformed.
        """
        state = response.get('state')
        if (response.get('ok') is not True
                or response.get('supported') is not True
                or type(response.get('claim_recovery_version')) is not int
                or response.get('claim_recovery_version') != 1
                or response.get('claim_attempt_id') != attempt['attempt_id']
                or type(response.get('server_time')) is not int
                or response['server_time'] < 0
                or state not in {
                    'claimed', 'succeeded', 'failed', 'expired', 'empty',
                    'rejected', 'unknown',
                }):
            raise ValueError('AI claim status does not match the saved attempt.')
        if state != 'claimed' and response.get('job') is not None:
            raise ValueError('AI terminal status unexpectedly includes a job.')
        return state

    def _validate_claim_reply(
        self, response: AIRecoveryReply, attempt: AIClaimAttempt,
    ) -> str:
        """Validate exact response to one durable idempotency request.

        Args:
            response (AIRecoveryReply): Authenticated ai_next_job response.
            attempt (AIClaimAttempt): Persisted exact request scope.

        Returns:
            str: Claimed, empty or a recognized terminal attempt state.

        Raises:
            ValueError: The response does not prove the same attempt outcome.
        """
        state = response.get('claim_state')
        if (response.get('ok') is not True
                or type(response.get('claim_recovery_version')) is not int
                or response.get('claim_recovery_version') != 1
                or response.get('claim_attempt_id') != attempt['attempt_id']
                or type(response.get('server_time')) is not int
                or response['server_time'] < 0
                or state not in {
                    'claimed', 'succeeded', 'failed', 'expired', 'empty',
                    'rejected',
                }):
            raise ValueError('AI claim reply does not match saved attempt.')
        job = response.get('job')
        if state == 'claimed' and not self._valid_recovery_job(job, attempt):
            raise ValueError('AI claim reply has no exact claimed job.')
        if state != 'claimed' and job is not None:
            raise ValueError('AI terminal claim reply includes a job.')
        return state

    def process_job(
        self, upload_url: str, api_key: str, job: AIClaimJob,
        lease_seconds: int, *, journal: Optional[AIClaimJournal] = None,
        attempt_id: Optional[str] = None,
    ) -> None:
        """
        Download, analyze, and report one claimed AI job.

        Args:
            upload_url (str): Normalized upload automation endpoint.
            api_key (str): Gallery-scoped API key.
            job (AIClaimJob): Validated server claim with an image JSON object.
            lease_seconds (int): Requested lease extension length.
            journal (Optional[AIClaimJournal]): Exact non-secret recovery intent,
                or None for an explicitly legacy server.
            attempt_id (Optional[str]): Non-secret ID bound to this exact claim.

        Returns:
            None: Reports only while the exact claim remains authoritative.

        Raises:
            ValueError: Recovery journal and attempt ID are inconsistent.
        """
        job_id = int(job.get("job_id") or 0)
        claim_token = str(job.get("claim_token") or "")
        image = job.get("image", {}) if isinstance(job.get("image"), dict) else {}
        filename = str(image.get("filename") or f"job-{job_id}.img")
        if job_id <= 0 or not claim_token:
            self.emit("warning", gettext_noop("AI metadata worker received an invalid job payload."))
            return
        if ((journal is None) != (attempt_id is None)
                or (attempt_id is not None
                    and not re.fullmatch(r'[a-f0-9]{64}', attempt_id))):
            raise ValueError('AI recovery attempt identity is invalid.')

        heartbeat = PeriodicAIHeartbeat(
            upload_url, api_key, job_id, claim_token, lease_seconds,
            self.current_progress, self.emit,
            before_request=self._request_checkpoint,
            terminal_event=self._terminal_refused,
            uncertain_event=self._claim_uncertain,
        )
        temp_dir = Path(tempfile.mkdtemp(prefix="php_gallery_ai_"))
        heartbeat_settled = False
        try:
            downloaded_path = temp_dir / ("source" + extension_for_content_type(str(image.get("mime_type") or ""), filename))
            heartbeat.start()
            self._request_checkpoint()
            self.update_progress(5, "Downloading assigned image.")
            self.emit("info", f"AI metadata worker claimed job {job_id} for {filename}.")
            content_type, downloaded = http_transport.post_binary_to_file(
                upload_url,
                api_key,
                {
                    "action": "ai_asset",
                    "job_id": str(job_id),
                    "claim_token": claim_token,
                },
                downloaded_path,
                timeout_seconds=DEFAULT_TIMEOUT_SECONDS,
                before_request=self._request_checkpoint,
            )
            if downloaded <= 0:
                raise RuntimeError("Server returned an empty image asset.")
            self._request_checkpoint()
            corrected_suffix = extension_for_content_type(content_type, filename)
            if downloaded_path.suffix.lower() != corrected_suffix:
                corrected_path = temp_dir / ("source" + corrected_suffix)
                downloaded_path.rename(corrected_path)
                downloaded_path = corrected_path

            self.update_progress(35, "Analyzing image locally.")
            analyzer = AIImageAnalyzer(self.config)
            metadata, searchable_text = analyzer.analyze(downloaded_path, job)
            heartbeat.stop()
            self._wait_for_heartbeat(heartbeat)
            heartbeat_settled = True
            if heartbeat.claim_rejected.is_set() or heartbeat.claim_uncertain.is_set():
                self._claim_uncertain.set()
                return
            self._request_checkpoint()
            self.update_progress(90, "Reporting AI metadata.")
            if (journal is not None and attempt_id is not None
                    and not self._mark_submission_or_stop(
                        journal, attempt_id, 'submitting_success',
                    )):
                return
            try:
                completion = http_transport.post_json(
                    upload_url,
                    api_key,
                    {
                        "action": "ai_complete",
                        "job_id": job_id,
                        "claim_token": claim_token,
                        "status": "succeeded",
                        "metadata": metadata,
                        "searchable_text": searchable_text,
                    },
                    timeout_seconds=60,
                    before_request=self._request_checkpoint,
                )
                if (completion.get('ok') is not True
                        or type(completion.get('job_id')) is not int
                        or completion['job_id'] != job_id
                        or completion.get('status') != 'succeeded'):
                    raise ValueError('AI completion reply did not confirm this job.')
                if journal is not None and attempt_id is not None:
                    journal.clear(attempt_id)
            except (ModeCoordinatorError, GalleryKeyRedirectError):
                raise
            except Exception:  # noqa: BLE001
                # The success mutation may have committed without a usable
                # reply. Keep the claim under its existing server lifetime.
                self._claim_uncertain.set()
                self.emit(
                    "warning",
                    gettext_noop(
                        "AI completion was not confirmed. The claim is retained."
                    ),
                )
                return
            self.update_progress(100, "Completed.")
            self.emit("info", f"AI metadata stored for {filename}.")
        except (ModeCoordinatorError, GalleryKeyRedirectError):
            self._terminal_refused.set()
            raise
        except Exception as exc:  # noqa: BLE001
            self.update_progress(0, "Reporting failure.")
            if not heartbeat_settled:
                heartbeat.stop()
                self._wait_for_heartbeat(heartbeat)
                heartbeat_settled = True
            if heartbeat.claim_rejected.is_set() or heartbeat.claim_uncertain.is_set():
                self._claim_uncertain.set()
                self.emit(
                    'warning',
                    gettext_noop('AI job claim was rejected or could not be verified; no result was reported.'),
                )
            else:
                self.report_failure(
                    upload_url, api_key, job_id, claim_token, filename, exc,
                    journal=journal, attempt_id=attempt_id,
                )
        finally:
            if not heartbeat_settled:
                heartbeat.stop()
                # A join timeout observes the caller deadline only; it does not
                # cancel the physical request or release this worker's mode lease.
                self._wait_for_heartbeat(heartbeat)
            shutil.rmtree(temp_dir, ignore_errors=True)

    def report_failure(
        self, upload_url: str, api_key: str, job_id: int, claim_token: str,
        filename: str, exc: Exception, *,
        journal: Optional[AIClaimJournal] = None,
        attempt_id: Optional[str] = None,
    ) -> None:
        """
        Report one failed job to the server without hiding local diagnostics.

        Args:
            upload_url (str): Normalized upload automation endpoint.
            api_key (str): Gallery-scoped API key.
            job_id (int): Failed server job id.
            claim_token (str): Claim token returned with the job.
            filename (str): Original filename for readable logging.
            exc (Exception): Exception raised during processing.
            journal (Optional[AIClaimJournal]): Exact non-secret recovery intent,
                or None for an explicitly legacy server.
            attempt_id (Optional[str]): Non-secret ID bound to this exact claim.

        Returns:
            None: Report one failed job to the server without hiding local
                diagnostics.
        """
        message = str(exc)
        if (journal is not None and attempt_id is not None
                and not self._mark_submission_or_stop(
                    journal, attempt_id, 'submitting_failure',
                )):
            return
        try:
            response = http_transport.post_json(
                upload_url,
                api_key,
                {
                    "action": "ai_complete",
                    "job_id": job_id,
                    "claim_token": claim_token,
                    "status": "failed",
                    "error": message,
                },
                timeout_seconds=60,
                before_request=self._request_checkpoint,
            )
            if (response.get('ok') is not True
                    or type(response.get('job_id')) is not int
                    or response['job_id'] != job_id
                    or response.get('status') != 'failed'):
                raise ValueError('AI failure reply did not confirm this job.')
            if journal is not None and attempt_id is not None:
                journal.clear(attempt_id)
        except (ModeCoordinatorError, GalleryKeyRedirectError):
            self._terminal_refused.set()
            raise
        except Exception as report_exc:  # noqa: BLE001
            self._claim_uncertain.set()
            self.emit("warning", f"AI metadata worker could not report failure for {filename}: {report_exc}")
        self.emit("warning", f"AI metadata worker failed for {filename}: {message}")

    def _mark_submission_or_stop(
        self, journal: AIClaimJournal, attempt_id: str, phase: str,
    ) -> bool:
        """Persist completion direction before any terminal mutation request.

        Args:
            journal (AIClaimJournal): Exact profile journal owner.
            attempt_id (str): Non-secret nonce bound to the active server claim.
            phase (str): Success or failure submission direction.

        Returns:
            bool: True only when the exact marker was durably read back.
        """
        try:
            journal.mark_submission(attempt_id, phase)
            return True
        except Exception as exc:  # noqa: BLE001
            self.stop_event.set()
            self._claim_uncertain.set()
            logging.warning(
                'AI completion was not dispatched because its direction marker '
                'could not be persisted: %s', exc, exc_info=True,
            )
            self.emit(
                'warning', gettext_noop(
                    'AI processing stopped because WinApp could not check the task with the gallery.'
                ),
            )
            return False


def create_ai_worker(
    store: ConfigStore, config: watcher_state.WatcherConfig, owner: GuiModeOwner,
    events: "queue.Queue[tuple[str, str]]",
) -> AIAnalysisWorkerThread:
    """Prepare the existing AI request owner from one saved configuration.

    Args:
        store (ConfigStore): Owner of the exact configuration generation.
        config (WatcherConfig): Currently verified saved AI configuration.
        owner (GuiModeOwner): GUI mode admission used for all current requests.
        events (queue.Queue[tuple[str, str]]): Ordered severity and status events.
    Returns:
        AIAnalysisWorkerThread: Unstarted worker with its captured mode port.
    """
    captured = capture_worker_config(config)
    return AIAnalysisWorkerThread(captured, events, (owner, store.mode_port(captured)))
