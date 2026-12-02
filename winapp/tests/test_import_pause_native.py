# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_import_pause_native.py
# Module Type: Hosted native Import regression
# Purpose: Verify an accepted Import survives an explicit pause and real restart.
# Responsibilities: Compare original bytes, job identity and FIFO attempts
#   across isolated Tk and Qt processes with no unattended dispatch.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise durable Import pause across two real native GUI lifetimes."""

import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

from PIL import Image

from uploader.models import ImportItem, ImportJob, JsonValue
from uploader.state_store import JobStateStore
from uploader.watcher import state as watcher_state

# Purpose: Bound each real Tk or Qt process through startup and shutdown.
# Type: int. Units: seconds. Scope: one isolated stage from bootstrap to exit.
# Consumers: ImportPauseNativeTests.run_stage. Rationale: 24 seconds allows
# cold dependencies, the controlled response and native cleanup under CI.
IMPORT_PAUSE_CHILD_SECONDS = 24
# Purpose: Bound the useful traceback returned from a failed native stage.
# Type: int. Units: characters. Scope: one failed stage.
# Consumers: ImportPauseNativeTests.run_stage. Rationale: 3600 preserves the
# end of the traceback and phase label without uploading unrelated GUI logs.
IMPORT_PAUSE_CHILD_ERROR_CHARS = 3600
# Purpose: Count writes from the native test's one preference activation.
# Type: int. Units: attempts. Scope: one isolated resumed window.
# Consumers: ImportPauseNativeTests.qualify_toolkit. Rationale: Two simulated
# sharing refusals are followed by one verified publication.
IMPORT_EXPECTED_PREFERENCE_ATTEMPTS = 3
# Purpose: Keep the resumed native resource sampling assertion exact.
# Type: int. Units: page-navigation cycles. Scope: one toolkit child process.
# Consumers: ImportPauseNativeTests.qualify_toolkit. Rationale: The child
# compares six completed Settings/Photos/Activity cycles after a warm baseline.
IMPORT_EXPECTED_ENDURANCE_CYCLES = 6
# Purpose: Bind the native dual-hold Support samples to two virtual days.
# Type: tuple[int, int]. Units: seconds. Scope: Qt resume child observations.
# Consumers: ImportPauseNativeTests.qualify_toolkit. Rationale: Sample the
# same aged active Import while each independent page remains usable.
IMPORT_EXPECTED_HELD_VIRTUAL_AGES = (86_400, 172_800)
# Purpose: Require both safe third-head inventory retries in the Qt composition.
# Type: int. Units: failed requests. Scope: one resumed Qt native Import.
# Consumers: ImportPauseNativeTests.qualify_toolkit. Rationale: Two failures
# prove repeated pre-send recovery before one exact successful request.
IMPORT_EXPECTED_INVENTORY_FAILURES = 2
# Purpose: Count the two failed inventory calls and the final successful retry.
# Type: int. Units: requests. Scope: one resumed Qt native Import.
# Consumers: ImportPauseNativeTests.qualify_toolkit. Rationale: The same exact
# third source must be queried once after each failure and dispatched once.
IMPORT_EXPECTED_INVENTORY_REQUESTS = 3

# Purpose: Add one distinct preflight source for each virtual Qt recovery day.
# Type: tuple[tuple[str, str], ...]. Units: filename and RGB hex color per row.
# Scope: Single-workspace Qt Import endurance.
# Consumers: ImportPauseNativeTests.test_qt_import_multi_day_failures_remain_bounded.
# Rationale: Six different originals distinguish six independent retry and receipt boundaries.
QT_ENDURANCE_SOURCES = (
    ('01-day-one.png', '#2468ac'), ('02-day-two.png', '#d08027'),
    ('03-day-three.png', '#478544'), ('04-day-four.png', '#ad3074'),
    ('05-day-five.png', '#10959b'), ('06-day-six.png', '#78583a'),
)
# Purpose: Verify the virtual window represented by each durable retry cycle.
# Type: int. Units: seconds. Scope: Qt Import endurance assertions only.
# Consumers: ImportPauseNativeTests.test_qt_import_multi_day_failures_remain_bounded.
# Rationale: One day advances both owner clocks beyond the existing retry deadline.
QT_ENDURANCE_SECONDS_PER_DAY = 24 * 60 * 60


class ImportPauseNativeTests(unittest.TestCase):
    """Prove explicit pause and FIFO continuation through both native backends."""

    def run_stage(self, toolkit: str, phase: str, profile: Path) -> dict[str, JsonValue]:
        """Run one fresh native process and retrieve its complete observations.

        Args:
            toolkit (str): Native Tk or Qt driver name.
            phase (str): Active pause, restarted resume, or single-window endurance.
            profile (Path): Isolated profile for the selected native scenario.
        Returns:
            dict[str, JsonValue]: Native controls, exact worker and FIFO observations.
        Raises:
            AssertionError: The actual process failed, timed out or omitted evidence.
        """
        tests = Path(__file__).resolve().parent
        winapp = tests.parent
        evidence = profile / f'{toolkit}-{phase}.json'
        environment = dict(os.environ)
        environment['PYTHONPATH'] = os.pathsep.join(map(str, (winapp, winapp.parent, tests)))
        environment['QT_QUICK_BACKEND'] = 'software'
        try:
            process = subprocess.run(
                [sys.executable, str(tests / 'import_pause_native_child.py'),
                 toolkit, phase, str(profile), str(evidence)],
                cwd=winapp.parent, env=environment, capture_output=True, text=True,
                encoding='utf-8', errors='replace', timeout=IMPORT_PAUSE_CHILD_SECONDS,
                check=False,
            )
        except subprocess.TimeoutExpired as failure:
            diagnostic = failure.stderr or ''
            if isinstance(diagnostic, bytes):
                diagnostic = diagnostic.decode('utf-8', errors='replace')
            self.fail(f'{toolkit} {phase} timed out\n{diagnostic[-IMPORT_PAUSE_CHILD_ERROR_CHARS:]}')
        self.assertEqual(
            0, process.returncode,
            f'{toolkit} {phase} failed\n{process.stderr[-IMPORT_PAUSE_CHILD_ERROR_CHARS:]}',
        )
        observed = json.loads(evidence.read_text(encoding='utf-8'))
        self.assertIsInstance(observed, dict)
        return observed

    def require_toolkit(self, toolkit: str) -> None:
        """Require the real toolkit on its supported qualification runner.

        Args:
            toolkit (str): Native Tk or Qt backend selected by this scenario.
        Returns:
            None: The selected native toolkit is available on Windows.
        Raises:
            AssertionError: A mandatory hosted toolkit is missing.
            unittest.SkipTest: The current environment does not require the toolkit.
        """
        if sys.platform != 'win32':
            self.skipTest('Isolated native Import qualification requires Windows.')
        module = 'PySide6' if toolkit == 'qt' else 'tkinter'
        if importlib.util.find_spec(module) is None:
            required = ('PHP_GALLERY_REQUIRE_QT' if toolkit == 'qt'
                        else 'PHP_GALLERY_REQUIRE_WATCH_RECOVERY_TK')
            if os.environ.get(required) == '1':
                self.fail(f'Hosted native Import qualification requires {module}.')
            self.skipTest(f'Optional {module} runtime is unavailable.')

    def seed_profile(
        self, profile: Path, selection: tuple[tuple[str, str], ...],
    ) -> tuple[ImportJob, dict[str, bytes]]:
        """Persist a reviewed neutral job and retain its exact source bytes.

        Args:
            profile (Path): Private empty profile for the native child.
            selection (tuple[tuple[str, str], ...]): Ordered filename and RGB color pairs.
        Returns:
            tuple[ImportJob, dict[str, bytes]]: Stored job and bytes by original filename.
        """
        sources = profile / 'sources'
        sources.mkdir()
        config_store = watcher_state.ConfigStore(profile / 'config.json')
        config = config_store.load()
        config.gallery_url = 'http://localhost/Galerie'
        config.api_key = 'native-import-pause-fixture'
        config.watched_folder = str(sources)
        config.attach_sim_camera_metadata = False
        config.create_thumbnails = False
        config.close_to_tray = False
        config_store.save(config)
        job = ImportJob.create('files', 'Selected photographs', 'Fixture gallery')
        originals: dict[str, bytes] = {}
        for name, colour in selection:
            source = sources / name
            buffer = io.BytesIO()
            # A small PNG supplies valid input and distinct content identities.
            Image.new('RGB', (2, 2), colour).save(buffer, format='PNG')
            body = buffer.getvalue()
            source.write_bytes(body)
            originals[name] = body
            job.items.append(ImportItem(
                'original-' + name, str(source), name, state='queued',
                size=len(body), sha256=hashlib.sha256(body).hexdigest(),
            ))
        job.bytes_total = sum(len(body) for body in originals.values())
        JobStateStore(profile / 'upload_state.json').save_job(job)
        return job, originals

    def qualify_toolkit(self, toolkit: str) -> None:
        """Pause with a real head admitted, restart, then issue one Resume action.

        Args:
            toolkit (str): Native Tk or Qt backend to qualify separately.
        Returns:
            None: One accepted job completes in order with the same original bytes.
        """
        self.require_toolkit(toolkit)
        with tempfile.TemporaryDirectory(prefix='winapp-import-pause-') as folder:
            profile = Path(folder).resolve()
            sources = profile / 'sources'
            # Distinct filenames and pixels distinguish all three dispatches.
            job, originals = self.seed_profile(profile, (
                ('01-first.png', '#2468ac'), ('02-second.png', '#d08027'),
                ('03-last.png', '#478544'),
            ))

            paused = self.run_stage(toolkit, 'pause', profile)
            resumed = self.run_stage(toolkit, 'resume', profile)
            self.assertNotEqual(paused['process_id'], resumed['process_id'])
            self.assertIs(paused['restart_requested'], True)
            self.assertIs(resumed['restart_requested'], False)
            self.assertEqual(job.id, paused['job_id'])
            self.assertEqual(job.id, resumed['job_id'])
            self.assertEqual(paused['binding'], resumed['binding'])
            self.assertEqual(paused['started_at'], resumed['started_at'])
            self.assertGreater(paused['started_at'], 0)
            self.assertEqual(0, paused['finished_at'])
            self.assertGreater(resumed['finished_at'], 0)
            self.assertIs(paused['paused'], True)
            self.assertIs(resumed['paused'], False)
            self.assertEqual(paused['pause_revision'] + 1, resumed['pause_revision'])
            self.assertEqual(['pause'], paused['actions'])
            self.assertEqual(['resume'], resumed['actions'])
            self.assertEqual([0, 0], [paused['prompt_count'], resumed['prompt_count']])
            self.assertGreater(paused['responsive_turns'], 0)
            self.assertGreater(resumed['responsive_turns'], 1)
            self.assertIs(paused['held_import_support'], True)
            self.assertIs(resumed['held_layout_close_responsive'], True)
            self.assertEqual(IMPORT_EXPECTED_PREFERENCE_ATTEMPTS, resumed['batch_preference_attempts'])
            if toolkit == 'qt':
                held_preference = resumed['held_preference_checkpoint']
                self.assertEqual(['photos', 'activity'], held_preference['pages'])
                self.assertEqual(2, held_preference['serviced_heartbeats'])
                self.assertIs(held_preference['same_writer'], True)
                self.assertIs(held_preference['old_value_preserved_until_release'], True)
                self.assertIs(held_preference['normal_retry_committed'], True)
                self.assertIs(held_preference['verified_before_import_release'], True)
                samples = held_preference['samples']
                self.assertEqual(2, len(samples))
                ages = [sample['minimum_age_since_writer_observed_seconds'] for sample in samples]
                self.assertEqual(sorted(ages), ages)
                self.assertEqual(
                    IMPORT_EXPECTED_HELD_VIRTUAL_AGES,
                    tuple(sample['virtual_import_phase_age_seconds'] for sample in samples),
                )
                self.assertEqual(1, len({sample['held_fifo_sha256'] for sample in samples}))
                self.assertTrue(all(
                    sample['preference_writer_running'] is True
                    and sample['same_live_import_worker'] is True
                    and sample['preference_writer_size'] == held_preference['writer_size']
                    and sample['minimum_age_since_writer_observed_seconds'] >= 0
                    and sample['import_dispatches_while_held'] == 1
                    and sample['pending_fifo_count'] > 0
                    and isinstance(sample['owned_state_bytes'], int)
                    and isinstance(sample['owned_state_files'], list)
                    and isinstance(sample['native_widget_count'], int)
                    and isinstance(sample['active_native_timer_count'], int)
                    for sample in samples
                ))
                network = resumed['network_retry_checkpoint']
                self.assertEqual('03-last.png', network['source'])
                self.assertEqual(IMPORT_EXPECTED_INVENTORY_FAILURES, network['failures'])
                self.assertEqual(IMPORT_EXPECTED_INVENTORY_REQUESTS, network['requests_after_recovery'])
                self.assertEqual(['settings', 'photos'], network['pages'])
                self.assertEqual([1, 2], [
                    sample['queue_retry_attempts']
                    for sample in network['failure_observations']
                ])
                self.assertEqual([0, 0], [
                    sample['job_upload_attempts']
                    for sample in network['failure_observations']
                ])
                self.assertEqual([1, 1], [
                    sample['dispatches']
                    for sample in network['failure_observations']
                ])
                self.assertTrue(all(
                    sample['heartbeat'] and sample['same_import_worker']
                    and sample['pending'] == [job.items[-1].path]
                    and sample['fifo_order'] == [item.id for item in job.items]
                    for sample in network['failure_observations']
                ))
                self.assertEqual([1, 1, 1], network['final_job_attempts'])
                self.assertEqual([], network['final_pending'])
            endurance = resumed['navigation_endurance']
            self.assertEqual(IMPORT_EXPECTED_ENDURANCE_CYCLES, endurance['cycles'])
            self.assertIs(endurance['zero_growth'], True)
            self.assertEqual(
                [endurance['baseline']] * IMPORT_EXPECTED_ENDURANCE_CYCLES,
                endurance['observations'],
            )
            self.assertEqual([1, 0, 0], paused['attempts'])
            self.assertEqual([1, 1, 1], resumed['attempts'])
            self.assertEqual(['confirmed', 'queued', 'queued'], paused['states'])
            self.assertEqual(['confirmed'] * len(job.items), resumed['states'])
            self.assertEqual([item.id for item in job.items], paused['order'])
            self.assertEqual(paused['order'], resumed['order'])
            self.assertEqual([item.path for item in job.items[1:]], paused['pending'])
            self.assertEqual([], resumed['pending'])
            self.assertEqual(
                [(item['item_id'], item['sequence'], item['source']) for item in paused['fifo']],
                [(item['item_id'], item['sequence'], item['source']) for item in resumed['fifo']],
            )
            executed = paused['transport'] + resumed['transport']
            self.assertEqual([
                {'file': name, 'sha256': hashlib.sha256(body).hexdigest()}
                for name, body in originals.items()
            ], executed)
            for name, body in originals.items():
                self.assertEqual(body, (sources / name).read_bytes())

            artifacts = os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
            if artifacts:
                directory = Path(artifacts)
                directory.mkdir(parents=True, exist_ok=True)
                artifact: dict[str, JsonValue] = {
                    'toolkit': toolkit, 'job_id': job.id,
                    'phase_pids': [paused['process_id'], resumed['process_id']],
                    'separate_processes': True, 'same_job_and_binding': True,
                    'actions': paused['actions'] + resumed['actions'],
                    'automatic_requests_before_resume': 0, 'unexpected_prompts': 0,
                    'support_visible_while_request_held': paused['held_import_support'],
                    'optional_layout_close_responsive': resumed['held_layout_close_responsive'],
                    'thumbnail_preference_attempts_from_one_activation': resumed['batch_preference_attempts'],
                    'completed_navigation_endurance': resumed['navigation_endurance'],
                    'accepted': len(job.items), 'confirmed': len(resumed['states']),
                    'original_bytes_equal': True, 'duplicate_dispatches': 0,
                    'one_attempt_per_source': executed,
                    'event_turns_before_resume': resumed['responsive_turns'],
                }
                if toolkit == 'qt':
                    artifact['held_qt_preference_checkpoint'] = (
                        resumed['held_preference_checkpoint']
                    )
                    artifact['qt_inventory_retry_checkpoint'] = (
                        resumed['network_retry_checkpoint']
                    )
                (directory / f'import-pause-restart-{toolkit}.json').write_text(
                    json.dumps(artifact, indent=2), encoding='utf-8',
                )

    def test_qt_import_multi_day_failures_remain_bounded(self) -> None:
        """Measure one native Import and its queued work across six virtual days.

        Returns:
            None: One real Start survives six safe faults with exact receipts,
                no more upload actions, bounded queues and retired owners.
        """
        self.require_toolkit('qt')
        with tempfile.TemporaryDirectory(prefix='winapp-qt-import-endurance-') as folder:
            profile = Path(folder).resolve()
            job, originals = self.seed_profile(profile, QT_ENDURANCE_SOURCES)
            accepted = list(originals)
            observed = self.run_stage('qt', 'endurance', profile)
            self.assertEqual('initial_import', observed['workload_kind'])
            self.assertEqual(job.id, observed['job_id'])
            self.assertEqual(accepted, observed['accepted_sources'])
            self.assertEqual({name: 1 for name in accepted}, observed['faults'])
            self.assertEqual(['start'], observed['actions_at_start'])
            self.assertEqual([], observed['recovery_actions'])
            self.assertEqual(0, observed['prompt_count'])
            self.assertEqual(0, observed['fault_owners_remaining'])
            self.assertIs(observed['settled'], True)
            self.assertEqual({
                'entered': True, 'released': True, 'held_through_retry_samples': True,
            }, observed['activity_writer'])
            self.assertAlmostEqual(
                len(accepted) * QT_ENDURANCE_SECONDS_PER_DAY,
                observed['virtual_elapsed_seconds'],
            )
            self.assertEqual(len(accepted), observed['confirmed_receipts'])
            self.assertEqual([1] * len(accepted), observed['upload_attempts'])
            self.assertEqual([
                {'file': name, 'sha256': hashlib.sha256(body).hexdigest()}
                for name, body in originals.items()
            ], observed['dispatches'])
            saved = JobStateStore(profile / 'upload_state.json').get_job(job.id)
            self.assertIsNotNone(saved)
            assert saved is not None
            self.assertEqual([item.id for item in job.items], [item.id for item in saved.items])
            self.assertEqual(['confirmed'] * len(accepted), [item.state for item in saved.items])
            for name, body in originals.items():
                self.assertEqual(body, (profile / 'sources' / name).read_bytes())

            samples = observed['samples']
            self.assertIsInstance(samples, list)
            self.assertEqual(
                ['warm_baseline', 'baseline', *(['retry'] * len(accepted)), 'final'],
                [sample['phase'] for sample in samples],
            )
            self.assertEqual(0, samples[0]['resource_metrics']['import_workers']['live_count'])
            self.assertEqual(accepted, samples[1]['pending_sources'])
            self.assertEqual('inventory', samples[1]['queue_head_state'])
            self.assertIs(samples[1]['qt_heartbeat'], True)
            for index, sample in enumerate(samples[2:-1]):
                with self.subTest(day=index + 1):
                    resources = sample['resource_metrics']
                    self.assertEqual(index + 1, sample['virtual_day'])
                    self.assertAlmostEqual(
                        (index + 1) * QT_ENDURANCE_SECONDS_PER_DAY,
                        sample['virtual_elapsed_seconds'],
                    )
                    self.assertIs(sample['qt_heartbeat'], True)
                    self.assertEqual(accepted[index:], sample['pending_sources'])
                    self.assertEqual(len(accepted) - index, sample['pending_count'])
                    self.assertEqual('retry_wait', sample['queue_head_state'])
                    self.assertEqual(1, sample['queue_head_attempts'])
                    self.assertGreater(sample['scheduled_retry_delay_seconds'], 0)
                    self.assertGreater(sample['scheduled_monotonic_delay_seconds'], 0)
                    self.assertLess(sample['queue_retry_due_in_seconds'], 0)
                    self.assertLess(sample['monotonic_retry_due_in_seconds'], 0)
                    self.assertEqual(1, sample['requests_before_virtual_deadline'])
                    self.assertEqual(1, resources['import_workers']['live_count'])
                    self.assertIs(resources['import_workers']['upload_alive'], True)
                    self.assertGreaterEqual(
                        sample['oldest_pending_age_seconds'], QT_ENDURANCE_SECONDS_PER_DAY,
                    )
                    self.assertIs(resources['activity_writer']['writing'], True)
                    self.assertIs(resources['activity_writer']['alive'], True)
                    if index == 0:
                        self.assertIsNone(sample['last_useful_progress_age_seconds'])
                    else:
                        self.assertAlmostEqual(
                            QT_ENDURANCE_SECONDS_PER_DAY, sample['last_useful_progress_age_seconds'],
                        )
            final = samples[-1]
            final_resources = final['resource_metrics']
            self.assertEqual([], final['pending_sources'])
            self.assertEqual(0, final['pending_count'])
            self.assertAlmostEqual(0.0, final['last_useful_progress_age_seconds'])
            self.assertEqual(0, final_resources['import_queue']['depth'])
            self.assertGreater(final_resources['import_queue']['high_water'], 0)
            self.assertGreater(final_resources['import_queue']['max_real_dequeue_age_seconds'], 0.0)
            self.assertIs(final_resources['import_queue']['active_or_pending'], False)
            self.assertEqual(0, final_resources['import_workers']['live_count'])
            self.assertEqual(0, final_resources['activity_writer']['pending'])
            self.assertIs(final_resources['activity_writer']['writing'], False)
            self.assertIs(final_resources['activity_writer']['write_failed'], False)
            self.assertGreater(
                max(sample['resource_metrics']['activity_writer']['pending'] for sample in samples),
                0,
            )
            for sample in samples:
                resources = sample['resource_metrics']
                events = resources['import_queue']
                self.assertLessEqual(events['depth'], events['high_water'])
                self.assertLessEqual(events['high_water'], events['capacity'])
                activity = resources['activity_writer']
                self.assertLessEqual(activity['pending'], activity['capacity'])
                self.assertIs(resources['native_processes']['available'], True)
                self.assertGreater(resources['native_processes']['current_process_threads'], 0)
                self.assertGreater(resources['python_threads']['count'], 0)
                self.assertEqual(0, resources['native_processes']['child_processes'])
                self.assertTrue(resources['qt_read_lanes'])
                for lane in resources['qt_read_lanes']:
                    self.assertLessEqual(lane['data_depth'], lane['data_capacity'])
            self.assertEqual([], [
                path.relative_to(profile).as_posix() for path in profile.rglob('*')
                if path.is_file() and path.suffix in ('.tmp', '.part')
            ])

            artifacts = os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
            if artifacts:
                directory = Path(artifacts)
                directory.mkdir(parents=True, exist_ok=True)
                (directory / 'winapp-qt-import-endurance.json').write_text(
                    json.dumps(observed, indent=2), encoding='utf-8',
                )

    def test_qt_pause_survives_restart_until_explicit_resume(self) -> None:
        """Prove the real Qt window keeps the accepted paused FIFO untouched.

        Returns:
            None: The original job resumes only after one deliberate Qt Resume.
        """
        self.qualify_toolkit('qt')

    def test_tk_pause_survives_restart_until_explicit_resume(self) -> None:
        """Prove the real Tk window keeps the accepted paused FIFO untouched.

        Returns:
            None: The original job resumes only after one deliberate Tk Resume.
        """
        self.qualify_toolkit('tk')
