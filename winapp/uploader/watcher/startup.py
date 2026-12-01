# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/startup.py
# Module Type: Watcher startup result contract
# Purpose: Describe the durable result passed from background Watcher preparation to Tk.
# Responsibilities:
#   - Keep startup result fields concrete across worker and UI owners.
#   - Preserve exact worker, mode, configuration and flight identities.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Typed result contract for background Watcher startup preparation."""

from typing import TypedDict

from uploader.flight_jobs import FlightPreferences, SessionPlan
from uploader.flight_recorder import FlightRecorder
from uploader.flight_simbrief import DispatchPlan
from uploader.linked_upload import LinkedUploadTarget
from uploader.mode_coordinator import CoordinatedWork, ModeConfigPort
from uploader.watcher.profile import WatcherProfile
from uploader.watcher.state import WatcherConfig
from uploader.watcher.workers.watcher import WatcherThread


class WatcherStartPayload(TypedDict):
    """Carry one exact prepared Watcher startup generation to Tk."""

    generation: int
    cancelled: bool
    worker: WatcherThread | None
    binding: str
    config: WatcherConfig | None
    config_port: ModeConfigPort | None
    profile: WatcherProfile | None
    preferences: FlightPreferences
    dispatch: DispatchPlan | None
    recorder: FlightRecorder | None
    plan: SessionPlan | None
    contextual_flight: bool
    contextual_target: LinkedUploadTarget | None
    error: str
    error_kind: str
    queue_ready: bool
    mode_work: CoordinatedWork | None
    lease_released: bool
    lease_cleanup_error: str
