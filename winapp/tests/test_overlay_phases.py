# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_phases.py
# Module Type: Overlay phase tests
# Purpose: Exercise committed presentation phases on deterministic observations.
# Responsibilities: Prove stable layouts through turbulent cruise, continuity
#   gaps, level-offs, genuine step changes, short GA legs and contact events.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import unittest

from uploader.flight_data import FlightSample
from uploader.overlay.phase import PhaseTracker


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
