# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_transport.py
# Module Type: Overlay integration tests
# Purpose: Exercise actual local HTTP sockets and reconnectable Browser Sources.
# Responsibilities: Verify read admission, bounded streams and shutdown.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import http.client
import json
import socket
import unittest

from uploader.models import JsonValue
from uploader.overlay.transport import LOOPBACK, MAX_STREAMS, OverlayTransport

# Bound fixture sockets so a stalled test fails without blocking discovery.
# Type: float. Units: seconds. Scope: one test client.
# Consumers: OverlayTransportTests. Rationale: local events should be prompt.
CLIENT_TIMEOUT = 4.0


def _assets(path: str) -> tuple[bytes, str] | None:
    """Supply only one packaged fixture page and script.

    Args:
        path (str): Asset path requested through allowlisted routing.
    Returns:
        tuple[bytes, str] | None: Document bytes and media type, or missing.
    """
    return {
        "/": (b"<main>Flight</main>", "text/html"),
        "/overlay.js": (b"document.title = 'Flight';", "text/javascript"),
    }.get(path)


class OverlayTransportTests(unittest.TestCase):
    """Cover update delivery, isolation and real socket release."""

    def setUp(self) -> None:
        """Start one server on an isolated loopback port.

        Returns:
            None: Registers deterministic transport cleanup.
        """
        self.revision = 1
        self.transport = OverlayTransport(self.snapshot, _assets, port=0)
        self.port = self.transport.start()
        self.addCleanup(self.transport.stop)

    def snapshot(self, selector: dict[str, str]) -> dict[str, JsonValue] | None:
        """Supply a mutable generation without retaining prior snapshots.

        Args:
            selector (dict[str, str]): Selection admitted by the HTTP route.
        Returns:
            dict[str, JsonValue] | None: Test revision or unavailable preview.
        """
        if "preview" in selector:
            return None
        return {"selector": selector, "revision": self.revision}

    def client(self) -> http.client.HTTPConnection:
        """Create a fixture connection with independent cleanup ownership.

        Returns:
            http.client.HTTPConnection: Local peer used for one request.
        """
        connection = http.client.HTTPConnection(
            LOOPBACK, self.port, timeout=CLIENT_TIMEOUT,
        )
        self.addCleanup(connection.close)
        return connection

    def request(
        self, path: str, headers: dict[str, str] | None = None, method: str = "GET",
    ) -> http.client.HTTPResponse:
        """Issue one actual read or rejected method against the fixture.

        Args:
            path (str): Absolute request path, with an optional query.
            headers (dict[str, str] | None): Override headers for an admission case.
            method (str): HTTP method, GET by default.
        Returns:
            http.client.HTTPResponse: Response whose body remains available.
        """
        connection = self.client()
        connection.request(method, path, headers=headers or {})
        response = connection.getresponse()
        self.addCleanup(response.close)
        return response

    def event(self, response: http.client.HTTPResponse) -> dict[str, JsonValue]:
        """Read one complete message from an established SSE connection.

        Args:
            response (http.client.HTTPResponse): Stream returned by the fixture.
        Returns:
            dict[str, JsonValue]: Decoded snapshot at one presentation revision.
        """
        line = response.readline()
        self.assertTrue(line.startswith(b"data: "), line)
        self.assertEqual(response.readline(), b"\n")
        return json.loads(line[len(b"data: "):])

    def test_connections_share_updates_and_reconnect_with_full_state(self) -> None:
        """Check immediate snapshots and subsequent updates across two sources.

        Returns:
            None: Asserts full resynchronization after reconnecting.
        """
        master = self.request("/api/v1/events")
        synthetic = self.request("/api/v1/events?test=1")
        self.assertEqual(self.event(master), {"selector": {}, "revision": 1})
        self.assertEqual(
            self.event(synthetic), {"selector": {"test": "1"}, "revision": 1},
        )
        self.revision = 2
        self.assertEqual(self.event(master)["revision"], 2)
        self.assertEqual(self.event(synthetic)["revision"], 2)
        master.close()
        self.revision = 3
        reconnected = self.request("/api/v1/events")
        self.assertEqual(self.event(reconnected), {"selector": {}, "revision": 3})

    def test_routes_protect_local_reads(self) -> None:
        """Check exact routes, private previews and the browser security policy.

        Returns:
            None: Asserts the admitted reads and rejected request cases.
        """
        root = self.request("/overlay")
        self.assertIn(b"Flight", root.read())
        self.assertIn("frame-ancestors 'none'", root.headers["Content-Security-Policy"])
        self.assertEqual(root.headers["Cross-Origin-Resource-Policy"], "same-origin")
        self.assertEqual(root.headers["Cache-Control"], "no-store")
        self.assertIsNone(root.headers.get("Access-Control-Allow-Origin"))
        identity = "30000000-0000-4000-8000-000000000001"
        token = "private_overlay_preview_fixture"
        for path, headers, method, status in (
            ("/health", {"Host": "outside.invalid"}, "GET", 403),
            ("/health", {"Origin": "https://outside.invalid"}, "GET", 403),
            ("/health", {"Sec-Fetch-Site": "cross-site"}, "GET", 403),
            ("/health", {"Content-Length": "broken"}, "GET", 400),
            ("/api/v1/state?test=1&test=1", {}, "GET", 400),
            (f"/api/v1/events?test=1&preview={token}", {}, "GET", 400),
            (f"/api/v1/state?test=1&profile={identity}&widget={identity}", {}, "GET", 400),
            (f"/api/v1/state?test=0&profile={identity}", {}, "GET", 400),
            ("/api/v1/state?profile=invalid", {}, "GET", 400),
            (f"/test/profile/{identity}", {"Sec-Fetch-Site": "cross-site"}, "GET", 403),
            (f"/overlay/profile/{identity}?test=1", {}, "GET", 404),
            ("/preview/" + "a" * 24, {}, "GET", 404),
            ("/assets/../overlay.js", {}, "GET", 404),
            ("/%2e%2e/overlay.js", {}, "GET", 404),
            ("/overlay.js", {}, "POST", 405),
            ("/api/v1/state", {}, "OPTIONS", 405),
        ):
            with self.subTest(path=path, headers=headers, method=method):
                response = self.request(path, headers, method)
                self.assertEqual(response.status, status)
                response.read()

    def test_stream_slots_leave_health_capacity(self) -> None:
        """Fill the stream capacity while ordinary reads remain available.

        Returns:
            None: Asserts that excess streams are refused.
        """
        for _ in range(MAX_STREAMS):
            self.assertEqual(self.request("/api/v1/events").status, 200)
        self.assertEqual(self.request("/api/v1/events").status, 503)
        self.assertEqual(self.request("/health").status, 200)

    def test_shutdown_interrupts_streams_and_releases_port(self) -> None:
        """Stop with a stalled request and live stream still attached.

        Returns:
            None: Asserts port conflict diagnostics and exact port reuse.
        """
        stream = self.request("/api/v1/events")
        self.event(stream)
        with socket.create_connection((LOOPBACK, self.port), CLIENT_TIMEOUT) as partial:
            partial.sendall(b"GET /health HTTP/1.1\r\n")
            occupied = OverlayTransport(self.snapshot, _assets, port=self.port)
            with self.assertRaises(OSError):
                occupied.start()
            self.transport.stop()
        self.assertEqual(stream.read(), b"")
        occupied.start()
        self.addCleanup(occupied.stop)
        self.assertEqual(self.request("/health").status, 200)
