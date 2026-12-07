# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watch_queue_capacity.py
# Module Type: Hosted Performance Diagnostic
# Purpose: Measure Watcher journal and directory scan scaling.
# Responsibilities:
#   - Exercise verified journal loading, publication, reconciliation and discovery.
#   - Measure queue consumer wait during an Event-held durable publication.
#   - Report journal bytes and process memory without network requests.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Measure bounded Watcher journal and discovery costs on hosted runners."""

import base64
import json
import os
import sys
import tempfile
import time
import tracemalloc
import unittest
import uuid
from dataclasses import asdict
from pathlib import Path
from threading import Event, Thread
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.process_memory import current_process_ram_bytes
from uploader.discovery import discover_watch_sources_partial
from uploader.models import JsonValue
from uploader.watcher import queue as watcher_queue
from uploader.watcher.queue import WatchQueueItem, WatchQueueStore, WatchSource

# Purpose: Probe journal and directory sizes through the current cap.
# Type: tuple[int, ...]. Units: generations. Scope: opt-in hosted capacity run.
# Consumers: WatchQueueCapacityTests.test_journal_capacity_scaling.
# Rationale: Sample 1k/5k/10k and near the unchanged 20k journal limit.
CAPACITY_BENCHMARK_GENERATIONS = (1000, 5000, 10000, 19900)
# Purpose: Provide real small supported images for metadata discovery.
# Type: bytes. Units: PNG payload bytes. Scope: synthetic scan fixture files.
# Consumers: _prepare_discovery_fixture. Rationale: Discovery observes valid,
#   nonempty PNG files without decoding image data or accessing the network.
CAPACITY_DISCOVERY_FIXTURE_PNG: bytes = base64.b64decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AA'
    'AAMBAQDJ/pLvAAAAAElFTkSuQmCC',
    validate=True,
)
# Purpose: Bound Event-coordinated benchmark workers without retry polling.
# Type: float. Units: seconds. Scope: one isolated journal probe.
# Consumers: capacity probe thread waits and joins. Rationale: Thirty seconds
# bounds a stuck synthetic fsync without imposing a performance threshold.
CAPACITY_BENCHMARK_WAIT_SECONDS = 30.0


class WatchQueueCapacityTests(unittest.TestCase):
    """Measure journal owner operations across bounded synthetic workloads."""

    @unittest.skipUnless(
        os.environ.get('PHP_GALLERY_WATCH_CAPACITY_BENCHMARK') == '1',
        'The hosted Watcher capacity benchmark was not selected.',
    )
    def test_journal_capacity_scaling(self) -> None:
        """Report journal and actual discovery costs at each representative size.

        Returns:
            None: Emits JSON measurements; each probe names its actual operation.
        """
        results: list[dict[str, int | float | str | bool | None]] = []
        tracemalloc.start()
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'sources'
            folder.mkdir()
            for count in CAPACITY_BENCHMARK_GENERATIONS:
                discovery_folder = root / 'discovery' / str(count)
                fixture_creation_seconds = _prepare_discovery_fixture(
                    discovery_folder, count,
                )
                started = time.perf_counter()
                discovery_result = discover_watch_sources_partial(
                    discovery_folder, {'.png'}, recursive=False,
                )
                discovery_seconds = time.perf_counter() - started
                self.assertTrue(discovery_result.complete)
                discovery_observed = len(discovery_result.sources)
                self.assertEqual(count, discovery_observed)
                discovery_complete = discovery_result.complete
                del discovery_result

                journal_path = root / str(count) / 'watch-drain.json'
                store = WatchQueueStore(journal_path, 'a' * 64, folder, False)
                store.initialize([])
                row = dict(store.data)
                items = []
                for sequence in range(1, count + 1):
                    source_path = str(folder / f'{sequence:05}.png')
                    source = WatchSource(
                        source_path, f'{sequence:064x}', 2048,
                        float(sequence), float(sequence), float(sequence),
                        'first_seen',
                    )
                    item = WatchQueueItem(uuid.uuid4().hex, sequence, source)
                    items.append(asdict(item))
                row.update(
                    items=items,
                    pending=[item['source']['path'] for item in items],
                    next_sequence=count + 1,
                )
                store._publish(row)
                journal_bytes = journal_path.stat().st_size
                tracemalloc.reset_peak()

                started = time.perf_counter()
                restored = WatchQueueStore(journal_path, 'a' * 64, folder, False)
                restored.restore()
                load_seconds = time.perf_counter() - started

                started = time.perf_counter()
                restored._publish(dict(restored.data))
                publish_seconds = time.perf_counter() - started

                extra = WatchSource(
                    str(folder / f'{count + 1:05}.png'),
                    f'{count + 1:064x}', 2048, float(count + 1),
                    float(count + 1), float(count + 1), 'first_seen',
                )
                started = time.perf_counter()
                restored.reconcile([extra])
                reconcile_seconds = time.perf_counter() - started

                started = time.perf_counter()
                head = restored.head()
                consumer_idle_seconds = time.perf_counter() - started
                lock_source = WatchSource(
                    str(folder / f'{count + 2:05}.png'), f'{count + 2:064x}', 2048,
                    float(count + 2), float(count + 2), float(count + 2), 'first_seen',
                )
                lock_result = _measure_consumer_during_publication(restored, lock_source)
                committed = restored.committed_snapshot()
                peak_bytes = tracemalloc.get_traced_memory()[1]
                self.assertEqual(count + 3, len(committed['items']))
                results.append({
                    'generations': count,
                    'source_directory_files': count,
                    'source_directory_fixture_creation_seconds': (
                        fixture_creation_seconds
                    ),
                    'source_directory_discovery_seconds': discovery_seconds,
                    'source_directory_observed_generations': discovery_observed,
                    'source_directory_discovery_complete': discovery_complete,
                    'source_directory_discovery_scope': (
                        'real PNG metadata discovery; no image decode or network'
                    ),
                    'journal_bytes_before_reconciliation': journal_bytes,
                    'verified_restore_seconds': load_seconds,
                    'durable_same_state_publish_readback_seconds': publish_seconds,
                    'reconcile_one_generation_seconds': reconcile_seconds,
                    'consumer_idle_head_selection_seconds': consumer_idle_seconds,
                    'consumer_head_wait_during_held_publish_seconds': lock_result,
                    'python_tracemalloc_peak_bytes': peak_bytes,
                    'python_tracemalloc_scope': (
                        'combined journal and directory discovery benchmark'
                    ),
                    'head_sequence': head.sequence if head is not None else 0,
                    'snapshot_items': len(committed['items']),
                    'process_resident_ram_bytes': current_process_ram_bytes(),
                })
        tracemalloc.stop()
        print('WATCH_QUEUE_CAPACITY_BENCHMARK=' + json.dumps(results, sort_keys=True))
        self.assertEqual(list(CAPACITY_BENCHMARK_GENERATIONS), [
            int(result['generations']) for result in results
        ])


def _prepare_discovery_fixture(folder: Path, count: int) -> float:
    """Create supported image files outside the measured discovery interval.

    Args:
        folder (Path): Isolated root passed to the production discovery owner.
        count (int): Number of synthetic image files to create.
    Returns:
        float: Fixture creation duration in seconds, separately from scanning.
    Raises:
        OSError: A synthetic source file cannot be created safely.
    """
    folder.mkdir(parents=True, exist_ok=True)
    started = time.perf_counter()
    for sequence in range(count):
        (folder / f'{sequence}.png').write_bytes(CAPACITY_DISCOVERY_FIXTURE_PNG)
    return time.perf_counter() - started


def _measure_consumer_during_publication(
    store: WatchQueueStore, source: WatchSource,
) -> float:
    """Measure a consumer head lookup while reconciliation owns the queue lock.

    Args:
        store (WatchQueueStore): Restored queue at the selected scale.
        source (WatchSource): One exact additional observation for reconciliation.
    Returns:
        float: Consumer lookup latency including the held publication interval.
    """
    entered, release, finished, consumer_started = Event(), Event(), Event(), Event()
    consumer_done = Event()
    elapsed: list[float] = []
    failures: list[BaseException] = []
    real_publish = watcher_queue.atomic_write_json

    def held_publish(
        path: Path, payload: dict[str, JsonValue], *, require_sync: bool = False,
    ) -> None:
        """Hold the real atomic write at its call boundary until released.

        Args:
            path (Path): Owned journal destination.
            payload (dict[str, JsonValue]): Complete queue JSON document.
            require_sync (bool): Whether file fsync is required.
        Returns:
            None: Continues to the real durable publisher after synchronization.
        """
        entered.set()
        if not release.wait(CAPACITY_BENCHMARK_WAIT_SECONDS):
            raise TimeoutError('Held publication release was not signalled.')
        real_publish(path, payload, require_sync=require_sync)

    def reconcile() -> None:
        """Publish one new generation while the consumer probe waits.

        Returns:
            None: Signals reconciliation outcome after its durable attempt.
        """
        try:
            store.reconcile([source])
        except BaseException as error:
            failures.append(error)
            entered.set()
        finally:
            finished.set()

    def consume() -> None:
        """Record queue-head lookup time after the producer owns the lock.

        Returns:
            None: Stores the measured head lookup duration for its caller.
        """
        started = time.perf_counter()
        consumer_started.set()
        store.head()
        elapsed.append(time.perf_counter() - started)
        consumer_done.set()

    with mock.patch.object(watcher_queue, 'atomic_write_json', side_effect=held_publish):
        producer = Thread(target=reconcile, daemon=True)
        producer.start()
        if not entered.wait(CAPACITY_BENCHMARK_WAIT_SECONDS):
            release.set()
            raise TimeoutError('Reconciliation did not enter durable publication.')
        consumer = Thread(target=consume, daemon=True)
        consumer.start()
        if not consumer_started.wait(CAPACITY_BENCHMARK_WAIT_SECONDS):
            release.set()
            raise TimeoutError('Consumer probe did not start.')
        release.set()
        producer.join(CAPACITY_BENCHMARK_WAIT_SECONDS)
        consumer.join(CAPACITY_BENCHMARK_WAIT_SECONDS)
    if (producer.is_alive() or not finished.is_set()
            or consumer.is_alive() or not consumer_done.is_set()):
        raise TimeoutError('Capacity consumer probe did not finish.')
    if failures:
        raise failures[0]
    return elapsed[0]
