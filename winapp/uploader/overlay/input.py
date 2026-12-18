# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/input.py
# Module Type: Canonical overlay input contract
# Purpose: Describe one read-only view of the current recorder session.
# Responsibilities: Carry matched recorder and cached dispatch references.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass

from ..flight_data import FlightSample
from ..flight_simbrief import DispatchPlan


@dataclass(frozen=True)
class OverlayInput:
    """Keep the live presentation sample bound to its canonical session.

    Sample and dispatch are shared read-only references. Receipt time is
    monotonic host time. A None sample can accompany a paused or reconnecting
    recorder. A None session ID represents an inactive recorder.
    """

    session_id: str | None = None
    sample: FlightSample | None = None
    received_at: float | None = None
    aircraft: str | None = None
    dispatch: DispatchPlan | None = None
