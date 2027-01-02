# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_gallery_read_linking.py
# Module Type: Regression Test
# Purpose: Verify gallery-read authorization and indexed thumbnail cache safety.
# Responsibilities:
#   - Preserve existing scope authority and offline credential indices.
#   - Reject malformed, unauthorized or mismatched gallery detail responses.
#   - Exercise persistent thumbnail accounting, receipts and concurrent writes.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise gallery-detail authorization without network or native APIs."""

import base64
import errno
import hashlib
import io
import json
import multiprocessing
import os
import queue
import sys
import tempfile
import time
import unittest
from pathlib import Path
from multiprocessing.synchronize import Barrier
from multiprocessing.queues import Queue as MultiprocessingQueue
from unittest.mock import patch

from uploader import linking as linking
from uploader.linking import transport as linking_transport
from uploader.linking import session_lifecycle as linking_session_lifecycle
from uploader import gallery_media_cache as media_cache
from uploader import offline_linking as offline
from uploader import state_store
from uploader.models import JsonValue


# Purpose: Bound temporary media accepted by each isolated cache regression.
# Type: int. Units: bytes. Scope: one synthetic photo-cache body.
# Consumers: ThumbnailCacheFixture._write_thumbnail and its test classes.
# Rationale: 1 MiB comfortably admits short synthetic bodies and cache headers.
TEST_CACHE_BODY_LIMIT_BYTES = 1024 * 1024

# Purpose: Verify indexed admission with a realistic small preload batch.
# Type: int. Units: entries. Scope: one cache-index operation-count fixture.
# Consumers: ThumbnailCacheFixture._run_indexed_batch_benchmark().
# Rationale: 265 media match the observed ordinary preload target under test.
TEST_CACHE_PRELOAD_WRITE_BATCH = 265

# Purpose: Compare first index discovery at small and multi-thousand pool sizes.
# Type: tuple[int, int]. Units: synthetic files. Scope: fixture-only pool sizes.
# Consumers: ThumbnailCacheSmallBenchmarkTests and
#     ThumbnailCacheLargeBenchmarkTests.
# Rationale: 100 and 3072 expose whether each write rescans pool growth.
TEST_CACHE_SEED_COUNTS = (100, 3072)

# Purpose: Bound independent processes contending for the shared cache lock.
# Type: int. Units: processes. Scope: one concurrent writer fixture.
# Consumers: ThumbnailCacheIndexTests.test_concurrent_writers_share_quota.
# Rationale: Three writers expose process locking without oversubscribing CI.
TEST_CACHE_CONCURRENT_WRITERS = 3

# Purpose: Bound successful unique writes for each concurrent writer.
# Type: int. Units: writes. Scope: one writer process.
# Consumers: ThumbnailCacheIndexTests.test_concurrent_writers_share_quota.
# Rationale: Four writes each exercise repeated lock and index publication.
TEST_CACHE_CONCURRENT_WRITES_PER_PROCESS = 4

# Purpose: Bound retries of an expected nonblocking cross-process lock collision.
# Type: int. Units: attempts. Scope: one concurrent cache write.
# Consumers: _thumbnail_cache_concurrent_writer.
# Rationale: 100 short retries allow ordinary scheduling without unbounded waits.
TEST_CACHE_LOCK_RETRY_ATTEMPTS = 100

# Purpose: Yield briefly after a nonblocking media-lock collision.
# Type: float. Units: seconds. Scope: one fixture writer retry interval.
# Consumers: _thumbnail_cache_concurrent_writer.
# Rationale: 20 ms avoids a busy loop while keeping the fixture bounded.
TEST_CACHE_LOCK_RETRY_INTERVAL_SECONDS = 0.02

# Purpose: Bound completion of independent cache writer processes.
# Type: float. Units: seconds. Scope: all children in one test.
# Consumers: ThumbnailCacheIndexTests.test_concurrent_writers_share_quota.
# Rationale: 30 seconds covers spawn and durable cache commits on loaded CI.
TEST_CACHE_CHILD_TIMEOUT_SECONDS = 30.0

# Purpose: Keep every concurrent thumbnail below the shared quota boundary.
# Type: int. Units: bytes. Scope: one synthetic writer media body.
# Consumers: concurrent writer and shared quota fixture.
# Rationale: 24 bytes makes exact header-inclusive capacity deterministic.
TEST_CACHE_CONCURRENT_BODY_BYTES = 24

# Purpose: Bound retained concurrency output to half of all submitted writes.
# Type: int. Units: entries. Scope: shared synthetic thumbnail index.
# Consumers: ThumbnailCacheIndexTests.test_concurrent_writers_share_quota.
# Rationale: Six slots force safe evictions while all 12 writes are admitted.
TEST_CACHE_CONCURRENT_QUOTA_ENTRIES = 6


# Purpose: Bound one child failure record and its parent readback.
# Type: int. Units: UTF-8 bytes. Scope: one isolated thumbnail fixture worker.
# Consumers: _thumbnail_cache_concurrent_writer and _concurrent_writers.
# Rationale: Two short failed-attempt snapshots fit without large queue messages.
TEST_CACHE_WRITER_EVIDENCE_BYTES = 16 * 1024


def _thumbnail_cache_concurrent_writer(
    root: str, writer_id: int, results: MultiprocessingQueue,
    shared_key: bool = False, ready: Barrier | None = None,
) -> None:
    """Write synthetic thumbnails from one independent cache process.

    Args:
        root (str): Shared temporary cache root path.
        writer_id (int): Positive process identity used only in synthetic keys.
        results (MultiprocessingQueue): Queue receiving writer and result facts.
        shared_key (bool): Publish all payloads to the same entry when selected.
        ready (Barrier | None): Optional rendezvous for the shared-entry test.

    Returns:
        None: Reports bounded write success or a fixed failure code.
    """
    completed = 0
    failure = ''
    started = time.monotonic_ns()
    phase_counts: dict[str, int] = {}
    last_failure: tuple[int, int, media_cache.CacheWriteDiagnostic] | None = None
    other_failure: tuple[int, int, media_cache.CacheWriteDiagnostic] | None = None
    writer_error: Exception | None = None
    committed_ns: list[int] = []
    try:
        cache = media_cache.GalleryMediaCache(
            Path(root), TEST_CACHE_BODY_LIMIT_BYTES, thumbnails=True,
        )
        if ready is not None:
            ready.wait(timeout=TEST_CACHE_CHILD_TIMEOUT_SECONDS)
        for offset in range(TEST_CACHE_CONCURRENT_WRITES_PER_PROCESS):
            image_id = 300_000 if shared_key else 300_000 + writer_id * 100 + offset
            body = f'{writer_id}:{offset}'.encode('ascii').ljust(
                TEST_CACHE_CONCURRENT_BODY_BYTES, b'x',
            )
            key = cache.key('https://cache.example/Galerie', 29, image_id, True)
            etag = '"' + hashlib.sha256(body).hexdigest() + '"'
            admitted = False
            # Every fixture input is valid and the shared quota is sufficient
            # for normal eviction, so only ordinary lock collisions are retried.
            for _attempt in range(TEST_CACHE_LOCK_RETRY_ATTEMPTS):
                diagnostic = media_cache.CacheWriteDiagnostic()
                if cache.write(key, body, 'image/jpeg', etag, diagnostic=diagnostic):
                    admitted = True
                    completed += 1
                    committed_ns.append(time.monotonic_ns())
                    break
                phase = diagnostic.phase
                phase_counts[phase] = phase_counts.get(phase, 0) + 1
                last_failure = offset, _attempt + 1, diagnostic
                if phase != 'cross_process_lock':
                    other_failure = last_failure
                time.sleep(TEST_CACHE_LOCK_RETRY_INTERVAL_SECONDS)
            if not admitted:
                failure = 'write_failed'
                break
    except Exception as error:
        failure = 'writer_error'
        writer_error = error
    finally:
        if failure:
            try:
                evidence: dict[str, JsonValue] = {}
                for label, recorded in (('last_attempt', last_failure), ('last_non_lock_failure', other_failure)):
                    if recorded is not None:
                        offset, attempt, diagnostic = recorded
                        evidence[label] = {'offset': offset, 'attempt': attempt, **diagnostic.report()}
                if writer_error is not None:
                    evidence['writer_exception'] = media_cache.CacheWriteDiagnostic.error(writer_error)
                state_store.atomic_write_json(
                    Path(root) / f'writer-{writer_id}-failure.json', evidence,
                    max_bytes=TEST_CACHE_WRITER_EVIDENCE_BYTES,
                )
            except Exception as evidence_error:
                phase_counts['diagnostic_write_failed_' + type(evidence_error).__name__] = 1
        results.put((writer_id, completed, failure, {
            'pid': os.getpid(), 'started_monotonic_ns': started,
            'finished_monotonic_ns': time.monotonic_ns(), 'committed_monotonic_ns': committed_ns,
            'refusals_by_phase': phase_counts,
        }))


def _token() -> str:
    """Construct one deterministic canonical fixture access token.

    Returns:
        str: Test bearer with a valid protocol prefix and 256-bit payload.
    """
    return linking.TOKEN_PREFIX + base64.urlsafe_b64encode(
        b'a' * linking.ATTEMPT_RANDOM_BYTES,
    ).rstrip(b'=').decode('ascii')


class GalleryReadLinkingTests(unittest.TestCase):
    """Check explicit gallery detail permissions and exact response shape."""

    def setUp(self) -> None:
        """Prepare one selected gallery and its non-secret detail response.

        Returns:
            None: Fixture issuer, target and response are ready.
        """
        self.issuer = 'https://gallery.example/Galerie'
        self.response = {'gallery': {
            'id': 42, 'title': 'Selected gallery', 'revision': '7',
            'visibility': 'private', 'access_mode': 'password',
            'access_listing': 'unlisted',
        }}

    def _session(self, scope: str) -> linking.LinkingSession:
        """Create a bounded local session for one exact scope fixture.

        Args:
            scope (str): Registered transient or offline scope bundle.

        Returns:
            linking.LinkingSession: Session closed automatically after the test.
        """
        session = linking.LinkingSession(self.issuer, _token(), time.monotonic() + 120, scope)
        self.addCleanup(session.close)
        return session

    def test_old_scopes_never_gain_gallery_detail(self) -> None:
        """Keep all six existing grants unchanged while adding read scopes.

        Returns:
            None: Old sessions reject detail before attempting any request.
        """
        for scope in (linking.IDENTITY_SCOPE, linking.GALLERIES_SCOPE,
                      linking.UPLOAD_SCOPE, linking.IDENTITY_OFFLINE_SCOPE,
                      linking.GALLERIES_OFFLINE_SCOPE, linking.UPLOAD_OFFLINE_SCOPE):
            with self.subTest(scope=scope):
                session = self._session(scope)
                self.assertFalse(session.can_read_gallery_detail())
                with patch.object(linking_session_lifecycle, '_request_json') as request:
                    with self.assertRaises(linking.LinkingError):
                        session.gallery_detail(42)
                    request.assert_not_called()

    def test_exact_read_scopes_request_selected_id(self) -> None:
        """Read only the named gallery and preserve exact optional upload scope.

        Returns:
            None: Four new bundles return the strict non-secret projection.
        """
        for scope in (linking.READ_SCOPE, linking.READ_UPLOAD_SCOPE,
                      linking.READ_OFFLINE_SCOPE, linking.READ_UPLOAD_OFFLINE_SCOPE):
            with self.subTest(scope=scope):
                session = self._session(scope)
                self.assertTrue(session.can_read_gallery_detail())
                self.assertTrue(session.can_list_galleries())
                self.assertEqual(scope in (linking.READ_UPLOAD_SCOPE,
                                           linking.READ_UPLOAD_OFFLINE_SCOPE),
                                 session.can_upload())
                with patch.object(linking_session_lifecycle, '_request_json', return_value=self.response) as send:
                    detail = session.gallery_detail(42)
                self.assertEqual(42, detail.gallery_id)
                self.assertEqual('7', detail.revision)
                self.assertEqual('password', detail.access_mode)
                self.assertEqual('app_linking_gallery_detail', send.call_args.args[1])
                self.assertEqual(42, send.call_args.kwargs['gallery_id'])
                self.assertNotIn('folder', repr(detail))

    def test_transport_keeps_detail_id_out_of_bearer_and_other_routes(self) -> None:
        """Pass only the selected positive ID to the fixed detail endpoint.

        Returns:
            None: No invalid ID or unrelated route reaches the HTTPS worker.
        """
        session = self._session(linking.READ_SCOPE)
        with patch.object(linking_transport, '_request_json_once', return_value=self.response) as send:
            detail = session.gallery_detail(42)
        self.assertEqual(42, detail.gallery_id)
        self.assertEqual('app_linking_gallery_detail', send.call_args.args[1])
        self.assertEqual(42, send.call_args.kwargs['gallery_id'])
        for invalid in (0, -1, True, linking.LINKING_GALLERY_ID_MAX + 1):
            with self.subTest(invalid=invalid):
                with patch.object(linking_transport, '_request_json_once') as send:
                    with self.assertRaises(linking.LinkingError):
                        session.gallery_detail(invalid)
                    send.assert_not_called()
        with patch.object(linking_transport, '_request_json_once') as send:
            with self.assertRaises(linking.LinkingError):
                linking_transport._request_json(
                    self.issuer, 'app_linking_identity', 'GET', None, _token(),
                    gallery_id=42,
                )
            send.assert_not_called()

    def test_malformed_or_extra_fields_are_refused(self) -> None:
        """Refuse mismatched IDs, bad revision and unexpected path fields.

        Returns:
            None: No malformed server response yields a detail object.
        """
        session = self._session(linking.READ_SCOPE)
        row = self.response['gallery']
        cases = (
            {'gallery': {**row, 'id': 43}},
            {'gallery': {**row, 'id': True}},
            {'gallery': {**row, 'revision': '00'}},
            {'gallery': {**row, 'revision': str(linking.LINKING_GALLERY_REVISION_MAX + 1)}},
            {'gallery': {**row, 'access_mode': 'inherited'}},
            {'gallery': {**row, 'folder_path': '/private/path'}},
            {'gallery': row, 'extra': True},
        )
        for response in cases:
            with self.subTest(response=response):
                with patch.object(linking_session_lifecycle, '_request_json', return_value=response):
                    with self.assertRaises(linking.LinkingError):
                        session.gallery_detail(42)

    def test_refresh_record_indices_are_append_only(self) -> None:
        """Keep the three existing serialized scope indices unchanged.

        Returns:
            None: Old payloads decode unchanged and new scopes append only.
        """
        self.assertEqual((linking.IDENTITY_OFFLINE_SCOPE, linking.GALLERIES_OFFLINE_SCOPE,
                          linking.UPLOAD_OFFLINE_SCOPE), offline._OFFLINE_SCOPES[:3])
        self.assertEqual((linking.READ_OFFLINE_SCOPE, linking.READ_UPLOAD_OFFLINE_SCOPE),
                         offline._OFFLINE_SCOPES[3:5])
        appended_scopes = (
            linking.CREATE_OFFLINE_SCOPE,
            linking.READ_CREATE_OFFLINE_SCOPE,
            linking.UPLOAD_CREATE_OFFLINE_SCOPE,
            linking.READ_UPLOAD_CREATE_OFFLINE_SCOPE,
            linking.VISIBILITY_OFFLINE_SCOPE,
            linking.UPLOAD_VISIBILITY_OFFLINE_SCOPE,
            linking.CREATE_VISIBILITY_OFFLINE_SCOPE,
            linking.UPLOAD_CREATE_VISIBILITY_OFFLINE_SCOPE,
        )
        self.assertEqual(
            appended_scopes,
            offline._OFFLINE_SCOPES[5:5 + len(appended_scopes)],
        )
        self.assertEqual(len(offline._OFFLINE_SCOPES), len(set(offline._OFFLINE_SCOPES)))


class ThumbnailCacheFixture(unittest.TestCase):
    """Share isolated cache builders and one-cohort benchmark setup only."""

    def _cache(self, root: Path) -> media_cache.GalleryMediaCache:
        """Create one isolated ordinary-thumbnail cache owner.

        Args:
            root (Path): Temporary cache root owned by the calling test.

        Returns:
            media_cache.GalleryMediaCache: Cache using the thumbnail child pool.
        """
        return media_cache.GalleryMediaCache(
            root, TEST_CACHE_BODY_LIMIT_BYTES, thumbnails=True,
        )

    def _write_thumbnail(
        self, cache: media_cache.GalleryMediaCache, image_id: int,
        body: bytes,
    ) -> tuple[str, bool, list[media_cache.PhotoCacheReceipt]]:
        """Write one valid synthetic thumbnail and capture its witness.

        Args:
            cache (media_cache.GalleryMediaCache): Isolated cache owner.
            image_id (int): Positive synthetic photo identity.
            body (bytes): Short media body used for this exact cache identity.

        Returns:
            tuple[str, bool, list[PhotoCacheReceipt]]: Key, confirmed write
                result and any cache-confirmed receipt.
        """
        key = cache.key('https://cache.example/Galerie', 9, image_id, True)
        etag = '"' + hashlib.sha256(body).hexdigest() + '"'
        receipts: list[media_cache.PhotoCacheReceipt] = []
        stored = cache.write(
            key, body, 'image/jpeg', etag, now=1_800_000_000,
            receipts=receipts,
        )
        return key, stored, receipts

    def _run_indexed_batch_benchmark(
        self, seed_count: int, measurement_filename: str,
    ) -> None:
        """Compare indexed and redundant legacy writes for one seed cohort.

        Args:
            seed_count (int): Exact synthetic preexisting file count for this
                independent cohort.
            measurement_filename (str): Cohort-specific JSON artifact basename.
        Returns:
            None: One cohort retains its full seed, indexed and legacy batches,
                accounting assertions, cleanup and independent measurement row.
        """
        benchmark: list[dict[str, int | float]] = []
        for seed_count in (seed_count,):
            with self.subTest(seed_count=seed_count):
                phase_started = time.monotonic()
                print(f'CACHE_PHASE seed={seed_count} phase=seed_copy start',
                      file=sys.stderr, flush=True)
                with tempfile.TemporaryDirectory() as temporary:
                    root = Path(temporary) / 'cache'
                    cache = self._cache(root)
                    seed_key, stored, _receipts = self._write_thumbnail(
                        cache, 1, b'seed thumbnail',
                    )
                    self.assertTrue(stored)
                    seed_path = cache._pool_entry_path(seed_key, True)
                    seed_bytes = seed_path.read_bytes()
                    cursor = 1
                    created = 0
                    while created < seed_count:
                        name = f'{cursor:064x}.bin'
                        cursor += 1
                        if name == seed_path.name:
                            continue
                        (root / 'thumbnails' / name).write_bytes(seed_bytes)
                        created += 1
                    print(f'CACHE_PHASE seed={seed_count} phase=seed_copy '
                          f'end elapsed={time.monotonic() - phase_started:.3f}s',
                          file=sys.stderr, flush=True)
                    phase_started = time.monotonic()
                    print(f'CACHE_PHASE seed={seed_count} phase=recovery start',
                          file=sys.stderr, flush=True)
                    recovered = cache.thumbnail_storage_snapshot()
                    self.assertTrue(recovered[3], recovered[4])
                    self.assertEqual(seed_count + 1, recovered[0])
                    print(f'CACHE_PHASE seed={seed_count} phase=recovery '
                          f'end elapsed={time.monotonic() - phase_started:.3f}s',
                          file=sys.stderr, flush=True)
                    before = cache.operation_counts()
                    new_observations = {'path_lstat': 0, 'os_fstat': 0}
                    # Cache safety checks use lstat directly. Path.stat does
                    # not observe those no-follow calls on current pathlib.
                    path_class = type(root)
                    original_path_lstat = path_class.lstat
                    original_fstat = os.fstat

                    def observe_path_lstat(
                        path: Path,
                    ) -> os.stat_result:
                        """Count actual no-follow path metadata in this phase.

                        Args:
                            path (Path): Path whose metadata is being observed.

                        Returns:
                            os.stat_result: Original filesystem metadata result.
                        """
                        new_observations['path_lstat'] += 1
                        return original_path_lstat(path)

                    def observe_fstat(descriptor: int) -> os.stat_result:
                        """Count real descriptor metadata calls in this phase.

                        Args:
                            descriptor (int): Open filesystem descriptor.

                        Returns:
                            os.stat_result: Original descriptor metadata result.
                        """
                        new_observations['os_fstat'] += 1
                        return original_fstat(descriptor)

                    started = time.perf_counter()
                    print(f'CACHE_PHASE seed={seed_count} phase=indexed_write start',
                          file=sys.stderr, flush=True)
                    with patch.object(path_class, 'lstat', new=observe_path_lstat), \
                            patch.object(os, 'fstat', new=observe_fstat):
                        for offset in range(TEST_CACHE_PRELOAD_WRITE_BATCH):
                            key, wrote, _receipts = self._write_thumbnail(
                                cache, 10_000 + offset, b'batch thumbnail',
                            )
                            self.assertTrue(wrote, key)
                    elapsed_ms = (time.perf_counter() - started) * 1000.0
                    print(f'CACHE_PHASE seed={seed_count} phase=indexed_write '
                          f'end elapsed={elapsed_ms / 1000.0:.3f}s',
                          file=sys.stderr, flush=True)
                    after = cache.operation_counts()
                    delta = {
                        name: after[name] - before[name]
                        for name in before
                    }
                    self.assertEqual(0, delta['inventory_scans'])
                    self.assertEqual(0, delta['sorts'])
                    self.assertEqual(TEST_CACHE_PRELOAD_WRITE_BATCH,
                                     delta['writes'])
                    self.assertEqual(0, delta['evictions'])
                    self.assertEqual(TEST_CACHE_PRELOAD_WRITE_BATCH,
                                     delta['hashes'])
                    self.assertEqual(
                        len(b'batch thumbnail')
                        * TEST_CACHE_PRELOAD_WRITE_BATCH,
                        delta['hash_bytes'],
                    )
                    self.assertEqual(0, delta['reads'])
                    self.assertGreater(new_observations['path_lstat'], 0)
                    self.assertLessEqual(
                        delta['stat_calls'], 5 * TEST_CACHE_PRELOAD_WRITE_BATCH,
                    )

                    legacy_observations = {'path_lstat': 0, 'os_fstat': 0}
                    legacy_path_lstat = path_class.lstat
                    legacy_fstat = os.fstat

                    def observe_legacy_path_lstat(
                        path: Path,
                    ) -> os.stat_result:
                        """Count no-follow paths for legacy scan comparison.

                        Args:
                            path (Path): Path whose metadata is being observed.

                        Returns:
                            os.stat_result: Original filesystem metadata result.
                        """
                        legacy_observations['path_lstat'] += 1
                        return legacy_path_lstat(path)

                    def observe_legacy_fstat(descriptor: int) -> os.stat_result:
                        """Count descriptor metadata calls in the legacy phase.

                        Args:
                            descriptor (int): Open filesystem descriptor.

                        Returns:
                            os.stat_result: Original descriptor metadata result.
                        """
                        legacy_observations['os_fstat'] += 1
                        return legacy_fstat(descriptor)

                    legacy_before = cache.operation_counts()
                    legacy_started = time.perf_counter()
                    print(f'CACHE_PHASE seed={seed_count} phase=legacy_scan_write start',
                          file=sys.stderr, flush=True)
                    legacy_candidate_stats = 0
                    with patch.object(
                        path_class, 'lstat', new=observe_legacy_path_lstat,
                    ), patch.object(os, 'fstat', new=observe_legacy_fstat):
                        for offset in range(TEST_CACHE_PRELOAD_WRITE_BATCH):
                            candidates = cache._inventory(True)
                            legacy_candidate_stats += len(candidates)
                            candidates.sort(key=lambda entry: entry[2])
                            key, wrote, _receipts = self._write_thumbnail(
                                cache, 10_000 + offset, b'batch thumbnail',
                            )
                            self.assertTrue(wrote, key)
                    legacy_elapsed_ms = (
                        time.perf_counter() - legacy_started
                    ) * 1000.0
                    print(f'CACHE_PHASE seed={seed_count} phase=legacy_scan_write '
                          f'end elapsed={legacy_elapsed_ms / 1000.0:.3f}s',
                          file=sys.stderr, flush=True)
                    legacy_after = cache.operation_counts()
                    legacy_delta = {
                        name: legacy_after[name] - legacy_before[name]
                        for name in legacy_before
                    }
                    self.assertEqual(
                        TEST_CACHE_PRELOAD_WRITE_BATCH,
                        legacy_delta['writes'],
                    )
                    benchmark.append({
                        'seed_entries': seed_count,
                        'writes': TEST_CACHE_PRELOAD_WRITE_BATCH,
                        'elapsed_ms': elapsed_ms,
                        'legacy_scan_and_write_ms': legacy_elapsed_ms,
                        'path_lstat_calls': new_observations['path_lstat'],
                        'os_fstat_calls': new_observations['os_fstat'],
                        'legacy_path_lstat_calls': legacy_observations['path_lstat'],
                        'legacy_os_fstat_calls': legacy_observations['os_fstat'],
                        'legacy_inventory_scans': TEST_CACHE_PRELOAD_WRITE_BATCH,
                        'legacy_sort_calls': TEST_CACHE_PRELOAD_WRITE_BATCH,
                        'legacy_candidate_metadata_stats': legacy_candidate_stats,
                        **delta,
                    })
                    phase_started = time.monotonic()
                    print(f'CACHE_PHASE seed={seed_count} phase=cleanup start',
                          file=sys.stderr, flush=True)
                print(f'CACHE_PHASE seed={seed_count} phase=cleanup '
                      f'end elapsed={time.monotonic() - phase_started:.3f}s',
                      file=sys.stderr, flush=True)
        evidence = Path(__file__).resolve().parents[2] / 'cache' / 'test-audit'
        evidence.mkdir(parents=True, exist_ok=True)
        (evidence / measurement_filename).write_text(
            json.dumps({
                'data_source': 'isolated synthetic files on runner disk',
                'comparison': 'same writes plus redundant legacy inventory/sort',
                'measurements': benchmark,
            }, indent=2) + '\n', encoding='utf-8',
        )
        print(
            f'CACHE_BENCHMARK file={measurement_filename} '
            + json.dumps(benchmark, sort_keys=True),
            flush=True,
        )


class ThumbnailCacheSmallBenchmarkTests(ThumbnailCacheFixture):
    """Measure the original 100-entry thumbnail pool cohort independently."""

    def test_indexed_batch_has_constant_directory_work(self) -> None:
        """Run the complete indexed-versus-legacy small-pool comparison.

        Returns:
            None: The 265 indexed and 265 legacy writes retain all operation
                accounting checks and the small-cohort measurement artifact.
        """
        self._run_indexed_batch_benchmark(
            TEST_CACHE_SEED_COUNTS[0],
            'thumbnail-cache-measurement-small.json',
        )


class ThumbnailCacheLargeBenchmarkTests(ThumbnailCacheFixture):
    """Measure the original 3,072-entry thumbnail pool cohort independently."""

    def test_indexed_batch_has_constant_directory_work(self) -> None:
        """Run the complete indexed-versus-legacy large-pool comparison.

        Returns:
            None: The 265 indexed and 265 legacy writes retain all operation
                accounting checks and the large-cohort measurement artifact.
        """
        self._run_indexed_batch_benchmark(
            TEST_CACHE_SEED_COUNTS[1],
            'thumbnail-cache-measurement-large.json',
        )


class ThumbnailCacheIndexTests(ThumbnailCacheFixture):
    """Verify shared indexed accounting without weakening media integrity."""

    def test_thumbnail_limit_is_shared_and_rejects_invalid_values(self) -> None:
        """Persist one quota across cache instances and reject unsafe inputs.

        Returns:
            None: New cache owners observe the same setting; bool and values
                above the documented integer range leave it unchanged.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            first = self._cache(root)
            second = self._cache(root)
            requested = 8 * 1024 * 1024
            self.assertTrue(first.set_thumbnail_limit_bytes(requested))
            self.assertEqual(requested, second.thumbnail_storage_snapshot()[2])
            self.assertFalse(first.set_thumbnail_limit_bytes(True))
            self.assertFalse(first.set_thumbnail_limit_bytes(
                media_cache.MEDIA_THUMBNAIL_CACHE_LIMIT_MAX_BYTES + 1,
            ))
            self.assertEqual(requested, second.thumbnail_storage_snapshot()[2])

    def test_replacement_and_external_removal_reconcile_exact_totals(self) -> None:
        """Update physical byte totals for replacement and outside deletion.

        Returns:
            None: Replacing one key changes only its byte delta, while an
                external removal is discovered before the next ready snapshot.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            cache = self._cache(root)
            key, stored, _receipts = self._write_thumbnail(cache, 5, b'old')
            self.assertTrue(stored)
            initial = cache.thumbnail_storage_snapshot()
            self.assertEqual((1, len(b'old') + media_cache._CACHE_HEADER.size),
                             initial[:2])
            replacement_key = cache.key(
                'https://cache.example/Galerie', 9, 5, True,
            )
            body = b'new replacement bytes'
            self.assertTrue(cache.write(
                replacement_key, body, 'image/jpeg',
                '"' + hashlib.sha256(body).hexdigest() + '"', now=1_800_000_001,
            ))
            replaced = cache.thumbnail_storage_snapshot()
            self.assertEqual(1, replaced[0])
            self.assertEqual(
                len(body) + media_cache._CACHE_HEADER.size, replaced[1],
            )
            cache._pool_entry_path(key, True).unlink()
            removed = cache.thumbnail_storage_snapshot()
            self.assertEqual((0, 0), removed[:2])

    def test_byte_and_entry_limits_evict_only_over_the_exact_boundary(self) -> None:
        """Enforce physical byte and entry ceilings at their exact limits.

        Returns:
            None: Exact capacity admits the boundary item and one additional
                entry evicts an ordinary LRU victim while preserving the limit.
        """
        body = b'1234567890'
        entry_bytes = len(body) + media_cache._CACHE_HEADER.size
        with tempfile.TemporaryDirectory() as temporary:
            cache = self._cache(Path(temporary) / 'cache')
            self.assertTrue(cache.set_thumbnail_limit_bytes(2 * entry_bytes))
            first = self._write_thumbnail(cache, 1, body)
            second = self._write_thumbnail(cache, 2, body)
            self.assertTrue(first[1])
            self.assertTrue(second[1])
            self.assertEqual((2, 2 * entry_bytes),
                             cache.thumbnail_storage_snapshot()[:2])
            third = self._write_thumbnail(cache, 3, body)
            self.assertTrue(third[1])
            snapshot = cache.thumbnail_storage_snapshot()
            self.assertEqual((2, 2 * entry_bytes), snapshot[:2])

        with tempfile.TemporaryDirectory() as temporary:
            cache = self._cache(Path(temporary) / 'cache')
            self.assertTrue(cache.set_thumbnail_limit_bytes(100_000))
            with patch.object(
                media_cache, 'MEDIA_THUMBNAIL_CACHE_MAX_ENTRIES', 2,
            ):
                for image_id in (1, 2, 3):
                    self.assertTrue(self._write_thumbnail(
                        cache, image_id, body,
                    )[1])
                self.assertEqual(2, cache.thumbnail_storage_snapshot()[0])

    def test_failed_replace_recovers_dirty_index_without_false_entry(self) -> None:
        """Reconcile an interrupted atomic replace before reporting ready state.

        Returns:
            None: A failed target does not appear in totals after a new owner
                recovers the durable dirty marker.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            cache = self._cache(root)
            _key, stored, _receipts = self._write_thumbnail(
                cache, 1, b'existing',
            )
            self.assertTrue(stored)
            failed_key = cache.key(
                'https://cache.example/Galerie', 9, 2, True,
            )
            failed_body = b'not published'
            with patch.object(media_cache.os, 'replace', side_effect=OSError):
                self.assertFalse(cache.write(
                    failed_key, failed_body, 'image/jpeg',
                    '"' + hashlib.sha256(failed_body).hexdigest() + '"',
                    now=1_800_000_002,
                ))
            recovered = self._cache(root).thumbnail_storage_snapshot()
            self.assertTrue(recovered[3], recovered[4])
            self.assertEqual(1, recovered[0])
            self.assertEqual(
                len(b'existing') + media_cache._CACHE_HEADER.size,
                recovered[1],
            )

    def test_replace_before_index_publication_recovers_physical_entry(self) -> None:
        """Reconcile an atomic file that survived an index publication failure.

        Returns:
            None: An uncertain write returns false without a receipt, then the
                next owner discovers the real complete file through recovery.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            cache = self._cache(root)
            key = cache.key('https://cache.example/Galerie', 9, 22, True)
            body = b'published before index failure'
            receipts: list[media_cache.PhotoCacheReceipt] = []
            with patch.object(
                media_cache.ThumbnailCacheIndex, 'publish',
                side_effect=OSError('fixture index publication failure'),
            ):
                stored = cache.write(
                    key, body, 'image/jpeg',
                    '"' + hashlib.sha256(body).hexdigest() + '"',
                    now=1_800_000_022, receipts=receipts,
                )
            self.assertFalse(stored)
            self.assertEqual([], receipts)
            entry_path = cache._pool_entry_path(key, True)
            self.assertTrue(entry_path.is_file())
            recovered = self._cache(root).thumbnail_storage_snapshot()
            self.assertTrue(recovered[3], recovered[4])
            self.assertEqual(1, recovered[0])
            self.assertEqual(entry_path.stat().st_size, recovered[1])

    def test_writer_failure_reports_exact_phase_and_cache_state(self) -> None:
        """Distinguish failures before replacement from a failed index publication.

        Returns:
            None: Safe production records match actual file and receipt outcomes.
        """
        secret = 'fixture-private-media-value'
        phases = (
            ('index_open', media_cache.GalleryMediaCache, '_open_thumbnail_index'),
            ('temporary_create', media_cache.tempfile, 'mkstemp'),
            ('temporary_sync', media_cache.os, 'fsync'),
            ('atomic_replace', media_cache.os, 'replace'),
            ('index_publish', media_cache.ThumbnailCacheIndex, 'publish'),
        )
        for expected, owner, member in phases:
            with self.subTest(phase=expected), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary) / secret
                cache = self._cache(root)
                key = cache.key('https://cache.example/Galerie', 29, 1, True)
                body = secret.encode('utf-8')
                etag = '"' + hashlib.sha256(body).hexdigest() + '"'
                receipts: list[media_cache.PhotoCacheReceipt] = []
                diagnostic = media_cache.CacheWriteDiagnostic()
                error = PermissionError(errno.EACCES, secret, str(root))
                error.winerror = 32
                with patch.object(owner, member, side_effect=error):
                    self.assertFalse(cache.write(
                        key, body, 'image/jpeg', etag, receipts=receipts, diagnostic=diagnostic,
                    ), f'{expected} must not produce a verified receipt.')
                encoded = json.dumps(diagnostic.report())
                self.assertNotIn(secret, encoded, 'The report must not expose paths or error text.')
                self.assertNotIn(key, encoded, 'The report must not expose the cache identity.')
                report = json.loads(encoded)
                self.assertEqual(expected, report['phase'])
                self.assertLessEqual(report['process_lock_monotonic_ns'], report['file_lock_monotonic_ns'])
                self.assertEqual(errno.EACCES, report['exception'][0]['errno'])
                self.assertEqual(32, report['exception'][0]['winerror'])
                self.assertTrue(report['exception'][0]['frames'])
                self.assertEqual([], receipts)
                physical = expected == 'index_publish'
                self.assertEqual('present' if physical else 'absent',
                                 report['files']['destination']['state'])
                if physical:
                    self.assertEqual(report['expected_bytes'], report['files']['destination']['size_bytes'])
                self.assertEqual(physical, cache._pool_entry_path(key, True).is_file())
                recovered = self._cache(root).thumbnail_storage_snapshot()
                self.assertTrue(recovered[3], recovered[4])
                self.assertEqual(int(physical), recovered[0])

    def test_writer_diagnostic_distinguishes_stream_operations(self) -> None:
        """Inject each stream fault at the real descriptor and Python file boundary.

        Returns:
            None: Open, write, flush and close failures never publish a partial entry.
        """
        open_stream = os.fdopen
        for operation, phase in (
            ('open', 'temporary_stream_open'), ('write', 'temporary_write'),
            ('flush', 'temporary_flush'), ('close', 'temporary_stream_close'),
            ('write_and_close', 'temporary_write'),
        ):
            with self.subTest(operation=operation), tempfile.TemporaryDirectory() as temporary:
                cache = self._cache(Path(temporary) / 'cache')
                diagnostic = media_cache.CacheWriteDiagnostic()
                error = OSError(errno.EIO, 'private-stream-error')
                close_error = OSError(errno.EBADF, 'private-stream-close-error')
                key = cache.key('https://cache.example/Galerie', 29, 1, True)
                body = b'stream-failure-media'
                etag = '"' + hashlib.sha256(body).hexdigest() + '"'

                def open_with_fault(descriptor: int, mode: str) -> io.BufferedWriter:
                    """Wrap the real temporary stream only for this owned fault.

                    Args:
                        descriptor (int): Newly opened temporary cache descriptor.
                        mode (str): Binary output mode selected by the writer.
                    Returns:
                        io.BufferedWriter: Real stream with one controlled failure.
                    """
                    if operation == 'open':
                        os.close(descriptor)
                        raise error
                    stream = open_stream(descriptor, mode)
                    original_close = stream.close

                    def close_with_fault() -> None:
                        """Close the real descriptor before surfacing a close failure.

                        Returns:
                            None: Raises the injected error after closing the fixture.
                        """
                        original_close()
                        raise close_error if operation == 'write_and_close' else error

                    def fail_operation(chunk: bytes | None = None) -> None:
                        """Raise the injected failure before the temporary stream changes.

                        Args:
                            chunk (bytes | None): Unwritten synthetic bytes, or None for flush.
                        Returns:
                            None: Raises before completing the operation.
                        """
                        del chunk
                        raise error

                    if operation == 'write_and_close':
                        stream.write = fail_operation
                        stream.close = close_with_fault
                    else:
                        action = close_with_fault if operation == 'close' else fail_operation
                        setattr(stream, operation, action)
                    return stream

                with patch.object(media_cache.os, 'fdopen', side_effect=open_with_fault):
                    self.assertFalse(cache.write(
                        key, body, 'image/jpeg', etag, diagnostic=diagnostic,
                    ), f'Failed {operation} must not publish the temporary stream.')
                report = json.loads(json.dumps(diagnostic.report()))
                self.assertEqual(phase, report['phase'])
                self.assertEqual(errno.EIO, report['exception'][0]['errno'])
                if operation == 'write_and_close':
                    self.assertEqual(errno.EBADF, report['cleanup']['temporary_stream_close'][0]['errno'])
                self.assertEqual('absent', report['files']['destination']['state'])
                self.assertFalse(cache._pool_entry_path(key, True).exists())

    def test_writer_failure_separates_cleanup_from_primary_error(self) -> None:
        """Retain the original atomic replacement failure when unlink also fails.

        Returns:
            None: The canonical writer report keeps both safe errors and the old media.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'private-cache-path'
            cache = self._cache(root)
            prior = b'previous verified media'
            key, stored, _receipts = self._write_thumbnail(cache, 1, prior)
            self.assertTrue(stored)
            body = b'private-cache-media'
            etag = '"' + hashlib.sha256(body).hexdigest() + '"'
            diagnostic = media_cache.CacheWriteDiagnostic()
            primary = PermissionError(errno.EACCES, 'private-primary-message', str(root))
            primary.__cause__ = OSError(errno.EBUSY, 'private-cause-message')
            cleanup = PermissionError(errno.EPERM, 'private-cleanup-message', str(root))
            with (
                patch.object(media_cache.os, 'replace', side_effect=primary),
                patch.object(Path, 'unlink', side_effect=cleanup),
            ):
                self.assertFalse(cache.write(key, body, 'image/jpeg', etag, diagnostic=diagnostic))
            encoded = json.dumps(diagnostic.report())
            self.assertNotIn('private-', encoded)
            self.assertNotIn(etag, encoded)
            report = json.loads(encoded)
            self.assertEqual('atomic_replace', report['phase'])
            self.assertEqual([errno.EACCES, errno.EBUSY],
                             [error['errno'] for error in report['exception']])
            self.assertEqual('cause', report['exception'][1]['relation'])
            self.assertEqual(errno.EPERM, report['cleanup']['temporary_unlink'][0]['errno'])
            self.assertEqual('present', report['files']['temporary']['state'])
            self.assertEqual(len(prior) + media_cache._CACHE_HEADER.size,
                             report['files']['destination']['size_bytes'])
            self.assertEqual(prior, cache.read(key).body)

    def test_writer_diagnostic_distinguishes_cross_process_lock_refusal(self) -> None:
        """Produce a real overlapping OS lock refusal using separate file handles.

        Returns:
            None: Native lock evidence identifies a pre-publication refusal.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            cache = self._cache(root)
            self.assertTrue(cache.set_thumbnail_limit_bytes(TEST_CACHE_BODY_LIMIT_BYTES))
            key = cache.key('https://cache.example/Galerie', 29, 1, True)
            body = b'lock-probe'
            etag = '"' + hashlib.sha256(body).hexdigest() + '"'
            diagnostic = media_cache.CacheWriteDiagnostic()
            with (root / '.media-lock').open('a+b') as handle:
                if os.name == 'nt':
                    handle.seek(0)
                    media_cache.msvcrt.locking(
                        handle.fileno(), media_cache.msvcrt.LK_NBLCK, media_cache._CACHE_LOCK_SPAN,
                    )
                else:
                    media_cache.fcntl.flock(
                        handle.fileno(), media_cache.fcntl.LOCK_EX | media_cache.fcntl.LOCK_NB,
                    )
                self.assertFalse(cache.write(
                    key, body, 'image/jpeg', etag, diagnostic=diagnostic,
                ), 'An overlapping media lock must refuse before file publication.')
            report = json.loads(json.dumps(diagnostic.report()))
            self.assertEqual('cross_process_lock', report['phase'])
            self.assertIsNotNone(report['process_lock_monotonic_ns'])
            self.assertIsNone(report['file_lock_monotonic_ns'])
            self.assertIn('errno', report['exception'][0])
            self.assertEqual({}, report['files'])
            self.assertTrue(cache.write(key, body, 'image/jpeg', etag))

    def test_failed_worker_publishes_bounded_redacted_attempt(self) -> None:
        """Read the real worker's failure record and verify its queue outcome.

        Returns:
            None: One injected index error survives the worker reporting boundary.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'private-worker-root'
            results = multiprocessing.get_context('spawn').Queue()
            error = OSError(errno.ENOSPC, 'private-worker-message', str(root))
            try:
                with (
                    patch.object(media_cache.ThumbnailCacheIndex, 'publish', side_effect=error),
                    patch(__name__ + '.TEST_CACHE_LOCK_RETRY_ATTEMPTS', 1),
                ):
                    _thumbnail_cache_concurrent_writer(str(root), 1, results)
                writer, completed, failure, summary = results.get(timeout=TEST_CACHE_CHILD_TIMEOUT_SECONDS)
            finally:
                results.close()
                results.join_thread()
            self.assertEqual((1, 0, 'write_failed'), (writer, completed, failure))
            self.assertEqual({'index_publish': 1}, summary['refusals_by_phase'])
            body = (root / 'writer-1-failure.json').read_bytes()
            self.assertLessEqual(len(body), TEST_CACHE_WRITER_EVIDENCE_BYTES)
            self.assertNotIn(b'private-worker-', body)
            record = json.loads(body)
            attempt = record['last_non_lock_failure']
            self.assertEqual(attempt, record['last_attempt'])
            self.assertEqual((0, 1), (attempt['offset'], attempt['attempt']))
            self.assertEqual('index_publish', attempt['phase'])
            self.assertEqual('absent', attempt['files']['temporary']['state'])
            self.assertEqual('present', attempt['files']['destination']['state'])
            self.assertEqual(errno.ENOSPC, attempt['exception'][0]['errno'])

    def test_concurrent_writers_share_quota_across_processes(self) -> None:
        """Serialize independent cache writers under one durable shared quota.

        Returns:
            None: Every bounded child write succeeds despite lock collisions;
                recovered accounting exactly matches surviving physical files.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            cache = self._cache(root)
            physical_entry_bytes = (
                TEST_CACHE_CONCURRENT_BODY_BYTES + media_cache._CACHE_HEADER.size
            )
            quota = physical_entry_bytes * TEST_CACHE_CONCURRENT_QUOTA_ENTRIES
            self.assertTrue(cache.set_thumbnail_limit_bytes(quota))
            self._concurrent_writers(root)
            snapshot = self._cache(root).thumbnail_storage_snapshot()
            self.assertTrue(snapshot[3], snapshot[4])
            files = tuple((root / 'thumbnails').glob('*.bin'))
            physical_bytes = sum(path.stat().st_size for path in files)
            self.assertEqual(len(files), snapshot[0])
            self.assertEqual(physical_bytes, snapshot[1])
            self.assertEqual(TEST_CACHE_CONCURRENT_QUOTA_ENTRIES, snapshot[0])
            self.assertLessEqual(snapshot[1], quota)

    def test_concurrent_writers_publish_one_complete_shared_entry(self) -> None:
        """Serialize simultaneous replacements of the same thumbnail entry.

        Returns:
            None: One complete submitted body survives and agrees with the index.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            self._concurrent_writers(root, shared_key=True)
            cache = self._cache(root)
            key = cache.key('https://cache.example/Galerie', 29, 300_000, True)
            entry = cache.read(key)
            self.assertIsNotNone(entry, 'A complete same-key winner must remain readable.')
            bodies = {
                f'{writer_id}:{offset}'.encode('ascii').ljust(
                    TEST_CACHE_CONCURRENT_BODY_BYTES, b'x',
                )
                for writer_id in range(1, TEST_CACHE_CONCURRENT_WRITERS + 1)
                for offset in range(TEST_CACHE_CONCURRENT_WRITES_PER_PROCESS)
            }
            self.assertIn(entry.body, bodies, 'The same-key winner must contain one complete body.')
            snapshot = cache.thumbnail_storage_snapshot()
            self.assertTrue(snapshot[3], snapshot[4])
            self.assertEqual((1, len(entry.body) + media_cache._CACHE_HEADER.size), snapshot[:2])
            self.assertEqual([cache._pool_entry_path(key, True)], list((root / 'thumbnails').iterdir()))

    def _concurrent_writers(self, root: Path, *, shared_key: bool = False) -> None:
        """Run the bounded process owner and surface safe diagnostics on failure.

        Args:
            root (Path): Owned cache shared by the child writers.
            shared_key (bool): Rendezvous before concurrent same-entry replacements.
        Returns:
            None: Every child exits and completes the original required write count.
        """
        context = multiprocessing.get_context('spawn')
        result_queue = context.Queue()
        ready = context.Barrier(TEST_CACHE_CONCURRENT_WRITERS) if shared_key else None
        processes = [
            context.Process(
                target=_thumbnail_cache_concurrent_writer,
                args=(str(root), writer_id, result_queue, shared_key, ready),
            )
            for writer_id in range(1, TEST_CACHE_CONCURRENT_WRITERS + 1)
        ]
        try:
            for process in processes:
                process.start()
            deadline = time.monotonic() + TEST_CACHE_CHILD_TIMEOUT_SECONDS
            for process in processes:
                process.join(max(0.0, deadline - time.monotonic()))
            process_states = [(process.pid, process.exitcode) for process in processes]
            self.assertTrue(all(not process.is_alive() for process in processes),
                            f'Concurrent writers exceeded the shared deadline: {process_states}')
            self.assertTrue(all(process.exitcode == 0 for process in processes),
                            f'Concurrent child exits: {process_states}')
            results: list[tuple[int, int, str, dict[str, JsonValue]]] = []
            for _process in processes:
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    break
                try:
                    results.append(result_queue.get(timeout=remaining))
                except queue.Empty:
                    break
            self.assertEqual(len(processes), len(results))
            self.assertEqual(
                list(range(1, TEST_CACHE_CONCURRENT_WRITERS + 1)),
                sorted(writer for writer, _completed, _failure, _summary in results),
            )
            evidence = {}
            for writer, _completed, failure, _summary in results:
                if failure:
                    try:
                        with (root / f'writer-{writer}-failure.json').open('rb') as stream:
                            encoded = stream.read(TEST_CACHE_WRITER_EVIDENCE_BYTES + 1)
                        if len(encoded) > TEST_CACHE_WRITER_EVIDENCE_BYTES:
                            raise ValueError('Writer evidence exceeds its bound.')
                        evidence[writer] = json.loads(encoded)
                    except (OSError, ValueError) as error:
                        evidence[writer] = {'unavailable': type(error).__name__}
            message = f'Expected complete cache publications. Writers: {results}; failures: {evidence}'
            self.assertEqual(
                TEST_CACHE_CONCURRENT_WRITERS
                * TEST_CACHE_CONCURRENT_WRITES_PER_PROCESS,
                sum(completed for _writer, completed, _failure, _summary in results),
                message,
            )
            self.assertTrue(all(not failure for _writer, _completed, failure, _summary in results),
                            message)
        finally:
            for process in processes:
                if process.pid is not None:
                    if process.is_alive():
                        process.terminate()
                    process.join()
            result_queue.close()
            result_queue.join_thread()

    def test_pin_unpin_updates_ordinary_thumbnail_accounting(self) -> None:
        """Exclude retained entries from ordinary thumbnail accounting.

        Returns:
            None: Pinning stays outside ordinary totals and unpin conversion
                places the retained thumbnail back in the ordinary index.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            cache = self._cache(root)
            issuer = 'https://cache.example/Galerie'
            gallery_key = cache.gallery_key(issuer, 9)
            key = cache.key(issuer, 9, 7, True)
            body = b'pinned thumbnail'
            self.assertTrue(cache.set_gallery_pinned(issuer, 9, True))
            self.assertTrue(cache.write(
                key, body, 'image/jpeg',
                '"' + hashlib.sha256(body).hexdigest() + '"',
                now=1_800_000_000, gallery_key=gallery_key,
            ))
            self.assertEqual(0, cache.thumbnail_storage_snapshot()[0])
            self.assertTrue(cache.set_gallery_pinned(issuer, 9, False))
            self.assertEqual(1, cache.thumbnail_storage_snapshot()[0])


    def test_symlink_index_path_is_rejected(self) -> None:
        """Refuse a reparse-backed SQLite index before opening it.

        Returns:
            None: An index symlink yields unavailable accounting rather than
                following a path outside the canonical cache root.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            target = Path(temporary) / 'outside'
            root.mkdir()
            (root / 'thumbnails').mkdir()
            target.mkdir()
            try:
                (root / '.thumbnail-index.sqlite3').symlink_to(
                    target / 'index.sqlite3',
                )
            except (OSError, NotImplementedError):
                self.skipTest('This runner does not permit symbolic links.')
            unsafe = self._cache(root).thumbnail_storage_snapshot()
            self.assertFalse(unsafe[3])
            self.assertIsNone(unsafe[0])

    def test_symlink_thumbnail_directory_is_rejected(self) -> None:
        """Refuse a thumbnail child directory that redirects elsewhere.

        Returns:
            None: The unsafe pool remains unavailable and is never traversed.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'cache'
            target = Path(temporary) / 'outside'
            root.mkdir()
            target.mkdir()
            try:
                (root / 'thumbnails').symlink_to(
                    target, target_is_directory=True,
                )
            except (OSError, NotImplementedError):
                self.skipTest('This runner does not permit symbolic links.')
            unsafe_pool = self._cache(root).thumbnail_storage_snapshot()
            self.assertFalse(unsafe_pool[3])
            self.assertIsNone(unsafe_pool[0])

    def test_write_receipt_is_bound_to_key_and_stable_file_identity(self) -> None:
        """Accept only the exact unchanged thumbnail publication witness.

        Returns:
            None: The actual target receipt is current for its key, rejected for
                another key, and invalidated by a same-size in-place mutation.
                Publication and verification use opened-file timestamps on
                Windows as well as POSIX, rather than mixing path/handle times.
        """
        with tempfile.TemporaryDirectory() as temporary:
            cache = self._cache(Path(temporary) / 'cache')
            key, stored, receipts = self._write_thumbnail(
                cache, 11, b'fixed size body',
            )
            self.assertTrue(stored)
            self.assertEqual(1, len(receipts))
            receipt = receipts[0]
            with receipt.path.open('rb') as stream:
                published_info = os.fstat(stream.fileno())
            self.assertEqual(
                published_info.st_ctime_ns, receipt.file_info.st_ctime_ns,
            )
            self.assertEqual(
                published_info.st_mtime_ns, receipt.file_info.st_mtime_ns,
            )
            self.assertTrue(cache.receipt_current(receipt, key=key))
            other_key = cache.key(
                'https://cache.example/Galerie', 9, 12, True,
            )
            self.assertFalse(cache.receipt_current(receipt, key=other_key))
            replacement = b'other same body'
            replacement_receipts: list[media_cache.PhotoCacheReceipt] = []
            self.assertTrue(cache.write(
                key, replacement, 'image/jpeg',
                '"' + hashlib.sha256(replacement).hexdigest() + '"',
                now=1_800_000_001, receipts=replacement_receipts,
            ))
            self.assertFalse(cache.receipt_current(receipt, key=key))
            current_receipt = replacement_receipts[0]
            self.assertTrue(cache.receipt_current(current_receipt, key=key))
            with current_receipt.path.open('r+b') as stream:
                original = stream.read()
                stream.seek(0)
                stream.write(bytes([original[0] ^ 1]) + original[1:])
                stream.flush()
                os.fsync(stream.fileno())
            self.assertFalse(cache.receipt_current(current_receipt, key=key))


if __name__ == '__main__':
    unittest.main()
