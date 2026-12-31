/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/chromium_performance.mjs
 * Module Type: Browser Test Support
 * Purpose: Collect bounded, advisory Chromium performance evidence on the existing CDP session.
 * Responsibilities:
 *   - Retain numeric metrics, owned scenario spans and sanitized network aggregates.
 *   - Keep diagnostic availability separate from fixture outcomes.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {execFile} from 'node:child_process';
import {lstat, readFile, readlink, unlink} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import registry from './chromium_performance_registry.json' with {type: 'json'};
import {createChromiumProfile} from './chromium_profiling.mjs';

/**
 * Limit one normal telemetry sampling window.
 * Type: integer. Units: milliseconds. Scope: one setup or final sample.
 * Consumers: shared fixture's advisory CDP requests.
 * Rationale: two short windows bound extra foreground waiting within existing phase deadlines.
 */
const advisorySampleMs = 100;
/**
 * Bound remembered request identities during ordinary Chromium telemetry.
 * Type: integer. Units: request entries. Scope: one fixture's in-flight network table.
 * Consumers: trackChromiumNetwork.
 * Rationale: bounded metadata memory even when a page opens many connections.
 */
const requestTableLimit = 1024;
/**
 * Bound individual request timing rows in the selected network profile.
 * Type: integer. Units: records. Scope: one selected capture.
 * Consumers: trackChromiumNetwork.
 * Rationale: keep sanitized waterfall evidence small and explicitly indicate truncation.
 */
const waterfallLimit = 512;

/**
 * Bound the private diagnostic request and lease reads.
 * Type: integer. Units: bytes. Scope: one explicit profiling request or lease.
 * Consumers: claimChromiumProfile.
 * Rationale: the closed selection schema needs only a small source-bound record.
 */
const profileSelectionLimitBytes = 4096;

const cumulativeMetrics = {
    ScriptDuration: 'seconds', TaskDuration: 'seconds', LayoutDuration: 'seconds',
    RecalcStyleDuration: 'seconds', LayoutCount: 'count', RecalcStyleCount: 'count',
};
const gaugeMetrics = {
    JSHeapUsedSize: 'bytes', JSHeapTotalSize: 'bytes', Documents: 'count',
    Frames: 'count', Nodes: 'count', JSEventListeners: 'count',
};
const navigationFields = [
    'startTime', 'duration', 'fetchStart', 'domainLookupStart', 'domainLookupEnd',
    'connectStart', 'connectEnd', 'requestStart', 'responseStart', 'responseEnd',
    'domInteractive', 'domContentLoadedEventEnd', 'domComplete', 'loadEventEnd',
];
const navigationExpression = `(() => {
    const navigation = performance.getEntriesByType('navigation')[0];
    const paint = performance.getEntriesByType('paint');
    return {
        navigation: navigation && Object.fromEntries(${JSON.stringify(navigationFields)}.map(key => [key, navigation[key]])),
        paint: Object.fromEntries(['first-paint', 'first-contentful-paint'].map(key =>
            [key, paint.find(entry => entry.name === key)?.startTime ?? null])),
        resourceEntries: performance.getEntriesByType('resource').length,
        viewport: {width: innerWidth, height: innerHeight}
    };
})()`;
const repositoryRoot = fileURLToPath(new URL('../..', import.meta.url)).replace(/[/\\]$/, '');
let checkoutPromise;
let checkoutSha = null;

/** Return only finite non-negative observations admitted by this numeric evidence contract.
 * @param {unknown} value Candidate scalar from CDP or page Timing API.
 * @returns {number|null} Numeric observation or unavailable.
 */
export function performanceNumber(value) {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : null;
}

/**
 * Build a stable metric report with distinct counters, differences and gauges.
 * @param {{metrics?:Array<{name:string,value:number}>}|null} baseline First CDP sample.
 * @param {{metrics?:Array<{name:string,value:number}>}|null} final Last CDP sample.
 * @param {'threadTicks'|'timeTicks'|null} timeDomain Chromium timing domain, or unavailable.
 * @param {boolean} [sameDocument=false] Whether the samples belong to the same committed document generation.
 * @returns {{time_domain:string|null,delta_scope:string,cumulative:Record<string,{unit:string,baseline:number|null,final:number|null,delta:number|null}>,gauges:Record<string,{unit:string,baseline:number|null,final:number|null}>}} Fixed-key metric evidence.
 */
export function summarizeChromiumMetrics(baseline, final, timeDomain, sameDocument = false) {
    const samples = [baseline, final].map(sample => new Map(Array.isArray(sample?.metrics)
        ? sample.metrics.filter(metric => typeof metric?.name === 'string').map(metric => [metric.name, metric.value])
        : []));
    const metrics = units => Object.fromEntries(Object.entries(units).map(([name, unit]) => [name, {
        unit, baseline: performanceNumber(samples[0].get(name)), final: performanceNumber(samples[1].get(name)),
    }]));
    const cumulative = metrics(cumulativeMetrics);
    for (const entry of Object.values(cumulative)) {
        entry.delta = sameDocument && entry.baseline !== null && entry.final !== null && entry.final >= entry.baseline
            ? entry.final - entry.baseline : null;
    }
    return {time_domain: timeDomain, delta_scope: sameDocument ? 'same_document' : 'unverified', cumulative, gauges: metrics(gaugeMetrics)};
}

/**
 * Count HTTP request hops and keep only sanitized structural timings for optional waterfall output.
 * @param {boolean|function():boolean} waterfall Whether one detailed lease selected an active waterfall capture.
 * @param {string} origin Owned loopback origin for classification.
 * @returns {{observe:function(string,Record<string,unknown>):void,snapshot:function():Record<string,unknown>,rows:function():Record<string,unknown>}} Session-local collector.
 */
export function trackChromiumNetwork(waterfall, origin) {
    const active = new Map();
    const rows = [];
    const isWaterfall = typeof waterfall === 'function' ? waterfall : () => waterfall;
    const totals = {requests: 0, finished: 0, failed: 0, redirects: 0, encoded_bytes: 0,
        cache_hits: 0, disk_cache_hits: 0, service_worker_responses: 0, untracked: 0};
    const types = new Set(['Document', 'Stylesheet', 'Image', 'Media', 'Font', 'Script', 'XHR', 'Fetch', 'Other']);
    let zero = null;
    let truncated = false;
    const finish = (id, status, timestamp, encoded) => {
        const entry = active.get(id);
        if (!entry) return;
        active.delete(id);
        if (status === 'finished') totals.finished++;
        if (status === 'failed') totals.failed++;
        if (status === 'redirect') totals.redirects++;
        totals.encoded_bytes += performanceNumber(encoded) ?? 0;
        if (entry.cache || entry.disk) totals.cache_hits++;
        if (entry.disk) totals.disk_cache_hits++;
        if (entry.worker) totals.service_worker_responses++;
        if (isWaterfall()) {
            if (rows.length >= waterfallLimit) truncated = true;
            else rows.push({resource: entry.type, locality: entry.locality, outcome: status,
                from_cache: entry.cache || entry.disk, from_disk: entry.disk, from_service_worker: entry.worker,
                offset_ms: zero === null || entry.started === null ? null : (entry.started - zero) * 1000,
                duration_ms: entry.started === null || performanceNumber(timestamp) === null
                    ? null : performanceNumber((timestamp - entry.started) * 1000),
                encoded_bytes: performanceNumber(encoded), http_status: entry.status});
        }
    };
    return {
        observe: (method, params) => {
            if (!method.startsWith('Network.') || typeof params?.requestId !== 'string') return;
            const id = params.requestId;
            const entry = active.get(id);
            if (entry && (method === 'Network.responseReceived' || params.redirectResponse)) {
                const response = params.redirectResponse ?? params.response;
                entry.disk = response?.fromDiskCache === true;
                entry.worker = response?.fromServiceWorker === true;
                entry.status = performanceNumber(response?.status);
            }
            if (method === 'Network.requestWillBeSent') {
                if (params.redirectResponse) finish(id, 'redirect', params.timestamp, params.redirectResponse.encodedDataLength);
                totals.requests++;
                if (active.size >= requestTableLimit) { totals.untracked++; return; }
                const started = performanceNumber(params.timestamp);
                zero ??= started;
                let locality = 'other';
                if (isWaterfall() && typeof params.request?.url === 'string' && URL.canParse(params.request.url)) {
                    locality = new URL(params.request.url).origin === origin ? 'fixture' : 'other';
                }
                active.set(id, {started, locality, type: types.has(params.type) ? params.type : 'Other',
                    cache: false, disk: false, worker: false, status: null});
            } else if (method === 'Network.requestServedFromCache' && entry) entry.cache = true;
            else if (method === 'Network.loadingFinished') finish(id, 'finished', params.timestamp, params.encodedDataLength);
            else if (method === 'Network.loadingFailed') finish(id, 'failed', params.timestamp, null);
        },
        snapshot: () => ({...totals, open: active.size}),
        rows: () => ({schema_version: 1, truncated: truncated || totals.untracked > 0, timing_unit: 'milliseconds', requests: rows}),
    };
}

/**
 * Validate lease contents against independently observed process and checkout identities.
 * @param {{audit_parent_pid?:number,fixture?:string,scenario?:string|null,mode?:string,candidate_sha?:string,nonce?:string}|null} request Private file record.
 * @param {{fixture:string,scenario:string|null,parentPid:number,checkout:string|null,nonce:string,admittedParent:boolean}} identity Independently verified matching facts.
 * @returns {{mode:string,candidate_sha:string}|null} Valid capture request or ordinary telemetry.
 */
export function chromiumProfileSelection(request, identity) {
    if (!identity.admittedParent || !/^[a-f0-9]{32}$/.test(identity.nonce)
        || request?.nonce !== identity.nonce || request.audit_parent_pid !== identity.parentPid
        || request.fixture !== identity.fixture || (request.scenario !== null && request.scenario !== identity.scenario)
        || !registry.modes.includes(request.mode) || !identity.checkout || request.candidate_sha !== identity.checkout) return null;
    return {mode: request.mode, candidate_sha: request.candidate_sha};
}

/**
 * Consume an explicit audit lease once, after authenticating the actual Linux parent command and checkout.
 * @param {string} fixture Exact Node fixture basename.
 * @param {string|null} scenario Matching named application scenario.
 * @param {Promise<string|null>} checkout Actual repository HEAD resolution.
 * @returns {Promise<{mode:string,candidate_sha:string}|null>} Fresh lease or ordinary telemetry.
 */
export async function claimChromiumProfile(fixture, scenario, checkout) {
    const lease = process.env.PHP_GALLERY_CHROMIUM_PROFILE_LEASE ?? '';
    const nonce = process.env.PHP_GALLERY_CHROMIUM_PROFILE_NONCE ?? '';
    if (process.platform !== 'linux' || !/^[a-f0-9]{32}$/.test(nonce)
        || path.dirname(lease) !== path.join(repositoryRoot, 'cache')
        || !/^chromium-profile-lease-[a-zA-Z0-9]+$/.test(path.basename(lease))) return null;
    try {
        const parentPid = process.ppid;
        const parent = '/proc/' + parentPid;
        const [executable, command, parentCwd, metadata, actual] = await Promise.all([
            readlink(parent + '/exe'), readFile(parent + '/cmdline', 'utf8'), readlink(parent + '/cwd'), lstat(lease), checkout,
        ]);
        const argv = command.split('\0').filter(Boolean);
        const diagnostic = argv.findIndex(arg => arg === '--diagnostic-inventory' || arg.startsWith('--diagnostic-inventory='));
        const admittedParent = /^php(?:[0-9.]+)?$/.test(path.basename(executable))
            && path.resolve(parentCwd, argv[1] ?? '') === path.join(repositoryRoot, 'scripts', 'audit.php')
            && (argv.includes('--profile=local-integration') || argv.includes('--profile') && argv.includes('local-integration'))
            && diagnostic !== -1;
        if (!admittedParent || !metadata.isFile() || metadata.uid !== process.getuid()
            || (metadata.mode & 0o077) !== 0 || metadata.size > profileSelectionLimitBytes) return null;
        const request = JSON.parse(await readFile(lease, 'utf8'));
        const selected = chromiumProfileSelection(request, {fixture, scenario, parentPid, checkout: actual, nonce, admittedParent});
        if (!selected || process.ppid !== parentPid) return null;
        const argument = argv[diagnostic];
        const inventoryFile = path.resolve(parentCwd, argument === '--diagnostic-inventory'
            ? argv[diagnostic + 1] ?? '' : argument.slice('--diagnostic-inventory='.length));
        const inventoryStat = await lstat(inventoryFile);
        if (!inventoryStat.isFile() || inventoryStat.size > profileSelectionLimitBytes) return null;
        const inventory = JSON.parse(await readFile(inventoryFile, 'utf8'));
        const profile = inventory?.chromium_performance;
        if (inventory?.schema_version !== 1 || !Array.isArray(inventory.occurrences) || inventory.occurrences.length
            || profile?.mode !== selected.mode || profile.candidate_sha !== selected.candidate_sha
            || (request.scenario === null ? profile.kind !== 'fixture' || profile.target !== fixture
                : profile.kind !== 'scenario' || profile.target !== scenario)) return null;
        await unlink(lease);
        return selected;
    } catch { return null; }
}

/**
 * Own optional observations for one existing browser fixture without owning any assertions.
 * @param {string} profilePrefix Exact owned fixture profile family.
 * @param {string} origin Owned loopback page origin.
 * @param {string} outputPrefix Repository audit artifact path without extension.
 * @returns {{sendStart:function(ChromiumPerformanceSender,number,number):void,baseline:function(ChromiumPerformanceSender,number,function():number):void,finish:function(ChromiumPerformanceSender,number,function():number):Promise<void>,observe:function({method:string,params?:Record<string,unknown>},boolean):void,mark:function(string,number):void,snapshot:function(number):Record<string,unknown>}} Advisory collector.
 */
export function createChromiumPerformance(profilePrefix, origin, outputPrefix) {
    const script = path.basename(process.argv[1] ?? '');
    const fixture = /^[a-z0-9_-]+\.mjs$/.test(script) ? script : 'chromium-inline-preflight';
    const scenario = Object.keys(registry.scenarios).find(name =>
        registry.scenarios[name].fixture === fixture && registry.scenarios[name].profile_prefix === profilePrefix) ?? null;
    checkoutPromise ??= new Promise(resolve => {
        execFile('git', ['rev-parse', '--verify', 'HEAD'], {
            cwd: repositoryRoot, timeout: advisorySampleMs, windowsHide: true,
        }, (error, stdout) => {
            const sha = stdout?.trim();
            if (!error && /^[a-f0-9]{40}$/.test(sha)) checkoutSha = sha;
            resolve(checkoutSha);
        });
    });
    let selection = null;
    let profiling = null;
    let recording = true;
    const lease = claimChromiumProfile(fixture, scenario, checkoutPromise).then(value => {
        selection = value;
        if (value) profiling = createChromiumProfile(value.mode, outputPrefix, () => {
            recording = false;
            return networkAvailable ? network.rows() : null;
        });
    });
    const network = trackChromiumNetwork(() => selection?.mode === 'network' && recording, origin);
    let networkRequested = false;
    let finished = false;
    let baseline = null;
    let final = null;
    let page = null;
    let timeDomain = null;
    let networkAvailable = false;
    let foregroundTime = 0;
    let backgroundTime = 0;
    let baselineDocument = null;
    let terminalDocument = null;
    const marks = Object.create(null);
    const duration = (from, to) => marks[from] === undefined || marks[to] === undefined ? null : marks[to] - marks[from];
    const sample = async (send, deadline, operation, foreground = false) => {
        const started = performance.now();
        const cutoff = Math.min(deadline, started + advisorySampleMs);
        const request = (method, params = {}) => performance.now() < cutoff
            ? send(method, params, cutoff).catch(() => null) : Promise.resolve(null);
        await operation(request);
        if (foreground) foregroundTime += performance.now() - started;
        else backgroundTime += performance.now() - started;
    };
    return {
        sendStart: (send, deadline, overallDeadline) => {
            networkRequested = true;
            // Queue the observation commands without waiting ahead of the owning Page.navigate.
            const interval = sample(send, deadline, async request => {
                const [networkEnabled, performanceEnabled] = await Promise.all([
                    request('Network.enable', {maxPostDataSize: 0}),
                    request('Performance.enable', {timeDomain: 'threadTicks'}),
                ]);
                networkAvailable = networkEnabled !== null;
                if (performanceEnabled !== null) timeDomain = 'threadTicks';
            });
            void interval.catch(() => {});
            const startProfile = () => !finished && profiling?.start(send, deadline, overallDeadline, networkRequested);
            if (profiling) void profiling.start(send, deadline, overallDeadline, networkRequested).catch(() => {});
            else void lease.then(startProfile).catch(() => {});
        },
        baseline: (send, deadline, readDocument) => {
            const document = readDocument();
            if (!document) return;
            void sample(send, deadline, async request => {
                baseline = await request('Performance.getMetrics');
                baselineDocument = baseline && document === readDocument() ? document : null;
            }).catch(() => {});
        },
        finish: async (send, deadline, readDocument) => {
            const document = readDocument();
            finished = true;
            await sample(send, deadline, async request => {
                const [metrics, reply] = await Promise.all([
                    timeDomain ? request('Performance.getMetrics') : null,
                    request('Runtime.evaluate', {expression: navigationExpression, returnByValue: true}),
                ]);
                final = metrics;
                terminalDocument = final && document === readDocument() ? document : null;
                const observation = reply?.result?.value;
                if (!observation || typeof observation !== 'object' || document !== readDocument()) return;
                const entries = (keys, values) => Object.fromEntries(keys.map(key => [key, performanceNumber(values?.[key])]));
                page = {time_unit: 'milliseconds',
                    navigation: entries(navigationFields, observation.navigation),
                    paint: entries(['first-paint', 'first-contentful-paint'], observation.paint),
                    resource_entries: performanceNumber(observation.resourceEntries),
                    viewport: entries(['width', 'height'], observation.viewport)};
            }, true);
            await profiling?.finish(deadline);
        },
        observe: (message, ownedSession) => {
            if (ownedSession && networkRequested) network.observe(message.method, message.params);
            profiling?.observe(message);
        },
        mark: (phase, elapsed) => { marks[phase] ??= elapsed; },
        snapshot: elapsed => ({
            schema_version: 1, fixture, candidate_sha: selection?.candidate_sha ?? checkoutSha, scenario,
            os: process.platform, architecture: process.arch,
            ci_run_id: /^\d+$/.test(process.env.GITHUB_RUN_ID ?? '') ? process.env.GITHUB_RUN_ID : null,
            ci_run_attempt: /^\d+$/.test(process.env.GITHUB_RUN_ATTEMPT ?? '') ? process.env.GITHUB_RUN_ATTEMPT : null,
            ci_job: /^[a-zA-Z0-9_-]+$/.test(process.env.GITHUB_JOB ?? '') ? process.env.GITHUB_JOB : null,
            time_unit: 'milliseconds', elapsed_ms: elapsed, foreground_sampling_ms: foregroundTime, background_sampling_ms: backgroundTime,
            phases: {spawn: duration('spawning', 'transport-connecting'),
                cdp_ready: duration('transport-connecting', 'protocol-ready'),
                target: duration('protocol-ready', 'target-attached'), navigation: duration('navigate', 'navigation-ready'),
                interaction: duration('interaction-start', 'interaction-end'),
                result: duration('result-start', 'result-observed'), teardown: duration('closing', 'cleaning'),
                cleanup: duration('cleaning', 'terminated')},
            spans: scenario ? [{name: scenario, duration_ms: duration('navigate', 'result-observed')}] : [],
            metrics: summarizeChromiumMetrics(baseline, final, timeDomain, baselineDocument !== null && baselineDocument === terminalDocument), page,
            network: networkAvailable ? network.snapshot() : null, profile: profiling?.status() ?? null,
        }),
    };
}

/**
 * Send a read-only or explicitly leased diagnostic request through the same bounded CDP transport.
 * @typedef {function(string,Record<string,unknown>,number,boolean=):Promise<Record<string,unknown>>} ChromiumPerformanceSender
 */
