# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Apply a verified uploader update in an independent user process.
# Responsibilities: Validate local update tickets, observe setup and restart.
# File: winapp/uploader/update_helper.py
# Repository: https://github.com/klusik/PHP_gallery
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Minimal independent update helper; never imports uploader configuration."""
import ctypes

from uploader.config import APP_PROFILE_NAME, load_ui_language
from uploader.localization import configure_language, gettext, gettext_noop
from ctypes import wintypes
from dataclasses import asdict, dataclass
from enum import Enum
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import threading
import time
import uuid
import queue
from typing import Callable, Literal, Protocol, TYPE_CHECKING

from uploader.self_update import _version
from uploader.qt_startup import public_executable
from uploader.models import JsonValue
from uploader.windows_file_identity import (
    FILE_ATTRIBUTE_REPARSE_POINT as UPDATE_REPARSE_POINT_ATTRIBUTE,
    WindowsDirectoryAnchor,
    reject_reparse_path,
)
from uploader.windows_game_processes import ProcessEntry, WindowsGameProcesses
from uploader.update_incidents import (
    read_setup_refusal,
    record_update_incident as persist_update_incident,
)

try:
    import winreg
except ImportError:
    winreg = None

if TYPE_CHECKING:
    from uploader.self_update import ReleaseAsset

# Loading the normal uploader imports this module for its update helpers.
# Keep Qt out of that parent process; only the independent UI helper imports it.
QTimer = None
QApplication = None
UpdateProgressDialog = None
if len(sys.argv) > 1 and sys.argv[1] == "--self-update-helper":
    try:
        from PySide6.QtCore import QTimer
        from PySide6.QtWidgets import QApplication
        from uploader.qt_update_progress import UpdateProgressDialog
    except ImportError:
        pass

# Purpose: Allow graceful application shutdown before installer setup starts.
# Type: float; Units: seconds; Scope: one helper installation.
# Consumers: perform_update. Rationale: preserve the existing 30-second wait.
SHUTDOWN_TIMEOUT_SECONDS = 30.0
# Purpose: Recheck the exact application process during graceful shutdown.
# Type: float; Units: seconds; Scope: shutdown observation.
# Consumers: perform_update. Rationale: 0.1 seconds retains responsive handoff.
SHUTDOWN_POLL_SECONDS = 0.1
# Purpose: Keep polling after native asynchronous termination is requested.
# Type: float. Units: seconds. Scope: one user-approved attempt.
# Consumers: wait_for_shutdown. Rationale: Offer a retry if Windows holds an
# issued termination longer than ordinary process cleanup.
FORCE_EXIT_CONFIRM_SECONDS = 5.0
# Purpose: Bound the uploader-to-helper proceed handshake before installation.
# Type: float; Units: seconds; Scope: one update session.
# Consumers: main worker. Rationale: preserve the existing 25-second handshake.
HANDSHAKE_TIMEOUT_SECONDS = 25.0
# Purpose: Keep an unresponsive helper from delaying graceful app shutdown.
# Type: float. Units: seconds. Scope: one staged update helper launch.
# Consumers: launch_helper. Rationale: retain the existing 20-second bound.
HELPER_READY_TIMEOUT_SECONDS = 20.0
# Purpose: Yield between proceed and cancel marker observations.
# Type: float; Units: seconds; Scope: one update session.
# Consumers: main worker. Rationale: 0.05 seconds avoids a spin loop.
HANDSHAKE_POLL_SECONDS = 0.05
# Read background progress at a modest Qt cadence.
# Type: int; Units: milliseconds; Scope: helper progress window.
# Consumers: main poll. Rationale: 100 ms keeps installation feedback responsive.
HELPER_POLL_MS = 100

# Purpose: Bound compatibility inspection of old updater sessions at startup.
# Type: int. Units: session directories. Scope: one old-client continuation.
# Consumers: find_legacy_update_ticket. Rationale: 128 exceeds ordinary retained
# updater history without allowing an unbounded startup directory scan.
LEGACY_UPDATE_SESSION_LIMIT = 128
# Purpose: Preserve the old fixed-size local update-ticket metadata bound.
# Type: int; Units: bytes; Scope: one update-ticket read.
# Consumers: load_ticket. Rationale: tickets contain only fixed identity fields.
UPDATE_TICKET_MAX_BYTES = 4096
# Purpose: Reject legacy update marker files beyond the exact sentinel byte.
# Type: int; Units: bytes; Scope: one legacy ready/proceed marker read.
# Consumers: _legacy_marker_is_fresh. Rationale: old helpers write one byte.
LEGACY_UPDATE_MARKER_MAX_BYTES = 1
# Purpose: Bound a staged helper runtime and installed recovery fingerprint.
# Type: int. Units: bytes. Scope: executable, _internal and license runtime trees.
# Consumers: stage_update_helper_runtime, _installed_runtime_fingerprint.
# Rationale: 1 GiB accommodates the complete shipped runtime with build room.
UPDATE_RUNTIME_PROOF_MAX_BYTES = 1024 * 1024 * 1024
# Purpose: Bound runtime directory enumeration before staging or recovery.
# Type: int. Units: filesystem entries. Scope: one installed runtime tree.
# Consumers: stage_update_helper_runtime, _installed_runtime_fingerprint.
# Rationale: 4096 covers the shipped PyInstaller runtime and notices.
UPDATE_RUNTIME_PROOF_MAX_ENTRIES = 4096
# Purpose: Stream runtime proof without retaining large DLLs in memory.
# Type: int. Units: bytes. Scope: one runtime digest read.
# Consumers: _installed_runtime_fingerprint. Rationale: 1 MiB matches setup digest I/O.
UPDATE_RUNTIME_PROOF_CHUNK_BYTES = 1024 * 1024
# Purpose: Name PyInstaller's relocatable onedir dependency tree.
# Type: str. Units: sibling directory name. Scope: the common installed app.
# Consumers: staging, cleanup and failure recovery. Rationale: match PyInstaller layout.
PYINSTALLER_INTERNAL_DIRECTORY = "_internal"
# Purpose: Include app-local legal notices in the relocated helper copy.
# Type: tuple[str, ...]. Units: sibling directory names. Scope: staged runtimes.
# Consumers: stage_update_helper_runtime, _installed_runtime_fingerprint.
# Rationale: preserve the complete canonical installation layout.
UPDATE_RUNTIME_SIBLING_DIRECTORIES = (PYINSTALLER_INTERNAL_DIRECTORY, "licenses")


@dataclass(frozen=True)
class UpdateTicket:
    """Locally generated update identity and bounded, session-owned paths."""
    session_id: str
    target_version: str
    expected_sha256: str
    expected_size: int
    installer_path: str
    installed_executable: str
    schema: int = 1
    resume_capture: bool = True


Progress = Callable[[tuple[int, int] | None], None]


class ShutdownState(str, Enum):
    """Represent verified liveness, graceful teardown, exit or missing evidence."""

    RUNNING = 'RUNNING'
    EXITING = 'EXITING'
    EXITED = 'EXITED'
    UNKNOWN = 'UNKNOWN'


@dataclass(frozen=True)
class ShutdownStatus:
    """Project one immutable shutdown state and its currently admitted action."""

    state: ShutdownState
    force_available: bool = False
    forcing: bool = False
    force_failed: bool = False


# Load native Windows libraries only from System32, never the helper extraction directory.
LOAD_LIBRARY_SEARCH_SYSTEM32 = 0x00000800
# Purpose: Take a bounded fresh snapshot after a candidate PID vanishes at OpenProcess.
# Type: int. Units: complete snapshots. Scope: one target-running probe.
# Consumers: WindowsBackend.target_running. Rationale: One retry resolves an ordinary
# snapshot race; a repeated unresolved PID remains fail-closed.
PROCESS_SNAPSHOT_RACE_RETRIES = 2
# Purpose: Query executable identity and wait for exact process termination.
# Type: int. Units: process access mask. Scope: one enumerated uploader PID.
# Consumers: WindowsBackend.target_running. Rationale: These are the minimum
# documented rights for image-path query and zero-time termination observation.
PROCESS_QUERY_LIMITED_INFORMATION = 0x00001000
SYNCHRONIZE_ACCESS = 0x00100000
# Purpose: Terminate an exact process object after user consent and identity checks.
# Type: int. Units: process access bit. Scope: shutdown process handles.
# Consumers: WindowsBackend. Rationale: Win32 requires PROCESS_TERMINATE (0x1).
PROCESS_TERMINATE = 0x00000001
# Purpose: Distinguish an intentional updater termination from graceful completion.
# Type: int. Units: unsigned process exit code. Scope: Force Quit targets.
# Consumers: WindowsBackend._terminate_process. Rationale: Win32 ERROR_CANCELLED
# describes an interruption. Only the signaled lifetime gates Setup.
FORCE_QUIT_EXIT_CODE = 1223
# Purpose: Name documented process snapshot, wait, and enumeration outcomes.
# Type: int. Units: Win32 flags/status/error codes. Scope: target process probing.
# Consumers: WindowsBackend.target_running. Rationale: Distinguish an ended handle,
# a live handle, timeout, and normal Tool Help enumeration completion.
TH32CS_SNAPPROCESS = 0x00000002
WAIT_OBJECT_0 = 0x00000000
WAIT_TIMEOUT = 0x00000102
WAIT_FAILED = 0xFFFFFFFF
ERROR_NO_MORE_FILES = 18
ERROR_INVALID_PARAMETER = 87
ERROR_ACCESS_DENIED = 5
# Purpose: Recognize Windows cancelling the setup elevation request.
# Type: int. Units: Win32 error code. Scope: ShellExecuteExW failure.
# Consumers: WindowsBackend.install. Rationale: ERROR_CANCELLED (1223) retains
# the distinct operator cancellation outcome for the guarded restart.
ERROR_CANCELLED = 1223
# Purpose: Wait on the actual elevated installer process.
# Type: int. Units: Win32 ShellExecute flag. Scope: one setup launch.
# Consumers: WindowsBackend.install. Rationale: 0x40 requests the process handle.
SEE_MASK_NOCLOSEPROCESS = 0x00000040
# Purpose: Route ordinary Shell launch errors to the update helper's feedback.
# Type: int. Units: Win32 ShellExecute flag. Scope: one setup launch.
# Consumers: WindowsBackend.install. Rationale: 0x400 avoids a separate Shell
# error dialog holding the handoff open. Windows still owns security prompts.
SEE_MASK_FLAG_NO_UI = 0x00000400


class Backend(Protocol):
    """Injectable privilege and process boundary for deterministic tests."""
    def target_running(self, executable: str) -> bool:
        """Check whether the exact installed executable is still running.

        Args:
            executable (str): Verified registered launcher path.
        Returns:
            bool: Whether a process for this exact installation remains active.
        """
        ...

    def force_quit(self, executable: str) -> None:
        """Request termination of the exact verified process objects.

        Args:
            executable (str): Verified registered launcher path.
        Returns:
            None: Issued native requests still require confirmed process exit.
        Raises:
            OSError: One or more targets could not be safely terminated.
        """
        ...

    def install(self, ticket: UpdateTicket, progress: Progress) -> int:
        """Run elevated setup and return its actual process result.

        Args:
            ticket (UpdateTicket): Validated installer and install identity.
            progress (Progress): Callback receiving numeric phase/percent data,
                or ``None`` when advisory status is unavailable.
        Returns:
            int: Actual setup process exit code.
        """
        ...

    def version(self, executable: str) -> str:
        """Read the installed executable's PE version resource.

        Args:
            executable (str): Installed application executable path.
        Returns:
            str: Canonical major.minor.patch version string.
        """
        ...

    def restart(self, executable: str, *, update_session: str) -> None:
        """Start the original user's app with its exact update checkpoint nonce.

        Args:
            executable (str): Verified installed application path.
            update_session (str): Non-secret helper session identifier.

        Returns:
            None: Starts only the verified installation under the original user.
        """
        ...


class SetupLaunchError(OSError):
    """Identify a ShellExecute refusal that proves setup never started."""


UpdateProbeReason = Literal[
    'shutdown_snapshot_failed', 'shutdown_enumeration_failed',
    'shutdown_open_process_failed', 'shutdown_wait_failed',
    'shutdown_path_query_failed', 'shutdown_pid_unverified',
    'force_identity_unverified', 'force_terminate_failed',
]


class UpdateProcessProbeError(OSError):
    """Carry a fixed process-probe stage and native code without raw context."""

    def __init__(
        self, reason: UpdateProbeReason, message: str, winerror: int | None,
    ) -> None:
        """Initialize an updater refusal with safe native evidence.

        Args:
            reason (UpdateProbeReason): Fixed native probe stage identifier.
            message (str): Operator-safe exception text.
            winerror (int | None): Native Windows error or wait status if known.
        Returns:
            None: Records the stage and native result on the exception.
        """
        super().__init__(message)
        self.probe_reason = reason
        self.winerror = winerror


def _process_has_exited(wait_for_handle: Callable[[int, int], int], handle: int) -> bool:
    """Read exact process-handle termination without waiting.

    Args:
        wait_for_handle (Callable[[int, int], int]): Native process wait taking
            an open handle and time in milliseconds and returning a wait code.
        handle (int): Queryable, synchronizable handle for one enumerated PID.
    Returns:
        bool: True only when this exact process handle is signaled.
    Raises:
        UpdateProcessProbeError: The native wait returned no safe live/exited state.
    """
    result = wait_for_handle(handle, 0)
    if result == WAIT_OBJECT_0:
        return True
    if result == WAIT_TIMEOUT:
        return False
    error = ctypes.get_last_error() if result == WAIT_FAILED else result
    raise UpdateProcessProbeError(
        'shutdown_wait_failed',
        'Cannot verify uploader process lifetime.', error,
    )


def updates_root() -> Path:
    """Return the current user's fixed helper storage owner.

    Returns:
        Path: Per-user updater directory beneath ``LOCALAPPDATA``.
    Raises:
        KeyError: ``LOCALAPPDATA`` is unavailable in the process environment.
    """
    return Path(os.environ["LOCALAPPDATA"]) / "PHPGalleryUploader" / "updates"


def installed_identity(executable_path: Path | None = None) -> Path:
    """Require the frozen executable to match this product's HKLM installation.

    Args:
        executable_path (Path | None): Candidate executable or the current
            process executable when omitted.

    Returns:
        Path: Confirmed installed executable path under the registered root.

    Raises:
        RuntimeError: The installed executable or registry cannot be verified.
    """
    if sys.platform != "win32" or winreg is None or not getattr(sys, "frozen", False):
        raise RuntimeError("Self-update requires the installed Windows application")
    candidate = executable_path or public_executable()
    reject_reparse_path(candidate)
    executable = candidate.resolve()
    if executable.name != "PHPGalleryUploader.exe":
        raise RuntimeError("Self-update requires the registered installed executable")
    key_name = (r"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall"
                "\\{E7CEB8DB-A422-44D2-8114-FAEFA25E62DC}_is1")
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, key_name, 0,
                            winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as key:
            directory, kind = winreg.QueryValueEx(key, "InstallLocation")
        if kind not in (winreg.REG_SZ, winreg.REG_EXPAND_SZ) or not isinstance(directory, str):
            raise RuntimeError("Invalid registered install location")
        candidate = Path(os.path.expandvars(directory)) / "PHPGalleryUploader.exe"
        reject_reparse_path(candidate)
        registered = candidate.resolve()
        if os.path.normcase(str(registered)) != os.path.normcase(str(executable)):
            raise RuntimeError("This executable is not the registered installation")
    except OSError as exc:
        raise RuntimeError("Registered uploader installation was not found") from exc
    return executable


def launch_update(installer_path: Path, asset: "ReleaseAsset") -> subprocess.Popen:
    """Stage an idle Qt update and confirm helper readiness before UI shutdown.

    Args:
        installer_path (Path): Verified downloaded installer to hand to setup.
        asset (ReleaseAsset): Verified release identity for the installer.

    Returns:
        subprocess.Popen: Ready helper process for the idle update handoff.

    Raises:
        OSError: Staging, writing the ticket or starting the helper failed.
        RuntimeError: Installed identity or helper readiness could not be verified.
        ValueError: The installer or staged ticket failed validation.
    """
    executable = installed_identity()
    ticket_path = prepare_helper(installer_path, asset.version, asset.sha256, asset.size, executable)
    bind_capture_resume(ticket_path, False)
    return launch_helper(ticket_path)


def validate_ticket(ticket: UpdateTicket, ticket_path: Path) -> UpdateTicket:
    """Reject malformed tickets and paths escaping their private session.

    Args:
        ticket (UpdateTicket): Parsed local installer identity and resume policy.
        ticket_path (Path): Exact ticket.json beneath its fixed update session.

    Returns:
        UpdateTicket: Same validated ticket, including explicit capture intent.

    Raises:
        ValueError: Ticket fields, paths or installation identity are invalid.
    """
    if any(type(value) is not str for value in (ticket.session_id, ticket.target_version, ticket.expected_sha256,
                                               ticket.installer_path, ticket.installed_executable)):
        raise ValueError("Invalid ticket field types")
    if type(ticket.schema) is not int or ticket.schema != 1:
        raise ValueError("Unsupported update ticket schema")
    if type(ticket.resume_capture) is not bool:
        raise ValueError('Invalid capture continuation policy')
    reject_reparse_path(ticket_path)
    reject_reparse_path(Path(ticket.installer_path))
    reject_reparse_path(Path(ticket.installed_executable))
    if not re.fullmatch(r"[0-9a-f]{32}", ticket.session_id):
        raise ValueError("Invalid update session")
    session = updates_root().resolve() / ticket.session_id
    if ticket_path.resolve() != session / "ticket.json":
        raise ValueError("Invalid ticket location")
    if Path(ticket.installer_path).resolve() != session / "setup.exe":
        raise ValueError("Invalid installer location")
    executable = Path(ticket.installed_executable)
    if not executable.is_absolute() or executable.name != "PHPGalleryUploader.exe" or session.is_relative_to(executable.parent.resolve()):
        raise ValueError("Invalid installed application location")
    if not re.fullmatch(r"\d+\.\d+\.\d+", ticket.target_version) or not re.fullmatch(r"[0-9a-f]{64}", ticket.expected_sha256):
        raise ValueError("Invalid update identity")
    if type(ticket.expected_size) is not int or not 0 < ticket.expected_size <= 1024 * 1024 * 1024:
        raise ValueError("Invalid installer size")
    return ticket


def load_ticket(path: Path) -> UpdateTicket:
    """Read one stable, strictly shaped local ticket without following links.

    Args:
        path (Path): Private update session's ticket document.

    Returns:
        UpdateTicket: Exact validated seven-field local installer identity.

    Raises:
        ValueError: The document is malformed, redirected, replaced or oversized.
        OSError: The ticket cannot be safely opened or inspected.
    """
    reject_reparse_path(path)
    before = path.lstat()
    if (not stat.S_ISREG(before.st_mode) or before.st_nlink != 1
            or path.is_symlink()
            or (getattr(before, "st_file_attributes", 0)
                & UPDATE_REPARSE_POINT_ATTRIBUTE)):
        raise ValueError("Invalid ticket file identity")
    with path.open("rb") as source:
        opened = os.fstat(source.fileno())
        if not os.path.samestat(before, opened):
            raise ValueError("Ticket changed before it was read")
        data = source.read(UPDATE_TICKET_MAX_BYTES + 1)
        after_open = os.fstat(source.fileno())
    after = path.lstat()
    if (len(data) > UPDATE_TICKET_MAX_BYTES
            or len(data) != after_open.st_size
            or not os.path.samestat(opened, after_open)
            or not os.path.samestat(after_open, after)
            or before.st_size != after.st_size
            or before.st_mtime_ns != after.st_mtime_ns
            or after.st_nlink != 1 or not stat.S_ISREG(after.st_mode)
            or (getattr(after, "st_file_attributes", 0)
                & UPDATE_REPARSE_POINT_ATTRIBUTE)):
        raise ValueError("Ticket changed while being read")
    raw = json.loads(
        data.decode("utf-8"),
        object_pairs_hook=_strict_ticket_object,
        parse_constant=_reject_ticket_constant,
    )
    required = {"session_id", "target_version", "expected_sha256", "expected_size",
                "installer_path", "installed_executable", "schema"}
    if (not isinstance(raw, dict)
            or set(raw) not in (required, required | {'resume_capture'})):
        raise ValueError("Invalid ticket fields")
    return validate_ticket(UpdateTicket(**raw), path)


def bind_capture_resume(ticket_path: Path, resume_capture: bool) -> None:
    """Bind active-versus-idle restart intent before the helper is launched.

    Args:
        ticket_path (Path): Validated private helper ticket owned by this handoff.
        resume_capture (bool): True only for an exact prepared Watcher continuation.

    Returns:
        None: Durably publishes the selected policy without modifying any checkpoint.

    Raises:
        ValueError: The ticket changed or the policy is not a boolean.
        OSError: Durable ticket publication fails.
    """
    ticket = load_ticket(ticket_path)
    values = asdict(ticket)
    values['resume_capture'] = resume_capture
    validate_ticket(UpdateTicket(**values), ticket_path)
    temporary = ticket_path.with_name('ticket-' + uuid.uuid4().hex + '.tmp')
    try:
        with temporary.open('x', encoding='utf-8') as handle:
            json.dump(values, handle)
            handle.flush()
            os.fsync(handle.fileno())
        if load_ticket(ticket_path) != ticket:
            raise ValueError('Update ticket changed during policy binding.')
        os.replace(temporary, ticket_path)
        if asdict(load_ticket(ticket_path)) != values:
            raise ValueError('Update restart policy was not confirmed.')
    finally:
        temporary.unlink(missing_ok=True)


def _strict_ticket_object(pairs: list[tuple[str, JsonValue]]) -> dict[str, JsonValue]:
    """Reject duplicate JSON fields in the fixed updater ticket format.

    Args:
        pairs (list[tuple[str, JsonValue]]): Ordered key/value pairs from the
            standard JSON decoder.

    Returns:
        dict[str, JsonValue]: Unique-key mapping accepted by the ticket schema.

    Raises:
        ValueError: A key appears more than once in the same object.
    """
    result: dict[str, JsonValue] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("Duplicate update ticket field")
        result[key] = value
    return result


def _reject_ticket_constant(value: str) -> None:
    """Reject non-standard JSON NaN and infinity values in updater tickets.

    Args:
        value (str): Non-finite token passed by the JSON decoder.

    Returns:
        None: This callback always raises instead of returning a value.

    Raises:
        ValueError: The token is not valid JSON.
    """
    raise ValueError("Invalid update ticket number")


def _legacy_marker_is_fresh(
    session: Path, name: str, ticket_mtime: float, now: float,
    maximum_age: float,
) -> bool:
    """Verify one old-helper sentinel's content, age and file identity.

    Args:
        session (Path): Exact private old-helper session directory.
        name (str): Fixed ``ready`` or ``proceed`` marker filename.
        ticket_mtime (float): Validated old ticket modification time.
        now (float): One captured current Unix time for this candidate.
        maximum_age (float): Maximum marker age admitted by the continuation.

    Returns:
        bool: True only for a fresh, exact one-byte marker owned by this session.
    """
    if name not in ("ready", "proceed"):
        return False
    marker = session / name
    try:
        reject_reparse_path(marker)
        before = marker.lstat()
        if (not stat.S_ISREG(before.st_mode) or before.st_nlink != 1
                or marker.is_symlink()
                or (getattr(before, "st_file_attributes", 0)
                    & UPDATE_REPARSE_POINT_ATTRIBUTE)
                or before.st_mtime < ticket_mtime
                or not 0.0 <= now - before.st_mtime <= maximum_age):
            return False
        with marker.open("rb") as source:
            opened = os.fstat(source.fileno())
            if not os.path.samestat(before, opened):
                return False
            value = source.read(LEGACY_UPDATE_MARKER_MAX_BYTES + 1)
            after_open = os.fstat(source.fileno())
        after = marker.lstat()
        return (
            value == b"1"
            and len(value) == before.st_size
            and before.st_mtime_ns == after.st_mtime_ns
            and os.path.samestat(opened, after_open)
            and os.path.samestat(after_open, after)
            and before.st_size == after.st_size
            and after.st_nlink == 1 and stat.S_ISREG(after.st_mode)
            and not (getattr(after, "st_file_attributes", 0)
                     & UPDATE_REPARSE_POINT_ATTRIBUTE)
        )
    except (OSError, ValueError):
        return False


def find_legacy_update_ticket(
    current_version: str, previous_version: str, maximum_age: float,
) -> UpdateTicket | None:
    """Recognize one verified old-helper update without assuming it succeeded.

    Old helpers restart without a nonce. This read-only compatibility path
    requires an actual installed version transition, the exact registered
    executable, fresh ready/proceed markers and all original verified installer
    bytes. A completed marker alone is insufficient because failures write it
    too. The flight owner separately verifies active, unambiguous saved work.

    Args:
        current_version (str): Running application's canonical version.
        previous_version (str): Installed version captured from old updater state.
        maximum_age (float): Maximum permitted ticket age in seconds, supplied
            by the flight continuation lifetime policy.

    Returns:
        UpdateTicket | None: One exact validated handoff, or None when absent,
            ambiguous, expired, unsupported or not running installed Windows.
    """

    try:
        if (_version(previous_version) >= _version(current_version)
                or not 0.0 < maximum_age < float('inf')):
            return None
        executable = installed_identity()
        if WindowsBackend().version(str(executable)) != current_version:
            return None
        root = updates_root()
        reject_reparse_path(root)
        matches: list[UpdateTicket] = []
        for index, session in enumerate(root.iterdir()):
            if index >= LEGACY_UPDATE_SESSION_LIMIT:
                return None
            if re.fullmatch(r'[0-9a-f]{32}', session.name) is None:
                continue
            path = session / 'ticket.json'
            reject_reparse_path(path)
            if not path.is_file():
                continue
            ticket_info = path.lstat()
            if (not stat.S_ISREG(ticket_info.st_mode)
                    or ticket_info.st_nlink != 1
                    or path.is_symlink()
                    or (getattr(ticket_info, "st_file_attributes", 0)
                        & UPDATE_REPARSE_POINT_ATTRIBUTE)):
                continue
            now = time.time()
            age = now - ticket_info.st_mtime
            if not 0.0 <= age <= maximum_age:
                continue
            ticket = load_ticket(path)
            if (ticket.target_version != current_version
                    or os.path.normcase(ticket.installed_executable)
                    != os.path.normcase(str(executable))):
                continue
            if not all(
                _legacy_marker_is_fresh(
                    session, name, ticket_info.st_mtime, now, maximum_age,
                )
                for name in ("ready", "proceed")
            ):
                continue
            verify_ticket_installer(ticket)
            matches.append(ticket)
        return matches[0] if len(matches) == 1 else None
    except (OSError, ValueError, RuntimeError):
        return None


def verify_ticket_installer(ticket: UpdateTicket) -> None:
    """Rehash installer bytes immediately before execution.

    Args:
        ticket (UpdateTicket): Validated ticket containing installer path,
            expected size and expected SHA256.
    Returns:
        None: The exact installer contents match the ticket identity.
    Raises:
        ValueError: Size or digest differs from the ticket.
        OSError: The installer cannot be inspected or read.
    """
    path = Path(ticket.installer_path)
    reject_reparse_path(path)
    before = path.lstat()
    if (not stat.S_ISREG(before.st_mode) or before.st_nlink != 1
            or before.st_size != ticket.expected_size):
        raise ValueError("Installer identity or size changed")
    digest = hashlib.sha256()
    counted = 0
    with path.open("rb") as source:
        if not os.path.samestat(before, os.fstat(source.fileno())):
            raise ValueError("Installer changed before verification")
        for chunk in iter(lambda: source.read(1024 * 1024), b""):
            digest.update(chunk)
            counted += len(chunk)
            if counted > ticket.expected_size:
                raise ValueError("Installer size changed")
    reject_reparse_path(path)
    after = path.lstat()
    if (not os.path.samestat(before, after) or before.st_mtime_ns != after.st_mtime_ns
            or before.st_size != after.st_size or after.st_nlink != 1):
        raise ValueError("Installer changed during verification")
    if counted != ticket.expected_size or digest.hexdigest() != ticket.expected_sha256:
        raise ValueError("Installer verification failed")


def _remove_staged_runtime_entry(path: Path) -> None:
    """Remove one bounded helper-owned file or directory without following links.

    Args:
        path (Path): Exact helper runtime entry beneath a completed session.
    Returns:
        None: Removes only regular files and ordinary directories.
    Raises:
        OSError: The entry cannot be safely removed or exceeds the cleanup bound.
        ValueError: A redirected, linked or special entry is encountered.
    """
    if not path.exists() and not path.is_symlink():
        return
    pending: list[tuple[Path, bool]] = [(path, False)]
    entries = 0
    while pending:
        current, visited = pending.pop()
        reject_reparse_path(current)
        info = current.lstat()
        if visited:
            current.rmdir()
            continue
        entries += 1
        if entries > UPDATE_RUNTIME_PROOF_MAX_ENTRIES:
            raise OSError("Staged helper cleanup exceeds its entry limit.")
        if stat.S_ISDIR(info.st_mode):
            children = sorted(current.iterdir(), reverse=True)
            if entries + len(pending) + len(children) > UPDATE_RUNTIME_PROOF_MAX_ENTRIES:
                raise OSError("Staged helper cleanup exceeds its entry limit.")
            pending.append((current, True))
            pending.extend((child, False) for child in children)
            continue
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
            raise ValueError("Staged helper cleanup refused a non-owned file.")
        current.unlink()


def _cleanup_staged_helper_runtime(helper: Path) -> None:
    """Remove only the known copied helper executable and runtime siblings.

    Args:
        helper (Path): Exact staged ``helper.exe`` in its owned session.
    Returns:
        None: Removes the executable, _internal tree and optional licenses tree.
    Raises:
        OSError: Windows cannot remove a copied runtime file still in use.
        ValueError: A staged entry was redirected or is not an ordinary file.
    """
    for name in (helper.name, *UPDATE_RUNTIME_SIBLING_DIRECTORIES):
        _remove_staged_runtime_entry(helper.parent / name)


def stage_update_helper_runtime(
    installed_exe: Path, helper: Path, *, allow_legacy_onefile: bool = False,
) -> dict[str, int]:
    """Copy an installed PyInstaller runtime into one private helper session.

    The normal onedir layout copies the executable, its adjacent ``_internal``
    tree, and optional app-local licenses. The onefile exception is solely for
    the explicitly pinned historical 1.7.1 public installer qualification.
    Copies are independent files; no installed runtime file is linked or moved.

    Args:
        installed_exe (Path): Exact installed or staged canonical launcher.
        helper (Path): New session path named ``helper.exe``.
        allow_legacy_onefile (bool): Permit a missing ``_internal`` for the
            verified historical onefile source only.
    Returns:
        dict[str, int]: Copied byte count, entry count and monotonic duration.
    Raises:
        OSError: Copying is unavailable or any byte/entry bound is exceeded.
        ValueError: A source or destination is redirected, linked or special.
        RuntimeError: The canonical onedir runtime is incomplete or occupied.
    """
    source = Path(installed_exe)
    target = Path(helper)
    if (type(allow_legacy_onefile) is not bool
            or target.name != "helper.exe"
            or not target.parent.is_dir()):
        raise ValueError("Helper runtime paths or compatibility mode are invalid.")
    started_at = time.monotonic()
    reject_reparse_path(source)
    reject_reparse_path(target.parent)
    try:
        if target.parent.resolve().is_relative_to(source.parent.resolve()):
            raise ValueError("Helper runtime destination cannot be inside the installed runtime.")
    except OSError as error:
        raise ValueError("Helper runtime roots cannot be resolved safely.") from error
    source_info = source.lstat()
    if (source.name != "PHPGalleryUploader.exe"
            or not stat.S_ISREG(source_info.st_mode) or source_info.st_nlink != 1
            or getattr(source_info, "st_file_attributes", 0)
            & UPDATE_REPARSE_POINT_ATTRIBUTE):
        raise ValueError("Installed launcher is not an ordinary owned file.")
    internal = source.parent / PYINSTALLER_INTERNAL_DIRECTORY
    internal_present = internal.exists() or internal.is_symlink()
    if not internal_present and not allow_legacy_onefile:
        raise RuntimeError("Installed onedir runtime is missing _internal.")
    if internal_present and not internal.is_dir():
        raise ValueError("Installed _internal runtime is not an ordinary directory.")
    sources = [(source, target)]
    if internal_present:
        sources.append((internal, target.parent / PYINSTALLER_INTERNAL_DIRECTORY))
    license_source = source.parent / "licenses"
    if license_source.exists() or license_source.is_symlink():
        if not license_source.is_dir():
            raise ValueError("Installed licenses runtime is not an ordinary directory.")
        sources.append((license_source, target.parent / "licenses"))
    destinations = (
        target,
        target.parent / PYINSTALLER_INTERNAL_DIRECTORY,
        target.parent / "licenses",
    )
    if any(destination.exists() or destination.is_symlink() for destination in destinations):
        raise RuntimeError("Helper runtime destination is already occupied.")

    copied_bytes = 0
    copied_entries = 0
    directory_snapshots: dict[Path, os.stat_result] = {}
    try:
        for source_root, destination_root in sources:
            pending = [(source_root, destination_root)]
            while pending:
                current_source, current_destination = pending.pop()
                reject_reparse_path(current_source)
                info = current_source.lstat()
                copied_entries += 1
                if copied_entries > UPDATE_RUNTIME_PROOF_MAX_ENTRIES:
                    raise OSError("Helper runtime exceeds its entry limit.")
                if stat.S_ISDIR(info.st_mode):
                    if (getattr(info, "st_file_attributes", 0)
                            & UPDATE_REPARSE_POINT_ATTRIBUTE):
                        raise ValueError("Helper runtime contains a redirected directory.")
                    directory_snapshots[current_source] = info
                    current_destination.mkdir()
                    children = sorted(current_source.iterdir(), reverse=True)
                    if (copied_entries + len(pending) + len(children)
                            > UPDATE_RUNTIME_PROOF_MAX_ENTRIES):
                        raise OSError("Helper runtime exceeds its entry limit.")
                    pending.extend(
                        (child, current_destination / child.name)
                        for child in children
                    )
                    continue
                if (not stat.S_ISREG(info.st_mode) or info.st_nlink != 1
                        or getattr(info, "st_file_attributes", 0)
                        & UPDATE_REPARSE_POINT_ATTRIBUTE):
                    raise ValueError("Helper runtime contains a linked or special file.")
                if info.st_size > UPDATE_RUNTIME_PROOF_MAX_BYTES - copied_bytes:
                    raise OSError("Helper runtime exceeds its byte limit.")
                current_destination.parent.mkdir(parents=True, exist_ok=True)
                reject_reparse_path(current_destination.parent)
                digest = hashlib.sha256()
                counted = 0
                with current_source.open("rb") as reader:
                    opened = os.fstat(reader.fileno())
                    if not os.path.samestat(info, opened):
                        raise ValueError("Helper runtime source changed before copy.")
                    with current_destination.open("xb") as writer:
                        for chunk in iter(
                            lambda: reader.read(UPDATE_RUNTIME_PROOF_CHUNK_BYTES), b"",
                        ):
                            counted += len(chunk)
                            copied_bytes += len(chunk)
                            if (counted > info.st_size
                                    or copied_bytes > UPDATE_RUNTIME_PROOF_MAX_BYTES):
                                raise OSError("Helper runtime exceeds its byte limit.")
                            digest.update(chunk)
                            writer.write(chunk)
                    opened_after = os.fstat(reader.fileno())
                latest = current_source.lstat()
                if (counted != info.st_size or opened_after.st_size != info.st_size
                        or opened_after.st_mtime_ns != info.st_mtime_ns
                        or not os.path.samestat(info, latest)):
                    raise ValueError("Helper runtime source changed during copy.")
                copied_info = current_destination.lstat()
                if (not stat.S_ISREG(copied_info.st_mode)
                        or copied_info.st_nlink != 1
                        or copied_info.st_size != info.st_size):
                    raise ValueError("Staged helper file identity is invalid.")
                copied_digest = hashlib.sha256()
                with current_destination.open("rb") as staged:
                    for chunk in iter(
                        lambda: staged.read(UPDATE_RUNTIME_PROOF_CHUNK_BYTES), b"",
                    ):
                        copied_digest.update(chunk)
                if copied_digest.digest() != digest.digest():
                    raise OSError("Staged helper file did not preserve source bytes.")
        for directory, before in directory_snapshots.items():
            after = directory.lstat()
            if (not os.path.samestat(before, after)
                    or before.st_mtime_ns != after.st_mtime_ns):
                raise ValueError("Helper runtime directory changed during copy.")
    except BaseException:
        try:
            _cleanup_staged_helper_runtime(target)
        except (OSError, ValueError):
            pass
        raise
    return {
        "runtime_bytes": copied_bytes,
        "runtime_entries": copied_entries,
        "duration_ms": max(0, int((time.monotonic() - started_at) * 1000)),
    }


def prepare_helper(installer_path: Path, target_version: str, expected_sha256: str,
                   expected_size: int, installed_executable: Path | None = None) -> Path:
    """Copy the verified setup and stable launcher to the private helper session.

    Args:
        installer_path (Path): Current verified download.
        target_version (str): Exact published next WinApp version.
        expected_sha256 (str): Published lowercase installer digest.
        expected_size (int): Published installer length in bytes.
        installed_executable (Path | None): Verified stable launcher when supplied.
    Returns:
        Path: Prepared ticket outside both installed desktop runtimes.
    """
    if not getattr(sys, "frozen", False):
        raise RuntimeError("Self-update requires the installed standalone application")
    executable = installed_identity(installed_executable)
    clean_completed_sessions()
    session_id = uuid.uuid4().hex
    session = updates_root() / session_id
    session.mkdir(parents=True, exist_ok=False)
    ticket = UpdateTicket(session_id, target_version, expected_sha256, expected_size,
                          str((session / "setup.exe").resolve()), str(executable))
    path = session / "ticket.json"
    try:
        validate_ticket(ticket, path)
        shutil.copyfile(installer_path, ticket.installer_path)
        verify_ticket_installer(ticket)
        stage_update_helper_runtime(executable, session / "helper.exe")
        path.write_text(json.dumps(asdict(ticket)), encoding="utf-8")
    except Exception:
        (session / "completed").write_text("1", encoding="ascii")
        clean_completed_sessions()
        raise
    return path


def clean_completed_sessions() -> None:
    """Remove only known files in explicitly completed updater-owned sessions.

    Returns:
        None: Removes owned unlocked sessions. Active or unknown entries remain.
    """
    root = updates_root()
    reject_reparse_path(root)
    if not root.exists():
        return
    for session in root.iterdir():
        if not re.fullmatch(r"[0-9a-f]{32}", session.name) or session.is_symlink():
            continue
        try:
            reject_reparse_path(session)
            if not (session / "completed").is_file():
                continue
            for name in ("setup.exe", "setup.log", "ready", "proceed", "cancel", "ticket.json"):
                candidate = session / name
                reject_reparse_path(candidate)
                candidate.unlink(missing_ok=True)
            _cleanup_staged_helper_runtime(session / "helper.exe")
            completed = session / "completed"
            reject_reparse_path(completed)
            completed.unlink(missing_ok=True)
            session.rmdir()
        except (OSError, ValueError):
            # A still-running copied helper is locked on Windows; a later
            # preparation can retry without touching its active session.
            continue


def launch_helper(
    ticket_path: Path, timeout: float = HELPER_READY_TIMEOUT_SECONDS,
) -> subprocess.Popen[bytes]:
    """Wait for helper readiness before the uploader begins graceful shutdown.

    Args:
        ticket_path (Path): Exact validation ticket under a private helper session.
        timeout (float): Seconds the uploader can wait for the ready marker.
    Returns:
        subprocess.Popen[bytes]: The running update helper admitted to proceed.
    Raises:
        RuntimeError: The helper timed out or exited without publishing readiness.
        OSError: Process startup or session marker publication failed.
    """
    environment = os.environ.copy()
    environment["PYINSTALLER_RESET_ENVIRONMENT"] = "1"
    process = subprocess.Popen(
        [str(ticket_path.parent / "helper.exe"), "--self-update-helper", str(ticket_path)],
        env=environment,
    )
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if (ticket_path.parent / "ready").is_file():
            (ticket_path.parent / "proceed").write_text("1", encoding="ascii")
            return process
        if process.poll() is not None:
            break
        time.sleep(HANDSHAKE_POLL_SECONDS)
    (ticket_path.parent / "cancel").write_text("1", encoding="ascii")
    # The helper waits for proceed before it can launch setup. A timeout cannot
    # leave an autonomous installation pending after the uploader resumes.
    raise RuntimeError("Update helper did not become ready; uploader remains open")


def installer_arguments(ticket: UpdateTicket) -> list[str]:
    """Supply locally derived Inno switches and the exact installation path.

    Args:
        ticket (UpdateTicket): Validated install path and session identity.
    Returns:
        list[str]: Fixed setup switches plus install, log and status paths
            derived from the validated ticket.
    """
    session = Path(ticket.installer_path).parent
    return ["/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART", "/RESTARTEXITCODE=3010",
            "/SP-", "/NORESTARTAPPLICATIONS", "/SELFUPDATE=1",
            "/DIR=" + str(Path(ticket.installed_executable).parent),
            "/LOG=" + str(session / "setup.log"), "/UPDATESTATUS=" + ticket.session_id]


def parse_status(data: bytes) -> tuple[int, int] | None:
    """Parse a small advisory installer status record.

    Args:
        data (bytes): ASCII record containing a phase and percentage.
    Returns:
        tuple[int, int] | None: Phase and percentage when the record is valid,
            otherwise ``None``; malformed advisory status is non-fatal.
    """
    try:
        text = data.decode("ascii")
        if len(text) > 32 or not re.fullmatch(r"[0-4] [0-9]{1,3}", text):
            return None
        phase, percent = map(int, text.split())
        return (phase, percent) if percent <= 100 else None
    except (UnicodeError, ValueError):
        return None


@dataclass(frozen=True)
class _ShutdownProcess:
    """Hold a verified image's process handle and the access granted on open."""

    handle: int
    can_terminate: bool


class WindowsBackend:
    """Observe the registered runtime and run the verified Setup on Windows."""

    def __init__(self) -> None:
        """Bind Windows APIs with their native handle widths.

        Returns:
            None: Initializes a backend with no acquired shutdown handles.
        """
        self.kernel = ctypes.WinDLL(
            "kernel32.dll", use_last_error=True,
            winmode=LOAD_LIBRARY_SEARCH_SYSTEM32,
        )
        self._processes: dict[int, _ShutdownProcess] = {}
        self._target: str | None = None
        self._directory: WindowsDirectoryAnchor | None = None
        self._launcher: os.stat_result | None = None
        signatures = (
            (self.kernel.OpenProcess, [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD], wintypes.HANDLE),
            (self.kernel.CloseHandle, [wintypes.HANDLE], wintypes.BOOL),
            (self.kernel.WaitForSingleObject, [wintypes.HANDLE, wintypes.DWORD], wintypes.DWORD),
            (
                self.kernel.QueryFullProcessImageNameW,
                [wintypes.HANDLE, wintypes.DWORD, wintypes.LPWSTR, ctypes.POINTER(wintypes.DWORD)],
                wintypes.BOOL,
            ),
            (
                self.kernel.GetExitCodeProcess,
                [wintypes.HANDLE, ctypes.POINTER(wintypes.DWORD)], wintypes.BOOL,
            ),
            (
                self.kernel.CreateToolhelp32Snapshot,
                [wintypes.DWORD, wintypes.DWORD], wintypes.HANDLE,
            ),
            (
                self.kernel.Process32FirstW,
                [wintypes.HANDLE, ctypes.POINTER(ProcessEntry)], wintypes.BOOL,
            ),
            (
                self.kernel.Process32NextW,
                [wintypes.HANDLE, ctypes.POINTER(ProcessEntry)], wintypes.BOOL,
            ),
            (self.kernel.TerminateProcess, [wintypes.HANDLE, wintypes.UINT], wintypes.BOOL),
            (self.kernel.GetCurrentProcessId, [], wintypes.DWORD),
            (
                self.kernel.ProcessIdToSessionId,
                [wintypes.DWORD, ctypes.POINTER(wintypes.DWORD)], wintypes.BOOL,
            ),
        )
        for function, arguments, result in signatures:
            function.argtypes = arguments
            function.restype = result

    def bind_installation(self, executable: str) -> None:
        """Pin the registered installation before the old processes shut down.

        Args:
            executable (str): Exact executable from the accepted update ticket.
        Returns:
            None: Retains a root directory handle and original launcher identity.
        Raises:
            OSError: The target directory or launcher could not be pinned.
            ValueError: The launcher is linked, substituted or not canonical.
            RuntimeError: Install registration does not authorize this target.
        """
        path = installed_identity(Path(executable))
        if path != Path(executable):
            raise ValueError("Update installation target changed.")
        self._directory = WindowsDirectoryAnchor(path.parent)
        self._launcher = path.lstat()
        self._check_installation(executable)

    def _check_installation(self, executable: str) -> None:
        """Require the registered directory and original launcher to still match.

        Args:
            executable (str): Exact executable from the accepted update ticket.
        Returns:
            None: The pinned root and original unlinked file still match.
        Raises:
            OSError: The pinned directory or file could not be observed.
            ValueError: The file is missing, replaced, redirected or unbound.
            RuntimeError: Install registration changed or became unavailable.
        """
        if self._directory is None or self._launcher is None:
            raise ValueError("Update installation identity is unavailable.")
        path = installed_identity(Path(executable))
        self._directory.verify()
        current = path.lstat()
        if (path.parent != self._directory.path or path != Path(executable)
                or not stat.S_ISREG(current.st_mode) or current.st_nlink != 1
                or not os.path.samestat(current, self._launcher)
                or current.st_size != self._launcher.st_size
                or current.st_mtime_ns != self._launcher.st_mtime_ns):
            raise ValueError("Update installation target changed.")

    def target_running(self, executable: str) -> bool:
        """Check already verified handles and enumerate additional runtime owners.

        Args:
            executable (str): Verified registered stable launcher path.
        Returns:
            bool: Whether at least one exact installation process is still live.
        Raises:
            UpdateProcessProbeError: One or more potential owners are unverified.
            ValueError: This backend already observes a different installation.
        """
        target = os.path.normcase(os.path.abspath(executable))
        if self._target is not None and self._target != target:
            raise ValueError("Update process observation target changed.")
        self._target = target
        for pid, process in tuple(self._processes.items()):
            if _process_has_exited(self.kernel.WaitForSingleObject, process.handle):
                self.kernel.CloseHandle(process.handle)
                del self._processes[pid]
        for snapshot_number in range(PROCESS_SNAPSHOT_RACE_RETRIES):
            try:
                self._refresh_processes(target)
            except UpdateProcessProbeError as failure:
                if (failure.probe_reason == 'shutdown_pid_unverified'
                        and failure.winerror == ERROR_INVALID_PARAMETER
                        and snapshot_number + 1 < PROCESS_SNAPSHOT_RACE_RETRIES):
                    continue
                raise
            return bool(self._processes)
        raise AssertionError("Process snapshot retry budget must be positive.")

    def _refresh_processes(self, target: str) -> None:
        """Inspect a complete Tool Help snapshot without losing verified handles.

        Args:
            target (str): Normalized path of the authorized installed executable.
        Returns:
            None: All snapshot candidates were considered for handle retention.
        Raises:
            UpdateProcessProbeError: An incomplete or uncertain snapshot.
        """
        snapshot = self.kernel.CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0)
        if snapshot == ctypes.c_void_p(-1).value:
            raise UpdateProcessProbeError(
                'shutdown_snapshot_failed',
                'Cannot inspect running uploader processes.', ctypes.get_last_error(),
            )
        entry = ProcessEntry()
        entry.size = ctypes.sizeof(entry)
        failure = None
        try:
            more = self.kernel.Process32FirstW(snapshot, ctypes.byref(entry))
            while more:
                if entry.exe.casefold() == 'phpgalleryuploader.exe':
                    try:
                        self._retain_process(entry.pid, target)
                    except UpdateProcessProbeError as error:
                        # Keep scanning for independently verifiable siblings.
                        # Any uncertainty still blocks Setup on this observation.
                        failure = failure or error
                more = self.kernel.Process32NextW(snapshot, ctypes.byref(entry))
            if failure is not None:
                raise failure
            code = ctypes.get_last_error()
            if code != ERROR_NO_MORE_FILES:
                raise UpdateProcessProbeError(
                    'shutdown_enumeration_failed',
                    'Cannot enumerate uploader processes.', code,
                )
        finally:
            self.kernel.CloseHandle(snapshot)

    def _retain_process(self, pid: int, target: str) -> None:
        """Acquire and retain a live handle only after checking its image path.

        Args:
            pid (int): Candidate returned by the current snapshot.
            target (str): Normalized path of the authorized installed executable.
        Returns:
            None: A matching live process stays pinned to its original handle.
        Raises:
            UpdateProcessProbeError: A potentially matching process is uncertain.
        """
        if not pid:
            raise UpdateProcessProbeError(
                'shutdown_pid_unverified',
                'Uploader process enumeration returned an invalid PID.', None,
            )
        wait = self.kernel.WaitForSingleObject
        process = self._processes.get(pid)
        if process is not None:
            if not _process_has_exited(wait, process.handle):
                return
            self.kernel.CloseHandle(process.handle)
            del self._processes[pid]
        rights = PROCESS_QUERY_LIMITED_INFORMATION | SYNCHRONIZE_ACCESS
        handle = self.kernel.OpenProcess(rights | PROCESS_TERMINATE, False, pid)
        can_terminate = bool(handle)
        if not handle:
            code = ctypes.get_last_error()
            if code == ERROR_ACCESS_DENIED:
                handle = self.kernel.OpenProcess(rights, False, pid)
                if not handle:
                    code = ctypes.get_last_error()
            if not handle:
                reason = (
                    'shutdown_pid_unverified' if code == ERROR_INVALID_PARAMETER
                    else 'shutdown_open_process_failed'
                )
                raise UpdateProcessProbeError(
                    reason, 'Cannot verify uploader process identity.', code,
                )
        retained = False
        try:
            if _process_has_exited(wait, handle):
                return
            # QueryFullProcessImageNameW expects a length in UTF-16 code units.
            image = ctypes.create_unicode_buffer(32768)
            length = wintypes.DWORD(len(image))
            queried = self.kernel.QueryFullProcessImageNameW(
                handle, 0, image, ctypes.byref(length),
            )
            code = None if queried else ctypes.get_last_error()
            if _process_has_exited(wait, handle):
                # The exact handle can prove exit even when the path query did
                # not complete. A later snapshot will discover any new process.
                return
            if not queried:
                raise UpdateProcessProbeError(
                    'shutdown_path_query_failed',
                    'Cannot verify uploader executable path.', code,
                )
            if os.path.normcase(os.path.abspath(image.value)) == target:
                self._processes[pid] = _ShutdownProcess(handle, can_terminate)
                retained = True
        finally:
            if not retained:
                self.kernel.CloseHandle(handle)

    def _session_id(self, pid: int) -> int:
        """Read the Windows session for an exact, currently inspected process.

        Args:
            pid (int): Current helper PID or PID with a retained process handle.
        Returns:
            int: Native Windows session number.
        Raises:
            UpdateProcessProbeError: Windows cannot verify the session.
        """
        session = wintypes.DWORD()
        if not self.kernel.ProcessIdToSessionId(pid, ctypes.byref(session)):
            raise UpdateProcessProbeError(
                'force_identity_unverified', 'Cannot verify uploader session.',
                ctypes.get_last_error(),
            )
        return session.value

    def force_quit(self, executable: str) -> None:
        """Force only verified installation processes in this user's session.

        Args:
            executable (str): Verified registered stable launcher path.
        Returns:
            None: Sends native termination requests for safely owned targets.
        Raises:
            OSError: A target could not be verified or terminated safely.
            ValueError: The installation changed or could not be pinned.
            RuntimeError: Registration no longer authorizes the target.
        """
        self._check_installation(executable)
        if self._target != os.path.normcase(os.path.abspath(executable)) or not self._processes:
            raise UpdateProcessProbeError(
                'force_identity_unverified', 'No verified uploader process.', None,
            )

        identity = WindowsGameProcesses()
        sid = identity.user_sid(identity.kernel.GetCurrentProcess())
        if sid is None:
            raise UpdateProcessProbeError(
                'force_identity_unverified', 'Cannot verify the uploader account.', None,
            )
        session = self._session_id(self.kernel.GetCurrentProcessId())
        failure = None
        wait = self.kernel.WaitForSingleObject
        for pid, process in self._processes.items():
            try:
                if _process_has_exited(wait, process.handle):
                    continue
                if (identity.user_sid(process.handle) != sid
                        or self._session_id(pid) != session):
                    raise UpdateProcessProbeError(
                        'force_identity_unverified',
                        'Uploader belongs to another or unknown Windows session.', None,
                    )
                self._terminate_process(pid, process)
            except UpdateProcessProbeError as error:
                failure = failure or error
        if failure is not None:
            raise failure

    def _terminate_process(self, pid: int, process: _ShutdownProcess) -> None:
        """Use an authorized handle or prove a reopened handle is the same object.

        Args:
            pid (int): PID indexed by the retained, verified process handle.
            process (_ShutdownProcess): Verified process with granted access.
        Returns:
            None: The exact process received a termination request or exited.
        Raises:
            UpdateProcessProbeError: Identity, access or termination is unverified.
        """
        handle = process.handle
        reopened = None
        wait = self.kernel.WaitForSingleObject
        try:
            if not process.can_terminate:
                reopened = self.kernel.OpenProcess(PROCESS_TERMINATE, False, pid)
                if not reopened:
                    code = ctypes.get_last_error()
                    if _process_has_exited(wait, handle):
                        return
                    raise UpdateProcessProbeError(
                        'force_terminate_failed', 'Windows refused termination access.', code,
                    )
                try:
                    kernelbase = ctypes.WinDLL(
                        "KernelBase.dll", use_last_error=True,
                        winmode=LOAD_LIBRARY_SEARCH_SYSTEM32,
                    )
                    compare = kernelbase.CompareObjectHandles
                    compare.argtypes = [wintypes.HANDLE, wintypes.HANDLE]
                    compare.restype = wintypes.BOOL
                except (AttributeError, OSError) as failure:
                    raise UpdateProcessProbeError(
                        'force_identity_unverified',
                        'Windows cannot compare the uploader process handles.',
                        getattr(failure, 'winerror', None),
                    ) from None
                if not compare(handle, reopened):
                    raise UpdateProcessProbeError(
                        'force_identity_unverified', 'The uploader process object changed.', None,
                    )
            if not self.kernel.TerminateProcess(reopened or handle, FORCE_QUIT_EXIT_CODE):
                code = ctypes.get_last_error()
                if not _process_has_exited(wait, handle):
                    raise UpdateProcessProbeError(
                        'force_terminate_failed', 'Windows refused to terminate the uploader.', code,
                    )
        finally:
            if reopened:
                self.kernel.CloseHandle(reopened)

    def close(self) -> None:
        """Release the helper's retained native process and directory handles.

        Returns:
            None: Drops all shutdown observations, including partial admission.
        """
        for process in self._processes.values():
            self.kernel.CloseHandle(process.handle)
        self._processes.clear()
        if self._directory is not None:
            self._directory.close()
            self._directory = None

    def install(self, ticket: UpdateTicket, progress: Progress) -> int:
        """Elevate setup alone and observe its actual process exit status.

        Args:
            ticket (UpdateTicket): Verified setup identity and continuation.
            progress (Progress): Safe installer progress sink.
        Returns:
            int: Exit code from the setup process Windows launched.
        Raises:
            InterruptedError: Administrator approval was cancelled.
            SetupLaunchError: Windows rejected the setup launch.
            OSError: The launched process result could not be observed.
        """
        if self._directory is not None:
            self._check_installation(ticket.installed_executable)

        class ShellInfo(ctypes.Structure):
            """Native SHELLEXECUTEINFOW including the returned process handle."""
            _fields_ = [("cbSize", wintypes.DWORD), ("fMask", wintypes.ULONG), ("hwnd", wintypes.HWND),
                        ("lpVerb", wintypes.LPCWSTR), ("lpFile", wintypes.LPCWSTR), ("lpParameters", wintypes.LPCWSTR),
                        ("lpDirectory", wintypes.LPCWSTR), ("nShow", ctypes.c_int), ("hInstApp", wintypes.HINSTANCE),
                        ("lpIDList", ctypes.c_void_p), ("lpClass", wintypes.LPCWSTR), ("hkeyClass", wintypes.HKEY),
                        ("dwHotKey", wintypes.DWORD), ("hIcon", wintypes.HANDLE), ("hProcess", wintypes.HANDLE)]
        info = ShellInfo()
        info.cbSize = ctypes.sizeof(info)
        info.fMask = SEE_MASK_NOCLOSEPROCESS | SEE_MASK_FLAG_NO_UI
        info.lpVerb = "runas"
        info.lpFile = ticket.installer_path
        info.lpParameters = subprocess.list2cmdline(installer_arguments(ticket))
        info.nShow = 0
        shell = ctypes.WinDLL("shell32.dll", use_last_error=True, winmode=LOAD_LIBRARY_SEARCH_SYSTEM32)
        shell.ShellExecuteExW.argtypes = [ctypes.POINTER(ShellInfo)]
        shell.ShellExecuteExW.restype = wintypes.BOOL
        pipe = self.create_status_pipe(ticket.session_id)
        if not shell.ShellExecuteExW(ctypes.byref(info)):
            error = ctypes.get_last_error()
            if pipe:
                self.kernel.CloseHandle(pipe)
            failure = (
                InterruptedError("Administrator permission was cancelled")
                if error == ERROR_CANCELLED else SetupLaunchError("Unable to start setup")
            )
            failure.winerror = error
            raise failure
        try:
            while True:
                wait = self.kernel.WaitForSingleObject(info.hProcess, 200)
                if wait == 0:
                    break
                if wait != 258:
                    raise OSError("Cannot observe setup completion")
                if pipe and (sample := self.poll_status_pipe(pipe)) is not None:
                    progress(sample)
            code = wintypes.DWORD()
            if not self.kernel.GetExitCodeProcess(info.hProcess, ctypes.byref(code)):
                raise OSError("Unable to read setup result")
            return code.value
        finally:
            self.kernel.CloseHandle(info.hProcess)
            if pipe:
                self.kernel.CloseHandle(pipe)

    def create_status_pipe(self, session_id: str) -> int | None:
        """Open one advisory pipe with remote clients rejected and no wait I/O.

        Args:
            session_id (str): Non-secret session identifier used in the pipe
                name.
        Returns:
            int | None: Native pipe handle, or ``None`` when creation fails.
        """
        self.kernel.CreateNamedPipeW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD,
                                               wintypes.DWORD, wintypes.DWORD, wintypes.DWORD,
                                               wintypes.DWORD, ctypes.c_void_p]
        self.kernel.CreateNamedPipeW.restype = wintypes.HANDLE
        handle = self.kernel.CreateNamedPipeW("\\\\.\\pipe\\PHPGalleryUploaderUpdate-" + session_id,
                                             1 | 0x80000, 1 | 8, 1, 0, 64, 0, None)
        return None if handle == ctypes.c_void_p(-1).value else handle

    def poll_status_pipe(self, handle: int) -> tuple[int, int] | None:
        """Poll one bounded numeric record; missing progress is non-fatal.

        Args:
            handle (int): Native named-pipe handle created for this installer.
        Returns:
            tuple[int, int] | None: Parsed phase and percentage, or ``None`` if
                no complete valid advisory record is available.
        """
        self.kernel.ConnectNamedPipe.argtypes = [wintypes.HANDLE, ctypes.c_void_p]
        self.kernel.ConnectNamedPipe.restype = wintypes.BOOL
        self.kernel.ReadFile.argtypes = [wintypes.HANDLE, ctypes.c_void_p, wintypes.DWORD,
                                        ctypes.POINTER(wintypes.DWORD), ctypes.c_void_p]
        self.kernel.ReadFile.restype = wintypes.BOOL
        self.kernel.DisconnectNamedPipe.argtypes = [wintypes.HANDLE]
        self.kernel.DisconnectNamedPipe.restype = wintypes.BOOL
        self.kernel.ConnectNamedPipe(handle, None)
        buffer = ctypes.create_string_buffer(64)
        length = wintypes.DWORD()
        if self.kernel.ReadFile(handle, buffer, len(buffer), ctypes.byref(length), None):
            self.kernel.DisconnectNamedPipe(handle)
            return parse_status(buffer.raw[:length.value])
        if ctypes.get_last_error() == 109:
            self.kernel.DisconnectNamedPipe(handle)
        return None

    def version(self, executable: str) -> str:
        """Read fixed PE version data rather than trusting setup's exit code.

        Args:
            executable (str): Installed executable whose version resource is
                checked after setup.
        Returns:
            str: Canonical major.minor.patch version string.
        Raises:
            OSError: The version resource is absent, malformed or unreadable.
        """
        # The explicit extension avoids PyInstaller matching the bundled VERSION text file.
        library = ctypes.WinDLL("version.dll", use_last_error=True, winmode=LOAD_LIBRARY_SEARCH_SYSTEM32)
        library.GetFileVersionInfoSizeW.argtypes = [wintypes.LPCWSTR, ctypes.POINTER(wintypes.DWORD)]
        library.GetFileVersionInfoSizeW.restype = wintypes.DWORD
        library.GetFileVersionInfoW.argtypes = [wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD, ctypes.c_void_p]
        library.GetFileVersionInfoW.restype = wintypes.BOOL
        library.VerQueryValueW.argtypes = [ctypes.c_void_p, wintypes.LPCWSTR, ctypes.POINTER(ctypes.c_void_p), ctypes.POINTER(wintypes.UINT)]
        library.VerQueryValueW.restype = wintypes.BOOL
        size = library.GetFileVersionInfoSizeW(executable, None)
        if not size:
            raise OSError("Installed executable version unavailable")
        data = ctypes.create_string_buffer(size)
        if not library.GetFileVersionInfoW(executable, 0, size, data):
            raise OSError("Installed executable version unavailable")
        pointer = ctypes.c_void_p()
        length = wintypes.UINT()
        if not library.VerQueryValueW(data, "\\", ctypes.byref(pointer), ctypes.byref(length)) or length.value < 52:
            raise OSError("Installed executable version unavailable")
        values = ctypes.cast(pointer, ctypes.POINTER(wintypes.DWORD))
        if values[0] != 0xFEEF04BD:
            raise OSError("Invalid installed version resource")
        if values[3] & 65535:
            raise OSError("Unexpected installed executable version revision")
        return f"{values[2] >> 16}.{values[2] & 65535}.{values[3] >> 16}"

    def restart(self, executable: str, *, update_session: str) -> None:
        """Relaunch under the original user with the ticket's capture policy.

        Args:
            executable (str): Verified registered application executable.
            update_session (str): Non-secret 128-bit updater session identifier.

        Returns:
            None: Starts the same installed app without elevation; only an
                active capture receives the exact one-use continuation nonce.

        Raises:
            ValueError: The session identifier is malformed.
            OSError: Windows cannot start the installed application.
        """
        if re.fullmatch(r'[0-9a-f]{32}', update_session) is None:
            raise ValueError('Invalid update continuation session.')
        ticket = load_ticket(updates_root() / update_session / 'ticket.json')
        if Path(ticket.installed_executable) != Path(executable):
            raise ValueError('Update restart target changed.')
        installed_identity(Path(executable))
        arguments = ([executable, '--after-update', update_session]
                     if ticket.resume_capture else [executable])
        environment = os.environ.copy()
        environment['PYINSTALLER_RESET_ENVIRONMENT'] = '1'
        subprocess.Popen(
            arguments,
            cwd=str(Path(executable).parent),
            env=environment,
        )


@dataclass(frozen=True)
class UpdateOutcome:
    """Distinguish verified/restarted installation from a required Windows reboot."""

    message: str
    verified: bool


def _installed_runtime_fingerprint(executable: Path) -> bytes | None:
    """Fingerprint the locally installed executable and onedir runtime trees.

    Args:
        executable (Path): Exact registered launcher validated by the updater.
    Returns:
        bytes | None: Digest of executable, _internal and license path bytes, or None when
            the bounded local installation cannot be verified safely.
    """
    digest = hashlib.sha256()
    pending = [executable]
    remaining = UPDATE_RUNTIME_PROOF_MAX_BYTES
    entries = 0
    try:
        reject_reparse_path(executable)
        for name in UPDATE_RUNTIME_SIBLING_DIRECTORIES:
            runtime = executable.parent / name
            # Include broken or redirected runtimes so they cannot appear absent.
            if runtime.exists() or runtime.is_symlink():
                pending.append(runtime)
        while pending:
            path = pending.pop()
            entries += 1
            if entries > UPDATE_RUNTIME_PROOF_MAX_ENTRIES:
                return None
            info = path.lstat()
            if (stat.S_ISLNK(info.st_mode)
                    or getattr(info, 'st_file_attributes', 0) & UPDATE_REPARSE_POINT_ATTRIBUTE):
                return None
            relative = path.relative_to(executable.parent).as_posix()
            digest.update(relative.encode('utf-8') + b'\0')
            if stat.S_ISDIR(info.st_mode):
                digest.update(b'd')
                children = []
                for child in path.iterdir():
                    if entries + len(pending) + len(children) >= UPDATE_RUNTIME_PROOF_MAX_ENTRIES:
                        return None
                    children.append(child)
                pending.extend(sorted(children, reverse=True))
                continue
            if (not stat.S_ISREG(info.st_mode) or info.st_nlink != 1
                    or info.st_size > remaining):
                return None
            part = hashlib.sha256()
            counted = 0
            with path.open('rb') as source:
                for chunk in iter(lambda: source.read(UPDATE_RUNTIME_PROOF_CHUNK_BYTES), b''):
                    counted += len(chunk)
                    if counted > info.st_size:
                        return None
                    part.update(chunk)
                opened = os.fstat(source.fileno())
            latest = path.lstat()
            for name in ('st_dev', 'st_ino', 'st_size', 'st_mtime_ns', 'st_mode'):
                if getattr(latest, name) != getattr(info, name):
                    return None
            # Windows derives pathname execute bits from the extension. Its
            # descriptor stat need not repeat those pathname permission bits.
            if (counted != info.st_size or opened.st_size != info.st_size
                    or opened.st_mtime_ns != info.st_mtime_ns):
                return None
            if (opened.st_ino and info.st_ino
                    and (opened.st_dev, opened.st_ino) != (info.st_dev, info.st_ino)):
                return None
            remaining -= counted
            digest.update(b'f' + part.digest())
        return digest.digest()
    except (OSError, ValueError, UnicodeError):
        return None


def _restart_unchanged_installation(
    ticket: UpdateTicket, backend: Backend, original_runtime: bytes | None,
) -> None:
    """Recover the original application only after a definitive setup refusal.

    Args:
        ticket (UpdateTicket): Exact validated session and launcher identity.
        backend (Backend): Native process and restart adapter.
        original_runtime (bytes | None): Pre-setup fingerprint or unknown identity.
    Returns:
        None: Relaunches an unchanged, closed installation when it is safe.
            Unknown, changed or busy installations retain their recovery state.
    """
    if original_runtime is None:
        return
    executable = Path(ticket.installed_executable)
    try:
        if (not backend.target_running(ticket.installed_executable)
                and _installed_runtime_fingerprint(executable) == original_runtime):
            backend.restart(ticket.installed_executable, update_session=ticket.session_id)
    except (OSError, RuntimeError, ValueError):
        # Preserve the original setup result if identity or launch is unavailable.
        pass


def _record_update_incident(
    phase: str,
    reason: str,
    *,
    profile: Path | None,
    target_version: str,
    setup_exit_code: int | None = None,
    winerror: int | None = None,
    installer_verified: bool | None = None,
    setup_reason: str | None = None,
    shutdown_attempts: int | None = None,
    wait_seconds: int | None = None,
) -> None:
    """Persist bounded updater context without changing the update outcome.

    Args:
        phase (str): Fixed helper lifecycle phase identifier.
        reason (str): Fixed helper result identifier.
        profile (Path | None): Explicit app profile; ``None`` disables persistence.
        target_version (str): Ticket's validated target version.
        setup_exit_code (int | None): Observed native Setup result, if any.
        winerror (int | None): Safe native Windows code, if reported.
        installer_verified (bool | None): Whether ticket bytes were reverified.
        setup_reason (str | None): Allowlisted Setup-log refusal reason.
        shutdown_attempts (int | None): Number of polls performed so far.
        wait_seconds (int | None): Whole monotonic seconds spent in shutdown.
    Returns:
        None: Appends one incident to the app's local Support history when possible.
    """
    if profile is None:
        return
    try:
        persist_update_incident(
            profile, phase, reason, target_version=target_version,
            setup_exit_code=setup_exit_code, winerror=winerror,
            installer_verified=installer_verified, setup_reason=setup_reason,
            shutdown_attempts=shutdown_attempts, wait_seconds=wait_seconds,
        )
    except Exception:  # noqa: BLE001
        # Optional diagnostics never replace the exact update result.
        return


def wait_for_shutdown(
    ticket: UpdateTicket,
    backend: Backend,
    timeout: float,
    incident_profile: Path | None,
    observer: Callable[[ShutdownStatus], None] | None,
    force_request: threading.Event | None,
) -> None:
    """Observe graceful exit, treating incomplete native evidence as recoverable.

    Args:
        ticket (UpdateTicket): Owned session and verified update destination.
        backend (Backend): Exact-process observation and termination boundary.
        timeout (float): Monotonic seconds before showing the force action.
        incident_profile (Path | None): Private profile, if history is enabled.
        observer (Callable[[ShutdownStatus], None] | None): Optional sink for
            immutable, distinct shutdown transitions.
        force_request (threading.Event | None): Optional coalesced Qt action.
    Returns:
        None: The exact installation's processes have been confirmed absent.
    """
    started = time.monotonic()
    extended = False
    attempts = 0
    probe_failures = 0
    last_probe_failure: tuple[str, int | None] | None = None
    force_deadline = None
    force_failed = False
    last_status = None

    def record(phase: str, reason: str, winerror: int | None = None) -> None:
        """Record one safe shutdown transition with cumulative timing.

        Args:
            phase (str): Allowlisted updater event phase.
            reason (str): Allowlisted transition or native probe stage.
            winerror (int | None): Optional native Windows code.
        Returns:
            None: Appends a bounded event to local Support history.
        """
        _record_update_incident(
            phase, reason, profile=incident_profile,
            target_version=ticket.target_version,
            shutdown_attempts=attempts, wait_seconds=int(time.monotonic() - started),
            winerror=winerror,
        )

    def notify(status: ShutdownStatus) -> None:
        """Coalesce identical shutdown states before publishing to Qt.

        Args:
            status (ShutdownStatus): New state and force-action availability.
        Returns:
            None: Publishes only changed user-facing values.
        """
        nonlocal last_status
        if observer is not None and status != last_status:
            observer(status)
            last_status = status

    record('shutdown_wait', 'shutdown_started')
    executable = ticket.installed_executable
    while True:
        attempts += 1
        try:
            state = (ShutdownState.EXITING if backend.target_running(executable)
                     else ShutdownState.EXITED)
        except OSError as failure:
            state = ShutdownState.UNKNOWN
            native_error = getattr(failure, 'winerror', None)
            reason = (failure.probe_reason if isinstance(failure, UpdateProcessProbeError)
                      else 'shutdown_probe_failed')
            last_probe_failure = (reason, native_error if type(native_error) is int else None)
            if not probe_failures:
                record('shutdown_probe', *last_probe_failure)
            probe_failures += 1

        if state is ShutdownState.EXITED:
            notify(ShutdownStatus(state))
            if probe_failures > 1 and last_probe_failure is not None:
                # A single summary captures prolonged probing without flooding
                # or crowding the durable history during an open-ended wait.
                record('shutdown_probe', *last_probe_failure)
            record('shutdown_wait', 'shutdown_processes_exited')
            return

        now = time.monotonic()
        if not extended and now - started >= timeout:
            extended = True
            record('shutdown_wait', 'shutdown_extended')
            if force_request is not None:
                record('force_quit', 'force_available')
        if force_deadline is not None and now >= force_deadline:
            force_deadline = None
            force_failed = True
            record('force_quit', 'force_exit_unconfirmed')

        can_force = extended and force_request is not None and force_deadline is None
        notify(ShutdownStatus(state, can_force, force_deadline is not None, force_failed))
        if force_request is not None and force_request.is_set():
            force_request.clear()
            if can_force:
                force_failed = False
                notify(ShutdownStatus(state, forcing=True))
                record('force_quit', 'force_requested')
                try:
                    verify_ticket_installer(ticket)
                except (OSError, ValueError):
                    # Only Force Quit is refused here. If the app exits on its
                    # own, the normal pre-Setup hash check still owns admission.
                    force_failed = True
                    record('installer_verification', 'installer_verification_failed')
                else:
                    try:
                        backend.force_quit(executable)
                    except (OSError, RuntimeError, ValueError) as failure:
                        force_failed = True
                        native_error = getattr(failure, 'winerror', None)
                        reason = (failure.probe_reason if isinstance(failure, UpdateProcessProbeError)
                                  else 'force_identity_unverified')
                        record(
                            'force_quit', reason,
                            native_error if type(native_error) is int else None,
                        )
                    else:
                        force_deadline = time.monotonic() + FORCE_EXIT_CONFIRM_SECONDS
                        record('force_quit', 'force_termination_issued')
                # A repeated click while this request was in flight has no
                # authority to start a second native termination operation.
                force_request.clear()
        time.sleep(SHUTDOWN_POLL_SECONDS)


def perform_update(ticket: UpdateTicket, backend: Backend, progress: Progress,
                   timeout: float = SHUTDOWN_TIMEOUT_SECONDS,
                   incident_profile: Path | None = None, *,
                   shutdown_observer: Callable[[ShutdownStatus], None] | None = None,
                   force_request: threading.Event | None = None) -> UpdateOutcome:
    """Wait for verified shutdown, run Setup, and verify its resulting version.

    Args:
        ticket (UpdateTicket): Validated local installer and target identity.
        backend (Backend): Native process, installation and version adapter.
        progress (Progress): Callback receiving phase/percent pairs or None.
        timeout (float): Graceful shutdown budget before offering Force Quit.
        incident_profile (Path | None): Explicit private profile for durable
            diagnostics; ``None`` disables persistence for standalone callers.
        shutdown_observer (Callable[[ShutdownStatus], None] | None): Optional
            sink receiving distinct shutdown states and available actions.
        force_request (threading.Event | None): Coalesced user request from the
            helper dialog, or None when no force action is provided.
    Returns:
        UpdateOutcome: Verified success after matching version and submitting restart;
            a reboot requirement is returned with verified False.
    Raises:
        RuntimeError: Installation or the resulting version was not verified.
            An unmodified installed runtime may resume an exact capture after
            setup has definitively exited with an error.
        InterruptedError: Administrator approval was cancelled.
        SetupLaunchError: Windows definitively refused to start setup; an unchanged
            installed runtime may resume its exact capture before the error is shown.
    """
    wait_for_shutdown(ticket, backend, timeout, incident_profile, shutdown_observer, force_request)
    progress(None)
    try:
        verify_ticket_installer(ticket)
    except (OSError, ValueError) as failure:
        native_error = getattr(failure, 'winerror', None)
        _record_update_incident(
            'installer_verification', 'installer_verification_failed',
            profile=incident_profile,
            target_version=ticket.target_version, installer_verified=False,
            winerror=native_error if type(native_error) is int else None,
        )
        raise
    installer_verified = True
    original_runtime = _installed_runtime_fingerprint(Path(ticket.installed_executable))
    _record_update_incident(
        'setup_launch', 'installer_starting', profile=incident_profile,
        target_version=ticket.target_version, installer_verified=installer_verified,
    )
    try:
        code = backend.install(ticket, progress)
    except (InterruptedError, SetupLaunchError) as failure:
        native_error = getattr(failure, 'winerror', None)
        _record_update_incident(
            'setup_launch', 'setup_launch_refused',
            profile=incident_profile,
            target_version=ticket.target_version,
            installer_verified=installer_verified,
            winerror=native_error if type(native_error) is int else None,
        )
        _restart_unchanged_installation(ticket, backend, original_runtime)
        raise
    except Exception as failure:  # noqa: BLE001
        native_error = getattr(failure, 'winerror', None)
        _record_update_incident(
            'setup_status', 'setup_failed',
            profile=incident_profile,
            target_version=ticket.target_version,
            installer_verified=installer_verified,
            winerror=native_error if type(native_error) is int else None,
        )
        raise
    if code == 3010:
        _record_update_incident(
            'setup_status', 'reboot_required',
            profile=incident_profile,
            target_version=ticket.target_version, setup_exit_code=code,
            installer_verified=installer_verified,
        )
        return UpdateOutcome(
            gettext_noop(
                "Windows restart required. Restart Windows before opening the uploader."
            ), False,
        )
    if code != 0:
        # A definite setup exit permits comparison. A failed process wait or
        # unverified successful setup cannot prove that replacement is over.
        setup_reason = None
        try:
            setup_reason = read_setup_refusal(
                Path(ticket.installer_path).with_name('setup.log'),
            )
        except Exception:  # noqa: BLE001
            setup_reason = None
        _record_update_incident(
            'setup_status', 'setup_failed',
            profile=incident_profile,
            target_version=ticket.target_version, setup_exit_code=code,
            installer_verified=installer_verified, setup_reason=setup_reason,
        )
        _restart_unchanged_installation(ticket, backend, original_runtime)
        raise RuntimeError(f"Setup exited with code {code}. The update was not verified.")
    try:
        installed_version = backend.version(ticket.installed_executable)
    except Exception as failure:  # noqa: BLE001
        native_error = getattr(failure, 'winerror', None)
        _record_update_incident(
            'post_install_verification', 'installed_version_unavailable',
            profile=incident_profile,
            target_version=ticket.target_version,
            setup_exit_code=code, installer_verified=installer_verified,
            winerror=native_error if type(native_error) is int else None,
        )
        raise
    if installed_version != ticket.target_version:
        _record_update_incident(
            'post_install_verification', 'installed_version_mismatch',
            profile=incident_profile,
            target_version=ticket.target_version,
            setup_exit_code=code, installer_verified=installer_verified,
        )
        raise RuntimeError("Setup finished, but the installed version does not match. The update was not verified.")
    try:
        backend.restart(
            ticket.installed_executable, update_session=ticket.session_id,
        )
    except Exception as failure:  # noqa: BLE001
        native_error = getattr(failure, 'winerror', None)
        _record_update_incident(
            'restart', 'restart_failed',
            profile=incident_profile,
            target_version=ticket.target_version, setup_exit_code=code,
            installer_verified=installer_verified,
            winerror=native_error if type(native_error) is int else None,
        )
        raise
    _record_update_incident(
        'completed', 'updated',
        profile=incident_profile,
        target_version=ticket.target_version, setup_exit_code=code,
        installer_verified=installer_verified,
    )
    return UpdateOutcome(f"Version {ticket.target_version} installed. WinApp launch requested.", True)


def main(ticket_path: str) -> int:
    """Show the standalone Qt dialog while a verified update is installed.

    Args:
        ticket_path (str): Owned session's validated local update-ticket path.
    Returns:
        int: Zero after installation or a required reboot; one after failure.
            Errors and reboot instructions remain visible until dismissed.
    """
    if QApplication is None or QTimer is None or UpdateProgressDialog is None:
        raise ImportError("PySide6 is required to run the update helper UI.")

    profile = Path(os.environ.get("APPDATA", str(Path.home()))) / APP_PROFILE_NAME
    configure_language(load_ui_language(profile))
    app = QApplication.instance() or QApplication(sys.argv)
    app.setApplicationName(gettext("PHP Gallery Uploader update"))
    path = Path(ticket_path)
    session = path.parent
    force_request = threading.Event()
    window = UpdateProgressDialog(force_request.set)
    events: queue.Queue[ShutdownStatus | tuple[int, int] | UpdateOutcome | str | None] = queue.Queue()
    exit_status = 1

    def worker() -> None:
        """Capture process handles before ready and retain them through Setup.

        Returns:
            None: Queues shutdown observations, Setup progress and the terminal result.
        """
        nonlocal exit_status
        backend = None
        owns_handoff = False
        failure_message = gettext_noop(
            "The update could not be completed. Check Support diagnostics for details."
        )
        result: UpdateOutcome | str = failure_message
        try:
            ticket = load_ticket(path)
            # Windows may expose the owned session via an 8.3 short-path alias.
            if Path(sys.executable).resolve() != (session / "helper.exe").resolve():
                raise ValueError("Helper is not running from its owned session")
            backend = WindowsBackend()
            backend.bind_installation(ticket.installed_executable)
            try:
                running = backend.target_running(ticket.installed_executable)
            except OSError as failure:
                error = getattr(failure, 'winerror', None)
                reason = (failure.probe_reason if isinstance(failure, UpdateProcessProbeError)
                          else 'shutdown_probe_failed')
                _record_update_incident(
                    'shutdown_probe', reason, profile=profile,
                    target_version=ticket.target_version,
                    winerror=error if type(error) is int else None,
                    shutdown_attempts=1,
                )
                events.put(ShutdownStatus(ShutdownState.UNKNOWN))
            else:
                if running:
                    events.put(ShutdownStatus(ShutdownState.RUNNING))

            ready = session / "ready"
            reject_reparse_path(ready)
            with ready.open("x", encoding="ascii") as marker:
                marker.write("1")
            owns_handoff = True
            deadline = time.monotonic() + HANDSHAKE_TIMEOUT_SECONDS
            proceed = session / "proceed"
            cancel = session / "cancel"
            while not cancel.exists() and time.monotonic() < deadline:
                if proceed.is_file():
                    reject_reparse_path(proceed)
                    with proceed.open("rb") as marker:
                        if marker.read(LEGACY_UPDATE_MARKER_MAX_BYTES + 1) == b"1":
                            break
                time.sleep(HANDSHAKE_POLL_SECONDS)
            else:
                failure_message = gettext_noop("The update was cancelled before the uploader closed.")
                raise RuntimeError("Update cancelled before uploader shutdown")
            if cancel.exists():
                failure_message = gettext_noop("The update was cancelled before the uploader closed.")
                raise RuntimeError("Update cancelled before uploader shutdown")
            result = perform_update(
                ticket, backend, events.put, incident_profile=profile,
                shutdown_observer=events.put, force_request=force_request,
            )
            exit_status = 0
        except InterruptedError:
            result = gettext_noop(
                "Administrator approval was cancelled. Open the uploader to try again."
            )
        except Exception:  # noqa: BLE001
            # Errors are rendered as localized actions. Raw native and
            # filesystem exception messages can contain private paths.
            result = failure_message
        finally:
            if backend is not None:
                try:
                    backend.close()
                except OSError:
                    pass
            if owns_handoff:
                try:
                    (session / "completed").write_text("1", encoding="ascii")
                except OSError:
                    # A new attempt can still prove its own install identity.
                    # Failure to retire the session can't undo a verified update.
                    pass
            events.put(result)

    def poll() -> None:
        """Apply queued snapshots on the dialog's Qt thread.

        Returns:
            None: Updates Qt and stops polling after the worker's terminal result.
        """
        while not events.empty():
            value = events.get_nowait()
            if isinstance(value, UpdateOutcome):
                if value.verified:
                    window.finish()
                else:
                    window.show_result(gettext(value.message), needs_restart=True)
                return
            if isinstance(value, str):
                window.show_result(gettext(value))
                return
            if isinstance(value, ShutdownStatus):
                window.show_shutdown(
                    value.state.value, value.force_available, value.forcing, value.force_failed,
                )
            else:
                window.show_progress(value)
        QTimer.singleShot(HELPER_POLL_MS, poll)

    threading.Thread(target=worker, daemon=True).start()
    QTimer.singleShot(0, poll)
    window.exec()
    return exit_status
