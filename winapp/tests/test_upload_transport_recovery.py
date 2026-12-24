# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_upload_transport_recovery.py
# Module Type: Regression Test
# Purpose: Verify retry metadata and actual transport completion for upload recovery.
# Responsibilities:
#   - Separate known pre-storage refusal from generic post-dispatch failure.
#   - Exercise the common native pipeline lease without any external traffic.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Transport recovery evidence with simulated responses and real local leases."""

import json
import socket
import subprocess
import sys
import tempfile
import threading
import unittest
from email.message import Message
from email.utils import formatdate
from pathlib import Path
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader import linking as linking
from uploader.linking import transport as linking_transport
from uploader.linked_upload import LinkedTargetLease, UploadPipelineLease
from uploader.models import PhotoUploadIdentity

# Purpose: Bound readiness and teardown for the independent lease owner.
# Type: float. Units: seconds. Scope: one cross-process lease regression.
# Consumers: test_subprocess_owns_profile_and_target_until_release.
# Rationale: A stuck child must fail this fixture without hanging the hosted job.
CROSS_PROCESS_LEASE_TIMEOUT_SECONDS = 8.0

_CROSS_PROCESS_LEASE_CHILD = """
import sys
from pathlib import Path
from uploader.linked_upload import LinkedTargetLease, UploadPipelineLease

profile = Path(sys.argv[1])
binding = sys.argv[2]
pipeline = UploadPipelineLease(profile)
target = LinkedTargetLease(profile, binding)
pipeline.acquire()
try:
    target.acquire()
    print('READY', flush=True)
    sys.stdin.readline()
finally:
    target.release()
    pipeline.release()
"""


class UploadTransportRecoveryTests(unittest.TestCase):
    """Trust only validated transport metadata when authorizing another head attempt."""

    def test_photo_receipt_requires_saved_gallery_operation_and_original(self) -> None:
        """Check exact receipt binding and preserve an unknown outcome.

        Returns:
            None: Changing any scope or original field cannot confirm delivery.
        """
        identity = PhotoUploadIdentity('a' * 32, 7, 'b' * 64, 13)
        status = {'ok': True, 'operation_id': identity.operation_id, 'gallery_id': identity.gallery_id}
        self.assertEqual(('unknown', None), identity.observe({**status, 'state': 'unknown'}))
        self.assertEqual(('pending', None), identity.observe({**status, 'state': 'pending'}))
        receipt = {'image_id': 41, 'sha256': identity.sha256, 'size': identity.size}
        confirmed = {**status, 'state': 'confirmed', 'receipt': receipt}
        self.assertEqual(('confirmed', 41), identity.observe(confirmed))
        self.assertEqual(('registered', 41), identity.observe({**confirmed, 'state': 'registered'}))
        for invalid in (
            {**confirmed, 'operation_id': 'c' * 32},
            {**confirmed, 'gallery_id': 8},
            {**confirmed, 'receipt': {**receipt, 'sha256': 'c' * 64}},
            {**confirmed, 'receipt': {**receipt, 'size': True}},
            {**confirmed, 'receipt': {**receipt, 'image_id': True}},
            {**confirmed, 'state': 'unknown'},
        ):
            with self.assertRaises(ValueError):
                identity.observe(invalid)

    def response_error(self, status: int, attested: bool = False) -> linking.LinkingResponseError:
        """Execute the real transport against one controlled HTTP response.

        Args:
            status (int): Synthetic HTTP refusal status.
            attested (bool): Whether the application marked pre-storage admission refusal.

        Returns:
            LinkingResponseError: Actual typed failure with completion and retry metadata.
        """
        response = mock.MagicMock()
        response.status = status
        headers = Message()
        headers['Content-Type'] = 'application/json'
        headers['Cache-Control'] = 'no-store'
        headers['Retry-After'] = '60'
        if attested:
            headers['X-PHP-Gallery-Upload-Phase'] = 'rejected-before-store-v1'
        response.headers = headers
        response.read.return_value = json.dumps({'error': 'temporarily_unavailable'}).encode()
        response.__enter__.return_value = response
        connection = mock.Mock()
        connection.getresponse.return_value = response
        with mock.patch.object(linking_transport, '_linking_connection', return_value=connection):
            with self.assertRaises(linking.LinkingResponseError) as raised:
                linking_transport._request_json(
                    'https://gallery.example.test', 'app_linking_upload', 'POST',
                    b'body', 'pga_' + 'a' * 64,
                    multipart_boundary='PHPGalleryFixtureBoundary', content_length=4,
                )
        connection.request.assert_called_once()
        return raised.exception

    def test_retry_after_validation_includes_http_dates_and_ambiguity(self) -> None:
        """Reject malformed or repeated hints without discarding valid HTTP dates.

        Returns:
            None: The queue receives bounded positive seconds or explicit absence.
        """
        # Structural fixed Unix epoch makes HTTP-date decoding deterministic.
        epoch = 1_800_000_000.0
        self.assertEqual(60, linking.validated_retry_after(['60'], epoch))
        self.assertEqual(30, linking.validated_retry_after([formatdate(epoch + 30, usegmt=True)], epoch))
        # RFC 9110 permits IMF-fixdate and requires recipients to accept the
        # two obsolete HTTP-date forms for compatibility.
        for value in (
            'Friday, 15-Jan-27 08:00:30 GMT',
            'Fri Jan 15 08:00:30 2027',
        ):
            self.assertEqual(30, linking.validated_retry_after([value], epoch))
        duplicate_date = formatdate(epoch + 30, usegmt=True)
        for values in (
            [], ['0'], ['-1'], ['60', '60'],
            [duplicate_date, duplicate_date], [f'{duplicate_date}, {duplicate_date}'],
            ['Fri, 15 Jan 2027 08:00:30'], ['bad'],
            ['999999999'], [formatdate(
                epoch + linking.UPLOAD_RETRY_AFTER_MAX_SECONDS + 1,
                usegmt=True,
            )],
        ):
            self.assertIsNone(linking.validated_retry_after(values, epoch))

    def test_application_limit_is_distinct_from_ambiguous_server_failure(self) -> None:
        """Retain phase and Retry-After without treating every 503 as safe rejection.

        Returns:
            None: Exact 429 and attested 503 are safe. Generic 502, 503 and
                504 retain ambiguity, the validated delay and physical completion.
        """
        limited = self.response_error(429)
        self.assertEqual(60, limited.retry_after_seconds)
        self.assertTrue(limited.definitely_rejected)
        self.assertTrue(limited.request_started)
        self.assertTrue(limited.operation_finished.is_set())
        for status in (502, 503, 504):
            with self.subTest(status=status):
                generic = self.response_error(status)
                self.assertEqual(status, generic.status)
                self.assertEqual(60, generic.retry_after_seconds)
                self.assertFalse(generic.definitely_rejected)
                self.assertTrue(generic.request_started)
                self.assertTrue(generic.operation_finished.is_set())
        attested = self.response_error(503, True)
        self.assertTrue(attested.definitely_rejected)

    def test_dns_failure_has_no_dispatch_and_finished_worker_evidence(self) -> None:
        """Prove an unsent failure using the actual worker's completion event.

        Returns:
            None: The request never starts and the original worker has terminated.
        """
        connection = mock.Mock()
        connection.connect.side_effect = socket.gaierror('synthetic unavailable DNS')
        with mock.patch.object(linking_transport, '_linking_connection', return_value=connection):
            with self.assertRaises(linking.LinkingResponseError) as raised:
                linking_transport._request_json(
                    'https://gallery.example.test', 'app_linking_upload', 'POST',
                    b'body', 'pga_' + 'a' * 64,
                    multipart_boundary='PHPGalleryFixtureBoundary', content_length=4,
                )
        self.assertFalse(raised.exception.request_started)
        self.assertTrue(raised.exception.operation_finished.is_set())
        connection.request.assert_not_called()

    def test_common_lease_refuses_a_second_live_pipeline(self) -> None:
        """Fence Watcher/import/one-shot owners through the same real native lease.

        Returns:
            None: A second consumer is refused until the first explicitly releases ownership.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary)
            first, second = UploadPipelineLease(profile), UploadPipelineLease(profile)
            first.acquire()
            try:
                with self.assertRaises(linking.LinkingError):
                    second.acquire()
            finally:
                first.release()
            second.acquire()
            second.release()

    def test_subprocess_owns_profile_and_target_until_release(self) -> None:
        """Prove profile and target OS locks span an independently held process.

        Returns:
            None: Both same-profile writer fences refuse contenders until the
                child confirms acquisition and receives explicit release.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary)
            binding = 'd' * 64
            child = subprocess.Popen(
                [
                    sys.executable, '-c', _CROSS_PROCESS_LEASE_CHILD,
                    str(profile), binding,
                ],
                cwd=WINAPP_DIR, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                stderr=subprocess.PIPE, text=True, bufsize=1,
            )
            ready = threading.Event()
            child_lines: list[str] = []

            def read_ready_signal() -> None:
                """Read the child's bounded acquisition signal off-thread.

                Returns:
                    None: Signals EOF or the first complete child status line.
                """
                assert child.stdout is not None
                child_lines.append(child.stdout.readline().strip())
                ready.set()

            reader = threading.Thread(target=read_ready_signal, daemon=True)
            reader.start()
            try:
                self.assertTrue(ready.wait(CROSS_PROCESS_LEASE_TIMEOUT_SECONDS))
                self.assertEqual(['READY'], child_lines)
                with self.assertRaises(linking.LinkingError):
                    UploadPipelineLease(profile).acquire()
                with self.assertRaises(linking.LinkingError):
                    LinkedTargetLease(profile, binding).acquire()
            finally:
                if child.poll() is None and child.stdin is not None:
                    child.stdin.write('release\n')
                    child.stdin.flush()
                try:
                    child.wait(timeout=CROSS_PROCESS_LEASE_TIMEOUT_SECONDS)
                except subprocess.TimeoutExpired:
                    child.kill()
                    child.wait(timeout=CROSS_PROCESS_LEASE_TIMEOUT_SECONDS)
                reader.join(CROSS_PROCESS_LEASE_TIMEOUT_SECONDS)
                if child.stdin is not None:
                    child.stdin.close()
                if child.stdout is not None:
                    child.stdout.close()
                if child.stderr is not None:
                    child.stderr.close()

            self.assertFalse(reader.is_alive())
            self.assertEqual(0, child.returncode)
            pipeline = UploadPipelineLease(profile)
            target = LinkedTargetLease(profile, binding)
            pipeline.acquire()
            try:
                target.acquire()
            finally:
                target.release()
                pipeline.release()
