# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_ui_layout_writer.py
# Module Type: Desktop layout persistence tests
# Purpose: Verify asynchronous layout coalescing, failures and handoff sealing.
# Responsibilities:
#   - Keep layout publication off toolkit callbacks and coalesce pending states.
#   - Verify failed optional writes remain visible to the flush probe.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise toolkit-neutral layout persistence with temporary profile paths."""

from pathlib import Path
import tempfile
import threading
import unittest
from unittest import mock

from uploader.ui_layout import AsyncLayoutWriter, ViewLayoutState

# Purpose: Bound event coordination in the portable layout writer fixtures.
# Type: float. Units: seconds. Scope: one asynchronous layout test.
# Consumers: AsyncLayoutWriterTests. Rationale: A timeout fails deadlocks
# without adding wall-clock sleeps to the scheduling assertions.
LAYOUT_FIXTURE_WAIT_SECONDS = 3.0


class AsyncLayoutWriterTests(unittest.TestCase):
    """Keep optional layout writes ordered and failure-observable."""

    def setUp(self) -> None:
        """Create a temporary profile and deterministic writer barriers.

        Returns:
            None: No persistent user profile or toolkit is used.
        """
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.path = Path(self.temporary.name) / "ui-state.json"
        self.started = threading.Event()
        self.release = threading.Event()
        self.published: list[ViewLayoutState] = []
        self.publish_events: list[tuple[str, int]] = []
        self.fail_next_publish = False
        self.writer: AsyncLayoutWriter | None = None
        self.writers: list[AsyncLayoutWriter] = []

    def tearDown(self) -> None:
        """Seal the test writer and release any blocked publication.

        Returns:
            None: Fixture workers can leave without waiting on the test process.
        """
        self.release.set()
        for writer in self.writers:
            owner = writer._thread
            writer.seal()
            if owner is not None:
                owner.join(LAYOUT_FIXTURE_WAIT_SECONDS)
                self.assertFalse(owner.is_alive())

    def _state(self, width: int) -> ViewLayoutState:
        """Build one valid layout snapshot with a distinguishable width.

        Args:
            width (int): Normal client width in logical pixels.
        Returns:
            ViewLayoutState: Compact valid snapshot for the temporary fixture.
        """
        return ViewLayoutState(width, 580, 0, 0, "normal", 210, 250)

    def _blocked_publish(self, _path: Path, state: ViewLayoutState) -> None:
        """Hold the first physical publication while newer states coalesce.

        Args:
            _path (Path): Temporary layout destination, unused by this barrier.
            state (ViewLayoutState): Snapshot being published.
        Returns:
            None: Records the sample after the test releases its barrier.
        """
        self.started.set()
        if not self.release.wait(LAYOUT_FIXTURE_WAIT_SECONDS):
            raise TimeoutError("Layout publication fixture was not released.")
        self.published.append(state)
        self.publish_events.append(("old", state.width))

    def _successor_publish(self, _path: Path, state: ViewLayoutState) -> None:
        """Record the successor's publication after it obtains the profile lease.

        Args:
            _path (Path): Temporary layout destination, unused by this fixture.
            state (ViewLayoutState): Successor-owned snapshot.
        Returns:
            None: Records the exact post-handoff publisher and state.
        """
        self.publish_events.append(("successor", state.width))

    def _recovering_publish(self, _path: Path, state: ViewLayoutState) -> None:
        """Fail once, then retain the next successfully published sample.

        Args:
            _path (Path): Temporary layout destination, unused by this fixture.
            state (ViewLayoutState): Snapshot whose publication was admitted.
        Returns:
            None: Simulates one unavailable write followed by recovery.
        Raises:
            OSError: The configured first publication fails locally.
        """
        if self.fail_next_publish:
            self.fail_next_publish = False
            raise OSError("Synthetic first layout write failure.")
        self.published.append(state)

    def test_pending_layout_samples_coalesce_to_latest_state(self) -> None:
        """Publish the active sample and newest pending sample only.

        Returns:
            None: Intermediate pending geometry is replaced while a writer is
                held, and flush observes the newest completed generation.
        """
        self.writer = AsyncLayoutWriter(self.path, self._blocked_publish)
        self.writers.append(self.writer)
        first = self.writer.submit(self._state(900))
        self.assertTrue(self.started.wait(LAYOUT_FIXTURE_WAIT_SECONDS))
        self.writer.submit(self._state(1000))
        newest = self.writer.submit(self._state(1100))
        self.release.set()

        self.assertTrue(self.writer.flush(newest, LAYOUT_FIXTURE_WAIT_SECONDS))
        self.assertTrue(self.writer.poll(newest))
        self.assertEqual([900, 1100], [state.width for state in self.published])
        self.assertLess(first, newest)

    def test_failure_is_reported_and_a_later_sample_can_recover(self) -> None:
        """Keep a failed flush false while allowing a later successful save.

        Returns:
            None: An optional failed publication does not poison later geometry.
        """
        self.fail_next_publish = True
        self.writer = AsyncLayoutWriter(self.path, self._recovering_publish)
        self.writers.append(self.writer)
        failed = self.writer.submit(self._state(900))
        self.assertFalse(self.writer.flush(failed, LAYOUT_FIXTURE_WAIT_SECONDS))

        recovered = self.writer.submit(self._state(1000))
        self.assertTrue(self.writer.flush(recovered, LAYOUT_FIXTURE_WAIT_SECONDS))
        self.assertEqual([1000], [state.width for state in self.published])

    def test_start_refusal_can_be_recovered_by_the_next_sample(self) -> None:
        """Clear a never-started thread owner after Thread.start refuses.

        Returns:
            None: The refused generation is observable as failed, and a later
                submission creates a fresh worker and commits normally.
        """
        self.writer = AsyncLayoutWriter(self.path)
        self.writers.append(self.writer)
        with mock.patch.object(
                threading.Thread, "start",
                side_effect=RuntimeError("Synthetic thread start refusal.")):
            with self.assertRaises(RuntimeError):
                self.writer.submit(self._state(900))
        self.assertFalse(self.writer.poll(1))

        recovered = self.writer.submit(self._state(1000))
        self.assertTrue(self.writer.flush(recovered, LAYOUT_FIXTURE_WAIT_SECONDS))
        self.assertTrue(self.writer.poll(recovered))

    def test_successor_publication_follows_sealed_old_active_lease(self) -> None:
        """Discard old queued geometry and let only the successor publish next.

        Returns:
            None: The old in-lease write can finish first, but its queued sample
                is discarded and the successor commits afterward under the same
                cross-process lock.
        """
        old_writer = AsyncLayoutWriter(self.path, self._blocked_publish)
        successor_writer = AsyncLayoutWriter(self.path, self._successor_publish)
        self.writers.extend((old_writer, successor_writer))
        old_active = old_writer.submit(self._state(900))
        self.assertTrue(self.started.wait(LAYOUT_FIXTURE_WAIT_SECONDS))
        old_queued = old_writer.submit(self._state(1000))
        successor_generation = successor_writer.submit(self._state(1200))
        self.assertIsNone(successor_writer.poll(successor_generation))

        old_writer.seal()
        self.assertFalse(old_writer.poll(old_queued))
        self.release.set()

        self.assertTrue(successor_writer.flush(
            successor_generation, LAYOUT_FIXTURE_WAIT_SECONDS,
        ))
        self.assertEqual(
            [("old", 900), ("successor", 1200)], self.publish_events,
        )
        self.assertTrue(old_active < old_queued)
        self.assertTrue(successor_writer.poll(successor_generation))
