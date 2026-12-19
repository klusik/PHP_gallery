# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_profiles.py
# Module Type: Overlay persistence integration tests
# Purpose: Verify atomic publication, reusable profiles and portable archives.
# Responsibilities: Exercise durable files, identity fences and recovery.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import io
import json
import stat
import tempfile
import unittest
import warnings
import zipfile
from concurrent.futures import ThreadPoolExecutor
from itertools import combinations
from pathlib import Path
from unittest.mock import patch
from uuid import uuid4

from PIL import Image, PngImagePlugin

from uploader.overlay import profiles
from uploader.overlay.profile_archive import content_digest, export_archive
from uploader.overlay.profile_schema import (
    HISTORY_LIMIT, PHASES, SCHEMA_VERSION, JsonObject, ProfileDocument, blank_profile,
    canvas_has_overflow, normalize_profile, resize_canvas,
)
from uploader.overlay.profiles import OverlayProfileStore
from uploader.qt_overlay_layout import effective_profile


def widget(kind: str = "text", group_id: str | None = None) -> JsonObject:
    """Return a small valid layout fixture with deeply owned widget settings.

    Args:
        kind (str): Requested widget type.
        group_id (str | None): Parent group UUID if testing an element hierarchy.
    Returns:
        JsonObject: Widget with identity, virtual geometry, style and settings.
    """
    return {
        "id": str(uuid4()), "kind": kind, "name": kind.title(), "group_id": group_id,
        "x": 40, "y": 65, "width": 220, "height": 80, "style": {"opacity": 0.8},
        "settings": {"text": "Flight notes"} if kind == "text" else {},
    }


class OverlayProfilesTests(unittest.TestCase):
    """Cover profile storage, archive safety and independent clone identities."""

    def setUp(self) -> None:
        """Create a fresh dedicated profile directory for each test.

        Returns:
            None: Provides a store and cleans up all restored fixture bytes.
        """
        working = tempfile.TemporaryDirectory()
        self.addCleanup(working.cleanup)
        self.root = Path(working.name)
        self.store = OverlayProfileStore(self.root / "source")

    def test_resize_preserves_nested_geometry_sparse_overrides_and_private_work(self) -> None:
        """Fit both generations while preserving group and phase inheritance.

        Returns:
            None: Checks geometry, locks, visibility, revision history and exact undo.
        """
        original = self.store.create_profile("Nested")
        key = original["id"]
        outer, inner = str(uuid4()), str(uuid4())
        visible, hidden = widget(group_id=inner), widget(group_id=outer)
        hidden["visible"] = False
        layout = {
            **original,
            "groups": [
                {"id": outer, "name": "Outer", "x": 90, "y": 45, "locked": True},
                {"id": inner, "name": "Inner", "group_id": outer, "x": 30, "y": 15},
            ],
            "widgets": [visible, hidden],
            "overrides": {
                "cruise": {outer: {"x": 120}, visible["id"]: {"width": 240}},
                "approach": {hidden["id"]: {"visible": True}},
            },
        }
        before = self.store.publish(key, layout)
        private = self.store.save_draft(key, {
            **before, "widgets": [{**visible, "x": 55}, hidden],
        })
        unaffected = self.store.get_profile()
        change = self.store.set_canvas_size(key, before["revision"], 3440, 1440, True)
        current = change.after
        self.assertEqual(current, self.store.get_profile(key))
        self.assertEqual((3440, 1440), (current["width"], current["height"]))
        parent, child = current["groups"]
        self.assertEqual((560, 60), (parent["x"], parent["y"]))
        self.assertEqual((40, 20, outer), (child["x"], child["y"], child["group_id"]))
        self.assertTrue(parent["locked"])
        self.assertFalse(current["widgets"][1]["visible"])
        self.assertAlmostEqual(160 / 3, current["widgets"][0]["x"])
        self.assertEqual(
            {"cruise": {outer: {"x": 600}, visible["id"]: {"width": 320}},
             "approach": {hidden["id"]: {"visible": True}}},
            current["overrides"],
        )
        self.assertFalse(canvas_has_overflow(current))
        self.assertTrue(canvas_has_overflow(resize_canvas(before, 200, 200, False)))
        self.assertEqual(unaffected, self.store.get_profile())
        self.assertEqual(before, self.store.history(key)[-1])
        self.assertNotEqual(change.after_draft["widgets"][0]["x"], current["widgets"][0]["x"])
        self.store.undo_canvas_size(change)
        restored = self.store.get_profile(key)
        self.assertEqual({**before, "revision": restored["revision"]}, restored)
        self.assertEqual({**private, "revision": restored["revision"]}, self.store.get_draft(key))
        with self.assertRaises(ValueError):
            self.store.undo_canvas_size(change)

    def test_optional_settings_recover_without_rolling_back_valid_profiles(self) -> None:
        """Keep current profile identities and private work when local settings are damaged.

        Returns:
            None: Repairs optional selection, safely disables output and retains original bytes.
        """
        current = self.store.create_from_template("IFR Airliner")
        self.store.select_profile(current["id"])
        draft = self.store.save_draft(current["id"], {**current, "width": 2560})
        raw = json.loads(self.store.path.read_bytes())
        raw["selected"] = str(uuid4())
        raw["settings"] = {"enabled": True, "port": "invalid"}
        damaged = json.dumps(raw).encode()
        self.store.path.write_bytes(damaged)
        reopened = OverlayProfileStore(self.store.root)
        self.assertIsNotNone(reopened.selected_profile_id)
        self.assertFalse(reopened.settings()["enabled"])
        self.assertEqual(current, reopened.published(current["id"]))
        self.assertEqual(draft, reopened.get_draft(current["id"]))
        self.assertEqual(damaged, reopened.recovery_path.read_bytes())

    def test_factory_templates_are_detached_and_restore_selection(self) -> None:
        """Create every starter profile while preserving the original template.

        Returns:
            None: Asserts template isolation and restart selection.
        """
        self.assertEqual(self.store.starter_templates(), (
            "Minimal", "IFR Airliner", "VFR General Aviation",
            "Full Flight", "Landing Only", "Empty",
        ))
        self.assertEqual(self.store.published()["name"], "Full Flight")
        for template in self.store.starter_templates():
            first = self.store.create_from_template(template)
            second = self.store.create_from_template(template)
            self.assertNotEqual(first["id"], second["id"])
            if first["widgets"]:
                self.assertNotEqual(first["widgets"], second["widgets"])
            self.store.rename_item(first["id"], "Pilot copy")
            self.assertEqual(self.store.get_profile(second["id"])["name"], template)
        self.store.select_profile(second["id"])
        reopened = OverlayProfileStore(self.store.root)
        self.assertEqual(reopened.selected_profile_id, second["id"])
        self.assertEqual(reopened.settings()["enabled"], False)

    def test_factory_views_resolve_phase_visibility(self) -> None:
        """Check effective factory layouts against the viewer's flight context.

        Returns:
            None: Asserts contact eligibility, takeoff withdrawal, useful
                phase content, and bounds and separation at OBS canvas size.
        """
        live_metrics = {"altitude", "agl", "ias", "vertical_speed", "ground_speed"}
        for template in self.store.starter_templates():
            with self.subTest(template=template):
                profile = self.store.create_from_template(template)
                views = {
                    phase: {
                        item["kind"]: item
                        for item in effective_profile(profile, phase)["widgets"]
                        if item["visible"]
                    }
                    for phase in PHASES
                }
                for phase, visible in views.items():
                    self.assertEqual(
                        "landing" in visible,
                        template != "Empty" and phase in {"landing", "taxi", "parked"},
                    )
                    for item in visible.values():
                        self.assertGreaterEqual(item["x"], 0)
                        self.assertGreaterEqual(item["y"], 0)
                        self.assertLessEqual(item["x"] + item["width"], profile["width"])
                        self.assertLessEqual(item["y"] + item["height"], profile["height"])
                    for first, second in combinations(visible.values(), 2):
                        self.assertTrue(
                            first["x"] + first["width"] <= second["x"]
                            or second["x"] + second["width"] <= first["x"]
                            or first["y"] + first["height"] <= second["y"]
                            or second["y"] + second["height"] <= first["y"],
                            (template, phase, first["kind"], second["kind"]),
                        )
                if template in {"Empty", "Landing Only"}:
                    self.assertTrue(all(visible.keys() <= {"landing"} for visible in views.values()))
                    continue
                self.assertIn("aircraft", views["preflight"])
                self.assertIn("flight", views["preflight"])
                self.assertFalse(live_metrics & views["preflight"].keys())
                self.assertIn("ground_speed", views["taxi"])
                self.assertNotIn("departure", views["taxi"])
                self.assertIn("ias", views["takeoff"])
                self.assertTrue({"departure", "agl"}.isdisjoint(views["climb"]))
                self.assertTrue({"altitude", "progress"} <= views["cruise"].keys())
                self.assertNotIn("vertical_speed", views["cruise"])
                self.assertIn("destination", views["descent"])
                self.assertTrue({"destination", "ias"} <= views["approach"].keys())
                self.assertNotIn("map", views["approach"])
                self.assertIn("statistics", views["parked"])
                self.assertFalse(live_metrics & views["parked"].keys())
                self.assertTrue(all(item["settings"]["hide_unavailable"] for item in profile["widgets"]))
                if template != "Minimal":
                    self.assertIn("departure", views["takeoff"])
                    self.assertIn("vertical_speed", views["climb"])
                    planned = views["preflight"]["map"]
                    cruise = views["cruise"]["map"]
                    self.assertEqual(planned["id"], cruise["id"])
                    self.assertFalse(planned["settings"]["show_aircraft"])
                    self.assertNotIn("show_aircraft", cruise["settings"])

    def test_new_factory_copy_preserves_saved_profiles_and_drafts(self) -> None:
        """Load existing layouts independently of the current starter data.

        Returns:
            None: Asserts selection, saved template copies, published revisions,
                unpublished work and standalone widget IDs survive a new copy.
        """
        older = self.store.create_profile("Minimal")
        previous = self.store.publish(older["id"], {**older, "widgets": [widget("altitude")]})
        user = self.store.create_profile("Full Flight")
        live = self.store.publish(user["id"], {**user, "widgets": [widget()]})
        draft = self.store.save_draft(user["id"], {**live, "theme": {"color": "#223344"}})
        self.store.select_profile(user["id"])

        reopened = OverlayProfileStore(self.store.root)
        newer = reopened.create_from_template("Full Flight")
        self.assertIn("progress", {
            entry["kind"] for entry in effective_profile(newer, "cruise")["widgets"]
            if entry["visible"]
        })
        self.assertEqual(reopened.published(older["id"]), previous)
        self.assertEqual(reopened.published(), live)
        self.assertEqual(reopened.get_draft(user["id"]), draft)
        self.assertEqual(reopened.published_widget(live["widgets"][0]["id"]), (live, live["widgets"][0]))

    def test_draft_history_and_restore_preserve_publication(self) -> None:
        """Recover drafts independently and inspect and stage earlier revisions.

        Returns:
            None: Asserts explicit Apply, Cancel and retained revision semantics.
        """
        initial = self.store.get_profile()
        key = initial["id"]
        draft = {**initial, "theme": {"color": "#2df"}, "widgets": [*initial["widgets"], widget()]}
        self.store.save_draft(key, draft)
        self.assertEqual(self.store.published(), initial)
        reopened = OverlayProfileStore(self.store.root)
        self.assertEqual(reopened.get_draft(key)["theme"]["color"], "#2df")
        self.assertEqual(reopened.published(), initial)
        updated = reopened.publish(key, reopened.get_draft(key))
        self.assertEqual(updated["revision"], 1)
        self.assertEqual(reopened.revision(key, 0), initial)
        self.assertIsNone(reopened.get_draft(key))

        staged = reopened.restore_revision(key, 0)
        self.assertEqual(staged["widgets"], initial["widgets"])
        self.assertEqual(reopened.published(), updated)
        reopened.discard_draft(key)
        self.assertEqual(reopened.published(), updated)
        with self.assertRaisesRegex(ValueError, "publication changed"):
            reopened.publish(key, draft)
        restored = reopened.publish(key, reopened.restore_revision(key, 0))
        self.assertEqual(restored["revision"], 2)
        self.assertEqual(restored["widgets"], initial["widgets"])

    def test_revision_history_is_bounded_and_no_op_does_not_publish(self) -> None:
        """Keep exactly the most recent prior versions after repeated edits.

        Returns:
            None: Asserts history retention and publication idempotence.
        """
        profile = self.store.get_profile()
        key = profile["id"]
        for index in range(HISTORY_LIMIT + 2):
            profile["theme"]["font_size"] = 20 + index
            profile = self.store.publish(key, profile)
        self.assertEqual(profile["revision"], HISTORY_LIMIT + 2)
        self.assertEqual(
            [old["revision"] for old in self.store.history(key)],
            list(range(2, HISTORY_LIMIT + 2)),
        )
        self.assertEqual(self.store.publish(key, profile), profile)
        self.assertEqual(len(self.store.history(key)), HISTORY_LIMIT)

    def test_subtree_move_copy_and_delete_keep_whole_layout_graphs(self) -> None:
        """Move identities intact and copy a deep subtree into independent objects.

        Returns:
            None: Asserts hierarchy, stable URL lookup and independent copies.
        """
        outer = self.store.create_folder("Outer")
        inner = self.store.create_folder("Inner", outer["id"])
        tail = self.store.create_folder("Leaf", inner["id"])
        destination = self.store.create_folder("Destination")
        profile = self.store.create_profile("Scene", tail["id"])
        widget_group = str(uuid4())
        child = widget(group_id=widget_group)
        profile.update(
            groups=[{"id": widget_group, "name": "Instrument group", "x": 12, "y": 0}],
            widgets=[child], overrides={"cruise": {child["id"]: {"visible": False}}},
        )
        self.store.publish(profile["id"], profile)
        with self.assertRaisesRegex(ValueError, "outside"):
            self.store.move(outer["id"], tail["id"])
        self.assertEqual(self.store.move(outer["id"], destination["id"]), outer["id"])
        self.store.rename_item(tail["id"], "Flight scenes")
        self.store.rename_item(profile["id"], "Renamed scene")
        owner, matched = self.store.published_widget(child["id"])
        self.assertEqual(owner["id"], profile["id"])
        self.assertEqual(matched["id"], child["id"])

        copied = self.store.copy(outer["id"])
        copied_folder_id = next(
            row["id"] for row in self.store.list_folders() if row["parent_id"] == copied
        )
        copied_tail_id = next(
            row["id"] for row in self.store.list_folders() if row["parent_id"] == copied_folder_id
        )
        clone = next(row for row in self.store.list_profiles() if row["folder_id"] == copied_tail_id)
        self.assertNotEqual(clone["id"], profile["id"])
        self.assertNotEqual(clone["groups"][0]["id"], widget_group)
        copy_widget = clone["widgets"][0]
        self.assertEqual(copy_widget["group_id"], clone["groups"][0]["id"])
        self.assertEqual(clone["overrides"]["cruise"], {copy_widget["id"]: {"visible": False}})
        copy_widget["settings"]["text"] = "Independent"
        self.store.publish(clone["id"], clone)
        self.assertEqual(
            self.store.get_profile(profile["id"])["widgets"][0]["settings"]["text"],
            "Flight notes",
        )
        self.store.select_profile(profile["id"])
        self.store.delete_folder(outer["id"])
        self.assertIsNone(self.store.published(profile["id"]))
        self.assertIsNone(self.store.published_widget(child["id"]))
        self.assertEqual(self.store.get_profile(clone["id"])["id"], clone["id"])
        self.assertNotEqual(self.store.selected_profile_id, profile["id"])

    def test_validation_rejects_cycles_nonliteral_styles_and_bad_geometry(self) -> None:
        """Reject group loops and unsafe or out-of-range presentation inputs.

        Returns:
            None: Asserts admission rejects invalid candidate layouts.
        """
        profile = self.store.get_profile()
        key = profile["id"]
        group_id = str(uuid4())
        for unsafe in (
            {**profile, "width": 0},
            {**profile, "width": True},
            {**profile, "theme": {"background": "url(https://example.invalid/a)"}},
            {**profile, "groups": [{"id": group_id, "name": "Cycle", "group_id": group_id}]},
            {**profile, "widgets": [{**widget(), "x": float("nan")}]},
            {**profile, "widgets": [widget(group_id=group_id)]},
            {**profile, "overrides": {"cruise": {group_id: {"visible": False}}}},
        ):
            with self.subTest(value=unsafe):
                with self.assertRaises(ValueError):
                    self.store.publish(key, unsafe)
        self.assertEqual(self.store.get_profile(), profile)

    def test_version_one_placement_migrates_with_original_identities(self) -> None:
        """Migrate older persisted folder and profile records in place.

        Returns:
            None: Asserts original layout and tree identities survive migration.
        """
        parent_id = str(uuid4())
        profile = blank_profile("Original")
        path = self.root / "legacy"
        path.mkdir()
        (path / "profiles.json").write_text(json.dumps({
            "version": 1, "folders": [{"id": parent_id, "name": "Archive", "parent_id": None}],
            "profiles": {profile["id"]: profile}, "placement": {profile["id"]: parent_id},
            "selected": profile["id"], "settings": {"enabled": False, "port": 18769},
        }), encoding="utf-8")
        migrated = OverlayProfileStore(path)
        self.assertEqual(migrated.get_profile()["folder_id"], parent_id)
        self.assertEqual(migrated.selected_profile_id, profile["id"])
        self.assertEqual(migrated.settings()["port"], 18769)
        saved = json.loads(migrated.path.read_text(encoding="utf-8"))
        self.assertEqual(saved["version"], SCHEMA_VERSION)
        self.assertEqual(saved["folders"][parent_id]["name"], "Archive")

    def test_corrupt_primary_retains_original_and_recovers_prior_layout(self) -> None:
        """Keep the original damaged bytes and expose the last verified library.

        Returns:
            None: Asserts local recovery and retention of the malformed file.
        """
        profile = self.store.get_profile()
        key = profile["id"]
        self.store.rename_item(key, "Before corruption")
        self.store.rename_item(key, "Current")
        self.store.path.write_bytes(b'{"version":')
        with self.assertLogs(level="WARNING"):
            recovered = OverlayProfileStore(self.store.root)
        self.assertIsNotNone(recovered.recovery_path)
        self.assertEqual(recovered.recovery_path.read_bytes(), b'{"version":')
        self.assertEqual(recovered.get_profile()["name"], "Before corruption")
        self.assertFalse(recovered.settings()["enabled"])
        self.assertEqual(OverlayProfileStore(recovered.root).get_profile()["id"], key)

    def test_failed_publication_preserves_in_memory_and_disk_generation(self) -> None:
        """Keep both readers and restart on the prior profile when a write fails.

        Returns:
            None: Asserts atomic rollback for a write failure.
        """
        initial = self.store.get_profile()
        path = self.store.path
        before = path.read_bytes()
        original_write = profiles.atomic_write_bytes

        def failing_write(destination: Path, data: bytes, **flags: bool) -> None:
            """Inject an unavailable destination after the previous backup write.

            Args:
                destination (Path): Exact pending storage target.
                data (bytes): Bytes to commit.
                **flags (bool): Atomic writer sync and readback controls.
            Returns:
                None: Delegates writes to the unaffected previous-version path.
            """
            if destination == path:
                raise OSError("Injected overlay publication failure.")
            original_write(destination, data, **flags)

        with patch.object(profiles, "atomic_write_bytes", failing_write):
            with self.assertRaisesRegex(OSError, "Injected"):
                self.store.publish(
                    initial["id"], {**initial, "widgets": [*initial["widgets"], widget()]},
                )
        self.assertEqual(self.store.published(), initial)
        self.assertEqual(path.read_bytes(), before)
        self.assertEqual(OverlayProfileStore(self.store.root).get_profile(), initial)

    def test_concurrent_publications_reject_the_stale_revision(self) -> None:
        """Publish one contender and fail the other with its now-old fence.

        Returns:
            None: Asserts a concurrent obsolete edit cannot override a new revision.
        """
        initial = self.store.get_profile()
        key = initial["id"]

        def attempt(color: str) -> bool:
            """Try a targeted publication against the original revision.

            Args:
                color (str): Distinct literal test contender color.
            Returns:
                bool: True if committed, False on optimistic conflict.
            """
            try:
                self.store.publish(key, {**initial, "theme": {"color": color}})
            except ValueError:
                return False
            return True

        with ThreadPoolExecutor(max_workers=2) as workers:
            outcomes = list(workers.map(attempt, ("#fff", "#000")))
        self.assertCountEqual(outcomes, [True, False])
        self.assertEqual(self.store.get_profile()["revision"], 1)

    def add_logo(self, name: str, pixel: tuple[int, int, int, int]) -> str:
        """Import a raster with known pixels and extra source-only metadata.

        Args:
            name (str): Local fixture filename.
            pixel (tuple[int, int, int, int]): RGBA pixel in the fixture.
        Returns:
            str: Portable sanitized content digest.
        """
        source = self.root / name
        info = PngImagePlugin.PngInfo()
        info.add_text("Description", name)
        with Image.new("RGBA", (8, 8), pixel) as raster:
            raster.save(source, pnginfo=info)
        return self.store.add_asset(source)

    def test_subtree_export_and_backup_restore_assets_drafts_and_history(self) -> None:
        """Round-trip hierarchy and references without relying on original files.

        Returns:
            None: Asserts portable base and phase assets and exact backup identities.
        """
        day = self.add_logo("day.png", (10, 20, 30, 94))
        self.assertEqual(day, self.add_logo("same.png", (10, 20, 30, 94)))
        night = self.add_logo("night.png", (20, 10, 5, 184))
        folder = self.store.create_folder("Streaming")
        nested = self.store.create_folder("IFR", folder["id"])
        profile = self.store.create_profile("Portable panels", nested["id"])
        key = profile["id"]
        logo = {**widget("image"), "settings": {"asset": day}}
        profile["widgets"] = [logo]
        profile["overrides"] = {"cruise": {logo["id"]: {"settings": {"asset": night}}}}
        profile = self.store.publish(key, profile)
        self.store.save_draft(key, {**profile, "theme": {"color": "#fff"}})
        self.store.select_profile(key)
        self.store.set_settings(enabled=True, port=18767)

        exported = self.root / "folder.zip"
        self.store.export_subtree(folder["id"], exported)
        backup = self.root / "backup.zip"
        self.store.backup(backup)
        for file in ("day.png", "same.png", "night.png"):
            (self.root / file).unlink()

        destination = OverlayProfileStore(self.root / "destination")
        imported = destination.import_archive(exported, conflict="preserve")
        self.assertEqual(imported[0]["id"], key)
        self.assertEqual(imported[0]["folder_id"], nested["id"])
        self.assertEqual(len(destination.list_folders()), 2)
        with self.assertRaisesRegex(ValueError, "conflict"):
            destination.import_archive(exported, conflict="preserve")
        self.assertEqual(destination.import_archive(exported, conflict="skip"), [])
        copy = destination.import_archive(exported, conflict="copy")[0]
        self.assertNotEqual(copy["id"], key)
        self.assertNotEqual(copy["widgets"][0]["id"], logo["id"])
        destination.restore_backup(backup)
        self.assertEqual(destination.selected_profile_id, key)
        self.assertFalse(destination.settings()["enabled"])
        restored = destination.get_profile()
        self.assertEqual(restored["widgets"][0]["id"], logo["id"])
        self.assertEqual(destination.get_draft(key)["theme"], {"color": "#fff"})
        self.assertEqual(destination.history(key)[0]["widgets"], [])
        for digest, expected in ((day, (10, 20, 30, 94)), (night, (20, 10, 5, 184))):
            with Image.open(io.BytesIO(destination.asset_bytes(digest))) as raster:
                self.assertEqual(raster.getpixel((0, 0)), expected)
                self.assertNotIn("Description", raster.info)

    def test_archive_rejects_unsafe_entries_and_deceptive_images(self) -> None:
        """Reject unknown paths, duplicate names, links and non-raster payloads.

        Returns:
            None: Asserts invalid archives leave the current library unchanged.
        """
        valid = self.root / "valid.zip"
        self.store.export_profile(self.store.selected_profile_id, valid)
        for entry, link in (
            ("../unexpected.txt", False),
            ("manifest.json", False),
            ("assets/" + "a" * 64 + ".png", True),
        ):
            with self.subTest(entry=entry):
                bad = self.root / "bad.zip"
                bad.write_bytes(valid.read_bytes())
                with warnings.catch_warnings():
                    warnings.simplefilter("ignore", UserWarning)
                    with zipfile.ZipFile(bad, "a") as archive:
                        row = zipfile.ZipInfo(entry)
                        row.create_system = 3
                        row.external_attr = (
                            (stat.S_IFLNK if link else stat.S_IFREG) | 0o600
                        ) << 16
                        archive.writestr(row, "untrusted marker")
                with self.assertRaisesRegex(ValueError, "unsafe"):
                    self.store.import_archive(bad)
        profile = self.store.get_profile()
        data = b"<html>not an image</html>"
        reference = content_digest(data)
        profile["widgets"].append({**widget("image"), "settings": {"asset": reference}})
        profile = normalize_profile(profile)
        fake = self.root / "fake.zip"
        export_archive(
            fake, "profile",
            ProfileDocument(profiles={profile["id"]: profile}, selected=profile["id"]),
            lambda digest: data,
        )
        with self.assertRaisesRegex(ValueError, "supported raster"):
            self.store.import_archive(fake)
        self.assertEqual(len(self.store.list_profiles()), 1)
