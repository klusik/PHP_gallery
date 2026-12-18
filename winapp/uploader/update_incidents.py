# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/update_incidents.py
# Module Type: Windows Tooling
# Purpose: Retain a bounded privacy-safe history of updater outcomes.
# Responsibilities:
#   - Validate fixed updater incident fields before durable storage.
#   - Preserve recent attempts atomically in the private app profile.
#   - Parse only allowlisted refusal markers from a bounded Setup log tail.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Persist bounded updater events without retaining raw failure text."""

import json
import os
import re
import stat
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from typing import TypedDict

from .models import JsonValue

# Purpose: Bound retained updater lifecycle events per app profile.
# Type: int. Units: events. Scope: one updater incident document.
# Consumers: record_update_incident and read_update_incidents.
# Rationale: Keep useful recent history small across repeated failed updates.
UPDATE_INCIDENT_LIMIT = 12

# Purpose: Bound data read from an owned Inno Setup log.
# Type: int. Units: bytes. Scope: one refusal marker lookup.
# Consumers: read_setup_refusal. Rationale: Never load arbitrary logs wholesale.
SETUP_LOG_TAIL_MAX_BYTES = 8_192

# Purpose: Bound updater incident JSON read and write size.
# Type: int. Units: bytes. Scope: one profile's complete history document.
# Consumers: incident validation and atomic publication.
# Rationale: Twelve strict records fit well below this defensive ceiling.
UPDATE_INCIDENT_DOCUMENT_MAX_BYTES = 24_576

# Purpose: Bound native Setup process exit codes retained in Support history.
# Type: int. Units: code. Scope: one Setup process result.
# Consumers: _make_record and _validate_record.
# Rationale: GetExitCodeProcess returns an unsigned 32-bit process code.
UPDATE_SETUP_EXIT_CODE_MAX = 4_294_967_295

# Purpose: Bound native Windows error values retained in Support history.
# Type: int. Units: code. Scope: one Windows API failure.
# Consumers: _make_record and _validate_record.
# Rationale: Win32 error values are unsigned 32-bit integers.
UPDATE_WINERROR_MAX = 4_294_967_295

# Purpose: Bound recorded poll counts and elapsed durations from untrusted JSON.
# Type: int. Units: attempts or seconds. Scope: one shutdown history event.
# Consumers: _make_record. Rationale: Signed 32-bit range exceeds any normal wait.
UPDATE_SHUTDOWN_METRIC_MAX = 2_147_483_647

# Purpose: Bound refusal marker tokens considered from Setup log lines.
# Type: int. Units: characters. Scope: one exact preflight marker.
# Consumers: _SETUP_REFUSAL_RE. Rationale: Known refusal codes are short tokens.
UPDATE_SETUP_MARKER_MAX_CHARS = 64

# Purpose: Bound canonical numeric updater version identifiers.
# Type: int. Units: characters. Scope: one recorded target version.
# Consumers: _TARGET_VERSION_RE and _make_record.
# Rationale: Match the established three-part updater version contract.
UPDATE_TARGET_VERSION_LENGTH_MAX = 32


class UpdateIncidentRecord(TypedDict):
    """Describe one validated updater event stored in the profile.

    Fields:
        recorded_at: UTC ISO timestamp assigned when recorded.
        phase: Fixed updater stage label.
        reason: Fixed outcome or transition label.
        target_version: Canonical dotted numeric target or None.
        setup_exit_code: Unsigned process result or None.
        winerror: Unsigned Win32 code or None.
        installer_verified: Verified installer-byte state or None.
        setup_reason: Allowlisted refusal marker or None.
        shutdown_attempts: Number of observed polls or None for other phases.
        wait_seconds: Elapsed monotonic seconds or None for other phases.
    """

    recorded_at: str
    phase: str
    reason: str
    target_version: str | None
    setup_exit_code: int | None
    winerror: int | None
    installer_verified: bool | None
    setup_reason: str | None
    shutdown_attempts: int | None
    wait_seconds: int | None

_UPDATE_INCIDENT_FILE = 'update-incidents.json'
_SCHEMA_VERSION = 1
_PHASES = frozenset({
    'shutdown_probe', 'installer_verification', 'setup_launch',
    'setup_status', 'post_install_verification', 'restart', 'completed',
    'shutdown_wait', 'force_quit',
})
_REASONS = frozenset({
    'target_still_running', 'shutdown_probe_failed',
    'shutdown_snapshot_failed', 'shutdown_enumeration_failed',
    'shutdown_open_process_failed', 'shutdown_wait_failed',
    'shutdown_path_query_failed', 'shutdown_pid_unverified',
    'installer_verification_failed',
    'setup_launch_refused', 'setup_failed', 'reboot_required',
    'installed_version_mismatch', 'installed_version_unavailable',
    'restart_failed', 'updated',
    'shutdown_started', 'shutdown_extended', 'shutdown_processes_exited',
    'force_available', 'force_requested', 'force_termination_issued',
    'force_identity_unverified', 'force_terminate_failed', 'force_exit_unconfirmed',
    'installer_starting',
})
_SETUP_REFUSAL_MARKERS = frozenset({
    'redirected-runtime-path', 'occupied-runtime-slot',
    'uploader-shutdown-timeout', 'uploader-shutdown-unavailable',
    'runtime-preflight-unavailable',
    'stale-unified-runtime-owner-unverified', 'missing-install-registration',
    'install-location-mismatch', 'runtime-version-unverified',
    'stale-unified-runtime-archive-unavailable', 'launcher-replacement-blocked',
    'owner-recheck', 'stale-unified-runtime-owner-recheck',
    'stale-unified-runtime-archive-failed', 'unified-runtime-rename',
    'legacy-qt-runtime-rename',
})
_SETUP_REFUSAL_RE = re.compile(
    rb'^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}   '
    rb'WinApp (?:preflight rejected|runtime retirement refused): '
    rb'([a-z0-9-]+)\r?$'
)
_TARGET_VERSION_RE = re.compile(r'(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)')
_TIMESTAMP_RE = re.compile(
    r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}'
    r'(?:\.\d{1,6})?\+00:00'
)
_REQUIRED_FIELDS = frozenset({
    'recorded_at', 'phase', 'reason', 'target_version', 'setup_exit_code',
    'winerror', 'installer_verified', 'setup_reason',
})

_SHUTDOWN_FIELDS = frozenset({'shutdown_attempts', 'wait_seconds'})


def record_update_incident(
    profile: Path, phase: str, reason: str, *,
    target_version: str | None = None, setup_exit_code: int | None = None,
    winerror: int | None = None, installer_verified: bool | None = None,
    setup_reason: str | None = None, shutdown_attempts: int | None = None,
    wait_seconds: int | None = None,
) -> None:
    """Append a validated updater event to profile history.

    Args:
        profile (Path): Existing private WinApp profile directory.
        phase (str): Fixed updater phase from the updater incident schema.
        reason (str): Fixed outcome or transition from the updater incident schema.
        target_version (str | None): Optional canonical dotted numeric version.
        setup_exit_code (int | None): Optional unsigned Setup process result.
        winerror (int | None): Optional unsigned Windows error code.
        installer_verified (bool | None): Whether installer bytes were verified.
        setup_reason (str | None): Optional exact allowlisted refusal code.
        shutdown_attempts (int | None): Number of polls performed so far.
        wait_seconds (int | None): Monotonic whole seconds spent in shutdown.

    Returns:
        None: Atomically retains the newest valid events; invalid input or
            optional persistence failure leaves the existing file untouched.
    """
    candidate = _make_record(
        phase, reason, target_version, setup_exit_code, winerror,
        installer_verified, setup_reason, shutdown_attempts, wait_seconds,
    )
    if candidate is None or not _is_plain_directory(profile):
        return
    rows = read_update_incidents(profile)
    rows.append(candidate)
    payload = {'schema_version': _SCHEMA_VERSION,
               'attempts': rows[-UPDATE_INCIDENT_LIMIT:]}
    encoded = json.dumps(payload, ensure_ascii=True, separators=(',', ':'))
    data = encoded.encode('utf-8')
    if len(data) > UPDATE_INCIDENT_DOCUMENT_MAX_BYTES:
        return
    path = profile / _UPDATE_INCIDENT_FILE
    if not _is_plain_directory(profile) or _is_reparse_point(path):
        return
    temporary: str | None = None
    try:
        descriptor, temporary = tempfile.mkstemp(
            prefix='.update-incidents-', suffix='.tmp', dir=profile,
        )
        with os.fdopen(descriptor, 'wb') as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    except Exception:
        # Optional diagnostic persistence must never mask updater outcome.
        return
    finally:
        if temporary is not None:
            try:
                os.unlink(temporary)
            except FileNotFoundError:
                pass
            except OSError:
                pass


def read_setup_refusal(log_path: Path) -> str | None:
    """Read one known refusal code from a bounded tail of an exact Setup log.

    Args:
        log_path (Path): Exact Setup log owned by the current update session.

    Returns:
        str | None: Allowlisted refusal marker, or None when absent, unknown,
            unreadable, malformed or outside the bounded tail.
    """
    if not _is_plain_file(log_path):
        return None
    try:
        with log_path.open('rb') as stream:
            stream.seek(0, os.SEEK_END)
            size = stream.tell()
            offset = max(0, size - SETUP_LOG_TAIL_MAX_BYTES)
            previous = b''
            if offset:
                stream.seek(offset - 1)
                previous = stream.read(1)
            stream.seek(offset)
            tail = stream.read(SETUP_LOG_TAIL_MAX_BYTES)
    except OSError:
        return None
    if offset and previous != b'\n':
        newline = tail.find(b'\n')
        tail = tail[newline + 1:] if newline >= 0 else b''
    for line in reversed(tail.splitlines()):
        match = _SETUP_REFUSAL_RE.fullmatch(line)
        if match is None:
            continue
        marker = match.group(1).decode('ascii')
        if (len(marker) <= UPDATE_SETUP_MARKER_MAX_CHARS
                and marker in _SETUP_REFUSAL_MARKERS):
            return marker
    return None


def read_update_incidents(profile: Path) -> list[UpdateIncidentRecord]:
    """Return validated fixed-schema attempts from the profile document.

    Args:
        profile (Path): Existing private WinApp profile directory.

    Returns:
        list[UpdateIncidentRecord]: Chronological fixed-field rows; malformed,
            missing, oversized or inaccessible documents produce an empty list.
    """
    path = profile / _UPDATE_INCIDENT_FILE
    if not _is_plain_directory(profile) or _is_reparse_point(path):
        return []
    try:
        with path.open('rb') as stream:
            encoded = stream.read(UPDATE_INCIDENT_DOCUMENT_MAX_BYTES + 1)
    except OSError:
        return []
    if len(encoded) > UPDATE_INCIDENT_DOCUMENT_MAX_BYTES:
        return []
    try:
        document = json.loads(encoded.decode('utf-8'),
                              object_pairs_hook=_unique_object)
    except (ValueError, RecursionError):
        return []
    if (type(document) is not dict
            or set(document) != {'schema_version', 'attempts'}
            or type(document['schema_version']) is not int
            or document['schema_version'] != _SCHEMA_VERSION
            or type(document['attempts']) is not list):
        return []
    rows = [safe for item in document['attempts']
            if (safe := _validate_record(item)) is not None]
    return rows[-UPDATE_INCIDENT_LIMIT:]


def format_update_incident_support(profile: Path) -> str:
    """Format retained updater history with only its fixed safe fields.

    Args:
        profile (Path): Existing private WinApp profile directory.

    Returns:
        str: Bounded chronological updater outcomes with no local paths or
            untrusted exception and log text.
    """
    rows = read_update_incidents(profile)
    if not rows:
        return 'Updater incident history: none retained'
    lines = ['Recent updater attempts and events']
    for index, row in enumerate(rows, start=1):
        lines.append(
            f'attempt {index}: {row["recorded_at"]}; phase={row["phase"]}; '
            f'reason={row["reason"]}'
        )
        for key in (
            'target_version', 'setup_exit_code', 'winerror',
            'installer_verified', 'setup_reason',
            'shutdown_attempts', 'wait_seconds',
        ):
            value = row[key]
            if value is not None:
                lines.append(f'{key}: {value}')
    return '\n'.join(lines)


def _make_record(
    phase: str, reason: str, target_version: str | None,
    setup_exit_code: int | None, winerror: int | None,
    installer_verified: bool | None, setup_reason: str | None,
    shutdown_attempts: int | None, wait_seconds: int | None,
) -> UpdateIncidentRecord | None:
    """Create a timestamped fixed-schema row after strict scalar checks.

    Args:
        phase (str): Candidate fixed updater phase.
        reason (str): Candidate fixed terminal reason.
        target_version (str | None): Candidate bounded version identifier.
        setup_exit_code (int | None): Candidate Setup exit code.
        winerror (int | None): Candidate Windows error code.
        installer_verified (bool | None): Candidate byte verification state.
        setup_reason (str | None): Candidate allowlisted refusal marker.
        shutdown_attempts (int | None): Candidate bounded shutdown poll count.
        wait_seconds (int | None): Candidate bounded shutdown duration in seconds.

    Returns:
        UpdateIncidentRecord | None: Safe record with exact schema or None on invalid
            input. No caller-supplied free text is retained.
    """
    if type(phase) is not str or phase not in _PHASES:
        return None
    if type(reason) is not str or reason not in _REASONS:
        return None
    if target_version is not None and (
            type(target_version) is not str
            or len(target_version) > UPDATE_TARGET_VERSION_LENGTH_MAX
            or _TARGET_VERSION_RE.fullmatch(target_version) is None):
        return None
    if setup_exit_code is not None and (
            type(setup_exit_code) is not int
            or not 0 <= setup_exit_code <= UPDATE_SETUP_EXIT_CODE_MAX):
        return None
    if winerror is not None and (
            type(winerror) is not int
            or not 0 <= winerror <= UPDATE_WINERROR_MAX):
        return None
    if installer_verified is not None and type(installer_verified) is not bool:
        return None
    if setup_reason is not None and (
            type(setup_reason) is not str
            or setup_reason not in _SETUP_REFUSAL_MARKERS):
        return None
    for metric in (shutdown_attempts, wait_seconds):
        if metric is not None and (
            type(metric) is not int or not 0 <= metric <= UPDATE_SHUTDOWN_METRIC_MAX
        ):
            return None
    return {
        'recorded_at': datetime.now(timezone.utc).isoformat(),
        'phase': phase, 'reason': reason, 'target_version': target_version,
        'setup_exit_code': setup_exit_code, 'winerror': winerror,
        'installer_verified': installer_verified, 'setup_reason': setup_reason,
        'shutdown_attempts': shutdown_attempts, 'wait_seconds': wait_seconds,
    }


def _validate_record(value: JsonValue) -> UpdateIncidentRecord | None:
    """Revalidate one decoded row before it can enter Support output.

    Args:
        value (JsonValue): Untrusted decoded value. An eligible row is an object
            holding a timestamp, phase, reason, optional version and Setup and
            Windows codes, optional byte-verification state and refusal reason.

    Returns:
        UpdateIncidentRecord | None: Fresh exact-schema copy or None when
            malformed.
    """
    if (type(value) is not dict or not _REQUIRED_FIELDS <= set(value)
            or not set(value) <= _REQUIRED_FIELDS | _SHUTDOWN_FIELDS):
        return None
    timestamp = value['recorded_at']
    if (type(timestamp) is not str
            or _TIMESTAMP_RE.fullmatch(timestamp) is None):
        return None
    safe = _make_record(
        value['phase'], value['reason'], value['target_version'],
        value['setup_exit_code'], value['winerror'],
        value['installer_verified'], value['setup_reason'],
        value.get('shutdown_attempts'), value.get('wait_seconds'),
    )
    if safe is None:
        return None
    safe['recorded_at'] = timestamp
    return safe


def _unique_object(pairs: list[tuple[str, JsonValue]]) -> dict[str, JsonValue]:
    """Reject duplicate JSON object members before schema validation.

    Args:
        pairs (list[tuple[str, JsonValue]]): Decoded object members in source order.

    Returns:
        dict[str, JsonValue]: Object with each decoded member represented once.
    Raises:
        ValueError: A member name occurs more than once in the same object.
    """
    result: dict[str, JsonValue] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate updater incident member.')
        result[key] = value
    return result


def _is_reparse_point(path: Path) -> bool:
    """Check whether an existing path is a symlink or Windows reparse point.

    Args:
        path (Path): Existing profile child or Setup log path.

    Returns:
        bool: True when the filesystem entry redirects through a link/reparse
            point, or its metadata cannot be safely inspected.
    """
    try:
        info = path.lstat()
    except FileNotFoundError:
        return False
    except OSError:
        return True
    reparse = getattr(stat, 'FILE_ATTRIBUTE_REPARSE_POINT', 0)
    return stat.S_ISLNK(info.st_mode) or bool(
        getattr(info, 'st_file_attributes', 0) & reparse
    )


def _is_plain_directory(path: Path) -> bool:
    """Require a real non-reparse directory before profile access.

    Args:
        path (Path): Existing app profile path.

    Returns:
        bool: True only for a normal directory entry without link redirection.
    """
    if _has_reparse_ancestor(path):
        return False
    try:
        return stat.S_ISDIR(path.lstat().st_mode)
    except OSError:
        return False


def _is_plain_file(path: Path) -> bool:
    """Require a regular non-reparse file before bounded log reading.

    Args:
        path (Path): Exact Setup log entry.

    Returns:
        bool: True only for a regular file with no link redirection.
    """
    if _has_reparse_ancestor(path):
        return False
    try:
        return stat.S_ISREG(path.lstat().st_mode)
    except OSError:
        return False


def _has_reparse_ancestor(path: Path) -> bool:
    """Reject a path if any existing component redirects elsewhere.

    Args:
        path (Path): Profile directory or exact Setup log path.

    Returns:
        bool: True if the entry or any parent is a symlink/reparse point.
    """
    return any(_is_reparse_point(component) for component in (path, *path.parents))
