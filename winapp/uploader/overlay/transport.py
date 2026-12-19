# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/transport.py
# Module Type: Local overlay HTTP transport
# Purpose: Deliver read-only transparent Browser Sources over IPv4 loopback.
# Responsibilities: Bound request admission, validate local origins and send
#   complete versioned snapshots over reconnectable event streams.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import http.client
import http.server
from datetime import datetime, timezone
import json
import logging
import re
import socket
import threading
import time
from typing import Callable
from urllib.parse import parse_qsl, urlsplit

from ..models import JsonValue

LOOPBACK = "127.0.0.1"
# Default shared address that remains unchanged across ordinary restarts.
# Type: int. Units: TCP port. Scope: one enabled profile store.
# Consumers: OverlayTransport and GUI. Rationale: OBS URLs stay reusable.
DEFAULT_PORT = 18765
# Reserve ordinary read capacity when all streaming connections are in use.
# Type: int. Units: sockets. Scope: one server.
# Consumers: _OverlayServer and _OverlayHandler.
# Rationale: support simultaneous sources and keep room for assets and health.
MAX_REQUESTS = 24
MAX_STREAMS = 16
# Avoid accumulating changes while a renderer is disconnected or slow.
# Type: float. Units: seconds. Scope: one stream.
# Consumers: _OverlayHandler._stream.
# Rationale: cap updates at 5 Hz while retaining timely configuration updates.
STREAM_TICK = 0.2
# Keep idle sockets observable to Chromium without periodic full snapshots.
# Type: float. Units: seconds. Scope: one stream.
# Consumers: _OverlayHandler._stream. Rationale: bound dead peer detection.
HEARTBEAT_SECONDS = 10.0
# Time for a local read or write before releasing its bounded socket slot.
# Type: float. Units: seconds. Scope: one socket operation.
# Consumers: _OverlayServer.get_request. Rationale: local assets fit this window.
SOCKET_TIMEOUT = 2.0
# Poll frequency for retiring the accept loop after stop.
# Type: float. Units: seconds. Scope: one listener.
# Consumers: OverlayTransport.start. Rationale: keep desktop exit responsive.
LISTENER_POLL_SECONDS = 0.05
# Bound selectors, serialized public state and packaged/raster asset responses.
# Type: int. Units: bytes. Scope: one admitted request or published state.
# Consumers: _OverlayHandler and _document.
# Rationale: place a ceiling on memory held by any client.
MAX_TARGET_BYTES = 512
MAX_STATE_BYTES = 2 * 1024 * 1024
MAX_ASSET_BYTES = 8 * 1024 * 1024

UUID_PATTERN = r"[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}"
TOKEN_PATTERN = r"[A-Za-z0-9_-]{22,64}"
ASSET_PATH = re.compile(r"/assets/[0-9a-f]{64}")
PAGE_SELECTOR = re.compile(
    rf"/(?P<output>overlay|test)/(?P<kind>profile|widget)/(?P<identifier>{UUID_PATTERN})"
    rf"|/preview/(?P<preview>{TOKEN_PATTERN})"
)
STATIC_PATHS = ("/overlay.css", "/overlay.js")
STATE_PATH = "/api/v1/state"
RENDERER_STATUS_PATH = "/api/v1/renderer-status"
# Type: int. Units: bytes. Scope: one renderer acknowledgement request.
# Consumers: _OverlayHandler.do_POST. Rationale: only a few counters are accepted.
MAX_RENDERER_STATUS_BYTES = 512
# Type: int. Units: widgets. Scope: each renderer visibility counter.
# Consumers: _OverlayHandler.do_POST. Rationale: bound diagnostic values for one canvas.
MAX_RENDERER_WIDGET_COUNT = 1024
# Type: float. Units: seconds. Scope: renderer acknowledgements per listener.
# Consumers: _OverlayServer.renderer_status. Rationale: bound diagnostic update rate across viewers.
RENDERER_STATUS_MIN_INTERVAL = 0.5
RENDERER_COUNTS = ("configured", "visible", "group_hidden", "phase_hidden", "hidden", "missing", "geometry")
POLICY = (
    "default-src 'none'; script-src 'self'; style-src 'self'; "
    "img-src 'self'; connect-src 'self'; object-src 'none'; "
    "base-uri 'none'; form-action 'none'; frame-ancestors 'none'"
)
Snapshot = Callable[[dict[str, str]], dict[str, JsonValue] | None]
Assets = Callable[[str], tuple[bytes, str] | None]


def page_selector(path: str) -> dict[str, str] | None:
    """Resolve an exact Browser Source or private preview path.

    Args:
        path (str): Loopback request path without query or fragment.
    Returns:
        dict[str, str] | None: State selector for a supported route, or None
            for an unknown path.
    """
    match = PAGE_SELECTOR.fullmatch(path)
    if match and match["preview"]:
        return {"preview": match["preview"]}
    if match:
        selector = {match["kind"]: match["identifier"]}
        if match["output"] == "test":
            selector["test"] = "1"
        return selector
    if path == "/test":
        return {"test": "1"}
    return {} if path == "/overlay" else None


def _document(state: dict[str, JsonValue]) -> bytes:
    """Encode a bounded versioned JSON response without nonfinite values.

    Args:
        state (dict[str, JsonValue]): Snapshot fields supplied by the owner.
    Returns:
        bytes: Complete UTF-8 response within the state size limit.
    Raises:
        ValueError: State contains nonfinite values or exceeds the size limit.
    """
    encoded = json.dumps(
        state, separators=(",", ":"), ensure_ascii=False, allow_nan=False,
    ).encode("utf-8")
    if len(encoded) > MAX_STATE_BYTES:
        raise ValueError("Overlay state exceeds its response limit.")
    return encoded


def _parse_selector(query: str) -> dict[str, str]:
    """Decode one composition selector with optional explicit test data.

    Args:
        query (str): Raw query from the state or events endpoint.
    Returns:
        dict[str, str]: Master, private preview, or published composition
            selection. A published selection can carry test=1.
    Raises:
        ValueError: Unknown, repeated or malformed selector.
    """
    if not query:
        return {}
    pairs = parse_qsl(
        query, strict_parsing=True, keep_blank_values=True, max_num_fields=2,
    )
    selector = dict(pairs)
    if len(selector) != len(pairs) or selector.get("test", "1") != "1":
        raise ValueError("Invalid overlay selector.")
    composition = [(kind, value) for kind, value in pairs if kind != "test"]
    if not composition:
        return selector
    if len(composition) == 1:
        kind, value = composition[0]
        if kind in {"profile", "widget"} and re.fullmatch(UUID_PATTERN, value):
            return selector
        if kind == "preview" and "test" not in selector and re.fullmatch(TOKEN_PATTERN, value):
            return selector
    raise ValueError("Invalid overlay selector.")


class _OverlayServer(http.server.ThreadingHTTPServer):
    """Own accepted sockets and reserve separate slots for long-lived streams."""

    allow_reuse_address = not hasattr(socket, "SO_EXCLUSIVEADDRUSE")
    daemon_threads = False
    request_queue_size = MAX_REQUESTS

    def __init__(self, port: int, snapshot: Snapshot, assets: Assets) -> None:
        """Bind one loopback-only server with read-only state and asset providers.

        Args:
            port (int): Requested TCP port, or zero in isolated tests.
            snapshot (Snapshot): Resolve validated selectors to public JSON.
            assets (Assets): Resolve allowlisted paths to bytes and MIME types.
        Returns:
            None: Immediately owns the configured port if available.
        """
        self.snapshot = snapshot
        self.assets = assets
        self.stopping = threading.Event()
        self.streams = threading.BoundedSemaphore(MAX_STREAMS)
        self._active: set[socket.socket] = set()
        self._active_lock = threading.Lock()
        self._diagnostic_lock = threading.Lock()
        self._renderer_at = 0.0
        self._diagnostic: dict[str, JsonValue] = {
            "clients": 0, "connections": 0, "deliveries": 0, "delivery_errors": 0,
            "last_delivery_utc": None, "renderer": None,
        }
        super().__init__((LOOPBACK, port), _OverlayHandler)
        port_suffix = "" if self.server_port == 80 else f":{self.server_port}"
        self.host_header = LOOPBACK + port_suffix
        self.origin = "http://" + self.host_header

    def observe(self, event: str) -> None:
        """Record read-only live transport activity without logging every frame.

        Args:
            event (str): Internal open, close, delivered or error identifier.
        Returns:
            None: Updates the in-memory counters for support export.
        """
        with self._diagnostic_lock:
            counter = {"open": "connections", "delivered": "deliveries", "error": "delivery_errors"}.get(event)
            if counter is not None:
                self._diagnostic[counter] = int(self._diagnostic[counter]) + 1
            if event in {"open", "close"}:
                self._diagnostic["clients"] = int(self._diagnostic["clients"]) + (1 if event == "open" else -1)
            elif event == "delivered":
                self._diagnostic["last_delivery_utc"] = datetime.now(timezone.utc).isoformat(timespec="seconds")

    def renderer_status(self, report: dict[str, JsonValue]) -> None:
        """Retain one validated renderer acknowledgement at a bounded rate.

        Args:
            report (dict[str, JsonValue]): Fixed render outcome, snapshot sequence and widget counts.
        Returns:
            None: Updates only local support metadata.
        """
        now = time.monotonic()
        with self._diagnostic_lock:
            if now - self._renderer_at >= RENDERER_STATUS_MIN_INTERVAL:
                self._renderer_at = now
                self._diagnostic["renderer"] = {
                    **report, "at_utc": datetime.now(timezone.utc).isoformat(timespec="seconds"),
                }

    def diagnostics(self) -> dict[str, JsonValue]:
        """Return a stable copy of bounded live delivery information.

        Returns:
            dict[str, JsonValue]: Listener counters and the latest verified renderer acknowledgement.
        """
        with self._diagnostic_lock:
            return dict(self._diagnostic)

    def server_bind(self) -> None:
        """Claim exclusive socket ownership on Windows before binding.

        Returns:
            None: Binds to the configured IPv4 loopback address.
        """
        if hasattr(socket, "SO_EXCLUSIVEADDRUSE"):
            self.socket.setsockopt(socket.SOL_SOCKET, socket.SO_EXCLUSIVEADDRUSE, 1)
        super().server_bind()

    def get_request(self) -> tuple[socket.socket, tuple[str, int]]:
        """Accept a local connection with bounded I/O.

        Returns:
            tuple[socket.socket, tuple[str, int]]: Socket and peer address.
        """
        peer, address = super().get_request()
        peer.settimeout(SOCKET_TIMEOUT)
        return peer, address

    def process_request(self, request: socket.socket, client_address: tuple[str, int]) -> None:
        """Admit one request if the bounded worker set has room.

        Args:
            request (socket.socket): Accepted client socket.
            client_address (tuple[str, int]): Client address and port.
        Returns:
            None: Starts a worker or closes an excess socket immediately.
        """
        with self._active_lock:
            if self.stopping.is_set() or len(self._active) >= MAX_REQUESTS:
                self.shutdown_request(request)
                return
            self._active.add(request)
        try:
            super().process_request(request, client_address)
        except BaseException:
            with self._active_lock:
                self._active.discard(request)
            raise

    def process_request_thread(
        self, request: socket.socket, client_address: tuple[str, int],
    ) -> None:
        """Release a worker slot on response completion or broken connection.

        Args:
            request (socket.socket): Accepted client socket.
            client_address (tuple[str, int]): Client address and port.
        Returns:
            None: Retires the socket even on request failure.
        """
        try:
            super().process_request_thread(request, client_address)
        finally:
            with self._active_lock:
                self._active.discard(request)

    def close_connections(self) -> None:
        """Wake handlers blocked on slow readers, headers or a streaming wait.

        Returns:
            None: All accepted sockets have been signaled to close.
        """
        self.stopping.set()
        with self._active_lock:
            for connection in self._active:
                try:
                    connection.shutdown(socket.SHUT_RDWR)
                except OSError:
                    pass

    def handle_error(self, request: socket.socket, client_address: tuple[str, int]) -> None:
        """Record unexpected handler errors without logging selectors or data.

        Args:
            request (socket.socket): Accepted client socket.
            client_address (tuple[str, int]): Client address and port.
        Returns:
            None: Leaves the error isolated to this connection.
        """
        logging.debug("Overlay HTTP connection could not be served.")


class _OverlayHandler(http.server.BaseHTTPRequestHandler):
    """Serve the closed set of overlay routes for a single connection."""

    server: _OverlayServer
    protocol_version = "HTTP/1.1"

    def log_message(self, format: str, *args: str | int) -> None:
        """Suppress per-request logging of local identities and capability URLs.

        Args:
            format (str): Message template from the standard HTTP handler.
            *args (str | int): Request summary and numeric status values.
        Returns:
            None: Access logs are suppressed.
        """

    def _headers(self, status: int, mime: str, size: int | None = None) -> None:
        """Write response headers shared by documents and event streams.

        Args:
            status (int): HTTP status code.
            mime (str): Response media type.
            size (int | None): Fixed response byte count, None for SSE.
        Returns:
            None: Writes headers and flushes the response preamble.
        """
        self.close_connection = True
        self.send_response(status)
        self.send_header("Content-Type", mime)
        self.send_header("Cache-Control", "no-store")
        self.send_header("Connection", "close")
        self.send_header("Content-Security-Policy", POLICY)
        self.send_header("Cross-Origin-Resource-Policy", "same-origin")
        self.send_header("Referrer-Policy", "no-referrer")
        self.send_header("X-Content-Type-Options", "nosniff")
        if size is not None:
            self.send_header("Content-Length", str(size))
        self.end_headers()

    def _reply(
        self, status: int, body: bytes = b"", mime: str = "application/json",
    ) -> None:
        """Send a fixed response and close the connection.

        Args:
            status (int): HTTP status code.
            body (bytes): Complete response body, empty for an error by default.
            mime (str): Response media type.
        Returns:
            None: Writes the response if the connection is still open.
        """
        try:
            self._headers(status, mime, len(body))
            if body:
                self.wfile.write(body)
        except OSError:
            pass

    def _reject_mutation(self) -> None:
        """Reject writes and CORS preflights without consuming request bodies.

        Returns:
            None: Sends a method error and closes the socket.
        """
        self._reply(405)

    do_PUT = do_PATCH = do_DELETE = do_OPTIONS = _reject_mutation

    def _authorized(self) -> bool:
        """Validate local routing and reject browser cross-site requests.

        Returns:
            bool: True when Host, Origin and fetch metadata admit this read.
        """
        return (
            self.headers.get_all("Host") == [self.server.host_header]
            and self.headers.get_all("Origin") in (None, [self.server.origin])
            and self.headers.get_all("Sec-Fetch-Site") in (
                None, ["none"], ["same-origin"],
            )
        )

    def do_POST(self) -> None:
        """Accept only the live renderer's same-origin bounded acknowledgement.

        Returns:
            None: Updates local statistics or rejects the request without changing output.
        """
        if self.path != RENDERER_STATUS_PATH:
            self._reject_mutation()
            return
        if (not self._authorized()
                or self.headers.get_all("Origin") != [self.server.origin]
                or self.headers.get_all("Sec-Fetch-Site") != ["same-origin"]):
            self._reply(403)
            return
        length = self.headers.get_all("Content-Length") or []
        if (len(length) != 1 or re.fullmatch(r"[0-9]{1,4}", length[0]) is None
                or not 0 < int(length[0]) <= MAX_RENDERER_STATUS_BYTES
                or self.headers.get_all("Content-Type") != ["application/json"]
                or self.headers.get("Transfer-Encoding") is not None
                or self.headers.get("Expect") is not None):
            self._reply(400)
            return
        try:
            report = json.loads(self.rfile.read(int(length[0])))
        except (OSError, ValueError, RecursionError):
            self._reply(400)
            return
        if (not isinstance(report, dict) or set(report) != {"result", "sequence", *RENDERER_COUNTS}
                or report["result"] not in ("rendered", "failed", "unavailable")
                or type(report["sequence"]) is not int or not 0 <= report["sequence"].bit_length() <= 53
                or report["sequence"] < 0
                or any(type(report[key]) is not int or not 0 <= report[key] <= MAX_RENDERER_WIDGET_COUNT
                       for key in RENDERER_COUNTS)
                or sum(report[key] for key in RENDERER_COUNTS[1:]) != report["configured"]):
            self._reply(400)
            return
        if self.server.snapshot({}) is None and report["result"] != "unavailable":
            self._reply(409)
            return
        self.server.renderer_status(report)
        self._reply(204)

    def do_GET(self) -> None:
        """Admit and serve one bounded, allowlisted read.

        Returns:
            None: Sends a document, starts an event stream or returns an error.
        """
        if not self._authorized():
            self._reply(403)
            return
        if (
            self.headers.get("Transfer-Encoding") is not None
            or self.headers.get_all("Content-Length") not in (None, ["0"])
            or self.headers.get("Expect") is not None
            or len(self.path) > MAX_TARGET_BYTES
            or not self.path.startswith("/")
        ):
            self._reply(400)
            return
        target = urlsplit(self.path)
        if target.netloc or target.fragment or target.scheme:
            self._reply(400)
            return
        path = target.path
        if path in {STATE_PATH, "/api/v1/events"}:
            self._serve_state(path, target.query)
        elif target.query:
            self._reply(404)
        elif path == "/health":
            self._reply(200, b'{"ok":true,"version":1}')
        elif path in STATIC_PATHS or ASSET_PATH.fullmatch(path):
            self._serve_asset(path)
        else:
            self._serve_page(path)

    def _serve_page(self, path: str) -> None:
        """Find a visible page and serve the packaged renderer shell.

        Args:
            path (str): Request path without a query string.
        Returns:
            None: Serves only a known available selector.
        """
        selector = page_selector(path)
        if selector is None or self.server.snapshot(selector) is None:
            self._reply(404)
            return
        self._serve_asset("/")

    def _serve_asset(self, path: str) -> None:
        """Send a packaged stylesheet, script, page or validated raster.

        Args:
            path (str): Path admitted by the route table.
        Returns:
            None: Sends assets only when the fixed owner provides them.
        """
        asset = self.server.assets(path)
        if asset is None or len(asset[0]) > MAX_ASSET_BYTES:
            self._reply(404)
            return
        self._reply(200, *asset)

    def _serve_state(self, path: str, query: str) -> None:
        """Return the current state or admit a long-lived stream.

        Args:
            path (str): Allowed JSON or SSE endpoint.
            query (str): Raw optional target selector.
        Returns:
            None: Sends a bounded document, stream or request error.
        """
        try:
            selector = _parse_selector(query)
        except ValueError:
            self._reply(400)
            return
        state = self.server.snapshot(selector)
        if state is None:
            self._reply(404)
            return
        try:
            body = _document(state)
        except (TypeError, ValueError):
            self._reply(503)
            return
        if path == STATE_PATH:
            self._reply(200, body)
        elif self.server.streams.acquire(blocking=False):
            live = "preview" not in selector and "test" not in selector
            if live:
                self.server.observe("open")
            try:
                self._stream(selector, body, live)
            finally:
                if live:
                    self.server.observe("close")
                self.server.streams.release()
        else:
            self._reply(503)

    def _stream(self, selector: dict[str, str], initial: bytes, live: bool) -> None:
        """Stream a full snapshot on connect and replace changes without queues.

        Args:
            selector (dict[str, str]): Validated master, profile, widget,
                preview or test selector owned by this connection.
            initial (bytes): Complete encoded snapshot at connection admission.
            live (bool): Whether the stream reports actual production delivery.
        Returns:
            None: Finishes on shutdown, stalled I/O or removal of the target.
        """
        previous = initial
        heartbeat_at = time.monotonic() + HEARTBEAT_SECONDS
        try:
            self._headers(200, "text/event-stream; charset=utf-8")
            self.wfile.write(b"data: " + initial + b"\n\n")
            if live:
                self.server.observe("delivered")
            while not self.server.stopping.wait(STREAM_TICK):
                state = self.server.snapshot(selector)
                if state is None:
                    self.wfile.write(b'data: null\n\n')
                    return
                current = _document(state)
                now = time.monotonic()
                if current != previous:
                    self.wfile.write(b"data: " + current + b"\n\n")
                    if live:
                        self.server.observe("delivered")
                    previous = current
                    heartbeat_at = now + HEARTBEAT_SECONDS
                elif now >= heartbeat_at:
                    self.wfile.write(b": heartbeat\n\n")
                    heartbeat_at = now + HEARTBEAT_SECONDS
        except (OSError, TypeError, ValueError):
            if live and not self.server.stopping.is_set():
                self.server.observe("error")


class OverlayTransport:
    """Own a restartable HTTP accept loop independently of WinApp and Qt."""

    def __init__(
        self, snapshot: Snapshot, assets: Assets, *, port: int = DEFAULT_PORT,
    ) -> None:
        """Keep providers and the exact requested port until admission.

        Args:
            snapshot (Snapshot): Resolve public JSON for a validated selector.
            assets (Assets): Resolve bytes and media type for an allowlisted path.
            port (int): Configured loopback port, or zero in isolated tests.
        Returns:
            None: Does not open sockets before start.
        """
        self._snapshot = snapshot
        self._assets = assets
        self._port = port
        self._server: _OverlayServer | None = None
        self._thread: threading.Thread | None = None
        self._lock = threading.Lock()

    def start(self) -> int:
        """Start the local listener and fail explicitly if its port is busy.

        Returns:
            int: Actual bound TCP port.
        Raises:
            OSError: The configured local port is unavailable.
        """
        with self._lock:
            if self._server is not None:
                return self._server.server_port
            server = _OverlayServer(self._port, self._snapshot, self._assets)
            thread = threading.Thread(
                target=server.serve_forever,
                kwargs={"poll_interval": LISTENER_POLL_SECONDS},
                name="FlightOverlayHTTP",
                daemon=True,
            )
            try:
                thread.start()
            except RuntimeError:
                server.server_close()
                raise
            self._server, self._thread = server, thread
            return server.server_port

    def serves_port(self, port: int) -> bool:
        """Check that this transport still owns a running loopback listener.

        Args:
            port (int): Exact port expected by the local source.
        Returns:
            bool: Whether this instance has a serving thread on that port.
        """
        with self._lock:
            return bool(
                self._server is not None and self._server.server_port == port
                and self._thread is not None and self._thread.is_alive()
                and not self._server.stopping.is_set()
            )

    def diagnostics(self) -> dict[str, JsonValue]:
        """Read current listener and client counters without a loopback request.

        Returns:
            dict[str, JsonValue]: Bounded live activity or empty state when stopped.
        """
        server = self._server
        return server.diagnostics() if server is not None else {}

    def read_response(self, port: int, path: str) -> tuple[int, str, bytes]:
        """Read a bounded response over the source's actual loopback route.

        Args:
            port (int): Exact port of the caller's configured source.
            path (str): Owned Browser Source, state or packaged asset route.
        Returns:
            tuple[int, str, bytes]: HTTP status, Content-Type and response bytes.
        Raises:
            OSError: This instance no longer serves the port or a read failed.
        """
        if not self.serves_port(port):
            raise OSError("Overlay listener unavailable.")
        connection = http.client.HTTPConnection(LOOPBACK, port, timeout=SOCKET_TIMEOUT)
        try:
            connection.request("GET", path)
            response = connection.getresponse()
            content = response.read(MAX_ASSET_BYTES + 1)
            return response.status, response.getheader("Content-Type", ""), content
        except http.client.HTTPException as error:
            raise OSError("Invalid overlay response.") from error
        finally:
            connection.close()

    def stop(self) -> None:
        """Close the listener and join handlers before returning.

        Returns:
            None: Releases the configured port and every accepted socket.
        """
        with self._lock:
            server, thread = self._server, self._thread
            if server is None or thread is None:
                return
            server.close_connections()
            server.shutdown()
            server.server_close()
            thread.join()
            self._server, self._thread = None, None
