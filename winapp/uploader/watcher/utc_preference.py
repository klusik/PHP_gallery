# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/utc_preference.py
# Module Type: Watcher UTC Preference Owner
# Purpose: Keep UTC synchronization responsive while its durable choice is saved.
# Responsibilities:
#   - Own one runtime boolean independent of Watcher settings persistence.
#   - Persist and verify the preference through a bounded private sidecar.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own live UTC intent and its independent local persistence."""

import os
import stat
import threading
import time
from pathlib import Path
from typing import Callable

from ..flight_jobs import WatcherContinuation, WorkspaceLease
from ..localization import gettext_noop
from ..state_store import atomic_write_json, encode_json_payload

# Purpose: Bound the complete preference sidecar read and write.
# Type: int. Units: bytes. Scope: one user's Watcher UTC preference.
# Consumers: _read_preference and _write_preference.
# Rationale: The canonical versioned JSON document is under 128 bytes.
UTC_PREFERENCE_MAX_BYTES = 128

# Purpose: Pace passive persistence retries without delaying UI event handling.
# Type: float. Units: seconds. Scope: one preference owner instance.
# Consumers: UtcPreference.poll.
# Rationale: A two-second retry cadence avoids tight disk loops during outages.
UTC_PREFERENCE_RETRY_SECONDS = 2.0

UTC_PREFERENCE_FILE = 'watcher-utc-preference.json'
UTC_PENDING_OFF_ENVIRONMENT_KEY = 'PHP_GALLERY_WATCHER_UTC_PENDING_OFF'
UTC_PREFERENCE_RETRY_MESSAGE = gettext_noop(
    'UTC preference could not be saved. Retrying…',
)


def _local_stat(
    path: Path, *, directory: bool = False,
) -> os.stat_result | None:
    """Read preference path identity without following the final entry.

    Args:
        path (Path): Workspace directory or fixed sidecar path.
        directory (bool): Whether the present path must be a directory.
    Returns:
        os.stat_result | None: Safe entry metadata, or None when absent.
    Raises:
        OSError: The path exists but is redirected or has an unsafe type.
    """
    try:
        info = path.lstat()
    except FileNotFoundError:
        return None
    if (getattr(info, 'st_file_attributes', 0)
            & getattr(stat, 'FILE_ATTRIBUTE_REPARSE_POINT', 0)):
        raise OSError('UTC preference path is redirected.')
    if directory:
        if not stat.S_ISDIR(info.st_mode):
            raise OSError('UTC preference workspace is unsafe.')
    elif not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise OSError('UTC preference file is unsafe.')
    return info


def _read_preference(root: Path) -> bool | None:
    """Read and validate the optional one-boolean preference document.

    Args:
        root (Path): Private per-user flight workspace, possibly not created yet.
    Returns:
        bool | None: Persisted choice, or None when no sidecar exists.
    Raises:
        OSError: Workspace or existing sidecar cannot be safely verified.
    """
    profile = _local_stat(root, directory=True)
    if profile is None:
        return None
    path = root / UTC_PREFERENCE_FILE
    named = _local_stat(path)
    if named is None:
        return None
    flags = os.O_RDONLY | getattr(os, 'O_BINARY', 0)
    flags |= getattr(os, 'O_NOFOLLOW', 0) | getattr(os, 'O_NONBLOCK', 0)
    descriptor = os.open(path, flags)
    try:
        source = os.fdopen(descriptor, 'rb')
    except BaseException:
        os.close(descriptor)
        raise
    with source:
        opened = os.fstat(source.fileno())
        if not _same_file(named, opened):
            raise OSError('UTC preference file changed while opening.')
        payload = source.read(UTC_PREFERENCE_MAX_BYTES + 1)
        after = os.fstat(source.fileno())
        named_after = _local_stat(path)
        if (named_after is None or not _same_file(opened, after)
                or not _same_file(after, named_after)):
            raise OSError('UTC preference file changed while reading.')
        current_profile = _local_stat(root, directory=True)
        if (current_profile is None
                or (current_profile.st_dev, current_profile.st_ino)
                != (profile.st_dev, profile.st_ino)):
            raise OSError('UTC preference workspace changed while reading.')
    for enabled in (False, True):
        encoded = encode_json_payload({
            'schema_version': 1,  # Initial UTC-only format.
            'enabled': enabled,
        }).encode('utf-8')
        if payload == encoded:
            return enabled
    raise OSError('UTC preference document is invalid or oversized.')


def _same_file(first: os.stat_result, second: os.stat_result) -> bool:
    """Compare safe file identity and single-link regular-file metadata.

    Args:
        first (os.stat_result): Earlier lstat/fstat evidence.
        second (os.stat_result): Later lstat/fstat evidence.
    Returns:
        bool: True when both readings identify the same ordinary file.
    """
    return (
        stat.S_ISREG(first.st_mode) and stat.S_ISREG(second.st_mode)
        and first.st_nlink == second.st_nlink == 1
        and first.st_dev == second.st_dev and first.st_ino == second.st_ino
        and first.st_size == second.st_size
        and first.st_mtime_ns == second.st_mtime_ns
    )


def _write_preference(root: Path, enabled: bool) -> None:
    """Atomically publish, fsync, and read back one exact boolean choice.

    Args:
        root (Path): Existing private per-user flight workspace.
        enabled (bool): Exact choice to persist.
    Returns:
        None: The complete replacement was synced and confirmed by readback.
    Raises:
        OSError: Workspace, write, replacement, sync or readback failed.
        RuntimeError: Another process owns the independent preference lease.
        ValueError: The lease no longer verifies the same workspace.
    """
    lease = WorkspaceLease(root, lock_name='watcher-utc-preference.lock')
    try:
        path = root / UTC_PREFERENCE_FILE
        _local_stat(path)
        lease.verify()
        atomic_write_json(
            path, {'schema_version': 1, 'enabled': enabled}, require_sync=True,
            max_bytes=UTC_PREFERENCE_MAX_BYTES,
        )
        lease.verify()
        if _read_preference(root) is not enabled:
            raise OSError('UTC preference readback did not match.')
        lease.verify()
    finally:
        lease.release()


class UtcPreference:
    """Own immediate UTC runtime changes and asynchronous durable retries."""

    def __init__(
        self, root: Path, legacy_enabled: bool,
        emit: Callable[[str, str], None],
    ) -> None:
        """Load the durable choice or fall back to the legacy profile value.

        Args:
            root (Path): Existing private per-user flight workspace.
            legacy_enabled (bool): Old Watcher opt-in used only without a sidecar.
            emit (Callable[[str, str], None]): Fixed-level and safe message event sink.
        Returns:
            None: Initializes one runtime preference owner.
        """
        self._root = root
        self._profile_digest = WatcherContinuation.profile_digest(root)
        self._emit = emit
        self._lock = threading.Lock()
        self._reported_failure_for: bool | None = None
        storage_unknown = False
        try:
            saved = _read_preference(root)
        except OSError:
            saved = None
            storage_unknown = True
            self._report()
            self._reported_failure_for = False
        inherited_off = (
            os.environ.get(UTC_PENDING_OFF_ENVIRONMENT_KEY) == self._profile_digest
        )
        self._enabled = False if inherited_off or storage_unknown else (
            legacy_enabled if saved is None else saved
        )
        repair_off = storage_unknown or (inherited_off and saved is not False)
        self._desired: bool | None = False if repair_off else None
        self._writer: threading.Thread | None = None
        self._writer_generation = 0
        self._next_retry = 0.0
        self._pending_since = time.monotonic() if repair_off else None
        if inherited_off and saved is False:
            self._clear_pending_off_marker()
        elif self._desired is False:
            self._set_pending_off_marker()

    @property
    def enabled(self) -> bool:
        """Return the cached runtime UTC synchronization choice.

        Returns:
            bool: Current runtime choice, independent of persistence status.
        """
        with self._lock:
            return self._enabled

    @property
    def pending(self) -> bool:
        """Report whether a durable save or retry is outstanding.

        Returns:
            bool: True while the latest runtime choice lacks confirmed persistence.
        """
        with self._lock:
            return self._desired is not None or (
                self._writer is not None and self._writer.is_alive()
            )

    @property
    def pending_off(self) -> bool:
        """Report an unconfirmed latest OFF choice for controlled restart.

        Returns:
            bool: True while OFF is latest and lacks exact readback confirmation.
        """
        with self._lock:
            return self._enabled is False and self._desired is False

    def support_snapshot(self) -> str:
        """Report UTC intent, retry delay and actual preference-writer lifetime.

        Returns:
            str: Fixed safe diagnostic fields from cached facts. This does not
                open the sidecar, query the simulator or admit another writer.
        """
        with self._lock:
            enabled = self._enabled
            desired = self._desired
            writer_active = self._writer is not None and self._writer.is_alive()
            failed = desired is not None and self._reported_failure_for is desired
            pending_since = self._pending_since
            retry_at = self._next_retry
        if desired is None:
            state = 'settled'
        elif writer_active:
            state = 'writing'
        else:
            state = 'retry_wait' if failed else 'pending'
        fields = [
            f'runtime={"on" if enabled else "off"}',
            f'persistence={state}',
            f'writer={"active" if writer_active else "idle"}',
        ]
        if pending_since is not None:
            now = time.monotonic()
            fields.append(f'intent_age_seconds={max(0.0, now - pending_since):.1f}')
            if failed:
                fields.append('reason=write_unconfirmed')
                if not writer_active:
                    fields.append(f'retry_in_seconds={max(0.0, retry_at - now):.1f}')
        return 'UTC preference: ' + ' '.join(fields)

    def set_enabled(self, enabled: bool) -> bool:
        """Publish the runtime choice immediately and leave it ready to save.

        Args:
            enabled (bool): New UTC synchronization choice.
        Returns:
            bool: The immediately published runtime choice.
        """
        if type(enabled) is not bool:
            raise TypeError('UTC preference must be a boolean.')
        with self._lock:
            if self._enabled is enabled:
                return enabled
            self._enabled = enabled
            self._desired = enabled
            self._reported_failure_for = None
            self._next_retry = 0.0
            self._pending_since = time.monotonic()
            if enabled:
                self._clear_pending_off_marker()
            else:
                self._set_pending_off_marker()
        return enabled

    def reset(self) -> None:
        """Fence this runtime owner OFF and queue durable OFF confirmation.

        Returns:
            None: Earlier intent is invalidated and OFF becomes the latest choice.
        """
        self.set_enabled(False)

    def poll(self) -> None:
        """Admit a paced passive retry after a failed asynchronous save.

        Returns:
            None: Starts at most one due writer without waiting for disk I/O.
        """
        with self._lock:
            if self._desired is None or time.monotonic() < self._next_retry:
                return
            report_failure = self._start_writer_locked(self._desired)
        if report_failure:
            self._report()

    def _start_writer_locked(self, desired: bool) -> bool:
        """Start one daemon writer while holding the intent lock.

        Args:
            desired (bool): Exact pending choice if startup is refused.
        Returns:
            bool: Whether to emit the first observation of refused startup.
        """
        if self._writer is not None and self._writer.is_alive():
            return False
        self._writer_generation += 1
        generation = self._writer_generation
        entered = threading.Event()
        try:
            writer = threading.Thread(
                target=self._write_latest, args=(generation, entered),
                name='watcher-utc-preference', daemon=True,
            )
            self._writer = writer
            writer.start()
        except (OSError, RuntimeError):
            if self._writer is not None and (
                entered.is_set() or self._writer.is_alive()
            ):
                return False
            self._writer_generation += 1
            self._writer = None
            return self._defer_retry_locked(desired)
        return False

    def _defer_retry_locked(self, desired: bool) -> bool:
        """Pace a failed current write and suppress repeated diagnostics.

        Args:
            desired (bool): Current choice whose save could not be confirmed.
        Returns:
            bool: True when this choice has yet to report a save failure.
        """
        self._next_retry = time.monotonic() + UTC_PREFERENCE_RETRY_SECONDS
        if self._reported_failure_for is desired:
            return False
        self._reported_failure_for = desired
        return True

    def _write_latest(
        self, generation: int, entered: threading.Event,
    ) -> None:
        """Persist successive latest choices until the current intent is durable.

        Args:
            generation (int): Admission generation fencing delayed stale targets.
            entered (threading.Event): Signal that this thread entered its target.
        Returns:
            None: Clears pending intent only after exact readback succeeds.
        """
        entered.set()
        while True:
            with self._lock:
                if generation != self._writer_generation:
                    return
                desired = self._desired
            if desired is None:
                return
            try:
                _write_preference(self._root, desired)
            except (OSError, RuntimeError, ValueError):
                with self._lock:
                    if generation != self._writer_generation:
                        return
                    if self._desired is not desired:
                        continue
                    report_failure = self._defer_retry_locked(desired)
                if report_failure:
                    self._report()
                return
            with self._lock:
                if generation != self._writer_generation:
                    return
                if self._desired == desired:
                    self._desired = None
                    self._pending_since = None
                    if not desired:
                        self._clear_pending_off_marker()
                    return

    def _set_pending_off_marker(self) -> None:
        """Carry this workspace's unconfirmed OFF across controlled restart.

        Returns:
            None: The process environment contains only the workspace digest.
        """
        os.environ[UTC_PENDING_OFF_ENVIRONMENT_KEY] = self._profile_digest

    def _clear_pending_off_marker(self) -> None:
        """Clear only this workspace's matching restart safety marker.

        Returns:
            None: An unrelated workspace's marker remains untouched.
        """
        if os.environ.get(UTC_PENDING_OFF_ENVIRONMENT_KEY) == self._profile_digest:
            os.environ.pop(UTC_PENDING_OFF_ENVIRONMENT_KEY, None)

    def _report(self) -> None:
        """Send a fixed persistence diagnostic without exposing local paths.

        Returns:
            None: Emits a generic persistence warning when the sink permits it.
        """
        try:
            self._emit('warning', UTC_PREFERENCE_RETRY_MESSAGE)
        except Exception:
            pass
