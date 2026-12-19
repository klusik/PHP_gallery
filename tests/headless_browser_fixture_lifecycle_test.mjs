/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/headless_browser_fixture_lifecycle_test.mjs
 * Module Type: Regression Test
 * Purpose: Fault-inject owned browser process-tree shutdown and graceful-close failure.
 * Responsibilities:
 *   - Prove exact child/descendant escalation and preserve teardown classification.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {once} from 'node:events';
import {spawn} from 'node:child_process';
import {chmod, mkdtemp, readFile, rm, writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {
    captureOwnedProcessTree, closeOwnedBrowser, terminateOwnedProcessTree,
    browserFailureCategory, runHeadlessBrowserFixture,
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
        `const child = spawn(process.execPath, ['-e', ${JSON.stringify(childSource)}], {stdio: 'ignore'});`,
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
    const parent = spawn(process.execPath, ['-e', parentSource], {stdio: ['pipe', 'ignore', 'ignore']});
    const exit = once(parent, 'exit').then(([code]) => code);
    exit.catch(() => {});
    return {parent, exit, childPid: await waitForChildPid()};
}

try {
    assert.equal(browserFailureCategory(Object.assign(new Error('spawn failed'), {code: 'ENOENT'}), 'startup'), 'dependency');
    assert.equal(browserFailureCategory(new ReferenceError('readFixtureResult is not defined'), 'result'), 'application',
        'Fixture programming errors remain application failures during result polling.');
    assert.equal(browserFailureCategory(new Error('Fixture deadline expired'), 'result'), 'timeout',
        'An actual fixture deadline retains timeout classification.');
    await assert.rejects(runHeadlessBrowserFixture('/php-gallery-missing-chromium',
        'http://127.0.0.1:1/', 'fixture-fault-', {identity: 'spawn-failure', startupTimeoutMs: 1000}),
    error => browserFailureCategory(error, 'startup') === 'dependency');
    await assert.rejects(runHeadlessBrowserFixture(process.execPath,
        'http://127.0.0.1:1/', 'fixture-fault-', {identity: 'early-exit', startupTimeoutMs: 1000}),
    /exited before debugging endpoint/);
    if (process.platform !== 'win32') {
        const fakeChromium = path.join(temporaryRoot, 'fake-chromium.mjs');
        await writeFile(fakeChromium, [
            '#!/usr/bin/env node',
            "import {writeFileSync} from 'node:fs';",
            "import path from 'node:path';",
            "const profile=process.argv.find(value=>value.startsWith('--user-data-dir=')).slice('--user-data-dir='.length);",
            "writeFileSync(path.join(profile,'DevToolsActivePort'),'malformed endpoint\\n');",
            "process.on('SIGTERM',()=>{});setInterval(()=>{},1000);",
        ].join('\n') + '\n', {mode: 0o700});
        await chmod(fakeChromium, 0o700);
        await assert.rejects(runHeadlessBrowserFixture(fakeChromium,
            'http://127.0.0.1:1/', 'fixture-fault-', {identity: 'malformed-port-file', startupTimeoutMs: 1000}),
        error => {
            assert.equal(browserFailureCategory(error, 'startup'), 'startup');
            assert.match(error.message, /endpoint_file=malformed/);
            return true;
        });
    }
    if (process.platform === 'linux') {
        const draining = await startDrainingProcessTree();
        const drainingSnapshot = await captureOwnedProcessTree(draining.parent);
        assert.ok(drainingSnapshot.has(draining.childPid));
        try {
            await closeOwnedBrowser(async method => {
                assert.equal(method, 'Browser.close');
                draining.parent.stdin.end('close');
                return {};
            }, draining.parent, draining.exit, drainingSnapshot, () => true);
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
