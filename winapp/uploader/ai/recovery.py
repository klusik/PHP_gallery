# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/ai/recovery.py
# Module Type: AI Claim Recovery Journal
# Purpose: Persist one exact AI claim intent for server-authoritative recovery.
# Responsibilities:
#   - Bind a bounded journal to one Gallery issuer and API-key fingerprint.
#   - Atomically store only non-secret attempt, scope and completion direction.
#   - Reject malformed, redirected or mismatched state before worker admission.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Persist one non-secret AI claim intent for safe process replacement."""

import hashlib
import json
import os
from contextlib import contextmanager
from pathlib import Path
import re
import stat
from typing import Iterator, TypedDict

from ..flight_jobs import WorkspaceLease
from ..models import JsonValue
from ..state_store import atomic_write_json
from ..http_transport import normalize_upload_url
from ..watcher.state import CONFIG_DIR

# Purpose: Bound one non-secret AI intent before allocation or write.
# Type: int. Units: bytes. Scope: one issuer/key journal record.
# Consumers: AIClaimJournal.load and AIClaimJournal.save.
# Rationale: Four KiB accommodates one exact scope record while bounding corrupt
#   or hostile local data independently of Gallery asset sizes.
AI_CLAIM_JOURNAL_MAX_BYTES = 4 * 1024

_ATTEMPT_PATTERN = re.compile(r'[a-f0-9]{64}')
# Purpose: Keep AI recovery ownership isolated from unrelated profile state.
# Type: str. Units: one filename. Scope: the dedicated AI recovery directory.
# Consumers: AIClaimJournal._workspace_owner.
# Rationale: WorkspaceLease supplies the existing cross-platform native lock.
_AI_CLAIM_JOURNAL_LOCK_NAME = 'ai-claim-recovery.lock'


class AIClaimAttempt(TypedDict):
    """Describe one durable non-secret attempt and exact worker/model scope."""

    attempt_id: str
    worker_id: str
    model_name: str
    model_version: str
    lease_seconds: int


class AIClaimJournalDocument(TypedDict):
    """Describe non-secret intent plus the completion-submission phase."""

    version: int
    binding: str
    attempt: AIClaimAttempt
    phase: str


class AIClaimJournal:
    """Store and validate one exact pending claim for one local credential."""

    def __init__(self, upload_url: str, api_key: str) -> None:
        """Select a hash-only journal path for the normalized issuer and key.

        Args:
            upload_url (str): Normalized Gallery upload endpoint.
            api_key (str): Current Gallery-scoped key; never retained by journal.

        Returns:
            None: Keeps only a non-secret namespace digest and profile path.

        Raises:
            ValueError: The Gallery issuer or API key is invalid.
        """
        issuer = normalize_upload_url(upload_url)
        if not issuer or not isinstance(api_key, str) or not api_key.strip():
            raise ValueError('Invalid AI recovery identity.')
        key_digest = hashlib.sha256(api_key.strip().encode('utf-8')).hexdigest()
        self._binding = hashlib.sha256(
            json.dumps([issuer, key_digest], separators=(',', ':')).encode('utf-8'),
        ).hexdigest()
        self._directory = CONFIG_DIR / 'ai-claim-recovery'
        self._path = self._directory / (self._binding + '.json')

    def load(self) -> AIClaimJournalDocument | None:
        """Read and validate the one durable intent for this credential.

        Returns:
            AIClaimJournalDocument | None: Exact pending non-secret attempt or
                None when no attempt has been recorded.

        Raises:
            OSError: Profile storage is unavailable or redirected.
            ValueError: Stored bytes, binding or schema are invalid.
        """
        try:
            self._directory.lstat()
        except FileNotFoundError:
            # A read-only probe must not create profile directories or locks.
            return None
        with self._workspace_owner():
            return self._load_owned()

    def _load_owned(self) -> AIClaimJournalDocument | None:
        """Read the journal while holding the profile's OS-backed owner lock.

        Returns:
            AIClaimJournalDocument | None: Exact pending intent or no attempt.

        Raises:
            OSError: Profile storage is unavailable or redirected.
            ValueError: Stored bytes, binding or schema are invalid.
        """
        try:
            self._directory.lstat()
        except FileNotFoundError:
            return None
        self._check_directory()
        try:
            information = self._path.lstat()
        except FileNotFoundError:
            return None
        self._check_file(information)
        if not 0 < information.st_size <= AI_CLAIM_JOURNAL_MAX_BYTES:
            raise ValueError('AI recovery journal size is invalid.')
        descriptor: int | None = None
        flags = (os.O_RDONLY | getattr(os, 'O_BINARY', 0)
                 | getattr(os, 'O_NOFOLLOW', 0)
                 | getattr(os, 'O_NONBLOCK', 0))
        try:
            descriptor = os.open(self._path, flags)
            with os.fdopen(descriptor, 'rb') as source:
                descriptor = None
                opened = os.fstat(source.fileno())
                self._check_file(opened)
                if not os.path.samestat(information, opened):
                    raise ValueError('AI recovery journal identity changed.')
                encoded = source.read(AI_CLAIM_JOURNAL_MAX_BYTES + 1)
                if not os.path.samestat(opened, self._path.lstat()):
                    raise ValueError('AI recovery journal identity changed.')
        finally:
            if descriptor is not None:
                os.close(descriptor)
        if len(encoded) > AI_CLAIM_JOURNAL_MAX_BYTES:
            raise ValueError('AI recovery journal size is invalid.')
        document = json.loads(
            encoded, object_pairs_hook=self._unique_members,
        )
        if (not isinstance(document, dict)
                or set(document) != {'version', 'binding', 'attempt', 'phase'}
                or type(document.get('version')) is not int
                or document.get('version') != 1
                or document.get('binding') != self._binding
                or document.get('phase') not in {
                    'processing', 'submitting_success', 'submitting_failure',
                }
                or not isinstance(document.get('attempt'), dict)):
            raise ValueError('AI recovery journal schema is invalid.')
        attempt = document['attempt']
        if (set(attempt) != {
                'attempt_id', 'worker_id', 'model_name', 'model_version',
                'lease_seconds',
            }
                or not isinstance(attempt.get('attempt_id'), str)
                or _ATTEMPT_PATTERN.fullmatch(attempt['attempt_id']) is None
                or any(not isinstance(attempt.get(name), str) or not attempt[name]
                       for name in ('worker_id', 'model_name', 'model_version'))
                or type(attempt.get('lease_seconds')) is not int
                or attempt['lease_seconds'] <= 0):
            raise ValueError('AI recovery attempt is invalid.')
        return {
            'version': 1, 'binding': self._binding, 'attempt': attempt,
            'phase': document['phase'],
        }

    def save(self, attempt: AIClaimAttempt, phase: str) -> None:
        """Atomically publish a validated exact attempt before network dispatch.

        Args:
            attempt (AIClaimAttempt): Non-secret ID and exact worker/model/lease.
            phase (str): Processing or an exact success/failure submission marker.
        Returns:
            None: The complete durable private profile record replaces prior state.

        Raises:
            OSError: The required durable atomic write or protection fails.
            ValueError: The attempt or phase is malformed or conflicts with the
                already stored intent.
        """
        self._validate_attempt(attempt)
        if phase not in {
                'processing', 'submitting_success', 'submitting_failure'}:
            raise ValueError('AI recovery phase is invalid.')
        # The generic lease can create an ordinary workspace. Establish the
        # private recovery directory before it creates the lock inside it.
        self._ensure_directory()
        with self._workspace_owner():
            self._save_owned(attempt, phase)

    def mark_submission(self, attempt_id: str, phase: str) -> None:
        """Durably mark completion direction before sending its mutation.

        Args:
            attempt_id (str): Exact non-secret attempt nonce being completed.
            phase (str): ``submitting_success`` or ``submitting_failure``.

        Returns:
            None: Readback proves the non-contradiction marker before dispatch.

        Raises:
            OSError: Profile publication or readback fails.
            ValueError: The attempt changed or the marker would contradict an
                earlier completion direction.
        """
        if phase not in {'submitting_success', 'submitting_failure'}:
            raise ValueError('AI completion submission phase is invalid.')
        with self._workspace_owner():
            current = self._load_owned()
            if (current is None
                    or current['attempt']['attempt_id'] != attempt_id):
                raise ValueError('AI completion attempt changed before submit.')
            if (current['phase'] != 'processing'
                    and current['phase'] != phase):
                raise ValueError(
                    'AI completion direction conflicts with its saved marker.'
                )
            self._save_owned(current['attempt'], phase)

    def _save_owned(self, attempt: AIClaimAttempt, phase: str) -> None:
        """Publish and read back one exact intent under the profile owner.

        Args:
            attempt (AIClaimAttempt): Non-secret attempt and exact worker scope.
            phase (str): Current monotonic processing/submission phase.

        Returns:
            None: The exact record is durably replaced and read back.

        Raises:
            OSError: Required atomic write or exact readback fails.
            ValueError: A different intent or backwards phase owns the profile.
        """
        current = self._load_owned()
        if current is not None and current['attempt'] != attempt:
            raise ValueError(
                'A different AI recovery intent already owns this profile.'
            )
        if (current is not None and current['phase'] != phase
                and current['phase'] != 'processing'):
            raise ValueError('AI completion submission phase cannot be replaced.')
        payload = {
            'version': 1, 'binding': self._binding,
            'attempt': dict(attempt), 'phase': phase,
        }
        atomic_write_json(
            self._path, payload, require_sync=True,
            max_bytes=AI_CLAIM_JOURNAL_MAX_BYTES,
        )
        self._check_file(self._path.lstat())
        saved = self._load_owned()
        if (saved is None or saved['attempt'] != attempt
                or saved['phase'] != phase):
            raise OSError('AI recovery journal readback failed.')

    def clear(self, attempt_id: str) -> None:
        """Remove only a previously read exact terminal attempt.

        Args:
            attempt_id (str): Exact server-resolved attempt identifier.

        Returns:
            None: Removes matching local recovery state after terminal proof.

        Raises:
            OSError: The profile path cannot be safely revalidated or removed.
            ValueError: The journal changed to a different attempt.
        """
        with self._workspace_owner():
            current = self._load_owned()
            if current is None or current['attempt']['attempt_id'] != attempt_id:
                raise ValueError('AI recovery attempt changed before cleanup.')
            self._check_directory()
            self._check_file(self._path.lstat())
            self._path.unlink()
            if self._load_owned() is not None:
                raise OSError('AI recovery journal cleanup was not confirmed.')

    @staticmethod
    def _unique_members(
        pairs: list[tuple[str, JsonValue]],
    ) -> dict[str, JsonValue]:
        """Reject repeated JSON member names in a persisted intent.

        Args:
            pairs (list[tuple[str, JsonValue]]): Ordered member names and values.

        Returns:
            dict[str, JsonValue]: Object containing each member exactly once.

        Raises:
            ValueError: A member occurs more than once.
        """
        result: dict[str, JsonValue] = {}
        for name, value in pairs:
            if name in result:
                raise ValueError('AI recovery journal repeats a member.')
            result[name] = value
        return result

    @staticmethod
    def _validate_attempt(attempt: AIClaimAttempt) -> None:
        """Validate the bounded claim identity saved before request dispatch.

        Args:
            attempt (AIClaimAttempt): Candidate exact attempt structure.

        Returns:
            None: Accepts only known scalar fields and a server-derived ID.

        Raises:
            ValueError: Fields, types, identifier or lease are invalid.
        """
        if (not isinstance(attempt, dict)
                or set(attempt) != {
                    'attempt_id', 'worker_id', 'model_name', 'model_version',
                    'lease_seconds',
                }
                or not isinstance(attempt.get('attempt_id'), str)
                or _ATTEMPT_PATTERN.fullmatch(attempt['attempt_id']) is None
                or any(not isinstance(attempt.get(name), str) or not attempt[name]
                       for name in ('worker_id', 'model_name', 'model_version'))
                or type(attempt.get('lease_seconds')) is not int
                or attempt['lease_seconds'] <= 0):
            raise ValueError('AI recovery attempt is invalid.')

    def _ensure_directory(self) -> None:
        """Create the journal leaf only after checking existing path components.

        Returns:
            None: A private profile directory is ready for atomic replacement.

        Raises:
            OSError: A path component is redirected or profile storage is unsafe.
        """
        for candidate in (self._directory, *self._directory.parents):
            try:
                information = candidate.lstat()
            except FileNotFoundError:
                continue
            if (not stat.S_ISDIR(information.st_mode)
                    or self._is_reparse(information)):
                raise OSError('AI recovery directory is redirected.')
        self._directory.mkdir(mode=0o700, parents=True, exist_ok=True)
        self._check_directory()

    @contextmanager
    def _workspace_owner(self) -> Iterator[WorkspaceLease]:
        """Hold and verify this journal's independent native workspace lease.

        Yields:
            WorkspaceLease: Exclusive owner for only the AI recovery directory.

        Returns:
            None: Releases the native owner after a final identity check.

        Raises:
            OSError: Profile storage is unavailable or redirected.
            RuntimeError: Another AI recovery operation owns the journal.
        """
        self._check_directory()
        owner = WorkspaceLease(
            self._directory, lock_name=_AI_CLAIM_JOURNAL_LOCK_NAME,
        )
        try:
            owner.verify()
            self._check_directory()
            yield owner
            owner.verify()
        finally:
            owner.release()

    def _check_directory(self) -> None:
        """Require non-redirected profile or private POSIX journal storage.

        Returns:
            None: The journal path is local and not redirected.

        Raises:
            OSError: Directory ancestry, locality or private permissions fail.
        """
        for candidate in (self._directory, *self._directory.parents):
            information = candidate.lstat()
            if (not stat.S_ISDIR(information.st_mode)
                    or self._is_reparse(information)):
                raise OSError('AI recovery directory is redirected.')
        if os.name != 'nt':
            leaf = self._directory.lstat()
            if leaf.st_uid != os.getuid() or leaf.st_mode & 0o077:
                raise OSError('AI recovery directory is not private.')

    @staticmethod
    def _check_file(information: os.stat_result) -> None:
        """Reject non-regular, redirected or non-private journal entries.

        Args:
            information (os.stat_result): No-follow or opened-file metadata.

        Returns:
            None: Accepts only a regular private profile file.

        Raises:
            OSError: The entry is redirected, special or exposed to another user.
        """
        if (not stat.S_ISREG(information.st_mode)
                or information.st_nlink != 1
                or information.st_dev <= 0 or information.st_ino <= 0
                or AIClaimJournal._is_reparse(information)
                or (os.name != 'nt' and (
                    information.st_uid != os.getuid()
                    or information.st_mode & 0o077
                ))):
            raise OSError('AI recovery journal is unsafe.')

    @staticmethod
    def _is_reparse(information: os.stat_result) -> bool:
        """Recognize symbolic links and Windows native reparse entries.

        Args:
            information (os.stat_result): Entry metadata obtained without follow.

        Returns:
            bool: True when the entry can redirect profile path resolution.
        """
        return (stat.S_ISLNK(information.st_mode)
                or bool(getattr(information, 'st_file_attributes', 0)
                        & getattr(stat, 'FILE_ATTRIBUTE_REPARSE_POINT', 0x0400)))
