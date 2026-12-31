/*
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/winapp_overlay_browser_test.mjs
 * Module Type: WinApp browser regression
 * Purpose: Render and exercise actual flight overlay assets in real Chromium.
 * Responsibilities: Verify stable nodes, animation, route and analysis graphics,
 *   private/standalone selection, alpha styling, and actual SSE recovery.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {mkdir, writeFile} from 'node:fs/promises';
import {createInterface} from 'node:readline';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const chromium = process.argv[2];
if (!chromium || chromium.startsWith('--')) {
    if (process.env.PHP_GALLERY_BROWSER_REQUIRED === '1') {
        throw new Error('Required flight overlay Chromium executable is unavailable.');
    }
    console.log('SKIP flight overlay browser test: supply an installed Chromium executable.');
    process.exit(0);
}

// Keep the worker's startup, view sentinels and cleanup within browser-map time.
// Type: number. Units: milliseconds. Scope: one isolated browser run.
// Consumers: fixture child, checkpoint, and Chromium interaction.
// Rationale: wait for verified transport and geometry states before asserting.
const FIXTURE_READY_MS = 8500;
// Purpose: Bound one observable view sentinel.
// Type: number. Units: milliseconds. Scope: one browser regression.
// Consumers: checkpoint. Rationale: Fail promptly if a streamed update never appears.
const CHECKPOINT_MS = 6500;
// Purpose: Bound the complete browser interaction.
// Type: number. Units: milliseconds. Scope: one browser regression.
// Consumers: runHeadlessBrowserFixture. Rationale: Allow SSE recovery and transitions within the central suite budget.
const INTERACTION_MS = 36000;
// Purpose: Pace DOM checkpoint polling.
// Type: number. Units: milliseconds. Scope: one browser regression.
// Consumers: checkpoint. Rationale: Check progress quickly without continuously querying Chromium.
const POLL_MS = 26;
// Purpose: Allow the fixture transport to stop.
// Type: number. Units: milliseconds. Scope: one browser regression.
// Consumers: child cleanup. Rationale: Fail on hung teardown instead of retaining a listening child.
const STOP_MS = 3000;
const ids = {
    altitude: '30000000-0000-4000-8000-000000000002',
    metric: '30000000-0000-4000-8000-000000000003',
    text: '30000000-0000-4000-8000-000000000004',
    overview: '30000000-0000-4000-8000-000000000005',
    follow: '30000000-0000-4000-8000-000000000006',
    image: '30000000-0000-4000-8000-000000000007',
    landing: '30000000-0000-4000-8000-000000000008',
    statistics: '30000000-0000-4000-8000-000000000009',
    approach: '30000000-0000-4000-8000-000000000010',
};

const child = spawn(
    process.env.PHP_GALLERY_PYTHON ?? 'python3',
    [path.join(root, 'winapp/tests/test_overlay_renderer_fixture.py')],
    {
        cwd: root,
        env: {...process.env, PYTHONPATH: path.join(root, 'winapp')},
        stdio: ['pipe', 'pipe', 'pipe'],
        windowsHide: true,
    },
);
let errors = '';
child.stderr.on('data', chunk => {
    errors = (errors + chunk).slice(-2000);
});
const childExit = once(child, 'close');
// Prevent an asynchronous spawn error escaping before readiness is awaited.
childExit.catch(() => {});
const lines = createInterface({input: child.stdout});

/**
 * Send one state change to the test-owned server outside the browser surface.
 * @param {Record<string,number|string|boolean|null>} fields Fixture telemetry, phase
 * or routing controls, with a nullable scenario to stop the test flight.
 * @returns {void} Schedules a single atomic input adjustment.
 */
function publish(fields) {
    child.stdin.write(JSON.stringify(fields) + '\n');
}

/**
 * Supply a safe DOM selector for the fixture's known UUID.
 * @param {string} id An overlay widget UUID owned by the fixture.
 * @returns {string} CSS selector for that widget only.
 */
function selector(id) {
    return '[data-id="' + id + '"]';
}

/**
 * Convert a widget identity into an owned-page DOM lookup expression.
 * @param {string} id Fixture widget UUID.
 * @returns {string} Browser expression returning the widget or null.
 */
function node(id) {
    return 'document.querySelector(' + JSON.stringify(selector(id)) + ')';
}

/**
 * Await an observed browser state within the original polling budget.
 * @param {function(string):Promise<null|boolean|number|string|Record<string,number|string>|undefined>} evaluate Owned-page evaluator.
 * @param {string} expression Observable browser sentinel.
 * @returns {Promise<null|boolean|number|string|Record<string,number|string>|undefined>} Truthy sentinel or a rejected checkpoint.
 */
async function checkpoint(evaluate, expression) {
    const until = performance.now() + CHECKPOINT_MS;
    while (performance.now() < until) {
        const observed = await evaluate(expression);
        if (observed) return observed;
        await delay(POLL_MS);
    }
    throw new Error('Flight overlay checkpoint timed out: ' + expression);
}

/**
 * Wait for a bounded diagnostic observation from the fixture's private control lane.
 * @param {function(Record<string,unknown>):boolean} ready Predicate for current transport or acquisition evidence.
 * @returns {Promise<void>} Resolves when the exact expected state is observed.
 */
async function nativeDiagnostics(ready) {
    const deadline = AbortSignal.timeout(CHECKPOINT_MS);
    while (!deadline.aborted) {
        const reply = once(lines, 'line', {signal: deadline});
        publish({native: 'diagnostic'});
        const [message] = await reply;
        if (ready(JSON.parse(message))) return;
        await delay(POLL_MS);
    }
    throw new Error('Production Overlay diagnostics did not reach the expected state.');
}

/**
 * Read the actual screenshot bytes for one verified renderer checkpoint.
 * @param {function({fullPage?:boolean}=):Promise<string>} captureScreenshot Chromium screenshot capture.
 * @param {string} name Stable screenshot stem.
 * @returns {Promise<void>} Writes temporary evidence in the audit directory.
 */
async function saveScreenshot(captureScreenshot, name) {
    const evidence = path.join(root, 'cache/test-audit/flight-overlay-renderer');
    await mkdir(evidence, {recursive: true});
    await writeFile(path.join(evidence, name + '.png'), Buffer.from(
        await captureScreenshot({fullPage: false}), 'base64',
    ));
}

try {
    const readyDeadline = new AbortController();
    const [ready] = await Promise.race([
        once(lines, 'line', {signal: readyDeadline.signal}),
        childExit.then(([code]) => { throw new Error('Overlay fixture exited with ' + code + ' ' + errors); }),
        delay(FIXTURE_READY_MS, undefined, {signal: readyDeadline.signal}).then(() => {
            throw new Error('Overlay fixture failed to bind: ' + errors);
        }),
    ]).finally(() => readyDeadline.abort());
    const {port, preview, second} = JSON.parse(ready);
    assert.ok(Number.isInteger(port) && port > 0 && port <= 65535);
    const origin = 'http://127.0.0.1:' + port;
    const javascriptErrors = [];
    const result = await runHeadlessBrowserFixture(chromium, origin + '/overlay', 'flight-overlay-', {
        viewport: {width: 960, height: 540},
        interactionTimeoutMs: INTERACTION_MS,
        readResult: async () => 'BROWSER PASS flight overlay renderer',
        onRuntimeException: reason => javascriptErrors.push(reason),
        interact: async ({evaluate, readPage, captureScreenshot}) => {
            const alt = node(ids.altitude);
            const metric = node(ids.metric);
            const literal = node(ids.text);
            const overview = node(ids.overview);
            const follow = node(ids.follow);
            const image = node(ids.image);
            const landing = node(ids.landing);
            const summary = node(ids.statistics);
            await checkpoint(evaluate, alt + '?.style.opacity === "1"');
            await checkpoint(evaluate, image + '?.querySelector("img").naturalWidth === 1');
            const initial = await evaluate('(() => {'
                + ' const stage = document.querySelector("#canvas");'
                + ' window.watchedAltitude = ' + alt + ';'
                + ' window.topLevelChanges = 0;'
                + ' new MutationObserver(records => window.topLevelChanges += records.length)'
                + ' .observe(stage, {childList:true});'
                + ' return {'
                + ' width: stage.clientWidth, height: stage.clientHeight,'
                + ' x: window.watchedAltitude.getBoundingClientRect().x,'
                + ' y: window.watchedAltitude.getBoundingClientRect().y,'
                + ' altitude: window.watchedAltitude.querySelector(".widget-value").textContent,'
                + ' metric: ' + metric + '.querySelector(".widget-value").textContent,'
                + ' literal: ' + literal + '.querySelector(".widget-value").textContent,'
                + ' trustedText: !' + literal + '.querySelector("strong"),'
                + ' overlayToolsAbsent: !document.querySelector(".grid,.resize-handle,.smart-guide"),'
                + ' background: getComputedStyle(stage).backgroundColor,'
                + ' rootBackground: getComputedStyle(document.documentElement).backgroundColor,'
                + ' inheritedColor: getComputedStyle(window.watchedAltitude).color};'
                + '})()');
            assert.deepEqual(initial, {
                width: 960, height: 540, x: 32, y: 22,
                altitude: '10,000 ft', metric: '3,048 m',
                literal: '<strong>Airborne & safe</strong>', trustedText: true,
                overlayToolsAbsent: true, background: 'rgba(0, 0, 0, 0)',
                rootBackground: 'rgba(0, 0, 0, 0)', inheritedColor: 'rgb(163, 240, 255)',
            });
            const maps = await evaluate('({'
                + ' planned: ' + overview + '.querySelector(".map-plan").getAttribute("d"),'
                + ' flown: ' + overview + '.querySelector(".map-flown").getAttribute("d"),'
                + ' nearby: ' + follow + '.querySelector(".map-plan").getAttribute("d"),'
                + ' rotation: ' + follow + '.querySelector(".map-marker").getAttribute("transform")})');
            assert.match(maps.planned, /^M[\d.]+ [\d.]+ L/);
            assert.match(maps.flown, /^M[\d.]+ [\d.]+ L/);
            assert.notEqual(maps.nearby, maps.planned);
            assert.match(maps.rotation, /rotate\(-13\)$/);
            await checkpoint(evaluate, 'document.getAnimations().length === 0');
            await saveScreenshot(captureScreenshot, 'composition');

            publish({altitude: 3352.8});
            await checkpoint(evaluate, alt + '.querySelector(".widget-value").textContent === "11,000 ft"');
            assert.equal(await evaluate('window.watchedAltitude === ' + alt + ' && window.topLevelChanges === 0'), true);
            publish({phase: 'cruise'});
            await checkpoint(evaluate, alt + '.style.transform === "translate(97px, 33px)"');
            await checkpoint(evaluate, alt + '.getAnimations().length === 0');
            publish({phase: 'climb', altitude: 3657.6});
            await checkpoint(evaluate, alt + '.querySelector(".widget-value").textContent === "12,000 ft"');
            assert.equal(await evaluate(alt + '.getAnimations().length'), 0);
            assert.equal(await evaluate('window.watchedAltitude === ' + alt + ' && window.topLevelChanges === 0'), true);

            publish({phase: 'descent'});
            await checkpoint(evaluate, alt + '.style.transform === "translate(402px, 22px)"');
            await checkpoint(evaluate, alt + '.getBoundingClientRect().x > 145');
            publish({phase: 'approach'});
            await checkpoint(evaluate, alt + '.style.transform === "translate(47px, 22px)"');
            const motion = await evaluate('(() => {'
                + ' const moving = ' + alt + '.getAnimations().find(animation => animation.transitionProperty === "transform");'
                + ' const start = moving?.effect.getKeyframes()[0]?.transform;'
                + ' return start ? new DOMMatrixReadOnly(start).m41 : null;})()');
            assert.ok(motion !== null && motion > 145 && motion < 435, 'A retargeted movement continues from its interpolated position.');
            await checkpoint(evaluate, 'Math.abs(' + alt + '.getBoundingClientRect().x - 47) < .1');

            publish({invalid_asset: true, freshness: 'stale', no_plan: true});
            await checkpoint(evaluate, alt + '.querySelector(".widget-value").textContent === "—"');
            assert.equal(await evaluate(image + '.querySelector("img").hasAttribute("src")'), false);
            assert.equal(await evaluate(overview + '.querySelector(".map-plan").getAttribute("d")'), '');
            assert.notEqual(await evaluate(overview + '.querySelector(".map-flown").getAttribute("d")'), '');
            assert.equal(await evaluate(follow + '.querySelector(".map-marker").getAttribute("visibility")'), 'hidden');

            publish({phase: 'landing', landing: true, freshness: 'live'});
            await checkpoint(evaluate, landing + '.style.opacity === "1"');
            assert.match(await evaluate(landing + '.textContent'), /Pre-contact descent/);
            assert.doesNotMatch(await evaluate(landing + '.textContent'), /Touchdown rate/);
            assert.notEqual(await evaluate(landing + '.querySelector(".summary-series").getAttribute("d")'), '');
            await checkpoint(evaluate, 'getComputedStyle(' + landing + ').opacity === "1"');
            await saveScreenshot(captureScreenshot, 'landing');
            publish({altitude: 48});
            await checkpoint(evaluate, landing + '.style.opacity === "0"');
            publish({phase: 'parked', completed: true});
            await checkpoint(evaluate, summary + '.style.opacity === "1"');
            assert.equal(await evaluate(alt + '.style.opacity'), '0');
            assert.match(await evaluate(summary + '.textContent'), /Airborne time/);
            assert.notEqual(await evaluate(summary + '.querySelector(".summary-series").getAttribute("d")'), '');
            assert.ok(await evaluate(summary + '.querySelector(".summary-chart svg").clientHeight > 0'));
            await checkpoint(evaluate, 'document.getAnimations().length === 0');
            await saveScreenshot(captureScreenshot, 'statistics');

            publish({withdraw: true});
            await checkpoint(evaluate, 'document.querySelector("#canvas").hidden');
            publish({withdraw: false, phase: 'preflight'});
            await checkpoint(evaluate, '!document.querySelector("#canvas").hidden && ' + alt + '.style.opacity === "1"');

            // Navigate the same owned local tab so every endpoint executes the
            // real renderer and uses its own HTTP/SSE target validation.
            await evaluate('location.assign("/overlay/profile/30000000-0000-4000-8000-000000000001")');
            await checkpoint(readPage, 'location.pathname.includes("/profile/") && ' + alt + '?.style.opacity === "1"');
            assert.equal(await evaluate('document.querySelector("#canvas").clientWidth'), 960);
            await evaluate('location.assign("/overlay/widget/' + ids.altitude + '")');
            await checkpoint(readPage, 'document.querySelectorAll(".overlay-widget").length === 1');
            assert.deepEqual(await evaluate('(() => {const target = document.querySelector("#canvas");'
                + ' return [target.clientWidth,target.clientHeight,' + alt + '.getBoundingClientRect().x];})()'),
            [208, 64, 0]);
            await evaluate('location.assign("/preview/private_overlay_preview_fixture")');
            await checkpoint(readPage, literal + '?.textContent.includes("Unpublished edit")');
            await evaluate('location.assign("/test")');
            await checkpoint(readPage, 'document.querySelector("#test-indicator")?.textContent === "TEST DATA"');
            assert.equal(await evaluate('document.querySelector("#test-indicator").hidden'), false);

            const factoryPhase = 'document.querySelector(".widget-phase .widget-value")';
            const factoryLanding = 'document.querySelector(".widget-landing")';
            const factoryDeparture = 'document.querySelector(".widget-departure")';
            const factoryProgress = 'document.querySelector(".widget-progress")';
            publish({starter: true, scenario: 'preflight'});
            await checkpoint(evaluate, factoryPhase + '?.textContent === "Preflight" && !' + alt);
            assert.equal(await evaluate(factoryDeparture + '.style.opacity'), '1');
            assert.equal(await evaluate('getComputedStyle(' + factoryLanding + ').opacity'), '0');
            assert.equal(await evaluate('getComputedStyle(' + factoryProgress + ').opacity'), '0');
            publish({scenario: 'takeoff'});
            await checkpoint(evaluate, factoryPhase + '.textContent === "Takeoff"');
            assert.equal(await evaluate('document.querySelector(".widget-ias").style.opacity'), '1');
            publish({scenario: 'climb'});
            await checkpoint(evaluate, factoryPhase + '.textContent === "Climb"');
            assert.equal(await evaluate(factoryDeparture + '.style.opacity'), '0');
            publish({scenario: 'cruise'});
            await checkpoint(evaluate, factoryProgress + '.style.opacity === "1"');
            assert.equal(await evaluate('document.querySelector(".widget-vertical_speed").style.opacity'), '0');

            publish({scenario: 'approach'});
            await checkpoint(evaluate, factoryPhase + '.textContent === "Approach"');
            assert.equal(await evaluate('getComputedStyle(' + factoryLanding + ').opacity'), '0');
            publish({scenario: 'landing', recent_contact: true});
            await checkpoint(evaluate, factoryLanding + '.style.opacity === "1"');
            await evaluate('window.starterLanding = ' + factoryLanding);
            publish({scenario: 'taxi'});
            await checkpoint(evaluate, factoryPhase + '.textContent === "Taxi"');
            assert.equal(await evaluate('window.starterLanding === ' + factoryLanding), true);
            assert.equal(await evaluate(factoryLanding + '.style.opacity'), '1');

            publish({scenario: 'approach'});
            await checkpoint(evaluate, factoryLanding + '.style.opacity === "0"');
            publish({scenario: 'missing_data', recent_contact: false});
            await checkpoint(evaluate, factoryPhase + '.textContent === "Cruise"');
            assert.equal(await evaluate(factoryProgress + '.style.opacity'), '0');
            assert.equal(await evaluate('document.querySelector(".widget-eta").style.opacity'), '0');
            assert.equal(await evaluate('document.querySelector(".widget-ias").style.opacity'), '1');
            publish({scenario: 'stale'});
            await checkpoint(evaluate, 'document.querySelector(".widget-ias").style.opacity === "0"');
            assert.equal(await evaluate('document.querySelector(".widget-aircraft").style.opacity'), '1');
            publish({scenario: 'parked'});
            await checkpoint(evaluate, 'document.querySelector(".widget-statistics").style.opacity === "1"');
            assert.equal(await evaluate(factoryLanding + '.style.opacity'), '0');

            const widgetIds = 'Array.from(document.querySelectorAll(".overlay-widget"), el => el.dataset.id).sort()';
            const firstIds = [ids.altitude, ids.text].sort();
            const secondIds = [ids.metric, ids.overview, ids.follow, ids.image, ids.statistics, ids.approach].sort();
            publish({context: 'a'});
            await checkpoint(evaluate, 'document.querySelector("#canvas").hidden');
            await evaluate('location.assign(' + JSON.stringify(preview) + ')');
            await checkpoint(readPage, 'document.title.includes("Two-card flight")');
            assert.deepEqual(await evaluate(widgetIds), firstIds);
            publish({context: 'a', scenario: 'cruise'});
            await checkpoint(evaluate, 'document.title.includes("Test flight · Cruise")');
            assert.deepEqual(await evaluate(widgetIds), firstIds);

            publish({context: 'b'});
            await checkpoint(evaluate, 'document.title.includes("Six-card flight")');
            await checkpoint(evaluate, '!' + alt + ' && !' + literal);
            assert.equal(await evaluate('location.href'), preview);
            assert.deepEqual(await evaluate(widgetIds), secondIds);
            const approach = node(ids.approach);
            assert.equal(await evaluate('getComputedStyle(' + approach + ').opacity'), '0');
            publish({context: 'b', scenario: 'approach'});
            await checkpoint(evaluate, 'document.title.includes("Test flight · Approach")');
            await checkpoint(evaluate, 'getComputedStyle(' + approach + ').opacity === "1"');
            await checkpoint(evaluate, metric + '.getBoundingClientRect().x === 330');
            assert.equal(await evaluate(metric + '.getBoundingClientRect().width'), 214);
            publish({context: 'b', static_phase: 'cruise'});
            await checkpoint(evaluate, 'document.title.includes("Phase preview · Cruise")');
            await checkpoint(evaluate, 'getComputedStyle(' + approach + ').opacity === "0"');
            publish({context: 'b', scenario: 'cruise', geometry: true, add: true});
            await checkpoint(evaluate, landing + '?.textContent === "Draft change"');
            await checkpoint(evaluate, metric + '.getBoundingClientRect().x === 76');
            assert.deepEqual(await evaluate(widgetIds), [...secondIds, ids.landing].sort());
            assert.equal(await evaluate(metric + '.getBoundingClientRect().width'), 288);
            publish({context: 'b', geometry: true});
            await checkpoint(evaluate, '!' + landing);
            assert.deepEqual(await evaluate(widgetIds), secondIds);
            const beforeReload = await evaluate('performance.timeOrigin');
            await evaluate('location.reload()');
            // The outgoing document already has the desired geometry. Require
            // the new document before observing the reloaded widget state.
            await checkpoint(readPage, 'performance.timeOrigin !== ' + JSON.stringify(beforeReload)
                + ' && ' + metric + '?.getBoundingClientRect().x === 76');
            assert.equal(await evaluate('location.href'), preview);
            assert.deepEqual(await evaluate(widgetIds), secondIds);

            const pinnedTest = origin + '/test/profile/' + second;
            await evaluate('location.assign(' + JSON.stringify(pinnedTest) + ')');
            // The outgoing preview can already show Cruise. Observe it on the pinned test page.
            await checkpoint(readPage, 'location.href === ' + JSON.stringify(pinnedTest)
                + ' && ' + factoryPhase + '?.textContent === "Cruise"');
            assert.deepEqual(await evaluate(widgetIds), secondIds);
            assert.equal(await evaluate(metric + '.getBoundingClientRect().x'), 260);
            publish({context: 'b', scenario: null});
            await checkpoint(evaluate, 'document.querySelector("#canvas").hidden');
            publish({context: 'b', scenario: 'approach'});
            await checkpoint(evaluate, factoryPhase + '?.textContent === "Approach" && '
                + '!document.querySelector("#canvas").hidden');
            assert.deepEqual(await evaluate(widgetIds), secondIds);

            await evaluate('location.assign(' + JSON.stringify(origin + '/test/widget/' + ids.metric) + ')');
            await checkpoint(readPage, metric + '?.getBoundingClientRect().x === 0');
            assert.deepEqual(await evaluate(widgetIds), [ids.metric]);
            await evaluate('location.assign("/overlay")');
            await checkpoint(readPage, literal + '?.textContent === "First profile"');
            assert.deepEqual(await evaluate(widgetIds), firstIds);
            assert.equal(await evaluate('document.querySelector("#test-indicator").hidden'), true);

            const sameBrowser = await evaluate('performance.timeOrigin');
            publish({native: 'standalone'});
            await checkpoint(readPage, 'Array.from(document.querySelectorAll("[data-id]"))'
                + '.some(widget => widget.textContent.includes("Fixture Airframe") && getComputedStyle(widget).opacity > 0)');
            const liveState = 'fetch("/api/v1/state").then(response => response.json())';
            await checkpoint(readPage, liveState + '.then(state => state.freshness === "live" && !state.flight.origin'
                + ' && state.telemetry.indicated_airspeed_mps === 55 && state.telemetry.wind_velocity_mps === 7)');
            const liveSession = await evaluate(liveState + '.then(state => state.session_id)');
            await nativeDiagnostics(value => value.acquisition.connection === 1 && value.transport.renderer?.visible > 0);
            publish({native: 'recording'});
            await nativeDiagnostics(value => value.acquisition.recording && value.acquisition.connection === 1);
            publish({native: 'load'});
            await checkpoint(readPage, liveState + '.then(state => state.flight.destination === "ESSA")');
            publish({native: 'replace'});
            await checkpoint(readPage, liveState + '.then(state => state.flight.destination === "EDDF")');
            publish({native: 'clear'});
            await checkpoint(readPage, liveState + '.then(state => !state.flight.origin && !state.flight.destination)');
            publish({native: 'stop_recording'});
            await nativeDiagnostics(value => !value.acquisition.recording && value.acquisition.connection === 1);
            assert.equal(await evaluate(liveState + '.then(state => state.session_id)'), liveSession);
            assert.equal(await evaluate('performance.timeOrigin'), sameBrowser);
            publish({native: 'hidden'});
            await nativeDiagnostics(value => value.transport.renderer?.configured > 0
                && value.transport.renderer.visible === 0 && value.transport.renderer.hidden > 0);
        },
    });
    assert.match(result.result, /^BROWSER PASS/);
    assert.deepEqual(javascriptErrors, [], 'No renderer exceptions during exercised transitions.');
    console.log(result.result);
} finally {
    lines.close();
    child.stdin.end();
    const cleanup = new AbortController();
    const exited = await Promise.race([
        childExit,
        delay(STOP_MS, undefined, {signal: cleanup.signal}),
    ]).finally(() => cleanup.abort());
    if (!exited) {
        child.kill();
        await childExit;
        throw new Error('Overlay fixture transport did not stop after stdin closed.');
    }
}
