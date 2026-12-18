# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/profile_templates.py
# Module Type: Overlay starter compositions
# Purpose: Provide OBS-ready layouts for newly created factory profiles.
# Responsibilities: Author stable card placement and phase overrides, and
#   instantiate independent widgets through the persistent layout schema.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass, field
from uuid import uuid4

from ..localization import gettext_noop
from .profile_schema import JsonObject, blank_profile, normalize_profile

DEFAULT_STARTER_TEMPLATE = gettext_noop("Full Flight")

_MOVING_GROUND = ("taxi",)
_IN_FLIGHT = ("climb", "cruise", "descent", "approach")
_AIRBORNE = ("takeoff", *_IN_FLIGHT)
_VERTICAL = ("climb", "descent", "approach")
_ARRIVAL = ("descent", "approach", "landing", "parked")
# Taxi covers both directions. The renderer still requires a current,
# identified contact, so departure taxi never draws the landing card.
_CONTACT = ("landing", "taxi", "parked")
_KNOWN_PHASES = ("preflight", "taxi", *_AIRBORNE, "landing", "parked")


@dataclass(frozen=True)
class _Card:
    """Author one stable widget with optional visibility and settings overrides.

    The box holds left, top, width and height in 1080p design pixels.
    A phase tuple opts a hidden base widget into the named canonical layouts.
    Without a tuple the widget follows base visibility, including when a
    requested statistics summary is available after the session clears.
    """

    kind: str
    box: tuple[int, int, int, int]
    phases: tuple[str, ...] | None = None
    style: JsonObject = field(default_factory=dict)
    settings: JsonObject = field(default_factory=dict)
    phase_settings: dict[str, JsonObject] = field(default_factory=dict)


# Factory cards use fixed screen-edge anchors and leave the centre unobstructed.
# Type: int. Units: virtual pixels. Scope: 1920 × 1080 starter compositions.
# Consumers: starter_profile, designer canvas and Browser Sources.
# Rationale: space translated captions, live values and contact charts at OBS
# capture size while keeping data cards in consistent positions during a flight.
_THEME: JsonObject = {
    "font_family": "Segoe UI, sans-serif",
    "font_size": 26,
    "font_weight": 600,
    "color": "#f4f8fc",
    "background": "#111b2ae8",
    "border_color": "#a7bfd649",
    "border_width": 1,
    "padding": 12,
    "radius": 10,
    "spacing": 4,
}
_PHASE_STYLE: JsonObject = {"background": "#153641f2", "color": "#b7f4ec"}
_CONTACT_STYLE: JsonObject = {
    "font_size": 28,
    "background": "#232117f5",
    "color": "#fff3d4",
    "border_color": "#ffc76ab3",
    "padding": 15,
    "spacing": 8,
}
_SUMMARY_STYLE: JsonObject = {"font_size": 27, "spacing": 9}
_PLANNED_MAP: dict[str, JsonObject] = {
    "preflight": {"framing": "route", "show_flown": False, "show_aircraft": False},
}

_STARTERS: dict[str, tuple[_Card, ...]] = {
    gettext_noop("Minimal"): (
        _Card("aircraft", (28, 28, 346, 68)),
        _Card("flight", (386, 28, 424, 68)),
        _Card("ground_speed", (28, 978, 188, 74), _MOVING_GROUND),
        _Card("ias", (228, 978, 178, 74), _AIRBORNE),
        _Card("altitude", (418, 978, 190, 74), _IN_FLIGHT),
        _Card("progress", (1642, 978, 250, 74), ("cruise",)),
        _Card("destination", (1546, 28, 346, 68), _ARRIVAL),
        _Card("landing", (28, 706, 802, 260), _CONTACT, style=_CONTACT_STYLE),
        _Card("statistics", (1084, 706, 808, 260), style=_SUMMARY_STYLE),
    ),
    gettext_noop("IFR Airliner"): (
        _Card("aircraft", (28, 28, 354, 72)),
        _Card("flight", (394, 28, 424, 72)),
        _Card("phase", (830, 28, 182, 72), _KNOWN_PHASES, style=_PHASE_STYLE),
        _Card("departure", (1200, 28, 338, 72), ("preflight", "takeoff")),
        _Card("destination", (1550, 28, 342, 72), ("preflight", *_ARRIVAL)),
        _Card("ground_speed", (1698, 118, 194, 74), _MOVING_GROUND),
        _Card("ias", (1084, 978, 182, 74), _AIRBORNE),
        _Card("altitude", (1278, 978, 190, 74), _IN_FLIGHT),
        _Card("vertical_speed", (1480, 978, 196, 74), _VERTICAL),
        _Card("agl", (1084, 892, 182, 74), ("takeoff", "approach")),
        _Card("wind", (1278, 892, 190, 74), ("takeoff", "approach")),
        _Card("heading", (1480, 892, 200, 74), ("climb",)),
        _Card("progress", (824, 806, 250, 74), ("cruise",)),
        _Card("remaining_time", (1086, 806, 260, 74), ("cruise",)),
        _Card("eta", (1358, 806, 224, 74), ("cruise", "descent")),
        _Card("remaining_distance", (1594, 806, 298, 74),
              ("cruise", "descent", "approach")),
        _Card("map", (28, 778, 398, 274), ("preflight", "cruise"), phase_settings=_PLANNED_MAP),
        _Card("landing", (28, 506, 802, 260), _CONTACT, style=_CONTACT_STYLE),
        _Card("statistics", (1084, 532, 808, 260), style=_SUMMARY_STYLE),
    ),
    gettext_noop("VFR General Aviation"): (
        _Card("aircraft", (28, 28, 346, 72)),
        _Card("flight", (386, 28, 424, 72)),
        _Card("phase", (822, 28, 178, 72), _KNOWN_PHASES, style=_PHASE_STYLE),
        _Card("departure", (1200, 28, 338, 72), ("preflight", "takeoff")),
        _Card("destination", (1550, 28, 342, 72), ("preflight", *_ARRIVAL)),
        _Card("ground_speed", (1698, 118, 194, 74), _MOVING_GROUND),
        _Card("ias", (28, 978, 182, 74), _AIRBORNE),
        _Card("altitude", (222, 978, 190, 74), _IN_FLIGHT),
        _Card("heading", (424, 978, 180, 74), ("takeoff", "climb", "cruise", "descent")),
        _Card("vertical_speed", (616, 978, 194, 74), _VERTICAL),
        _Card("agl", (222, 892, 190, 74), ("approach",)),
        _Card("progress", (1642, 722, 250, 74), ("cruise",)),
        _Card("map", (1512, 808, 380, 244), ("preflight", "climb", "cruise", "descent"),
              settings={"framing": "follow", "orientation": "track"},
              phase_settings={"preflight": {**_PLANNED_MAP["preflight"], "orientation": "north"}}),
        _Card("landing", (28, 620, 802, 260), _CONTACT, style=_CONTACT_STYLE),
        _Card("statistics", (1084, 450, 808, 260), style=_SUMMARY_STYLE),
    ),
    DEFAULT_STARTER_TEMPLATE: (
        _Card("aircraft", (28, 28, 326, 72)),
        _Card("phase", (366, 28, 180, 72), _KNOWN_PHASES, style=_PHASE_STYLE),
        _Card("flight", (558, 28, 424, 72)),
        _Card("departure", (1200, 28, 338, 72), ("preflight", "takeoff")),
        _Card("destination", (1550, 28, 342, 72), ("preflight", *_ARRIVAL)),
        _Card("ground_speed", (1698, 118, 194, 74), _MOVING_GROUND),
        _Card("ias", (28, 978, 182, 74), _AIRBORNE),
        _Card("altitude", (222, 978, 190, 74), _IN_FLIGHT),
        _Card("vertical_speed", (424, 978, 194, 74), _VERTICAL),
        _Card("heading", (630, 978, 178, 74), ("climb",)),
        _Card("agl", (222, 892, 190, 74), ("takeoff", "approach")),
        _Card("progress", (1132, 978, 238, 74), ("cruise",)),
        _Card("eta", (1382, 978, 222, 74), ("cruise",)),
        _Card("remaining_distance", (1616, 978, 276, 74), ("cruise", "descent")),
        _Card("map", (1488, 722, 404, 244), ("preflight", "cruise"), phase_settings=_PLANNED_MAP),
        _Card("landing", (28, 620, 802, 260), _CONTACT, style=_CONTACT_STYLE),
        _Card("statistics", (1084, 450, 808, 260), style=_SUMMARY_STYLE),
    ),
    gettext_noop("Landing Only"): (
        _Card("landing", (28, 792, 802, 260), _CONTACT, style=_CONTACT_STYLE),
    ),
    gettext_noop("Empty"): (),
}

_THEME_OVERRIDES: dict[str, JsonObject] = {
    "Minimal": {"background": "#111722e8", "border_color": "#d3dce538"},
    "IFR Airliner": {"background": "#152337ed", "border_color": "#8faed269"},
    "VFR General Aviation": {"background": "#152b27ed", "border_color": "#9ed5b962"},
}


def starter_templates() -> tuple[str, ...]:
    """List the stable factory names in designer order.

    Returns:
        tuple[str, ...]: English factory keys suitable for gettext.
    """
    return tuple(_STARTERS)


def starter_profile(template: str, name: str, folder_id: str | None) -> JsonObject:
    """Instantiate a validated starter composition using independent identities.

    Args:
        template (str): Exact factory key returned by starter_templates.
        name (str): Display name for the new user copy.
        folder_id (str | None): Destination folder UUID or root.
    Returns:
        JsonObject: New profile with its own canvas, widget IDs and sparse
            phase overrides keyed by widget UUID.
    Raises:
        ValueError: The requested factory template is unavailable.
    """
    if template not in _STARTERS:
        raise ValueError("This overlay starter profile is unavailable.")
    profile = blank_profile(name, folder_id)
    cards = _STARTERS[template]
    if not cards:
        return profile

    widgets: list[JsonObject] = []
    overrides: dict[str, JsonObject] = {}
    for card in cards:
        widget_id = str(uuid4())
        x, y, width, height = card.box
        widgets.append({
            "id": widget_id,
            "kind": card.kind,
            "name": card.kind.replace("_", " ").title(),
            "x": x, "y": y, "width": width, "height": height,
            "visible": card.phases is None,
            "style": card.style,
            "settings": {"hide_unavailable": True, **card.settings},
        })
        changes: dict[str, JsonObject] = {
            phase: {"visible": True} for phase in card.phases or ()
        }
        for phase, settings in card.phase_settings.items():
            changes.setdefault(phase, {})["settings"] = settings
        for phase, override in changes.items():
            overrides.setdefault(phase, {})[widget_id] = override

    profile.update(
        theme={**_THEME, **_THEME_OVERRIDES.get(template, {})},
        widgets=widgets,
        overrides=overrides,
    )
    return normalize_profile(profile)
