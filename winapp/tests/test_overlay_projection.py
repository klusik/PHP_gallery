# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_projection.py
# Module Type: Overlay state and lifecycle tests
# Purpose: Verify read-only canonical projection and bounded observations.
# Responsibilities: Cover session retirement, stale data, route validity,
#   simulator clock holds, measured contact and detached flown-track geometry.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import replace
import json
import unittest

from uploader.flight_data import FlightSample
from uploader.flight_simbrief import DispatchPlan, DispatchPoint
from uploader.overlay.analysis import PLOT_POINT_LIMIT
from uploader.overlay.projection import OverlayProjection


def _sample(
    seconds: float, *, altitude: float = 1800, ground: bool = False,
    latitude: float = 47.42, longitude: float = -122.3,
) -> FlightSample:
    """Build one simulated normalized FlightSample without a live connection.

    Args:
        seconds (float): Fixture host elapsed and simulator elapsed seconds.
        altitude (float): Fixture geometric altitude in metres.
        ground (bool): Fixture on-ground flag.
        latitude (float): Observed latitude degrees.
        longitude (float): Observed longitude degrees.
    Returns:
        FlightSample: Explicitly measured values consistent with its ground flag.
    """
    return FlightSample(
        session_elapsed_seconds=seconds, recorded_utc="2026-01-15T16:00:00+00:00",
        simulator_elapsed_seconds=seconds, simulator_rate=1.0,
        simulator_utc="2026-01-15T16:00:00+00:00",
        latitude_deg=latitude, longitude_deg=longitude,
        altitude_m=altitude, agl_m=0.0 if ground else altitude - 5.0,
        vertical_speed_mps=0.0, indicated_airspeed_mps=46.0,
        ground_speed_mps=55.0, heading_deg=0.0,
        on_ground=ground, pitch_deg=4.0, bank_deg=-1.7,
        wind_velocity_mps=5.0, wind_direction_deg=179.0, load_factor_g=1.1,
    )


def _plan(*, crossing: bool = False) -> DispatchPlan:
    """Supply one validated 50 NM route and a destination point witness.

    Args:
        crossing (bool): Insert an overlapping reverse leg for ambiguity tests.
    Returns:
        DispatchPlan: SimBrief-shaped fixture with origin, fixes and destination.
    """
    points = [DispatchPoint("KSEA", 47.42, -122.30), DispatchPoint("FIX", 47.8, -122.3)]
    if crossing:
        points.append(DispatchPoint("OVERLAP", 47.42, -122.30))
    points.append(DispatchPoint("KBLI", 48.8, -122.3))
    return DispatchPlan(
        "KSEA", "KBLI", "FIX", "C172", "", "", "", "",
        "2026-01-15T15:00:00+00:00", points,
        flight_number="TEST521", origin_name="Seattle",
        destination_name="Bellingham", scheduled_arrival_utc="2026-01-15T17:00:00+00:00",
    )


class OverlayProjectionTests(unittest.TestCase):
    """Exercise projection behavior with typed canonical samples."""

    def test_unavailable_stale_and_session_isolation(self) -> None:
        """Fresh air data becomes unavailable without repeating old positions.

        Returns:
            None: Validates explicit nulls, shared version and session replacement.
        """
        projection = OverlayProjection()
        self.assertEqual(projection.update(None, None, None, None, None)["freshness"], "unavailable")
        plan = _plan()
        sample = _sample(1)
        original = sample.to_dict()
        live = projection.update("flight-a", sample, 10, "Cessna 172", plan, 10)
        self.assertEqual(live["freshness"], "live")
        self.assertEqual(live["telemetry"]["altitude_m"], 1800)
        self.assertIsNone(live["telemetry"]["mach"])
        self.assertIsNone(live["telemetry"]["ambient_temperature_c"])
        self.assertEqual(live["flight"]["destination"], "KBLI")
        self.assertEqual(sample.to_dict(), original)
        stale = projection.update("flight-a", sample, 10, "Cessna 172", plan, 20)
        self.assertEqual(stale["freshness"], "stale")
        self.assertTrue(all(value is None for value in stale["telemetry"].values()))
        self.assertIsNone(stale["flight"]["elapsed_seconds"])
        self.assertIsNone(stale["flight"]["remaining_distance_nm"])
        new_flight = projection.update("flight-b", None, None, None, None, 21)
        self.assertEqual(new_flight["freshness"], "unavailable")
        self.assertEqual(new_flight["session_id"], "flight-b")
        self.assertIsNone(new_flight["flight"]["destination"])
        self.assertEqual(new_flight["route"]["flown"], [])
        self.assertIsNone(new_flight["landing"])
        self.assertIsNone(projection.summary())
        json.dumps(new_flight, allow_nan=False)

    def test_route_estimate_and_diversion(self) -> None:
        """Use measured forward track and compatible plan positions for estimates.

        Returns:
            None: Asserts valid route, forward ETA, off-route withdrawal and
                no bridge from the pre-diversion track.
        """
        projection = OverlayProjection()
        plan = _plan()
        projection.update("flight", _sample(0), 0, None, plan, 0)
        live = projection.update("flight", _sample(1, latitude=47.42045), 1, None, plan, 1)
        self.assertEqual(live["route"]["planned"][-1], [48.8, -122.3])
        self.assertEqual(live["telemetry"]["track_deg"], 0.0)
        self.assertGreater(live["flight"]["progress"], 0)
        self.assertEqual(live["flight"]["progress_basis"], "planned_route")
        self.assertGreater(live["flight"]["remaining_seconds"], 0)
        self.assertTrue(live["flight"]["eta_utc"].endswith("+00:00"))
        projection.update(
            "flight", replace(_sample(2, longitude=-122.6), discontinuity_before="relocated"),
            2, None, plan, 2,
        )
        far = projection.update("flight", _sample(3, longitude=-122.7), 3, None, plan, 3)
        self.assertIsNone(far["flight"]["progress"])
        self.assertIsNone(far["flight"]["eta_utc"])
        self.assertEqual(len(far["route"]["flown_segments"]), 2)

    def test_ambiguous_routes_and_reverse_course(self) -> None:
        """A hold reversal or ambiguous route position cannot imply forward ETA.

        Returns:
            None: Checks ambiguity and reverse movement invalidate their estimates.
        """
        projection = OverlayProjection()
        crossing = _plan(crossing=True)
        state = projection.update("crossing", _sample(0, latitude=47.7), 0, None, crossing, 0)
        self.assertIsNone(state["flight"]["remaining_distance_nm"])
        plan = _plan()
        projection.update("return", _sample(0, latitude=47.7), 0, None, plan, 0)
        reverse = projection.update("return", _sample(1, latitude=47.69955), 1, None, plan, 1)
        self.assertAlmostEqual(reverse["telemetry"]["track_deg"], 180.0)
        self.assertIsNotNone(reverse["flight"]["progress"])
        self.assertIsNone(reverse["flight"]["eta_utc"])

    def test_unresolved_named_route_preserves_optional_destination(self) -> None:
        """Airport coordinates alone cannot establish geometry of an unresolved route.

        Returns:
            None: Verifies the display stands alone on destination identity.
        """
        projection = OverlayProjection()
        plan = _plan()
        plan.points = [plan.points[0], plan.points[-1]]
        state = projection.update("flight", _sample(0), 0, None, plan, 0)
        self.assertEqual(state["flight"]["destination"], "KBLI")
        self.assertEqual(state["route"]["planned"], [])
        self.assertIsNone(state["flight"]["progress"])

    def test_contact_fades_by_age_and_bounces_keep_original_event(self) -> None:
        """Accept near-ground contact after flight and preserve timer continuity.

        Returns:
            None: Checks confirmed first-contact readings, analytical limits,
                bounce behavior and a subsequent genuine touchdown.
        """
        projection = OverlayProjection()
        for index in range(9):
            seconds = index / 10
            sample = replace(_sample(seconds, altitude=20 - index / 2), vertical_speed_mps=-5.0)
            projection.update("pattern", sample, seconds, None, None, seconds)
        first = projection.update("pattern", _sample(0.9, altitude=8, ground=True), 0.9, None, None, 0.9)
        self.assertIsNone(first["landing"])
        second = projection.update("pattern", _sample(1.0, altitude=8, ground=True), 1.0, None, None, 1.0)
        event = second["landing"]
        self.assertEqual(second["phase"], "landing")
        self.assertEqual(event["id"], "1")
        self.assertEqual(event["age_seconds"], 0.1)
        self.assertEqual(event["indicated_airspeed_mps"], 46.0)
        self.assertIsNone(event["load_factor_g"])
        self.assertIsNone(event["touchdown_fpm"])
        self.assertIsNone(event["runway"])
        self.assertGreater(event["approach_descent_fpm"], 0)
        self.assertEqual(event["trace"][-1][1], -5.0)
        for index in range(11, 21):
            seconds = index / 10
            projection.update("pattern", _sample(seconds, altitude=11), seconds, None, None, seconds)
        for seconds in (2.1, 2.2):
            bounce = projection.update(
                "pattern", _sample(seconds, altitude=8, ground=True), seconds, None, None, seconds,
            )
        self.assertEqual(bounce["landing"]["id"], "1")
        self.assertGreater(bounce["landing"]["age_seconds"], 1.0)
        for index in range(23, 35):
            seconds = index / 10
            rearmed = projection.update(
                "pattern", _sample(seconds, altitude=55), seconds, None, None, seconds,
            )
        self.assertEqual(rearmed["phase"], "landing")
        self.assertIsNone(rearmed["landing"], "A new airborne leg withdraws the live result.")
        self.assertEqual(projection.summary(3.4)["landing"]["id"], "1")
        paused = projection.update("pattern", None, None, None, None, 3.5)
        self.assertIsNone(paused["landing"], "A pause does not revive that result.")
        for index in range(36, 48):
            seconds = index / 10
            projection.update("pattern", _sample(seconds, altitude=55), seconds, None, None, seconds)
        next_ground = replace(_sample(4.8, altitude=8, ground=True), indicated_airspeed_mps=40.0)
        pending = projection.update("pattern", next_ground, 4.8, None, None, 4.8)
        self.assertIsNone(pending["landing"], "The next touchdown needs independent confirmation.")
        next_contact = projection.update(
            "pattern", _sample(4.9, altitude=8, ground=True), 4.9, None, None, 4.9,
        )
        self.assertEqual(next_contact["landing"]["id"], "2")
        self.assertEqual(next_contact["landing"]["indicated_airspeed_mps"], 40.0)
        self.assertIsNone(next_contact["statistics"])
        self.assertIsNotNone(projection.summary(4.9)["airborne_seconds"])
        new_session = projection.update("new flight", None, None, None, None, 5)
        self.assertIsNone(new_session["landing"])
        self.assertIsNone(projection.summary(5))

    def test_synthetic_clock_freeze_and_unconfirmed_contact(self) -> None:
        """A frozen sim clock re-arms no landing and contributes no phase time.

        Returns:
            None: Checks paused data, long disconnects and no false parked summary.
        """
        projection = OverlayProjection()
        for seconds in range(10):
            projection.update("flight", _sample(seconds, altitude=33), seconds, None, None, seconds)
        projection.update("flight", _sample(10, altitude=8, ground=True), 10, None, None, 10)
        frozen = replace(_sample(11, altitude=8, ground=True), simulator_elapsed_seconds=10)
        state = projection.update("flight", frozen, 11, None, None, 11)
        self.assertEqual(state["freshness"], "stale")
        self.assertIsNone(state["landing"])
        projection.update("flight", None, None, None, None, 15)
        state = projection.update("flight", _sample(16, altitude=8, ground=True), 16, None, None, 16)
        self.assertIsNone(state["landing"])
        self.assertIsNone(state["statistics"])
        self.assertNotEqual(state["phase"], "parked")

    def test_long_trajectory_bounds_display_without_truncating_totals(self) -> None:
        """A prolonged all-airborne session is decimated for display.

        Returns:
            None: Checks old points persist while measured distance and altitude
                continue accumulating after multiple reductions.
        """
        projection = OverlayProjection()
        observations = PLOT_POINT_LIMIT * 3
        for seconds in range(observations):
            sample = _sample(
                seconds, altitude=1800 + seconds / 2, latitude=47.0 + seconds * 0.0004,
            )
            state = projection.update("long", sample, seconds, None, None, seconds)
        points = state["route"]["flown"]
        self.assertEqual(points[0], [47.0, -122.3])
        self.assertLessEqual(len(points), PLOT_POINT_LIMIT)
        summary = projection.summary(float(observations))
        self.assertEqual(summary["airborne_seconds"], observations - 1)
        self.assertGreater(summary["distance_nm"], 40)
        self.assertGreater(summary["maximum_altitude_m"], 2600)
        self.assertTrue(all(segment for segment in state["route"]["flown_segments"]))
