# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watch_recovery.py
# Module Type: Regression Test
# Purpose: Verify explicit durable recovery decisions retain uncertain sources.
# Responsibilities:
#   - Exercise head-only confirmation and user skip across restart.
#   - Verify stale snapshots and missing receipt evidence are rejected.
#   - Verify one-photo approval preserves FIFO and prior uncertainty evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise exact-head recovery decisions against durable queue publications."""

import sys
import tempfile
import threading
import time
import os
import unittest
from unittest import mock
import copy
import hashlib
from dataclasses import replace
from pathlib import Path

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.linked_upload import UploadPipelineLease
from uploader.watcher.queue import WatchQueueItem, WatchQueueStore, observe_watch_source
from uploader.watcher.recovery import WatchRecoveryCoordinator

# Purpose: Bound the independent passive-reader/mutation actor fixture.
# Type: tuple[float, float]. Units: seconds. Scope: one gate-held recovery test.
# Consumers: WatchRecoveryTests.test_passive_snapshot_ignores_gate_and_mutation_fails_fast.
# Rationale: One second detects a blocked snapshot/action; three seconds bounds cleanup.
RECOVERY_PASSIVE_FIXTURE_SECONDS = (1.0, 3.0)

# Purpose: Keep a synthetic rate-limited head in its unexpired retry interval.
# Type: float. Units: seconds. Scope: one recovery skip rejection fixture.
# Consumers: WatchRecoveryTests.test_rate_limited_upload_cannot_be_skipped.
# Rationale: One minute mirrors the minimum server hint without sleeping.
RECOVERY_429_FIXTURE_RETRY_SECONDS = 60.0


def no_receipt(item: WatchQueueItem) -> bool:
    """Represent absent exact durable receipt evidence.

    Args:
        item (WatchQueueItem): Queue head being checked.

    Returns:
        bool: Always false for this negative fixture callback.
    """
    return False


def no_transport() -> bool:
    """Represent an idle transport in isolated model fixtures.

    Returns:
        bool: Always false because no HTTP request is active in the fixture.
    """
    return False


def ignore_linked_review(item: WatchQueueItem, disposition: str) -> None:
    """Accept a linked review without external state in model-only fixtures.

    Args:
        item (WatchQueueItem): Exact queue head supplied to the callback.
        disposition (str): Receipt confirmation or user skip.

    Returns:
        None: Leaves linked persistence outside this minimal callback.
    """


class WatchRecoveryTests(unittest.TestCase):
    """Keep uncertain originals until one explicit durable decision per head."""

    def setUp(self) -> None:
        """Create a private queue and a held profile lease for each scenario.

        Returns:
            None: Initializes isolated source files and durable queue state.
        """
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.folder = self.root / 'photos'
        self.folder.mkdir()
        self.config = self.root / 'config'
        self.config.mkdir()
        self.store = WatchQueueStore(
            self.root / 'session' / 'watch-drain.json', 'a' * 64,
            self.folder, False,
        )
        self.store.initialize([])
        self.lease = UploadPipelineLease(self.config)
        self.lease.acquire()
        self.addCleanup(self.lease.release)

    def coordinator(
        self, receipt: bool = False, active: bool = False,
        target: str = 'a' * 64, mode: str = 'legacy',
    ) -> WatchRecoveryCoordinator:
        """Bind callbacks to the current synthetic recovery context.

        Args:
            receipt (bool): Whether the exact durable-receipt stub accepts the head.
            active (bool): Whether a transport is currently in flight.
            target (str): Current target binding used by this coordinator.
            mode (str): Current legacy or linked mode used by this coordinator.

        Returns:
            WatchRecoveryCoordinator: Recovery service bound to held local ownership.
        """
        def receipt_lookup(item: WatchQueueItem) -> bool:
            """Return the fixture's configured exact receipt result.

            Args:
                item (WatchQueueItem): Current queue head under review.

            Returns:
                bool: Whether this fixture permits exact receipt confirmation.
            """
            return receipt

        def transport_active() -> bool:
            """Return the fixture's configured live-transport state.

            Returns:
                bool: True while the fixture models an in-flight request.
            """
            return active

        def linked_review(item: WatchQueueItem, disposition: str) -> None:
            """Accept one fixture linked-history review publication.

            Args:
                item (WatchQueueItem): Exact queue head under review.
                disposition (str): Explicit receipt or skip disposition.

            Returns:
                None: Leaves external linked-state behavior at this test boundary.
            """

        return WatchRecoveryCoordinator(
            self.store, self.lease, None, receipt_lookup, transport_active,
            target, mode, linked_review,
        )

    def test_continue_preserves_an_interrupted_queue_and_refuses_unknown_heads(self) -> None:
        """Clear interruption for safe work under its exact original binding.

        Returns:
            None: The original cutoff and FIFO remain intact. A wrong current
                target or an uncertain head leaves the persisted pause unchanged.
        """
        self.add_items(2)
        head = self.store.head()
        assert head is not None
        self.store.update(head, state='observed', reason='')
        self.store.stop_and_retain(time.time())
        cutoff = self.store.data['cutoff']
        pending = list(self.store.data['pending'])
        before = self.store.path.read_bytes()
        with self.assertRaises(ValueError):
            self.coordinator(target='b' * 64).resume_pending_at_start()
        self.assertEqual(before, self.store.path.read_bytes())
        self.assertTrue(self.coordinator().resume_pending_at_start())
        self.assertFalse(self.store.data['retained_stop'])
        self.assertEqual(cutoff, self.store.data['cutoff'])
        self.assertEqual(pending, self.store.data['pending'])
        head = self.store.head()
        self.assertIsNotNone(head)
        self.store.update(head, state='uncertain', reason='Outcome unknown.')
        self.store.stop_and_retain(time.time())
        before = self.store.path.read_bytes()
        self.assertFalse(self.coordinator().resume_pending_at_start())
        self.assertEqual(before, self.store.path.read_bytes())

    def add_items(self, count: int) -> list[Path]:
        """Admit an ordered set of concrete original files.

        Args:
            count (int): Number of deterministic source generations to admit.

        Returns:
            list[Path]: Paths that must remain present through recovery.
        """
        paths = []
        for index in range(count):
            path = self.folder / f'{index:03}.jpg'
            path.write_bytes(b'original')
            paths.append(path)
        self.store.reconcile([
            observe_watch_source(path, float(index + 1))
            for index, path in enumerate(paths)
        ])
        first = self.store.head()
        assert first is not None
        self.store.update(first, state='uncertain', reason='Outcome unknown.')
        return paths

    def test_81_items_skip_retains_source_and_advances_only_head(self) -> None:
        """Reproduce ACK #443, unknown #444 and 80 newer accepted photographs.

        Returns:
            None: A single skip advances sequence while preserving every original.
        """
        paths = self.add_items(524)
        row = copy.deepcopy(self.store.data)
        for index, item in enumerate(row['items'][:443]):
            item['state'] = 'acknowledged'
            item['sha256'] = 'a' * 64
            item['disposition'] = 'uploaded'
            item['disposition_at'] = float(index + 1)
        row['items'][443]['state'] = 'uncertain'
        row['items'][443]['phase'] = 'upload'
        row['items'][443]['sha256'] = 'b' * 64
        row['items'][443]['reason'] = 'Response outcome unknown.'
        row['pending'] = [item['source']['path'] for item in row['items'][443:]]
        self.store._publish(row)
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        self.assertEqual(444, snapshot.sequence)
        self.assertEqual(443, snapshot.last_confirmed_sequence)
        self.assertEqual(81, snapshot.pending_count)
        updated = coordinator.skip_head(snapshot)
        assert updated is not None
        self.assertEqual(1, updated.skipped_count)
        self.assertEqual(443, updated.acknowledged_count)
        self.assertEqual(445, updated.sequence)
        self.assertEqual(80, updated.pending_count)
        self.assertTrue(all(path.exists() for path in paths))
        restored = WatchQueueStore(
            self.store.path, 'a' * 64, self.folder, False,
        )
        restored.restore()
        skipped = next(
            item for item in restored.items() if item.sequence == 444
        )
        self.assertEqual('skipped_by_user', skipped.disposition)
        self.assertEqual(80, len(restored.data['pending']))

    def test_receipt_confirmation_requires_evidence_and_is_idempotence_guarded(self) -> None:
        """Require exact receipt callback and reject a replayed stale click.

        Returns:
            None: Confirmed ACK and rejected duplicate decision remain durable.
        """
        source = self.add_items(1)[0]
        uncertain = self.store.head()
        assert uncertain is not None
        digest = hashlib.sha256(source.read_bytes()).hexdigest()
        self.store.update(uncertain, sha256=digest)
        snapshot = self.coordinator(receipt=True).snapshot()
        assert snapshot is not None
        self.coordinator(receipt=True).confirm_receipt(snapshot)
        self.assertTrue(source.exists())
        self.assertEqual('confirmed_by_receipt', self.store.items()[0].disposition)
        with self.assertRaises(ValueError):
            self.coordinator(receipt=True).confirm_receipt(snapshot)

    def test_missing_receipt_live_transport_and_target_mismatch_block(self) -> None:
        """Refuse evidence-free, live and stale-target decisions without mutation.

        Returns:
            None: The uncertain source and serialized state remain unchanged.
        """
        source = self.add_items(1)[0]
        original = self.store.path.read_bytes()
        snapshot = self.coordinator().snapshot()
        assert snapshot is not None
        with self.assertRaises(ValueError):
            self.coordinator().confirm_receipt(snapshot)
        with self.assertRaises(ValueError):
            self.coordinator(active=True).skip_head(snapshot)
        stale_target = replace(snapshot, target_binding='b' * 64)
        with self.assertRaises(ValueError):
            self.coordinator().skip_head(stale_target)
        self.assertEqual(original, self.store.path.read_bytes())
        self.assertTrue(source.exists())

    def test_interrupted_linked_publication_is_repaired_idempotently(self) -> None:
        """Replay a durable intent after linked history commits but queue reply is lost.

        Returns:
            None: Repeated callback repair terminalizes the original exact head.
        """
        self.add_items(2)
        linked_reviews: set[tuple[str, str]] = {('other-marker', 'unrelated')}
        calls = []

        def linked_review(item: WatchQueueItem, disposition: str) -> None:
            """Count idempotent linked review calls for the exact item.

            Args:
                item (WatchQueueItem): Queue head associated with the review.
                disposition (str): Explicit review disposition.

            Returns:
                None: Records fixture callback invocation.
            """
            key = (item.item_id, disposition)
            calls.append(key)
            linked_reviews.add(key)

        coordinator = WatchRecoveryCoordinator(
            self.store, self.lease, None, no_receipt, no_transport,
            'a' * 64, 'legacy', linked_review,
        )
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        with mock.patch.object(
                self.store, 'record_recovery_disposition',
                side_effect=OSError('simulated lost queue publication')):
            with self.assertRaises(OSError):
                coordinator.skip_head(snapshot)
        self.assertEqual(2, len(linked_reviews))
        self.assertIn(('other-marker', 'unrelated'), linked_reviews)
        recovered = WatchQueueStore(self.store.path, 'a' * 64, self.folder, False)
        recovered.restore()

        def idempotent_linked_review(
            item: WatchQueueItem, disposition: str,
        ) -> None:
            """Repair the exact linked decision without duplicating history.

            Args:
                item (WatchQueueItem): Exact item retained by queue intent.
                disposition (str): Stored decision to repair.

            Returns:
                None: Existing linked marker is accepted as already committed.
            """
            key = (item.item_id, disposition)
            calls.append(key)
            linked_reviews.add(key)

        restarted = WatchRecoveryCoordinator(
            recovered, self.lease, None, no_receipt, no_transport,
            'a' * 64, 'legacy', idempotent_linked_review,
        )
        restarted.repair_interrupted_decision()
        self.assertEqual(2, len(calls))
        self.assertEqual(2, len(linked_reviews))
        self.assertIn(('other-marker', 'unrelated'), linked_reviews)
        self.assertEqual('skipped', recovered.items()[0].state)
        self.assertEqual(2, recovered.head().sequence)

    def test_prior_uncertainty_review_unblocks_unsent_head_without_ack(self) -> None:
        """Review A and leave blocked B eligible for its first ordinary send.

        Returns:
            None: B remains pending with no receipt/skip disposition after A review.
        """
        paths = self.add_items(2)
        head = self.store.head()
        assert head is not None
        self.store.update(head, state='acknowledged', sha256='a' * 64)
        head = self.store.head()
        assert head is not None
        legacy_head = self.store.update(
            head, state='uncertain', phase='recovery', attempts=2,
            sha256='b' * 64,
            reason='Earlier linked upload has an unknown result; review required.',
        )
        reviewed = []

        def blocker_details(item: WatchQueueItem) -> tuple[str, str, str]:
            """Return deterministic prior uncertainty identity for the fixture.

            Args:
                item (WatchQueueItem): Current never-dispatched head B.

            Returns:
                tuple[str, str, str]: Marker, source path and attempted hash for A.
            """
            return ('marker', 'prior.jpg', 'c' * 64)

        def blocker_review(item: WatchQueueItem, marker: str) -> None:
            """Retain the exact earlier blocker identity passed for review.

            Args:
                item (WatchQueueItem): Current head B being unblocked.
                marker (str): Existing uncertainty marker for earlier item A.

            Returns:
                None: Appends the reviewed B identity for the assertion.
            """
            reviewed.append(item.item_id)

        coordinator = WatchRecoveryCoordinator(
            self.store, self.lease, None, no_receipt, no_transport,
            'a' * 64, 'legacy', ignore_linked_review,
            blocker_details, blocker_review,
        )
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        result = coordinator.review_earlier_blocker(snapshot)
        assert result is not None
        current = self.store.head()
        assert current is not None
        self.assertEqual([legacy_head.item_id], reviewed)
        self.assertEqual('preparing', current.state)
        self.assertEqual('', current.disposition)
        self.assertTrue(all(path.exists() for path in paths))

    def test_skip_restart_double_click_rejects_old_head_snapshot(self) -> None:
        """Restore a skip and refuse a repeated click against the prior head.

        Returns:
            None: Durable skip survives restore and the next item remains head.
        """
        paths = self.add_items(2)
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        coordinator.skip_head(snapshot)
        with self.assertRaises(ValueError):
            coordinator.skip_head(snapshot)
        restored = WatchQueueStore(self.store.path, 'a' * 64, self.folder, False)
        restored.restore()
        self.assertEqual('skipped', restored.items()[0].state)
        self.assertEqual(paths[1].as_posix(), Path(restored.head().source.path).as_posix())
        self.assertTrue(all(path.exists() for path in paths))

    def test_new_generation_at_skipped_path_is_admitted_after_old_skip(self) -> None:
        """Retain the skipped generation while admitting replacement bytes.

        Returns:
            None: New signature gets a new sequence and old source stays retained.
        """
        paths = self.add_items(2)
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        coordinator.skip_head(snapshot)
        paths[0].write_bytes(b'replacement bytes')
        replacement = observe_watch_source(paths[0], 100.0)
        self.store.reconcile([replacement])
        items = self.store.items()
        self.assertEqual('skipped', items[0].state)
        self.assertEqual(3, items[2].sequence)
        self.assertNotEqual(items[0].source.signature, items[2].source.signature)
        self.assertTrue(paths[0].exists())

    def test_dynamic_mode_change_and_lost_lease_refuse_decision(self) -> None:
        """Reject context drift after snapshot and before explicit mutation.

        Returns:
            None: Mode switch or invalid native lease leaves queue unchanged.
        """
        self.add_items(1)
        mode = ['legacy']

        def current_mode() -> str:
            """Return the controlled current mode evidence.

            Returns:
                str: Mutable linked or legacy mode selected by the fixture.
            """
            return mode[0]

        coordinator = WatchRecoveryCoordinator(
            self.store, self.lease, None, no_receipt, no_transport,
            'a' * 64, current_mode,
            ignore_linked_review,
        )
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        mode[0] = 'linked'
        with self.assertRaises(ValueError):
            coordinator.skip_head(snapshot)
        mode[0] = 'legacy'
        with mock.patch.object(self.lease._native, 'verify',
                               side_effect=OSError('lease lost')):
            with self.assertRaises(ValueError):
                coordinator.skip_head(snapshot)

    def test_missing_source_retry_wait_can_be_explicitly_skipped(self) -> None:
        """Retain a missing head as skipped without claiming server success.

        Returns:
            None: Skip survives restart and acknowledgement counts stay unchanged.
        """
        source = self.add_items(1)[0]
        head = self.store.head()
        assert head is not None
        self.store.update(
            head, state='retry_wait', phase='source',
            reason='Oldest photograph is missing; restore its source.',
        )
        source.unlink()
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        updated = coordinator.skip_head(snapshot)
        self.assertIsNone(updated)
        self.assertEqual(
            1, sum(item.state == 'skipped' for item in self.store.items()),
        )
        self.assertEqual(
            0, sum(item.state == 'acknowledged' for item in self.store.items()),
        )
        self.assertEqual('skipped', self.store.items()[0].state)
        restored = WatchQueueStore(self.store.path, 'a' * 64, self.folder, False)
        restored.restore()
        self.assertEqual('skipped_by_user', restored.items()[0].disposition)
        self.assertEqual([], restored.data['pending'])
        self.assertFalse(source.exists())

    def test_stabilizing_source_can_be_skipped_only_without_live_transport(self) -> None:
        """Retain an existing stabilizing source on an explicit safe skip.

        Returns:
            None: Idle review records a skip without deleting the source, while
                a live transport refuses the same stale decision unchanged.
        """
        source = self.add_items(1)[0]
        head = self.store.head()
        assert head is not None
        self.store.update(head, state='stabilizing', phase='stability')
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        before = self.store.path.read_bytes()
        with self.assertRaises(ValueError):
            self.coordinator(active=True).skip_head(snapshot)
        self.assertEqual(before, self.store.path.read_bytes())
        self.lease._native.verify()
        self.assertTrue(source.exists())

        # The original snapshot remains current because the rejected decision
        # made no durable transition; safe explicit skip records history only.
        coordinator.skip_head(snapshot)
        self.assertTrue(source.exists())
        self.assertEqual('skipped_by_user', self.store.items()[0].disposition)

    def test_rate_limited_upload_cannot_be_skipped(self) -> None:
        """Keep an exact 429 retry gate from being bypassed by local Skip.

        Returns:
            None: The persisted upload head and source remain unchanged for retry.
        """
        source = self.add_items(1)[0]
        head = self.store.head()
        assert head is not None
        self.store.update(
            head, state='retry_wait', phase='upload', http_status=429,
            next_retry_at=self.store.clock() + RECOVERY_429_FIXTURE_RETRY_SECONDS,
        )
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        before = self.store.path.read_bytes()
        with self.assertRaisesRegex(ValueError, 'not eligible for review'):
            coordinator.skip_head(snapshot)
        self.assertEqual(before, self.store.path.read_bytes())
        self.assertTrue(source.exists())

    def test_retained_resume_allows_safe_dead_worker_view_and_rejects_stale_stop(self) -> None:
        """Resume a safe review-only queue and reject a changed stop flag.

        Returns:
            None: Resume preserves accepted queue state and only clears a matching stop.
        """
        self.add_items(1)
        head = self.store.head()
        assert head is not None
        self.store.update(head, state='observed', phase='discovery')
        self.store.stop_and_retain(50.0)
        coordinator = self.coordinator()
        stopped_snapshot = coordinator.snapshot()
        assert stopped_snapshot is not None
        self.store.resume_retained()
        with self.assertRaises(ValueError):
            coordinator.resume_retained(stopped_snapshot)

        clear_snapshot = coordinator.snapshot()
        assert clear_snapshot is not None
        self.assertFalse(clear_snapshot.retained_stop)
        self.assertIsNotNone(coordinator.resume_retained(clear_snapshot))
        self.assertFalse(self.store.data['retained_stop'])

    def test_snapshot_mode_scope_and_blocker_target_are_bound_before_decision(self) -> None:
        """Reject altered context fields before writing any recovery intent.

        Returns:
            None: Each stale context variant leaves the queue journal unchanged.
        """
        self.add_items(1)
        coordinator = self.coordinator()
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        original = self.store.path.read_bytes()
        stale_views = (
            replace(snapshot, expected_mode='linked'),
            replace(snapshot, scope='another-scope'),
            replace(snapshot, prior_blocker_target_binding='b' * 64),
        )
        for stale_snapshot in stale_views:
            with self.subTest(
                    mode=stale_snapshot.expected_mode,
                    scope=stale_snapshot.scope,
                    blocker_target=stale_snapshot.prior_blocker_target_binding):
                with self.assertRaises(ValueError):
                    coordinator.skip_head(stale_snapshot)
                self.assertEqual(original, self.store.path.read_bytes())

    def test_passive_snapshot_ignores_gate_and_mutation_fails_fast(self) -> None:
        """Keep the committed view available while refusing competing mutation.

        Returns:
            None: A gate-held snapshot remains readable and the decision leaves
                the queue unchanged with a retryable busy reason.
        """
        self.add_items(1)
        gate = threading.Lock()
        coordinator = WatchRecoveryCoordinator(
            self.store, self.lease, None, no_receipt, no_transport,
            'a' * 64, 'legacy', ignore_linked_review,
            decision_gate=gate,
        )
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        before = self.store.path.read_bytes()
        started = threading.Event()
        finished = threading.Event()
        outcomes: list[tuple[object, str]] = []

        def observe_and_decide() -> None:
            """Read the projection and attempt mutation from a distinct actor.

            Returns:
                None: Captures the passive snapshot and retryable gate refusal.
            """
            started.set()
            current = coordinator.snapshot()
            if current is None:
                outcomes.append((None, 'missing'))
                finished.set()
                return
            try:
                coordinator.skip_head(snapshot)
            except ValueError as error:
                outcomes.append((current, str(error)))
            finally:
                finished.set()

        actor = threading.Thread(target=observe_and_decide, daemon=True)
        with gate:
            actor.start()
            self.assertTrue(started.wait(RECOVERY_PASSIVE_FIXTURE_SECONDS[0]))
            completed_while_held = finished.wait(RECOVERY_PASSIVE_FIXTURE_SECONDS[0])
        actor.join(RECOVERY_PASSIVE_FIXTURE_SECONDS[1])
        self.assertFalse(actor.is_alive())
        self.assertTrue(completed_while_held)
        self.assertEqual(1, len(outcomes))
        current, reason = outcomes[0]
        self.assertIsNotNone(current)
        self.assertEqual(snapshot.decision_token, current.decision_token)
        self.assertIn('retry this review action', reason)
        self.assertEqual(before, self.store.path.read_bytes())

    def test_force_finished_session_is_read_only_to_recovery_coordinator(self) -> None:
        """Keep durable recovery visible while refusing every old-session mutation.

        Returns:
            None: Forced queue evidence remains unchanged through stale UI decisions.
        """
        source = self.add_items(1)[0]
        head = self.store.head()
        assert head is not None
        self.store.update(head, sha256=hashlib.sha256(source.read_bytes()).hexdigest())
        snapshot = self.coordinator(receipt=True).snapshot()
        assert snapshot is not None
        self.store.force_finish(2000.0)
        before = self.store.path.read_bytes()
        forced_service = self.coordinator(receipt=True)

        retained = forced_service.snapshot()
        assert retained is not None
        self.assertEqual(snapshot.item_id, retained.item_id)
        self.assertTrue(self.store.force_finished)
        with self.assertRaises(ValueError):
            forced_service.confirm_receipt(snapshot)
        with self.assertRaises(ValueError):
            forced_service.skip_head(snapshot)
        with self.assertRaises(ValueError):
            forced_service.resume_retained(snapshot)
        forced_service.repair_interrupted_decision()
        self.assertEqual(before, self.store.path.read_bytes())
        self.assertEqual('uncertain', self.store.head().state)
        self.assertTrue(source.exists())

    def test_explicit_photo_approval_preserves_fifo_and_is_consumed_at_dispatch(self) -> None:
        """Release only the approved head, retaining its order and one-use fence.

        Returns:
            None: Approval moves the exact first source into preparation then
                atomically disappears when its write-ahead dispatch is recorded.
        """
        paths = self.add_items(2)
        head = self.store.head()
        assert head is not None
        digest = hashlib.sha256(paths[0].read_bytes()).hexdigest()
        head = self.store.update(head, sha256=digest)
        snapshot = self.coordinator().snapshot()
        assert snapshot is not None

        self.assertFalse(self.coordinator(active=True).can_approve_photo_upload(snapshot))
        self.assertFalse(self.coordinator(target='b' * 64).can_approve_photo_upload(snapshot))
        self.assertFalse(self.coordinator(mode='linked').can_approve_photo_upload(snapshot))
        self.assertTrue(self.coordinator().can_approve_photo_upload(snapshot))
        approved = self.coordinator().approve_photo_upload(snapshot)
        assert approved is not None
        current = self.store.head()
        assert current is not None
        self.assertEqual((head.item_id, head.sequence),
                         (current.item_id, current.sequence))
        self.assertEqual('preparing', current.state)
        self.assertEqual('approved', self.store.data['approved_upload']['outcome'])
        self.assertEqual('Outcome unknown.',
                         self.store.data['approval_history'][0]['prior_reason'])
        self.assertTrue(self.store.approved_upload_matches(current))
        self.assertFalse(self.store.approved_upload_matches(current, 'linked'))
        with self.assertRaises(ValueError):
            self.coordinator().approve_photo_upload(snapshot)
        self.assertTrue(paths[0].exists())
        self.assertEqual(str(paths[1]), self.store.items()[1].source.path)

        restored = WatchQueueStore(
            self.store.path, self.store.binding, self.folder, False,
        )
        restored.restore()
        restored_head = restored.head()
        assert restored_head is not None
        self.assertTrue(restored.approved_upload_matches(restored_head, 'legacy'))

        consumed = restored.begin_approved_upload_dispatch(restored_head, 'legacy')
        self.assertTrue(consumed['token'])
        self.assertIsNone(restored.data['approved_upload'])
        self.assertFalse(restored.approved_upload_matches(restored_head))
        self.assertEqual('dispatched', restored.data['approval_history'][0]['outcome'])
        self.assertEqual('dispatching', restored.head().state)

    def test_explicit_photo_approval_rejects_changed_source_bytes(self) -> None:
        """Do not bind displayed approval to replacement bytes at the same path.

        Returns:
            None: Changed local source fails both the capability probe and commit.
        """
        path = self.add_items(1)[0]
        head = self.store.head()
        assert head is not None
        head = self.store.update(
            head, sha256=hashlib.sha256(path.read_bytes()).hexdigest(),
        )
        snapshot = self.coordinator().snapshot()
        assert snapshot is not None
        before = path.stat()
        path.write_bytes(b'replaced')
        os.utime(path, ns=(before.st_atime_ns, before.st_mtime_ns))
        service = self.coordinator()
        self.assertFalse(service.can_approve_photo_upload(snapshot))
        with self.assertRaises((OSError, ValueError, RuntimeError)):
            service.approve_photo_upload(snapshot)
        self.assertIsNone(self.store.data.get('approved_upload'))
        self.assertEqual('uncertain', self.store.head().state)

    def test_restore_rejects_pending_capability_on_unknown_or_dispatching_head(self) -> None:
        """Reject journals that claim both active write-ahead and unused consent.

        Returns:
            None: Pending approval can survive only before the dispatch boundary.
        """
        path = self.add_items(1)[0]
        head = self.store.head()
        assert head is not None
        head = self.store.update(
            head, sha256=hashlib.sha256(path.read_bytes()).hexdigest(),
        )
        snapshot = self.coordinator().snapshot()
        assert snapshot is not None
        self.coordinator().approve_photo_upload(snapshot)
        baseline = copy.deepcopy(self.store.data)

        for state in ('uncertain', 'dispatching'):
            corrupted = copy.deepcopy(baseline)
            corrupted['items'][0]['state'] = state
            self.store._publish(corrupted)
            current = self.store.head()
            assert current is not None
            self.assertFalse(self.store.approved_upload_matches(current))
            restored = WatchQueueStore(
                self.store.path, self.store.binding, self.folder, False,
            )
            with self.assertRaises(ValueError):
                restored.restore()
            self.store._publish(copy.deepcopy(baseline))
