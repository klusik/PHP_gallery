# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_gallery_catalogue_cache.py
# Module Type: Regression Test
# Purpose: Verify optional per-account catalogue snapshot persistence.
# Responsibilities:
#   - Preserve complete metadata, namespaces and local integrity.
#   - Refuse corrupt, redirected, cancelled and over-limit cache inputs.
#   - Retain the prior snapshot when atomic publication fails.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Catalogue persistence fixtures with owned temporary storage and no GUI."""

import hashlib
import os
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import sys
import threading
import time
import unittest
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.linking import LinkedGallery
from uploader import gallery_catalogue_cache as catalogue

# Purpose: Bound writer coordination in deterministic held-save fixtures.
# Type: float. Units: seconds. Scope: one event wait or child-process exit.
# Consumers: GalleryCatalogueCacheTests writer lifecycle regressions.
# Rationale: Two seconds schedules a local worker and promptly detects a
#   non-daemon process-retaining writer on a loaded hosted runner.
CATALOGUE_WRITER_TEST_WAIT_SECONDS = 2.0

# Purpose: Bound polling for the process-wide writer's terminal owner state.
# Type: float. Units: seconds. Scope: one writer fixture cleanup observation.
# Consumers: GalleryCatalogueCacheTests.test_writer_coalesces_process_wide.
# Rationale: Ten milliseconds allows the just-finished worker to publish its
#   terminal state without adding an appreciable delay.
CATALOGUE_WRITER_POLL_SECONDS = 0.01


class GalleryCatalogueCacheTests(unittest.TestCase):
    """Exercise the actual optional storage owner without linking or Tk."""

    def test_complete_snapshot_round_trip_and_binding_isolation(self) -> None:
        """Retain complete Unicode identities only in their exact account scope.

        Returns:
            None: Another account, issuer or scope cannot reuse the snapshot.
        """
        snapshot = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Fixture červená'),
            LinkedGallery(2, 1, 'Nested fixture'),
        ), 'a' * 64)
        with TemporaryDirectory() as directory, mock.patch.dict(
            os.environ, {'LOCALAPPDATA': directory},
        ):
            cache = catalogue.GalleryCatalogueCache.for_current_user(
                'https://gallery.example', 7, 'link:identity galleries:list',
            )
            self.assertIsNone(cache.load())
            self.assertTrue(cache.save(snapshot))
            self.assertEqual(snapshot, cache.load())
            for issuer, user, scope in (
                ('https://other.example', 7, 'link:identity galleries:list'),
                ('https://gallery.example', 8, 'link:identity galleries:list'),
                ('https://gallery.example', 7, 'link:identity'),
            ):
                other = catalogue.GalleryCatalogueCache.for_current_user(
                    issuer, user, scope,
                )
                self.assertIsNone(other.load())
                # A copied file must not turn the other namespace into a hit.
                other._path.write_bytes(cache._path.read_bytes())
                if os.name != 'nt':
                    other._path.chmod(0o600)
                self.assertIsNone(other.load())
            if os.name == 'nt':
                self.assertNotIn(
                    snapshot.galleries[0].title.encode('utf-8'),
                    cache._path.read_bytes(),
                )

    def test_corrupt_and_redirected_snapshot_are_cache_misses(self) -> None:
        """Refuse damaged content and unsafe path observations without crashing.

        Returns:
            None: Corruption and redirection cannot produce a complete tree.
        """
        with TemporaryDirectory() as directory:
            cache = catalogue.GalleryCatalogueCache(
                Path(directory) / 'catalogue', hashlib.sha256(b'fixture').hexdigest(),
            )
            snapshot = catalogue.GalleryCatalogueSnapshot((
                LinkedGallery(1, None, 'Original fixture'),
            ))
            self.assertTrue(cache.save(snapshot))
            original = cache._path.read_bytes()
            cache._path.write_bytes(original[:-1] + bytes([original[-1] ^ 1]))
            self.assertIsNone(cache.load())
            cache._path.write_bytes(original)
            with mock.patch.object(
                catalogue.GalleryCatalogueCache, '_is_reparse', return_value=True,
            ):
                self.assertIsNone(cache.load())
                self.assertFalse(cache.save(snapshot))
            self.assertEqual(snapshot, cache.load())

    def test_failed_publication_retains_prior_complete_tree(self) -> None:
        """Keep the previous complete snapshot after a replacement failure.

        Returns:
            None: Failed preparation never leaves a partially updated tree.
        """
        prior = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Prior fixture'),
        ), 'a' * 64)
        newer = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'New fixture'),
        ), 'b' * 64)
        with TemporaryDirectory() as directory:
            cache = catalogue.GalleryCatalogueCache(
                Path(directory) / 'catalogue', hashlib.sha256(b'fixture').hexdigest(),
            )
            self.assertTrue(cache.save(prior))
            with mock.patch.object(
                catalogue.os, 'replace', side_effect=OSError('fixture-only failure'),
            ):
                self.assertFalse(cache.save(newer))
            self.assertEqual(prior, cache.load())
            self.assertFalse(tuple(cache._directory.glob('*.tmp')))

    def test_cancellation_empty_catalogue_and_descriptor_bounds(self) -> None:
        """Distinguish a complete empty tree from cancellation and invalid rows.

        Returns:
            None: Cancellation and invalid order/title/revision retain prior data.
        """
        with TemporaryDirectory() as directory:
            cache = catalogue.GalleryCatalogueCache(
                Path(directory) / 'catalogue', hashlib.sha256(b'fixture').hexdigest(),
            )
            cancelled = threading.Event()
            cancelled.set()
            empty = catalogue.GalleryCatalogueSnapshot(())
            self.assertFalse(cache.save(empty, cancelled))
            self.assertIsNone(cache.load(cancelled))
            cancelled.clear()
            self.assertTrue(cache.save(empty))
            self.assertEqual(empty, cache.load())
            for invalid in (
                catalogue.GalleryCatalogueSnapshot((
                    LinkedGallery(2, None, 'Second'),
                    LinkedGallery(1, None, 'First'),
                )),
                catalogue.GalleryCatalogueSnapshot((
                    LinkedGallery(1, None, 'Duplicate'),
                    LinkedGallery(1, None, 'Duplicate'),
                )),
                catalogue.GalleryCatalogueSnapshot((
                    LinkedGallery(1, None, '\ud800'),
                )),
                catalogue.GalleryCatalogueSnapshot((), 'invalid revision'),
            ):
                self.assertFalse(cache.save(invalid))
                self.assertEqual(empty, cache.load())
            cache._path.write_bytes(b'x' * (catalogue.CATALOGUE_CACHE_MAX_BYTES + 1))
            self.assertIsNone(cache.load())

    def test_writer_coalesces_process_wide_behind_one_daemon(self) -> None:
        """Keep one held save and only the newest later display snapshot.

        Returns:
            None: Distinct workspace writer handles share one daemon owner and
                one pending slot, so a held fsync cannot accumulate workers.
        """
        first = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'First'),
        ))
        middle = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Middle'),
        ))
        newest = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Newest'),
        ))
        entered = threading.Event()
        release = threading.Event()
        newest_saved = threading.Event()
        state_lock = threading.Lock()
        active = 0
        maximum_active = 0
        saved: list[catalogue.GalleryCatalogueSnapshot] = []

        def held_save(
            _cache: catalogue.GalleryCatalogueCache,
            snapshot: catalogue.GalleryCatalogueSnapshot,
        ) -> bool:
            """Hold first save and track process-wide concurrent ownership.

            Args:
                _cache (GalleryCatalogueCache): Ignored cache fixture owner.
                snapshot (GalleryCatalogueSnapshot): Accepted immutable value.
            Returns:
                bool: True after the test-controlled save phase completes.
            """
            nonlocal active, maximum_active
            with state_lock:
                active += 1
                maximum_active = max(maximum_active, active)
                saved.append(snapshot)
            try:
                if snapshot == first:
                    entered.set()
                    if not release.wait(CATALOGUE_WRITER_TEST_WAIT_SECONDS):
                        return False
                if snapshot == newest:
                    newest_saved.set()
                return True
            finally:
                with state_lock:
                    active -= 1

        with TemporaryDirectory() as directory:
            cache = catalogue.GalleryCatalogueCache(
                Path(directory) / 'catalogue', hashlib.sha256(b'fixture').hexdigest(),
            )
            first_writer = catalogue.GalleryCatalogueWriter()
            second_writer = catalogue.GalleryCatalogueWriter()
            third_writer = catalogue.GalleryCatalogueWriter()
            with mock.patch.object(
                catalogue.GalleryCatalogueCache, 'save', new=held_save,
            ):
                self.assertTrue(first_writer.submit(cache, first))
                self.assertTrue(entered.wait(CATALOGUE_WRITER_TEST_WAIT_SECONDS))
                process_worker = catalogue.GalleryCatalogueWriter._process_worker
                self.assertIsNotNone(process_worker)
                self.assertTrue(process_worker.daemon)
                self.assertTrue(second_writer.submit(cache, middle))
                self.assertTrue(third_writer.submit(cache, newest))
                with state_lock:
                    self.assertEqual([first], saved)
                    self.assertEqual(1, maximum_active)
                release.set()
                self.assertTrue(newest_saved.wait(
                    CATALOGUE_WRITER_TEST_WAIT_SECONDS,
                ))
            deadline = time.monotonic() + CATALOGUE_WRITER_TEST_WAIT_SECONDS
            while (catalogue.GalleryCatalogueWriter._process_worker is not None
                   and time.monotonic() < deadline):
                threading.Event().wait(CATALOGUE_WRITER_POLL_SECONDS)
            self.assertIsNone(catalogue.GalleryCatalogueWriter._process_worker)
            with state_lock:
                self.assertEqual([first, newest], saved)
                self.assertEqual(1, maximum_active)

    def test_writer_start_failure_is_rejected_without_stale_admission(self) -> None:
        """Report failed worker start and permit a later fresh admission.

        Returns:
            None: A rejected thread start leaves no owner or pending snapshot
                that could later be mistaken for accepted persistence.
        """
        snapshot = catalogue.GalleryCatalogueSnapshot(())
        writer = catalogue.GalleryCatalogueWriter()
        with TemporaryDirectory() as directory:
            cache = catalogue.GalleryCatalogueCache(
                Path(directory) / 'catalogue',
                hashlib.sha256(b'fixture').hexdigest(),
            )
            with mock.patch.object(
                threading.Thread, 'start',
                side_effect=RuntimeError('start refused'),
            ):
                self.assertFalse(writer.submit(cache, snapshot))
            self.assertIsNone(catalogue.GalleryCatalogueWriter._process_worker)
            self.assertIsNone(catalogue.GalleryCatalogueWriter._process_pending)
            saved = threading.Event()

            def accepted_save(
                _cache: catalogue.GalleryCatalogueCache,
                _snapshot: catalogue.GalleryCatalogueSnapshot,
            ) -> bool:
                """Complete a later admission without touching fixture storage.

                Args:
                    _cache (GalleryCatalogueCache): Ignored cache owner.
                    _snapshot (GalleryCatalogueSnapshot): Ignored snapshot.
                Returns:
                    bool: True after signaling completion.
                """
                saved.set()
                return True

            with mock.patch.object(
                catalogue.GalleryCatalogueCache, 'save', new=accepted_save,
            ):
                self.assertTrue(writer.submit(cache, snapshot))
                self.assertTrue(saved.wait(CATALOGUE_WRITER_TEST_WAIT_SECONDS))
            deadline = time.monotonic() + CATALOGUE_WRITER_TEST_WAIT_SECONDS
            while (catalogue.GalleryCatalogueWriter._process_worker is not None
                   and time.monotonic() < deadline):
                threading.Event().wait(CATALOGUE_WRITER_POLL_SECONDS)
            self.assertIsNone(catalogue.GalleryCatalogueWriter._process_worker)

    def test_held_optional_save_does_not_keep_process_alive(self) -> None:
        """Exit with a held fsync while preserving the prior atomic snapshot.

        Returns:
            None: The subprocess exits normally with its daemon cache write
                blocked before replace, and the previous complete file remains
                readable while one inert owned temporary file may remain.
        """
        binding = hashlib.sha256(b'fixture binding').hexdigest()
        prior = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(1, None, 'Prior complete snapshot'),
        ))
        newer = catalogue.GalleryCatalogueSnapshot((
            LinkedGallery(2, None, 'Interrupted display snapshot'),
        ))
        script = '''
import os
import sys
import threading
from pathlib import Path
from uploader.gallery_catalogue_cache import (
    GalleryCatalogueCache, GalleryCatalogueSnapshot, GalleryCatalogueWriter,
)
from uploader.linking import LinkedGallery

def hold_fsync(_descriptor: int) -> None:
    """Stop the optional writer before its atomic replacement.

    Args:
        _descriptor (int): Open temporary cache descriptor.
    Returns:
        None: Remains blocked until interpreter shutdown.
    """
    entered.set()
    threading.Event().wait()

directory = Path(sys.argv[1])
binding = sys.argv[2]
cache = GalleryCatalogueCache(directory / 'catalogue', binding)
prior = GalleryCatalogueSnapshot((LinkedGallery(1, None, 'Prior complete snapshot'),))
newer = GalleryCatalogueSnapshot((LinkedGallery(2, None, 'Interrupted display snapshot'),))
if not cache.save(prior):
    raise RuntimeError('Could not write prior fixture snapshot.')
entered = threading.Event()
os.fsync = hold_fsync
writer = GalleryCatalogueWriter()
if not writer.submit(cache, newer):
    raise RuntimeError('Could not admit optional fixture save.')
if not entered.wait(float(sys.argv[3])):
    raise RuntimeError('Optional save did not reach held fsync.')
print('OPTIONAL_WRITE_HELD', flush=True)
'''
        environment = os.environ.copy()
        prior_pythonpath = environment.get('PYTHONPATH', '')
        environment['PYTHONPATH'] = os.pathsep.join(
            value for value in (str(WINAPP_DIR), prior_pythonpath) if value
        )
        with TemporaryDirectory() as directory:
            process = subprocess.Popen(
                [
                    sys.executable, '-c', script, directory, binding,
                    str(CATALOGUE_WRITER_TEST_WAIT_SECONDS),
                ],
                env=environment, stdout=subprocess.PIPE,
                stderr=subprocess.PIPE, text=True,
            )
            try:
                stdout, stderr = process.communicate(
                    timeout=CATALOGUE_WRITER_TEST_WAIT_SECONDS,
                )
            except subprocess.TimeoutExpired:
                process.kill()
                stdout, stderr = process.communicate()
                self.fail(
                    'Held optional cache writer retained its process: '
                    + stderr[-400:]
                )
            self.assertEqual(0, process.returncode, stderr)
            self.assertIn('OPTIONAL_WRITE_HELD', stdout)
            cache = catalogue.GalleryCatalogueCache(
                Path(directory) / 'catalogue', binding,
            )
            self.assertEqual(prior, cache.load())
            self.assertEqual(1, len(tuple(cache._directory.glob('.catalogue-*.tmp'))))


if __name__ == '__main__':
    unittest.main()
