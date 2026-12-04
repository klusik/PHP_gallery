# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/help_search.py
# Module Type: Shared application search
# Purpose: Rank local help, menu and setting entries from user language.
# Responsibilities: Normalize metadata, cache prepared terms and rank matches.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Provide toolkit-independent search for WinApp help entries."""

from dataclasses import dataclass
from difflib import SequenceMatcher
from typing import Iterable, Literal
import unicodedata


HelpKind = Literal["menu", "topic", "setting"]

_ACCELERATOR_SYMBOLS = str.maketrans({
    '⌘': ' cmd ', '⇧': ' shift ', '⌥': ' alt ', '⌃': ' ctrl ',
})
_ACCELERATOR_WORDS = {'command': 'cmd', 'control': 'ctrl', 'option': 'alt'}

# Keep fuzzy matching conservative so unrelated commands do not appear.
FUZZY_MINIMUM_TOKEN_LENGTH = 4
"""Minimum token length considered for typo matching.

Type: int
Units: Unicode characters
Scope: Single-token fuzzy comparisons during HelpIndex.search.
Consumers: HelpIndex._token_matches.
Rationale: Short-word fuzzy matches create too many accidental results.
"""
FUZZY_MINIMUM_SIMILARITY = 0.78
"""Minimum normalized similarity accepted for fuzzy token matching.

Type: float
Units: Similarity ratio from zero to one
Scope: Single-token fuzzy comparisons during HelpIndex.search.
Consumers: HelpIndex._token_matches.
Rationale: Allows common one-character typos while rejecting weak matches.
"""
EXACT_LABEL_SCORE = 1000
"""Score an exact label above every other text match.

Type: int
Units: Relevance points
Scope: HelpIndex._match_score results for complete label equality.
Consumers: HelpIndex.search ranking.
Rationale: A requested visible command name must lead supporting text.
"""
LABEL_PREFIX_SCORE = 900
"""Score a label prefix below exact equality and above other fields.

Type: int
Units: Relevance points
Scope: HelpIndex._match_score results for label-prefix queries.
Consumers: HelpIndex.search ranking.
Rationale: Label prefixes are stronger evidence than breadcrumb or alias hits.
"""
FIELD_PHRASE_SCORE = 800
"""Score a phrase found in any normalized searchable field.

Type: int
Units: Relevance points
Scope: HelpIndex._match_score results for phrase containment.
Consumers: HelpIndex.search ranking.
Rationale: Full user phrases should lead token-only and partial matches.
"""
ALL_TOKEN_SCORE = 650
"""Base score for queries whose tokens are all covered.

Type: int
Units: Relevance points
Scope: HelpIndex._match_score complete token coverage.
Consumers: HelpIndex.search ranking.
Rationale: Complete token coverage outranks incomplete coverage.
"""
RELEVANCE_SCALE = 100
"""Scale match relevance before adding a small context tie preference.

Type: int
Units: Relevance points per match point
Scope: HelpIndex.search ordering of text relevance and context overlap.
Consumers: Scored result sorting.
Rationale: Prevent context overlap from outranking a stronger text match.
"""


@dataclass(frozen=True)
class HelpEntry:
    """Describe one searchable help, menu or setting result.

    Attributes:
        entry_id (str): Stable identifier independent of displayed wording.
        kind (HelpKind): Result category used for grouped ordering.
        label (str): Current user-facing name.
        path (tuple[str, ...]): Live breadcrumb including the target label.
        shortcut (str): Existing keyboard shortcut, if any.
        description (str): Short functional description.
        aliases (tuple[str, ...]): User phrases and localized synonyms.
        contexts (tuple[str, ...]): Context identifiers relevant to the entry.
        unavailable (str): Localized availability guidance, or empty if usable.
    """

    entry_id: str
    kind: HelpKind
    label: str
    path: tuple[str, ...] = ()
    shortcut: str = ""
    description: str = ""
    aliases: tuple[str, ...] = ()
    contexts: tuple[str, ...] = ()
    unavailable: str = ""


@dataclass(frozen=True)
class _PreparedEntry:
    """Hold normalized searchable terms for one immutable entry."""

    entry: HelpEntry
    label: str
    fields: tuple[str, ...]
    tokens: frozenset[str]


class HelpIndex:
    """Search supplied entries while caching only immutable metadata terms.

    The instance cache is keyed by searchable metadata only. Callers pass live
    entries, contexts and availability on each search, so UI state is never
    captured in the index.
    """

    def __init__(self) -> None:
        """Initialize an empty prepared-term cache.

        Returns:
            None: The instance is ready to search entries.
        """
        self._prepared: dict[
            tuple[str, tuple[str, ...], str, tuple[str, ...], str],
            tuple[str, tuple[str, ...], frozenset[str]],
        ] = {}

    def search(
        self,
        entries: Iterable[HelpEntry],
        query: str,
        contexts: Iterable[str] = (),
    ) -> tuple[HelpEntry, ...]:
        """Return matching entries ordered by relevance and category.

        Args:
            entries (Iterable[HelpEntry]): Current authorized entries to search.
            query (str): User-entered words, including localized text or chords.
            contexts (Iterable[str]): Active context identifiers for relevance.
        Returns:
            tuple[HelpEntry, ...]: Results grouped menu, topic, then setting;
                an empty query returns all topics with contextual ones first.
        """
        active_contexts = frozenset(
            self._normalize(context) for context in contexts
        )
        current_entries = tuple(entries)
        prepared = [self._prepare(entry) for entry in current_entries]
        live_signatures = {
            self._metadata_key(entry)
            for entry in current_entries
        }
        self._prepared = {
            signature: value
            for signature, value in self._prepared.items()
            if signature in live_signatures
        }
        normalized_query = self._normalize(query)
        query_tokens = self._tokens(normalized_query)

        if not query_tokens:
            if query.strip():
                return ()
            suggestions = [
                item
                for item in prepared
                if item.entry.kind == "topic"
            ]
            suggestions.sort(
                key=lambda item: (
                    -self._context_score(item.entry, active_contexts),
                    item.label,
                    item.entry.entry_id,
                )
            )
            return tuple(item.entry for item in suggestions)

        scored: list[tuple[int, int, str, str, HelpEntry]] = []
        for item in prepared:
            match_score = self._match_score(item, normalized_query, query_tokens)
            if match_score == 0:
                continue
            context_score = self._context_score(item.entry, active_contexts)
            scored.append((
                self._kind_order(item.entry.kind),
                -match_score * RELEVANCE_SCALE - context_score,
                item.label,
                item.entry.entry_id,
                item.entry,
            ))

        scored.sort(key=lambda result: result[:4])
        return tuple(result[4] for result in scored)

    @staticmethod
    def _normalize(value: str) -> str:
        """Fold accents, case, punctuation and hyphen variants for matching.

        Args:
            value (str): Display or query text.
        Returns:
            str: Case-folded ASCII-like words separated by single spaces.
        """
        accelerator_text = value.translate(_ACCELERATOR_SYMBOLS).casefold()
        if accelerator_text.lstrip().startswith((
            'cmd ', 'cmd+', 'command+', 'ctrl ', 'ctrl+', 'control+',
        )):
            accelerator_text = accelerator_text.replace(',', ' comma ').replace('/', ' slash ')
        decomposed = unicodedata.normalize("NFKD", accelerator_text)
        unaccented = "".join(
            char for char in decomposed
            if not unicodedata.combining(char)
        )
        words = "".join(
            char if char.isalnum() else " " for char in unaccented
        ).split()
        return ' '.join(_ACCELERATOR_WORDS.get(word, word) for word in words)

    @classmethod
    def _tokens(cls, value: str) -> frozenset[str]:
        """Return normalized nonempty word tokens.

        Args:
            value (str): Already normalized or raw text.
        Returns:
            frozenset[str]: Unique tokens in the supplied text.
        """
        return frozenset(cls._normalize(value).split())

    def _prepare(self, entry: HelpEntry) -> _PreparedEntry:
        """Reuse or build the normalized metadata for an entry.

        Args:
            entry (HelpEntry): Current immutable entry metadata.
        Returns:
            _PreparedEntry: Search fields and their normalized tokens.
        """
        # Context and availability stay live per call and do not invalidate
        # prepared text. The cache is bounded to entries in this invocation.
        signature = self._metadata_key(entry)
        cached = self._prepared.get(signature)
        if cached is None:
            fields = tuple(self._normalize(value) for value in (
                entry.label,
                *entry.path,
                entry.description,
                *entry.aliases,
                entry.shortcut,
            ) if value)
            label = self._normalize(entry.label)
            tokens = frozenset(
                token for field in fields for token in field.split()
            )
            cached = (label, fields, tokens)
        self._prepared[signature] = cached
        prepared = _PreparedEntry(
            entry=entry,
            label=cached[0],
            fields=cached[1],
            tokens=cached[2],
        )
        return prepared

    @staticmethod
    def _metadata_key(
        entry: HelpEntry,
    ) -> tuple[str, tuple[str, ...], str, tuple[str, ...], str]:
        """Return the unambiguous fields that determine prepared text.

        Args:
            entry (HelpEntry): Current immutable entry metadata.
        Returns:
            tuple[str, tuple[str, ...], str, tuple[str, ...], str]: Label,
                breadcrumb, description, aliases and shortcut in fixed fields.
        """
        return (
            entry.label,
            entry.path,
            entry.description,
            entry.aliases,
            entry.shortcut,
        )

    def _match_score(
        self,
        item: _PreparedEntry,
        query: str,
        query_tokens: frozenset[str],
    ) -> int:
        """Score one entry, prioritizing exact labels over supporting text.

        Args:
            item (_PreparedEntry): Prepared metadata to compare.
            query (str): Normalized complete query.
            query_tokens (frozenset[str]): Normalized query words.
        Returns:
            int: Zero for no match, otherwise a positive relevance score.
        """
        if query == item.label:
            return EXACT_LABEL_SCORE
        if item.label.startswith(query):
            return LABEL_PREFIX_SCORE
        if any(query in field for field in item.fields):
            return FIELD_PHRASE_SCORE

        covered = sum(
            1 for token in query_tokens
            if any(self._token_matches(token, candidate) for candidate in item.tokens)
        )
        if covered == len(query_tokens):
            return ALL_TOKEN_SCORE + covered
        return 0

    @staticmethod
    def _token_matches(query_token: str, candidate: str) -> bool:
        """Match exact, prefix or conservative one-token fuzzy text.

        Args:
            query_token (str): A normalized user query token.
            candidate (str): A normalized indexed token.
        Returns:
            bool: Whether the token contributes to a search match.
        """
        if candidate.startswith(query_token) or query_token.startswith(candidate):
            return True
        if min(len(query_token), len(candidate)) < FUZZY_MINIMUM_TOKEN_LENGTH:
            return False
        return SequenceMatcher(None, query_token, candidate).ratio() >= (
            FUZZY_MINIMUM_SIMILARITY
        )

    @staticmethod
    def _context_score(
        entry: HelpEntry,
        active_contexts: frozenset[str],
    ) -> int:
        """Count normalized context intersections for relevance ties.

        Args:
            entry (HelpEntry): Entry whose contexts are evaluated.
            active_contexts (frozenset[str]): Current normalized contexts.
        Returns:
            int: Number of active contexts shared with the entry.
        """
        entry_contexts = frozenset(
            HelpIndex._normalize(context) for context in entry.contexts
        )
        return len(entry_contexts & active_contexts)

    @staticmethod
    def _kind_order(kind: HelpKind) -> int:
        """Return the stable section order for a supported help category.

        Args:
            kind (HelpKind): Result category.
        Returns:
            int: Sort position, menu before topic before setting.
        """
        return {"menu": 0, "topic": 1, "setting": 2}[kind]
