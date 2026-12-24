# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/offline_linking.py
# Module Type: Optional Native Client Refresh Workflow
# Purpose: Safely rotate an explicitly approved persistent client credential.
# Responsibilities:
#   - Keep the local rotation fence held across token and identity requests.
#   - Bind the replacement to the trusted issuer, client, account and scope.
#   - Expose an access token only after verified persistent replacement.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Browser-approved offline linking with native vault credentials.

The caller establishes browser consent and verifies the initial live identity.
Ambiguous rotation remains fenced until explicit discard. A definitive rolling
refusal permits cleanup and fresh authorization. Local discard never asserts
remote revocation.
"""

import hashlib
import hmac
import logging
import time
from dataclasses import dataclass, field
from pathlib import Path
from threading import Event
from typing import Callable
from urllib.parse import urlencode

import json
import os
import secrets
import stat

from .server_discovery import _unique_object
from .linking.core import _valid_token
from .linking.transport import _request_json
from .linking import (
    ADMIN_PRELOAD_CAPABILITY, GALLERY_TREE_CAPABILITY,
    SLIDING_ACCESS_CAPABILITY, THUMBNAIL_BATCH_CAPABILITY, PHOTO_OPERATION_CAPABILITY,
    CLIENT_ID,
    GALLERIES_SCOPE,
    IDENTITY_SCOPE,
    LINKING_USERNAME_MAX_CHARS,
    OFFLINE_REFRESH_MAX_SECONDS,
    READ_OFFLINE_SCOPE,
    READ_UPLOAD_OFFLINE_SCOPE,
    CREATE_OFFLINE_SCOPE,
    READ_CREATE_OFFLINE_SCOPE,
    UPLOAD_CREATE_OFFLINE_SCOPE,
    READ_UPLOAD_CREATE_OFFLINE_SCOPE,
    VISIBILITY_OFFLINE_SCOPE,
    UPLOAD_VISIBILITY_OFFLINE_SCOPE,
    CREATE_VISIBILITY_OFFLINE_SCOPE,
    UPLOAD_CREATE_VISIBILITY_OFFLINE_SCOPE,
    ROLLING_GALLERIES_SCOPE, ROLLING_UPLOAD_SCOPE, ROLLING_SCOPE_SUFFIX,
    ROLLING_ADMIN_MEDIA_SCOPES, ROLLING_ADMIN_DELETE_SCOPES,
    ROLLING_ADMIN_EDIT_SCOPES,
    ROLLING_GALLERY_SEARCH_SCOPES, ROLLING_PRESENTATION_SCOPES,
    TOKEN_PREFIX,
    UPLOAD_SCOPE,
    _issuer_valid,
    LinkedIdentity, LinkingError, LinkingReconnectRequired, LinkingRefreshRejected,
    LinkingResponseError, LinkingSession,
    discover_linking_capabilities,
)
from .credential_store import (
    CREDENTIAL_ACCOUNT_ID_MAX, CredentialRefreshPending,
    CredentialStoreUnavailable, NativeCredentialStore,
)

# Purpose: Bound a rotated access credential to the current server policy.
# Type: int. Units: seconds. Scope: one newly rotated access bearer.
# Consumers: _validated_rotation. Rationale: 900 matches server issuance.
OFFLINE_ACCESS_MAX_SECONDS = 900
# Purpose: Permit one bounded replay for a safely completed passive restore request.
# Type: int. Units: total exchanges per operation. Scope: one saved-link restore.
# Consumers: restore_saved_offline_session helpers. Rationale: A single retry can
# recover transient availability without creating an unbounded reconnect loop.
OFFLINE_RESTORE_MAX_ATTEMPTS = 2

_REFRESH_PREFIX = 'pglr_'
_RECORD_MAGIC = b'PGOR\x01'
_OFFLINE_SCOPES = (
    IDENTITY_SCOPE + ' offline_access',
    GALLERIES_SCOPE + ' offline_access',
    UPLOAD_SCOPE + ' offline_access',
    # Append-only: earlier positions are persisted in credential records.
    READ_OFFLINE_SCOPE,
    READ_UPLOAD_OFFLINE_SCOPE,
    CREATE_OFFLINE_SCOPE,
    READ_CREATE_OFFLINE_SCOPE,
    UPLOAD_CREATE_OFFLINE_SCOPE,
    READ_UPLOAD_CREATE_OFFLINE_SCOPE,
    VISIBILITY_OFFLINE_SCOPE,
    UPLOAD_VISIBILITY_OFFLINE_SCOPE,
    CREATE_VISIBILITY_OFFLINE_SCOPE,
    UPLOAD_CREATE_VISIBILITY_OFFLINE_SCOPE,
    ROLLING_GALLERIES_SCOPE,
    ROLLING_UPLOAD_SCOPE,
    *ROLLING_GALLERY_SEARCH_SCOPES,
    *ROLLING_PRESENTATION_SCOPES,
    *ROLLING_ADMIN_MEDIA_SCOPES,
    *ROLLING_ADMIN_DELETE_SCOPES,
    *ROLLING_ADMIN_EDIT_SCOPES,
)


class OfflineLinkingError(RuntimeError):
    """Report a generic offline-linking refusal without credential contents."""


class OfflineRefreshPending(OfflineLinkingError):
    """Report that refresh recovery is required without exposing credentials."""


@dataclass(frozen=True)
class OfflineAccess:
    """Hold a verified access bearer and its monotonic in-memory expiry.

    Attributes:
        issuer (str): Exact trusted origin and gallery installation mount.
        account_id (int): Current positive Admin identifier verified by server.
        scope (str): Exact explicitly approved scope including offline_access.
        expires_at (float): Monotonic deadline measured from request start.
        token (str): In-memory bearer; excluded from the object's representation.
        username (str): Current Admin username from the verified identity response.
    """

    issuer: str
    account_id: int
    scope: str
    expires_at: float
    token: str = field(repr=False)
    username: str


def _binding_valid(issuer: str, account_id: int, scope: str) -> bool:
    """Check one exact trusted installation, account and offline bundle.

    Args:
        issuer (str): Previously trusted canonical issuer and mount.
        account_id (int): Positive current server Admin identifier.
        scope (str): Exact explicitly approved offline scope bundle.

    Returns:
        bool: True only for a canonical supported binding.
    """
    return (
        isinstance(scope, str) and scope in _OFFLINE_SCOPES
        and isinstance(issuer, str) and _issuer_valid(
            issuer, allow_local_http=scope.endswith(ROLLING_SCOPE_SUFFIX),
        )
        and type(account_id) is int and 0 < account_id <= CREDENTIAL_ACCOUNT_ID_MAX
    )


def _pack_refresh(scope: str, refresh: str) -> bytes:
    """Encode a validated scope and refresh token without JSON or logging.

    Args:
        scope (str): Exact approved offline scope bundle.
        refresh (str): Canonical opaque refresh credential.

    Returns:
        bytes: Versioned compact record to be bound by the vault owner.

    Raises:
        OfflineLinkingError: The scope or credential is invalid.
    """
    if scope not in _OFFLINE_SCOPES or not _valid_token(refresh, _REFRESH_PREFIX):
        raise OfflineLinkingError('Offline credential is invalid.')
    return _RECORD_MAGIC + bytes([_OFFLINE_SCOPES.index(scope)]) + refresh.encode('ascii')


def _unpack_refresh(record: bytes, scope: str) -> str:
    """Validate a stored record against its independently approved scope.

    Args:
        record (bytes): Opaque record read inside the vault transaction.
        scope (str): Exact offline scope expected by the caller.

    Returns:
        str: Canonical refresh token for this exact scope.

    Raises:
        OfflineLinkingError: The record or approved scope is invalid.
    """
    if (type(record) is not bytes or not record.startswith(_RECORD_MAGIC)
            or len(record) <= len(_RECORD_MAGIC)):
        raise OfflineLinkingError('Offline credential is invalid.')
    index = record[len(_RECORD_MAGIC)]
    if index >= len(_OFFLINE_SCOPES) or _OFFLINE_SCOPES[index] != scope:
        raise OfflineLinkingError('Offline credential is invalid.')
    try:
        token = record[len(_RECORD_MAGIC) + 1:].decode('ascii')
    except UnicodeError:
        raise OfflineLinkingError('Offline credential is invalid.') from None
    if not _valid_token(token, _REFRESH_PREFIX):
        raise OfflineLinkingError('Offline credential is invalid.')
    return token


def store_approved_refresh(
    store: NativeCredentialStore, issuer: str, account_id: int,
    scope: str, refresh_token: str, refresh_expires_in: int,
) -> None:
    """Persist the initial refresh after explicit consent and identity proof.

    The caller must have validated the original token response, browser consent,
    issuer, client and live Admin identity before calling. This function does
    not perform authorization, identity lookup or remote grant revocation.

    Args:
        store (NativeCredentialStore): Current user's native vault owner.
        issuer (str): Independently trusted exact issuer and mount.
        account_id (int): Admin ID independently verified with the new bearer.
        scope (str): Exact offline bundle explicitly approved in the browser.
        refresh_token (str): Canonical refresh token from that same exchange.
        refresh_expires_in (int): Server-reported current refresh lifetime.

    Returns:
        None: The binding and credential were accepted by the vault owner.

    Raises:
        OfflineLinkingError: The binding, lifetime or secure storage fails.
    """
    if (not _binding_valid(issuer, account_id, scope)
            or type(refresh_expires_in) is not int
            or not 0 < refresh_expires_in <= OFFLINE_REFRESH_MAX_SECONDS):
        raise OfflineLinkingError('Offline credential is invalid.')
    record = _pack_refresh(scope, refresh_token)
    try:
        store.write(issuer, account_id, record)
    except Exception:
        raise OfflineLinkingError('Offline credential storage failed.') from None


def rotate_offline_access(
    store: NativeCredentialStore, issuer: str, account_id: int,
    scope: str, cancelled: Event | None = None,
) -> OfflineAccess:
    """Rotate exactly once and verify the live account before releasing access.

    The pending marker and cross-process mutex remain held over the token POST,
    identity GET, replacement write and verification. Only completed transport
    evidence that token dispatch never began permits the exact original
    credential to remain retryable. Every uncertain response keeps the fence.
    Scope and issuer/client are fixed by the trusted request; the server's token
    response has no issuer or client fields.

    Args:
        store (NativeCredentialStore): Current user's native vault owner.
        issuer (str): Independently trusted exact issuer and mount.
        account_id (int): Admin ID independently bound during initial approval.
        scope (str): Exact explicitly approved offline scope bundle.
        cancelled (Event | None): Optional cancellation signal for both requests.

    Returns:
        OfflineAccess: Validated in-memory bearer after replacement is committed.

    Raises:
        OfflineRefreshPending: A verified refresh fence blocks access or a
            newly established fence remains after an incomplete rotation.
        LinkingResponseError: A completed token transport proves that dispatch
            never began and the exact original credential remains available.
        OfflineLinkingError: Binding, identity, transport or secure storage fails.
        CredentialStoreUnavailable: The native credential is absent or
            inaccessible before any new refresh fence was attempted.
        LinkingRefreshRejected: A rolling refresh was definitively refused.
    """
    if not _binding_valid(issuer, account_id, scope):
        raise OfflineLinkingError('Offline connection is invalid.')
    fence_attempted = False
    rotation_pending = False
    pre_dispatch_rolled_back = False
    phase = 'vault_fence'
    try:
        with store.refresh_transaction(issuer, account_id) as transaction:
            record = transaction.read_current()
            if record is None:
                raise CredentialStoreUnavailable('Offline credential is unavailable.')
            refresh = _unpack_refresh(record, scope)
            if cancelled is not None and cancelled.is_set():
                raise OfflineLinkingError('Offline connection was cancelled.')
            body = urlencode({
                'grant_type': 'refresh_token',
                'refresh_token': refresh,
                'client_id': CLIENT_ID,
            }).encode('ascii')
            fence_attempted = True
            transaction.begin_rotation()
            rotation_pending = True
            started = time.monotonic()
            phase = 'token_exchange'
            try:
                response = _request_json(
                    issuer, 'app_linking_token', 'POST', body, None,
                    cancelled=cancelled,
                )
            except LinkingResponseError as error:
                if (error.route == 'app_linking_token'
                        and not error.request_started
                        and error.operation_finished is not None
                        and error.operation_finished.is_set()):
                    transaction.abort_unstarted_rotation()
                    rotation_pending = False
                    pre_dispatch_rolled_back = True
                raise
            access = response.get('access_token')
            replacement = response.get('refresh_token')
            lifetime = response.get('expires_in')
            refresh_lifetime = response.get('refresh_expires_in')
            phase = 'token_response_validation'
            if (set(response) != {'access_token', 'token_type', 'expires_in',
                                 'scope', 'refresh_token', 'refresh_expires_in'}
                    or not _valid_token(access, TOKEN_PREFIX)
                    or not _valid_token(replacement, _REFRESH_PREFIX)
                    or hmac.compare_digest(refresh, replacement)
                    or response.get('token_type') != 'Bearer'
                    or response.get('scope') != scope
                    or type(lifetime) is not int
                    or not 0 < lifetime <= OFFLINE_ACCESS_MAX_SECONDS
                    or type(refresh_lifetime) is not int
                    or not 0 < refresh_lifetime <= OFFLINE_REFRESH_MAX_SECONDS
                    or time.monotonic() >= started + lifetime):
                raise OfflineLinkingError('Offline response was not accepted.')
            phase = 'identity_verification'
            identity = _request_json(
                issuer, 'app_linking_identity', 'GET', None, access,
                cancelled=cancelled,
            )
            user = identity.get('user')
            if (set(identity) != {'user', 'scope'} or identity.get('scope') != scope
                    or not isinstance(user, dict) or set(user) != {'id', 'username'}
                    or type(user['id']) is not int or user['id'] != account_id
                    or not isinstance(user['username'], str) or not user['username']
                    or len(user['username']) > LINKING_USERNAME_MAX_CHARS
                    or any(ord(c) < 32 or ord(c) == 127 for c in user['username'])
                    or (cancelled is not None and cancelled.is_set())
                    or time.monotonic() >= started + lifetime
                    or time.monotonic() >= started + refresh_lifetime):
                raise OfflineLinkingError('Offline identity was not accepted.')
            phase = 'vault_commit'
            transaction.commit_rotated(_pack_refresh(scope, replacement))
            rotation_pending = False
            if ((cancelled is not None and cancelled.is_set())
                    or time.monotonic() >= started + lifetime
                    or time.monotonic() >= started + refresh_lifetime):
                raise OfflineLinkingError('Offline connection expired.')
            return OfflineAccess(
                issuer, account_id, scope, started + lifetime, access,
                user['username'],
            )
    except LinkingRefreshRejected:
        if scope.endswith(ROLLING_SCOPE_SUFFIX):
            raise
        raise OfflineLinkingError('Offline refresh did not complete safely.') from None
    except LinkingResponseError as error:
        if pre_dispatch_rolled_back:
            raise
        if rotation_pending:
            logging.warning(
                '[offline-refresh] incomplete phase=%s detail=%s',
                phase, error.safe_summary,
            )
            raise OfflineRefreshPending('Credential refresh needs recovery.') from None
        raise OfflineLinkingError('Offline refresh did not complete safely.') from None
    except CredentialRefreshPending:
        raise OfflineRefreshPending('Credential refresh needs recovery.') from None
    except Exception as error:
        if not fence_attempted and isinstance(error, CredentialStoreUnavailable):
            # A separate browser approval can proceed without touching the
            # saved grant when local access fails before any rotation work.
            raise
        if rotation_pending:
            detail = (
                error.safe_summary if isinstance(error, LinkingResponseError)
                else type(error).__name__
            )
            logging.warning(
                '[offline-refresh] incomplete phase=%s detail=%s', phase, detail,
            )
            raise OfflineRefreshPending('Credential refresh needs recovery.') from None
        # A timeout or malformed reply may follow a committed server rotation.
        # Never expose exception text, repeat the token request or clear a fence.
        raise OfflineLinkingError('Offline refresh did not complete safely.') from None


def discard_uncertain_refresh(
    store: NativeCredentialStore, issuer: str, account_id: int,
) -> bool:
    """Explicitly discard an uncertain local refresh without remote claims.

    Args:
        store (NativeCredentialStore): Current user's native vault owner.
        issuer (str): Independently trusted canonical issuer and mount.
        account_id (int): Positive Admin ID bound to the local record.

    Returns:
        bool: True when a pending local fence was removed; false if absent.

    Raises:
        OfflineLinkingError: The binding or local discard could not be verified.
    """
    if (not isinstance(issuer, str)
            or not _issuer_valid(issuer, allow_local_http=True)
            or type(account_id) is not int
            or not 0 < account_id <= CREDENTIAL_ACCOUNT_ID_MAX):
        raise OfflineLinkingError('Offline connection is invalid.')
    try:
        return store.discard_pending_refresh(issuer, account_id)
    except Exception:
        raise OfflineLinkingError('Offline discard did not complete safely.') from None

# Purpose: Bound one non-authoritative restart binding before JSON parsing.
# Type: int. Units: bytes. Scope: one local offline binding file.
# Consumers: load_offline_binding. Rationale: 2048 covers the exact bounded
# issuer and scalar metadata without accepting unbounded local input.
OFFLINE_BINDING_MAX_BYTES = 2048

# Purpose: Make temporary binding filenames unique across uploader processes.
# Type: int. Units: random bytes. Scope: one binding-file replacement.
# Consumers: save_offline_binding. Rationale: 16 bytes avoids collisions.
OFFLINE_BINDING_TEMP_RANDOM_BYTES = 16


@dataclass(frozen=True)
class OfflineBinding:
    """Describe non-secret restart hints; authority still requires the server.

    Attributes:
        issuer (str): Canonical issuer and installation mount.
        account_id (int): Admin ID checked again after every token rotation.
        scope (str): Previously approved exact offline scope bundle.
    """

    issuer: str
    account_id: int
    scope: str


def save_offline_binding(
    path: Path, binding: OfflineBinding, *, replaces: OfflineBinding | None = None,
) -> None:
    """Atomically publish a new or explicitly upgraded non-secret restart hint.

    Args:
        path (Path): Dedicated binding file separate from legacy configuration.
        binding (OfflineBinding): Canonical previously consented account hint.
        replaces (OfflineBinding | None): Exact preceding hint for the same
            account and issuer. The caller holds the vault's binding transaction
            when replacing it. None requires an unoccupied destination.

    Returns:
        None: The complete hint was published under the requested policy.

    Raises:
        OfflineLinkingError: The binding or local persistence is invalid.
    """

    if not _binding_valid(binding.issuer, binding.account_id, binding.scope):
        raise OfflineLinkingError('Offline binding is invalid.')
    if replaces is not None and (
        replaces.issuer != binding.issuer
        or replaces.account_id != binding.account_id
        or load_offline_binding(path, binding.issuer) != replaces
    ):
        raise OfflineLinkingError('Saved gallery binding changed.')
    payload = json.dumps({
        'issuer': binding.issuer, 'account_id': binding.account_id,
        'scope': binding.scope,
    }, ensure_ascii=True, separators=(',', ':')).encode('ascii')
    if len(payload) > OFFLINE_BINDING_MAX_BYTES:
        raise OfflineLinkingError('Offline binding is invalid.')
    temporary = path.with_name(path.name + '.' + secrets.token_hex(OFFLINE_BINDING_TEMP_RANDOM_BYTES) + '.tmp')
    owned_stat = None
    try:
        path.parent.mkdir(parents=True, exist_ok=True)
        if path.parent.is_symlink() or path.is_symlink():
            raise OSError('Unsafe binding path.')
        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, 'O_BINARY', 0)
        flags |= getattr(os, 'O_NOFOLLOW', 0)
        descriptor = os.open(temporary, flags, 0o600)
        try:
            owned_stat = os.fstat(descriptor)
        except BaseException:
            os.close(descriptor)
            raise
        try:
            handle = os.fdopen(descriptor, 'wb')
        except BaseException:
            os.close(descriptor)
            raise
        with handle:
            handle.write(payload)
            handle.flush()
            os.fsync(handle.fileno())
        if path.parent.is_symlink() or path.is_symlink():
            raise OSError('Unsafe binding path.')
        if replaces is None:
            # Exclusive publication prevents independent approvals from
            # silently replacing another account's restart hint.
            os.link(temporary, path)
        else:
            os.replace(temporary, path)
    except (OSError, ValueError):
        raise OfflineLinkingError('Offline binding could not be saved.') from None
    finally:
        if owned_stat is not None:
            try:
                current = temporary.lstat()
                if (stat.S_ISREG(current.st_mode)
                        and (current.st_dev, current.st_ino)
                        == (owned_stat.st_dev, owned_stat.st_ino)):
                    temporary.unlink()
            except OSError:
                pass


def load_offline_binding(path: Path, expected_issuer: str) -> OfflineBinding | None:
    """Read a bounded hint only for the independently selected exact issuer.

    Args:
        path (Path): Dedicated binding file separate from legacy configuration.
        expected_issuer (str): Canonical issuer selected independently by user.

    Returns:
        OfflineBinding | None: Validated same-issuer hint, or None when absent.

    Raises:
        OfflineLinkingError: The hint, path or storage state is invalid.
    """

    if (not isinstance(expected_issuer, str)
            or not _issuer_valid(expected_issuer, allow_local_http=True)):
        raise OfflineLinkingError('Offline binding is invalid.')
    try:
        if path.parent.is_symlink() or path.is_symlink():
            raise OSError('Unsafe binding path.')
        with path.open('rb') as handle:
            raw = handle.read(OFFLINE_BINDING_MAX_BYTES + 1)
        if len(raw) > OFFLINE_BINDING_MAX_BYTES:
            raise ValueError('Binding is oversized.')
        data = json.loads(raw.decode('utf-8'), object_pairs_hook=_unique_object)
        if (not isinstance(data, dict) or set(data) != {'issuer', 'account_id', 'scope'}
                or data['issuer'] != expected_issuer
                or not _binding_valid(data['issuer'], data['account_id'], data['scope'])):
            raise ValueError('Binding is invalid.')
        return OfflineBinding(data['issuer'], data['account_id'], data['scope'])
    except FileNotFoundError:
        return None
    except (OSError, ValueError, UnicodeError, TypeError):
        raise OfflineLinkingError('Offline binding could not be read.') from None


def remove_offline_binding(path: Path, binding: OfflineBinding) -> None:
    """Remove the current hint after local discard or definite refusal.

    Args:
        path (Path): Dedicated non-secret binding file.
        binding (OfflineBinding): Exact binding approved for local cleanup.

    Returns:
        None: The matching hint is absent, or no hint existed.

    Raises:
        OfflineLinkingError: The hint changed or cannot be safely removed.
    """
    current = load_offline_binding(path, binding.issuer)
    if current is None:
        return
    if current != binding:
        raise OfflineLinkingError('Offline binding changed.')
    try:
        path.unlink()
    except OSError:
        raise OfflineLinkingError('Offline binding could not be removed.') from None


def remove_saved_offline_link(
    store: NativeCredentialStore, path: Path, binding: OfflineBinding,
    *, capture_refresh: bool = False, verify: Callable[[], None] | None = None,
) -> bytes | None:
    """Forget one saved link and capture a safely readable refresh record.

    Args:
        store (NativeCredentialStore): Current user's native vault.
        path (Path): Exact dedicated or legacy restart hint path.
        binding (OfflineBinding): Approved issuer, Admin and scope to remove.
        capture_refresh (bool): Read the current record for remote revocation.
        verify (Callable[[], None] | None): Optional verification of caller-specific
            hint ownership while the metadata lock excludes replacements.

    Returns:
        bytes | None: Record for one remote revocation, or None when no
            verified current refresh is available.

    Raises:
        OfflineLinkingError: The binding changed or pending state cannot clear.
        CredentialStoreError: The native vault or its lock cannot be accessed.
    """
    with store.binding_transaction(binding.issuer, binding.account_id):
        if verify is not None:
            verify()
        if load_offline_binding(path, binding.issuer) != binding:
            raise OfflineLinkingError('Saved binding changed.')
        record = None
        if not discard_uncertain_refresh(store, binding.issuer, binding.account_id):
            if capture_refresh:
                record = store.read(binding.issuer, binding.account_id)
            store.delete(binding.issuer, binding.account_id)
        remove_offline_binding(path, binding)
        return record


def revoke_saved_refresh(binding: OfflineBinding, record: bytes) -> None:
    """Send one revocation with the newest locally held refresh credential.

    Args:
        binding (OfflineBinding): Exact issuer, Admin and approved scope.
        record (bytes): Last securely stored record from that binding.

    Returns:
        None: The trusted issuer acknowledged the revoke request.

    Raises:
        LinkingError: The request was refused or its outcome is uncertain.
        OfflineLinkingError: The record does not match the exact approved scope.
    """
    token = _unpack_refresh(record, binding.scope)
    response = _request_json(
        binding.issuer, 'app_linking_revoke', 'POST', b'', token,
    )
    if response != {}:
        raise LinkingError('Revocation response was not accepted.')


def offline_binding_path(legacy_path: Path, issuer: str) -> Path:
    """Select the independent restart hint for one rolling link.

    Args:
        legacy_path (Path): Existing Windows hint path and uploader profile.
        issuer (str): Exact canonical issuer including the installation mount.

    Returns:
        Path: Non-secret restart hint path keyed by this exact issuer.
    """
    key = hashlib.sha256(issuer.encode('ascii')).hexdigest()
    return legacy_path.with_name(f'rolling-link-{key}.json')


def rotate_saved_offline_access(
    store: NativeCredentialStore, path: Path, binding: OfflineBinding,
    cancelled: Event,
) -> OfflineAccess:
    """Rotate one current binding and clear only a definitively refused grant.

    Args:
        store (NativeCredentialStore): Current user's native vault.
        path (Path): Restart hint dedicated to this binding.
        binding (OfflineBinding): Verified issuer, Admin and scope.
        cancelled (Event): Cancellation for network operations.

    Returns:
        OfflineAccess: Same-identity access after the replacement is committed.

    Raises:
        LinkingRefreshRejected: The rolling credential was refused and removed.
        OfflineLinkingError: The hint changed or refresh could not complete safely.
        CredentialStoreError: The native metadata lock is unavailable.
    """
    with store.binding_transaction(binding.issuer, binding.account_id):
        if load_offline_binding(path, binding.issuer) != binding:
            raise OfflineLinkingError('Saved gallery binding changed.')
        try:
            return rotate_offline_access(
                store, binding.issuer, binding.account_id, binding.scope,
                cancelled,
            )
        except LinkingRefreshRejected:
            # Rotation has released its inner lock. The metadata lock still
            # excludes a concurrent replacement of this binding or generation.
            if not discard_uncertain_refresh(store, binding.issuer, binding.account_id):
                raise OfflineLinkingError('Refused gallery credential could not be removed.')
            remove_offline_binding(path, binding)
            raise


def enable_rolling_renewal(
    session: LinkingSession, store: NativeCredentialStore,
    path: Path, binding: OfflineBinding,
) -> None:
    """Keep future requests on the same verified, securely saved account.

    Args:
        session (LinkingSession): Live session holding the approved scope.
        store (NativeCredentialStore): Current user's native vault.
        path (Path): Dedicated non-secret restart hint for this binding.
        binding (OfflineBinding): Verified issuer, account and scope.

    Returns:
        None: Rolling sessions can renew in place on an expired request.
    """
    if not binding.scope.endswith(ROLLING_SCOPE_SUFFIX):
        return

    def renew(cancelled: Event) -> tuple[str, float]:
        """Rotate one consented credential generation on its fixed trusted route.

        Args:
            cancelled (Event): Session shutdown cancellation.

        Returns:
            tuple[str, float]: Verified access bearer and monotonic deadline.

        Raises:
            LinkingError: The binding, secure storage or fenced refresh failed.
        """
        try:
            # Consent already fixed the trusted issuer, route and exact scope.
            # A separate anonymous discovery request cannot renew authority and
            # must not become a second availability dependency on every rotation.
            access = rotate_saved_offline_access(store, path, binding, cancelled)
            return access.token, access.expires_at
        except LinkingRefreshRejected:
            raise
        except LinkingResponseError as error:
            if (error.route == 'app_linking_token'
                    and not error.request_started
                    and error.operation_finished is not None
                    and error.operation_finished.is_set()):
                # The exact old refresh token remains valid because completed
                # transport proves its request never reached dispatch.
                raise
            raise LinkingReconnectRequired(
                'Sign in to the gallery again.',
            ) from None
        except (RuntimeError, OSError):
            # A rotation can have committed remotely. Stop this session rather
            # than repeatedly treating a fenced credential as ready for uploads.
            raise LinkingReconnectRequired('Sign in to the gallery again.') from None

    session.enable_renewal(renew)


def saved_offline_hint_path(legacy_path: Path, issuer: str, scope: str) -> Path:
    """Resolve the original hint owner for a verified offline scope.

    Args:
        legacy_path (Path): Profile's existing global offline-link file.
        issuer (str): Exact canonical issuer of the consent.
        scope (str): Existing approved offline scope.
    Returns:
        Path: Issuer-specific rolling hint or the supported legacy global hint.
    """
    if scope.endswith(ROLLING_SCOPE_SUFFIX):
        return offline_binding_path(legacy_path, issuer)
    return legacy_path


def restore_saved_offline_session(
    store: NativeCredentialStore, path: Path, binding: OfflineBinding,
    cancelled: Event, *, retry_safe_transients: bool = False,
) -> tuple[LinkingSession, LinkedIdentity] | None:
    """Restore exactly the same approved session through the shared native vault.

    Args:
        store (NativeCredentialStore): Current user's secure storage owner.
        path (Path): Exact non-secret hint path for this known scope.
        binding (OfflineBinding): Trusted issuer, account and original approval.
        cancelled (Event): Current operation's network lifetime.
        retry_safe_transients (bool): Allow one retry only for a completed
            transient discovery read or a refresh proven not to have dispatched.
            False preserves the existing one-shot contract for other callers.
    Returns:
        tuple[LinkingSession, LinkedIdentity] | None: Verified live session and
            identity, or None when discovery cannot admit that grant.
    Raises:
        LinkingError: The grant was refused or the identity could not be verified.
        LinkingResponseError: An opted-in restore proves a retryable transport
            failure after the request owner released its physical operation.
        RuntimeError: Secure rotation or local binding confirmation did not complete.
    """
    capabilities = _discover_saved_link_capabilities(
        binding.issuer, cancelled, retry_safe_transients,
    )
    required = 'rolling_access' if binding.scope.endswith(ROLLING_SCOPE_SUFFIX) else 'offline_access'
    if cancelled.is_set() or required not in capabilities:
        return None
    access = _rotate_saved_offline_access_for_restore(
        store, path, binding, cancelled, retry_safe_transients,
    )
    session = LinkingSession(
        access.issuer, access.token, access.expires_at, access.scope,
        admin_preload_supported=ADMIN_PRELOAD_CAPABILITY in capabilities,
        gallery_tree_supported=GALLERY_TREE_CAPABILITY in capabilities,
        thumbnail_batch_supported=THUMBNAIL_BATCH_CAPABILITY in capabilities,
        photo_operations_supported=PHOTO_OPERATION_CAPABILITY in capabilities,
        sliding_access_supported=SLIDING_ACCESS_CAPABILITY in capabilities,
    )
    try:
        identity = session.identity()
        if (identity.user_id != binding.account_id or identity.username != access.username
                or access.issuer != binding.issuer or access.scope != binding.scope
                or cancelled.is_set()):
            raise LinkingError('Offline identity is unavailable.')
        enable_rolling_renewal(session, store, path, binding)
        return session, identity
    except Exception:
        session.close()
        raise


def _released_transient_failure(
    error: LinkingResponseError, route: str, cancelled: Event,
) -> bool:
    """Require transient transport failure, completed physical release and no cancel.

    Args:
        error (LinkingResponseError): Sanitized error from the exact route.
        route (str): Required discovery or refresh endpoint.
        cancelled (Event): Lifetime of the saved restore operation.
    Returns:
        bool: True when one additional safe attempt is eligible.
    """
    return (
        error.route == route
        and error.reason in (
            'dns_failure', 'connect_failure', 'tls_failure', 'timeout',
            'transport_failure',
        )
        and error.operation_finished is not None
        and error.operation_finished.is_set()
        and not cancelled.is_set()
    )


def _discover_saved_link_capabilities(
    issuer: str, cancelled: Event, retry_safe_transients: bool,
) -> frozenset[str]:
    """Read exact saved-link capabilities with an optional safe GET replay.

    Args:
        issuer (str): Exact issuer captured by the approved binding.
        cancelled (Event): Current operation's network lifetime.
        retry_safe_transients (bool): Whether this passive restore may retry.
    Returns:
        frozenset[str]: Valid capabilities, or empty when unsupported/unavailable.
    """
    if not retry_safe_transients:
        return discover_linking_capabilities(issuer, cancelled)
    for attempt in range(OFFLINE_RESTORE_MAX_ATTEMPTS):
        try:
            return discover_linking_capabilities(
                issuer, cancelled, propagate_transport_errors=True,
            )
        except LinkingResponseError as error:
            if (attempt + 1 >= OFFLINE_RESTORE_MAX_ATTEMPTS
                    or not _released_transient_failure(
                        error, 'app_linking_discovery', cancelled,
                    )):
                return frozenset()
    return frozenset()


def _rotate_saved_offline_access_for_restore(
    store: NativeCredentialStore, path: Path, binding: OfflineBinding,
    cancelled: Event, retry_safe_transients: bool,
) -> OfflineAccess:
    """Rotate the exact saved grant, optionally replaying proven no-dispatch.

    Args:
        store (NativeCredentialStore): Current user's secure storage owner.
        path (Path): Exact issuer-specific restart hint.
        binding (OfflineBinding): Original issuer, account and approved scope.
        cancelled (Event): Current operation's network lifetime.
        retry_safe_transients (bool): Whether this passive restore may retry.
    Returns:
        OfflineAccess: Verified replacement access for the same binding.
    Raises:
        LinkingError: Rotation failed, was cancelled or may have dispatched.
    """
    if not retry_safe_transients:
        return rotate_saved_offline_access(store, path, binding, cancelled)
    for attempt in range(OFFLINE_RESTORE_MAX_ATTEMPTS):
        try:
            return rotate_saved_offline_access(store, path, binding, cancelled)
        except LinkingResponseError as error:
            if (attempt + 1 >= OFFLINE_RESTORE_MAX_ATTEMPTS
                    or error.request_started
                    or not _released_transient_failure(
                        error, 'app_linking_token', cancelled,
                    )):
                raise
    raise OfflineLinkingError('Saved gallery access is unavailable.')
