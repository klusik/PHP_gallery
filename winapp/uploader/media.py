# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Inspect local image decoder and thumbnail capabilities.
# Responsibilities:
#   - Report supported media processing paths to the uploader.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/uploader/media.py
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
Local image decoder/thumbnail capability checks for the Windows uploader.
"""

from dataclasses import dataclass
from pathlib import Path
from types import TracebackType
from typing import Dict, Iterable, List, Protocol, Set


@dataclass
class MediaCapability:
    """Capability description for one media suffix or concrete file."""

    suffix: str
    server_uploadable: bool
    local_previewable: bool
    local_thumbnailable: bool
    detail: str


class _OpenedPillowImage(Protocol):
    """Pillow image methods used while probing a local decoder."""

    def __enter__(self) -> "_OpenedPillowImage":
        """Enter the image context and return the opened image.

        Returns:
            _OpenedPillowImage: This image object, managed until context exit.
        """
        ...

    def __exit__(
        self,
        exc_type: type[BaseException] | None,
        exc_value: BaseException | None,
        traceback: TracebackType | None,
    ) -> bool | None:
        """Close the image context after probing.

        Args:
            exc_type (type[BaseException] | None): Exception class being
                propagated from the context, or None on normal exit.
            exc_value (BaseException | None): Propagated exception instance,
                or None on normal exit.
            traceback (TracebackType | None): Propagated traceback, or None on
                normal exit.

        Returns:
            bool | None: Whether an exception is suppressed; Pillow image
                contexts normally return None.
        """
        ...

    def verify(self) -> None:
        """Check the image data without decoding pixels.

        Returns:
            None: Raises a decoder error when the file cannot be verified.
        """
        ...


class _PillowImageModule(Protocol):
    """Optional subset of PIL.Image used by the capability checks."""

    def registered_extensions(self) -> Dict[str, str]:
        """Return the active Pillow suffix-to-format registry.

        Returns:
            Dict[str, str]: Lowercase or mixed-case suffix keys mapped to
                registered Pillow format names.
        """
        ...

    def open(self, fp: str) -> _OpenedPillowImage:
        """Open a local file path for decoder verification.

        Args:
            fp (str): Filesystem path passed to PIL.Image.open.

        Returns:
            _OpenedPillowImage: Context-managed Pillow image object.
        """
        ...


def registered_pillow_suffixes(image_module: _PillowImageModule | None) -> Set[str]:
    """Return suffixes registered by the active Pillow installation.

    Args:
        image_module (_PillowImageModule | None): Optional loaded PIL.Image
            module; None represents an installation without Pillow.

    Returns:
        Set[str]: Lowercase registered suffixes, or an empty set when
            Pillow is absent or registration fails.
    """
    if image_module is None:
        return set()
    try:
        registered = image_module.registered_extensions()
    except Exception:  # noqa: BLE001
        return set()
    return {str(suffix).lower() for suffix in registered if isinstance(suffix, str)}


def detect_suffix_capabilities(
    supported_suffixes: Iterable[str], image_module: _PillowImageModule | None,
) -> Dict[str, MediaCapability]:
    """Detect generic local-open capability for every server-supported suffix.

    Args:
        supported_suffixes (Iterable[str]): Server-accepted filename suffixes.
        image_module (_PillowImageModule | None): Optional loaded PIL.Image
            module used to inspect registered decoders.

    Returns:
        Dict[str, MediaCapability]: Capability record keyed by lowercase
            suffix, with server upload retained independently of local support.
    """
    registered = registered_pillow_suffixes(image_module)
    result: Dict[str, MediaCapability] = {}
    for suffix in sorted({str(value).lower() for value in supported_suffixes}):
        local = suffix in registered
        if image_module is None:
            detail = "Pillow is not installed; server upload remains available."
        elif local:
            detail = "Pillow reports a local decoder for this file type."
        else:
            detail = "No Pillow decoder is registered; use server-side thumbnails."
        result[suffix] = MediaCapability(suffix, True, local, local, detail)
    return result


def probe_file(
    path: Path,
    supported_suffixes: Set[str],
    image_module: _PillowImageModule | None,
) -> MediaCapability:
    """
    Probe one selected file without rejecting server-uploadable originals.

    Decoder failures are isolated to this item and returned as capability data.

    Args:
        path (Path): Selected local file to inspect.
        supported_suffixes (Set[str]): Suffixes accepted by the uploader.
        image_module (_PillowImageModule | None): Optional loaded PIL.Image
            module used to verify locally decodable files.

    Returns:
        MediaCapability: Upload and local preview/thumbnail availability for
            this file, including any decoder failure detail.
    """
    suffix = path.suffix.lower()
    if suffix not in supported_suffixes:
        return MediaCapability(suffix, False, False, False, "File type is not accepted by the Windows uploader.")
    if image_module is None:
        return MediaCapability(suffix, True, False, False, "Pillow is unavailable; original can still be sent to the gallery.")
    generic = detect_suffix_capabilities({suffix}, image_module)[suffix]
    if not generic.local_previewable:
        return generic
    try:
        with image_module.open(str(path)) as opened:
            opened.verify()
        return MediaCapability(suffix, True, True, True, "Local decoder opened and verified this file.")
    except Exception as exc:  # noqa: BLE001
        return MediaCapability(suffix, True, False, False, "Local decoder failed for this item: " + str(exc))


def capability_notes(capabilities: Dict[str, MediaCapability]) -> List[str]:
    """Return concise user-facing lines for capability diagnostics.

    Args:
        capabilities (Dict[str, MediaCapability]): Capability records keyed
            by suffix.

    Returns:
        List[str]: Sorted suffix/status lines for the preflight summary.
    """
    notes: List[str] = []
    for suffix, capability in sorted(capabilities.items()):
        if capability.local_thumbnailable:
            status = "local preview + thumbnails"
        else:
            status = "server upload only on this PC"
        notes.append(f"{suffix}: {status}")
    return notes
