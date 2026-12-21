# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/projection.py
# Module Type: Flight overlay state
# Purpose: Combine one canonical simulator session and optional cached dispatch.
# Responsibilities: Version the public data projection, separate observed from
#   planned data and prevent stale or unrelated state from contaminating layouts.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from math import cos, radians
from time import monotonic

from ..flight_comparison import _projection as project_leg
from ..flight_data import (
    METRES_PER_NAUTICAL_MILE,
    PHASE_VERTICAL_MAX_GAP_SECONDS,
    TELEPORT_DISTANCE_LIMIT_NM,
    FlightSample,
)
from ..flight_recorder import LIVE_TELEMETRY_MAX_AGE_SECONDS
from ..flight_simbrief import MAX_FIXES, DispatchPlan
from ..models import JsonValue
from .analysis import (
    ContactTracker,
    FlightAccumulator,
    Position,
    bearing_deg,
    distance_nm,
    finite_value,
    nonnegative_value,
    sample_position,
)
from .phase import PhaseTracker

STATE_VERSION = 1

# Prefer unavailable progress for an aircraft separated from its assigned OFP.
# Type: float. Units: nautical miles. Scope: one route match.
# Consumers: _PlannedRoute.match.
# Rationale: a narrow corridor gives conservative estimates when no clearance
# or holding information is available from the active simulator session.
ROUTE_CORRIDOR_NM = 3.0
# Reject a position close to materially different points on its own route.
# Type: float. Units: nautical miles. Scope: one route match ambiguity.
# Consumers: _PlannedRoute.match.
# Rationale: overlapping legs in loopbacks, holding and patterns cannot
# establish which part of the planned sequence has been reached.
ROUTE_AMBIGUITY_NEAR_NM = 0.6
ROUTE_AMBIGUITY_ALONG_NM = 12.0
# Require measured forward movement along the plan for a simple ETA.
# Type: float. Units: degrees, metres per second and seconds. Scope: one ETA.
# Consumers: _estimated_remaining and _PlannedRoute.
# Rationale: avoid estimating arrival from taxi, a hold opposite the planned
# heading or near-zero speed. The upper bound covers realistic flight segments.
MAX_ESTIMATE_COURSE_ERROR_DEG = 45.0
MIN_ESTIMATE_GROUNDSPEED_MPS = 12.0
MAX_ESTIMATE_SECONDS = 48.0 * 3600.0


@dataclass(frozen=True)
class _RouteMatch:
    """Estimated position along the OFP geometry in nautical miles."""

    along_nm: float
    separation_nm: float
    course_deg: float


class _PlannedRoute:
    """Retain bounded, provider-resolved route geometry from one cached plan."""

    def __init__(self, dispatch: DispatchPlan | None = None) -> None:
        """Read coordinates and the terminal witness from normalized dispatch.

        Args:
            dispatch (DispatchPlan | None): The current session's attached plan,
                or None for a flight without dispatch. No provider request is made.
        Returns:
            None: One bounded polyline and cumulative on-route length.
        """
        self.positions: list[Position] = []
        self.destination_available = False
        if dispatch is not None:
            # parse_dispatch admits at most MAX_FIXES fixes plus two airports.
            points = dispatch.points[:MAX_FIXES + 2]
            for point in points:
                if -90 <= point.latitude <= 90 and -180 <= point.longitude <= 180:
                    self.positions.append((point.latitude, point.longitude))
            if points and len(self.positions) == len(points) and dispatch.destination:
                self.destination_available = points[-1].ident.upper() == dispatch.destination.upper()
            # A named route with no resolved intervening fixes gives airport
            # positions only. They are insufficient to draw a planned leg.
            route_tokens = set(dispatch.route.upper().split())
            airport_or_direct = {dispatch.origin.upper(), dispatch.destination.upper(), "DCT"}
            if len(self.positions) == 2 and route_tokens.difference(airport_or_direct):
                self.positions.clear()
                self.destination_available = False
        self.planned = [list(position) for position in self.positions]
        self.legs = [
            distance_nm(left, right) for left, right in zip(self.positions, self.positions[1:])
        ]
        self.total_nm = sum(self.legs)

    def match(self, position: Position | None) -> _RouteMatch | None:
        """Locate an unambiguous point near the destination-bound OFP geometry.

        Args:
            position (Position | None): Current real geographic position in degrees.
        Returns:
            _RouteMatch | None: Nearest viable plan point, or None off route or
                where route order cannot be inferred. No flown credit is implied.
        """
        if position is None or not self.destination_available or self.total_nm <= 0.0:
            return None
        candidates = []
        prefix_nm = 0.0
        for index, length_nm in enumerate(self.legs):
            if length_nm > 0.0:
                start, end = self.positions[index:index + 2]
                fraction, gap_nm = project_leg(position, start, end)
                if gap_nm <= ROUTE_CORRIDOR_NM:
                    candidates.append(_RouteMatch(
                        prefix_nm + fraction * length_nm,
                        gap_nm,
                        bearing_deg(start, end),
                    ))
            prefix_nm += length_nm
        if not candidates:
            return None
        nearest = min(candidates, key=lambda route: route.separation_nm)
        if any(
            candidate.separation_nm - nearest.separation_nm <= ROUTE_AMBIGUITY_NEAR_NM
            and abs(candidate.along_nm - nearest.along_nm) > ROUTE_AMBIGUITY_ALONG_NM
            for candidate in candidates
        ):
            return None
        return nearest


def _estimated_remaining(
    distance_remaining_nm: float | None, match: _RouteMatch | None,
    track_deg: float | None, sample: FlightSample | None,
) -> tuple[float | None, str | None]:
    """Estimate time along the route using observed forward groundspeed.

    Args:
        distance_remaining_nm (float | None): Remaining geometric OFP distance.
        match (_RouteMatch | None): Unambiguous current planned route position.
        track_deg (float | None): Observed true movement course in degrees.
        sample (FlightSample | None): Current frame with optional simulator UTC.
    Returns:
        tuple[float | None, str | None]: Estimated seconds and ISO simulator UTC
            arrival. Values lacking independent evidence remain unavailable.
    """
    if (
        distance_remaining_nm is None or match is None or track_deg is None
        or sample is None or sample.on_ground is not False
    ):
        return None, None
    speed = nonnegative_value(sample.ground_speed_mps)
    if speed is None or speed < MIN_ESTIMATE_GROUNDSPEED_MPS:
        return None, None
    course_error = abs((track_deg - match.course_deg + 180.0) % 360.0 - 180.0)
    if course_error > MAX_ESTIMATE_COURSE_ERROR_DEG:
        return None, None
    along_speed = speed * cos(radians(course_error))
    seconds = distance_remaining_nm * METRES_PER_NAUTICAL_MILE / along_speed
    if seconds > MAX_ESTIMATE_SECONDS:
        return None, None
    if not sample.simulator_utc:
        return seconds, None
    try:
        current = datetime.fromisoformat(sample.simulator_utc.replace("Z", "+00:00"))
        if current.tzinfo is None:
            return seconds, None
        arrival = current.astimezone(timezone.utc) + timedelta(seconds=seconds)
    except (ValueError, OverflowError):
        return seconds, None
    return seconds, arrival.isoformat(timespec="seconds")


def _telemetry(
    sample: FlightSample | None, position: Position | None, track_deg: float | None,
) -> dict[str, JsonValue]:
    """Admit only versioned public measurements from a fresh simulator frame.

    Args:
        sample (FlightSample | None): Current frame, or None without fresh observation.
        position (Position | None): Valid, cadence-limited current position.
        track_deg (float | None): Movement-based true course when established.
    Returns:
        dict[str, JsonValue]: Explicit geometric altitude, speeds, true headings,
            wind and coordinates. Unavailable measurements are represented by null.
    """
    return {
        "altitude_m": finite_value(sample.altitude_m) if sample else None,
        "agl_m": finite_value(sample.agl_m) if sample else None,
        "indicated_airspeed_mps": nonnegative_value(sample.indicated_airspeed_mps) if sample else None,
        "ground_speed_mps": nonnegative_value(sample.ground_speed_mps) if sample else None,
        "mach": nonnegative_value(getattr(sample, "mach", None)) if sample else None,
        "vertical_speed_mps": finite_value(sample.vertical_speed_mps) if sample else None,
        "heading_deg": finite_value(sample.heading_deg) if sample else None,
        "track_deg": track_deg,
        "latitude_deg": position[0] if position is not None else None,
        "longitude_deg": position[1] if position is not None else None,
        "wind_velocity_mps": nonnegative_value(sample.wind_velocity_mps) if sample else None,
        "wind_direction_deg": finite_value(sample.wind_direction_deg) if sample else None,
        "ambient_temperature_c": finite_value(getattr(sample, "ambient_temperature_c", None)) if sample else None,
    }


class OverlayProjection:
    """Keep one read-only projection of the current canonical capture session."""

    def __init__(self) -> None:
        """Set up an unavailable snapshot and empty observation owners.

        Returns:
            None: No connection, file or recording work is started.
        """
        self.reset()

    def reset(self) -> None:
        """Withdraw active and cached observations at a session/opt-in boundary.

        Returns:
            None: Subsequent reads begin with wholly unavailable flight data.
        """
        self.session_id: str | None = None
        self._phase = PhaseTracker()
        self._flight = FlightAccumulator()
        self._contacts = ContactTracker()
        self._received_at: float | None = None
        self._source_sample: FlightSample | None = None
        self._frame: FlightSample | None = None
        self._has_observed = False
        self._dispatch: DispatchPlan | None = None
        self._route = _PlannedRoute()
        self._match: _RouteMatch | None = None
        self._matched_at: float | None = None

    def update(
        self, session_id: str | None, sample: FlightSample | None,
        received_at: float | None, aircraft: str | None,
        dispatch: DispatchPlan | None, now: float | None = None, *, phase: str | None = None,
    ) -> dict[str, JsonValue]:
        """Advance the shared presentation using one canonical recorder observation.

        Args:
            session_id (str | None): Current recorder session identity, or None.
            sample (FlightSample | None): Latest immutable frame, or None on pause,
                disconnect or before the recorder has received valid telemetry.
            received_at (float | None): Host monotonic receive time of that frame.
            aircraft (str | None): Safe simulator aircraft title, when available.
            dispatch (DispatchPlan | None): Cached plan for this exact session.
            now (float | None): Current host monotonic evaluation time. Defaults
                to time.monotonic().
            phase (str | None): Committed phase from the acquisition owner, or None
                for standalone replay and injected observation sources.
        Returns:
            dict[str, JsonValue]: Version, session and freshness metadata, committed
                phase, measurements, optional plan, route, contact and summary.
        """
        if now is None:
            now = monotonic()
        if session_id != self.session_id:
            self.reset()
            self.session_id = session_id
        if session_id is None:
            sample = None
            aircraft = None
            dispatch = None
        if dispatch is not self._dispatch:
            self._dispatch = dispatch
            self._route = _PlannedRoute(dispatch)
            self._matched_at = None
        self._admit(sample, received_at, now, derive_phase=phase is None)
        live = self._frame is not None
        position = self._flight.position if live else None
        track = self._flight.track_deg if live else None
        if self._flight.map_received_at != self._matched_at:
            self._match = self._route.match(position)
            self._matched_at = self._flight.map_received_at
        match = self._match if live and position is not None else None
        return {
            "version": STATE_VERSION,
            "session_id": self.session_id,
            "phase": phase if phase is not None else self._phase.phase,
            "freshness": "live" if live else "stale" if self._has_observed else "unavailable",
            "synthetic": False,
            "telemetry": _telemetry(self._frame, position, track),
            "flight": self._flight_view(aircraft, match),
            "route": self._route_view(),
            "landing": self._contacts.reading(now),
            # Automatic real-flight publication requires a verified parking
            # lifecycle signal. Terminal recording and brakes alone do not prove it.
            "statistics": None,
        }

    def summary(self, now: float | None = None) -> dict[str, JsonValue] | None:
        """Read measured totals and the last confirmed contact for the session.

        Args:
            now (float | None): Optional evaluation time for the contact age.
        Returns:
            dict[str, JsonValue] | None: Measured flight totals and landing evidence,
                or None before any airborne duration was measured in this session.
        """
        summary = self._flight.summary()
        if summary is not None:
            summary["landing"] = self._contacts.reading(
                monotonic() if now is None else now, include_previous=True,
            )
            summary["route"] = self._route_view()
            summary["origin"] = self._dispatch.origin if self._dispatch else None
            summary["destination"] = self._dispatch.destination if self._dispatch else None
        return summary

    def _route_view(self) -> dict[str, JsonValue]:
        """Read the shared planned and measured geographic paths.

        Returns:
            dict[str, JsonValue]: Planned route and bounded flown geometry,
                both in geodetic degrees with explicit measured track breaks.
        """
        return {
            "planned": self._route.planned,
            "flown": self._flight.flown,
            "flown_segments": self._flight.flown_segments,
        }

    def _admit(
        self, sample: FlightSample | None, received_at: float | None, now: float,
        *, derive_phase: bool,
    ) -> None:
        """Advance state only with fresh, distinct and connected recorder frames.

        Args:
            sample (FlightSample | None): Read-only canonical simulator observation.
            received_at (float | None): Host receive time used to deduplicate samples.
            now (float): Host monotonically advancing evaluation time.
            derive_phase (bool): Advance the common engine for a standalone source.
        Returns:
            None: The next snapshot reflects the latest valid or unavailable state.
        """
        timestamp = finite_value(received_at)
        if (
            sample is None or timestamp is None
            or not 0 <= now - timestamp <= LIVE_TELEMETRY_MAX_AGE_SECONDS
        ):
            self._suspend()
            return
        previous_at = self._received_at
        if previous_at is not None and timestamp == previous_at:
            return
        if previous_at is not None and timestamp < previous_at:
            self._suspend()
            return
        previous_sample = self._source_sample
        self._received_at = timestamp
        self._source_sample = sample
        if sample.discontinuity_before or self._clock_interruption(sample, previous_sample):
            self._suspend()
            return
        if previous_at is not None and timestamp - previous_at > PHASE_VERTICAL_MAX_GAP_SECONDS:
            self._suspend()
        if previous_sample is not None:
            start = sample_position(previous_sample)
            end = sample_position(sample, previous_sample)
            if start is not None and end is not None and distance_nm(start, end) > TELEPORT_DISTANCE_LIMIT_NM:
                self._suspend()
                return
        self._frame = sample
        self._has_observed = True
        contact = self._contacts.observe(sample, timestamp)
        if derive_phase:
            self._phase.update(sample, timestamp, contact=contact, dispatch=self._dispatch)
        self._flight.observe(sample, timestamp)

    def _clock_interruption(
        self, sample: FlightSample, previous: FlightSample | None,
    ) -> bool:
        """Recognize stalled or reset simulation clocks independently of host time.

        Args:
            sample (FlightSample): New canonical observation with optional sim time.
            previous (FlightSample | None): Previously received canonical observation.
        Returns:
            bool: True when the phase timer must disregard this observation.
        """
        if finite_value(sample.session_elapsed_seconds) is None:
            return True
        if sample.simulator_rate is not None and (
            finite_value(sample.simulator_rate) is None or sample.simulator_rate <= 0.0
        ):
            return True
        if previous is None:
            return False
        if sample.session_elapsed_seconds <= previous.session_elapsed_seconds:
            return True
        earlier, later = (
            finite_value(previous.simulator_elapsed_seconds),
            finite_value(sample.simulator_elapsed_seconds),
        )
        return earlier is not None and later is not None and later <= earlier

    def _suspend(self) -> None:
        """Stop all provisional time accumulation without changing the last phase.

        Returns:
            None: Clears current telemetry and prevents bridging invalid intervals.
        """
        self._frame = None
        self._phase.suspend()
        self._contacts.suspend()
        self._flight.suspend()
        self._match = None
        self._matched_at = None

    def _flight_view(
        self, aircraft: str | None, match: _RouteMatch | None,
    ) -> dict[str, JsonValue]:
        """Combine optional dispatch metadata with conservative route estimates.

        Args:
            aircraft (str | None): Observed aircraft, with an explicit plan fallback.
            match (_RouteMatch | None): Unambiguous near-route geographic match.
        Returns:
            dict[str, JsonValue]: Text identity, duration and explicitly estimated
                route and arrival values. Missing plan/time inputs remain null.
        """
        dispatch = self._dispatch
        sample = self._frame
        progress = None
        remaining = None
        if match is not None:
            total = self._route.total_nm
            progress = min(1.0, match.along_nm / total)
            remaining = max(0.0, total - match.along_nm)
        seconds, eta = _estimated_remaining(remaining, match, self._flight.track_deg, sample)
        return {
            "aircraft": aircraft or (dispatch.aircraft or None if dispatch else None),
            "aircraft_basis": "observed" if aircraft else "planned" if dispatch and dispatch.aircraft else None,
            "flight_number": (dispatch.flight_number or None) if dispatch else None,
            "callsign": (dispatch.callsign or None) if dispatch else None,
            "origin": (dispatch.origin or None) if dispatch else None,
            "origin_name": (dispatch.origin_name or None) if dispatch else None,
            "destination": (dispatch.destination or None) if dispatch else None,
            "destination_name": (dispatch.destination_name or None) if dispatch else None,
            "airline": None,
            "elapsed_seconds": nonnegative_value(sample.session_elapsed_seconds) if sample else None,
            "elapsed_basis": "recording_session" if sample else None,
            "remaining_distance_nm": remaining,
            "remaining_seconds": seconds,
            "eta_utc": eta,
            "scheduled_arrival_utc": (dispatch.scheduled_arrival_utc or None) if dispatch else None,
            "progress": progress,
            "progress_basis": "planned_route" if match is not None else None,
            "estimate_basis": "current_groundspeed" if seconds is not None else None,
        }
