/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/app_linking_origin_browser_repeat_test.mjs
 * Module Type: Browser Diagnostic
 * Purpose: Repeat the registered claim and revocation browser owner for hosted diagnostics.
 * Responsibilities: Run ten serial attempts and retain each attempt's complete output.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {spawn} from 'node:child_process';
import {createWriteStream} from 'node:fs';
import {mkdir, writeFile} from 'node:fs/promises';
import {once} from 'node:events';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {captureOwnedProcessTree, terminateOwnedProcessTree} from './support/headless_browser_fixture.mjs';

/**
 * Number of independent browser owner executions in the opt-in qualification.
 * Type: integer. Units: attempts. Scope: one browser-linking audit invocation.
 * Consumers: this diagnostic wrapper.
 * Rationale: expose repeatability failures while keeping every attempt's output for review.
 */
const ATTEMPT_COUNT = 10;
/**
 * Bound one registered browser owner execution.
 * Type: integer. Units: milliseconds. Scope: one attempt.
 * Consumers: attempt child watchdog.
 * Rationale: match the central 240-second owner ceiling with a small process-exit margin.
 */
const ATTEMPT_TIMEOUT_MS = 245000;

const browser = process.argv[2];
const php = process.argv[3] || process.env.PHP_BINARY || 'php';
if (!browser) throw new Error('The browser-linking suite must supply the registered Chromium executable.');
const owner = fileURLToPath(new URL('./app_linking_origin_browser_test.mjs', import.meta.url));
const outputDirectory = path.resolve('cache/test-audit/app-linking-repeat');
await mkdir(outputDirectory, {recursive: true});
const summaryPath = path.join(outputDirectory, 'summary.json');
const outcomes = [];

for (let index = 1; index <= ATTEMPT_COUNT; index++) {
    const attempt = String(index).padStart(2, '0');
    const logPath = path.join(outputDirectory, `attempt-${attempt}.log`);
    const started = new Date().toISOString();
    process.stdout.write(`BROWSER PHASE repeat-attempt-${attempt}\n`);
    const child = spawn(process.execPath, [owner, browser, php], {stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true});
    const childExit = new Promise(resolve => child.once('exit', code => resolve(code)));
    childExit.catch(() => {});
    const log = createWriteStream(logPath, {flags: 'w'});
    const retain = chunk => {
        log.write(chunk);
        process.stdout.write(chunk);
    };
    child.stdout.on('data', retain);
    child.stderr.on('data', retain);
    const outcome = await new Promise(resolve => {
        let settled = false;
        let spawnError = '';
        const timer = setTimeout(async () => {
            if (settled) return;
            settled = true;
            try {
                const tree = await captureOwnedProcessTree(child);
                await terminateOwnedProcessTree(child, childExit, `linking attempt ${attempt}`, tree);
                resolve({exitCode: null, timedOut: true});
            } catch (error) {
                resolve({exitCode: null, timedOut: true, cleanupError: String(error?.message || error).slice(0, 300)});
            }
        }, ATTEMPT_TIMEOUT_MS);
        timer.unref();
        child.once('error', error => { spawnError = error.message; });
        child.once('close', code => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            resolve({exitCode: code, timedOut: false, ...(spawnError ? {error: spawnError} : {})});
        });
    });
    log.end();
    await once(log, 'close');
    outcomes.push({attempt: index, started, finished: new Date().toISOString(), ...outcome, log: path.basename(logPath)});
    await writeFile(summaryPath, JSON.stringify({attempts: outcomes, currentAttempt: null}, null, 2) + '\n', 'utf8');
}
const failed = outcomes.filter(outcome => outcome.timedOut || outcome.exitCode !== 0);
if (failed.length) {
    throw new Error(`${failed.length} of ${ATTEMPT_COUNT} browser linking attempts failed; see ${summaryPath}.`);
}
console.log(`PASS browser linking diagnostics: ${ATTEMPT_COUNT} attempts`);
