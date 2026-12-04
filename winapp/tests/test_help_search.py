# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_help_search.py
# Module Type: Unit Test
# Purpose: Protect offline help search semantics shared by GUI backends.
# Responsibilities: Check matching, ranking, live metadata and repeatable timing.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify shared help search ranking and metadata-cache behavior."""

import math
import sys
from pathlib import Path
import time
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from uploader.help_search import HelpEntry, HelpIndex

# Purpose: Stabilize benchmark work while avoiding a machine-dependent limit.
# Type: int. Units: search calls. Scope: one timing observation in this module.
# Consumers: HelpSearchTests.test_timing_observation_is_finite_without_machine_threshold.
# Rationale: Repeated calls reduce timer granularity noise in reported evidence.
BENCHMARK_REPETITIONS = 100


class HelpSearchTests(unittest.TestCase):
    """Exercise the shared search contract with small deterministic entries."""

    def setUp(self) -> None:
        """Create a fresh index and representative menu, topic and setting data.

        Returns:
            None: Stores test fixtures on this test case.
        """
        self.index = HelpIndex()
        self.entries = (
            HelpEntry(
                "flight.export",
                "menu",
                "Export PDF",
                ("Flights", "Saved flights", "Export PDF"),
                "Ctrl+Shift+E",
                "Save flight report as a document",
                ("flight document", "print flight", "ulozit let"),
                ("saved_flights",),
            ),
            HelpEntry(
                "flight.export.legacy",
                "menu",
                "Export PDF",
                ("Archive", "Export PDF"),
                aliases=("old flight report",),
            ),
            HelpEntry(
                "topic.upload",
                "topic",
                "Upload queue",
                description="Pause and resume an upload",
                aliases=("send photos", "nahravani"),
                contexts=("upload_queue",),
            ),
            HelpEntry(
                "setting.theme",
                "setting",
                "Appearance",
                path=("Settings", "Appearance"),
                description="Change application theme",
                aliases=("dark mode", "vzhled"),
            ),
        )

    def test_exact_and_prefix_label_matches_rank_first(self) -> None:
        """Prefer exact visible wording, then its label prefix.

        Returns:
            None: Confirms both exact and prefix label ranking.
        """
        exact = self.index.search(self.entries, "export pdf")
        self.assertEqual(
            ("flight.export", "flight.export.legacy"),
            tuple(entry.entry_id for entry in exact),
        )
        prefix = self.index.search(self.entries, "export")
        self.assertEqual("flight.export", prefix[0].entry_id)

    def test_path_description_alias_and_multiple_words_are_searchable(self) -> None:
        """Find entries through breadcrumbs, descriptions and phrase aliases.

        Returns:
            None: Confirms user intent terms reach the relevant records.
        """
        cases = {
            "saved flights": "flight.export",
            "pause upload": "topic.upload",
            "print flight": "flight.export",
            "photos send": "topic.upload",
        }
        for query, expected_id in cases.items():
            with self.subTest(query=query):
                results = self.index.search(self.entries, query)
                self.assertIn(expected_id, tuple(item.entry_id for item in results))

    def test_case_accents_czech_alias_and_hyphen_normalize(self) -> None:
        """Match case, accents, Czech wording and punctuation variants.

        Returns:
            None: Confirms normalized searches resolve the same entry.
        """
        self.assertEqual("topic.upload", self.index.search(
            self.entries, "NAHRÁVÁNÍ"
        )[0].entry_id)
        self.assertEqual("setting.theme", self.index.search(
            self.entries, "dark-mode"
        )[0].entry_id)
        self.assertEqual("flight.export", self.index.search(
            self.entries, "ulozit let"
        )[0].entry_id)

    def test_shortcut_chords_and_conservative_typo_are_searchable(self) -> None:
        """Search full shortcut chords and tolerate a simple typo.

        Returns:
            None: Confirms shortcut and fuzzy matching behavior.
        """
        self.assertEqual("flight.export", self.index.search(
            self.entries, "Ctrl+Shift+E"
        )[0].entry_id)
        mac_entry = HelpEntry(
            "flight.export.mac", "menu", "Export PDF", shortcut="⌘⇧E"
        )
        self.assertEqual("flight.export.mac", self.index.search(
            (mac_entry,), "Cmd+Shift+E"
        )[0].entry_id)
        self.assertEqual((mac_entry,), self.index.search(
            (*self.entries, mac_entry), "Command+Shift+E",
        ))
        settings = HelpEntry('setting.open', 'setting', 'Settings', shortcut='Ctrl+,')
        self.assertEqual((settings,), self.index.search((*self.entries, settings), 'Ctrl+,'))
        self.assertIn("flight.export", tuple(
            entry.entry_id for entry in self.index.search(self.entries, "exprot")
        ))

    def test_partial_multiword_typos_do_not_return_unrelated_entries(self) -> None:
        """Require all query words instead of ranking one weak fuzzy token.

        Returns:
            None: Confirms useful multiword intent filters out partial matches.
        """
        entries = (
            HelpEntry("save", "menu", "Save settings"),
            HelpEntry("flight", "menu", "Flight details"),
            HelpEntry("report", "topic", "Report help"),
        )
        self.assertEqual((), self.index.search(entries, "save flight document"))
        self.assertEqual((), self.index.search(entries, "zzzz !!!"))
        self.assertEqual((), self.index.search(entries, "!!! +++"))

    def test_context_breaks_duplicate_label_ties_but_not_stronger_matches(self) -> None:
        """Use context for equal labels without overriding stronger text.

        Returns:
            None: Confirms context preference is a tie breaker only.
        """
        duplicates = (
            HelpEntry("unrelated", "menu", "Open", contexts=("other",)),
            HelpEntry("contextual", "menu", "Open", contexts=("current",)),
        )
        results = self.index.search(duplicates, "open", contexts=("current",))
        self.assertEqual("contextual", results[0].entry_id)
        exact_and_context = (
            HelpEntry("exact", "menu", "Open"),
            HelpEntry("contextual-prefix", "menu", "Open panel", contexts=("current",)),
        )
        results = self.index.search(
            exact_and_context, "open", contexts=("current",)
        )
        self.assertEqual("exact", results[0].entry_id)

    def test_group_order_and_deterministic_duplicate_label_results(self) -> None:
        """Group result kinds consistently and preserve duplicate labels.

        Returns:
            None: Confirms each authorized duplicate is retained deterministically.
        """
        entries = self.entries + (
            HelpEntry("topic.export", "topic", "Export PDF"),
            HelpEntry("setting.export", "setting", "Export PDF"),
        )
        results = self.index.search(entries, "export pdf")
        self.assertEqual(
            ("flight.export", "flight.export.legacy", "topic.export", "setting.export"),
            tuple(item.entry_id for item in results),
        )
        self.assertEqual(results, self.index.search(entries, "export pdf"))

    def test_empty_query_returns_all_topics_with_context_first(self) -> None:
        """Offer every topic with context-relevant suggestions at the top.

        Returns:
            None: Confirms general topics remain available without a context.
        """
        topics = self.entries + (
            HelpEntry("topic.guide", "topic", "User guide"),
            HelpEntry("topic.shortcuts", "topic", "Keyboard shortcuts"),
        )
        results = self.index.search(topics, "   ", contexts=("upload_queue",))
        self.assertEqual(
            ("topic.upload", "topic.shortcuts", "topic.guide"),
            tuple(item.entry_id for item in results),
        )
        self.assertEqual(
            {"topic.upload", "topic.guide", "topic.shortcuts"},
            {item.entry_id for item in self.index.search(topics, "")},
        )
        self.assertEqual((), self.index.search(self.entries, "unknown phrase"))

    def test_context_availability_and_live_breadcrumbs_do_not_stale_cache(self) -> None:
        """Use current contexts, availability and relocated names per call.

        Returns:
            None: Confirms live presentation state is not captured in cached terms.
        """
        original = self.entries[0]
        unavailable = HelpEntry(
            original.entry_id,
            original.kind,
            original.label,
            original.path,
            original.shortcut,
            original.description,
            original.aliases,
            original.contexts,
            "Unavailable while no saved flight is selected.",
        )
        relocated = HelpEntry(
            original.entry_id,
            original.kind,
            "Create report",
            ("Reports", "Create report"),
            original.shortcut,
            original.description,
            original.aliases,
            original.contexts,
            unavailable.unavailable,
        )
        self.assertEqual("flight.export", self.index.search(
            (unavailable,), "export pdf", contexts=("saved_flights",)
        )[0].entry_id)
        self.assertEqual("flight.export", self.index.search(
            (relocated,), "create report"
        )[0].entry_id)
        self.assertEqual("flight.export", self.index.search(
            (relocated,), "ctrl shift e"
        )[0].entry_id)
        self.assertEqual("Reports", self.index.search(
            (relocated,), "reports"
        )[0].path[0])

    def test_timing_observation_is_finite_without_machine_threshold(self) -> None:
        """Record repeatable local search timing without a hardware gate.

        The fixture size and repetition count are fixed, while elapsed time is
        only checked for finiteness. CI can report the observation without
        treating machine speed as correctness evidence.

        Returns:
            None: Confirms every measured search returns a finite duration.
        """
        started = time.perf_counter()
        for _ in range(BENCHMARK_REPETITIONS):
            self.index.search(self.entries, "save flight report")
        elapsed = time.perf_counter() - started
        per_search = elapsed / BENCHMARK_REPETITIONS
        self.assertTrue(math.isfinite(per_search))
        self.assertGreaterEqual(per_search, 0.0)


if __name__ == "__main__":
    unittest.main()
