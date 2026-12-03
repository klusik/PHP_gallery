# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_flight_workflow.py
# Module Type: Windows Tooling Regression Test
# Purpose: Verify finalization receipts, consent races and measured progress.
# Responsibilities:
#   - Exercise local report and remote delivery failure/retry boundaries.
#   - Guard revoke ordering, cancellation joins and local credential cleanup.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Regression coverage for recoverable Stop and Revoke finalization."""

import hashlib
import json
import tempfile
import threading
import unittest
from pathlib import Path
from types import ModuleType, SimpleNamespace
from typing import Callable
from unittest.mock import Mock, patch

import uploader.flight_delivery as delivery
import uploader.flight_workflow as workflow
from uploader.flight_jobs import SessionPlan, connection_binding, report_revisions
from uploader.flight_delivery import FLIGHT_DELIVERY_CHUNK_BYTES
from uploader.flight_render import ReportMaps, ReportRenderer


# Purpose: Bound event barriers and worker joins in these synchronization tests.
# Type: float; Units: seconds; Scope: worker synchronization regression tests.
# Consumers: event waits and bounded joins below.
# Rationale: tests should fail promptly if a worker does not reach a barrier.
EVENT_WAIT_SECONDS = 3.0
# Type: str; Units: report bytes; Scope: deterministic renderer stub.
# Consumers: _render_report and receipt checksum assertions.
# Rationale: small fixed payloads isolate orchestration from PDF implementation.
PDF_FIXTURE_PREFIX = b"%PDF-test-"


def _fixture_pdf_digest(path: Path) -> tuple[str, int]:
    """Hash a small synthetic renderer output without invoking the real decoder.

    Args:
        path (Path): Fixture-owned short report file.

    Returns:
        tuple[str, int]: Fixture SHA-256 and byte length.
    """
    content = path.read_bytes()
    return hashlib.sha256(content).hexdigest(), len(content)


class FlightWorkflowTests(unittest.TestCase):
    """Verify finalization only acknowledges work after durable boundaries."""

    def test_abandon_retains_files_and_receipts_without_server_requests(self) -> None:
        """Abandon pending delivery while preserving evidence saved during stop.

        Returns:
            None: No analysis, rendering, delivery or revoke is attempted; the
                GUI must acknowledge local key persistence before completion.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight", ("en", "cs"))
            plan.save()
            raw = plan.directory / "samples.jsonl"
            raw.write_bytes(b"retained raw data")
            pdf = plan.directory / "retained.pdf"
            pdf.write_bytes(b"%PDF-retained")
            # A predecessor may acknowledge EN after the new UI captured plan.
            updated = SessionPlan.load(plan.directory)
            updated.receipts["en"] = "a" * 64
            updated.save()
            revoke = Mock()
            forget = Mock()
            worker = workflow.FinalizationWorker(
                [plan], "https://deleted.test/api", "revoked-key", Mock(),
                revoke, False, forget=forget,
            )
            with patch.object(workflow, "analyze_session") as analyze:
                worker.run()
            saved = SessionPlan.load(plan.directory)
            self.assertTrue(saved.abandoned)
            self.assertTrue(saved.completed)
            self.assertEqual({"en": "a" * 64}, saved.receipts)
            self.assertEqual(b"retained raw data", raw.read_bytes())
            self.assertEqual(b"%PDF-retained", pdf.read_bytes())
            analyze.assert_not_called()
            revoke.assert_not_called()
            forget.assert_called_once_with()
            self.assertEqual("saving_key", worker.snapshot().phase)
            self.assertFalse(worker.server_request_sent)
            with patch.object(worker, "is_alive", return_value=True):
                self.assertFalse(worker.request_revoke())
            worker.confirm_local_cleanup()
            self.assertEqual("completed", worker.snapshot().phase)

    def test_abandon_empty_plan_and_stop_timeout_keep_cleanup_order(self) -> None:
        """Recover an obsolete saved key even when there are no pending flights.

        Returns:
            None: Empty plans reach local cleanup; timeout or cancellation never
                abandons pending work or queues credential removal.
        """
        forget = Mock()
        worker = workflow.FinalizationWorker(
            [], "https://deleted.test/api", "revoked-key", Mock(), Mock(),
            False, forget=forget,
        )
        worker.run()
        forget.assert_called_once_with()
        self.assertEqual("saving_key", worker.snapshot().phase)
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight", ("en",))
            plan.save()
            before = (plan.directory / "completion.json").read_bytes()
            for error in (TimeoutError("still stopping"), InterruptedError("cancelled")):
                with self.subTest(error=type(error).__name__):
                    forget.reset_mock()
                    worker = workflow.FinalizationWorker(
                        [plan], "https://deleted.test/api", "revoked-key",
                        Mock(side_effect=error), Mock(), False, forget=forget,
                    )
                    worker.run()
                    forget.assert_not_called()
                    self.assertEqual(
                        "cancelled" if isinstance(error, InterruptedError) else "error",
                        worker.snapshot().phase,
                    )
                    self.assertEqual(before, (plan.directory / "completion.json").read_bytes())

    def test_saved_upload_preserves_old_plan_and_retries_with_replacement_key(self) -> None:
        """Retain acknowledged saved editions across an upload failure and retry.

        Returns:
            None: New credentials upload exact retained files, persist separate
                receipts and never render, drain, mutate the old plan or revoke.
        """

        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight", ("en", "cs"), local_only=True)
            plan.completed = True
            plan.save()
            original = (plan.directory / "completion.json").read_bytes()
            (plan.directory / "session.json").write_text(json.dumps({"recording_ended": True}), encoding="utf-8")
            reports = plan.directory / "reports" / "manual-test"
            reports.mkdir(parents=True)
            for language in plan.languages:
                (reports / (language + ".pdf")).write_bytes(
                    b"%PDF-saved-" + language.encode("ascii") + b"\n%%EOF\n"
                )
            revision = report_revisions(plan.directory)[0]
            drain = Mock()
            revoke = Mock()
            first_pdf = next(iter(revision.files.values()))
            receipt = {"id": "a" * 32,
                       "sha256": hashlib.sha256(first_pdf.read_bytes()).hexdigest()}
            first = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "replacement-key", drain,
                revoke, False, saved_revision=revision, target_gallery="Flights/A320",
            )
            with (
                patch.object(delivery, "saved_report_destination") as destination,
                patch.object(delivery, "deliver_report", side_effect=[receipt, OSError("offline")]),
                patch.object(workflow, "analyze_session") as analyze,
            ):
                first.run()
            self.assertEqual("error", first.snapshot().phase)
            destination.assert_called_once_with("https://gallery.test/api", "replacement-key", "Flights/A320")
            receipt_path = plan.directory / "upload-receipts.json"
            self.assertEqual(1, len(json.loads(receipt_path.read_text(encoding="utf-8"))["receipts"]))
            retry = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "replacement-key", drain,
                revoke, False, saved_revision=revision, target_gallery="Flights/A320",
            )
            with (
                patch.object(delivery, "saved_report_destination"),
                patch.object(delivery, "deliver_report", side_effect=lambda *args, **kwargs: {
                    "id": "a" * 32, "sha256": kwargs["expected_sha256"],
                }) as upload,
            ):
                retry.run()
            self.assertEqual("completed", retry.snapshot().phase)
            self.assertEqual(2, upload.call_count)
            self.assertEqual(2, len(json.loads(receipt_path.read_text(encoding="utf-8"))["receipts"]))
            self.assertEqual(original, (plan.directory / "completion.json").read_bytes())
            drain.assert_not_called()
            revoke.assert_not_called()
            analyze.assert_not_called()
            cancelled = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "replacement-key", drain,
                revoke, False, saved_revision=revision, target_gallery="Flights/A320",
            )
            cancelled.cancel.set()
            with patch.object(delivery, "saved_report_destination") as destination:
                cancelled.run()
            self.assertEqual("cancelled", cancelled.snapshot().phase)
            destination.assert_not_called()
            self.assertEqual(original, (plan.directory / "completion.json").read_bytes())

    def test_receipt_sync_failure_reconciles_before_retrying_saved_upload(self) -> None:
        """Reconcile a remote acceptance before retrying failed local receipt sync.

        Returns:
            None: A failed sidecar publication retains prior bytes; retry checks
                the stable server identity and does not upload the PDF twice.
                Invalid local evidence or a conflicting remote receipt preserves
                the saved file and cannot cause another upload.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(
                Path(temporary) / "flight-receipt-sync", ("en",), local_only=True,
            )
            plan.completed = True
            plan.save()
            (plan.directory / "session.json").write_text(
                json.dumps({"recording_ended": True}), encoding="utf-8",
            )
            reports = plan.directory / "reports" / "manual-test"
            reports.mkdir(parents=True)
            pdf = reports / "en.pdf"
            pdf.write_bytes(b"%PDF-accepted-once\n%%EOF\n")
            revision = report_revisions(plan.directory)[0]
            receipt_path = plan.directory / "upload-receipts.json"
            prior_receipts = {"receipts": {"prior-report": {"id": "b" * 32}}}
            receipt_path.write_text(
                json.dumps(prior_receipts), encoding="utf-8",
            )
            prior_bytes = receipt_path.read_bytes()
            digest = hashlib.sha256(pdf.read_bytes()).hexdigest()
            server_receipt = {
                "id": "a" * 32,
                "sha256": digest,
                "size": pdf.stat().st_size,
                "filename": "en.pdf",
            }
            absent = {
                "ok": True, "action": "flight_report_status", "found": False,
                "conflict": False, "report": None,
            }
            accepted = {
                "ok": True, "action": "flight_report", "found": True,
                "conflict": False, "report": server_receipt,
            }
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "replacement-key", Mock(),
                Mock(), False, saved_revision=revision, target_gallery="Flights/A320",
            )
            with (
                patch.object(
                    delivery, "saved_report_destination", return_value="Flights/A320",
                ),
                patch.object(delivery, "_perform_request", side_effect=[absent, accepted]) as request,
                patch("uploader.state_store.os.fsync", side_effect=OSError("sync refused")),
            ):
                worker.run()
            self.assertEqual("error", worker.snapshot().phase)
            self.assertEqual(2, request.call_count)
            self.assertEqual(
                "flight_report_status", request.call_args_list[0].args[2]["action"],
            )
            self.assertEqual(
                "flight_report", request.call_args_list[1].kwargs["fields"]["action"],
            )
            self.assertEqual(prior_bytes, receipt_path.read_bytes())
            self.assertEqual([], list(plan.directory.glob("upload-receipts.json.*.tmp")))

            found = {
                "ok": True, "action": "flight_report_status", "found": True,
                "conflict": False, "report": server_receipt,
            }
            retry = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "replacement-key", Mock(),
                Mock(), False, saved_revision=revision, target_gallery="Flights/A320",
            )
            with (
                patch.object(
                    delivery, "saved_report_destination", return_value="Flights/A320",
                ),
                patch.object(delivery, "_perform_request", return_value=found) as request,
            ):
                retry.run()
            self.assertEqual("completed", retry.snapshot().phase)
            request.assert_called_once()
            self.assertEqual(
                "flight_report_status", request.call_args.args[2]["action"],
            )
            saved = json.loads(receipt_path.read_text(encoding="utf-8"))["receipts"]
            self.assertIn("prior-report", saved)
            self.assertEqual(server_receipt["id"], next(
                row["id"] for key, row in saved.items() if key != "prior-report"
            ))

            verified_bytes = receipt_path.read_bytes()
            other_receipt = {**server_receipt, 'id': 'c' * 32}
            for remote_status in (absent, {**found, 'report': other_receipt}):
                with self.subTest(remote_found=remote_status['found']):
                    reconcile = workflow.FinalizationWorker(
                        [plan], 'https://gallery.test/api', 'replacement-key', Mock(),
                        Mock(), False, saved_revision=revision, target_gallery='Flights/A320',
                    )
                    with (
                        patch.object(
                            delivery, 'saved_report_destination', return_value='Flights/A320',
                        ),
                        patch.object(delivery, '_perform_request', return_value=remote_status) as request,
                    ):
                        reconcile.run()
                    self.assertEqual('error', reconcile.snapshot().phase)
                    request.assert_called_once()
                    self.assertEqual('flight_report_status', request.call_args.args[2]['action'])
                    self.assertEqual(verified_bytes, receipt_path.read_bytes())

            receipt_key = next(key for key in saved if key != "prior-report")
            invalid_documents = (
                b" " * (workflow.FLIGHT_REPORT_RECEIPTS_MAX_BYTES + 1),
                b'{"receipts":[',
                b'{"receipts":{},"receipts":{}}',
                json.dumps({
                    "receipts": {
                        **saved,
                        receipt_key: {
                            **saved[receipt_key], "report_id": "other-report",
                        },
                    },
                }).encode("utf-8"),
            )
            for invalid_document in invalid_documents:
                with self.subTest(receipt_bytes=len(invalid_document)):
                    receipt_path.write_bytes(invalid_document)
                    before = receipt_path.read_bytes()
                    blocked = workflow.FinalizationWorker(
                        [plan], "https://gallery.test/api", "replacement-key", Mock(),
                        Mock(), False, saved_revision=revision,
                        target_gallery="Flights/A320",
                    )
                    with (
                        patch.object(
                            delivery, "saved_report_destination",
                        ) as destination,
                        patch.object(delivery, "_perform_request") as request,
                    ):
                        blocked.run()
                    self.assertEqual("error", blocked.snapshot().phase)
                    destination.assert_not_called()
                    request.assert_not_called()
                    self.assertEqual(before, receipt_path.read_bytes())

    def _plan(
        self,
        directory: Path,
        languages: tuple[str, ...] = ("en",),
        reports_enabled: bool = True,
        local_only: bool = False,
    ) -> SessionPlan:
        """Create one pending durable task for a worker test.

        Args:
            directory (Path): Session directory owned by this test.
            languages (tuple[str, ...]): Required report editions.
            reports_enabled (bool): Whether a report must be rendered.
            local_only (bool): Whether delivery was explicitly declined.

        Returns:
            SessionPlan: Pending plan with the current connection fingerprint.
        """
        directory.mkdir(parents=True, exist_ok=True)
        (directory / "session.json").write_text(json.dumps({
            "recording_ended": True, "started_utc": "2026-10-18T09:46:05Z",
            "aircraft": "Fixture aircraft",
        }), encoding="utf-8")
        return SessionPlan(
            directory=directory,
            binding=connection_binding("https://gallery.test/api", "test-key"),
            languages=languages,
            reports_enabled=reports_enabled,
            local_only=local_only,
        )

    def _analysis(self, samples: bool = True, landings: bool = True) -> SimpleNamespace:
        """Create the smallest analysis shape consumed by the workflow.

        Args:
            samples (bool): Whether recorder samples exist.
            landings (bool): Whether verified landing evidence exists.

        Returns:
            SimpleNamespace: Analysis with explicit sample and landing lists.
        """
        completed = samples and landings
        payload = {
            "session_id": "fixture-session",
            "simulator": "MSFS 2024",
            "aircraft": "Fixture aircraft",
            "completed": completed,
            "duration_seconds": 120.0,
            "distance_nm": 0.0,
            "samples": [{"session_elapsed_seconds": 0.0}] if samples else [],
            "landings": [{"index": 1}] if landings else [],
            "warnings": [],
            "events": [],
        }
        return SimpleNamespace(
            samples=[object()] if samples else [],
            landings=[object()] if landings else [],
            completed=completed,
            to_payload=lambda: payload,
        )

    def _render_report(
        self,
        analysis: SimpleNamespace,
        language: str,
        destination: Path,
        _maps: tuple[bytes, bytes] | None = None,
    ) -> Path:
        """Write deterministic renderer-stub bytes at the requested destination.

        Args:
            analysis (SimpleNamespace): Fixture with samples, landings,
                completed and to_payload fields; unused by this stub.
            language (str): Report language encoded in fixture bytes.
            destination (Path): Exact report path requested by the worker.
            _maps (tuple[bytes, bytes] | None): Optional prepared map bytes.

        Returns:
            Path: Created fixture report path.
        """
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_bytes(PDF_FIXTURE_PREFIX + language.encode("ascii"))
        return destination

    def _report_modules(self) -> tuple[ModuleType, ModuleType]:
        """Create importable delivery and report stubs for one test.

        Returns:
            tuple[ModuleType, ModuleType]: Delivery module and report module.
        """
        delivery = ModuleType("uploader.flight_delivery")
        delivery.FLIGHT_DELIVERY_CHUNK_BYTES = FLIGHT_DELIVERY_CHUNK_BYTES
        delivery.flight_report_digest = Mock(side_effect=_fixture_pdf_digest)
        delivery.check_report_capability = Mock(return_value=True)
        delivery.deliver_report = Mock(side_effect=lambda *args, **kwargs: {
            "sha256": kwargs["expected_sha256"],
        })
        report = ModuleType("uploader.flight_report")
        report.REPORT_TEMPLATE_VERSION = "test"
        report.render_report = Mock(side_effect=self._render_report)
        report.prepare_report_maps = Mock(return_value=(b"", b""))

        def render_batch(
            analysis: SimpleNamespace, destinations: dict[str, Path],
            cancel: threading.Event,
            started: Callable[[str], None],
            completed: Callable[[str, Path], None],
            *,
            prepare_maps: ReportMaps,
            render: ReportRenderer,
        ) -> dict[str, Path]:
            """Isolate orchestration from the separately tested process pool.

            Args:
                analysis (SimpleNamespace): Controlled analyzed sample fixture.
                destinations (dict[str, Path]): Reserved language PDF paths.
                cancel (threading.Event): Cancel queued fixture work.
                started (Callable[[str], None]): Parent progress callback.
                completed (Callable[[str, Path], None]): Parent journal callback.
                prepare_maps (ReportMaps): Parent-side map preparation.
                render (ReportRenderer): One edition renderer using the prepared maps.
            Returns:
                dict[str, Path]: Finished stub PDFs, or raises on cancellation.
            """
            outputs = {}
            maps = prepare_maps(analysis, next(iter(destinations.values())).parent)
            for language, destination in destinations.items():
                if cancel.is_set():
                    raise InterruptedError("Cancelled queued fixture render")
                started(language)
                outputs[language] = render(analysis, language, destination, maps)
                completed(language, outputs[language])
            return outputs

        renderer = patch.object(workflow, "render_report_variants", render_batch)
        renderer.start()
        self.addCleanup(renderer.stop)
        return delivery, report

    def test_gui_remote_flight_holds_exact_admission_through_delivery(self) -> None:
        """Pass the captured work checkpoint to each remote report owner.

        Returns:
            None: The lease remains active through delivery and closes afterward.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / 'flight-guarded')
            delivery, report = self._report_modules()
            owner, port, work = Mock(), Mock(), Mock()
            owner.acquire.return_value = work
            worker = workflow.FinalizationWorker(
                [plan], 'https://gallery.test/api', 'test-key',
                lambda _cancel, _deadline: None, Mock(), False,
                gui_admission=(owner, port), require_gui_admission=True,
            )
            with patch.object(workflow, 'analyze_session', return_value=self._analysis()), \
                    patch.multiple(workflow, flight_delivery=delivery, flight_report=report):
                worker.run()
            owner.acquire.assert_called_once_with('legacy', port)
            self.assertIs(work.checkpoint, delivery.check_report_capability.call_args.kwargs['before_request'])
            self.assertTrue(delivery.deliver_report.call_args_list)
            for call in delivery.deliver_report.call_args_list:
                self.assertIs(work.checkpoint, call.kwargs['before_request'])
            work.close.assert_called_once_with()
            self.assertTrue(plan.completed)

    def test_gui_remote_flight_refuses_missing_or_unavailable_admission(self) -> None:
        """Refuse remote finalization before draining or touching a transport.

        Returns:
            None: A missing or failed host owner cannot authorize legacy work.
        """
        for scenario in ('missing', 'unavailable'):
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory() as temporary:
                plan = self._plan(Path(temporary) / 'flight-refused')
                delivery, report = self._report_modules()
                owner, port = Mock(), Mock()
                owner.acquire.side_effect = RuntimeError('fixture unavailable')
                drain = Mock()
                worker = workflow.FinalizationWorker(
                    [plan], 'https://gallery.test/api', 'test-key', drain, Mock(), False,
                    gui_admission=(owner, port) if scenario == 'unavailable' else None,
                    require_gui_admission=True,
                )
                with patch.multiple(workflow, flight_delivery=delivery, flight_report=report):
                    worker.run()
                drain.assert_not_called()
                delivery.check_report_capability.assert_not_called()
                delivery.deliver_report.assert_not_called()
                self.assertFalse(plan.completed)
                self.assertEqual('error', worker.snapshot().phase)

    def test_no_samples_completes_without_creating_blank_report(self) -> None:
        """Turn empty telemetry into photograph-only completion without a PDF.

        Returns:
            None: Assert no renderer call and no fabricated report.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight-empty")
            delivery, report = self._report_modules()
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, lambda: None, False,
            )
            with (
                patch.object(workflow, "analyze_session", return_value=self._analysis(False)),
                patch.multiple(workflow, flight_delivery=delivery, flight_report=report),
            ):
                worker.run()
            self.assertTrue(plan.completed)
            self.assertFalse(plan.reports_enabled)
            report.render_report.assert_not_called()
            delivery.deliver_report.assert_not_called()

    def test_partial_finish_generates_reports_before_revoke_without_landing_gate(self) -> None:
        """Finish a partial recording without inventing missing flight events.

        Returns:
            None: Incomplete analysis reaches the renderer unchanged, all
                required receipts are stored, then revoke is submitted without
                requiring an extra local-only decision or landing evidence.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight-partial")
            delivery, report = self._report_modules()
            analysis = self._analysis(samples=True, landings=False)
            revoke = Mock(side_effect=lambda: self.assertTrue(plan.completed))
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, revoke, True,
            )
            with (
                patch.object(
                    workflow, "analyze_session",
                    return_value=analysis,
                ),
                patch.multiple(workflow, flight_delivery=delivery, flight_report=report),
            ):
                worker.run()
            self.assertTrue(plan.completed)
            self.assertFalse(analysis.completed)
            self.assertEqual([], analysis.landings)
            self.assertEqual(len(plan.languages), report.render_report.call_count)
            self.assertEqual(len(plan.languages), delivery.deliver_report.call_count)
            self.assertTrue(all(call.args[0] is analysis for call in report.render_report.call_args_list))
            revoke.assert_called_once_with()
            self.assertEqual("saving_key", worker.snapshot().phase)

    def test_linked_finish_requires_durable_report_receipts(self) -> None:
        """Deliver a linked flight through its captured target and retain failures.

        Returns:
            None: Both editions persist receipts on success; a failed upload
                leaves the plan pending without using legacy credentials.
        """
        for failure in (False, True):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as temporary:
                plan = self._plan(Path(temporary) / 'linked')
                delivery, report = self._report_modules()
                target = SimpleNamespace(binding=lambda: plan.binding, report_request=Mock())
                if failure:
                    delivery.deliver_report.side_effect = RuntimeError('Linked upload failed')
                worker = workflow.FinalizationWorker(
                    [plan], '', '', lambda cancel, deadline: None, Mock(), False,
                    linked_target=target,
                )
                with patch.object(workflow, 'analyze_session', return_value=self._analysis()), \
                        patch.multiple(workflow, flight_delivery=delivery, flight_report=report):
                    worker.run()
                delivery.check_report_capability.assert_not_called()
                self.assertIs(delivery.deliver_report.call_args.kwargs['request'], target.report_request)
                self.assertEqual(not failure, SessionPlan.load(plan.directory).completed)
                self.assertEqual('error' if failure else 'completed', worker.snapshot().phase)
                if failure:
                    self.assertEqual({}, SessionPlan.load(plan.directory).receipts)

    def test_local_only_report_skips_server_digest_policy(self) -> None:
        """Keep local finalization independent of server PDF upload limits.

        Returns:
            None: A readable local-only fixture completes without remote work.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight-local", local_only=True)
            delivery, report = self._report_modules()
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, Mock(), False,
            )
            with patch.object(workflow, "analyze_session", return_value=self._analysis()), \
                    patch.multiple(workflow, flight_delivery=delivery, flight_report=report):
                worker.run()
            self.assertTrue(plan.completed)
            delivery.flight_report_digest.assert_not_called()
            delivery.deliver_report.assert_not_called()

    def test_second_language_failure_keeps_first_durable_receipt(self) -> None:
        """Retain a confirmed first-language receipt when the next upload fails.

        Returns:
            None: Assert receipt persistence, incomplete retry state and no
                revocation while any required PDF remains unacknowledged.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(
                Path(temporary) / "flight-multilingual",
                languages=("en", "cs"),
            )
            delivery, report = self._report_modules()
            delivery.deliver_report.side_effect = [
                {"sha256": hashlib.sha256(PDF_FIXTURE_PREFIX + b"en").hexdigest()},
                RuntimeError("Swedish/Czech delivery failure"),
            ]
            revoke = Mock()
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, revoke, True,
            )
            with (
                patch.object(workflow, "analyze_session", return_value=self._analysis()),
                patch.multiple(workflow, flight_delivery=delivery, flight_report=report),
            ):
                worker.run()
                restored = SessionPlan.load(plan.directory)
            expected = hashlib.sha256(
                (PDF_FIXTURE_PREFIX + b"en")
            ).hexdigest()
            self.assertEqual(restored.receipts, {"en": expected})
            self.assertFalse(restored.completed)
            self.assertEqual(delivery.deliver_report.call_count, 2)
            self.assertEqual(worker.snapshot().phase, "error")
            revoke.assert_not_called()

    def test_changed_report_or_mismatched_receipt_remains_unconfirmed(self) -> None:
        """Keep the plan open when local bytes or the returned digest change.

        Returns:
            None: Neither case records a receipt or allows key revocation.
        """
        for case in ("source", "receipt"):
            with self.subTest(case=case), tempfile.TemporaryDirectory() as temporary:
                plan = self._plan(Path(temporary) / "flight")
                delivery, report = self._report_modules()
                revoke = Mock()

                def changed(
                    upload_url: str, api_key: str, pdf: Path, session_id: str,
                    language: str, report_id: str,
                    emit: Callable[[int, int], None],
                    expected_sha256: str | None = None,
                ) -> dict[str, str]:
                    """Return a mismatched receipt or change the retained file.

                    Args:
                        upload_url (str): Unused fixture gallery endpoint.
                        api_key (str): Unused fake gallery key.
                        pdf (Path): Exact retained source file under test.
                        session_id (str): Unused flight session identifier.
                        language (str): Unused report language.
                        report_id (str): Unused report identity.
                        emit (Callable[[int, int], None]): Unused progress callback.
                        expected_sha256 (str | None): Earlier captured digest.

                    Returns:
                        dict[str, str]: Simulated acknowledged report checksum.
                    """
                    if case == "source":
                        pdf.write_bytes(b"%PDF-changed")
                        return {"sha256": str(expected_sha256)}
                    return {"sha256": "f" * 64}

                delivery.deliver_report.side_effect = changed
                worker = workflow.FinalizationWorker(
                    [plan], "https://gallery.test/api", "test-key",
                    lambda cancel, deadline: None, revoke, True,
                )
                with patch.object(workflow, "analyze_session", return_value=self._analysis()), \
                        patch.multiple(workflow, flight_delivery=delivery, flight_report=report):
                    worker.run()
                saved = SessionPlan.load(plan.directory)
                self.assertFalse(saved.completed)
                self.assertEqual({}, saved.receipts)
                self.assertEqual("error", worker.snapshot().phase)
                revoke.assert_not_called()

    def test_complete_render_set_precedes_any_delivery(self) -> None:
        """Upload only after every selected PDF is present and journaled.

        Returns:
            None: The first transfer observes all render completions; a failed
                language instead retains local files without starting delivery.
        """
        for fail in (False, True):
            with self.subTest(fail=fail), tempfile.TemporaryDirectory() as temporary:
                plan = self._plan(Path(temporary) / "flight", languages=("en", "cs"))
                delivery, report = self._report_modules()
                analysis = self._analysis()
                worker = workflow.FinalizationWorker(
                    [plan], "https://gallery.test/api", "test-key",
                    lambda cancel, deadline: None, lambda: None, False,
                )

                def render(
                    data: SimpleNamespace, language: str, destination: Path,
                    _maps: tuple[bytes, bytes],
                ) -> Path:
                    """Fail the second edition only in the negative case.

                    Args:
                        data (SimpleNamespace): Controlled flight analysis.
                        language (str): Selected language.
                        destination (Path): Reserved local PDF output.
                        _maps (tuple[bytes, bytes]): Prepared fixture map bytes.
                    Returns:
                        Path: Completed file, or raises for the Czech fault.
                    """
                    if fail and language == "cs":
                        raise RuntimeError("Czech renderer failed")
                    return self._render_report(data, language, destination)

                def delivered(
                    upload_url: str, api_key: str, pdf: Path, session_id: str,
                    language: str, report_id: str,
                    emit: Callable[[int, int], None],
                    expected_sha256: str | None = None,
                ) -> dict[str, str]:
                    """Check the render barrier at the first gallery operation.

                    Args:
                        upload_url (str): Unused fixture gallery endpoint.
                        api_key (str): Unused fake gallery credential.
                        pdf (Path): Completed PDF selected for upload.
                        session_id (str): Owning local flight identity.
                        language (str): Uploaded language.
                        report_id (str): Stable reserved report identity.
                        emit (Callable[[int, int], None]): Unused byte callback.
                        expected_sha256 (str | None): Expected rendered PDF digest.
                    Returns:
                        dict[str, str]: The previously captured SHA-256 receipt.
                    """
                    self.assertEqual(plan.languages, worker.snapshot().rendered_languages)
                    self.assertEqual(len(plan.languages), report.render_report.call_count)
                    self.assertIsNotNone(expected_sha256)
                    return {"sha256": str(expected_sha256)}

                report.render_report.side_effect = render
                delivery.deliver_report.side_effect = delivered
                with patch.object(workflow, "analyze_session", return_value=analysis), \
                        patch.multiple(workflow, flight_delivery=delivery, flight_report=report):
                    worker.run()
                if fail:
                    delivery.deliver_report.assert_not_called()
                    self.assertEqual("error", worker.snapshot().phase)
                    self.assertEqual(("en",), worker.snapshot().rendered_languages)
                    self.assertEqual({}, SessionPlan.load(plan.directory).receipts)
                    self.assertEqual(1, len(report_revisions(plan.directory)))
                else:
                    self.assertEqual("completed", worker.snapshot().phase)
                    self.assertEqual(len(plan.languages), delivery.deliver_report.call_count)

    def test_revoke_waits_for_every_plan_and_cleanup_ack(self) -> None:
        """Submit key revocation only after plans and receipts are complete.

        Returns:
            None: Assert task barrier and no 100 percent before key cleanup.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            plans = [
                self._plan(root / "flight-a", reports_enabled=False),
                self._plan(root / "flight-b", reports_enabled=False),
            ]
            revoke = Mock(
                side_effect=lambda: self.assertTrue(
                    all(plan.completed for plan in plans)
                )
            )
            worker = workflow.FinalizationWorker(
                plans, "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, revoke, True,
            )
            with patch.object(
                workflow, "analyze_session",
                return_value=self._analysis(samples=False),
            ):
                worker.run()
            revoke.assert_called_once()
            self.assertEqual(worker.snapshot().phase, "saving_key")
            self.assertLess(worker.snapshot().done, worker.snapshot().total)
            worker.confirm_local_cleanup("key file remains")
            self.assertLess(worker.snapshot().done, worker.snapshot().total)
            worker.confirm_local_cleanup()
            self.assertEqual(worker.snapshot().done, worker.snapshot().total)
            self.assertEqual(worker.snapshot().phase, "completed")

    def test_gui_revoke_retains_lease_until_confirmed_cleanup(self) -> None:
        """Keep the captured GUI revoke ticket alive through asynchronous save.

        Returns:
            None: Server confirmation alone cannot close admission or reach
                completion; ordinary Stop and failed requests release normally.
        """
        for intent, fail in ((True, False), (False, False), (True, True)):
            with self.subTest(intent=intent, fail=fail):
                owner, port, work = Mock(), Mock(), Mock()
                work.kind = 'legacy_revoke' if intent else 'legacy'
                owner.acquire.return_value = work
                worker: workflow.FinalizationWorker

                def revoke() -> None:
                    """Simulate a request result while the captured fence is live.

                    Returns:
                        None: Records positive server confirmation or fails.
                    """
                    work.checkpoint()
                    if fail:
                        raise RuntimeError('fixture transport failure')
                    worker.confirm_server_revocation()

                worker = workflow.FinalizationWorker(
                    [], 'https://gallery.test/api', 'test-key', Mock(), revoke,
                    intent, gui_admission=(owner, port), require_gui_admission=True,
                    config_generation=object(),
                )
                worker.run()
                owner.acquire.assert_called_once_with(work.kind, port)
                if intent and not fail:
                    self.assertEqual('saving_key', worker.snapshot().phase)
                    self.assertIs(work, worker.revocation_work())
                    work.close.assert_not_called()
                    worker.confirm_local_cleanup()
                    self.assertEqual('completed', worker.snapshot().phase)
                    work.close.assert_called_once()
                else:
                    work.close.assert_called_once()
                    self.assertEqual('error' if fail else 'completed', worker.snapshot().phase)

    def test_stop_without_revoke_completes_work_and_never_calls_revoke(self) -> None:
        """Keep ordinary Stop separate from the optional revoke final step.

        Returns:
            None: Assert Stop drains and completes without key revocation.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(
                Path(temporary) / "flight-stop",
                reports_enabled=False,
            )
            revoke = Mock()
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, revoke, False,
            )
            with patch.object(
                workflow, "analyze_session",
                return_value=self._analysis(samples=False),
            ):
                worker.run()
            self.assertTrue(plan.completed)
            revoke.assert_not_called()
            self.assertEqual(worker.snapshot().phase, "completed")

    def test_revoke_consent_can_join_then_withdraw_during_drain(self) -> None:
        """Withdraw the final revoke step while accepted work keeps running.

        Returns:
            None: Assert no drain cancellation and no revoke submission.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(
                Path(temporary) / "flight-join",
                reports_enabled=False,
            )
            entered = threading.Event()
            release = threading.Event()

            def wait_for_drain(
                cancel: threading.Event,
                deadline: float,
            ) -> None:
                """Hold the worker at its accepted-work drain barrier.

                Args:
                    cancel (threading.Event): Worker cancellation signal.
                    deadline (float): Monotonic deadline supplied by workflow.

                Returns:
                    None: Release allows queued task analysis to continue.
                """
                entered.set()
                if not release.wait(EVENT_WAIT_SECONDS):
                    raise TimeoutError("test drain barrier timed out")

            revoke = Mock()
            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                wait_for_drain, revoke, False,
            )
            with patch.object(
                workflow, "analyze_session",
                return_value=self._analysis(samples=False),
            ):
                worker.start()
                self.assertTrue(entered.wait(EVENT_WAIT_SECONDS))
                self.assertTrue(worker.request_revoke())
                self.assertTrue(worker.cancel_revoke())
                self.assertFalse(worker.cancel.is_set())
                release.set()
                worker.join(EVENT_WAIT_SECONDS)
            self.assertFalse(worker.is_alive())
            self.assertTrue(plan.completed)
            revoke.assert_not_called()

    def test_local_cleanup_ack_during_revoke_is_not_overwritten(self) -> None:
        """Preserve fast GUI cleanup acknowledgement after revoke returns.

        Returns:
            None: Assert the worker remains completed at full progress.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(
                Path(temporary) / "flight-fast-cleanup",
                reports_enabled=False,
            )
            worker_holder: list[workflow.FinalizationWorker] = []

            def revoke_and_acknowledge() -> None:
                """Acknowledge durable local key cleanup inside the revoke call.

                Returns:
                    None: Marks cleanup complete before transport callback returns.
                """
                worker_holder[0].confirm_local_cleanup()

            worker = workflow.FinalizationWorker(
                [plan],
                "https://gallery.test/api",
                "test-key",
                lambda cancel, deadline: None,
                revoke_and_acknowledge,
                True,
            )
            worker_holder.append(worker)
            with patch.object(
                workflow, "analyze_session",
                return_value=self._analysis(samples=False),
            ):
                worker.run()
            progress = worker.snapshot()
            self.assertEqual(progress.phase, "completed")
            self.assertEqual(progress.done, progress.total)
            self.assertEqual(progress.error, "")

    def test_post_submission_cancel_and_progress_snapshot_do_not_deadlock(self) -> None:
        """Protect submitted revoke from consent reversal without locking the UI.

        Returns:
            None: Assert cancellation is refused and snapshots remain responsive.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(
                Path(temporary) / "flight-revoke",
                reports_enabled=False,
            )
            entered = threading.Event()
            release = threading.Event()

            def revoke_blocked() -> None:
                """Pause the simulated remote revoke after submission begins.

                Returns:
                    None: Release represents completion of the remote request.
                """
                entered.set()
                if not release.wait(EVENT_WAIT_SECONDS):
                    raise TimeoutError("test revoke barrier timed out")

            worker = workflow.FinalizationWorker(
                [plan], "https://gallery.test/api", "test-key",
                lambda cancel, deadline: None, revoke_blocked, True,
            )
            with patch.object(
                workflow, "analyze_session",
                return_value=self._analysis(samples=False),
            ):
                worker.start()
                self.assertTrue(entered.wait(EVENT_WAIT_SECONDS))
                self.assertTrue(worker.server_request_sent)
                self.assertFalse(worker.cancel_revoke())
                snapshot_thread = threading.Thread(target=worker.snapshot)
                snapshot_thread.start()
                snapshot_thread.join(EVENT_WAIT_SECONDS)
                responsive = not snapshot_thread.is_alive()
                release.set()
                worker.join(EVENT_WAIT_SECONDS)
                snapshot_thread.join(EVENT_WAIT_SECONDS)
            self.assertTrue(responsive)
            self.assertFalse(worker.is_alive())
            self.assertEqual(worker.snapshot().phase, "saving_key")
            self.assertLess(worker.snapshot().done, worker.snapshot().total)

    def test_eta_uses_observed_transfer_rate_and_unknown_stays_unknown(self) -> None:
        """Estimate remaining upload time only from actual byte progress.

        Returns:
            None: Assert measured estimate and no estimate without throughput.
        """
        worker = workflow.FinalizationWorker(
            [], "https://gallery.test/api", "test-key",
            lambda cancel, deadline: None, lambda: None, False,
        )
        worker.update("uploading")
        worker._progress.phase_started = 10.0
        with patch("uploader.flight_workflow.time.monotonic", return_value=25.0):
            worker.transfer_progress(25, 100)
        self.assertEqual(worker.snapshot().eta_seconds, 45.0)
        with patch("uploader.flight_workflow.time.monotonic", return_value=30.0):
            worker.transfer_progress(0, 100)
        self.assertIsNone(worker.snapshot().eta_seconds)


    def test_local_regeneration_preserves_delivery_and_every_prior_pdf(self) -> None:
        """Re-render a stopped partial flight into distinct local revisions.

        Returns:
            None: Both editions are produced without drain/network/revoke;
                earlier PDFs, raw telemetry and completion bytes stay identical.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight", ("en", "cs"), False)
            plan.receipts["en"] = "a" * 64
            plan.save()
            (plan.directory / "session.json").write_text(
                json.dumps({"recording_ended": True}), encoding="utf-8"
            )
            raw = plan.directory / "samples.jsonl"
            raw.write_text("raw telemetry fixture\n", encoding="utf-8")
            old = plan.directory / "reports" / "previous.pdf"
            old.parent.mkdir()
            old.write_bytes(b"previous verified PDF")
            before = (plan.directory / "completion.json").read_bytes()
            delivery, report = self._report_modules()
            wait, revoke = Mock(), Mock()
            for _attempt in range(2):  # Two deliberate independent render actions.
                worker = workflow.FinalizationWorker(
                    [plan], "", "", wait, revoke, False, local_reports=True,
                )
                with (
                    patch.object(workflow, "analyze_session", return_value=self._analysis(True, False)),
                    patch.multiple(workflow, flight_delivery=delivery, flight_report=report),
                ):
                    worker.run()
                self.assertEqual("completed", worker.snapshot().phase)
                self.assertEqual(worker.snapshot().total, worker.snapshot().done)
                self.assertFalse(worker.request_revoke())
            self.assertEqual(0, len(list(old.parent.glob("manual-*"))))
            self.assertEqual(4, len(list(old.parent.glob("* - v*.pdf"))))
            self.assertEqual(b"previous verified PDF", old.read_bytes())
            self.assertEqual("raw telemetry fixture\n", raw.read_text(encoding="utf-8"))
            self.assertEqual(before, (plan.directory / "completion.json").read_bytes())
            self.assertFalse(plan.completed)
            wait.assert_not_called()
            revoke.assert_not_called()
            delivery.check_report_capability.assert_not_called()
            delivery.deliver_report.assert_not_called()

    def test_watched_linked_upload_retries_a_durable_new_revision(self) -> None:
        """Keep a freshly rendered revision after a linked delivery outage.

        Returns:
            None: Retry sends identical files to the captured linked transport
                without starting Finish or touching the original completion.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "archived", ("en", "cs"))
            plan.save()
            (plan.directory / "session.json").write_text(
                json.dumps({"recording_ended": True}), encoding="utf-8",
            )
            original = (plan.directory / "completion.json").read_bytes()
            linked = SimpleNamespace(
                binding=lambda: "b" * 64, report_request=Mock(),
            )
            self.assertNotEqual(plan.binding, linked.binding())
            watched = workflow.WatchedReportTarget("Evening flights", linked_target=linked)
            transport, report = self._report_modules()
            transport.deliver_report.side_effect = OSError("Offline after local render")
            drain, revoke = Mock(), Mock()
            worker = workflow.FinalizationWorker(
                [plan], "", "", drain, revoke, False,
                local_reports=True, watched_target=watched,
            )
            with (
                patch.object(workflow, "analyze_session", return_value=self._analysis(True, False)),
                patch.multiple(workflow, flight_delivery=transport, flight_report=report),
            ):
                worker.run()
            self.assertEqual("error", worker.snapshot().phase)
            revision = worker.saved_revision
            self.assertIsNotNone(revision)
            self.assertEqual(set(plan.languages), set(revision.files))
            contents = {file: file.read_bytes() for file in revision.files.values()}
            result = json.loads((plan.directory / "manual-report.json").read_text(encoding="utf-8"))
            self.assertEqual("completed", result["phase"])

            transport.deliver_report.reset_mock()
            transport.deliver_report.side_effect = lambda *args, **options: {
                "id": "a" * 32, "sha256": options["expected_sha256"],
            }
            retry = workflow.FinalizationWorker(
                [plan], "", "", drain, revoke, False,
                saved_revisions=(revision,), watched_target=watched,
            )
            with (
                patch.multiple(workflow, flight_delivery=transport, flight_report=report),
                patch.object(workflow, "analyze_session") as analyze,
            ):
                retry.run()
            self.assertEqual("completed", retry.snapshot().phase)
            self.assertEqual(retry.snapshot().total, retry.snapshot().done)
            self.assertEqual(contents, {file: file.read_bytes() for file in contents})
            self.assertEqual(2, transport.deliver_report.call_count)
            for call in transport.deliver_report.call_args_list:
                self.assertEqual(("", ""), call.args[:2])
                self.assertEqual(revision.report_id, call.args[5])
                self.assertIs(linked.report_request, call.kwargs["request"])
            analyze.assert_not_called()
            drain.assert_not_called()
            revoke.assert_not_called()
            self.assertEqual(original, (plan.directory / "completion.json").read_bytes())

    def test_local_generation_refuses_active_or_empty_session(self) -> None:
        """Preserve live data and reject an empty stopped report explicitly.

        Returns:
            None: No renderer runs and no completion receipt changes; only a
                validated stopped session may retain a local failure document.
        """
        for ended in (False, True):
            with self.subTest(ended=ended), tempfile.TemporaryDirectory() as temporary:
                plan = self._plan(Path(temporary) / "flight")
                plan.save()
                (plan.directory / "session.json").write_text(
                    json.dumps({"recording_ended": ended}), encoding="utf-8"
                )
                before = (plan.directory / "completion.json").read_bytes()
                worker = workflow.FinalizationWorker(
                    [plan], "", "", Mock(), Mock(), False, local_reports=True,
                )
                with patch.object(workflow, "analyze_session", return_value=self._analysis(False)) as analyze:
                    worker.run()
                self.assertEqual("error", worker.snapshot().phase)
                self.assertEqual(before, (plan.directory / "completion.json").read_bytes())
                self.assertFalse((plan.directory / "reports").exists())
                if ended:
                    state = json.loads((plan.directory / "manual-report.json").read_text(encoding="utf-8"))
                    self.assertIn("No recorded telemetry", state["error"])
                else:
                    analyze.assert_not_called()
                    self.assertFalse((plan.directory / "manual-report.json").exists())

    def test_local_cancellation_keeps_completed_editions(self) -> None:
        """Cancel between report editions without removing a finished PDF.

        Returns:
            None: One rendered edition remains recoverable, cancellation is
                recorded, and remote completion remains pending.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = self._plan(Path(temporary) / "flight", ("en", "cs"))
            plan.save()
            (plan.directory / "session.json").write_text(
                json.dumps({"recording_ended": True}), encoding="utf-8"
            )
            worker = workflow.FinalizationWorker(
                [plan], "", "", Mock(), Mock(), False, local_reports=True,
            )
            _delivery, report = self._report_modules()

            def render_then_cancel(
                analysis: SimpleNamespace, language: str, destination: Path,
                _maps: tuple[bytes, bytes],
            ) -> Path:
                """Write the first edition and cancel before the next starts.

                Args:
                    analysis (SimpleNamespace): Normalized fixture analysis.
                    language (str): Current requested edition.
                    destination (Path): Unique revision PDF destination.
                    _maps (tuple[bytes, bytes]): Prepared fixture map bytes.

                Returns:
                    Path: The completed first edition, retained after cancellation.
                """
                result = self._render_report(analysis, language, destination)
                worker.cancel.set()
                return result

            report.render_report.side_effect = render_then_cancel
            with (
                patch.object(workflow, "analyze_session", return_value=self._analysis()),
                patch.multiple(workflow, flight_report=report),
            ):
                worker.run()
            self.assertEqual("cancelled", worker.snapshot().phase)
            self.assertEqual(1, len(list(plan.directory.glob("reports/* - v*.pdf"))))
            self.assertFalse(SessionPlan.load(plan.directory).completed)

    def test_local_reports_refuse_redirected_output_without_touching_target(self) -> None:
        """Reject a report-folder symlink before any local result is persisted.

        Returns:
            None: A redirected output remains untouched; systems without
                symlink privileges skip this filesystem-specific fixture.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            plan = self._plan(root / "flight")
            external = root / "external"
            external.mkdir()
            try:
                (plan.directory / "reports").symlink_to(external, target_is_directory=True)
            except OSError:
                self.skipTest("Symlink creation is unavailable on this runner.")
            worker = workflow.FinalizationWorker(
                [plan], "", "", Mock(), Mock(), False, local_reports=True,
            )
            worker.run()
            self.assertEqual("error", worker.snapshot().phase)
            self.assertIn("redirect", worker.snapshot().error)
            self.assertEqual([], list(external.iterdir()))
            self.assertFalse((plan.directory / "manual-report.json").exists())


if __name__ == "__main__":
    unittest.main()
