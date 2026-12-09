# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_support_report.py
# Module Type: Regression Test
# Purpose: Protect offline support report completeness and privacy filtering.
# Responsibilities:
#   - Verify bounded log-tail reading and explicit missing/error statuses.
#   - Verify credentials, URL tokens, coordinates and identity redaction.
#   - Verify Watcher and updater histories are bounded and privacy-safe.
#   - Verify report saving preserves the requested text.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise support report creation with temporary local logs only."""

import json
import sys
import tempfile
import threading
import unittest
from datetime import datetime, timezone
from pathlib import Path
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.support_report import (
    SUPPORT_LOG_TAIL_MAX_BYTES,
    SUPPORT_REPORT_MAX_CHARS,
    build_support_report,
    format_live_support_snapshot,
    format_support_incidents,
    format_utc_preference_support,
    save_support_report,
)
from uploader.update_incidents import (
    read_setup_refusal,
    record_update_incident,
)
import uploader.diagnostics as diagnostics
from uploader.diagnostics import (
    capture_watch_incident,
    update_watch_incident_result,
    watch_incident_history,
    WATCH_INCIDENT_MEMORY_LIMIT,
)
from uploader.watcher.health import (
    WatchHealthFacts,
    WatchHealthLeaseFact,
    project_watch_health,
)
from uploader.watcher.utc_preference import UtcPreference, _write_preference


class SupportReportTests(unittest.TestCase):
    """Check complete reports retain useful facts without private values."""

    def test_report_is_complete_redacted_and_allowlisted(self) -> None:
        """Retain current details while filtering unsafe metadata and URLs.

        Returns:
            None: The report contains useful facts and no fixture secrets.
        """
        with tempfile.TemporaryDirectory() as directory:
            log_path = Path(directory) / "app.log"
            log_path.write_text(
                "phase=upload Authorization: Bearer top-secret\n"
                "Cookie: session=private-cookie\n"
                "url=https://user:pass@example.test/api?token=private#frag\n"
                "host=fixture-host user=alice@example.test "
                "C:\\Users\\alice\\Pictures\\secret.jpg\n"
                "latitude=50.1 longitude=14.4\n"
                "lat=50.1 lon=14.4 alt=1250\n"
                "coordinates=[48.1,16.6] position=(47.6,15.2) "
                "gps=[49.1,17.2\n"
                "position=(46.2,14.3\n"
                '{"token": "json-secret", "latitude": 12}\n',
                encoding="utf-8",
            )
            report = build_support_report(
                "current phase=finish count=42 "
                "coordinates=48.1,16.6 position=47.6,15.2\n"
                "gps=+4.81e1,-1.66e1\n"
                "request https://example.test/path?key=secret",
                {
                    "scan_interval_seconds": 30.5, "stable_seconds": 1.25,
                    "ai_vision_backend": float("inf"),
                    "password": "never-allowed",
                },
                {"app_version": "1.2.3", "runtime": "Windows",
                 "platform": "metadata-secret", "hostname": "not-allowlisted"},
                log_path,
                captured_at=datetime(2026, 1, 2, tzinfo=timezone.utc),
                secrets=(
                    "unlabeled-api-secret", "metadata-secret", "json-secret",
                ),
            )
        self.assertIn("Captured: 2026-01-02T00:00:00+00:00", report)
        self.assertIn("Current diagnostics", report)
        self.assertIn("phase=finish", report)
        self.assertIn("app_version: 1.2.3", report)
        self.assertNotIn("hostname:", report)
        self.assertNotIn("password:", report)
        self.assertIn("scan_interval_seconds: 30.5", report)
        self.assertIn("stable_seconds: 1.25", report)
        self.assertIn("count=42", report)
        self.assertIn("coordinates=[REDACTED]", report)
        self.assertIn("position=[REDACTED]", report)
        self.assertIn("gps=[REDACTED]", report)
        self.assertNotIn("ai_vision_backend:", report)
        self.assertIn("status: included", report)
        for secret in (
            "top-secret", "private", "frag", "private-cookie", "user:pass",
            "fixture-host",
            "alice@example.test", "secret.jpg", "never-allowed", "50.1",
            "json-secret", '"latitude": 12', "metadata-secret", "14.4",
            "1250", "48.1", "16.6", "47.6", "15.2", "46.2", "14.3",
            "49.1", "17.2", "+4.81e1", "-1.66e1",
        ):
            self.assertNotIn(secret, report)
        self.assertIn("https://example.test/path?[REDACTED]", report)
        self.assertIn("https://example.test/api?[REDACTED]", report)

    def test_live_snapshot_uses_only_fixed_cached_owner_fields(self) -> None:
        """Keep the immediately available snapshot scalar and redacted.

        Returns:
            None: Unknown text, paths and objects cannot enter diagnostic output.
        """
        health = project_watch_health(
            WatchHealthFacts(
                pending_count=2, first_pending_monotonic=150.0,
                producer_phase='scanning',
                producer_phase_started_monotonic=197.0,
                producer_heartbeat_monotonic=195.0,
                last_verified_scan_monotonic=192.0,
                last_completed_scan_wall=980.0,
                last_verified_scan_wall=970.0,
                last_admitted_monotonic=189.0,
                last_admitted_wall=960.0,
                last_journal_publication_monotonic=196.0,
                last_journal_publication_wall=990.0,
                consumer_phase_started_monotonic=193.0,
                consumer_heartbeat_monotonic=198.0,
                consumer_progress_monotonic=194.0,
                consumer_progress_wall=985.0,
                consumer_progress_phase='head_selected',
                recovery_state='retrying',
                physical_transport_active=True, transport_phase='tls',
                transport_phase_started_monotonic=196.5,
                last_successful_scan_wall=8_000.0,
                last_confirmed_upload_wall=9_000.0,
                last_terminal_disposition_wall=9_500.0,
                lease_facts=(
                    WatchHealthLeaseFact(
                        "profile", "held", "native_lock",
                        held_since_monotonic=198.0,
                    ),
                    WatchHealthLeaseFact("target", "unknown", None),
                ),
            ),
            now_monotonic=200.0, now_wall=10_000.0,
        )
        report = format_live_support_snapshot({
            'watcher': 'active', 'import': 'idle', 'flight': 'active',
            'photos': 'C:/Users/alice/private', 'ai': 'unknown', 'settings': 'idle',
            'updater': 'not_applicable',
        }, health)
        self.assertIn('Watcher: active', report)
        self.assertIn('transport_phase: tls', report)
        self.assertIn('receipt_state: unknown', report)
        self.assertIn('transport_phase_age_seconds: 3.5', report)
        self.assertIn('active_conditions: transport_active', report)
        self.assertIn('producer_phase: scanning', report)
        self.assertIn('producer_heartbeat_age_seconds: 5.0', report)
        self.assertIn('producer_phase_age_seconds: 3.0', report)
        self.assertIn('verified_scan_age_seconds: 8.0', report)
        self.assertIn('recovery_state: retrying', report)
        self.assertIn('journal_publication_age_seconds: 4.0', report)
        self.assertIn('consumer_phase_age_seconds: 7.0', report)
        self.assertIn('consumer_heartbeat_age_seconds: 2.0', report)
        self.assertIn('consumer_progress_age_seconds: 6.0', report)
        self.assertIn('consumer_progress_phase: head_selected', report)
        self.assertIn('last_verified_scan_wall: 970.0', report)
        self.assertIn('last_completed_scan_wall: 980.0', report)
        self.assertIn('Photos: unknown', report)
        self.assertIn('last_successful_scan_wall: 8000.0', report)
        self.assertIn('last_confirmed_upload_wall: 9000.0', report)
        self.assertIn('last_terminal_disposition_wall: 9500.0', report)
        self.assertIn('profile_lease: held · native_lock · age=2.0s', report)
        self.assertIn('target_lease: unknown · unknown · age=unknown', report)
        self.assertNotIn('C:/Users/alice/private', report)

        waiting = project_watch_health(
            WatchHealthFacts(
                pending_count=1, first_pending_monotonic=150.0,
                retry_monotonic_deadline=225.0,
            ),
            now_monotonic=200.0, now_wall=10_000.0,
        )
        waiting_report = format_live_support_snapshot({'watcher': 'active'}, waiting)
        self.assertIn('reason_id: retry_scheduled', waiting_report)
        self.assertIn('retry_at_wall: 10025.0', waiting_report)
        self.assertIn('expected_deadline_wall: 10025.0', waiting_report)

    def test_utc_legacy_seed_is_distinct_from_current_preference(self) -> None:
        """Label the saved config boolean as a seed beside current UTC facts.

        Returns:
            None: A false legacy seed cannot contradict the true settled runtime.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory) / 'flights'
            root.mkdir()
            _write_preference(root, True)
            preference = UtcPreference(root, False, mock.Mock())
            report = build_support_report(
                format_utc_preference_support(preference),
                {'sync_utc_time': False}, {},
            )
        self.assertIn('sync_utc_time_legacy_seed: False', report)
        self.assertIn(
            'UTC preference: runtime=on persistence=settled writer=idle', report,
        )
        self.assertNotIn('\nsync_utc_time: False', report)

    def test_watch_incident_keeps_lost_worker_and_fixed_recovery_result(self) -> None:
        """Keep old worker evidence after replacement and update its outcome.

        Returns:
            None: One process ring spans generations and exposes fixed results.
        """
        with (
            mock.patch.object(diagnostics, '_queue_watch_incident_command'),
            tempfile.TemporaryDirectory() as directory,
        ):
            profile = Path(directory)
            health = project_watch_health(
                WatchHealthFacts(
                    producer_phase='waiting',
                    producer_heartbeat_monotonic=10.0,
                    last_verified_scan_monotonic=8.0,
                    pending_count=3,
                ),
                now_monotonic=15.0, now_wall=1_000.0,
            )
            old_id = capture_watch_incident(
                profile, 'session-a', 'a' * 32, 3, health,
                'restart_producer',
                'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=free',
                admitted_count=5, acknowledged_count=2, unresolved_count=3,
            )
            repeated_id = capture_watch_incident(
                profile, 'session-a', 'a' * 32, 3, health,
                'restart_producer',
                'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=free',
            )
            capture_watch_incident(
                profile, 'session-a', 'b' * 32, 4, health,
                'restart_producer',
                'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=free',
            )
            update_watch_incident_result(profile, old_id, 'recovered')
            next_id = capture_watch_incident(
                profile, 'session-a', 'a' * 32, 3, health,
                'restart_producer',
                'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=free',
            )
            report = watch_incident_history(profile)
        self.assertNotEqual(old_id, next_id)
        self.assertEqual(old_id, repeated_id)
        self.assertIn('worker=' + 'a' * 32, report)
        self.assertIn('worker=' + 'b' * 32, report)
        self.assertIn('result=recovered', report)
        self.assertIn('recovery_reason=producer_failed', report)
        self.assertIn('producer_phase=waiting', report)
        self.assertIn('producer_heartbeat_age_seconds=5.0', report)
        self.assertIn('producer_scan_age_seconds=7.0', report)
        self.assertIn('admitted_count=5', report)
        self.assertIn('acknowledged_count=2', report)
        self.assertIn('unresolved_count=3', report)

    def test_watch_incident_rejects_untrusted_labels_and_bounds_memory(self) -> None:
        """Reject unsafe caller labels and keep only the fixed recent ring.

        Returns:
            None: Untrusted paths and arbitrary strategy text are never emitted.
        """
        with (
            mock.patch.object(diagnostics, '_queue_watch_incident_command'),
            tempfile.TemporaryDirectory() as directory,
        ):
            profile = Path(directory)
            health = project_watch_health(
                WatchHealthFacts(), now_monotonic=20.0, now_wall=1_000.0,
            )
            for generation in range(WATCH_INCIDENT_MEMORY_LIMIT + 2):
                capture_watch_incident(
                    profile, 'C:/Users/alice/private', 'not-a-generation',
                    generation, health, 'C:/private/secret',
                    'Authorization: Bearer private-token',
                )
            report = watch_incident_history(profile)
        self.assertEqual(
            report.count('Watcher incident:'), WATCH_INCIDENT_MEMORY_LIMIT,
        )
        self.assertNotIn('C:/Users/alice/private', report)
        self.assertNotIn('private-token', report)
        self.assertNotIn('secret', report)
        self.assertIn('session=sha256-', report)
        self.assertIn('worker=unknown', report)
        self.assertIn('strategy=unknown', report)

    def test_watch_incident_stack_omits_locals_and_unapproved_sources(self) -> None:
        """Exclude frame locals and caller modules outside the exact allowlist.

        Returns:
            None: Support receives only an allowlisted function and line label.
        """
        local_secret = 'C:/Users/alice/private/secret.txt'
        with (
            mock.patch.object(diagnostics, '_queue_watch_incident_command'),
            tempfile.TemporaryDirectory() as directory,
        ):
            profile = Path(directory)
            health = project_watch_health(
                WatchHealthFacts(), now_monotonic=20.0, now_wall=1_000.0,
            )
            capture_watch_incident(
                profile, 'a' * 32, 'c' * 32, 1, health,
                'wake_discovery',
                'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=free',
                producer_ident=threading.get_ident(),
            )
            report = watch_incident_history(profile)
        self.assertNotIn('test_support_report.', report)
        self.assertNotIn(local_secret, report)

    def test_watch_incident_history_survives_cache_reset(self) -> None:
        """Reload validated durable incidents after clearing process memory.

        Returns:
            None: The local lane reads the original incident after cache reset
                and isolates a malformed timestamp from other records.
        """
        with tempfile.TemporaryDirectory() as directory:
            profile = Path(directory)
            health = project_watch_health(
                WatchHealthFacts(), now_monotonic=20.0, now_wall=1_000.0,
            )
            previous_records: list[dict[str, object]] = []
            previous_dedup: set[tuple[str, str, str, int, str, str]] = set()
            with mock.patch.object(
                diagnostics, 'WATCH_INCIDENT_SUPPORT_READ_SECONDS', 5.0,
            ):
                incident_id = capture_watch_incident(
                    profile, 'a' * 32, 'd' * 32, 7, health,
                    'retry_consumer',
                    'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=free',
                )
                update_watch_incident_result(profile, incident_id, 'recovered')
                before_reset = watch_incident_history(profile, include_disk=True)
                incident_path = profile / 'watcher-incidents.json'
                document = json.loads(incident_path.read_text(encoding='utf-8'))
                record = document['incidents'][0]
                malformed_id = 'e' * 32
                # This integer serializes as JSON but exceeds the float range.
                oversized_timestamp = 10 ** 400
                document['incidents'].insert(0, {
                    **record, 'incident_id': malformed_id,
                    'health': {**record['health'], 'last_verified_scan_wall': oversized_timestamp},
                })
                incident_path.write_text(json.dumps(document), encoding='utf-8')
                with diagnostics._WATCH_INCIDENT_LOCK:
                    previous_records = list(diagnostics._WATCH_INCIDENT_HISTORY)
                    previous_dedup = set(diagnostics._WATCH_INCIDENT_DEDUP)
                    diagnostics._WATCH_INCIDENT_HISTORY.clear()
                    diagnostics._WATCH_INCIDENT_DEDUP.clear()
                try:
                    after_reset = watch_incident_history(
                        profile, include_disk=True,
                    )
                finally:
                    with diagnostics._WATCH_INCIDENT_LOCK:
                        diagnostics._WATCH_INCIDENT_HISTORY.clear()
                        diagnostics._WATCH_INCIDENT_HISTORY.extend(previous_records)
                        diagnostics._WATCH_INCIDENT_DEDUP.clear()
                        diagnostics._WATCH_INCIDENT_DEDUP.update(previous_dedup)
        self.assertIn(incident_id, before_reset)
        self.assertIn(incident_id, after_reset)
        self.assertIn('result=recovered', after_reset)
        self.assertNotIn(malformed_id, after_reset)

    def test_jwt_and_percent_encoded_query_values_are_removed(self) -> None:
        """Remove JWT fields and encoded values from query and fragment text.

        Returns:
            None: No token segments survive URL or labeled-field filtering.
        """
        report = build_support_report(
            "jwt=eyJhbGciOiJIUzI1NiJ9.payload.signature\n"
            "url=https://gallery.example/api?"
            "jwt=eyJquery.jwt\n"
            "url2=https://gallery.example/route?"
            "%61ccess_token=%65yJpercent%2Dsecret#eyJfragment\n"
            "malformed=https://[invalid",
            {}, {},
        )
        for sensitive in (
            "eyJhbGciOiJIUzI1NiJ9", "payload.signature", "eyJquery.jwt",
            "%65yJpercent%2Dsecret", "eyJfragment",
        ):
            self.assertNotIn(sensitive, report)
        self.assertIn("malformed=[URL REDACTED]", report)

    def test_known_secret_is_removed_without_a_label(self) -> None:
        """Remove exact configured credential values wherever they appear.

        Returns:
            None: The secret does not survive in current diagnostics or log.
        """
        report = build_support_report(
            "diagnostic unlabeled-api-secret", {},
            {"platform": "unlabeled-api-secret"},
            secrets=iter(("unlabeled-api-secret",)),
        )
        self.assertNotIn("unlabeled-api-secret", report)

    def test_partial_first_line_is_dropped_after_tail_seek(self) -> None:
        """Drop a credential line cut by the byte-tail boundary.

        Returns:
            None: A partial line cannot leak a value whose field label was cut.
        """
        with tempfile.TemporaryDirectory() as directory:
            log_path = Path(directory) / "boundary.log"
            log_path.write_bytes(
                b"Authorization: Bearer " + b"partial-secret-" * 5000
                + b"\nphase=complete\n"
            )
            report = build_support_report("diagnostic", {}, {}, log_path)
        self.assertIn("leading_partial_line=dropped", report)
        self.assertIn("phase=complete", report)
        self.assertNotIn("partial-secret-", report)

    def test_unreadable_log_is_reported_without_error_text(self) -> None:
        """Report an I/O failure without including its path or OS message.

        Returns:
            None: The report names the status and omits private exception data.
        """
        with mock.patch.object(Path, "open", side_effect=PermissionError(
            "C:\\Users\\alice\\private.log",
        )):
            report = build_support_report(
                "diagnostic", {}, {}, Path("C:/Users/alice/private.log"),
            )
        self.assertIn("status: unreadable", report)
        self.assertNotIn("private.log", report)

    def test_log_read_is_limited_to_tail_and_marks_truncation(self) -> None:
        """Include only the bounded suffix and state that earlier bytes were cut.

        Returns:
            None: The report marks truncation and omits the discarded prefix.
        """
        with tempfile.TemporaryDirectory() as directory:
            log_path = Path(directory) / "large.log"
            log_path.write_bytes(
                b"discarded-prefix\n" + b"x" * SUPPORT_LOG_TAIL_MAX_BYTES
            )
            report = build_support_report("diagnostic", {}, {}, log_path)
        self.assertIn("truncated=yes", report)
        self.assertNotIn("discarded-prefix", report)
        self.assertIn("x" * 200, report)

    def test_report_cap_includes_its_truncation_marker(self) -> None:
        """Keep final report length within its declared character ceiling.

        Returns:
            None: Oversized diagnostic text receives an in-cap marker.
        """
        report = build_support_report("x" * (SUPPORT_REPORT_MAX_CHARS + 1), {}, {})
        self.assertEqual(len(report), SUPPORT_REPORT_MAX_CHARS)
        self.assertTrue(report.endswith("[REPORT TRUNCATED]"))

    def test_absent_log_is_reported_and_save_writes_report(self) -> None:
        """Describe an absent optional log and atomically save the report.

        Returns:
            None: Missing input is explicit and saved text is byte-for-byte.
        """
        with tempfile.TemporaryDirectory() as directory:
            base = Path(directory)
            report = build_support_report(
                "diagnostic detail", {}, {}, base / "missing.log",
            )
            destination = base / "nested" / "support.txt"
            save_support_report(destination, report)
            self.assertEqual(report, destination.read_text(encoding="utf-8"))
        self.assertIn("status: missing", report)
        self.assertIn("diagnostic detail", report)

    def test_updater_history_survives_restart_without_raw_failure_data(self) -> None:
        """Retain multiple sanitized terminal attempts across report reads.

        Returns:
            None: Support history keeps both fixed outcomes and excludes raw
                paths, process details and exception text.
        """
        with tempfile.TemporaryDirectory() as directory:
            profile = Path(directory)
            record_update_incident(
                profile, 'shutdown_probe', 'shutdown_probe_failed',
                target_version='2.1.0', winerror=5,
            )
            record_update_incident(
                profile, 'setup_status', 'setup_failed', target_version='2.1.0',
                setup_exit_code=7, installer_verified=True,
                setup_reason='occupied-runtime-slot',
            )
            report = format_support_incidents(profile, include_disk=True)
        self.assertIn('attempt 1:', report)
        self.assertIn('attempt 2:', report)
        self.assertIn('phase=shutdown_probe; reason=shutdown_probe_failed', report)
        self.assertIn('phase=setup_status; reason=setup_failed', report)
        self.assertIn('setup_exit_code: 7', report)
        self.assertIn('winerror: 5', report)
        self.assertIn('installer_verified: True', report)
        self.assertIn('setup_reason: occupied-runtime-slot', report)
        self.assertNotIn('private.log', report)
        self.assertNotIn('C:\\Users\\alice', report)
        self.assertNotIn('Exception:', report)

    def test_setup_refusal_reads_only_known_marker(self) -> None:
        """Extract a known refusal code and reject arbitrary Setup log text.

        Returns:
            None: Only the exact allowlisted refusal marker is returned.
        """
        with tempfile.TemporaryDirectory() as directory:
            log_path = Path(directory) / 'setup.log'
            log_path.write_text(
                'secret=C:\\Users\\alice\\private.log\n'
                '2026-12-09 11:48:21.704   '
                'WinApp preflight rejected: occupied-runtime-slot\n'
                '2026-12-09 11:48:21.704   '
                'WinApp runtime retirement refused: '
                'stale-unified-runtime-owner-recheck\n'
                '2026-12-09 11:48:21.704   '
                'WinApp runtime retirement preserved stale unified slot: '
                'stale-unified-runtime-archived\n',
                encoding='utf-8',
            )
            self.assertEqual(
                read_setup_refusal(log_path),
                'stale-unified-runtime-owner-recheck',
            )
            log_path.write_text(
                '2026-12-09 11:48:21.704   '
                'WinApp preflight rejected: occupied-runtime-slot\n',
                encoding='utf-8',
            )
            self.assertEqual(
                read_setup_refusal(log_path), 'occupied-runtime-slot',
            )
            log_path.write_text(
                '2026-12-09 11:48:21.704   '
                'WinApp runtime retirement preserved stale unified slot: '
                'stale-unified-runtime-archived\n',
                encoding='utf-8',
            )
            self.assertIsNone(read_setup_refusal(log_path))
            log_path.write_text(
                '2026-12-09 11:48:21.704   '
                'WinApp preflight rejected: raw-secret-value\n',
                encoding='utf-8',
            )
            self.assertIsNone(read_setup_refusal(log_path))
