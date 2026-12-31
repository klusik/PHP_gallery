/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * Module Type: Browser Test Support
 * Purpose: Run isolated browser fixtures through an owned Chromium DevTools session.
 * Responsibilities:
 *   - Confine headless browser access to loopback fixtures and disposable profiles.
 *   - Expose native mouse button and modifier input through the shared fixture API.
 *   - Apply deterministic CSS viewport orientation and visual viewport scale changes.
 *   - Capture the loaded owned page as a full-document PNG without a second browser startup.
 *   - Keep passive reads bounded across reloads of the same owned loopback tab.
 * File: tests/support/headless_browser_fixture.mjs
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {mkdir, mkdtemp, readFile, readdir, rename, rm, stat, writeFile} from 'node:fs/promises';
import {execFile, spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createChromiumPerformance} from './chromium_performance.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const startupTimeoutMs = 15000;
const fixtureTimeoutMs = 30000;
// Purpose: Bound owned Chromium result polling while allowing the extended live Gallery workflow to finish.
// Type: integer.
// Units: milliseconds.
// Scope: Maximum result-polling window for every owned Chromium fixture.
// Consumers: runHeadlessBrowserFixture() completion deadline.
// Rationale: The live Gallery workflow's 280-second result window leaves 20 seconds of its 300-second PHP child budget for the observed browser startup, close and fixture cleanup overhead.
const maximumFixtureTimeoutMs = 280000;
// Target-document polling policy.
// Type: integer.
// Units: milliseconds.
// Scope: startup navigation for every owned Chromium fixture.
// Consumers: bounded loopback-origin and interactive-document readiness checks.
// Rationale: allow the local navigation to progress between inexpensive DevTools state reads.
const navigationPollIntervalMs = 20;
// Type: number.
// Units: UTF-16 code units of one source expression.
// Scope: error context for an expired DevTools command in the owned fixture.
// Consumers: the bounded protocol-timeout message, never the evaluated page result.
// Rationale: identify which evaluation stalled without copying an entire fixture expression into logs.
const protocolFailureContextLength = 120;
// Purpose: Retain the existing independent deadline for one DevTools command.
// Type: integer.
// Units: milliseconds.
// Scope: one owned browser protocol request and its startup readiness window.
// Consumers: command() and the renderer attachment/document readiness phase.
// Rationale: distinguish transport stalls from the longer fixture state deadline.
const protocolRequestTimeoutMs = 5000;
// Type: integer. Units: bytes. Scope: one null-terminated CDP message.
// Consumers: the private pipe reader and its write queue.
// Rationale: fit full-document PNG evidence and bound incomplete or unreadable messages.
const protocolFrameLimitBytes = 64 * 1024 * 1024;
// Type: integer. Units: milliseconds. Scope: an atomic evidence write.
// Consumers: lifecycle checkpoint writer. Rationale: evidence must never hold up cleanup.
const checkpointTimeoutMs = 1000;
// Purpose: Reserve bounded time for owned Chromium shutdown and profile retirement.
// Type: integer.
// Units: milliseconds.
// Scope: terminal cleanup for one owned fixture process.
// Consumers: closeOwnedBrowser() and terminateOwnedProcessTree().
// Rationale: allow graceful close, exact-child escalation and diagnostics within a fixed cleanup window.
const browserCleanupTimeoutMs = 12000;
// Purpose: Give Chromium a short opportunity to exit after Browser.close.
// Type: integer.
// Units: milliseconds.
// Scope: graceful exit of one owned Chromium process.
// Consumers: closeOwnedBrowser().
// Rationale: preserve normal process shutdown while leaving time for forced termination.
const browserGracefulCloseTimeoutMs = 2000;
// Purpose: Bound exact owned-process termination after graceful close fails.
// Type: integer.
// Units: milliseconds.
// Scope: one owned Chromium process after termination signal.
// Consumers: terminateOwnedProcessTree().
// Rationale: a child that ignores normal termination must not strand the PHP audit worker.
const browserForcedCloseTimeoutMs = 3000;
// Purpose: Bound deletion of the fixture's unique disposable profile.
// Type: integer.
// Units: milliseconds.
// Scope: one profile created below the repository cache directory.
// Consumers: runHeadlessBrowserFixture() terminal cleanup.
// Rationale: report a locked profile instead of waiting beyond the owned cleanup budget.
const profileCleanupTimeoutMs = 3000;
// Purpose: Bound caller-owned browser interaction before result collection starts.
// Type: integer.
// Units: milliseconds.
// Scope: one browser fixture's native interaction callback.
// Consumers: options.interact in runHeadlessBrowserFixture().
// Rationale: allow the established fullscreen interaction while ensuring a stalled callback reaches owned cleanup.
const browserInteractionTimeoutMs = 90000;
// Purpose: Poll tracked process identities until every owned descendant exits.
// Type: integer.
// Units: milliseconds.
// Scope: POSIX Chromium process-tree termination.
// Consumers: terminateOwnedProcessTree().
// Rationale: direct-child exit does not prove that the private browser tree has settled.
const ownedProcessPollMs = 25;
// Purpose: Pace passive fixture-result observations without delaying successful state.
// Type: integer.
// Units: milliseconds.
// Scope: owned browser completion polling.
// Consumers: result marker read loop.
// Rationale: preserve the established 100ms cadence while making its owner explicit.
const fixtureResultPollMs = 100;
const browserShutdowns = new WeakMap();
const processOwnership = new WeakMap();
const chromiumOwnerVariable = 'PHP_GALLERY_CHROMIUM_FIXTURE_OWNER';
const watchdogModule = fileURLToPath(new URL('./chromium_watchdog_cleanup.mjs', import.meta.url));

/**
 * Classify a concrete browser failure while retaining its original error and stack.
 * @param {unknown} error Original failure object from the dependency, browser or fixture.
 * @param {'startup'|'protocol'|'navigation'|'application'|'interaction'|'result'|'teardown'} phase Active owning phase when the error escaped.
 * @returns {'dependency'|'spawn'|'startup'|'transport'|'protocol'|'protocol-timeout'|'navigation'|'application'|'timeout'|'teardown'|'cleanup'} Stable diagnostic category, never a success/skip conversion.
 */
export function browserFailureCategory(error, phase) {
    if (error?.browserFailureCategory) return error.browserFailureCategory;
    if (error?.code === 'ENOENT') return 'dependency';
    if (/protocol timeout/.test(String(error?.message))) return 'protocol-timeout';
    if (error?.protocolCode !== undefined || /DevTools|debugging socket|protocol/.test(String(error?.message))) return 'protocol';
    if (error?.browserDeadlineExpired === true || error?.name === 'TimeoutError' || error?.name === 'AbortError'
        || /Fixture deadline expired/.test(String(error?.message))) {
        if (phase === 'startup') return 'startup';
        if (phase === 'protocol') return 'protocol-timeout';
        if (phase === 'teardown') return 'teardown';
        return 'timeout';
    }
    if (phase === 'startup') return 'startup';
    if (phase === 'navigation') return 'navigation';
    if (phase === 'protocol') return 'protocol';
    return 'application';
}

/**
 * Return a by-value page result or surface the real evaluated exception immediately.
 * @param {{result?:{value?:BrowserJsonValue},exceptionDetails?:{text?:string,exception?:{description?:string},stackTrace?:{callFrames?:Array<{functionName:string,lineNumber:number,columnNumber:number}>}}}} response DevTools Runtime.evaluate response.
 * @returns {BrowserJsonValue|undefined} JSON-compatible value, or undefined if the successful expression has no value; evaluation exceptions always throw.
 */
export function browserEvaluationResult(response) {
    if (response.exceptionDetails) {
        const details = response.exceptionDetails;
        const reason = String(details.exception?.description || details.text || 'Unspecified page exception').split('\n')[0]
            .replace(/https?:\/\/[^\s)]+/g, 'owned-fixture').slice(0, 240);
        const failure = new Error('Owned Chromium application evaluation failed: ' + reason);
        failure.browserFailureCategory = 'application';
        const frames = (details.stackTrace?.callFrames || []).slice(0, 8).map(frame =>
            '    at ' + String(frame.functionName || 'anonymous').replace(/[^a-zA-Z0-9_.$<>-]/g, '').slice(0, 80)
            + ' (owned-fixture:' + (frame.lineNumber + 1) + ':' + (frame.columnNumber + 1) + ')');
        if (frames.length) failure.stack += '\nPage stack:\n' + frames.join('\n');
        throw failure;
    }
    return response.result?.value;
}

/**
 * Read passive page state, admitting only a verified same-tab reload gap.
 * A missing context does not complete a fixture: callers retain their existing
 * readiness/result deadlines and must still observe the actual terminal marker.
 *
 * @param {function('Runtime.evaluate'|'Target.getTargetInfo'|'Page.getFrameTree', {expression?:string,returnByValue?:boolean,targetId?:string}):Promise<BrowserEvaluationResponse|{targetInfo?:{targetId:string,type:string,url:string}}|{frameTree?:{frame?:{url:string,securityOrigin:string}}}>} send Owned-session protocol sender; evaluates passive state or verifies the original target and committed main-frame origin.
 * @param {string} expression Passive page observation; never a mutation to replay.
 * @param {string} targetId Original owned page target identifier.
 * @param {string} origin Expected loopback fixture origin including its port.
 * @return {Promise<BrowserJsonValue|undefined>} Observed page value, or undefined for a verified reload gap or an omitted successful value; all other errors propagate.
 */
export async function readOwnedBrowserValue(send, expression, targetId, origin) {
    try {
        const response = await send('Runtime.evaluate', {
            expression, returnByValue: true,
        });
        return browserEvaluationResult(response);
    } catch (error) {
        // Chromium may invalidate a passive read during the fixture's own
        // reload (-32000 is the structural CDP error code). Support that
        // transition permanently while the exact owned loopback target survives.
        // Do not replay actions or reset limits.
        if (error?.protocolCode !== -32000 || error?.message !==
            'Owned Chromium DevTools Runtime.evaluate failed: Inspected target navigated or closed') {
            throw error;
        }
        const {targetInfo} = await send('Target.getTargetInfo', {targetId});
        if (targetInfo?.targetId !== targetId || targetInfo.type !== 'page') {
            throw error;
        }
        let observedUrl = targetInfo.url;
        if (observedUrl === '') {
            // Chromium can omit TargetInfo.url while replacing the document.
            // Require the surviving main frame's committed security origin as
            // independent ownership evidence; empty/moved frames still fail.
            const {frameTree} = await send('Page.getFrameTree', {});
            if (frameTree?.frame?.securityOrigin !== origin) throw error;
            observedUrl = frameTree.frame.url;
        }
        if (!URL.canParse(observedUrl) || new URL(observedUrl).origin !== origin) {
            throw error;
        }
        return undefined;
    }
}

/**
 * By-value evaluation payload or a concrete evaluated application exception.
 * @typedef {{result?:{value?:BrowserJsonValue},exceptionDetails?:{text?:string,exception?:{description?:string},stackTrace?:{callFrames?:Array<{functionName:string,lineNumber:number,columnNumber:number}>}}}} BrowserEvaluationResponse
 */

/**
 * A JSON-compatible value returned by a DevTools expression serialized by value.
 * @typedef {null|boolean|number|string|Array<BrowserJsonValue>|Record<string,BrowserJsonValue>} BrowserJsonValue
 */

/**
 * Optional native button and keyboard-modifier settings for one Chromium mouse event.
 * @typedef {{button?:'left'|'middle'|'right',modifiers?:number}} BrowserMouseInputOptions
 * @property {'left'|'middle'|'right'} [button='left'] Native button used for press and release events; movement includes it only when explicitly supplied.
 * @property {number} [modifiers=0] Non-negative DevTools modifier bit mask for this event; omitted to use Chromium's default.
 */

/**
 * Bounded CSS viewport dimensions and optional emulated screen orientation.
 * @typedef {{width:number,height:number,orientation?:{type:'portraitPrimary'|'portraitSecondary'|'landscapePrimary'|'landscapeSecondary',angle:0|90|180|270}}} BrowserViewport
 */

/**
 * Navigate one fresh owned tab to its loopback fixture and return the result marker.
 * Passive observations survive verified same-tab reload gaps within the original
 * deadlines; other protocol, application and ownership failures remain fatal.
 * When interaction is supplied, activate the owned page target before dispatching input.
 * @param {string} executable Installed Chromium or Edge executable path.
 * @param {string} url Loopback URL served by the calling fixture.
 * @param {string} profilePrefix Unique disposable profile prefix under cache.
 * @param {{readResult?:function(AbortSignal):Promise<string>,diagnosticState?:function():Record<string,unknown>,onRuntimeException?:function(string):void,identity?:string,startupTimeoutMs?:number,interactionTimeoutMs?:number,timeoutExpression?:string,timeoutMs?:number,viewport?:{width:number,height:number},safeAreaInsets?:{top:number,right:number,bottom:number,left:number},touchEmulation?:boolean,interact?:function({evaluate:function(string):Promise<BrowserJsonValue|undefined>,readPage:function(string):Promise<BrowserJsonValue|undefined>,captureScreenshot:function({fullPage?:boolean}=):Promise<string>,mouse:function('mouseMoved'|'mousePressed'|'mouseReleased',number,number,number,number=,BrowserMouseInputOptions=):Promise<void>,wheel:function(number,number,number,number):Promise<void>,key:function('keyDown'|'keyUp',string,number=):Promise<void>,touch?:function('touchStart'|'touchMove'|'touchEnd'|'touchCancel',number,number,number,number=):Promise<void>,setViewport:function(BrowserViewport):Promise<void>,setMediaFeatures:function(Array<{name:string,value:string}>):Promise<void>,setVisualViewportScale:function(number):Promise<void>,signal:AbortSignal}):Promise<void>}} options Optional owned result reader, sanitized owner identity and phase state, runtime-exception observer, startup, interaction and result deadlines, bounded timeout-diagnostic expression, explicit CSS-pixel viewport, CSS safe-area override, optional touch emulation, and native input interaction. When supplied, safeAreaInsets must give integer CSS-pixel values from 0 through 3840 for every side; the experimental override is applied before navigation and unsupported Chromium builds fail clearly. touchEmulation enables one emulated contact before navigation. Interaction callbacks start after the owned loopback document reaches its interactive state. The evaluator returns a JSON-compatible protocol value or undefined when DevTools omits one. readPage performs a passive read that tolerates only the existing exact owned-navigation transient. captureScreenshot returns base64 PNG bytes for the current full document by default; passing fullPage:false captures only the visible viewport, without navigating or starting another browser. Mouse, wheel and touch helpers dispatch native DevTools input using viewport CSS pixels. The mouse helper accepts optional inputOptions: button defaults to left for press/release and is ignored for movement; modifiers are an optional non-negative DevTools keyboard-modifier bit mask. setViewport updates the emulated CSS viewport and optional screen orientation without claiming a physical device; setMediaFeatures emulates explicit CSS media features for accessibility assertions. setVisualViewportScale emulates page scale for the visual viewport, not browser UI zoom.
 * @param {number} [options.deadline] Optional caller-owned absolute monotonic deadline including cleanup.
 * @param {string} [options.timeoutExpression] Bounded page expression evaluated once after the result deadline to return optional diagnostics capped at 500 characters.
 * @param {boolean} [options.clipboardAccess] Grant native clipboard access to this fixture origin in the disposable browser.
 * @param {string} [options.downloadName] Expected safe basename of one native download confined to the disposable browser profile.
 * @return {Promise<{result:string, exitCode:number|null, timeoutDetail:string, download?:string}>} Fixture marker, owned process exit code, optional bounded timeout diagnostic and requested downloaded UTF-8 bytes.
 */
export async function runHeadlessBrowserFixture(executable, url, profilePrefix, options = {}) {
    if (!/^[-a-z0-9]+-$/.test(profilePrefix)) throw new Error('Browser fixture profile prefix must be a simple local name');
    const fixtureUrl = new URL(url);
    if (fixtureUrl.protocol !== 'http:' || fixtureUrl.hostname !== '127.0.0.1') {
        throw new Error('Browser fixtures must use the loopback-only HTTP server');
    }
    if (options.safeAreaInsets !== undefined) {
        const insetSides = ['top', 'right', 'bottom', 'left'];
        const insets = options.safeAreaInsets;
        if (!insets || typeof insets !== 'object' || Array.isArray(insets)
            || Object.keys(insets).length !== insetSides.length
            || insetSides.some(side => !Number.isSafeInteger(insets[side])
                || insets[side] < 0 || insets[side] > 3840)
            || Object.keys(insets).some(side => !insetSides.includes(side))) {
            throw new Error('Owned Chromium safeAreaInsets must provide top, right, bottom and left as integer CSS pixels from 0 through 3840');
        }
    }
    if (options.touchEmulation !== undefined && typeof options.touchEmulation !== 'boolean') {
        throw new Error('Owned Chromium touchEmulation must be a boolean');
    }
    if (options.downloadName !== undefined && !/^[a-z0-9][a-z0-9.-]*\.txt$/.test(options.downloadName)) {
        throw new Error('Owned Chromium downloadName must be a simple TXT basename');
    }
    const phaseStartedAt = performance.now();
    const startupBudget = Math.max(1000, Math.min(120000, options.startupTimeoutMs ?? startupTimeoutMs));
    const interactionBudget = options.interact
        ? Math.max(1000, Math.min(browserInteractionTimeoutMs, options.interactionTimeoutMs ?? browserInteractionTimeoutMs))
        : 0;
    const resultBudget = Math.max(1000, Math.min(maximumFixtureTimeoutMs, options.timeoutMs ?? fixtureTimeoutMs));
    const overallDeadline = Math.min(options.deadline ?? Infinity, phaseStartedAt + startupBudget
        + protocolRequestTimeoutMs + interactionBudget + resultBudget + browserCleanupTimeoutMs);
    const workDeadline = overallDeadline - browserCleanupTimeoutMs;
    const startupDeadline = Math.min(workDeadline, phaseStartedAt + startupBudget);
    let activeDeadline = startupDeadline;
    const cacheRoot = path.join(root, 'cache');
    if (!remaining(startupDeadline)) throw browserError('startup', 'Owned Chromium lifecycle has no startup budget');
    let allocationExpired = false;
    const allocation = mkdtemp(path.join(cacheRoot, profilePrefix)).then(async directory => {
        if (allocationExpired) await rm(directory, {recursive: true, force: true});
        return directory;
    });
    let profile;
    try {
        profile = await withTimeout(allocation, remaining(startupDeadline), 'Owned Chromium profile allocation deadline');
    } catch (error) {
        allocationExpired = true;
        throw browserError('startup', 'Owned Chromium profile allocation failed: ' + (error.code ?? 'deadline'));
    }
    const resolvedProfile = path.resolve(profile);
    const downloadsDirectory = path.join(resolvedProfile, 'downloads');
    const checkpointPath = path.join(cacheRoot, 'test-audit', 'browser-fixture-' + path.basename(profile) + '.json');
    const performancePrefix = checkpointPath.slice(0, -'.json'.length);
    const telemetry = createChromiumPerformance(profilePrefix, fixtureUrl.origin, performancePrefix);
    const elapsed = () => performance.now() - phaseStartedAt;
    const lifecycle = {
        created: ['spawning'],
        spawning: ['transport-connecting'],
        'transport-connecting': ['protocol-ready'],
        'protocol-ready': ['target-attached'],
        'target-attached': ['navigation-ready'],
        'navigation-ready': ['running'],
        running: ['fixture-result'],
        'fixture-result': ['closing'],
        failed: ['closing'],
        closing: ['terminating', 'cleaning'],
        terminating: ['cleaning'],
        cleaning: ['terminated'],
        terminated: [],
    };
    let stage = 'created';
    let lastSuccessfulStage = stage;
    let phase = 'startup';
    let browser;
    let browserExit;
    let watchdog;
    let ownedSnapshot = new Map();
    let transport;
    let attachedSession;
    let documentGeneration = 0;
    const advisoryCommand = (method, params, deadline, browserLevel = false) => transport?.usable()
        ? transport.send(method, params, browserLevel ? undefined : attachedSession, deadline, true)
        : Promise.reject(browserError('transport', 'Owned Chromium transport unavailable to advisory collection'));
    let cleanupPromise;
    let output = '';
    let errors = '';
    let browserVersion = null;
    let protocolFailure = null;
    let failureEvidence = null;
    let fixtureResult = '';
    let assertionOutcome = null;
    let timeoutDetail = '';
    let cleanupFailure = null;
    let primaryFailure = null;
    const workAbort = new AbortController();
    let processSettled = false;
    let stdioClosed = false;
    let cleanupStage = null;
    let profileRemoved = false;
    let checkpointWrite;
    let download;
    const stageEvidence = [];
    const identity = (typeof options.identity === 'string' ? options.identity : profilePrefix)
        .replace(/[^a-zA-Z0-9_.:-]/g, '-').slice(0, 100);
    const evidence = () => ({
        schema_version: 1, identity, stage, phase, last_successful_stage: lastSuccessfulStage,
        timestamp_utc: new Date().toISOString(), elapsed_ms: Math.round(performance.now() - phaseStartedAt),
        phase_deadline_ms: Math.round(activeDeadline - phaseStartedAt), remaining_ms: Math.round(remaining(activeDeadline)),
        viewport: options.viewport ? {width: options.viewport.width, height: options.viewport.height} : null,
        browser: browserVersion, node: process.version, transport: 'pipe', protocol: protocolFailure,
        assertion_outcome: assertionOutcome, performance: telemetry.snapshot(elapsed()),
        result: sanitizeBrowserEvidence(fixtureResult.slice(0, 500), resolvedProfile),
        timeout_detail: sanitizeBrowserEvidence(timeoutDetail, resolvedProfile),
        cleanup: cleanupFailure ? sanitizeBrowserEvidence(cleanupFailure.message, resolvedProfile) : null,
        cleanup_stage: cleanupStage,
        process_exit: browser?.exitCode ?? null, process_signal: browser?.signalCode ?? null,
        process_settled: processSettled, stdio_closed: stdioClosed, profile_removed: profileRemoved,
        failure: failureEvidence, state: readDiagnosticState(options.diagnosticState),
        stderr_tail: sanitizeBrowserEvidence(errors || output, resolvedProfile).slice(-1200), stages: stageEvidence,
    });
    const checkpoint = async outcome => {
        if (checkpointWrite) return;
        const record = {...evidence(), outcome};
        const temporaryCheckpoint = checkpointPath + '.tmp';
        checkpointWrite = writeFile(temporaryCheckpoint, JSON.stringify(record) + '\n').then(() => rename(temporaryCheckpoint, checkpointPath))
            .then(async () => {
                if (record.stage !== 'terminated') return;
                const observation = record.performance;
                const present = value => value === null || value === undefined ? 'unavailable'
                    : typeof value === 'number' ? value.toFixed(2) : String(value);
                const lines = [
                    '# Chromium fixture performance',
                    '',
                    identity + ' · ' + record.outcome + ' · ' + record.timestamp_utc,
                    '',
                    '- Candidate ' + present(observation.candidate_sha),
                    '- Browser and runtime ' + present(browserVersion) + ' · ' + process.version + ' · '
                        + observation.os + '/' + observation.architecture,
                    '- Scenario ' + present(observation.scenario),
                    '- Fixture ' + present(observation.elapsed_ms) + ' ms · Sampling '
                        + present(observation.foreground_sampling_ms) + ' ms foreground / '
                        + present(observation.background_sampling_ms) + ' ms background',
                    '- ' + Object.entries(observation.phases).map(([name, value]) => name + ' ' + present(value)).join(' · ') + ' (ms)',
                    '- Script and task duration deltas ' + present(observation.metrics.cumulative.ScriptDuration.delta) + ' / '
                        + present(observation.metrics.cumulative.TaskDuration.delta) + ' s',
                    '- Network requests and encoded bytes ' + present(observation.network?.requests) + ' / '
                        + present(observation.network?.encoded_bytes),
                    '- Selected profile ' + present(observation.profile?.status),
                    '',
                ];
                await writeFile(performancePrefix + '.md', lines.join('\n'));
            }).finally(() => { checkpointWrite = null; });
        await withTimeout(checkpointWrite, Math.min(checkpointTimeoutMs, remaining(activeDeadline)),
            'Owned Chromium evidence checkpoint').catch(() => {});
    };
    const transition = async next => {
        const mayFail = !['failed', 'closing', 'terminating', 'cleaning', 'terminated'].includes(stage);
        if (!lifecycle[stage].includes(next) && !(next === 'failed' && mayFail)) {
            throw new Error('Invalid owned Chromium transition: ' + stage + ' -> ' + next);
        }
        stage = next;
        if (mayFail && next !== 'failed' && next !== 'closing') lastSuccessfulStage = stage;
        telemetry.mark(stage, elapsed());
        stageEvidence.push({stage, elapsed_ms: Math.round(elapsed())});
        console.log('BROWSER PHASE ' + stage);
        await checkpoint(next === 'terminated' ? (primaryFailure || cleanupFailure || assertionOutcome === 'fail' ? 'failed' : 'terminal') : 'in_progress');
    };

    /**
     * Send a command only in the phase that owns this transport.
     * @param {string} method DevTools command name.
     * @param {Record<string,unknown>} params Command arguments.
     * @param {string|undefined} sessionId Optional owned page session.
     * @returns {Promise<Record<string,unknown>>} Bounded DevTools response.
     */
    function command(method, params = {}, sessionId = undefined) {
        const closingCommand = method === 'Browser.close' && stage === 'closing';
        if (!closingCommand && ['fixture-result', 'failed', 'closing', 'terminating', 'cleaning', 'terminated'].includes(stage)) {
            return Promise.reject(browserError('transport', 'Owned Chromium fixture has stopped accepting commands'));
        }
        return transport.send(method, params, sessionId, activeDeadline);
    }

    /**
     * Finalize the one owned lifecycle and release all local resources.
     * @returns {Promise<void>} The shared cleanup result for this fixture.
     */
    function cleanup() {
        cleanupPromise ??= (async () => {
            activeDeadline = Math.min(overallDeadline, performance.now() + browserCleanupTimeoutMs);
            const cleanupDeadline = activeDeadline;
            workAbort.abort();
            transport?.cancelPending(browserError('transport', 'Owned Chromium fixture entered shutdown'));
            await transition('closing');
            try {
                await closeOwnedBrowser(
                    transport?.usable() ? command : undefined, browser, browserExit,
                    ownedSnapshot, cleanupDeadline - profileCleanupTimeoutMs, async deadline => {
                        activeDeadline = deadline;
                        await transition('terminating');
                    }, deadline => { activeDeadline = deadline; }, true,
                );
                processSettled = true;
            } catch (error) {
                processSettled = error.ownedProcessSettled === true;
                cleanupStage = 'process';
                cleanupFailure = error.browserFailureCategory ? error : browserError('cleanup', error.message);
                browser?.unref();
            } finally {
                transport?.dispose();
                browser?.stdout?.destroy();
                browser?.stderr?.destroy();
            }
            activeDeadline = cleanupDeadline;
            await transition('cleaning');
            if (processSettled && path.dirname(resolvedProfile) === cacheRoot && path.basename(resolvedProfile).startsWith(profilePrefix)) {
                try {
                    await withTimeout(rm(resolvedProfile, {recursive: true, force: true, maxRetries: 3}),
                        Math.min(profileCleanupTimeoutMs, remaining(cleanupDeadline)), 'Owned Chromium profile cleanup timeout');
                    profileRemoved = true;
                } catch (error) {
                    cleanupStage = 'profile';
                    const failure = browserError('cleanup', 'Owned Chromium profile cleanup failed: '
                        + sanitizeBrowserEvidence(error.message, resolvedProfile));
                    cleanupFailure = cleanupFailure
                        ? browserError(cleanupFailure.browserFailureCategory, cleanupFailure.message + '\n' + failure.message)
                        : failure;
                }
            }
            if (!processSettled && cleanupFailure) {
                cleanupFailure.message += ' (disposable profile retained because process settlement is unverified)';
            }
            if (cleanupFailure && !primaryFailure && assertionOutcome === 'fail') {
                primaryFailure = browserError('application', 'Owned fixture application assertion failed: ' + fixtureResult.slice(0, 500));
            }
            if (cleanupFailure && !failureEvidence) {
                failureEvidence = {
                    category: browserFailureCategory(primaryFailure ?? cleanupFailure, 'teardown'),
                    phase: 'teardown', cdp: protocolFailure, process_exit: browser?.exitCode ?? null,
                    process_signal: browser?.signalCode ?? null,
                };
            }
            if (failureEvidence?.category === 'transport' && !browserVersion
                && browser?.exitCode !== null && browser?.exitCode !== 0 && !browser?.signalCode) {
                failureEvidence.category = 'startup';
            }
            // An unverified process tree remains eligible for independent recovery.
            if (watchdog?.connected) {
                if (processSettled) {
                    watchdog.send('release', error => { if (error && watchdog.connected) watchdog.disconnect(); });
                } else {
                    watchdog.disconnect();
                }
            }
            await transition('terminated');
        })();
        return cleanupPromise;
    }

    try {
        await withTimeout(writeFile(path.join(profile, 'cache-owner.json'), JSON.stringify({schema_version: 1,
            producer: 'php_gallery_browser_fixture', directory: path.basename(profile), created_at: Math.floor(Date.now() / 1000)})),
        remaining(activeDeadline), 'Owned Chromium profile metadata deadline');
        await withTimeout(mkdir(path.dirname(checkpointPath), {recursive: true}), remaining(activeDeadline),
            'Owned Chromium evidence directory deadline');
        await transition('spawning');
        const marker = process.platform === 'linux' ? randomUUID() : null;
        if (marker) {
            // Arm the independent observer before transferring ownership to Chromium.
            watchdog = spawn(process.execPath, [watchdogModule, resolvedProfile], {
                detached: true, stdio: ['ignore', 'ignore', 'ignore', 'ipc'],
                env: {...process.env, [chromiumOwnerVariable]: ''},
            });
            const armed = new Promise((resolve, reject) => {
                watchdog.on('error', reject);
                watchdog.once('message', message => message === 'armed' ? resolve()
                    : reject(browserError('startup', 'Chromium watchdog refused the disposable profile')));
                watchdog.once('exit', () => reject(browserError('startup', 'Chromium watchdog exited before arming')));
                watchdog.send(marker, error => { if (error) reject(error); });
            });
            watchdog.unref();
            watchdog.channel?.unref();
            try {
                await withTimeout(armed, remaining(activeDeadline), 'Owned Chromium watchdog startup deadline');
                if (!watchdog.connected) throw browserError('startup', 'Chromium watchdog lost its IPC lease');
            } catch (error) {
                if (watchdog.connected) watchdog.disconnect();
                if (watchdog.exitCode === null && watchdog.signalCode === null) watchdog.kill('SIGKILL');
                throw error;
            }
        }
        if (!remaining(activeDeadline)) throw browserError('startup', 'Owned Chromium startup deadline expired before spawn');
        browser = spawn(executable, ['--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
            '--disable-background-networking', '--disable-extensions', '--disable-component-update',
            '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--remote-debugging-pipe',
            '--user-data-dir=' + profile, 'about:blank'], {windowsHide: true, stdio: ['ignore', 'pipe', 'pipe', 'pipe', 'pipe'],
            env: {...process.env, ...(process.platform === 'linux' ? {
                XDG_CACHE_HOME: profile, XDG_CONFIG_HOME: profile, [chromiumOwnerVariable]: marker,
            } : {})}});
        // Stay in the PHP audit child's process group so its watchdog owns the fallback.
        processOwnership.set(browser, {identity: null, profile: resolvedProfile, marker});
        browser.stdout.on('data', data => { output = (output + data).slice(-2000); });
        browser.stderr.on('data', data => { errors = (errors + data).slice(-2000); });
        // The direct process's exit is independent of every stdio stream's close.
        browserExit = new Promise((resolve, reject) => {
            browser.once('exit', resolve);
            browser.on('error', reject);
        });
        browserExit.catch(() => {});
        const stopIfActive = error => {
            if (['spawning', 'transport-connecting', 'protocol-ready', 'target-attached', 'navigation-ready', 'running'].includes(stage)) {
                transport?.abort(error, 'process-exit');
            }
        };
        browser.once('exit', (code, signal) =>
            stopIfActive(browserError(browserVersion ? 'transport' : 'startup',
                'Owned Chromium process exited during ' + stage + ' (' + (signal ?? code) + ')')));
        browser.on('error', () => stopIfActive(browserError('spawn', 'Owned Chromium process emitted an error')));
        watchdog?.once('exit', () => stopIfActive(browserError('cleanup', 'Owned Chromium watchdog exited before finalization')));

        browser.once('close', () => { stdioClosed = true; });
        const spawned = new Promise((resolve, reject) => {
            browser.once('spawn', resolve);
            browser.once('error', reject);
        });
        spawned.catch(() => {});
        let requireFixtureOrigin = false;
        transport = openDevToolsPipe(browser.stdio[3], browser.stdio[4], message => {
            try { telemetry.observe(message, Boolean(attachedSession && message.sessionId === attachedSession)); }
            catch { /* Optional observations cannot replace a fixture assertion. */ }
            // Observe committed main-frame navigation even with an out-of-band result reader.
            if (message.sessionId === attachedSession && message.method === 'Page.frameNavigated') {
                const frame = message.params?.frame;
                if (frame && !frame.parentId) {
                    documentGeneration++;
                    if (requireFixtureOrigin && (!URL.canParse(frame.url)
                        || new URL(frame.url).origin !== fixtureUrl.origin || frame.unreachableUrl)) {
                        throw browserError('navigation', 'Owned Chromium main frame navigated outside the fixture origin');
                    }
                }
            }
            if (message.method === 'Runtime.exceptionThrown' && typeof options.onRuntimeException === 'function') {
                const detail = message.params?.exceptionDetails;
                const reason = String(detail?.exception?.description || detail?.text || 'Unhandled fixture exception').split('\n')[0].slice(0, 1200);
                try { options.onRuntimeException(reason); } catch { /* Diagnostics cannot replace the fixture outcome. */ }
            }
        }, (method, state) => { protocolFailure = {method, state}; });
        try {
            await withTimeout(spawned, remaining(startupDeadline), 'Owned Chromium spawn deadline');
        } catch (error) {
            error.browserFailureCategory = error.code === 'ENOENT' ? 'dependency' : 'spawn';
            throw error;
        }
        ownedSnapshot = await captureOwnedProcessTree(browser, true, startupDeadline);
        await transition('transport-connecting');
        phase = 'protocol';
        const version = await command('Browser.getVersion');
        if (typeof version.product !== 'string' || !version.product) {
            throw browserError('protocol', 'Owned Chromium did not report its browser version');
        }
        browserVersion = sanitizeBrowserEvidence(String(version.product ?? '').slice(0, 120), resolvedProfile);
        // Keep a full bounded readiness window after a late real CDP response (#637).
        activeDeadline = Math.min(workDeadline, Math.max(startupDeadline, performance.now() + protocolRequestTimeoutMs));
        await transition('protocol-ready');
        let target;
        while (remaining(activeDeadline)) {
            const {targetInfos} = await command('Target.getTargets');
            target = targetInfos.find(info => info.type === 'page' && info.url === 'about:blank');
            if (target) break;
            await new Promise(resolve => setTimeout(resolve, Math.min(navigationPollIntervalMs, remaining(activeDeadline))));
        }
        if (!target) throw browserError('protocol-timeout', 'Owned Chromium target did not appear before its readiness deadline');
        const {sessionId} = await command('Target.attachToTarget', {targetId: target.targetId, flatten: true});
        attachedSession = sessionId;
        await transition('target-attached');
        const readPageValue = expression => readOwnedBrowserValue(
            (method, params) => command(method, params, sessionId),
            expression, target.targetId, fixtureUrl.origin,
        );
        await command('Page.enable', {}, sessionId);
        await command('Runtime.enable', {}, sessionId);
        if (options.viewport) {
            const {width, height} = options.viewport;
            if (!Number.isSafeInteger(width) || width < 320 || width > 3840
                || !Number.isSafeInteger(height) || height < 240 || height > 2160) {
                throw new Error('Owned Chromium viewport must use bounded positive CSS pixels');
            }
            await command('Emulation.setDeviceMetricsOverride', {
                width, height, deviceScaleFactor: 1, mobile: false,
            }, sessionId);
        }
        if (options.safeAreaInsets) {
            try {
                await command('Emulation.setSafeAreaInsetsOverride', {
                    insets: options.safeAreaInsets,
                }, sessionId);
            } catch (error) {
                if (error instanceof Error && error.protocolCode === -32601) {
                    throw new Error('Owned Chromium does not support the experimental Emulation.setSafeAreaInsetsOverride command required by this fixture');
                }
                throw error;
            }
        }
        if (options.touchEmulation) {
            await command('Emulation.setTouchEmulationEnabled', {enabled: true, maxTouchPoints: 1}, sessionId);
        }
        // Keep native focus and :focus-visible behavior available in this owned headless page.
        await command('Emulation.setFocusEmulationEnabled', {enabled: true}, sessionId);
        if (options.clipboardAccess === true) {
            await command('Browser.grantPermissions', {
                origin: fixtureUrl.origin,
                permissions: ['clipboardReadWrite', 'clipboardSanitizedWrite'],
            });
        }
        if (options.downloadName !== undefined) {
            await withTimeout(mkdir(downloadsDirectory), remaining(activeDeadline), 'Owned Chromium download directory deadline');
            await command('Browser.setDownloadBehavior', {behavior: 'allow', downloadPath: downloadsDirectory});
        }
        // One explicit navigation avoids command-line startup stalls and never
        // reloads an already-running authenticated workflow.
        try { telemetry.sendStart(advisoryCommand, activeDeadline, workDeadline); }
        catch { /* Optional setup cannot delay navigation. */ }
        phase = 'navigation';
        telemetry.mark('navigate', elapsed());
        requireFixtureOrigin = true;
        const navigation = await command('Page.navigate', {url}, sessionId);
        if (navigation.errorText) throw new Error('Owned fixture navigation failed');
        // Page.navigate returns before the loopback document replaces about:blank in this target.
        const navigationDeadline = activeDeadline;
        let fixtureDocumentReady = false;
        while (performance.now() < navigationDeadline) {
            const documentState = await readPageValue(
                '({origin:location.origin,readyState:document.readyState})',
            );
            if (documentState?.origin === fixtureUrl.origin && documentState.readyState !== 'loading') {
                fixtureDocumentReady = true;
                break;
            }
            await new Promise(resolve => setTimeout(resolve, Math.min(navigationPollIntervalMs, remaining(navigationDeadline))));
        }
        if (!fixtureDocumentReady) throw new Error('Owned loopback fixture document did not become interactive before the protocol readiness deadline');
        for (const [pid, started] of await captureOwnedProcessTree(browser, true, activeDeadline)) {
            ownedSnapshot.set(pid, started);
        }
        telemetry.baseline(advisoryCommand, activeDeadline, () => documentGeneration);
        await transition('navigation-ready');
        await transition('running');
        if (options.interact) {
            phase = 'interaction';
            telemetry.mark('interaction-start', elapsed());
            activeDeadline = Math.min(workDeadline, performance.now() + interactionBudget);
            // Document focus emulation does not itself activate the browser tab;
            // native fullscreen is granted only to the active WebContents.
            await command('Page.bringToFront', {}, sessionId);
            /**
             * Evaluate a page expression and return its structured by-value result.
             * @param {string} expression Expression evaluated in the owned fixture page.
             * @returns {Promise<BrowserJsonValue|undefined>} JSON-compatible result value, or undefined when DevTools omits the value.
             */
            function evaluate(expression) {
                return command('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true}, sessionId)
                    .then(browserEvaluationResult);
            }

            /**
             * Capture the owned document or visible viewport through its existing session.
             * @param {{fullPage?:boolean}} options Full document by default; false keeps native fullscreen capture inside the visible viewport.
             * @returns {Promise<string>} Base64 PNG image bytes; missing CSS layout metrics or image data rejects instead of returning incomplete evidence.
             */
            async function captureScreenshot(options = {}) {
                const metrics = await command('Page.getLayoutMetrics', {}, sessionId);
                const bounds = metrics.cssContentSize;
                const viewport = await evaluate('({width:innerWidth,height:innerHeight})');
                if (!bounds || !['x', 'y', 'width', 'height'].every(key => Number.isFinite(bounds[key]))
                    || bounds.width <= 0 || bounds.height <= 0 || !viewport
                    || !Number.isFinite(viewport.width) || viewport.width <= 0
                    || !Number.isFinite(viewport.height) || viewport.height <= 0) {
                    throw new Error('Owned Chromium screenshot requires valid CSS content bounds');
                }
                // Scrollable content excludes a classic scrollbar. Include the existing
                // window dimensions so screenshot width still matches the tested viewport.
                const fullPage = options.fullPage !== false;
                const captured = await command('Page.captureScreenshot', {
                    format: 'png', fromSurface: true, captureBeyondViewport: fullPage,
                    // Without a clip CDP captures the current visible viewport,
                    // including scroll offsets; x/y = 0 would mean document origin.
                    ...(fullPage ? {
                        clip: {
                            x: bounds.x, y: bounds.y,
                            width: Math.ceil(Math.max(bounds.width, viewport.width)),
                            height: Math.ceil(Math.max(bounds.height, viewport.height)),
                            scale: 1,
                        },
                    } : {}),
                }, sessionId);
                if (typeof captured.data !== 'string' || captured.data.length === 0) {
                    throw new Error('Owned Chromium returned no PNG screenshot evidence');
                }
                return captured.data;
            }

            /**
             * Dispatch one native mouse input event in viewport CSS pixels, using the left button by default for press/release and forwarding optional event fields when supplied.
             * @param {'mouseMoved'|'mousePressed'|'mouseReleased'} type DevTools mouse event phase.
             * @param {number} x Horizontal viewport coordinate in CSS pixels.
             * @param {number} y Vertical viewport coordinate in CSS pixels.
             * @param {number} buttons Active mouse-button bit mask after this event.
             * @param {number} [clickCount] Optional positive native click-sequence count; movement omits it unless explicitly supplied.
             * @param {BrowserMouseInputOptions} [inputOptions={}] Optional native button and non-negative keyboard-modifier bit mask; movement omits button unless explicitly supplied.
             * @returns {Promise<void>} Resolves after Chromium accepts the input event.
             */
            function mouse(type, x, y, buttons, clickCount, inputOptions = {}) {
                const params = {type, x, y, buttons};
                if (inputOptions.modifiers !== undefined) {
                    if (!Number.isInteger(inputOptions.modifiers) || inputOptions.modifiers < 0) {
                        throw new Error('Owned Chromium mouse modifiers must be a non-negative integer when supplied');
                    }
                    params.modifiers = inputOptions.modifiers;
                }
                if (type === 'mousePressed' || type === 'mouseReleased' || inputOptions.button !== undefined) {
                    params.button = inputOptions.button ?? 'left';
                    if (!['left', 'middle', 'right'].includes(params.button)) {
                        throw new Error('Owned Chromium mouse button must be left, middle or right');
                    }
                }
                if (clickCount !== undefined) {
                    if (!Number.isInteger(clickCount) || clickCount < 1) {
                        throw new Error('Owned Chromium mouse clickCount must be a positive integer when supplied');
                    }
                    params.clickCount = clickCount;
                }
                return command('Input.dispatchMouseEvent', params, sessionId).then(() => {});
            }

            /**
             * Dispatch one native wheel input event in viewport CSS pixels.
             * @param {number} x Horizontal viewport coordinate in CSS pixels.
             * @param {number} y Vertical viewport coordinate in CSS pixels.
             * @param {number} deltaX Horizontal wheel delta in CSS pixels.
             * @param {number} deltaY Vertical wheel delta in CSS pixels.
             * @returns {Promise<void>} Resolves after Chromium accepts the wheel event.
             */
            function wheel(x, y, deltaX, deltaY) {
                return command('Input.dispatchMouseEvent', {
                    type: 'mouseWheel', x, y, deltaX, deltaY,
                }, sessionId).then(() => {});
            }

            /**
             * Dispatch one native keyboard phase to the owned page with DOM identity and Windows virtual-key metadata.
             * @param {'keyDown'|'keyUp'} type DevTools keyboard event phase used for both halves of activation.
             * @param {string} key Fixture key token; Space maps to DOM key ' ' and code 'Space', Tab/Enter/Space/Escape map to virtual-key codes 9/13/32/27, and keyDown sends text for Enter/Space.
             * @param {number} [modifiers=0] Optional non-negative DevTools keyboard modifier bit mask; zero sends no modifier bits.
             * @returns {Promise<void>} Resolves after Chromium accepts the key event.
             */
            function key(type, key, modifiers = 0) {
                const params = {
                    type,
                    key: key === 'Space' ? ' ' : key,
                    code: key === 'Space' ? 'Space' : key,
                    windowsVirtualKeyCode: key === 'Tab' ? 9 : key === 'Enter' ? 13
                        : key === 'Space' ? 32 : key === 'Escape' ? 27 : 0,
                    ...(modifiers ? {modifiers} : {}),
                };
                if (type === 'keyDown' && (key === 'Enter' || key === 'Space')) {
                    params.text = key === 'Enter' ? '\r' : ' ';
                    params.unmodifiedText = params.text;
                }
                return command('Input.dispatchKeyEvent', params, sessionId).then(() => {});
            }

            /**
             * Dispatch one native emulated touch-contact phase in viewport CSS pixels.
             * @param {'touchStart'|'touchMove'|'touchEnd'|'touchCancel'} type DevTools touch phase.
             * @param {number} x Horizontal contact coordinate; ignored for terminal phases.
             * @param {number} y Vertical contact coordinate; ignored for terminal phases.
             * @param {number} [id=1] Stable contact identity shared by the phases of one gesture.
             * @returns {Promise<void>} Resolves after Chromium accepts the touch input.
             */
            function touch(type, x, y, id = 1) {
                const params = {type, touchPoints: []};
                if (type === 'touchStart' || type === 'touchMove') {
                    params.touchPoints = [{x, y, id, radiusX: 1, radiusY: 1, force: 1}];
                }
                return command('Input.dispatchTouchEvent', params, sessionId).then(() => {});
            }

            /**
             * Change the owned page's CSS viewport and optional screen orientation.
             * @param {BrowserViewport} viewport Bounded CSS-pixel dimensions and optional orientation metadata.
             * @returns {Promise<void>} Resolves after Chromium applies the viewport emulation.
             */
            function setViewport(viewport) {
                const orientations = {
                    portraitPrimary: 0,
                    portraitSecondary: 180,
                    landscapePrimary: 90,
                    landscapeSecondary: 270,
                };
                if (!viewport || !Number.isSafeInteger(viewport.width) || viewport.width < 320 || viewport.width > 3840
                    || !Number.isSafeInteger(viewport.height) || viewport.height < 240 || viewport.height > 2160) {
                    throw new Error('Owned Chromium viewport must use bounded positive CSS pixels');
                }
                const params = {width: viewport.width, height: viewport.height, deviceScaleFactor: 1, mobile: false};
                if (viewport.orientation !== undefined) {
                    if (!viewport.orientation || !Object.hasOwn(orientations, viewport.orientation.type)
                        || viewport.orientation.angle !== orientations[viewport.orientation.type]) {
                        throw new Error('Owned Chromium orientation must use a matching primary or secondary screen angle');
                    }
                    params.screenOrientation = viewport.orientation;
                }
                return command('Emulation.setDeviceMetricsOverride', params, sessionId).then(() => {});
            }

            /**
             * Set the emulated visual viewport page scale independently of browser UI zoom.
             * @param {number} scale Positive visual-viewport scale from 0.25 through 4.
             * @returns {Promise<void>} Resolves after Chromium applies the page-scale emulation.
             */
            function setVisualViewportScale(scale) {
                if (typeof scale !== 'number' || !Number.isFinite(scale) || scale < 0.25 || scale > 4) {
                    throw new Error('Owned Chromium visual viewport scale must be finite and from 0.25 through 4');
                }
                return command('Emulation.setPageScaleFactor', {pageScaleFactor: scale}, sessionId).then(() => {});
            }

            /**
             * Apply Chromium media feature overrides to the owned target.
             * @param {Array<{name:string,value:string}>} features CSS media feature names and values.
             * @returns {Promise<void>} Resolves after Chromium updates the emulation.
             */
            function setMediaFeatures(features) {
                return command('Emulation.setEmulatedMedia', {features}, sessionId).then(() => {});
            }
            await withTimeout(transport.watch(options.interact({evaluate, readPage: readPageValue, captureScreenshot, mouse, wheel, key, setViewport, setMediaFeatures, setVisualViewportScale, signal: workAbort.signal,
                ...(options.touchEmulation ? {touch} : {})})), remaining(activeDeadline), 'Owned browser interaction deadline');
        }
        if (options.interact) telemetry.mark('interaction-end', elapsed());
        phase = 'result';
        telemetry.mark('result-start', elapsed());
        activeDeadline = Math.min(workDeadline, performance.now() + resultBudget);
        const deadline = activeDeadline;
        let lastCheckpoint = performance.now();
        while (remaining(deadline)) {
            transport.assertUsable();
            const observed = options.readResult
                ? await withTimeout(transport.watch(options.readResult(workAbort.signal)), remaining(deadline), 'Fixture result read deadline')
                : String(await readPageValue('document.getElementById("results")?.textContent || ""') || '');
            if (remaining(deadline) && /^BROWSER FAIL\b/.test(observed)) {
                fixtureResult = observed;
                assertionOutcome = 'fail';
                break;
            }
            transport.assertUsable();
            fixtureResult = observed;
            if (!remaining(deadline)) {
                fixtureResult = '';
                break;
            }
            if (/^BROWSER (PASS|FAIL)\b/.test(fixtureResult)) break;
            if (performance.now() - lastCheckpoint >= checkpointTimeoutMs) {
                await checkpoint('in_progress');
                lastCheckpoint = performance.now();
            }
            await new Promise(resolve => setTimeout(resolve, Math.min(fixtureResultPollMs, remaining(deadline))));
        }
        if (!/^BROWSER (PASS|FAIL)\b/.test(fixtureResult)) {
            // Optional diagnostics use only unspent active budget and cannot replace the timeout.
            activeDeadline = Math.min(workDeadline, performance.now() + protocolRequestTimeoutMs);
            if (remaining(activeDeadline) && typeof options.timeoutExpression === 'string') {
                try {
                    const response = await command('Runtime.evaluate', {
                        expression: options.timeoutExpression, returnByValue: true,
                    }, sessionId);
                    const value = browserEvaluationResult(response);
                    timeoutDetail = typeof value === 'string' ? value.slice(0, 500) : '';
                } catch { /* Keep the established result deadline as the primary outcome. */ }
            }
            throw browserError('timeout', 'Fixture deadline expired without a terminal result');
        }
        if (assertionOutcome !== 'fail') transport.assertUsable();
        assertionOutcome = /^BROWSER PASS\b/.test(fixtureResult) ? 'pass' : 'fail';
        telemetry.mark('result-observed', elapsed());
        if (options.downloadName !== undefined && assertionOutcome === 'pass') {
            activeDeadline = Math.min(workDeadline, performance.now() + protocolRequestTimeoutMs);
            download = await withTimeout(readFile(path.join(downloadsDirectory, options.downloadName), 'utf8'),
                remaining(activeDeadline), 'Owned Chromium download read deadline');
        }
        if (assertionOutcome === 'fail') {
            failureEvidence = {
                category: 'application', phase: 'result', cdp: protocolFailure,
                process_exit: browser.exitCode, process_signal: browser.signalCode,
            };
        } else transport.assertUsable();
        await transition('fixture-result');
    } catch (error) {
        primaryFailure = error instanceof Error ? error : new Error(String(error));
        failureEvidence = {
            category: browserFailureCategory(primaryFailure, phase), phase, cdp: protocolFailure,
            process_exit: browser?.exitCode ?? null, process_signal: browser?.signalCode ?? null,
        };
        await transition('failed');
    } finally {
        try {
            const samplingDeadline = attachedSession ? Math.min(activeDeadline, workDeadline) : performance.now();
            await telemetry.finish(advisoryCommand, samplingDeadline, () => documentGeneration);
        } catch { /* Telemetry is advisory even when the CDP session is already unavailable. */ }
        await cleanup();
    }
    const error = primaryFailure ?? cleanupFailure;
    if (failureEvidence) {
        console.log('BROWSER FAILURE ' + JSON.stringify({
            ...failureEvidence, process_exit: browser?.exitCode ?? null, process_signal: browser?.signalCode ?? null,
            cleanup_category: cleanupFailure?.browserFailureCategory ?? null, process_settled: Number(processSettled),
            checkpoint: path.basename(checkpointPath),
        }));
    }
    if (error) {
        error.browserFailureCategory = failureEvidence.category;
        error.message = '[' + failureEvidence.category + '] ' + error.message
            + '\nBrowser fixture evidence: ' + JSON.stringify({...evidence(), checkpoint: checkpointPath});
        throw error;
    }
    return {result: fixtureResult, exitCode: browser.exitCode, timeoutDetail, download};
}

/**
 * Tag a fixture error with its owning cause before later events can obscure it.
 * @param {string} category Stable browser failure category.
 * @param {string} message Bounded description of the failed operation.
 * @returns {Error} Categorized browser failure.
 */
function browserError(category, message) {
    return Object.assign(new Error(message), {browserFailureCategory: category});
}

/**
 * Own Chromium's ASCIIZ protocol on the child-only read/write descriptors.
 * @param {import('node:stream').Duplex|null} writer Parent end of the browser's fd 3.
 * @param {import('node:stream').Duplex|null} reader Parent end of the browser's fd 4.
 * @param {function({method:string,params?:Record<string,unknown>,sessionId?:string}):void} notify Owned session event receiver.
 * @param {function(string|null,string):void} observe Sanitized method and failure checkpoint receiver.
 * @param {{now:function():number,schedule:function(function():void,number):ReturnType<typeof setTimeout>,clear:function(ReturnType<typeof setTimeout>):void}} [clock] Monotonic time and timer operations, injectable for deterministic ordering tests.
 * @returns {{send:function(string,Record<string,unknown>,string|undefined,number,boolean=):Promise<Record<string,unknown>>,usable:function():boolean,assertUsable:function():void,watch:function(Promise<unknown>):Promise<unknown>,abort:function(Error,string):void,cancelPending:function(Error):void,dispose:function():void}} Bounded command and cancellation owner.
 */
export function openDevToolsPipe(writer, reader, notify, observe,
    clock = {now: () => performance.now(), schedule: setTimeout, clear: clearTimeout}) {
    const pending = new Map();
    const watchers = new Set();
    const utf8 = new TextDecoder('utf-8', {fatal: true});
    let sequence = 0;
    let chunks = [];
    let frameSize = 0;
    let failure = null;
    const cancelPending = (error, arbitrateDeadline = false) => {
        for (const request of pending.values()) {
            clock.clear(request.timer);
            if (arbitrateDeadline && clock.now() >= request.deadline) request.expire();
            else request.reject(error);
        }
        pending.clear();
    };
    const fail = (error, state) => {
        if (failure) return;
        failure = error;
        observe(pending.values().next().value?.method ?? null, state);
        cancelPending(error, true);
        for (const reject of watchers) reject(error);
        watchers.clear();
    };
    const onEof = () => fail(browserError(frameSize ? 'protocol' : 'transport',
        frameSize ? 'Owned Chromium returned a truncated DevTools frame' : 'Owned Chromium DevTools pipe closed'), 'eof');
    const onError = error => fail(browserError('transport',
        'Owned Chromium DevTools pipe failed (' + (error?.code ?? 'stream error') + ')'), 'stream-error');
    const onData = chunk => {
        for (let offset = 0; offset < chunk.length && !failure;) {
            const delimiter = chunk.indexOf(0, offset);
            const end = delimiter < 0 ? chunk.length : delimiter;
            frameSize += end - offset;
            if (frameSize > protocolFrameLimitBytes) {
                fail(browserError('protocol', 'Owned Chromium DevTools frame exceeded its size bound'), 'frame-limit');
                return;
            }
            chunks.push(chunk.subarray(offset, end));
            if (delimiter < 0) return;
            try {
                const message = JSON.parse(utf8.decode(Buffer.concat(chunks, frameSize)));
                if (!message || typeof message !== 'object' || Array.isArray(message)) throw new Error('Invalid CDP object');
                if (!Object.hasOwn(message, 'id')) {
                    if (typeof message.method !== 'string') throw new Error('Missing CDP event method');
                    notify(message);
                } else {
                    const response = message.error ?? message.result;
                    if (!Number.isSafeInteger(message.id) || message.id <= 0
                        || Object.hasOwn(message, 'error') === Object.hasOwn(message, 'result')
                        || !response || typeof response !== 'object' || Array.isArray(response)) {
                        throw new Error('Invalid CDP response');
                    }
                    const request = pending.get(message.id);
                    if (request) {
                        pending.delete(message.id);
                        clock.clear(request.timer);
                        // The deadline instant belongs to expiration even if the response
                        // callback runs before the timer callback in the same turn.
                        if (clock.now() >= request.deadline) {
                            request.expire();
                        } else if (message.sessionId !== request.sessionId) {
                            const error = browserError('protocol', 'Unexpected CDP response session');
                            request.reject(error);
                            throw error;
                        } else if (message.error) {
                            const detail = typeof message.error.message === 'string' ? message.error.message : 'unknown protocol error';
                            if (!request.advisory) observe(request.method, 'command-error');
                            const error = new Error('Owned Chromium DevTools ' + request.method + ' failed: ' + detail);
                            error.protocolCode = message.error.code;
                            request.reject(error);
                        } else request.resolve(message.result);
                    }
                }
            } catch (error) {
                fail(error.browserFailureCategory ? error
                    : browserError('protocol', 'Owned Chromium returned malformed DevTools protocol data'),
                error.browserFailureCategory === 'navigation' ? 'unexpected-navigation' : 'invalid-frame');
            } finally {
                chunks = [];
                frameSize = 0;
            }
            offset = delimiter + 1;
        }
    };
    writer?.on('error', onError);
    writer?.once('close', onEof);
    reader?.on('error', onError);
    reader?.on('data', onData);
    reader?.once('end', onEof);
    reader?.once('close', onEof);
    if (!writer?.writable || !reader?.readable) {
        fail(browserError('transport', 'Owned Chromium DevTools descriptors are unavailable'), 'unavailable');
    }
    return {
        usable: () => !failure && writer.writable && reader.readable,
        assertUsable: () => { if (failure) throw failure; },
        watch: async operation => {
            let rejectWatch;
            try {
                return await Promise.race([operation, new Promise((resolve, reject) => {
                    rejectWatch = reject;
                    if (failure) reject(failure);
                    else watchers.add(reject);
                })]);
            } finally {
                watchers.delete(rejectWatch);
            }
        },
        send: (method, params, sessionId, deadline, advisory = false) => {
            if (failure) return Promise.reject(failure);
            const id = ++sequence;
            // The single bootstrap request includes browser startup. Later
            // protocol commands use the independent per-command bound.
            const started = clock.now();
            const commandDeadline = method === 'Browser.getVersion' ? deadline
                : Math.min(deadline, started + protocolRequestTimeoutMs);
            const deadlineError = () => {
                if (!advisory) observe(method, 'deadline');
                const expression = typeof params.expression === 'string'
                    ? params.expression.replace(/\s+/g, ' ').slice(0, protocolFailureContextLength)
                    : '';
                return browserError('protocol-timeout', 'Owned Chromium protocol timeout during ' + method
                    + (expression ? ' (page evaluation `' + expression + '`)' : ''));
            };
            if (started >= commandDeadline) return Promise.reject(deadlineError());
            return new Promise((resolve, reject) => {
                const frame = JSON.stringify({id, method, params, sessionId}) + '\0';
                if (writer.writableLength + Buffer.byteLength(frame) > protocolFrameLimitBytes) {
                    reject(browserError('transport', 'Owned Chromium DevTools write queue exceeded its size bound'));
                    return;
                }
                const expire = () => reject(deadlineError());
                const request = {resolve, reject, timer: null, method, sessionId, deadline: commandDeadline, expire, advisory};
                const onDeadline = () => {
                    if (!pending.has(id)) return;
                    const left = commandDeadline - clock.now();
                    if (left > 0) request.timer = clock.schedule(onDeadline, Math.ceil(left));
                    else if (pending.delete(id)) expire();
                };
                pending.set(id, request);
                request.timer = clock.schedule(onDeadline, Math.max(0, Math.ceil(commandDeadline - clock.now())));
                try { writer.write(frame, error => { if (error) onError(error); }); }
                catch (error) { onError(error); }
            });
        },
        abort: fail,
        cancelPending,
        dispose: () => {
            fail(browserError('transport', 'Owned Chromium fixture ended'), 'disposed');
            // Keep the error observer through stream destruction, including delayed write failures.
            for (const stream of [writer, reader]) {
                stream?.removeListener('close', onEof);
                if (stream?.closed) stream.removeListener('error', onError);
                else stream?.once('close', () => stream.removeListener('error', onError));
                stream?.destroy();
            }
            reader?.removeListener('data', onData);
            reader?.removeListener('end', onEof);
            chunks = [];
            frameSize = 0;
        },
    };
}

/**
 * Resolve or reject a promise after a named bound without leaving its timeout active.
 * @param {Promise<unknown>} operation Owned cleanup operation.
 * @param {number} timeoutMs Maximum wait in milliseconds.
 * @param {string} label Sanitized operation label for the failure.
 * @returns {Promise<unknown>} Operation result, or a deadline error.
 */
function withTimeout(operation, timeoutMs, label) {
    let timer;
    return Promise.race([operation, new Promise((resolve, reject) => {
        timer = setTimeout(() => {
            const error = new Error(label + ' after ' + timeoutMs + 'ms');
            error.browserDeadlineExpired = true;
            reject(error);
        }, Math.ceil(timeoutMs));
    })]).finally(() => clearTimeout(timer));
}

/**
 * Capture exact child and descendant identities without leaving the audit process group.
 * @param {import('node:child_process').ChildProcess|undefined} browser Exact child returned by spawn.
 * @param {boolean} [ownedChromium=false] Whether the shared fixture owns this browser and its profile.
 * @param {number} [deadline] Absolute monotonic bound for process discovery.
 * @returns {Promise<Map<number,string>>} Live owned processes paired with their OS creation identities.
 */
export async function captureOwnedProcessTree(browser, ownedChromium = false,
    deadline = performance.now() + browserForcedCloseTimeoutMs) {
    const owned = new Map();
    if (!browser || browser.pid === undefined) return owned;
    const table = await readProcessTable(deadline);
    const rootProcess = table.get(browser.pid);
    const rootRunning = browser.exitCode === null && browser.signalCode === null;
    const ownership = processOwnership.get(browser) ?? {identity: null, profile: null, marker: null};
    if (!ownership.identity && rootProcess && rootRunning) {
        ownership.identity = rootProcess.startTime;
        processOwnership.set(browser, ownership);
    }
    const identity = ownership.identity;
    const originalRoot = identity && (!rootProcess || rootProcess.startTime === identity);
    if (originalRoot && rootProcess?.live) owned.set(browser.pid, identity);
    // Windows preserves ParentProcessId after exit. Reject reused parent PIDs and
    // older processes whose numeric parent PID was occupied by a different owner.
    const windows = process.platform === 'win32';
    const parents = new Map(originalRoot && (rootProcess || (windows && ownedChromium)) ? [[browser.pid, identity]] : []);
    // A renderer or crash handler may be reparented before the exit event.
    // The unique inherited marker and original start ticks identify late Linux
    // children even when their command line has no browser profile argument.
    if (ownedChromium && ownership.profile && !rootRunning && process.platform === 'linux') {
        for (const [pid, started] of await linuxChromiumProcesses(table, ownership.profile, ownership.marker, deadline, identity, true)) {
            parents.set(pid, started);
        }
    }
    for (const [parentPid, started] of parents) {
        for (const [pid, entry] of table) {
            if (entry.parentPid === parentPid && !parents.has(pid) && (!windows || entry.startTime >= started)) {
                parents.set(pid, entry.startTime);
            }
        }
    }
    for (const [pid, started] of parents) if (table.get(pid)?.live) owned.set(pid, started);
    return owned;
}

/**
 * Find live Linux processes with the fixture's private inherited identity.
 * @param {Map<number,{parentPid:number,startTime:string,live:boolean}>} table Captured Linux process table.
 * @param {string} profile Exact disposable profile path.
 * @param {string|null} marker Child-only environment lease.
 * @param {number} deadline Monotonic deadline for the process inspection.
 * @param {string|null} [minimumStart=null] Browser root creation counter when known.
 * @param {boolean} [allowProfileArgs=false] Allow the live owner's profile-argument witnesses.
 * @returns {Promise<Map<number,string>>} Exact PID and start ticks for each identified process.
 */
async function linuxChromiumProcesses(table, profile, marker, deadline, minimumStart = null, allowProfileArgs = false) {
    const owned = new Map();
    const lease = chromiumOwnerVariable + '=' + marker;
    const profileArgument = '--user-data-dir=' + profile;
    const crashDatabase = '--database=' + path.join(profile, 'chromium', 'Crash Reports');
    const ownerUid = process.getuid();
    const matching = Promise.all([...table].filter(([, entry]) => entry.live
        && (!minimumStart || BigInt(entry.startTime) >= BigInt(minimumStart))).map(async ([pid, entry]) => {
        try {
            const proc = '/proc/' + pid;
            if ((await stat(proc)).uid !== ownerUid) return;
            if (allowProfileArgs) {
                const args = (await readFile(proc + '/cmdline', 'utf8')).split('\0');
                if (args.includes(profileArgument) || args.includes(crashDatabase)) {
                    owned.set(pid, entry.startTime);
                    return;
                }
            }
            if (!marker) return;
            const environment = await readFile(proc + '/environ', 'utf8');
            if (environment.split('\0').includes(lease)) owned.set(pid, entry.startTime);
        } catch (error) {
            if (!['ENOENT', 'ESRCH', 'EACCES', 'EPERM'].includes(error.code)) throw error;
        }
    }));
    await withTimeout(matching, remaining(deadline), 'Owned Chromium profile provenance deadline');
    return owned;
}

/**
 * Signal only still-live captured process identities after one fresh verification.
 * @param {Map<number,string>} owned Captured process IDs and start identities.
 * @param {'SIGTERM'|'SIGKILL'} name Signal to deliver to the verified process identities.
 * @param {number} deadline Monotonic deadline for verification.
 * @returns {Promise<boolean>} Whether any owned process received the signal.
 */
async function signalChromiumProcesses(owned, name, deadline) {
    let signaled = false;
    for (const pid of [...(await aliveOwnedProcesses(owned, deadline)).keys()].reverse()) {
        try { signaled = process.kill(pid, name) || signaled; }
        catch (error) { if (error?.code !== 'ESRCH') throw error; }
    }
    return signaled;
}

/**
 * Record the live membership of the fixture owner's original Linux process group before browser spawn.
 * @param {number} ownerPid Node fixture owner authenticated by the private IPC channel.
 * @param {number} deadline Monotonic bound for the pre-launch observation.
 * @returns {Promise<{groupId:number,known:Map<number,string>}>} Original process group and pre-launch identities.
 */
export async function observeChromiumLaunchGroup(ownerPid, deadline) {
    const table = await readProcessTable(deadline);
    const groupId = table.get(ownerPid)?.groupId;
    if (!groupId || !table.get(ownerPid)?.live) throw browserError('startup', 'Chromium watchdog lost the launch owner');
    const known = new Map([...table].filter(([, entry]) => entry.live && entry.groupId === groupId)
        .map(([pid, entry]) => [pid, entry.startTime]));
    return {groupId, known};
}

/**
 * Reap Chromium children after the Linux fixture owner disappears.
 * @param {string} profile Exact disposable profile path.
 * @param {string} marker The private inherited environment lease.
 * @param {{groupId:number,known:Map<number,string>}} launchGroup Pre-launch group identities used only to detect unsettled launch.
 * @param {number} deadline Absolute monotonic bound for recovery.
 * @returns {Promise<number>} Number of verified process identities observed during recovery.
 */
export async function recoverAbandonedChromium(profile, marker, launchGroup, deadline) {
    const seen = new Set();
    while (remaining(deadline)) {
        const table = await readProcessTable(deadline);
        const owned = await linuxChromiumProcesses(table, profile, marker, deadline);
        // A fork in the original group can still hold its pre-exec environment.
        // Wait for that identity to resolve, without treating group membership as signal authority.
        const launchInFlight = [...table].some(([pid, entry]) => entry.live && entry.groupId === launchGroup.groupId
            && launchGroup.known.get(pid) !== entry.startTime);
        if (!owned.size && !launchInFlight) return seen.size;
        for (const [pid, started] of owned) seen.add(pid + ':' + started);
        await signalChromiumProcesses(owned, 'SIGKILL', deadline);
        await new Promise(resolve => setTimeout(resolve, Math.min(ownedProcessPollMs, remaining(deadline))));
    }
    throw browserError('cleanup', 'Abandoned Chromium process settlement deadline expired');
}

/**
 * Escalate shutdown against captured process identities and verify their settlement.
 * @param {import('node:child_process').ChildProcess|undefined} browser Exact child returned by spawn.
 * @param {Promise<number|null>|undefined} browserExit Exit observation for Windows escalation.
 * @param {string} [processLabel='owned browser'] Process label used in cleanup diagnostics.
 * @param {Map<number,string>} [snapshot] Pre-shutdown process identities captured before graceful close.
 * @param {number} [deadline] Absolute monotonic bound for escalation and verification.
 * @param {boolean} [ownedChromium=false] Whether the shared fixture owns this browser and its profile.
 * @returns {Promise<boolean>} True when a signal was delivered; false after graceful exit.
 */
export async function terminateOwnedProcessTree(browser, browserExit, processLabel = 'owned browser', snapshot = new Map(),
    deadline = performance.now() + browserGracefulCloseTimeoutMs + browserForcedCloseTimeoutMs, ownedChromium = false) {
    if (!browser || browser.pid === undefined) return false;
    const owned = new Map(snapshot);
    const refresh = async limit => {
        for (const [pid, startTime] of await captureOwnedProcessTree(browser, ownedChromium, limit)) {
            if (!owned.has(pid)) owned.set(pid, startTime);
        }
        return await aliveOwnedProcesses(owned, limit);
    };
    const initial = await refresh(deadline);
    if (!initial.size && browserStopped(browser)) return false;
    let signaled = false;
    if (process.platform !== 'win32') {
        signaled = await signalChromiumProcesses(initial, 'SIGTERM', deadline);
        const termDeadline = Math.min(deadline, performance.now() + browserGracefulCloseTimeoutMs);
        if (await waitForOwnedProcesses(owned, browser, termDeadline) && !(await refresh(deadline)).size) return signaled;
    }
    signaled = await signalChromiumProcesses(await refresh(deadline), 'SIGKILL', deadline) || signaled;
    if (process.platform === 'win32' && browserExit) {
        await withTimeout(browserExit, remaining(deadline), 'Owned ' + processLabel + ' exit timeout');
    }
    if (!await waitForOwnedProcesses(owned, browser, deadline) || (await refresh(deadline)).size) {
        throw browserError('cleanup', 'Owned ' + processLabel + ' processes remained after forced termination');
    }
    return signaled;
}

/**
 * Read the authoritative process table without treating an observation error as settlement.
 * @param {number} deadline Absolute monotonic deadline for the OS process query.
 * @returns {Promise<Map<number,{parentPid:number,groupId?:number,startTime:string,live:boolean}>>} OS process records keyed by PID.
 */
async function readProcessTable(deadline) {
    const duration = Math.ceil(remaining(deadline));
    if (!duration) {
        const failure = browserError('cleanup', 'Owned Chromium process verification deadline expired');
        failure.browserDeadlineExpired = true;
        throw failure;
    }
    const processes = new Map();
    if (process.platform === 'linux') {
        const scan = readdir('/proc').then(names => Promise.all(names.filter(name => /^\d+$/.test(name)).map(async name => {
            try {
                const stat = await readFile('/proc/' + name + '/stat', 'utf8');
                const fields = stat.slice(stat.lastIndexOf(')') + 2).trim().split(/\s+/);
                if (fields[19]) processes.set(Number(name), {
                    parentPid: Number(fields[1]), groupId: Number(fields[2]), startTime: fields[19], live: fields[0] !== 'Z',
                });
            } catch (error) {
                if (error.code !== 'ENOENT' && error.code !== 'ESRCH') throw error;
            }
        })));
        await withTimeout(scan, duration, 'Owned Chromium Linux process verification deadline');
        return processes;
    }
    const windows = process.platform === 'win32';
    const command = windows ? 'powershell.exe' : 'ps';
    const args = windows
        ? ['-NoProfile', '-NonInteractive', '-Command', 'Get-CimInstance Win32_Process | ForEach-Object { if ($_.CreationDate) { "$($_.ProcessId) $($_.ParentProcessId) $($_.CreationDate.ToUniversalTime().Ticks)" } }']
        : ['-ax', '-o', 'pid=,ppid=,pgid=,lstart=,stat='];
    const output = await new Promise((resolve, reject) => {
        execFile(command, args, {windowsHide: true, timeout: duration, killSignal: 'SIGKILL',
            maxBuffer: protocolFrameLimitBytes, env: {...process.env, LC_ALL: 'C', TZ: 'UTC'}},
        (error, stdout) => {
            if (!error) { resolve(stdout); return; }
            const failure = browserError('cleanup', 'Owned Chromium process query failed: ' + (error.code ?? error.signal ?? 'unknown'));
            if (error.killed) failure.browserDeadlineExpired = true;
            reject(failure);
        });
    });
    for (const line of output.trim().split(/\r?\n/)) {
        const fields = line.trim().split(/\s+/);
        if (windows && fields.length === 3 && fields.every(field => /^\d+$/.test(field))) {
            processes.set(Number(fields[0]), {parentPid: Number(fields[1]), startTime: fields[2], live: true});
        } else if (!windows && fields.length === 9 && fields.slice(0, 3).every(field => /^\d+$/.test(field))) {
            processes.set(Number(fields[0]), {parentPid: Number(fields[1]),
                startTime: fields.slice(3, 8).join(' '), live: !fields[8].startsWith('Z')});
        } else {
            throw browserError('cleanup', 'Owned Chromium process query returned an invalid row');
        }
    }
    if (!processes.size) throw browserError('cleanup', 'Owned Chromium process query returned no process identities');
    return processes;
}

/**
 * Retain only tracked PIDs whose live creation identities match the original snapshot.
 * @param {Map<number,string>} owned Captured process IDs and original creation identities.
 * @param {number} deadline Absolute monotonic bound for the observation.
 * @returns {Promise<Map<number,string>>} Verified still-live owned processes.
 */
async function aliveOwnedProcesses(owned, deadline) {
    if (!owned.size) return new Map();
    const processes = await readProcessTable(deadline);
    return new Map([...owned].filter(([pid, startTime]) => {
        const current = processes.get(pid);
        return current?.live && current.startTime === startTime;
    }));
}

/**
 * Observe the exact child's direct exit independently of descriptor closure.
 * @param {import('node:child_process').ChildProcess} browser Spawn-owned process handle.
 * @returns {boolean} Whether the direct child has exited normally or by signal.
 */
function browserStopped(browser) {
    return browser.exitCode !== null || browser.signalCode !== null;
}

/**
 * Check direct exit and verified descendant settlement independently of stream closure.
 * @param {Map<number,string>} owned Process identities captured before termination.
 * @param {import('node:child_process').ChildProcess} browser Exact owned child.
 * @param {number} deadline Monotonic deadline shared with this shutdown phase.
 * @returns {Promise<boolean>} Whether the direct child and captured descendants exited.
 */
async function waitForOwnedProcesses(owned, browser, deadline) {
    while (remaining(deadline)) {
        if (browserStopped(browser)) {
            try {
                if (!(await aliveOwnedProcesses(owned, deadline)).size) return true;
            } catch (error) {
                if (error.browserDeadlineExpired) return false;
                throw error;
            }
        }
        await new Promise(resolve => setTimeout(resolve, Math.min(ownedProcessPollMs, remaining(deadline))));
    }
    return false;
}

/**
 * Attempt graceful shutdown and verify direct and descendant exit independent of the CDP reply.
 * @param {function(string):Promise<Record<string,unknown>>|undefined} command Private DevTools request sender when usable.
 * @param {import('node:child_process').ChildProcess|undefined} browser Exact owned child returned by spawn.
 * @param {Promise<number|null>|undefined} browserExit Exit observation for Windows escalation.
 * @param {Map<number,string>|undefined} snapshot Optional process identities already recorded before shutdown.
 * @param {number} [deadline] Absolute monotonic deadline for process cleanup.
 * @param {function(number):Promise<void>} [onEscalate] Change to the terminating lifecycle phase.
 * @param {function(number):void} [onGraceful] Set the Browser.close command deadline.
 * @param {boolean} [ownedChromium=false] Whether the shared fixture owns this browser and its profile.
 * @returns {Promise<void>} Resolves after graceful settlement; rejects on an abnormal exit or required escalation.
 */
export async function closeOwnedBrowser(command, browser, browserExit, snapshot,
    deadline = performance.now() + browserCleanupTimeoutMs - profileCleanupTimeoutMs,
    onEscalate = async () => {}, onGraceful = () => {}, ownedChromium = false) {
    if (!browser || browser.pid === undefined) return;
    if (!browserShutdowns.has(browser)) {
        browserShutdowns.set(browser, (async () => {
            const gracefulDeadline = Math.min(deadline, performance.now() + browserGracefulCloseTimeoutMs);
            const owned = new Map(snapshot);
            const refresh = async limit => {
                const observed = await captureOwnedProcessTree(browser, ownedChromium, limit);
                for (const [pid, startTime] of observed) if (!owned.has(pid)) owned.set(pid, startTime);
            };
            let gracefulError;
            try {
                await refresh(gracefulDeadline);
                onGraceful(gracefulDeadline);
                // Browser.close may produce an ACK, EOF or neither. Process settlement is the gate.
                if (command && browser.exitCode === null && browser.signalCode === null) {
                    Promise.resolve(command('Browser.close')).catch(error => { gracefulError ??= error; });
                }
                if (await waitForOwnedProcesses(owned, browser, gracefulDeadline)) {
                    await refresh(gracefulDeadline);
                    if (await waitForOwnedProcesses(owned, browser, gracefulDeadline) && browser.exitCode === 0) return;
                }
            } catch (error) {
                gracefulError ??= error;
            }
            await onEscalate(deadline);
            const escalated = await terminateOwnedProcessTree(browser, browserExit, 'Chromium', owned, deadline, ownedChromium);
            // A real exit can win at the boundary, even after the graceful waiter timed out.
            if (!escalated && browser.exitCode === 0) return;
            const detail = escalated ? 'owned processes required escalation' : 'browser exit was ' + (browser.signalCode ?? browser.exitCode);
            const failure = browserError('teardown', 'Owned Chromium graceful shutdown failed: ' + detail
                + (gracefulError ? ' (' + gracefulError.message + ')' : ''));
            failure.ownedProcessSettled = true;
            throw failure;
        })());
    }
    await browserShutdowns.get(browser);
}

/**
 * Return the remaining part of a monotonic deadline, never a negative delay.
 * @param {number} deadline Performance-clock deadline in milliseconds.
 * @returns {number} Remaining milliseconds, or zero when expired.
 */
function remaining(deadline) {
    return Math.max(0, deadline - performance.now());
}

/**
 * Read optional caller-owned progress without allowing diagnostic code to fail the browser journey.
 * @param {function():Record<string,unknown>|undefined} stateReader Optional fixture progress callback.
 * @returns {Record<string,unknown>|null} Bounded JSON-safe progress or null when unavailable.
 */
function readDiagnosticState(stateReader) {
    if (typeof stateReader !== 'function') return null;
    try { return JSON.parse(JSON.stringify(stateReader()).slice(0, 2000)); }
    catch { return {unavailable: true}; }
}

/**
 * Remove endpoint tokens, profile paths and terminal controls from bounded browser diagnostics.
 * @param {string} value Captured browser stderr or output tail.
 * @param {string} profile Exact disposable profile path to redact.
 * @returns {string} Sanitized evidence bounded to the input's final 1500 characters.
 */
function sanitizeBrowserEvidence(value, profile) {
    return String(value).replace(/\x1b\[[0-9;]*m/g, '')
        .replace(/ws:\/\/[^\s]+/gi, '<owned-devtools-endpoint>')
        .replace(/https?:\/\/[^\s]+/gi, '<owned-local-endpoint>')
        .replaceAll(profile, '<owned-profile>')
        .replace(/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/g, '')
        .slice(-1500);
}
