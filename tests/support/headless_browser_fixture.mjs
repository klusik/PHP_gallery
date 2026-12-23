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
import {mkdir, mkdtemp, readFile, readdir, rename, rm, writeFile} from 'node:fs/promises';
import {spawn} from 'node:child_process';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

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
// Scope: one owned browser protocol request and the minimum verified-socket readiness window.
// Consumers: command() and the renderer attachment/document readiness phase.
// Rationale: distinguish transport stalls from the longer fixture state deadline.
const protocolRequestTimeoutMs = 5000;
// Purpose: Bound the WebSocket handshake to the private Chromium endpoint.
// Type: integer.
// Units: milliseconds.
// Scope: one owned DevTools connection attempt.
// Consumers: connectOwnedSocket() startup deadline.
// Rationale: distinguish a listening-but-unusable endpoint from missing endpoint discovery.
const debuggingConnectTimeoutMs = 5000;
// Purpose: Bound one verification request to the profile-reported DevTools port.
// Type: integer.
// Units: milliseconds.
// Scope: one `/json/version` ownership check.
// Consumers: verifyOwnedEndpoint().
// Rationale: reject stale or unrelated local listeners promptly while the overall startup deadline controls retries.
const debuggingEndpointVerificationTimeoutMs = 1000;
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

/**
 * Classify a concrete browser failure while retaining its original error and stack.
 * @param {unknown} error Original failure object from the dependency, browser or fixture.
 * @param {'startup'|'protocol'|'application'|'interaction'|'result'|'teardown'} phase Active owning phase when the error escaped.
 * @returns {'dependency'|'startup'|'protocol'|'protocol-timeout'|'application'|'timeout'|'teardown'} Stable diagnostic category, never a success/skip conversion.
 */
export function browserFailureCategory(error, phase) {
    if (error?.code === 'ENOENT' || /Native WebSocket support/.test(String(error?.message))) return 'dependency';
    if (error?.browserFailureCategory === 'application') return 'application';
    if (error?.browserFailureCategory === 'teardown') return 'teardown';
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
 * @param {{readResult?:function():Promise<string>,diagnosticState?:function():Record<string,unknown>,onRuntimeException?:function(string):void,identity?:string,startupTimeoutMs?:number,interactionTimeoutMs?:number,timeoutExpression?:string,timeoutMs?:number,viewport?:{width:number,height:number},safeAreaInsets?:{top:number,right:number,bottom:number,left:number},touchEmulation?:boolean,interact?:function({evaluate:function(string):Promise<BrowserJsonValue|undefined>,readPage:function(string):Promise<BrowserJsonValue|undefined>,captureScreenshot:function({fullPage?:boolean}=):Promise<string>,mouse:function('mouseMoved'|'mousePressed'|'mouseReleased',number,number,number,number=,BrowserMouseInputOptions=):Promise<void>,wheel:function(number,number,number,number):Promise<void>,key:function('keyDown'|'keyUp',string,number=):Promise<void>,touch?:function('touchStart'|'touchMove'|'touchEnd'|'touchCancel',number,number,number,number=):Promise<void>,setViewport:function(BrowserViewport):Promise<void>,setMediaFeatures:function(Array<{name:string,value:string}>):Promise<void>,setVisualViewportScale:function(number):Promise<void>}):Promise<void>}} options Optional owned result reader, sanitized owner identity and phase state, runtime-exception observer, endpoint/handshake, interaction and result deadlines, bounded timeout-diagnostic expression, explicit CSS-pixel viewport, CSS safe-area override, optional touch emulation, and native input interaction. When supplied, safeAreaInsets must give integer CSS-pixel values from 0 through 3840 for every side; the experimental override is applied before navigation and unsupported Chromium builds fail clearly. touchEmulation enables one emulated contact before navigation. Interaction callbacks start after the owned loopback document reaches its interactive state. The evaluator returns a JSON-compatible protocol value or undefined when DevTools omits one. readPage performs a passive read that tolerates only the existing exact owned-navigation transient. captureScreenshot returns base64 PNG bytes for the current full document by default; passing fullPage:false captures only the visible viewport, without navigating or starting another browser. Mouse, wheel and touch helpers dispatch native DevTools input using viewport CSS pixels. The mouse helper accepts optional inputOptions: button defaults to left for press/release and is ignored for movement; modifiers are an optional non-negative DevTools keyboard-modifier bit mask. setViewport updates the emulated CSS viewport and optional screen orientation without claiming a physical device; setMediaFeatures emulates explicit CSS media features for accessibility assertions. setVisualViewportScale emulates page scale for the visual viewport, not browser UI zoom.
 * @param {string} [options.timeoutExpression] Bounded page expression evaluated once after the result deadline to return optional diagnostics capped at 500 characters.
 * @param {boolean} [options.clipboardAccess] Grant native clipboard access to this fixture origin in the disposable browser.
 * @param {string} [options.downloadName] Expected safe basename of one native download confined to the disposable browser profile.
 * @return {Promise<{result:string, exitCode:number|null, timeoutDetail:string, download?:string}>} Fixture marker, owned process exit code, optional bounded timeout diagnostic and requested downloaded UTF-8 bytes.
 */
export async function runHeadlessBrowserFixture(executable, url, profilePrefix, options = {}) {
    if (typeof WebSocket !== 'function') throw new Error('[dependency] Native WebSocket support (Node 22+) is required for browser fixtures');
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
    const cacheRoot = path.join(root, 'cache');
    const profile = await mkdtemp(path.join(cacheRoot, profilePrefix));
    const resolvedProfile = path.resolve(profile);
    const downloadsDirectory = path.join(resolvedProfile, 'downloads');
    let browser;
    let debuggingSocket;
    let browserExit;
    let pendingRequests = new Map();
    let protocolMessageHandler;
    let protocolClosedHandler;
    let output = '';
    let errors = '';
    let phase = 'startup';
    let startupFailure = null;
    let endpointState = 'not-checked';
    let endpointProbe = null;
    let protocolFailure = null;
    let failureEvidence = null;
    let fixtureResult = '';
    let timeoutDetail = '';
    let cleanupFailure = null;
    let primaryFailure = null;
    let checkpointPath = '';
    let ownedProcessSnapshot = new Map();
    let checkpointTimer;
    let checkpointChain = Promise.resolve();
    let activeDeadline = performance.now() + Math.max(1000, Math.min(120000, options.startupTimeoutMs ?? startupTimeoutMs));
    const phaseStartedAt = performance.now();
    const stageEvidence = [];
    const identity = (typeof options.identity === 'string' ? options.identity : profilePrefix)
        .replace(/[^a-zA-Z0-9_.:-]/g, '-').slice(0, 100);
    const writeCheckpoint = (stage, outcome = 'in_progress') => {
        if (!checkpointPath) return Promise.resolve();
        const record = JSON.stringify({schema_version: 1, identity, stage, outcome,
            elapsed_ms: Math.round(performance.now() - phaseStartedAt), result: String(fixtureResult).slice(0, 500),
            cleanup: cleanupFailure ? sanitizeBrowserEvidence(cleanupFailure.message || String(cleanupFailure), resolvedProfile) : null,
            failure: failureEvidence, state: readDiagnosticState(options.diagnosticState),
            stderr_tail: sanitizeBrowserEvidence(errors, resolvedProfile).slice(-1200), stages: stageEvidence}) + '\n';
        checkpointChain = checkpointChain.catch(() => {}).then(async () => {
            const temporaryCheckpoint = checkpointPath + '.tmp';
            await writeFile(temporaryCheckpoint, record);
            await rename(temporaryCheckpoint, checkpointPath);
        });
        return checkpointChain;
    };
    const recordStage = async (stage, outcome = 'observed') => {
        const evidence = {stage, outcome, elapsed_ms: Math.round(performance.now() - phaseStartedAt)};
        // Keep the latest heartbeat without evicting startup evidence during long journeys.
        if (stage === 'result-waiting' && stageEvidence.at(-1)?.stage === stage) {
            stageEvidence[stageEvidence.length - 1] = evidence;
        } else {
            stageEvidence.push(evidence);
        }
        if (stageEvidence.length > 32) stageEvidence.shift();
        console.log('BROWSER PHASE ' + stage);
        await writeCheckpoint(stage, outcome).catch(() => {});
    };

    try {
        // Record actual creation before Chromium writes mutable profile contents.
        await writeFile(path.join(profile, 'cache-owner.json'), JSON.stringify({schema_version: 1,
            producer: 'php_gallery_browser_fixture', directory: path.basename(profile), created_at: Math.floor(Date.now() / 1000)}));
        const diagnosticsRoot = path.join(root, 'cache', 'test-audit');
        await mkdir(diagnosticsRoot, {recursive: true});
        checkpointPath = path.join(diagnosticsRoot, 'browser-fixture-' + path.basename(profile) + '.json');
        await recordStage('profile-created');
        checkpointTimer = setInterval(() => writeCheckpoint(phase).catch(() => {}), fixtureResultPollMs * 10);
        browser = spawn(executable, ['--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
            '--disable-background-networking', '--disable-extensions', '--disable-component-update',
            '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--remote-debugging-port=0',
            '--user-data-dir=' + profile, 'about:blank'], {windowsHide: true,
            env: {...process.env, ...(process.platform === 'linux' ? {XDG_CACHE_HOME: profile, XDG_CONFIG_HOME: profile} : {})}});
        // Preserve only bounded diagnostic tails; fixture results come from the owned DevTools page.
        browser.stdout.on('data', data => { output = (output + data).slice(-2000); });
        browser.stderr.on('data', data => { errors = (errors + data).slice(-2000); });
        browserExit = new Promise(
            /** Observe startup failure or the final exit of this disposable process. @param {(code:number|null)=>void} resolve Browser exit receiver. @param {(error:Error)=>void} reject Spawn failure receiver. @return {void} Registers process-local completion listeners. */
            (resolve, reject) => {
                browser.on('error', reject);
                browser.on('exit', resolve);
            });
        // Observe spawn rejection immediately even while endpoint discovery waits;
        // otherwise a missing executable can produce an unhandled promise failure.
        browserExit.catch(error => { startupFailure = error; });

        const startupBudget = Math.max(1000, Math.min(120000, options.startupTimeoutMs ?? startupTimeoutMs));
        activeDeadline = performance.now() + startupBudget;
        const endpoint = await waitForOwnedEndpoint(profile, () => startupFailure, browser, activeDeadline,
            (state, probe) => { endpointState = state; endpointProbe = probe ?? null; });
        await recordStage('endpoint-discovered');
        debuggingSocket = new WebSocket(endpoint);
        await waitForSocketOpen(debuggingSocket, Math.min(debuggingConnectTimeoutMs, remaining(activeDeadline)));
        await recordStage('websocket-open');
        // A late but verified socket must still have a bounded window to
        // attach its renderer and observe the actual interactive document.
        phase = 'protocol';
        activeDeadline = Math.max(activeDeadline, performance.now() + protocolRequestTimeoutMs);
        let sequence = 0;
        debuggingSocket.addEventListener('message', protocolMessageHandler = event => {
            let message;
            try { message = JSON.parse(event.data); }
            catch {
                for (const pending of pendingRequests.values()) {
                    clearTimeout(pending.timer);
                    pending.reject(new Error('Owned Chromium returned malformed DevTools protocol data'));
                }
                pendingRequests.clear();
                return;
            }
            if (message.method === 'Runtime.exceptionThrown' && typeof options.onRuntimeException === 'function') {
                const detail = message.params?.exceptionDetails;
                const reason = String(detail?.exception?.description || detail?.text || 'Unhandled fixture exception').split('\n')[0].slice(0, 1200);
                try { options.onRuntimeException(reason); } catch { /* Diagnostics cannot replace the fixture outcome. */ }
            }
            const pending = pendingRequests.get(message.id);
            if (!pending) return;
            pendingRequests.delete(message.id);
            clearTimeout(pending.timer);
            if (message.error) {
                const detail = typeof message.error.message === 'string' ? message.error.message : 'unknown protocol error';
                const failure = new Error('Owned Chromium DevTools ' + pending.method + ' failed: ' + detail);
                failure.protocolCode = message.error.code;
                pending.reject(failure);
            }
            else pending.resolve(message.result);
        });
        debuggingSocket.addEventListener('close', protocolClosedHandler = () => {
            for (const pending of pendingRequests.values()) {
                clearTimeout(pending.timer);
                pending.reject(new Error('Owned Chromium debugging socket closed with commands pending'));
            }
            pendingRequests.clear();
        });

        /**
         * Send a bounded request to the private browser session.
         * @param {string} method DevTools command name.
         * @param {Record<string, unknown>} params Command-specific values.
         * @param {string|undefined} sessionId Optional fixture page session.
         * @return {Promise<Record<string, unknown>>} DevTools response payload.
         */
        function command(method, params = {}, sessionId = undefined) {
            if (debuggingSocket.readyState !== WebSocket.OPEN) {
                protocolFailure = {method, state: 'socket-not-open'};
                return Promise.reject(new Error('Owned Chromium debugging socket is not open for ' + method));
            }
            const id = ++sequence;
            return new Promise((resolve, reject) => {
                const timer = setTimeout(() => {
                    pendingRequests.delete(id);
                    protocolFailure = {method, state: 'deadline'};
                    const expression = typeof params.expression === 'string'
                        ? params.expression.replace(/\s+/g, ' ').slice(0, protocolFailureContextLength)
                        : '';
                    const context = method === 'Runtime.evaluate'
                        ? 'page evaluation ' + (expression ? '`' + expression + '`' : '')
                        : method === 'Input.dispatchMouseEvent' || method === 'Input.dispatchKeyEvent'
                            ? 'native ' + String(params.type || 'input') + ' input'
                            : 'browser command';
                    reject(new Error('Owned Chromium protocol timeout during ' + context + ' (' + method + ')'));
                }, Math.max(1, Math.min(protocolRequestTimeoutMs, remaining(activeDeadline))));
                pendingRequests.set(id, {resolve, reject, timer, method});
                try { debuggingSocket.send(JSON.stringify({id, method, params, sessionId})); }
                catch (error) {
                    clearTimeout(timer);
                    pendingRequests.delete(id);
                    reject(new Error('Owned Chromium DevTools send failed for ' + method + ': ' + String(error?.message || error).slice(0, 200)));
                }
            });
        }

        const {targetInfos} = await command('Target.getTargets');
        const target = targetInfos.find(info => info.type === 'page' && info.url === 'about:blank');
        if (!target) throw new Error('Owned loopback fixture page not found');
        const {sessionId} = await command('Target.attachToTarget', {targetId: target.targetId, flatten: true});
        await recordStage('target-attached');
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
            await mkdir(downloadsDirectory);
            await command('Browser.setDownloadBehavior', {behavior: 'allow', downloadPath: downloadsDirectory});
        }
        // One explicit navigation avoids command-line startup stalls and never
        // reloads an already-running authenticated workflow.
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
            await new Promise(resolve => setTimeout(resolve, navigationPollIntervalMs));
        }
        if (!fixtureDocumentReady) throw new Error('Owned loopback fixture document did not become interactive before the protocol readiness deadline');
        await recordStage('navigation-ready');
        if (options.interact) {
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

            phase = 'interaction';
            activeDeadline = performance.now() + Math.max(1000, Math.min(browserInteractionTimeoutMs, options.interactionTimeoutMs ?? browserInteractionTimeoutMs));
            /**
             * Apply Chromium media feature overrides to the owned target.
             * @param {Array<{name:string,value:string}>} features CSS media feature names and values.
             * @returns {Promise<void>} Resolves after Chromium updates the emulation.
             */
            function setMediaFeatures(features) {
                return command('Emulation.setEmulatedMedia', {features}, sessionId).then(() => {});
            }
            await withTimeout(options.interact({evaluate, readPage: readPageValue, captureScreenshot, mouse, wheel, key, setViewport, setMediaFeatures, setVisualViewportScale,
                ...(options.touchEmulation ? {touch} : {})}), remaining(activeDeadline), 'Owned browser interaction deadline');
        }
        // Bound fixture completion independently from browser startup and protocol request deadlines.
        await recordStage('result-wait-started');
        activeDeadline = performance.now() + Math.max(1000, Math.min(maximumFixtureTimeoutMs, options.timeoutMs ?? fixtureTimeoutMs));
        const deadline = activeDeadline;
        phase = 'result';
        let lastCheckpoint = performance.now();
        while (performance.now() < deadline) {
            if (options.readResult) {
                fixtureResult = await withTimeout(options.readResult(), remaining(deadline), 'Fixture result read deadline');
            } else {
                fixtureResult = String(await readPageValue(
                    'document.getElementById("results")?.textContent || ""',
                ) || '');
            }
            if (/^BROWSER (PASS|FAIL)/.test(fixtureResult)) break;
            if (performance.now() - lastCheckpoint >= 1000) {
                await recordStage('result-waiting');
                lastCheckpoint = performance.now();
            }
            await new Promise(resolve => setTimeout(resolve, fixtureResultPollMs));
        }
        if (!/^BROWSER (PASS|FAIL)/.test(fixtureResult)) {
            activeDeadline = performance.now() + protocolRequestTimeoutMs;
            if (options.readResult) fixtureResult = await withTimeout(options.readResult(), protocolRequestTimeoutMs, 'Fixture result final read timeout');
            else fixtureResult = String(await readPageValue('document.getElementById("results")?.textContent || ""') || '');
        }
        await recordStage('fixture-result', /^BROWSER (PASS|FAIL)/.test(fixtureResult) ? 'terminal' : 'deadline');
        activeDeadline = performance.now() + protocolRequestTimeoutMs;
        if (!/^BROWSER (PASS|FAIL)/.test(fixtureResult) && typeof options.timeoutExpression === 'string') {
            const response = await command('Runtime.evaluate', {
                expression: options.timeoutExpression,
                returnByValue: true,
            }, sessionId);
            const value = browserEvaluationResult(response);
            timeoutDetail = typeof value === 'string' ? value.slice(0, 500) : '';
        }
        // Close over the private socket, but never let protocol or process teardown exceed its reserve.
        activeDeadline = performance.now() + browserCleanupTimeoutMs;
        ownedProcessSnapshot = await captureOwnedProcessTree(browser);
        await closeOwnedBrowser(command, browser, browserExit, ownedProcessSnapshot,
            () => debuggingSocket?.readyState === WebSocket.CLOSED);
        const exitCode = browser.exitCode;
        await recordStage('browser-exited');
        if (cleanupFailure) throw cleanupFailure;
        const download = options.downloadName !== undefined && /^BROWSER PASS\b/.test(fixtureResult)
            ? await readFile(path.join(downloadsDirectory, options.downloadName), 'utf8')
            : undefined;
        return {result: fixtureResult, exitCode, timeoutDetail, download};
    } catch (caughtError) {
        let error = caughtError;
        if (error?.browserFailureCategory === 'teardown' && /^BROWSER FAIL\b/.test(fixtureResult)) {
            cleanupFailure = error;
            error = new Error('Owned fixture application assertion failed: ' + fixtureResult.slice(0, 500));
            error.browserFailureCategory = 'application';
        }
        const category = browserFailureCategory(error, phase);
        failureEvidence = {
            category, phase, endpoint_state: endpointState, endpoint_probe: endpointProbe, cdp: protocolFailure,
            process_exit: browser?.exitCode ?? null, process_signal: browser?.signalCode ?? null,
        };
        console.log('BROWSER FAILURE ' + JSON.stringify(failureEvidence));
        if (error instanceof Error) error.message = '[' + category + '] ' + error.message;
        const primaryError = error;
        primaryFailure = primaryError;
        try {
            if (!ownedProcessSnapshot.size) ownedProcessSnapshot = await captureOwnedProcessTree(browser);
            const forced = await terminateOwnedProcessTree(browser, browserExit, 'Chromium', ownedProcessSnapshot);
            if (forced) cleanupFailure ??= new Error('Owned Chromium required forced process-tree termination after the primary failure.');
        } catch (failure) {
            cleanupFailure = failure;
        }
        const diagnostic = sanitizeBrowserEvidence(errors.slice(-1500) || output.slice(-1500), resolvedProfile);
        if (primaryError instanceof Error) primaryError.message += '\nBrowser fixture evidence: ' + JSON.stringify({identity, phase, elapsed_ms: Math.round(performance.now() - phaseStartedAt), failure: failureEvidence, result: String(fixtureResult).slice(0, 500), timeout_detail: String(timeoutDetail).slice(0, 500), state: readDiagnosticState(options.diagnosticState), stages: stageEvidence, cleanup: cleanupFailure?.message || 'settled', stderr: diagnostic, checkpoint: checkpointPath});
        throw error;
    } finally {
        clearInterval(checkpointTimer);
        for (const pending of pendingRequests.values()) {
            clearTimeout(pending.timer);
            pending.reject(new Error('Owned Chromium fixture ended with a pending protocol request'));
        }
        pendingRequests.clear();
        if (debuggingSocket && protocolMessageHandler) debuggingSocket.removeEventListener('message', protocolMessageHandler);
        if (debuggingSocket && protocolClosedHandler) debuggingSocket.removeEventListener('close', protocolClosedHandler);
        debuggingSocket?.close();
        if (browser && browser.exitCode === null) {
            try { await terminateOwnedProcessTree(browser, browserExit, 'Chromium', ownedProcessSnapshot); }
            catch (error) { cleanupFailure ??= error; }
        }
        browser?.stdout?.destroy();
        browser?.stderr?.destroy();
        // Remove only the unique profile created under this repository's cache directory.
        if (path.dirname(resolvedProfile) === cacheRoot && path.basename(resolvedProfile).startsWith(profilePrefix)) {
            try {
                await withTimeout(rm(resolvedProfile, {recursive: true, force: true, maxRetries: 3}), profileCleanupTimeoutMs, 'Owned Chromium profile cleanup timeout');
            } catch (error) {
                cleanupFailure ??= error;
            }
        }
        if (cleanupFailure && primaryFailure instanceof Error && !primaryFailure.message.includes('Cleanup failure:')) {
            primaryFailure.message += '\nCleanup failure: ' + cleanupFailure.message;
        }
        if (cleanupFailure || primaryFailure) {
            await writeCheckpoint(cleanupFailure ? 'cleanup-failed' : phase, 'failed').catch(() => {});
        }
        if (cleanupFailure && !primaryFailure) {
            const error = cleanupFailure instanceof Error ? cleanupFailure : new Error(String(cleanupFailure));
            error.message = '[teardown] ' + error.message + '\nBrowser fixture evidence: ' + JSON.stringify({identity, phase, elapsed_ms: Math.round(performance.now() - phaseStartedAt), stages: stageEvidence, cleanup: cleanupFailure.message || String(cleanupFailure), checkpoint: checkpointPath});
            throw error;
        }
    }
}

/**
 * Wait for DevToolsActivePort inside the exact newly-created profile.
 * @param {string} profile Exact disposable profile path.
 * @param {function():Error|null} startupError Original spawn failure, if one occurred while endpoint discovery was pending.
 * @param {import('node:child_process').ChildProcess} browser Exact owned Chromium process.
 * @param {number} deadline Monotonic performance.now() deadline for owned endpoint discovery.
 * @param {function(string,string=):void} observeState Receiver for the current endpoint file and HTTP probe outcomes.
 * @return {Promise<string>} WebSocket endpoint for its owned browser process.
 */
async function waitForOwnedEndpoint(profile, startupError, browser, deadline, observeState) {
    let lastFileState = 'missing';
    observeState(lastFileState);
    while (performance.now() < deadline) {
        const failure = startupError();
        if (failure) throw failure;
        if (browser.exitCode !== null || browser.signalCode !== null) {
            throw new Error('Owned Chromium exited before debugging endpoint became usable (exit=' + browser.exitCode + ', signal=' + browser.signalCode + ', endpoint_file=' + lastFileState + ')');
        }
        let contents;
        try {
            contents = await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8');
        } catch (error) {
            lastFileState = error?.code === 'ENOENT' ? 'missing' : 'unreadable';
        }
        let probe;
        if (contents !== undefined) {
            const [port, socketPath] = contents.trim().split(/\r?\n/);
            if (/^[1-9][0-9]{0,4}$/.test(port) && Number(port) <= 65535 && /^\/devtools\/browser\/[A-Za-z0-9_-]+$/.test(socketPath || '')) {
                const endpoint = `ws://127.0.0.1:${port}${socketPath}`;
                probe = await verifyOwnedEndpoint(Number(port), endpoint, Math.min(debuggingEndpointVerificationTimeoutMs, remaining(deadline)));
                if (probe === 'verified' && remaining(deadline) > 0) {
                    observeState('verified', probe);
                    return endpoint;
                }
                lastFileState = 'valid-but-unreachable';
                if (probe === 'endpoint-mismatch') {
                    observeState(lastFileState, probe);
                    throw new Error('Owned Chromium endpoint metadata differs from the disposable profile.');
                }
            } else lastFileState = 'malformed';
        }
        observeState(lastFileState, probe);
        if (remaining(deadline) > 0) {
            await new Promise(resolve => setTimeout(resolve, Math.min(navigationPollIntervalMs, remaining(deadline))));
        }
    }
    throw new Error('Owned Chromium debugging endpoint unavailable after its startup deadline (endpoint_file=' + lastFileState + ')');
}

/**
 * Verify that the exact endpoint written inside the owned profile answers a DevTools version request.
 * @param {number} port Port read from the exact profile's DevToolsActivePort file.
 * @param {string} endpoint WebSocket URL derived from that profile's owned port and browser path.
 * @param {number} timeoutMs Maximum time in milliseconds to verify the loopback endpoint response.
 * @returns {Promise<string>} Verified endpoint or a bounded diagnostic for rejected, unavailable or mismatched HTTP evidence.
 */
async function verifyOwnedEndpoint(port, endpoint, timeoutMs) {
    let response;
    try {
        response = await fetch('http://127.0.0.1:' + port + '/json/version', {
            signal: AbortSignal.timeout(Math.max(1, Math.ceil(timeoutMs))),
            redirect: 'manual',
        });
    } catch (error) {
        if (error?.name === 'TimeoutError' || error?.name === 'AbortError') return 'response-deadline';
        return error?.cause?.code === 'ECONNREFUSED' ? 'connection-refused' : 'transport-error';
    }
    if (!response.ok) {
        await response.body?.cancel().catch(() => {});
        return 'http-' + response.status;
    }
    try {
        const version = await response.json();
        return version?.webSocketDebuggerUrl === endpoint ? 'verified' : 'endpoint-mismatch';
    } catch (error) {
        return error?.name === 'TimeoutError' || error?.name === 'AbortError'
            ? 'response-deadline' : 'invalid-response';
    }
}

/**
 * Await an owned WebSocket open/error event within an explicit handshake deadline.
 * @param {WebSocket} socket The WebSocket created for the owned profile endpoint.
 * @param {number} timeoutMs Maximum connection-handshake duration in milliseconds.
 * @returns {Promise<void>} Resolves when open; rejects on error, premature close or deadline expiry.
 */
function waitForSocketOpen(socket, timeoutMs) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => finish(new Error('Owned Chromium debugging socket handshake timeout after ' + timeoutMs + 'ms')), timeoutMs);
        const cleanup = () => {
            clearTimeout(timer);
            socket.removeEventListener('open', onOpen);
            socket.removeEventListener('error', onError);
            socket.removeEventListener('close', onClose);
        };
        const finish = error => { cleanup(); error ? reject(error) : resolve(); };
        const onOpen = () => finish();
        const onError = () => finish(new Error('Owned Chromium debugging socket connection failed'));
        const onClose = () => finish(new Error('Owned Chromium debugging socket closed during handshake'));
        socket.addEventListener('open', onOpen, {once: true});
        socket.addEventListener('error', onError, {once: true});
        socket.addEventListener('close', onClose, {once: true});
    });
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
        }, timeoutMs);
    })]).finally(() => clearTimeout(timer));
}

/**
 * Capture exact process identities that Chromium could reparent during graceful shutdown.
 * @param {import('node:child_process').ChildProcess|undefined} browser Exact child returned by spawn.
 * @returns {Promise<Map<number,string|null>>} Linux child and descendant PIDs with start ticks; empty on other platforms.
 */
export async function captureOwnedProcessTree(browser) {
    const owned = new Map();
    if (!browser || browser.pid === undefined) return owned;
    if (process.platform === 'linux') {
        const startTime = await processStartTime(browser.pid);
        if (startTime !== null) owned.set(browser.pid, startTime);
        for (const child of await listOwnedDescendants(browser.pid)) owned.set(child.pid, child.startTime);
    }
    return owned;
}

/**
 * Escalate shutdown against one captured child identity and its verified descendants.
 * @param {import('node:child_process').ChildProcess|undefined} browser Exact child returned by spawn.
 * @param {Promise<number|null>|undefined} browserExit Exit observation for that exact child.
 * @param {string} [processLabel='owned browser'] Sanitized process label used in cleanup diagnostics.
 * @param {Map<number,string|null>} [snapshot] Pre-shutdown process identities captured before a graceful-close request.
 * @returns {Promise<boolean>} True when a forced termination signal was needed; false after graceful exit.
 */
export async function terminateOwnedProcessTree(browser, browserExit, processLabel = 'owned browser', snapshot = new Map()) {
    if (!browser || browser.pid === undefined) return false;
    const owned = new Map(snapshot);
    if (process.platform === 'win32') {
        if (browser.exitCode === null && browser.signalCode === null) {
            await terminateWindowsProcessTree(browser.pid, processLabel);
            await withTimeout(browserExit.catch(() => {}), browserForcedCloseTimeoutMs, 'Owned ' + processLabel + ' exit timeout');
            return true;
        }
        return false;
    }
    if (process.platform === 'linux' && browser.exitCode === null && browser.signalCode === null) {
        for (const child of await listOwnedDescendants(browser.pid)) owned.set(child.pid, child.startTime);
    }
    if (browser.exitCode === null && browser.signalCode === null) {
        if (process.platform === 'linux') {
            for (const pid of [...(await aliveOwnedProcesses(owned)).keys()].reverse()) signalOwnedPid(pid, 'SIGTERM');
        }
        signalOwnedPid(browser.pid, 'SIGTERM');
        await withTimeout(browserExit.catch(() => {}), browserGracefulCloseTimeoutMs, 'Owned ' + processLabel + ' graceful termination timeout').catch(() => {});
    }
    if (process.platform === 'linux') {
        if (browser.exitCode === null && browser.signalCode === null) {
            for (const child of await listOwnedDescendants(browser.pid)) owned.set(child.pid, child.startTime);
        }
        const remainingOwned = await aliveOwnedProcesses(owned);
        if (browser.exitCode === null && browser.signalCode === null) remainingOwned.set(browser.pid, await processStartTime(browser.pid));
        const forced = remainingOwned.size > 0;
        for (const pid of [...remainingOwned.keys()].reverse()) signalOwnedPid(pid, 'SIGKILL');
        await withTimeout(waitForOwnedProcesses(remainingOwned, browserExit, performance.now() + browserForcedCloseTimeoutMs),
            browserForcedCloseTimeoutMs, 'Owned ' + processLabel + ' descendants remained after forced termination');
        return forced;
    } else if (browser.exitCode === null && browser.signalCode === null) {
        signalOwnedPid(browser.pid, 'SIGKILL');
        await withTimeout(browserExit.catch(() => {}), browserForcedCloseTimeoutMs, 'Owned ' + processLabel + ' forced termination timeout');
        return true;
    }
    return false;
}

/**
 * Signal one exact process ID, ignoring only an already-exited process.
 * @param {number} pid Process ID verified as the child or its descendant.
 * @param {'SIGTERM'|'SIGKILL'} signal Termination phase.
 * @returns {void} Signals only the supplied owned PID.
 */
function signalOwnedPid(pid, signal) {
    try { process.kill(pid, signal); }
    catch (error) { if (error?.code !== 'ESRCH') throw error; }
}

/**
 * Return the descendants of the exact Chromium child by walking live Linux parent identities.
 * @param {number} rootPid Exact PID returned by spawn.
 * @returns {Promise<Array<{pid:number,startTime:string}>>} Descendants with process start ticks for PID reuse checks.
 */
async function listOwnedDescendants(rootPid) {
    let names;
    try { names = await readdir('/proc'); }
    catch { return []; }
    const processes = new Map();
    await Promise.all(names.filter(name => /^\d+$/.test(name)).map(async name => {
        const pid = Number(name);
        try {
            const stat = await readFile('/proc/' + name + '/stat', 'utf8');
            const fields = stat.slice(stat.lastIndexOf(')') + 2).trim().split(/\s+/);
            if (fields[0] !== 'Z') processes.set(pid, {pid, parentPid: Number(fields[1]), startTime: fields[19]});
        } catch { /* The process exited while the owned tree snapshot was read. */ }
    }));
    const descendants = [];
    const visited = new Set([rootPid]);
    let parents = [rootPid];
    while (parents.length) {
        const next = [];
        for (const process of processes.values()) {
            if (parents.includes(process.parentPid) && !visited.has(process.pid)) {
                visited.add(process.pid);
                descendants.push({pid: process.pid, startTime: process.startTime});
                next.push(process.pid);
            }
        }
        parents = next;
    }
    return descendants;
}

/**
 * Read Linux start ticks for one exact process identity.
 * @param {number} pid PID from the spawn-owned tree.
 * @returns {Promise<string|null>} Process start ticks, or null once it has exited.
 */
async function processStartTime(pid) {
    try {
        const stat = await readFile('/proc/' + pid + '/stat', 'utf8');
        const fields = stat.slice(stat.lastIndexOf(')') + 2).trim().split(/\s+/);
        return fields[0] === 'Z' ? null : fields[19] || null;
    } catch { return null; }
}

/**
 * Retain only tracked PIDs whose start ticks still match the original snapshot.
 * @param {Map<number,string|null>} owned Process IDs and original start ticks.
 * @returns {Promise<Map<number,string|null>>} Exact still-live owned processes.
 */
async function aliveOwnedProcesses(owned) {
    const alive = new Map();
    for (const [pid, startTime] of owned) {
        if (startTime !== null && await processStartTime(pid) === startTime) alive.set(pid, startTime);
    }
    return alive;
}

/**
 * Wait until known owned descendants and Chromium itself have exited.
 * @param {Map<number,string|null>} owned Process identities captured before termination.
 * @param {Promise<number|null>} browserExit Exact child exit observation.
 * @param {number} deadline Monotonic deadline shared with this shutdown phase.
 * @returns {Promise<void>} Resolves after all captured owned identities exit.
 */
async function waitForOwnedProcesses(owned, browserExit, deadline) {
    await browserExit.catch(() => {});
    while (performance.now() < deadline) {
        if (!(await aliveOwnedProcesses(owned)).size) return;
        await new Promise(resolve => setTimeout(resolve, Math.min(ownedProcessPollMs, remaining(deadline))));
    }
    if ((await aliveOwnedProcesses(owned)).size) throw new Error('Owned Chromium process descendants remained at the shutdown deadline');
}

/**
 * Terminate the process tree rooted at one exact spawned PID on Windows.
 * @param {number} pid Exact Chromium PID returned by spawn.
 * @param {string} [processLabel='browser'] Sanitized owner label used in bounded taskkill diagnostics.
 * @returns {Promise<void>} Resolves only after taskkill exits successfully.
 */
async function terminateWindowsProcessTree(pid, processLabel = 'browser') {
    const killer = spawn('taskkill', ['/PID', String(pid), '/T', '/F'], {windowsHide: true, stdio: 'ignore'});
    await withTimeout(new Promise((resolve, reject) => {
        killer.once('error', reject);
        killer.once('exit', code => code === 0 ? resolve() : reject(new Error('Windows failed to terminate the owned Chromium process tree')));
    }), browserForcedCloseTimeoutMs, 'Owned ' + processLabel + ' taskkill timeout');
}

/**
 * Attempt graceful protocol shutdown, then verify or terminate the exact owned process tree.
 * @param {function(string,Record<string,unknown>,string|undefined):Promise<Record<string,unknown>>} command Private DevTools request sender.
 * @param {import('node:child_process').ChildProcess} browser Exact owned child returned by spawn.
 * @param {Promise<number|null>} browserExit Exit observation for that exact child.
 * @param {Map<number,string|null>} snapshot Process identities captured before Browser.close.
 * @param {function():boolean} [socketClosed] Whether the private protocol socket closed with a successful child exit.
 * @returns {Promise<void>} Resolves after bounded graceful close or verified escalation; rejects on timeout or forced cleanup.
 */
export async function closeOwnedBrowser(command, browser, browserExit, snapshot, socketClosed = () => false) {
    const started = performance.now();
    let gracefulError = null;
    try {
        await withTimeout(command('Browser.close'), browserGracefulCloseTimeoutMs, 'Owned Chromium Browser.close timeout');
    } catch (error) { gracefulError = error; }
    try {
        const gracefulDeadline = performance.now() + browserGracefulCloseTimeoutMs;
        await withTimeout(browserExit, remaining(gracefulDeadline), 'Owned Chromium graceful exit timeout');
        if (browser.exitCode === 0 && socketClosed()) gracefulError = null;
        if (browser.exitCode === 0 && gracefulError === null && process.platform === 'linux') {
            // Renderer and utility processes can finish their normal exit after the main browser.
            await waitForOwnedProcesses(snapshot, browserExit, gracefulDeadline);
        }
    } catch (error) { gracefulError ??= error; }
    if (browser.exitCode !== 0) {
        gracefulError ??= new Error('Owned Chromium exited with ' + (browser.signalCode ?? browser.exitCode));
    }
    try {
        const forced = await terminateOwnedProcessTree(browser, browserExit, 'Chromium', snapshot);
        if (forced) gracefulError ??= new Error('Owned Chromium descendants required forced termination after Browser.close');
    }
    catch (error) {
        if (gracefulError) error.message += '; graceful close: ' + gracefulError.message;
        throw error;
    }
    if (performance.now() - started > browserCleanupTimeoutMs) throw new Error('Owned Chromium shutdown exceeded cleanup budget');
    if (gracefulError) {
        const failure = new Error('Owned Chromium graceful shutdown failed; forced termination settled the owned process tree: ' + gracefulError.message);
        failure.browserFailureCategory = 'teardown';
        throw failure;
    }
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
