# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/gallery_thumbnail_retry.py
# Module Type: Shared gallery viewport owner
# Purpose: Keep Photos viewport read retry timing and prior ownership independent of GUI.
# Responsibilities: Plan one retry, enforce its monotonic wait and observe physical exit.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Plan bounded serial retries for one mounted Photos viewport read."""

from dataclasses import dataclass
from math import ceil
import random
from threading import Event
from typing import Callable

from .linking import THUMBNAIL_BATCH_RETRY_SECONDS
from .retry_timing import bounded_retry_delay


# Purpose: Limit automatic thumbnail retry frequency during a persistent outage.
# Type: float. Units: seconds. Scope: one visible gallery's passive retry timer.
# Consumers: GalleryThumbnailRetry.start. Rationale: Spacing grows to thirty
# seconds; a validated server delay may require a longer wait.
MEDIA_VIEWPORT_RETRY_MAX_SECONDS = 30.0

# Purpose: Space serial retries increasingly while a temporary fault persists.
# Type: int. Units: multiplier. Scope: one viewport's local retry delay.
# Consumers: GalleryThumbnailRetry.start. Rationale: Doubling reaches the
# request-cadence cap promptly without delaying the first recovery.
MEDIA_VIEWPORT_RETRY_MULTIPLIER = 2

# Purpose: Observe a held physical read after its retry time is reached.
# Type: int. Units: milliseconds. Scope: one pending native viewport retry.
# Consumers: GalleryThumbnailRetry.wait_milliseconds.
# Rationale: One check per second avoids spinning while a provider still owns I/O.
THUMBNAIL_RETRY_PHYSICAL_POLL_MS = 1000


@dataclass(frozen=True)
class ThumbnailRetry:
    """Transfer a safe minimum wait and the preceding read's release witness."""

    delay_seconds: float
    operation_finished: Event | None


class GalleryThumbnailRetry:
    """Keep one viewport retry while its preceding read may still be physical."""

    def __init__(
        self, *, retry_jitter_sample: Callable[[], float] | None = None,
    ) -> None:
        """Initialize an idle viewport with the first retry delay.

        Args:
            retry_jitter_sample (Callable[[], float] | None): Optional owned
                sample source for deterministic tests; None creates a private PRNG.
        Returns:
            None: No request, clock or toolkit is accessed.
        """
        self.deadline: float | None = None
        self._operation_finished: Event | None = None
        self._next_delay = THUMBNAIL_BATCH_RETRY_SECONDS
        self._retry_count = 0
        self._retry_jitter_sample = (
            retry_jitter_sample or random.Random().random
        )

    def start(self, retry: ThumbnailRetry, *, now: float) -> float:
        """Plan one serial retry using delay and bounded local backoff.

        Args:
            retry (ThumbnailRetry): Confirmed wait floor and prior physical witness.
                A zero delay indicates the caller already observed the cooldown.
            now (float): Current monotonic time, in seconds.

        Returns:
            float: Chosen delay in seconds for optional native status display.
                A duplicate request keeps the existing deadline and witness.
        """
        if self.deadline is not None:
            return max(0.0, self.deadline - now)
        if retry.delay_seconds == 0:
            delay = 0.0
        else:
            local_delay = self._next_delay
            sample = self._retry_jitter_sample() if self._retry_count else 0.0
            delay = bounded_retry_delay(
                local_delay, MEDIA_VIEWPORT_RETRY_MAX_SECONDS,
                max(0.0, retry.delay_seconds), repeated=self._retry_count > 0,
                jitter_sample=sample,
            )
            self._retry_count += 1
            self._next_delay = min(
                MEDIA_VIEWPORT_RETRY_MAX_SECONDS,
                self._next_delay * MEDIA_VIEWPORT_RETRY_MULTIPLIER,
            )
        self.deadline = now + delay
        self._operation_finished = retry.operation_finished
        return delay

    def wait_milliseconds(
        self, *, now: float, prior_view_worker_active: bool = False,
    ) -> int | None:
        """Return the earliest wake while the deadline or prior owner holds.

        Args:
            now (float): Current monotonic time, in seconds.
            prior_view_worker_active (bool): Whether the viewport still observes
                its preceding read worker before admitting another request.

        Returns:
            int | None: Milliseconds until another observation, or None once
                the current retry may re-enter normal viewport admission.
        """
        if self.deadline is None:
            return None
        remaining = self.deadline - now
        if remaining > 0:
            # The clocks use seconds. Native timer adapters use milliseconds.
            return ceil(remaining * 1000)
        if prior_view_worker_active or (
            self._operation_finished is not None and not self._operation_finished.is_set()
        ):
            return THUMBNAIL_RETRY_PHYSICAL_POLL_MS
        return None

    def cancel(self) -> None:
        """Withdraw this viewport's logical retry.

        Returns:
            None: Releases the observation without releasing a physical owner.
        """
        self.deadline = None
        self._operation_finished = None

    def reset(self) -> None:
        """Clear the retry and return to first-attempt spacing.

        Returns:
            None: A fresh viewport or successful read starts at the base delay.
        """
        self.cancel()
        self._next_delay = THUMBNAIL_BATCH_RETRY_SECONDS
        self._retry_count = 0
