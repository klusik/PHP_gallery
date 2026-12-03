/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/app_linking_origin_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Observe the network headers sent by the production WinApp linking views.
 * Responsibilities: Exercise claim, consent, the loopback return and device revocation.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import {once} from 'node:events';
import {mkdir, mkdtemp, rm, writeFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {homedir} from 'node:os';
import path from 'node:path';
import {createInterface} from 'node:readline';
import {fileURLToPath} from 'node:url';
import {captureOwnedProcessTree, runHeadlessBrowserFixture, terminateOwnedProcessTree} from './support/headless_browser_fixture.mjs';

/**
 * Bound an isolated renderer or browser interaction.
 * Type: number. Units: milliseconds. Scope: one render or browser result.
 * Consumers: execFileSync, runHeadlessBrowserFixture and runFirefox.
 * Rationale: 15000 covers a Chromium profile or the short loopback request chain.
 */
const DEADLINE_MS = 15000;
/**
 * Bound creation of the disposable Firefox session.
 * Type: number. Units: milliseconds. Scope: one driver and its fresh Firefox profile.
 * Consumers: runFirefox driver discovery and WebDriver session creation.
 * Rationale: 40000 allows the hosted runner to finish cold startup before timing navigation.
 */
const FIREFOX_STARTUP_MS = 40000;
/**
 * Bound verified Chromium endpoint publication for each required linking viewport.
 * Type: number. Units: milliseconds. Scope: one isolated Chromium profile startup.
 * Consumers: runHeadlessBrowserFixture startupTimeoutMs.
 * Rationale: preserve all existing viewport journeys while covering the observed endpoint startup failures.
 */
const CHROMIUM_STARTUP_MS = 30000;
/**
 * Bound each Firefox shutdown step independently of navigation.
 * Type: number. Units: milliseconds. Scope: one session deletion or driver exit.
 * Consumers: runFirefox teardown.
 * Rationale: 5000 gives session deletion time to finish before exact driver-tree escalation.
 */
const FIREFOX_STOP_MS = 5000;
/**
 * Check the approval page at its desktop and touch-friendly widths.
 * Type: Array<{width:number,height:number}>. Units: CSS pixels.
 * Scope: Chromium viewport. Consumers: runHeadlessBrowserFixture.
 * Rationale: 1280x900 and 390x844 exercise the full page and narrow layout.
 */
const VIEWPORTS = [{width: 1280, height: 900}, {width: 390, height: 844}];

const chromium = process.argv[2];
assert.ok(chromium, 'The browser-map owner must supply Chromium.');
const fixture = fileURLToPath(new URL(
    './support/app_linking_render_fixture.php', import.meta.url,
));
const php = process.argv[3] || process.env.PHP_BINARY || 'php';
const start = '/Galerie/index.php?page=app_linking_start';
const consent = '/Galerie/index.php?page=app_linking_consent';
const devices = '/Galerie/index.php?page=app_linking_devices';
const callback = '/oauth2redirect/php-gallery';
const legacy = '/Galerie/before-fix';
const resultUrl = '/Galerie/fixture-result';
const csrf = {csrf_token: 'fixture-csrf'};
const posts = new Map([
    [start, {...csrf, request_handle: 'fixture-handle'}],
    [consent, {...csrf, attempt: 'fixture-attempt', decision: 'approve'}],
    [devices, {...csrf, grant_id: '1'}],
]);
/** @type {Array<{journey_id:string,browser:string,before_fix_origin:string,origin:string,referer:string,loopback_referer:string}>} */
const evidence = [];
/** @type {Map<string,{steps:string[],baseline:string,returned:boolean,result:string,finish:(value:string)=>void}>} */
const journeys = new Map();

/**
 * Render production markup and append a nonce-bound fixture interaction.
 * @param {'start'|'devices'} view Actual PHP view selected by the render fixture.
 * @return {string} Production HTML plus a driver that observes the real UI.
 */
function render(view) {
    const html = execFileSync(php, [fixture, view], {
        encoding: 'utf8', timeout: DEADLINE_MS, windowsHide: true,
    });
    return html.replace('</body>', `<script nonce="linking-fixture">(() => {
        const approval = document.querySelector('#approve');
        const revoke = document.querySelector('[data-grant-id]');
        const status = document.querySelector('#status, #device-status');
        const finish = result => {
            observer.disconnect();
            void fetch(${JSON.stringify(resultUrl)}, {method: 'POST', body: result});
        };
        const observe = () => {
            if (status.textContent.trim()) {
                finish('BROWSER FAIL the linking view reported an error');
            } else if (document.documentElement.scrollWidth > window.innerWidth) {
                finish('BROWSER FAIL the linking view overflows its viewport');
            } else if (approval && !document.querySelector('#consent').hidden) {
                observer.disconnect();
                approval.click();
            } else if (revoke && !revoke.isConnected) {
                finish('BROWSER PASS approval returned and device revocation completed');
            }
        };
        const observer = new MutationObserver(observe);
        observer.observe(document.querySelector('main'), {
            subtree: true, attributes: true, childList: true,
        });
        observe();
        if (revoke && revoke.isConnected) revoke.click();
    })();</script></body>`);
}

const views = new Map([[start, render('start')], [devices, render('devices')]]);
const reportDir = fileURLToPath(new URL('../cache/test-audit/', import.meta.url));
const progressPath = path.join(reportDir, 'app-linking-progress-' + process.pid + '.json');
const linkingStartedAt = performance.now();
let lastLinkingStage = {stage: 'fixture-initialized', journey_id: '', elapsed_ms: 0};
const linkingStageHistory = [];
/**
 * Maximum number of stage timings retained in progress and final evidence.
 * Type: integer. Units: rows. Scope: one linking browser owner invocation.
 * Consumers: linkingStageHistory.
 * Rationale: retain every current browser phase while keeping the diagnostic payload compact.
 */
const MAX_LINKING_STAGE_HISTORY = 64;
/**
 * Maximum length for stable stage and journey identifiers in persisted evidence.
 * Type: integer. Units: characters. Scope: one sanitized linking progress row.
 * Consumers: recordLinkingStage().
 * Rationale: current identifiers are short; cap unexpected future values before writing artifacts.
 */
const MAX_LINKING_IDENTIFIER_LENGTH = 40;
/**
 * Persist one sanitized browser owner stage before its next asynchronous operation.
 * @param {string} stage Stable phase label retained even if the audit parent stops this child.
 * @param {string} journeyId Stable Chromium viewport or Firefox journey identity.
 * @returns {Promise<void>} Persists a compact progress record and emits the same label to audit stdout.
 */
async function recordLinkingStage(stage, journeyId) {
    lastLinkingStage = {
        stage: String(stage).replace(/[^a-z0-9-]/g, '').slice(0, MAX_LINKING_IDENTIFIER_LENGTH),
        journey_id: String(journeyId).replace(/[^a-z0-9-]/g, '').slice(0, MAX_LINKING_IDENTIFIER_LENGTH),
        elapsed_ms: Math.round(performance.now() - linkingStartedAt),
    };
    linkingStageHistory.push(lastLinkingStage);
    if (linkingStageHistory.length > MAX_LINKING_STAGE_HISTORY) linkingStageHistory.shift();
    console.log('BROWSER PHASE ' + stage);
    await mkdir(reportDir, {recursive: true}).catch(() => {});
    await writeFile(progressPath, JSON.stringify({schema_version: 1, owner: 'app_linking_origin_browser_test', ...lastLinkingStage,
        stage_history: linkingStageHistory,
        last_observed_step: journeys.get(journeyId)?.steps.slice(-1)[0] || '',
        terminal_result: String(journeys.get(journeyId)?.result || '').slice(0, 200)}) + '\n').catch(() => {});
}
// Exercise the 1.5.3 RequestInit with the same document policy as the real views.
// Log the observed baseline without requiring future browser versions to keep the bug.
const beforeFix = `<!doctype html><script nonce="linking-fixture">
    fetch(location.href, {
        method: 'POST', mode: 'same-origin', credentials: 'same-origin',
        redirect: 'error', cache: 'no-store', referrer: '', referrerPolicy: 'same-origin',
        headers: {'Accept': 'application/json'}, body: new URLSearchParams({probe: 'before-fix'})
    }).then(() => location.replace(${JSON.stringify(start)}));
</script>`;
const server = createServer(async (request, response) => {
    const requestUrl = new URL(request.url, 'http://127.0.0.1');
    const requestedJourneyId = requestUrl.searchParams.get('journey');
    const journeyId = requestedJourneyId
        || /(?:^|; )fixture_journey=([a-z0-9-]+)(?:;|$)/.exec(request.headers.cookie || '')?.[1];
    const active = journeyId ? journeys.get(journeyId) : undefined;
    requestUrl.searchParams.delete('journey');
    const route = requestUrl.pathname + requestUrl.search;
    response.setHeader('Referrer-Policy', 'no-referrer');
    response.setHeader('Cache-Control', 'no-store');
    response.setHeader('Content-Security-Policy', [
        "default-src 'none'", "script-src 'nonce-linking-fixture'",
        "style-src 'nonce-linking-fixture'", "connect-src 'self'",
        "base-uri 'none'", "frame-ancestors 'none'",
    ].join('; '));
    try {
        if (!active || (requestedJourneyId && !journeys.has(requestedJourneyId))) {
            response.writeHead(404).end('Unknown fixture journey');
            return;
        }
        if (request.method === 'GET') {
            if (route === callback) {
                assert.equal(request.headers.referer, undefined, 'Callback disclosed a referrer');
                active.returned = true;
                response.writeHead(303, {Location: devices}).end();
            } else if (route === legacy || views.has(route)) {
                response.writeHead(200, {
                    'Content-Type': 'text/html; charset=utf-8',
                    'Set-Cookie': [
                        'test_linking=admin; Path=/Galerie/; HttpOnly; SameSite=Strict',
                        'fixture_journey=' + journeyId + '; Path=/Galerie/; HttpOnly; SameSite=Strict',
                    ],
                }).end(route === legacy ? beforeFix : views.get(route));
            } else {
                response.writeHead(404).end();
            }
            return;
        }
        if (request.method !== 'POST') { response.writeHead(405).end(); return; }
        let body = '';
        for await (const chunk of request) body += chunk;
        if (route === legacy) {
            active.baseline = request.headers.origin === origin ? 'same-origin'
                : request.headers.origin === 'null' ? 'null' : 'absent or different';
            response.writeHead(204).end();
            return;
        }
        if (route === resultUrl) {
            if (!active.result) {
                active.result = body;
                active.finish(body);
            }
            response.writeHead(204).end();
            return;
        }
        assert.ok(posts.has(route), 'Unexpected POST route');
        assert.equal(request.headers.origin, origin, 'Browser POST Origin mismatch');
        assert.equal(request.headers.referer, origin + '/', 'Only the site root may be sent');
        assert.equal(request.headers['sec-fetch-site'], 'same-origin');
        assert.match(request.headers.cookie || '', /(?:^|; )test_linking=admin(?:$|;)/);
        assert.deepEqual([...new URLSearchParams(body)], Object.entries(posts.get(route)));
        active.steps.push(route);
        const json = route === start ? {ok: true, attempt: 'fixture-attempt', scope: 'link:identity'}
            : route === consent ? {ok: true, callback: origin + callback + '?journey=' + journeyId} : {ok: true};
        response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify(json));
    } catch (error) {
        if (active) {
            active.result = 'BROWSER FAIL ' + error.message;
            active.finish(active.result);
        }
        response.writeHead(403).end();
    }
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const origin = 'http://127.0.0.1:' + server.address().port;

/**
 * Read the ephemeral loopback address selected by GeckoDriver.
 * @param {import('node:stream').Readable} output GeckoDriver's stdout.
 * @param {AbortSignal} deadline Signal bounding driver startup.
 * @return {Promise<string>} HTTP origin of the driver, or a rejected startup error.
 */
async function firefoxDriverOrigin(output, deadline) {
    deadline.throwIfAborted();
    const lines = createInterface({input: output, signal: deadline});
    try {
        return await new Promise((resolve, reject) => {
            lines.on('line', line => {
                const address = /Listening on (127\.0\.0\.1:\d+)\s*$/.exec(line);
                if (address) resolve('http://' + address[1]);
            });
            lines.once('close', () => {
                reject(deadline.reason ?? new Error('GeckoDriver did not open a loopback listener.'));
            });
        });
    } finally {
        lines.close();
        output.resume();
    }
}

/**
 * Send a local WebDriver command within the current phase's deadline.
 * @param {string} url Absolute session or navigation endpoint on loopback.
 * @param {string} payload Encoded JSON for session capabilities or target URL.
 * @param {AbortSignal} deadline Signal bounding the command's startup or navigation phase.
 * @param {string} stage Stable Firefox phase used to classify command failures.
 * @return {Promise<Response>} Successful driver response, or a rejected command error.
 */
async function firefoxCommand(url, payload, deadline, stage) {
    try {
        const response = await fetch(url, {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: payload, signal: deadline,
        });
        if (!response.ok) throw new Error('GeckoDriver command returned HTTP ' + response.status);
        return response;
    } catch (error) {
        error.message = '[' + stage + '] ' + String(error?.message || error).slice(0, 300);
        throw error;
    }
}

/**
 * Open the same interactive pages in a fresh automated Firefox session.
 * @param {string} driverDirectory Hosted directory containing GeckoDriver.
 * @param {Promise<string>} result Terminal result emitted by the fixture.
 * @param {string} journeyId Stable identity for Firefox's isolated evidence journey.
 * @return {Promise<string>} Browser evidence, or an error if the browser exits or stalls.
 */
async function runFirefox(driverDirectory, result, journeyId) {
    // A non-hidden profile root is visible to both GeckoDriver and Firefox.
    const profile = await mkdtemp(path.join(homedir(), 'linking-firefox-'));
    const startup = AbortSignal.timeout(FIREFOX_STARTUP_MS);
    const driver = spawn(path.join(driverDirectory, 'geckodriver'), [
        '--host', '127.0.0.1', '--port', '0', '--profile-root', profile,
    ], {stdio: ['ignore', 'pipe', 'inherit']});
    const exited = once(driver, 'exit');
    const driverExit = exited.then(([code]) => code);
    driverExit.catch(() => {});
    const stopped = exited.then(([code]) => {
        throw new Error('GeckoDriver exited with code ' + code);
    });
    let session = '';
    let primaryFailure = null;
    let driverSnapshot = new Map();
    try {
        await recordLinkingStage('firefox-startup', journeyId);
        let driverOrigin;
        try {
            driverOrigin = await Promise.race([
                firefoxDriverOrigin(driver.stdout, startup), stopped,
            ]);
        } catch (error) {
            throw new Error('[firefox-startup] ' + String(error?.message || error).slice(0, 300), {cause: error});
        }
        await recordLinkingStage('firefox-session', journeyId);
        console.log('BROWSER PHASE firefox-session-create');
        const created = await firefoxCommand(driverOrigin + '/session', JSON.stringify({
            capabilities: {alwaysMatch: {
                browserName: 'firefox',
                pageLoadStrategy: 'none',
                'moz:firefoxOptions': {
                    // Start on a blank document. Home and welcome scripts
                    // otherwise contend with session startup in fresh profiles.
                    args: ['-headless', '-url', 'about:blank'],
                    prefs: {
                        'browser.aboutwelcome.enabled': false,
                        'browser.newtabpage.enabled': false,
                    },
                },
            }},
        }), startup, 'firefox-session');
        const {value} = await created.json();
        assert.ok(typeof value?.sessionId === 'string' && value.sessionId,
            'GeckoDriver did not create a Firefox session.');
        session = driverOrigin + '/session/' + encodeURIComponent(value.sessionId);
        driverSnapshot = await captureOwnedProcessTree(driver);
        const deadline = AbortSignal.timeout(DEADLINE_MS);
        await recordLinkingStage('firefox-navigation', journeyId);
        await firefoxCommand(session + '/url', JSON.stringify({url: origin + legacy + '?journey=' + journeyId}), deadline, 'firefox-navigation');
        deadline.throwIfAborted();
        await recordLinkingStage('firefox-result', journeyId);
        return await Promise.race([
            result,
            once(deadline, 'abort').then(() => 'BROWSER FAIL Firefox result deadline expired'),
            stopped,
        ]);
    } catch (error) {
        primaryFailure = error;
        throw error;
    } finally {
        let cleanupFailure = null;
        await recordLinkingStage('firefox-teardown', journeyId);
        if (session) {
            await recordLinkingStage('firefox-session-delete', journeyId);
            await fetch(session, {
                method: 'DELETE', signal: AbortSignal.timeout(FIREFOX_STOP_MS),
            }).then(response => {
                if (!response.ok) throw new Error('WebDriver DELETE returned HTTP ' + response.status);
            }).catch(error => { cleanupFailure = new Error('Firefox session deletion failed: ' + String(error?.message || error).slice(0, 200)); });
        }
        try {
            await recordLinkingStage('firefox-driver-tree-termination', journeyId);
            if (!driverSnapshot.size) driverSnapshot = await captureOwnedProcessTree(driver);
            await terminateOwnedProcessTree(driver, driverExit, 'GeckoDriver', driverSnapshot);
        } catch (error) {
            cleanupFailure ??= error;
        } finally {
            // Destroy only the owned driver's streams; a descendant can inherit the driver's stdout handle.
            driver.stdout.destroy();
            driver.unref();
        }
        try {
            await recordLinkingStage('firefox-profile-cleanup', journeyId);
            let cleanupTimer;
            try {
                await Promise.race([rm(profile, {recursive: true, force: true, maxRetries: 3}), new Promise((resolve, reject) => {
                    cleanupTimer = setTimeout(() => reject(new Error('Firefox profile cleanup timeout')), FIREFOX_STOP_MS);
                })]);
            } finally { clearTimeout(cleanupTimer); }
        } catch (error) {
            cleanupFailure ??= new Error('Firefox private profile cleanup failed: ' + String(error?.message || error).slice(0, 200));
        }
        if (cleanupFailure) {
            const detail = 'Firefox cleanup failed: ' + cleanupFailure.message;
            if (primaryFailure instanceof Error) primaryFailure.message += '\n' + detail;
            else throw cleanupFailure;
        }
    }
}

/**
 * Confirm the complete network sequence and report the observed legacy header.
 * @param {string} journeyId Stable identity for this independent browser journey.
 * @param {string} browser Browser name and viewport description.
 * @param {string} result Terminal fixture outcome.
 * @return {void} Throws on a failed, missing or reordered approval step.
 */
function verifyResult(journeyId, browser, result) {
    const active = journeys.get(journeyId);
    console.log('BROWSER PHASE result-verified');
    console.log(browser + ' before-fix Origin: ' + (active?.baseline || 'probe not observed'));
    assert.match(result, /^BROWSER PASS/, result || 'No browser result arrived');
    assert.ok(active?.baseline, 'Original RequestInit probe was not observed.');
    assert.deepEqual(active.steps, [start, consent, devices]);
    assert.equal(active.returned, true);
    evidence.push({
        journey_id: journeyId,
        browser,
        before_fix_origin: active.baseline,
        origin: 'exact same-origin',
        referer: 'site root only',
        loopback_referer: 'absent',
    });
}

let primaryFailure = null;
try {
    for (const viewport of VIEWPORTS) {
        const journeyId = 'chromium-' + viewport.width;
        const journey = {steps: [], baseline: '', returned: false, result: '', finish: () => {}};
        journeys.set(journeyId, journey);
        journey.finish = value => { journey.result = value; };
        await recordLinkingStage('chromium-startup', journeyId);
        const run = await runHeadlessBrowserFixture(
            chromium, origin + legacy + '?journey=' + journeyId, 'linking-origin-',
            {identity: 'app-linking-' + journeyId, viewport, startupTimeoutMs: CHROMIUM_STARTUP_MS, timeoutMs: DEADLINE_MS,
                readResult: async () => journey.result,
                diagnosticState: () => ({journey_id: journeyId, steps: journey.steps.slice(-4), baseline: journey.baseline,
                    callback_returned: journey.returned, terminal_result: journey.result.slice(0, 200)})},
        );
        verifyResult(journeyId, 'Chromium at ' + viewport.width + 'px', run.result);
        assert.equal(run.exitCode, 0);
    }
    if (process.platform === 'linux' && process.env.GECKOWEBDRIVER) {
        await recordLinkingStage('firefox-version', 'firefox');
        const version = execFileSync('firefox', ['--version'], {
            encoding: 'utf8', timeout: DEADLINE_MS,
        }).trim();
        const {promise, resolve} = Promise.withResolvers();
        const journeyId = 'firefox';
        const journey = {steps: [], baseline: '', returned: false, result: '', finish: resolve};
        journeys.set(journeyId, journey);
        verifyResult(journeyId, version, await runFirefox(process.env.GECKOWEBDRIVER, promise, journeyId));
    } else {
        console.log('Firefox not exercised in this environment.');
    }
} catch (error) {
    primaryFailure = error;
} finally {
    server.closeAllConnections();
    server.close();
    await mkdir(reportDir, {recursive: true});
    await writeFile(path.join(reportDir, 'app-linking-browser-' + process.pid + '.json'),
        JSON.stringify({schema_version: 1, passed: primaryFailure === null, journeys: evidence,
            failure: primaryFailure instanceof Error ? primaryFailure.message.replace(/https?:\/\/[^\s)]+/g, 'owned-fixture').slice(0, 1200) : null,
            last_stage: lastLinkingStage,
            stage_history: linkingStageHistory,
            last_states: [...journeys].map(([journey_id, journey]) => ({journey_id, steps: journey.steps.slice(-4), baseline: journey.baseline,
                callback_returned: journey.returned, terminal_result: journey.result.slice(0, 200)}))}, null, 2) + '\n');
}
if (primaryFailure) throw primaryFailure;
console.log('PASS WinApp linking browser transport');
