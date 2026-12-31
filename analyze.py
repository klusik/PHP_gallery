#!/usr/bin/env python3
"""Aggregate bounded evidence from the existing PHP Gallery Chromium fixture."""
import json
import math
import statistics
import sys
from collections import Counter
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

root = Path(sys.argv[1])


def read(name):
    return json.loads((root / (name + ".json")).read_text())


def stat(values):
    values = sorted(v for v in values if v is not None)
    if not values:
        return None
    return dict(n=len(values), median=round(statistics.median(values), 2),
                p95=round(values[math.ceil(0.95 * len(values)) - 1], 2),
                max=round(max(values), 2))


def visibility(frame, target, original=False):
    live, inc = frame["live"], frame["incoming"]
    if live and live["id"] == target and live["visible"] and live["opacity"] >= .05:
        if not original or live["full"]:
            return live
    if inc and inc["id"] == target and inc["visible"] and inc["opacity"] >= .05:
        if not original or inc["full"]:
            if not live or live["opacity"] <= .95:
                return inc
    return None


ledger = read("transfers")
media = read("media")
summary = {}
for scenario in media["cases"]:
    name = scenario["case"]
    if not (root / (name + ".json")).exists():
        continue
    data = read(name)
    inputs, epoch = data["inputs"], data["epoch"]
    frames = [frame for frame in data["draws"] if frame["stage"] == "frame"]
    begin = inputs[0]["at"]
    end = next(row["at"] for row in data["draws"] if row["stage"] == "settled")
    frames = [f for f in frames if begin <= f["at"] <= end]
    used = {layer["src"] for frame in frames for layer in (frame["live"], frame["incoming"])
            if layer and layer["full"] and visibility(frame, layer["id"], True)}
    chosen = {row["src"] for row in inputs}
    selection_metrics = []
    flow = []
    if scenario["mode"] == "audit-network":
        group = scenario.get("media", name)
        flow = [row for row in ledger
                if parse_qs(urlsplit(row["source"]).query).get("case") == [group]
                and row["start"] <= epoch + end and (row["end"] or math.inf) >= epoch + begin]
    for i, intent in enumerate(inputs):
        stop = inputs[i+1]["at"] if i+1 < len(inputs) else end
        applicable = [f for f in frames if intent["at"] <= f["at"] < stop]
        seen = next((f for f in applicable if visibility(f, intent["id"])), None)
        full = next((f for f in applicable if visibility(f, intent["id"], True)), None)
        hit = bool(seen and visibility(seen, intent["id"], True))
        ready = hit and any(item.get("status") == "complete" and item["src"] == intent["src"]
                            and item["end"] <= intent["at"] for item in data["edits"])
        t = next((t for t in flow if t["source"] == intent["src"]
                  and (t["end"] or math.inf) >= intent["at"] + epoch), None)
        selection_metrics.append(dict(
            id=intent["id"], at=intent["at"], first=seen["at"]-intent["at"] if seen else None,
            full=full["at"]-intent["at"] if full else None, direct=hit, ready=bool(ready),
            promotion=(full["at"]-seen["at"]) if full and seen and not hit else None,
            preview=(full["at"] if full else stop)-seen["at"] if seen and not hit else None,
            previewCensored=bool(seen and not hit and not full),
            transferWait=max(0, t["start"]-epoch-intent["at"]) if t else None,
            firstByteWait=max(0, t["chunks"][0][0]-epoch-intent["at"]) if t and t["chunks"] else None,
        ))
    unused_bytes = sum(row["bytes"] for row in flow if row["source"] not in used)
    duplicates = Counter(row["source"] for row in flow)
    after_leaving = 0
    outside_neighbors = 0
    interval_first = 0
    for row in flow:
        had_selection = False
        for at, chunk in row["chunks"]:
            id = int(parse_qs(urlsplit(row["source"]).query)["photo"][0])
            past = [i for i in inputs if i["at"] <= at - epoch]
            active = (past[-1]["id"] if past else 1)
            had_selection = had_selection or id == active or any(i["id"] == id for i in past)
            if had_selection and id != active:
                after_leaving += chunk
            if abs(id - active) not in (0, 1, 15):
                outside_neighbors += chunk
            if inputs[0]["at"] <= at - epoch:
                interval_first += chunk
    moments = sorted({row["start"] for row in flow})
    peak_transfer = max((sum(row["start"] <= t < (row["end"] or math.inf) for row in flow)
                         for t in moments), default=0)
    full_decodes = [item for item in data["edits"] if item.get("status") == "complete"
                    and "/hdr.jpg?" in item["src"] and item["end"] >= begin]
    considered_timing = [item for item in data["timing"] if "/hdr.jpg?" in item["src"] and item["end"] >= begin]
    result = dict(
        inputs=selection_metrics,
        interval=stat([b["at"] - a["at"] for a, b in zip(inputs, inputs[1:])]),
        observed=sum(i["first"] is not None for i in selection_metrics),
        first=stat([i["first"] for i in selection_metrics]),
        full=stat([i["full"] for i in selection_metrics]),
        direct=sum(i["direct"] for i in selection_metrics),
        directReady=sum(i["ready"] for i in selection_metrics),
        promotion=stat([i["promotion"] for i in selection_metrics]),
        preview=stat([i["preview"] for i in selection_metrics]),
        previewCensored=sum(i["previewCensored"] for i in selection_metrics),
        fgStart=stat([i["transferWait"] for i in selection_metrics]),
        fgByte=stat([i["firstByteWait"] for i in selection_metrics]),
        stopToFull=selection_metrics[-1]["full"],
        started=len(flow), completed=sum(row["aborted"] is False for row in flow),
        aborted=sum(row["aborted"] is True for row in flow),
        bytes=sum(row["bytes"] for row in flow), bytesDuring=interval_first,
        afterLeaving=after_leaving, outsideWindow=outside_neighbors,
        unusedBytes=unused_bytes,
        unusedSelectedBytes=sum(row["bytes"] for row in flow if row["source"] in chosen-used),
        speculativeBytes=sum(row["bytes"] for row in flow if row["source"] not in chosen),
        abortedBytes=sum(row["bytes"] for row in flow if row["aborted"]),
        duplicates=sum(n-1 for n in duplicates.values()),
        nearCompleteAborts=[row["bytes"] for row in flow if row["aborted"] and row["bytes"] >= .8*media["networkBytes"]],
        peakTransfers=peak_transfer,
        fullDecodes=len(full_decodes), fullDecodeTime=stat([d["end"]-d["start"] for d in full_decodes]),
        unusedDecodes=sum(item["src"] not in used for item in full_decodes),
        unusedSelectedDecodes=sum(item["src"] in chosen-used for item in full_decodes),
        httpHits=sum(item["bytes"] == 0 and item["body"] > 0 for item in considered_timing),
        frame=stat([b["at"]-a["at"] for a, b in zip(frames, frames[1:])]),
        longTasks=stat([d for t,d in data["tasks"] if begin <= t <= end]),
        peakBudget=data["beforeClose"]["peak_estimated_retained_bytes"],
        budget=data["beforeClose"]["decoded_budget_bytes"],
        cacheHits=data["beforeClose"]["cache_hits"], misses=data["beforeClose"]["cache_misses"],
        shared=data["beforeClose"]["shared_pending_flights"],
        cachePeak=max(r["decoded_image_cache_size"] for r in data["resources"]),
        encodedPeak=max(r["preloaded_encoded_bytes"] for r in data["resources"]),
        presentationPeak=max(r["presentation_surfaces"] for r in data["resources"]),
        heapPeak=max((r["js_heap"] or {}).get("used_js_heap_size", 0) for r in data["resources"]),
        close={k: data["afterClose"][k] for k in ("active_preloads", "fetch_transfers",
            "decoded_image_cache_size", "presentation_surfaces", "detached_image_loads", "tracked_loads")},
    )
    if scenario["mode"] == "audit-visual":
        interrupt = inputs[1]["at"]
        result["timeline"] = [
            [round(row["at"]-interrupt, 1), row["stage"],
             row["live"] and [row["live"]["id"], round(row["live"]["opacity"], 3), row["live"]["full"]],
             row["incoming"] and [row["incoming"]["id"], round(row["incoming"]["opacity"], 3), row["incoming"]["full"]],
             row["committed"]]
            for row in data["draws"] if -55 <= row["at"]-interrupt <= 85 or row["stage"] != "frame"
        ]
    summary[name] = result
print(json.dumps(summary, indent=2))
