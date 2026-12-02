# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_ai_worker_recovery.py
# Module Type: AI Recovery Tests
# Purpose: Verify durable exact AI claim intent and server-bound restart recovery.
# Responsibilities:
#   - Keep only a non-secret attempt nonce and exact worker/model scope locally.
#   - Exercise exact status, unknown and claimed recovery outcomes.
#   - Fail closed when local state is malformed or cannot be durably published.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify bounded AI claim recovery across process replacement."""

import json
from multiprocessing import get_context
from multiprocessing.connection import Connection
from pathlib import Path
import queue
import tempfile
from threading import Event, Thread
from typing import Callable
import unittest
from unittest import mock

from uploader.ai import recovery
from uploader.ai import worker as ai_worker
from uploader.ai.worker import AIAnalysisWorkerThread, AIClaimJob
from uploader.models import JsonValue
from uploader.state_store import accepted_work_owner
from uploader.watcher import state as watcher_state


# Purpose: Bind one test attempt to the fake server's deterministic epoch.
# Type: int. Units: epoch seconds. Scope: one claim-ID fixture.
# Consumers: AIClaimRecoveryTests.setUp.
# Rationale: A fixed server clock proves the client never uses local wall time.
AI_RECOVERY_FIXTURE_SERVER_TIME = 1_798_876_800

# Purpose: Bound the independent-owner regression test's blocking observation.
# Type: float. Units: seconds. Scope: one test thread synchronization wait.
# Consumers: AIClaimRecoveryTests.test_ai_journal_is_independent_of_accepted_work.
# Rationale: Two seconds exposes accidental global-owner coupling without an
#   unbounded test hang when the regression returns.
AI_RECOVERY_OWNER_TEST_TIMEOUT_SECONDS = 2.0


# Purpose: Bound each fresh AI process used by the durable recovery fixture.
# Type: float. Units: seconds. Scope: one spawned fixture process.
# Consumers: AIClaimRecoveryTests._run_recovery_process.
# Rationale: Twelve seconds allows hosted interpreter and uploader imports.
AI_RECOVERY_PROCESS_TEST_TIMEOUT_SECONDS = 12.0
# Purpose: Give the exact resumed claim a stable positive server job identity.
# Type: int. Units: image AI job ID. Scope: process replacement fixture.
# Consumers: run_ai_recovery_process and its caller.
# Rationale: The value is independent of the stored recovery attempt nonce.
AI_RECOVERY_FIXTURE_JOB_ID = 73


def run_ai_recovery_process(
    directory: Path, key: str, committed_claim: dict[str, JsonValue] | None,
    result: Connection,
) -> None:
    """Run a real AI thread against an isolated, deterministic Gallery reply source.

    Args:
        directory (Path): The shared disposable profile across both interpreters.
        key (str): Synthetic scoped API key.
        committed_claim (dict[str, JsonValue] | None): Exact server grant from the
            first process, or None before any grant.
        result (Connection): One-way pipe to the parent audit fixture.
    Returns:
        None: Reports received wire calls and exact resumed job observations.
    """
    config = watcher_state.WatcherConfig(
        gallery_url='https://gallery.example', api_key=key,
        ai_worker_enabled=True, ai_model_name='fixture-model',
        ai_model_version='v1', ai_worker_lease_seconds=600,
    )
    with mock.patch.object(ai_worker, 'ai_worker_id', return_value='fixture-worker'):
        worker = AIAnalysisWorkerThread(config, queue.Queue())
    requests: list[dict[str, JsonValue]] = []
    resumed: list[tuple[str, int, int]] = []

    def post(
        _url: str, _key: str, payload: dict[str, JsonValue],
        timeout_seconds: float = ai_worker.DEFAULT_TIMEOUT_SECONDS,
        before_request: Callable[[], None] | None = None,
    ) -> dict[str, JsonValue]:
        """Simulate a server that committed an AI job before its reply was lost.

        Args:
            _url (str): Synthetic Gallery endpoint.
            _key (str): Synthetic API key.
            payload (dict[str, JsonValue]): Exact capability, claim or status fields.
            timeout_seconds (float): Worker request limit in seconds.
            before_request (Callable[[], None] | None): Exact request admission.
        Returns:
            dict[str, JsonValue]: Capability or authoritative exact attempt status.
        Raises:
            LegacyUploadResponseError: The first claim committed but lost its reply.
            AssertionError: A later request attempted to mutate or change scope.
        """
        del _url, timeout_seconds
        assert _key == key
        if before_request is not None:
            before_request()
        requests.append(dict(payload))
        capability = {
            'ok': True, 'supported': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
        }
        if payload['action'] == 'ai_claim_status':
            attempt_id = payload.get('claim_attempt_id')
            if attempt_id is None:
                return capability
            if committed_claim is None:
                return {**capability, 'claim_attempt_id': attempt_id, 'state': 'unknown'}
            for scope in ('claim_attempt_id', 'worker_id', 'model_name', 'model_version'):
                assert payload[scope] == committed_claim[scope]
            return {
                **capability, 'claim_attempt_id': attempt_id, 'state': 'claimed',
                'job': {
                    'job_id': AI_RECOVERY_FIXTURE_JOB_ID, 'claim_token': 'a' * 64,
                    'image': {'filename': 'fixture.jpg'},
                },
            }
        if payload['action'] == 'ai_next_job' and committed_claim is None:
            worker.stop()
            raise ai_worker.LegacyUploadResponseError(502)
        raise AssertionError(f'Unexpected recovery action: {payload["action"]!r}')

    def observe_job(
        _url: str, _key: str, job: AIClaimJob, lease_seconds: int,
        *, journal: recovery.AIClaimJournal, attempt_id: str,
    ) -> None:
        """Record the exact granted job at the replacement worker's boundary.

        Args:
            _url (str): Synthetic Gallery endpoint.
            _key (str): Synthetic API key.
            job (AIClaimJob): Verified current server job and live token.
            lease_seconds (int): The original requested lease in seconds.
            journal (AIClaimJournal): Durable intent owned by the replacement.
            attempt_id (str): Original exact claim intent.
        Returns:
            None: Stops the replacement before image or result mutation I/O.
        """
        del _url, _key, journal
        resumed.append((attempt_id, job['job_id'], lease_seconds))
        worker.stop()

    with result, mock.patch.object(
        recovery, 'CONFIG_DIR', directory,
    ), mock.patch.object(
        ai_worker, 'enter_background_thread_mode',
    ), mock.patch.object(
        ai_worker.http_transport, 'post_json', side_effect=post,
    ), mock.patch.object(
        worker, 'process_job', side_effect=observe_job,
    ):
        worker.start()
        # The parent owns the hard deadline for the whole interpreter.
        worker.join()
        result.send((requests, resumed))


class AIClaimRecoveryTests(unittest.TestCase):
    """Cover protected intent storage and the exact recovery wire contract."""

    def setUp(self) -> None:
        """Create an isolated profile root and one scoped journal.

        Returns:
            None: Each test begins without a pending AI attempt.
        """
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.profile = Path(self.temporary.name)
        self.config_directory = self.profile / 'PHPGalleryUploader'
        self.config_directory.mkdir()
        self.config_patch = mock.patch.object(
            recovery, 'CONFIG_DIR', self.config_directory,
        )
        self.config_patch.start()
        self.addCleanup(self.config_patch.stop)
        self.api_key = 'pgu_fixture_private_api_key'
        self.journal = recovery.AIClaimJournal(
            'https://gallery.example/index.php?page=upload_automation_upload',
            self.api_key,
        )
        self.assertIsNone(self.journal.load())
        self.assertFalse(self.journal._directory.exists())
        self.attempt = AIAnalysisWorkerThread._new_attempt(
            AI_RECOVERY_FIXTURE_SERVER_TIME, 'fixture-worker',
            'fixture-model', 'v1', 600,
        )

    def test_journal_persists_only_non_secret_attempt_and_reads_it_back(self) -> None:
        """Prove durable storage contains no API key or claim bearer.

        Returns:
            None: The exact attempt reloads while credentials and result fields
                remain absent from the profile record.
        """
        self.journal.save(self.attempt, 'processing')
        persisted = self.journal._path.read_bytes()
        self.assertNotIn(self.api_key.encode('utf-8'), persisted)
        self.assertNotIn(b'claim_token', persisted)
        self.assertNotIn(b'metadata', persisted)
        loaded = self.journal.load()
        self.assertIsNotNone(loaded)
        self.assertEqual(self.attempt, loaded['attempt'])
        self.assertEqual('processing', loaded['phase'])

    def test_key_rotation_and_issuer_change_select_separate_journals(self) -> None:
        """Keep recovery intent isolated to one issuer and API-key digest.

        Returns:
            None: A changed credential cannot read the prior attempt journal.
        """
        self.journal.save(self.attempt, 'processing')
        changed_key = recovery.AIClaimJournal(
            'https://gallery.example/index.php?page=upload_automation_upload',
            'pgu_fixture_replacement_key',
        )
        changed_issuer = recovery.AIClaimJournal(
            'https://other.example/index.php?page=upload_automation_upload',
            self.api_key,
        )
        self.assertIsNone(changed_key.load())
        self.assertIsNone(changed_issuer.load())

    def test_ai_journal_is_independent_of_accepted_work(self) -> None:
        """Keep the AI-only journal accessible during unrelated accepted work.

        Returns:
            None: The independent native lease does not wait on the profile's
                accepted-work owner lock.
        """
        owner_ready = Event()
        release_owner = Event()
        journal_done = Event()
        errors: list[BaseException] = []

        def hold_accepted_work() -> None:
            """Hold unrelated accepted-work ownership until released.

            Returns:
                None: Signals ownership and waits for the test to release it.
            """
            with accepted_work_owner(self.config_directory):
                owner_ready.set()
                release_owner.wait(AI_RECOVERY_OWNER_TEST_TIMEOUT_SECONDS * 2)

        def access_ai_journal() -> None:
            """Write the independent AI intent and retain any failure.

            Returns:
                None: Signals successful or failed completion to the test.
            """
            try:
                self.journal.save(self.attempt, 'processing')
            except BaseException as exc:  # noqa: BLE001
                errors.append(exc)
            finally:
                journal_done.set()

        owner_thread = Thread(target=hold_accepted_work)
        owner_thread.start()
        self.assertTrue(owner_ready.wait(AI_RECOVERY_OWNER_TEST_TIMEOUT_SECONDS))
        journal_thread = Thread(target=access_ai_journal)
        journal_thread.start()
        try:
            self.assertTrue(
                journal_done.wait(AI_RECOVERY_OWNER_TEST_TIMEOUT_SECONDS),
            )
        finally:
            release_owner.set()
            owner_thread.join(AI_RECOVERY_OWNER_TEST_TIMEOUT_SECONDS)
            journal_thread.join(AI_RECOVERY_OWNER_TEST_TIMEOUT_SECONDS)
        self.assertFalse(errors)
        self.assertEqual(self.attempt, self.journal.load()['attempt'])

    def test_malformed_journal_fails_closed(self) -> None:
        """Refuse to replace an unreadable prior attempt with a new one.

        Returns:
            None: Malformed local bytes remain visible to the recovery owner.
        """
        self.journal.save(self.attempt, 'processing')
        self.journal._path.write_text('{"attempt":{}}', encoding='utf-8')
        with self.assertRaises(ValueError):
            self.journal.load()

    def test_failed_required_write_does_not_publish_claim_intent(self) -> None:
        """Require durable atomic publication before a claim request can start.

        Returns:
            None: A failed state write leaves the journal absent.
        """
        with mock.patch.object(
                recovery, 'atomic_write_json', side_effect=OSError('disk full')):
            with self.assertRaises(OSError):
                self.journal.save(self.attempt, 'processing')
        self.assertIsNone(self.journal.load())

    def test_completion_direction_is_durable_and_cannot_be_reversed(self) -> None:
        """Keep a lost completion from becoming a contradictory later submit.

        Returns:
            None: One durable success marker cannot be replaced with failure.
        """
        self.journal.save(self.attempt, 'processing')
        self.journal.mark_submission(
            self.attempt['attempt_id'], 'submitting_success',
        )
        loaded = self.journal.load()
        self.assertIsNotNone(loaded)
        self.assertEqual('submitting_success', loaded['phase'])
        with self.assertRaises(ValueError):
            self.journal.mark_submission(
                self.attempt['attempt_id'], 'submitting_failure',
            )

    def test_failed_completion_marker_stops_before_mutation_admission(self) -> None:
        """Block completion when its direction cannot be durably recorded.

        Returns:
            None: Marker publication failure sets Stop and prevents submission.
        """
        worker = AIAnalysisWorkerThread.__new__(AIAnalysisWorkerThread)
        worker.stop_event = Event()
        worker._claim_uncertain = Event()
        worker.emit = mock.Mock()
        journal = mock.Mock()
        journal.mark_submission.side_effect = OSError('profile unavailable')
        self.assertFalse(worker._mark_submission_or_stop(
            journal, self.attempt['attempt_id'], 'submitting_success',
        ))
        self.assertTrue(worker.stop_event.is_set())
        self.assertTrue(worker._claim_uncertain.is_set())

    def test_claim_nonce_uses_server_clock_and_is_not_bearer_token(self) -> None:
        """Use server time for attempt identity and keep bearer token separate.

        Returns:
            None: Recovery validates a fresh opaque claim token from the server.
        """
        attempt_id = self.attempt['attempt_id']
        expected_prefix = f'{AI_RECOVERY_FIXTURE_SERVER_TIME:08x}'
        self.assertRegex(attempt_id, rf'^{expected_prefix}[0-9a-f]{{56}}$')
        worker = AIAnalysisWorkerThread.__new__(AIAnalysisWorkerThread)
        job = {
            'job_id': 37, 'claim_token': 'f' * 64,
            'image': {'id': 42},
        }
        status = {
            'ok': True, 'supported': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
            'claim_attempt_id': attempt_id, 'state': 'claimed', 'job': job,
        }
        self.assertEqual(
            'claimed', worker._validate_recovery_status(status, self.attempt),
        )
        self.assertTrue(worker._valid_recovery_job(job, self.attempt))
        self.assertNotEqual(attempt_id, job['claim_token'])

    def test_unknown_status_reissues_only_the_persisted_attempt(self) -> None:
        """Allow only exact idempotent replay after authoritative unknown.

        Returns:
            None: The request uses the durable attempt ID and exact captured
                worker/model/lease fields without allocating a replacement.
        """
        worker = AIAnalysisWorkerThread.__new__(AIAnalysisWorkerThread)
        worker.stop_event = Event()
        worker._recovery_request_checkpoint = lambda: None
        worker._recovery_backoff_seconds = 0.0
        pending = {
            'attempt': self.attempt, 'phase': 'processing', 'job': None,
        }
        empty_reply = {
            'ok': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
            'claim_attempt_id': self.attempt['attempt_id'],
            'claim_state': 'empty', 'job': None,
        }
        status = {
            'ok': True, 'supported': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
            'claim_attempt_id': self.attempt['attempt_id'], 'state': 'unknown',
        }
        with mock.patch.object(
                recovery.AIClaimJournal, 'save', return_value=None) as save:
            with mock.patch(
                    'uploader.ai.worker.http_transport.post_json',
                    side_effect=[status, empty_reply]) as post_json:
                outcome = worker._resolve_attempt(
                    'https://gallery.example/index.php', 'unused-test-key',
                    self.journal, pending,
                )
        self.assertEqual('empty', outcome)
        self.assertEqual(2, post_json.call_count)
        retry_payload = post_json.call_args_list[1].args[2]
        self.assertEqual(
            self.attempt['attempt_id'], retry_payload['claim_attempt_id'],
        )
        self.assertEqual('fixture-worker', retry_payload['worker_id'])
        self.assertEqual('fixture-model', retry_payload['model_name'])
        self.assertEqual(600, retry_payload['lease_seconds'])
        self.assertNotIn('api_key', json.dumps(retry_payload))
        save.assert_not_called()

    def test_process_replacement_recovers_lost_claim_reply(self) -> None:
        """Recover the same server-backed intent in a fresh operating-system process.

        Returns:
            None: One claim commits before the reply is lost. After physical
                process exit, the replacement observes the original exact scope
                and receives the existing job without any new claim or completion.
        """
        lost_requests, lost_work = self._run_recovery_process()
        self.assertEqual([], lost_work)
        claims = [
            payload for payload in lost_requests
            if payload['action'] == 'ai_next_job'
        ]
        self.assertEqual(1, len(claims))
        claim = claims[0]
        saved = self.journal.load()
        self.assertIsNotNone(saved)
        assert saved is not None
        self.assertEqual('processing', saved['phase'])
        self.assertEqual({
            key: value for key, value in claim.items()
            if key not in {'action', 'claim_attempt_id'}
        }, {
            key: value for key, value in saved['attempt'].items()
            if key != 'attempt_id'
        })
        attempt_id = saved['attempt']['attempt_id']
        self.assertEqual(claim['claim_attempt_id'], attempt_id)

        replacement_requests, recovered_work = self._run_recovery_process(claim)
        self.assertEqual([
            {'action': 'ai_claim_status'},
            {
                'action': 'ai_claim_status', 'claim_attempt_id': attempt_id,
                'worker_id': 'fixture-worker', 'model_name': 'fixture-model',
                'model_version': 'v1',
            },
        ], replacement_requests)
        self.assertEqual([
            (attempt_id, AI_RECOVERY_FIXTURE_JOB_ID, claim['lease_seconds']),
        ], recovered_work)
        self.assertEqual(saved, self.journal.load())

    def _run_recovery_process(
        self, committed_claim: dict[str, JsonValue] | None = None,
    ) -> tuple[list[dict[str, JsonValue]], list[tuple[str, int, int]]]:
        """Run the real AI thread under a fresh interpreter and retain wire facts.

        Args:
            committed_claim (dict[str, JsonValue] | None): The fixture server's
                exact already-committed claim request, or an untouched server.
        Returns:
            tuple[list[dict[str, JsonValue]], list[tuple[str, int, int]]]:
                Received API calls and resumed activity as nonce, job ID and lease.
        """
        context = get_context('spawn')
        receiver, sender = context.Pipe(duplex=False)
        process = context.Process(
            target=run_ai_recovery_process,
            args=(self.config_directory, self.api_key, committed_claim, sender),
        )
        with receiver, sender:
            process.start()
            sender.close()
            try:
                self.assertTrue(receiver.poll(AI_RECOVERY_PROCESS_TEST_TIMEOUT_SECONDS))
                result = receiver.recv()
                process.join(AI_RECOVERY_PROCESS_TEST_TIMEOUT_SECONDS)
                self.assertEqual(0, process.exitcode)
                return result
            finally:
                if process.is_alive():
                    process.terminate()
                    process.join(AI_RECOVERY_PROCESS_TEST_TIMEOUT_SECONDS)
                if not process.is_alive():
                    process.close()

    def test_live_completion_marker_waits_without_reanalysis(self) -> None:
        """Wait for terminal status when a submitted completion may be late.

        Returns:
            None: A claimed status after process replacement never re-analyzes
                or sends the opposite completion direction.
        """
        worker = AIAnalysisWorkerThread.__new__(AIAnalysisWorkerThread)
        worker.worker_id = 'fixture-worker'
        worker.stop_event = Event()
        worker.stop_event.wait = mock.Mock(
            side_effect=lambda _seconds: worker.stop_event.set(),
        )
        worker._claim_uncertain = Event()
        worker._claim_uncertain.set()
        worker._recovery_wait_notice_sent = False
        worker._recovery_request_checkpoint = lambda: None
        worker.emit = mock.Mock()
        worker.process_job = mock.Mock()
        document = {
            'version': 1, 'binding': 'b' * 64, 'attempt': self.attempt,
            'phase': 'submitting_success',
        }
        worker._claim_journal = mock.Mock()
        worker._claim_journal.load.return_value = document
        status = {
            'ok': True, 'supported': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
            'claim_attempt_id': self.attempt['attempt_id'],
            'state': 'claimed',
            'job': {
                'job_id': 37, 'claim_token': 'e' * 64,
                'image': {'id': 42},
            },
        }
        with mock.patch(
                'uploader.ai.worker.http_transport.post_json',
                return_value=status):
            worker._run_recovery_claim_loop(
                'https://gallery.example/index.php', 'unused-test-key',
                'fixture-model', 'v1', 600, 5.0,
            )
        worker.process_job.assert_not_called()
        worker._claim_journal.clear.assert_not_called()
        self.assertTrue(worker.stop_event.is_set())

    def test_live_uncertain_completion_reloads_marker_before_next_status(self) -> None:
        """Reload the durable marker after a same-process lost completion.

        Returns:
            None: One uncertain submission is followed by passive status reads,
                not another analysis or a contradictory completion request.
        """
        worker = AIAnalysisWorkerThread.__new__(AIAnalysisWorkerThread)
        worker.worker_id = 'fixture-worker'
        worker.stop_event = Event()
        worker.stop_event.wait = mock.Mock(
            side_effect=lambda _seconds: worker.stop_event.set(),
        )
        worker._claim_uncertain = Event()
        worker._recovery_wait_notice_sent = False
        worker._recovery_backoff_seconds = 0.0
        worker._recovery_request_checkpoint = lambda: None
        worker.emit = mock.Mock()
        processing = {
            'version': 1, 'binding': 'b' * 64, 'attempt': self.attempt,
            'phase': 'processing',
        }
        submitted = {
            'version': 1, 'binding': 'b' * 64, 'attempt': self.attempt,
            'phase': 'submitting_success',
        }
        worker._claim_journal = mock.Mock()
        worker._claim_journal.load.side_effect = [processing, submitted]

        def lose_completion(
            _upload_url: str, _api_key: str, _job: dict[str, JsonValue],
            _lease_seconds: int, *, journal: recovery.AIClaimJournal,
            attempt_id: str,
        ) -> None:
            """Model durable success intent plus a lost response.

            Args:
                _upload_url (str): Captured endpoint passed to the worker.
                _api_key (str): In-memory credential passed to the worker.
                _job (dict[str, JsonValue]): Fresh exact claim from status.
                _lease_seconds (int): Captured lease from the attempt.
                journal (AIClaimJournal): Recovery owner passed by the worker.
                attempt_id (str): Exact nonce associated with the active claim.

            Returns:
                None: The prior completion may have committed without a reply.
            """
            del _upload_url, _api_key, _job, _lease_seconds, journal, attempt_id
            worker._claim_uncertain.set()

        worker.process_job = mock.Mock(side_effect=lose_completion)
        claimed_status = {
            'ok': True, 'supported': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
            'claim_attempt_id': self.attempt['attempt_id'],
            'state': 'claimed',
            'job': {
                'job_id': 37, 'claim_token': 'd' * 64,
                'image': {'id': 42},
            },
        }
        with mock.patch(
                'uploader.ai.worker.http_transport.post_json',
                return_value=claimed_status) as post_json:
            worker._run_recovery_claim_loop(
                'https://gallery.example/index.php', 'unused-test-key',
                'fixture-model', 'v1', 600, 5.0,
            )
        worker.process_job.assert_called_once()
        self.assertEqual(2, worker._claim_journal.load.call_count)
        self.assertEqual(2, post_json.call_count)
        worker._claim_journal.clear.assert_not_called()
        self.assertTrue(worker.stop_event.is_set())

    def test_capability_probe_recovers_after_server_pause_without_new_claim(self) -> None:
        """Recover one temporarily unavailable capability with the same scope.

        Returns:
            None: One passive notice is emitted, the provider delay wins and
                recovery needs neither another worker nor a new claim.
        """
        with mock.patch.object(
            ai_worker, 'ai_worker_id', return_value='fixture-worker',
        ):
            worker = AIAnalysisWorkerThread(watcher_state.WatcherConfig(), queue.Queue())
        capability = {
            'ok': True, 'supported': True, 'claim_recovery_version': 1,
            'server_time': AI_RECOVERY_FIXTURE_SERVER_TIME,
        }
        server_pause = 17  # Fixture Retry-After wins over the one-second backoff.
        with mock.patch.object(
            ai_worker.http_transport, 'post_json', side_effect=[
                ai_worker.LegacyUploadResponseError(429, server_pause),
                ai_worker.LegacyUploadResponseError(503), capability,
            ],
        ) as send, mock.patch.object(
            worker.stop_event, 'wait', return_value=False,
        ) as wait, mock.patch.object(worker, 'emit') as emit:
            result = worker._probe_claim_recovery(
                'https://gallery.example/index.php', self.api_key,
            )
        self.assertEqual(capability, result)
        self.assertEqual([{'action': 'ai_claim_status'}] * 3, [
            call.args[2] for call in send.call_args_list
        ])
        self.assertEqual([
            mock.call(server_pause),
            mock.call(ai_worker.AI_CLAIM_RECOVERY_RETRY_DELAY_SECONDS * 2),
        ], wait.call_args_list)
        emit.assert_called_once_with(
            'warning', 'The gallery is unavailable for AI processing. WinApp will check again.',
        )
        self.assertFalse(worker._recovery_wait_notice_sent)
        self.assertEqual(0.0, worker._recovery_backoff_seconds)

    def test_pending_intent_blocks_legacy_fallback_after_downgrade(self) -> None:
        """Never lose a recovery attempt when a server was downgraded.

        Returns:
            None: Exact old-server detection cannot issue a legacy new claim while
                a protected v1 attempt remains unresolved.
        """
        config = watcher_state.WatcherConfig(
            gallery_url='https://gallery.example',
            api_key=self.api_key, ai_worker_enabled=True,
        )
        with mock.patch.object(
                ai_worker, 'ai_worker_id', return_value='fixture-worker'):
            worker = AIAnalysisWorkerThread(config, queue.Queue())
        prior = {
            'version': 1, 'binding': 'b' * 64, 'attempt': self.attempt,
            'phase': 'processing',
        }
        journal = mock.Mock()
        journal.load.return_value = prior
        with mock.patch.object(ai_worker, 'enter_background_thread_mode'), \
                mock.patch.object(ai_worker, 'AIClaimJournal', return_value=journal), \
                mock.patch.object(
                    ai_worker.http_transport, 'post_json',
                    side_effect=ai_worker.LegacyAIClaimRecoveryUnsupported(400),
                ) as post_json:
            worker._run_owned()
        post_json.assert_called_once()
        self.assertEqual('ai_claim_status', post_json.call_args.args[2]['action'])
        self.assertTrue(worker._claim_uncertain.is_set())


if __name__ == '__main__':
    unittest.main()
