# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_activity_writer.py
# Module Type: Regression Test
# Purpose: Keep durable activity writes off the desktop event thread.
# Responsibilities:
#   - Verify batched event persistence preserves other upload-state sections.
#   - Verify the asynchronous writer bounds, flushes and safely reports failures.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise recent activity persistence with temporary state files only."""

import sys
import tempfile
import threading
import unittest
from pathlib import Path
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.models import ActivityEvent, ImportJob, JsonValue
from uploader.state_store import (
    ActivityWriter,
    JobStateStore,
    atomic_write_json,
    default_upload_state,
)

# Purpose: Exceed the minimum persisted history by one item in the bound test.
# Type: int; Units: events; Scope: one upload-state retention regression.
# Consumers: ActivityWriterTests.test_recent_history_keeps_only_latest_limit.
# Rationale: 51 proves the 50-event floor discards the oldest event.
_ACTIVITY_TEST_EVENT_COUNT = 51
# Purpose: Bound background writer waits in this disposable fixture.
# Type: float; Units: seconds; Scope: each ActivityWriter test close.
# Consumers: ActivityWriterTests.
# Rationale: Three seconds allows one local atomic write and verification.
_ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS = 3.0


class ActivityWriterTests(unittest.TestCase):
    """Verify recent events batch without weakening shared-state writes."""

    def make_event(self, index: int) -> ActivityEvent:
        """Create one deterministic event for ordering and retention checks.

        Args:
            index (int): Event number encoded in its visible message.

        Returns:
            ActivityEvent: Information-level synthetic test record.
        """
        return ActivityEvent(
            level='info', message=f'activity-{index}', operation='test',
            timestamp=float(index),
        )

    def test_append_events_preserves_upload_sections_and_order(self) -> None:
        """Append a batch without changing jobs or prior upload receipts.

        Returns:
            None: Shared state sections and chronological event order survive.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'upload_state.json'
            original = default_upload_state()
            original['uploaded_paths'] = {'photo.jpg': {'sha256': 'a' * 64}}
            original['jobs'] = {'accepted': {'id': 'accepted', 'items': []}}
            atomic_write_json(path, original)
            original_bytes = path.read_bytes()
            store = JobStateStore(path)

            store.append_events([self.make_event(1), self.make_event(2)])

            saved = store._load()
            self.assertEqual(original['uploaded_paths'], saved['uploaded_paths'])
            self.assertEqual(original['jobs'], saved['jobs'])
            self.assertEqual(original_bytes, path.read_bytes())
            self.assertEqual(
                ['activity-1', 'activity-2'],
                [event.message for event in store.list_events()],
            )

    def test_first_sidecar_write_seeds_legacy_without_mutating_ledger(self) -> None:
        """Keep old inline display rows while new Activity uses its sidecar.

        Returns:
            None: Legacy bytes stay exact and remain visible before new rows.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'upload_state.json'
            legacy = default_upload_state()
            legacy['recent_events'] = [self.make_event(1).to_dict()]
            atomic_write_json(path, legacy)
            legacy_bytes = path.read_bytes()
            store = JobStateStore(path)

            store.append_event(self.make_event(2))

            self.assertEqual(legacy_bytes, path.read_bytes())
            self.assertEqual(
                ['activity-1', 'activity-2'],
                [event.message for event in store.list_events()],
            )
            self.assertTrue(path.with_name('upload_state.activity.json').is_file())

    def test_malformed_sidecar_falls_back_without_replacing_either_file(self) -> None:
        """Preserve a damaged optional sidecar and the accepted ledger bytes.

        Returns:
            None: Display falls back to legacy rows and append refuses overwrite.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'upload_state.json'
            legacy = default_upload_state()
            legacy['recent_events'] = [self.make_event(1).to_dict()]
            atomic_write_json(path, legacy)
            ledger_bytes = path.read_bytes()
            sidecar = path.with_name('upload_state.activity.json')
            sidecar.write_text('{ malformed', encoding='utf-8')
            sidecar_bytes = sidecar.read_bytes()
            store = JobStateStore(path)

            self.assertEqual(['activity-1'], [
                event.message for event in store.list_events()
            ])
            with self.assertRaises(ValueError):
                store.append_event(self.make_event(2))

            self.assertEqual(ledger_bytes, path.read_bytes())
            self.assertEqual(sidecar_bytes, sidecar.read_bytes())

    def test_single_event_uses_batch_owner(self) -> None:
        """Keep append_event compatible by delegating to append_events.

        Returns:
            None: The single event is persisted through the same strict writer.
        """
        with tempfile.TemporaryDirectory() as directory:
            store = JobStateStore(Path(directory) / 'upload_state.json')
            store.append_event(self.make_event(1))
            self.assertEqual(['activity-1'], [
                event.message for event in store.list_events()
            ])

    def test_recent_history_keeps_only_latest_limit(self) -> None:
        """Bound one appended batch using the existing profile history limit.

        Returns:
            None: Only the latest 50 events remain in durable history.
        """
        with tempfile.TemporaryDirectory() as directory:
            store = JobStateStore(
                Path(directory) / 'upload_state.json', history_limit=50,
            )
            store.append_events([
                self.make_event(index)
                for index in range(_ACTIVITY_TEST_EVENT_COUNT)
            ])
            rows = store.list_events()
            self.assertEqual(50, len(rows))
            self.assertEqual('activity-1', rows[0].message)
            self.assertEqual('activity-50', rows[-1].message)

    def test_writer_batches_on_a_daemon_thread_and_flushes_on_close(self) -> None:
        """Queue an ordered batch and wake the waiting writer only once.

        Returns:
            None: The daemon persists the submitted values in order on close.
        """
        with tempfile.TemporaryDirectory() as directory:
            store = JobStateStore(Path(directory) / 'upload_state.json')
            original_append = store.append_events
            writer_thread_ids: list[int] = []

            def record_writer(events: list[ActivityEvent]) -> None:
                """Capture the writer thread before delegating to disk owner.

                Args:
                    events (list[ActivityEvent]): Ordered batch to persist.

                Returns:
                    None: Records thread identity and invokes the real writer.
                """
                writer_thread_ids.append(threading.get_ident())
                original_append(events)

            store.append_events = record_writer
            caller_thread_id = threading.get_ident()
            writer = ActivityWriter(store)
            # Hold the reentrant condition until all submissions belong to
            # the same waiting batch, regardless of worker scheduling.
            with writer._condition, mock.patch.object(
                writer._condition, 'notify', wraps=writer._condition.notify,
            ) as notify:
                for index in range(5):
                    event = self.make_event(index)
                    self.assertTrue(writer.submit(event))
                    event.message = 'changed after submission'
                notify.assert_called_once_with()
            self.assertTrue(writer.close(_ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS))
            self.assertFalse(writer.submit(self.make_event(6)))
            self.assertTrue(writer_thread_ids)
            self.assertTrue(all(
                thread_id != caller_thread_id for thread_id in writer_thread_ids
            ))
            self.assertEqual(
                [f'activity-{index}' for index in range(5)],
                [event.message for event in store.list_events()],
            )

    def test_writer_logs_fixed_failure_and_reports_close_failure(self) -> None:
        """Do not expose storage exception text or retry the failed batch.

        Returns:
            None: The writer exits and close reports its failed persistence.
        """
        store = mock.Mock()
        store.history_limit = 50
        store.append_events.side_effect = OSError('sensitive profile path')
        writer = ActivityWriter(store)
        with mock.patch('uploader.state_store.logging.error') as log_error:
            writer.submit(self.make_event(1))
            result = writer.close(_ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS)
        self.assertFalse(result)
        store.append_events.assert_called_once()
        log_error.assert_called_once_with(
            'Could not persist recent activity history.'
        )

    def test_transient_sidecar_write_reuses_exact_batch(self) -> None:
        """Retry one optional Activity publication without duplicating history.

        Returns:
            None: One complete snapshot survives a sharing denial before or
                after replacement. Accepted-work bytes remain identical.
        """
        for committed in (False, True):
            with self.subTest(committed=committed), tempfile.TemporaryDirectory() as directory:
                path = Path(directory) / 'upload_state.json'
                atomic_write_json(path, default_upload_state())
                accepted = path.read_bytes()
                store = JobStateStore(path)
                previous = self.make_event(1)
                pending = self.make_event(2)
                store.append_event(previous)
                first = True

                def interrupted_write(
                    destination: Path, payload: dict[str, JsonValue], *,
                    require_sync: bool = False,
                ) -> None:
                    """Raise a one-shot denial on either side of replacement.

                    Args:
                        destination (Path): Existing optional Activity history.
                        payload (dict[str, JsonValue]): Fully composed snapshot.
                        require_sync (bool): Exact fsync policy of the writer.
                    Returns:
                        None: Publishes the exact complete snapshot on retry.
                    Raises:
                        PermissionError: Simulates the first sharing denial.
                    """
                    nonlocal first
                    if first:
                        first = False
                        if committed:
                            atomic_write_json(destination, payload, require_sync=require_sync)
                        raise PermissionError('synthetic Activity sharing denial')
                    atomic_write_json(destination, payload, require_sync=require_sync)

                with mock.patch(
                    'uploader.state_store.atomic_write_json', side_effect=interrupted_write,
                ) as publish:
                    writer = ActivityWriter(store)
                    self.assertTrue(writer.submit(pending))
                    self.assertTrue(writer.close(_ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS))
                self.assertEqual(2, publish.call_count)
                self.assertEqual(publish.call_args_list[0], publish.call_args_list[1])
                self.assertEqual([previous.message, pending.message], [
                    event.message for event in store.list_events()
                ])
                self.assertEqual(accepted, path.read_bytes())

    def test_held_activity_sidecar_does_not_block_real_import_save(self) -> None:
        """Keep Import persistence independent from a held Activity fsync.

        Returns:
            None: A real job save completes during the sidecar hold and its
                exact accepted ledger bytes survive Activity publication.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'upload_state.json'
            atomic_write_json(path, default_upload_state())
            sidecar = path.with_name('upload_state.activity.json')
            original_atomic_write = atomic_write_json
            activity_write_started = threading.Event()
            release_activity_write = threading.Event()
            import_write_finished = threading.Event()
            import_errors: list[Exception] = []

            def hold_activity_write(
                destination: Path, payload: dict[str, JsonValue], *,
                require_sync: bool = False, max_bytes: int | None = None,
            ) -> None:
                """Hold only the optional sidecar publication before replace.

                Args:
                    destination (Path): Atomic-write target selected by owner.
                    payload (dict[str, JsonValue]): Complete bounded JSON snapshot.
                    require_sync (bool): Whether fsync failure is authoritative.
                    max_bytes (int | None): Accepted snapshot byte cap, if any.
                Returns:
                    None: Releases the selected write and delegates publication.
                """
                if destination == sidecar:
                    activity_write_started.set()
                    if not release_activity_write.wait(
                        _ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS,
                    ):
                        raise TimeoutError('Activity fixture release expired.')
                original_atomic_write(
                    destination, payload, require_sync=require_sync,
                    max_bytes=max_bytes,
                )

            store = JobStateStore(path)
            writer = ActivityWriter(store)
            import_thread: threading.Thread | None = None
            job = ImportJob.create('files', 'fixture', 'gallery')
            completed_while_held = False
            writer_closed = False
            ledger_after_import = b''
            with mock.patch(
                'uploader.state_store.atomic_write_json',
                side_effect=hold_activity_write,
            ):
                try:
                    self.assertTrue(writer.submit(self.make_event(1)))
                    self.assertTrue(activity_write_started.wait(
                        _ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS,
                    ))

                    def save_import_job() -> None:
                        """Persist one ordinary preflight through JobStateStore.

                        Returns:
                            None: Captures success or failure from the real save.
                        """
                        try:
                            store.save_job(job)
                        except Exception as error:  # noqa: BLE001
                            import_errors.append(error)
                        finally:
                            import_write_finished.set()

                    import_thread = threading.Thread(target=save_import_job)
                    import_thread.start()
                    completed_while_held = import_write_finished.wait(
                        _ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS,
                    )
                    ledger_after_import = (
                        path.read_bytes() if completed_while_held else b''
                    )
                finally:
                    release_activity_write.set()
                    writer_closed = writer.close(
                        _ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS,
                    )
                    if import_thread is not None:
                        import_thread.join(_ACTIVITY_TEST_CLOSE_TIMEOUT_SECONDS)

            self.assertTrue(writer_closed)
            self.assertTrue(completed_while_held)
            self.assertFalse(import_errors)
            self.assertIsNotNone(import_thread)
            self.assertFalse(import_thread.is_alive())
            self.assertEqual(ledger_after_import, path.read_bytes())
            self.assertEqual(job.to_dict(), store._load()['jobs'][job.id])
            self.assertEqual(['activity-1'], [
                event.message for event in store.list_events()
            ])


if __name__ == '__main__':
    unittest.main()
