# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Discover manual files, folders and ZIP inputs for upload.
# Responsibilities:
#   - Bound archive staging and normalize selected upload candidates.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/uploader/discovery.py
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
Manual files/folder/ZIP discovery with bounded archive staging.
"""

from dataclasses import dataclass, field
from pathlib import Path, PurePosixPath
from threading import Event
import ctypes
from ctypes import wintypes
from typing import Dict, Iterable, List, Optional, Sequence, Set, Tuple
import os
import re
import stat
import zipfile
import time

from .watcher.queue import WatchSource, observe_watch_source

from .models import ImportItem

_DRIVE_PATH_RE = re.compile(r"^[A-Za-z]:")
# Purpose: Identify Windows directories whose metadata may redirect traversal.
# Type: int. Units: attribute bitmask. Scope: recursive Watcher discovery.
# Consumers: _is_redirected_directory. Rationale: CPython versions without
#   richer tag data still fail closed on unclassified reparse directories.
_WINDOWS_REPARSE_POINT_ATTRIBUTE = 0x400
# Purpose: Identify Win32 reparse tags that redirect the name-surrogate path.
# Type: int. Units: tag bitmask. Scope: recursive Watcher discovery.
# Consumers: _is_redirected_directory. Rationale: Provider metadata without
#   the documented name-surrogate bit is not treated as a path redirect.
_WINDOWS_NAME_SURROGATE_TAG_MASK = 0x20000000

# Purpose: Bound local relative paths retained for an incomplete discovery scan.
# Type: int. Units: failure details. Scope: one recursive Watcher scan.
# Consumers: WatchDiscoveryResult.failure_details.
# Rationale: Keep local diagnostics useful without retaining an unbounded set of
# inaccessible names; category totals remain exact. Value: 32 details.
WATCH_DISCOVERY_FAILURE_DETAIL_LIMIT = 32


@dataclass(frozen=True)
class WatchDiscoveryFailure:
    """Describe one local subtree that could not be safely observed."""

    relative_path: str
    category: str


@dataclass(frozen=True)
class WatchDiscoveryResult:
    """Return safe candidates and selected-root identity with scan completeness.

    Attributes:
        sources (Tuple[WatchSource, ...]): Safe observed image candidates.
        complete (bool): Whether every in-scope directory was verified.
        failure_counts (Dict[str, int]): Exact local failure categories.
        failure_details (Tuple[WatchDiscoveryFailure, ...]): Bounded relative
            diagnostics for incomplete subtrees.
        root_identity (Optional[Tuple[int, int]]): Selected physical directory
            identity observed and rechecked during this scan, or None if unreadable.
    """

    sources: Tuple[WatchSource, ...]
    complete: bool
    failure_counts: Dict[str, int]
    failure_details: Tuple[WatchDiscoveryFailure, ...]
    root_identity: Optional[Tuple[int, int]] = None


@dataclass(frozen=True)
class _DiscoveryDirectory:
    """Retain one directory identity and the parent witness used to reach it."""

    path: Path
    identity: Tuple[int, int]
    parent: Path | None
    parent_identity: Tuple[int, int] | None


def _directory_identity(
    path: Path, *, follow_symlinks: bool = True,
) -> Tuple[int, int]:
    """Read a directory's stable device/inode witness for one scan pass.

    Args:
        path (Path): Directory being enumerated or revalidated.
        follow_symlinks (bool): Follow only the user-selected root. Descendants
            are opened with no-follow identity evidence.

    Returns:
        Tuple[int, int]: Device and file identity from the current directory.

    Raises:
        OSError: The directory identity cannot be read.
    """
    info = path.stat() if follow_symlinks else path.lstat()
    if not stat.S_ISDIR(info.st_mode):
        raise OSError('Capture directory changed type during discovery.')
    return int(info.st_dev), int(info.st_ino)


def _is_redirected_directory(path: Path) -> bool:
    """Detect symlink/junction ancestors without rejecting cloud file entries.

    Args:
        path (Path): In-scope directory to validate.

    Returns:
        bool: True when path is a symlink or a known/name-surrogate reparse.

    Raises:
        OSError: Directory metadata cannot be read safely.
    """
    info = path.lstat()
    if stat.S_ISLNK(info.st_mode):
        return True
    if hasattr(path, 'is_junction') and path.is_junction():
        return True
    attributes = int(getattr(info, 'st_file_attributes', 0) or 0)
    if not attributes & _WINDOWS_REPARSE_POINT_ATTRIBUTE:
        return False
    reparse_tag = getattr(info, 'st_reparse_tag', None)
    if type(reparse_tag) is not int or reparse_tag == 0:
        return True
    return bool(reparse_tag & _WINDOWS_NAME_SURROGATE_TAG_MASK)


def discover_watch_sources_partial(
    folder: Path, supported_suffixes: Set[str], recursive: bool = False,
) -> WatchDiscoveryResult:
    """Observe safe candidates while reporting every incomplete subtree.

    Args:
        folder (Path): Original absolute capture folder.
        supported_suffixes (Set[str]): Approved lowercase image extensions.
        recursive (bool): Whether ordinary subdirectories belong to the capture.

    Returns:
        WatchDiscoveryResult: Candidates admitted by durable observation order,
            plus completeness and bounded local failure details.

    Raises:
        ValueError: A candidate path cannot be proven beneath the selected root.
    """
    root = folder.absolute()
    result: List[WatchSource] = []
    failure_counts: Dict[str, int] = {}
    failure_details: List[WatchDiscoveryFailure] = []
    try:
        root_identity = _directory_identity(root)
    except OSError:
        return WatchDiscoveryResult(
            (), False, {'directory_unreadable': 1},
            (WatchDiscoveryFailure('.', 'directory_unreadable'),),
        )
    directories = [_DiscoveryDirectory(root, root_identity, None, None)]
    directory_witnesses: Dict[Path, _DiscoveryDirectory] = {root: directories[0]}
    changed_directories: Set[Path] = set()

    def record_directory_change(path: Path) -> None:
        """Record one unstable directory without double-counting its witness.

        Args:
            path (Path): Directory whose identity or ancestry changed.
        Returns:
            None: Counts one stable directory-change failure for this path.
        """
        if path not in changed_directories:
            changed_directories.add(path)
            record_failure(path, 'directory_changed')

    def record_failure(path: Path, category: str) -> None:
        """Count a scan failure and retain only a bounded local path sample.

        Args:
            path (Path): Failed directory or entry beneath the selected root.
            category (str): Stable nonlocalized failure category.
        Returns:
            None: Updates this scan's failure projection.
        """
        failure_counts[category] = failure_counts.get(category, 0) + 1
        if len(failure_details) >= WATCH_DISCOVERY_FAILURE_DETAIL_LIMIT:
            return
        try:
            relative = str(path.relative_to(root))
        except ValueError as error:
            raise ValueError('Discovery failure escaped its selected root.') from error
        failure_details.append(WatchDiscoveryFailure(relative, category))

    observed_at = time.time()
    while directories:
        work = directories.pop()
        directory = work.path
        result_start = len(result)
        children_start = len(directories)
        try:
            if (_directory_identity(
                    directory, follow_symlinks=directory == root,
            ) != work.identity
                    or directory != root and _is_redirected_directory(directory)
                    or work.parent is not None
                    and (_directory_identity(
                            work.parent, follow_symlinks=work.parent == root,
                         ) != work.parent_identity
                         or work.parent != root
                         and _is_redirected_directory(work.parent))):
                record_directory_change(directory)
                continue
            with os.scandir(directory) as entries:
                for entry in entries:
                    entry_path = Path(entry.path)
                    try:
                        if entry.is_symlink():
                            # Symlink directories were excluded by the legacy
                            # traversal policy and remain excluded here.
                            if entry_path.suffix.lower() in supported_suffixes:
                                record_failure(entry_path, 'reparse_source')
                            continue
                        if entry.is_dir(follow_symlinks=False):
                            if recursive:
                                entry_stat = entry_path.lstat()
                                if (not stat.S_ISDIR(entry_stat.st_mode)
                                        or _is_redirected_directory(entry_path)):
                                    record_failure(entry_path, 'reparse_directory')
                                    continue
                                child_witness = _DiscoveryDirectory(
                                    entry_path,
                                    (int(entry_stat.st_dev), int(entry_stat.st_ino)),
                                    directory, work.identity,
                                )
                                directories.append(child_witness)
                                directory_witnesses[entry_path] = child_witness
                        elif entry_path.suffix.lower() in supported_suffixes:
                            try:
                                result.append(observe_watch_source(entry_path, observed_at))
                            except FileNotFoundError:
                                # A vanished new event is recovered on a later scan.
                                continue
                            except (OSError, ValueError):
                                record_failure(entry_path, 'source_unreadable')
                    except OSError:
                        record_failure(entry_path, 'entry_unreadable')
        except (OSError, ValueError):
            record_failure(directory, 'directory_unreadable')
        try:
            unchanged = (_directory_identity(
                             directory, follow_symlinks=directory == root,
                         ) == work.identity
                         and (directory == root
                              or not _is_redirected_directory(directory))
                         and (work.parent is None
                              or _directory_identity(
                                  work.parent,
                                  follow_symlinks=work.parent == root,
                              ) == work.parent_identity
                              and (work.parent == root
                                   or not _is_redirected_directory(work.parent))))
        except OSError:
            unchanged = False
        if not unchanged:
            del result[result_start:]
            del directories[children_start:]
            record_directory_change(directory)

    verified_directories: Dict[Path, Tuple[int, int]] = {}
    # A parent inserts each child as it is scanned, so dict order is preorder.
    for witness in directory_witnesses.values():
        directory = witness.path
        if witness.parent is not None and (
                verified_directories.get(witness.parent)
                != witness.parent_identity):
            record_directory_change(directory)
            continue
        try:
            identity = _directory_identity(
                directory, follow_symlinks=directory == root,
            )
            redirected = directory != root and _is_redirected_directory(directory)
        except OSError:
            record_directory_change(directory)
            continue
        if identity != witness.identity or redirected:
            record_directory_change(directory)
            continue
        verified_directories[directory] = identity

    safe_sources: List[WatchSource] = []
    for source in result:
        source_path = Path(source.path)
        if os.path.commonpath((str(root), source.path)) != str(root):
            raise ValueError('Observed source escaped its selected root.')
        if source_path.parent not in verified_directories:
            continue
        safe_sources.append(source)

    return WatchDiscoveryResult(
        tuple(safe_sources),
        not failure_counts,
        failure_counts,
        tuple(failure_details),
        root_identity,
    )


def discover_watch_sources(
    folder: Path, supported_suffixes: Set[str], recursive: bool = False,
) -> List[WatchSource]:
    """Observe a complete capture folder without hashing or swallowing scan failure.

    Args:
        folder (Path): Original absolute capture folder.
        supported_suffixes (Set[str]): Approved lowercase image extensions.
        recursive (bool): Whether ordinary subdirectories belong to the capture.

    Returns:
        List[WatchSource]: Cheap regular-file observations with explicit clock evidence.

    Raises:
        OSError: A folder or image cannot be enumerated safely; completion must wait.
    """
    result = discover_watch_sources_partial(folder, supported_suffixes, recursive)
    if not result.complete:
        raise OSError('Capture scan is incomplete; sources remain retained.')
    return list(result.sources)


class WatchDirectorySignal:
    """Use coalesced Windows directory notifications with periodic reconciliation."""

    def __init__(self, folder: Path, recursive: bool) -> None:
        """Create an optional local notification handle without an extra worker.

        Args:
            folder (Path): Original capture directory.
            recursive (bool): Whether nested changes should signal discovery.

        Returns:
            None: Portable/unavailable native notifications use the same periodic scan.
        """
        self._handle: int | None = None
        self._kernel = None
        self._failed = False
        self._failure_code: int | None = None
        if os.name == 'nt':

            kernel = ctypes.WinDLL('kernel32', use_last_error=True)
            kernel.FindFirstChangeNotificationW.argtypes = [
                wintypes.LPCWSTR, wintypes.BOOL, wintypes.DWORD,
            ]
            kernel.FindFirstChangeNotificationW.restype = wintypes.HANDLE
            kernel.FindNextChangeNotification.argtypes = [wintypes.HANDLE]
            kernel.FindNextChangeNotification.restype = wintypes.BOOL
            kernel.FindCloseChangeNotification.argtypes = [wintypes.HANDLE]
            kernel.FindCloseChangeNotification.restype = wintypes.BOOL
            kernel.WaitForSingleObject.argtypes = [wintypes.HANDLE, wintypes.DWORD]
            kernel.WaitForSingleObject.restype = wintypes.DWORD
            # Win32 FILE_NAME, DIR_NAME, SIZE and LAST_WRITE notification flags.
            handle = kernel.FindFirstChangeNotificationW(str(folder), recursive, 0x1B)
            if handle not in (None, ctypes.c_void_p(-1).value):
                self._kernel, self._handle = kernel, handle
            else:
                self._failed = True
                self._failure_code = ctypes.get_last_error()

    @property
    def failed(self) -> bool:
        """Report a native signal failure while periodic scans remain available.

        Returns:
            bool: Whether creation, polling or rearming of this signal failed.
        """
        return self._failed

    @property
    def failure_code(self) -> int | None:
        """Return the numeric Win32 failure code without exposing local details.

        Returns:
            int | None: Last native error code, or None without a signal failure.
        """
        return self._failure_code

    def changed(self) -> bool:
        """Poll a native signal without delaying refresh, Finish or shutdown.

        Returns:
            bool: True for a pending local directory notification; False otherwise.
        """
        if self._handle is None or self._kernel is None:
            return False
        # WAIT_OBJECT_0, WAIT_TIMEOUT and WAIT_FAILED are Win32 status constants.
        wait_result = self._kernel.WaitForSingleObject(self._handle, 0)
        if wait_result == 0:
            if not self._kernel.FindNextChangeNotification(self._handle):
                self._failed = True
                self._failure_code = ctypes.get_last_error()
                self.close()
            return True
        if wait_result == 0xFFFFFFFF:
            self._failed = True
            self._failure_code = ctypes.get_last_error()
            self.close()
            # A failed signal must still cause a reconciliation this pass.
            return True
        return False

    def close(self) -> None:
        """Release only this producer's native notification handle.

        Returns:
            None: Leaves source files and pending directory events untouched.
        """
        if self._handle is not None and self._kernel is not None:
            closed = self._kernel.FindCloseChangeNotification(self._handle)
            if not closed:
                self._failed = True
                self._failure_code = ctypes.get_last_error()
            self._handle = None


@dataclass
class ArchiveLimits:
    """Safety limits applied before and during ZIP extraction."""

    max_entries: int = 5000
    max_uncompressed_bytes: int = 16 * 1024 * 1024 * 1024
    max_file_bytes: int = 2 * 1024 * 1024 * 1024
    max_compression_ratio: float = 250.0


@dataclass
class DiscoveryResult:
    """Accepted items and rejection summaries from one import source."""

    items: List[ImportItem] = field(default_factory=list)
    unsupported: Dict[str, int] = field(default_factory=dict)
    unsafe_entries: List[str] = field(default_factory=list)
    warnings: List[str] = field(default_factory=list)
    staging_dir: str = ""

    @property
    def bytes_total(self) -> int:
        """Return the nonnegative byte total for accepted import items.

        Returns:
            int: Sum of accepted item sizes, with negative sizes treated as zero.
        """
        return sum(max(0, item.size) for item in self.items)


def _unsupported_key(path: Path) -> str:
    """Return a stable extension bucket for unsupported input.

    Args:
        path (Path): Unsupported source path.
    Returns:
        str: Lowercase filename suffix, or ``no extension`` when absent.
    """
    suffix = path.suffix.lower()
    return suffix if suffix else "no extension"


def discover_selected_files(paths: Iterable[Path], supported_suffixes: Set[str]) -> DiscoveryResult:
    """Validate an explicit file selection without silently dropping entries.

    Args:
        paths (Iterable[Path]): User-selected source paths.
        supported_suffixes (Set[str]): Accepted lowercase file suffixes.
    Returns:
        DiscoveryResult: Supported unique files and counts for missing,
            unreadable or unsupported selections.
    """
    result = DiscoveryResult()
    seen: Set[str] = set()
    for raw in paths:
        path = Path(raw)
        key = os.path.normcase(os.path.abspath(str(path)))
        if key in seen:
            continue
        seen.add(key)
        if not path.is_file():
            result.unsupported["missing/unreadable"] = result.unsupported.get("missing/unreadable", 0) + 1
            continue
        if path.suffix.lower() not in supported_suffixes:
            bucket = _unsupported_key(path)
            result.unsupported[bucket] = result.unsupported.get(bucket, 0) + 1
            continue
        result.items.append(ImportItem.create(path))
    return result


def discover_folder(folder: Path, supported_suffixes: Set[str], recursive: bool = False) -> DiscoveryResult:
    """Discover supported files in one folder, optionally recursively.

    Args:
        folder (Path): Folder selected as an import source.
        supported_suffixes (Set[str]): Accepted lowercase file suffixes.
        recursive (bool): Whether descendant directories are traversed.
    Returns:
        DiscoveryResult: Supported file items, unsupported-extension counts,
            and a warning when the selected folder is unavailable.
    """
    result = DiscoveryResult()
    folder = Path(folder)
    if not folder.is_dir():
        result.warnings.append("Folder does not exist or is not readable: " + str(folder))
        return result
    iterator = folder.rglob("*") if recursive else folder.glob("*")
    for path in sorted(iterator, key=lambda p: str(p).lower()):
        try:
            is_file = path.is_file()
        except OSError:
            is_file = False
        if not is_file:
            continue
        if path.suffix.lower() not in supported_suffixes:
            bucket = _unsupported_key(path)
            result.unsupported[bucket] = result.unsupported.get(bucket, 0) + 1
            continue
        result.items.append(ImportItem.create(path))
    return result


def inspect_folder_counts(
    folder: Path, supported_suffixes: Set[str], recursive: bool,
    cancelled: Event,
) -> Tuple[int, int] | None:
    """Count folder candidates with import-equivalent filtering and no retained rows.

    Args:
        folder (Path): Folder to inspect without admitting work.
        supported_suffixes (Set[str]): Same allowlist used by folder import.
        recursive (bool): Whether descendants are included.
        cancelled (Event): Generation fence checked between filesystem entries.
    Returns:
        Tuple[int, int] | None: Supported/unsupported counts, or None if cancelled.
    """
    if cancelled.is_set():
        return None
    if not folder.is_dir():
        return (0, 0)
    iterator = folder.rglob("*") if recursive else folder.glob("*")
    supported = 0
    unsupported = 0
    for path in iterator:
        if cancelled.is_set():
            return None
        try:
            is_file = path.is_file()
        except OSError:
            is_file = False
        if not is_file:
            continue
        if path.suffix.lower() in supported_suffixes:
            supported += 1
        else:
            unsupported += 1
    if cancelled.is_set():
        return None
    return supported, unsupported


def _zip_entry_reason(info: zipfile.ZipInfo) -> Optional[str]:
    """Return a path/link rejection reason for one ZIP entry, if unsafe.

    Args:
        info (zipfile.ZipInfo): Archive entry metadata to inspect.
    Returns:
        Optional[str]: Stable refusal reason for absolute, traversing, linked,
            reparse-like or NUL-containing paths; otherwise ``None``.
    """
    name = info.filename
    if "\x00" in name:
        return "NUL byte in archive path"
    normalized = name.replace("\\", "/")
    if normalized.startswith("/") or normalized.startswith("//"):
        return "absolute archive path"
    if _DRIVE_PATH_RE.match(normalized):
        return "drive-letter archive path"
    pure = PurePosixPath(normalized)
    if ".." in pure.parts:
        return "parent traversal in archive path"
    unix_mode = (info.external_attr >> 16) & 0xFFFF
    if unix_mode and stat.S_ISLNK(unix_mode):
        return "symbolic-link archive entry"
    dos_attrs = info.external_attr & 0xFFFF
    if dos_attrs & 0x0400:
        return "reparse-point-like archive entry"
    return None


def _safe_destination(staging_dir: Path, archive_name: str, used_names: Set[str]) -> Path:
    """Return a collision-safe flat destination using the archive basename.

    Args:
        staging_dir (Path): Job-owned directory receiving the extracted file.
        archive_name (str): Original archive member path.
        used_names (Set[str]): Mutable case-insensitive names already allocated
            in this staging set.
    Returns:
        Path: Destination beneath ``staging_dir`` with a sanitized basename and
            deterministic numeric suffix when a name collides. ``used_names``
            is updated with the allocated lowercase name.
    """
    base = Path(archive_name.replace("\\", "/")).name.strip()
    if not base:
        base = "image"
    safe_chars = []
    for char in base:
        safe_chars.append(char if char not in '<>:"/\\|?*\x00' else "_")
    base = "".join(safe_chars).strip(" .") or "image"
    stem = Path(base).stem or "image"
    suffix = Path(base).suffix
    candidate = base
    number = 2
    while candidate.lower() in used_names:
        candidate = f"{stem}__{number}{suffix}"
        number += 1
    used_names.add(candidate.lower())
    return staging_dir / candidate


def stage_zip_archive(
    zip_path: Path,
    staging_root: Path,
    job_id: str,
    supported_suffixes: Set[str],
    limits: ArchiveLimits,
) -> DiscoveryResult:
    """
    Inspect and safely stage supported media from one ZIP archive.

    Unsafe paths and unsupported entries are never extracted.  All extracted
    files are confined to a per-job directory owned by the caller.

    Args:
        zip_path (Path): ZIP archive selected as the import source.
        staging_root (Path): Owned directory under which job staging is made.
        job_id (str): Stable identifier used to name this job's staging folder.
        supported_suffixes (Set[str]): Lowercase file suffixes admitted for
            media extraction.
        limits (ArchiveLimits): Entry, expanded-size, file-size and ratio caps.

    Returns:
        DiscoveryResult: Accepted staged items and any warnings or rejections.
    """
    result = DiscoveryResult()
    zip_path = Path(zip_path)
    if zip_path.suffix.lower() != ".zip":
        result.warnings.append("Only .zip archives are accepted in ZIP import mode.")
        return result
    if not zip_path.is_file():
        result.warnings.append("ZIP archive does not exist: " + str(zip_path))
        return result

    staging_root.mkdir(parents=True, exist_ok=True)
    if (staging_root.is_symlink()
            or (os.name == "nt"
                and (getattr(staging_root.lstat(), "st_file_attributes", 0)
                     & stat.FILE_ATTRIBUTE_REPARSE_POINT))):
        # Junctions and other direct reparse points can redirect extraction
        # into a different physical workspace.
        result.warnings.append(
            "ZIP staging root is redirected; existing files were preserved."
        )
        return result
    staging_dir = staging_root / ("job-" + job_id)
    # A reused job ID can be historical accepted work. Never recursively
    # replace an existing extracted source directory based on an ID alone.
    try:
        staging_dir.mkdir(parents=False, exist_ok=False)
    except FileExistsError:
        result.warnings.append(
            "ZIP staging directory already exists; review the previous import."
        )
        return result
    result.staging_dir = str(staging_dir)
    used_names: Set[str] = set()

    try:
        with zipfile.ZipFile(str(zip_path), "r") as archive:
            infos = archive.infolist()
            if len(infos) > limits.max_entries:
                result.warnings.append(
                    f"Archive has {len(infos)} entries, above the configured limit of {limits.max_entries}. Nothing was extracted."
                )
                result.warnings.append(
                    "ZIP staging directory retained for manual review: "
                    + str(staging_dir)
                )
                return result

            total_uncompressed = 0
            total_compressed = 0
            for info in infos:
                if info.is_dir():
                    continue
                total_uncompressed += max(0, int(info.file_size))
                total_compressed += max(0, int(info.compress_size))
                if total_uncompressed > limits.max_uncompressed_bytes:
                    result.warnings.append("Archive exceeds the configured total uncompressed-size limit. Nothing was extracted.")
                    result.warnings.append(
                        "ZIP staging directory retained for manual review: "
                        + str(staging_dir)
                    )
                    return result
            if total_uncompressed and total_compressed:
                total_ratio = total_uncompressed / max(1, total_compressed)
                if total_ratio > limits.max_compression_ratio:
                    result.warnings.append(
                        f"Archive compression ratio {total_ratio:.1f}:1 exceeds the configured {limits.max_compression_ratio:.1f}:1 limit. Nothing was extracted."
                    )
                    result.warnings.append(
                        "ZIP staging directory retained for manual review: "
                        + str(staging_dir)
                    )
                    return result

            for info in infos:
                if info.is_dir():
                    continue
                reason = _zip_entry_reason(info)
                if reason:
                    result.unsafe_entries.append(f"{info.filename}: {reason}")
                    continue
                if info.file_size > limits.max_file_bytes:
                    result.unsafe_entries.append(f"{info.filename}: file exceeds configured per-file size limit")
                    continue
                if info.file_size > 0:
                    ratio = info.file_size / max(1, info.compress_size)
                    if ratio > limits.max_compression_ratio:
                        result.unsafe_entries.append(f"{info.filename}: compression ratio {ratio:.1f}:1 exceeds limit")
                        continue
                suffix = Path(info.filename).suffix.lower()
                if suffix not in supported_suffixes:
                    bucket = suffix if suffix else "no extension"
                    result.unsupported[bucket] = result.unsupported.get(bucket, 0) + 1
                    continue

                destination = _safe_destination(staging_dir, info.filename, used_names)
                resolved_root = staging_dir.resolve()
                resolved_destination = destination.resolve()
                try:
                    resolved_destination.relative_to(resolved_root)
                except ValueError:
                    result.unsafe_entries.append(f"{info.filename}: destination escaped staging directory")
                    continue

                try:
                    # Exclusive creation must never truncate an existing
                    # staged source, including during a competing extraction.
                    with archive.open(info, "r") as source, destination.open("xb") as target:
                        copied = 0
                        while True:
                            chunk = source.read(1024 * 1024)
                            if not chunk:
                                break
                            copied += len(chunk)
                            if copied > limits.max_file_bytes or copied > info.file_size + 1024:
                                raise ValueError("entry exceeded declared or configured size while extracting")
                            target.write(chunk)
                    result.items.append(ImportItem.create(destination, source_label=info.filename, from_archive=True))
                except Exception as exc:  # noqa: BLE001
                    # Preserve partial staged bytes; unlinking by a mutable
                    # filename could remove another process's source instead.
                    result.unsafe_entries.append(f"{info.filename}: extraction failed: {exc}")
    except (OSError, zipfile.BadZipFile, zipfile.LargeZipFile) as exc:
        result.warnings.append("Archive could not be read: " + str(exc))

    if not result.items and result.staging_dir:
        # Empty or rejected preflight is not authority to unlink a potentially
        # redirected source directory after another process has seen its path.
        result.warnings.append(
            "No accepted ZIP items; staging directory retained: "
            + result.staging_dir
        )
    return result


def cleanup_stale_staging(staging_root: Path, age_hours: float, active_job_ids: Sequence[str] = ()) -> List[str]:
    """Remove old job staging directories while leaving known active jobs intact.

    This legacy entry point is disabled: age and a list of visible job IDs
    do not prove that earlier accepted history was never lost or rolled back.
    Staged media is retained until independently verified server receipts
    and an explicit source-ownership cleanup protocol are available.

    Args:
        staging_root (Path): Root containing per-job staged source directories.
        age_hours (float): Age threshold that the disabled cleanup would use.
        active_job_ids (Sequence[str]): Job identifiers that must be retained.

    Returns:
        List[str]: Empty list because this entry point performs no removals.
    """
    return []
