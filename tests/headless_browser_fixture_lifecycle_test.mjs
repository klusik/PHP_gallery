/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/headless_browser_fixture_lifecycle_test.mjs
 * Module Type: Regression Test
 * Purpose: Fault-inject the owned Chromium pipe, fixture phases and process-tree cleanup.
 * Responsibilities:
 *   - Exercise phase ownership, request framing, terminal outcomes and exact process settlement.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {once} from 'node:events';
import {spawn} from 'node:child_process';
import {PassThrough} from 'node:stream';
import {chmod, mkdir, mkdtemp, readFile, rm, stat, writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {
    captureOwnedProcessTree, closeOwnedBrowser, terminateOwnedProcessTree,
    browserFailureCategory, openDevToolsPipe, runHeadlessBrowserFixture,
} from './support/headless_browser_fixture.mjs';

import {
    chromiumProfileSelection, claimChromiumProfile, createChromiumPerformance, summarizeChromiumMetrics, trackChromiumNetwork,
} from './support/chromium_performance.mjs';
import {createChromiumProfile, scrubCpuProfile, scrubHeapProfile, scrubTraceEvent} from './support/chromium_profiling.mjs';

/**
 * Bound acquisition of the injected child PID record.
 * Type: integer. Units: milliseconds. Scope: one process-tree fault fixture.
 * Consumers: waitForChildPid().
 * Rationale: fail promptly if the test-owned child cannot create its lifecycle evidence.
 */
const CHILD_READY_TIMEOUT_MS = 5000;
/**
 * Bound observation after forced process-tree termination.
 * Type: integer. Units: milliseconds. Scope: one injected descendant PID.
 * Consumers: assertProcessSettled().
 * Rationale: account for platform process-table refresh after the shared owner has signaled its exact process tree.
 */
const PROCESS_SETTLEMENT_TIMEOUT_MS = 5000;
/**
 * Pace process-state observations during deterministic fixture setup and teardown.
 * Type: integer. Units: milliseconds. Scope: one process identity poll.
 * Consumers: waitForChildPid() and assertProcessSettled().
 * Rationale: keep checks event-independent without busy-spinning.
 */
const PROCESS_POLL_MS = 25;

/**
 * Allow a synthetic renderer to finish after the browser root exits.
 * Type: integer. Units: milliseconds. Scope: one test-owned renderer process.
 * Consumers: startDrainingProcessTree().
 * Rationale: outlast the first process-table observation while staying within the existing graceful budget.
 */
const RENDERER_DRAIN_MS = 150;

/**
 * Bound slow fault injections and leave room for their actual process teardown.
 * Type: integer. Units: milliseconds. Scope: one injected startup or result wait.
 * Consumers: runHeadlessBrowserFixture() startup and terminal-marker deadlines.
 * Rationale: exercise the legitimate minimum fixture budget without a long audit child.
 */
const FAULT_DEADLINE_MS = 1000;
/**
 * Delay a successful target response past the original startup window.
 * Type: integer. Units: milliseconds. Scope: one fake browser Target.getTargets reply.
 * Consumers: the delayed readiness fault mode.
 * Rationale: a responsive pipe must retain a separate bounded target readiness window.
 */
const LATE_TARGET_MS = 1100;
/**
 * Bound the complete slowest fault including verified process escalation.
 * Type: integer. Units: milliseconds. Scope: each owned synthetic Chromium lifecycle.
 * Consumers: runFault() time assertion.
 * Rationale: allow the established cleanup reserve and startup observation, within the registered 30-second test.
 */
const MAXIMUM_FAULT_MS = 14000;
const repositoryCache = fileURLToPath(new URL('../cache/', import.meta.url));
await mkdir(repositoryCache, {recursive: true});
const temporaryRoot = await mkdtemp(path.join(tmpdir(), 'php-gallery-browser-owner-'));
const childPidFile = path.join(temporaryRoot, 'child.pid');
const childReadyFile = path.join(temporaryRoot, 'child.ready');

/**
 * Wait until the test-owned parent publishes its exact descendant PID.
 * @returns {Promise<number>} Child PID written by the fixture parent.
 */
async function waitForChildPid() {
    const deadline = performance.now() + CHILD_READY_TIMEOUT_MS;
    while (performance.now() < deadline) {
        const value = await readFile(childPidFile, 'utf8').catch(() => '');
        if (/^[1-9][0-9]*$/.test(value)) return Number(value);
        await new Promise(resolve => setTimeout(resolve, PROCESS_POLL_MS));
    }
    throw new Error('Owned child did not publish its PID before the readiness deadline.');
}

/**
 * Wait until the supplied PID exits or becomes a settled Linux zombie awaiting its unrelated reaper.
 * @param {number} pid Process identity created as the test-owned descendant.
 * @returns {Promise<void>} Resolves when the process no longer executes.
 */
async function assertProcessSettled(pid) {
    const deadline = performance.now() + PROCESS_SETTLEMENT_TIMEOUT_MS;
    while (performance.now() < deadline) {
        try {
            if (process.platform === 'linux') {
                const stat = await readFile('/proc/' + pid + '/stat', 'utf8');
                if (stat.slice(stat.lastIndexOf(')') + 2).trim().split(/\s+/)[0] === 'Z') return;
            } else process.kill(pid, 0);
        } catch (error) {
            if (error?.code === 'ENOENT' || error?.code === 'ESRCH') return;
            throw error;
        }
        await new Promise(resolve => setTimeout(resolve, PROCESS_POLL_MS));
    }
    throw new Error('Owned child process remained live after bounded termination.');
}

/**
 * Spawn a private process tree that ignores normal termination.
 * @param {boolean} [withDescendant=true] Include a real child for Linux descendant ownership coverage.
 * @returns {Promise<{parent:import('node:child_process').ChildProcess,exit:Promise<unknown>,childPid:number}>} Exact owned tree and exit observation.
 */
async function startIgnoringProcessTree(withDescendant = true) {
    await rm(childPidFile, {force: true});
    await rm(childReadyFile, {force: true});
    const parentSource = withDescendant
        ? `const {spawn}=require('node:child_process');const fs=require('node:fs');process.on('SIGTERM',()=>{});const childSource=${JSON.stringify(
            `const fs=require('node:fs');process.on('SIGTERM',()=>{});fs.writeFileSync(${JSON.stringify(childReadyFile)},'ready');setInterval(()=>{},1000);`,
        )};const child=spawn(process.execPath,['-e',childSource],{stdio:'ignore'});const check=setInterval(()=>{if(fs.existsSync(${JSON.stringify(childReadyFile)})){clearInterval(check);fs.writeFileSync(${JSON.stringify(childPidFile)},String(child.pid));}},${PROCESS_POLL_MS});setInterval(()=>{},1000);`
        : `const fs=require('node:fs');process.on('SIGTERM',()=>{});fs.writeFileSync(${JSON.stringify(childPidFile)},String(process.pid));setInterval(()=>{},1000);`;
    const parent = spawn(process.execPath, ['-e', parentSource], {stdio: 'ignore', windowsHide: true});
    const exit = once(parent, 'exit').then(([code, signal]) => ({code, signal}));
    exit.catch(() => {});
    const childPid = await waitForChildPid();
    return {parent, exit, childPid};
}

/**
 * Spawn a private browser surrogate whose renderer drains after the root exits.
 * @returns {Promise<{parent:import('node:child_process').ChildProcess,exit:Promise<number|null>,childPid:number}>} Direct child, exact exit observation and renderer PID.
 */
async function startDrainingProcessTree() {
    await rm(childPidFile, {force: true});
    await rm(childReadyFile, {force: true});
    const releaseFile = path.join(temporaryRoot, 'renderer-release');
    const childSource = [
        "const fs = require('node:fs');",
        `fs.writeFileSync(${JSON.stringify(childReadyFile)}, 'ready');`,
        `const timer = setInterval(() => {`,
        `    if (!fs.existsSync(${JSON.stringify(releaseFile)})) return;`,
        "    clearInterval(timer);",
        `    setTimeout(() => process.exit(0), ${RENDERER_DRAIN_MS});`,
        `}, ${PROCESS_POLL_MS});`,
    ].join('\n');
    const parentSource = [
        "const {spawn} = require('node:child_process');",
        "const fs = require('node:fs');",
        `const child = spawn(process.execPath, ['-e', ${JSON.stringify(childSource)}], {stdio: ['ignore', 'ignore', 2]});`,
        `const timer = setInterval(() => {`,
        `    if (!fs.existsSync(${JSON.stringify(childReadyFile)})) return;`,
        "    clearInterval(timer);",
        `    fs.writeFileSync(${JSON.stringify(childPidFile)}, String(child.pid));`,
        `}, ${PROCESS_POLL_MS});`,
        "process.stdin.once('data', () => {",
        `    fs.writeFileSync(${JSON.stringify(releaseFile)}, 'release');`,
        "    process.exit(0);",
        "});",
    ].join('\n');
    const parent = spawn(process.execPath, ['-e', parentSource], {stdio: ['pipe', 'ignore', 'pipe']});
    const exit = once(parent, 'exit').then(([code]) => code);
    exit.catch(() => {});
    return {parent, exit, childPid: await waitForChildPid()};
}

/**
 * Verify numeric evidence, private selection and sanitized artifacts for each independent mode.
 * @returns {Promise<void>} Resolves after checking advisory data and bounded result publication.
 */
async function assertPerformanceEvidence() {
    const metrics = summarizeChromiumMetrics(
        {metrics: [{name: 'ScriptDuration', value: 2}, {name: 'LayoutCount', value: 7}, {name: 'JSHeapUsedSize', value: 8}]},
        {metrics: [{name: 'ScriptDuration', value: 5}, {name: 'LayoutCount', value: 1}, {name: 'JSHeapUsedSize', value: 9}]},
        'threadTicks', true,
    );
    assert.deepEqual(metrics.cumulative.ScriptDuration, {unit: 'seconds', baseline: 2, final: 5, delta: 3});
    assert.equal(metrics.cumulative.LayoutCount.delta, null);
    assert.deepEqual(metrics.gauges.JSHeapUsedSize, {unit: 'bytes', baseline: 8, final: 9});
    assert.equal(metrics.cumulative.TaskDuration.final, null);
    const reloaded = summarizeChromiumMetrics({metrics: [{name: 'LayoutCount', value: 1}]},
        {metrics: [{name: 'LayoutCount', value: 8}]}, 'threadTicks', false);
    assert.equal(reloaded.cumulative.LayoutCount.delta, null);
    assert.equal(reloaded.delta_scope, 'unverified');
    const collector = createChromiumPerformance('boundary-fixture-', 'http://127.0.0.1:8080', path.join(temporaryRoot, 'boundary'));
    let generation = 1;
    const samplingDeadline = performance.now() + CHILD_READY_TIMEOUT_MS;
    collector.sendStart(async () => ({}), samplingDeadline, samplingDeadline);
    let resolveBaseline;
    collector.baseline(() => new Promise(resolve => { resolveBaseline = resolve; }), samplingDeadline, () => generation);
    generation++;
    resolveBaseline({metrics: [{name: 'LayoutCount', value: 1}]});
    await new Promise(resolve => setImmediate(resolve));
    await collector.finish(async () => ({metrics: [{name: 'LayoutCount', value: 8}]}), samplingDeadline, () => generation);
    const boundary = collector.snapshot(0).metrics;
    assert.equal(boundary.cumulative.LayoutCount.baseline, 1);
    assert.equal(boundary.cumulative.LayoutCount.final, 8);
    assert.equal(boundary.cumulative.LayoutCount.delta, null,
        'A navigation callback ahead of the asynchronously delivered sample invalidates counter continuity.');

    const network = trackChromiumNetwork(true, 'http://127.0.0.1:8080');
    const requestId = 'synthetic-request-id';
    const privateText = 'SYNTHETIC_SESSION_SECRET';
    const privateUrl = 'http://127.0.0.1:8080/private?token=' + privateText;
    network.observe('Network.requestWillBeSent', {requestId, timestamp: 1, type: 'Document',
        request: {url: privateUrl, headers: {Cookie: privateText}, postData: privateText}});
    network.observe('Network.requestWillBeSent', {requestId, timestamp: 2, type: 'Image',
        request: {url: privateUrl}, redirectResponse: {encodedDataLength: 24, status: 302}});
    network.observe('Network.responseReceived', {requestId, response: {status: 200, fromDiskCache: true, headers: {Cookie: privateText}}});
    network.observe('Network.loadingFinished', {requestId, encodedDataLength: 100, timestamp: 3});
    assert.deepEqual(network.snapshot(), {requests: 2, finished: 1, failed: 0, redirects: 1,
        encoded_bytes: 124, cache_hits: 1, disk_cache_hits: 1, service_worker_responses: 0, untracked: 0, open: 0});
    assert.equal(network.rows().requests[1].duration_ms, 1000);
    assert.doesNotMatch(JSON.stringify(network.rows()), /SYNTHETIC_SESSION_SECRET|synthetic-request-id|\/private/);
    // Exercise both bounds with one more request batch than the ordinary table can retain.
    const limitProbe = 1100;
    for (let index = 0; index < limitProbe; index++) network.observe('Network.requestWillBeSent', {requestId: String(index)});
    for (let index = 0; index < limitProbe; index++) network.observe('Network.loadingFailed', {requestId: String(index)});
    assert.ok(network.snapshot().untracked > 0);
    assert.equal(network.rows().truncated, true);
    assert.ok(network.rows().requests.length < limitProbe);

    const sha = 'a'.repeat(40);
    const nonce = 'b'.repeat(32);
    const fixture = 'lightbox_map_browser_test.mjs';
    const scenario = 'lightbox-map-navigation';
    const lease = {mode: 'trace', fixture, scenario, audit_parent_pid: process.ppid, candidate_sha: sha, nonce};
    const identity = {fixture, scenario, parentPid: process.ppid, checkout: sha, nonce, admittedParent: true};
    assert.equal(chromiumProfileSelection(null, identity), null);
    assert.equal(chromiumProfileSelection(lease, {...identity, admittedParent: false}), null);
    assert.equal(chromiumProfileSelection(lease, {...identity, parentPid: process.pid}), null);
    assert.equal(chromiumProfileSelection(lease, {...identity, scenario: 'other'}), null);
    assert.equal(chromiumProfileSelection(lease, {...identity, checkout: 'c'.repeat(40)}), null);
    assert.equal(chromiumProfileSelection({...lease, mode: 'all'}, identity), null);
    assert.deepEqual(chromiumProfileSelection(lease, identity), {mode: 'trace', candidate_sha: sha});
    const leaseFile = path.join(repositoryCache, 'chromium-profile-lease-' + process.pid);
    const oldLease = process.env.PHP_GALLERY_CHROMIUM_PROFILE_LEASE;
    const oldNonce = process.env.PHP_GALLERY_CHROMIUM_PROFILE_NONCE;
    try {
        await writeFile(leaseFile, JSON.stringify(lease), {flag: 'wx', mode: 0o600});
        process.env.PHP_GALLERY_CHROMIUM_PROFILE_LEASE = leaseFile;
        process.env.PHP_GALLERY_CHROMIUM_PROFILE_NONCE = nonce;
        assert.equal(await claimChromiumProfile(fixture, scenario, Promise.resolve(sha)), null,
            'An inherited fixture-matching file cannot authorize a direct or routine audit entry point.');
        assert.ok((await stat(leaseFile)).isFile());
    } finally {
        if (oldLease === undefined) delete process.env.PHP_GALLERY_CHROMIUM_PROFILE_LEASE;
        else process.env.PHP_GALLERY_CHROMIUM_PROFILE_LEASE = oldLease;
        if (oldNonce === undefined) delete process.env.PHP_GALLERY_CHROMIUM_PROFILE_NONCE;
        else process.env.PHP_GALLERY_CHROMIUM_PROFILE_NONCE = oldNonce;
        await rm(leaseFile, {force: true});
    }

    const frame = {scriptId: '4', url: privateUrl, functionName: privateText, lineNumber: 8};
    const cpu = {startTime: 100, endTime: 200, nodes: [{id: 1, callFrame: frame}], samples: [1], timeDeltas: [100]};
    const heap = {head: {id: 1, selfSize: 64, callFrame: frame, children: []}};
    const event = {name: 'Layout', ph: 'X', ts: 1, dur: 2, pid: 3, tid: 4, args: {url: privateUrl}};
    assert.doesNotMatch(JSON.stringify([scrubCpuProfile(cpu), scrubHeapProfile(heap), scrubTraceEvent(event)]), /SYNTHETIC_SESSION_SECRET|\/private/);
    assert.equal(scrubTraceEvent({...event, name: privateText}), null);

    const modeMethods = {
        trace: ['Tracing.start', 'Tracing.end'], render: ['Tracing.start', 'Tracing.end'],
        cpu: ['Profiler.enable', 'Profiler.start', 'Profiler.stop'], heap: ['HeapProfiler.startSampling', 'HeapProfiler.stopSampling'],
        network: [],
    };
    for (const [mode, methods] of Object.entries(modeMethods)) {
        const actual = [];
        const profiler = createChromiumProfile(mode, path.join(temporaryRoot, 'profile-' + mode), network.rows);
        const deadline = performance.now() + CHILD_READY_TIMEOUT_MS;
        await profiler.start(async method => {
            actual.push(method);
            if (method === 'Tracing.end') {
                profiler.observe({method: 'Tracing.dataCollected', params: {value: [event]}});
                profiler.observe({method: 'Tracing.tracingComplete', params: {}});
            }
            if (method === 'Profiler.stop') return {profile: {...cpu, samples: [2]}};
            if (method === 'HeapProfiler.stopSampling') return {profile: heap};
            return {};
        }, deadline, deadline, true);
        await profiler.finish(deadline);
        assert.deepEqual(actual, methods);
        assert.equal(profiler.status().status, 'captured');
        const text = await readFile(path.join(temporaryRoot, profiler.status().file), 'utf8');
        assert.equal(Buffer.byteLength(text), profiler.status().bytes);
        assert.doesNotMatch(text, /SYNTHETIC_SESSION_SECRET|synthetic-request-id|\/private/);
        if (mode === 'cpu') {
            assert.equal(profiler.status().truncated, true);
            assert.equal(JSON.parse(text).phpGalleryCoverage.omittedSamples, 1);
        }
    }
    const unavailable = createChromiumProfile('cpu', path.join(temporaryRoot, 'profile-unavailable'), network.rows);
    const deadline = performance.now() + CHILD_READY_TIMEOUT_MS;
    await unavailable.start(async () => { throw new Error('Unsupported advisory protocol domain'); }, deadline, deadline, true);
    await unavailable.finish(deadline);
    assert.equal(unavailable.status().status, 'unavailable');
    assert.equal(unavailable.status().file, null);
}

/**
 * Validate CPU profile time and stack attribution across both independent output caps.
 * @returns {void} Throws if a cut shifts a sample, leaks a stack, or hides incomplete attribution.
 */
function assertCpuProfileTrimming() {
    const nodeLimit = 4096;
    const sampleLimit = 24000;
    const dropped = nodeLimit + 1;
    const nodes = Array.from({length: dropped}, (_, offset) => ({id: offset + 1, hitCount: 123,
        callFrame: {scriptId: '4', functionName: 'PRIVATE_FUNCTION'}}));
    nodes[0].children = nodes.slice(1).map(node => node.id);
    const startTime = 100;
    const endTime = 300;
    const absoluteTimes = (start, deltas) => deltas.map(delta => (start += delta));

    /**
     * Verify the bounded export aligns every remaining real sample with the raw clock and its exact stack.
     * @param {number[]} originalSamples Original stack identities.
     * @param {number[]} originalDeltas Relative microsecond intervals.
     * @param {number} stop Original end time in microseconds.
     * @param {number} prefixLength Number of original positions eligible for real attribution.
     * @returns {{samples:number[],timeDeltas:number[],phpGalleryCoverage:object}} Export for case-specific assertions.
     */
    function verify(originalSamples, originalDeltas, stop, prefixLength) {
        const {data, truncated} = scrubCpuProfile({nodes, samples: originalSamples,
            timeDeltas: originalDeltas, startTime, endTime: stop});
        const {samples, timeDeltas, phpGalleryCoverage: coverage} = data;
        const placeholder = coverage.unattributedNodeId;
        const indexedNodes = new Map(data.nodes.map(node => [node.id, node]));
        assert.equal(data.startTime, startTime);
        assert.equal(data.endTime, stop);
        assert.ok(truncated && coverage.truncated && coverage.limitation.includes('unattributed time'));
        assert.ok(data.nodes.length <= nodeLimit && samples.length <= sampleLimit);
        assert.equal(samples.length, timeDeltas.length);
        assert.equal(indexedNodes.size, data.nodes.length);
        assert.ok(data.nodes[0].children.includes(placeholder));
        assert.equal(indexedNodes.get(placeholder).callFrame.functionName, '(unattributed samples)');
        assert.equal(indexedNodes.get(placeholder).callFrame.url, '');
        assert.ok(data.nodes.every(node => node.children.every(id => indexedNodes.has(id))));
        assert.ok(samples.every(id => indexedNodes.has(id)));
        assert.ok(timeDeltas.every(delta => Number.isFinite(delta) && delta >= 0));
        assert.doesNotMatch(JSON.stringify(data), /PRIVATE_FUNCTION/);

        const expectedTimes = absoluteTimes(startTime, originalDeltas);
        const actualTimes = absoluteTimes(startTime, timeDeltas);
        const withTimes = (ids, times) => ids.map((id, index) => [id, times[index]]);
        const expected = withTimes(originalSamples, expectedTimes).slice(0, prefixLength).filter(([id]) => id !== dropped);
        const actual = withTimes(samples, actualTimes).filter(([id]) => id !== placeholder);
        assert.deepEqual(actual, expected);
        assert.equal(actualTimes.at(-1), stop);
        assert.equal(samples.at(-1), placeholder);
        assert.equal(coverage.retainedSamples, expected.length);
        assert.equal(coverage.omittedSamples, originalSamples.length - expected.length);
        assert.equal(coverage.omittedNodes, 2);
        assert.equal(indexedNodes.get(placeholder).hitCount, coverage.omittedSamples);
        assert.equal(indexedNodes.get(2).hitCount, actual.filter(([id]) => id === 2).length);
        assert.equal(indexedNodes.get(3).hitCount, actual.filter(([id]) => id === 3).length);
        return data;
    }

    for (const original of [[dropped, 2, 3], [2, dropped, 3], [2, 3, dropped], [2, dropped, dropped, 3], [dropped, dropped]]) {
        const deltas = [7, 11, 23, 41].slice(0, original.length);
        const capture = verify(original, deltas, endTime, original.length);
        const placeholder = capture.phpGalleryCoverage.unattributedNodeId;
        assert.deepEqual(capture.samples, [...original.map(id => id === dropped ? placeholder : id), placeholder]);
        assert.deepEqual(capture.timeDeltas.slice(0, -1), deltas);
    }

    const cappedSamples = Array.from({length: sampleLimit + 3}, (_, index) => index % 7 === 0 ? dropped : 2);
    const cappedDeltas = cappedSamples.map((_, index) => index % 3 + 1);
    const capped = verify(cappedSamples, cappedDeltas, startTime + cappedDeltas.reduce((total, delta) => total + delta, 13), sampleLimit - 2);
    assert.equal(capped.samples.length, sampleLimit);
    assert.equal(capped.samples.at(-2), capped.phpGalleryCoverage.unattributedNodeId);
    assert.equal(capped.timeDeltas.at(-2), cappedDeltas[sampleLimit - 2]);
    const completeSamples = Array(sampleLimit).fill(2);
    const completeDeltas = Array(sampleLimit).fill(1);
    const complete = scrubCpuProfile({nodes: [{...nodes[0], children: [2]}, nodes[1]],
        samples: completeSamples, timeDeltas: completeDeltas, startTime, endTime: startTime + sampleLimit});
    assert.equal(complete.truncated, false);
    assert.equal(complete.data.phpGalleryCoverage.unattributedNodeId, null);
    assert.deepEqual(complete.data.samples, completeSamples);
    assert.deepEqual(complete.data.timeDeltas, completeDeltas);
    assert.equal(complete.data.nodes[1].hitCount, sampleLimit);
    assert.equal(scrubCpuProfile({nodes, samples: [2], timeDeltas: [], startTime, endTime}), null);
    assert.equal(scrubCpuProfile({nodes, samples: [2], timeDeltas: [201], startTime, endTime}), null);
    assert.equal(scrubCpuProfile({nodes, samples: [2], timeDeltas: [-1], startTime, endTime}), null);
}

/**
 * Check complete response ordering against a controlled monotonic command clock.
 * @param {'before'|'exact'|'after'} when Time of the complete frame relative to the deadline.
 * @param {boolean} timerFirst Run the queued deadline callback before the response callback.
 * @param {boolean} protocolError Deliver a valid CDP error response instead of a result.
 * @returns {Promise<void>} Resolves after checking one terminal command outcome and ignoring duplicate delivery.
 */
async function assertDeadlineOrder(when, timerFirst, protocolError) {
    // Abstract ticks in milliseconds, not a real delay.
    const ticks = {start: 10, before: 19, exact: 20, after: 21};
    let now = ticks.start;
    let timer;
    let clears = 0;
    const observations = [];
    const writer = new PassThrough();
    const reader = new PassThrough();
    const pipe = openDevToolsPipe(writer, reader, () => {}, (method, state) => observations.push([method, state]), {
        now: () => now,
        schedule: (callback, delay) => {
            assert.equal(delay, ticks.exact - now);
            timer = callback;
            return callback;
        },
        clear: token => { assert.equal(token, timer); clears++; },
    });
    try {
        const pending = pipe.send('Runtime.evaluate', {}, 'owned-session', ticks.exact);
        const outcome = pending.then(value => ({value}), error => ({error}));
        const frame = JSON.stringify({
            id: 1, sessionId: 'owned-session',
            ...(protocolError ? {error: {code: -32000, message: 'Fixture exception'}} : {result: {value: 42}}),
        });
        // The last byte decides when a complete message can be evaluated.
        reader.write(frame);
        now = ticks[when];
        if (timerFirst) timer();
        reader.write(Buffer.from([0]));
        const terminal = await outcome;
        timer();
        reader.write(frame + '\0');
        if (when === 'before' && !protocolError) {
            assert.deepEqual(terminal, {value: {value: 42}});
            assert.deepEqual(observations, []);
        } else if (when === 'before') {
            assert.equal(terminal.error.protocolCode, -32000);
            assert.deepEqual(observations, [['Runtime.evaluate', 'command-error']]);
        } else {
            assert.equal(terminal.error.browserFailureCategory, 'protocol-timeout');
            assert.equal(terminal.error.protocolCode, undefined);
            assert.deepEqual(observations, [['Runtime.evaluate', 'deadline']]);
        }
        assert.equal(clears, timerFirst && when !== 'before' ? 0 : 1);
    } finally {
        pipe.dispose();
    }
}

try {
    await assertPerformanceEvidence();
    assertCpuProfileTrimming();
    await assertDeadlineOrder('before', false, false);
    await assertDeadlineOrder('before', false, true);
    await assertDeadlineOrder('before', true, false);
    await assertDeadlineOrder('before', true, true);
    await assertDeadlineOrder('exact', false, false);
    await assertDeadlineOrder('exact', true, false);
    await assertDeadlineOrder('exact', false, true);
    await assertDeadlineOrder('after', false, false);
    assert.equal(browserFailureCategory(Object.assign(new Error('spawn failed'), {code: 'ENOENT'}), 'startup'), 'dependency');
    assert.equal(browserFailureCategory(new ReferenceError('readFixtureResult is not defined'), 'result'), 'application',
        'Fixture programming errors remain application failures during result polling.');
    assert.equal(browserFailureCategory(new Error('Fixture deadline expired'), 'result'), 'timeout',
        'An actual fixture deadline retains timeout classification.');
    await assert.rejects(runHeadlessBrowserFixture('/php-gallery-missing-chromium',
        'http://127.0.0.1:1/', 'fixture-fault-', {identity: 'spawn-failure', startupTimeoutMs: 1000}),
    error => browserFailureCategory(error, 'startup') === 'dependency');
    await assert.rejects(runHeadlessBrowserFixture(process.execPath, 'http://127.0.0.1:1/', 'fixture-fault-',
        {deadline: performance.now()}), /has no startup budget/,
    'An exhausted absolute deadline cannot start a fresh phase or allocate a profile.');
    if (process.platform !== 'win32') {
        const fakeChromium = path.join(temporaryRoot, 'fake-chromium.mjs');
        const profileLedger = path.join(temporaryRoot, 'profiles.jsonl');
        const source = `#!/usr/bin/env node
import {appendFileSync, chmodSync, closeSync, mkdirSync, writeSync} from 'node:fs';
import {spawn} from 'node:child_process';
import {PassThrough} from 'node:stream';
import {Socket} from 'node:net';
import path from 'node:path';
const profile = process.argv.find(value => value.startsWith('--user-data-dir=')).slice('--user-data-dir='.length);
const mode = path.basename(profile).split('-')[1];
appendFileSync(${JSON.stringify(profileLedger)}, JSON.stringify({mode, profile, pid: process.pid,
    config: process.env.XDG_CONFIG_HOME, cache: process.env.XDG_CACHE_HOME}) + '\\n');
if (!process.argv.includes('--remote-debugging-pipe') || process.argv.includes('--no-sandbox')) process.exit(2);
if (mode === 'early') process.exit(1);
if (mode === 'unavailable') {
    closeSync(4);
    setInterval(() => {}, ${FAULT_DEADLINE_MS});
}
if (mode === 'broken') {
    closeSync(3);
    setInterval(() => {}, ${FAULT_DEADLINE_MS});
}
if (mode === 'hung' || mode === 'assertioncleanup') process.on('SIGTERM', () => {});
if (mode === 'profile') {
    const locked = path.join(profile, 'locked');
    mkdirSync(path.join(locked, 'nested'), {recursive: true});
    chmodSync(locked, 0);
}
const input = !['unavailable', 'broken'].includes(mode) && new Socket({fd: 3, readable: true, writable: false}).setEncoding('utf8');
let buffered = '';
let origin = '';
let targetReads = 0;
let networkReady;
const send = value => writeSync(4, JSON.stringify(value) + '\\0');
input?.on?.('data', chunk => {
    buffered += chunk;
    let end;
    while ((end = buffered.indexOf('\\0')) >= 0) {
        const {id, method, params, sessionId} = JSON.parse(buffered.slice(0, end));
        buffered = buffered.slice(end + 1);
        const respond = result => send({id, sessionId, result});
        switch (method) {
            case 'Network.enable':
            case 'Performance.enable':
            case 'Performance.getMetrics':
                if (mode === 'advisoryfault') send({id, sessionId, error: {code: -32601, message: 'Unavailable advisory method'}});
                else if (mode === 'advisorylate' && method === 'Network.enable') networkReady = respond;
                else respond({});
                break;
            case 'Browser.getVersion':
                if (mode === 'stall') break;
                if (mode === 'eof') { closeSync(4); input.destroy(); break; }
                if (mode === 'malformed') { writeSync(4, '{bad-json}\\0'); break; }
                // Split one response and combine the suffix with an unrelated notification.
                writeSync(4, '{"id":');
                writeSync(4, id + ',"result":{"product":"Chrome/fixture"}}\\0{"method":"Target.targetCreated"}\\0');
                break;
            case 'Target.getTargets':
                if (mode === 'targetlater' && targetReads++ === 0) {
                    respond({targetInfos: []});
                } else if (mode === 'late') {
                    setTimeout(() => respond({targetInfos: [{type: 'page', url: 'about:blank', targetId: 'target'}]}), ${LATE_TARGET_MS});
                } else respond({targetInfos: [{type: 'page', url: 'about:blank', targetId: 'target'}]});
                break;
            case 'Target.attachToTarget': respond({sessionId: 'session'}); break;
            case 'Page.navigate':
                origin = new URL(params.url).origin;
                if (networkReady) networkReady({});
                if (mode === 'navigation') send({method: 'Page.frameNavigated', sessionId,
                    params: {frame: {url: 'https://outside.invalid/'}}});
                respond({frameId: 'main'});
                break;
            case 'Runtime.evaluate':
                if (params.expression.includes('readyState')) respond({result: {value: {origin, readyState: 'complete'}}});
                else if (mode === 'lateinvalid') writeSync(4,
                    JSON.stringify({id, sessionId, result: {result: {value: 'BROWSER PASS synthetic'}}}) + '\\0{broken}\\0');
                else if (mode !== 'commandstall') respond({result: {value: 'BROWSER PASS synthetic'}});
                break;
            case 'Browser.close':
                // Chromium can exit successfully without writing its close reply.
                if (mode.endsWith('orphan')) {
                    const orphan = spawn(process.execPath, ['-e',
                        'process.on("SIGTERM",()=>{});process.send("ready");setInterval(()=>{},' + ${FAULT_DEADLINE_MS} + ');'],
                    {stdio: ['ignore', 'ignore', 'ignore', 'ipc'], detached: mode === 'detachedorphan'});
                    orphan.once('message', () => {
                        appendFileSync(${JSON.stringify(profileLedger)}, JSON.stringify({mode: mode + '-child', pid: orphan.pid}) + '\\n');
                        process.exit(0);
                    });
                } else if (mode !== 'hung' && mode !== 'assertioncleanup') process.exit(0);
                break;
            default: respond({});
        }
    }
});
`;
        await writeFile(fakeChromium, source, {mode: 0o700});

        /**
         * Run one real owned test child and assert its final evidence and resource settlement.
         * @param {string} mode Behavior selected by the exact disposable profile prefix.
         * @param {string|null} category Failure category, or null for a verified clean result.
         * @param {{readResult?:function():Promise<string>,interact?:function():Promise<void>}} options Optional fault at the application boundary.
         * @returns {Promise<void>} Resolves after assertions and disposal of deliberate fault state.
         */
        async function runFault(mode, category, options = {}) {
            const start = performance.now();
            const run = runHeadlessBrowserFixture(fakeChromium, 'http://127.0.0.1:1/', 'fixture-' + mode + '-',
                {identity: 'fault-' + mode, startupTimeoutMs: FAULT_DEADLINE_MS, timeoutMs: FAULT_DEADLINE_MS, ...options});
            let observedError;
            if (category) {
                await assert.rejects(run, error => {
                    observedError = error;
                    assert.equal(browserFailureCategory(error, 'result'), category, error.message);
                    return true;
                });
            } else {
                const result = await run;
                assert.equal(result.exitCode, 0);
                assert.match(result.result, /^BROWSER PASS\b/);
            }
            assert.ok(performance.now() - start < MAXIMUM_FAULT_MS, mode + ' exceeded its owned deadline');
            const records = (await readFile(profileLedger, 'utf8')).trim().split('\n').map(line => JSON.parse(line));
            const instance = records.find(record => record.mode === mode);
            assert.ok(instance, mode + ' did not expose its owned identity');
            await assertProcessSettled(instance.pid);
            if (mode.endsWith('orphan')) {
                const orphan = records.find(record => record.mode === mode + '-child');
                assert.ok(orphan, 'An exact descendant escaped the root before graceful settlement.');
                await assertProcessSettled(orphan.pid);
            }
            if (process.platform === 'linux') {
                assert.equal(instance.config, instance.profile);
                assert.equal(instance.cache, instance.profile);
            }
            const checkpoint = JSON.parse(await readFile(path.join(repositoryCache, 'test-audit',
                'browser-fixture-' + path.basename(instance.profile) + '.json'), 'utf8'));
            assert.equal(checkpoint.stage, 'terminated');
            assert.equal(checkpoint.transport, 'pipe');
            assert.equal(checkpoint.performance.schema_version, 1);
            assert.equal(checkpoint.performance.profile, null);
            if (mode === 'advisorylate') {
                assert.equal(checkpoint.performance.network.requests, 0,
                    'Page.navigate must be queued before the stalled advisory response expires.');
            }
            if (mode === 'advisoryfault') {
                assert.equal(checkpoint.performance.network, null);
                assert.equal(checkpoint.performance.metrics.time_domain, null);
                assert.equal(checkpoint.failure, null);
            }
            assert.equal(checkpoint.process_settled, true);
            if (mode.endsWith('orphan')) assert.equal(checkpoint.process_exit, 0,
                'The root exited cleanly before its previously unseen descendant was signaled.');
            assert.equal(checkpoint.outcome, category ? 'failed' : 'terminal');
            assert.ok(checkpoint.last_successful_stage);
            if (mode === 'profile') {
                assert.equal(checkpoint.profile_removed, false);
                await chmod(path.join(instance.profile, 'locked'), 0o700);
                await rm(instance.profile, {recursive: true});
            } else {
                assert.equal(checkpoint.profile_removed, true);
                await assert.rejects(stat(instance.profile), {code: 'ENOENT'});
            }
            if (mode === 'assertioncleanup') assert.match(observedError.message, /application.*security assertion failed.*\n.*required escalation/s);
        }

        await Promise.all([
            runFault('early', 'startup'), runFault('unavailable', 'transport'),
            runFault('broken', 'transport'), runFault('stall', 'protocol-timeout'),
        ]);
        await Promise.all([
            runFault('late', null), runFault('malformed', 'protocol'),
            runFault('eof', 'transport'), runFault('targetlater', null),
        ]);
        await Promise.all([
            runFault('navigation', 'navigation'), runFault('missing', 'timeout', {readResult: async () => ''}),
            runFault('commandstall', 'protocol-timeout'), runFault('lateinvalid', 'protocol'),
        ]);
        await Promise.all([
            runFault('normal', null), runFault('advisoryfault', null), runFault('advisorylate', null), runFault('hung', 'teardown'),
            runFault('security', 'application', {interact: async () => assert.fail('security assertion failed')}),
            runFault('assertioncleanup', 'application', {readResult: async () => 'BROWSER FAIL security assertion failed'}),
            ...(process.getuid?.() === 0 ? [] : [runFault('profile', 'cleanup')]),
            ...(process.platform === 'linux' ? [runFault('lateorphan', 'teardown'), runFault('detachedorphan', 'teardown')] : []),
        ]);
    }
    if (process.platform === 'linux') {
        const draining = await startDrainingProcessTree();
        const drainingSnapshot = await captureOwnedProcessTree(draining.parent);
        assert.ok(drainingSnapshot.has(draining.childPid));
        try {
            let closeRequests = 0;
            const close = () => closeOwnedBrowser(async method => {
                closeRequests++;
                assert.equal(method, 'Browser.close');
                draining.parent.stdin.end('close');
                throw new Error('Synthetic close response lost before exit event');
            }, draining.parent, draining.exit, drainingSnapshot);
            await Promise.all([close(), close()]);
            await close();
            assert.equal(closeRequests, 1, 'Overlapping and late shutdown calls share one close request.');
            assert.equal(draining.parent.exitCode, 0);
            await assertProcessSettled(draining.childPid);
        } finally {
            await terminateOwnedProcessTree(draining.parent, draining.exit, 'draining fixture', drainingSnapshot);
        }

        const tree = await startIgnoringProcessTree();
        const snapshot = await captureOwnedProcessTree(tree.parent);
        assert.ok(snapshot.has(tree.parent.pid), 'Snapshot retains the exact spawned browser process.');
        assert.ok(snapshot.has(tree.childPid), 'Snapshot retains its verified child before the parent can exit and reparent it.');
        assert.equal(await terminateOwnedProcessTree(tree.parent, tree.exit, 'fault-injection', snapshot), true,
            'A child ignoring SIGTERM must exercise forced escalation.');
        await assertProcessSettled(tree.childPid);
    }

    const hungClose = await startIgnoringProcessTree(false);
    const hungCloseSnapshot = await captureOwnedProcessTree(hungClose.parent);
    await assert.rejects(closeOwnedBrowser(
        async method => {
            assert.equal(method, 'Browser.close', 'Only the private owned browser close command is attempted.');
            return new Promise(() => {});
        }, hungClose.parent, hungClose.exit, hungCloseSnapshot,
    ), error => {
        assert.equal(error.browserFailureCategory, 'teardown');
        assert.match(error.message, /graceful shutdown failed/);
        return true;
    }, 'A successful fixture result cannot turn a hung graceful browser close into a pass.');
    await assertProcessSettled(hungClose.childPid);
} finally {
    await rm(temporaryRoot, {recursive: true, force: true, maxRetries: 3});
}

console.log('PASS owned browser process-tree shutdown fault injection');
