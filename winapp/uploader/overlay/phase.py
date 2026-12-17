# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/phase.py
# Module Type: Flight overlay presentation
# Purpose: Commit stable display phases from existing simulator observations.
# Responsibilities: Corroborate sustained motion and preserve continuity of
#   the displayed phase through transient or missing evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass
from math import isfinite

from ..flight_data import (
    AIRBORNE_AGL_MINIMUM_METRES,
    PHASE_AIRBORNE_CONFIRM_SAMPLES,
    PHASE_APPROACH_AGL_METRES,
    PHASE_CLIMB_MINIMUM_MPS,
    PHASE_DESCENT_MAXIMUM_MPS,
    PHASE_GOAROUND_GAIN_METRES,
    PHASE_GOAROUND_SUSTAIN_SECONDS,
    PHASE_LEVEL_LIMIT_MPS,
    PHASE_VERTICAL_CONFIRM_SECONDS,
    PHASE_VERTICAL_MAX_GAP_SECONDS,
    REPORT_MOTION_CONFIRM_SECONDS,
    REPORT_MOTION_SPEED_MPS,
    ROLLOUT_TAXI_SPEED_LIMIT_MPS,
    FlightSample,
)


# Separate operational step changes from brief altitude corrections at cruise.
# Type: float. Units: seconds and metres. Scope: one in-flight candidate.
# Consumers: PhaseTracker._vertical_policy.
# Rationale: commissioning defaults retain cruise through small excursions
# while allowing step changes on GA and transport aircraft without an altitude floor.
CRUISE_DEPARTURE_SECONDS = 12.0
CRUISE_DEPARTURE_METRES = 60.0
# Require a meaningful altitude trend in addition to the report's speed threshold.
# Type: float. Units: metres. Scope: ordinary climb or descent confirmation.
# Consumers: PhaseTracker._vertical_policy.
# Rationale: reject noise over the established five-second reporting interval.
VERTICAL_MIN_GAIN_METRES = 9.0
# Stabilize level capture, especially temporary level-offs inside a climb.
# Type: float. Units: seconds and metres. Scope: one cruise candidate.
# Consumers: PhaseTracker._vertical_policy and PhaseTracker._confirm.
# Rationale: require a longer, narrow altitude band when leaving active vertical flight.
LEVEL_CAPTURE_SECONDS = 25.0
INITIAL_LEVEL_SECONDS = 10.0
LEVEL_BAND_METRES = 15.0
# Permit a shorter, continuously descending approach on a local GA circuit.
# Type: float. Units: seconds. Scope: approach on a confirmed airborne sequence.
# Consumers: PhaseTracker._vertical_policy.
# Rationale: late approach must settle before touchdown even on short patterns.
APPROACH_CONFIRM_SECONDS = 4.0
# Use hysteresis when approaching a previously committed directional phase.
# Type: float. Units: metres per second. Scope: one active vertical candidate.
# Consumers: PhaseTracker._motion_phase.
# Rationale: allow moderate variations below the entry threshold without
# treating a true reversal or level-off as continuous evidence.
CONTINUATION_SPEED_FRACTION = 0.75


@dataclass
class _Trend:
    """Hold consecutive evidence for one provisional phase."""

    phase: str
    started: float
    altitude: float
    low: float
    high: float


class PhaseTracker:
    """Project committed phases independently of report classifications."""

    def __init__(self) -> None:
        """Create a tracker with no session or usable motion.

        Returns:
            None: Starts in unknown with empty provisional state.
        """
        self.phase = "unknown"
        self._trend: _Trend | None = None
        self._last_frame_at: float | None = None
        self._airborne_frames = 0
        self._ground_frames = 0
        self._ground_witness = False
        self._has_flown = False
        self._ground_candidate: tuple[str, float] | None = None

    def suspend(self) -> None:
        """Discard incomplete evidence when the simulator stops yielding frames.

        Returns:
            None: Keeps the committed phase and separates future observations.
        """
        self._trend = None
        self._last_frame_at = None
        self._airborne_frames = 0
        self._ground_frames = 0
        self._ground_witness = False
        self._ground_candidate = None

    def update(
        self, sample: FlightSample, received_at: float, *, contact: bool = False,
    ) -> str:
        """Observe one newly received canonical simulator frame.

        Args:
            sample (FlightSample): Distinct simulator observation in SI units.
            received_at (float): Monotonic host timestamp captured by the recorder.
            contact (bool): Whether the shared overlay contact evidence confirmed
                a new initial contact on this frame. Defaults to false.
        Returns:
            str: Committed lowercase phase name used by all overlay surfaces.
        """
        previous = self._last_frame_at
        if not isfinite(received_at) or (previous is not None and received_at <= previous):
            return self.phase
        if sample.discontinuity_before or sample.on_ground is None:
            self.suspend()
            return self.phase
        if previous is not None and received_at - previous > PHASE_VERTICAL_MAX_GAP_SECONDS:
            self.suspend()
        self._last_frame_at = received_at
        if sample.on_ground:
            self._update_ground(sample.ground_speed_mps, received_at, contact)
        else:
            self._update_airborne(sample, received_at)
        return self.phase

    def _commit(self, phase: str) -> None:
        """Publish one phase atomically and release its provisional evidence.

        Args:
            phase (str): Validated operational display phase.
        Returns:
            None: The next projection carries the phase.
        """
        self.phase = phase
        self._trend = None
        self._ground_candidate = None

    def _update_ground(self, speed: float | None, now: float, contact: bool) -> None:
        """Apply ground observations and a separately confirmed landing event.

        Args:
            speed (float | None): Observed ground speed in metres per second.
            now (float): Monotonic host receive time.
            contact (bool): A new corroborated ground contact on this frame.
        Returns:
            None: Updates ground evidence and commits supported phases.
        """
        self._trend = None
        self._airborne_frames = 0
        self._ground_frames = min(self._ground_frames + 1, PHASE_AIRBORNE_CONFIRM_SAMPLES)
        self._ground_witness = self._ground_frames >= PHASE_AIRBORNE_CONFIRM_SAMPLES
        if contact:
            self._has_flown = True
            self._commit("landing")
            return
        if speed is None or not isfinite(speed) or speed < 0:
            self._ground_candidate = None
            return
        moving = speed >= REPORT_MOTION_SPEED_MPS
        if self._has_flown:
            if not moving or speed > ROLLOUT_TAXI_SPEED_LIMIT_MPS:
                self._ground_candidate = None
                return
            phase = "taxi"
        else:
            phase = "taxi" if moving else "preflight"
        candidate = self._ground_candidate
        if phase == self.phase:
            self._ground_candidate = None
        elif candidate is None or candidate[0] != phase:
            self._ground_candidate = phase, now
        elif now - candidate[1] >= REPORT_MOTION_CONFIRM_SECONDS:
            self._commit(phase)

    def _update_airborne(self, sample: FlightSample, now: float) -> None:
        """Corroborate liftoff before applying the vertical trend policy.

        Args:
            sample (FlightSample): Canonical sample carrying the airborne flag.
            now (float): Monotonic host receive time.
        Returns:
            None: Applies supported takeoff, airborne and go-around transitions.
        """
        self._ground_frames = 0
        self._ground_candidate = None
        agl = sample.agl_m
        if agl is None or not isfinite(agl) or agl <= AIRBORNE_AGL_MINIMUM_METRES:
            self._airborne_frames = 0
            self._trend = None
            return
        self._airborne_frames = min(self._airborne_frames + 1, PHASE_AIRBORNE_CONFIRM_SAMPLES)
        if self._airborne_frames < PHASE_AIRBORNE_CONFIRM_SAMPLES:
            return
        self._has_flown = True
        if self._ground_witness:
            self._ground_witness = False
            if self.phase in {"preflight", "taxi", "unknown"}:
                self._commit("takeoff")
                return

        altitude, speed = sample.altitude_m, sample.vertical_speed_mps
        if altitude is None or speed is None or not (isfinite(altitude) and isfinite(speed)):
            self._trend = None
            return
        phase = self._motion_phase(speed, agl)
        if phase is None or phase == self.phase:
            self._trend = None
            return
        self._confirm(phase, altitude, now)

    def _motion_phase(self, speed: float, agl: float) -> str | None:
        """Choose a candidate using motion and the current flight context.

        Args:
            speed (float): Observed vertical speed in metres per second.
            agl (float): Observed above-ground height in metres.
        Returns:
            str | None: Provisional target, or None in the hysteresis band.
        """
        candidate = self._trend.phase if self._trend is not None else None
        climb_threshold = PHASE_CLIMB_MINIMUM_MPS
        descent_threshold = PHASE_DESCENT_MAXIMUM_MPS
        if candidate == "climb":
            climb_threshold *= CONTINUATION_SPEED_FRACTION
        if candidate in {"approach", "descent"}:
            descent_threshold *= CONTINUATION_SPEED_FRACTION
        if speed >= climb_threshold:
            return "climb"
        if speed <= descent_threshold:
            return "approach" if agl <= PHASE_APPROACH_AGL_METRES else "descent"
        if abs(speed) <= PHASE_LEVEL_LIMIT_MPS:
            return "cruise"
        return None

    def _vertical_policy(self, phase: str) -> tuple[float, float]:
        """Set evidence requirements for a provisional airborne transition.

        Args:
            phase (str): Provisional target generated from valid observed motion.
        Returns:
            tuple[float, float]: Minimum seconds and signed altitude change,
                with zero change denoting bounded near-level capture.
        """
        if phase == "cruise":
            duration = INITIAL_LEVEL_SECONDS if self.phase == "unknown" else LEVEL_CAPTURE_SECONDS
            return duration, 0.0
        if self.phase == "cruise":
            direction = 1 if phase == "climb" else -1
            return CRUISE_DEPARTURE_SECONDS, direction * CRUISE_DEPARTURE_METRES
        if phase == "climb" and self.phase in {"approach", "landing"}:
            return PHASE_GOAROUND_SUSTAIN_SECONDS, PHASE_GOAROUND_GAIN_METRES
        if phase == "climb":
            return PHASE_VERTICAL_CONFIRM_SECONDS, VERTICAL_MIN_GAIN_METRES
        if phase == "approach":
            return APPROACH_CONFIRM_SECONDS, -VERTICAL_MIN_GAIN_METRES
        return PHASE_VERTICAL_CONFIRM_SECONDS, -VERTICAL_MIN_GAIN_METRES

    def _confirm(self, phase: str, altitude: float, now: float) -> None:
        """Commit only when a consecutive candidate meets time and movement gates.

        Args:
            phase (str): Provisional target inferred from the current frame.
            altitude (float): Current observed geometric altitude in metres.
            now (float): Monotonic host receipt time for this frame.
        Returns:
            None: May commit one phase, otherwise retains or resets the candidate.
        """
        trend = self._trend
        if trend is None or trend.phase != phase:
            self._trend = _Trend(phase, now, altitude, altitude, altitude)
            return
        trend.low = min(trend.low, altitude)
        trend.high = max(trend.high, altitude)
        duration, required_change = self._vertical_policy(phase)
        if phase == "cruise" and trend.high - trend.low > LEVEL_BAND_METRES:
            self._trend = _Trend(phase, now, altitude, altitude, altitude)
            return
        if now - trend.started < duration:
            return
        change = altitude - trend.altitude
        if (
            required_change == 0.0
            or (required_change > 0 and change >= required_change)
            or (required_change < 0 and change <= required_change)
        ):
            self._commit(phase)
