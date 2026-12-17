# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/profile_archive.py
# Module Type: Overlay archive and raster policy
# Purpose: Transfer local overlay libraries with their referenced images.
# Responsibilities: Bound archive reads, sanitize image bytes and avoid extraction.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import hashlib
import io
import os
import re
import stat
import struct
import zipfile
import zlib
from pathlib import Path
from typing import Callable

from PIL import Image, ImageOps, UnidentifiedImageError

from ..state_store import atomic_write_bytes
from .profile_schema import (
    MAX_DOCUMENT_BYTES, ProfileDocument, asset_references, json_bytes,
    parse_json, object_fields, replace_asset_references,
)

# Transfer schema is independent of the embedded profile storage schema.
# Type: int. Units: schema version. Scope: portable overlay archive.
# Consumers: export_archive and read_archive. Rationale: explicit compatibility.
ARCHIVE_VERSION = 1

# Bound both encoded and decoded archive content before accepting a transfer.
# Type: int. Units: bytes and members. Scope: one import, export or backup.
# Consumers: read_archive and export_archive.
# Rationale: prevent compressed or oversized data from monopolizing WinApp.
MAX_ARCHIVE_BYTES = 64 * 1024 * 1024
MAX_ARCHIVE_ENTRIES = 512

# Bound central directory allocation before the ZIP reader builds its index.
# Type: int. Units: bytes. Scope: one central directory or ZIP comment.
# Consumers: _require_zip_directory.
# Rationale: fit overlay entry names while rejecting pathological ZIP indexes.
MAX_CENTRAL_DIRECTORY = 256 * 1024
MAX_ZIP_COMMENT = 65535
ZIP_DIRECTORY_END = struct.Struct("<4s4H2LH")
ZIP_END_MARKER = b"PK\x05\x06"

# Limit source blob memory independently of decoded image dimensions.
# Type: int. Units: bytes and decoded pixels. Scope: one custom overlay image.
# Consumers: sanitized_png, read_archive and the local store.
# Rationale: fit overlay HTTP's raster budget and preserve transparent logos.
MAX_SOURCE_IMAGE_BYTES = 16 * 1024 * 1024
MAX_ASSET_BYTES = 8 * 1024 * 1024
MAX_IMAGE_PIXELS = 4096 * 4096
MAX_IMAGE_SIDE = 8192
IMAGE_FORMATS = ("PNG", "JPEG", "WEBP", "GIF", "BMP", "ICO")
ARCHIVE_KINDS = frozenset({"profile", "folder", "backup"})
MANIFEST = "manifest.json"
ASSET_MEMBER = re.compile(r"assets/([0-9a-f]{64})\.png")


def read_bounded(path: Path, limit: int, *, owned: bool = False) -> bytes:
    """Read an exact bounded local regular file without following owned symlinks.

    Args:
        path (Path): User-selected source or owned overlay storage path.
        limit (int): Inclusive byte cap.
        owned (bool): Refuse links or reparse points for app-owned storage.
    Returns:
        bytes: Complete file bytes within the limit.
    Raises:
        OSError: The path cannot be read as an allowed regular file.
        ValueError: The file exceeds its configured byte cap.
    """
    attributes = (
        stat.FILE_ATTRIBUTE_REPARSE_POINT if os.name == "nt" else 0
    )
    flags = os.O_RDONLY | getattr(os, "O_NONBLOCK", 0) | getattr(os, "O_BINARY", 0)
    if owned:
        info = path.lstat()
        if path.is_symlink() or getattr(info, "st_file_attributes", 0) & attributes:
            raise OSError("Overlay storage points to another location.")
        flags |= getattr(os, "O_NOFOLLOW", 0)
    descriptor = os.open(path, flags)
    with os.fdopen(descriptor, "rb") as handle:
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode):
            raise OSError("Select a regular local overlay file.")
        if owned and getattr(info, "st_file_attributes", 0) & attributes:
            raise OSError("Overlay storage points to another location.")
        if info.st_size > limit:
            raise ValueError("The overlay file exceeds its size limit.")
        data = handle.read(limit + 1)
    if len(data) > limit:
        raise ValueError("The overlay file exceeds its size limit.")
    return data


def content_digest(data: bytes) -> str:
    """Identify exact portable raster bytes for deduplication.

    Args:
        data (bytes): Local sanitized PNG data or an archive member.
    Returns:
        str: Lowercase SHA-256 digest.
    """
    return hashlib.sha256(data).hexdigest()


def sanitized_png(data: bytes, *, archive: bool = False) -> bytes:
    """Decode bounded image pixels and produce a metadata-free static PNG.

    Args:
        data (bytes): Source image bytes in an admitted raster format.
        archive (bool): Require the portable PNG encoding for archive members.
    Returns:
        bytes: Sanitized PNG retaining the original alpha channel.
    Raises:
        ValueError: The source is unsupported, malformed or oversized.
    """
    limit = MAX_ASSET_BYTES if archive else MAX_SOURCE_IMAGE_BYTES
    if len(data) > limit:
        raise ValueError("The overlay image exceeds its size limit.")
    try:
        formats = ("PNG",) if archive else IMAGE_FORMATS
        with Image.open(io.BytesIO(data), formats=formats) as source:
            width, height = source.size
            if max(width, height) > MAX_IMAGE_SIDE or width * height > MAX_IMAGE_PIXELS:
                raise ValueError("The overlay image dimensions exceed the limit.")
            with ImageOps.exif_transpose(source).convert("RGBA") as raster:
                pixels = raster.tobytes()
                with Image.frombytes("RGBA", raster.size, pixels) as clean:
                    buffer = io.BytesIO()
                    clean.save(buffer, format="PNG")
    except (OSError, OverflowError, UnidentifiedImageError, Image.DecompressionBombError) as error:
        raise ValueError("The overlay image is not a supported raster.") from error
    sanitized = buffer.getvalue()
    if len(sanitized) > MAX_ASSET_BYTES:
        raise ValueError("The portable overlay image exceeds its size limit.")
    return sanitized


def _required_assets(document: ProfileDocument) -> set[str]:
    """Collect references across published, draft and historical layouts.

    Args:
        document (ProfileDocument): Configuration selected for transfer.
    Returns:
        set[str]: Every distinct portable image digest the document needs.
    """
    return {
        digest for profile in document.every_profile() for digest in asset_references(profile)
    }


def _require_zip_directory(raw: bytes) -> None:
    """Bound ZIP indexing before handing the input to the standard reader.

    Args:
        raw (bytes): Complete size-limited ZIP bytes.
    Returns:
        None: Input has a bounded ordinary single-disk directory.
    Raises:
        ValueError: Directory metadata is absent, invalid or oversized.
    """
    tail_start = max(0, len(raw) - MAX_ZIP_COMMENT - ZIP_DIRECTORY_END.size)
    position = raw.rfind(ZIP_END_MARKER, tail_start)
    if position < tail_start or len(raw) - position < ZIP_DIRECTORY_END.size:
        raise ValueError("The overlay ZIP directory is missing.")
    _, disk, start_disk, rows_on_disk, rows, size, offset, comment = (
        ZIP_DIRECTORY_END.unpack_from(raw, position)
    )
    if (
        disk or start_disk or rows_on_disk != rows or rows > MAX_ARCHIVE_ENTRIES
        or size > MAX_CENTRAL_DIRECTORY or offset + size != position
        or position + ZIP_DIRECTORY_END.size + comment != len(raw)
    ):
        raise ValueError("The overlay ZIP directory exceeds its supported bounds.")


def export_archive(
    path: Path, kind: str, document: ProfileDocument, asset_reader: Callable[[str], bytes],
) -> None:
    """Write an atomic portable archive containing just the referenced images.

    Args:
        path (Path): Operator-chosen ZIP destination.
        kind (str): Profile, folder or full backup archive type.
        document (ProfileDocument): Canonical transfer tree with relevant layouts.
        asset_reader (Callable[[str], bytes]): Owned digest-to-raster reader.
    Returns:
        None: Replaces the destination only after a complete archive is available.
    """
    document.validate()
    manifest = json_bytes({
        "archive_version": ARCHIVE_VERSION, "kind": kind, "document": document.to_json(),
    })
    references = sorted(_required_assets(document))
    if len(manifest) > MAX_DOCUMENT_BYTES or len(references) + 1 > MAX_ARCHIVE_ENTRIES:
        raise ValueError("The overlay archive contains too much profile data.")
    total = len(manifest)
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w", compression=zipfile.ZIP_DEFLATED) as archive:
        archive.writestr(MANIFEST, manifest)
        for digest in references:
            data = asset_reader(digest)
            total += len(data)
            if total > MAX_ARCHIVE_BYTES:
                raise ValueError("The overlay archive exceeds its size limit.")
            archive.writestr(f"assets/{digest}.png", data, compress_type=zipfile.ZIP_STORED)
    data = buffer.getvalue()
    if len(data) > MAX_ARCHIVE_BYTES:
        raise ValueError("The overlay archive exceeds its size limit.")
    atomic_write_bytes(path, data, require_sync=True, verify_replace_result=True)


def _members(archive: zipfile.ZipFile) -> dict[str, zipfile.ZipInfo]:
    """Admit only a bounded manifest and exact content-addressed PNG member names.

    Args:
        archive (zipfile.ZipFile): Open compressed overlay archive owned by the reader.
    Returns:
        dict[str, zipfile.ZipInfo]: Validated unique paths and their member headers.
    """
    entries = archive.infolist()
    if len(entries) > MAX_ARCHIVE_ENTRIES:
        raise ValueError("The overlay archive contains too many entries.")
    if sum(entry.file_size for entry in entries) > MAX_ARCHIVE_BYTES:
        raise ValueError("The overlay archive exceeds its expanded size limit.")
    valid = {}
    for entry in entries:
        name = entry.filename
        file_type = stat.S_IFMT(entry.external_attr >> 16)
        safe_path = name == MANIFEST or ASSET_MEMBER.fullmatch(name) is not None
        if (
            not safe_path or name != entry.orig_filename or name in valid
            or file_type not in {0, stat.S_IFREG} or entry.flag_bits & 1
            or entry.compress_type not in {zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED}
        ):
            raise ValueError("The overlay archive contains an unsafe entry.")
        limit = MAX_DOCUMENT_BYTES if name == MANIFEST else MAX_ASSET_BYTES
        if entry.file_size > limit:
            raise ValueError("An overlay archive entry exceeds its size limit.")
        valid[name] = entry
    if MANIFEST not in valid:
        raise ValueError("The overlay archive manifest is missing.")
    return valid


def _read_member(
    archive: zipfile.ZipFile, entry: zipfile.ZipInfo, limit: int,
) -> bytes:
    """Read an admitted member up to its byte cap and require exact length.

    Args:
        archive (zipfile.ZipFile): Open ZIP file with admitted entries.
        entry (zipfile.ZipInfo): Exact validated ZIP header, not a local path.
        limit (int): Inclusive uncompressed byte budget.
    Returns:
        bytes: Complete member with CRC verified by the ZIP reader.
    """
    with archive.open(entry) as stream:
        data = stream.read(limit + 1)
    if len(data) != entry.file_size or len(data) > limit:
        raise ValueError("An overlay archive entry has inconsistent size.")
    return data


def _validate_kind(kind: str, document: ProfileDocument) -> None:
    """Check that profile, subtree and backup metadata have their promised scope.

    Args:
        kind (str): Validated portable archive type.
        document (ProfileDocument): Embedded configuration and hierarchy.
    Returns:
        None: The archive scope agrees with the manifest type.
    """
    if kind == "backup":
        return
    if document.drafts or document.history:
        raise ValueError("This overlay archive contains unexpected draft or revision data.")
    if kind == "profile" and (len(document.profiles) != 1 or document.folders):
        raise ValueError("A profile archive must contain exactly one published profile.")
    if kind == "folder":
        roots = sum(row["parent_id"] is None for row in document.folders.values())
        if roots != 1 or any(row["folder_id"] is None for row in document.profiles.values()):
            raise ValueError("A folder archive must contain one complete folder subtree.")


def read_archive(path: Path) -> tuple[str, ProfileDocument, dict[str, bytes]]:
    """Validate metadata and sanitize all raster bytes before an import may write.

    Args:
        path (Path): Operator-selected overlay ZIP file.
    Returns:
        tuple[str, ProfileDocument, dict[str, bytes]]: Archive kind, isolated
            current-schema document and sanitized PNGs keyed by local digest.
    Raises:
        ValueError: ZIP metadata, hierarchy, assets or size are invalid.
    """
    raw = read_bounded(path, MAX_ARCHIVE_BYTES)
    _require_zip_directory(raw)
    try:
        with zipfile.ZipFile(io.BytesIO(raw)) as archive:
            members = _members(archive)
            manifest = parse_json(_read_member(archive, members[MANIFEST], MAX_DOCUMENT_BYTES))
            kind = manifest.get("kind")
            if (
                type(manifest.get("archive_version")) is not int
                or manifest["archive_version"] != ARCHIVE_VERSION
                or not isinstance(kind, str) or kind not in ARCHIVE_KINDS
                or set(manifest) != {"archive_version", "kind", "document"}
            ):
                raise ValueError("Unsupported overlay archive schema.")
            document = ProfileDocument.from_json(object_fields(manifest.get("document")))
            _validate_kind(kind, document)
            required = _required_assets(document)
            if set(members) != {MANIFEST, *(f"assets/{digest}.png" for digest in required)}:
                raise ValueError("Overlay archive image references are inconsistent.")
            assets: dict[str, bytes] = {}
            remap: dict[str, str] = {}
            total = 0
            for digest in sorted(required):
                row = members[f"assets/{digest}.png"]
                data = _read_member(archive, row, MAX_ASSET_BYTES)
                if content_digest(data) != digest:
                    raise ValueError("An overlay archive image failed its integrity check.")
                safe = sanitized_png(data, archive=True)
                safe_digest = content_digest(safe)
                remap[digest] = safe_digest
                if safe_digest not in assets:
                    total += len(safe)
                    if total > MAX_ARCHIVE_BYTES:
                        raise ValueError("Sanitized overlay images exceed the archive limit.")
                    assets[safe_digest] = safe
    except (zipfile.BadZipFile, EOFError, OverflowError, RuntimeError, zlib.error) as error:
        raise ValueError("The overlay ZIP archive is invalid.") from error
    for profile in document.every_profile():
        replace_asset_references(profile, remap)
    return kind, document, assets
