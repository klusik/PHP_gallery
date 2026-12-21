# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/replay.py
# Module Type: Offline flight phase diagnostics
# Purpose: Replay normalized canonical observations through the live engine.
# Responsibilities: Stream decisions and compare annotated intervals without native access.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import argparse
import json
from collections.abc import Iterable, Iterator
from pathlib import Path
from typing import Any

from ..flight_data import PHASE_VERTICAL_MAX_GAP_SECONDS, _sample
from ..flight_simbrief import DispatchPlan, import_dispatch
from .analysis import finite_value
from .phase import PhaseTracker


def replay(lines: Iterable[str], dispatch: DispatchPlan | None = None) -> Iterator[dict[str, Any]]:
    """Replay a normalized JSON Lines trace using the same engine as live acquisition.

    Args:
        lines (Iterable[str]): JSON envelopes with a recorder sample mapping, optional
            received_at host seconds, session_id, and expected_phase for an interval
            starting at receipt. A gap envelope withdraws provisional evidence.
        dispatch (DispatchPlan | None): Optional OFP for this trace.
    Returns:
        Iterator[dict[str, Any]]: Candidate/committed changes, annotated delays and
            final totals containing relative time, phase labels and supporting diagnostics.
    """
    tracker = PhaseTracker()
    session = None
    last_at = expected_at = None
    expected = None
    wrong_seconds = compared_seconds = 0.0
    false_transitions = missing = discontinuities = 0
    for line in lines:
        if not line.strip():
            continue
        row = json.loads(line)
        if not isinstance(row, dict):
            raise ValueError("Expected a JSON object in each replay row.")
        if row.get("type") == "gap":
            discontinuities += 1
            tracker.suspend()
            last_at = None
            expected_at = None
            continue
        if row.get("type") != "sample":
            continue
        if row.get("session_id") != session:
            session = row.get("session_id")
            tracker = PhaseTracker()
            last_at = expected_at = expected = None
        payload = row.get("sample")
        sample = _sample(payload) if isinstance(payload, dict) else None
        if sample is None:
            missing += 1
            tracker.suspend()
            last_at = expected_at = None
            continue
        now = finite_value(row.get("received_at", sample.session_elapsed_seconds))
        if now is None:
            missing += 1
            tracker.suspend()
            last_at = expected_at = None
            continue
        if last_at is not None and now <= last_at:
            continue
        gap = sample.discontinuity_before or (
            last_at is not None and now - last_at > PHASE_VERTICAL_MAX_GAP_SECONDS
        )
        if gap:
            discontinuities += 1
            expected_at = None
        elif last_at is not None and expected is not None:
            compared_seconds += now - last_at
            if tracker.phase != expected:
                wrong_seconds += now - last_at
        new_expected = row.get("expected_phase")
        if new_expected != expected:
            expected = new_expected
            expected_at = now if expected is not None else None
        previous = tracker.phase
        old_candidate = tracker.candidate
        tracker.update(sample, now, dispatch=dispatch)
        if previous != tracker.phase or old_candidate != tracker.candidate:
            if previous != tracker.phase and expected is not None and tracker.phase != expected:
                false_transitions += 1
            yield {
                "type": "decision", "seconds": now, "previous": previous,
                "phase": tracker.phase, "candidate": tracker.candidate,
                "reason": tracker.reason if tracker.phase != previous else None,
                "motion": tracker.motion, "intent": tracker.intent,
                "trend_mps": tracker.altitude_trend_mps,
                "observed_cruise_altitude_m": tracker.observed_cruise_altitude_m,
                "confidence": tracker.confidence,
            }
        if expected_at is not None and tracker.phase == expected:
            yield {"type": "delay", "phase": expected, "seconds": now - expected_at}
            expected_at = None
        last_at = now
    yield {
        "type": "summary", "false_transitions": false_transitions,
        "compared_seconds": compared_seconds, "wrong_phase_seconds": wrong_seconds,
        "missing_samples": missing, "discontinuities": discontinuities,
    }


def main() -> None:
    """Stream replay decisions from a locally selected trace and optional OFP.

    Returns:
        None: Writes newline-delimited JSON to standard output.
    """
    parser = argparse.ArgumentParser(description=__doc__ or "Replay canonical flight phase evidence.")
    parser.add_argument("trace", type=Path)
    parser.add_argument("--ofp", type=Path)
    args = parser.parse_args()
    dispatch = import_dispatch(args.ofp) if args.ofp is not None else None
    with args.trace.open(encoding="utf-8") as source:
        for record in replay(source, dispatch):
            print(json.dumps(record, allow_nan=False, sort_keys=True))


if __name__ == "__main__":
    main()
