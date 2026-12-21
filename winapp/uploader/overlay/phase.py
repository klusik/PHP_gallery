# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/phase.py
# Module Type: Flight overlay presentation
# Purpose: Commit stable display phases from existing simulator observations.
# Responsibilities: Corroborate sustained motion and preserve continuity of
#   the displayed phase through transient or missing evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from collections import deque
from dataclasses import dataclass
from math import isfinite

from ..flight_data import (
    AIRBORNE_AGL_MINIMUM_METRES,
    BOUNCE_HEIGHT_LIMIT_METRES,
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
    TELEPORT_DISTANCE_LIMIT_NM,
    FlightSample,
)

from ..flight_simbrief import DispatchPlan
from .analysis import ContactTracker, Position, distance_nm, finite_value, sample_position


# Separate operational step changes from brief altitude corrections at cruise.
# Type: float. Units: seconds and metres. Scope: one in-flight candidate.
# Consumers: PhaseTracker._vertical_policy.
# Rationale: commissioning defaults retain cruise through small excursions
# while allowing step changes on GA and transport aircraft without an altitude floor.
CRUISE_DEPARTURE_SECONDS = 12.0
PLANNED_DESCENT_SECONDS = 10.0
CRUISE_DEPARTURE_METRES = 60.0
# Require a meaningful altitude trend in addition to the report's speed threshold.
# Type: float. Units: metres. Scope: ordinary climb or descent confirmation.
# Consumers: PhaseTracker._vertical_policy.
# Rationale: reject noise over the established five-second reporting interval.
VERTICAL_MIN_GAIN_METRES = 9.0
# Host seconds, geometric metres and m/s. A separate bounded level interval
# tolerates measurable capture corrections without committing cruise in transit.
LEVEL_CAPTURE_SECONDS = 25.0
FIRST_UNPLANNED_CAPTURE_SECONDS = 40.0
INITIAL_LEVEL_SECONDS = 10.0
PLANNED_CAPTURE_SECONDS = 15.0
LEVEL_BAND_METRES = 24.0
LEVEL_DRIFT_LIMIT_MPS = 0.35
# Host seconds and samples. Thin the six-second drift window to at most
# 10 Hz. Average its temporal endpoints to reduce single-frame spikes.
DRIFT_WINDOW_SECONDS = 6.0
DRIFT_MIN_SECONDS = 4.0
DRIFT_SLOT_SECONDS = 0.1
DRIFT_ENDPOINT_SAMPLES = 3
DRIFT_BUFFER_LIMIT = 64
# Longer terminal restrictions commonly belong to the same arrival.
ARRIVAL_LEVEL_SECONDS = 120.0
TERMINAL_LEVEL_SECONDS = 240.0
# Host seconds. Bridge a short neutral/contradictory interval within a candidate.
DIRECTION_GRACE_SECONDS = 2.0
APPROACH_CONFIRM_SECONDS = 4.0
# Climb-to-descent reversal needs more geometric change outside a GA pattern.
CAPTURE_REVERSAL_METRES = 30.0
LOCAL_APPROACH_AGL_METRES = 450.0
APPROACH_EXIT_AGL_METRES = 1200.0
# Use destination proximity only with observed descent and low arrival height.
TERMINAL_DISTANCE_NM = 25.0
TERMINAL_HEIGHT_METRES = 1800.0
DESCENT_PROFILE_METRES_PER_NM = 97.0  # Approximate three-degree path.
TOD_PROXIMITY_NM = 15.0
# Planned/selected comparisons use compatible altimeter references.
PLAN_CAPTURE_BAND_METRES = 152.4
PLAN_TERMINAL_BAND_METRES = 15.24
PLAN_ENROUTE_BAND_DISTANCE_NM = 80.0
ALTIMETER_AGREEMENT_METRES = 50.0
SELECTED_CAPTURE_BAND_METRES = 25.0
OBSERVED_REFERENCE_EXIT_METRES = 35.0
METRES_PER_FOOT = 0.3048
FEET_PER_FLIGHT_LEVEL = 100.0


def _plan_number(value: str) -> float | None:
    """Parse finite provider altitude text.

    Args:
        value (str): Bounded OFP scalar text.
    Returns:
        float | None: Finite signed value, or None for unknown text.
    """
    try:
        return finite_value(float(value))
    except (TypeError, ValueError):
        return None


def vertical_intent(sample: FlightSample, motion: str) -> str:
    """Normalize standard AP signals for the common phase engine.

    Args:
        sample (FlightSample): Canonical observation with independently optional AP modes.
        motion (str): Observed climbing, descending, level or unknown motion.
    Returns:
        str: Climb, descent, level, approach or unknown intent in lowercase.
    """
    if sample.autopilot_master is not True:
        return "unknown"
    modes = (sample.ap_altitude_hold, sample.ap_vertical_hold, sample.ap_flight_level_change)
    if modes.count(True) > 1:
        return "unknown"
    if sample.ap_glideslope_active is True and motion in {"descending", "level"}:
        return "approach"
    if sample.ap_altitude_hold is True:
        return "level" if motion in {"level", "unknown"} else "unknown"
    if sample.ap_vertical_hold is True:
        speed = finite_value(sample.ap_selected_vertical_speed_mps)
        if speed is None:
            return "unknown"
        if abs(speed) <= PHASE_LEVEL_LIMIT_MPS:
            return "level" if motion in {"level", "unknown"} else "unknown"
        if speed > 0 and motion == "climbing":
            return "climb"
        if speed < 0 and motion == "descending":
            return "descent"
    if sample.ap_flight_level_change is True:
        selected = finite_value(sample.ap_selected_altitude_m)
        indicated = finite_value(sample.indicated_altitude_m)
        if selected is not None and selected != 0 and indicated is not None:
            difference = selected - indicated
            if difference >= SELECTED_CAPTURE_BAND_METRES and motion == "climbing":
                return "climb"
            if difference <= -SELECTED_CAPTURE_BAND_METRES and motion == "descending":
                return "descent"
    return "unknown"


@dataclass
class _Trend:
    """Hold elapsed-time and geometric evidence for one provisional phase."""

    phase: str
    started: float
    altitude: float
    low: float
    high: float
    last_supported: float


class PhaseTracker:
    """Project committed phases independently of report classifications."""

    def __init__(self) -> None:
        """Create a tracker with no session or usable motion.

        Returns:
            None: Starts in unknown with empty provisional state.
        """
        self.phase = "unknown"
        self._trend: _Trend | None = None
        self._level: _Trend | None = None
        self._altitudes: deque[tuple[float, float | None, float]] = deque(maxlen=DRIFT_BUFFER_LIMIT)
        self._level_reference_m: float | None = None
        self.motion = "unknown"
        self.intent = "unknown"
        self.reason = "session_start"
        self.confidence = "unknown"
        self.candidate: str | None = None
        self.observed_cruise_altitude_m: float | None = None
        self.altitude_trend_mps: float | None = None
        self._dispatch: DispatchPlan | None = None
        self._planned_m: float | None = None
        self._transition_m: float | None = None
        self._planned_is_fl = False
        self._destination: Position | None = None
        self._destination_elevation_m: float | None = None
        self._tod: Position | None = None
        self._previous: FlightSample | None = None
        self._contacts = ContactTracker()
        self._last_frame_at: float | None = None
        self._airborne_frames = 0
        self._ground_frames = 0
        self._ground_witness = False
        self._ground_motion = False
        self._has_flown = False
        self._ground_candidate: tuple[str, float] | None = None

    def suspend(self) -> None:
        """Discard incomplete evidence when the simulator stops yielding frames.

        Returns:
            None: Keeps the committed phase and separates future observations.
        """
        self._trend = None
        self._level = None
        self._altitudes.clear()
        self._level_reference_m = None
        self.motion = self.intent = "unknown"
        self.candidate = None
        self.altitude_trend_mps = None
        self._previous = None
        self._contacts.suspend()
        self._last_frame_at = None
        self._airborne_frames = 0
        self._ground_frames = 0
        self._ground_witness = False
        self._ground_motion = False
        self._ground_candidate = None

    def update(
        self, sample: FlightSample, received_at: float, *, contact: bool | None = None,
        dispatch: DispatchPlan | None = None,
    ) -> str:
        """Observe one newly received canonical simulator frame.

        Args:
            sample (FlightSample): Distinct simulator observation in SI units.
            received_at (float): Monotonic host timestamp captured by the recorder.
            contact (bool | None): A corroborated contact signal, or None to
                derive it with the shared contact evidence implementation.
            dispatch (DispatchPlan | None): Optional session-bound SimBrief plan.
        Returns:
            str: Committed lowercase phase name used by all overlay surfaces.
        """
        previous = self._last_frame_at
        if not isfinite(received_at) or (previous is not None and received_at <= previous):
            return self.phase
        earlier = self._previous
        if sample.discontinuity_before or sample.on_ground is None:
            self.suspend()
            return self.phase
        if previous is not None and received_at - previous > PHASE_VERTICAL_MAX_GAP_SECONDS:
            self.suspend()
            earlier = None
        if self._interrupted(sample, earlier):
            self.suspend()
            self._previous = sample
            self._last_frame_at = received_at
            return self.phase
        self._previous = sample
        self._last_frame_at = received_at
        self._set_plan(dispatch)
        if contact is None:
            contact = self._contacts.observe(sample, received_at)
        if sample.on_ground:
            self._update_ground(sample.ground_speed_mps, received_at, contact)
        else:
            self._update_airborne(sample, received_at)
        return self.phase

    def _interrupted(self, sample: FlightSample, previous: FlightSample | None) -> bool:
        """Reject frozen clocks and physical relocations before collecting evidence.

        Args:
            sample (FlightSample): Current normalized observation.
            previous (FlightSample | None): Previous observation within the host gap limit.
        Returns:
            bool: Whether current evidence follows a pause, rate change or relocation.
        """
        rate = sample.simulator_rate
        if rate is not None and (not isfinite(rate) or rate <= 0):
            return True
        if previous is None:
            return False
        if rate is not None and previous.simulator_rate is not None and rate != previous.simulator_rate:
            return True
        before = finite_value(previous.simulator_elapsed_seconds)
        after = finite_value(sample.simulator_elapsed_seconds)
        if before is not None and after is not None and after <= before:
            return True
        origin = sample_position(previous)
        destination = sample_position(sample, previous)
        return origin is not None and destination is not None and (
            distance_nm(origin, destination) > TELEPORT_DISTANCE_LIMIT_NM
        )

    def _set_plan(self, dispatch: DispatchPlan | None) -> None:
        """Cache positive hints without resetting ongoing physical evidence.

        Args:
            dispatch (DispatchPlan | None): Exact optional plan for this acquisition session.
        Returns:
            None: Updates only the reference values used by later decisions.
        """
        if dispatch is self._dispatch:
            return
        self._dispatch = dispatch
        self._planned_m = self._transition_m = self._destination_elevation_m = None
        self._destination = self._tod = None
        self._planned_is_fl = False
        if dispatch is None:
            return
        altitude = dispatch.cruise_altitude_ft.strip().upper()
        self._planned_is_fl = altitude.startswith("FL")
        value = _plan_number(altitude.removeprefix("FL"))
        if value is not None and value > 0:
            self._planned_m = value * METRES_PER_FOOT
            if self._planned_is_fl:
                self._planned_m *= FEET_PER_FLIGHT_LEVEL
        transition = _plan_number(dispatch.transition_altitude_ft)
        if transition is not None and transition > 0:
            self._transition_m = transition * METRES_PER_FOOT
        if dispatch.origin.upper() == dispatch.destination.upper() or not dispatch.points:
            return
        airport = dispatch.points[-1]
        if airport.ident.upper() == dispatch.destination.upper():
            self._destination = airport.latitude, airport.longitude
            elevation = _plan_number(dispatch.destination_elevation_ft)
            if elevation is not None:
                self._destination_elevation_m = elevation * METRES_PER_FOOT
        tod = [point for point in dispatch.points if point.ident.upper() in {"TOD", "T O D"}]
        if len(tod) == 1:
            self._tod = tod[0].latitude, tod[0].longitude

    def _context(self, sample: FlightSample) -> tuple[bool, bool, bool]:
        """Read optional planned capture and terminal descent hints.

        Args:
            sample (FlightSample): Current altitude, altimeter references and position.
        Returns:
            tuple[bool, bool, bool]: Planned cruise band match, terminal descent
                support and proximity to a uniquely identified planned TOD.
        """
        position = sample_position(sample)
        distance = None
        terminal = False
        near_tod = False
        if position is not None and self._destination is not None:
            distance = distance_nm(position, self._destination)
            if self._tod is not None:
                near_tod = distance_nm(position, self._tod) <= TOD_PROXIMITY_NM
            if distance <= TERMINAL_DISTANCE_NM:
                geometric = finite_value(sample.altitude_m)
                elevation = self._destination_elevation_m
                if geometric is not None and elevation is not None:
                    height = geometric - elevation
                    terminal = 0 <= height <= min(
                        TERMINAL_HEIGHT_METRES, distance * DESCENT_PROFILE_METRES_PER_NM,
                    )
        planned = self._planned_m
        if planned is None:
            return False, terminal, near_tod
        pressure = finite_value(sample.pressure_altitude_m)
        indicated = finite_value(sample.indicated_altitude_m)
        if self._planned_is_fl or (self._transition_m is not None and planned > self._transition_m):
            reference = pressure
        elif self._transition_m is not None or (
            pressure is not None and indicated is not None
            and abs(pressure - indicated) <= ALTIMETER_AGREEMENT_METRES
        ):
            reference = indicated
        else:
            reference = None
        band = PLAN_CAPTURE_BAND_METRES
        if distance is not None:
            fraction = min(1.0, max(0.0, (distance - TERMINAL_DISTANCE_NM)
                / (PLAN_ENROUTE_BAND_DISTANCE_NM - TERMINAL_DISTANCE_NM)))
            band = PLAN_TERMINAL_BAND_METRES + fraction * (band - PLAN_TERMINAL_BAND_METRES)
        return reference is not None and abs(reference - planned) <= band, terminal, near_tod

    def _commit(self, phase: str, reason: str) -> None:
        """Publish one phase atomically and release its provisional evidence.

        Args:
            phase (str): Validated operational display phase.
            reason (str): Stable identifier for the supporting evidence.
        Returns:
            None: The next projection carries the phase.
        """
        self.phase = phase
        self.reason = reason
        self.confidence = "high" if reason in {"confirmed_contact", "ground_to_air"} else "moderate"
        self.candidate = None
        self._trend = None
        self._level = None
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
        self._level = None
        self._altitudes.clear()
        self._level_reference_m = None
        self.motion = self.intent = "unknown"
        self.candidate = None
        self.altitude_trend_mps = None
        self._airborne_frames = 0
        self._ground_frames = min(self._ground_frames + 1, PHASE_AIRBORNE_CONFIRM_SAMPLES)
        self._ground_witness = self._ground_frames >= PHASE_AIRBORNE_CONFIRM_SAMPLES
        if contact:
            self._has_flown = True
            self._commit("landing", "confirmed_contact")
            return
        if speed is None or not isfinite(speed) or speed < 0:
            self._ground_candidate = None
            return
        moving = speed >= REPORT_MOTION_SPEED_MPS
        self._ground_motion = self._ground_motion or moving
        if self._has_flown:
            if not moving or speed > ROLLOUT_TAXI_SPEED_LIMIT_MPS:
                self._ground_candidate = None
                return
            phase = "taxi"
        else:
            phase = "taxi" if moving or self.phase == "taxi" else "preflight"
        candidate = self._ground_candidate
        if phase == self.phase:
            self._ground_candidate = None
        elif candidate is None or candidate[0] != phase:
            self._ground_candidate = phase, now
        elif now - candidate[1] >= REPORT_MOTION_CONFIRM_SECONDS:
            reason = "taxi_in" if self._has_flown else "taxi_out" if phase == "taxi" else "stationary_ground"
            self._commit(phase, reason)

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
        agl = finite_value(sample.agl_m)
        if agl is not None and agl <= AIRBORNE_AGL_MINIMUM_METRES:
            self._airborne_frames = 0
            self._trend = self._level = None
            self._altitudes.clear()
            self.candidate = None
            self.motion = self.intent = "unknown"
            return
        if agl is None and self._airborne_frames < PHASE_AIRBORNE_CONFIRM_SAMPLES:
            return
        self._airborne_frames = min(self._airborne_frames + 1, PHASE_AIRBORNE_CONFIRM_SAMPLES)
        if self._airborne_frames < PHASE_AIRBORNE_CONFIRM_SAMPLES:
            return
        self._has_flown = True
        if self._ground_witness:
            self._ground_witness = False
            moved = self._ground_motion
            self._ground_motion = False
            if moved and agl is not None and self.phase in {"preflight", "taxi", "unknown"}:
                self._commit("takeoff", "ground_to_air")
                return

        altitude = finite_value(sample.altitude_m)
        speed = finite_value(sample.vertical_speed_mps)
        if altitude is None:
            self._trend = self._level = None
            self._altitudes.clear()
            self.altitude_trend_mps = None
            self.motion = self.intent = "unknown"
            self.candidate = None
            return
        if self.phase == "landing" and (agl is None or agl <= BOUNCE_HEIGHT_LIMIT_METRES):
            return
        planned, terminal, near_tod = self._context(sample)
        self._observe_level(sample, altitude, now)
        if self.altitude_trend_mps is not None and abs(self.altitude_trend_mps) <= LEVEL_DRIFT_LIMIT_MPS:
            self.motion = "level"
        elif speed is not None and speed >= PHASE_CLIMB_MINIMUM_MPS:
            self.motion = "climbing"
        elif speed is not None and speed <= PHASE_DESCENT_MAXIMUM_MPS:
            self.motion = "descending"
        else:
            self.motion = "unknown"
        self.intent = vertical_intent(sample, self.motion)

        # A directional candidate uses attitude-independent measured gain/loss.
        # Let the level interval survive short corrections in either direction.
        phase = None
        if speed is not None and speed >= PHASE_CLIMB_MINIMUM_MPS:
            phase = "climb"
        elif speed is not None and speed <= PHASE_DESCENT_MAXIMUM_MPS:
            approach = (
                self.phase == "approach" and (agl is None or agl <= APPROACH_EXIT_AGL_METRES)
            ) or (
                agl is not None and agl <= PHASE_APPROACH_AGL_METRES and (
                    agl <= LOCAL_APPROACH_AGL_METRES or terminal
                    or self.intent == "approach" or self.phase == "descent"
                )
            )
            phase = "approach" if approach else "descent"
        self._confirm_direction(phase, altitude, now, terminal, near_tod)
        if self.phase != "cruise":
            self._confirm_level(sample, now, planned, terminal)

    def _observe_level(self, sample: FlightSample, altitude: float, now: float) -> None:
        """Track altitude range and net drift independently of VS threshold crossings.

        Args:
            sample (FlightSample): Canonical input including optional simulator time.
            altitude (float): Finite geometric altitude in metres.
            now (float): Monotonic host receipt time in seconds.
        Returns:
            None: Updates the current bounded level interval and its net trend.
        """
        level = self._level
        if level is not None:
            level.low = min(level.low, altitude)
            level.high = max(level.high, altitude)
        if level is None or level.high - level.low > LEVEL_BAND_METRES:
            self._level = _Trend("cruise", now, altitude, altitude, altitude, now)
        values = self._altitudes
        if not values or now - values[-1][0] >= DRIFT_SLOT_SECONDS:
            values.append((now, finite_value(sample.simulator_elapsed_seconds), altitude))
        while values and now - values[0][0] > DRIFT_WINDOW_SECONDS:
            values.popleft()
        self.altitude_trend_mps = None
        if len(values) < 2 * DRIFT_ENDPOINT_SAMPLES or values[-1][0] - values[0][0] < DRIFT_MIN_SECONDS:
            return
        start = [values[index] for index in range(DRIFT_ENDPOINT_SAMPLES)]
        end = [values[-index - 1] for index in range(DRIFT_ENDPOINT_SAMPLES)]
        # Use simulator elapsed time for physical drift, with a host fallback
        # for legacy observations with no coherent simulator clock.
        basis = 1 if all(item[1] is not None for item in start + end) else 0
        span = sum(item[basis] for item in end) - sum(item[basis] for item in start)
        if span > 0:
            end_total = sum(item[2] for item in end)
            self._level_reference_m = end_total / DRIFT_ENDPOINT_SAMPLES
            self.altitude_trend_mps = (end_total - sum(item[2] for item in start)) / span

    def _confirm_level(
        self, sample: FlightSample, now: float, planned: bool, terminal: bool,
    ) -> None:
        """Commit a physically supported capture, with longer dwell during arrival.

        Args:
            sample (FlightSample): Canonical altimeter and selected altitude observations.
            now (float): Monotonic receipt time in seconds.
            planned (bool): Compatible indicated or pressure altitude inside the plan band.
            terminal (bool): Destination evidence supports the current descent context.
        Returns:
            None: May commit cruise and save the observed geometric reference.
        """
        level = self._level
        if level is None or self.motion != "level":
            return
        selected = finite_value(sample.ap_selected_altitude_m)
        indicated = finite_value(sample.indicated_altitude_m)
        selected_capture = (
            self.intent == "level" and selected is not None and selected != 0
            and indicated is not None and abs(selected - indicated) <= SELECTED_CAPTURE_BAND_METRES
        )
        reason = "level_capture"
        if self.phase in {"approach", "landing"} or (self.phase == "descent" and terminal):
            duration = TERMINAL_LEVEL_SECONDS
        elif self.phase == "descent":
            duration = ARRIVAL_LEVEL_SECONDS
        elif self.phase == "unknown":
            duration = INITIAL_LEVEL_SECONDS
        elif planned or (selected_capture and self.observed_cruise_altitude_m is not None):
            duration = PLANNED_CAPTURE_SECONDS
            reason = "planned_level_capture" if planned else "selected_level_capture"
        elif self.observed_cruise_altitude_m is None:
            duration = FIRST_UNPLANNED_CAPTURE_SECONDS
        else:
            duration = LEVEL_CAPTURE_SECONDS
        if self.candidate is None:
            self.candidate = "cruise"
        if now - level.started >= duration:
            self.observed_cruise_altitude_m = self._level_reference_m
            self._commit("cruise", reason)

    def _confirm_direction(
        self, phase: str | None, altitude: float, now: float, terminal: bool, near_tod: bool,
    ) -> None:
        """Confirm sustained signed geometric movement with phase-specific hysteresis.

        Args:
            phase (str | None): Provisional target from observed vertical rate.
            altitude (float): Current geometric altitude in metres.
            now (float): Monotonic receipt time in seconds.
            terminal (bool): Plan distance and descent geometry support arrival.
            near_tod (bool): Current position is near a unique planned descent fix.
        Returns:
            None: Updates the directional candidate or commits an operational phase.
        """
        trend = self._trend
        self.candidate = None
        if phase == self.phase:
            self._trend = None
            return
        if phase is None:
            if trend is not None and now - trend.last_supported > DIRECTION_GRACE_SECONDS:
                self._trend = None
            self.candidate = self._trend.phase if self._trend is not None else None
            return
        self.candidate = phase
        if trend is None or trend.phase != phase or now - trend.last_supported > PHASE_VERTICAL_MAX_GAP_SECONDS:
            self._trend = _Trend(phase, now, altitude, altitude, altitude, now)
            return
        trend.last_supported = now
        direction = 1 if phase == "climb" else -1
        reason = "sustained_" + phase
        duration = PHASE_VERTICAL_CONFIRM_SECONDS
        gain = VERTICAL_MIN_GAIN_METRES
        if self.phase == "cruise":
            duration, gain = CRUISE_DEPARTURE_SECONDS, CRUISE_DEPARTURE_METRES
            # A reference from before a discontinuity or an unrelated level
            # segment cannot block a new independently witnessed step.
            reference = self.observed_cruise_altitude_m
            if reference is not None and abs(trend.altitude - reference) <= OBSERVED_REFERENCE_EXIT_METRES:
                if direction * (altitude - reference) < OBSERVED_REFERENCE_EXIT_METRES:
                    return
            if phase == "descent" and near_tod and self.intent == "descent":
                duration = PLANNED_DESCENT_SECONDS
                reason = "planned_descent"
            else:
                reason = "cruise_step_" + phase
        elif phase == "climb" and self.phase in {"approach", "landing"}:
            duration, gain = PHASE_GOAROUND_SUSTAIN_SECONDS, PHASE_GOAROUND_GAIN_METRES
            reason = "go_around" if self.phase == "approach" else "climb_after_contact"
        elif phase == "approach":
            duration = APPROACH_CONFIRM_SECONDS
            if self.intent == "approach":
                reason = "glideslope_descent"
            elif terminal:
                reason = "terminal_descent"
        elif phase == "descent" and self.phase in {"climb", "takeoff"}:
            gain = CAPTURE_REVERSAL_METRES
        if now - trend.started >= duration and direction * (altitude - trend.altitude) >= gain:
            self._commit(phase, reason)
