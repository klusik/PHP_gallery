# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_runtime.py
# Module Type: WinApp overlay lifecycle integration tests
# Purpose: Verify real loopback output through the runtime composition.
# Responsibilities: Exercise consent, draft/test isolation, saved addresses,
#   runtime restart and separation from canonical recorder inputs.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import json
from pathlib import Path
import socket
from tempfile import TemporaryDirectory
import time
import unittest
from unittest.mock import patch
from urllib.error import HTTPError, URLError
from urllib.request import urlopen
from uuid import uuid4

from PIL import Image

from uploader.flight_data import FlightSample
from uploader.models import JsonValue
from uploader.overlay.input import OverlayInput
from uploader.overlay.runtime import OverlayPortError, OverlayRuntime
from uploader.overlay.transport import LOOPBACK

# Bound fixture retries and request time while the local projector starts.
# Type: float. Units: seconds. Scope: one overlay integration test.
# Consumers: OverlayRuntimeTests. Rationale: fail promptly on losing a local
# connection or missing projected state in the deterministic fixture.
REQUEST_TIMEOUT = 2.0
PROJECTION_DEADLINE = 3.0
PROJECTION_POLL = 0.02

SESSION_ID = "2eb8efaa5ca44f94aaf51dcced6a420a"


def choose_port() -> int:
    """Get an ephemeral loopback port for an isolated test.

    Returns:
        int: Temporary local port available after releasing the probe.
    """
    with socket.socket() as reservation:
        reservation.bind((LOOPBACK, 0))
        return reservation.getsockname()[1]


class OverlayRuntimeTests(unittest.TestCase):
    """Cover real transport composition without the simulator or OBS."""

    def setUp(self) -> None:
        """Create an independent temporary profile and known source address.

        Returns:
            None: Registers application owner and storage cleanup.
        """
        working = TemporaryDirectory()
        self.addCleanup(working.cleanup)
        self.root = Path(working.name) / "overlay"
        self.runtime = OverlayRuntime(self.root)
        self.addCleanup(self.runtime.close)
        self.port = choose_port()
        self.runtime.configure(False, self.port)
        self.url = f"http://{LOOPBACK}:{self.port}"
        self.profile = self.runtime.store.create_from_template("Minimal")
        self.runtime.store.select_profile(self.profile["id"])
        self.frame = FlightSample(
            session_elapsed_seconds=18.0, recorded_utc="2026-03-20T12:15:00Z",
            latitude_deg=50.1, longitude_deg=14.26, altitude_m=650.0,
            agl_m=310.0, ground_speed_mps=62.0, on_ground=False,
        )
        self.current_session: str | None = SESSION_ID
        self.runtime.set_source(self.input)

    def input(self) -> OverlayInput:
        """Supply a canonical view without altering the underlying sample.

        Returns:
            OverlayInput: The controlled recorder view for the current tick.
        """
        if self.current_session is None:
            return OverlayInput()
        return OverlayInput(
            self.current_session, self.frame, time.monotonic(), "Fixture Airframe",
        )

    def state(self, query: str = "") -> dict[str, JsonValue]:
        """Read a full real HTTP snapshot.

        Args:
            query (str): Optional validated selector with its leading question mark.
        Returns:
            dict[str, JsonValue]: Decoded complete state at the public API.
        """
        with urlopen(self.url + "/api/v1/state" + query, timeout=REQUEST_TIMEOUT) as stream:
            return json.load(stream)

    def wait_for_session(self, session_id: str | None) -> dict[str, JsonValue]:
        """Wait for the independent projection worker to observe a lifecycle step.

        Args:
            session_id (str | None): Expected live recorder identity.
        Returns:
            dict[str, JsonValue]: First snapshot reflecting the requested session.
        Raises:
            AssertionError: No matching snapshot arrives before the test deadline.
        """
        deadline = time.monotonic() + PROJECTION_DEADLINE
        while time.monotonic() < deadline:
            state = self.state()
            if state["session_id"] == session_id:
                return state
            time.sleep(PROJECTION_POLL)
        self.fail("The canonical session change did not reach the overlay.")

    def test_explicit_opt_in_and_preview_isolation(self) -> None:
        """Serve a private preview before enabling public output.

        Returns:
            None: Verifies the scope of consent and draft edits.
        """
        with self.assertRaises(URLError):
            self.state()
        draft = {**self.profile, "width": 720}
        preview = self.runtime.new_preview(draft)
        self.assertEqual(self.runtime.preview_url(preview), f"{self.url}/preview/{preview}")
        with self.assertRaises(HTTPError) as error:
            self.state()
        error.exception.close()
        self.assertEqual(error.exception.code, 404)
        isolated = self.state(f"?preview={preview}")
        self.assertEqual(isolated["profile"]["width"], 720)
        self.assertIsNone(isolated["session_id"])
        self.runtime.configure(True, self.port)
        published = self.wait_for_session(SESSION_ID)
        self.assertEqual(published["profile"]["width"], self.profile["width"])
        self.assertEqual(published["telemetry"]["altitude_m"], 650.0)
        self.assertEqual(self.state(f"?preview={preview}")["session_id"], SESSION_ID)
        self.runtime.configure(False, self.port)
        with self.assertRaises(HTTPError) as error:
            self.state()
        error.exception.close()
        self.assertEqual(error.exception.code, 404)
        self.assertIsNone(self.state(f"?preview={preview}")["session_id"])

    def test_active_output_recovers_after_the_last_profile_is_removed(self) -> None:
        """Keep the one stable URL serviceable through empty-library recovery.

        Returns:
            None: The default publication is restored while a removed pinned
                identity remains absent, including after desktop restart.
        """
        for item in self.runtime.store.list_profiles():
            self.runtime.store.delete_profile(item["id"])
        self.assertIsNone(self.runtime.store.selected_profile_id)
        self.runtime.configure(True, self.port)
        initial = self.state()["profile"]
        listener = self.runtime._transport
        self.runtime.store.delete_profile(initial["id"])
        replacement = self.state()["profile"]
        self.assertNotEqual(initial["id"], replacement["id"])
        self.assertEqual("Full Flight", replacement["name"])
        self.assertIs(listener, self.runtime._transport)
        missing = self.runtime.check_source(f"/overlay/profile/{initial['id']}")
        self.assertEqual(("composition", 404), (missing.reason, missing.status))
        self.runtime.close()
        reopened = OverlayRuntime(self.root)
        self.addCleanup(reopened.close)
        reopened.restore()
        self.assertEqual(replacement, self.state()["profile"])
        self.assertTrue(reopened.check_source("/overlay").ready)

    def test_source_check_refuses_an_http_shell_without_usable_state(self) -> None:
        """Verify the actual JSON response rather than just shell availability.

        Returns:
            None: Refuses readiness if JSON encoding fails or yields a wrong composition.
        """
        self.runtime.configure(True, self.port)
        with patch("uploader.overlay.transport._document", side_effect=ValueError("Invalid fixture state")):
            with urlopen(self.url + "/overlay", timeout=REQUEST_TIMEOUT) as response:
                self.assertEqual(200, response.status)
            availability = self.runtime.check_source("/overlay")
        self.assertEqual(("state", 503), (availability.reason, availability.status))
        with patch("uploader.overlay.transport._document", return_value=b'{"version":1,"profile":null}'):
            availability = self.runtime.check_source("/overlay")
        self.assertEqual(("context", 200), (availability.reason, availability.status))
        self.assertTrue(self.runtime.check_source("/overlay").ready)

    def test_source_check_accepts_a_selection_that_commits_during_the_probe(self) -> None:
        """Verify the exact replacement layout when the selection changes mid-read.

        Returns:
            None: Keeps readiness when the same owned route serves the new profile.
        """
        another = self.runtime.store.create_from_template("IFR Airliner")
        self.runtime.configure(True, self.port)
        transport = self.runtime._transport
        read = transport.read_response

        def select_before_state(port: int, path: str) -> tuple[int, str, bytes]:
            """Commit a second profile just before the probe reads real JSON.

            Args:
                port (int): Port passed to the existing HTTP probe.
                path (str): Requested shell, state or asset route.
            Returns:
                tuple[int, str, bytes]: Unmodified response from the loopback server.
            """
            if path == "/api/v1/state":
                self.runtime.store.select_profile(another["id"])
            return read(port, path)

        with patch.object(transport, "read_response", side_effect=select_before_state):
            self.assertTrue(self.runtime.check_source("/overlay").ready)
        self.assertEqual(another, self.state()["profile"])

    def test_synthetic_source_and_new_session_are_isolated(self) -> None:
        """Keep synthetic state independent from a real local fixture session.

        Returns:
            None: Asserts live and test source identity and removal on expiry.
        """
        self.runtime.configure(True, self.port)
        self.runtime.set_scenario("landing")
        test = self.state("?test=1")
        self.assertIs(test["synthetic"], True)
        self.assertEqual(test["phase"], "landing")
        actual = self.wait_for_session(SESSION_ID)
        self.assertIs(actual["synthetic"], False)
        self.assertEqual(actual["flight"]["aircraft"], "Fixture Airframe")
        self.runtime.set_scenario("landing")
        restarted_test = self.state("?test=1")
        self.assertNotEqual(restarted_test["session_id"], test["session_id"])
        self.current_session = None
        self.assertIsNone(self.wait_for_session(None)["telemetry"]["altitude_m"])
        self.assertEqual(self.state("?test=1")["session_id"], restarted_test["session_id"])
        self.runtime.set_scenario(None)
        with self.assertRaises(HTTPError) as error:
            self.state("?test=1")
        error.exception.close()
        self.assertEqual(error.exception.code, 404)

    def test_test_telemetry_keeps_draft_published_and_widget_compositions_separate(self) -> None:
        """Verify authoring and explicit OBS contexts through real HTTP and SSE.

        Returns:
            None: Compares two profiles, a private edit, pinned sources, a
                standalone widget, phase changes and a reconnect after deletion.
        """
        store = self.runtime.store
        first = store.publish(self.profile["id"], {
            **self.profile, "widgets": self.profile["widgets"][:2], "overrides": {},
        })
        second = store.create_from_template("IFR Airliner")
        self.assertGreaterEqual(len(second["widgets"]), 5)
        addition = {**first["widgets"][0], "id": str(uuid4())}
        changed = {**second["widgets"][0], "x": first["widgets"][1]["x"]}
        draft = {**second, "widgets": [changed, *second["widgets"][1:], addition]}
        token = self.runtime.new_preview(first)
        preview = f"?preview={token}"
        pinned = f"?profile={second['id']}"
        test = pinned + "&test=1"
        self.runtime.preview_url(token)
        self.runtime.set_preview(token, first, "approach", follow_test=True)
        self.runtime.set_scenario("takeoff")

        actual = self.state(preview)
        self.assertEqual((actual["profile"], actual["phase"]), (first, "takeoff"))
        self.assertTrue(actual["synthetic"])
        self.assertEqual(self.state(test)["profile"], second)
        self.assertEqual(self.state("?test=1")["profile"], first)
        self.runtime.set_preview(token, draft, "approach", follow_test=True)
        self.runtime.set_scenario("landing")
        self.assertEqual(self.state(preview)["phase"], "landing")
        self.assertEqual(self.state(preview)["profile"], draft)
        self.assertEqual(self.state(test)["profile"], second)

        widget = changed["id"]
        standalone = self.state(f"?test=1&widget={widget}")
        self.assertEqual((standalone["profile"]["id"], standalone["widget_id"]), (second["id"], widget))
        with urlopen(f"{self.url}/test/widget/{widget}", timeout=REQUEST_TIMEOUT) as stream:
            self.assertEqual(stream.status, 200)

        self.runtime.configure(True, self.port)
        live = self.wait_for_session(SESSION_ID)
        self.assertEqual(live["profile"], first)
        self.assertFalse(live["synthetic"])
        self.assertEqual(self.state(pinned)["profile"], second)
        self.runtime.set_preview(token, draft, "approach")
        static = self.state(preview)
        self.assertEqual(static["phase"], "approach")
        self.assertTrue(static["phase_preview"])
        self.assertEqual(self.state(test)["phase"], "landing")
        for expected in (draft, second):
            self.runtime.set_preview(token, expected, follow_test=True)
            with urlopen(self.url + "/api/v1/events" + preview, timeout=REQUEST_TIMEOUT) as stream:
                state = json.loads(stream.readline().removeprefix(b"data: "))
                self.assertEqual((state["profile"], state["phase"]), (expected, "landing"))

        store.delete_profile(second["id"])
        for target in (test, f"?test=1&widget={widget}"):
            with self.assertRaises(HTTPError) as error:
                self.state(target)
            error.exception.close()
            self.assertEqual(error.exception.code, 404)
        self.runtime.set_preview(token, None, follow_test=True)
        self.assertIsNone(self.state(preview)["profile"])
        self.runtime.set_scenario(None)
        self.assertEqual(self.state()["profile"], first)
        self.assertEqual(self.state()["session_id"], SESSION_ID)

    def test_restart_reuses_exact_port_and_published_identifiers(self) -> None:
        """Verify persistent enablement and stable standalone sources.

        Returns:
            None: Asserts that a saved profile returns on the same addresses.
        """
        self.runtime.configure(True, self.port)
        widget = self.profile["widgets"][0]
        self.assertEqual(self.state(f"?widget={widget['id']}")["widget_id"], widget["id"])
        self.runtime.close()
        restarted = OverlayRuntime(self.root)
        self.addCleanup(restarted.close)
        restarted.restore()
        self.assertEqual(restarted.base_url, self.url)
        self.assertEqual(self.state(f"?widget={widget['id']}")["profile"]["id"], self.profile["id"])

    def test_port_conflict_preserves_saved_preferences(self) -> None:
        """Refuse an occupied exact port and retain the prior output.

        Returns:
            None: Asserts a failed rebind does not publish changed settings.
        """
        self.runtime.configure(True, self.port)
        with socket.socket() as reservation:
            reservation.bind((LOOPBACK, 0))
            reservation.listen()
            conflict = reservation.getsockname()[1]
            with self.assertRaises(OverlayPortError) as failure:
                self.runtime.configure(True, conflict)
            self.assertEqual(failure.exception.port, conflict)
        self.assertEqual(self.runtime.settings()["port"], self.port)
        self.assertEqual(self.state()["profile"]["id"], self.profile["id"])

    def test_draft_asset_withdrawal_while_the_test_listener_remains_open(self) -> None:
        """Confine a draft's portable raster to its active preview.

        Returns:
            None: Asserts revoked and publicly published asset states.
        """
        asset = self.root / "fixture-alpha.png"
        Image.new("RGBA", (12, 12), (32, 100, 120, 128)).save(asset)
        digest = self.runtime.store.add_asset(asset)
        widget = {**self.profile["widgets"][0], "kind": "image", "settings": {"asset": digest}}
        draft = {**self.profile, "widgets": [widget], "overrides": {}}
        self.runtime.set_scenario("preflight")
        preview = self.runtime.new_preview(draft)
        self.runtime.preview_url(preview)
        asset_url = f"{self.url}/assets/{digest}"
        with urlopen(asset_url, timeout=REQUEST_TIMEOUT) as image:
            self.assertEqual(image.headers["Content-Type"], "image/png")
        self.runtime.remove_preview(preview)
        with self.assertRaises(HTTPError) as error:
            urlopen(asset_url, timeout=REQUEST_TIMEOUT)
        error.exception.close()
        self.assertEqual(error.exception.code, 404)
        self.runtime.store.publish(self.profile["id"], draft)
        with urlopen(asset_url, timeout=REQUEST_TIMEOUT) as image:
            self.assertEqual(image.headers["Content-Type"], "image/png")
