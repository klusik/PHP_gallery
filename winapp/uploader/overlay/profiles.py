# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/profiles.py
# Module Type: Profile persistence
# Purpose: Store validated reusable overlay profiles and portable archives.
# Responsibilities: Preserve folder and layout identities, atomically publish
#   revisions, and own local raster assets and explicit archive operations.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import logging
import threading
from copy import deepcopy
from dataclasses import dataclass
from pathlib import Path
from uuid import uuid4

from ..state_store import atomic_write_bytes
from .profile_archive import (
    MAX_ASSET_BYTES, MAX_SOURCE_IMAGE_BYTES, content_digest, export_archive,
    read_archive, read_bounded, sanitized_png,
)
from .profile_schema import (
    DIGEST, HISTORY_LIMIT, MAX_DOCUMENT_BYTES, MAX_NAME_LENGTH, SCHEMA_VERSION,
    JsonObject, ProfileDocument, asset_references, clone_profile,
    identity, json_bytes, name_field, normalize_profile, normalize_service_settings,
    object_fields, optional_identity, parse_json, resize_canvas, revision_field,
)
from .profile_templates import DEFAULT_STARTER_TEMPLATE, starter_profile, starter_templates


def _copy_name(name: str) -> str:
    """Make room for a copy suffix while preserving a useful source name.

    Args:
        name (str): Existing bounded user-facing name.
    Returns:
        str: Display name for the independent item.
    """
    suffix = " Copy"
    return name[:MAX_NAME_LENGTH - len(suffix)].rstrip() + suffix


def _collect_import(
    current: ProfileDocument, incoming: ProfileDocument, conflict: str,
) -> list[str]:
    """Merge a validated archive tree into a detached library candidate.

    Args:
        current (ProfileDocument): Detached destination settings and layouts.
        incoming (ProfileDocument): Isolated archive contents.
        conflict (str): Copy, preserve, skip or replace identity policy.
    Returns:
        list[str]: Published profile UUIDs added or replaced.
    """
    source_folders = incoming.folders
    current_items = set(current.profiles).union(current.folders)
    if conflict == "preserve" and current_items.intersection(
        set(incoming.profiles).union(source_folders),
    ):
        raise ValueError("Overlay archive identities conflict with this library.")
    folder_remap = {
        folder_id: str(uuid4()) if conflict == "copy" else folder_id
        for folder_id in source_folders
    }
    if conflict == "skip":
        blocked = current_items.intersection(folder_remap)
        excluded = {
            child for folder_id in blocked for child in incoming.subtree(folder_id)
        }
        folder_remap = {
            folder_id: target for folder_id, target in folder_remap.items()
            if folder_id not in excluded
        }
    for folder_id, target in folder_remap.items():
        if target in current.profiles:
            raise ValueError("An archived folder conflicts with an existing profile.")
        folder = source_folders[folder_id]
        parent = optional_identity(folder.get("parent_id"))
        current.folders[target] = {
            **folder, "id": target, "parent_id": folder_remap.get(parent),
        }
    imported = []
    for key, source in incoming.profiles.items():
        parent = optional_identity(source.get("folder_id"))
        if conflict == "skip" and (key in current_items or (
            parent is not None and parent not in folder_remap
        )):
            continue
        if key in current.folders and conflict != "copy":
            raise ValueError("An archived profile conflicts with an existing folder.")
        target = folder_remap.get(parent)
        if conflict == "copy":
            profile = clone_profile(source, name_field(source["name"]), target)
        else:
            profile = normalize_profile({**source, "folder_id": target})
            if key in current.profiles:
                _push_revision(current, key)
                current.drafts.pop(key, None)
                profile["revision"] = revision_field(current.profiles[key]["revision"]) + 1
        profile_id = identity(profile["id"])
        current.profiles[profile_id] = profile
        imported.append(profile_id)
    if current.selected is None:
        current.selected = next(iter(current.profiles), None)
    return imported


def _push_revision(document: ProfileDocument, key: str) -> None:
    """Keep the former publication within the configured revision budget.

    Args:
        document (ProfileDocument): Detached destination library.
        key (str): Published profile UUID.
    Returns:
        None: Appends the previous complete profile and expires excess history.
    """
    history = document.history.setdefault(key, [])
    history.append(document.profiles[key])
    del history[:-HISTORY_LIMIT]


def _publish_layout(document: ProfileDocument, key: str, layout: JsonObject) -> None:
    """Replace one publication, keeping history and advancing its revision.

    Args:
        document (ProfileDocument): Detached generation prepared for commit.
        key (str): Stable identity of the profile being edited.
        layout (JsonObject): Validated complete next layout at the old revision.
    Returns:
        None: Advances history and publication only when the layout changed.
    """
    if layout != document.profiles[key]:
        _push_revision(document, key)
        layout["revision"] = revision_field(layout["revision"]) + 1
        document.profiles[key] = layout


def _widget_index(document: ProfileDocument) -> dict[str, tuple[JsonObject, JsonObject]]:
    """Index the immutable published layout selected by each standalone URL.

    Args:
        document (ProfileDocument): Current durable profile generation.
    Returns:
        dict[str, tuple[JsonObject, JsonObject]]: Widget UUID to owned profile
            and widget records, restricted to published layouts.
    """
    return {
        identity(widget["id"]): (profile, widget)
        for profile in document.profiles.values()
        for widget in profile["widgets"]
    }


@dataclass(frozen=True)
class CanvasChange:
    """Retain the exact previous and accepted layouts for a safe size undo."""

    before: JsonObject
    before_draft: JsonObject | None
    after: JsonObject
    after_draft: JsonObject | None


class OverlayProfileStore:
    """Own atomic overlay profile-library mutations for one WinApp profile."""

    def __init__(self, root: Path) -> None:
        """Recover the library without discarding damaged or future-version data.

        Args:
            root (Path): Dedicated profile-local overlay directory.
        Returns:
            None: Loads a coherent library or creates a safe starter layout.
        """
        self.root = root
        self.asset_dir = root / "assets"
        self.path = root / "profiles.json"
        self._previous = root / "profiles.previous.json"
        self._lock = threading.RLock()
        self.recovery_path: Path | None = None
        self._data = self._load()
        self._widgets = _widget_index(self._data)
        self._published_assets = self._asset_index(self._data)

    @staticmethod
    def _asset_index(document: ProfileDocument) -> frozenset[str]:
        """Index raster IDs referenced by the library's published profiles.

        Args:
            document (ProfileDocument): Coherent verified profile library.
        Returns:
            frozenset[str]: Content identities visible to published output.
        """
        return frozenset(
            asset for profile in document.profiles.values()
            for asset in asset_references(profile)
        )

    def _load(self) -> ProfileDocument:
        """Recover the library while retaining damaged local configuration.

        Returns:
            ProfileDocument: A durable or newly initialized local library.
        """
        try:
            payload = read_bounded(self.path, MAX_DOCUMENT_BYTES, owned=True)
            raw = parse_json(payload)
            document = ProfileDocument.from_json(raw, recover_local=True)
        except FileNotFoundError:
            document = self._recovered_library()
        except ValueError:
            self.recovery_path = self.path.with_name(f"profiles.recovery-{uuid4().hex}.json")
            self.path.replace(self.recovery_path)
            logging.warning("Retained an unreadable overlay configuration for recovery.")
            document = self._recovered_library()
        else:
            if raw.get("version") == SCHEMA_VERSION:
                if (
                    raw.get("selected") == document.selected
                    and raw.get("settings", document.settings) == document.settings
                ):
                    return document
                self.recovery_path = self.path.with_name(f"profiles.recovery-{uuid4().hex}.json")
                atomic_write_bytes(self.recovery_path, payload, require_sync=True)
                logging.warning("Repaired optional overlay settings and retained the original.")
        self._write(self.path, document)
        return document

    def _recovered_library(self) -> ProfileDocument:
        """Recover a previous valid layout or initialize a fresh disabled overlay.

        Returns:
            ProfileDocument: Usable library with explicit local opt-in disabled.
        """
        try:
            raw = parse_json(read_bounded(self._previous, MAX_DOCUMENT_BYTES, owned=True))
            previous = ProfileDocument.from_json(raw)
        except (FileNotFoundError, ValueError):
            result = ProfileDocument()
            self._ensure_selected(result)
            return result
        previous.settings["enabled"] = False
        return previous

    def _write(self, path: Path, document: ProfileDocument) -> None:
        """Publish a complete JSON document through the shared atomic writer.

        Args:
            path (Path): Exact current, previous or migration destination.
            document (ProfileDocument): Candidate tree and settings.
        Returns:
            None: Writes and verifies one bounded fsynced snapshot.
        """
        payload = json_bytes(document.to_json())
        if len(payload) > MAX_DOCUMENT_BYTES:
            raise ValueError("The overlay library exceeds its storage limit.")
        atomic_write_bytes(path, payload, require_sync=True, verify_replace_result=True)

    def _commit(self, candidate: ProfileDocument) -> None:
        """Expose a revision only after the complete candidate is durable.

        Args:
            candidate (ProfileDocument): Detached fully owned next generation.
        Returns:
            None: Publishes one verified generation with a usable enabled source.
        """
        if candidate.settings["enabled"]:
            self._ensure_selected(candidate)
        candidate.validate()
        if candidate == self._data:
            return
        self._write(self._previous, self._data)
        self._write(self.path, candidate)
        self._widgets = _widget_index(candidate)
        self._published_assets = self._asset_index(candidate)
        self._data = candidate

    @staticmethod
    def _ensure_selected(document: ProfileDocument) -> None:
        """Select an existing profile or use the library's standard starter.

        Args:
            document (ProfileDocument): Detached library to prepare for output.
        Returns:
            None: Leaves the library with a selected published layout.
        """
        if document.selected in document.profiles:
            return
        if not document.profiles:
            starter = starter_profile(DEFAULT_STARTER_TEMPLATE, DEFAULT_STARTER_TEMPLATE, None)
            document.profiles[identity(starter["id"])] = starter
        document.selected = next(iter(document.profiles))

    def ensure_selection(self) -> None:
        """Recover a usable published selection for a separately opted-in test.

        Returns:
            None: Persists a starter only if the library is empty.
        """
        with self._lock:
            if self._data.selected not in self._data.profiles:
                candidate = deepcopy(self._data)
                self._ensure_selected(candidate)
                self._commit(candidate)

    @property
    def selected_profile_id(self) -> str | None:
        """Read the selected overlay profile identity under the store lock.

        Returns:
            str | None: Selected UUID, or None for an empty library.
        """
        with self._lock:
            return self._data.selected

    def select_profile(self, profile_id: str) -> None:
        """Persist the selection used by the master OBS source.

        Args:
            profile_id (str): Existing profile UUID.
        Returns:
            None: Publishes the selected profile without changing its layout.
        """
        key = identity(profile_id)
        with self._lock:
            if key not in self._data.profiles:
                raise KeyError(key)
            candidate = deepcopy(self._data)
            candidate.selected = key
            self._commit(candidate)

    def list_profiles(self) -> list[JsonObject]:
        """Return independent profile documents ordered by display name.

        Returns:
            list[JsonObject]: Profiles including their folder UUIDs or null.
        """
        with self._lock:
            return sorted(
                deepcopy(list(self._data.profiles.values())),
                key=lambda item: name_field(item["name"]).casefold(),
            )

    def list_folders(self) -> list[JsonObject]:
        """Return the flat folder graph for the visual tree.

        Returns:
            list[JsonObject]: Folder UUID, display name and parent UUID records.
        """
        with self._lock:
            return sorted(
                deepcopy(list(self._data.folders.values())),
                key=lambda item: name_field(item["name"]).casefold(),
            )

    def get_profile(self, profile_id: str | None = None) -> JsonObject:
        """Look up one profile or the current selection.

        Args:
            profile_id (str | None): Requested UUID, or None for selection.
        Returns:
            JsonObject: Detached current publication.
        Raises:
            KeyError: The requested profile or the selection is absent.
        """
        with self._lock:
            key = self._data.selected if profile_id is None else identity(profile_id)
            return deepcopy(self._data.profiles[key])

    def published(self, profile_id: str | None = None) -> JsonObject | None:
        """Read a whole publication for a Browser Source or preview.

        Args:
            profile_id (str | None): Explicit UUID, or None for the master source.
        Returns:
            JsonObject | None: Detached profile or None when it is absent.
        """
        try:
            return self.get_profile(profile_id)
        except KeyError:
            return None

    def published_widget(self, widget_id: str) -> tuple[JsonObject, JsonObject] | None:
        """Look up an independent widget across the complete published library.

        Args:
            widget_id (str): Stable Browser Source widget UUID.
        Returns:
            tuple[JsonObject, JsonObject] | None: Detached owning profile and
                matching widget, or None for absent and deleted widgets.
        """
        key = identity(widget_id)
        with self._lock:
            return deepcopy(self._widgets.get(key))

    def settings(self) -> JsonObject:
        """Return the profile-local overlay opt-in and explicit port.

        Returns:
            JsonObject: Detached enabled flag and TCP port.
        """
        with self._lock:
            return self._data.settings.copy()

    def set_settings(self, enabled: bool, port: int) -> None:
        """Persist explicit owner settings and ensure an enabled composition.

        Args:
            enabled (bool): Whether the user allows live overlay exposure.
            port (int): Exact requested IPv4 loopback port.
        Returns:
            None: Commits bounded settings with a starter if output needs one.
        """
        settings = normalize_service_settings({"enabled": enabled, "port": port})
        with self._lock:
            candidate = deepcopy(self._data)
            candidate.settings = settings
            self._commit(candidate)

    def starter_templates(self) -> tuple[str, ...]:
        """List the factory sources available to create independent profiles.

        Returns:
            tuple[str, ...]: Stable English template keys suitable for gettext.
        """
        return starter_templates()

    def create_from_template(
        self, template: str, name: str | None = None, folder_id: str | None = None,
    ) -> JsonObject:
        """Copy a fixed template into the library as a user-owned profile.

        Args:
            template (str): One key returned by starter_templates.
            name (str | None): Optional custom name, otherwise the template name.
            folder_id (str | None): Destination folder UUID or root.
        Returns:
            JsonObject: Detached new publication with its own element identities.
        """
        profile = starter_profile(template, template if name is None else name, folder_id)
        key = identity(profile["id"])
        with self._lock:
            candidate = deepcopy(self._data)
            candidate.profiles[key] = profile
            if candidate.selected is None:
                candidate.selected = key
            self._commit(candidate)
            return deepcopy(profile)

    def create_profile(self, name: str, folder_id: str | None = None) -> JsonObject:
        """Add a fresh blank canvas without overwriting an existing name.

        Args:
            name (str): User-defined display name.
            folder_id (str | None): Destination folder UUID or root.
        Returns:
            JsonObject: Detached new profile.
        """
        return self.create_from_template("Empty", name, folder_id)

    def create_folder(self, name: str, parent_id: str | None = None) -> JsonObject:
        """Add a folder at the chosen depth with a fresh stable UUID.

        Args:
            name (str): User-defined display name.
            parent_id (str | None): Existing parent folder UUID or root.
        Returns:
            JsonObject: Detached new folder record.
        """
        key = str(uuid4())
        folder = {"id": key, "name": name_field(name), "parent_id": optional_identity(parent_id)}
        with self._lock:
            candidate = deepcopy(self._data)
            candidate.folders[key] = folder
            self._commit(candidate)
            return folder.copy()

    def _admit_draft(self, key: str, draft: JsonObject, expected_revision: int | None) -> JsonObject:
        """Bind a proposed layout to the exact current publication revision.

        Args:
            key (str): Canonical UUID of the current profile.
            draft (JsonObject): Proposed neutral layout and its base revision.
            expected_revision (int | None): Explicit fence or the draft's revision.
        Returns:
            JsonObject: Validated proposal preserving current library placement.
        """
        current = self._data.profiles[key]
        validated = normalize_profile(draft)
        supplied = validated["revision"] if expected_revision is None else expected_revision
        if revision_field(supplied) != current["revision"]:
            raise ValueError("The overlay publication changed. Reload this profile.")
        if validated["id"] != key:
            raise ValueError("The overlay profile identity cannot change.")
        validated.update(
            name=current["name"], folder_id=current["folder_id"], revision=current["revision"],
        )
        known_assets = asset_references(current)
        saved = self._data.drafts.get(key)
        if saved is not None:
            known_assets.update(asset_references(saved))
        for digest in asset_references(validated) - known_assets:
            self.asset_bytes(digest)
        return validated

    def save_draft(
        self, profile_id: str, draft: JsonObject, expected_revision: int | None = None,
    ) -> JsonObject:
        """Save independently recoverable work while keeping publication untouched.

        Args:
            profile_id (str): Existing profile UUID.
            draft (JsonObject): Candidate layout based on the visible revision.
            expected_revision (int | None): Explicit optimistic publication fence.
        Returns:
            JsonObject: Detached recoverable draft.
        """
        key = identity(profile_id)
        with self._lock:
            normalized = self._admit_draft(key, draft, expected_revision)
            candidate = deepcopy(self._data)
            candidate.drafts[key] = normalized
            self._commit(candidate)
            return deepcopy(normalized)

    def get_draft(self, profile_id: str) -> JsonObject | None:
        """Read saved unpublished work for one profile.

        Args:
            profile_id (str): Existing profile UUID.
        Returns:
            JsonObject | None: Detached draft, or None when no draft was saved.
        """
        key = identity(profile_id)
        with self._lock:
            return deepcopy(self._data.drafts.get(key))

    def discard_draft(self, profile_id: str) -> None:
        """Retire an unpublished edit without changing the saved OBS layout.

        Args:
            profile_id (str): Existing profile UUID.
        Returns:
            None: Commits removal of the draft only.
        """
        key = identity(profile_id)
        with self._lock:
            candidate = deepcopy(self._data)
            candidate.drafts.pop(key, None)
            self._commit(candidate)

    delete_draft = discard_draft

    def publish(
        self, profile_id: str, draft: JsonObject, expected_revision: int | None = None,
    ) -> JsonObject:
        """Publish one coherent, validated revision and save the prior layout.

        Args:
            profile_id (str): Existing profile UUID.
            draft (JsonObject): Full editor layout based on the visible revision.
            expected_revision (int | None): Explicit optimistic publication fence.
        Returns:
            JsonObject: Exact published layout, with its current revision.
        """
        key = identity(profile_id)
        with self._lock:
            normalized = self._admit_draft(key, draft, expected_revision)
            candidate = deepcopy(self._data)
            _publish_layout(candidate, key, normalized)
            candidate.drafts.pop(key, None)
            self._commit(candidate)
            return deepcopy(candidate.profiles[key])

    def set_canvas_size(
        self, profile_id: str, expected_revision: int, width: int, height: int, fit: bool,
    ) -> CanvasChange:
        """Resize the public layout and rebase any private edit as one generation.

        Args:
            profile_id (str): Selected layout identity.
            expected_revision (int): Publication shown when the size was chosen.
            width (int): Requested width in canvas pixels.
            height (int): Requested height in canvas pixels.
            fit (bool): Uniformly fit both layouts to the new canvas.
        Returns:
            CanvasChange: Detached before and after layouts for an exact undo.
        Raises:
            ValueError: The profile revision changed before resizing.
        """
        key = identity(profile_id)
        with self._lock:
            before = self._data.profiles[key]
            if before["revision"] != expected_revision:
                raise ValueError("The published layout changed before resizing.")
            private = self._data.drafts.get(key)
            candidate = deepcopy(self._data)
            resized = normalize_profile(resize_canvas(before, width, height, fit))
            _publish_layout(candidate, key, resized)
            after = candidate.profiles[key]
            if private is not None:
                draft = normalize_profile(resize_canvas(private, width, height, fit))
                draft["revision"] = after["revision"]
                candidate.drafts[key] = draft
            self._commit(candidate)
            return deepcopy(CanvasChange(before, private, after, candidate.drafts.get(key)))

    def undo_canvas_size(self, change: CanvasChange) -> None:
        """Restore both exact previous layouts if neither has since been edited.

        Args:
            change (CanvasChange): Resize accepted by the shared profile store.
        Returns:
            None: Commits the former dimensions as a new recoverable revision.
        Raises:
            ValueError: A later edit owns the current public or private layout.
        """
        key = identity(change.after["id"])
        with self._lock:
            if (
                self._data.profiles.get(key) != change.after
                or self._data.drafts.get(key) != change.after_draft
            ):
                raise ValueError("The layout changed after its canvas was resized.")
            candidate = deepcopy(self._data)
            former = {**deepcopy(change.before), "revision": change.after["revision"]}
            _publish_layout(candidate, key, former)
            if change.before_draft is not None:
                candidate.drafts[key] = {
                    **deepcopy(change.before_draft),
                    "revision": candidate.profiles[key]["revision"],
                }
            self._commit(candidate)

    def update_profile(
        self, profile_id: str, profile: JsonObject, expected_revision: int | None = None,
    ) -> JsonObject:
        """Apply a complete layout through the single revision boundary.

        Args:
            profile_id (str): Existing profile UUID.
            profile (JsonObject): Full layout and source revision.
            expected_revision (int | None): Explicit optimistic publication fence.
        Returns:
            JsonObject: Exact published profile.
        """
        return self.publish(profile_id, profile, expected_revision)

    def history(self, profile_id: str) -> list[JsonObject]:
        """Return earlier publications ordered from oldest to newest.

        Args:
            profile_id (str): Existing profile UUID.
        Returns:
            list[JsonObject]: Detached earlier full publication snapshots.
        """
        key = identity(profile_id)
        with self._lock:
            return deepcopy(self._data.history.get(key, []))

    def revision(self, profile_id: str, revision: int) -> JsonObject:
        """Inspect a retained publication without modifying draft or live data.

        Args:
            profile_id (str): Existing profile UUID.
            revision (int): Retained publication number.
        Returns:
            JsonObject: Detached historical profile.
        """
        match = next(
            (item for item in self.history(profile_id) if item["revision"] == revision),
            None,
        )
        if match is None:
            raise KeyError(revision)
        return match

    def restore_revision(self, profile_id: str, revision: int) -> JsonObject:
        """Stage a historical configuration as a draft for editor publication.

        Args:
            profile_id (str): Existing profile UUID.
            revision (int): Retained publication number.
        Returns:
            JsonObject: Historical layout with a fence to the current publication.
        """
        with self._lock:
            historical = self.revision(profile_id, revision)
            historical["revision"] = self.get_profile(profile_id)["revision"]
            return self.save_draft(profile_id, historical)

    def rename_item(self, item_id: str, name: str) -> None:
        """Change only the item's display name while preserving all source URLs.

        Args:
            item_id (str): Existing profile or folder UUID.
            name (str): New display name.
        Returns:
            None: Renames the visible item and any current draft metadata.
        """
        key = identity(item_id)
        value = name_field(name)
        with self._lock:
            candidate = deepcopy(self._data)
            if key in candidate.profiles:
                candidate.profiles[key]["name"] = value
                if key in candidate.drafts:
                    candidate.drafts[key]["name"] = value
            else:
                candidate.folders[key]["name"] = value
            self._commit(candidate)

    def duplicate_profile(self, profile_id: str, name: str | None = None) -> JsonObject:
        """Copy the saved layout at its existing location with independent IDs.

        Args:
            profile_id (str): Source profile UUID.
            name (str | None): Optional explicit name for the copy.
        Returns:
            JsonObject: Independent published profile with no inherited draft history.
        """
        key = identity(profile_id)
        with self._lock:
            candidate = deepcopy(self._data)
            source = candidate.profiles[key]
            result = clone_profile(
                source, _copy_name(name_field(source["name"])) if name is None else name,
                optional_identity(source.get("folder_id")),
            )
            candidate.profiles[identity(result["id"])] = result
            self._commit(candidate)
            return deepcopy(result)

    def move_item(
        self, item_id: str, folder_id: str | None = None, copy_item: bool = False,
    ) -> str:
        """Move or copy both types of library items in a single transaction.

        Args:
            item_id (str): Source profile or folder UUID.
            folder_id (str | None): Destination folder UUID or root.
            copy_item (bool): Generate new identities for the item and descendants.
        Returns:
            str: Preserved or newly created root UUID.
        """
        key = identity(item_id)
        target = optional_identity(folder_id)
        with self._lock:
            candidate = deepcopy(self._data)
            if target is not None and target not in candidate.folders:
                raise KeyError(target)
            if key in candidate.profiles:
                profile = candidate.profiles[key]
                if copy_item:
                    clone = clone_profile(profile, _copy_name(name_field(profile["name"])), target)
                    key = identity(clone["id"])
                    candidate.profiles[key] = clone
                else:
                    profile["folder_id"] = target
                    if key in candidate.drafts:
                        candidate.drafts[key]["folder_id"] = target
            else:
                descendants = candidate.subtree(key)
                if target in descendants:
                    raise ValueError("Choose a destination outside the folder subtree.")
                if copy_item:
                    key = self._copy_subtree(candidate, key, descendants, target)
                else:
                    candidate.folders[key]["parent_id"] = target
            self._commit(candidate)
            return key

    def _copy_subtree(
        self, document: ProfileDocument, root_id: str, descendants: set[str], target: str | None,
    ) -> str:
        """Copy an entire hierarchy before publishing any part of it.

        Args:
            document (ProfileDocument): Detached library being edited.
            root_id (str): Existing root folder UUID.
            descendants (set[str]): Source folder UUIDs including the root.
            target (str | None): Existing destination folder UUID or root.
        Returns:
            str: New independent UUID for the copied folder root.
        """
        remap = {key: str(uuid4()) for key in descendants}
        for key in descendants:
            folder = document.folders[key]
            clone = folder.copy()
            clone.update(id=remap[key], parent_id=remap.get(folder.get("parent_id"), target))
            if key == root_id:
                clone["name"] = _copy_name(name_field(folder["name"]))
            document.folders[remap[key]] = clone
        for profile in list(document.profiles.values()):
            parent = optional_identity(profile.get("folder_id"))
            if parent in remap:
                clone = clone_profile(profile, name_field(profile["name"]), remap[parent])
                document.profiles[identity(clone["id"])] = clone
        return remap[root_id]

    def move(self, item_id: str, folder_id: str | None = None) -> str:
        """Move a library item to a new parent and preserve its stable identity.

        Args:
            item_id (str): Existing profile or folder UUID.
            folder_id (str | None): Destination folder UUID or root.
        Returns:
            str: Unchanged item UUID.
        """
        return self.move_item(item_id, folder_id)

    def copy(self, item_id: str, folder_id: str | None = None) -> str:
        """Copy a library item and all descendants into a new location.

        Args:
            item_id (str): Source profile or folder UUID.
            folder_id (str | None): Destination folder UUID or root.
        Returns:
            str: New independent root UUID.
        """
        return self.move_item(item_id, folder_id, copy_item=True)

    def delete_profile(self, profile_id: str) -> None:
        """Remove the requested profile, draft and retained revisions together.

        Args:
            profile_id (str): Exact selected profile UUID.
        Returns:
            None: Publishes removal and updates the active profile if necessary.
        """
        key = identity(profile_id)
        with self._lock:
            candidate = deepcopy(self._data)
            self._remove_profile(candidate, key)
            self._commit(candidate)

    def _remove_profile(self, document: ProfileDocument, key: str) -> None:
        """Remove all records owned by a profile from a detached candidate.

        Args:
            document (ProfileDocument): Detached library candidate.
            key (str): Published profile UUID.
        Returns:
            None: Updates selection if the removed profile was active.
        """
        del document.profiles[key]
        document.history.pop(key, None)
        document.drafts.pop(key, None)
        if document.selected == key:
            document.selected = next(iter(document.profiles), None)

    def delete_folder(self, folder_id: str) -> None:
        """Remove an explicitly selected folder including all its descendants.

        Args:
            folder_id (str): Exact folder root UUID chosen by the operator.
        Returns:
            None: Retires the whole subtree and its draft and history records.
        """
        key = identity(folder_id)
        with self._lock:
            candidate = deepcopy(self._data)
            excluded = candidate.subtree(key)
            for profile_id, profile in list(candidate.profiles.items()):
                if profile["folder_id"] in excluded:
                    self._remove_profile(candidate, profile_id)
            for excluded_id in excluded:
                del candidate.folders[excluded_id]
            self._commit(candidate)

    def _store_asset(self, digest: str, data: bytes) -> None:
        """Persist sanitized pixels once under their exact validated hash.

        Args:
            digest (str): SHA-256 digest of the sanitized PNG.
            data (bytes): Exact sanitized PNG bytes to make durable.
        Returns:
            None: Reuses matching owned bytes or atomically writes the asset.
        """
        path = self.asset_dir / digest
        try:
            if self.asset_bytes(digest) == data:
                return
        except (FileNotFoundError, ValueError):
            pass
        atomic_write_bytes(path, data, require_sync=True, verify_replace_result=True)

    def add_asset(self, path: Path) -> str:
        """Import a custom image by decoding, sanitizing and deduplicating it.

        Args:
            path (Path): Operator-selected PNG, JPEG or supported raster image.
        Returns:
            str: SHA-256 digest for the profile's image widget.
        """
        data = sanitized_png(read_bounded(path, MAX_SOURCE_IMAGE_BYTES))
        digest = content_digest(data)
        with self._lock:
            self._store_asset(digest, data)
        return digest

    def asset_published(self, digest: str) -> bool:
        """Read whether a current published profile references a raster.

        Args:
            digest (str): Requested content-addressed asset identity.
        Returns:
            bool: True if the asset belongs to a current public layout.
        """
        with self._lock:
            return digest in self._published_assets

    def asset_bytes(self, digest: str) -> bytes:
        """Read portable image bytes by an internal content-addressed identifier.

        Args:
            digest (str): Exact lowercase SHA-256 digest.
        Returns:
            bytes: Owned PNG bytes matching the identifier.
        Raises:
            ValueError: Invalid digest or damaged image.
            OSError: The owned local image is missing or unreadable.
        """
        if not DIGEST.fullmatch(digest):
            raise ValueError("Invalid overlay image identifier.")
        data = read_bounded(self.asset_dir / digest, MAX_ASSET_BYTES, owned=True)
        if content_digest(data) != digest:
            raise ValueError("The saved overlay image failed its integrity check.")
        return data

    def export_profile(self, profile_id: str, path: Path) -> None:
        """Export one published layout as a portable profile archive.

        Args:
            profile_id (str): Existing profile UUID.
            path (Path): Operator-selected ZIP destination.
        Returns:
            None: Writes the layout and its referenced images.
        """
        profile = self.get_profile(profile_id)
        profile["folder_id"] = None
        key = identity(profile["id"])
        export_archive(
            path, "profile", ProfileDocument(profiles={key: profile}, selected=key),
            self.asset_bytes,
        )

    def export_subtree(self, folder_id: str, path: Path) -> None:
        """Export a folder and all nested folders and published profiles.

        Args:
            folder_id (str): Source root folder UUID.
            path (Path): Operator-selected ZIP destination.
        Returns:
            None: Writes the source hierarchy and portable assets.
        """
        key = identity(folder_id)
        with self._lock:
            source = deepcopy(self._data)
        included = source.subtree(key)
        profiles = {
            profile_id: row for profile_id, row in source.profiles.items()
            if row["folder_id"] in included
        }
        folders = {folder: source.folders[folder] for folder in included}
        folders[key]["parent_id"] = None
        selected = source.selected if source.selected in profiles else next(iter(profiles), None)
        export_archive(
            path, "folder", ProfileDocument(profiles, folders, selected), self.asset_bytes,
        )

    def backup(self, path: Path) -> None:
        """Export the entire library including revision history and recoverable drafts.

        Args:
            path (Path): Operator-selected backup ZIP destination.
        Returns:
            None: Writes the current profile tree and every image it references.
        """
        with self._lock:
            snapshot = deepcopy(self._data)
        export_archive(path, "backup", snapshot, self.asset_bytes)

    def _publish_archive(
        self, document: ProfileDocument, assets: dict[str, bytes],
    ) -> None:
        """Make referenced content durable before a coherent archive publication.

        Args:
            document (ProfileDocument): Detached candidate library.
            assets (dict[str, bytes]): Sanitized portable PNG bytes by local digest.
        Returns:
            None: Atomically publishes after all referenced image writes succeed.
        """
        document.validate()
        referenced = {
            digest for profile in document.every_profile() for digest in asset_references(profile)
        }
        # Another restore can reuse these immutable bytes after an ambiguous
        # publication failure. Reads and exports follow verified references.
        for digest in sorted(referenced.intersection(assets)):
            self._store_asset(digest, assets[digest])
        self._commit(document)

    def import_archive(self, path: Path, conflict: str = "copy") -> list[JsonObject]:
        """Import a validated tree under an explicit identity conflict policy.

        Args:
            path (Path): Operator-selected portable overlay archive.
            conflict (str): Copy creates independent identities. Preserve requires
                unoccupied identities. Skip excludes conflicting subtrees or
                profiles. Replace updates profiles or folders with matching IDs.
        Returns:
            list[JsonObject]: Detached imported published profile documents.
        """
        if conflict not in {"copy", "preserve", "skip", "replace"}:
            raise ValueError("Unsupported overlay import conflict policy.")
        _kind, incoming, assets = read_archive(path)
        with self._lock:
            candidate = deepcopy(self._data)
            imported = _collect_import(candidate, incoming, conflict)
            self._publish_archive(candidate, assets)
            return [deepcopy(candidate.profiles[key]) for key in imported]

    def restore_backup(self, path: Path) -> list[JsonObject]:
        """Replace the library from an explicit complete backup restore.

        Args:
            path (Path): Operator-selected complete overlay backup.
        Returns:
            list[JsonObject]: Detached restored published profiles with original IDs.
        """
        kind, incoming, assets = read_archive(path)
        if kind != "backup":
            raise ValueError("Choose a complete overlay backup for restore.")
        with self._lock:
            incoming.settings = self._data.settings.copy()
            self._publish_archive(incoming, assets)
            return deepcopy(list(incoming.profiles.values()))
