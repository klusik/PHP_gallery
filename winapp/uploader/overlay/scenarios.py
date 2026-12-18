# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/scenarios.py
# Module Type: Synthetic overlay data source
# Purpose: Exercise Browser Sources without simulator or recorder access.
# Responsibilities: Supply reproducible flight phase, contact, route and
#   missing-data examples isolated from canonical session measurements.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from math import isfinite, sin

from ..flight_data import METRES_PER_NAUTICAL_MILE
from ..models import JsonValue
from .analysis import Position, distance_nm
from .projection import STATE_VERSION, _telemetry

FLIGHT_PHASES = (
    "preflight", "taxi", "takeoff", "climb", "cruise", "descent",
    "approach", "landing", "parked",
)
SCENARIOS = (*FLIGHT_PHASES, "missing_data", "stale")
TEST_FLIGHT = "flight"

# Give each phase time to settle on screen in the automatic flight.
# Type: float. Units: seconds per phase. Scope: one synthetic test flight.
# Consumers: synthetic_state. Rationale: exercise every existing phase
# example in a short flight while allowing time to inspect its layout.
TEST_PHASE_SECONDS = 8.0

# Deterministic simulator clock and flight path for a sample light-aircraft trip.
# Type: datetime and tuple[Position, ...]. Units: UTC and geodetic degrees.
# Scope: isolated synthetic Browser Source.
# Consumers: synthetic_state. Rationale: match data across clients without
# depending on local timezone, network data or current wall time.
_SCENARIO_START = datetime(2026, 1, 15, 16, 0, tzinfo=timezone.utc)
_ROUTE: tuple[Position, ...] = (
    (47.4489, -122.3094),
    (46.8250, -122.2260),
    (46.3750, -122.7810),
    (45.8410, -122.7240),
    (45.5887, -122.5975),
)
_ROUTE_LEGS = tuple(distance_nm(start, end) for start, end in zip(_ROUTE, _ROUTE[1:]))
_ROUTE_LENGTH = sum(_ROUTE_LEGS)
# Limit a looped synthetic segment to an ordinary pattern sample.
# Type: float. Units: seconds. Scope: one isolated scenario.
# Consumers: synthetic_state. Rationale: avoid advancing examples past their
# physical phase and keep reconnect tests deterministic within each sample.
_SCENARIO_SEGMENT_SECONDS = 75.0


@dataclass(frozen=True)
class _Example:
    """Assign synthetic SI values at the beginning of a selected flight phase."""

    elapsed: float
    progress: float
    altitude: float
    agl: float
    ias: float
    ground_speed: float
    vertical_speed: float
    heading: float
    track: float | None
    mach: float
    temperature: float


# Example phases are input data, not live classification thresholds.
_EXAMPLES = {
    "preflight": _Example(0, 0, 133, 0, 0, 0, 0, 182, None, 0, 11),
    "taxi": _Example(180, 0.001, 133, 0, 2, 4, 0, 160, 162, 0.01, 11),
    "takeoff": _Example(510, 0.003, 150, 17, 34, 38, 2.4, 174, 179, 0.11, 11),
    "climb": _Example(680, 0.045, 690, 500, 39, 43, 3.2, 174, 178, 0.13, 7),
    "cruise": _Example(2450, 0.47, 1982, 1570, 54, 60, 0, 197, 200, 0.18, 1),
    "descent": _Example(3600, 0.79, 1595, 1350, 49, 56, -2.3, 184, 188, 0.16, 2),
    "approach": _Example(3990, 0.955, 256, 200, 35, 40, -2.4, 169, 174, 0.12, 9),
    "landing": _Example(4100, 0.999, 9, 0, 29, 30, 0, 170, 170, 0.08, 12),
    "parked": _Example(4450, 1, 9, 0, 0, 0, 0, 92, None, 0, 12),
}

# Exemplar precontact measurements. Times are seconds relative to contact.
# Type: tuple[tuple[float, float], ...]. Units: seconds and metres per second.
# Scope: synthetic landing. Consumers: synthetic_state.
# Rationale: show a plausible flare trace without requiring a simulator or grade.
_CONTACT_TRACE = ((-6.0, -2.8), (-4.2, -2.9), (-2.0, -2.4), (-1.0, -1.6), (-0.2, -1.2))
_ALTITUDE_PROFILE = ((0, 133), (510, 150), (950, 1350), (1450, 1982), (3200, 1982),
                     (3600, 1595), (3990, 256), (4100, 9), (4450, 9))


def _position(progress: float) -> tuple[Position, list[list[float]]]:
    """Place the scenario at known points along its fictional route.

    Args:
        progress (float): Fraction of the fixed route traversed, from zero to one.
    Returns:
        tuple[Position, list[list[float]]]: Synthetic aircraft location in degrees
            and the flight path up to that location.
    """
    remaining = progress * _ROUTE_LENGTH
    completed = [list(_ROUTE[0])]
    for start, end, length in zip(_ROUTE, _ROUTE[1:], _ROUTE_LEGS):
        if remaining <= length:
            fraction = remaining / length
            point = (
                start[0] + (end[0] - start[0]) * fraction,
                start[1] + (end[1] - start[1]) * fraction,
            )
            if remaining > 0:
                completed.append(list(point))
            return point, completed
        remaining -= length
        completed.append(list(end))
    return _ROUTE[-1], completed


def _landing(age: float) -> dict[str, JsonValue]:
    """Provide one clearly synthetic touchdown with illustrative trace data.

    Args:
        age (float): Elapsed seconds since synthetic contact.
    Returns:
        dict[str, JsonValue]: One deterministic touchdown for testing widgets.
    """
    return {
        "id": "sample-touchdown", "age_seconds": age,
        "indicated_airspeed_mps": 29.0, "ground_speed_mps": 30.0,
        "load_factor_g": 1.16, "pitch_deg": 5.3, "bank_deg": -1.0,
        "wind_velocity_mps": 4.0, "wind_direction_deg": 198.0,
        "touchdown_fpm": -226.0, "approach_descent_fpm": 281.0,
        "airport": "KPDX", "runway": "10L", "lateral_deviation_m": -1.8,
        "threshold_distance_m": 160.0, "crosswind_mps": 1.9,
        "trace": [list(point) for point in _CONTACT_TRACE],
    }


def synthetic_state(phase: str, elapsed: float) -> dict[str, JsonValue]:
    """Produce an isolated state from the phase examples or a full test flight.

    Args:
        phase (str): Fixed scenario from SCENARIOS or TEST_FLIGHT.
        elapsed (float): Seconds since activation of this scenario. Invalid clocks
            are treated as the beginning of the example.
    Returns:
        dict[str, JsonValue]: The versioned overlay wire state marked synthetic.
            Missing and stale scenarios deliberately omit some or all measurements.
    Raises:
        ValueError: The requested scenario is unknown.
    """
    if phase != TEST_FLIGHT and phase not in SCENARIOS:
        raise ValueError("Unknown overlay test scenario.")
    elapsed = max(0.0, elapsed) if isfinite(elapsed) else 0.0
    if phase == TEST_FLIGHT:
        step = min(int(elapsed // TEST_PHASE_SECONDS), len(FLIGHT_PHASES) - 1)
        phase = FLIGHT_PHASES[step]
        elapsed -= step * TEST_PHASE_SECONDS
    sample_time = min(elapsed, _SCENARIO_SEGMENT_SECONDS)
    stale = phase == "stale"
    missing = phase == "missing_data"
    displayed_phase = "cruise" if stale or missing else phase
    example = _EXAMPLES[displayed_phase]
    ground_speed = example.ground_speed
    if phase == "landing":
        ground_speed *= max(0.0, 1.0 - sample_time / 25.0)
    progress = min(1.0, example.progress + ground_speed * sample_time
                   / (METRES_PER_NAUTICAL_MILE * _ROUTE_LENGTH))
    position, flown = _position(progress)
    vertical = example.vertical_speed
    # Mild cruise variation drives normal telemetry changes without changing phase.
    vertical += 0.2 * sin(sample_time / 2.0) if displayed_phase == "cruise" else 0.0
    altitude = example.altitude + example.vertical_speed * sample_time
    agl = max(0.0, example.agl + example.vertical_speed * sample_time)
    session_time = example.elapsed + sample_time

    telemetry: dict[str, JsonValue] = {
        "altitude_m": altitude,
        "agl_m": agl,
        "indicated_airspeed_mps": example.ias,
        "ground_speed_mps": ground_speed,
        "mach": example.mach,
        "vertical_speed_mps": vertical,
        "heading_deg": example.heading,
        "track_deg": example.track,
        "latitude_deg": position[0],
        "longitude_deg": position[1],
        "wind_velocity_mps": 4.0,
        "wind_direction_deg": 198.0,
        "ambient_temperature_c": example.temperature,
    }
    remaining_nm = _ROUTE_LENGTH * (1.0 - progress)
    remaining_sec = (
        remaining_nm * METRES_PER_NAUTICAL_MILE / ground_speed
        if ground_speed and example.agl > 0 else None
    )
    eta = (
        (_SCENARIO_START + timedelta(seconds=session_time + remaining_sec)).isoformat(
            timespec="seconds",
        )
        if remaining_sec is not None else None
    )
    flight: dict[str, JsonValue] = {
        "aircraft": "Cessna 172S", "aircraft_basis": "observed",
        "flight_number": "SAMPLE 521", "callsign": "TEST521",
        "origin": "KSEA", "origin_name": "Seattle–Tacoma",
        "destination": "KPDX", "destination_name": "Portland",
        "airline": None, "elapsed_seconds": session_time,
        "elapsed_basis": "recording_session",
        "progress": progress, "progress_basis": "planned_route",
        "remaining_distance_nm": remaining_nm, "remaining_seconds": remaining_sec,
        "eta_utc": eta, "estimate_basis": "current_groundspeed" if eta else None,
        "scheduled_arrival_utc": (_SCENARIO_START + timedelta(seconds=4100)).isoformat(),
    }
    landing = _landing(elapsed) if phase == "landing" else None
    statistics = None
    if phase == "parked":
        statistics = {
            "distance_nm": _ROUTE_LENGTH,
            "airborne_seconds": 3590.0,
            "elapsed_seconds": example.elapsed,
            "block_seconds": 4270.0,
            "maximum_altitude_m": 1982.0,
            "altitude_profile": [list(point) for point in _ALTITUDE_PROFILE],
            "landing": _landing(350.0 + elapsed),
        }
    planned = [list(point) for point in _ROUTE]
    if stale:
        telemetry = _telemetry(None, None, None)
        for key in ("elapsed_seconds", "elapsed_basis", "progress", "progress_basis",
                    "remaining_distance_nm", "remaining_seconds", "eta_utc", "estimate_basis"):
            flight[key] = None
    elif missing:
        for key in ("mach", "wind_velocity_mps", "wind_direction_deg", "ambient_temperature_c"):
            telemetry[key] = None
        for key in ("destination", "destination_name", "progress", "progress_basis",
                    "remaining_distance_nm", "remaining_seconds", "eta_utc", "estimate_basis",
                    "scheduled_arrival_utc"):
            flight[key] = None
        planned = []
    return {
        "version": STATE_VERSION,
        "session_id": "overlay-synthetic",
        "phase": displayed_phase,
        "freshness": "stale" if stale else "live",
        "synthetic": True,
        "telemetry": telemetry,
        "flight": flight,
        "route": {"planned": planned, "flown": flown, "flown_segments": [flown]},
        "landing": landing,
        "statistics": statistics,
    }
