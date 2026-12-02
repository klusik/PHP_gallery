# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/retry_timing.py
# Module Type: Retry timing policy
# Purpose: Add bounded per-owner spread to existing exponential retry delays.
# Responsibilities: Preserve each owner's local floor, cap, and server Retry-After.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Share bounded jitter without sharing retry state between owners."""

import math

# Purpose: Spread repeated exponential retries without shortening local cadence.
# Type: float. Units: fraction of one local retry delay. Scope: gallery and
# Watcher remote retry timers. Consumers: bounded_retry_delay. Rationale: A
# quarter-delay window disperses concurrent retry owners while preserving the
# local exponential floor and the configured maximum.
RETRY_JITTER_FRACTION = 0.25


def bounded_retry_delay(
    local_delay: float, maximum: float, server_floor: float, *,
    repeated: bool, jitter_sample: float,
) -> float:
    """Spread a local exponential delay and retain any larger server floor.

    Args:
        local_delay (float): Owner-computed exponential delay before jitter.
        maximum (float): Owner's local delay ceiling; server floors may exceed it.
        server_floor (float): Validated Retry-After floor, or zero when absent.
        repeated (bool): Whether this is after the exact first local delay.
        jitter_sample (float): Deterministic owner sample in the closed unit interval.
    Returns:
        float: Bounded local delay, raised to server_floor when that is larger.
    Raises:
        ValueError: A delay, cap, floor, or sample is not finite and valid.
    """
    values = (local_delay, maximum, server_floor, jitter_sample)
    if any(not math.isfinite(value) for value in values):
        raise ValueError('Retry timing requires finite values.')
    if (local_delay <= 0 or maximum < local_delay or server_floor < 0
            or not 0 <= jitter_sample <= 1):
        raise ValueError('Retry timing values are outside their accepted bounds.')
    local = local_delay
    if repeated:
        if local < maximum:
            spread = min(
                local * RETRY_JITTER_FRACTION,
                maximum - local,
            )
            local = min(maximum, local + spread * jitter_sample)
        elif jitter_sample:
            # At the cap, spread below it while sample zero preserves exact
            # cap behavior for deterministic compatibility fixtures.
            local = maximum - maximum * RETRY_JITTER_FRACTION * jitter_sample
    return max(local, server_floor)
