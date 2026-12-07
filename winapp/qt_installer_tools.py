# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/qt_installer_tools.py
# Module Type: Hosted Qt installer verification
# Purpose: Stage wheel notices and verify a real installed Qt process.
# Responsibilities: Copy licensed wheel texts and verify frozen startup,
#   plugin failure and orderly close on an isolated Windows runner.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Prepare notices and verify the replaceable Windows Qt bundle."""

import ctypes
from ctypes import wintypes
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

from uploader.app_linking import ROLLING_UPLOAD_SCOPE
from uploader.config import APP_PROFILE_NAME
from uploader.diagnostics import redact_text
from uploader.flight_jobs import SessionPlan
from uploader.qt_startup import (
    QT_CHILD_OPTION, QT_STARTUP_DIRECTORY, QT_STARTUP_POLL_SECONDS,
    QT_STARTUP_RESPONSE,
)
from uploader.state_store import atomic_write_json, linked_upload_state_path
from uploader.watcher.queue import WatchQueueStore, observe_watch_source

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
    """Stage component notices or verify one exact installer on hosted Windows.

    Returns:
        int: Zero for successful notice staging or native desktop verification.
            One for a verified failure and two for unsupported inputs.
    """
    if len(sys.argv) == 2:
        collect_wheel_notices(Path(sys.argv[1]))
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
