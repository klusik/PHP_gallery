# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/queue.py
# Module Type: Windows Service
# Purpose: Retain capture admission and immutable FIFO order independently of HTTP.
# Responsibilities:
#   - Journal observed source generations before hashing or network work.
#   - Preserve target binding, Finish/Force intent and retry/unknown outcomes.
#   - Retain one-use photo approval and prior uncertainty through normal FIFO.
#   - Extend state_store atomic publication without importing desktop UI owners.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Destination-bound capture queue shared by discovery and its single consumer."""

import copy
import hashlib
import json
import math
import os
import random
import re
import stat
import threading
import time
import uuid
from collections import Counter
from dataclasses import asdict, dataclass, replace
from datetime import datetime
from pathlib import Path
from typing import Callable

from ..models import JsonValue
from ..state_store import (
    _reject_mode_history_constant,
    _strict_mode_history_float,
    accepted_work_owner,
    atomic_write_bytes,
    atomic_write_json,
    encode_json_payload,
)
from ..retry_timing import bounded_retry_delay

# Purpose: Bound complete queue reads, including retained acknowledgements.
# Type: int. Units: bytes. Scope: one session journal.
# Consumers: _read_queue_bytes and WatchQueueStore._publish.
# Rationale: 32 MiB covers long capture sessions while refusing unbounded JSON.
WATCH_QUEUE_MAX_BYTES = 32 * 1024 * 1024

# A single forensic sidecar remains outside JSON journal discovery.
WATCH_QUEUE_REPAIR_WITNESS_NAME = '.watch-drain-repair-witness'

# Purpose: Bound admission without ever dropping already accepted photographs.
# Type: int. Units: source generations. Scope: one capture session.
# Consumers: WatchQueueStore.reconcile.
# Rationale: 20000 covers extended captures; exhaustion blocks visibly on disk.
WATCH_QUEUE_MAX_ITEMS = 20000

# Purpose: Keep admission below the complete-journal hard ceiling so the current
#   head can still publish its next durable disposition.
# Type: int. Units: bytes. Scope: new source admission to one queue journal.
# Consumers: WatchQueueStore.reconcile.
# Rationale: 64 KiB covers ordinary head transitions and their readback metadata;
# the existing 32 MiB ceiling remains authoritative for every publication.
WATCH_QUEUE_ACK_RESERVE_BYTES = 64 * 1024

# Purpose: Recover one transient journal read error after durable publication.
# Type: int. Units: additional strict read attempts. Scope: one post-write
#   WatchQueueStore readback while its accepted-work owner is still held.
# Consumers: WatchQueueStore._publish.
# Rationale: One retry may confirm the exact intended row; a mismatch or a
#   second read failure remains unconfirmed and never advances memory.
WATCH_QUEUE_READBACK_RECOVERY_ATTEMPTS = 1

# Purpose: Warn before a long-running journal reaches its byte or generation cap.
# Type: int. Units: bytes and source generations. Scope: one queue journal.
# Consumers: WatchQueueStore.capacity_warning and WatcherThread.
# Rationale: 24 MiB and 15000 entries are 75% of the corresponding hard bounds.
WATCH_QUEUE_WARNING_BYTES = 24 * 1024 * 1024
WATCH_QUEUE_WARNING_ITEMS = 15000


class QueueAdmissionCapacityError(ValueError):
    """Identify an admission refusal while preserving existing journal work."""

# Purpose: Reconcile missed filesystem notifications throughout network waits.
# Type: float. Units: seconds. Scope: each active local producer.
# Consumers: WatcherThread._produce_photographs.
# Rationale: One second limits normal capture observation delay without hashing.
WATCH_QUEUE_RECONCILE_SECONDS = 1.0

# Purpose: Require an unchanged observation interval even with a zero UI preference.
# Type: float. Units: seconds. Scope: source stability and final reconciliation.
# Consumers: FileStabilityTracker, WatcherThread._consume_head and _run_owned.
# Rationale: Half a second preserves the existing minimum against partial writers.
WATCH_QUEUE_STABILITY_MIN_SECONDS = 0.5

# Purpose: Pace retryable pre-dispatch and inventory failures without storms.
# Type: tuple[float,float]. Units: seconds. Scope: one queue head's retry delay.
# Consumers: WatchQueueStore.defer.
# Rationale: Five seconds initially and 300 seconds maximum retain intent
#   indefinitely while keeping unavailable installations quiet.
WATCH_QUEUE_RETRY_SECONDS = (5.0, 300.0)

# Purpose: Bound exponent growth before applying the retry-delay ceiling.
# Type: int. Units: doublings. Scope: one unresolved queue head.
# Consumers: WatchQueueStore.defer.
# Rationale: Six doublings already exceed the five-minute delay ceiling.
WATCH_QUEUE_RETRY_MAX_DOUBLINGS = 6

WATCH_QUEUE_STATES = frozenset({
    'observed', 'stabilizing', 'preparing', 'inventory', 'dispatching',
    'retry_wait', 'auth_required', 'uncertain', 'blocked', 'acknowledged', 'skipped',
})


@dataclass(frozen=True)
class WatchSource:
    """Retain one observation's path, identity, chronological evidence and size."""

    path: str
    signature: str
    size: int
    captured_at: float
    born_at: float
    first_seen: float
    clock: str
    identity: str = ''
    existence_at: float = 0.0
    modified_ns: int = 0


def observe_watch_source(
    path: Path, first_seen: float, *, info: os.stat_result | None = None,
) -> WatchSource:
    """Read cheap source identity without hashing a possibly unfinished image.

    Steam's embedded local capture timestamp precedes the game-independent
    tie breaker. Otherwise native birth time is used when available, followed
    by first observation. Modification time detects changes, never FIFO order.

    Args:
        path (Path): Supported source beneath the already selected folder.
        first_seen (float): Local discovery's Unix timestamp in seconds.
        info (os.stat_result | None): Optional exact lstat result already read by
            the caller, allowing a source signature and safe file snapshot to
            share one observed metadata generation.

    Returns:
        WatchSource: Identity digest, byte size and explicit clock evidence.

    Raises:
        OSError: The source is missing, redirected or not a regular file.
    """
    info = path.lstat() if info is None else info
    if not stat.S_ISREG(info.st_mode):
        raise OSError('Screenshot source is not an ordinary local file.')
    # OneDrive cloud files can be regular reparse entries. Admit their metadata
    # without hydrating them; the existing same-handle upload owner verifies
    # exact file identity/bytes before dispatch and refuses unsafe deletion.
    native_birth = getattr(info, 'st_birthtime', None)
    if native_birth is None and os.name == 'nt':
        native_birth = info.st_ctime
    born = float(native_birth) if native_birth is not None else first_seen
    captured, clock = born, 'birth' if born != first_seen else 'first_seen'
    match = re.fullmatch(r'\d+_(\d{14})_\d+\.[A-Za-z0-9]+', path.name)
    if match is not None:
        try:
            captured = datetime.strptime(match[1], '%Y%m%d%H%M%S').timestamp()
            clock = 'steam_filename_local'
        except (ValueError, OverflowError, OSError):
            pass  # Unknown filename clocks retain the explicit native fallback.
    identity = [
        info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns,
        # First observation is a chronological fallback, never file identity.
        # A platform without birth time must produce the same signature on
        # every unchanged scan, including after a process restart.
        getattr(info, 'st_birthtime_ns',
                int(native_birth * 1_000_000_000) if native_birth is not None else 0),
    ]
    signature = hashlib.sha256(repr(identity).encode('ascii')).hexdigest()
    generation = hashlib.sha256(repr((
        info.st_dev, info.st_ino, native_birth,
    )).encode('ascii')).hexdigest()
    return WatchSource(
        str(path), signature, info.st_size, captured, born, first_seen, clock,
        generation, float(info.st_ctime), info.st_mtime_ns,
    )


@dataclass(frozen=True)
class WatchQueueItem:
    """Describe an immutable session position and its durable processing state."""

    item_id: str
    sequence: int
    source: WatchSource
    state: str = 'observed'
    sha256: str = ''
    attempts: int = 0
    next_retry_at: float = 0.0
    reason: str = ''
    phase: str = 'discovery'
    http_status: int | None = None
    inventory_ready: bool = False
    disposition: str = ''
    last_source_change: float = 0.0
    disposition_at: float = 0.0
    photo_operation_gallery_id: int = 0
    photo_operation_thumbnails: bool | None = None
    photo_operation_reserved: bool = False

    def record(self) -> dict[str, JsonValue]:
        """Serialize this item without changing the shape of legacy-only rows.

        Returns:
            dict[str, JsonValue]: Exact persisted item including any selected
                photo operation. Older consumers fail closed on that operation.
        """
        row = asdict(self)
        if self.photo_operation_gallery_id == 0:
            for name in ('photo_operation_gallery_id', 'photo_operation_thumbnails', 'photo_operation_reserved'):
                row.pop(name)
        return row


def _queue_object(pairs: list[tuple[str, JsonValue]]) -> dict[str, JsonValue]:
    """Reject duplicate object keys instead of replacing earlier queue evidence.

    Args:
        pairs (list[tuple[str, JsonValue]]): Ordered decoded JSON key/value pairs.

    Returns:
        dict[str, JsonValue]: Object with each original key represented once.

    Raises:
        ValueError: A key occurs more than once.
    """
    result: dict[str, JsonValue] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate capture journal field.')
        result[key] = value
    return result


def _queue_entry_stamp(
    info: os.stat_result, *, directory: bool = False,
) -> tuple[int, int, int, int]:
    """Verify native identity and local availability of queue storage.

    Args:
        info (os.stat_result): Metadata from a named entry or open handle.
        directory (bool): Whether the entry is the owning directory.
    Returns:
        tuple[int, int, int, int]: Device, inode, byte length and mtime in
            nanoseconds. Directory comparisons use only device and inode.
    Raises:
        OSError: The entry is redirected, offline or unsuitable for a journal.
    """
    attributes = getattr(info, 'st_file_attributes', 0)
    if attributes & (stat.FILE_ATTRIBUTE_REPARSE_POINT | stat.FILE_ATTRIBUTE_OFFLINE):
        raise OSError('Capture journal storage is redirected or offline.')
    ordinary = (stat.S_ISDIR(info.st_mode) if directory else
                stat.S_ISREG(info.st_mode) and info.st_nlink == 1)
    if not ordinary or info.st_ino <= 0:
        raise OSError('Capture journal storage identity is unsafe.')
    return info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns


def _read_queue_bytes(path: Path) -> bytes:
    """Read exact bounded bytes from one stable journal or repair witness.

    Args:
        path (Path): Named queue file inside its exact session directory.
    Returns:
        bytes: Complete literal bytes from the verified regular local file.
    Raises:
        FileNotFoundError: The named file or its directory is initially absent.
        OSError: Storage changes during the read or its identity is unsafe.
        ValueError: The file exceeds the complete-journal byte cap.
    """
    parent = _queue_entry_stamp(path.parent.lstat(), directory=True)[:2]
    before = _queue_entry_stamp(path.lstat())
    size = before[2]
    if size > WATCH_QUEUE_MAX_BYTES:
        raise ValueError('Capture journal exceeds its safe size limit.')
    flags = (os.O_RDONLY | getattr(os, 'O_BINARY', 0)
             | getattr(os, 'O_NOFOLLOW', 0) | getattr(os, 'O_NONBLOCK', 0))
    try:
        descriptor = os.open(path, flags)
        try:
            source = os.fdopen(descriptor, 'rb')
        except BaseException:
            os.close(descriptor)
            raise
        with source:
            if _queue_entry_stamp(os.fstat(source.fileno())) != before:
                raise OSError('Capture journal changed while opening.')
            # The extra byte detects growth beyond the observed file size.
            raw = source.read(size + 1)
            finished = _queue_entry_stamp(os.fstat(source.fileno()))
        named = _queue_entry_stamp(path.lstat())
        current_parent = _queue_entry_stamp(path.parent.lstat(), directory=True)[:2]
    except FileNotFoundError as error:
        raise OSError('Capture journal disappeared while reading.') from error
    if len(raw) != size or finished != before or named != before or current_parent != parent:
        raise OSError('Capture journal changed while reading.')
    return raw


class WatchRecoveryError(ValueError):
    """Give a refused Watcher continuation a stable diagnostic reason."""

    def __init__(self, reason: str, message: str) -> None:
        """Attach the recovery reason separately from the displayed message.

        Args:
            reason (str): Source-defined diagnostic identifier for this refusal.
            message (str): User-facing explanation of the refused continuation.
        Returns:
            None: Preserves the existing ValueError handling contract.
        """
        super().__init__(message)
        self.reason = reason


class WatchQueueStore:
    """Own readback-verified queue transitions under one producer/consumer lock."""

    def __init__(
        self, path: Path, binding: str, folder: Path, recursive: bool,
        *, clock: Callable[[], float] = time.time,
        allowed_paths: tuple[str, ...] | None = None,
        scope: str = '',
        retry_jitter_sample: Callable[[], float] | None = None,
    ) -> None:
        """Select an existing session journal without admitting or sending files.

        Args:
            path (Path): Session-owned watch-drain.json publication path.
            binding (str): Verified issuer/account/gallery or legacy connection digest.
            folder (Path): Original absolute capture folder.
            recursive (bool): Original subfolder admission preference.
            clock (Callable[[], float]): Unix-seconds clock, injectable for fixtures.
            allowed_paths (tuple[str, ...] | None): Exact accepted import sources;
                None retains capture-folder containment instead of explicit selection.
            scope (str): Exact approved linked scope, or empty for legacy keys.
            retry_jitter_sample (Callable[[], float] | None): Optional sample
                source for deterministic tests; None creates a private PRNG.

        Returns:
            None: Creates an uninitialized journal owner and its shared lock.
        """
        self.path = path
        self.binding = binding
        self.folder = folder
        self.recursive = recursive
        self.clock = clock
        self.allowed_paths = allowed_paths
        self.scope = scope
        self._retry_jitter_sample = (
            retry_jitter_sample or random.Random().random
        )
        self.lock = threading.RLock()
        self.recovery_decision_active = threading.Event()
        self.reconciliation_deferred = False
        self.data: dict[str, JsonValue] = {}
        self._disk_baseline: dict[str, JsonValue] | None = None
        self._committed_projection: dict[str, JsonValue] | None = None
        self._repair_witness_pending = False
        self.last_scan_at = 0.0
        self.scan_generation = 0
        self._last_verified_publication: tuple[float, float] | None = None
        self._capacity_warning = False

    @property
    def last_publication_monotonic(self) -> float | None:
        """Return the latest durable publication time on the monotonic clock.

        Returns:
            float | None: Monotonic exact-readback time, or None before a write.
        """
        checkpoint = self._last_verified_publication
        return checkpoint[0] if checkpoint is not None else None

    @property
    def last_publication_wall(self) -> float | None:
        """Return the wall timestamp paired with the latest verified publication.

        Returns:
            float | None: Unix timestamp for display, or None before a write.
        """
        checkpoint = self._last_verified_publication
        return checkpoint[1] if checkpoint is not None else None

    @property
    def last_verified_publication(self) -> tuple[float | None, float | None]:
        """Return the latest exact-readback publication checkpoint from memory.

        Returns:
            tuple[float | None, float | None]: Monotonic and Unix timestamps
                assigned only after durable bytes matched the intended journal.
                The immutable tuple is lock-free and may be None before a write.
        """
        checkpoint = self._last_verified_publication
        return checkpoint if checkpoint is not None else (None, None)

    @staticmethod
    def read_journal(path: Path) -> dict[str, JsonValue]:
        """Read a bounded nonredirected complete journal without repairing it.

        Args:
            path (Path): Owned Watcher journal whose committed state is needed.
        Returns:
            dict[str, JsonValue]: Strict string-keyed persisted queue document.

        Raises:
            OSError: The journal cannot be read or uses an unsafe path.
            ValueError: The document is oversized, malformed or not an object.
        """
        return WatchQueueStore._read_journal_snapshot(path)[0]

    @staticmethod
    def _read_journal_snapshot(path: Path) -> tuple[dict[str, JsonValue], bytes]:
        """Read and return one bounded journal projection with its literal bytes.

        Args:
            path (Path): Owned Watcher journal whose committed state is needed.

        Returns:
            tuple[dict[str, JsonValue], bytes]: Strict document and exact source
                bytes from the same bounded read.

        Raises:
            OSError: The journal cannot be read or uses an unsafe path.
            ValueError: The document is oversized, malformed or not an object.
        """
        raw = _read_queue_bytes(path)
        row = json.loads(
            raw, object_pairs_hook=_queue_object,
            parse_constant=_reject_mode_history_constant,
            parse_float=_strict_mode_history_float,
        )
        if not isinstance(row, dict):
            raise ValueError('Capture journal is not an object.')
        return row, raw

    def _publish_repair_witness(self, content: bytes) -> None:
        """Durably publish and verify one bounded literal repair snapshot.

        Args:
            content (bytes): Exact original journal bytes from verified repair.

        Returns:
            None: The exact witness was synced and read back without redirects.

        Raises:
            OSError: Staging, sync, path safety or exact readback fails.
            ValueError: The witness exceeds the complete journal byte cap.
        """
        path = self.path.with_name(WATCH_QUEUE_REPAIR_WITNESS_NAME)
        _queue_entry_stamp(path.parent.lstat(), directory=True)
        try:
            _queue_entry_stamp(path.lstat())
        except FileNotFoundError:
            pass
        atomic_write_bytes(
            path, content, require_sync=True, max_bytes=WATCH_QUEUE_MAX_BYTES,
        )
        if _read_queue_bytes(path) != content:
            raise OSError('Capture repair witness readback differs.')

    def _publish(
        self, row: dict[str, JsonValue], *,
        expected_baseline: dict[str, JsonValue] | None = None,
        require_absent: bool = False,
    ) -> None:
        """Publish and verify a complete transition before changing live state.

        Args:
            row (dict[str, JsonValue]): Queue document with binding, ordered item
                records, admission exclusions, retry state and Finish metadata.
            expected_baseline (dict[str, JsonValue] | None): Exact literal
                journal row loaded and fully validated by restore, or None to
                compare with this owner's last confirmed disk baseline.
            require_absent (bool): Initialize only when no journal exists.

        Returns:
            None: Advances memory only after required fsync and exact readback.

        Raises:
            OSError: Durable publication or readback fails.
            ValueError: The document is oversized or publication is unconfirmed.
        """
        serialized_size = len(encode_json_payload(row).encode('utf-8'))
        if serialized_size > WATCH_QUEUE_MAX_BYTES:
            raise ValueError('Capture journal is full; source photographs retained.')
        try:
            _queue_entry_stamp(self.path.parent.lstat(), directory=True)
        except FileNotFoundError:
            pass  # The accepted-work owner creates a new session directory.
        with accepted_work_owner(self.path.parent):
            _queue_entry_stamp(self.path.parent.lstat(), directory=True)
            current, witness = None, None
            try:
                self.path.lstat()
            except FileNotFoundError:
                pass
            else:
                if self._repair_witness_pending:
                    # Preserve the exact bytes verified under this owner, also
                    # when a read-only inspection preceded the actual repair.
                    current, witness = self._read_journal_snapshot(self.path)
                else:
                    current = self.read_journal(self.path)
            baseline = (
                self._disk_baseline if expected_baseline is None
                else expected_baseline
            )
            if (require_absent and current is not None) or current != baseline:
                raise ValueError('Capture journal changed under another owner.')
            if witness is not None:
                self._publish_repair_witness(witness)
            atomic_write_json(self.path, row, require_sync=True)
            try:
                published = self.read_journal(self.path)
            except OSError as first_read_error:
                for _attempt in range(WATCH_QUEUE_READBACK_RECOVERY_ATTEMPTS):
                    try:
                        published = self.read_journal(self.path)
                    except (OSError, ValueError):
                        raise first_read_error
                    if published != row:
                        raise first_read_error
                    break
                else:
                    raise first_read_error
            if published != row:
                raise ValueError('Capture journal publication could not be confirmed.')
            self.data = row
            self._disk_baseline = copy.deepcopy(row)
            self._committed_projection = self._disk_baseline
            self._repair_witness_pending = False
            self._last_verified_publication = (time.monotonic(), time.time())
            self._capacity_warning = (
                serialized_size >= WATCH_QUEUE_WARNING_BYTES
                or len(row.get('items', [])) >= WATCH_QUEUE_WARNING_ITEMS
            )

    @property
    def capacity_warning(self) -> bool:
        """Report whether verified history has entered its documented warning band.

        Returns:
            bool: True at either 75% warning threshold, before admission reserve.
        """
        return self._capacity_warning

    def committed_snapshot(self) -> dict[str, JsonValue]:
        """Return the last readback-confirmed journal projection.

        This validated projection is replaced only after exact publication /
        readback or a complete read-only restore. It may safely normalize an
        interrupted dispatch in memory. `_disk_baseline` separately retains the
        exact literal row required for the next compare-and-publish.

        It lets passive recovery avoid waiting for the producer/consumer lock
        or an in-progress filesystem publication.

        Returns:
            dict[str, JsonValue]: Read-only published queue document.

        Raises:
            ValueError: No verified queue projection has been loaded.
        """
        committed = self._committed_projection
        if committed is None:
            raise ValueError('Committed capture queue snapshot is unavailable.')
        # Published projections are replaced, not mutated in place; callers
        # must treat this view as read-only.
        return committed

    def _new_document(self, initial: list[WatchSource] | None) -> dict[str, JsonValue]:
        """Build new session data without replacing an existing recovery file.

        Args:
            initial (list[WatchSource] | None): Exact startup observations, or
                None while the background initial scan has not completed.

        Returns:
            dict[str, JsonValue]: Target-bound empty FIFO and protected exclusions.
        """
        with self.lock:
            now = self.clock()
            return {
                'schema_version': 2, 'binding': self.binding,
                'scope': self.scope,
                'session_id': self.path.parent.name,
                'folder': str(self.folder), 'recursive': self.recursive,
                'allowed_paths': list(self.allowed_paths) if self.allowed_paths is not None else None,
                'initial': [source.path for source in initial or ()],
                'initial_sources': [asdict(source) for source in initial or ()],
                'initial_hashes': {},
                'initial_captured': initial is not None,
                'pending': [], 'items': [], 'next_sequence': 1,
                'frozen': initial is None, 'cutoff': 0.0, 'checkpoint': now,
                'capture_started_at': now, 'last_change_at': now,
                'last_change_scan_generation': 0,
                'last_scan_at': 0.0, 'scan_generation': 0,
                'error': '', 'last_failure': '', 'completed': False,
                'order_verified': True, 'retained_stop': False,
                'force_finished': False, 'force_finished_at': 0.0,
                'approved_upload': None, 'approval_history': [],
            }

    def initialize(self, initial: list[WatchSource] | None) -> None:
        """Persist a new session boundary before displaying capture as active.

        Args:
            initial (list[WatchSource] | None): Exact startup observations, or
                None while the background initial scan has not completed.

        Returns:
            None: Publishes a target-bound empty FIFO with protected exclusions.
        """
        with self.lock:
            self._publish(self._new_document(initial), require_absent=True)

    def restore(self, *, for_close: bool = False, read_only: bool = False) -> None:
        """Verify target, order and source containment before resuming a journal.

        Version-one queues retain their original boundary. Multiple pending
        paths have no recorded arrival order and therefore block for review.
        A zero cutoff stays open; checkpoint time is never invented as Finish.
        A verified capture can restore pending order from its FIFO items when
        the stored pending paths independently agree on membership. Before the
        first repair write, the owner saves the literal damaged bytes as a
        bounded diagnostic witness that carries no replay authority.

        Args:
            for_close (bool): Allow an empty v2 journal interrupted before the
                initial scan only so it can be closed under its original leases.
            read_only (bool): Inspect the verified queue without publishing
                normalization. The desktop bootstrap uses this to check owner
                compatibility before any operator command is admitted.
        Returns:
            None: Loads verified v2 records, repairing pending order when
                proved, or conservatively upgrades v1 data.

        Raises:
            ValueError: Binding, item identity, order or boundary is malformed.
            OSError: The original journal is unavailable.
        """
        with self.lock:
            row = self.read_journal(self.path)
            literal_baseline = copy.deepcopy(row)
            pending_order_repaired = False
            version = row.get('schema_version', 1)
            if type(version) is not int or version not in (1, 2):
                raise ValueError('Capture queue version is malformed.')
            stored_folder = row.get('folder')
            captured_folder = str(self.folder)
            # Windows accepts either separator spelling for the same lexical
            # boundary; do not normalize case, dot components or aliases.
            if os.name == 'nt' and isinstance(stored_folder, str):
                stored_folder = stored_folder.replace('/', '\\')
                captured_folder = captured_folder.replace('/', '\\')
            # v2 records the initial scan decision before any item is admitted.
            empty_startup = (
                for_close and version == 2 and row.get('initial_captured') is False
                and all(row.get(field) == [] for field in (
                    'initial', 'initial_sources', 'items', 'pending',
                ))
            )
            if (not isinstance(stored_folder, str)
                    or stored_folder != captured_folder
                    or row.get('recursive') is not self.recursive
                    or (row.get('initial_captured', True) is not True
                        and not empty_startup)):
                raise ValueError('Original capture boundary could not be verified.')
            if row.get('allowed_paths') != (
                    list(self.allowed_paths) if self.allowed_paths is not None else None):
                raise ValueError('Original explicit import selection changed.')
            if version == 1:
                pending = row.get('pending')
                initial = row.get('initial')
                if (not isinstance(pending, list) or not isinstance(initial, list)
                        or any(not isinstance(value, str) for value in pending + initial)):
                    raise ValueError('Legacy capture paths are malformed.')
                previous = copy.deepcopy(row)
                if previous.get('binding', self.binding) != self.binding:
                    raise ValueError('Legacy capture belongs to another target.')
                if previous.get('frozen') is True and not previous.get('cutoff'):
                    raise ValueError('Legacy frozen capture has no verified Finish boundary.')
                row = self._new_document([])
                row.update({
                    'initial': initial, 'initial_sources': [],
                    'frozen': bool(previous.get('cutoff')),
                    'cutoff': previous.get('cutoff', 0.0),
                    'order_verified': len(pending) <= 1,
                    'error': ('Legacy queue has no provable FIFO order; review required.'
                              if len(pending) > 1 else ''),
                })
                for value in initial:
                    try:
                        source = observe_watch_source(Path(value), self.clock())
                    except OSError:
                        source = WatchSource(value, '', 0, 0.0, 0.0,
                                             self.clock(), 'legacy_unknown')
                    row['initial_sources'].append(asdict(source))
                for sequence, value in enumerate(pending, start=1):
                    try:
                        source = observe_watch_source(Path(value), self.clock())
                    except OSError:
                        source = WatchSource(value, '', 0, self.clock(), 0.0,
                                             self.clock(), 'legacy_unknown')
                    row['items'].append(WatchQueueItem(
                        uuid.uuid4().hex, sequence, source,
                    ).record())
                row['next_sequence'] = len(pending) + 1
                row['pending'] = pending
            elif (row.get('schema_version') != 2 or row.get('binding') != self.binding
                  or row.get('scope', '') != self.scope
                  or row.get('session_id') != self.path.parent.name):
                raise ValueError('Capture belongs to another target or queue version.')
            row.setdefault('retained_stop', False)
            row.setdefault('force_finished', False)
            row.setdefault('force_finished_at', 0.0)
            row.setdefault('approved_upload', None)
            row.setdefault('approval_history', [])
            items = row.get('items')
            if not isinstance(items, list) or len(items) > WATCH_QUEUE_MAX_ITEMS:
                raise ValueError('Capture item collection is malformed.')
            identities: set[str] = set()
            previous_sequence = 0
            for raw in items:
                item = self._item(raw)
                if ((item.state == 'skipped') != (item.disposition == 'skipped_by_user')
                        or item.disposition == 'confirmed_by_receipt'
                        and item.state != 'acknowledged'):
                    raise ValueError('Capture disposition and terminal state disagree.')
                if (item.item_id in identities or item.sequence != previous_sequence + 1
                        or not self._allows_source(item.source.path)):
                    raise ValueError('Capture order or source containment is invalid.')
                identities.add(item.item_id)
                previous_sequence = item.sequence
                if item.state == 'dispatching':
                    raw['state'] = 'uncertain'
                    raw['reason'] = 'Interrupted upload has no durable acknowledgement.'
            cutoff = row.get('cutoff')
            if (type(cutoff) not in (float, int) or not math.isfinite(cutoff)
                    or cutoff < 0 or type(row.get('next_sequence')) is not int
                    or row['next_sequence'] != previous_sequence + 1
                    or not isinstance(row.get('initial'), list)
                    or any(not isinstance(value, str) or not self._allows_source(value)
                           for value in row['initial'])
                    or len(set(row['initial'])) != len(row['initial'])
                    or not isinstance(row.get('initial_sources'), list)
                    or type(row.get('frozen')) is not bool
                    or type(row.get('completed')) is not bool
                    or type(row.get('order_verified')) is not bool
                    or type(row.get('retained_stop')) is not bool
                    or type(row.get('force_finished')) is not bool
                    or type(row.get('force_finished_at')) not in (int, float)
                    or not math.isfinite(row['force_finished_at'])
                    or row['force_finished_at'] < 0
                    or row['force_finished'] != (row['force_finished_at'] > 0)
                    or row['force_finished'] and (cutoff <= 0 or row.get('frozen') is not True
                                                   or row.get('completed') is True)
                    or not isinstance(row.get('error'), str)
                    or not isinstance(row.get('last_failure'), str)
                    or not isinstance(row.get('initial_hashes'), dict)
                    or any(not isinstance(key, str) or not isinstance(value, str)
                           or re.fullmatch(r'[a-f0-9]{64}', value) is None
                           for key, value in row['initial_hashes'].items())):
                raise ValueError('Capture sequence or Finish boundary is invalid.')
            expected_pending = [raw['source']['path'] for raw in items
                                if raw['state'] not in ('acknowledged', 'skipped')]
            pending = row.get('pending')
            if pending != expected_pending:
                # Only reorder the derived capture list. A membership mismatch
                # can mean a missing accepted generation, so preserve the evidence.
                if (version != 2 or row['order_verified'] is not True
                        or self.allowed_paths is not None or not isinstance(pending, list)
                        or len(pending) != len(expected_pending)
                        or any(not isinstance(path, str) for path in pending)
                        or Counter(pending) != Counter(expected_pending)):
                    raise ValueError('Capture sequence or Finish boundary is invalid.')
                row['pending'] = expected_pending
                pending_order_repaired = True
            initial_sources = [self._source(value) for value in row['initial_sources']]
            if [source.path for source in initial_sources] != row['initial']:
                raise ValueError('Original capture exclusions do not match their sources.')
            intent = row.get('recovery_intent')
            if intent is not None:
                current_head = next((raw for raw in items
                                     if raw['state'] not in ('acknowledged', 'skipped')), None)
                common_intent_keys = {
                    'item_id', 'sequence', 'signature', 'disposition',
                }
                blocker_intent_keys = common_intent_keys | {
                    'session_id', 'head_sha256', 'blocker_marker',
                    'blocker_path', 'blocker_sha256', 'target_binding',
                    'scope', 'mode',
                }
                approval_intent_keys = common_intent_keys | {
                    'session_id', 'head_sha256', 'source_path', 'source_size',
                    'target_binding', 'scope', 'mode', 'approval_token', 'approved_at',
                    'prior_phase', 'prior_reason', 'prior_attempts',
                    'prior_http_status', 'prior_next_retry_at',
                }
                if (not isinstance(intent, dict)
                        or set(intent) not in (common_intent_keys, blocker_intent_keys,
                                               approval_intent_keys)
                        or intent.get('disposition') not in (
                            'confirmed_by_receipt', 'skipped_by_user',
                            'continue_after_prior_review', 'approved_photo_upload')
                        or type(intent.get('sequence')) is not int
                        or not isinstance(intent.get('item_id'), str)
                        or not isinstance(intent.get('signature'), str)):
                    raise ValueError('Recovery intent is malformed.')
                if (intent.get('disposition') == 'continue_after_prior_review'
                        and (set(intent) != blocker_intent_keys
                             or not all(isinstance(intent.get(key), str) and intent[key]
                                        for key in ('session_id', 'blocker_marker',
                                                    'blocker_path', 'blocker_sha256',
                                                    'target_binding', 'mode'))
                             or not isinstance(intent.get('scope'), str)
                             or intent.get('mode') not in ('legacy', 'linked')
                             or not isinstance(intent.get('head_sha256'), str))):
                    raise ValueError('Prior-review intent is malformed.')
                if (intent.get('disposition') == 'approved_photo_upload'
                        and (set(intent) != approval_intent_keys
                             or not all(isinstance(intent.get(key), str) and intent[key]
                                        for key in ('session_id', 'head_sha256',
                                                    'source_path', 'target_binding',
                                                    'mode', 'approval_token'))
                             or not isinstance(intent.get('scope'), str)
                             or intent.get('mode') not in ('legacy', 'linked')
                             or type(intent.get('source_size')) is not int
                             or intent['source_size'] < 0
                             or type(intent.get('approved_at')) not in (int, float)
                             or not math.isfinite(intent['approved_at'])
                             or intent['approved_at'] <= 0
                             or current_head is None
                             or not isinstance(intent.get('prior_phase'), str)
                             or not isinstance(intent.get('prior_reason'), str)
                             or type(intent.get('prior_attempts')) is not int
                             or intent['prior_attempts'] < 0
                             or (intent.get('prior_http_status') is not None
                                 and (type(intent['prior_http_status']) is not int
                                      or not 100 <= intent['prior_http_status'] <= 599))
                             or type(intent.get('prior_next_retry_at')) not in (int, float)
                             or not math.isfinite(intent['prior_next_retry_at'])
                             or intent['prior_next_retry_at'] < 0
                             or re.fullmatch(r'[a-f0-9]{32}', intent['approval_token']) is None
                             or re.fullmatch(r'[a-f0-9]{64}', intent['signature']) is None
                             or re.fullmatch(r'[a-f0-9]{64}', intent['head_sha256']) is None
                             or intent['session_id'] != row.get('session_id')
                             or intent['source_path'] != current_head['source']['path']
                             or intent['source_size'] != current_head['source']['size']
                             or intent['head_sha256'] != current_head['sha256']
                             or intent['target_binding'] != row.get('binding')
                             or intent['scope'] != row.get('scope', '')
                             or intent['signature'] != current_head['source']['signature']
                             or current_head['state'] != 'uncertain')):
                    raise ValueError('Approved photo intent is malformed.')
                if (current_head is None or (intent['item_id'], intent['sequence'],
                                             intent['signature']) != (
                        current_head['item_id'], current_head['sequence'],
                        current_head['source']['signature'])):
                    raise ValueError('Recovery intent does not identify the current head.')
            approval = row.get('approved_upload')
            current_raw = next((raw for raw in items
                                if raw['state'] not in ('acknowledged', 'skipped')), None)
            if (approval is not None and (
                    not self._valid_approval_entry(approval)
                    or approval.get('outcome') != 'approved'
                    or approval.get('binding') != self.binding
                    or approval.get('scope') != self.scope
                    or approval.get('session_id') != row.get('session_id')
                    or current_raw is None
                    or current_raw['state'] in ('uncertain', 'dispatching')
                    or (approval.get('item_id'), approval.get('sequence'),
                        approval.get('source_path'), approval.get('signature'),
                        approval.get('size'), approval.get('sha256')) != (
                        current_raw['item_id'], current_raw['sequence'],
                        current_raw['source']['path'], current_raw['source']['signature'],
                        current_raw['source']['size'], current_raw['sha256']))):
                raise ValueError('Approved upload capability is malformed.')
            history = row.get('approval_history')
            if (not isinstance(history, list)
                    or any(not self._valid_approval_entry(entry) for entry in history)):
                raise ValueError('Approved upload history is malformed.')
            if (len({entry['token'] for entry in history}) != len(history)):
                raise ValueError('Approved upload history repeats a capability token.')
            if any(entry['binding'] != self.binding
                   or entry['scope'] != self.scope
                   or entry['session_id'] != row.get('session_id')
                   for entry in history):
                raise ValueError('Approved upload history belongs to another queue context.')
            if approval is not None and not any(entry == approval for entry in history):
                raise ValueError('Approved upload is missing its durable history.')
            # An uncaptured startup remains frozen without a Finish cutoff.
            expected_frozen = bool(cutoff) or empty_startup
            if (any(key not in row['initial'] for key in row['initial_hashes'])
                    or row['frozen'] != expected_frozen
                    or any(type(row.get(key)) not in (int, float)
                           or not math.isfinite(row[key]) or row[key] < 0
                           for key in ('capture_started_at', 'checkpoint',
                                       'last_change_at', 'last_scan_at'))
                    or any(type(row.get(key)) is not int or row[key] < 0
                           for key in ('scan_generation', 'last_change_scan_generation'))):
                raise ValueError('Capture boundary or reconciliation evidence is malformed.')
            if (row['completed'] and (row['force_finished'] or row['pending']
                                      or not cutoff or not row['frozen']
                                      or row['retained_stop']
                                      or row['order_verified'] is not True)):
                raise ValueError('Completed capture lacks its final queue barrier.')
            scan_generation = int(row.get('scan_generation', 0))
            last_scan_at = float(row.get('last_scan_at', 0.0))
            self._repair_witness_pending = pending_order_repaired
            if read_only:
                row_size = len(encode_json_payload(row).encode('utf-8'))
                self.data = row
                self._disk_baseline = literal_baseline
                self._committed_projection = copy.deepcopy(row)
                self._capacity_warning = (
                    row_size >= WATCH_QUEUE_WARNING_BYTES
                    or len(row.get('items', [])) >= WATCH_QUEUE_WARNING_ITEMS
                )
            else:
                self._publish(row, expected_baseline=literal_baseline)
            self.scan_generation = scan_generation
            self.last_scan_at = last_scan_at

    def _allows_source(self, value: str) -> bool:
        """Verify lexical containment without following mutable filesystem redirects.

        Args:
            value (str): Absolute journal or discovery source path.

        Returns:
            bool: True for the exact accepted selection or original folder depth.
        """
        path = Path(value)
        if not path.is_absolute() or '..' in path.parts:
            return False
        if self.allowed_paths is not None:
            return value in self.allowed_paths
        return (path.is_relative_to(self.folder) and path != self.folder
                and (self.recursive or path.parent == self.folder))

    def _source(self, raw: JsonValue) -> WatchSource:
        """Validate source identity and clocks without opening or hydrating the path.

        Args:
            raw (JsonValue): Source object with path, signature, identity, size
                and capture/birth/first-observed/existence clock evidence.

        Returns:
            WatchSource: Typed ordinary source descriptor with finite timestamps.

        Raises:
            ValueError: A source field is missing, malformed or outside its contract.
        """
        try:
            if not isinstance(raw, dict):
                raise ValueError('Capture source is not an object.')
            source_row = dict(raw)
            source_row.setdefault('modified_ns', 0)
            source = WatchSource(**source_row)
            if (not isinstance(source.path, str) or not Path(source.path).is_absolute()
                    or '..' in Path(source.path).parts
                    or type(source.size) is not int or source.size < 0
                    or type(source.modified_ns) is not int or source.modified_ns < 0
                    or source.clock not in ('birth', 'first_seen', 'steam_filename_local',
                                            'legacy_unknown', 'accepted_import_order')
                    or any(not isinstance(value, str) or value
                           and re.fullmatch(r'[a-f0-9]{64}', value) is None
                           for value in (source.signature, source.identity))
                    or any(type(value) not in (int, float) or not math.isfinite(value)
                           for value in (source.captured_at, source.born_at,
                                         source.first_seen, source.existence_at))):
                raise ValueError('Capture source identity or clocks are invalid.')
            return source
        except TypeError as error:
            raise ValueError('Capture source fields are malformed.') from error

    def _item(self, raw: JsonValue) -> WatchQueueItem:
        """Validate and decode one stored source generation without opening it.

        Args:
            raw (JsonValue): Item object with ID, sequence, source, state and retry fields.

        Returns:
            WatchQueueItem: Typed record with a concrete source observation.

        Raises:
            ValueError: Item fields are malformed or outside the state contract.
        """
        try:
            if not isinstance(raw, dict) or not isinstance(raw.get('source'), dict):
                raise ValueError('Capture source record is malformed.')
            item = WatchQueueItem(**{**raw, 'source': self._source(raw['source'])})
            if (re.fullmatch(r'[a-f0-9]{32}', item.item_id) is None
                    or type(item.sequence) is not int or item.sequence < 1
                    or item.state not in WATCH_QUEUE_STATES
                    or not isinstance(item.source.path, str)
                    or not isinstance(item.source.signature, str)
                    or type(item.source.size) is not int or item.source.size < 0
                    or not isinstance(item.sha256, str)
                    or (item.sha256 and re.fullmatch(r'[a-f0-9]{64}', item.sha256) is None)
                    or type(item.attempts) is not int or item.attempts < 0
                    or type(item.next_retry_at) not in (int, float)
                    or not math.isfinite(item.next_retry_at)
                    or item.next_retry_at < 0
                    or type(item.last_source_change) not in (int, float)
                    or not math.isfinite(item.last_source_change)
                    or item.last_source_change < 0
                    or type(item.disposition_at) not in (int, float)
                    or not math.isfinite(item.disposition_at)
                    or item.disposition_at < 0
                    or type(item.inventory_ready) is not bool
            or item.disposition not in ('', 'uploaded', 'duplicate',
                                        'confirmed_by_receipt', 'skipped_by_user')
                    or not isinstance(item.reason, str) or not isinstance(item.phase, str)
                    or type(item.photo_operation_gallery_id) is not int
                    or item.photo_operation_gallery_id < 0
                    or type(item.photo_operation_reserved) is not bool
                    or (item.photo_operation_gallery_id == 0 and (
                        item.photo_operation_reserved or item.photo_operation_thumbnails is not None))
                    or (item.photo_operation_gallery_id > 0 and (
                        type(item.photo_operation_thumbnails) is not bool or not item.sha256 or item.source.size <= 0))
                    or (item.http_status is not None and (
                        type(item.http_status) is not int or not 100 <= item.http_status <= 599))
                    or any(type(value) not in (int, float) or not math.isfinite(value)
                           for value in (item.source.captured_at, item.source.born_at,
                                         item.source.first_seen))):
                raise ValueError('Capture item state is invalid.')
            return item
        except (TypeError, KeyError) as error:
            raise ValueError('Capture item record is malformed.') from error

    def items(self) -> list[WatchQueueItem]:
        """Return ordered immutable records for safe producer/consumer snapshots.

        Returns:
            list[WatchQueueItem]: All accepted source generations in sequence order.
        """
        with self.lock:
            return [self._item(raw) for raw in self.data.get('items', [])]

    @property
    def force_finished(self) -> bool:
        """Report whether this durable session is permanently force-finished.

        Returns:
            bool: True when this session must never admit or replay work again.
        """
        with self.lock:
            return self.data.get('force_finished') is True

    @property
    def force_finished_at(self) -> float:
        """Return the captured explicit force-finish timestamp.

        Returns:
            float: First force-finish time in Unix seconds, or zero when unset.
        """
        with self.lock:
            return float(self.data.get('force_finished_at', 0.0))

    def capture_initial(
        self, initial: list[WatchSource], hashes: dict[str, str] | None = None,
    ) -> None:
        """Complete startup exclusions while preserving a concurrent Finish intent.

        Args:
            initial (list[WatchSource]): Complete background startup scan observations.
            hashes (dict[str, str] | None): Stable original path/SHA-256 exclusion
                evidence, or None when no historical bytes could be verified.

        Returns:
            None: Activates only this original boundary without resetting queue data.
        """
        with self.lock:
            if self.data.get('force_finished') is True:
                raise ValueError('Force-finished capture cannot add an initial boundary.')
            if self.data.get('initial_captured') is True:
                return
            row = copy.deepcopy(self.data)
            row.update(
                initial=[source.path for source in initial],
                initial_sources=[asdict(source) for source in initial],
                initial_hashes=hashes or {},
                initial_captured=True, frozen=bool(row['cutoff']),
                capture_started_at=self.clock(),
            )
            self._publish(row)

    def record_error(self, reason: str) -> None:
        """Retain a producer/persistence diagnosis without claiming new acceptance.

        Args:
            reason (str): Safe fixed error, or empty after a successful local scan.

        Returns:
            None: Updates current error while retaining the last historical failure.
        """
        with self.lock:
            if self.data.get('force_finished') is True:
                return
            if self.data.get('error') == reason:
                return
            row = copy.deepcopy(self.data)
            row['error'] = reason
            if reason:
                row['last_failure'] = f'{self.clock():.3f} phase=discovery {reason}'
            self._publish(row)

    def remember_initial_hash(self, source: WatchSource, digest: str) -> None:
        """Retain historical byte evidence without creating an accepted queue item.

        Args:
            source (WatchSource): Unchanged original startup exclusion observation.
            digest (str): SHA-256 read from that exact unchanged generation.

        Returns:
            None: Records only a still-matching original source fingerprint.
        """
        with self.lock:
            if self.data.get('force_finished') is True:
                return
            matching = any(value['path'] == source.path
                           and value['signature'] == source.signature
                           for value in self.data.get('initial_sources', []))
            if not matching or self.data.get('completed') is True:
                return
            row = copy.deepcopy(self.data)
            row['initial_hashes'][source.path] = digest
            self._publish(row)

    def head(self) -> WatchQueueItem | None:
        """Select the oldest unresolved generation without admitting later work.

        Returns:
            WatchQueueItem | None: First unresolved item, or None for an empty FIFO.
        """
        return next((item for item in self.items()
                     if item.state not in ('acknowledged', 'skipped')),
                    None)

    def record_recovery_disposition(
        self, item: WatchQueueItem, disposition: str,
    ) -> WatchQueueItem:
        """Record an explicit head-only receipt confirmation or user skip.

        Args:
            item (WatchQueueItem): Exact immutable head snapshot being reviewed.
            disposition (str): ``confirmed_by_receipt`` or ``skipped_by_user``.

        Returns:
            WatchQueueItem: Readback-verified terminal review record.

        Raises:
            ValueError: The head changed or disposition is unsupported.
            OSError: Durable publication could not be confirmed.
        """
        if disposition not in ('confirmed_by_receipt', 'skipped_by_user'):
            raise ValueError('Unsupported recovery disposition.')
        with self.lock:
            if self.data.get('force_finished') is True:
                raise ValueError('Force-finished queue cannot record a review disposition.')
            current = self.head()
            if current is None or (current.item_id, current.sequence,
                                   current.source.signature) != (
                    item.item_id, item.sequence, item.source.signature):
                raise ValueError('Recovery snapshot is stale.')
            return self.update(
                current, state='acknowledged' if disposition == 'confirmed_by_receipt'
                else 'skipped', disposition=disposition,
                reason='Confirmed from existing durable receipt.'
                if disposition == 'confirmed_by_receipt' else 'Skipped by user.',
                phase='manual_recovery', next_retry_at=0.0,
            )

    @staticmethod
    def _valid_approval_entry(value: JsonValue) -> bool:
        """Validate one retained one-time upload approval or its outcome.

        Args:
            value (JsonValue): Persisted approval history object.

        Returns:
            bool: True for the exact bounded primitive record shape.
        """
        keys = {'token', 'item_id', 'sequence', 'signature', 'size', 'sha256',
                'source_path', 'session_id', 'binding', 'scope', 'mode',
                'approved_at', 'outcome', 'prior_phase', 'prior_reason',
                'prior_attempts', 'prior_http_status', 'prior_next_retry_at'}
        return bool(
            isinstance(value, dict) and set(value) == keys
            and all(isinstance(value.get(key), str) and value[key]
                    for key in ('token', 'item_id', 'signature', 'sha256',
                                'source_path', 'session_id', 'binding', 'mode', 'outcome'))
            and type(value.get('sequence')) is int and value['sequence'] > 0
            and type(value.get('size')) is int and value['size'] >= 0
            and type(value.get('approved_at')) in (float, int)
            and math.isfinite(value['approved_at']) and value['approved_at'] > 0
            and value.get('outcome') in ('approved', 'dispatched', 'resolved')
            and isinstance(value.get('scope'), str)
            and value.get('mode') in ('legacy', 'linked')
            and isinstance(value.get('prior_phase'), str)
            and isinstance(value.get('prior_reason'), str)
            and type(value.get('prior_attempts')) is int
            and value['prior_attempts'] >= 0
            and (value.get('prior_http_status') is None
                 or type(value['prior_http_status']) is int
                 and 100 <= value['prior_http_status'] <= 599)
            and type(value.get('prior_next_retry_at')) in (float, int)
            and math.isfinite(value['prior_next_retry_at'])
            and value['prior_next_retry_at'] >= 0
            and re.fullmatch(r'[a-f0-9]{32}', value['token']) is not None
            and re.fullmatch(r'[a-f0-9]{64}', value['signature']) is not None
            and re.fullmatch(r'[a-f0-9]{64}', value['sha256']) is not None
        )

    def _valid_approval(self, value: JsonValue) -> bool:
        """Validate the pending capability against this session's target.

        Args:
            value (JsonValue): Pending approval capability.

        Returns:
            bool: True only when every immutable session and source field matches.
        """
        if not self._valid_approval_entry(value) or not isinstance(value, dict):
            return False
        current = self.head()
        return bool(
            value.get('outcome') == 'approved'
            and value.get('binding') == self.binding
            and value.get('scope') == self.scope
            and value.get('session_id') == self.data.get('session_id')
            and current is not None
            and current.state not in ('uncertain', 'dispatching',
                                      'acknowledged', 'skipped')
            and (value.get('item_id'), value.get('sequence'), value.get('source_path'),
                 value.get('signature'), value.get('size'), value.get('sha256')) == (
                current.item_id, current.sequence, current.source.path,
                current.source.signature, current.source.size, current.sha256)
        )

    def approve_photo_upload(self, item: WatchQueueItem,
                             approval: dict[str, JsonValue]) -> WatchQueueItem:
        """Publish a one-time approval for this exact unresolved FIFO head.

        Args:
            item (WatchQueueItem): Exact uncertain head approved by the user.
            approval (dict[str, JsonValue]): Fully bound durable approval record.

        Returns:
            WatchQueueItem: Same item and sequence released to normal preparation.

        Raises:
            ValueError: Head, capability, target or queue state changed.
            OSError: Durable approval publication failed.
        """
        with self.lock:
            current = self.head()
            if (current is None or current.state != 'uncertain'
                    or current.item_id != item.item_id
                    or current.source.signature != item.source.signature
                    or self.data.get('force_finished') is True
                    or self.data.get('recovery_intent') is None
                    or not self._valid_approval_entry(approval)
                    or approval.get('outcome') != 'approved'
                    or approval.get('binding') != self.binding
                    or approval.get('scope') != self.scope
                    or approval.get('session_id') != self.data.get('session_id')
                    or (approval.get('item_id'), approval.get('sequence'),
                        approval.get('source_path'), approval.get('signature'),
                        approval.get('size'), approval.get('sha256')) != (
                        current.item_id, current.sequence, current.source.path,
                        current.source.signature, current.source.size, current.sha256)
                    or (approval.get('prior_phase'), approval.get('prior_reason'),
                        approval.get('prior_attempts'), approval.get('prior_http_status'),
                        approval.get('prior_next_retry_at')) != (
                        current.phase, current.reason, current.attempts,
                        current.http_status, current.next_retry_at)):
                raise ValueError('Photo approval no longer matches the exact FIFO head.')
            row = copy.deepcopy(self.data)
            if row.get('approved_upload') is not None:
                raise ValueError('Another approved upload is already pending.')
            row['approval_history'].append(dict(approval))
            row['approved_upload'] = dict(approval)
            row.pop('recovery_intent', None)
            row['retained_stop'] = False
            updated = replace(current, state='preparing', phase='manual_approval',
                              inventory_ready=False, next_retry_at=0.0, reason='')
            row['items'] = [updated.record() if raw['item_id'] == item.item_id else raw
                            for raw in row['items']]
            row['pending'] = [raw['source']['path'] for raw in row['items']
                              if raw['state'] not in ('acknowledged', 'skipped')]
            row['checkpoint'] = row['last_change_at'] = self.clock()
            self._publish(row)
            return updated

    def approved_upload_matches(self, item: WatchQueueItem, mode: str | None = None) -> bool:
        """Check a pending approval against the exact current source generation.

        Args:
            item (WatchQueueItem): Candidate queue item after source revalidation.
            mode (str | None): Current worker mode, when available for revalidation.

        Returns:
            bool: True only while its one-time approval remains unconsumed.
        """
        with self.lock:
            approval = self.data.get('approved_upload')
            return bool(self._valid_approval(approval)
                        and isinstance(approval, dict)
                        and approval.get('item_id') == item.item_id
                        and approval.get('sequence') == item.sequence
                        and approval.get('sha256') == item.sha256
                        and approval.get('source_path') == item.source.path
                        and approval.get('signature') == item.source.signature
                        and (mode is None or approval.get('mode') == mode))

    def begin_approved_upload_dispatch(
        self, item: WatchQueueItem, mode: str,
    ) -> dict[str, JsonValue]:
        """Consume the exact approval atomically with the write-ahead dispatch.

        Args:
            item (WatchQueueItem): Prepared current head whose approval is consumed.
            mode (str): Current worker mode rechecked at the dispatch boundary.

        Returns:
            dict[str, JsonValue]: Consumed capability retained for the live call only.

        Raises:
            ValueError: Capability or FIFO head changed before dispatch.
            OSError: Durable write-ahead publication failed.
        """
        with self.lock:
            if (self.data.get('force_finished') is True
                    or self.data.get('retained_stop') is True):
                raise ValueError('Stopped capture cannot dispatch an approved photo.')
            if not self.approved_upload_matches(item, mode):
                raise ValueError('Explicit photo approval is unavailable or stale.')
            approval = copy.deepcopy(self.data['approved_upload'])
            current = self.head()
            if current is None:
                raise ValueError('Approved FIFO head disappeared.')
            updated = replace(current, state='dispatching', phase='upload', reason='')
            row = copy.deepcopy(self.data)
            row['items'] = [updated.record() if raw['item_id'] == item.item_id else raw
                            for raw in row['items']]
            row['approved_upload'] = None
            for entry in reversed(row['approval_history']):
                if entry['token'] == approval['token']:
                    entry['outcome'] = 'dispatched'
                    break
            row['checkpoint'] = row['last_change_at'] = self.clock()
            row['last_change_scan_generation'] = self.scan_generation
            self._publish(row)
            return approval

    def reconcile(
        self, observations: list[WatchSource], *, scan_complete: bool = True,
    ) -> int:
        """Durably append candidates without mistaking a partial scan for absence.

        Args:
            observations (list[WatchSource]): Safe observed candidates; each
                source carries identity and an explicit chronological clock.
            scan_complete (bool): Whether the scan covered every in-scope subtree.
                False admits exact candidates but withholds freshness evidence.

        Returns:
            int: Newly appended generations; partial candidates receive durable
                admission order, while only complete scans advance freshness.

        Raises:
            OSError: Publication fails; no new acceptance is reported.
            QueueAdmissionCapacityError: Item or byte admission capacity prevents
                a new source generation from entering the FIFO.
            ValueError: Journal ownership or source admission cannot be verified.
        """
        with self.lock:
            self.reconciliation_deferred = False
            row = copy.deepcopy(self.data)
            if row.get('force_finished') is True:
                return 0
            if row.get('recovery_intent') is not None:
                if self.recovery_decision_active.is_set():
                    # An in-process decision owns this verified intent. Preserve
                    # observations for its next scan without reporting journal
                    # corruption or freshness from this skipped admission.
                    self.reconciliation_deferred = True
                    return 0
                raise ValueError('An interrupted recovery decision must be repaired first.')
            if row.get('completed') is True:
                return 0
            if row.get('retained_stop') is True:
                return 0
            cutoff = float(row['cutoff'])
            initial = {value['path']: value['signature']
                       for value in row.get('initial_sources', [])}
            legacy_initial = set(row['initial']) - set(initial)
            latest = {raw['source']['path']: raw for raw in row['items']}
            added, changed = 0, False
            accepted_order = ({path: index for index, path in enumerate(self.allowed_paths)}
                              if self.allowed_paths is not None else {})
            for source in sorted(observations, key=lambda value: (
                    accepted_order.get(value.path, value.captured_at),
                    os.path.normcase(value.path), value.signature)):
                if not self._allows_source(source.path):
                    raise ValueError('Observed source escaped its accepted selection.')
                if (source.path in legacy_initial
                        or initial.get(source.path) == source.signature):
                    continue
                old = latest.get(source.path)
                if old is not None and old['source']['signature'] == source.signature:
                    continue
                if cutoff and source.born_at > cutoff:
                    # A cloud restore can replace birth time. A recognized
                    # capture clock within this exact interval is positive
                    # eligibility evidence; arbitrary old paths are not.
                    accepted_writer = (old is not None
                                       and old['state'] not in ('acknowledged', 'uncertain')
                                       and bool(source.identity)
                                       and old['source'].get('identity') == source.identity)
                    # POSIX ctime is not birth time or an ordering clock. An
                    # unchanged pre-cutoff metadata-change time can only prove
                    # that the file already existed before the cutoff.
                    existed_before = (source.born_at == source.first_seen
                                      and 0 < source.existence_at <= cutoff)
                    if not (accepted_writer or existed_before
                            or source.clock == 'steam_filename_local'
                            and float(row['capture_started_at']) <= source.captured_at <= cutoff):
                        continue
                pending_approval = row.get('approved_upload')
                approved_generation = (old is not None
                                       and isinstance(pending_approval, dict)
                                       and pending_approval.get('item_id') == old['item_id'])
                if (old is not None and not old.get('photo_operation_gallery_id') and old['state'] not in (
                        'skipped',
                        'acknowledged', 'dispatching', 'uncertain')):
                    if approved_generation:
                        # A changed path generation is appended behind the
                        # explicitly approved bytes; it cannot inherit approval.
                        if len(row['items']) >= WATCH_QUEUE_MAX_ITEMS:
                            raise QueueAdmissionCapacityError(
                                'Capture queue item capacity reached; '
                                'unaccepted sources retained.'
                            )
                        raw = WatchQueueItem(
                            uuid.uuid4().hex, row['next_sequence'], source,
                        ).record()
                        row['items'].append(raw)
                        latest[source.path] = raw
                        row['next_sequence'] += 1
                        added += 1
                        continue
                    old['source'] = asdict(replace(
                        source, first_seen=old['source']['first_seen'],
                    ))
                    old['sha256'] = ''
                    old['last_source_change'] = self.clock()
                    old['inventory_ready'] = False
                    if old['state'] not in ('blocked', 'auth_required', 'retry_wait'):
                        old['state'] = 'observed'
                    changed = True
                    continue
                if len(row['items']) >= WATCH_QUEUE_MAX_ITEMS:
                    raise QueueAdmissionCapacityError(
                        'Capture queue item capacity reached; '
                        'unaccepted sources retained.'
                    )
                raw = WatchQueueItem(
                    uuid.uuid4().hex, row['next_sequence'], source,
                ).record()
                row['items'].append(raw)
                latest[source.path] = raw
                row['next_sequence'] += 1
                added += 1
            now = self.clock()
            next_scan_generation = self.scan_generation + int(scan_complete)
            if not added and not changed:
                # Heartbeat observations need no full-file fsync every second.
                # Admission, transitions and the final barrier remain durable.
                if scan_complete:
                    self.last_scan_at = now
                    self.scan_generation = next_scan_generation
                return 0
            row['pending'] = [raw['source']['path'] for raw in row['items']
                              if raw['state'] not in ('acknowledged', 'skipped')]
            row.pop('recovery_intent', None)
            # A partial scan may persist candidates, but it must also persist
            # the last proven complete scan pair rather than an older disk row.
            row['last_scan_at'] = self.last_scan_at
            row['scan_generation'] = self.scan_generation
            if scan_complete:
                row['last_scan_at'] = now
                row['scan_generation'] = next_scan_generation
            row['checkpoint'] = now
            if added or changed:
                row['last_change_at'] = now
                row['last_change_scan_generation'] = (
                    next_scan_generation if scan_complete else self.scan_generation
                )
            if (added and len(encode_json_payload(row).encode('utf-8'))
                    > WATCH_QUEUE_MAX_BYTES - WATCH_QUEUE_ACK_RESERVE_BYTES):
                raise QueueAdmissionCapacityError(
                    'Capture journal admission reserve reached; new sources retained.'
                )
            self._publish(row)
            if scan_complete:
                self.last_scan_at = now
                self.scan_generation = next_scan_generation
            return added

    def update(self, item: WatchQueueItem, **changes: JsonValue) -> WatchQueueItem:
        """Persist one head-owned transition while preserving immutable ordering.

        Args:
            item (WatchQueueItem): Previously selected head identity.
            **changes (JsonValue): State, sha256, retry, phase, status or inventory fields.

        Returns:
            WatchQueueItem: Published current record for this same sequence.

        Raises:
            ValueError: The item is not the current head or immutable fields change.
            OSError: Durable publication fails.
        """
        allowed = {'state', 'sha256', 'attempts', 'next_retry_at', 'reason',
                   'phase', 'http_status', 'inventory_ready', 'disposition',
                   'photo_operation_gallery_id', 'photo_operation_thumbnails', 'photo_operation_reserved'}
        with self.lock:
            current = self.head()
            if (current is None or current.item_id != item.item_id
                    or current.source.signature != item.source.signature
                    or set(changes) - allowed):
                raise ValueError('Only the current FIFO head may advance.')
            updated = replace(current, **changes)
            if current.photo_operation_gallery_id and (
                updated.photo_operation_gallery_id != current.photo_operation_gallery_id
                or updated.photo_operation_thumbnails is not current.photo_operation_thumbnails
                or updated.sha256 != current.sha256
                or (current.photo_operation_reserved and not updated.photo_operation_reserved)
            ):
                raise ValueError('The selected photo upload operation cannot change.')
            if (not current.photo_operation_gallery_id and updated.photo_operation_gallery_id
                    and (current.state != 'preparing' or current.disposition or updated.photo_operation_reserved)):
                raise ValueError('Photo operation selection requires an admitted pre-dispatch head.')
            if self.data.get('force_finished') is True:
                live_success = (
                    current.state == 'dispatching'
                    and updated.state == 'acknowledged'
                    and updated.disposition == 'uploaded'
                )
                if not live_success:
                    raise ValueError('Force-finished queue cannot advance this item.')
            if (updated.state == 'acknowledged'
                    or updated.disposition in ('confirmed_by_receipt', 'skipped_by_user')):
                updated = replace(updated, disposition_at=self.clock())
            self._item(updated.record())
            row = copy.deepcopy(self.data)
            row['items'] = [updated.record() if raw['item_id'] == item.item_id else raw
                            for raw in row['items']]
            approval = row.get('approved_upload')
            if (updated.state in ('acknowledged', 'skipped')
                    and isinstance(approval, dict)
                    and approval.get('item_id') == item.item_id):
                row['approved_upload'] = None
                for entry in reversed(row['approval_history']):
                    if entry['token'] == approval['token']:
                        entry['outcome'] = 'resolved'
                        break
            if updated.disposition in ('confirmed_by_receipt', 'skipped_by_user'):
                row.pop('recovery_intent', None)
            row['pending'] = [raw['source']['path'] for raw in row['items']
                              if raw['state'] not in ('acknowledged', 'skipped')]
            row['checkpoint'] = row['last_change_at'] = self.clock()
            row['last_change_scan_generation'] = self.scan_generation
            row['scan_generation'] = self.scan_generation
            if updated.reason:
                row['last_failure'] = (
                    f'{self.clock():.3f} item={updated.item_id} seq={updated.sequence} '
                    f'phase={updated.phase} http={updated.http_status} {updated.reason}'
                )
            self._publish(row)
            return updated

    def defer(
        self, item: WatchQueueItem, reason: str, phase: str,
        status: int | None = None, retry_after: float | None = None,
        *, wall_anchor: float | None = None,
    ) -> WatchQueueItem:
        """Schedule another safe head attempt without limiting completion intent.

        Args:
            item (WatchQueueItem): Current unresolved FIFO head.
            reason (str): Fixed safe explanation without credentials or response text.
            phase (str): Local processing phase that could not complete.
            status (int | None): Observed HTTP status, if available.
            retry_after (float | None): Validated server delay in seconds, if available.
            wall_anchor (float | None): One pre-deferral wall-clock sample shared
                with the active monotonic deadline owner.

        Returns:
            WatchQueueItem: Persisted waiting head with its absolute retry deadline.
        """
        attempts = item.attempts + 1
        anchor = self.clock() if wall_anchor is None else wall_anchor
        if not math.isfinite(anchor):
            raise ValueError('Retry deadline anchor must be finite.')
        local_delay = min(
            WATCH_QUEUE_RETRY_SECONDS[1],
            WATCH_QUEUE_RETRY_SECONDS[0]
            * 2 ** min(attempts - 1, WATCH_QUEUE_RETRY_MAX_DOUBLINGS),
        )
        server_floor = (
            retry_after if retry_after is not None
            and math.isfinite(retry_after) and retry_after > 0 else 0.0
        )
        sample = self._retry_jitter_sample() if attempts > 1 else 0.0
        delay = bounded_retry_delay(
            local_delay, WATCH_QUEUE_RETRY_SECONDS[1], server_floor,
            repeated=attempts > 1, jitter_sample=sample,
        )
        return self.update(
            item, state='retry_wait', attempts=attempts,
            next_retry_at=anchor + delay, reason=reason,
            phase=phase, http_status=status,
        )

    def finish(self, cutoff: float) -> None:
        """Persist one explicit admission cutoff without cancelling an HTTP request.

        Args:
            cutoff (float): User action's Unix timestamp, in seconds.

        Returns:
            None: Preserves the first Finish intent through all retries and restarts.
        """
        with self.lock:
            if self.data.get('force_finished') is True:
                return
            if self.data.get('cutoff'):
                return
            row = copy.deepcopy(self.data)
            row.update(cutoff=cutoff, frozen=True, completed=False)
            row['last_change_at'] = cutoff
            row['last_change_scan_generation'] = self.scan_generation
            row['scan_generation'] = self.scan_generation
            self._publish(row)

    def stop_and_retain(self, cutoff: float) -> None:
        """Persist an explicit stop while retaining accepted queue work.

        Args:
            cutoff (float): Stop time in Unix seconds; an existing cutoff wins.

        Returns:
            None: Saves a durable stop flag without completion or abandonment.
        """
        if not math.isfinite(cutoff) or cutoff <= 0:
            raise ValueError('Stop cutoff must be a positive finite timestamp.')
        with self.lock:
            row = copy.deepcopy(self.data)
            if row.get('force_finished') is True:
                return
            if not row.get('cutoff'):
                row['cutoff'] = cutoff
                row['frozen'] = True
            row['retained_stop'] = True
            row['completed'] = False
            row['checkpoint'] = self.clock()
            self._publish(row)

    def resume_retained(self) -> None:
        """Clear only a retained-stop flag after an explicit resume decision.

        Returns:
            None: Preserves cutoff, session, accepted paths and their order.
        """
        with self.lock:
            if self.data.get('force_finished') is True:
                return
            if self.data.get('retained_stop') is not True:
                return
            row = copy.deepcopy(self.data)
            row['retained_stop'] = False
            row['checkpoint'] = self.clock()
            self._publish(row)

    def complete(self, stable_seconds: float) -> bool:
        """Seal an empty finished interval only after a fresh successful final scan.

        Args:
            stable_seconds (float): Minimum post-cutoff observation grace in seconds.

        Returns:
            bool: True after durable completion; False while more evidence is needed.
        """
        with self.lock:
            cutoff = float(self.data.get('cutoff', 0.0))
            scanned = self.last_scan_at
            if (not cutoff or self.data.get('force_finished') is True
                    or self.data.get('retained_stop') is True
                    or self.head() is not None
                    or self.data.get('order_verified') is not True
                    or scanned < cutoff + stable_seconds
                    or scanned < float(self.data['last_change_at'])
                    or self.scan_generation <= self.data.get('last_change_scan_generation', 0)):
                return False
            row = copy.deepcopy(self.data)
            row['completed'] = True
            row['last_scan_at'] = scanned
            row['scan_generation'] = self.scan_generation
            self._publish(row)
            return True

    def force_finish(self, cutoff: float) -> None:
        """Permanently close this session without changing item outcomes.

        Args:
            cutoff (float): Explicit action time in Unix seconds; an existing
                Finish cutoff remains the original capture-admission boundary.

        Returns:
            None: Persists terminal session intent while retaining queue evidence.

        Raises:
            ValueError: The explicit cutoff is invalid.
            OSError: Durable publication or readback fails.
        """
        if not math.isfinite(cutoff) or cutoff <= 0:
            raise ValueError('Force-finish cutoff must be a positive finite timestamp.')
        with self.lock:
            if self.data.get('force_finished') is True:
                return
            if self.data.get('completed') is True:
                # A real completion is already terminal evidence; preserve it.
                return
            row = copy.deepcopy(self.data)
            if not row.get('cutoff'):
                row['cutoff'] = cutoff
            row['frozen'] = True
            row['force_finished'] = True
            row['force_finished_at'] = cutoff
            row['completed'] = False
            row['checkpoint'] = self.clock()
            self._publish(row)
