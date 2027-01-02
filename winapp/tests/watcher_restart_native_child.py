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
    RESTART_DIAGNOSTICS_ENV, SOURCE_NAMES, RestartDiagnostics, RestartScene,
    capture_before_restart, child_owners, held_restart_faults, restart_error,
)

_checkpoint = None
if (__name__ == '__main__' and os.environ.get(RESTART_DIAGNOSTICS_ENV) == '1'
        and len(sys.argv) == 6 and sys.argv[1] in ('capture', 'qt-late')):
    _checkpoint = RestartDiagnostics(Path(sys.argv[-1]).with_suffix('.checkpoint.json'), sys.argv[1])
    _checkpoint.mark('child_bootstrapped', 'qt_imports' if sys.argv[1] == 'qt-late' else 'profile_loaded')
    _checkpoint.save()

# Each native Qt stage imports Qt only in its child process.
if sys.argv[1:2] == ['qt'] and importlib.util.find_spec('PySide6') is not None:
    from watcher_restart_qt_fixture import run_qt_restart
else:
    run_qt_restart = None

try:
    if sys.argv[1:2] == ['qt-late'] and importlib.util.find_spec('PySide6') is not None:
        from watcher_restart_qt_fixture import run_qt_late_restart
    else:
        run_qt_late_restart = None
except Exception as failure:
    if _checkpoint is not None:
        _checkpoint.failure = restart_error(failure)
        _checkpoint.save()
    raise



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
    if (stage not in ('capture', 'qt', 'qt-late')
            or case not in ('lost', 'retry')):
        raise ValueError('Unknown hosted restart fixture case.')
    if stage in ('qt-late',) and case != 'retry':
        raise ValueError('Late startup recovery requires the unattended retry case.')
    diagnostics = _checkpoint
    if diagnostics is not None:
        diagnostics.mark('child_imports_finished', 'profile_loaded')
        diagnostics.save()
    try:
        scene = RestartScene.load(Path(profile), issuer, expect_review=case == 'lost')
        if diagnostics is not None:
            diagnostics.mark('profile_loaded', 'capture_report' if stage == 'capture' else 'qt_readiness')
            diagnostics.save()
        with child_owners(scene), held_restart_faults(
            scene, restarted=stage != 'capture',
            damage_retry_projection=stage not in ('qt-late',),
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
                    evidence = run_qt_late_restart(scene, diagnostics=diagnostics)
                else:
                    if run_qt_restart is None:
                        raise RuntimeError('Required native Qt restart driver is unavailable.')
                    evidence = run_qt_restart(scene)
                evidence['observed_stored_hash'] = observed
        result: dict[str, JsonValue] = {
            **evidence, 'faults': faults, 'process_id': os.getpid(),
        }
        Path(report_path).write_text(json.dumps(result), encoding='utf-8')
        if diagnostics is not None:
            diagnostics.mark('child_report_written', 'process_exit')
            diagnostics.save()
    except Exception as failure:
        if diagnostics is not None:
            diagnostics.failure = restart_error(failure)
            diagnostics.save()
        raise
    return 0


if __name__ == '__main__':
    raise SystemExit(main(sys.argv[1:]))
