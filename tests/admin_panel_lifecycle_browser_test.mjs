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
import {readFile, mkdtemp, rm, writeFile} from 'node:fs/promises';
import {spawn, execFileSync} from 'node:child_process';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

/** Absolute repository root used only to read first-party browser assets. */
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
/**
 * Type: number. Units: milliseconds. Scope: Chromium endpoint discovery polling.
 * Consumers: owned profile discovery loop. Rationale: retry promptly while respecting startup deadline.
 */
const PROFILE_DISCOVERY_POLL_MS = 20;
/**
 * Type: number. Units: milliseconds. Scope: DevTools command response.
 * Consumers: command() timeout. Rationale: bound an unresponsive owned browser request.
 */
const DEVTOOLS_COMMAND_TIMEOUT_MS = 5000;
/**
 * Type: number. Units: milliseconds. Scope: fixture result polling.
 * Consumers: BROWSER PASS/FAIL polling loop. Rationale: check progress at a short bounded interval.
 */
const FIXTURE_RESULT_POLL_MS = 100;
/**
 * Type: number. Units: milliseconds. Scope: owned synthetic thumbnail response.
 * Consumers: preload concurrency observation endpoint. Rationale: expose overlap without simulating deployment latency.
 */
const SYNTHETIC_THUMBNAIL_DELAY_MS = 3;
/** Browser process wall-clock deadline, in milliseconds; separate from virtual fixture time. */
const browserTimeoutMs = (process.argv[3] || 'admin_panel_lifecycle.html') === 'admin_panel_lifecycle.html' ? 90000 : 45000;
/** Allow cold hosted runners extra time for a disposable Chromium DevTools endpoint. */
const browserStartupTimeoutMs = 30000;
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
/** @type {WebSocket|null} Owned Chromium debugging socket, never a user browser connection. */
let debuggingSocket = null;
/** @type {Promise<void>} Setup barrier for fixture keyboard requests. */
let browserReady;
/** @type {function(): Promise<string>|null} Read bounded assertion text from the owned fixture. */
let readFixtureResult = null;
/** @type {function(): Promise<Object>|null} Close only the disposable browser through its own socket. */
let closeOwnedBrowser = null;
/** Bounded runtime exceptions from the isolated fixture page, printed only on failure. */
const pageErrors = [];
/** Tail of the owned browser's stderr for startup/crash diagnosis. */
let browserStderr = '';

/**
 * Attach to the fresh owned tab, navigate once, and expose Chromium's native key dispatch.
 * @param {string} profilePath Exact disposable profile directory.
 * @return {Promise<void>} Resolves when native keyboard injection is ready.
 */
async function attachKeyboard(profilePath) {
    if (typeof WebSocket !== 'function') throw new Error('Native WebSocket support (Node 22+) is required for trusted keyboard coverage');
    const deadline = Date.now() + browserStartupTimeoutMs;
    let endpoint;
    while (Date.now() < deadline) {
        if (browser.exitCode !== null || browser.signalCode !== null) {
            throw new Error('Owned Chromium exited before debugging startup (exit=' + browser.exitCode + ', signal=' + browser.signalCode + ')');
        }
        try {
            const [port, socketPath] = (await readFile(path.join(profilePath, 'DevToolsActivePort'), 'utf8')).trim().split(/\r?\n/);
            if (/^[0-9]+$/.test(port) && socketPath.startsWith('/devtools/browser/')) {
                endpoint = `ws://127.0.0.1:${port}${socketPath}`;
                break;
            }
        } catch { /* Chromium has not finished creating this owned profile. */ }
        await new Promise(/** Poll only this owned profile's endpoint file. @param {function(): void} resolve Continue the bounded discovery loop. @return {NodeJS.Timeout} Timer handle ignored by the promise executor. */ resolve => setTimeout(resolve, PROFILE_DISCOVERY_POLL_MS));
    }
    if (!endpoint) throw new Error('Owned Chromium debugging endpoint unavailable after ' + browserStartupTimeoutMs + 'ms');
    debuggingSocket = new WebSocket(endpoint);
    await new Promise(/** Await the owned debugging connection before sending commands. @param {function(Event): void} resolve Accept socket-open notification. @param {function(Event): void} reject Reject socket setup failure. @return {void} Installs one-shot connection handlers. */ (resolve, reject) => {
        debuggingSocket.addEventListener('open', resolve, {once: true});
        debuggingSocket.addEventListener('error', reject, {once: true});
    });
    let sequence = 0;
    const requests = new Map();
    debuggingSocket.addEventListener('message', /** Resolve the matching owned DevTools command and release its timeout. @param {MessageEvent<string>} event Protocol response JSON. @return {void} Ignores unsolicited events without a pending command. */ event => {
        const message = JSON.parse(event.data);
        if (message.method === 'Runtime.exceptionThrown' && pageErrors.length < 5) {
            const detail = message.params.exceptionDetails;
            pageErrors.push(String(detail.exception?.description || detail.text || 'Unhandled fixture exception').slice(0, 1500));
        }
        const pending = requests.get(message.id);
        if (!pending) return;
        requests.delete(message.id);
        clearTimeout(pending.timer);
        if (message.error) pending.reject(new Error('Owned Chromium protocol request failed'));
        else pending.resolve(message.result);
    });
    /**
     * Send one request to the owned browser, optionally scoped to its fixture page.
     * @param {string} method DevTools protocol method.
     * @param {Record<string, unknown>} params Protocol fields selected by this fixture, such as targetId, key or evaluation expression.
     * @param {string|undefined} sessionId Attached fixture page session.
     * @return {Promise<Record<string, unknown>>} Method-specific DevTools response, rejected on protocol error or timeout.
     */
    function command(method, params = {}, sessionId = undefined) {
        const id = ++sequence;
        return new Promise(/** Register one command before writing its protocol request. @param {function(Record<string, unknown>): void} resolve Matching response consumer. @param {function(Error): void} reject Protocol failure consumer. @return {void} Stores request-local completion callbacks and timeout. */ (resolve, reject) => {
            const timer = setTimeout(/** Reject only the expired command and release its registry entry. @return {void} Does not close a user-owned browser. */ () => { requests.delete(id); reject(new Error('Owned Chromium protocol timeout: ' + method)); }, DEVTOOLS_COMMAND_TIMEOUT_MS);
            requests.set(id, {resolve, reject, timer});
            debuggingSocket.send(JSON.stringify({id, method, params, sessionId}));
        });
    }
    const {targetInfos} = await command('Target.getTargets');
    const target = targetInfos.find(/** Select the confined page in this freshly created browser profile. @param {{type: string, url: string, targetId: string}} info DevTools target description. @return {boolean} Whether it is the fresh owned tab before fixture navigation. */ info => info.type === 'page' && info.url === 'about:blank');
    if (!target) throw new Error('Owned fixture page not found');
    const {sessionId} = await command('Target.attachToTarget', {targetId: target.targetId, flatten: true});
    await command('Page.enable', {}, sessionId);
    await command('Runtime.enable', {}, sessionId);
    // Keep native focus and :focus-visible behavior available in this owned headless page.
    await command('Emulation.setFocusEmulationEnabled', {enabled: true}, sessionId);
    // Drive exactly one initial navigation after attaching; command-line URL startup
    // can leave an empty document on Windows Chromium without a navigation event.
    const navigation = await command('Page.navigate', {url: 'http://127.0.0.1:' + server.address().port + '/'}, sessionId);
    if (navigation.errorText) throw new Error('Owned fixture navigation failed');
    /** Resize only the disposable Theme page for responsive layout coverage. @param {number} width Validated viewport width. @return {Promise<void>} Resolves after metrics are applied. */
    setFixtureWidth = async width => { await command('Emulation.setDeviceMetricsOverride', {width, height: 900, deviceScaleFactor: 1, mobile: false}, sessionId); };
    /** Send a complete native key press to the attached fixture page. @param {string} key Confined Tab, Escape or allowlisted creation/tag/Display Enter. @param {boolean} shift Whether Shift is held. @return {Promise<void>} Resolves after key-down and key-up delivery. */
    sendKey = async (key, shift) => {
        const params = {key, code: key, windowsVirtualKeyCode: key === 'Tab' ? 9 : key === 'Enter' ? 13 : 27, modifiers: shift ? 8 : 0};
        await command('Input.dispatchKeyEvent', {...params, type: key === 'Enter' ? 'keyDown' : 'rawKeyDown', ...(key === 'Enter' ? {text: '\r', unmodifiedText: '\r'} : {})}, sessionId);
        await command('Input.dispatchKeyEvent', {...params, type: 'keyUp'}, sessionId);
    };
    /** Dispatch one native mouse event inside the disposable viewport.
     * @param {string} type Validated protocol event type.
     * @param {number} x Viewport horizontal coordinate.
     * @param {number} y Viewport vertical coordinate.
     * @return {Promise<void>} Resolves after trusted input delivery.
     */
    sendMouse = async (type, x, y) => {
        await command('Input.dispatchMouseEvent', {type, x, y, button: 'left', buttons: type === 'mouseReleased' ? 0 : 1, clickCount: 1}, sessionId);
    };
    /** Read only the fixture's bounded result text from its attached page. @return {Promise<string>} Current assertion summary, never application data. */
    readFixtureResult = async () => {
        const response = await command('Runtime.evaluate', {expression: '(document.getElementById("results")?.textContent || "").slice(0, 4096)', returnByValue: true}, sessionId);
        return String(response.result.value || '');
    };
    /** Close only the disposable browser attached through its own profile socket. @return {Promise<Record<string, unknown>>} Browser-close protocol acknowledgment. */
    closeOwnedBrowser = () => command('Browser.close');
}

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
    if (pathname === '/__key') {
        const parameters = new URL(request.url, 'http://localhost').searchParams;
        const key = parameters.get('key');
        if (!['Tab', 'Escape'].includes(key)
            && !(key === 'Enter' && ['gallery_creation.html',
                'gallery_tags.html', 'gallery_display.html'].includes(fixtureName))) {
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
const profile = await mkdtemp(path.join(root, 'cache', 'panel-lifecycle-browser-'));
let browser;
let browserExit;
try {
    // A fixed creation epoch prevents active profile writes from renewing its TTL.
    await writeFile(path.join(profile, 'cache-owner.json'), JSON.stringify({schema_version: 1,
        producer: 'php_gallery_browser_fixture', directory: path.basename(profile), created_at: Math.floor(Date.now() / 1000)}));
    browser = spawn(executable, ['--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
        '--disable-background-networking', '--disable-extensions', '--disable-component-update',
        '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--remote-debugging-port=0', ...(fixtureName === 'admin_gallery_tree.html' ? ['--window-size=1280,1000'] : []),
        '--user-data-dir=' + profile,
        'about:blank'], {
            windowsHide: true,
            // Fontconfig on hosted Linux can start without writable default caches.
            // Keep its cache writable and confined to this test-owned browser profile.
            env: {...process.env, XDG_CACHE_HOME: profile},
        });
    browserReady = attachKeyboard(profile);
    // The HTTP keyboard boundary reports setup failure without an unhandled rejection.
    browserReady.catch(/** Consume the setup rejection already reported at the HTTP keyboard boundary. @return {void} Avoids an unhandled rejection without treating setup as successful. */ () => {});
    browser.stdout.resume();
    browser.stderr.on('data', chunk => { browserStderr = (browserStderr + chunk.toString()).slice(-16384); });
    browserExit = new Promise(/** Observe only the disposable Chromium process lifetime. @param {function(number|null): void} resolve Process-close exit code consumer. @param {function(Error): void} reject Spawn failure consumer. @return {void} Binds process-local completion handlers. */ (resolve, reject) => { browser.on('error', reject); browser.on('close', resolve); });
    const timer = setTimeout(/** Enforce the owned fixture's wall-clock deadline. @return {boolean} Whether the process termination signal was sent. */ () => browser.kill(), browserTimeoutMs);
    try {
        await browserReady;
        const assertionTimeoutMs = fixtureName === 'admin_panel_lifecycle.html' ? 60000 : 30000;
        const deadline = Date.now() + assertionTimeoutMs;
        let result = '';
        while (Date.now() < deadline) {
            result = await readFixtureResult();
            if (/^BROWSER (PASS|FAIL)/.test(result)) break;
            if (pageErrors.length > 0) throw new Error('Unhandled fixture exception: ' + pageErrors[0]);
            await new Promise(/** Pace bounded assertion-result polling. @param {function(): void} resolve Continue the result loop. @return {NodeJS.Timeout} Timer handle ignored by the promise executor. */ resolve => setTimeout(resolve, FIXTURE_RESULT_POLL_MS));
        }
        if (!/^BROWSER (PASS|FAIL)/.test(result)) {
            result = 'BROWSER FAIL: fixture deadline ' + assertionTimeoutMs + 'ms expired; last progress: ' + (result || 'no assertion output');
        }
        console.log(result || 'BROWSER FAIL: fixture did not produce a result');
        await closeOwnedBrowser();
        const code = await browserExit;
        assert.equal(code, 0, 'Owned Chromium process exits successfully');
        assert.ok(result?.startsWith('BROWSER PASS'), 'Production drawer fixture must finish every assertion');
    } finally { clearTimeout(timer); }
} catch (error) {
    console.error('BROWSER FAIL: ' + fixtureName + ': ' + error.message);
    if (pageErrors.length > 0) console.error('Fixture runtime exceptions:\n' + pageErrors.join('\n'));
    if (browserStderr.trim()) console.error('Owned Chromium stderr (last 16 KiB):\n' + browserStderr.trim());
    throw error;
} finally {
    debuggingSocket?.close();
    server.close();
    if (browser && browser.exitCode === null) browser.kill();
    if (browserExit) await browserExit.catch(/** Allow owned-profile cleanup after a previously reported process failure. @return {void} Consumes only the duplicate exit rejection. */ () => {});
    // Delete only the exact unique profile created above, within the fixture cache.
    if (path.dirname(profile) === path.join(root, 'cache') && path.basename(profile).startsWith('panel-lifecycle-browser-')) {
        await rm(profile, {recursive: true, force: true, maxRetries: 3});
    }
}

// Extend this existing central browser owner after its original assertions and
// cleanup. Alias fixtures retain their own coverage without repeating this case.
if (fixtureName === 'admin_panel_lifecycle.html') {
    await import('./support/admin_gallery_cover_stars_browser.mjs');
}
