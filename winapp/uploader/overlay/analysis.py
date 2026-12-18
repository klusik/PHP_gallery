# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/analysis.py
# Module Type: Flight overlay measurements
# Purpose: Retain small, read-only flight and touchdown observations.
# Responsibilities: Preserve trajectory gaps, accumulate measured session
#   statistics and admit initial ground contact independently of layout timing.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from collections import deque
from dataclasses import dataclass
from math import atan2, cos, degrees, isfinite, radians, sin

from ..flight_comparison import _distance as distance_nm
from ..flight_data import (
    AIRBORNE_AGL_MINIMUM_METRES,
    AIRBORNE_CONFIRM_SAMPLES,
    AIRBORNE_GROUND_SPEED_MINIMUM_MPS,
    BOUNCE_GAP_LIMIT_SECONDS,
    BOUNCE_HEIGHT_LIMIT_METRES,
    GROUND_CONFIRM_SAMPLES,
    METRES_PER_NAUTICAL_MILE,
    PHASE_VERTICAL_MAX_GAP_SECONDS,
    REPORT_MOTION_SPEED_MPS,
    TELEPORT_DISTANCE_LIMIT_NM,
    ZERO_POSITION_SPEED_MARGIN_MPS,
    FlightSample,
    _descent_rate_fpm,
    _zero_position_unavailable,
)
from ..models import JsonValue

Position = tuple[float, float]

# Share a capped route across all clients and sample map movement separately.
# Type: int and float. Units: points and seconds. Scope: one overlay session.
# Consumers: FlightAccumulator.observe.
# Rationale: display an overview of multi-hour flights at a one-second cadence,
# thinning retained history as needed to keep browser and server work bounded.
PLOT_POINT_LIMIT = 600
MAP_INTERVAL_SECONDS = 1.0
# Reject tiny GPS changes when deriving actual course from two positions.
# Type: float. Units: nautical miles. Scope: one estimated track heading.
# Consumers: FlightAccumulator._update_gps.
# Rationale: approximately 18 m provides a useful baseline above parked jitter.
MIN_MOVEMENT_NM = 0.01
# Keep full-rate evidence only around an anticipated contact.
# Type: int and float. Units: frames and seconds. Scope: one landing trace.
# Consumers: ContactTracker.
# Rationale: six seconds at the recorder's 20 Hz detail cadence plus headroom.
LANDING_TRACE_LIMIT = 144
LANDING_TRACE_SECONDS = 6.0


def finite_value(value: float | None) -> float | None:
    """Return a finite canonical numeric value if it is available.

    Args:
        value (float | None): Optional simulator measurement.
    Returns:
        float | None: Finite measurement or None for unknown/invalid data.
    """
    if isinstance(value, bool) or value is None or not isfinite(value):
        return None
    return value


def nonnegative_value(value: float | None) -> float | None:
    """Preserve valid magnitudes and retain missing measurements explicitly.

    Args:
        value (float | None): Optional nonnegative simulator measurement.
    Returns:
        float | None: Supported magnitude or None for unknown/invalid data.
    """
    result = finite_value(value)
    return result if result is not None and result >= 0 else None


def bearing_deg(start: Position, end: Position) -> float:
    """Compute initial true course from two observed geographic positions.

    Args:
        start (Position): Earlier position as latitude and longitude degrees.
        end (Position): Later position as latitude and longitude degrees.
    Returns:
        float: True bearing degrees in the half-open interval [0, 360).
    """
    first_latitude, last_latitude = radians(start[0]), radians(end[0])
    longitude_delta = radians(end[1] - start[1])
    east = sin(longitude_delta) * cos(last_latitude)
    north = (
        cos(first_latitude) * sin(last_latitude)
        - sin(first_latitude) * cos(last_latitude) * cos(longitude_delta)
    )
    return degrees(atan2(east, north)) % 360.0


def sample_position(
    sample: FlightSample, previous: FlightSample | None = None,
) -> Position | None:
    """Read an available geographic position without treating SDK zero as truth.

    Args:
        sample (FlightSample): Latest normalized simulator sample.
        previous (FlightSample | None): Previous continuous sample, if any.
    Returns:
        Position | None: Finite latitude/longitude degrees or unavailable.
    """
    latitude, longitude = sample.latitude_deg, sample.longitude_deg
    if latitude is None or longitude is None:
        return None
    if not -90 <= latitude <= 90 or not -180 <= longitude <= 180:
        return None
    if latitude == 0.0 and longitude == 0.0 and previous is not None:
        previous = previous if sample_position(previous) is not None else None
    if _zero_position_unavailable(sample, previous):
        return None
    return latitude, longitude


@dataclass(frozen=True)
class _PlotPoint:
    """Retain a reduced altitude observation and optional continuous route point."""

    elapsed: float
    segment: int
    position: Position | None
    altitude_m: float | None


class FlightAccumulator:
    """Read existing observations without persisting or modifying the recorder."""

    def __init__(self) -> None:
        """Initialize an empty route and empty measured statistics.

        Returns:
            None: One isolated session accumulator.
        """
        self.position: Position | None = None
        self.track_deg: float | None = None
        self.flown: list[list[float]] = []
        self.flown_segments: list[list[list[float]]] = []
        self._altitude_profile: list[list[float]] = []
        self._altitude_segments: list[list[list[float]]] = []
        self.map_received_at: float | None = None
        self.distance_nm: float | None = None
        self.airborne_seconds: float | None = None
        self.elapsed_seconds: float | None = None
        self.maximum_altitude_m: float | None = None
        self._previous: FlightSample | None = None
        self._anchor: tuple[Position, float, float] | None = None
        self._segment = 0
        self._plot_interval = MAP_INTERVAL_SECONDS
        self._plot: list[_PlotPoint] = []
        self._last_point: _PlotPoint | None = None

    def suspend(self) -> None:
        """Separate future observations from the last continuous route leg.

        Returns:
            None: Retains measured totals and prior geometry with a closed segment.
        """
        if self._previous is not None or self._anchor is not None:
            self._segment += 1
        self._previous = None
        self._anchor = None
        self.position = None
        self.track_deg = None
        self.map_received_at = None

    def observe(self, sample: FlightSample, received_at: float) -> None:
        """Measure valid observed time, altitude and bounded route positions.

        Args:
            sample (FlightSample): Newly admitted, continuous simulator sample.
            received_at (float): Host monotonic receive time of the sample.
        Returns:
            None: Updates the isolated session projection and cached route arrays.
        """
        altitude = finite_value(sample.altitude_m)
        if altitude is not None:
            if self.maximum_altitude_m is None or altitude > self.maximum_altitude_m:
                self.maximum_altitude_m = altitude
        if self._previous is not None:
            previous = self._previous
            start_time, end_time = (
                previous.simulator_elapsed_seconds, sample.simulator_elapsed_seconds,
            )
            if (
                previous.on_ground is False and sample.on_ground is False
                and start_time is not None and end_time is not None
                and 0 < end_time - start_time <= PHASE_VERTICAL_MAX_GAP_SECONDS
            ):
                self.airborne_seconds = (self.airborne_seconds or 0.0) + (end_time - start_time)
        position = sample_position(sample, self._previous)
        self._previous = sample
        self.elapsed_seconds = nonnegative_value(sample.session_elapsed_seconds)
        if position is None and (self.position is not None or self._anchor is not None):
            self._segment += 1
            self.position = None
            self.track_deg = None
            self._anchor = None
        previous_map = self.map_received_at
        if previous_map is not None and received_at - previous_map < MAP_INTERVAL_SECONDS:
            return

        self.map_received_at = received_at
        speed = nonnegative_value(sample.ground_speed_mps)
        self._update_gps(position, received_at, speed, sample.simulator_rate)
        if self.elapsed_seconds is None:
            return
        point = _PlotPoint(self.elapsed_seconds, self._segment, position, altitude)
        self._last_point = point
        if (
            not self._plot or point.segment != self._plot[-1].segment
            or point.elapsed - self._plot[-1].elapsed >= self._plot_interval
        ):
            self._retain(point)
        self._render_plot()

    def _update_gps(
        self, position: Position | None, now: float, speed: float | None,
        simulator_rate: float | None,
    ) -> None:
        """Accumulate plausible displacement and infer movement-based track.

        Args:
            position (Position | None): Current valid latitude/longitude degrees.
            now (float): Monotonic host receipt time in seconds.
            speed (float | None): Current observed ground speed in metres per second.
            simulator_rate (float | None): Optional observed simulator rate ratio.
        Returns:
            None: Updates the map marker, measured distance and inferred heading.
        """
        self.position = position
        if position is None:
            self._anchor = None
            self.track_deg = None
            return
        speed = speed or 0.0
        anchor = self._anchor
        if anchor is None:
            self._anchor = position, now, speed
            return
        origin, origin_time, origin_speed = anchor
        distance = distance_nm(origin, position)
        if distance < MIN_MOVEMENT_NM:
            if speed < REPORT_MOTION_SPEED_MPS or now - origin_time > PHASE_VERTICAL_MAX_GAP_SECONDS:
                self.track_deg = None
            return
        rate = nonnegative_value(simulator_rate) or 1.0
        elapsed = now - origin_time
        plausible_metres = (
            (max(origin_speed, speed) + ZERO_POSITION_SPEED_MARGIN_MPS)
            * max(1.0, rate) * elapsed
        )
        self._anchor = position, now, speed
        if distance > TELEPORT_DISTANCE_LIMIT_NM or distance * METRES_PER_NAUTICAL_MILE > plausible_metres:
            self._segment += 1
            self.track_deg = None
            return
        self.distance_nm = (self.distance_nm or 0.0) + distance
        self.track_deg = bearing_deg(origin, position)

    def _retain(self, point: _PlotPoint) -> None:
        """Retain a full-session plot with progressively lower long-haul density.

        Args:
            point (_PlotPoint): One measured position and altitude observation.
        Returns:
            None: Keeps a bounded representative historical point set.
        """
        self._plot.append(point)
        if len(self._plot) >= PLOT_POINT_LIMIT:
            self._plot = self._plot[::2]
            self._plot_interval *= 2

    def _render_plot(self) -> None:
        """Build detached track and altitude geometry at the map cadence.

        Returns:
            None: Publishes the latest bounded route and altitude vectors.
        """
        route_segments: list[list[list[float]]] = []
        altitude_segments: list[list[list[float]]] = []
        last_route_segment: int | None = None
        last_altitude_segment: int | None = None
        points = self._plot
        if self._last_point is not None and self._last_point != points[-1]:
            points = [*points, self._last_point]
        for point in points:
            if point.position is not None:
                if point.segment != last_route_segment:
                    route_segments.append([])
                    last_route_segment = point.segment
                coordinate = list(point.position)
                if not route_segments[-1] or route_segments[-1][-1] != coordinate:
                    route_segments[-1].append(coordinate)
            else:
                last_route_segment = None
            if point.altitude_m is not None:
                if point.segment != last_altitude_segment:
                    altitude_segments.append([])
                    last_altitude_segment = point.segment
                altitude_segments[-1].append([point.elapsed, point.altitude_m])
            else:
                last_altitude_segment = None
        self.flown_segments = route_segments
        self.flown = [point for segment in route_segments for point in segment]
        self._altitude_segments = altitude_segments
        self._altitude_profile = [point for segment in altitude_segments for point in segment]

    def summary(self) -> dict[str, JsonValue] | None:
        """Read measured totals without asserting that the aircraft is parked.

        Returns:
            dict[str, JsonValue] | None: Actual route, time and altitude metrics,
                or None before any airborne duration was measured. Unknown block
                time remains explicit.
        """
        if self.airborne_seconds is None:
            return None
        return {
            "distance_nm": self.distance_nm,
            "airborne_seconds": self.airborne_seconds,
            "elapsed_seconds": self.elapsed_seconds,
            "block_seconds": None,
            "maximum_altitude_m": self.maximum_altitude_m,
            "altitude_profile": self._altitude_profile,
            "altitude_segments": self._altitude_segments,
        }


@dataclass(frozen=True)
class _Contact:
    """One supported initial contact retaining the original receipt time."""

    index: int
    received_at: float
    sample: FlightSample
    trace: list[list[float]]
    approach_descent_fpm: float | None


class ContactTracker:
    """Derive supported contact evidence without storing a duplicate flight."""

    def __init__(self) -> None:
        """Initialize one short approach context and no admitted contacts.

        Returns:
            None: A fresh contact tracker.
        """
        self._context: deque[FlightSample] = deque(maxlen=LANDING_TRACE_LIMIT)
        self._airborne_frames = 0
        self._airborne_since: float | None = None
        self._armed = False
        self._pending: _Contact | None = None
        self._ground_frames = 0
        self._latest: _Contact | None = None
        self._latest_is_live = False
        self._last_contact_number = 0

    def suspend(self) -> None:
        """Drop incomplete contact evidence on pause, slew or missing frames.

        Returns:
            None: Prior confirmed readings keep their original expiration time.
        """
        self._context.clear()
        self._airborne_frames = 0
        self._airborne_since = None
        self._armed = False
        self._pending = None
        self._ground_frames = 0

    def observe(self, sample: FlightSample, received_at: float) -> bool:
        """Confirm initial near-ground contact after independent airborne evidence.

        Args:
            sample (FlightSample): Newly admitted canonical frame with on-ground flag.
            received_at (float): Host monotonic receiver timestamp.
        Returns:
            bool: True exactly once for each confirmed new contact.
        """
        if sample.on_ground is False:
            self._push_airborne(sample, received_at)
            return False
        if sample.on_ground is not True:
            self.suspend()
            return False
        self._airborne_frames = 0
        self._airborne_since = None
        agl = finite_value(sample.agl_m)
        if not self._armed or (agl is not None and agl > BOUNCE_HEIGHT_LIMIT_METRES):
            self._pending = None
            self._ground_frames = 0
            self._context.clear()
            return False
        if self._pending is None:
            self._pending = self._capture(sample, received_at)
        self._ground_frames += 1
        if self._ground_frames < GROUND_CONFIRM_SAMPLES:
            return False
        # The report's independent ground frames confirm contact. A bounce
        # remains the same event until the aircraft establishes clear flight again.
        self._latest = self._pending
        self._latest_is_live = True
        self._last_contact_number = self._latest.index
        self.suspend()
        return True

    def _push_airborne(self, sample: FlightSample, now: float) -> None:
        """Rearm only after sustained, physically corroborated flight.

        Args:
            sample (FlightSample): Newly observed off-ground frame.
            now (float): Monotonic host receive time in seconds.
        Returns:
            None: Updates short approach evidence without extending old contacts.
        """
        self._pending = None
        self._ground_frames = 0
        if self._airborne_since is None:
            self._airborne_since = now
        agl = finite_value(sample.agl_m)
        speed = nonnegative_value(sample.ground_speed_mps)
        clearly_airborne = agl is not None and (
            agl > BOUNCE_HEIGHT_LIMIT_METRES
            or (agl > AIRBORNE_AGL_MINIMUM_METRES and speed is not None
                and speed >= AIRBORNE_GROUND_SPEED_MINIMUM_MPS)
        )
        if clearly_airborne:
            self._airborne_frames = min(self._airborne_frames + 1, AIRBORNE_CONFIRM_SAMPLES)
        elif not self._armed:
            self._airborne_frames = 0
        outside_bounce = (
            self._latest is None or (agl is not None and agl > BOUNCE_HEIGHT_LIMIT_METRES)
            or now - self._airborne_since >= BOUNCE_GAP_LIMIT_SECONDS
        )
        if outside_bounce and self._airborne_frames >= AIRBORNE_CONFIRM_SAMPLES:
            self._armed = True
            # The next attempt needs its own contact. Keep the prior result
            # for a requested session summary while the phase settles.
            self._latest_is_live = False
        self._context.append(sample)

    def _capture(self, sample: FlightSample, received_at: float) -> _Contact:
        """Snapshot first ground contact and the preceding measured vertical trace.

        Args:
            sample (FlightSample): First ground-indicating frame.
            received_at (float): Monotonic host receipt time.
        Returns:
            _Contact: Pending contact evidence, confirmed only by another frame.
        """
        context = list(self._context)
        trace = []
        for observed in context:
            offset = observed.session_elapsed_seconds - sample.session_elapsed_seconds
            speed = finite_value(observed.vertical_speed_mps)
            if speed is not None and -LANDING_TRACE_SECONDS <= offset < 0:
                trace.append([offset, speed])
        return _Contact(
            self._last_contact_number + 1,
            received_at,
            sample,
            trace,
            finite_value(_descent_rate_fpm(context, sample.simulator_elapsed_seconds)),
        )

    def reading(
        self, now: float, *, include_previous: bool = False,
    ) -> dict[str, JsonValue] | None:
        """Expose the current contact or the last confirmed contact for a summary.

        Args:
            now (float): Current host monotonic evaluation time.
            include_previous (bool): Include the last contact after a new
                airborne leg has begun. Defaults to false for live output.
        Returns:
            dict[str, JsonValue] | None: Identified contact readings and their
                original age and trace, or None without eligible evidence.
        """
        evidence = self._latest
        if evidence is None or not (self._latest_is_live or include_previous):
            return None
        sample = evidence.sample
        return {
            "id": str(evidence.index),
            "age_seconds": round(max(0.0, now - evidence.received_at), 2),
            "indicated_airspeed_mps": nonnegative_value(sample.indicated_airspeed_mps),
            "ground_speed_mps": nonnegative_value(sample.ground_speed_mps),
            "load_factor_g": None,
            "pitch_deg": finite_value(sample.pitch_deg),
            "bank_deg": finite_value(sample.bank_deg),
            "wind_velocity_mps": nonnegative_value(sample.wind_velocity_mps),
            "wind_direction_deg": finite_value(sample.wind_direction_deg),
            "touchdown_fpm": None,
            "approach_descent_fpm": evidence.approach_descent_fpm,
            "airport": None,
            "runway": None,
            "lateral_deviation_m": None,
            "threshold_distance_m": None,
            "crosswind_mps": None,
            "trace": evidence.trace,
        }
