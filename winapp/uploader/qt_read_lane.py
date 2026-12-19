# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_read_lane.py
# Module Type: Qt worker bridge
# Purpose: Run cancellable reads away from the main thread.
# Responsibilities: Bound in-flight results and deliver current events through
#   a queued Qt signal with ordered lifecycle completion.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Deliver bounded, generation-owned data to Qt views."""

from dataclasses import dataclass
import logging
from queue import Empty, Full, Queue
from threading import Event, Lock, Thread
from typing import Callable, Generic, TypeVar

from PySide6.QtCore import QObject, Qt, Signal, Slot

ReadValue = TypeVar("ReadValue")

# Purpose: Bound replaceable visual results waiting on the Qt event loop.
# Type: int. Units: events. Scope: one read lane.
# Consumers: QtReadLane.
# Rationale: Four slots bound the queue while keeping the receiver responsive.
RESULT_LIMIT = 4
# Purpose: Recheck cancellation when a GUI publication queue stays full.
# Type: float. Units: seconds. Scope: a worker's interruptible queue wait.
# Consumers: QtReadLane._publish.
# Rationale: 50 ms bounds cancellation without spinning in a held UI frame.
RESULT_WAIT_SECONDS = 0.05


class ReadCancelled(RuntimeError):
    """Stop publication when a read loses its owning view or generation."""


@dataclass(frozen=True)
class _ReadEvent(Generic[ReadValue]):
    """Transfer one typed value or ordered terminal result across the lane."""

    generation: int
    value: ReadValue | None
    terminal: bool = False
    failure: str = ""


class QtReadLane(QObject, Generic[ReadValue]):
    """Serialize reads and retain only the latest replacement request."""

    wake = Signal()

    def __init__(
        self, receive: Callable[[ReadValue], None],
        finish: Callable[[str], None], parent: QObject, *,
        dispose: Callable[[ReadValue], None] | None = None,
    ) -> None:
        """Bind a view's GUI-thread receivers and prepare its result queue.

        Args:
            receive (Callable[[ReadValue], None]): Applies one current value.
            finish (Callable[[str], None]): Receives a safe error class or
                empty success from the current read after its last value.
            parent (QObject): Qt owner whose lifetime bounds presentation.
            dispose (Callable[[ReadValue], None] | None): Optional cleanup
                for a payload whose generation was withdrawn before delivery.
        Returns:
            None: Creates a lane with no admitted operation.
        """
        super().__init__(parent)
        self._owner_name = type(parent).__name__
        self._receive = receive
        self._finish = finish
        self._dispose = dispose
        self._events: Queue[_ReadEvent[ReadValue]] = Queue(maxsize=RESULT_LIMIT)
        self._terminal_lock = Lock()
        self._terminal_event: _ReadEvent[ReadValue] | None = None
        self._closed = Event()
        self._cancelled = Event()
        self._generation = 0
        self._active = False
        self._presentation_failure = ''
        self._pending: Callable[[Event, Callable[[ReadValue], None]], None] | None = None
        self.wake.connect(self._deliver, Qt.ConnectionType.QueuedConnection)

    def busy(self) -> bool:
        """Report foreground demand from the owning Qt thread.

        Returns:
            bool: True while a live or replacement command still owns the lane.
        """
        return self._active or self._pending is not None

    def observe(self) -> None:
        """Deliver one buffered event during the owner's existing Qt poll.

        Returns:
            None: Provides bounded wake-loss recovery without retiring a live
                worker before its ordered terminal event arrives.
        """
        with self._terminal_lock:
            terminal_available = self._terminal_event is not None
        if terminal_available or not self._events.empty():
            self._deliver()

    def submit(
        self, task: Callable[[Event, Callable[[ReadValue], None]], None],
    ) -> None:
        """Replace prior work with the newest view-owned read.

        Args:
            task (Callable[[Event, Callable[[ReadValue], None]], None]): Worker
                procedure which sees cancellation and publishes typed values.
        Returns:
            None: Starts immediately or replaces one pending operation.
        """
        if self._closed.is_set():
            return
        self.cancel()
        self._pending = task
        self._start_pending()

    def cancel(self) -> None:
        """Fence earlier results even if their I/O has yet to finish.

        Returns:
            None: Cancels active input and discards the pending replacement.
        """
        self._generation += 1
        self._cancelled.set()
        self._pending = None
        self._presentation_failure = ''

    def close(self) -> None:
        """Withdraw the view while any cancelled read winds down independently.

        Returns:
            None: Stops new results and clears queued callbacks for this view.
        """
        self._closed.set()
        self.cancel()
        with self._terminal_lock:
            self._terminal_event = None
        while True:
            try:
                event = self._events.get_nowait()
            except Empty:
                break
            if event.value is not None and self._dispose is not None:
                try:
                    self._dispose(event.value)
                except Exception as error:
                    self._log_lifecycle_failure(error)

    def _start_pending(self) -> None:
        """Run the latest pending task after the prior terminal event.

        Returns:
            None: At most one worker has permission to perform this lane's I/O.
                Failed admission retires the lane; admitted work delivers its
                own ordered terminal record even if Thread.start raises.
        """
        task = self._pending
        if task is None or self._active or self._closed.is_set():
            return
        self._pending = None
        self._active = True
        self._cancelled = Event()
        generation, cancelled = self._generation, self._cancelled
        # The target and failed-start path compete only for admission, never
        # for a lock covering I/O, callbacks or Qt result delivery.
        admission_lock = Lock()
        entered = False
        rejected = False

        def run() -> None:
            """Acquire this generation's admission before performing any I/O.

            Returns:
                None: Runs the captured task or ignores a withdrawn late start.
            """
            nonlocal entered
            with admission_lock:
                if rejected:
                    return
                entered = True
            self._run(generation, cancelled, task)

        try:
            thread = Thread(
                target=run, daemon=True, name="PHPGalleryQtRead",
            )
            thread.start()
        except Exception as error:
            with admission_lock:
                if entered:
                    # Even a completed worker owns its buffered terminal.
                    return
                rejected = True
            logging.getLogger(__name__).warning(
                'Qt worker admission failed: owner=%s task=%s error=%s',
                self._owner_name, getattr(task, '__qualname__', type(task).__name__),
                type(error).__name__,
            )
            self._active = False
            if not self._closed.is_set():
                try:
                    self._finish(type(error).__name__)
                except Exception as finish_error:
                    self._log_lifecycle_failure(finish_error)
            self._start_pending()

    def _run(
        self, generation: int, cancelled: Event,
        task: Callable[[Event, Callable[[ReadValue], None]], None],
    ) -> None:
        """Execute a read and publish terminal state after its data events.

        Args:
            generation (int): Exact view request identity.
            cancelled (Event): Cancellation fence shared with the read owner.
            task (Callable[[Event, Callable[[ReadValue], None]], None]): Read
                command producing worker-owned results.
        Returns:
            None: Transfers data into the bounded queue and stores one ordered
                terminal record outside that full-capacity data queue.
        """
        failure = ""
        try:
            task(cancelled, lambda value: self._publish(
                _ReadEvent(generation, value), cancelled,
            ))
        except ReadCancelled:
            pass
        except BaseException as error:  # noqa: BLE001
            failure = type(error).__name__
            logging.getLogger(__name__).warning(
                'Qt worker failed: owner=%s task=%s error=%s',
                self._owner_name, getattr(task, '__qualname__', type(task).__name__),
                failure,
            )
        finally:
            terminal = _ReadEvent(generation, None, True, failure)
            with self._terminal_lock:
                if not self._closed.is_set():
                    self._terminal_event = terminal
            if not self._closed.is_set():
                try:
                    self._emit_wake()
                except RuntimeError:
                    # The owner's bounded poll can consume the terminal record.
                    pass

    def _publish(self, event: _ReadEvent[ReadValue], cancelled: Event | None) -> None:
        """Backpressure the worker until the GUI admits one data event.

        Args:
            event (_ReadEvent[ReadValue]): One immutable nonterminal result.
            cancelled (Event | None): Optional cancellation for data events.
                Data cancellation fence; terminal state has a separate slot.
        Returns:
            None: A queued wake targets the receiver's Qt thread.
        Raises:
            ReadCancelled: The view or read no longer accepts the result.
        """
        while not self._closed.is_set() and (cancelled is None or not cancelled.is_set()):
            try:
                self._events.put(event, timeout=RESULT_WAIT_SECONDS)
            except Full:
                continue
            if not self._closed.is_set():
                try:
                    self._emit_wake()
                except RuntimeError as error:
                    raise ReadCancelled from error
            return
        raise ReadCancelled

    @Slot()
    def _deliver(self) -> None:
        """Deliver one current result or its ordered terminal record.

        Returns:
            None: GUI callbacks run only on the owning event-loop thread.
        """
        with self._terminal_lock:
            terminal = self._terminal_event
        try:
            event = self._events.get_nowait()
        except Empty:
            if terminal is None:
                return
            with self._terminal_lock:
                if self._terminal_event is not terminal:
                    return
                self._terminal_event = None
            event = terminal
        if event.terminal:
            self._active = False
            try:
                if event.generation == self._generation and not self._closed.is_set():
                    failure = event.failure or self._presentation_failure
                    self._presentation_failure = ''
                    self._finish(failure)
            except Exception as error:
                self._log_lifecycle_failure(error)
            finally:
                self._start_pending()
        elif (event.generation == self._generation and event.value is not None
                and not self._closed.is_set()):
            try:
                self._receive(event.value)
            except Exception as error:
                self._presentation_failure = 'presentation_' + type(error).__name__
                self._log_lifecycle_failure(error)
        elif event.value is not None and self._dispose is not None:
            try:
                self._dispose(event.value)
            except Exception as error:
                self._log_lifecycle_failure(error)

    def _log_lifecycle_failure(self, error: Exception) -> None:
        """Record a callback failure without changing lane ownership.

        Args:
            error (Exception): Exception raised by a GUI lifecycle callback.
        Returns:
            None: Writes a sanitized class name to the application log.
        """
        logging.getLogger(__name__).error(
            'Qt read lane callback failed: %s', type(error).__name__,
        )

    def _emit_wake(self) -> None:
        """Queue one delivery wake through a patchable Python method.

        Returns:
            None: The Qt signal schedules delivery in the owning event loop.
        """
        self.wake.emit()
