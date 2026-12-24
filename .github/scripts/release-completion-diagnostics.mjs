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

/** Bound per-process distinct request identities. Type: number. Units: identities.
 * Scope: one invocation. Consumers: completionRequest. Rationale: fixed memory for long polls.
 */
const REQUEST_LIMIT=4096;
/** Map recognized REST families to fixed diagnostic labels.
 * Type: array of regular expression and string pairs. Units: route templates.
 * Scope: explicit GitHub REST paths. Consumers: normalizedEndpoint.
 * Rationale: keep labels bounded and discard dynamic provider and request data.
 */
const ROUTES=[
    [/^actions\/runs(?:\/[^/]+(?:\/attempts(?:\/[^/]+(?:\/jobs)?)?|\/(jobs|artifacts|rerun))?)?$/, 'actions/runs'],
    [/^actions\/workflows(?:\/[^/]+(?:\/(runs|dispatches))?)?$/, 'actions/workflows'],
    [/^actions\/artifacts(?:\/[^/]+(?:\/(zip))?)?$/, 'actions/artifacts'],
    [/^releases\/(assets|tags)\/[^/]+$/, 'releases'],
    [/^releases(?:\/[^/]+(?:\/(assets))?)?$/, 'releases'],
    [/^pulls(?:\/[^/]+(?:\/(reviews|commits|files|merge))?)?$/, 'pulls'],
    [/^commits(?:\/[^/]+(?:\/(status|check-runs|check-suites))?)?$/, 'commits'],
    [/^git\/(refs?|commits|trees|blobs|tags)(?:\/.+)?$/, 'git'],
    [/^(compare|contents|statuses|check-runs|check-suites|issues|rulesets|collaborators)(?:\/.+)?$/, ''],
];
let run;

/** Start diagnostics for a single workflow operation process.
 * @param {function(string):void} log Destination for sanitized diagnostic lines.
 * @param {string} phase Static initial phase.
 * @param {function():number} now Monotonic millisecond clock.
 * @returns {void} Enables counters until finishCompletionDiagnostics.
 */
export function startCompletionDiagnostics(log,phase='qualification',now=()=>performance.now()) {
    const started=now();
    run={log,now,started,phase,phaseStarted:started,phases:new Map([[phase,{wall_ms:0,counts:{},operations:new Map()}]]),
        requests:new Set(),failure:null};
}

/** Close the current interval and begin or resume a named phase.
 * @param {string} phase Static phase label.
 * @returns {void} Starts the requested interval when diagnostics are enabled.
 */
export function completionPhase(phase) {
    if (!run || run.phase===phase) return;
    const now=run.now();
    run.phases.get(run.phase).wall_ms+=now-run.phaseStarted;
    if (!run.phases.has(phase)) run.phases.set(phase,{wall_ms:0,counts:{},operations:new Map()});
    run.phase=phase;
    run.phaseStarted=now;
    run.failure=null;
}

/** Add a count to the active phase.
 * @param {string} metric Static counter name.
 * @param {number} amount Observed increment.
 * @returns {void} Updates the counter only during collection.
 */
export function completionCount(metric,amount=1) {
    if (!run) return;
    const {counts}=run.phases.get(run.phase);
    counts[metric]=(counts[metric] ?? 0)+amount;
}

/** Normalize a REST route using only known literal segments.
 * @param {string} endpoint Transport endpoint including optional query.
 * @returns {string} Allowlisted route template or unknown.
 */
function normalizedEndpoint(endpoint) {
    const path=endpoint.split(/[?#]/,1)[0].replace(/^https:\/\/uploads\.github\.com\//,'').replace(/^\//,'');
    if (path==='user') return '/user';
    const route=/^repos\/[^/]+\/[^/]+\/(.+)$/.exec(path)?.[1];
    if (!route) return path==='graphql'?'/graphql':'unknown';
    for (const [pattern,prefix] of ROUTES) {
        const match=pattern.exec(route);
        if (match) return '/repos/:owner/:repo/'+[prefix,match[1]].filter(Boolean).join('/');
    }
    return 'unknown';
}

/** Accumulate elapsed time, outcomes and optional complete payload size.
 * @param {string} kind Static operation category.
 * @param {string} operation Sanitized bounded operation label.
 * @param {number} ms Monotonic elapsed milliseconds.
 * @param {string} outcome Static result category.
 * @param {number|null|undefined} bytes Complete acknowledged bytes, null if unknown, undefined if inapplicable.
 * @returns {void} Adds an observation to its active phase.
 */
export function recordOperation(kind,operation,ms,outcome,bytes=undefined) {
    if (!run) return;
    const operations=run.phases.get(run.phase).operations;
    const key=kind+' '+operation;
    if (!operations.has(key)) operations.set(key,{kind,operation,count:0,total_ms:0,max_ms:0,outcomes:{}});
    const group=operations.get(key);
    group.count++;
    group.total_ms+=ms;
    group.max_ms=Math.max(group.max_ms,ms);
    group.outcomes[outcome]=(group.outcomes[outcome] ?? 0)+1;
    if (bytes===null) group.unknown_payloads=(group.unknown_payloads ?? 0)+1;
    if (typeof bytes==='number') group.known_payload_bytes=(group.known_payload_bytes ?? 0)+bytes;
    if (outcome!=='success') run.failure=outcome;
}

/** Count one explicit API request and recognize repeated method/endpoint pairs.
 * @param {string} method HTTP verb.
 * @param {string} endpoint Transport endpoint used only for in-memory matching.
 * @param {number} ms Observed CLI elapsed milliseconds.
 * @param {string} outcome Static transport result.
 * @returns {void} Aggregates sanitized timings and repeat counts.
 */
export function completionRequest(method,endpoint,ms,outcome) {
    if (!run) return;
    const verb=/^(GET|HEAD|POST|PATCH|PUT|DELETE)$/.test(method)?method:'unknown';
    const key=verb+' '+endpoint;
    completionCount('api_requests');
    if (run.requests.has(key)) completionCount('repeated_api_requests');
    else if (run.requests.size<REQUEST_LIMIT) run.requests.add(key);
    else completionCount('unknown_repeat_classifications');
    recordOperation('api',verb+' '+normalizedEndpoint(endpoint),ms,outcome);
}

/** Time a synchronous operation with the active monotonic clock.
 * @param {string} kind Static operation category.
 * @param {string} operation Static operation label.
 * @param {function():T} execute Existing operation.
 * @template T
 * @returns {T} Original result without changing exception behavior.
 */
export function measureOperation(kind,operation,execute) {
    if (!run) return execute();
    const started=run.now();
    let outcome='failure';
    try {
        const result=execute();
        outcome='success';
        return result;
    } finally {recordOperation(kind,operation,run.now()-started,outcome);}
}

/** Measure an existing asynchronous wait separately from operation elapsed times.
 * @param {string} operation Static wait category.
 * @param {function(number):Promise<void>} pause Existing wait implementation.
 * @param {number} milliseconds Requested delay.
 * @returns {Promise<void>} Resolves after the original pause.
 */
export async function measureWait(operation,pause,milliseconds) {
    if (!run) return pause(milliseconds);
    const started=run.now();
    let outcome='failure';
    try {await pause(milliseconds);outcome='success';}
    finally {recordOperation('wait',operation,run.now()-started,outcome);}
}

/** Finish diagnostic collection and emit the accumulated phase records.
 * @param {boolean} failed Whether the invocation failed.
 * @returns {void} Clears diagnostics and prints durations and observed metrics.
 */
export function finishCompletionDiagnostics(failed) {
    if (!run) return;
    const {log,now,phases,phase,started,phaseStarted,failure}=run;
    run=undefined;
    const ended=now();
    phases.get(phase).wall_ms+=ended-phaseStarted;
    log('Operation diagnostics '+JSON.stringify({
        schema:'php-gallery.operations.v1',wall_ms:Math.round(ended-started),
        outcome:failed?'failure':'success',failed_phase:failed?phase:null,
        failure_category:failed?(failure ?? 'unknown'):null,
        cli_internal_requests:'unknown',http_tls_overhead:'unknown',
        phases:Object.fromEntries([...phases].map(([label,{wall_ms,counts,operations}])=>[label,{
            wall_ms:Math.round(wall_ms),counts,operations:[...operations.values()].map(group=>({
                ...group,total_ms:Math.round(group.total_ms),max_ms:Math.round(group.max_ms),
                ...(group.unknown_payloads?{payload_bytes:'unknown'}:{}),
            })),
        }])),
    }));
}

/** Collect one isolated CLI invocation and flush at its normal process exit.
 * @param {string} phase Static phase label owned by the entry point.
 * @returns {void} Registers an exit summary without changing process status.
 */
export function diagnoseCli(phase) {
    startCompletionDiagnostics(console.log,phase);
    process.once('exit',code=>finishCompletionDiagnostics(code!==0));
}
