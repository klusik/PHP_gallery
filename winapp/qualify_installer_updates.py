# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/qualify_installer_updates.py
# Module Type: Hosted Windows Qt update qualification
# Purpose: Exercise an authenticated Qt predecessor to candidate in-place upgrade.
# Responsibilities: Verify the release asset and retain isolated profile evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Qualify a Qt in-place Windows installer update using an isolated profile."""

import argparse
import atexit
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import time
from collections import deque
from collections.abc import Callable
from contextlib import closing
from traceback import walk_tb
from typing import TypeVar
from urllib.request import Request, urlopen
from uuid import uuid4

from qt_installer_tools import (
    FrozenHelperDiagnostics, INSTALLED_SMOKE_SECONDS, PREDECESSOR_QT_CHILD_OPTION,
    PREDECESSOR_QT_STARTUP_DIRECTORY, exercise_frozen_update_helper,
    _process_image_rows, install_setup, installed_product_version,
    installed_window, observe_qt_start, request_window_close,
    seed_predecessor_qt_profile, system_only_environment, wait_for_desktop_exit,
)
from qt_installer_update_feed import FIXTURE_IO_SECONDS, InstallerUpdateFeed
from uploader.config import save_ui_language
from uploader.credential_store import WindowsCredentialStore
from uploader.dependency_versions import dependency_versions
from uploader.diagnostics import redact_text
from uploader.gallery_catalogue_cache import (
    GalleryCatalogueCache, GalleryCatalogueSnapshot,
)
from uploader.gallery_media_cache import GalleryMediaCache, MEDIA_CACHE_MAX_BYTES
from uploader.models import ActivityEvent, ImportJob, JsonValue
from uploader.update_incidents import read_setup_refusal, read_update_incidents
from uploader.update_helper import FORCE_QUIT_EXIT_CODE, SHUTDOWN_POLL_SECONDS, WindowsBackend
from uploader.state_store import (
    JobStateStore, atomic_write_json, _ACTIVITY_HISTORY_MAX_BYTES,
    _ACTIVITY_HISTORY_MAX_EVENTS, _ACTIVITY_HISTORY_SCHEMA_VERSION,
    _is_valid_activity_row, _reject_mode_history_constant,
    _strict_mode_history_float, _strict_mode_history_object,
    load_recent_gallery_addresses, save_recent_gallery_addresses,
)
from uploader.windows_file_identity import (
    FILE_ATTRIBUTE_REPARSE_POINT,
)
from uploader.flight_jobs import (
    SessionPlan, WorkspaceLease,
    connection_binding, saved_flights,
)
from uploader.watcher.profile import WATCHER_PREFERENCE_TYPES, WatcherProfile


# Purpose: Identify the released Qt WinApp baseline for in-place qualification.
# Type: str. Units: GitHub release tag, exact commit and setup asset.
PUBLIC_REPOSITORY_API = "https://api.github.com/repos/klusik/PHP_gallery/"
PUBLIC_CURRENT_ONEDIR_TAG = "v_1.10.1"
PUBLIC_CURRENT_ONEDIR_COMMIT = "1888993de210d998c9ce11a31b3b2f2064b4df78"
PUBLIC_CURRENT_ONEDIR_VERSION = "2.1.2"
PUBLIC_CURRENT_ONEDIR_ASSET = "PHPGalleryUploader-2.1.2-Setup.exe"
# Purpose: Reproduce the reported upgrade from the authentic installed version.
# Type: str. Units: pinned public release identity and installer asset.
# Scope: independent 2.2.1 in-place upgrade journey.
# Consumers: _qualify_reported_predecessor.
# Rationale: reproduce the reported upgrade from the exact published bytes.
PUBLIC_STALE_SLOT_ONEDIR_TAG = "v_1.11.1"
PUBLIC_STALE_SLOT_ONEDIR_COMMIT = "a4db2c0821f3eda9cd816010155485ee17ae8a93"
PUBLIC_STALE_SLOT_ONEDIR_VERSION = "2.2.1"
PUBLIC_STALE_SLOT_ONEDIR_ASSET = "PHPGalleryUploader-2.2.1-Setup.exe"
# Purpose: Pin the 55,758,576-byte published setup asset before installation.
# Type: int. Units: bytes. Scope: authenticated WinApp 2.2.1 Setup.
# Consumers: _qualify_reported_predecessor. Rationale: pin the released size.
PUBLIC_STALE_SLOT_ONEDIR_SIZE = 55_758_576
PUBLIC_STALE_SLOT_ONEDIR_SHA256 = (
    "2d80fa39397d7033130b9b740f0de5b3147ea93a170510f31d40661c87d81b6b"
)
# Historical onefile input retained by packaging metrics; it is not an active
# frontend migration journey.
PUBLIC_STABLE_TAG = "v_1.7.1"
PUBLIC_STABLE_COMMIT = "b63d6d5e5bee014ab3750080833f49dcc27e9a34"
PUBLIC_STABLE_ASSET = "PHPGalleryUploader-1.7.1-Setup.exe"
PUBLIC_SETUP_MAX_BYTES = 48 * 1024 * 1024
# Purpose: Require one canonical setup filename for candidate and predecessor.
# Type: str. Units: filename template. Scope: Qt update qualification.
COMMON_SETUP_NAME_TEMPLATE = "PHPGalleryUploader-{version}-Setup.exe"
HTTP_TIMEOUT_SECONDS = 45
RELEASE_METADATA_MAX_BYTES = 4 * 1024 * 1024
PUBLIC_ONEDIR_MAX_BYTES = 64 * 1024 * 1024
QUALIFICATION_REPORT_MAX_BYTES = 16 * 1024
# Purpose: Keep historical failure detail independent of the installed report's size cap.
# Type: int. Units: UTF-8 bytes. Scope: one failed 2.2.1 qualifier artifact.
# Consumers: main. Rationale: Fits fixed phase records and bounded traceback metadata.
HISTORICAL_FAILURE_MAX_BYTES = 8 * 1024
# Purpose: Preserve the failing operation, its immediate cause and any nested context.
# Type: int. Units: exceptions. Scope: one historical qualifier exception chain.
# Consumers: _historical_exception_chain. Rationale: Bound the retained causality stack.
HISTORICAL_EXCEPTION_DEPTH = 4
# Purpose: Retain the immediate caller and the failing statement for each exception.
# Type: int. Units: stack frames. Scope: one serialized exception.
# Consumers: _historical_exception_chain. Rationale: Omit remote caller boilerplate.
HISTORICAL_EXCEPTION_FRAMES = 4
# Linked from the installed report and retained by its existing artifact owner.
HISTORICAL_FAILURE_FILE = "historical-2.2.1-failure.json"
# Purpose: Bound native UI Automation polling for the real updater journey.
# Type: int. Units: seconds. Scope: one Windows qualification interaction.
# Consumers: NativeUpdateUi. Rationale: fail promptly on a missing UI surface.
NATIVE_UI_TIMEOUT_SECONDS = 90
# Purpose: Bound native Setup and automatic restart after accepting the update.
# Type: int. Units: seconds. Scope: one isolated installed-UI update journey.
# Consumers: _exercise_live_update. Rationale: Allow Windows extraction on CI.
NATIVE_INSTALL_SECONDS = 180
# Purpose: Keep a small private startup excerpt for each native journey.
# Type: int. Units: bytes. Scope: one isolated qualification log tail.
# Consumers: _record_live_restart. Rationale: Three short excerpts fit the report.
LIVE_STARTUP_LOG_BYTES = 2048
# Purpose: Keep a same-installation launcher alive after normal GUI shutdown.
# Type: int. Units: Win32 flags. Scope: qualification-owned child creation only.
# Consumers: _exercise_live_update. Rationale: CREATE_SUSPENDED maps the real
# executable without letting a second application touch the test profile.
QUALIFICATION_CREATE_SUSPENDED = 0x00000004
PUBLIC_LIVE_TAG = 'v_1.14.0'
PUBLIC_LIVE_COMMIT = 'acf00de51d714a525b68d8a5bf8f54c397dbc94b'
PUBLIC_LIVE_VERSION = '2.4.0'
PUBLIC_LIVE_DIGEST = 'c14ccf330c890f5b9b0b132f1e07f3d1cbb26beaecd6e49062be5eb025c41f15'
# Purpose: Pin the exact published WinApp 2.4.0 Setup before executing it.
# Type: int. Units: bytes. Scope: first-hop Windows lifecycle qualification.
# Consumers: qualify_live_updates. Rationale: corroborate immutable public metadata.
PUBLIC_LIVE_SIZE = 56_302_898
UPDATER_HEADER_BUTTON = 'Check for updates or open the available update'
_Observed = TypeVar('_Observed')


class NativeUpdateUi:
    """Drive exact installed windows through their native automation controls."""

    def __init__(self, process_id: int) -> None:
        """Bind automation to one known, installer-owned process.

        Args:
            process_id (int): Original app, replacement app, or staged helper PID.
        Returns:
            None: Retains only the known process identity for UI selection.
        Raises:
            RuntimeError: Native window automation is unavailable.
        """
        if os.name != 'nt' or process_id <= 0:
            raise RuntimeError('Native updater UI qualification requires Windows.')
        self.process_id = process_id

    def _button_command(
        self, name: str, title: str, invoke: bool,
    ) -> tuple[list[str], dict[str, str]]:
        """Prepare a process-scoped native UIA command with separate inputs.

        Args:
            name (str): Exact English name from the installed UI.
            title (str): Exact top-level title or empty string for any owned window.
            invoke (bool): Invoke its action, or prove that the control exists.
        Returns:
            tuple[list[str], dict[str, str]]: PowerShell arguments and its child
                environment holding the exact PID and accessibility criteria.
        """
        script = """
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName UIAutomationClient
Add-Type -AssemblyName UIAutomationTypes
Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
public static class QualificationWindows {
    private delegate bool Visit(IntPtr window, IntPtr context);
    [DllImport("user32.dll")] private static extern bool EnumWindows(Visit visit, IntPtr context);
    [DllImport("user32.dll")] private static extern bool IsWindowVisible(IntPtr window);
    [DllImport("user32.dll")] private static extern uint GetWindowThreadProcessId(IntPtr window, out uint owner);
    public static IntPtr[] ForProcess(uint processId) {
        var windows = new List<IntPtr>();
        EnumWindows((window, context) => {
            uint owner;
            GetWindowThreadProcessId(window, out owner);
            if (owner == processId && IsWindowVisible(window)) windows.Add(window);
            return true;
        }, IntPtr.Zero);
        return windows.ToArray();
    }
}
'@
$ui = [System.Windows.Automation.AutomationElement]
$pc = [System.Windows.Automation.PropertyCondition]
$ts = [System.Windows.Automation.TreeScope]
$conditions = [System.Windows.Automation.Condition[]]@(
    $pc::new($ui::NameProperty, $env:WINAPP_UI_BUTTON)
    $pc::new($ui::ControlTypeProperty, [System.Windows.Automation.ControlType]::Button)
    $pc::new($ui::IsEnabledProperty, $true)
    $pc::new($ui::IsOffscreenProperty, $false)
)
$button = [System.Windows.Automation.AndCondition]::new($conditions)
$timer = [Diagnostics.Stopwatch]::StartNew()
$matchedWindow = $false
while ($timer.Elapsed.TotalSeconds -lt [int]$env:WINAPP_UI_TIMEOUT) {
    foreach ($handle in [QualificationWindows]::ForProcess([uint32]$env:WINAPP_UI_PID)) {
        try {
            $window = $ui::FromHandle($handle)
            if ($window.Current.ProcessId -ne [int]$env:WINAPP_UI_PID) { continue }
            if ($env:WINAPP_UI_WINDOW -and $window.Current.Name -ne $env:WINAPP_UI_WINDOW) { continue }
            $matchedWindow = $true
            $found = $window.FindFirst($ts::Descendants, $button)
            if ($null -ne $found) {
                if ($env:WINAPP_UI_INVOKE -eq '1') {
                    $pattern = $found.GetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern)
                    $pattern.Invoke()
                }
                exit 0
            }
        } catch [System.Windows.Automation.ElementNotAvailableException] {
            continue
        }
    }
    Start-Sleep -Milliseconds 100
}
if (-not $matchedWindow) { exit 22 }
exit 21
"""
        # A dedicated MTA client can call the Qt automation provider while
        # the target's GUI thread is processing a native modal dialog.
        return [
            'powershell.exe', '-NoProfile', '-NonInteractive', '-Mta', '-EncodedCommand',
            base64.b64encode(script.encode('utf-16le')).decode('ascii'),
        ], {
            **os.environ,
            'WINAPP_UI_PID': str(self.process_id), 'WINAPP_UI_BUTTON': name,
            'WINAPP_UI_WINDOW': title, 'WINAPP_UI_INVOKE': '1' if invoke else '0',
            'WINAPP_UI_TIMEOUT': str(NATIVE_UI_TIMEOUT_SECONDS),
        }

    def button(self, name: str, *, title: str = '', invoke: bool = True) -> None:
        """Find a visible enabled Button in the exact Qt process using UIA.

        Args:
            name (str): Exact English name from the installed UI.
            title (str): Optional exact title of the owning native top-level window.
            invoke (bool): Invoke its action, or prove that the control exists.
        Returns:
            None: One owned control matched and, when requested, was invoked.
        Raises:
            RuntimeError: The expected automation control was unavailable.
        """
        command, environment = self._button_command(name, title, invoke)
        result = subprocess.run(
            command, env=environment,
            capture_output=True, check=False,
            timeout=NATIVE_UI_TIMEOUT_SECONDS + FIXTURE_IO_SECONDS,
        )
        if result.returncode:
            raise RuntimeError(
                f'Native updater button was unavailable: {name} (UIA exit {result.returncode}).'
            )

    def confirm_install(self) -> None:
        """Invoke Install and accept its actual modal dialog on a second client.

        Returns:
            None: Both owned UI Automation actions have completed.
        Raises:
            RuntimeError: The install controls did not complete in the test desktop.
        """
        command, environment = self._button_command('Install update', '', True)
        # A synchronous Invoke on this button can stay inside QMessageBox
        # until the operator chooses Yes. Keep both actual UI actions live.
        with subprocess.Popen(
            command, env=environment, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        ) as opening:
            try:
                self.button('Yes', title='Install update')
                if opening.wait(timeout=FIXTURE_IO_SECONDS) != 0:
                    raise RuntimeError('Native Install update did not complete its UIA invocation.')
            finally:
                if opening.poll() is None:
                    opening.terminate()


# Purpose: Identify a real Inno Setup refusal before files are replaced.
# Type: int. Units: process exit code. Scope: the disposable ownership check.
# Consumers: qualify_updates. Rationale: exit 7 marks Preparing to Install
# refusal without a requested Windows restart.
SETUP_PREPARATION_REFUSED_EXIT = 7
SYNTHETIC_WATCHER_URL = "http://localhost:9/index.php?page=upload_automation_upload"
SYNTHETIC_WATCHER_KEY = "F3_SYNTHETIC_ONLY_NO_GALLERY_ACCESS"
# Purpose: Size the random non-secret Credential Manager sentinel.
# Type: int. Units: bytes. Scope: hosted profile preservation check.
# Consumers: qualify_updates. Rationale: valid opaque payload without real access.
SYNTHETIC_CREDENTIAL_BYTES = 48
# Purpose: Retain a small real thumbnail-cache preference in the isolated profile.
# Type: int. Units: bytes. Scope: synthetic hosted profile's shared thumbnail cache.
# Consumers: _seed_durable_profile_state. Rationale: 8 MiB is enough for the tiny fixture.
SYNTHETIC_THUMBNAIL_LIMIT_BYTES = 8 * 1024 * 1024
# Purpose: Bound pre/post snapshots of durable profile state used by F3.
# Type: int. Units: filesystem entries. Scope: app and local data profile roots.
# Consumers: _snapshot_durable_profile_state. Rationale: synthetic state stays small.
PROFILE_SNAPSHOT_MAX_ENTRIES = 1024
# Purpose: Bound total bytes read while preserving isolated durable profile evidence.
# Type: int. Units: bytes. Scope: app and local data profile roots.
# Consumers: _snapshot_durable_profile_state. Rationale: covers saved PDF and cache fixtures.
PROFILE_SNAPSHOT_MAX_BYTES = 32 * 1024 * 1024
# Purpose: Provide one valid, non-secret PNG object to exercise the local media cache.
# Type: str. Units: base64-encoded bytes. Scope: synthetic cache fixture.
# Consumers: _seed_durable_profile_state. Rationale: a 1x1 transparent image has no gallery data.
SYNTHETIC_CACHE_PNG_BASE64 = (
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO7+7I8AAAAASUVORK5CYII="
)
# Purpose: Bind synthetic saved catalogue rows without contacting a gallery.
# Type: str. Units: HTTPS issuer. Scope: isolated local cache/profile fixtures.
# Consumers: _seed_durable_profile_state. Rationale: reserved example domain has no live account.
SYNTHETIC_GALLERY_ISSUER = "https://qualification.example"
# Purpose: Seed a valid non-pending Watcher scan cadence in each isolated profile.
# Type: float. Units: seconds. Scope: synthetic Watcher preference.
# Consumers: _seed_durable_profile_state. Rationale: conservative fixture cadence is not run.
SYNTHETIC_WATCH_INTERVAL_SECONDS = 30.0
# Purpose: Seed a valid Watcher file-stability threshold without scanning files.
# Type: float. Units: seconds. Scope: synthetic Watcher preference.
# Consumers: _seed_durable_profile_state. Rationale: settings are persisted only, never executed.
SYNTHETIC_WATCH_STABLE_SECONDS = 2.0
def _read_url(
    url: str, maximum_bytes: int = RELEASE_METADATA_MAX_BYTES, *, api_token: str = "",
) -> bytes:
    """Read one HTTPS response with a fixed GitHub API identity.

    Args:
        url (str): Public GitHub API or release-asset HTTPS URL.
        maximum_bytes (int): Maximum complete response body accepted.
        api_token (str): Optional Actions token for this repository's metadata only.
    Returns:
        bytes: Complete response body.
    Raises:
        RuntimeError: The request is not HTTPS or exceeds its bounded operation.
    """
    if not url.startswith("https://"):
        raise RuntimeError("Update qualification accepts HTTPS sources only.")
    request = Request(url, headers={
        "Accept": "application/vnd.github+json",
        "User-Agent": "PHP-Gallery-WinApp-update-qualification",
        "X-GitHub-Api-Version": "2022-11-28",
    })
    if api_token and url.startswith(PUBLIC_REPOSITORY_API):
        request.add_unredirected_header("Authorization", f"Bearer {api_token}")
    with urlopen(request, timeout=HTTP_TIMEOUT_SECONDS) as response:
        if response.status != 200:
            raise RuntimeError("GitHub returned a non-success response.")
        declared_size = response.headers.get("Content-Length")
        if declared_size is not None and int(declared_size) > maximum_bytes:
            raise RuntimeError("GitHub response exceeds the qualification size limit.")
        payload = response.read(maximum_bytes + 1)
        if len(payload) > maximum_bytes:
            raise RuntimeError("GitHub response exceeds the qualification size limit.")
        return payload


def _verify_release_tag_commit(tag: str, expected_commit: str, api_token: str) -> None:
    """Resolve one public Git tag to its expected immutable commit.

    Args:
        tag (str): Exact public release tag to resolve.
        expected_commit (str): Full commit SHA pinned by the qualification.
        api_token (str): Hosted token restricted to this repository's API requests.
    Returns:
        None: The tag ref resolves directly or through one annotated tag.
    Raises:
        RuntimeError: The tag ref is missing, malformed or points elsewhere.
    """
    base = PUBLIC_REPOSITORY_API + "git/"
    reference = json.loads(_read_url(
        base + "ref/tags/" + tag, api_token=api_token,
    ).decode("utf-8"))
    tag_object = reference.get("object")
    if not isinstance(tag_object, dict):
        raise RuntimeError("Public release tag reference is malformed.")
    if tag_object.get("type") == "tag":
        annotation = json.loads(
            _read_url(base + "tags/" + str(tag_object.get("sha", "")), api_token=api_token)
            .decode("utf-8"),
        )
        tag_object = annotation.get("object")
    if (not isinstance(tag_object, dict)
            or tag_object.get("type") != "commit"
            or tag_object.get("sha") != expected_commit):
        raise RuntimeError("Public release tag does not resolve to its pinned commit.")


def fetch_public_release_asset(
    destination: Path, *, tag: str, expected_commit: str, version: str,
    asset_name: str, maximum_bytes: int, expected_size: int | None = None,
    expected_sha256: str | None = None, api_token: str = "",
) -> tuple[int, str]:
    """Download one published setup after checking its full release identity.

    Args:
        destination (Path): Runner-owned destination for the verified installer.
        tag (str): Exact public tag attached to the release.
        expected_commit (str): Full immutable commit for the tag and release.
        version (str): Application version required in update metadata.
        asset_name (str): Exact setup filename in both release descriptors.
        maximum_bytes (int): Maximum response size permitted for this setup.
        expected_size (int | None): Optional pinned byte count for the release.
        expected_sha256 (str | None): Optional pinned lowercase SHA-256 digest.
        api_token (str): Hosted token restricted to this repository's API requests.
    Returns:
        tuple[int, str]: Published byte size and lowercase SHA-256 digest.
    Raises:
        RuntimeError: Tag, release, descriptor or downloaded bytes do not match.
    """
    api = PUBLIC_REPOSITORY_API + "releases/tags/" + tag
    release = json.loads(_read_url(api, api_token=api_token).decode("utf-8"))
    _verify_release_tag_commit(tag, expected_commit, api_token)
    if (release.get("tag_name") != tag
            or release.get("draft") is not False
            or release.get("prerelease") is not False
            or release.get("target_commitish") != expected_commit):
        raise RuntimeError("Public release identity does not match its checkpoint.")
    matches = [
        asset for asset in release.get("assets", [])
        if asset.get("name") == asset_name
    ]
    if len(matches) != 1:
        raise RuntimeError("The published setup is missing or ambiguous.")
    asset = matches[0]
    digest = asset.get("digest", "")
    size = asset.get("size")
    url = asset.get("browser_download_url", "")
    release_asset_prefix = (
        "https://github.com/klusik/PHP_gallery/releases/download/" + tag + "/"
    )
    if (type(size) is not int or size <= 0
            or not re.fullmatch(r"sha256:[0-9a-f]{64}", digest)
            or url != release_asset_prefix + asset_name
            or (expected_size is not None and size != expected_size)
            or (expected_sha256 is not None
                and digest != "sha256:" + expected_sha256)):
        raise RuntimeError("The published setup metadata is incomplete or changed.")
    metadata_assets = [
        item for item in release.get("assets", [])
        if item.get("name") == "winapp-update.json"
    ]
    if len(metadata_assets) != 1:
        raise RuntimeError("The published update metadata is missing or ambiguous.")
    metadata_url = metadata_assets[0].get("browser_download_url", "")
    if metadata_url != release_asset_prefix + "winapp-update.json":
        raise RuntimeError("Published update metadata URL is outside the pinned release.")
    update_metadata = json.loads(
        _read_url(metadata_url).decode("utf-8")
    )
    descriptors = [
        item for item in update_metadata.get("assets", [])
        if item.get("name") == asset_name
    ]
    if (len(descriptors) != 1
            or descriptors[0].get("version") != version
            or descriptors[0].get("size") != size
            or descriptors[0].get("sha256") != digest.removeprefix("sha256:")):
        raise RuntimeError("Published update metadata disagrees with the release asset.")
    payload = _read_url(url, maximum_bytes)
    actual = hashlib.sha256(payload).hexdigest()
    if len(payload) != size or actual != digest.removeprefix("sha256:"):
        raise RuntimeError("Published setup bytes do not match release metadata.")
    destination.parent.mkdir(parents=True, exist_ok=True)
    destination.write_bytes(payload)
    print(f"Verified public {tag} setup: {size} bytes sha256={actual}", flush=True)
    return size, actual


def fetch_public_stable_asset(destination: Path, *, api_token: str = "") -> tuple[int, str]:
    """Fetch the authenticated historical onefile artifact used by metrics.

    Args:
        destination (Path): File path where the verified release bytes are written.
        api_token (str): Optional GitHub API token for release metadata requests.
    Returns:
        tuple[int, str]: Verified asset byte count and lowercase SHA-256 digest.
    """
    return fetch_public_release_asset(
        destination, tag=PUBLIC_STABLE_TAG, expected_commit=PUBLIC_STABLE_COMMIT,
        version="1.7.1", asset_name=PUBLIC_STABLE_ASSET,
        maximum_bytes=PUBLIC_SETUP_MAX_BYTES, api_token=api_token,
    )


def _require_standard_setup(setup: Path, version: str, role: str) -> None:
    """Require a qualification input to use the shared installer asset name.

    Args:
        setup (Path): Build artifact passed into an installed update journey.
        version (str): Exact application version embedded in the setup.
        role (str): Fixed name of the qualification journey input.
    Returns:
        None: The standard all-backends setup name matches the requested version.
    Raises:
        RuntimeError: The setup is missing or its filename names another version.
    """
    expected = COMMON_SETUP_NAME_TEMPLATE.format(version=version)
    if not setup.is_file() or setup.name != expected:
        raise RuntimeError(f"{role} must be the common installer asset {expected}.")


def _run_setup(setup: Path, install: Path, work: Path) -> None:
    """Install one exact setup silently into its dedicated registered path.

    Args:
        setup (Path): Verified or current hosted qualification setup.
        install (Path): Unique installation directory registered by Inno Setup.
        work (Path): Private log owner for this setup invocation.
    Returns:
        None: Setup returns successfully after its install transaction.
    Raises:
        subprocess.SubprocessError: Setup failed or exceeded its deadline.
    """
    work.mkdir(parents=True, exist_ok=True)
    subprocess.run([
        str(setup), "/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART",
        "/NOICONS", "/DIR=" + str(install), "/LOG=" + str(work / "setup.log"),
    ], cwd=work, check=True, timeout=INSTALLED_SMOKE_SECONDS)


def _mark_evidence(
    evidence: list[dict[str, str]], name: str, status: str, detail: str,
) -> None:
    """Update or append one bounded, path-free hosted scenario result.

    Args:
        evidence (list[dict[str, str]]): Current ordered result rows.
        name (str): Stable machine-readable scenario name.
        status (str): RUNNING, PASS, or FAIL.
        detail (str): Short non-sensitive evidence summary.
    Returns:
        None: Replaces the matching scenario row or appends a new one.
    Raises:
        ValueError: A report field does not match its bounded schema.
    """
    if (not re.fullmatch(r"[a-z0-9-]{1,48}", name)
            or status not in ("RUNNING", "PASS", "FAIL")
            or len(detail) > 240 or "\\" in detail or ":\\" in detail):
        raise ValueError("Qualification evidence fields are invalid.")
    row = {"name": name, "status": status, "detail": detail}
    for index, previous in enumerate(evidence):
        if previous["name"] == name:
            evidence[index] = row
            return
    evidence.append(row)


def _seed_durable_profile_state(
    profile: Path, local_profile: Path, synthetic_watch_folder: Path,
    binding: str, account_id: int,
) -> tuple[str, str]:
    """Create representative app-owned state without any live account data.

    Args:
        profile (Path): Isolated APPDATA product profile.
        local_profile (Path): Isolated LOCALAPPDATA product profile.
        synthetic_watch_folder (Path): Empty no-network target saved for Watcher.
        binding (str): Hash-only fingerprint of the synthetic local endpoint.
        account_id (int): Random synthetic account namespace for local catalogue data.
    Returns:
        tuple[str, str]: Synthetic Import job ID and SHA-256 cache object key.
    Raises:
        RuntimeError: An app-owned fixture could not be persisted and read back.
    """
    profile.mkdir(parents=True, exist_ok=True)
    local_profile.mkdir(parents=True, exist_ok=True)
    synthetic_watch_folder.mkdir(parents=True, exist_ok=True)
    (profile / "config.json").write_text(json.dumps({
        "gallery_url": SYNTHETIC_WATCHER_URL,
        "api_key": SYNTHETIC_WATCHER_KEY,
        "watched_folder": str(synthetic_watch_folder),
        "close_to_tray": False,
        "start_with_windows": False,
        "watch_recursive": False,
    }), encoding="utf-8")
    save_recent_gallery_addresses(
        profile / "recent-gallery-addresses.json", (SYNTHETIC_GALLERY_ISSUER,),
    )
    if load_recent_gallery_addresses(
            profile / "recent-gallery-addresses.json") != (SYNTHETIC_GALLERY_ISSUER,):
        raise RuntimeError("Synthetic recent gallery preference failed readback.")

    state_store = JobStateStore(profile / "upload_state.json")
    import_job = ImportJob.create(
        "files", "Synthetic qualification history", "Qualification gallery",
    )
    state_store.save_job(import_job)
    import_job.finished_at = time.time()
    state_store.save_job(import_job)
    state_store.append_event(ActivityEvent(
        level="info", message="Synthetic update qualification activity",
        operation="qualification",
    ))
    if (state_store.get_job(import_job.id) is None
            or not any(
                event.message == "Synthetic update qualification activity"
                for event in state_store.list_events()
            )):
        raise RuntimeError("Synthetic Import history or Activity could not be read back.")

    png = base64.b64decode(SYNTHETIC_CACHE_PNG_BASE64, validate=True)
    cache_key = hashlib.sha256(png).hexdigest()
    media_cache = GalleryMediaCache(
        local_profile / "photo-cache", MEDIA_CACHE_MAX_BYTES, thumbnails=True,
    )
    if not media_cache.set_thumbnail_limit_bytes(SYNTHETIC_THUMBNAIL_LIMIT_BYTES):
        raise RuntimeError("Synthetic thumbnail cache preference could not be saved.")
    if not media_cache.write(
        cache_key, png, "image/png", '"' + cache_key + '"',
    ):
        raise RuntimeError("Synthetic thumbnail cache object could not be written.")
    if media_cache.read(cache_key) is None:
        raise RuntimeError("Synthetic thumbnail cache object could not be verified.")
    catalogue_binding = hashlib.sha256(json.dumps(
        [SYNTHETIC_GALLERY_ISSUER, account_id, "gallery.read"],
        separators=(",", ":"),
    ).encode("utf-8")).hexdigest()
    catalogue = GalleryCatalogueCache(
        local_profile / "catalogue-cache", catalogue_binding,
    )
    if not catalogue.save(GalleryCatalogueSnapshot(())):
        raise RuntimeError("Synthetic gallery catalogue cache could not be saved.")
    if catalogue.load() != GalleryCatalogueSnapshot(()):
        raise RuntimeError("Synthetic gallery catalogue cache could not be verified.")

    flight_root = profile / "flights"
    flight_root.mkdir(parents=True, exist_ok=True)
    preferences: dict[str, str | float | bool] = {
        "watched_folder": str(synthetic_watch_folder),
        "scan_interval_seconds": SYNTHETIC_WATCH_INTERVAL_SECONDS,
        "stable_seconds": SYNTHETIC_WATCH_STABLE_SECONDS,
        "attach_sim_camera_metadata": False,
        "delete_uploaded_files": False,
        "watch_recursive": False,
        "sync_utc_time": False,
    }
    if preferences.keys() != WATCHER_PREFERENCE_TYPES.keys():
        raise RuntimeError("Synthetic Watcher preferences do not match the app schema.")
    lease = WorkspaceLease(flight_root)
    try:
        WatcherProfile(False, binding, preferences).save(lease)
    finally:
        lease.release()

    saved_directory = flight_root / uuid4().hex
    saved_directory.mkdir()
    SessionPlan(
        directory=saved_directory, binding=binding, languages=(),
        reports_enabled=False, completed=True, local_only=True,
    ).save()
    (saved_directory / "session.json").write_text(json.dumps({
        "started_utc": "2026-11-26T00:00:00+00:00",
        "aircraft": "Synthetic qualification flight",
        "sample_count": 1,
        "recording_ended": True,
        "gallery_identity": "",
    }), encoding="utf-8")
    reports = saved_directory / "reports"
    reports.mkdir()
    (reports / "Synthetic qualification report.pdf").write_bytes(
        b"%PDF-1.4\n% Synthetic offline qualification fixture\n%%EOF\n",
    )
    flights = saved_flights(flight_root)
    saved = next((row for row in flights if row.directory == saved_directory), None)
    if saved is None or not saved.completed or saved.report_count != 1:
        raise RuntimeError("Synthetic saved flight or PDF could not be read back.")
    return import_job.id, cache_key


def _snapshot_durable_profile_state(
    profile: Path, local_profile: Path,
) -> dict[str, bytes]:
    """Read bounded profile files while omitting only expected volatile state.

    Args:
        profile (Path): Isolated APPDATA product profile.
        local_profile (Path): Isolated LOCALAPPDATA product profile.
    Returns:
        dict[str, bytes]: Relative privacy-safe identity to exact file bytes.
    Raises:
        RuntimeError: A profile entry redirects, changes or exceeds its bound.
    """
    result: dict[str, bytes] = {}
    total_bytes = 0
    entry_count = 0
    roots = (("roaming", profile), ("local", local_profile))
    for label, root in roots:
        if not root.exists():
            continue
        pending = [root]
        while pending:
            directory = pending.pop()
            directory_info = directory.lstat()
            if (not stat.S_ISDIR(directory_info.st_mode)
                    or directory.is_symlink()
                    or getattr(directory_info, "st_file_attributes", 0)
                    & FILE_ATTRIBUTE_REPARSE_POINT):
                raise RuntimeError("Durable profile contains a redirected directory.")
            for path in sorted(directory.iterdir(), reverse=True):
                relative = path.relative_to(root)
                if (label == "local" and relative.parts[0] == "updates"):
                    continue
                if (label == "roaming" and path.name.startswith("watcher.log")):
                    continue
                if (label == "roaming" and path.name == "upload_state.json"):
                    continue
                if (label == "roaming" and relative == Path(
                        "flights/watcher-continuation.json")
                        or label == "roaming" and relative == Path(
                            "flights/watcher-restart.json")):
                    continue
                info = path.lstat()
                entry_count += 1
                if entry_count > PROFILE_SNAPSHOT_MAX_ENTRIES:
                    raise RuntimeError("Durable profile exceeds its entry limit.")
                if stat.S_ISDIR(info.st_mode):
                    pending.append(path)
                    continue
                if (not stat.S_ISREG(info.st_mode) or info.st_nlink != 1
                        or getattr(info, "st_file_attributes", 0)
                        & FILE_ATTRIBUTE_REPARSE_POINT
                        or info.st_size > PROFILE_SNAPSHOT_MAX_BYTES - total_bytes):
                    raise RuntimeError("Durable profile contains a linked or oversized file.")
                contents = path.read_bytes()
                after = path.lstat()
                if (len(contents) != info.st_size
                        or not os.path.samestat(info, after)
                        or info.st_mtime_ns != after.st_mtime_ns):
                    raise RuntimeError("Durable profile changed during its snapshot.")
                total_bytes += len(contents)
                result[label + "/" + relative.as_posix()] = contents
    return result


def _activity_rows_from_snapshot(contents: bytes) -> list[dict[str, JsonValue]]:
    """Strictly validate one snapshotted optional Activity sidecar.

    Args:
        contents (bytes): Exact bytes captured by the profile inventory.
    Returns:
        list[dict[str, JsonValue]]: Valid display-only event rows with the
            existing timestamp, level, summary and optional context fields.
    Raises:
        RuntimeError: The sidecar is malformed or outside its bounded schema.
    """
    if len(contents) > _ACTIVITY_HISTORY_MAX_BYTES:
        raise RuntimeError("Activity history sidecar exceeds its safe size.")
    try:
        document = json.loads(
            contents.decode("utf-8"),
            object_pairs_hook=_strict_mode_history_object,
            parse_constant=_reject_mode_history_constant,
            parse_float=_strict_mode_history_float,
        )
    except (UnicodeError, TypeError, ValueError, OverflowError, RecursionError):
        raise RuntimeError("Activity history sidecar needs review.") from None
    rows = document.get("events") if isinstance(document, dict) else None
    if (not isinstance(document, dict)
            or set(document) != {"schema_version", "events"}
            or type(document.get("schema_version")) is not int
            or document["schema_version"] != _ACTIVITY_HISTORY_SCHEMA_VERSION
            or not isinstance(rows, list)
            or len(rows) > _ACTIVITY_HISTORY_MAX_EVENTS
            or any(not isinstance(row, dict) or not _is_valid_activity_row(row)
                   for row in rows)):
        raise RuntimeError("Activity history sidecar needs review.")
    return rows


def _assert_durable_profile_preserved(
    snapshot: dict[str, bytes], profile: Path, local_profile: Path,
) -> None:
    """Require every seeded profile byte to survive the installed upgrade.

    The comparison treats legacy preference files as opaque user data. The Qt
    application may append Activity rows during startup, but it may not remove
    any row that was present before the update.

    Args:
        snapshot (dict[str, bytes]): Durable relative paths and their pre-upgrade bytes.
        profile (Path): Roaming application profile root to inspect after upgrade.
        local_profile (Path): Local application profile root to inspect after upgrade.
    Returns:
        None: The original durable state remains intact or a RuntimeError is raised.
    """
    after = _snapshot_durable_profile_state(profile, local_profile)
    for relative, contents in snapshot.items():
        if relative == "roaming/upload_state.activity.json":
            current = after.get(relative)
            if current is None:
                raise RuntimeError("Update removed optional Activity history.")
            original_rows = _activity_rows_from_snapshot(contents)
            current_rows = _activity_rows_from_snapshot(current)
            cursor = 0
            for row in current_rows:
                if cursor < len(original_rows) and row == original_rows[cursor]:
                    cursor += 1
            if cursor != len(original_rows):
                raise RuntimeError("Update removed prior Activity history.")
        elif after.get(relative) != contents:
            raise RuntimeError("Update changed durable profile state: " + relative)

def qualify_updates(
    target_installer: Path, target_version: str, work: Path,
    evidence: list[dict[str, str]], diagnostic_directory: Path, *,
    historical_diagnostics: FrozenHelperDiagnostics | None = None,
) -> tuple[tuple[int, str], tuple[int, str]]:
    """Upgrade two authenticated published Qt installations in place.

    The baseline exercises refusal and retry with durable history, cache and a
    vault sentinel. A second isolated installation reproduces the reported
    upgrade from 2.2.1 and verifies its startup and preserved state.

    Args:
        target_installer (Path): Candidate onedir setup executable to install.
        target_version (str): Exact dotted version expected from the candidate.
        work (Path): New private directory for installers, profiles and logs.
        evidence (list[dict[str, str]]): Mutable scenario results for the report.
        diagnostic_directory (Path): Retained native startup evidence directory.
        historical_diagnostics (FrozenHelperDiagnostics | None): Optional
            failure-time observation of the published 2.2.1 journey.
    Returns:
        tuple[tuple[int, str], tuple[int, str]]: Tuples of verified Setup bytes
            and SHA-256 digest, for the historical baseline then WinApp 2.2.1.
    """
    if os.name != "nt" or work.exists():
        raise RuntimeError("Update qualification needs a new Windows-owned work root.")
    diagnostic_directory.mkdir(parents=True, exist_ok=True)
    if (not re.fullmatch(r"\d+\.\d+\.\d+", target_version)
            or tuple(map(int, target_version.split(".")))
            <= tuple(map(int, PUBLIC_STALE_SLOT_ONEDIR_VERSION.split(".")))):
        raise RuntimeError("Candidate Setup must increase above both published Qt versions.")
    _require_standard_setup(target_installer, target_version, "Target-version")
    work.mkdir(parents=True)
    assets = work / "published-assets"
    predecessor = assets / PUBLIC_CURRENT_ONEDIR_ASSET
    api_token = os.environ.pop("PHP_GALLERY_RELEASE_API_TOKEN", "")
    size, digest = fetch_public_release_asset(
        predecessor, tag=PUBLIC_CURRENT_ONEDIR_TAG,
        expected_commit=PUBLIC_CURRENT_ONEDIR_COMMIT,
        version=PUBLIC_CURRENT_ONEDIR_VERSION,
        asset_name=PUBLIC_CURRENT_ONEDIR_ASSET, maximum_bytes=PUBLIC_ONEDIR_MAX_BYTES,
        api_token=api_token,
    )
    _require_standard_setup(predecessor, PUBLIC_CURRENT_ONEDIR_VERSION, "Published Qt predecessor")
    _mark_evidence(evidence, "public-qt-predecessor", "PASS",
                   f"{PUBLIC_CURRENT_ONEDIR_TAG} {size} bytes sha256={digest}")

    roaming = work / "roaming"
    local = work / "local"
    roaming.mkdir()
    local.mkdir()
    environment = system_only_environment({
        **os.environ, "APPDATA": str(roaming), "LOCALAPPDATA": str(local),
        "PYINSTALLER_RESET_ENVIRONMENT": "1",
    })
    install = work / "installed-qt"
    _run_setup(predecessor, install, work / "predecessor-setup")
    executable = install / "PHPGalleryUploader.exe"
    if installed_product_version(executable) != PUBLIC_CURRENT_ONEDIR_VERSION:
        raise RuntimeError("Published Qt predecessor installed with an unexpected version.")

    profile = roaming / "PHPGalleryUploader"
    local_profile = local / "PHPGalleryUploader"
    account = int(uuid4().hex[:15], 16)
    binding = connection_binding(SYNTHETIC_WATCHER_URL, SYNTHETIC_WATCHER_KEY)
    job_id, cache_key = _seed_durable_profile_state(
        profile, local_profile, roaming / "synthetic-watch-folder", binding, account,
    )
    predecessor_gui_preference = seed_predecessor_qt_profile(profile)
    if json.loads(predecessor_gui_preference.read_text(encoding="utf-8")) != {
        "backend": "pyside6",
    }:
        raise RuntimeError("The pinned predecessor profile did not select Qt.")
    vault = WindowsCredentialStore()
    issuer = "https://" + uuid4().hex + ".qualification.example/gallery"
    secret = os.urandom(SYNTHETIC_CREDENTIAL_BYTES)
    vault.write(issuer, account, secret)
    atexit.register(vault.delete, issuer, account)
    _mark_evidence(evidence, "qt-baseline-lifecycle", "RUNNING", "Checking installed Qt startup and orderly close.")
    observe_qt_start(
        executable, roaming, environment, local_profile=local,
        version=PUBLIC_CURRENT_ONEDIR_VERSION,
        diagnostic_directory=diagnostic_directory,
        child_option=PREDECESSOR_QT_CHILD_OPTION,
        startup_directory_variable=PREDECESSOR_QT_STARTUP_DIRECTORY,
    )
    _mark_evidence(evidence, "qt-baseline-lifecycle", "PASS", "Published Qt predecessor reached rendered readiness and closed normally.")
    before = _snapshot_durable_profile_state(profile, local_profile)

    # Model the exact residue left by an interrupted prior Qt cleanup: a
    # partial plugin subtree with no runtime ownership manifest or base archive.
    stale_runtime = install / "_internal.winapp-previous"
    stale_platforms = stale_runtime / "PySide6" / "plugins" / "platforms"
    stale_styles = stale_runtime / "PySide6" / "plugins" / "styles"
    stale_platforms.mkdir(parents=True)
    stale_styles.mkdir(parents=True)
    stale_files = {
        Path("PySide6/plugins/platforms/qwindows.dll"):
            b"qualification stale Qt platform sentinel\x00",
        Path("PySide6/plugins/styles/qmodernwindowsstyle.dll"):
            b"qualification stale Qt style sentinel\x00",
    }
    for relative_path, payload in stale_files.items():
        (stale_runtime / relative_path).write_bytes(payload)

    version_file = install / "_internal" / "VERSION"
    original_version_bytes = version_file.read_bytes()
    version_file.write_bytes(b"unverified qualification runtime\n")
    refusal_log = work / "unowned-runtime-setup" / "desktop-setup.log"
    try:
        try:
            install_setup(
                target_installer, install, work / "unowned-runtime-setup", environment,
            )
        except subprocess.CalledProcessError as error:
            if error.returncode != SETUP_PREPARATION_REFUSED_EXIT:
                raise RuntimeError("Setup returned an unexpected unowned-runtime refusal code.") from error
        else:
            raise RuntimeError("Setup accepted an unverified registered runtime.")
        if not refusal_log.is_file() or "runtime-version-unverified" not in refusal_log.read_text(
            encoding="utf-8-sig", errors="replace",
        ):
            raise RuntimeError("Setup refusal did not retain its fixed runtime ownership reason.")
        if installed_product_version(executable) != PUBLIC_CURRENT_ONEDIR_VERSION:
            raise RuntimeError("Refused Setup changed the registered predecessor launcher.")
        if any((stale_runtime / path).read_bytes() != payload
               for path, payload in stale_files.items()):
            raise RuntimeError("Refused Setup changed stale Qt plugin sentinel bytes.")
    finally:
        version_file.write_bytes(original_version_bytes)
    _mark_evidence(
        evidence, "unowned-runtime-refused", "PASS",
        "Setup refused an unverified registered runtime before changing its launcher or stale residue.",
    )

    _mark_evidence(evidence, "qt-in-place-upgrade", "RUNNING", "Installing candidate over the same registered Qt installation.")
    install_setup(target_installer, install, work / "candidate-setup", environment)
    if installed_product_version(executable) != target_version:
        raise RuntimeError("Candidate setup did not replace the registered Qt application.")
    retained_stale = sorted(install.glob("_internal.winapp-previous-retained-*"))
    if len(retained_stale) != 1 or (install / "_internal.winapp-previous").exists():
        raise RuntimeError("Setup did not preserve stale runtime residue in one retained slot.")
    if any((retained_stale[0] / path).read_bytes() != payload
           for path, payload in stale_files.items()):
        raise RuntimeError("Setup changed stale runtime sentinel bytes during recovery.")
    _mark_evidence(
        evidence, "stale-runtime-preserved", "PASS",
        "Partial prior Qt plugin residue was retained byte-for-byte outside the rollback slot.",
    )
    fresh_roaming = work / "candidate-fresh-roaming"
    fresh_local = work / "candidate-fresh-local"
    fresh_roaming.mkdir()
    fresh_local.mkdir()
    fresh_environment = system_only_environment({
        **environment, "APPDATA": str(fresh_roaming),
        "LOCALAPPDATA": str(fresh_local),
    })
    _mark_evidence(
        evidence, "qt-candidate-fresh-profile", "RUNNING",
        "Checking the installed candidate in a disposable fresh profile.",
    )
    observe_qt_start(
        executable, fresh_roaming, fresh_environment, local_profile=fresh_local,
        version=target_version, diagnostic_directory=diagnostic_directory,
    )
    _mark_evidence(
        evidence, "qt-candidate-fresh-profile", "PASS",
        "Installed candidate reached rendered readiness and closed with a fresh profile.",
    )
    _mark_evidence(
        evidence, "qt-in-place-upgrade", "RUNNING",
        "Checking the candidate against the original upgraded profile and retained state.",
    )
    observe_qt_start(
        executable, roaming, environment, local_profile=local,
        version=target_version, diagnostic_directory=diagnostic_directory,
    )
    _assert_durable_profile_preserved(before, profile, local_profile)
    state = JobStateStore(profile / "upload_state.json")
    media = GalleryMediaCache(local_profile / "photo-cache", MEDIA_CACHE_MAX_BYTES, thumbnails=True)
    if (state.get_job(job_id) is None or media.read(cache_key) is None
            or vault.read(issuer, account) != secret):
        raise RuntimeError("Qt in-place upgrade lost history, cached media or vault credentials.")
    if not (install / "_internal").is_dir():
        raise RuntimeError("Qt in-place upgrade did not retain the replaceable runtime.")
    _mark_evidence(evidence, "qt-in-place-upgrade", "PASS",
                   "Same-path Qt upgrade retained profile bytes, Import/Activity history, cache and vault credential.")
    vault.delete(issuer, account)
    reported = _qualify_reported_predecessor(
        target_installer, target_version, work, evidence, api_token,
        historical_diagnostics if historical_diagnostics is not None else FrozenHelperDiagnostics(),
    )
    return (size, digest), reported


def _qualify_reported_predecessor(
    target_installer: Path, target_version: str, work: Path,
    evidence: list[dict[str, str]], api_token: str, diagnostics: FrozenHelperDiagnostics,
) -> tuple[int, str]:
    """Verify the shipped 2.2.1 helper upgrade in a second path and profile.

    Args:
        target_installer (Path): Exact candidate Setup executable.
        target_version (str): Expected installed version after transition.
        work (Path): Private directory for separate installation and profile.
        evidence (list[dict[str, str]]): Mutable rows with name, status and detail.
        api_token (str): Token for release and tag metadata in this repository.
        diagnostics (FrozenHelperDiagnostics): Operation and owned process observations.
    Returns:
        tuple[int, str]: Verified bytes and SHA-256 digest of the 2.2.1 Setup.
    """
    _mark_evidence(
        evidence, "published-2-2-1-predecessor", "RUNNING",
        "Verifying the published 2.2.1 release, update metadata and Setup bytes.",
    )
    predecessor_221 = work / "published-assets" / PUBLIC_STALE_SLOT_ONEDIR_ASSET
    size_221, digest_221 = fetch_public_release_asset(
        predecessor_221, tag=PUBLIC_STALE_SLOT_ONEDIR_TAG,
        expected_commit=PUBLIC_STALE_SLOT_ONEDIR_COMMIT,
        version=PUBLIC_STALE_SLOT_ONEDIR_VERSION,
        asset_name=PUBLIC_STALE_SLOT_ONEDIR_ASSET,
        maximum_bytes=PUBLIC_ONEDIR_MAX_BYTES,
        expected_size=PUBLIC_STALE_SLOT_ONEDIR_SIZE,
        expected_sha256=PUBLIC_STALE_SLOT_ONEDIR_SHA256,
        api_token=api_token,
    )
    _require_standard_setup(
        predecessor_221, PUBLIC_STALE_SLOT_ONEDIR_VERSION,
        "Published 2.2.1 Qt predecessor",
    )
    _mark_evidence(
        evidence, "published-2-2-1-predecessor", "PASS",
        f"{PUBLIC_STALE_SLOT_ONEDIR_VERSION} {PUBLIC_STALE_SLOT_ONEDIR_TAG} "
        f"{PUBLIC_STALE_SLOT_ONEDIR_COMMIT} {PUBLIC_STALE_SLOT_ONEDIR_ASSET} "
        f"{size_221} bytes sha256={digest_221}",
    )
    install_221 = work / "installed-qt-2.2.1"
    diagnostics.mark("install-authenticated-2.2.1-predecessor")
    _run_setup(predecessor_221, install_221, work / "predecessor-2.2.1-setup")
    executable_221 = install_221 / "PHPGalleryUploader.exe"
    diagnostics.mark("read-installed-2.2.1-launcher-pe-version")
    if (installed_product_version(executable_221)
            != PUBLIC_STALE_SLOT_ONEDIR_VERSION):
        raise RuntimeError("Published 2.2.1 predecessor installed with an unexpected version.")

    diagnostics.mark("prepare-owned-2.2.1-profile-fixture")
    roaming_221 = work / "roaming-2.2.1"
    local_221 = work / "local-2.2.1"
    roaming_221.mkdir()
    local_221.mkdir()
    environment_221 = system_only_environment({
        **os.environ, "APPDATA": str(roaming_221), "LOCALAPPDATA": str(local_221),
        "PYINSTALLER_RESET_ENVIRONMENT": "1",
    })
    profile_221 = roaming_221 / "PHPGalleryUploader"
    local_profile_221 = local_221 / "PHPGalleryUploader"
    account_221 = int(uuid4().hex[:15], 16)
    binding_221 = connection_binding(SYNTHETIC_WATCHER_URL, SYNTHETIC_WATCHER_KEY)
    job_id_221, cache_key_221 = _seed_durable_profile_state(
        profile_221, local_profile_221,
        roaming_221 / "synthetic-watch-folder", binding_221, account_221,
    )
    save_ui_language(profile_221, "en")
    before_221 = _snapshot_durable_profile_state(profile_221, local_profile_221)

    diagnostics.mark("seed-owned-2.2.1-stale-runtime-fixture")
    stale_runtime_221 = install_221 / "_internal.winapp-previous"
    stale_platforms_221 = stale_runtime_221 / "PySide6" / "plugins" / "platforms"
    stale_styles_221 = stale_runtime_221 / "PySide6" / "plugins" / "styles"
    stale_platforms_221.mkdir(parents=True)
    stale_styles_221.mkdir(parents=True)
    stale_files_221 = {
        Path("PySide6/plugins/platforms/qwindows.dll"):
            b"qualification 2.2.1 stale Qt platform sentinel\x00",
        Path("PySide6/plugins/styles/qmodernwindowsstyle.dll"):
            b"qualification 2.2.1 stale Qt style sentinel\x00",
    }
    for relative_path, payload in stale_files_221.items():
        (stale_runtime_221 / relative_path).write_bytes(payload)

    _mark_evidence(
        evidence, "published-2-2-1-upgrade", "RUNNING",
        "Installing candidate over the authenticated 2.2.1 setup with partial Qt residue.",
    )
    _mark_evidence(
        evidence, "published-2-2-1-helper", "RUNNING",
        "Handing candidate Setup to the frozen helper copied from 2.2.1.",
    )
    exercise_frozen_update_helper(
        executable_221, PUBLIC_STALE_SLOT_ONEDIR_VERSION, target_installer,
        target_version, environment_221, work, diagnostics=diagnostics,
    )
    _mark_evidence(
        evidence, "published-2-2-1-helper", "PASS",
        f"Frozen 2.2.1 helper ran Setup successfully. Installed {target_version} "
        "reached its visible Qt window and closed normally.",
    )
    diagnostics.mark("verify-retained-owned-2.2.1-runtime-and-sentinels")
    retained_221 = sorted(install_221.glob("_internal.winapp-previous-retained-*"))
    if len(retained_221) != 1 or (install_221 / "_internal.winapp-previous").exists():
        raise RuntimeError("The 2.2.1 upgrade did not retain stale residue in one archive slot.")
    if any((retained_221[0] / path).read_bytes() != payload
           for path, payload in stale_files_221.items()):
        raise RuntimeError("The 2.2.1 upgrade changed stale Qt sentinel bytes.")
    diagnostics.mark("verify-preserved-owned-2.2.1-profile-fixture")
    _assert_durable_profile_preserved(before_221, profile_221, local_profile_221)
    state_221 = JobStateStore(profile_221 / "upload_state.json")
    media_221 = GalleryMediaCache(
        local_profile_221 / "photo-cache", MEDIA_CACHE_MAX_BYTES, thumbnails=True,
    )
    if (state_221.get_job(job_id_221) is None
            or media_221.read(cache_key_221) is None):
        raise RuntimeError("The 2.2.1 upgrade lost profile history or cached media.")
    _mark_evidence(
        evidence, "published-2-2-1-upgrade", "PASS",
        "Candidate startup succeeded; seeded profile and both stale Qt plugin sentinels survived.",
    )
    return size_221, digest_221


def _await_observation(
    read: Callable[[], _Observed | None], seconds: float, description: str,
) -> _Observed:
    """Wait for one concrete process, UI, or filesystem observation.

    Args:
        read (Callable[[], _Observed | None]): Bounded observation with None
            indicating that the desired evidence has not appeared.
        seconds (float): Monotonic wait budget.
        description (str): Path-free requirement for a timeout.
    Returns:
        _Observed: Concrete evidence from the first eligible observation.
    Raises:
        RuntimeError: No eligible observation before the deadline.
    """
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        observation = read()
        if observation is not None:
            return observation
        time.sleep(SHUTDOWN_POLL_SECONDS)
    raise RuntimeError(description)


def _visible_pid(executable: Path, excluded: tuple[int, ...] = ()) -> int | None:
    """Find a visible process proven to own this exact installed image.

    Args:
        executable (Path): Fixture-owned launcher or staged helper executable.
        excluded (tuple[int, ...]): Original PIDs excluded from restart evidence.
    Returns:
        int | None: Visible matching owner, or None while enumeration is uncertain.
    """
    try:
        return next((
            pid for pid in _process_image_rows(executable)
            if pid not in excluded and installed_window(pid) is not None
        ), None)
    except OSError:
        return None


def _observed_handoff(directory: Path) -> Path | None:
    """Observe the markers created by the actual uploader and its staged helper.

    Args:
        directory (Path): Isolated LOCALAPPDATA updater root for this journey.
    Returns:
        Path | None: Sole session directory once the normal UI has handed off.
    Raises:
        RuntimeError: More than one helper claims the actual update journey.
    """
    ready = [
        ticket.parent for ticket in directory.glob('*/ticket.json')
        if (ticket.parent / 'ready').is_file() and (ticket.parent / 'proceed').is_file()
    ]
    if len(ready) > 1:
        raise RuntimeError('Installed updater produced multiple proceed handoffs.')
    return next(iter(ready), None)


def _verified_descriptor(setup: Path, version: str) -> str:
    """Bind the concrete unpublished setup bytes to its build metadata.

    Args:
        setup (Path): One central Windows build's installer path.
        version (str): Exact expected PE and metadata version.
    Returns:
        str: Lowercase SHA-256 from the matching build descriptor.
    Raises:
        RuntimeError: Metadata, size, version or SHA-256 cannot be verified.
    """
    _require_standard_setup(setup, version, 'Live qualification')
    document = json.loads(setup.with_name('winapp-update.json').read_text(encoding='utf-8'))
    assets = document.get('assets', [])
    if len(assets) != 1 or not isinstance(assets[0], dict):
        raise RuntimeError('Live qualification installer descriptor is incomplete.')
    asset = assets[0]
    digest = asset.get('sha256')
    if (asset.get('name') != setup.name or asset.get('version') != version
            or asset.get('size') != setup.stat().st_size or not isinstance(digest, str)
            or re.fullmatch(r'[0-9a-f]{64}', digest) is None):
        raise RuntimeError('Live qualification installer descriptor does not match.')
    with setup.open('rb') as source:
        if hashlib.file_digest(source, 'sha256').hexdigest() != digest:
            raise RuntimeError('Live qualification installer bytes do not match.')
    return digest


def _record_live_restart(
    profile: Path, executable: Path, session: Path | None, diagnosis: dict[str, JsonValue],
) -> None:
    """Keep process, Setup and startup evidence for successful or failed runs.

    Args:
        profile (Path): Disposable roaming profile of the running app.
        executable (Path): Exact registered fixture launcher.
        session (Path | None): Actual updater handoff session if it was observed.
        diagnosis (dict[str, JsonValue]): Retained case diagnostics in the report.
    Returns:
        None: Adds sanitized phase facts and a bounded startup excerpt.
    """
    rows = read_update_incidents(profile)
    diagnosis['events'] = [{
        'phase': row['phase'], 'reason': row['reason'], 'setup_exit_code': row['setup_exit_code'],
        'winerror': row['winerror'],
    } for row in rows]
    if session is not None:
        diagnosis['setup_refusal'] = read_setup_refusal(session / 'setup.log')
        diagnosis['helper_window_visible'] = _visible_pid(session / 'helper.exe') is not None
    try:
        owners = _process_image_rows(executable)
        diagnosis['installed_processes'] = len(owners)
        diagnosis['visible_installed_processes'] = sum(installed_window(pid) is not None for pid in owners)
    except OSError:
        diagnosis['installed_processes'] = None
    try:
        log = profile / 'watcher.log'
        with log.open('rb') as stream:
            stream.seek(max(0, log.stat().st_size - LIVE_STARTUP_LOG_BYTES))
            tail = stream.read(LIVE_STARTUP_LOG_BYTES).decode('utf-8', errors='replace')
    except OSError:
        return
    diagnosis['startup_log'] = redact_text(
        tail, secrets=(SYNTHETIC_WATCHER_KEY,), redact_paths=True,
    )


def _exercise_live_update(
    predecessor: Path, original_version: str, setup: Path, target_version: str,
    digest: str, work: Path, trace: list[str], diagnosis: dict[str, JsonValue], *, hold: bool,
    allow_legacy_refusal: bool = False,
) -> dict[str, JsonValue]:
    """Update an authentic running Windows app by its ordinary Qt commands.

    Args:
        predecessor (Path): Published or same-source frozen predecessor Setup.
        original_version (str): Exact version installed before starting Qt.
        setup (Path): Verified target Setup executable.
        target_version (str): Exact higher version expected after replacement.
        digest (str): Expected target SHA-256 from the checked build descriptor.
        work (Path): Private installation, profile and feed scratch root.
        trace (list[str]): Reached milestones retained even if a later step fails.
        diagnosis (dict[str, JsonValue]): Report fields for the actual case lifecycle,
            including the production process probe before launch and with a visible window.
        hold (bool): Map a same-install launcher and hold its main thread so the
            actual standalone Qt helper must offer Force Quit.
        allow_legacy_refusal (bool): Admit a separately proven first-hop failure
            from the public legacy helper before it opens Setup.
    Returns:
        dict[str, JsonValue]: Exact versions, observed handoff and process,
            profile and restart outcomes. Proven first-hop probe refusal is
            returned with a distinct status and its allowlisted reason.
    Raises:
        OSError: The native backend cannot verify the isolated process state.
        RuntimeError: A mandatory lifecycle, identity or profile check fails.
    """
    work.mkdir(parents=True)
    # The runner's temporary directory can use an 8.3 alias. The helper
    # relaunches the installed image by its resolved path after replacement.
    work = work.resolve(strict=True)
    roaming = work / 'roaming'
    local = work / 'local'
    profile = roaming / 'PHPGalleryUploader'
    local_profile = local / 'PHPGalleryUploader'
    binding = connection_binding(SYNTHETIC_WATCHER_URL, SYNTHETIC_WATCHER_KEY)
    account = int(uuid4().hex[:15], 16)
    _seed_durable_profile_state(profile, local_profile, roaming / 'watch', binding, account)
    save_ui_language(profile, 'en')
    vault = WindowsCredentialStore()
    issuer = f'https://{uuid4().hex}.qualification.example/gallery'
    secret = os.urandom(SYNTHETIC_CREDENTIAL_BYTES)
    vault.write(issuer, account, secret)
    atexit.register(vault.delete, issuer, account)
    environment = system_only_environment({
        **os.environ, 'APPDATA': str(roaming), 'LOCALAPPDATA': str(local),
    })
    install = work / 'installed'
    _run_setup(predecessor, install, work / 'initial-setup')
    executable = (install / 'PHPGalleryUploader.exe').resolve(strict=True)
    if installed_product_version(executable) != original_version:
        raise RuntimeError('The live update did not start from the intended installed version.')
    trace.append('predecessor-installed')

    held = None
    other_launcher = None
    other_pid = None
    other_image = work / 'other-installation' / executable.name
    with InstallerUpdateFeed(setup, target_version, digest, work / 'feed-tls') as feed:
        app_environment = feed.environment(environment)
        probe = subprocess.run(
            [sys.executable, '-c',
             'import sys; from uploader.self_update import find_update; '
             'asset = find_update(sys.argv[1]); '
             'assert asset is not None and asset.sha256 == sys.argv[2]',
             original_version, digest],
            cwd=Path(__file__).resolve().parent, env=app_environment,
            timeout=FIXTURE_IO_SECONDS, capture_output=True, check=False,
        )
        if probe.returncode or feed.metadata_requests != 1:
            raise RuntimeError(
                'The disposable Windows HTTPS feed failed its transport check. '
                f'Feed status: {feed.first_transport_error or "no TLS failure reported"}.'
            )
        trace.append('fixture-https-verified')
        initial_metadata = feed.metadata_requests
        with closing(WindowsBackend()) as backend:
            running_before_launch = backend.target_running(str(executable))
        diagnosis['target_running_before_launch'] = running_before_launch
        if running_before_launch:
            raise RuntimeError('The fixture target is already running before its owned launch.')
        launched = subprocess.Popen(
            [str(executable)], cwd=install, env=app_environment,
        )
        session = None
        try:
            original = _await_observation(
                lambda: _visible_pid(executable), NATIVE_UI_TIMEOUT_SECONDS,
                'The normal launcher did not open a visible Qt process.',
            )
            trace.append('original-window-visible')
            with closing(WindowsBackend()) as backend:
                running_with_window = backend.target_running(str(executable))
            diagnosis['target_running_with_window'] = running_with_window
            if not running_with_window:
                raise RuntimeError('The native probe did not see the owned visible Qt process.')
            if hold:
                # Run the unrelated app normally so Setup can verify its path.
                shutil.copytree(install, other_image.parent)
                other_launcher = subprocess.Popen([str(other_image)], cwd=other_image.parent, env={
                    **environment, 'APPDATA': str(work / 'other-roaming'),
                    'LOCALAPPDATA': str(work / 'other-local'),
                })
                other_pid = _await_observation(
                    lambda: _visible_pid(other_image), NATIVE_UI_TIMEOUT_SECONDS,
                    'The unrelated same-named runtime did not open its Qt window.',
                )
                trace.append('unrelated-window-visible')
                held = subprocess.Popen(
                    [str(executable), '--version'], cwd=install, env=environment,
                    creationflags=QUALIFICATION_CREATE_SUSPENDED,
                )
            original_processes = tuple(set((*_process_image_rows(executable), launched.pid, original)))
            ui = NativeUpdateUi(original)
            ui.button(UPDATER_HEADER_BUTTON, invoke=False)
            trace.append('original-controls-available')
            before = _snapshot_durable_profile_state(profile, local_profile)
            ui.button(UPDATER_HEADER_BUTTON)
            trace.append('opened-updates')
            ui.button('Check for updates', invoke=False)
            trace.append('updater-controls-available')
            ui.button('Download update')
            trace.append('started-download')
            ui.confirm_install()
            trace.append('confirmed-install')
            session = _await_observation(
                lambda: _observed_handoff(local_profile / 'updates'),
                NATIVE_UI_TIMEOUT_SECONDS, 'The live updater did not own a ready/proceed handoff.',
            )
            trace.append('ready-and-proceed-observed')
            cached_setup = session / 'setup.exe'
            with cached_setup.open('rb') as source:
                if hashlib.file_digest(source, 'sha256').hexdigest() != digest:
                    raise RuntimeError('The live UI handed off a different installer.')
            if feed.metadata_requests <= initial_metadata or feed.installer_requests != 1:
                raise RuntimeError('The normal updater did not fetch exactly one fixture installer.')
            trace.append('installer-bytes-verified')

            if held is not None:
                helper_pid = _await_observation(
                    lambda: _visible_pid(session / 'helper.exe'),
                    NATIVE_UI_TIMEOUT_SECONDS, 'The independent Qt helper was never visible.',
                )
                NativeUpdateUi(helper_pid).button('Force Quit', title='PHP Gallery Uploader update')
                trace.append('force-quit-invoked')
                if held.wait(timeout=INSTALLED_SMOKE_SECONDS) != FORCE_QUIT_EXIT_CODE:
                    raise RuntimeError('Force Quit did not terminate the exact held installed runtime.')
                trace.append('exact-forced-exit-observed')

            _await_observation(
                lambda: True if (session / 'completed').is_file() else None,
                NATIVE_INSTALL_SECONDS, 'The staged helper did not complete the live update.',
            )
            incidents = read_update_incidents(profile)
            version = installed_product_version(executable)
            trace.append('helper-completed')
            if version != target_version:
                probe = next((
                    event for event in reversed(incidents)
                    if event['phase'] == 'shutdown_probe'
                    and event['reason'] in (
                        'shutdown_open_process_failed', 'shutdown_wait_failed',
                        'shutdown_path_query_failed', 'shutdown_pid_unverified',
                        'shutdown_snapshot_failed', 'shutdown_enumeration_failed',
                    )
                ), None)
                if (allow_legacy_refusal and version == original_version and probe is not None
                        and not (session / 'setup.log').exists()
                        and all(event['phase'] != 'setup_launch' for event in incidents)):
                    _assert_durable_profile_preserved(before, profile, local_profile)
                    return {
                        'status': 'LEGACY_SHUTDOWN_REFUSAL', 'from': original_version,
                        'to': target_version, 'installer_sha256': digest,
                        'reason': probe['reason'], 'winerror': probe['winerror'],
                    }
                raise RuntimeError('The helper completed without installing the target version.')
            trace.append('target-version-verified')

            replacement = _await_observation(
                lambda: _visible_pid(executable, original_processes),
                NATIVE_UI_TIMEOUT_SECONDS, 'The installed update did not reopen automatically.',
            )
            NativeUpdateUi(replacement).button(UPDATER_HEADER_BUTTON, invoke=False)
            trace.append('replacement-controls-available')
            if any(pid in _process_image_rows(executable) for pid in original_processes):
                raise RuntimeError('An original application process survived the update.')
            if not request_window_close(replacement):
                raise RuntimeError('The replacement Qt window did not accept normal Close.')
            wait_for_desktop_exit(replacement)
            trace.append('replacement-closed-normally')
            if other_pid is not None:
                if (installed_window(other_pid) is None
                        or other_pid not in _process_image_rows(other_image)):
                    raise RuntimeError('The unrelated same-named runtime did not survive the update.')
                trace.append('unrelated-survived-installation')
            _assert_durable_profile_preserved(before, profile, local_profile)
            if vault.read(issuer, account) != secret:
                raise RuntimeError('Windows credentials changed during the live update.')
            reasons = [event['reason'] for event in incidents]
            if hold and not {
                'shutdown_extended', 'force_requested', 'force_termination_issued',
                'shutdown_processes_exited', 'updated',
            } <= set(reasons):
                raise RuntimeError('Required extended shutdown or force events were not retained.')
            return {
                'status': 'PASS', 'from': original_version, 'to': target_version,
                'installer_sha256': digest, 'actual_ui_handoff': True,
                'automatic_relaunch': True, 'normal_close': True, 'profile_preserved': True,
                'force_quit': hold, 'incidents': reasons,
            }
        finally:
            original_failure = sys.exc_info()[0] is not None
            _record_live_restart(profile, executable, session, diagnosis)
            print(
                f'Installed journey {original_version} to {target_version} milestones: '
                + ', '.join(trace), flush=True,
            )
            print(
                f'Installed updater feed: metadata={feed.metadata_requests - initial_metadata}, '
                f'installer={feed.installer_requests}, TLS={feed.first_transport_error or "none"}.',
                flush=True,
            )
            try:
                # Only the suspended child requires termination during fixture cleanup.
                if held is not None and held.poll() is None:
                    held.terminate()
                    held.wait(timeout=INSTALLED_SMOKE_SECONDS)
                if other_launcher is not None:
                    other_pid = other_pid or _visible_pid(other_image)
                    if other_pid is not None:
                        request_window_close(other_pid)
                    if not original_failure:
                        other_launcher.wait(timeout=INSTALLED_SMOKE_SECONDS)
                for session in (local_profile / 'updates').glob('*/completed'):
                    if (pid := _visible_pid(session.with_name('helper.exe'))) is not None:
                        if request_window_close(pid) and not original_failure:
                            wait_for_desktop_exit(pid)
                if (pid := _visible_pid(executable)) is not None and request_window_close(pid):
                    if not original_failure:
                        wait_for_desktop_exit(pid)
                if not original_failure:
                    launched.wait(timeout=INSTALLED_SMOKE_SECONDS)
            except (OSError, RuntimeError, subprocess.SubprocessError) as cleanup:
                if not original_failure:
                    raise
                print('Supplementary installed fixture cleanup failure: ' + type(cleanup).__name__, flush=True)


def qualify_live_updates(
    target_setup: Path, target_version: str, successor_setup: Path, successor_version: str,
    work: Path, api_token: str, results: dict[str, JsonValue],
) -> None:
    """Run the published first hop and both corrected frozen update journeys.

    Args:
        target_setup (Path): Artifact from the exact integration candidate.
        target_version (str): Checked WinApp version of the integration candidate.
        successor_setup (Path): Same-candidate test-only build at a new patch.
        successor_version (str): Exact higher fixture version in the second build.
        work (Path): Disposable Windows qualification root.
        api_token (str): GitHub token confined to public metadata reads.
        results (dict[str, JsonValue]): Report output retained even on later failure.
    Returns:
        None: Appends fixed Setup PE version and actual first-hop, graceful and
            Force Quit evidence.
    Raises:
        OSError: The native backend cannot read the candidate Setup version.
        RuntimeError: An authenticated installer or actual update journey fails verification.
    """
    target_digest = _verified_descriptor(target_setup, target_version)
    with closing(WindowsBackend()) as backend:
        fixed_pe_version = backend.version(str(target_setup))
    results['target_setup_fixed_pe_version'] = fixed_pe_version
    if fixed_pe_version != target_version:
        raise RuntimeError('The authenticated candidate Setup fixed PE version does not match.')
    successor_digest = _verified_descriptor(successor_setup, successor_version)
    published = work / 'published' / COMMON_SETUP_NAME_TEMPLATE.format(version=PUBLIC_LIVE_VERSION)
    size, recorded_digest = fetch_public_release_asset(
        published, tag=PUBLIC_LIVE_TAG, expected_commit=PUBLIC_LIVE_COMMIT,
        version=PUBLIC_LIVE_VERSION, asset_name=published.name,
        maximum_bytes=PUBLIC_ONEDIR_MAX_BYTES, expected_size=PUBLIC_LIVE_SIZE,
        expected_sha256=PUBLIC_LIVE_DIGEST, api_token=api_token,
    )
    results['published'] = {
        'version': PUBLIC_LIVE_VERSION, 'commit': PUBLIC_LIVE_COMMIT, 'tag': PUBLIC_LIVE_TAG,
        'size': size, 'sha256': recorded_digest,
    }
    journeys = (
        ('first_hop', published, PUBLIC_LIVE_VERSION, target_setup, target_version, target_digest),
        ('graceful', target_setup, target_version, successor_setup, successor_version, successor_digest),
        ('forced', target_setup, target_version, successor_setup, successor_version, successor_digest),
    )
    failed = []
    for name, start, from_version, finish, to_version, digest in journeys:
        trace: list[str] = []
        diagnosis: dict[str, JsonValue] = {}
        results[name] = {'status': 'RUNNING', 'trace': trace, 'diagnosis': diagnosis}
        try:
            outcome = _exercise_live_update(
                start, from_version, finish, to_version, digest, work / name, trace, diagnosis,
                hold=name == 'forced', allow_legacy_refusal=name == 'first_hop',
            )
        except (OSError, RuntimeError, subprocess.SubprocessError) as failure:
            failed.append(name)
            message = str(failure) if type(failure) is RuntimeError else type(failure).__name__
            print(f'Installed journey {name} failed: {redact_text(message, redact_paths=True)}', flush=True)
            results[name] = {'status': 'FAIL', 'trace': trace, 'diagnosis': diagnosis}
        else:
            results[name] = outcome | {'trace': trace, 'diagnosis': diagnosis}
    if failed:
        raise RuntimeError('Live Windows qualification failed: ' + ', '.join(failed) + '.')


def _historical_exception_chain(error: Exception) -> list[dict[str, JsonValue]]:
    """Keep the original native error and stack without exception text or paths.

    Args:
        error (Exception): Failure from the private historical fixture.
    Returns:
        list[dict[str, JsonValue]]: Ordered exception type, relationship, numeric
            error or exit codes, and final file basenames, statement line numbers
            and functions. Arguments, locals, source text and raw messages are omitted.
    """
    records: list[dict[str, JsonValue]] = []
    seen: set[int] = set()
    current: BaseException | None = error
    relation = "primary"
    while (
        current is not None and len(records) < HISTORICAL_EXCEPTION_DEPTH and id(current) not in seen
    ):
        seen.add(id(current))
        frames = deque(walk_tb(current.__traceback__), maxlen=HISTORICAL_EXCEPTION_FRAMES)
        record: dict[str, JsonValue] = {
            "relation": relation,
            "exception_type": type(current).__name__,
            "frames": [
                {
                    "file": Path(frame.f_code.co_filename).name,
                    "function": frame.f_code.co_name,
                    "line": line,
                }
                for frame, line in frames
            ],
        }
        for field in ("winerror", "errno", "returncode"):
            code = getattr(current, field, None)
            if type(code) is int:
                record[field] = code
        records.append(record)
        if current.__cause__ is not None:
            current, relation = current.__cause__, "cause"
        else:
            relation = "suppressed-context" if current.__suppress_context__ else "context"
            current = current.__context__
    return records


def _retain_historical_failure(
    path: Path, identity: dict[str, JsonValue], diagnostics: FrozenHelperDiagnostics,
    exception_chain: list[dict[str, JsonValue]],
) -> None:
    """Write bounded evidence for a failed historical run beside its installed report.

    Args:
        path (Path): Owned diagnostic artifact beside the installed report.
        identity (dict[str, JsonValue]): Exact source, candidate setup and predecessor identities.
        diagnostics (FrozenHelperDiagnostics): Fixed phase labels and observed process fields.
        exception_chain (list[dict[str, JsonValue]]): Safe original exception and cause records.
    Returns:
        None: Publishes one JSON artifact without reading or touching any process.
    Raises:
        OSError: Artifact publication failed.
        ValueError: Artifact exceeds the retained diagnostic size limit.
    """
    failed_at = diagnostics.failed
    started_at = diagnostics.started
    payload: dict[str, JsonValue] = {
        "schema_version": 1,
        "status": "FAIL",
        **identity,
        "operation": diagnostics.operations[-1]["operation"],
        "failed_at_utc": diagnostics.failed_utc,
        "elapsed_seconds": None if started_at is None or failed_at is None else failed_at - started_at,
        "operations": [*diagnostics.operations],
        "owned_process": diagnostics.process,
        "owned_setup": diagnostics.setup,
        "exception_chain": [*exception_chain],
    }
    if diagnostics.cleanup_failure is not None:
        operation, cleanup = diagnostics.cleanup_failure
        payload["cleanup_error"] = {"operation": operation, **_historical_exception_chain(cleanup)[0]}
    atomic_write_json(path, payload, max_bytes=HISTORICAL_FAILURE_MAX_BYTES)


def main() -> int:
    """Run the hosted Qt in-place update qualification and retain its report.

    Returns:
        int: Zero when qualification passes and its report is retained; otherwise one.
    """
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--target-installer", type=Path, required=True)
    parser.add_argument("--target-version", required=True)
    parser.add_argument("--source-sha", required=True)
    parser.add_argument("--work", type=Path, required=True)
    parser.add_argument("--report", type=Path, required=True)
    parser.add_argument("--successor-installer", type=Path)
    parser.add_argument("--successor-version")
    arguments = parser.parse_args()
    selected = os.environ.get("PHP_GALLERY_ISSUE_445_CANDIDATE") or os.environ.get("GITHUB_SHA", "")
    if (os.environ.get("GITHUB_ACTIONS") != "true" or selected != arguments.source_sha
            or re.fullmatch(r"[0-9a-f]{40}", arguments.source_sha) is None):
        parser.error("An exact hosted issue 445 candidate is required.")
    if bool(arguments.successor_installer) != bool(arguments.successor_version):
        parser.error("Live qualification requires both successor installer and version.")
    evidence: list[dict[str, str]] = []
    predecessor: dict[str, JsonValue] = {
        "tag": PUBLIC_CURRENT_ONEDIR_TAG,
        "commit": PUBLIC_CURRENT_ONEDIR_COMMIT,
        "version": PUBLIC_CURRENT_ONEDIR_VERSION,
        "asset": PUBLIC_CURRENT_ONEDIR_ASSET,
    }
    reported_predecessor: dict[str, JsonValue] = {
        "tag": PUBLIC_STALE_SLOT_ONEDIR_TAG,
        "commit": PUBLIC_STALE_SLOT_ONEDIR_COMMIT,
        "version": PUBLIC_STALE_SLOT_ONEDIR_VERSION,
        "asset": PUBLIC_STALE_SLOT_ONEDIR_ASSET,
    }
    report: dict[str, object] = {
        "schema_version": 2, "status": "RUNNING",
        "source_sha": arguments.source_sha,
        "target_version": arguments.target_version,
        "predecessor": predecessor, "scenarios": evidence,
        "reported_predecessor": reported_predecessor,
        "dependencies": dependency_versions(),
        "startup_diagnostics": [],
    }
    status = 1
    target_setup_digest: str | None = None
    historical_diagnostics = FrozenHelperDiagnostics()
    try:
        with arguments.target_installer.open("rb") as setup:
            target_setup_digest = hashlib.file_digest(setup, "sha256").hexdigest()
            report["target_setup_sha256"] = target_setup_digest
        if arguments.successor_installer is not None:
            build_source = os.environ.get('PHP_GALLERY_FROZEN_UPDATE_BUILD_SHA', arguments.source_sha)
            build_run = os.environ.get('PHP_GALLERY_FROZEN_UPDATE_BUILD_RUN', '')
            if re.fullmatch(r'[a-f0-9]{40}', build_source) is None or (
                build_run and re.fullmatch(r'[1-9][0-9]*', build_run) is None
            ):
                raise RuntimeError('Frozen qualification build identity is malformed.')
            live: dict[str, JsonValue] = {'build_source': build_source, 'build_run': build_run}
            report['live_updates'] = live
            qualify_live_updates(
                arguments.target_installer, arguments.target_version,
                arguments.successor_installer, arguments.successor_version,
                arguments.work.with_name(arguments.work.name + '-live'),
                os.environ.get('PHP_GALLERY_RELEASE_API_TOKEN', ''), live,
            )
        (size, digest), (reported_size, reported_digest) = qualify_updates(
            arguments.target_installer, arguments.target_version, arguments.work, evidence,
            arguments.report.parent / "startup-diagnostics",
            historical_diagnostics=historical_diagnostics,
        )
        predecessor["size"] = size
        predecessor["sha256"] = digest
        predecessor["authenticated"] = True
        reported_predecessor["size"] = reported_size
        reported_predecessor["sha256"] = reported_digest
        reported_predecessor["authenticated"] = True
        report["status"] = "PASS"
        status = 0
    except Exception as exc:
        if historical_diagnostics.operations:
            if historical_diagnostics.failed is None:
                historical_diagnostics.capture_failure_time()
            chain = _historical_exception_chain(exc)
            winerror = next((row["winerror"] for row in chain if "winerror" in row), None)
            if winerror is not None:
                reported_predecessor["failure_winerror"] = winerror
            operation = historical_diagnostics.operations[-1]["operation"]
            print(
                f"Installed Qt update qualification failed in {operation}: {type(exc).__name__}"
                + (f" (WinError {winerror})." if winerror is not None else "."),
                file=sys.stderr,
            )
            try:
                arguments.report.parent.mkdir(parents=True, exist_ok=True)
                _retain_historical_failure(
                    arguments.report.with_name(HISTORICAL_FAILURE_FILE),
                    {
                        "source_sha": arguments.source_sha,
                        "target_version": arguments.target_version,
                        "target_setup_sha256": target_setup_digest,
                        "verified_predecessor": {
                            **reported_predecessor,
                            "sha256": PUBLIC_STALE_SLOT_ONEDIR_SHA256,
                            "size": PUBLIC_STALE_SLOT_ONEDIR_SIZE,
                        },
                    },
                    historical_diagnostics,
                    chain,
                )
                reported_predecessor["failure_diagnostics"] = HISTORICAL_FAILURE_FILE
            except Exception as retention_error:
                reported_predecessor["failure_diagnostics_error"] = type(retention_error).__name__
                reported_predecessor["failure_operation"] = operation
        else:
            print("Installed Qt update qualification failed: " + str(exc), file=sys.stderr)
        report["status"] = "FAIL"
        running = [row for row in evidence if row["status"] == "RUNNING"]
        for row in running:
            row["status"] = "FAIL"
            row["detail"] = type(exc).__name__
        if not running:
            _mark_evidence(evidence, "hosted-run", "FAIL", type(exc).__name__)
    try:
        diagnostic_directory = arguments.report.parent / "startup-diagnostics"
        if diagnostic_directory.is_dir():
            report["startup_diagnostics"] = sorted(
                path.name for path in diagnostic_directory.glob("startup-attempt-*.json")
                if path.is_file()
            )
        encoded = (json.dumps(report, sort_keys=True, indent=2) + "\n").encode("utf-8")
        if len(encoded) > QUALIFICATION_REPORT_MAX_BYTES:
            raise RuntimeError("Qualification evidence exceeds its report bound.")
        arguments.report.parent.mkdir(parents=True, exist_ok=True)
        arguments.report.write_bytes(encoded)
    except (OSError, RuntimeError) as exc:
        print("Unable to retain qualification report: " + str(exc), file=sys.stderr)
        return 1
    return status


if __name__ == "__main__":
    raise SystemExit(main())
