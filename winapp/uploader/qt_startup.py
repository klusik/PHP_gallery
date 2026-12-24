# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_startup.py
# Module Type: Desktop composition service
# Purpose: Supervise isolated Qt startup.
# Responsibilities: Confirm child readiness and bound startup wait/teardown.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Coordinate the desktop launcher without loading Qt in the parent process."""

import json
import os
import stat
import subprocess
import sys
import tempfile
import time
import uuid
from pathlib import Path
from typing import Literal, cast

from .state_store import atomic_write_json

QtStartupFailure = Literal["startup_failed", "dependency_missing"]
QtStartupState = Literal["ready", "activated", "refused"]
QT_CHILD_OPTION = "--qt-child"
QT_STARTUP_DIRECTORY = "_PHP_GALLERY_QT_STARTUP_DIRECTORY"
QT_STARTUP_RESPONSE = "response.json"
QT_STARTUP_FAILURES: tuple[QtStartupFailure, ...] = (
    "startup_failed", "dependency_missing",
)

# Purpose: Bound the private Qt readiness response before parsing JSON.
# Type: int. Units: bytes. Scope: one supervised child startup response.
# Consumers: _read_startup_document. Rationale: 1 KiB holds its fixed identity fields.
QT_STARTUP_DOCUMENT_MAX_BYTES = 1024
# Purpose: Bound one supervised Qt startup attempt.
# Type: float. Units: seconds. Scope: one isolated application child.
# Consumers: supervise_qt_startup. Rationale: 25 seconds allows a cold DLL load.
QT_STARTUP_SECONDS = 25.0
# Purpose: Observe readiness without a busy wait.
# Type: float. Units: seconds. Scope: one child startup poll.
# Consumers: supervise_qt_startup. Rationale: 50 ms adds little launch latency.
QT_STARTUP_POLL_SECONDS = 0.05
# Purpose: Verify a timed out Qt child has released profile ownership.
# Type: float. Units: seconds. Scope: one terminated child process.
# Consumers: supervise_qt_startup. Rationale: Five seconds allows native teardown.
QT_STARTUP_REAP_SECONDS = 5.0


def _read_startup_document(path: Path) -> dict[str, object]:
    """Read a bounded private startup response with unique top-level keys.

    Args:
        path (Path): Startup response path inside the owned temporary directory.
    Returns:
        dict[str, object]: Decoded response, or an empty map for invalid data.
    """
    try:
        attributes = path.lstat()
        if (not stat.S_ISREG(attributes.st_mode) or attributes.st_nlink != 1
                or getattr(attributes, "st_file_attributes", 0)
                & stat.FILE_ATTRIBUTE_REPARSE_POINT
                or attributes.st_size > QT_STARTUP_DOCUMENT_MAX_BYTES):
            return {}
        with path.open("rb") as source:
            raw = source.read(QT_STARTUP_DOCUMENT_MAX_BYTES + 1)
        if len(raw) > QT_STARTUP_DOCUMENT_MAX_BYTES:
            return {}
        fields = json.loads(raw, object_pairs_hook=tuple)
        if not raw.lstrip().startswith(b"{") or not isinstance(fields, tuple):
            return {}
        payload = dict(fields)
        if len(payload) != len(fields):
            return {}
        return payload
    except (OSError, ValueError, TypeError, RecursionError):
        return {}

def qt_startup_directory() -> Path | None:
    """Recognize the handshake directory delivered by the parent launcher.

    Returns:
        Path | None: Existing absolute private directory, or None when the
            process was invoked without the supervised startup environment.
    """
    value = os.environ.get(QT_STARTUP_DIRECTORY, "")
    directory = Path(value)
    if directory.is_absolute() and not directory.is_symlink() and directory.is_dir():
        return directory
    return None


def configure_frozen_qt_environment() -> None:
    """Set library search paths inside the supervised Windows Qt process.

    Returns:
        None: The pinned wheel locates its app-local plugins, QML and DLLs.
            Source launches keep their ordinary interpreter environment.
    """
    if sys.platform != "win32" or not getattr(sys, "frozen", False):
        return
    runtime = Path(sys._MEIPASS)
    # The pinned Windows wheels embed their own Qt prefix. Keep the loader's
    # plugin and QML lookups inside this instance's replaceable runtime.
    qt = runtime / "PySide6"
    os.environ["QT_PLUGIN_PATH"] = str(qt / "plugins")
    os.environ["QML2_IMPORT_PATH"] = str(qt / "qml")
    os.environ["PATH"] = str(runtime) + os.pathsep + os.environ.get("PATH", "")


def report_qt_startup(
    directory: Path, nonce: str, state: QtStartupState,
    reason: QtStartupFailure | None = None,
) -> None:
    """Publish the supervised child's startup decision in one atomic write.

    Args:
        directory (Path): Private temporary handshake directory from the parent.
        nonce (str): Exact launch identity supplied on the child command line.
        state (QtStartupState): Ready, an activation of the existing GUI,
            or a refusal before any toolkit admitted work.
        reason (QtStartupFailure | None): Allowlisted explanation for a refusal.
    Returns:
        None: The complete response is ready for the parent to consume.
    Raises:
        OSError: The parent cannot be notified through this launch directory.
    """
    atomic_write_json(directory / QT_STARTUP_RESPONSE, {
        "nonce": nonce, "state": state, "reason": reason,
    })


def public_executable() -> Path:
    """Return the single public executable for either Qt startup.

    Returns:
        Path: Current common launcher, shared by Qt processes.
    """
    return Path(sys.executable)


def launcher_command(script: Path, config: str) -> list[str]:
    """Preserve the public source and frozen launcher for a fresh process.

    Args:
        script (Path): Public source launcher when running an interpreter.
        config (str): Original effective --config argument.
    Returns:
        list[str]: Executable and arguments without shell interpolation.
    """
    command = [str(public_executable())]
    if not getattr(sys, "frozen", False):
        command.append(str(script.resolve()))
    return [*command, "--config", config]


def launcher_environment() -> dict[str, str]:
    """Prepare an independent process with no inherited startup handshake.

    Returns:
        dict[str, str]: Current environment minus private startup coordination,
            with the frozen bootloader reset for a fresh run where applicable.
    """
    environment = os.environ.copy()
    environment.pop(QT_STARTUP_DIRECTORY, None)
    if getattr(sys, "frozen", False):
        # The restarted onedir process owns an independent bootloader runtime.
        environment["PYINSTALLER_RESET_ENVIRONMENT"] = "1"
    return environment


def supervise_qt_startup(command: list[str]) -> QtStartupFailure | None:
    """Allow one child to initialize Qt without starting a second GUI process.

    Args:
        command (list[str]): Public launcher, original config and tray intent.
    Returns:
        QtStartupFailure | None: None when Qt is ready or an existing owner was
            activated and no nonzero child exit has been observed; otherwise
            an allowlisted startup refusal reason.
    Raises:
        OSError: A child could not be proven stopped after a refused startup.
    """
    with tempfile.TemporaryDirectory(prefix="php-gallery-qt-") as temporary:
        directory = Path(temporary)
        nonce = uuid.uuid4().hex
        environment = launcher_environment()
        environment[QT_STARTUP_DIRECTORY] = str(directory)
        try:
            child = subprocess.Popen(
                [*command, QT_CHILD_OPTION, nonce], env=environment,
            )
        except OSError:
            return "startup_failed"
        deadline = time.monotonic() + QT_STARTUP_SECONDS
        reason: QtStartupFailure = "startup_failed"
        try:
            while time.monotonic() < deadline:
                report = _read_startup_document(directory / QT_STARTUP_RESPONSE)
                exit_status = child.poll()
                if report.get("nonce") == nonce:
                    state = report.get("state")
                    if state in ("ready", "activated") and report.get("reason") is None:
                        if exit_status in (None, 0):
                            return None
                        break
                    reported_reason = report.get("reason")
                    if state == "refused" and reported_reason in QT_STARTUP_FAILURES:
                        reason = cast(QtStartupFailure, reported_reason)
                        break
                if exit_status is not None:
                    # Read once more in case the child published at the same time.
                    final = _read_startup_document(directory / QT_STARTUP_RESPONSE)
                    if final.get("nonce") == nonce:
                        state = final.get("state")
                        if (state in ("ready", "activated") and final.get("reason") is None
                                and exit_status == 0):
                            return None
                        if state == "refused" and final.get("reason") in QT_STARTUP_FAILURES:
                            reason = cast(QtStartupFailure, final["reason"])
                    break
                time.sleep(QT_STARTUP_POLL_SECONDS)
        except BaseException:
            if child.poll() is None:
                child.kill()
            child.wait(timeout=QT_STARTUP_REAP_SECONDS)
            raise
        if child.poll() is None:
            child.kill()
        try:
            child.wait(timeout=QT_STARTUP_REAP_SECONDS)
        except subprocess.TimeoutExpired as exc:
            raise OSError("Could not confirm Qt startup process exit.") from exc
        return reason
