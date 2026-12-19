# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/support_report.py
# Module Type: Windows Tooling
# Purpose: Build a local, bounded and privacy-filtered support report.
# Responsibilities:
#   - Format current diagnostics and allowlisted runtime/settings metadata.
#   - Expose bounded cached owner health before optional local collection.
#   - Include bounded Watcher and updater incident histories in offline reports.
#   - Include a bounded tail of an existing log without reading it whole.
#   - Save a report atomically with restrictive local file permissions.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Build complete offline support text while filtering local sensitive data."""

import json
import math
import os
import re
import tempfile
from collections.abc import Iterable, Mapping
from datetime import datetime, timezone
from pathlib import Path
import time
from urllib.parse import urlsplit, urlunsplit

from .diagnostics import redact_text, watch_incident_history
from .import_commands import ImportWorkerPort
from .update_incidents import format_update_incident_support
from .watcher.health import WatchHealthSnapshot, project_watch_health
from .watcher.utc_preference import UtcPreference

# Purpose: Bound log-tail bytes included in one report.
# Type: int. Units: bytes. Scope: one support report log attachment.
# Consumers: read_support_log. Rationale: Keeps excerpts and memory small.
SUPPORT_LOG_TAIL_MAX_BYTES = 65_536

# Purpose: Identify whether the bounded log offset starts at a line boundary.
# Type: int. Units: bytes. Scope: one report log-tail seek.
# Consumers: read_support_log. Rationale: One preceding byte is sufficient.
SUPPORT_LOG_BOUNDARY_PROBE_BYTES = 1

# Type: int. Units: files. Scope: the retained Watcher log rotations.
# Consumers: build_support_report. Rationale: match the existing local rotating handler.
SUPPORT_LOG_ARCHIVES = 3

# Purpose: Bound each allowlisted metadata value before report formatting.
# Type: int. Units: characters. Scope: one setting or runtime metadata value.
# Consumers: build_support_report. Rationale: Metadata should stay concise.
SUPPORT_METADATA_VALUE_MAX_CHARS = 256

# Purpose: Bound report text independent of diagnostic and log input sizes.
# Type: int. Units: characters. Scope: one complete report.
# Consumers: build_support_report. Rationale: Protect clipboard and disk use.
SUPPORT_REPORT_MAX_CHARS = 150_000

_SETTINGS_KEYS = frozenset({
    "scan_interval_seconds", "stable_seconds", "watch_recursive",
    "create_thumbnails", "attach_sim_camera_metadata", "sync_utc_time",
    "delete_uploaded_files", "close_to_tray", "start_with_windows",
    "manual_thumbnail_mode", "manual_thumbnail_workers",
    "manual_upload_workers", "ai_worker_enabled", "ai_vision_backend",
})
_LIVE_STATE_VALUES = frozenset({
    'active', 'idle', 'unknown', 'not_applicable',
})
_LIVE_OWNER_FIELDS = (
    ('watcher', 'Watcher'), ('import', 'Import'), ('flight', 'Flight'),
    ('photos', 'Photos'), ('ai', 'AI'), ('settings', 'Settings'),
    ('updater', 'Updater'),
)
_RUNTIME_KEYS = frozenset({
    "app_version", "python_version", "platform", "machine", "runtime",
    "pillow",
})
_IDENTITY_RE = re.compile(
    r"(?i)([A-Z]:\\Users\\|/home/|/Users/)[^\\/\s]+"
)
_URL_RE = re.compile(r"(?i)\bhttps?://[^\s<>\"']+")
_POSIX_PATH_RE = re.compile(r"(?<![\w])/(?:[^\s/:]+/)+[^\s,:;]+")
_HOST_LABEL_RE = re.compile(
    r"(?i)(\b(?:host(?:[_ -]?name)?|computer(?:[_ -]?name)?|"
    r"user(?:[_ -]?name)?)\s*[=:]\s*)[^\s,;]+"
)
_EMAIL_RE = re.compile(r"\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b", re.I)
_SECRET_FIELD_RE = re.compile(
    r"(?i)([\"']?(?:api[_ -]?key|authorization|access[_ -]?token|"
    r"refresh[_ -]?token|id[_ -]?token|jwt|token|client[_ -]?secret|"
    r"private[_ -]?key|secret|password|cookie|set-cookie)"
    r"[\"']?\s*[:=]\s*)(?:\"[^\"]*\"|'[^']*'|[^\s,;}\]]+)"
)
_AUTHORIZATION_RE = re.compile(
    r"(?i)([\"']?authorization[\"']?\s*[:=]\s*)"
    r"(?:[\"']?bearer\s+)?[^\r\n,;}]+"
)
_BEARER_RE = re.compile(r"(?i)\bbearer\s+[^\s,;\"'}]+")
_COOKIE_LINE_RE = re.compile(
    r"(?im)([\"']?(?:set-cookie|cookie)[\"']?\s*[:=]\s*)[^\r\n]+"
)
_COORDINATE_RE = re.compile(
    r"(?im)[\"']?\b(latitude_deg|longitude_deg|latitude|longitude|"
    r"altitude|coordinates?|lat|lon|lng|alt|gps|position)\b[\"']?"
    # Consume tuples and partial bracketed or parenthesized tail values.
    r"\s*[=:]\s*(?:"
    r"\[[^\]\r\n]*(?:\]|(?=\r?$))"
    r"|\([^\)\r\n]*(?:\)|(?=\r?$))"
    r"|\"[^\"]*\"|'[^']*'"
    r"|[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?"
    r"(?:\s*,\s*[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?)+"
    r"|[^\s,;}]+)"
)

def redact_support_text(value: str, secrets: Iterable[str] = ()) -> str:
    """Apply diagnostic redaction plus report-specific privacy filters.

    Args:
        value (str): Untrusted diagnostic or log excerpt.
        secrets (Iterable[str]): Known credential values to remove literally.

    Returns:
        str: Redacted text with local identities, URLs and credentials removed.
    """
    result = _AUTHORIZATION_RE.sub(r"\1[REDACTED]", value)
    result = _COOKIE_LINE_RE.sub(r"\1[REDACTED]", result)
    result = _BEARER_RE.sub("Bearer [REDACTED]", result)
    result = _SECRET_FIELD_RE.sub(r"\1[REDACTED]", result)
    result = redact_text(result, secrets, redact_paths=True)
    urls: list[str] = []

    def protect_url(match: re.Match[str]) -> str:
        """Protect one sanitized URL from local path filtering.

        Args:
            match (re.Match[str]): Complete URL token in report text.

        Returns:
            str: Temporary marker restored after path filtering.
        """
        urls.append(_redact_url(match.group(0)))
        return f"\x00SUPPORT_URL_{len(urls) - 1}\x00"

    result = _URL_RE.sub(protect_url, result)
    result = _IDENTITY_RE.sub(r"\1[USER]", result)
    result = _POSIX_PATH_RE.sub("[LOCAL PATH]", result)
    result = _HOST_LABEL_RE.sub(r"\1[REDACTED]", result)
    result = _EMAIL_RE.sub("[EMAIL]", result)
    result = _COORDINATE_RE.sub(r"\1=[REDACTED]", result)
    for index, url in enumerate(urls):
        result = result.replace(f"\x00SUPPORT_URL_{index}\x00", url)
    return result


def format_live_support_snapshot(
    owner_states: Mapping[str, str],
    watcher_health: WatchHealthSnapshot | None,
) -> str:
    """Format only fixed cached owner and Watcher health fields.

    Args:
        owner_states (Mapping[str, str]): Fixed subsystem state labels; no
            paths, settings, log excerpts, live owner objects or free text.
        watcher_health (WatchHealthSnapshot | None): Current redacted projection
            from worker-cached facts, or None when no live worker is available.

    Returns:
        str: A bounded, fixed-schema diagnostic excerpt safe to copy immediately.
    """
    lines = ['Cached live owners']
    for key, label in _LIVE_OWNER_FIELDS:
        state = owner_states.get(key)
        safe_state = (
            state if isinstance(state, str) and state in _LIVE_STATE_VALUES
            else 'unknown'
        )
        lines.append(f'{label}: {safe_state}')
    if watcher_health is None:
        lines.append('Watcher health: not_applicable')
        return '\n'.join(lines)
    recovery_state = (
        watcher_health.recovery_state
        if watcher_health.recovery_state in {'retrying', 'retaining_owner'}
        else 'none'
    )
    lines.append('Watcher health')
    fields = (
        ('status', watcher_health.status),
        ('reason_id', watcher_health.reason_id),
        ('blocking_owner', watcher_health.blocking_owner),
        ('scope', watcher_health.scope),
        ('transport_state', watcher_health.transport_state),
        ('transport_phase', watcher_health.transport_phase or 'none'),
        ('receipt_state', watcher_health.receipt_state),
        ('lifecycle_phase', watcher_health.lifecycle_phase or 'none'),
        ('recovery_state', recovery_state),
    )
    for key, value in fields:
        lines.append(f'{key}: {value}')
    lines.append(
        'producer_phase: ' + (watcher_health.producer_phase or 'none')
    )
    lines.append(f'pending_count: {watcher_health.pending_count}')
    for key, value in (
        ('last_journal_publication_monotonic', getattr(
            watcher_health, 'last_journal_publication_monotonic', None,
        )),
        ('consumer_progress_monotonic', getattr(
            watcher_health, 'consumer_progress_monotonic', None,
        )),
        ('last_successful_scan_wall', watcher_health.last_successful_scan_wall),
        ('last_completed_scan_wall', watcher_health.last_completed_scan_wall),
        ('last_verified_scan_wall', watcher_health.last_verified_scan_wall),
        ('last_admitted_monotonic', watcher_health.last_admitted_monotonic),
        ('last_admitted_wall', watcher_health.last_admitted_wall),
        ('last_journal_publication_wall', getattr(
            watcher_health, 'last_journal_publication_wall', None,
        )),
        ('consumer_progress_wall', getattr(
            watcher_health, 'consumer_progress_wall', None,
        )),
        ('last_confirmed_upload_wall', watcher_health.last_confirmed_upload_wall),
        ('last_terminal_disposition_wall', watcher_health.last_terminal_disposition_wall),
        ('retry_at_wall', watcher_health.retry_at_wall),
        ('expected_deadline_wall', watcher_health.expected_deadline_wall),
        ('blocked_for_seconds', watcher_health.blocked_for_seconds),
        ('no_progress_seconds', watcher_health.no_progress_seconds),
        ('transport_phase_age_seconds', watcher_health.transport_phase_age_seconds),
        ('producer_heartbeat_age_seconds', watcher_health.producer_heartbeat_age_seconds),
        ('producer_phase_age_seconds', watcher_health.producer_phase_age_seconds),
        ('verified_scan_age_seconds', watcher_health.producer_scan_age_seconds),
        ('journal_publication_age_seconds', watcher_health.journal_publication_age_seconds),
        ('consumer_phase_age_seconds', watcher_health.consumer_phase_age_seconds),
        ('consumer_heartbeat_age_seconds', watcher_health.consumer_heartbeat_age_seconds),
        ('consumer_progress_age_seconds', watcher_health.consumer_progress_age_seconds),
        ('lifecycle_age_seconds', watcher_health.lifecycle_age_seconds),
    ):
        if type(value) in (int, float) and math.isfinite(value) and value >= 0:
            lines.append(f'{key}: {value:.1f}')
    progress_phase = watcher_health.consumer_progress_phase
    if type(progress_phase) is str and progress_phase in {
        'head_selected', 'stability_verified', 'source_prepared',
        'inventory_complete', 'dispatch_recorded', 'receipt_confirmed',
        'terminal_disposition',
    }:
        lines.append(f'consumer_progress_phase: {progress_phase}')
    for lease in watcher_health.lease_details:
        age = (
            'unknown' if lease.elapsed_seconds is None else
            f'{lease.elapsed_seconds:.1f}s'
        )
        stage = lease.stage or 'unknown'
        lines.append(
            f'{lease.role}_lease: {lease.reason} · {stage} · age={age}'
        )
    conditions = ', '.join(
        condition.reason_id for condition in watcher_health.active_conditions
    ) or 'none'
    actions = ', '.join(watcher_health.available_actions) or 'none'
    lines.append(f'active_conditions: {conditions}')
    lines.append(f'available_actions: {actions}')
    return '\n'.join(lines)


def format_utc_preference_support(preference: UtcPreference | None) -> str:
    """Include the shared UTC preference status in either toolkit's report.

    Args:
        preference (UtcPreference | None): The current Watcher preference owner,
            or None when this profile has no Watcher command owner yet.
    Returns:
        str: Fixed runtime, persistence and writer fields without storage I/O.
    """
    if not isinstance(preference, UtcPreference):
        return 'UTC preference: unavailable'
    return preference.support_snapshot()


def format_watch_incident_support(
    profile: Path, *, include_disk: bool = False,
) -> str:
    """Expose bounded Watcher incidents, optionally using the read lane.

    Args:
        profile (Path): Existing private profile root for local incident history.
        include_disk (bool): Whether to wait briefly for persisted prior-session
            Watcher incidents from the dedicated diagnostics read lane.

    Returns:
        str: Fixed-schema Watcher incident history safe for Support output.
    """
    return watch_incident_history(profile, include_disk=include_disk)


def format_support_incidents(
    profile: Path, *, include_disk: bool = False,
) -> str:
    """Format Watcher and updater histories for the offline report.

    Args:
        profile (Path): Existing private profile root for local histories.
        include_disk (bool): Whether to include durable prior-session Watcher
            and updater outcomes. False reads only the cached Watcher ring.

    Returns:
        str: Fixed-schema Watcher and updater incident history. Disk collection
            is intended for the existing background Support read lane.
    """
    sections = [watch_incident_history(profile, include_disk=include_disk)]
    if include_disk:
        sections.append(format_update_incident_support(profile))
    return '\n'.join(sections)


def format_import_support_health(worker: ImportWorkerPort | None) -> str:
    """Format the Import worker's physical lifetime and cached health for Support.

    Args:
        worker (ImportWorkerPort | None): The current Import worker owned by the
            native window, or None when no upload has been admitted.
    Returns:
        str: Fixed phase, transport and timing fields without file, gallery or
            connection identifiers. No filesystem, log or network access occurs.
    """
    if worker is None or not worker.is_alive():
        return 'Import health: idle'
    observe = getattr(worker, 'latest_import_health', None)
    facts = observe() if callable(observe) else None
    if facts is None:
        return 'Import health: waiting for queue observation'
    monotonic_now = time.monotonic()
    projected = project_watch_health(facts, now_monotonic=monotonic_now, now_wall=time.time())
    # An Import may be on its first physical upload before the shared capture
    # consumer has published a pending-count snapshot. Its transport witness
    # already applies here independently of that capture-only presentation.
    transport = (
        'active' if facts.physical_transport_active is True else
        'idle' if facts.physical_transport_active is False else 'unknown'
    )
    lines = [
        'Import health: active',
        f'Import phase: {projected.consumer_phase or "unknown"}',
        f'Import blocking owner: {projected.blocking_owner if facts.pending_count else "unknown"}',
        f'Import transport: {transport}',
    ]
    if facts.consumer_phase_started_monotonic is not None:
        age = max(0.0, monotonic_now - facts.consumer_phase_started_monotonic)
        lines.append(f'Import phase age seconds: {age:.1f}')
    if projected.retry_at_wall is not None:
        lines.append(f'Import retry at wall: {projected.retry_at_wall:.1f}')
    return '\n'.join(lines)


def _redact_url(value: str) -> str:
    """Remove URL credentials, query values and fragments.

    Args:
        value (str): One URL token found in report text.

    Returns:
        str: URL origin/path without credentials or query/fragment data.
    """
    try:
        parsed = urlsplit(value)
    except ValueError:
        return "[URL REDACTED]"
    host = parsed.hostname or ""
    try:
        port = parsed.port
    except ValueError:
        port = None
    if ":" in host and not host.startswith("["):
        host = f"[{host}]"
    if port is not None:
        host += f":{port}"
    query = "[REDACTED]" if parsed.query else ""
    fragment = "[REDACTED]" if parsed.fragment else ""
    return urlunsplit((parsed.scheme, host, parsed.path, query, fragment))


def _safe_metadata(
    values: Mapping[str, str | int | float | bool | None],
    allowed_keys: frozenset[str],
    secrets: tuple[str, ...],
) -> list[tuple[str, str]]:
    """Select and bound primitive values from a fixed metadata allowlist.

    Args:
        values (Mapping[str, str | int | float | bool | None]): Caller metadata;
            only finite floating-point values are retained.
        allowed_keys (frozenset[str]): Fixed field names admitted to output.
        secrets (tuple[str, ...]): Known credentials excluded from values.

    Returns:
        list[tuple[str, str]]: Ordered field/value pairs safe for rendering.
    """
    output: list[tuple[str, str]] = []
    for key in sorted(allowed_keys):
        value = values.get(key)
        if type(value) not in (str, int, float, bool) and value is not None:
            continue
        if value is None:
            continue
        if type(value) is float and not math.isfinite(value):
            continue
        safe = redact_support_text(
            str(value), secrets,
        )[:SUPPORT_METADATA_VALUE_MAX_CHARS]
        output.append((key, safe))
    return output


def read_support_log(log_path: Path, secrets: Iterable[str] = ()) -> tuple[str, str]:
    """Read the same bounded and redacted local log excerpt for each frontend.

    Args:
        log_path (Path): Current profile's known rotating log file.
        secrets (Iterable[str]): Known credentials to remove literally.
    Returns:
        tuple[str, str]: Source-language inclusion status and safe complete lines,
            or a missing/unreadable status with empty text.
    """
    try:
        with log_path.open('rb') as stream:
            stream.seek(0, os.SEEK_END)
            offset = max(0, stream.tell() - SUPPORT_LOG_TAIL_MAX_BYTES)
            previous_byte = b''
            if offset:
                stream.seek(offset - SUPPORT_LOG_BOUNDARY_PROBE_BYTES)
                previous_byte = stream.read(SUPPORT_LOG_BOUNDARY_PROBE_BYTES)
            stream.seek(offset)
            tail = stream.read(SUPPORT_LOG_TAIL_MAX_BYTES)
    except FileNotFoundError:
        return 'status: missing', ''
    except OSError:
        return 'status: unreadable', ''
    leading_partial_line = bool(offset and previous_byte != b'\n')
    if leading_partial_line:
        newline = tail.find(b'\n')
        tail = tail[newline + 1:] if newline >= 0 else b''
    status = (
        f"status: included; bytes={len(tail)}; truncated={'yes' if offset else 'no'}; "
        f"leading_partial_line={'dropped' if leading_partial_line else 'no'}"
    )
    return status, redact_support_text(tail.decode('utf-8', errors='replace'), secrets)


def format_overlay_support(snapshot: Mapping[str, object]) -> str:
    """Present the source pipeline's separately observed stages in support text.

    Args:
        snapshot (Mapping[str, object]): Credential-free Overlay runtime metadata.
    Returns:
        str: Compact bounded owner, delivery and renderer facts for the support report.
    """
    fields = ("generation", "enabled", "port", "port_fault", "assets_ready", "profile", "sequence",
              "acquisition", "projection", "projection_error", "last_projection_utc", "phase",
              "freshness", "transport", "renderer_evidence")
    return "\n".join([
        "OBS Overlay",
        *(f"{key}: {json.dumps(snapshot[key], ensure_ascii=True)}" for key in fields if key in snapshot),
    ])


def build_support_report(
    diagnostic_text: str,
    settings: Mapping[str, str | int | float | bool | None],
    runtime: Mapping[str, str | int | float | bool | None],
    log_path: Path | None = None,
    *,
    captured_at: datetime | None = None,
    secrets: Iterable[str] = (),
) -> str:
    """Build readable offline support text from safe diagnostics and local log.

    Args:
        diagnostic_text (str): Prebuilt current diagnostic details to retain.
        settings (Mapping[str, str | int | float | bool | None]): Settings;
            only allowlisted primitive values and finite floats are included.
        runtime (Mapping[str, str | int | float | bool | None]): Runtime facts;
            only allowlisted primitive values and finite floats are included.
        log_path (Path | None): Optional existing log whose tail is included.
        captured_at (datetime | None): Optional deterministic capture timestamp.
        secrets (Iterable[str]): Known credentials to remove from metadata,
            diagnostics and log text even when they lack a recognizable label.

    Returns:
        str: Complete bounded report with redacted diagnostics and log status.
    """
    timestamp = captured_at or datetime.now(timezone.utc)
    if timestamp.tzinfo is None:
        timestamp = timestamp.replace(tzinfo=timezone.utc)
    known_secrets = tuple(secret for secret in secrets if secret)
    lines = [
        "PHP Gallery Windows Support Report",
        f"Captured: {timestamp.astimezone(timezone.utc).isoformat()}",
        "Collection: offline; no network access",
        "",
        "Runtime",
    ]
    lines.extend(
        f"{key}: {value}"
        for key, value in _safe_metadata(runtime, _RUNTIME_KEYS, known_secrets)
    )
    lines.extend(["", "Settings"])
    for key, value in _safe_metadata(settings, _SETTINGS_KEYS, known_secrets):
        # The profile value only seeds UtcPreference when its sidecar is absent.
        label = (
            'sync_utc_time_legacy_seed'
            if key == 'sync_utc_time' else key
        )
        lines.append(f'{label}: {value}')
    lines.extend([
        "", "Current diagnostics",
        redact_support_text(diagnostic_text, known_secrets),
    ])
    lines.extend(["", "Log tail"])
    if log_path is None:
        lines.append("status: not requested")
    else:
        status, excerpt = read_support_log(log_path, known_secrets)
        lines.append(status)
        if status.startswith('status: included;'):
            lines.append(excerpt)
        for generation in range(1, SUPPORT_LOG_ARCHIVES + 1):
            archive = log_path.with_name(f"{log_path.name}.{generation}")
            if archive.is_symlink() or not archive.is_file():
                continue
            _, tail = read_support_log(archive, known_secrets)
            overlay = [line for line in tail.splitlines() if "[overlay]" in line]
            if overlay:
                lines.extend((f"Overlay diagnostics from log rotation {generation}", *overlay))
    report = "\n".join(lines)
    if len(report) > SUPPORT_REPORT_MAX_CHARS:
        marker = "\n[REPORT TRUNCATED]"
        report = report[:SUPPORT_REPORT_MAX_CHARS - len(marker)] + marker
    return report


def save_support_report(path: Path, report: str) -> None:
    """Atomically save support text as a restrictive local file.

    Args:
        path (Path): User-selected destination path.
        report (str): Complete report text returned by the builder.

    Returns:
        None: The destination contains the report after a successful write.
    """
    path.parent.mkdir(parents=True, exist_ok=True)
    descriptor, temporary_name = tempfile.mkstemp(
        prefix=f".{path.name}.", suffix=".tmp", dir=path.parent,
    )
    try:
        if os.name != "nt":
            os.chmod(temporary_name, 0o600)
        with os.fdopen(descriptor, "w", encoding="utf-8", newline="\n") as stream:
            stream.write(report)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary_name, path)
    except BaseException:
        try:
            os.close(descriptor)
        except OSError:
            pass
        try:
            os.unlink(temporary_name)
        except OSError:
            pass
        raise
