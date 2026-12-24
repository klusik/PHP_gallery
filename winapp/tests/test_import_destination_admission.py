# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_import_destination_admission.py
# Module Type: Recovery Safety Regression
# Purpose: Refuse linked target changes when accepted import work is ambiguous.
# Responsibilities:
#   - Inspect durable job history without repairing or normalizing unknown data.
#   - Preserve exact accepted-job bindings during read-only target admission.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Portable import destination-admission tests; no server or legacy changes."""

from dataclasses import replace
import errno
import json
import hashlib
import os
import queue
import tempfile
import threading
import time
import unittest
from unittest import mock
from pathlib import Path
from typing import Callable

from uploader import http_transport
from uploader import flight_jobs, state_store
from uploader.flight_jobs import ImportBindings, connection_binding
from uploader.import_commands import read_verified_import_retry
from uploader.imports.manual_upload import (
    ManualUploadThread,
    prepare_paused_import_resume,
    prepare_running_import_recovery,
    verified_running_import_sources,
)
from uploader.mode_coordinator import GuiModeOwner, ModeConfigPort
from uploader.models import JsonValue, LINKED_UPLOAD_UNCERTAIN_REASON, ImportItem, ImportJob
from uploader.state_store import (
    JobStateStore,
    UploadStateTooLargeError,
    atomic_write_json,
    default_upload_state,
)
from uploader.watcher import state as watcher_state
from uploader.watcher.workers import watcher as watcher_worker

# Purpose: Mirror the production complete-state bound in the regression.
# Type: int; Units: bytes; Scope: one portable state-admission fixture.
# Consumers: test_valid_legacy_sized_snapshot_uses_existing_rmw_envelope.
# Rationale: The fixture must remain within the existing strict RMW envelope.
_STATE_SNAPSHOT_MAX_BYTES = 256 * 1024 * 1024
# Purpose: Make the valid fixture exceed the obsolete inspection ceiling.
# Type: int; Units: bytes; Scope: one portable state-admission fixture.
# Consumers: test_valid_legacy_sized_snapshot_uses_existing_rmw_envelope.
# Rationale: One byte over 16 MiB reproduces the false refusal boundary.
_LEGACY_HISTORY_PADDING_BYTES = 16 * 1024 * 1024 + 1
# Purpose: Keep direct Import owner fixtures single-threaded and deterministic.
# Type: int. Units: worker threads. Scope: one Import retry fixture worker.
# Consumers: ImportQueueRestartRecoveryTests.
# Rationale: One worker isolates journal admission from concurrency policy.
_TEST_IMPORT_WORKER_COUNT = 1
# Purpose: Fill the mailbox before the worker publishes terminal evidence.
# Type: int. Units: event slots. Scope: one Import completion fixture.
# Consumers: test_full_event_mailbox_retains_terminal_completion.
# Rationale: One slot proves saturation without unrelated event traffic.
_IMPORT_TERMINAL_FIXTURE_CAPACITY = 1
# Purpose: Release each held Import dispatch without delaying a healthy suite.
# Type: float. Units: seconds. Scope: one deterministic Import control fixture.
# Consumers: test_pause_and_cancel_withdraw_prepared_import_dispatch.
# Rationale: Five seconds covers worker scheduling, and normal wakeups are immediate.
_IMPORT_CONTROL_WAIT_SECONDS = 5.0
# Purpose: Repeat a representative large Import history without defining a product cap.
# Type: int; Units: item rows per job; Scope: one storage qualification fixture.
# Consumers: test_repeated_large_import_history_retains_authority_after_restart.
# Rationale: Match the existing detail-projection scale while exercising complete state growth.
_IMPORT_QUALIFICATION_ITEM_COUNT = 1000
# Purpose: Preserve repeated-job coverage in a bounded portable fixture.
# Type: int; Units: independent accepted jobs; Scope: one storage qualification fixture.
# Consumers: test_repeated_large_import_history_retains_authority_after_restart.
# Rationale: Three independent retained jobs expose cumulative snapshot rewrite costs.
_IMPORT_QUALIFICATION_JOB_COUNT = 3
# Purpose: Give each synthetic source stable nonempty identity metadata.
# Type: int; Units: bytes; Scope: one storage qualification fixture source file.
# Consumers: test_repeated_large_import_history_retains_authority_after_restart.
# Rationale: One KiB verifies content hashes without turning this into a bulk-data benchmark.
_IMPORT_QUALIFICATION_SOURCE_BYTES = 1024
# Purpose: Make a valid candidate exceed its exact prior snapshot in cap probes.
# Type: int; Units: additional UTF-8 bytes; Scope: one Import storage regression.
# Consumers: test_import_size_refusal_keeps_prior_snapshot_retryable.
# Rationale: A 4 KiB reason expansion deterministically crosses the injected cap.
_IMPORT_STATE_LIMIT_PROBE_GROWTH_BYTES = 4096


class ImportDestinationAdmissionTests(unittest.TestCase):
    """Prevent orphaned or stale work from authorizing another gallery."""

    def setUp(self) -> None:
        """Prepare one disposable complete state owner with two target fingerprints.

        Returns:
            None: Empty temporary state and unrelated approved target bindings.
        """
        temporary = tempfile.TemporaryDirectory(prefix='phpgallery-import-admission-')
        self.addCleanup(temporary.cleanup)
        self.path = Path(temporary.name) / 'upload_state.json'
        self.store = JobStateStore(self.path)
        self.first = 'a' * 64
        self.second = 'b' * 64

    def _job(self, state: str) -> ImportJob:
        """Make one persisted job with an exact item lifecycle state.

        Args:
            state (str): Accepted import item state to be tested.

        Returns:
            ImportJob: New source record with no real image or upload.
        """
        job = ImportJob.create('files', 'photo.jpg', 'Display label only')
        job.items = [ImportItem('item-1', '/unused/photo.jpg', 'photo.jpg', state=state)]
        return job

    def _persist(self, *jobs: ImportJob) -> None:
        """Write full valid state without starting a worker.

        Args:
            *jobs (ImportJob): Complete accepted source histories to preserve.

        Returns:
            None: Creates a versioned state file in the disposable directory.
        """
        document = default_upload_state()
        document['jobs'] = {job.id: job.to_dict() for job in jobs}
        atomic_write_json(self.path, document)

    def test_repeated_large_import_history_retains_authority_after_restart(self) -> None:
        """Measure repeated large Import snapshots and recover one exact retry.

        Returns:
            None: Complete source identity, target bindings, receipts and retry
                attempts survive fresh store instances with measured write bytes.
        """
        import_root = self.path.parent / 'sources'
        import_root.mkdir()
        ledger = ImportBindings(self.path.parent / 'flights')
        store = JobStateStore(self.path)
        snapshot_bytes: list[int] = []
        original_writer = state_store.atomic_write_json
        write_phase_started = time.perf_counter()

        def measure_state_write(
            destination: Path, payload: dict[str, JsonValue], *,
            require_sync: bool = False, max_bytes: int | None = None,
        ) -> None:
            """Record encoded bytes for primary Import-state publications.

            Args:
                destination (Path): Atomic JSON destination selected by owner.
                payload (dict[str, JsonValue]): Complete upload-state root with
                    schema_version, jobs keyed by job ID, recent_events and
                    Watcher history sections.
                require_sync (bool): Whether the owner requires file sync.
                max_bytes (int | None): Optional pre-publication byte limit.

            Returns:
                None: The original atomic writer publishes the unchanged payload.
            """
            original_writer(
                destination, payload, require_sync=require_sync,
                max_bytes=max_bytes,
            )
            if destination == self.path:
                snapshot_bytes.append(destination.stat().st_size)

        accepted: list[tuple[ImportJob, tuple[tuple[str, str, str, int, bool], ...]]] = []
        with (
            mock.patch.object(state_store, 'atomic_write_json', measure_state_write),
            mock.patch.object(flight_jobs, 'atomic_write_json', measure_state_write),
        ):
            for job_index in range(_IMPORT_QUALIFICATION_JOB_COUNT):
                items: list[ImportItem] = []
                identities: list[tuple[str, str, str, int, bool]] = []
                for item_index in range(_IMPORT_QUALIFICATION_ITEM_COUNT):
                    source = import_root / f'job-{job_index:02d}-item-{item_index:04d}.bin'
                    content = bytes((job_index, item_index % 256)) * (
                        _IMPORT_QUALIFICATION_SOURCE_BYTES // 2
                    )
                    source.write_bytes(content)
                    digest = hashlib.sha256(content).hexdigest()
                    item = ImportItem(
                        id=f'item-{job_index:02d}-{item_index:04d}',
                        path=str(source),
                        source_label=source.name,
                        size=len(content),
                        sha256=digest,
                        state='queued',
                    )
                    items.append(item)
                    identities.append((
                        item.id, item.path, item.sha256, item.size,
                        item.from_archive,
                    ))
                job = ImportJob.create('files', f'large-job-{job_index}', 'Primary gallery')
                job.items = items
                job.bytes_total = sum(item.size for item in items)
                store.save_job(job)
                ledger.admit_job(store, job, self.first)
                accepted.append((job, tuple(identities)))

            for job_index, (job, _identities) in enumerate(accepted):
                active = store.get_job(job.id)
                self.assertIsNotNone(active)
                assert active is not None
                active.started_at = time.time()
                for item in active.items:
                    item.transition('uploading')
                    item.attempt_count = 1
                store.save_job(active)
                pending = active.items[-1]
                confirmed_bytes = 0
                for item in active.items[:-1]:
                    item.transition('confirmed')
                    item.server_result = {'uploaded': 1, 'scanned': 1}
                    confirmed_bytes += item.size
                if job_index == _IMPORT_QUALIFICATION_JOB_COUNT - 1:
                    pending.transition('failed_permanent', LINKED_UPLOAD_UNCERTAIN_REASON)
                else:
                    pending.transition(
                        'failed_retryable',
                        'Temporary fixture interruption before dispatch.',
                    )
                active.bytes_sent = confirmed_bytes
                active.finished_at = time.time()
                store.save_job(active)

        write_phase_elapsed_seconds = time.perf_counter() - write_phase_started

        before_restart = JobStateStore(self.path)
        saved = {job.id: before_restart.get_job(job.id) for job, _ in accepted}
        self.assertEqual(_IMPORT_QUALIFICATION_JOB_COUNT - 1, len(
            before_restart.recoverable_jobs(),
        ))
        self.assertEqual(_IMPORT_QUALIFICATION_JOB_COUNT, len(
            before_restart.list_job_history(_IMPORT_QUALIFICATION_JOB_COUNT),
        ))
        self.assertEqual(
            {job.id: self.first for job, _identities in accepted},
            ledger.entries(),
        )

        for job_index, (job, identities) in enumerate(accepted):
            restored = saved[job.id]
            self.assertIsNotNone(restored)
            assert restored is not None
            self.assertEqual(identities, tuple(
                (item.id, item.path, item.sha256, item.size, item.from_archive)
                for item in restored.items
            ))
            for item in restored.items:
                source_path = Path(item.path)
                self.assertTrue(source_path.is_file())
                self.assertEqual(item.size, source_path.stat().st_size)
                self.assertEqual(item.sha256, hashlib.sha256(
                    source_path.read_bytes(),
                ).hexdigest())
            self.assertEqual(1, restored.items[-1].attempt_count)
            self.assertEqual({}, restored.items[-1].server_result)
            if job_index == _IMPORT_QUALIFICATION_JOB_COUNT - 1:
                self.assertEqual('failed_permanent', restored.items[-1].state)
                self.assertEqual(
                    LINKED_UPLOAD_UNCERTAIN_REASON, restored.items[-1].reason,
                )
            else:
                self.assertEqual('failed_retryable', restored.items[-1].state)
                self.assertEqual(
                    'Temporary fixture interruption before dispatch.',
                    restored.items[-1].reason,
                )
            self.assertEqual(
                {'uploaded': 1, 'scanned': 1}, restored.items[0].server_result,
            )

        retry_job = accepted[0][0]
        retry = before_restart.get_job(retry_job.id)
        self.assertIsNotNone(retry)
        assert retry is not None
        retry.finished_at = 0
        item = retry.items[-1]
        item.transition('uploading')
        item.attempt_count = 2
        with mock.patch.object(state_store, 'atomic_write_json', measure_state_write):
            before_restart.save_job(retry)
            item.transition('confirmed')
            item.server_result = {'uploaded': 1, 'scanned': 1}
            retry.bytes_sent += item.size
            retry.finished_at = time.time()
            before_restart.save_job(retry)

        final_store = JobStateStore(self.path)
        completed = final_store.get_job(retry_job.id)
        self.assertIsNotNone(completed)
        assert completed is not None
        self.assertEqual(2, completed.items[-1].attempt_count)
        self.assertEqual({'uploaded': 1, 'scanned': 1}, completed.items[-1].server_result)
        self.assertEqual(_IMPORT_QUALIFICATION_SOURCE_BYTES, completed.items[-1].size)
        self.assertEqual(1, len(
            final_store.recoverable_jobs(),
        ))
        self.assertEqual(
            _IMPORT_QUALIFICATION_JOB_COUNT * 4 + 2, len(snapshot_bytes),
        )
        self.assertTrue(all(
            size <= state_store._UPLOAD_STATE_RMW_MAX_BYTES
            for size in snapshot_bytes
        ))
        self.assertLessEqual(
            self.path.stat().st_size, state_store._UPLOAD_STATE_RMW_MAX_BYTES,
        )
        measurement = {
            'fixture': 'Repeated deterministic local Import histories; no network dispatch.',
            'jobs': _IMPORT_QUALIFICATION_JOB_COUNT,
            'items_per_job': _IMPORT_QUALIFICATION_ITEM_COUNT,
            'primary_state_snapshot_writes': len(snapshot_bytes),
            'primary_state_snapshot_bytes': snapshot_bytes,
            'primary_state_write_bytes': sum(snapshot_bytes),
            'fixture_build_and_persistence_seconds_observed': round(
                write_phase_elapsed_seconds, 3,
            ),
            'final_primary_state_bytes': self.path.stat().st_size,
            'existing_primary_state_readwrite_envelope_bytes': (
                state_store._UPLOAD_STATE_RMW_MAX_BYTES
            ),
            'write_amplification_bytes_per_final_snapshot_byte': (
                round(sum(snapshot_bytes) / self.path.stat().st_size, 3)
                if self.path.stat().st_size else 0
            ),
            'retried_job_attempts': completed.items[-1].attempt_count,
            'remaining_recoverable_jobs': len(final_store.recoverable_jobs()),
            'target_bindings_retained': len(ledger.entries()),
        }
        artifact_directory_text = os.environ.get(
            'PHP_GALLERY_WATCH_RECOVERY_QA_DIR',
        )
        measurement_root = (
            Path(artifact_directory_text) if artifact_directory_text else
            Path(state_store.__file__).resolve().parents[2]
            / 'cache' / 'test-audit'
        )
        measurement_path = measurement_root / 'import-state-repeated-large-measurement.json'
        measurement_path.parent.mkdir(parents=True, exist_ok=True)
        measurement_path.write_text(
            json.dumps(measurement, indent=2) + '\n', encoding='utf-8',
        )

    def test_inflight_job_blocks_different_target_but_accepts_exact_binding(self) -> None:
        """A submitted upload must retain its original gallery across restart.

        Returns:
            None: Only its proven original target may be selected.
        """
        job = self._job('uploading')
        self._persist(job)
        self.assertFalse(self.store.admitted_imports_match_target(
            {job.id: self.first}, self.second,
        ))
        self.assertTrue(self.store.admitted_imports_match_target(
            {job.id: self.first}, self.first,
        ))

    def test_import_size_refusal_keeps_prior_snapshot_retryable(self) -> None:
        """Refuse an oversized next snapshot before replacing accepted history.

        Returns:
            None: Prior bytes remain readable and the unchanged candidate can
                be saved after the synthetic exact-prior-size cap is removed.
        """
        job = self._job('queued')
        job.id = 'size-probe-job'
        self.store.save_job(job)
        prior_bytes = self.path.read_bytes()
        candidate = self.store.get_job(job.id)
        self.assertIsNotNone(candidate)
        assert candidate is not None
        candidate.items[0].reason = 'x' * _IMPORT_STATE_LIMIT_PROBE_GROWTH_BYTES

        with mock.patch.object(
            state_store, '_UPLOAD_STATE_RMW_MAX_BYTES', len(prior_bytes),
        ):
            with self.assertRaises(UploadStateTooLargeError):
                self.store.save_job(candidate)

        self.assertEqual(prior_bytes, self.path.read_bytes())
        self.assertEqual([], list(self.path.parent.glob('upload_state.json.*.tmp')))
        preserved = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(preserved)
        assert preserved is not None
        self.assertEqual('', preserved.items[0].reason)

        self.store.save_job(candidate)
        retried = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(retried)
        assert retried is not None
        self.assertEqual(candidate.items[0].reason, retried.items[0].reason)

    def test_import_snapshot_fsync_failure_keeps_prior_bytes_and_allows_retry(self) -> None:
        """Verify sync refusal and an exact post-replace receipt readback.

        Returns:
            None: A failed sync cannot replace the last usable job; a later
                publication succeeds. One transient verification read after a
                synchronized replace accepts only the exact saved job receipt.
        """
        job = self._job('queued')
        job.id = 'fsync-probe-job'
        self.store.save_job(job)
        prior_bytes = self.path.read_bytes()
        candidate = self.store.get_job(job.id)
        self.assertIsNotNone(candidate)
        assert candidate is not None
        candidate.items[0].reason = 'retry after a sync failure'

        with mock.patch.object(
            state_store.os, 'fsync', side_effect=OSError('synthetic file sync failure'),
        ):
            with self.assertRaises(OSError):
                self.store.save_job(candidate)

        self.assertEqual(prior_bytes, self.path.read_bytes())
        self.assertEqual([], list(self.path.parent.glob('upload_state.json.*.tmp')))
        preserved = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(preserved)
        assert preserved is not None
        self.assertEqual('', preserved.items[0].reason)

        self.store.save_job(candidate)
        retried = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(retried)
        assert retried is not None
        self.assertEqual(candidate.items[0].reason, retried.items[0].reason)

        confirmed_job = self._job('queued')
        confirmed_job.id = 'readback-receipt-probe-job'
        original_path = self.path.parent / 'source.jpg'
        original_bytes = b'unchanged Import source'
        original_path.write_bytes(original_bytes)
        confirmed_job.items[0].path = str(original_path)
        confirmed_job.items[0].size = len(original_bytes)
        confirmed_job.bytes_total = len(original_bytes)
        self.store.save_job(confirmed_job)
        original_read = state_store.load_upload_state_for_mutation
        queued_snapshot = original_read(self.path)
        confirmed_job = self.store.get_job(confirmed_job.id)
        self.assertIsNotNone(confirmed_job)
        assert confirmed_job is not None
        confirmed_item = confirmed_job.items[0]
        confirmed_job.started_at = time.time()
        confirmed_item.transition('confirmed')
        confirmed_item.attempt_count = 1
        confirmed_item.server_result = {'uploaded': 1, 'scanned': 2}
        confirmed_job.bytes_sent = confirmed_item.size

        read_count = 0
        stale_readback = False

        def fail_one_post_replace_read(path: Path) -> dict[str, JsonValue]:
            """Interrupt verification and return the exact or stale job row.

            Args:
                path (Path): Exact complete state path selected by its owner.

            Returns:
                dict[str, JsonValue]: Complete upload-state document with
                    schema, job rows and the other persisted history sections.

            Raises:
                ValueError: One synthetic readback interruption after replace.
            """
            nonlocal read_count
            if path == self.path:
                read_count += 1
                if read_count == 2:
                    raise ValueError('synthetic transient readback failure')
                if read_count == 3 and stale_readback:
                    return queued_snapshot
            return original_read(path)

        original_replace = Path.replace
        replace_targets: list[Path] = []

        def count_primary_replace(stage: Path, target: Path) -> Path:
            """Count only atomic replacements of this Import state file.

            Args:
                stage (Path): Unique same-directory staging file.
                target (Path): Destination selected by the atomic writer.

            Returns:
                Path: Original atomic replacement result.
            """
            if target == self.path:
                replace_targets.append(target)
            return original_replace(stage, target)

        for stale_readback in (False, True):
            with self.subTest(stale_readback=stale_readback):
                read_count = 0
                replace_targets.clear()
                with (
                    mock.patch.object(
                        state_store, 'load_upload_state_for_mutation',
                        side_effect=fail_one_post_replace_read,
                    ),
                    mock.patch.object(Path, 'replace', new=count_primary_replace),
                ):
                    if stale_readback:
                        with self.assertRaisesRegex(RuntimeError, 'could not be verified'):
                            self.store.save_job(confirmed_job)
                    else:
                        self.store.save_job(confirmed_job)
                self.assertEqual(3, read_count)
                self.assertEqual([self.path], replace_targets)
                self.assertEqual([], list(self.path.parent.glob('upload_state.json.*.tmp')))

        fresh_store = JobStateStore(self.path)
        saved_receipt = fresh_store.get_job(confirmed_job.id)
        self.assertIsNotNone(saved_receipt)
        assert saved_receipt is not None
        self.assertEqual('confirmed', saved_receipt.items[0].state)
        self.assertEqual(1, saved_receipt.items[0].attempt_count)
        self.assertEqual(
            {'uploaded': 1, 'scanned': 2}, saved_receipt.items[0].server_result,
        )
        self.assertEqual(confirmed_item.size, saved_receipt.bytes_sent)
        self.assertEqual(original_bytes, original_path.read_bytes())

    def test_binding_first_admission_retains_binding_when_state_exceeds_cap(self) -> None:
        """Keep the binding-first orphan fence when the paired state cannot fit.

        Returns:
            None: Oversized accepted state leaves prior job bytes plus its exact
                already-published binding, and the same admission can be retried.
        """
        job = self._job('queued')
        job.id = 'binding-size-probe'
        self.store.save_job(job)
        prior_bytes = self.path.read_bytes()
        candidate = self.store.get_job(job.id)
        self.assertIsNotNone(candidate)
        assert candidate is not None
        candidate.items[0].reason = 'x' * _IMPORT_STATE_LIMIT_PROBE_GROWTH_BYTES
        binding = ImportBindings(self.path.parent / 'flights')

        with mock.patch.object(
            state_store, '_UPLOAD_STATE_RMW_MAX_BYTES', len(prior_bytes),
        ):
            with self.assertRaises(UploadStateTooLargeError):
                binding.admit_job(self.store, candidate, self.first)

        self.assertEqual(prior_bytes, self.path.read_bytes())
        self.assertEqual({job.id: self.first}, binding.entries())
        self.assertEqual([], list(self.path.parent.glob('upload_state.json.*.tmp')))
        retained = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(retained)
        assert retained is not None
        self.assertEqual('', retained.items[0].reason)

        binding.admit_job(self.store, candidate, self.first)
        admitted = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(admitted)
        assert admitted is not None
        self.assertEqual(candidate.items[0].reason, admitted.items[0].reason)
        self.assertEqual({job.id: self.first}, binding.entries())

    def test_binding_first_admission_retains_binding_when_state_sync_fails(self) -> None:
        """Do not replace an accepted job when its required file sync fails.

        Returns:
            None: The exact binding remains as an explicit orphan blocker and
                admission succeeds after the synthetic storage fault is removed.
        """
        job = self._job('queued')
        job.id = 'binding-sync-probe'
        self.store.save_job(job)
        prior_bytes = self.path.read_bytes()
        candidate = self.store.get_job(job.id)
        self.assertIsNotNone(candidate)
        assert candidate is not None
        candidate.items[0].reason = 'retry after a sync failure'
        binding = ImportBindings(self.path.parent / 'flights')
        binding.bind(job.id, self.first)
        prior_binding_bytes = binding.path.read_bytes()
        original_fsync = state_store.os.fsync
        sync_descriptors: list[int] = []

        def fail_primary_snapshot_sync(descriptor: int) -> None:
            """Allow binding sync, then refuse the paired primary snapshot.

            Args:
                descriptor (int): Open temporary-file descriptor selected by the writer.

            Returns:
                None: The binding sync succeeds; the next primary sync raises.

            Raises:
                OSError: Synthetic failure on the primary Import-state stage.
            """
            sync_descriptors.append(descriptor)
            if len(sync_descriptors) == 2:
                raise OSError('synthetic primary state sync failure')
            original_fsync(descriptor)

        with mock.patch.object(
            state_store.os, 'fsync', side_effect=fail_primary_snapshot_sync,
        ):
            with self.assertRaises(OSError):
                binding.admit_job(self.store, candidate, self.first)

        self.assertEqual(2, len(sync_descriptors))
        self.assertEqual(prior_bytes, self.path.read_bytes())
        self.assertEqual(prior_binding_bytes, binding.path.read_bytes())
        self.assertEqual({job.id: self.first}, binding.entries())
        self.assertEqual([], list(self.path.parent.glob('upload_state.json.*.tmp')))
        retained = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(retained)
        assert retained is not None
        self.assertEqual('', retained.items[0].reason)

        binding.admit_job(self.store, candidate, self.first)
        admitted = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(admitted)
        assert admitted is not None
        self.assertEqual(candidate.items[0].reason, admitted.items[0].reason)
        self.assertEqual({job.id: self.first}, binding.entries())

    def test_binding_ledger_cap_and_sync_refusals_keep_prior_bytes(self) -> None:
        """Refuse binding growth before replacement and retry after storage recovers.

        Returns:
            None: Both the exact-size cap and file-sync errors preserve previous
                binding bytes and job state until an explicit retry succeeds.
        """
        original_job = self._job('queued')
        original_job.id = 'binding-ledger-baseline'
        candidate = self._job('queued')
        candidate.id = 'binding-ledger-candidate'
        self.store.save_job(original_job)
        self.store.save_job(candidate)
        binding = ImportBindings(self.path.parent / 'flights')
        binding.bind(original_job.id, self.first)
        prior_binding_bytes = binding.path.read_bytes()
        prior_state_bytes = self.path.read_bytes()

        with mock.patch.object(
            flight_jobs, 'IMPORT_BINDINGS_MAX_BYTES', len(prior_binding_bytes),
        ):
            with self.assertRaises(UploadStateTooLargeError):
                binding.admit_job(self.store, candidate, self.first)

        self.assertEqual(prior_binding_bytes, binding.path.read_bytes())
        self.assertEqual(prior_state_bytes, self.path.read_bytes())
        self.assertEqual({original_job.id: self.first}, binding.entries())
        self.assertEqual([], list(binding.path.parent.glob('import-bindings.json.*.tmp')))

        with mock.patch.object(
            state_store.os, 'fsync', side_effect=OSError('synthetic binding sync failure'),
        ):
            with self.assertRaises(OSError):
                binding.admit_job(self.store, candidate, self.first)

        self.assertEqual(prior_binding_bytes, binding.path.read_bytes())
        self.assertEqual(prior_state_bytes, self.path.read_bytes())
        self.assertEqual({original_job.id: self.first}, binding.entries())
        self.assertEqual([], list(binding.path.parent.glob('import-bindings.json.*.tmp')))

        binding.admit_job(self.store, candidate, self.first)
        self.assertEqual(
            {original_job.id: self.first, candidate.id: self.first},
            binding.entries(),
        )
        self.assertIsNotNone(self.store.get_job(candidate.id))

    def test_legacy_watcher_merge_refusal_preserves_import_row_and_retries(self) -> None:
        """Keep a complete-file Watcher merge inside the Import write envelope.

        Returns:
            None: An oversized legacy-section merge leaves the exact accepted
                Import snapshot intact and can be retried after refusal clears.
        """
        job = self._job('queued')
        job.id = 'watcher-merge-probe'
        self.store.save_job(job)
        prior_bytes = self.path.read_bytes()
        watcher = watcher_state.UploadState(self.path)
        watcher.data['uploaded_paths']['fixture-' + (
            'x' * _IMPORT_STATE_LIMIT_PROBE_GROWTH_BYTES
        )] = {
            'sha256': 'c' * 64,
            'size': 1,
            'uploaded_at': 1.0,
            'response': {},
        }

        with mock.patch.object(
            state_store, '_UPLOAD_STATE_RMW_MAX_BYTES', len(prior_bytes),
        ):
            with self.assertRaises(UploadStateTooLargeError):
                watcher.save()

        self.assertEqual(prior_bytes, self.path.read_bytes())
        self.assertEqual([], list(self.path.parent.glob('upload_state.json.*.tmp')))
        preserved = JobStateStore(self.path).get_job(job.id)
        self.assertIsNotNone(preserved)
        assert preserved is not None
        self.assertEqual(job.to_dict(), preserved.to_dict())

        watcher.save()
        loaded = JobStateStore(self.path)
        saved_job = loaded.get_job(job.id)
        self.assertIsNotNone(saved_job)
        assert saved_job is not None
        self.assertEqual(job.to_dict(), saved_job.to_dict())
        self.assertIn('fixture-' + ('x' * _IMPORT_STATE_LIMIT_PROBE_GROWTH_BYTES),
                      state_store.load_upload_state_for_mutation(self.path)['uploaded_paths'])

    def test_orphaned_job_never_infers_destination_from_display_label(self) -> None:
        """A missing separate import binding is not an implicit legacy target.

        Returns:
            None: Any unresolved job without exact binding blocks admission.
        """
        job = self._job('failed_retryable')
        self._persist(job)
        self.assertFalse(self.store.admitted_imports_match_target({}, self.first))
        self.assertFalse(self.store.admitted_imports_match_target({}, self.second))

    def test_unbound_preflight_does_not_block_target_selection(self) -> None:
        """Retain an undispatched preview while still protecting accepted work.

        Returns:
            None: An unbound preview can be left behind; a bound import cannot.
        """
        preview = self._job('queued')
        accepted = self._job('queued')
        self._persist(preview, accepted)
        before = self.path.read_bytes()
        bindings = {accepted.id: self.first}
        self.assertTrue(self.store.admitted_imports_match_target(bindings, self.first))
        self.assertFalse(self.store.admitted_imports_match_target(bindings, self.second))
        self.assertEqual(before, self.path.read_bytes())

        # A malformed attempt count must not be rounded down into a preview.
        document = default_upload_state()
        row = preview.to_dict()
        row['items'][0]['attempt_count'] = 0.5
        document['jobs'] = {preview.id: row}
        atomic_write_json(self.path, document)
        with self.assertRaises(ValueError):
            self.store.admitted_imports_match_target({}, self.second)

    def test_failed_and_cancelled_jobs_remain_bound(self) -> None:
        """Failed, uncertain and cancelled work cannot migrate destinations.

        Returns:
            None: Every unfinished lifecycle state blocks cross-target change.
        """
        for state in ('queued', 'failed_permanent', 'cancelled'):
            with self.subTest(state=state):
                job = self._job(state)
                self._persist(job)
                self.assertFalse(self.store.admitted_imports_match_target(
                    {job.id: self.first}, self.second,
                ))

    def test_orphaned_ledger_record_blocks_even_when_job_file_is_missing(self) -> None:
        """Unknown missing job history cannot silently release its binding.

        Returns:
            None: Durable ledger alone still prevents target change.
        """
        self.assertFalse(self.store.admitted_imports_match_target(
            {'missing-job': self.first}, self.second,
        ))

    def test_completed_job_does_not_erase_original_binding(self) -> None:
        """A confirmed job remains auditable after a permitted target choice.

        Returns:
            None: Admission causes no history write, resolution or deletion.
        """
        job = self._job('confirmed')
        self._persist(job)
        before = self.path.read_bytes()
        original = {job.id: self.first}
        self.assertTrue(self.store.admitted_imports_match_target(
            original, self.second,
        ))
        self.assertEqual(before, self.path.read_bytes())
        self.assertEqual({job.id: self.first}, original)

    def test_corrupt_or_unknown_job_state_is_not_repaired(self) -> None:
        """An invalid history cannot be normalized into an empty work queue.

        Returns:
            None: No quarantine, overwrite or implicit success is recorded.
        """
        self.path.write_text('{not valid JSON', encoding='utf-8')
        before = self.path.read_bytes()
        with self.assertRaises(ValueError):
            self.store.admitted_imports_match_target({}, self.first)
        self.assertEqual(before, self.path.read_bytes())
        self.assertEqual([self.path], list(self.path.parent.glob('*')))

    def test_unknown_item_state_refuses_target_change(self) -> None:
        """A malformed item state cannot be decoded as an unrelated success.

        Returns:
            None: Recovery requires manual inspection of the original bytes.
        """
        job = self._job('queued')
        self._persist(job)
        document = default_upload_state()
        item = job.to_dict()
        item['items'][0]['state'] = 'unknown-future-status'
        document['jobs'] = {job.id: item}
        atomic_write_json(self.path, document)
        with self.assertRaises(ValueError):
            self.store.admitted_imports_match_target({job.id: self.first}, self.second)

    def test_duplicate_json_job_section_cannot_hide_pending_work(self) -> None:
        """Refuse a last-key-wins document that discards an accepted job.

        Returns:
            None: Duplicate JSON sections are rejected without rewriting history.
        """
        job = self._job('uploading')
        document = default_upload_state()
        document['jobs'] = {job.id: job.to_dict()}
        encoded = json.dumps(document)
        tampered = encoded.replace(
            '"recent_events": []', '"jobs": {}, "recent_events": []', 1,
        )
        self.assertNotEqual(encoded, tampered)
        self.path.write_text(tampered, encoding='utf-8')
        with self.assertRaises(ValueError):
            self.store.admitted_imports_match_target({}, self.second)
        self.assertEqual(tampered, self.path.read_text(encoding='utf-8'))

    def test_nonfinite_json_history_cannot_authorize_mode_change(self) -> None:
        """Refuse non-JSON NaN even when it is outside the job collection.

        Returns:
            None: An invalid full document never proves an empty work queue.
        """
        document = default_upload_state()
        document['uploaded_hashes'] = {'unknown': float('nan')}
        atomic_write_json(self.path, document)
        with self.assertRaises(ValueError):
            self.store.admitted_imports_match_target({}, self.second)

    def test_overflowed_json_exponent_cannot_authorize_target_change(self) -> None:
        """Treat an exponent that decodes to infinity as invalid evidence.

        Returns:
            None: The existing file is retained without authorizing a target.
        """
        document = json.dumps(default_upload_state())
        original = '"uploaded_hashes": {}'
        self.assertIn(original, document)
        tampered = document.replace(
            original, '"uploaded_hashes": {"unexpected": 1e999}', 1,
        )
        self.path.write_text(tampered, encoding='utf-8')
        with self.assertRaises(ValueError):
            self.store.admitted_imports_match_target({}, self.second)
        self.assertEqual(tampered, self.path.read_text(encoding='utf-8'))

    def test_valid_legacy_sized_snapshot_uses_existing_rmw_envelope(self) -> None:
        """Valid large legacy history is inspected within the RMW safety cap.

        Returns:
            None: The real admission decision preserves an exact pending job.
        """
        job = self._job('uploading')
        document = default_upload_state()
        document['jobs'] = {job.id: job.to_dict()}
        message = 'legacy watcher upload history '
        document['uploaded_paths'] = {
            message * (_LEGACY_HISTORY_PADDING_BYTES // len(message)): 'x',
        }
        encoded = json.dumps(document, separators=(',', ':'))
        self.path.write_text(encoded, encoding='utf-8')
        size = self.path.stat().st_size

        self.assertGreater(size, _LEGACY_HISTORY_PADDING_BYTES - 1)
        self.assertLessEqual(size, _STATE_SNAPSHOT_MAX_BYTES)
        self.assertFalse(self.store.admitted_imports_match_target(
            {job.id: self.first}, self.second,
        ))
        self.assertTrue(self.store.admitted_imports_match_target(
            {job.id: self.first}, self.first,
        ))

    def test_over_cap_history_has_typed_refusal(self) -> None:
        """A complete state above the active cap is refused as oversized.

        Returns:
            None: The size failure remains distinct from generic bad evidence.
        """
        raw = json.dumps(default_upload_state()).encode('utf-8')
        self.path.write_bytes(raw)
        with mock.patch(
            'uploader.state_store._UPLOAD_STATE_RMW_MAX_BYTES', len(raw) - 1,
        ):
            with self.assertRaises(UploadStateTooLargeError):
                self.store.inspect_jobs_for_target_change()

    def test_binding_ledger_rejects_duplicate_and_nonfinite_evidence(self) -> None:
        """Ambiguous JSON must not discard the prior accepted target.

        Returns:
            None: The exact malformed bytes remain untouched after rejection.
        """
        job = self._job('queued')
        job.id = 'accepted'
        self._persist(job)
        ledger = ImportBindings(self.path.parent / 'flights')
        ledger.bind(job.id, self.first)
        original = ledger.path.read_text(encoding='utf-8')
        for tampered in (
            original.replace('"jobs": {', '"jobs": {}, "jobs": {', 1),
            original.replace('"schema_version": 1', '"schema_version": NaN', 1),
            original.replace('"schema_version": 1', '"schema_version": 1e999', 1),
            original.replace('"schema_version": 1', '"schema_version": true', 1),
            original.replace('"schema_version": 1', '"schema_version": 2', 1),
        ):
            with self.subTest(tampered=tampered[:100]):
                self.assertNotEqual(original, tampered)
                ledger.path.write_text(tampered, encoding='utf-8')
                with self.assertRaises(ValueError):
                    ledger.entries()
                self.assertEqual(tampered, ledger.path.read_text(encoding='utf-8'))

    def test_uncertain_upload_requires_same_attempt_acknowledged_reply(self) -> None:
        """Clear a write-ahead marker only with matching live upload evidence.

        Returns:
            None: A valid same-attempt server reply confirms; weak or malformed
                receipts leave the prior uncertain job bytes unchanged.
        """
        job = self._job('failed_permanent')
        job.items[0].attempt_count = 1
        job.items[0].reason = (
            'Linked upload outcome may be uncertain; review the gallery '
            'before retrying.'
        )
        job.items[0].sha256 = 'a' * 64
        self._persist(job)
        original = self.path.read_bytes()
        store = JobStateStore(self.path)
        confirmed = store.get_job(job.id)
        confirmed.items[0].transition('confirmed')
        confirmed.items[0].server_result = {'uploaded': 1, 'scanned': 1}
        store.save_job(confirmed)
        saved = store.get_job(job.id)
        self.assertEqual('confirmed', saved.items[0].state)
        self.assertEqual(1, saved.items[0].attempt_count)

        invalid_receipts = (
            {},
            {'sha256': 'a' * 64},
            {'existing': [{'sha256': 'a' * 64}]},
            {'uploaded': 1, 'scanned': -1},
            {'uploaded': True, 'scanned': 1},
            {'uploaded': 1, 'scanned': True},
        )
        for receipt in invalid_receipts:
            with self.subTest(receipt=receipt):
                self.path.write_bytes(original)
                candidate = store.get_job(job.id)
                candidate.items[0].transition('confirmed')
                candidate.items[0].server_result = receipt
                with self.assertRaises(ValueError):
                    store.save_job(candidate)
                self.assertEqual(original, self.path.read_bytes())

        self.path.write_bytes(original)
        retried = store.get_job(job.id)
        retried.items[0].transition('confirmed')
        retried.items[0].attempt_count = 2
        retried.items[0].server_result = {'uploaded': 1, 'scanned': 1}
        with self.assertRaises(ValueError):
            store.save_job(retried)
        self.assertEqual(original, self.path.read_bytes())

    def test_binding_ledger_refuses_nonfile_and_oversized_evidence(self) -> None:
        """Unknown replacement objects cannot represent an empty binding map.

        Returns:
            None: No evidence is removed, quarantined or normalized.
        """
        ledger = ImportBindings(self.path.parent)
        ledger.path.mkdir()
        with self.assertRaises(ValueError):
            ledger.entries()
        ledger.path.rmdir()
        ledger.path.write_bytes(b' ' * (16 * 1024 * 1024 + 1))
        with self.assertRaises(ValueError):
            ledger.entries()
        self.assertEqual(16 * 1024 * 1024 + 1, ledger.path.stat().st_size)

    def test_atomic_writer_uses_independent_stages_during_overlap(self) -> None:
        """Never let a second state writer truncate the first staged bytes.

        Returns:
            None: Interleaved writers use unique O_EXCL stages and remove them.
        """
        entered = threading.Event()
        released = threading.Event()
        stages: list[Path] = []
        failures: list[Exception] = []
        original_replace = Path.replace

        def staged_replace(stage: Path, destination: Path) -> Path:
            """Pause one publication while another owner publishes.

            Args:
                stage (Path): Independently created temporary file.
                destination (Path): Shared state destination to replace.

            Returns:
                Path: The replaced destination when publication succeeds.
            """
            stages.append(stage)
            if len(stages) == 1:
                entered.set()
                if not released.wait(10):
                    raise AssertionError('First writer was not released.')
            return original_replace(stage, destination)

        def write_value(value: str) -> None:
            """Record any escaped writer exception for the test owner.

            Args:
                value (str): Independent writer's JSON value.

            Returns:
                None: Error details are recorded in the test-owned list.
            """
            try:
                atomic_write_json(self.path, {'writer': value})
            except Exception as exc:
                failures.append(exc)

        first = threading.Thread(target=write_value, args=('first',), daemon=True)
        second = threading.Thread(target=write_value, args=('second',), daemon=True)
        with mock.patch.object(Path, 'replace', new=staged_replace):
            first.start()
            try:
                self.assertTrue(entered.wait(10))
                second.start()
                second.join(10)
            finally:
                released.set()
                first.join(10)
                if second.ident is not None:
                    second.join(10)
        self.assertFalse(first.is_alive())
        self.assertFalse(second.is_alive())
        self.assertEqual([], failures)
        self.assertEqual(2, len(stages))
        self.assertNotEqual(stages[0], stages[1])
        self.assertEqual({'writer': 'first'}, json.loads(self.path.read_text()))
        self.assertEqual([self.path], list(self.path.parent.iterdir()))

    def test_mixed_bindings_reject_when_any_unfinished_job_is_foreign(self) -> None:
        """One safe matching import cannot mask another pending destination.

        Returns:
            None: Foreign accepted work retains its separately bound target.
        """
        first = self._job('queued')
        other = self._job('uploading')
        self._persist(first, other)
        self.assertFalse(self.store.admitted_imports_match_target({
            first.id: self.first, other.id: self.second,
        }, self.first))


class ImportQueueRestartRecoveryTests(unittest.TestCase):
    """Keep a missing accepted Import journal from authorizing replay."""

    def setUp(self) -> None:
        """Create a profile and source folder for durable one-item jobs.

        Returns:
            None: The worker and both accepted records share this isolated profile.
        """
        temporary = tempfile.TemporaryDirectory(
            prefix='phpgallery-import-queue-recovery-',
        )
        self.addCleanup(temporary.cleanup)
        self.profile = Path(temporary.name)
        self.folder = self.profile / 'sources'
        self.folder.mkdir()
        self.store = JobStateStore(self.profile / 'upload_state.json')
        self.config = watcher_state.WatcherConfig(
            gallery_url='https://gallery.example.test',
            api_key='fixture-key',
            watched_folder=str(self.folder),
        )

    def _accepted_worker(
        self, name: str, state: str, attempt_count: int,
        *, started_at: float | None = None, reason: str = '',
        next_name: str | None = None,
        gui_admission: tuple[GuiModeOwner, ModeConfigPort] | None = None,
        record_initial_run: bool = False,
    ) -> tuple[ManualUploadThread, Path, bytes]:
        """Persist one accepted Import and construct its common worker owner.

        Args:
            name (str): Unique source filename under the fixture folder.
            state (str): Current persisted item state for restart evidence.
            attempt_count (int): Durable dispatched-attempt count.
            started_at (float | None): Saved start time, or current time for an
                accepted job that started before the restart.
            reason (str): Saved reason, including deliberate uncertainty vectors.
            next_name (str | None): Optional second source in the original order.
            gui_admission (tuple[GuiModeOwner, ModeConfigPort] | None): Optional
                exact configuration and mode owner for a GUI worker.
            record_initial_run (bool): Model a reviewed GUI Start with a durable FIFO.

        Returns:
            tuple[ManualUploadThread, Path, bytes]: Worker, exact journal path,
                and original source bytes for post-recovery assertions.
        """
        source = self.folder / name
        content = (name + ' retained original').encode('utf-8')
        source.write_bytes(content)
        job = ImportJob.create('files', name, 'Fixture gallery')
        job.items = [ImportItem(
            'item-' + name, str(source), name, state='queued',
            size=len(content), sha256=hashlib.sha256(content).hexdigest(),
        )]
        paths = [source]
        if next_name is not None:
            next_source = self.folder / next_name
            next_source.write_bytes(next_name.encode('utf-8'))
            paths.append(next_source)
            job.items.append(ImportItem(
                'item-' + next_name, str(next_source), next_name, state='queued',
                size=next_source.stat().st_size,
                sha256=hashlib.sha256(next_source.read_bytes()).hexdigest(),
            ))
        self.store.save_job(job)
        job.started_at = time.time() if started_at is None else started_at
        job.items[0].state = state
        job.items[0].attempt_count = attempt_count
        job.items[0].reason = reason
        endpoint = http_transport.normalize_upload_url(self.config.gallery_url)
        binding = connection_binding(endpoint, self.config.api_key)
        ImportBindings(self.profile / 'flights').admit_job(
            self.store, job, binding,
        )
        worker = ManualUploadThread(
            self.config, paths, False, _TEST_IMPORT_WORKER_COUNT,
            _TEST_IMPORT_WORKER_COUNT, queue.Queue(), job=job,
            job_store=self.store, gui_admission=gui_admission,
            record_initial_run=record_initial_run,
        )
        journal = (
            self.profile / 'import-queues' / job.id / 'watch-drain.json'
        )
        return worker, journal, content

    def test_full_event_mailbox_retains_terminal_completion(self) -> None:
        """Publish the real worker's completion without waiting on the view.

        Returns:
            None: A saturated mailbox retains its prior event and the worker
                retains exact terminal evidence without claiming success.
        """
        worker, _, _ = self._accepted_worker('full-mailbox.png', 'queued', 0)
        worker.events = queue.Queue(maxsize=_IMPORT_TERMINAL_FIXTURE_CAPACITY)
        earlier_event = ('info', 'Earlier queued status')
        worker.events.put_nowait(earlier_event)
        owner_put = worker.events.put

        def guarded_put(
            event: dict[str, object] | tuple[str, str], block: bool = True,
            timeout: float | None = None,
        ) -> None:
            """Reject a blocking terminal put before it can hang the fixture.

            Args:
                event (dict[str, object] | tuple[str, str]): Existing Import event.
                block (bool): Whether the caller requests a blocking insertion.
                timeout (float | None): Optional mailbox wait duration.
            Returns:
                None: Delegates the admitted nonblocking insertion.
            """
            self.assertFalse(block)
            owner_put(event, block, timeout)

        with (
            mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile),
            mock.patch.object(worker, '_run_owned', side_effect=OSError('Fixture terminal error.')),
            mock.patch.object(worker.events, 'put', side_effect=guarded_put),
        ):
            worker.run()
        completion = worker.latest_import_completion()
        self.assertIsNotNone(completion)
        self.assertEqual(worker.import_job_id, completion.job_id)
        self.assertEqual(worker.import_generation, completion.generation)
        self.assertTrue(completion.needs_review)
        self.assertEqual(earlier_event, worker.events.get_nowait())

    def test_running_import_recognizes_scoped_receipt_recovery_without_local_source(self) -> None:
        """Admit an observation-only recovery for the exact capable FIFO head.

        Returns:
            None: A missing source remains available to receipt observation
                without reconstructing the job or granting a legacy retry.
        """
        worker, journal_path, _ = self._accepted_worker('receipt-only.png', 'uploading', 1)
        job = worker.job
        job.restart_state = 'running'
        job.restart_client_thumbnails = False
        path = worker.paths[0]
        binding = connection_binding(
            http_transport.normalize_upload_url(self.config.gallery_url), self.config.api_key,
        )
        with mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile):
            journal = watcher_worker.WatchQueueStore(
                journal_path, binding, self.profile.absolute(), False, allowed_paths=(str(path),),
            )
            journal.initialize([])
            journal.reconcile([watcher_worker.observe_watch_source(path, time.time())])
            head = journal.update(journal.head(), state='preparing', sha256=job.items[0].sha256)
            head = journal.update(head, photo_operation_gallery_id=7, photo_operation_thumbnails=False)
            journal.update(head, state='dispatching', photo_operation_reserved=True)
            path.unlink()
            suspended = journal_path.read_bytes()
            self.assertEqual(([path], 0), verified_running_import_sources(job, binding, ''))
            self.assertEqual(suspended, journal_path.read_bytes())
            self.assertFalse(path.exists())

    def test_running_import_finishes_receipted_retry_without_network(self) -> None:
        """Recover a job receipt saved before a retrying FIFO reached acknowledgement.

        Returns:
            None: Uses the exact saved operation to settle FIFO locally, and
                refuses a receipt from a different operation.
        """
        worker, journal_path, original = self._accepted_worker('receipted-retry.png', 'uploading', 1)
        job = worker.job
        job.restart_state = 'running'
        job.restart_client_thumbnails = False
        path = worker.paths[0]
        endpoint = http_transport.normalize_upload_url(self.config.gallery_url)
        binding = connection_binding(endpoint, self.config.api_key)
        with mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile):
            journal = watcher_worker.WatchQueueStore(
                journal_path, binding, self.profile.absolute(), False, allowed_paths=(str(path),),
            )
            journal.initialize([])
            journal.reconcile([watcher_worker.observe_watch_source(path, time.time())])
            item = job.items[0]
            head = journal.update(journal.head(), state='preparing', sha256=item.sha256)
            head = journal.update(head, photo_operation_gallery_id=7, photo_operation_thumbnails=False)
            head = journal.update(head, state='dispatching', photo_operation_reserved=True)
            journal.defer(head, 'Waiting for upload confirmation.', 'upload')
            item.state = 'confirmed'
            receipt = {
                'ok': True, 'state': 'confirmed', 'gallery_id': 7, 'operation_id': head.item_id,
                'receipt': {'image_id': 93, 'sha256': item.sha256, 'size': item.size},
                'uploaded': 1, 'scanned': 1, 'image_ids': [93],
            }
            item.server_result = {**receipt, 'operation_id': 'f' * 32}
            before = journal_path.read_bytes()
            with self.assertRaisesRegex(ValueError, 'does not match the saved operation'):
                verified_running_import_sources(job, binding, '')
            self.assertEqual(before, journal_path.read_bytes())
            item.server_result = receipt
            self.assertEqual(([path], 0), verified_running_import_sources(job, binding, ''))
            worker._resume_running = True
            with (
                mock.patch.object(http_transport, 'multipart_upload') as upload,
                mock.patch.object(http_transport, 'post_json_resolved') as observe,
            ):
                worker._run_fifo_import(endpoint)
            upload.assert_not_called()
            observe.assert_not_called()
            journal.restore()
            self.assertIsNone(journal.head())
            self.assertEqual('uploaded', journal.items()[0].disposition)
            self.assertEqual(original, path.read_bytes())

    def test_missing_journal_blocks_attempted_single_item_and_allows_untouched_predecessor(
        self,
    ) -> None:
        """Block one attempted replay but recover a provably untouched predecessor.

        Returns:
            None: Attempted bytes and state stay intact without a new journal;
                an unattempted one-file job can rebuild its accepted order.
        """
        with mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile):
            invalid = (
                ('attempted.png', 'uploading', 1, None, ''),
                ('uploading-without-attempt.png', 'uploading', 0, 0.0, ''),
                ('attempt-on-unstarted.png', 'queued', 1, 0.0, ''),
                ('legacy-failure-no-counter.png', 'failed_retryable', 0, None, ''),
                ('legacy-cancel-no-counter.png', 'cancelled', 0, None, ''),
                (
                    'uncertain-on-unstarted.png', 'queued', 0, 0.0,
                    'Upload outcome is unconfirmed; review before retrying.',
                ),
            )
            for name, state, attempts, started_at, reason in invalid:
                with self.subTest(name=name):
                    worker, journal, original_bytes = self._accepted_worker(
                        name, state, attempts, started_at=started_at, reason=reason,
                    )
                    original_state = self.store.path.read_bytes()
                    with mock.patch.object(
                        watcher_worker.WatcherThread, '_consume_head',
                        side_effect=AssertionError('Rejected import reached dispatch.'),
                    ) as consume:
                        worker.run()
                    consume.assert_not_called()
                    self.assertFalse(journal.exists())
                    self.assertEqual(original_bytes, Path(worker.paths[0]).read_bytes())
                    self.assertEqual(original_state, self.store.path.read_bytes())
                    events = []
                    while not worker.events.empty():
                        events.append(worker.events.get_nowait())
                    self.assertIn((
                        'error', 'Import queue order is missing; accepted sources '
                        'remain saved for review.',
                    ), events)

            predecessor, predecessor_journal, predecessor_bytes = self._accepted_worker(
                'predecessor.png', 'queued', 0,
            )
            with mock.patch.object(
                watcher_worker.WatcherThread, '_consume_head', autospec=True,
                side_effect=lambda consumer, *_args: consumer.stop_event.set(),
            ) as consume:
                predecessor.run()
            consume.assert_called_once()
            self.assertTrue(predecessor_journal.is_file())
            saved = watcher_worker.WatchQueueStore.read_journal(
                predecessor_journal,
            )
            self.assertEqual([str(predecessor.paths[0])], saved['pending'])
            self.assertEqual('observed', saved['items'][0]['state'])
            self.assertEqual(predecessor_bytes, Path(predecessor.paths[0]).read_bytes())

            fresh, fresh_journal, _content = self._accepted_worker(
                'z-first.png', 'queued', 0,
                started_at=0.0, next_name='a-second.png',
            )
            with mock.patch.object(
                watcher_worker.WatcherThread, '_consume_head', autospec=True,
                side_effect=lambda consumer, *_args: consumer.stop_event.set(),
            ) as consume:
                fresh.run()
            consume.assert_called_once()
            saved = watcher_worker.WatchQueueStore.read_journal(fresh_journal)
            self.assertEqual([str(path) for path in fresh.paths], saved['pending'])

    def test_confirmed_job_repairs_lagging_journal_without_replay(self) -> None:
        """Reload a durable job ACK before considering any FIFO dispatch.

        Returns:
            None: A fresh worker adopts the exact saved receipt, acknowledges
                the lagging FIFO without another request, and retains the
                original source and admitted target.
        """
        worker, journal_path, original_bytes = self._accepted_worker(
            'confirmed-before-journal-ack.png', 'queued', 0,
        )
        job = worker.job
        assert job is not None
        job_id = job.id
        item = job.items[0]
        item.transition('confirmed')
        item.attempt_count = 1
        item.server_result = {'uploaded': 1, 'scanned': 1}
        job.bytes_sent = item.size
        self.store.save_job(job)

        binding = connection_binding(
            http_transport.normalize_upload_url(self.config.gallery_url),
            self.config.api_key,
        )
        journal = watcher_worker.WatchQueueStore(
            journal_path, binding, self.profile.absolute(), False,
            allowed_paths=tuple(str(path) for path in worker.paths),
        )
        journal.initialize([])
        journal.reconcile([
            watcher_worker.observe_watch_source(worker.paths[0], time.time()),
        ])
        self.assertEqual('observed', journal.head().state)

        # Model process replacement: no accepted job, binding or FIFO state is
        # taken from the first worker's in-memory snapshots.
        fresh_store = JobStateStore(self.profile / 'upload_state.json')
        fresh_job = fresh_store.get_job(job_id)
        self.assertIsNotNone(fresh_job)
        assert fresh_job is not None
        fresh_bindings = ImportBindings(self.profile / 'flights')
        self.assertEqual({job_id: binding}, fresh_bindings.entries())
        fresh_paths = [Path(saved_item.path) for saved_item in fresh_job.items]
        recovered_worker = ManualUploadThread(
            self.config, fresh_paths, False, _TEST_IMPORT_WORKER_COUNT,
            _TEST_IMPORT_WORKER_COUNT, queue.Queue(), job=fresh_job,
            job_store=fresh_store,
        )

        with mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile), \
                mock.patch.object(
                    watcher_worker.WatcherThread, '_consume_head', autospec=True,
                    side_effect=AssertionError(
                        'Confirmed import was dispatched again.'
                    ),
                ) as consume:
            recovered_worker.run()

        consume.assert_not_called()
        saved = fresh_store.get_job(job_id)
        self.assertEqual('confirmed', saved.items[0].state)
        self.assertEqual(1, saved.items[0].attempt_count)
        self.assertEqual({'uploaded': 1, 'scanned': 1}, saved.items[0].server_result)
        self.assertEqual(item.size, saved.bytes_sent)
        self.assertEqual(original_bytes, Path(saved.items[0].path).read_bytes())
        self.assertEqual({job_id: binding}, fresh_bindings.entries())
        recovered = watcher_worker.WatchQueueStore.read_journal(journal_path)
        self.assertEqual([], recovered['pending'])
        self.assertEqual('acknowledged', recovered['items'][0]['state'])
        self.assertEqual('uploaded', recovered['items'][0]['disposition'])

    def test_running_import_recovers_only_original_unsent_head_after_receipt(self) -> None:
        """Restart an explicitly started Import after its receipt reaches disk.

        Returns:
            None: One recovered worker advances the confirmed first item without
                replay, retains the briefly unavailable second source and sends
                it once when accessible. Both originals remain intact.
        """
        config_store = watcher_state.ConfigStore(self.profile / 'config.json')
        config_store.save(self.config)
        config = self.config = config_store.load()
        mode = mock.MagicMock(spec=GuiModeOwner)
        original, journal_path, first_bytes = self._accepted_worker(
            'z-running-first.png', 'queued', 0,
            started_at=0.0, next_name='a-running-second.png',
            gui_admission=(mode, config_store.mode_port(config)), record_initial_run=True,
        )
        job = original.job
        assert job is not None
        sent: list[str] = []

        def capture_transfer(
            consumer: watcher_worker.WatcherThread, _folder: Path, _endpoint: str,
        ) -> None:
            """Hold the first attempt after its exact receipt and before FIFO ACK.

            Args:
                consumer (WatcherThread): Actual consumer with durable observers.
                _folder (Path): Original selected source's directory.
                _endpoint (str): The legacy gallery endpoint selected for this run.
            Returns:
                None: The second dispatch settles the same queue's final item.
            Raises:
                OSError: Simulated loss of the first queue ACK write.
            """
            journal = consumer._queue
            assert journal is not None
            head = journal.head()
            assert head is not None
            name = Path(head.source.path).name
            digest = hashlib.sha256(Path(head.source.path).read_bytes()).hexdigest()
            journal.update(head, state='dispatching', phase='upload', sha256=digest)
            assert consumer._dispatch_observer is not None
            assert consumer._ack_observer is not None
            consumer._dispatch_observer()
            sent.append(name)
            consumer._ack_observer({'uploaded': 1, 'scanned': 1})
            if name == original.paths[0].name:
                raise OSError('Original queue acknowledgement did not reach disk.')
            journal.update(head, state='acknowledged', disposition='uploaded')

        with (
            mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile),
            mock.patch.object(
                watcher_worker.WatcherThread, '_consume_head', autospec=True,
                side_effect=capture_transfer,
            ),
        ):
            original.run()
            fresh_store = JobStateStore(self.store.path)
            running = fresh_store.get_job(job.id)
            assert running is not None
            self.assertEqual('running', running.restart_state)
            self.assertGreater(running.started_at, 0.0)
            self.assertEqual(['confirmed', 'queued'], [item.state for item in running.items])
            self.assertEqual(['dispatching', 'observed'], [
                row['state'] for row in watcher_worker.WatchQueueStore.read_journal(
                    journal_path,
                )['items']
            ])
            native_restore = watcher_worker.WatchQueueStore.restore
            passive_reads = []

            def restore_running_queue(
                journal: watcher_worker.WatchQueueStore, *, read_only: bool,
            ) -> None:
                """Simulate one local sharing refusal before exact readback.

                Args:
                    journal (WatchQueueStore): Retained queue of the original job.
                    read_only (bool): Both preparation observations are passive.
                Returns:
                    None: The next attempt restores the original durable FIFO.
                Raises:
                    BlockingIOError: The first read is temporarily unavailable.
                """
                self.assertTrue(read_only)
                passive_reads.append(journal.path)
                if len(passive_reads) == 1:
                    raise BlockingIOError(errno.EBUSY, 'Fixture journal is briefly held.')
                native_restore(journal, read_only=read_only)

            with (
                mock.patch.object(watcher_worker.WatchQueueStore, 'restore', new=restore_running_queue),
                mock.patch(
                    'uploader.imports.manual_upload.observe_watch_source',
                    side_effect=FileNotFoundError('The retained source is briefly unavailable.'),
                ) as source_read,
            ):
                recovery, uncertain = prepare_running_import_recovery(
                    config_store, config, mode, fresh_store, job.id, None, queue.Queue(),
                )
            self.assertEqual(0, uncertain)
            source_read.assert_called_once()
            self.assertEqual([journal_path, journal_path], passive_reads)
            assert recovery is not None
            self.assertEqual(original.paths, recovery.paths)
            recovery.run()

        self.assertEqual([path.name for path in original.paths], sent)
        saved = fresh_store.get_job(job.id)
        assert saved is not None
        self.assertEqual('finished', saved.restart_state)
        self.assertEqual(running.started_at, saved.started_at)
        self.assertEqual([1, 1], [item.attempt_count for item in saved.items])
        self.assertEqual(['confirmed', 'confirmed'], [item.state for item in saved.items])
        self.assertEqual(first_bytes, original.paths[0].read_bytes())
        self.assertEqual(original.paths[1].name.encode('utf-8'), original.paths[1].read_bytes())
        self.assertEqual([], watcher_worker.WatchQueueStore.read_journal(journal_path)['pending'])

    def test_running_import_holds_attempt_without_receipt_and_committed_cancel(self) -> None:
        """Hold a possible send, a changed source or a durably accepted Cancel.

        Returns:
            None: A fresh recovery cannot bypass the first possible dispatch
                restart a canceled Import, or dispatch a source changed after
                preparation. The original authority retains its exact bytes.
        """
        config_store = watcher_state.ConfigStore(self.profile / 'config.json')
        config_store.save(self.config)
        config = self.config = config_store.load()
        mode = mock.MagicMock(spec=GuiModeOwner)
        for scenario in (
            'dispatching', 'cancelled', 'cancelled-before-head', 'changed-after-prepare',
        ):
            with self.subTest(scenario=scenario):
                original, journal_path, original_bytes = self._accepted_worker(
                    scenario + '-first.png', 'queued', 0,
                    started_at=0.0, next_name=scenario + '-second.png',
                    gui_admission=(mode, config_store.mode_port(config)), record_initial_run=True,
                )
                job = original.job
                assert job is not None
                if scenario == 'cancelled-before-head':
                    original.stop()

                def interrupt_head(
                    consumer: watcher_worker.WatcherThread, _folder: Path, _endpoint: str,
                ) -> None:
                    """Stop before send or interrupt just after the pre-send marker.

                    Args:
                        consumer (WatcherThread): Existing Import FIFO consumer.
                        _folder (Path): Parent of the accepted source.
                        _endpoint (str): Exact original legacy endpoint.
                    Returns:
                        None: A Cancel request closes the dispatch gate.
                    Raises:
                        OSError: The process stops before its attempt count updates.
                    """
                    if scenario == 'cancelled':
                        original.stop()
                        return
                    if scenario == 'changed-after-prepare':
                        raise OSError('Interrupted before entering any request.')
                    journal = consumer._queue
                    assert journal is not None
                    head = journal.head()
                    assert head is not None
                    digest = hashlib.sha256(original_bytes).hexdigest()
                    journal.update(head, state='dispatching', phase='upload', sha256=digest)
                    raise OSError('Interruption after the independent dispatch marker.')

                with (
                    mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile),
                    mock.patch.object(
                        watcher_worker.WatcherThread, '_consume_head', autospec=True,
                        side_effect=interrupt_head,
                    ) as consume,
                ):
                    original.run()
                    fresh_store = JobStateStore(self.store.path)
                    saved = fresh_store.get_job(job.id)
                    assert saved is not None
                    self.assertEqual(0, saved.items[0].attempt_count)
                    state_bytes = fresh_store.path.read_bytes()
                    journal_bytes = journal_path.read_bytes()
                    if scenario == 'dispatching':
                        self.assertEqual('running', saved.restart_state)
                        self.assertEqual((None, 1), prepare_running_import_recovery(
                            config_store, config, mode, fresh_store, job.id, None, queue.Queue(),
                        ))
                    elif scenario == 'changed-after-prepare':
                        prepared, uncertain = prepare_running_import_recovery(
                            config_store, config, mode, fresh_store, job.id, None, queue.Queue(),
                        )
                        self.assertEqual(0, uncertain)
                        assert prepared is not None
                        replacement = b'Updated source after preparation.'
                        original.paths[1].write_bytes(replacement)
                        prepared.run()
                        self.assertEqual(replacement, original.paths[1].read_bytes())
                    else:
                        self.assertEqual('cancelled', saved.restart_state)
                        with self.assertRaises(ValueError):
                            prepare_running_import_recovery(
                                config_store, config, mode, fresh_store, job.id, None, queue.Queue(),
                            )
                    if scenario == 'cancelled-before-head':
                        consume.assert_not_called()
                    else:
                        consume.assert_called_once()
                    self.assertEqual(state_bytes, fresh_store.path.read_bytes())
                    self.assertEqual(journal_bytes, journal_path.read_bytes())
                    self.assertEqual(original_bytes, original.paths[0].read_bytes())

    def test_explicit_import_resume_preserves_pause_until_exact_worker_admission(self) -> None:
        """Keep exact Pause and FIFO bytes through invalid or abandoned Resume.

        Returns:
            None: Prior-schema, replaced target, damaged projection and stale
                worker cannot clear a durable pause or enter the transfer path.
        """
        original, journal_path, first_bytes = self._accepted_worker(
            'resume-first.png', 'queued', 0, next_name='resume-second.png',
        )
        job = original.job
        assert job is not None
        config_store = watcher_state.ConfigStore(self.profile / 'config.json')
        config_store.save(self.config)
        config = config_store.load()
        endpoint = http_transport.normalize_upload_url(config.gallery_url)
        binding = connection_binding(endpoint, config.api_key)
        bindings = ImportBindings(self.profile / 'flights')
        journal = watcher_worker.WatchQueueStore(
            journal_path, binding, self.profile.absolute(), False,
            allowed_paths=tuple(str(path) for path in original.paths),
        )
        journal.initialize([])
        journal.reconcile([
            watcher_worker.observe_watch_source(path, time.time()) for path in original.paths
        ])
        clean_journal = journal_path.read_bytes()
        mode = mock.MagicMock(spec=GuiModeOwner)
        events = queue.Queue()

        with mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile), mock.patch.object(
            watcher_worker.WatcherThread, '_consume_head',
            side_effect=AssertionError('A refused or discarded Resume reached dispatch.'),
        ) as consume:
            legacy = job.to_dict()
            for name in ('paused', 'pause_revision', 'pause_client_thumbnails'):
                legacy.pop(name)
            doc = state_store.load_upload_state_for_mutation(self.store.path)
            doc['jobs'][job.id] = legacy
            atomic_write_json(self.store.path, doc)
            clean_legacy = self.store.path.read_bytes()
            self.assertIs(self.store.get_job(job.id).paused, False)
            with self.assertRaisesRegex(ValueError, 'no verified durable Pause'):
                prepare_paused_import_resume(config_store, config, mode, self.store, job.id, None, events)
            self.assertEqual(clean_legacy, self.store.path.read_bytes())
            with self.assertRaises(ValueError):
                ImportJob.from_dict({**legacy, 'paused': True})

            job.paused = True
            job.pause_revision += 1
            job.pause_client_thumbnails = False
            self.store.save_job(job, expected_pause_revision=0)
            paused_bytes = self.store.path.read_bytes()
            with self.assertRaisesRegex(ValueError, 'Use Resume'):
                read_verified_import_retry(
                    self.store, bindings, job.id, binding=binding,
                    generation=config._snapshot_token, approval=None,
                )
            with self.assertRaisesRegex(ValueError, 'no verified current gallery binding'):
                prepare_paused_import_resume(
                    config_store, replace(config, gallery_url='https://other.example.test'),
                    mode, self.store, job.id, None, events,
                )
            journal_path.unlink()
            with self.assertRaises((OSError, ValueError)):
                prepare_paused_import_resume(config_store, config, mode, self.store, job.id, None, events)
            self.assertFalse(journal_path.exists())
            damaged = json.loads(clean_journal)
            damaged['pending'].reverse()
            atomic_write_json(journal_path, damaged)
            corrupted_bytes = journal_path.read_bytes()
            with self.assertRaises(ValueError):
                prepare_paused_import_resume(config_store, config, mode, self.store, job.id, None, events)
            self.assertEqual(corrupted_bytes, journal_path.read_bytes())
            self.assertEqual(paused_bytes, self.store.path.read_bytes())

            journal_path.write_bytes(clean_journal)
            mode.reset_mock()
            native_restore = watcher_worker.WatchQueueStore.restore
            native_reads: list[Path] = []

            def restore_after_busy(
                original_queue: watcher_worker.WatchQueueStore, *, read_only: bool,
            ) -> None:
                """Inject one known transient sharing failure before genuine readback.

                Args:
                    original_queue (WatchQueueStore): The exact paused FIFO owner.
                    read_only (bool): Both preparation attempts must be read only.
                Returns:
                    None: The second attempt reads the actual persisted queue.
                Raises:
                    BlockingIOError: The first verified path read is temporarily busy.
                """
                self.assertTrue(read_only)
                native_reads.append(original_queue.path)
                if len(native_reads) == 1:
                    raise BlockingIOError(errno.EBUSY, 'fixture sharing conflict')
                self.assertEqual(1, mode.acquire.return_value.close.call_count)
                native_restore(original_queue, read_only=read_only)

            waiting = mock.Mock(spec=threading.Event)
            waiting.is_set.return_value = False
            waiting.wait.return_value = False

            native_open = state_store.os.open

            def retry_one_transient_open(
                target_path: Path,
            ) -> tuple[ManualUploadThread | None, int, int]:
                """Retry one typed state or binding read after native EBUSY.

                Args:
                    target_path (Path): Exact durable Import document to hold once.
                Returns:
                    tuple[ManualUploadThread | None, int, int]: Unstarted worker,
                        excluded uncertainty count and targeted open count.
                Raises:
                    OSError: Any nontransient native read error remains terminal.
                """
                targeted_opens = 0

                def hold_first_open(
                    path: str | Path, flags: int, file_mode: int | None = None, *,
                    dir_fd: int | None = None,
                ) -> int:
                    """Fail the selected document once and preserve all other opens.

                    Args:
                        path (str | Path): Exact requested profile entry.
                        flags (int): Native file-open flags.
                        file_mode (int | None): Optional creation mode.
                        dir_fd (int | None): Optional directory descriptor.
                    Returns:
                        int: Native descriptor after the injected first refusal.
                    Raises:
                        BlockingIOError: The selected document is temporarily busy.
                    """
                    nonlocal targeted_opens
                    if Path(path) == target_path:
                        targeted_opens += 1
                        if targeted_opens == 1:
                            raise BlockingIOError(
                                errno.EBUSY, 'fixture transient ledger read',
                            )
                        self.assertEqual(
                            targeted_opens - 1,
                            mode.acquire.return_value.close.call_count,
                        )
                    if dir_fd is None:
                        if file_mode is None:
                            return native_open(path, flags)
                        return native_open(path, flags, file_mode)
                    if file_mode is None:
                        return native_open(path, flags, dir_fd=dir_fd)
                    return native_open(path, flags, file_mode, dir_fd=dir_fd)

                with mock.patch.object(
                    state_store.os, 'open', side_effect=hold_first_open,
                ):
                    prepared_worker, excluded = prepare_paused_import_resume(
                        config_store, config, mode, self.store, job.id, None, events,
                        cancelled=waiting,
                    )
                return prepared_worker, excluded, targeted_opens

            for transient_path in (self.store.path, bindings.path):
                with self.subTest(transient_path=transient_path.name):
                    mode.reset_mock()
                    waiting.wait.reset_mock()
                    recovered_worker, excluded, open_count = retry_one_transient_open(
                        transient_path,
                    )
                    waiting.wait.assert_called_once()
                    self.assertEqual(2, open_count)
                    self.assertEqual(2, mode.acquire.return_value.close.call_count)
                    self.assertEqual(0, excluded)
                    self.assertIsNotNone(recovered_worker)
                    assert recovered_worker is not None
                    self.assertFalse(recovered_worker.is_alive())
                    self.assertEqual(paused_bytes, self.store.path.read_bytes())
                    self.assertEqual(clean_journal, journal_path.read_bytes())

            mode.reset_mock()
            waiting.wait.reset_mock()
            with mock.patch.object(
                watcher_worker.WatchQueueStore, 'restore', autospec=True,
                side_effect=restore_after_busy,
            ):
                prepared, uncertain = prepare_paused_import_resume(
                    config_store, config, mode, self.store, job.id, None, events,
                    cancelled=waiting,
                )
            waiting.wait.assert_called_once()
            self.assertEqual([journal_path, journal_path], native_reads)
            self.assertEqual(2, mode.acquire.return_value.close.call_count)
            self.assertEqual(0, uncertain)
            self.assertIsNotNone(prepared)
            assert prepared is not None
            self.assertFalse(prepared.is_alive())
            self.assertEqual(paused_bytes, self.store.path.read_bytes())
            self.assertEqual(clean_journal, journal_path.read_bytes())

            waiting.wait.reset_mock()
            waiting.wait.return_value = True
            with mock.patch.object(
                watcher_worker.WatchQueueStore, 'restore',
                side_effect=BlockingIOError(errno.EAGAIN, 'fixture read interrupted'),
            ) as interrupted:
                discarded, excluded = prepare_paused_import_resume(
                    config_store, config, mode, self.store, job.id, None, events,
                    cancelled=waiting,
                )
            interrupted.assert_called_once()
            waiting.wait.assert_called_once()
            self.assertIsNone(discarded)
            self.assertEqual(0, excluded)
            self.assertEqual(paused_bytes, self.store.path.read_bytes())
            self.assertEqual(clean_journal, journal_path.read_bytes())

            # A later explicit command sequence supersedes the older unstarted worker.
            for paused in (False, True):
                previous = job.pause_revision
                job.paused = paused
                job.pause_revision += 1
                self.store.save_job(job, expected_pause_revision=previous)
            latest = self.store.path.read_bytes()
            prepared.run()
            self.assertEqual(latest, self.store.path.read_bytes())
            self.assertEqual(clean_journal, journal_path.read_bytes())
            self.assertEqual(first_bytes, original.paths[0].read_bytes())
            self.assertEqual(binding, bindings.entries()[job.id])
            consume.assert_not_called()

    def test_pause_and_cancel_withdraw_prepared_import_dispatch(self) -> None:
        """Change operator intent at the last pre-dispatch checkpoint.

        Returns:
            None: Pause leaves the same head eligible on resume; Cancel
                retains the original without a dispatch marker or a retry.
        """
        for action in ('pause', 'cancel'):
            with self.subTest(action=action):
                worker, journal_path, original = self._accepted_worker(
                    f'{action}-prepared.png', 'queued', 0,
                )
                job = worker.job
                assert job is not None
                ready, release = threading.Event(), threading.Event()
                refused = threading.Event()
                sent: list[Path] = []

                def transfer(
                    _endpoint: str, _key: str, path: Path, _thumbnails: bool,
                    *, before_dispatch: Callable[[], None], **_prepared: object,
                ) -> dict[str, JsonValue]:
                    """Hold the first prepared request before its actual marker.

                    Args:
                        _endpoint (str): Captured gallery upload route.
                        _key (str): Fixture gallery credential.
                        path (Path): Exact source to send after admission.
                        _thumbnails (bool): Server thumbnail selection.
                        before_dispatch (Callable[[], None]): Owner's final guard.
                        **_prepared (object{}): Multipart metadata and request options.
                    Returns:
                        dict[str, JsonValue]: Synthetic verified server receipt.
                    Raises:
                        TimeoutError: The fixture did not release its barrier.
                        UploadPreparationError: The exact dispatch was withdrawn.
                    """
                    if not ready.is_set():
                        ready.set()
                        if not release.wait(_IMPORT_CONTROL_WAIT_SECONDS):
                            raise TimeoutError('Prepared import was not released.')
                    try:
                        before_dispatch()
                    except http_transport.UploadPreparationError:
                        refused.set()
                        raise
                    sent.append(path)
                    return {'ok': True, 'uploaded': 1, 'scanned': 1}

                with (
                    mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile),
                    mock.patch.object(watcher_worker.watch_common.FileStabilityTracker,
                                      'stable', return_value=True),
                    mock.patch.object(watcher_worker.WatcherThread,
                                      'sim_camera_metadata_fields', return_value={}),
                    mock.patch.object(worker.remote_inventory, 'refresh', return_value=True),
                    mock.patch.object(worker.remote_inventory, 'has_hash', return_value=False),
                    mock.patch.object(http_transport, 'multipart_upload', side_effect=transfer),
                ):
                    worker.start()
                    try:
                        self.assertTrue(ready.wait(_IMPORT_CONTROL_WAIT_SECONDS))
                        if action == 'pause':
                            worker.pause()
                        else:
                            worker.stop()
                        release.set()
                        self.assertTrue(refused.wait(_IMPORT_CONTROL_WAIT_SECONDS))
                        self.assertEqual([], sent)
                        self.assertEqual(0, self.store.get_job(job.id).items[0].attempt_count)
                        if action == 'pause':
                            worker.resume()
                        worker.join(_IMPORT_CONTROL_WAIT_SECONDS)
                        self.assertFalse(worker.is_alive())
                    finally:
                        release.set()
                        if worker.is_alive():
                            worker.stop()
                            worker.join(_IMPORT_CONTROL_WAIT_SECONDS)

                saved = self.store.get_job(job.id).items[0]
                self.assertEqual(original, Path(saved.path).read_bytes())
                journal = watcher_worker.WatchQueueStore.read_journal(journal_path)
                self.assertNotEqual('retry_wait', journal['items'][0]['state'])
                if action == 'pause':
                    self.assertEqual([Path(saved.path)], sent)
                    self.assertEqual(1, saved.attempt_count)
                    self.assertEqual('confirmed', saved.state)
                else:
                    self.assertEqual([], sent)
                    self.assertEqual(0, saved.attempt_count)
                    self.assertEqual('cancelled', saved.state)

    def test_unverified_saved_import_outcome_does_not_clear_or_dispatch_head(self) -> None:
        """Keep the exact pending FIFO when a terminal job label lacks a receipt.

        Returns:
            None: Invalid or inventory-only evidence leaves original bytes,
                journal and incomplete job available for scoped review.
        """
        for state in ('confirmed', 'skipped_duplicate'):
            with self.subTest(state=state):
                worker, journal_path, original = self._accepted_worker(
                    f'unverified-{state}.png', 'queued', 0,
                )
                job = worker.job
                assert job is not None
                item = job.items[0]
                item.transition(state)
                if state == 'confirmed':
                    item.attempt_count = 1
                    item.server_result = {'uploaded': True, 'scanned': 1}
                self.store.save_job(job)
                binding = connection_binding(
                    http_transport.normalize_upload_url(self.config.gallery_url),
                    self.config.api_key,
                )
                journal = watcher_worker.WatchQueueStore(
                    journal_path, binding, self.profile.absolute(), False,
                    allowed_paths=tuple(str(path) for path in worker.paths),
                )
                journal.initialize([])
                journal.reconcile([
                    watcher_worker.observe_watch_source(worker.paths[0], time.time()),
                ])
                saved_journal = journal_path.read_bytes()

                with (
                    mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile),
                    mock.patch.object(watcher_worker.WatcherThread, '_consume_head') as consume,
                ):
                    worker.run()

                consume.assert_not_called()
                self.assertEqual(saved_journal, journal_path.read_bytes())
                self.assertEqual(original, worker.paths[0].read_bytes())
                saved = self.store.get_job(job.id)
                self.assertEqual(0.0, saved.finished_at)
                self.assertEqual(state, saved.items[0].state)
                self.assertEqual(item.attempt_count, saved.items[0].attempt_count)
                completion = next(
                    event for event in worker.events.queue
                    if isinstance(event, dict) and event.get('kind') == 'job_completed'
                )
                self.assertTrue(completion['payload']['needs_review'])


if __name__ == '__main__':
    unittest.main()
