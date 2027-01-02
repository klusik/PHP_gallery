# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/watcher_restart_fixture.py
# Module Type: Watcher restart regression fixture
# Purpose: Keep shared Watcher restart assertions independent of the toolkit.
# Responsibilities:
#   - Own a confined Gallery HTTP model for interrupted transport and rate limits.
#   - Reconstruct the same synthetic connection in two real application processes.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Provide exact, private Watcher state for a hosted native restart scene."""

import base64
from collections import deque
from contextlib import contextmanager
from dataclasses import dataclass
from datetime import datetime, timezone
from email import policy
from email.parser import BytesParser
import hashlib
import http.server
import json
import os
from pathlib import Path
from queue import Queue
import socket
from threading import Event, Lock, Thread, current_thread
import time
from traceback import walk_tb
from typing import Callable, Iterator, cast
from unittest import mock
from urllib.parse import parse_qs, urlsplit

from uploader import app_linking, state_store
from uploader.flight_jobs import FlightPreferences, SessionPlan
from uploader.http_transport import normalize_upload_url
from uploader.linked_upload import (
    LinkedTargetLeaseError, LinkedUploadTarget, UploadPipelineLease,
)
from uploader.mode_admission import ModeView
from uploader.mode_coordinator import GuiModeOwner
from uploader.models import ActivityEvent, JsonValue
from uploader.upload_mode import ModeRecord, profile_path_digest
from uploader.watcher import state as watcher_state
from uploader.watcher import queue as watch_queue
from uploader.watcher.workers import watcher as watcher_worker


# Purpose: Bound one barrier or physical fixture shutdown.
# Type: float. Units: seconds. Scope: one local restart scene phase.
# Consumers: wait_until, held_restart_faults, capture_lost_reply.
# Rationale: Eight seconds leaves room for loopback retry and ordinary host scheduling.
PHASE_SECONDS = 8.0
# Purpose: Yield between read-only observations in a fixture phase.
# Type: float. Units: seconds. Scope: one local restart scene.
# Consumers: wait_until. Rationale: Ten milliseconds observes each durable transition without busy polling.
POLL_SECONDS = 0.01
# Purpose: Exercise a measurable pre-store Retry-After floor.
# Type: int. Units: seconds. Scope: the second photograph's one refused request.
# Consumers: GalleryRequestHandler.reply. Rationale: Seven seconds exceeds
# the five-second local retry floor while leaving room for native startup.
RETRY_AFTER_SECONDS = 7
# Purpose: Keep the synthetic grant valid during a complete child lifetime.
# Type: int. Units: seconds. Scope: one linked session in a private test subprocess.
# Consumers: RestartScene.load. Rationale: 120 seconds exceeds both bounded fixture phases.
GRANT_SECONDS = 120
# Purpose: Keep one accepted loopback response held while the native shell acts.
# Type: float. Units: seconds. Scope: one explicit tray Exit fixture.
# Consumers: LoopbackGallery.upload. Rationale: Match the native child's
# bounded lifetime while leaving time for a responsive Qt observation.
EXIT_GATE_SECONDS = 24.0

SOURCE_NAMES = ('01-lost.png', '02-retry.png')
FOLLOWING_SOURCE = '03-following.png'
PROJECTION_SOURCE_NAMES = (*SOURCE_NAMES, FOLLOWING_SOURCE)
# Arbitrary stable identities belonging only to this fixture's gallery.
ACCOUNT_ID, GALLERY_ID = 7, 42
IMAGE_IDS = {SOURCE_NAMES[0]: 73, SOURCE_NAMES[1]: 74, FOLLOWING_SOURCE: 75}
ACCESS_TOKEN = app_linking.TOKEN_PREFIX + base64.urlsafe_b64encode(
    bytes.fromhex('43' * 32),
).rstrip(b'=').decode('ascii')
SESSION_NAME = '20261130-123456-000001'


# Purpose: Bound the retained timeline and exception evidence for one restart.
# Type: int. Units: event records. Scope: one restart fixture.
# Consumers: RestartDiagnostics and LoopbackGallery.
# Rationale: Keep recent lifecycle decisions and loopback request outcomes.
RESTART_EVENT_LIMIT = 40
# Purpose: Bound diagnostic exception chains and preserve their failing statements.
# Type: int. Units: exceptions and frames per exception respectively.
# Scope: one restart failure. Consumers: restart_error.
# Rationale: Keep primary and nested native errors within the shared byte cap.
RESTART_EXCEPTION_DEPTH, RESTART_EXCEPTION_FRAMES = 4, 6
# Purpose: Bound each diagnostic sidecar and the combined failure artifact.
# Type: int. Units: UTF-8 bytes. Scope: one restart fixture report.
# Consumers: RestartDiagnostics and WatcherRestartNativeTests.
# Rationale: Fit process, Qt and loopback evidence without keeping request data.
RESTART_DIAGNOSTIC_BYTES = 32 * 1024
RESTART_DIAGNOSTICS_ENV = 'PHP_GALLERY_RESTART_FIXTURE_DIAGNOSTICS'


def restart_error(error: BaseException) -> list[dict[str, JsonValue]]:
    """Project exception chains without messages, arguments or machine paths.

    Args:
        error (BaseException): Original observed failure.
    Returns:
        list[dict[str, JsonValue]]: Exception types, codes and source frames.
    """
    rows: list[dict[str, JsonValue]] = []
    remaining: BaseException | None = error
    relation = 'primary'
    visited: set[int] = set()
    while remaining is not None and id(remaining) not in visited and len(rows) < RESTART_EXCEPTION_DEPTH:
        visited.add(id(remaining))
        frames = deque(walk_tb(remaining.__traceback__), maxlen=RESTART_EXCEPTION_FRAMES)
        row: dict[str, JsonValue] = {
            'type': type(remaining).__name__, 'relation': relation,
            'frames': [{'file': Path(frame.f_code.co_filename).name,
                        'function': frame.f_code.co_name, 'line': line}
                       for frame, line in frames],
        }
        for field in ('errno', 'winerror', 'returncode'):
            value = getattr(remaining, field, None)
            if type(value) is int:
                row[field] = value
        rows.append(row)
        if remaining.__cause__ is not None:
            relation, remaining = 'cause', remaining.__cause__
        else:
            relation = 'suppressed_context' if remaining.__suppress_context__ else 'context'
            remaining = remaining.__context__
    return rows


class RestartDiagnostics:
    """Retain the child's last milestone even if its parent must kill it."""

    def __init__(self, path: Path, stage: str) -> None:
        """Create a recorder for the private child stage.

        Args:
            path (Path): Owned sidecar beside the ordinary child report.
            stage (str): Fixed child role selected by the parent.
        Returns:
            None: Allocates the bounded in-memory timeline.
        """
        self.path = path
        self.stage = stage
        self.started = time.monotonic()
        self.events: deque[dict[str, JsonValue]] = deque(maxlen=RESTART_EVENT_LIMIT)
        self.observed: dict[str, JsonValue] = {}
        self.last_completed: str | None = None
        self.condition = 'child_initialization'
        self.primary_failure: list[dict[str, JsonValue]] = []
        self.failure: list[dict[str, JsonValue]] = []
        self.secondary: list[dict[str, JsonValue]] = []

    def mark(self, operation: str, expected: str) -> None:
        """Record a milestone while retaining the next expected condition.

        Args:
            operation (str): Fixed completed lifecycle operation.
            expected (str): Fixed condition awaited next.
        Returns:
            None: Updates the in-memory timeline.
        """
        self.last_completed = operation
        self.condition = expected
        self.events.append({'operation': operation, 'monotonic': time.monotonic()})

    def save(self) -> None:
        """Publish the latest bounded checkpoint without masking a fixture error.

        Returns:
            None: Retains the latest available state in the existing report directory.
        """
        try:
            now = time.monotonic()
            state_store.atomic_write_json(self.path, {
                'stage': self.stage, 'pid': os.getpid(),
                'utc': datetime.now(timezone.utc).isoformat(),
                'monotonic': now, 'elapsed_seconds': now - self.started,
                'events': list(self.events),
                'last_completed': self.last_completed, 'expected': self.condition,
                'observed': self.observed, 'primary_failure': self.primary_failure,
                'failure': self.failure, 'secondary': self.secondary,
            }, max_bytes=RESTART_DIAGNOSTIC_BYTES)
        except (OSError, ValueError) as error:
            if len(self.secondary) < RESTART_EVENT_LIMIT:
                self.secondary.append({'operation': 'retain_child_checkpoint',
                                       'type': type(error).__name__})


@dataclass(frozen=True)
class RestartScene:
    """Reconstruct one disposable profile with the original linked authority."""

    profile: Path
    directory: Path
    store: watcher_state.ConfigStore
    config: watcher_state.WatcherConfig
    target: LinkedUploadTarget
    mode: GuiModeOwner
    expect_review: bool

    @classmethod
    def load(cls, profile: Path, issuer: str, expect_review: bool) -> "RestartScene":
        """Bind the saved object and grant used by the current child.

        Args:
            profile (Path): Temporary profile shared only with the first child.
            issuer (str): Exact same loopback issuer as the first upload.
            expect_review (bool): First photograph has a genuinely lost reply.
        Returns:
            RestartScene: Fresh config and target owners with the same binding.
        """
        store = watcher_state.ConfigStore(profile / 'config.json')
        config = store.load()
        # ConfigStore normalizes the legacy endpoint. Linked target identity
        # still uses the original site issuer without the upload route.
        if config.gallery_url != normalize_upload_url(issuer):
            raise AssertionError('The fixture connection changed across the restart.')
        session = app_linking.LinkingSession(
            issuer, ACCESS_TOKEN, time.monotonic() + GRANT_SECONDS,
            app_linking.UPLOAD_SCOPE,
        )
        target = LinkedUploadTarget(
            session, issuer, ACCOUNT_ID, GALLERY_ID, 'Restart fixture gallery',
        )
        # The test supplies previously verified mode/credential authority at
        # its bootstrap boundary. Network requests still re-use the real port.
        record = ModeRecord(
            'a' * 32, 'b' * 32, 'linked',
            profile_path_digest(str(profile / 'config.json')),
            issuer, ACCOUNT_ID, app_linking.UPLOAD_SCOPE, GALLERY_ID,
        )
        view = ModeView('linked_active', record)
        mode = mock.MagicMock(spec=GuiModeOwner)
        mode.view.return_value = view
        mode.presentation_view.return_value = view
        work = mode.acquire.return_value
        work.__enter__.return_value = work
        work.__exit__.return_value = False
        return cls(
            profile, profile / 'flights' / SESSION_NAME, store, config, target,
            mode, expect_review,
        )

    def read_queue(self) -> dict[str, JsonValue]:
        """Read the real durable queue, independent of the worker projection.

        Returns:
            dict[str, JsonValue]: Exact stored binding, cutoff and FIFO rows.
        """
        return watch_queue.WatchQueueStore.read_journal(
            self.directory / 'watch-drain.json',
        )


def wait_until(predicate: Callable[[], bool], failure: str) -> None:
    """Wait for a specific fixture fact within the common phase deadline.

    Args:
        predicate (Callable[[], bool]): Observable state or barrier check.
        failure (str): Redacted assertion label if the condition cannot be met.
    Returns:
        None: The exact phase condition was observed.
    Raises:
        AssertionError: The fixture did not reach the phase in time.
    """
    deadline = time.monotonic() + PHASE_SECONDS
    while not predicate():
        if time.monotonic() >= deadline:
            raise AssertionError(failure)
        time.sleep(POLL_SECONDS)


def prepare_scene(profile: Path, issuer: str, expect_review: bool) -> RestartScene:
    """Create the profile for a new independent Watcher owner.

    Args:
        profile (Path): Empty private directory from the parent test.
        issuer (str): Address of the parent's HTTP server.
        expect_review (bool): Whether the first reply is dropped after storage.
    Returns:
        RestartScene: Profile and session prepared for the initial child.
    """
    folder = profile / 'screenshots'
    folder.mkdir()
    store = watcher_state.ConfigStore(profile / 'config.json')
    config = store.load()
    config.gallery_url = issuer
    config.watched_folder = str(folder)
    config.watch_recursive = False
    config.delete_uploaded_files = False
    config.create_thumbnails = False
    config.attach_sim_camera_metadata = False
    config.stable_seconds = 0.0
    store.save(config)
    scene = RestartScene.load(profile, issuer, expect_review)
    scene.directory.mkdir(parents=True)
    FlightPreferences(recording=False, reports=False).save(scene.directory.parent)
    SessionPlan(scene.directory, scene.target.binding(), (), False).save()
    return scene


@contextmanager
def child_owners(scene: RestartScene) -> Iterator[None]:
    """Restrict the child to its owned profile and local loopback responder.

    Args:
        scene (RestartScene): Profile and grant reconstructed by this child.
    Returns:
        Iterator[None]: Context with a private watcher and only fixture DNS.
    """
    native_resolve = socket.getaddrinfo
    owned_port = urlsplit(scene.target.issuer).port

    def resolve(
        host: str | bytes, port: str | int | None,
        family: int = 0, type: int = 0, proto: int = 0, flags: int = 0,
    ) -> list[tuple[int, int, int, str, tuple[str, int]]]:
        """Serve the named local endpoint with deterministic IPv4 resolution.

        Args:
            host (str | bytes): Host requested by production transport.
            port (str | int | None): Listener port requested by transport.
            family (int): Standard resolver address-family restriction.
            type (int): Standard resolver socket-type restriction.
            proto (int): Standard resolver protocol restriction.
            flags (int): Standard resolver flags.
        Returns:
            list[tuple[int, int, int, str, tuple[str, int]]]: Native IPv4
                address-info rows for the fixture's listener.
        Raises:
            AssertionError: A request would reach an endpoint outside the fixture.
        """
        if host != 'localhost' or port != owned_port:
            raise AssertionError('Unexpected endpoint in Watcher restart fixture.')
        return native_resolve('127.0.0.1', port, family, type, proto, flags)

    with (
        mock.patch.object(socket, 'getaddrinfo', side_effect=resolve),
        mock.patch.object(watcher_state, 'CONFIG_DIR', scene.profile),
        mock.patch.object(watcher_state, 'STATE_PATH', scene.profile / 'upload_state.json'),
        mock.patch.object(watcher_worker, 'SimConnectCameraClient', return_value=mock.Mock()),
    ):
        yield


def capture_before_restart(scene: RestartScene) -> dict[str, JsonValue]:
    """Freeze FIFO work and release the old process after its durable barrier.

    Args:
        scene (RestartScene): Initial owner of the saved session and source folder.
    Returns:
        dict[str, JsonValue]: First-process Finish call count, exact cutoff,
            item identities and retained FIFO states.
    Raises:
        AssertionError: The upload ran out of order or the owner did not exit.
    """
    events: Queue[object] = Queue()
    worker = watcher_worker.WatcherThread(
        scene.config, events, linked_target=scene.target,
    )
    worker.configure_drain(scene.directory, ())
    # Leave two pending sources available to reorder in the unattended scenario.
    names = SOURCE_NAMES if scene.expect_review else PROJECTION_SOURCE_NAMES
    worker._queue.reconcile([
        watch_queue.observe_watch_source(
            Path(scene.config.watched_folder) / name, time.time(),
        )
        for name in names
    ])
    with mock.patch.object(worker, 'request_drain', wraps=worker.request_drain) as finish:
        worker.request_drain()
    worker.start()

    def boundary_reached() -> bool:
        """Observe the expected head state without changing the owner.

        Returns:
            bool: The lost reply or attested retry reached durable state.
        """
        head = worker._queue.head()
        if head is None:
            return False
        if scene.expect_review:
            return head.state == 'uncertain'
        return head.state == 'retry_wait' and head.http_status == 429

    try:
        wait_until(
            boundary_reached, 'First Watcher did not persist its expected barrier.',
        )
        contender = UploadPipelineLease(scene.profile)
        try:
            contender.acquire()
        except LinkedTargetLeaseError:
            pass
        else:
            contender.release()
            raise AssertionError('A competing writer acquired the live profile.')
    finally:
        worker.stop()
        worker.join(PHASE_SECONDS)
        if worker.is_alive():
            raise AssertionError('The first Watcher still owns the durable queue.')
    row = scene.read_queue()
    return {
        'finish_calls': finish.call_count, 'binding': row['binding'],
        'session_id': row['session_id'], 'cutoff': row['cutoff'],
        'frozen': row['frozen'], 'completed': row['completed'],
        'retained_stop': row['retained_stop'], 'items': row['items'],
        'competing_owner_refused': True,
    }


@contextmanager
def held_restart_faults(
    scene: RestartScene, *, restarted: bool, damage_retry_projection: bool = True,
) -> Iterator[dict[str, JsonValue]]:
    """Hold Activity, observe projection repair and interrupt exact queue reads.

    Args:
        scene (RestartScene): Restarted owner of the exact linked FIFO session.
        restarted (bool): Whether the native shell is restoring the saved Finish.
        damage_retry_projection (bool): Whether to run the existing damaged
            pending-order repair fault in this restarted owner.
    Returns:
        Iterator[dict[str, JsonValue]]: Redacted observations of the Activity
            hold, queue readback retry and exact saved projection repair.
    """
    evidence: dict[str, JsonValue] = {
        'activity_held': False, 'retry_readback_failed': False,
        'retry_readback_recovered': False,
        'startup_permission_failed': False, 'startup_permission_recovered': False,
    }
    activity_entered, release_activity = Event(), Event()
    activity_store = state_store.JobStateStore(scene.profile / 'upload_state.json')
    activity_path = activity_store._activity_history_path()
    write = state_store.atomic_write_json
    write_journal = watch_queue.atomic_write_json
    read = watch_queue.WatchQueueStore.read_journal
    journal_path = scene.directory / 'watch-drain.json'
    retry_published = Event()
    repair_published = Event()
    expected_repair = None
    if restarted and not scene.expect_review and damage_retry_projection:
        damaged = read(journal_path)
        # The predecessor fixture reversed only the two pending paths on disk.
        expected_repair = {
            **damaged, 'pending': list(reversed(cast(list[str], damaged['pending']))),
        }

    def hold_activity(
        path: Path, payload: dict[str, JsonValue], *, require_sync: bool = False,
        max_bytes: int | None = None,
    ) -> None:
        """Hold exactly one sidecar publication inside its real owner.

        Args:
            path (Path): Atomic publication destination.
            payload (dict[str, JsonValue]): Normalized events or other JSON rows.
            require_sync (bool): Whether the caller requires durable fsync.
            max_bytes (int | None): Accepted snapshot byte cap, if supplied.
        Returns:
            None: Forwards the complete write after fixture release.
        """
        if path == activity_path and not activity_entered.is_set():
            evidence['activity_held'] = True
            activity_entered.set()
            release_activity.wait()
        write(path, payload, require_sync=require_sync, max_bytes=max_bytes)

    def observe_publication(
        path: Path, payload: dict[str, JsonValue], *, require_sync: bool = False,
    ) -> None:
        """Record an exact repair or arm failure after the refused row is saved.

        Args:
            path (Path): Queue journal publication destination.
            payload (dict[str, JsonValue]): Real queue data with ordered items.
            require_sync (bool): Whether the caller requires durable fsync.
        Returns:
            None: Forwards the fsync and marks the matching row for readback.
        """
        write_journal(path, payload, require_sync=require_sync)
        if path != journal_path or not require_sync:
            return
        if payload == expected_repair and 'restored_journal_sha256' not in evidence:
            repair_published.set()
        items = payload.get('items')
        # The second source owns the only HTTP 429. Its readback fault belongs
        # to the phase that receives that refusal, before restart in the
        # unattended case and after the explicit Review in the lost case.
        # Later publications of the saved retry row are recovery evidence.
        next_item = items[1] if isinstance(items, list) and len(items) >= 2 else None
        if (restarted == scene.expect_review
                and isinstance(current_thread(), watcher_worker.WatcherThread)
                and isinstance(next_item, dict) and next_item.get('state') == 'retry_wait'
                and next_item.get('http_status') == 429
                and not evidence['retry_readback_failed']):
            retry_published.set()

    def observe_readback(path: Path) -> dict[str, JsonValue]:
        """Observe an exact projection repair and interrupt only targeted reads.

        Args:
            path (Path): Existing FIFO journal being verified by its owner.
        Returns:
            dict[str, JsonValue]: Strict row with original items and deadline.
        Raises:
            PermissionError: One native worker startup verification failure.
            OSError: One interrupted readback after durable retry publication.
        """
        exact_worker = (
            path == journal_path and isinstance(current_thread(), watcher_worker.WatcherThread)
        )
        if (exact_worker and restarted and scene.expect_review
                and not evidence['startup_permission_failed']):
            evidence['startup_permission_failed'] = True
            raise PermissionError('Hosted startup journal temporarily held.')
        row = read(path)
        if path == journal_path and repair_published.is_set() and row == expected_repair:
            evidence['restored_journal_sha256'] = hashlib.sha256(path.read_bytes()).hexdigest()
            evidence['restored_pending_order'] = [
                Path(source).name for source in cast(list[str], row['pending'])
            ]
            evidence['repair_at'] = time.monotonic()
            evidence['activity_held_at_repair'] = (
                activity_entered.is_set() and not release_activity.is_set()
            )
            repair_published.clear()
        if exact_worker and evidence['startup_permission_failed']:
            evidence['startup_permission_recovered'] = True
        if exact_worker and retry_published.is_set():
            if not evidence['retry_readback_failed']:
                evidence['retry_readback_failed'] = True
                evidence['retry_at'] = cast(list[dict[str, JsonValue]], row['items'])[1]['next_retry_at']
                raise OSError('One exact hosted retry readback interrupted.')
            evidence['retry_readback_recovered'] = True
            retry_published.clear()
        return row

    with (
        mock.patch.object(state_store, 'atomic_write_json', side_effect=hold_activity),
        mock.patch.object(watch_queue, 'atomic_write_json', side_effect=observe_publication),
        mock.patch.object(watch_queue.WatchQueueStore, 'read_journal', side_effect=observe_readback),
    ):
        writer = state_store.ActivityWriter(activity_store)
        try:
            writer.submit(ActivityEvent('info', 'Hosted restart Activity hold'))
            if not activity_entered.wait(PHASE_SECONDS):
                raise AssertionError('Optional Activity did not reach its write barrier.')
            yield evidence
        finally:
            release_activity.set()
            evidence['activity_released'] = writer.close(PHASE_SECONDS)


class LoopbackGallery(http.server.ThreadingHTTPServer):
    """Store exact bodies and gate one accepted receipt for lifecycle proof."""

    def __init__(
        self, storage: Path, originals: dict[str, bytes], expect_review: bool,
        *, held_upload_name: str | None = None, record_events: bool = False,
    ) -> None:
        """Create one isolated test endpoint and its receipt observations.

        Args:
            storage (Path): Parent-owned directory for actually stored image bytes.
            originals (dict[str, bytes]): Accepted fixture names and exact bodies.
            expect_review (bool): Drop the first reply after its file is stored.
            held_upload_name (str | None): Optional exact source whose stored
                receipt waits for the native shell's observation.
            record_events (bool): Retain bounded, safe request lifecycle events.
        Returns:
            None: Binds a private IPv4 listener with a locked mutation ledger.
        """
        super().__init__(('127.0.0.1', 0), GalleryRequestHandler)
        self.daemon_threads = True
        self.storage = storage
        self.originals = originals
        self.expect_review = expect_review
        self.held_upload_name = held_upload_name
        self.held_upload_entered = Event()
        self.release_held_upload = Event()
        self.held_upload_marker = storage.parent / 'tray-exit-request-held'
        self.lock = Lock()
        self.attempts: list[tuple[str, str, float, str]] = []
        self.following_inventory: list[tuple[str, float]] = []
        self.failures: list[str] = []
        self.record_events = record_events
        self.event_lock = Lock()
        self.request_count = 0
        self.events: deque[dict[str, JsonValue]] = deque(maxlen=RESTART_EVENT_LIMIT)

    def record_request(self, request_id: int | None, event: str) -> int | None:
        """Append a safe server observation without acquiring the mutation lock.

        Args:
            request_id (int | None): Existing request ordinal, or None at arrival.
            event (str): Fixed route, source-role or response event.
        Returns:
            int | None: Request ordinal, or None for a disabled recorder.
        """
        if not self.record_events:
            return None
        with self.event_lock:
            if request_id is None:
                self.request_count += 1
                request_id = self.request_count
            self.events.append({'request': request_id, 'event': event,
                                'monotonic': time.monotonic()})
        return request_id

    def request_snapshot(self) -> dict[str, JsonValue]:
        """Copy the safe ledger even while a request owns the mutation lock.

        Returns:
            dict[str, JsonValue]: Request count and recent lifecycle events.
        """
        with self.event_lock:
            return {'requests': self.request_count, 'events': list(self.events)}

    def upload(self, name: str, content: bytes) -> str:
        """Classify and record one upload request after reading its full body.

        Args:
            name (str): Multipart source filename limited to the fixture inputs.
            content (bytes): Exact bytes decoded from that photograph part.
        Returns:
            str: Lost reply, pre-store refusal, or confirmed receipt disposition.
        Raises:
            ValueError: The request is outside the scenario or the parent misses
                the bounded response release window.
        """
        with self.lock:
            if self.originals.get(name) != content:
                raise ValueError('Wrong multipart source or bytes.')
            previous = sum(prior[0] == name for prior in self.attempts)
            received_at = time.monotonic()
            if name == SOURCE_NAMES[1] and previous == 0:
                outcome = 'retry'
            elif (name == SOURCE_NAMES[0] and previous == 0
                  or name == SOURCE_NAMES[1] and previous == 1
                  or name == FOLLOWING_SOURCE and previous == 0):
                outcome = 'lost' if name == SOURCE_NAMES[0] and self.expect_review else 'receipt'
                with (self.storage / name).open('xb') as destination:
                    destination.write(content)
                    destination.flush()
                    os.fsync(destination.fileno())
            else:
                self.failures.append('unexpected_repeat')
                raise ValueError('Unexpected upload repeat.')
            self.attempts.append((
                name, outcome, received_at, hashlib.sha256(content).hexdigest(),
            ))
            if name == self.held_upload_name:
                self.held_upload_marker.write_text('held', encoding='ascii')
                self.held_upload_entered.set()
                if not self.release_held_upload.wait(EXIT_GATE_SECONDS):
                    self.failures.append('held_response_release_timeout')
                    raise ValueError('The held response was not released.')
            return outcome


class GalleryRequestHandler(http.server.BaseHTTPRequestHandler):
    """Accept only authenticated loopback traffic for the exact fixture gallery."""

    request_id: int | None = None

    def do_POST(self) -> None:
        """Handle the two negotiated inventory and multipart upload routes.

        Returns:
            None: Emits the normal response or closes for a planned lost reply.
        """
        gallery = cast(LoopbackGallery, self.server)
        self.request_id = gallery.record_request(None, 'post_received')
        if self.headers.get('Authorization') != 'Bearer ' + ACCESS_TOKEN:
            gallery.record_request(self.request_id, 'authority_rejected')
            gallery.failures.append('wrong_authority')
            self.send_error(401)
            return
        route = parse_qs(urlsplit(self.path).query).get('page')
        gallery.record_request(self.request_id, {
            'app_linking_inventory': 'inventory',
            'app_linking_upload': 'upload',
        }.get(route[0] if route and len(route) == 1 else '', 'unknown_route'))
        try:
            body = self.rfile.read(int(self.headers['Content-Length']))
            if route == ['app_linking_inventory']:
                request = json.loads(body)
                self.inventory(gallery, request)
            elif route == ['app_linking_upload']:
                message = BytesParser(policy=policy.default).parsebytes(
                    b'Content-Type: ' + self.headers['Content-Type'].encode('ascii')
                    + b'\r\n\r\n' + body,
                )
                parts = list(message.iter_parts())
                selection = {
                    part.get_param('name', header='content-disposition'):
                    part.get_payload(decode=True) for part in parts if not part.get_filename()
                }
                if selection.get('gallery_id') != str(GALLERY_ID).encode('ascii'):
                    raise ValueError('Wrong multipart target.')
                photo, = (part for part in parts if part.get_filename())
                name, content = photo.get_filename(), photo.get_payload(decode=True)
                if not isinstance(name, str) or not isinstance(content, bytes):
                    raise ValueError('Multipart bytes unavailable.')
                role = IMAGE_IDS.get(name)
                gallery.record_request(self.request_id, f'upload_role_{role}')
                outcome = gallery.upload(name, content)
                gallery.record_request(self.request_id, f'upload_{outcome}')
                if outcome == 'lost':
                    self.close_connection = True
                elif outcome == 'retry':
                    self.reply(429, {'error': 'temporarily_unavailable'}, retry=True)
                else:
                    self.reply(200, {
                        'ok': True, 'gallery_id': GALLERY_ID, 'uploaded': 1,
                        'scanned': 0, 'filenames': [name],
                        'image_ids': [IMAGE_IDS[name]], 'upload_evidence': 'fresh_insert_v1',
                    })
            else:
                raise ValueError('Unexpected Gallery POST route.')
        except (KeyError, OSError, TypeError, ValueError) as error:
            gallery.record_request(self.request_id, f'request_error_{type(error).__name__}')
            gallery.failures.append('invalid_request_shape')
            self.send_error(400)

    def do_GET(self) -> None:
        """Leave the optional remote preview unavailable within the fixture.

        Returns:
            None: Sends an explicit non-authoritative unavailable response.
        """
        self.request_id = cast(LoopbackGallery, self.server).record_request(None, 'preview_received')
        self.reply(404, {'error': 'target_unavailable'})

    def inventory(
        self, gallery: LoopbackGallery, request: dict[str, JsonValue],
    ) -> None:
        """Report observed bytes independently of upload acknowledgement.

        Args:
            gallery (LoopbackGallery): Private file and request owner.
            request (dict[str, JsonValue]): Gallery ID and exact candidate rows.
        Returns:
            None: Writes the verified inventory or drops the first safe read.
        Raises:
            ValueError: The requested target or candidate shape is invalid.
        """
        files = request.get('files')
        if request.get('gallery_id') != GALLERY_ID or not isinstance(files, list):
            raise ValueError('Wrong inventory target.')
        existing: list[JsonValue] = []
        with gallery.lock:
            for entry in files:
                if not isinstance(entry, dict):
                    raise ValueError('Invalid inventory candidate.')
                name = entry.get('filename')
                if isinstance(name, str) and name in IMAGE_IDS:
                    gallery.record_request(self.request_id, f'inventory_role_{IMAGE_IDS[name]}')
                if name == FOLLOWING_SOURCE and not gallery.expect_review:
                    interrupted = not gallery.following_inventory
                    gallery.following_inventory.append((
                        'dropped' if interrupted else 'replied', time.monotonic(),
                    ))
                    if interrupted:
                        gallery.record_request(self.request_id, 'inventory_reply_dropped')
                        # The peer receives a closed connection with no response.
                        self.close_connection = True
                        return
                if isinstance(name, str) and name in gallery.originals and (
                    gallery.storage / name
                ).is_file():
                    existing.append({
                        **entry, 'remote_filename': name, 'remote_relative_path': name,
                        'remote_image_id': IMAGE_IDS[name], 'matched_by': 'checksum_sha256',
                    })
        self.reply(200, {
            'ok': True, 'action': 'inventory', 'gallery_id': GALLERY_ID,
            'gallery_title': 'Restart fixture gallery', 'checked': len(files),
            'matched': len(existing), 'existing': existing, 'deep_check_applied': False,
            'fingerprint': 'fixture', 'server_time': 'fixture',
            'inventory_evidence': 'verified_file_v1',
        })

    def reply(
        self, status: int, payload: dict[str, JsonValue], *, retry: bool = False,
    ) -> None:
        """Frame a normal uncached JSON Gallery response.

        Args:
            status (int): Fixture HTTP status for this distinct operation.
            payload (dict[str, JsonValue]): Route-specific response fields.
            retry (bool): Attach the planned Retry-After floor to a refusal.
        Returns:
            None: Sends complete headers and the exact declared body.
        """
        gallery = cast(LoopbackGallery, self.server)
        gallery.record_request(self.request_id, f'response_started_{status}')
        body = json.dumps(payload).encode('utf-8')
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('Content-Length', str(len(body)))
        if retry:
            self.send_header('Retry-After', str(RETRY_AFTER_SECONDS))
        self.end_headers()
        self.wfile.write(body)
        gallery.record_request(self.request_id, f'response_written_{status}')

    def log_message(self, _format: str, *_args: str | int | float | None) -> None:
        """Keep fixture request metadata out of the selected audit report.

        Args:
            _format (str): Unused HTTP server access-log format.
            *_args (str | int | float | None): Unused access-log parameters.
        Returns:
            None: The test records only redacted mutation facts.
        """
        return None
