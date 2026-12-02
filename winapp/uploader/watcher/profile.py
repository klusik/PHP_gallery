# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/profile.py
# Module Type: Watcher Profile Persistence
# Purpose: Isolate factory-reset Watcher state from other uploader modes.
# Responsibilities:
#   - Persist the reset fence, Watcher-only preferences and chosen destination.
#   - Retire capture and one-scan journals without traversing source folders.
#   - Retain profile-owned capacity handoffs across ordinary session closure.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import json
import math
import os
import re
import stat
from dataclasses import dataclass, replace
from pathlib import Path

from ..flight_jobs import (
    FlightPreferences, SessionPlan, WorkspaceLease, connection_binding,
    read_document,
)
from ..state_store import accepted_work_owner, atomic_write_json
from .queue import WatchQueueStore


WATCHER_PREFERENCE_TYPES = {
    'watched_folder': str,
    'scan_interval_seconds': float,
    'stable_seconds': float,
    'attach_sim_camera_metadata': bool,
    'delete_uploaded_files': bool,
    'watch_recursive': bool,
    'sync_utc_time': bool,
}
WATCHER_ONCE_LOCK = 'watcher-once.owner.lock'
WATCHER_PROFILE_FILE = 'watcher-profile.json'
WATCHER_CONTINUATION_FILES = ('watcher-restart.json', 'watcher-continuation.json')
# Purpose: Read only the small, local Watcher preference and admission record.
# Type: int; Units: bytes; Scope: one Watcher profile.
# Consumers: WatcherProfile.load.
# Rationale: 256 KiB accommodate escaped Unicode in a Windows long folder path.
WATCHER_PROFILE_MAX_BYTES = 256 * 1024
WATCHER_CAPACITY_HANDOFF_DIRECTORY = 'capacity-handoffs'
WATCHER_ACTIVE_CAPTURE_DIRECTORY = 'active-capture-scopes'
WATCHER_CAPACITY_UNVERIFIED_FILE = 'capacity-handoff-unverified.json'
# Purpose: Bound distinct retained overflow root identities in one profile.
# Type: int. Units: handoff markers. Scope: one uploader profile.
# Consumers: record_capacity_handoff and capacity_handoff_overlaps.
# Rationale: One marker per physical capture root avoids repeated-session growth;
# 1,024 roots exceed ordinary use while failing closed on abnormal accumulation.
WATCHER_CAPACITY_HANDOFF_MAX_MARKERS = 1024
# Purpose: Bound distinct active session-local fallback witnesses.
# Type: int. Units: sidecars. Scope: one fallback handoff discovery pass.
# Consumers: _unverified_capacity_handoff_overlaps.
# Rationale: A bounded review set prevents unlimited fallback state while
# preserving exact unfinished captures; overflow blocks all new starts.
WATCHER_CAPACITY_UNVERIFIED_MAX_MARKERS = 1024
# Purpose: Bound one retained capacity marker read, including long escaped paths.
# Type: int. Units: bytes. Scope: one capacity handoff document.
# Consumers: _read_capacity_handoff. Rationale: 256 KiB matches the established
# Watcher profile bound for escaped Windows long paths and JSON framing.
WATCHER_CAPACITY_HANDOFF_MAX_BYTES = 256 * 1024
# Purpose: Bound exact active photo-scope witnesses retained in one profile.
# Type: int. Units: active sessions. Scope: one uploader profile.
# Consumers: arm_active_capture_scope and _active_capture_overlaps.
# Rationale: One marker per concurrently retained capture is sufficient;
# reaching the bound blocks new capture rather than forgetting a protected root.
WATCHER_ACTIVE_CAPTURE_MAX_MARKERS = 1024
# Purpose: Bound each active source witness read, including long escaped paths.
# Type: int. Units: bytes. Scope: one active capture marker.
# Consumers: _read_active_capture. Rationale: Match the established profile
# bound while preserving admitted Windows long-path representations.
WATCHER_ACTIVE_CAPTURE_MAX_BYTES = 256 * 1024


@dataclass(frozen=True)
class ActiveCaptureJournalWitness:
    """Project one validated active capture marker for missing-journal waits.

    Attributes:
        binding (str): Exact saved upload destination fingerprint.
        scope (str): Durable upload scope selected before capture began.
        folder (str): Lexical source root recorded by the capture owner.
        folder_device (int): Source root device identity.
        folder_inode (int): Source root inode or equivalent identity.
        recursive (bool): Whether the captured source included descendants.
        session_id (str): Exact durable flight session identity.
        session_directory (str): Exact profile-owned session directory path.
    """

    binding: str
    scope: str
    folder: str
    folder_device: int
    folder_inode: int
    recursive: bool
    session_id: str
    session_directory: str


def arm_active_capture_scope(
    profile_root: Path, session_directory: Path, binding: str, scope: str,
    folder: Path, recursive: bool, session_id: str, *,
    allow_historical_overlap: bool = False,
) -> None:
    """Durably protect one exact source scope before its first baseline scan.

    Args:
        profile_root (Path): Local uploader profile owning accepted work.
        session_directory (Path): Exact durable flight session directory.
        binding (str): Destination fingerprint stored by the queue journal.
        scope (str): Approved linked scope, or empty for a legacy key.
        folder (Path): Exact absolute source root stored by the queue journal.
        recursive (bool): Whether the journal scans descendant folders.
        session_id (str): Exact opaque flight session identifier.
        allow_historical_overlap (bool): Permit a new session to share a
            source root with retained sessions. Its initial scan must establish
            a complete baseline before it admits later file generations.
    Returns:
        None: Readback-confirmed witness precedes any initial source scan.
    Raises:
        OSError: Profile, queue, marker, or readback could not be verified.
        ValueError: The scope is malformed or is not owned by this profile.
    """
    document = _active_capture_document(
        profile_root, session_directory, binding, scope, folder, recursive,
        session_id,
    )
    try:
        plan = SessionPlan.load(session_directory, check_queue=False)
    except (OSError, ValueError, RuntimeError) as exc:
        raise OSError('Capture plan could not be verified before its scan.') from exc
    if (plan.binding != binding or plan.session_id != session_id
            or plan.completed or plan.abandoned):
        raise OSError('Capture plan does not match its protected source scope.')
    queue_path = session_directory / 'watch-drain.json'
    queue = WatchQueueStore(queue_path, binding, folder, recursive, scope=scope)
    try:
        # A pristine queue shell is intentionally not a resumable completed
        # capture boundary. Read it through the existing close-only exception,
        # then admit only its exact empty, not-yet-initialized state here.
        queue.restore(for_close=True, read_only=True)
    except (OSError, ValueError, RuntimeError) as exc:
        raise OSError('Capture journal could not be verified before its scan.') from exc
    if (queue.data.get('initial_captured') is False
            and any(queue.data.get(field) != [] for field in (
                'initial', 'initial_sources', 'items', 'pending',
            ))):
        raise OSError('Uninitialized capture journal is not an empty shell.')
    journal_folder = queue.data.get('folder')
    if (queue.data.get('session_id') != session_id
            or not isinstance(journal_folder, str)
            or os.path.normcase(os.path.normpath(journal_folder))
            != document['folder']
            or queue.data.get('recursive') is not recursive
            or queue.data.get('scope', '') != scope
            or queue.data.get('binding') != binding):
        raise OSError('Capture journal does not match its protected source scope.')
    folder_info = folder.stat()
    if (int(folder_info.st_dev), int(folder_info.st_ino)) != (
            document['folder_device'], document['folder_inode']):
        raise OSError('Capture folder identity changed before protection was saved.')
    marker_root = profile_root / WATCHER_ACTIVE_CAPTURE_DIRECTORY
    marker = marker_root / f'{session_id}.json'
    with accepted_work_owner(profile_root):
        if not _local_entry(profile_root, directory=True):
            raise OSError('Watcher profile is unavailable.')
        if not _local_entry(session_directory.parent, directory=True):
            raise OSError('Capture session collection is unavailable.')
        if not _local_entry(session_directory, directory=True):
            raise OSError('Capture session is unavailable.')
        if not _local_entry(marker_root, directory=True):
            marker_root.mkdir()
        if not _local_entry(marker_root, directory=True):
            raise OSError('Active capture protection storage is unsafe.')
        if _local_entry(marker):
            if _read_active_capture(marker, profile_root) != document:
                raise OSError('Active capture protection changed unexpectedly.')
            return
        entries = [] if allow_historical_overlap else list(marker_root.iterdir())
        if (not allow_historical_overlap
                and len(entries) >= WATCHER_ACTIVE_CAPTURE_MAX_MARKERS):
            raise OSError('Active capture protections need explicit review.')
        for entry in entries:
            if not _local_entry(entry) or entry.suffix != '.json':
                raise OSError('Active capture protection history needs review.')
            existing = _read_active_capture(entry, profile_root)
            if _capacity_scope_overlaps(
                existing['folder'], existing['folder_device'],
                existing['folder_inode'], existing['recursive'], recursive,
                document['folder'],
                (document['folder_device'], document['folder_inode']),
            ):
                raise RuntimeError(
                    'Another retained Watcher capture overlaps this source folder.'
                )
        atomic_write_json(marker, document, require_sync=True)
        if _read_active_capture(marker, profile_root) != document:
            raise OSError('Active capture protection could not be confirmed.')


def release_completed_active_capture_scope(
    profile_root: Path, queue: WatchQueueStore,
    scan_evidence: tuple[tuple[int, int], int, float],
) -> bool:
    """Retire only an exact scope whose durable photo cutoff fully completed.

    Args:
        profile_root (Path): Local profile owning the active witness.
        queue (WatchQueueStore): Existing owner whose completed journal was
            durably published and read back.
        scan_evidence (tuple[tuple[int, int], int, float]): Selected root device
            and inode, verified complete scan generation and scan timestamp.
    Returns:
        bool: True if no matching witness remains; False if completion is unproven.
    Raises:
        OSError: A present witness is malformed or could not be safely retired.
        ValueError: The supplied scope is malformed or outside the profile.
    """
    session_directory = queue.path.parent
    binding, scope = queue.binding, queue.scope
    folder, recursive = queue.folder, queue.recursive
    session_id = str(queue.data.get('session_id', ''))
    root_identity, scan_generation, scan_at = scan_evidence
    if ((type(root_identity) is not tuple or len(root_identity) != 2
            or any(type(value) is not int or value <= 0 for value in root_identity)
            or type(scan_generation) is not int or scan_generation <= 0
            or type(scan_at) not in (int, float)
            or not math.isfinite(scan_at))):
        return False
    expected = _active_capture_document(
        profile_root, session_directory, binding, scope, folder, recursive,
        session_id, folder_identity=root_identity,
    )
    marker_root = profile_root / WATCHER_ACTIVE_CAPTURE_DIRECTORY
    marker = marker_root / f'{session_id}.json'
    with accepted_work_owner(profile_root):
        if not _local_entry(marker_root, directory=True) or not _local_entry(marker):
            return True
        if _read_active_capture(marker, profile_root) != expected:
            raise OSError('Active capture protection no longer matches its session.')
    if not _active_capture_is_clean(
        expected, profile_root, queue=queue,
        scan_evidence=scan_evidence,
    ):
        return False
    return _retire_active_capture_marker(profile_root, marker, expected)


def release_pristine_active_capture_scope(
    profile_root: Path, plan: SessionPlan, queue: WatchQueueStore,
) -> bool:
    """Retire a pre-armed scope only after exact empty-shell closure readback.

    Args:
        profile_root (Path): Local profile owning the active source witness.
        plan (SessionPlan): Exact session plan durably marked abandoned.
        queue (WatchQueueStore): Force-finished, verified never-scanned shell.
    Returns:
        bool: True if the exact active witness was retired or absent.
    Raises:
        OSError: Plan, queue, or marker readback cannot prove exact closure.
        ValueError: The selected session is outside its owning profile.
    """
    directory = plan.directory
    if (directory.name != plan.session_id
            or os.path.normcase(os.path.normpath(str(directory.parent)))
            != os.path.normcase(os.path.normpath(str(profile_root / 'flights')))):
        raise ValueError('Capture session is outside its profile-owned workspace.')
    reread_plan = SessionPlan.load(directory, check_queue=False)
    if reread_plan != plan or not reread_plan.abandoned:
        raise OSError('Empty capture closure could not be verified.')
    journal_path = directory / 'watch-drain.json'
    row = read_document(journal_path)
    stored_folder = row.get('folder')
    if (not isinstance(stored_folder, str)
            or row.get('session_id') != plan.session_id
            or row.get('binding') != plan.binding
            or row.get('scope', '') != queue.scope
            or row.get('recursive') is not queue.recursive
            or os.path.normcase(os.path.normpath(stored_folder))
            != os.path.normcase(os.path.normpath(str(queue.folder)))
            or row.get('initial_captured') is not False
            or any(row.get(field) != [] for field in (
                'initial', 'initial_sources', 'items', 'pending',
            ))
            or row.get('scan_generation') != 0
            or row.get('last_scan_at') != 0
            or row.get('last_change_scan_generation') != 0
            or row.get('frozen') is not True
            or row.get('force_finished') is not True
            or row.get('completed') is not False
            or type(row.get('cutoff')) not in (int, float)
            or not math.isfinite(float(row.get('cutoff', 0)))
            or row.get('cutoff', 0) <= 0
            or row.get('force_finished_at') != row.get('cutoff')):
        raise OSError('Empty capture journal could not be verified.')
    queue.restore(for_close=True, read_only=True)
    if queue.data != row:
        raise OSError('Empty capture journal changed during closure review.')
    marker = (profile_root / WATCHER_ACTIVE_CAPTURE_DIRECTORY
              / f'{plan.session_id}.json')
    with accepted_work_owner(profile_root):
        if not _local_entry(marker.parent, directory=True) or not _local_entry(marker):
            return True
        document = _read_active_capture(marker, profile_root)
        if (document['session_id'] != plan.session_id
                or document['binding'] != plan.binding
                or document['scope'] != queue.scope
                or document['folder'] != os.path.normcase(os.path.normpath(stored_folder))
                or document['recursive'] is not queue.recursive
                or os.path.normcase(os.path.normpath(
                    str(directory),
                )) != document['session_directory']):
            raise OSError('Active source protection does not match the closed shell.')
    return _retire_active_capture_marker(profile_root, marker, document)


def _local_entry(path: Path, *, directory: bool = False) -> bool:
    """Check a named profile entry without following redirected or linked nodes.

    Args:
        path (Path): Fixed profile path or enumerated direct child.
        directory (bool): Whether an existing entry must be a directory.
    Returns:
        bool: True for a safe local entry, False for a missing entry.
    Raises:
        OSError: The entry is unsafe or its metadata cannot be read.
    """
    try:
        attributes = path.lstat()
    except FileNotFoundError:
        return False
    if getattr(attributes, 'st_file_attributes', 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT:
        raise OSError('Watcher profile entry is redirected.')
    if directory:
        if not stat.S_ISDIR(attributes.st_mode):
            raise OSError('Watcher profile directory is unsafe.')
    elif not stat.S_ISREG(attributes.st_mode) or attributes.st_nlink != 1:
        raise OSError('Watcher profile file is unsafe.')
    return True


@dataclass(frozen=True)
class WatcherProfile:
    """Store post-reset settings and only one explicitly reselected destination.

    A missing profile uses the pre-reset shared settings. A pending profile
    blocks capture while older persistent writers are stopped and retired.
    """

    pending: bool
    binding: str
    preferences: dict[str, str | float | bool]

    @classmethod
    def load(cls, root: Path) -> "WatcherProfile | None":
        """Read the dedicated Watcher record independently of shared settings.

        Args:
            root (Path): The uploader's local flight workspace.
        Returns:
            WatcherProfile | None: Validated settings and fence, or legacy mode
                when the dedicated file has never been published.
        Raises:
            OSError: A present profile is redirected, unavailable or invalid.
        """
        path = root / WATCHER_PROFILE_FILE
        if not _local_entry(root, directory=True) or not _local_entry(path):
            return None
        try:
            with path.open('rb') as source:
                raw = source.read(WATCHER_PROFILE_MAX_BYTES + 1)
            if len(raw) > WATCHER_PROFILE_MAX_BYTES:
                raise ValueError('Watcher profile is oversized.')
            row = json.loads(raw)
            if not isinstance(row, dict) or set(row) != {
                'schema_version', 'pending', 'binding', 'preferences',
            }:
                raise ValueError('Watcher profile fields are invalid.')
            pending, binding, settings = (
                row['pending'], row['binding'], row['preferences'],
            )
            if (
                row['schema_version'] != 1  # Initial Watcher-only format.
                or type(pending) is not bool or not isinstance(binding, str)
                or (binding and (pending or not re.fullmatch('[0-9a-f]{64}', binding)))
                or not isinstance(settings, dict)
                or settings.keys() != WATCHER_PREFERENCE_TYPES.keys()
                or any(type(settings[key]) is not expected
                       for key, expected in WATCHER_PREFERENCE_TYPES.items())
                or not math.isfinite(settings['scan_interval_seconds'])
                or not math.isfinite(settings['stable_seconds'])
            ):
                raise ValueError('Watcher profile values are invalid.')
            return cls(pending, binding, settings)
        except (ValueError, RecursionError) as exc:
            raise OSError('Watcher profile could not be verified.') from exc

    def save(self, lease: WorkspaceLease) -> None:
        """Publish and verify one Watcher-only state under its workspace lock.

        Args:
            lease (WorkspaceLease): Exclusive owner of this flight workspace.
        Returns:
            None: The written settings and admission state were read back.
        Raises:
            OSError: Publication, file safety or readback could not be verified.
        """
        lease.verify()
        path = lease.root / WATCHER_PROFILE_FILE
        _local_entry(path)
        atomic_write_json(path, {
            'schema_version': 1,  # Initial Watcher-only format.
            'pending': self.pending,
            'binding': self.binding,
            'preferences': self.preferences,
        }, require_sync=True)
        lease.verify()
        if self.load(lease.root) != self:
            raise OSError('Watcher profile publication could not be confirmed.')


def record_capacity_handoff(
    profile_root: Path, session_directory: Path, binding: str, scope: str,
    folder: Path, recursive: bool, session_id: str,
) -> None:
    """Retain a bounded refusal witness beside its original queue journal.

    Args:
        profile_root (Path): Local uploader profile owning accepted-work state.
        session_directory (Path): Exact original flight/queue directory.
        binding (str): Destination fingerprint that encountered capacity.
        scope (str): Approved linked scope, or empty for a legacy key.
        folder (Path): Original absolute capture root.
        recursive (bool): Whether the old scan included descendant folders.
        session_id (str): Exact original durable session identifier.
    Returns:
        None: A small durable marker records overflow without listing files.
    Raises:
        OSError: Profile ownership or marker publication/readback fails.
        ValueError: The capture scope or session identity is malformed.
    """
    document = _capacity_handoff_document(
        profile_root, session_directory, binding, scope, folder, recursive,
        session_id,
    )
    folder_device = int(document['folder_device'])
    folder_inode = int(document['folder_inode'])
    handoff_root = profile_root / WATCHER_CAPACITY_HANDOFF_DIRECTORY
    marker = handoff_root / f'{folder_device}-{folder_inode}.json'
    with accepted_work_owner(profile_root):
        if not _local_entry(session_directory.parent, directory=True):
            raise OSError('Original capture collection is unavailable.')
        if not _local_entry(session_directory, directory=True):
            raise OSError('Original capture workspace is unavailable.')
        if not handoff_root.exists():
            handoff_root.mkdir()
        if not _local_entry(handoff_root, directory=True):
            raise OSError('Capacity handoff storage is unsafe.')
        if _local_entry(marker):
            existing = _read_capacity_handoff(marker, profile_root)
            if ((existing['folder_device'], existing['folder_inode'])
                    != (folder_device, folder_inode)):
                raise OSError('Capacity handoff root identity changed unexpectedly.')
            _clear_unverified_capacity_handoff(
                profile_root, session_directory, document,
            )
            return
        if sum(1 for entry in handoff_root.iterdir()) >= WATCHER_CAPACITY_HANDOFF_MAX_MARKERS:
            raise OSError('Capacity handoff history needs explicit review.')
        atomic_write_json(marker, document, require_sync=True)
        if _read_capacity_handoff(marker, profile_root) != document:
            raise OSError('Capacity handoff publication could not be confirmed.')
        _clear_unverified_capacity_handoff(
            profile_root, session_directory, document,
        )


def record_unverified_capacity_handoff(
    profile_root: Path, session_directory: Path, binding: str, scope: str,
    folder: Path, recursive: bool, session_id: str,
) -> None:
    """Retain a session-local fallback when the profile registry cannot publish.

    Args:
        profile_root (Path): Local uploader profile owning the accepted session.
        session_directory (Path): Exact original queue directory.
        binding (str): Destination fingerprint that encountered capacity.
        scope (str): Approved linked scope, or empty for a legacy key.
        folder (Path): Original absolute capture root.
        recursive (bool): Whether the old scan included descendant folders.
        session_id (str): Exact original durable session identifier.
    Returns:
        None: A fallback witness prevents ordinary session closure and restart.
    Raises:
        OSError: Session ownership or fallback publication/readback fails.
        ValueError: The capture scope or session identity is malformed.
    """
    document = _capacity_handoff_document(
        profile_root, session_directory, binding, scope, folder, recursive,
        session_id,
    )
    marker = session_directory / WATCHER_CAPACITY_UNVERIFIED_FILE
    with accepted_work_owner(session_directory):
        if (not _local_entry(session_directory.parent, directory=True)
                or not _local_entry(session_directory, directory=True)):
            raise OSError('Original capture workspace is unavailable.')
        if _local_entry(marker):
            existing = _read_capacity_handoff(marker, profile_root)
            if existing != document:
                raise OSError('Unverified capacity handoff changed unexpectedly.')
            return
        atomic_write_json(marker, document, require_sync=True)
        if _read_capacity_handoff(marker, profile_root) != document:
            raise OSError('Unverified capacity handoff could not be confirmed.')


def _capacity_handoff_document(
    profile_root: Path, session_directory: Path, binding: str, scope: str,
    folder: Path, recursive: bool, session_id: str, *,
    folder_identity: tuple[int, int] | None = None,
) -> dict[str, str | bool | int]:
    """Build and validate the exact old capture scope without file inventory.

    Args:
        profile_root (Path): Local uploader profile owning accepted work.
        session_directory (Path): Exact original queue directory.
        binding (str): Destination fingerprint that encountered capacity.
        scope (str): Approved linked scope, or empty for a legacy key.
        folder (Path): Original absolute capture root.
        recursive (bool): Whether the old scan included descendant folders.
        session_id (str): Exact original durable session identifier.
        folder_identity (tuple[int, int] | None): Previously verified physical
            identity, or None to obtain identity from the selected root.
    Returns:
        dict[str, str | bool | int]: Complete bounded witness fields.
    Raises:
        ValueError: The capture root, destination or session scope is invalid.
        OSError: The selected root identity cannot be read.
    """
    if (not folder.is_absolute() or '..' in folder.parts
            or not re.fullmatch('[0-9a-f]{64}', binding)
            or not isinstance(scope, str) or not session_id
            or Path(session_id).name != session_id
            or type(recursive) is not bool):
        raise ValueError('Capture capacity handoff scope is invalid.')
    normalized_root = os.path.normcase(os.path.abspath(profile_root))
    normalized_session = os.path.normcase(os.path.abspath(session_directory))
    allowed_session_roots = {
        os.path.join(normalized_root, 'flights'),
        os.path.join(normalized_root, 'once-queues'),
    }
    if (os.path.dirname(normalized_session) not in allowed_session_roots
            or os.path.basename(normalized_session) != session_id):
        raise ValueError('Capture handoff is outside its owned workspace.')
    if folder_identity is None:
        folder_info = folder.stat()
        folder_device, folder_inode = int(folder_info.st_dev), int(folder_info.st_ino)
    else:
        if (type(folder_identity) is not tuple or len(folder_identity) != 2
                or any(type(value) is not int or value <= 0
                       for value in folder_identity)):
            raise ValueError('Capture folder identity is invalid.')
        folder_device, folder_inode = folder_identity
    if folder_device <= 0 or folder_inode <= 0:
        raise ValueError('Capture root identity is unavailable.')
    return {
        'schema_version': 1,
        'binding': binding,
        'scope': scope,
        'folder': os.path.normcase(os.path.normpath(str(folder))),
        'folder_device': folder_device,
        'folder_inode': folder_inode,
        'recursive': recursive,
        'session_id': session_id,
        'session_directory': normalized_session,
        'reason': 'capacity_refused',
    }


def _clear_unverified_capacity_handoff(
    profile_root: Path, session_directory: Path,
    verified_document: dict[str, str | bool | int],
) -> None:
    """Remove a fallback only after profile-registry evidence reads back.

    Args:
        profile_root (Path): Local profile owning the verified registry record.
        session_directory (Path): Exact original queue directory.
        verified_document (dict[str, str | bool | int]): Readback-confirmed scope.
    Returns:
        None: The exact matching fallback is removed or no fallback was present.
    Raises:
        OSError: The fallback is malformed, changed or cannot be removed.
    """
    marker = session_directory / WATCHER_CAPACITY_UNVERIFIED_FILE
    with accepted_work_owner(session_directory):
        if not _local_entry(marker):
            return
        if _read_capacity_handoff(marker, profile_root) != verified_document:
            raise OSError('Unverified capture handoff changed unexpectedly.')
        marker.unlink()


def require_capacity_handoff_resolved(session_directory: Path) -> None:
    """Refuse ordinary local closure while only fallback evidence exists.

    Args:
        session_directory (Path): Exact retained capture workspace.
    Returns:
        None: No session-local unverified capacity witness remains.
    Raises:
        OSError: The fallback marker is redirected or unreadable.
        RuntimeError: Profile-registry publication has not resolved this witness.
    """
    marker = session_directory / WATCHER_CAPACITY_UNVERIFIED_FILE
    with accepted_work_owner(session_directory):
        if _local_entry(marker):
            raise RuntimeError(
                'Capacity handoff registry is unverified; keep this session open '
                'until its overflow witness is confirmed.',
            )


def capacity_handoff_overlaps(
    profile_root: Path, folder: Path, recursive: bool, *,
    active_session_id: str | None = None, binding: str = '', scope: str = '',
) -> bool:
    """Find retained source scopes whose exact scan region overlaps a start.

    Args:
        profile_root (Path): Local uploader profile with retained flight journals.
        folder (Path): Candidate absolute capture root for a new session.
        recursive (bool): Whether the new session will scan descendants.
        active_session_id (str | None): Exact already-armed owner session, if any.
        binding (str): Destination fingerprint required for that exact owner.
        scope (str): Approved linked scope required for that exact owner.
    Returns:
        bool: True when retained overflow or active scope intersects this scan.
    Raises:
        OSError: A retained marker, directory identity or history bound is unsafe.
        ValueError: Candidate folder is not an absolute lexical path.
    """
    if not folder.is_absolute() or '..' in folder.parts or type(recursive) is not bool:
        raise ValueError('Capture folder scope could not be verified.')
    candidate_info = folder.stat()
    candidate_identity = int(candidate_info.st_dev), int(candidate_info.st_ino)
    if candidate_identity[0] <= 0 or candidate_identity[1] <= 0:
        raise OSError('Capture folder identity could not be verified.')
    candidate_path = os.path.normcase(os.path.normpath(str(folder)))
    active_candidates: list[dict[str, str | bool | int]] = []
    with accepted_work_owner(profile_root):
        handoff_root = profile_root / WATCHER_CAPACITY_HANDOFF_DIRECTORY
        entries = (
            sorted(handoff_root.iterdir(), key=lambda entry: entry.name)
            if _local_entry(handoff_root, directory=True) else []
        )
        if len(entries) > WATCHER_CAPACITY_HANDOFF_MAX_MARKERS:
            raise OSError('Retained capture handoff history needs review.')
        for marker in entries:
            if not _local_entry(marker):
                raise OSError('Retained capacity handoff entry is unsafe.')
            if marker.suffix != '.json':
                raise OSError('Retained capacity handoff entry needs review.')
            document = _read_capacity_handoff(marker, profile_root)
            if _capacity_scope_overlaps(
                document['folder'], document['folder_device'],
                document['folder_inode'], document['recursive'], recursive,
                candidate_path, candidate_identity,
            ):
                return True
        if _unverified_capacity_handoff_overlaps(
            profile_root, folder, recursive, candidate_path, candidate_identity,
        ):
            return True
        active_candidates = _active_capture_overlaps(
            profile_root, recursive, candidate_path, candidate_identity,
            active_session_id, binding, scope,
        )
    for document in active_candidates:
        if not _active_capture_is_clean(document, profile_root):
            return True
        marker = (
            profile_root / WATCHER_ACTIVE_CAPTURE_DIRECTORY
            / f"{document['session_id']}.json"
        )
        if not _retire_active_capture_marker(profile_root, marker, document):
            return True
    return False


def _active_capture_document(
    profile_root: Path, session_directory: Path, binding: str, scope: str,
    folder: Path, recursive: bool, session_id: str, *,
    folder_identity: tuple[int, int] | None = None,
) -> dict[str, str | bool | int]:
    """Build the exact bounded source-scope witness for one flight session.

    Args:
        profile_root (Path): Local profile owning active capture records.
        session_directory (Path): Exact durable flight session directory.
        binding (str): Destination fingerprint.
        scope (str): Approved linked scope, or empty for a legacy key.
        folder (Path): Exact absolute source root.
        recursive (bool): Whether descendant folders are included.
        session_id (str): Opaque flight session identifier.
        folder_identity (tuple[int, int] | None): Previously verified physical
            root identity, or None to read the selected root's metadata.
    Returns:
        dict[str, str | bool | int]: Exact source, identity and owner fields.
    Raises:
        ValueError: The session is outside its profile-owned flight collection.
        OSError: The source directory identity cannot be verified.
    """
    document = _capacity_handoff_document(
        profile_root, session_directory, binding, scope, folder, recursive,
        session_id, folder_identity=folder_identity,
    )
    if os.path.basename(os.path.dirname(document['session_directory'])) != 'flights':
        raise ValueError('Active capture protection requires a flight session.')
    document['reason'] = 'active_capture'
    return document


def _read_active_capture(
    path: Path, profile_root: Path,
) -> dict[str, str | bool | int]:
    """Read an exact active source witness without following redirected nodes.

    Args:
        path (Path): Active-capture marker inside the profile-owned directory.
        profile_root (Path): Uploader profile owning the marker.
    Returns:
        dict[str, str | bool | int]: Validated source scope and session identity.
    Raises:
        OSError: Marker is malformed, unsafe, oversized or outside its owner.
    """
    if not _local_entry(path):
        raise OSError('Active capture protection is unavailable.')
    try:
        with path.open('rb') as source:
            raw = source.read(WATCHER_ACTIVE_CAPTURE_MAX_BYTES + 1)
        if len(raw) > WATCHER_ACTIVE_CAPTURE_MAX_BYTES:
            raise ValueError('Active capture protection is oversized.')
        row = json.loads(raw)
        required = {
            'schema_version', 'binding', 'scope', 'folder', 'folder_device',
            'folder_inode', 'recursive', 'session_id', 'session_directory',
            'reason',
        }
        if (not isinstance(row, dict) or set(row) != required
                or type(row['schema_version']) is not int or row['schema_version'] != 1
                or not isinstance(row['binding'], str)
                or not re.fullmatch('[0-9a-f]{64}', row['binding'])
                or not isinstance(row['scope'], str)
                or not isinstance(row['folder'], str)
                or not Path(row['folder']).is_absolute()
                or '..' in Path(row['folder']).parts
                or type(row['folder_device']) is not int or row['folder_device'] <= 0
                or type(row['folder_inode']) is not int or row['folder_inode'] <= 0
                or type(row['recursive']) is not bool
                or not isinstance(row['session_id'], str) or not row['session_id']
                or Path(row['session_id']).name != row['session_id']
                or not isinstance(row['session_directory'], str)
                or not Path(row['session_directory']).is_absolute()
                or Path(row['session_directory']).name != row['session_id']
                or os.path.dirname(os.path.normcase(os.path.normpath(
                    row['session_directory'],
                ))) != os.path.join(
                    os.path.normcase(os.path.abspath(profile_root)), 'flights',
                )
                or row['reason'] != 'active_capture'
                or path.name != f"{row['session_id']}.json"):
            raise ValueError('Active capture protection fields are invalid.')
        return row
    except (OSError, ValueError, RecursionError, KeyError) as exc:
        raise OSError('Active capture protection needs review.') from exc


def active_capture_journal_witness(
    directory: Path, binding: str,
) -> ActiveCaptureJournalWitness | None:
    """Read exact active capture authority for a temporarily missing journal.

    Args:
        directory (Path): Exact pending flight session under the profile.
        binding (str): Verified upload binding of the pending plan.
    Returns:
        ActiveCaptureJournalWitness | None: Validated matching scope projection,
            or None when no exact armed marker exists. This grants no Finish.
    Raises:
        OSError: A present scope is unsafe or cannot be verified.
    """
    profile_root = directory.parent.parent
    marker_root = profile_root / WATCHER_ACTIVE_CAPTURE_DIRECTORY
    marker = marker_root / f'{directory.name}.json'
    if not _local_entry(marker_root, directory=True) or not _local_entry(marker):
        return None
    saved = _read_active_capture(marker, profile_root)
    if (saved['binding'] != binding
            or saved['session_directory']
            != os.path.normcase(os.path.abspath(directory))):
        return None
    return ActiveCaptureJournalWitness(
        binding=saved['binding'], scope=saved['scope'],
        folder=saved['folder'], folder_device=saved['folder_device'],
        folder_inode=saved['folder_inode'], recursive=saved['recursive'],
        session_id=saved['session_id'],
        session_directory=saved['session_directory'],
    )


def active_capture_expects_journal(directory: Path, binding: str) -> bool:
    """Check whether an unfinished plan has an independently armed queue.

    Args:
        directory (Path): Exact pending flight session under the profile.
        binding (str): Verified upload binding of the pending plan.
    Returns:
        bool: True if an active scope names this plan and binding. This is
            evidence for retrying a read of the missing journal only.
    Raises:
        OSError: A present scope is unsafe or cannot be verified.
    """
    return active_capture_journal_witness(directory, binding) is not None


def _active_capture_overlaps(
    profile_root: Path, recursive: bool, candidate_path: str,
    candidate_identity: tuple[int, int], active_session_id: str | None,
    binding: str, scope: str,
) -> list[dict[str, str | bool | int]]:
    """Select overlapping retained scopes without probing their source roots.

    Args:
        profile_root (Path): Local profile owning active capture markers.
        recursive (bool): Candidate scan recursion policy.
        candidate_path (str): Already normalized candidate root.
        candidate_identity (tuple[int, int]): Candidate root device/file identity.
        active_session_id (str | None): Exact caller session, when already armed.
        binding (str): Caller destination fingerprint.
        scope (str): Caller approved linked scope.
    Returns:
        list[dict[str, str | bool | int]]: Exact overlapping active witnesses.
    Raises:
        OSError: Marker inventory or marker identity needs explicit review.
    """
    marker_root = profile_root / WATCHER_ACTIVE_CAPTURE_DIRECTORY
    if not _local_entry(marker_root, directory=True):
        return []
    entries = sorted(marker_root.iterdir(), key=lambda entry: entry.name)
    if len(entries) > WATCHER_ACTIVE_CAPTURE_MAX_MARKERS:
        raise OSError('Active capture protection history needs review.')
    overlaps: list[dict[str, str | bool | int]] = []
    for marker in entries:
        if not _local_entry(marker) or marker.suffix != '.json':
            raise OSError('Active capture protection history is unsafe.')
        document = _read_active_capture(marker, profile_root)
        if document['session_id'] == active_session_id:
            if (document['binding'] != binding or document['scope'] != scope
                    or document['folder'] != candidate_path
                    or document['recursive'] is not recursive
                    or (document['folder_device'], document['folder_inode'])
                    != candidate_identity):
                raise OSError('Active capture protection does not match its owner.')
            continue
        if _capacity_scope_overlaps(
            document['folder'], document['folder_device'],
            document['folder_inode'], document['recursive'], recursive,
            candidate_path, candidate_identity,
        ):
            overlaps.append(document)
    return overlaps


def _retire_active_capture_marker(
    profile_root: Path, marker: Path,
    expected: dict[str, str | bool | int],
) -> bool:
    """Remove a marker only after rereading the exact witness under its owner.

    Args:
        profile_root (Path): Local profile owning the marker directory.
        marker (Path): Exact active marker selected from a verified witness.
        expected (dict[str, str | bool | int]): Previously validated document.
    Returns:
        bool: True if exact witness was removed or was already absent.
    Raises:
        OSError: Marker storage changed or its exact witness cannot be verified.
    """
    with accepted_work_owner(profile_root):
        if not _local_entry(marker.parent, directory=True) or not _local_entry(marker):
            return True
        if _read_active_capture(marker, profile_root) != expected:
            raise OSError('Active capture protection changed during completion review.')
        marker.unlink()
        return not _local_entry(marker)


def _active_capture_is_clean(
    document: dict[str, str | bool | int], profile_root: Path, *,
    queue: WatchQueueStore | None = None,
    scan_evidence: tuple[tuple[int, int], int, float] | None = None,
) -> bool:
    """Verify exact unforced queue completion before releasing a source guard.

    Args:
        document (dict[str, str | bool | int]): Validated active witness.
        profile_root (Path): Profile expected to own its flight session.
        queue (WatchQueueStore | None): Existing durably completed queue owner;
            None requests a fresh verified journal restore.
        scan_evidence (tuple[tuple[int, int], int, float] | None): Complete scan
            root identity, generation and timestamp carried from discovery.
    Returns:
        bool: True only for exact, empty, complete post-cutoff photo evidence.
    """
    directory = Path(str(document['session_directory']))
    try:
        if (os.path.normcase(os.path.normpath(str(directory.parent)))
                != os.path.normcase(os.path.normpath(
                    str(profile_root / 'flights'),
                ))):
            return False
        if (not _local_entry(directory.parent, directory=True)
                or not _local_entry(directory, directory=True)):
            return False
        plan = SessionPlan.load(directory, check_queue=False)
        if (plan.binding != document['binding'] or plan.abandoned
                or plan.directory.name != document['session_id']):
            return False
        root = Path(str(document['folder']))
        if queue is None:
            root_info = root.stat()
            if (int(root_info.st_dev), int(root_info.st_ino)) != (
                    document['folder_device'], document['folder_inode']):
                return False
            journal_row = read_document(directory / 'watch-drain.json')
            stored_folder = journal_row.get('folder')
            if (not isinstance(stored_folder, str)
                    or os.path.normcase(os.path.normpath(stored_folder))
                    != document['folder']):
                return False
            queue = WatchQueueStore(
                directory / 'watch-drain.json', plan.binding, Path(stored_folder),
                bool(document['recursive']), scope=str(document['scope']),
            )
            queue.restore(read_only=True)
        elif (queue.path.parent != directory or queue.binding != plan.binding
                or queue.scope != document['scope']
                or queue.recursive is not document['recursive']
                or os.path.normcase(os.path.normpath(str(queue.folder)))
                != document['folder']
                or scan_evidence is None
                or scan_evidence[0] != (
                    document['folder_device'], document['folder_inode'],
                )
                or queue.scan_generation != scan_evidence[1]
                or queue.last_scan_at != scan_evidence[2]):
            return False
        row = (queue.committed_snapshot() if scan_evidence is not None
               else queue.data)
        if (scan_evidence is not None and any(
                queue.data.get(key) != row.get(key) for key in (
                    'session_id', 'binding', 'scope', 'folder', 'recursive',
                    'initial_captured', 'pending', 'frozen', 'cutoff',
                    'completed', 'force_finished', 'retained_stop',
                    'order_verified', 'last_scan_at', 'scan_generation',
                    'last_change_scan_generation',
                ))):
            return False
        cutoff = row.get('cutoff')
        journal_folder = row.get('folder')
        return (
            row.get('schema_version') == 2
            and row.get('session_id') == document['session_id']
            and row.get('binding') == document['binding']
            and row.get('scope', '') == document['scope']
            and isinstance(journal_folder, str)
            and os.path.normcase(os.path.normpath(journal_folder))
            == document['folder']
            and row.get('recursive') is document['recursive']
            and row.get('initial_captured') is True
            and row.get('completed') is True
            and row.get('frozen') is True
            and isinstance(cutoff, (int, float)) and cutoff > 0
            and row.get('force_finished') is False
            and row.get('retained_stop') is not True
            and row.get('order_verified') is True
            and row.get('pending') == []
            and row.get('last_scan_at', 0) >= cutoff
            and row.get('scan_generation', 0)
            > row.get('last_change_scan_generation', 0)
        )
    except (OSError, RuntimeError, TypeError, ValueError, KeyError):
        return False


def _unverified_capacity_handoff_overlaps(
    profile_root: Path, folder: Path, recursive: bool,
    candidate_path: str, candidate_identity: tuple[int, int],
) -> bool:
    """Find durable session-local fallbacks left by failed registry writes.

    Args:
        profile_root (Path): Local uploader profile with retained sessions.
        folder (Path): Candidate absolute capture root.
        recursive (bool): Whether the new session scans descendants.
        candidate_path (str): Already normalized candidate root path.
        candidate_identity (tuple[int, int]): Candidate root identity.
    Returns:
        bool: True when an unfinished fallback witness overlaps the new scope.
    Raises:
        OSError: A fallback witness or active-session record is malformed.

    The caller holds the profile accepted-work owner across registry and
    fallback inspection so marker promotion cannot fall between the checks.
    """
    roots = (profile_root / 'flights', profile_root / 'once-queues')
    inspected = 0
    for root in roots:
        if not _local_entry(root, directory=True):
            continue
        try:
            entries = sorted(root.iterdir(), key=lambda entry: entry.name)
        except OSError as exc:
            raise OSError('Unverified capture handoffs are unavailable.') from exc
        for entry in entries:
            try:
                attributes = entry.lstat()
            except FileNotFoundError:
                continue
            if (stat.S_ISLNK(attributes.st_mode)
                    or getattr(attributes, 'st_file_attributes', 0)
                    & stat.FILE_ATTRIBUTE_REPARSE_POINT):
                raise OSError('Retained capture directory is redirected.')
            if not stat.S_ISDIR(attributes.st_mode):
                continue
            marker = entry / WATCHER_CAPACITY_UNVERIFIED_FILE
            if not _local_entry(marker):
                continue
            inspected += 1
            if inspected > WATCHER_CAPACITY_UNVERIFIED_MAX_MARKERS:
                raise OSError('Unverified capture handoff history needs review.')
            document = _read_capacity_handoff(marker, profile_root)
            if os.path.normcase(os.path.normpath(
                document['session_directory'],
            )) != os.path.normcase(os.path.normpath(str(entry))):
                raise OSError('Unverified capture handoff session changed.')
            if root.name == 'flights':
                plan_path = entry / 'completion.json'
                if not _local_entry(plan_path):
                    raise OSError('Unverified capture plan is unavailable.')
                plan = read_document(plan_path)
                if type(plan.get('completed')) is not bool:
                    raise OSError('Unverified capture plan is malformed.')
                if plan['completed']:
                    continue
                if plan.get('binding') != document['binding']:
                    raise OSError('Unverified capture binding changed.')
            if _capacity_scope_overlaps(
                document['folder'], document['folder_device'],
                document['folder_inode'], document['recursive'], recursive,
                candidate_path, candidate_identity,
            ):
                return True
    return False


def _read_capacity_handoff(
    path: Path, profile_root: Path,
) -> dict[str, str | bool | int]:
    """Read and validate one small retained refusal witness.

    Args:
        path (Path): Marker in a retained local capture workspace.
        profile_root (Path): Local uploader profile owning the marker directory.
    Returns:
        dict[str, str | bool | int]: Exact version-one scope and reason fields.
    Raises:
        OSError: Marker cannot be read safely or fails its bounded schema.
    """
    if not _local_entry(path):
        raise OSError('Capacity handoff marker is unavailable.')
    try:
        with path.open('rb') as source:
            raw = source.read(WATCHER_CAPACITY_HANDOFF_MAX_BYTES + 1)
        if len(raw) > WATCHER_CAPACITY_HANDOFF_MAX_BYTES:
            raise ValueError('Capacity handoff marker is oversized.')
        row = json.loads(raw)
        required = {
            'schema_version', 'binding', 'scope', 'folder', 'folder_device',
            'folder_inode', 'recursive', 'session_id', 'session_directory',
            'reason',
        }
        if (not isinstance(row, dict) or set(row) != required
                or type(row['schema_version']) is not int or row['schema_version'] != 1
                or not isinstance(row['binding'], str)
                or not re.fullmatch('[0-9a-f]{64}', row['binding'])
                or not isinstance(row['scope'], str)
                or not isinstance(row['folder'], str)
                or not Path(row['folder']).is_absolute()
                or '..' in Path(row['folder']).parts
                or type(row['folder_device']) is not int or row['folder_device'] <= 0
                or type(row['folder_inode']) is not int or row['folder_inode'] <= 0
                or type(row['recursive']) is not bool
                or not isinstance(row['session_id'], str)
                or not row['session_id']
                or Path(row['session_id']).name != row['session_id']
                or not isinstance(row['session_directory'], str)
                or not Path(row['session_directory']).is_absolute()
                or Path(row['session_directory']).name != row['session_id']
                or os.path.dirname(os.path.normcase(os.path.normpath(
                    row['session_directory'],
                ))) not in {
                    os.path.join(os.path.normcase(os.path.abspath(profile_root)), 'flights'),
                    os.path.join(os.path.normcase(os.path.abspath(profile_root)), 'once-queues'),
                }
                or row['reason'] != 'capacity_refused'):
            raise ValueError('Capacity handoff fields are invalid.')
        return row
    except (OSError, ValueError, RecursionError, KeyError) as exc:
        raise OSError('Retained capacity handoff needs review.') from exc


def _capacity_scope_overlaps(
    previous_folder: str, previous_device: int, previous_inode: int,
    previous_recursive: bool,
    candidate_recursive: bool,
    candidate_path: str, candidate_identity: tuple[int, int],
) -> bool:
    """Compare lexical folder ancestry without resolving filesystem paths.

    Args:
        previous_folder (str): Retained absolute folder boundary.
        previous_device (int): Selected root device identity at refusal time.
        previous_inode (int): Selected root file identity at refusal time.
        previous_recursive (bool): Whether retained boundary included descendants.
        candidate_recursive (bool): Whether new boundary includes descendants.
        candidate_path (str): Already normalized candidate root path.
        candidate_identity (tuple[int, int]): Candidate root device/file identity.
    Returns:
        bool: Whether either recursive scan can observe the other's root.
    """
    previous = Path(os.path.normcase(os.path.normpath(previous_folder)))
    candidate = Path(candidate_path)
    if previous == candidate:
        return True
    if candidate_identity == (previous_device, previous_inode):
        return True
    try:
        shared = Path(os.path.commonpath((str(previous), str(candidate))))
    except ValueError:
        return False
    return (
        previous_recursive and shared == previous
        or candidate_recursive and shared == candidate
    )


def discard_capture_queues(lease: WorkspaceLease) -> tuple[int, int]:
    """Retire all GUI capture plans and release their queue and restart files.

    Args:
        lease (WorkspaceLease): Flight workspace owner after all capture writers
            and recovery publishers in this process have stopped.
    Returns:
        tuple[int, int]: Count of plans closed and queue journals removed.
    Raises:
        OSError: An owned file cannot be safely inspected or retired. Repeating
            the operation after a partial write is safe.
    """
    discard_watcher_continuations(lease)
    plans_closed = journals_removed = 0
    for directory in lease.root.iterdir():
        info = directory.lstat()
        if stat.S_ISREG(info.st_mode):
            continue
        _local_entry(directory, directory=True)
        plan_path = directory / 'completion.json'
        queue_path = directory / 'watch-drain.json'
        backup = directory / 'completion.before-watcher-reset.json'
        has_plan = _local_entry(plan_path)
        has_queue = _local_entry(queue_path)
        plan = None
        if has_plan:
            try:
                plan = SessionPlan.load(directory, check_queue=False)
            except ValueError:
                # Preserve malformed evidence for support while replacing it
                # with a valid, local-only plan for the saved report browser.
                if _local_entry(backup):
                    raise OSError('Another invalid capture plan is already retained.')
                plan_path.rename(backup)
        if plan is None and _local_entry(backup):
            plan = SessionPlan(
                directory, connection_binding('', ''), (), False, local_only=True,
            )
        if plan is not None and not plan.completed:
            plan.persist_abandoned(lease)
            plans_closed += 1
        if has_queue:
            queue_path.unlink()
            journals_removed += 1
        # This is explicit Watcher factory-reset cleanup. The profile-level
        # overflow registry lives outside these session directories.
        fallback_path = directory / WATCHER_CAPACITY_UNVERIFIED_FILE
        if _local_entry(fallback_path):
            fallback_path.unlink()
    preferences = FlightPreferences.load(lease.root)
    if preferences.recording != FlightPreferences().recording:
        replace(preferences, recording=FlightPreferences().recording).save(lease.root)
    lease.verify()
    return plans_closed, journals_removed


def discard_capture_admission_markers(profile_root: Path) -> None:
    """Retire profile-wide source admission markers during factory reset.

    Args:
        profile_root (Path): Canonical uploader profile containing the marker
            registries used by Watcher workers.
    Returns:
        None: Both Watcher marker registries have been retired.
    Raises:
        OSError: A registry entry is redirected, unsafe, or cannot be retired.
    """
    with accepted_work_owner(profile_root):
        for name in (
            WATCHER_ACTIVE_CAPTURE_DIRECTORY,
            WATCHER_CAPACITY_HANDOFF_DIRECTORY,
        ):
            root = profile_root / name
            if not _local_entry(root, directory=True):
                continue
            for entry in root.iterdir():
                if not _local_entry(entry):
                    raise OSError('Watcher admission history needs review.')
                entry.unlink()
                if _local_entry(entry):
                    raise OSError('Watcher admission marker could not be retired.')
            root.rmdir()
            if _local_entry(root, directory=True):
                raise OSError('Watcher admission registry could not be retired.')


def discard_watcher_continuations(lease: WorkspaceLease) -> None:
    """Retire saved restart intents when a newer explicit Start supersedes them.

    Args:
        lease (WorkspaceLease): Exact flight workspace owner at the new-start
            publication boundary.
    Returns:
        None: Saved Watcher restart records have been retired.
    Raises:
        OSError: A continuation path is unsafe or cannot be retired.
    """
    lease.verify()
    for name in WATCHER_CONTINUATION_FILES:
        path = lease.root / name
        if not _local_entry(path):
            continue
        path.unlink()
        if _local_entry(path):
            raise OSError('Watcher continuation could not be retired.')
    lease.verify()


def discard_once_queues(profile: Path) -> int:
    """Forget one-scan queue journals while holding the dedicated one-scan lock.

    Args:
        profile (Path): Per-user uploader configuration directory under its
            one-scan lock. Import journals live under a different owner.
    Returns:
        int: Number of one-scan journals removed.
    Raises:
        OSError: A queue path is redirected or its file could not be removed.
    """
    root = profile / 'once-queues'
    if not _local_entry(root, directory=True):
        return 0
    count = 0
    for directory in root.iterdir():
        _local_entry(directory, directory=True)
        path = directory / 'watch-drain.json'
        if _local_entry(path):
            path.unlink()
            count += 1
        # This function is called only by the explicit Watcher reset path.
        # Profile-level handoff markers remain outside reset cleanup.
        fallback = directory / WATCHER_CAPACITY_UNVERIFIED_FILE
        if _local_entry(fallback):
            fallback.unlink()
    return count
