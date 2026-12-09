# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Prepare redacted uploader, Watcher and Photos diagnostic details.
# Responsibilities:
#   - Remove sensitive data from support output and copyable activity information.
#   - Format allowlisted Photos failures without GUI imports.
#   - Retain bounded, redacted Watcher recovery incidents for Support.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/uploader/diagnostics.py
#
# Author:
#   Rudolf Klusal
#
# License:
#   MIT License (see LICENSE file in repository)
#
# Notes:
#   - Keep comments and docstrings intact when modifying this file.
"""Prepare safe diagnostic text and retain bounded Watcher incidents."""

import os
import hashlib
import json
import math
import queue
import re
import sys
import tempfile
import threading
import traceback
from collections import deque
from datetime import datetime, timezone
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Iterable, Literal, cast
from uuid import uuid4

from .linking import LinkingMediaNotCurrent, LinkingResponseError
from .watcher.health import WatchHealthSnapshot

# Purpose: Bound process-local Watcher incident history across worker restarts.
# Type: int. Units: incidents. Scope: one process's all-profile ring.
# Consumers: capture_watch_incident and watch_incident_history.
# Rationale: Retain recent failures without unbounded worker-generation growth.
WATCH_INCIDENT_MEMORY_LIMIT = 48
# Purpose: Bound durable Watcher incidents per local profile.
# Type: int. Units: incidents. Scope: one support history file.
# Consumers: _publish_watch_incident_document and _read_watch_incident_records.
# Rationale: Keep local recovery history small and useful across restarts.
WATCH_INCIDENT_DISK_LIMIT = 32
# Purpose: Bound each persisted and displayed incident record.
# Type: int. Units: UTF-8 bytes. Scope: one incident record.
# Consumers: incident validation and durable history read/write.
# Rationale: Thread traces and facts remain concise under a strict cap.
WATCH_INCIDENT_RECORD_MAX_BYTES = 8_192
# Purpose: Bound incident history file reads before JSON parsing.
# Type: int. Units: bytes. Scope: one profile's incident history file.
# Consumers: _read_watch_incident_records.
# Rationale: Thirty-two maximum records fit with schema framing below this cap.
WATCH_INCIDENT_DOCUMENT_MAX_BYTES = 300_000
# Purpose: Bound nonblocking disk-lane backlog during repeated recovery triggers.
# Type: int. Units: queued commands. Scope: process-wide best-effort incident lane.
# Consumers: _queue_watch_incident_command.
# Rationale: Dropping optional persistence is safer than delaying recovery.
WATCH_INCIDENT_QUEUE_LIMIT = 128
# Purpose: Bound stack-frame traversal for each relevant Watcher thread.
# Type: int. Units: frames. Scope: one incident's selected thread trace.
# Consumers: _watch_incident_thread_trace.
# Rationale: A short trace identifies an owner without walking arbitrary stacks.
WATCH_INCIDENT_STACK_DEPTH = 8
# Purpose: Bound safe source locations shown per relevant Watcher thread.
# Type: int. Units: frames. Scope: one incident thread trace.
# Consumers: _watch_incident_thread_trace.
# Rationale: A few owned frames explain the stalled execution context.
WATCH_INCIDENT_STACK_LINES = 4
# Purpose: Bound how long asynchronous Support waits for queued history reads.
# Type: float. Units: seconds. Scope: one Support report collection.
# Consumers: watch_incident_history.
# Rationale: Support may enrich from disk without making collection unbounded.
WATCH_INCIDENT_SUPPORT_READ_SECONDS = 0.35
# Purpose: Limit persisted queue counters to exactly representable JSON integers.
# Type: int. Units: count. Scope: one incident generation/work counter.
# Consumers: _bounded_watch_count and persisted-record validation.
# Rationale: Keep numeric diagnostics stable in all JSON readers.
WATCH_INCIDENT_COUNT_MAX = 9_007_199_254_740_991
# Purpose: Bound elapsed ages retained in a Watcher incident.
# Type: int. Units: seconds. Scope: one cached health age.
# Consumers: _safe_watch_number and persisted-record validation.
# Rationale: One year is well beyond useful stall evidence and rejects sentinels.
WATCH_INCIDENT_AGE_MAX_SECONDS = 31_536_000
# Purpose: Bound raw process-local monotonic anchors across durable history.
# Type: int. Units: seconds since an unspecified monotonic origin.
# Scope: one Watcher timestamp in the current process.
# Consumers: _safe_watch_monotonic_time and persisted-record validation.
# Rationale: Ten years covers long-lived host uptime while excluding sentinels.
WATCH_INCIDENT_MONOTONIC_MAX_SECONDS = 315_576_000
# Purpose: Bound retained Unix wall-clock checkpoint values.
# Type: int. Units: seconds since Unix epoch. Scope: one health checkpoint.
# Consumers: _safe_watch_wall_time and persisted-record validation.
# Rationale: A 9999 ceiling accepts valid operational timestamps only.
WATCH_INCIDENT_WALL_TIME_MAX = 253_402_300_799
# Purpose: Bound unexpected session text hashed before it enters the ring.
# Type: int. Units: characters. Scope: one caller-supplied session identity.
# Consumers: _safe_watch_session_id. Rationale: Avoid hashing unbounded input.
WATCH_INCIDENT_SESSION_INPUT_MAX_CHARS = 4096

_WATCH_INCIDENT_FILE = 'watcher-incidents.json'
_WATCH_INCIDENT_SCHEMA_VERSION = 1
_WATCH_INCIDENT_RECOVERY_REASONS = {
    'wake_discovery': 'producer_no_progress',
    'restart_producer': 'producer_failed',
    'reload_journal': 'journal_unavailable',
    'retain_owner': 'owner_still_active',
    'retry_consumer': 'consumer_no_progress',
}
_WATCH_INCIDENT_RESULTS = frozenset({
    'recovering', 'recovered', 'retained', 'failed', 'cancelled',
})
_WATCH_INCIDENT_EVENT_STATE_RE = re.compile(
    r'producer_stop=[01];producer_wake=[01];consumer_wake=[01];'
    r'scan_lock=(owned|free|unknown)'
)
_WATCH_INCIDENT_ID_RE = re.compile(r'[0-9a-f]{32}')
_WATCH_INCIDENT_SESSION_RE = re.compile(
    r'(?:[0-9a-f]{32}|sha256-[0-9a-f]{24}|unknown)'
)
_WATCH_INCIDENT_GENERATION_RE = re.compile(r'[0-9a-f]{32}')
_WATCH_INCIDENT_SOURCE_MODULES = {
    'uploader.discovery': 'discovery',
    'uploader.http_transport': 'http_transport',
    'uploader.linking.attempt': 'linking.attempt',
    'uploader.linking.core': 'linking.core',
    'uploader.linking.discovery': 'linking.discovery',
    'uploader.linking.session': 'linking.session',
    'uploader.linking.transport': 'linking.transport',
    'uploader.watcher.capture_session': 'watcher.capture_session',
    'uploader.watcher.desktop': 'watcher.desktop',
    'uploader.watcher.event_policy': 'watcher.event_policy',
    'uploader.watcher.queue': 'watcher.queue',
    'uploader.watcher.recovery': 'watcher.recovery',
    'uploader.watcher.runtime': 'watcher.runtime',
    'uploader.watcher.workers.common': 'watcher.workers.common',
    'uploader.watcher.workers.watcher': 'watcher.workers.watcher',
}
_WATCH_INCIDENT_HEALTH_VALUES = {
    'status': frozenset({'healthy', 'waiting', 'stalled', 'blocked'}),
    'reason_id': frozenset({
        'healthy_idle', 'producer_failed', 'journal_unavailable',
        'lifecycle_wait', 'retained_stop', 'transport_active',
        'transport_state_unknown', 'rate_limited', 'retry_scheduled',
        'uncertain_head', 'authorization_required', 'blocked_head',
        'consumer_working', 'consumer_no_progress', 'producer_no_progress',
        'pipeline_held', 'discovery_incomplete',
        'discovery_capacity_refused', 'discovery_journal_unavailable',
        'lease_contended', 'lease_unavailable', 'lease_identity_changed',
        'lease_unverified',
    }),
    'blocking_owner': frozenset({
        'none', 'producer', 'journal', 'consumer', 'transport', 'lifecycle',
        'pipeline', 'target',
    }),
    'scope': frozenset({'none', 'item', 'queue', 'target', 'profile', 'app'}),
    'transport_state': frozenset({'active', 'idle', 'unknown', 'not_applicable'}),
    'transport_phase': frozenset({
        'unknown', 'slot', 'dns', 'connect', 'tls', 'request', 'headers', 'body',
    }),
    'receipt_state': frozenset({'confirmed', 'none', 'unknown', 'not_applicable'}),
    'producer_phase': frozenset({
        'starting', 'waiting', 'scanning', 'publishing', 'recovery',
        'stopping', 'stopped', 'finished', 'idle', 'running',
    }),
    'consumer_phase': frozenset({
        'startup', 'shutdown_wait', 'retained_stop_failed',
        'force_finish_failed', 'force_finish_persisting',
        'ownership_cleanup_failed', 'force_finished', 'initial_scan',
        'continuation_admission', 'scan', 'candidate', 'inventory',
        'upload', 'acknowledgement', 'initial_fingerprint', 'completed',
        'stopped', 'worker',
    }),
    'lifecycle_phase': frozenset({
        'retained_stop_publication', 'force_finish_publication', 'producer_exit',
        'physical_transport_completion', 'physical_transport_exit',
        'recovery_decision_exit', 'ownership_cleanup', 'discovery',
    }),
    'discovery_reason': frozenset({
        'scan_incomplete', 'capacity_refused', 'journal_unavailable',
    }),
    'next_action': frozenset({
        'inspect_sources', 'retry_discovery', 'review_queue', 'retain_queue',
        'inspect_lifecycle', 'review_retained_queue', 'inspect_transport',
        'review_receipt', 'reconnect_same_target', 'review_head',
        'wait_until_retry', 'inspect_blocker', 'retry_if_safe', 'inspect_status',
        'wait_for_pipeline',
    }),
    'consumer_progress_phase': frozenset({
        'head_selected', 'stability_verified', 'source_prepared',
        'inventory_complete', 'dispatch_recorded', 'receipt_confirmed',
        'terminal_disposition',
    }),
    'recovery_state': frozenset({'retrying', 'retaining_owner'}),
}
_WATCH_INCIDENT_LEASE_ROLES = frozenset({'profile', 'target'})
_WATCH_INCIDENT_LEASE_REASONS = frozenset({
    'held', 'contended', 'unavailable', 'identity_changed', 'unverified',
    'unknown', 'not_applicable',
})
_WATCH_INCIDENT_LEASE_STAGES = frozenset({
    'workspace_directory', 'lock_open', 'native_lock', 'workspace_verify',
    'compatibility_marker', 'marker_identity',
})
_WATCH_INCIDENT_LOCK = threading.Lock()
_WATCH_INCIDENT_LANE_LOCK = threading.Lock()
_WATCH_INCIDENT_HISTORY: deque[dict[str, Any]] = deque(
    maxlen=WATCH_INCIDENT_MEMORY_LIMIT,
)
_WATCH_INCIDENT_DEDUP: set[tuple[str, str, str, int, str, str]] = set()
_WATCH_INCIDENT_COMMANDS: queue.Queue[tuple[str, Any]] = queue.Queue(
    maxsize=WATCH_INCIDENT_QUEUE_LIMIT,
)
_WATCH_INCIDENT_LANE: threading.Thread | None = None


def capture_watch_incident(
    profile: Path, session_id: str, worker_generation: str,
    producer_generation: int, health: WatchHealthSnapshot,
    strategy: str, event_state: str, *, producer_ident: int | None = None,
    consumer_ident: int | None = None, admitted_count: int | None = None,
    acknowledged_count: int | None = None,
    unresolved_count: int | None = None,
) -> str:
    """Record one safe Watcher incident before its recovery action begins.

    Args:
        profile (Path): Existing private profile root used only to choose the
            optional local history file; this path is never persisted.
        session_id (str): Validated basename identity of the captured session.
        worker_generation (str): Opaque 32-character worker generation token.
        producer_generation (int): Nonnegative producer generation counter.
        health (WatchHealthSnapshot): Cached immutable health, with no journal
            access performed by this function.
        strategy (str): One fixed recovery strategy identifier.
        event_state (str): Fixed stop/wake/scan-lock bits from the caller.
        producer_ident (int | None): Optional producer thread identity used
            only to select its current frame chain.
        consumer_ident (int | None): Optional consumer thread identity used
            only to select its current frame chain.
        admitted_count (int | None): Optional bounded admitted-work count.
        acknowledged_count (int | None): Optional bounded acknowledgement count.
        unresolved_count (int | None): Optional bounded unresolved-work count.

    Returns:
        str: Stable 32-character incident identifier for the result update.
    """
    record = _make_watch_incident_record(
        session_id, worker_generation, producer_generation, health, strategy,
        event_state, producer_ident, consumer_ident, admitted_count,
        acknowledged_count, unresolved_count,
    )
    incident_id = str(record['incident_id'])
    profile_path = Path(profile)
    profile_key = _watch_incident_profile_key(profile_path)
    record['profile_key'] = profile_key
    safe_session = str(record['session_id'])
    safe_generation = str(record['worker_generation'])
    safe_producer_generation = int(record['producer_generation'])
    safe_strategy = str(record['strategy'])
    safe_reason = str(record.get('health', {}).get('reason_id') or 'unknown')
    dedup_key = (
        profile_key, safe_session, safe_generation, safe_producer_generation,
        safe_strategy, safe_reason,
    )
    with _WATCH_INCIDENT_LOCK:
        if dedup_key in _WATCH_INCIDENT_DEDUP:
            for existing in reversed(_WATCH_INCIDENT_HISTORY):
                if existing.get('dedup_key') == dedup_key:
                    return str(existing['incident_id'])
        record['dedup_key'] = dedup_key
        _WATCH_INCIDENT_HISTORY.append(record)
        _WATCH_INCIDENT_DEDUP.add(dedup_key)
        _trim_watch_incident_dedup()
    _queue_watch_incident_command(('append', (profile_path, record)))
    return incident_id


def update_watch_incident_result(
    profile: Path, incident_id: str, result: str,
) -> None:
    """Update the recovery outcome for one previously captured incident.

    Args:
        profile (Path): Existing private profile root for optional persistence.
        incident_id (str): Exact opaque identifier returned by capture.
        result (str): One fixed recovery outcome identifier.

    Returns:
        None: Cached history is updated immediately and disk persistence is
            queued without waiting for its writer.
    """
    if (type(incident_id) is not str
            or _WATCH_INCIDENT_ID_RE.fullmatch(incident_id) is None
            or type(result) is not str
            or result not in _WATCH_INCIDENT_RESULTS):
        return
    profile_path = Path(profile)
    profile_key = _watch_incident_profile_key(profile_path)
    with _WATCH_INCIDENT_LOCK:
        for record in _WATCH_INCIDENT_HISTORY:
            if (record.get('profile_key') == profile_key
                    and record.get('incident_id') == incident_id):
                record['result'] = result
                if result == 'recovered':
                    dedup_key = record.get('dedup_key')
                    if type(dedup_key) is tuple:
                        _WATCH_INCIDENT_DEDUP.discard(dedup_key)
                break
    _queue_watch_incident_command((
        'result', (profile_path, incident_id, result),
    ))


def watch_incident_history(
    profile: Path, *, include_disk: bool = False,
) -> str:
    """Return cached Watcher incidents and optionally enrich from disk.

    Args:
        profile (Path): Existing private profile root for this report.
        include_disk (bool): When true, wait only for the bounded Support read
            lane to return prior-process incidents; false reads memory only.

    Returns:
        str: Bounded incident history containing only validated fixed fields.
    """
    profile_path = Path(profile)
    profile_key = _watch_incident_profile_key(profile_path)
    if include_disk:
        completed = threading.Event()
        result: list[dict[str, Any]] = []
        _queue_watch_incident_command((
            'read', (profile_path, profile_key, result, completed),
        ))
        completed.wait(WATCH_INCIDENT_SUPPORT_READ_SECONDS)
    with _WATCH_INCIDENT_LOCK:
        records = [
            _copy_watch_incident_record(record)
            for record in _WATCH_INCIDENT_HISTORY
            if record.get('profile_key') == profile_key
        ]
    if not records:
        return 'Watcher incident history: none retained'
    return '\n'.join(_format_watch_incident_record(record) for record in records)


def _make_watch_incident_record(
    session_id: str, worker_generation: str, producer_generation: int,
    health: WatchHealthSnapshot, strategy: str, event_state: str,
    producer_ident: int | None, consumer_ident: int | None,
    admitted_count: int | None, acknowledged_count: int | None,
    unresolved_count: int | None,
) -> dict[str, Any]:
    """Validate caller facts and build a fixed-schema incident record.

    Args:
        session_id (str): Safe session basename candidate.
        worker_generation (str): Opaque worker generation candidate.
        producer_generation (int): Producer generation candidate.
        health (WatchHealthSnapshot): Cached immutable owner projection.
        strategy (str): Recovery strategy candidate.
        event_state (str): Finite lock and wake-state candidate.
        producer_ident (int | None): Relevant producer thread identity.
        consumer_ident (int | None): Relevant consumer thread identity.
        admitted_count (int | None): Accepted work count candidate.
        acknowledged_count (int | None): Acknowledged work count candidate.
        unresolved_count (int | None): Remaining work count candidate.

    Returns:
        dict[str, Any]: Validated record with safe fixed keys and scalar shapes.
    """
    safe_session = _safe_watch_session_id(session_id)
    safe_generation = (
        worker_generation if type(worker_generation) is str
        and _WATCH_INCIDENT_GENERATION_RE.fullmatch(worker_generation) is not None
        else 'unknown'
    )
    safe_producer_generation = _bounded_watch_count(producer_generation)
    if safe_producer_generation is None:
        safe_producer_generation = 0
    safe_strategy = (
        strategy if type(strategy) is str
        and strategy in _WATCH_INCIDENT_RECOVERY_REASONS else 'unknown'
    )
    safe_event_state = (
        event_state if type(event_state) is str
        and _WATCH_INCIDENT_EVENT_STATE_RE.fullmatch(event_state) is not None
        else 'producer_stop=0;producer_wake=0;consumer_wake=0;scan_lock=unknown'
    )
    valid_health = health if type(health) is WatchHealthSnapshot else None
    counters = {
        'admitted_count': _bounded_watch_count(admitted_count),
        'acknowledged_count': _bounded_watch_count(acknowledged_count),
        'unresolved_count': _bounded_watch_count(unresolved_count),
    }
    source_threads = {
        'producer': _watch_incident_thread_trace(producer_ident),
        'consumer': _watch_incident_thread_trace(consumer_ident),
    }
    facts: dict[str, Any] = {}
    if valid_health is not None:
        for key in (
            'status', 'reason_id', 'blocking_owner', 'scope',
            'transport_state', 'transport_phase', 'receipt_state',
            'producer_phase', 'consumer_phase', 'lifecycle_phase',
            'discovery_reason', 'next_action', 'recovery_state',
        ):
            value = getattr(valid_health, key)
            allowed = _WATCH_INCIDENT_HEALTH_VALUES[key]
            facts[key] = (
                value if type(value) is str and value in allowed else None
            )
        for key in (
            'pending_count', 'producer_heartbeat_age_seconds',
            'producer_phase_age_seconds', 'producer_scan_age_seconds',
            'consumer_phase_age_seconds', 'consumer_heartbeat_age_seconds',
            'journal_publication_age_seconds', 'consumer_progress_age_seconds',
            'consecutive_scan_failures', 'no_progress_seconds',
        ):
            value = getattr(valid_health, key)
            if (key in {'pending_count', 'consecutive_scan_failures'}
                    and type(value) is int):
                facts[key] = _safe_watch_number(value)
            elif type(value) in (int, float):
                facts[key] = _safe_watch_number(value)
            else:
                facts[key] = None
        for key in (
            'last_successful_scan_wall', 'last_confirmed_upload_wall',
            'last_completed_scan_wall', 'last_verified_scan_wall',
            'last_terminal_disposition_wall', 'last_admitted_wall',
        ):
            facts[key] = _safe_watch_wall_time(getattr(valid_health, key))
        facts['last_admitted_monotonic'] = _safe_watch_monotonic_time(
            getattr(valid_health, 'last_admitted_monotonic', None),
        )
        publication_mark = _safe_watch_monotonic_time(
            getattr(valid_health, 'last_journal_publication_monotonic', None),
        )
        facts['last_journal_publication_monotonic'] = publication_mark
        facts['consumer_progress_monotonic'] = _safe_watch_monotonic_time(
            getattr(valid_health, 'consumer_progress_monotonic', None),
        )
        for key in (
            'last_journal_publication_wall', 'consumer_progress_wall',
        ):
            facts[key] = _safe_watch_wall_time(
                getattr(valid_health, key, None),
            )
        progress_phase = getattr(valid_health, 'consumer_progress_phase', None)
        facts['consumer_progress_phase'] = (
            progress_phase
            if type(progress_phase) is str
            and progress_phase in _WATCH_INCIDENT_HEALTH_VALUES[
                'consumer_progress_phase'
            ] else None
        )
        facts['lease_details'] = [
            {
                'role': lease.role,
                'reason': lease.reason,
                'stage': lease.stage,
                'age_seconds': _safe_watch_number(lease.elapsed_seconds),
            }
            for lease in valid_health.lease_details
            if (lease.role in _WATCH_INCIDENT_LEASE_ROLES
                and lease.reason in _WATCH_INCIDENT_LEASE_REASONS
                and (lease.stage is None
                     or lease.stage in _WATCH_INCIDENT_LEASE_STAGES))
        ][:2]
    return {
        'incident_id': uuid4().hex,
        'captured_at': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'session_id': safe_session,
        'worker_generation': safe_generation,
        'producer_generation': safe_producer_generation,
        'strategy': safe_strategy,
        'event_state': safe_event_state,
        'result': 'recovering',
        'counts': counters,
        'health': facts,
        'threads': source_threads,
    }


def _bounded_watch_count(value: int | None) -> int | None:
    """Accept only nonnegative 53-bit integer work counters.

    Args:
        value (int | None): Candidate count or generation number.

    Returns:
        int | None: Safe integer count, or None when absent or invalid.
    """
    if type(value) is not int or not 0 <= value <= WATCH_INCIDENT_COUNT_MAX:
        return None
    return value


def _safe_watch_session_id(value: str) -> str:
    """Keep opaque session UUIDs and hash any unexpected directory identity.

    Args:
        value (str): Caller-supplied Watcher session identity.

    Returns:
        str: Opaque UUID, fixed hash label, or ``unknown`` for oversized input.
    """
    if type(value) is not str:
        return 'unknown'
    if _WATCH_INCIDENT_SESSION_RE.fullmatch(value) is not None:
        return value
    if len(value) > WATCH_INCIDENT_SESSION_INPUT_MAX_CHARS:
        return 'unknown'
    digest = hashlib.sha256(value.encode('utf-8', errors='replace')).hexdigest()
    return 'sha256-' + digest[:24]


def _safe_watch_number(value: object) -> int | float | None:
    """Retain finite nonnegative numbers from cached health.

    Args:
        value (uploader.models.JsonValue | object): Untrusted health value.
            Only a nonnegative integer count or a finite floating age is valid.

    Returns:
        int | float | None: Safe bounded number or None.
    """
    if type(value) is int:
        return value if 0 <= value <= WATCH_INCIDENT_COUNT_MAX else None
    if type(value) is float:
        return (
            value if math.isfinite(value)
            and 0 <= value <= WATCH_INCIDENT_AGE_MAX_SECONDS else None
        )
    return None


def _safe_watch_wall_time(value: object) -> int | float | None:
    """Retain finite plausible Unix wall-clock checkpoint values.

    Args:
        value (uploader.models.JsonValue | object): Candidate cached scalar.
            Only a bounded integer or float in Unix seconds is accepted.

    Returns:
        int | float | None: Bounded wall time or None when absent or invalid.
    """
    if (type(value) not in (int, float)
            or not 0 <= value <= WATCH_INCIDENT_WALL_TIME_MAX):
        return None
    return value


def _safe_watch_monotonic_time(value: object) -> int | float | None:
    """Retain finite bounded monotonic anchors without deriving cross-run time.

    Args:
        value (uploader.models.JsonValue | object): Candidate cached scalar.
            Only a bounded integer or float in host monotonic seconds is valid.

    Returns:
        int | float | None: Safe anchor or None when absent or implausible.
    """
    if (type(value) not in (int, float)
            or not 0 <= value <= WATCH_INCIDENT_MONOTONIC_MAX_SECONDS):
        return None
    return value


def _watch_incident_thread_trace(ident: int | None) -> list[str]:
    """Read a bounded safe call chain for exactly one supplied thread identity.

    Args:
        ident (int | None): Native Python thread identity selected by the owner.

    Returns:
        list[str]: At most the fixed number of allowlisted module/function/line
            labels; local variables and source paths are never inspected.
    """
    if type(ident) is not int or ident <= 0:
        return []
    try:
        frame = sys._current_frames().get(ident)
    except (AttributeError, RuntimeError):
        return []
    output: list[str] = []
    for _ in range(WATCH_INCIDENT_STACK_DEPTH):
        if frame is None:
            break
        module = frame.f_globals.get('__name__')
        safe_module = (
            _WATCH_INCIDENT_SOURCE_MODULES.get(module)
            if type(module) is str else None
        )
        function = frame.f_code.co_name
        line = frame.f_lineno
        if (safe_module is not None
                and type(function) is str and function.isascii()
                and function.isidentifier() and type(line) is int and line > 0):
            output.append(f'{safe_module}.{function}:{line}')
            if len(output) >= WATCH_INCIDENT_STACK_LINES:
                break
        frame = frame.f_back
    return output


def _watch_incident_profile_key(profile: Path) -> str:
    """Create an in-memory grouping key without retaining the profile path.

    Args:
        profile (Path): Local profile path used to scope its own history.

    Returns:
        str: Fixed SHA-256 digest suitable only for process-local grouping.
    """
    normalized = os.path.normcase(os.path.abspath(profile))
    return hashlib.sha256(os.fsencode(normalized)).hexdigest()


def _trim_watch_incident_dedup() -> None:
    """Discard deduplication keys whose records aged out of the memory ring.

    Returns:
        None: The process-local key set tracks only currently retained records.
    """
    retained = {record.get('dedup_key') for record in _WATCH_INCIDENT_HISTORY}
    _WATCH_INCIDENT_DEDUP.intersection_update(retained)


def _copy_watch_incident_record(record: dict[str, Any]) -> dict[str, Any]:
    """Copy the nested fixed-shape values needed for safe formatting.

    Args:
        record (dict[str, Any]): Internally validated cached record.

    Returns:
        dict[str, Any]: Shallow copy with independent nested report mappings.
    """
    copied = dict(record)
    for key in ('health', 'counts', 'threads'):
        value = record.get(key)
        if type(value) is dict:
            copied[key] = dict(value)
    if type(record.get('threads')) is dict:
        copied['threads'] = {
            key: list(value) if type(value) is list else []
            for key, value in record['threads'].items()
        }
    return copied


def _format_watch_incident_record(record: dict[str, Any]) -> str:
    """Render one incident using only values accepted by its schema.

    Args:
        record (dict[str, Any]): Validated incident record.

    Returns:
        str: Compact bounded single incident summary for Support.
    """
    health = record.get('health', {})
    counts = record.get('counts', {})
    threads = record.get('threads', {})
    strategy = str(record.get('strategy', 'unknown'))
    fields = [
        'incident=' + str(record.get('incident_id', 'unknown')),
        'captured=' + str(record.get('captured_at', 'unknown')),
        'session=' + str(record.get('session_id', 'unknown')),
        'worker=' + str(record.get('worker_generation', 'unknown')),
        'producer_generation=' + str(record.get('producer_generation', 'unknown')),
        'strategy=' + strategy,
        'recovery_reason=' + _WATCH_INCIDENT_RECOVERY_REASONS.get(strategy, 'unknown'),
        'result=' + str(record.get('result', 'unknown')),
        'event_state=' + str(record.get('event_state', 'unknown')),
    ]
    if type(health) is dict:
        for key in (
            'status', 'reason_id', 'blocking_owner', 'scope', 'producer_phase',
            'consumer_phase', 'transport_state', 'transport_phase',
            'receipt_state', 'lifecycle_phase', 'recovery_state',
            'producer_heartbeat_age_seconds', 'producer_scan_age_seconds',
            'producer_phase_age_seconds', 'pending_count',
            'consumer_phase_age_seconds', 'consumer_heartbeat_age_seconds',
            'consumer_progress_phase',
            'consumer_progress_age_seconds',
            'journal_publication_age_seconds',
            'consumer_progress_monotonic',
            'last_journal_publication_monotonic',
            'last_successful_scan_wall', 'last_journal_publication_wall',
            'last_completed_scan_wall', 'last_verified_scan_wall',
            'consumer_progress_wall', 'last_confirmed_upload_wall',
            'last_admitted_wall', 'last_admitted_monotonic',
            'last_terminal_disposition_wall',
        ):
            if health.get(key) is not None:
                fields.append(f'{key}={health[key]}')
        leases = health.get('lease_details')
        if type(leases) is list and leases:
            fields.append('leases=' + ','.join(
                f"{item['role']}:{item['reason']}:{item['stage'] or 'none'}:"
                f"age={item['age_seconds'] if item['age_seconds'] is not None else 'unknown'}"
                for item in leases
            ))
    if type(counts) is dict:
        for key in ('admitted_count', 'acknowledged_count', 'unresolved_count'):
            if counts.get(key) is not None:
                fields.append(f'{key}={counts[key]}')
    if type(threads) is dict:
        for role in ('producer', 'consumer'):
            values = threads.get(role)
            if type(values) is list and values:
                fields.append(f'{role}_stack=' + ','.join(values))
    return 'Watcher incident: ' + '; '.join(fields)


def _queue_watch_incident_command(command: tuple[str, Any]) -> None:
    """Queue optional disk work without waiting for its reader or writer.

    Args:
        command (tuple[str, Any]): Fixed operation and its bounded arguments.

    Returns:
        None: Full queues or lane-start failures drop optional persistence.
    """
    global _WATCH_INCIDENT_LANE
    try:
        _WATCH_INCIDENT_COMMANDS.put_nowait(command)
    except queue.Full:
        return
    if _WATCH_INCIDENT_LANE is not None:
        return
    if not _WATCH_INCIDENT_LANE_LOCK.acquire(blocking=False):
        return
    try:
        if _WATCH_INCIDENT_LANE is None:
            lane = threading.Thread(
                target=_watch_incident_storage_lane,
                name='watch-incident-storage', daemon=True,
            )
            lane.start()
            _WATCH_INCIDENT_LANE = lane
    except (RuntimeError, OSError):
        pass
    finally:
        _WATCH_INCIDENT_LANE_LOCK.release()


def _watch_incident_storage_lane() -> None:
    """Process optional incident reads and writes away from Watcher workers.

    Returns:
        None: The daemon lane handles queued best-effort local history work.
    """
    while True:
        operation, payload = _WATCH_INCIDENT_COMMANDS.get()
        try:
            if operation == 'append':
                profile, record = payload
                _write_watch_incident_record(profile, record)
            elif operation == 'result':
                profile, incident_id, result = payload
                _write_watch_incident_result(profile, incident_id, result)
            elif operation == 'read':
                profile, profile_key, result, completed = payload
                result.extend(_read_watch_incident_records(profile))
                _merge_disk_watch_incidents(profile_key, result)
                completed.set()
        except (
            OSError, ValueError, TypeError, UnicodeError, RecursionError,
        ):
            if operation == 'read':
                payload[3].set()
        finally:
            _WATCH_INCIDENT_COMMANDS.task_done()


def _read_watch_incident_records(profile: Path) -> list[dict[str, Any]]:
    """Read a bounded local incident file and reject unknown or unsafe shapes.

    Args:
        profile (Path): Local profile root containing the history document.

    Returns:
        list[dict[str, Any]]: Safe validated records in retained order.
    """
    path = profile / _WATCH_INCIDENT_FILE
    if path.is_symlink() or not path.is_file():
        return []
    if path.stat().st_size > WATCH_INCIDENT_DOCUMENT_MAX_BYTES:
        return []
    with path.open('rb') as stream:
        encoded = stream.read(WATCH_INCIDENT_DOCUMENT_MAX_BYTES + 1)
    if len(encoded) > WATCH_INCIDENT_DOCUMENT_MAX_BYTES:
        return []
    document = json.loads(
        encoded.decode('utf-8'), object_pairs_hook=_unique_watch_json_object,
        parse_constant=_reject_watch_json_constant,
    )
    if (type(document) is not dict
            or document.get('schema_version') != _WATCH_INCIDENT_SCHEMA_VERSION
            or type(document.get('incidents')) is not list):
        return []
    output: list[dict[str, Any]] = []
    for record in document['incidents'][-WATCH_INCIDENT_DISK_LIMIT:]:
        safe = _validate_watch_incident_record(record)
        if safe is not None:
            output.append(safe)
    return output


def _unique_watch_json_object(pairs: list[tuple[str, Any]]) -> dict[str, Any]:
    """Reject duplicate members before persisted history enters validation.

    Args:
        pairs (list[tuple[str, Any]]): JSON object member pairs in source order.

    Returns:
        dict[str, Any]: Unique members or a ValueError for ambiguous input.
    """
    result: dict[str, Any] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate Watcher incident member.')
        result[key] = value
    return result


def _reject_watch_json_constant(value: str) -> None:
    """Refuse nonstandard NaN and infinity values in stored incident JSON.

    Args:
        value (str): Nonstandard JSON numeric constant supplied by the decoder.

    Returns:
        None: Always raises because the incident schema stores finite scalars.
    """
    raise ValueError('Invalid Watcher incident number.')


def _validate_watch_incident_record(value: object) -> dict[str, Any] | None:
    """Validate every persisted field before it enters the in-memory ring.

    Args:
        value (uploader.models.JsonValue | object): Untrusted JSON object with
            an opaque incident, session and worker identity, capture time,
            producer generation, strategy, event state and result. Counts map
            fixed names to integers or null, health maps fixed names to safe
            enum strings, numbers, lease rows or null, and threads maps producer
            and consumer to lists of allowlisted frame labels.

    Returns:
        dict[str, Any] | None: Fresh fixed-schema record or None on any error.
    """
    if type(value) is not dict:
        return None
    required = {
        'incident_id', 'captured_at', 'session_id', 'worker_generation',
        'producer_generation', 'strategy', 'event_state', 'result', 'counts',
        'health', 'threads',
    }
    if set(value) != required:
        return None
    if (type(value['incident_id']) is not str
            or _WATCH_INCIDENT_ID_RE.fullmatch(value['incident_id']) is None
            or type(value['captured_at']) is not str
            or not _is_watch_incident_timestamp(value['captured_at'])
            or type(value['session_id']) is not str
            or _WATCH_INCIDENT_SESSION_RE.fullmatch(value['session_id']) is None
            or type(value['worker_generation']) is not str
            or (value['worker_generation'] != 'unknown'
                and _WATCH_INCIDENT_GENERATION_RE.fullmatch(
                    value['worker_generation'],
                ) is None)
            or type(value['producer_generation']) is not int
            or not 0 <= value['producer_generation'] <= WATCH_INCIDENT_COUNT_MAX
            or type(value['strategy']) is not str
            or value['strategy'] not in _WATCH_INCIDENT_RECOVERY_REASONS
            or type(value['result']) is not str
            or value['result'] not in _WATCH_INCIDENT_RESULTS
            or type(value['event_state']) is not str
            or _WATCH_INCIDENT_EVENT_STATE_RE.fullmatch(value['event_state']) is None):
        return None
    counts = value['counts']
    if type(counts) is not dict or set(counts) != {
        'admitted_count', 'acknowledged_count', 'unresolved_count',
    }:
        return None
    if any(item is not None and _bounded_watch_count(item) != item
           for item in counts.values()):
        return None
    health = value['health']
    if type(health) is not dict or set(health) - set(_WATCH_INCIDENT_HEALTH_VALUES) - {
        'pending_count', 'producer_heartbeat_age_seconds',
        'producer_phase_age_seconds', 'producer_scan_age_seconds',
        'consumer_phase_age_seconds', 'consumer_heartbeat_age_seconds',
        'consecutive_scan_failures', 'no_progress_seconds',
        'last_successful_scan_wall', 'last_completed_scan_wall',
        'last_verified_scan_wall', 'last_confirmed_upload_wall',
        'last_terminal_disposition_wall', 'last_admitted_wall',
        'last_admitted_monotonic',
        'last_journal_publication_wall', 'consumer_progress_wall',
        'last_journal_publication_monotonic', 'consumer_progress_monotonic',
        'consumer_progress_age_seconds', 'journal_publication_age_seconds',
        'lease_details',
    }:
        return None
    for key, item in health.items():
        if key == 'lease_details':
            if type(item) is not list or len(item) > 2:
                return None
            for lease in item:
                if (type(lease) is not dict
                        or set(lease) != {
                            'role', 'reason', 'stage', 'age_seconds',
                        }
                        or type(lease['role']) is not str
                        or lease['role'] not in _WATCH_INCIDENT_LEASE_ROLES
                        or type(lease['reason']) is not str
                        or lease['reason'] not in _WATCH_INCIDENT_LEASE_REASONS
                        or (lease['stage'] is not None
                            and (type(lease['stage']) is not str
                                or lease['stage'] not in _WATCH_INCIDENT_LEASE_STAGES))
                        or (lease['age_seconds'] is not None
                            and (type(lease['age_seconds']) not in (int, float)
                                or _safe_watch_number(lease['age_seconds'])
                                != lease['age_seconds']))):
                    return None
            continue
        if key in _WATCH_INCIDENT_HEALTH_VALUES:
            if item is not None and (type(item) is not str
                    or item not in _WATCH_INCIDENT_HEALTH_VALUES[key]):
                return None
        elif item is not None:
            if key in {
                'last_successful_scan_wall', 'last_confirmed_upload_wall',
                'last_completed_scan_wall', 'last_verified_scan_wall',
                'last_terminal_disposition_wall', 'last_admitted_wall',
                'last_journal_publication_wall', 'consumer_progress_wall',
            }:
                if _safe_watch_wall_time(item) != item:
                    return None
                continue
            if key in {
                'last_journal_publication_monotonic',
                'consumer_progress_monotonic', 'last_admitted_monotonic',
            }:
                if _safe_watch_monotonic_time(item) != item:
                    return None
                continue
            if (type(item) not in (int, float)
                    or _safe_watch_number(item) != item):
                return None
            if (key in {'pending_count', 'consecutive_scan_failures'}
                    and type(item) is not int):
                return None
    threads = value['threads']
    if type(threads) is not dict or set(threads) != {'producer', 'consumer'}:
        return None
    if any(type(rows) is not list or len(rows) > WATCH_INCIDENT_STACK_LINES
           or any(type(row) is not str or len(row) > 96
                  or re.fullmatch(
                      r'(?:[a-z_]+\.)+[A-Za-z_][A-Za-z0-9_]*:[0-9]{1,6}',
                      row,
                  ) is None
                  for row in rows) for rows in threads.values()):
        return None
    safe = dict(value)
    safe['counts'] = dict(counts)
    safe['health'] = dict(health)
    safe['threads'] = {key: list(rows) for key, rows in threads.items()}
    encoded = json.dumps(safe, ensure_ascii=True, separators=(',', ':'))
    if len(encoded.encode('utf-8')) > WATCH_INCIDENT_RECORD_MAX_BYTES:
        return None
    return safe


def _is_watch_incident_timestamp(value: str) -> bool:
    """Accept only bounded UTC timestamps emitted by this diagnostics owner.

    Args:
        value (str): Persisted ISO timestamp candidate.

    Returns:
        bool: True only for a timezone-aware timestamp with a UTC offset.
    """
    if type(value) is not str or not 20 <= len(value) <= 40:
        return False
    try:
        parsed = datetime.fromisoformat(value)
    except ValueError:
        return False
    return parsed.tzinfo is not None and parsed.utcoffset() == timezone.utc.utcoffset(parsed)


def _write_watch_incident_record(profile: Path, record: dict[str, Any]) -> None:
    """Append one safe incident to the bounded per-profile document.

    Args:
        profile (Path): Existing private profile root.
        record (dict[str, Any]): Candidate record, revalidated before writing.

    Returns:
        None: The complete optional history document is atomically replaced.
    """
    safe = _validate_watch_incident_record({
        key: value for key, value in record.items()
        if key not in {'profile_key', 'dedup_key'}
    })
    if safe is None:
        return
    rows = _read_watch_incident_records(profile)
    if any(row['incident_id'] == safe['incident_id'] for row in rows):
        return
    _publish_watch_incident_document(profile, [*rows, safe])


def _write_watch_incident_result(
    profile: Path, incident_id: str, result: str,
) -> None:
    """Persist one fixed recovery result through the dedicated disk lane.

    Args:
        profile (Path): Existing private profile root.
        incident_id (str): Opaque incident identifier.
        result (str): Fixed recovery outcome.

    Returns:
        None: Replaces the document only when the exact incident is retained.
    """
    rows = _read_watch_incident_records(profile)
    for row in rows:
        if row['incident_id'] == incident_id:
            row['result'] = result
            _publish_watch_incident_document(profile, rows)
            return


def _publish_watch_incident_document(
    profile: Path, records: list[dict[str, Any]],
) -> None:
    """Atomically replace the bounded incident file using a same-directory temp.

    Args:
        profile (Path): Existing local profile root.
        records (list[dict[str, Any]]): Validated record rows to retain.

    Returns:
        None: Best-effort publication leaves accepted Watcher state untouched.
    """
    path = profile / _WATCH_INCIDENT_FILE
    if path.is_symlink() or not profile.is_dir():
        return
    payload = {
        'schema_version': _WATCH_INCIDENT_SCHEMA_VERSION,
        'incidents': records[-WATCH_INCIDENT_DISK_LIMIT:],
    }
    encoded = json.dumps(payload, ensure_ascii=True, separators=(',', ':'))
    data = encoded.encode('utf-8')
    if len(data) > WATCH_INCIDENT_DOCUMENT_MAX_BYTES:
        return
    descriptor, temporary = tempfile.mkstemp(
        prefix='.watcher-incidents-', suffix='.tmp', dir=profile,
    )
    try:
        with os.fdopen(descriptor, 'wb') as stream:
            stream.write(data)
            stream.flush()
        os.replace(temporary, path)
    finally:
        try:
            os.unlink(temporary)
        except FileNotFoundError:
            pass


def _merge_disk_watch_incidents(
    profile_key: str, records: list[dict[str, Any]],
) -> None:
    """Merge validated prior-process rows into memory without duplicate IDs.

    Args:
        profile_key (str): In-memory-only digest for the current profile.
        records (list[dict[str, Any]]): Validated rows from the storage lane.

    Returns:
        None: Cached history remains bounded and shares one deduplication ring.
    """
    with _WATCH_INCIDENT_LOCK:
        known = {row.get('incident_id') for row in _WATCH_INCIDENT_HISTORY}
        for record in records:
            if record['incident_id'] in known:
                continue
            record['profile_key'] = profile_key
            record['dedup_key'] = (
                profile_key, record['session_id'], record['worker_generation'],
                record['producer_generation'], record['strategy'],
                str(record.get('health', {}).get('reason_id') or 'unknown'),
            )
            _WATCH_INCIDENT_HISTORY.append(record)
            if record.get('result') != 'recovered':
                _WATCH_INCIDENT_DEDUP.add(record['dedup_key'])
            known.add(record['incident_id'])
        _trim_watch_incident_dedup()

# Purpose: Whitelist exact package-owned Python sources for Watcher diagnostics.
# Type: dict[str, str]. Units: normalized relative path to safe source label.
# Scope: Watcher recovery tracebacks. Consumers: format_watch_recovery_diagnostic.
# Rationale: Package paths are explicit while emitted labels never expose paths.
_SAFE_WATCHER_SOURCE_SUFFIXES = {
    "/uploader/http_transport.py": "http_transport.py",
    "/uploader/watcher/state.py": "watcher/state.py",
    "/uploader/watcher/runtime.py": "watcher/runtime.py",
    "/uploader/watcher/queue.py": "watcher/queue.py",
    "/uploader/watcher/recovery.py": "watcher/recovery.py",
    "/uploader/watcher/profile.py": "watcher/profile.py",
    "/uploader/watcher/capture_session.py": "watcher/capture_session.py",
    "/uploader/watcher/desktop.py": "watcher/desktop.py",
    "/uploader/watcher/configuration.py": "watcher/configuration.py",
    "/uploader/watcher/update_policy.py": "watcher/update_policy.py",
    "/uploader/watcher/event_policy.py": "watcher/event_policy.py",
    "/uploader/watcher/workers/watcher.py": "watcher/workers/watcher.py",
    "/uploader/imports/manual_upload.py": "imports/manual_upload.py",
    "/uploader/imports/preflight.py": "imports/preflight.py",
    "/uploader/ai/worker.py": "ai/worker.py",
    "/uploader/ai/image_analysis.py": "ai/image_analysis.py",
    "/uploader/watcher/workers/common.py": "watcher/workers/common.py",
    "/uploader/ai/heartbeat.py": "ai/heartbeat.py",
    "/uploader/linking/core.py": "linking/core.py",
    "/uploader/linking/transport.py": "linking/transport.py",
    "/uploader/linking/attempt.py": "linking/attempt.py",
    "/uploader/linking/session.py": "linking/session.py",
    "/uploader/linking/session_lifecycle.py": "linking/session_lifecycle.py",
}

_SECRET_RE = re.compile(r"(?i)(api[_ -]?key|authorization|token|secret|password)\s*[:=]\s*([^\s,;]+)")


def format_watch_recovery_diagnostic(
    stage: str, reason: str, *, error: BaseException | None = None,
    sessions: int | None = None, pending: int | None = None,
) -> str:
    """Format fixed Watcher recovery evidence for the log and support report.

    Args:
        stage (str): Source-defined recovery phase identifier.
        reason (str): Source-defined outcome or refusal identifier.
        error (BaseException | None): Optional error for class, source site and
            validated HTTP facts. Its message and chained errors stay private.
        sessions (int | None): Number of matching retained flight plans.
        pending (int | None): Unresolved photographs in the next plan's journal.
    Returns:
        str: Single credential-free line with known phases and available facts.
    """

    phase = stage if stage.isascii() and stage.isidentifier() else 'unknown'
    outcome = reason if reason.isascii() and reason.isidentifier() else 'unknown'
    parts = [f'[watcher-recovery] stage={phase}; reason={outcome}']
    if sessions is not None:
        parts.append(f'sessions={sessions}')
    if pending is not None:
        parts.append(f'pending={pending}')
    if error is not None:
        name = type(error).__name__
        parts.append(
            'error_type=' + (name if name.isascii() and name.isidentifier() else 'Exception')
        )
        for frame in reversed(traceback.extract_tb(error.__traceback__)):
            source_path = Path(frame.filename).as_posix().lower()
            source = next((label for suffix, label in _SAFE_WATCHER_SOURCE_SUFFIXES.items()
                           if source_path.endswith(suffix)), None)
            if source is None:
                basename = Path(frame.filename).name
                if basename in {
                    'gallery_watch_upload.pyw', 'flight_jobs.py',
                    'watcher_profile.py',
                }:
                    source = basename
            if source is not None and frame.name.isascii() and frame.name.isidentifier():
                parts.append(f'source={source}:{frame.name}:{frame.lineno}')
                break
        if isinstance(error, LinkingResponseError):
            try:
                response = LinkingResponseError(
                    error.phase, error.route, error.status, error.content_kind,
                    error.reason, transport_step=error.transport_step,
                )
            except (AttributeError, TypeError, ValueError):
                pass
            else:
                parts.append(f'route={response.route}')
                parts.append(f'http={response.status or "none"}')
                parts.append(f'link_reason={response.reason}')
    return '; '.join(parts)


_SAFE_PHOTOS_PHASES = frozenset({
    "page-fetch", "media-fetch", "media-decode", "page-apply",
    "media-apply", "preload-listing", "preload-cache", "preload-fetch",
    "preload-verify", "preload-storage", "preload-setup",
})

# Purpose: Restrict operation labels to fixed, non-user-supplied names.
# Type: frozenset[str]. Units: operation labels. Scope: Photos diagnostics.
# Consumers: format_safe_photos_failure. Rationale: Exclude titles and URLs.
_SAFE_PHOTOS_DIAGNOSTIC_KINDS = frozenset({
    "page", "page_recent", "more", "slide_more", "refresh", "revision",
    "thumbnail",
    "catalogue", "preload", "detail", "prefetch", "photo_info",
    "audio_track", "presentation", "other",
})

# Purpose: Restrict traceback locations to known local Photos source owners.
# Type: frozenset[str]. Units: Python basenames. Scope: Photos diagnostics.
# Consumers: safe_photos_error_site. Rationale: Never expose arbitrary paths.
_SAFE_PHOTOS_SOURCE_FILES = frozenset({
    "gallery_preload.py", "qt_photos.py",
})

# Purpose: Whitelist exact package-owned Python source suffixes for Photos errors.
# Type: dict[str, str]. Units: normalized relative path to safe source label.
# Scope: Photos traceback diagnostics. Consumers: safe_photos_error_site.
# Rationale: Generic basenames collide across the Photos packages, so identify
# only the approved package path and emit its fixed label.
_SAFE_PHOTOS_SOURCE_SUFFIXES = {
    "/uploader/photos/qt/support.py": "photos/qt/support.py",
    "/uploader/photos/qt/ui_mixin.py": "photos/qt/ui_mixin.py",
    "/uploader/photos/qt/link_management.py": "photos/qt/link_management.py",
    "/uploader/photos/qt/actions.py": "photos/qt/actions.py",
    "/uploader/photos/qt/media.py": "photos/qt/media.py",
    "/uploader/linking/models.py": "linking/models.py",
    "/uploader/linking/media.py": "linking/media.py",
    "/uploader/linking/session.py": "linking/session.py",
}

# Purpose: Keep exception classes to concrete labels used by Photos owners.
# Type: frozenset[str]. Units: exception class names. Scope: Photos diagnostics.
# Consumers: format_safe_photos_failure. Rationale: Discard dynamic class text.
_SAFE_PHOTOS_EXCEPTION_TYPES = frozenset({
    "LinkingError", "LinkingMediaNotCurrent", "LinkingMediaThrottled",
    "LinkingMediaUnavailable",
    "LinkingResponseError", "LinkingRevisionUnsupported", "OSError",
    "RuntimeError", "ValueError", "TypeError", "TimeoutError",
    "ConnectionError", "IndexError", "KeyError", "OverflowError",
    "EOFError", "UnidentifiedImageError",
    "DecompressionBombError", "PermissionError", "FileNotFoundError",
    "NotImplementedError", "AssertionError", "PhotosDecodeError",
    "error", "Exception",
})

# Purpose: Retain only local reasons for rejecting an accepted media response.
# Type: frozenset[str]. Units: fixed currentness categories. Scope: Photos errors.
# Consumers: format_safe_photos_failure. Rationale: Never imply an HTTP refusal.
_SAFE_MEDIA_CURRENTNESS_REASONS = frozenset({
    "cancelled", "session_closed", "deadline", "grant_expired",
})

# Purpose: Bound source-defined exception labels retained in support output.
# Type: int. Units: ASCII characters. Scope: one Photos exception label.
# Consumers: format_safe_photos_failure. Rationale: Keep class facts compact.
SAFE_PHOTOS_EXCEPTION_TYPE_MAX_CHARS = 64

# Purpose: Bound dimensions retained in safe image-decoder facts.
# Type: int. Units: pixels per axis. Scope: one Photos decode observation.
# Consumers: format_safe_photos_decode_facts. Rationale: A signed 32-bit axis
# can describe refused headers too; this does not admit those pixels to decode.
SAFE_PHOTOS_DECODE_DIMENSION_MAX = 2_147_483_647

# Purpose: Bound source bytes represented in Photos decoder diagnostics.
# Type: int. Units: bytes. Scope: one linked media body.
# Consumers: format_safe_photos_decode_facts. Rationale: Matches the native
# transport's current 16 MiB cap without importing its session owner.
SAFE_PHOTOS_DECODE_BODY_MAX_BYTES = 16_777_216

# Purpose: Retain the actual rejected body count as well as its smaller budget.
# Type: int. Units: bytes. Scope: numeric decoder diagnostic facts only.
# Consumers: format_safe_photos_decode_facts and is_safe_photos_observation.
# Rationale: A signed 64-bit count covers Python lengths without accepting
# arbitrary text or changing the 16-MiB media admission policy.
SAFE_PHOTOS_DECODE_BODY_COUNT_MAX = 9_223_372_036_854_775_807

# Purpose: Bound the decoded-pixel policy displayed in safe support output.
# Type: int. Units: pixels. Scope: one decoded source raster.
# Consumers: format_safe_photos_decode_facts. Rationale: The current image
# decoder refuses a full RGB conversion above 36 million pixels.
SAFE_PHOTOS_DECODE_PIXEL_MAX = 36_000_000

# Purpose: Bound dimensions rendered in safe decoder summaries.
# Type: int. Units: pixels per axis. Scope: normalized detail image.
# Consumers: format_safe_photos_decode_facts. Rationale: Current detail
# output is bounded to 2048 by 1536 pixels.
SAFE_PHOTOS_DECODE_OUTPUT_AXIS_MAX = 2048

_PhotosDecodeStage = Literal[
    "source-open", "draft", "pixel-check", "source-convert",
    "thumbnail-fallback", "resize",
]
_PhotosDecodeReason = Literal[
    "decode-failed", "pixel-limit", "body-limit", "reduced",
    "preview-fallback",
]
_PhotosImageFormat = Literal[
    "JPEG", "MPO", "PNG", "WEBP", "GIF", "TIFF", "BMP", "OTHER",
]


@dataclass(frozen=True)
class PhotosDecodeFacts:
    """Carry only fixed decoder facts between the worker and safe formatter.

    Args:
        stage (_PhotosDecodeStage): Fixed decoder operation stage.
        reason (_PhotosDecodeReason): Fixed outcome or policy reason.
        image_format (_PhotosImageFormat): Allowlisted Pillow format label.
        source_size (tuple[int, int]): Original width and height, or zeros.
        decoded_size (tuple[int, int]): Decoder dimensions before RGB conversion.
        body_bytes (int): Bounded HTTP body length in bytes.
        pixel_limit (int): Maximum pixels admitted before full RGB conversion.
        output_size (tuple[int, int]): Normalized detail width and height limit.
    """

    stage: _PhotosDecodeStage
    reason: _PhotosDecodeReason
    image_format: _PhotosImageFormat
    source_size: tuple[int, int]
    decoded_size: tuple[int, int]
    body_bytes: int
    pixel_limit: int
    output_size: tuple[int, int]


class PhotosDecodeError(ValueError):
    """Describe a decoder refusal without retaining Pillow text or image data.

    Args:
        facts (PhotosDecodeFacts): Fixed numeric and allowlisted format facts.

    Returns:
        None: The static exception message contains no request or image data.
    """

    def __init__(self, facts: PhotosDecodeFacts) -> None:
        """Initialize a safe decoder refusal.

        Args:
            facts (PhotosDecodeFacts): Safe facts retained for diagnostics.

        Returns:
            None: A static safe message is available to internal callers.
        """
        super().__init__("Photo could not be safely decoded.")
        self.facts = facts


_SAFE_PHOTOS_SHORTCUT_KEYS = frozenset({"f", "F", "F11"})
_SAFE_PHOTOS_SHORTCUT_WIDGETS = frozenset({
    "canvas", "text-entry", "control", "other",
})
_SAFE_PHOTOS_SHORTCUT_REASONS = frozenset({
    "inactive", "text-input", "command-modifier", "toggled",
})
# Purpose: Bound Qt keyboard modifier state while retaining native Windows flags.
# Type: int. Units: event-state bits. Scope: fullscreen support observations.
# Consumers: format_safe_photos_shortcut and is_safe_photos_observation.
# Rationale: Twenty bits cover Qt modifiers and native extension flags.
_SAFE_PHOTOS_SHORTCUT_STATE_MAX = 0x000FFFFF

# Purpose: Bound every retained non-failure Photos observation.
# Type: int. Units: characters. Scope: one copied/logged observation.
# Consumers: is_safe_photos_observation.
# Rationale: 256 covers finite labels, dimensions and 64-bit counters.
SAFE_PHOTOS_OBSERVATION_MAX_CHARS = 256
_SAFE_PHOTOS_SHORTCUT_PATTERN = re.compile(
    r"shortcut key=(f|F|F11) state=0x([0-9a-f]{1,5}) "
    r"widget=(canvas|text-entry|control|other) visible=([01]) "
    r"fullscreen=([01])->([01]) "
    r"reason=(inactive|text-input|command-modifier|toggled)"
)
_SAFE_PHOTOS_DECODE_OBSERVATION_PATTERN = re.compile(
    r"decode stage=(source-open|draft|pixel-check|source-convert|"
    r"thumbnail-fallback|resize) reason=(decode-failed|pixel-limit|body-limit|"
    r"reduced|preview-fallback) format=(JPEG|MPO|PNG|WEBP|GIF|TIFF|BMP|OTHER) "
    r"source=([0-9]{1,10})x([0-9]{1,10}) "
    r"decoded=([0-9]{1,10})x([0-9]{1,10}) "
    r"body_bytes=([0-9]{1,19}) max_bytes=([0-9]{1,8}) "
    r"max_pixels=([0-9]{1,8}) "
    r"max_size=([0-9]{1,4})x([0-9]{1,4})"
)


def format_safe_photos_shortcut(
    key: str, state: int, widget: str, visible: bool,
    fullscreen_before: bool, fullscreen_after: bool, reason: str,
) -> str | None:
    """Format one allowlisted fullscreen-key observation for copied support.

    Args:
        key (str): F, shifted F, or F11 keysym from the local event binding.
        state (int): Bounded Qt keyboard modifier-state bitmask.
        widget (str): Fixed widget category, never a widget path or title.
        visible (bool): Whether the lightbox was visible at dispatch.
        fullscreen_before (bool): Fullscreen state before dispatch.
        fullscreen_after (bool): Fullscreen state after dispatch.
        reason (str): Fixed outcome or rejection category.

    Returns:
        str | None: Safe compact trace, or None when any field is invalid.
    """
    if (type(key) is not str or key not in _SAFE_PHOTOS_SHORTCUT_KEYS
            or type(state) is not int
            or not 0 <= state <= _SAFE_PHOTOS_SHORTCUT_STATE_MAX
            or type(widget) is not str
            or widget not in _SAFE_PHOTOS_SHORTCUT_WIDGETS
            or type(visible) is not bool
            or type(fullscreen_before) is not bool
            or type(fullscreen_after) is not bool
            or type(reason) is not str
            or reason not in _SAFE_PHOTOS_SHORTCUT_REASONS):
        return None
    return (
        f"shortcut key={key} state=0x{state:x} widget={widget} "
        f"visible={int(visible)} fullscreen={int(fullscreen_before)}->"
        f"{int(fullscreen_after)} reason={reason}"
    )


def format_safe_photos_decode_facts(
    facts: PhotosDecodeFacts | None,
) -> str | None:
    """Format validated decoder dimensions and fixed limits without raw text.

    Args:
        facts (PhotosDecodeFacts | None): Candidate record of finite stage,
            reason, format, dimensions and policy counters, or absent facts.
            Every field is revalidated before output.

    Returns:
        str | None: Bounded numeric summary, or None for invalid fact shapes.
    """
    if type(facts) is not PhotosDecodeFacts:
        return None
    stage = getattr(facts, 'stage', None)
    reason = getattr(facts, 'reason', None)
    image_format = getattr(facts, 'image_format', None)
    body_bytes = getattr(facts, 'body_bytes', None)
    pixel_limit = getattr(facts, 'pixel_limit', None)
    sizes = (
        getattr(facts, 'source_size', None),
        getattr(facts, 'decoded_size', None),
        getattr(facts, 'output_size', None),
    )
    if any(type(size) is not tuple or len(size) != 2 for size in sizes):
        return None
    source_width, source_height = sizes[0]
    decoded_width, decoded_height = sizes[1]
    output_width, output_height = sizes[2]
    dimensions = (
        source_width, source_height, decoded_width, decoded_height,
        output_width, output_height,
    )
    if (any(type(value) is not int or value < 0
            or value > SAFE_PHOTOS_DECODE_DIMENSION_MAX
            for value in dimensions)
            or type(stage) is not str
            or stage not in {
                "source-open", "draft", "pixel-check", "source-convert",
                "thumbnail-fallback", "resize",
            }
            or type(reason) is not str
            or reason not in {
                "decode-failed", "pixel-limit", "body-limit", "reduced",
                "preview-fallback",
            }
            or type(image_format) is not str
            or image_format not in {
                "JPEG", "MPO", "PNG", "WEBP", "GIF", "TIFF", "BMP", "OTHER",
            }
            or type(body_bytes) is not int
            or not 0 <= body_bytes <= SAFE_PHOTOS_DECODE_BODY_COUNT_MAX
            or type(pixel_limit) is not int
            or not 0 < pixel_limit <= SAFE_PHOTOS_DECODE_PIXEL_MAX
            or not 0 < output_width <= SAFE_PHOTOS_DECODE_OUTPUT_AXIS_MAX
            or not 0 < output_height <= SAFE_PHOTOS_DECODE_OUTPUT_AXIS_MAX):
        return None
    return (
        f"decode stage={stage} reason={reason} "
        f"format={image_format} source={source_width}x{source_height} "
        f"decoded={decoded_width}x{decoded_height} "
        f"body_bytes={body_bytes} max_bytes={SAFE_PHOTOS_DECODE_BODY_MAX_BYTES} "
        f"max_pixels={pixel_limit} "
        f"max_size={output_width}x{output_height}"
    )


def is_safe_photos_observation(summary: str) -> bool:
    """Validate a bounded shortcut or decoder observation before retention.

    Args:
        summary (str): Compact trace candidate from the native viewer owner.

    Returns:
        bool: True only when the full line matches one finite safe grammar.
    """
    if (type(summary) is not str
            or len(summary) > SAFE_PHOTOS_OBSERVATION_MAX_CHARS):
        return False
    shortcut = _SAFE_PHOTOS_SHORTCUT_PATTERN.fullmatch(summary)
    if shortcut is not None:
        return int(shortcut.group(2), 16) <= _SAFE_PHOTOS_SHORTCUT_STATE_MAX
    decoded = _SAFE_PHOTOS_DECODE_OBSERVATION_PATTERN.fullmatch(summary)
    if decoded is None:
        return False
    if int(decoded.group(9)) != SAFE_PHOTOS_DECODE_BODY_MAX_BYTES:
        return False
    # The full grammar establishes these finite labels before the casts.
    facts = PhotosDecodeFacts(
        cast(_PhotosDecodeStage, decoded.group(1)),
        cast(_PhotosDecodeReason, decoded.group(2)),
        cast(_PhotosImageFormat, decoded.group(3)),
        (int(decoded.group(4)), int(decoded.group(5))),
        (int(decoded.group(6)), int(decoded.group(7))),
        int(decoded.group(8)), int(decoded.group(10)),
        (int(decoded.group(11)), int(decoded.group(12))),
    )
    return format_safe_photos_decode_facts(facts) == summary


def format_safe_photos_failure(
    phase: str, kind: str, error: Exception,
) -> str:
    """Format allowlisted Photos failure facts without raw exception text.

    Args:
        phase (str): Operation phase reduced to the fixed safe allowlist.
        kind (str): Fixed operation label, reduced to a known safe value.
        error (Exception): Caught failure whose message is never retained.

    Returns:
        str: Bounded phase, exception class, owned source site and validated
            response facts or local currentness reason when supplied safely.
    """
    safe_phase = phase if phase in _SAFE_PHOTOS_PHASES else "media-fetch"
    safe_kind = (
        kind if kind in _SAFE_PHOTOS_DIAGNOSTIC_KINDS else "other"
    )
    site = safe_photos_error_site(error)
    candidate_type = type(error).__name__
    error_type = (
        candidate_type
        if (candidate_type in _SAFE_PHOTOS_EXCEPTION_TYPES
            and candidate_type.isascii()
            and candidate_type.isidentifier()
            and len(candidate_type) <= SAFE_PHOTOS_EXCEPTION_TYPE_MAX_CHARS)
        else "OtherError"
    )
    response = ""

    if isinstance(error, LinkingMediaNotCurrent):
        reason = getattr(error, "currentness_reason", None)
        if (type(reason) is str
                and reason in _SAFE_MEDIA_CURRENTNESS_REASONS):
            response = f" currentness={reason}"
    elif isinstance(error, LinkingResponseError):
        try:
            validated = LinkingResponseError(
                error.phase, error.route, error.status,
                error.content_kind, error.reason,
                media_policy_facts=error.media_policy_facts,
                transport_step=error.transport_step,
            )
        except (AttributeError, TypeError, ValueError):
            try:
                validated = LinkingResponseError(
                    error.phase, error.route, error.status,
                    error.content_kind, error.reason,
                )
            except (AttributeError, TypeError, ValueError):
                validated = None
        if validated is not None:
            response = " " + validated.safe_summary
    if isinstance(error, PhotosDecodeError):
        decode_facts = format_safe_photos_decode_facts(
            getattr(error, "facts", None),
        )
        if decode_facts is not None:
            response += " " + decode_facts
    return (
        f"phase={safe_phase} kind={safe_kind} error_type={error_type} "
        f"site={site}{response}"
    )


def safe_photos_error_site(error: Exception) -> str:
    """Return only a whitelisted Python source basename and owned location.

    Args:
        error (Exception): Caught worker or Qt application failure.

    Returns:
        str: Safe basename/function/line label, or the fixed value ``unknown``.
    """
    for frame in reversed(traceback.extract_tb(error.__traceback__)):
        source_path = Path(frame.filename).as_posix().lower()
        source = next((label for suffix, label in _SAFE_PHOTOS_SOURCE_SUFFIXES.items()
                       if source_path.endswith(suffix)), None)
        if source is None:
            basename = os.path.basename(frame.filename)
            if basename in _SAFE_PHOTOS_SOURCE_FILES:
                source = basename
        if source is not None and frame.name.isidentifier() and frame.lineno > 0:
            return f"{source}:{frame.name}:{frame.lineno}"
    return "unknown"


def redact_text(text: str, secrets: Iterable[str] = (), redact_paths: bool = True) -> str:
    """Redact configured secrets and obvious credential assignments from text.

    Args:
        text (str): Source text that may contain credentials or local paths.
        secrets (Iterable[str]): Exact sensitive strings to replace.
        redact_paths (bool): Whether to mask Windows paths and the user profile.

    Returns:
        str: Text with configured secrets, credential assignments and optional
            local path values replaced by safe markers.
    """
    result = str(text)
    for secret in secrets:
        value = str(secret or "")
        if value:
            result = result.replace(value, "[REDACTED]")
    result = _SECRET_RE.sub(lambda match: match.group(1) + "=[REDACTED]", result)
    if redact_paths:
        result = re.sub(r"(?i)\b[A-Z]:\\[^\r\n\t]+", "[LOCAL PATH]", result)
        home = str(Path.home())
        if home:
            result = result.replace(home, "[USER PROFILE]")
    return result
