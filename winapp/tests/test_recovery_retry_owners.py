# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_recovery_retry_owners.py
# Module Type: Retry owner regression tests
# Purpose: Keep independent retry owners, durable server floors and status recovery aligned.
# Responsibilities:
#   - Verify separate gallery retry owners keep independent bounded backoff.
#   - Retain the Watcher Retry-After floor through its durable queue deadline.
#   - Clear the deferred Watcher health caption after its retry resolves.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise retry scheduling and status with explicit virtual clock values."""

from pathlib import Path
import tempfile
import unittest
from http import HTTPStatus

from uploader.gallery_thumbnail_retry import (
    GalleryThumbnailRetry, MEDIA_VIEWPORT_RETRY_MAX_SECONDS,
    MEDIA_VIEWPORT_RETRY_MULTIPLIER, ThumbnailRetry,
)
from uploader.retry_timing import RETRY_JITTER_FRACTION
from uploader.linking import (
    THUMBNAIL_BATCH_RETRY_SECONDS, UPLOAD_RETRY_AFTER_MAX_SECONDS,
)
from uploader.translation_catalog.watcher_translation_catalog import (
    format_watch_health_caption,
)
from uploader.watcher.health import WatchHealthFacts, project_watch_health
from uploader.watcher.queue import (
    WATCH_QUEUE_RETRY_SECONDS, WatchQueueStore, observe_watch_source,
)

# Purpose: Give independent retry owners one deterministic clock origin.
# Type: float. Units: monotonic seconds. Scope: these isolated retry fixtures.
# Consumers: RecoveryRetryOwnerTests. Rationale: A fixed origin proves relative
# deadlines without relying on or waiting for the host clock.
RETRY_TEST_MONOTONIC_START = 100.0
# Purpose: Give Watcher queue retry fixtures one deterministic wall-clock origin.
# Type: float. Units: Unix seconds. Scope: these isolated Watcher journals.
# Consumers: RecoveryRetryOwnerTests. Rationale: A fixed wall origin makes the
# persisted absolute deadline directly comparable to the supplied Retry-After.
RETRY_TEST_WALL_START = 1_000_000.0
# Purpose: Keep the pre-deadline health sample strictly before retry admission.
# Type: float. Units: seconds. Scope: the Watcher projection boundary test.
# Consumers: RecoveryRetryOwnerTests.test_watcher_retry_after_is_persisted_and_health_clears_after_recovery.
# Rationale: One second proves the Retry-After floor is still live.
RETRY_DEADLINE_OBSERVATION_MARGIN_SECONDS = 1.0
# Purpose: Count retries needed for one viewport delay to reach its cap check.
# Type: int. Units: retry starts. Scope: the gallery backoff fixture only.
# Consumers: RecoveryRetryOwnerTests.test_gallery_owners_keep_independent_backoff_and_retry_after_floor.
# Rationale: The sequence covers the two uncapped doublings, the capped delay,
# and one repeat at the cap.
GALLERY_RETRY_CAP_TEST_ATTEMPTS = 4
# Purpose: Account for local-delay updates before the retry-floor assertion.
# Type: int. Units: retry starts. Scope: the gallery retry fixture only.
# Consumers: RecoveryRetryOwnerTests.test_gallery_owners_keep_independent_backoff_and_retry_after_floor.
# Rationale: Two local attempts and the intervening server-floor attempt advance
# the owner's next local delay three times.
GALLERY_RETRY_PRIOR_STARTS = 4
# Purpose: Reach and repeat the gallery local maximum for both samples.
# Type: int. Units: retry starts. Scope: the capped owner-spread assertion.
# Consumers: RecoveryRetryOwnerTests.test_gallery_owners_keep_independent_backoff_and_retry_after_floor.
# Rationale: Five starts reach the cap from the configured first delay; one
# more start proves spread continues during a sustained outage.
GALLERY_CAPPED_SPREAD_STARTS = 6


class RecoveryRetryOwnerTests(unittest.TestCase):
    """Keep retry deadlines and deferred health presentation owner-scoped."""

    def test_gallery_owners_keep_independent_backoff_and_retry_after_floor(self) -> None:
        """Advance two viewport owners independently using virtual time.

        Returns:
            None: One owner's backoff growth leaves the other deadline intact,
                while a validated server delay remains the larger wait floor.
        """
        local_delay = THUMBNAIL_BATCH_RETRY_SECONDS
        first = GalleryThumbnailRetry(retry_jitter_sample=lambda: 0.0)
        second = GalleryThumbnailRetry(retry_jitter_sample=lambda: 1.0)
        now = RETRY_TEST_MONOTONIC_START

        self.assertEqual(local_delay, first.start(ThumbnailRetry(local_delay, None), now=now))
        self.assertEqual(local_delay, second.start(ThumbnailRetry(local_delay, None), now=now))
        first_deadline = first.deadline
        second_deadline = second.deadline
        self.assertEqual(first_deadline, second_deadline)

        now += local_delay
        first.cancel()
        second.cancel()
        first_delay = first.start(ThumbnailRetry(local_delay, None), now=now)
        second_delay = second.start(ThumbnailRetry(local_delay, None), now=now)
        self.assertEqual(
            local_delay * MEDIA_VIEWPORT_RETRY_MULTIPLIER,
            first_delay,
        )
        self.assertGreater(second_delay, first_delay)
        self.assertAlmostEqual(
            first_delay * RETRY_JITTER_FRACTION,
            second_delay - first_delay,
        )
        self.assertEqual(now + second_delay, second.deadline)

        first.cancel()
        small_floor_delay = first.start(
            ThumbnailRetry(local_delay / MEDIA_VIEWPORT_RETRY_MULTIPLIER, None),
            now=now,
        )
        self.assertEqual(
            local_delay * MEDIA_VIEWPORT_RETRY_MULTIPLIER ** 2,
            small_floor_delay,
        )
        first.cancel()
        self.assertEqual(
            float(UPLOAD_RETRY_AFTER_MAX_SECONDS),
            first.start(
                ThumbnailRetry(float(UPLOAD_RETRY_AFTER_MAX_SECONDS), None),
                now=now,
            ),
        )
        self.assertGreaterEqual(
            first.deadline - now,
            float(UPLOAD_RETRY_AFTER_MAX_SECONDS),
        )
        expected_local_delay = min(
            MEDIA_VIEWPORT_RETRY_MAX_SECONDS,
            local_delay * MEDIA_VIEWPORT_RETRY_MULTIPLIER ** GALLERY_RETRY_PRIOR_STARTS,
        )
        for _attempt in range(GALLERY_RETRY_CAP_TEST_ATTEMPTS):
            first.cancel()
            actual_delay = first.start(ThumbnailRetry(local_delay, None), now=now)
            self.assertEqual(expected_local_delay, actual_delay)
            self.assertLessEqual(actual_delay, MEDIA_VIEWPORT_RETRY_MAX_SECONDS)
            expected_local_delay = min(
                MEDIA_VIEWPORT_RETRY_MAX_SECONDS,
                expected_local_delay * MEDIA_VIEWPORT_RETRY_MULTIPLIER,
            )

        capped_zero = GalleryThumbnailRetry(retry_jitter_sample=lambda: 0.0)
        capped_one = GalleryThumbnailRetry(retry_jitter_sample=lambda: 1.0)
        capped_zero_delay = 0.0
        capped_one_delay = 0.0
        for _attempt in range(GALLERY_CAPPED_SPREAD_STARTS):
            capped_zero.cancel()
            capped_one.cancel()
            capped_zero_delay = capped_zero.start(
                ThumbnailRetry(local_delay, None), now=now,
            )
            capped_one_delay = capped_one.start(
                ThumbnailRetry(local_delay, None), now=now,
            )
        self.assertEqual(MEDIA_VIEWPORT_RETRY_MAX_SECONDS, capped_zero_delay)
        self.assertLess(capped_one_delay, capped_zero_delay)
        self.assertLessEqual(capped_one_delay, MEDIA_VIEWPORT_RETRY_MAX_SECONDS)

    def test_watcher_retry_after_is_persisted_and_health_clears_after_recovery(self) -> None:
        """Carry a server floor into durable Watcher state and clear its caption.

        Returns:
            None: A virtual clock jump past the monotonic retry floor removes
                the scheduled-retry presentation after the FIFO head resolves.
        """
        wall = [RETRY_TEST_WALL_START]
        monotonic = RETRY_TEST_MONOTONIC_START
        retry_after = float(UPLOAD_RETRY_AFTER_MAX_SECONDS)
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'photos'
            folder.mkdir()
            source_path = folder / 'retry.png'
            source_path.write_bytes(b'local fixture')
            store = WatchQueueStore(
                root / 'session' / 'watch-drain.json', 'a' * 64, folder, False,
                clock=lambda: wall[0],
                retry_jitter_sample=lambda: 1.0,
            )
            store.initialize([])
            store.reconcile([observe_watch_source(source_path, wall[0])])
            head = store.head()
            self.assertIsNotNone(head)
            assert head is not None
            deferred = store.defer(
                head, 'Temporary server delay.', 'inventory',
                HTTPStatus.SERVICE_UNAVAILABLE.value, retry_after,
            )
            expected_deadline = wall[0] + retry_after
            self.assertEqual(expected_deadline, deferred.next_retry_at)
            self.assertGreaterEqual(
                deferred.next_retry_at - wall[0],
                WATCH_QUEUE_RETRY_SECONDS[0],
            )

            second_attempt = store.defer(
                deferred, 'Temporary server delay.', 'inventory',
                retry_after=(
                    WATCH_QUEUE_RETRY_SECONDS[0]
                    / MEDIA_VIEWPORT_RETRY_MULTIPLIER
                ),
            )
            local_repeated_delay = (
                WATCH_QUEUE_RETRY_SECONDS[0] * MEDIA_VIEWPORT_RETRY_MULTIPLIER
                * (1.0 + RETRY_JITTER_FRACTION)
            )
            self.assertAlmostEqual(
                local_repeated_delay,
                second_attempt.next_retry_at - wall[0],
            )

            facts = WatchHealthFacts(
                pending_count=1,
                first_pending_monotonic=monotonic,
                head_state='retry_wait',
                http_status=HTTPStatus.SERVICE_UNAVAILABLE.value,
                retry_at_wall=deferred.next_retry_at,
                retry_monotonic_deadline=monotonic + retry_after,
                physical_transport_active=False,
            )
            waiting = project_watch_health(
                facts,
                now_monotonic=(
                    monotonic + retry_after - RETRY_DEADLINE_OBSERVATION_MARGIN_SECONDS
                ),
                now_wall=wall[0] + retry_after - RETRY_DEADLINE_OBSERVATION_MARGIN_SECONDS,
            )
            self.assertEqual('retry_scheduled', waiting.reason_id)
            waiting_caption = format_watch_health_caption(waiting, 'en')
            self.assertIn('retry', waiting_caption.lower())

            wall[0] += retry_after
            recovered = project_watch_health(
                WatchHealthFacts(
                    last_successful_scan_wall=wall[0],
                    last_successful_scan_monotonic=monotonic + retry_after,
                ),
                now_monotonic=monotonic + retry_after,
                now_wall=wall[0],
            )
            self.assertEqual('healthy_idle', recovered.reason_id)
            recovered_caption = format_watch_health_caption(recovered, 'en')
            self.assertNotEqual(waiting_caption, recovered_caption)
            self.assertNotIn('retry', recovered_caption.lower())
