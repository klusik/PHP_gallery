# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/profile_schema.py
# Module Type: Overlay profile schema
# Purpose: Validate persistent overlay layouts and migrate prior configurations.
# Responsibilities: Enforce stable identities, hierarchy, and safe renderer inputs.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import json
import re
from copy import deepcopy
from dataclasses import dataclass, field
from typing import cast
from uuid import UUID, uuid4

from ..models import JsonValue
from .transport import DEFAULT_PORT

JsonObject = dict[str, JsonValue]

# Current format stores profile placement with each profile and keyed folders.
# Type: int. Units: schema version. Scope: profile documents and archives.
# Consumers: ProfileDocument. Rationale: migrate the early placement table.
SCHEMA_VERSION = 2
LEGACY_SCHEMA_VERSION = 1

# History keeps a small number of independently restorable publications.
# Type: int. Units: versions per profile. Scope: published layout history.
# Consumers: ProfileDocument and OverlayProfileStore.
# Rationale: retain recent layout changes within local storage budgets.
HISTORY_LIMIT = 10

# Bound authored payloads and keep room for telemetry under transport limits.
# Type: int. Units: bytes. Scope: one profile and one profile library.
# Consumers: normalize_profile, ProfileDocument, and profile archive validation.
# Rationale: bound render updates and local reads before parsing or decoding.
MAX_PROFILE_BYTES = 512 * 1024
MAX_DOCUMENT_BYTES = 8 * 1024 * 1024

# Bound hierarchy and renderer work by count without imposing a nesting depth.
# Type: int. Units: records. Scope: library and one profile respectively.
# Consumers: ProfileDocument and normalize_profile.
# Rationale: keep tree operations, publication and drag handling responsive.
MAX_LIBRARY_RECORDS = 4096
MAX_LAYOUT_ELEMENTS = 256

# Admit small descriptive strings and bounded multiline composition text.
# Type: int. Units: Unicode characters. Scope: names and static widget text.
# Consumers: name and normalize_settings.
# Rationale: keep the profile tree legible and source payloads bounded.
MAX_NAME_LENGTH = 120
MAX_TEXT_LENGTH = 2048

# Keep virtual pixel values in a browser-supported range.
# Type: int. Units: virtual pixels. Scope: canvas, positions and style metrics.
# Consumers: normalize_profile, normalize_element and normalize_style.
# Rationale: support portrait and large canvases while bounding layout geometry.
MAX_CANVAS_SIZE = 16384
MAX_POSITION = 32768
MAX_STYLE_SIZE = 1024
DEFAULT_CANVAS_WIDTH = 1920
DEFAULT_CANVAS_HEIGHT = 1080

# Expose live settings only on valid local TCP ports.
# Type: int. Units: TCP port number. Scope: local overlay settings.
# Consumers: normalize_settings_for_service.
# Rationale: TCP port zero would silently choose an unstable URL.
MAX_TCP_PORT = 65535

# Restrained motion defaults and limits apply to all widget instances.
# Type: int and float. Units: milliseconds and overshoot ratio.
# Scope: profile transitions. Consumers: normalize_transitions and renderer.
# Rationale: keep ordinary phase changes quick and previews recoverable.
DEFAULT_TRANSITION_MS = 500
MAX_TRANSITION_MS = 10000
MAX_OVERSHOOT = 0.2
DEFAULT_OVERSHOOT = 0.06
EASINGS = frozenset({"spring", "linear", "ease", "ease-in", "ease-out", "ease-in-out"})
DEFAULT_TRANSITIONS: JsonObject = {
    "fade_in_ms": DEFAULT_TRANSITION_MS,
    "fade_out_ms": DEFAULT_TRANSITION_MS,
    "move_ms": DEFAULT_TRANSITION_MS,
    "easing": "spring",
    "overshoot": DEFAULT_OVERSHOOT,
}

# Bound widget-specific user controls with the same unit contract as the UI.
# Type: int and float. Units: scale ratio and seconds.
# Scope: map scale and temporary landing panel duration.
# Consumers: normalize_settings and renderer.
# Rationale: preserve legibility and avoid layouts that obscure the next phase.
MIN_MAP_ZOOM = 0.1
MAX_MAP_ZOOM = 50
MAX_LANDING_SECONDS = 600

# Font weight values are the browser-supported numeric CSS range.
# Type: int. Units: CSS font weight. Scope: profile, group and widget styling.
# Consumers: normalize_style. Rationale: validate a direct renderer property.
MAX_FONT_WEIGHT = 1000

PHASES = (
    "unknown", "preflight", "taxi", "takeoff", "climb", "cruise", "descent",
    "approach", "landing", "parked",
)
WIDGET_KINDS = (
    "flight", "departure", "destination", "aircraft", "callsign", "airline",
    "altitude", "agl", "ias", "ground_speed", "mach", "vertical_speed", "heading",
    "track", "phase", "flight_time", "progress", "eta", "remaining_time",
    "remaining_distance", "temperature", "wind", "text", "image", "separator",
    "shape", "map", "landing", "statistics",
)
DIGEST = re.compile(r"[0-9a-f]{64}")
CSS_COLOR = re.compile(r"#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})")
CSS_FONT = re.compile(r"""[\w ,.'"-]+""")
STYLE_SIZES = frozenset({"padding", "spacing", "border_width", "radius"})
STYLE_COLORS = frozenset({"color", "background", "border_color"})
STYLE_UNITS = frozenset({"aviation", "metric"})
MAP_COLORS = frozenset({"planned_color", "flown_color", "aircraft_color"})
MAP_VISIBILITY = frozenset({"show_planned", "show_flown", "show_aircraft"})


def json_bytes(value: JsonObject) -> bytes:
    """Encode complete standard JSON for an atomic publication.

    Args:
        value (JsonObject): Validated string-keyed profile or library fields.
    Returns:
        bytes: Compact UTF-8 bytes with finite numbers.
    """
    return json.dumps(
        value, ensure_ascii=False, allow_nan=False, separators=(",", ":"),
    ).encode("utf-8")


def _unique_pairs(pairs: list[tuple[str, JsonValue]]) -> JsonObject:
    """Keep JSON object identity and setting keys unambiguous.

    Args:
        pairs (list[tuple[str, JsonValue]]): Original key and value pairs.
    Returns:
        JsonObject: Mapping with one value per key.
    Raises:
        ValueError: A key appears more than once.
    """
    fields = dict(pairs)
    if len(fields) != len(pairs):
        raise ValueError("Overlay JSON contains a repeated key.")
    return fields


def _reject_json_constant(value: str) -> JsonValue:
    """Reject the parser's nonstandard floating-point extensions.

    Args:
        value (str): Nonfinite token present in stored JSON.
    Returns:
        JsonValue: No value is produced for an invalid token.
    Raises:
        ValueError: The token is outside the JSON number grammar.
    """
    raise ValueError(f"Invalid overlay JSON number {value}.")


def parse_json(raw: bytes) -> JsonObject:
    """Decode bounded overlay metadata and enforce a single root object.

    Args:
        raw (bytes): UTF-8 document or archive manifest bytes.
    Returns:
        JsonObject: Parsed root after duplicate-key validation.
    Raises:
        ValueError: Data exceeds the limit or is invalid JSON.
    """
    if len(raw) > MAX_DOCUMENT_BYTES:
        raise ValueError("The overlay profile document is too large.")
    try:
        return object_fields(json.loads(
            raw.decode("utf-8"), object_pairs_hook=_unique_pairs,
            parse_constant=_reject_json_constant,
        ))
    except RecursionError as error:
        raise ValueError("The overlay profile document is too deeply encoded.") from error


def object_fields(value: JsonValue) -> JsonObject:
    """Require a JSON object with string property names.

    Args:
        value (JsonValue): Decoded document fragment.
    Returns:
        JsonObject: Object retaining the supplied keys and values.
    """
    if not isinstance(value, dict) or any(not isinstance(key, str) for key in value):
        raise ValueError("Expected an overlay object.")
    return value


def array_items(value: JsonValue) -> list[JsonValue]:
    """Require a JSON array at a layout or history boundary.

    Args:
        value (JsonValue): Decoded collection.
    Returns:
        list[JsonValue]: Incoming ordered elements.
    """
    if not isinstance(value, list):
        raise ValueError("Expected an overlay array.")
    return value


def identity(value: JsonValue) -> str:
    """Read an exact canonical identifier used by stable Browser Source URLs.

    Args:
        value (JsonValue): Candidate UUID text.
    Returns:
        str: Lowercase, hyphenated UUID.
    """
    if not isinstance(value, str):
        raise ValueError("Invalid overlay identity.")
    try:
        canonical = str(UUID(value))
    except ValueError as error:
        raise ValueError("Invalid overlay identity.") from error
    if canonical != value:
        raise ValueError("Invalid overlay identity.")
    return canonical


def optional_identity(value: JsonValue) -> str | None:
    """Read a reference to a folder or group with null meaning the root.

    Args:
        value (JsonValue): Candidate UUID text or null.
    Returns:
        str | None: Canonical UUID or the root value.
    """
    return None if value is None else identity(value)


def text_field(value: JsonValue, max_length: int, multiline: bool = False) -> str:
    """Validate plain Unicode content without passing control characters.

    Args:
        value (JsonValue): Text entered by the operator or read from storage.
        max_length (int): Inclusive Unicode character limit for this field.
        multiline (bool): Allow line breaks and tabs in widget composition text.
    Returns:
        str: Safe plain text preserving its spacing.
    """
    if not isinstance(value, str) or len(value) > max_length:
        raise ValueError("Invalid overlay text.")
    if any(ord(char) < 32 and (not multiline or char not in "\n\r\t") for char in value):
        raise ValueError("Invalid overlay text.")
    if any(0xD800 <= ord(char) <= 0xDFFF for char in value):
        raise ValueError("Invalid overlay text.")
    return value


def name_field(value: JsonValue) -> str:
    """Return a trimmed, nonempty name for a reusable overlay object.

    Args:
        value (JsonValue): Folder, profile or element display name.
    Returns:
        str: Validated human-readable name.
    """
    name = text_field(value, MAX_NAME_LENGTH).strip()
    if not name:
        raise ValueError("Enter a name for the overlay item.")
    return name


def number_field(
    value: JsonValue, low: float, high: float, *, integral: bool = False,
) -> int | float:
    """Accept a bounded finite JSON number and exclude Boolean substitutes.

    Args:
        value (JsonValue): Candidate value in the property's documented units.
        low (float): Inclusive minimum.
        high (float): Inclusive maximum.
        integral (bool): Require an integer value.
    Returns:
        int | float: Validated numeric value without quantization.
    """
    allowed_types = (int,) if integral else (int, float)
    if type(value) not in allowed_types or not low <= value <= high:
        raise ValueError("An overlay value is outside its supported range.")
    return value


def flag(value: JsonValue) -> bool:
    """Require an explicit Boolean for overlay control properties.

    Args:
        value (JsonValue): Candidate service, visibility or lock flag.
    Returns:
        bool: Validated Boolean.
    """
    if not isinstance(value, bool):
        raise ValueError("Invalid overlay flag.")
    return value


def choice(value: JsonValue, allowed: frozenset[str] | tuple[str, ...]) -> str:
    """Match one exact supported option from the profile wire vocabulary.

    Args:
        value (JsonValue): Stored option.
        allowed (frozenset[str] | tuple[str, ...]): Supported string values.
    Returns:
        str: Validated option string.
    """
    if not isinstance(value, str) or value not in allowed:
        raise ValueError("Unsupported overlay option.")
    return value


def color_field(value: JsonValue) -> str:
    """Validate a direct color value for an overlay surface or map layer.

    Args:
        value (JsonValue): Hexadecimal color or transparent.
    Returns:
        str: Literal CSS color with no external resource reference.
    """
    if not isinstance(value, str) or (
        value != "transparent" and not CSS_COLOR.fullmatch(value)
    ):
        raise ValueError("Use a hexadecimal overlay color.")
    return value


def revision_field(value: JsonValue) -> int:
    """Read a local publication counter.

    Args:
        value (JsonValue): Version number stored on a profile.
    Returns:
        int: Nonnegative revision counter.
    """
    if type(value) is not int or value < 0:
        raise ValueError("Invalid overlay revision.")
    return value


def normalize_style(value: JsonValue) -> JsonObject:
    """Validate a sparse set of user-controlled presentation properties.

    Args:
        value (JsonValue): Theme, group or widget style fields.
    Returns:
        JsonObject: Validated scalar style overrides.
    """
    result: JsonObject = {}
    for key, raw in object_fields(value).items():
        if key in STYLE_COLORS:
            raw = color_field(raw)
        elif key in STYLE_SIZES or key == "font_size":
            raw = number_field(raw, int(key == "font_size"), MAX_STYLE_SIZE)
        elif key == "font_family":
            raw = text_field(raw, MAX_NAME_LENGTH)
            if not CSS_FONT.fullmatch(raw):
                raise ValueError("Invalid overlay font family.")
        elif key == "font_weight":
            if isinstance(raw, str) and raw.isascii() and raw.isdecimal():
                raw = int(raw)
            if isinstance(raw, str):
                raw = choice(raw, ("normal", "bold", "lighter", "bolder"))
            else:
                raw = number_field(raw, 1, MAX_FONT_WEIGHT, integral=True)
        elif key == "units":
            raw = choice(raw, STYLE_UNITS)
        elif key == "opacity":
            raw = number_field(raw, 0, 1)
        else:
            raise ValueError("Unknown overlay styling property.")
        result[key] = raw
    return result


def normalize_settings(value: JsonValue, kind: str) -> JsonObject:
    """Validate widget options and admit only internal raster references.

    Args:
        value (JsonValue): Sparse generic or kind-specific widget fields.
        kind (str): Validated overlay widget kind.
    Returns:
        JsonObject: Safe text, flags, numbers and options for that widget kind.
    """
    result: JsonObject = {}
    for key, raw in object_fields(value).items():
        if key == "label":
            raw = text_field(raw, MAX_NAME_LENGTH)
        elif key == "hide_unavailable":
            raw = flag(raw)
        elif kind == "text" and key == "text":
            raw = text_field(raw, MAX_TEXT_LENGTH, multiline=True)
        elif kind == "image" and key == "asset":
            if raw is not None and (not isinstance(raw, str) or not DIGEST.fullmatch(raw)):
                raise ValueError("Invalid overlay image reference.")
        elif kind == "map" and key == "framing":
            raw = choice(raw, ("route", "follow"))
        elif kind == "map" and key == "zoom_mode":
            raw = choice(raw, ("auto", "fixed"))
        elif kind == "map" and key == "zoom":
            raw = number_field(raw, MIN_MAP_ZOOM, MAX_MAP_ZOOM)
        elif kind == "map" and key == "orientation":
            raw = choice(raw, ("north", "track"))
        elif kind == "map" and key in MAP_COLORS:
            raw = color_field(raw)
        elif kind == "map" and key in MAP_VISIBILITY:
            raw = flag(raw)
        elif kind == "landing" and key == "duration":
            raw = number_field(raw, 1, MAX_LANDING_SECONDS)
        else:
            raise ValueError("Unknown overlay widget option.")
        result[key] = raw
    return result


def normalize_transitions(value: JsonValue) -> JsonObject:
    """Fill omitted motion defaults and validate explicit transition options.

    Args:
        value (JsonValue): Profile animation fields.
    Returns:
        JsonObject: Complete fade, move, easing and overshoot settings.
    """
    result = DEFAULT_TRANSITIONS.copy()
    for key, raw in object_fields(value).items():
        if key in {"fade_in_ms", "fade_out_ms", "move_ms"}:
            raw = number_field(raw, 0, MAX_TRANSITION_MS, integral=True)
        elif key == "easing":
            raw = choice(raw, EASINGS)
        elif key == "overshoot":
            raw = number_field(raw, 0, MAX_OVERSHOOT)
        else:
            raise ValueError("Unknown overlay transition property.")
        result[key] = raw
    return result


def normalize_element(
    value: JsonValue, kind: str | None, *, override: bool = False,
) -> JsonObject:
    """Validate layout fields, preserving sparse phase inheritance.

    Args:
        value (JsonValue): Element record or phase override fields.
        kind (str | None): Widget kind or None for a group.
        override (bool): Preserve only explicitly overridden properties.
    Returns:
        JsonObject: Validated element or sparse override object.
    """
    raw = object_fields(value)
    result: JsonObject = {}
    if not override:
        result.update(
            id=identity(raw.get("id")),
            name=name_field(raw.get("name", kind or "Group")),
            group_id=optional_identity(raw.get("group_id")),
            x=0, y=0, visible=True, locked=False, style={},
        )
        if kind is not None:
            result.update(kind=kind, settings={})
            if "width" not in raw or "height" not in raw:
                raise ValueError("An overlay widget requires width and height.")
    for key, item in raw.items():
        if not override and key in {"id", "kind", "name", "group_id"}:
            continue
        if key in {"x", "y"}:
            item = number_field(item, -MAX_POSITION, MAX_POSITION)
        elif key in {"width", "height"} and kind is not None:
            item = number_field(item, 1, MAX_CANVAS_SIZE)
        elif key in {"locked", "visible"}:
            item = flag(item)
        elif key == "style":
            item = normalize_style(item)
        elif key == "settings" and kind is not None:
            item = normalize_settings(item, kind)
        else:
            raise ValueError("Unknown overlay layout property.")
        result[key] = item
    return result


def require_forest(parents: dict[str, str | None]) -> None:
    """Verify all parent references and reject any cycle without recursion.

    Args:
        parents (dict[str, str | None]): Record UUIDs and their parent UUIDs or null.
    Returns:
        None: Every record resolves to a valid root.
    Raises:
        ValueError: Invalid parent or a cycle is encountered.
    """
    validated: set[str] = set()
    for key in parents:
        path: set[str] = set()
        current = key
        while current is not None and current not in validated:
            if current in path or current not in parents:
                raise ValueError("Invalid or cyclic overlay hierarchy.")
            path.add(current)
            current = parents[current]
        validated.update(path)


def normalize_profile(value: JsonValue) -> JsonObject:
    """Return a detached profile with valid identities and renderer fields.

    Args:
        value (JsonValue): One persisted, imported or proposed overlay profile.
    Returns:
        JsonObject: Canonical profile with ordered widgets and sparse overrides.
    """
    raw = object_fields(value)
    group_rows = array_items(raw.get("groups", []))
    widget_rows = array_items(raw.get("widgets", []))
    if len(group_rows) + len(widget_rows) > MAX_LAYOUT_ELEMENTS:
        raise ValueError("This overlay profile has too many elements.")
    groups = [
        normalize_element(group, None) for group in group_rows
    ]
    widgets = [
        normalize_element(widget, choice(object_fields(widget).get("kind"), WIDGET_KINDS))
        for widget in widget_rows
    ]
    by_id = {identity(item["id"]): item for item in groups + widgets}
    if len(by_id) != len(groups) + len(widgets):
        raise ValueError("An overlay element identity is repeated.")
    parents = {
        identity(item["id"]): optional_identity(item["group_id"]) for item in groups
    }
    require_forest(parents)
    for widget in widgets:
        group_id = widget["group_id"]
        if group_id is not None and group_id not in parents:
            raise ValueError("An overlay widget belongs to a missing group.")
    overrides: JsonObject = {}
    for phase, elements in object_fields(raw.get("overrides", {})).items():
        choice(phase, PHASES)
        overrides[phase] = {}
        for element_id, properties in object_fields(elements).items():
            if element_id not in by_id:
                raise ValueError("An overlay override refers to a missing element.")
            kind = cast(str | None, by_id[element_id].get("kind"))
            object_fields(overrides[phase])[element_id] = normalize_element(
                properties, kind, override=True,
            )
    result: JsonObject = {
        "id": identity(raw.get("id")),
        "name": name_field(raw.get("name")),
        "folder_id": optional_identity(raw.get("folder_id")),
        "width": number_field(raw.get("width"), 1, MAX_CANVAS_SIZE, integral=True),
        "height": number_field(raw.get("height"), 1, MAX_CANVAS_SIZE, integral=True),
        "theme": normalize_style(raw.get("theme", {})),
        "widgets": widgets,
        "groups": groups,
        "overrides": overrides,
        "transitions": normalize_transitions(raw.get("transitions", {})),
        "revision": revision_field(raw.get("revision", 0)),
    }
    if raw.keys() - result.keys():
        raise ValueError("Unknown overlay profile property.")
    if len(json_bytes(result)) > MAX_PROFILE_BYTES:
        raise ValueError("This overlay profile is too large.")
    return result


def normalize_service_settings(value: JsonValue) -> JsonObject:
    """Validate opt-in networking settings independently of a profile.

    Args:
        value (JsonValue): Local enabled flag and loopback port.
    Returns:
        JsonObject: Complete enabled and port fields.
    """
    raw = object_fields(value)
    if raw.keys() - {"enabled", "port"}:
        raise ValueError("Unknown overlay service setting.")
    return {
        "enabled": flag(raw.get("enabled", False)),
        "port": number_field(raw.get("port", DEFAULT_PORT), 1, MAX_TCP_PORT, integral=True),
    }


def profile_elements(profile: JsonObject) -> list[JsonObject]:
    """Enumerate the widget and group records owned by a validated profile.

    Args:
        profile (JsonObject): Canonical complete profile.
    Returns:
        list[JsonObject]: References to all elements in that profile.
    """
    return [
        object_fields(element)
        for group in ("widgets", "groups")
        for element in array_items(profile[group])
    ]


def _fit_element(
    entry: JsonObject, scale: float, offset: tuple[float, float],
) -> None:
    """Scale only authored geometry and pixel lengths in a layout record.

    Args:
        entry (JsonObject): Base element or sparse phase override to update.
        scale (float): Uniform ratio for both axes.
        offset (tuple[float, float]): Centering offset for root-level positions.
    Returns:
        None: Updates existing fields in place without materializing overrides.
    """
    for key, shift in zip(("x", "y"), offset):
        if key in entry:
            entry[key] = max(-MAX_POSITION, min(MAX_POSITION, entry[key] * scale + shift))
    for key in ("width", "height"):
        if key in entry:
            entry[key] = max(1, min(MAX_CANVAS_SIZE, entry[key] * scale))
    _fit_style(entry.get("style", {}), scale)


def _fit_style(style: JsonObject, scale: float) -> None:
    """Scale authored pixel lengths while preserving inherited style fields.

    Args:
        style (JsonObject): Mutable style or theme fields for one layout scope.
        scale (float): Uniform geometry ratio.
    Returns:
        None: Scales font size, padding, spacing, border width and radius.
    """
    for key in (STYLE_SIZES | {"font_size"}) & style.keys():
        style[key] = max(int(key == "font_size"), min(MAX_STYLE_SIZE, style[key] * scale))


def resize_canvas(profile: JsonObject, width: int, height: int, fit: bool) -> JsonObject:
    """Resize one canvas with an optional centered, uniform layout transform.

    Args:
        profile (JsonObject): Complete validated profile layout.
        width (int): New width in canvas pixels.
        height (int): New height in canvas pixels.
        fit (bool): Scale the layout to fit both axes and center the result.
    Returns:
        JsonObject: Detached profile retaining identities, visibility, locks
            and sparse phase inheritance.
    """
    width = number_field(width, 1, MAX_CANVAS_SIZE, integral=True)
    height = number_field(height, 1, MAX_CANVAS_SIZE, integral=True)
    result = deepcopy(profile)
    old_width, old_height = profile["width"], profile["height"]
    result.update(width=width, height=height)
    if not fit or (width, height) == (old_width, old_height):
        return result
    scale = min(width / old_width, height / old_height)
    center = ((width - old_width * scale) / 2, (height - old_height * scale) / 2)
    offsets = {}
    for entry in profile_elements(result):
        offset = (0.0, 0.0) if entry.get("group_id") else center
        offsets[entry["id"]] = offset
        _fit_element(entry, scale, offset)
    for phase in result["overrides"].values():
        for key, override in phase.items():
            _fit_element(override, scale, offsets[key])
    _fit_style(result["theme"], scale)
    return result


def canvas_has_overflow(profile: JsonObject) -> bool:
    """Check canvas bounds in the base layout and every authored phase.

    Args:
        profile (JsonObject): Complete validated composition with local positions.
    Returns:
        bool: Whether any widget extends outside the canvas, including hidden
            widgets that could become visible in another phase.
    """
    for phase in ({}, *profile["overrides"].values()):
        groups = {item["id"]: {**item, **phase.get(item["id"], {})} for item in profile["groups"]}
        for base in profile["widgets"]:
            widget = {**base, **phase.get(base["id"], {})}
            x, y = widget["x"], widget["y"]
            parent_id = widget.get("group_id")
            while parent_id is not None:
                parent = groups[parent_id]
                x += parent["x"]
                y += parent["y"]
                parent_id = parent.get("group_id")
            if (
                x < 0 or y < 0 or x + widget["width"] > profile["width"]
                or y + widget["height"] > profile["height"]
            ):
                return True
    return False


def _asset_settings(profile: JsonObject) -> list[JsonObject]:
    """Find image settings that may carry base or phase-specific assets.

    Args:
        profile (JsonObject): Validated complete profile.
    Returns:
        list[JsonObject]: Mutable image settings present in the profile.
    """
    images = {
        identity(item["id"]): item
        for item in profile_elements(profile) if item.get("kind") == "image"
    }
    settings = [object_fields(item["settings"]) for item in images.values()]
    for phase in object_fields(profile["overrides"]).values():
        settings.extend(
            object_fields(object_fields(override).get("settings", {}))
            for key, override in object_fields(phase).items() if key in images
        )
    return settings


def asset_references(profile: JsonObject) -> set[str]:
    """Collect assets cited by base layouts or their phase variants.

    Args:
        profile (JsonObject): Validated complete profile.
    Returns:
        set[str]: SHA-256 digests of referenced portable PNG bytes.
    """
    return {
        entry["asset"] for entry in _asset_settings(profile)
        if isinstance(entry.get("asset"), str)
    }


def replace_asset_references(profile: JsonObject, remap: dict[str, str]) -> None:
    """Apply validated archive asset conversion to one owned profile.

    Args:
        profile (JsonObject): Detached validated profile to be imported.
        remap (dict[str, str]): Archive digest to sanitized local digest.
    Returns:
        None: Replaces each base and phase-specific image reference in place.
    """
    for entry in _asset_settings(profile):
        digest = entry.get("asset")
        if isinstance(digest, str):
            entry["asset"] = remap[digest]


@dataclass
class ProfileDocument:
    """Hold an isolated library snapshot and all associated local work."""

    profiles: dict[str, JsonObject] = field(default_factory=dict)
    folders: dict[str, JsonObject] = field(default_factory=dict)
    selected: str | None = None
    settings: JsonObject = field(
        default_factory=lambda: {"enabled": False, "port": DEFAULT_PORT},
    )
    drafts: dict[str, JsonObject] = field(default_factory=dict)
    history: dict[str, list[JsonObject]] = field(default_factory=dict)

    @classmethod
    def from_json(
        cls, value: JsonObject, *, recover_local: bool = False,
    ) -> "ProfileDocument":
        """Read a library, migrating legacy placement and repairing optional local fields.

        Args:
            value (JsonObject): Parsed durable state or archive profile document.
            recover_local (bool): Repair unusable selection and output settings
                in a local library while validating all profile records.
        Returns:
            ProfileDocument: Isolated and fully validated current library.
        """
        version = revision_field(value.get("version"))
        if version not in {LEGACY_SCHEMA_VERSION, SCHEMA_VERSION}:
            raise ValueError("Unsupported overlay profile schema version.")
        legacy = version == LEGACY_SCHEMA_VERSION
        allowed = {"version", "profiles", "folders", "selected", "settings", "drafts", "history"}
        if legacy:
            allowed.add("placement")
        if value.keys() - allowed:
            raise ValueError("Unknown overlay library property.")
        raw_folders = value.get("folders", [] if legacy else {})
        if legacy:
            folder_rows = [object_fields(row) for row in array_items(raw_folders)]
            folders = {identity(row.get("id")): row for row in folder_rows}
            if len(folder_rows) != len(folders):
                raise ValueError("An overlay folder identity is repeated.")
        else:
            folders = {key: object_fields(row) for key, row in object_fields(raw_folders).items()}
        placements = object_fields(value.get("placement", {})) if legacy else {}
        profiles = {}
        for key, row in object_fields(value.get("profiles")).items():
            raw = object_fields(row)
            if legacy:
                raw = {**raw, "folder_id": placements.get(key, raw.get("folder_id"))}
            profiles[key] = normalize_profile(raw)
        try:
            selected = optional_identity(value.get("selected"))
        except ValueError:
            if not recover_local:
                raise
            selected = None
        if (legacy or recover_local) and selected not in profiles:
            selected = next(iter(profiles), None)
        try:
            settings = normalize_service_settings(value.get("settings", {}))
        except ValueError:
            if not recover_local:
                raise
            settings = normalize_service_settings({})
        document = cls(
            profiles=profiles,
            folders=folders,
            selected=selected,
            settings=settings,
            drafts={
                key: normalize_profile(row)
                for key, row in object_fields(value.get("drafts", {})).items()
            },
            history={
                key: [normalize_profile(row) for row in array_items(rows)]
                for key, rows in object_fields(value.get("history", {})).items()
            },
        )
        document.validate()
        return document

    def to_json(self) -> JsonObject:
        """Represent one owned snapshot in the current durable format.

        Returns:
            JsonObject: Complete profiles, folders, drafts, history and settings.
        """
        return {
            "version": SCHEMA_VERSION,
            "profiles": self.profiles,
            "folders": self.folders,
            "selected": self.selected,
            "settings": self.settings,
            "drafts": self.drafts,
            "history": self.history,
        }

    def validate(self) -> None:
        """Reject dangling placement, cross-profile identities and invalid history.

        Returns:
            None: All library relationships are safe to publish.
        """
        if len(self.profiles) + len(self.folders) > MAX_LIBRARY_RECORDS:
            raise ValueError("The overlay library contains too many items.")
        if set(self.folders) & set(self.profiles):
            raise ValueError("A profile and folder share an overlay identity.")
        parents = {}
        for key, folder in self.folders.items():
            if folder.keys() - {"id", "name", "parent_id"}:
                raise ValueError("Unknown overlay folder property.")
            if identity(folder.get("id")) != key:
                raise ValueError("An overlay folder has an inconsistent identity.")
            name_field(folder.get("name"))
            parents[key] = optional_identity(folder.get("parent_id"))
        require_forest(parents)
        if self.selected not in self.profiles and (self.selected is not None or self.profiles):
            raise ValueError("The active overlay profile is missing.")
        if set(self.drafts).union(self.history) - self.profiles.keys():
            raise ValueError("An overlay draft or revision belongs to a missing profile.")
        owners: dict[str, str] = {}
        for key, profile in self.profiles.items():
            if profile["id"] != key:
                raise ValueError("An overlay profile has an inconsistent identity.")
            folder = profile.get("folder_id")
            if folder is not None and folder not in self.folders:
                raise ValueError("An overlay profile belongs to a missing folder.")
            revisions = self.history.get(key, [])
            if len(revisions) > HISTORY_LIMIT:
                raise ValueError("An overlay profile has too many saved revisions.")
            counters = [revision_field(row["revision"]) for row in revisions]
            current = revision_field(profile["revision"])
            if counters != sorted(set(counters)) or (counters and counters[-1] >= current):
                raise ValueError("Invalid overlay revision sequence.")
            draft = [self.drafts[key]] if key in self.drafts else []
            if draft and draft[0]["revision"] != current:
                raise ValueError("An overlay draft has an outdated revision.")
            for version in [profile, *revisions, *draft]:
                if version["id"] != key:
                    raise ValueError("An overlay revision has an inconsistent identity.")
                for item in profile_elements(version):
                    element = identity(item["id"])
                    if owners.setdefault(element, key) != key:
                        raise ValueError("An overlay element belongs to multiple profiles.")

    def every_profile(self) -> list[JsonObject]:
        """Enumerate all configurations that can refer to portable assets.

        Returns:
            list[JsonObject]: Published profiles, drafts and retained revisions.
        """
        return [
            *self.profiles.values(), *self.drafts.values(),
            *(row for revisions in self.history.values() for row in revisions),
        ]

    def subtree(self, root_id: str) -> set[str]:
        """Discover all folders under an existing root without depth limits.

        Args:
            root_id (str): Root folder UUID.
        Returns:
            set[str]: Root and descendant folder UUIDs.
        """
        if root_id not in self.folders:
            raise KeyError(root_id)
        children: dict[str, list[str]] = {}
        for folder_id, folder in self.folders.items():
            parent_id = optional_identity(folder.get("parent_id"))
            if parent_id is not None:
                children.setdefault(parent_id, []).append(folder_id)
        pending = [root_id]
        included: set[str] = set()
        while pending:
            folder_id = pending.pop()
            included.add(folder_id)
            pending.extend(children.get(folder_id, ()))
        return included


def blank_profile(name: str, folder_id: str | None = None) -> JsonObject:
    """Create an independent empty canvas using the normal profile defaults.

    Args:
        name (str): Display name for the new profile.
        folder_id (str | None): Destination folder UUID or root.
    Returns:
        JsonObject: Validated new profile with an independent identity.
    """
    return normalize_profile({
        "id": str(uuid4()), "name": name, "folder_id": folder_id,
        "width": DEFAULT_CANVAS_WIDTH, "height": DEFAULT_CANVAS_HEIGHT,
    })


def clone_profile(profile: JsonObject, name: str, folder_id: str | None) -> JsonObject:
    """Regenerate the full identity graph as one independent profile copy.

    Args:
        profile (JsonObject): Validated source profile with its current layout.
        name (str): New display name.
        folder_id (str | None): Destination folder UUID or root.
    Returns:
        JsonObject: Complete copy with remapped children and phase overrides.
    """
    result = normalize_profile(profile)
    result.update(id=str(uuid4()), name=name_field(name), folder_id=folder_id, revision=0)
    elements = profile_elements(result)
    remap = {identity(item["id"]): str(uuid4()) for item in elements}
    for item in elements:
        parent = optional_identity(item["group_id"])
        item.update(id=remap[identity(item["id"])], group_id=remap.get(parent))
    result["overrides"] = {
        phase: {remap[key]: override for key, override in object_fields(rows).items()}
        for phase, rows in object_fields(result["overrides"]).items()
    }
    return result
