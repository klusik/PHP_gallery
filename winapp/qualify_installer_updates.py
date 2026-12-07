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
import stat
import subprocess
import sys
import time
from urllib.request import Request, urlopen
from uuid import uuid4

from qt_installer_tools import (
    INSTALLED_SMOKE_SECONDS, PREDECESSOR_QT_CHILD_OPTION,
    PREDECESSOR_QT_STARTUP_DIRECTORY, observe_qt_start, install_setup,
    seed_predecessor_qt_profile, system_only_environment,
)
from uploader.credential_store import WindowsCredentialStore
from uploader.dependency_versions import dependency_versions
from uploader.gallery_catalogue_cache import (
    GalleryCatalogueCache, GalleryCatalogueSnapshot,
)
from uploader.gallery_media_cache import GalleryMediaCache, MEDIA_CACHE_MAX_BYTES
from uploader.models import ActivityEvent, ImportJob, JsonValue
from uploader.state_store import (
    JobStateStore, _ACTIVITY_HISTORY_MAX_BYTES,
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


# Purpose: Identify the latest released Qt WinApp baseline for in-place qualification.
# Type: str. Units: GitHub release tag, exact commit and setup asset.
PUBLIC_REPOSITORY_API = "https://api.github.com/repos/klusik/PHP_gallery/"
PUBLIC_CURRENT_ONEDIR_TAG = "v_1.10.1"
PUBLIC_CURRENT_ONEDIR_COMMIT = "1888993de210d998c9ce11a31b3b2f2064b4df78"
PUBLIC_CURRENT_ONEDIR_VERSION = "2.1.2"
PUBLIC_CURRENT_ONEDIR_ASSET = "PHPGalleryUploader-2.1.2-Setup.exe"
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
WINDOWS_QUERY_TIMEOUT_SECONDS = 20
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


def _installed_version(executable: Path) -> str:
    """Read the product version from one exact installed executable.

    Args:
        executable (Path): Registered setup target whose PE resource is read.
    Returns:
        str: Three-component product version.
    Raises:
        subprocess.SubprocessError: Windows could not read the PE resource.
    """
    value = subprocess.run(
        ["powershell.exe", "-NoProfile", "-NonInteractive", "-Command",
         "(Get-Item -LiteralPath '" + str(executable).replace("'", "''")
         + "').VersionInfo.ProductVersion"],
        check=True, capture_output=True, text=True,
        timeout=WINDOWS_QUERY_TIMEOUT_SECONDS,
    ).stdout.strip()
    return ".".join(value.split(".")[:3])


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
        None: Replaces the matching running row or appends a new scenario row.
    Raises:
        ValueError: A report field does not match its bounded schema.
    """
    if (not re.fullmatch(r"[a-z0-9-]{1,48}", name)
            or status not in ("RUNNING", "PASS", "FAIL")
            or len(detail) > 240 or "\\" in detail or ":\\" in detail):
        raise ValueError("Qualification evidence fields are invalid.")
    row = {"name": name, "status": status, "detail": detail}
    if status != "RUNNING":
        for index in range(len(evidence) - 1, -1, -1):
            prior = evidence[index]
            if prior["name"] == name and prior["status"] == "RUNNING":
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
    evidence: list[dict[str, str]], diagnostic_directory: Path,
) -> tuple[int, str]:
    """Upgrade one authenticated released Qt installation in place.

    The hosted Windows journey installs the latest published Qt onedir setup,
    seeds an isolated profile with durable history, cache and a vault sentinel,
    then installs the candidate over the same directory and verifies the Qt
    startup/close handshake and preserved state.

    Args:
        target_installer (Path): Candidate onedir setup executable to install.
        target_version (str): Exact dotted version expected from the candidate.
        work (Path): New private directory for installers, profiles and logs.
        evidence (list[dict[str, str]]): Mutable scenario results for the report.
        diagnostic_directory (Path): Retained native startup evidence directory.
    Returns:
        tuple[int, str]: Published predecessor byte count and verified SHA-256 digest.
    """
    if os.name != "nt" or work.exists():
        raise RuntimeError("Update qualification needs a new Windows-owned work root.")
    diagnostic_directory.mkdir(parents=True, exist_ok=True)
    if (not re.fullmatch(r"\d+\.\d+\.\d+", target_version)
            or tuple(map(int, target_version.split(".")))
            <= tuple(map(int, PUBLIC_CURRENT_ONEDIR_VERSION.split(".")))):
        raise RuntimeError("Candidate setup version must increase above the released Qt baseline.")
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
    if _installed_version(executable) != PUBLIC_CURRENT_ONEDIR_VERSION:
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

    _mark_evidence(evidence, "qt-in-place-upgrade", "RUNNING", "Installing candidate over the same registered Qt installation.")
    install_setup(target_installer, install, work / "candidate-setup", environment)
    if _installed_version(executable) != target_version:
        raise RuntimeError("Candidate setup did not replace the registered Qt application.")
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
    return size, digest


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
    arguments = parser.parse_args()
    selected = os.environ.get("PHP_GALLERY_ISSUE_445_CANDIDATE") or os.environ.get("GITHUB_SHA", "")
    if (os.environ.get("GITHUB_ACTIONS") != "true" or selected != arguments.source_sha
            or re.fullmatch(r"[0-9a-f]{40}", arguments.source_sha) is None):
        parser.error("An exact hosted issue 445 candidate is required.")
    evidence: list[dict[str, str]] = []
    predecessor: dict[str, JsonValue] = {
        "tag": PUBLIC_CURRENT_ONEDIR_TAG,
        "commit": PUBLIC_CURRENT_ONEDIR_COMMIT,
        "version": PUBLIC_CURRENT_ONEDIR_VERSION,
        "asset": PUBLIC_CURRENT_ONEDIR_ASSET,
    }
    report: dict[str, object] = {
        "schema_version": 2, "status": "RUNNING",
        "source_sha": arguments.source_sha,
        "target_version": arguments.target_version,
        "predecessor": predecessor, "scenarios": evidence,
        "dependencies": dependency_versions(),
        "startup_diagnostics": [],
    }
    status = 1
    try:
        with arguments.target_installer.open("rb") as setup:
            report["target_setup_sha256"] = hashlib.file_digest(setup, "sha256").hexdigest()
        size, digest = qualify_updates(
            arguments.target_installer, arguments.target_version, arguments.work, evidence,
            arguments.report.parent / "startup-diagnostics",
        )
        predecessor["size"] = size
        predecessor["sha256"] = digest
        predecessor["authenticated"] = True
        report["status"] = "PASS"
        status = 0
    except Exception as exc:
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
