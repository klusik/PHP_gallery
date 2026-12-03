# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Prepare redacted uploader and safe Photos diagnostic details.
# Responsibilities:
#   - Remove sensitive data from support output and copyable activity information.
#   - Format allowlisted Photos failures without importing Tk modules.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/uploader/diagnostics.py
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
Redaction helpers for support diagnostics and copyable activity details.
"""

import os
import re
import traceback
from dataclasses import dataclass
from pathlib import Path
from typing import Iterable, Literal, cast

from .linking import LinkingMediaNotCurrent, LinkingResponseError

# Purpose: Whitelist exact package-owned Python sources for Watcher diagnostics.
# Type: dict[str, str]. Units: normalized relative path to safe source label.
# Scope: Watcher recovery tracebacks. Consumers: format_watch_recovery_diagnostic.
# Rationale: Package paths are explicit while emitted labels never expose paths.
_SAFE_WATCHER_SOURCE_SUFFIXES = {
    "/uploader/http_transport.py": "http_transport.py",
    "/uploader/watcher/state.py": "watcher/state.py",
    "/uploader/watcher/runtime.py": "watcher/runtime.py",
    "/uploader/watcher/queue.py": "watcher/queue.py",
    "/uploader/watcher/recovery.py": "watcher/recovery.py",
    "/uploader/watcher/recovery_ui.py": "watcher/recovery_ui.py",
    "/uploader/watcher/profile.py": "watcher/profile.py",
    "/uploader/watcher/capture_session.py": "watcher/capture_session.py",
    "/uploader/watcher/desktop.py": "watcher/desktop.py",
    "/uploader/watcher/configuration.py": "watcher/configuration.py",
    "/uploader/watcher/update_policy.py": "watcher/update_policy.py",
    "/uploader/watcher/event_policy.py": "watcher/event_policy.py",
    "/uploader/watcher/ui/event_pump.py": "watcher/ui/event_pump.py",
    "/uploader/watcher/ui/settings/preferences.py": "watcher/ui/settings/preferences.py",
    "/uploader/watcher/ui/settings/updates.py": "watcher/ui/settings/updates.py",
    "/uploader/watcher/ui/settings/shutdown.py": "watcher/ui/settings/shutdown.py",
    "/uploader/watcher/workers/watcher.py": "watcher/workers/watcher.py",
    "/uploader/imports/manual_upload.py": "imports/manual_upload.py",
    "/uploader/imports/preflight.py": "imports/preflight.py",
    "/uploader/ai/worker.py": "ai/worker.py",
    "/uploader/ai/image_analysis.py": "ai/image_analysis.py",
    "/uploader/watcher/workers/common.py": "watcher/workers/common.py",
    "/uploader/ai/heartbeat.py": "ai/heartbeat.py",
    "/uploader/linking/core.py": "linking/core.py",
    "/uploader/linking/transport.py": "linking/transport.py",
    "/uploader/linking/attempt.py": "linking/attempt.py",
    "/uploader/linking/session.py": "linking/session.py",
    "/uploader/linking/session_lifecycle.py": "linking/session_lifecycle.py",
}

_SECRET_RE = re.compile(r"(?i)(api[_ -]?key|authorization|token|secret|password)\s*[:=]\s*([^\s,;]+)")


def format_watch_recovery_diagnostic(
    stage: str, reason: str, *, error: BaseException | None = None,
    sessions: int | None = None, pending: int | None = None,
) -> str:
    """Format fixed Watcher recovery evidence for the log and support report.

    Args:
        stage (str): Source-defined recovery phase identifier.
        reason (str): Source-defined outcome or refusal identifier.
        error (BaseException | None): Optional error for class, source site and
            validated HTTP facts. Its message and chained errors stay private.
        sessions (int | None): Number of matching retained flight plans.
        pending (int | None): Unresolved photographs in the next plan's journal.
    Returns:
        str: Single credential-free line with known phases and available facts.
    """

    phase = stage if stage.isascii() and stage.isidentifier() else 'unknown'
    outcome = reason if reason.isascii() and reason.isidentifier() else 'unknown'
    parts = [f'[watcher-recovery] stage={phase}; reason={outcome}']
    if sessions is not None:
        parts.append(f'sessions={sessions}')
    if pending is not None:
        parts.append(f'pending={pending}')
    if error is not None:
        name = type(error).__name__
        parts.append(
            'error_type=' + (name if name.isascii() and name.isidentifier() else 'Exception')
        )
        for frame in reversed(traceback.extract_tb(error.__traceback__)):
            source_path = Path(frame.filename).as_posix().lower()
            source = next((label for suffix, label in _SAFE_WATCHER_SOURCE_SUFFIXES.items()
                           if source_path.endswith(suffix)), None)
            if source is None:
                basename = Path(frame.filename).name
                if basename in {
                    'gallery_watch_upload.pyw', 'flight_jobs.py',
                    'flight_ui.py', 'watch_queue.py', 'linked_upload.py',
                    'watcher_profile.py',
                }:
                    source = basename
            if source is not None and frame.name.isascii() and frame.name.isidentifier():
                parts.append(f'source={source}:{frame.name}:{frame.lineno}')
                break
        if isinstance(error, LinkingResponseError):
            try:
                response = LinkingResponseError(
                    error.phase, error.route, error.status, error.content_kind,
                    error.reason, transport_step=error.transport_step,
                )
            except (AttributeError, TypeError, ValueError):
                pass
            else:
                parts.append(f'route={response.route}')
                parts.append(f'http={response.status or "none"}')
                parts.append(f'link_reason={response.reason}')
    return '; '.join(parts)


_SAFE_PHOTOS_PHASES = frozenset({
    "page-fetch", "media-fetch", "media-decode", "page-apply",
    "media-apply", "preload-listing", "preload-cache", "preload-fetch",
    "preload-verify", "preload-storage", "preload-setup",
})

# Purpose: Restrict operation labels to fixed, non-user-supplied names.
# Type: frozenset[str]. Units: operation labels. Scope: Photos diagnostics.
# Consumers: format_safe_photos_failure. Rationale: Exclude titles and URLs.
_SAFE_PHOTOS_DIAGNOSTIC_KINDS = frozenset({
    "page", "page_recent", "more", "slide_more", "refresh", "revision",
    "thumbnail",
    "catalogue", "preload", "detail", "prefetch", "photo_info",
    "audio_track", "presentation", "other",
})

# Purpose: Restrict traceback locations to known local Photos source owners.
# Type: frozenset[str]. Units: Python basenames. Scope: Photos diagnostics.
# Consumers: safe_photos_error_site. Rationale: Never expose arbitrary paths.
_SAFE_PHOTOS_SOURCE_FILES = frozenset({
    "native_gallery_viewer.py", "app_linking.py", "photos_workspace.py",
    "gallery_preload.py", "qt_photos.py",
})

# Purpose: Whitelist exact package-owned Python source suffixes for Photos errors.
# Type: dict[str, str]. Units: normalized relative path to safe source label.
# Scope: Photos traceback diagnostics. Consumers: safe_photos_error_site.
# Rationale: Generic basenames collide across the Photos packages, so identify
# only the approved package path and emit its fixed label.
_SAFE_PHOTOS_SOURCE_SUFFIXES = {
    "/uploader/photos/qt/support.py": "photos/qt/support.py",
    "/uploader/photos/qt/ui_mixin.py": "photos/qt/ui_mixin.py",
    "/uploader/photos/qt/link_management.py": "photos/qt/link_management.py",
    "/uploader/photos/qt/actions.py": "photos/qt/actions.py",
    "/uploader/photos/qt/media.py": "photos/qt/media.py",
    "/uploader/photos/tk/workspace/support.py": "photos/tk/workspace/support.py",
    "/uploader/photos/tk/workspace/layout.py": "photos/tk/workspace/layout.py",
    "/uploader/photos/tk/workspace/catalogue.py": "photos/tk/workspace/catalogue.py",
    "/uploader/photos/tk/workspace/cache.py": "photos/tk/workspace/cache.py",
    "/uploader/photos/tk/workspace/details.py": "photos/tk/workspace/details.py",
    "/uploader/photos/tk/workspace/actions.py": "photos/tk/workspace/actions.py",
    "/uploader/photos/tk/viewer/support.py": "photos/tk/viewer/support.py",
    "/uploader/photos/tk/viewer/view.py": "photos/tk/viewer/view.py",
    "/uploader/photos/tk/viewer/queue.py": "photos/tk/viewer/queue.py",
    "/uploader/photos/tk/viewer/image.py": "photos/tk/viewer/image.py",
    "/uploader/photos/tk/viewer/session.py": "photos/tk/viewer/session.py",
    "/uploader/linking/models.py": "linking/models.py",
    "/uploader/linking/media.py": "linking/media.py",
    "/uploader/linking/session.py": "linking/session.py",
}

# Purpose: Keep exception classes to concrete labels used by Photos owners.
# Type: frozenset[str]. Units: exception class names. Scope: Photos diagnostics.
# Consumers: format_safe_photos_failure. Rationale: Discard dynamic class text.
_SAFE_PHOTOS_EXCEPTION_TYPES = frozenset({
    "LinkingError", "LinkingMediaNotCurrent", "LinkingMediaThrottled",
    "LinkingMediaUnavailable",
    "LinkingResponseError", "LinkingRevisionUnsupported", "OSError",
    "RuntimeError", "ValueError", "TypeError", "TimeoutError",
    "ConnectionError", "IndexError", "KeyError", "OverflowError",
    "EOFError", "TclError", "UnidentifiedImageError",
    "DecompressionBombError", "PermissionError", "FileNotFoundError",
    "NotImplementedError", "AssertionError", "PhotosDecodeError",
    "error", "Exception",
})

# Purpose: Retain only local reasons for rejecting an accepted media response.
# Type: frozenset[str]. Units: fixed currentness categories. Scope: Photos errors.
# Consumers: format_safe_photos_failure. Rationale: Never imply an HTTP refusal.
_SAFE_MEDIA_CURRENTNESS_REASONS = frozenset({
    "cancelled", "session_closed", "deadline", "grant_expired",
})

# Purpose: Bound source-defined exception labels retained in support output.
# Type: int. Units: ASCII characters. Scope: one Photos exception label.
# Consumers: format_safe_photos_failure. Rationale: Keep class facts compact.
SAFE_PHOTOS_EXCEPTION_TYPE_MAX_CHARS = 64

# Purpose: Bound dimensions retained in safe image-decoder facts.
# Type: int. Units: pixels per axis. Scope: one Photos decode observation.
# Consumers: format_safe_photos_decode_facts. Rationale: A signed 32-bit axis
# can describe refused headers too; this does not admit those pixels to decode.
SAFE_PHOTOS_DECODE_DIMENSION_MAX = 2_147_483_647

# Purpose: Bound source bytes represented in Photos decoder diagnostics.
# Type: int. Units: bytes. Scope: one linked media body.
# Consumers: format_safe_photos_decode_facts. Rationale: Matches the native
# transport's current 16 MiB cap without importing its session owner.
SAFE_PHOTOS_DECODE_BODY_MAX_BYTES = 16_777_216

# Purpose: Retain the actual rejected body count as well as its smaller budget.
# Type: int. Units: bytes. Scope: numeric decoder diagnostic facts only.
# Consumers: format_safe_photos_decode_facts and is_safe_photos_observation.
# Rationale: A signed 64-bit count covers Python lengths without accepting
# arbitrary text or changing the 16-MiB media admission policy.
SAFE_PHOTOS_DECODE_BODY_COUNT_MAX = 9_223_372_036_854_775_807

# Purpose: Bound the decoded-pixel policy displayed in safe support output.
# Type: int. Units: pixels. Scope: one decoded source raster.
# Consumers: format_safe_photos_decode_facts. Rationale: The current image
# decoder refuses a full RGB conversion above 36 million pixels.
SAFE_PHOTOS_DECODE_PIXEL_MAX = 36_000_000

# Purpose: Bound dimensions rendered in safe decoder summaries.
# Type: int. Units: pixels per axis. Scope: normalized detail image.
# Consumers: format_safe_photos_decode_facts. Rationale: Current detail
# output is bounded to 2048 by 1536 pixels.
SAFE_PHOTOS_DECODE_OUTPUT_AXIS_MAX = 2048

_PhotosDecodeStage = Literal[
    "source-open", "draft", "pixel-check", "source-convert",
    "thumbnail-fallback", "resize",
]
_PhotosDecodeReason = Literal[
    "decode-failed", "pixel-limit", "body-limit", "reduced",
    "preview-fallback",
]
_PhotosImageFormat = Literal[
    "JPEG", "MPO", "PNG", "WEBP", "GIF", "TIFF", "BMP", "OTHER",
]


@dataclass(frozen=True)
class PhotosDecodeFacts:
    """Carry only fixed decoder facts between the worker and safe formatter.

    Args:
        stage (_PhotosDecodeStage): Fixed decoder operation stage.
        reason (_PhotosDecodeReason): Fixed outcome or policy reason.
        image_format (_PhotosImageFormat): Allowlisted Pillow format label.
        source_size (tuple[int, int]): Original width and height, or zeros.
        decoded_size (tuple[int, int]): Decoder dimensions before RGB conversion.
        body_bytes (int): Bounded HTTP body length in bytes.
        pixel_limit (int): Maximum pixels admitted before full RGB conversion.
        output_size (tuple[int, int]): Normalized detail width and height limit.
    """

    stage: _PhotosDecodeStage
    reason: _PhotosDecodeReason
    image_format: _PhotosImageFormat
    source_size: tuple[int, int]
    decoded_size: tuple[int, int]
    body_bytes: int
    pixel_limit: int
    output_size: tuple[int, int]


class PhotosDecodeError(ValueError):
    """Describe a decoder refusal without retaining Pillow text or image data.

    Args:
        facts (PhotosDecodeFacts): Fixed numeric and allowlisted format facts.

    Returns:
        None: The static exception message contains no request or image data.
    """

    def __init__(self, facts: PhotosDecodeFacts) -> None:
        """Initialize a safe decoder refusal.

        Args:
            facts (PhotosDecodeFacts): Safe facts retained for diagnostics.

        Returns:
            None: A static safe message is available to internal callers.
        """
        super().__init__("Photo could not be safely decoded.")
        self.facts = facts


_SAFE_PHOTOS_SHORTCUT_KEYS = frozenset({"f", "F", "F11"})
_SAFE_PHOTOS_SHORTCUT_WIDGETS = frozenset({
    "canvas", "text-entry", "control", "other",
})
_SAFE_PHOTOS_SHORTCUT_REASONS = frozenset({
    "inactive", "text-input", "command-modifier", "toggled",
})
# Purpose: Bound the numeric Tk state while retaining native Windows flags.
# Type: int. Units: event-state bits. Scope: fullscreen support observations.
# Consumers: format_safe_photos_shortcut and is_safe_photos_observation.
# Rationale: Twenty bits include Tk's logical Alt and extended-key flags.
_SAFE_PHOTOS_SHORTCUT_STATE_MAX = 0x000FFFFF

# Purpose: Bound every retained non-failure Photos observation.
# Type: int. Units: characters. Scope: one copied/logged observation.
# Consumers: is_safe_photos_observation.
# Rationale: 256 covers finite labels, dimensions and 64-bit counters.
SAFE_PHOTOS_OBSERVATION_MAX_CHARS = 256
_SAFE_PHOTOS_SHORTCUT_PATTERN = re.compile(
    r"shortcut key=(f|F|F11) state=0x([0-9a-f]{1,5}) "
    r"widget=(canvas|text-entry|control|other) visible=([01]) "
    r"fullscreen=([01])->([01]) "
    r"reason=(inactive|text-input|command-modifier|toggled)"
)
_SAFE_PHOTOS_DECODE_OBSERVATION_PATTERN = re.compile(
    r"decode stage=(source-open|draft|pixel-check|source-convert|"
    r"thumbnail-fallback|resize) reason=(decode-failed|pixel-limit|body-limit|"
    r"reduced|preview-fallback) format=(JPEG|MPO|PNG|WEBP|GIF|TIFF|BMP|OTHER) "
    r"source=([0-9]{1,10})x([0-9]{1,10}) "
    r"decoded=([0-9]{1,10})x([0-9]{1,10}) "
    r"body_bytes=([0-9]{1,19}) max_bytes=([0-9]{1,8}) "
    r"max_pixels=([0-9]{1,8}) "
    r"max_size=([0-9]{1,4})x([0-9]{1,4})"
)


def format_safe_photos_shortcut(
    key: str, state: int, widget: str, visible: bool,
    fullscreen_before: bool, fullscreen_after: bool, reason: str,
) -> str | None:
    """Format one allowlisted fullscreen-key observation for copied support.

    Args:
        key (str): F, shifted F, or F11 keysym from the local event binding.
        state (int): Bounded Tk modifier-state bitmask.
        widget (str): Fixed widget category, never a widget path or title.
        visible (bool): Whether the lightbox was visible at dispatch.
        fullscreen_before (bool): Fullscreen state before dispatch.
        fullscreen_after (bool): Fullscreen state after dispatch.
        reason (str): Fixed outcome or rejection category.

    Returns:
        str | None: Safe compact trace, or None when any field is invalid.
    """
    if (type(key) is not str or key not in _SAFE_PHOTOS_SHORTCUT_KEYS
            or type(state) is not int
            or not 0 <= state <= _SAFE_PHOTOS_SHORTCUT_STATE_MAX
            or type(widget) is not str
            or widget not in _SAFE_PHOTOS_SHORTCUT_WIDGETS
            or type(visible) is not bool
            or type(fullscreen_before) is not bool
            or type(fullscreen_after) is not bool
            or type(reason) is not str
            or reason not in _SAFE_PHOTOS_SHORTCUT_REASONS):
        return None
    return (
        f"shortcut key={key} state=0x{state:x} widget={widget} "
        f"visible={int(visible)} fullscreen={int(fullscreen_before)}->"
        f"{int(fullscreen_after)} reason={reason}"
    )


def format_safe_photos_decode_facts(
    facts: PhotosDecodeFacts | None,
) -> str | None:
    """Format validated decoder dimensions and fixed limits without raw text.

    Args:
        facts (PhotosDecodeFacts | None): Candidate record of finite stage,
            reason, format, dimensions and policy counters, or absent facts.
            Every field is revalidated before output.

    Returns:
        str | None: Bounded numeric summary, or None for invalid fact shapes.
    """
    if type(facts) is not PhotosDecodeFacts:
        return None
    stage = getattr(facts, 'stage', None)
    reason = getattr(facts, 'reason', None)
    image_format = getattr(facts, 'image_format', None)
    body_bytes = getattr(facts, 'body_bytes', None)
    pixel_limit = getattr(facts, 'pixel_limit', None)
    sizes = (
        getattr(facts, 'source_size', None),
        getattr(facts, 'decoded_size', None),
        getattr(facts, 'output_size', None),
    )
    if any(type(size) is not tuple or len(size) != 2 for size in sizes):
        return None
    source_width, source_height = sizes[0]
    decoded_width, decoded_height = sizes[1]
    output_width, output_height = sizes[2]
    dimensions = (
        source_width, source_height, decoded_width, decoded_height,
        output_width, output_height,
    )
    if (any(type(value) is not int or value < 0
            or value > SAFE_PHOTOS_DECODE_DIMENSION_MAX
            for value in dimensions)
            or type(stage) is not str
            or stage not in {
                "source-open", "draft", "pixel-check", "source-convert",
                "thumbnail-fallback", "resize",
            }
            or type(reason) is not str
            or reason not in {
                "decode-failed", "pixel-limit", "body-limit", "reduced",
                "preview-fallback",
            }
            or type(image_format) is not str
            or image_format not in {
                "JPEG", "MPO", "PNG", "WEBP", "GIF", "TIFF", "BMP", "OTHER",
            }
            or type(body_bytes) is not int
            or not 0 <= body_bytes <= SAFE_PHOTOS_DECODE_BODY_COUNT_MAX
            or type(pixel_limit) is not int
            or not 0 < pixel_limit <= SAFE_PHOTOS_DECODE_PIXEL_MAX
            or not 0 < output_width <= SAFE_PHOTOS_DECODE_OUTPUT_AXIS_MAX
            or not 0 < output_height <= SAFE_PHOTOS_DECODE_OUTPUT_AXIS_MAX):
        return None
    return (
        f"decode stage={stage} reason={reason} "
        f"format={image_format} source={source_width}x{source_height} "
        f"decoded={decoded_width}x{decoded_height} "
        f"body_bytes={body_bytes} max_bytes={SAFE_PHOTOS_DECODE_BODY_MAX_BYTES} "
        f"max_pixels={pixel_limit} "
        f"max_size={output_width}x{output_height}"
    )


def is_safe_photos_observation(summary: str) -> bool:
    """Validate a bounded shortcut or decoder observation before retention.

    Args:
        summary (str): Compact trace candidate from the native viewer owner.

    Returns:
        bool: True only when the full line matches one finite safe grammar.
    """
    if (type(summary) is not str
            or len(summary) > SAFE_PHOTOS_OBSERVATION_MAX_CHARS):
        return False
    shortcut = _SAFE_PHOTOS_SHORTCUT_PATTERN.fullmatch(summary)
    if shortcut is not None:
        return int(shortcut.group(2), 16) <= _SAFE_PHOTOS_SHORTCUT_STATE_MAX
    decoded = _SAFE_PHOTOS_DECODE_OBSERVATION_PATTERN.fullmatch(summary)
    if decoded is None:
        return False
    if int(decoded.group(9)) != SAFE_PHOTOS_DECODE_BODY_MAX_BYTES:
        return False
    # The full grammar establishes these finite labels before the casts.
    facts = PhotosDecodeFacts(
        cast(_PhotosDecodeStage, decoded.group(1)),
        cast(_PhotosDecodeReason, decoded.group(2)),
        cast(_PhotosImageFormat, decoded.group(3)),
        (int(decoded.group(4)), int(decoded.group(5))),
        (int(decoded.group(6)), int(decoded.group(7))),
        int(decoded.group(8)), int(decoded.group(10)),
        (int(decoded.group(11)), int(decoded.group(12))),
    )
    return format_safe_photos_decode_facts(facts) == summary


def format_safe_photos_failure(
    phase: str, kind: str, error: Exception,
) -> str:
    """Format allowlisted Photos failure facts without raw exception text.

    Args:
        phase (str): Operation phase reduced to the fixed safe allowlist.
        kind (str): Fixed operation label, reduced to a known safe value.
        error (Exception): Caught failure whose message is never retained.

    Returns:
        str: Bounded phase, exception class, owned source site and validated
            response facts or local currentness reason when supplied safely.
    """
    safe_phase = phase if phase in _SAFE_PHOTOS_PHASES else "media-fetch"
    safe_kind = (
        kind if kind in _SAFE_PHOTOS_DIAGNOSTIC_KINDS else "other"
    )
    site = safe_photos_error_site(error)
    candidate_type = type(error).__name__
    error_type = (
        candidate_type
        if (candidate_type in _SAFE_PHOTOS_EXCEPTION_TYPES
            and candidate_type.isascii()
            and candidate_type.isidentifier()
            and len(candidate_type) <= SAFE_PHOTOS_EXCEPTION_TYPE_MAX_CHARS)
        else "OtherError"
    )
    response = ""

    if isinstance(error, LinkingMediaNotCurrent):
        reason = getattr(error, "currentness_reason", None)
        if (type(reason) is str
                and reason in _SAFE_MEDIA_CURRENTNESS_REASONS):
            response = f" currentness={reason}"
    elif isinstance(error, LinkingResponseError):
        try:
            validated = LinkingResponseError(
                error.phase, error.route, error.status,
                error.content_kind, error.reason,
                media_policy_facts=error.media_policy_facts,
                transport_step=error.transport_step,
            )
        except (AttributeError, TypeError, ValueError):
            try:
                validated = LinkingResponseError(
                    error.phase, error.route, error.status,
                    error.content_kind, error.reason,
                )
            except (AttributeError, TypeError, ValueError):
                validated = None
        if validated is not None:
            response = " " + validated.safe_summary
    if isinstance(error, PhotosDecodeError):
        decode_facts = format_safe_photos_decode_facts(
            getattr(error, "facts", None),
        )
        if decode_facts is not None:
            response += " " + decode_facts
    return (
        f"phase={safe_phase} kind={safe_kind} error_type={error_type} "
        f"site={site}{response}"
    )


def safe_photos_error_site(error: Exception) -> str:
    """Return only a whitelisted Python source basename and owned location.

    Args:
        error (Exception): Caught worker or Tk-application failure.

    Returns:
        str: Safe basename/function/line label, or the fixed value ``unknown``.
    """
    for frame in reversed(traceback.extract_tb(error.__traceback__)):
        source_path = Path(frame.filename).as_posix().lower()
        source = next((label for suffix, label in _SAFE_PHOTOS_SOURCE_SUFFIXES.items()
                       if source_path.endswith(suffix)), None)
        if source is None:
            basename = os.path.basename(frame.filename)
            if basename in _SAFE_PHOTOS_SOURCE_FILES:
                source = basename
        if source is not None and frame.name.isidentifier() and frame.lineno > 0:
            return f"{source}:{frame.name}:{frame.lineno}"
    return "unknown"


def redact_text(text: str, secrets: Iterable[str] = (), redact_paths: bool = True) -> str:
    """Redact configured secrets and obvious credential assignments from text.

    Args:
        text (str): Source text that may contain credentials or local paths.
        secrets (Iterable[str]): Exact sensitive strings to replace.
        redact_paths (bool): Whether to mask Windows paths and the user profile.

    Returns:
        str: Text with configured secrets, credential assignments and optional
            local path values replaced by safe markers.
    """
    result = str(text)
    for secret in secrets:
        value = str(secret or "")
        if value:
            result = result.replace(value, "[REDACTED]")
    result = _SECRET_RE.sub(lambda match: match.group(1) + "=[REDACTED]", result)
    if redact_paths:
        result = re.sub(r"(?i)\b[A-Z]:\\[^\r\n\t]+", "[LOCAL PATH]", result)
        home = str(Path.home())
        if home:
            result = result.replace(home, "[USER PROFILE]")
    return result
