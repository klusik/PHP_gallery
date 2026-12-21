# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/input.py
# Module Type: Canonical overlay input contract
# Purpose: Describe one read-only view of the current live flight session.
# Responsibilities: Carry coherent observations and session-matched dispatch data.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass

from ..flight_data import FlightSample
from ..flight_simbrief import DispatchPlan


@dataclass(frozen=True)
class OverlayInput:
    """Keep the live presentation sample bound to its canonical session.

    Receipt time is monotonic host time. A None sample can accompany a paused
    simulator or a connection gap. A None session ID precedes the first valid
    live observation or follows retirement of the current acquisition owner.
    Phase carries the acquisition owner's committed phase, including during
    freshness gaps. An injected observation source may omit it.
    """

    session_id: str | None = None
    sample: FlightSample | None = None
    received_at: float | None = None
    aircraft: str | None = None
    dispatch: DispatchPlan | None = None
    phase: str | None = None
