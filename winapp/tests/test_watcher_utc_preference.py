# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_utc_preference.py
# Module Type: WinApp Regression Fixture
# Purpose: Protect immediate UTC preference changes and bounded persistence retries.
# Responsibilities:
#   - Verify legacy, persisted and invalid-sidecar startup behavior.
#   - Verify async coalescing, latest-intent ordering and reset semantics.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import os
import tempfile
import threading
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

from uploader.models import JsonValue
from uploader.watcher import utc_preference


# Purpose: Bound fixture waits for daemon writer completion.
# Type: float. Units: seconds. Scope: one deterministic core fixture.
# Consumers: UtcPreferenceTests._join_writer.
# Rationale: Writers are event-gated and should finish immediately after release.
WRITER_JOIN_TIMEOUT_SECONDS = 2.0


class UtcPreferenceTests(unittest.TestCase):
    """Check shared UTC preference ownership without Tk or Qt dependencies."""

    def setUp(self) -> None:
        """Create an isolated workspace and diagnostic collector.

        Returns:
            None: Each test receives private sidecar storage.
        """
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        environment = mock.patch.dict(os.environ)
        environment.start()
        self.addCleanup(environment.stop)
        self.events: list[tuple[str, str]] = []

    def _emit(self, level: str, message: str) -> None:
        """Collect fixed diagnostic events for assertions.

        Args:
            level (str): Event severity emitted by the preference owner.
            message (str): Safe fixed diagnostic without local path details.
        Returns:
            None: Appends one observed event.
        """
        self.events.append((level, message))

    def _join_writer(self, preference: utc_preference.UtcPreference) -> None:
        """Wait for the current asynchronous write to reach a terminal state.

        Args:
            preference (UtcPreference): Owner whose daemon writer is observed.
        Returns:
            None: The writer has stopped within the fixture deadline.
        """
        writer = preference._writer
        if writer is not None:
            writer.join(WRITER_JOIN_TIMEOUT_SECONDS)
            self.assertFalse(writer.is_alive(), 'Preference writer did not finish.')

    def test_legacy_value_is_used_only_without_a_sidecar(self) -> None:
        """Use legacy opt-in for first run and persisted choice after restart.

        Returns:
            None: Both startup precedence cases are asserted.
        """
        first = utc_preference.UtcPreference(self.root, True, self._emit)
        self.assertTrue(first.enabled)
        self.assertFalse(first.pending)

        first.set_enabled(False)
        first.poll()
        self._join_writer(first)

        restarted = utc_preference.UtcPreference(self.root, True, self._emit)
        self.assertFalse(restarted.enabled)

    def test_invalid_existing_sidecar_fails_closed(self) -> None:
        """Refuse malformed existing state instead of restoring legacy ON.

        Returns:
            None: Runtime remains OFF and one safe warning is emitted.
        """
        (self.root / utc_preference.UTC_PREFERENCE_FILE).write_bytes(b'{"enabled":true}')
        with mock.patch.dict(os.environ):
            preference = utc_preference.UtcPreference(
                self.root, True, self._emit,
            )

            self.assertFalse(preference.enabled)
            self.assertTrue(preference.pending)
            self.assertEqual(1, len(self.events))
            self.assertNotIn(str(self.root), self.events[0][1])

    def test_changes_are_immediate_and_latest_intent_wins(self) -> None:
        """Ignore an older failed save after a newer UI intent arrives.

        Returns:
            None: The latest ON value is the confirmed persisted choice.
        """
        entered = threading.Event()
        release = threading.Event()
        writes: list[bool] = []

        def delayed_write(root: Path, enabled: bool) -> None:
            """Hold the first save so a newer UI intent can arrive.

            Args:
                root (Path): Preference workspace supplied by the owner.
                enabled (bool): Exact intent selected for this write.
            Returns:
                None: Records the intent after the test releases the writer.
            """
            entered.set()
            release.wait(WRITER_JOIN_TIMEOUT_SECONDS)
            writes.append(enabled)
            if not enabled:
                raise OSError('fixture write refusal')

        preference = utc_preference.UtcPreference(self.root, True, self._emit)
        preference.set_enabled(False)
        self.assertFalse(preference.enabled)
        with mock.patch.object(utc_preference, '_write_preference', delayed_write):
            preference.poll()
            self.assertTrue(entered.wait(WRITER_JOIN_TIMEOUT_SECONDS))
            self.assertIn(
                'runtime=off persistence=writing writer=active',
                preference.support_snapshot(),
            )
            preference.set_enabled(True)
            self.assertTrue(preference.enabled)
            release.set()
            self._join_writer(preference)

        self.assertEqual([False, True], writes)
        self.assertFalse(preference.pending)
        self.assertEqual(
            'UTC preference: runtime=on persistence=settled writer=idle',
            preference.support_snapshot(),
        )
        self.assertEqual([], self.events)

    def test_reset_queues_off_but_explicit_later_on_can_supersede(self) -> None:
        """Treat reset as an OFF intent that remains overridable afterward.

        Returns:
            None: Runtime and durable state follow the latest explicit intent.
        """
        preference = utc_preference.UtcPreference(self.root, True, self._emit)
        preference.reset()
        self.assertFalse(preference.enabled)
        preference.set_enabled(True)
        self.assertTrue(preference.enabled)
        preference.poll()
        self._join_writer(preference)

        self.assertTrue(
            utc_preference._read_preference(self.root),
        )

    def test_inherited_matching_off_marker_survives_failed_storage(self) -> None:
        """Carry a same-workspace OFF through restart when the sidecar is absent.

        Returns:
            None: Matching marker forces OFF and remains pending for persistence.
        """
        digest = utc_preference.WatcherContinuation.profile_digest(self.root)
        with mock.patch.dict(os.environ, {
            utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY: digest,
        }):
            preference = utc_preference.UtcPreference(
                self.root, True, self._emit,
            )
            self.assertFalse(preference.enabled)
            self.assertTrue(preference.pending_off)
            self.assertEqual(
                digest,
                os.environ[utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY],
            )

    def test_mismatched_marker_is_ignored_and_preserved(self) -> None:
        """Ignore a restart marker belonging to another lexical workspace.

        Returns:
            None: Legacy choice applies and the unrelated marker remains intact.
        """
        other_digest = 'f' * 64
        with mock.patch.dict(os.environ, {
            utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY: other_digest,
        }):
            preference = utc_preference.UtcPreference(
                self.root, True, self._emit,
            )
            self.assertTrue(preference.enabled)
            self.assertFalse(preference.pending_off)
            self.assertEqual(
                other_digest,
                os.environ[utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY],
            )

    def test_confirmed_off_clears_only_matching_restart_marker(self) -> None:
        """Clear the safety marker after exact durable OFF readback.

        Returns:
            None: Persisted OFF is confirmed and the matching marker is removed.
        """
        digest = utc_preference.WatcherContinuation.profile_digest(self.root)
        with mock.patch.dict(os.environ, {
            utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY: digest,
        }):
            preference = utc_preference.UtcPreference(
                self.root, True, self._emit,
            )
            preference.poll()
            self._join_writer(preference)
            self.assertFalse(preference.pending_off)
            self.assertNotIn(
                utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY, os.environ,
            )

    def test_unknown_stale_on_repairs_off_and_passively_recovers(self) -> None:
        """Keep inherited OFF pending through write failure then confirm repair.

        Returns:
            None: Stale persisted ON is replaced and the restart marker is cleared.
        """
        utc_preference._write_preference(self.root, True)
        digest = utc_preference.WatcherContinuation.profile_digest(self.root)
        actual_writer = utc_preference.atomic_write_json
        attempts = 0
        clock = SimpleNamespace(monotonic=mock.Mock(return_value=0.0))

        def fail_once(
            path: Path, payload: dict[str, JsonValue], *,
            require_sync: bool = False, max_bytes: int | None = None,
        ) -> None:
            """Refuse the initial repair and pass the passive retry through.

            Args:
                path (Path): Exact local UTC preference file.
                payload (dict[str, JsonValue]): Schema version and UTC boolean.
                require_sync (bool): Whether the atomic writer must sync.
                max_bytes (int | None): Expected maximum encoded size, if set.
            Returns:
                None: Delegates after the one injected failure.
            """
            nonlocal attempts
            attempts += 1
            if attempts == 1:
                raise OSError('fixture storage refusal')
            actual_writer(
                path, payload, require_sync=require_sync, max_bytes=max_bytes,
            )

        with (
            mock.patch.dict(os.environ, {
                utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY: digest,
            }),
            mock.patch.object(
                utc_preference, 'atomic_write_json', side_effect=fail_once,
            ),
            mock.patch.object(utc_preference, 'time', clock),
        ):
            preference = utc_preference.UtcPreference(
                self.root, True, self._emit,
            )
            self.assertFalse(preference.enabled)
            self.assertTrue(preference.pending)
            preference.poll()
            self._join_writer(preference)
            self.assertTrue(utc_preference._read_preference(self.root))
            self.assertTrue(preference.pending)
            self.assertEqual(
                'UTC preference: runtime=off persistence=retry_wait writer=idle '
                'intent_age_seconds=0.0 reason=write_unconfirmed '
                f'retry_in_seconds={utc_preference.UTC_PREFERENCE_RETRY_SECONDS:.1f}',
                preference.support_snapshot(),
            )
            self.assertEqual(
                digest,
                os.environ[utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY],
            )

            preference.poll()
            self.assertEqual(1, attempts)
            clock.monotonic.return_value += utc_preference.UTC_PREFERENCE_RETRY_SECONDS
            preference.poll()
            self._join_writer(preference)
            self.assertFalse(utc_preference._read_preference(self.root))
            self.assertFalse(preference.pending)
            self.assertEqual(
                'UTC preference: runtime=off persistence=settled writer=idle',
                preference.support_snapshot(),
            )
            self.assertNotIn(
                utc_preference.UTC_PENDING_OFF_ENVIRONMENT_KEY, os.environ,
            )
        self.assertEqual(2, attempts)
        self.assertEqual(1, len(self.events))

    def test_refused_writer_start_does_not_escape_poll(self) -> None:
        """Retain pending intent when the runtime refuses a daemon thread.

        Returns:
            None: A later poll starts the writer and confirms the value.
        """
        preference = utc_preference.UtcPreference(self.root, True, self._emit)
        preference.set_enabled(False)
        actual_start = threading.Thread.start
        starts = 0

        def refuse_once(thread: threading.Thread) -> None:
            """Refuse one start, then delegate to the native implementation.

            Args:
                thread (threading.Thread): Writer selected by the preference owner.
            Returns:
                None: Starts the thread after the injected refusal.
            """
            nonlocal starts
            starts += 1
            if starts == 1:
                raise RuntimeError('fixture thread refusal')
            actual_start(thread)

        with (
            mock.patch.object(threading.Thread, 'start', new=refuse_once),
            mock.patch.object(
                utc_preference, 'UTC_PREFERENCE_RETRY_SECONDS', 0.0,
            ),
        ):
            preference.poll()
            self.assertTrue(preference.pending)
            preference.poll()
            self._join_writer(preference)

        self.assertFalse(preference.pending)
        self.assertFalse(utc_preference._read_preference(self.root))

    def test_start_error_after_target_entry_keeps_the_live_writer(self) -> None:
        """Retain a writer whose start call errors after its target begins.

        Returns:
            None: No second writer starts while the entered owner is active.
        """
        preference = utc_preference.UtcPreference(self.root, True, self._emit)
        preference.set_enabled(False)
        target_entered = threading.Event()
        write_entered = threading.Event()
        release_write = threading.Event()
        actual_start = threading.Thread.start
        actual_target = preference._write_latest
        write_count = 0

        def delayed_target(
            generation: int, entered: threading.Event,
        ) -> None:
            """Signal actual target entry before delegating to the core writer.

            Args:
                generation (int): Owner generation selected by the preference.
                entered (threading.Event): Core target entry handshake.
            Returns:
                None: Delegates to the original owner loop.
            """
            target_entered.set()
            actual_target(generation, entered)

        def blocked_write(root: Path, enabled: bool) -> None:
            """Hold the admitted writer until the test checks ownership.

            Args:
                root (Path): Preference workspace supplied by the owner.
                enabled (bool): Exact current intent selected for persistence.
            Returns:
                None: Completes after the fixture releases the write.
            """
            nonlocal write_count
            write_count += 1
            write_entered.set()
            release_write.wait(WRITER_JOIN_TIMEOUT_SECONDS)

        def raise_after_start(thread: threading.Thread) -> None:
            """Raise after the native start has entered the worker target.

            Args:
                thread (threading.Thread): Writer selected by the preference.
            Returns:
                None: Starts the thread, then simulates a late start error.
            """
            actual_start(thread)
            self.assertTrue(target_entered.wait(WRITER_JOIN_TIMEOUT_SECONDS))
            raise RuntimeError('fixture late start refusal')

        preference._write_latest = delayed_target
        with (
            mock.patch.object(threading.Thread, 'start', new=raise_after_start),
            mock.patch.object(
                utc_preference, '_write_preference', blocked_write,
            ),
        ):
            preference.poll()
            self.assertTrue(write_entered.wait(WRITER_JOIN_TIMEOUT_SECONDS))
            first_writer = preference._writer
            preference.poll()
            self.assertIs(first_writer, preference._writer)
            release_write.set()
            self._join_writer(preference)

        self.assertEqual(1, write_count)
        self.assertFalse(preference.pending)


if __name__ == '__main__':
    unittest.main()
