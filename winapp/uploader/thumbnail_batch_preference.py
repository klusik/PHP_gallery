# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/thumbnail_batch_preference.py
# Module Type: Shared thumbnail preference persistence
# Purpose: Apply the next thumbnail batch preference with bounded transient retry.
# Responsibilities: Reuse atomic preference storage without holding GUI owners.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Persist a selected thumbnail batch size with a small transient retry."""

import errno
from pathlib import Path
from queue import Queue
from threading import Event, Lock, Thread
import time

from .config import save_thumbnail_batch_size

# Purpose: Retry only short, known file-sharing refusals.
# Type: frozenset[int]. Units: OS error codes. Scope: preference file writes.
# Consumers: save_thumbnail_batch_preference. Rationale: these indicate a
# transient lock/interruption; permission, capacity and structural errors stop.
TRANSIENT_WRITE_ERRNOS = frozenset((errno.EINTR, errno.EAGAIN, errno.EBUSY))
# Purpose: Bound attempts for one still-selected thumbnail preference.
# Type: int. Units: attempts. Scope: one batch-size save intent.
# Consumers: save_thumbnail_batch_preference. Rationale: three attempts allow
# two brief lock releases without an unbounded settings operation.
THUMBNAIL_WRITE_ATTEMPTS = 3
# Purpose: Bound wait time between preference write attempts.
# Type: tuple[float, ...]. Units: seconds. Scope: one batch-size save intent.
# Consumers: save_thumbnail_batch_preference. Rationale: 100/200 ms keeps the
# retry responsive while allowing a short antivirus or indexer file hold.
THUMBNAIL_WRITE_BACKOFF_SECONDS = (0.1, 0.2)


def _is_known_transient_write(error: OSError) -> bool:
    """Classify only OS errors with a known temporary file-lock meaning.

    Args:
        error (OSError): Failure raised by the atomic preference writer.
    Returns:
        bool: True for an interrupted/busy resource or Windows sharing lock.
    """
    if error.errno in TRANSIENT_WRITE_ERRNOS:
        return True
    return getattr(error, "winerror", None) in (32, 33)


def save_thumbnail_batch_preference(
    profile: Path, size: int, cancelled: Event | None = None,
) -> None:
    """Save one exact selected batch size, retrying known transient locks.

    Args:
        profile (Path): Owned per-user profile containing the preference file.
        size (int): Supported batch size captured from the Settings selection.
        cancelled (Event | None): Optional signal that this selection no
            longer owns retry admission.
    Returns:
        None: Returns only after the atomic writer verifies the exact value.
    Raises:
        OSError: Persistence failed or the selection was cancelled.
        ValueError: The selected size is unsupported.
    """
    for attempt in range(THUMBNAIL_WRITE_ATTEMPTS):
        if cancelled is not None and cancelled.is_set():
            raise OSError("Thumbnail preference save was superseded.")
        try:
            save_thumbnail_batch_size(profile, size)
            return
        except OSError as error:
            if (attempt + 1 >= THUMBNAIL_WRITE_ATTEMPTS
                    or not _is_known_transient_write(error)):
                raise
            delay = THUMBNAIL_WRITE_BACKOFF_SECONDS[attempt]
            if cancelled is not None:
                if cancelled.wait(delay):
                    raise OSError("Thumbnail preference save was superseded.")
            else:
                time.sleep(delay)


class ThumbnailBatchPreferenceWorker(Thread):
    """Write one optional preference without acquiring Settings or mode owners."""

    def __init__(
        self, profile: Path, size: int, cancelled: Event,
        events: Queue[dict[str, str | dict[str, int | str]]], generation: int,
    ) -> None:
        """Capture one exact preference intent and its Tk event destination.

        Args:
            profile (Path): Owned local profile containing the preference file.
            size (int): Exact thumbnail batch size selected by the user.
            cancelled (Event): Fences retry after a newer selection takes over.
            events (Queue[dict[str, str | dict[str, int | str]]]): Main-thread
                queue with the event kind and its separate payload.
            generation (int): Monotonic identity for the owning UI instance.
        Returns:
            None: Prepares a daemon worker for one captured selection.
        """
        super().__init__(name="PHPGalleryThumbnailPreference", daemon=True)
        self.profile = profile
        self.size = size
        self.cancelled = cancelled
        self.events = events
        self.generation = generation
        self._entry_lock = Lock()
        self._entry_open = True
        self._entry_started = False

    def withdraw_before_entry(self) -> bool:
        """Prevent a delayed worker from writing after thread startup refusal.

        Returns:
            bool: True only when the worker had not entered persistence.
        """
        with self._entry_lock:
            if self._entry_started:
                return False
            self._entry_open = False
            return True

    def run(self) -> None:
        """Persist the captured choice and publish only a bounded result event.

        Returns:
            None: Posts the exact generation, size and safe failure category.
        """
        with self._entry_lock:
            if not self._entry_open:
                return
            self._entry_started = True
        failure = ""
        try:
            save_thumbnail_batch_preference(
                self.profile, self.size, self.cancelled,
            )
        except Exception as error:
            failure = type(error).__name__
        self.events.put({
            "kind": "thumbnail_preference_result",
            "payload": {
                "generation": self.generation,
                "size": self.size,
                "failure": failure,
            },
        })
