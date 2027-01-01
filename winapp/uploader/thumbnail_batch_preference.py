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
from threading import Event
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
