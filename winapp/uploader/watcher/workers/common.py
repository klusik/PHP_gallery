# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/workers/common.py
# Module Type: Windows Worker Support
# Purpose: Own shared local observation primitives used by Watcher workers.
# Responsibilities:
#   - Detect when copied files have stopped changing before upload admission.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Shared local observation primitives for Watcher workers."""

import time
from pathlib import Path
from typing import Dict, Tuple

from ..queue import WATCH_QUEUE_STABILITY_MIN_SECONDS

class FileStabilityTracker:
    """
    Detects when copied files have stopped changing.

    Files copied into a watched folder are often visible before the copy is
    complete. Uploading such a file would produce truncated images or server-side
    errors. This tracker waits until physical file identity, size and
    modification time remain unchanged for the configured monotonic duration.
    """

    def __init__(self, stable_seconds: float) -> None:
        """Create a stability tracker with a monotonic quiet interval.

        Args:
            stable_seconds (float): Required unchanged duration before a file
                is eligible for upload. The configured minimum always applies.

        Returns:
            None: Initializes an empty per-path observation cache.
        """
        self.stable_seconds = max(WATCH_QUEUE_STABILITY_MIN_SECONDS, stable_seconds)
        self._seen: Dict[Path, Tuple[int, int, int, float, float]] = {}

    def observe(self, path: Path) -> None:
        """Seed a source's live quiet interval without waiting for FIFO dispatch.

        Args:
            path (Path): Accepted source whose current physical identity, size
                and mtime begin or continue an in-process stability interval.
        Returns:
            None: Uses monotonic time and leaves missing files unobserved.
        """
        try:
            stat_result = path.stat()
        except OSError:
            self._seen.pop(path, None)
            return
        size = int(stat_result.st_size)
        mtime = float(stat_result.st_mtime)
        device = int(stat_result.st_dev)
        inode = int(stat_result.st_ino)
        now = time.monotonic()
        previous = self._seen.get(path)
        if (previous is None or previous[:4] != (
                device, inode, size, mtime)):
            self._seen[path] = (device, inode, size, mtime, now)

    def stable(self, path: Path) -> bool:
        """Check whether identity, size and mtime remained unchanged long enough.

        Args:
            path (Path): File path to inspect.

        Returns:
            bool: True after the monotonic quiet interval; False when the path
                is missing, newly observed or changed.
        """
        try:
            stat = path.stat()
        except OSError:
            self._seen.pop(path, None)
            return False

        size = int(stat.st_size)
        mtime = float(stat.st_mtime)
        device = int(stat.st_dev)
        inode = int(stat.st_ino)
        now = time.monotonic()
        previous = self._seen.get(path)

        # A new physical generation or changed bytes restarts the timer even
        # when replacement metadata happens to preserve size and mtime.
        if (previous is None or previous[:4] != (
                device, inode, size, mtime)):
            self._seen[path] = (device, inode, size, mtime, now)
            return False

        return now - previous[4] >= self.stable_seconds
