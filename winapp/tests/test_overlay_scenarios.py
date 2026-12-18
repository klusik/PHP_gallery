# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_scenarios.py
# Module Type: Synthetic overlay regression tests
# Purpose: Exercise independent phase examples without a simulator.
# Responsibilities: Verify explicit test identity, data coverage and deterministic
#   changes of telemetry and time since contact.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import json
import unittest

from uploader.overlay.scenarios import FLIGHT_PHASES, SCENARIOS, TEST_FLIGHT, TEST_PHASE_SECONDS, synthetic_state


class OverlayScenarioTests(unittest.TestCase):
    """Qualify the isolated synthetic wire state consumed by the renderer."""

    def test_every_example_is_versioned_and_deterministic(self) -> None:
        """Each scenario carries a stable identity and validated JSON data.

        Returns:
            None: Checks the complete set of flight and failure examples.
        """
        expected = {
            "preflight", "taxi", "takeoff", "climb", "cruise", "descent",
            "approach", "landing", "parked", "missing_data", "stale",
        }
        self.assertEqual(set(SCENARIOS), expected)
        for phase in SCENARIOS:
            with self.subTest(phase=phase):
                state = synthetic_state(phase, 1.5)
                self.assertEqual(state, synthetic_state(phase, 1.5))
                self.assertEqual(state["session_id"], "overlay-synthetic")
                self.assertTrue(state["synthetic"])
                if phase not in {"missing_data", "stale"}:
                    self.assertEqual(state["phase"], phase)
                json.dumps(state, allow_nan=False)
        with self.assertRaises(ValueError):
            synthetic_state("unsupported", 0)

    def test_synthetic_data_exercises_time_map_and_unavailability(self) -> None:
        """Test source data changes with time without mutating its test phase.

        Returns:
            None: Verifies contact age, measured-looking graphics inputs and
                distinct missing and stale telemetry behaviors.
        """
        first = synthetic_state("cruise", 0)
        later = synthetic_state("cruise", 15)
        self.assertGreater(later["flight"]["progress"], first["flight"]["progress"])
        self.assertNotEqual(later["telemetry"]["latitude_deg"], first["telemetry"]["latitude_deg"])
        self.assertEqual(later["phase"], "cruise")
        landing = synthetic_state("landing", 45)
        self.assertEqual(landing["landing"]["age_seconds"], 45)
        self.assertGreater(len(landing["landing"]["trace"]), 1)
        self.assertIsNotNone(synthetic_state("parked", 0)["statistics"]["altitude_profile"])
        missing = synthetic_state("missing_data", 10)
        self.assertEqual(missing["route"]["planned"], [])
        self.assertIsNone(missing["flight"]["destination"])
        self.assertIsNotNone(missing["telemetry"]["altitude_m"])
        stale = synthetic_state("stale", 10)
        self.assertEqual(stale["freshness"], "stale")
        self.assertTrue(all(value is None for value in stale["telemetry"].values()))

    def test_automatic_flight_uses_the_canonical_phase_examples_in_order(self) -> None:
        """Compare every automatic boundary to its fixed phase example.

        Returns:
            None: Confirms phase progression and holds Parked at completion.
        """
        for index, phase in enumerate(FLIGHT_PHASES):
            with self.subTest(phase=phase):
                start = index * TEST_PHASE_SECONDS
                self.assertEqual(synthetic_state(TEST_FLIGHT, start), synthetic_state(phase, 0))
        self.assertEqual(synthetic_state(TEST_FLIGHT, TEST_PHASE_SECONDS * len(FLIGHT_PHASES))["phase"], "parked")
