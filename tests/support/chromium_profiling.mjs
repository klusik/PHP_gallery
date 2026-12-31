/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/chromium_profiling.mjs
 * Module Type: Browser Test Support
 * Purpose: Capture one explicitly leased and sanitized Chromium diagnostic artifact.
 * Responsibilities:
 *   - Bound capture duration, retained records and output bytes on the owned CDP transport.
 *   - Project protocol messages onto structural, payload-free profiles.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import path from 'node:path';
import {rename, writeFile} from 'node:fs/promises';

/**
 * Limit selected diagnostic recording before issuing its stop request.
 * Type: integer. Units: milliseconds. Scope: one on-demand capture.
 * Consumers: createChromiumProfile.
 * Rationale: cover a representative startup and initial interaction without unbounded profiling.
 */
const captureWindowMs = 5000;
/**
 * Bound one profiling transition and its artifact publication.
 * Type: integer. Units: milliseconds. Scope: one start or stop-and-publish operation.
 * Consumers: createChromiumProfile.
 * Rationale: keep detailed collection inside the active fixture budget and leave cleanup independent.
 */
const profileOperationMs = 1500;
/**
 * Bound retained diagnostics per selection.
 * Type: integer. Units: bytes. Scope: the single selected JSON artifact.
 * Consumers: createChromiumProfile publication and Chromium trace buffer configuration.
 * Rationale: constrain memory and the retained provider artifact even under heavy page activity.
 */
const artifactLimitBytes = 2 * 1024 * 1024;
/**
 * Limit sanitized stack nodes and trace events before writing metadata.
 * Type: integer. Units: records. Scope: one detailed capture.
 * Consumers: scrubCpuProfile, scrubHeapProfile and Chromium trace collection.
 * Rationale: bound structural records before JSON serialization.
 */
const profileRecordLimit = 4096;
/**
 * Bound sampled CPU time rows independently of stack nodes.
 * Type: integer. Units: samples. Scope: one detailed CPU profile.
 * Consumers: scrubCpuProfile.
 * Rationale: preserve paired sampling intervals within the artifact cap.
 */
const cpuSampleLimit = 24000;
const traceNames = new Set([
    'RunTask', 'FunctionCall', 'EvaluateScript', 'EventDispatch', 'ParseHTML', 'TimerFire',
    'FireAnimationFrame', 'RunMicrotasks', 'Layout', 'UpdateLayoutTree', 'PrePaint', 'Paint',
    'Commit', 'RasterTask', 'CompositeLayers', 'DrawFrame', 'BeginFrame', 'Layerize',
    'MinorGC', 'MajorGC', 'V8.GCScavenger', 'V8.GCIncrementalMarking', 'V8.GCFinalizeMC',
]);

/**
 * Produce a neutral stack position with only numeric CDP source coordinates.
 * @param {{scriptId?:string,lineNumber?:number,columnNumber?:number}} frame Protocol location.
 * @returns {{functionName:string,scriptId:string,lineNumber:number,columnNumber:number,url:string}} Sanitized DevTools call frame.
 */
function scrubFrame(frame = {}) {
    const scriptId = /^\d+$/.test(frame.scriptId ?? '') ? frame.scriptId : '0';
    const lineNumber = Number.isSafeInteger(frame.lineNumber) ? frame.lineNumber : -1;
    return {functionName: 'Script ' + scriptId + ' line ' + (lineNumber + 1), scriptId, lineNumber,
        columnNumber: Number.isSafeInteger(frame.columnNumber) ? frame.columnNumber : -1, url: ''};
}

/**
 * Select the part of the bounded CPU stack tree still reachable from its root.
 * @param {Array<{id:number,children?:number[]}>} nodes Bounded profile nodes in protocol order.
 * @returns {Map<number,object>} Retained nodes keyed by their original identities.
 */
function reachableCpuNodes(nodes) {
    const root = nodes[0];
    const candidates = new Map(nodes.map(node => [node.id, node]));
    const retained = new Map([[root.id, root]]);
    for (const node of retained.values()) {
        for (const child of Array.isArray(node.children) ? node.children : []) {
            if (candidates.has(child) && !retained.has(child)) retained.set(child, candidates.get(child));
        }
    }
    return retained;
}

/**
 * Retain a standards-shaped CPU profile with unchanged timestamps and explicit unattributed intervals.
 * @param {{nodes?:Array<{id:number,callFrame:Record<string,unknown>,hitCount?:number,children?:number[]}>,samples?:number[],timeDeltas?:number[],startTime?:number,endTime?:number}} profile Raw CDP CPU profile.
 * @returns {{data:Record<string,unknown>,truncated:boolean}|null} Usable bounded CPU profile.
 */
export function scrubCpuProfile(profile) {
    if (!Number.isSafeInteger(profile?.nodes?.[0]?.id) || !Array.isArray(profile.nodes)
        || !Number.isFinite(profile.startTime) || !Number.isFinite(profile.endTime) || profile.endTime < profile.startTime) return null;
    const {startTime, endTime, samples: originalSamples = [], timeDeltas: originalDeltas = []} = profile;
    if (!Array.isArray(originalSamples) || !Array.isArray(originalDeltas) || originalSamples.length !== originalDeltas.length) return null;

    const candidates = profile.nodes.slice(0, profileRecordLimit).filter(node => Number.isSafeInteger(node?.id));
    let retained = reachableCpuNodes(candidates);
    const needsPlaceholder = originalSamples.length > cpuSampleLimit || originalSamples.some(id => !retained.has(id));
    let unattributedId = null;
    if (needsPlaceholder) {
        // Reserve capacity for a root child with a distinct ID. Its stack never includes a real function.
        if (retained.size === profileRecordLimit) retained = reachableCpuNodes(candidates.slice(0, -1));
        unattributedId = 1;
        while (retained.has(unattributedId)) unattributedId++;
    }

    // Reserve room for the first omitted timestamp and the original end boundary when the suffix needs folding.
    const prefixLength = needsPlaceholder && originalSamples.length >= cpuSampleLimit
        ? cpuSampleLimit - 2 : originalSamples.length;
    const samples = [];
    const timeDeltas = [];
    const hits = new Map();
    let timestamp = startTime;
    let retainedSamples = 0;
    const rows = Math.min(originalSamples.length, prefixLength + 1);
    for (let index = 0; index < rows; index++) {
        const delta = originalDeltas[index];
        timestamp += delta;
        if (!Number.isFinite(delta) || delta < 0 || timestamp > endTime) return null;
        const id = originalSamples[index];
        const sampled = index < prefixLength && retained.has(id);
        samples.push(sampled ? id : unattributedId);
        timeDeltas.push(delta);
        if (!sampled) continue;
        retainedSamples++;
        hits.set(id, (hits.get(id) ?? 0) + 1);
    }
    const omittedSamples = originalSamples.length - retainedSamples;
    const nodes = Array.from(retained.values(), node => ({id: node.id, callFrame: scrubFrame(node.callFrame),
        hitCount: hits.get(node.id) ?? 0,
        children: Array.isArray(node.children) ? node.children.filter(id => retained.has(id)).slice(0, profileRecordLimit) : []}));
    if (needsPlaceholder) {
        // DevTools holds each stack until the next sample and extrapolates the final interval.
        // A terminal unattributed boundary prevents the extrapolation from charging a real stack.
        samples.push(unattributedId);
        timeDeltas.push(endTime - timestamp);
        nodes[0].children.push(unattributedId);
        nodes.push({id: unattributedId, callFrame: {...scrubFrame(), functionName: '(unattributed samples)'},
            hitCount: omittedSamples, children: []});
    }
    const omittedNodes = profile.nodes.length - retained.size;
    const truncated = omittedNodes > 0 || omittedSamples > 0;
    return {
        data: {startTime, endTime, nodes, samples, timeDeltas, phpGalleryCoverage: {
            truncated, retainedSamples, omittedSamples, omittedNodes, unattributedNodeId: unattributedId,
            limitation: truncated ? 'Omitted stack attribution is unavailable. Viewer totals may include unattributed time.' : null,
        }},
        truncated,
    };
}

/**
 * Flatten sampled heap stack allocations without retaining heap strings or references.
 * @param {{head?:{id:number,selfSize:number,callFrame:Record<string,unknown>,children:Array<{id:number,selfSize:number,callFrame:Record<string,unknown>,children:Record<string,unknown>[]}>}}} profile Raw CDP sampled heap profile.
 * @returns {{data:Record<string,unknown>,truncated:boolean}|null} Bounded allocation tree with byte units.
 */
export function scrubHeapProfile(profile) {
    if (!profile?.head) return null;
    const pending = [[profile.head, null]];
    const allocations = [];
    let truncated = false;
    for (let index = 0; index < pending.length; index++) {
        const [node, parent] = pending[index];
        if (!Number.isSafeInteger(node?.id)) continue;
        allocations.push({id: node.id, parent, location: scrubFrame(node.callFrame), bytes: Number.isFinite(node.selfSize) ? node.selfSize : null});
        const children = Array.isArray(node.children) ? node.children : [];
        const room = profileRecordLimit - pending.length;
        if (children.length > room) truncated = true;
        for (const child of children.slice(0, room)) pending.push([child, node.id]);
    }
    return {data: {schema_version: 1, unit: 'bytes', allocations}, truncated};
}

/**
 * Project an allowlisted Chromium event onto the Perfetto-compatible trace event fields.
 * @param {{name?:string,ph?:string,ts?:number,pid?:number,tid?:number,dur?:number}} event Raw Chromium trace event.
 * @returns {{name:string,cat:string,ph:string,ts:number,pid:number,tid:number,dur?:number}|null} Structural timeline event without arguments.
 */
export function scrubTraceEvent(event) {
    if (!traceNames.has(event?.name) || !['X', 'B', 'E', 'I', 'i'].includes(event.ph)
        || !Number.isFinite(event.ts) || !Number.isSafeInteger(event.pid) || !Number.isSafeInteger(event.tid)) return null;
    const {name, ph, ts, pid, tid} = event;
    return {name, cat: 'chromium', ph, ts, pid, tid,
        ...(ph === 'X' ? {dur: Number.isFinite(event.dur) ? Math.max(0, event.dur) : 0} : {})};
}

/**
 * Control one bounded profile selected before navigation by the canonical audit parent.
 * @param {'trace'|'cpu'|'network'|'heap'|'render'} mode Independently selected diagnostic mode.
 * @param {string} prefix Exact audit artifact path without extension.
 * @param {function():Record<string,unknown>|null} networkRows Snapshot of already sanitized waterfall rows when available.
 * @returns {{start:function(ProfilingSender,number,number,boolean):Promise<void>,finish:function(number=):Promise<void>,observe:function({method:string,params?:Record<string,unknown>}):void,status:function():Record<string,unknown>}} Isolated advisory capture controller.
 */
export function createChromiumProfile(mode, prefix, networkRows) {
    const events = [];
    let traceTruncated = false;
    let traceFinished = false;
    let traceComplete;
    let send;
    let timer;
    let stop;
    let armed = false;
    let overallDeadline;
    let started;
    let stopAt;
    let outcome = {mode, status: 'pending', file: null, truncated: false, elapsed_ms: null, bytes: null};
    const traceMode = mode === 'trace' || mode === 'render';
    const traceWait = new Promise(resolve => { traceComplete = resolve; });
    const bounded = async (operation, deadline) => {
        let handle;
        try {
            return await Promise.race([operation,
                new Promise(resolve => { handle = setTimeout(() => resolve(null), Math.max(0, Math.ceil(deadline - performance.now()))); })]);
        } finally { clearTimeout(handle); }
    };
    const finish = (deadline = overallDeadline) => {
        if (stop) return stop;
        clearTimeout(timer);
        stop = (async () => {
            const cutoff = Math.min(overallDeadline, deadline, performance.now() + profileOperationMs);
            const elapsed = started === undefined ? null : performance.now() - started;
            outcome = {...outcome, status: 'unavailable', elapsed_ms: elapsed};
            if (!armed || !send || !(performance.now() < cutoff)) return;
            let evidence;
            try {
                if (traceMode) {
                    await send('Tracing.end', {}, cutoff, true);
                    if (!traceFinished) await bounded(traceWait, cutoff);
                    if (events.length) evidence = {
                        data: {traceEvents: events, displayTimeUnit: 'ms'}, truncated: traceTruncated || !traceFinished,
                    };
                } else if (mode === 'cpu') {
                    const response = await send('Profiler.stop', {}, cutoff);
                    evidence = scrubCpuProfile(response?.profile);
                } else if (mode === 'heap') {
                    const response = await send('HeapProfiler.stopSampling', {}, cutoff);
                    evidence = scrubHeapProfile(response?.profile);
                } else {
                    const data = networkRows();
                    if (data) evidence = {data, truncated: data.truncated === true};
                }
                if (!evidence || !(performance.now() < cutoff)) return;
                const name = prefix + '.' + ({trace: 'trace.json', render: 'render.trace.json',
                    cpu: 'cpuprofile', heap: 'heapprofile.json', network: 'waterfall.json'})[mode];
                const content = JSON.stringify(evidence.data) + '\n';
                const bytes = Buffer.byteLength(content);
                if (bytes > artifactLimitBytes) { outcome = {...outcome, truncated: true}; return; }
                const stored = await bounded(writeFile(name + '.tmp', content).then(() => rename(name + '.tmp', name)).then(() => true), cutoff);
                if (stored) outcome = {mode, status: 'captured', file: path.basename(name), truncated: evidence.truncated,
                    elapsed_ms: elapsed, bytes};
            } catch { /* Diagnostic failures cannot replace the fixture's result. */ }
        })();
        return stop;
    };
    return {
        start: async (sender, phaseDeadline, deadline, networkAvailable) => {
            send = sender;
            overallDeadline = deadline;
            started = performance.now();
            stopAt = Math.min(started + captureWindowMs, deadline);
            const cutoff = Math.min(phaseDeadline, stopAt, started + profileOperationMs);
            if (!(performance.now() < cutoff)) return;
            timer = setTimeout(() => { void finish(); }, Math.max(0, Math.ceil(stopAt - performance.now())));
            timer.unref();
            try {
                if (traceMode) {
                    armed = true;
                    await send('Tracing.start', {transferMode: 'ReportEvents', traceConfig: {
                        recordMode: 'recordUntilFull', traceBufferSizeInKb: artifactLimitBytes / 1024,
                        enableArgumentFilter: true, includedCategories: mode === 'render'
                            ? ['devtools.timeline', 'disabled-by-default-devtools.timeline', 'v8', 'disabled-by-default-v8.gc']
                            : ['devtools.timeline', 'v8'],
                    }}, cutoff, true);
                } else if (mode === 'cpu') {
                    await send('Profiler.enable', {}, cutoff);
                    armed = true;
                    await send('Profiler.start', {}, cutoff);
                } else if (mode === 'heap') {
                    armed = true;
                    await send('HeapProfiler.startSampling', {}, cutoff);
                } else armed = networkAvailable;
            } catch { /* Keep stop armed for any command possibly accepted before a local deadline. */ }
        },
        finish,
        observe: message => {
            if (!traceMode || !armed || traceFinished) return;
            if (message.method === 'Tracing.tracingComplete') {
                traceFinished = true;
                traceTruncated ||= message.params?.dataLossOccurred === true;
                traceComplete(true);
            }
            if (message.method === 'Tracing.dataCollected' && Array.isArray(message.params?.value)) {
                for (const raw of message.params.value) {
                    const event = scrubTraceEvent(raw);
                    if (!event) continue;
                    if (events.length === profileRecordLimit) { traceTruncated = true; break; }
                    events.push(event);
                }
            }
        },
        status: () => outcome,
    };
}

/**
 * Issue a diagnostic request with an absolute deadline and optional browser scope.
 * @typedef {function(string,Record<string,unknown>,number,boolean=):Promise<Record<string,unknown>>} ProfilingSender
 */
