# Project: PHP Gallery
# Module Type: Regression Test
# Purpose: Verify isolated update helper process and installer boundaries.
# Responsibilities: Exercise ticket safety, process observation and installer results.
# File: winapp/tests/test_update_helper.py
# Repository: https://github.com/klusik/PHP_gallery
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify update control without installing software or prompting for UAC."""
import ctypes
from dataclasses import replace
from dataclasses import asdict
import hashlib
import json
import os
from pathlib import Path
import sys
import tempfile
import threading
import time
import types
import unittest
from collections.abc import Iterator
from typing import Any, BinaryIO, TextIO
from unittest import mock

try:
    from PySide6.QtCore import QTimer
    from PySide6.QtWidgets import QApplication, QDialog, QLabel, QProgressBar, QPushButton
except ImportError:
    QTimer = None
    QApplication = None
    QDialog = None
    QLabel = None
    QProgressBar = None
    QPushButton = None

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from uploader import update_helper as helper
from uploader.update_incidents import read_update_incidents

if QApplication is not None:
    from uploader.qt_update_progress import UpdateProgressDialog
else:
    UpdateProgressDialog = None

# ctypes does not export the byref argument carrier as a named public type.
NativeByReference = type(ctypes.byref(ctypes.c_int()))

# Purpose: Make the source mutation visible to nanosecond file metadata checks.
# Type: int. Units: nanoseconds. Scope: one staging race regression fixture.
# Consumers: TestUpdateHelper._open_with_source_mutation. Rationale: advance the
#   timestamp by one full second so filesystem timestamp granularity cannot hide it.
SOURCE_MTIME_ADVANCE_NS = 1_000_000_000
# Purpose: Exercise a Windows launch refusal distinct from cancelling UAC.
# Type: int. Units: Win32 error code. Scope: ShellExecuteExW failure fixture.
# Consumers: UpdateHelperTests. Rationale: ERROR_ACCESS_DENIED (5) models a
# refused launch and follows the original-runtime restart path.
ERROR_ACCESS_DENIED = 5


class ShutdownClock:
    """Advance monotonic time only through a requested polling sleep."""

    def __init__(self) -> None:
        """Start at an arbitrary monotonic origin.

        Returns:
            None: Initializes the simulated clock.
        """
        self.seconds = 0.0

    def now(self) -> float:
        """Read the controlled monotonic clock.

        Returns:
            float: Mock elapsed seconds since the test started.
        """
        return self.seconds

    def sleep(self, seconds: float) -> None:
        """Advance the clock without using wall time.

        Args:
            seconds (float): Simulated sleep interval to add.
        Returns:
            None: The next clock observation returns the updated time.
        """
        self.seconds += seconds


class FakeBackend:
    """Record privilege-boundary actions without any Windows API calls."""
    def __init__(self, running: bool = False, code: int = 0, version: str = "1.2.3",
                 cancelled: bool = False) -> None:
        """Configure deterministic running-process and installer results.

        Args:
            running (bool): Whether the exact target is currently active.
            code (int): Synthetic setup exit code.
            version (str): Version reported for the installed executable.
            cancelled (bool): Whether setup should simulate UAC cancellation.

        Returns:
            None: Stores the fixture outcomes for later helper calls.
        """
        self.running = running
        self.code = code
        self.installed_version = version
        self.cancelled = cancelled
        self.installs = 0
        self.force_attempts = 0
        self.restarts: list[tuple[str, str]] = []

    def target_running(self, executable: str) -> bool:
        """Report whether the fixture says the exact updater target is active.

        Args:
            executable (str): Verified executable path checked by the helper.
        Returns:
            bool: Configured target-running observation for this test.
        """
        return self.running

    def force_quit(self, executable: str) -> None:
        """Record one force request without interpreting it as process exit.

        Args:
            executable (str): Verified executable path returned by the fixture.
        Returns:
            None: Counts one request for later assertions.
        """
        self.force_attempts += 1

    def install(self, ticket: helper.UpdateTicket, progress: helper.Progress) -> int:
        """Report controlled UAC cancellation or installer completion.

        Args:
            ticket (helper.UpdateTicket): Validated ticket for the staged installer.
            progress (helper.Progress): Callback receiving optional phase/percent
                pairs; this fixture reports phase 2 at 50 percent.
        Returns:
            int: Configured installer exit code when setup is not cancelled.

        Raises:
            InterruptedError: When the fixture models UAC cancellation.
        """
        self.installs += 1
        progress((2, 50))
        if self.cancelled:
            raise InterruptedError("Administrator permission was cancelled")
        return self.code

    def version(self, executable: str) -> str:
        """Return the simulated installed executable's resource version.

        Args:
            executable (str): Installed executable whose version is requested.
        Returns:
            str: Configured version string returned by the fake backend.
        """
        return self.installed_version

    def restart(self, executable: str, *, update_session: str) -> None:
        """Record nonce-bound original-user restarts for later assertions.

        Args:
            executable (str): Verified installed executable path.
            update_session (str): Non-secret update continuation nonce.

        Returns:
            None: Adds the exact restart request to the fixture history.
        """
        self.restarts.append((executable, update_session))


class UpdateHelperTests(unittest.TestCase):
    """Protect identity, handshake, progress, cancellation and failure behavior."""
    def setUp(self) -> None:
        """Create temporary update-session and installed application files.

        Returns:
            None: Prepares isolated paths, a verified setup and an update ticket.
        """
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.env = mock.patch.dict(helper.os.environ, {
            "LOCALAPPDATA": str(self.root), "APPDATA": str(self.root),
        })
        self.env.start()
        self.addCleanup(self.env.stop)
        self.session = helper.updates_root() / ("a" * 32)
        self.profile = self.root / helper.APP_PROFILE_NAME
        self.profile.mkdir()
        self.session.mkdir(parents=True)
        self.setup = self.session / "setup.exe"
        self.setup.write_bytes(b"verified setup")
        self.installed = self.root / "installed" / "PHPGalleryUploader.exe"
        self.installed.parent.mkdir()
        self.installed.write_bytes(b"old uploader")
        self.ticket = helper.UpdateTicket("a" * 32, "1.2.3", hashlib.sha256(self.setup.read_bytes()).hexdigest(),
                                          self.setup.stat().st_size, str(self.setup), str(self.installed))

    def _make_onedir_runtime(self) -> tuple[Path, dict[str, bytes]]:
        """Create a small canonical launcher runtime for staging checks.

        Returns:
            tuple[Path, dict[str, bytes]]: Launcher path and all source file bytes.
        """
        runtime = self.root / "canonical-runtime"
        internal = runtime / helper.PYINSTALLER_INTERNAL_DIRECTORY
        nested = internal / "uploader" / "resources"
        nested.mkdir(parents=True)
        executable = runtime / "PHPGalleryUploader.exe"
        executable.write_bytes(b"canonical onedir launcher")
        (internal / "python314.dll").write_bytes(b"python runtime")
        (nested / "catalog.json").write_bytes(b'{"ready":true}')
        notices = runtime / "licenses"
        notices.mkdir()
        (notices / "LGPL-3.0-only.txt").write_text("license notice", encoding="utf-8")
        content = {
            str(path.relative_to(runtime)): path.read_bytes()
            for path in runtime.rglob("*") if path.is_file()
        }
        return executable, content

    def _make_process_probe_backend(
        self,
        *,
        entries: tuple[tuple[int, str] | None, ...],
        open_results: tuple[int, ...],
        query_succeeds: bool,
        image_path: str,
        wait_results: tuple[int, ...],
    ) -> tuple[helper.WindowsBackend, types.SimpleNamespace]:
        """Build a Windows process API double with controlled race evidence.

        Args:
            entries (tuple[tuple[int, str] | None, ...]): First process entry
                for each consecutive Tool Help snapshot, or no entry.
            open_results (tuple[int, ...]): Native process handles or open failures.
            query_succeeds (bool): Whether the exact opened handle yields its path.
            image_path (str): Process image path returned by successful queries.
            wait_results (tuple[int, ...]): Same-handle lifetime statuses in call order.
        Returns:
            tuple[WindowsBackend, SimpleNamespace]: Backend and inspectable native
                API mocks for exact call assertions.
        """
        snapshots = tuple(100 + index for index in range(len(entries)))
        snapshot_entries = dict(zip(snapshots, entries))

        def process_first(snapshot: int, pointer: NativeByReference) -> bool:
            """Populate the first snapshot entry or report an empty snapshot.

            Args:
                snapshot (int): Tool Help snapshot handle.
                pointer (NativeByReference): PROCESSENTRY32W reference whose
                    backing structure receives the configured PID and image name.
            Returns:
                bool: Whether this snapshot contains its configured first process.
            """
            candidate = snapshot_entries[snapshot]
            if candidate is None:
                return False
            native_entry = getattr(pointer, '_obj')
            native_entry.pid, native_entry.exe = candidate
            return True

        def query_image(
            handle: int, flags: int, buffer: ctypes.Array,
            length_pointer: NativeByReference,
        ) -> bool:
            """Return the configured image path for one active native handle.

            Args:
                handle (int): Open process handle supplied by the probe.
                flags (int): Native image query flags.
                buffer (ctypes.Array): Writable wchar array with the image in
                    its string value after a successful query.
                length_pointer (NativeByReference): DWORD reference for
                    native character capacity or the returned character count.
            Returns:
                bool: Whether the process image path query succeeds.
            """
            if query_succeeds:
                buffer.value = image_path
            return query_succeeds

        kernel = types.SimpleNamespace(
            CreateToolhelp32Snapshot=mock.Mock(side_effect=snapshots),
            Process32FirstW=mock.Mock(side_effect=process_first),
            Process32NextW=mock.Mock(return_value=False),
            OpenProcess=mock.Mock(side_effect=open_results),
            WaitForSingleObject=mock.Mock(side_effect=wait_results),
            QueryFullProcessImageNameW=mock.Mock(side_effect=query_image),
            CloseHandle=mock.Mock(return_value=True),
            GetExitCodeProcess=mock.Mock(), TerminateProcess=mock.Mock(),
            CompareObjectHandles=mock.Mock(), GetCurrentProcessId=mock.Mock(),
            ProcessIdToSessionId=mock.Mock(),
        )
        with mock.patch.object(helper.ctypes, 'WinDLL', return_value=kernel, create=True):
            backend = helper.WindowsBackend()
        return backend, kernel

    def test_stage_update_helper_runtime_copies_complete_onedir_tree(self) -> None:
        """Copy the executable, _internal and licenses without linking source files.

        Returns:
            None: The helper session is byte-identical and independently owned.
        """
        executable, content = self._make_onedir_runtime()
        helper_exe = self.session / "helper.exe"
        setup_before = self.setup.read_bytes()
        metrics = helper.stage_update_helper_runtime(executable, helper_exe)
        staged_root = self.session
        staged = {
            str(path.relative_to(staged_root)): path.read_bytes()
            for path in staged_root.rglob("*") if path.is_file()
        }
        expected = dict(content)
        expected["helper.exe"] = expected.pop("PHPGalleryUploader.exe")
        expected["setup.exe"] = setup_before
        self.assertEqual(expected, staged)
        self.assertEqual(setup_before, (self.session / "setup.exe").read_bytes())
        self.assertEqual(sum(map(len, content.values())), metrics["runtime_bytes"])
        self.assertGreaterEqual(metrics["runtime_entries"], len(content))
        self.assertGreaterEqual(metrics["duration_ms"], 0)
        for relative in content:
            source = executable.parent / relative
            copied = (
                helper_exe if relative == "PHPGalleryUploader.exe"
                else staged_root / relative
            )
            self.assertFalse(os.path.samestat(source.stat(), copied.stat()))

    def _open_with_source_mutation(
        self, path: Path, mode: str = "r",
        *args: int | str | None, **kwargs: int | str | None,
    ) -> BinaryIO | TextIO:
        """Change one source file between staging inventory and byte copy.

        Args:
            path (Path): File requested by staging or the source mutation.
            mode (str): Requested open mode.
            *args (int | str | None): Positional buffering and text-mode options.
            **kwargs (int | str | None): Named buffering and text-mode options.
        Returns:
            BinaryIO | TextIO: Opened file returned by Path.open.
        """
        original_open = self._original_path_open
        if path == self._mutated_runtime_file and mode == "rb":
            with original_open(path, "wb") as destination:
                destination.write(b"PYTHON RUNTIME")
            modified = path.stat()
            os.utime(
                path, ns=(
                    modified.st_atime_ns,
                    modified.st_mtime_ns + SOURCE_MTIME_ADVANCE_NS,
                ),
            )
        return original_open(path, mode, *args, **kwargs)

    def test_stage_update_helper_runtime_refuses_inaccessible_source_tree(self) -> None:
        """An unreadable source directory removes all earlier staged entries.

        Returns:
            None: Permission failure is surfaced and helper runtime is cleaned.
        """
        executable, _ = self._make_onedir_runtime()
        internal = executable.parent / helper.PYINSTALLER_INTERNAL_DIRECTORY
        original_iterdir = Path.iterdir

        def fail_source_listing(path: Path) -> Iterator[Path]:
            """Raise permission failure only for the owned source directory.

            Args:
                path (Path): Source or staged directory requested by the caller.
            Returns:
                Iterator[Path]: Entries from a readable directory.
            Raises:
                PermissionError: The synthetic source runtime is inaccessible.
            """
            if path == internal:
                raise PermissionError("synthetic inaccessible runtime")
            return original_iterdir(path)

        with mock.patch.object(Path, "iterdir", fail_source_listing):
            with self.assertRaisesRegex(PermissionError, "inaccessible"):
                helper.stage_update_helper_runtime(
                    executable, self.session / "helper.exe",
                )
        self.assertFalse((self.session / "helper.exe").exists())
        self.assertFalse((self.session / helper.PYINSTALLER_INTERNAL_DIRECTORY).exists())

    def test_stage_update_helper_runtime_refuses_runtime_changed_mid_copy(self) -> None:
        """A changed runtime after inventory is rejected and partial bytes removed.

        Returns:
            None: A source mutation cannot produce an executable staged helper.
        """
        executable, _ = self._make_onedir_runtime()
        self._original_path_open = Path.open
        self._mutated_runtime_file = (
            executable.parent / helper.PYINSTALLER_INTERNAL_DIRECTORY
            / "python314.dll"
        )
        with mock.patch.object(
            Path, "open", autospec=True,
            side_effect=self._open_with_source_mutation,
        ):
            with self.assertRaisesRegex(ValueError, "changed"):
                helper.stage_update_helper_runtime(
                    executable, self.session / "helper.exe",
                )
        self.assertFalse((self.session / "helper.exe").exists())
        self.assertFalse((self.session / helper.PYINSTALLER_INTERNAL_DIRECTORY).exists())

    def test_stage_update_helper_runtime_requires_explicit_legacy_allowance(self) -> None:
        """Only the historical onefile fixture may omit _internal.

        Returns:
            None: Default staging fails closed; explicit legacy staging copies only EXE.
        """
        runtime = self.root / "historical-onefile"
        runtime.mkdir()
        executable = runtime / "PHPGalleryUploader.exe"
        executable.write_bytes(b"historical onefile")
        helper_exe = self.session / "helper.exe"
        with self.assertRaisesRegex(RuntimeError, "missing _internal"):
            helper.stage_update_helper_runtime(executable, helper_exe)
        helper.stage_update_helper_runtime(
            executable, helper_exe, allow_legacy_onefile=True,
        )
        self.assertEqual(executable.read_bytes(), helper_exe.read_bytes())
        self.assertFalse((self.session / helper.PYINSTALLER_INTERNAL_DIRECTORY).exists())

    def test_stage_update_helper_runtime_cleans_partial_copy_when_bound_exceeded(self) -> None:
        """Bound the complete copy and remove every partially staged runtime entry.

        Returns:
            None: Oversized runtime raises and leaves the owned session clean.
        """
        executable, _ = self._make_onedir_runtime()
        with mock.patch.object(helper, "UPDATE_RUNTIME_PROOF_MAX_BYTES", 16):
            with self.assertRaisesRegex(OSError, "byte limit"):
                helper.stage_update_helper_runtime(executable, self.session / "helper.exe")
        self.assertFalse((self.session / "helper.exe").exists())
        self.assertFalse((self.session / helper.PYINSTALLER_INTERNAL_DIRECTORY).exists())
        self.assertFalse((self.session / "licenses").exists())

    def test_stage_update_helper_runtime_rejects_redirected_and_hardlinked_files(self) -> None:
        """Runtime staging refuses links before a helper can execute them.

        Returns:
            None: Reparse directories and multiply linked files are rejected.
        """
        executable, _ = self._make_onedir_runtime()
        internal = executable.parent / helper.PYINSTALLER_INTERNAL_DIRECTORY
        ordinary_file = internal / "python314.dll"
        external = self.root / "external-runtime.dll"
        external.write_bytes(b"outside runtime")
        original = internal / "redirected.dll"
        try:
            original.symlink_to(external)
        except (OSError, NotImplementedError):
            self.skipTest("The current account cannot create a source runtime symlink")
        with self.assertRaisesRegex(ValueError, "reparse|redirected"):
            helper.stage_update_helper_runtime(executable, self.session / "helper.exe")
        self.assertFalse((self.session / "helper.exe").exists())
        original.unlink()
        linked = internal / "hardlinked.dll"
        try:
            os.link(ordinary_file, linked)
        except OSError:
            self.skipTest("The current volume cannot create a runtime hardlink")
        with self.assertRaisesRegex(ValueError, "linked or special"):
            helper.stage_update_helper_runtime(executable, self.session / "helper.exe")
        self.assertFalse((self.session / "helper.exe").exists())

    def test_ticket_rejects_external_paths_and_invalid_identity(self) -> None:
        """Reject web-derived paths and invalid identity fields before setup.

        Returns:
            None: Confirms invalid tickets fail validation without starting an installer.
        """
        helper.validate_ticket(self.ticket, self.session / "ticket.json")
        for ticket in (replace(self.ticket, installer_path=str(self.installed)),
                       replace(self.ticket, expected_size=True),
                       replace(self.ticket, session_id="../escape"),
                       replace(self.ticket, target_version="v1.2.3"),
                       replace(self.ticket, expected_sha256="garbage")):
            with self.subTest(ticket=ticket), self.assertRaises(ValueError):
                helper.validate_ticket(ticket, self.session / "ticket.json")

    def test_native_libraries_avoid_frozen_version_data_collision(self) -> None:
        """Exercise native loads under PyInstaller's case-insensitive VERSION redirection.

        Returns:
            None: System libraries resolve securely and setup refusal keeps its exact category.
        """
        extraction = self.root / "_MEI"
        extraction.mkdir()
        version_data = extraction / "VERSION"
        version_data.write_text("0.3.2", encoding="utf-8")
        kernel, shell, version = mock.MagicMock(), mock.MagicMock(), mock.MagicMock()
        shell.ShellExecuteExW.return_value = False
        version.GetFileVersionInfoSizeW.return_value = 0
        libraries = {"kernel32.dll": kernel, "shell32.dll": shell, "version.dll": version}

        def frozen_name(name: str) -> str:
            """Resolve frozen data names with Windows filename comparison.

            Args:
                name (str): Requested native-library filename.
            Returns:
                str: Matching extraction path when present, otherwise the name.
            """
            if not Path(name).is_file():
                for candidate in extraction.iterdir():
                    if candidate.name.casefold() == Path(name).name.casefold() and candidate.is_file():
                        return str(candidate)
            return name

        def load_library(
            name: str,
            *,
            use_last_error: bool,
            winmode: int,
        ) -> mock.MagicMock:
            """Reject unsafe loader options and return the selected fake DLL.

            Args:
                name (str): System library filename requested by the backend.
                use_last_error (bool): Whether ctypes captures the native error code.
                winmode (int): Secure loader mode passed to the Windows API.
            Returns:
                mock.MagicMock: Fake kernel, shell or version library from the map.
            """
            self.assertTrue(use_last_error)
            self.assertEqual(0x00000800, winmode)
            return libraries[frozen_name(name)]

        self.assertEqual(str(version_data), frozen_name("version"))
        with mock.patch.object(helper.ctypes, "WinDLL", side_effect=load_library, create=True) as loader, \
                mock.patch.object(
                    helper.ctypes, "get_last_error",
                    side_effect=[helper.ERROR_CANCELLED, ERROR_ACCESS_DENIED], create=True,
                ):
            backend = helper.WindowsBackend()
            with mock.patch.object(backend, "create_status_pipe", return_value=None), \
                    self.assertRaises(InterruptedError):
                backend.install(self.ticket, mock.Mock())
            with mock.patch.object(backend, "create_status_pipe", return_value=None), \
                    self.assertRaises(helper.SetupLaunchError):
                backend.install(self.ticket, mock.Mock())
            with self.assertRaisesRegex(OSError, "version unavailable"):
                backend.version(str(self.installed))
        for invocation in shell.ShellExecuteExW.call_args_list:
            shell_info = invocation.args[0]._obj
            self.assertEqual('runas', shell_info.lpVerb)
            self.assertEqual(
                helper.SEE_MASK_NOCLOSEPROCESS | helper.SEE_MASK_FLAG_NO_UI,
                shell_info.fMask,
            )
        self.assertEqual([mock.call(name, use_last_error=True, winmode=0x00000800)
                          for name in ("kernel32.dll", "shell32.dll", "shell32.dll", "version.dll")],
                         loader.call_args_list)

    def test_broken_symlink_is_rejected_before_existence_check(self) -> None:
        """Reject a dangling link before checking whether its target exists.

        Returns:
            None: Confirms the target existence check is never reached.
        """
        with mock.patch.object(Path, "is_symlink", return_value=True), \
                mock.patch.object(Path, "exists", return_value=False) as exists:
            with self.assertRaisesRegex(ValueError, "reparse points"):
                helper.reject_reparse_path(self.root / "broken-link")
        exists.assert_not_called()

    def _write_legacy_session(self, session_id: str) -> Path:
        """Create the exact seven-field ticket written by the old helper.

        Args:
            session_id (str): Canonical fixture session directory identity.

        Returns:
            Path: Old-format session directory with a verified setup file.
        """
        session = helper.updates_root() / session_id
        session.mkdir(parents=True, exist_ok=True)
        setup = session / "setup.exe"
        setup.write_bytes(b"verified legacy setup")
        raw = {
            "session_id": session_id,
            "target_version": "1.2.3",
            "expected_sha256": hashlib.sha256(setup.read_bytes()).hexdigest(),
            "expected_size": setup.stat().st_size,
            "installer_path": str(setup.resolve()),
            "installed_executable": str(self.installed.resolve()),
            "schema": 1,
        }
        (session / "ticket.json").write_text(json.dumps(raw), encoding="utf-8")
        (session / "ready").write_text("1", encoding="ascii")
        (session / "proceed").write_text("1", encoding="ascii")
        return session

    def test_legacy_update_requires_one_fresh_verified_handoff(self) -> None:
        """Admit one old helper only after version and marker evidence agree.

        Returns:
            None: Exact legacy ticket shape is accepted; marker-only,
                tampered, stale, ambiguous and source-mode candidates fail closed.
        """
        first = self._write_legacy_session("a" * 32)
        with mock.patch.object(helper, "installed_identity", return_value=self.installed.resolve()), \
                mock.patch.object(helper.WindowsBackend, "__init__", return_value=None), \
                mock.patch.object(helper.WindowsBackend, "version", return_value="1.2.3"):
            accepted = helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0)
            self.assertIsNotNone(accepted)
            self.assertEqual("a" * 32, accepted.session_id)

            ticket_path = first / "ticket.json"
            valid_text = ticket_path.read_text(encoding="utf-8")
            ticket_path.write_text(
                valid_text[:-1] + ',"schema":1}', encoding="utf-8",
            )
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )
            first = self._write_legacy_session("a" * 32)

            second = self._write_legacy_session("b" * 32)
            (second / "ready").unlink()
            (second / "proceed").unlink()
            (second / "completed").write_text("1", encoding="ascii")
            first_ticket = first / "ticket.json"
            first_ticket.unlink()
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )
            (second / "ticket.json").unlink()
            first = self._write_legacy_session("a" * 32)

            (first / "ready").write_text("1tampered", encoding="ascii")
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )
            (first / "ready").write_text("1", encoding="ascii")
            old_marker_time = time.time() - 7200.0
            os.utime(first / "ready", (old_marker_time, old_marker_time))
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )
            (first / "ready").write_text("1", encoding="ascii")
            stale = first / "ticket.json"
            old_time = time.time() - 7200.0
            os.utime(stale, (old_time, old_time))
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )
            os.utime(stale, None)
            (first / "ready").write_text("1", encoding="ascii")
            (first / "proceed").write_text("1", encoding="ascii")

            third = self._write_legacy_session("c" * 32)
            self.assertTrue((third / "proceed").is_file())
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )

        with mock.patch.object(helper, "installed_identity", side_effect=RuntimeError("source mode")):
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )

    def test_legacy_update_rejects_a_reparse_ready_marker(self) -> None:
        """A marker redirected outside its old-helper session proves nothing.

        Returns:
            None: Symlink markers are refused before ticket candidate admission.
        """
        session = self._write_legacy_session("f" * 32)
        marker = session / "ready"
        marker.unlink()
        external = self.root / "external-ready"
        external.write_text("1", encoding="ascii")
        try:
            marker.symlink_to(external)
        except (OSError, NotImplementedError):
            self.skipTest("The current account cannot create a marker symlink")
        with mock.patch.object(helper, "installed_identity", return_value=self.installed.resolve()), \
                mock.patch.object(helper.WindowsBackend, "__init__", return_value=None), \
                mock.patch.object(helper.WindowsBackend, "version", return_value="1.2.3"):
            self.assertIsNone(
                helper.find_legacy_update_ticket("1.2.3", "1.2.2", 3600.0),
            )

    @unittest.skipUnless(sys.platform == "win32" and os.environ.get("PHP_GALLERY_NATIVE_UPDATE_SMOKE") == "1",
                         "Read-only native smoke requires a completed installer build")
    def test_native_windows_version_and_absent_target_process(self) -> None:
        """Read real PE metadata and enumerate processes without starting setup.

        Returns:
            None: Assert the built installer's version and absence of target processes.
        """
        winapp = Path(__file__).resolve().parents[1]
        version = (winapp / "VERSION").read_text(encoding="utf-8").strip()
        installer = winapp / "dist" / version / f"PHPGalleryUploader-{version}-Setup.exe"
        if not installer.is_file():
            self.skipTest(f"Built {version} installer is unavailable")
        backend = helper.WindowsBackend()
        self.assertEqual(version, backend.version(str(installer)))
        self.assertFalse(backend.target_running(str(self.root / "PHPGalleryUploader.exe")))

    def test_ticket_reader_requires_schema_and_rejects_additional_keys(self) -> None:
        """Only the versioned local ticket shape may reach the privileged boundary.

        Returns:
            None: Accepts the exact schema and refuses malformed ticket fields.
        """
        path = self.session / "ticket.json"
        raw = asdict(self.ticket)
        path.write_text(json.dumps(raw), encoding="utf-8")
        self.assertEqual(self.ticket, helper.load_ticket(path))
        encoded = json.dumps(raw, separators=(",", ":"))
        path.write_text(encoded[:-1] + ',"schema":1}', encoding="utf-8")
        with self.assertRaises(ValueError):
            helper.load_ticket(path)
        path.write_text(
            encoded.replace('"expected_size":' + str(raw["expected_size"]),
                            '"expected_size":NaN'),
            encoding="utf-8",
        )
        with self.assertRaises(ValueError):
            helper.load_ticket(path)
        for changed in ({**raw, "schema": True}, {**raw, "web_path": "anything"},
                        {key: value for key, value in raw.items() if key != "schema"}):
            path.write_text(json.dumps(changed), encoding="utf-8")
            with self.assertRaises(ValueError):
                helper.load_ticket(path)

    def test_installed_identity_rejects_copied_frozen_executable(self) -> None:
        """A developer copy sharing the product basename is never an update target.

        Returns:
            None: Accept the actual registered file, never an executable copy.
        """
        registry = types.ModuleType("winreg")
        registry.HKEY_LOCAL_MACHINE = 1
        registry.KEY_READ = 2
        registry.KEY_WOW64_64KEY = 4
        registry.REG_SZ = 1
        registry.REG_EXPAND_SZ = 2
        registry.OpenKey = mock.MagicMock()
        registry.QueryValueEx = mock.Mock(return_value=(str(self.installed.parent), 1))
        with mock.patch.object(helper, "winreg", registry), mock.patch.object(helper.sys, "platform", "win32"), \
                mock.patch.object(helper.sys, "frozen", True, create=True), \
                mock.patch.object(helper.sys, "executable", str(self.installed)):
            self.assertTrue(self.installed.samefile(helper.installed_identity()))
            copied = self.root / "developer" / "PHPGalleryUploader.exe"
            with self.assertRaisesRegex(RuntimeError, "registered installation"):
                helper.installed_identity(copied)

    def test_running_target_waits_past_the_budget_until_graceful_exit(self) -> None:
        """Continue observing after offering Force Quit, then install automatically.

        Returns:
            None: One extension makes Force Quit available. Only verified
                exit advances Setup, without needing a click.
        """
        backend = FakeBackend()
        observer = mock.Mock()
        clock = ShutdownClock()
        with (
            mock.patch.object(backend, 'target_running', side_effect=(True, True, False)),
            mock.patch.object(helper.time, 'monotonic', clock.now),
            mock.patch.object(helper.time, 'sleep', wraps=clock.sleep) as sleep,
        ):
            result = helper.perform_update(
                self.ticket, backend, mock.Mock(), timeout=helper.SHUTDOWN_POLL_SECONDS,
                shutdown_observer=observer, force_request=threading.Event(),
                incident_profile=self.profile,
            )
        self.assertTrue(result.verified)
        self.assertEqual([
            mock.call(helper.ShutdownStatus(helper.ShutdownState.EXITING)),
            mock.call(helper.ShutdownStatus(helper.ShutdownState.EXITING, force_available=True)),
            mock.call(helper.ShutdownStatus(helper.ShutdownState.EXITED)),
        ], observer.call_args_list)
        self.assertEqual(0, backend.force_attempts)
        self.assertEqual(1, backend.installs)
        self.assertEqual(2, sleep.call_count)
        rows = read_update_incidents(self.profile)
        self.assertIn('shutdown_extended', [row['reason'] for row in rows])
        self.assertIn('force_available', [row['reason'] for row in rows])

    def test_native_probe_allows_same_handle_proven_exit_during_path_query(self) -> None:
        """Treat a signaled exact handle as proof that its owner exited.

        Returns:
            None: A path-query failure is tolerated only after the same opened
                process handle signals termination.
        """
        probe, kernel = self._make_process_probe_backend(
            entries=((431, 'PHPGalleryUploader.exe'),),
            open_results=(701,), query_succeeds=False,
            image_path=str(self.installed),
            wait_results=(helper.WAIT_TIMEOUT, helper.WAIT_OBJECT_0),
        )
        with mock.patch.object(
            helper.ctypes, 'get_last_error', side_effect=(5, helper.ERROR_NO_MORE_FILES),
            create=True,
        ):
            self.assertFalse(probe.target_running(str(self.installed)))
        self.assertEqual([701, 701], [call.args[0] for call in kernel.WaitForSingleObject.call_args_list])
        self.assertEqual([701, 100], [call.args[0] for call in kernel.CloseHandle.call_args_list])

    def test_native_probe_retries_fresh_snapshot_after_vanished_pid(self) -> None:
        """Accept absence only after a fresh complete snapshot omits the PID.

        Returns:
            None: ERROR_INVALID_PARAMETER for one enumerated PID never alone
                authorizes Setup to replace the installed runtime.
        """
        probe, kernel = self._make_process_probe_backend(
            entries=((432, 'PHPGalleryUploader.exe'), None),
            open_results=(0,), query_succeeds=False,
            image_path=str(self.installed), wait_results=(),
        )
        with mock.patch.object(
            helper.ctypes, 'get_last_error',
            side_effect=(helper.ERROR_INVALID_PARAMETER, helper.ERROR_NO_MORE_FILES),
            create=True,
        ):
            self.assertFalse(probe.target_running(str(self.installed)))
        self.assertEqual(2, kernel.CreateToolhelp32Snapshot.call_count)
        self.assertEqual([100, 101], [call.args[0] for call in kernel.CloseHandle.call_args_list])

    def test_shutdown_recovers_after_live_process_path_query_failure(self) -> None:
        """Keep the verified update when a live process loses its image path.

        Returns:
            None: One unresolved probe is followed by a confirmed exit and
                the same ticket installs and restarts without another command.
        """
        probe, kernel = self._make_process_probe_backend(
            entries=((431, 'PHPGalleryUploader.exe'), None),
            open_results=(701,), query_succeeds=False,
            image_path=str(self.installed),
            wait_results=(helper.WAIT_TIMEOUT, helper.WAIT_TIMEOUT),
        )
        backend = FakeBackend()
        with (
            mock.patch.object(
                backend, 'target_running', side_effect=probe.target_running,
            ),
            mock.patch.object(
                helper.ctypes, 'get_last_error',
                side_effect=(ERROR_ACCESS_DENIED, helper.ERROR_NO_MORE_FILES),
                create=True,
            ),
            mock.patch.object(helper.time, 'sleep') as sleep,
        ):
            outcome = helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertTrue(outcome.verified)
        self.assertEqual(2, kernel.CreateToolhelp32Snapshot.call_count)
        sleep.assert_called_once_with(helper.SHUTDOWN_POLL_SECONDS)
        self.assertEqual(1, backend.installs)
        self.assertEqual([(str(self.installed), self.ticket.session_id)], backend.restarts)

    def test_native_verified_handle_survives_path_lookup_and_snapshot_changes(self) -> None:
        """Keep observing the same process object until the handle signals exit.

        Returns:
            None: A later poll can confirm the exact handle without an image
                query or reopen, including a snapshot that omits its PID.
        """
        probe, kernel = self._make_process_probe_backend(
            entries=((433, 'PHPGalleryUploader.exe'), None, None),
            open_results=(703,), query_succeeds=True,
            image_path=str(self.installed),
            wait_results=(
                helper.WAIT_TIMEOUT, helper.WAIT_TIMEOUT,
                helper.WAIT_TIMEOUT, helper.WAIT_OBJECT_0,
            ),
        )
        with mock.patch.object(
            helper.ctypes, 'get_last_error', return_value=helper.ERROR_NO_MORE_FILES,
            create=True,
        ):
            self.assertTrue(probe.target_running(str(self.installed)))
            self.assertTrue(probe.target_running(str(self.installed)))
            self.assertFalse(probe.target_running(str(self.installed)))
        self.assertEqual(1, kernel.QueryFullProcessImageNameW.call_count)
        self.assertEqual(1, kernel.OpenProcess.call_count)
        self.assertIn(mock.call(703), kernel.CloseHandle.call_args_list)

    def test_multiple_unknown_probes_recover_without_a_second_install_command(self) -> None:
        """Keep the same ticket through path, snapshot and OpenProcess faults.

        Returns:
            None: One coalesced unknown state, verified exit, and one install.
        """
        backend = FakeBackend()
        clock = ShutdownClock()
        observer = mock.Mock()
        failures = (
            helper.UpdateProcessProbeError('shutdown_snapshot_failed', 'private', 5),
            helper.UpdateProcessProbeError('shutdown_path_query_failed', 'private', 6),
            helper.UpdateProcessProbeError('shutdown_path_query_failed', 'private', 6),
            helper.UpdateProcessProbeError('shutdown_open_process_failed', 'private', 5),
        )
        with (
            mock.patch.object(backend, 'target_running', side_effect=(*failures, False)),
            mock.patch.object(helper.time, 'monotonic', clock.now),
            mock.patch.object(helper.time, 'sleep', clock.sleep),
        ):
            result = helper.perform_update(
                self.ticket, backend, mock.Mock(), incident_profile=self.profile,
                shutdown_observer=observer,
            )
        self.assertTrue(result.verified)
        self.assertEqual(1, backend.installs)
        self.assertEqual([
            mock.call(helper.ShutdownStatus(helper.ShutdownState.UNKNOWN)),
            mock.call(helper.ShutdownStatus(helper.ShutdownState.EXITED)),
        ], observer.call_args_list)
        history = read_update_incidents(self.profile)
        probes = [row for row in history if row['phase'] == 'shutdown_probe']
        self.assertEqual([1, 5], [row['shutdown_attempts'] for row in probes])
        self.assertEqual([5, 5], [row['winerror'] for row in probes])
        self.assertNotIn('private', repr(history))

    def test_force_quit_coalesces_clicks_and_waits_for_confirmed_exit(self) -> None:
        """Acknowledge one force action while native termination settles.

        Returns:
            None: Native request issuance cannot authorize premature Setup.
        """
        backend = FakeBackend()
        clock = ShutdownClock()
        request = threading.Event()

        def observe(status: helper.ShutdownStatus) -> None:
            """Exercise the available action and a stale repeated click.

            Args:
                status (helper.ShutdownStatus): Current updater projection.
            Returns:
                None: Simulates multiple presses without calling the backend.
            """
            if status.force_available or status.forcing:
                self.assertEqual(0, backend.installs)
                request.set()
                request.set()

        with (
            mock.patch.object(backend, 'target_running', side_effect=(True, True, False)) as probe,
            mock.patch.object(helper.time, 'monotonic', clock.now),
            mock.patch.object(helper.time, 'sleep', clock.sleep),
        ):
            result = helper.perform_update(
                self.ticket, backend, mock.Mock(), timeout=0,
                shutdown_observer=observe, force_request=request,
                incident_profile=self.profile,
            )
        self.assertTrue(result.verified)
        self.assertEqual(3, probe.call_count)
        self.assertEqual(1, backend.force_attempts)
        self.assertEqual(1, backend.installs)
        reasons = [row['reason'] for row in read_update_incidents(self.profile)]
        self.assertEqual(1, reasons.count('force_requested'))
        self.assertLess(reasons.index('force_termination_issued'), reasons.index('installer_starting'))

    def test_force_refusal_can_retry_without_starting_setup(self) -> None:
        """Report a recoverable Windows refusal and accept another force request.

        Returns:
            None: The same session remains safe until the final verified exit.
        """
        backend = FakeBackend()
        clock = ShutdownClock()
        request = threading.Event()
        request.set()
        seen: list[helper.ShutdownStatus] = []

        def observe(status: helper.ShutdownStatus) -> None:
            """Retry only after the refusal has been made visible.

            Args:
                status (helper.ShutdownStatus): Current updater projection.
            Returns:
                None: Queues one additional safe force request.
            """
            seen.append(status)
            if status.force_failed:
                self.assertTrue(status.force_available)
                self.assertEqual(0, backend.installs)
                request.set()

        with (
            mock.patch.object(backend, 'target_running', side_effect=(True, True, False)),
            mock.patch.object(backend, 'force_quit', side_effect=(
                helper.UpdateProcessProbeError('force_terminate_failed', 'denied', 5), None,
            )) as force,
            mock.patch.object(helper.time, 'monotonic', clock.now),
            mock.patch.object(helper.time, 'sleep', clock.sleep),
        ):
            result = helper.perform_update(
                self.ticket, backend, mock.Mock(), timeout=0,
                shutdown_observer=observe, force_request=request,
                incident_profile=self.profile,
            )
        self.assertTrue(result.verified)
        self.assertEqual(2, force.call_count)
        self.assertEqual(1, backend.installs)
        self.assertEqual(1, sum(status.force_failed for status in seen))

    def test_force_uses_exact_held_object_when_termination_rights_change(self) -> None:
        """Reopen termination access without ever targeting a reused PID.

        Returns:
            None: Objects that compare unequal are untouched. A matching
                reopened object receives the request without a new path query.
        """
        process = helper._ShutdownProcess(701, can_terminate=False)
        for same_object in (False, True):
            with self.subTest(same_object=same_object):
                probe, kernel = self._make_process_probe_backend(
                    entries=(), open_results=(702,), query_succeeds=False,
                    image_path=str(self.installed), wait_results=(),
                )
                kernel.CompareObjectHandles.return_value = same_object
                kernel.TerminateProcess.return_value = True
                with mock.patch.object(
                    helper.ctypes, 'WinDLL', return_value=kernel, create=True,
                ) as load_library:
                    if same_object:
                        probe._terminate_process(431, process)
                        kernel.TerminateProcess.assert_called_once_with(702, helper.FORCE_QUIT_EXIT_CODE)
                    else:
                        with self.assertRaises(helper.UpdateProcessProbeError):
                            probe._terminate_process(431, process)
                        kernel.TerminateProcess.assert_not_called()
                load_library.assert_called_once_with(
                    'KernelBase.dll', use_last_error=True, winmode=helper.LOAD_LIBRARY_SEARCH_SYSTEM32,
                )
                kernel.CompareObjectHandles.assert_called_once_with(701, 702)
                kernel.QueryFullProcessImageNameW.assert_not_called()
                kernel.CloseHandle.assert_called_once_with(702)

    def test_force_does_not_target_same_named_process_at_another_installation(self) -> None:
        """Exclude an independently installed executable before requesting access.

        Returns:
            None: No unrelated native process can be force-quit by this session.
        """
        probe, kernel = self._make_process_probe_backend(
            entries=((431, 'PHPGalleryUploader.exe'),), open_results=(701,),
            query_succeeds=True, image_path=str(self.root / 'other' / self.installed.name),
            wait_results=(helper.WAIT_TIMEOUT, helper.WAIT_TIMEOUT),
        )
        with (
            mock.patch.object(helper.ctypes, 'get_last_error', return_value=helper.ERROR_NO_MORE_FILES, create=True),
            mock.patch.object(probe, '_check_installation'),
        ):
            self.assertFalse(probe.target_running(str(self.installed)))
            with self.assertRaises(helper.UpdateProcessProbeError):
                probe.force_quit(str(self.installed))
        kernel.TerminateProcess.assert_not_called()
        self.assertIn(mock.call(701), kernel.CloseHandle.call_args_list)

    def test_installer_is_reverified_after_shutdown(self) -> None:
        """Refuse a cached setup whose bytes changed before elevation.

        Returns:
            None: Confirms installer verification fails before backend execution.
        """
        self.setup.write_bytes(b"modified setup")
        backend = FakeBackend()
        with self.assertRaises(ValueError):
            helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertEqual(0, backend.installs)

    def test_success_requires_matching_pe_version(self) -> None:
        """Installer success alone cannot claim a verified application update.

        Returns:
            None: Only matching installed version plus restart marks success.
        """
        backend = FakeBackend(version="1.2.2")
        with self.assertRaisesRegex(RuntimeError, "does not match"):
            helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertEqual([], backend.restarts)
        backend = FakeBackend()
        result = helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertIn("installed", result.message)
        self.assertTrue(result.verified)
        self.assertEqual([(str(self.installed), self.ticket.session_id)], backend.restarts)

    def test_uac_cancellation_reopens_old_application_under_original_user(self) -> None:
        """Cancellation preserves usability without claiming an update or rollback.

        Returns:
            None: Relaunches the same executable with its validated session nonce.
        """
        backend = FakeBackend(cancelled=True)
        with self.assertRaises(InterruptedError):
            helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertEqual([(str(self.installed), self.ticket.session_id)], backend.restarts)

    def test_definitive_setup_launch_refusal_restarts_only_unchanged_runtime(self) -> None:
        """Recover exact capture only when ShellExecute proves setup never started.

        Returns:
            None: Exact nonce restarts for unchanged bytes; changed runtime stays fenced.
        """
        backend = FakeBackend()
        with mock.patch.object(
            backend, "install", side_effect=helper.SetupLaunchError("refused"),
        ):
            with self.assertRaises(helper.SetupLaunchError):
                helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertEqual([(str(self.installed), self.ticket.session_id)], backend.restarts)

        changed_backend = FakeBackend()
        with (
            mock.patch.object(
                helper, "_installed_runtime_fingerprint", side_effect=[b"before", b"after"],
            ),
            mock.patch.object(
                changed_backend, "install", side_effect=helper.SetupLaunchError("refused"),
            ),
        ):
            with self.assertRaises(helper.SetupLaunchError):
                helper.perform_update(self.ticket, changed_backend, mock.Mock())
        self.assertEqual([], changed_backend.restarts)

        uncertain_backend = FakeBackend()
        with mock.patch.object(
            uncertain_backend, "install", side_effect=OSError("wait failed"),
        ):
            with self.assertRaisesRegex(OSError, "wait failed"):
                helper.perform_update(self.ticket, uncertain_backend, mock.Mock())
        self.assertEqual([], uncertain_backend.restarts)

    def test_uac_cancellation_refuses_a_changed_idle_runtime(self) -> None:
        """Check a non-capture install identity even when approval is cancelled.

        Returns:
            None: No changed runtime restarts after a definitive cancellation.
        """
        backend = FakeBackend(cancelled=True)
        idle = replace(self.ticket, resume_capture=False)
        with mock.patch.object(helper, '_installed_runtime_fingerprint', side_effect=[b'old', b'new']):
            with self.assertRaises(InterruptedError):
                helper.perform_update(idle, backend, mock.Mock())
        self.assertEqual([], backend.restarts)

    def test_windows_restart_passes_only_the_validated_update_nonce(self) -> None:
        """Relaunch uses the helper nonce without adding privilege elevation.

        Returns:
            None: The exact installed executable receives the update argument;
                malformed nonces never reach process creation.
        """
        backend = object.__new__(helper.WindowsBackend)
        nonce = self.ticket.session_id
        (self.session / 'ticket.json').write_text(json.dumps(asdict(self.ticket)), encoding='utf-8')
        with (
            mock.patch.object(helper.subprocess, "Popen") as popen,
            mock.patch.object(helper, "installed_identity", return_value=self.installed) as registered,
        ):
            backend.restart(str(self.installed), update_session=nonce)
            registered.assert_called_once_with(self.installed)
            arguments, options = popen.call_args
            self.assertEqual([str(self.installed), "--after-update", nonce], arguments[0])
            self.assertEqual(str(self.installed.parent), options["cwd"])
            self.assertEqual("1", options["env"]["PYINSTALLER_RESET_ENVIRONMENT"])
            popen.reset_mock()
            with self.assertRaises(ValueError):
                backend.restart(str(self.installed), update_session="not-a-nonce")
        popen.assert_not_called()

    def test_idle_update_restarts_without_capture_continuation(self) -> None:
        """Bind idle handoff explicitly instead of reusing a stale capture checkpoint.

        Returns:
            None: Idle restart omits --after-update; active restart keeps its exact nonce.
        """
        ticket_path = self.session / 'ticket.json'
        ticket_path.write_text(json.dumps(asdict(self.ticket)), encoding='utf-8')
        helper.bind_capture_resume(ticket_path, False)
        self.assertFalse(helper.load_ticket(ticket_path).resume_capture)
        backend = object.__new__(helper.WindowsBackend)
        with (
            mock.patch.object(helper.subprocess, 'Popen') as popen,
            mock.patch.object(helper, 'installed_identity', return_value=self.installed),
        ):
            backend.restart(str(self.installed), update_session=self.ticket.session_id)
        arguments, options = popen.call_args
        self.assertEqual([str(self.installed)], arguments[0])
        self.assertEqual(str(self.installed.parent), options["cwd"])
        self.assertEqual("1", options["env"]["PYINSTALLER_RESET_ENVIRONMENT"])
        helper.bind_capture_resume(ticket_path, True)
        with (
            mock.patch.object(helper.subprocess, 'Popen') as popen,
            mock.patch.object(helper, 'installed_identity', return_value=self.installed),
        ):
            backend.restart(str(self.installed), update_session=self.ticket.session_id)
        arguments, options = popen.call_args
        self.assertEqual(
            [str(self.installed), '--after-update', self.ticket.session_id],
            arguments[0],
        )
        self.assertEqual(str(self.installed.parent), options["cwd"])
        self.assertEqual("1", options["env"]["PYINSTALLER_RESET_ENVIRONMENT"])

    def test_launch_update_binds_idle_policy_before_helper_starts(self) -> None:
        """Persist idle restart intent before the helper process is launched.

        Returns:
            None: The launched helper observes a schema-compatible false policy.
        """
        ticket_path = self.session / 'ticket.json'
        ticket_path.write_text(json.dumps(asdict(self.ticket)), encoding='utf-8')
        asset = types.SimpleNamespace(
            version=self.ticket.target_version,
            sha256=self.ticket.expected_sha256,
            size=self.ticket.expected_size,
        )
        process = mock.Mock(spec=helper.subprocess.Popen)

        def observe_launch(path: Path) -> mock.Mock:
            """Read the durable ticket at the exact helper launch boundary.

            Args:
                path (Path): Ticket passed to the helper launcher.

            Returns:
                mock.Mock: Process double returned by the mocked launcher.
            """
            self.assertEqual(ticket_path, path)
            ticket = helper.load_ticket(path)
            self.assertFalse(ticket.resume_capture)
            self.assertEqual(1, ticket.schema)
            self.assertEqual(self.ticket.session_id, ticket.session_id)
            return process

        with (
            mock.patch.object(helper, 'installed_identity', return_value=self.installed),
            mock.patch.object(helper, 'prepare_helper', return_value=ticket_path),
            mock.patch.object(helper, 'launch_helper', side_effect=observe_launch) as launch,
        ):
            result = helper.launch_update(self.setup, asset)

        self.assertIs(process, result)
        launch.assert_called_once_with(ticket_path)

    def test_restart_required_and_unknown_codes_are_honest(self) -> None:
        """Restart-required results never prematurely relaunch the uploader.

        Returns:
            None: Reboot notices remain unverified and unknown codes still fail.
        """
        backend = FakeBackend(code=3010)
        result = helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertIn("restart required", result.message)
        self.assertFalse(result.verified)
        self.assertEqual([], backend.restarts)
        with self.assertRaisesRegex(RuntimeError, "code 42"):
            helper.perform_update(self.ticket, FakeBackend(code=42), mock.Mock())

    def test_failed_setup_resumes_only_the_byte_identical_installed_runtime(self) -> None:
        """Keep a paused capture on the original runtime after a failed setup.

        Returns:
            None: A changed _internal file keeps recovery fenced.
        """
        internal = self.installed.parent / helper.PYINSTALLER_INTERNAL_DIRECTORY
        internal.mkdir()
        library = internal / 'python314.dll'
        library.write_bytes(b'original sealed fixture')
        backend = FakeBackend(code=42)
        with self.assertRaisesRegex(RuntimeError, 'code 42'):
            helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertEqual([(str(self.installed), self.ticket.session_id)], backend.restarts)

        def failed_partial_setup(_ticket: helper.UpdateTicket, _progress: helper.Progress) -> int:
            """Change one _internal file before the injected setup failure.

            Args:
                _ticket (helper.UpdateTicket): Valid site-specific fixture ticket.
                _progress (helper.Progress): Unused setup feedback no-op.
            Returns:
                int: Synthetic nonzero setup failure exit code.
            """
            library.write_bytes(b'replaced runtime fixture')
            return 42

        backend = FakeBackend(code=42)
        with mock.patch.object(backend, 'install', side_effect=failed_partial_setup):
            with self.assertRaisesRegex(RuntimeError, 'code 42'):
                helper.perform_update(self.ticket, backend, mock.Mock())
        self.assertEqual([], backend.restarts)

    def test_launch_timeout_cancels_before_proceed_handshake(self) -> None:
        """Prevent a late helper from installing after uploader timeout.

        Returns:
            None: Launch publishes cancellation without the proceed marker.
        """
        with mock.patch.object(helper.subprocess, "Popen") as popen:
            with self.assertRaisesRegex(RuntimeError, "remains open"):
                helper.launch_helper(self.session / "ticket.json", timeout=0)
        options = popen.call_args.kwargs
        self.assertEqual("1", options["env"]["PYINSTALLER_RESET_ENVIRONMENT"])
        self.assertTrue((self.session / "cancel").is_file())
        self.assertFalse((self.session / "proceed").exists())

    def test_progress_is_bounded_numeric_and_installer_arguments_are_local(self) -> None:
        """Bound numeric status records and keep installer paths local.

        Returns:
            None: Confirms invalid progress records are rejected and generated
                arguments refer only to the verified local installation.
        """
        self.assertEqual((2, 75), helper.parse_status(b"2 75"))
        for record in (b"2 101", b"9 50", b"2 -1", b"error secret", b"2 50\nextra"):
            self.assertIsNone(helper.parse_status(record))
        arguments = helper.installer_arguments(self.ticket)
        self.assertIn("/SELFUPDATE=1", arguments)
        self.assertIn("/DIR=" + str(self.installed.parent), arguments)
        self.assertIn("/UPDATESTATUS=" + self.ticket.session_id, arguments)
        self.assertIn("/RESTARTEXITCODE=3010", arguments)

    def test_helper_dialog_waits_passively_and_exposes_one_contextual_force_action(self) -> None:
        """Exercise the normal, unknown, extended, active and terminal Qt states.

        Returns:
            None: Observes real Qt control visibility, click coalescing, and
                actual setup progress at a narrow dialog width.
        """
        if UpdateProgressDialog is None:
            self.skipTest("PySide6 is unavailable")
        app = QApplication.instance() or QApplication([])
        request = mock.Mock()
        helper.configure_language('en')
        dialog = UpdateProgressDialog(request)
        dialog.resize(dialog.minimumWidth(), dialog.sizeHint().height())
        dialog.show()
        self.addCleanup(dialog.finish)
        heading = dialog.findChild(QLabel, 'updateHeading')
        duration = dialog.findChild(QLabel, 'updateDuration')
        force = dialog.findChild(QPushButton, 'forceQuitButton')
        notice = dialog.findChild(QLabel, 'forceQuitNotice')
        bar = dialog.findChild(QProgressBar, 'updateProgress')
        percent = dialog.findChild(QLabel, 'updatePercent')

        dialog.show_shutdown('EXITING', False, False, False)
        self.assertIn('close', heading.text())
        self.assertFalse(force.isVisible())
        self.assertEqual((0, 0), (bar.minimum(), bar.maximum()))
        self.assertFalse(dialog.close())
        dialog.reject()
        self.assertTrue(dialog.isVisible())

        dialog.show_shutdown('UNKNOWN', False, False, False)
        self.assertIn('Windows', heading.text())
        self.assertFalse(percent.isVisible())
        elapsed = mock.Mock()
        elapsed.elapsed.return_value = 65_000
        with mock.patch.object(dialog, '_elapsed', elapsed):
            dialog._show_elapsed()
        self.assertIn('1:05', duration.text())

        dialog.show_shutdown('UNKNOWN', True, False, False)
        self.assertTrue(force.isVisible())
        self.assertTrue(notice.isVisible())
        self.assertIn('interrupt', notice.text())
        force.click()
        force.click()
        request.assert_called_once_with()
        dialog.show_shutdown('EXITING', True, False, True)
        self.assertTrue(force.isEnabled())
        self.assertIn('window or tray', notice.text())

        dialog.show_shutdown('EXITED', False, False, False)
        self.assertFalse(force.isVisible())
        dialog.show_progress((2, 67))
        self.assertEqual(67, bar.value())
        self.assertEqual('67%', percent.text())
        dialog.show_progress((4, 100))
        self.assertFalse(percent.isVisible())
        self.assertEqual((0, 0), (bar.minimum(), bar.maximum()))
        dialog.show_result('Close this message.')
        self.assertFalse(bar.isVisible())
        self.assertTrue(dialog.close())
        app.processEvents()


    def test_helper_progress_window_uses_qt_and_closes_only_on_success(self) -> None:
        """Exercise the real Qt terminal dialog with a controlled update result.

        Returns:
            None: Verified success closes automatically; failures and reboot
                notices stay visible with an enabled Close button.
        """
        if QTimer is None or QApplication is None or QDialog is None or QPushButton is None:
            self.skipTest("PySide6 is unavailable")
        helper_qt = mock.patch.multiple(
            helper, QTimer=QTimer, QApplication=QApplication,
            UpdateProgressDialog=UpdateProgressDialog,
        )
        helper_qt.start()
        self.addCleanup(helper_qt.stop)
        app = QApplication.instance() or QApplication([])
        dialog_exec = QDialog.exec

        for outcome in (
            helper.UpdateOutcome("installed", True),
            helper.UpdateOutcome("Windows restart required", False),
            RuntimeError("setup failed"),
        ):
            with self.subTest(outcome=outcome):
                (self.session / "proceed").write_text("1", encoding="ascii")
                (self.session / "completed").unlink(missing_ok=True)
                (self.session / "ready").unlink(missing_ok=True)
                result_options = ({"side_effect": outcome} if isinstance(outcome, Exception)
                                  else {"return_value": outcome})
                progress_dialog: list[QDialog] = []
                failure_dismissal: list[tuple[bool, bool]] = []

                def capture_progress_dialog(dialog: QDialog) -> int:
                    """Retain the exact helper dialog entering its native loop.

                    Args:
                        dialog (QDialog): Dialog whose exec method the helper invokes.
                    Returns:
                        int: Result of the original native modal event loop.
                    """
                    if dialog.windowTitle() == "PHP Gallery Uploader update":
                        progress_dialog.append(dialog)
                    return dialog_exec(dialog)

                def close_after_failure() -> None:
                    """Dismiss only the real dialog after its failure is visible.

                    Returns:
                        None: Clicks the visible failure dialog or schedules another check.
                    """
                    if progress_dialog:
                        dialog = progress_dialog[-1]
                        close = dialog.findChild(QPushButton, "updateCloseButton")
                        if close is not None and close.isVisible() and close.isEnabled():
                            failure_dismissal.append((
                                dialog.isVisible(), close.isEnabled(),
                            ))
                            close.click()
                            return
                    QTimer.singleShot(10, close_after_failure)

                if isinstance(outcome, Exception) or not outcome.verified:
                    QTimer.singleShot(0, close_after_failure)
                with (
                    mock.patch.object(helper, "load_ui_language", return_value="en"),
                    mock.patch.object(helper, "load_ticket", return_value=self.ticket),
                    mock.patch.object(helper, "installed_identity"),
                    mock.patch.object(helper, "WindowsBackend"),
                    mock.patch.object(helper.sys, "executable", str(self.session / "helper.exe")),
                    mock.patch.object(helper, "perform_update", **result_options),
                    mock.patch.object(QDialog, "exec", new=capture_progress_dialog),
                    mock.patch.object(helper.threading, "Thread",
                        side_effect=lambda **kwargs: types.SimpleNamespace(start=kwargs["target"])),
                ):
                    code = helper.main(str(self.session / "ticket.json"))
                self.assertEqual(1 if isinstance(outcome, Exception) else 0, code)
                self.assertEqual(1, len(progress_dialog))
                if isinstance(outcome, Exception) or not outcome.verified:
                    self.assertEqual([(True, True)], failure_dismissal)
                else:
                    self.assertEqual([], failure_dismissal)
                self.assertTrue((self.session / "completed").is_file())
                self.assertFalse(any(isinstance(widget, QDialog) and widget.isVisible()
                                     for widget in app.topLevelWidgets()))


if __name__ == "__main__":
    unittest.main()
