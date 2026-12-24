/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/release-completion-diagnostics.mjs
 * Module Type: Hosted Release Diagnostics
 * Purpose: Measure existing release completion operations.
 * Responsibilities:
 *   - Aggregate monotonic phase durations and observed transport counts
 *   - Report complete binary payloads and mark unobservable traffic
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {performance} from 'node:perf_hooks';

let run;

/** Start the optional diagnostics for a single completion CLI invocation.
 * @param {function(string):void} log Destination for sanitized diagnostic lines.
 * @returns {void} Enables counters until finishCompletionDiagnostics.
 */
export function startCompletionDiagnostics(log) {
    run={log,phases:new Map(),requests:new Set(),phase:'',started:0};
    completionPhase('qualification');
}

/** Close the current interval and begin or resume a named completion phase.
 * @param {string} phase Static phase label.
 * @returns {void} Starts the requested interval when diagnostics are enabled.
 */
export function completionPhase(phase) {
    if (!run || run.phase===phase) return;
    const now=performance.now();
    if (run.phase) run.phases.get(run.phase).ms+=now-run.started;
    if (!run.phases.has(phase)) run.phases.set(phase,{ms:0});
    run.phase=phase;
    run.started=now;
}

/** Add a count to the active phase.
 * @param {string} metric Static counter name.
 * @param {number} amount Observed increment.
 * @returns {void} Updates the counter only during completion.
 */
export function completionCount(metric,amount=1) {
    if (!run) return;
    const counters=run.phases.get(run.phase);
    counters[metric]=(counters[metric] ?? 0)+amount;
}

/** Count one explicit API request and recognize repeated method/endpoint pairs.
 * @param {string} method HTTP verb.
 * @param {string} endpoint Transport endpoint used only for in-memory matching.
 * @returns {void} Records the invocation without exposing the endpoint.
 */
export function completionRequest(method,endpoint) {
    if (!run) return;
    const key=method+' '+endpoint;
    completionCount('api_requests');
    if (run.requests.has(key)) completionCount('repeated_api_requests');
    run.requests.add(key);
}

/** Report an individual upload attempt using its validated basename.
 * @param {string} name Validated asset basename.
 * @param {number} ms Monotonic elapsed milliseconds.
 * @param {number|null} bytes Complete acknowledged body size, or unknown.
 * @returns {void} Emits a sanitized upload record when enabled.
 */
export function completionUpload(name,ms,bytes) {
    run?.log('Release upload '+name+' ms='+Math.round(ms)+' payload_bytes='+(bytes ?? 'unknown'));
}

/** Finish diagnostic collection and emit the accumulated phase records.
 * @param {boolean} failed Whether completion threw an error.
 * @returns {void} Clears diagnostics and prints durations and observed metrics.
 */
export function finishCompletionDiagnostics(failed) {
    if (!run) return;
    const {log,phases,phase,started}=run;
    run=undefined;
    phases.get(phase).ms+=performance.now()-started;
    log('Release completion diagnostics (HTTP/TLS bytes and CLI-internal requests unknown)'
        +(failed?' failed_phase='+phase:''));
    for (const [label,{ms,...counts}] of phases) {
        log(label+' ms='+Math.round(ms)+Object.entries(counts).map(([key,value])=>' '+key+'='+value).join(''));
    }
}
