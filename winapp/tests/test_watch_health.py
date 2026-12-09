# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watch_health.py
# Module Type: Watcher Health Regression Test
# Purpose: Verify pure liveness projections preserve safe recovery semantics.
# Responsibilities:
#   - Distinguish true no-progress stalls from active requests and scheduled retries.
#   - Keep idle queues healthy and report only stable, non-sensitive identifiers.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise the side-effect-free Watcher health projection with clock facts."""

import unittest
from dataclasses import replace

from uploader.watcher.health import (
    WATCH_HEALTH_NO_PROGRESS_SECONDS,
    WatchHealthFacts,
    WatchHealthLeaseFact,
    WatchHealthRecoveryOwner,
    WatchHealthSnapshot,
    project_watch_health,
)
from uploader.translation_catalog.watcher_translation_catalog import (
    format_watch_health_caption,
    format_watch_health_detail,
    recovery_text,
)


class WatchHealthTests(unittest.TestCase):
    """Keep progress classification independent of filesystem and network calls."""

    def project(self, facts: WatchHealthFacts) -> WatchHealthSnapshot:
        """Apply one deterministic pair of wall and monotonic clock readings.

        Args:
            facts (WatchHealthFacts): Captured owner facts for this case.

        Returns:
            WatchHealthSnapshot: Concrete projection from the health owner.
        """
        return project_watch_health(
            facts, now_monotonic=200.0, now_wall=10_000.0,
        )

    def test_empty_idle_queue_stays_healthy_despite_old_receipt(self) -> None:
        """Keep an empty idle queue healthy after old successful work.

        Returns:
            None: A historical timestamp does not create a current stall.
        """
        result = self.project(WatchHealthFacts(
            last_confirmed_upload_wall=100.0,
            last_confirmed_upload_monotonic=1.0,
            last_successful_scan_wall=101.0,
            last_successful_scan_monotonic=2.0,
        ))
        self.assertEqual("healthy", result.status)
        self.assertEqual("healthy_idle", result.reason_id)
        self.assertEqual("none", result.blocking_owner)
        self.assertEqual((), result.available_actions)

    def test_recovery_owner_is_projected_independently_from_blocking_owner(self) -> None:
        """Keep the active recovery owner explicit in every health state.

        Returns:
            None: Producer, consumer and idle ownership survive projection.
        """
        owners: tuple[
            WatchHealthRecoveryOwner, WatchHealthRecoveryOwner,
            WatchHealthRecoveryOwner,
        ] = ('producer', 'consumer', 'none')
        for owner in owners:
            with self.subTest(owner=owner):
                result = self.project(WatchHealthFacts(
                    capture_active=True,
                    pending_count=1,
                    first_pending_monotonic=150.0,
                    recovery_state='retrying' if owner != 'none' else None,
                    recovery_owner=owner,
                ))
                self.assertEqual(owner, result.recovery_owner)

    def test_active_physical_transport_never_becomes_a_failed_write(self) -> None:
        """Keep an old but physically live request in an observable wait state.

        Returns:
            None: Elapsed queue age is exposed without declaring transport failure.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=1.0,
            head_state="uploading",
            consumer_phase="upload",
            physical_transport_active=True,
        ))
        self.assertEqual("waiting", result.status)
        self.assertEqual("transport_active", result.reason_id)
        self.assertEqual("transport", result.blocking_owner)
        self.assertEqual(199.0, result.blocked_for_seconds)
        self.assertEqual("inspect_transport", result.available_actions[0])

    def test_linked_transport_phase_age_and_dispatch_certainty_are_independent(self) -> None:
        """Expose actual transport phase age separately from queue progress.

        Returns:
            None: A request can be active while no HTTP dispatch has begun.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            physical_transport_active=True,
            transport_phase="tls",
            transport_phase_started_monotonic=195.0,
            transport_request_started=False,
        ))
        condition = next(
            row for row in result.active_conditions
            if row.owner == "transport"
        )
        self.assertEqual("tls", condition.phase)
        self.assertEqual(5.0, condition.elapsed_seconds)
        self.assertEqual(50.0, result.no_progress_seconds)
        self.assertEqual("tls", result.transport_phase)
        self.assertEqual(5.0, result.transport_phase_age_seconds)
        self.assertFalse(result.transport_request_started)
        self.assertEqual("none", result.receipt_state)

    def test_pre_dispatch_attempt_has_no_receipt_beside_prior_success(self) -> None:
        """Keep old success separate from a current not-yet-dispatched item.

        Returns:
            None: Current receipt certainty and historical success stay distinct.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            last_confirmed_upload_wall=9_000.0,
            transport_phase="slot",
            transport_request_started=False,
            physical_transport_active=False,
        ))
        self.assertEqual("idle", result.transport_state)
        self.assertEqual("none", result.receipt_state)
        self.assertEqual(9_000.0, result.last_confirmed_upload_wall)

    def test_in_flight_dispatch_keeps_receipt_unknown_after_prior_success(self) -> None:
        """Keep the current ambiguous receipt distinct from older success.

        Returns:
            None: Prior confirmed work remains timestamped while this dispatch
                has no current receipt yet.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            head_state="dispatching",
            last_confirmed_upload_wall=9_000.0,
            last_confirmed_upload_monotonic=150.0,
            transport_request_started=True,
            physical_transport_active=True,
        ))
        self.assertEqual("unknown", result.receipt_state)
        self.assertEqual(9_000.0, result.last_confirmed_upload_wall)

    def test_owner_ages_and_simultaneous_conditions_remain_distinct(self) -> None:
        """Keep blocker duration separate from progress age and other owners.

        Returns:
            None: One headline does not hide concurrent discovery or transport.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            consumer_phase="shutdown_wait",
            consumer_phase_started_monotonic=180.0,
            physical_transport_active=True,
            receipt_state="none",
            lifecycle_wait=True,
            lifecycle_phase="producer_exit",
            lifecycle_started_monotonic=190.0,
            discovery_incomplete=True,
            discovery_reason="scan_incomplete",
            discovery_checkpoint_monotonic=199.0,
            discovery_started_monotonic=185.0,
        ))
        self.assertEqual(10.0, result.blocker_age_seconds)
        self.assertEqual(50.0, result.no_progress_seconds)
        self.assertEqual("active", result.transport_state)
        self.assertEqual("none", result.receipt_state)
        owners = {condition.owner for condition in result.active_conditions}
        self.assertEqual({"lifecycle", "producer", "transport"}, owners)

    def test_transport_idle_and_unknown_are_explicit_states(self) -> None:
        """Expose verified idle separately from missing transport evidence.

        Returns:
            None: Cached physical ownership remains tri-state in the projection.
        """
        idle = self.project(WatchHealthFacts(
            pending_count=1, physical_transport_active=False,
            head_state="retry_wait", retry_at_wall=10_300.0,
        ))
        unknown = self.project(WatchHealthFacts(
            pending_count=1, physical_transport_active=None,
            consumer_phase="upload",
        ))
        self.assertEqual("idle", idle.transport_state)
        self.assertEqual("unknown", unknown.transport_state)

    def test_recent_pending_progress_is_not_labeled_as_a_stall(self) -> None:
        """Keep a recently active ordinary queue distinct from a blocker.

        Returns:
            None: The condition carries its working reason and observation action.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=195.0,
            consumer_phase="upload",
            consumer_phase_started_monotonic=198.0,
            consumer_heartbeat_monotonic=199.0,
            physical_transport_active=False,
        ))
        self.assertEqual("consumer_working", result.reason_id)
        self.assertEqual("consumer_working", result.active_conditions[0].reason_id)
        self.assertEqual("inspect_status", result.active_conditions[0].actions[0])

    def test_cached_lease_owner_stage_reason_and_held_age_are_projected(self) -> None:
        """Keep exact lease role, acquisition stage and duration observable.

        Returns:
            None: Unknown and not-applicable leases stay distinct from failures.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            physical_transport_active=True,
            lease_facts=(
                WatchHealthLeaseFact(
                    "profile", "held", "native_lock",
                    held_since_monotonic=190.0,
                ),
                WatchHealthLeaseFact(
                    "target", "contended", "compatibility_marker",
                    observed_monotonic=198.0,
                ),
                WatchHealthLeaseFact("target", "not_applicable", None),
            ),
        ))
        self.assertEqual("blocked", result.status)
        self.assertEqual("lease_contended", result.reason_id)
        self.assertEqual("target", result.blocking_owner)
        self.assertEqual("target", result.scope)
        self.assertEqual(2.0, result.blocked_for_seconds)
        self.assertEqual(
            ("profile", "held", "native_lock", 10.0),
            (
                result.lease_details[0].role,
                result.lease_details[0].reason,
                result.lease_details[0].stage,
                result.lease_details[0].elapsed_seconds,
            ),
        )
        self.assertEqual("contended", result.lease_details[1].reason)
        self.assertEqual(2.0, result.lease_details[1].elapsed_seconds)
        self.assertEqual("not_applicable", result.lease_details[2].reason)
        self.assertIn(
            "lease_contended",
            {condition.reason_id for condition in result.active_conditions},
        )

    def test_caption_and_tooltip_localize_all_owner_details(self) -> None:
        """Present independent owner, transport, receipt and action evidence.

        Returns:
            None: Tk and Qt callers share the localized full-detail formatter.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            consumer_phase="shutdown_wait",
            consumer_phase_started_monotonic=180.0,
            physical_transport_active=True,
            receipt_state="none",
            lifecycle_wait=True,
            lifecycle_phase="producer_exit",
            lifecycle_started_monotonic=190.0,
            discovery_incomplete=True,
            discovery_reason="scan_incomplete",
            discovery_started_monotonic=185.0,
            lease_facts=(WatchHealthLeaseFact(
                "profile", "held", "native_lock", held_since_monotonic=190.0,
            ),),
        ))
        caption = format_watch_health_caption(result, "en")
        detail = format_watch_health_detail(result, "cs")
        self.assertIn("lifecycle worker", caption)
        self.assertIn(
            recovery_text("cs", "watch_health_transport_active"), detail,
        )
        self.assertIn("bez potvrzení", detail)
        self.assertIn(
            recovery_text("cs", "watch_health_lease_detail").split("{")[0],
            detail,
        )
        for language in ("de", "sv"):
            localized_detail = format_watch_health_detail(result, language)
            self.assertIn(
                recovery_text(language, "watch_health_transport_active"),
                localized_detail,
            )
            self.assertIn(
                recovery_text(language, "watch_health_lease_detail").split("{")[0],
                localized_detail,
            )

    def test_valid_rate_limit_preserves_deadline_and_monotonic_age(self) -> None:
        """Represent an authoritative future 429 retry as scheduled waiting.

        Returns:
            None: The retry deadline and useful-work age remain visible.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=100.0,
            head_state="retry_wait",
            http_status=429,
            retry_at_wall=10_300.0,
            physical_transport_active=False,
        ))
        self.assertEqual("waiting", result.status)
        self.assertEqual("rate_limited", result.reason_id)
        self.assertEqual(10_300.0, result.expected_deadline_wall)
        self.assertEqual(100.0, result.blocked_for_seconds)
        self.assertEqual("wait_until_retry", result.available_actions[0])

    def test_rate_limit_monotonic_deadline_survives_forward_wall_jump(self) -> None:
        """Keep a live 429 in waiting state when wall time jumps forward.

        Returns:
            None: The process-local retry floor remains authoritative and its
                remaining time becomes the displayed effective wall deadline.
        """
        result = project_watch_health(
            WatchHealthFacts(
                pending_count=1,
                first_pending_monotonic=100.0,
                head_state="retry_wait",
                http_status=429,
                retry_at_wall=10_100.0,
                retry_monotonic_deadline=260.0,
                physical_transport_active=False,
            ),
            now_monotonic=200.0,
            now_wall=20_000.0,
        )
        self.assertEqual("waiting", result.status)
        self.assertEqual("rate_limited", result.reason_id)
        self.assertEqual(20_060.0, result.expected_deadline_wall)
        self.assertEqual(20_060.0, result.retry_at_wall)
        self.assertEqual("wait_until_retry", result.available_actions[0])

    def test_temporary_retry_monotonic_deadline_replaces_forward_wall_deadline(self) -> None:
        """Keep a live non-rate-limit Retry-After floor after a wall jump.

        Returns:
            None: Health displays only the exact live monotonic remainder.
        """
        result = project_watch_health(
            WatchHealthFacts(
                pending_count=1,
                first_pending_monotonic=100.0,
                head_state="retry_wait",
                http_status=503,
                retry_at_wall=10_100.0,
                retry_monotonic_deadline=260.0,
                physical_transport_active=False,
            ),
            now_monotonic=200.0,
            now_wall=20_000.0,
        )
        self.assertEqual("waiting", result.status)
        self.assertEqual("retry_scheduled", result.reason_id)
        self.assertEqual(20_060.0, result.expected_deadline_wall)

    def test_expired_live_retry_ignores_backward_wall_deadline(self) -> None:
        """Clear the live retry state when monotonic time reaches its deadline.

        Returns:
            None: A stale future persisted timestamp cannot extend an active wait.
        """
        result = project_watch_health(
            WatchHealthFacts(
                pending_count=1,
                first_pending_monotonic=250.0,
                head_state="retry_wait",
                http_status=503,
                retry_at_wall=10_100.0,
                retry_monotonic_deadline=260.0,
                physical_transport_active=False,
            ),
            now_monotonic=260.0,
            now_wall=1_000.0,
        )
        self.assertEqual("waiting", result.status)
        self.assertNotEqual("retry_scheduled", result.reason_id)
        self.assertIsNone(result.expected_deadline_wall)

    def test_future_ordinary_retry_waits_but_expired_cycle_can_stall(self) -> None:
        """Preserve retry timing and expose repeated no-progress after expiry.

        Returns:
            None: A future retry remains scheduled; an expired old cycle is
                actionable while retaining the retry timestamp as evidence.
        """
        waiting = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            head_state="retry_wait",
            retry_at_wall=10_300.0,
            physical_transport_active=False,
        ))
        self.assertEqual("waiting", waiting.status)
        self.assertEqual("retry_scheduled", waiting.reason_id)
        self.assertEqual(50.0, waiting.blocked_for_seconds)

        aged_future = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=100.0,
            head_state="retry_wait",
            retry_at_wall=10_300.0,
            physical_transport_active=False,
        ))
        self.assertEqual("stalled", aged_future.status)
        self.assertEqual("consumer_no_progress", aged_future.reason_id)
        self.assertEqual(10_300.0, aged_future.expected_deadline_wall)
        self.assertEqual("retry_if_safe", aged_future.available_actions[1])

        expired = project_watch_health(
            WatchHealthFacts(
                pending_count=1,
                first_pending_monotonic=100.0,
                head_state="retry_wait",
                retry_at_wall=9_900.0,
                physical_transport_active=False,
            ),
            now_monotonic=200.0,
            now_wall=10_000.0,
        )
        self.assertEqual("stalled", expired.status)
        self.assertEqual(9_900.0, expired.retry_at_wall)
        self.assertEqual("retry_if_safe", expired.available_actions[1])

    def test_elapsed_wall_jump_does_not_hide_monotonic_stall(self) -> None:
        """Use monotonic elapsed time for a queue with no confirmed progress.

        Returns:
            None: A wall-clock value cannot shorten the no-progress duration.
        """
        result = self.project(WatchHealthFacts(
            pending_count=2,
            first_pending_monotonic=(
                200.0 - WATCH_HEALTH_NO_PROGRESS_SECONDS - 1.0
            ),
            head_state="inventory",
            physical_transport_active=False,
            last_admitted_wall=9_999.0,
        ))
        self.assertEqual("stalled", result.status)
        self.assertEqual("consumer_no_progress", result.reason_id)
        self.assertEqual("queue", result.scope)
        self.assertEqual(WATCH_HEALTH_NO_PROGRESS_SECONDS + 1.0,
                         result.blocked_for_seconds)
        self.assertEqual(9_999.0, result.last_admitted_wall)

    def test_recent_terminal_disposition_resets_stall_age(self) -> None:
        """Measure useful progress from a terminal disposition, not admission.

        Returns:
            None: A recent verified outcome keeps remaining FIFO work waiting.
        """
        result = self.project(WatchHealthFacts(
            pending_count=2,
            first_pending_monotonic=1.0,
            last_terminal_disposition_monotonic=150.0,
            last_terminal_disposition_wall=9_950.0,
            head_state="inventory",
            physical_transport_active=False,
        ))
        self.assertEqual("waiting", result.status)
        self.assertEqual(50.0, result.blocked_for_seconds)
        self.assertEqual(9_950.0, result.last_terminal_disposition_wall)

    def test_consumer_progress_can_advance_without_an_upload_result(self) -> None:
        """Treat a concrete FIFO milestone as progress even before a receipt.

        Returns:
            None: A heartbeat alone cannot hide a stalled oldest item.
        """
        facts = WatchHealthFacts(
            pending_count=1, first_pending_monotonic=100.0,
            head_state="inventory", physical_transport_active=False,
            consumer_phase="inventory", consumer_heartbeat_monotonic=199.9,
        )
        self.assertEqual("consumer_no_progress", self.project(facts).reason_id)
        result = self.project(replace(
            facts, consumer_progress_monotonic=198.0,
            consumer_progress_wall=9_998.0,
            consumer_progress_phase="source_prepared",
        ))
        self.assertEqual("consumer_working", result.reason_id)
        self.assertEqual(2.0, result.consumer_progress_age_seconds)
        self.assertEqual("source_prepared", result.consumer_progress_phase)

    def test_unknown_transport_ownership_is_not_reported_as_failed(self) -> None:
        """Keep dispatch uncertainty separate from a known inactive transport.

        Returns:
            None: The projection offers inspection and retains the source.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=1.0,
            head_state="uploading",
            consumer_phase="dispatch",
            physical_transport_active=None,
        ))
        self.assertEqual("waiting", result.status)
        self.assertEqual("transport_state_unknown", result.reason_id)
        self.assertIn("retain_queue", result.available_actions)

    def test_uncertain_head_waits_for_passive_transport_state_before_review(self) -> None:
        """Never suggest receipt mutation while physical transport is active.

        Returns:
            None: Active transport is projected before uncertain-head review.
        """
        result = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            head_state="uncertain",
            physical_transport_active=True,
        ))
        self.assertEqual("transport_active", result.reason_id)
        self.assertNotIn("review_receipt", result.available_actions)

        unknown = self.project(WatchHealthFacts(
            pending_count=1,
            first_pending_monotonic=150.0,
            head_state="uncertain",
            consumer_phase="dispatch",
            physical_transport_active=None,
        ))
        self.assertEqual("transport_state_unknown", unknown.reason_id)
        self.assertNotIn("review_receipt", unknown.available_actions)

    def test_journal_failure_is_actionable_and_never_projects_healthy(self) -> None:
        """Fail closed when the accepted-work journal cannot be trusted.

        Returns:
            None: Recovery actions retain the original queue for review.
        """
        result = self.project(WatchHealthFacts(
            pending_count=0,
            journal_failure=True,
            capture_active=True,
        ))
        self.assertEqual("blocked", result.status)
        self.assertEqual("journal_unavailable", result.reason_id)
        self.assertEqual("journal", result.blocking_owner)
        self.assertIn("retain_queue", result.available_actions)

    def test_empty_active_capture_requires_responsive_producer_evidence(self) -> None:
        """Detect a producer that stopped progressing before finding work.

        Returns:
            None: An old producer heartbeat is a queue-scope stall even when empty.
        """
        result = self.project(WatchHealthFacts(
            capture_active=True,
            producer_phase="scanning",
            producer_started_monotonic=100.0,
            producer_heartbeat_monotonic=100.0,
        ))
        self.assertEqual("stalled", result.status)
        self.assertEqual("producer_no_progress", result.reason_id)
        self.assertEqual("producer", result.blocking_owner)
        self.assertEqual("queue", result.scope)

    def test_waiting_producer_matches_the_reported_healthy_idle_checkpoint(self) -> None:
        """Keep the production waiting phase healthy after a verified scan.

        Returns:
            None: Heartbeat age stays separate from verified discovery progress.
        """
        result = self.project(WatchHealthFacts(
            capture_active=True,
            producer_phase="waiting",
            producer_started_monotonic=100.0,
            producer_heartbeat_monotonic=199.9,
            last_successful_scan_wall=9_999.0,
            last_successful_scan_monotonic=199.0,
            last_verified_scan_monotonic=199.0,
            pending_count=0,
        ))
        self.assertEqual("healthy", result.status)
        self.assertEqual("healthy_idle", result.reason_id)
        self.assertEqual("not_applicable", result.transport_state)
        self.assertEqual(0, result.pending_count)
        self.assertAlmostEqual(0.1, result.producer_heartbeat_age_seconds)
        self.assertEqual(1.0, result.producer_scan_age_seconds)
        self.assertEqual(1.0, result.no_progress_seconds)

    def test_long_photo_idle_stays_healthy_when_periodic_scans_are_fresh(self) -> None:
        """Treat fresh repeated discovery as healthy even after long photo idle.

        Returns:
            None: An empty folder does not become an error solely with elapsed time.
        """
        result = project_watch_health(
            WatchHealthFacts(
                capture_active=True,
                producer_phase="waiting",
                producer_started_monotonic=1.0,
                producer_heartbeat_monotonic=10_799.9,
                last_successful_scan_monotonic=10_799.0,
                last_verified_scan_monotonic=10_799.0,
            ),
            now_monotonic=10_800.0,
            now_wall=50_000.0,
        )
        self.assertEqual("healthy", result.status)
        self.assertEqual(1.0, result.no_progress_seconds)

    def test_fresh_heartbeat_cannot_hide_a_scan_that_never_completes(self) -> None:
        """Use scan completion evidence separately from producer heartbeats.

        Returns:
            None: A responsive thread with no completed scan eventually stalls.
        """
        result = self.project(WatchHealthFacts(
            capture_active=True,
            producer_phase="scanning",
            producer_started_monotonic=100.0,
            producer_phase_started_monotonic=100.0,
            producer_scan_started_monotonic=100.0,
            producer_heartbeat_monotonic=199.9,
            pending_count=0,
        ))
        self.assertEqual("stalled", result.status)
        self.assertEqual("producer_no_progress", result.reason_id)
        self.assertAlmostEqual(0.1, result.producer_heartbeat_age_seconds)
        self.assertIsNone(result.producer_scan_age_seconds)
        self.assertEqual(100.0, result.producer_phase_age_seconds)
        self.assertEqual(100.0, result.no_progress_seconds)
        self.assertEqual(100.0, result.blocker_age_seconds)

    def test_filesystem_completion_does_not_verify_queue_reconciliation(self) -> None:
        """Keep publication and discovery checkpoints independent.

        Returns:
            None: A recently enumerated folder cannot heal an unverified queue.
        """
        result = self.project(WatchHealthFacts(
            capture_active=True, producer_phase="waiting",
            producer_started_monotonic=100.0,
            producer_heartbeat_monotonic=199.9,
            last_completed_scan_monotonic=199.0,
            last_completed_scan_wall=9_999.0,
            last_successful_scan_monotonic=198.0,
            last_successful_scan_wall=9_998.0,
        ))
        self.assertEqual("stalled", result.status)
        self.assertEqual("producer_no_progress", result.reason_id)
        self.assertIsNone(result.producer_scan_age_seconds)
        self.assertIsNone(result.last_verified_scan_wall)
        self.assertEqual(9_998.0, result.last_successful_scan_wall)

    def test_stale_producer_heartbeat_remains_secondary_to_live_transport(self) -> None:
        """Expose stale discovery while retaining a transport as primary owner.

        Returns:
            None: The active request remains the headline and producer stall stays
                visible among simultaneous conditions.
        """
        result = self.project(WatchHealthFacts(
            capture_active=True,
            producer_phase="waiting",
            producer_started_monotonic=1.0,
            producer_heartbeat_monotonic=100.0,
            last_verified_scan_monotonic=199.0,
            pending_count=1,
            first_pending_monotonic=198.0,
            physical_transport_active=True,
            transport_phase="request",
        ))
        self.assertEqual("waiting", result.status)
        self.assertEqual("transport_active", result.reason_id)
        self.assertTrue(any(
            condition.owner == "producer"
            and condition.reason_id == "producer_no_progress"
            for condition in result.active_conditions
        ))

    def test_publication_wait_exposes_phase_age_and_failed_outcome(self) -> None:
        """Project exact publication ownership without confusing timeout and success.

        Returns:
            None: A failed publisher is blocked with its monotonic age and safe
                inspection action; a live publisher remains a wait.
        """
        waiting = self.project(WatchHealthFacts(
            lifecycle_wait=True,
            lifecycle_phase="force_finish_publication",
            lifecycle_started_monotonic=120.0,
            lifecycle_durable=False,
            physical_transport_active=True,
        ))
        self.assertEqual("waiting", waiting.status)
        self.assertEqual("lifecycle_wait", waiting.reason_id)
        self.assertEqual("force_finish_publication", waiting.lifecycle_phase)
        self.assertEqual(80.0, waiting.lifecycle_age_seconds)
        self.assertFalse(waiting.lifecycle_durable)
        self.assertEqual("inspect_lifecycle", waiting.next_action)

        failed = self.project(WatchHealthFacts(
            lifecycle_phase="retained_stop_publication",
            lifecycle_started_monotonic=150.0,
            lifecycle_failed=True,
            lifecycle_durable=False,
        ))
        self.assertEqual("blocked", failed.status)
        self.assertEqual("lifecycle_wait", failed.reason_id)
        self.assertTrue(failed.lifecycle_failed)
        self.assertEqual(50.0, failed.lifecycle_age_seconds)

    def test_durable_force_finish_projects_retained_work(self) -> None:
        """Treat readback-confirmed Force Finish as retained pending work.

        Returns:
            None: Durable closure remains reviewable and is not a transport result.
        """
        result = self.project(WatchHealthFacts(
            pending_count=2,
            head_state="force_finished",
            lifecycle_durable=True,
        ))
        self.assertEqual("blocked", result.status)
        self.assertEqual("retained_stop", result.reason_id)
        self.assertTrue(result.lifecycle_durable)
        self.assertEqual("review_retained_queue", result.next_action)

    def test_incomplete_discovery_keeps_reason_and_checkpoint_age(self) -> None:
        """Expose incomplete folder discovery separately from accepted FIFO work.

        Returns:
            None: A partial scan keeps its stable reason, checkpoint age and
                retry action without claiming the accepted queue failed.
        """
        result = self.project(WatchHealthFacts(
            pending_count=3,
            discovery_incomplete=True,
            discovery_reason="scan_incomplete",
            discovery_checkpoint_monotonic=170.0,
        ))
        self.assertEqual("waiting", result.status)
        self.assertEqual("producer_failed", result.reason_id)
        self.assertTrue(result.discovery_incomplete)
        self.assertEqual("scan_incomplete", result.discovery_reason)
        self.assertEqual(30.0, result.discovery_checkpoint_age_seconds)
        self.assertEqual("inspect_sources", result.next_action)

    def test_completed_lifecycle_phase_does_not_remain_a_wait(self) -> None:
        """Keep an ended owner phase from projecting as a live lifecycle wait.

        Returns:
            None: Historical phase evidence is retained while unrelated pending
                work is classified from its current transport state.
        """
        result = self.project(WatchHealthFacts(
            lifecycle_phase="physical_transport_exit",
            lifecycle_started_monotonic=180.0,
            lifecycle_wait=False,
        ))
        self.assertEqual("healthy", result.status)
        self.assertEqual("healthy_idle", result.reason_id)
        self.assertEqual("physical_transport_exit", result.lifecycle_phase)


if __name__ == "__main__":
    unittest.main()
