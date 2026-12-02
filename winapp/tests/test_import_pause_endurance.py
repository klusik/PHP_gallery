# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_import_pause_endurance.py
# Module Type: Portable Import endurance regression
# Purpose: Keep repeated durable Import Pause and Resume bounded over virtual days.
# Responsibilities: Exercise the real manual worker and durable FIFO with
#   deterministic local transport boundaries and profile storage.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Prove repeated explicit Import pauses retain exact FIFO intent."""

import hashlib
import json
import os
from pathlib import Path
import queue
import tempfile
import threading
import time
from typing import Callable
import unittest
from unittest import mock

from uploader import http_transport
from uploader.flight_jobs import IMPORT_BINDINGS_MAX_BYTES
from uploader.flight_jobs import ImportBindings, connection_binding
from uploader.imports import manual_upload
from uploader.imports.manual_upload import ManualUploadThread
from uploader.linked_upload import UploadPipelineLease
from uploader.mode_coordinator import ModeConfigPort
from uploader.models import ImportItem, ImportJob
from uploader.state_store import JobStateStore, _UPLOAD_STATE_RMW_MAX_BYTES
from uploader.watcher import state as watcher_state
from uploader.watcher.queue import WATCH_QUEUE_MAX_BYTES, WatchQueueStore
from uploader.watcher.workers import watcher as watcher_worker

# Purpose: Bound the selected FIFO size while retaining multiple pause cycles.
# Type: int. Units: accepted source files. Scope: one endurance Import job.
# Consumers: ImportPauseEnduranceTests.test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage.
# Rationale: Five originals permit two retry-only days and three visible FIFO continuations.
IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT = 5

# Purpose: Advance durable queue time without sleeping or contacting a server.
# Type: int. Units: seconds per virtual day. Scope: one repeated-session fixture.
# Consumers: ImportPauseEnduranceTests.test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage.
# Rationale: A full day makes stale local deadlines eligible while keeping the fixture immediate.
IMPORT_PAUSE_ENDURANCE_DAY_SECONDS = 24 * 60 * 60

# Purpose: Keep generated source rows small while retaining distinct identities.
# Type: int. Units: bytes. Scope: one accepted source in the endurance job.
# Consumers: ImportPauseEnduranceTests.test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage.
# Rationale: 256 bytes exercises exact hashes without becoming a throughput test.
IMPORT_PAUSE_ENDURANCE_SOURCE_BYTES = 256

# Purpose: Release each physical worker promptly when the controlled boundary fails.
# Type: float. Units: seconds. Scope: one real Import thread and its teardown.
# Consumers: ImportPauseEnduranceTests.test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage.
# Rationale: Five seconds covers ordinary local settlement without masking hangs.
IMPORT_PAUSE_ENDURANCE_JOIN_SECONDS = 5.0
# Purpose: Repeat a temporary inventory fault on the same retained head.
# Type: int. Units: sessions. Scope: the two initial virtual days of one job.
# Consumers: ImportPauseEnduranceTests.test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage.
# Rationale: Two failures show retry continuity across reopening before any dispatch.
IMPORT_PAUSE_ENDURANCE_RETRY_SESSIONS = 2


class _FixtureModeWork:
    """Provide the worker's cancellation checkpoint without platform storage."""

    def __init__(self, owner: '_FixtureModeOwner') -> None:
        """Track one acquired fixture mode lifetime.

        Args:
            owner (_FixtureModeOwner): Counter owning this admitted work token.

        Returns:
            None: One active fixture token is registered.
        """
        self.owner = owner

    def checkpoint(self) -> None:
        """Allow the local fixture's upload checkpoint.

        Returns:
            None: The portable test does not model changing desktop settings.
        """

    def close(self) -> None:
        """Release one fixture mode lifetime.

        Returns:
            None: Decrements the shared active-token count.
        """
        self.owner.active -= 1


class _FixtureModeOwner:
    """Supply the shared worker's expected mode lease in this portable test."""

    def __init__(self) -> None:
        """Initialize one idle fixture owner.

        Returns:
            None: No worker has acquired this mode owner yet.
        """
        self.active = 0
        self.maximum_active = 0

    def acquire(self, kind: str, config: ModeConfigPort) -> _FixtureModeWork:
        """Admit only the legacy test mode and return its closeable token.

        Args:
            kind (str): Requested upload mode.
            config (ModeConfigPort): Captured saved profile port from the real worker.

        Returns:
            _FixtureModeWork: Token used by worker checkpoints and teardown.

        Raises:
            AssertionError: A linked mode unexpectedly entered this legacy test.
        """
        if kind != 'legacy' or config is None:
            raise AssertionError('The fixture received an unexpected mode admission.')
        self.active += 1
        self.maximum_active = max(self.maximum_active, self.active)
        if self.active != 1:
            raise AssertionError('Multiple fixture mode leases overlapped.')
        return _FixtureModeWork(self)


class ImportPauseEnduranceTests(unittest.TestCase):
    """Retain one ordered accepted Import through multiple explicit sessions."""

    def test_repeated_virtual_day_pause_resume_preserves_fifo_and_storage(self) -> None:
        """Retry safe temporary failures and resume one exact durable FIFO.

        Returns:
            None: One real worker dispatches each source once, stores bounded
                accepted evidence, and releases the pipeline owner per session.
        """
        with tempfile.TemporaryDirectory(prefix='winapp-import-endurance-') as folder:
            profile = Path(folder).resolve()
            source_dir = profile / 'sources'
            source_dir.mkdir()
            sources: list[Path] = []
            originals: dict[str, bytes] = {}
            job = ImportJob.create(
                'files', 'Repeated pause endurance', 'Fixture gallery',
            )
            for index in range(IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT):
                name = f'{index + 1:02d}-endurance.png'
                content = bytes(
                    (index + offset) % 256
                    for offset in range(IMPORT_PAUSE_ENDURANCE_SOURCE_BYTES)
                )
                path = source_dir / name
                path.write_bytes(content)
                sources.append(path)
                originals[name] = content
                job.items.append(ImportItem(
                    f'endurance-{index + 1}', str(path), name,
                    state='queued', size=len(content),
                    sha256=hashlib.sha256(content).hexdigest(),
                ))
            job.bytes_total = sum(len(content) for content in originals.values())
            config = watcher_state.WatcherConfig(
                gallery_url='https://gallery.example.test',
                api_key='endurance-fixture-key',
                watched_folder=str(source_dir),
                delete_uploaded_files=False,
                create_thumbnails=False,
                manual_thumbnail_mode='server',
            )
            config_store = watcher_state.ConfigStore(profile / 'config.json')
            config_store.save(config)
            config = config_store.load()
            store = JobStateStore(profile / 'upload_state.json')
            store.save_job(job)
            binding = connection_binding(
                http_transport.normalize_upload_url(config.gallery_url),
                config.api_key,
            )
            bindings = ImportBindings(profile / 'flights')
            bindings.admit_job(store, job, binding)
            binding_bytes = bindings.path.read_bytes()

            virtual_now = [time.time()]
            dispatches = {path.name: 0 for path in sources}
            current_worker: list[ManualUploadThread] = []
            retry_only_sessions = 0
            retry_head_id: str | None = None
            original_fifo: list[tuple[str, int, str]] | None = None
            continuation_sessions = 0
            dispatch_active = 0
            maximum_dispatch_active = 0
            pipeline_active = 0
            maximum_pipeline_active = 0
            initial_pause_publications = 0
            owner_lock = threading.Lock()
            observations: list[dict[str, int | float | bool]] = []
            mode_owner = _FixtureModeOwner()

            original_queue = manual_upload._import_queue_for_binding
            real_save = JobStateStore.save_job

            def save_without_first_confirmation(
                owner: JobStateStore, row: ImportJob, *,
                expected_pause_revision: int | None = None,
            ) -> None:
                """Lose the completion notification after the exact first Pause writes.

                Args:
                    owner (JobStateStore): Actual accepted-work ledger writer.
                    row (ImportJob): Candidate with original immutable job and items.
                    expected_pause_revision (int | None): Authorized previous revision
                        or None for an unrelated ordinary item transition.
                Returns:
                    None: Normal writes complete through the actual owner.
                Raises:
                    OSError: One durable write succeeded but the caller lost confirmation.
                """
                nonlocal initial_pause_publications
                first_pause = expected_pause_revision == 0 and row.paused
                if first_pause:
                    initial_pause_publications += 1
                real_save(owner, row, expected_pause_revision=expected_pause_revision)
                if first_pause:
                    raise OSError('Fixture lost the durable Pause completion notification.')

            def virtual_queue(
                row: ImportJob, fingerprint: str, target: None,
            ) -> WatchQueueStore:
                """Set the real FIFO's injectable clock for every session.

                Args:
                    row (ImportJob): Exact accepted Import and source selection.
                    fingerprint (str): Original authorized destination fingerprint.
                    target (None): Legacy mode has no delegated target.
                Returns:
                    WatchQueueStore: The unchanged durable queue owner with virtual time.
                """
                journal = original_queue(row, fingerprint, target)
                journal.clock = lambda: virtual_now[0]
                return journal

            def inventory_refresh(
                _endpoint: str, _key: str, candidates: list[dict[str, object]],
                *, force: bool = False,
            ) -> bool:
                """Return inventory locally and retain two safe head failures.

                Args:
                    _endpoint (str): Captured endpoint never contacted by this fixture.
                    _key (str): Captured credential omitted from evidence.
                    candidates (list[dict[str, object]]): Exact local inventory descriptors.
                    force (bool): Explicit refresh signal from the shared worker.

                Returns:
                    bool: Whether the deterministic in-memory inventory is available.
                """
                nonlocal retry_only_sessions
                if len(candidates) != 1:
                    return True
                if (candidates[0].get('filename') == sources[0].name
                        and retry_only_sessions < IMPORT_PAUSE_ENDURANCE_RETRY_SESSIONS):
                    retry_only_sessions += 1
                    if not current_worker[-1].request_persistent_pause():
                        raise AssertionError('Temporary inventory failure lost Pause intent.')
                    return False
                return True

            def local_upload(
                _endpoint: str, _key: str, path: Path, _thumbnails: bool, *,
                before_dispatch: Callable[[], None], **_fields: object,
            ) -> dict[str, bool | int]:
                """Run the real write-ahead callback and return a local receipt.

                Args:
                    _endpoint (str): Captured endpoint with no socket opened.
                    _key (str): Captured credential omitted from evidence.
                    path (Path): Exact original selected by the durable FIFO.
                    _thumbnails (bool): Server-thumbnail mode selected by the fixture.
                    before_dispatch (Callable[[], None]): Real write-ahead callback.
                    **_fields (object{}): Multipart metadata passed by the transport owner.

                Returns:
                    dict[str, bool | int]: Success in ok, with uploaded and scanned counts.

                Raises:
                    AssertionError: An original source was dispatched more than once.
                """
                nonlocal dispatch_active, maximum_dispatch_active
                before_dispatch()
                with owner_lock:
                    dispatch_active += 1
                    maximum_dispatch_active = max(
                        maximum_dispatch_active, dispatch_active,
                    )
                try:
                    dispatches[path.name] += 1
                    if dispatches[path.name] != 1:
                        raise AssertionError('An accepted original was dispatched twice.')
                    if continuation_sessions < IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT - 1:
                        current_worker[-1].request_persistent_pause()
                    return {'ok': True, 'uploaded': 1, 'scanned': 1}
                finally:
                    with owner_lock:
                        dispatch_active -= 1

            original_acquire = UploadPipelineLease.acquire
            original_release = UploadPipelineLease.release

            def tracked_acquire(lease: UploadPipelineLease) -> None:
                """Count actual profile-wide pipeline ownership.

                Args:
                    lease (UploadPipelineLease): Real uploader profile owner.

                Returns:
                    None: Acquires the native owner and records its lifetime.
                """
                nonlocal pipeline_active, maximum_pipeline_active
                self.assertIs(current_worker[-1], threading.current_thread())
                self.assertTrue(current_worker[-1].is_alive())
                original_acquire(lease)
                with owner_lock:
                    pipeline_active += 1
                    maximum_pipeline_active = max(
                        maximum_pipeline_active, pipeline_active,
                    )
                    if pipeline_active != 1:
                        raise AssertionError('Multiple physical pipeline owners overlapped.')

            def tracked_release(lease: UploadPipelineLease) -> None:
                """Release the pipeline before the next simulated session.

                Args:
                    lease (UploadPipelineLease): Exact active profile owner.

                Returns:
                    None: Releases the native owner and clears its counter.
                """
                nonlocal pipeline_active
                try:
                    original_release(lease)
                finally:
                    with owner_lock:
                        pipeline_active -= 1

            def make_worker(resume: bool) -> ManualUploadThread:
                """Construct a fresh normal worker from the persisted job.

                Args:
                    resume (bool): Whether this is an explicit paused continuation.

                Returns:
                    ManualUploadThread: Unstarted real Import worker for this session.

                Raises:
                    AssertionError: Durable state does not permit the requested session.
                """
                fresh_store = JobStateStore(profile / 'upload_state.json')
                fresh_job = fresh_store.get_job(job.id)
                if fresh_job is None:
                    raise AssertionError('Accepted Import disappeared between sessions.')
                if resume:
                    if not fresh_job.paused:
                        raise AssertionError('Resume did not read an exact durable Pause.')
                    paused_bytes = fresh_store.path.read_bytes()
                    worker, uncertain = manual_upload.prepare_paused_import_resume(
                        config_store, config, mode_owner, fresh_store, job.id,
                        None, queue.Queue(),
                    )
                    if uncertain or worker is None:
                        raise AssertionError('Exact paused FIFO was not resumable.')
                    self.assertEqual(paused_bytes, fresh_store.path.read_bytes())
                else:
                    worker = manual_upload.create_import_worker(
                        config_store, config, mode_owner, fresh_store, fresh_job,
                        list(sources), None, False, queue.Queue(),
                    )
                current_worker[:] = [worker]
                return worker

            try:
                with (
                    mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                    mock.patch.object(time, 'time', side_effect=lambda: virtual_now[0]),
                    mock.patch.object(manual_upload, '_import_queue_for_binding', side_effect=virtual_queue),
                    mock.patch.object(JobStateStore, 'save_job', save_without_first_confirmation),
                    mock.patch.object(UploadPipelineLease, 'acquire', tracked_acquire),
                    mock.patch.object(UploadPipelineLease, 'release', tracked_release),
                    mock.patch.object(
                        watcher_worker.WatcherThread, 'sim_camera_metadata_fields',
                        return_value={},
                    ),
                    mock.patch.object(
                        watcher_worker.watch_common.FileStabilityTracker, 'stable',
                        return_value=True,
                    ),
                    mock.patch.object(
                        http_transport, 'multipart_upload', side_effect=local_upload,
                    ),
                ):
                    total_sessions = IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT + IMPORT_PAUSE_ENDURANCE_RETRY_SESSIONS
                    for session_index in range(total_sessions):
                        if session_index:
                            virtual_now[0] += IMPORT_PAUSE_ENDURANCE_DAY_SECONDS
                        worker = make_worker(resume=session_index > 0)
                        worker.remote_inventory.refresh = inventory_refresh
                        worker.remote_inventory.has_hash = lambda _digest: False
                        worker.start()
                        worker.join(IMPORT_PAUSE_ENDURANCE_JOIN_SECONDS)
                        if worker.is_alive():
                            worker.stop()
                            worker.join(IMPORT_PAUSE_ENDURANCE_JOIN_SECONDS)
                            self.fail('The physical Import worker did not retire at its checkpoint.')
                        self.assertEqual(0, pipeline_active)
                        self.assertEqual(0, dispatch_active)
                        self.assertEqual(0, mode_owner.active)

                        persisted = JobStateStore(
                            profile / 'upload_state.json',
                        ).get_job(job.id)
                        self.assertIsNotNone(persisted)
                        assert persisted is not None
                        journal_path = (
                            profile / 'import-queues' / job.id / 'watch-drain.json'
                        )
                        journal = WatchQueueStore.read_journal(journal_path)
                        pending = journal['pending']
                        self.assertIsInstance(pending, list)
                        self.assertEqual(
                            [str(path) for path in sources if dispatches[path.name] == 0],
                            pending,
                        )
                        self.assertEqual([item.id for item in job.items], [item.id for item in persisted.items])
                        fifo = [
                            (entry['item_id'], entry['sequence'], entry['source']['path'])
                            for entry in journal['items']
                        ]
                        if original_fifo is None:
                            original_fifo = fifo
                        self.assertEqual(original_fifo, fifo)
                        should_remain_paused = session_index < total_sessions - 1
                        self.assertIs(persisted.paused, should_remain_paused)
                        if should_remain_paused:
                            self.assertEqual(
                                (session_index * 2) + 1, persisted.pause_revision,
                            )
                            self.assertEqual(0.0, persisted.finished_at)
                        else:
                            self.assertGreater(persisted.finished_at, 0.0)
                            self.assertEqual(
                                (total_sessions - 1) * 2,
                                persisted.pause_revision,
                            )

                        if session_index < IMPORT_PAUSE_ENDURANCE_RETRY_SESSIONS:
                            if retry_head_id is None:
                                retry_head_id = journal['items'][0]['item_id']
                            self.assertEqual(
                                retry_head_id, journal['items'][0]['item_id'],
                            )
                            self.assertEqual(0, sum(dispatches.values()))
                            self.assertEqual('retry_wait', journal['items'][0]['state'])
                            self.assertEqual('inventory', journal['items'][0]['phase'])
                            self.assertEqual(
                                session_index + 1, journal['items'][0]['attempts'],
                            )
                            self.assertEqual(
                                0, persisted.items[0].attempt_count,
                            )
                        elif should_remain_paused:
                            continuation_sessions += 1

                        unresolved = [
                            entry for entry in journal['items']
                            if entry['state'] not in ('acknowledged', 'skipped')
                        ]
                        oldest = min(
                            entry['source']['first_seen'] for entry in unresolved
                        ) if unresolved else virtual_now[0]
                        observations.append({
                            'session': session_index + 1,
                            'oldest_pending_seconds': virtual_now[0] - oldest,
                            'pending': len(pending),
                            'pause_revision': persisted.pause_revision,
                            'paused': persisted.paused,
                            'dispatches': sum(dispatches.values()),
                            'queue_bytes': journal_path.stat().st_size,
                            'state_bytes': store.path.stat().st_size,
                            'binding_bytes': bindings.path.stat().st_size,
                        })
                        self.assertEqual({job.id: binding}, bindings.entries())
                        self.assertEqual(binding_bytes, bindings.path.read_bytes())
                        accepted = worker.job_store.inspect_jobs_for_target_change()
                        self.assertEqual([job.id], [row.id for row in accepted])
                        self.assertLessEqual(
                            observations[-1]['queue_bytes'],
                            WATCH_QUEUE_MAX_BYTES,
                        )
                        self.assertLessEqual(
                            observations[-1]['state_bytes'],
                            _UPLOAD_STATE_RMW_MAX_BYTES,
                        )
                        self.assertLessEqual(
                            observations[-1]['binding_bytes'],
                            IMPORT_BINDINGS_MAX_BYTES,
                        )

                self.assertEqual(IMPORT_PAUSE_ENDURANCE_RETRY_SESSIONS, retry_only_sessions)
                self.assertEqual(1, initial_pause_publications)
                self.assertEqual(IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT - 1,
                                 continuation_sessions)
                self.assertEqual(1, maximum_dispatch_active)
                self.assertEqual(1, maximum_pipeline_active)
                self.assertEqual(0, pipeline_active)
                self.assertEqual(0, dispatch_active)
                self.assertEqual(0, mode_owner.active)
                self.assertEqual(1, mode_owner.maximum_active)
                self.assertEqual(
                    {path.name: 1 for path in sources}, dispatches,
                )
                self.assertEqual(IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT,
                                 max(row['pending'] for row in observations))
                self.assertGreaterEqual(
                    max(row['oldest_pending_seconds'] for row in observations),
                    IMPORT_PAUSE_ENDURANCE_SOURCE_COUNT
                    * IMPORT_PAUSE_ENDURANCE_DAY_SECONDS,
                )
                final = JobStateStore(profile / 'upload_state.json').get_job(job.id)
                self.assertIsNotNone(final)
                assert final is not None
                self.assertEqual(
                    ['confirmed'] * len(sources),
                    [item.state for item in final.items],
                )
                self.assertEqual(
                    [1] * len(sources), [item.attempt_count for item in final.items],
                )
                self.assertEqual(final.bytes_total, final.bytes_sent)
                self.assertFalse(final.paused)
                final_journal = WatchQueueStore.read_journal(
                    profile / 'import-queues' / job.id / 'watch-drain.json',
                )
                self.assertEqual([], final_journal['pending'])
                self.assertEqual(
                    [str(path) for path in sources],
                    [entry['source']['path'] for entry in final_journal['items']],
                )
                for path in sources:
                    self.assertEqual(originals[path.name], path.read_bytes())

                artifact_root = os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
                if artifact_root:
                    artifact_dir = Path(artifact_root)
                    artifact_dir.mkdir(parents=True, exist_ok=True)
                    artifact = {
                        'scenario': 'manual-import-repeated-pause-resume',
                        'sessions': observations,
                        'virtual_days_advanced': total_sessions - 1,
                        'safe_inventory_failures': retry_only_sessions,
                        'initial_pause_publications_after_lost_confirmation': initial_pause_publications,
                        'dispatches_per_original': dispatches,
                        'pending_high_water': max(
                            row['pending'] for row in observations
                        ),
                        'maximum_dispatch_owners': maximum_dispatch_active,
                        'maximum_pipeline_owners': maximum_pipeline_active,
                        'maximum_admitted_worker_threads': maximum_pipeline_active,
                        'final_queue_pending': len(final_journal['pending']),
                    }
                    (artifact_dir / 'import-pause-endurance.json').write_text(
                        json.dumps(artifact, separators=(',', ':')),
                        encoding='utf-8',
                    )
            finally:
                self.assertEqual(0, pipeline_active)
