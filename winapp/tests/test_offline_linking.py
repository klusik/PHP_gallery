# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_offline_linking.py
# Module Type: Regression Test
# Purpose: Exercise explicit offline rotation without Windows or network APIs.
# Responsibilities:
#   - Verify fencing, exact account and scope before credential replacement.
#   - Retain the fence after ambiguous, invalid and failed rotation outcomes.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Check offline credential transitions using a vault and transport double."""

import base64
import tempfile
import time
from pathlib import Path
from threading import Event, Thread, current_thread
import unittest
from types import TracebackType
from unittest.mock import MagicMock, patch
from urllib.parse import parse_qs

from uploader import linking as linking
from uploader.linking import attempt as linking_attempt
from uploader.linking import session_lifecycle as linking_session_lifecycle
from uploader import credential_store as credentials
from uploader import offline_linking as offline
from uploader.models import JsonValue

# Purpose: Bound Event waits and worker joins in concurrency regressions.
# Type: float
# Units: seconds
# Scope: WinApp offline-linking fixture workers.
# Consumers: concurrent refresh and dispatch-failure tests.
# Rationale: A broken owner must fail the fixture instead of hanging hosted CI.
TEST_WORKER_JOIN_SECONDS = 5.0


def _token(prefix: str, byte: bytes) -> str:
    """Build one deterministic canonical test credential.

    Args:
        prefix (str): Credential type prefix.
        byte (bytes): One fixture byte repeated for the protocol's 32-byte value.

    Returns:
        str: Canonical URL-safe test credential.
    """
    return prefix + base64.urlsafe_b64encode(byte * 32).rstrip(b'=').decode('ascii')


class _Transaction:
    """Model the vault owner's conservative refresh fence without native APIs."""

    def __init__(self, store: '_Store') -> None:
        """Bind a transaction to its isolated vault double.

        Args:
            store (_Store): Test owner containing the credential and marker.

        Returns:
            None: Prepares the transaction.
        """
        self.store = store

    def __enter__(self) -> '_Transaction':
        """Enter only when no prior uncertain rotation remains.

        Returns:
            _Transaction: Active simulated transaction.

        Raises:
            CredentialRefreshPending: A previous refresh is still pending.
        """
        if self.store.pending:
            raise credentials.CredentialRefreshPending('Credential refresh needs recovery.')
        self.store.events.append('enter')
        return self

    def __exit__(
        self, exc_type: type[BaseException] | None,
        exc_value: BaseException | None, traceback: TracebackType | None,
    ) -> bool:
        """Exit without clearing a pending marker after an exception.

        Args:
            exc_type (type[BaseException] | None): Protected exception type.
            exc_value (BaseException | None): Protected exception instance.
            traceback (TracebackType | None): Protected exception traceback.

        Returns:
            bool: False, preserving the protected exception.
        """
        self.store.events.append('exit')
        return False

    def read_current(self) -> bytes | None:
        """Read the local record only inside the held transaction.

        Returns:
            bytes | None: Current bound credential record or absence.
        """
        self.store.events.append('read')
        return self.store.record

    def begin_rotation(self) -> None:
        """Persist the simulated pending fence before network activity.

        Returns:
            None: Marks the credential pending.
        """
        self.store.events.append('begin')
        self.store.pending = True

    def commit_rotated(self, payload: bytes) -> None:
        """Commit the replacement only when the fixture allows storage.

        Args:
            payload (bytes): Versioned new credential record.

        Returns:
            None: The replacement is stored and pending is cleared.

        Raises:
            RuntimeError: The simulated storage outcome is uncertain.
        """
        self.store.events.append('commit')
        if self.store.fail_commit:
            raise RuntimeError('private simulated storage failure')
        self.store.record = payload
        self.store.pending = False

    def abort_unstarted_rotation(self) -> None:
        """Clear only the fixture fence when transport proves no dispatch.

        Returns:
            None: The original test credential remains stored and available.
        """
        self.store.events.append('abort_unstarted')
        self.store.pending = False


class _Store:
    """Provide a minimal isolated vault double for the offline workflow."""

    def __init__(self) -> None:
        """Prepare an empty vault and operation sequence.

        Returns:
            None: Initializes per-test storage state.
        """
        self.record = None
        self.pending = False
        self.fail_commit = False
        self.events = []

    def write(self, issuer: str, account_id: int, payload: bytes) -> None:
        """Save a test record through the approved initial-write boundary.

        Args:
            issuer (str): Trusted test issuer.
            account_id (int): Bound fixture Admin ID.
            payload (bytes): Versioned credential record.

        Returns:
            None: Stores the test value.
        """
        self.events.append('write')
        self.record = payload

    def refresh_transaction(self, issuer: str, account_id: int) -> _Transaction:
        """Create a transaction for the fixture issuer and account.

        Args:
            issuer (str): Trusted test issuer.
            account_id (int): Bound fixture Admin ID.

        Returns:
            _Transaction: Fenced transaction double.
        """
        return _Transaction(self)

    def discard_pending_refresh(self, issuer: str, account_id: int) -> bool:
        """Discard local pending state without asserting server revocation.

        Args:
            issuer (str): Trusted test issuer.
            account_id (int): Bound fixture Admin ID.

        Returns:
            bool: True if a pending local record was removed.
        """
        if not self.pending:
            return False
        self.record = None
        self.pending = False
        return True


class OfflineLinkingTests(unittest.TestCase):
    """Exercise validated, one-shot offline refresh sequencing."""

    def setUp(self) -> None:
        """Prepare one explicitly approved test connection.

        Returns:
            None: A deterministic bound credential is ready in a fake vault.
        """
        self.store = _Store()
        self.issuer = 'https://gallery.example/Galerie'
        self.account = 19
        self.scope = offline.IDENTITY_SCOPE + ' offline_access'
        self.old = _token('pglr_', b'a')
        self.new = _token('pglr_', b'b')
        self.access = _token('pgla_', b'c')
        offline.store_approved_refresh(
            self.store, self.issuer, self.account, self.scope, self.old, 100,
        )
        self.store.events.clear()
        self.response = {
            'access_token': self.access, 'token_type': 'Bearer',
            'expires_in': 100, 'scope': self.scope,
            'refresh_token': self.new, 'refresh_expires_in': 100,
        }
        self.identity = {'user': {'id': self.account, 'username': 'admin'},
                         'scope': self.scope}

    def _rotate(self) -> offline.OfflineAccess:
        """Run one refresh using the exact fixture binding.

        Returns:
            offline.OfflineAccess: Verified bearer on successful completion.
        """
        return offline.rotate_offline_access(
            self.store, self.issuer, self.account, self.scope,
        )

    def test_identity_is_verified_before_storing_and_exposing_access(self) -> None:
        """Retain the pending marker through both exact HTTPS operations.

        Returns:
            None: Only a verified replacement yields a redacted bearer result.
        """
        def request(issuer: str, route: str, method: str, body: bytes | None,
                    bearer: str | None, **kwargs: object) -> dict[str, object]:
            """Check request binding while the fixture fence is held.

            Args:
                issuer (str): Exact expected trusted issuer.
                route (str): Fixed token or identity route.
                method (str): Expected HTTPS request method.
                body (bytes | None): Form-encoded token body or absent GET body.
                bearer (str | None): Identity bearer, absent on token request.
                **kwargs (threading.Event | None): Optional cancelled event
                    passed to the transport.

            Returns:
                dict[str, object]: Token response with access_token, token_type,
                    expires_in, scope, refresh_token and refresh_expires_in, or
                    identity response with scope and user id and username.
            """
            self.assertTrue(self.store.pending)
            self.assertEqual(self.issuer, issuer)
            self.store.events.append(route)
            if route == 'app_linking_token':
                self.assertEqual('POST', method)
                self.assertIsNone(bearer)
                self.assertEqual({
                    'grant_type': ['refresh_token'], 'refresh_token': [self.old],
                    'client_id': [offline.CLIENT_ID],
                }, parse_qs(body.decode('ascii')))
                return self.response
            self.assertEqual('app_linking_identity', route)
            self.assertEqual('GET', method)
            self.assertEqual(self.access, bearer)
            return self.identity

        with patch.object(offline, '_request_json', side_effect=request) as send:
            result = self._rotate()
        self.assertEqual(2, send.call_count)
        self.assertEqual(['enter', 'read', 'begin', 'app_linking_token',
                          'app_linking_identity', 'commit', 'exit'], self.store.events)
        self.assertFalse(self.store.pending)
        self.assertEqual(self.access, result.token)
        self.assertNotIn(self.access, repr(result))
        self.assertEqual(self.new, offline._unpack_refresh(self.store.record, self.scope))

    def test_lost_response_never_retries_or_releases_access(self) -> None:
        """Fence an ambiguous network outcome across subsequent calls.

        Returns:
            None: The old credential cannot trigger a second network request.
        """
        with patch.object(offline, '_request_json', side_effect=TimeoutError('secret')) as send:
            with self.assertRaises(offline.OfflineLinkingError) as caught:
                self._rotate()
            self.assertNotIn('secret', str(caught.exception))
            with self.assertRaises(offline.OfflineLinkingError):
                self._rotate()
        self.assertEqual(1, send.call_count)
        self.assertTrue(self.store.pending)
        self.assertTrue(offline.discard_uncertain_refresh(
            self.store, self.issuer, self.account,
        ))
        self.assertIsNone(self.store.record)

    def test_native_unavailability_is_distinct_only_before_the_refresh_fence(self) -> None:
        """Allow temporary browser consent only when the native read failed safely.

        Returns:
            None: A denied read never calls the server. The same error during
                replacement leaves the old access fenced and reports uncertainty.
        """
        original = self.store.record
        with (
            patch.object(_Transaction, 'read_current',
                         side_effect=credentials.CredentialStoreUnavailable),
            patch.object(offline, '_request_json') as send,
        ):
            with self.assertRaises(credentials.CredentialStoreUnavailable):
                self._rotate()
            send.assert_not_called()
        self.assertEqual(original, self.store.record)
        self.assertFalse(self.store.pending)

        with (
            patch.object(_Transaction, 'read_current', return_value=None),
            patch.object(offline, '_request_json') as send,
        ):
            with self.assertRaises(credentials.CredentialStoreUnavailable):
                self._rotate()
            send.assert_not_called()
        self.assertFalse(self.store.pending)

        with (
            patch.object(_Transaction, 'commit_rotated',
                         side_effect=credentials.CredentialStoreUnavailable),
            patch.object(offline, '_request_json',
                         side_effect=[self.response, self.identity]) as send,
        ):
            with self.assertRaises(offline.OfflineLinkingError):
                self._rotate()
        self.assertEqual(
            ['app_linking_token', 'app_linking_identity'],
            [call.args[1] for call in send.call_args_list],
        )
        self.assertEqual(original, self.store.record)
        self.assertTrue(self.store.pending)

    def test_invalid_responses_and_identity_leave_fence(self) -> None:
        """Reject scope, expiry, credential and account mismatches.

        Returns:
            None: Every failure retains the fence and does not commit.
        """
        cases = (
            ({**self.response, 'scope': offline.IDENTITY_SCOPE}, self.identity),
            ({**self.response, 'expires_in': True}, self.identity),
            ({**self.response, 'refresh_expires_in': offline.OFFLINE_REFRESH_MAX_SECONDS + 1},
             self.identity),
            ({**self.response, 'refresh_token': self.old}, self.identity),
            (self.response, {'user': {'id': self.account + 1, 'username': 'admin'},
                             'scope': self.scope}),
            (self.response, {'user': {'id': self.account, 'username': 'admin'},
                             'scope': offline.IDENTITY_SCOPE}),
        )
        initial = self.store.record
        for response, identity in cases:
            with self.subTest(response_keys=tuple(response), identity=identity):
                self.store.record = initial
                self.store.pending = False
                self.store.events.clear()
                with patch.object(offline, '_request_json', side_effect=[response, identity]):
                    with self.assertRaises(offline.OfflineLinkingError):
                        self._rotate()
                self.assertTrue(self.store.pending)
                self.assertNotIn('commit', self.store.events)

    def test_identity_transport_failure_keeps_fence(self) -> None:
        """Never commit a replacement when live identity cannot be checked.

        Returns:
            None: The response failure leaves the original credential fenced
                for explicit recovery and a subsequent attempt sends no request.
        """
        with (
            patch.object(offline, '_request_json',
                         side_effect=[self.response, TimeoutError('private')]) as send,
            self.assertLogs(level='WARNING') as diagnostic,
        ):
            with self.assertRaises(offline.OfflineRefreshPending):
                self._rotate()
            with self.assertRaises(offline.OfflineRefreshPending):
                self._rotate()
        self.assertEqual(2, send.call_count)
        self.assertTrue(self.store.pending)
        self.assertNotIn('commit', self.store.events)
        self.assertIn('phase=identity_verification detail=TimeoutError', diagnostic.output[0])
        self.assertNotIn('private', diagnostic.output[0])

    def test_initial_requires_offline_scope_and_bounded_lifetime(self) -> None:
        """Refuse implicit offline permission or impossible server lifetimes.

        Returns:
            None: No invalid initial credential is written to the vault.
        """
        self.store.events.clear()
        for scope, lifetime in ((offline.IDENTITY_SCOPE, 100),
                                (self.scope, True),
                                (self.scope, offline.OFFLINE_REFRESH_MAX_SECONDS + 1)):
            with self.subTest(scope=scope, lifetime=lifetime):
                with self.assertRaises(offline.OfflineLinkingError):
                    offline.store_approved_refresh(
                        self.store, self.issuer, self.account, scope, self.old, lifetime,
                    )
        self.assertNotIn('write', self.store.events)

    def test_saved_binding_is_bounded_and_never_overwrites(self) -> None:
        """Publish only identity hints and preserve an existing separate link.

        Returns:
            None: Replacement and wrong-issuer loads are refused.
        """
        binding = offline.OfflineBinding(self.issuer, self.account, self.scope)
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'offline-link.json'
            offline.save_offline_binding(path, binding)
            self.assertEqual(binding, offline.load_offline_binding(path, self.issuer))
            saved = path.read_text(encoding='utf-8')
            self.assertNotIn(self.old, saved)
            self.assertNotIn(self.access, saved)
            with self.assertRaises(offline.OfflineLinkingError):
                offline.save_offline_binding(
                    path, offline.OfflineBinding(self.issuer, self.account + 1, self.scope),
                )
            self.assertEqual(binding, offline.load_offline_binding(path, self.issuer))
            with self.assertRaises(offline.OfflineLinkingError):
                offline.load_offline_binding(path, 'https://other.example')
            offline.remove_offline_binding(path, binding)
            self.assertIsNone(offline.load_offline_binding(path, self.issuer))

    def test_initial_offline_exchange_preserves_exact_scope(self) -> None:
        """Accept refresh fields only on an explicitly offline code exchange.

        Returns:
            None: The initial bearer retains the server's full scope.
        """
        listener = MagicMock()
        listener.getsockname.return_value = ('127.0.0.1', 56321)
        with patch.object(linking_attempt.socket, 'socket', return_value=listener):
            attempt = linking.LinkingAttempt(self.issuer, scope=self.scope)
        self.addCleanup(attempt.close)
        attempt._phase = 'approved'
        attempt._code = _token('pglc_', b'd')
        with patch.object(linking_attempt, '_request_json', return_value=self.response):
            session, refresh, lifetime = attempt.exchange_offline_once()
        self.addCleanup(session.close)
        self.assertEqual(self.new, refresh)
        self.assertEqual(100, lifetime)
        self.assertTrue(session.available())
        self.assertFalse(session.can_list_galleries())
        self.assertFalse(session.can_upload())
        with patch.object(linking_session_lifecycle, '_request_json', return_value=self.identity):
            self.assertEqual(self.account, session.identity().user_id)

    def test_rolling_presentation_keeps_exact_scope_through_rotation(self) -> None:
        """Round-trip the new scope through the vault and live identity check.

        Returns:
            None: Renewed access retains presentation, search, and upload.
        """
        scope = linking.ROLLING_SEARCH_PRESENTATION_SCOPES[1]
        store = _Store()
        offline.store_approved_refresh(
            store, self.issuer, self.account, scope, self.old,
            offline.OFFLINE_ACCESS_MAX_SECONDS,
        )
        response = {**self.response, 'scope': scope}
        identity = {**self.identity, 'scope': scope}
        with patch.object(offline, '_request_json', side_effect=[response, identity]):
            access = offline.rotate_offline_access(
                store, self.issuer, self.account, scope,
            )
        self.assertEqual(scope, access.scope)
        session = linking.LinkingSession(
            self.issuer, access.token, access.expires_at, access.scope,
        )
        self.addCleanup(session.close)
        self.assertTrue(session.can_read_presentation())
        self.assertTrue(session.can_search_galleries())
        self.assertTrue(session.can_upload())

    def test_offline_upload_session_keeps_base_authority(self) -> None:
        """Allow only the upload and listing actions present in the base scope.

        Returns:
            None: Exact upload scope works; malformed offline scopes fail.
        """
        session = linking.LinkingSession(
            self.issuer, self.access, time.monotonic() + 100,
            linking.UPLOAD_OFFLINE_SCOPE,
        )
        self.addCleanup(session.close)
        self.assertTrue(session.can_list_galleries())
        self.assertTrue(session.can_upload())
        with self.assertRaises(linking.LinkingError):
            linking.LinkingSession(
                self.issuer, self.access, time.monotonic() + 100,
                linking.IDENTITY_SCOPE + ' offline_access gallery:upload',
            )

    def test_metadata_mutex_uses_distinct_owner_namespace(self) -> None:
        """Request the owner's shared metadata mutex before vault operations.

        Returns:
            None: The metadata flag reaches the native mutex owner.
        """
        store = credentials.WindowsCredentialStore.__new__(
            credentials.WindowsCredentialStore,
        )
        with patch.object(credentials, '_WindowsCredentialMutex') as mutex:
            store.binding_transaction(self.issuer, self.account)
        mutex.assert_called_once_with(self.issuer, self.account, metadata=True)

    def test_expired_rolling_session_renews_before_one_protected_request(self) -> None:
        """Keep the same session and dispatch an operation once after renewal.

        Returns:
            None: Rejection never replays a request and the next call renews.
        """
        scope = linking.ROLLING_GALLERY_SEARCH_SCOPES[1]
        session = linking.LinkingSession(
            self.issuer, self.access,
            time.monotonic() + offline.OFFLINE_ACCESS_MAX_SECONDS, scope,
        )
        self.addCleanup(session.close)
        renewed = _token('pgla_', b'd')
        identity = {'user': {'id': self.account, 'username': 'admin'}, 'scope': scope}
        renew = MagicMock(return_value=(
            renewed, time.monotonic() + offline.OFFLINE_ACCESS_MAX_SECONDS,
        ))
        session.enable_renewal(renew)
        with patch.object(linking_session_lifecycle, '_request_json', side_effect=[
            linking.LinkingGrantRejected('Rejected bearer.'), identity,
        ]) as request:
            with self.assertRaises(linking.LinkingGrantRejected):
                session.identity()
            request.assert_called_once()
            renew.assert_not_called()
            self.assertTrue(session.can_upload())
            self.assertTrue(session.can_search_galleries())
            self.assertEqual(self.account, session.identity().user_id)
        renew.assert_called_once()
        self.assertEqual([self.access, renewed], [
            call.args[4] for call in request.call_args_list
        ])

    def test_concurrent_expired_requests_share_one_verified_renewal(self) -> None:
        """Coalesce callers on one exact-account renewal before dispatch.

        Returns:
            None: Both reads use the same verified renewed bearer and authority.
        """
        scope = linking.ROLLING_GALLERIES_SCOPE
        session = linking.LinkingSession(
            self.issuer, self.access, time.monotonic() + 100, scope,
        )
        self.addCleanup(session.close)
        session._expires_at = time.monotonic() - 1
        renewal_started = Event()
        release_renewal = Event()
        second_waiting_for_gate = Event()
        renewed = _token('pgla_', b'd')
        identity: dict[str, JsonValue] = {
            'user': {'id': self.account, 'username': 'admin'}, 'scope': scope,
        }
        renewal_calls: list[tuple[str, int, str]] = []
        request_bearers: list[str | None] = []
        results: list[int] = []
        failures: list[BaseException] = []

        def renew(cancelled: Event) -> tuple[str, float]:
            """Hold the first renewal while the second caller reaches admission.

            Args:
                cancelled (Event): Session-wide cancellation signal.

            Returns:
                tuple[str, float]: Same-scope access and its monotonic expiry.
            """
            self.assertFalse(cancelled.is_set())
            renewal_calls.append((self.issuer, self.account, scope))
            renewal_started.set()
            if not release_renewal.wait(TEST_WORKER_JOIN_SECONDS):
                raise TimeoutError('Fixture renewal release timed out.')
            return renewed, time.monotonic() + 100

        session.enable_renewal(renew)
        gate = session._request_gate
        acquire = gate.acquire

        def observe_gate_acquire(
            blocking: bool = True, timeout: float = -1, *,
            cancelled: Event | None = None,
        ) -> bool:
            """Signal when caller two reaches the real session admission gate.

            Args:
                blocking (bool): Whether the request may wait for admission.
                timeout (float): Maximum gate wait in seconds.
                cancelled (Event | None): Optional operation cancellation.

            Returns:
                bool: Result from the real session gate owner.
            """
            if current_thread().name == 'refresh-caller-two':
                second_waiting_for_gate.set()
            return acquire(blocking, timeout, cancelled=cancelled)

        def request(
            _issuer: str, route: str, _method: str, _body: bytes | None,
            bearer: str | None, *, cancelled: Event,
        ) -> dict[str, JsonValue]:
            """Record each protected identity read after renewal.

            Args:
                _issuer (str): Requested issuer.
                route (str): Fixed request route.
                _method (str): HTTP method.
                _body (bytes | None): Optional request body.
                bearer (str | None): Bearer admitted for the protected read.
                cancelled (Event): Shared session lifetime for the identity read.

            Returns:
                dict[str, JsonValue]: Verified scope and user object with integer
                    id and string username for the exact authorized account.
            """
            self.assertEqual(self.issuer, _issuer)
            self.assertEqual('app_linking_identity', route)
            self.assertFalse(cancelled.is_set())
            request_bearers.append(bearer)
            return identity

        def first_call() -> None:
            """Perform the first identity read and capture its result or error.

            Returns:
                None: Appends one terminal outcome to the fixture collections.
            """
            try:
                results.append(session.identity().user_id)
            except BaseException as error:
                failures.append(error)

        def second_call() -> None:
            """Perform the concurrent identity read through the session gate.

            Returns:
                None: Appends one terminal outcome to the fixture collections.
            """
            first_call()

        with (
            patch.object(
                linking_session_lifecycle, '_request_json', side_effect=request,
            ),
            patch.object(gate, 'acquire', side_effect=observe_gate_acquire),
        ):
            first = Thread(target=first_call, name='refresh-caller-one')
            second = Thread(target=second_call, name='refresh-caller-two')
            first.start()
            self.assertTrue(renewal_started.wait(TEST_WORKER_JOIN_SECONDS))
            second.start()
            self.assertTrue(
                second_waiting_for_gate.wait(TEST_WORKER_JOIN_SECONDS),
            )
            release_renewal.set()
            first.join(TEST_WORKER_JOIN_SECONDS)
            second.join(TEST_WORKER_JOIN_SECONDS)

        self.assertFalse(first.is_alive())
        self.assertFalse(second.is_alive())
        self.assertEqual([], failures)
        self.assertEqual([self.account, self.account], sorted(results))
        self.assertEqual([(self.issuer, self.account, scope)], renewal_calls)
        self.assertEqual([renewed, renewed], request_bearers)

    def test_passive_restore_retries_only_after_discovery_owner_releases(self) -> None:
        """Retry one completed transient discovery read for the same saved grant.

        Returns:
            None: One released discovery failure retries with the same issuer,
                cancellation event and approved scope before any token exchange.
        """
        scope = linking.ROLLING_GALLERIES_SCOPE
        binding = offline.OfflineBinding(self.issuer, self.account, scope)
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        path = offline.offline_binding_path(
            Path(temporary.name) / 'offline-link.json', self.issuer,
        )
        offline.save_offline_binding(path, binding)
        entered = Event()
        release = Event()
        physical_release = Event()
        cancel_event = Event()
        discovery_calls: list[tuple[str, Event]] = []
        results: list[tuple[linking.LinkingSession, linking.LinkedIdentity] | None] = []
        failures: list[BaseException] = []
        store = _Store()
        offline.store_approved_refresh(
            store, self.issuer, self.account, scope, self.old,
            offline.OFFLINE_REFRESH_MAX_SECONDS,
        )
        response = dict(self.response, scope=scope)
        identity = {
            'user': {'id': self.account, 'username': 'admin'}, 'scope': scope,
        }

        def discovery(
            issuer: str, operation_cancelled: Event, *,
            propagate_transport_errors: bool = False,
        ) -> frozenset[str]:
            """Hold the first read until its physical owner is released.

            Args:
                issuer (str): Exact saved issuer supplied to discovery.
                operation_cancelled (Event): Restore operation lifetime.
                propagate_transport_errors (bool): Recovery-only error delivery.
            Returns:
                frozenset[str]: Existing rolling capability on the retry.
            Raises:
                LinkingResponseError: First completed read failed after release.
            """
            self.assertEqual(self.issuer, issuer)
            self.assertIs(cancel_event, operation_cancelled)
            self.assertTrue(propagate_transport_errors)
            discovery_calls.append((issuer, operation_cancelled))
            if len(discovery_calls) == 1:
                entered.set()
                if not release.wait(TEST_WORKER_JOIN_SECONDS):
                    raise TimeoutError('Discovery owner was not released.')
                physical_release.set()
                raise linking.LinkingResponseError(
                    'linking', 'app_linking_discovery', None, 'other',
                    'transport_failure', request_started=True,
                    operation_finished=physical_release,
                )
            self.assertTrue(physical_release.is_set())
            self.assertFalse(operation_cancelled.is_set())
            return frozenset({'rolling_access'})

        def restore() -> None:
            """Restore the exact saved session and capture its terminal result.

            Returns:
                None: Appends one restored session or one worker exception.
            """
            try:
                results.append(offline.restore_saved_offline_session(
                    store, path, binding, cancel_event,
                    retry_safe_transients=True,
                ))
            except BaseException as error:
                failures.append(error)

        with (
            patch.object(offline, 'discover_linking_capabilities', side_effect=discovery) as read,
            patch.object(offline, '_request_json', side_effect=[response, identity]) as send,
            patch.object(linking_session_lifecycle, '_request_json', return_value=identity),
            patch.object(store, 'binding_transaction', create=True,
                         new_callable=MagicMock) as binding_lock,
        ):
            worker = Thread(target=restore, name='passive-discovery-restore')
            worker.start()
            try:
                self.assertTrue(entered.wait(TEST_WORKER_JOIN_SECONDS))
                self.assertEqual(1, read.call_count)
                send.assert_not_called()
                self.assertFalse(cancel_event.is_set())
            finally:
                release.set()
                worker.join(TEST_WORKER_JOIN_SECONDS)

        self.assertFalse(worker.is_alive())
        self.assertTrue(physical_release.is_set())
        self.assertEqual([], failures)
        self.assertEqual(2, len(discovery_calls))
        self.assertEqual(self.issuer, discovery_calls[1][0])
        self.assertIs(cancel_event, discovery_calls[1][1])
        binding_lock.assert_called_once_with(self.issuer, self.account)
        self.assertEqual(2, send.call_count)
        exchange, verify = send.call_args_list
        self.assertEqual('app_linking_token', exchange.args[1])
        self.assertEqual('app_linking_identity', verify.args[1])
        self.assertEqual({
            'grant_type': ['refresh_token'],
            'refresh_token': [self.old],
            'client_id': [linking.CLIENT_ID],
        }, parse_qs(exchange.args[3].decode('ascii'), strict_parsing=True))
        self.assertIsNotNone(results[0])
        restored, restored_identity = results[0]
        self.assertEqual(self.account, restored_identity.user_id)
        self.assertEqual(scope, restored.approved_scope())
        restored.close()

    def test_passive_restore_retries_only_proven_unstarted_refresh(self) -> None:
        """Retry one exact refresh only after rollback and physical release.

        Returns:
            None: A completed no-dispatch failure reuses the original approved
                issuer, account, scope and refresh value without browser consent.
        """
        scope = linking.ROLLING_GALLERIES_SCOPE
        binding = offline.OfflineBinding(self.issuer, self.account, scope)
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        path = offline.offline_binding_path(
            Path(temporary.name) / 'offline-link.json', self.issuer,
        )
        offline.save_offline_binding(path, binding)
        entered = Event()
        release = Event()
        physical_release = Event()
        cancel_event = Event()
        requests: list[tuple[str, str, bytes | None, Event | None]] = []
        results: list[tuple[linking.LinkingSession, linking.LinkedIdentity] | None] = []
        failures: list[Exception] = []
        store = _Store()
        offline.store_approved_refresh(
            store, self.issuer, self.account, scope, self.old,
            offline.OFFLINE_REFRESH_MAX_SECONDS,
        )
        store.events.clear()
        original_record = store.record
        response = dict(self.response, scope=scope)
        identity = {
            'user': {'id': self.account, 'username': 'admin'}, 'scope': scope,
        }

        def request(
            issuer: str, route: str, method: str, body: bytes | None,
            bearer: str | None, *, cancelled: Event | None = None,
        ) -> dict[str, JsonValue]:
            """Hold one refresh, then return a verified same-scope rotation.

            Args:
                issuer (str): Exact binding issuer.
                route (str): Fixed endpoint selected by offline rotation.
                method (str): HTTP method selected by offline rotation.
                body (bytes | None): Encoded refresh form body.
                bearer (str | None): Optional bearer for this request.
                cancelled (Event | None): Restore operation cancellation.
            Returns:
                dict[str, JsonValue]: Replacement tokens or exact identity.
            Raises:
                LinkingResponseError: First POST completed before dispatch.
            """
            self.assertEqual(self.issuer, issuer)
            self.assertIs(cancel_event, cancelled)
            self.assertFalse(cancel_event.is_set())
            if route == 'app_linking_identity':
                self.assertEqual('GET', method)
                self.assertIsNone(body)
                self.assertEqual(self.access, bearer)
                self.assertTrue(store.pending)
                return identity
            self.assertEqual('app_linking_token', route)
            self.assertEqual('POST', method)
            self.assertIsNone(bearer)
            requests.append((issuer, route, body, cancelled))
            self.assertIsNotNone(body)
            if body is not None:
                fields = parse_qs(body.decode('ascii'), strict_parsing=True)
                self.assertEqual({
                    'grant_type': ['refresh_token'],
                    'refresh_token': [self.old],
                    'client_id': [linking.CLIENT_ID],
                }, fields)
            if len(requests) == 1:
                self.assertTrue(store.pending)
                entered.set()
                if not release.wait(TEST_WORKER_JOIN_SECONDS):
                    raise TimeoutError('Refresh owner was not released.')
                physical_release.set()
                raise linking.LinkingResponseError(
                    'linking', 'app_linking_token', None, 'other',
                    'connect_failure', request_started=False,
                    operation_finished=physical_release,
                )
            self.assertTrue(physical_release.is_set())
            self.assertEqual(original_record, store.record)
            self.assertTrue(store.pending)
            return response

        def restore() -> None:
            """Run the held saved-link check while the test observes ownership.

            Returns:
                None: Records the exact restored session or a worker error.
            """
            try:
                results.append(offline.restore_saved_offline_session(
                    store, path, binding, cancel_event,
                    retry_safe_transients=True,
                ))
            except Exception as error:
                failures.append(error)

        with (
            patch.object(offline, 'discover_linking_capabilities',
                         return_value=frozenset({'rolling_access'})) as discovery,
            patch.object(offline, '_request_json', side_effect=request) as send,
            patch.object(linking_session_lifecycle, '_request_json', return_value=identity),
            patch.object(store, 'binding_transaction', create=True,
                         new_callable=MagicMock) as binding_lock,
        ):
            worker = Thread(target=restore, name='passive-token-restore')
            worker.start()
            try:
                self.assertTrue(entered.wait(TEST_WORKER_JOIN_SECONDS))
                self.assertEqual(1, len(requests))
                self.assertTrue(store.pending)
                self.assertEqual(original_record, store.record)
            finally:
                release.set()
                worker.join(TEST_WORKER_JOIN_SECONDS)

        self.assertFalse(worker.is_alive())
        self.assertEqual([], failures)
        self.assertEqual(1, discovery.call_count)
        self.assertEqual(3, send.call_count)
        self.assertEqual(2, len(requests))
        self.assertTrue(physical_release.is_set())
        self.assertFalse(cancel_event.is_set())
        self.assertEqual(2, binding_lock.call_count)
        binding_lock.assert_called_with(self.issuer, self.account)
        self.assertFalse(store.pending)
        self.assertNotEqual(original_record, store.record)
        self.assertEqual(['enter', 'read', 'begin', 'abort_unstarted', 'exit',
                          'enter', 'read', 'begin', 'commit', 'exit'], store.events)
        self.assertEqual(1, len(results))
        self.assertIsNotNone(results[0])
        restored, restored_identity = results[0]
        self.assertEqual(self.account, restored_identity.user_id)
        self.assertEqual(scope, restored.approved_scope())
        restored.close()

    def test_pre_dispatch_renewal_failure_keeps_live_session_retryable(self) -> None:
        """Keep exact rolling consent ready after completed no-dispatch proof.

        Returns:
            None: The next protected read renews the same account and scope
                without closing the existing session or broadening consent.
        """
        scope = linking.ROLLING_GALLERIES_SCOPE
        binding = offline.OfflineBinding(self.issuer, self.account, scope)
        session = linking.LinkingSession(
            self.issuer, self.access, time.monotonic() + 100, scope,
        )
        self.addCleanup(session.close)
        session._expires_at = time.monotonic() - 1
        finished = Event()
        finished.set()
        error = linking.LinkingResponseError(
            'linking', 'app_linking_token', None, 'other', 'connect_failure',
            request_started=False, operation_finished=finished,
        )
        renewed = _token('pgla_', b'e')
        renewed_access = offline.OfflineAccess(
            self.issuer, self.account, scope, time.monotonic() + 100,
            renewed, 'admin',
        )
        identity = {
            'user': {'id': self.account, 'username': 'admin'}, 'scope': scope,
        }
        with (
            patch.object(
                offline, 'rotate_saved_offline_access',
                side_effect=[error, renewed_access],
            ) as rotate,
            patch.object(
                linking_session_lifecycle, '_request_json',
                return_value=identity,
            ) as request,
        ):
            offline.enable_rolling_renewal(
                session, self.store, Path('saved-link'), binding,
            )
            with self.assertRaises(linking.LinkingResponseError):
                session.identity()
            self.assertTrue(session.available())
            self.assertEqual(self.account, session.identity().user_id)

        self.assertEqual(2, rotate.call_count)
        self.assertEqual(
            (self.store, Path('saved-link'), binding, session._cancelled),
            rotate.call_args.args,
        )
        request.assert_called_once()
        self.assertEqual(renewed, request.call_args.args[4])

    def test_proven_pre_dispatch_failure_releases_only_its_refresh_fence(self) -> None:
        """Keep the old exact grant retryable when token dispatch never began.

        Returns:
            None: Verified pre-dispatch failure clears only its fence and the
                next explicit refresh can rotate the same approved credential.
        """
        finished = Event()
        finished.set()
        refusal = linking.LinkingResponseError(
            'linking', 'app_linking_token', None, 'other', 'connect_failure',
            request_started=False, operation_finished=finished,
        )
        with patch.object(offline, '_request_json', side_effect=[
            refusal, self.response, self.identity,
        ]) as send:
            with self.assertRaises(linking.LinkingResponseError) as caught:
                self._rotate()
            self.assertIs(refusal, caught.exception)
            self.assertFalse(self.store.pending)
            self.assertEqual(self.old, offline._unpack_refresh(
                self.store.record, self.scope,
            ))
            result = self._rotate()

        self.assertEqual(self.access, result.token)
        self.assertEqual(3, send.call_count)

    def test_saved_rolling_refusal_alone_clears_credential_and_hint(self) -> None:
        """Keep a failed refresh fenced unless the server definitely refused it.

        Returns:
            None: Rolling refusal removes just its binding, without replay.
        """
        refusal = linking.LinkingRefreshRejected('Server refused fixture grant.')
        ambiguous = linking.LinkingError('Fixture response lost.')
        for scope, error, removed in (
            (linking.ROLLING_GALLERIES_SCOPE, refusal, True),
            (linking.ROLLING_GALLERIES_SCOPE, ambiguous, False),
            (self.scope, refusal, False),
        ):
            with (
                self.subTest(scope=scope, removed=removed),
                tempfile.TemporaryDirectory() as directory,
            ):
                binding = offline.OfflineBinding(self.issuer, self.account, scope)
                path = Path(directory) / 'offline-link.json'
                store = _Store()
                offline.save_offline_binding(path, binding)
                offline.store_approved_refresh(
                    store, self.issuer, self.account, scope, self.old,
                    offline.OFFLINE_REFRESH_MAX_SECONDS,
                )
                expected = (linking.LinkingRefreshRejected if removed
                            else offline.OfflineLinkingError)
                with (
                    patch.object(store, 'binding_transaction', create=True,
                                 new_callable=MagicMock) as lock,
                    patch.object(offline, '_request_json', side_effect=error) as send,
                    self.assertRaises(expected),
                ):
                    offline.rotate_saved_offline_access(store, path, binding, Event())
                lock.assert_called_once_with(self.issuer, self.account)
                send.assert_called_once()
                self.assertEqual('app_linking_token', send.call_args.args[1])
                self.assertEqual(not removed, store.pending)
                self.assertEqual(removed, store.record is None)
                self.assertEqual(None if removed else binding,
                                 offline.load_offline_binding(path, self.issuer))

    def test_definite_refresh_refusal_closes_active_session(self) -> None:
        """Make an expired rolling session unavailable after definite refusal.

        Returns:
            None: The protected operation is never dispatched or replayed.
        """
        session = linking.LinkingSession(
            self.issuer, self.access,
            time.monotonic() + offline.OFFLINE_ACCESS_MAX_SECONDS,
            linking.ROLLING_GALLERIES_SCOPE,
        )
        self.addCleanup(session.close)
        session._expires_at = time.monotonic()
        renew = MagicMock(side_effect=linking.LinkingRefreshRejected('Refused.'))
        session.enable_renewal(renew)
        with patch.object(linking_session_lifecycle, '_request_json') as request:
            with self.assertRaises(linking.LinkingRefreshRejected):
                session.gallery_page()
            with self.assertRaises(linking.LinkingError):
                session.gallery_page()
        renew.assert_called_once()
        request.assert_not_called()
        self.assertFalse(session.available())

    def test_day_access_slides_across_active_days_without_rotation(self) -> None:
        """Keep real API use live across multiple original access deadlines.

        Returns:
            None: Day-v1 slides one day from request start while old servers,
                failures and local cache access cannot manufacture authority.
        """
        scope = linking.ROLLING_GALLERIES_SCOPE
        clock = [time.monotonic()]
        with patch.object(linking_session_lifecycle.time, 'monotonic', side_effect=lambda: clock[0]):
            session = linking.LinkingSession(
                self.issuer, self.access, clock[0] + offline.OFFLINE_ACCESS_MAX_SECONDS,
                scope, sliding_access_supported=True,
            )
            self.addCleanup(session.close)
            renew = MagicMock()
            session.enable_renewal(renew)
            identity = {'user': {'id': self.account, 'username': 'admin'}, 'scope': scope}
            with patch.object(linking_session_lifecycle, '_request_json', return_value=identity):
                # Multiple days of regular use must exceed both the initial
                # fifteen-minute access and the original seven-day family age.
                # Seventeen half-day vectors exercise eight full active days.
                for _ in range(17):
                    self.assertEqual(self.account, session.identity().user_id)
                    self.assertEqual(clock[0] + linking.LINKING_MAX_TOKEN_LIFETIME_SECONDS,
                                     session._expires_at)
                    clock[0] += linking.LINKING_MAX_TOKEN_LIFETIME_SECONDS / 2
            renew.assert_not_called()
            deadline = session._expires_at
            with patch.object(linking_session_lifecycle, '_request_json', side_effect=linking.LinkingError('Offline')):
                with self.assertRaises(linking.LinkingError):
                    session.identity()
            self.assertEqual(deadline, session._expires_at)
            old = linking.LinkingSession(
                self.issuer, self.access, deadline, scope,
            )
            self.addCleanup(old.close)
            old._access_used(clock[0])
            self.assertEqual(deadline, old._expires_at)

    def test_uncertain_renewal_stops_ready_state_and_never_retries(self) -> None:
        """Expose a fenced refresh as reconnect-required instead of ready.

        Returns:
            None: The callback executes once; later requests cannot repeat it.
        """
        session = linking.LinkingSession(
            self.issuer, self.access, time.monotonic() + offline.OFFLINE_ACCESS_MAX_SECONDS,
            linking.ROLLING_GALLERIES_SCOPE,
        )
        self.addCleanup(session.close)
        session._expires_at = time.monotonic()
        renew = MagicMock(side_effect=linking.LinkingReconnectRequired('Sign in again'))
        session.enable_renewal(renew)
        with patch.object(linking_session_lifecycle, '_request_json') as request:
            for _ in range(2):
                with self.assertRaises(linking.LinkingError):
                    session.gallery_page()
        renew.assert_called_once()
        request.assert_not_called()
        self.assertFalse(session.available())
        self.assertFalse(session.can_upload())

    def test_storage_failure_never_exposes_new_access(self) -> None:
        """Retain the fence when replacement storage has uncertain outcome.

        Returns:
            None: The caller receives an error and the pending marker remains.
        """
        self.store.fail_commit = True
        with patch.object(offline, '_request_json', side_effect=[self.response, self.identity]):
            with self.assertRaises(offline.OfflineLinkingError):
                self._rotate()
        self.assertTrue(self.store.pending)


if __name__ == '__main__':
    unittest.main()
