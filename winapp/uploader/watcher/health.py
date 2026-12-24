# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/health.py
# Module Type: Watcher Health Projection
# Purpose: Project owner-supplied liveness facts into a stable, side-effect-free health state.
# Responsibilities:
#   - Separate true no-progress stalls from active transport and scheduled retry.
#   - Expose bounded machine reason, owner, scope, deadline and safe action identifiers.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Project already captured Watcher facts without performing I/O or owner calls."""

from dataclasses import dataclass
from typing import Literal


# Purpose: Give unattended accepted work time to make observable progress.
# Type: float. Units: seconds. Scope: one active Watcher queue projection.
# Consumers: project_watch_health.
# Rationale: A minute is the existing test-owned observation budget; active
# transport and valid server retry deadlines remain waiting regardless of age.
WATCH_HEALTH_NO_PROGRESS_SECONDS = 60.0

WatchHealthStatus = Literal["healthy", "waiting", "stalled", "blocked"]
WatchProducerPhase = Literal[
    "starting", "waiting", "scanning", "publishing", "recovery",
    "stopping", "stopped", "finished", "idle", "running",
]
WatchHealthRecoveryOwner = Literal["none", "producer", "consumer"]
WatchConsumerProgressPhase = Literal[
    "head_selected", "stability_verified", "source_prepared",
    "inventory_complete", "dispatch_recorded", "receipt_confirmed",
    "terminal_disposition",
]
WatchRecoveryState = Literal["retrying", "retaining_owner"]
WatchHealthOwner = Literal[
    "none", "producer", "journal", "consumer", "transport", "lifecycle",
    "pipeline", "target",
]
WatchHealthScope = Literal["none", "item", "queue", "target", "profile", "app"]
WatchHealthReason = Literal[
    "healthy_idle", "producer_failed", "journal_unavailable",
    "lifecycle_wait", "retained_stop", "transport_active",
    "transport_state_unknown", "rate_limited", "retry_scheduled",
    "uncertain_head", "authorization_required", "blocked_head",
    "consumer_working", "consumer_no_progress", "producer_no_progress",
    "pipeline_held", "discovery_incomplete", "discovery_capacity_refused",
    "discovery_journal_unavailable", "lease_contended", "lease_unavailable",
    "lease_identity_changed", "lease_unverified",
]
WatchHealthAction = Literal[
    "inspect_sources", "retry_discovery", "review_queue", "retain_queue",
    "inspect_lifecycle", "review_retained_queue", "inspect_transport",
    "review_receipt", "reconnect_same_target", "review_head",
    "wait_until_retry", "inspect_blocker", "retry_if_safe", "inspect_status",
    "wait_for_pipeline",
]
WatchHealthTransportState = Literal[
    "active", "idle", "unknown", "not_applicable",
]
WatchHealthTransportPhase = Literal[
    "unknown", "slot", "dns", "connect", "tls", "request", "headers", "body",
]
WatchHealthReceiptState = Literal[
    "confirmed", "none", "unknown", "not_applicable",
]
WatchHealthLeaseRole = Literal["profile", "target"]
WatchHealthLeaseReason = Literal[
    "held", "contended", "unavailable", "identity_changed", "unverified",
    "unknown", "not_applicable",
]
WatchHealthLeaseStage = Literal[
    "workspace_directory", "lock_open", "native_lock", "workspace_verify",
    "compatibility_marker", "marker_identity",
]
WatchHealthLifecyclePhase = Literal[
    "retained_stop_publication", "force_finish_publication", "producer_exit",
    "physical_transport_completion", "physical_transport_exit",
    "recovery_decision_exit", "ownership_cleanup", "discovery",
]
WatchDiscoveryReason = Literal[
    "scan_incomplete", "capacity_refused", "journal_unavailable",
]


@dataclass(frozen=True)
class WatchHealthFacts:
    """Capture non-secret producer, consumer, transport and lifecycle evidence.

    Wall timestamps are durable/display evidence; monotonic fields are only for
    elapsed time in this process. A live monotonic retry deadline is authoritative
    while its exact process-local anchor exists and is never restored across
    process restart. For physical transport,
    None means ownership is unknown, False means no live transport, and True
    means a completion witness remains pending. Lifecycle phase and discovery
    reason are None when no such phase or incomplete discovery is known;
    lifecycle durability is None when no publication result applies, False when
    not readback-confirmed, and True only after durable readback. Monotonic
    onset/checkpoint values are None when the owner has no trustworthy anchor.
    ``consumer_phase_started_monotonic`` measures the active owner's phase,
    separately from useful-progress age. Receipt state distinguishes a known
    empty history, an unknown projection and a queue that has no receipt scope.
    A photo operation retry identifies a head that already selected the durable
    receipt protocol and can use passive recovery status in primary views.
    Lease facts are immutable owner-cached diagnostics. A missing diagnostic is
    represented as unknown unless a target lease is not applicable; held age
    uses only the lease owner's verified acquisition timestamp.
    """

    producer_phase: WatchProducerPhase | None = None
    producer_started_monotonic: float | None = None
    producer_heartbeat_monotonic: float | None = None
    producer_phase_started_monotonic: float | None = None
    producer_scan_started_monotonic: float | None = None
    last_completed_scan_monotonic: float | None = None
    last_verified_scan_monotonic: float | None = None
    consecutive_scan_failures: int = 0
    last_journal_publication_monotonic: float | None = None
    last_journal_publication_wall: float | None = None
    last_successful_scan_wall: float | None = None
    last_successful_scan_monotonic: float | None = None
    last_completed_scan_wall: float | None = None
    last_verified_scan_wall: float | None = None
    last_admitted_wall: float | None = None
    last_admitted_monotonic: float | None = None
    last_confirmed_upload_wall: float | None = None
    last_confirmed_upload_monotonic: float | None = None
    last_terminal_disposition_wall: float | None = None
    last_terminal_disposition_monotonic: float | None = None
    first_pending_monotonic: float | None = None
    consumer_phase: str | None = None
    consumer_phase_started_monotonic: float | None = None
    consumer_heartbeat_monotonic: float | None = None
    consumer_progress_monotonic: float | None = None
    consumer_progress_wall: float | None = None
    consumer_progress_phase: WatchConsumerProgressPhase | None = None
    recovery_state: WatchRecoveryState | None = None
    recovery_owner: WatchHealthRecoveryOwner = "none"
    head_state: str | None = None
    head_phase: str | None = None
    photo_operation_retry: bool = False
    pending_count: int = 0
    retry_at_wall: float | None = None
    retry_monotonic_deadline: float | None = None
    http_status: int | None = None
    physical_transport_active: bool | None = None
    transport_phase: WatchHealthTransportPhase | None = None
    transport_phase_started_monotonic: float | None = None
    transport_request_started: bool | None = None
    receipt_state: WatchHealthReceiptState = "unknown"
    producer_failure: bool = False
    journal_failure: bool = False
    lifecycle_wait: bool = False
    lifecycle_phase: WatchHealthLifecyclePhase | None = None
    lifecycle_started_monotonic: float | None = None
    lifecycle_failed: bool = False
    lifecycle_durable: bool | None = None
    discovery_incomplete: bool = False
    discovery_reason: WatchDiscoveryReason | None = None
    discovery_checkpoint_monotonic: float | None = None
    discovery_started_monotonic: float | None = None
    pipeline_held: bool | None = None
    capture_active: bool = False
    finish_active: bool = False
    retained_stop: bool = False
    lease_facts: tuple["WatchHealthLeaseFact", ...] = ()


@dataclass(frozen=True)
class WatchHealthLeaseFact:
    """Retain one fixed local lease diagnostic without physical identifiers.

    Args:
        role (WatchHealthLeaseRole): Profile-wide or exact target lease owner.
        reason (WatchHealthLeaseReason): Cached state or acquisition failure.
        stage (WatchHealthLeaseStage | None): Local stage, when established.
        held_since_monotonic (float | None): Verified in-process lease onset.
        observed_monotonic (float | None): Time an acquisition failure was
            captured by the owner; never a lease-held timestamp.

    Returns:
        None: This frozen record stores only fixed enums and monotonic values.
    """

    role: WatchHealthLeaseRole
    reason: WatchHealthLeaseReason
    stage: WatchHealthLeaseStage | None
    held_since_monotonic: float | None = None
    observed_monotonic: float | None = None


@dataclass(frozen=True)
class WatchHealthLeaseDetail:
    """Project a cached lease fact into a safe display state.

    Args:
        role (WatchHealthLeaseRole): Profile-wide or target lease owner.
        reason (WatchHealthLeaseReason): State established by the lease owner.
        stage (WatchHealthLeaseStage | None): Known local acquisition stage.
        elapsed_seconds (float | None): Verified held age or failure observation
            age; None means no trustworthy monotonic anchor.

    Returns:
        None: This frozen record contains no path, process or target identifier.
    """

    role: WatchHealthLeaseRole
    reason: WatchHealthLeaseReason
    stage: WatchHealthLeaseStage | None
    elapsed_seconds: float | None


@dataclass(frozen=True)
class WatchHealthSnapshot:
    """Describe one projection without paths, credentials or live owners.

    None values are preserved as unknown/not applicable: physical transport
    None is unknown, lifecycle phase None means no known phase, durability None
    means no publication result applies, and missing monotonic ages mean there
    was no trustworthy in-process onset/checkpoint. ``no_progress_seconds`` is
    queue progress age; ``blocker_age_seconds`` is the actual owner/condition
    age when that owner supplied a stable onset. Transport phase age remains
    visible during caller-side slot admission, before physical worker entry.
    Simultaneous conditions remain in ``active_conditions`` even when one
    reason is chosen for the headline.
    """

    status: WatchHealthStatus
    reason_id: WatchHealthReason
    blocking_owner: WatchHealthOwner
    scope: WatchHealthScope
    blocked_for_seconds: float | None
    expected_deadline_wall: float | None
    last_successful_scan_wall: float | None
    last_confirmed_upload_wall: float | None
    last_terminal_disposition_wall: float | None
    last_admitted_wall: float | None
    retry_at_wall: float | None
    pending_count: int
    physical_transport_active: bool | None
    transport_state: WatchHealthTransportState
    transport_phase: WatchHealthTransportPhase | None
    transport_phase_age_seconds: float | None
    transport_request_started: bool | None
    receipt_state: WatchHealthReceiptState
    blocker_age_seconds: float | None
    no_progress_seconds: float | None
    active_conditions: tuple["WatchHealthCondition", ...]
    producer_failure: bool
    journal_failure: bool
    pipeline_held: bool | None
    capture_active: bool
    finish_active: bool
    retained_stop: bool
    producer_phase: WatchProducerPhase | None
    producer_heartbeat_age_seconds: float | None
    producer_phase_age_seconds: float | None
    producer_scan_age_seconds: float | None
    last_completed_scan_monotonic: float | None
    last_completed_scan_wall: float | None
    last_verified_scan_wall: float | None
    last_admitted_monotonic: float | None
    consecutive_scan_failures: int
    last_journal_publication_monotonic: float | None
    last_journal_publication_wall: float | None
    journal_publication_age_seconds: float | None
    consumer_phase: str | None
    consumer_phase_age_seconds: float | None
    consumer_heartbeat_age_seconds: float | None
    consumer_progress_age_seconds: float | None
    consumer_progress_monotonic: float | None
    consumer_progress_wall: float | None
    consumer_progress_phase: WatchConsumerProgressPhase | None
    recovery_state: WatchRecoveryState | None
    recovery_owner: WatchHealthRecoveryOwner
    available_actions: tuple[WatchHealthAction, ...]
    lifecycle_phase: WatchHealthLifecyclePhase | None
    lifecycle_active: bool
    lifecycle_age_seconds: float | None
    lifecycle_failed: bool
    lifecycle_durable: bool | None
    discovery_incomplete: bool
    discovery_reason: WatchDiscoveryReason | None
    discovery_checkpoint_age_seconds: float | None
    next_action: WatchHealthAction | None
    lease_details: tuple[WatchHealthLeaseDetail, ...]


@dataclass(frozen=True)
class WatchHealthCondition:
    """Describe one simultaneously observed blocker without selecting a winner.

    None elapsed time means the owner did not publish a trustworthy monotonic
    onset. Each action tuple is constrained to the condition's own scope.
    """

    owner: WatchHealthOwner
    phase: str | None
    reason_id: WatchHealthReason
    scope: WatchHealthScope
    elapsed_seconds: float | None
    deadline_wall: float | None
    actions: tuple[WatchHealthAction, ...]


def _producer_health_ages(
    facts: WatchHealthFacts,
    now_monotonic: float,
) -> tuple[float | None, float | None, float | None]:
    """Measure heartbeat, verified-scan and current-operation ages.

    Args:
        facts (WatchHealthFacts): Immutable producer evidence from its owner.
        now_monotonic (float): Current monotonic time for elapsed measurements.
    Returns:
        tuple[float | None, float | None, float | None]: Heartbeat age,
            verified-scan age and active-operation age in that order. Missing
            trustworthy anchors remain ``None``.
    """
    def elapsed(anchor: float | None) -> float | None:
        """Measure one producer checkpoint without wall-clock dependence.

        Args:
            anchor (float | None): Monotonic checkpoint or no evidence.
        Returns:
            float | None: Nonnegative age, or ``None`` when unknown.
        """
        return None if anchor is None else max(0.0, now_monotonic - anchor)

    verified_scan_anchor = facts.last_verified_scan_monotonic
    if (verified_scan_anchor is None
            and facts.last_completed_scan_monotonic is None):
        # Older projections supplied only the successful-scan checkpoint.
        # A newer returned attempt proves that this compatibility anchor is
        # stale and must not heal a failed or unverified journal publication.
        verified_scan_anchor = facts.last_successful_scan_monotonic
    verified_scan_age = elapsed(verified_scan_anchor)
    active_operation_anchor = (
        facts.producer_scan_started_monotonic
        if facts.producer_phase == "scanning"
        and facts.producer_scan_started_monotonic is not None else
        facts.producer_phase_started_monotonic
        if facts.producer_phase == "publishing"
        and facts.producer_phase_started_monotonic is not None else
        verified_scan_anchor
        if verified_scan_anchor is not None else
        facts.producer_started_monotonic
    )
    return (
        elapsed(facts.producer_heartbeat_monotonic),
        verified_scan_age,
        elapsed(active_operation_anchor),
    )


def _producer_phase_is_responsive(phase: WatchProducerPhase | None) -> bool:
    """Return whether the phase belongs to an active capture producer.

    Args:
        phase (WatchProducerPhase | None): Shared producer phase contract.
    Returns:
        bool: Whether this phase can represent active capture work.
    """
    return phase in (
        "starting", "waiting", "scanning", "publishing", "recovery",
        "idle", "running",
    )


def _producer_health_issue(
    facts: WatchHealthFacts,
    now_monotonic: float,
) -> tuple[bool, float | None, float | None]:
    """Share producer stall detection and blocker age across health projections.

    Args:
        facts (WatchHealthFacts): Immutable producer evidence from its owner.
        now_monotonic (float): Current monotonic time for elapsed measurements.
    Returns:
        tuple[bool, float | None, float | None]: Whether producer liveness is
            impaired, blocker age (heartbeat first when stale), and useful
            progress age from verified discovery rather than heartbeat.
    """
    heartbeat_age, verified_scan_age, operation_age = _producer_health_ages(
        facts, now_monotonic,
    )
    startup_age = (
        None if facts.producer_started_monotonic is None else
        max(0.0, now_monotonic - facts.producer_started_monotonic)
    )
    progress_age = min(
        (age for age in (verified_scan_age, startup_age) if age is not None),
        default=None,
    )
    heartbeat_stale = (
        heartbeat_age is not None
        and heartbeat_age >= WATCH_HEALTH_NO_PROGRESS_SECONDS
    )
    progress_stale = (
        progress_age is None
        or progress_age >= WATCH_HEALTH_NO_PROGRESS_SECONDS
    )
    issue = (
        heartbeat_stale or progress_stale
        or not _producer_phase_is_responsive(facts.producer_phase)
    )
    if not issue:
        return False, progress_age, progress_age
    if heartbeat_stale:
        return True, heartbeat_age, progress_age
    if progress_stale:
        return True, progress_age, progress_age
    phase_age = (
        None if facts.producer_phase_started_monotonic is None else
        max(0.0, now_monotonic - facts.producer_phase_started_monotonic)
    )
    return (
        True, phase_age if phase_age is not None else operation_age, progress_age,
    )


def _consumer_work_anchor(facts: WatchHealthFacts) -> float | None:
    """Find the most recent concrete evidence that the FIFO advanced.

    Args:
        facts (WatchHealthFacts): Current queue, consumer and receipt evidence.
    Returns:
        float | None: Monotonic milestone or the current phase start if the
            worker has yet to publish a milestone for its pending work.
    """
    return max(
        (anchor for anchor in (
            facts.last_confirmed_upload_monotonic,
            facts.last_terminal_disposition_monotonic,
            facts.consumer_progress_monotonic,
            facts.first_pending_monotonic,
        ) if anchor is not None),
        default=facts.consumer_phase_started_monotonic,
    )


def _observed_conditions(
    facts: WatchHealthFacts,
    *,
    now_monotonic: float,
    now_wall: float,
    retry_at_wall: float | None,
) -> tuple[WatchHealthCondition, ...]:
    """Keep every simultaneously observed blocker with its own safe actions.

    Args:
        facts (WatchHealthFacts): Cached owner facts from the Watcher worker.
        now_monotonic (float): Current monotonic time for live ages.
        now_wall (float): Current wall time for deadline comparison.
        retry_at_wall (float | None): Effective persisted or monotonic-floor retry.

    Returns:
        tuple[WatchHealthCondition, ...]: Ordered non-secret conditions with
            independent owner, phase, duration, deadline and scoped actions.
    """
    def age(anchor: float | None) -> float | None:
        """Return a nonnegative live age when the source owner supplied an onset.

        Args:
            anchor (float | None): Owner-provided monotonic onset.

        Returns:
            float | None: Elapsed seconds, or None when unknown.
        """
        return None if anchor is None else max(0.0, now_monotonic - anchor)

    conditions: list[WatchHealthCondition] = []
    phase_age = age(facts.consumer_phase_started_monotonic)
    transport_phase_age = age(facts.transport_phase_started_monotonic)
    discovery_age = age(
        facts.discovery_started_monotonic
        if facts.discovery_started_monotonic is not None
        else facts.discovery_checkpoint_monotonic,
    )
    lifecycle_age = age(facts.lifecycle_started_monotonic)
    consumer_progress_age = age(_consumer_work_anchor(facts))
    if facts.journal_failure:
        conditions.append(WatchHealthCondition(
            "journal", None, "journal_unavailable", "queue", None, None,
            ("review_queue", "retain_queue"),
        ))
    if (facts.lifecycle_wait or facts.lifecycle_failed or facts.retained_stop
            or facts.lifecycle_durable is True and facts.pending_count > 0):
        conditions.append(WatchHealthCondition(
            "lifecycle", facts.lifecycle_phase,
            "retained_stop" if facts.retained_stop else "lifecycle_wait",
            "queue" if facts.retained_stop else "app", lifecycle_age, None,
            ("inspect_lifecycle", "retain_queue"),
        ))
    if (facts.producer_failure or facts.discovery_incomplete) and not (
            facts.discovery_reason == "journal_unavailable"
            and facts.journal_failure):
        discovery_reason_id: WatchHealthReason = {
            "scan_incomplete": "discovery_incomplete",
            "capacity_refused": "discovery_capacity_refused",
            "journal_unavailable": "discovery_journal_unavailable",
        }.get(facts.discovery_reason, "producer_failed")
        discovery_owner: WatchHealthOwner = (
            "journal" if facts.discovery_reason == "journal_unavailable"
            else "producer"
        )
        discovery_actions: tuple[WatchHealthAction, ...] = (
            ("review_queue", "retain_queue")
            if discovery_owner == "journal" else
            ("inspect_sources", "retry_discovery", "retain_queue")
        )
        conditions.append(WatchHealthCondition(
            discovery_owner, facts.producer_phase, discovery_reason_id, "queue",
            discovery_age, None, discovery_actions,
        ))
    if facts.pipeline_held is True and not facts.capture_active:
        conditions.append(WatchHealthCondition(
            "pipeline", None, "pipeline_held", "profile", None, None,
            ("wait_for_pipeline", "inspect_status"),
        ))
    lease_failure_reasons: dict[str, WatchHealthReason] = {
        "contended": "lease_contended",
        "unavailable": "lease_unavailable",
        "identity_changed": "lease_identity_changed",
        "unverified": "lease_unverified",
    }
    for lease in facts.lease_facts:
        reason_id = lease_failure_reasons.get(lease.reason)
        if reason_id is None:
            continue
        anchor = lease.observed_monotonic
        owner: WatchHealthOwner = (
            "pipeline" if lease.role == "profile" else "target"
        )
        scope: WatchHealthScope = (
            "profile" if lease.role == "profile" else "target"
        )
        conditions.append(WatchHealthCondition(
            owner,
            f"{lease.role}:{lease.stage}" if lease.stage is not None else lease.role,
            reason_id, scope, age(anchor), None,
            ("inspect_status", "retain_queue"),
        ))
    if facts.pending_count > 0:
        if facts.physical_transport_active is True:
            conditions.append(WatchHealthCondition(
                "transport", facts.transport_phase or facts.consumer_phase,
                "transport_active", "item",
                transport_phase_age if facts.transport_phase is not None else phase_age,
                None, ("inspect_transport", "retain_queue"),
            ))
        elif facts.physical_transport_active is None:
            conditions.append(WatchHealthCondition(
                "transport", facts.consumer_phase, "transport_state_unknown",
                "item", phase_age, None,
                ("inspect_transport", "retain_queue"),
            ))
        elif facts.head_state == "uncertain":
            conditions.append(WatchHealthCondition(
                "consumer", facts.consumer_phase, "uncertain_head", "item",
                phase_age, None, ("review_receipt", "retain_queue"),
            ))
        elif facts.head_state == "auth_required":
            conditions.append(WatchHealthCondition(
                "consumer", facts.consumer_phase, "authorization_required",
                "item", phase_age, None,
                ("reconnect_same_target", "retain_queue"),
            ))
        elif facts.head_state == "blocked":
            conditions.append(WatchHealthCondition(
                "consumer", facts.consumer_phase, "blocked_head", "item",
                phase_age, None, ("review_head", "retain_queue"),
            ))
        elif retry_at_wall is not None and retry_at_wall > now_wall:
            conditions.append(WatchHealthCondition(
                "transport" if facts.http_status == 429 else "consumer",
                facts.consumer_phase,
                "rate_limited" if facts.http_status == 429 else "retry_scheduled",
                "item", phase_age, retry_at_wall,
                ("wait_until_retry", "retain_queue"),
            ))
        else:
            has_stalled = (
                consumer_progress_age is not None
                and consumer_progress_age >= WATCH_HEALTH_NO_PROGRESS_SECONDS
            )
            conditions.append(WatchHealthCondition(
                "consumer", facts.consumer_phase,
                "consumer_no_progress" if has_stalled else "consumer_working",
                "queue" if facts.pending_count > 1 else "item",
                consumer_progress_age if consumer_progress_age is not None
                else phase_age,
                None,
                ("inspect_blocker", "retry_if_safe", "retain_queue")
                if has_stalled else ("inspect_status", "retain_queue"),
            ))
    producer_issue, producer_issue_age, _producer_progress_age = _producer_health_issue(
        facts, now_monotonic,
    )
    if facts.capture_active and producer_issue:
        conditions.append(WatchHealthCondition(
            "producer", facts.producer_phase, "producer_no_progress", "queue",
            producer_issue_age, None,
            ("inspect_sources", "retry_discovery", "retain_queue"),
        ))
    return tuple(conditions)


def project_watch_health(
    facts: WatchHealthFacts,
    *,
    now_monotonic: float,
    now_wall: float,
) -> WatchHealthSnapshot:
    """Project facts into one stable state using caller-supplied clock readings.

    Args:
        facts (WatchHealthFacts): Immutable owner facts captured before projection.
        now_monotonic (float): Current monotonic seconds for live elapsed time.
        now_wall (float): Current Unix seconds for displayed timestamps/deadlines.

    Returns:
        WatchHealthSnapshot: Bounded reason, owner, scope, progress age and
            safe action identifiers. No owner, filesystem, network or GUI is called.
    """
    retry_at_wall = facts.retry_at_wall
    if facts.retry_monotonic_deadline is not None:
        remaining_retry = facts.retry_monotonic_deadline - now_monotonic
        retry_at_wall = (
            now_wall + remaining_retry if remaining_retry > 0 else None
        )
    transport_phase_age = (
        None if facts.transport_phase_started_monotonic is None else
        max(0.0, now_monotonic - facts.transport_phase_started_monotonic)
    )
    lease_details = tuple(
        WatchHealthLeaseDetail(
            lease.role,
            lease.reason,
            lease.stage,
            (
                None if (anchor := (
                    lease.held_since_monotonic
                    if lease.reason == "held" else lease.observed_monotonic
                )) is None else max(0.0, now_monotonic - anchor)
            ),
        )
        for lease in facts.lease_facts
    )
    conditions = _observed_conditions(
        facts, now_monotonic=now_monotonic, now_wall=now_wall,
        retry_at_wall=retry_at_wall,
    )
    heartbeat_age, verified_scan_age, _ = _producer_health_ages(
        facts, now_monotonic,
    )
    common = {
        "last_successful_scan_wall": facts.last_successful_scan_wall,
        "last_completed_scan_wall": facts.last_completed_scan_wall,
        "last_verified_scan_wall": (
            facts.last_verified_scan_wall
            if facts.last_verified_scan_wall is not None else
            facts.last_successful_scan_wall
            if facts.last_completed_scan_monotonic is None else
            None
        ),
        "last_admitted_monotonic": facts.last_admitted_monotonic,
        "last_confirmed_upload_wall": facts.last_confirmed_upload_wall,
        "last_terminal_disposition_wall": facts.last_terminal_disposition_wall,
        "last_admitted_wall": facts.last_admitted_wall,
        "retry_at_wall": retry_at_wall,
        "pending_count": max(0, facts.pending_count),
        "physical_transport_active": facts.physical_transport_active,
        "transport_phase": facts.transport_phase,
        "transport_phase_age_seconds": transport_phase_age,
        "transport_request_started": facts.transport_request_started,
        "transport_state": (
            "not_applicable" if facts.pending_count <= 0 else
            "active" if facts.physical_transport_active is True else
            "idle" if facts.physical_transport_active is False else "unknown"
        ),
        "receipt_state": (
            "not_applicable" if facts.pending_count <= 0 else
            "unknown" if facts.head_state == "uncertain" else
            "none" if facts.transport_request_started is False else
            "unknown" if facts.head_state in {
                "uploading", "dispatching",
            } or facts.transport_request_started is True else
            facts.receipt_state
        ),
        "active_conditions": conditions,
        "producer_failure": facts.producer_failure,
        "journal_failure": facts.journal_failure,
        "pipeline_held": facts.pipeline_held,
        "capture_active": facts.capture_active,
        "finish_active": facts.finish_active,
        "retained_stop": facts.retained_stop,
        "producer_phase": facts.producer_phase,
        "producer_heartbeat_age_seconds": heartbeat_age,
        "producer_phase_age_seconds": (
            None if facts.producer_phase_started_monotonic is None else
            max(0.0, now_monotonic - facts.producer_phase_started_monotonic)
        ),
        "producer_scan_age_seconds": verified_scan_age,
        "last_completed_scan_monotonic": facts.last_completed_scan_monotonic,
        "consecutive_scan_failures": max(0, facts.consecutive_scan_failures),
        "last_journal_publication_monotonic": (
            facts.last_journal_publication_monotonic
        ),
        "last_journal_publication_wall": facts.last_journal_publication_wall,
        "journal_publication_age_seconds": (
            None if facts.last_journal_publication_monotonic is None else
            max(0.0, now_monotonic - facts.last_journal_publication_monotonic)
        ),
        "consumer_phase": facts.consumer_phase,
        "consumer_phase_age_seconds": (
            None if facts.consumer_phase_started_monotonic is None else
            max(0.0, now_monotonic - facts.consumer_phase_started_monotonic)
        ),
        "consumer_heartbeat_age_seconds": (
            None if facts.consumer_heartbeat_monotonic is None else
            max(0.0, now_monotonic - facts.consumer_heartbeat_monotonic)
        ),
        "consumer_progress_age_seconds": (
            None if facts.consumer_progress_monotonic is None else
            max(0.0, now_monotonic - facts.consumer_progress_monotonic)
        ),
        "consumer_progress_monotonic": facts.consumer_progress_monotonic,
        "consumer_progress_wall": facts.consumer_progress_wall,
        "consumer_progress_phase": facts.consumer_progress_phase,
        "recovery_state": facts.recovery_state,
        "recovery_owner": facts.recovery_owner,
        "lease_details": lease_details,
    }

    def snapshot(
        status: WatchHealthStatus,
        reason_id: WatchHealthReason,
        owner: WatchHealthOwner,
        scope: WatchHealthScope,
        age: float | None,
        deadline: float | None,
        actions: tuple[WatchHealthAction, ...],
    ) -> WatchHealthSnapshot:
        """Build a common snapshot while keeping every result field typed.

        Args:
            status (WatchHealthStatus): Coarse health lifecycle state.
            reason_id (WatchHealthReason): Stable machine-readable cause.
            owner (WatchHealthOwner): Subsystem currently owning the condition.
            scope (WatchHealthScope): Smallest affected work/resource scope.
            age (float | None): Monotonic elapsed duration or unknown.
            deadline (float | None): Expected wall-clock retry time.
            actions (tuple[WatchHealthAction, ...]): Safe action identifiers.

        Returns:
            WatchHealthSnapshot: Immutable projection with common facts.
        """
        return WatchHealthSnapshot(
            status=status,
            reason_id=reason_id,
            blocking_owner=owner,
            scope=scope,
            blocked_for_seconds=age,
            blocker_age_seconds=next((
                condition.elapsed_seconds for condition in conditions
                if condition.owner == owner
            ), None),
            no_progress_seconds=no_progress_age,
            expected_deadline_wall=deadline,
            available_actions=actions,
            lifecycle_phase=facts.lifecycle_phase,
            lifecycle_active=facts.lifecycle_wait,
            lifecycle_age_seconds=(
                None if facts.lifecycle_started_monotonic is None else
                max(0.0, now_monotonic - facts.lifecycle_started_monotonic)
            ),
            lifecycle_failed=facts.lifecycle_failed,
            lifecycle_durable=facts.lifecycle_durable,
            discovery_incomplete=facts.discovery_incomplete,
            discovery_reason=facts.discovery_reason,
            discovery_checkpoint_age_seconds=(
                None if facts.discovery_checkpoint_monotonic is None else
                max(0.0, now_monotonic - facts.discovery_checkpoint_monotonic)
            ),
            next_action=actions[0] if actions else None,
            **common,
        )

    def elapsed(anchor: float | None) -> float | None:
        """Measure a live duration without relying on wall-clock stability.

        Args:
            anchor (float | None): Monotonic observation time or unknown.

        Returns:
            float | None: Nonnegative elapsed seconds, or None without an anchor.
        """
        return None if anchor is None else max(0.0, now_monotonic - anchor)

    progress_age = elapsed(_consumer_work_anchor(facts))
    no_progress_age = progress_age
    if facts.pending_count <= 0 and facts.capture_active:
        producer_issue, _producer_issue_age, no_progress_age = _producer_health_issue(
            facts, now_monotonic,
        )

    if facts.journal_failure:
        return snapshot(
            "blocked", "journal_unavailable", "journal", "queue",
            progress_age, None,
            ("review_queue", "retain_queue"),
        )
    lifecycle_age = (
        None if facts.lifecycle_started_monotonic is None else
        max(0.0, now_monotonic - facts.lifecycle_started_monotonic)
    )
    discovery_checkpoint_age = (
        None if facts.discovery_checkpoint_monotonic is None else
        max(0.0, now_monotonic - facts.discovery_checkpoint_monotonic)
    )
    if facts.lifecycle_failed:
        return snapshot(
            "blocked", "lifecycle_wait", "lifecycle", "app",
            lifecycle_age if lifecycle_age is not None else progress_age, None,
            ("inspect_lifecycle", "retain_queue"),
        )
    if (facts.retained_stop
            or facts.lifecycle_durable is True and facts.pending_count > 0):
        return snapshot(
            "blocked", "retained_stop", "lifecycle", "queue", progress_age, None,
            ("review_retained_queue", "retain_queue"),
        )
    if facts.lifecycle_wait:
        return snapshot(
            "waiting", "lifecycle_wait", "lifecycle", "app",
            lifecycle_age if lifecycle_age is not None else progress_age, None,
            ("inspect_lifecycle", "retain_queue"),
        )
    lease_reason_ids: dict[str, WatchHealthReason] = {
        "contended": "lease_contended",
        "unavailable": "lease_unavailable",
        "identity_changed": "lease_identity_changed",
        "unverified": "lease_unverified",
    }
    lease_failure = next((
        lease for lease in facts.lease_facts
        if lease.reason in lease_reason_ids
    ), None)
    if lease_failure is not None:
        lease_reason_id = lease_reason_ids.get(lease_failure.reason)
        if lease_reason_id is not None:
            lease_owner: WatchHealthOwner = (
                "pipeline" if lease_failure.role == "profile" else "target"
            )
            lease_scope: WatchHealthScope = (
                "profile" if lease_failure.role == "profile" else "target"
            )
            lease_age = (
                None if lease_failure.observed_monotonic is None else
                max(0.0, now_monotonic - lease_failure.observed_monotonic)
            )
            return snapshot(
                "blocked", lease_reason_id,
                lease_owner, lease_scope, lease_age, None,
                ("inspect_status", "retain_queue"),
            )
    if facts.producer_failure or facts.discovery_incomplete:
        return snapshot(
            "waiting" if facts.pending_count > 0 else "blocked",
            "producer_failed", "producer", "queue",
            discovery_checkpoint_age
            if discovery_checkpoint_age is not None else progress_age, None,
            ("inspect_sources", "retry_discovery", "retain_queue"),
        )
    if facts.pipeline_held is True and not facts.capture_active:
        return snapshot(
            "waiting", "pipeline_held", "pipeline", "profile", progress_age, None,
            ("wait_for_pipeline", "inspect_status"),
        )
    if facts.pending_count <= 0:
        if facts.capture_active:
            producer_issue, producer_age, producer_progress_age = _producer_health_issue(
                facts, now_monotonic,
            )
            if producer_age is None and producer_issue:
                return snapshot(
                    "waiting", "producer_no_progress", "producer", "queue",
                    None, None, ("inspect_sources", "retain_queue"),
                )
            if producer_issue and producer_age is not None and (
                    producer_age >= WATCH_HEALTH_NO_PROGRESS_SECONDS):
                return snapshot(
                    "stalled", "producer_no_progress", "producer", "queue",
                    producer_age, None,
                    ("inspect_sources", "retry_discovery", "retain_queue"),
                )
            if producer_issue:
                return snapshot(
                    "waiting", "producer_no_progress", "producer", "queue",
                    producer_age, None, ("inspect_sources", "retain_queue"),
                )
            return snapshot(
                "healthy", "healthy_idle", "none", "none",
                producer_progress_age,
                None, (),
            )
        return snapshot(
            "healthy", "healthy_idle", "none", "none", None, None, (),
        )
    if facts.physical_transport_active is True:
        return snapshot(
            "waiting", "transport_active", "transport", "item", progress_age, None,
            ("inspect_transport", "retain_queue"),
        )
    if facts.physical_transport_active is None and facts.consumer_phase in (
        "dispatch", "upload", "transport",
    ):
        return snapshot(
            "waiting", "transport_state_unknown", "transport", "item", progress_age, None,
            ("inspect_transport", "retain_queue"),
        )
    if facts.head_state == "uncertain":
        return snapshot(
            "blocked", "uncertain_head", "consumer", "item", progress_age, None,
            ("review_receipt", "retain_queue"),
        )
    if facts.head_state == "auth_required":
        return snapshot(
            "blocked", "authorization_required", "consumer", "item", progress_age, None,
            ("reconnect_same_target", "retain_queue"),
        )
    if facts.head_state == "blocked":
        return snapshot(
            "blocked", "blocked_head", "consumer", "item", progress_age, None,
            ("review_head", "retain_queue"),
        )
    if facts.http_status == 429 and retry_at_wall is not None:
        if retry_at_wall > now_wall:
            return snapshot(
                "waiting", "rate_limited", "transport", "item", progress_age,
                retry_at_wall, ("wait_until_retry", "retain_queue"),
            )
    if retry_at_wall is not None and retry_at_wall > now_wall:
        if (facts.retry_monotonic_deadline is None and progress_age is not None
                and progress_age >= WATCH_HEALTH_NO_PROGRESS_SECONDS):
            return snapshot(
                "stalled", "consumer_no_progress", "consumer", "item",
                progress_age, retry_at_wall,
                ("inspect_blocker", "retry_if_safe", "retain_queue"),
            )
        return snapshot(
            "waiting", "retry_scheduled", "consumer", "item", progress_age,
            retry_at_wall, ("wait_until_retry", "retain_queue"),
        )

    age = progress_age
    reason_id: WatchHealthReason = "consumer_no_progress"
    owner: WatchHealthOwner = "consumer"
    actions: tuple[WatchHealthAction, ...] = (
        "inspect_blocker", "retry_if_safe", "retain_queue",
    )
    if age is None:
        return snapshot(
            "waiting", "consumer_working", "consumer", "item", None, None,
            ("inspect_status", "retain_queue"),
        )
    if age >= WATCH_HEALTH_NO_PROGRESS_SECONDS:
        return snapshot(
            "stalled", reason_id, owner,
            "queue" if facts.pending_count > 1 else "item", age, None, actions,
        )
    return snapshot(
        "waiting", "consumer_working", owner, "item", age, None,
        ("inspect_status", "retain_queue"),
    )
