# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/watcher_restart_native_child.py
# Module Type: Native Watcher restart fixture child
# Purpose: Run an original or restarted Watcher lifecycle in a private process.
# Responsibilities:
#   - Reconstruct the owned profile before invoking the requested native shell.
#   - Return exact redacted action, process and journal evidence to the parent.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Run one stage of the native Watcher restart fixture."""

import hashlib
import importlib.util
import json
import os
from pathlib import Path
import sys

from uploader.models import JsonValue
from watcher_restart_fixture import (
    SOURCE_NAMES, RestartScene, capture_before_restart, child_owners, held_restart_faults,
)

# Each stage imports only its own toolkit. The original owner is headless.
if sys.argv[1:2] == ['qt'] and importlib.util.find_spec('PySide6') is not None:
    from watcher_restart_qt_fixture import run_qt_restart
else:
    run_qt_restart = None

if sys.argv[1:2] == ['qt-late'] and importlib.util.find_spec('PySide6') is not None:
    from watcher_restart_qt_fixture import run_qt_late_restart
else:
    run_qt_late_restart = None

if (sys.argv[1:2] in (['tk'], ['tk-exit'], ['tk-late'])
        and importlib.util.find_spec('tkinter') is not None):
    from watcher_restart_tk_fixture import run_tk_restart
else:
    run_tk_restart = None


def stored_candidate_observation(scene: RestartScene) -> bool:
    """Observe the bytes stored before the lost reply without deciding the queue.

    Args:
        scene (RestartScene): Same linked gallery and local original as before exit.
    Returns:
        bool: The real inventory response matched the exact source digest.
    """
    original = Path(scene.config.watched_folder) / SOURCE_NAMES[0]
    source = original.read_bytes()
    digest = hashlib.sha256(source).hexdigest()
    response = scene.target.inventory([{
        'client_id': digest, 'filename': original.name,
        'size': len(source), 'sha256': digest,
    }])
    return response.get('matched') == 1


def main(argv: list[str]) -> int:
    """Run one child with a private profile and write its observed outcome.

    Args:
        argv (list[str]): Stage, profile, issuer, case designation and report path.
    Returns:
        int: Zero after the stage completes and its process evidence is written.
    Raises:
        ValueError: A stage or case is outside the fixture's closed choices.
        RuntimeError: The requested native toolkit is unavailable.
    """
    stage, profile, issuer, case, report_path = argv
    if (stage not in ('capture', 'tk', 'tk-exit', 'tk-late', 'qt', 'qt-late')
            or case not in ('lost', 'retry')):
        raise ValueError('Unknown hosted restart fixture case.')
    if stage in ('qt-late', 'tk-late') and case != 'retry':
        raise ValueError('Late startup recovery requires the unattended retry case.')
    scene = RestartScene.load(Path(profile), issuer, expect_review=case == 'lost')
    with child_owners(scene), held_restart_faults(
        scene, restarted=stage != 'capture',
        damage_retry_projection=stage not in ('qt-late', 'tk-late'),
    ) as faults:
        if stage == 'capture':
            evidence = capture_before_restart(scene)
        else:
            observed = stored_candidate_observation(scene) if scene.expect_review else False
            if stage == 'qt':
                if run_qt_restart is None:
                    raise RuntimeError('Required native Qt restart driver is unavailable.')
                evidence = run_qt_restart(scene)
            elif stage == 'qt-late':
                if run_qt_late_restart is None:
                    raise RuntimeError('Required native Qt late-recovery driver is unavailable.')
                evidence = run_qt_late_restart(scene)
            else:
                if run_tk_restart is None:
                    raise RuntimeError('Required native Tk restart driver is unavailable.')
                evidence = run_tk_restart(
                    scene, tray_exit_while_held=stage == 'tk-exit',
                    late_recovery=stage == 'tk-late',
                )
            evidence['observed_stored_hash'] = observed
    result: dict[str, JsonValue] = {
        **evidence, 'faults': faults, 'process_id': os.getpid(),
    }
    Path(report_path).write_text(json.dumps(result), encoding='utf-8')
    return 0


if __name__ == '__main__':
    raise SystemExit(main(sys.argv[1:]))
