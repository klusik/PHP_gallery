# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_phases.py
# Module Type: Overlay phase tests
# Purpose: Exercise committed presentation phases on deterministic observations.
# Responsibilities: Prove stable layouts through turbulent cruise, continuity
#   gaps, level-offs, genuine step changes, short GA legs and contact events.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import json
import unittest
from dataclasses import replace

from uploader.flight_data import FlightSample
from uploader.flight_simbrief import parse_dispatch
from uploader.overlay.phase import PhaseTracker, vertical_intent
from uploader.overlay.replay import replay


def _frame(
    seconds: float, altitude: float, agl: float, vertical_speed: float,
    *, ground: bool = False, speed: float = 65.0,
    discontinuity: str | None = None,
) -> FlightSample:
    """Create one independent simulator observation for a phase vector.

    Args:
        seconds (float): Synthetic relative monotonic and simulator time.
        altitude (float): Measured geometric altitude in metres.
        agl (float): Measured above-ground height in metres.
        vertical_speed (float): Measured vertical speed in metres per second.
        ground (bool): Whether the on-ground flag is asserted. Defaults to false.
        speed (float): Synthetic groundspeed in metres per second.
        discontinuity (str | None): Optional canonical continuity break description.
    Returns:
        FlightSample: Distinct source frame without report classification fields.
    """
    return FlightSample(
        session_elapsed_seconds=seconds,
        recorded_utc="2026-01-15T16:00:00+00:00",
        simulator_elapsed_seconds=seconds,
        altitude_m=altitude,
        agl_m=agl,
        vertical_speed_mps=vertical_speed,
        ground_speed_mps=speed,
        on_ground=ground,
        discontinuity_before=discontinuity,
    )


def _cruise() -> PhaseTracker:
    """Establish genuine near-level cruise without a plan or cruise altitude.

    Returns:
        PhaseTracker: Tracker after 15 seconds of steady airborne observations.
    """
    tracker = PhaseTracker()
    for seconds in range(16):
        tracker.update(_frame(seconds, 1850, 1450, 0), seconds)
    return tracker


class OverlayPhaseTests(unittest.TestCase):
    """Cover operational transitions using data independent of report phases."""

    def test_turbulence_never_changes_established_cruise(self) -> None:
        """Any number of sign changes in noisy climb/descent evidence is harmless.

        Returns:
            None: Asserts zero commits during each standard fluctuation series.
        """
        for count in (3, 20, 1000):
            with self.subTest(fluctuations=count):
                tracker = _cruise()
                self.assertEqual(tracker.phase, "cruise")
                phases = []
                for index in range(count):
                    direction = (-1) ** index
                    seconds = 16 + index
                    phases.append(tracker.update(
                        _frame(seconds, 1850 + direction * 5, 1450, direction * 2.8),
                        seconds,
                    ))
                self.assertEqual(set(phases), {"cruise"})

    def test_step_changes_and_temporary_level_off(self) -> None:
        """A real step climb commits despite separate rejected short corrections.

        Returns:
            None: Verifies the tested climb, level capture and descent latencies.
        """
        tracker = _cruise()
        for seconds in range(16, 24):
            tracker.update(_frame(seconds, 1850 + (seconds - 16) * 2, 1450, 2), seconds)
        self.assertEqual(tracker.phase, "cruise")
        tracker.update(_frame(24, 1850, 1450, 0), 24)
        phases = []
        for seconds in range(25, 40):
            phases.append(tracker.update(
                _frame(seconds, 1850 + (seconds - 25) * 5, 1450, 5), seconds,
            ))
        self.assertEqual(phases[:12], ["cruise"] * 12)
        self.assertEqual(phases[12:], ["climb"] * 3)
        for seconds in range(40, 56):
            tracker.update(_frame(seconds, 1920, 1450, 0), seconds)
        self.assertEqual(tracker.phase, "climb")
        for seconds in range(56, 68):
            tracker.update(_frame(seconds, 1920, 1450, 0), seconds)
        self.assertEqual(tracker.phase, "cruise")
        for seconds in range(68, 81):
            tracker.update(_frame(seconds, 1920 - (seconds - 68) * 6, 1450, -6), seconds)
        self.assertEqual(tracker.phase, "descent")

    def test_pause_duplicate_and_discontinuity_discard_candidates(self) -> None:
        """Frozen, duplicated and disconnected frames cannot confirm motion.

        Returns:
            None: Verifies confirmation begins with new continuous evidence.
        """
        tracker = _cruise()
        for seconds in range(16, 25):
            tracker.update(_frame(seconds, 1850 + (seconds - 16) * 8, 1450, 8), seconds)
        self.assertEqual(tracker.phase, "cruise")
        frozen = _frame(24, 1900, 1500, 8)
        for _ in range(100):
            tracker.update(frozen, 24)
        tracker.suspend()
        self.assertEqual(tracker.phase, "cruise")
        self.assertEqual(
            tracker.update(_frame(90, 4600, 1900, 8, discontinuity="slew"), 90),
            "cruise",
        )
        for seconds in range(91, 105):
            tracker.update(_frame(seconds, 4600 + (seconds - 91) * 8, 1900, 8), seconds)
        self.assertEqual(tracker.phase, "cruise")
        self.assertEqual(tracker.update(_frame(105, 4712, 1900, 8), 105), "climb")

    def test_short_ga_pattern_go_around_and_landing(self) -> None:
        """A short pattern admits liftoff, quick approach and renewed climb.

        Returns:
            None: Checks that landing requires confirmed contact and taxi stops
                do not assert automatic post-flight parking.
        """
        tracker = PhaseTracker()
        for seconds in range(4):
            tracker.update(_frame(seconds, 40, 0, 0, ground=True, speed=0), seconds)
        self.assertEqual(tracker.phase, "preflight")
        for seconds in range(4, 8):
            tracker.update(_frame(seconds, 40, 0, 0, ground=True, speed=3), seconds)
        self.assertEqual(tracker.phase, "taxi")
        for seconds in range(8, 11):
            tracker.update(_frame(seconds, 47 + (seconds - 8) * 3, 10, 3), seconds)
        self.assertEqual(tracker.phase, "takeoff")
        for seconds in range(11, 20):
            tracker.update(_frame(seconds, 55 + (seconds - 11) * 4, 35, 4), seconds)
        self.assertEqual(tracker.phase, "climb")
        for seconds in range(20, 25):
            tracker.update(_frame(seconds, 87 - (seconds - 20) * 4, 35, -4), seconds)
        self.assertEqual(tracker.phase, "approach")
        for seconds in range(25, 28):
            tracker.update(_frame(seconds, 71 + (seconds - 25) * 4, 35, 4), seconds)
        self.assertEqual(tracker.phase, "climb")
        for seconds in range(28, 33):
            tracker.update(_frame(seconds, 79 - (seconds - 28) * 7, 9, -7), seconds)
        self.assertEqual(tracker.phase, "approach")
        tracker.update(_frame(33, 40, 0, 0, ground=True, speed=30), 33)
        self.assertEqual(tracker.phase, "approach")
        tracker.update(_frame(34, 40, 0, 0, ground=True, speed=29), 34, contact=True)
        self.assertEqual(tracker.phase, "landing")
        for seconds in range(35, 42):
            tracker.update(_frame(seconds, 40, 0, 0, ground=True, speed=0), seconds)
        self.assertEqual(tracker.phase, "landing")
        for seconds in range(42, 48):
            tracker.update(_frame(seconds, 40, 0, 0, ground=True, speed=3), seconds)
        self.assertEqual(tracker.phase, "taxi")
        for seconds in range(48, 65):
            tracker.update(_frame(seconds, 40, 0, 0, ground=True, speed=0), seconds)
        self.assertEqual(tracker.phase, "taxi")

    def test_synthetic_citation_capture_from_video_ranges(self) -> None:
        """Reject a synthetic negative capture pulse and commit noisy level flight.

        Returns:
            None: Confirms cruise with no descent over the synthetic 15,000 ft trace.
        """
        tracker = PhaseTracker()
        for seconds in range(16):
            tracker.update(_frame(seconds, 4500 + 5 * seconds, 4300, 5), seconds)
        self.assertEqual(tracker.phase, "climb")
        for index in range(8):
            seconds = 16 + index
            self.assertEqual(tracker.update(
                _frame(seconds, 4575 - 2 * index, 4300, -2.52), seconds,
            ), "climb")
        phases = []
        for seconds in range(24, 73):
            correction = (-1) ** seconds
            phases.append(tracker.update(
                _frame(seconds, 4576 + correction, 4300, correction * 0.65), seconds,
            ))
        self.assertEqual(set(phases), {"climb", "cruise"})
        self.assertEqual(phases[-1], "cruise")
        self.assertAlmostEqual(tracker.observed_cruise_altitude_m, 4576, delta=3)

    def test_cruise_plan_band_requires_compatible_level_evidence(self) -> None:
        """Use a planned 7,000 ft band only to accelerate physically stable capture.

        Returns:
            None: Checks transit, plan replacement and pressure altitude fallback.
        """
        plan = parse_dispatch({
            "origin": {"icao_code": "LKPR", "trans_alt": "5000"},
            "destination": {"icao_code": "LKTB"},
            "general": {"initial_altitude": "7000"},
        })
        tracker = PhaseTracker()
        for seconds in range(19):
            altitude = 1828.8 + 17.78 * seconds
            tracker.update(replace(
                _frame(seconds, altitude, 1500, 17.78),
                pressure_altitude_m=altitude,
            ), seconds, dispatch=plan)
        self.assertEqual(tracker.phase, "climb")
        for seconds in range(19, 40):
            tracker.update(replace(
                _frame(seconds, 2133.6, 1500, 0), pressure_altitude_m=2133.6,
            ), seconds, dispatch=None if seconds < 27 else plan)
        self.assertEqual(tracker.phase, "cruise")
        self.assertEqual(tracker.reason, "planned_level_capture")
        self.assertAlmostEqual(tracker.observed_cruise_altitude_m, 2133.6, delta=12)

    def test_atc_level_replaces_observed_reference_without_editing_ofp(self) -> None:
        """Discover FL310 independently of the FL350 plan and survive its removal.

        Returns:
            None: Asserts independently observed geometric cruise after level-off.
        """
        plan = parse_dispatch({
            "origin": {"icao_code": "LKPR"}, "destination": {"icao_code": "LKPR"},
            "general": {"initial_altitude": "FL350"},
        })
        tracker = PhaseTracker()
        for seconds in range(20):
            tracker.update(replace(
                _frame(seconds, 9336 + 6 * seconds, 9000, 6),
                pressure_altitude_m=9336 + 6 * seconds,
            ), seconds, dispatch=plan)
        for seconds in range(20, 66):
            tracker.update(replace(
                _frame(seconds, 9456, 9000, 0), pressure_altitude_m=9448.8,
                autopilot_master=True, ap_altitude_hold=True,
                indicated_altitude_m=9448.8, ap_selected_altitude_m=9448.8,
            ), seconds, dispatch=plan if seconds < 30 else None)
        self.assertEqual(tracker.phase, "cruise")
        self.assertEqual(tracker.reason, "level_capture")
        self.assertAlmostEqual(tracker.observed_cruise_altitude_m, 9456, delta=12)
        self.assertEqual(plan.cruise_altitude_ft, "FL350")

    def test_vertical_intent_rejects_missing_and_conflicting_modes(self) -> None:
        """Cover the standard adapter with independent AP mode and motion evidence.

        Returns:
            None: Checks optional, unpowered, contradictory and corroborated inputs.
        """
        sample = replace(
            _frame(0, 1500, 1200, 3), autopilot_master=True,
            indicated_altitude_m=1500, ap_selected_altitude_m=2100,
        )
        self.assertEqual(vertical_intent(sample, "climbing"), "unknown")
        self.assertEqual(vertical_intent(replace(sample, ap_altitude_hold=True), "level"), "level")
        self.assertEqual(vertical_intent(replace(sample, ap_altitude_hold=True), "climbing"), "unknown")
        flc = replace(sample, ap_flight_level_change=True)
        self.assertEqual(vertical_intent(flc, "climbing"), "climb")
        self.assertEqual(vertical_intent(flc, "descending"), "unknown")
        self.assertEqual(vertical_intent(replace(flc, ap_selected_altitude_m=900), "descending"), "descent")
        hold = replace(sample, ap_vertical_hold=True, ap_selected_vertical_speed_mps=-2.5)
        self.assertEqual(vertical_intent(hold, "descending"), "descent")
        self.assertEqual(vertical_intent(replace(hold, ap_selected_vertical_speed_mps=2.5), "climbing"), "climb")
        self.assertEqual(vertical_intent(replace(hold, ap_selected_vertical_speed_mps=0), "level"), "level")
        self.assertEqual(vertical_intent(replace(hold, ap_altitude_hold=True), "descending"), "unknown")
        self.assertEqual(vertical_intent(replace(sample, ap_glideslope_active=False), "descending"), "unknown")
        self.assertEqual(vertical_intent(replace(sample, ap_glideslope_active=True), "descending"), "approach")
        self.assertEqual(vertical_intent(replace(hold, autopilot_master=False), "descending"), "unknown")

    def test_arrival_level_segments_keep_operational_context(self) -> None:
        """Keep arrival phases through intermediate holds and low level segments.

        Returns:
            None: Verifies profile-driven descent and approach with no AP or plan.
        """
        tracker = _cruise()
        for seconds in range(16, 33):
            tracker.update(_frame(seconds, 1850 - 8 * (seconds - 16), 1450, -8), seconds)
        self.assertEqual(tracker.phase, "descent")
        for seconds in range(33, 75):
            tracker.update(_frame(seconds, 1722, 1320, 0), seconds)
        self.assertEqual(tracker.phase, "descent")
        for seconds in range(75, 120):
            tracker.update(_frame(seconds, 1722 - 12 * (seconds - 75), 1320 - 12 * (seconds - 75), -12), seconds)
        self.assertEqual(tracker.phase, "approach")
        for seconds in range(120, 168):
            tracker.update(replace(
                _frame(seconds, 1194, 792, 0), autopilot_master=True, ap_altitude_hold=True,
            ), seconds)
        self.assertEqual(tracker.phase, "approach")

    def test_replay_reports_annotated_delay_and_discontinuity(self) -> None:
        """Replay the same observations with labels and a declared acquisition break.

        Returns:
            None: Checks deterministic output, false transitions and measured delay.
        """
        rows = [json.dumps({"type": "sample", "expected_phase": "cruise",
                           "sample": _frame(seconds, 1850, 1450, 0).to_dict()})
                for seconds in range(17)]
        rows.append(json.dumps({"type": "gap"}))
        output = list(replay(rows))
        self.assertEqual(output, list(replay(rows)))
        self.assertIn({"type": "delay", "phase": "cruise", "seconds": 12}, output)
        self.assertEqual(output[-1], {
            "type": "summary", "false_transitions": 0, "compared_seconds": 16,
            "wrong_phase_seconds": 12, "missing_samples": 0, "discontinuities": 1,
        })

    def test_rejected_takeoff_and_taxi_stop_stay_grounded(self) -> None:
        """A high-speed rejected roll stays in Taxi throughout a subsequent stop.

        Returns:
            None: Checks Taxi never returns to Preflight without a new session.
        """
        tracker = PhaseTracker()
        for seconds, speed in enumerate((0, 0, 0, 6, 11, 40, 76, 62, 18, 4, 0, 0, 0, 0, 0)):
            tracker.update(_frame(seconds, 450, 0, 0, ground=True, speed=speed), seconds)
            if seconds >= 5:
                self.assertEqual(tracker.phase, "taxi")

    def test_bounce_and_touch_and_go_require_climb_away(self) -> None:
        """A brief rebound keeps Landing before a sustained climb confirms departure.

        Returns:
            None: Uses actual shared contact detection with no supplied contact flag.
        """
        tracker = PhaseTracker()
        for seconds in range(7):
            tracker.update(_frame(seconds, 120 - 8 * seconds, 110 - 8 * seconds, -8), seconds)
        self.assertNotEqual(tracker.phase, "landing")
        tracker.update(_frame(7, 40, 0, 0, ground=True, speed=36), 7)
        self.assertNotEqual(tracker.phase, "landing")
        tracker.update(_frame(8, 40, 0, 0, ground=True, speed=32), 8)
        self.assertEqual(tracker.phase, "landing")
        for seconds in range(9, 12):
            tracker.update(_frame(seconds, 43 + seconds, 4 + seconds, 2), seconds)
            self.assertEqual(tracker.phase, "landing")
        for seconds in range(12, 17):
            tracker.update(_frame(seconds, 55 + 7 * (seconds - 12), 15 + 7 * (seconds - 12), 7), seconds)
        self.assertEqual(tracker.phase, "climb")
        self.assertEqual(tracker.reason, "climb_after_contact")

    def test_rate_change_and_frozen_clock_restart_confirmation(self) -> None:
        """Use host dwell after a rate change, even when simulator time runs faster.

        Returns:
            None: A pause and a later accelerated interval cannot combine evidence.
        """
        tracker = _cruise()
        for seconds in range(16, 24):
            tracker.update(replace(
                _frame(seconds, 1850 + 13 * (seconds - 16), 1450, 13), simulator_rate=1,
            ), seconds)
        for seconds in range(24, 31):
            tracker.update(replace(
                _frame(seconds, 1941, 1450, 13),
                simulator_elapsed_seconds=23, simulator_rate=1,
            ), seconds)
        for seconds in range(31, 46):
            tracker.update(replace(
                _frame(seconds, 1950 + 25 * (seconds - 31), 1450, 6.25),
                simulator_elapsed_seconds=23 + 4 * (seconds - 30), simulator_rate=4,
            ), seconds)
            self.assertEqual(tracker.phase, "cruise")
        tracker.update(replace(
            _frame(46, 2325, 1450, 6.25), simulator_elapsed_seconds=87, simulator_rate=4,
        ), 46)
        self.assertEqual(tracker.phase, "climb")
