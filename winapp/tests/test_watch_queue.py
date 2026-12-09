# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watch_queue.py
# Module Type: Regression Test
# Purpose: Verify FIFO admission, generation identity and terminal boundaries.
# Responsibilities:
#   - Exercise real journal writes using controlled clocks and isolated sources.
#   - Reject stale transitions and retain force-finished recovery evidence.
#   - Recover a write-ahead uncertain head after its owned Python child exits.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise queue state through durable transitions rather than source-string checks."""

import copy
import errno
import ctypes
import hashlib
import json
import os
import subprocess
import sys
import stat
import tempfile
import threading
import time
import unittest
from dataclasses import replace
from pathlib import Path
from types import SimpleNamespace
from typing import Iterator
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.watcher.queue import WatchQueueStore, WatchSource, observe_watch_source
from uploader.models import JsonValue
from uploader.watcher import queue as watcher_queue
from uploader.watcher import profile as watcher_profile
from uploader import discovery as watch_discovery
from uploader import state_store
from uploader.flight_jobs import SessionPlan, WorkspaceLease
from uploader.watcher.capture_session import persist_retained_capture_closure
from uploader.watcher.profile import (
    WATCHER_ACTIVE_CAPTURE_DIRECTORY,
    WATCHER_CAPACITY_HANDOFF_DIRECTORY,
    _capacity_scope_overlaps,
    arm_active_capture_scope,
    capacity_handoff_overlaps,
    record_capacity_handoff,
    record_unverified_capacity_handoff,
    release_completed_active_capture_scope,
    require_capacity_handoff_resolved,
)

# Purpose: Bound fixture threads without awaiting any production retry interval.
# Type: float. Units: seconds. Scope: concurrent local admission regression.
# Consumers: test_concurrent_refresh_preserves_identity.
# Rationale: Three seconds detects a deadlock while permitting slow hosted disks.
QUEUE_FIXTURE_JOIN_SECONDS = 3.0

# Purpose: Bound restoration and durable publication by one isolated child.
# Type: float. Units: seconds. Scope: one WatchQueueStore child readiness wait.
# Consumers: The interrupted dispatch and projection repair children.
# Rationale: Fifteen seconds covers a cold interpreter and journal fsync on CI.
QUEUE_CHILD_READY_TIMEOUT_SECONDS = 15.0

# Purpose: Distinguish an injected process loss from setup or repair failure.
# Type: int. Units: process exit status. Scope: one projection repair child.
# Consumers: WatchQueueTests.test_restore_pending_order_from_verified_capture_fifo.
# Rationale: 23 is distinct from success and the interpreter's error status.
QUEUE_REPAIR_CHILD_INTERRUPTED = 23

# Purpose: Poll the child's readback marker without waiting on an unowned handle.
# Type: float. Units: seconds. Scope: one readiness polling interval.
# Consumers: WatchQueueTests.test_child_termination_restores_uncertain_head.
# Rationale: 20 ms bounds marker latency without a busy loop.
QUEUE_CHILD_POLL_INTERVAL_SECONDS = 0.02

# Purpose: Bound reap after terminating the exact owned fixture child.
# Type: float. Units: seconds. Scope: one child termination and cleanup.
# Consumers: WatchQueueTests.test_child_termination_restores_uncertain_head.
# Rationale: Five seconds is ample for a killed local Python process to exit.
QUEUE_CHILD_REAP_TIMEOUT_SECONDS = 5.0

# Purpose: Model a known non-name-surrogate Windows cloud reparse directory.
# Type: int. Units: Win32 reparse tag. Scope: synthetic discovery policy fixture.
# Consumers: test_reparse_tag_detection_keeps_provider_and_rejects_redirects.
# Rationale: Provider metadata without the name-surrogate bit is not a path redirect.
WINDOWS_CLOUD_REPARSE_TAG_FIXTURE = 0x9000001A
# Purpose: Model a Windows name-surrogate directory tag.
# Type: int. Units: Win32 reparse tag. Scope: synthetic discovery policy fixture.
# Consumers: test_reparse_tag_detection_keeps_provider_and_rejects_redirects.
# Rationale: The documented name-surrogate bit marks namespace redirection.
WINDOWS_NAME_SURROGATE_TAG_FIXTURE = 0xA000000C


class WatchQueueTests(unittest.TestCase):
    """Preserve every accepted generation and immutable chronological position."""

    def setUp(self) -> None:
        """Create a private folder, journal and deterministic wall clock.

        Returns:
            None: Initializes an empty destination-bound FIFO outside all user profiles.
        """
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.folder = self.root / 'screenshots'
        self.folder.mkdir()
        # Structural Unix-seconds fixture epoch, never a wait policy.
        self.now = 1000.0
        self.journal = self.store()
        self.journal.initialize([])

    def store(self, binding: str = 'a' * 64) -> WatchQueueStore:
        """Construct another owner of the same private journal for recovery tests.

        Args:
            binding (str): Synthetic destination fingerprint selected by the fixture.

        Returns:
            WatchQueueStore: Uninitialized owner using the controlled wall clock.
        """
        return WatchQueueStore(
            self.root / 'session' / 'watch-drain.json', binding, self.folder, False,
            clock=lambda: self.now,
            retry_jitter_sample=lambda: 0.0,
        )

    def source(self, name: str, captured: float, content: bytes = b'image') -> WatchSource:
        """Create a source with independently controlled chronological evidence.

        Args:
            name (str): Private source basename.
            captured (float): Synthetic capture/birth timestamp in Unix seconds.
            content (bytes): Source content, including partial-writer vectors.

        Returns:
            WatchSource: Real file identity with controlled capture and birth clocks.
        """
        path = self.folder / name
        path.write_bytes(content)
        return replace(observe_watch_source(path, self.now),
                       captured_at=captured, born_at=captured)

    def test_windows_directory_signal_wait_failed_closes_and_requests_scan(self) -> None:
        """Treat unsigned WAIT_FAILED as an immediate scan and close the handle.

        Returns:
            None: The exact unsigned failure code is retained and polling is inert.
        """
        class FakeKernel:
            """Record native wait and close calls for one synthetic handle."""

            def __init__(self) -> None:
                """Initialize successful handle creation and tracked cleanup.

                Returns:
                    None: Sets the synthetic calls and empty closure ledger.
                """
                self.closed: list[int] = []
                self.FindFirstChangeNotificationW = lambda *args: 17
                self.FindNextChangeNotification = lambda handle: True
                self.FindCloseChangeNotification = lambda handle: self._close(handle)
                self.WaitForSingleObject = lambda handle, timeout: 0xFFFFFFFF

            def _close(self, handle: int) -> bool:
                """Record closure of the producer-owned signal handle.

                Args:
                    handle (int): Synthetic notification handle.

                Returns:
                    bool: Whether native closure succeeded.
                """
                self.closed.append(handle)
                return True

        class FakeCtypes:
            """Supply only the native symbols consumed during signal creation."""

            c_void_p = ctypes.c_void_p

            @staticmethod
            def WinDLL(name: str, use_last_error: bool) -> FakeKernel:
                """Return the controlled kernel adapter.

                Args:
                    name (str): Requested native library.
                    use_last_error (bool): Whether last-error tracking is enabled.

                Returns:
                    FakeKernel: Synthetic kernel adapter.
                """
                return kernel

            @staticmethod
            def get_last_error() -> int:
                """Return the unsigned error captured by this fixture.

                Returns:
                    int: Synthetic Windows error code.
                """
                return 0xC0000008

        kernel = FakeKernel()
        platform = SimpleNamespace(name='nt')
        ctypes_adapter = FakeCtypes()
        with (mock.patch.object(watch_discovery, 'os', platform),
              mock.patch.object(watch_discovery, 'ctypes', ctypes_adapter)):
            signal = watch_discovery.WatchDirectorySignal(self.folder, False)
            self.assertIs(kernel.WaitForSingleObject.restype, watch_discovery.wintypes.DWORD)
            self.assertTrue(signal.changed())
            self.assertTrue(signal.failed)
            self.assertEqual(0xC0000008, signal.failure_code)
            self.assertEqual([17], kernel.closed)
            self.assertFalse(signal.changed())

    def test_windows_directory_signal_rearm_failure_closes_and_requests_scan(self) -> None:
        """Close after failed native rearm while preserving periodic discovery.

        Returns:
            None: The notification prompts one scan and later polls remain inert.
        """
        class FakeKernel:
            """Return a pending event followed by a failed rearm."""

            def __init__(self) -> None:
                """Initialize the owned handle and closure ledger.

                Returns:
                    None: Sets the synthetic rearm failure and closure ledger.
                """
                self.closed: list[int] = []
                self.FindFirstChangeNotificationW = lambda *args: 23
                self.FindNextChangeNotification = lambda handle: False
                self.FindCloseChangeNotification = lambda handle: self._close(handle)
                self.WaitForSingleObject = lambda handle, timeout: 0

            def _close(self, handle: int) -> bool:
                """Record closure of the producer-owned signal handle.

                Args:
                    handle (int): Synthetic notification handle.

                Returns:
                    bool: Whether native closure succeeded.
                """
                self.closed.append(handle)
                return True

        class FakeCtypes:
            """Supply the controlled native kernel and last-error lookup."""

            c_void_p = ctypes.c_void_p

            @staticmethod
            def WinDLL(name: str, use_last_error: bool) -> FakeKernel:
                """Return the controlled kernel adapter.

                Args:
                    name (str): Requested native library.
                    use_last_error (bool): Whether last-error tracking is enabled.

                Returns:
                    FakeKernel: Synthetic kernel adapter.
                """
                return kernel

            @staticmethod
            def get_last_error() -> int:
                """Return the synthetic rearm error.

                Returns:
                    int: Windows error code for the failed rearm.
                """
                return 6

        kernel = FakeKernel()
        platform = SimpleNamespace(name='nt')
        ctypes_adapter = FakeCtypes()
        with (mock.patch.object(watch_discovery, 'os', platform),
              mock.patch.object(watch_discovery, 'ctypes', ctypes_adapter)):
            signal = watch_discovery.WatchDirectorySignal(self.folder, True)
            self.assertTrue(signal.changed())
            self.assertTrue(signal.failed)
            self.assertEqual(6, signal.failure_code)
            self.assertEqual([23], kernel.closed)
            self.assertFalse(signal.changed())

    def test_capacity_handoff_survives_queue_retirement_and_blocks_overlapping_scope(self) -> None:
        """Keep overflow sources discoverable after their old journal is closed.

        Returns:
            None: Same/overlapping scan roots block a new baseline while an
                independent sibling folder remains available.
        """
        profile = self.root / 'profile'
        flights = profile / 'flights'
        old_session = flights / 'capture-old'
        old_session.mkdir(parents=True)
        nested = self.folder / 'nested'
        nested.mkdir()
        sibling = self.root / 'other'
        sibling.mkdir()
        old_queue = WatchQueueStore(
            old_session / 'watch-drain.json', 'a' * 64, self.folder, True,
        )
        old_queue.initialize([])
        record_capacity_handoff(
            profile, old_session, 'a' * 64, 'approved:gallery',
            self.folder, True, 'capture-old',
        )

        # Journal retirement must not erase the bounded refusal witness.
        handoffs = profile / WATCHER_CAPACITY_HANDOFF_DIRECTORY
        handoff_marker = next(handoffs.glob('*.json'))
        (old_session / 'watch-drain.json').write_text('{}', encoding='utf-8')
        (old_session / 'watch-drain.json').unlink()
        self.assertTrue(capacity_handoff_overlaps(profile, self.folder, False))
        self.assertTrue(capacity_handoff_overlaps(profile, nested, False))
        self.assertTrue(capacity_handoff_overlaps(profile, self.root, True))
        self.assertFalse(capacity_handoff_overlaps(profile, sibling, False))
        self.assertTrue(handoff_marker.is_file())
        root_identity = self.folder.stat()
        self.assertTrue(_capacity_scope_overlaps(
            str(self.folder), int(root_identity.st_dev), int(root_identity.st_ino),
            False, False, str(sibling),
            (int(root_identity.st_dev), int(root_identity.st_ino)),
        ))

    def test_unreadable_capacity_handoff_fails_closed(self) -> None:
        """Prevent a new baseline from ignoring malformed retained evidence.

        Returns:
            None: An invalid marker blocks startup for conservative review.
        """
        profile = self.root / 'profile'
        session = profile / 'flights' / 'capture-old'
        session.mkdir(parents=True)
        handoffs = profile / WATCHER_CAPACITY_HANDOFF_DIRECTORY
        handoffs.mkdir(parents=True)
        marker = handoffs / 'invalid.json'
        marker.write_text('{broken', encoding='utf-8')
        with self.assertRaisesRegex(OSError, 'needs review'):
            capacity_handoff_overlaps(profile, self.folder, False)

    def test_session_fallback_blocks_closure_until_registry_readback(self) -> None:
        """Keep the old plan open when its profile registry write first fails.

        Returns:
            None: The exact-session fallback blocks overlapping starts and
                closure until profile registry evidence is durably confirmed.
        """
        profile = self.root / 'profile'
        session = profile / 'flights' / 'capture-old'
        session.mkdir(parents=True)
        SessionPlan(session, 'a' * 64, (), False).save()
        queue = WatchQueueStore(
            session / 'watch-drain.json', 'a' * 64, self.folder, False,
        )
        queue.initialize([])

        record_unverified_capacity_handoff(
            profile, session, 'a' * 64, '', self.folder, False, 'capture-old',
        )
        self.assertTrue(capacity_handoff_overlaps(profile, self.folder, False))

    def test_active_capture_scope_blocks_overlap_until_exact_clean_cutoff(self) -> None:
        """Keep a new baseline from absorbing sources during an active capture.

        Returns:
            None: Exact session continuation is allowed; only verified clean
                unforced completion releases the overlapping-folder guard.
        """
        profile = self.root / 'profile'
        session_id = 'capture-active'
        session = profile / 'flights' / session_id
        session.mkdir(parents=True)
        plan = SessionPlan(session, 'a' * 64, (), False)
        plan.save()
        journal = WatchQueueStore(
            session / 'watch-drain.json', 'a' * 64, self.folder, False,
        )
        journal.initialize(None)
        arm_active_capture_scope(
            profile, session, 'a' * 64, '', self.folder, False, session_id,
        )

        self.assertTrue((profile / WATCHER_ACTIVE_CAPTURE_DIRECTORY).is_dir())
        self.assertTrue(capacity_handoff_overlaps(profile, self.folder, False))
        self.assertFalse(capacity_handoff_overlaps(
            profile, self.folder, False, active_session_id=session_id,
            binding='a' * 64,
        ))
        separate = self.root / 'separate'
        separate.mkdir()
        self.assertFalse(capacity_handoff_overlaps(profile, separate, False))

        # Model the completed startup boundary before asking the queue to
        # prove a final post-cutoff scan for active-marker retirement.
        journal.capture_initial([])
        cutoff = time.time() - 2
        journal.finish(cutoff)
        journal.reconcile([], scan_complete=True)
        self.assertTrue(journal.complete(0))
        root_info = self.folder.stat()
        scan_evidence = (
            (int(root_info.st_dev), int(root_info.st_ino)),
            journal.scan_generation, journal.last_scan_at,
        )
        self.assertTrue(release_completed_active_capture_scope(
            profile, journal, scan_evidence,
        ))
        self.assertFalse(capacity_handoff_overlaps(profile, self.folder, False))

    def test_force_finished_active_capture_witness_is_not_released(self) -> None:
        """Retain the root guard when an operator force-finishes a queue.

        Returns:
            None: Force-finished evidence never satisfies clean-cutoff release.
        """
        profile = self.root / 'profile'
        session_id = 'capture-forced'
        session = profile / 'flights' / session_id
        session.mkdir(parents=True)
        SessionPlan(session, 'a' * 64, (), False).save()
        journal = WatchQueueStore(
            session / 'watch-drain.json', 'a' * 64, self.folder, False,
        )
        journal.initialize(None)
        arm_active_capture_scope(
            profile, session, 'a' * 64, '', self.folder, False, session_id,
        )
        journal.reconcile([], scan_complete=True)
        journal.force_finish(time.time())
        root_info = self.folder.stat()
        self.assertFalse(release_completed_active_capture_scope(
            profile, journal, (
                (int(root_info.st_dev), int(root_info.st_ino)),
                journal.scan_generation, journal.last_scan_at,
            ),
        ))
        self.assertTrue(capacity_handoff_overlaps(profile, self.folder, False))

    def test_pristine_prearmed_shell_closure_releases_only_exact_active_scope(self) -> None:
        """Recover a crash before first scan without weakening real resume.

        Returns:
            None: Exact empty-shell Force closure retires its pre-arm marker;
                no source baseline is created or accepted.
        """
        profile = self.root / 'profile'
        session_id = 'capture-pristine-shell'
        session = profile / 'flights' / session_id
        session.mkdir(parents=True)
        plan = SessionPlan(session, 'a' * 64, (), False)
        plan.save()
        journal = WatchQueueStore(
            session / 'watch-drain.json', 'a' * 64, self.folder, False,
        )
        journal.initialize(None)
        arm_active_capture_scope(
            profile, session, 'a' * 64, '', self.folder, False, session_id,
        )
        lease = WorkspaceLease(profile / 'flights')
        try:
            persist_retained_capture_closure(
                profile, lease, plan, False, time.time(), lambda _stage: None,
            )
        finally:
            lease.release()
        self.assertTrue(SessionPlan.load(session, check_queue=False).abandoned)
        self.assertFalse((
            profile / WATCHER_ACTIVE_CAPTURE_DIRECTORY / f'{session_id}.json'
        ).exists())
        self.assertFalse(capacity_handoff_overlaps(profile, self.folder, False))

    def test_unrelated_active_root_is_not_probed_during_start_guard(self) -> None:
        """Keep unrelated active providers off the shared profile-lock path.

        Returns:
            None: Cached exact scope metadata proves disjointness without reading
                the old source root or its journal.
        """
        profile = self.root / 'profile'
        session_id = 'capture-unrelated'
        session = profile / 'flights' / session_id
        session.mkdir(parents=True)
        SessionPlan(session, 'a' * 64, (), False).save()
        journal = WatchQueueStore(
            session / 'watch-drain.json', 'a' * 64, self.folder, False,
        )
        journal.initialize(None)
        arm_active_capture_scope(
            profile, session, 'a' * 64, '', self.folder, False, session_id,
        )
        separate = self.root / 'separate'
        separate.mkdir()
        with mock.patch.object(
            watcher_profile, '_active_capture_is_clean',
            side_effect=AssertionError('unrelated source root was inspected'),
        ) as probe:
            self.assertFalse(capacity_handoff_overlaps(profile, separate, False))
        probe.assert_not_called()

    @unittest.skipUnless(os.name == 'nt', 'Windows path spelling contract.')
    def test_active_scope_completion_preserves_journal_path_spelling(self) -> None:
        """Restore the journal with its exact Windows lexical folder spelling.

        Returns:
            None: Active witness comparison normalizes aliases while queue restore
                keeps the journal's original slash and case representation.
        """
        profile = self.root / 'profile'
        session_id = 'capture-path-spelling'
        session = profile / 'flights' / session_id
        session.mkdir(parents=True)
        SessionPlan(session, 'a' * 64, (), False).save()
        alternate_folder = Path(str(self.folder).upper().replace('/', '\\'))
        journal = WatchQueueStore(
            session / 'watch-drain.json', 'a' * 64, alternate_folder, False,
        )
        journal.initialize(None)
        arm_active_capture_scope(
            profile, session, 'a' * 64, '', alternate_folder, False, session_id,
        )
        journal.capture_initial([])
        journal.finish(time.time() - 2)
        journal.reconcile([], scan_complete=True)
        self.assertTrue(journal.complete(0))
        root_info = alternate_folder.stat()
        self.assertTrue(release_completed_active_capture_scope(
            profile, journal, (
                (int(root_info.st_dev), int(root_info.st_ino)),
                journal.scan_generation, journal.last_scan_at,
            ),
        ))
        # A verified complete cutoff retires the active scope and does not
        # leave the session-local unverified-capacity fallback behind.
        require_capacity_handoff_resolved(session)

        record_capacity_handoff(
            profile, session, 'a' * 64, '', self.folder, False, session_id,
        )
        require_capacity_handoff_resolved(session)
        self.assertTrue(capacity_handoff_overlaps(profile, self.folder, False))

    def test_partial_discovery_keeps_safe_candidates_and_reports_incomplete_subtree(self) -> None:
        """Keep safe siblings while withholding a complete-scan claim.

        Returns:
            None: Accessible files are returned and the unreadable subtree is counted.
        """
        blocked = self.folder / 'blocked'
        safe = self.folder / 'safe'
        blocked.mkdir()
        safe.mkdir()
        (blocked / 'hidden.png').write_bytes(b'not observed')
        (safe / 'visible.png').write_bytes(b'admitted candidate')
        real_scandir = watch_discovery.os.scandir

        def selective_scandir(
            path: str | os.PathLike[str],
        ) -> Iterator[os.DirEntry[str]]:
            """Fail only the synthetic inaccessible subtree.

            Args:
                path (str | os.PathLike[str]): Directory requested by discovery.
            Returns:
                Iterator[os.DirEntry[str]]: Native entries for accessible directories.
            Raises:
                PermissionError: The fixture's blocked directory is inaccessible.
            """
            if Path(path) == blocked:
                raise PermissionError('fixture permission refusal')
            return real_scandir(path)

        with mock.patch.object(watch_discovery.os, 'scandir', side_effect=selective_scandir):
            result = watch_discovery.discover_watch_sources_partial(
                self.folder, {'.png'}, recursive=True,
            )
        self.assertFalse(result.complete)
        self.assertEqual([str(safe / 'visible.png')], [source.path for source in result.sources])
        self.assertEqual({'directory_unreadable': 1}, result.failure_counts)
        self.assertEqual(('blocked',), tuple(detail.relative_path for detail in result.failure_details))

    def test_complete_discovery_carries_verified_selected_root_identity(self) -> None:
        """Expose the exact selected root witness from a complete scan.

        Returns:
            None: A complete discovery result carries the physical identity
                needed by clean photo-cutoff retirement without another stat.
        """
        (self.folder / 'source.png').write_bytes(b'complete source')
        result = watch_discovery.discover_watch_sources_partial(
            self.folder, {'.png'}, recursive=False,
        )
        root_info = self.folder.stat()
        self.assertTrue(result.complete)
        self.assertEqual(
            (int(root_info.st_dev), int(root_info.st_ino)), result.root_identity,
        )

    def test_partial_discovery_rechecks_ancestor_identity_before_admitting_descendants(self) -> None:
        """Reject a stale nested candidate after its grandparent changes.

        Returns:
            None: One changed ancestor withholds its descendants while independent
                root and sibling sources remain safe candidates.
        """
        late = self.folder / 'z-late-sibling'
        branch = self.folder / 'a-branch'
        nested = branch / 'nested'
        late.mkdir()
        nested.mkdir(parents=True)
        root_source = self.folder / 'root.png'
        nested_source = nested / 'deep.png'
        late_source = late / 'safe.png'
        root_source.write_bytes(b'root candidate')
        nested_source.write_bytes(b'nested candidate')
        late_source.write_bytes(b'sibling candidate')
        real_identity = watch_discovery._directory_identity
        real_observe = watch_discovery.observe_watch_source
        nested_observed = False
        ancestor_changed = False

        def shifted_identity(
            path: Path, *, follow_symlinks: bool = True,
        ) -> tuple[int, int]:
            """Return a new witness for the already scanned grandparent.

            Args:
                path (Path): Directory identity requested by discovery.
                follow_symlinks (bool): Whether the chosen root may be followed.
            Returns:
                tuple[int, int]: Original identity, or a synthetic replacement.
            """
            nonlocal ancestor_changed
            identity = real_identity(path, follow_symlinks=follow_symlinks)
            if path == branch and nested_observed:
                if not ancestor_changed:
                    # Preserve the existing post-enumeration parent witness;
                    # only the later final ancestry pass sees the replacement.
                    ancestor_changed = True
                    return identity
                return identity[0], identity[1] + 1
            return identity

        def change_ancestor_after_sibling(
            path: Path, observed_at: float,
        ) -> WatchSource:
            """Change the ancestor witness after nested traversal has completed.

            Args:
                path (Path): Source path being observed.
                observed_at (float): Scan's common observation timestamp.
            Returns:
                WatchSource: Exact observed source metadata.
            """
            nonlocal nested_observed
            source = real_observe(path, observed_at)
            if path == nested_source:
                nested_observed = True
            return source

        with mock.patch.object(
            watch_discovery, '_directory_identity', side_effect=shifted_identity,
        ), mock.patch.object(
            watch_discovery, 'observe_watch_source',
            side_effect=change_ancestor_after_sibling,
        ):
            result = watch_discovery.discover_watch_sources_partial(
                self.folder, {'.png'}, recursive=True,
            )

        self.assertFalse(result.complete)
        self.assertTrue(nested_observed)
        self.assertTrue(ancestor_changed)
        self.assertEqual(
            {str(root_source), str(late_source)},
            {source.path for source in result.sources},
        )
        self.assertIn('directory_changed', result.failure_counts)
        self.assertNotIn(str(nested_source), {source.path for source in result.sources})

    def test_reparse_tag_detection_keeps_provider_and_rejects_redirects(self) -> None:
        """Use name-surrogate evidence without excluding provider metadata.

        Returns:
            None: Known provider reparse directories remain ordinary traversal;
                name-surrogate and unclassified reparse tags fail closed.
        """
        path = self.folder / 'tagged'

        def metadata(tag: int | None, mode: int = stat.S_IFDIR) -> SimpleNamespace:
            """Create no-follow metadata for one synthetic reparse directory.

            Args:
                tag (int | None): Reparse tag exposed by Windows metadata.
                mode (int): POSIX file type bits used by path classification.
            Returns:
                SimpleNamespace: Metadata shape consumed by lstat policy.
            """
            result = SimpleNamespace(
                st_mode=mode,
                st_file_attributes=watch_discovery._WINDOWS_REPARSE_POINT_ATTRIBUTE,
            )
            if tag is not None:
                result.st_reparse_tag = tag
            return result

        with mock.patch.object(Path, 'is_junction', return_value=False, create=True):
            with mock.patch.object(Path, 'lstat', return_value=metadata(
                    WINDOWS_CLOUD_REPARSE_TAG_FIXTURE,
            )):
                self.assertFalse(watch_discovery._is_redirected_directory(path))
            with mock.patch.object(Path, 'lstat', return_value=metadata(
                    WINDOWS_NAME_SURROGATE_TAG_FIXTURE,
            )):
                self.assertTrue(watch_discovery._is_redirected_directory(path))
            with mock.patch.object(Path, 'lstat', return_value=metadata(None)):
                self.assertTrue(watch_discovery._is_redirected_directory(path))
            with mock.patch.object(Path, 'lstat', return_value=metadata(
                    None, stat.S_IFLNK,
            )):
                self.assertTrue(watch_discovery._is_redirected_directory(path))

    def test_partial_discovery_reports_unavailable_root_as_incomplete(self) -> None:
        """Classify a root sharing failure without claiming empty-folder proof.

        Returns:
            None: A transient root access failure yields no candidates and a
                stable incomplete reason for retry and Finish withholding.
        """
        photo = self.folder / 'unobserved.png'
        photo.write_bytes(b'root share fixture')
        real_scandir = watch_discovery.os.scandir

        def unavailable_root(path: str | os.PathLike[str]) -> Iterator[os.DirEntry[str]]:
            """Refuse root enumeration while preserving unrelated scanner use.

            Args:
                path (str | os.PathLike[str]): Path passed to os.scandir.

            Returns:
                Iterator[os.DirEntry[str]]: Native entries outside this fixture root.

            Raises:
                PermissionError: The synthetic network root is unavailable.
            """
            if Path(path) == self.folder:
                raise PermissionError('fixture network root unavailable')
            return real_scandir(path)

        with mock.patch.object(
            watch_discovery.os, 'scandir', side_effect=unavailable_root,
        ):
            result = watch_discovery.discover_watch_sources_partial(
                self.folder, {'.png'}, recursive=True,
            )
        self.assertFalse(result.complete)
        self.assertEqual((), result.sources)
        self.assertEqual({'directory_unreadable': 1}, result.failure_counts)
        self.assertEqual(
            'directory_unreadable', result.failure_details[0].category,
        )

    def test_strict_discovery_refuses_an_incomplete_initial_boundary(self) -> None:
        """Keep startup exclusion capture all-or-error on subtree failures.

        Returns:
            None: A partial baseline cannot be returned to capture_initial.
        """
        blocked = self.folder / 'blocked'
        blocked.mkdir()
        real_scandir = watch_discovery.os.scandir

        def selective_scandir(
            path: str | os.PathLike[str],
        ) -> Iterator[os.DirEntry[str]]:
            """Fail the initial traversal at one nested directory.

            Args:
                path (str | os.PathLike[str]): Directory requested by discovery.
            Returns:
                Iterator[os.DirEntry[str]]: Native entries for the selected root.
            Raises:
                PermissionError: The nested initial boundary is unknown.
            """
            if Path(path) == blocked:
                raise PermissionError('fixture initial boundary refusal')
            return real_scandir(path)

        with mock.patch.object(watch_discovery.os, 'scandir', side_effect=selective_scandir):
            with self.assertRaisesRegex(OSError, 'scan is incomplete'):
                watch_discovery.discover_watch_sources(
                    self.folder, {'.png'}, recursive=True,
                )

    def test_recursive_discovery_refuses_a_directory_redirect_before_descent(self) -> None:
        """Never return candidates found through a redirected subtree.

        Returns:
            None: A redirected child remains incomplete and is not enumerated.
        """
        redirected = self.folder / 'redirected'
        redirected.mkdir()
        (redirected / 'outside.png').write_bytes(b'outside selected boundary')
        original_check = watch_discovery._is_redirected_directory
        original_scandir = watch_discovery.os.scandir
        enumerated: list[Path] = []

        def redirected_child(path: Path) -> bool:
            """Mark one nested directory as a synthetic junction witness.

            Args:
                path (Path): Directory whose redirect evidence is inspected.
            Returns:
                bool: Whether the path is the synthetic redirected subtree.
            """
            return path == redirected or original_check(path)

        def track_scandir(path: str | os.PathLike[str]) -> Iterator[os.DirEntry[str]]:
            """Record each directory enumeration made by the scanner.

            Args:
                path (str | os.PathLike[str]): Directory passed to scandir.

            Returns:
                Iterator[os.DirEntry[str]]: Entries for an allowed directory.
            """
            enumerated.append(Path(path))
            return original_scandir(path)

        with mock.patch.object(
            watch_discovery, '_is_redirected_directory', side_effect=redirected_child,
        ), mock.patch.object(
            watch_discovery.os, 'scandir', side_effect=track_scandir,
        ):
            result = watch_discovery.discover_watch_sources_partial(
                self.folder, {'.png'}, recursive=True,
            )
            with self.assertRaisesRegex(OSError, 'scan is incomplete'):
                watch_discovery.discover_watch_sources(
                    self.folder, {'.png'}, recursive=True,
                )
        self.assertFalse(result.complete)
        self.assertEqual((), result.sources)
        self.assertEqual(1, result.failure_counts['reparse_directory'])
        self.assertNotIn(redirected, enumerated)

    def test_partial_queue_admission_withholds_final_scan_barrier(self) -> None:
        """Admit observed bytes without advancing scan freshness or Finish.

        Returns:
            None: Only a later complete scan may satisfy the completion barrier.
        """
        self.journal.reconcile([], scan_complete=True)
        self.journal.reconcile([], scan_complete=True)
        self.journal.finish(1000.0)
        source = self.source('partial.png', 950.0)
        previous_generation = self.journal.scan_generation
        previous_scan_at = self.journal.last_scan_at
        self.assertEqual(1, self.journal.reconcile([source], scan_complete=False))
        self.assertEqual(previous_generation, self.journal.scan_generation)
        self.assertEqual(previous_scan_at, self.journal.last_scan_at)
        self.assertEqual(previous_generation,
                         self.journal.data['last_change_scan_generation'])
        recovered = self.store()
        recovered.restore()
        self.assertEqual(previous_generation, recovered.scan_generation)
        self.assertEqual(previous_scan_at, recovered.last_scan_at)
        self.assertEqual(previous_scan_at, recovered.data['last_scan_at'])
        head = recovered.head()
        assert head is not None
        recovered.update(head, state='acknowledged', sha256='a' * 64)
        self.assertFalse(recovered.complete(0.0))
        self.now = 1001.0
        self.assertEqual(0, recovered.reconcile([source], scan_complete=True))
        self.assertTrue(recovered.complete(0.0))

    def test_active_recovery_intent_defers_scan_without_false_freshness(self) -> None:
        """Do not report a scan complete when an active intent defers admission.

        Returns:
            None: In-process recovery retains the journal byte-for-byte and
                leaves complete-scan time/generation for a later reconciliation.
        """
        source = self.source('deferred.png', 1.0)
        baseline_bytes = self.journal.path.read_bytes()
        baseline_scan_at = self.journal.last_scan_at
        baseline_generation = self.journal.scan_generation
        self.journal.data['recovery_intent'] = {'synthetic_owner': True}
        self.journal.recovery_decision_active.set()
        try:
            self.assertEqual(0, self.journal.reconcile([source]))
            self.assertTrue(self.journal.reconciliation_deferred)
            self.assertEqual(baseline_scan_at, self.journal.last_scan_at)
            self.assertEqual(baseline_generation, self.journal.scan_generation)
            self.assertEqual(baseline_bytes, self.journal.path.read_bytes())
        finally:
            self.journal.recovery_decision_active.clear()
            self.journal.data.pop('recovery_intent', None)

    def test_order_survives_rescan_metadata_change_and_restart(self) -> None:
        """Persist arrival order independently of filename prefixes and mutable mtime.

        Returns:
            None: Older accepted sequence and ID survive replacement observations.
        """
        first = self.source('999_20261109231103_1.png', 1.0)
        second = self.source('1_20261109231104_1.png', 2.0)
        self.journal.reconcile([second, first])
        original = self.journal.items()
        self.assertEqual([first.path, second.path], [item.source.path for item in original])
        changed = self.source(Path(first.path).name, 99.0, b'larger unfinished image')
        self.journal.reconcile([second, changed])
        recovered = self.store()
        recovered.restore()
        self.assertEqual([(item.item_id, item.sequence) for item in original],
                         [(item.item_id, item.sequence) for item in recovered.items()])
        self.assertEqual('observed', recovered.head().state)
        self.assertEqual('', recovered.head().sha256)

    def test_admission_reserve_keeps_room_to_acknowledge_existing_head(self) -> None:
        """Reject new bytes at the reserve while allowing the current head to finish.

        Returns:
            None: Near-limit history warns, retains the unadmitted source, and
                still publishes the existing head's terminal receipt state.
        """
        source = self.source('near-limit.png', 1.0)
        later_source = self.source('later-near-limit.png', 2.0)
        max_bytes = 8192
        reserve_bytes = 1024
        with mock.patch.object(watcher_queue, 'WATCH_QUEUE_MAX_BYTES', max_bytes), \
                mock.patch.object(watcher_queue, 'WATCH_QUEUE_ACK_RESERVE_BYTES',
                                  reserve_bytes), \
                mock.patch.object(watcher_queue, 'WATCH_QUEUE_WARNING_BYTES', 4096):
            self.journal.reconcile([source])
            row = copy.deepcopy(self.journal.data)
            empty_size = len(json.dumps(
                row, indent=2, ensure_ascii=False,
            ).encode('utf-8'))
            row['last_failure'] = 'x' * (
                max_bytes - reserve_bytes - empty_size - 100
            )
            self.journal._publish(row)
            self.assertTrue(self.journal.capacity_warning)
            before = self.journal.path.read_bytes()
            scan_generation = self.journal.scan_generation
            with self.assertRaisesRegex(ValueError, 'admission reserve'):
                self.journal.reconcile([
                    source,
                    later_source,
                ])
            self.assertEqual(before, self.journal.path.read_bytes())
            self.assertEqual(scan_generation, self.journal.scan_generation)
            self.assertEqual('near-limit.png', Path(
                self.journal.head().source.path,
            ).name)
            self.assertEqual(b'image', Path(source.path).read_bytes())
            self.assertEqual(b'image', Path(later_source.path).read_bytes())

            # Exact durable transitions prove the existing head can still cross
            # dispatch and acknowledgment inside the protected reserve.
            head = self.journal.head()
            assert head is not None
            head = self.journal.update(head, state='preparing', sha256='a' * 64)
            head = self.journal.update(head, state='dispatching', phase='upload')
            self.journal.update(
                head, state='acknowledged', disposition='uploaded', reason='',
            )
            self.assertEqual('acknowledged', self.journal.items()[0].state)

    def test_hard_limit_uses_exact_pretty_utf8_journal_bytes(self) -> None:
        """Count the actual atomic JSON representation at the hard ceiling.

        Returns:
            None: Compact JSON cannot pass a row whose persisted UTF-8 form is
                over the configured byte limit.
        """
        row = copy.deepcopy(self.journal.data)
        compact_size = len(json.dumps(row).encode('utf-8'))
        persisted_size = len(json.dumps(
            row, indent=2, ensure_ascii=False,
        ).encode('utf-8'))
        self.assertGreater(persisted_size, compact_size)
        before = self.journal.path.read_bytes()
        with mock.patch.object(
                watcher_queue, 'WATCH_QUEUE_MAX_BYTES', compact_size + 1):
            with self.assertRaisesRegex(ValueError, 'journal is full'):
                self.journal._publish(row)
        self.assertEqual(before, self.journal.path.read_bytes())

    def test_steam_clock_ignores_game_prefix(self) -> None:
        """Recognize the embedded timestamp before using a deterministic name tie.

        Returns:
            None: Steam capture order differs correctly from lexical game-prefix order.
        """
        self.source('999_20261109231103_1.png', 1.0)
        self.source('1_20261109231104_1.png', 2.0)
        observed = [observe_watch_source(path, self.now) for path in self.folder.iterdir()]
        self.journal.reconcile(observed)
        self.assertEqual('999_20261109231103_1.png', Path(self.journal.head().source.path).name)
        self.assertEqual('steam_filename_local', self.journal.head().source.clock)

    def test_unchanged_identity_does_not_include_observation_time(self) -> None:
        """Keep portable file signatures stable across later scans and recovery.

        Returns:
            None: A platform without birth time admits unchanged bytes only once.
        """
        source = self.folder / 'ordinary.png'
        source.write_bytes(b'unchanged image')
        actual = source.stat()
        # Deliberately omit native birth time, as on supported POSIX fixtures.
        portable = SimpleNamespace(
            st_mode=actual.st_mode, st_dev=actual.st_dev,
            st_ino=actual.st_ino, st_size=actual.st_size,
            st_mtime_ns=actual.st_mtime_ns, st_ctime=actual.st_ctime,
        )
        with (mock.patch.object(Path, 'lstat', return_value=portable),
              mock.patch('uploader.watcher.queue.os', SimpleNamespace(name='posix'))):
            first = observe_watch_source(source, self.now)
            second = observe_watch_source(source, self.now + 1)
        self.assertEqual(first.signature, second.signature)
        self.assertEqual(first.identity, second.identity)
        self.journal.reconcile([first])
        self.journal.reconcile([second])
        self.assertEqual(1, len(self.journal.items()))

    def test_uncertain_head_blocks_all_later_transitions_after_restart(self) -> None:
        """Keep interrupted dispatch unknown instead of treating absence as failure.

        Returns:
            None: Recovery blocks B and does not clear A's durable uncertainty.
        """
        self.journal.reconcile([self.source('a.png', 1.0), self.source('b.png', 2.0)])
        first, second = self.journal.items()
        self.journal.update(first, state='dispatching', sha256='a' * 64)
        recovered = self.store()
        recovered.restore()
        self.assertEqual('uncertain', recovered.head().state)
        with self.assertRaises(ValueError):
            recovered.update(second, state='inventory')
        self.assertEqual(first.item_id, recovered.head().item_id)

    def test_child_termination_restores_uncertain_head(self) -> None:
        """Recover the committed FIFO after killing its blocked writer process.

        Returns:
            None: Verified dispatch becomes an uncertain head without changing
                queue generations, successor order, source paths or source bytes.
        """
        first_source = self.source('child-head.png', 1.0, b'uncertain-head-bytes')
        second_source = self.source('child-successor.png', 2.0, b'fifo-successor-bytes')
        self.assertEqual(2, self.journal.reconcile([first_source, second_source]))
        original_items = self.journal.items()
        original_pending = [item.source.path for item in original_items]
        original_bytes = {
            item.source.path: Path(item.source.path).read_bytes()
            for item in original_items
        }
        original_identity = [
            (item.item_id, item.sequence, item.source.identity, item.source.signature)
            for item in original_items
        ]
        original_scan_generation = self.journal.data['scan_generation']
        head_hash = hashlib.sha256(original_bytes[first_source.path]).hexdigest()
        ready_path = self.root / 'child-ready'
        child_program = '''
import sys
from pathlib import Path

from uploader.watcher.queue import WatchQueueStore

journal_path = Path(sys.argv[1])
journal = WatchQueueStore(
    journal_path, sys.argv[2], Path(sys.argv[3]), False,
)
journal.restore()
head = journal.head()
if head is None:
    raise RuntimeError('The private FIFO head could not be restored.')
digest = sys.argv[5]
journal.update(head, state='dispatching', phase='upload', sha256=digest)
marked = WatchQueueStore.read_journal(journal_path)['items'][0]
if (marked['item_id'], marked['state'], marked['sha256']) != (
    head.item_id, 'dispatching', digest,
):
    raise RuntimeError('Write-ahead publication readback did not match.')
Path(sys.argv[4]).touch()
sys.stdin.buffer.read(1)
'''
        child = subprocess.Popen(
            [
                sys.executable, '-c', child_program, str(self.journal.path),
                self.journal.binding, str(self.folder), str(ready_path), head_hash,
            ],
            cwd=WINAPP_DIR, stdin=subprocess.PIPE, stdout=subprocess.DEVNULL,
            stderr=subprocess.PIPE, text=True,
        )
        child_stderr = ''
        ready = False
        try:
            deadline = time.monotonic() + QUEUE_CHILD_READY_TIMEOUT_SECONDS
            while (not ready_path.is_file() and child.poll() is None
                   and time.monotonic() < deadline):
                time.sleep(QUEUE_CHILD_POLL_INTERVAL_SECONDS)
            ready = ready_path.is_file() and child.poll() is None
        finally:
            if child.poll() is None:
                child.kill()
            try:
                child.wait(timeout=QUEUE_CHILD_REAP_TIMEOUT_SECONDS)
            except subprocess.TimeoutExpired:
                child.kill()
                child.wait(timeout=QUEUE_CHILD_REAP_TIMEOUT_SECONDS)
            if child.stderr is not None:
                child_stderr = child.stderr.read()
            for stream in (child.stdin, child.stdout, child.stderr):
                if stream is not None:
                    stream.close()
        self.assertTrue(
            ready,
            f'Child did not publish verified readiness; stderr={child_stderr!r}',
        )
        self.assertNotEqual(0, child.returncode)

        recovered = self.store()
        recovered.restore()
        self.assertEqual(original_scan_generation, recovered.data['scan_generation'])
        self.assertEqual(
            original_identity,
            [(item.item_id, item.sequence, item.source.identity, item.source.signature)
             for item in recovered.items()],
        )
        self.assertEqual(original_pending, recovered.data['pending'])
        self.assertEqual('uncertain', recovered.head().state)
        self.assertEqual('upload', recovered.head().phase)
        self.assertEqual(head_hash, recovered.head().sha256)
        self.assertEqual('observed', recovered.items()[1].state)
        self.assertEqual(
            original_bytes,
            {path: Path(path).read_bytes() for path in original_pending},
        )

    def test_finish_waits_for_last_writer_and_fresh_reconciliation(self) -> None:
        """Include pre-cutoff writers while excluding genuinely later screenshots.

        Returns:
            None: Completion requires both acknowledgement and a newer scan generation.
        """
        before = self.source('before.png', self.now - 1, b'partial')
        self.journal.finish(self.now)
        self.now += 1
        after = self.source('after.png', self.now)
        self.journal.reconcile([before, after])
        head = self.journal.head()
        self.assertEqual(before.path, head.source.path)
        self.assertEqual(1, len(self.journal.items()))
        self.assertFalse(self.journal.complete(0.0))
        self.journal.update(head, state='acknowledged', sha256='a' * 64)
        self.assertFalse(self.journal.complete(0.0))
        # Same wall time is intentional: scan generations close this race.
        self.journal.reconcile([before, after])
        self.assertTrue(self.journal.complete(0.0))
        self.assertTrue(self.journal.data['completed'])

    def test_stop_and_retain_survives_restore_until_explicit_resume(self) -> None:
        """Retain accepted work and cutoff while blocking automatic admission.

        Returns:
            None: Restore preserves stop and explicit resume preserves same queue.
        """
        source = self.source('retained.png', self.now)
        self.journal.reconcile([source])
        self.journal.stop_and_retain(self.now + 1)
        self.assertEqual(0, self.journal.reconcile([self.source('later.png', self.now + 2)]))
        recovered = self.store()
        recovered.restore()
        self.assertTrue(recovered.data['retained_stop'])
        self.assertEqual([source.path], recovered.data['pending'])
        retained_cutoff = recovered.data['cutoff']
        recovered.resume_retained()
        self.assertFalse(recovered.data['retained_stop'])
        self.assertEqual(retained_cutoff, recovered.data['cutoff'])
        self.assertEqual(source.path, recovered.head().source.path)

    def test_force_finish_is_durable_idempotent_and_retains_pending_evidence(self) -> None:
        """Seal a session without changing pending, acknowledged or source evidence.

        Returns:
            None: Restart preserves the first cutoff and does not replay pending work.
        """
        acknowledged_source = self.source('acknowledged.png', self.now)
        pending_source = self.source('pending.png', self.now + 1)
        self.journal.reconcile([acknowledged_source, pending_source])
        first = self.journal.items()[0]
        digest = hashlib.sha256(Path(first.source.path).read_bytes()).hexdigest()
        self.journal.update(first, state='acknowledged', sha256=digest,
                            disposition='uploaded')
        self.journal.finish(self.now + 2)
        pending = self.journal.head()
        assert pending is not None
        self.journal.update(pending, state='uncertain', sha256='b' * 64,
                            phase='upload', reason='Outcome unknown.')
        before_items = self.journal.items()
        before_pending = list(self.journal.data['pending'])

        self.journal.force_finish(self.now + 3)
        self.journal.force_finish(self.now + 4)

        self.assertTrue(self.journal.force_finished)
        self.assertEqual(self.now + 3, self.journal.force_finished_at)
        self.assertEqual(self.now + 2, self.journal.data['cutoff'])
        self.assertFalse(self.journal.data['completed'])
        self.assertEqual(before_pending, self.journal.data['pending'])
        self.assertEqual(before_items, self.journal.items())
        self.assertTrue(Path(acknowledged_source.path).exists())
        self.assertTrue(Path(pending_source.path).exists())
        self.assertEqual(1, sum(item.state == 'acknowledged'
                                for item in self.journal.items()))
        self.assertEqual(1, sum(item.state == 'uncertain'
                                for item in self.journal.items()))
        self.assertEqual(0, self.journal.reconcile([
            self.source('later.png', self.now + 5),
        ]))
        self.journal.finish(self.now + 5)
        self.assertFalse(self.journal.complete(0.0))

        recovered = self.store()
        recovered.restore()
        self.assertTrue(recovered.force_finished)
        self.assertEqual(self.now + 3, recovered.force_finished_at)
        self.assertEqual(before_pending, recovered.data['pending'])
        self.assertEqual('uncertain', recovered.head().state)
        self.assertTrue(Path(pending_source.path).exists())

    def test_interrupted_initial_scan_can_close_but_cannot_resume(self) -> None:
        """Keep the startup boundary mandatory for any upload resumption.

        Returns:
            None: A verified empty startup journal can be closed locally, and
                normal restore continues to reject its uncaptured boundary.
        """
        startup = WatchQueueStore(
            self.root / 'interrupted' / 'watch-drain.json', self.journal.binding,
            self.folder, False, clock=lambda: self.now,
        )
        startup.initialize(None)
        with self.assertRaisesRegex(ValueError, 'Original capture boundary'):
            startup.restore()
        startup.restore(for_close=True)
        startup.force_finish(self.now)
        self.assertTrue(startup.force_finished)
        self.assertEqual([], startup.items())
        with self.assertRaisesRegex(ValueError, 'Original capture boundary'):
            startup.restore()

    def test_force_finish_keeps_existing_cutoff_and_blocks_non_ack_transitions(self) -> None:
        """Preserve a prior boundary and reject old-session retry transitions.

        Returns:
            None: A stale retry cannot advance the permanently closed session.
        """
        source = self.source('retained.png', self.now)
        self.journal.reconcile([source])
        head = self.journal.head()
        assert head is not None
        dispatching = self.journal.update(
            head, state='dispatching', sha256='a' * 64,
        )
        self.journal.force_finish(self.now + 1)
        with self.assertRaises(ValueError):
            self.journal.update(dispatching, state='retry_wait',
                                reason='late timeout')
        self.assertEqual('dispatching', self.journal.head().state)
        self.assertEqual(self.now + 1, self.journal.data['cutoff'])
        self.assertTrue(Path(source.path).exists())
        restored = self.store()
        restored.restore()
        self.assertEqual('uncertain', restored.head().state)
        self.assertEqual(
            0, restored.reconcile([observe_watch_source(Path(source.path), self.now)]),
        )

    def test_force_finish_rejects_malformed_persisted_marker(self) -> None:
        """Require a strict boolean and matching timestamp in restored journals.

        Returns:
            None: Contradictory terminal markers cannot authorize session recovery.
        """
        row = json.loads(self.journal.path.read_text(encoding='utf-8'))
        row['force_finished'] = True
        row['force_finished_at'] = 0.0
        self.journal.path.write_text(json.dumps(row), encoding='utf-8')
        with self.assertRaises(ValueError):
            self.store().restore()

    def test_force_finish_preserves_an_already_completed_queue(self) -> None:
        """Keep genuine completion evidence instead of downgrading it to force state.

        Returns:
            None: Host cancellation after completion leaves the verified journal intact.
        """
        self.journal.finish(self.now)
        self.journal.reconcile([])
        self.assertTrue(self.journal.complete(0.0))
        before = self.journal.path.read_bytes()

        self.journal.force_finish(self.now + 2)

        self.assertEqual(before, self.journal.path.read_bytes())
        self.assertTrue(self.journal.data['completed'])
        self.assertFalse(self.journal.force_finished)

    def test_failed_persistence_never_reports_acceptance(self) -> None:
        """Retain the last confirmed journal when durable admission cannot be written.

        Returns:
            None: File-stage fsync and replace faults preserve the verified FIFO,
                clean staging files and permit one exact retry by a fresh owner.
        """
        previous = self.source('previous.png', self.now - 1, b'previous')
        self.journal.reconcile([previous])
        confirmed_head = self.journal.head()
        self.assertIsNotNone(confirmed_head)
        assert confirmed_head is not None
        self.assertEqual(1, confirmed_head.sequence)

        observed = self.source('a.png', self.now, b'fsync retry')
        before = self.journal.path.read_bytes()
        with mock.patch.object(
            state_store.os, 'fsync',
            side_effect=OSError(errno.ENOSPC, 'disk full'),
        ):
            with self.assertRaises(OSError):
                self.journal.reconcile([observed])
        confirmed_head = self.journal.head()
        self.assertIsNotNone(confirmed_head)
        assert confirmed_head is not None
        self.assertEqual(1, confirmed_head.sequence)
        self.assertEqual(1, len(self.journal.items()))
        self.assertEqual(before, self.journal.path.read_bytes())
        self.assertTrue(Path(observed.path).exists())
        self.assertEqual([], list(self.journal.path.parent.glob(
            self.journal.path.name + '.*.tmp',
        )))

        retry = self.store()
        retry.restore()
        retry.reconcile([previous, observed])
        self.assertEqual(2, len(retry.items()))
        self.assertEqual([1, 2], [item.sequence for item in retry.items()])
        self.assertEqual(observed.path, retry.items()[-1].source.path)

        replacement = self.source('replace-retry.png', self.now + 1, b'replace retry')
        before_replace_failure = retry.path.read_bytes()
        with mock.patch.object(
            Path, 'replace',
            side_effect=PermissionError(errno.EACCES, 'replacement is blocked'),
        ) as replace_failure:
            with self.assertRaises(PermissionError):
                retry.reconcile([previous, observed, replacement])
        replace_failure.assert_called_once()
        self.assertEqual(before_replace_failure, retry.path.read_bytes())
        self.assertEqual([1, 2], [item.sequence for item in retry.items()])
        self.assertTrue(Path(replacement.path).exists())
        self.assertEqual([], list(retry.path.parent.glob(
            retry.path.name + '.*.tmp',
        )))

        recovered = self.store()
        recovered.restore()
        recovered.reconcile([previous, observed, replacement])
        self.assertEqual([1, 2, 3], [item.sequence for item in recovered.items()])
        self.assertEqual(1, sum(
            item.source.path == replacement.path for item in recovered.items()
        ))

    def test_required_fsync_failure_refuses_publication(self) -> None:
        """Do not turn fsync failure into a successful accepted-work write.

        Returns:
            None: Existing evidence remains intact when synchronization is unavailable.
        """
        target = self.root / 'durable.json'
        state_store.atomic_write_json(target, {'state': 'original'}, require_sync=True)
        with mock.patch.object(state_store.os, 'fsync', side_effect=OSError('no space')):
            with self.assertRaises(OSError):
                state_store.atomic_write_json(target, {'state': 'new'}, require_sync=True)
        self.assertEqual({'state': 'original'}, json.loads(target.read_text()))

    def test_lost_readback_after_replace_keeps_call_unconfirmed(self) -> None:
        """Refuse to report admission when the replaced journal cannot be verified.

        Returns:
            None: The in-memory owner and caller retain the unconfirmed result,
                while a later owner can inspect the actual complete on-disk row.
        """
        observed = self.source('readback-unknown.png', self.now)
        baseline = WatchQueueStore.read_journal(self.journal.path)
        before = self.journal.path.read_bytes()
        mismatched_readback = dict(baseline)
        mismatched_readback['checkpoint'] = baseline['checkpoint'] + 1
        with mock.patch.object(
            WatchQueueStore, 'read_journal',
            side_effect=[baseline, mismatched_readback],
        ):
            with self.assertRaisesRegex(ValueError, 'could not be confirmed'):
                self.journal.reconcile([observed])
        self.assertIsNone(self.journal.head())
        self.assertTrue(Path(observed.path).exists())
        self.assertNotEqual(before, self.journal.path.read_bytes())
        persisted = WatchQueueStore.read_journal(self.journal.path)
        self.assertEqual(observed.path, persisted['items'][0]['source']['path'])
        self.assertEqual(1, persisted['items'][0]['sequence'])

    def test_transient_post_write_read_error_recovers_exact_queue_row(self) -> None:
        """Accept only an exact row confirmed by one retrying disk read.

        Returns:
            None: One transient post-replace read error is recovered from the
                exact durable row, preserving its generated identity and FIFO
                sequence in the live owner.
        """
        observed = self.source('readback-retry.png', self.now)
        original_read = WatchQueueStore.read_journal
        read_count = 0

        def transient_read(path: Path) -> dict[str, JsonValue]:
            """Fail one read after publication and then use the real reader.

            Args:
                path (Path): Exact journal path passed by its owner.
            Returns:
                dict[str, JsonValue]: Strictly decoded complete queue document.
            Raises:
                OSError: One injected transient readback error.
            """
            nonlocal read_count
            read_count += 1
            if read_count == 2:
                raise OSError('fixture transient readback failure')
            return original_read(path)

        with mock.patch.object(
            WatchQueueStore, 'read_journal', side_effect=transient_read,
        ):
            self.assertEqual(1, self.journal.reconcile([observed]))
        self.assertEqual(3, read_count)
        head = self.journal.head()
        self.assertIsNotNone(head)
        assert head is not None
        self.assertEqual(1, head.sequence)
        self.assertEqual(observed.path, head.source.path)
        self.assertEqual(observed.signature, head.source.signature)
        persisted = original_read(self.journal.path)
        self.assertEqual(self.journal.data, persisted)

    def test_failed_restore_cannot_authorize_empty_initialization(self) -> None:
        """Keep an unverified existing queue from becoming an empty baseline.

        Returns:
            None: A rejected binding leaves no committed baseline, and a later
                initialize attempt cannot replace the persisted accepted item.
        """
        source = self.source('invalid-binding.png', self.now)
        self.journal.reconcile([source])
        persisted = WatchQueueStore.read_journal(self.journal.path)
        item_id = persisted['items'][0]['item_id']
        persisted['binding'] = 'b' * 64
        self.journal.path.write_text(json.dumps(persisted), encoding='utf-8')
        unverified_bytes = self.journal.path.read_bytes()
        candidate = self.store()

        with self.assertRaisesRegex(ValueError, 'another target'):
            candidate.restore()
        with self.assertRaisesRegex(ValueError, 'snapshot is unavailable'):
            candidate.committed_snapshot()
        self.assertIsNone(candidate._disk_baseline)
        self.assertEqual({}, candidate.data)

        with self.assertRaisesRegex(ValueError, 'changed under another owner'):
            candidate.initialize([])
        self.assertEqual(unverified_bytes, self.journal.path.read_bytes())
        self.assertEqual(item_id, WatchQueueStore.read_journal(
            self.journal.path,
        )['items'][0]['item_id'])

    def test_read_only_normalization_keeps_literal_write_baseline(self) -> None:
        """Allow a later write from a verified normalized read-only projection.

        Returns:
            None: Interrupted dispatch displays as uncertain without changing
                disk, then a later transition compares against the exact literal
                dispatching row and publishes the uncertainty safely.
        """
        source = self.source('read-only-normalization.png', self.now)
        self.journal.reconcile([source])
        initial = self.journal.head()
        self.assertIsNotNone(initial)
        assert initial is not None
        self.journal.update(initial, state='dispatching', phase='upload')
        literal_row = WatchQueueStore.read_journal(self.journal.path)
        normalized = self.store()

        normalized.restore(read_only=True)
        projected = normalized.head()
        self.assertIsNotNone(projected)
        assert projected is not None
        self.assertEqual('uncertain', projected.state)
        self.assertEqual(
            'dispatching', literal_row['items'][0]['state'],
        )
        self.assertEqual(literal_row, normalized._disk_baseline)
        self.assertEqual('uncertain', normalized.committed_snapshot()[
            'items'
        ][0]['state'])
        self.assertEqual(literal_row, WatchQueueStore.read_journal(
            self.journal.path,
        ))

        updated = normalized.update(projected, reason='review marker')
        self.assertEqual('uncertain', updated.state)
        saved = WatchQueueStore.read_journal(self.journal.path)
        self.assertEqual('uncertain', saved['items'][0]['state'])
        self.assertEqual(updated.item_id, saved['items'][0]['item_id'])
        self.assertEqual(updated.sequence, saved['items'][0]['sequence'])

    def test_restore_pending_order_from_verified_capture_fifo(self) -> None:
        """Repair the saved pending order using the intact version-two FIFO.

        Returns:
            None: Read-only inspection preserves the damaged bytes and a
                replacement process restores the exact original saved Finish
                after interruption on either side of primary replacement.
        """
        captures = {'01.png': b'first original', '02.png': b'second original'}
        sources = [self.source(name, self.now, data) for name, data in captures.items()]
        self.journal.reconcile(sources)
        self.journal.finish(self.now)
        path = self.journal.path
        original_bytes = path.read_bytes()
        original = WatchQueueStore.read_journal(path)
        expected = [source.path for source in sources]
        self.assertEqual(expected, original['pending'])
        damaged = {**original, 'pending': list(reversed(expected))}
        canonical_damaged = state_store.encode_json_payload(damaged).encode('utf-8')
        damaged_bytes = b'\n  ' + canonical_damaged + b' \n'
        path.write_bytes(damaged_bytes)
        original_digest = hashlib.sha256(damaged_bytes).hexdigest()
        self.assertNotEqual(original_bytes, damaged_bytes)

        reader = self.store()
        reader.restore(read_only=True)
        self.assertEqual(original, reader.committed_snapshot())
        self.assertEqual(damaged, reader._disk_baseline)
        self.assertEqual(damaged_bytes, path.read_bytes())
        witness_path = path.with_name('.watch-drain-repair-witness')
        self.assertFalse(witness_path.exists())

        writer = self.store()
        with mock.patch.object(
            watcher_queue, 'atomic_write_bytes',
            side_effect=OSError('injected witness sync refusal'),
        ) as witness_write, mock.patch.object(
            watcher_queue, 'atomic_write_json', wraps=watcher_queue.atomic_write_json,
        ) as primary_write:
            with self.assertRaisesRegex(OSError, 'witness sync refusal'):
                writer.restore()
            witness_write.assert_called_once()
            primary_write.assert_not_called()
        self.assertEqual(damaged_bytes, path.read_bytes())
        self.assertEqual(original_digest, hashlib.sha256(path.read_bytes()).hexdigest())

        with mock.patch.object(
            watcher_queue, 'atomic_write_json',
            side_effect=OSError('injected primary publication refusal'),
        ):
            with self.assertRaisesRegex(OSError, 'primary publication refusal'):
                self.store().restore()
        self.assertEqual(damaged_bytes, path.read_bytes())
        self.assertEqual(damaged_bytes, witness_path.read_bytes())

        interrupted_writer = '''
import os
import sys
from pathlib import Path
from typing import NoReturn
from unittest.mock import patch

from uploader.models import JsonValue
from uploader.watcher import queue

journal = queue.WatchQueueStore(
    Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3]), False,
)
replace_primary = queue.atomic_write_json
boundary = sys.argv[4]
exit_status = int(sys.argv[5])


def interrupt_primary(
    path: Path, row: dict[str, JsonValue], *, require_sync: bool,
) -> NoReturn:
    """Stop the fixture child after witness or after primary replacement.

    Args:
        path (Path): Fixture's damaged queue document.
        row (dict[str, JsonValue]): Fully verified replacement queue.
        require_sync (bool): Whether the real publication requires file sync.
    Returns:
        NoReturn: Exits before the original repair receives its terminal result.
    """
    if boundary == 'after-primary':
        replace_primary(path, row, require_sync=require_sync)
    os._exit(exit_status)


with patch.object(queue, 'atomic_write_json', side_effect=interrupt_primary):
    journal.restore()
'''
        for boundary, retained_primary in (
            ('after-witness', damaged_bytes), ('after-primary', original_bytes),
        ):
            with self.subTest(boundary=boundary):
                path.write_bytes(damaged_bytes)
                witness_path.unlink()
                child = subprocess.run(
                    [sys.executable, '-c', interrupted_writer, str(path),
                     self.journal.binding, str(self.folder), boundary,
                     str(QUEUE_REPAIR_CHILD_INTERRUPTED)],
                    cwd=WINAPP_DIR, capture_output=True, text=True, check=False,
                    timeout=QUEUE_CHILD_READY_TIMEOUT_SECONDS,
                )
                self.assertEqual(
                    QUEUE_REPAIR_CHILD_INTERRUPTED, child.returncode, child.stderr,
                )
                self.assertEqual(retained_primary, path.read_bytes())
                self.assertEqual(damaged_bytes, witness_path.read_bytes())

                retry = self.store()
                retry.restore()
                self.assertEqual(original, retry.committed_snapshot())
                self.assertEqual(original_bytes, path.read_bytes())
                self.assertEqual(damaged_bytes, witness_path.read_bytes())
                for name, content in captures.items():
                    self.assertEqual(content, (self.folder / name).read_bytes())

    def test_read_only_pending_order_repair_witnesses_later_mutation(self) -> None:
        """Retain literal repair evidence until read-only state is published.

        Returns:
            None: A later queue mutation writes the exact original bytes to the
                witness before replacing the verified repaired projection.
        """
        sources = [self.source(name, self.now) for name in ('01.png', '02.png')]
        self.journal.reconcile(sources)
        path = self.journal.path
        original = WatchQueueStore.read_journal(path)
        damaged = {**original, 'pending': list(reversed(original['pending']))}
        literal_bytes = b'\n' + state_store.encode_json_payload(damaged).encode('utf-8')
        path.write_bytes(literal_bytes)

        reader = self.store()
        reader.restore(read_only=True)
        # A semantically identical reread must retain the actual bytes at
        # publication, while the cooperative owner protects the primary row.
        publication_bytes = b' ' + literal_bytes
        path.write_bytes(publication_bytes)
        head = reader.head()
        self.assertIsNotNone(head)
        assert head is not None
        reader.update(head, reason='review marker')

        witness_path = path.with_name('.watch-drain-repair-witness')
        self.assertEqual(publication_bytes, witness_path.read_bytes())
        saved = WatchQueueStore.read_journal(path)
        self.assertEqual(original['pending'], saved['pending'])
        self.assertEqual('review marker', saved['items'][0]['reason'])

    def test_restore_refuses_unproved_pending_order(self) -> None:
        """Reject corrupt membership or an unverified FIFO without writing.

        Returns:
            None: Malformed projections and broken order evidence remain intact.
        """
        first, second = [self.source(name, self.now) for name in ('01.png', '02.png')]
        self.journal.reconcile([first, second])
        path = self.journal.path
        original = WatchQueueStore.read_journal(path)
        candidates = {
            'missing': {**original, 'pending': [first.path]},
            'duplicate': {**original, 'pending': [first.path, first.path]},
            'malformed': {**original, 'pending': [first.path, {}]},
            'unverified': {
                **original, 'pending': [second.path, first.path], 'order_verified': False,
            },
            'broken_fifo': {
                **original, 'pending': [second.path, first.path],
                'items': list(reversed(original['items'])),
            },
        }
        for variant, damaged in candidates.items():
            with self.subTest(variant=variant):
                state_store.atomic_write_json(path, damaged, require_sync=True)
                damaged_bytes = path.read_bytes()
                reader = self.store()
                with self.assertRaisesRegex(ValueError, 'Capture (sequence|order)'):
                    reader.restore()
                self.assertIsNone(reader._disk_baseline)
                self.assertEqual(damaged_bytes, path.read_bytes())

        # A previous repair witness is diagnostic. Its presence does not
        # authorize replay or replacement of a newly unreadable primary.
        witness = path.with_name(watcher_queue.WATCH_QUEUE_REPAIR_WITNESS_NAME)
        state_store.atomic_write_json(witness, original, require_sync=True)
        for damaged_bytes in (b'{"schema_version": 2, "items": [', b'{"extra": NaN}'):
            path.write_bytes(damaged_bytes)
            reader = self.store()
            with self.assertRaises(ValueError):
                reader.restore()
            self.assertIsNone(reader._disk_baseline)
            self.assertEqual(damaged_bytes, path.read_bytes())
            self.assertTrue(witness.is_file())

    def test_journal_read_refuses_offline_link_and_replaced_handle(self) -> None:
        """Protect literal accepted work when its physical file cannot be verified.

        Returns:
            None: Offline data does not trigger a file open, a hardlink keeps
                its evidence, and a mismatched handle cannot supply a queue.
        """
        source = self.source('physical-owner.png', self.now)
        self.journal.reconcile([source])
        path = self.journal.path
        original = path.read_bytes()
        with (
            mock.patch.object(Path, 'lstat', autospec=True, side_effect=[
                path.parent.lstat(),
                SimpleNamespace(st_file_attributes=stat.FILE_ATTRIBUTE_OFFLINE),
            ]),
            mock.patch.object(watcher_queue.os, 'open') as open_file,
        ):
            with self.assertRaisesRegex(OSError, 'offline'):
                WatchQueueStore.read_journal(path)
            open_file.assert_not_called()

        alias = path.with_name('linked-fixture.json')
        alias.hardlink_to(path)
        try:
            with self.assertRaisesRegex(OSError, 'identity is unsafe'):
                self.store().restore()
            self.assertEqual(original, alias.read_bytes())
        finally:
            alias.unlink()

        replacement = path.with_name('other-fixture.json')
        replacement.write_bytes(original)
        with replacement.open('rb') as other:
            other_identity = os.fstat(other.fileno())
        with mock.patch.object(watcher_queue.os, 'fstat', return_value=other_identity):
            with self.assertRaisesRegex(OSError, 'changed while opening'):
                WatchQueueStore.read_journal(path)
        self.assertEqual(original, path.read_bytes())
        self.assertEqual(b'image', Path(source.path).read_bytes())

    def test_projection_repair_recovers_after_disk_full_and_replace_denial(self) -> None:
        """Retry the same exact saved order after witness and primary write faults.

        Returns:
            None: The original bytes, target, retry deadline and frozen FIFO
                survive both refusals and a fresh owner repairs the same queue.
        """
        first = self.source('01.png', self.now, b'first original')
        second = self.source('02.png', self.now, b'second original')
        self.journal.reconcile([first, second])
        head = self.journal.head()
        assert head is not None
        # A concrete retry deadline must survive the storage fault unchanged.
        self.journal.defer(head, 'Scheduled retry', 'inventory', 429, 60)
        self.journal.finish(self.now)
        path = self.journal.path
        original = WatchQueueStore.read_journal(path)
        damaged = {**original, 'pending': [second.path, first.path]}
        state_store.atomic_write_json(path, damaged, require_sync=True)
        literal = path.read_bytes()
        witness = path.with_name(watcher_queue.WATCH_QUEUE_REPAIR_WITNESS_NAME)

        with mock.patch.object(state_store.os, 'fsync', side_effect=OSError(errno.ENOSPC, 'full')):
            with self.assertRaises(OSError) as full:
                self.store().restore()
        self.assertEqual(errno.ENOSPC, full.exception.errno)
        self.assertEqual(literal, path.read_bytes())
        self.assertFalse(witness.exists())

        replace_file = Path.replace

        def refuse_primary_replace(staged: Path, destination: Path) -> Path:
            """Deny only primary publication after the witness is on disk.

            Args:
                staged (Path): Complete synced temporary publication.
                destination (Path): Exact primary or repair witness destination.
            Returns:
                Path: Published witness path when replacement is authorized.
            Raises:
                PermissionError: The primary still has a sharing denial.
            """
            if destination == path:
                raise PermissionError(errno.EACCES, 'primary unavailable')
            return replace_file(staged, destination)

        with mock.patch.object(Path, 'replace', autospec=True, side_effect=refuse_primary_replace):
            with self.assertRaises(PermissionError):
                self.store().restore()
        self.assertEqual(literal, path.read_bytes())
        self.assertEqual(literal, witness.read_bytes())
        self.assertEqual([], list(path.parent.glob('*.tmp')))

        recovered = self.store()
        recovered.restore()
        self.assertEqual(original, WatchQueueStore.read_journal(path))
        self.assertEqual(literal, witness.read_bytes())
        self.assertEqual([b'first original', b'second original'], [
            Path(first.path).read_bytes(), Path(second.path).read_bytes(),
        ])

    def test_stale_owner_cannot_overwrite_finish(self) -> None:
        """Refuse an old Force preparation after another owner saved Finish.

        Returns:
            None: The first Finish cutoff survives a stale complete-file publication.
        """
        stale = self.store()
        stale.restore()
        self.journal.finish(self.now)
        with self.assertRaises(ValueError):
            stale.reconcile([self.source('a.png', self.now - 1)])
        self.assertEqual(self.now, json.loads(self.journal.path.read_text())['cutoff'])

    def test_retry_and_finish_survive_restart_without_losing_outage_arrivals(self) -> None:
        """Restore a sleeping head's deadline and append new arrivals to the same queue.

        Returns:
            None: Finish, retry metadata and immutable A/B positions survive recovery.
        """
        original = self.source('a.png', self.now - 1)
        self.journal.reconcile([original])
        head = self.journal.head()
        waiting = self.journal.defer(head, 'Rate limit', 'inventory', 429, 60)
        self.journal.finish(self.now)
        self.now += 1  # Structural restart before the known server deadline.
        recovered = self.store()
        recovered.restore()
        later_discovered = self.source('b.png', self.now - 2)
        recovered.reconcile([later_discovered, original])
        self.assertEqual(waiting.next_retry_at, recovered.head().next_retry_at)
        self.assertEqual(waiting.item_id, recovered.head().item_id)
        self.assertEqual('retry_wait', recovered.head().state)
        self.assertEqual(2, len(recovered.items()))
        self.assertEqual(0, recovered.reconcile([later_discovered, original]))
        self.assertFalse(recovered.complete(0.0))

    def test_repeated_limits_keep_intent_and_bound_only_attempt_frequency(self) -> None:
        """Never turn repeated temporary refusals into a terminal photograph failure.

        Returns:
            None: Retry count grows while the same oldest source remains durable.
        """
        self.journal.reconcile([self.source('a.png', self.now)])
        original = self.journal.head()
        # Structural sequence passes the exponential cap, not a runtime retry limit.
        for _ in range(10):
            waiting = self.journal.defer(self.journal.head(), 'Offline', 'inventory')
            self.assertLessEqual(waiting.next_retry_at - self.now, 300)
            self.now = waiting.next_retry_at
        recovered = self.store()
        recovered.restore()
        self.assertEqual('retry_wait', recovered.head().state)
        self.assertEqual(original.item_id, recovered.head().item_id)
        self.assertEqual(10, recovered.head().attempts)

    def test_concurrent_refresh_preserves_identity(self) -> None:
        """Coalesce repeated scan results without duplicate items or renumbering.

        Returns:
            None: Concurrent automatic/manual reconciliation admits one generation.
        """
        observed = self.source('a.png', self.now)
        workers = [threading.Thread(target=self.journal.reconcile, args=([observed],))
                   for _ in range(2)]  # Structural automatic/manual race pair.
        for worker in workers:
            worker.start()
        for worker in workers:
            worker.join(QUEUE_FIXTURE_JOIN_SECONDS)
            self.assertFalse(worker.is_alive())
        self.assertEqual(1, len(self.journal.items()))
        self.assertEqual(1, self.journal.head().sequence)

    def test_legacy_zero_cutoff_stays_open_and_unknown_order_blocks(self) -> None:
        """Never reinterpret the old error checkpoint as an explicit Finish.

        Returns:
            None: A legacy multi-path queue is retained with unverified order.
        """
        sources = [self.source('a.png', 1.0), self.source('b.png', 2.0)]
        row = {
            'schema_version': 1, 'folder': str(self.folder), 'recursive': False,
            'initial': [], 'pending': [item.path for item in sources],
            'initial_captured': True, 'frozen': False, 'cutoff': 0.0,
            'checkpoint': self.now, 'error': 'Temporary failure',
        }
        self.journal.path.write_text(json.dumps(row), encoding='utf-8')
        recovered = self.store()
        recovered.restore()
        self.assertEqual(0.0, recovered.data['cutoff'])
        self.assertIs(recovered.data['order_verified'], False)
        self.assertIn('no provable FIFO order', recovered.data['error'])
        self.assertEqual([item.path for item in sources], recovered.data['pending'])

    def test_late_older_source_appends_after_existing_acknowledgement(self) -> None:
        """Expose the observable chronology boundary without rewriting past transfers.

        Returns:
            None: A late older file gets a new sequence after the completed item.
        """
        self.journal.reconcile([self.source('newer.png', 20.0)])
        first = self.journal.head()
        self.journal.update(first, state='acknowledged', sha256='a' * 64)
        self.journal.reconcile([self.source('older.png', 10.0)])
        self.assertEqual(2, self.journal.head().sequence)
        self.assertEqual(first.item_id, self.journal.items()[0].item_id)

    def test_target_and_scope_mismatch_preserve_original_bytes(self) -> None:
        """Refuse recovery under a different destination or approval scope.

        Returns:
            None: Invalid owners cannot rewrite or reset the original journal.
        """
        before = hashlib.sha256(self.journal.path.read_bytes()).hexdigest()
        with self.assertRaises(ValueError):
            self.store('b' * 64).restore()
        changed = self.store()
        changed.scope = 'another:scope'
        with self.assertRaises(ValueError):
            changed.restore()
        self.assertEqual(before, hashlib.sha256(self.journal.path.read_bytes()).hexdigest())

    @unittest.skipUnless(os.name == 'nt', 'Requires native Windows path spelling.')
    def test_windows_separator_compatibility_preserves_queue_boundaries(self) -> None:
        """Restore both journal versions with only their folder slashes changed.

        Returns:
            None: Source identity and order survive; unrelated boundaries are
                rejected without rewriting the original persisted bytes.
        """
        source = self.source('pending.png', 1.0)
        self.journal.reconcile([source])
        original_items = self.journal.items()
        version_two = json.loads(self.journal.path.read_text(encoding='utf-8'))
        version_one = {
            'schema_version': 1, 'folder': str(self.folder), 'recursive': False,
            'initial': [], 'pending': [source.path], 'initial_captured': True,
            'frozen': False, 'cutoff': 0.0, 'checkpoint': self.now, 'error': '',
        }
        for version, original in ((1, version_one), (2, version_two)):
            with self.subTest(version=version, boundary='slash spelling'):
                row = dict(original)
                row['folder'] = str(self.folder).replace('\\', '/')
                self.journal.path.write_text(json.dumps(row), encoding='utf-8')
                recovered = self.store()
                recovered.restore()
                self.assertEqual([source.path], recovered.data['pending'])
                self.assertEqual(0.0, recovered.data['cutoff'])
                self.assertTrue(recovered.data['order_verified'])
                if version == 2:
                    self.assertEqual(
                        [(item.item_id, item.sequence, item.source.path)
                         for item in original_items],
                        [(item.item_id, item.sequence, item.source.path)
                         for item in recovered.items()],
                    )
                    self.assertEqual(row['folder'], recovered.data['folder'])
                else:
                    self.assertEqual(source.path, recovered.items()[0].source.path)
                    self.assertEqual(1, recovered.items()[0].sequence)

            cases = [
                ('different folder', 'folder', str(self.root / 'other')),
                ('parent alias', 'folder', str(self.folder / '..' / self.folder.name)),
                ('different case', 'folder', str(self.folder).swapcase()),
                ('missing folder', 'folder', None),
                ('binding', 'binding', 'b' * 64),
                ('recursion', 'recursive', True),
            ]
            if version == 2:
                cases.extend((
                    ('scope', 'scope', 'other:scope'),
                    ('session', 'session_id', 'different-session'),
                ))
            for name, field, value in cases:
                with self.subTest(version=version, boundary=name):
                    row = dict(original)
                    row['folder'] = str(self.folder).replace('\\', '/')
                    row[field] = value
                    encoded = json.dumps(row).encode('utf-8')
                    self.journal.path.write_bytes(encoded)
                    with self.assertRaises(ValueError):
                        self.store().restore()
                    self.assertEqual(encoded, self.journal.path.read_bytes())

    @unittest.skipIf(os.name == 'nt', 'Requires native POSIX path spelling.')
    def test_posix_backslash_remains_a_distinct_folder_character(self) -> None:
        """Keep a backslash distinct from a POSIX directory separator.

        Returns:
            None: A changed lexical folder is rejected without rewriting it.
        """
        row = json.loads(self.journal.path.read_text(encoding='utf-8'))
        row['folder'] = str(self.folder).replace('/', '\\')
        encoded = json.dumps(row).encode('utf-8')
        self.journal.path.write_bytes(encoded)
        with self.assertRaises(ValueError):
            self.store().restore()
        self.assertEqual(encoded, self.journal.path.read_bytes())
