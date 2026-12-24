/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * Module Type: Regression Test
 * Purpose: Exercise production drawer modules in disposable Chromium.
 * Responsibilities:
 *   - Verify panel lifecycle and keyboard behavior using loopback fixture assets only.
 * File: tests/admin_panel_lifecycle_browser_test.mjs
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 *
 * Run production drawer modules in a disposable Chromium document. The loopback
 * server exposes fixtures/assets only and never loads application bootstrap or installation data.
 */
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {mkdir, readFile, writeFile} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

import {stage3Expression} from './support/stage3_rendered_contract.mjs';

/** Absolute repository root used only to read first-party browser assets. */
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
/**
 * Type: number. Units: milliseconds. Scope: owned synthetic thumbnail response.
 * Consumers: serveFixture. Rationale: expose overlap without simulating deployment latency.
 */
const SYNTHETIC_THUMBNAIL_DELAY_MS = 3;
/** Purpose: Bound browser assertion collection independently from virtual fixture time.
 * Type: number. Units: milliseconds. Scope: one Admin panel browser journey.
 * Consumers: shared Chromium fixture result deadline.
 * Rationale: preserve the lifecycle fixture's 60-second assertion window and the existing 45-second alias window.
 */
const browserResultTimeoutMs = (process.argv[3] || 'admin_panel_lifecycle.html') === 'admin_panel_lifecycle.html' ? 60000 : 45000;
/** Purpose: Allow cold runner Chromium to publish a verified profile endpoint.
 * Type: number. Units: milliseconds. Scope: one Admin panel Chromium startup/navigation.
 * Consumers: shared Chromium fixture startup deadline.
 * Rationale: retain its previous bounded 30-second startup allowance.
 */
const browserStartupTimeoutMs = 30000;
/** Purpose: Bound upload screenshot checkpoint synchronization.
 * Type: number. Units: milliseconds. Scope: the three held prepared-upload evidence checkpoints.
 * Consumers: waitForCapture inside the upload clipboard browser run.
 * Rationale: fit all visual evidence collection inside the owner's existing 45-second alias result budget.
 */
const uploadProgressScreenshotTimeoutMs = 30000;
/** Purpose: Check for the held upload fixture state every 20 milliseconds.
 * Type: number. Units: milliseconds. Scope: one upload clipboard browser run.
 * Consumers: waitForCapture inside the upload clipboard browser run.
 * Rationale: Let Chromium advance between readiness checks within the shared deadline.
 */
const uploadProgressScreenshotPollMs = 20;
/** Structural viewport used for desktop upload progress evidence. */
const uploadProgressDesktopViewport = {width: 1280, height: 900};
/** Structural narrow viewport used for responsive upload progress evidence. */
const uploadProgressNarrowViewport = {width: 360, height: 800};
/** Chromium executable supplied by the central browser registry. */
const executable = process.argv[2];
/** Explicit fixture allowlist; alternate wrapper never exposes arbitrary repository files. */
const fixtureName = ['admin_upload_clipboard.html', 'cooperative_gallery.html', 'admin_cooperative_proposals.html', 'admin_operation_keys.html', 'admin_cooperative_galleries.html', 'admin_update_jobs.html', 'admin_settings_workspace.html', 'admin_upload_workspace.html', 'admin_gallery_quick_access.html', 'admin_dashboard_workspace.html', 'admin_smart_galleries.html', 'public_home_creation.html', 'admin_trash_confirmation.html', 'admin_gallery_tree.html', 'admin_gallery_features.html', 'theme_appearance.html', 'theme_media.html', 'theme_layout.html', 'theme_language.html', 'theme_custom_css.html', 'gallery_creation.html', 'gallery_tags.html', 'gallery_display.html'].includes(process.argv[3]) ? process.argv[3] : 'admin_panel_lifecycle.html';
if (!executable) {
    console.log('SKIP panel lifecycle browser: no Chromium executable supplied.');
    process.exit(0);
}

/** @type {function(string, boolean): Promise<void>|null} Trusted keyboard adapter after Chromium attaches. */
let sendKey = null;
/** @type {function(string, number, number): Promise<void>|null} Confined trusted mouse adapter. */
let sendMouse = null;
/** @type {function(number): Promise<void>|null} Owned fixture viewport adapter. */
let setFixtureWidth = null;
/** Actual presentation-only PHP output, generated without application bootstrap. */
const galleryMarkup = fixtureName === 'gallery_display.html'
    ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/gallery_display_editor_layout_test.php'), '--render'], {encoding: 'utf8', windowsHide: true})
    : ['admin_gallery_tree.html', 'admin_gallery_features.html'].includes(fixtureName) && executable
        ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/support/admin_gallery_tree_render_fixture.php')], {encoding: 'utf8', windowsHide: true}) : '';
/** Real Theme presentation output without installation bootstrap or persistence. */
const themeMarkup = ['theme_appearance.html', 'theme_media.html', 'theme_layout.html', 'theme_language.html', 'theme_custom_css.html'].includes(fixtureName)
    ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/support/theme_appearance_fixture.php'), ...(fixtureName === 'theme_language.html' ? ['--language-editor'] : [])], {encoding: 'utf8', windowsHide: true}) : '';
/** Actual anonymous public-card presentation, isolated from application routes and media storage. */
const publicCardMarkup = fixtureName === 'theme_appearance.html'
    ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/support/public_card_layout_fixture.php')], {encoding: 'utf8', windowsHide: true}) : '';
/** Actual create-gallery page and panel output from disposable prepared models. */
const creationMarkup = fixtureName === 'gallery_creation.html'
    ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/support/gallery_creation_render_fixture.php')], {encoding: 'utf8', windowsHide: true}) : '';
/** Actual public gallery-tag card output from the isolated production view renderer. */
const galleryTagsMarkup = fixtureName === 'gallery_tags.html'
    ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/support/gallery_tags_render_fixture.php')], {encoding: 'utf8', windowsHide: true}) : '';
/** Actual passive regional rows and localized templates from the existing presentation fixture. */
const cacheRegionMarkup = fixtureName === 'admin_dashboard_workspace.html'
    ? execFileSync(process.argv[4] || process.env.PHP_BINARY || 'php', [path.join(root, 'tests/support/admin_gallery_tree_render_fixture.php'), '--cache-regions'], {encoding: 'utf8', windowsHide: true}) : '';
/** @type {Promise<void>} Setup barrier for fixture keyboard requests. */
const browserSetup = Promise.withResolvers();
const browserReady = browserSetup.promise;
browserReady.catch(() => {});
let browserSetupSettled = false;
/** @type {()=>Promise<string>} Read the fixture's current result after the protocol adapter is ready. */
let readFixtureResult = async () => '';
/** Bounded runtime exceptions from the isolated fixture page, printed only on failure. */
const pageErrors = [];

/** Per-run synthetic thumbnail concurrency; never installation media or session data. */
const preloadResourceMetrics = new Map();
// Expose loopback resource overlap without simulating installation latency.
// Type: number; Units: milliseconds; Scope: one synthetic thumbnail response;
// Consumers: serveFixture; Rationale: three milliseconds make simultaneous
// admissions measurable while retaining a fast deterministic fixture.
const syntheticThumbnailDelayMs = SYNTHETIC_THUMBNAIL_DELAY_MS;

/**
 * Serve the single synthetic document and confined public JavaScript assets.
 * @param {import('node:http').IncomingMessage} request Loopback request.
 * @param {import('node:http').ServerResponse} response Fixture response.
 * @return {Promise<void>} Resolves once bytes or a bounded failure are sent.
 */
async function serveFixture(request, response) {
    const pathname = new URL(request.url, 'http://localhost').pathname;
    if (fixtureName === 'admin_panel_lifecycle.html' && ['/__preload_thumb', '/__preload_stats'].includes(pathname)) {
        const parameters = new URL(request.url, 'http://localhost').searchParams;
        const run = parameters.get('run') || '0';
        if (!preloadResourceMetrics.has(run)) preloadResourceMetrics.set(run, {active: 0, peak: 0});
        const metrics = preloadResourceMetrics.get(run);
        if (pathname === '/__preload_stats') {
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify(metrics));
            return;
        }
        metrics.active += 1;
        metrics.peak = Math.max(metrics.peak, metrics.active);
        // Keep each synthetic thumbnail response pending briefly to measure overlap.
        // Type: number; Units: milliseconds; Scope: one loopback fixture response;
        // Consumers: Images worker-bound assertions; Rationale: three milliseconds
        // make concurrency observable without simulating deployment latency.
        setTimeout(() => {
            metrics.active -= 1;
            if (parameters.get('fail') === '1') { response.writeHead(404).end(); return; }
            response.setHeader('Content-Type', 'image/png');
            response.setHeader('Cache-Control', 'public, max-age=3600, immutable');
            response.end(Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jqbkAAAAASUVORK5CYII=', 'base64'));
        }, syntheticThumbnailDelayMs);
        return;
    }
    if (pathname === '/__viewport' && fixtureName === 'gallery_tags.html') {
        const width = Number(new URL(request.url, 'http://localhost').searchParams.get('width'));
        // Narrow cards and the complete desktop hero use fixed layout vectors.
        if (![390, 1280].includes(width)) { response.writeHead(400).end(); return; }
        try { await browserReady; await setFixtureWidth(width); response.end('ok'); }
        catch { response.writeHead(500).end('Viewport fixture unavailable'); }
        return;
    }
    if (pathname === '/__key' && fixtureName === 'gallery_tags.html'
        && new URL(request.url, 'http://localhost').searchParams.get('key') === 'Enter') {
        try { await browserReady; await sendKey('Enter', false); response.end('ok'); }
        catch { response.writeHead(500).end('Keyboard fixture unavailable'); }
        return;
    }
    if (pathname === '/__public_cards' && fixtureName === 'theme_appearance.html') {
        response.setHeader('Content-Type','text/html; charset=utf-8'); response.end(publicCardMarkup); return;
    }
    if (pathname === '/__viewport' && ['theme_appearance.html', 'theme_media.html', 'theme_layout.html', 'theme_language.html', 'theme_custom_css.html', 'gallery_creation.html', 'gallery_display.html', 'admin_settings_workspace.html', 'admin_dashboard_workspace.html', 'admin_panel_lifecycle.html', 'admin_update_jobs.html'].includes(fixtureName)) {
        const width = Number(new URL(request.url, 'http://localhost').searchParams.get('width'));
        if (![390, 1280].includes(width) && !(fixtureName === 'admin_panel_lifecycle.html' && width === 320)) { response.writeHead(400).end(); return; }
        try { await browserReady; await setFixtureWidth(width); response.end('ok'); }
        catch { response.writeHead(500).end('Viewport fixture unavailable'); }
        return;
    }
    if (pathname === '/__mouse' && ['admin_gallery_tree.html', 'theme_appearance.html', 'admin_panel_lifecycle.html'].includes(fixtureName)) {
        const parameters = new URL(request.url, 'http://localhost').searchParams;
        const type = parameters.get('type');
        const x = Number(parameters.get('x'));
        const y = Number(parameters.get('y'));
        if (!['mouseMoved', 'mousePressed', 'mouseReleased'].includes(type) || !Number.isFinite(x) || !Number.isFinite(y) || x < 0 || y < 0 || x > 3000 || y > 3000) { response.writeHead(400).end(); return; }
        try { await browserReady; await sendMouse(type, x, y); response.end('ok'); }
        catch { response.writeHead(500).end('Mouse fixture unavailable'); }
        return;
    }
    if (pathname === '/fixture-native-post' && fixtureName === 'admin_panel_lifecycle.html' && request.method === 'POST') {
        response.setHeader('Content-Type', 'text/plain; charset=utf-8');
        request.pipe(response);
        return;
    }
    if (pathname === '/__key') {
        const parameters = new URL(request.url, 'http://localhost').searchParams;
        const key = parameters.get('key');
        if (!['Tab', 'Escape'].includes(key)
            && !(key === 'Enter' && ['gallery_creation.html',
                'gallery_tags.html', 'gallery_display.html', 'admin_panel_lifecycle.html'].includes(fixtureName))) {
            response.writeHead(400).end();
            return;
        }
        try {
            await browserReady;
            await sendKey(key, parameters.get('shift') === '1');
            response.end('ok');
        } catch { response.writeHead(500).end('Keyboard fixture unavailable'); }
        return;
    }
    const relative = pathname === '/' ? 'tests/fixtures/' + fixtureName
        : pathname === '/tests/fixtures/admin_images_preload_scenarios.js' && fixtureName === 'admin_panel_lifecycle.html' ? 'tests/fixtures/admin_images_preload_scenarios.js'
        : /^\/public\/assets\/[a-zA-Z0-9_/-]+\.(?:js|css)$/.test(pathname) ? pathname.slice(1) : '';
    if (!relative || relative.includes('..')) { response.writeHead(404).end(); return; }
    try {
        response.setHeader('Content-Type', relative.endsWith('.html') ? 'text/html; charset=utf-8' : (relative.endsWith('.css') ? 'text/css; charset=utf-8' : 'text/javascript; charset=utf-8'));
        const bytes = await readFile(path.join(root, relative));
        response.end(pathname === '/' && (galleryMarkup || themeMarkup || creationMarkup || galleryTagsMarkup || cacheRegionMarkup) ? bytes.toString().replace('<!-- PRODUCTION_GALLERY_MARKUP -->', galleryMarkup).replace('<!-- PRODUCTION_THEME_MARKUP -->', themeMarkup).replace('<!-- PRODUCTION_CREATION_MARKUP -->', creationMarkup).replace('<!-- PRODUCTION_GALLERY_TAGS_MARKUP -->', galleryTagsMarkup).replace('<!-- PRODUCTION_CACHE_REGIONS_MARKUP -->', cacheRegionMarkup) : bytes);
    } catch { response.writeHead(500).end(); }
}

const server = createServer(serveFixture);
await new Promise(/** Bind an ephemeral loopback-only fixture server. @param {function(): void} resolve Listening notification. @return {import('node:http').Server} Server handle ignored by the executor. */ resolve => server.listen(0, '127.0.0.1', resolve));
let browserOutcome;
try {
    const result = await runHeadlessBrowserFixture(executable,
        'http://127.0.0.1:' + server.address().port + '/', 'panel-lifecycle-', {
            identity: 'admin-panel-' + fixtureName,
            startupTimeoutMs: browserStartupTimeoutMs,
            timeoutMs: browserResultTimeoutMs,
            ...(fixtureName === 'admin_gallery_tree.html' ? {viewport: {width: 1280, height: 1000}} : {}),
            onRuntimeException: reason => { if (pageErrors.length < 5) pageErrors.push(reason); },
            readResult: async () => {
                if (pageErrors.length) throw new Error('Unhandled fixture exception: ' + pageErrors[0]);
                return readFixtureResult ? await readFixtureResult() : '';
            },
            interact: async api => {
                const {evaluate, key, mouse, setViewport, captureScreenshot} = api;
                setFixtureWidth = async width => setViewport({width, height: 900});
                sendKey = async (value, shift) => {
                    const modifiers = shift ? 8 : 0;
                    await key('keyDown', value, modifiers);
                    await key('keyUp', value, modifiers);
                };
                sendMouse = async (type, x, y) => {
                    const buttons = type === 'mouseReleased' ? 0 : 1;
                    await mouse(type, x, y, buttons, 1, {button: 'left'});
                };
                readFixtureResult = async () => String(await evaluate(
                    '(document.getElementById("results")?.textContent || "").slice(0, 4096)',
                ) || '');
                browserSetupSettled = true;
                browserSetup.resolve();
                if (fixtureName === 'admin_upload_clipboard.html') {
                    const evidenceDirectory = process.env.UPLOAD_PROGRESS_EVIDENCE_DIR || '';
                    if (evidenceDirectory) await mkdir(evidenceDirectory, {recursive: true});
                    /** Wait for the upload fixture to hold a chosen visual state.
                     * @param {string} name Window checkpoint name.
                     * @returns {Promise<void>} Resolves when the exact fixture checkpoint is ready.
                     */
                    async function waitForCapture(name) {
                        const deadline = Date.now() + uploadProgressScreenshotTimeoutMs;
                        while (!(await evaluate(`Boolean(window.${name})`))) {
                            const fixtureResult = String(await evaluate('(document.getElementById("results")?.textContent || "")'));
                            if (fixtureResult.startsWith('BROWSER FAIL')) throw new Error('Upload screenshot checkpoint followed fixture failure: ' + fixtureResult.slice(0, 500));
                            if (Date.now() > deadline) throw new Error('Upload screenshot checkpoint timed out: ' + name);
                            await new Promise(resolve => setTimeout(resolve, uploadProgressScreenshotPollMs));
                        }
                    }
                    /** Save a full-page screenshot from the owned Chromium session.
                     * @param {string} name Evidence filename under the shared external artifact directory.
                     * @returns {Promise<void>} Writes the captured PNG bytes.
                     */
                    async function saveScreenshot(name) {
                        if (!evidenceDirectory) return;
                        const screenshot = await captureScreenshot({fullPage: true});
                        await writeFile(path.join(evidenceDirectory, name), Buffer.from(screenshot, 'base64'));
                    }
                    await waitForCapture('fixtureProgressCaptureReady');
                    const main = '[data-mounted-browser-upload-progress] > .ui-progress';
                    assert.deepEqual(await evaluate(stage3Expression(main, {
                        family: 'progress', state: 'confirming', mode: 'indeterminate',
                    })), [], 'dynamically mounted upload confirms without measured progress');
                    assert.deepEqual(await evaluate(stage3Expression(
                        '[data-mounted-browser-upload-progress] [data-thumbnail-progress-text]',
                        {family: 'feedback', state: 'waiting', notice: true},
                    )), [], 'upload waits for server acknowledgment');
                    if (evidenceDirectory) {
                        const originalViewport = await evaluate('({width: innerWidth, height: innerHeight})');
                        await setViewport(uploadProgressDesktopViewport);
                        await evaluate("(() => { const style = document.createElement('style'); style.id = 'upload-progress-evidence-style'; style.textContent = '#page, #results { display: none !important; } .admin-side-panel-dialog { width: min(58rem, calc(100vw - 3rem)) !important; max-width: calc(100vw - 3rem) !important; }'; document.head.append(style); })()");
                        await evaluate("(() => { const root = document.querySelector('[data-upload-progress-metrics]'); const old = document.createElement('p'); old.className = 'upload-progress-metrics'; old.textContent = 'Pictures prepared 1/1 | Pictures uploaded 0/1 | originals prepared 189 B / 189 B | prepared package 947 B | EXIF 0/1 | GPS 0/1 | ZIPs 0/1 | ZIP data 947 B / 947 B | current ZIP 947 B / 947 B'; root.replaceWith(old); window.__compactProgressRoot = root; })()");
                        await saveScreenshot('before-reconstructed-summary-pending-desktop.png');
                        await evaluate("document.querySelector('.upload-progress-metrics').replaceWith(window.__compactProgressRoot)");
                        await saveScreenshot('after-prepared-pending-desktop.png');
                        await setViewport(uploadProgressNarrowViewport);
                        await saveScreenshot('after-prepared-pending-narrow.png');
                        await setViewport(uploadProgressDesktopViewport);
                        await evaluate("document.getElementById('upload-progress-evidence-style')?.remove()");
                        await setViewport(originalViewport);
                    }
                    await evaluate('window.releaseProgressCapture()');
                    await waitForCapture('fixtureProgressSuccessCaptureReady');
                    if (evidenceDirectory) {
                        const originalViewport = await evaluate('({width: innerWidth, height: innerHeight})');
                        await setViewport(uploadProgressDesktopViewport);
                        await evaluate("(() => { const style = document.createElement('style'); style.id = 'upload-progress-evidence-style'; style.textContent = '#page, #results { display: none !important; } .admin-side-panel-dialog { width: min(58rem, calc(100vw - 3rem)) !important; max-width: calc(100vw - 3rem) !important; }'; document.head.append(style); })()");
                        await saveScreenshot('after-prepared-success-desktop.png');
                        await evaluate("document.getElementById('upload-progress-evidence-style')?.remove()");
                        await setViewport(originalViewport);
                    }
                    await evaluate('window.releaseProgressSuccessCapture()');
                    if (evidenceDirectory) console.log('Upload progress screenshots saved to ' + evidenceDirectory);
                }
            },
        });
    browserOutcome = result.result;
    console.log(browserOutcome || 'BROWSER FAIL: fixture did not produce a result');
    assert.equal(result.exitCode, 0, 'Owned Chromium process exits successfully.');
    assert.ok(browserOutcome?.startsWith('BROWSER PASS'), 'Production drawer fixture must finish every assertion.');
} catch (error) {
    if (!browserSetupSettled) {
        browserSetupSettled = true;
        browserSetup.reject(error);
    }
    console.error('BROWSER FAIL: ' + fixtureName + ': ' + error.message);
    if (pageErrors.length > 0) console.error('Fixture runtime exceptions:\n' + pageErrors.join('\n'));
    throw error;
} finally {
    server.closeAllConnections();
    server.close();
}

// Extend this existing central browser owner after its original assertions and
// cleanup. Alias fixtures retain their own coverage without repeating this case.
if (fixtureName === 'admin_panel_lifecycle.html') {
    await import('./support/admin_gallery_cover_stars_browser.mjs');
}
