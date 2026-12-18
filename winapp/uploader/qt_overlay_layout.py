# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_layout.py
# Module Type: Overlay designer layout operations
# Purpose: Edit base and phase layouts while preserving stable identities.
# Responsibilities: Resolve phase overrides, carry geometry across group
#   operations, and retain gesture-level editing history.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from copy import deepcopy
from dataclasses import dataclass, field
from typing import Any
from uuid import uuid4

from .localization import gettext_noop

Profile = dict[str, Any]
Element = dict[str, Any]
Phase = str | None

PHASES = (
    (None, gettext_noop("Base Layout")),
    ("preflight", gettext_noop("Preflight")),
    ("taxi", gettext_noop("Taxi")),
    ("takeoff", gettext_noop("Takeoff")),
    ("climb", gettext_noop("Climb")),
    ("cruise", gettext_noop("Cruise")),
    ("descent", gettext_noop("Descent")),
    ("approach", gettext_noop("Approach")),
    ("landing", gettext_noop("Landing")),
    ("parked", gettext_noop("Parked")),
    ("unknown", gettext_noop("Unknown")),
)

# Purpose: Bound undo memory by complete authoring transactions per profile.
# Type: int. Units: transactions. Scope: one designer profile.
# Consumers: LayoutHistory. Rationale: cover a typical editing session with
# coherent snapshots and keep storage independent of pointer event frequency.
UNDO_LIMIT: int = 40

# Initial canvas footprint for a new widget based on its content shape.
# Type: dict[str, tuple[int, int]]. Units: virtual canvas pixels.
# Scope: widget library defaults. Consumers: new_widget.
# Rationale: provide room for a value, a chart, or a full panel on first drop.
WIDGET_DIMENSIONS = {
    "value": (235, 70),
    "flight": (450, 138),
    "map": (380, 260),
    "landing": (410, 220),
    "statistics": (425, 280),
    "image": (200, 120),
    "separator": (225, 4),
    "shape": (180, 90),
}

# Put a new library item in view when the user activates it without dragging.
# Type: int. Units: virtual canvas pixels. Scope: new widget origin.
# Consumers: OverlayDesigner.add_library_widget.
# Rationale: leave a visible margin for resize and selection controls.
LIBRARY_MARGIN = 24


@dataclass
class LayoutHistory:
    """Hold bounded in-memory transactions for a single profile."""

    past: list[Profile] = field(default_factory=list)
    future: list[Profile] = field(default_factory=list)

    def push(self, previous: Profile) -> None:
        """Save the previous editable state after a successful transaction.

        Args:
            previous (Profile): Detached profile before the accepted change.
        Returns:
            None: Invalidates the redo branch and retains recent transactions.
        """
        self.past.append(previous)
        del self.past[:-UNDO_LIMIT]
        self.future.clear()


def same_layout(left: Profile, right: Profile) -> bool:
    """Compare editable profile fields independently of the published revision.

    Args:
        left (Profile): First complete profile configuration.
        right (Profile): Second configuration for the same editing session.
    Returns:
        bool: True when the content and geometry agree.
    """
    fields = ("width", "height", "theme", "widgets", "groups", "overrides", "transitions")
    return all(left.get(key) == right.get(key) for key in fields)


def new_widget(kind: str, name: str, x: float, y: float) -> Element:
    """Create one independent widget with geometry and style in virtual pixels.

    Args:
        kind (str): Validated library widget type.
        name (str): Display name in the designer.
        x (float): Horizontal placement relative to the canvas.
        y (float): Vertical placement relative to the canvas.
    Returns:
        Element: Complete widget record with a fresh stable UUID.
    """
    width, height = WIDGET_DIMENSIONS.get(kind, WIDGET_DIMENSIONS["value"])
    return {
        "id": str(uuid4()), "kind": kind, "name": name, "group_id": None,
        "x": x, "y": y, "width": width, "height": height,
        "visible": True, "locked": False, "style": {}, "settings": {},
    }


def elements(profile: Profile) -> dict[str, Element]:
    """Index the profile's mutable widget and group records.

    Args:
        profile (Profile): Configuration containing ordered widgets and groups.
    Returns:
        dict[str, Element]: Element records by stable UUID.
    """
    return {entry["id"]: entry for entry in profile["groups"] + profile["widgets"]}


def effective_element(profile: Profile, identity: str, phase: Phase) -> Element:
    """Resolve the sparse override atop its own element fields.

    Args:
        profile (Profile): Configuration containing groups, widgets and overrides.
        identity (str): Stable identifier present in the configuration.
        phase (Phase): Presentation phase or None for base.
    Returns:
        Element: Effective record with separately merged style and settings.
    """
    record = elements(profile)[identity]
    return _apply_override(record, profile["overrides"].get(phase, {}).get(identity, {}))


def _apply_override(record: Element, override: Element) -> Element:
    """Resolve each sparse property without removing inherited nested values.

    Args:
        record (Element): Complete base widget or group fields.
        override (Element): Explicit overrides scoped to one phase.
    Returns:
        Element: Merged geometry, style and settings.
    """
    merged = {**record, **override}
    for key in ("style", "settings"):
        if key in record or key in override:
            merged[key] = {**record.get(key, {}), **override.get(key, {})}
    return merged


def effective_profile(profile: Profile, phase: Phase) -> Profile:
    """Resolve selected-phase geometry for the native editor canvas.

    Args:
        profile (Profile): Complete current draft configuration.
        phase (Phase): Presentation phase or None for the base layout.
    Returns:
        Profile: Detached profile with effective groups, widgets and ordering.
    """
    result = deepcopy(profile)
    overrides = profile["overrides"].get(phase, {})
    for collection in ("groups", "widgets"):
        result[collection] = [
            _apply_override(entry, overrides.get(entry["id"], {}))
            for entry in result[collection]
        ]
    return result


def edit_field(
    profile: Profile, identity: str, phase: Phase, section: str | None,
    key: str, value: str | int | float | bool | None, *, reset: bool = False,
) -> None:
    """Set or remove one field without replacing neighboring phase overrides.

    Args:
        profile (Profile): Detached candidate to edit.
        identity (str): Stable element identifier.
        phase (Phase): Scoped phase or None for a base element edit.
        section (str | None): Style or settings map, or None for a direct field.
        key (str): Owned property key such as x or font_size.
        value (str | int | float | bool | None): Validated scalar property value,
            unused on reset.
        reset (bool): Delete the override to restore inherited behavior.
    Returns:
        None: Mutates only the addressed field and prunes empty overrides.
    """
    if phase is None:
        element = elements(profile)[identity]
        destination = element if section is None else element.setdefault(section, {})
        if reset:
            destination.pop(key, None)
        else:
            destination[key] = value
        return
    overrides = profile["overrides"]
    by_element = overrides.setdefault(phase, {})
    element = by_element.setdefault(identity, {})
    destination = element if section is None else element.setdefault(section, {})
    if reset:
        destination.pop(key, None)
    else:
        destination[key] = value
    if section and not destination:
        element.pop(section, None)
    if not element:
        by_element.pop(identity, None)
    if not by_element:
        overrides.pop(phase, None)


def ancestry(records: dict[str, Element], identity: str) -> list[str]:
    """Return all group identifiers that influence an element.

    Args:
        records (dict[str, Element]): Profile records keyed by stable UUID.
        identity (str): Element identifier present in records.
    Returns:
        list[str]: Ancestor group IDs in child-to-root order.
    """
    result = []
    parent = records[identity].get("group_id")
    while parent is not None and parent in records and parent not in result:
        result.append(parent)
        parent = records[parent].get("group_id")
    return result


def is_locked(records: dict[str, Element], identity: str) -> bool:
    """Check whether an element or any ancestor prevents geometry editing.

    Args:
        records (dict[str, Element]): Records resolved for the editing phase.
        identity (str): Widget or group identifier.
    Returns:
        bool: True if movement, resizing and structural editing are locked.
    """
    chain = [identity] + ancestry(records, identity)
    return any(records[entry].get("locked", False) for entry in chain)


def _world_position(profile: Profile, identity: str, phase: Phase) -> tuple[float, float]:
    """Calculate an element's absolute position at one phase.

    Args:
        profile (Profile): Profile whose group chain is valid.
        identity (str): Stable element identifier.
        phase (Phase): Layout to resolve or None for base.
    Returns:
        tuple[float, float]: Canvas x/y in virtual pixels.
    """
    records = elements(profile)
    chain = [identity] + ancestry(records, identity)
    overrides = profile["overrides"].get(phase, {})
    stack = [_apply_override(records[element], overrides.get(element, {})) for element in chain]
    return sum(entry["x"] for entry in stack), sum(entry["y"] for entry in stack)


def reparent(profile: Profile, identity: str, parent: str | None) -> None:
    """Change membership while keeping the element's world geometry in each phase.

    Args:
        profile (Profile): Detached profile under structural edit.
        identity (str): Widget or group whose local coordinates may change.
        parent (str | None): Target group ID, or None for the canvas root.
    Returns:
        None: Updates membership, base coordinates and sparse phase coordinates.
    """
    phases = list(PHASES)
    positions = {}
    for phase, _caption in phases:
        old_x, old_y = _world_position(profile, identity, phase)
        parent_x, parent_y = _world_position(profile, parent, phase) if parent else (0, 0)
        positions[phase] = old_x - parent_x, old_y - parent_y
    element = elements(profile)[identity]
    element["group_id"] = parent
    element["x"], element["y"] = positions[None]
    for phase, _caption in phases:
        if phase is None:
            continue
        x, y = positions[phase]
        explicit = profile["overrides"].get(phase, {}).get(identity, {})
        edit_field(profile, identity, phase, None, "x", x, reset="x" not in explicit and x == element["x"])
        edit_field(profile, identity, phase, None, "y", y, reset="y" not in explicit and y == element["y"])


def add_group(profile: Profile, identities: list[str], name: str) -> str | None:
    """Group selected roots, retaining child identity and layout.

    Args:
        profile (Profile): Detached configuration to update.
        identities (list[str]): Selected widgets or groups in any order.
        name (str): Localized initial group name.
    Returns:
        str | None: Fresh group identity, or None for fewer than two roots.
    """
    by_id = elements(profile)
    chosen = set(identities) & by_id.keys()
    roots = [
        identity for identity in by_id
        if identity in chosen and not chosen.intersection(ancestry(by_id, identity))
    ]
    if len(roots) < 2:
        return None
    parents = {by_id[identity].get("group_id") for identity in roots}
    parent = parents.pop() if len(parents) == 1 else None
    group_id = str(uuid4())
    profile["groups"].append({
        "id": group_id, "name": name, "group_id": parent, "x": 0, "y": 0,
        "visible": True, "locked": False, "style": {},
    })
    for identity in roots:
        reparent(profile, identity, group_id)
    return group_id


def ungroup(profile: Profile, identity: str) -> list[str]:
    """Move a group's immediate children into the surrounding hierarchy.

    Args:
        profile (Profile): Detached configuration with a selected group.
        identity (str): Selected group identifier.
    Returns:
        list[str]: Direct children kept selected with their original positions.
    """
    by_id = elements(profile)
    parent = by_id[identity]["group_id"]
    children = [key for key, entry in by_id.items() if entry.get("group_id") == identity]
    for child in children:
        reparent(profile, child, parent)
    remove_elements(profile, [identity])
    return children


def remove_elements(profile: Profile, identities: list[str]) -> None:
    """Remove selected subtrees and their obsolete phase overrides.

    Args:
        profile (Profile): Detached profile to prune.
        identities (list[str]): Selected group or widget identifiers.
    Returns:
        None: Removes descendants with their groups as one editing transaction.
    """
    by_id = elements(profile)
    chosen = set(identities)
    removed = {
        identity for identity in by_id
        if identity in chosen or chosen.intersection(ancestry(by_id, identity))
    }
    for collection in ("widgets", "groups"):
        profile[collection] = [
            entry for entry in profile[collection] if entry["id"] not in removed
        ]
    profile["overrides"] = {
        phase: {key: value for key, value in records.items() if key not in removed}
        for phase, records in profile["overrides"].items()
        if records.keys() - removed
    }


def reorder(profile: Profile, identities: list[str], forward: bool) -> None:
    """Move selected widgets and group descendants by one visible layer step.

    Args:
        profile (Profile): Detached configuration with back-to-front widgets.
        identities (list[str]): Selected widget and group identifiers.
        forward (bool): True toward the front, False toward the back.
    Returns:
        None: Reorders the selected block without reversing its own order.
    """
    by_id = elements(profile)
    chosen = set(identities)
    widgets = profile["widgets"]
    selected = {
        entry["id"] for entry in widgets
        if entry["id"] in chosen or chosen.intersection(ancestry(by_id, entry["id"]))
    }
    indices = range(len(widgets) - 2, -1, -1) if forward else range(1, len(widgets))
    step = 1 if forward else -1
    for index in indices:
        nearer = index + step
        if widgets[index]["id"] in selected and widgets[nearer]["id"] not in selected:
            widgets[index], widgets[nearer] = widgets[nearer], widgets[index]
