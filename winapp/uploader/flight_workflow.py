# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/flight_workflow.py
# Module Type: Flight Finalization Service
# Purpose: Generate reports, finalize delivery or explicitly abandon a flight.
# Responsibilities:
#   - Run recoverable analysis, report and delivery tasks off the GUI thread.
#   - Expose measured progress without inventing a completion deadline.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Cancellable local PDF revisions and connection-bound Stop/Revoke reports."""

import hashlib
import json
import re
import stat
import threading
import time
import uuid
from dataclasses import dataclass, replace
from datetime import datetime, timezone
from pathlib import Path
from typing import Callable

from uploader import flight_delivery
from uploader.flight_data import FlightAnalysis, analyze_session
from uploader.flight_render import render_report_variants
from uploader.flight_jobs import (
    REPORT_LANGUAGES, ReportRevision, SessionPlan, connection_binding,
    read_document, report_revisions,
    allocate_report_revision,
)
from uploader.models import JsonValue
from uploader.mode_coordinator import CoordinatedWork, GuiModeOwner, ModeConfigPort
from uploader.state_store import atomic_write_json
from uploader.linked_upload import LinkedUploadTarget

try:
    from uploader import flight_report
except ImportError:
    # Source mode without optional rendering libraries can still use
    # the app, repair dependencies and deliver already generated PDFs.
    flight_report = None

# Let graceful requests finish while retaining state on slow/disconnected hosts.
# Type: float; Units: seconds; Scope: one finalization operation.
# Consumers: FinalizationWorker and the GUI's worker-drain callback.
# Rationale: five minutes covers normal file stabilization and bounded API waits.
FINALIZATION_DRAIN_SECONDS = 300.0
# Purpose: Bound retained saved-report receipt state before parsing or rewriting.
# Type: int. Units: UTF-8 bytes. Scope: one flight's upload-receipts.json.
# Consumers: FinalizationWorker.upload_saved_reports. Rationale: 1 MiB retains
# thousands of compact delivery receipts while preventing unbounded local reads.
FLIGHT_REPORT_RECEIPTS_MAX_BYTES = 1024 * 1024


def _unique_receipt_object(
    pairs: list[tuple[str, JsonValue]],
) -> dict[str, JsonValue]:
    """Reject duplicate members while decoding retained receipt JSON.

    Args:
        pairs (list[tuple[str, JsonValue]]): Object members in source order.

    Returns:
        dict[str, JsonValue]: The decoded object when every member is unique.

    Raises:
        ValueError: A member name occurs more than once.
    """
    result: dict[str, JsonValue] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("Saved PDF receipt document has duplicate fields.")
        result[key] = value
    return result


def _read_saved_report_receipts(path: Path, *, allow_missing: bool = False) -> dict[str, JsonValue]:
    """Read one bounded, locally owned receipt document before use or after write.

    Args:
        path (Path): Exact receipt sidecar in the retained flight directory.
        allow_missing (bool): Permit an empty first delivery with no sidecar yet.

    Returns:
        dict[str, JsonValue]: Unique-key receipt document or an empty initial state.

    Raises:
        ValueError: The sidecar is redirected, out of bounds, unreadable or malformed.
    """
    try:
        info = path.lstat()
    except FileNotFoundError as error:
        if allow_missing:
            return {}
        raise ValueError('Saved PDF receipts need recovery.') from error
    except OSError as error:
        raise ValueError('Saved PDF receipts need recovery.') from error
    if (not stat.S_ISREG(info.st_mode)
            or getattr(info, 'st_file_attributes', 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT):
        raise ValueError('Saved PDF receipts cannot redirect outside their session.')
    try:
        with path.open('rb') as source:
            payload = source.read(FLIGHT_REPORT_RECEIPTS_MAX_BYTES + 1)
        if len(payload) > FLIGHT_REPORT_RECEIPTS_MAX_BYTES:
            raise ValueError('Saved PDF receipts exceed their recovery limit.')
        decoded = json.loads(payload.decode('utf-8'), object_pairs_hook=_unique_receipt_object)
    except (OSError, ValueError, RecursionError) as error:
        raise ValueError('Saved PDF receipts need recovery.') from error
    if not isinstance(decoded, dict):
        raise ValueError('Saved PDF receipts need recovery.')
    return decoded


@dataclass
class FlightProgress:
    """Describe completed tasks and observed transfer time for the GUI."""

    phase: str = "idle"
    detail: str = ""
    done: int = 0
    total: int = 0
    started: float = 0.0
    phase_started: float = 0.0
    bytes_done: int = 0
    bytes_total: int = 0
    eta_seconds: float | None = None
    error: str = ""
    can_cancel: bool = True
    render_session: str = ""
    rendering_languages: tuple[str, ...] = ()
    rendered_languages: tuple[str, ...] = ()


@dataclass(frozen=True, repr=False)
class WatchedReportTarget:
    """Capture a verified report destination, display name and request authority.

    The legacy folder may be unknown until inventory validates the captured key.
    The GUI host supplies exactly one transport for the confirmed destination.
    """

    label: str
    upload_url: str = ""
    api_key: str = ""
    gallery_folder: str | None = None
    gui_admission: tuple[GuiModeOwner, ModeConfigPort] | None = None
    linked_target: LinkedUploadTarget | None = None

    def binding(self) -> str:
        """Identify one exact destination for retaining and retrying delivery.

        Returns:
            str: Non-secret fingerprint of the linked gallery or legacy key.
        """
        if self.linked_target is not None:
            return self.linked_target.binding()
        return connection_binding(self.upload_url, self.api_key)


class FinalizationWorker(threading.Thread):
    """Render/upload PDFs, finalize delivery or retain an abandoned flight."""

    def __init__(
        self,
        plans: list[SessionPlan],
        upload_url: str,
        api_key: str,
        wait_for_workers: Callable[[threading.Event, float], None],
        revoke: Callable[[], None],
        wants_revoke: bool,
        local_reports: bool = False,
        emit: Callable[[str, str], None] | None = None,
        saved_revision: ReportRevision | None = None,
        target_gallery: str = "",
        saved_revisions: tuple[ReportRevision, ...] = (),
        forget: Callable[[], None] | None = None,
        gui_admission: tuple[GuiModeOwner, ModeConfigPort] | None = None,
        require_gui_admission: bool = False,
        abandon_local: bool = False,
        config_generation: object | None = None,
        linked_target: LinkedUploadTarget | None = None,
        watched_target: WatchedReportTarget | None = None,
    ) -> None:
        """Capture connection-bound finalization or one independent local source.

        Args:
            plans (list[SessionPlan]): Pending sessions for the captured key,
                or one historical session for independent PDF generation/upload.
            upload_url (str): Saved canonical endpoint, empty in local mode.
            api_key (str): Saved key held in memory, empty in local mode.
            wait_for_workers (Callable[[threading.Event, float], None]): Drain
                accepted workers or raise before its monotonic deadline;
                ignored in local mode.
            revoke (Callable[[], None]): Send revocation and queue its GUI result;
                never called in local mode.
            wants_revoke (bool): Explicit Finish click or direct Revoke
                confirmation authorizing this app session's final barrier.
            local_reports (bool): Render one stopped session locally without
                draining workers, uploading, changing receipts or revoking.
            emit (Callable[[str, str], None] | None): Optional thread-safe
                activity sink receiving severity and phase/session details.
            saved_revision (ReportRevision | None): Retained edition files to
                upload independently; None uses ordinary finish/local rendering.
            target_gallery (str): Confirmed gallery folder for saved-PDF upload.
            saved_revisions (tuple[ReportRevision, ...]): Explicit edition
                selections across retained revisions of the same session;
                when empty, saved_revision supplies the single-revision input.
            forget (Callable[[], None] | None): Queue local credential cleanup
                after explicit abandonment; None uses ordinary finalization.
                Abandonment stops workers without requiring delivery or revoke.
            gui_admission (tuple[GuiModeOwner, ModeConfigPort] | None): Host
                owner and port bound to this worker's captured configuration.
            require_gui_admission (bool): Refuse GUI remote work when no exact
                host admission was supplied; local-only callers may omit it.
            abandon_local (bool): Close accepted local work after producers
                stop, retaining photos, reports and all credentials.
            config_generation (object{} | None): ConfigStore generation token
                with no inspected attributes; compare object identity only.
                Captured on Tk for exact post-revocation cleanup, or None for
                non-GUI workers and operations without key cleanup.
            linked_target (LinkedUploadTarget | None): Captured upload-scoped
                account/gallery target for linked PDF delivery; None uses the
                established legacy or explicitly local workflow.
            watched_target (WatchedReportTarget | None): Active Watcher
                destination for explicit archive delivery, after generating a
                local revision or using selected retained editions.

        Returns:
            None: Initializes an idle, cancellable finalization thread.

        Raises:
            ValueError: An independent PDF task has multiple sessions, requests
                revocation, mixes modes or lacks a confirmed upload destination.
                Abandonment cannot be combined with another completion mode.
        """
        super().__init__(name="FlightFinalization", daemon=True)
        self.watched_target = watched_target
        if watched_target is not None:
            if (wants_revoke or abandon_local or forget is not None
                    or upload_url or api_key or gui_admission is not None
                    or linked_target is not None or target_gallery
                    or not (local_reports or saved_revision or saved_revisions)):
                raise ValueError("Watched report delivery requires an independent PDF task.")
            upload_url = watched_target.upload_url
            api_key = watched_target.api_key
            gui_admission = watched_target.gui_admission
            linked_target = watched_target.linked_target
            target_gallery = watched_target.label
            require_gui_admission = linked_target is None
            if linked_target is None and not (upload_url and api_key and gui_admission):
                raise ValueError("Watched legacy report delivery requires a captured key.")
        self.plans = plans
        self.upload_url = upload_url
        self.api_key = api_key
        self.gui_admission = gui_admission
        self.require_gui_admission = require_gui_admission
        self._gui_work: CoordinatedWork | None = None
        self._revocation_cleanup_pending = False
        self.server_revocation_confirmed = False
        self.config_generation = config_generation
        self.linked_target = linked_target
        if linked_target is not None and (
            upload_url or api_key or gui_admission is not None or wants_revoke
            or (watched_target is None
                and any(plan.binding != linked_target.binding() for plan in plans))
        ):
            raise ValueError('Linked reports require the original captured gallery.')
        self.wait_for_workers = wait_for_workers
        self.revoke = revoke
        self.wants_revoke = wants_revoke
        self.local_reports = local_reports
        self.forget = forget
        self.abandonment = abandon_local or forget is not None
        self.emit = emit
        self.saved_revisions = saved_revisions or ((saved_revision,) if saved_revision else ())
        self.saved_revision = self.saved_revisions[0] if self.saved_revisions else None
        self.saved_upload = bool(self.saved_revisions)
        self.target_gallery = target_gallery
        self.local_result: dict[str, JsonValue] | None = None
        if self.abandonment and (
            local_reports or self.saved_upload or wants_revoke
            or (abandon_local and forget is not None)
        ):
            raise ValueError("Abandonment requires local cleanup without delivery or revoke.")
        if local_reports and (len(plans) != 1 or wants_revoke):
            raise ValueError("Local PDF creation requires one session and no revoke.")
        if self.saved_upload and (
            len(plans) != 1 or wants_revoke or local_reports or not target_gallery
        ):
            raise ValueError("Saved PDF upload requires one session and a confirmed gallery.")
        self.cancel = threading.Event()
        self._lock = threading.RLock()
        now = time.monotonic()
        # Drain + analysis and two tasks per selected edition + final endpoint.
        tasks = 1 + sum(
            1 + (len(plan.languages) * 2 if plan.reports_enabled else 0)
            for plan in plans
        ) + int(wants_revoke)
        if local_reports:
            tasks = 1 + len(plans[0].languages)
            if watched_target is not None:
                tasks += 1 + len(plans[0].languages)
        if self.saved_upload:
            tasks = 1 + sum(len(item.files) for item in self.saved_revisions)
        if self.abandonment:
            # Stop barrier and one durable decision per plan, then key cleanup
            # only for explicit legacy abandonment.
            tasks = 1 + len(plans) + int(self.forget is not None)
        self._progress = FlightProgress(
            total=tasks, started=now, phase_started=now
        )
        self.server_request_sent = False

    def snapshot(self) -> FlightProgress:
        """Copy progress safely without allowing Tk to read worker-owned state.

        Returns:
            FlightProgress: An immutable-by-convention copy of current counters.
        """
        with self._lock:
            return replace(self._progress)

    def is_ordinary_finish(self) -> bool:
        """Identify the exact non-revoking Finish intent owned by this worker.

        Returns:
            bool: True for ordinary Finish, including its completed result;
                False for revoke, abandonment, report-only, or canceled work.
        """
        with self._lock:
            return bool(
                not self.wants_revoke and not self.abandonment
                and not self.local_reports and not self.saved_upload
                and self.watched_target is None and not self.cancel.is_set()
            )

    def update(self, phase: str, detail: str = "", advance: bool = False) -> None:
        """Publish a phase transition and optionally acknowledge one task.

        Args:
            phase (str): Stable localized phase key.
            detail (str): Human-readable current unit or response information.
            advance (bool): Whether a required task has completed successfully.

        Returns:
            None: Progress snapshot is replaced under the lifecycle lock.
        """
        with self._lock:
            changed = phase != self._progress.phase or detail != self._progress.detail
            if phase != self._progress.phase:
                self._progress.phase_started = time.monotonic()
                self._progress.bytes_done = 0
                self._progress.bytes_total = 0
                self._progress.eta_seconds = None
            self._progress.phase = phase
            self._progress.detail = detail
            if advance:
                self._progress.done += 1
        if self.emit is not None and (changed or advance):
            level = "error" if phase == "error" else "info"
            sessions = ",".join(plan.session_id for plan in self.plans)
            try:
                self.emit(
                    level,
                    f"[flight-report] session={sessions}; phase={phase}; {detail}",
                )
            except Exception:
                pass

    def request_revoke(self) -> bool:
        """Join an existing Stop with a newly confirmed final revoke step.

        Returns:
            bool: True when attached before operation completion; False for
                independent PDF tasks, abandonment or closed admission.
        """
        with self._lock:
            if (
                self.local_reports or self.saved_upload or self.abandonment
                or (self.gui_admission is not None and not self.wants_revoke)
                or not self.is_alive()
                or self._progress.phase in {"completed", "error", "cancelled", "saving_key"}
            ):
                return False
            if not self.wants_revoke:
                self.wants_revoke = True
                self._progress.total += 1
            return True

    def cancel_revoke(self) -> bool:
        """Withdraw irreversible consent while accepted work still completes.

        Returns:
            bool: False after server submission; True when consent was withdrawn.
        """
        with self._lock:
            if self.server_request_sent:
                return False
            if self.wants_revoke:
                self._progress.total -= 1
            self.wants_revoke = False
            return True

    def cancel_drain_for_terminal_retention(self) -> bool:
        """Fence downstream analysis and delivery before a local terminal write.

        Returns:
            bool: True if this live operation still owned the drain phase.
        """
        with self._lock:
            if (self.cancel.is_set() or self.server_request_sent or not self.is_alive()
                    or self._progress.phase != 'draining' or self.abandonment):
                return False
            self.cancel.set()
            return True

    def transfer_progress(self, done: int, total: int) -> None:
        """Publish actual bytes and a transfer-only remaining-time estimate.

        Args:
            done (int): Acknowledged or transmitted bytes reported by transport.
            total (int): Known total bytes for the current PDF transfer.

        Returns:
            None: Unknown duration remains None until observed throughput exists.
        """
        with self._lock:
            elapsed = time.monotonic() - self._progress.phase_started
            self._progress.bytes_done = max(0, done)
            self._progress.bytes_total = max(0, total)
            self._progress.eta_seconds = (
                (total - done) * elapsed / done
                if done > 0 and total > done and elapsed > 0 else None
            )

    def check_cancelled(self) -> None:
        """Refuse new dependent work after explicit operation cancellation.

        Returns:
            None: The operation may proceed.

        Raises:
            InterruptedError: Cancellation retains all durable work for retry.
        """
        if self.cancel.is_set():
            raise InterruptedError(
                "Local PDF creation cancelled; saved reports retained."
                if self.local_reports else
                "Saved PDF upload cancelled; acknowledged reports retained."
                if self.saved_upload else
                "Abandonment cancelled; local key retained."
                if self.abandonment else
                "Revocation cancelled; pending work retained."
            )

    def run(self) -> None:
        """Complete durable tasks or abandon pending delivery locally.

        Returns:
            None: Success, failure or cancellation is retained in progress/state.
                Abandonment retains files and awaits GUI credential persistence
                only when legacy key cleanup was requested.
        """
        try:
            if self.local_reports:
                revision = self.generate_local_reports()
                if self.watched_target is None:
                    self.update("completed", str(self.plans[0].directory / "reports"))
                    return
                # Only a durable rendered revision becomes eligible for
                # delivery. A later failure leaves those same files retryable.
                self.saved_revision = revision
                self.saved_revisions = (revision,)
            if self.gui_admission is not None:
                owner, port = self.gui_admission
                self._gui_work = owner.acquire(
                    'legacy_revoke' if self.wants_revoke else 'legacy', port,
                )
            elif self.require_gui_admission:
                raise RuntimeError('Flight report connection could not be verified.')
            if self.abandonment:
                self.update("draining")
                self.wait_for_workers(
                    self.cancel, time.monotonic() + FINALIZATION_DRAIN_SECONDS
                )
                self.check_cancelled()
                self.update("abandoning", advance=True)
                for pending in self.plans:
                    # The cancelled predecessor may have saved a receipt while
                    # stopping. Reload after it exits; never overwrite that work.
                    plan = SessionPlan.load(pending.directory)
                    if not plan.completed:
                        plan.abandoned = True
                        plan.completed = True
                        plan.error = "Explicitly abandoned; local files retained."
                        plan.save()
                    self.update("abandoning", plan.session_id, advance=True)
                if self.forget is None:
                    self.update("completed")
                    return
                # Publish before queuing the event: a fast Tk acknowledgement
                # must never be overwritten with an unfinished cleanup phase.
                self.update("saving_key")
                self.forget()
                return
            if self.saved_upload or self.local_reports:
                self.upload_saved_reports()
                return
            self.update("draining")
            self.wait_for_workers(
                self.cancel, time.monotonic() + FINALIZATION_DRAIN_SECONDS
            )
            with self._lock:
                self.check_cancelled()
                phase = (
                    "analyzing"
                    if any(
                        plan.reports_enabled and not plan.abandoned
                        for plan in self.plans
                    ) else "closing_session"
                )
                self.update(phase, advance=True)
            for plan in self.plans:
                phase = (
                    "analyzing"
                    if plan.reports_enabled and not plan.abandoned
                    else "closing_session"
                )
                with self._lock:
                    self.check_cancelled()
                    self.update(phase, plan.session_id)
                try:
                    self.finish_plan(plan)
                except Exception as exc:
                    plan.error = str(exc)
                    plan.save()
                    raise
            # A confirmed Revoke can join while an ordinary Stop renders PDFs.
            # Hold the admission lock from final intent validation to submission.
            while True:
                with self._lock:
                    intent = self.wants_revoke
                if intent:
                    self.wait_for_workers(
                        self.cancel,
                        time.monotonic() + FINALIZATION_DRAIN_SECONDS,
                    )
                with self._lock:
                    self.check_cancelled()
                    if intent != self.wants_revoke:
                        continue
                    if intent:
                        self.server_request_sent = True
                        self._progress.can_cancel = False
                        self.update("revoking")
                        submit = True
                    else:
                        self.update("completed")
                        self._progress.done = self._progress.total
                        submit = False
                    break
            if submit:
                # Native/network waits never hold the snapshot/Tk polling lock.
                self._revocation_cleanup_pending = self._gui_work is not None
                self.revoke()
                with self._lock:
                    # A fast GUI acknowledgement may already have completed
                    # durable cleanup while the transport callback returned.
                    if self._progress.phase == "revoking":
                        self.update("saving_key")
        except InterruptedError as exc:
            if not self.server_revocation_confirmed:
                self._revocation_cleanup_pending = False
            if self.saved_revision is None:
                self.save_local_result("cancelled", str(exc))
            self.update("cancelled", str(exc))
        except Exception as exc:
            if not self.server_revocation_confirmed:
                self._revocation_cleanup_pending = False
            detail = str(exc)
            if isinstance(exc, ModuleNotFoundError) and exc.name in {
                "reportlab", "pypdf", "PIL",
            }:
                # Source launches can use a different interpreter from the
                # installer. Keep recovery tied to that executable and retain
                # recorded data instead of treating missing packages as damage.
                detail = "pdf_dependency_missing:" + str(exc.name)
            if self.saved_revision is None:
                self.save_local_result("error", f"{type(exc).__name__}: {detail}")
            with self._lock:
                self.update("error", detail)
                self._progress.error = detail
        finally:
            if self._gui_work is not None and not self._revocation_cleanup_pending:
                self._gui_work.close()

    def confirm_server_revocation(self) -> None:
        """Retain positive server confirmation before queuing local cleanup.

        Returns:
            None: Records the response only for an already submitted revoke.
        Raises:
            RuntimeError: This operation did not submit revocation.
        """
        with self._lock:
            if not self.wants_revoke or not self.server_request_sent:
                raise RuntimeError('Revocation confirmation is unavailable.')
            self.server_revocation_confirmed = True

    def revocation_work(self) -> CoordinatedWork:
        """Expose the exact live work ticket for atomic GUI cleanup handoff.

        Returns:
            CoordinatedWork: Server-confirmed legacy_revoke lifetime belonging
                to this operation, never a newly acquired replacement ticket.
        Raises:
            RuntimeError: Confirmation, ownership or the retained fence is absent.
        """
        with self._lock:
            if (not self.server_revocation_confirmed
                    or not self._revocation_cleanup_pending
                    or self._gui_work is None
                    or self._gui_work.kind != 'legacy_revoke'):
                raise RuntimeError('Revocation cleanup is unavailable.')
            return self._gui_work

    @property
    def local_cleanup_pending(self) -> bool:
        """Observe a confirmed cleanup still owning its original work fence.

        Returns:
            bool: True only while retryable local cleanup retains its ticket.
        """
        with self._lock:
            return self.server_revocation_confirmed and self._revocation_cleanup_pending

    def _request_options(self) -> dict[str, Callable[[], None]]:
        """Return the live host checkpoint for a report HTTP attempt.

        Returns:
            dict[str, Callable[[], None]]: The before_request callback, or an
                empty mapping for established non-GUI callers. Linked work uses
                cancellation while its captured session checks live authority.

        Raises:
            RuntimeError: A required GUI work lifetime was not admitted.
        """
        if self._gui_work is not None:
            return {'before_request': self._gui_work.checkpoint}
        if self.linked_target is not None:
            return {'before_request': self.check_cancelled}
        if self.require_gui_admission:
            raise RuntimeError('Flight report connection could not be verified.')
        return {}

    def save_local_result(self, phase: str, error: str = "") -> None:
        """Persist local render progress separately from remote delivery state.

        Args:
            phase (str): Local generation phase or terminal result.
            error (str): Factual failure detail, empty after success.

        Returns:
            None: Updates manual-report.json only after source validation;
                persistence failure is logged without hiding the original error.

        Raises:
            OSError: Nonterminal progress cannot be written to durable storage.
            ValueError: Nonterminal progress cannot be serialized safely.
        """
        if self.local_result is None:
            return
        self.local_result["phase"] = phase
        self.local_result["error"] = error
        try:
            atomic_write_json(
                self.plans[0].directory / "manual-report.json", self.local_result
            )
        except (OSError, ValueError) as exc:
            if phase not in {"error", "cancelled"}:
                raise
            if self.emit is not None:
                try:
                    self.emit("error", f"[flight-report] Cannot save render result: {exc}")
                except Exception:
                    pass

    def render_editions(
        self, plan: SessionPlan, analysis: FlightAnalysis, edition: ReportRevision,
    ) -> dict[str, Path]:
        """Render a reserved language set concurrently with parent-owned progress.

        Args:
            plan (SessionPlan): Exact session owning this render batch.
            analysis (FlightAnalysis): Immutable serializable flight analysis.
            edition (ReportRevision): Parent-reserved language paths and identity.
        Returns:
            dict[str, Path]: All successful editions in requested order after the
                process barrier; local completed files are journaled as they finish.
        Raises:
            Exception: Rendering, persistence or cancellation failed after the
                coordinator drained children and retained completed files.
        """
        completed: dict[str, Path] = {}
        with self._lock:
            self._progress.render_session = plan.session_id
            self._progress.rendering_languages = ()
            self._progress.rendered_languages = ()
        self.save_local_result("generating")

        def started(language: str) -> None:
            """Publish one admitted child on the parent worker thread.

            Args:
                language (str): Supported language whose render was submitted.
            Returns:
                None: Adds the language to concurrent progress without Tk access.
            """
            with self._lock:
                self._progress.rendering_languages += (language,)
                detail = ", ".join(code.upper() for code in self._progress.rendering_languages)
            self.update("generating", detail)

        def finished(language: str, pdf: Path) -> None:
            """Journal an atomic completed PDF even while other children finish.

            Args:
                language (str): Supported completed language.
                pdf (Path): Verified PDF at its reserved destination.
            Returns:
                None: Updates only parent-owned local persistence and progress.
            """
            completed[language] = pdf
            with self._lock:
                self._progress.rendering_languages = tuple(
                    code for code in self._progress.rendering_languages
                    if code != language
                )
                self._progress.rendered_languages = tuple(
                    code for code in edition.files if code in completed
                )
            if self.local_result is not None:
                directory = plan.directory
                self.local_result["files"] = [
                    str(completed[code].relative_to(directory))
                    for code in edition.files if code in completed
                ]
                self.save_local_result("generating")
            self.update("generating", language.upper(), advance=True)

        if flight_report is None:
            raise RuntimeError("PDF generation requires Pillow and ReportLab.")
        return render_report_variants(
            analysis, edition.files, self.cancel, started, finished,
            prepare_maps=flight_report.prepare_report_maps,
            render=flight_report.render_report,
        )

    def generate_local_reports(self) -> ReportRevision:
        """Render a fresh local revision from a stopped immutable raw session.

        Returns:
            ReportRevision: Fresh readable flat revision with selected PDFs,
                preserving raw data, earlier PDFs and every delivery receipt.

        Raises:
            ValueError: Source paths, languages or session state are unsafe.
            RuntimeError: No recorded samples exist in this stopped session.
            InterruptedError: Cancellation retains already rendered editions.
            OSError: Analysis or local rendering cannot read/write its files.
        """
        plan = self.plans[0]
        directory = plan.directory
        if directory.is_symlink() or directory.resolve().parent != directory.parent.resolve():
            raise ValueError("Flight session cannot redirect outside its workspace.")
        for name in (
            "session.json", "samples.jsonl", "reports", "manual-report.json"
        ):
            path = directory / name
            if path.is_symlink() or not path.resolve().is_relative_to(directory.resolve()):
                raise ValueError(f"Flight report source cannot redirect: {name}")
        meta = read_document(directory / "session.json")
        if meta.get("recording_ended") is not True:
            raise ValueError("Finish recording before creating a local PDF.")
        if not plan.languages or any(
            language not in REPORT_LANGUAGES for language in plan.languages
        ):
            raise ValueError("Select at least one supported PDF language.")
        revision = "manual-" + uuid.uuid4().hex
        self.local_result = {
            "schema_version": 1,  # First independent local-render result format.
            "started_utc": datetime.now(timezone.utc).isoformat(),
            "revision": revision,
            "languages": list(plan.languages),
            "files": [],
            "phase": "analyzing",
            "error": "",
        }
        self.save_local_result("analyzing")
        # Publish analysis before touching telemetry so the UI and Force Finish
        # admission reflect the owner that may still be reading local files.
        self.update("analyzing", plan.session_id)
        self.check_cancelled()
        analysis = analyze_session(directory)
        if not analysis.samples:
            raise RuntimeError("No recorded telemetry; no empty PDF was created.")
        self.update("analyzing", plan.session_id, advance=True)
        edition = allocate_report_revision(
            directory, plan.session_id + "-" + revision, plan.languages,
        )
        self.render_editions(plan, analysis, edition)
        self.check_cancelled()
        self.save_local_result("completed")
        return edition

    def upload_saved_reports(self) -> None:
        """Upload selected retained editions to the explicitly captured gallery.

        Returns:
            None: Saves separate checksum receipts after server reconciliation;
                never renders, changes the original plan or revokes any key.

        Raises:
            ValueError: Selected paths or the confirmed gallery changed.
            RuntimeError: The gallery does not support report delivery.
            InterruptedError: Cancellation retains acknowledged editions.
            OSError: Local receipts or the network are unavailable.
        """
        plan = self.plans[0]
        if not self.saved_revisions:
            raise ValueError("Select a retained PDF revision.")
        self.check_cancelled()
        meta = read_document(plan.directory / "session.json")
        if meta.get("recording_ended") is not True:
            raise ValueError("Finish recording before uploading saved PDFs.")
        catalog = {item.report_id: item for item in report_revisions(plan.directory)}
        for revision in self.saved_revisions:
            current = catalog.get(revision.report_id)
            if current is None or not revision.files or any(
                current.files.get(language) != path
                for language, path in revision.files.items()
            ):
                raise ValueError("Saved PDF selection changed; refresh the report list.")
        self.update("uploading", self.target_gallery)
        gallery_folder = self.target_gallery
        receipt_path = plan.directory / "upload-receipts.json"
        temporary_receipt = receipt_path.with_name(receipt_path.name + ".tmp")
        if receipt_path.is_symlink() or temporary_receipt.is_symlink():
            raise ValueError("Saved PDF receipts cannot redirect outside their session.")
        state = _read_saved_report_receipts(receipt_path, allow_missing=True)
        receipts = state.get("receipts", {})
        if not isinstance(receipts, dict):
            raise ValueError("Saved PDF upload receipts need recovery.")
        binding = (self.watched_target.binding() if self.watched_target
                   else connection_binding(self.upload_url, self.api_key))
        request = self.linked_target.report_request if self.linked_target else None
        editions = [
            (revision, language, pdf) for revision in self.saved_revisions
            for language, pdf in revision.files.items()
        ]
        prepared_editions: list[tuple[ReportRevision, str, Path, str, int, str | None]] = []
        for revision, language, pdf in editions:
            self.check_cancelled()
            checksum, size = flight_delivery.flight_report_digest(pdf)
            receipt_key = binding + ":" + revision.report_id + ":" + language
            expected_id = None
            if receipt_key in receipts:
                prior = receipts[receipt_key]
                identifier = prior.get('id') if isinstance(prior, dict) else None
                if (not isinstance(prior, dict)
                        or prior.get('report_id') != revision.report_id
                        or prior.get('language') != language
                        or prior.get('sha256') != checksum
                        or not isinstance(identifier, str)
                        or re.fullmatch(r'[a-f0-9]{32}', identifier) is None):
                    raise ValueError('Saved PDF receipt identity conflicts; review is required.')
                expected_id = identifier
            prepared_editions.append((revision, language, pdf, checksum, size, expected_id))
        if self.linked_target is None:
            expected = (self.watched_target.gallery_folder if self.watched_target
                        else self.target_gallery)
            verified_folder = flight_delivery.saved_report_destination(
                self.upload_url, self.api_key, expected, **self._request_options(),
            )
            if self.watched_target is not None:
                gallery_folder = verified_folder
        self.update("uploading", self.target_gallery, advance=True)
        for revision, language, pdf, checksum, size, expected_id in prepared_editions:
            self.check_cancelled()
            self.update("uploading", pdf.name + "; report_id=" + revision.report_id)
            receipt = flight_delivery.deliver_report(
                self.upload_url, self.api_key, pdf, plan.session_id, language,
                revision.report_id, self.transfer_progress, expected_sha256=checksum,
                **({"request": request} if request is not None else {}),
                **({'expected_receipt_id': expected_id} if expected_id is not None else {}),
                **self._request_options(),
            )
            if (receipt.get("sha256") != checksum
                    or flight_delivery.flight_report_digest(pdf) != (checksum, size)):
                raise RuntimeError("The selected report changed; delivery remains unconfirmed.")
            receipts[binding + ":" + revision.report_id + ":" + language] = {
                "gallery_folder": gallery_folder,
                "report_id": revision.report_id,
                "language": language,
                "sha256": receipt["sha256"],
                "id": receipt["id"],
            }
            receipt_document = {**state, "receipts": receipts}
            atomic_write_json(
                receipt_path, receipt_document, require_sync=True,
                max_bytes=FLIGHT_REPORT_RECEIPTS_MAX_BYTES,
            )
            if _read_saved_report_receipts(receipt_path) != receipt_document:
                raise OSError("Saved PDF receipt did not read back exactly.")
            self.update("uploading", pdf.name + "; acknowledged id=" + receipt["id"]
                        + "; sha256=" + receipt["sha256"], advance=True)
        self.update("completed", str(len(editions)) + " PDF(s) acknowledged by " + self.target_gallery)

    def finish_plan(self, plan: SessionPlan) -> None:
        """Analyze required editions or close a report-free flight plan.

        Args:
            plan (SessionPlan): Connection-bound pending session task manifest.

        Returns:
            None: Completed flag is written only after required receipts exist.

        Raises:
            RuntimeError: Required delivery capability is unavailable.
        """
        if not plan.reports_enabled:
            # Photo-only plans must not parse telemetry; preserve prior evidence.
            with self._lock:
                self.check_cancelled()
                self.update("closing_session", plan.session_id)
            plan.completed = True
            plan.save()
            self.update("closing_session", plan.session_id, advance=True)
            return
        if plan.abandoned:
            # Explicit abandonment keeps sources and its existing reason intact.
            with self._lock:
                self.check_cancelled()
                self.update("closing_session", plan.session_id)
            plan.completed = True
            if not plan.error:
                plan.error = "Explicitly abandoned; local files retained."
            plan.save()
            self.update("closing_session", plan.session_id, advance=True)
            return
        self.update("analyzing", plan.session_id)
        analysis = analyze_session(plan.directory)
        self.update("analyzing", plan.session_id, advance=True)
        if not analysis.samples:
            # An enabled recorder with no samples is a verified no-report result.
            plan.reports_enabled = False
            plan.completed = True
            plan.error = "No telemetry; no flight PDF generated."
            plan.save()
            return
        # An explicitly finished airborne-start, diversion or partial recording
        # still gets a report. Its analysis keeps incomplete/unknown evidence;
        # finalization completion never fabricates takeoff or landing facts.
        if flight_report is None:
            raise RuntimeError("PDF generation requires Pillow and ReportLab.")
        if (not plan.local_only and self.linked_target is None
                and not flight_delivery.check_report_capability(
            self.upload_url, self.api_key, **self._request_options(),
        )):
            raise RuntimeError(
                "Gallery does not support flight_reports_v1. Update the gallery "
                "or explicitly keep this session locally before revoking."
            )
        analysis_digest = hashlib.sha256(
            json.dumps(
                analysis.to_payload(), sort_keys=True, ensure_ascii=False,
                allow_nan=False,
            ).encode("utf-8")
        ).hexdigest()
        revision = (
            plan.session_id + "-" + str(flight_report.REPORT_TEMPLATE_VERSION)
            + "-" + analysis_digest[:16]
        )
        edition = allocate_report_revision(plan.directory, revision, plan.languages)
        outputs = self.render_editions(plan, analysis, edition)
        self.check_cancelled()
        for language in plan.languages:
            self.check_cancelled()
            pdf = outputs[language]
            self.update("uploading", language.upper())
            if plan.local_only:
                # Local reports retain the existing complete-read check without
                # imposing the server's upload size or PDF-format restrictions.
                with pdf.open("rb") as local_report:
                    while local_report.read(flight_delivery.FLIGHT_DELIVERY_CHUNK_BYTES):
                        self.check_cancelled()
            else:
                checksum, size = flight_delivery.flight_report_digest(pdf)
                self.check_cancelled()
                if plan.receipts.get(language) != checksum:
                    receipt = flight_delivery.deliver_report(
                        self.upload_url,
                        self.api_key,
                        pdf,
                        plan.session_id,
                        language,
                        revision,
                        self.transfer_progress,
                        expected_sha256=checksum,
                        **({'request': self.linked_target.report_request}
                           if self.linked_target is not None else {}),
                        **self._request_options(),
                    )
                    if (receipt.get("sha256") != checksum
                            or flight_delivery.flight_report_digest(pdf) != (checksum, size)):
                        raise RuntimeError("The local report changed; delivery remains unconfirmed.")
                    plan.receipts[language] = receipt["sha256"]
                    plan.save()
            self.update("uploading", language.upper(), advance=True)
        plan.completed = True
        plan.error = ""
        plan.save()

    def confirm_local_cleanup(
        self, error: str = "", *, retryable: bool = False,
    ) -> None:
        """Acknowledge credential persistence after revoke or local abandonment.

        Args:
            error (str): Empty after durable cleanup; otherwise recovery reason.
            retryable (bool): Retain the original ticket after a reversible
                pre-handoff refusal, without repeating server revocation.

        Returns:
            None: Reaches 100 percent only after the local key is cleared safely.
        """
        with self._lock:
            if self._revocation_cleanup_pending and not self.server_revocation_confirmed:
                raise RuntimeError('Server revocation is not confirmed.')
            self.update("error" if error else "completed", error)
            self._progress.error = error
            if not error:
                self._progress.done = self._progress.total
            keep_fence = bool(error and retryable and self._revocation_cleanup_pending)
            self._revocation_cleanup_pending = keep_fence
            if self._gui_work is not None and not keep_fence:
                self._gui_work.close()


def create_local_report_worker(
    plan: SessionPlan, *, watched_target: WatchedReportTarget | None = None,
    emit: Callable[[str, str], None] | None = None,
) -> FinalizationWorker:
    """Prepare independent PDF editions through the existing finalization owner.

    Args:
        plan (SessionPlan): Verified selected stopped flight's current plan.
        watched_target (WatchedReportTarget | None): Separately confirmed active
            destination when the operator explicitly requests PDF delivery.
        emit (Callable[[str, str], None] | None): Optional thread-safe activity
            receiver for severity and phase messages.
    Returns:
        FinalizationWorker: Unstarted owner of all four local report editions.
    """
    return FinalizationWorker(
        [replace(plan, languages=REPORT_LANGUAGES)], '', '',
        lambda _cancel, _deadline: None, lambda: None, False,
        local_reports=True, watched_target=watched_target, emit=emit,
    )
