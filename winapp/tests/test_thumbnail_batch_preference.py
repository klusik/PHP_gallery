# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_thumbnail_batch_preference.py
# Module Type: Shared thumbnail preference retry regression
# Purpose: Keep transient preference writes bounded and exact.
# Responsibilities: Verify known temporary refusals retry and permanent errors stop.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Cover the shared thumbnail preference write retry policy."""

import errno
from pathlib import Path
from queue import Queue
from threading import Event
import unittest
from unittest.mock import Mock, call, patch

from uploader.thumbnail_batch_preference import (
    ThumbnailBatchPreferenceWorker,
    save_thumbnail_batch_preference,
)
from uploader.watcher.ui.settings.preferences import WatcherPreferencesMixin


class ThumbnailBatchPreferenceTests(unittest.TestCase):
    """Verify retry authority remains narrow for batch-size persistence."""

    def test_known_transient_refusal_retries_exact_selection(self) -> None:
        """Retry one busy write and persist only the captured profile and value.

        Returns:
            None: Asserts the second exact atomic writer call succeeded.
        """
        profile = Path('profile')
        with patch(
            'uploader.thumbnail_batch_preference.save_thumbnail_batch_size',
            side_effect=(OSError(errno.EBUSY, 'held'), None),
        ) as writer, patch(
            'uploader.thumbnail_batch_preference.time.sleep',
        ) as sleep:
            save_thumbnail_batch_preference(profile, 24)

        self.assertEqual([call(profile, 24), call(profile, 24)], writer.call_args_list)
        sleep.assert_called_once_with(0.1)

    def test_permanent_refusal_does_not_retry(self) -> None:
        """Stop immediately when the writer reports a nontransient refusal.

        Returns:
            None: Asserts the original error escapes after one write attempt.
        """
        profile = Path('profile')
        failure = PermissionError(errno.EACCES, 'denied')
        with patch(
            'uploader.thumbnail_batch_preference.save_thumbnail_batch_size',
            side_effect=failure,
        ) as writer, patch(
            'uploader.thumbnail_batch_preference.time.sleep',
        ) as sleep:
            with self.assertRaises(PermissionError) as raised:
                save_thumbnail_batch_preference(profile, 24)

        self.assertIs(failure, raised.exception)
        writer.assert_called_once_with(profile, 24)
        sleep.assert_not_called()

    def test_cancelled_selection_does_not_retry(self) -> None:
        """Do not reissue a refusal after the captured preference is cancelled.

        Returns:
            None: Asserts cancellation ends the same selection's retry admission.
        """
        profile = Path('profile')
        cancelled = Event()
        cancelled.set()
        with patch(
            'uploader.thumbnail_batch_preference.save_thumbnail_batch_size',
        ) as writer:
            with self.assertRaises(OSError):
                save_thumbnail_batch_preference(profile, 24, cancelled)

        writer.assert_not_called()

    def test_worker_returns_exact_generation_without_gui_calls(self) -> None:
        """Publish an exact successful result through the existing event queue.

        Returns:
            None: Asserts the worker emits only its bounded intent result.
        """
        profile = Path('profile')
        events: Queue[dict[str, str | dict[str, int | str]]] = Queue()
        with patch(
            'uploader.thumbnail_batch_preference.save_thumbnail_batch_size',
        ) as writer:
            worker = ThumbnailBatchPreferenceWorker(
                profile, 32, Event(), events, 7,
            )
            worker.run()

        writer.assert_called_once_with(profile, 32)
        self.assertEqual({
            'kind': 'thumbnail_preference_result',
            'payload': {
                'generation': 7,
                'size': 32,
                'failure': '',
            },
        }, events.get_nowait())

    def test_terminal_failure_keeps_draft_without_restarting_worker(self) -> None:
        """Keep a refused draft visible without recreating the failed worker.

        Returns:
            None: Asserts terminal refusal clears ownership and retains the draft.
        """
        app = WatcherPreferencesMixin.__new__(WatcherPreferencesMixin)
        worker = ThumbnailBatchPreferenceWorker(
            Path('profile'), 24, Event(), Queue(), 3,
        )
        app._thumbnail_batch_save_pending = True
        app._thumbnail_batch_generation = 3
        app._thumbnail_batch_worker = worker
        app._thumbnail_batch_size = 16
        app._thumbnail_batch_latest_size = 24
        app._thumbnail_batch_superseded = False
        app.thumbnail_batch_size_var = Mock(get=Mock(return_value='24'))
        app.thumbnail_batch_status_var = Mock()
        app.save_gallery_thumbnail_batch_size = Mock()

        WatcherPreferencesMixin.finish_thumbnail_batch_preference(app, {
            'generation': 3,
            'size': 24,
            'failure': 'PermissionError',
        })

        self.assertFalse(app._thumbnail_batch_save_pending)
        self.assertEqual(16, app._thumbnail_batch_size)
        self.assertIsNone(app._thumbnail_batch_latest_size)
        self.assertIsNone(app._thumbnail_batch_worker)
        self.assertEqual('24', app.thumbnail_batch_size_var.get())
        app.save_gallery_thumbnail_batch_size.assert_not_called()
        app.thumbnail_batch_status_var.set.assert_called_once()


if __name__ == '__main__':
    unittest.main()
