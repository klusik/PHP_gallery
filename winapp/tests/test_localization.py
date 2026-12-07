# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_localization.py
# Module Type: Qt-free Catalog Regression Tests
# Purpose: Validate localized Qt-visible strings and catalog completeness.
# Responsibilities: Check pending operation copy and exact translation coverage.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Exercise the shared message catalogs without a desktop UI backend."""

import ast
from pathlib import Path
from string import Formatter
import sys
import unittest

import polib

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.flight_report_translations import tr
from uploader.localization import (
    CATALOG_DIRECTORY, DEFAULT_LANGUAGE, LANGUAGE_NAMES, load_catalog,
)

class CatalogTests(unittest.TestCase):

    """Validate all application gettext calls and translations from source."""

    def test_photos_context_pending_messages_are_localized(self) -> None:
        """Keep every new contextual operation status translated.

        Returns:
            None: All supported Photos UI languages describe pending work.
        """
        keys = (
            'photos_workspace_visibility_saving',
            'photos_workspace_photo_visibility_saving',
            'photos_workspace_create_saving',
        )
        expected = {
            'en': (
                'Saving gallery visibility…', 'Saving photo visibility…',
                'Creating gallery…',
            ),
            'cs': (
                'Ukládám změnu viditelnosti galerie…',
                'Ukládám změnu viditelnosti fotky…', 'Vytvářím galerii…',
            ),
            'de': (
                'Galeriesichtbarkeit wird gespeichert…',
                'Fotosichtbarkeit wird gespeichert…', 'Galerie wird erstellt…',
            ),
            'sv': (
                'Sparar galleriets synlighet…', 'Sparar fotots synlighet…',
                'Skapar galleriet…',
            ),
        }
        for language, messages in expected.items():
            with self.subTest(language=language):
                self.assertEqual(messages, tuple(tr(language, key) for key in keys))

    def test_catalogs_cover_literals_and_keep_format_fields(self) -> None:
        """Verify exact key coverage, parsing and formatting in each GNU catalog.

        Returns:
            None: Reports missing, obsolete or untranslated entries by locale.
        """
        sources = [
            WINAPP_DIR / "gallery_watch_upload.pyw",
            *(WINAPP_DIR / "uploader").rglob("*.py"),
        ]
        messages = set()
        for source in sources:
            tree = ast.parse(source.read_text(encoding="utf-8-sig"), filename=str(source))
            for node in ast.walk(tree):
                if (
                    isinstance(node, ast.Call)
                    and isinstance(node.func, ast.Name)
                    and node.func.id in {"gettext", "gettext_noop"}
                    and node.args and isinstance(node.args[0], ast.Constant)
                    and isinstance(node.args[0].value, str)
                ):
                    messages.add(node.args[0].value)

        parser = Formatter()
        self.assertTrue(messages)
        self.assertEqual("Settings", load_catalog(DEFAULT_LANGUAGE).gettext("Settings"))
        for locale in LANGUAGE_NAMES:
            if locale == DEFAULT_LANGUAGE:
                continue
            with self.subTest(locale=locale):
                path = CATALOG_DIRECTORY / locale / "LC_MESSAGES" / "winapp.po"
                catalog = polib.pofile(str(path), check_for_duplicates=True)
                compiled = load_catalog(locale)
                self.assertEqual(locale, catalog.metadata["Language"])
                self.assertSetEqual(messages, {entry.msgid for entry in catalog if not entry.obsolete})
                for entry in catalog:
                    self.assertTrue(entry.translated() and entry.msgstr.strip(), entry.msgid)
                    self.assertEqual(
                        sorted((field, spec, conversion) for _, field, spec, conversion
                               in parser.parse(entry.msgid) if field is not None),
                        sorted((field, spec, conversion) for _, field, spec, conversion
                               in parser.parse(entry.msgstr) if field is not None),
                        entry.msgid,
                    )
                    self.assertEqual(entry.msgstr, compiled.gettext(entry.msgid))
