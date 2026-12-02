# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/qt_import_endurance_measurements.py
# Module Type: Native Qt endurance fixture helper
# Purpose: Sample bounded Qt Import workload owners without changing production.
# Responsibilities:
#   - Observe queue, timer, cache, thread, process and profile-size measurements.
#   - Hold the real optional Activity append and release it deterministically.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Measure selected Qt endurance owners in a native fixture."""

import ctypes
import os
from collections import deque
from contextlib import ExitStack
from pathlib import Path
from queue import Queue
from threading import Event, enumerate as enumerate_threads
import time
from typing import Callable, Deque
from unittest.mock import patch

from PySide6.QtCore import QThread, QThreadPool, QTimer

from uploader.models import ActivityEvent, JsonValue
from uploader.import_commands import ImportEventPayload
from uploader.qt_application import QtWindow
from uploader.qt_read_lane import QtReadLane
from uploader.windows_game_processes import (
    ERROR_NO_MORE_FILES,
    TH32CS_SNAPPROCESS,
    ProcessEntry,
    WindowsGameProcesses,
)

# Purpose: Bound how long a native fixture may hold optional Activity storage.
# Type: float. Units: seconds. Scope: one measurement probe's held append.
# Consumers: QtImportEnduranceProbe.hold_activity.
# Rationale: A 30-second ceiling leaves time for native CI teardown while
# ensuring the fixture always releases the actual append operation.
ACTIVITY_HOLD_DEADLINE_SECONDS = 30.0
ImportEvent = dict[str, str | ImportEventPayload] | tuple[str, str]


class TimedQueue(Queue[ImportEvent]):
    """Record queue high-water and oldest-item age with the same Queue rules."""

    def __init__(self, maxsize: int, clock: Callable[[], float]) -> None:
        """Create a bounded queue whose timestamps use the fixture clock.

        Args:
            maxsize (int): Existing queue capacity to preserve exactly.
            clock (Callable[[], float]): Monotonic or virtual fixture clock.
        Returns:
            None: Creates an empty instrumented queue.
        """
        self._clock = clock
        self._enqueued: Deque[tuple[float, float]] = deque()
        self.high_water = 0
        self.max_dequeue_age = 0.0
        self.max_real_dequeue_age = 0.0
        super().__init__(maxsize=maxsize)

    def _put(self, item: ImportEvent) -> None:
        """Store one item and its matching enqueue time under Queue's mutex.

        Args:
            item (ImportEvent): Event accepted by the standard bounded Queue.
        Returns:
            None: Appends one timestamp after the base queue accepts the item.
        """
        super()._put(item)
        self._enqueued.append((self._clock(), time.monotonic()))
        self.high_water = max(self.high_water, self._qsize())

    def _get(self) -> ImportEvent:
        """Remove one event and its timestamp under Queue's mutex.

        Returns:
            ImportEvent: The oldest event, preserving FIFO queue behavior.
        """
        virtual_stamp, real_stamp = self._enqueued.popleft()
        self.max_dequeue_age = max(
            self.max_dequeue_age,
            max(0.0, self._clock() - virtual_stamp),
        )
        self.max_real_dequeue_age = max(
            self.max_real_dequeue_age,
            time.monotonic() - real_stamp,
        )
        return super()._get()

    def metrics(self) -> dict[str, JsonValue]:
        """Snapshot queue depth and age metrics under the Queue mutex.

        Returns:
            dict[str, JsonValue]: Exact depth, cap, high-water and current and
                maximum observed age values from one atomic observation.
        """
        with self.mutex:
            virtual_stamp, real_stamp = (
                self._enqueued[0] if self._enqueued else (self._clock(), time.monotonic())
            )
            return {
                'depth': self._qsize(),
                'capacity': self.maxsize,
                'high_water': self.high_water,
                'oldest_age_seconds': (
                    max(0.0, self._clock() - virtual_stamp) if self._enqueued else 0.0
                ),
                'max_dequeue_age_seconds': self.max_dequeue_age,
                'oldest_real_age_seconds': (
                    time.monotonic() - real_stamp if self._enqueued else 0.0
                ),
                'max_real_dequeue_age_seconds': self.max_real_dequeue_age,
            }


class QtImportEnduranceProbe:
    """Collect scoped resource samples from one real Qt Import window."""

    def __init__(
        self,
        window: QtWindow,
        clock: Callable[[], float],
        owned_profile_state_bytes: Callable[[Path], dict[str, JsonValue]],
    ) -> None:
        """Bind a real Qt shell and instrument its idle Import event queue.

        Args:
            window (QtWindow): Native shell whose Import has no admitted worker.
            clock (Callable[[], float]): Monotonic or deterministic test clock.
            owned_profile_state_bytes (Callable[[Path], dict[str, JsonValue]]):
                Fixture-owned byte-count snapshot for profile files.
        Returns:
            None: Prepares queue instrumentation and Activity hold events.
        Raises:
            RuntimeError: Import has pending data and cannot be safely replaced.
        """
        self.window = window
        self.clock = clock
        self._profile_bytes = owned_profile_state_bytes
        flow = window.import_flow
        if flow is None:
            raise RuntimeError('Import instrumentation requires an attached flow.')
        self.flow = flow
        original_queue = flow._events
        if not isinstance(original_queue, Queue) or not original_queue.empty():
            raise RuntimeError('Import event queue must be an empty Queue.')
        if flow.busy():
            raise RuntimeError('Import instrumentation must precede admission.')
        self.import_events = TimedQueue(original_queue.maxsize, clock)
        flow._events = self.import_events
        self.activity_entered = Event()
        self.activity_release = Event()
        self.activity_hold_timed_out = Event()

    def hold_activity(self, patches: ExitStack) -> None:
        """Hold the exact Activity store append until released or bounded out.

        Args:
            patches (ExitStack): Fixture-owned stack that restores the store
                method during teardown.
        Returns:
            None: Installs a wrapper which always calls the real append after
                release or the fixture-specific hold deadline.
        Raises:
            RuntimeError: This window has no real optional Activity writer.
        """
        writer = self.window._activity_writer
        if writer is None:
            raise RuntimeError('Window has no Activity writer to hold.')
        store = writer._store
        original = store.append_events

        def append_events(events: list[ActivityEvent]) -> None:
            """Pause this writer at the real storage boundary, then append.

            Args:
                events (list[ActivityEvent]): Event batch owned by
                    ActivityWriter.
            Returns:
                None: Preserves the original durable append exactly once.
            """
            self.activity_entered.set()
            if not self.activity_release.wait(ACTIVITY_HOLD_DEADLINE_SECONDS):
                self.activity_hold_timed_out.set()
            original(events)

        patches.enter_context(patch.object(store, 'append_events', append_events))

    def sample(self) -> dict[str, JsonValue]:
        """Return exact observable counters and explicit scope limitations.

        Returns:
            dict[str, JsonValue]: JSON-compatible values sampled on the Qt
                thread, including null native process counts if enumeration
                cannot be completed.
        """
        window = self.window
        flow = self.flow
        import_queue = self.import_events.metrics()
        import_queue['active_or_pending'] = flow.busy()
        worker, upload = flow._worker, flow._upload
        live_import_owners = {
            id(owner) for owner in (worker, upload) if self._worker_alive(owner)
        }
        activity: dict[str, JsonValue] = self._activity_sample()
        lanes: list[dict[str, JsonValue]] = []
        for lane in window.findChildren(QtReadLane):
            terminal_lock = getattr(lane, '_terminal_lock', None)
            if terminal_lock is None:
                terminal = None
            else:
                with terminal_lock:
                    terminal = lane._terminal_event is not None
            events = getattr(lane, '_events', None)
            lanes.append({
                'active_or_pending': lane.busy(),
                'active': bool(getattr(lane, '_active', False)),
                'pending': getattr(lane, '_pending', None) is not None,
                'data_depth': events.qsize() if events is not None else None,
                'data_capacity': getattr(events, 'maxsize', None),
                'terminal_pending': terminal,
            })
        timers = [
            {
                'active': timer.isActive(),
                'interval_ms': timer.interval(),
                'name': timer.objectName(),
            }
            for timer in window.findChildren(QTimer)
        ]
        native_processes = self._native_process_sample()
        python_threads = enumerate_threads()
        return {
            'import_queue': import_queue,
            'import_workers': {
                'preflight_alive': self._worker_alive(worker) if worker is not upload else None,
                'upload_alive': self._worker_alive(upload),
                'live_count': len(live_import_owners),
            },
            'activity_writer': activity,
            'qt_read_lanes': lanes,
            'capture_events': self._queue_sample(
                getattr(getattr(window.capture, 'commands', None), 'events', None),
            ),
            'capture_owner': self._capture_sample(),
            'ai_events': self._queue_sample(
                getattr(getattr(window, 'ai', None), '_events', None),
            ),
            'ai_owner': {
                'running': window.ai.running(),
                'lane_busy': window.ai._lane.busy(),
                'dependency_lane_busy': window.ai._dependency_lane.busy(),
            } if window.ai is not None else None,
            'photos_cache': self._photos_cache_sample(),
            'qt_timers': timers,
            'qt_threads': self._qt_thread_sample(),
            'python_threads': {
                'count': len(python_threads),
                'names': sorted(thread.name for thread in python_threads),
            },
            'native_processes': native_processes,
            'profile_state_bytes': self._profile_bytes(window.profile),
            'observation_scope': {
                'thread_count': 'Python threads are exact for this process; '
                'QThread and OS process values are separate samples.',
                'queue_scope': 'Only named Qt owner queues and discovered '
                'QtReadLane instances are included.',
                'memory_scope': 'Profile byte counts are fixture supplied; '
                'Qt native allocations and total RSS are not inferred.',
                'process_scope': 'Native process counts are null unless the '
                'Toolhelp snapshot reaches its documented terminal status.',
            },
        }

    def _activity_sample(self) -> dict[str, JsonValue]:
        """Read Activity queue and worker state under its condition lock.

        Returns:
            dict[str, JsonValue]: Pending count/capacity and physical writer
                state; nulls when the optional writer is absent.
        """
        writer = self.window._activity_writer
        if writer is None:
            return {'present': False}
        with writer._condition:
            return {
                'present': True,
                'pending': len(writer._pending),
                'capacity': writer._pending.maxlen,
                'writing': writer._writing,
                'alive': writer._thread.is_alive(),
                'closing': writer._closing,
                'write_failed': writer._write_failed,
            }

    @staticmethod
    def _queue_sample(queue: object | None) -> dict[str, JsonValue] | None:
        """Return queue depth and configured capacity when an owner has one.

        Args:
            queue (object{} | None): Observed standard Queue or no owner queue.
        Returns:
            dict[str, JsonValue] | None: Exact qsize/maxsize values or None
                when this owner does not expose a compatible Queue.
        """
        if not isinstance(queue, Queue):
            return None
        return {'depth': queue.qsize(), 'capacity': queue.maxsize}

    def _photos_cache_sample(self) -> dict[str, JsonValue]:
        """Report bounded decoded thumbnails and separately count metadata.

        Returns:
            dict[str, JsonValue]: Exact retained decoded-cache counters and
                current information-map count for the Photos owner.
        """
        photos = self.window.photos
        retained = getattr(photos, '_retained', None)
        info = getattr(photos, '_photo_info_cache', None)
        return {
            'retained_entries': len(retained) if retained is not None else 0,
            'retained_bytes': getattr(photos, '_retained_bytes', None),
            'info_entries': len(info) if info is not None else 0,
        }

    def _capture_sample(self) -> dict[str, JsonValue] | None:
        """Read exact scalar capture status and physical-owner queue values.

        Returns:
            dict[str, JsonValue] | None: Selected current CaptureStatus facts,
                or None when the optional capture owner is absent.
        """
        capture = self.window.capture
        if capture is None:
            return None
        commands = getattr(capture, 'commands', None)
        snapshot_provider = getattr(commands, 'snapshot', None)
        status = snapshot_provider() if callable(snapshot_provider) else None
        fields = (
            'phase', 'alive', 'watcher_worker_active', 'utc_owner_alive',
            'utc_close_uncontested', 'recording', 'finishing',
            'context_cleanup_failed',
        )
        return {
            'busy': capture.busy(),
            'status': {
                name: getattr(status, name)
                for name in fields if status is not None
            },
        }

    @staticmethod
    def _worker_alive(worker: object | None) -> bool | None:
        """Return a worker's physical liveness when its port exposes it.

        Args:
            worker (object{} | None): Optional Import worker or preparation port.
        Returns:
            bool | None: Exact `is_alive()` result, or None without that port.
        """
        is_alive = getattr(worker, 'is_alive', None)
        return bool(is_alive()) if callable(is_alive) else None

    def _qt_thread_sample(self) -> dict[str, JsonValue]:
        """Sample window-owned QThreads and the shared global thread pool.

        Returns:
            dict[str, JsonValue]: Window-owned/running QThread counts and pool
                active/max worker counts, separate from Python thread counts.
        """
        threads = self.window.findChildren(QThread)
        pool = QThreadPool.globalInstance()
        return {
            'registered': len(threads),
            'running': sum(1 for thread in threads if thread.isRunning()),
            'pool_active': pool.activeThreadCount(),
            'pool_max': pool.maxThreadCount(),
        }

    @staticmethod
    def _native_process_sample() -> dict[str, JsonValue]:
        """Count process/thread records using the existing read-only Win32 API.

        Returns:
            dict[str, JsonValue]: Total processes, current-process OS threads,
                and descendant count, or null counters when the snapshot is
                unavailable or incomplete.
        """
        unavailable: dict[str, JsonValue] = {
            'total_processes': None,
            'current_process_threads': None,
            'child_processes': None,
            'available': False,
        }
        if os.name != 'nt':
            return unavailable
        try:
            kernel = WindowsGameProcesses().kernel
            snapshot = kernel.CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0)
        except (AttributeError, OSError, TypeError, ValueError):
            return unavailable
        if snapshot in (None, ctypes.c_void_p(-1).value):
            return unavailable
        entries: list[tuple[int, int, int]] = []
        entry = ProcessEntry()
        entry.size = ctypes.sizeof(entry)
        try:
            more = kernel.Process32FirstW(snapshot, ctypes.byref(entry))
            while more:
                entries.append((int(entry.pid), int(entry.parent), int(entry.threads)))
                more = kernel.Process32NextW(snapshot, ctypes.byref(entry))
            if ctypes.get_last_error() != ERROR_NO_MORE_FILES:
                return unavailable
        except (OSError, TypeError, ValueError):
            return unavailable
        finally:
            kernel.CloseHandle(snapshot)
        current_pid = os.getpid()
        children: dict[int, list[int]] = {}
        current_threads: int | None = None
        for pid, parent, thread_count in entries:
            children.setdefault(parent, []).append(pid)
            if pid == current_pid:
                current_threads = thread_count
        if current_threads is None:
            return unavailable
        descendants: set[int] = set()
        frontier = list(children.get(current_pid, ()))
        while frontier:
            child = frontier.pop()
            if child in descendants:
                continue
            descendants.add(child)
            frontier.extend(children.get(child, ()))
        return {
            'total_processes': len(entries),
            'current_process_threads': current_threads,
            'child_processes': len(descendants),
            'available': True,
        }
