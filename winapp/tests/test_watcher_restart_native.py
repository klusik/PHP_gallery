# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_restart_native.py
# Module Type: Native Watcher restart regression
# Purpose: Qualify real linked HTTP and restart behavior in Qt.
# Responsibilities:
#   - Verify ambiguity and unattended recovery of a damaged projection.
#   - Retain exact process, original, queue and operator-action evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise durable Watcher restart through the Qt desktop."""

from datetime import datetime, timezone
import hashlib
from http.client import HTTPConnection, RemoteDisconnected
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from threading import Thread
import time
import unittest
from unittest.mock import patch

from PIL import Image

from uploader import state_store
from uploader.flight_jobs import SessionPlan
from uploader.models import JsonValue
from watcher_restart_fixture import (
    ACCESS_TOKEN, FOLLOWING_SOURCE, GALLERY_ID, PHASE_SECONDS, PROJECTION_SOURCE_NAMES,
    RESTART_DIAGNOSTIC_BYTES, RESTART_EVENT_LIMIT,
    RESTART_DIAGNOSTICS_ENV, RETRY_AFTER_SECONDS, SOURCE_NAMES, LoopbackGallery,
    RestartDiagnostics, RestartScene, prepare_scene, restart_error, wait_until,
)


# Purpose: Bound a native scene from process launch through durable shutdown.
# Type: int. Units: seconds. Scope: each original or restarted fixture process.
# Consumers: WatcherRestartNativeTests.run_stage. Rationale: 23 seconds covers
# bootstrap, the held fault and both loopback retries inside the audit partition.
RESTART_CHILD_SECONDS = 23
# Purpose: Retain the useful tail of one failed child's diagnostic.
# Type: int. Units: characters. Scope: failed child output in the audit report.
# Consumers: WatcherRestartNativeTests.run_stage. Rationale: 2400 characters
# preserve the final exception and its owner location without dumping a GUI log.
CHILD_DIAGNOSTIC_LIMIT = 2400


class WatcherRestartNativeTests(unittest.TestCase):
    """Verify one confined Gallery through independent GUI process lifetimes."""

    def run_stage(
        self, stage: str, profile: Path, issuer: str, expect_review: bool,
        *, process: dict[str, JsonValue] | None = None,
    ) -> dict[str, JsonValue]:
        """Run one child and read its completed redacted evidence.

        Args:
            stage (str): Capture predecessor or Qt restart process.
            profile (Path): Temporary profile shared only by this scenario.
            issuer (str): Exact parent-owned loopback Gallery issuer.
            expect_review (bool): Whether first upload leaves unresolved work.
            process (dict[str, JsonValue] | None): Owned stage outcome for failure evidence.
        Returns:
            dict[str, JsonValue]: Child PID, actions and relevant durable facts.
        Raises:
            AssertionError: Child state, exit status or report is missing.
        """
        test_directory = Path(__file__).resolve().parent
        winapp = test_directory.parent
        report_path = profile / f'{stage}-evidence.json'
        environment = dict(os.environ)
        environment['PYTHONPATH'] = os.pathsep.join(map(str, (
            winapp, winapp.parent, test_directory,
        )))
        if process is not None:
            environment[RESTART_DIAGNOSTICS_ENV] = '1'
            process.update(outcome='launching', started_monotonic=time.monotonic(),
                           timeout_seconds=RESTART_CHILD_SECONDS)
        try:
            child = subprocess.run(
                [
                    sys.executable, str(test_directory / 'watcher_restart_native_child.py'),
                    stage, str(profile), issuer, 'lost' if expect_review else 'retry',
                    str(report_path),
                ],
                env=environment, cwd=winapp.parent, capture_output=True, text=True,
                encoding='utf-8', errors='replace', timeout=RESTART_CHILD_SECONDS,
                check=False,
            )
        except subprocess.TimeoutExpired as failure:
            if process is not None:
                process.update(outcome='timeout', exit_code=None, timeout_seconds=failure.timeout)
                failure.cmd = [stage]
                failure.output = failure.stderr = None
                self.fail(f'{stage} restart child timed out')
            diagnostic = failure.stderr or ''
            if isinstance(diagnostic, bytes):
                diagnostic = diagnostic.decode('utf-8', errors='replace')
            self.fail(f'{stage} restart child timed out\n{diagnostic[-CHILD_DIAGNOSTIC_LIMIT:]}')
        finally:
            if process is not None:
                observed_end = time.monotonic()
                process.update(finished_monotonic=observed_end)
        if process is not None:
            process.update(outcome='exited', exit_code=child.returncode)
        diagnostic = child.stderr[-CHILD_DIAGNOSTIC_LIMIT:] if process is None else ''
        self.assertEqual(0, child.returncode, f'{stage} restart child failed\n{diagnostic}')
        self.assertTrue(report_path.is_file(), f'{stage} report is missing.')
        report = json.loads(report_path.read_text(encoding='utf-8'))
        self.assertIsInstance(report, dict)
        return report

    def retain_failure(
        self, profile: Path, server: LoopbackGallery, processes: dict[str, dict[str, JsonValue]],
        failure: BaseException, cleanup: Exception | None,
    ) -> None:
        """Publish the latest child checkpoints and loopback ledger beside recovery evidence.

        Args:
            profile (Path): Owned profile holding bounded child checkpoints.
            server (LoopbackGallery): Parent-owned synthetic endpoint.
            processes (dict[str, dict[str, JsonValue]]): Per-stage launch and exit observations.
            failure (BaseException): Primary scenario failure.
            cleanup (Exception | None): Secondary owned shutdown failure.
        Returns:
            None: Adds a safe evidence reference to the original failure.
        """
        try:
            checkpoints: dict[str, JsonValue] = {}
            for stage in processes:
                path = profile / f'{stage}-evidence.checkpoint.json'
                try:
                    with path.open('rb') as checkpoint:
                        raw = checkpoint.read(RESTART_DIAGNOSTIC_BYTES + 1)
                    if len(raw) > RESTART_DIAGNOSTIC_BYTES:
                        raise ValueError('Child checkpoint exceeds its bound.')
                    checkpoints[stage] = json.loads(raw)
                except (OSError, ValueError) as error:
                    checkpoints[stage] = {'unavailable': type(error).__name__}
            payload: dict[str, JsonValue] = {
                'schema_version': 1, 'scenario': 'qt-late',
                'utc': datetime.now(timezone.utc).isoformat(),
                'processes': processes, 'checkpoints': checkpoints,
                'loopback': server.request_snapshot(), 'exception': restart_error(failure),
                'cleanup_exception': restart_error(cleanup) if cleanup is not None else [],
            }
            artifacts = os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
            if artifacts:
                directory = Path(artifacts)
                directory.mkdir(parents=True, exist_ok=True)
                name = 'watcher-restart-qt-late-failure.json'
                state_store.atomic_write_json(directory / name, payload, max_bytes=RESTART_DIAGNOSTIC_BYTES)
                failure.add_note(f'Restart failure evidence: {name}')
            else:
                encoded = json.dumps(payload)
                if len(encoded.encode('utf-8')) > RESTART_DIAGNOSTIC_BYTES:
                    raise ValueError('Restart failure evidence exceeds its bound.')
                failure.add_note('Restart failure evidence: ' + encoded)
        except Exception as error:
            failure.add_note(f'Restart failure evidence unavailable: {type(error).__name__}')

    def damage_pending_order(self, scene: RestartScene) -> tuple[str, str]:
        """Reorder two saved pending paths after the predecessor has exited.

        Args:
            scene (RestartScene): Confined profile with the original Finish row.
        Returns:
            tuple[str, str]: SHA-256 of the intact and damaged files on disk.
        """
        path = scene.directory / 'watch-drain.json'
        original_digest = hashlib.sha256(path.read_bytes()).hexdigest()
        original = scene.read_queue()
        folder = Path(scene.config.watched_folder)
        expected = [str(folder / name) for name in PROJECTION_SOURCE_NAMES[1:]]
        self.assertEqual(expected, original['pending'])
        damaged_order = list(reversed(expected))
        state_store.atomic_write_json(
            path, {**original, 'pending': damaged_order}, require_sync=True,
        )
        damaged = scene.read_queue()
        self.assertEqual(damaged_order, damaged['pending'])
        self.assertEqual(original, {**damaged, 'pending': expected})
        damaged_digest = hashlib.sha256(path.read_bytes()).hexdigest()
        self.assertNotEqual(original_digest, damaged_digest)
        return original_digest, damaged_digest

    def verify_scenario(
        self, toolkit: str, expect_review: bool, *, late_recovery: bool = False,
    ) -> None:
        """Complete the named Qt journey and compare all queue identities.

        Args:
            toolkit (str): Qt restart stage selected by this test.
            expect_review (bool): Lost reply requiring the scoped Skip decision.
            late_recovery (bool): Whether the native window must browse while
                the exact primary journal is moved aside before automatic repair.
        Returns:
            None: Exact requests, durable dispositions and intervention counts pass.
        """
        if sys.platform not in ('win32', 'darwin'):
            self.skipTest('Native linked profiles require Windows or macOS.')
        if toolkit in ('qt', 'qt-late') and importlib.util.find_spec('PySide6') is None:
            if os.environ.get('PHP_GALLERY_REQUIRE_QT') == '1':
                self.fail('The focused audit requires the native Qt restart driver.')
            self.skipTest('Optional Qt source dependencies are absent.')

        with tempfile.TemporaryDirectory(prefix='watcher-native-restart-') as temporary:
            # A resolved temporary root gives both processes the same owner path.
            root = Path(temporary).resolve()
            profile, remote = root / 'profile', root / 'gallery'
            profile.mkdir()
            remote.mkdir()
            originals: dict[str, bytes] = {}
            names = SOURCE_NAMES if expect_review else PROJECTION_SOURCE_NAMES
            colors = ('#2468ac', '#d08027', '#478544')
            for name, color in zip(names, colors[:len(names)], strict=True):
                body = io.BytesIO()
                Image.new('RGB', (2, 2), color).save(body, format='PNG')
                originals[name] = body.getvalue()
            with LoopbackGallery(
                remote, originals, expect_review,
                held_upload_name=None, record_events=late_recovery,
            ) as server:
                issuer = f'http://localhost:{server.server_port}/Galerie'
                scene = prepare_scene(profile, issuer, expect_review)
                sources = Path(scene.config.watched_folder)
                for name, content in originals.items():
                    (sources / name).write_bytes(content)
                serving = Thread(
                    target=server.serve_forever, name='WatcherRestartGallery', daemon=True,
                )
                serving.start()
                processes: dict[str, dict[str, JsonValue]] = {}
                try:
                    prior = self.run_stage(
                        'capture', profile, issuer, expect_review,
                        process=processes.setdefault('capture', {}) if late_recovery else None,
                    )
                    self.assertEqual(1, prior['finish_calls'])
                    self.assertEqual(scene.target.binding(), prior['binding'])
                    self.assertEqual(scene.directory.name, prior['session_id'])
                    self.assertGreater(prior['cutoff'], 0)
                    self.assertIs(prior['frozen'], True)
                    self.assertIs(prior['completed'], False)
                    self.assertIs(prior['retained_stop'], False)
                    self.assertIs(prior['competing_owner_refused'], True)
                    original_items = prior['items']
                    self.assertEqual(names, tuple(
                        Path(item['source']['path']).name for item in original_items
                    ))
                    with server.lock:
                        early_attempts = [(name, outcome) for name, outcome, _, _ in server.attempts]
                        self.assertEqual([], server.following_inventory)
                    if expect_review:
                        self.assertEqual([(SOURCE_NAMES[0], 'lost')], early_attempts)
                        self.assertEqual('uncertain', original_items[0]['state'])
                        self.assertEqual(0, original_items[1]['attempts'])
                    else:
                        self.assertEqual([
                            (SOURCE_NAMES[0], 'receipt'), (SOURCE_NAMES[1], 'retry'),
                        ], early_attempts)
                        self.assertEqual('acknowledged', original_items[0]['state'])
                        self.assertEqual('retry_wait', original_items[1]['state'])
                        self.assertEqual(0, original_items[2]['attempts'])
                        if not late_recovery:
                            original_digest, damaged_digest = self.damage_pending_order(scene)
                    self.assertFalse((remote / SOURCE_NAMES[1]).exists())

                    restarted = self.run_stage(
                        toolkit, profile, issuer, expect_review,
                        process=processes.setdefault(toolkit, {}) if late_recovery else None,
                    )
                    final = scene.read_queue()
                    self.assertNotEqual(prior['process_id'], restarted['process_id'])
                    self.assertEqual(prior['binding'], final['binding'])
                    self.assertEqual(prior['session_id'], final['session_id'])
                    self.assertEqual(prior['cutoff'], final['cutoff'])
                    self.assertIs(final['completed'], True)
                    self.assertEqual([], final['pending'])
                    self.assertTrue(SessionPlan.load(scene.directory).completed)
                    self.assertEqual([], server.failures)
                    expected_uploads = [
                        (SOURCE_NAMES[0], 'lost' if expect_review else 'receipt'),
                        (SOURCE_NAMES[1], 'retry'), (SOURCE_NAMES[1], 'receipt'),
                    ]
                    if not expect_review:
                        expected_uploads.append((FOLLOWING_SOURCE, 'receipt'))
                    wire_uploads = [(name, outcome) for name, outcome, _, _ in server.attempts]
                    self.assertEqual(expected_uploads, wire_uploads)
                    self.assertEqual(
                        [hashlib.sha256(originals[name]).hexdigest()
                         for name, _, _, _ in server.attempts],
                        [digest for _, _, _, digest in server.attempts],
                    )
                    _, _, refused_at, _ = server.attempts[1]
                    _, _, retried_at, _ = server.attempts[2]
                    self.assertGreaterEqual(retried_at - refused_at, RETRY_AFTER_SECONDS)
                    missing_originals = [name for name in names if not (sources / name).is_file()]
                    self.assertEqual([], missing_originals)
                    self.assertCountEqual(names, [path.name for path in remote.iterdir()])
                    for name, content in originals.items():
                        self.assertEqual(content, (sources / name).read_bytes())
                        self.assertEqual(content, (remote / name).read_bytes())

                    final_items = final['items']
                    terminal_states = [('acknowledged', 'uploaded')] * len(names)
                    if expect_review:
                        terminal_states[0] = ('skipped', 'skipped_by_user')
                    self.assertEqual(terminal_states, [
                        (item['state'], item['disposition']) for item in final_items
                    ])
                    for original, terminal in zip(original_items, final_items, strict=True):
                        for field in ('item_id', 'sequence', 'source'):
                            self.assertEqual(original[field], terminal[field])
                        self.assertEqual(
                            hashlib.sha256(originals[Path(terminal['source']['path']).name]).hexdigest(),
                            terminal['sha256'],
                        )

                    actions = restarted['actions']
                    self.assertIsInstance(actions, list)
                    self.assertIs(restarted['receipt_confirmation_available'], False)
                    self.assertIs(restarted['retained_before_review'], expect_review)
                    self.assertIs(restarted['same_startup_finalizer'], True)
                    self.assertEqual(restarted['confirmation_count'], restarted['prompt_count'])
                    projection: dict[str, JsonValue] = {}
                    if expect_review:
                        self.assertIs(restarted['observed_stored_hash'], True)
                        self.assertIs(restarted['activity_reachable'], True)
                        self.assertEqual(['activity', 'watcher', 'review', 'skip'], actions)
                        self.assertLessEqual(restarted['confirmation_count'], 1)
                        self.assertGreaterEqual(refused_at, restarted['decision_started_at'])
                        self.assertIs(restarted['faults']['startup_permission_failed'], True)
                        self.assertIs(restarted['faults']['startup_permission_recovered'], True)
                    elif late_recovery:
                        self.assertEqual([], actions)
                        self.assertEqual(0, restarted['prompt_count'])
                        self.assertIs(restarted['restored_exact_bytes'], True)
                        self.assertIs(
                            restarted['restored_from_gui_after_responsive_pages'], True,
                        )
                        self.assertIs(restarted['restricted_shell_observed'], True)
                        self.assertIs(restarted['photos_responsive'], True)
                        self.assertIs(restarted['activity_responsive'], True)
                        self.assertGreaterEqual(restarted['photos_probe_count'], 2)
                        self.assertGreaterEqual(restarted['activity_probe_count'], 2)
                        self.assertEqual(['photos', 'activity'], restarted['probe_actions'])
                        self.assertEqual(1, restarted['finish_call_count'])
                        self.assertIs(restarted['finish_candidate_exact'], True)
                        self.assertIs(restarted['same_window'], True)
                        self.assertIs(restarted['same_page_after_recovery'], True)
                        self.assertIs(restarted['same_startup_finalizer'], True)
                        self.assertIs(restarted['faults']['activity_released'], True)
                        self.assertEqual(len(names), restarted['terminal_items'])
                        self.assertEqual(
                            ['acknowledged'] * len(names), restarted['terminal_states'],
                        )
                        projection = {'late_recovery': {
                            key: restarted[key] for key in (
                                'activity_probe_count', 'finish_call_count',
                                'finish_candidate_exact', 'photos_probe_count',
                                'probe_actions',
                                'restored_exact_bytes',
                                'restored_from_gui_after_responsive_pages',
                                'same_page_after_recovery', 'same_window',
                            )
                        }}
                        projection['late_recovery']['restricted_shell_observed'] = True
                    else:
                        expected_actions = []
                        self.assertEqual(expected_actions, actions)
                        self.assertEqual(0, restarted['prompt_count'])
                        repaired = restarted['faults']
                        self.assertIs(repaired['retry_readback_failed'], False)
                        order = list(PROJECTION_SOURCE_NAMES[1:])
                        self.assertEqual(order, repaired['restored_pending_order'])
                        self.assertEqual(original_digest, repaired['restored_journal_sha256'])
                        witness = scene.directory / '.watch-drain-repair-witness'
                        witness_digest = hashlib.sha256(witness.read_bytes()).hexdigest()
                        self.assertEqual(damaged_digest, witness_digest)
                        self.assertIs(repaired['activity_held_at_repair'], True)
                        self.assertIs(repaired['activity_released'], True)
                        self.assertLessEqual(repaired['repair_at'], retried_at)
                        inventory_outcomes = [outcome for outcome, _ in server.following_inventory]
                        self.assertEqual(['dropped', 'replied'], inventory_outcomes)
                        (_, dropped_at), (_, replied_at) = server.following_inventory
                        self.assertLessEqual(retried_at, dropped_at)
                        self.assertLess(dropped_at, replied_at)
                        self.assertLessEqual(replied_at, server.attempts[-1][2])
                        projection = {
                            'damaged_pending_order': list(reversed(order)),
                            'restored_pending_order': repaired['restored_pending_order'],
                            'damaged_journal_sha256': damaged_digest,
                            'repair_witness_sha256': witness_digest,
                            'restored_journal_sha256': repaired['restored_journal_sha256'],
                            'restored_before_wire_retry': True,
                            'activity_held_at_repair': repaired['activity_held_at_repair'],
                            'following_inventory_outcomes': inventory_outcomes,
                        }
                    faults = restarted['faults'] if expect_review else prior['faults']
                    for label in ('activity_held', 'activity_released',
                                  'retry_readback_failed', 'retry_readback_recovered'):
                        self.assertIs(faults[label], True, label)
                    self.assertGreater(faults['retry_at'], 0)
                    artifacts = os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
                    if artifacts:
                        directory = Path(artifacts)
                        directory.mkdir(parents=True, exist_ok=True)
                        case = 'lost' if expect_review else 'retry'
                        (directory / f'watcher-restart-{toolkit}-{case}.json').write_text(
                            json.dumps({
                                'backend': toolkit, 'scenario': case,
                                'phase_pids': [prior['process_id'], restarted['process_id']],
                                'accepted': len(final_items),
                                'confirmed': sum(row['state'] == 'acknowledged' for row in final_items),
                                'retained': sum(row['state'] != 'acknowledged' for row in final_items),
                                'lost_originals': len(missing_originals),
                                'original_hashes': {
                                    name: hashlib.sha256(content).hexdigest()
                                    for name, content in originals.items()
                                },
                                'initial_owner_finish_calls': prior['finish_calls'],
                                'same_startup_finalizer': True,
                                'recovered_startup_permission': (
                                    restarted['faults']['startup_permission_recovered']
                                ),
                                'operator_actions_after_restart': actions,
                                'decision_confirmations': restarted['confirmation_count'],
                                'unexpected_prompts': (
                                    restarted['prompt_count'] - restarted['confirmation_count']
                                ),
                                'duplicate_commits': sum(
                                    max(0, sum(
                                        request[0] == name and request[1] in ('lost', 'receipt')
                                        for request in server.attempts
                                    ) - 1) for name in originals
                                ),
                                'wire_outcomes': [attempt[1] for attempt in server.attempts],
                                'wire_uploads': wire_uploads,
                                'retry_interval_seconds': retried_at - refused_at,
                                **projection,
                            }, indent=2), encoding='utf-8',
                        )
                finally:
                    primary = sys.exception()
                    if late_recovery and primary is not None:
                        self.retain_failure(profile, server, processes, primary, None)
                    try:
                        server.shutdown()
                        serving.join(PHASE_SECONDS)
                        self.assertFalse(serving.is_alive())
                    except Exception as cleanup:
                        if late_recovery:
                            self.retain_failure(profile, server, processes, primary or cleanup,
                                                cleanup if primary is not None else None)
                        if not late_recovery or primary is None:
                            raise

    def test_qt_lost_reply_retains_exact_head_after_restart(self) -> None:
        """Exercise the real Qt Review decision and continuation after loss.

        Returns:
            None: One necessary decision advances only the later exact FIFO item.
        """
        self.verify_scenario('qt', expect_review=True)

    def test_qt_saved_retry_finishes_with_zero_interaction(self) -> None:
        """Exercise passive Qt startup with a damaged pending projection.

        Returns:
            None: Exact repair, safe transport retry and Finish need no actions.
        """
        self.verify_scenario('qt', expect_review=False)

    def test_qt_late_saved_finish_recovers_inside_responsive_shell(self) -> None:
        """Recover the exact saved Finish after Qt has opened restricted.

        Returns:
            None: One unchanged shell browses Photos and Activity before the
                original journal is restored and completed without a prompt.
        """
        self.verify_scenario('qt-late', expect_review=False, late_recovery=True)


class WatcherRestartDiagnosticsTests(unittest.TestCase):
    """Verify bounded failure evidence through the registered portable owner."""

    def test_timeout_retains_private_partial_restart_evidence(self) -> None:
        """Retain a timeout, child blocker and real loopback outcomes without private data.

        Returns:
            None: A confined controlled failure preserves its original exception and evidence.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            profile, artifacts = root / 'profile', root / 'artifacts'
            profile.mkdir()
            stage = 'qt-late'
            child = RestartDiagnostics(profile / f'{stage}-evidence.checkpoint.json', stage)
            child.mark('qt_ready_callback', 'restricted_window_visible')
            child.mark('exact_finish_attached', 'finish_owner_stopped')
            child.observed.update(owner_alive=True, owner_phase='draining')
            child.save()
            private = 'private-fixture-sentinel'
            payload = json.dumps({
                'gallery_id': GALLERY_ID, 'files': [{'filename': FOLLOWING_SOURCE, 'private': private}],
            })
            owner = WatcherRestartNativeTests()
            process: dict[str, JsonValue] = {}
            with LoopbackGallery(root, {FOLLOWING_SOURCE: b'fixture'}, False, record_events=True) as server:
                serving = Thread(target=server.serve_forever, daemon=True)
                serving.start()
                try:
                    for dropped in (True, False):
                        connection = HTTPConnection('127.0.0.1', server.server_port, timeout=PHASE_SECONDS)
                        try:
                            connection.request('POST', '/?page=app_linking_inventory',
                                               body=payload, headers={'Authorization': 'Bearer ' + ACCESS_TOKEN})
                            if dropped:
                                with self.assertRaises(RemoteDisconnected):
                                    connection.getresponse()
                            else:
                                response = connection.getresponse()
                                self.assertEqual(200, response.status)
                                response.read()
                        finally:
                            connection.close()
                    wait_until(
                        lambda: any(event['event'] == 'response_written_200'
                                    for event in server.request_snapshot()['events']),
                        'The completed inventory request did not reach the diagnostic ledger.',
                    )
                    original = subprocess.TimeoutExpired(
                        [private, str(profile)], RESTART_CHILD_SECONDS, stderr=private,
                    )
                    cleanup = PermissionError(13, private, str(profile))
                    with patch.object(subprocess, 'run', side_effect=original), patch.dict(
                        os.environ, {'PHP_GALLERY_WATCH_RECOVERY_QA_DIR': str(artifacts)},
                    ):
                        try:
                            owner.run_stage(stage, profile, private, False, process=process)
                        except AssertionError as failure:
                            self.assertIs(failure.__context__, original)
                            self.assertIn('restart child timed out', str(failure))
                            owner.retain_failure(profile, server, {stage: process}, failure, cleanup)
                            self.assertIn('watcher-restart-qt-late-failure.json', failure.__notes__[0])
                        else:
                            self.fail('Controlled timeout did not preserve the failure outcome.')
                    report_path = artifacts / 'watcher-restart-qt-late-failure.json'
                    data = report_path.read_bytes()
                    self.assertLessEqual(len(data), RESTART_DIAGNOSTIC_BYTES)
                    for secret in (private, str(profile), json.dumps(str(profile))[1:-1], ACCESS_TOKEN):
                        self.assertNotIn(secret.encode(), data)
                        self.assertNotIn(secret, str(original))
                    report = json.loads(data)
                    self.assertEqual('timeout', report['processes'][stage]['outcome'])
                    self.assertEqual(RESTART_CHILD_SECONDS, report['processes'][stage]['timeout_seconds'])
                    self.assertIsNone(report['processes'][stage]['exit_code'])
                    self.assertEqual('finish_owner_stopped', report['checkpoints'][stage]['expected'])
                    self.assertTrue(report['checkpoints'][stage]['observed']['owner_alive'])
                    self.assertEqual('exact_finish_attached', report['checkpoints'][stage]['last_completed'])
                    self.assertEqual('TimeoutExpired', report['exception'][1]['type'])
                    self.assertEqual('context', report['exception'][1]['relation'])
                    self.assertEqual(13, report['cleanup_exception'][0]['errno'])
                    events = report['loopback']['events']
                    self.assertEqual(2, report['loopback']['requests'])
                    self.assertLessEqual(len(events), RESTART_EVENT_LIMIT)
                    self.assertEqual(
                        [(1, 'inventory_reply_dropped'), (2, 'response_written_200')],
                        [(event['request'], event['event']) for event in events
                         if event['event'] in ('inventory_reply_dropped', 'response_written_200')],
                    )
                    self.assertEqual(sorted(event['monotonic'] for event in events),
                                     [event['monotonic'] for event in events])
                finally:
                    server.shutdown()
                    serving.join(PHASE_SECONDS)
                    self.assertFalse(serving.is_alive())
