# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Define uploader import and activity data models.
# Responsibilities:
#   - Represent local job state and activity records shared by uploader workflows.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/uploader/models.py
#
# Author:
#   Rudolf Klusal
#
# License:
#   MIT License (see LICENSE file in repository)
#
# Notes:
#   - Keep comments and docstrings intact when modifying this file.
"""
Data models used by the Windows uploader import and activity workflows.
"""

from dataclasses import asdict, dataclass, field
from pathlib import Path
import re
from typing import Dict, List, Optional, Union
import time
import uuid

# Decoded AI/JSON inputs may contain scalars, recursive lists or string-keyed
# dictionaries. Name that complete contract instead of using an opaque Any.
JsonValue = Union[
    str,
    int,
    float,
    bool,
    None,
    List["JsonValue"],
    Dict[str, "JsonValue"],
]

ITEM_ACTIVE_STATES = {
    "discovered",
    "validating",
    "staged",
    "hashing",
    "queued",
    "uploading",
}
ITEM_TERMINAL_STATES = {
    "confirmed",
    "skipped_duplicate",
    "skipped_unsupported",
    "failed_retryable",
    "failed_permanent",
    "cancelled",
}
ITEM_STATES = ITEM_ACTIVE_STATES | ITEM_TERMINAL_STATES
RECOVERABLE_ITEM_STATES = {
    "discovered",
    "validating",
    "staged",
    "hashing",
    "queued",
    "uploading",
    "failed_retryable",
    "cancelled",
}

# Persisted before a linked transfer so a lost response or crash cannot cause
# an automatic replay while database-only inventory cannot prove absence.
LINKED_UPLOAD_UNCERTAIN_REASON = (
    "Linked upload outcome may be uncertain; review the gallery before retrying."
)
# An unconfirmed legacy mutation is neither absence evidence nor a retry grant.
LEGACY_UPLOAD_UNCERTAIN_REASON = (
    "Upload outcome is unconfirmed; review the gallery before retrying."
)


@dataclass(frozen=True)
class PhotoUploadIdentity:
    """Identify a durable operation without carrying authentication material.

    Args:
        operation_id (str): Stable identifier already saved by the queue.
        gallery_id (int): Exact authorized gallery.
        sha256 (str): Lowercase SHA-256 of the accepted original.
        size (int): Length of that original in bytes.
    """

    operation_id: str
    gallery_id: int
    sha256: str
    size: int

    def __post_init__(self) -> None:
        """Check the input identity before it is sent to any server.

        Returns:
            None: Leaves the validated, immutable identity available for requests.
        Raises:
            ValueError: The caller supplied an invalid operation identity.
        """
        if (not isinstance(self.operation_id, str)
                or re.fullmatch(r'[a-f0-9]{32}', self.operation_id) is None
                or type(self.gallery_id) is not int or self.gallery_id <= 0
                or not isinstance(self.sha256, str)
                or re.fullmatch(r'[a-f0-9]{64}', self.sha256) is None
                or type(self.size) is not int or self.size <= 0):
            raise ValueError('Invalid photo upload identity.')

    def state_request(self, filename: str | None = None, create_thumbnails: bool = True) -> dict[str, JsonValue]:
        """Build a status request or an explicit pre-dispatch reservation.

        Args:
            filename (str | None): Original filename for reservation, or None
                to observe state without creating any authority.
            create_thumbnails (bool): Saved server derivative preference for reservation.
        Returns:
            dict[str, JsonValue]: Exact metadata request for this operation.
        """
        request: dict[str, JsonValue] = {
            'action': 'photo_operation_status' if filename is None else 'photo_operation_reserve',
            'gallery_id': self.gallery_id,
            'operation_id': self.operation_id,
        }
        if filename is not None:
            request.update(filename=filename, sha256=self.sha256, size=self.size, create_thumbnails=create_thumbnails)
        return request

    def observe(self, payload: dict[str, JsonValue]) -> tuple[str, int | None]:
        """Validate an operation response from the current authorized server.

        Args:
            payload (dict[str, JsonValue]): Decoded JSON state and optional receipt.
        Returns:
            tuple[str, int | None]: Unknown or pending without an image ID,
                or registered or confirmed with its exact durable image ID.
        Raises:
            ValueError: State, scope, operation or original evidence conflicts.
        """
        state = payload.get('state')
        expected = {'ok', 'state', 'operation_id', 'gallery_id'}
        if (payload.get('ok') is not True
                or type(payload.get('gallery_id')) is not int
                or payload['gallery_id'] != self.gallery_id
                or payload.get('operation_id') != self.operation_id):
            raise ValueError('Photo upload response does not match the saved operation.')
        if isinstance(state, str) and state in ('unknown', 'pending') and set(payload) == expected:
            return state, None
        receipt = payload.get('receipt')
        if (not isinstance(state, str) or state not in ('registered', 'confirmed')
                or set(payload) != expected | {'receipt'}
                or not isinstance(receipt, dict) or set(receipt) != {'image_id', 'sha256', 'size'}
                or type(image_id := receipt.get('image_id')) is not int or image_id <= 0
                or type(receipt.get('size')) is not int or receipt['size'] != self.size
                or receipt['sha256'] != self.sha256):
            raise ValueError('Photo upload receipt does not match the saved original.')
        return state, image_id


@dataclass
class ActivityEvent:
    """
    One durable human-readable activity event.

    Args:
        level (str): Event severity such as info, warning, error, or success.
        message (str): Human-readable activity description.
        operation (str): Logical subsystem, for example import, watcher, or ai.
        filename (str): Optional file name associated with the event.
        job_id (str): Optional manual-import job identifier.
        timestamp (float): Unix timestamp captured when the event was created.
        message_id (str): Optional source template for localizing the event.
        message_fields (dict[str, str]): Redacted values for named fields.
    """

    level: str
    message: str
    operation: str = "system"
    filename: str = ""
    job_id: str = ""
    timestamp: float = field(default_factory=time.time)
    message_id: str = ""
    message_fields: dict[str, str] = field(default_factory=dict)

    def to_dict(self) -> Dict[str, JsonValue]:
        """Encode the stable event and any optional display metadata.

        Returns:
            dict[str, JsonValue]: Source-language fields, timing and optional
                redacted string substitutions for a marked interface message.
        """
        data = asdict(self)
        if not self.message_id:
            data.pop("message_id")
            data.pop("message_fields")
        return data

    @classmethod
    def from_dict(cls, data: Dict[str, JsonValue]) -> "ActivityEvent":
        """Load old event rows and current optional presentation metadata.

        Args:
            data (dict[str, JsonValue]): Event message, classification, time,
                optional file or job and optional localization metadata.

        Returns:
            ActivityEvent: Stable diagnostic event with valid string fields.
        """
        message_id = data.get("message_id")
        fields = data.get("message_fields")
        return cls(
            level=str(data.get("level", "info") or "info"),
            message=str(data.get("message", "") or ""),
            operation=str(data.get("operation", "system") or "system"),
            filename=str(data.get("filename", "") or ""),
            job_id=str(data.get("job_id", "") or ""),
            timestamp=float(data.get("timestamp", time.time()) or time.time()),
            message_id=message_id if isinstance(message_id, str) else "",
            message_fields={
                key: value for key, value in fields.items() if isinstance(value, str)
            } if isinstance(fields, dict) else {},
        )


@dataclass
class ImportItem:
    """
    Durable state for one source item in a manual import job.

    Args:
        id (str): Stable item identifier.
        path (str): Local source or staged file path.
        source_label (str): Original local path or archive-relative entry name.
        size (int): Source size in bytes.
        sha256 (str): Content hash when known.
        state (str): Current item state.
        attempt_count (int): Number of upload attempts made.
        reason (str): Human-readable skip/failure detail.
        server_result (Dict[str, JsonValue]): Small server result object safe to
            persist locally.
        last_update (float): Unix timestamp of the last state transition.
        from_archive (bool): Whether the local path is temporary ZIP staging
            data.
        local_decode (str): local, server_only, failed, or unknown.
    """

    id: str
    path: str
    source_label: str
    size: int = 0
    sha256: str = ""
    state: str = "discovered"
    attempt_count: int = 0
    reason: str = ""
    server_result: Dict[str, JsonValue] = field(default_factory=dict)
    last_update: float = field(default_factory=time.time)
    from_archive: bool = False
    local_decode: str = "unknown"

    @classmethod
    def create(cls, path: Path, source_label: Optional[str] = None, from_archive: bool = False) -> "ImportItem":
        """Create an item with a stable identifier and current source size.

        Args:
            path (Path): Local source file selected for import.
            source_label (Optional[str]): Optional source description shown in
                the import history; an omitted or empty label uses the path text.
            from_archive (bool): Whether the source is extracted ZIP staging.
        Returns:
            ImportItem: New discovered item with a random ID and best-effort
                file size; a stat failure records zero bytes.
        """
        try:
            size = int(path.stat().st_size)
        except OSError:
            size = 0
        return cls(
            id=uuid.uuid4().hex,
            path=str(path),
            source_label=source_label or str(path),
            size=size,
            from_archive=from_archive,
        )

    def transition(self, state: str, reason: str = "") -> None:
        """
        Move the item to a valid state and refresh its timestamp.

        Args:
            state (str): New durable item state from the allowed ITEM_STATES
                set.
            reason (str): Optional human-readable skip/failure reason; empty
                clears the previous reason.

        Returns:
            None: Move the item to a valid state and refresh its timestamp.

        Raises:
            ValueError: Raised for unknown states.
        """
        if state not in ITEM_STATES:
            raise ValueError("Unknown import item state: " + state)
        self.state = state
        self.reason = reason
        self.last_update = time.time()

    def to_dict(self) -> Dict[str, JsonValue]:
        """Return the item as a JSON-compatible dictionary.

        Returns:
            Dict[str, JsonValue]: Serialized item fields, including its
                JSON-valued server result when present.
        """
        return asdict(self)

    @classmethod
    def from_dict(cls, data: Dict[str, JsonValue]) -> "ImportItem":
        """Build one item from persisted JSON data.

        Args:
            data (Dict[str, JsonValue]): Serialized item fields and optional
                server-result mapping.
        Returns:
            ImportItem: Reconstructed item with defaults for absent or invalid
                state labels.
        """
        state = str(data.get("state", "discovered") or "discovered")
        if state not in ITEM_STATES:
            state = "failed_retryable"
        return cls(
            id=str(data.get("id", "") or uuid.uuid4().hex),
            path=str(data.get("path", "") or ""),
            source_label=str(data.get("source_label", data.get("path", "")) or ""),
            size=max(0, int(data.get("size", 0) or 0)),
            sha256=str(data.get("sha256", "") or ""),
            state=state,
            attempt_count=max(0, int(data.get("attempt_count", 0) or 0)),
            reason=str(data.get("reason", "") or ""),
            server_result=data.get("server_result", {}) if isinstance(data.get("server_result", {}), dict) else {},
            last_update=float(data.get("last_update", time.time()) or time.time()),
            from_archive=bool(data.get("from_archive", False)),
            local_decode=str(data.get("local_decode", "unknown") or "unknown"),
        )


@dataclass
class ImportJob:
    """
    Durable manual-import job summary and item collection.

    Args:
        id (str): Stable job identifier.
        source_kind (str): files, folder, or zip.
        source_label (str): Human-readable source description.
        target_gallery_label (str): Target endpoint/gallery label without
            secrets.
        items (List[ImportItem]): Accepted item records.
        skipped (int): Number of unsupported/unsafe items rejected during
            preflight.
        bytes_total (int): Total accepted source bytes.
        bytes_sent (int): Confirmed source bytes completed or remotely
            confirmed.
        started_at (float): Unix timestamp for upload start.
        finished_at (float): Unix timestamp for terminal job completion.
        created_at (float): Unix timestamp for preflight creation.
        staging_dir (str): Optional ZIP staging directory owned by this job.
        source_zip (str): Optional original ZIP path.
        delete_source_zip_after_success (bool): Whether the original archive
            may be deleted after all accepted entries succeed.
        paused (bool): Whether the accepted Import was durably parked by Pause.
        pause_revision (int): Monotonic compare-and-set revision for pause changes.
        pause_client_thumbnails (bool | None): Client-thumbnail choice captured
            when the Import was durably paused, or None before its first pause.
        restart_state (str | None): Strict cold-recovery intent recorded only
            for a verified first run and its confirmed cancel/finish boundary.
            None denotes legacy or unqualified history.
        restart_client_thumbnails (bool | None): Initial accepted thumbnail
            choice for strict cold recovery, absent for legacy rows.
    """

    id: str
    source_kind: str
    source_label: str
    target_gallery_label: str
    items: List[ImportItem] = field(default_factory=list)
    skipped: int = 0
    bytes_total: int = 0
    bytes_sent: int = 0
    started_at: float = 0.0
    finished_at: float = 0.0
    created_at: float = field(default_factory=time.time)
    staging_dir: str = ""
    source_zip: str = ""
    delete_source_zip_after_success: bool = False
    paused: bool = False
    pause_revision: int = 0
    pause_client_thumbnails: bool | None = None
    restart_state: str | None = None
    restart_client_thumbnails: bool | None = None

    @classmethod
    def create(
        cls, source_kind: str, source_label: str, target_gallery_label: str,
    ) -> "ImportJob":
        """Create a new empty import job with a stable random identifier.

        Args:
            source_kind (str): Import source category, such as files, folder or
                zip.
            source_label (str): Human-readable source description.
            target_gallery_label (str): Non-secret target label for history.
        Returns:
            ImportJob: New job with no items and zeroed progress counters.
        """
        return cls(
            id=uuid.uuid4().hex,
            source_kind=source_kind,
            source_label=source_label,
            target_gallery_label=target_gallery_label,
        )

    def counts(self) -> Dict[str, int]:
        """Return aggregate counts derived from current item states.

        Returns:
            Dict[str, int]: Counts for discovered, accepted, uploaded, failed,
                cancelled, duplicates, active and skipped items.
        """
        result = {
            "discovered": len(self.items),
            "accepted": len(self.items),
            "uploaded": 0,
            "failed": 0,
            "cancelled": 0,
            "duplicates": 0,
            "active": 0,
            "skipped": self.skipped,
        }
        for item in self.items:
            if item.state == "confirmed":
                result["uploaded"] += 1
            elif item.state == "skipped_duplicate":
                result["duplicates"] += 1
            elif item.state in {"failed_retryable", "failed_permanent"}:
                result["failed"] += 1
            elif item.state == "cancelled":
                result["cancelled"] += 1
            elif item.state in ITEM_ACTIVE_STATES:
                result["active"] += 1
        return result

    def recoverable(self) -> bool:
        """Return whether the job contains resumable or retryable work.

        Returns:
            bool: Whether any item is in a state listed by
                ``RECOVERABLE_ITEM_STATES``, except a finished job with no such
                remaining item.
        """
        if self.finished_at and not any(item.state in RECOVERABLE_ITEM_STATES for item in self.items):
            return False
        return any(item.state in RECOVERABLE_ITEM_STATES for item in self.items)

    def has_dispatch_evidence(self) -> bool:
        """Distinguish a persisted preflight from work with possible upload history.

        Returns:
            bool: True when a timestamp, receipt, attempt, or item state means
                the job cannot be treated as an undispatched preview.
        """
        return bool(
            self.started_at or self.finished_at or self.bytes_sent or self.pause_revision
            or any(
                item.attempt_count or item.server_result
                or item.state not in (
                    'discovered', 'validating', 'staged', 'hashing', 'queued',
                    'skipped_duplicate', 'skipped_unsupported',
                )
                or 'uncertain' in item.reason.lower()
                or 'unconfirmed' in item.reason.lower()
                for item in self.items
            )
        )

    def to_dict(self) -> Dict[str, JsonValue]:
        """Return the job and its items as a JSON-compatible dictionary.

        Returns:
            Dict[str, JsonValue]: Serialized job fields with each item converted
                to its JSON-compatible mapping.
        """
        data = asdict(self)
        data["items"] = [item.to_dict() for item in self.items]
        return data

    @staticmethod
    def read_pause_state(data: Dict[str, JsonValue]) -> tuple[bool, int, bool | None]:
        """Decode the complete pause marker while allowing older Import rows.

        Args:
            data (Dict[str, JsonValue]): Serialized job fields. The optional
                pause fields contain a Boolean, a revision and a thumbnail choice.
        Returns:
            tuple[bool, int, bool | None]: Pause state, exact revision and saved
                thumbnail choice. Missing legacy evidence has revision zero.
        Raises:
            ValueError: A partial or contradictory pause marker needs review.
        """
        names = ('paused', 'pause_revision', 'pause_client_thumbnails')
        if all(name not in data for name in names):
            return False, 0, None
        if not all(name in data for name in names):
            raise ValueError('Import pause state requires manual review.')
        paused, revision, thumbnails = (data[name] for name in names)
        if (type(paused) is not bool or type(revision) is not int or revision < 0
                or paused != bool(revision % 2)
                or (revision == 0 and thumbnails is not None)
                or (revision > 0 and type(thumbnails) is not bool)):
            raise ValueError('Import pause state requires manual review.')
        return paused, revision, thumbnails

    @staticmethod
    def read_restart_state(
        data: Dict[str, JsonValue],
    ) -> tuple[str | None, bool | None]:
        """Decode the optional strict cold-restart intent without guessing.

        Args:
            data (Dict[str, JsonValue]): Serialized job fields containing both
                restart fields or neither for an older unqualified row.
        Returns:
            tuple[str | None, bool | None]: Exact run state and accepted
                thumbnail choice, or (None, None) for legacy evidence.
        Raises:
            ValueError: The restart marker is partial or outside its fixed states.
        """
        state_present = 'restart_state' in data
        thumbnails_present = 'restart_client_thumbnails' in data
        if not state_present and not thumbnails_present:
            return None, None
        if not state_present or not thumbnails_present:
            raise ValueError('Import restart state requires manual review.')
        state = data['restart_state']
        thumbnails = data['restart_client_thumbnails']
        if state is None and thumbnails is None:
            return None, None
        if (state not in ('running', 'cancelled', 'finished')
                or type(thumbnails) is not bool):
            raise ValueError('Import restart state requires manual review.')
        return state, thumbnails

    @classmethod
    def from_dict(cls, data: Dict[str, JsonValue]) -> "ImportJob":
        """Build one typed accepted job from its persisted JSON object.

        Args:
            data (Dict[str, JsonValue]): Serialized ImportJob fields and item
                objects.
        Returns:
            ImportJob: Reconstructed mutable job with legacy pause defaults.
        Raises:
            ValueError: Pause metadata is malformed or incomplete.
        """
        paused, pause_revision, pause_client_thumbnails = cls.read_pause_state(data)
        restart_state, restart_client_thumbnails = cls.read_restart_state(data)
        raw_items = data.get("items", [])
        items = [ImportItem.from_dict(row) for row in raw_items if isinstance(row, dict)] if isinstance(raw_items, list) else []
        return cls(
            id=str(data.get("id", "") or uuid.uuid4().hex),
            source_kind=str(data.get("source_kind", "files") or "files"),
            source_label=str(data.get("source_label", "") or ""),
            target_gallery_label=str(data.get("target_gallery_label", "") or ""),
            items=items,
            skipped=max(0, int(data.get("skipped", 0) or 0)),
            bytes_total=max(0, int(data.get("bytes_total", 0) or 0)),
            bytes_sent=max(0, int(data.get("bytes_sent", 0) or 0)),
            started_at=float(data.get("started_at", 0.0) or 0.0),
            finished_at=float(data.get("finished_at", 0.0) or 0.0),
            created_at=float(data.get("created_at", time.time()) or time.time()),
            staging_dir=str(data.get("staging_dir", "") or ""),
            source_zip=str(data.get("source_zip", "") or ""),
            delete_source_zip_after_success=bool(data.get("delete_source_zip_after_success", False)),
            paused=paused,
            pause_revision=pause_revision,
            pause_client_thumbnails=pause_client_thumbnails,
            restart_state=restart_state,
            restart_client_thumbnails=restart_client_thumbnails,
        )


@dataclass
class ImportPlan:
    """
    Result of manual import discovery and preflight.

    Args:
        job (ImportJob): Durable job record containing accepted files.
        unsupported (Dict[str, int]): Mapping of extension/reason labels to
            counts.
        unsafe_entries (List[str]): Archive entries rejected for
            path/symlink/limit reasons.
        duplicate_local (int): Number of files matching locally known hashes.
        duplicate_remote (int): Number of files confirmed by remote inventory.
        capability_notes (List[str]): Human-readable local media capability
            lines.
        warnings (List[str]): Additional preflight warnings.
    """

    job: ImportJob
    unsupported: Dict[str, int] = field(default_factory=dict)
    unsafe_entries: List[str] = field(default_factory=list)
    duplicate_local: int = 0
    duplicate_remote: int = 0
    capability_notes: List[str] = field(default_factory=list)
    warnings: List[str] = field(default_factory=list)

    def accepted_paths(self) -> List[Path]:
        """Return accepted local paths for the upload worker.

        Returns:
            List[Path]: Paths from all items admitted to this import plan.
        """
        return [Path(item.path) for item in self.job.items]
