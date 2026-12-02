# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_restart_native.py
# Module Type: Native Watcher restart regression
# Purpose: Qualify real linked HTTP and restart behavior in Tk and Qt.
# Responsibilities:
#   - Verify ambiguity and unattended recovery of a damaged projection.
#   - Retain exact process, original, queue and operator-action evidence.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise durable Watcher restart through both native backends."""

import hashlib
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

from PIL import Image

from uploader import state_store
from uploader.flight_jobs import SessionPlan
from uploader.models import JsonValue
from watcher_restart_fixture import (
    FOLLOWING_SOURCE, PHASE_SECONDS, PROJECTION_SOURCE_NAMES, RETRY_AFTER_SECONDS,
    SOURCE_NAMES, LoopbackGallery, RestartScene, prepare_scene,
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
    ) -> dict[str, JsonValue]:
        """Run one child and read its completed redacted evidence.

        Args:
            stage (str): Capture predecessor, Tk or Qt restart process.
            profile (Path): Temporary profile shared only by this scenario.
            issuer (str): Exact parent-owned loopback Gallery issuer.
            expect_review (bool): Whether first upload leaves unresolved work.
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
            diagnostic = failure.stderr or ''
            if isinstance(diagnostic, bytes):
                diagnostic = diagnostic.decode('utf-8', errors='replace')
            self.fail(f'{stage} restart child timed out\n{diagnostic[-CHILD_DIAGNOSTIC_LIMIT:]}')
        self.assertEqual(
            0, child.returncode,
            f'{stage} restart child failed\n{child.stderr[-CHILD_DIAGNOSTIC_LIMIT:]}',
        )
        self.assertTrue(report_path.is_file(), f'{stage} report is missing.')
        report = json.loads(report_path.read_text(encoding='utf-8'))
        self.assertIsInstance(report, dict)
        return report

    def run_held_tray_exit_stage(
        self, profile: Path, issuer: str, server: LoopbackGallery,
    ) -> dict[str, JsonValue]:
        """Release one exact upload only after native tray-exit evidence.

        Args:
            profile (Path): Temporary profile shared with the native child.
            issuer (str): Exact parent-owned loopback Gallery issuer.
            server (LoopbackGallery): Parent-owned upload gate and ledger.
        Returns:
            dict[str, JsonValue]: Child report after held-owner retirement.
        Raises:
            AssertionError: The child missed the held request or failed to exit.
        """
        test_directory = Path(__file__).resolve().parent
        winapp = test_directory.parent
        report_path = profile / 'tk-exit-evidence.json'
        environment = dict(os.environ)
        environment['PYTHONPATH'] = os.pathsep.join(map(str, (
            winapp, winapp.parent, test_directory,
        )))
        child = subprocess.Popen(
            [
                sys.executable, str(test_directory / 'watcher_restart_native_child.py'),
                'tk-exit', str(profile), issuer, 'retry', str(report_path),
            ],
            env=environment, cwd=winapp.parent, stdout=subprocess.PIPE,
            stderr=subprocess.PIPE, text=True, encoding='utf-8', errors='replace',
        )
        observed = profile.parent / 'tray-exit-observed'
        deadline = time.monotonic() + RESTART_CHILD_SECONDS
        try:
            while (not observed.is_file() and child.poll() is None
                   and time.monotonic() < deadline):
                time.sleep(0.01)
            gate_observed = (
                observed.is_file() and server.held_upload_entered.is_set()
            )
        finally:
            server.release_held_upload.set()
        try:
            stdout, stderr = child.communicate(timeout=RESTART_CHILD_SECONDS)
        except subprocess.TimeoutExpired:
            child.kill()
            stdout, stderr = child.communicate()
            self.fail(
                'Tk tray-exit child timed out\n'
                f'{stderr[-CHILD_DIAGNOSTIC_LIMIT:]}',
            )
        self.assertEqual(
            0, child.returncode,
            f'Tk tray-exit child failed\n{stderr[-CHILD_DIAGNOSTIC_LIMIT:]}',
        )
        self.assertTrue(
            gate_observed,
            'Tk did not prove responsive tray Exit while the exact upload was held.',
        )
        self.assertTrue(report_path.is_file(), f'Tk report is missing. {stdout[-200:]}')
        report = json.loads(report_path.read_text(encoding='utf-8'))
        self.assertIsInstance(report, dict)
        return report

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
        """Complete the named Tk or Qt journey and compare all queue identities.

        Args:
            toolkit (str): Native Tk or Qt backend selected by this test.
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
        if toolkit == 'tk-late' and importlib.util.find_spec('tkinter') is None:
            if os.environ.get('PHP_GALLERY_REQUIRE_WATCH_RECOVERY_TK') == '1':
                self.fail('The focused audit requires the native Tk late-recovery driver.')
            self.skipTest('Optional Tk source dependencies are absent.')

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
                held_upload_name=(FOLLOWING_SOURCE if toolkit == 'tk-exit' else None),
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
                try:
                    prior = self.run_stage('capture', profile, issuer, expect_review)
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

                    restarted = (
                        self.run_held_tray_exit_stage(profile, issuer, server)
                        if toolkit == 'tk-exit'
                        else self.run_stage(toolkit, profile, issuer, expect_review)
                    )
                    if toolkit == 'tk-exit':
                        self.assertEqual(['tray_exit'], restarted['actions'])
                        self.assertIs(restarted['tray_exit_while_held'], True)
                        self.assertIs(restarted['tray_exit_responsive'], True)
                        self.assertIs(restarted['held_owner_alive'], True)
                        self.assertIs(restarted['held_owner_retired'], True)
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
                        if toolkit == 'tk-late':
                            self.assertIs(restarted['shell_visible_while_missing'], True)
                            self.assertIs(
                                restarted['initial_window_expired_while_missing'], True,
                            )
                            self.assertIs(
                                restarted['no_finish_while_journal_absent'], True,
                            )
                            restored_at = restarted['journal_restored_monotonic']
                            self.assertIsInstance(restored_at, float)
                            wire_times = [
                                at for _, _, at, _ in server.attempts[len(early_attempts):]
                            ] + [at for _, at in server.following_inventory]
                            self.assertTrue(wire_times)
                            self.assertGreaterEqual(min(wire_times), restored_at)
                        else:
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
                        if toolkit == 'tk-late':
                            projection['late_recovery']['initial_window_expired_while_missing'] = (
                                restarted['initial_window_expired_while_missing']
                            )
                            projection['late_recovery']['no_finish_while_journal_absent'] = (
                                restarted['no_finish_while_journal_absent']
                            )
                            projection['late_recovery']['wire_requests_before_return'] = 0
                        else:
                            projection['late_recovery']['restricted_shell_observed'] = True
                    else:
                        expected_actions = ['tray_exit'] if toolkit == 'tk-exit' else []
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
                        if toolkit == 'tk-exit':
                            projection['tray_exit'] = {
                                'responsive_while_held': restarted['tray_exit_responsive'],
                                'original_owner_alive': restarted['held_owner_alive'],
                                'original_owner_retired': restarted['held_owner_retired'],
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
                    server.shutdown()
                    serving.join(PHASE_SECONDS)
                    self.assertFalse(serving.is_alive())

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

    def test_tk_late_saved_finish_recovers_inside_responsive_shell(self) -> None:
        """Restore an armed Tk Finish journal after the initial window expires.

        Returns:
            None: Real Photos and Activity turns remain available until exact
                original journal bytes return and startup Finish completes.
        """
        self.verify_scenario('tk-late', expect_review=False, late_recovery=True)

    def test_tk_lost_reply_retains_exact_head_after_restart(self) -> None:
        """Exercise the real Tk Review decision and continuation after loss.

        Returns:
            None: One necessary decision advances only the later exact FIFO item.
        """
        self.verify_scenario('tk', expect_review=True)

    def test_tk_saved_retry_finishes_with_zero_interaction(self) -> None:
        """Exercise passive Tk startup with a damaged pending projection.

        Returns:
            None: Exact repair, safe transport retry and Finish need no actions.
        """
        self.verify_scenario('tk', expect_review=False)

    def test_tk_tray_exit_waits_for_exact_active_upload(self) -> None:
        """Keep Tk responsive and the accepted owner live through tray Exit.

        Returns:
            None: One held exact upload settles before physical owner teardown.
        """
        self.verify_scenario('tk-exit', expect_review=False)
