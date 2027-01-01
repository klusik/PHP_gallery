# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/qt_installer_tools.py
# Module Type: Hosted Qt installer verification
# Purpose: Stage wheel notices and verify a real installed Qt process.
# Responsibilities: Copy licensed wheel texts and verify archive contents,
#   frozen startup, plugin failure and orderly close on an isolated runner.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Prepare notices and verify the replaceable Windows Qt bundle."""

import ctypes
from ctypes import wintypes
from datetime import datetime, timezone
import hashlib
from importlib.metadata import distribution
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import threading
import time
from uuid import uuid4

try:
    from PIL import ImageGrab
except ImportError:
    ImageGrab = None

try:
    from PyInstaller.archive.readers import CArchiveReader
except ImportError:
    CArchiveReader = None

from uploader.app_linking import ROLLING_UPLOAD_SCOPE
from uploader.config import APP_PROFILE_NAME
from uploader.diagnostics import redact_text
from uploader.flight_jobs import SessionPlan
from uploader.models import JsonValue
from uploader.qt_startup import (
    QT_CHILD_OPTION, QT_STARTUP_DIRECTORY, QT_STARTUP_POLL_SECONDS,
    QT_STARTUP_RESPONSE,
)
from uploader.state_store import atomic_write_json, linked_upload_state_path
from uploader.update_incidents import read_setup_refusal
from uploader.watcher.queue import WatchQueueStore, observe_watch_source
from uploader.update_helper import stage_update_helper_runtime

# The published 2.1.2 predecessor used these names to supervise its Qt child.
# Keep them only in this qualification adapter; current product startup stays
# on the Qt-only protocol below.
# Purpose: Select the Qt child option understood by the published predecessor.
# Type: str. Scope: one authenticated 2.1.2 installed-process observation.
# Consumers: qualify_installer_updates.qualify_updates().
PREDECESSOR_QT_CHILD_OPTION = "--gui-child"
# Purpose: Identify the predecessor's private Qt readiness handshake variable.
# Type: str. Scope: one isolated 2.1.2 installed-process observation.
# Consumers: observe_qt_start().
PREDECESSOR_QT_STARTUP_DIRECTORY = "_PHP_GALLERY_GUI_STARTUP_DIRECTORY"

# Purpose: Bound one diagnostic excerpt captured during an installed Qt launch.
# Type: int. Units: bytes. Scope: child output and the disposable profile log.
# Consumers: observe_qt_start(). Rationale: 16 KiB retains startup context while
# keeping uploaded evidence small and preventing an unbounded child stream.
STARTUP_DIAGNOSTIC_TEXT_MAX_BYTES = 16 * 1024
# Purpose: Bound one serialized native startup diagnostic artifact.
# Type: int. Units: bytes. Scope: one observed installed child launch.
# Consumers: observe_qt_start(). Rationale: leaves room for escaped bounded
# output/log excerpts plus fixed process and response fields.
STARTUP_DIAGNOSTIC_MAX_BYTES = 256 * 1024
# Purpose: Preserve the predecessor's Qt-only saved interface selection.
# Type: str. Scope: disposable 2.1.2 upgrade-qualification profile.
# Consumers: seed_predecessor_qt_profile().
PREDECESSOR_QT_BACKEND_FILE = "ui-backend.json"


def seed_predecessor_qt_profile(profile: Path) -> Path:
    """Select Qt in the pinned dual-UI predecessor's isolated profile.

    Args:
        profile (Path): Isolated roaming profile root for predecessor startup.
    Returns:
        Path: Exact legacy profile preference written for the fixture.
    Raises:
        OSError: The isolated predecessor preference could not be written.
    """
    preference = profile / PREDECESSOR_QT_BACKEND_FILE
    preference.write_text(
        json.dumps({"backend": "pyside6"}, separators=(",", ":")) + "\n",
        encoding="utf-8",
    )
    return preference

# Purpose: Bound cold installed process startup and normal shutdown.
# Type: int. Units: seconds. Scope: one hosted smoke lifecycle.
# Consumers: verify_installation and the installed GUI lifecycle observers.
# Rationale: 60 accommodates cold setup and GUI loading on Windows runners.
INSTALLED_SMOKE_SECONDS = 60
# Purpose: Bound the complete legacy self-update helper install and relaunch.
# Type: int. Units: seconds. Scope: one isolated frozen-helper compatibility run.
# Consumers: exercise_frozen_update_helper. Rationale: Setup plus one Qt launch
# needs a larger budget than the ordinary startup-only smoke.
FROZEN_HELPER_UPDATE_SECONDS = 180
# Purpose: Bound one Windows PE ProductVersion query.
# Type: int. Units: seconds. Scope: one qualified executable or setup image.
# Consumers: installed_product_version. Rationale: A blocked shell query must
# not hang the hosted lifecycle report.
WINDOWS_QUERY_TIMEOUT_SECONDS = 20
# Purpose: Bound polling for one helper marker or owned relaunched process.
# Type: float. Units: seconds between observations. Scope: frozen helper smoke.
# Consumers: exercise_frozen_update_helper. Rationale: Avoid busy polling while
# preserving prompt failure detection on the hosted Windows desktop.
FROZEN_HELPER_POLL_SECONDS = 0.1
# Purpose: Allow a completed helper's terminal dialog to close normally.
# Type: float. Units: seconds. Scope: one frozen helper process.
# Consumers: exercise_frozen_update_helper. Rationale: The helper auto-closes
# success; failure shows an enabled Close button requiring a native request.
FROZEN_HELPER_DIALOG_GRACE_SECONDS = 10.0
# Purpose: Bound setup executable bytes copied into one old-helper session.
# Type: int. Units: bytes. Scope: one compatibility install ticket.
# Consumers: exercise_frozen_update_helper. Rationale: Match the updater's
# strict ticket ceiling without permitting an unbounded copy.
FROZEN_HELPER_SETUP_MAX_BYTES = 1024 * 1024 * 1024
# Purpose: Bound one title string read from a candidate desktop window.
# Type: int. Units: characters. Scope: one exact owned Qt window.
# Consumers: _window_title. Rationale: Product titles are short and native
# windows must not induce unbounded fixture allocations.
FROZEN_HELPER_WINDOW_TITLE_MAX_CHARS = 512
# Purpose: Permit exact image-path queries during native process observation.
# Type: int. Units: process access mask. Scope: one enumerated candidate PID.
# Consumers: _process_image_rows. Rationale: QueryFullProcessImageNameW needs
# limited query rights; synchronization verifies the same handle on query race.
_PROCESS_QUERY_LIMITED_INFORMATION = 0x00001000
# Purpose: Request one complete Tool Help process snapshot.
# Type: int. Units: snapshot flag. Scope: one candidate process observation.
# Consumers: _process_image_rows. Rationale: TH32CS_SNAPPROCESS includes the
# parent IDs needed to diagnose and constrain process ownership.
_PROCESS_SNAPSHOT_FLAG = 0x00000002
# Purpose: Recognize normal completion of Tool Help process enumeration.
# Type: int. Units: Win32 error code. Scope: one complete process snapshot.
# Consumers: _process_image_rows. Rationale: ERROR_NO_MORE_FILES is the documented
# terminal result for Process32FirstW/Process32NextW.
_PROCESS_ERROR_NO_MORE_FILES = 18
# Purpose: Bound a fresh snapshot after an enumerated candidate PID vanishes.
# Type: int. Units: complete snapshots. Scope: one image-path observation.
# Consumers: _process_image_rows. Rationale: Resolve one ordinary exit race while
# repeated unverifiable state remains fail-closed.
_PROCESS_SNAPSHOT_RETRIES = 2
# Purpose: Load Win32 window APIs only from the trusted native directory.
# Type: int. Units: Windows loader flag. Scope: hosted smoke window lookup.
# Consumers: request_window_close. Rationale: documented system-directory flag.
SYSTEM32_LIBRARY_FLAG = 0x800
# Purpose: Ask the owned test window to run its normal close event.
# Type: int. Units: Win32 window message. Scope: hosted smoke window.
# Consumers: request_window_close. Rationale: WM_CLOSE follows real user exit.
WM_CLOSE = 0x0010
# Native process ABI values. A wait-only handle observes ordinary close, and
# ERROR_INVALID_PARAMETER means the isolated GUI PID has already gone away.
_SYNCHRONIZE_PROCESS = 0x00100000
_WAIT_OBJECT_0 = 0
_ERROR_INVALID_PARAMETER = 87
# Purpose: Convert the hosted shutdown budget to the Windows wait API unit.
# Type: int. Units: milliseconds per second. Scope: owned GUI cleanup.
# Consumers: wait_for_desktop_exit. Rationale: Win32 waits use milliseconds.
_MILLISECONDS_PER_SECOND = 1000
# Purpose: Retain the final native setup operations for a failed hosted install.
# Type: int. Units: log lines. Scope: disposable fixture installations.
# Consumers: install_setup. Rationale: keeps the actionable Inno error bounded.
_FAILED_SETUP_LOG_LINES = 30
# Native ABI: WM_GETTEXT, SMTO_ABORTIFHUNG, and the text buffer for one dialog.
WM_GETTEXT = 0x000D
SMTO_ABORTIFHUNG = 0x0002
# Purpose: Preserve bounded native diagnostics from an owned smoke process.
# Type: int. Units: characters per control. Scope: frozen startup dialogs only.
# Consumers: installed_error_dialog. Rationale: 2048 covers narrow boot errors
# without retaining a large modal traceback or allocating an unbounded buffer.
INSTALLER_DIALOG_TEXT_CAPACITY = 2048
# Purpose: Keep a hung frozen process from blocking its diagnostic reader.
# Type: int. Units: milliseconds per Win32 request. Scope: owned static controls.
# Consumers: installed_error_dialog. Rationale: 150 is ample for a modal UI.
INSTALLER_DIALOG_TEXT_TIMEOUT_MS = 150
# Purpose: Let the owned desktop process the preceding native key chord.
# Type: float. Units: seconds. Scope: one hosted GUI input sequence.
# Consumers: send_installed_keys. Rationale: 0.15 spans several display turns.
INPUT_SETTLE_SECONDS = 0.15

# Win32 virtual key codes and INPUT ABI flags for the Settings fixture.
_VK_RETURN, _VK_SHIFT, _VK_CONTROL = 0x0D, 0x10, 0x11
_VK_UP, _VK_DOWN, _VK_B = 0x26, 0x28, 0x42
# Purpose: Navigate to the explicit last item in the native Qt controls.
# Type: int. Units: Win32 virtual key. Scope: installed Settings fixture.
# Consumers: send_installed_keys and Qt installer qualification.
# Rationale: Dedicated End is stable across current-row and scroll positions.
_VK_END = 0x23
_INPUT_KEYBOARD, _KEYEVENTF_EXTENDEDKEY, _KEYEVENTF_KEYUP = 1, 0x0001, 0x0002


class _KeyboardInput(ctypes.Structure):
    """Represent an aligned Win32 keyboard input record."""

    _fields_ = [
        ('virtual_key', wintypes.WORD), ('scan_code', wintypes.WORD),
        ('flags', wintypes.DWORD), ('time', wintypes.DWORD), ('extra', ctypes.c_size_t),
    ]


class _MouseInput(ctypes.Structure):
    """Preserve the size and alignment of the largest Win32 INPUT member."""

    _fields_ = [
        ('x', wintypes.LONG), ('y', wintypes.LONG), ('data', wintypes.DWORD),
        ('flags', wintypes.DWORD), ('time', wintypes.DWORD), ('extra', ctypes.c_size_t),
    ]


class _InputPayload(ctypes.Union):
    """Represent the keyboard and size-defining mouse alternatives of INPUT."""

    _fields_ = [('keyboard', _KeyboardInput), ('mouse', _MouseInput)]


class _InputRecord(ctypes.Structure):
    """Represent one Win32 INPUT event passed to SendInput."""

    _fields_ = [('kind', wintypes.DWORD), ('payload', _InputPayload)]


def collect_wheel_notices(directory: Path) -> None:
    """Copy the exact installed wheels' license texts outside the app archive.

    Args:
        directory (Path): New builder-owned directory for LGPL and third-party notices.
    Returns:
        None: Reproduces wheel-provided license texts with their original names.
    Raises:
        RuntimeError: A pinned distribution does not match the required version.
    """
    requirements = Path(__file__).with_name('requirements-qt.txt')
    pins = dict(line.split('==', 1) for line in requirements.read_text(encoding='utf-8').splitlines()
                if line and not line.startswith(('#', '-')) and '==' in line)
    # Windows Essentials wheels do not carry the complete LGPL/GPL text.
    # Include the verbatim Qt 6.10.3 source texts with any wheel notices.
    shutil.copytree(Path(__file__).with_name('licenses') / 'qt', directory)
    for name in ('PySide6-Essentials', 'shiboken6'):
        package = distribution(name)
        if package.version != pins.get(name):
            raise RuntimeError('Qt build package does not match its source pin: ' + name)
        notices = directory / name
        for entry in package.files or ():
            if not any(part.lower().startswith(('license', 'copying', 'notice')) for part in entry.parts):
                continue
            source = Path(package.locate_file(entry))
            if not source.is_file():
                continue
            destination = notices.joinpath(*entry.parts)
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(source, destination)


def installed_window(pid: int) -> int | None:
    """Find a visible native window of the exact installed process.

    Args:
        pid (int): Isolated installed process previously started by this fixture.
    Returns:
        int | None: A visible native HWND or None when none is present.
    """
    user = ctypes.WinDLL('user32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    enum_callback = ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)
    user.EnumWindows.argtypes = [enum_callback, wintypes.LPARAM]
    user.EnumWindows.restype = wintypes.BOOL
    user.GetWindowThreadProcessId.argtypes = [wintypes.HWND, ctypes.POINTER(wintypes.DWORD)]
    user.IsWindowVisible.argtypes = [wintypes.HWND]
    result: int | None = None

    @enum_callback
    def find(window: int, _data: int) -> bool:
        """Select one visible window owned by the exact fixture PID.

        Args:
            window (int): Current top-level HWND from the native enumerator.
            _data (int): Unused LPARAM required by EnumWindows.
        Returns:
            bool: Continue until a visible window of the fixture process is found.
        """
        nonlocal result
        owner = wintypes.DWORD()
        user.GetWindowThreadProcessId(window, ctypes.byref(owner))
        if owner.value == pid and user.IsWindowVisible(window):
            result = window
        return result is None

    user.EnumWindows(find, 0)
    return result


def request_window_close(pid: int) -> bool:
    """Post normal close to the exact installed fixture process.

    Args:
        pid (int): Isolated installed application or helper process.
    Returns:
        bool: The native window accepted the request.
    """
    window = installed_window(pid)
    if window is None:
        return False
    user = ctypes.WinDLL('user32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    user.PostMessageW.argtypes = [wintypes.HWND, wintypes.UINT, wintypes.WPARAM, wintypes.LPARAM]
    return bool(user.PostMessageW(window, WM_CLOSE, 0, 0))


def installed_error_dialog(pid: int) -> str:
    """Read a native error box belonging to the isolated smoke process.

    Args:
        pid (int): Native process ID of the fresh, config-free smoke run.
    Returns:
        str: Bounded dialog text or an empty string when no dialog is visible.
    """
    window = installed_window(pid)
    if window is None:
        return ''
    user = ctypes.WinDLL('user32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    callback = ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)
    user.EnumChildWindows.argtypes = [wintypes.HWND, callback, wintypes.LPARAM]
    user.GetWindowTextW.argtypes = [wintypes.HWND, wintypes.LPWSTR, ctypes.c_int]
    user.SendMessageTimeoutW.argtypes = [
        wintypes.HWND, wintypes.UINT, wintypes.WPARAM, wintypes.LPARAM,
        wintypes.UINT, wintypes.UINT, ctypes.POINTER(ctypes.c_size_t),
    ]
    title = ctypes.create_unicode_buffer(INSTALLER_DIALOG_TEXT_CAPACITY)
    user.GetWindowTextW(window, title, len(title))
    paragraphs = [title.value] if title.value else []

    @callback
    def read_text(control: int, _unused: int) -> bool:
        """Collect one system-marshaled native control caption.

        Args:
            control (int): HWND of a child control of the owned window.
            _unused (int): Unused native enumerator context.
        Returns:
            bool: True to enumerate remaining dialog controls.
        """
        buffer = ctypes.create_unicode_buffer(INSTALLER_DIALOG_TEXT_CAPACITY)
        length = ctypes.c_size_t()
        accepted = user.SendMessageTimeoutW(
            control, WM_GETTEXT, len(buffer), ctypes.addressof(buffer),
            SMTO_ABORTIFHUNG, INSTALLER_DIALOG_TEXT_TIMEOUT_MS, ctypes.byref(length),
        )
        if accepted and length.value and buffer.value:
            paragraphs.append(buffer.value)
        return True

    user.EnumChildWindows(window, read_text, 0)
    return '\n'.join(paragraphs)[:INSTALLER_DIALOG_TEXT_CAPACITY]


def send_installed_keys(pid: int, keys: tuple[int, ...]) -> None:
    """Send a keyboard chord only when the fixture owns the foreground window.

    Args:
        pid (int): Actual effective desktop process of the disposable fixture.
        keys (tuple[int, ...]): Fixed virtual keys in modifier-first order.
    Returns:
        None: The desktop accepted the complete down/up sequence.
    Raises:
        RuntimeError: The owned GUI is absent, cannot be focused or rejects input.
    """
    user = ctypes.WinDLL('user32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    user.GetForegroundWindow.restype = wintypes.HWND
    user.SetForegroundWindow.argtypes = [wintypes.HWND]
    user.GetWindowThreadProcessId.argtypes = [wintypes.HWND, ctypes.POINTER(wintypes.DWORD)]
    user.SendInput.argtypes = [wintypes.UINT, ctypes.POINTER(_InputRecord), ctypes.c_int]
    user.SendInput.restype = wintypes.UINT
    owner = wintypes.DWORD()
    user.GetWindowThreadProcessId(user.GetForegroundWindow(), ctypes.byref(owner))
    if owner.value != pid:
        window = installed_window(pid)
        if window is None:
            raise RuntimeError('The hosted Settings window is not visible.')
        user.SetForegroundWindow(window)
        time.sleep(INPUT_SETTLE_SECONDS)
        user.GetWindowThreadProcessId(user.GetForegroundWindow(), ctypes.byref(owner))
        if owner.value != pid:
            raise RuntimeError('The hosted Settings window could not receive foreground input.')
    # Distinguish the dedicated navigation keys from the numeric keypad.
    sequence = [
        (key, _KEYEVENTF_EXTENDEDKEY if key in (_VK_UP, _VK_DOWN, _VK_END) else 0)
        for key in keys
    ]
    sequence.extend((key, flags | _KEYEVENTF_KEYUP) for key, flags in reversed(tuple(sequence)))
    events = (_InputRecord * len(sequence))(*(
        _InputRecord(_INPUT_KEYBOARD, _InputPayload(keyboard=_KeyboardInput(key, 0, flags, 0, 0)))
        for key, flags in sequence
    ))
    if user.SendInput(len(events), events, ctypes.sizeof(_InputRecord)) != len(events):
        raise RuntimeError('The hosted Settings control did not receive native input.')
    time.sleep(INPUT_SETTLE_SECONDS)


def wait_for_desktop_exit(pid: int) -> None:
    """Wait for the exact hosted GUI to unload its application runtime.

    Args:
        pid (int): Recently observed GUI PID in the fixture-owned profile.
    Returns:
        None: The native process is gone and its image can be replaced.
    Raises:
        OSError: Opening a wait-only handle to a live process failed.
        RuntimeError: The owned process did not exit within its hosted budget.
    """
    kernel = ctypes.WinDLL('kernel32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    kernel.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
    kernel.OpenProcess.restype = wintypes.HANDLE
    kernel.WaitForSingleObject.argtypes = [wintypes.HANDLE, wintypes.DWORD]
    kernel.WaitForSingleObject.restype = wintypes.DWORD
    kernel.CloseHandle.argtypes = [wintypes.HANDLE]
    kernel.CloseHandle.restype = wintypes.BOOL
    handle = kernel.OpenProcess(_SYNCHRONIZE_PROCESS, False, pid)
    if not handle:
        error = ctypes.get_last_error()
        if error == _ERROR_INVALID_PARAMETER:
            return
        raise ctypes.WinError(error)
    try:
        if kernel.WaitForSingleObject(handle, INSTALLED_SMOKE_SECONDS * _MILLISECONDS_PER_SECOND) != _WAIT_OBJECT_0:
            raise RuntimeError('The hosted desktop process did not finish unloading its image.')
    finally:
        kernel.CloseHandle(handle)


def _process_image_rows(executable: Path) -> tuple[int, ...]:
    """Snapshot PIDs whose native image matches executable.

    Args:
        executable (Path): Exact candidate launcher image to identify.
    Returns:
        tuple[int, ...]: Matching PIDs from one complete Tool Help process
            snapshot.
    Raises:
        OSError: Snapshot, enumeration, process access or image verification
            failed while a matching process may still be alive.
    """
    class ProcessEntry(ctypes.Structure):
        """Represent the pointer-aligned PROCESSENTRY32W record."""

        _fields_ = [
            ('size', wintypes.DWORD), ('usage', wintypes.DWORD),
            ('pid', wintypes.DWORD), ('heap', ctypes.c_size_t),
            ('module', wintypes.DWORD), ('threads', wintypes.DWORD),
            ('parent', wintypes.DWORD), ('priority', wintypes.LONG),
            ('flags', wintypes.DWORD), ('exe', wintypes.WCHAR * 260),
        ]

    kernel = ctypes.WinDLL('kernel32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    kernel.CreateToolhelp32Snapshot.argtypes = [wintypes.DWORD, wintypes.DWORD]
    kernel.CreateToolhelp32Snapshot.restype = wintypes.HANDLE
    kernel.Process32FirstW.argtypes = [wintypes.HANDLE, ctypes.POINTER(ProcessEntry)]
    kernel.Process32FirstW.restype = wintypes.BOOL
    kernel.Process32NextW.argtypes = [wintypes.HANDLE, ctypes.POINTER(ProcessEntry)]
    kernel.Process32NextW.restype = wintypes.BOOL
    kernel.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
    kernel.OpenProcess.restype = wintypes.HANDLE
    kernel.QueryFullProcessImageNameW.argtypes = [
        wintypes.HANDLE, wintypes.DWORD, wintypes.LPWSTR,
        ctypes.POINTER(wintypes.DWORD),
    ]
    kernel.QueryFullProcessImageNameW.restype = wintypes.BOOL
    kernel.WaitForSingleObject.argtypes = [wintypes.HANDLE, wintypes.DWORD]
    kernel.WaitForSingleObject.restype = wintypes.DWORD
    kernel.CloseHandle.argtypes = [wintypes.HANDLE]
    kernel.CloseHandle.restype = wintypes.BOOL
    expected = os.path.normcase(os.path.abspath(executable))
    for snapshot_number in range(_PROCESS_SNAPSHOT_RETRIES):
        snapshot = kernel.CreateToolhelp32Snapshot(_PROCESS_SNAPSHOT_FLAG, 0)
        if snapshot == ctypes.c_void_p(-1).value:
            raise ctypes.WinError(ctypes.get_last_error())
        rows: list[int] = []
        retry_snapshot = False
        try:
            entry = ProcessEntry()
            entry.size = ctypes.sizeof(entry)
            more = kernel.Process32FirstW(snapshot, ctypes.byref(entry))
            if not more:
                error = ctypes.get_last_error()
                if error == _PROCESS_ERROR_NO_MORE_FILES:
                    return ()
                raise ctypes.WinError(error)
            while more:
                if entry.exe.casefold() == executable.name.casefold():
                    handle = kernel.OpenProcess(
                        _PROCESS_QUERY_LIMITED_INFORMATION | _SYNCHRONIZE_PROCESS,
                        False, entry.pid,
                    )
                    if not handle:
                        error = ctypes.get_last_error()
                        if error == _ERROR_INVALID_PARAMETER:
                            retry_snapshot = True
                            break
                        raise ctypes.WinError(error)
                    try:
                        buffer = ctypes.create_unicode_buffer(32768)
                        length = wintypes.DWORD(len(buffer))
                        if not kernel.QueryFullProcessImageNameW(
                            handle, 0, buffer, ctypes.byref(length),
                        ):
                            error = ctypes.get_last_error()
                            if kernel.WaitForSingleObject(handle, 0) == _WAIT_OBJECT_0:
                                more = kernel.Process32NextW(snapshot, ctypes.byref(entry))
                                continue
                            raise ctypes.WinError(error)
                        actual = os.path.normcase(os.path.abspath(buffer.value))
                        if actual == expected:
                            rows.append(int(entry.pid))
                    finally:
                        kernel.CloseHandle(handle)
                more = kernel.Process32NextW(snapshot, ctypes.byref(entry))
            if retry_snapshot:
                if snapshot_number + 1 < _PROCESS_SNAPSHOT_RETRIES:
                    continue
                raise ctypes.WinError(_ERROR_INVALID_PARAMETER)
            error = ctypes.get_last_error()
            if error != _PROCESS_ERROR_NO_MORE_FILES:
                raise ctypes.WinError(error)
            return tuple(rows)
        finally:
            kernel.CloseHandle(snapshot)
    raise ctypes.WinError(_ERROR_INVALID_PARAMETER)


def installed_product_version(executable: Path) -> str:
    """Read an exact PE ProductVersion using the hosted Windows shell API.

    Args:
        executable (Path): Candidate executable or authenticated setup image.
    Returns:
        str: Canonical three-part ProductVersion from the PE resource.
    Raises:
        RuntimeError: PowerShell could not read a valid three-part version.
    """
    command = (
        "(Get-Item -LiteralPath '" + str(executable).replace("'", "''")
        + "').VersionInfo.ProductVersion"
    )
    try:
        value = subprocess.run(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', command],
            check=True, capture_output=True, text=True,
            timeout=WINDOWS_QUERY_TIMEOUT_SECONDS,
        ).stdout.strip()
    except (OSError, subprocess.SubprocessError):
        raise RuntimeError('The Windows PE version could not be verified.') from None
    version = '.'.join(value.split('.')[:3])
    if re.fullmatch(r'\d+\.\d+\.\d+', version) is None:
        raise RuntimeError('The Windows PE version is not canonical.')
    return version


def _window_title(pid: int) -> str:
    """Read the bounded title of one visible window owned by pid.

    Args:
        pid (int): Exact candidate process selected by a fresh image-path snapshot.
    Returns:
        str: Visible window title, or an empty string when no window exists.
    """
    window = installed_window(pid)
    if window is None:
        return ''
    user = ctypes.WinDLL('user32.dll', use_last_error=True, winmode=SYSTEM32_LIBRARY_FLAG)
    user.GetWindowTextW.argtypes = [wintypes.HWND, wintypes.LPWSTR, ctypes.c_int]
    user.GetWindowTextW.restype = ctypes.c_int
    title = ctypes.create_unicode_buffer(FROZEN_HELPER_WINDOW_TITLE_MAX_CHARS)
    length = user.GetWindowTextW(window, title, len(title))
    return title.value[:max(0, length)]


class FrozenHelperDiagnostics:
    """Keep process observations and fixed operation names for a failed fixture."""

    def __init__(self) -> None:
        """Start an empty observation without reading any process or local file.

        Returns:
            None: Allocates memory for the fixture's known phases.
        """
        self.started: float | None = None
        self.failed: float | None = None
        self.failed_utc: str | None = None
        self.operations: list[dict[str, JsonValue]] = []
        self.process: dict[str, JsonValue] = {}
        self.setup: dict[str, JsonValue] = {}
        self.cleanup_failure: tuple[str, Exception] | None = None

    def mark(self, operation: str) -> None:
        """Record one static operation label immediately before its attempt.

        Args:
            operation (str): Fixed label identifying the operation and its owned object.
        Returns:
            None: Records monotonic elapsed seconds without emitting output.
        """
        now = time.monotonic()
        if self.started is None:
            self.started = now
        self.operations.append({'operation': operation, 'elapsed_seconds': now - self.started})

    def capture_failure_time(self) -> None:
        """Record both clocks when the first qualification failure reaches its owner.

        Returns:
            None: Records an elapsed time endpoint and its UTC correlation timestamp.
        """
        self.failed = time.monotonic()
        self.failed_utc = datetime.now(timezone.utc).isoformat(timespec='milliseconds').replace('+00:00', 'Z')


def exercise_frozen_update_helper(
    installed_executable: Path, predecessor_version: str,
    candidate_setup: Path, target_version: str,
    environment: dict[str, str], work: Path, *,
    diagnostics: FrozenHelperDiagnostics | None = None,
) -> None:
    """Run an installed predecessor's real helper through an isolated update.

    The fixture stages the exact registered onedir predecessor into the same
    private session shape used by self-update, admits it through ``ready`` and
    ``proceed``, and lets that frozen helper install the candidate. The
    candidate restart is accepted only when its visible Qt window belongs to
    the exact registered image, which was absent before the helper launched,
    and its PE version matches the isolated installation. The fixture then
    requests normal window close and waits for complete snapshots to show that
    no process for the exact candidate image remains.

    Args:
        installed_executable (Path): Exact registered predecessor launcher
            already installed beneath the disposable qualification work root.
        predecessor_version (str): Expected predecessor PE product version.
        candidate_setup (Path): Authenticated candidate Inno Setup executable.
        target_version (str): Expected candidate PE product version.
        environment (dict[str, str]): System-only environment with isolated
            APPDATA and LOCALAPPDATA roots beneath the work directory.
        work (Path): Existing qualification root containing the isolated
            installation and APPDATA/LOCALAPPDATA fixture profiles.
        diagnostics (FrozenHelperDiagnostics | None): Optional memory-only
            phase and owned process observations for a failure report.
    Returns:
        None: The exact helper completed Setup, relaunched the verified
            installation and the candidate process closed normally.
    Raises:
        OSError: Native process observation, filesystem staging or process
            launch failed.
        RuntimeError: The old helper, candidate Setup or owned Qt lifecycle
            failed its bounded verification.
        ValueError: Inputs are not confined to the disposable work directory.
    """
    observed = diagnostics if diagnostics is not None else FrozenHelperDiagnostics()
    observed.mark('validate-disposable-setup-launcher-and-profile-paths')
    if os.name != 'nt':
        raise RuntimeError('Frozen helper compatibility requires Windows.')
    root = Path(work).resolve()
    executable = Path(installed_executable).resolve(strict=True)
    setup = Path(candidate_setup).resolve(strict=True)
    if not root.is_dir() or not executable.is_relative_to(root):
        raise ValueError('Predecessor is outside the disposable qualification root.')
    if (executable.name != 'PHPGalleryUploader.exe' or not executable.is_file()
            or not setup.is_file()):
        raise ValueError('Frozen helper inputs are not the expected application files.')
    if (re.fullmatch(r'\d+\.\d+\.\d+', predecessor_version) is None
            or re.fullmatch(r'\d+\.\d+\.\d+', target_version) is None):
        raise ValueError('Frozen helper versions are not canonical.')
    if any(not Path(environment.get(name, '')).is_absolute()
           for name in ('APPDATA', 'LOCALAPPDATA')):
        raise ValueError('Frozen helper profiles are not isolated absolute paths.')
    for name in ('APPDATA', 'LOCALAPPDATA'):
        if not Path(environment[name]).resolve().is_relative_to(root):
            raise ValueError('Frozen helper profile escapes the qualification root.')
    observed.mark('read-installed-predecessor-pe-version')
    if installed_product_version(executable) != predecessor_version:
        raise RuntimeError('The registered predecessor version does not match.')
    observed.mark('read-candidate-setup-pe-version')
    if installed_product_version(setup) != target_version:
        raise RuntimeError('The candidate setup version does not match.')
    observed.mark('probe-installed-predecessor-process-absence')
    existing_pids = _process_image_rows(executable)
    observed.process['predecessor_process_count'] = len(existing_pids)
    if existing_pids:
        raise RuntimeError('The disposable predecessor is already running.')

    helper_environment = dict(environment)
    helper_environment['PYINSTALLER_RESET_ENVIRONMENT'] = '1'
    session_id = uuid4().hex
    updates = Path(helper_environment['LOCALAPPDATA']) / APP_PROFILE_NAME / 'updates'
    observed.mark('create-owned-updates-directory')
    updates.mkdir(parents=True, exist_ok=True)
    session = updates / session_id
    observed.mark('create-owned-update-session-directory')
    session.mkdir()
    setup_copy = session / 'setup.exe'
    observed.mark('read-source-setup-size-and-hash')
    setup_size = setup.stat().st_size
    observed.setup['source_bytes'] = setup_size
    if not 0 < setup_size <= FROZEN_HELPER_SETUP_MAX_BYTES:
        raise RuntimeError('The candidate setup exceeds the frozen helper ticket bound.')
    with setup.open('rb') as source:
        digest = hashlib.file_digest(source, 'sha256').hexdigest()
    observed.mark('copy-setup-to-owned-session')
    shutil.copyfile(setup, setup_copy)
    observed.mark('verify-owned-staged-setup-bytes')
    with setup_copy.open('rb') as staged:
        staged_digest = hashlib.file_digest(staged, 'sha256').hexdigest()
    if setup_copy.stat().st_size != setup_size or staged_digest != digest:
        raise RuntimeError('The staged candidate setup changed during copying.')
    observed.setup['staged_copy_verified'] = True
    helper_path = session / 'helper.exe'
    observed.mark('stage-frozen-predecessor-helper-runtime')
    stage_update_helper_runtime(executable, helper_path)
    observed.setup['helper_runtime_staged'] = True
    ticket_path = session / 'ticket.json'
    observed.mark('write-owned-helper-ticket')
    ticket_path.write_text(json.dumps({
        'session_id': session_id,
        'target_version': target_version,
        'expected_sha256': digest,
        'expected_size': setup_size,
        'installer_path': str(setup_copy.resolve()),
        'installed_executable': str(executable),
        'schema': 1,
        'resume_capture': False,
    }), encoding='utf-8')
    observed.setup['helper_ticket_written'] = True

    helper_process: subprocess.Popen[bytes] | None = None
    closed_normally = False
    try:
        observed.mark('launch-owned-frozen-helper')
        try:
            helper_process = subprocess.Popen(
                [str(helper_path), '--self-update-helper', str(ticket_path)],
                cwd=str(session), env=helper_environment,
                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
            )
        except OSError as error:
            raise RuntimeError(
                'The exact frozen predecessor helper could not be started.'
            ) from error
        observed.process['helper_pid'] = helper_process.pid
        deadline = time.monotonic() + FROZEN_HELPER_UPDATE_SECONDS
        ready = session / 'ready'
        completed = session / 'completed'
        observed.mark('wait-for-owned-helper-ready-marker')
        while not ready.is_file() and time.monotonic() < deadline:
            exit_code = helper_process.poll()
            observed.process['helper_last_observed_exit_code'] = exit_code
            if exit_code is not None:
                raise RuntimeError('The frozen predecessor helper exited before readiness.')
            time.sleep(FROZEN_HELPER_POLL_SECONDS)
        if not ready.is_file():
            raise RuntimeError('The frozen predecessor helper readiness timed out.')
        observed.mark('write-owned-helper-proceed-marker')
        (session / 'proceed').write_text('1', encoding='ascii')
        observed.mark('wait-for-owned-helper-completed-marker')
        while not completed.is_file() and time.monotonic() < deadline:
            exit_code = helper_process.poll()
            observed.process['helper_last_observed_exit_code'] = exit_code
            if exit_code is not None:
                raise RuntimeError('The frozen predecessor helper exited before completion.')
            time.sleep(FROZEN_HELPER_POLL_SECONDS)
        if not completed.is_file():
            raise RuntimeError('The frozen predecessor helper update timed out.')
        remaining = max(
            FROZEN_HELPER_POLL_SECONDS,
            min(FROZEN_HELPER_DIALOG_GRACE_SECONDS, deadline - time.monotonic()),
        )
        observed.mark('wait-for-owned-helper-normal-exit')
        try:
            helper_exit = helper_process.wait(timeout=remaining)
        except subprocess.TimeoutExpired:
            observed.mark('request-owned-helper-dialog-close')
            request_window_close(helper_process.pid)
            observed.mark('wait-for-owned-helper-exit-after-close')
            helper_exit = helper_process.wait(
                timeout=max(
                    FROZEN_HELPER_POLL_SECONDS, deadline - time.monotonic(),
                ),
            )
        observed.process['helper_last_observed_exit_code'] = helper_exit
        if helper_exit != 0:
            observed.mark('read-owned-setup-refusal-log')
            refusal = read_setup_refusal(session / 'setup.log')
            observed.setup['refusal'] = refusal
            if refusal:
                raise RuntimeError(f'The frozen helper reached a Setup refusal: {refusal}.')
            raise RuntimeError(
                f'The frozen predecessor helper exited with code {helper_exit}.'
            )
        observed.mark('read-replaced-launcher-pe-version')
        if installed_product_version(executable) != target_version:
            raise RuntimeError('The frozen helper did not install the candidate version.')

        visible_pid: int | None = None
        title_deadline = min(deadline, time.monotonic() + INSTALLED_SMOKE_SECONDS)
        observed.mark('observe-replaced-launcher-and-owned-qt-window')
        while time.monotonic() < title_deadline:
            candidate_pids = set(_process_image_rows(executable))
            observed.process['candidate_last_observed_process_count'] = len(candidate_pids)
            for pid in sorted(candidate_pids):
                observed.process['candidate_last_window_query_pid'] = pid
                if _window_title(pid) == f'PHP Gallery uploader {target_version}':
                    visible_pid = pid
                    break
            if visible_pid is not None:
                break
            time.sleep(FROZEN_HELPER_POLL_SECONDS)
        if visible_pid is None:
            raise RuntimeError('The candidate Qt process did not reach its visible window.')
        observed.process['candidate_visible_window_pid'] = visible_pid
        observed.mark('request-owned-candidate-window-close')
        if not request_window_close(visible_pid):
            raise RuntimeError('The owned candidate window rejected normal close.')
        observed.mark('wait-for-owned-candidate-process-exit')
        while time.monotonic() < deadline:
            candidate_pids = set(_process_image_rows(executable))
            observed.process['candidate_last_observed_process_count'] = len(candidate_pids)
            if not candidate_pids:
                closed_normally = True
                break
            time.sleep(FROZEN_HELPER_POLL_SECONDS)
        if not closed_normally:
            raise RuntimeError('The candidate process tree did not close normally.')
    except Exception:
        observed.capture_failure_time()
        raise
    finally:
        if not closed_normally:
            cleanup_operation = 'probe-owned-candidate-processes-for-cleanup'
            try:
                cleanup_deadline = (
                    time.monotonic() + FROZEN_HELPER_DIALOG_GRACE_SECONDS
                )
                while time.monotonic() < cleanup_deadline:
                    cleanup_operation = 'probe-owned-candidate-processes-for-cleanup'
                    try:
                        current_pids = set(_process_image_rows(executable))
                    except OSError as cleanup_error:
                        observed.cleanup_failure = (cleanup_operation, cleanup_error)
                        break
                    if not current_pids:
                        break
                    cleanup_operation = 'request-owned-candidate-close-during-cleanup'
                    for pid in current_pids:
                        request_window_close(pid)
                    time.sleep(FROZEN_HELPER_POLL_SECONDS)
                cleanup_operation = 'probe-owned-helper-exit-during-cleanup'
                if helper_process is not None and helper_process.poll() is None:
                    cleanup_operation = 'request-owned-helper-close-during-cleanup'
                    request_window_close(helper_process.pid)
                    cleanup_operation = 'wait-for-owned-helper-exit-during-cleanup'
                    try:
                        helper_process.wait(timeout=FROZEN_HELPER_DIALOG_GRACE_SECONDS)
                    except subprocess.TimeoutExpired as cleanup_error:
                        observed.cleanup_failure = (cleanup_operation, cleanup_error)
            except Exception as cleanup_error:
                if observed.failed is None:
                    raise
                observed.cleanup_failure = (cleanup_operation, cleanup_error)


def observe_qt_start(
    executable: Path, profile: Path, environment: dict[str, str], *,
    version: str, diagnostic_directory: Path | None = None,
    local_profile: Path | None = None,
    child_option: str = QT_CHILD_OPTION,
    startup_directory_variable: str = QT_STARTUP_DIRECTORY,
) -> float:
    """Exercise first rendered readiness and ordinary close after setup.

    Args:
        executable (Path): Installed application providing the requested Qt frontend.
        profile (Path): Unrelated fixture profile root for this exact attempt.
        environment (dict[str, str]): Isolated builder subprocess environment.
        version (str): Expected version read from this installed executable.
        diagnostic_directory (Path | None): Optional retained artifact directory.
        local_profile (Path | None): Optional isolated LOCALAPPDATA root.
        child_option (str): Versioned Qt-child option expected by the binary.
        startup_directory_variable (str): Versioned private handshake variable.
    Returns:
        float: Elapsed seconds to readiness.
    Raises:
        RuntimeError: Incorrect readiness, premature exit or unclean shutdown.
    """
    attempt_id = uuid4().hex
    # Each installed launch gets a fresh control directory, matching the
    # production supervisor's one-directory-per-child lifetime. This keeps
    # prior responses as evidence while preventing stale nonce reuse.
    handshake = profile / 'handshake' / attempt_id
    handshake.mkdir(parents=True, exist_ok=True)
    response = handshake / QT_STARTUP_RESPONSE
    config = profile / 'fixture.json'
    # The real default hides ordinary window close in the tray. This fixture
    # chooses the visible ordinary-exit behavior to test worker teardown.
    config.write_text(json.dumps({'close_to_tray': False, 'start_with_windows': False}), encoding='utf-8')
    nonce = uuid4().hex
    child_environment = {
        **environment, startup_directory_variable: str(handshake),
        'APPDATA': str(profile),
        'LOCALAPPDATA': str(local_profile or profile / 'local'),
        'PYINSTALLER_RESET_ENVIRONMENT': '1',
    }
    log_path = profile / APP_PROFILE_NAME / 'watcher.log'
    try:
        startup_log_start = log_path.stat().st_size
    except OSError:
        startup_log_start = 0
    started = time.monotonic()
    diagnostic: dict[str, object] = {
        'schema_version': 1,
        'attempt_id': attempt_id,
        'executable': str(executable.resolve()),
        'version': version,
        'child_option': child_option,
        'startup_directory_variable': startup_directory_variable,
        'startup_directory': str(handshake.resolve()),
        'response_path': str(response.resolve()),
        'pid': None,
        'poll_count': 0,
        'elapsed_seconds': 0.0,
        'response_present': False,
        'response_nonce_matches': None,
        'response_state': None,
        'response_reason': None,
        'process_returncode': None,
        'close_requested': False,
        'result': 'starting',
        'error_type': None,
        'error': None,
        'child_output_tail': '',
        'startup_log_tail': '',
    }
    child: subprocess.Popen[bytes] | None = None
    output_tail = bytearray()
    output_thread: threading.Thread | None = None
    output_lock = threading.Lock()
    secret_values = tuple(
        value for key, value in child_environment.items()
        if re.search(r'token|secret|password|api[_-]?key', key, flags=re.IGNORECASE)
        and value
    )

    def retain_child_output() -> None:
        """Drain the native child's pipe while retaining only a bounded tail.

        Returns:
            None: Prevents a full pipe from stalling startup and bounds evidence.
        """
        if child is None or child.stdout is None:
            return
        while True:
            chunk = child.stdout.read(4096)
            if not chunk:
                return
            with output_lock:
                output_tail.extend(chunk)
                overflow = len(output_tail) - STARTUP_DIAGNOSTIC_TEXT_MAX_BYTES
                if overflow > 0:
                    del output_tail[:overflow]

    def capture_response() -> tuple[bool, bool | None, str | None, str | None]:
        """Read only bounded, allowlisted fields from this attempt's response.

        Returns:
            tuple[bool, bool | None, str | None, str | None]: Presence, nonce
                match, allowlisted state and allowlisted refusal reason.
        """
        if not response.is_file():
            return False, None, None, None
        try:
            with response.open('rb') as source:
                raw_response = source.read(4097)
            if len(raw_response) > 4096:
                return True, False, 'invalid', None
            document = json.loads(raw_response.decode('utf-8'))
        except (OSError, UnicodeDecodeError, json.JSONDecodeError):
            return True, False, 'invalid', None
        if not isinstance(document, dict):
            return True, False, 'invalid', None
        nonce_matches = document.get('nonce') == nonce
        state_value = document.get('state')
        state = state_value if state_value in ('ready', 'activated', 'refused') else 'invalid'
        reason_value = document.get('reason')
        reason = reason_value if reason_value in ('startup_failed', 'dependency_missing') else None
        return True, nonce_matches, state, reason

    def retain_diagnostic() -> None:
        """Write bounded, credential-redacted evidence for this exact launch.

        Returns:
            None: Retains one JSON file in the supplied audit artifact directory.
        Raises:
            OSError: The hosted audit cannot preserve its startup evidence.
            RuntimeError: The bounded diagnostic exceeded its fixed report ceiling.
        """
        diagnostic['elapsed_seconds'] = max(0.0, time.monotonic() - started)
        if child is not None:
            diagnostic['process_returncode'] = child.poll()
            if output_thread is not None:
                output_thread.join(timeout=INSTALLED_SMOKE_SECONDS)
            if child.stdout is not None:
                child.stdout.close()
                if output_thread is not None and output_thread.is_alive():
                    output_thread.join(timeout=1.0)
        with output_lock:
            child_text = bytes(output_tail).decode('utf-8', errors='replace')
        diagnostic['child_output_tail'] = redact_text(
            child_text, secrets=secret_values, redact_paths=True,
        )
        try:
            current_log_size = log_path.stat().st_size
            log_floor = startup_log_start if current_log_size >= startup_log_start else 0
            first_byte = max(log_floor, current_log_size - STARTUP_DIAGNOSTIC_TEXT_MAX_BYTES)
            with log_path.open('rb') as source:
                source.seek(first_byte)
                raw_log = source.read(STARTUP_DIAGNOSTIC_TEXT_MAX_BYTES)
        except OSError:
            raw_log = b''
        log_text = raw_log.decode('utf-8', errors='replace')
        diagnostic['startup_log_tail'] = redact_text(
            log_text, secrets=secret_values, redact_paths=True,
        )
        target = diagnostic_directory or profile / 'startup-diagnostics'
        target.mkdir(parents=True, exist_ok=True)
        suffix = re.sub(r'[^A-Za-z0-9._-]', '_', version)
        diagnostic_path = target / f'startup-attempt-{suffix}-{attempt_id}.json'
        encoded = (json.dumps(diagnostic, sort_keys=True, indent=2) + '\n').encode('utf-8')
        if len(encoded) > STARTUP_DIAGNOSTIC_MAX_BYTES:
            raise RuntimeError('Qt startup diagnostic exceeded its size limit.')
        summary = {
            key: diagnostic[key] for key in (
                'version', 'pid', 'poll_count', 'elapsed_seconds',
                'response_present', 'response_nonce_matches', 'response_state',
                'response_reason', 'process_returncode', 'result', 'error_type',
            )
        }
        print('Qt startup outcome: ' + json.dumps(summary, sort_keys=True), flush=True)
        diagnostic_path.write_bytes(encoded)
        print(f'Qt startup diagnostic retained: {diagnostic_path}', flush=True)

    try:
        child = subprocess.Popen(
            [str(executable), '--config', str(config), child_option, nonce],
            cwd=executable.parent, env=child_environment,
            stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
        )
        diagnostic['pid'] = child.pid
        output_thread = threading.Thread(target=retain_child_output, daemon=True)
        output_thread.start()
        while time.monotonic() - started < INSTALLED_SMOKE_SECONDS:
            diagnostic['poll_count'] = int(diagnostic['poll_count']) + 1
            present, nonce_matches, state, reason = capture_response()
            diagnostic['response_present'] = present
            diagnostic['response_nonce_matches'] = nonce_matches
            diagnostic['response_state'] = state
            diagnostic['response_reason'] = reason
            if present and nonce_matches is not True:
                message = (
                    'Frozen Qt smoke received an invalid startup response.'
                    if state == 'invalid'
                    else 'Frozen Qt smoke received a foreign startup response.'
                )
                raise RuntimeError(message)
            if nonce_matches and state in ('activated', 'refused'):
                raise RuntimeError(
                    'The installed Qt process reported non-ready startup state: '
                    + str(state) + (':' + str(reason) if reason else '') + '.',
                )
            if nonce_matches and state == 'ready':
                elapsed = time.monotonic() - started
                print(f'Frozen Qt rendered its first scene in {elapsed:.2f}s.', flush=True)
                if not request_window_close(child.pid):
                    raise RuntimeError('The installed Qt window could not be closed.')
                diagnostic['close_requested'] = True
                if child.wait(timeout=INSTALLED_SMOKE_SECONDS) != 0:
                    raise RuntimeError('The installed Qt window did not close normally.')
                diagnostic['result'] = 'ready_closed'
                return elapsed
            if child.poll() is not None:
                diagnostic['result'] = 'exited_before_ready'
                raise RuntimeError(f'The installed Qt process exited before readiness ({child.returncode}).')
            time.sleep(QT_STARTUP_POLL_SECONDS)
        diagnostic['result'] = 'startup_timeout'
        raise RuntimeError('The installed Qt process did not complete startup within the hosted budget.')
    except Exception as error:
        if diagnostic['result'] == 'starting':
            diagnostic['result'] = 'failure'
        diagnostic['error_type'] = type(error).__name__
        diagnostic['error'] = redact_text(
            str(error), secrets=secret_values, redact_paths=True,
        )
        raise
    finally:
        if child is not None and child.poll() is None:
            child.kill()
            child.wait(timeout=INSTALLED_SMOKE_SECONDS)
        retain_diagnostic()


def verify_qt_replacement(
    executable: Path, work: Path, environment: dict[str, str], *, version: str,
    diagnostic_directory: Path | None = None,
) -> None:
    """Start the installed application with a byte-distinct ABI-compatible library.

    Args:
        executable (Path): Common application executable under the owned fixture.
        work (Path): Builder staging directory for the original DLL and profile.
        environment (dict[str, str]): Isolated builder subprocess environment.
        version (str): Installed version read from this exact executable.
        diagnostic_directory (Path | None): Retained startup trace directory.
    Returns:
        None: The replacement is loaded through a first frame and normal close.
    Raises:
        RuntimeError: Installed library, notice evidence or startup is missing.
    """
    runtime = executable.parent / '_internal'
    notices = executable.parent / 'licenses'
    source_notices = Path(__file__).with_name('licenses') / 'qt'
    for name in ('LGPL-3.0-only.txt', 'GPL-3.0-only.txt'):
        if (not (notices / name).is_file()
                or (notices / name).read_bytes() != (source_notices / name).read_bytes()):
            raise RuntimeError('Qt license text was not installed intact: ' + name)
    notice = Path(__file__).with_name('QT-LICENSE.txt').read_bytes()
    if (notices / 'QT-LICENSE.txt').read_bytes() != notice:
        raise RuntimeError('Qt corresponding-source and third-party notice was changed.')
    libraries = tuple(runtime.rglob('Qt6Core.dll'))
    if len(libraries) != 1:
        raise RuntimeError('Expected one independently replaceable Qt Core DLL.')
    library = libraries[0]
    backup = work / 'original-qt-library.dll'
    library.replace(backup)
    try:
        shutil.copyfile(backup, library)
        # The Windows loader maps PE sections by their headers. A trailer
        # changes the bytes without changing any code, export or ABI.
        with library.open('ab') as modified:
            modified.write(b'PHP Gallery hosted ABI replacement fixture')
        observe_qt_start(
            executable, work / 'qt-replacement-profile', environment,
            version=version, diagnostic_directory=diagnostic_directory,
        )
        print('Installed Qt license texts and ABI-compatible DLL replacement verified.', flush=True)
    finally:
        backup.replace(library)


def install_setup(setup: Path, installed: Path, work: Path, environment: dict[str, str]) -> None:
    """Run the standard setup against a dedicated hosted install directory.

    Args:
        setup (Path): Exact freshly built common setup.
        installed (Path): Owning temporary installation directory.
        work (Path): Disposable staging directory.
        environment (dict[str, str]): System-only runtime environment.
    Returns:
        None: The silent setup exits successfully.
    Raises:
        subprocess.SubprocessError: Setup failed or exceeded the hosted budget.
        OSError: The private installer staging directory could not be created.
    """
    work.mkdir(parents=True, exist_ok=True)
    log = work / 'desktop-setup.log'
    log.unlink(missing_ok=True)
    try:
        subprocess.run(
            [str(setup), '/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART', '/NOICONS',
             '/SELFUPDATE=1', '/DIR=' + str(installed), '/LOG=' + str(log)],
            cwd=work, env=environment, check=True, timeout=INSTALLED_SMOKE_SECONDS,
        )
    except subprocess.SubprocessError:
        if log.is_file():
            lines = log.read_text(encoding='utf-8-sig', errors='replace').splitlines()
            print('\n'.join(lines[-_FAILED_SETUP_LOG_LINES:]), flush=True)
        raise


def system_only_environment(environment: dict[str, str]) -> dict[str, str]:
    """Prevent installed smokes from inheriting runner SDK or Python lookup.

    Args:
        environment (dict[str, str]): Builder environment with owned temp paths.
    Returns:
        dict[str, str]: System PATH and no ambient Tk, Python or Qt overrides.
    """
    environment = {
        key.upper(): value for key, value in environment.items()
        if not key.upper().startswith(('PYTHON', 'PYINSTALLER', 'QT_', 'QML', 'TCL_', 'TK_'))
    }
    windows = Path(environment['SYSTEMROOT'])
    environment['PATH'] = str(windows / 'System32') + ';' + str(windows)
    return environment


def retired_tk_payload_name(name: str) -> bool:
    """Identify retired Tk module, library and resource path components.

    Args:
        name (str): Single runtime file or directory basename.

    Returns:
        bool: True for a Tcl/Tk payload component.
    """
    normalized = name.lower()
    return (
        normalized.startswith(("tkinter", "_tkinter", "tcl", "_tcl_data", "_tk_data", "pil.imagetk"))
        or re.match(r"^(?:lib)?(?:tk|tcl)\d", normalized) is not None
        or normalized in ("init.tcl", "tk.tcl")
    )


def verify_frozen_archive(application: Path) -> None:
    """Verify active Qt Photos owners and the retired raster module in the frozen archive.

    Args:
        application (Path): Exact PyInstaller executable staged for candidate setup.
    Returns:
        None: Reports archive and loose-file verification for the retained build log.
    Raises:
        RuntimeError: Archive coverage is unavailable or the retired module is present.
    """
    if CArchiveReader is None:
        raise RuntimeError("Frozen archive qualification requires the build's pinned PyInstaller.")
    archive = CArchiveReader(str(application))
    try:
        modules = archive.open_embedded_archive("PYZ.pyz").toc
    except KeyError as error:
        raise RuntimeError("The frozen executable omitted its Python module archive.") from error
    active = {"uploader.qt_application", "uploader.qt_photos", "uploader.qt_photo_source"}
    if not active.issubset(modules):
        raise RuntimeError("The frozen archive omitted required Qt Photos owners.")
    retired = "uploader.lightbox_raster"
    if (
        retired in modules or retired in archive.toc
        or any(Path(member).stem.casefold() == "lightbox_raster" for member in archive.toc)
        or any(path.is_file() for path in application.parent.rglob("lightbox_raster.*"))
    ):
        raise RuntimeError("The frozen bundle contains the retired Lightbox raster module.")
    print("Frozen archive verified: Qt Photos owners present and retired Lightbox raster absent.", flush=True)


def verify_installation(
    setup: Path, work: Path, environment: dict[str, str], *, version: str,
    evidence: Path | None = None,
) -> None:
    """Verify installed Qt startup and replaceable bundle integrity in hosted Windows.

    Args:
        setup (Path): Candidate setup EXE built in the current audit.
        work (Path): Builder-owned staging directory on the hosted machine.
        environment (dict[str, str]): Current isolated subprocess environment.
        version (str): Setup version reused by the owned GUI smoke profiles.
        evidence (Path | None): Hosted artifact directory for UI diagnostics.
    Returns:
        None: Records native Qt startup, normal close, and replaceable bundle integrity.
    """
    runtime_env = system_only_environment(environment)
    installed = work / 'installed-desktop-smoke'
    install_setup(setup, installed, work, runtime_env)
    application = installed / 'PHPGalleryUploader.exe'
    if tuple(installed.rglob(application.name)) != (application,):
        raise RuntimeError('Setup must install exactly one application executable.')
    diagnostics = evidence / 'startup-attempts' if evidence is not None else None
    observed = observe_qt_start(
        application, work / 'qt-profile', runtime_env,
        version=version, diagnostic_directory=diagnostics,
    )
    print(f'Installed Qt first scene and normal close verified in {observed:.2f}s.', flush=True)
    verify_qt_replacement(
        application, work, runtime_env, version=version,
        diagnostic_directory=diagnostics,
    )
    runtime_paths = tuple(installed.rglob('*'))
    forbidden = tuple(path for path in runtime_paths if any(
        retired_tk_payload_name(part)
        for part in path.relative_to(installed).parts
    ))
    if forbidden:
        raise RuntimeError('The installed Qt runtime contains retired Tcl/Tk files: '
                           + ', '.join(str(path.relative_to(installed)) for path in forbidden[:8]))
    print('Installed Qt runtime has no Tcl/Tk payload and its replaceable Qt bundle is healthy.', flush=True)


def main() -> int:
    """Stage component notices or verify one exact frozen WinApp build.

    Returns:
        int: Zero for successful notice staging, archive verification or native
            desktop verification.
            One for a verified failure and two for unsupported inputs.
    """
    if len(sys.argv) == 2:
        collect_wheel_notices(Path(sys.argv[1]))
        return 0
    if len(sys.argv) == 3 and sys.argv[1] == '--verify-frozen-archive':
        try:
            verify_frozen_archive(Path(sys.argv[2]).resolve(strict=True))
        except (OSError, RuntimeError, ValueError) as error:
            print(str(error), file=sys.stderr, flush=True)
            return 1
        return 0
    if (len(sys.argv) != 5 or sys.argv[1] != '--verify-installed'
            or os.environ.get('GITHUB_ACTIONS') != 'true' or sys.platform != 'win32'):
        return 2
    try:
        setup = Path(sys.argv[2]).resolve(strict=True)
        evidence = Path(sys.argv[4]).resolve(strict=True)
        with tempfile.TemporaryDirectory(prefix='php-gallery-installed-desktop-') as directory:
            verify_installation(setup, Path(directory), dict(os.environ), version=sys.argv[3], evidence=evidence)
    except (OSError, RuntimeError, subprocess.SubprocessError, ValueError) as error:
        print(str(error), file=sys.stderr, flush=True)
        return 1
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
