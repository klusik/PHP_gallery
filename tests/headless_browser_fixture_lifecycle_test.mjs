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

await assertDeadlineOrder('before', false, false);
await assertDeadlineOrder('before', false, true);
await assertDeadlineOrder('before', true, false);
await assertDeadlineOrder('before', true, true);
await assertDeadlineOrder('exact', false, false);
await assertDeadlineOrder('exact', true, false);
await assertDeadlineOrder('exact', false, true);
await assertDeadlineOrder('after', false, false);

try {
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
const send = value => writeSync(4, JSON.stringify(value) + '\\0');
input?.on?.('data', chunk => {
    buffered += chunk;
    let end;
    while ((end = buffered.indexOf('\\0')) >= 0) {
        const {id, method, params, sessionId} = JSON.parse(buffered.slice(0, end));
        buffered = buffered.slice(end + 1);
        const respond = result => send({id, sessionId, result});
        switch (method) {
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
            runFault('normal', null), runFault('hung', 'teardown'),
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
