# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_flight_simbrief.py
# Module Type: Flight Dispatch Regression Tests
# Purpose: Verify optional dispatch evidence and offline map behavior.
# Responsibilities:
#   - Cover identity classification, archived imports and session isolation.
#   - Exercise map projection, bounded tile reads, offline rendering and AIRAC
#     cache identity.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Portable dispatch tests without a SimBrief account or live tile service."""

from contextlib import closing
from datetime import datetime, timezone
import io
import json
import sqlite3
import tempfile
import unittest
from dataclasses import replace
from email.message import Message
from email.utils import formatdate
from pathlib import Path
from types import TracebackType
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlparse
from urllib.request import Request
from unittest.mock import MagicMock, patch

from PIL import Image

from uploader.flight_maps import (
    MAP_SIZE, MAP_DPI, TILE_TIMEOUT_SECONDS, map_viewport, print_size, project,
    render_map,
)
from uploader.flight_navdata import remember_plan
from uploader.flight_dispatch_owner import (
    SavedDispatchTarget, capture_saved_dispatch_target, persist_saved_dispatch,
)
from uploader.flight_jobs import SessionPlan, WorkspaceLease
from uploader.flight_simbrief import (
    FETCH_RETRY_DELAY_SECONDS, FETCH_TIMEOUT, DispatchPlan, DispatchPoint,
    fetch_dispatch, identity_query, import_dispatch, load_dispatch, parse_dispatch,
)
from uploader.linking.core import (
    UPLOAD_RETRY_AFTER_MAX_SECONDS, validated_retry_after,
)
from uploader.retry_timing import RETRY_JITTER_FRACTION
from uploader.state_store import atomic_write_json


class FlightDispatchTests(unittest.TestCase):
    """Keep planned values optional, recoverable and separate from telemetry."""

    def plan(self) -> DispatchPlan:
        """Build explicit dispatch evidence for one short European route.

        Returns:
            DispatchPlan: LKPR to EDDF with a planned zero passenger quantity.
        """
        return parse_dispatch({
            "origin": {"icao_code": "LKPR", "pos_lat": "50.1", "pos_long": "14.2"},
            "destination": {"icao_code": "EDDF", "pos_lat": "50.0", "pos_long": "8.5"},
            "general": {"route": "DCT TEST DCT", "units": "kgs"},
            "weights": {"pax_count": "0"}, "params": {"airac": "2610"},
            "navlog": {"fix": {"ident": "TEST", "pos_lat": "50.0", "pos_long": "12.0"}},
        })

    def _saved_session(self, root: Path, *, recording_ended: bool = True) -> Path:
        """Create one stopped fixture with its normal completion plan.

        Args:
            root (Path): Temporary parent for one flights workspace.
            recording_ended (bool): Whether the source session is closed.
        Returns:
            Path: Exact saved-flight directory accepted by the owner service.
        """
        workspace = root / 'flights'
        session = workspace / 'fixture-flight'
        session.mkdir(parents=True)
        atomic_write_json(session / 'session.json', {
            'recording_ended': recording_ended,
        })
        SessionPlan(
            directory=session, binding='a' * 64, languages=('en',),
            reports_enabled=True,
        ).save()
        return session

    def test_saved_dispatch_persists_only_after_stopped_target_recheck(self) -> None:
        """Commit a fetched plan to its pinned stopped session and identity.

        Returns:
            None: Existing plan replacement is atomic and provider identity is trimmed.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary)
            session = self._saved_session(profile)
            prior = self.plan()
            prior.save(session)
            lease = WorkspaceLease(profile / 'flights')
            try:
                target = capture_saved_dispatch_target(
                    profile / 'flights', lease, session, None, False,
                )
                replacement = self.plan()
                replacement.destination = 'EDDM'
                alternate = profile / 'same-workspace'
                alternate.mkdir()
                persist_saved_dispatch(
                    alternate / '..' / 'flights', lease, target, '  test.pilot  ',
                    replacement, None, False,
                )
                saved = load_dispatch(session)
                self.assertIsNotNone(saved)
                self.assertEqual('EDDM', saved.destination)
                self.assertEqual(
                    'test.pilot',
                    json.loads((profile / 'flights' / 'simbrief-account.json').read_text())['identity'],
                )
            finally:
                lease.release()

    def test_saved_dispatch_rejects_active_or_open_targets_before_writes(self) -> None:
        """Keep SimBrief persistence behind the stopped-session/finalizer fence.

        Returns:
            None: Active work, finalization and open recordings leave no plan files.
        """
        for active, finalizer, recording_ended in (
            (Path('active-session'), False, True),
            (None, True, True),
            (None, False, False),
        ):
            with self.subTest(active=active, finalizer=finalizer, ended=recording_ended):
                with tempfile.TemporaryDirectory() as temporary:
                    profile = Path(temporary)
                    session = self._saved_session(profile, recording_ended=recording_ended)
                    lease = WorkspaceLease(profile / 'flights')
                    try:
                        with self.assertRaises((RuntimeError, ValueError)):
                            capture_saved_dispatch_target(
                                profile / 'flights', lease, session, active, finalizer,
                            )
                        self.assertFalse((session / 'simbrief.json').exists())
                        self.assertFalse((profile / 'flights' / 'simbrief-account.json').exists())
                    finally:
                        lease.release()

    def test_saved_dispatch_rejects_replaced_session_identity(self) -> None:
        """Do not attach a provider response after its selected folder is replaced.

        Returns:
            None: A same-name replacement cannot receive the original fetch result.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary)
            session = self._saved_session(profile)
            lease = WorkspaceLease(profile / 'flights')
            try:
                target = capture_saved_dispatch_target(
                    profile / 'flights', lease, session, None, False,
                )
                replacement = SavedDispatchTarget(
                    target.directory, target.device, target.inode + 1,
                )
                with patch(
                    'uploader.flight_dispatch_owner.capture_saved_dispatch_target',
                    return_value=replacement,
                ), self.assertRaises(ValueError):
                    persist_saved_dispatch(
                        profile / 'flights', lease, target, 'test.pilot',
                        self.plan(), None, False,
                    )
                self.assertFalse((profile / 'flights' / 'simbrief-account.json').exists())
            finally:
                lease.release()

    def test_identity_query_is_one_encoded_provider_selector(self) -> None:
        """Distinguish numeric IDs and usernames while rejecting URL injection.

        Returns:
            None: IDs, usernames and malformed identities retain strict semantics.
        """
        self.assertEqual(identity_query(" 12345 "), {"userid": "12345", "json": "1"})
        self.assertEqual(identity_query("pilot.name"), {"username": "pilot.name", "json": "1"})
        for value in ("", "pilot&userid=2", "https://example.test", "１２３"):
            with self.assertRaises(ValueError):
                identity_query(value)

    def test_extended_dispatch_keeps_flight_identity_and_timed_profile_values(self) -> None:
        """Normalize OFP identity/loading plus measured-unit navlog plan fields.

        Returns:
            None: Leading zeroes, original mass units, zero counts and timed
                altitude/fuel evidence survive save/reload and legacy defaults.
        """
        plan = parse_dispatch({
            "origin": {"icao_code": "LKPR", "pos_lat": "50", "pos_long": "14"},
            "destination": {"icao_code": "EDDF", "pos_lat": "50", "pos_long": "8"},
            "general": {"iata_airline": "CY", "flight_number": "0734", "initial_altitude": "35000"},
            "weights": {"pax_count": "0", "cargo": "1200", "payload": "16000"},
            "params": {"units": "lbs"},
            "alternate": {"0": {"icao_code": "EDDL"}},
            "times": {"est_time_enroute": "3600", "sched_out": "1792300000"},
            "navlog": {"fix": {"ident": "TEST", "pos_lat": "50", "pos_long": "12",
                "time_total": "00:10:00", "altitude_feet": "30000", "fuel_plan_onboard": "16000"}},
        })
        self.assertEqual("CY0734", plan.flight_number)
        self.assertEqual("0", plan.passengers)
        self.assertEqual("lbs", plan.units)
        self.assertEqual("EDDL", plan.alternate)
        self.assertEqual((600.0, 30000.0, 16000.0), (
            plan.points[1].elapsed_seconds, plan.points[1].altitude_ft,
            plan.points[1].fuel_onboard,
        ))
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            plan.save(root)
            self.assertEqual(plan, load_dispatch(root))
            old = json.loads((root / "simbrief.json").read_text(encoding="utf-8"))
            del old["flight_number"]
            for point in old["points"]:
                point.pop("elapsed_seconds")
                point.pop("altitude_ft")
                point.pop("fuel_onboard")
            (root / "simbrief.json").write_text(json.dumps(old), encoding="utf-8")
            recovered = load_dispatch(root)
            self.assertIsNotNone(recovered)
            self.assertEqual("", recovered.flight_number)
            self.assertIsNone(recovered.points[1].elapsed_seconds)

    def test_comparison_fields_survive_provider_normalization(self) -> None:
        """Retain optional speed/wind/reference fields without altering old plans.

        Returns:
            None: OFP schedule, stage, wind, TAS and ground-distance provenance
                normalize independently; absent fields keep additive defaults.
        """
        plan = parse_dispatch({
            "origin": {"icao_code": "AAAA", "pos_lat": 0, "pos_long": 0,
                       "trans_alt": "6000"},
            "destination": {"icao_code": "BBBB", "pos_lat": 1, "pos_long": 1,
                            "trans_alt": "5000"},
            "params": {"units": "kgs"},
            "general": {"route_distance": "80", "cruise_tas": "420"},
            "times": {"sched_off": "1792900000", "taxi_out": "600"},
            "navlog": {"fix": {"ident": "TEST", "pos_lat": 0.5,
                "pos_long": 0.5, "true_airspeed": "420", "groundspeed": "400",
                "wind_dir": "270", "wind_spd": "30", "stage": "CRZ"}},
        })
        point = plan.points[1]
        self.assertEqual((420, 400, 270, 30, "CRZ"), (
            point.true_airspeed_kt, point.ground_speed_kt,
            point.wind_direction_deg, point.wind_speed_kt, point.stage,
        ))
        self.assertEqual("6000", plan.transition_altitude_ft)
        self.assertEqual("5000", plan.arrival_transition_altitude_ft)
        self.assertEqual("route", plan.distance_source)
        self.assertEqual("600", plan.taxi_out_seconds)
        self.assertTrue(plan.scheduled_takeoff_utc.endswith("+00:00"))

    def test_map_print_size_has_native_pixels_and_density_metadata(self) -> None:
        """Create a ten-by-five-inch map directly at the requested print density.

        Returns:
            None: PNG carries 3000 by 1500 native pixels and 300-dpi metadata;
                no preview resize or external tile request occurs.
        """
        size = print_size(720, 360)  # PDF points: ten by five physical inches.
        self.assertEqual((3000, 1500), size)
        raw = render_map([(50, 14), (49, 12)], None, size=size, draw_track=False)
        with Image.open(io.BytesIO(raw)) as image:
            self.assertEqual(size, image.size)
            self.assertAlmostEqual(MAP_DPI, image.info["dpi"][0], delta=0.1)

    def test_route_fit_fills_both_print_viewports(self) -> None:
        """Fit short, long and dateline routes independently of print density.

        Returns:
            None: Full routes stay centered within margins and occupy eighty
                percent of at least one axis in preview and print canvases.
        """
        # Geographic vectors cover Japan, intercontinental and dateline flights.
        for points in (
            [(34.8, 135.4), (35.55, 139.78)],
            [(50.1, 14.2), (35.55, 139.78)],
            [(50.0, 179.0), None, (50.0, -179.0)],
        ):
            for size in (MAP_SIZE, print_size(720, 300)):
                viewport = map_viewport(points, size)
                self.assertIsNotNone(viewport)
                xs = [(p[0] * viewport.world - viewport.left) / size[0]
                      for p in viewport.points if p is not None]
                ys = [(p[1] * viewport.world - viewport.top) / size[1]
                      for p in viewport.points if p is not None]
                self.assertAlmostEqual(0.8, max(max(xs) - min(xs), max(ys) - min(ys)))
                self.assertAlmostEqual(1.0, min(xs) + max(xs))
                self.assertAlmostEqual(1.0, min(ys) + max(ys))
                self.assertGreaterEqual(min(xs + ys), 0.1 - 1e-9)
                self.assertLessEqual(max(xs + ys), 0.9 + 1e-9)

    def test_map_tile_body_deadline_rejects_late_partial_response(self) -> None:
        """Reject and avoid caching a multipart tile arriving past its deadline.

        Returns:
            None: A late body leaves a printable offline map and no partial tile
                cache entry, with no external provider traffic.
        """
        clock = [0.0]

        class SlowTileResponse(io.BytesIO):
            """Supply two response fragments with the second arriving too late."""

            def __init__(self, current_clock: list[float]) -> None:
                """Initialize a small body and the fixture's monotonic clock.

                Args:
                    current_clock (list[float]): Mutable single-value time source.

                Returns:
                    None: The response can simulate a late body fragment.
                """
                super().__init__(b'partial tile body')
                self.current_clock = current_clock
                self.read_calls = 0

            def read1(self, size: int = -1) -> bytes:
                """Return a short fragment and advance fake response time.

                Args:
                    size (int): Maximum bytes requested by the production reader.

                Returns:
                    bytes: At most two fixture bytes from the current body.
                """
                self.read_calls += 1
                chunk = super().read1(min(size, 2))
                self.current_clock[0] = (
                    TILE_TIMEOUT_SECONDS / 2
                    if self.read_calls == 1 else TILE_TIMEOUT_SECONDS + 1
                )
                return chunk

        response = SlowTileResponse(clock)

        def open_tile(_request: Request, *, timeout: float) -> SlowTileResponse:
            """Return the controlled response without creating network traffic.

            Args:
                _request (Request): Production tile request, ignored by fixture.
                timeout (float): Inactivity timeout passed by the map renderer.

            Returns:
                SlowTileResponse: Two-fragment controlled response.
            """
            self.assertLessEqual(timeout, TILE_TIMEOUT_SECONDS)
            return response

        with tempfile.TemporaryDirectory() as temporary, patch(
            'uploader.flight_maps.urlopen', side_effect=open_tile,
        ) as transport, patch(
            'uploader.flight_maps.time.monotonic',
            side_effect=lambda: clock[0],
        ):
            raw = render_map(
                [(0, 0)], Path(temporary), size=(100, 100), draw_track=False,
            )
            self.assertEqual(1, transport.call_count)
            self.assertEqual(2, response.read_calls)
            self.assertTrue(response.closed)
            self.assertEqual([], list(Path(temporary).glob('*.png')))
            self.assertIsNotNone(raw)
            with Image.open(io.BytesIO(raw)) as image:
                self.assertEqual((100, 100), image.size)
                self.assertEqual('unavailable', image.info['tile_status'])

    def test_snapshots_are_optional_and_session_scoped(self) -> None:
        """Attach one plan without manufacturing data for another recording.

        Returns:
            None: Save/reload preserves zero passengers and exact route coordinates.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            self.assertIsNone(load_dispatch(root))
            plan = self.plan()
            plan.save(root / "first")
            self.assertEqual(load_dispatch(root / "first"), plan)
            self.assertIsNone(load_dispatch(root / "second"))
            self.assertEqual(plan.passengers, "0")
            self.assertEqual([p.ident for p in plan.points], ["LKPR", "TEST", "EDDF"])

    def test_archived_xml_and_json_share_normalization(self) -> None:
        """Load historic machine-readable OFPs without querying latest flight.

        Returns:
            None: Both formats preserve airport identities; DTD input is rejected.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            path = root / "ofp.xml"
            path.write_text("<OFP><origin><icao_code>LKPR</icao_code></origin>"
                "<destination><icao_code>EDDF</icao_code></destination></OFP>", encoding="utf-8")
            self.assertEqual(import_dispatch(path).origin, "LKPR")
            path.write_text('<!DOCTYPE OFP [<!ENTITY x "bad">]><OFP/>', encoding="utf-8")
            with self.assertRaises(ValueError):
                import_dispatch(path)
            path = root / "ofp.json"
            path.write_text(json.dumps({"origin": {"icao_code": "LKPR"},
                "destination": {"icao_code": "EDDF"}}), encoding="utf-8")
            self.assertEqual(import_dispatch(path).destination, "EDDF")

    def test_provider_error_does_not_become_a_plan(self) -> None:
        """Reject a successful HTTP transport carrying an OFP error object.

        Returns:
            None: Missing airport identity cannot be persisted as success.
        """
        with patch("uploader.flight_simbrief.urlopen") as transport:
            transport.return_value.__enter__.return_value.read.side_effect = [
                b'{"fetch":{"status":"Error"}}', b"",
            ]
            with self.assertRaises(ValueError):
                fetch_dispatch("12345")
            transport.assert_called_once()

    def test_simbrief_total_deadline_stops_a_slow_drip(self) -> None:
        """Stop a body that makes progress but exceeds the shared wall deadline.

        Returns:
            None: One partial body is abandoned without extending the fetch.
        """
        clock = [0.0]

        def advance_clock() -> float:
            """Advance six seconds at each deadline observation.

            Returns:
                float: Monotonic time for the current transport check.
            """
            current = clock[0]
            clock[0] += 6.0
            return current

        with patch("uploader.flight_simbrief.urlopen") as transport, \
                patch("uploader.flight_simbrief.time.monotonic", side_effect=advance_clock), \
                patch("uploader.flight_simbrief.time.sleep") as sleep:
            transport.return_value.__enter__.return_value.read.side_effect = [
                b"partial", b"more",
            ]
            with self.assertRaises(TimeoutError):
                fetch_dispatch("12345")
        transport.assert_called_once()
        sleep.assert_not_called()

    def test_simbrief_nontransient_http_error_is_not_retried(self) -> None:
        """Keep client and provider errors terminal without replaying the GET.

        Returns:
            None: HTTP 404 is surfaced after one identity lookup attempt.
        """
        failure = HTTPError(
            "https://www.simbrief.com/api/xml.fetcher.php", 404,
            "Not Found", Message(), io.BytesIO(b"not found"),
        )
        with patch(
            "uploader.flight_simbrief.urlopen", side_effect=failure,
        ) as transport:
            with self.assertRaises(HTTPError):
                fetch_dispatch("12345")
        transport.assert_called_once()

    def test_simbrief_retries_one_transient_get_within_shared_deadline(self) -> None:
        """Retry one transient provider status using its bounded server delay.

        Returns:
            None: Delta, HTTP-date and fallback delays replay the same valid GET.
        """
        payload = json.dumps({
            "origin": {"icao_code": "LKPR", "pos_lat": "50", "pos_long": "14"},
            "destination": {"icao_code": "EDDF", "pos_lat": "50", "pos_long": "8"},
        }).encode("utf-8")
        retry_date_now = datetime(2030, 1, 1, tzinfo=timezone.utc).timestamp()
        retry_date = formatdate(retry_date_now + 7, usegmt=True)
        cases = (
            (503, "1", 1.0), (429, retry_date, 7.0), (429, "0", 0.0),
            (502, "invalid date", 1.0),
        )

        class FakeResponse:
            """Stream one valid provider object to the bounded reader."""

            def __init__(self) -> None:
                """Prepare one complete fixture body and EOF marker.

                Returns:
                    None: Initializes the ordered fixture response chunks.
                """
                self._chunks = iter((payload, b""))

            def __enter__(self) -> "FakeResponse":
                """Return this response stream to fetch_dispatch.

                Returns:
                    FakeResponse: This same context-managed fixture response.
                """
                return self

            def __exit__(
                self, _exc_type: type[BaseException] | None,
                _exception: BaseException | None,
                _traceback: TracebackType | None,
            ) -> None:
                """Finish the synthetic response context.

                Args:
                    _exc_type (type[BaseException] | None): Body exception type.
                    _exception (BaseException | None): Body exception if raised.
                    _traceback (TracebackType | None): Original body traceback.

                Returns:
                    None: Allows any body exception to propagate.
                """

            def read(self, size: int) -> bytes:
                """Return one bounded body chunk.

                Args:
                    size (int): Maximum bytes requested by the client.

                Returns:
                    bytes: The next fixture response segment.
                """
                return next(self._chunks)[:size]

        self.assertIsNone(validated_retry_after(["0"]))
        self.assertEqual(0, validated_retry_after(["0"], allow_zero=True))
        for status, retry_after, expected_delay in cases:
            with self.subTest(status=status, retry_after=retry_after):
                headers = Message()
                headers.add_header("Retry-After", retry_after)
                failure = HTTPError(
                    "https://www.simbrief.com/api/xml.fetcher.php", status,
                    "Transient", headers, io.BytesIO(b"temporary"),
                )
                with patch(
                    "uploader.flight_simbrief.urlopen",
                    side_effect=(failure, FakeResponse()),
                ) as transport, \
                        patch("uploader.flight_simbrief.time.sleep") as sleep, \
                        patch(
                            "uploader.flight_simbrief.time.time",
                            return_value=retry_date_now,
                        ):
                    plan = fetch_dispatch("12345", retry_jitter_sample=lambda: 0.0)
                self.assertEqual("LKPR", plan.origin)
                self.assertEqual(2, transport.call_count)
                sleep.assert_called_once_with(expected_delay)
                sent_urls = [
                    call.args[0].full_url for call in transport.call_args_list
                ]
                self.assertEqual(1, len(set(sent_urls)))
                self.assertEqual(
                    {"userid": ["12345"], "json": ["1"]},
                    parse_qs(urlparse(sent_urls[0]).query),
                )

    def test_simbrief_retry_jitter_respects_floor_and_shared_deadline(self) -> None:
        """Spread fallback retries while retaining server floor and budget.

        Returns:
            None: Both deterministic samples stay within the invocation budget;
                Retry-After remains a floor and explicit zero remains immediate.
        """
        payload = json.dumps({
            "origin": {"icao_code": "LKPR"},
            "destination": {"icao_code": "EDDF"},
        }).encode("utf-8")
        maximum_sample_delay = (
            FETCH_RETRY_DELAY_SECONDS * (1.0 + RETRY_JITTER_FRACTION)
        )
        scenarios = (
            (None, 0.0, FETCH_RETRY_DELAY_SECONDS),
            (None, 1.0, maximum_sample_delay),
            (7, 1.0, 7.0),
            (0, 1.0, 0.0),
        )
        for retry_after, sample, expected_delay in scenarios:
            with self.subTest(retry_after=retry_after, sample=sample):
                clock = [0.0]
                headers = Message()
                if retry_after is not None:
                    headers.add_header("Retry-After", str(retry_after))
                failure = HTTPError(
                    "https://www.simbrief.com/api/xml.fetcher.php", 503,
                    "Unavailable", headers, io.BytesIO(b"temporary"),
                )
                response = MagicMock()
                response.__enter__.return_value = response
                response.read.side_effect = [payload, b""]

                def advance_sleep(delay: float) -> None:
                    """Advance the shared virtual clock by one scheduled wait.

                    Args:
                        delay (float): Simulated retry delay in seconds.
                    Returns:
                        None: Advances only the virtual monotonic clock.
                    """
                    clock[0] += delay

                with patch(
                    "uploader.flight_simbrief.urlopen",
                    side_effect=(failure, response),
                ) as transport, patch(
                    "uploader.flight_simbrief.time.monotonic",
                    side_effect=lambda: clock[0],
                ), patch(
                    "uploader.flight_simbrief.time.sleep",
                    side_effect=advance_sleep,
                ) as sleep:
                    plan = fetch_dispatch(
                        "12345", retry_jitter_sample=lambda: sample,
                    )

                self.assertEqual("LKPR", plan.origin)
                self.assertEqual(2, transport.call_count)
                sleep.assert_called_once_with(expected_delay)
                self.assertEqual(expected_delay, clock[0])
                self.assertLess(clock[0], FETCH_TIMEOUT)

    def test_simbrief_long_retry_after_does_not_bypass_fetch_deadline(self) -> None:
        """Do not retry when a valid server delay exceeds remaining time.

        Returns:
            None: Even a delay above Gallery's hint limit suppresses replay.
        """
        retry_hints = (
            str(FETCH_TIMEOUT + 1),
            str(UPLOAD_RETRY_AFTER_MAX_SECONDS + 1),
        )
        for retry_after in retry_hints:
            with self.subTest(retry_after=retry_after):
                headers = Message()
                headers.add_header("Retry-After", retry_after)
                failure = HTTPError(
                    "https://www.simbrief.com/api/xml.fetcher.php", 503,
                    "Unavailable", headers, io.BytesIO(b"temporary"),
                )
                with patch(
                    "uploader.flight_simbrief.urlopen", side_effect=failure,
                ) as transport, patch(
                    "uploader.flight_simbrief.time.sleep",
                ) as sleep:
                    with self.assertRaises(HTTPError):
                        fetch_dispatch("12345")
                transport.assert_called_once()
                sleep.assert_not_called()

    def test_simbrief_oversized_body_is_terminal_without_retry(self) -> None:
        """Reject an oversized OFP without replaying a content-policy failure.

        Returns:
            None: The original request ends after the first over-limit body.
        """
        with patch("uploader.flight_simbrief.urlopen") as transport:
            transport.return_value.__enter__.return_value.read.side_effect = [
                b"x" * 5,
            ]
            with patch("uploader.flight_simbrief.OFP_MAX_BYTES", 4):
                with self.assertRaisesRegex(ValueError, "too large"):
                    fetch_dispatch("12345")
            self.assertEqual(1, transport.call_count)

    def test_airac_cache_preserves_ambiguous_coordinates(self) -> None:
        """Keep same-name evidence distinct across cycles and locations.

        Returns:
            None: Navigation cache retains all three explicit coordinate variants.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            plan = replace(self.plan(), points=[DispatchPoint("TEST", 50, 12)])
            remember_plan(root, plan)
            remember_plan(root, replace(plan, airac="2611"))
            remember_plan(root, replace(plan, points=[DispatchPoint("TEST", 51, 13)]))
            with closing(sqlite3.connect(root / "navdata.sqlite")) as database:
                self.assertEqual(database.execute("SELECT COUNT(*) FROM fixes").fetchone()[0], 3)

    def test_offline_dateline_map_remains_printable(self) -> None:
        """Retain route graphics without tiles and wrap the international dateline.

        Returns:
            None: Real PNG has expected dimensions and bounded tile requests.
        """
        with tempfile.TemporaryDirectory() as temporary, patch(
            "uploader.flight_maps.urlopen", side_effect=OSError("offline")
        ) as transport:
            raw = render_map([(50, 179), None, (50, -179)], Path(temporary))
            self.assertIsNotNone(raw)
            with Image.open(io.BytesIO(raw)) as image:
                self.assertEqual(image.size, MAP_SIZE)
            # The overview viewport is three by two tiles plus edge overlap.
            self.assertLessEqual(transport.call_count, 12)
            self.assertIsNone(render_map([None], Path(temporary)))
            self.assertAlmostEqual(project(0, 0)[0], .5)
            self.assertAlmostEqual(project(0, 0)[1], .5)
